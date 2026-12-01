<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Id;

/**
 * Injected generator of opaque identifiers (random hex tokens and request
 * correlation ids that tie together the log records of one call). Tests
 * inject a deterministic fake for stable output.
 */
interface IdGenerator
{
    /**
     * @param positive-int $bytes number of random bytes; the token is 2*$bytes hex chars
     */
    public function hex(int $bytes): string;

    /**
     * A request-correlation id (used by the request-id middleware and logs).
     */
    public function requestId(): string;
}
