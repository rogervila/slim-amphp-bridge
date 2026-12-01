<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use Rogervila\SlimAmphpBridge\Testing\EventLoopGuard;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

final class EventLoopGuardTest extends TestCase
{
    use EventLoopGuard;

    protected function tearDown(): void
    {
        $this->assertNoLeakedEventLoopWatchers();
    }

    public function testCleanTestPasses(): void
    {
        $this->assertNoLeakedEventLoopWatchers();
        $this->addToAssertionCount(1);
    }

    public function testLeakedReferencedWatcherDetected(): void
    {
        $id = EventLoop::delay(3600, static function (): void {
        });

        try {
            $this->assertNoLeakedEventLoopWatchers();
            $detected = false;
        } catch (AssertionFailedError) {
            $detected = true;
        } finally {
            EventLoop::cancel($id);
        }

        self::assertTrue($detected);
    }

    public function testUnreferencedWatcherIgnored(): void
    {
        $id = EventLoop::delay(3600, static function (): void {
        });
        EventLoop::unreference($id);

        try {
            $this->assertNoLeakedEventLoopWatchers();
            $this->addToAssertionCount(1);
        } finally {
            EventLoop::cancel($id);
        }
    }
}
