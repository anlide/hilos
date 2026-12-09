<?php

declare(strict_types=1);

namespace Demo\Chat\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogAgent;

/** Chat's Change Log section agent. */
final class DemoHilosChangeLogAgent extends AbstractHilosChangeLogAgent
{
    /** Frame handlers finish reads and attribution; the tick of the same pass publishes live windows. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;
}
