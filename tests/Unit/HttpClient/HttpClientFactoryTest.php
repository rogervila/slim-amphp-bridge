<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\HttpClient;

use Amp\Http\Client\Request;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\TimeoutCancellation;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;
use Rogervila\SlimAmphpBridge\HttpClient\GlobalLimitConnectionFactory;
use Rogervila\SlimAmphpBridge\HttpClient\HttpClientFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

#[CoversClass(HttpClientFactory::class)]
#[CoversClass(GlobalLimitConnectionFactory::class)]
final class HttpClientFactoryTest extends TestCase
{
    public function testRequestsCarryTheConfiguredTimeouts(): void
    {
        $factory = new HttpClientFactory(new HttpClientSettings(
            maxConnections: 64,
            maxConnectionsPerHost: 8,
            connectTimeout: 1.5,
            transferTimeout: 7.0,
            inactivityTimeout: 4.0,
        ));

        $request = $factory->request('http://upstream.example.test/x', 'POST', 'body');

        self::assertSame(1.5, $request->getTcpConnectTimeout());
        self::assertSame(1.5, $request->getTlsHandshakeTimeout());
        self::assertSame(7.0, $request->getTransferTimeout());
        self::assertSame(4.0, $request->getInactivityTimeout());
        self::assertSame('POST', $request->getMethod());
    }

    public function testTotalConnectionsAreCappedOverAllHosts(): void
    {
        // Two local servers = two authorities; per-host limit 5, global limit 1.
        $active = 0;
        $peak = 0;
        $handler = new ClosureRequestHandler(static function (ServerRequest $request) use (&$active, &$peak): Response {
            ++$active;
            $peak = max($peak, $active);
            delay(0.05);
            --$active;

            return new Response(200, ['connection' => 'close'], 'ok');
        });

        $servers = [];
        $urls = [];
        foreach ([1, 2] as $_) {
            $server = SocketHttpServer::createForDirectAccess(new NullLogger());
            $server->expose('127.0.0.1:0');
            $server->start($handler, new DefaultErrorHandler());
            $servers[] = $server;
            $urls[] = 'http://' . $server->getServers()[0]->getAddress()->toString() . '/';
        }

        try {
            $factory = new HttpClientFactory(new HttpClientSettings(
                maxConnections: 1,
                maxConnectionsPerHost: 5,
                connectTimeout: 5.0,
                transferTimeout: 10.0,
                inactivityTimeout: 10.0,
            ));
            $client = $factory->create();

            $responses = await(array_map(
                static fn (string $url) => async(static fn () => $client->request(new Request($url))->getBody()->buffer()),
                [$urls[0], $urls[1], $urls[0], $urls[1]],
            ));

            self::assertSame(['ok', 'ok', 'ok', 'ok'], array_values($responses));
            self::assertSame(1, $peak, 'only one outbound connection may be open at a time');
        } finally {
            foreach ($servers as $server) {
                $server->stop();
            }
        }
    }

    public function testWaitingForASlotHonoursTheCancellation(): void
    {
        $this->expectException(\Amp\CancelledException::class);

        $factory = new GlobalLimitConnectionFactory(
            new class () implements \Amp\Http\Client\Connection\ConnectionFactory {
                public function create(Request $request, \Amp\Cancellation $cancellation): \Amp\Http\Client\Connection\Connection
                {
                    delay(1);

                    throw new RuntimeException('not reached');
                }
            },
            1,
        );

        $holder = new \Amp\DeferredCancellation();
        $first = async(static fn () => $factory->create(new Request('http://a.test/'), $holder->getCancellation()));
        delay(0.01);

        try {
            $factory->create(new Request('http://b.test/'), new TimeoutCancellation(0.05));
        } finally {
            // Let the slot holder finish so no timer leaks into later tests.
            $first->ignore();
            delay(1.0);
        }
    }
}
