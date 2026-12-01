<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

/**
 * No-op probe for `/healthz` when the liveness check must not depend on a
 * database (no database configured, or the database check disabled, and in
 * tests that must not depend on a database).
 */
final readonly class AlwaysHealthyProbe implements DatabaseHealthProbe
{
    public function check(?\Amp\Cancellation $cancellation = null): void
    {
        // Liveness only; nothing to verify.
    }
}
