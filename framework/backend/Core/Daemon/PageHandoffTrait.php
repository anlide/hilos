<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;
use WeakReference;

trait PageHandoffTrait
{
    /**
     * @param ?string $nodeId Changed direct socket or sender session
     * @param ?string $agentId Changed placement or worker, absent for a change of authority
     */
    private function resumePageRelays(?string $nodeId = null, ?string $agentId = null): void
    {
        $candidates = $this->findPeerServer()?->pageRelayCandidates();
        if ($candidates === null) {
            return;
        }
        $this->queueSignalEffectInDispatch(function (SignalDispatch $dispatch) use ($candidates, $nodeId, $agentId): Generator {
            foreach ($candidates as $relay) {
                yield;
                if (($nodeId === null || $nodeId === $relay->opening->originNode || $nodeId === $relay->sender->nodeId)
                    && ($agentId === null || $agentId === $relay->opening->agentId)) {
                    $this->tryPageRelay($dispatch, $relay);
                }
            }
        }, null, defer: true);
    }

    /**
     * @param SignalDispatch $dispatch Original ingress or a notification affecting this attempt
     * @param PageRelayAttempt $relay Attempt that alone owns cleanup on refusal
     */
    private function tryPageRelay(SignalDispatch $dispatch, PageRelayAttempt $relay): void
    {
        if ($relay->opening->relay !== $relay) {
            return;
        }
        try {
            $this->advancePageRelay($dispatch, $relay);
        } catch (RandomException $failure) {
            $relay->opening->release();
            $this->requestEntropyStop($failure);
        } catch (HilosException $failure) {
            $relay->opening->release();
            Logger::warning('Could not admit relayed page: ' . $failure::class);
        }
    }

    /**
     * @param SignalDispatch $dispatch Turn released by the peer prefix, a local fact or a direct answer
     * @param PageRelayAttempt $relay Exact opening whose ingress owns the deadline
     * @throws RandomException When the master cannot mint or send its question
     * @throws HilosException When the handoff cannot be addressed or offered to IPC
     */
    private function advancePageRelay(SignalDispatch $dispatch, PageRelayAttempt $relay): void
    {
        $peer = $this->findPeerServer();
        $opening = $relay->opening;
        $id = $opening->agentId;
        $placement = self::pageHandoffPlacement($relay->frame->agentType);
        $socket = $relay->local ? null : $peer?->pageDeliverySession($opening->originNode);
        if (!$relay->active() || $peer === null || $placement === null || $relay->sender->announcedLeave
            || $peer->pageDeliverySession($relay->sender->nodeId) !== $relay->sender
            || $relay->socket?->session->endReason() === PeerSessionEndReason::NewStart
            || ($socket !== null && ($socket->remoteStart !== $opening->originStart || $socket->announcedLeave))) {
            $opening->release();
            return;
        }
        if (!$relay->dispatched) {
            return;
        }
        if ($relay->agent === null) {
            $agent = $this->agentManagerDaemon->getAgent($id);
            $order = $placement->confirmedLocalWorkerOrder($id);
            if (!$relay->order->equals($order) || !$agent?->hasWorkerClient() || !$this->agentManagerDaemon->isAgentStarted($id)) {
                if (!$placement->permitsWorkerRelay($id, $relay->frame->targetNodeId, $relay->order)) {
                    $opening->release();
                }
                return;
            }
            $relay->agent = $agent;
            $relay->worker = $agent->getWorkerClient();
        }
        if (!$this->currentRelayWorker($relay)) {
            $opening->release();
            return;
        }

        if ($relay->local) {
            if ($relay->queued) {
                return;
            }
            $pending = $this->eligiblePageHandoff(
                $dispatch, $relay->request, $relay->identity, $relay->frame->agentType, $relay->frame->agentIndex,
                null, null, $relay->sender->nodeId, $relay->order, $relay->order, $relay->sender->remoteStart, $relay,
            );
            if ($pending === null) {
                $opening->release();
                return;
            }
            $subscription = Hilos::$sr->pageSubscription($opening->acceptKey);
            $subscription->releaseAddress = new PageReleaseAddress(
                $opening->originNode, $opening->originStart, $id, $subscription->releaseAddress, $relay->order, $opening,
            );
            $relay->pending = $pending;
            $relay->granted = true;
        } elseif ($socket === null) {
            return;
        } elseif ($relay->socket !== $socket) {
            $relay->socket = $socket;
            $relay->granted = $relay->queued = false;
            $challenge = $relay->challenge = RandomHelper::secureHex(PageHandoffIdentity::CHALLENGE_BYTES);
            $probe = $relay->identity->relayProbe(
                $relay->request, $relay->frame->agentType, $relay->frame->agentIndex,
                $relay->sender->nodeId, $relay->sender->remoteStart, $relay->order, $challenge,
            );
            $attempt = WeakReference::create($relay);
            $permission = static fn (): bool => $attempt->get()?->challenge === $challenge && $attempt->get()->active();
            if ($peer->sendPageProbe($socket, $opening->acceptKey, $probe, $permission) === PeerSendAdmission::Refused) {
                $opening->release();
            }
            return;
        }
        if (!$relay->granted || $relay->queued) {
            return;
        }

        $workers = $this->findWorkerServer();
        $pages = $this->pendingPageIndex();
        $last = $pages->last($opening->acceptKey);
        if ($workers === null || ($last !== null && $last !== $relay->pending
            && !PageHandoffIdentity::follows($opening->acceptKey, $opening->deliveryId, $last->deliveryId))) {
            $opening->release();
            return;
        }
        $signal = $relay->workerSignal();
        $destination = new AgentDestination($relay->frame->agentType, $relay->frame->agentIndex);
        if ($relay->pending === null) {
            $pending = $relay->pending = $this->trackPageDelivery($dispatch, $signal, $destination);
            $pending->placementOrder = $relay->order;
            $relay->withdraw = fn () => $this->discardRevokedPageOpening($pending);
        }
        if ($pages->get($opening->acceptKey, $opening->deliveryId) !== $relay->pending || $relay->pending->awaitsRecovery) {
            $opening->release();
            return;
        }
        $relay->queued = true;
        $workers->sendSignalToAgent($destination->agentType, $destination->agentIndex, new DaemonAgentMessageDTO(
            $id, $signal, writePermitted: $this->pageOpeningWritePermission($relay->pending, $relay),
            onWriteStarted: $relay->local ? null : $this->observeLocalPageMirrorDelivery($relay->pending, $signal),
        ), $this->signalLifecycleSink($dispatch));
    }

