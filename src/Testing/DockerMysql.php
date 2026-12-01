<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\Socket\ConnectContext;
use Amp\Socket\SocketException;
use Amp\TimeoutCancellation;
use Closure;
use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Secret;
use RuntimeException;

use function Amp\Socket\connect;
use function in_array;
use function is_string;
use function str_contains;
use function strlen;

/**
 * Connection values for database tests that run against a disposable MySQL
 * (the docker-compose service on 127.0.0.1:33306, or a CI service container
 * reachable as `mysql`).
 *
 * Every value can be overridden through environment variables with a
 * configurable prefix (default `TEST_DB_`): `TEST_DB_HOST`, `TEST_DB_PORT`,
 * `TEST_DB_USER`, `TEST_DB_PASSWORD` and `TEST_DB_SCHEMA`. The host is checked
 * against a fixed allow-list of local names, so a misconfigured environment
 * can never make a test write to a shared or production database.
 *
 * Two more guards:
 *
 * - port 3306 on a loopback host (`127.0.0.1`, `localhost`, `::1`) is refused
 *   unless `allowDefaultPort` is true: on a developer machine it is usually a
 *   real MySQL server or an SSH tunnel to a remote one. Use the test port
 *   (33306 by default) instead;
 * - the service name `mysql` (CI service containers) is accepted only when it
 *   resolves to private or loopback IPv4 addresses, so a DNS entry pointing at
 *   a public server is refused. Port 3306 is fine there.
 */
final class DockerMysql
{
    public const DEFAULT_PREFIX = 'TEST_DB_';

    /** Hosts a disposable test database may live on. */
    public const ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', 'mysql'];

    /** The MySQL default port, refused on loopback hosts unless allowed. */
    public const DEFAULT_MYSQL_PORT = 3306;

    /** Loopback names, where port 3306 is refused by default. */
    public const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /**
     * @param bool                                 $allowDefaultPort accept port 3306 on a loopback host
     * @param (Closure(string): list<string>)|null $resolver         host name => IPv4 addresses (default gethostbynamel)
     */
    public function __construct(
        private readonly string $envPrefix = self::DEFAULT_PREFIX,
        private readonly string $defaultHost = '127.0.0.1',
        private readonly int $defaultPort = 33306,
        private readonly string $defaultUser = 'test',
        private readonly string $defaultPassword = 'test',
        private readonly string $defaultSchema = 'test',
        private readonly bool $allowDefaultPort = false,
        private readonly ?Closure $resolver = null,
    ) {
    }

    /**
     * The database host, guaranteed to be a local, disposable one.
     *
     * @throws RuntimeException when the configured host is not allow-listed
     */
    public function host(): string
    {
        return self::assertLocalHost($this->env('HOST', $this->defaultHost), $this->resolver);
    }

    /**
     * @param (Closure(string): list<string>)|null $resolver host name => IPv4 addresses (default gethostbynamel)
     *
     * @throws RuntimeException when $host is not one of {@see ALLOWED_HOSTS}, or
     *                          is a service name that does not resolve only to
     *                          private or loopback addresses
     */
    public static function assertLocalHost(string $host, ?Closure $resolver = null): string
    {
        if (!in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new RuntimeException("Refusing to run database tests against host {$host}.");
        }

        if (in_array($host, self::LOOPBACK_HOSTS, true)) {
            return $host;
        }

        $addresses = $resolver !== null ? $resolver($host) : (gethostbynamel($host) ?: []);
        if ($addresses === []) {
            throw new RuntimeException("Refusing to run database tests against host {$host}: it does not resolve.");
        }

        foreach ($addresses as $address) {
            if (!self::isPrivateOrLoopback($address)) {
                throw new RuntimeException(
                    "Refusing to run database tests against host {$host}: it resolves to {$address}, "
                    . 'which is not a private or loopback address.',
                );
            }
        }

        return $host;
    }

