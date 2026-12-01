<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps every log record in memory for assertions.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : 'unknown',
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    public function withMessage(string $message): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['message'] === $message,
        ));
    }
}
