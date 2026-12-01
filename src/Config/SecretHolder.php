<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use LogicException;

/**
 * Holds the plain value captured by {@see Secret}'s closure, so dumping that
 * closure (print_r/var_dump of an `(array)` cast of a Secret) shows a redacted
 * object instead of the value.
 *
 * @internal
 */
final readonly class SecretHolder
{
    public function __construct(public string $value)
    {
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '***redacted***'];
    }

    /**
     * @return array<string, string>
     */
    public function __serialize(): array
    {
        return ['value' => '***redacted***'];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('A secret cannot be unserialized.');
    }
}
