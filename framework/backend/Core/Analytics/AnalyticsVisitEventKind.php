<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Source events used to calculate visits within one browser session. */
enum AnalyticsVisitEventKind: string
{
    case SignIn = AnalyticsPersonEvent::SIGN_IN;
    case SignOut = AnalyticsPersonEvent::SIGN_OUT;
    case TakeoverStart = AnalyticsPersonEvent::TAKEOVER_START;
    case TakeoverStop = AnalyticsPersonEvent::TAKEOVER_STOP;
    case PageOpen = 'page_open';
    case PageUpdate = 'page_update';
    case Action = 'action';
}
