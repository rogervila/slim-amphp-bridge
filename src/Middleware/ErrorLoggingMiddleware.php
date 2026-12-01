<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Rogervila\SlimAmphpBridge\Logging\DeferredLog;
use Slim\Exception\HttpException;
use Throwable;

/**
 * Logs unexpected errors once, structured and with the request id, then
 * rethrows so the Slim error middleware renders the response. Client errors
 * (4xx HttpException: unknown route, wrong method) are not logged: the access
 * log already records them, and scanners would flood the log otherwise.
 *
 * The record is emitted off the request fiber ({@see DeferredLog}); a failing
 * logger never replaces the original exception, which is always rethrown.
 */
final readonly class ErrorLoggingMiddleware implements MiddlewareInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (Throwable $exception) {
            if (!$exception instanceof HttpException || $exception->getCode() >= 500) {
                $this->log($request, $exception);
            }

            throw $exception;
        }
    }

    private function log(ServerRequestInterface $request, Throwable $exception): void
    {
        try {
            DeferredLog::emit($this->logger, LogLevel::ERROR, 'Unhandled error', [
                'request_id' => $request->getAttribute(RequestIdMiddleware::ATTRIBUTE),
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'exception' => $exception,
            ]);
        } catch (Throwable) {
            // Never mask the original exception.
        }
    }
}
