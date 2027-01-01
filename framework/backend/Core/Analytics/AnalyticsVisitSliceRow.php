<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\View\Item\AnalyticsVisitSlice as StoredVisitSlice;

/** @internal A contribution is identified by the snapshot id and the slice's local sequence. */
final readonly class AnalyticsVisitSliceRow
{
    public int $snapshotId;
    public AnalyticsVisitSlice $slice;

    /**
     * Keep the original validity start. A null upper edge means the state still applies at the cutoff.
     *
     * @param StoredVisitSlice $stored Interval selected in the publication snapshot
     * @param int $asOfTs Inclusive cutoff in Unix milliseconds
     */
    public function __construct(StoredVisitSlice $stored, int $asOfTs)
    {
        $this->snapshotId = $stored->snapshotId;
        $this->slice = new AnalyticsVisitSlice(
            $stored->visitSeq,
            $stored->startedTs,
            $stored->validFromTs,
            $stored->validUntilTs > $asOfTs ? null : $stored->validUntilTs,
            $stored->participantGroup,
            $stored->endKind,
            $stored->endedTs,
            $stored->lastPresentTs,
            $stored->endedByTs > $asOfTs ? null : $stored->endedByTs,
            $stored->incomplete,
        );
    }
}
