<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Database;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Mysql\MysqlConfig;
use Amp\Mysql\MysqlConnection;
use Amp\Mysql\MysqlResult;
use Amp\Sql\SqlConfig;
use Amp\Sql\SqlConnection;
use Amp\Sql\SqlConnector;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Rogervila\SlimAmphpBridge\Database\SessionConnector;
use RuntimeException;

use function Amp\delay;

#[CoversClass(SessionConnector::class)]
final class SessionConnectorTest extends TestCase
{
    public function testConnectsThroughTheInnerConnectorThenSetsTheSessionTimeZone(): void
    {
        $connection = $this->createMock(MysqlConnection::class);
        $connection->expects(self::once())
            ->method('query')
            ->with("SET time_zone = '+00:00'")
            ->willReturn($this->createStub(MysqlResult::class));
        $inner = self::recordingConnector($connection);
        $config = new MysqlConfig('127.0.0.1');
        $cancellation = (new DeferredCancellation())->getCancellation();

        $result = (new SessionConnector($inner, '+00:00'))->connect($config, $cancellation);

        self::assertSame($connection, $result);
        self::assertSame([[$config, $cancellation]], $inner->calls);
    }

    public function testANamedZoneIsInlinedVerbatim(): void
    {
        $connection = $this->createMock(MysqlConnection::class);
        $connection->expects(self::once())
            ->method('query')
            ->with("SET time_zone = 'America/Argentina/Buenos_Aires'")
            ->willReturn($this->createStub(MysqlResult::class));

        SessionConnector::wrap(self::recordingConnector($connection), 'America/Argentina/Buenos_Aires')
            ->connect(new MysqlConfig('127.0.0.1'));
    }

    public function testTimeZoneAndMaxExecutionTimeShareOneStatement(): void
    {
        $connection = $this->createMock(MysqlConnection::class);
        $connection->expects(self::once())
            ->method('query')
            ->with("SET time_zone = 'UTC', SESSION max_execution_time = 1500")
            ->willReturn($this->createStub(MysqlResult::class));

        SessionConnector::wrap(self::recordingConnector($connection), 'UTC', 1500)->connect(new MysqlConfig('127.0.0.1'));
    }

    public function testMaxExecutionTimeAlone(): void
    {
        self::assertSame('SET SESSION max_execution_time = 250', SessionConnector::wrap(null, null, 250)->statement());
    }

    public function testAFailingSetStatementClosesTheConnectionAndPropagates(): void
    {
        $connection = $this->createMock(MysqlConnection::class);
        $connection->method('query')->willThrowException(new RuntimeException('Unknown or incorrect time zone'));
        $connection->expects(self::once())->method('close');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown or incorrect time zone');
        (new SessionConnector(self::recordingConnector($connection), 'Nowhere/Land'))->connect(new MysqlConfig('127.0.0.1'));
    }

    public function testASlowSetStatementIsBoundedByTheTimeoutAndClosesTheConnection(): void
    {
        $connection = $this->slowConnection();
        $connection->expects(self::once())->method('close');

        $start = microtime(true);
        try {
            (new SessionConnector(self::recordingConnector($connection), 'UTC', null, 0.05))
                ->connect(new MysqlConfig('127.0.0.1'));
            self::fail('Expected a timeout');
        } catch (CancelledException) {
            self::assertLessThan(1.0, microtime(true) - $start);
        }
    }

    public function testASlowSetStatementHonoursTheConnectCancellation(): void
    {
        $connection = $this->slowConnection();
        $connection->expects(self::once())->method('close');
        $deferred = new DeferredCancellation();
        EventLoop::delay(0.02, static fn () => $deferred->cancel());

        $this->expectException(CancelledException::class);
        (new SessionConnector(self::recordingConnector($connection), 'UTC'))
            ->connect(new MysqlConfig('127.0.0.1'), $deferred->getCancellation());
    }

    public function testWrapWithoutAnInnerConnectorUsesTheDefaultMysqlConnector(): void
    {
        self::assertInstanceOf(SessionConnector::class, SessionConnector::wrap(null, 'UTC'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidZones(): iterable
    {
        yield 'quote injection' => ["+00:00'; DROP TABLE t; --"];
        yield 'space' => ['Europe/ Paris'];
        yield 'empty' => [''];
        yield 'backslash' => ['a\\b'];
        yield 'trailing newline' => ["UTC\n"];
    }

    #[DataProvider('invalidZones')]
    public function testRejectsAnythingOutsideTheSafeCharacterSet(string $zone): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionConnector(self::recordingConnector($this->createStub(MysqlConnection::class)), $zone);
    }

    public function testRejectsANonPositiveMaxExecutionTime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SessionConnector::wrap(null, null, 0);
    }

    public function testRejectsNothingToSet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SessionConnector::wrap(null, null);
    }

    public function testRejectsANonPositiveTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SessionConnector::wrap(null, 'UTC', null, 0.0);
    }

    /**
     * @return MysqlConnection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function slowConnection(): MysqlConnection
    {
        $result = $this->createStub(MysqlResult::class);
        $connection = $this->createMock(MysqlConnection::class);
        $connection->method('query')->willReturnCallback(static function () use ($result): MysqlResult {
            delay(2);

            return $result;
        });

        return $connection;
    }

    private static function recordingConnector(MysqlConnection $connection): RecordingConnector
    {
        return new RecordingConnector($connection);
    }
}

/**
 * @internal
 *
 * @implements SqlConnector<MysqlConfig, MysqlConnection>
 */
final class RecordingConnector implements SqlConnector
{
    /** @var list<array{SqlConfig, Cancellation|null}> */
    public array $calls = [];

    public function __construct(private readonly MysqlConnection $connection)
    {
    }

    public function connect(SqlConfig $config, ?Cancellation $cancellation = null): SqlConnection
    {
        $this->calls[] = [$config, $cancellation];

        return $this->connection;
    }
}
