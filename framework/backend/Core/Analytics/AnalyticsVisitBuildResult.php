<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** The histories, holds and participant sets to publish together for one group. */
final readonly class AnalyticsVisitBuildResult
{
    /**
     * @param AnalyticsVisitGroup $group Final and absorbed sessions at the pass cutoff
     * @param int $observedInputId Latest mark in the facts' snapshot, independent of the pass cutoff
     * @param array<int, int> $previousSnapshotIds Published snapshot ids by session including absorbed ids
     * @param array<int, AnalyticsVisitHistory> $histories Visit plans, held evidence and actor ids by surviving session id
     * @param int $freshCount Number of new visit numbers to reserve together
     */
    public function __construct(
        public AnalyticsVisitGroup $group,
        public int $observedInputId,
        public array $previousSnapshotIds,
        public array $histories,
        public int $freshCount,
    ) {
    }
}
