<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Id;

use Random\RandomException;
use RuntimeException;

/**
 * Cryptographically-random identifiers rendered as lowercase hex (`hex(8)` is
 * 16 characters). Request ids are 16 random bytes (32 hex characters).
 */
final readonly class RandomIdGenerator implements IdGenerator
{
    public function hex(int $bytes): string
    {
        try {
            return bin2hex(random_bytes($bytes));
        } catch (RandomException $exception) {
            throw new RuntimeException('Failed to generate random identifier.', previous: $exception);
        }
    }

    public function requestId(): string
    {
        return $this->hex(16);
    }
}