    /**
     * @param PageRelayAttempt $relay Opening that selected a concrete execution
     * @return bool Whether that same instance still owns the confirmed order and IPC
     */
    private function currentRelayWorker(PageRelayAttempt $relay): bool
    {
        $id = $relay->opening->agentId;
        try {
            return $relay->agent !== null && $this->agentManagerDaemon->getAgent($id) === $relay->agent
                && $this->agentManagerDaemon->isAgentStarted($id) && $relay->agent->hasWorkerClient()
                && $relay->agent->getWorkerClient() === $relay->worker && !$relay->worker->isDeparting()
                && $relay->order->equals(self::pageHandoffPlacement($relay->frame->agentType)?->confirmedLocalWorkerOrder($id));
        } catch (AgentNotLinkedToWorkerException) {
            return false;
        }
    }

    /**
     * @param PeerPageOpening $opening Relay already accepted by the original execution
     * @return bool Whether that execution can still receive the worker proof
     */
    private function ownsRelayOpening(PeerPageOpening $opening): bool
    {
        $agent = $opening->relayAgent?->get();
        $worker = $opening->relayWorker?->get();
        try {
            return !$opening->isRevoked() && $agent !== null && $worker !== null && !$worker->isDeparting()
                && $this->agentManagerDaemon->getAgent($opening->agentId) === $agent
                && $this->agentManagerDaemon->isAgentStarted($opening->agentId)
                && $agent->hasWorkerClient() && $agent->getWorkerClient() === $worker;
        } catch (AgentNotLinkedToWorkerException) {
            return false;
        }
    }

    /**
     * @param PendingPageDelivery $pending Serving address at the worker's grant
     * @param PeerPageOpening $opening Opening already written to that worker
     * @param ?BrowserDeliveryTarget $socket Exact local tab when the socket master also serves the relay
     * @return bool Whether the grant can still start on the original IPC
     */
    private function permitsRelayWorkerGrant(PendingPageDelivery $pending, PeerPageOpening $opening, ?BrowserDeliveryTarget $socket): bool
    {
        if (!$this->ownsRelayOpening($opening)) {
            return false;
        }
        $session = $pending->probeSession;
        if ($session !== null) {
            return !$session->announcedLeave && $this->findPeerServer()?->pageDeliverySession($opening->originNode) === $session;
        }
        $client = $socket?->getClient();
        return $client?->isCurrentPageSubscription($pending->page, $pending->deliveryId) === true
            && $client->isDeliveryPending($pending->page, $pending->deliveryId) && !$client->isPageHandoffDue($pending->deliveryId)
            && $pending->identity == PageHandoffIdentity::current($pending->acceptKey)
            && Hilos::$sr->pageSubscription($pending->acceptKey)?->releaseAddress?->localOpening === $opening;
    }

