<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Database;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Mysql\MysqlLink;
use Amp\Mysql\MysqlResult;
use Amp\NullCancellation;
use Amp\Cancellation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\Database\Db;
use Rogervila\SlimAmphpBridge\Database\GatedResult;
use Rogervila\SlimAmphpBridge\Database\PoolGate;
use Rogervila\SlimAmphpBridge\Database\PoolQueueFullException;
use RuntimeException;

use function Amp\async;
use function Amp\delay;

#[CoversClass(Db::class)]
#[CoversClass(GatedResult::class)]
final class DbTest extends TestCase
{
    public function testHoldsTheSlotUntilTheResultIsDropped(): void
    {
        $result = $this->createStub(MysqlResult::class);
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::once())->method('execute')->with('SELECT ?', [1])->willReturn($result);
        $gate = new PoolGate(1, 0);

        $returned = Db::execute($link, 'SELECT ?', [1], new NullCancellation(), $gate);
        self::assertInstanceOf(GatedResult::class, $returned);
        self::assertSame(1, $gate->running(), 'a live pooled result keeps its connection busy');

        unset($returned);
        delay(0); // the destructor drains the rows in the background, then frees the slot
        self::assertSame(0, $gate->running());
    }

    public function testReadingEveryRowFreesTheSlot(): void
    {
        $result = $this->createStub(MysqlResult::class);
        $result->method('fetchRow')->willReturnOnConsecutiveCalls(['n' => 1], null);
        $link = $this->createStub(MysqlLink::class);
        $link->method('query')->willReturn($result);
        $gate = new PoolGate(1, 0);

        $gated = Db::query($link, 'SELECT 1 AS n', new NullCancellation(), $gate);
        self::assertSame(['n' => 1], $gated->fetchRow());
        self::assertSame(1, $gate->running());
        self::assertNull($gated->fetchRow());
        self::assertSame(0, $gate->running(), 'consumed while the caller still holds the result');
    }

    public function testWithoutAGateTheDriverResultIsReturnedAsIs(): void
    {
        $result = $this->createStub(MysqlResult::class);
        $link = $this->createStub(MysqlLink::class);
        $link->method('query')->willReturn($result);

        self::assertSame($result, Db::query($link, 'SELECT 1', new NullCancellation()));
    }

    public function testAFailedStatementReleasesTheSlotAtOnce(): void
    {
        $link = $this->createStub(MysqlLink::class);
        $link->method('query')->willThrowException(new RuntimeException('syntax error'));
        $gate = new PoolGate(1, 0);

        try {
            Db::query($link, 'SELEC 1', new NullCancellation(), $gate);
            self::fail('Expected the statement error');
        } catch (RuntimeException) {
        }

        self::assertSame(0, $gate->running());
    }

    public function testACallerCancelledWhileQueuedNeverSendsItsSql(): void
    {
        $gate = new PoolGate(1, 4);
        $held = $gate->acquire(new NullCancellation());
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::never())->method('query');

        try {
            Db::query($link, 'SELECT 1', self::cancelAfter(0.01), $gate);
            self::fail('Expected a cancellation');
        } catch (CancelledException) {
        }

        $held->release();
        delay(0.01);
        self::assertSame(0, $gate->running());
        self::assertSame(0, $gate->waiting());
    }

    public function testAFullQueueRejectsWithoutSendingSql(): void
    {
        $gate = new PoolGate(1, 0);
        $held = $gate->acquire(new NullCancellation());
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::never())->method('query');

        try {
            $this->expectException(PoolQueueFullException::class);
            Db::query($link, 'SELECT 1', new NullCancellation(), $gate);
        } finally {
            $held->release();
        }
    }

    public function testAnAlreadyCancelledCallerSendsNothing(): void
    {
        $deferred = new DeferredCancellation();
        $deferred->cancel();
        $link = $this->createMock(MysqlLink::class);
        $link->expects(self::never())->method('query');

        $this->expectException(CancelledException::class);
        Db::query($link, 'SELECT 1', $deferred->getCancellation());
    }

    public function testTheSlotIsHeldUntilAnAbandonedStatementFinishes(): void
    {
        $link = $this->createStub(MysqlLink::class);
        $link->method('query')->willReturnCallback(function (): MysqlResult {
            delay(0.1);

            // Nobody keeps the result of an abandoned statement.
            return $this->createStub(MysqlResult::class);
        });
        $gate = new PoolGate(1, 1);

        try {
            Db::query($link, 'SELECT SLEEP(1)', self::cancelAfter(0.01), $gate);
            self::fail('Expected a cancellation');
        } catch (CancelledException) {
        }

        self::assertSame(1, $gate->running(), 'the sent statement still occupies its connection');
        delay(0.2);
        gc_collect_cycles();
        delay(0);
        self::assertSame(0, $gate->running());
    }

    public function testAnOrphanedFailureIsNotReportedAsUnhandled(): void
    {
        $link = $this->createStub(MysqlLink::class);
        $link->method('query')->willReturnCallback(static function (): MysqlResult {
            delay(0.05);

            throw new RuntimeException('server gone away');
        });

        try {
            Db::query($link, 'SELECT 1', self::cancelAfter(0.01));
            self::fail('Expected a cancellation');
        } catch (CancelledException) {
        }

        // Would throw UnhandledFutureError from the event loop if not ignored.
        async(static fn () => delay(0.1))->await();
        gc_collect_cycles();
        delay(0);
        $this->addToAssertionCount(1);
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
