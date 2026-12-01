<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * Connection data for one logical MySQL database. A pool is created per server
 * credential, not per schema; queries are schema-qualified through the
 * {@see \Rogervila\SlimAmphpBridge\Database\SchemaMap}, so several logical
 * databases on the same server share one pool.
 *
 * `timeZone` is applied on connect only when set; the default is to inherit the
 * server zone. `sqlMode` works the same way: null (the default) keeps the
 * server's sql_mode, any string is set verbatim on connect, and an empty string
 * clears the server's mode.
 *
 * `queueLimit` bounds how many statements may wait for a pooled connection
 * per worker (see {@see \Rogervila\SlimAmphpBridge\Database\PoolGate}); null
 * means `maxConnections * 4`. `maxExecutionTime` (milliseconds) is applied as
 * `SET SESSION max_execution_time` on connect when set; null keeps the server
 * value.
 */
final readonly class DatabaseSettings
{
    public const DEFAULT_QUEUE_FACTOR = 4;

    /**
     * @param int<0, 65535>    $port
     * @param positive-int     $maxConnections   pool size per worker
     * @param positive-int     $idleTimeout      seconds an idle pooled connection is kept
     * @param float            $connectTimeout   seconds to establish a connection
     * @param string|null      $timeZone         MySQL session time_zone, null = server zone
     * @param string|null      $sqlMode          MySQL session sql_mode, null = server mode
     * @param int|null         $queueLimit       statements allowed to wait for a connection (>= 0),
     *                                           null = maxConnections * 4
     * @param int|null         $maxExecutionTime session max_execution_time in ms (>= 1), null = server value
     *
     * @throws ConfigException when queueLimit or maxExecutionTime is out of range
     */
    public function __construct(
        public string $host,
        public int $port,
        public string $user,
        public Secret $password,
        public string $schema,
        public int $maxConnections,
        public int $idleTimeout,
        public float $connectTimeout,
        public string $charset,
        public string $collation,
        public ?string $timeZone,
        public ?string $sqlMode = null,
        public ?int $queueLimit = null,
        public ?int $maxExecutionTime = null,
    ) {
        if ($queueLimit !== null && $queueLimit < 0) {
            throw ConfigException::invalid('queueLimit', 'must be 0 or a positive integer');
        }

        if ($maxExecutionTime !== null && $maxExecutionTime < 1) {
            throw ConfigException::invalid('maxExecutionTime', 'must be a positive number of milliseconds');
        }
    }

    /**
     * The wait-queue bound actually used: `queueLimit`, or `maxConnections * 4`.
     */
    public function effectiveQueueLimit(): int
    {
        return $this->queueLimit ?? $this->maxConnections * self::DEFAULT_QUEUE_FACTOR;
    }
}
