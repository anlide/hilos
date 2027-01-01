<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\View\Item\AnalyticsVisitAnchor;
use Hilos\Database\View\Item\AnalyticsVisitEvent as StoredVisitEvent;
use Hilos\Database\View\Item\AnalyticsVisitRecord;
use Hilos\Hilos;
use Hilos\HilosException;

/** An ordinary visit copied intact while its first projection is prepared from published evidence. */
final readonly class AnalyticsVisitStoredPlan
{
    public int $visitNo;

    /** @var list<AnalyticsVisitAnchor> Including old connections without bounds */
    public array $anchors;

    /** @var list<StoredVisitEvent> Original visit positions */
    public array $events;

    /**
     * @param AnalyticsVisitRecord $record Numbered visit in the selected PRIMARY snapshot
     * @throws HilosException When the published children cannot be read
     */
    public function __construct(public AnalyticsVisitRecord $record)
    {
        $this->visitNo = $record->visitNo;
        $this->anchors = iterator_to_array(Hilos::$db->analyticsVisitAnchors->forRecord($record->id), false);
        $this->events = iterator_to_array(Hilos::$db->analyticsVisitEvents->forRecord($record->id), false);
    }

    /**
     * @param AnalyticsVisitPlan $plan Numbered visit from a replay of the source facts
     * @return bool Whether the record, connection bounds and complete ordered event stream agree
     * @throws HilosException When the visit fields cannot be compared
     */
    public function matches(AnalyticsVisitPlan $plan): bool
    {
        if (!$this->record->matchesPlan($plan) || count($this->anchors) !== count($plan->anchors)) {
            return false;
        }
        foreach ($this->anchors as $anchor) {
            $segment = $plan->anchors[$anchor->connectionId] ?? null;
            if ($segment === null || $segment->startedTs !== $anchor->startedTs || $segment->lastPresentTs !== $anchor->lastPresentTs) {
                return false;
            }
        }
        $events = $plan->events();
        foreach ($this->events as $event) {
            if (!$events->valid() || !$event->matchesEvent($events->key(), $events->current())) {
                return false;
            }
            $events->next();
        }
        return !$events->valid();
    }

    /**
     * Only the union of bounded anchors proves continuous presence. An attributed event in a gap
     * proves one more instant. A view cannot establish the participant.
     *
     * @param int $sequence Position in the copied history
     * @return list<AnalyticsVisitSlice> Evidence from the opening through the final known end
     * @throws HilosException When the stored fields cannot be read
     */
    public function slices(int $sequence): array
    {
        $record = $this->record;
        $start = $record->startedTs;
        $last = $record->lastPresentTs;
        $through = [$start => $start, $last => $last];
        foreach ($this->anchors as $anchor) {
            if ($anchor->startedTs === null || $anchor->lastPresentTs === null) {
                continue;
            }
            $from = max($start, $anchor->startedTs);
            $to = min($last, $anchor->lastPresentTs);
            if ($from <= $to) {
                $through[$from] = max($through[$from] ?? $from, $to);
            }
        }

        $actor = AnalyticsActionActorKind::tryFrom($record->participantKind);
        $proof = null;
        $group = AnalyticsVisitSlice::UNKNOWN;
        foreach ($this->events as $event) {
            $ts = $event->createdTs;
            if ($ts < $start || $ts > $last) {
                continue;
            }
            $through[$ts] ??= $ts;
            if ($proof !== null) {
                continue;
            }
            $group = match (AnalyticsVisitEventKind::from($event->kind)) {
                AnalyticsVisitEventKind::PageOpen, AnalyticsVisitEventKind::PageUpdate => AnalyticsVisitSlice::UNKNOWN,
                AnalyticsVisitEventKind::Action => match ($actor) {
                    null => AnalyticsVisitSlice::UNKNOWN,
                    AnalyticsActionActorKind::Guest => AnalyticsVisitSlice::GUEST,
                    default => AnalyticsVisitSlice::SIGNED_IN,
                },
                default => AnalyticsVisitSlice::SIGNED_IN,
            };
            if ($group !== AnalyticsVisitSlice::UNKNOWN) {
                $proof = $ts;
            }
        }

        // Join overlapping connection intervals before inserting the first participant proof.
        ksort($through);
        $ends = [];
        $end = $start;
        foreach ($through as $from => $to) {
            if ($from > $end) {
                $ends[$end] = AnalyticsVisitSlice::UNCERTAIN;
                $ends[$from] = AnalyticsVisitSlice::OPEN;
            }
            $end = max($end, $to);
        }
        $ends[$start] ??= AnalyticsVisitSlice::OPEN;
        if ($proof !== null) {
            $ends[$proof] ??= AnalyticsVisitSlice::OPEN;
        }
        if ($record->endedTs !== null) {
            $ends[$record->endedTs] = AnalyticsVisitSlice::CLOSED;
        } elseif ($record->endKind !== AnalyticsVisitEnd::LIVE_KIND) {
            $ends[$last] = AnalyticsVisitSlice::UNCERTAIN;
            if ($record->endedByTs !== null && $record->endedByTs > $last) {
                $ends[$record->endedByTs] = AnalyticsVisitSlice::UNCERTAIN;
            }
        }
        ksort($ends);
        $times = array_keys($ends);
        $participantProofMissing = $proof === null && $actor !== null;
        $slices = [];
        foreach ($times as $index => $from) {
            $kind = $ends[$from];
            $uncertain = $kind === AnalyticsVisitSlice::UNCERTAIN;
            $known = $proof !== null && $from >= $proof;
            $slices[] = new AnalyticsVisitSlice(
                $sequence, $start, $from, $times[$index + 1] ?? null, $known ? $group : AnalyticsVisitSlice::UNKNOWN,
                $kind, $kind === AnalyticsVisitSlice::CLOSED ? $from : null, $uncertain ? min($last, $from) : null,
                $uncertain && $record->endedByTs !== null && $from >= $record->endedByTs ? $record->endedByTs : null,
                $uncertain || $participantProofMissing,
            );
        }
        return $slices;
    }
}
