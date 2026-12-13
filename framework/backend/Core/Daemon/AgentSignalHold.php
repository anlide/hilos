<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Throwable;
use WeakMap;
use WeakReference;

/** One master-owned pending obligation, including its released and active portions. */
final class AgentSignalHold
{
    public ?ParkedAgentSignal $parked;

    /** Original socket session for a held action bound to a page attempt. */
    public readonly ?PeerNodeSession $actionSession;

    /** Shared decision of the ordinary page itself, including if its ledger entry was retired. */
    public ?ActionPageDelivery $ordinaryPageAttempt = null;

    /** Original membership retained by an overlapping direct send after physical settlement. */
    public readonly SignalHoldPresence $presence;

    /** Place shared with an unwritten IPC admission during handoff. */
    public ?AgentSignalHoldSlot $slot = null;

    public ?SignalDispatch $dispatch = null;

    /** Contributing physical inputs, kept through release and repark. */
    public ?SignalDispatchOrigins $origins = null;

    /** @var ?WeakMap<SignalDispatch, true> Releases still completing a repark of this ID */
    public ?WeakMap $reparkedReleases = null;

    /** Exact boundaries following this destination through release */
    private ?SignalDispatchObservers $prefixes = null;

    public bool $released = false;

    /** Weak identity of the placement walk that selected this hold before its address decision. */
    public ?WeakReference $placementDiscovery = null;

    /** This placement ask must follow the departing local worker's stop fact. */
    public bool $awaitingLocalStop = false;

    /** @var ?Closure(ClusterPlacement): bool Original local assignment under which the delivery began waiting for a verdict */
    public ?Closure $waitingLocalPlacement = null;

    /** Captured originating stop-prefix identity. */
    public ?int $stopPrefixId = null;

    /** Independent final-browser prefix membership. */
    public ?int $browserPrefixId = null;

    public readonly string $agentId;

    public readonly bool $agentSignal;

    public readonly ?string $correlationId;

    /** Exact key in the master's cancellation indexes. */
    public readonly ?string $parkingKey;

    public readonly ?string $acceptKey;

    public readonly ?string $page;

    public readonly bool $subscribe;

    public readonly ?string $deliveryId;

    /** Original remote page address selected when this hold first parked. */
    public ?int $remotePageSourceId = null;

    /**
     * @param int $id Monotonic owner-local identity, never reused
     * @param ParkedAgentSignal $parked Newly blocked envelope
     * @param ?DirectSignalDecision $direct Original observation for a conditional startup hold
     */
    public function __construct(public readonly int $id, ParkedAgentSignal $parked, ?DirectSignalDecision $direct = null)
    {
        $this->presence = new SignalHoldPresence($direct);
        $this->parked = $parked;
        $this->agentId = $parked->agentId;
        $this->agentSignal = $parked->signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL;
        $source = $parked->signal->signalSource;
        $this->actionSession = $source instanceof PeerActionRequestSource
            && ($source->pageDelivery !== null || $source->actionPageDeliveryId !== null) ? $source->pageSession : null;
        $payload = $parked->signal->data;
        $this->correlationId = $payload instanceof CommandRequestDTO || $payload instanceof HttpRequestDTO ? $payload->correlationId : null;
        $this->parkingKey = $parked->signal->parkingKey();
        $pageDelivery = $payload instanceof WebSocketPageSubscribeSignalDTO || $payload instanceof WebSocketPageUpdateSubscriptionSignalDTO;
        $this->acceptKey = $pageDelivery ? $payload->acceptKey : null;
        $this->page = $this->acceptKey !== null ? ($payload->page ?? $parked->signal->signalName->getName()) : null;
        $this->subscribe = $payload instanceof WebSocketPageSubscribeSignalDTO;
        $this->deliveryId = $pageDelivery ? $payload->deliveryId : null;
    }

    /** @param SignalDispatchPrefix $prefix Boundary of an ordinary cursor that handed off this destination */
    public function observe(SignalDispatchPrefix $prefix): void
    {
        ($this->prefixes ??= new SignalDispatchObservers())->register($prefix);
        if ($this->dispatch !== null) {
            $prefix->captureActive($this->dispatch);
        }
    }

    /** @param SignalDispatchPrefix $prefix Observer whose accounting already ended */
    public function releasePrefix(SignalDispatchPrefix $prefix): void
    {
        $this->prefixes?->remove($prefix);
    }

    /** @param SignalDispatch $dispatch Release or effect accepting this exact hold */
    public function trackSuccessor(SignalDispatch $dispatch): void
    {
        if ($this->origins !== null) {
            ($dispatch->origins ??= new SignalDispatchOrigins($dispatch))->inherit($this);
        }
        foreach ($this->prefixes?->members() ?? [] as $prefix => $_) {
            $prefix->captureActive($dispatch, false);
        }
    }

    /** Rechecks each observer's own stop or browser condition after an actual hold transition. */
    public function notifyPrefixes(): void
    {
        foreach ($this->prefixes?->members() ?? [] as $prefix => $_) {
            $prefix->noteHoldChanged($this);
        }
    }

    /** @return bool Whether the obligation is blocked, rather than released or executing */
    public function isParked(): bool
    {
        return $this->parked !== null && !$this->released && $this->dispatch === null;
    }

    /** @return ?SignalDTO Original envelope, absent once settled */
    public function getSignal(): ?SignalDTO
    {
        return $this->parked?->signal ?? $this->dispatch?->getSignal();
    }

    /**
     * Releases every strong payload reference, including a canceled active cursor.
     *
     * @throws Throwable When the cursor's finalizer fails, after the hold's independent references clear
     */
    public function cancel(): void
    {
        $failure = null;
        try {
            $this->dispatch?->cancel();
        } catch (Throwable $disposalFailure) {
            $failure = $disposalFailure;
        }
        foreach ($this->reparkedReleases ?? [] as $release => $_) {
            try {
                $release->cancel();
            } catch (Throwable $disposalFailure) {
                $failure ??= $disposalFailure;
            }
        }
        $this->reparkedReleases = null;
        $this->dispatch = null;
        $this->parked = null;
        $this->released = false;
        try {
            $this->slot?->release();
        } catch (Throwable $disposalFailure) {
            $failure ??= $disposalFailure;
        }
        $this->slot = null;
        $this->notifyPrefixes();
        $this->prefixes = null;
        $this->origins = null;
        if ($failure !== null) {
            throw $failure;
        }
    }
}
