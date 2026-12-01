<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use DateTimeZone;
use Exception;

/**
 * Builds the platform settings objects from environment variables, with
 * documented names and defaults (see the README "Configuration" table).
 *
 * Every default can be changed by the application with
 * {@see Env::withDefaults()} before calling a builder, and every database is
 * read from its own `<PREFIX>_*` variables, so an application keeps full
 * control of its variable names and defaults:
 *
 * ```php
 * $env = Env::fromGlobals()->withDefaults(['APP_TIMEZONE' => 'Europe/Berlin']);
 * $platform = EnvSettings::platform($env, databases: ['main' => EnvSettings::database($env, 'DB_MAIN', 'app')]);
 * ```
 */
final class EnvSettings
{
    /** Allowed MySQL session `time_zone` spelling (+00:00, SYSTEM, Europe/Berlin). */
    public const TIME_ZONE_PATTERN = '/^[A-Za-z0-9_\/+:\-]+$/D';

    /**
     * `APP_ENV` (production|development|test, default production), `APP_DEBUG`
     * (default: not production), `APP_CACHE_DIR`, `APP_COMPILE_CONTAINER`
     * (default: production), `APP_TIMEZONE` (default UTC) plus every section
     * builder below.
     *
     * @param array<string, DatabaseSettings> $databases
     * @param string                          $defaultCacheDir used when APP_CACHE_DIR is unset
     */
    public static function platform(Env $env, array $databases = [], string $defaultCacheDir = 'var/cache'): PlatformSettings
    {
        $environment = self::environment($env);
        $isProduction = $environment === PlatformSettings::ENV_PRODUCTION;

        return new PlatformSettings(
            environment: $environment,
            debug: $env->bool('APP_DEBUG', !$isProduction),
            cacheDir: $env->string('APP_CACHE_DIR', $defaultCacheDir),
            compileContainer: $env->bool('APP_COMPILE_CONTAINER', $isProduction),
            timezone: self::timezone($env),
            server: self::server($env),
            httpClient: self::httpClient($env),
            cache: self::cache($env),
            logging: self::logging($env),
            health: self::health($env),
            databases: $databases,
        );
    }

    public static function environment(Env $env): string
    {
        $environment = $env->string('APP_ENV', PlatformSettings::ENV_PRODUCTION);
        if (!in_array($environment, PlatformSettings::ENVIRONMENTS, true)) {
            throw ConfigException::notOneOf('APP_ENV', $environment, PlatformSettings::ENVIRONMENTS);
        }

        return $environment;
    }

    public static function timezone(Env $env, string $key = 'APP_TIMEZONE'): DateTimeZone
    {
        $name = $env->string($key, 'UTC');
        try {
            return new DateTimeZone($name);
        } catch (Exception) {
            throw ConfigException::invalid($key, "unknown time zone {$name}");
        }
    }

    /**
     * `APP_HOST` 0.0.0.0, `APP_PORT` 1337, `APP_WORKERS` (CPU cores when
     * amphp/cluster is installed, else 1), `APP_CONNECTION_LIMIT` 10000 and
     * `APP_CONCURRENCY_LIMIT` 1000 (both per worker, `0` = off),
     * `APP_BODY_SIZE_LIMIT` 2097152, `APP_HEADER_SIZE_LIMIT` 32768,
     * `APP_COMPRESSION` false, `APP_REQUEST_TIMEOUT` 30 s, `TRUSTED_PROXIES`
     * (comma-separated CIDRs, default none).
     */
    public static function server(Env $env): ServerSettings
    {
        $port = $env->int('APP_PORT', 1337);
        if ($port < 0 || $port > 65535) {
            throw ConfigException::invalid('APP_PORT', 'must be between 0 and 65535');
        }

        $requestTimeout = $env->float('APP_REQUEST_TIMEOUT', 30.0);
        if ($requestTimeout <= 0.0) {
            throw ConfigException::invalid('APP_REQUEST_TIMEOUT', 'must be a positive number of seconds');
        }

        return new ServerSettings(
            host: $env->string('APP_HOST', '0.0.0.0'),
            port: $port,
            workers: self::positiveInt($env, 'APP_WORKERS', self::cpuCores()),
            connectionLimit: self::optionalLimit($env, 'APP_CONNECTION_LIMIT', 10_000),
            concurrencyLimit: self::optionalLimit($env, 'APP_CONCURRENCY_LIMIT', 1_000),
            bodySizeLimit: self::positiveInt($env, 'APP_BODY_SIZE_LIMIT', 2_097_152),
            headerSizeLimit: self::positiveInt($env, 'APP_HEADER_SIZE_LIMIT', 32_768),
            compression: $env->bool('APP_COMPRESSION', false),
            requestTimeout: $requestTimeout,
            trustedProxies: $env->list('TRUSTED_PROXIES'),
        );
    }

