<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Clock;

use DateTimeImmutable;

/**
 * Wall-clock time from the system. The process time zone (PHP
 * `date.timezone` / `date_default_timezone_set()`) governs the returned zone.
 */
final readonly class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
