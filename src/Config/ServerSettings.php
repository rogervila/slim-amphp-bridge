<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * HTTP server tuning for {@see \Rogervila\SlimAmphpBridge\Server\ClusterServerFactory}.
 * There is deliberately no per-IP connection limit: behind a load balancer or
 * CDN every client shares a few addresses, so the balancer is the place for
 * per-client limits.
 */
final readonly class ServerSettings
{
    /**
     * @param int<0, 65535>     $port
     * @param positive-int      $workers          worker count for the cluster entry point
     * @param positive-int|null $connectionLimit  total client connections per worker, null = unlimited
     * @param positive-int|null $concurrencyLimit in-flight requests per worker; over it: immediate 503;
     *                                            null = limiter disabled
     * @param positive-int      $bodySizeLimit    max request body bytes
     * @param positive-int      $headerSizeLimit  max request header bytes
     * @param bool              $compression      enable the response compression middleware (needs ext-zlib)
     * @param float             $requestTimeout   default per-request deadline in seconds
     * @param list<string>      $trustedProxies   CIDRs whose X-Forwarded-For header is trusted
     */
    public function __construct(
        public string $host,
        public int $port,
        public int $workers,
        public ?int $connectionLimit,
        public ?int $concurrencyLimit,
        public int $bodySizeLimit,
        public int $headerSizeLimit,
        public bool $compression,
        public float $requestTimeout,
        public array $trustedProxies,
    ) {
    }
}
