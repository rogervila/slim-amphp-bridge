<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;

/**
 * Pools are created lazily and never connect on construction, so the pool
 * keying can be checked without a server (127.0.0.1:9 is never contacted).
 */
#[CoversClass(ConnectionRegistry::class)]
final class ConnectionRegistryTest extends TestCase
{
    public function testUnknownLogicalNameIsAConfigurationError(): void
    {
        $registry = new ConnectionRegistry(['reports' => self::database()]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('No database connection configured under the logical name: analytics');
        $registry->pool('analytics');
    }

    public function testSameCredentialAndSessionSettingsShareOnePoolWhateverTheSchema(): void
    {
        $registry = new ConnectionRegistry([
            'reports' => self::database(schema: 'reports'),
            'analytics' => self::database(schema: 'analytics', maxConnections: 9),
        ]);

        self::assertSame($registry->pool('reports'), $registry->pool('analytics'));
        self::assertSame($registry->pool('reports'), $registry->pool('reports'));
        $registry->close();
    }

    public function testDifferentCredentialOrSessionSettingsGetSeparatePools(): void
    {
        $registry = new ConnectionRegistry([
            'base' => self::database(),
            'user' => self::database(user: 'other'),
            'password' => self::database(password: 'other'),
            'zone' => self::database(timeZone: '+00:00'),
            'mode' => self::database(sqlMode: 'STRICT_TRANS_TABLES'),
            'empty-mode' => self::database(sqlMode: ''),
        ]);

        $pools = array_map($registry->pool(...), ['base', 'user', 'password', 'zone', 'mode', 'empty-mode']);

        // 'base' keeps the server mode (null), which must not share a pool with ''.
        self::assertCount(6, array_unique(array_map('spl_object_id', $pools)));
        $registry->close();
    }

    public function testCloseForgetsPoolsSoTheyAreRecreatedOnDemand(): void
    {
        $registry = new ConnectionRegistry(['reports' => self::database()]);
        $first = $registry->pool('reports');

        $registry->close();

        self::assertTrue($first->isClosed());
        self::assertNotSame($first, $registry->pool('reports'));
        $registry->close();
    }

    public function testLogicalNamesOnOnePoolShareOneGateSizedFromTheFirstName(): void
    {
        $registry = new ConnectionRegistry([
            'reports' => self::database(schema: 'reports', maxConnections: 3, queueLimit: 5),
            'analytics' => self::database(schema: 'analytics', maxConnections: 9),
            'other' => self::database(user: 'other'),
        ]);

        $gate = $registry->gate('reports');
        self::assertSame($gate, $registry->gate('analytics'));
        self::assertNotSame($gate, $registry->gate('other'));
        self::assertSame(3, $gate->maxConcurrent);
        self::assertSame(5, $gate->queueLimit);
        self::assertSame(8, $registry->gate('other')->queueLimit, 'default: maxConnections x 4');
    }

    public function testPoolKeyIdentifiesTheSharedPoolWithoutRevealingThePassword(): void
    {
        $registry = new ConnectionRegistry([
            'reports' => self::database(schema: 'reports', password: 'hunter2'),
            'analytics' => self::database(schema: 'analytics', password: 'hunter2'),
            'other' => self::database(user: 'other', password: 'hunter2'),
            'limited' => self::database(password: 'hunter2', maxExecutionTime: 500),
        ]);

        self::assertSame($registry->poolKey('reports'), $registry->poolKey('analytics'));
        self::assertNotSame($registry->poolKey('reports'), $registry->poolKey('other'));
        self::assertNotSame($registry->poolKey('reports'), $registry->poolKey('limited'));
        self::assertStringNotContainsString('hunter2', $registry->poolKey('reports'));
        self::assertStringNotContainsString('other', $registry->poolKey('other'));
    }

    public function testGateOfAnUnknownNameIsAConfigurationError(): void
    {
        $this->expectException(ConfigException::class);
        (new ConnectionRegistry([]))->gate('missing');
    }

    /**
     * @param positive-int $maxConnections
     */
    private static function database(
        string $schema = 'app',
        string $user = 'app',
        string $password = 'secret',
        ?string $timeZone = null,
        ?string $sqlMode = null,
        int $maxConnections = 2,
        ?int $queueLimit = null,
        ?int $maxExecutionTime = null,
    ): DatabaseSettings {
        return new DatabaseSettings(
            host: '127.0.0.1',
            port: 9,
            user: $user,
            password: new Secret($password),
            schema: $schema,
            maxConnections: $maxConnections,
            idleTimeout: 60,
            connectTimeout: 0.1,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: $timeZone,
            sqlMode: $sqlMode,
            queueLimit: $queueLimit,
            maxExecutionTime: $maxExecutionTime,
        );
    }
}
