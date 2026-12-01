<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cancellation;
use Amp\Future;
use Closure;
use InvalidArgumentException;

use function Amp\async;

/**
 * Runs a task at most once at a time and reuses its result for `$ttl`
 * seconds. Concurrent callers share the running task; each caller waits under
 * its own Cancellation and may stop waiting without stopping the task for the
 * others. Used by the health probes so a flood of `/healthz` or `/readyz`
 * requests sends at most one round of pings per worker.
 *
 * The task must bound itself (the probes use their timeout) and should report
 * failures as a value: a thrown exception is not cached and reaches every
 * caller waiting for that run.
 *
 * @template T
 */
final class SingleFlight
{
    /** @var Future<T>|null */
    private ?Future $running = null;

    /** @var array{T}|null the cached result, boxed so a null result is cacheable */
    private ?array $cached = null;

    private float $expiresAt = 0.0;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): T         $task
     * @param float                $ttl  seconds a result is reused; 0 = only share a running task
     * @param (Closure(): float)|null $now  monotonic seconds, for tests
     */
    public function __construct(
        private readonly Closure $task,
        private readonly float $ttl,
        ?Closure $now = null,
    ) {
        if ($ttl < 0.0) {
            throw new InvalidArgumentException('The single-flight cache TTL must be 0 or positive.');
        }

        $this->now = $now ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * @return T
     */
    public function get(?Cancellation $cancellation = null): mixed
    {
        $cached = $this->cached;
        if ($cached !== null && ($this->now)() < $this->expiresAt) {
            return $cached[0];
        }

        if ($this->running === null) {
            $running = async(function (): mixed {
                try {
                    $value = ($this->task)();
                    $this->cached = [$value];
                    $this->expiresAt = ($this->now)() + $this->ttl;

                    return $value;
                } finally {
                    $this->running = null;
                }
            });
            // Every caller may stop waiting; never report the outcome as unhandled.
            $running->ignore();
            $this->running = $running;
        }

        return $this->running->await($cancellation);
    }
}
