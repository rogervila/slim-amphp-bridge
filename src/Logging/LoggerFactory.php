<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Logging;

use Amp\ByteStream;
use Amp\Cluster\Cluster;
use Amp\Log\StreamHandler;
use InvalidArgumentException;
use LogicException;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;

use function class_exists;
use function in_array;
use function strtolower;

/**
 * Builds the per-worker PSR-3 logger (Monolog).
 *
 *  - Inside an `amphp/cluster` worker, records go to the watcher over IPC
 *    (`Cluster::createLogHandler()`); the watcher formats and writes them
 *    (`vendor/bin/cluster --format json|line [--file ...]`).
 *  - Standalone they go to STDERR (non-blocking amphp stream) in the configured
 *    format.
 *  - A configured file (standalone only) adds a daily-rotated file keeping
 *    `retentionDays` files. Monolog's file handler writes synchronously, so
 *    cluster workers ignore it: under the cluster the watcher writes the file
 *    (`vendor/bin/cluster --file <path>`), off the workers' event loops.
 *
 * Never log secrets; {@see \Rogervila\SlimAmphpBridge\Config\Secret} objects
 * redact themselves if they reach a log context.
 *
 * Requires the optional `monolog/monolog` and `amphp/log` packages;
 * `amphp/cluster` is used when installed.
 */
final class LoggerFactory
{
    /** PSR-3 level names accepted (case-insensitive). */
    private const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /**
     * @throws LogicException           when monolog/monolog or amphp/log is not installed
     * @throws InvalidArgumentException when the level is not a PSR-3 level name
     */
    public static function create(LoggingSettings $logging): LoggerInterface
    {
        if (!class_exists(Logger::class) || !class_exists(StreamHandler::class)) {
            throw new LogicException('LoggerFactory requires the "monolog/monolog" and "amphp/log" packages.');
        }

        $name = strtolower($logging->level);
        if (!in_array($name, self::LEVELS, true)) {
            throw new InvalidArgumentException("Unknown log level: {$logging->level}");
        }

        $level = Logger::toMonologLevel($name);
        $logger = new Logger($logging->channel);
        $inWorker = class_exists(Cluster::class) && Cluster::isWorker();

        if ($inWorker) {
            $logger->pushHandler(Cluster::createLogHandler($level));
        } else {
            $handler = new StreamHandler(ByteStream\getStderr(), $level);
            $handler->setFormatter(self::formatter($logging->format));
            $logger->pushHandler($handler);
        }

        // In a cluster worker the watcher owns file output (`vendor/bin/cluster
        // --file`), so workers never block their event loop on a file write.
        // Standalone (development, tooling) the opt-in rotating file is kept.
        if ($logging->file !== null && !$inWorker) {
            $file = new RotatingFileHandler($logging->file, $logging->retentionDays, $level);
            $file->setFormatter(self::formatter($logging->format));
            $logger->pushHandler($file);
        }

        // Processors run last-pushed-first: interpolate the message with the
        // original context, then make the context serializable for cluster IPC.
        $logger->pushProcessor(new SerializableContextProcessor());
        $logger->pushProcessor(new PsrLogMessageProcessor());

        return $logger;
    }

    private static function formatter(string $format): FormatterInterface
    {
        return $format === LoggingSettings::FORMAT_LINE
            ? new LineFormatter(null, null, true, true)
            : new JsonFormatter();
    }
}
