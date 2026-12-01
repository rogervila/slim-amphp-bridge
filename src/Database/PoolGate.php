<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Sync\Lock;
use InvalidArgumentException;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

/**
 * A cancellable admission gate in front of one connection pool, handed out by
 * {@see ConnectionRegistry::gate()} and used by {@see Db}.
 *
 * amphp/mysql 3 waits for a free pooled connection without a timeout or a
 * Cancellation, so a statement whose caller gave up would still wait in the
 * pool and run later. The gate bounds that: at most `$maxConcurrent`
 * statements hold a slot (sized to the pool's `maxConnections`), at most
 * `$queueLimit` callers wait for one, and a caller that arrives while the
 * queue is full is rejected at once with {@see PoolQueueFullException}.
 * A waiter whose Cancellation fires leaves the queue immediately, so a
 * cancelled request never reaches the pool and its SQL never runs.
 *
 * One gate per pool and worker; it lives in the event loop thread only.
 */
final class PoolGate
{
    private int $running = 0;

    private int $nextWaiterId = 0;

    /** @var array<int, Suspension<Lock>> FIFO: integer keys keep insertion sequence */
    private array $waiters = [];

    /**
     * @param int $maxConcurrent statements allowed at the same time (>= 1)
     * @param int $queueLimit    callers allowed to wait for a slot (>= 0)
     */
    public function __construct(
        public readonly int $maxConcurrent,
        public readonly int $queueLimit,
    ) {
        if ($maxConcurrent < 1 || $queueLimit < 0) {
            throw new InvalidArgumentException('PoolGate needs maxConcurrent >= 1 and queueLimit >= 0');
        }
    }

    /**
     * Waits for a slot. The caller must release the returned Lock once the
     * statement has finished.
     *
     * @throws PoolQueueFullException when `$queueLimit` callers already wait
     * @throws CancelledException     when $cancellation fires first
     */
    public function acquire(Cancellation $cancellation): Lock
    {
        $cancellation->throwIfRequested();

        if ($this->running < $this->maxConcurrent && $this->waiters === []) {
            ++$this->running;

            return $this->lock();
        }

        if (\count($this->waiters) >= $this->queueLimit) {
            throw PoolQueueFullException::create($this->maxConcurrent, $this->queueLimit);
        }

        /** @var Suspension<Lock> $suspension */
        $suspension = EventLoop::getSuspension();
        $id = $this->nextWaiterId++;
        $this->waiters[$id] = $suspension;

        $subscription = $cancellation->subscribe(function (CancelledException $exception) use ($id, $suspension): void {
            // Already granted: the caller owns the Lock and must release it.
            if (!isset($this->waiters[$id])) {
                return;
            }

            unset($this->waiters[$id]);
            $suspension->throw($exception);
        });

        try {
            return $suspension->suspend();
        } finally {
            $cancellation->unsubscribe($subscription);
        }
    }

    /**
     * Statements currently holding a slot.
     */
    public function running(): int
    {
        return $this->running;
    }

    /**
     * Callers currently waiting for a slot.
     */
    public function waiting(): int
    {
        return \count($this->waiters);
    }

    private function lock(): Lock
    {
        return new Lock($this->release(...));
    }

    private function release(): void
    {
        $id = array_key_first($this->waiters);
        if ($id === null) {
            --$this->running;

            return;
        }

        // Hand the slot straight to the oldest waiter: `running` is unchanged.
        $suspension = $this->waiters[$id];
        unset($this->waiters[$id]);
        $suspension->resume($this->lock());
    }
}
