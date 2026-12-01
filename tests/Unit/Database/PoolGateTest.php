<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Database;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\NullCancellation;
use Amp\Sync\Lock;
use Amp\Cancellation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\Database\PoolGate;
use Rogervila\SlimAmphpBridge\Database\PoolQueueFullException;

use function Amp\async;
use function Amp\delay;

#[CoversClass(PoolGate::class)]
#[CoversClass(PoolQueueFullException::class)]
final class PoolGateTest extends TestCase
{
    public function testGrantsUpToMaxConcurrentAtOnce(): void
    {
        $gate = new PoolGate(2, 1);

        $first = $gate->acquire(new NullCancellation());
        $second = $gate->acquire(new NullCancellation());

        self::assertSame(2, $gate->running());
        self::assertSame(0, $gate->waiting());
    }

    public function testRejectsImmediatelyWhenTheQueueIsFull(): void
    {
        $gate = new PoolGate(1, 1);
        $held = $gate->acquire(new NullCancellation());
        async(static fn (): Lock => $gate->acquire(new NullCancellation()))->ignore();
        delay(0);
        self::assertSame(1, $gate->waiting());

        $this->expectException(PoolQueueFullException::class);
        $this->expectExceptionMessage('1 statements running and 1 waiting');
        $gate->acquire(new NullCancellation());
    }

    public function testAZeroQueueRejectsWhenEverySlotIsBusy(): void
    {
        $gate = new PoolGate(1, 0);
        $held = $gate->acquire(new NullCancellation());

        $this->expectException(PoolQueueFullException::class);
        $gate->acquire(new NullCancellation());
    }

    public function testReleaseHandsTheSlotToTheOldestWaiter(): void
    {
        $gate = new PoolGate(1, 2);
        $first = $gate->acquire(new NullCancellation());
        $sequence = [];
        $a = async(static function () use ($gate, &$sequence): void {
            $gate->acquire(new NullCancellation())->release();
            $sequence[] = 'a';
        });
        $b = async(static function () use ($gate, &$sequence): void {
            $gate->acquire(new NullCancellation())->release();
            $sequence[] = 'b';
        });
        delay(0);

        $first->release();
        $a->await();
        $b->await();

        self::assertSame(['a', 'b'], $sequence);
        self::assertSame(0, $gate->running());
        self::assertSame(0, $gate->waiting());
    }

    public function testACancelledWaiterLeavesTheQueueAtOnceAndNeverGetsTheSlot(): void
    {
        $gate = new PoolGate(1, 1);
        $held = $gate->acquire(new NullCancellation());

        try {
            $gate->acquire(self::cancelAfter(0.01));
            self::fail('Expected a cancellation');
        } catch (CancelledException) {
        }

        self::assertSame(0, $gate->waiting());
        $held->release();
        self::assertSame(0, $gate->running(), 'the slot must not go to the abandoned waiter');
        // The freed queue place is usable again.
        $again = $gate->acquire(new NullCancellation());
        self::assertSame(1, $gate->running());
    }

    public function testAnAlreadyCancelledCallerIsRejectedBeforeQueueing(): void
    {
        $gate = new PoolGate(1, 1);
        $deferred = new DeferredCancellation();
        $deferred->cancel();

        $this->expectException(CancelledException::class);
        try {
            $gate->acquire($deferred->getCancellation());
        } finally {
            self::assertSame(0, $gate->running());
        }
    }

    public function testRejectsInvalidSizes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PoolGate(0, 1);
    }

    public function testRejectsANegativeQueue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PoolGate(1, -1);
    }

    /**
     * TimeoutCancellation uses an unreferenced timer, so a test whose only
     * pending watcher is that timer would end the loop; this one is referenced.
     */
    private static function cancelAfter(float $seconds): Cancellation
    {
        $deferred = new DeferredCancellation();
        EventLoop::delay($seconds, static fn () => $deferred->cancel());

        return $deferred->getCancellation();
    }
}
