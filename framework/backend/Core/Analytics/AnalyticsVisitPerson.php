<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsVisitPerson
{
    public const int MAX_SAFE_USER_ID = 9007199254740991;

    /**
     * @param int $userId Proven actor's account number
     * @param ?int $visitCount Own visits intersecting the period, null when disputed
     * @param int $lastPresentTs Latest proven presence among the visits in the row
     */
    public function __construct(
        public int $userId,
        public ?int $visitCount,
        public int $lastPresentTs,
    ) {
    }
}
