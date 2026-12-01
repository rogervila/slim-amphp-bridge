<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Example\Platform;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Clock\Clock;
use Rogervila\SlimAmphpBridge\Http\ResponseAs;
use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;

/**
 * `GET /hello/{name}`: an autowired handler of the platform example. It is
 * stateless, so one instance safely serves every concurrent request.
 */
final readonly class GreetingHandler
{
    public function __construct(private Clock $clock)
    {
    }

    /**
     * @param array<string, string> $args
     */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return ResponseAs::json($response, [
            'hello' => $args['name'] ?? 'world',
            'time' => $this->clock->now()->format(DATE_ATOM),
            'request_id' => $request->getAttribute(RequestIdMiddleware::ATTRIBUTE),
        ]);
    }
}
