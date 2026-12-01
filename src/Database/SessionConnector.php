<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\Mysql\MysqlConfig;
use Amp\Mysql\MysqlConnection;
use Amp\NullCancellation;
use Amp\Sql\SqlConfig;
use Amp\Sql\SqlConnection;
use Amp\Sql\SqlConnector;
use Amp\TimeoutCancellation;
use InvalidArgumentException;
use Throwable;

use function Amp\async;
use function Amp\Mysql\mysqlConnector;

/**
 * Wraps the default MySQL connector to apply session settings on connect, in
 * one round trip, only for the settings that are configured:
 *
 * - `time_zone` (otherwise the server zone is inherited);
 * - `max_execution_time` in milliseconds (MySQL >= 5.7.8; the server aborts
 *   read-only SELECT statements that run longer; other statements are not
 *   affected). Not supported by MariaDB.
 *
 * Charset, collation and sql_mode are applied by the driver itself from
 * {@see MysqlConfig}. The `SET` statement runs under the connect Cancellation
 * combined with `$timeout` seconds (the pool's connect timeout); when it fails
 * or is cancelled the new connection is closed and the error propagates.
 *
 * @implements SqlConnector<MysqlConfig, MysqlConnection>
 */
final readonly class SessionConnector implements SqlConnector
{
    /**
     * Accepted MySQL session time zone values: offsets (`+01:00`) and named
     * zones (`Europe/Paris`). The `D` modifier stops `$` matching before a
     * trailing newline.
     */
    public const TIME_ZONE_PATTERN = '/^[A-Za-z0-9_\/+:\-]+$/D';

    private string $statement;

    /**
     * @param SqlConnector<MysqlConfig, MysqlConnection> $inner
     * @param string|null $timeZone         MySQL session time_zone, null = server zone
     * @param int|null    $maxExecutionTime milliseconds (>= 1), null = server value
     * @param float       $timeout          seconds the SET statement may take
     */
    public function __construct(
        private SqlConnector $inner,
        ?string $timeZone,
        ?int $maxExecutionTime = null,
        private float $timeout = 10.0,
    ) {
        $assignments = [];

        if ($timeZone !== null) {
            if (preg_match(self::TIME_ZONE_PATTERN, $timeZone) !== 1) {
                throw new InvalidArgumentException("Invalid session time zone: {$timeZone}");
            }

            // Safe to inline: the pattern restricts the value to [A-Za-z0-9_/+:-].
            $assignments[] = "time_zone = '{$timeZone}'";
        }

        if ($maxExecutionTime !== null) {
            if ($maxExecutionTime < 1) {
                throw new InvalidArgumentException("Invalid max_execution_time: {$maxExecutionTime} (milliseconds >= 1)");
            }

            $assignments[] = "SESSION max_execution_time = {$maxExecutionTime}";
        }

        if ($assignments === []) {
            throw new InvalidArgumentException('SessionConnector needs a time zone or a max execution time');
        }

        if ($timeout <= 0.0) {
            throw new InvalidArgumentException('SessionConnector timeout must be a positive number of seconds');
        }

        // One round trip (a prepared statement costs two).
        $this->statement = 'SET ' . implode(', ', $assignments);
    }

    /**
     * @param SqlConnector<MysqlConfig, MysqlConnection>|null $inner null = the default MySQL connector
     */
    public static function wrap(
        ?SqlConnector $inner,
        ?string $timeZone,
        ?int $maxExecutionTime = null,
        float $timeout = 10.0,
    ): self {
        return new self($inner ?? mysqlConnector(), $timeZone, $maxExecutionTime, $timeout);
    }

    /**
     * The statement run on every new connection.
     */
    public function statement(): string
    {
        return $this->statement;
    }

    public function connect(SqlConfig $config, ?Cancellation $cancellation = null): SqlConnection
    {
        $connection = $this->inner->connect($config, $cancellation);

        $bound = new CompositeCancellation(
            $cancellation ?? new NullCancellation(),
            new TimeoutCancellation($this->timeout, 'Session setup timed out after ' . $this->timeout . ' s'),
        );

        $statement = $this->statement;
        $set = async(static fn (): mixed => $connection->query($statement));
        $set->ignore();

        try {
            $set->await($bound);
        } catch (Throwable $exception) {
            $connection->close();

            throw $exception;
        }

        return $connection;
    }
}
