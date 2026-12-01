<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Database;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use Rogervila\SlimAmphpBridge\Database\SchemaMap;

#[CoversClass(SchemaMap::class)]
final class SchemaMapTest extends TestCase
{
    public function testQualifyReplacesPlaceholdersWithBacktickedSchema(): void
    {
        $map = new SchemaMap(['reports' => 'reports_2025', 'analytics' => 'app-analytics']);

        self::assertSame(
            'SELECT a FROM `reports_2025`.items JOIN `app-analytics`.events',
            $map->qualify('SELECT a FROM {reports}.items JOIN {analytics}.events'),
        );
    }

    public function testQualifyLeavesNonPlaceholderBracesUntouched(): void
    {
        $map = new SchemaMap(['reports' => 'reports_2025']);

        self::assertSame(
            "SELECT 1 FROM `reports_2025`.items WHERE ref REGEXP '^[0-9]{2}' AND note <> '{abc}' AND x REGEXP 'a{1,3}'",
            $map->qualify("SELECT 1 FROM {reports}.items WHERE ref REGEXP '^[0-9]{2}' AND note <> '{abc}' AND x REGEXP 'a{1,3}'"),
        );
    }

    public function testQualifyThrowsOnUnknownPlaceholder(): void
    {
        $map = new SchemaMap(['reports' => 'reports_2025']);

        $this->expectException(InvalidArgumentException::class);
        $map->qualify('SELECT 1 FROM {nope}.x');
    }

    public function testConstructorRejectsInvalidSchemaIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SchemaMap(['x' => 'bad schema; DROP']);
    }

    public function testFromDatabasesMapsEveryLogicalDatabaseToItsSchema(): void
    {
        $map = SchemaMap::fromDatabases([
            'reports' => self::database('reports_2025'),
            'analytics' => self::database('app-analytics'),
        ]);

        self::assertSame('reports_2025', $map->schema('reports'));
        self::assertSame('app-analytics', $map->schema('analytics'));
    }

    public function testFromDatabasesRejectsAnInvalidConfiguredSchema(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SchemaMap::fromDatabases(['reports' => self::database('x`; DROP')]);
    }

    public function testFromDatabasesWithNoDatabasesYieldsAnEmptyMap(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SchemaMap::fromDatabases([])->schema('reports');
    }

    private static function database(string $schema): DatabaseSettings
    {
        return new DatabaseSettings(
            host: '127.0.0.1',
            port: 3306,
            user: 'app',
            password: new Secret('secret'),
            schema: $schema,
            maxConnections: 2,
            idleTimeout: 60,
            connectTimeout: 1.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: null,
            sqlMode: '',
        );
    }
}
