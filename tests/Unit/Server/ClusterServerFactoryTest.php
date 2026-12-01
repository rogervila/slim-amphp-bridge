<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Server;

use Amp\Http\Server\Middleware\CompressionMiddleware;
use Amp\Http\Server\Middleware\ForwardedMiddleware;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;
use Slim\App;
use Slim\Factory\AppFactory;

#[CoversClass(ClusterServerFactory::class)]
final class ClusterServerFactoryTest extends TestCase
{
    public function testNoOptionalMiddlewareByDefault(): void
    {
        self::assertSame([], self::factory(self::settings(), null)->middleware());
    }

    public function testMiddlewareOrderIsForwardedThenLimiterThenCompression(): void
    {
        if (!extension_loaded('zlib')) {
            self::markTestSkipped('ext-zlib is required for the compression middleware.');
        }

        $limiter = new RejectingConcurrencyLimitMiddleware(10);
        $middleware = self::factory(
            self::settings(compression: true, trustedProxies: ['198.51.100.0/24', '127.0.0.1']),
            $limiter,
        )->middleware();

        self::assertCount(3, $middleware);
        self::assertInstanceOf(ForwardedMiddleware::class, $middleware[0]);
        self::assertSame($limiter, $middleware[1], 'the container limiter instance is reused (shared with /metrics)');
        self::assertInstanceOf(CompressionMiddleware::class, $middleware[2]);
    }

    public function testLimiterOnly(): void
    {
        $limiter = new RejectingConcurrencyLimitMiddleware(1);

        self::assertSame([$limiter], self::factory(self::settings(), $limiter)->middleware());
    }

    public function testTrustedProxiesOnly(): void
    {
        $middleware = self::factory(self::settings(trustedProxies: ['192.0.2.0/24']), null)->middleware();

        self::assertCount(1, $middleware);
        self::assertInstanceOf(ForwardedMiddleware::class, $middleware[0]);
    }

    public function testCompressionToggle(): void
    {
        $on = self::factory(self::settings(compression: true), null)->middleware();
        $off = self::factory(self::settings(compression: false), null)->middleware();

        self::assertSame([], $off);
        if (extension_loaded('zlib')) {
            self::assertCount(1, $on);
            self::assertInstanceOf(CompressionMiddleware::class, $on[0]);
        } else {
            self::assertSame([], $on, 'compression is silently skipped without ext-zlib');
        }
    }

    public function testCreateDoesNotStartTheServer(): void
    {
        $server = self::factory(self::settings(connectionLimit: 5), null)->create(0);

        self::assertNull($server->getAddress());
    }

    /**
     * @param list<string>      $trustedProxies
     * @param positive-int|null $connectionLimit
     */
    public static function settings(
        bool $compression = false,
        array $trustedProxies = [],
        ?int $connectionLimit = null,
    ): ServerSettings {
        return new ServerSettings(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            connectionLimit: $connectionLimit,
            concurrencyLimit: null,
            bodySizeLimit: 1_048_576,
            headerSizeLimit: 32_768,
            compression: $compression,
            requestTimeout: 30.0,
            trustedProxies: $trustedProxies,
        );
    }

    private static function factory(ServerSettings $settings, ?RejectingConcurrencyLimitMiddleware $limiter): ClusterServerFactory
    {
        return new ClusterServerFactory($settings, new NullLogger(), self::applicationFactory(), $limiter);
    }

    private static function applicationFactory(): ApplicationFactoryInterface
    {
        return new class () implements ApplicationFactoryInterface {
            public function create(): App
            {
                return AppFactory::create();
            }
        };
    }
}
