<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Server\ConcurrencyLimiterFactory;
use Rogervila\SlimAmphpBridge\Server\RejectingConcurrencyLimitMiddleware;
use ValueError;

#[CoversClass(ConcurrencyLimiterFactory::class)]
final class ConcurrencyLimiterFactoryTest extends TestCase
{
    public function testNullLimitDisablesTheLimiter(): void
    {
        self::assertNull(ConcurrencyLimiterFactory::create(null));
    }

    public function testBuildsAFreshLimiterWithZeroCounters(): void
    {
        $limiter = ConcurrencyLimiterFactory::create(5);

        self::assertInstanceOf(RejectingConcurrencyLimitMiddleware::class, $limiter);
        self::assertSame(0, $limiter->inFlight());
        self::assertSame(0, $limiter->rejected());
        self::assertNotSame($limiter, ConcurrencyLimiterFactory::create(5));
    }

    public function testRejectsANonPositiveLimit(): void
    {
        $this->expectException(ValueError::class);
        ConcurrencyLimiterFactory::create(0, ['/ping']);
    }
}
