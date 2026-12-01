<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Testing\FakeClock;

#[CoversClass(FakeClock::class)]
final class FakeClockTest extends TestCase
{
    public function testDefaultsToAFixedInstantAndNeverMovesOnItsOwn(): void
    {
        $clock = new FakeClock();

        self::assertSame('2026-01-01T00:00:00+00:00', $clock->now()->format(DATE_ATOM));
        self::assertEquals($clock->now(), $clock->now());
    }

    public function testAcceptsAStringOrAnInstance(): void
    {
        $instant = new DateTimeImmutable('2030-05-06T07:08:09+02:00');

        self::assertSame($instant, (new FakeClock($instant))->now());
        self::assertSame('2030-05-06T07:08:09+02:00', (new FakeClock('2030-05-06T07:08:09+02:00'))->now()->format(DATE_ATOM));
    }

    public function testSetAndAdvanceMoveTheClockExplicitly(): void
    {
        $clock = new FakeClock('2026-01-01T00:00:00+00:00');

        $clock->advance('+90 seconds');
        self::assertSame('2026-01-01T00:01:30+00:00', $clock->now()->format(DATE_ATOM));

        $clock->set('2027-02-03T04:05:06+00:00');
        self::assertSame('2027-02-03T04:05:06+00:00', $clock->now()->format(DATE_ATOM));

        $clock->set(new DateTimeImmutable('2028-01-01T00:00:00+00:00'));
        $clock->advance('-1 day');
        self::assertSame('2027-12-31T00:00:00+00:00', $clock->now()->format(DATE_ATOM));
    }
}
