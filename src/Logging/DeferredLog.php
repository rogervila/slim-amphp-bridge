<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Logging;

use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Stringable;
use Throwable;

/**
 * Emits a log record off the request fiber: the call is queued on the event
 * loop and runs right after the current fiber suspends or finishes, so a
 * logger that blocks or waits (cluster IPC, a full pipe, a slow handler)
 * never delays the response, and a logger that throws never fails it.
 *
 * Records keep their sequence: queued callbacks run first in, first out.
 *
 * @internal used by the bundled middleware; not covered by the BC promise
 */
final class DeferredLog
{
    /**
     * @param array<string, mixed> $context
     */
    public static function emit(LoggerInterface $logger, string $level, string|Stringable $message, array $context = []): void
    {
        EventLoop::queue(static function () use ($logger, $level, $message, $context): void {
            try {
                $logger->log($level, $message, $context);
            } catch (Throwable) {
                // Logging is best effort: a broken logger must not break the
                // loop or the request, and there is nowhere safer to report it.
            }
        });
    }
}
