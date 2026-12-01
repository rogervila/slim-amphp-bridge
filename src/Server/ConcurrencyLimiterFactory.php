<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Server;

/**
 * Builds the per-worker limiter (one shared instance per worker, so the server
 * middleware and `/metrics` observe the same counters), or null when the limit
 * is disabled (null).
 */
final class ConcurrencyLimiterFactory
{
    /**
     * @param list<string> $exemptPaths exact request paths that bypass the limit
     */
    public static function create(
        ?int $limit,
        array $exemptPaths = RejectingConcurrencyLimitMiddleware::DEFAULT_EXEMPT_PATHS,
    ): ?RejectingConcurrencyLimitMiddleware {
        return $limit === null ? null : new RejectingConcurrencyLimitMiddleware($limit, $exemptPaths);
    }
}
