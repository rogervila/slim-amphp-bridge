<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Database;

use Amp\CancelledException;
use Amp\Mysql\MysqlResult;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\Db;
use Rogervila\SlimAmphpBridge\Database\PoolQueueFullException;
use Rogervila\SlimAmphpBridge\Database\SchemaMap;
use Rogervila\SlimAmphpBridge\Database\SessionConnector;
use Rogervila\SlimAmphpBridge\Health\PoolHealthProbe;
use Rogervila\SlimAmphpBridge\Health\PoolReadinessProbe;
use Rogervila\SlimAmphpBridge\Testing\DockerMysql;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

/**
 * Session initialisation and pooling against a real MySQL 8.0: the disposable
 * docker-compose service only (DockerMysql refuses any non-local host). The
 * whole class is skipped when that server is not reachable.
 *
 *   docker compose up -d --wait mysql && vendor/bin/phpunit --group database
 */
#[Group('database')]
#[CoversClass(ConnectionRegistry::class)]
#[CoversClass(SchemaMap::class)]
#[CoversClass(SessionConnector::class)]
#[CoversClass(PoolHealthProbe::class)]
#[CoversClass(PoolReadinessProbe::class)]
#[CoversClass(Db::class)]
final class ConnectionRegistryTest extends TestCase
{
    private const NAMES = ['reports', 'analytics', 'archive'];

    private ?ConnectionRegistry $registry = null;

    public static function setUpBeforeClass(): void
    {
        if (!(new DockerMysql())->available()) {
            self::markTestSkipped('Test MySQL not reachable; run `docker compose up -d --wait mysql`.');
        }
    }

    protected function tearDown(): void
    {
        $this->registry?->close();
    }

    public function testSessionKeepsTheServerSqlModeByDefault(): void
    {
        $row = $this->registry()->pool('reports')
            ->query('SELECT @@GLOBAL.sql_mode AS g, @@SESSION.sql_mode AS s')->fetchRow();

        self::assertIsArray($row);
        self::assertIsString($row['g']);
        // The test server runs the MySQL 8 default, which is not empty.
        self::assertStringContainsString('ONLY_FULL_GROUP_BY', $row['g']);
        self::assertSame($row['g'], $row['s']);
    }

    public function testExplicitEmptySqlModeClearsTheServerMode(): void
    {
        $registry = $this->registry(['reports' => self::docker()->databaseSettings(sqlMode: '')]);

        $row = $registry->pool('reports')->query('SELECT @@SESSION.sql_mode AS s')->fetchRow();

        self::assertSame('', $row['s'] ?? null);
    }

    public function testConfiguredSqlModeIsApplied(): void
    {
        $registry = $this->registry(['reports' => self::docker()->databaseSettings(sqlMode: 'STRICT_TRANS_TABLES')]);

        $row = $registry->pool('reports')->query('SELECT @@SESSION.sql_mode AS s')->fetchRow();

        self::assertSame('STRICT_TRANS_TABLES', $row['s'] ?? null);
    }

    public function testTimeZoneIsInheritedUnlessConfigured(): void
    {
        $inherited = $this->registry()->pool('reports')->query('SELECT @@SESSION.time_zone AS tz')->fetchRow();
        self::assertSame('SYSTEM', $inherited['tz'] ?? null);

        $this->registry?->close();
        $configured = $this->registry(['reports' => self::docker()->databaseSettings(timeZone: '+00:00')])
            ->pool('reports')->query('SELECT @@SESSION.time_zone AS tz')->fetchRow();
        self::assertSame('+00:00', $configured['tz'] ?? null);
    }

