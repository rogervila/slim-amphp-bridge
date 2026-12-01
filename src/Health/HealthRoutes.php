<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Psr\Container\ContainerInterface;
use Slim\App;

/**
 * Operational endpoints: `/healthz` (liveness), `/readyz` (readiness) and,
 * when enabled, `/metrics` (Prometheus). Handlers are resolved by class name
 * from the application's container.
 */
final class HealthRoutes
{
    /**
     * @param App<ContainerInterface|null> $app
     * @param bool                         $metrics register `/metrics`
     */
    public static function register(App $app, bool $metrics = true): void
    {
        $app->get('/healthz', HealthzHandler::class);
        $app->get('/readyz', ReadyzHandler::class);

        if ($metrics) {
            $app->get('/metrics', MetricsHandler::class);
        }
    }
}
