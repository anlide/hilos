<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecovery;
use Hilos\Socket\WebSocket\Delivery\PolicyPageRecoverySource;
use Throwable;
use WeakMap;
use WeakReference;

trait PolicyPageRecoveryTrait
{
    /** @var ?WeakMap<AgentId, PolicyPageRecoveryInterest> Work tied to the socket master's address interest */
    private ?WeakMap $policyPageInterests = null;

    /** @var array<int, AgentId> Addresses ready for their next turn, in visit order */
    private array $policyPageReady = [];

    private ?ReadyWork $policyPageWork = null;

    private ?EventLoop $policyPageLoop = null;

    private function bindPolicyPageRecovery(PageMirrorReader $reader): void
    {
        if ($this->policyPageLoop !== $this->eventLoop) {
            $this->policyPageWork?->close();
            $this->policyPageLoop = $this->eventLoop;
            $this->policyPageWork = $this->eventLoop->createReadyWork(static function (): void {
                // Visits and signal effects run in the guarded manager phase.
            });
        }
        if ($this->policyPageInterests === null) {
            $this->policyPageInterests = new WeakMap();
            $owner = WeakReference::create($this);
            $source = WeakReference::create($reader);
            $reader->setListener(static function (AgentId $address, PageMirrorProof $proof, ?int $through) use ($owner, $source): void {
                $manager = $owner->get();
                $reader = $source->get();
                if ($reader !== null && $manager?->pageMirrorReader === $reader) {
                    $manager->offerPolicyPageRecovery($address, $through);
                }
            });
        }
        if ($this->policyPageReady !== []) {
            $this->policyPageWork->markReady();
        }
    }

    private function detachPolicyPageRecovery(): void
    {
        $this->policyPageWork?->close();
        $this->policyPageWork = null;
        $this->policyPageLoop = null;
    }

    private function offerPolicyPageRecovery(AgentId $address, ?int $through): void
    {
        $interest = $this->policyPageInterests[$address] ?? null;
        if ($through !== null) {
            $interest ??= $this->policyPageInterests[$address] = new PolicyPageRecoveryInterest();
            $pages = $this->pendingPageIndex();
            $interest->pass = new PolicyPageRecoveryPass($through, $pages->sourceWatermark(), $pages->captureRegistrationAddresses());
        }
        if ($interest !== null) {
            $interest->cue();
            $this->policyPageReady[spl_object_id($address)] = $address;
            $this->policyPageWork?->markReady();
        }
    }

    private function dispatchPolicyPageRecovery(): void
    {
        $reader = $this->pageMirrorReader;
        $server = $this->findWebSocketServer();
        $this->policyPageWork?->cancel();
        if ($reader === null || $reader->router !== Hilos::$sr || $server === null || $this->policyPageWork === null) {
            return;
        }
        for ($examined = 0; $examined < self::PAGE_RECOVERY_SOCKETS_PER_PASS; ++$examined) {
            $key = array_key_first($this->policyPageReady);
            if ($key === null) {
                return;
            }
            $address = $this->policyPageReady[$key];
            unset($this->policyPageReady[$key]);
            $interest = $this->policyPageInterests[$address];
            if ($reader->router->servingPageAddress($address) !== $address || ($proof = $reader->currentProof($address)) === null) {
                continue;
            }

            try {
                if ($interest->wake?->valid() === true) {
                    $resume = $interest->wake->current();
                    $interest->wake->next();
                    $resume();
                } else {
                    $interest->wake = null;
                    $pass = $interest->pass;
                    $slot = $pass === null ? null : $reader->router->servingPageSlotAfter(
                        $address->type, $address->index, $pass->after, $pass->through,
                    );
                    if ($slot === null) {
                        $interest->pass = null;
                    } else {
                        $pass->after = $slot;
                        $acceptKey = $reader->router->servingPageAcceptKey($slot, $address->type, $address->index);
                        $target = $acceptKey === null ? null : $server->clientTarget($acceptKey);
                        $registration = $acceptKey === null ? null : $reader->router->pageSubscription($acceptKey);
                        if ($target !== null && $registration !== null) {
                            $this->queuePolicyPageRecovery($reader, $address, $slot, $target, $registration, $proof, $interest, $pass);
                        }
                    }
                }
            } catch (Throwable $failure) {
                $this->logException('Policy page recovery refused for ' . $address->type . ': ' . $failure->getMessage());
            }
            if ($interest->pass !== null || $interest->wake?->valid() === true) {
                $this->policyPageReady[$key] = $address;
            }
        }
        if ($this->policyPageReady !== []) {
            $this->policyPageWork->markReady();
        }
    }

