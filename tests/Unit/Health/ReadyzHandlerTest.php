<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use Rogervila\SlimAmphpBridge\Health\ReadinessProbe;
use Rogervila\SlimAmphpBridge\Health\ReadyzHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Amp\Cancellation;
use Amp\NullCancellation;
use Rogervila\SlimAmphpBridge\Middleware\DeadlineMiddleware;

#[CoversClass(ReadyzHandler::class)]
final class ReadyzHandlerTest extends TestCase
{
    public function testReturns200WhenEveryDependencyIsReachable(): void
    {
        $handler = new ReadyzHandler($this->probe(['primary' => true, 'secondary' => true]));

        $response = ($handler)((new Psr17Factory())->createServerRequest('GET', '/readyz'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString(
            json_encode(['status' => 'ok', 'checks' => ['primary' => true, 'secondary' => true]], JSON_THROW_ON_ERROR),
            (string) $response->getBody(),
        );
    }

    public function testReturns503WhenADependencyIsUnreachable(): void
    {
        $handler = new ReadyzHandler($this->probe(['primary' => true, 'secondary' => false]));

        $response = ($handler)((new Psr17Factory())->createServerRequest('GET', '/readyz'), new Response());

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('"status":"error"', (string) $response->getBody());
    }

    public function testPassesTheRequestCancellationToTheProbe(): void
    {
        $cancellation = new NullCancellation();
        $probe = new class () implements ReadinessProbe {
            public ?Cancellation $received = null;

            public function check(?Cancellation $cancellation = null): array
            {
                $this->received = $cancellation;

                return [];
            }
        };
        $request = (new Psr17Factory())->createServerRequest('GET', '/readyz')
            ->withAttribute(DeadlineMiddleware::ATTRIBUTE, $cancellation);

        (new ReadyzHandler($probe))($request, new Response());

        self::assertSame($cancellation, $probe->received);
    }

    /**
     * @param array<string, bool> $checks
     */
    private function probe(array $checks): ReadinessProbe
    {
        return new class ($checks) implements ReadinessProbe {
            /**
             * @param array<string, bool> $checks
             */
            public function __construct(private array $checks)
            {
            }

            public function check(?\Amp\Cancellation $cancellation = null): array
            {
                return $this->checks;
            }
        };
    }
}