    /**
     * @param SignalDispatch $dispatch Reply delivery on the serving master
     * @param WorkerServer $workers Local IPC pool
     * @param string $agentType Target agent type
     * @param ?string $agentIndex Original instance
     * @param SignalDTO $signal Ordinary answer to the worker's own challenge
     * @throws InvalidArgumentException When a subscription refusal cannot be named
     * @throws InvalidFormatException When an unavailable worker cannot return a subscription refusal
     */
    private function deliverPageHandoffReply(
        SignalDispatch $dispatch, WorkerServer $workers, string $agentType, ?string $agentIndex, SignalDTO $signal,
    ): void {
        $request = $signal->data;
        if (!$request instanceof WebSocketPageSubscribeSignalDTO || !PageHandoffIdentity::isReply($signal, $request)) {
            return;
        }
        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $granted = $signal->meta[PageHandoffIdentity::META_PROOF] === PageHandoffIdentity::GRANTED;
        $index = $this->pendingPageIndex();
        $pending = $index->get($request->acceptKey, $request->deliveryId);
        $opening = $pending?->peerOpening;
        if ($opening?->relay !== null || $opening?->isRevoked()) {
            return;
        }
        $directReply = $signal->signalSource instanceof PeerDirectPageReplySource ? $signal->signalSource : null;
        if ($directReply !== null && ($pending === null || $directReply->delivery->get() !== $pending
            || $opening->relayWorker !== null || $pending->agentId !== $agentId || $pending->awaitsRecovery || $pending->nodeId !== null
            || $pending->handoffRequest?->toArray() !== $request->toArray()
            || $pending->identity != PageHandoffIdentity::fromMeta($signal->meta)
            || !$this->isCurrentDirectPageReply($directReply->session))) {
            return;
        }
        $relay = null;
        $probeSession = null;
        $challenge = $signal->meta[PageHandoffIdentity::META_CHALLENGE];
        if ($opening?->relayWorker !== null) {
            $probeSession = $pending->probeSession;
            if ($pending->agentId !== $agentId || !$pending->workerProbePending || $pending->workerChallenge !== $challenge
                || $probeSession === null || $probeSession !== $this->findPeerServer()?->pageDeliverySession($opening->originNode)
                || !$this->ownsRelayOpening($opening)) {
                return;
            }
            $pending->workerProbePending = false;
            $relay = $opening;
        } elseif ($pending?->nodeId === null && $pending?->handoff) {
            $registration = Hilos::$sr->pageSubscription($request->acceptKey);
            if ($registration?->deliveryId === $request->deliveryId) {
                $relay = $registration->releaseAddress?->localOpening;
            }
        }
        if ($granted) {
            if (!$pending?->handoff || $pending->awaitsRecovery || $pending->nodeId !== null
                || $pending->agentId !== $agentId || $pending->page !== $request->page
                || !self::samePageParams($pending->params, $request->params)
                || $pending->identity != PageHandoffIdentity::fromMeta($signal->meta)) {
                return;
            }
            if (!self::isLocalPageHandoffOwner($agentType, $agentIndex)) {
                $this->answerStartRefusedSubscription($signal);
                return;
            }
            if (!self::isCurrentPageHandoffGrant($agentId, $signal)) {
                return;
            }
        } elseif ($relay === null && $this->deliveryClient($dispatch, $request->acceptKey) === null
            && $pending?->handoff && $pending->agentId === $agentId) {
            $this->settlePendingPageDelivery($pending);
        }
        $permitted = null;
        if ($granted || $probeSession !== null || $directReply !== null) {
            $ledger = WeakReference::create($index);
            $owner = WeakReference::create($this);
            $socket = $relay !== null && $probeSession === null ? $this->deliveryTarget($dispatch, $pending->acceptKey) : null;
            $expected = !$granted && $relay === null ? null : $pending;
            $permitted = static fn (): bool => $ledger->get() !== null && !$pending->awaitsRecovery && $opening?->isRevoked() !== true
                && $ledger->get()->get($pending->acceptKey, $pending->deliveryId) === $expected
                && ($directReply === null || $owner->get()?->isCurrentDirectPageReply($directReply->session) === true)
                && ($probeSession === null || ($pending->probeSession === $probeSession && $pending->workerChallenge === $challenge))
                && ($relay === null || $owner->get()?->permitsRelayWorkerGrant($pending, $relay, $socket) === true);
        }
        try {
            if ($this->agentManagerDaemon->isAgentStarted($agentId)) {
                $workers->sendSignalToAgent($agentType, $agentIndex, new DaemonAgentMessageDTO(
                    $agentId, $signal, writePermitted: $permitted,
                    onWriteStarted: $relay === null ? null : $relay->finishAdmission(...),
                ));
                return;
            }
        } catch (HilosException $failure) {
            Logger::warning('Page handoff could not reach its serving worker: ' . $failure::class);
        }
        if ($granted) {
            $this->answerStartRefusedSubscription($signal);
        }
    }

    /**
     * @param PeerNodeSession $session Authenticated source retained with a direct reply
     * @return bool Whether the same session can still authorize its reply
     */
    private function isCurrentDirectPageReply(PeerNodeSession $session): bool
    {
        return !$session->announcedLeave && $this->findPeerServer()?->pageDeliverySession($session->nodeId) === $session;
    }

