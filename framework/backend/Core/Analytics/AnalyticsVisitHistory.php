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
     * @param list<AnalyticsVisitPlan> $visits Definite visits in timeline order
     * @param array<string, AnalyticsVisitHoldPlan> $holds Internal evidence by complete witness key
     */
    public function __construct(
        public int $browserSessionId,
        public bool $incomplete,
        public bool $undecided,
        public bool $needsLiveness,
        public bool $hasProvisional,
        public array $visits,
        public array $holds,
    ) {
    }
}
