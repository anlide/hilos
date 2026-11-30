<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;

/** BinanceBtcTracker's Change Log archive owner. */
final class DemoHilosChangeLogArchiverAgent extends AbstractHilosChangeLogArchiverAgent
{
    /** The archive owner has no timer, queue, or cron rule. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;
}
