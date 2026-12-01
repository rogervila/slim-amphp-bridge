<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Middleware;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Gives each request its own {@see \Amp\Cancellation}, stored as a request
 * attribute, for handlers to pass on to their I/O calls. The token fires at a
 * fixed deadline ({@see TimeoutCancellation}) or as soon as the request is
 * done, whichever comes first; work still pending is then dropped and the
 * deadline timer is removed from the event loop.
 */
final readonly class DeadlineMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE = 'cancellation';

    /**
     * @param float $timeout hard per-request deadline in seconds
     */
    public function __construct(private float $timeout)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $deferred = new DeferredCancellation();
        $cancellation = new CompositeCancellation(
            $deferred->getCancellation(),
            new TimeoutCancellation($this->timeout),
        );

        try {
            return $handler->handle($request->withAttribute(self::ATTRIBUTE, $cancellation));
        } finally {
            $deferred->cancel();
        }
    }

    /**
     * The request's Cancellation set by this middleware, or null when the
     * middleware is not in the stack.
     */
    public static function cancellationOf(ServerRequestInterface $request): ?Cancellation
    {
        $cancellation = $request->getAttribute(self::ATTRIBUTE);

        return $cancellation instanceof Cancellation ? $cancellation : null;
    }
}
