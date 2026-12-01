<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseSettings::class)]
final class DatabaseSettingsTest extends TestCase
{
    public function testSqlModeDefaultsToNullSoTheServerModeIsKept(): void
    {
        $settings = new DatabaseSettings(
            host: 'db.example.test',
            port: 3306,
            user: 'reader',
            password: new Secret('secret'),
            schema: 'app',
            maxConnections: 4,
            idleTimeout: 60,
            connectTimeout: 3.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
        );

        self::assertNull($settings->sqlMode);
    }

    public function testExplicitSqlModeIsKeptVerbatim(): void
    {
        self::assertSame('', self::withSqlMode('')->sqlMode);
        self::assertSame('STRICT_TRANS_TABLES', self::withSqlMode('STRICT_TRANS_TABLES')->sqlMode);
    }

    public function testQueueLimitDefaultsToFourTimesThePoolSize(): void
    {
        self::assertSame(16, self::withLimits(null, null)->effectiveQueueLimit());
        self::assertSame(0, self::withLimits(0, null)->effectiveQueueLimit());
        self::assertSame(7, self::withLimits(7, null)->effectiveQueueLimit());
        self::assertSame(250, self::withLimits(null, 250)->maxExecutionTime);
    }

    public function testRejectsANegativeQueueLimit(): void
    {
        $this->expectException(ConfigException::class);
        self::withLimits(-1, null);
    }

    public function testRejectsANonPositiveMaxExecutionTime(): void
    {
        $this->expectException(ConfigException::class);
        self::withLimits(null, 0);
    }

    private static function withLimits(?int $queueLimit, ?int $maxExecutionTime): DatabaseSettings
    {
        return new DatabaseSettings(
            host: 'db.example.test',
            port: 3306,
            user: 'reader',
            password: new Secret('secret'),
            schema: 'app',
            maxConnections: 4,
            idleTimeout: 60,
            connectTimeout: 3.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
            queueLimit: $queueLimit,
            maxExecutionTime: $maxExecutionTime,
        );
    }

    private static function withSqlMode(string $sqlMode): DatabaseSettings
    {
        return new DatabaseSettings(
            host: 'db.example.test',
            port: 3306,
            user: 'reader',
            password: new Secret('secret'),
            schema: 'app',
            maxConnections: 4,
            idleTimeout: 60,
            connectTimeout: 3.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
            sqlMode: $sqlMode,
        );
    }
}
