<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Closure;
use Generator;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * Reads a single accepted publication and the requested projection.
 *
 * @internal
 */
final class AnalyticsVisitPublicationReader
{
    /** Largest portion of registered losses one call returns. */
    public const int LOSS_PAGE_ROWS = 500;

    private const string CANNOT_READ_VISIT = 'Cannot read analytics visit';

    /**
     * @param ?int $browserSessionId One history by its own id, null for the whole publication
     * @return AnalyticsVisitPublication Fresh answer with no cursor into a previous generation
     * @throws Throwable When the snapshot or a selection fails
     */
    public function read(?int $browserSessionId = null): AnalyticsVisitPublication
    {
        return $this->inSnapshot(
            function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use ($browserSessionId): AnalyticsVisitPublication {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, $browserSessionId)) {
                    return AnalyticsVisitPublication::withheld($head, blocked: true);
                }

                $snapshots = [];
                $records = [];
                $events = [];
                $anchors = [];
                foreach ($this->versions($marker->fromGeneration, $browserSessionId) as $version) {
                    $sessionId = $version->browserSessionId;
                    $snapshots[$sessionId] = $version;
                    $records[$sessionId] = [];
                    foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
                        $records[$sessionId][] = $record;
                        $events[$record->id] = iterator_to_array(Hilos::$db->analyticsVisitEvents->forRecord($record->id), false);
                        $anchors[$record->id] = iterator_to_array(Hilos::$db->analyticsVisitAnchors->forRecord($record->id), false);
                    }
                }

