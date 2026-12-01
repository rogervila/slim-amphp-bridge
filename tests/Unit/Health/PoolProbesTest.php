<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use Amp\DeferredCancellation;
use Amp\Socket\ServerSocket;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Health\PoolHealthProbe;
use Rogervila\SlimAmphpBridge\Health\PoolReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\SingleFlight;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\Future\await;
use function Amp\Socket\listen;

/**
 * No database is needed: every pool points at a closed local port, so each
 * ping fails fast with a connection error.
 */
#[CoversClass(PoolHealthProbe::class)]
#[CoversClass(PoolReadinessProbe::class)]
#[CoversClass(SingleFlight::class)]
final class PoolProbesTest extends TestCase
{
    private ConnectionRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ConnectionRegistry([
            'primary' => self::unreachable('one'),
            'secondary' => self::unreachable('two'),
            'third' => self::unreachable('three'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->registry->close();
    }

    public function testHealthProbeThrowsWhenThePoolIsUnreachable(): void
    {
        $probe = new PoolHealthProbe($this->registry, 0.3, 'primary');

        $this->expectException(Throwable::class);
        $probe->check();
    }

    public function testHealthProbeThrowsForAnUnknownPool(): void
    {
        $probe = new PoolHealthProbe($this->registry, 0.3, 'missing');

        $this->expectException(Throwable::class);
        $probe->check();
    }

    public function testReadinessReportsFalseForUnreachablePoolsInTheGivenOrder(): void
    {
        $probe = new PoolReadinessProbe($this->registry, ['third', 'primary', 'missing'], 0.3);

        $start = hrtime(true);
        $result = $probe->check();

        self::assertSame(['third' => false, 'primary' => false, 'missing' => false], $result);
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    public function testReadinessWithNoPoolsIsEmpty(): void
    {
        self::assertSame([], (new PoolReadinessProbe($this->registry, [], 1.0))->check());
    }

    public function testConcurrentReadinessChecksShareOnePingPerDistinctPool(): void
    {
        [$server, $accepted] = self::silentServer();
        $port = self::port($server);
        // 'a' and 'b' share a pool (same credential, different schema); 'c' has its own.
        $registry = new ConnectionRegistry([
            'a' => self::settings($port, 'u1', 'one'),
            'b' => self::settings($port, 'u1', 'two'),
            'c' => self::settings($port, 'u2', 'one'),
        ]);
        $probe = new PoolReadinessProbe($registry, ['c', 'a', 'b'], 0.2, 5.0);

        try {
            $results = await([
                async(static fn (): array => $probe->check()),
                async(static fn (): array => $probe->check()),
                async(static fn (): array => $probe->check()),
            ]);
            // Within the TTL: served from cache, no new connection.
            $cached = $probe->check();
        } finally {
            $registry->close();
            $server->close();
        }

        foreach ($results as $result) {
            self::assertSame(['c' => false, 'a' => false, 'b' => false], $result);
        }
        self::assertSame(['c' => false, 'a' => false, 'b' => false], $cached);
        self::assertSame(2, $accepted->count, 'one connection per distinct pool, whatever the callers');
    }

    public function testHealthProbeSharesOnePingAndCachesTheFailure(): void
    {
        [$server, $accepted] = self::silentServer();
        $registry = new ConnectionRegistry(['main' => self::settings(self::port($server), 'u1', 'one')]);
        $probe = new PoolHealthProbe($registry, 0.2, 'main', 5.0);

        $failures = 0;
        try {
            $futures = [];
            for ($i = 0; $i < 5; ++$i) {
                $futures[] = async(static function () use ($probe, &$failures): void {
                    try {
                        $probe->check();
                    } catch (Throwable) {
                        ++$failures;
                    }
                });
            }
            await($futures);
            try {
                $probe->check();
            } catch (Throwable) {
                ++$failures;
            }
        } finally {
            $registry->close();
            $server->close();
        }

        self::assertSame(6, $failures);
        self::assertSame(1, $accepted->count);
    }

    public function testAZeroTtlRunsANewProbeOnceThePreviousOneFinished(): void
    {
        [$server, $accepted] = self::silentServer(closeAtOnce: true);
        $registry = new ConnectionRegistry(['main' => self::settings(self::port($server), 'u1', 'one')]);
        $probe = new PoolReadinessProbe($registry, ['main'], 1.0, 0.0);

        try {
            $probe->check();
            $afterFirst = $accepted->count;
            $probe->check();
        } finally {
            $registry->close();
            $server->close();
        }

        self::assertGreaterThan(0, $afterFirst);
        self::assertGreaterThan($afterFirst, $accepted->count, 'no result is cached with a zero TTL');
    }

    public function testReadinessHonoursTheCallerCancellation(): void
    {
        [$server] = self::silentServer();
        $registry = new ConnectionRegistry(['main' => self::settings(self::port($server), 'u1', 'one')]);
        $probe = new PoolReadinessProbe($registry, ['main'], 2.0);
        $deferred = new DeferredCancellation();
        EventLoop::delay(0.05, static fn () => $deferred->cancel());

        $start = hrtime(true);
        try {
            $result = $probe->check($deferred->getCancellation());
        } finally {
            $registry->close();
            $server->close();
        }

        self::assertSame(['main' => false], $result);
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * A TCP server that accepts and counts connections but never answers, so
     * every MySQL handshake waits until the probe timeout ($closeAtOnce: the
     * connection is closed at once, so every handshake fails fast).
     *
     * @return array{ServerSocket, ConnectionCounter}
     */
    private static function silentServer(bool $closeAtOnce = false): array
    {
        $server = listen('127.0.0.1:0');
        $accepted = new ConnectionCounter();
        $held = [];
        EventLoop::queue(static function () use ($server, $accepted, $closeAtOnce, &$held): void {
            while ($socket = $server->accept()) {
                ++$accepted->count;
                if ($closeAtOnce) {
                    $socket->close();
                } else {
                    $held[] = $socket;
                }
            }
        });

        return [$server, $accepted];
    }

    /**
     * @return int<0, 65535>
     */
    private static function port(ServerSocket $server): int
    {
        $address = $server->getAddress();
        if (!$address instanceof \Amp\Socket\InternetAddress) {
            self::fail('Expected an internet address');
        }

        return $address->getPort();
    }

    /**
     * @param int<0, 65535> $port
     */
    private static function settings(int $port, string $user, string $schema): DatabaseSettings
    {
        return new DatabaseSettings(
            host: '127.0.0.1',
            port: $port,
            user: $user,
            password: new Secret('unused'),
            schema: $schema,
            maxConnections: 1,
            idleTimeout: 1,
            connectTimeout: 5.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
            sqlMode: '',
        );
    }

    private static function unreachable(string $schema): DatabaseSettings
    {
        return new DatabaseSettings(
            host: '127.0.0.1',
            port: 1,
            user: 'nobody',
            password: new Secret('unused'),
            schema: $schema,
            maxConnections: 1,
            idleTimeout: 1,
            connectTimeout: 0.5,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
            sqlMode: '',
        );
    }
}

/**
 * @internal
 */
final class ConnectionCounter
{
    public int $count = 0;
}
