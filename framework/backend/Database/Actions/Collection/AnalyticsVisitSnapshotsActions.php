<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitBuildResult;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use Hilos\Database\Object\Collection\AnalyticsVisitSnapshots as ObjectAnalyticsVisitSnapshots;
use Hilos\Database\Object\Item\AnalyticsVisitSnapshot as ObjectAnalyticsVisitSnapshot;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots as DbCollectionAnalyticsVisitSnapshots;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\HilosException;

/**
 * @extends DbActions<AnalyticsVisitSnapshot, ObjectAnalyticsVisitSnapshots>
 * @property-read DbCollectionAnalyticsVisitSnapshots $collection
 * @property-read ObjectAnalyticsVisitSnapshots $objectCollection
 */
class AnalyticsVisitSnapshotsActions extends DbActions
{
    use InsertsVisitRows;

    /**
     * Store the expected trace count with each undecided version. The publisher stages its children in the same transaction.
     *
     * @param int $generation Generation under construction
     * @param AnalyticsVisitBuildResult $group One calculated replacement
     * @param array<int, int> $cubeSliceCounts Row counts by prepared session id, including zero for an empty projection
     * @return array<int, int> Version ids by surviving browser session
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function stage(int $generation, AnalyticsVisitBuildResult $group, array $cubeSliceCounts = []): array
    {
        return $this->insertVisitRows($this->versions($generation, $group, $cubeSliceCounts), EntityAnalyticsVisitSnapshot::browser_session_id);
    }

    /**
     * @param int $generation Generation being published under the head lock
     * @param int $cutoffId Last accepted mark of the whole generation
     * @param bool $prepared Whether the publisher verified every visible version and its stored interval count
     * @throws HilosException When the grant, insert or announcement fails
     */
    public function markWhole(int $generation, int $cutoffId, bool $prepared = false): void
    {
        $this->ensureCanCreate();
        $class = $this->objectCollection::OBJECT_CLASS;
        $marker = $class::create();
        $marker->fromGeneration = $generation;
        $marker->observedInputId = $cutoffId;
        $marker->incomplete = false;
        $marker->undecided = false;
        $marker->needsLiveness = false;
        $marker->hasProvisional = false;
        $marker->cubeSliceCount = $prepared ? 0 : null;
        $marker->sync();
        $this->addObjectToCollection($marker);
    }

    /**
     * @param int $generation Generation under construction
     * @param AnalyticsVisitBuildResult $group One calculated replacement
     * @param array<int, int> $cubeSliceCounts Prepared counts by session id
     * @return Generator<int, ObjectAnalyticsVisitSnapshot> Version drafts including empty histories
     * @throws HilosException When the collection or draft cannot be bound
     */
    private function versions(int $generation, AnalyticsVisitBuildResult $group, array $cubeSliceCounts): Generator
    {
        $class = $this->objectCollection::OBJECT_CLASS;
        foreach ($group->histories as $history) {
            $version = $class::create();
            $version->browserSessionId = $history->browserSessionId;
            $version->fromGeneration = $generation;
            $version->observedInputId = $group->observedInputId;
            $version->incomplete = $history->incomplete;
            $version->undecided = $history->undecided;
            $version->userTraceCount = $history->userTraceCount();
            $version->needsLiveness = $history->needsLiveness;
            $version->hasProvisional = $history->hasProvisional;
            $version->cubeSliceCount = $cubeSliceCounts[$history->browserSessionId] ?? null;
            yield $version;
        }
    }
}
