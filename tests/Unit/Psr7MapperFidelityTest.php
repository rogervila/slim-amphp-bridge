<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Socket\InternetAddress;
use League\Uri\Http;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Bridge\Psr7RequestMapper;
use Rogervila\SlimAmphpBridge\Bridge\Psr7ResponseMapper;

use function Amp\ByteStream\buffer;

final class Psr7MapperFidelityTest extends TestCase
{
    public function testQueryKeyWithoutValueIsParsed(): void
    {
        $result = $this->map('GET', 'http://example.test/ws?WSDL');

        self::assertSame(['WSDL' => ''], $result->getQueryParams());
        self::assertSame('WSDL', $result->getServerParams()['QUERY_STRING']);
    }

    public function testNonUtf8BodyBytesArePreserved(): void
    {
        $body = "<a>caf\xE9</a>\xFF\x00";
        $result = $this->map('POST', 'http://example.test/ws', ['Content-Type' => 'text/xml'], $body);

        self::assertSame($body, (string) $result->getBody());
    }

    public function testHeaderValuesAreNotRewritten(): void
    {
        $result = $this->map('POST', 'http://example.test/ws', [
            'Content-Type' => 'text/xml;charset=UTF-8',
            'SOAPAction' => '"urn:Foo"',
        ]);

        self::assertSame('text/xml;charset=UTF-8', $result->getHeaderLine('Content-Type'));
        self::assertSame('"urn:Foo"', $result->getHeaderLine('SOAPAction'));
    }

    public function testResponseHeaderValuesAndBytesAreNotRewritten(): void
    {
        $factory = new Psr17Factory();
        $psr = $factory->createResponse(200)
            ->withHeader('Content-Type', 'text/xml;charset=UTF-8')
            ->withAddedHeader('Set-Cookie', 'a=1; Path=/')
            ->withAddedHeader('Set-Cookie', 'b=2');
        $psr->getBody()->write("caf\xE9");

        $response = (new Psr7ResponseMapper())->toAmphp($psr);

        self::assertSame('text/xml;charset=UTF-8', $response->getHeader('Content-Type'));
        self::assertSame(['a=1; Path=/', 'b=2'], $response->getHeaderArray('Set-Cookie'));
        self::assertSame("caf\xE9", buffer($response->getBody()));
    }

    public function testHostAndProtocolAndServerParams(): void
    {
        $result = $this->map('GET', 'http://example.test:8080/x', ['Host' => 'example.test:8080']);

        self::assertSame('example.test:8080', $result->getHeaderLine('Host'));
        self::assertSame('1.1', $result->getProtocolVersion());
        self::assertSame('HTTP/1.1', $result->getServerParams()['SERVER_PROTOCOL']);
        self::assertSame('192.0.2.7', $result->getServerParams()['REMOTE_ADDR']);
        self::assertSame(43210, $result->getServerParams()['REMOTE_PORT']);
        self::assertSame(8080, $result->getServerParams()['SERVER_PORT']);
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function map(string $method, string $uri, array $headers = [], string $body = ''): \Psr\Http\Message\ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $client = $this->createStub(Client::class);
        $client->method('getRemoteAddress')->willReturn(new InternetAddress('192.0.2.7', 43210));
        $client->method('getLocalAddress')->willReturn(new InternetAddress('192.0.2.8', 8080));

        $request = new Request($client, $method, Http::new($uri), $headers, new ReadableIterableStream([$body]));

        return (new Psr7RequestMapper($factory, $factory))->toPsr7($request);
    }
}
