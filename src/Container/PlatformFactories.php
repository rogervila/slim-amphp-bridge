<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Container;

use Amp\Http\Client\HttpClient;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\Cache\CacheFactory;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\SchemaMap;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbe;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbeFactory;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Health\PoolReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\ReadinessProbe;
use Rogervila\SlimAmphpBridge\HttpClient\HttpClientFactory;
use Rogervila\SlimAmphpBridge\Logging\LoggerFactory;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Server\ConcurrencyLimiterFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;

use function array_keys;

/**
 * Compile-safe factory methods used by {@see PlatformDefinitions}. This is the
 * only place where the platform classes meet {@see PlatformSettings}: every
 * other class receives just the values or settings section it needs, so it
 * can be built by hand without a container.
 *
 * PHP-DI resolves each parameter by its type from the container.
 */
final class PlatformFactories
{
    public static function serverSettings(PlatformSettings $platform): ServerSettings
    {
        return $platform->server;
    }

    public static function httpClientSettings(PlatformSettings $platform): HttpClientSettings
    {
        return $platform->httpClient;
    }

    public static function cacheSettings(PlatformSettings $platform): CacheSettings
    {
        return $platform->cache;
    }

    public static function loggingSettings(PlatformSettings $platform): LoggingSettings
    {
        return $platform->logging;
    }

    public static function healthSettings(PlatformSettings $platform): HealthSettings
    {
        return $platform->health;
    }

    public static function logger(PlatformSettings $platform): LoggerInterface
    {
        return LoggerFactory::create($platform->logging);
    }

    public static function connectionRegistry(PlatformSettings $platform): ConnectionRegistry
    {
        return new ConnectionRegistry($platform->databases);
    }

    public static function schemaMap(PlatformSettings $platform): SchemaMap
    {
        return SchemaMap::fromDatabases($platform->databases);
    }

    public static function cacheFactory(PlatformSettings $platform): CacheFactory
    {
        return new CacheFactory($platform->cache);
    }

    public static function httpClient(HttpClientFactory $factory): HttpClient
    {
        return $factory->create();
    }

    /**
     * One limiter per worker, shared by the server middleware and `/metrics`;
     * null when `APP_CONCURRENCY_LIMIT` is 0.
     */
    public static function concurrencyLimiter(PlatformSettings $platform): ?RejectingConcurrencyLimitMiddleware
    {
        return ConcurrencyLimiterFactory::create($platform->server->concurrencyLimit);
    }

    public static function databaseHealthProbe(PlatformSettings $platform, ConnectionRegistry $registry): DatabaseHealthProbe
    {
        return DatabaseHealthProbeFactory::create($platform->health, $registry);
    }

    /**
     * Probes every configured database, in the sequence they are configured.
     */
    public static function readinessProbe(PlatformSettings $platform, ConnectionRegistry $registry): ReadinessProbe
    {
        return new PoolReadinessProbe(
            $registry,
            array_keys($platform->databases),
            $platform->health->probeTimeout,
            $platform->health->cacheTtl,
        );
    }

    public static function deadlineMiddleware(PlatformSettings $platform): DeadlineMiddleware
    {
        return new DeadlineMiddleware($platform->server->requestTimeout);
    }

    public static function metricsHandler(
        PlatformSettings $platform,
        ?RejectingConcurrencyLimitMiddleware $limiter,
    ): MetricsHandler {
        return new MetricsHandler($limiter, $platform->health->metricsPrefix);
    }

    public static function clusterServerFactory(
        PlatformSettings $platform,
        LoggerInterface $logger,
        ApplicationFactoryInterface $applicationFactory,
        ?RejectingConcurrencyLimitMiddleware $limiter,
    ): ClusterServerFactory {
        return new ClusterServerFactory($platform->server, $logger, $applicationFactory, $limiter);
    }
}
