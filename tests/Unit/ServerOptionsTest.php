<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\HttpServerStatus;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Socket\InternetAddress;
use InvalidArgumentException;
use League\Uri\Http;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServer;
use Rogervila\SlimAmphpBridge\Bridge\AmphpServerFactory;
use Rogervila\SlimAmphpBridge\Bridge\Psr7RequestMapper;
use Rogervila\SlimAmphpBridge\Bridge\Psr7ResponseMapper;
use Rogervila\SlimAmphpBridge\Bridge\ServerOptions;
use Rogervila\SlimAmphpBridge\Bridge\SlimAmphpBridge;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use RuntimeException;
use Slim\App;
use Slim\Factory\AppFactory;
use Throwable;

use function Amp\ByteStream\buffer;

final class ServerOptionsTest extends TestCase
{
    public function testDefaultsMatchDirectAccessBehaviourOfCreate(): void
    {
        $options = new ServerOptions();

        self::assertSame(1000, $options->connectionLimit);
        self::assertSame(10, $options->connectionLimitPerIp);
        self::assertSame(1000, $options->concurrencyLimit);
        self::assertTrue($options->compression);
        self::assertNull($options->allowedMethods);
        self::assertNull($options->serverSocketFactory);
        self::assertNull($options->errorHandler);
        self::assertSame([], $options->middleware);
    }

    public function testRejectsNonPositiveLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new \ReflectionClass(ServerOptions::class))->newInstanceArgs(["connectionLimitPerIp" => 0]);
    }

    public function testCreateWithOptionsBuildsServerAndAcceptsUnlimited(): void
    {
        $server = AmphpServerFactory::createWithOptions(
            $this->appFactory(),
            '127.0.0.1',
            0,
            new ServerOptions(
                connectionLimit: null,
                connectionLimitPerIp: null,
                concurrencyLimit: null,
                compression: false,
            ),
        );

        self::assertInstanceOf(AmphpServer::class, $server);
        self::assertNull($server->getAddress());
    }

    public function testCreateWithOptionsValidatesHost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AmphpServerFactory::createWithOptions($this->appFactory(), 'nope', 80, new ServerOptions());
    }

    public function testFromSocketHttpServerUsesCallerServerAndErrorHandler(): void
    {
        $httpServer = new SocketHttpServer(new NullLogger(), new ResourceServerSocketFactory(), new SocketClientFactory(new NullLogger()));
        $httpServer->expose(new InternetAddress('127.0.0.1', 0));

        $errorHandler = $this->createMock(ErrorHandler::class);
        $server = AmphpServerFactory::fromSocketHttpServer(
            $httpServer,
            $this->appFactory(),
            errorHandler: $errorHandler,
        );

        $server->start();
        try {
            self::assertSame(HttpServerStatus::Started, $httpServer->getStatus());
            self::assertNotNull($server->getAddress());
        } finally {
            $server->stop();
        }
    }

    public function testFallbackResponseReplacesJsonBody(): void
    {
        $factory = new Psr17Factory();
        $slim = $this->createStub(RequestHandlerInterface::class);
        $slim->method('handle')->willThrowException(new RuntimeException('boom'));

        $bridge = new SlimAmphpBridge(
            $slim,
            new Psr7RequestMapper($factory, $factory),
            new Psr7ResponseMapper(),
            new NullLogger(),
            static fn (Throwable $e): Response => new Response(
                HttpStatus::INTERNAL_SERVER_ERROR,
                ['Content-Type' => 'text/xml'],
                '<error>' . $e->getMessage() . '</error>',
            ),
        );

        $client = $this->createStub(Client::class);
        $client->method('getRemoteAddress')->willReturn(new InternetAddress('127.0.0.1', 1));
        $client->method('getLocalAddress')->willReturn(new InternetAddress('127.0.0.1', 2));

        $response = $bridge->handleRequest(new Request($client, 'GET', Http::new('http://127.0.0.1/')));

        self::assertSame(500, $response->getStatus());
        self::assertSame('text/xml', $response->getHeader('Content-Type'));
        self::assertSame('<error>boom</error>', buffer($response->getBody()));
    }

    private function appFactory(): ApplicationFactoryInterface
    {
        return new class () implements ApplicationFactoryInterface {
            public function create(): App
            {
                return AppFactory::create();
            }
        };
    }
}
