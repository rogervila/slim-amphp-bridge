<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Middleware;

use Amp\Cancellation;
use Amp\CancelledException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Testing\CallableRequestHandler;
use Revolt\EventLoop;
use RuntimeException;

use function Amp\delay;

#[CoversClass(DeadlineMiddleware::class)]
final class DeadlineMiddlewareTest extends TestCase
{
    /** @var array<string> watchers that existed before the test (other tests may leave some behind) */
    private array $watchersBefore = [];

    protected function setUp(): void
    {
        $this->watchersBefore = EventLoop::getIdentifiers();
    }

    protected function tearDown(): void
    {
        // The deadline timer must never outlive the request.
        $leaked = [];
        foreach (array_diff(EventLoop::getIdentifiers(), $this->watchersBefore) as $id) {
            if (EventLoop::isEnabled($id) && EventLoop::isReferenced($id)) {
                $leaked[] = $id;
            }
        }

        self::assertSame([], $leaked, 'Leaked referenced event-loop watchers');
    }

    public function testAttachesACancellationAndPassesResponseThrough(): void
    {
        $middleware = new DeadlineMiddleware(30.0);

        $seen = null;
        $inner = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen): Response {
            $seen = $request->getAttribute(DeadlineMiddleware::ATTRIBUTE);

            return new Response(204);
        });

        $response = $middleware->process(self::request(), $inner);

        self::assertSame(204, $response->getStatusCode());
        self::assertInstanceOf(Cancellation::class, $seen);
    }

    public function testCancellationIsRequestedOnceTheRequestFinishes(): void
    {
        $seen = null;
        $inner = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen): Response {
            $seen = $request->getAttribute(DeadlineMiddleware::ATTRIBUTE);
            self::assertInstanceOf(Cancellation::class, $seen);
            self::assertFalse($seen->isRequested());

            return new Response(200);
        });

        (new DeadlineMiddleware(30.0))->process(self::request(), $inner);

        self::assertInstanceOf(Cancellation::class, $seen);
        self::assertTrue($seen->isRequested());
    }

    public function testCancellationIsRequestedOnceTheRequestThrows(): void
    {
        $seen = null;
        $inner = new CallableRequestHandler(function (ServerRequestInterface $request) use (&$seen): Response {
            $seen = $request->getAttribute(DeadlineMiddleware::ATTRIBUTE);

            throw new RuntimeException('boom');
        });

        try {
            (new DeadlineMiddleware(30.0))->process(self::request(), $inner);
            self::fail('Expected the handler exception to propagate');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        self::assertInstanceOf(Cancellation::class, $seen);
        self::assertTrue($seen->isRequested());
    }

    public function testCancellationFiresWhenTheDeadlinePasses(): void
    {
        $inner = new CallableRequestHandler(function (ServerRequestInterface $request): Response {
            $cancellation = $request->getAttribute(DeadlineMiddleware::ATTRIBUTE);
            self::assertInstanceOf(Cancellation::class, $cancellation);

            try {
                delay(1.0, cancellation: $cancellation);
            } catch (CancelledException) {
                return new Response(504);
            }

            return new Response(200);
        });

        $start = hrtime(true);
        $response = (new DeadlineMiddleware(0.05))->process(self::request(), $inner);

        self::assertSame(504, $response->getStatusCode());
        self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9);
    }

    private static function request(): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest('GET', '/');
    }
}
