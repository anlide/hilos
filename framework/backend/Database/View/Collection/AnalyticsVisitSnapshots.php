<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Generator;
use Hilos\Database\Actions\Collection\AnalyticsVisitSnapshotsActions;
use Hilos\Database\Object\Collection\AnalyticsVisitSnapshots as ObjectAnalyticsVisitSnapshots;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\HilosException;

/**
 * Array access uses the persisted primary id.
 *
 * @extends DbCollection<AnalyticsVisitSnapshot, ObjectAnalyticsVisitSnapshots>
 * @method ObjectAnalyticsVisitSnapshots|null getObjectCollection()
 * @method AnalyticsVisitSnapshot|null first()
 * @method AnalyticsVisitSnapshot|null last()
 * @method AnalyticsVisitSnapshot offsetGet(mixed $offset)
 * @property-read AnalyticsVisitSnapshotsActions $actions Storage writes
 */
class AnalyticsVisitSnapshots extends DbCollection
{
    public const string DB_ITEM_CLASS = AnalyticsVisitSnapshot::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectAnalyticsVisitSnapshots::class;
    public const int PAGE_ROWS = ObjectAnalyticsVisitSnapshots::PAGE_ROWS;

    /**
     * Read in the same snapshot as the head. Ordinary visits remain available with a null cube slice count.
     * An ordinary build or failure can leave a usable publication.
     *
     * @param AnalyticsVisitHead $head Head in the selected database snapshot
     * @return ?AnalyticsVisitSnapshot Whole marker on the current basis, including an accepted cutoff of zero
     * @throws HilosException When the read fails or markers are ambiguous
     */
    public function publishedMarker(AnalyticsVisitHead $head): ?AnalyticsVisitSnapshot
    {
        if ($head->publishedGeneration === null || $head->publishedAttempt !== $head->attempt || $head->throughInputId === null) {
            return null;
        }
        $marker = $this->marker($head->publishedGeneration);
        if ($marker === null || $marker->observedInputId !== $head->throughInputId
            || ($marker->untilGeneration !== null && $marker->untilGeneration <= $head->publishedGeneration)
            || $marker->incomplete || $marker->undecided || $marker->needsLiveness || $marker->hasProvisional) {
            return null;
        }
        return $marker;
    }

    /**
     * @param int $generation Exact generation
     * @return ?AnalyticsVisitSnapshot Marker for closing or checking uniqueness, irrespective of basis
     * @throws HilosException When the read fails or markers are ambiguous
     */
    public function marker(int $generation): ?AnalyticsVisitSnapshot
    {
        $marker = $this->objectCollection->marker($generation);
        return $marker === null ? null : $this->createDbItem($marker);
    }

    /**
     * @param int $generation Generation under construction
     * @param int $afterSessionId Last session checked, zero for the first page
     * @return list<int> One page of staged session ids
     * @throws HilosException When the page cannot be read
     */
    public function stagedSessions(int $generation, int $afterSessionId): array
    {
        return $this->objectCollection->stagedSessions($generation, $afterSessionId);
    }

    /**
     * @param int $generation Last accepted generation
     * @param bool $retired Select obsolete versions instead of abandoned ones
     * @return Generator<int, AnalyticsVisitSnapshot> One page of invisible versions
     * @throws HilosException When the page cannot be read
     */
    public function discardedPage(int $generation, bool $retired): Generator
    {
        foreach ($this->objectCollection->discardedPage($generation, $retired) as $object) {
            yield $this->createDbItem($object);
        }
    }

    /**
     * @param int $generation Last accepted generation
     * @return Generator<int, AnalyticsVisitSnapshot> One page of versions to reopen
     * @throws HilosException When the page cannot be read
     */
    public function interruptedPage(int $generation): Generator
    {
        foreach ($this->objectCollection->interruptedPage($generation) as $object) {
            yield $this->createDbItem($object);
        }
    }

    /**
     * @param int $browserSessionId Source browser session
     * @param int $generation Selected generation
     * @return ?AnalyticsVisitSnapshot Its visible version, or null before the first or after retirement
     * @throws HilosException When versions overlap or the read fails
     */
    public function forSession(int $browserSessionId, int $generation): ?AnalyticsVisitSnapshot
    {
        $version = $this->objectCollection->forSession($browserSessionId, $generation);
        return $version === null ? null : $this->createDbItem($version);
    }

    /**
     * @param int $generation Published generation
     * @param int ...$sessions One page of browser session ids
     * @return Generator<int, int> Sessions linked by a number held in that publication
     * @throws HilosException When the selection or binding fails
     */
    public function sharingHolds(int $generation, int ...$sessions): Generator
    {
        yield from $this->objectCollection->sharingHolds($generation, ...$sessions);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $afterSnapshotId Last version id of the preceding page, zero to start
     * @return array<int, ?int> Expected actor counts by visible undecided version id in ascending order, null for an uncollected set
     * @throws HilosException When the selection fails
     */
    public function undecidedTraceCountPage(int $generation, int $afterSnapshotId): array
    {
        return $this->objectCollection->undecidedTraceCountPage($generation, $afterSnapshotId);
    }

    /**
     * @param int $generation Selected generation
     * @param int $afterSessionId Last browser session of the preceding page, zero to start
     * @param bool $all Include all sessions on a full rebuild
     * @param bool $includeProvisional Revisit provisional ends when coverage advances
     * @param bool $uncollectedOnly Select just disputed versions missing an actor count
     * @return Generator<int, AnalyticsVisitSnapshot> One page in session order, excluding the publication marker
     * @throws HilosException When the selection or binding fails
     */
    public function rebuildPage(
        int $generation, int $afterSessionId, bool $all, bool $includeProvisional, bool $uncollectedOnly = false,
    ): Generator {
        foreach ($this->objectCollection->rebuildPage($generation, $afterSessionId, $all, $includeProvisional, $uncollectedOnly) as $object) {
            yield $this->createDbItem($object);
        }
    }
}
