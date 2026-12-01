<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Logging;

use JsonSerializable;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Stringable;
use Throwable;
use UnitEnum;

use function is_array;
use function is_object;
use function is_scalar;

/**
 * Turns a log record's context and extra into plain, serializable data.
 *
 * Inside a cluster worker, amphp ships every record to the watcher with
 * `serialize()`. A live Throwable in the context carries its trace arguments
 * (PSR-7 requests holding a non-serializable `Cancellation`, closures), so the
 * IPC send throws and the original error is lost. Throwables become `{class, message, code,
 * file, line, trace, previous}`; other objects become a short description.
 * Secrets stay redacted: a {@see \Rogervila\SlimAmphpBridge\Config\Secret} is Stringable
 * and renders as its redacted form.
 */
final class SerializableContextProcessor implements ProcessorInterface
{
    private const MAX_DEPTH = 5;

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: self::normaliseArray($record->context, 0),
            extra: self::normaliseArray($record->extra, 0),
        );
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function normaliseArray(array $values, int $depth): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[$key] = self::normalise($value, $depth + 1);
        }

        return $out;
    }

    private static function normalise(mixed $value, int $depth): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($depth > self::MAX_DEPTH) {
            return '[depth limit]';
        }

        if (is_array($value)) {
            return self::normaliseArray($value, $depth);
        }

        if ($value instanceof Throwable) {
            return self::throwable($value, $depth);
        }

        if ($value instanceof UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if ($value instanceof JsonSerializable) {
            return self::normalise($value->jsonSerialize(), $depth + 1);
        }

        return is_object($value) ? '[object ' . $value::class . ']' : '[' . get_debug_type($value) . ']';
    }

    /**
     * @return array<string, mixed>
     */
    private static function throwable(Throwable $throwable, int $depth): array
    {
        $data = [
            'class' => $throwable::class,
            'message' => $throwable->getMessage(),
            'code' => $throwable->getCode(),
            'file' => $throwable->getFile() . ':' . $throwable->getLine(),
            'trace' => $throwable->getTraceAsString(),
        ];

        $previous = $throwable->getPrevious();
        if ($previous !== null && $depth < self::MAX_DEPTH) {
            $data['previous'] = self::throwable($previous, $depth + 1);
        }

        return $data;
    }
}
