<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One portion of the losses a publication accounts for. A ready page shows them while the time coverage is
 * still unknown, and an empty one proves no coverage.
 *
 * @internal
 */
final readonly class AnalyticsVisitLossPage
{
    /** @var list<AnalyticsVisitLoss> Losses in registration order */
    public array $losses;

    /**
     * @param string $state Availability for this selection
     * @param ?int $attempt Verified calculation attempt
     * @param ?int $publishedGeneration Verified publication
     * @param ?int $throughInputId Accepted input mark, including zero
     * @param ?int $coveredThroughTs Inclusive time coverage when independently proven
     * @param ?int $throughLossId Last registered loss the publication accounts for, including zero
     * @param ?int $nextAfterId Resume after this loss when another one matches
     * @param AnalyticsVisitLoss ...$losses Ordered losses from the same snapshot
     */
    public function __construct(
        public string $state,
        public ?int $attempt = null,
        public ?int $publishedGeneration = null,
        public ?int $throughInputId = null,
        public ?int $coveredThroughTs = null,
        public ?int $throughLossId = null,
        public ?int $nextAfterId = null,
        AnalyticsVisitLoss ...$losses,
    ) {
        $this->losses = $losses;
    }
}
