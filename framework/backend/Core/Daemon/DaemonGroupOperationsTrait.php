<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsOrders;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Group\GroupErrorCode;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupOperationAuthority;
use Hilos\Core\Router\GroupSubscription;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\PreparedGroupUpdate;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtSnapshotRead;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\View\Item\HilosSessionConnection as ViewHilosSessionConnection;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\WebSocket\Delivery\TranslationDelivery;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use LogicException as NativeLogicException;
use Random\RandomException;
use SplQueue;
use Throwable;
use WeakMap;
use WeakReference;

/** Socket-master group authority and the worker debts it settles. */
trait DaemonGroupOperationsTrait
{
    private const string SUBSCRIPTION_GROUP_UNSERVED_MESSAGE = 'This channel is not available.';

    /** Random bytes distinguishing pending group updates even across socket-master starts. */
    private const int GROUP_OPERATION_ID_BYTES = 16;

    /** @var ?WeakMap<ConnectionsOrder, BrowserDeliveryTarget> Exact socket addresses already observed by open group orders */
    private ?WeakMap $groupOrderTargets = null;

    /** @var array<string, array<string, WorkerGroupAttempt>> Live IPC return addresses by connection and request */
    private array $workerGroupAttempts = [];

    /** @var array<int, array<string, WorkerGroupAttempt>> Attempts owned by each physical IPC */
    private array $workerGroupOrigins = [];

    /** Last direct RT cut on this master, used to retain the witness visible when it was taken. */
    private int $workerGroupSnapshotSequence = 0;

    /** @var ?WeakMap<PeerGroupRequestSource, true> Remote browser admissions while their local handoff is live */
    private ?WeakMap $peerBrowserGroupAdmissions = null;

    private ?ConnectionsOrders $standaloneGroupOrders = null;

    /** @var array<string, SplQueue<array{ConnectionsOrder, ConnectionsGroupRequest}>> Standalone socket FIFO */
    private array $standaloneGroupRequests = [];

    private bool $groupFactQueued = false;

    private bool $groupFactDuringRetry = false;

    /** Only sockets blocked on the connection copy participate in a confirmation wake. */
    private ?SignalHoldIndex $translationWaits = null;
    private int $translationWaitSequence = 0;

    /** @var array<string, int> One readiness position per waiting connection */
    private array $translationSlots = [];

    /** @var array<int, BrowserDeliveryTarget> Original addresses, without payloads or strong socket references */
    private array $translationTargets = [];

    /**
     * @param string $collectionKey Collection sent by the exact worker link
     * @param RtSnapshotScope $scope Rows replaced by its direct cut
     * @return ?RtSnapshotRead Original confirmed source, captured beside the outgoing snapshot
     * @throws InvalidFormatException When the original snapshot cannot read its scope
     * @throws NativeLogicException When the original version's pages closed
     */
    public function captureWorkerGroupSnapshot(string $collectionKey, RtSnapshotScope $scope): ?RtSnapshotRead
    {
        if ($collectionKey !== Hilos::$rt?->connectionsRegistry()?->getCollectionName()
            || !$this->rtCopyConfirmation()->isRead($collectionKey) || $this->rtCopyConfirmation()->isAwaited($collectionKey)) {
            return null;
        }
        return new RtSnapshotRead($collectionKey, $scope);
    }

    /**
     * @param WorkerClient $origin Exact IPC selected by the guarded cut
     * @param RtSnapshotRead $read Rows captured beside the outgoing snapshot
     * @param RtSyncStreamSnapshot $snapshot Exact outgoing cut with its final freshness metadata
     * @param int $tail Last admission present when the cut took its place
     * @param Closure(): bool $current Whether the same link and interest still own the cut
     * @param WorkerGroupSnapshotTurn $turn Output reserved directly after this snapshot
     * @return Generator<int, void> One structural step per allowance of the reserved IPC turn
     * @throws InvalidFormatException When an exported identity or field map is malformed
     * @throws NativeLogicException When the exported version's pages closed
     * @throws InvalidArgumentException Never: the row read takes a positive allowance
     */
    public function retireGroupAttemptsAtWorkerSnapshot(
        WorkerClient $origin, RtSnapshotRead $read, RtSyncStreamSnapshot $snapshot, int $tail,
        Closure $current, WorkerGroupSnapshotTurn $turn,
    ): Generator {
        $cut = ++$this->workerGroupSnapshotSequence;
        $generations = [];
        try {
            // Take the witness boundary at queue admission and visit it after the final part.
            yield;
            if (!$current() || !$read->isCurrent()) {
                return;
            }
            foreach ($origin->groupAttemptCandidates($tail) as $slot) {
                yield;
                if (!$current() || !$read->isCurrent()) {
                    return;
                }
                $entry = $origin->groupAttemptAt($slot);
                $request = $entry instanceof WorkerGroupAttempt ? $entry->request : $entry;
                if ($request !== null && $snapshot->scope->admits($request->acceptKey, null)) {
                    $generations[$request->acceptKey] = ConnectionOrderResult::Absent;
                }
            }
            $marks = $snapshot->encodeStaleRows(
                $snapshot->staleRowsRevision(),
                static function (string $key, float $since) use (&$generations): void {
                    unset($generations[$key]);
                },
            );
            while ($generations !== [] && $marks->valid()) {
                yield;
                if (!$current() || !$read->isCurrent()) {
                    return;
                }
                $marks->send(0);
            }
            $unresolved = count($generations);
            if ($unresolved === 0) {
                return;
            }
            while ($unresolved > 0 && !$read->export->isFinished()) {
                yield;
                if (!$current() || !$read->isCurrent()) {
                    return;
                }
                $portion = $read->export->advance(new RtWorkBudget(1));
                foreach ($portion?->ids ?? [] as $position => $key) {
                    if (isset($generations[$key])) {
                        --$unresolved;
                        $generation = $portion->values[$position]->field(StateHilosConnection::membershipGeneration)?->toNative()
                            ?? StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION;
                        $generations[$key] = is_int($generation) ? $generation : ConnectionOrderResult::Deferred;
                    }
                }
            }
            foreach ($origin->groupAttemptCandidates($tail) as $slot) {
                yield;
                if (!$current() || !$read->isCurrent()) {
                    return;
                }
                $entry = $origin->groupAttemptAt($slot);
                $request = $entry instanceof WorkerGroupAttempt ? $entry->request : $entry;
                $generation = $request === null ? null : ($generations[$request->acceptKey] ?? null);
                if ($generation === null || $generation === ConnectionOrderResult::Deferred) {
                    continue;
                }
                yield;
                if (!$current() || !$read->isCurrent()) {
                    return;
                }
                $frame = $this->reconcileWorkerGroupAttempt($origin, $slot, $generation, $cut);
                if ($frame !== null) {
                    $turn->outputs->enqueue($frame);
                }
            }
        } finally {
            $read->export->cancel();
            $this->deliveryCleanup()->retire($generations);
            $turn->complete = true;
        }
    }

    /** Coalesces ready facts while the group retry is already traversing its original queue. */
    private function wakeWorkerGroupAttempts(): void
    {
        if ($this->groupFactQueued) {
            $this->groupFactDuringRetry = true;
            return;
        }
        if ($this->standaloneGroupRequests === [] && $this->findWorkerServer()?->hasGroupAttemptDebt() !== true) {
            return;
        }
        $this->groupFactQueued = true;
        $this->dispatchSourceWork(function (): Generator {
            $this->groupFactDuringRetry = false;
            try {
                yield from $this->resumeWorkerGroupAttempts();
            } finally {
                $this->groupFactQueued = false;
                if ($this->groupFactDuringRetry) {
                    $this->wakeWorkerGroupAttempts();
                }
            }
        }, null, defer: true);
    }

