<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * Health and metrics endpoints ({@see \Rogervila\SlimAmphpBridge\Health\HealthRoutes}).
 *
 * `/healthz` is liveness: it answers 200 without touching any dependency unless
 * `databaseCheck` is on, then it pings `probeDatabase` with `SELECT 1`.
 * `/readyz` pings every configured database concurrently. Every ping is bounded
 * by `probeTimeout`, so a hung database fails the probe instead of hanging it.
 * Both probes are single flight: concurrent requests share one running probe
 * and its result is reused for `cacheTtl` seconds.
 */
final readonly class HealthSettings
{
    /**
     * @param bool        $databaseCheck  `/healthz` pings `probeDatabase`
     * @param string|null $probeDatabase  logical database name `/healthz` pings (required when databaseCheck is on)
     * @param float       $probeTimeout   seconds each database ping may take
     * @param bool        $metricsEnabled expose `/metrics`
     * @param string      $metricsPrefix  Prometheus metric name prefix (`<prefix>_up`, …)
     * @param float       $cacheTtl       seconds a probe result is reused (0 = only share a running probe)
     */
    public function __construct(
        public bool $databaseCheck = false,
        public ?string $probeDatabase = null,
        public float $probeTimeout = 2.0,
        public bool $metricsEnabled = true,
        public string $metricsPrefix = 'app',
        public float $cacheTtl = 1.0,
    ) {
        if ($databaseCheck && ($probeDatabase === null || $probeDatabase === '')) {
            throw new \InvalidArgumentException('A probe database is required when the /healthz database check is on.');
        }

        if ($probeTimeout <= 0.0) {
            throw new \InvalidArgumentException('The health probe timeout must be positive.');
        }

        if ($cacheTtl < 0.0) {
            throw new \InvalidArgumentException('The health probe cache TTL must be 0 or positive.');
        }
        if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $metricsPrefix) !== 1) {
            throw new \InvalidArgumentException("Invalid Prometheus metric prefix: {$metricsPrefix}");
        }
    }
}
