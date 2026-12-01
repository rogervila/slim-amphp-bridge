<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Middleware;

use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;
use Rogervila\SlimAmphpBridge\Testing\FakeIdGenerator;
use Rogervila\SlimAmphpBridge\Testing\CallableRequestHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

#[CoversClass(RequestIdMiddleware::class)]
final class RequestIdMiddlewareTest extends TestCase
{
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    public function testGeneratesIdWhenInboundHeaderIsAbsent(): void
    {
        $middleware = new RequestIdMiddleware(new FakeIdGenerator(['generated-id']));

        $handler = new CallableRequestHandler(fn (ServerRequestInterface $request): Response => (new Response())
            ->withHeader('X-Seen-Attribute', self::stringAttribute($request)));

        $response = $middleware->process($this->psr17->createServerRequest('GET', '/'), $handler);

        self::assertSame('generated-id', $response->getHeaderLine(RequestIdMiddleware::HEADER));
        self::assertSame('generated-id', $response->getHeaderLine('X-Seen-Attribute'));
    }

    public function testReusesValidInboundId(): void
    {
        $middleware = new RequestIdMiddleware(new FakeIdGenerator(['generated-id']));

        $request = $this->psr17->createServerRequest('GET', '/')
            ->withHeader(RequestIdMiddleware::HEADER, 'client-abc.123');

        $response = $middleware->process($request, new CallableRequestHandler());

        self::assertSame('client-abc.123', $response->getHeaderLine(RequestIdMiddleware::HEADER));
    }

    public function testRejectsMalformedInboundIdAndGeneratesOne(): void
    {
        $middleware = new RequestIdMiddleware(new FakeIdGenerator(['generated-id']));

        $request = $this->psr17->createServerRequest('GET', '/')
            ->withHeader(RequestIdMiddleware::HEADER, 'bad id with spaces');

        $response = $middleware->process($request, new CallableRequestHandler());

        self::assertSame('generated-id', $response->getHeaderLine(RequestIdMiddleware::HEADER));
    }

    public function testRejectsOverlongInboundIdButAcceptsTheMaximumLength(): void
    {
        $middleware = new RequestIdMiddleware(new FakeIdGenerator(['generated-1', 'generated-2']));

        $tooLong = $this->psr17->createServerRequest('GET', '/')
            ->withHeader(RequestIdMiddleware::HEADER, str_repeat('a', 129));
        $maximum = $this->psr17->createServerRequest('GET', '/')
            ->withHeader(RequestIdMiddleware::HEADER, str_repeat('b', 128));

        self::assertSame(
            'generated-1',
            $middleware->process($tooLong, new CallableRequestHandler())->getHeaderLine(RequestIdMiddleware::HEADER),
        );
        self::assertSame(
            str_repeat('b', 128),
            $middleware->process($maximum, new CallableRequestHandler())->getHeaderLine(RequestIdMiddleware::HEADER),
        );
    }

    private static function stringAttribute(ServerRequestInterface $request): string
    {
        $id = $request->getAttribute(RequestIdMiddleware::ATTRIBUTE);
        self::assertIsString($id);

        return $id;
    }

    public function testWireNamesAreStable(): void
    {
        self::assertSame('X-Request-Id', RequestIdMiddleware::HEADER);
        self::assertSame('request_id', RequestIdMiddleware::ATTRIBUTE);
    }
}
