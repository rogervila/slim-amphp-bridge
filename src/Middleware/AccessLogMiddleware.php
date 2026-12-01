<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Middleware;

use Amp\Http\Server\Middleware\Forwarded;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Rogervila\SlimAmphpBridge\Logging\DeferredLog;
use Throwable;

/**
 * Structured access log: one record per request with the correlation id,
 * method, path, status, client address and wall-clock duration. Never logs
 * request/response bodies (they can carry credentials).
 *
 * `client` is the address amphp's `ForwardedMiddleware` resolved from
 * `X-Forwarded-For` when the peer is a trusted proxy (the
 * {@see Forwarded} request attribute), otherwise the peer address
 * (`REMOTE_ADDR` server param), otherwise null.
 *
 * The record is emitted off the request fiber ({@see DeferredLog}): a slow or
 * failing logger never delays or fails the response.
 */
final readonly class AccessLogMiddleware implements MiddlewareInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start = hrtime(true);

        try {
            $response = $handler->handle($request);
        } catch (Throwable $exception) {
            $this->log($request, 500, $start, $exception);

            throw $exception;
        }

        $this->log($request, $response->getStatusCode(), $start, null);

        return $response;
    }

    /**
     * The client address: the trusted forwarded address, else the peer.
     */
    public static function clientAddress(ServerRequestInterface $request): ?string
    {
        $forwarded = $request->getAttribute(Forwarded::class);
        if ($forwarded instanceof Forwarded) {
            return $forwarded->getFor()->getAddress();
        }

        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return \is_string($remote) && $remote !== '' ? $remote : null;
    }

    private function log(ServerRequestInterface $request, int $status, int $start, ?Throwable $exception): void
    {
        try {
            $context = [
                'request_id' => $request->getAttribute(RequestIdMiddleware::ATTRIBUTE),
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'status' => $status,
                'client' => self::clientAddress($request),
                'duration_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
            ];
        } catch (Throwable) {
            return;
        }

        if ($exception !== null) {
            $context['exception'] = $exception;
            DeferredLog::emit($this->logger, LogLevel::ERROR, 'request failed', $context);

            return;
        }

        DeferredLog::emit($this->logger, LogLevel::INFO, 'request', $context);
    }
}
