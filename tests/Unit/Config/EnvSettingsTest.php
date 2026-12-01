<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;

#[CoversClass(EnvSettings::class)]
final class EnvSettingsTest extends TestCase
{
    private const PASSWORD = 'pa55-w0rd-value';

    public function testEnvironmentDefaultsToProductionAndValidates(): void
    {
        self::assertSame('production', EnvSettings::environment(new Env([])));
        self::assertSame('test', EnvSettings::environment(new Env(['APP_ENV' => 'test'])));
        self::assertSame('development', EnvSettings::environment(new Env(['APP_ENV' => 'development'])));

        $this->expectConfigError('APP_ENV');
        EnvSettings::environment(new Env(['APP_ENV' => 'staging']));
    }

    public function testTimezoneDefaultsToUtcAndValidates(): void
    {
        self::assertSame('UTC', EnvSettings::timezone(new Env([]))->getName());
        self::assertSame('Europe/Berlin', EnvSettings::timezone(new Env(['APP_TIMEZONE' => 'Europe/Berlin']))->getName());
        self::assertSame('Asia/Tokyo', EnvSettings::timezone(new Env(['TZ_KEY' => 'Asia/Tokyo']), 'TZ_KEY')->getName());
        self::assertSame(
            'America/New_York',
            EnvSettings::timezone((new Env([]))->withDefaults(['APP_TIMEZONE' => 'America/New_York']))->getName(),
        );

        $this->expectConfigError('APP_TIMEZONE');
        EnvSettings::timezone(new Env(['APP_TIMEZONE' => 'Mars/Olympus']));
    }

    public function testServerDefaults(): void
    {
        $server = EnvSettings::server(new Env([]));

        self::assertSame('0.0.0.0', $server->host);
        self::assertSame(1337, $server->port);
        self::assertGreaterThanOrEqual(1, $server->workers);
        self::assertSame(10_000, $server->connectionLimit);
        self::assertSame(1_000, $server->concurrencyLimit);
        self::assertSame(2_097_152, $server->bodySizeLimit);
        self::assertSame(32_768, $server->headerSizeLimit);
        self::assertFalse($server->compression);
        self::assertSame(30.0, $server->requestTimeout);
        self::assertSame([], $server->trustedProxies);
    }

    public function testServerOverrides(): void
    {
        $server = EnvSettings::server(new Env([
            'APP_HOST' => '127.0.0.1',
            'APP_PORT' => '8080',
            'APP_WORKERS' => '3',
            'APP_CONNECTION_LIMIT' => '50',
            'APP_CONCURRENCY_LIMIT' => '5',
            'APP_BODY_SIZE_LIMIT' => '1024',
            'APP_HEADER_SIZE_LIMIT' => '512',
            'APP_COMPRESSION' => 'true',
            'APP_REQUEST_TIMEOUT' => '2.5',
            'TRUSTED_PROXIES' => '198.51.100.0/24, 192.0.2.0/24',
        ]));

        self::assertSame('127.0.0.1', $server->host);
        self::assertSame(8080, $server->port);
        self::assertSame(3, $server->workers);
        self::assertSame(50, $server->connectionLimit);
        self::assertSame(5, $server->concurrencyLimit);
        self::assertSame(1024, $server->bodySizeLimit);
        self::assertSame(512, $server->headerSizeLimit);
        self::assertTrue($server->compression);
        self::assertSame(2.5, $server->requestTimeout);
        self::assertSame(['198.51.100.0/24', '192.0.2.0/24'], $server->trustedProxies);
    }

    public function testServerDefaultsCanBeChangedWithDefaults(): void
    {
        $server = EnvSettings::server((new Env([]))->withDefaults(['APP_PORT' => 9000, 'APP_CONCURRENCY_LIMIT' => 0]));

        self::assertSame(9000, $server->port);
        self::assertNull($server->concurrencyLimit);
    }

