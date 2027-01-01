<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal One calculated hour: its window and a cell for every participant group. */
final readonly class AnalyticsVisitCubeHour
{
    /**
     * @param AnalyticsCubeWindow $window Hour, its day and the last moment answered for
     * @param AnalyticsVisitCubeCell $guest Visits whose participant was a guest at that moment
     * @param AnalyticsVisitCubeCell $signedIn Visits whose participant was signed in at that moment
     * @param AnalyticsVisitCubeCell $unknown Visits without a proven participant at that moment
     */
    public function __construct(
        public AnalyticsCubeWindow $window,
        public AnalyticsVisitCubeCell $guest,
        public AnalyticsVisitCubeCell $signedIn,
        public AnalyticsVisitCubeCell $unknown,
    ) {
    }
}
