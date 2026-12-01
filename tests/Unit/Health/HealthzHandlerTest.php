<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use Rogervila\SlimAmphpBridge\Health\AlwaysHealthyProbe;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbe;
use Rogervila\SlimAmphpBridge\Health\HealthzHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Amp\Cancellation;
use Amp\NullCancellation;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;

#[CoversClass(HealthzHandler::class)]
final class HealthzHandlerTest extends TestCase
{
    public function testReturns200WhenProbeSucceeds(): void
    {
        $handler = new HealthzHandler(new AlwaysHealthyProbe(), new NullLogger());

        $response = ($handler)((new Psr17Factory())->createServerRequest('GET', '/healthz'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
    }

    public function testPassesTheRequestCancellationToTheProbe(): void
    {
        $cancellation = new NullCancellation();
        $probe = new class () implements DatabaseHealthProbe {
            public ?Cancellation $received = null;

            public function check(?Cancellation $cancellation = null): void
            {
                $this->received = $cancellation;
            }
        };
        $request = (new Psr17Factory())->createServerRequest('GET', '/healthz')
            ->withAttribute(DeadlineMiddleware::ATTRIBUTE, $cancellation);

        (new HealthzHandler($probe, new NullLogger()))($request, new Response());

        self::assertSame($cancellation, $probe->received);
    }

    public function testReturns500WithSanitizedMessageWhenProbeThrows(): void
    {
        $probe = new class () implements DatabaseHealthProbe {
            public function check(?\Amp\Cancellation $cancellation = null): void
            {
                throw new RuntimeException('SQLSTATE[HY000] connection refused to 192.0.2.5');
            }
        };

        $logs = new TestHandler();
        $handler = new HealthzHandler($probe, new Logger('test', [$logs]));

        $response = ($handler)((new Psr17Factory())->createServerRequest('GET', '/healthz'), new Response());

        self::assertSame(500, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertSame('{"status":"error","message":"database unavailable"}', $body);
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertTrue($logs->hasErrorThatContains('Healthz DB check failed'));
        self::assertStringContainsString('"status":"error"', $body);
        self::assertStringContainsString('database unavailable', $body);
        // The raw DB error (host/SQLSTATE) must never leak to the client.
        self::assertStringNotContainsString('192.0.2.5', $body);
        self::assertStringNotContainsString('SQLSTATE', $body);
    }
}