    /**
     * @param WorkerClient $origin Exact worker IPC which requested the operation
     * @param string $id Original request id on that IPC
     * @param string $acceptKey Connection named by the operation
     * @param ConnectionsGroupOperation $operation Addressed effect and generation
     * @param ?AgentDaemonInterface $agent Exact execution that admitted a browser join
     * @param ?PeerGroupRequestSource $source Authenticated origin when the socket lives remotely
     * @param ?ConnectionsGroupRequest $admission Original pre-number witness, when there was a browser handoff
     * @param ?int $slot Original pre-number IPC position
     * @throws HilosException When the request cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function submitWorkerGroupAttempt(
        WorkerClient $origin, string $id, string $acceptKey, ConnectionsGroupOperation $operation, ?AgentDaemonInterface $agent,
        ?PeerGroupRequestSource $source, ?ConnectionsGroupRequest $admission = null, ?int $slot = null,
    ): void {
        if (isset($this->workerGroupOrigins[spl_object_id($origin)][$id]) || isset($this->workerGroupAttempts[$acceptKey][$id])) {
            return;
        }
        if ($this->shouldExit || ($this->findPeerServer() === null && $this->findWebSocketServer() === null)) {
            $origin->sendGroupOperationResult(new GroupOperationResultDTO($id, null));
            return;
        }

        $target = $this->findWebSocketServer()?->clientTarget($acceptKey);
        $request = new ConnectionsGroupRequest(
            $acceptKey, $operation,
            complete: fn (ConnectionOrderResult $result, ?string $groupOperationId) =>
                $this->finishWorkerGroupAttempt($acceptKey, $id, $result, $groupOperationId),
            requesterCurrent: static fn (): bool => $origin->canReturnGroupResult() && ($target === null || $target->getClient() !== null),
            generationWitnessed: $admission?->generationWitnessed ?? false,
            witnessedAt: $admission?->witnessedAt ?? 0,
        );
        if ($this->confirmedGroupGeneration($acceptKey) === $operation->membershipGeneration) {
            $request->witnessGeneration($operation->membershipGeneration, $this->workerGroupSnapshotSequence);
        }
        $attempt = new WorkerGroupAttempt($origin, $id, $operation->membershipGeneration, $request, $target, $agent, $source);
        $origin->trackGroupAttempt($attempt, $slot);
        $this->workerGroupAttempts[$acceptKey][$id] = $attempt;
        $this->workerGroupOrigins[spl_object_id($origin)][$id] = $attempt;
        $this->requestSocketGroupOrder($request, $source?->session);
    }

    /**
     * @param string $acceptKey Connection whose previous generation is being retired
     * @param int $throughMembershipGeneration Largest generation removed at the socket master
     * @throws HilosException When the request cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function requestSocketGroupLeave(string $acceptKey, int $throughMembershipGeneration): void
    {
        $request = new ConnectionsGroupRequest($acceptKey, throughMembershipGeneration: $throughMembershipGeneration);
        $this->forgetGroupAttemptsThrough($acceptKey, $throughMembershipGeneration);
        $this->requestSocketGroupOrder($request);
    }

    /**
     * @param ConnectionsGroupRequest $request Original requester or one addressed cutoff
     * @param ?PeerNodeSession $socketMaster Authenticated sender of the browser admission
     * @throws HilosException When the request cannot be formed or published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function requestSocketGroupOrder(ConnectionsGroupRequest $request, ?PeerNodeSession $socketMaster = null): void
    {
        $peer = $this->findPeerServer();
        if ($peer !== null) {
            $peer->requestSocketGroupOrder($request, $socketMaster);
            return;
        }
        $this->standaloneGroupOrders ??= new ConnectionsOrders(StateHilosClusterNode::STANDALONE_NODE_ID);
        $order = $this->standaloneGroupOrders->bindLocalGroup((string)getmypid(), $request);
        $target = $this->findWebSocketServer()?->clientTarget($request->acceptKey);
        if ($target !== null && $order->groupOperation !== null) {
            $this->groupOrderTargets ??= new WeakMap();
            $this->groupOrderTargets[$order] = $target;
        }
        ($this->standaloneGroupRequests[$request->acceptKey] ??= new SplQueue())->enqueue([$order, $request]);
        $this->resumeConnectionsOrdersOnLocalFact();
    }

    /** @return Generator<int, ?true> Bounded retry visits after a connection, IPC or RT fact */
    private function resumeWorkerGroupAttempts(): Generator
    {
        foreach ($this->findWorkerServer()?->clientCandidates() ?? [] as $origin) {
            yield;
            if (!$origin instanceof WorkerClient) {
                continue;
            }
            foreach ($origin->groupAttemptCandidates() as $slot) {
                yield;
                if (!$origin->canReturnGroupResult()) {
                    break;
                }
                $entry = $origin->groupAttemptAt($slot);
                $request = $entry instanceof WorkerGroupAttempt ? $entry->request : $entry;
                $generation = $request === null ? null : $this->readConfirmedGroupGeneration($request->acceptKey);
                if (is_int($generation)) {
                    yield;
                    if ($origin->canReturnGroupResult() && $this->readConfirmedGroupGeneration($request->acceptKey) === $generation) {
                        $this->reconcileWorkerGroupAttempt($origin, $slot, $generation);
                    }
                }
            }
        }
        foreach ($this->standaloneGroupRequests as $key => $requests) {
            while (!$requests->isEmpty()) {
                [$order, $request] = $requests->bottom();
                if ($request->isCurrent()) {
                    $identity = new ConnectionsApplied($order->to, $order->toStart, $order->id);
                    $result = yield from $this->applyConnectionOrder($order, $identity, $request->isCurrent(...));
                    if ($result === ConnectionOrderResult::Deferred && !$request->canceled) {
                        break;
                    }
                    $request->finish($result, $identity);
                }
                $requests->dequeue();
                yield;
            }
            if ($requests->isEmpty()) {
                unset($this->standaloneGroupRequests[$key]);
            }
            yield;
        }
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $id Original worker request id
     * @param ConnectionOrderResult $result Terminal result from the socket master
     * @param ?string $groupOperationId Exact order applied for a successful join
     * @throws InvalidFormatException When the transport completes with an invalid result
     */
    private function finishWorkerGroupAttempt(string $acceptKey, string $id, ConnectionOrderResult $result, ?string $groupOperationId): void
    {
        $attempt = $this->workerGroupAttempts[$acceptKey][$id] ?? null;
        if ($attempt === null) {
            return;
        }
        $attempt->origin->sendGroupOperationResult(
            new GroupOperationResultDTO($id, $result, $groupOperationId),
            function () use ($attempt, $acceptKey, $result): bool {
                $generation = $this->readConfirmedGroupGeneration($acceptKey);
                return !$attempt->request->canceled && $attempt->origin->canReturnGroupResult()
                    && ($result === ConnectionOrderResult::Absent || $attempt->target === null || $attempt->target->getClient() !== null)
                    && (!is_int($generation) || $generation <= $attempt->generation);
            },
            fn () => $this->forgetWorkerGroupAttempt($attempt),
        );
    }

    /**
     * @param WorkerClient $origin Exact IPC supplying the stop or closing itself
     * @param ?AgentDaemonInterface $agent When the IPC stays live, the exact execution that stopped
     */
    public function forgetWorkerGroupAttempts(WorkerClient $origin, ?AgentDaemonInterface $agent = null): void
    {
        foreach ($this->workerGroupOrigins[spl_object_id($origin)] ?? [] as $attempt) {
            if ($agent === null || $attempt->agent === $agent) {
                $this->forgetWorkerGroupAttempt($attempt, cancel: true);
            }
        }
        $this->resumeConnectionsOrdersOnLocalFact();
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket address that ended
     * @throws InvalidFormatException Never: the original browser join supplies the cancellation fields
     */
    private function forgetLocalGroupAttempts(BrowserDeliveryTarget $target): void
    {
        $this->forgetTranslationWait($target);
        $this->releaseGroupConnection($target->acceptKey, $target);
        $this->resumeConnectionsOrdersOnLocalFact();
    }

    /**
     * @param string $acceptKey Connection whose physical closure is confirmed
     * @param ?BrowserDeliveryTarget $target Exact local socket address, or null for a confirmed peer closure
     * @param ?string $socketNode Original remote source, or null for a local browser
     * @throws InvalidFormatException Never: the original browser join supplies the cancellation fields
     */
    private function releaseGroupConnection(string $acceptKey, ?BrowserDeliveryTarget $target = null, ?string $socketNode = null): void
    {
        foreach ($this->peerBrowserGroupAdmissions ?? [] as $source => $_) {
            if ($source->acceptKey === $acceptKey && $source->session->nodeId === $socketNode) {
                $source->canceled = true;
            }
        }
        foreach ($this->findWorkerServer()?->getClients() ?? [] as $client) {
            if ($client instanceof WorkerClient) {
                $client->forgetBrowserGroupAdmissions($acceptKey, closed: true, socketNode: $socketNode);
            }
        }
        foreach ($this->workerGroupAttempts[$acceptKey] ?? [] as $attempt) {
            if (($target !== null && $attempt->target !== $target)
                || ($attempt->source !== null && $attempt->source->session->nodeId !== $socketNode)) {
                continue;
            }
            $operation = $attempt->request->operation;
            if ($operation?->kind === ConnectionsOrderKind::JoinGroup && $operation->groupJoinAttemptId === null) {
                $attempt->request->finish(ConnectionOrderResult::Absent);
                continue;
            }
            $this->forgetWorkerGroupAttempt($attempt, cancel: true, revoke: $target === null);
            if ($operation?->groupJoinAttemptId !== null) {
                $attempt->origin->sendGroupOperationResult(new GroupOperationResultDTO($attempt->id, ConnectionOrderResult::Stale));
            }
        }
    }

    /**
     * @param string $acceptKey Connection named by a live RT announcement
     * @param int|ConnectionOrderResult $generation Generation confirmed by that announcement
     */
    private function forgetExpiredGroupAttempts(string $acceptKey, int|ConnectionOrderResult $generation): void
    {
        if (!is_int($generation)) {
            return;
        }
        foreach ($this->findWorkerServer()?->getClients() ?? [] as $client) {
            if ($client instanceof WorkerClient) {
                $client->reconcileBrowserGroupAdmissions($acceptKey, $generation, $this->workerGroupSnapshotSequence);
            }
        }
        foreach ($this->workerGroupAttempts[$acceptKey] ?? [] as $attempt) {
            $this->reconcileWorkerGroupAttempt($attempt->origin, $attempt->slot, $generation);
        }
    }

    /**
     * @param WorkerClient $origin IPC that owns the visited slot
     * @param int $slot Immutable admission position on that IPC
     * @param int|ConnectionOrderResult $generation Confirmed generation from the visit or absence from a direct cut
     * @param ?int $cut Direct cut's witness boundary, absent for ordinary ready facts
     * @return GroupOperationResultDTO|DaemonGroupAdmissionCanceledDTO|null Exact outcome owed at the reserved FIFO position
     * @throws InvalidFormatException Never: the original request supplies the cancellation fields
     */
    private function reconcileWorkerGroupAttempt(
        WorkerClient $origin, int $slot, int|ConnectionOrderResult $generation, ?int $cut = null,
    ): GroupOperationResultDTO|DaemonGroupAdmissionCanceledDTO|null {
        $entry = $origin->groupAttemptAt($slot);
        $request = $entry instanceof WorkerGroupAttempt ? $entry->request : $entry;
        if ($request === null) {
            return null;
        }
        $requested = $request->operation->membershipGeneration;
        if (is_int($generation) && $requested >= $generation) {
            $request->witnessGeneration($generation, $cut === null ? $this->workerGroupSnapshotSequence : $cut - 1);
            return null;
        }
        $absent = $generation === ConnectionOrderResult::Absent;
        if ($absent && ($cut === null || !$request->generationWitnessed || $request->witnessedAt >= $cut)) {
            return null;
        }
        if ($entry instanceof WorkerGroupAttempt) {
            $this->forgetWorkerGroupAttempt($entry, cancel: true);
            if ($absent) {
                $result = $request->operation->groupJoinAttemptId === null ? ConnectionOrderResult::Absent : ConnectionOrderResult::Stale;
                return new GroupOperationResultDTO($entry->id, $result);
            }
            return null;
        }
        return $origin->reconcileBrowserGroupAdmission($request, $absent);
    }

    /**
     * @param string $acceptKey Connection named by a confirmed retirement fact
     * @param int $throughGeneration Largest retired generation
     */
    private function forgetGroupAttemptsThrough(string $acceptKey, int $throughGeneration): void
    {
        foreach ($this->findWorkerServer()?->getClients() ?? [] as $client) {
            if ($client instanceof WorkerClient) {
                $client->forgetBrowserGroupAdmissions($acceptKey, $throughGeneration);
            }
        }
        foreach ($this->workerGroupAttempts[$acceptKey] ?? [] as $attempt) {
            if ($attempt->generation <= $throughGeneration) {
                $this->forgetWorkerGroupAttempt($attempt, cancel: true);
            }
        }
    }

    /**
     * @param WorkerGroupAttempt $attempt Exact return address being retired
     * @param bool $cancel Whether its original requester has left before a terminal result
     * @param bool $revoke Whether the socket master still needs the originating IPC's withdrawal
     */
    private function forgetWorkerGroupAttempt(WorkerGroupAttempt $attempt, bool $cancel = false, bool $revoke = true): void
    {
        $key = $attempt->request->acceptKey;
        $link = spl_object_id($attempt->origin);
        if (($this->workerGroupOrigins[$link][$attempt->id] ?? null) !== $attempt) {
            return;
        }
        unset($this->workerGroupAttempts[$key][$attempt->id], $this->workerGroupOrigins[$link][$attempt->id]);
        $attempt->origin->untrackGroupAttempt($attempt);
        if ($this->workerGroupAttempts[$key] === []) {
            unset($this->workerGroupAttempts[$key]);
        }
        if ($this->workerGroupOrigins[$link] === []) {
            unset($this->workerGroupOrigins[$link]);
        }
        if ($cancel) {
            $attempt->request->cancel();
            if ($revoke) {
                $this->revokeWorkerBrowserJoin($attempt->request, $attempt->source?->session);
            }
        }
    }

    /**
     * @param SignalDTO $signal Browser admission handed off from this socket master
     * @param WorkerClient|PeerNodeSession $origin Exact IPC or remote master process selected for that handoff
     */
    public function noteLocalGroupJoinHandoff(SignalDTO $signal, WorkerClient|PeerNodeSession $origin): void
    {
        $data = $signal->data;
        $id = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        $generation = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        if ($data instanceof WebSocketGroupSubscribeSignalDTO && is_string($id) && is_int($generation)) {
            $target = $this->findWebSocketServer()?->clientTarget($data->acceptKey);
            if ($target !== null) {
                Hilos::$sr?->noteLocalGroupJoinHandoff($target, $generation, $data->group ?? $signal->signalName->getName(), $id, $origin);
            }
        }
    }

    /**
     * @param DaemonGroupAdmissionCanceledDTO $fact Exact admission withdrawn by the socket master
     * @param ?ConnectionsApplied $source Authenticated remote socket master, or null for a local socket
     * @param ?WorkerClient $local Original link when the socket and admitting agent share a master
     * @return ConnectionOrderResult Whether an unfinished admission took the cancellation
     */
    private function cancelBrowserGroupAdmission(
        DaemonGroupAdmissionCanceledDTO $fact, ?ConnectionsApplied $source = null, ?WorkerClient $local = null,
    ): ConnectionOrderResult {
        $result = ConnectionOrderResult::Stale;
        foreach ($this->peerBrowserGroupAdmissions ?? [] as $admission => $_) {
            if ($admission->acceptKey === $fact->acceptKey && $admission->generation === $fact->membershipGeneration
                && $admission->attemptId === $fact->groupJoinAttemptId && $admission->session->nodeId === $source?->originNodeId
                && $admission->session->remoteStart === $source?->originStart) {
                $admission->canceled = true;
                $result = ConnectionOrderResult::Applied;
            }
        }
        foreach ($local === null ? ($this->findWorkerServer()?->getClients() ?? []) : [$local] as $client) {
            if ($client instanceof WorkerClient && $client->cancelBrowserGroupAdmission($fact, $source) === ConnectionOrderResult::Applied) {
                return ConnectionOrderResult::Applied;
            }
        }
        foreach ($this->workerGroupAttempts[$fact->acceptKey] ?? [] as $attempt) {
            if ($attempt->generation === $fact->membershipGeneration
                && $attempt->request->operation?->groupJoinAttemptId === $fact->groupJoinAttemptId
                && $attempt->request->publishedOrder === null && ($local === null || $attempt->origin === $local)
                && $attempt->source?->session->nodeId === $source?->originNodeId
                && $attempt->source?->session->remoteStart === $source?->originStart) {
                $this->forgetWorkerGroupAttempt($attempt, cancel: true, revoke: false);
                $attempt->origin->sendGroupOperationResult(new GroupOperationResultDTO($attempt->id, ConnectionOrderResult::Stale));
                return ConnectionOrderResult::Applied;
            }
        }
        return $result;
    }

    /**
     * @param ConnectionsGroupRequest $request Original IPC order or the revocation of a browser request still in admission
     * @param ?PeerNodeSession $socketMaster Exact remote origin witnessed at handoff
     */
    public function revokeWorkerBrowserJoin(ConnectionsGroupRequest $request, ?PeerNodeSession $socketMaster = null): void
    {
        $this->queueSignalEffectInDispatch(function () use ($request, $socketMaster): Generator {
            yield;
            try {
                $revocation = $request->browserJoinRevocation();
                if ($revocation === null) {
                    return;
                }
                $target = $this->findWebSocketServer()?->clientTarget($request->acceptKey);
                if ($target !== null && $request->publishedOrder === null) {
                    Hilos::$sr?->consumeLocalGroupJoin(
                        $target, $revocation->membershipGeneration, $revocation->group, $revocation->groupJoinAttemptId,
                    );
                    return;
                }
                $debt = new ConnectionsGroupRequest($request->acceptKey, $revocation);
                if ($socketMaster !== null && $request->publishedOrder === null) {
                    $this->findPeerServer()?->publishAddressedGroupCancellation($socketMaster, $debt);
                } else {
                    $this->findPeerServer()?->revokeSocketGroupJoin($debt, $request->publishedOrder);
                }
            } catch (HilosException | RandomException $failure) {
                Logger::error('Could not revoke a browser group join', ['error' => $failure->getMessage()]);
            }
        }, null, defer: true);
    }

    /**
     * @param string $acceptKey Connection removed by the authoritative sweep
     * @param RtRowValues $previous Row covered by the accepted publication
     * @param ?BrowserDeliveryTarget $target Exact local socket observed during preparation
     */
    private function retireSweptGroupAdmissions(string $acceptKey, RtRowValues $previous, ?BrowserDeliveryTarget $target): void
    {
        try {
            if ($previous->isEmptyMap()) {
                return;
            }
            $generation = $previous->field(StateHilosConnection::membershipGeneration)?->toNative()
                ?? StateHilosConnection::INITIAL_MEMBERSHIP_GENERATION;
        } catch (NativeLogicException | InvalidFormatException $failure) {
            Logger::warning('Could not read the previous connection generation', ['error' => $failure->getMessage()]);
            return;
        }
        $this->forgetGroupAttemptsThrough($acceptKey, $generation);
        if ($target !== null) {
            Hilos::$sr?->retireLocalGroupJoinsThrough($target, $generation);
        }
    }

    /**
     * @param string $nodeId Socket master that supplied the fresh closure fact
     * @param list<string> $closed Exact keys removed from that source
     * @throws InvalidFormatException Never: the original request supplies the cancellation fields
     */
    public function retirePeerGroupConnections(string $nodeId, array $closed): void
    {
        if ($closed === []) {
            return;
        }
        $this->queueSignalEffectInDispatch(function () use ($nodeId, $closed): Generator {
            foreach ($closed as $acceptKey) {
                yield;
                $mintedNode = ClusterAcceptKey::nodeOf($acceptKey);
                if (($mintedNode === null || $mintedNode === $nodeId)
                    && Hilos::$cluster?->clientConnections()?->announcingNode($acceptKey) === null
                    && !$this->hasLocalConnection($acceptKey)) {
                    $this->releaseGroupConnection($acceptKey, socketNode: $nodeId);
                }
            }
            $this->resumeConnectionsOrdersOnLocalFact();
        }, null, defer: true);
    }

    /** @param ConnectionsOrder $order Open join observed from the earlier process and addressed to this master */
    public function retirePeerGroupJoin(ConnectionsOrder $order): void
    {
        $operation = $order->groupOperation;
        if ($order->acceptKey === null || $operation?->groupJoinAttemptId === null) {
            return;
        }
        $target = $this->findWebSocketServer()?->clientTarget($order->acceptKey);
        if ($target !== null) {
            Hilos::$sr?->consumeLocalGroupJoin($target, $operation->membershipGeneration, $operation->group, $operation->groupJoinAttemptId);
        }
    }

    /**
     * Answers a join to a group no registered class serves.
     *
     * The one refusal the master owns, and it owns it because it is the only process that can
     * see it: the name resolved to no owner, so no worker was sent the frame and no group class
     * will ever hear of it. Everything else about a join - admission, the address check, the
     * answer - is decided in the worker that owns the group, and every one of those paths ends
     * in a frame of its own. This is what keeps the last of them from being silence.
     *
     * A join carrying no accept key is left alone rather than answered: there is no socket to
     * answer, and queueing a frame addressed at nobody is a delivery that fails later and
     * further away than the drop it replaced.
     *
     * @param SignalDTO $signal Group subscribe signal that resolved to no owner
     * @param string $signalName Signal name, which carries the group when the payload does not
     * @throws InvalidArgumentException When the refusal signal cannot be named
     */
    private function refuseUnservedGroupSubscription(SignalDTO $signal, string $signalName): void
    {
        $data = $signal->data;
        if (!$data instanceof WebSocketGroupSubscribeSignalDTO || $data->acceptKey === '') {
            return;
        }

        $group = $data->group ?? $signalName;
        Logger::warning(
            "Group subscription to '{$group}' refused for '{$data->acceptKey}': no group class serves it",
        );

        $generation = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        $groupJoinAttemptId = $signal->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] ?? null;
        if (is_int($generation)) {
            Hilos::$sr->queueGroupSubscriptionAnswer(
                new SignalSource(SignalSource::DAEMON), $data->acceptKey,
                new GroupSubscriptionErrorSignalData(
                    $group, HttpConstants::HTTP_NOT_FOUND, GroupErrorCode::NOT_SERVED, self::SUBSCRIPTION_GROUP_UNSERVED_MESSAGE,
                ),
                $generation,
                groupJoinAttemptId: is_string($groupJoinAttemptId) ? $groupJoinAttemptId : null,
            );
        }
    }

    /**
     * Applies the order in one turn after its exact socket and generation have been confirmed.
     *
     * @param ConnectionsOrder $order Open group order with its immutable arguments
     * @param ConnectionsApplied $identity Authenticated publisher coordinates of the order
     * @param Closure(): bool $isCurrent Whether the order still owns the effect
     * @return Generator<int, void, mixed, ConnectionOrderResult> Bounded retirement before one application or comparison
     */
    private function applySocketGroupOrder(ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent): Generator
    {
        $operation = $order->groupOperation;
        $router = Hilos::$sr;
        if (!$isCurrent() || $router === null || $order->acceptKey === null || $operation === null) {
            return ConnectionOrderResult::Deferred;
        }
        $this->groupOrderTargets ??= new WeakMap();
        $target = $this->groupOrderTargets[$order] ?? $this->findWebSocketServer()?->clientTarget($order->acceptKey);
        if ($target?->getClient() === null) {
            return ConnectionOrderResult::Absent;
        }
        $this->groupOrderTargets[$order] = $target;
        $generation = $operation->membershipGeneration;
        if ($operation->kind === ConnectionsOrderKind::JoinGroup && $operation->groupJoinAttemptId !== null
            && !$router->hasLocalGroupJoin($target, $generation, $operation->group, $operation->groupJoinAttemptId)) {
            return ConnectionOrderResult::Stale;
        }
        if ($operation->kind === ConnectionsOrderKind::RevokeGroupJoin) {
            return $router->consumeLocalGroupJoin($target, $generation, $operation->group, $operation->groupJoinAttemptId) === null
                ? ConnectionOrderResult::Stale : ConnectionOrderResult::Applied;
        }
        $confirmed = $this->readConfirmedGroupGeneration($target->acceptKey);
        $observed = $router->observedLocalGroupGeneration($target);
        if (($observed !== null && $observed > $generation) || (is_int($confirmed) && $confirmed > $generation)) {
            if (is_int($confirmed)) {
                $router->observeLocalGroupGeneration($target, $confirmed);
                yield from $router->finishLocalGroupRetirement($target);
            }
            return $isCurrent() ? ConnectionOrderResult::Stale : ConnectionOrderResult::Deferred;
        }
        if (!is_int($confirmed)) {
            // The live socket can precede its connection row, even in a readable RT copy.
            return ConnectionOrderResult::Deferred;
        }
        $router->observeLocalGroupGeneration($target, $confirmed);
        yield from $router->finishLocalGroupRetirement($target);
        if (!$isCurrent() || Hilos::$sr !== $router) {
            return ConnectionOrderResult::Deferred;
        }
        if ($target->getClient() === null) {
            return ConnectionOrderResult::Absent;
        }
        $confirmed = $this->readConfirmedGroupGeneration($target->acceptKey);
        if (!is_int($confirmed) || $confirmed < $generation) {
            return ConnectionOrderResult::Deferred;
        }
        if ($confirmed > $generation || !$router->admitsLocalGroupGeneration($target, $generation)) {
            return ConnectionOrderResult::Stale;
        }

        switch ($operation->kind) {
            case ConnectionsOrderKind::JoinGroup:
                if ($operation->groupJoinAttemptId !== null
                    && $router->consumeLocalGroupJoin($target, $generation, $operation->group, $operation->groupJoinAttemptId) === null) {
                    return ConnectionOrderResult::Stale;
                }
                $router->subscribeLocalGroup(
                    $target,
                    new GroupJoinSignalData($operation->group, $target->acceptKey, $operation->params, $generation),
                    $operation->family,
                    $identity->key(),
                );
                return ConnectionOrderResult::Applied;
            case ConnectionsOrderKind::UpdateGroup:
                return $router->applyPreparedLocalGroupUpdate(
                    $target, $generation, $operation->group, $operation->groupOperationId, $operation->params,
                );
            case ConnectionsOrderKind::LeaveGroupFamily:
                return $router->leaveLocalGroupFamily($target, $operation->family, $generation);
            case ConnectionsOrderKind::CompareGroupFamily:
                return $router->compareLocalGroupFamily($target, $operation->family, $operation->group, $generation);
            default:
                return ConnectionOrderResult::Deferred;
        }
    }

    /**
     * @param string $acceptKey Connection whose previous memberships must end
     * @param int $throughMembershipGeneration Largest generation to remove
     * @param Closure(): bool $isCurrent Authority of the exact publisher copy
     * @return Generator<int, void, mixed, ConnectionOrderResult> Deferred start followed by the local cutoff
     */
    private function applyConnectionGroupLeave(
        string $acceptKey, int $throughMembershipGeneration, Closure $isCurrent,
    ): Generator {
        yield;
        if (!$isCurrent() || Hilos::$sr === null) {
            return ConnectionOrderResult::Deferred;
        }
        $target = $this->findWebSocketServer()?->clientTarget($acceptKey);
        if ($target === null) {
            return ConnectionOrderResult::Absent;
        }
        $router = Hilos::$sr;
        $this->applyLocalGroupLeaveThrough($target, $throughMembershipGeneration);
        yield from $router->finishLocalGroupRetirement($target);
        if (!$isCurrent() || Hilos::$sr !== $router) {
            return ConnectionOrderResult::Deferred;
        }
        return $target->getClient() === null ? ConnectionOrderResult::Absent : ConnectionOrderResult::Applied;
    }

    /**
     * @param SignalDispatch $dispatch Original browser operation
     * @param SignalDTO $signal Original request including its client name
     * @return Generator<int, void> Bounded original name lookup and one local preparation
     * @throws RandomException When the pending update cannot be identified
     */
    private function prepareGroupSubscriptionOperation(SignalDispatch $dispatch, SignalDTO $signal): Generator
    {
        $data = $signal->data;
        if (!$data instanceof WebSocketGroupSubscribeSignalDTO && !$data instanceof WebSocketGroupUpdateSubscriptionSignalDTO
            && !$data instanceof WebSocketGroupUnsubscribeSignalDTO) {
            return;
        }
        $target = $dispatch->clientTarget;
        $router = Hilos::$sr;
        $generation = $target === null ? null : $this->currentLocalGroupGeneration($target);
        $parkedGeneration = $signal->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION] ?? null;
        if ($generation === null || ($parkedGeneration !== null && $parkedGeneration !== $generation)) {
            $dispatch->cancel();
            return;
        }

        $acceptKey = $data->acceptKey;
        $requested = $data->group ?? $signal->signalName->getName();
        $meta = [SignalDTO::GROUP_MEMBERSHIP_GENERATION => $generation] + $signal->meta;
        $addressCurrent = $this->localGroupOperationGuard($target, $generation);
        if ($data instanceof WebSocketGroupSubscribeSignalDTO) {
            if (!$router->admitsLocalGroupGeneration($target, $generation)) {
                $dispatch->cancel();
                return;
            }
            $attemptId = RandomHelper::secureHex(self::GROUP_OPERATION_ID_BYTES);
            $meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] = $attemptId;
            $dispatch->groupOperation = $router->prepareLocalGroupJoin($target, $generation, $requested, $attemptId, $addressCurrent);
        } else {
            if ($data instanceof WebSocketGroupUnsubscribeSignalDTO) {
                foreach ($router->cancelLocalGroupJoins($target, $generation, $requested) as $attemptId => $origin) {
                    if ($origin instanceof WorkerClient) {
                        $this->cancelBrowserGroupAdmission(
                            new DaemonGroupAdmissionCanceledDTO($acceptKey, $generation, $attemptId), local: $origin,
                        );
                    } elseif ($origin instanceof PeerNodeSession) {
                        $this->findPeerServer()?->publishAddressedGroupCancellation($origin, new ConnectionsGroupRequest(
                            $acceptKey, new ConnectionsGroupOperation(
                                ConnectionsOrderKind::CancelGroupAdmission, $generation, groupJoinAttemptId: $attemptId,
                            ),
                        ));
                    }
                }
            }
            $revision = $router->groupSubscriptionRevision($acceptKey);
            $group = yield from $router->groupSubscriptionNameCandidates($acceptKey, $requested);
            if (Hilos::$sr !== $router || !$addressCurrent()
                || ($group === null && $router->groupSubscriptionRevision($acceptKey) !== $revision)
                || ($group !== null && $router->groupMembershipGeneration($acceptKey, $group) !== $generation)) {
                $dispatch->cancel();
                return;
            }

            if ($group !== null) {
                $meta[SignalDTO::RESOLVED_GROUP] = $group;
            }
            $id = $group !== null && $data instanceof WebSocketGroupUpdateSubscriptionSignalDTO
                ? $this->prepareLocalGroupUpdate($target, $generation, $requested, $group)
                : RandomHelper::secureHex(self::GROUP_OPERATION_ID_BYTES);
            if ($id === null) {
                $dispatch->cancel();
                return;
            }
            $meta[SignalDTO::GROUP_OPERATION_ID] = $id;
            if ($group !== null && $data instanceof WebSocketGroupUnsubscribeSignalDTO) {
                $router->unsubscribeFromGroup($group, $data);
            }
            $dispatch->groupOperation = $router->groupOperationAuthority($acceptKey, $requested, $group, $generation, $addressCurrent);
        }
        $dispatch->replaceSignal(new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $data, $meta));
    }

    /**
     * @param BrowserDeliveryTarget $target Exact physical recipient
     * @param ?int $revision Original decision, absent if the join preceded the first accepted language
     * @return TabTranslationDecision|ConnectionOrderResult Confirmed decision, an unfinished copy or an ended authority
     */
    private function confirmedTranslation(BrowserDeliveryTarget $target, ?int $revision): TabTranslationDecision|ConnectionOrderResult
    {
        $key = $target->acceptKey;
        if ($target->getClient() === null || Hilos::$sr === null) {
            return ConnectionOrderResult::Absent;
        }
        $generation = $this->readConfirmedGroupGeneration($key);
        if (!is_int($generation)) {
            // A new connection can receive a peer reply before its very first row.
            return $generation === ConnectionOrderResult::Absent && Hilos::$sr->observedLocalGroupGeneration($target) === null
                ? ConnectionOrderResult::Deferred : $generation;
        }
        // Observing a new recipient cuts off the previous one before capturing any group positions.
        Hilos::$sr->observeLocalGroupGeneration($target, $generation);
        $decision = TabTranslationDecision::capture($key);
        if ($decision?->generation !== $generation || !Hilos::$sr->admitsLocalGroupGeneration($target, $generation)) {
            return ConnectionOrderResult::Stale;
        }
        if ($revision !== null && $decision->revision === null) {
            // A generation can have changed before its first decision. The old number cannot return.
            return Hilos::$rt->sessionConnectionsSource()->get($key)->translationRevision >= $revision
                ? ConnectionOrderResult::Stale : ConnectionOrderResult::Deferred;
        }
        return $decision->revision < $revision ? ConnectionOrderResult::Deferred : $decision;
    }

    /** @param BrowserDeliveryTarget $target One socket awaiting an RT fact, regardless of the number of frames behind its head */
    private function awaitTranslationCopy(BrowserDeliveryTarget $target): void
    {
        $slot = $this->translationSlots[$target->acceptKey] ?? null;
        if ($slot !== null) {
            if ($this->translationTargets[$slot] === $target) {
                return;
            }
            $this->forgetTranslationWait($this->translationTargets[$slot]);
        }
        $slot = ++$this->translationWaitSequence;
        $this->translationSlots[$target->acceptKey] = $slot;
        $this->translationTargets[$slot] = $target;
        ($this->translationWaits ??= new SignalHoldIndex())->add($slot);
    }

    /** @param BrowserDeliveryTarget $target Original socket that ended or took its wake */
    private function forgetTranslationWait(BrowserDeliveryTarget $target): void
    {
        $slot = $this->translationSlots[$target->acceptKey] ?? null;
        if ($slot !== null && $this->translationTargets[$slot] === $target) {
            unset($this->translationSlots[$target->acceptKey], $this->translationTargets[$slot]);
            $this->translationWaits->remove($slot);
        }
    }

    /** @param ?string $key Changed connection, or null for confirmation of the collection */
    private function wakeTranslationCopies(?string $key): void
    {
        if ($this->translationTargets === []) {
            return;
        }
        if ($key !== null) {
            if (isset($this->translationSlots[$key])) {
                $this->resumeTranslationCopy($this->translationTargets[$this->translationSlots[$key]]);
            }
            return;
        }

        $slots = $this->translationWaits->candidates();
        $this->dispatchSourceWork(function () use ($slots): Generator {
            foreach ($slots as $slot) {
                $this->resumeTranslationCopy($this->translationTargets[$slot]);
                yield;
            }
        }, null, defer: true);
    }

    /** @param BrowserDeliveryTarget $target Exact socket that was waiting when this fact arrived */
    private function resumeTranslationCopy(BrowserDeliveryTarget $target): void
    {
        $this->forgetTranslationWait($target);
        $client = $target->getClient();
        if ($client === null) {
            return;
        }
        $client->wakeTranslationWriter();
        $state = $client->translations();
        if ($state->pending !== null) {
            $this->observeTranslationHandshake($target, $state->pending);
        }
        if ($state->interrupted !== null) {
            $walk = $state->interrupted;
            $state->interrupted = null;
            $this->dispatchSourceWork(static fn (): Generator => $walk, null, defer: true);
        }
        if ($state->listsOwed) {
            $state->listsOwed = false;
            $decision = $this->reportedTranslation($target);
            if ($decision?->revision !== null) {
                $router = Hilos::$sr;
                $walk = $this->sendOwedGroupLists($router, $target, $router->translatedGroupCandidates($target, $decision->generation));
                $this->dispatchSourceWork(static fn (): Generator => $walk, null, defer: true);
            }
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Recipient of the admitted handshake, including a deferred guest reply
     * @param HandshakeResponseSignalData $response Original decision, never restamped at delivery
     */
    private function observeTranslationHandshake(BrowserDeliveryTarget $target, HandshakeResponseSignalData $response): void
    {
        $revision = $response->translationRevision;
        $state = $target->getClient()?->translations();
        if ($revision === null || $state === null || $revision <= $state->confirmedRevision || $revision < $state->pending?->translationRevision) {
            return;
        }
        $decision = $this->confirmedTranslation($target, $revision);
        if ($decision === ConnectionOrderResult::Deferred) {
            $state->pending = $response;
            $this->awaitTranslationCopy($target);
            return;
        }
        $state->pending = null;
        if (!$decision instanceof TabTranslationDecision || $decision->revision !== $revision
            || $decision->languageId !== ($response->tabLanguage[TabLanguage::languageId] ?? null)
            || $response->selfId !== Hilos::$rt->sessionConnectionsSource()->get($target->acceptKey)->userId) {
            return;
        }
        $first = $state->generation !== $decision->generation;
        $state->generation = $decision->generation;
        $state->confirmedRevision = $revision;
        $state->interrupted = null;
        $walk = $this->refreshTranslatedGroups($target, $decision, $first);
        $this->dispatchSourceWork(static fn (): Generator => $walk, null, defer: true);
    }

    /**
     * @param BrowserDeliveryTarget $target Socket receiving that handshake
     * @param TabTranslationDecision $decision Accepted decision on that socket
     * @param bool $first Whether unanswered joins can supply this generation's first decision themselves
     * @return Generator<int, void> One visit per original position, including skips
     */
    private function refreshTranslatedGroups(BrowserDeliveryTarget $target, TabTranslationDecision $decision, bool $first = false): Generator
    {
        if ($decision->revision === null || $decision->generation === null || !$decision->isCurrent($target->acceptKey)) {
            return $this->emptySignalDelivery();
        }
        $router = Hilos::$sr;
        return $this->sendTranslatedGroupRefreshes(
            $router, $target, $decision, $router->translatedGroupCandidates($target, $decision->generation), $first,
        );
    }

    /**
     * @param SignalRouter $router Original socket master's membership registry
     * @param BrowserDeliveryTarget $target Exact local socket
     * @param TabTranslationDecision $decision Original accepted pair
     * @param Generator<int|string, ?GroupSubscription> $entries Finite cohort captured before the first portion
     * @param bool $first Whether the first answer is sufficient for an unanswered join that no later list has passed by
     * @param bool $advance Whether this cursor's current position was already visited
     * @return Generator<int, void> Bounded work for the signal dispatcher
     */
    private function sendTranslatedGroupRefreshes(
        SignalRouter $router, BrowserDeliveryTarget $target, TabTranslationDecision $decision, Generator $entries, bool $first,
        bool $advance = false,
    ): Generator {
        while ($router === Hilos::$sr && $router->admitsLocalGroupGeneration($target, $decision->generation)) {
            $copy = $this->confirmedTranslation($target, $decision->revision);
            if ($copy === ConnectionOrderResult::Deferred) {
                // Preserve the finite tail and resume before the next visit, without recapturing later joins.
                $state = $target->getClient()->translations();
                if ($state->confirmedRevision === $decision->revision) {
                    $state->interrupted = $this->sendTranslatedGroupRefreshes($router, $target, $decision, $entries, $first, $advance);
                    $this->awaitTranslationCopy($target);
                }
                return;
            }
            if (!$copy instanceof TabTranslationDecision || $copy->generation !== $decision->generation || $copy->revision !== $decision->revision) {
                return;
            }
            if ($advance) {
                $entries->next();
            }
            if (!$entries->valid()) {
                return;
            }
            $entry = $entries->current();
            if ($entry !== null && (!$first || $entry->translations->answered || $entry->translations->listOwed)) {
                $this->requestTranslatedGroupRefresh($router, $target, $copy, $entries->key(), $entry);
            }
            $advance = true;
            yield;
        }
    }

    /**
     * @param SignalRouter $router Owner of this join
     * @param BrowserDeliveryTarget $target Exact socket
     * @param TabTranslationDecision $decision Current confirmed decision
     * @param string $group Full group name
     * @param GroupSubscription $entry Current admission
     */
    private function requestTranslatedGroupRefresh(
        SignalRouter $router, BrowserDeliveryTarget $target, TabTranslationDecision $decision, string $group, GroupSubscription $entry,
    ): void {
        $revision = $decision->revision;
        $translations = $entry->translations;
        if ($translations->listOwed && $revision !== null) {
            // An answer older than the missed list may have arrived since. It must not stand for the one requested here.
            $translations->beginEdition();
            $translations->listOwed = false;
        } elseif ($translations->requestedRevision >= $revision || $translations->queuedRevision >= $revision) {
            return;
        }
        $generation = $entry->membershipGeneration;
        $operationId = $entry->groupOperationId;
        $edition = $translations->edition;
        $translations->requestedRevision = $revision;
        $send = new LocalAgentSignalSend(
            $router->nextAgentSendId(),
            // Both preparation and transport can fail before an earlier streamed decision reaches this copy.
            masterFailure: fn () => $this->agentManagerDaemon->afterStreamedWrites(
                fn () => $this->refuseTranslatedGroupRefresh($target, $group, $generation, $operationId, $revision, $edition),
            ),
        );
        try {
            $request = new TranslatedGroupRefreshSignalData(
                $target->acceptKey, $group, $generation, $operationId, $revision, $decision->languageId, $decision->variantLocaleId,
            );
        } catch (InvalidFormatException $failure) {
            Logger::error('Cannot prepare a translated group refresh: ' . $failure->getMessage());
            $send->failMasterAdmission();
            return;
        }
        $this->sendMasterSignal(HilosAgentType::HILOS_I18N_LIBRARY, null, HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH, $request, $send);
    }

    /**
     * @param BrowserDeliveryTarget $target Socket about to be given content in its own language
     * @return ?TabTranslationDecision Decision its handshake already brought, or its confirmed absence; null while the socket has to wait
     */
    private function reportedTranslation(BrowserDeliveryTarget $target): ?TabTranslationDecision
    {
        $state = $target->getClient()?->translations();
        $decision = $this->confirmedTranslation($target, null);
        // A copy restored behind the reported decision is as unconfirmed as a lost one.
        if ($decision === ConnectionOrderResult::Deferred || ($decision instanceof TabTranslationDecision
            && $this->confirmedTranslation($target, $state->confirmedRevision) === ConnectionOrderResult::Deferred)) {
            $state->listsOwed = true;
            $this->awaitTranslationCopy($target);
            return null;
        }
        // The walk of the handshake still on its way serves the joins it finds owing a list.
        return $decision instanceof TabTranslationDecision && $state->pending === null
            && ($decision->revision === null || $decision->revision === $state->confirmedRevision) ? $decision : null;
    }

    /**
     * @param SignalRouter $router Original socket master's membership registry
     * @param BrowserDeliveryTarget $target Exact local socket whose copy has just been confirmed
     * @param Generator<int|string, ?GroupSubscription> $entries Joins of this socket alone
     * @return Generator<int, void> One visit per join, stopping for a decision or a copy still on its way
     */
    private function sendOwedGroupLists(SignalRouter $router, BrowserDeliveryTarget $target, Generator $entries): Generator
    {
        foreach ($entries as $group => $entry) {
            if ($router !== Hilos::$sr) {
                return;
            }
            if ($entry?->translations->listOwed) {
                $decision = $this->reportedTranslation($target);
                if ($decision?->revision === null) {
                    return;
                }
                $this->requestTranslatedGroupRefresh($router, $target, $decision, $group, $entry);
            }
            yield;
        }
    }

    /**
     * Gives one join of a translated group the content of its own reader. The browser never gets the editions themselves.
     *
     * Each update begins a new edition of the join's answer, so only the newest content leaves the socket's queue.
     *
     * @param SignalDispatch $dispatch Original update, whose editions are indexed once for all its recipients
     * @param SignalDTO $signal Update of the whole group
     * @param string $group Full group name
     * @param Destination $destination One recipient captured from the group
     * @return Generator<int, void> Bounded physical delivery, empty for a join that has to wait or ask
     * @throws InvalidArgumentException When the answer cannot be named or numbered
     */
    private function translatedGroupDelivery(SignalDispatch $dispatch, SignalDTO $signal, string $group, Destination $destination): Generator
    {
        if (!$dispatch->framePrepared) {
            $dispatch->framePrepared = true;
            $update = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($update instanceof TranslatedGroupSignalData) {
                $dispatch->translatedGroup = new TranslatedGroupFrames($signal, $group, $update);
            } else {
                Logger::error("Translated group update dropped: {$signal->signalName->getName()} for {$group} carries no editions");
            }
        }
        $router = Hilos::$sr;
        $frames = $dispatch->translatedGroup;
        $entry = $destination instanceof WebSocketDestination && $router->isCurrentClientDestination($destination)
            ? $destination->subscription : null;
        if ($frames === null || !$entry instanceof GroupSubscription || $entry->translations === null) {
            return;
        }

        $target = $entry->target;
        $translations = $entry->translations;
        $translations->beginEdition();
        $decision = $this->reportedTranslation($target);
        if ($decision === null) {
            $translations->listOwed = true;
            return;
        }
        if (!$frames->serves($decision)) {
            // The tab still stands on a language or locale whose row is gone.
            $this->requestTranslatedGroupRefresh($router, $target, $decision, $group, $entry);
            return;
        }
        $answersJoin = $decision->revision === null || $translations->answeredRevision !== $decision->revision;
        $frame = $frames->frame($decision, $answersJoin, $this->prepareSignalFrame(...));
        if ($frame === null) {
            return;
        }
        $translations->answered = true;
        $translations->listOwed = false;
        $generation = $entry->membershipGeneration;
        $operationId = $entry->groupOperationId;
        // The join outlives changes to its parameters and to the page, and its delivery state names it exactly.
        $current = static fn (): bool => Hilos::$sr === $router
            && $router->confirmedGroupDestination($target, $group, $generation, $operationId)?->subscription->translations === $translations;
        yield from $this->walkTargetClientFrame(
            $dispatch, $target,
            $frame->withGroupAuthority($current)->withTranslation($this->translationDelivery($target, $decision->revision, $group, $entry)),
            null,
        );
    }

    /**
     * @param BrowserDeliveryTarget $target Exact recipient of the answer
     * @param ?int $revision Decision read by the producer, absent for a join before the first decision
     * @param ?string $name Full group address, absent for a page
     * @param ?GroupSubscription $entry Original join, whose delivery state survives changes of parameters
     * @param ?PageHandoffIdentity $identity Identity carried by the original page reply
     * @param ?PageReturnAdmission $admission Exact peer refusal authority, independent of delivery completion
     * @param ?Closure(): void $bindProfile Page membership to establish on confirmed admission
     * @return TranslationDelivery A stale answer cannot pay a later request, even after packing
     */
    private function translationDelivery(
        BrowserDeliveryTarget $target, ?int $revision, ?string $name = null, ?GroupSubscription $entry = null,
        ?PageHandoffIdentity $identity = null, ?PageReturnAdmission $admission = null, ?Closure $bindProfile = null,
    ): TranslationDelivery {
        $owner = WeakReference::create($this);
        $router = Hilos::$sr;
        $generation = $entry?->membershipGeneration;
        $group = $entry?->translations;
        $edition = $group?->edition;
        $check = static function (bool $writing) use (
            $owner, $target, $revision, &$generation, $group, $edition, $name, $entry, $router, $admission,
        ): ConnectionOrderResult {
            $master = $owner->get();
            if ($master === null || $router !== Hilos::$sr || ($group !== null && ($group->edition !== $edition
                || $group->requestedRevision > $revision
                || ($group->deliveredRevision !== null && $group->deliveredRevision >= $revision) || $group->queuedRevision > $revision))) {
                return ConnectionOrderResult::Stale;
            }
            $decision = $master->confirmedTranslation($target, $revision);
            if ($decision === ConnectionOrderResult::Deferred) {
                if ($writing) {
                    $master->awaitTranslationCopy($target);
                }
                return $decision;
            }
            if (!$decision instanceof TabTranslationDecision) {
                return ConnectionOrderResult::Stale;
            }
            $generation ??= $decision->generation;
            if ($generation !== $decision->generation
                || ($admission !== null && (!($admission->current)() || !$admission->matchesIdentity($target->acceptKey)))) {
                return ConnectionOrderResult::Stale;
            }
            if ($decision->revision === $revision) {
                return ConnectionOrderResult::Applied;
            }
            // The first answer may arrive after the initial walk skipped this still-unanswered join.
            if ($entry !== null && $target->getClient()->translations()->confirmedRevision === $decision->revision) {
                $master->requestTranslatedGroupRefresh($router, $target, $decision, $name, $entry);
            }
            return ConnectionOrderResult::Stale;
        };
        return new TranslationDelivery($revision, $check, $group, $identity, $bindProfile);
    }

    /**
     * The transport owns one terminal outcome. Only the addressed group answer can supply content.
     *
     * @param BrowserDeliveryTarget $target Original socket incarnation
     * @param string $group Full accepted name
     * @param int $generation Original membership generation
     * @param string $operationId Admission whose request failed
     * @param int $revision Original decision behind the request
     * @param int $edition Content the request asked for, retired once a newer list reached the join
     * @throws InvalidArgumentException When the refusal cannot be named or numbered
     */
    private function refuseTranslatedGroupRefresh(
        BrowserDeliveryTarget $target, string $group, int $generation, string $operationId, int $revision, int $edition,
    ): void {
        $router = Hilos::$sr;
        $entry = $router?->confirmedGroupDestination($target, $group, $generation, $operationId)?->subscription;
        if (!$entry instanceof GroupSubscription || $entry->translations?->requestedRevision !== $revision
            || $entry->translations->edition !== $edition || $entry->translations->queuedRevision >= $revision) {
            return;
        }
        $decision = TabTranslationDecision::capture($target->acceptKey);
        if ($decision?->generation !== $generation || $decision->revision !== $revision) {
            return;
        }
        $router->queueGroupSubscriptionAnswer(
            new SignalSource(SignalSource::DAEMON), $target->acceptKey, GroupSubscriptionErrorSignalData::internalError($group, $revision),
            $generation, $operationId, acceptedGroup: $group,
        );
    }

    /**
     * @param string $acceptKey Client waiting for group admission
     * @return bool Whether a live socket still waits for its confirmed connection row
     */
    public function groupAdmissionPending(string $acceptKey): bool
    {
        $target = $this->findWebSocketServer()?->clientTarget($acceptKey);
        return $target !== null && $this->currentLocalGroupGeneration($target) === null;
    }

    /**
     * Reads the current connection row and retires older generations at its exact transport.
     *
     * @param BrowserDeliveryTarget $target Original local browser address
     * @return ?int Fresh confirmed generation, absent while the row cannot certify this address
     */
    public function currentLocalGroupGeneration(BrowserDeliveryTarget $target): ?int
    {
        if ($target->getClient() === null) {
            return null;
        }
        $generation = $this->confirmedGroupGeneration($target->acceptKey);
        return $generation !== null && Hilos::$sr?->observeLocalGroupGeneration($target, $generation) === $generation ? $generation : null;
    }

    /**
     * @param string $acceptKey Connection named by the operation
     * @return ?int Generation from a readable confirmed copy, including a confirmed guest row
     */
    public function confirmedGroupGeneration(string $acceptKey): ?int
    {
        $generation = $this->readConfirmedGroupGeneration($acceptKey);
        return is_int($generation) ? $generation : null;
    }

    /**
     * @param string $acceptKey Connection named by the operation
     * @return int|ConnectionOrderResult Confirmed generation, confirmed absence, or an unfinished copy
     */
    private function readConfirmedGroupGeneration(string $acceptKey): int|ConnectionOrderResult
    {
        $connections = Hilos::$rt?->connectionsRegistry();
        $collection = $connections?->getCollectionName();
        $confirmation = $this->rtCopyConfirmation();
        if ($collection === null || !$confirmation->isRead($collection) || $confirmation->isAwaited($collection)
            || RtStaleness::staleSince($collection, $acceptKey) !== null) {
            return ConnectionOrderResult::Deferred;
        }
        try {
            return ($connections[$acceptKey] ?? null)?->membershipGeneration ?? ConnectionOrderResult::Absent;
        } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException) {
            return ConnectionOrderResult::Deferred;
        }
    }

    /**
     * Reads the authenticated person and membership generation from a confirmed connection row.
     *
     * @param BrowserDeliveryTarget $target Exact local socket address
     * @param ?PageHandoffIdentity $expectedIdentity Identity carried by an identity-routed answer, when present
     * @return ?array{int, int} Authenticated user id and confirmed membership generation, absent while unconfirmed or anonymous
     */
    private function readConfirmedLocalGroupIdentity(
        BrowserDeliveryTarget $target,
        ?PageHandoffIdentity $expectedIdentity = null,
    ): ?array {
        if ($target->getClient() === null) {
            return null;
        }
        $acceptKey = $target->acceptKey;
        $connections = Hilos::$rt?->connectionsRegistry();
        $collection = $connections?->getCollectionName();
        $confirmation = $this->rtCopyConfirmation();
        if ($collection === null || !$confirmation->isRead($collection) || $confirmation->isAwaited($collection)
            || RtStaleness::staleSince($collection, $acceptKey) !== null) {
            return null;
        }
        try {
            $connection = $connections[$acceptKey] ?? null;
        } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException) {
            return null;
        }
        if ($connection === null) {
            return null;
        }
        $userId = $connection->userId;
        if ($userId === null || $userId <= 0) {
            return null;
        }
        if ($expectedIdentity !== null) {
            if ($expectedIdentity->collectionKey !== $collection || $expectedIdentity->userId !== $userId) {
                return null;
            }
            $sessionId = $connection instanceof ViewHilosSessionConnection ? $connection->sessionId : null;
            if ($expectedIdentity->sessionId !== $sessionId) {
                return null;
            }
        }
        if (Hilos::$browser !== null) {
            $browserIdentity = Hilos::$browser->connectionIdentity($acceptKey);
            if ($browserIdentity->pending || $browserIdentity->userId !== $userId) {
                return null;
            }
        }
        $generation = $connection->membershipGeneration;
        if (Hilos::$sr?->observeLocalGroupGeneration($target, $generation) !== $generation) {
            return null;
        }

        return [$userId, $generation];
    }

    /**
     * @param BrowserDeliveryTarget $target Exact local address captured for this join
     * @param GroupJoinSignalData $join Admitted membership at a named identity generation
     */
    public function applyLocalGroupJoin(BrowserDeliveryTarget $target, GroupJoinSignalData $join): void
    {
        if ($target->acceptKey === $join->acceptKey && $join->membershipGeneration !== null
            && $this->currentLocalGroupGeneration($target) === $join->membershipGeneration) {
            Hilos::$sr?->subscribeLocalGroup($target, $join);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact local address captured for this removal
     * @param int $through Highest original generation that the order retires
     */
    public function applyLocalGroupLeaveThrough(BrowserDeliveryTarget $target, int $through): void
    {
        if ($target->getClient() !== null) {
            Hilos::$sr?->beginLocalGroupRetirement($target, $through);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Original local browser address
     * @param int $generation Generation presented by the operation
     * @param string $requested Original requested group name
     * @param ?string $resolved Full name found in the registry, absent for an ordinary missing membership
     * @return ?GroupOperationAuthority Exact name and address observations on the confirmed generation
     */
    public function prepareLocalGroupOperation(
        BrowserDeliveryTarget $target, int $generation, string $requested, ?string $resolved,
    ): ?GroupOperationAuthority {
        if ($this->currentLocalGroupGeneration($target) !== $generation) {
            return null;
        }
        return Hilos::$sr?->groupOperationAuthority(
            $target->acceptKey, $requested, $resolved, $generation, $this->localGroupOperationGuard($target, $generation),
        );
    }

    /**
     * Captures a pending update before its owner assesses new parameters.
     *
     * @param BrowserDeliveryTarget $target Original socket address
     * @param int $generation Original connection generation
     * @param string $requested Name requested by the browser
     * @param string $resolved Full name resolved at the socket master
     * @return ?string Server-issued id for the owner verdict, absent when the membership cannot be prepared
     * @throws RandomException When an opaque update id cannot be minted
     */
    public function prepareLocalGroupUpdate(BrowserDeliveryTarget $target, int $generation, string $requested, string $resolved): ?string
    {
        $authority = $this->prepareLocalGroupOperation($target, $generation, $requested, $resolved);
        if ($authority === null) {
            return null;
        }
        return Hilos::$sr?->rememberLocalGroupUpdate(
            RandomHelper::secureHex(self::GROUP_OPERATION_ID_BYTES), new PreparedGroupUpdate($target, $resolved, $generation, $authority),
        );
    }

    /**
     * @param BrowserDeliveryTarget $target Original socket address whose pending update ended
     * @param string $operationId Exact operation whose owner did not admit it
     */
    public function revokeLocalGroupUpdate(BrowserDeliveryTarget $target, string $operationId): void
    {
        Hilos::$sr?->revokeLocalGroupUpdate($target, $operationId);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact address originally captured
     * @param ?int $generation Confirmed generation at preparation, absent during initial readiness
     * @return Closure(): bool Rechecks the same address and the same confirmed identity
     */
    private function localGroupOperationGuard(BrowserDeliveryTarget $target, ?int $generation): Closure
    {
        $owner = WeakReference::create($this);
        return static function () use ($owner, $target, $generation): bool {
            $master = $owner->get();
            return $master !== null && $target->getClient() !== null && $master->currentLocalGroupGeneration($target) === $generation
                && ($generation !== null || Hilos::$sr?->observedLocalGroupGeneration($target) === null);
        };
    }

    /**
     * @param BrowserDeliveryTarget $target Destination resolved by the physical socket index
     * @param GroupSubscription $subscription Captured membership for this publication
     * @return bool Whether the subscription can still reach this address and identity
     */
    private function isCurrentGroupDelivery(BrowserDeliveryTarget $target, GroupSubscription $subscription): bool
    {
        if ($subscription->pageScope !== null
            && ($subscription->pageOpeningId === null
                || $target->getClient()?->isCurrentPageSubscription($subscription->pageScope, $subscription->pageOpeningId) !== true)) {
            return false;
        }
        $generation = $this->currentLocalGroupGeneration($target);
        if ($subscription->target !== null) {
            return $subscription->target === $target && $subscription->membershipGeneration === $generation;
        }
        return Hilos::$sr?->observedLocalGroupGeneration($target) === null || $subscription->membershipGeneration === $generation;
    }

    /**
     * The final send door also runs inside nested peer and predecessor continuations.
     *
     * @param SignalDispatch $dispatch Exact original delivery being guarded
     * @throws Throwable When canceling the stale lifetime encounters a disposal failure
     */
    private function guardGroupOperation(SignalDispatch $dispatch): void
    {
        $this->signalDispatcher()->guardGroupOperation($dispatch);
    }
}
