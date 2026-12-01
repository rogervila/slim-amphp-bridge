<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Bridge;

use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Response;
use Amp\Socket\ServerSocketFactory;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Tunables for {@see AmphpServerFactory::createWithOptions()}.
 *
 * Defaults reproduce what {@see AmphpServerFactory::create()} has always built:
 * direct-access limits (1000 connections, 10 per remote IP, 1000 concurrent
 * requests), compression on, no method filtering.
 *
 * Behind a load balancer set `connectionLimitPerIp: null`, because every
 * connection comes from the balancer address.
 */
final readonly class ServerOptions
{
    /** @var int<1, max>|null Total open connections. Null means unlimited. */
    public ?int $connectionLimit;

    /** @var int<1, max>|null Connections per remote IP (loopback excluded). Null disables. */
    public ?int $connectionLimitPerIp;

    /** @var int<1, max>|null Simultaneous requests being handled. Null means unlimited. */
    public ?int $concurrencyLimit;

    /** @var int<1, max> Maximum request body size in bytes. */
    public int $bodySizeLimit;

    /** @var int<1, max> Maximum request header size in bytes. */
    public int $headerSizeLimit;

    /**
     * @param bool $compression Enable response compression (needs ext-zlib).
     * @param list<non-empty-string>|null $allowedMethods Null disables request method filtering.
     * @param ServerSocketFactory|null $serverSocketFactory Custom socket factory, for example
     *        `Amp\Cluster\Cluster::getServerSocketFactory()` in a cluster worker.
     * @param ErrorHandler|null $errorHandler Null uses {@see \Amp\Http\Server\DefaultErrorHandler}.
     * @param list<Middleware> $middleware Extra amphp middleware, applied after the built-in ones.
     * @param (Closure(Throwable): Response)|null $fallbackResponse Response for uncaught throwables.
     *        Null keeps the JSON 500 body.
     */
    public function __construct(
        ?int $connectionLimit = 1000,
        ?int $connectionLimitPerIp = 10,
        ?int $concurrencyLimit = 1000,
        public bool $compression = true,
        int $bodySizeLimit = HttpDriver::DEFAULT_BODY_SIZE_LIMIT,
        int $headerSizeLimit = HttpDriver::DEFAULT_HEADER_SIZE_LIMIT,
        public ?array $allowedMethods = null,
        public ?ServerSocketFactory $serverSocketFactory = null,
        public ?ErrorHandler $errorHandler = null,
        public array $middleware = [],
        public ?Closure $fallbackResponse = null,
    ) {
        if ($connectionLimit !== null && $connectionLimit < 1) {
            throw new InvalidArgumentException('connectionLimit must be a positive integer or null.');
        }
        if ($connectionLimitPerIp !== null && $connectionLimitPerIp < 1) {
            throw new InvalidArgumentException('connectionLimitPerIp must be a positive integer or null.');
        }
        if ($concurrencyLimit !== null && $concurrencyLimit < 1) {
            throw new InvalidArgumentException('concurrencyLimit must be a positive integer or null.');
        }
        if ($bodySizeLimit < 1 || $headerSizeLimit < 1) {
            throw new InvalidArgumentException('Body and header size limits must be positive integers.');
        }

        $this->connectionLimit = $connectionLimit;
        $this->connectionLimitPerIp = $connectionLimitPerIp;
        $this->concurrencyLimit = $concurrencyLimit;
        $this->bodySizeLimit = $bodySizeLimit;
        $this->headerSizeLimit = $headerSizeLimit;
    }
}
