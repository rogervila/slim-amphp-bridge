<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\App;

use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Rogervila\SlimAmphpBridge\App\SlimApplicationFactory;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
use Rogervila\SlimAmphpBridge\Middleware\RequestIdMiddleware;
use Rogervila\SlimAmphpBridge\Tests\Support\PlatformFixture;
use Rogervila\SlimAmphpBridge\Tests\Support\RecordingLogger;

use function Amp\delay;

#[CoversClass(SlimApplicationFactory::class)]
final class SlimApplicationFactoryTest extends TestCase
{
    private string $dir;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->dir = PlatformFixture::tempDir();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        PlatformFixture::removeDir($this->dir);
    }

    public function testRegistersTheRoutesAndAddsTheRequestId(): void
    {
        $app = $this->factory(PlatformFixture::settings(), PlatformFixture::routesFile($this->dir))->create();
        $psr17 = new Psr17Factory();

        $response = $app->handle($psr17->createServerRequest('GET', '/hello/demo')->withHeader('X-Request-Id', 'abc-123'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"hello":"demo"}', (string) $response->getBody());
        self::assertSame('abc-123', $response->getHeaderLine(RequestIdMiddleware::HEADER));
        delay(0); // records are emitted off the request fiber
        $access = $this->logger->withMessage('request');
        self::assertCount(1, $access);
        self::assertSame('abc-123', $access[0]['context']['request_id']);
        self::assertSame(200, $access[0]['context']['status']);
    }

    public function testTheAccessLogRecordsTheRenderedErrorStatus(): void
    {
        $app = $this->factory(PlatformFixture::settings(), PlatformFixture::routesFile($this->dir))->create();
        $psr17 = new Psr17Factory();

        $response = $app->handle($psr17->createServerRequest('GET', '/missing'));

        self::assertSame(404, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine(RequestIdMiddleware::HEADER));
        delay(0); // records are emitted off the request fiber
        $access = $this->logger->withMessage('request');
        self::assertCount(1, $access);
        self::assertSame(404, $access[0]['context']['status']);
        self::assertSame($response->getHeaderLine(RequestIdMiddleware::HEADER), $access[0]['context']['request_id']);
    }

    public function testHandlersSeeTheRequestDeadline(): void
    {
        $routes = $this->dir . '/deadline.php';
        file_put_contents($routes, <<<'PHP'
            <?php

            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;
            use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;
            use Slim\App;

            return static function (App $app): void {
                $app->get('/deadline', function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
                    $response->getBody()->write(get_debug_type($request->getAttribute(DeadlineMiddleware::ATTRIBUTE)));

                    return $response;
                });
            };
            PHP);

        $app = $this->factory(PlatformFixture::settings(), $routes)->create();
        $response = $app->handle((new Psr17Factory())->createServerRequest('GET', '/deadline'));

        self::assertStringContainsString('Cancellation', (string) $response->getBody());
    }

    public function testErrorDetailsFollowTheDebugSetting(): void
    {
        $routes = $this->dir . '/failing.php';
        file_put_contents($routes, <<<'PHP'
            <?php

            use Slim\App;

            return static function (App $app): void {
                $app->get('/fail', function (): never {
                    throw new RuntimeException('boom-detail');
                });
            };
            PHP);
        $request = (new Psr17Factory())->createServerRequest('GET', '/fail')->withHeader('Accept', 'application/json');

        $debug = $this->factory(PlatformFixture::settings(['APP_DEBUG' => 'true']), $routes)->create()->handle($request);
        $quiet = $this->factory(PlatformFixture::settings(['APP_DEBUG' => 'false']), $routes)->create()->handle($request);

        self::assertSame(500, $debug->getStatusCode());
        self::assertStringContainsString('boom-detail', (string) $debug->getBody());
        self::assertSame(500, $quiet->getStatusCode());
        self::assertStringNotContainsString('boom-detail', (string) $quiet->getBody());
        delay(0); // records are emitted off the request fiber
        // Logged once per request by the error logging middleware, not by Slim.
        self::assertCount(2, $this->logger->withMessage('Unhandled error'));
        delay(0); // records are emitted off the request fiber
        $access = $this->logger->withMessage('request');
        self::assertCount(2, $access);
        self::assertSame(500, $access[0]['context']['status']);
    }

    public function testAMissingRoutesFileFails(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Routes file not found');

        $this->factory(PlatformFixture::settings(), $this->dir . '/none.php')->create();
    }

    public function testARoutesFileMustReturnACallable(): void
    {
        file_put_contents($this->dir . '/invalid.php', "<?php\nreturn 42;\n");

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must return a callable');

        $this->factory(PlatformFixture::settings(), $this->dir . '/invalid.php')->create();
    }

    private function factory(PlatformSettings $settings, string $routes): SlimApplicationFactory
    {
        return new SlimApplicationFactory($this->container($settings, $routes), $settings, $routes);
    }

    private function container(PlatformSettings $settings, string $routes): ContainerInterface
    {
        return ContainerFactory::create(
            $settings,
            [PlatformDefinitions::definitions($routes)],
            [LoggerInterface::class => $this->logger],
        );
    }
}
