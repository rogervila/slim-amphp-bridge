<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Integration;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Process\Process;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

use function Amp\ByteStream\splitLines;

/**
 * Starts the platform kit example as a real process and calls it over HTTP.
 * Linux only: the graceful-shutdown check sends SIGTERM.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class PlatformExampleEntrypointTest extends TestCase
{
    public function testEntrypointServesTheRoutesAndStopsGracefully(): void
    {
        $environment = [];
        foreach (getenv() as $key => $value) {
            $environment[$key] = $value;
        }
        $environment = [
            'APP_ENV' => 'development',
            'APP_HOST' => '127.0.0.1',
            'APP_COMPILE_CONTAINER' => 'false',
            'LOG_FORMAT' => 'line',
            'LOG_LEVEL' => 'info',
            'METRICS_PREFIX' => 'demo',
        ] + $environment;

        $process = Process::start(
            [PHP_BINARY, __DIR__ . '/../../examples/platform/public/index.php', '0'],
            environment: $environment,
        );

        try {
            $url = self::listeningUrl($process);
            $client = HttpClientBuilder::buildDefault();

            $health = $client->request(new Request($url . 'healthz'), new TimeoutCancellation(5));
            self::assertSame(200, $health->getStatus());
            self::assertSame('{"status":"ok"}', $health->getBody()->buffer());

            $request = new Request($url . 'hello/demo');
            $request->setHeader('X-Request-Id', 'smoke-1');
            $hello = $client->request($request, new TimeoutCancellation(5));
            self::assertSame(200, $hello->getStatus());
            self::assertSame('smoke-1', $hello->getHeader('X-Request-Id'));
            $body = json_decode($hello->getBody()->buffer(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            self::assertSame('demo', $body['hello'] ?? null);
            self::assertSame('smoke-1', $body['request_id'] ?? null);
            $time = $body['time'] ?? null;
            self::assertIsString($time);
            // Europe/Berlin (the example's default zone): +01:00 or +02:00, never UTC.
            self::assertMatchesRegularExpression('/\+0[12]:00$/', $time);

            $metrics = $client->request(new Request($url . 'metrics'), new TimeoutCancellation(5));
            self::assertStringContainsString('demo_up', $metrics->getBody()->buffer());

            $process->signal(\defined('SIGTERM') ? \SIGTERM : 15);
            self::assertSame(0, $process->join(new TimeoutCancellation(10)));
        } finally {
            if ($process->isRunning()) {
                $process->kill();
                $process->join(new TimeoutCancellation(10));
            }
        }
    }

    private static function listeningUrl(Process $process): string
    {
        foreach (splitLines($process->getStderr(), new TimeoutCancellation(10)) as $line) {
            if (preg_match('~Listening on (http://127\.0\.0\.1:[1-9][0-9]*/)~', $line, $matches) === 1) {
                return $matches[1];
            }
        }

        self::fail('The platform example exited before reporting its listening address.');
    }
}
