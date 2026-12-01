<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * Structured-logging configuration for
 * {@see \Rogervila\SlimAmphpBridge\Logging\LoggerFactory}.
 */
final readonly class LoggingSettings
{
    public const FORMAT_JSON = 'json';
    public const FORMAT_LINE = 'line';

    /** @var list<'json'|'line'> */
    public const FORMATS = [self::FORMAT_JSON, self::FORMAT_LINE];

    /**
     * @param string        $level         PSR-3 level name
     * @param 'json'|'line' $format        record format
     * @param string|null   $file          daily-rotated log file base path (standalone only), null = stderr only
     * @param positive-int  $retentionDays rotated files kept
     * @param string        $channel       Monolog channel name
     */
    public function __construct(
        public string $level,
        public string $format,
        public ?string $file,
        public int $retentionDays,
        public string $channel = 'app',
    ) {
    }
}