    private function queuePolicyPageRecovery(
        PageMirrorReader $reader,
        AgentId $address,
        int $slot,
        BrowserDeliveryTarget $target,
        PageSubscription $registration,
        PageMirrorProof $offered,
        PolicyPageRecoveryInterest $interest,
        PolicyPageRecoveryPass $pass,
    ): void {
        $client = $target->getClient();
        $page = $registration->page;
        $pending = $client?->pageOpeningRecovery($page);
        $opening = $client?->pageOpeningId($page) ?? $pending?->openingId;
        if ($opening === null || $pending?->started
            || !$client->ownsPolicyPageOpening($page, $opening) || !self::needsPolicyMirror($registration, $offered)) {
            return;
        }
        $acceptKey = $client->acceptKey;
        $original = new PageSubscriptionContext($reader->router, $acceptKey, $registration);
        $guard = $this->pageRegistrationRecoveryGuard($original, $client, policyOpening: $opening);
        $transport = $target->sessionGuard($client->sessionTokenHash);
        $socket = WeakReference::create($client);
        $readerReference = WeakReference::create($reader);
        $owner = WeakReference::create($this);
        $currentParams = static function () use (
            $owner, $readerReference, $transport, $guard, $original, $address, $slot, $acceptKey, $offered,
        ): ?array {
            $reader = $readerReference->get();
            $manager = $owner->get();
            if ($reader === null || $manager?->pageMirrorReader !== $reader || !$transport() || !$guard()
                || $reader->router->servingPageAcceptKey($slot, $address->type, $address->index) !== $acceptKey) {
                return null;
            }
            $current = $original->currentRecoveryRegistration(allowTokenlessMerge: true);
            $proof = $reader->currentProof($address)?->comparisonBasis($offered) ?? $offered;
            return $current !== null && self::needsPolicyMirror($current, $proof) ? $current->params : null;
        };
        $currentProof = static function () use ($readerReference, $address, $offered): ?PageMirrorProof {
            $proof = $readerReference->get()?->currentProof($address);
            return $proof !== null && $proof->comparisonBasis($offered) === $proof ? $proof : null;
        };

        $source = new PolicyPageRecoverySource(
            $currentParams, $currentProof, ($pass->addresses)($acceptKey, $page, $pass->sourceWatermark), $interest,
        );
        $sourceReference = WeakReference::create($source);
        $source->wake = static function () use ($owner, $socket, $acceptKey, $page, $sourceReference): void {
            $manager = $owner->get();
            $source = $sourceReference->get();
            if ($manager === null || $source === null || $source->scheduled) {
                return;
            }
            $source->scheduled = true;
            $manager->queueSignalEffectInDispatch(static function (SignalDispatch $dispatch) use (
                $manager, $socket, $acceptKey, $page, $source,
            ): Generator {
                try {
                    yield from $manager->preparePolicyPageRecovery($dispatch, $socket, $acceptKey, $page, $source);
                } finally {
                    $source->scheduled = false;
                }
            }, null, defer: true);
        };
        $client->rememberPolicyPageRecovery($page, $opening, $source);
        ($source->wake)();
    }

