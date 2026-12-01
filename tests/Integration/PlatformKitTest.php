<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Integration;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\App\SlimApplicationFactory;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServer;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Container\PlatformFactories;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Tests\Support\PlatformFixture;
use Rogervila\SlimAmphpBridge\Tests\Support\RecordingLogger;

use function Amp\delay;

/**
 * The whole platform kit over real HTTP: settings, compiled and uncompiled
 * container, application factory, middleware, health routes and the cluster
 * server factory (standalone, no database).
 */
#[CoversClass(ContainerFactory::class)]
#[CoversClass(PlatformDefinitions::class)]
#[CoversClass(PlatformFactories::class)]
#[CoversClass(SlimApplicationFactory::class)]
final class PlatformKitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = PlatformFixture::tempDir();
    }

    protected function tearDown(): void
    {
        PlatformFixture::removeDir($this->dir);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function compileModes(): iterable
    {
        yield 'uncompiled container' => [false];
        yield 'compiled container' => [true];
    }

    #[DataProvider('compileModes')]
    public function testServesTheApplicationAndTheOperationalEndpoints(bool $compile): void
    {
        $logger = new RecordingLogger();
        $settings = PlatformFixture::settings([
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'APP_COMPILE_CONTAINER' => $compile ? 'true' : 'false',
            'HEALTHZ_DB_CHECK' => 'false',
            'METRICS_PREFIX' => 'acme',
        ]);
        $container = ContainerFactory::create(
            $settings,
            [PlatformDefinitions::definitions(PlatformFixture::routesFile($this->dir))],
            [LoggerInterface::class => $logger],
        );

        $factory = $container->get(ClusterServerFactory::class);
        self::assertInstanceOf(ClusterServerFactory::class, $factory);
        $server = $factory->create(0);
        $server->start();

        try {
            $base = self::awaitBaseUrl($server);
            $client = HttpClientBuilder::buildDefault();

            $healthz = self::get($client, $base . '/healthz');
            self::assertSame(200, $healthz->getStatus());
            self::assertSame('{"status":"ok"}', $healthz->getBody()->buffer());

            $readyz = self::get($client, $base . '/readyz');
            self::assertSame(200, $readyz->getStatus());
            $readyz->getBody()->buffer();

            $metrics = self::get($client, $base . '/metrics');
            self::assertSame(200, $metrics->getStatus());
            $body = $metrics->getBody()->buffer();
            self::assertStringContainsString('acme_up', $body);
            self::assertStringNotContainsString("\napp_", "\n" . $body);

            $hello = self::get($client, $base . '/hello/demo', ['X-Request-Id' => 'demo-request-1']);
            self::assertSame(200, $hello->getStatus());
            self::assertSame('application/json', $hello->getHeader('Content-Type'));
            self::assertSame('{"hello":"demo"}', $hello->getBody()->buffer());
            self::assertSame('demo-request-1', $hello->getHeader('X-Request-Id'));

            $missing = self::get($client, $base . '/missing');
            self::assertSame(404, $missing->getStatus());
            $missing->getBody()->buffer();
            $missingId = $missing->getHeader('X-Request-Id');
            self::assertNotNull($missingId);
        } finally {
            $server->stop();
        }

        $access = [];
        foreach ($logger->withMessage('request') as $record) {
            $path = $record['context']['path'] ?? null;
            self::assertIsString($path);
            $access[$path] = $record['context'];
        }
        self::assertSame(404, $access['/missing']['status'] ?? null);
        self::assertSame($missingId, $access['/missing']['request_id'] ?? null);
        self::assertSame('demo-request-1', $access['/hello/demo']['request_id'] ?? null);
        self::assertSame([], $logger->withMessage('Unhandled error'));
    }

    /**
     * @param array<non-empty-string, string> $headers
     */
    private static function get(HttpClient $client, string $url, array $headers = []): Response
    {
        $request = new Request($url);
        foreach ($headers as $name => $value) {
            $request->setHeader($name, $value);
        }

        return $client->request($request, new TimeoutCancellation(5));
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
