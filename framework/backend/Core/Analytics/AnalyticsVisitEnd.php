<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What the calculation can prove about how a visit ends. */
enum AnalyticsVisitEnd
{
    public const string LIVE_KIND = 'live';

    case LIVE;
    case PROVISIONAL;
    case CLOSED;
    case UNCERTAIN;
    case IDENTITY_CHANGE;
}