    /**
     * `HTTP_MAX_CONNECTIONS` 100, `HTTP_MAX_CONNECTIONS_PER_HOST` 20,
     * `HTTP_CONNECT_TIMEOUT` 5 s, `HTTP_TRANSFER_TIMEOUT` 30 s,
     * `HTTP_INACTIVITY_TIMEOUT` 30 s, `HTTP_IDLE_TIMEOUT` 10 s (idle keep-alive
     * connections are closed after it, which frees their `HTTP_MAX_CONNECTIONS`
     * slot).
     */
    public static function httpClient(Env $env): HttpClientSettings
    {
        return new HttpClientSettings(
            maxConnections: self::positiveInt($env, 'HTTP_MAX_CONNECTIONS', 100),
            maxConnectionsPerHost: self::positiveInt($env, 'HTTP_MAX_CONNECTIONS_PER_HOST', 20),
            connectTimeout: $env->float('HTTP_CONNECT_TIMEOUT', 5.0),
            transferTimeout: $env->float('HTTP_TRANSFER_TIMEOUT', 30.0),
            inactivityTimeout: $env->float('HTTP_INACTIVITY_TIMEOUT', 30.0),
            idleTimeout: self::positiveSeconds($env, 'HTTP_IDLE_TIMEOUT', 10.0),
        );
    }

    /**
     * `<PREFIX>_TTL` 3600 s and `<PREFIX>_SIZE_LIMIT` 10000 entries
     * (prefix `CACHE` by default).
     */
    public static function cache(Env $env, string $prefix = 'CACHE'): CacheSettings
    {
        return new CacheSettings(
            ttl: self::positiveInt($env, $prefix . '_TTL', 3600),
            sizeLimit: self::positiveInt($env, $prefix . '_SIZE_LIMIT', 10_000),
        );
    }

    /**
     * `LOG_LEVEL` info, `LOG_FORMAT` json|line (json), `LOG_FILE` (none),
     * `LOG_RETENTION_DAYS` 7, `LOG_CHANNEL` app.
     */
    public static function logging(Env $env): LoggingSettings
    {
        $format = $env->string('LOG_FORMAT', LoggingSettings::FORMAT_JSON);
        if ($format !== LoggingSettings::FORMAT_JSON && $format !== LoggingSettings::FORMAT_LINE) {
            throw ConfigException::notOneOf('LOG_FORMAT', $format, LoggingSettings::FORMATS);
        }

        $level = strtolower($env->string('LOG_LEVEL', 'info'));
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
        if (!in_array($level, $levels, true)) {
            throw ConfigException::notOneOf('LOG_LEVEL', $level, $levels);
        }

        return new LoggingSettings(
            level: $level,
            format: $format,
            file: $env->stringOrNull('LOG_FILE'),
            retentionDays: self::positiveInt($env, 'LOG_RETENTION_DAYS', 7),
            channel: $env->string('LOG_CHANNEL', 'app'),
        );
    }

