<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Database\Object\Collection\AnalyticsVisitSlices as ObjectAnalyticsVisitSlices;
use Hilos\Database\View\Collection\AnalyticsVisitSlices as DbCollectionAnalyticsVisitSlices;
use Hilos\Database\View\Item\AnalyticsVisitSlice;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitSlice, ObjectAnalyticsVisitSlices>
 * @property-read DbCollectionAnalyticsVisitSlices $collection
 * @property-read ObjectAnalyticsVisitSlices $objectCollection
 */
class AnalyticsVisitSlicesActions extends DbActions
{
    /**
     * Insert one interval in the transaction staging its session version.
     *
     * @param int $snapshotId Session version id
     * @param int $visitSeq Sequence local to the version
     * @param int $startedTs Original visit start in Unix milliseconds
     * @param int $validFromTs Inclusive start of validity
     * @param ?int $validUntilTs Exclusive end of validity, null for the tail
     * @param 'unknown'|'guest'|'signed_in' $participantGroup Participant classification
     * @param 'open'|'closed'|'uncertain'|'undecided' $endKind End known during this interval
     * @param ?int $endedTs Definite end when known
     * @param ?int $lastPresentTs Last proven presence when known
     * @param ?int $endedByTs Upper bound on an uncertain end
     * @param bool $incomplete Whether the evidence is incomplete
     * @return AnalyticsVisitSlice Persisted interval
     * @throws HilosException When ownership, persistence or announcement fails
     */
    public function create(
        int $snapshotId,
        int $visitSeq,
        int $startedTs,
        int $validFromTs,
        ?int $validUntilTs,
        string $participantGroup,
        string $endKind,
        ?int $endedTs,
        ?int $lastPresentTs,
        ?int $endedByTs,
        bool $incomplete,
    ): AnalyticsVisitSlice {
        $this->ensureCanCreateInSet((string)$snapshotId);
        $class = $this->objectCollection::OBJECT_CLASS;
        $slice = $class::create();
        $slice->snapshotId = $snapshotId;
        $slice->visitSeq = $visitSeq;
        $slice->startedTs = $startedTs;
        $slice->validFromTs = $validFromTs;
        $slice->validUntilTs = $validUntilTs;
        $slice->participantGroup = $participantGroup;
        $slice->endKind = $endKind;
        $slice->endedTs = $endedTs;
        $slice->lastPresentTs = $lastPresentTs;
        $slice->endedByTs = $endedByTs;
        $slice->incomplete = $incomplete;
        $slice->sync();
        $this->addObjectToCollection($slice);
        return $this->createDbItemFromObject($slice);
    }
}
