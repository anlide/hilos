<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * An attributed event. The fact carries its kind, source moment and per-kind data, including
 * the action key when present. Both the occurrence and the session-wide position within
 * the source millisecond are zero-based.
 */
final readonly class AnalyticsVisitEvent
{
    public function __construct(
        public AnalyticsVisitFact $fact,
        public string $sourceKey,
        public int $occurrence,
        public int $positionInMillisecond,
    ) {
    }
}
