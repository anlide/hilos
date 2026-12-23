<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentIndexRequiredException;
use Hilos\Utils\Logger;

/**
 * PinnedProbeAgent - work that stays on the node it was placed on (HIL-2795).
 *
 * It does no work and owns nothing. What it brings to the cluster is the {@see AgentRegistryKey::PINNED}
 * mark of its record in {@see ClusterProbe::AGENTS}: a planned move may not take it off its node. A
 * scenario puts it beside the fleet and the ballast, which may be moved, to have both kinds of work
 * on one node. It names no cost, so a node that has run out of ram still has room for it as long as
 * it has a free slot.
 *
 * Nothing places it on its own — indexed agents are outside the framework's policy-placement
 * sweep, and the framework's fleet supervisor ({@see ProbeFleetSupervisor}) places only the
 * probe fleet — so it exists only for as long as a scenario asks for it.
 */
final class PinnedProbeAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_PROBE_PINNED;

    /**
     * @param string $agentIndex Index this instance carries, so several of them may be staged
     * @throws AgentIndexRequiredException When the index is empty
     */
    public function __construct(string $agentIndex)
    {
        if ($agentIndex === '') {
            throw new AgentIndexRequiredException('PinnedProbeAgent requires a non-empty agentIndex');
        }

        $this->agentIndex = $agentIndex;
    }

    /** Says out loud which node the probe now stays on. */
    public function onStart(): void
    {
        Logger::info("Pinned probe {$this->getId()} started on this node: a planned move leaves it here");
    }

    /**
     * Logs that the probe left this node.
     */
    public function onStop(): void
    {
        Logger::info("Pinned probe {$this->getId()} stopped on this node");
    }
}
