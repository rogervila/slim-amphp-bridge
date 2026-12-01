<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Middleware;

use Rogervila\SlimAmphpBridge\Middleware\AccessLogMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;
use Rogervila\SlimAmphpBridge\Testing\CallableRequestHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Amp\Http\Server\Middleware\Forwarded;
use Amp\Socket\InternetAddress;
use Psr\Log\AbstractLogger;
use Rogervila\SlimAmphpBridge\Logging\DeferredLog;
use RuntimeException;

use function Amp\delay;

#[CoversClass(AccessLogMiddleware::class)]
#[CoversClass(DeferredLog::class)]
final class AccessLogMiddlewareTest extends TestCase
{
    public function testLogsOneInfoRecordWithRequestContext(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $middleware = new AccessLogMiddleware($logger);

        $request = (new Psr17Factory())->createServerRequest('GET', '/items')
            ->withAttribute(RequestIdMiddleware::ATTRIBUTE, 'rid-1');
        $inner = new CallableRequestHandler(static fn (): Response => new Response(201));

        $response = $middleware->process($request, $inner);

        self::assertSame(201, $response->getStatusCode());
        delay(0); // records are emitted off the request fiber
        self::assertTrue($handler->hasInfoRecords());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        $context = $records[0]->context;
        self::assertSame('rid-1', $context['request_id']);
        self::assertSame('GET', $context['method']);
        self::assertSame('/items', $context['path']);
        self::assertSame(201, $context['status']);
        self::assertArrayHasKey('duration_ms', $context);
    }

    public function testLogsErrorAndRethrowsOnException(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $middleware = new AccessLogMiddleware($logger);

        $request = (new Psr17Factory())->createServerRequest('POST', '/boom');
        $inner = new CallableRequestHandler(static function (): Response {
            throw new RuntimeException('kaboom');
        });

        try {
            $middleware->process($request, $inner);
            self::fail('Expected exception to propagate');
        } catch (RuntimeException $exception) {
            self::assertSame('kaboom', $exception->getMessage());
        }

        delay(0); // records are emitted off the request fiber
        self::assertTrue($handler->hasErrorRecords());
        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame('request failed', $records[0]->message);
        self::assertSame(500, $records[0]->context['status']);
        self::assertSame('POST', $records[0]->context['method']);
        self::assertSame('/boom', $records[0]->context['path']);
        self::assertNull($records[0]->context['request_id']);
        self::assertInstanceOf(RuntimeException::class, $records[0]->context['exception']);
    }

    public function testRecordFieldsAndMessageAreStable(): void
    {
        $handler = new TestHandler();
        $middleware = new AccessLogMiddleware(new Logger('test', [$handler]));

        $middleware->process(
            (new Psr17Factory())->createServerRequest('GET', '/x?secret=1'),
            new CallableRequestHandler(static fn (): Response => new Response(404)),
        );

        delay(0); // records are emitted off the request fiber
        $record = $handler->getRecords()[0];
        self::assertSame('request', $record->message);
        self::assertSame(['request_id', 'method', 'path', 'status', 'client', 'duration_ms'], array_keys($record->context));
        self::assertSame('/x', $record->context['path'], 'The query string is never logged');
        self::assertIsFloat($record->context['duration_ms']);
        self::assertGreaterThanOrEqual(0.0, $record->context['duration_ms']);
    }

    public function testAThrowingLoggerNeverFailsASuccessfulRequest(): void
    {
        $logger = new class () extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new RuntimeException('log sink down');
            }
        };

        $response = (new AccessLogMiddleware($logger))->process(
            (new Psr17Factory())->createServerRequest('GET', '/ok'),
            new CallableRequestHandler(static fn (): Response => new Response(200)),
        );
        delay(0);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testASlowLoggerDoesNotDelayTheResponse(): void
    {
        $logger = new class () extends AbstractLogger {
            public int $written = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                delay(0.3); // e.g. waiting on cluster IPC
                ++$this->written;
            }
        };

        $start = hrtime(true);
        (new AccessLogMiddleware($logger))->process(
            (new Psr17Factory())->createServerRequest('GET', '/ok'),
            new CallableRequestHandler(static fn (): Response => new Response(200)),
        );

        self::assertLessThan(0.1, (hrtime(true) - $start) / 1e9);
        self::assertSame(0, $logger->written);
        delay(0.4);
        self::assertSame(1, $logger->written);
    }

    public function testClientIsThePeerAddressWithoutATrustedProxy(): void
    {
        $request = (new Psr17Factory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '203.0.113.7']);

        self::assertSame('203.0.113.7', AccessLogMiddleware::clientAddress($request));
        self::assertNull(AccessLogMiddleware::clientAddress((new Psr17Factory())->createServerRequest('GET', '/')));
    }

    public function testClientIsTheForwardedAddressSetByTheForwardedMiddleware(): void
    {
        $handler = new TestHandler();
        $request = (new Psr17Factory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => '10.0.0.2'])
            ->withAttribute(Forwarded::class, new Forwarded(new InternetAddress('198.51.100.9', 0), []));

        (new AccessLogMiddleware(new Logger('test', [$handler])))->process(
            $request,
            new CallableRequestHandler(static fn (): Response => new Response(200)),
        );
        delay(0);

        self::assertSame('198.51.100.9', $handler->getRecords()[0]->context['client']);
    }
}
