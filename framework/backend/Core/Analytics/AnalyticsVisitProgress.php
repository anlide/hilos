<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * Two sides of one reading, kept apart: what the journals and the input hold now, and what one whole
 * publication of the visits accounts for.
 *
 * The moments can agree while the publication is behind: a fact or a loss can arrive late for a time that
 * is already proven. {@see self::$hasUnaccountedInput} tells that case. Neither side says that a period is
 * complete, and a null is an unknown, never a zero.
 *
 * @internal
 */
final readonly class AnalyticsVisitProgress
{
    /**
     * @param string $state Availability of the publication; failed is a failed read, or a failed build without a usable publication
     * @param ?AnalyticsJournalProgress $journals Every required node now with its losses, and the moment they share; null only after a failed read
     * @param ?array<array-key, ?int> $nodeLagMs Milliseconds each node's proof is behind the asked moment, by node id, null while it has none
     * @param ?int $latestInputId Last visit input committed now, zero without any
     * @param ?int $latestLossId Last loss registered now, zero without any
     * @param ?bool $hasUnaccountedInput Whether a later input or loss than the publication took in is committed, null when that is unknown
     * @param ?int $attempt Verified calculation attempt
     * @param ?int $publishedGeneration Verified publication
     * @param ?int $throughInputId Last input the publication accounts for, including zero
     * @param ?int $coveredThroughTs Inclusive moment the publication is proven through
     * @param ?int $throughLossId Last loss the publication accounts for, including zero, null if it was published without one
     */
    public function __construct(
        public string $state,
        public ?AnalyticsJournalProgress $journals = null,
        public ?array $nodeLagMs = null,
        public ?int $latestInputId = null,
        public ?int $latestLossId = null,
        public ?bool $hasUnaccountedInput = null,
        public ?int $attempt = null,
        public ?int $publishedGeneration = null,
        public ?int $throughInputId = null,
        public ?int $coveredThroughTs = null,
        public ?int $throughLossId = null,
    ) {
    }
}
