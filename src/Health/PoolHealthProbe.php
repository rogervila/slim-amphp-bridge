<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cancellation;
use Amp\TimeoutCancellation;
use Closure;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Database\Db;
use Throwable;

/**
 * Pings one database pool with `SELECT 1` for `/healthz`. Use it only when the
 * liveness check must cover the database; otherwise {@see AlwaysHealthyProbe}
 * keeps environments without a database healthy. Bounded by the timeout: a
 * hung database fails the probe instead of hanging it.
 *
 * Single flight: concurrent checks share one ping, and its outcome (success or
 * failure) is reused for `$cacheTtl` seconds, so a flood of `/healthz`
 * requests sends at most one ping at a time. A caller whose Cancellation fires
 * stops waiting with a `CancelledException`.
 *
 * Requires the optional `amphp/mysql` package.
 */
final readonly class PoolHealthProbe implements DatabaseHealthProbe
{
    /** @var SingleFlight<Throwable|null> */
    private SingleFlight $flight;

    /**
     * @param float                 $timeout  seconds the ping may take
     * @param string                $poolName logical database name to ping
     * @param float                 $cacheTtl seconds an outcome is reused (0 = share a running ping only)
     * @param (Closure(): float)|null $now    monotonic seconds, for tests
     */
    public function __construct(
        private ConnectionRegistry $registry,
        private float $timeout,
        private string $poolName,
        float $cacheTtl = 1.0,
        ?Closure $now = null,
    ) {
        $this->flight = new SingleFlight($this->ping(...), $cacheTtl, $now);
    }

    public function check(?Cancellation $cancellation = null): void
    {
        $failure = $this->flight->get($cancellation);
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function ping(): ?Throwable
    {
        try {
            $result = Db::query(
                $this->registry->pool($this->poolName),
                'SELECT 1',
                new TimeoutCancellation($this->timeout, 'Health probe timed out'),
                $this->registry->gate($this->poolName),
            );

            // Drain the single row so the round trip completes.
            foreach ($result as $_) {
                break;
            }

            return null;
        } catch (Throwable $exception) {
            return $exception;
        }
    }
}
