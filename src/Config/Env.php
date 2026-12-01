<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use function array_key_exists;
use function is_string;

/**
 * The single typed entry point to environment variables: read them once at boot
 * (for example with {@see EnvSettings}) into immutable settings objects, and
 * never call getenv()/$_ENV/$_SERVER anywhere else. Empty values count as
 * unset. Secrets become redacting {@see Secret} objects.
 *
 * {@see withDefaults()} lets an application change the default of any variable
 * without changing the code that reads it (e.g. `APP_TIMEZONE`).
 */
final readonly class Env
{
    /**
     * @param array<string, string> $vars
     * @param array<string, string> $defaults used when a variable is unset or empty
     */
    public function __construct(
        private array $vars,
        private array $defaults = [],
    ) {
    }

    /**
     * Merge the real process environment (which always wins) with anything
     * vlucas/phpdotenv loaded into the superglobals at boot.
     */
    public static function fromGlobals(): self
    {
        $vars = [];

        $process = getenv();
        foreach ($process as $key => $value) {
            $vars[$key] = $value;
        }

        /** @var mixed $value */
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_string($value) && !array_key_exists($key, $vars)) {
                $vars[$key] = $value;
            }
        }

        return new self($vars);
    }

    /**
     * A copy whose unset (or empty) variables fall back to `$defaults`.
     * Later calls override earlier defaults; real values always win.
     *
     * @param array<string, string|int|float|bool> $defaults
     */
    public function withDefaults(array $defaults): self
    {
        $merged = $this->defaults;
        foreach ($defaults as $key => $value) {
            $merged[$key] = match (true) {
                $value === true => 'true',
                $value === false => 'false',
                default => (string) $value,
            };
        }

        return new self($this->vars, $merged);
    }

    public function has(string $key): bool
    {
        return $this->raw($key) !== null;
    }

    public function string(string $key, ?string $default = null): string
    {
        $value = $this->raw($key);
        if ($value === null) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigException::missing($key);
        }

        return $value;
    }

    public function stringOrNull(string $key): ?string
    {
        return $this->raw($key);
    }

    public function int(string $key, ?int $default = null): int
    {
        $value = $this->raw($key);
        if ($value === null) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigException::missing($key);
        }

        if (!$this->looksLikeInt($value)) {
            throw ConfigException::notAnInteger($key, $value);
        }

        return (int) $value;
    }

    public function intOrNull(string $key): ?int
    {
        $value = $this->raw($key);
        if ($value === null) {
            return null;
        }

        if (!$this->looksLikeInt($value)) {
            throw ConfigException::notAnInteger($key, $value);
        }

        return (int) $value;
    }

    public function float(string $key, ?float $default = null): float
    {
        $value = $this->raw($key);
        if ($value === null) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigException::missing($key);
        }

        if (!is_numeric($value)) {
            throw ConfigException::notANumber($key, $value);
        }

        return (float) $value;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->raw($key);
        if ($value === null) {
            return $default;
        }

        return match (strtolower($value)) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw ConfigException::notABoolean($key, $value),
        };
    }

    public function secret(string $key, ?string $default = null): Secret
    {
        return new Secret($this->string($key, $default));
    }

    public function secretOrNull(string $key): ?Secret
    {
        $value = $this->raw($key);

        return $value === null ? null : new Secret($value);
    }

    /**
     * A comma-separated list, items trimmed, empty items dropped.
     *
     * @return list<string>
     */
    public function list(string $key): array
    {
        $value = $this->raw($key);
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * Comma-separated `key=value` pairs; malformed or empty pairs are skipped.
     *
     * @return array<string, string>
     */
    public function map(string $key): array
    {
        $map = [];
        foreach ($this->list($key) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
                $map[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $map;
    }

    private function raw(string $key): ?string
    {
        $value = $this->vars[$key] ?? null;
        if ($value === null || $value === '') {
            $value = $this->defaults[$key] ?? null;
        }

        return ($value === null || $value === '') ? null : $value;
    }

    private function looksLikeInt(string $value): bool
    {
        return preg_match('/^-?\d+$/', $value) === 1;
    }
}
