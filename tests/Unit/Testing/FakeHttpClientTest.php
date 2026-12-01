<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use Amp\Http\Client\Request;
use Amp\NullCancellation;
use Rogervila\SlimAmphpBridge\Testing\FakeHttpClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FakeHttpClientTest extends TestCase
{
    public function testReturnsQueuedResponseAndRecordsRequest(): void
    {
        $fake = new FakeHttpClient();
        $fake->enqueueResponse(201, 'hello', ['X-Test' => 'yes']);

        $response = $fake->asHttpClient()->request(new Request('http://example.test/path'), new NullCancellation());

        self::assertSame(201, $response->getStatus());
        self::assertSame('hello', $response->getBody()->buffer());
        self::assertSame('yes', $response->getHeader('x-test'));
        self::assertCount(1, $fake->requests());
        self::assertSame('http://example.test/path', (string) $fake->lastRequest()->getUri());
    }

    public function testResponsesPopInOrder(): void
    {
        $fake = new FakeHttpClient();
        $fake->enqueueResponse(200, 'one');
        $fake->enqueueResponse(500, 'two');

        $first = $fake->request(new Request('http://example.test/1'), new NullCancellation());
        $second = $fake->request(new Request('http://example.test/2'), new NullCancellation());

        self::assertSame('one', $first->getBody()->buffer());
        self::assertSame(500, $second->getStatus());
    }

    public function testEmptyQueueThrows(): void
    {
        $fake = new FakeHttpClient();

        $this->expectException(RuntimeException::class);
        $fake->request(new Request('http://example.test/'), new NullCancellation());
    }
}
