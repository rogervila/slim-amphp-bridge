<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Id;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Id\RandomIdGenerator;

#[CoversClass(RandomIdGenerator::class)]
final class RandomIdGeneratorTest extends TestCase
{
    public function testHexRendersTwoLowercaseCharactersPerByte(): void
    {
        $ids = new RandomIdGenerator();

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $ids->hex(8));
        self::assertMatchesRegularExpression('/^[0-9a-f]{2}$/', $ids->hex(1));
    }

    public function testRequestIdIs32HexCharacters(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (new RandomIdGenerator())->requestId());
    }

    public function testValuesAreUnique(): void
    {
        $ids = new RandomIdGenerator();
        $values = [];
        for ($i = 0; $i < 200; ++$i) {
            $values[] = $ids->requestId();
        }

        self::assertCount(200, array_unique($values));
    }
}