    /**
     * Private (RFC 1918, RFC 4193), loopback or link-local; anything else,
     * including invalid input, is treated as public.
     */
    public static function isPrivateOrLoopback(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Passes only for public addresses when private and reserved ranges
        // (loopback and link-local are reserved) are excluded.
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * @return int<1, 65535>
     */
    public function port(): int
    {
        $value = $this->env('PORT', (string) $this->defaultPort);
        $port = preg_match('/^\d{1,5}$/', $value) === 1 ? (int) $value : 0;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException("Invalid test database port: {$value}");
        }

        if ($port === self::DEFAULT_MYSQL_PORT && !$this->allowDefaultPort) {
            $host = $this->env('HOST', $this->defaultHost);
            if (in_array($host, self::LOOPBACK_HOSTS, true)) {
                throw new RuntimeException(
                    "Refusing to run database tests against {$host}:3306: on a loopback host this port is usually a "
                    . "real MySQL server or an SSH tunnel to one. Use the test port ({$this->envPrefix}PORT, default "
                    . '33306) or pass allowDefaultPort: true.',
                );
            }
        }

        return $port;
    }

    public function user(): string
    {
        return $this->env('USER', $this->defaultUser);
    }

    public function password(): string
    {
        return $this->env('PASSWORD', $this->defaultPassword);
    }

    public function schema(): string
    {
        return $this->env('SCHEMA', $this->defaultSchema);
    }

    /**
     * Whether a MySQL server answers on the test host and port. Lets a test
     * skip cleanly when the container is not running. A bare TCP connect is
     * not enough (port forwarders may accept connections with nothing behind
     * them), so this waits for the server greeting: a protocol-version-10
     * handshake packet. The host guard still applies: a non-local host throws
     * instead of returning false.
     */
    public function available(float $timeout = 1.0): bool
    {
        $host = $this->host();
        $address = str_contains($host, ':') ? "[{$host}]" : $host;

        try {
            $socket = connect(
                "tcp://{$address}:{$this->port()}",
                (new ConnectContext())->withConnectTimeout($timeout),
            );
        } catch (SocketException) {
            return false;
        }

        try {
            $greeting = $socket->read(new TimeoutCancellation($timeout));
        } catch (CancelledException | StreamException) {
            return false;
        } finally {
            $socket->close();
        }

        // 3-byte length + 1-byte sequence id, then the protocol version (10).
        return $greeting !== null && strlen($greeting) > 4 && $greeting[4] === "\x0a";
    }

    /**
     * Settings for one logical database on the test server.
     *
     * @param positive-int       $maxConnections
     * @param int<0, 65535>|null $port           override, e.g. a closed port to simulate an outage
     * @param string|null        $sqlMode        null keeps the server's sql_mode
     * @param int|null           $queueLimit       statements allowed to wait for a connection, null = default
     * @param int|null           $maxExecutionTime session max_execution_time in ms, null = server value
     */
    public function databaseSettings(
        int $maxConnections = 4,
        ?string $timeZone = null,
        ?string $sqlMode = null,
        ?int $port = null,
        ?string $schema = null,
        ?int $queueLimit = null,
        ?int $maxExecutionTime = null,
    ): DatabaseSettings {
        return new DatabaseSettings(
            host: $this->host(),
            port: $port ?? $this->port(),
            user: $this->user(),
            password: new Secret($this->password()),
            schema: $schema ?? $this->schema(),
            maxConnections: $maxConnections,
            idleTimeout: 60,
            connectTimeout: 2.0,
            charset: 'utf8mb4',
            collation: 'utf8mb4_unicode_ci',
            timeZone: $timeZone,
            sqlMode: $sqlMode,
            queueLimit: $queueLimit,
            maxExecutionTime: $maxExecutionTime,
        );
    }

    /**
     * The same test server under several logical names (they share one pool
     * in a ConnectionRegistry, since the credential is the same).
     *
     * @param list<string> $names
     *
     * @return array<string, DatabaseSettings>
     */
    public function databases(array $names): array
    {
        $databases = [];
        foreach ($names as $name) {
            $databases[$name] = $this->databaseSettings();
        }

        return $databases;
    }

    /**
     * Reads `<prefix><key>` from the environment; empty or unset yields $default.
     */
    public function env(string $key, string $default): string
    {
        $value = getenv($this->envPrefix . $key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
