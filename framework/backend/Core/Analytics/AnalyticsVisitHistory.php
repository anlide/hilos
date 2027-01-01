<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** The proposed session version, including a history with no definite visit. */
final readonly class AnalyticsVisitHistory
{
    /**
     * @param int $browserSessionId Surviving session
     * @param bool $incomplete Incomplete connection evidence
     * @param bool $undecided Whether disputed parts were omitted
     * @param bool $needsLiveness Whether a runtime change can affect this history
     * @param bool $hasProvisional Whether coverage can settle an end
     * @param list<AnalyticsVisitPlan|AnalyticsVisitStoredPlan> $visits Recalculated visits or copies of a published history
     * @param array<string, AnalyticsVisitHoldPlan> $holds Internal evidence by complete witness key
     * @param list<AnalyticsVisitSlice> $slices Cutoff states including parts omitted from the numbered plans
     * @param list<int> $userIds Distinct proven actor ids in ascending order for an undecided history, empty for a decided one
     */
    public function __construct(
        public int $browserSessionId,
        public bool $incomplete,
        public bool $undecided,
        public bool $needsLiveness,
        public bool $hasProvisional,
        public array $visits,
        public array $holds,
        public array $slices = [],
        public array $userIds = [],
    ) {
    }

    /** @return ?int Number of proven actors to publish, including zero, or null for a decided history */
    public function userTraceCount(): ?int
    {
        return $this->undecided ? count($this->userIds) : null;
    }
}
