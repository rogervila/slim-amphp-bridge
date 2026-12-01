<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use Rogervila\SlimAmphpBridge\Clock\Clock;
use DateTimeImmutable;

/**
 * Fixed-time clock for deterministic snapshots. Advance it explicitly when a
 * test needs time to move.
 */
final class FakeClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = '2026-01-01T00:00:00+00:00')
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable|string $now): void
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now);
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}
