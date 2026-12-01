<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Logging;

use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Rogervila\SlimAmphpBridge\Logging\SerializableContextProcessor;
use Rogervila\SlimAmphpBridge\Config\Secret;
use DateTimeImmutable;
use LogicException;
use Monolog\Level;
use Monolog\LogRecord;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

#[CoversClass(SerializableContextProcessor::class)]
final class SerializableContextProcessorTest extends TestCase
{
    public function testRecordWithAnExceptionWhoseTraceHoldsACancellationBecomesSerializable(): void
    {
        $exception = $this->throwWith(
            (new Psr17Factory())->createServerRequest('GET', '/')->withAttribute(
                'cancellation',
                new CompositeCancellation((new DeferredCancellation())->getCancellation(), new TimeoutCancellation(30)),
            ),
        );

        $record = new LogRecord(new DateTimeImmutable(), 'acme', Level::Error, 'failed', [
            'exception' => $exception,
            'request' => (new Psr17Factory())->createServerRequest('GET', '/'),
            'secret' => new Secret('s3cr3t'),
            'nested' => ['list' => [1, 'two']],
        ]);

        $processed = (new SerializableContextProcessor())($record);
        $serialized = serialize($processed);

        $context = $processed->context;
        self::assertIsArray($context['exception']);
        self::assertSame(RuntimeException::class, $context['exception']['class']);
        self::assertSame('outer for GET', $context['exception']['message']);
        self::assertIsArray($context['exception']['previous']);
        self::assertSame(LogicException::class, $context['exception']['previous']['class']);
        self::assertIsString($context['request']);
        self::assertStringStartsWith('[object Nyholm\Psr7\ServerRequest', $context['request']);
        self::assertSame(['list' => [1, 'two']], $context['nested']);
        self::assertStringNotContainsString('s3cr3t', $serialized);
    }

    /**
     * Returns an exception whose trace frames hold `$request` as an argument
     * (when zend.exception_ignore_args is off, the PHP default).
     */
    private function throwWith(ServerRequestInterface $request): RuntimeException
    {
        try {
            self::fail_with($request);
        } catch (RuntimeException $exception) {
            return $exception;
        }
    }

    private static function fail_with(ServerRequestInterface $request): never
    {
        throw new RuntimeException('outer for ' . $request->getMethod(), 0, new LogicException('inner'));
    }
}
