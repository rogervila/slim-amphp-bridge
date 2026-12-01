<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\HttpClient;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Http\Client\Connection\Connection;
use Amp\Http\Client\Connection\ConnectionFactory;
use Amp\Http\Client\Request;
use Amp\Sync\LocalSemaphore;
use Amp\Sync\Lock;
use InvalidArgumentException;
use LogicException;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;

/**
 * Caps the total number of open outbound connections per worker. amphp's
 * `ConnectionLimitingPool` only bounds connections per authority, so with
 * many upstream hosts a worker could otherwise open (hosts × per-host
 * limit) sockets. While the cap is reached, new connections wait (bounded by
 * the request Cancellation).
 *
 * The cap counts OPEN connections, including idle keep-alive ones: a slot is
 * held for the connection's whole life and released only when it closes.
 * amphp/http-client gives no hook when a pooled connection turns idle or is
 * reused, so the slot cannot be returned while the socket stays open. Two
 * consequences:
 *
 * - idle connections to one host can make requests to another host wait for
 *   a slot until they close, so size `maxConnections` (`HTTP_MAX_CONNECTIONS`)
 *   at least `maxConnectionsPerHost` × the number of hosts expected to be busy
 *   at the same time;
 * - idle connections are closed after `$idleTimeout` seconds without a request
 *   (checked every `$idleTimeout / 2`, so an idle connection closes between
 *   1× and 1.5× `$idleTimeout`), which frees their slots. Without this, amphp
 *   keeps an idle HTTP/1.1 connection for the upstream's `Keep-Alive` timeout
 *   (up to 60 s) and an HTTP/2 connection until the upstream closes it.
 */
final readonly class GlobalLimitConnectionFactory implements ConnectionFactory
{
    public const DEFAULT_IDLE_TIMEOUT = 10.0;

    private LocalSemaphore $semaphore;

    /**
     * @param positive-int $maxConnections
     * @param float        $idleTimeout seconds an idle connection is kept open (> 0)
     */
    public function __construct(
        private ConnectionFactory $inner,
        int $maxConnections,
        private float $idleTimeout = self::DEFAULT_IDLE_TIMEOUT,
    ) {
        if ($idleTimeout <= 0.0) {
            throw new InvalidArgumentException('The idle connection timeout must be a positive number of seconds');
        }

        $this->semaphore = new LocalSemaphore($maxConnections);
    }

    public function create(Request $request, Cancellation $cancellation): Connection
    {
        $acquire = async($this->semaphore->acquire(...));

        try {
            $lock = $acquire->await($cancellation);
        } catch (CancelledException $exception) {
            // LocalSemaphore::acquire() takes no Cancellation: the abandoned
            // waiter stays queued and is granted a slot later. Hand that slot
            // straight back, or every cancelled wait would leak one for good.
            $acquire->map(static function (mixed $lock): void {
                if ($lock instanceof Lock) {
                    $lock->release();
                }
            })->ignore();

            throw $exception;
        }

        if (!$lock instanceof Lock) {
            throw new LogicException('Semaphore::acquire() must return a Lock');
        }

        try {
            $connection = $this->inner->create($request, $cancellation);
        } catch (Throwable $exception) {
            $lock->release();

            throw $exception;
        }

        $watcher = self::closeWhenIdle($connection, $this->idleTimeout);

        $connection->onClose(static function () use ($lock, $watcher): void {
            EventLoop::cancel($watcher);
            $lock->release();
        });

        return $connection;
    }

    /**
     * Closes $connection once it has been idle for $idleTimeout seconds. The
     * timer is unreferenced: it never keeps the event loop alive.
     */
    private static function closeWhenIdle(Connection $connection, float $idleTimeout): string
    {
        $idleSince = null;
        $interval = $idleTimeout / 2;

        $watcher = EventLoop::repeat($interval, static function () use ($connection, $idleTimeout, &$idleSince): void {
            if (!$connection->isIdle()) {
                $idleSince = null;

                return;
            }

            $now = hrtime(true) / 1e9;
            $idleSince ??= $now;
            if ($now - $idleSince >= $idleTimeout - 1e-3) {
                $connection->close();
            }
        });
        EventLoop::unreference($watcher);

        return $watcher;
    }
}
