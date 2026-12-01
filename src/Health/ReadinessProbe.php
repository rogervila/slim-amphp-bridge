<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use Amp\Cancellation;

/**
 * Readiness check for `/readyz`: are the backing resources reachable? Returns a
 * map of dependency name to reachability. Never throws — a failed dependency is
 * reported as `false`, not an exception.
 */
interface ReadinessProbe
{
    /**
     * @param Cancellation|null $cancellation the caller's deadline (the request Cancellation);
     *                                        when it fires, unfinished dependencies report `false`
     *
     * @return array<string, bool> dependency name => reachable
     */
    public function check(?Cancellation $cancellation = null): array;
}
