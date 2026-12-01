<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\HttpClient;

use Amp\Http\Client\Connection\ConnectionLimitingPool;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Rogervila\SlimAmphpBridge\Config\HttpClientSettings;

/**
 * Builds the single shared outbound HTTP client per worker and the outbound
 * requests that go through it.
 *
 *  - Connections: bounded per authority (`maxConnectionsPerHost`) and in total
 *    (`maxConnections`, {@see GlobalLimitConnectionFactory}). The total cap
 *    counts open connections including idle keep-alive ones; idle connections
 *    close after `idleTimeout`.
 *  - Timeouts: amphp applies them per Request (it overrides any connect
 *    context with the request's own values), so callers create requests with
 *    {@see request()}, which sets connect, TLS, transfer and inactivity
 *    timeouts from {@see HttpClientSettings}. A caller may tighten them.
 *  - No implicit retries and no redirects: a silent retry would multiply the
 *    worst-case latency, and a redirect would hide a misconfigured endpoint.
 */
final readonly class HttpClientFactory
{
    public function __construct(private HttpClientSettings $settings)
    {
    }

    public function __invoke(): HttpClient
    {
        return $this->create();
    }

    public function create(): HttpClient
    {
        $http = $this->settings;

        $connections = new GlobalLimitConnectionFactory(
            new DefaultConnectionFactory(),
            $http->maxConnections,
            $http->idleTimeout,
        );
        $pool = ConnectionLimitingPool::byAuthority($http->maxConnectionsPerHost, $connections);

        return (new HttpClientBuilder())
            ->usingPool($pool)
            ->retry(0)
            ->followRedirects(0)
            ->build();
    }

    /**
     * An outbound request carrying the configured default timeouts.
     *
     * @param non-empty-string $method
     */
    public function request(string $uri, string $method = 'GET', string $body = ''): Request
    {
        $http = $this->settings;

        $request = new Request($uri, $method, $body);
        $request->setTcpConnectTimeout($http->connectTimeout);
        $request->setTlsHandshakeTimeout($http->connectTimeout);
        $request->setTransferTimeout($http->transferTimeout);
        $request->setInactivityTimeout($http->inactivityTimeout);

        return $request;
    }
}
