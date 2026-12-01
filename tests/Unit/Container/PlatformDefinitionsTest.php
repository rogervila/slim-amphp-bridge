<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Container;

use Amp\Http\Client\HttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Rogervila\SlimAmphpBridge\App\SlimApplicationFactory;
use Rogervila\SlimAmphpBridge\Cache\CacheFactory;
use Rogervila\SlimAmphpBridge\Clock\Clock;
use Rogervila\SlimAmphpBridge\Clock\SystemClock;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;
use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Container\PlatformFactories;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\SchemaMap;
use Rogervila\SlimAmphpBridge\Health\AlwaysHealthyProbe;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbe;
use Rogervila\SlimAmphpBridge\Health\HealthzHandler;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Health\PoolHealthProbe;
use Rogervila\SlimAmphpBridge\Health\PoolReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\ReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\ReadyzHandler;
use Rogervila\SlimAmphpBridge\HttpClient\HttpClientFactory;
use Rogervila\SlimAmphpBridge\Id\IdGenerator;
use Rogervila\SlimAmphpBridge\Id\RandomIdGenerator;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;
use Rogervila\SlimAmphpBridge\Tests\Support\PlatformFixture;

#[CoversClass(PlatformDefinitions::class)]
#[CoversClass(PlatformFactories::class)]
final class PlatformDefinitionsTest extends TestCase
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
        yield 'uncompiled' => [false];
        yield 'compiled' => [true];
    }

    #[DataProvider('compileModes')]
    public function testResolvesEveryPlatformEntry(bool $compile): void
    {
        $settings = PlatformFixture::settings([
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'APP_COMPILE_CONTAINER' => $compile ? 'true' : 'false',
        ]);
        $container = $this->container($settings);

        $expected = [
            ServerSettings::class => ServerSettings::class,
            HttpClientSettings::class => HttpClientSettings::class,
            CacheSettings::class => CacheSettings::class,
            LoggingSettings::class => LoggingSettings::class,
            HealthSettings::class => HealthSettings::class,
            LoggerInterface::class => LoggerInterface::class,
            ApplicationFactoryInterface::class => SlimApplicationFactory::class,
            Clock::class => SystemClock::class,
            IdGenerator::class => RandomIdGenerator::class,
            ConnectionRegistry::class => ConnectionRegistry::class,
            SchemaMap::class => SchemaMap::class,
            CacheFactory::class => CacheFactory::class,
            HttpClientFactory::class => HttpClientFactory::class,
            HttpClient::class => HttpClient::class,
            RejectingConcurrencyLimitMiddleware::class => RejectingConcurrencyLimitMiddleware::class,
            DeadlineMiddleware::class => DeadlineMiddleware::class,
            DatabaseHealthProbe::class => AlwaysHealthyProbe::class,
            ReadinessProbe::class => PoolReadinessProbe::class,
            HealthzHandler::class => HealthzHandler::class,
            ReadyzHandler::class => ReadyzHandler::class,
            MetricsHandler::class => MetricsHandler::class,
            ClusterServerFactory::class => ClusterServerFactory::class,
        ];

        foreach ($expected as $id => $class) {
            self::assertInstanceOf($class, $container->get($id), $id);
        }

        self::assertSame($settings->server, $container->get(ServerSettings::class));
        self::assertSame($settings->health, $container->get(HealthSettings::class));
        if ($compile) {
            self::assertDirectoryExists($this->dir . '/cache/container');
        }
    }

    public function testServerAndMetricsShareTheConcurrencyLimiter(): void
    {
        $container = $this->container(PlatformFixture::settings(['APP_CONCURRENCY_LIMIT' => '7']));
        $limiter = $container->get(RejectingConcurrencyLimitMiddleware::class);
        self::assertInstanceOf(RejectingConcurrencyLimitMiddleware::class, $limiter);

        $server = $container->get(ClusterServerFactory::class);
        self::assertInstanceOf(ClusterServerFactory::class, $server);
        $limiters = array_values(array_filter(
            $server->middleware(),
            static fn (object $middleware): bool => $middleware instanceof RejectingConcurrencyLimitMiddleware,
        ));
        self::assertSame([$limiter], $limiters);

        $metrics = $container->get(MetricsHandler::class);
        self::assertInstanceOf(MetricsHandler::class, $metrics);
        self::assertSame($limiter, (new ReflectionProperty(MetricsHandler::class, 'limiter'))->getValue($metrics));
        self::assertSame('acme', (new ReflectionProperty(MetricsHandler::class, 'prefix'))->getValue($metrics));
    }

    public function testADisabledConcurrencyLimitResolvesToNull(): void
    {
        $container = $this->container(PlatformFixture::settings(['APP_CONCURRENCY_LIMIT' => '0']));

        self::assertNull($container->get(RejectingConcurrencyLimitMiddleware::class));
        $server = $container->get(ClusterServerFactory::class);
        self::assertInstanceOf(ClusterServerFactory::class, $server);
        self::assertSame([], $server->middleware());
        $metrics = $container->get(MetricsHandler::class);
        self::assertInstanceOf(MetricsHandler::class, $metrics);
        self::assertNull((new ReflectionProperty(MetricsHandler::class, 'limiter'))->getValue($metrics));
    }

    public function testProbesFollowTheConfiguredDatabases(): void
    {
        $databases = [];
        foreach (['main', 'reports'] as $name) {
            $databases[$name] = EnvSettings::database(
                new Env([
                    'DB_HOST' => 'db.invalid',
                    'DB_USER' => 'app',
                    'DB_PASSWORD' => 'secret',
                ]),
                'DB',
                $name,
            );
        }
        $settings = PlatformFixture::settings([
            'HEALTHZ_DB_CHECK' => 'true',
            'HEALTHZ_DB' => 'main',
            'HEALTH_PROBE_TIMEOUT' => '1.5',
        ], $databases);
        $container = $this->container($settings);

        self::assertInstanceOf(PoolHealthProbe::class, $container->get(DatabaseHealthProbe::class));
        $readiness = $container->get(ReadinessProbe::class);
        self::assertInstanceOf(PoolReadinessProbe::class, $readiness);
        self::assertSame(['main', 'reports'], (new ReflectionProperty(PoolReadinessProbe::class, 'pools'))->getValue($readiness));
        self::assertSame(1.5, (new ReflectionProperty(PoolReadinessProbe::class, 'timeout'))->getValue($readiness));

        $schemas = $container->get(SchemaMap::class);
        self::assertInstanceOf(SchemaMap::class, $schemas);
        self::assertSame('reports', $schemas->schema('reports'));
    }

    public function testTheRequestDeadlineFollowsTheServerSettings(): void
    {
        $container = $this->container(PlatformFixture::settings(['APP_REQUEST_TIMEOUT' => '2.5']));
        $deadline = $container->get(DeadlineMiddleware::class);
        self::assertInstanceOf(DeadlineMiddleware::class, $deadline);

        self::assertSame(2.5, (new ReflectionProperty(DeadlineMiddleware::class, 'timeout'))->getValue($deadline));
    }

    public function testTheApplicationFactoryUsesTheRoutesFile(): void
    {
        $routes = PlatformFixture::routesFile($this->dir);
        $factory = $this->container(PlatformFixture::settings(), $routes)->get(ApplicationFactoryInterface::class);

        self::assertInstanceOf(SlimApplicationFactory::class, $factory);
        self::assertSame($routes, (new ReflectionProperty(SlimApplicationFactory::class, 'routesFile'))->getValue($factory));
    }

    private function container(PlatformSettings $settings, ?string $routes = null): ContainerInterface
    {
        return ContainerFactory::create($settings, [
            PlatformDefinitions::definitions($routes ?? PlatformFixture::routesFile($this->dir)),
        ]);
    }
}
