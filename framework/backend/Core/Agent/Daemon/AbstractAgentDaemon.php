<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Daemon;

use Hilos\BaseDTO;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Constants\AgentConstants;
use Hilos\Core\Agent\DTO\AgentMessageDTOInterface;
use Hilos\Core\Agent\DTO\MessageFromUserDTO;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Utils\Logger;
use LogicException;

/**
 * AbstractAgentDaemon - Abstract base class for agent proxies in daemon.
 *
 * Provides base implementation for agent proxies. Child classes should define:
 * - AGENT_TYPE constant - agent type identifier
 * - $agentIndex property (set in constructor) - for multi-instance agents, null for singletons
 * - sendToUser() - forward messages from agent to external user
 */
abstract class AbstractAgentDaemon implements AgentDaemonInterface
{
    /** @var string Agent type identifier. Override in child classes. */
    public const string AGENT_TYPE = '';

    /** @var ?string Agent index for multi-instance agents (null for singletons) */
    protected ?string $agentIndex = null;

    /** @var ?WorkerClient Worker client connection */
    private ?WorkerClient $workerClient = null;

    /**
     * @return string Agent type from AGENT_TYPE constant
     */
    public function getType(): string
    {
        return static::AGENT_TYPE;
    }

    /**
     * @return ?string Agent index or null for singleton agents
     */
    public function getIndex(): ?string
    {
        return $this->agentIndex;
    }

    /**
     * The leader hard-checks these tags before choosing a host. Overrides may add
     * requirements that depend on the current placement profile.
     *
     * @return list<string> Required capability tags; empty runs anywhere
     */
    public function requiredCapabilities(): array
    {
        return $this->fixedRequiredCapabilities();
    }

    /**
     * Opts an address into placement with immutable requirements. Every declared
     * tag must stay mandatory for this address on every node throughout its process start,
     * and every override of requiredCapabilities() must include these tags.
     *
     * @return list<string> Fixed mandatory tags derived only from the address and constants
     */
    public function fixedRequiredCapabilities(): array
    {
        return [];
    }

    /**
     * Default implementation - the agent's worker stops with all the others.
     *
     * @return bool False: the worker is in the first wave of a node's stop
     */
    public function stopsAfterOtherWorkers(): bool
    {
        return false;
    }

    /**
     * Default implementation - no project cost.
     *
     * Returns the empty profile, so a placed agent reserves on the node it lands on only the one
     * slot placement adds to every placed agent ({@see ResourceProfile::forPlacement()}), and
     * best-fit spreads it by its share of the nodes' slots. An agent with a real appetite (a heavy
     * LLM worker) overrides this to declare its cost — from its type, index and constants only,
     * since the leader reads it on its master loop — and never names the slot itself.
     *
     * @return ResourceProfile Empty resource profile
     * @throws LogicException When an override declares a negative cost or the reserved slot ({@see ResourceProfile::costs()})
     */
    public function placementProfile(): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param WorkerClient $workerClient Worker client connection
     */
    public function setWorkerClient(WorkerClient $workerClient): void
    {
        $this->workerClient = $workerClient;
        $agentId = $this->getId();
        $agentType = $this->getType();
        $workerIndex = $workerClient->getWorkerIndex();

        Logger::debug("Agent {$agentId} linked to WorkerClient [type={$agentType}] [workerIndex={$workerIndex}]");
    }

    /**
     * @return bool True when a worker client is attached
     */
    public function hasWorkerClient(): bool
    {
        return $this->workerClient !== null;
    }

    /**
     * @return WorkerClient Worker client connection
     * @throws AgentNotLinkedToWorkerException When the daemon is not yet linked to a worker
     */
    public function getWorkerClient(): WorkerClient
    {
        return $this->workerClient
            ?? throw new AgentNotLinkedToWorkerException($this->getId());
    }

    /**
     * Sends message to worker agent (from external user).
     *
     * Default implementation sends message through WorkerClient.
     * Child classes can override for custom routing logic.
     *
     * @param BaseDTO $message Message DTO
     */
    public function sendToAgent(BaseDTO $message): void
    {
        $this->workerClient?->send($message->toJson());
    }

    /**
     * Default implementation - no message forwarding from agent to user.
     *
     * Child classes MUST override this method to forward messages to external clients.
     *
     * @param AgentMessageDTOInterface $message Message from agent
     */
    public function sendToUser(AgentMessageDTOInterface $message): void
    {
        // Default: do nothing - child classes must implement
    }

    /**
     * Default implementation - forwards to sendToUser().
     *
     * Child classes can override for custom handling.
     *
     * @param AgentMessageDTOInterface $message Message from worker agent
     */
    public function handleMessageFromAgent(AgentMessageDTOInterface $message): void
    {
        $this->sendToUser($message);
    }

    /**
     * Default implementation - forwards to sendToAgent().
     *
     * Child classes can override for custom handling.
     *
     * @param MessageFromUserDTO $message Message from external source
     * @return ?AgentMessageDTOInterface Response DTO
     */
    public function handleMessageFromUser(MessageFromUserDTO $message): ?AgentMessageDTOInterface
    {
        $this->sendToAgent($message);
        return null;
    }

    /**
     * Gets agent unique identifier (type + index).
     *
     * Default implementation: "type:index" or "type" if index is null.
     *
     * @return string Agent ID
     */
    public function getId(): string
    {
        $index = $this->getIndex();
        if ($index === null) {
            return $this->getType();
        }
        return $this->getType() . AgentConstants::ID_SEPARATOR . $index;
    }

    /**
     * Default implementation - logs agent start on daemon side.
     *
     * Child classes can override this method.
     */
    public function onStart(): void
    {
        $agentId = $this->getId();
        $agentType = $this->getType();
        $workerIndex = $this->workerClient?->getWorkerIndex() ?? 'unknown';

        Logger::debug("Agent {$agentId} started [type={$agentType}] [workerIndex={$workerIndex}]");
    }

    /**
     * Default implementation - logs agent stop on daemon side.
     *
     * Child classes can override this method.
     */
    public function onStop(): void
    {
        $agentId = $this->getId();
        $agentType = $this->getType();
        $workerIndex = $this->workerClient?->getWorkerIndex() ?? 'unknown';

        Logger::debug("Agent {$agentId} stopped [type={$agentType}] [workerIndex={$workerIndex}]");
    }
}
