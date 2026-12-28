<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;

/** One definite visit. The publisher reserves a number when no old number survived. */
final readonly class AnalyticsVisitPlan
{
    public int $actionCount;
    public int $viewCount;

    /** @var array<int, AnalyticsPresenceSegment> Clipped contributions keyed by connection id in opening order */
    public array $anchors;

    /**
     * @param AnalyticsVisit $visit Calculated part with proven totals
     * @param ?int $visitNo Retained number, null for a new one
     * @throws InvalidArgumentException When the part is disputed or an anchor is invalid or repeated
     */
    public function __construct(public AnalyticsVisit $visit, public ?int $visitNo)
    {
        if ($visit->actionCount === null || $visit->viewCount === null) {
            throw new InvalidArgumentException('A disputed visit cannot be numbered.');
        }
        $anchors = [];
        foreach ($visit->segments as $segment) {
            if ($segment->connectionId < 1 || $segment->startedTs > $segment->lastPresentTs || isset($anchors[$segment->connectionId])) {
                throw new InvalidArgumentException('A visit requires one ordered interval per contributing connection.');
            }
            $anchors[$segment->connectionId] = $segment;
        }
        $this->actionCount = $visit->actionCount;
        $this->viewCount = $visit->viewCount;
        $this->anchors = $anchors;
    }

    /** @return Generator<int, AnalyticsVisitEvent> Events keyed by one-based position across this visit */
    public function events(): Generator
    {
        foreach ($this->visit as $index => $event) {
            yield $index + 1 => $event;
        }
    }
}
