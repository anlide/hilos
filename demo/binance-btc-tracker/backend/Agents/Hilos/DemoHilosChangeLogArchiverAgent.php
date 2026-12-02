<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;

/** BinanceBtcTracker's Change Log archive owner. */
final class DemoHilosChangeLogArchiverAgent extends AbstractHilosChangeLogArchiverAgent
{
    /** One pass after start finishes interrupted transfers or returns. No timer, queue, or cron rule follows it. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;
}
