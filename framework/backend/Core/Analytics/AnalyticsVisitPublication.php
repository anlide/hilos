<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\View\Item\AnalyticsVisitAnchor;
use Hilos\Database\View\Item\AnalyticsVisitEvent as StoredVisitEvent;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;

/**
 * One materialized answer. The current attempt and phase describe the writer even when
 * no publication can be served. A ready history can still omit disputed visits.
 *
 * @internal
 */
final readonly class AnalyticsVisitPublication
{
    public const string WAITING = 'waiting';
    public const string UNAVAILABLE = 'unavailable';
    public const string FAILED = AnalyticsVisitPublisher::FAILED;
    public const string READY = AnalyticsVisitPublisher::READY;

    public ?string $phase;
    public ?int $attempt;
    public ?int $ruleVersion;
    public ?int $gapMs;

    /**
     * @param string $state Availability for this request
     * @param ?AnalyticsVisitHead $head Current head, absent before installation
     * @param ?int $publishedGeneration Usable generation
     * @param ?int $throughInputId Accepted mark, including zero
     * @param ?int $coveredThroughTs Inclusive time coverage when proven
     * @param ?int $throughLossId Last registered loss it accounts for, including zero, null if it was published without one
     * @param ?bool $incomplete Whether any history lacks connection evidence
     * @param ?bool $undecided Whether any history omits disputed visits
     * @param ?int $visitCount Exact total when decidable
     * @param ?array<int, AnalyticsVisitSnapshot> $snapshots Versions by browser session id
     * @param ?array<int, list<AnalyticsVisitRecord>> $records Visits by browser session id
     * @param ?array<int, list<StoredVisitEvent>> $events Events by record id
     * @param ?array<int, list<AnalyticsVisitAnchor>> $anchors Anchors by record id
     */
    private function __construct(
        public string $state,
        ?AnalyticsVisitHead $head,
        public ?int $publishedGeneration = null,
        public ?int $throughInputId = null,
        public ?int $coveredThroughTs = null,
        public ?int $throughLossId = null,
        public ?bool $incomplete = null,
        public ?bool $undecided = null,
        public ?int $visitCount = null,
        public ?array $snapshots = null,
        public ?array $records = null,
        public ?array $events = null,
        public ?array $anchors = null,
    ) {
        $this->phase = $head?->phase;
        $this->attempt = $head?->attempt;
        $this->ruleVersion = $head?->ruleVersion;
        $this->gapMs = $head?->gapMs;
    }

    /**
     * @param ?AnalyticsVisitHead $head Current head, absent before installation
     * @param bool $blocked A valid marker exists but the requested history cannot be served
     * @return self Current work without publication coordinates, rows or count
     */
    public static function withheld(?AnalyticsVisitHead $head, bool $blocked = false): self
    {
        $state = match (true) {
            $blocked => self::UNAVAILABLE,
            $head?->phase === AnalyticsVisitPublisher::FAILED => self::FAILED,
            $head?->publishedGeneration !== null => self::UNAVAILABLE,
            default => self::WAITING,
        };
        return new self($state, $head);
    }

    /**
     * @param AnalyticsVisitHead $head Head verified against its marker in the same snapshot
     * @param ?AnalyticsVisitSnapshot $version Version containing the requested number, if found
     * @return self Publication coordinates and flags for the card lookup
     */
    public static function forVisit(AnalyticsVisitHead $head, ?AnalyticsVisitSnapshot $version): self
    {
        return new self(
            self::READY,
            $head,
            $head->publishedGeneration,
            $head->throughInputId,
            $head->coveredThroughTs,
            $head->throughLossId,
            $version?->incomplete ?? false,
            $version?->undecided ?? false,
            $version?->undecided ? null : (int)($version !== null),
        );
    }

    /**
     * @param AnalyticsVisitHead $head Head verified against its marker in the same snapshot
     * @param bool $incomplete Missing connection evidence or unproven period membership
     * @param bool $undecided Visible histories omit visits without a proven placement
     * @return self Publication coordinates and flags for a bounded period read
     */
    public static function forPeriods(AnalyticsVisitHead $head, bool $incomplete, bool $undecided): self
    {
        return new self(
            self::READY, $head, $head->publishedGeneration, $head->throughInputId, $head->coveredThroughTs, $head->throughLossId,
            $incomplete, $undecided,
        );
    }

    /**
     * A missing session key differs from a version with an empty record list.
     *
     * @param AnalyticsVisitHead $head Head verified against its marker in the same snapshot
     * @param array<int, AnalyticsVisitSnapshot> $snapshots Visible versions by browser session id
     * @param array<int, list<AnalyticsVisitRecord>> $records Visits by browser session id, in visit number order
     * @param array<int, list<StoredVisitEvent>> $events Events by record id, in stored position order
     * @param array<int, list<AnalyticsVisitAnchor>> $anchors Anchors by record id, in connection id order
     * @return self Whole requested result with the basis of its publication
     */
    public static function ready(AnalyticsVisitHead $head, array $snapshots, array $records, array $events, array $anchors): self
    {
        $incomplete = false;
        $undecided = false;
        $count = 0;
        foreach ($snapshots as $sessionId => $snapshot) {
            $incomplete = $incomplete || $snapshot->incomplete;
            $undecided = $undecided || $snapshot->undecided;
            $count += count($records[$sessionId]);
        }
        return new self(
            self::READY, $head, $head->publishedGeneration, $head->throughInputId, $head->coveredThroughTs, $head->throughLossId,
            $incomplete, $undecided, $undecided ? null : $count, $snapshots, $records, $events, $anchors,
        );
    }
}