    /** @throws Throwable When original attempt settlement or browser delivery fails */
    private function preparePolicyPageRecovery(
        SignalDispatch $dispatch, WeakReference $socket, string $acceptKey, string $page, PolicyPageRecoverySource $source,
    ): Generator {
        $client = $socket->get();
        $recovery = $client?->pageOpeningRecovery($page);
        if ($recovery === null || !self::ownsPolicyRecovery($recovery, $source)) {
            return;
        }
        $pages = $this->pendingPageIndex();
        if ($source->candidates !== null) {
            $source->addresses = yield from self::capturePageRecoveryAddresses($source->candidates);
            $source->candidates = null;
        }
        while (self::ownsPolicyRecovery($recovery, $source)) {
            $proof = ($source->currentProof)();
            if ($proof === null) {
                $source->awaitProof();
                return;
            }
            $source->forgetProofWait();
            $checked = $pages->recoveryGuardRevision($acceptKey, $page);
            $obsolete = [];
            foreach ($source->addresses as $address) {
                yield;
                if (!self::ownsPolicyRecovery($recovery, $source)) {
                    return;
                }
                if (!$proof->matches(($source->currentProof)()) || $checked !== $pages->recoveryGuardRevision($acceptKey, $page)) {
                    continue 2;
                }
                if ($address->replacedAt !== null) {
                    continue;
                }
                $boundary = $pages->blockingNodeAddress($address->nodeId, $address->sourceId);
                if ($boundary !== null) {
                    $this->deferPolicyPageRecovery($pages, $boundary, $acceptKey, $page, $source);
                    return;
                }
                $pending = $pages->candidate($address->sourceId);
                // A FULL sent to the same master can still be handled by its replacement worker.
                if ($pending?->mirrorProof?->address == $proof->address && $proof->replaces($pending->mirrorProof)
                    && ($pending->mirrorRegistration === null || $proof->nodeId !== $pending->mirrorProof->nodeId)
                    && !$pending->handoff && !$pages->hasNodeRefusal($address->sourceId)) {
                    $obsolete[$address->sourceId] = $pending;
                }
            }
            foreach ($obsolete as $sourceId => $pending) {
                yield;
                if (!self::ownsPolicyRecovery($recovery, $source)) {
                    return;
                }
                if (!$proof->matches(($source->currentProof)()) || $checked !== $pages->recoveryGuardRevision($acceptKey, $page)) {
                    continue 2;
                }
                if ($pages->candidate($sourceId) === $pending && !$pages->hasNodeRefusal($sourceId)
                    && !$recovery->hasWaitingReturn($pending->deliveryId)) {
                    $this->retainPolicyPageReturn($client, $pending, $sourceId);
                    $client->cancelDelivery($page, $pending->deliveryId);
                    $this->settlePendingPageDelivery($pending);
                }
            }
            if ($checked !== $pages->recoveryGuardRevision($acceptKey, $page)) {
                continue;
            }
            $source->boundary = null;
            $source->revision = $checked;
            if ($recovery->enqueued) {
                $client->wakePageRecoveryWriter($recovery);
            } else {
                $this->admitOpeningRecovery($dispatch, $client, $recovery);
            }
            return;
        }
    }

    private function retainPolicyPageReturn(WebSocketClient $client, PendingPageDelivery $pending, int $sourceId): void
    {
        if (!$client->pendingPageDeliveryRequest($pending->page, $pending->deliveryId) instanceof WebSocketPageUpdateSubscriptionSignalDTO) {
            return;
        }
        $admission = $client->pageReturnAdmission($pending->deliveryId);
        if ($admission?->placementOrder === null || $admission->page !== $pending->page || $admission->agentId !== $pending->agentId
            || $admission->peer->session->nodeId !== $pending->nodeId || !$admission->admitsRecovery(true, openingOnly: true)) {
            return;
        }
        $params = $this->canceledPageRecoveryParams($client, $pending->page, null, null, sharedOpening: true);
        if ($params !== null) {
            $client->retainPolicyPageReturn($admission, $sourceId, $params);
        }
    }

    private function deferPolicyPageRecovery(
        PendingPageIndex $pages, int $boundary, string $acceptKey, string $page, PolicyPageRecoverySource $source,
    ): void {
        if ($source->boundary === $boundary) {
            return;
        }
        $source->boundary = $boundary;
        $reference = WeakReference::create($source);
        $pages->deferRecoveryEffect($boundary, $acceptKey, $page, static function (SignalDispatch $retry) use ($reference, $boundary): Generator {
            $source = $reference->get();
            if ($source?->boundary === $boundary) {
                $source->boundary = null;
                ($source->wake)();
            }
            yield;
        });
    }

