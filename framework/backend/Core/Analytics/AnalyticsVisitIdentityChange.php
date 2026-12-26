<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * An identity change and the source evidence on its two sides.
 *
 * @internal
 */
final readonly class AnalyticsVisitIdentityChange
{
    /**
     * @param list<AnalyticsVisitFact> $closing Boundaries of the departing side
     * @param list<AnalyticsVisitFact> $opening Facts attributed to the arriving participant
     * @param bool $departureUndecided Whether the closing facts lack a proven departing visit
     */
    public function __construct(
        public ?AnalyticsVisitParticipant $before,
        public AnalyticsVisitParticipant $after,
        public array $closing,
        public array $opening,
        public bool $changesParticipant,
        public bool $departureUndecided,
    ) {
    }
}
