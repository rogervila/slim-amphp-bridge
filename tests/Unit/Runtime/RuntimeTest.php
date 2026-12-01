<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Runtime;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\TimeoutCancellation;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Runtime\Runtime;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Tests\Support\PlatformFixture;
use Rogervila\SlimAmphpBridge\Tests\Support\RecordingLogger;
use stdClass;

use function Amp\delay;
use function DI\factory;

#[CoversClass(Runtime::class)]
final class RuntimeTest extends TestCase
{
    private string $dir;

    private string $timezone;

    protected function setUp(): void
    {
        $this->dir = PlatformFixture::tempDir();
        $this->timezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        PlatformFixture::removeDir($this->dir);
        unset($_ENV['RUNTIME_TEST_VALUE'], $_SERVER['RUNTIME_TEST_VALUE']);
    }

    public function testPortFromArgv(): void
    {
        self::assertSame(8080, Runtime::portFromArgv(['index.php', '8080']));
        self::assertSame(0, Runtime::portFromArgv(['index.php', '0']));
        self::assertNull(Runtime::portFromArgv(['index.php']));
        self::assertNull(Runtime::portFromArgv(['index.php', '--verbose']));
        self::assertNull(Runtime::portFromArgv(['index.php', '-1']));
        self::assertNull(Runtime::portFromArgv([]));
    }

    public function testPortFromArgvRejectsAnOutOfRangePort(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Runtime::portFromArgv(['index.php', '70000']);
    }

    public function testLoadDotenvReadsAnOptionalFile(): void
    {
        Runtime::loadDotenv($this->dir);
        self::assertArrayNotHasKey('RUNTIME_TEST_VALUE', $_ENV);

        file_put_contents($this->dir . '/.env', "RUNTIME_TEST_VALUE=from-file\n");
        Runtime::loadDotenv($this->dir);

        self::assertSame('from-file', $_ENV['RUNTIME_TEST_VALUE'] ?? null);
    }

    public function testServeRequiresAServerFactory(): void
    {
        $container = ContainerFactory::create(
            PlatformFixture::settings(),
            [[ClusterServerFactory::class => factory([self::class, 'notAServerFactory'])]],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('resolved to stdClass');

        Runtime::serve($container);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testServeRunsUntilASignalAndThenShutsDown(): void
    {
        $logger = new RecordingLogger();
        $container = ContainerFactory::create(
            PlatformFixture::settings(['APP_TIMEZONE' => 'Europe/Berlin']),
            [PlatformDefinitions::definitions(PlatformFixture::routesFile($this->dir))],
            [LoggerInterface::class => $logger],
        );
        date_default_timezone_set('UTC');

        $status = null;
        EventLoop::queue(static function () use ($logger, &$status): void {
            $url = self::awaitListeningUrl($logger);
            $response = HttpClientBuilder::buildDefault()->request(new Request($url . 'healthz'), new TimeoutCancellation(5));
            $status = $response->getStatus();
            $response->getBody()->buffer();
            posix_kill(posix_getpid(), \SIGTERM);
        });

        $events = [];
        Runtime::serve(
            $container,
            0,
            [stdClass::class],
            [static function () use (&$events): void {
                $events[] = 'shutdown';
            }],
        );

        self::assertSame(200, $status);
        self::assertSame(['shutdown'], $events);
        self::assertSame('Europe/Berlin', date_default_timezone_get());
    }

    public static function notAServerFactory(): stdClass
    {
        return new stdClass();
    }

    private static function awaitListeningUrl(RecordingLogger $logger): string
    {
        $timeout = new TimeoutCancellation(5);
        while (true) {
            foreach ($logger->records as $record) {
                if (preg_match('~^Listening on (http://\S+/)$~', $record['message'], $matches) === 1) {
                    return $matches[1];
                }
            }

            delay(0.005, cancellation: $timeout);
        }
    }
}
