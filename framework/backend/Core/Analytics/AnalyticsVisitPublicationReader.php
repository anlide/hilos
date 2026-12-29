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
        $filter->validateAsOf($asOfTs);
        if ($anchor !== null && $pageIndex !== null) {
            throw new InvalidArgumentException('Analytics numbered page requires an edge');
        }
        if ($anchor !== null && $order !== AnalyticsWindowOrder::NUMBER && $anchor->moment === null) {
            throw new InvalidArgumentException('Analytics time anchor requires a source moment');
        }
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
                $window = [];
                $sessionIds = [];
                foreach ($records->periodWindow(
                    $generation, $startTs, $asOfTs, $coverage, $order, $anchor, $direction, $take, $skip,
                ) as $sessionId => $record) {
                    $window[] = [$sessionId, $record];
                    $sessionIds[$sessionId] = $sessionId;
                }
                $browsers = $readBrowsers(array_values($sessionIds));
                if (count($browsers) !== count($sessionIds)) {
                    return new AnalyticsVisitListSnapshot($filter, $asOfTs, AnalyticsVisitPublication::withheld($head, blocked: true));
                }
                $visits = [];
                foreach ($window as [$sessionId, $record]) {
                    $visits[] = AnalyticsSectionVisit::fromRecord($record, $sessionId, $browsers[$sessionId]);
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
