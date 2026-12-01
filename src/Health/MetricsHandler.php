<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cluster\Cluster;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;

use function class_exists;

/**
 * `GET /metrics`: Prometheus text exposition (version 0.0.4). A per-worker
 * snapshot labelled with the cluster worker id (0 standalone); the scraper
 * aggregates the workers. Every metric name starts with the configured prefix.
 */
final readonly class MetricsHandler
{
    /**
     * @param RejectingConcurrencyLimitMiddleware|null $limiter the container's per-worker limiter
     *                                                          (required: PHP-DI autowiring skips optional
     *                                                          parameters); null when the limiter is disabled
     * @param string                                   $prefix  Prometheus metric name prefix
     *
     * @throws InvalidArgumentException when the prefix is not a valid Prometheus metric name
     */
    public function __construct(
        private ?RejectingConcurrencyLimitMiddleware $limiter,
        private string $prefix = 'app',
    ) {
        if (preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $prefix) !== 1) {
            throw new InvalidArgumentException("Invalid Prometheus metric prefix: {$prefix}");
        }
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $worker = class_exists(Cluster::class) ? (Cluster::getContextId() ?? 0) : 0;
        $p = $this->prefix;

        $lines = [
            "# HELP {$p}_requests_in_flight Requests currently counted by the concurrency limiter.",
            "# TYPE {$p}_requests_in_flight gauge",
            "{$p}_requests_in_flight{worker=\"{$worker}\"} " . ($this->limiter?->inFlight() ?? 0),
            "# HELP {$p}_requests_rejected_total Requests rejected with 503 by the concurrency limiter.",
            "# TYPE {$p}_requests_rejected_total counter",
            "{$p}_requests_rejected_total{worker=\"{$worker}\"} " . ($this->limiter?->rejected() ?? 0),
            "# HELP {$p}_up Service liveness (always 1 when scraped).",
            "# TYPE {$p}_up gauge",
            "{$p}_up 1",
            "# HELP {$p}_worker_memory_bytes Memory allocated by the PHP worker in bytes.",
            "# TYPE {$p}_worker_memory_bytes gauge",
            "{$p}_worker_memory_bytes{worker=\"{$worker}\"} " . memory_get_usage(true),
            "# HELP {$p}_worker_memory_peak_bytes Peak memory allocated by the PHP worker in bytes.",
            "# TYPE {$p}_worker_memory_peak_bytes gauge",
            "{$p}_worker_memory_peak_bytes{worker=\"{$worker}\"} " . memory_get_peak_usage(true),
        ];

        $body = implode("\n", $lines) . "\n";

        return ResponseAs::text($response, $body)
            ->withHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
    }
}
