<?php

declare(strict_types=1);

namespace Hilos\Auth\AccountOperation\Testing;

use Hilos\Auth\AccountOperation\DTO\AccountMergeHandoverSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAnswerSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;

/** One bounded worker-local capture and an on-demand observation of the local profile subscription mirror. */
final class AccountOperationProbe
{
    private ?AccountOperationProbeRequest $armed = null;
    private ?AgentInterface $armedSource = null;
    private ?WorkerAgentMessageDTO $held = null;
    private ?AgentInterface $heldSource = null;
    private int $matched = 0;

    /**
     * @param AccountOperationProbeRequest $request Arm request with optional selectors
     * @param AgentInterface $source Current local instance from AgentManager
     * @throws InvalidFormatException When the probe is occupied or the request names another source
     */
    public function arm(AccountOperationProbeRequest $request, AgentInterface $source): void
    {
        if ($request->action !== AccountOperationProbeAction::Arm || $source->getId() !== $request->agentId) {
            throw new InvalidFormatException('Account operation probe arm requires its current local source');
        }
        if ($this->armed !== null || $this->held !== null) {
            throw new InvalidFormatException('Account operation probe is already occupied');
        }
        $this->armed = $request;
        $this->armedSource = $source;
    }

    /**
     * Run immediately before the ordinary worker sender, after handler completion.
     *
     * @param WorkerAgentMessageDTO $frame Outgoing envelope
     * @param ?AgentInterface $source Current local source, null if it no longer exists
     * @return ?WorkerAgentMessageDTO Frame to send normally, or null while this frame is held
     * @throws InvalidFormatException When a matching envelope has invalid assignment fields
     */
    public function intercept(WorkerAgentMessageDTO $frame, ?AgentInterface $source): ?WorkerAgentMessageDTO
    {
        if ($this->armed === null || $source === null || $source !== $this->armedSource
            || $source->getId() !== $this->armed->agentId
            || !AccountOperationProbeRequest::isFrom($frame, $this->armed->agentId)
            || AccountOperationProbeRequest::kindOf($frame) !== $this->armed->frameKind
            || !$frame->signal->data instanceof AgentSignalData
            || !($frame->signal->data->data instanceof AccountOperationAskSignalData
                || $frame->signal->data->data instanceof AccountOperationAnswerSignalData
                || $frame->signal->data->data instanceof AccountMergeHandoverSignalData)) {
            return $frame;
        }
        $payload = $frame->signal->data->data;
        if (($this->armed->operationId !== null && $payload->operationId !== $this->armed->operationId)
            || ($this->armed->stage !== null && $payload->stage !== $this->armed->stage)
            || ($this->armed->assignmentId !== null && $payload->assignmentId !== $this->armed->assignmentId)) {
            return $frame;
        }
        AccountOperationProbeRequest::validateFrame($frame);
        $this->held = $frame;
        $this->heldSource = $source;
        $this->armed = null;
        $this->armedSource = null;
        ++$this->matched;
        return null;
    }

    /**
     * @param string $agentId Requested local source
     * @param ?AgentInterface $source Current local instance, never started for the probe
     * @return WorkerAgentMessageDTO Consumed envelope for the ordinary sender
     * @throws InvalidFormatException When nothing is held, the address differs or the original instance is gone
     */
    public function release(string $agentId, ?AgentInterface $source): WorkerAgentMessageDTO
    {
        if ($this->held === null || $this->held->agentId !== $agentId) {
            throw new InvalidFormatException('Account operation probe holds no frame for this source');
        }
        if ($source === null || $source !== $this->heldSource || $source->getId() !== $agentId) {
            $this->discard();
            throw new InvalidFormatException('Account operation probe source stopped or was replaced; held frame discarded');
        }
        $frame = $this->held;
        $this->discard();
        return $frame;
    }

    /**
     * @throws InvalidFormatException When no envelope is held
     */
    public function discard(): void
    {
        if ($this->held === null) {
            throw new InvalidFormatException('Account operation probe holds no frame');
        }
        $this->held = null;
        $this->heldSource = null;
    }

    /** Clear the arm, held envelope and capture counter. */
    public function clear(): void
    {
        $this->armed = null;
        $this->armedSource = null;
        $this->held = null;
        $this->heldSource = null;
        $this->matched = 0;
    }

    /**
     * @param AccountOperationProbeRequest $request Validated replay request
     * @param ?AgentInterface $source Current live local instance from AgentManager
     * @return list<WorkerAgentMessageDTO> Complete copies for the ordinary sender, bypassing capture
     * @throws InvalidFormatException When this is not a replay or its live source does not exist
     */
    public function replay(AccountOperationProbeRequest $request, ?AgentInterface $source): array
    {
        if ($request->action !== AccountOperationProbeAction::Replay || $request->frame === null || $request->copies === null
            || $source === null || $source->getId() !== $request->agentId) {
            throw new InvalidFormatException('Account operation probe replay requires its live local source');
        }
        return array_fill(0, $request->copies, $request->frame);
    }

    /**
     * @param ?bool $profileSubscribed Determinate local profile observation, or null when unavailable
     * @return AccountOperationProbeState Non-consuming capture snapshot with an optional profile observation
     * @throws InvalidFormatException When the captured envelope cannot form a valid state
     */
    public function inspect(?bool $profileSubscribed = null): AccountOperationProbeState
    {
        return new AccountOperationProbeState($this->armed !== null, $this->matched, $this->held, $profileSubscribed);
    }

    /**
     * A match is a profile subscription for the source's type and index. An admitted
     * match has a delivery ID and identity, has received its first answer, and can
     * still serve a page answer.
     *
     * @param SignalRouter $router The serving worker's subscription mirror
     * @param AgentInterface $source Existing local personal agent
     * @return ?bool True for one admitted match, false for no match, null for an unready or inadmissible match or multiple matches
     */
    public function profileSubscribed(SignalRouter $router, AgentInterface $source): ?bool
    {
        $subscribed = false;
        foreach ($router->getAcceptKeysForPage(HilosPageConstants::HILOS_PROFILE) as $acceptKey) {
            $subscription = $router->pageSubscription($acceptKey);
            if ($subscription === null || $subscription->agentType !== $source->getType()
                || $subscription->agentIndex !== $source->getIndex()) {
                continue;
            }
            if ($subscribed || $subscription->deliveryId === null || $subscription->admittedIdentity === null
                || $subscription->awaitingFirstAnswer || !$subscription->admitsPageAnswer($acceptKey)) {
                return null;
            }
            $subscribed = true;
        }

        return $subscribed;
    }
}
