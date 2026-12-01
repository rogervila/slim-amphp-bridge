<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Integration;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

use function Amp\delay;

/**
 * Smoke test of the `bin/slim-amphp-load` executable: usage errors, `--help`,
 * and a short request-budget run against an in-process server on a random port.
 * The tool runs as a child process; the test polls it with `Amp\delay()` so
 * the event loop keeps serving its requests meanwhile.
 */
#[CoversNothing]
final class LoadToolTest extends TestCase
{
    private const BIN = __DIR__ . '/../../bin/slim-amphp-load';

    public function testHelpExitsZeroAndPrintsUsage(): void
    {
        [$code, $out] = self::runTool(['--help']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Usage: slim-amphp-load --url=URL', $out);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function usageErrors(): iterable
    {
        yield 'missing url' => [[], '--url is required'];
        yield 'concurrency too high' => [['--url=http://127.0.0.1/', '--concurrency=5000'], '--concurrency must be between 1 and 1024'];
        yield 'non-numeric concurrency' => [['--url=http://127.0.0.1/', '--concurrency=lots'], '--concurrency must be a number'];
        yield 'zero requests' => [['--url=http://127.0.0.1/', '--requests=0'], '--requests must be positive'];
        yield 'bad header' => [['--url=http://127.0.0.1/', '--header=nocolon'], '--header must look like "Name: value"'];
        yield 'missing body file' => [['--url=http://127.0.0.1/', '--body-file=/nonexistent/body.xml'], 'Cannot read body file'];
        yield 'zero rate' => [['--url=http://127.0.0.1/', '--rate=0'], '--rate must be between'];
        yield 'bad warmup' => [['--url=http://127.0.0.1/', '--warmup=2x'], '--warmup must be a number'];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('usageErrors')]
    public function testUsageErrorsExitTwo(array $args, string $message): void
    {
        [$code, , $err] = self::runTool($args);

        self::assertSame(2, $code);
        self::assertStringContainsString($message, $err);
    }

    public function testShortRunAgainstALocalServer(): void
    {
        $received = 0;
        $server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $server->expose('127.0.0.1:0');
        $server->start(new ClosureRequestHandler(static function (ServerRequest $request) use (&$received): Response {
            ++$received;

            return new Response(200, ['content-type' => 'text/plain'], 'ok');
        }), new DefaultErrorHandler());

        try {
            $url = 'http://' . $server->getServers()[0]->getAddress()->toString() . '/';
            [$code, $out] = self::runTool([
                "--url={$url}",
                '--requests=20',
                '--concurrency=4',
                '--timeout=5',
                '--warmup=0',
                '--header=X-Load: smoke',
            ]);
        } finally {
            $server->stop();
        }

        self::assertSame(0, $code, $out);
        self::assertSame(20, $received);
        self::assertStringContainsString("target       GET {$url}", $out);
        self::assertStringContainsString('requests     20 in ', $out);
        self::assertStringContainsString('status       200=20', $out);
        self::assertStringContainsString('errors       0', $out);
        self::assertStringContainsString('mode         closed', $out);
        self::assertStringContainsString('warmup       none', $out);
    }

    public function testARequestBudgetRunWarmsUpFirstByDefault(): void
    {
        [$received, $out, $code] = self::againstServer(['--requests=10', '--concurrency=2'], static fn (): Response => new Response(200));

        self::assertSame(0, $code, $out);
        self::assertSame(12, $received, 'min(100, concurrency) warm-up requests, then the budget');
        self::assertStringContainsString('warmup       2 requests', $out);
        self::assertStringContainsString('requests     10 in ', $out);
    }

    public function testErrorsAreCountedByClass(): void
    {
        [, $out, $code] = self::againstServer(
            ['--requests=4', '--concurrency=2', '--warmup=0', '--timeout=0.2'],
            static function (): Response {
                delay(1);

                return new Response(200);
            },
        );

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('errors       4', $out);
        self::assertMatchesRegularExpression('/^  \S+\s+4$/m', $out);
    }

    public function testATimedRunStopsTheClockAtTheStopSignal(): void
    {
        // Every answer takes 0.6 s; the run lasts 0.5 s. The clock must stop
        // at 0.5 s and the answers that arrive while draining are not measured.
        [, $out, $code] = self::againstServer(
            ['--duration=0.5', '--concurrency=2', '--warmup=0'],
            static function (): Response {
                delay(0.6);

                return new Response(200);
            },
        );

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('requests     0 in 0.5', $out);
        self::assertStringContainsString('drained      2 answers after the stop signal', $out);
    }

    public function testRateModeKeepsTheArrivalRateAndMeasuresFromTheScheduledTime(): void
    {
        // A server that takes 0.2 s per answer with at most 1 request in
        // flight: a closed model would send ~5 requests per second and hide
        // the queueing. At 20/s the open model still schedules every request
        // and its latency includes the wait for the in-flight slot.
        [$received, $out, $code] = self::againstServer(
            ['--requests=6', '--rate=20', '--concurrency=1', '--warmup=0', '--timeout=5'],
            static function (): Response {
                delay(0.2);

                return new Response(200);
            },
        );

        self::assertSame(0, $code, $out);
        self::assertSame(6, $received);
        self::assertStringContainsString('mode         open (fixed rate 20.0/s', $out);
        $max = preg_match('/max (\d+\.\d+)/', $out, $match) === 1 ? (float) $match[1] : 0.0;
        // The 6th request is scheduled at 0.25 s but can start only at 1.0 s.
        self::assertGreaterThan(900.0, $max, 'latency must include the queueing delay');
    }

    /**
     * @param list<string>     $args
     * @param \Closure(): Response $respond
     *
     * @return array{int, string, int} requests received, stdout, exit code
     */
    private static function againstServer(array $args, \Closure $respond): array
    {
        $received = 0;
        $server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $server->expose('127.0.0.1:0');
        $server->start(new ClosureRequestHandler(static function () use (&$received, $respond): Response {
            ++$received;

            return $respond();
        }), new DefaultErrorHandler());

        try {
            $url = 'http://' . $server->getServers()[0]->getAddress()->toString() . '/';
            [$code, $out] = self::runTool(["--url={$url}", ...$args]);
        } finally {
            $server->stop();
        }

        return [$received, $out, $code];
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function runTool(array $args): array
    {
        $outFile = tempnam(sys_get_temp_dir(), 'sab-out-');
        $errFile = tempnam(sys_get_temp_dir(), 'sab-err-');
        if ($outFile === false || $errFile === false) {
            throw new RuntimeException('Cannot create temporary output files');
        }

        try {
            $process = proc_open(
                [PHP_BINARY, self::BIN, ...$args],
                [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
                $pipes,
            );
            if ($process === false) {
                throw new RuntimeException('Cannot start ' . self::BIN);
            }

            $deadline = hrtime(true) + 30_000_000_000;
            do {
                delay(0.01);
                $status = proc_get_status($process);
            } while ($status['running'] && hrtime(true) < $deadline);

            if ($status['running']) {
                proc_terminate($process);
            }

            $code = $status['running'] ? -1 : $status['exitcode'];
            proc_close($process);

            $out = (string) file_get_contents($outFile);
            $err = (string) file_get_contents($errFile);

            return [$code, $out, $err];
        } finally {
            @unlink($outFile);
            @unlink($errFile);
        }
    }
}
