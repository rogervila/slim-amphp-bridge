<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\Db;
use Throwable;

use function Amp\async;
use function Amp\Future\await;

/**
 * Sends `SELECT 1` to each distinct database pool behind the given logical
 * names. Logical names that share a pool (same server, credential and session
 * settings) are pinged once and each reports its pool's result, in the given
 * sequence. The pings run in parallel, so the check lasts as long as the
 * slowest pool; each is bounded by the timeout and goes through the pool's
 * {@see \Rogervila\SlimAmphpBridge\Database\PoolGate}, so a saturated pool
 * reports `false` instead of queueing more work.
 *
 * Single flight: concurrent checks share one round of pings, and its result
 * is reused for `$cacheTtl` seconds, so a flood of `/readyz` requests cannot
 * multiply database round trips. A caller whose Cancellation fires stops
 * waiting and gets `false` for every name; the shared round keeps running for
 * the other callers.
 *
 * Requires the optional `amphp/mysql` package.
 */
final readonly class PoolReadinessProbe implements ReadinessProbe
{
    /** @var SingleFlight<array<string, bool>> */
    private SingleFlight $flight;

    /**
     * @param list<string>          $pools    logical database names to probe, in report sequence
     * @param float                 $timeout  seconds each ping may take
     * @param float                 $cacheTtl seconds a result is reused (0 = share running checks only)
     * @param (Closure(): float)|null $now    monotonic seconds, for tests
     */
    public function __construct(
        private ConnectionRegistry $registry,
        private array $pools,
        private float $timeout,
        float $cacheTtl = 1.0,
        ?Closure $now = null,
    ) {
        $this->flight = new SingleFlight($this->ping(...), $cacheTtl, $now);
    }

    public function check(?Cancellation $cancellation = null): array
    {
        try {
            return $this->flight->get($cancellation);
        } catch (CancelledException) {
            return array_fill_keys($this->pools, false);
        }
    }

    /**
     * @return array<string, bool>
     */
    private function ping(): array
    {
        $timeout = $this->timeout;

        // One ping per distinct pool; remember which pool answers for each name.
        $poolOf = [];
        $futures = [];
        foreach ($this->pools as $name) {
            try {
                $key = $this->registry->poolKey($name);
            } catch (Throwable) {
                $poolOf[$name] = null;

                continue;
            }

            $poolOf[$name] = $key;
            $futures[$key] ??= async(function () use ($name, $timeout): bool {
                try {
                    Db::query(
                        $this->registry->pool($name),
                        'SELECT 1',
                        new TimeoutCancellation($timeout, 'Readiness probe timed out'),
                        $this->registry->gate($name),
                    );

                    return true;
                } catch (Throwable) {
                    return false;
                }
            });
        }

        $completed = await($futures);

        $results = [];
        foreach ($poolOf as $name => $key) {
            $results[$name] = $key !== null && ($completed[$key] ?? false) === true;
        }

        return $results;
    }
}
