<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Cache;

use Amp\Cache\AtomicCache;
use Amp\Cache\LocalCache;
use Amp\Sync\LocalKeyedMutex;
use Rogervila\SlimAmphpBridge\Config\CacheSettings;

/**
 * Creates per-worker caches for slowly changing reference data (lookup
 * tables, translated labels, …): bounded {@see LocalCache} instances,
 * optionally wrapped in an {@see AtomicCache} so a cache miss computes the
 * value once per key even under concurrent fibers. Caches are per worker and
 * never shared between workers.
 */
final readonly class CacheFactory
{
    public function __construct(private CacheSettings $settings)
    {
    }

    /**
     * A bounded local cache. `$sizeLimit` defaults to the configured cache
     * bound.
     *
     * @param positive-int|null $sizeLimit
     *
     * @return LocalCache<mixed>
     */
    public function createLocal(?int $sizeLimit = null): LocalCache
    {
        return new LocalCache($sizeLimit ?? $this->settings->sizeLimit);
    }

    /**
     * A bounded cache with single-flight computation per key.
     *
     * @param positive-int|null $sizeLimit
     *
     * @return AtomicCache<mixed>
     */
    public function createAtomic(?int $sizeLimit = null): AtomicCache
    {
        return new AtomicCache($this->createLocal($sizeLimit), new LocalKeyedMutex());
    }

    /**
     * Default freshness (seconds) for cached entries.
     */
    public function ttl(): int
    {
        return $this->settings->ttl;
    }
}
