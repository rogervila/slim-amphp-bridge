<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use RuntimeException;

/**
 * Queue-driven Amp HTTP client double. Records every inbound request and answers
 * with the next canned response. No network.
 */
final class FakeHttpClient implements DelegateHttpClient
{
    /** @var list<array{status: int, body: string, headers: array<non-empty-string, string|list<string>>}> */
    private array $queue = [];

    /** @var list<Request> */
    private array $requests = [];

    /**
     * @param array<non-empty-string, string|list<string>> $headers
     */
    public function enqueueResponse(int $status, string $body = '', array $headers = []): void
    {
        $this->queue[] = ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    public function request(Request $request, Cancellation $cancellation): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue);
        if ($next === null) {
            throw new RuntimeException('FakeHttpClient: no response enqueued for ' . $request->getMethod() . ' ' . $request->getUri());
        }

        return new Response('1.1', $next['status'], null, $next['headers'], $next['body'], $request);
    }

    /** @return list<Request> */
    public function requests(): array
    {
        return $this->requests;
    }

    public function lastRequest(): Request
    {
        $last = end($this->requests);
        if ($last === false) {
            throw new RuntimeException('FakeHttpClient: no request recorded');
        }

        return $last;
    }

    public function asHttpClient(): HttpClient
    {
        return new HttpClient($this, []);
    }
}
