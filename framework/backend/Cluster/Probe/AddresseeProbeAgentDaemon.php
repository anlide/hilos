<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Exception\AgentIndexRequiredException;

/** Daemon proxy for a placed probe ping addressee. */
final class AddresseeProbeAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_ADDRESSEE;

    /**
     * @param string $agentIndex Index this proxy stands for
     * @throws AgentIndexRequiredException When the index is empty
     */
    public function __construct(string $agentIndex)
    {
        if ($agentIndex === '') {
            throw new AgentIndexRequiredException('AddresseeProbeAgentDaemon requires a non-empty agentIndex');
        }

        $this->agentIndex = $agentIndex;
    }

    /** @return bool False to run the test handler on a regular worker */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }

    /** @return list<string> Mandatory data-plane tags fixed by the probe address */
    public function fixedRequiredCapabilities(): array
    {
        if ($this->agentIndex === '62') {
            return [ClusterProbe::CAPABILITY_WORKER, 'scenario62'];
        }

        return [ClusterProbe::CAPABILITY_WORKER];
    }
}
