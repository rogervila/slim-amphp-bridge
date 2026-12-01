<?php

declare(strict_types=1);

use Rogervila\SlimAmphpBridge\Example\Platform\GreetingHandler;
use Rogervila\SlimAmphpBridge\Health\HealthRoutes;
use Slim\App;

/*
 * Returned to SlimApplicationFactory, which adds the platform middleware
 * (request id, access log, error handling, deadline) around these routes.
 */
return static function (App $app): void {
    // /healthz, /readyz and /metrics
    HealthRoutes::register($app);

    $app->get('/hello/{name}', GreetingHandler::class);
};
