<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use PHPUnit\Framework\Assert;

use function is_array;
use function is_object;

/**
 * JSON assertions: object key sequence ignored, list sequence significant.
 */
final class JsonAssert
{
    public static function assertJsonEquals(string $expected, string $actual, string $message = ''): void
    {
        Assert::assertSame(
            self::normalize(json_decode($expected, false, 512, JSON_THROW_ON_ERROR)),
            self::normalize(json_decode($actual, false, 512, JSON_THROW_ON_ERROR)),
            $message,
        );
    }

    /**
     * Objects become key-sorted arrays tagged so {} and [] stay distinct.
     */
    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }
        if (is_object($value)) {
            $props = get_object_vars($value);
            ksort($props, SORT_STRING);

            return ['__object' => array_map(self::normalize(...), $props)];
        }

        return $value;
    }
}
