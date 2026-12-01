<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Middleware;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Rogervila\SlimAmphpBridge\Middleware\ErrorLoggingMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;
use Rogervila\SlimAmphpBridge\Testing\CallableRequestHandler;
use RuntimeException;
use Slim\Exception\HttpException;
use Slim\Exception\HttpInternalServerErrorException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Throwable;

use function Amp\delay;

#[CoversClass(ErrorLoggingMiddleware::class)]
final class ErrorLoggingMiddlewareTest extends TestCase
{
    private TestHandler $handler;

    private ErrorLoggingMiddleware $middleware;

    protected function setUp(): void
    {
        $this->handler = new TestHandler();
        $this->middleware = new ErrorLoggingMiddleware(new Logger('test', [$this->handler]));
    }

    public function testPassesResponsesThroughWithoutLogging(): void
    {
        $response = $this->middleware->process(
            self::request(),
            new CallableRequestHandler(static fn (): Response => new Response(500)),
        );

        self::assertSame(500, $response->getStatusCode());
        delay(0); // records are emitted off the request fiber
        self::assertSame([], $this->handler->getRecords());
    }

    public function testLogsUnexpectedErrorOnceWithRequestContextAndRethrows(): void
    {
        $error = new RuntimeException('kaboom');

        $thrown = $this->process(self::request()->withAttribute(RequestIdMiddleware::ATTRIBUTE, 'rid-9'), $error);

        self::assertSame($error, $thrown);
        delay(0); // records are emitted off the request fiber
        $records = $this->handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame('Unhandled error', $records[0]->message);
        self::assertSame('ERROR', $records[0]->level->getName());
        self::assertSame([
            'request_id' => 'rid-9',
            'method' => 'POST',
            'path' => '/items',
            'exception' => $error,
        ], $records[0]->context);
    }

    public function testDoesNotLogClientHttpErrors(): void
    {
        $request = self::request();

        $this->process($request, new HttpNotFoundException($request));
        $this->process($request, new HttpMethodNotAllowedException($request));

        delay(0); // records are emitted off the request fiber
        self::assertSame([], $this->handler->getRecords());
    }

    public function testLogsServerHttpErrors(): void
    {
        $request = self::request();
        $error = new HttpInternalServerErrorException($request);

        self::assertSame($error, $this->process($request, $error));
        delay(0); // records are emitted off the request fiber
        self::assertCount(1, $this->handler->getRecords());
    }

    public function testLogsHttpExceptionsWithAServerErrorCode(): void
    {
        $request = self::request();

        $this->process($request, new HttpException($request, 'upstream down', 503));

        delay(0); // records are emitted off the request fiber
        self::assertCount(1, $this->handler->getRecords());
    }

    public function testAThrowingLoggerNeverReplacesTheOriginalException(): void
    {
        $logger = new class () extends \Psr\Log\AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \LogicException('log sink down');
            }
        };
        $this->middleware = new ErrorLoggingMiddleware($logger);
        $error = new RuntimeException('kaboom');

        $thrown = $this->process(self::request(), $error);
        delay(0);

        self::assertSame($error, $thrown);
    }

    private function process(ServerRequestInterface $request, Throwable $error): Throwable
    {
        try {
            $this->middleware->process($request, new CallableRequestHandler(static function () use ($error): Response {
                throw $error;
            }));
        } catch (Throwable $thrown) {
            return $thrown;
        }

        self::fail('Expected the handler exception to propagate');
    }

    private static function request(): ServerRequestInterface
    {
        return (new Psr17Factory())->createServerRequest('POST', '/items?debug=1');
    }
}
