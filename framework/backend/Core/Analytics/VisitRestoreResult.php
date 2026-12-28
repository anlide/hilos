<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** What the initiating Backup instance can prove about one database replacement. */
enum VisitRestoreResult: string
{
    case Restored = 'restored';
    case Untouched = 'untouched';
    case Unknown = 'unknown';
}
