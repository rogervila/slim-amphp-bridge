<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use PHPUnit\Framework\Assert;
use Revolt\EventLoop;

/**
 * Detects Revolt watchers a test left behind.
 *
 * Use in a TestCase:
 *
 *     use EventLoopGuard;
 *
 *     protected function tearDown(): void
 *     {
 *         $this->assertNoLeakedEventLoopWatchers();
 *     }
 *
 * Only referenced + enabled watchers count; unreferenced ones (e.g. driver
 * internals, signal handlers set unreferenced) are ignored. Cancel watchers in
 * the test (EventLoop::cancel($id)) to fix a failure.
 */
trait EventLoopGuard
{
    protected function assertNoLeakedEventLoopWatchers(): void
    {
        $leaked = [];
        foreach (EventLoop::getIdentifiers() as $id) {
            if (EventLoop::isEnabled($id) && EventLoop::isReferenced($id)) {
                $leaked[] = $id . ' (' . EventLoop::getType($id)->name . ')';
            }
        }

        Assert::assertSame([], $leaked, 'Leaked referenced event-loop watchers: ' . implode(', ', $leaked));
    }
}
