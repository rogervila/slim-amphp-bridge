<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Logging;

use Amp\Log\StreamHandler;
use InvalidArgumentException;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\LoggingSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use Rogervila\SlimAmphpBridge\Logging\LoggerFactory;
use Rogervila\SlimAmphpBridge\Logging\SerializableContextProcessor;

#[CoversClass(LoggerFactory::class)]
final class LoggerFactoryTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->dir);
        }
    }

    public function testStandaloneJsonLoggerWritesToStderrWithTheChannelAndProcessors(): void
    {
        $logger = self::logger(new LoggingSettings('warning', LoggingSettings::FORMAT_JSON, null, 7, 'acme'));

        self::assertSame('acme', $logger->getName());
        $handlers = $logger->getHandlers();
        self::assertCount(1, $handlers);
        self::assertInstanceOf(StreamHandler::class, $handlers[0]);
        self::assertInstanceOf(JsonFormatter::class, $handlers[0]->getFormatter());
        self::assertTrue($handlers[0]->isHandling(self::record(Level::Warning)));
        self::assertFalse($handlers[0]->isHandling(self::record(Level::Info)));

        // Last pushed runs first: interpolate, then make the context serializable.
        $processors = $logger->getProcessors();
        self::assertCount(2, $processors);
        self::assertInstanceOf(PsrLogMessageProcessor::class, $processors[0]);
        self::assertInstanceOf(SerializableContextProcessor::class, $processors[1]);
    }

    public function testLineFormatAndDefaultChannel(): void
    {
        $logger = self::logger(new LoggingSettings('DEBUG', LoggingSettings::FORMAT_LINE, null, 7));

        self::assertSame('app', $logger->getName());
        $handler = $logger->getHandlers()[0];
        self::assertInstanceOf(StreamHandler::class, $handler);
        self::assertInstanceOf(LineFormatter::class, $handler->getFormatter());
        self::assertTrue($handler->isHandling(self::record(Level::Debug)));
    }

    public function testStandaloneFileIsRotatedDailyAndFormatted(): void
    {
        $this->dir = sys_get_temp_dir() . '/slim-amphp-bridge-log-' . bin2hex(random_bytes(4));
        mkdir($this->dir);

        $logger = self::logger(new LoggingSettings('info', LoggingSettings::FORMAT_JSON, $this->dir . '/app.log', 3));

        $handlers = $logger->getHandlers();
        self::assertCount(2, $handlers);
        $file = $handlers[0];
        self::assertInstanceOf(RotatingFileHandler::class, $file);
        self::assertInstanceOf(StreamHandler::class, $handlers[1]);

        // Write through the file handler only (keep the test output clean).
        $logger->setHandlers([$file]);
        $logger->info('item {id} stored', ['id' => 42, 'password' => new Secret('hunter2')]);
        $file->close();

        $written = glob($this->dir . '/app-*.log') ?: [];
        self::assertCount(1, $written);
        self::assertMatchesRegularExpression('/app-\d{4}-\d{2}-\d{2}\.log$/', $written[0]);

        $contents = (string) file_get_contents($written[0]);
        $record = json_decode(trim($contents), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertSame('item 42 stored', $record['message']);
        self::assertSame('app', $record['channel']);
        self::assertStringNotContainsString('hunter2', $contents);
    }

    public function testRejectsAnUnknownLevel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LoggerFactory::create(new LoggingSettings('verbose', LoggingSettings::FORMAT_JSON, null, 7));
    }

    private static function logger(LoggingSettings $settings): Logger
    {
        $logger = LoggerFactory::create($settings);
        self::assertInstanceOf(Logger::class, $logger);

        return $logger;
    }

    private static function record(Level $level): \Monolog\LogRecord
    {
        return new \Monolog\LogRecord(new \DateTimeImmutable(), 'test', $level, 'message');
    }
}
