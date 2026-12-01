<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Clock;

use DateTimeImmutable;

/**
 * Injected source of the current time, so domain code never reads the system
 * clock directly. Tests inject a fixed-time fake so time-dependent output
 * (dates, generated values) is deterministic.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
