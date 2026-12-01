<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use Amp\Mysql\MysqlConfig;
use Amp\Mysql\MysqlConnectionPool;
use Amp\Socket\ConnectContext;
use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;

/**
 * Lazily creates and owns one bounded {@see MysqlConnectionPool} per server
 * credential. A pool is per server credential, not per schema: queries are
 * schema-qualified through {@see SchemaMap}, so several logical databases on
 * one server share a pool. One registry per worker (container singleton);
 * never shared between workers.
 */
final class ConnectionRegistry
{
    /** @var array<string, MysqlConnectionPool> keyed by credential + session settings */
    private array $pools = [];

    /** @var array<string, PoolGate> keyed like $pools */
    private array $gates = [];

    /**
     * @param array<string, DatabaseSettings> $databases logical name => settings
     */
    public function __construct(private readonly array $databases)
    {
    }

    /**
     * @throws ConfigException when no database is configured under $name
     */
    public function pool(string $name): MysqlConnectionPool
    {
        $database = $this->database($name);

        return $this->pools[self::key($database)] ??= $this->createPool($database);
    }

    /**
     * The admission gate of the pool behind $name, shared by every logical
     * name on that pool. Pass it to {@see Db::execute()} / {@see Db::query()}
     * so waiting for a connection is cancellable and bounded:
     *
     * ```php
     * Db::execute($registry->pool('main'), $sql, $params, $cancellation, $registry->gate('main'));
     * ```
     *
     * Sized from the first logical name requested on the pool: `maxConnections`
     * running statements and {@see DatabaseSettings::effectiveQueueLimit()}
     * waiting ones.
     *
     * @throws ConfigException when no database is configured under $name
     */
    public function gate(string $name): PoolGate
    {
        $database = $this->database($name);

        return $this->gates[self::key($database)] ??= new PoolGate(
            $database->maxConnections,
            $database->effectiveQueueLimit(),
        );
    }

    /**
     * An opaque identifier of the pool behind $name: two logical names with
     * the same key share one pool (and one gate). Never contains the password.
     *
     * @throws ConfigException when no database is configured under $name
     */
    public function poolKey(string $name): string
    {
        return hash('xxh128', self::key($this->database($name)));
    }

    private function database(string $name): DatabaseSettings
    {
        return $this->databases[$name] ?? throw ConfigException::unknownDatabase($name);
    }

    /**
     * Two logical databases share a pool when they reach the same server with
     * the same credential and session settings. The default schema is NOT
     * part of the key: repositories always schema-qualify. The pool
     * of the first logical name requested sets the size/idle values.
     */
    private static function key(DatabaseSettings $database): string
    {
        return implode("\0", [
            $database->host,
            (string) $database->port,
            $database->user,
            hash('xxh128', $database->password->reveal()),
            $database->charset,
            $database->collation,
            $database->timeZone ?? '',
            // Prefixed so "keep the server mode" (null) and "empty mode" ('')
            // never share a pool.
            $database->sqlMode === null ? 'n' : 's' . $database->sqlMode,
            (string) $database->maxExecutionTime,
        ]);
    }

    private function createPool(DatabaseSettings $database): MysqlConnectionPool
    {
        $config = new MysqlConfig(
            host: $database->host,
            port: $database->port,
            user: $database->user,
            password: $database->password->reveal(),
            database: $database->schema,
            context: (new ConnectContext())->withConnectTimeout($database->connectTimeout),
            charset: $database->charset,
            collate: $database->collation,
            // Null leaves the server's sql_mode untouched. Any string, even '',
            // makes the driver run SET SESSION sql_mode=... on connect.
            sqlMode: $database->sqlMode,
        );

        $connector = $database->timeZone !== null || $database->maxExecutionTime !== null
            ? SessionConnector::wrap(null, $database->timeZone, $database->maxExecutionTime, $database->connectTimeout)
            : null;

        return new MysqlConnectionPool(
            $config,
            $database->maxConnections,
            $database->idleTimeout,
            $connector,
        );
    }

    /**
     * Closes every open pool. Called on graceful worker shutdown.
     */
    public function close(): void
    {
        foreach ($this->pools as $pool) {
            $pool->close();
        }

        $this->pools = [];
        $this->gates = [];
    }
}