    public function testCharsetIsUtf8mb4AndRoundTripsAccents(): void
    {
        $pool = $this->registry()->pool('analytics');
        $row = $pool->query('SELECT @@SESSION.character_set_client AS c, @@SESSION.character_set_results AS r')->fetchRow();
        self::assertSame('utf8mb4', $row['c'] ?? null);
        self::assertSame('utf8mb4', $row['r'] ?? null);

        $text = "Crème brûlée, naïve: 71 \u{20AC}";
        $echo = $pool->execute('SELECT ? AS t', [$text])->fetchRow();
        self::assertSame($text, $echo['t'] ?? null);
    }

    public function testSchemaQualifiedQueryThroughTheSchemaMap(): void
    {
        $databases = self::docker()->databases(self::NAMES);
        $map = SchemaMap::fromDatabases($databases);
        $pool = $this->registry($databases)->pool('archive');

        $pool->query($map->qualify('DROP TABLE IF EXISTS {archive}.registry_probe'));
        $pool->query($map->qualify(
            'CREATE TABLE {archive}.registry_probe (id INT PRIMARY KEY, txt VARCHAR(40)) CHARACTER SET latin1',
        ));
        $pool->execute($map->qualify('INSERT INTO {archive}.registry_probe VALUES (?, ?)'), [1, 'Café']);

        $row = $pool->execute($map->qualify('SELECT txt FROM {archive}.registry_probe WHERE id = ?'), [1])->fetchRow();
        $pool->query($map->qualify('DROP TABLE {archive}.registry_probe'));

        // A latin1 column read by a utf8mb4 session comes back as UTF-8.
        self::assertSame('Café', $row['txt'] ?? null);
    }

    public function testLogicalDatabasesOnTheSameCredentialShareOnePool(): void
    {
        $registry = $this->registry(['archive' => self::docker()->databaseSettings(sqlMode: 'STRICT_TRANS_TABLES')]);

        self::assertSame($registry->pool('reports'), $registry->pool('analytics'));
        self::assertNotSame($registry->pool('reports'), $registry->pool('archive'), 'different session settings');
    }

    public function testThePoolServesConcurrentQueriesInParallel(): void
    {
        $pool = $this->registry()->pool('analytics');
        $pool->query('SELECT 1');

        $start = hrtime(true);
        await([
            async(static fn () => $pool->query('SELECT SLEEP(0.2)')),
            async(static fn () => $pool->query('SELECT SLEEP(0.2)')),
            async(static fn () => $pool->query('SELECT SLEEP(0.2)')),
        ]);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        self::assertLessThan(450.0, $elapsedMs, 'three 200 ms queries must overlap');
        delay(0);
    }

    public function testHealthAndReadinessProbesReachTheDatabase(): void
    {
        $registry = $this->registry();

        (new PoolHealthProbe($registry, 2.0, 'reports'))->check();
        $checks = (new PoolReadinessProbe($registry, self::NAMES, 2.0))->check();

        self::assertSame(['reports' => true, 'analytics' => true, 'archive' => true], $checks);
    }

    public function testDbHelperBoundsAHungQueryWithTheCancellation(): void
    {
        $pool = $this->registry()->pool('reports');

        $start = hrtime(true);
        try {
            Db::query($pool, 'SELECT SLEEP(2)', new TimeoutCancellation(0.2));
            self::fail('Expected CancelledException');
        } catch (CancelledException) {
        }
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        self::assertLessThan(1000.0, $elapsedMs, 'the caller must not wait for the hung query');
        // Let the orphaned query finish so tearDown closes an idle pool.
        delay(2.0);
    }

    public function testHealthProbeFailsInsteadOfHangingWhenThePoolIsExhausted(): void
    {
        // The first logical name requested sets the size of its shared pool.
        $registry = $this->registry(['analytics' => self::docker()->databaseSettings(maxConnections: 1)]);
        $pool = $registry->pool('analytics');

        // Occupy the only connection.
        $busy = async(static fn () => $pool->query('SELECT SLEEP(1.5)'));
        delay(0.1);

        $start = hrtime(true);
        try {
            (new PoolHealthProbe($registry, 0.3, 'analytics'))->check();
            self::fail('Expected the probe to time out');
        } catch (CancelledException) {
        }
        self::assertLessThan(1000.0, (hrtime(true) - $start) / 1_000_000);

        $busy->await();
    }

