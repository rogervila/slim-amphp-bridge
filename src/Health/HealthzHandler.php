<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Throwable;

/**
 * `GET /healthz`: runs the {@see DatabaseHealthProbe} and answers 200
 * `{"status":"ok"}` or 500 `{"status":"error","message":"database unavailable"}`.
 *
 * The real failure cause is logged, never returned: a raw database exception
 * message can leak host names or credentials, so the body carries a stable
 * sanitized message instead.
 */
final readonly class HealthzHandler
{
    public function __construct(
        private DatabaseHealthProbe $probe,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $this->probe->check(DeadlineMiddleware::cancellationOf($request));
        } catch (Throwable $exception) {
            $this->logger->error('Healthz DB check failed', ['exception' => $exception]);

            return ResponseAs::json(
                $response,
                ['status' => 'error', 'message' => 'database unavailable'],
                500,
            );
        }

        return ResponseAs::json($response, ['status' => 'ok']);
    }
}
