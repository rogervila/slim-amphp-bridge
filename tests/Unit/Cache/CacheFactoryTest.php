<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Cache\CacheFactory;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

#[CoversClass(CacheFactory::class)]
final class CacheFactoryTest extends TestCase
{
    public function testLocalCacheIsBoundedByTheConfiguredSizeLimit(): void
    {
        $cache = (new CacheFactory(new CacheSettings(ttl: 60, sizeLimit: 2)))->createLocal();

        $cache->set('a', 1);
        $cache->set('b', 2);
        $cache->set('c', 3);

        self::assertCount(2, $cache);
        self::assertNull($cache->get('a'), 'the least recently used entry is evicted');
        self::assertSame(3, $cache->get('c'));
    }

    public function testAnExplicitSizeLimitOverridesTheConfiguredOne(): void
    {
        $cache = (new CacheFactory(new CacheSettings(ttl: 60, sizeLimit: 100)))->createLocal(1);

        $cache->set('a', 1);
        $cache->set('b', 2);

        self::assertCount(1, $cache);
        self::assertSame(2, $cache->get('b'));
    }

    public function testEveryCallCreatesAnIndependentCache(): void
    {
        $factory = new CacheFactory(new CacheSettings(ttl: 60, sizeLimit: 10));
        $first = $factory->createLocal();
        $first->set('k', 'v');

        self::assertNull($factory->createLocal()->get('k'));
    }

    public function testAtomicCacheComputesAMissOncePerKeyUnderConcurrency(): void
    {
        $cache = (new CacheFactory(new CacheSettings(ttl: 60, sizeLimit: 10)))->createAtomic();
        $computations = 0;
        $compute = static function () use (&$computations): string {
            ++$computations;
            delay(0.02);

            return 'value';
        };

        $values = await([
            async(static fn (): mixed => $cache->computeIfAbsent('k', $compute, 60)),
            async(static fn (): mixed => $cache->computeIfAbsent('k', $compute, 60)),
            async(static fn (): mixed => $cache->computeIfAbsent('k', $compute, 60)),
        ]);

        self::assertSame(['value', 'value', 'value'], $values);
        self::assertSame(1, $computations);
    }

    public function testTtlIsTheConfiguredFreshness(): void
    {
        $factory = new CacheFactory(new CacheSettings(ttl: 3600, sizeLimit: 10));

        self::assertSame(3600, $factory->ttl());
    }
}
