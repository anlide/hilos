<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;

/** One receiving master's bounded wait, from authenticated ingress through the first physical IPC byte. */
final class PageRelayAttempt
{
    private const float LIFETIME_SECONDS = 2 * AgentConstants::START_DEADLINE_SECONDS;

    public ?AgentDaemonInterface $agent = null;
    public ?WorkerClient $worker = null;
    public ?PeerNodeSession $socket = null;
    public ?string $challenge = null;
    public bool $granted = false;
    public bool $dispatched = false;
    public bool $queued = false;
    public ?PendingPageDelivery $pending = null;

    /** @var ?Closure(): void Removes just this registration if its line never started */
    public ?Closure $withdraw = null;

    public readonly WebSocketPageSubscribeSignalDTO $request;

    private float $deadline;
    private ?EventLoopTimer $timer = null;

    /**
     * @param PeerPageOpening $opening Witness shared with the IPC and release topic
     * @param PeerNodeSession $sender Session that delivered the numbered relay
     * @param PeerSignalDTO $frame Original addressed relay
     * @param PageHandoffIdentity $identity Identity expected by the socket
     * @param PlacementId $order Placement confirmed by the sender
     * @param bool $local Whether this master owns the socket
     * @param Closure(): void $forget Releases the ingress charge
     */
    public function __construct(
        public readonly PeerPageOpening $opening, public readonly PeerNodeSession $sender, public readonly PeerSignalDTO $frame,
        public readonly PageHandoffIdentity $identity, public readonly PlacementId $order, public readonly bool $local,
        private readonly Closure $forget,
    ) {
        $request = $frame->signal->data;
        $this->request = $request->page === null ? new WebSocketPageSubscribeSignalDTO(
            $request->acceptKey, $opening->page, $request->params, $request->tableWindows, $opening->deliveryId,
        ) : $request;
        $this->deadline = self::now() + self::LIFETIME_SECONDS;
    }

    /**
     * @param EventLoop $loop Master loop owning this one-shot deadline
     * @throws EventLoopException When the timer cannot be armed
     */
    public function bind(EventLoop $loop): void
    {
        $this->detach();
        $this->timer = $loop->createTimer($this->opening->release(...));
        try {
            $this->timer->armAt($this->deadline);
        } catch (EventLoopException $failure) {
            $this->detach();
            throw $failure;
        }
    }

    /** Release the loop handle while keeping the original ingress deadline. */
    public function detach(): void
    {
        $this->timer?->close();
        $this->timer = null;
    }

    /** @return bool Whether the original ingress still has a first byte to offer */
    public function active(): bool
    {
        return $this->opening->relay === $this && !$this->opening->isRevoked() && self::now() < $this->deadline;
    }

    /**
     * @param PeerNodeSession $session Exact direct source of the answer
     * @param PeerSignalDTO $answer Incoming master reply
     * @return bool Whether this is the one outstanding question
     * @throws InvalidArgumentException When the original page cannot be named
     */
    public function accepts(PeerNodeSession $session, PeerSignalDTO $answer): bool
    {
        if ($this->socket !== $session || $session->announcedLeave || $this->granted || $this->challenge === null || !$this->active()
            || $answer->targetNodeId !== $this->frame->targetNodeId || $session->nodeId !== $answer->originNodeId
            || $answer->originNodeId !== $this->opening->originNode || $session->remoteStart !== $this->opening->originStart
            || $answer->agentType !== $this->frame->agentType || $answer->agentIndex !== $this->frame->agentIndex
            || $answer->placementRecoveryRelay || $answer->pageAdmissionId !== null || $answer->uploadReservation !== null
            || $answer->actionRefusalAllowed || $answer->actionPageDeliveryId !== null) {
            return false;
        }
        $granted = ($answer->signal->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::RELAY_GRANTED;
        return $answer->signal->toArray() === $this->identity->relayReply($this->request, $this->order, $this->challenge, $granted)->toArray();
    }

    /**
     * @return SignalDTO Opening for the original IPC, with just the worker's existing metadata
     * @throws InvalidArgumentException When the original page cannot be named
     */
    public function workerSignal(): SignalDTO
    {
        return new SignalDTO($this->opening, $this->frame->signal->signalType, $this->frame->signal->signalName, $this->request, [
            ...$this->identity->toMeta(),
            PageHandoffIdentity::META_RELAY_LEADER => $this->order->leaderNodeId,
            PageHandoffIdentity::META_RELAY_TERM => $this->order->term,
            PageHandoffIdentity::META_RELAY_SEQUENCE => $this->order->sequence,
            PageHandoffIdentity::META_RELAY_FROM => $this->sender->nodeId,
            PageHandoffIdentity::META_WORKER_ORDER => $this->order->toArray(),
        ]);
    }

    /** @param bool $withdrawn Whether the attempt was canceled before any byte */
    public function finish(bool $withdrawn): void
    {
        $this->detach();
        ($this->forget)();
        if ($withdrawn) {
            $this->withdraw?->__invoke();
        }
    }

    /** @return float Monotonic seconds on this master */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}
