<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;

/**
 * @internal Original values and positions retained independently of point updates.
 *
 * @template TValue
 */
final readonly class RtMetadataRead
{
    /**
     * @param RtStalenessBacking<TValue> $backing Store retaining the revision
     * @param int $revision Original value revision
     * @param int $last Last admitted position
     */
    public function __construct(
        private RtStalenessBacking $backing,
        private int $revision,
        private int $last,
    ) {
    }

    /** Releases this reader's interest in the original history. */
    public function __destruct()
    {
        $this->backing->release($this, $this->revision);
    }

    /**
     * @param string $key Exact original entry key
     * @return TValue|null Original value or absence
     */
    public function value(string $key): mixed
    {
        return $this->backing->at($key, $this->revision);
    }

    /** @return Generator<int, array{string, TValue}|null> One original position per step */
    public function entries(): Generator
    {
        yield from $this->backing->entries($this->last, $this->revision);
    }
}
