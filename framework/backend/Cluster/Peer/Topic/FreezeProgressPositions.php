<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/** Ordered progress history with independent snapshots of changed positions. */
final readonly class FreezeProgressPositions
{
    /** A position update copies at most one short page for each four bits of its ordinal. */
    private const int SLOT_BITS = 4;
    private const int SLOT_MASK = (1 << self::SLOT_BITS) - 1;

    /** @param list<FreezeProgressSeen> $positions Prepared wire or local history */
    public static function fromPrepared(array $positions): self
    {
        return new self(new FreezeProgressPositionPage($positions), null, 0, count($positions));
    }

    /**
     * @param FreezeProgressPositionPage $original Prepared complete history
     * @param ?FreezeProgressPositionPage $changes Changes to individual slots since that history
     * @param int $shift Bits below the top branch of the changes
     * @param int $count Number of positions pinned by this version
     */
    private function __construct(
        private FreezeProgressPositionPage $original,
        private ?FreezeProgressPositionPage $changes,
        private int $shift,
        private int $count,
    ) {
    }

    /** @param Closure(Generator<int, ?int>): void $owner Budget owner of the pinned wire history */
    public function deferRelease(Closure $owner): void
    {
        FreezePayloadRetirement::bind($this->original, $owner);
    }

    /** @return Generator<int, FreezeProgressSeen> Positions in their original wire order */
    public function entries(): Generator
    {
        for ($index = 0; $index < $this->count; ++$index) {
            $page = ($index >> $this->shift) <= self::SLOT_MASK ? $this->changes : null;
            for ($shift = $this->shift; $page instanceof FreezeProgressPositionPage; $shift -= self::SLOT_BITS) {
                $page = $page->positions[self::slot($index, $shift)] ?? null;
            }
            yield $index => $page ?? $this->original->positions[$index];
        }
    }

    /**
     * @param ?int $index Position of this source run, or null when first observed
     * @param FreezeProgressSeen $position New accepted sequence
     * @param Closure(Generator<int, ?int>): void $retire Budget owner for each changed page
     * @return Generator<int, int, mixed, self> Paid position replacement followed by the new history
     */
    public function withPosition(?int $index, FreezeProgressSeen $position, Closure $retire): Generator
    {
        $offset = $index ?? $this->count;
        $shift = $this->shift;
        $root = $this->changes;
        while (($offset >> $shift) > self::SLOT_MASK) {
            yield 0;
            $shift += self::SLOT_BITS;
            if ($root !== null) {
                $root = new FreezeProgressPositionPage([$root], $retire);
            }
        }
        $changed = yield from self::write($root, $offset, $shift, $position, $retire);

        return new self($this->original, $changed, $shift, $this->count + (int) ($index === null));
    }

    /**
     * @param ?FreezeProgressPositionPage $page Original branch
     * @param int $index Position to write
     * @param int $shift Bits below the current branch
     * @param FreezeProgressSeen $position New value to write
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared branches
     * @return Generator<int, int, mixed, FreezeProgressPositionPage> Copied path in the unchanged wire order
     */
    private static function write(
        ?FreezeProgressPositionPage $page, int $index, int $shift, FreezeProgressSeen $position, Closure $retire,
    ): Generator {
        yield 0;
        $slots = $page?->positions ?? [];
        $slot = self::slot($index, $shift);
        if ($shift > 0) {
            $position = yield from self::write($slots[$slot] ?? null, $index, $shift - self::SLOT_BITS, $position, $retire);
            yield 0;
        }
        $slots[$slot] = $position;

        return new FreezeProgressPositionPage($slots, $retire);
    }

    /**
     * @param int $index Position in the publication
     * @param int $shift Bits below the current branch
     * @return int Offset in the branch
     */
    private static function slot(int $index, int $shift): int
    {
        return ($index >> $shift) & self::SLOT_MASK;
    }
}
