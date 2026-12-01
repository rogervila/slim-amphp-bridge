<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Testing;

use Rogervila\SlimAmphpBridge\Id\IdGenerator;

/**
 * Deterministic id generator for stable snapshots. Returns queued values
 * first-in first-out, then a repeatable derived token once the queue is empty.
 */
final class FakeIdGenerator implements IdGenerator
{
    /** @var list<string> */
    private array $queue;

    private int $counter = 0;

    /**
     * @param list<string> $queue
     */
    public function __construct(array $queue = [])
    {
        $this->queue = $queue;
    }

    public function hex(int $bytes): string
    {
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }

        ++$this->counter;

        return str_pad(dechex($this->counter), $bytes * 2, '0', STR_PAD_LEFT);
    }

    public function requestId(): string
    {
        return $this->hex(16);
    }
}
