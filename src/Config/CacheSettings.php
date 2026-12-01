<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

/**
 * Sizing for the per-worker in-memory caches built by
 * {@see \Rogervila\SlimAmphpBridge\Cache\CacheFactory}: every cache is bounded
 * (LRU) and every entry expires, so a long-running worker never grows without
 * limit.
 */
final readonly class CacheSettings
{
    /** @var positive-int seconds an entry stays fresh */
    public int $ttl;

    /** @var positive-int max entries per cache (LRU bound) */
    public int $sizeLimit;

    /**
     * @param int $ttl       seconds an entry stays fresh (>= 1)
     * @param int $sizeLimit max entries per cache (>= 1)
     *
     * @throws \InvalidArgumentException when either value is not positive
     */
    public function __construct(int $ttl, int $sizeLimit)
    {
        if ($ttl < 1 || $sizeLimit < 1) {
            throw new \InvalidArgumentException('Cache TTL and size limit must be positive integers.');
        }

        $this->ttl = $ttl;
        $this->sizeLimit = $sizeLimit;
    }
}
