<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Whether the preceding visit could be part of this one. */
enum AnalyticsVisitBoundary
{
    case FIRST;
    case SEPARATE;
    case UNDECIDED;
}
