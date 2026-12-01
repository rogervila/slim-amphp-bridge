<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response as AmpResponse;
use InvalidArgumentException;
use League\Uri\Http;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;

use function Amp\async;
use function Amp\delay;

#[CoversClass(MetricsHandler::class)]
final class MetricsHandlerTest extends TestCase
{
    public function testEmitsPrometheusTextWithTheDefaultPrefix(): void
    {
        $response = $this->scrape(new MetricsHandler(null));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->getHeaderLine('Content-Type'));

        $body = (string) $response->getBody();
        self::assertStringContainsString("# TYPE app_up gauge\napp_up 1", $body);
        self::assertStringContainsString('app_worker_memory_bytes{worker="0"} ', $body);
        self::assertStringContainsString('app_requests_in_flight{worker="0"} 0', $body);
        self::assertStringContainsString('app_requests_rejected_total{worker="0"} 0', $body);
    }

    public function testExactLayoutWithACustomPrefix(): void
    {
        $body = (string) $this->scrape(new MetricsHandler(null, 'acme'))->getBody();

        // Memory values vary; mask them to compare the exact text layout.
        $masked = preg_replace('/(_bytes\{worker="0"\}) \d+$/m', '$1 N', $body);

        self::assertSame(
            "# HELP acme_requests_in_flight Requests currently counted by the concurrency limiter.\n"
            . "# TYPE acme_requests_in_flight gauge\n"
            . "acme_requests_in_flight{worker=\"0\"} 0\n"
            . "# HELP acme_requests_rejected_total Requests rejected with 503 by the concurrency limiter.\n"
            . "# TYPE acme_requests_rejected_total counter\n"
            . "acme_requests_rejected_total{worker=\"0\"} 0\n"
            . "# HELP acme_up Service liveness (always 1 when scraped).\n"
            . "# TYPE acme_up gauge\n"
            . "acme_up 1\n"
            . "# HELP acme_worker_memory_bytes Memory allocated by the PHP worker in bytes.\n"
            . "# TYPE acme_worker_memory_bytes gauge\n"
            . "acme_worker_memory_bytes{worker=\"0\"} N\n"
            . "# HELP acme_worker_memory_peak_bytes Peak memory allocated by the PHP worker in bytes.\n"
            . "# TYPE acme_worker_memory_peak_bytes gauge\n"
            . "acme_worker_memory_peak_bytes{worker=\"0\"} N\n",
            $masked,
        );
    }

    public function testReportsTheLimiterCounters(): void
    {
        $limiter = new RejectingConcurrencyLimitMiddleware(1);
        $slow = new ClosureRequestHandler(static function (): AmpResponse {
            delay(0.02);

            return new AmpResponse(200);
        });
        $request = new Request(self::createStub(Client::class), 'GET', Http::new('http://localhost/work'));

        $busy = async(static fn () => $limiter->handleRequest($request, $slow));
        delay(0.005);
        $limiter->handleRequest($request, $slow);

        $body = (string) $this->scrape(new MetricsHandler($limiter))->getBody();
        $busy->await();

        self::assertStringContainsString('app_requests_in_flight{worker="0"} 1', $body);
        self::assertStringContainsString('app_requests_rejected_total{worker="0"} 1', $body);
    }

    public function testRejectsAnInvalidPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MetricsHandler(null, '1-bad');
    }

    private function scrape(MetricsHandler $handler): ResponseInterface
    {
        return $handler((new Psr17Factory())->createServerRequest('GET', '/metrics'), new Response());
    }
}
