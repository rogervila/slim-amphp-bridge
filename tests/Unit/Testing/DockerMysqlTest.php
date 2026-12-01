<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Testing\DockerMysql;
use RuntimeException;

/**
 * Uses a unique env prefix per test so the real `TEST_DB_*` variables of the
 * developer or CI environment are never read or modified.
 */
#[CoversClass(DockerMysql::class)]
final class DockerMysqlTest extends TestCase
{
    private const PREFIX = 'SAB_UNIT_DOCKER_MYSQL_';

    protected function tearDown(): void
    {
        foreach (['HOST', 'PORT', 'USER', 'PASSWORD', 'SCHEMA'] as $key) {
            putenv(self::PREFIX . $key);
        }
    }

    public function testDefaultsPointAtTheLocalComposeService(): void
    {
        $docker = new DockerMysql(self::PREFIX);

        self::assertSame('127.0.0.1', $docker->host());
        self::assertSame(33306, $docker->port());
        self::assertSame('test', $docker->user());
        self::assertSame('test', $docker->password());
        self::assertSame('test', $docker->schema());
        self::assertSame('TEST_DB_', DockerMysql::DEFAULT_PREFIX);
    }

    public function testEnvironmentOverridesUseThePrefix(): void
    {
        putenv(self::PREFIX . 'HOST=mysql');
        putenv(self::PREFIX . 'PORT=3306');
        putenv(self::PREFIX . 'USER=ci');
        putenv(self::PREFIX . 'PASSWORD=ci-password');
        putenv(self::PREFIX . 'SCHEMA=ci_schema');
        $docker = new DockerMysql(self::PREFIX, resolver: static fn (): array => ['172.18.0.3']);

        self::assertSame('mysql', $docker->host());
        self::assertSame(3306, $docker->port(), 'the CI service name may use the MySQL default port');
        self::assertSame('ci', $docker->user());
        self::assertSame('ci-password', $docker->password());
        self::assertSame('ci_schema', $docker->schema());
        self::assertSame('ci-password', $docker->databaseSettings()->password->reveal());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function remoteHosts(): iterable
    {
        yield 'hostname' => ['db.example.test'];
        yield 'documentation address' => ['192.0.2.5'];
        yield 'public address' => ['203.0.113.8'];
        yield 'loopback lookalike' => ['127.0.0.1.example.com'];
        yield 'wildcard' => ['0.0.0.0'];
    }

    #[DataProvider('remoteHosts')]
    public function testRefusesEveryNonLocalHost(string $host): void
    {
        putenv(self::PREFIX . "HOST={$host}");
        $docker = new DockerMysql(self::PREFIX);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Refusing to run database tests against host {$host}.");
        $docker->host();
    }

    #[DataProvider('remoteHosts')]
    public function testSettingsAndAvailabilityAlsoRefuseANonLocalHost(string $host): void
    {
        putenv(self::PREFIX . "HOST={$host}");
        $docker = new DockerMysql(self::PREFIX);

        try {
            $docker->databaseSettings();
            self::fail('databaseSettings() must refuse a non-local host');
        } catch (RuntimeException) {
        }

        $this->expectException(RuntimeException::class);
        $docker->available();
    }

    public function testANonLocalDefaultHostIsRefusedToo(): void
    {
        $this->expectException(RuntimeException::class);
        (new DockerMysql(self::PREFIX, defaultHost: 'db.example.test'))->host();
    }

    public function testAllowListIsLocalOnly(): void
    {
        self::assertSame(['127.0.0.1', 'localhost', '::1', 'mysql'], DockerMysql::ALLOWED_HOSTS);
        foreach (DockerMysql::ALLOWED_HOSTS as $host) {
            self::assertSame($host, DockerMysql::assertLocalHost($host, static fn (): array => ['10.1.2.3']));
        }
    }

    public function testRefusesTheDefaultPortOnALoopbackHost(): void
    {
        foreach (DockerMysql::LOOPBACK_HOSTS as $host) {
            putenv(self::PREFIX . "HOST={$host}");
            putenv(self::PREFIX . 'PORT=3306');

            try {
                (new DockerMysql(self::PREFIX))->port();
                self::fail("{$host}:3306 must be refused");
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('SSH tunnel', $exception->getMessage());
            }
        }
    }

    public function testTheDefaultPortCanBeAllowedExplicitly(): void
    {
        putenv(self::PREFIX . 'PORT=3306');

        self::assertSame(3306, (new DockerMysql(self::PREFIX, allowDefaultPort: true))->port());
    }

    public function testADefaultPortDefaultIsRefusedToo(): void
    {
        $this->expectException(RuntimeException::class);
        (new DockerMysql(self::PREFIX, defaultPort: 3306))->databaseSettings();
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function publicResolutions(): iterable
    {
        yield 'public address' => [['203.0.113.8']];
        yield 'one public among private' => [['10.0.0.5', '198.51.100.1']];
        yield 'does not resolve' => [[]];
        yield 'garbage' => [['not-an-ip']];
    }

    /**
     * @param list<string> $addresses
     */
    #[DataProvider('publicResolutions')]
    public function testRefusesTheServiceNameWhenItDoesNotResolveToAPrivateAddress(array $addresses): void
    {
        putenv(self::PREFIX . 'HOST=mysql');
        putenv(self::PREFIX . 'PORT=3306');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run database tests against host mysql:');
        (new DockerMysql(self::PREFIX, resolver: static fn (): array => $addresses))->host();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'loopback' => ['127.0.0.1', true];
        yield 'loopback range' => ['127.8.9.10', true];
        yield 'rfc1918 10/8' => ['10.0.0.1', true];
        yield 'rfc1918 172.16/12' => ['172.20.0.2', true];
        yield 'rfc1918 192.168/16' => ['192.168.1.1', true];
        yield 'ipv6 loopback' => ['::1', true];
        yield 'ipv6 unique local' => ['fd00::1', true];
        yield 'public' => ['8.8.8.8', false];
        yield 'public ipv6' => ['2001:4860:4860::8888', false];
        yield 'invalid' => ['mysql', false];
    }

    #[DataProvider('addresses')]
    public function testPrivateOrLoopbackClassification(string $address, bool $private): void
    {
        self::assertSame($private, DockerMysql::isPrivateOrLoopback($address));
    }

    public function testRejectsAnInvalidPort(): void
    {
        putenv(self::PREFIX . 'PORT=70000');

        $this->expectException(RuntimeException::class);
        (new DockerMysql(self::PREFIX))->port();
    }

    public function testUnavailableWhenNothingListens(): void
    {
        // Port 1 on loopback: nothing listens there in a test environment.
        putenv(self::PREFIX . 'PORT=1');

        self::assertFalse((new DockerMysql(self::PREFIX))->available(0.5));
    }

    public function testDatabaseSettingsAndDatabases(): void
    {
        $docker = new DockerMysql(self::PREFIX);

        $settings = $docker->databaseSettings(maxConnections: 7, timeZone: '+00:00', sqlMode: 'STRICT_ALL_TABLES', port: 1, schema: 'other');
        self::assertSame('127.0.0.1', $settings->host);
        self::assertSame(1, $settings->port);
        self::assertSame('test', $settings->user);
        self::assertSame('other', $settings->schema);
        self::assertSame(7, $settings->maxConnections);
        self::assertSame('+00:00', $settings->timeZone);
        self::assertSame('STRICT_ALL_TABLES', $settings->sqlMode);
        self::assertSame('utf8mb4', $settings->charset);
        self::assertSame('utf8mb4_unicode_ci', $settings->collation);

        $databases = $docker->databases(['reports', 'analytics']);
        self::assertSame(['reports', 'analytics'], array_keys($databases));
        self::assertSame(33306, $databases['reports']->port);
        self::assertSame('test', $databases['analytics']->schema);
        self::assertNull($databases['analytics']->sqlMode);
        self::assertNull($databases['analytics']->timeZone);
    }

    public function testEnvTreatsEmptyAsUnset(): void
    {
        putenv(self::PREFIX . 'SCHEMA=');

        self::assertSame('fallback', (new DockerMysql(self::PREFIX))->env('SCHEMA', 'fallback'));
    }
}
