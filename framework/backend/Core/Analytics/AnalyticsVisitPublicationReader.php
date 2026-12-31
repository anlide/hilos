<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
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
