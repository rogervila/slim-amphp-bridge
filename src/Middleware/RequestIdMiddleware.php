<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Middleware;

use Rogervila\SlimAmphpBridge\Id\IdGenerator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Assigns a correlation id to every request (reusing a valid inbound
 * `X-Request-Id`, otherwise generating one) and echoes it on the response. The
 * id is exposed as a request attribute for the access log and error handlers.
 */
final readonly class RequestIdMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE = 'request_id';
    public const HEADER = 'X-Request-Id';

    public function __construct(private IdGenerator $ids)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $request->getHeaderLine(self::HEADER);
        if (!$this->isValid($id)) {
            $id = $this->ids->requestId();
        }

        $response = $handler->handle($request->withAttribute(self::ATTRIBUTE, $id));

        return $response->withHeader(self::HEADER, $id);
    }

    private function isValid(string $id): bool
    {
        // Constrain an inbound id so it cannot inject into logs or headers.
        return preg_match('/^[A-Za-z0-9._-]{1,128}$/', $id) === 1;
    }
}
