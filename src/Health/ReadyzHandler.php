<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;

use function in_array;

/**
 * `GET /readyz` — readiness for load-balancer / orchestrator probes. 200 when
 * every dependency is reachable, 503 with the per-dependency result otherwise.
 */
final readonly class ReadyzHandler
{
    public function __construct(private ReadinessProbe $probe)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $checks = $this->probe->check(DeadlineMiddleware::cancellationOf($request));
        $ready = !in_array(false, $checks, true);

        return ResponseAs::json(
            $response,
            ['status' => $ready ? 'ok' : 'error', 'checks' => $checks],
            $ready ? 200 : 503,
        );
    }
}
