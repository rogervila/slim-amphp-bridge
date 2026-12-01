<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Testing\FakeIdGenerator;

#[CoversClass(FakeIdGenerator::class)]
final class FakeIdGeneratorTest extends TestCase
{
    public function testQueuedValuesAreReturnedInOrderThenACounterTakesOver(): void
    {
        $ids = new FakeIdGenerator(['first', 'second']);

        self::assertSame('first', $ids->hex(4));
        self::assertSame('second', $ids->requestId());
        self::assertSame('00000001', $ids->hex(4));
        self::assertSame('00000002', $ids->hex(4));
    }

    public function testRequestIdIsThirtyTwoHexCharacters(): void
    {
        $ids = new FakeIdGenerator();

        self::assertSame('00000000000000000000000000000001', $ids->requestId());
        self::assertSame('00000000000000000000000000000002', $ids->requestId());
    }

    public function testSeparateInstancesAreIndependentAndRepeatable(): void
    {
        self::assertSame((new FakeIdGenerator())->hex(8), (new FakeIdGenerator())->hex(8));
    }
}
