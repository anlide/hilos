<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** One portion of a visit input stream, with its own continuation cursor. */
final readonly class AnalyticsVisitFactPage
{
    /**
     * @param list<AnalyticsVisitFact> $facts Facts in ascending source row id order
     * @param ?int $lastId Id of the last row in the portion, or null when empty
     */
    public function __construct(
        public array $facts,
        public ?int $lastId,
    ) {
    }
}
