<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Health\HealthRoutes;
use Rogervila\SlimAmphpBridge\Health\HealthzHandler;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Health\ReadyzHandler;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;

#[CoversClass(HealthRoutes::class)]
final class HealthRoutesTest extends TestCase
{
    public function testRegistersTheThreeOperationalRoutes(): void
    {
        $app = AppFactory::create();

        HealthRoutes::register($app);

        self::assertSame([
            'GET /healthz' => HealthzHandler::class,
            'GET /readyz' => ReadyzHandler::class,
            'GET /metrics' => MetricsHandler::class,
        ], self::routes($app->getRouteCollector()->getRoutes()));
    }

    public function testMetricsCanBeDisabled(): void
    {
        $app = AppFactory::create();

        HealthRoutes::register($app, false);

        self::assertSame([
            'GET /healthz' => HealthzHandler::class,
            'GET /readyz' => ReadyzHandler::class,
        ], self::routes($app->getRouteCollector()->getRoutes()));
    }

    /**
     * @param array<RouteInterface> $routes
     *
     * @return array<string, mixed>
     */
    private static function routes(array $routes): array
    {
        $map = [];
        foreach ($routes as $route) {
            $map[implode(',', $route->getMethods()) . ' ' . $route->getPattern()] = $route->getCallable();
        }

        return $map;
    }
}
