<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cancellation;
use Throwable;

/**
 * Liveness check behind `/healthz` (typically a `SELECT 1` ping against the
 * primary database, or a no-op). Throws on failure.
 */
interface DatabaseHealthProbe
{
    /**
     * @param Cancellation|null $cancellation the caller's deadline (the request Cancellation)
     *
     * @throws Throwable when the database is unreachable, the probe query fails or $cancellation fires
     */
    public function check(?Cancellation $cancellation = null): void;
}