    /**
     * @param PeerServer $peer Transport that owns the original socket route
     * @param PendingPageDelivery $pending Serving registration that reached IPC
     * @param SignalDTO $signal Worker question or terminal expiry
     * @param WebSocketPageSubscribeSignalDTO $request Opening the worker received
     * @throws PeerTransportException When the addressed question cannot be formed
     * @throws RandomException When session cleanup cannot obtain entropy
     */
    private function forwardRelayWorkerProbe(
        PeerServer $peer, PendingPageDelivery $pending, SignalDTO $signal, WebSocketPageSubscribeSignalDTO $request,
    ): void {
        $opening = $pending->peerOpening;
        $session = $peer->pageDeliverySession($opening->originNode);
        $source = $signal->signalSource;
        $challenge = $signal->meta[PageHandoffIdentity::META_CHALLENGE] ?? null;
        $expiry = ($signal->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL] ?? null) === $pending->deliveryId;
        if ($session === null || $session->remoteStart !== $opening->originStart || $opening->isRevoked()
            || $session->announcedLeave || $pending->awaitsRecovery || (!$expiry && !$this->ownsRelayOpening($opening))
            || $source->getSource() !== SignalSource::AGENT || $source->getType() === null
            || $this->agentManagerDaemon->buildAgentId($source->getType(), $source->getIndex()) !== $pending->agentId
            || $signal->data->targetAcceptKey !== $opening->acceptKey || $pending->handoffRequest?->toArray() !== $request->toArray()
            || $pending->identity != PageHandoffIdentity::fromMeta($signal->meta)
            || !$pending->placementOrder?->equals(PageHandoffIdentity::workerOrder($signal->meta))
            || !$pending->placementOrder->equals(PageHandoffIdentity::relayOrder($signal->meta))
            || (!$expiry && ($pending->workerProbePending || !PageHandoffIdentity::isChallenge($challenge)))) {
            return;
        }
        if (!$expiry) {
            $pending->probeSession = $session;
            $pending->workerChallenge = $challenge;
            $pending->workerProbePending = true;
        }
        $peer->sendPageProbe($session, $opening->acceptKey, $signal,
            fn (): bool => !$opening->isRevoked() && ($expiry
                || ($pending->workerProbePending && $pending->probeSession === $session && $pending->workerChallenge === $challenge
                    && $this->pendingPageIndex()->get($opening->acceptKey, $opening->deliveryId) === $pending)),
        );
    }

    /**
     * The receiving master asks before its IPC starts. The worker asks independently once
     * its connection row is ready. Both grants need a current socket at numbering.
     *
     * @param SignalDispatch $dispatch Original probe's dispatch lifetime
     * @param string $acceptKey Socket named by the addressed probe
     * @param SignalDTO $probe Preliminary master question or independent ready worker question
     * @param ?PeerNodeSession $sender Direct session captured before dispatch
     * @return Generator<int, void> Existing local worker or addressed peer delivery
     * @throws Throwable When the transport or terminal effect fails
     */
    private function replyToPageHandoffProbe(
        SignalDispatch $dispatch, string $acceptKey, SignalDTO $probe, ?PeerNodeSession $sender = null,
    ): Generator {
        yield;
        $preliminary = ($probe->meta[PageHandoffIdentity::META_PROOF] ?? null) === PageHandoffIdentity::RELAY_PROBE;
        $probeData = $probe->data;
        $request = $probeData instanceof WebSocketSignalData ? $probeData->data : null;
        $agentType = $probe->signalSource->getType();
        $agentIndex = $probe->signalSource->getIndex();
        $identity = PageHandoffIdentity::fromMeta($probe->meta);
        $challenge = $probe->meta[PageHandoffIdentity::META_CHALLENGE] ?? null;
        $expiry = $probe->meta[PageHandoffIdentity::META_TERMINAL_REFUSAL] ?? null;
        if ($probe->signalType->getType() !== SignalTypeConstants::WS_USER
            || $probe->signalName->getName() !== SignalTypeConstants::PAGE_ACCESS_REASSESS
            || $probe->signalSource->getSource() !== ($preliminary ? SignalSource::DAEMON : SignalSource::AGENT)
            || !$request instanceof WebSocketPageSubscribeSignalDTO || $request->acceptKey !== $acceptKey
            || $request->page === null || $request->deliveryId === null || $agentType === null || $identity === null
            || ($expiry === null ? !PageHandoffIdentity::isChallenge($challenge) : $expiry !== $request->deliveryId)
            || $probeData->targetAcceptKey !== $acceptKey) {
            return;
        }
        $replyNode = $probe->meta[PageHandoffIdentity::META_REPLY_NODE] ?? null;
        $peer = $this->findPeerServer();
        if (($replyNode !== null && !is_string($replyNode)) || ($sender !== null && $sender->nodeId !== $replyNode)) {
            return;
        }
        $current = static fn (): bool => $sender === null || (!$sender->announcedLeave && $peer?->pageDeliverySession($replyNode) === $sender);
        $relayFrom = $probe->meta[PageHandoffIdentity::META_RELAY_FROM] ?? null;
        $relayStart = $probe->meta[PageHandoffIdentity::META_RELAY_START] ?? null;
        $relayOrder = PageHandoffIdentity::relayOrder($probe->meta);
        $workerOrder = PageHandoffIdentity::workerOrder($probe->meta);
        if ($preliminary && ($sender === null || $expiry !== null || !is_string($relayStart) || $relayStart === ''
            || $workerOrder === null || !$workerOrder->equals($relayOrder))) {
            return;
        }
        if (!$preliminary && $relayStart !== null) {
            return;
        }
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        if (!$current()) {
            return;
        }
        if ($expiry !== null) {
            $pending = $this->pendingPageIndex()->get($acceptKey, $expiry);
            $client = $this->deliveryClient($dispatch, $acceptKey);
            if ($client?->isCurrentPageSubscription($request->page, $expiry) === true
                && $client->isDeliveryPending($request->page, $expiry)
                && $pending?->handoff && !$pending->awaitsRecovery && $pending->page === $request->page
                && self::samePageParams($pending->params, $request->params) && $pending->identity == $identity
                && $pending->agentId === $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex)
                && $this->matchesPageHandoffExpirySender($pending, $replyNode, $relayFrom, $relayOrder, $workerOrder, $sender)) {
                $this->completeExpiredPageHandoff($client, $pending);
            }
            return;
        }

        $eligible = fn (): ?PendingPageDelivery => $this->eligiblePageHandoff(
            $dispatch, $request, $identity, $agentType, $agentIndex, $replyNode, $sender, $relayFrom, $relayOrder, $workerOrder, $relayStart,
        );
        $answer = static function (bool $granted) use ($preliminary, $identity, $request, $challenge, $workerOrder): SignalDTO {
            if ($preliminary) {
                return $identity->relayReply($request, $workerOrder, $challenge, $granted);
            }
            return new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS),
                new SignalName($request->page),
                $request,
                [
                    ...$identity->toMeta(),
                    PageHandoffIdentity::META_CHALLENGE => $challenge,
                    PageHandoffIdentity::META_PROOF => $granted ? PageHandoffIdentity::GRANTED : PageHandoffIdentity::REFUSED,
                    ...($granted && $workerOrder !== null ? [PageHandoffIdentity::META_WORKER_ORDER => $workerOrder->toArray()] : []),
                ],
            );
        };
        $commit = function (PendingPageDelivery $pending) use ($preliminary, $replyNode, $sender, $workerOrder): void {
            $subscription = Hilos::$sr->pageSubscription($pending->acceptKey);
            if ($preliminary) {
                if ($subscription->releaseAddress->forwardedBy === null) {
                    $subscription->releaseAddress = new PageReleaseAddress(
                        $replyNode, $sender->remoteStart, $pending->agentId, $subscription->releaseAddress, $workerOrder,
                    );
                }
            } elseif ($pending->nodeId !== $replyNode) {
                $moved = new PendingPageDelivery(
                    $pending->acceptKey, $pending->page, $pending->deliveryId, $pending->params, $pending->agentId,
                    $replyNode, handoff: true, identity: $pending->identity, placementOrder: $workerOrder,
                );
                $moved->handoffRequest = $pending->handoffRequest;
                $this->signalDispatcher()->recordPendingPageDelivery($moved);
                $subscription->handoffServingNode = $replyNode;
                if ($replyNode !== null) {
                    $subscription->releaseAddress->workerGrantSourceId = $this->pendingPageIndex()->sourceId($moved);
                }
            }
        };
        if ($replyNode === null) {
            $pending = $eligible();
            if ($pending !== null) {
                $commit($pending);
            }
            $this->deliverSignalToAgentInDispatch($dispatch, $agentType, $agentIndex, $answer($pending !== null));
            return;
        }
        if ($peer === null) {
            return;
        }
        yield from $peer->addressedDelivery($replyNode, function () use (
            $peer, $current, $replyNode, $agentType, $agentIndex, $eligible, $answer, $commit, $preliminary,
        ): void {
            if (!$current()) {
                return;
            }
            $decline = static function () use ($peer, $current, $replyNode, $agentType, $agentIndex, $answer): void {
                if ($current()) {
                    $peer->sendSignalToNode($replyNode, $agentType, $agentIndex, $answer(false), mayAdmit: $current);
                }
            };
            $pending = $eligible();
            if ($pending === null) {
                $decline();
                return;
            }
            $permit = function () use ($current, $eligible, $pending, $decline): bool {
                if (!$current()) {
                    return false;
                }
                if ($eligible() === $pending) {
                    return true;
                }
                $this->queueSignalEffectInDispatch(static function () use ($decline): Generator {
                    yield;
                    $decline();
                }, null, defer: true);
                return false;
            };
            $signal = $answer(true);
            $sourceId = $this->pendingPageIndex()->sourceId($pending);
            if (!$peer->sendSignalToNode($replyNode, $agentType, $agentIndex, $signal, mayAdmit: $permit,
                positionAssigned: static fn () => $commit($pending)) && !$preliminary) {
                $this->answerRemotePageRefusal($signal, $sourceId);
            }
        });
    }

    /**
     * @param SignalDispatch $dispatch Socket lookup captured for this question
     * @param WebSocketPageSubscribeSignalDTO $request Original opening
     * @param PageHandoffIdentity $identity Identity expected by the recipient
     * @param string $agentType Receiving agent
     * @param ?string $agentIndex Receiving instance
     * @param ?string $replyNode Authenticated recipient, null for a local worker
     * @param ?PeerNodeSession $sender Direct session of the question
     * @param mixed $relayFrom Original remote holder of the request
     * @param ?PlacementId $relayOrder Order that moved the request
     * @param ?PlacementId $workerOrder Order of the receiving execution
     * @param ?string $relayStart Original holder's start for a preliminary question
     * @param ?PageRelayAttempt $local Local preliminary attempt when the socket owns the worker
     * @return ?PendingPageDelivery Exact unexpired registration that may still grant this request
     * @throws EnvException When placement configuration cannot be read
     * @throws ClusterConfigurationException When the socket node is misconfigured
     * @throws ClusterDisabledException When the socket node loses its identity
     */
    private function eligiblePageHandoff(
        SignalDispatch $dispatch, WebSocketPageSubscribeSignalDTO $request, PageHandoffIdentity $identity,
        string $agentType, ?string $agentIndex, ?string $replyNode, ?PeerNodeSession $sender, mixed $relayFrom,
        ?PlacementId $relayOrder, ?PlacementId $workerOrder, ?string $relayStart, ?PageRelayAttempt $local = null,
    ): ?PendingPageDelivery {
        $key = $request->acceptKey;
        $subscription = Hilos::$sr->pageSubscription($key);
        $client = $this->deliveryClient($dispatch, $key);
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($key, $request->deliveryId);
        if ($subscription?->deliveryId !== $request->deliveryId || $subscription->page !== $request->page
            || $subscription->agentType !== $agentType || $subscription->agentIndex !== $agentIndex
            || $client?->isCurrentPageSubscription($request->page, $request->deliveryId) !== true
            || !$client->isDeliveryPending($request->page, $request->deliveryId)
            || !$pending?->handoff || $pending->awaitsRecovery || $pages->holdsNodeRecovery($pending)
            || ($sourceId = $pages->sourceId($pending)) === null || $pages->hasNodeRefusal($sourceId)
            || $pending->agentId !== $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex)
            || $pending->page !== $request->page || !self::samePageParams($pending->params, $request->params)
            || $pending->identity != $identity || $identity != PageHandoffIdentity::current($key)) {
            return null;
        }
        if ($client->isPageHandoffDue($request->deliveryId)) {
            $client->expireDuePageHandoff();
            return null;
        }
        $address = $subscription->releaseAddress;
        if ($address?->issued) {
            return null;
        }
        if ($relayStart !== null || $relayFrom !== null || $address?->forwardedBy !== null) {
            $original = $address?->forwardedBy ?? $address;
            if ($original === null || $original->issued || $original->nodeId !== $relayFrom || $original->agentId !== $pending->agentId
                || !self::samePageParams($subscription->params, $request->params)
                || $pending->handoffRequest?->toArray() !== $request->toArray() || $workerOrder === null || !$workerOrder->equals($relayOrder)
                || ($relayStart !== null && ($original->remoteStart !== $relayStart || $pending->nodeId !== $relayFrom))) {
                return null;
            }
            if ($address->forwardedBy !== null) {
                if (!$address->isRelayRecipient($replyNode, $sender, $workerOrder)
                    || ($local !== null && $address->localOpening !== $local->opening)
                    || ($local === null && $replyNode === null && !$this->ownsRelayOpening($address->localOpening))) {
                    return null;
                }
            } elseif ($relayStart === null || ($sender === null && $local === null)) {
                return null;
            }
        }
        return $this->permitsPageHandoffProbe($pending, $agentType, $agentIndex, $replyNode, $relayFrom, $relayOrder, $workerOrder)
            ? $pending : null;
    }

    /**
     * An expiry can end the exact historical attempt even when its giver can no longer grant it.
     * The linked node either owns that ledger address or received the request from that address.
     *
     * @param PendingPageDelivery $pending Exact live request on the socket
     * @param ?string $replyNode Authenticated reporting node, absent for a local worker
     * @param mixed $relayFrom Prior holder stamped at the authenticated relay ingress
     * @param ?PlacementId $relayOrder Original order that carried the request across the relay
     * @param ?PlacementId $workerOrder Order under which the concrete worker received it
     * @param ?PeerNodeSession $sender Direct session of a remote worker's report
     * @return bool Whether this report names the outstanding wait without changing its address
     */
    private function matchesPageHandoffExpirySender(
        PendingPageDelivery $pending, ?string $replyNode, mixed $relayFrom, ?PlacementId $relayOrder, ?PlacementId $workerOrder,
        ?PeerNodeSession $sender = null,
    ): bool {
        $subscription = Hilos::$sr->pageSubscription($pending->acceptKey);
        $address = $subscription?->deliveryId === $pending->deliveryId ? $subscription->releaseAddress : null;
        if ($address?->forwardedBy !== null) {
            return $address->forwardedBy->nodeId === $relayFrom && $workerOrder?->equals($relayOrder)
                && $address->isRelayRecipient($replyNode, $sender, $workerOrder);
        }

        return $pending->nodeId === $replyNode && ($pending->placementOrder === null || $pending->placementOrder->equals($workerOrder));
    }

    /**
     * Releases a proven expiry as a single refusal while preserving adjacent application frames.
     *
     * @param WebSocketClient $client Socket holding the exact expired request
     * @param PendingPageDelivery $pending Ledger entry whose worker exhausted its deadline
     * @throws Throwable When the refusal cannot be prepared, the hold released, or socket work rearmed
     */
    private function completeExpiredPageHandoff(WebSocketClient $client, PendingPageDelivery $pending): void
    {
        $this->settleExpiredPageHandoff($pending);
        $message = null;
        if ($pending->identity !== null) {
            $client->bindPageDeliveryIdentity($pending->deliveryId, $pending->identity);
        }
        if ($client->hasCurrentPageDeliveryIdentity($pending->identity)) {
            $message = $this->prepareSignalFrame(new SignalDTO(
                new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
                new WebSocketSignalData(PageSubscriptionErrorSignalData::forStatus(
                    page: $pending->page,
                    httpCode: HttpConstants::HTTP_SERVICE_UNAVAILABLE,
                    errorCode: self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE,
                ), targetAcceptKey: $pending->acceptKey),
                [
                    WebSocketPageSubscribeSignalDTO::PAGE => $pending->page,
                    WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $pending->deliveryId,
                ],
            ));
        } else {
            $client->notePageDeliveryIdentityLost();
        }
        $client->expirePageDelivery($pending->page, $pending->deliveryId, $message);
        Hilos::$sr?->leavePageScopedLocalGroup($pending->acceptKey, $pending->page, $pending->deliveryId);
    }

    /**
     * @param PendingPageDelivery $pending Socket's last certified serving address
     */
    private function releaseExpiredPageHandoff(PendingPageDelivery $pending): void
    {
        $agent = AgentId::fromId($pending->agentId);
        $this->sendPageHandoffRelease(
            $agent->type, $agent->index, $pending->nodeId, $pending->acceptKey, $pending->page, $pending->deliveryId,
        );
    }

    /**
     * @param string $agentType Historical owner type
     * @param ?string $agentIndex Historical owner index
     * @param ?string $nodeId Historical peer, or null for the local worker path
     * @param string $acceptKey Connection that held the subscription
     * @param string $page Original page
     * @param string $deliveryId Original token
     */
    private function sendPageHandoffRelease(
        string $agentType, ?string $agentIndex, ?string $nodeId, string $acceptKey, string $page, string $deliveryId,
    ): void {
        try {
            $subscription = Hilos::$sr->pageSubscription($acceptKey);
            if ($subscription?->deliveryId === $deliveryId && $subscription->page === $page
                && $subscription->releaseAddress?->forwardedBy !== null) {
                $this->publishPageRelease(new PageSubscriptionContext(Hilos::$sr, $acceptKey, $subscription));
                return;
            }
            $release = $this->pageHandoffRelease($acceptKey, $page, $deliveryId);
            if ($nodeId !== null) {
                $this->findPeerServer()?->sendSignalToNode($nodeId, $agentType, $agentIndex, $release);
                return;
            }
            $this->releaseLocalPageDelivery($agentType, $agentIndex, $release, $release->data, $deliveryId);
        } catch (Throwable $failure) {
            Logger::error('Serving page handoff release failed with ' . $failure::class);
        }
    }

    /**
     * Finish the attempt on this master or at its already-started local holder.
     * A stopped holder's worker retires its exact mirror when it handles the stop.
     *
     * @param string $agentType Historical owner type
     * @param ?string $agentIndex Historical owner index
     * @param SignalDTO $signal Addressed unsubscribe envelope
     * @param WebSocketPageUnsubscribeSignalDTO $request Unsubscribe carried by the envelope
     * @param string $deliveryId Original token
     * @throws Throwable When the historical hold or worker delivery fails
     */
    private function releaseLocalPageDelivery(
        string $agentType, ?string $agentIndex, SignalDTO $signal, WebSocketPageUnsubscribeSignalDTO $request, string $deliveryId,
    ): void {
        $agentId = $this->agentManagerDaemon->buildAgentId($agentType, $agentIndex);
        $pending = $this->pendingPageIndex()->get($request->acceptKey, $deliveryId);
        if ($pending !== null && $pending->nodeId === null && $pending->agentId === $agentId
            && $pending->page === ($request->page ?? $signal->signalName->getName())) {
            $stillHeld = $pending->handoff && $this->agentSignalHolds()->pageDeliveryHold($pending) !== null;
            $this->settlePendingPageDelivery($pending);
            if ($stillHeld) {
                return;
            }
        }
        $workers = $this->findWorkerServer();
        if ($this->agentManagerDaemon->isAgentStarted($agentId)) {
            $workers?->sendSignalToAgent($agentType, $agentIndex, new DaemonAgentMessageDTO($agentId, $signal));
        } else {
            $workers?->releaseRestartPageMirror(new DaemonAgentMessageDTO($agentId, $signal));
        }
    }

    /**
     * @param string $acceptKey Connection that held the subscription
     * @param string $page Original page
     * @param ?string $deliveryId Original token, absent for a legacy subscription
     * @return SignalDTO Addressed release that can never remove a replacement token
     * @throws InvalidArgumentException When the original page cannot name the release
     */
    private function pageHandoffRelease(string $acceptKey, string $page, ?string $deliveryId): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
            new SignalName($page),
            new WebSocketPageUnsubscribeSignalDTO(acceptKey: $acceptKey),
            $deliveryId === null ? [] : [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $deliveryId],
        );
    }

    /**
     * @param PendingPageDelivery $pending Exact expiry on the worker's master or the socket master
     */
    private function settleExpiredPageHandoff(PendingPageDelivery $pending): void
    {
        try {
            $this->settlePendingPageDelivery($pending);
        } catch (Throwable $failure) {
            // The ledger and hold indexes have retired. A disposal failure must leave
            // the report free to reach the socket and release its application hold.
            Logger::error('Page handoff expiry cleanup failed with ' . $failure::class);
        }
    }

    /**
     * @param PendingPageDelivery $pending Socket's original selected address
     * @param string $agentType Logical source of the probe
     * @param ?string $agentIndex Logical source index
     * @param ?string $replyNode Node authenticated by the peer link, or null for the local worker
     * @param mixed $relayFrom Node that relayed the addressed handoff, if any
     * @param ?PlacementId $relayOrder Order that confirmed the relayed destination
     * @param ?PlacementId $workerOrder Order stamped when this attempt was handed to the serving worker
     * @return bool Whether this holder may claim the original attempt
     * @throws EnvException When the placement lookup reads invalid cluster configuration
     * @throws ClusterConfigurationException When the local socket node is misconfigured
     * @throws ClusterDisabledException When the local socket node loses its identity
     */
    private function permitsPageHandoffProbe(
        PendingPageDelivery $pending,
        string $agentType,
        ?string $agentIndex,
        ?string $replyNode,
        mixed $relayFrom,
        ?PlacementId $relayOrder,
        ?PlacementId $workerOrder,
    ): bool {
        $placement = self::pageHandoffPlacement($agentType);
        $sameNode = $pending->nodeId === $replyNode;
        if ($placement === null) {
            $address = Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex));
            return $sameNode && ($replyNode === null
                ? $address instanceof AgentDestination && $this->agentManagerDaemon->isAgentStarted($pending->agentId)
                : $address instanceof RemoteAgentDestination && $address->nodeId === $replyNode);
        }

        $expected = $sameNode ? $pending->placementOrder : $relayOrder;
        if ($workerOrder === null || ($expected !== null && !$workerOrder->equals($expected))
            || (!$sameNode && ($pending->nodeId === null || $relayFrom !== $pending->nodeId || $relayOrder === null))) {
            return false;
        }

        if ($replyNode === null) {
            return $this->agentManagerDaemon->isAgentStarted($pending->agentId)
                && $workerOrder->equals($placement->confirmedLocalWorkerOrder($pending->agentId));
        }

        return $placement->permitsWorkerRelay($pending->agentId, $replyNode, $workerOrder);
    }

    /**
     * @param string $agentId Logical owner addressed by the handoff grant
     * @param SignalDTO $signal Grant carried to the worker
     * @return bool Whether the serving node still has authority to start writing the grant
     */
    public static function isCurrentPageHandoffGrant(string $agentId, SignalDTO $signal): bool
    {
        $agent = AgentId::fromId($agentId);
        $placement = self::pageHandoffPlacement($agent->type);
        if ($placement === null) {
            return !isset($signal->meta[PageHandoffIdentity::META_WORKER_ORDER])
                && self::isLocalPageHandoffOwner($agent->type, $agent->index);
        }

        return PageHandoffIdentity::workerOrder($signal->meta)?->equals($placement->confirmedLocalWorkerOrder($agentId)) === true;
    }

    /**
     * @param string $agentType Type of the handoff owner
     * @param ?string $agentIndex Index of the handoff owner
     * @return bool Whether the placement route still addresses this node
     */
    private static function isLocalPageHandoffOwner(string $agentType, ?string $agentIndex): bool
    {
        try {
            return Hilos::$sr->placeAgentDestination(new AgentDestination($agentType, $agentIndex)) instanceof AgentDestination;
        } catch (EnvException $failure) {
            Logger::warning('Could not verify page grant placement: ' . $failure::class);
            return false;
        }
    }

    /**
     * @param string $agentType Type of the handoff owner
     * @return ?ClusterPlacement Coordinator when this agent follows an explicit cluster placement order
     */
    private static function pageHandoffPlacement(string $agentType): ?ClusterPlacement
    {
        return AgentRegistry::placement(Hilos::appClass()::AGENTS[$agentType] ?? null) === AgentPlacement::POLICY
            ? Hilos::$cluster?->placement() : null;
    }

    /**
     * @param PendingPageDelivery $pending Exact pending entry at worker handoff
     * @param ?PageRelayAttempt $relay Direct grant selected for this IPC line
     * @return ?Closure(): bool First-byte permission for an authenticated peer opening
     */
    private function pageOpeningWritePermission(PendingPageDelivery $pending, ?PageRelayAttempt $relay = null): ?Closure
    {
        $opening = $pending->peerOpening;
        $relay ??= $opening?->relay;
        if ($relay === null) {
            return $opening === null ? null : static fn (): bool => !$opening->isRevoked();
        }
        $opening = $relay->opening;
        $challenge = $relay->challenge;
        return function () use ($opening, $challenge, $pending): bool {
            $attempt = $opening->relay;
            if ($attempt === null || !$attempt->granted || $attempt->challenge !== $challenge) {
                return false;
            }
            $peer = $this->findPeerServer();
            if (!$attempt->active() || !$this->currentRelayWorker($attempt) || $pending->awaitsRecovery
                || $this->pendingPageIndex()->get($opening->acceptKey, $opening->deliveryId) !== $pending
                || $attempt->sender->announcedLeave || $peer?->pageDeliverySession($attempt->sender->nodeId) !== $attempt->sender) {
                $opening->release();
                return false;
            }
            if ($attempt->local) {
                $dispatch = $this->directSignalDispatch($attempt->frame->signal);
                if ($this->eligiblePageHandoff(
                    $dispatch, $attempt->request, $attempt->identity, $attempt->frame->agentType, $attempt->frame->agentIndex,
                    null, null, $attempt->sender->nodeId, $attempt->order, $attempt->order, $attempt->sender->remoteStart, $attempt,
                ) !== $pending) {
                    $opening->release();
                    return false;
                }
                return true;
            }
            $socket = $peer->pageDeliverySession($opening->originNode);
            if ($attempt->socket->session->endReason() === PeerSessionEndReason::NewStart
                || ($socket !== null && ($socket->remoteStart !== $opening->originStart || $socket->announcedLeave))) {
                $opening->release();
                return false;
            }
            // A new session of the same process resumes this attempt with another challenge.
            return $socket === $attempt->socket;
        };
    }
}
