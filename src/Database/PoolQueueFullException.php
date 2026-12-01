<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use RuntimeException;

/**
 * Thrown by {@see PoolGate::acquire()} when every pooled connection is busy
 * and the wait queue is full. The statement was not sent; callers usually map
 * this to `503 Service Unavailable`.
 */
final class PoolQueueFullException extends RuntimeException
{
    public static function create(int $maxConcurrent, int $queueLimit): self
    {
        return new self(sprintf(
            'Database pool is saturated: %d statements running and %d waiting; statement rejected without being sent',
            $maxConcurrent,
            $queueLimit,
        ));
    }
}
