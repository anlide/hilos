<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** The actor the source server confirmed at action acceptance. */
enum AnalyticsActionActorKind: string
{
    case Guest = 'guest';
    case Account = 'account';
    case Takeover = 'takeover';
}
