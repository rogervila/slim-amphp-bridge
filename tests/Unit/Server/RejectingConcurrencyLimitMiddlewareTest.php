<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Server;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;
use League\Uri\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ValueError;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

#[CoversClass(RejectingConcurrencyLimitMiddleware::class)]
final class RejectingConcurrencyLimitMiddlewareTest extends TestCase
{
    public function testRejectsTheExcessImmediatelyWith503(): void
    {
        $middleware = new RejectingConcurrencyLimitMiddleware(2);

        // Completion sequence, recorded by each fiber; no wall-clock (deterministic
        // under parallel test runs).
        $finished = [];
        $slow = new ClosureRequestHandler(static function () use (&$finished): Response {
            delay(0.05);
            $finished[] = 'slow';

            return new Response(200, [], 'ok');
        });
        $call = function () use ($middleware, $slow, &$finished): Response {
            $response = $middleware->handleRequest($this->request(), $slow);
            if ($response->getStatus() === 503) {
                $finished[] = 'rejected';
            }

            return $response;
        };

        $responses = await([async($call), async($call), async($call)]);

        $statuses = [];
        foreach ($responses as $response) {
            self::assertInstanceOf(Response::class, $response);
            $statuses[] = $response->getStatus();
        }
        sort($statuses);

        self::assertSame([200, 200, 503], $statuses);
        self::assertSame(['rejected', 'slow', 'slow'], $finished, 'the excess request must not wait for a slot');
        self::assertSame(0, $middleware->inFlight());
    }

    public function testHealthEndpointsAreNeverLimitedAndRejectionsAreCounted(): void
    {
        $middleware = new RejectingConcurrencyLimitMiddleware(1);
        $slow = new ClosureRequestHandler(static function (): Response {
            delay(0.05);

            return new Response(200);
        });

        $busy = async(fn () => $middleware->handleRequest($this->request('/api/items'), $slow));
        delay(0.01);

        $health = $middleware->handleRequest($this->request('/healthz'), new ClosureRequestHandler(
            static fn (): Response => new Response(200),
        ));
        $rejected = $middleware->handleRequest($this->request('/api/items'), $slow);
        $busy->await();

        self::assertSame(200, $health->getStatus());
        self::assertSame(503, $rejected->getStatus());
        self::assertSame(1, $middleware->rejected());
    }

    public function testSlotIsReleasedWhenTheHandlerThrows(): void
    {
        $middleware = new RejectingConcurrencyLimitMiddleware(1);
        $failing = new ClosureRequestHandler(static function (): Response {
            throw new RuntimeException('boom');
        });

        try {
            $middleware->handleRequest($this->request(), $failing);
        } catch (RuntimeException) {
        }

        self::assertSame(0, $middleware->inFlight());
    }

    public function testRejectionResponseBytesAreStable(): void
    {
        $middleware = new RejectingConcurrencyLimitMiddleware(1);
        $busy = async(fn () => $middleware->handleRequest($this->request(), new ClosureRequestHandler(
            static function (): Response {
                delay(0.02);

                return new Response(200);
            },
        )));
        delay(0.005);

        $rejected = $middleware->handleRequest($this->request(), new ClosureRequestHandler(
            static fn (): Response => new Response(200),
        ));
        $busy->await();

        self::assertSame(503, $rejected->getStatus());
        self::assertSame('text/plain; charset=utf-8', $rejected->getHeader('content-type'));
        self::assertSame('1', $rejected->getHeader('retry-after'));
        self::assertSame('Service Unavailable', $rejected->getBody()->read());
    }

    public function testEveryDefaultOperationalPathIsExempt(): void
    {
        self::assertSame(['/healthz', '/readyz', '/metrics'], RejectingConcurrencyLimitMiddleware::DEFAULT_EXEMPT_PATHS);

        $middleware = new RejectingConcurrencyLimitMiddleware(1);
        $statuses = $this->statusesWhileBusy($middleware, ['/healthz', '/readyz', '/metrics', '/healthz/', '/other']);

        self::assertSame([200, 200, 200, 503, 503], $statuses, 'exempt paths match exactly');
        self::assertSame(2, $middleware->rejected());
    }

    public function testCustomExemptPathsReplaceTheDefaults(): void
    {
        $middleware = new RejectingConcurrencyLimitMiddleware(1, ['/ping']);

        self::assertSame([200, 503], $this->statusesWhileBusy($middleware, ['/ping', '/healthz']));
    }

    public function testRejectsANonPositiveLimit(): void
    {
        $this->expectException(ValueError::class);
        new RejectingConcurrencyLimitMiddleware(0);
    }

    /**
     * Holds the only slot with a slow request, then sends one request per path.
     *
     * @param list<string> $paths
     *
     * @return list<int>
     */
    private function statusesWhileBusy(RejectingConcurrencyLimitMiddleware $middleware, array $paths): array
    {
        $busy = async(fn () => $middleware->handleRequest($this->request('/busy'), new ClosureRequestHandler(
            static function (): Response {
                delay(0.02);

                return new Response(200);
            },
        )));
        delay(0.005);

        $statuses = [];
        foreach ($paths as $path) {
            $statuses[] = $middleware->handleRequest($this->request($path), new ClosureRequestHandler(
                static fn (): Response => new Response(200),
            ))->getStatus();
        }
        $busy->await();

        return $statuses;
    }

    private function request(string $path = '/'): Request
    {
        return new Request(self::createStub(Client::class), 'GET', Http::new('http://localhost' . $path));
    }
}
