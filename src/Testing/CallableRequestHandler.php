<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use Closure;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Wraps a closure as a PSR-15 request handler, so middleware can be unit-tested
 * against an inline inner handler. The closure receives the (possibly decorated)
 * request and returns a response; it defaults to an empty 200.
 */
final class CallableRequestHandler implements RequestHandlerInterface
{
    /** @var Closure(ServerRequestInterface): ResponseInterface */
    private Closure $handler;

    private ?ServerRequestInterface $received = null;

    /**
     * @param (Closure(ServerRequestInterface): ResponseInterface)|null $handler
     */
    public function __construct(?Closure $handler = null)
    {
        $this->handler = $handler ?? static fn (ServerRequestInterface $request): ResponseInterface => new Response();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->received = $request;

        return ($this->handler)($request);
    }

    public function receivedRequest(): ?ServerRequestInterface
    {
        return $this->received;
    }
}
