<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\Health\SingleFlight;
use RuntimeException;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

#[CoversClass(SingleFlight::class)]
final class SingleFlightTest extends TestCase
{
    public function testConcurrentCallersShareOneRun(): void
    {
        $runs = 0;
        $flight = new SingleFlight(static function () use (&$runs): int {
            ++$runs;
            delay(0.02);

            return $runs;
        }, 0.0);

        $results = await([
            async(static fn (): int => $flight->get()),
            async(static fn (): int => $flight->get()),
            async(static fn (): int => $flight->get()),
        ]);

        self::assertSame([1, 1, 1], $results);
        self::assertSame(1, $runs);
    }

    public function testTheResultIsReusedUntilTheTtlExpires(): void
    {
        $now = 100.0;
        $runs = 0;
        $flight = new SingleFlight(static function () use (&$runs): ?string {
            ++$runs;

            return null;
        }, 1.0, static function () use (&$now): float {
            return $now;
        });

        $flight->get();
        $now = 100.9;
        $flight->get();
        self::assertSame(1, $runs, 'a null result is cached too');

        $now = 101.1;
        $flight->get();
        self::assertSame(2, $runs);
    }

    public function testAThrownExceptionIsNotCached(): void
    {
        $runs = 0;
        $flight = new SingleFlight(static function () use (&$runs): int {
            if (++$runs === 1) {
                throw new RuntimeException('first run fails');
            }

            return $runs;
        }, 60.0);

        try {
            $flight->get();
            self::fail('Expected the task exception');
        } catch (RuntimeException) {
        }

        self::assertSame(2, $flight->get());
    }

    public function testACancelledCallerStopsWaitingWithoutStoppingTheRun(): void
    {
        $flight = new SingleFlight(static function (): string {
            delay(0.05);

            return 'done';
        }, 0.0);
        $deferred = new DeferredCancellation();
        EventLoop::delay(0.01, static fn () => $deferred->cancel());
        $other = async(static fn (): string => $flight->get());

        try {
            $flight->get($deferred->getCancellation());
            self::fail('Expected a cancellation');
        } catch (CancelledException) {
        }

        self::assertSame('done', $other->await());
    }

    public function testRejectsANegativeTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SingleFlight(static fn (): int => 1, -1.0);
    }
}
