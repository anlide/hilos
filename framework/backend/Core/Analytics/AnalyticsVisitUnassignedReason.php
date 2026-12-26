<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Why a source fact is retained outside the visit events. */
enum AnalyticsVisitUnassignedReason
{
    case NO_PROVEN_PRESENCE;
    case UNKNOWN_ACTOR;
    case ACTOR_CONFLICT;
    case AMBIGUOUS_VISIT;
    case MISSING_ACTION_KEY;
    case CONFLICTING_SOURCE;
}
