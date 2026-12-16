<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Hilos;
use Hilos\Runtime\RtStaleness;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecovery;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecoveryBasis;
use Hilos\Socket\WebSocket\Delivery\PolicyPageRecoverySource;
use Hilos\Socket\WebSocket\Delivery\RelayedPageRecovery;
use Hilos\Utils\Logger;
use Throwable;
use WeakReference;

trait TerminalPageRecoveryTrait
{
    /**
     * @param SignalDispatch $dispatch Original recovery lifetime
     * @param WebSocketClient $client Live socket holding the exact attempt
     * @param string $page Original request page
     * @param array<string, mixed> $params Original request params carried by a handoff control
     * @param string $deliveryId Socket token that the serving master is recovering
     * @param ?PageReturnAdmission $admission Proven return to the original opening
     * @param bool $requiresRequest Whether the frame explicitly requires its original request to be pending
     * @param bool $relayedOrdinary Whether this came through the existing residual relay path
     * @param bool $addressedPlacementReturn Whether the original peer returned the exact pending attempt from its placement FIFO
     * @param bool $waitingOnPlacement Whether this exact return has already entered the placement wait
     * @param bool $localLoss Whether the socket master is settling an address lost locally
     * @param bool $afterOpeningControl Whether action admission found a confirmed replacement after the first control started
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the socket handshake is incomplete
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    private function acceptTerminalPageRecovery(
        SignalDispatch $dispatch, WebSocketClient $client, string $page, array $params, string $deliveryId,
        ?PageReturnAdmission $admission = null, bool $requiresRequest = true, bool $relayedOrdinary = false,
        bool $addressedPlacementReturn = false, bool $waitingOnPlacement = false, bool $localLoss = false, bool $afterOpeningControl = false,
    ): void {
        $acceptKey = $client->acceptKey;
        $pages = $this->pendingPageIndex();
        $pending = $pages->get($acceptKey, $deliveryId);
        $request = $client->pendingPageDeliveryRequest($page, $deliveryId);
        $session = $admission?->peer->session;
        $policySettlement = $addressedPlacementReturn ? $admission?->policySettlement : null;
        $pendingOrdinary = $request !== null && $pending?->handoff === false && $pending->page === $page && $pending->nodeId !== null;
        $addressedOrdinary = $pendingOrdinary && $admission !== null
            && $pending->nodeId === $session->nodeId && $pending->agentId === $admission->agentId;
        if ($admission !== null && ($admission->page !== $page || ($afterOpeningControl && !$admission->matchesIdentity($acceptKey)))) {
            return;
        }
        if ($policySettlement !== null && (($policySettlement->currentParams)() === null
            || !$admission->admitsRecovery(true, openingOnly: true))) {
            return;
        }
        $policy = $pendingOrdinary
            && AgentRegistry::placement(Hilos::appClass()::AGENTS[AgentId::fromId($pending->agentId)->type] ?? null) === AgentPlacement::POLICY;
        $localPolicyLoss = $localLoss && $policy;
        $nodeUpdate = $request instanceof WebSocketPageUpdateSubscriptionSignalDTO && $pending?->handoff === false
            && $client->isAcceptedNodePageUpdate($page, $deliveryId);
        $latest = ($admission !== null && !$pending?->handoff) || ($policy && ($relayedOrdinary || $localLoss))
            ? $client->isAcceptedPageDelivery($deliveryId) : ($nodeUpdate || $client->isLatestPageDelivery($deliveryId));
        if (($request === null && $policySettlement === null && ($requiresRequest || $admission === null || !$latest))
            || ($pending?->handoff && !self::samePageParams($request?->params, $params))) {
            return;
        }

        $placement = $policy || $policySettlement !== null ? Hilos::$cluster?->placement() : null;
        $addressedOrdinary = $addressedOrdinary || $policySettlement !== null;
        $agentId = $pending?->agentId ?? $admission?->agentId;
        $nodeId = $pending?->nodeId ?? $policySettlement?->nodeId;
        $order = $addressedOrdinary ? $admission->placementOrder : null;
        $replacement = $order !== null
            && $placement?->hasConfirmedWorkerReplacement($agentId, $nodeId, $order, $addressedPlacementReturn) === true;
        $admitsAddress = $admission?->admitsRecovery(
            $addressedOrdinary, openingOnly: $replacement && ($addressedPlacementReturn || $afterOpeningControl),
        );
        $awaitingPlacement = $admission !== null && (!$admitsAddress || ($waitingOnPlacement && !$replacement));
        if ($awaitingPlacement && ($placement === null || $order === null || !$admission->admitsRecovery(true, openingOnly: true)
            || (!$waitingOnPlacement && !$addressedPlacementReturn
                && !$placement->hasWorkerReplacementCandidate($agentId, $nodeId, $order)))) {
            return;
        }
        $moved = $order !== null && $placement !== null && ($addressedPlacementReturn || $replacement);
        $sourceId = $policySettlement?->sourceId ?? ($pending === null ? null : $pages->sourceId($pending));
        $boundary = $sourceId === null ? null : $pages->blockingNodeAddress($nodeId, $sourceId);
        $subscribe = $request instanceof WebSocketPageSubscribeSignalDTO ? $request : null;
        $action = $moved ? $client->markActionPageReturned($page, $deliveryId, $agentId, $policySettlement?->action) : null;
        $relayAction = !$moved && !$awaitingPlacement && $policy && $relayedOrdinary
            ? $client->markActionPageReturned($page, $deliveryId, $pending->agentId) : null;

        $openingRecovery = $client->pageOpeningRecovery($page);
        $hasOpeningRecovery = $openingRecovery !== null && !$openingRecovery->started
            && ($openingRecovery->hasLiveBasis() || $openingRecovery->policy !== null);
        $recovery = null;
        if ($admission !== null && ($latest || $subscribe !== null || $hasOpeningRecovery || ($openingRecovery?->started && $action !== null))) {
            $currentParams = $policySettlement?->currentParams
                ?? $this->canceledPageRecoveryParams($client, $page, $subscribe, $admission, sharedOpening: true);
            $ready = !$awaitingPlacement && $boundary === null;
            if ($currentParams !== null) {
                if (!$ready && $policySettlement === null) {
                    $socket = WeakReference::create($client);
                    $currentParams = static fn (): ?array => $pages->candidate($sourceId) === $pending
                        && $socket->get()?->isDeliveryPending($page, $deliveryId) ? $currentParams() : null;
                }
                $recovery = $client->rememberPageOpeningRecovery(
                    $page, new PageOpeningRecoveryBasis($deliveryId, $session->nodeId, $session, $sourceId, $currentParams, $action), $ready,
                );
            }
        }
        if ($awaitingPlacement || $boundary !== null) {
            $socket = WeakReference::create($client);
            $waitingOnPlacement = $waitingOnPlacement || $awaitingPlacement;
            $resume = function (SignalDispatch $retry) use (
                $pages, $sourceId, $acceptKey, $socket, $page, $params, $deliveryId, $admission, $requiresRequest, $relayedOrdinary,
                $addressedPlacementReturn, $waitingOnPlacement, $localLoss, $afterOpeningControl, $policySettlement,
            ): Generator {
                yield from $this->resolveSignalEffectClient($retry, $acceptKey);
                $client = $this->deliveryClient($retry, $acceptKey);
                if (($policySettlement !== null || $pages->candidate($sourceId) !== null
                        || (!$waitingOnPlacement && !$requiresRequest && $admission !== null))
                    && $client !== null && $client === $socket->get()) {
                    $this->acceptTerminalPageRecovery(
                        $retry, $client, $page, $params, $deliveryId, $admission, $requiresRequest, $relayedOrdinary,
                        $addressedPlacementReturn, $waitingOnPlacement, $localLoss, $afterOpeningControl,
                    );
                }
            };
            if ($awaitingPlacement) {
                $pages->deferRecoveryUntilPlacement($sourceId, $acceptKey, $admission, $resume);
            } else {
                $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume, $session);
            }
            return;
        }

        if ($admission === null && $relayedOrdinary && $pendingOrdinary) {
            $ready = $latest || ($policy && $hasOpeningRecovery);
            if ($ready || ($subscribe !== null && $relayAction !== null)) {
                $relayParams = $this->canceledPageRecoveryParams($client, $page, $subscribe, null, sharedOpening: true);
                if ($relayParams !== null) {
                    $recovery = $client->rememberRelayedPageRecovery(
                        $page, $deliveryId, $pending->nodeId, $sourceId, $relayParams, $relayAction, $ready,
                    );
                }
            }
        } elseif ($localPolicyLoss && ($latest || $hasOpeningRecovery)) {
            $localParams = $this->canceledPageRecoveryParams($client, $page, $subscribe, null, sharedOpening: true);
            if ($localParams !== null) {
                $recovery = $client->rememberPageOpeningRecovery(
                    $page, new PageOpeningRecoveryBasis($deliveryId, $pending->nodeId, null, $sourceId, $localParams, null), ready: true,
                );
            }
        }
        $currentParams = $admission === null && !$localPolicyLoss && $latest && (!$hasOpeningRecovery || $nodeUpdate) && $recovery === null
            ? $this->canceledPageRecoveryParams($client, $page, $subscribe, null) : null;
        if ($request !== null) {
            $client->cancelDelivery($page, $deliveryId);
        }
        if ($pending?->page === $page && $sourceId !== null && $pages->candidate($sourceId) === $pending) {
            $this->settlePendingPageDelivery($pending);
        }
        $this->wakeCanceledPageRecovery($dispatch, $acceptKey, $page);
        if ($recovery !== null) {
            $this->admitOpeningRecovery($dispatch, $client, $recovery);
        } elseif ($currentParams !== null) {
            $this->sendCanceledPageRecovery($dispatch, $client, $page, $deliveryId, $currentParams, $sourceId, $pending?->nodeId);
        }
    }

    /**
     * @param WebSocketClient $client Socket where the opening was admitted
     * @param string $page Page of the canceled request
     * @param ?WebSocketPageSubscribeSignalDTO $subscribe Original full request when the router has yet to register it
     * @param ?PageReturnAdmission $admission Original addressed return whose authority has already been checked
     * @param bool $sharedOpening Whether the accepted recovery can outlive ordinary page publication
     * @return ?Closure(): ?array<string, mixed> Live full parameters for the same opening, identity and address
     */
    private function canceledPageRecoveryParams(
        WebSocketClient $client, string $page, ?WebSocketPageSubscribeSignalDTO $subscribe, ?PageReturnAdmission $admission,
        bool $sharedOpening = false,
    ): ?Closure {
        $router = Hilos::$sr;
        $acceptKey = $client->acceptKey;
        $registration = $router?->pageSubscription($acceptKey);
        $opening = $client->pageOpeningId($page) ?? ($sharedOpening ? $client->pageOpeningRecovery($page)?->openingId : null);
        if ($opening === null || ($registration === null ? $subscribe?->deliveryId !== $opening : $registration->page !== $page)) {
            return null;
        }
        $original = $registration === null ? null : new PageSubscriptionContext($router, $acceptKey, $registration);
        $address = $original === null && $subscribe !== null && $router !== null
            ? $this->settledPageAgentAddress($page, $acceptKey, $subscribe->params) : null;
        $agentType = $original === null ? ($address?->agentType ?? $router?->getPageSubscriptionAgentType($page)) : null;
        $socket = WeakReference::create($client);
        $identity = $client->pageConnectionIdentity();
        $freshness = $admission !== null || $identity->handoff === null ? null : RtStaleness::retainFreshness(
            $identity->handoff->collectionKey, $acceptKey, $this->agentManagerDaemon->rtReplicaOriginMap(),
        );

        return static function () use (
            $socket, $router, $acceptKey, $page, $opening, $original, $subscribe, $admission,
            $identity, $freshness, $address, $agentType, $sharedOpening,
        ): ?array {
            $client = $socket->get();
            if ($client?->getSocket() === null || $client->shouldClose()) {
                return null;
            }
            if ($admission !== null) {
                // The accepted return owns this opening after its exact request token was consumed.
                if (!$admission->matchesIdentity($acceptKey) || !($admission->current)(true, true)) {
                    return null;
                }
            } elseif (!($sharedOpening ? $client->ownsPageRecoveryOpening($page, $opening)
                : $client->isCurrentPageSubscription($page, $opening))
                || $identity !== $client->pageConnectionIdentity() || !($freshness?->isCurrent() ?? true)) {
                return null;
            }
            if ($original !== null) {
                return $original->currentRecoveryRegistration()?->params;
            }
            if (Hilos::$sr !== $router) {
                return null;
            }
            $registered = $router?->pageSubscription($acceptKey);
            if ($registered === null) {
                return $subscribe?->params;
            }
            $registeredType = $registered->agentType ?? ($address === null ? $router?->getPageSubscriptionAgentType($page) : null);
            return $registered->page === $page && $registered->socketDeliveryId === $opening
                && $registeredType === $agentType && $registered->agentIndex === $address?->agentIndex
                && $registered->agentNode === $address?->agentNode && $registered->admitsPageAnswer($acceptKey)
                ? $registered->params : null;
        };
    }

