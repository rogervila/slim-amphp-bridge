<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Testing\CallableRequestHandler;

#[CoversClass(CallableRequestHandler::class)]
final class CallableRequestHandlerTest extends TestCase
{
    public function testDefaultsToAnEmpty200(): void
    {
        $handler = new CallableRequestHandler();

        $response = $handler->handle(new ServerRequest('GET', '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testDelegatesToTheClosureAndRecordsTheRequest(): void
    {
        $handler = new CallableRequestHandler(
            static fn (ServerRequestInterface $request): ResponseInterface => new Response(
                201,
                [],
                is_string($id = $request->getAttribute('id')) ? $id : '',
            ),
        );
        $request = (new ServerRequest('POST', '/items'))->withAttribute('id', 'abc');

        self::assertNull($handler->receivedRequest());
        $response = $handler->handle($request);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('abc', (string) $response->getBody());
        self::assertSame($request, $handler->receivedRequest());
    }
}
