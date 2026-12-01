<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;

#[CoversClass(CacheSettings::class)]
final class CacheSettingsTest extends TestCase
{
    public function testKeepsTheValues(): void
    {
        $cache = new CacheSettings(60, 500);

        self::assertSame(60, $cache->ttl);
        self::assertSame(500, $cache->sizeLimit);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function invalid(): iterable
    {
        yield 'zero ttl' => [0, 1];
        yield 'negative size' => [1, -1];
    }

    #[DataProvider('invalid')]
    public function testRejectsNonPositiveValues(int $ttl, int $sizeLimit): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CacheSettings($ttl, $sizeLimit);
    }
}