    /**
     * @param SignalDispatch $dispatch Fact ending the current attempt
     * @param WebSocketClient $client Socket of the exact opening
     * @param PageOpeningRecovery $recovery Shared obligation of its still-live returns
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the socket handshake is incomplete
     */
    private function admitOpeningRecovery(SignalDispatch $dispatch, WebSocketClient $client, PageOpeningRecovery $recovery): void
    {
        $page = $recovery->page;
        $acceptKey = $client->acceptKey;
        if ($client->pageOpeningRecovery($page) !== $recovery || $recovery->enqueued || $recovery->started) {
            return;
        }
        $deliveryId = $client->latestPageDeliveryId();
        if ($deliveryId === null) {
            return;
        }
        $socket = WeakReference::create($client);
        $resume = function (SignalDispatch $retry) use ($socket, $acceptKey, $recovery): Generator {
            yield from $this->resolveSignalEffectClient($retry, $acceptKey);
            $client = $this->deliveryClient($retry, $acceptKey);
            if ($client !== null && $client === $socket->get()) {
                if ($recovery->enqueued) {
                    $client->wakePageRecoveryWriter($recovery);
                } else {
                    $this->admitOpeningRecovery($retry, $client, $recovery);
                }
            }
        };
        $pages = $this->pendingPageIndex();
        [$source, $boundaries] = $recovery->readySource($pages, $client);
        $params = $source === null ? null : ($source->currentParams)();
        if ($params === null) {
            foreach ($boundaries as $boundary) {
                $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume);
            }
            return;
        }
        if ($pages->hasPage($acceptKey, $page) || $client->hasPendingDeliveries($page)) {
            $pages->deferRecoveryUntilCompletion($acceptKey, $page, $recovery->openingId, $resume, null);
            return;
        }
        $pages->takeCompletionRecovery($acceptKey, $page);
        $nodeUpdateDeliveryId = $client->openingRecoveryNodeUpdateId($recovery, $source);
        if ($client->nodeRecoveryMatchesOpeningSource($recovery, $nodeUpdateDeliveryId, $params)) {
            return;
        }
        try {
            $message = $this->prepareSignalFrame(self::terminalPageRecoverySignal($acceptKey, $page, $params));
            if ($message !== null) {
                $relay = $source instanceof RelayedPageRecovery ? $source : null;
                $recovery->writerSource = $this->openingRecoveryWriter($pages, $resume);
                $client->sendPageRecovery($page, $deliveryId, $message, $recovery, $relay);
                if ($recovery->enqueued) {
                    $recovery->queuedNodeUpdateDeliveryId = $nodeUpdateDeliveryId;
                }
            }
        } catch (InvalidFormatException $failure) {
            Logger::error("Failed to prepare recovery for acceptKey {$acceptKey}: " . $failure->getMessage());
            $this->queueSignalEffectInDispatch($resume, $dispatch, defer: true);
        }
    }

    /**
     * @param PendingPageIndex $pages Source addresses and their freeze effects
     * @param Closure(SignalDispatch): Generator<int, void> $resume Wake for the still-current frame
     * @return Closure(PageOpeningRecovery, WebSocketClient): array{
     *     PageOpeningRecoveryBasis|RelayedPageRecovery|PolicyPageRecoverySource|null, bool, ?Closure(): void
     * } Source, wait, and readmission after discarding an obsolete UPDATE position
     */
    private function openingRecoveryWriter(PendingPageIndex $pages, Closure $resume): Closure
    {
        $waiting = [];
        $readmit = fn () => $this->queueSignalEffectInDispatch($resume, null, defer: true);
        return static function (PageOpeningRecovery $recovery, WebSocketClient $client) use ($pages, $resume, $readmit, &$waiting): array {
            $queuedUpdate = $recovery->queuedNodeUpdateDeliveryId;
            [$source, $boundaries, $waitingForPolicy] = $recovery->readySource($pages, $client, $queuedUpdate);
            if ($queuedUpdate !== null && $source === null && $boundaries === []) {
                [$next] = $recovery->readySource($pages, $client);
                $params = $next === null ? null : ($next->currentParams)();
                $nextUpdate = $client->openingRecoveryNodeUpdateId($recovery, $next);
                $covered = $params !== null && $client->nodeRecoveryMatchesOpeningSource($recovery, $nextUpdate, $params);
                return [null, false, $covered ? null : $readmit];
            }
            foreach ($boundaries as $boundary) {
                if (!isset($waiting[$boundary])) {
                    $waiting[$boundary] = true;
                    $pages->deferRecoveryEffect($boundary, $client->acceptKey, $recovery->page, static function (SignalDispatch $retry) use (
                        $boundary, $resume, &$waiting,
                    ): Generator {
                        unset($waiting[$boundary]);
                        yield from $resume($retry);
                    });
                }
            }
            return [$source, $waitingForPolicy || $boundaries !== [], null];
        };
    }

    /**
     * @param SignalDispatch $dispatch Fact ending an earlier request
     * @param string $acceptKey Original connection
     * @param string $page Original open page
     */
    private function wakeCanceledPageRecovery(SignalDispatch $dispatch, string $acceptKey, string $page): void
    {
        $pages = $this->pendingPageIndex();
        if ($pages->hasPage($acceptKey, $page)) {
            return;
        }
        $resume = $pages->takeCompletionRecovery($acceptKey, $page);
        if ($resume !== null) {
            $this->queueSignalEffectInDispatch($resume, $dispatch, defer: true);
        }
    }

    /**
     * @param SignalDispatch $dispatch Fact waking the original effect
     * @param WeakReference<WebSocketClient> $socket Original physical connection
     * @param string $acceptKey Socket address
     * @param string $page Original request page
     * @param string $deliveryId Exact request removed by the partial cancellation
     * @param Closure(): ?array<string, mixed> $currentParams Full parameters under the original recovery authority
     * @param ?int $sourceId Original selected address
     * @param ?string $nodeId Node of the original selected address
     * @return Generator<int, void> Bounded exact-socket lookup and control
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the socket handshake is incomplete
     */
    private function resumeCanceledPageRecovery(
        SignalDispatch $dispatch, WeakReference $socket, string $acceptKey, string $page, string $deliveryId, Closure $currentParams,
        ?int $sourceId, ?string $nodeId,
    ): Generator {
        yield from $this->resolveSignalEffectClient($dispatch, $acceptKey);
        $client = $this->deliveryClient($dispatch, $acceptKey);
        if ($client !== null && $client === $socket->get()) {
            $this->sendCanceledPageRecovery($dispatch, $client, $page, $deliveryId, $currentParams, $sourceId, $nodeId);
        }
    }

    /**
     * @param SignalDispatch $dispatch Original effect or fact waking it
     * @param WebSocketClient $client Socket of the canceled request
     * @param string $page Original request page
     * @param string $deliveryId Original authority for the control
     * @param Closure(): ?array<string, mixed> $currentParams Full parameters under the original recovery authority
     * @param ?int $sourceId Original selected address
     * @param ?string $nodeId Node of the original selected address
     * @throws InvalidArgumentException When the recovery signal cannot be named
     * @throws InvalidStateException When the socket handshake is incomplete
     */
    private function sendCanceledPageRecovery(
        SignalDispatch $dispatch, WebSocketClient $client, string $page, string $deliveryId, Closure $currentParams,
        ?int $sourceId, ?string $nodeId,
    ): void {
        $acceptKey = $client->acceptKey;
        $pages = $this->pendingPageIndex();
        $nodeUpdate = $client->isAcceptedNodePageUpdate($page, $deliveryId);
        if ((!$nodeUpdate && !$client->isLatestPageDelivery($deliveryId)) || $pages->get($acceptKey, $deliveryId) !== null
            || $client->isDeliveryPending($page, $deliveryId)) {
            return;
        }
        $params = $currentParams();
        if ($params === null) {
            return;
        }
        $socket = WeakReference::create($client);
        $resume = fn (SignalDispatch $retry): Generator => $this->resumeCanceledPageRecovery(
            $retry, $socket, $acceptKey, $page, $deliveryId, $currentParams, $sourceId, $nodeId,
        );
        $boundary = $sourceId === null ? null : $pages->blockingNodeAddress($nodeId, $sourceId);
        if ($boundary !== null) {
            $pages->deferRecoveryEffect($boundary, $acceptKey, $page, $resume);
            return;
        }
        if ($pages->hasPage($acceptKey, $page) || $client->hasPendingDeliveries($page)) {
            $pages->deferRecoveryUntilCompletion($acceptKey, $page, $deliveryId, $resume, null);
            return;
        }
        try {
            if ($nodeUpdate && $client->hasUnstartedNodeRecoveryForUpdate($page, $deliveryId)) {
                return;
            }
            $message = $this->prepareSignalFrame(self::terminalPageRecoverySignal($acceptKey, $page, $params));
            if ($message === null) {
                return;
            }
            if ($nodeUpdate) {
                // This attempt has already settled. The binding's own recovery may still be parked.
                $client->sendNodePageUpdateRecovery($page, $deliveryId, $message);
                return;
            }
            $client->sendPageRecovery($page, $deliveryId, $message);
            $this->cancelPendingPageDeliveries($dispatch, $acceptKey, $page, cancelSocket: false);
        } catch (InvalidFormatException $failure) {
            Logger::error("Failed to prepare recovery for acceptKey {$acceptKey}: " . $failure->getMessage());
            $this->queueSignalEffectInDispatch($resume, $dispatch, defer: true);
        }
    }
}
