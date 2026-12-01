<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Mysql\MysqlLink;
use Amp\Mysql\MysqlResult;
use Closure;
use LogicException;
use Throwable;

use function Amp\async;

/**
 * The one way repositories run SQL: every call is bounded by a Cancellation.
 *
 * amphp/mysql 3 `query()`/`execute()` take no Cancellation and the pool waits
 * for a free connection without a timeout, so the statement runs in its own
 * fiber and the caller awaits it with the request (or probe) Cancellation.
 *
 * Pass the pool's {@see PoolGate} (`$registry->gate($name)` next to
 * `$registry->pool($name)`) to bound the wait for a connection:
 *
 * - the caller waits for a gate slot under its Cancellation; a cancelled
 *   caller leaves the queue at once and its SQL is never sent;
 * - when the gate's queue is full the call fails immediately with
 *   {@see PoolQueueFullException};
 * - the Cancellation is checked again after the slot is granted, just before
 *   the SQL is sent;
 * - the slot is held while the statement runs and then for as long as the
 *   pooled connection is busy: the result comes back as a {@see GatedResult},
 *   which frees the slot once its rows are read or it is dropped; a failed
 *   statement frees it at once, and an abandoned one once its result is
 *   discarded. So at most
 *   `maxConnections` statements per pool are ever in flight, and callers
 *   wait at the gate, where waiting is cancellable, never inside the pool.
 *   Consume or drop results promptly: a result kept alive keeps its slot.
 *
 * Without a gate the old behaviour remains: a cancelled caller returns at
 * once, but its statement still waits in the pool and runs later. Only omit the
 * gate for a link that is not a pool (a transaction or a single connection).
 *
 * Once sent, a statement cannot be stopped from the client side; bound
 * long-running SELECTs on the server with `<PREFIX>_MAX_EXECUTION_TIME`.
 */
final class Db
{
    /**
     * @param list<mixed>|array<string, mixed> $params
     *
     * @throws PoolQueueFullException when $gate is given and its queue is full
     */
    public static function execute(
        MysqlLink $link,
        string $sql,
        array $params,
        Cancellation $cancellation,
        ?PoolGate $gate = null,
    ): MysqlResult {
        return self::run(static fn (): MysqlResult => $link->execute($sql, $params), $cancellation, $gate);
    }

    /**
     * @throws PoolQueueFullException when $gate is given and its queue is full
     */
    public static function query(
        MysqlLink $link,
        string $sql,
        Cancellation $cancellation,
        ?PoolGate $gate = null,
    ): MysqlResult {
        return self::run(static fn (): MysqlResult => $link->query($sql), $cancellation, $gate);
    }

    /**
     * @param Closure(): MysqlResult $statement
     */
    private static function run(Closure $statement, Cancellation $cancellation, ?PoolGate $gate): MysqlResult
    {
        $cancellation->throwIfRequested();

        $lock = $gate?->acquire($cancellation);

        if ($lock !== null && $cancellation->isRequested()) {
            // Granted in the same tick the caller gave up: do not send the SQL.
            $lock->release();
            $cancellation->throwIfRequested();
        }

        $abandoned = new AbandonFlag();

        $future = async(static function () use ($statement, $lock, $abandoned): ?MysqlResult {
            try {
                $result = $statement();
            } catch (Throwable $exception) {
                $lock?->release();

                throw $exception;
            }

            // The pooled connection stays busy until the result is consumed
            // or dropped; the slot is kept for as long.
            $result = $lock !== null ? new GatedResult($result, $lock) : $result;

            // Nobody will read it: drop it here, so the connection and the slot
            // are freed now (a completed future would keep it alive).
            return $abandoned->value ? null : $result;
        });

        // A caller that stops waiting never reads the outcome; without this an
        // orphaned failure would be reported as an unhandled future error.
        $future->ignore();

        try {
            return self::result($future->await($cancellation));
        } catch (CancelledException $exception) {
            $abandoned->value = true;

            throw $exception;
        }
    }

    /**
     * Narrows the awaited value: `async()` loses its generic type for static
     * analysis, and the closures above can only return a MysqlResult.
     */
    private static function result(mixed $result): MysqlResult
    {
        return $result instanceof MysqlResult
            ? $result
            : throw new LogicException('Expected a MysqlResult, got ' . get_debug_type($result));
    }
}

/**
 * Set when the caller of {@see Db} stopped waiting for its statement.
 *
 * @internal
 */
final class AbandonFlag
{
    public bool $value = false;
}