    /**
     * `HEALTHZ_DB_CHECK` false, `HEALTHZ_DB` (logical database `/healthz`
     * pings), `HEALTH_PROBE_TIMEOUT` 2 s, `HEALTH_CACHE_TTL` 1 s (0 = no
     * result caching; running probes are still shared), `METRICS_ENABLED` true,
     * `METRICS_PREFIX` app.
     */
    public static function health(Env $env): HealthSettings
    {
        $databaseCheck = $env->bool('HEALTHZ_DB_CHECK', false);
        $probeDatabase = $env->stringOrNull('HEALTHZ_DB');
        if ($databaseCheck && $probeDatabase === null) {
            throw ConfigException::missing('HEALTHZ_DB');
        }

        $timeout = $env->float('HEALTH_PROBE_TIMEOUT', 2.0);
        if ($timeout <= 0.0) {
            throw ConfigException::invalid('HEALTH_PROBE_TIMEOUT', 'must be a positive number of seconds');
        }

        $cacheTtl = $env->float('HEALTH_CACHE_TTL', 1.0);
        if ($cacheTtl < 0.0) {
            throw ConfigException::invalid('HEALTH_CACHE_TTL', 'must be 0 or a positive number of seconds');
        }

        $prefix = $env->string('METRICS_PREFIX', 'app');
        if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $prefix) !== 1) {
            throw ConfigException::invalid('METRICS_PREFIX', 'must be a valid Prometheus metric name prefix');
        }

        return new HealthSettings(
            databaseCheck: $databaseCheck,
            probeDatabase: $probeDatabase,
            probeTimeout: $timeout,
            metricsEnabled: $env->bool('METRICS_ENABLED', true),
            metricsPrefix: $prefix,
            cacheTtl: $cacheTtl,
        );
    }

    /**
     * One MySQL database from `<PREFIX>_*`: `_HOST`, `_USER`, `_PASSWORD`
     * (required), `_PORT` 3306, `_SCHEMA` ($defaultSchema), `_POOL_MAX` 8,
     * `_POOL_IDLE` 60 s, `_CONNECT_TIMEOUT` 3 s, `_CHARSET` utf8mb4,
     * `_COLLATION` utf8mb4_unicode_ci, `_SQL_MODE` (falls back to
     * `$defaultSqlMode`; null keeps the server mode), `_TIME_ZONE` (falls back
     * to `$sessionTimeZoneKey`, default `DB_SESSION_TIME_ZONE`; unset keeps the
     * server zone), `_POOL_QUEUE` (statements allowed to wait for a pooled
     * connection, default `_POOL_MAX` x 4, `0` = reject when every connection
     * is busy), `_MAX_EXECUTION_TIME` (session `max_execution_time` in ms;
     * unset keeps the server value). Time zones are validated here so a bad
     * value fails at boot.
     *
     * {@see Env} treats an empty variable as unset, so an empty `_SQL_MODE`
     * cannot clear the server mode. Pass `$defaultSqlMode = ''` to select an
     * empty session sql_mode; a non-empty `_SQL_MODE` still wins over it.
     */
    public static function database(
        Env $env,
        string $prefix,
        string $defaultSchema,
        string $sessionTimeZoneKey = 'DB_SESSION_TIME_ZONE',
        ?string $defaultSqlMode = null,
    ): DatabaseSettings {
        $port = $env->int($prefix . '_PORT', 3306);
        if ($port < 0 || $port > 65535) {
            throw ConfigException::invalid($prefix . '_PORT', 'must be between 0 and 65535');
        }

        return new DatabaseSettings(
            host: $env->string($prefix . '_HOST'),
            port: $port,
            user: $env->string($prefix . '_USER'),
            password: $env->secret($prefix . '_PASSWORD'),
            schema: $env->string($prefix . '_SCHEMA', $defaultSchema),
            maxConnections: self::positiveInt($env, $prefix . '_POOL_MAX', 8),
            idleTimeout: self::positiveInt($env, $prefix . '_POOL_IDLE', 60),
            connectTimeout: $env->float($prefix . '_CONNECT_TIMEOUT', 3.0),
            charset: $env->string($prefix . '_CHARSET', 'utf8mb4'),
            collation: $env->string($prefix . '_COLLATION', 'utf8mb4_unicode_ci'),
            timeZone: self::timeZoneOrNull($env, $prefix . '_TIME_ZONE') ?? self::timeZoneOrNull($env, $sessionTimeZoneKey),
            sqlMode: $env->stringOrNull($prefix . '_SQL_MODE') ?? $defaultSqlMode,
            queueLimit: self::nonNegativeIntOrNull($env, $prefix . '_POOL_QUEUE'),
            maxExecutionTime: self::positiveIntOrNull($env, $prefix . '_MAX_EXECUTION_TIME'),
        );
    }

    /**
     * A number of seconds > 0.
     */
    public static function positiveSeconds(Env $env, string $key, float $default): float
    {
        $value = $env->float($key, $default);
        if ($value <= 0.0) {
            throw ConfigException::invalid($key, 'must be a positive number of seconds');
        }

        return $value;
    }

    /**
     * An optional integer >= 0; unset is null.
     *
     * @return int<0, max>|null
     */
    public static function nonNegativeIntOrNull(Env $env, string $key): ?int
    {
        $value = $env->intOrNull($key);
        if ($value !== null && $value < 0) {
            throw ConfigException::invalid($key, 'must be 0 or a positive integer');
        }

        return $value;
    }

    /**
     * An optional integer >= 1; unset is null.
     *
     * @return positive-int|null
     */
    public static function positiveIntOrNull(Env $env, string $key): ?int
    {
        $value = $env->intOrNull($key);
        if ($value !== null && $value < 1) {
            throw ConfigException::invalid($key, 'must be a positive integer');
        }

        return $value;
    }

    /**
     * A per-worker limit: `0` switches it off (null), negative is an error.
     *
     * @return positive-int|null
     */
    public static function optionalLimit(Env $env, string $key, int $default): ?int
    {
        $value = $env->intOrNull($key) ?? $default;
        if ($value < 0) {
            throw ConfigException::invalid($key, 'must be 0 (disabled) or a positive integer');
        }

        return $value === 0 ? null : $value;
    }

    /**
     * A MySQL session time zone, validated against {@see TIME_ZONE_PATTERN}.
     */
    public static function timeZoneOrNull(Env $env, string $key): ?string
    {
        $value = $env->stringOrNull($key);
        if ($value !== null && preg_match(self::TIME_ZONE_PATTERN, $value) !== 1) {
            throw ConfigException::invalid($key, 'a MySQL time zone such as +00:00, SYSTEM or Europe/Berlin');
        }

        return $value;
    }

    /**
     * @return positive-int
     */
    public static function positiveInt(Env $env, string $key, int $default): int
    {
        $value = $env->int($key, $default);
        if ($value < 1) {
            throw ConfigException::invalid($key, 'must be a positive integer');
        }

        return $value;
    }

    /**
     * @return positive-int
     */
    private static function cpuCores(): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return max(1, (int) getenv('NUMBER_OF_PROCESSORS'));
        }

        if (function_exists('Amp\\Cluster\\countCpuCores')) {
            return max(1, \Amp\Cluster\countCpuCores());
        }

        return 1;
    }
}
