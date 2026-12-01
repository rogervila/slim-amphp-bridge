<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Server;

use Amp\Cluster\Cluster;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Middleware\CompressionMiddleware;
use Amp\Http\Server\Middleware\ForwardedHeaderType;
use Amp\Http\Server\Middleware\ForwardedMiddleware;
use LogicException;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServer;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServerFactory;
use Rogervila\SlimAmphpBridge\Bridge\ServerOptions;
use Rogervila\SlimAmphpBridge\Config\ServerSettings;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;

use function class_exists;
use function extension_loaded;

/**
 * Builds the HTTP server on the cluster's server-socket factory, so the same
 * code runs inside an `amphp/cluster` worker and standalone. There is no
 * per-IP connection cap: a load balancer in front of the server is the trust
 * boundary, and every request would otherwise share its address.
 *
 * Middleware, outermost first: forwarded-for (only when trusted proxies are
 * configured), immediate-503 concurrency limit (only when enabled),
 * compression (only when enabled and ext-zlib is loaded).
 *
 * Requires the optional `amphp/cluster` package.
 */
final readonly class ClusterServerFactory
{
    public function __construct(
        private ServerSettings $server,
        private LoggerInterface $logger,
        private ApplicationFactoryInterface $applicationFactory,
        // Required (no default): PHP-DI autowiring skips optional parameters, and
        // this must be the container's per-worker limiter that /metrics reads.
        // Null when the concurrency limit is disabled.
        private ?RejectingConcurrencyLimitMiddleware $concurrencyLimit,
    ) {
    }

    /**
     * @param int|null $portOverride listen port instead of the configured one (0 picks a free port)
     *
     * @throws LogicException when amphp/cluster is not installed
     */
    public function create(?int $portOverride = null): AmphpServer
    {
        if (!class_exists(Cluster::class)) {
            throw new LogicException('ClusterServerFactory requires the "amphp/cluster" package (composer require amphp/cluster).');
        }

        $server = $this->server;

        return AmphpServerFactory::createWithOptions(
            $this->applicationFactory,
            $server->host,
            $portOverride ?? $server->port,
            new ServerOptions(
                connectionLimit: $server->connectionLimit,
                connectionLimitPerIp: null,
                concurrencyLimit: null,
                compression: false,
                bodySizeLimit: $server->bodySizeLimit,
                headerSizeLimit: $server->headerSizeLimit,
                serverSocketFactory: Cluster::getServerSocketFactory(),
                middleware: $this->middleware(),
            ),
            $this->logger,
        );
    }

    /**
     * Server-level amphp middleware, outermost first.
     *
     * @return list<Middleware>
     */
    public function middleware(): array
    {
        $server = $this->server;
        $middleware = [];

        if ($server->trustedProxies !== []) {
            /** @var array<non-empty-string> $proxies */
            $proxies = $server->trustedProxies;
            $middleware[] = new ForwardedMiddleware(ForwardedHeaderType::XForwardedFor, $proxies);
        }

        if ($this->concurrencyLimit !== null) {
            $middleware[] = $this->concurrencyLimit;
        }

        if ($server->compression && extension_loaded('zlib')) {
            $middleware[] = new CompressionMiddleware();
        }

        return $middleware;
    }
}
