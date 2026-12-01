<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * Limits and timeouts for the outbound HTTP client that each worker shares
 * ({@see \Rogervila\SlimAmphpBridge\HttpClient\HttpClientFactory}). No
 * request leaves without timeouts: these values apply unless a caller sets
 * stricter ones on a single request.
 */
final readonly class HttpClientSettings
{
    /**
     * @param positive-int $maxConnections        total pooled connections per worker
     * @param positive-int $maxConnectionsPerHost pooled connections to a single host
     * @param float        $connectTimeout        seconds to establish a connection
     * @param float        $transferTimeout       seconds for the whole request/response
     * @param float        $inactivityTimeout     seconds without activity before abort
     * @param float        $idleTimeout           seconds an idle keep-alive connection stays open
     */
    public function __construct(
        public int $maxConnections,
        public int $maxConnectionsPerHost,
        public float $connectTimeout,
        public float $transferTimeout,
        public float $inactivityTimeout,
        public float $idleTimeout = 10.0,
    ) {
        if ($idleTimeout <= 0.0) {
            throw new \InvalidArgumentException('The idle connection timeout must be positive.');
        }
    }
}
