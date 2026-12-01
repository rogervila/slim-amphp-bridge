<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Bridge;

use Amp\Http\Server\Driver\ConnectionLimitingClientFactory;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\HttpDriver;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\ErrorHandler;
use Amp\Http\Server\Middleware\CompressionMiddleware;
use Amp\Http\Server\Middleware\ConcurrencyLimitingMiddleware;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Socket\SocketException;
use Amp\Sync\LocalSemaphore;
use Closure;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Rogervila\SlimAmphpBridge\Contract\ApplicationFactoryInterface;
use Throwable;

final class AmphpServerFactory
{
    public static function create(
        ApplicationFactoryInterface $applicationFactory,
        string $host = '127.0.0.1',
        int $port = 1337,
        ?LoggerInterface $logger = null,
        ?ServerRequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ): AmphpServer {
        return self::createWithOptions(
            $applicationFactory,
            $host,
            $port,
            new ServerOptions(),
            $logger,
            $requestFactory,
            $streamFactory,
        );
    }

    /**
     * Same as {@see create()} with control over limits, compression, sockets,
     * error handling and middleware.
     */
    public static function createWithOptions(
        ApplicationFactoryInterface $applicationFactory,
        string $host,
        int $port,
        ServerOptions $options,
        ?LoggerInterface $logger = null,
        ?ServerRequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ): AmphpServer {
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException('Port must be between 0 and 65535.');
        }

        try {
            $address = new InternetAddress($host, $port);
        } catch (SocketException $exception) {
            throw new InvalidArgumentException('Host must be an IPv4 or IPv6 address.', previous: $exception);
        }

        $logger ??= new NullLogger();

        $socketFactory = $options->serverSocketFactory ?? new ResourceServerSocketFactory();
        if ($options->connectionLimit !== null) {
            $socketFactory = new ConnectionLimitingServerSocketFactory(
                new LocalSemaphore($options->connectionLimit),
                $socketFactory,
            );
        }

        $clientFactory = new SocketClientFactory($logger);
        if ($options->connectionLimitPerIp !== null) {
            $clientFactory = new ConnectionLimitingClientFactory(
                $clientFactory,
                $logger,
                $options->connectionLimitPerIp,
            );
        }

        $middleware = [];
        if ($options->concurrencyLimit !== null) {
            $middleware[] = new ConcurrencyLimitingMiddleware($options->concurrencyLimit);
        }
        if ($options->compression) {
            if (\extension_loaded('zlib')) {
                $middleware[] = new CompressionMiddleware();
            } else {
                $logger->warning(
                    'The zlib extension is not loaded which prevents using compression. '
                    . 'Set compression to false in ServerOptions or enable zlib.'
                );
            }
        }
        foreach ($options->middleware as $extra) {
            $middleware[] = $extra;
        }

        $server = new SocketHttpServer(
            $logger,
            $socketFactory,
            $clientFactory,
            $middleware,
            $options->allowedMethods,
            new DefaultHttpDriverFactory(
                $logger,
                HttpDriver::DEFAULT_STREAM_TIMEOUT,
                HttpDriver::DEFAULT_CONNECTION_TIMEOUT,
                $options->headerSizeLimit,
                $options->bodySizeLimit,
            ),
        );
        $server->expose($address);

        return self::fromSocketHttpServer(
            $server,
            $applicationFactory,
            $logger,
            $requestFactory,
            $streamFactory,
            $options->errorHandler,
            $options->fallbackResponse,
        );
    }

    /**
     * Wrap a caller-built server (already exposed on its addresses).
     *
     * @param (Closure(Throwable): Response)|null $fallbackResponse
     */
    public static function fromSocketHttpServer(
        SocketHttpServer $server,
        ApplicationFactoryInterface $applicationFactory,
        ?LoggerInterface $logger = null,
        ?ServerRequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?ErrorHandler $errorHandler = null,
        ?Closure $fallbackResponse = null,
    ): AmphpServer {
        $logger ??= new NullLogger();
        $psr17 = new Psr17Factory();

        return new AmphpServer(
            $server,
            new SlimAmphpBridge(
                $applicationFactory->create(),
                new Psr7RequestMapper($requestFactory ?? $psr17, $streamFactory ?? $psr17),
                new Psr7ResponseMapper(),
                $logger,
                $fallbackResponse,
            ),
            $errorHandler,
        );
    }
}
