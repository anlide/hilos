<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal The last returned key in one publication and time selection. */
final readonly class AnalyticsVisitSlicePosition
{
    /**
     * @param int $attempt Calculation attempt
     * @param int $publishedGeneration Accepted generation
     * @param int $asOfTs Inclusive right edge
     * @param ?int $fromTs Inclusive left edge, null for a point read even when the interval would have one instant
     * @param int $validFromTs Start of validity of the last returned state
     * @param int $id Stored interval id breaking ties at that start
     */
    public function __construct(
        public int $attempt,
        public int $publishedGeneration,
        public int $asOfTs,
        public ?int $fromTs,
        public int $validFromTs,
        public int $id,
    ) {
    }

    /**
     * @param int $attempt Requested attempt
     * @param int $publishedGeneration Requested generation
     * @param int $asOfTs Inclusive right edge
     * @param ?int $fromTs Inclusive left edge or null for a point
     * @return bool Whether the position belongs to this selection
     */
    public function matches(int $attempt, int $publishedGeneration, int $asOfTs, ?int $fromTs): bool
    {
        return $this->attempt === $attempt && $this->publishedGeneration === $publishedGeneration
            && $this->asOfTs === $asOfTs && $this->fromTs === $fromTs;
    }
}
