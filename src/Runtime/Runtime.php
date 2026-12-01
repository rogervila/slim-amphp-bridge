<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Runtime;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Cluster\Cluster;
use Amp\DeferredCancellation;
use Amp\Mysql\MysqlConnectionPool;
use Dotenv\Dotenv;
use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\UnsupportedFeatureException;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;

use function Amp\trapSignal;
use function class_exists;
use function date_default_timezone_set;
use function get_debug_type;
use function is_array;
use function is_string;
use function preg_match;

/**
 * Entry-point helpers for a long-running worker. One script serves both
 * standalone (`php public/index.php [port]`) and under the cluster watcher
 * (`vendor/bin/cluster -w 4 public/index.php`):
 *
 * ```php
 * Runtime::loadDotenv($root);
 * $platform = EnvSettings::platform(Env::fromGlobals());
 * $container = ContainerFactory::create($platform, [PlatformDefinitions::definitions($root . '/routes.php')]);
 * Runtime::serve($container, Runtime::portFromArgv());
 * ```
 */
final class Runtime
{
    /**
     * Load `<root>/.env` when it exists. Real environment variables always win
     * and a missing file is not an error, so production needs no `.env`.
     *
     * @throws LogicException when vlucas/phpdotenv is not installed
     */
    public static function loadDotenv(string $root): void
    {
        if (!class_exists(Dotenv::class)) {
            throw new LogicException('Runtime::loadDotenv() requires the "vlucas/phpdotenv" package (composer require vlucas/phpdotenv).');
        }

        Dotenv::createImmutable($root)->safeLoad();
    }

    /**
     * The listening port given as the first script argument
     * (`php public/index.php 8080`), or null when there is none. A
     * non-numeric first argument is ignored.
     *
     * @param array<mixed>|null $argv defaults to `$_SERVER['argv']`
     *
     * @return int<0, 65535>|null
     *
     * @throws InvalidArgumentException when the port is out of range
     */
    public static function portFromArgv(?array $argv = null): ?int
    {
        $argv ??= is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
        $argument = $argv[1] ?? null;

        if (!is_string($argument) || preg_match('/^\d{1,5}$/D', $argument) !== 1) {
            return null;
        }

        $port = (int) $argument;
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException("The listening port must be between 0 and 65535, got {$port}.");
        }

        return $port;
    }

    /**
     * Serve until shutdown is requested, then stop gracefully.
     *
     *  1. When {@see PlatformSettings} is bound, its time zone becomes the
     *     PHP default time zone, so every date the application derives uses it.
     *  2. Every `$warmup` entry is resolved, so file-backed or expensive
     *     singletons are ready before the first request.
     *  3. The server comes from the container's {@see ClusterServerFactory}.
     *  4. Shutdown: inside a cluster worker when the watcher terminates it;
     *     standalone on SIGINT/SIGTERM (and the other signals of
     *     `Cluster::getSignalList()`). Where signals are unsupported (for
     *     example Windows without a signal-capable event loop extension) the
     *     server runs until the process is stopped.
     *  5. After in-flight requests finished, the database pools are closed
     *     (when amphp/mysql is installed and the container provides a
     *     {@see ConnectionRegistry}) and every `$onShutdown` callback runs.
     *
     * @param int|null           $port       listen port instead of the configured one (0 = any free port)
     * @param list<string>       $warmup     container entries to resolve before serving
     * @param list<callable(): void> $onShutdown callbacks run after the server stopped
     *
     * @throws LogicException when the container has no ClusterServerFactory
     */
    public static function serve(
        ContainerInterface $container,
        ?int $port = null,
        array $warmup = [],
        array $onShutdown = [],
    ): void {
        $platform = self::platformSettings($container);
        if ($platform !== null) {
            date_default_timezone_set($platform->timezone->getName());
        }

        foreach ($warmup as $id) {
            $container->get($id);
        }

        $factory = $container->get(ClusterServerFactory::class);
        if (!$factory instanceof ClusterServerFactory) {
            throw new LogicException('The container entry ' . ClusterServerFactory::class . ' resolved to ' . get_debug_type($factory) . '.');
        }

        $server = $factory->create($port);

        $shutdown = new DeferredCancellation();
        $stopped = new DeferredCancellation();
        $stoppedCancellation = $stopped->getCancellation();
        EventLoop::queue(static function () use ($shutdown, $stoppedCancellation): void {
            if (self::awaitShutdownRequest($stoppedCancellation)) {
                $shutdown->cancel();
            }
        });

        try {
            $server->run($shutdown->getCancellation());
        } finally {
            // Releases the signal or termination watcher when the server stopped on its own.
            $stopped->cancel();
        }

        if (class_exists(MysqlConnectionPool::class) && $container->has(ConnectionRegistry::class)) {
            $registry = $container->get(ConnectionRegistry::class);
            if ($registry instanceof ConnectionRegistry) {
                $registry->close();
            }
        }

        foreach ($onShutdown as $callback) {
            $callback();
        }
    }

    /**
     * @return bool true when shutdown was requested, false when waiting stopped otherwise
     */
    private static function awaitShutdownRequest(Cancellation $stopped): bool
    {
        try {
            if (Cluster::isWorker()) {
                Cluster::awaitTermination($stopped);
            } else {
                trapSignal(Cluster::getSignalList(), true, $stopped);
            }
        } catch (CancelledException) {
            return false;
        } catch (UnsupportedFeatureException) {
            // No signal support: run until the process is stopped.
            return false;
        }

        return true;
    }

    private static function platformSettings(ContainerInterface $container): ?PlatformSettings
    {
        try {
            $platform = $container->has(PlatformSettings::class) ? $container->get(PlatformSettings::class) : null;
        } catch (ContainerExceptionInterface) {
            // Autowiring containers report every class; an unbound settings class cannot be built.
            return null;
        }

        return $platform instanceof PlatformSettings ? $platform : null;
    }
}
