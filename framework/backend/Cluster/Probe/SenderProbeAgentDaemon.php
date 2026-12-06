<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Daemon proxy for the sender probe, including on coordination-only nodes. */
final class SenderProbeAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_SENDER;

    /** @return bool False because the sender only queues pings and logs their outcomes */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
