<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Server;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use ValueError;

use function in_array;

/**
 * Bounds in-flight requests per worker and REJECTS the excess immediately with
 * HTTP 503 (no queue). amphp's own `ConcurrencyLimitingMiddleware` queues
 * the excess instead, which hides overload behind growing latency.
 *
 * Per-worker state only (one instance per worker event loop; fibers of the same
 * worker never run in parallel, so the counter needs no lock).
 */
final class RejectingConcurrencyLimitMiddleware implements Middleware
{
    /** Operational endpoints are never limited: an overloaded worker must still
     *  answer its health checks, or the orchestrator restarts it (cascade). */
    public const DEFAULT_EXEMPT_PATHS = ['/healthz', '/readyz', '/metrics'];

    private int $inFlight = 0;

    private int $rejected = 0;

    /**
     * @param int $limit maximum in-flight requests per worker (>= 1)
     * @param list<string> $exemptPaths exact request paths that bypass the limit
     */
    public function __construct(
        private readonly int $limit,
        private readonly array $exemptPaths = self::DEFAULT_EXEMPT_PATHS,
    ) {
        if ($limit < 1) {
            throw new ValueError('The concurrency limit must be a positive integer');
        }
    }

    public function handleRequest(Request $request, RequestHandler $requestHandler): Response
    {
        if (in_array($request->getUri()->getPath(), $this->exemptPaths, true)) {
            return $requestHandler->handleRequest($request);
        }

        if ($this->inFlight >= $this->limit) {
            ++$this->rejected;

            return new Response(
                HttpStatus::SERVICE_UNAVAILABLE,
                ['content-type' => 'text/plain; charset=utf-8', 'retry-after' => '1'],
                'Service Unavailable',
            );
        }

        ++$this->inFlight;

        try {
            return $requestHandler->handleRequest($request);
        } finally {
            --$this->inFlight;
        }
    }

    public function inFlight(): int
    {
        return $this->inFlight;
    }

    public function rejected(): int
    {
        return $this->rejected;
    }
}
