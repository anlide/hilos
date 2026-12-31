<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Inputs for one session's presence and visit timelines at one observation. */
final readonly class AnalyticsVisitReading
{
    /**
     * @param list<AnalyticsWsConnectionEvidence> $connections All connection pages
     * @param list<AnalyticsVisitFact> $facts Boundaries, attempts and views
     * @param bool $needsLiveness Whether a change outside the journal can affect the result
     */
    public function __construct(public array $connections, public array $facts, public bool $needsLiveness)
    {
    }
}