    public function testACancelledStatementWaitingAtTheGateNeverRuns(): void
    {
        $registry = $this->registry(['analytics' => self::docker()->databaseSettings(maxConnections: 1)]);
        $pool = $registry->pool('analytics');
        $gate = $registry->gate('analytics');
        $pool->query('DROP TABLE IF EXISTS gate_probe');
        $pool->query('CREATE TABLE gate_probe (id INT PRIMARY KEY)');

        try {
            // Occupy the only connection through the gate.
            $busy = async(static fn (): MysqlResult => Db::query($pool, 'SELECT SLEEP(0.8)', new NullCancellation(), $gate));
            delay(0.1);

            try {
                Db::execute($pool, 'INSERT INTO gate_probe VALUES (?)', [1], new TimeoutCancellation(0.1), $gate);
                self::fail('Expected CancelledException');
            } catch (CancelledException) {
            }

            // Reading every row hands the connection and the gate slot back.
            self::drain($busy->await());
            delay(0.3);

            $rows = iterator_to_array(Db::query($pool, 'SELECT COUNT(*) AS n FROM gate_probe', new TimeoutCancellation(2), $gate));
            self::assertSame([['n' => 0]], $rows, 'the abandoned INSERT must never reach the server');
            self::assertSame(0, $gate->running());
        } finally {
            $pool->query('DROP TABLE IF EXISTS gate_probe');
        }
    }

    public function testAFullGateQueueRejectsImmediately(): void
    {
        $registry = $this->registry(['analytics' => self::docker()->databaseSettings(maxConnections: 1, queueLimit: 0)]);
        $pool = $registry->pool('analytics');
        $gate = $registry->gate('analytics');
        $busy = async(static fn (): MysqlResult => Db::query($pool, 'SELECT SLEEP(0.5)', new NullCancellation(), $gate));
        delay(0.05);

        $start = hrtime(true);
        try {
            Db::query($pool, 'SELECT 1', new TimeoutCancellation(2), $gate);
            self::fail('Expected PoolQueueFullException');
        } catch (PoolQueueFullException) {
        }

        self::assertLessThan(100.0, (hrtime(true) - $start) / 1_000_000);
        self::drain($busy->await());
    }

    public function testMaxExecutionTimeIsAppliedOnConnect(): void
    {
        $registry = $this->registry(['analytics' => self::docker()->databaseSettings(maxExecutionTime: 1234, timeZone: '+00:00')]);

        $row = $registry->pool('analytics')
            ->query('SELECT @@SESSION.max_execution_time AS t, @@SESSION.time_zone AS z')
            ->fetchRow();

        self::assertSame(1234, (int) ($row['t'] ?? 0));
        self::assertSame('+00:00', $row['z'] ?? null);
    }

    public function testReadinessReportsAnUnreachableDatabaseWithoutThrowing(): void
    {
        $registry = $this->registry(['archive' => self::docker()->databaseSettings(port: 1)]);

        $checks = (new PoolReadinessProbe($registry, self::NAMES, 2.0))->check();

        self::assertFalse($checks['archive']);
        self::assertTrue($checks['reports']);
    }

    /**
     * Reads every row, which hands the pooled connection and its gate slot back.
     */
    private static function drain(mixed $result): void
    {
        self::assertInstanceOf(MysqlResult::class, $result);
        foreach ($result as $_) {
        }
    }

    private static function docker(): DockerMysql
    {
        return new DockerMysql();
    }

    /**
     * @param array<string, DatabaseSettings> $overrides logical name => settings replacing the default
     */
    private function registry(array $overrides = []): ConnectionRegistry
    {
        return $this->registry = new ConnectionRegistry(array_merge(self::docker()->databases(self::NAMES), $overrides));
    }
}
