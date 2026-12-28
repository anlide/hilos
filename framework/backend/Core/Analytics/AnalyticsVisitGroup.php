<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** One replacement unit. A move connects histories without merging their participants or visits. */
final readonly class AnalyticsVisitGroup
{
    /**
     * @param list<int> $sessions Final browser session ids in ascending order
     * @param array<int, int> $absorbed Former browser session id to its final survivor
     */
    public function __construct(public array $sessions, public array $absorbed)
    {
    }
}
