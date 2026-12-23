<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Exception\AgentIndexRequiredException;

/**
 * Daemon proxy for the pinned probe, the agent a planned move leaves where it is (HIL-2795).
 *
 * It declares neither a cost nor a capability tag, and both omissions are the point: it takes the
 * one slot every placed agent takes and nothing else, so it fits a node whose ram the ballast has
 * used up, and only the rule that a node declaring no capacity takes no placed work keeps it off
 * the stand's masters.
 */
final class PinnedProbeAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_PINNED;

    /**
     * @param string $agentIndex Index this proxy stands for
     * @throws AgentIndexRequiredException When the index is empty
     */
    public function __construct(string $agentIndex)
    {
        if ($agentIndex === '') {
            throw new AgentIndexRequiredException('PinnedProbeAgentDaemon requires a non-empty agentIndex');
        }

        $this->agentIndex = $agentIndex;
    }

    /**
     * It owns nothing exclusive, so it shares the node's regular workers.
     *
     * @return bool False: run in a shared regular worker
     */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
