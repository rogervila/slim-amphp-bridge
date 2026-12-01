<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\HttpClient;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Http\Client\Connection\Connection;
use Amp\Http\Client\Connection\ConnectionFactory;
use Amp\Http\Client\Request;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\HttpClient\GlobalLimitConnectionFactory;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

#[CoversClass(GlobalLimitConnectionFactory::class)]
final class GlobalLimitConnectionFactoryTest extends TestCase
{
    public function testASlotIsHeldUntilTheConnectionClosesThenTheNextCreateProceeds(): void
    {
        $inner = new FakeConnectionFactory($this->connection(...));
        $factory = new GlobalLimitConnectionFactory($inner, 1);

        $factory->create(new Request('http://one.test/'), new NullCancellation());
        $second = async(static fn (): Connection => $factory->create(new Request('http://two.test/'), new NullCancellation()));
        delay(0.02);

        self::assertFalse($second->isComplete(), 'the second create must wait for a free slot');
        self::assertSame(1, $inner->created);

        $inner->close(0);
        $second->await(new TimeoutCancellation(1.0));

        self::assertSame(2, $inner->created);
        $inner->close(1);
    }

    public function testConnectionsUnderTheCapDoNotWait(): void
    {
        $inner = new FakeConnectionFactory($this->connection(...));
        $factory = new GlobalLimitConnectionFactory($inner, 3);

        foreach (['a', 'b', 'c'] as $host) {
            $factory->create(new Request("http://{$host}.test/"), new TimeoutCancellation(0.5));
        }

        self::assertSame(3, $inner->created);
    }

    public function testAFailedCreateReleasesItsSlot(): void
    {
        $inner = new FakeConnectionFactory($this->connection(...), failFirst: true);
        $factory = new GlobalLimitConnectionFactory($inner, 1);

        try {
            $factory->create(new Request('http://down.test/'), new NullCancellation());
            self::fail('Expected the inner failure to propagate');
        } catch (RuntimeException $exception) {
            self::assertSame('connect failed', $exception->getMessage());
        }

        // The slot is free again: this must not wait.
        $factory->create(new Request('http://up.test/'), new TimeoutCancellation(0.5));
        self::assertSame(1, $inner->created);
    }

    public function testWaitingForASlotHonoursTheCancellation(): void
    {
        $inner = new FakeConnectionFactory($this->connection(...));
        $factory = new GlobalLimitConnectionFactory($inner, 1);
        $factory->create(new Request('http://busy.test/'), new NullCancellation());

        // TimeoutCancellation's timer is unreferenced; a referenced watcher stands
        // in for the server that keeps the event loop alive in production.
        $keepAlive = EventLoop::delay(5, static function (): void {
        });
        $start = hrtime(true);
        try {
            $factory->create(new Request('http://waiting.test/'), new TimeoutCancellation(0.05));
            self::fail('Expected CancelledException');
        } catch (CancelledException) {
        } finally {
            EventLoop::cancel($keepAlive);
        }

        self::assertLessThan(500.0, (hrtime(true) - $start) / 1_000_000);
        self::assertSame(1, $inner->created);
        $inner->close(0);
    }

    public function testACancelledWaitDoesNotLeakItsSlot(): void
    {
        $inner = new FakeConnectionFactory($this->connection(...));
        $factory = new GlobalLimitConnectionFactory($inner, 1);
        $factory->create(new Request('http://busy.test/'), new NullCancellation());

        $keepAlive = EventLoop::delay(5, static function (): void {
        });
        try {
            try {
                $factory->create(new Request('http://gave-up.test/'), new TimeoutCancellation(0.02));
                self::fail('Expected CancelledException');
            } catch (CancelledException) {
            }

            $inner->close(0);
            delay(0.01);

            // The abandoned waiter must hand its slot back, so this does not wait.
            $factory->create(new Request('http://next.test/'), new TimeoutCancellation(0.5));
            self::assertSame(2, $inner->created);
        } finally {
            EventLoop::cancel($keepAlive);
        }
    }

    public function testAnIdleConnectionIsClosedAfterTheIdleTimeoutAndFreesItsSlot(): void
    {
        $idle = new IdleConnectionState();
        $inner = new FakeConnectionFactory(function (Closure $onClose) use ($idle): Connection {
            $connection = $this->createStub(Connection::class);
            $callbacks = [];
            $connection->method('onClose')->willReturnCallback(static function (Closure $callback) use (&$callbacks, $onClose): void {
                $callbacks[] = $callback;
                $onClose($callback);
            });
            $connection->method('isIdle')->willReturnCallback(static fn (): bool => $idle->idle);
            $connection->method('close')->willReturnCallback(static function () use (&$callbacks, $idle, $connection): void {
                ++$idle->closed;
                foreach ($callbacks as $callback) {
                    $callback($connection);
                }
            });

            return $connection;
        });
        $factory = new GlobalLimitConnectionFactory($inner, 1, 0.1);

        $factory->create(new Request('http://a.test/'), new TimeoutCancellation(0.5));
        // Busy: never closed, the second create waits for the slot.
        $idle->idle = false;
        $second = async(static fn (): Connection => $factory->create(new Request('http://b.test/'), new TimeoutCancellation(2)));
        delay(0.3);
        self::assertSame(0, $idle->closed);
        self::assertSame(1, $inner->created);

        // Idle: closed after the timeout, which hands the slot to the waiter.
        // The idle timer is unreferenced; keep the loop alive as a server would.
        $idle->idle = true;
        $keepAlive = EventLoop::repeat(0.05, static function (): void {
        });
        try {
            $second->await();
        } finally {
            EventLoop::cancel($keepAlive);
        }
        self::assertGreaterThanOrEqual(1, $idle->closed);
        self::assertSame(2, $inner->created);
    }

    public function testRejectsANonPositiveIdleTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GlobalLimitConnectionFactory(new FakeConnectionFactory(fn (Closure $c): Connection => $this->connection($c)), 1, 0.0);
    }

    /**
     * @param Closure(Closure): void $onClose receives the close callback
     */
    private function connection(Closure $onClose): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('onClose')->willReturnCallback($onClose);

        return $connection;
    }
}

/**
 * @internal
 */
final class IdleConnectionState
{
    public bool $idle = false;

    public int $closed = 0;
}

/**
 * @internal
 */
final class FakeConnectionFactory implements ConnectionFactory
{
    public int $created = 0;

    /** @var list<Closure> close callbacks registered per created connection */
    private array $closers = [];

    /**
     * @param Closure(Closure(Closure): void): Connection $connection builds a connection stub
     */
    public function __construct(private readonly Closure $connection, private bool $failFirst = false)
    {
    }

    public function create(Request $request, Cancellation $cancellation): Connection
    {
        if ($this->failFirst) {
            $this->failFirst = false;

            throw new RuntimeException('connect failed');
        }

        ++$this->created;

        return ($this->connection)(function (Closure $closer): void {
            $this->closers[] = $closer;
        });
    }

    /**
     * Simulates the remote end closing the $index-th created connection.
     */
    public function close(int $index): void
    {
        ($this->closers[$index])();
    }
}
