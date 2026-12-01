<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Clock;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Clock\SystemClock;

#[CoversClass(SystemClock::class)]
final class SystemClockTest extends TestCase
{
    public function testReturnsTheCurrentTimeInTheProcessTimeZone(): void
    {
        $before = time();
        $now = (new SystemClock())->now();
        $after = time();

        self::assertGreaterThanOrEqual($before, $now->getTimestamp());
        self::assertLessThanOrEqual($after, $now->getTimestamp());
        self::assertSame(date_default_timezone_get(), $now->getTimezone()->getName());
    }

    public function testEveryCallReadsTheClockAgain(): void
    {
        $clock = new SystemClock();
        $first = $clock->now();
        usleep(1000);

        self::assertGreaterThan($first, $clock->now());
    }
}
