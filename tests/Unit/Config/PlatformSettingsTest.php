<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;
use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;

#[CoversClass(PlatformSettings::class)]
final class PlatformSettingsTest extends TestCase
{
    public function testEnvironmentPredicates(): void
    {
        self::assertSame(['production', 'development', 'test'], PlatformSettings::ENVIRONMENTS);

        self::assertTrue(self::platform('production')->isProduction());
        self::assertFalse(self::platform('production')->isTesting());
        self::assertTrue(self::platform('test')->isTesting());
        self::assertFalse(self::platform('test')->isProduction());
        self::assertFalse(self::platform('development')->isProduction());
        self::assertFalse(self::platform('development')->isTesting());
    }

    public function testRejectsAnUnknownEnvironment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('staging');
        self::platform('staging');
    }

    public function testDatabaseLookup(): void
    {
        $main = self::database();
        $platform = self::platform('test', ['main' => $main]);

        self::assertSame($main, $platform->database('main'));
        self::assertSame(['main' => $main], $platform->databases());

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('reports');
        $platform->database('reports');
    }

    public function testHealthCheckDatabaseMustBeConfigured(): void
    {
        $health = new HealthSettings(databaseCheck: true, probeDatabase: 'main');

        self::assertTrue(self::platform('test', ['main' => self::database()], $health)->health->databaseCheck);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('main');
        self::platform('test', ['reports' => self::database()], $health);
    }

    /**
     * @param array<string, DatabaseSettings> $databases
     */
    private static function platform(string $environment, array $databases = [], ?HealthSettings $health = null): PlatformSettings
    {
        return new PlatformSettings(
            environment: $environment,
            debug: false,
            cacheDir: 'var/cache',
            compileContainer: false,
            timezone: new DateTimeZone('UTC'),
            server: new ServerSettings('127.0.0.1', 0, 1, null, null, 1024, 1024, false, 1.0, []),
            httpClient: new HttpClientSettings(1, 1, 1.0, 1.0, 1.0),
            cache: new CacheSettings(1, 1),
            logging: new LoggingSettings('info', LoggingSettings::FORMAT_JSON, null, 1),
            health: $health ?? new HealthSettings(),
            databases: $databases,
        );
    }

    private static function database(): DatabaseSettings
    {
        return new DatabaseSettings(
            '127.0.0.1',
            3306,
            'reader',
            new Secret('unused'),
            'shop',
            1,
            1,
            1.0,
            'utf8mb4',
            'utf8mb4_unicode_ci',
            null,
            '',
        );
    }
}
