<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Database;

use InvalidArgumentException;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;

/**
 * Resolves `{logical}` schema placeholders in SQL to validated, backtick-quoted
 * schema identifiers (pools are per server credential, queries are
 * schema-qualified). `SELECT ... FROM {reports}.items` becomes
 * `SELECT ... FROM `reports_2025`.items`. Only validated identifiers from
 * configuration are ever interpolated, so this is injection-safe.
 */
final readonly class SchemaMap
{
    /**
     * @param array<string, string> $schemas logical name => schema identifier
     */
    public function __construct(private array $schemas)
    {
        foreach ($schemas as $name => $schema) {
            if (!self::isValidIdentifier($schema)) {
                throw new InvalidArgumentException(
                    "Invalid schema identifier for '{$name}': {$schema}",
                );
            }
        }
    }

    /**
     * Maps every logical database name to its configured default schema.
     *
     * @param array<string, DatabaseSettings> $databases logical name => settings
     */
    public static function fromDatabases(array $databases): self
    {
        $map = [];
        foreach ($databases as $name => $database) {
            $map[$name] = $database->schema;
        }

        return new self($map);
    }

    public function schema(string $name): string
    {
        return $this->schemas[$name]
            ?? throw new InvalidArgumentException("No schema mapped for logical name: {$name}");
    }

    /**
     * A placeholder is `{name}` immediately followed by `.` (a schema-qualified
     * table) with a name starting with a letter, so SQL text such as a REGEXP
     * quantifier `'[0-9]{2}'` or a literal `'{abc}'` is never touched.
     */
    public function qualify(string $sql): string
    {
        return preg_replace_callback(
            '/\{([A-Za-z][A-Za-z0-9_]*)\}(?=\.)/',
            fn (array $match): string => '`' . $this->schema($match[1]) . '`',
            $sql,
        ) ?? throw new InvalidArgumentException('Failed to resolve schema placeholders in SQL.');
    }

    private static function isValidIdentifier(string $identifier): bool
    {
        return $identifier !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $identifier) === 1;
    }
}
