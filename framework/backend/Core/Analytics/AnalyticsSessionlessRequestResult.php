<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Outcome of comparing a loaded sessionless HTTP request with a test probe. */
enum AnalyticsSessionlessRequestResult: string
{
    case ABSENT = 'absent';
    case MATCHED = 'match';
    case MISMATCH = 'mismatch';
    case DUPLICATE = 'duplicate';
}
