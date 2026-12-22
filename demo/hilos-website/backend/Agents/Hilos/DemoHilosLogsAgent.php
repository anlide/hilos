<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Agents\Hilos;

use Hilos\Core\Agent\Hilos\AbstractHilosLogsAgent;

/**
 * Concrete Hilos logs section agent for the hilos-website demo.
 *
 * Serves every page of the logs section - overview, keys, workers, rotations, the viewer and the
 * logging modes - and holds the cluster log picture they are drawn from.
 */
final class DemoHilosLogsAgent extends AbstractHilosLogsAgent
{
}