    private static function ownsPolicyRecovery(PageOpeningRecovery $recovery, PolicyPageRecoverySource $source): bool
    {
        if ($recovery->started || $recovery->policy !== $source) {
            return false;
        }
        if (($source->currentParams)() === null) {
            $recovery->policy = null;
            return false;
        }
        return true;
    }

    private static function needsPolicyMirror(PageSubscription $registration, PageMirrorProof $proof): bool
    {
        return $registration->mirrorBasis()?->needsRecovery($proof) ?? true;
    }

    /**
     * @param PendingPageDelivery $pending Delivery to the selected agent
     * @param ?PeerNodeSession $peer Selected peer session, absent for local IPC
     * @param bool $retainObservation Whether the subscribe can use an earlier start for comparison
     * @param ?PlacementId $confirmedOrder Worker order confirmed for the route at admission
     * @return ?PageMirrorProof Comparison basis observed before the send
     */
    private function pageMirrorDeliveryProof(
        PendingPageDelivery $pending, ?PeerNodeSession $peer, bool $retainObservation = false, ?PlacementId $confirmedOrder = null,
    ): ?PageMirrorProof {
        if ($this->pageMirrorReader?->router !== Hilos::$sr || $this->pageMirrorReader === null
            || ($pending->nodeId !== null && $peer?->nodeId !== $pending->nodeId)) {
            return null;
        }
        $address = AgentId::fromId($pending->agentId);
        $proof = $this->pageMirrorReader->currentProof($address);
        if ($proof !== null && !$proof->belongsTo($peer)) {
            return null;
        }
        if (!$retainObservation || $peer === null) {
            return $proof;
        }

        $previous = $this->pageMirrorReader->lastConfirmedStart($address);
        // A start from an ended session can still inform a legacy FULL on the same confirmed assignment.
        if ($previous === null || (!$previous->belongsTo($peer)
            && ($pending->handoff || $previous->nodeId !== $peer->nodeId || !$previous->order->equals($confirmedOrder)))) {
            return $proof;
        }
        return $proof?->comparisonBasis($previous) ?? $previous;
    }

    private function pageMirrorRegistration(PendingPageDelivery $pending, SignalDTO $signal): ?PageSubscriptionContext
    {
        if (!$signal->data instanceof WebSocketPageSubscribeSignalDTO) {
            return null;
        }
        $router = Hilos::$sr;
        $registration = $router?->pageSubscription($pending->acceptKey);
        return $registration?->socketDeliveryId === $pending->deliveryId
            ? new PageSubscriptionContext($router, $pending->acceptKey, $registration) : null;
    }

