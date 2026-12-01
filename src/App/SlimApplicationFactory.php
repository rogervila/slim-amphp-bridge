<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\App;

use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Rogervila\SlimAmphpBridge\Middleware\AccessLogMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\ErrorLoggingMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;
use Slim\App;

use function is_callable;
use function is_file;

/**
 * Builds the Slim application from the container, once per worker. Route
 * handlers and middleware given as class names are resolved from the
 * container.
 *
 * The routes file returns a `callable(App): void` that registers the
 * application's routes. The operational endpoints are not added
 * automatically; register them there:
 *
 * ```php
 * return static function (App $app): void {
 *     HealthRoutes::register($app); // /healthz, /readyz, /metrics
 *     $app->get('/hello', HelloHandler::class);
 * };
 * ```
 *
 * Effective middleware sequence, outermost first: request id, access log, Slim
 * error middleware, error logging, deadline, routing, handler. The request id
 * and access log sit outside the error middleware, so the access log records
 * the final rendered status (for example 404) with the request id. Error
 * details are rendered only when {@see PlatformSettings::$debug} is on; Slim's
 * own error logging is off because {@see ErrorLoggingMiddleware} logs 5xx and
 * non-HTTP throwables through the PSR-3 logger.
 *
 * Works with any PSR-11 container that resolves the middleware classes above;
 * {@see \Rogervila\SlimAmphpBridge\Container\PlatformDefinitions} wires them
 * for PHP-DI.
 */
final readonly class SlimApplicationFactory implements ApplicationFactoryInterface
{
    /**
     * @param string $routesFile PHP file returning `callable(App): void`
     */
    public function __construct(
        private ContainerInterface $container,
        private PlatformSettings $settings,
        private string $routesFile,
    ) {
    }

    /**
     * @return App<ContainerInterface>
     *
     * @throws LogicException when the routes file is missing or does not return a callable
     */
    public function create(): App
    {
        $app = new App(new Psr17Factory(), $this->container);

        if (!is_file($this->routesFile)) {
            throw new LogicException("Routes file not found: {$this->routesFile}");
        }

        $registerRoutes = require $this->routesFile;
        if (!is_callable($registerRoutes)) {
            throw new LogicException("Routes file must return a callable(Slim\\App): void: {$this->routesFile}");
        }

        $registerRoutes($app);

        // Added inner-to-outer: Slim runs the last added middleware first.
        $app->addRoutingMiddleware();
        $app->add(DeadlineMiddleware::class);
        $app->add(ErrorLoggingMiddleware::class);
        $app->addErrorMiddleware($this->settings->debug, false, false);
        $app->add(AccessLogMiddleware::class);
        $app->add(RequestIdMiddleware::class);

        return $app;
    }
}
