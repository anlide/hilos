<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal One registered loss of a node's journal, as the loss table keeps it. */
final readonly class AnalyticsVisitLoss
{
    /**
     * @param int $id Registration number, which grows with the commit
     * @param string $nodeId Node whose journal lost the events
     * @param string $reason Value of an {@see AnalyticsLossReason} or an {@see AnalyticsJournalSkip}
     * @param int $events Lost events
     * @param int $fromTs First moment of the loss in Unix milliseconds
     * @param int $toTs Last moment of the loss in Unix milliseconds
     */
    public function __construct(
        public int $id,
        public string $nodeId,
        public string $reason,
        public int $events,
        public int $fromTs,
        public int $toTs,
    ) {
    }
}