                return AnalyticsVisitPublication::ready($head, $snapshots, $records, $events, $anchors);
            },
            AnalyticsVisitPublication::withheld(...),
        );
    }

    /**
     * SCAFFOLD: HIL-2847 will consume these states after checking input coverage separately.
     * Start again without a position after a change of publication, mode or bounds.
     *
     * @param int $attempt Expected calculation attempt
     * @param int $publishedGeneration Expected published generation
     * @param int $asOfTs Inclusive right edge in Unix milliseconds
     * @param ?int $fromTs Inclusive left edge for an interval, null for the state at the right edge
     * @param int $limit Page size from one through 500
     * @param ?AnalyticsVisitSlicePosition $after Continuation returned for this selection
     * @return AnalyticsVisitSlicePage Ready portion, waiting for first publication, unavailable selection or failed read
     * @throws Throwable When a failure outside database access or publication validation escapes the snapshot
     */
    public function readSlices(
        int $attempt,
        int $publishedGeneration,
        int $asOfTs,
        ?int $fromTs = null,
        int $limit = AnalyticsVisitSnapshots::PAGE_ROWS,
        ?AnalyticsVisitSlicePosition $after = null,
    ): AnalyticsVisitSlicePage {
        if ($limit < 1 || $limit > AnalyticsVisitSnapshots::PAGE_ROWS || ($fromTs !== null && $fromTs > $asOfTs)
            || ($after !== null && !$after->matches($attempt, $publishedGeneration, $asOfTs, $fromTs))) {
            return new AnalyticsVisitSlicePage(AnalyticsVisitPublication::UNAVAILABLE);
        }

        try {
            return $this->inSnapshot(
                static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                    $attempt, $publishedGeneration, $asOfTs, $fromTs, $limit, $after,
                ): AnalyticsVisitSlicePage {
                    if ($head->attempt !== $attempt || $marker->fromGeneration !== $publishedGeneration
                        || $marker->cubeSliceCount !== 0 || AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
                        return new AnalyticsVisitSlicePage(AnalyticsVisitPublication::UNAVAILABLE);
                    }

                    $slices = Hilos::$db->analyticsVisitSlices;
                    if (!$slices->hasCompleteVersions($publishedGeneration)) {
                        return new AnalyticsVisitSlicePage(AnalyticsVisitPublication::UNAVAILABLE);
                    }

                    $rows = [];
                    $next = null;
                    $last = null;
                    foreach ($slices->publishedPage($publishedGeneration, $asOfTs, $fromTs, $limit, $after) as $stored) {
                        if (count($rows) === $limit) {
                            $next = new AnalyticsVisitSlicePosition(
                                $attempt, $publishedGeneration, $asOfTs, $fromTs, $last->validFromTs, $last->id,
                            );
                            break;
                        }
                        $rows[] = new AnalyticsVisitSliceRow($stored, $asOfTs);
                        $last = $stored;
                    }
                    // A continuation was issued only after observing another matching row.
                    if ($after !== null && $rows === []) {
                        return new AnalyticsVisitSlicePage(AnalyticsVisitPublication::UNAVAILABLE);
                    }

                    return new AnalyticsVisitSlicePage(
                        AnalyticsVisitPublication::READY, $head->attempt, $marker->fromGeneration,
                        $marker->observedInputId, $head->coveredThroughTs, $head->throughLossId, $next, ...$rows,
                    );
                },
                static fn (?AnalyticsVisitHead $head): AnalyticsVisitSlicePage =>
                    new AnalyticsVisitSlicePage(AnalyticsVisitPublication::withheld($head)->state),
            );
        } catch (DatabaseException | ValidationException) {
            return new AnalyticsVisitSlicePage(AnalyticsVisitPublication::FAILED);
        }
    }

    /**
     * SCAFFOLD: HIL-2847 will compare the two sides before it reads the states of a publication.
     * Reads the proof and the input as they are now beside what one whole publication accounts for.
     * The agent that calls it declares `hilosClusterNodes` in its READS_RT.
     *
     * @param int $atMs Moment to measure the lag of every node from, in milliseconds
     * @return AnalyticsVisitProgress Both sides from one snapshot, or a failed read without either
     * @throws Throwable When a failure outside database access or publication validation escapes the snapshot
     */
    public function readProgress(int $atMs): AnalyticsVisitProgress
    {
        try {
            return $this->inSnapshot(
                static fn (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker): AnalyticsVisitProgress =>
                    self::compareProgress($head, $marker, $atMs),
                static fn (?AnalyticsVisitHead $head): AnalyticsVisitProgress => self::compareProgress($head, null, $atMs),
            );
        } catch (DatabaseException | ValidationException) {
            return new AnalyticsVisitProgress(AnalyticsVisitPublication::FAILED);
        }
    }

    /**
     * SCAFFOLD: HIL-2847 will mark the periods these losses touch as incomplete.
     * Start again from zero after a change of publication or bounds. A transfer still to be taken in hides no loss.
     *
     * @param int $attempt Expected calculation attempt
     * @param int $publishedGeneration Expected published generation
     * @param int $fromTs Inclusive left edge in Unix milliseconds
     * @param int $asOfTs Inclusive right edge in Unix milliseconds
     * @param int $limit Page size from one through {@see self::LOSS_PAGE_ROWS}
     * @param int $afterId Continuation returned for this selection, zero to start
     * @return AnalyticsVisitLossPage Ready portion, waiting for first publication, unavailable selection or failed read
     * @throws Throwable When a failure outside database access or publication validation escapes the snapshot
     */
    public function readLosses(
        int $attempt, int $publishedGeneration, int $fromTs, int $asOfTs, int $limit = self::LOSS_PAGE_ROWS, int $afterId = 0,
    ): AnalyticsVisitLossPage {
        if ($limit < 1 || $limit > self::LOSS_PAGE_ROWS || $fromTs > $asOfTs || $afterId < 0) {
            return new AnalyticsVisitLossPage(AnalyticsVisitPublication::UNAVAILABLE);
        }

        try {
            return $this->inSnapshot(
                static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                    $attempt, $publishedGeneration, $fromTs, $asOfTs, $limit, $afterId,
                ): AnalyticsVisitLossPage {
                    if ($head->attempt !== $attempt || $marker->fromGeneration !== $publishedGeneration || $head->throughLossId === null) {
                        return new AnalyticsVisitLossPage(AnalyticsVisitPublication::UNAVAILABLE);
                    }

                    // The loss table is a raw source: no collection is mounted over it. One row more tells whether to go on.
                    $rows = Database::sql(
                        'SELECT `id`, `node_id`, `reason`, `event_count`, `from_ts`, `to_ts` FROM `hilos_analytics_loss`
                         WHERE `id` > ? AND `id` <= ? AND `from_ts` <= ? AND `to_ts` >= ? ORDER BY `id` LIMIT ' . ($limit + 1),
                        [$afterId, $head->throughLossId, $asOfTs, $fromTs],
                        index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                    )->rows();
                    $losses = [];
                    foreach (array_slice($rows, 0, $limit) as $row) {
                        $losses[] = new AnalyticsVisitLoss(
                            (int)$row['id'], $row['node_id'], $row['reason'], (int)$row['event_count'], (int)$row['from_ts'], (int)$row['to_ts'],
                        );
                    }

                    return new AnalyticsVisitLossPage(
                        AnalyticsVisitPublication::READY, $head->attempt, $marker->fromGeneration,
                        $marker->observedInputId, $head->coveredThroughTs, $head->throughLossId,
                        count($rows) > $limit ? $losses[$limit - 1]->id : null, ...$losses,
                    );
                },
                static fn (?AnalyticsVisitHead $head): AnalyticsVisitLossPage =>
                    new AnalyticsVisitLossPage(AnalyticsVisitPublication::withheld($head)->state),
            );
        } catch (DatabaseException | ValidationException) {
            return new AnalyticsVisitLossPage(AnalyticsVisitPublication::FAILED);
        }
    }

    /**
     * @param int $visitNo Number to resolve independently of any period
     * @param Closure(int): ?array{browser: ?string} $readBrowser Session projection, null for a missing session
     * @return AnalyticsVisitDetail Publication state and any readable card
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readVisit(int $visitNo, Closure $readBrowser): AnalyticsVisitDetail
    {
        return $this->inSnapshot(
            static fn (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker): AnalyticsVisitDetail =>
                self::resolveVisit($head, $marker, $visitNo, $readBrowser)[0],
            static fn (?AnalyticsVisitHead $head): AnalyticsVisitDetail => new AnalyticsVisitDetail(AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * @param int $browserSessionId Source browser session
     * @param Closure(AnalyticsVisitPublication, ?int): AnalyticsActionVisitSnapshot $project
     *     Reads the raw window with the selected session version, if available
     * @return AnalyticsActionVisitSnapshot Raw actions and any proven numbers from one snapshot
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readSessionActions(int $browserSessionId, Closure $project): AnalyticsActionVisitSnapshot
    {
        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                $browserSessionId, $project,
            ): AnalyticsActionVisitSnapshot {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, $browserSessionId)) {
                    return $project(AnalyticsVisitPublication::withheld($head, blocked: true), null);
                }

                $version = Hilos::$db->analyticsVisitSnapshots->forSession($browserSessionId, $marker->fromGeneration);
                return $project(
                    AnalyticsVisitPublication::forPeriods($head, $version?->incomplete ?? false, $version?->undecided ?? false),
                    $version?->id,
                );
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsActionVisitSnapshot =>
                $project(AnalyticsVisitPublication::withheld($head), null),
        );
    }

    /**
     * Proves all expected actions in one published visit from a single PRIMARY snapshot.
     *
     * @param AnalyticsVisitCommandData $probe Expected actions and generation threshold
     * @return AnalyticsVisitProbeResult Proven visit coordinates or waiting state
     * @throws Throwable When the analytics context is absent, the publication failed, or reading fails
     */
    public function readVisitProbe(AnalyticsVisitCommandData $probe): AnalyticsVisitProbeResult
    {
        if (Hilos::$db === null || !Hilos::hasFeature(HilosFeature::ANALYTICS)) {
            throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
        }

        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use ($probe): AnalyticsVisitProbeResult {
                $result = self::projectVisitProbe($probe, $marker);
                if ($result !== null) {
                    return $result;
                }
                if ($head->phase === AnalyticsVisitPublisher::FAILED) {
                    throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
                }

                return AnalyticsVisitProbeResult::waiting();
            },
            static function (?AnalyticsVisitHead $head): AnalyticsVisitProbeResult {
                if ($head?->phase === AnalyticsVisitPublisher::FAILED) {
                    throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
                }

                return AnalyticsVisitProbeResult::waiting();
            },
        );
    }

    /**
     * @param int $visitNo Number to resolve independently of any period
     * @param AnalyticsWindowOrder $order Canonical order within the visit
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param Closure(int): ?array{browser: ?string} $readBrowser Session projection, null for a missing session
     * @return AnalyticsVisitEventSnapshot Card and window of events from the same publication
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readVisitEvents(
        int $visitNo,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        Closure $readBrowser,
    ): AnalyticsVisitEventSnapshot {
        if ($anchor !== null && $pageIndex !== null) {
            throw new InvalidArgumentException('Analytics numbered page requires an edge');
        }
        if ($anchor !== null && $order !== AnalyticsWindowOrder::NUMBER && $anchor->moment === null) {
            throw new InvalidArgumentException('Analytics time anchor requires a source moment');
        }

        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                $visitNo, $order, $anchor, $direction, $limit, $pageIndex, $readBrowser,
            ): AnalyticsVisitEventSnapshot {
                [$detail, $recordId] = self::resolveVisit($head, $marker, $visitNo, $readBrowser);
                if ($recordId === null) {
                    return new AnalyticsVisitEventSnapshot($detail->publication);
                }

                $events = Hilos::$db->analyticsVisitEvents;
                $total = $events->eventCount($recordId);
                $take = $limit;
                $skip = 0;
                if ($pageIndex !== null) {
                    if (!$total->totalExact) {
                        return new AnalyticsVisitEventSnapshot($detail->publication, $detail->visit, total: $total);
                    }
                    $pageIndex = max(0, $pageIndex);
                    $page = $pageIndex <= intdiv($total->totalCount, $limit)
                        ? TableWindowPlan::numberedSlice($pageIndex, $limit, $total->totalCount, true) : null;
                    if ($page === null) {
                        return new AnalyticsVisitEventSnapshot(
                            $detail->publication, $detail->visit, total: $total, rowsBefore: $total->totalCount,
                        );
                    }
                    ['direction' => $direction, 'take' => $take, 'skip' => $skip] = $page;
                }

                $window = iterator_to_array($events->eventWindow($recordId, $order, $anchor, $direction, $take, $skip), false);
                $rowsBefore = null;
                if ($total->totalExact) {
                    $rowsBefore = match (true) {
                        $pageIndex !== null => $pageIndex * $limit,
                        $anchor === null && $direction === TableAnchorDirection::After => 0,
                        $window === [] => $direction === TableAnchorDirection::Before ? 0 : $total->totalCount,
                        default => $events->eventRowsBefore(
                            $recordId, $order, new AnalyticsWindowAnchor($window[0]->createdTs, $window[0]->position),
                        ),
                    };
                }
                return new AnalyticsVisitEventSnapshot($detail->publication, $detail->visit, $window, $total, $rowsBefore);
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsVisitEventSnapshot =>
                new AnalyticsVisitEventSnapshot(AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * @param AnalyticsPeriodFilter $filter Reader's calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical order within the selected period
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @param Closure(list<int>): array<int, ?string> $readBrowsers Labels keyed by existing session ids
     * @return AnalyticsVisitListSnapshot Publication state, bounded period totals and a window of proven visits
     * @throws ValidationException When the context starts after the cutoff
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readPeriods(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
        Closure $readBrowsers,
    ): AnalyticsVisitListSnapshot {
        self::validatePeriodWindow($filter, $order, $anchor, $pageIndex, $asOfTs);
        if (!$filter->hasContext()) {
            return new AnalyticsVisitListSnapshot($filter, $asOfTs);
        }

        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                $filter, $order, $anchor, $direction, $limit, $pageIndex, $asOfTs, $readBrowsers,
            ): AnalyticsVisitListSnapshot {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
                    return new AnalyticsVisitListSnapshot($filter, $asOfTs, AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                $records = Hilos::$db->analyticsVisitRecords;
                $generation = $marker->fromGeneration;
                $coverage = $head->coveredThroughTs;
                [$incomplete, $undecided] = $records->publicationFlags($generation);
                $counts = new AnalyticsVisitPeriodCounts(null, null, null, null);
                if (!$undecided) {
                    $count = static fn (?int $startTs): ?AnalyticsVisitCount => $records->periodCount($generation, $startTs, $asOfTs, $coverage);
                    $counts = new AnalyticsVisitPeriodCounts(
                        $count($filter->hourStartTs),
                        $count($filter->dayStartTs),
                        $count($filter->weekStartTs),
                        $count(null),
                    );
                    $incomplete = $incomplete || $counts->thisHour === null || $counts->today === null || $counts->thisWeek === null;
                }

                $publication = AnalyticsVisitPublication::forPeriods($head, $incomplete, $undecided);
                $total = match ($filter->period) {
                    AnalyticsPeriodFilter::THIS_HOUR => $counts->thisHour,
                    AnalyticsPeriodFilter::TODAY => $counts->today,
                    AnalyticsPeriodFilter::THIS_WEEK => $counts->thisWeek,
                    default => $counts->anyTime,
                };
                $take = $limit;
                $skip = 0;
                if ($pageIndex !== null) {
                    if ($total?->totalExact !== true) {
                        return new AnalyticsVisitListSnapshot($filter, $asOfTs, $publication, counts: $counts, total: $total);
                    }
                    $pageIndex = max(0, $pageIndex);
                    $page = $pageIndex <= intdiv($total->totalCount, $limit)
                        ? TableWindowPlan::numberedSlice($pageIndex, $limit, $total->totalCount, true) : null;
                    if ($page === null) {
                        return new AnalyticsVisitListSnapshot(
                            $filter, $asOfTs, $publication, counts: $counts, total: $total, rowsBefore: $total->totalCount,
                        );
                    }
                    ['direction' => $direction, 'take' => $take, 'skip' => $skip] = $page;
                }

                $startTs = $filter->startTs();
                $visits = self::visitRows($records->periodWindow(
                    $generation, $startTs, $asOfTs, $coverage, $order, $anchor, $direction, $take, $skip,
                ), $readBrowsers);
                if ($visits === null) {
                    return new AnalyticsVisitListSnapshot($filter, $asOfTs, AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                $rowsBefore = null;
                if ($total?->totalExact === true) {
                    $rowsBefore = match (true) {
                        $pageIndex !== null => $pageIndex * $limit,
                        $anchor === null && $direction === TableAnchorDirection::After => 0,
                        $visits === [] => $direction === TableAnchorDirection::Before ? 0 : $total->totalCount,
                        default => $records->periodRowsBefore(
                            $generation, $startTs, $asOfTs, $coverage, $order,
                            new AnalyticsWindowAnchor($visits[0]->lastPresentTs, $visits[0]->visitNo),
                        ),
                    };
                }
                return new AnalyticsVisitListSnapshot($filter, $asOfTs, $publication, $visits, $counts, $total, $rowsBefore);
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsVisitListSnapshot =>
                new AnalyticsVisitListSnapshot($filter, $asOfTs, AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * @param AnalyticsPeriodFilter $filter Reader's calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical order within the selected period
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @return AnalyticsVisitPeopleSnapshot People and totals withheld together if any published actor set is incomplete
     * @throws ValidationException When the context starts after the cutoff
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readPeoplePeriods(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
    ): AnalyticsVisitPeopleSnapshot {
        self::validatePeriodWindow($filter, $order, $anchor, $pageIndex, $asOfTs);
        if (!$filter->hasContext()) {
            return new AnalyticsVisitPeopleSnapshot($asOfTs);
        }

        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                $filter, $order, $anchor, $direction, $limit, $pageIndex, $asOfTs,
            ): AnalyticsVisitPeopleSnapshot {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
                    return new AnalyticsVisitPeopleSnapshot($asOfTs, AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                return self::projectPeople($head, $marker->fromGeneration, $filter, $order, $anchor, $direction, $limit, $pageIndex, $asOfTs);
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsVisitPeopleSnapshot =>
                new AnalyticsVisitPeopleSnapshot($asOfTs, AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order of visits
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param Closure(list<int>): array<int, ?string> $readBrowsers Labels keyed by existing session ids
     * @return AnalyticsPersonVisitSnapshot Proven visits and total withheld together if any published actor set is incomplete
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readPersonVisits(
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        Closure $readBrowsers,
    ): AnalyticsPersonVisitSnapshot {
        self::validateWindow($order, $anchor, $pageIndex);

        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use (
                $userId, $order, $anchor, $direction, $limit, $pageIndex, $readBrowsers,
            ): AnalyticsPersonVisitSnapshot {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
                    return new AnalyticsPersonVisitSnapshot(AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                return self::projectPersonVisits(
                    $head, $marker->fromGeneration, $userId, $order, $anchor, $direction, $limit, $pageIndex, $readBrowsers,
                );
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsPersonVisitSnapshot =>
                new AnalyticsPersonVisitSnapshot(AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * @param int $userId Account number whose visits to check
     * @return AnalyticsPersonVisitHistory Publication state and a verdict only after checking every published actor set
     * @throws Throwable When the snapshot or a selection fails
     */
    public function readPersonHistory(int $userId): AnalyticsPersonVisitHistory
    {
        return $this->inSnapshot(
            static function (AnalyticsVisitHead $head, AnalyticsVisitSnapshot $marker) use ($userId): AnalyticsPersonVisitHistory {
                if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
                    return new AnalyticsPersonVisitHistory(AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                $records = Hilos::$db->analyticsVisitRecords;
                $generation = $marker->fromGeneration;
                [$incomplete, $undecided] = $records->publicationFlags($generation);
                $people = self::undecidedPeople($generation, $undecided, $userId);
                if ($people === null) {
                    return new AnalyticsPersonVisitHistory(AnalyticsVisitPublication::withheld($head, blocked: true));
                }

                $hasVisits = $records->personVisitCount($generation, $userId)->totalCount > 0;
                if (!$hasVisits && isset($people[$userId])) {
                    $hasVisits = null;
                }

                return new AnalyticsPersonVisitHistory(AnalyticsVisitPublication::forPeriods($head, $incomplete, $undecided), $hasVisits);
            },
            static fn (?AnalyticsVisitHead $head): AnalyticsPersonVisitHistory =>
                new AnalyticsPersonVisitHistory(AnalyticsVisitPublication::withheld($head)),
        );
    }

    /**
     * A transfer beyond the publication withholds its boundaries as it withholds its rows, and is still input it has not taken in.
     *
     * @param ?AnalyticsVisitHead $head Current head, absent before installation
     * @param ?AnalyticsVisitSnapshot $marker Accepted marker in the same snapshot, null without a usable publication
     * @param int $atMs Moment to measure the lag of every node from, in milliseconds
     * @return AnalyticsVisitProgress Current proof and input beside the boundaries of the publication
     * @throws HilosException When the proof, the input or the losses cannot be read, or this process does not read the node register
     */
    private static function compareProgress(?AnalyticsVisitHead $head, ?AnalyticsVisitSnapshot $marker, int $atMs): AnalyticsVisitProgress
    {
        $journals = AnalyticsJournalProgress::capture(withLosses: true);
        $nodeLagMs = [];
        foreach ($journals->nodes as $node) {
            $nodeLagMs[$node->nodeId] = $node->lagMs($atMs);
        }
        $latestInputId = AnalyticsVisitInput::latestId();
        $latestLossId = AnalyticsVisitInput::latestLossId();
        if ($marker === null) {
            return new AnalyticsVisitProgress(
                AnalyticsVisitPublication::withheld($head)->state, $journals, $nodeLagMs, $latestInputId, $latestLossId,
            );
        }

        $hasUnaccountedInput = match (true) {
            $latestInputId > $marker->observedInputId => true,
            $head->throughLossId === null => null,
            default => $latestLossId > $head->throughLossId,
        };
        if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, null)) {
            return new AnalyticsVisitProgress(
                AnalyticsVisitPublication::UNAVAILABLE, $journals, $nodeLagMs, $latestInputId, $latestLossId, $hasUnaccountedInput,
            );
        }

        return new AnalyticsVisitProgress(
            AnalyticsVisitPublication::READY, $journals, $nodeLagMs, $latestInputId, $latestLossId, $hasUnaccountedInput,
            $head->attempt, $marker->fromGeneration, $marker->observedInputId, $head->coveredThroughTs, $head->throughLossId,
        );
    }

    /**
     * @param AnalyticsVisitHead $head Head verified in the current snapshot
     * @param int $generation Generation of the accepted marker
     * @param int $userId Confirmed actor of the visits
     * @param AnalyticsWindowOrder $order Canonical order of visits
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param Closure(list<int>): array<int, ?string> $readBrowsers Labels keyed by existing session ids
     * @return AnalyticsPersonVisitSnapshot Published visits or an unavailable answer for an incomplete actor set
     * @throws HilosException When a selection or the browser lookup fails
     */
    private static function projectPersonVisits(
        AnalyticsVisitHead $head,
        int $generation,
        int $userId,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        Closure $readBrowsers,
    ): AnalyticsPersonVisitSnapshot {
        $records = Hilos::$db->analyticsVisitRecords;
        [$incomplete, $undecided] = $records->publicationFlags($generation);
        $people = self::undecidedPeople($generation, $undecided, $userId);
        if ($people === null) {
            return new AnalyticsPersonVisitSnapshot(AnalyticsVisitPublication::withheld($head, blocked: true));
        }

        $publication = AnalyticsVisitPublication::forPeriods($head, $incomplete, $undecided);
        $total = isset($people[$userId]) ? null : $records->personVisitCount($generation, $userId);

        $take = $limit;
        $skip = 0;
        if ($pageIndex !== null) {
            if ($total?->totalExact !== true) {
                return new AnalyticsPersonVisitSnapshot($publication, total: $total);
            }
            $pageIndex = max(0, $pageIndex);
            $page = $pageIndex <= intdiv($total->totalCount, $limit)
                ? TableWindowPlan::numberedSlice($pageIndex, $limit, $total->totalCount, true) : null;
            if ($page === null) {
                return new AnalyticsPersonVisitSnapshot($publication, total: $total, rowsBefore: $total->totalCount);
            }
            ['direction' => $direction, 'take' => $take, 'skip' => $skip] = $page;
        }

        $visits = self::visitRows($records->personVisitWindow($generation, $userId, $order, $anchor, $direction, $take, $skip), $readBrowsers);
        if ($visits === null) {
            return new AnalyticsPersonVisitSnapshot(AnalyticsVisitPublication::withheld($head, blocked: true));
        }

        $rowsBefore = null;
        if ($total?->totalExact === true) {
            $rowsBefore = match (true) {
                $pageIndex !== null => $pageIndex * $limit,
                $anchor === null && $direction === TableAnchorDirection::After => 0,
                $visits === [] => $direction === TableAnchorDirection::Before ? 0 : $total->totalCount,
                default => $records->personVisitRowsBefore(
                    $generation, $userId, $order, new AnalyticsWindowAnchor($visits[0]->lastPresentTs, $visits[0]->visitNo),
                ),
            };
        }

        return new AnalyticsPersonVisitSnapshot($publication, $visits, $total, $rowsBefore);
    }

    /**
     * @param Generator<int, AnalyticsVisitRecord> $records Bounded window keyed by possibly repeated session ids
     * @param Closure(list<int>): array<int, ?string> $readBrowsers Labels keyed by existing session ids
     * @return ?list<AnalyticsSectionVisit> Canonical window, or null if a source session is missing
     * @throws HilosException When the selection or the browser lookup fails
     */
    private static function visitRows(Generator $records, Closure $readBrowsers): ?array
    {
        $window = [];
        $sessionIds = [];
        foreach ($records as $sessionId => $record) {
            $window[] = [$sessionId, $record];
            $sessionIds[$sessionId] = $sessionId;
        }
        $browsers = $readBrowsers(array_values($sessionIds));
        if (count($browsers) !== count($sessionIds)) {
            return null;
        }

        $visits = [];
        foreach ($window as [$sessionId, $record]) {
            $visits[] = AnalyticsSectionVisit::fromRecord($record, $sessionId, $browsers[$sessionId]);
        }
        return $visits;
    }

    /**
     * @param AnalyticsVisitHead $head Head verified in the current snapshot
     * @param int $generation Generation of the accepted marker
     * @param AnalyticsPeriodFilter $filter Reader's calendar context and selected period
     * @param AnalyticsWindowOrder $order Canonical order within the selected period
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param int $limit Validated maximum number of rows
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @return AnalyticsVisitPeopleSnapshot Published people or an unavailable answer for an incomplete actor set
     * @throws HilosException When a selection fails
     */
    private static function projectPeople(
        AnalyticsVisitHead $head,
        int $generation,
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        ?int $pageIndex,
        int $asOfTs,
    ): AnalyticsVisitPeopleSnapshot {
        $records = Hilos::$db->analyticsVisitRecords;
        $coverage = $head->coveredThroughTs;
        [$incomplete, $undecided] = $records->publicationFlags($generation);
        $undecidedPeople = self::undecidedPeople($generation, $undecided);
        if ($undecidedPeople === null) {
            return new AnalyticsVisitPeopleSnapshot($asOfTs, AnalyticsVisitPublication::withheld($head, blocked: true));
        }

        $selectedStart = $filter->startTs();
        $selectedAffected = [];
        $total = null;
        $totals = [];
        foreach ([$filter->hourStartTs, $filter->dayStartTs, $filter->weekStartTs, null] as $startTs) {
            $ambiguous = $startTs === null ? [] : $records->ambiguousPeriodPeople($generation, $startTs, $asOfTs, $coverage);
            $incomplete = $incomplete || $ambiguous !== [];
            $affected = $undecidedPeople + $ambiguous;
            $periodTotal = self::peopleTotal($generation, $startTs, $asOfTs, $coverage, $affected);
            $totals[] = $periodTotal;
            if ($startTs === $selectedStart) {
                $selectedAffected = $affected;
                $total = $periodTotal;
            }
        }

        $publication = AnalyticsVisitPublication::forPeriods($head, $incomplete, $undecided);
        $counts = new AnalyticsVisitPeriodCounts(...$totals);
        $take = $limit;
        $skip = 0;
        if ($pageIndex !== null) {
            if ($total?->totalExact !== true) {
                return new AnalyticsVisitPeopleSnapshot($asOfTs, $publication, counts: $counts, total: $total);
            }
            $pageIndex = max(0, $pageIndex);
            $page = $pageIndex <= intdiv($total->totalCount, $limit)
                ? TableWindowPlan::numberedSlice($pageIndex, $limit, $total->totalCount, true) : null;
            if ($page === null) {
                return new AnalyticsVisitPeopleSnapshot(
                    $asOfTs, $publication, counts: $counts, total: $total, rowsBefore: $total->totalCount,
                );
            }
            ['direction' => $direction, 'take' => $take, 'skip' => $skip] = $page;
        }

        $people = [];
        foreach ($records->periodPeopleWindow(
            $generation, $selectedStart, $asOfTs, $coverage, $order, $anchor, $direction, $take, $skip,
        ) as $person) {
            $people[] = isset($selectedAffected[$person->userId])
                ? new AnalyticsVisitPerson($person->userId, null, $person->lastPresentTs)
                : $person;
        }

        $rowsBefore = null;
        if ($total?->totalExact === true) {
            $rowsBefore = match (true) {
                $pageIndex !== null => $pageIndex * $limit,
                $anchor === null && $direction === TableAnchorDirection::After => 0,
                $people === [] => $direction === TableAnchorDirection::Before ? 0 : $total->totalCount,
                default => $records->periodPeopleRowsBefore(
                    $generation, $selectedStart, $asOfTs, $coverage, $order,
                    new AnalyticsWindowAnchor($people[0]->lastPresentTs, $people[0]->userId),
                ),
            };
        }

        return new AnalyticsVisitPeopleSnapshot($asOfTs, $publication, $people, $counts, $total, $rowsBefore);
    }

    /**
     * @param int $generation Generation of the accepted marker
     * @param ?int $startTs Inclusive calendar start, null for all time
     * @param int $asOfTs Shared inclusive cutoff
     * @param ?int $coverage Published time coverage
     * @param array<int, true> $affected Actors whose individual visit counts are unknown
     * @return ?AnalyticsVisitCount Bounded people total, null if an affected actor can add a row
     * @throws HilosException When the selection fails
     */
    private static function peopleTotal(int $generation, ?int $startTs, int $asOfTs, ?int $coverage, array $affected): ?AnalyticsVisitCount
    {
        $records = Hilos::$db->analyticsVisitRecords;
        foreach (array_chunk(array_keys($affected), AnalyticsVisitSnapshots::PAGE_ROWS) as $ids) {
            if ($records->periodPeopleCount($generation, $startTs, $asOfTs, $coverage, $ids) < count($ids)) {
                return null;
            }
        }

        $count = $records->periodPeopleCount($generation, $startTs, $asOfTs, $coverage);
        return new AnalyticsVisitCount(min($count, TableConstants::COUNT_CEILING), $count <= TableConstants::COUNT_CEILING);
    }

    /**
     * Omitted visits can touch any period. Check each version before combining actors,
     * even if the requested person already has a proven visit.
     *
     * @param int $generation Generation of the accepted marker
     * @param bool $undecided Whether any visible session version omits disputed visits
     * @param ?int $onlyUserId Retain only this actor for a personal read
     * @return ?array<int, true> Published actors in disputed histories, null if any set is uncollected or inconsistent
     * @throws HilosException When a version page or its traces cannot be read
     */
    private static function undecidedPeople(int $generation, bool $undecided, ?int $onlyUserId = null): ?array
    {
        if (!$undecided) {
            return [];
        }

        $versions = Hilos::$db->analyticsVisitSnapshots;
        $traces = Hilos::$db->analyticsVisitUserTraces;
        $people = [];
        $after = 0;
        do {
            $counts = $versions->undecidedTraceCountPage($generation, $after);
            if ($counts === []) {
                break;
            }
            if (in_array(null, $counts, true)) {
                return null;
            }

            $pairs = $traces->actorPairs(array_keys($counts));
            foreach ($counts as $snapshotId => $expected) {
                $actors = [];
                $seen = 0;
                while ($pairs->valid() && $pairs->key() === $snapshotId) {
                    $userId = $pairs->current();
                    if ($onlyUserId === null || $onlyUserId === $userId) {
                        $actors[$userId] = true;
                    }
                    ++$seen;
                    $pairs->next();
                }
                if ($seen !== $expected) {
                    return null;
                }
                $people += $actors;
            }
            $after = array_key_last($counts);
        } while (count($counts) === AnalyticsVisitSnapshots::PAGE_ROWS);

        return $people;
    }

    /**
     * @param AnalyticsPeriodFilter $filter Calendar context of the read
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @param int $asOfTs Shared inclusive cutoff in epoch milliseconds
     * @throws ValidationException When the context starts after the cutoff
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     */
    private static function validatePeriodWindow(
        AnalyticsPeriodFilter $filter,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        ?int $pageIndex,
        int $asOfTs,
    ): void {
        $filter->validateAsOf($asOfTs);
        self::validateWindow($order, $anchor, $pageIndex);
    }

    /**
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param ?int $pageIndex Zero-based numbered page, or null for an anchored or edge window
     * @throws InvalidArgumentException When a numbered page accompanies an anchor or a time anchor has no moment
     */
    private static function validateWindow(AnalyticsWindowOrder $order, ?AnalyticsWindowAnchor $anchor, ?int $pageIndex): void
    {
        if ($anchor !== null && $pageIndex !== null) {
            throw new InvalidArgumentException('Analytics numbered page requires an edge');
        }
        if ($anchor !== null && $order !== AnalyticsWindowOrder::NUMBER && $anchor->moment === null) {
            throw new InvalidArgumentException('Analytics time anchor requires a source moment');
        }
    }

    /**
     * @param AnalyticsVisitHead $head Publication head in the current snapshot
     * @param AnalyticsVisitSnapshot $marker Accepted marker in that snapshot
     * @param int $visitNo Number to resolve
     * @param Closure(int): ?array{browser: ?string} $readBrowser Session projection, null for a missing session
     * @return array{AnalyticsVisitDetail, ?int} Card answer and the readable version's record id for event selection
     * @throws ValidationException When a visible record's version has no browser session
     * @throws Throwable When the record, version, hold or browser lookup fails
     */
    private static function resolveVisit(
        AnalyticsVisitHead $head,
        AnalyticsVisitSnapshot $marker,
        int $visitNo,
        Closure $readBrowser,
    ): array {
        $generation = $marker->fromGeneration;
        $record = Hilos::$db->analyticsVisitRecords->findPublishedByVisitNo($visitNo, $generation);
        $version = $record === null ? null : Hilos::$db->analyticsVisitSnapshots[$record->snapshotId];
        $sessionId = $version?->browserSessionId;
        if (
            AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, $sessionId)
            || ($record === null && Hilos::$db->analyticsVisitHolds->hasPublishedHold($visitNo, $generation))
        ) {
            return [new AnalyticsVisitDetail(AnalyticsVisitPublication::withheld($head, blocked: true)), null];
        }
        if ($record === null) {
            return [new AnalyticsVisitDetail(AnalyticsVisitPublication::forVisit($head, null)), null];
        }

        $browser = $readBrowser($sessionId ?? throw new ValidationException('A visible visit must have a browser session.'));
        if ($browser === null) {
            return [new AnalyticsVisitDetail(AnalyticsVisitPublication::withheld($head, blocked: true)), null];
        }

        return [
            new AnalyticsVisitDetail(
                AnalyticsVisitPublication::forVisit($head, $version),
                AnalyticsSectionVisit::fromRecord($record, $sessionId, $browser['browser']),
            ),
            $record->id,
        ];
    }

    /**
     * @param AnalyticsVisitCommandData $probe Expected actions and generation threshold
     * @param AnalyticsVisitSnapshot $marker Validated publication marker in the current snapshot
     * @return ?AnalyticsVisitProbeResult Ready coordinates when completely proven, null when waiting
     * @throws HilosException When a query fails or stored links or numbers are invalid
     */
    private static function projectVisitProbe(AnalyticsVisitCommandData $probe, AnalyticsVisitSnapshot $marker): ?AnalyticsVisitProbeResult
    {
        $publishedGeneration = self::positiveSafeInt($marker->fromGeneration);
        if ($publishedGeneration === null || $marker->observedInputId < 0) {
            throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
        }

        $entries = self::resolveProbeEntries($probe);
        if ($entries === null) {
            return null;
        }
        [$sessionId, $entryConnections] = $entries;

        if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, $sessionId)
            || self::hasNewerSessionInput($marker->observedInputId, $sessionId)
        ) {
            return null;
        }

        $version = Hilos::$db->analyticsVisitSnapshots->forSession($sessionId, $publishedGeneration);
        if ($version === null) {
            return null;
        }
        $versionId = self::positiveInt($version->id);
        $versionGeneration = self::positiveSafeInt($version->fromGeneration);
        if ($versionId === null || $versionGeneration === null) {
            throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
        }
        if ($versionGeneration <= $probe->afterGeneration) {
            return null;
        }

        $actionKeys = self::resolveActionKeys($probe, $entryConnections);
        if ($actionKeys === null) {
            return null;
        }

        $numbers = Hilos::$db->analyticsVisitEvents->visitNumbers($versionId, ...$actionKeys);
        $expectedKeySet = array_fill_keys($actionKeys, true);
        $visitNo = null;
        foreach ($numbers as $key => $number) {
            $safeVisitNo = self::positiveSafeInt($number);
            if (!isset($expectedKeySet[$key]) || $safeVisitNo === null) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            if ($visitNo === null) {
                $visitNo = $safeVisitNo;
            }
        }
        if ($visitNo === null || count($numbers) !== count($actionKeys)) {
            return null;
        }
        foreach ($numbers as $number) {
            if ($number !== $visitNo) {
                return null;
            }
        }

        return AnalyticsVisitProbeResult::ready($sessionId, $visitNo, $publishedGeneration, count($probe->actions));
    }

    /**
     * @param AnalyticsVisitCommandData $probe Probe carrying expected arrival keys
     * @return ?array{int, array<string, int>} Resolved common session id and entry-key-to-connection map, or null while unresolved
     * @throws DatabaseException When the entry lookup fails or stored links or session numbers are invalid
     */
    private static function resolveProbeEntries(AnalyticsVisitCommandData $probe): ?array
    {
        $wantedKeys = [];
        foreach ($probe->actions as $action) {
            $wantedKeys[$action->entryKey] = $action->entryKey;
        }
        $keys = array_values($wantedKeys);
        $placeholders = implode(', ', array_fill(0, count($keys), 'UNHEX(?)'));
        $rows = Database::sql(
            'SELECT LOWER(HEX(e.`entry_key`)) AS `entry_key`, e.`ws_connection_id`, c.`id` AS `connection_id`, c.`browser_session_id`
             FROM `hilos_analytics_browser_entry` e
             LEFT JOIN `hilos_analytics_ws_connection` c ON c.`id` = e.`ws_connection_id`
             WHERE e.`entry_key` IN (' . $placeholders . ')',
            $keys,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();
        if (count($rows) > count($keys)) {
            throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
        }

        $connections = [];
        $sessionId = null;
        $hasUnresolvedSession = false;
        $hasDistinctSessions = false;
        foreach ($rows as $row) {
            $entryKey = $row['entry_key'] ?? null;
            $connectionId = self::positiveInt($row['ws_connection_id'] ?? null);
            $joinedConnectionId = self::positiveInt($row['connection_id'] ?? null);
            if (!is_string($entryKey)
                || !isset($wantedKeys[$entryKey])
                || isset($connections[$entryKey])
                || $connectionId === null
                || $joinedConnectionId !== $connectionId
            ) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            $connections[$entryKey] = $connectionId;

            if ($row['browser_session_id'] === null) {
                $hasUnresolvedSession = true;
                continue;
            }
            $rowSessionId = self::positiveSafeInt($row['browser_session_id']);
            if ($rowSessionId === null) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            if ($sessionId === null) {
                $sessionId = $rowSessionId;
            } elseif ($sessionId !== $rowSessionId) {
                $hasDistinctSessions = true;
            }
        }

        if (count($connections) !== count($keys) || $hasUnresolvedSession || $hasDistinctSessions || $sessionId === null) {
            return null;
        }

        return [$sessionId, $connections];
    }

    /**
     * @param int $observedInputId Accepted input boundary of the publication marker
     * @param int $sessionId Resolved browser session id
     * @return bool Whether a newer session or launch-end input for this session exists above the marker
     * @throws DatabaseException When checking newer visit inputs fails
     */
    private static function hasNewerSessionInput(int $observedInputId, int $sessionId): bool
    {
        $afterInputId = max(AnalyticsVisitInputBatch::GUARD_ID, $observedInputId);
        $hasSessionInput = Database::sql(
            'SELECT 1 FROM `hilos_analytics_visit_input`
             WHERE `kind` = ? AND `browser_session_id` = ? AND `id` > ?
             LIMIT 1',
            [AnalyticsVisitInputBatch::SESSION, $sessionId, $afterInputId],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row() !== null;
        if ($hasSessionInput) {
            return true;
        }

        return Database::sql(
            'SELECT 1 FROM `hilos_analytics_visit_input` i
             JOIN `hilos_analytics_ws_run_end` e ON e.`id` = i.`run_end_id`
             JOIN `hilos_analytics_ws_connection` c ON c.`node_id` = e.`node_id` AND c.`run_key` = e.`run_key`
             WHERE i.`kind` = ? AND i.`id` > ? AND c.`browser_session_id` = ?
             LIMIT 1',
            [AnalyticsVisitInputBatch::RUN, $afterInputId, $sessionId],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row() !== null;
    }

    /**
     * @param AnalyticsVisitCommandData $probe Expected actions to locate on their connections
     * @param array<string, int> $entryConnections Resolved connection id by arrival key
     * @return ?list<string> Distinct 32-hex action keys in probe order, or null when any expectation is unproven or collides
     * @throws DatabaseException When querying action names or user actions fails or stored keys are invalid
     */
    private static function resolveActionKeys(AnalyticsVisitCommandData $probe, array $entryConnections): ?array
    {
        $wantedNames = [];
        foreach ($probe->actions as $action) {
            $wantedNames[$action->actionName] = $action->actionName;
        }
        $names = array_values($wantedNames);
        $plainPlaceholders = implode(', ', array_fill(0, count($names), '?'));
        $binaryPlaceholders = implode(', ', array_fill(0, count($names), 'CAST(? AS BINARY)'));
        $nameRows = Database::sql(
            'SELECT `id`, `name` FROM `hilos_analytics_action_name`
             WHERE `name` IN (' . $plainPlaceholders . ')
               AND CAST(`name` AS BINARY) IN (' . $binaryPlaceholders . ')',
            [...$names, ...$names],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        $actionNameIds = [];
        foreach ($nameRows as $row) {
            $id = self::positiveInt($row['id'] ?? null);
            $name = $row['name'] ?? null;
            if ($id === null || !is_string($name) || isset($actionNameIds[$name])) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            $actionNameIds[$name] = $id;
        }

        $targets = [];
        $seenTargets = [];
        foreach ($probe->actions as $action) {
            $actionNameId = $actionNameIds[$action->actionName] ?? null;
            if ($actionNameId === null) {
                return null;
            }
            $connectionId = $entryConnections[$action->entryKey];
            $targetKey = $connectionId . ':' . $actionNameId . ':' . $action->occurrence;
            if (isset($seenTargets[$targetKey])) {
                return null;
            }
            $seenTargets[$targetKey] = true;
            $targets[] = [$connectionId, $actionNameId, $action->occurrence];
        }

        $branches = [];
        $params = [];
        $single = count($targets) === 1;
        foreach ($targets as $slot => [$connectionId, $actionNameId, $occurrence]) {
            $branch = 'SELECT ? AS `slot`, LOWER(HEX(a.`action_key`)) AS `action_key`
                FROM `hilos_analytics_user_action` a
                WHERE a.`ws_connection_id` = ? AND a.`action_name_id` = ?
                ORDER BY a.`created_ts` ASC, a.`id` ASC
                LIMIT 1 OFFSET ?';
            $branches[] = $single ? $branch : '(' . $branch . ')';
            array_push($params, $slot, $connectionId, $actionNameId, $occurrence - 1);
        }

        $actionRows = Database::sql(
            implode(' UNION ALL ', $branches),
            $params,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();
        if (count($actionRows) > count($targets)) {
            throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
        }

        $seenSlots = [];
        $actionKeys = [];
        $incomplete = false;
        foreach ($actionRows as $row) {
            $slot = filter_var($row['slot'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => count($targets) - 1],
            ]);
            if ($slot === false || isset($seenSlots[$slot])) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            $seenSlots[$slot] = true;

            $actionKey = $row['action_key'] ?? null;
            if ($actionKey === null) {
                $incomplete = true;
                continue;
            }
            if (!is_string($actionKey) || preg_match(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $actionKey) !== 1) {
                throw new DatabaseRuntimeException(self::CANNOT_READ_VISIT);
            }
            if (isset($actionKeys[$actionKey])) {
                $incomplete = true;
                continue;
            }
            $actionKeys[$actionKey] = $actionKey;
        }

        if ($incomplete || count($actionKeys) !== count($targets)) {
            return null;
        }

        return array_values($actionKeys);
    }

    /**
     * @param mixed $value Stored integer candidate
     * @return ?int Positive integer within the wire-safe range, or null when invalid
     */
    private static function positiveSafeInt(mixed $value): ?int
    {
        if (is_bool($value) || is_float($value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => AnalyticsVisitProbeResult::MAX_SAFE_NUMBER],
        ]);

        return $parsed === false ? null : $parsed;
    }

    /**
     * @param mixed $value Stored internal identifier candidate
     * @return ?int Positive PHP integer, or null when invalid
     */
    private static function positiveInt(mixed $value): ?int
    {
        if (is_bool($value) || is_float($value)) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $parsed === false ? null : $parsed;
    }

    /**
     * @template TResult
     * @param Closure(AnalyticsVisitHead, AnalyticsVisitSnapshot): TResult $project Read after the marker is validated
     * @param Closure(?AnalyticsVisitHead): TResult $withheld Result when there is no usable marker
     * @return TResult Projection completed in a fresh PRIMARY snapshot
     * @throws Throwable When the snapshot or a selection fails
     */
    private function inSnapshot(Closure $project, Closure $withheld): mixed
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($project, $withheld): mixed {
            $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
            if ($head === null) {
                return $withheld(null);
            }
            $marker = Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
            return $marker === null ? $withheld($head) : $project($head, $marker);
        });
    }

    /**
     * @param int $generation Generation of the accepted marker
     * @param ?int $browserSessionId Requested history or null for all sessions
     * @return Generator<int, AnalyticsVisitSnapshot> Visible versions in session order
     * @throws HilosException When versions overlap or a read fails
     */
    private function versions(int $generation, ?int $browserSessionId): Generator
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        if ($browserSessionId !== null) {
            $version = $versions->forSession($browserSessionId, $generation);
            if ($version !== null) {
                yield $version;
            }
            return;
        }

        $after = 0;
        do {
            $count = 0;
            foreach ($versions->rebuildPage($generation, $after, true, false) as $version) {
                if ($after === $version->browserSessionId) {
                    throw new ValidationException('Multiple visible visit versions for one browser session.');
                }
                $after = $version->browserSessionId;
                ++$count;
                yield $version;
            }
            if ($count === AnalyticsVisitSnapshots::PAGE_ROWS) {
                // A second version of the last session would fall beyond the page and behind the next cursor.
                $versions->forSession($after, $generation);
            }
        } while ($count === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