    public function testZeroDisablesTheLimits(): void
    {
        $server = EnvSettings::server(new Env(['APP_CONNECTION_LIMIT' => '0', 'APP_CONCURRENCY_LIMIT' => '0']));

        self::assertNull($server->connectionLimit);
        self::assertNull($server->concurrencyLimit);
        self::assertNull(EnvSettings::optionalLimit(new Env(['X' => '0']), 'X', 5));
        self::assertSame(5, EnvSettings::optionalLimit(new Env([]), 'X', 5));
        self::assertSame(7, EnvSettings::optionalLimit(new Env(['X' => '7']), 'X', 5));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidServer(): iterable
    {
        yield 'negative connection limit' => [['APP_CONNECTION_LIMIT' => '-1'], 'APP_CONNECTION_LIMIT'];
        yield 'negative concurrency limit' => [['APP_CONCURRENCY_LIMIT' => '-5'], 'APP_CONCURRENCY_LIMIT'];
        yield 'non-integer concurrency limit' => [['APP_CONCURRENCY_LIMIT' => 'many'], 'APP_CONCURRENCY_LIMIT'];
        yield 'port too large' => [['APP_PORT' => '70000'], 'APP_PORT'];
        yield 'negative port' => [['APP_PORT' => '-1'], 'APP_PORT'];
        yield 'zero workers' => [['APP_WORKERS' => '0'], 'APP_WORKERS'];
        yield 'zero body limit' => [['APP_BODY_SIZE_LIMIT' => '0'], 'APP_BODY_SIZE_LIMIT'];
        yield 'negative header limit' => [['APP_HEADER_SIZE_LIMIT' => '-2'], 'APP_HEADER_SIZE_LIMIT'];
        yield 'zero request timeout' => [['APP_REQUEST_TIMEOUT' => '0'], 'APP_REQUEST_TIMEOUT'];
        yield 'non-numeric request timeout' => [['APP_REQUEST_TIMEOUT' => 'soon'], 'APP_REQUEST_TIMEOUT'];
        yield 'invalid compression flag' => [['APP_COMPRESSION' => 'maybe'], 'APP_COMPRESSION'];
    }

    /**
     * @param array<string, string> $vars
     */
    #[DataProvider('invalidServer')]
    public function testInvalidServerValuesThrowNamingTheVariable(array $vars, string $key): void
    {
        $this->expectConfigError($key);
        EnvSettings::server(new Env($vars));
    }

    public function testHttpClientDefaultsAndOverrides(): void
    {
        $defaults = EnvSettings::httpClient(new Env([]));
        self::assertSame(100, $defaults->maxConnections);
        self::assertSame(20, $defaults->maxConnectionsPerHost);
        self::assertSame(5.0, $defaults->connectTimeout);
        self::assertSame(30.0, $defaults->transferTimeout);
        self::assertSame(30.0, $defaults->inactivityTimeout);

        $custom = EnvSettings::httpClient(new Env([
            'HTTP_MAX_CONNECTIONS' => '10',
            'HTTP_MAX_CONNECTIONS_PER_HOST' => '2',
            'HTTP_CONNECT_TIMEOUT' => '1',
            'HTTP_TRANSFER_TIMEOUT' => '4.5',
            'HTTP_INACTIVITY_TIMEOUT' => '6',
        ]));
        self::assertSame(10, $custom->maxConnections);
        self::assertSame(2, $custom->maxConnectionsPerHost);
        self::assertSame(1.0, $custom->connectTimeout);
        self::assertSame(4.5, $custom->transferTimeout);
        self::assertSame(6.0, $custom->inactivityTimeout);

        $this->expectConfigError('HTTP_MAX_CONNECTIONS_PER_HOST');
        EnvSettings::httpClient(new Env(['HTTP_MAX_CONNECTIONS_PER_HOST' => '0']));
    }

    public function testCacheDefaultsOverridesAndPrefix(): void
    {
        $defaults = EnvSettings::cache(new Env([]));
        self::assertSame(3600, $defaults->ttl);
        self::assertSame(10_000, $defaults->sizeLimit);

        $custom = EnvSettings::cache(new Env(['CACHE_TTL' => '60', 'CACHE_SIZE_LIMIT' => '5']));
        self::assertSame(60, $custom->ttl);
        self::assertSame(5, $custom->sizeLimit);

        $prefixed = EnvSettings::cache(new Env(['LOOKUP_TTL' => '10', 'CACHE_TTL' => '99']), 'LOOKUP');
        self::assertSame(10, $prefixed->ttl);
        self::assertSame(10_000, $prefixed->sizeLimit);

        $this->expectConfigError('LOOKUP_SIZE_LIMIT');
        EnvSettings::cache(new Env(['LOOKUP_SIZE_LIMIT' => '-1']), 'LOOKUP');
    }

    public function testLoggingDefaultsAndOverrides(): void
    {
        $defaults = EnvSettings::logging(new Env([]));
        self::assertSame('info', $defaults->level);
        self::assertSame(LoggingSettings::FORMAT_JSON, $defaults->format);
        self::assertNull($defaults->file);
        self::assertSame(7, $defaults->retentionDays);
        self::assertSame('app', $defaults->channel);

        $custom = EnvSettings::logging(new Env([
            'LOG_LEVEL' => 'WARNING',
            'LOG_FORMAT' => 'line',
            'LOG_FILE' => '/tmp/app.log',
            'LOG_RETENTION_DAYS' => '3',
            'LOG_CHANNEL' => 'acme',
        ]));
        self::assertSame('warning', $custom->level);
        self::assertSame(LoggingSettings::FORMAT_LINE, $custom->format);
        self::assertSame('/tmp/app.log', $custom->file);
        self::assertSame(3, $custom->retentionDays);
        self::assertSame('acme', $custom->channel);
    }

    public function testInvalidLogLevelThrows(): void
    {
        $this->expectConfigError('LOG_LEVEL');
        EnvSettings::logging(new Env(['LOG_LEVEL' => 'verbose']));
    }

    public function testInvalidLogFormatThrows(): void
    {
        $this->expectConfigError('LOG_FORMAT');
        EnvSettings::logging(new Env(['LOG_FORMAT' => 'xml']));
    }

    public function testInvalidRetentionThrows(): void
    {
        $this->expectConfigError('LOG_RETENTION_DAYS');
        EnvSettings::logging(new Env(['LOG_RETENTION_DAYS' => '0']));
    }

    public function testHealthDefaultsAndOverrides(): void
    {
        $defaults = EnvSettings::health(new Env([]));
        self::assertFalse($defaults->databaseCheck);
        self::assertNull($defaults->probeDatabase);
        self::assertSame(2.0, $defaults->probeTimeout);
        self::assertTrue($defaults->metricsEnabled);
        self::assertSame('app', $defaults->metricsPrefix);

        $custom = EnvSettings::health(new Env([
            'HEALTHZ_DB_CHECK' => 'true',
            'HEALTHZ_DB' => 'main',
            'HEALTH_PROBE_TIMEOUT' => '0.5',
            'METRICS_ENABLED' => 'false',
            'METRICS_PREFIX' => 'acme',
        ]));
        self::assertTrue($custom->databaseCheck);
        self::assertSame('main', $custom->probeDatabase);
        self::assertSame(0.5, $custom->probeTimeout);
        self::assertFalse($custom->metricsEnabled);
        self::assertSame('acme', $custom->metricsPrefix);
    }

    public function testHealthzDbIsRequiredWhenTheCheckIsOn(): void
    {
        $this->expectConfigError('HEALTHZ_DB');
        EnvSettings::health(new Env(['HEALTHZ_DB_CHECK' => '1']));
    }

    public function testHealthzDbIsOptionalWhenTheCheckIsOff(): void
    {
        self::assertSame('main', EnvSettings::health(new Env(['HEALTHZ_DB' => 'main']))->probeDatabase);
    }

    public function testInvalidHealthProbeTimeoutThrows(): void
    {
        $this->expectConfigError('HEALTH_PROBE_TIMEOUT');
        EnvSettings::health(new Env(['HEALTH_PROBE_TIMEOUT' => '-1']));
    }

    public function testInvalidMetricsPrefixThrows(): void
    {
        $this->expectConfigError('METRICS_PREFIX');
        EnvSettings::health(new Env(['METRICS_PREFIX' => '9-lives']));
    }

    public function testDatabaseDefaultsUseThePrefix(): void
    {
        $db = EnvSettings::database(self::dbEnv('DB_MAIN'), 'DB_MAIN', 'shop');

        self::assertSame('db.example.test', $db->host);
        self::assertSame(3306, $db->port);
        self::assertSame('reader', $db->user);
        self::assertSame(self::PASSWORD, $db->password->reveal());
        self::assertSame('shop', $db->schema);
        self::assertSame(8, $db->maxConnections);
        self::assertSame(60, $db->idleTimeout);
        self::assertSame(3.0, $db->connectTimeout);
        self::assertSame('utf8mb4', $db->charset);
        self::assertSame('utf8mb4_unicode_ci', $db->collation);
        self::assertNull($db->timeZone);
        self::assertNull($db->sqlMode, 'keeps the server sql_mode');
    }

    public function testDatabaseOverrides(): void
    {
        $db = EnvSettings::database(self::dbEnv('DB_REPORTS', [
            'DB_REPORTS_PORT' => '3307',
            'DB_REPORTS_SCHEMA' => 'reporting',
            'DB_REPORTS_POOL_MAX' => '4',
            'DB_REPORTS_POOL_IDLE' => '30',
            'DB_REPORTS_CONNECT_TIMEOUT' => '1.5',
            'DB_REPORTS_CHARSET' => 'latin1',
            'DB_REPORTS_COLLATION' => 'latin1_swedish_ci',
            'DB_REPORTS_TIME_ZONE' => 'SYSTEM',
            'DB_REPORTS_SQL_MODE' => 'STRICT_TRANS_TABLES',
        ]), 'DB_REPORTS', 'shop');

        self::assertSame(3307, $db->port);
        self::assertSame('reporting', $db->schema);
        self::assertSame(4, $db->maxConnections);
        self::assertSame(30, $db->idleTimeout);
        self::assertSame(1.5, $db->connectTimeout);
        self::assertSame('latin1', $db->charset);
        self::assertSame('latin1_swedish_ci', $db->collation);
        self::assertSame('SYSTEM', $db->timeZone);
        self::assertSame('STRICT_TRANS_TABLES', $db->sqlMode);
    }

    public function testDatabaseSqlModeFallsBackToTheCallerDefault(): void
    {
        $empty = EnvSettings::database(self::dbEnv('DB_MAIN'), 'DB_MAIN', 'shop', defaultSqlMode: '');
        self::assertSame('', $empty->sqlMode);

        $strict = EnvSettings::database(self::dbEnv('DB_MAIN'), 'DB_MAIN', 'shop', defaultSqlMode: 'STRICT_ALL_TABLES');
        self::assertSame('STRICT_ALL_TABLES', $strict->sqlMode);
    }

    public function testDatabaseSqlModeFromTheEnvironmentWinsOverTheCallerDefault(): void
    {
        $env = self::dbEnv('DB_MAIN', ['DB_MAIN_SQL_MODE' => 'STRICT_TRANS_TABLES']);

        $db = EnvSettings::database($env, 'DB_MAIN', 'shop', defaultSqlMode: '');

        self::assertSame('STRICT_TRANS_TABLES', $db->sqlMode);
    }

    public function testEmptySqlModeVariableCountsAsUnset(): void
    {
        $env = self::dbEnv('DB_MAIN', ['DB_MAIN_SQL_MODE' => '']);

        self::assertNull(EnvSettings::database($env, 'DB_MAIN', 'shop')->sqlMode);
        self::assertSame('', EnvSettings::database($env, 'DB_MAIN', 'shop', defaultSqlMode: '')->sqlMode);
    }

    public function testDatabaseSessionTimeZoneFallsBackToTheSharedKey(): void
    {
        $shared = self::dbEnv('DB_MAIN', ['DB_SESSION_TIME_ZONE' => '+00:00']);
        self::assertSame('+00:00', EnvSettings::database($shared, 'DB_MAIN', 'shop')->timeZone);

        $own = self::dbEnv('DB_MAIN', ['DB_SESSION_TIME_ZONE' => '+00:00', 'DB_MAIN_TIME_ZONE' => 'Europe/Berlin']);
        self::assertSame('Europe/Berlin', EnvSettings::database($own, 'DB_MAIN', 'shop')->timeZone);

        $customKey = self::dbEnv('DB_MAIN', ['DB_SESSION_TIME_ZONE' => '+00:00', 'SESSION_TZ' => '+02:00']);
        self::assertSame('+02:00', EnvSettings::database($customKey, 'DB_MAIN', 'shop', 'SESSION_TZ')->timeZone);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTimeZones(): iterable
    {
        yield 'own key' => ['DB_MAIN_TIME_ZONE', "+00:00'; DROP TABLE x; --"];
        yield 'shared key' => ['DB_SESSION_TIME_ZONE', 'Europe Berlin'];
    }

    #[DataProvider('invalidTimeZones')]
    public function testDatabaseTimeZoneIsValidated(string $key, string $value): void
    {
        $this->expectConfigError($key);
        EnvSettings::database(self::dbEnv('DB_MAIN', [$key => $value]), 'DB_MAIN', 'shop');
    }

    public function testTimeZoneOrNull(): void
    {
        self::assertNull(EnvSettings::timeZoneOrNull(new Env([]), 'TZ'));
        self::assertSame('-05:30', EnvSettings::timeZoneOrNull(new Env(['TZ' => '-05:30']), 'TZ'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredDatabaseVariables(): iterable
    {
        yield 'host' => ['DB_MAIN_HOST'];
        yield 'user' => ['DB_MAIN_USER'];
        yield 'password' => ['DB_MAIN_PASSWORD'];
    }

    #[DataProvider('requiredDatabaseVariables')]
    public function testRequiredDatabaseVariablesThrowNamingTheVariable(string $missing): void
    {
        $vars = [
            'DB_MAIN_HOST' => 'db.example.test',
            'DB_MAIN_USER' => 'reader',
            'DB_MAIN_PASSWORD' => self::PASSWORD,
        ];
        unset($vars[$missing]);

        $this->expectConfigError($missing);
        EnvSettings::database(new Env($vars), 'DB_MAIN', 'shop');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDatabaseValues(): iterable
    {
        yield 'port' => ['DB_MAIN_PORT', '99999'];
        yield 'non-integer port' => ['DB_MAIN_PORT', 'abc'];
        yield 'pool max' => ['DB_MAIN_POOL_MAX', '0'];
        yield 'pool idle' => ['DB_MAIN_POOL_IDLE', '-1'];
        yield 'connect timeout' => ['DB_MAIN_CONNECT_TIMEOUT', 'fast'];
    }

    #[DataProvider('invalidDatabaseValues')]
    public function testInvalidDatabaseValuesNeverLeakThePassword(string $key, string $value): void
    {
        try {
            EnvSettings::database(self::dbEnv('DB_MAIN', [$key => $value]), 'DB_MAIN', 'shop');
            self::fail('Expected a ConfigException');
        } catch (ConfigException $exception) {
            self::assertStringContainsString($key, $exception->getMessage());
            self::assertStringNotContainsString(self::PASSWORD, $exception->getMessage());
        }
    }

    public function testPositiveInt(): void
    {
        self::assertSame(4, EnvSettings::positiveInt(new Env([]), 'N', 4));
        self::assertSame(9, EnvSettings::positiveInt(new Env(['N' => '9']), 'N', 4));

        $this->expectConfigError('N');
        EnvSettings::positiveInt(new Env(['N' => '0']), 'N', 4);
    }

    public function testPlatformDefaults(): void
    {
        $platform = EnvSettings::platform(new Env([]));

        self::assertSame(PlatformSettings::ENV_PRODUCTION, $platform->environment);
        self::assertTrue($platform->isProduction());
        self::assertFalse($platform->debug);
        self::assertTrue($platform->compileContainer);
        self::assertSame('var/cache', $platform->cacheDir);
        self::assertSame('UTC', $platform->timezone->getName());
        self::assertSame([], $platform->databases());
    }

    public function testPlatformInDevelopmentWithDatabasesAndOverrides(): void
    {
        $env = self::dbEnv('DB_MAIN', [
            'APP_ENV' => 'development',
            'APP_CACHE_DIR' => '/tmp/cache',
            'HEALTHZ_DB_CHECK' => 'true',
            'HEALTHZ_DB' => 'main',
        ]);
        $main = EnvSettings::database($env, 'DB_MAIN', 'shop');

        $platform = EnvSettings::platform($env, ['main' => $main], 'ignored');

        self::assertSame(PlatformSettings::ENV_DEVELOPMENT, $platform->environment);
        self::assertTrue($platform->debug);
        self::assertFalse($platform->compileContainer);
        self::assertSame('/tmp/cache', $platform->cacheDir);
        self::assertSame($main, $platform->database('main'));
        self::assertTrue($platform->health->databaseCheck);
    }

    public function testPlatformUsesTheGivenDefaultCacheDirAndExplicitFlags(): void
    {
        $platform = EnvSettings::platform(
            new Env(['APP_ENV' => 'production', 'APP_DEBUG' => 'true', 'APP_COMPILE_CONTAINER' => 'false']),
            defaultCacheDir: 'storage/cache',
        );

        self::assertSame('storage/cache', $platform->cacheDir);
        self::assertTrue($platform->debug);
        self::assertFalse($platform->compileContainer);
    }

    public function testPlatformRejectsAHealthCheckOnAnUnknownDatabase(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('main');
        EnvSettings::platform(new Env(['HEALTHZ_DB_CHECK' => 'true', 'HEALTHZ_DB' => 'main']));
    }

    public function testPoolQueueAndMaxExecutionTimeDefaultsAndOverrides(): void
    {
        $defaults = EnvSettings::database(self::dbEnv('DB_MAIN'), 'DB_MAIN', 'app');
        self::assertNull($defaults->queueLimit);
        self::assertSame(32, $defaults->effectiveQueueLimit(), '_POOL_MAX 8 x 4');
        self::assertNull($defaults->maxExecutionTime);

        $custom = EnvSettings::database(
            self::dbEnv('DB_MAIN', ['DB_MAIN_POOL_QUEUE' => '0', 'DB_MAIN_MAX_EXECUTION_TIME' => '1500']),
            'DB_MAIN',
            'app',
        );
        self::assertSame(0, $custom->effectiveQueueLimit());
        self::assertSame(1500, $custom->maxExecutionTime);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidDatabaseLimits(): iterable
    {
        yield 'negative queue' => [['DB_MAIN_POOL_QUEUE' => '-1'], 'DB_MAIN_POOL_QUEUE'];
        yield 'non-integer queue' => [['DB_MAIN_POOL_QUEUE' => 'lots'], 'DB_MAIN_POOL_QUEUE'];
        yield 'zero execution time' => [['DB_MAIN_MAX_EXECUTION_TIME' => '0'], 'DB_MAIN_MAX_EXECUTION_TIME'];
        yield 'fractional execution time' => [['DB_MAIN_MAX_EXECUTION_TIME' => '1.5'], 'DB_MAIN_MAX_EXECUTION_TIME'];
    }

    /**
     * @param array<string, string> $extra
     */
    #[DataProvider('invalidDatabaseLimits')]
    public function testInvalidDatabaseLimitsThrowNamingTheVariable(array $extra, string $key): void
    {
        $this->expectConfigError($key);
        EnvSettings::database(self::dbEnv('DB_MAIN', $extra), 'DB_MAIN', 'app');
    }

    public function testATimeZoneWithATrailingNewlineIsRejected(): void
    {
        $this->expectConfigError('DB_MAIN_TIME_ZONE');
        EnvSettings::database(self::dbEnv('DB_MAIN', ['DB_MAIN_TIME_ZONE' => "UTC\n"]), 'DB_MAIN', 'app');
    }

    public function testHealthCacheTtlDefaultAndOverride(): void
    {
        self::assertSame(1.0, EnvSettings::health(new Env([]))->cacheTtl);
        self::assertSame(0.0, EnvSettings::health(new Env(['HEALTH_CACHE_TTL' => '0']))->cacheTtl);
        self::assertSame(2.5, EnvSettings::health(new Env(['HEALTH_CACHE_TTL' => '2.5']))->cacheTtl);

        $this->expectConfigError('HEALTH_CACHE_TTL');
        EnvSettings::health(new Env(['HEALTH_CACHE_TTL' => '-1']));
    }

    public function testHttpIdleTimeoutDefaultAndOverride(): void
    {
        self::assertSame(10.0, EnvSettings::httpClient(new Env([]))->idleTimeout);
        self::assertSame(3.0, EnvSettings::httpClient(new Env(['HTTP_IDLE_TIMEOUT' => '3']))->idleTimeout);

        $this->expectConfigError('HTTP_IDLE_TIMEOUT');
        EnvSettings::httpClient(new Env(['HTTP_IDLE_TIMEOUT' => '0']));
    }

    /**
     * @param array<string, string> $extra
     */
    private static function dbEnv(string $prefix, array $extra = []): Env
    {
        return new Env([
            $prefix . '_HOST' => 'db.example.test',
            $prefix . '_USER' => 'reader',
            $prefix . '_PASSWORD' => self::PASSWORD,
        ] + $extra);
    }

    private function expectConfigError(string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($key);
    }
}
