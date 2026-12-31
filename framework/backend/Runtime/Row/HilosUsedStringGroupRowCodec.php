<?php

declare(strict_types=1);

namespace Hilos\Runtime\Row;

use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\RtRowCodec;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Runtime\State\Item\RtState;
use LogicException;

/** Snapshot transfer of the immutable key of a used translation group. */
final class HilosUsedStringGroupRowCodec implements RtRowCodec
{
    /**
     * @param RtState $state First-use record
     * @param RtRowWriter $out Unpublished output
     * @return Generator<int, RtWork, int, void> Frozen row export
     * @throws InvalidFormatException When the stored value is malformed
     * @throws LogicException When the row type differs or a lease or writer has closed
     */
    public function export(RtState $state, RtRowWriter $out): Generator
    {
        if (!$state instanceof HilosUsedStringGroup) {
            throw new LogicException('HilosUsedStringGroup codec needs a HilosUsedStringGroup row');
        }
        yield from $state->exportValues($out);
    }

    /**
     * @param RtRowReader $in Full segmented row
     * @return Generator<int, RtWork, int, HilosUsedStringGroup> Validated candidate
     * @throws InvalidFormatException When the group key is missing or mistyped
     * @throws LogicException When a segmented lease or writer has closed
     */
    public function restore(RtRowReader $in): Generator
    {
        return yield from HilosUsedStringGroup::fromValues($in);
    }

    /**
     * @param RtState $draft Unpublished first-use record
     * @param RtRowReader $diff Segmented diff
     * @return Generator<int, RtWork, int, void> Preserves the original group key
     * @throws LogicException When the draft belongs to another row type
     */
    public function patch(RtState $draft, RtRowReader $diff): Generator
    {
        if (!$draft instanceof HilosUsedStringGroup) {
            throw new LogicException('HilosUsedStringGroup codec needs a HilosUsedStringGroup draft');
        }
        yield from $draft->patchValues($diff);
    }
}
