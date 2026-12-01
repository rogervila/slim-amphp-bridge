<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Testing;

use Rogervila\SlimAmphpBridge\Testing\JsonAssert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class JsonAssertTest extends TestCase
{
    public function testObjectKeyOrderIgnored(): void
    {
        JsonAssert::assertJsonEquals(
            '{"a":1,"b":{"x":[1,2],"y":null}}',
            '{"b":{"y":null,"x":[1,2]},"a":1}',
        );
        $this->addToAssertionCount(1);
    }

    public function testListOrderSignificant(): void
    {
        $this->assertFails('{"a":[1,2]}', '{"a":[2,1]}');
        $this->assertFails('[{"a":1},{"b":2}]', '[{"b":2},{"a":1}]');
    }

    public function testValueDiffers(): void
    {
        $this->assertFails('{"a":1}', '{"a":2}');
        $this->assertFails('{"a":[]}', '{"a":{}}');
    }

    private function assertFails(string $expected, string $actual): void
    {
        try {
            JsonAssert::assertJsonEquals($expected, $actual);
        } catch (AssertionFailedError) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('Expected assertion to fail');
    }
}
