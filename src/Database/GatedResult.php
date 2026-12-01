<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use Amp\Mysql\MysqlResult;
use Amp\Sync\Lock;
use IteratorAggregate;
use Throwable;
use Traversable;

use function Amp\async;

/**
 * A pooled MySQL result that holds its {@see PoolGate} slot for as long as it
 * holds its pooled connection. amphp returns the connection to the pool when
 * the rows are consumed or the result is destroyed, so the slot is released:
 *
 * - when iteration (or `fetchRow()`) reaches the end of the rows;
 * - otherwise when this object is destroyed: the remaining rows are drained in
 *   a background fiber, which returns the connection, then the slot is freed.
 *
 * This object has no reference cycles, so it is destroyed as soon as the
 * caller drops it. Consume or drop results promptly: a result kept alive keeps
 * its slot and its connection.
 *
 * @psalm-import-type TFieldType from MysqlResult
 *
 * @implements IteratorAggregate<int, array<string, TFieldType>>
 */
final class GatedResult implements MysqlResult, IteratorAggregate
{
    private ?Lock $lock;

    public function __construct(private readonly MysqlResult $result, Lock $lock)
    {
        $this->lock = $lock;
    }

    public function __destruct()
    {
        $lock = $this->lock;
        if ($lock === null) {
            return;
        }

        $this->lock = null;
        $result = $this->result;
        async(static function () use ($result, $lock): void {
            try {
                foreach ($result as $_) {
                    // Drain: the pool takes the connection back at the end.
                }
            } catch (Throwable) {
                // The connection failed; the pool discards it.
            } finally {
                $lock->release();
            }
        })->ignore();
    }

    public function getIterator(): Traversable
    {
        try {
            foreach ($this->result as $key => $row) {
                yield $key => $row;
            }
        } catch (Throwable $exception) {
            $this->release();

            throw $exception;
        }

        // All rows read: the pool has the connection back. A caller that stops
        // early leaves the rest to the destructor, which drains them first.
        $this->release();
    }

    public function fetchRow(): ?array
    {
        try {
            $row = $this->result->fetchRow();
        } catch (Throwable $exception) {
            $this->release();

            throw $exception;
        }

        if ($row === null) {
            $this->release();
        }

        return $row;
    }

    public function getNextResult(): ?MysqlResult
    {
        return $this->result->getNextResult();
    }

    public function getRowCount(): ?int
    {
        return $this->result->getRowCount();
    }

    public function getColumnCount(): ?int
    {
        return $this->result->getColumnCount();
    }

    public function getLastInsertId(): ?int
    {
        return $this->result->getLastInsertId();
    }

    public function getColumnDefinitions(): ?array
    {
        return $this->result->getColumnDefinitions();
    }

    private function release(): void
    {
        $lock = $this->lock;
        $this->lock = null;
        $lock?->release();
    }
}
