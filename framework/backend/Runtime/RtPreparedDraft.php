<?php

declare(strict_types=1);

namespace Hilos\Runtime;

use Closure;
use Hilos\Runtime\Row\RtRowChanges;
use Hilos\Runtime\State\Item\RtState;

/** Unpublished RT update and sync diff prepared against one exact live row version. */
final readonly class RtPreparedDraft
{
    /**
     * @internal Produced by the actions of the row that will publish it.
     * @param RtState $owner Exact live row
     * @param RtState $draft Candidate values for the same row
     * @param RtMutation $mutation Prepared ordinary FIFO operation
     * @param RtRowChanges $changes Prepared sync diff and previous values
     * @param Closure(): bool $hasBasis Whether the live values and sync baseline still match
     */
    public function __construct(
        public RtState $owner,
        public RtState $draft,
        public RtMutation $mutation,
        public RtRowChanges $changes,
        private Closure $hasBasis,
    ) {
    }

    /** @return bool Whether publication can still use the prepared comparisons */
    public function isCurrent(): bool
    {
        return ($this->hasBasis)();
    }
}
