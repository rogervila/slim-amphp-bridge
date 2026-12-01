<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Container;

use Amp\Http\Client\HttpClient;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\App\SlimApplicationFactory;
use Rogervila\SlimAmphpBridge\Cache\CacheFactory;
use Rogervila\SlimAmphpBridge\Clock\Clock;
use Rogervila\SlimAmphpBridge\Clock\SystemClock;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\SchemaMap;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbe;
use Rogervila\SlimAmphpBridge\Health\HealthzHandler;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Health\ReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\ReadyzHandler;
use Rogervila\SlimAmphpBridge\HttpClient\HttpClientFactory;
use Rogervila\SlimAmphpBridge\Id\IdGenerator;
use Rogervila\SlimAmphpBridge\Id\RandomIdGenerator;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;

use function DI\autowire;
use function DI\factory;

/**
 * The platform's PHP-DI definitions, for {@see ContainerFactory}:
 *
 * ```php
 * $container = ContainerFactory::create($platform, [
 *     PlatformDefinitions::definitions(__DIR__ . '/routes.php'),
 *     __DIR__ . '/container.php', // the application's own definitions (may override any entry)
 * ]);
 * ```
 *
 * Every definition is compile-safe (no closures, no objects). Entries whose
 * optional package is missing (amphp/http-client, amphp/mysql, monolog,
 * amphp/cluster…) fail only when they are resolved, never at build time.
 */
final class PlatformDefinitions
{
    /**
     * @param string $routesFile PHP file returning `callable(\Slim\App): void`
     *                           (see {@see SlimApplicationFactory})
     *
     * @return array<string, mixed>
     */
    public static function definitions(string $routesFile): array
    {
        return [
            // Settings sections, for application classes that need one.
            ServerSettings::class => factory([PlatformFactories::class, 'serverSettings']),
            HttpClientSettings::class => factory([PlatformFactories::class, 'httpClientSettings']),
            CacheSettings::class => factory([PlatformFactories::class, 'cacheSettings']),
            LoggingSettings::class => factory([PlatformFactories::class, 'loggingSettings']),
            HealthSettings::class => factory([PlatformFactories::class, 'healthSettings']),

            LoggerInterface::class => factory([PlatformFactories::class, 'logger']),
            ApplicationFactoryInterface::class => autowire(SlimApplicationFactory::class)
                ->constructorParameter('routesFile', $routesFile),

            Clock::class => autowire(SystemClock::class),
            IdGenerator::class => autowire(RandomIdGenerator::class),
            ConnectionRegistry::class => factory([PlatformFactories::class, 'connectionRegistry']),
            SchemaMap::class => factory([PlatformFactories::class, 'schemaMap']),
            CacheFactory::class => factory([PlatformFactories::class, 'cacheFactory']),
            HttpClientFactory::class => autowire(HttpClientFactory::class),
            HttpClient::class => factory([PlatformFactories::class, 'httpClient']),

            // One limiter per worker, shared by the server and /metrics (null when disabled).
            RejectingConcurrencyLimitMiddleware::class => factory([PlatformFactories::class, 'concurrencyLimiter']),
            DeadlineMiddleware::class => factory([PlatformFactories::class, 'deadlineMiddleware']),

            DatabaseHealthProbe::class => factory([PlatformFactories::class, 'databaseHealthProbe']),
            ReadinessProbe::class => factory([PlatformFactories::class, 'readinessProbe']),
            HealthzHandler::class => autowire(HealthzHandler::class),
            ReadyzHandler::class => autowire(ReadyzHandler::class),
            MetricsHandler::class => factory([PlatformFactories::class, 'metricsHandler']),

            ClusterServerFactory::class => factory([PlatformFactories::class, 'clusterServerFactory']),
        ];
    }
}