    private function observeLocalPageMirrorDelivery(PendingPageDelivery $pending, SignalDTO $signal): ?Closure
    {
        $address = AgentId::fromId($pending->agentId);
        if (!self::usesPolicyPageMirror($address)) {
            return null;
        }

        $pending->mirrorRegistration = $this->pageMirrorRegistration($pending, $signal);
        $full = $signal->signalType->getType() === SignalTypeConstants::PAGE_SUBSCRIBE
            && $signal->data instanceof WebSocketPageSubscribeSignalDTO && !$pending->handoff;
        $placement = Hilos::$cluster?->placement();
        $reader = $this->pageMirrorReader;
        $owner = WeakReference::create($this);
        return static function (AgentDaemonInterface $execution, WorkerClient $worker) use (
            $owner, $reader, $pending, $address, $placement, $full,
        ): void {
            $manager = $owner->get();
            if ($manager === null || $manager->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId) !== $pending
                || $placement !== Hilos::$cluster?->placement()) {
                return;
            }
            if ($full && ($basis = $placement?->localPageMirrorExecution($address, $execution)) !== null) {
                $pending->mirrorExecution = new WorkerPageMirrorExecution($worker, $basis);
            }
            if ($reader !== null && $manager->pageMirrorReader === $reader) {
                $pending->mirrorProof = $manager->pageMirrorDeliveryProof($pending, null);
            }
        };
    }

    /**
     * Use the original deadline outcome before consulting current identity or placement.
     *
     * @param SignalDispatch $dispatch Original delivery lifetime
     * @param SignalDTO $signal Browser delivery under preparation
     * @param bool $wasParked Whether identity admission already completed
     * @param ?PeerServer $peerServer Peer transport when clustered
     * @return ?SignalDispatchPhase Terminal when held or refused, null to continue preparation
     * @throws EnvException When placement reads invalid cluster configuration
     * @throws EventLoopException When the original identity deadline cannot be armed
     * @throws InvalidArgumentException When naming the refusal or its completion fails
     */
    private function prepareRemotePolicyPageOpening(
        SignalDispatch $dispatch, SignalDTO $signal, bool $wasParked, ?PeerServer $peerServer,
    ): ?SignalDispatchPhase {
        $policyOpening = $dispatch->identityDeadlineRefusal ?? ($peerServer === null ? null : $this->pendingRemotePolicyPageOpening($signal));
        if ($policyOpening !== null) {
            if ($wasParked) {
                $this->queueLocalPageOpeningRefusal(
                    $policyOpening, HttpConstants::HTTP_SERVICE_UNAVAILABLE, self::SUBSCRIPTION_AGENT_UNAVAILABLE_CODE,
                );
            } else {
                $this->signalDispatcher()->parkIdentitySignal(
                    $signal, $policyOpening->acceptKey, $policyOpening->page, identityDeadlineRefusal: $policyOpening,
                );
            }
            return SignalDispatchPhase::Terminal;
        }
        return null;
    }

    /**
     * A remote policy worker's completion uses the socket master's original return admission.
     * Capture it only after the connection row can identify the opening.
     *
     * @param SignalDTO $signal Original browser subscription
     * @return ?PageDeliveryRefusal Exact opening waiting for the local identity verdict
     * @throws EnvException When placement reads invalid cluster configuration
     */
    private function pendingRemotePolicyPageOpening(SignalDTO $signal): ?PageDeliveryRefusal
    {
        $data = $signal->data;
        if ($signal->signalType->getType() !== SignalTypeConstants::PAGE_SUBSCRIBE
            || $signal->signalSource->getSource() !== SignalSource::WEBSOCKET
            || !$data instanceof WebSocketPageSubscribeSignalDTO || $data->deliveryId === null
            || Hilos::$browser?->connectionIdentity($data->acceptKey)->pending !== true) {
            return null;
        }
        $page = $data->page ?? $signal->signalName->getName();
        $router = Hilos::$sr;
        if ($router->pageAgentIndexRoute($page) !== null) {
            return null;
        }
        $agentType = $router->getPageSubscriptionAgentType($page);
        if ($agentType === null || !self::usesPolicyPageMirror(new AgentId($agentType))
            || !$router->placeAgentDestination(new AgentDestination($agentType)) instanceof RemoteAgentDestination) {
            return null;
        }

        return PageDeliveryRefusal::forSignal($signal);
    }

    /**
     * @param PageDeliveryRefusal $request Exact opening held on this master
     * @param int $httpCode HTTP status of the refusal
     * @param string $errorCode Public reason for refusing the opening
     * @throws InvalidArgumentException When naming the refusal or its completion fails
     */
    private function queueLocalPageOpeningRefusal(PageDeliveryRefusal $request, int $httpCode, string $errorCode): void
    {
        Hilos::$sr->queueSignalEnvelope(new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
            new WebSocketSignalData(
                PageSubscriptionErrorSignalData::forStatus($request->page, $httpCode, $errorCode),
                targetAcceptKey: $request->acceptKey,
            ),
            [WebSocketPageSubscribeSignalDTO::PAGE => $request->page, WebSocketPageSubscribeSignalDTO::DELIVERY_ID => $request->deliveryId],
        ));
        $this->completeRefusedDelivery($request->acceptKey, $request->page, $request->deliveryId);
    }

    private static function usesPolicyPageMirror(AgentId $address): bool
    {
        $entry = Hilos::appClass()::AGENTS[$address->type] ?? null;
        return AgentRegistry::scope($entry) === AgentScope::CLUSTER && AgentRegistry::placement($entry) === AgentPlacement::POLICY;
    }
}
