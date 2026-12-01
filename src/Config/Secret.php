<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use Closure;
use JsonSerializable;
use LogicException;
use Stringable;

/**
 * A secret value (database password, API key, access token) that never reveals
 * itself through string coercion, logging, JSON encoding, var_dump(),
 * print_r(), var_export(), serialize() or an `(array)` cast.
 * Call {@see reveal()} explicitly at the single point of use (e.g. building a
 * connection config). Never log or echo a revealed secret.
 *
 * The value is not stored in a property: it lives in a closure, so `(array)`
 * casts and var_export() show only an empty `Closure`. Dumping the closure
 * itself (print_r/var_dump of the `(array)` cast) shows a holder that is
 * redacted too. Reflection can still reach it; this class prevents accidental
 * disclosure, not deliberate extraction by code running in the process.
 *
 * Serialization is refused: unserialize() fails, and serialize() produces a
 * redacted payload that cannot be turned back into a Secret.
 */
final readonly class Secret implements JsonSerializable, Stringable
{
    private const REDACTED = '***redacted***';

    /** @var Closure(): string */
    private Closure $value;

    public function __construct(string $value)
    {
        $holder = new SecretHolder($value);
        $this->value = static fn (): string => $holder->value;
    }

    public function reveal(): string
    {
        return ($this->value)();
    }

    public function __toString(): string
    {
        return self::REDACTED;
    }

    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }

    /**
     * @return array<string, string>
     */
    public function __serialize(): array
    {
        return ['value' => self::REDACTED];
    }

    /**
     * @param array<mixed> $data
     *
     * @throws LogicException always: a secret is never restored from serialized data
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('A Secret cannot be unserialized; read it from the environment or a secret store.');
    }
}
