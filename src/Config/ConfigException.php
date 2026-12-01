<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use RuntimeException;

/**
 * Raised at boot when the environment is missing a required variable or holds a
 * value that cannot be coerced to the expected type. Boot fails fast: a missing
 * or malformed environment variable stops the worker before it serves anything.
 * Messages name the variable but never echo a secret value.
 */
final class ConfigException extends RuntimeException
{
    public static function missing(string $key): self
    {
        return new self("Missing required configuration variable: {$key}");
    }

    public static function notAnInteger(string $key, string $value): self
    {
        return new self("Configuration variable {$key} must be an integer, got: {$value}");
    }

    public static function notANumber(string $key, string $value): self
    {
        return new self("Configuration variable {$key} must be numeric, got: {$value}");
    }

    public static function notABoolean(string $key, string $value): self
    {
        return new self(
            "Configuration variable {$key} must be a boolean (1/0/true/false/yes/no/on/off), got: {$value}",
        );
    }

    /**
     * @param list<string> $allowed
     */
    public static function notOneOf(string $key, string $value, array $allowed): self
    {
        return new self(
            "Configuration variable {$key} must be one of " . implode('|', $allowed) . ", got: {$value}",
        );
    }

    public static function invalid(string $key, string $reason): self
    {
        return new self("Configuration variable {$key} is invalid: {$reason}");
    }

    public static function unknownDatabase(string $name): self
    {
        return new self("No database connection configured under the logical name: {$name}");
    }
}
