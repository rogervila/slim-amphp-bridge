<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Integration;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServer;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;
use Slim\App;
use Slim\Factory\AppFactory;

use function Amp\delay;

/**
 * Boots the factory standalone (no cluster watcher) on a free port and calls
 * it over real HTTP.
 */
#[CoversClass(ClusterServerFactory::class)]
final class ClusterServerFactoryTest extends TestCase
{
    public function testServesRequestsStandaloneThroughTheLimiter(): void
    {
        $limiter = new RejectingConcurrencyLimitMiddleware(4);
        $settings = new ServerSettings(
            host: '127.0.0.1',
            port: 65000,
            workers: 1,
            connectionLimit: 16,
            concurrencyLimit: 4,
            bodySizeLimit: 1_048_576,
            headerSizeLimit: 32_768,
            compression: false,
            requestTimeout: 5.0,
            trustedProxies: ['127.0.0.1'],
        );
        $applicationFactory = new class () implements ApplicationFactoryInterface {
            public function create(): App
            {
                $app = AppFactory::create();
                $app->get('/healthz', static fn ($request, ResponseInterface $response): ResponseInterface
                    => ResponseAs::json($response, ['status' => 'ok']));

                return $app;
            }
        };

        $server = (new ClusterServerFactory($settings, new NullLogger(), $applicationFactory, $limiter))->create(0);
        $server->start();

        try {
            $response = HttpClientBuilder::buildDefault()->request(
                new Request(self::awaitBaseUrl($server) . '/healthz'),
                new TimeoutCancellation(5),
            );

            self::assertSame(200, $response->getStatus());
            self::assertSame('{"status":"ok"}', $response->getBody()->buffer());
            self::assertSame(0, $limiter->inFlight());
            self::assertSame(0, $limiter->rejected());
        } finally {
            $server->stop();
        }

        self::assertNull($server->getAddress());
    }

    private static function awaitBaseUrl(AmphpServer $server): string
    {
        $timeout = new TimeoutCancellation(5);
        while (($address = $server->getAddress()) === null) {
            delay(0.001, cancellation: $timeout);
        }

        return 'http://' . $address;
    }
}
