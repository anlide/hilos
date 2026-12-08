<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerPackedUpload;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\UploadWorkerAssignment;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentNotLinkedToWorkerException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Environment\Exception\EnvException;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Files\Upload\DTO\UploadCreditSignalData;
use Hilos\Files\Upload\DTO\UploadInitReplyDTO;
use Hilos\Files\Upload\DTO\UploadOwnerCheckResultSignalData;
use Hilos\Files\Upload\DTO\UploadOwnerCheckSignalData;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\View\Item\HilosUpload;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Utils\Logger;
use LogicException as NativeLogicException;
use Random\RandomException;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * The daemon's sole upload ledger and its transport metadata, with no database or payload copies.
 *
 * Hilos::$rt->hilosUploads (owned by UploadsAgent) supplies the replicated declaration/FSM.
 * Permissions, parser state and receipt/channel lifetimes belong to this master alone and die
 * with its queues, per framework-first.md, rt-context.md and architecture/truth-source.md.
 */
final class UploadMemoryMaster implements UploadMemoryDeliverySink
{
    private readonly UploadMemoryPool $pool;

    /** @var array<string, UploadMemoryInput> Admission owned by each live real socket */
    private array $inputs = [];

    /** @var array<string, array<string, UploadMemoryCreditDemand>> Small metadata waits by socket/upload */
    private array $demands = [];

    /**
     * @var array<string, array<int, array{
     *     next: UploadMemoryOpening, previous: ?WeakReference<UploadMemoryOpening>, session: ?PeerNodeSession, bytes: int
     * }>> Original declaration, window and return path by socket and exact opening
     */
    private array $pendingInits = [];

    /** @var WeakMap<WebSocketActionSignalDTO, bool> Socket requests already seen before their outgoing route was selected */
    private readonly WeakMap $seenInits;

    /** @var ?WeakReference<UploadMemoryDeclarationObserver> The mounted source bus owns the observer */
    private ?WeakReference $declarationObserver = null;

    /** @var WeakMap<UploadMemoryOpening, true|UploadMemoryReady> Terminals waiting for a file fact or their competing init result */
    private readonly WeakMap $pendingTerminals;

    /** @var WeakMap<UploadMemoryOpening, array<string, UploadStateSignalData>> Latest progress per phase awaiting its replica */
    private readonly WeakMap $pendingProgress;

    /** @var WeakMap<UploadMemoryOpening, UploadMemoryReady> Untracked redeclarations waiting for their new row */
    private readonly WeakMap $untrackedReady;

    /** @var WeakMap<object, int> Incarnations of local owners, their IPCs and assignments while alive */
    private readonly WeakMap $ownerIncarnations;
    private ?AgentManagerDaemon $ownerRoster = null;
    /** @var array<string, UploadOwnerCheck> Return addresses indexed only while their original init slot is occupied */
    private array $ownerChecks = [];
    /** @var WeakMap<UploadMemoryOpening, WeakReference<Closure>> Checked READY awaiting admission before choosing its opening */
    private readonly WeakMap $checkedReadyWrites;
    /** @var WeakMap<UploadMemoryCreditDemand, WeakReference<Closure>> First window whose guard still owns the Cancel correlations */
    private readonly WeakMap $firstCreditWrites;
    /** @var WeakMap<UploadMemoryOpening, WeakReference<Closure>> Negative reads whose socket write still owns the init slot */
    private readonly WeakMap $absenceWrites;

    /** @var WeakMap<WebSocketFrameBinarySignalDTO, UploadMemoryReceipt> Associations which never retain a raw payload */
    private readonly WeakMap $frameReceipts;

    /** @var array<string, WeakReference<WebSocketFrameBinarySignalDTO>> Unassigned receipts watching actual payload deletion */
    private array $pendingReceipts = [];

    /** @var array<string, WeakReference<Closure>> Serialized upload lines still in their RT turn or worker write buffer */
    private array $pendingWrites = [];

    /** @var array<string, UploadMemoryCreditDemand|UploadMemoryPeerWindow> Issuing demand on send, original window on receive */
    private array $pendingFiles = [];

    /** @var WeakMap<WorkerClient, string> Exact channel incarnations, never reusable worker indexes */
    private readonly WeakMap $channels;

    private int $channelSequence = 0;

    private bool $needsWake = false;

    private ?UploadWorkerAssignment $lastUploadAssignment = null;

    private ?PeerServer $peerServer = null;

    private ?string $nodeId = null;

    /** @var array<int, UploadMemoryPeer> Metadata belongs to exact node session objects */
    private array $peers = [];

    /** @var array<string, array<string, UploadMemoryRemoteUpload>> Uploads pinned before their first remote grant */
    private array $remoteUploads = [];

    /** @var array<string, UploadMemoryTestDelivery> Test-only metadata, never materialized before admission */
    private array $testDeliveries = [];

    private int $testSequence = 0;

    /**
     * @param string $generation Unique node/master boot identity
     * @throws LogicException When the generation is empty
     */
    public function __construct(private readonly string $generation)
    {
        $this->pool = new UploadMemoryPool(0, $generation);
        $this->frameReceipts = new WeakMap();
        $this->channels = new WeakMap();
        $this->seenInits = new WeakMap();
        $this->pendingTerminals = new WeakMap();
        $this->pendingProgress = new WeakMap();
        $this->untrackedReady = new WeakMap();
        $this->ownerIncarnations = new WeakMap();
        $this->checkedReadyWrites = new WeakMap();
        $this->firstCreditWrites = new WeakMap();
        $this->absenceWrites = new WeakMap();
    }

    /** @param AgentManagerDaemon $roster This master's live worker IPC assignments */
    public function bindOwnerRoster(AgentManagerDaemon $roster): void
    {
        $this->ownerRoster = $roster;
    }

    /**
     * Advance an already answered init only after the competing file has ended.
     *
     * @throws InvalidArgumentException When an owner or socket signal cannot be named
     * @throws LogicException When an unused window cannot be canceled
     * @throws PeerTransportException When a remote window cannot be released
     */
    private function advanceOwnerCheck(UploadMemoryInput $input, UploadMemoryOpening $opening): void
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        if (($this->pendingInits[$key][spl_object_id($opening)]['next'] ?? null) !== $opening) {
            return;
        }
        $check = $opening->ownerCheck;
        $previous = $opening->intervening;
        $visible = $input->opening($file);
        $expected = $opening->recheckingInstalled ? $opening : $previous;
        if ($expected === null || ($visible !== $expected && ($visible !== null || $opening->recheckingInstalled))
            || $expected->retired || $opening->retired || $opening->terminal !== null) {
            $this->forgetInit($opening);
            return;
        }
        if ($previous !== null && $previous->terminal === null && !$previous->lostFile()) {
            return;
        }
        if (isset($this->absenceWrites[$opening])) {
            return;
        }
        if ($check?->accepting === false) {
            if ($check->isCurrent()) {
                $this->finishAbsentOpening($opening, $check);
                return;
            }
            unset($this->ownerChecks[$check->id]);
            $check = $opening->ownerCheck = null;
        }
        if ($check !== null && (!$check->hasSameOwner() || ($check->positiveExpired && $check->accepting === true))) {
            unset($this->ownerChecks[$check->id]);
            $check = $opening->ownerCheck = null;
            unset($this->checkedReadyWrites[$opening]);
            $opening->confirmedReady = null;
        }
        if ($check !== null) {
            if ($opening->ownerStillAccepts() && $this->canAcceptOpening($input, $opening)) {
                if ($opening->ready) {
                    $opening->awaitingOwner = false;
                    if ($opening->recheckingInstalled) {
                        $this->forgetInit($opening, installed: true);
                        $this->activateOpening($input, $opening);
                    } else {
                        $this->acceptOpening($input, $opening, null);
                    }
                } elseif (!isset($this->checkedReadyWrites[$opening])) {
                    $this->queueCheckedReady($input, $opening, $check);
                }
            }
            return;
        }

        $this->issueOwnerCheck($opening, $opening->requestId, $opening->ownerTmpIndex);
    }

    /** Keep the competing slots and the single demand until this particular positive read reaches the socket. */
    private function queueCheckedReady(UploadMemoryInput $input, UploadMemoryOpening $opening, UploadOwnerCheck $check): void
    {
        $key = $opening->acceptKey;
        $state = new UploadStateSignalData($opening->file, UploadPhase::READY->value, 0, $opening->declaredSize);
        $current = function () use ($key, $input, $opening, $check): bool {
            $visible = $input->opening($opening->file);
            $permitted = ($this->pendingInits[$key][spl_object_id($opening)]['next'] ?? null) === $opening
                && $opening->ownerCheck === $check && $opening->ownerStillAccepts() && !$opening->intervening?->retired
                && ($visible === null || $visible === $opening->intervening) && $this->canAcceptOpening($input, $opening);
            if (!$permitted && $opening->ownerCheck === $check) {
                unset($this->checkedReadyWrites[$opening]);
                $this->needsWake = true;
            }
            return $permitted;
        };
        $this->checkedReadyWrites[$opening] = WeakReference::create($current);
        Hilos::$sr->queueGuardedSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($state, targetAcceptKey: $key), $current);
    }

    /** Address one read for this opening or the exact sibling whose earlier negative evidence expired. */
    private function issueOwnerCheck(UploadMemoryOpening $opening, string $requestId, string $tmpIndex): void
    {
        $key = $opening->acceptKey;
        $placement = Hilos::$cluster?->placement();
        $assignment = $placement?->uploadWorkerAssignment();
        if (($placement !== null || $this->peerServer !== null) && $assignment === null) {
            return;
        }
        $session = $assignment !== null && !$assignment->local ? $this->peerServer?->uploadSessionToNode($assignment->nodeId) : null;
        if ($assignment !== null && !$assignment->local && $session === null) {
            return;
        }
        $attempt = new UploadOwnerCheck(($assignment?->checkAddress() ?? 'local') . ':' . $this->generation . ':' . ++$this->channelSequence,
            $requestId, $assignment, $session);
        $query = new UploadOwnerCheckSignalData($attempt->id, $key, $requestId, $opening->file, $tmpIndex);
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_OWNER_CHECK), new AgentSignalData($query));
        $pending = fn (): bool => ($this->pendingInits[$key][spl_object_id($opening)]['next'] ?? null) === $opening
            && ($requestId === $opening->requestId ? $opening->ownerCheck : ($opening->absentSiblings[$tmpIndex] ?? null)) === $attempt
            && $attempt->isCurrent();
        $local = $session === null ? $this->bindOwnerCheck($signal, null) : null;
        if ($session === null && $local === null) {
            return;
        }
        if ($requestId === $opening->requestId) {
            $opening->ownerCheck = $attempt;
        } else {
            $opening->absentSiblings[$tmpIndex] = $attempt;
        }
        $this->ownerChecks[$attempt->id] = $attempt;
        if ($session !== null) {
            $this->peerServer->sendSignalToNode($session->nodeId, HilosAgentType::HILOS_UPLOADS, null, $signal,
                onOutcome: function (PeerRequestOutcome $outcome) use ($attempt): void {
                    $attempt->onDelivery($outcome);
                    $this->needsWake = true;
                }, mayAdmit: $pending);
            return;
        }
        Hilos::$sr->queueGuardedSignal($local->signalSource, $local->signalType, $local->signalName, $local->data, $pending);
    }

    /**
     * The browser terminal names only the file. Another successful init of that file can still own the next byte.
     *
     * @param UploadMemoryOpening $opening Answered init whose exact file is absent
     * @param UploadOwnerCheck $check Negative read of the continuously assigned owner
     * @throws InvalidArgumentException When the terminal signal cannot be named
     */
    private function finishAbsentOpening(UploadMemoryOpening $opening, UploadOwnerCheck $check): void
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        $shared = false;
        foreach ($this->fileRequests($key, $file) as $other) {
            if ($other !== $opening && $other->awaitingOwner && $other->intervening === $opening->intervening) {
                $other->absentSiblings[$opening->ownerTmpIndex] = $check;
                $shared = true;
            }
        }
        if ($shared) {
            $this->forgetInit($opening);
            return;
        }
        if (!$this->canReportAbsence($opening)) {
            foreach ($opening->absentSiblings as $index => $prior) {
                if (!$prior->hasSameOwner()) {
                    unset($this->ownerChecks[$prior->id]);
                    $this->issueOwnerCheck($opening, $prior->requestId, (string)$index);
                }
            }
            return;
        }
        $state = new UploadStateSignalData($file, UploadPhase::FAILED->value, 0, $opening->declaredSize,
            UploadFailureCode::INTERRUPTED, 'Upload interrupted');
        $current = function () use ($opening, $check, $key): bool {
            if (($this->pendingInits[$key][spl_object_id($opening)]['next'] ?? null) !== $opening || $opening->ownerCheck !== $check) {
                return false;
            }
            if (!$check->isCurrent() || !$this->canReportAbsence($opening)) {
                unset($this->absenceWrites[$opening]);
                $this->needsWake = true;
                return false;
            }
            return true;
        };
        $this->absenceWrites[$opening] = WeakReference::create($current);
        Hilos::$sr->queueGuardedSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($state, targetAcceptKey: $key), $current);
    }

    /** @return bool Whether a file-wide terminal still belongs to this single missing declaration */
    private function canReportAbsence(UploadMemoryOpening $opening): bool
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        $visible = $this->inputs[$key]->opening($file);
        if ($opening->retired || $opening->intervening?->retired || $visible?->untracked !== null
            || ($visible !== null && $visible !== ($opening->recheckingInstalled ? $opening : $opening->intervening))
            || count($this->fileRequests($key, $file)) !== 1) {
            return false;
        }
        foreach ($opening->absentSiblings as $sibling) {
            if ($sibling->accepting !== false || !$sibling->isCurrent()) {
                return false;
            }
        }
        $row = $this->readDeclaration($key, $file);
        if (!$row?->phase->isReceiving() || $row->tmpIndex === $opening->ownerTmpIndex) {
            return true;
        }
        return $row->tmpIndex !== null && isset($opening->absentSiblings[$row->tmpIndex]);
    }

    /**
     * @return ?WorkerClient Exact started uploads worker under the continuously confirmed local assignment
     */
    private function ownerWorker(): ?WorkerClient
    {
        $id = HilosAgentType::HILOS_UPLOADS;
        $agent = $this->ownerRoster?->getAgent($id);
        $placement = Hilos::$cluster?->placement();
        $assignment = $placement?->uploadWorkerAssignment();
        if (!$this->ownerRoster?->isAgentStarted($id) || $agent === null
            || ($placement !== null && !$assignment?->local)
            || ($assignment?->order !== null && !$assignment->order->equals($placement->confirmedLocalWorkerOrder($id)))) {
            return null;
        }
        try {
            $worker = $agent->getWorkerClient();
        } catch (AgentNotLinkedToWorkerException) {
            return null;
        }
        return $worker->isRegistered() && !$worker->isDeparting() ? $worker : null;
    }

    /** Number local lifetimes without retaining the worker, agent, or placement of an abandoned read. */
    private function ownerIncarnation(object $owner): int
    {
        return $this->ownerIncarnations[$owner] ??= ++$this->channelSequence;
    }

    /** @return string Owner-local address for the duration of this read on this IPC */
    private function ownerStamp(WorkerClient $worker): string
    {
        $assignment = Hilos::$cluster?->placement()?->uploadWorkerAssignment();
        $agent = $this->ownerRoster->getAgent(HilosAgentType::HILOS_UPLOADS);
        return implode(':', [$this->generation, $this->ownerIncarnation($worker), $this->ownerIncarnation($agent),
            $assignment === null ? 'local' : $this->ownerIncarnation($assignment)]);
    }

    /**
     * @param SignalDTO $signal Request received by the owner's master
     * @param ?PeerNodeSession $session Return path to the browser master, absent when local
     * @return ?SignalDTO Worker read with a return address bound to this assignment and IPC
     * @throws InvalidArgumentException When the signal cannot be named
     */
    public function bindOwnerCheck(SignalDTO $signal, ?PeerNodeSession $session): ?SignalDTO
    {
        $check = $signal->data instanceof AgentSignalData ? $signal->data->data : null;
        $worker = $this->ownerWorker();
        $address = Hilos::$cluster?->placement()?->uploadWorkerAssignment()?->checkAddress() ?? 'local';
        if ($worker === null || !$check instanceof UploadOwnerCheckSignalData || !str_starts_with($check->attemptId, $address . ':')
            || $signal->signalSource->getSource() !== SignalSource::DAEMON || $signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
            return null;
        }
        // Only the IPC leg uses this return address. The owner keeps no per-request state after sending the read.
        $returnId = json_encode([$check->attemptId, $session?->nodeId,
            $session === null ? null : $this->ownerIncarnation($session), $this->ownerStamp($worker)], JSON_THROW_ON_ERROR);
        return new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, new AgentSignalData(
            new UploadOwnerCheckSignalData($returnId, $check->acceptKey, $check->requestId, $check->clientUploadId, $check->tmpIndex)));
    }

    /**
     * @param SignalDTO $signal Read outcome at the actual worker's master, before any peer forwarding
     * @param Closure(PeerRequestOutcome): void $finish Worker delivery outcome after the socket master consumes the result
     * @throws InvalidArgumentException When the answer cannot be named
     */
    public function returnOwnerResult(SignalDTO $signal, Closure $finish): void
    {
        $result = $signal->data instanceof AgentSignalData ? $signal->data->data : null;
        $worker = $this->ownerWorker();
        $return = $result instanceof UploadOwnerCheckResultSignalData ? json_decode($result->attemptId, true) : null;
        if ($worker === null || !$signal->localSend?->cameFrom($worker) || !is_array($return) || !array_is_list($return)
            || count($return) !== 4) {
            $finish(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        [$id, $node, $sessionId, $stamp] = $return;
        if ($stamp !== $this->ownerStamp($worker) || !is_string($id)) {
            $finish(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        $answer = new UploadOwnerCheckResultSignalData($id, $result->accepting);
        $issuer = WeakReference::create($worker);
        $current = function () use ($issuer, $stamp): bool {
            $worker = $issuer->get();
            return $worker !== null && $this->ownerWorker() === $worker && $this->ownerStamp($worker) === $stamp;
        };
        if ($node === null && $sessionId === null) {
            $this->acceptOwnerResult($answer, null, $current);
            $finish(new PeerRequestOutcome(DeliveryOutcome::Done));
            return;
        }
        $session = is_string($node) ? $this->peerServer?->uploadSessionToNode($node) : null;
        if ($session === null || $this->ownerIncarnation($session) !== $sessionId) {
            $finish(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        $this->peerServer->sendSignalToNode($node, SignalSource::DAEMON, null,
            new SignalDTO(new SignalSource(SignalSource::DAEMON), $signal->signalType, $signal->signalName,
                new AgentSignalData($answer), localSend: $signal->localSend),
            onOutcome: $finish, mayAdmit: static fn (): bool => $session->acceptsUploads() && $current());
    }

    /** Consume the result only while its original init still owns this attempt. */
    public function acceptOwnerResult(UploadOwnerCheckResultSignalData $result, ?PeerNodeSession $sender, ?Closure $localOwner = null): void
    {
        $check = $this->ownerChecks[$result->attemptId] ?? null;
        if ($check !== null) {
            $check->observe($result->accepting, $sender, $localOwner);
            $this->needsWake = true;
        }
    }

    /**
     * @param string $acceptKey Real socket identity
     * @return UploadMemoryInput Stable admission over the sole master ledger
     * @throws LogicException When the socket identity is empty
     */
    public function getUploadInput(string $acceptKey): UploadMemoryInput
    {
        return $this->inputs[$acceptKey] ??= new UploadMemoryInput($this->pool, $acceptKey);
    }

    /**
     * Late declarations keep their original request within the existing connection upload bound.
     * Excess identities receive the existing gone signal rather than waiting without a slot.
     *
     * @param UploadCreditRequestSignalData $request Socket-stamped demand, never an action
     * @throws EnvException When placement configuration is invalid
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws LogicException When a ledger invariant is broken
     * @throws InvalidFormatException When an internally produced permission is invalid
     * @throws InvalidArgumentException When an internally queued credit signal cannot be named
     * @throws PeerTransportException When an ordered peer reservation is inconsistent
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function requestCredit(UploadCreditRequestSignalData $request): void
    {
        if (!isset($this->inputs[$request->acceptKey]) || $request->bytes === 0) {
            return;
        }
        $input = $this->inputs[$request->acceptKey];
        $opening = $input->opening($request->clientUploadId);
        $requests = $this->fileRequests($request->acceptKey, $request->clientUploadId);
        $waitingOwner = array_find($requests, static fn (UploadMemoryOpening $candidate): bool =>
            $candidate->awaitingOwner && $candidate->declaredSize === $request->bytes);
        if ($waitingOwner !== null) {
            // The browser names a file and size. The successful sibling that still owns it takes this one demand.
            $credit = $waitingOwner->earlyCredit ?? $request;
            foreach ($requests as $candidate) {
                if ($candidate->intervening === $waitingOwner->intervening && $candidate->declaredSize === $credit->bytes) {
                    $candidate->earlyCredit = $credit;
                }
            }
            $this->needsWake = true;
            return;
        }
        if ($opening?->untracked !== null && $opening->untracked->declaredSize === $request->bytes) {
            $opening->untracked->earlyCredit ??= $request;
            return;
        }
        if ($opening?->awaitingCancelIdentity) {
            if ($opening->declaredSize === null || $opening->declaredSize === $request->bytes) {
                $opening->earlyCredit ??= $request;
            }
            return;
        }
        $waiting = $opening?->hasIssuer && ($opening->terminal !== null || $opening->cancelConfirmed);
        if ($waiting && !array_any($requests, static fn (UploadMemoryOpening $known): bool => $known->waitingReply !== null)) {
            return;
        }
        $previous = $this->demands[$request->acceptKey][$request->clientUploadId] ?? null;
        if ($previous !== null && $previous->request->bytes !== $request->bytes) {
            Logger::warning('Upload credit repeat changed its full file size');
            return;
        }
        if ($previous === null
            && count($this->demands[$request->acceptKey] ?? []) >= UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
            $this->wake();
            if (count($this->demands[$request->acceptKey] ?? []) >= UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
                $this->interrupt($request->acceptKey, $request->clientUploadId);
                return;
            }
        }
        if ($previous === null) {
            $awaiting = $waiting || $opening === null && $requests !== [];
            $opening = $awaiting ? $input->prepareOpening($request->clientUploadId) : $input->observeOpening($request->clientUploadId, true);
            $this->demands[$request->acceptKey][$request->clientUploadId] = new UploadMemoryCreditDemand($request, $opening, $awaiting);
        }
        $this->wake();
    }

    /** @param WebSocketActionSignalDTO $action Socket cancel that may succeed even with no remaining owner row */
    public function rememberCancel(WebSocketActionSignalDTO $action): void
    {
        $key = $action->acceptKey;
        $file = $action->data[StateHilosUpload::clientUploadId] ?? null;
        $input = $this->inputs[$key] ?? null;
        if ($input === null || $action->requestId === null || !is_string($file)) {
            return;
        }
        $requests = $this->fileRequests($key, $file);
        $visible = $input->opening($file);
        if ($visible !== null && !$visible->cancelConfirmed && $visible->terminal === null && !$visible->lostFile()
            && !in_array($visible, $requests, true) && ($requests !== [] || $input->awaitsFirstCredit($visible)
                || ($visible->ownerTmpIndex !== null && $visible->claimed && !$visible->receivedCredit))) {
            $requests[] = $visible;
        }
        if ($visible?->untracked !== null) {
            $requests[] = $visible->untracked;
        }
        $input->rememberCancel($action->requestId, $file, $requests);
    }

    /**
     * Remember the declaration visible when this socket asked its owner to open the file again.
     *
     * @param WebSocketActionSignalDTO $action Tracked browser action routed to UploadsAgent
     * @param ?PeerNodeSession $session Exact destination on the peer path
     * @return bool Whether the original direction admitted the correlation
     */
    public function rememberInit(WebSocketActionSignalDTO $action, ?PeerNodeSession $session = null): bool
    {
        $key = $action->acceptKey;
        $id = $action->requestId;
        $file = $action->data[StateHilosUpload::clientUploadId] ?? null;
        if ($action->action === HilosSignalConstants::HILOS_UPLOAD_CANCEL && $session !== null && $id !== null) {
            $cancel = ($this->inputs[$key] ?? null)?->cancelRequest($id);
            if ($cancel !== null) {
                foreach ($this->pendingInits[$key] ?? [] as $pending) {
                    if ($pending['next']->file === $file && $pending['session'] === $session) {
                        $cancel->noteDirectOrder($pending['next'], $session);
                    }
                }
            }
            return true;
        }
        if ($action->action !== HilosSignalConstants::HILOS_UPLOAD_INIT || !is_string($file)
            || !UploadFrame::isValidId($file)) {
            return true;
        }
        if ($id === null) {
            $input = $this->inputs[$key] ?? null;
            if ($input === null || isset($this->seenInits[$action])) {
                return true;
            }
            $this->seenInits[$action] = true;
            $next = $input->prepareOpening($file, replacesPending: $this->fileRequests($key, $file) !== []);
            $current = $input->holdUntracked($next);
            $next->previous = $this->readDeclaration($key, $file)?->tmpIndex ?? $current->declaration;
            $size = $action->data['size'] ?? null;
            $next->declaredSize = is_int($size) ? $size : null;
            unset($this->untrackedReady[$current]);
            $this->watchDeclarations();
            return true;
        }
        $pending = $this->initRequest($key, $id);
        if ($pending === null && isset($this->seenInits[$action])) {
            return true;
        }
        $this->seenInits[$action] = true;
        if ($pending === null) {
            $input = $this->inputs[$key] ?? null;
            if ($input === null) {
                return true;
            }
            $requests = $this->pendingInits[$key] ?? [];
            // An installed file reuses its pre-credit slot for a new read.
            if (count(array_filter($requests, static fn (array $entry): bool => !$entry['next']->recheckingInstalled))
                >= UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
                return false;
            }
            $old = $this->demands[$key][$file] ?? null;
            $row = $this->readDeclaration($key, $file);
            $opening = $input->opening($file);
            $hasPending = array_any($requests, static fn (array $pending): bool => $pending['next']->file === $file);
            $next = $input->prepareOpening($file, $id, $hasPending);
            $size = $action->data['size'] ?? null;
            $next->declaredSize = is_int($size) ? $size : null;
            $next->previous = $row?->tmpIndex ?? $old?->tmpIndex ?? $opening?->declaration;
            $next->previousRow = $row === null ? null : WeakReference::create($row->getState());
            $pending = ['next' => $next, 'previous' => $opening === null ? null : WeakReference::create($opening), 'session' => null, 'bytes' => 0];
            $this->watchDeclarations();
        }
        // Preparation on the browser node can precede the choice of its exact peer destination.
        if ($session !== null && $pending['session'] !== $session) {
            $bytes = strlen($action->toJson());
            if (!$session->sentUploadFiles->holdBytes($bytes)) {
                $this->forgetInit($pending['next']);
                return false;
            }
            $pending['session']?->sentUploadFiles->releaseBytes($pending['bytes']);
            $pending['session'] = $session;
            $pending['bytes'] = $bytes;
        }
        $this->pendingInits[$key][spl_object_id($pending['next'])] = $pending;
        return true;
    }

    /**
     * @param string $key Original browser socket
     * @param string $file Browser file id
     * @return ?HilosUpload Replica membership when readable on the init or its addressed success
     */
    private function readDeclaration(string $key, string $file): ?HilosUpload
    {
        if (!isset(Hilos::$rt->hilosUploads) || !SourceInterestRegistry::isReady(SourceChange::KIND_RT, StateHilosUpload::RT_COLLECTION)) {
            return null;
        }
        try {
            return Hilos::$rt->hilosUploads->find($key, $file);
        } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException $unavailable) {
            Logger::warning('Upload init could not read its declaration: ' . $unavailable->getMessage());
            return null;
        }
    }

    /** @return ?array{next: UploadMemoryOpening, previous: ?WeakReference, session: ?PeerNodeSession, bytes: int} Original action slot */
    private function initRequest(string $key, string $id): ?array
    {
        return array_find($this->pendingInits[$key] ?? [], static fn (array $pending): bool =>
            !$pending['next']->recheckingInstalled && $pending['next']->requestId === $id);
    }

    /**
     * @param UploadMemoryOpening $opening Exact socket wait being settled, superseded or closed
     * @param bool $installed Whether the same opening continues to its first credit
     * @param bool $refused Whether the genuine Init refusal rules out this Cancel candidate
     */
    private function forgetInit(UploadMemoryOpening $opening, bool $installed = false, bool $refused = false): void
    {
        $key = $opening->acceptKey;
        $id = spl_object_id($opening);
        $pending = $this->pendingInits[$key][$id] ?? null;
        if ($pending !== null) {
            if (!$installed) {
                $this->inputs[$key]->forgetCancels($opening, $refused);
                $opening->intervening = null;
            }
            $opening->recheckingInstalled = false;
            if ($opening->ownerCheck !== null) {
                unset($this->ownerChecks[$opening->ownerCheck->id]);
            }
            foreach ($opening->absentSiblings as $sibling) {
                unset($this->ownerChecks[$sibling->id]);
            }
            $opening->absentSiblings = [];
            $pending['session']?->sentUploadFiles->releaseBytes($pending['bytes']);
            unset($this->checkedReadyWrites[$opening], $this->absenceWrites[$opening], $this->pendingInits[$key][$id]);
            $this->needsWake = true;
            if ($this->pendingInits[$key] === []) {
                unset($this->pendingInits[$key]);
            }
        }
    }

    /**
     * Apply the original request's outcome before its addressed socket sees the reply.
     *
     * @throws InvalidArgumentException When a released socket signal cannot be named
     * @param SignalDTO $signal Addressed action result
     * @param ?PeerNodeSession $sender Exact session that returned the result, absent for local dispatch
     * @param ?Closure(SignalDTO): void $write Synchronous write to the authenticated peer frame's local socket
     * @return bool Whether this result may continue to the addressed browser
     * @throws LogicException When unused permission cannot be canceled
     * @throws PeerTransportException When the previous remote grant cannot be released
     */
    public function observeInitReply(SignalDTO $signal, ?PeerNodeSession $sender = null, ?Closure $write = null): bool
    {
        $target = $signal->data;
        if (!$target instanceof WebSocketSignalData || $signal->signalType->getType() !== SignalTypeConstants::WS_USER) {
            return true;
        }
        $result = $target->data;
        $name = $signal->signalName->getName();
        $success = $name === SignalConstants::ACTION_SUCCESS && $result instanceof PageActionSuccessSignalData;
        $refused = $name === SignalConstants::ACTION_ERROR && $result instanceof PageActionErrorSignalData;
        if ((!$success && !$refused) || $result->requestId === null || $target->targetAcceptKey === null) {
            return true;
        }
        $issuer = $signal->signalSource;
        $daemonRefusal = $refused && $issuer->getSource() === SignalSource::DAEMON;
        if (!$daemonRefusal && ($issuer->getSource() !== SignalSource::AGENT || $issuer->getType() !== HilosAgentType::HILOS_UPLOADS)) {
            return true;
        }
        $key = $target->targetAcceptKey;
        $id = $result->requestId;
        if ($result->action === HilosSignalConstants::HILOS_UPLOAD_CANCEL) {
            $input = $this->inputs[$key] ?? null;
            $cancel = $input?->cancelRequest($id);
            $opening = $input?->observeCancelReply($id, $success, $sender);
            $visible = $cancel === null ? null : $input->opening($cancel->file);
            if ($visible?->ownerCheck?->positiveExpired && $visible->ready && !$visible->recheckingInstalled
                && !$visible->retired && $visible->terminal === null) {
                $this->recheckInstalled($visible);
            }
            $this->needsWake = true;
            if ($opening?->awaitingCancelIdentity) {
                $demand = $this->demands[$key][$opening->file] ?? null;
                if ($demand?->opening === $opening) {
                    $opening->earlyCredit ??= $demand->request;
                    $this->cancel($key, $opening->file);
                }
            } elseif ($opening !== null) {
                $this->confirmCancel($input, $opening);
            }
            return true;
        }
        if ($result->action !== HilosSignalConstants::HILOS_UPLOAD_INIT) {
            return true;
        }
        $pending = $this->initRequest($key, $id);
        // ActionReply echoes the socket's per-action request id on behalf of the executing uploads agent.
        // A placement relay can change that agent's node. Only a transport refusal belongs to the outbound session.
        if ($pending === null) {
            // The serving master can also route results for sockets on another node.
            return !$success || !isset($this->inputs[$key]) || !isset($signal->meta[UploadInitReplyDTO::uploadTmpIndex]);
        }
        if ($pending['next']->awaitingOwner || $pending['next']->waitingReply !== null) {
            return false;
        }
        if ($daemonRefusal && $sender !== null && $pending['session'] !== $sender) {
            return false;
        }
        $next = $pending['next'];
        if ($refused || $next->retired) {
            $input = $this->inputs[$key];
            $this->forgetInit($next, refused: $refused);
            $canceled = $input->confirmedCancel();
            if ($canceled !== null) {
                $this->confirmCancel($input, $canceled);
            }
            $this->resolveReady($key, $next->file, $write);
            $visible = $this->inputs[$key]->opening($next->file);
            if ($visible !== null) {
                $this->releaseFirstTerminal($visible, $write);
            }
            if (($this->demands[$key][$next->file] ?? null)?->awaitingInit && $this->fileRequests($key, $next->file) === []) {
                $this->cancel($key, $next->file);
            }
            return true;
        }
        $input = $this->inputs[$key];
        $current = $input->opening($next->file);
        if ($current !== $next && $current !== $pending['previous']?->get() && $current?->claimed && $current->requestId === null) {
            $next->intervening ??= $current;
        }
        $tmpIndex = $signal->meta[UploadInitReplyDTO::uploadTmpIndex] ?? null;
        if (is_string($tmpIndex) && $tmpIndex !== '') {
            $next->observeSuccess($tmpIndex, $this->readDeclaration($key, $next->file));
        }
        $next->noteIssuer($sender);
        $next->awaitingCancelIdentity = false;
        if ($input->confirmedCancel() === $next) {
            $this->confirmCancel($input, $next);
            return true;
        }
        $offer = $next->readyOffers[$sender?->id ?? ''] ?? null;
        $next->confirmedReady = $offer !== null && $next->matchesReady($offer) ? $offer : null;
        $next->readyOffers = [];
        $active = $next->follows($current);
        if ($active === false && !($next->ownerTmpIndex !== null && $next->intervening !== null && $current === $next->intervening
            && ($current->terminal !== null || $current->lostFile()))) {
            $this->forgetInit($next);
            return true;
        }
        if ($active !== true) {
            $next->awaitingOwner = true;
            $pending['session']?->sentUploadFiles->releaseBytes($pending['bytes']);
            $this->pendingInits[$key][spl_object_id($next)]['session'] = null;
            $this->pendingInits[$key][spl_object_id($next)]['bytes'] = 0;
            $this->needsWake = true;
            return true;
        }
        if (!$this->canAcceptOpening($input, $next)) {
            $next->waitingReply = $signal;
            $pending['session']?->sentUploadFiles->releaseBytes($pending['bytes']);
            $this->pendingInits[$key][spl_object_id($next)]['session'] = null;
            $this->pendingInits[$key][spl_object_id($next)]['bytes'] = 0;
            return false;
        }
        $this->acceptOpening($input, $next, $write);
        if ($next->readyQueued) {
            $this->queueInitReply($key, $input, $signal);
            return false;
        }
        return true;
    }

    /** Reuse the installed pre-credit slot for a new read, preserving the original demand across its reservation's withdrawal. */
    private function recheckInstalled(UploadMemoryOpening $opening): void
    {
        $key = $opening->acceptKey;
        $opening->awaitingOwner = true;
        $opening->recheckingInstalled = true;
        $demand = $this->demands[$key][$opening->file] ?? null;
        if ($demand?->opening === $opening) {
            $opening->earlyCredit = $demand->request;
            $this->cancel($key, $opening->file);
        }
        $this->pendingInits[$key][spl_object_id($opening)] = ['next' => $opening, 'previous' => null, 'session' => null, 'bytes' => 0];
    }

    /**
     * @param UploadMemoryInput $input Original socket that still owns this request
     * @param UploadMemoryOpening $opening Exact declaration canceled by its owner
     * @throws InvalidArgumentException When the held browser signal cannot be named
     * @throws LogicException When unused permission cannot be canceled
     * @throws PeerTransportException When the unused peer window cannot be released
     */
    private function confirmCancel(UploadMemoryInput $input, UploadMemoryOpening $opening): void
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        $opening->cancelConfirmed = true;
        $opening->earlyCredit = null;
        $this->forgetInit($opening);
        $input->rememberCanceled($opening);
        $reply = $opening->waitingReply;
        if ($reply !== null) {
            $opening->waitingReply = null;
            $this->queueInitReply($key, $input, $reply);
        }
        $demand = $this->demands[$key][$file] ?? null;
        if ($demand?->opening === $opening || ($demand?->awaitingInit && $this->fileRequests($key, $file) === [])) {
            $this->cancel($key, $file);
        }
    }

    /**
     * @param string $key Original browser socket address
     * @param UploadMemoryInput $input Exact input that admitted the action
     * @param SignalDTO $reply Genuine Init result already received for this socket
     * @throws InvalidArgumentException When the held browser signal cannot be named
     */
    private function queueInitReply(string $key, UploadMemoryInput $input, SignalDTO $reply): void
    {
        Hilos::$sr->queueGuardedSignal(new SignalSource(SignalSource::DAEMON), $reply->signalType, $reply->signalName, $reply->data,
            fn (): bool => ($this->inputs[$key] ?? null) === $input);
    }

    /**
     * @param UploadMemoryInput $input Original socket with its bounded pre-credit slots
     * @param UploadMemoryOpening $opening Successful Init whose first demand may already be waiting
     * @return bool Whether the socket can keep the declaration or admit its retained demand
     */
    private function canAcceptOpening(UploadMemoryInput $input, UploadMemoryOpening $opening): bool
    {
        $demands = $this->demands[$opening->acceptKey] ?? [];
        if ($opening->earlyCredit !== null) {
            return isset($demands[$opening->file]) || count($demands) < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION;
        }
        return $input->canKeep($opening) || (!$opening->awaitingOwner && ($demands[$opening->file] ?? null)?->awaitingInit);
    }

    /**
     * @param UploadMemoryInput $input Socket that admitted this request
     * @param UploadMemoryOpening $next Declaration confirmed by the owner
     * @param ?Closure(SignalDTO): void $write Synchronous peer write while the source link handles the reply
     * @throws InvalidArgumentException When a released socket signal cannot be named
     * @throws LogicException When unused permission cannot be canceled
     * @throws PeerTransportException When the previous remote grant cannot be released
     */
    private function acceptOpening(UploadMemoryInput $input, UploadMemoryOpening $next, ?Closure $write): void
    {
        $key = $next->acceptKey;
        // Earlier requests may still be parked. Keep the winning declaration as their comparison point.
        foreach ($this->pendingInits[$key] as $entry) {
            $older = $entry['next'];
            if ($older === $next) {
                break;
            }
            if ($older->file === $next->file) {
                $older->intervening = $next;
            }
        }
        $this->forgetInit($next, installed: true);
        $this->installSuccess($input, $next, $write);
    }

    /** Install a success once its place in the file history and its socket slot are known. */
    private function installSuccess(UploadMemoryInput $input, UploadMemoryOpening $next, ?Closure $write): void
    {
        foreach ($this->fileRequests($next->acceptKey, $next->file) as $pending) {
            if ($pending->awaitingOwner && $pending !== $next) {
                $this->forgetInit($pending);
                if (($this->demands[$next->acceptKey][$next->file] ?? null)?->awaitingInit) {
                    $this->cancel($next->acceptKey, $next->file);
                }
            }
        }
        $this->activateOpening($input, $next);
        $input->keep($next);
        $next->intervening = null;
        $offer = $next->confirmedReady;
        $next->confirmedReady = null;
        if ($offer !== null && !$offer->released && !$next->ready) {
            $this->publishReady($input, $next, $offer, $write);
        }
        $this->needsWake = true;
    }

    /** Revoke any previous window and transfer a first demand that arrived without an identifiable opening. */
    private function activateOpening(UploadMemoryInput $input, UploadMemoryOpening $opening): void
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        $demand = $this->demands[$key][$file] ?? null;
        if ($demand !== null && $demand->opening !== $opening) {
            $this->cancel($key, $file);
        }
        $input->beginOpening($opening);
        $request = $opening->earlyCredit ?? ($demand?->awaitingInit && $demand->opening !== $opening ? $demand->request : null);
        $opening->earlyCredit = null;
        if ($request !== null) {
            $this->demands[$key][$file] = new UploadMemoryCreditDemand($request, $input->observeOpening($file, true));
        }
    }

    /** Remember a replica or source-readiness fact until dispatch has finished. */
    public function onUploadsChanged(): void
    {
        $this->needsWake = true;
    }

    /** Listen to the mounted replica while this process holds browser openings. */
    private function watchDeclarations(): void
    {
        if ($this->declarationObserver?->get() === null && Hilos::$rt !== null) {
            $observer = new UploadMemoryDeclarationObserver(WeakReference::create(Hilos::$rt), WeakReference::create($this));
            SourceChangeBus::subscribe($observer);
            $this->declarationObserver = WeakReference::create($observer);
        }
    }

    /**
     * @internal Source changes bind the request to its file even when the owner reply crosses a removal.
     * @param SourceChange $change Committed upload membership or progress
     * @throws InvalidFormatException When the committed row cannot be read as a field map
     * @throws NativeLogicException When its segmented lease has closed
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws RtCollectionNotReadableException When the declaration cannot be read
     */
    public function observeDeclaration(SourceChange $change): void
    {
        if ($this->inputs === []) {
            return;
        }
        $values = $change->rtRowValues();
        $row = SourceInterestRegistry::isReady(SourceChange::KIND_RT, StateHilosUpload::RT_COLLECTION)
            ? Hilos::$rt->hilosUploads[$change->sourceId] : null;
        $key = $row?->acceptKey ?? $values->field(StateHilosUpload::acceptKey)?->toNative();
        $input = $this->inputs[$key] ?? null;
        if ($input === null) {
            return;
        }
        $file = $row?->clientUploadId ?? $values->field(StateHilosUpload::clientUploadId)?->toNative();
        if (!is_string($file)) {
            return;
        }
        $removed = match ($change->mutationType) {
            TableMutationType::Delete => $values->field(StateHilosUpload::tmpIndex)?->toNative(),
            TableMutationType::Update => $change->rtPreviousValues()->field(StateHilosUpload::tmpIndex)?->toNative(),
            default => null,
        };
        $current = $input->opening($file);
        if ($current?->untracked !== null && $change->mutationType === TableMutationType::Create && $change->origin === $key
            && $change->originRequestId === null && $row?->phase->isReceiving() && $row->staleSince() === null
            && $row->tmpIndex !== $current->untracked->previous) {
            $current->untracked->observeCreate($values->field(StateHilosUpload::tmpIndex)?->toNative());
        }
        $openings = $current === null ? [] : [spl_object_id($current) => $current];
        foreach ($this->fileRequests($key, $file) as $next) {
            $openings[spl_object_id($next)] = $next;
        }
        foreach ($openings as $opening) {
            if ($change->mutationType === TableMutationType::Create && $change->origin === $key
                && $opening->requestId !== null && $change->originRequestId === $opening->requestId) {
                $opening->observeCreate($values->field(StateHilosUpload::tmpIndex)?->toNative());
            }
            $opening->observeRemoval($removed, $row);
            $opening->observeRow($row, $change->mutationType === TableMutationType::Create);
        }
    }

    /**
     * @param string $acceptKey Real socket identity
     * @param string $clientUploadId Upload canceled, failed or gone
     * @throws LogicException When an unused-capacity invariant is broken
     * @throws PeerTransportException When an ordered peer reservation is inconsistent
     */
    public function cancel(string $acceptKey, string $clientUploadId): void
    {
        $demand = $this->demands[$acceptKey][$clientUploadId] ?? null;
        if ($demand !== null) {
            $demand->canceled = true;
        }
        $remote = $this->remoteUploads[$acceptKey][$clientUploadId] ?? null;
        unset($this->demands[$acceptKey][$clientUploadId], $this->remoteUploads[$acceptKey][$clientUploadId]);
        if (($this->demands[$acceptKey] ?? []) === []) {
            unset($this->demands[$acceptKey]);
        }
        $this->needsWake = true;
        ($this->inputs[$acceptKey] ?? null)?->cancel($clientUploadId);
        $remote?->cancel();
    }

    /**
     * @param SignalDTO $signal Local worker status or directly addressed peer signal
     * @param ?PeerNodeSession $sender Exact peer generation, absent on the local worker path
     * @param ?Closure(SignalDTO): void $write Synchronous write to the authenticated peer frame's local socket
     * @return bool Whether the original delivery may proceed
     * @throws EnvException When an untracked redeclaration cannot resolve its placement
     * @throws LogicException When unused capacity cannot be canceled
     * @throws PeerTransportException When the original peer reservation cannot be released
     * @throws InvalidArgumentException When a local terminal cannot be queued
     * @throws RtActionsStateCollectionNullException When the upload collection is unavailable
     * @throws RtCollectionNotReadableException When the upload collection is unreadable
     */
    public function acceptsUploadState(SignalDTO $signal, ?PeerNodeSession $sender = null, ?Closure $write = null): bool
    {
        $target = $signal->data;
        if (!$target instanceof WebSocketSignalData || !$target->data instanceof UploadStateSignalData
            || $signal->signalName->getName() !== HilosSignalConstants::HILOS_UPLOAD_STATE) {
            return true;
        }
        $key = $target->targetAcceptKey;
        if ($key === null || $signal->signalType->getType() !== SignalTypeConstants::WS_USER) {
            return true;
        }
        $input = $this->inputs[$key] ?? null;
        if ($input === null || ($sender === null && $signal->signalSource->getSource() === SignalSource::DAEMON)) {
            return true;
        }
        $state = $target->data;
        $file = $state->clientUploadId;
        $demand = $this->demands[$key][$file] ?? null;
        $opening = $input->opening($file);
        if ($state->phase === UploadPhase::READY->value) {
            $offer = new UploadMemoryReady($state, $sender);
            $requests = $this->fileRequests($key, $file);
            $untracked = $opening?->untracked;
            if ($untracked !== null && ($untracked->declaredSize === null || $untracked->declaredSize === $state->declaredSize)) {
                $offer->source = $this->readySource($sender, $signal);
                $this->untrackedReady[$opening] = $offer;
                $this->releaseUntracked($input, $opening, $offer, $write);
                if ($offer->released || $requests === []) {
                    return false;
                }
            }
            if ($requests !== []) {
                $origin = $sender?->id ?? '';
                foreach ($requests as $next) {
                    if ($next->awaitingOwner) {
                        if ($next->matchesSender($sender) && $next->declaredSize === $state->declaredSize) {
                            $next->confirmedReady ??= $offer;
                        }
                        continue;
                    }
                    if ($next->ready || ($next->declaredSize !== null && $state->declaredSize !== $next->declaredSize)) {
                        continue;
                    }
                    if (isset($next->readyOffers[$origin]) || count($next->readyOffers) < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
                        $next->readyOffers[$origin] = $offer;
                    }
                }
                $this->resolveReady($key, $file, $write);
                return false;
            }
            if ($opening?->hasIssuer && ($opening->requestId !== null || $opening->ready)) {
                if (!$opening->matchesSender($sender) || $opening->ready || $opening->terminal !== null || $opening->publishedBytes > 0
                    || ($opening->declaredSize !== null && $state->declaredSize !== $opening->declaredSize)) {
                    return false;
                }
                $next = $opening;
            } elseif ($demand?->tmpIndex !== null && $demand->opening === $opening && $demand->session === $sender
                && $opening->untracked === null && $this->readDeclaration($key, $file)?->tmpIndex === $demand->tmpIndex) {
                $next = $opening;
            } else {
                $next = $input->prepareOpening($file);
                if (!$next->first && ($opening === null || (!$opening->first && !$opening->hasIssuer && $demand?->opening === $opening
                    && $demand->tmpIndex === null))) {
                    return false;
                }
                $next->previous = $opening?->declaration ?? $demand?->tmpIndex;
            }
            $this->publishReady($input, $next, $offer, $write);
            return false;
        }
        $ambiguous = false;
        if ($state->phase === null || $state->phase === UploadPhase::FAILED->value) {
            foreach ($this->fileRequests($key, $file) as $candidate) {
                foreach ($candidate->readyOffers as $offer) {
                    if (!$offer->released) {
                        $ambiguous = true;
                        if ($offer->matches($sender)) {
                            $offer->terminal = $state;
                        }
                    }
                }
            }
            if ($ambiguous && $opening === null) {
                return false;
            }
        }
        if ($opening?->readyQueued) {
            $write = null;
        }
        $opening ??= $demand?->opening ?? $input->observeOpening($file, false);
        $bound = $demand?->opening === $opening && $demand->tmpIndex !== null;
        if ($opening->terminal !== null && ($opening->terminal === 'gone' || $opening->terminal === $state->phase)) {
            return false;
        }
        if (($opening->hasIssuer && !$opening->matchesIssuerNode($sender))
            || ($bound && ($demand->session !== $sender || $demand->assignment !== Hilos::$cluster?->placement()?->uploadWorkerAssignment()))
            || ($bound && $state->declaredSize !== null && $state->declaredSize !== $demand->request->bytes)) {
            return false;
        }
        if ($state->phase === UploadPhase::UPLOADING->value || $state->phase === UploadPhase::COMPLETE->value) {
            if ($opening->terminal === null && ($opening->declaredSize === null || $opening->declaredSize === $state->declaredSize)) {
                $pending = $this->pendingProgress[$opening] ?? [];
                if ($state->receivedBytes >= ($pending[$state->phase]->receivedBytes ?? 0)) {
                    $pending[$state->phase] = $state;
                }
                $this->pendingProgress[$opening] = $pending;
                $this->watchDeclarations();
                $this->needsWake = true;
                $this->releaseProgress($input, $opening, $write);
            }
            return false;
        }
        $issuer = $signal->signalSource;
        if (!$ambiguous && $opening->first && !$opening->reused && $opening->previous === null && $opening->previousRow === null
            && (!$opening->hasIssuer || $opening->matchesSender($sender)) && ($opening->hasIssuer || $bound || $demand === null)
            && $issuer->getSource() === SignalSource::AGENT && $issuer->getType() === HilosAgentType::HILOS_UPLOADS) {
            if ($opening->declaration !== null && SourceInterestRegistry::isReady(SourceChange::KIND_RT, StateHilosUpload::RT_COLLECTION)) {
                $row = Hilos::$rt?->hilosUploads->find($key, $file);
                if ($row?->phase->isReceiving() && $row->tmpIndex !== $opening->declaration) {
                    return false;
                }
            }
            return $this->finishTerminal($key, $state, direct: $write !== null);
        }
        $this->pendingTerminals[$opening] ??= true;
        $this->watchDeclarations();
        $this->needsWake = true;
        return false;
    }

    /**
     * @param string $key Browser socket
     * @param string $file Browser file id
     * @return list<UploadMemoryOpening> Outstanding declarations that can still own a READY
     */
    private function fileRequests(string $key, string $file): array
    {
        $requests = [];
        foreach ($this->pendingInits[$key] ?? [] as $entry) {
            $next = $entry['next'];
            if ($next->file === $file && !$next->retired && !$next->cancelConfirmed) {
                $requests[] = $next;
            }
        }
        return $requests;
    }

    /** Reconsider the READY after a competing request is refused or an exact Create becomes visible. */
    private function resolveReady(string $key, string $file, ?Closure $write = null): void
    {
        $requests = $this->fileRequests($key, $file);
        if (count($requests) !== 1) {
            return;
        }
        $next = $requests[0];
        $input = $this->inputs[$key];
        $current = $input->opening($file);
        if ($next->ready || count($next->readyOffers) !== 1 || ($current?->untracked !== null && $next->declaration === null)) {
            return;
        }
        $offer = reset($next->readyOffers);
        $sender = $offer->sender?->get();
        if ($offer->released || ($offer->sender !== null && $sender === null)) {
            return;
        }
        $different = $current !== null && ($current->hasIssuer || $current->hasDestination) && !$current->matchesIssuerNode($sender);
        if ($next->awaitingOwner || ($next->intervening !== null
            && ($current?->terminal === null || !$current->matchesSender($sender) || !$next->hasSuccessorCreate()))) {
            return;
        }
        if ($current !== null && $current !== $next && $next->declaration === null
            && !($current->first && $different)) {
            return;
        }
        $this->publishReady($input, $next, $offer, $write);
    }

    /** @return Closure(): bool Exact continuous placement and writer of an unlabeled offer */
    private function readySource(?PeerNodeSession $sender, SignalDTO $signal): Closure
    {
        $assignment = Hilos::$cluster?->placement()?->uploadWorkerAssignment();
        $worker = $sender === null ? $this->ownerWorker() : null;
        if ($sender === null && $signal->localSend?->hasOrigin() && ($worker === null || !$signal->localSend->cameFrom($worker))) {
            return static fn (): bool => false;
        }
        $stamp = $worker === null ? null : $this->ownerStamp($worker);
        $peer = $sender === null ? null : WeakReference::create($sender);
        return function () use ($assignment, $peer, $stamp): bool {
            if ($assignment !== Hilos::$cluster?->placement()?->uploadWorkerAssignment()) {
                return false;
            }
            $destination = Hilos::$sr->placeAgentDestination(new AgentDestination(HilosAgentType::HILOS_UPLOADS));
            if ($peer !== null) {
                $session = $peer->get();
                return $destination instanceof RemoteAgentDestination && $session !== null
                    && $this->peerServer?->uploadSessionToNode($destination->nodeId) === $session;
            }
            $worker = $this->ownerWorker();
            return $destination instanceof AgentDestination && $stamp === ($worker === null ? null : $this->ownerStamp($worker));
        };
    }

    /** Release the new action's READY once its own receiving membership distinguishes it from a replay. */
    private function releaseUntracked(UploadMemoryInput $input, UploadMemoryOpening $previous, UploadMemoryReady $offer, ?Closure $write): void
    {
        $next = $previous->untracked;
        if ($next === null || $input->opening($previous->file) !== $previous || !($offer->source)() || $offer->released) {
            unset($this->untrackedReady[$previous]);
            return;
        }
        $row = $this->readDeclaration($previous->acceptKey, $previous->file);
        if (!$next->first && ($next->declaration === null || $row?->tmpIndex !== $next->declaration
            || $row->staleSince() !== null || !$row->phase->isReceiving() || $offer->state->declaredSize !== $row->declaredSize)) {
            return;
        }
        unset($this->untrackedReady[$previous]);
        foreach ($this->fileRequests($next->acceptKey, $next->file) as $pending) {
            $pending->intervening = $next;
        }
        $this->publishReady($input, $next, $offer, $write);
    }

    /** Publish the authenticated READY on its socket before allowing the addressed outcome past it. */
    private function publishReady(UploadMemoryInput $input, UploadMemoryOpening $opening, UploadMemoryReady $offer, ?Closure $write): void
    {
        $key = $opening->acceptKey;
        $file = $opening->file;
        $sender = $offer->sender?->get();
        if (!$opening->ownerStillAccepts() || ($offer->source !== null && !($offer->source)())) {
            return;
        }
        $this->activateOpening($input, $opening);
        if (!$opening->hasIssuer) {
            $opening->noteIssuer($sender);
        }
        $opening->observeRow($this->readDeclaration($key, $file));
        $offer->tmpIndex = $opening->declaration;
        $opening->ready = true;
        $opening->readyQueued = $write === null;
        $offer->released = true;
        $this->watchDeclarations();
        $this->publishState($opening, $offer->state, $write, $offer->source);
        if ($offer->terminal !== null) {
            $this->pendingTerminals[$opening] = $offer;
            $this->needsWake = true;
            $this->releaseFirstTerminal($opening, $write);
        }
    }

    /** The refusal of the last competing request can identify the first file even before its RT arrives. */
    private function releaseFirstTerminal(UploadMemoryOpening $opening, ?Closure $write): void
    {
        $offer = $this->pendingTerminals[$opening] ?? null;
        if (!$offer instanceof UploadMemoryReady || !$opening->first || $opening->reused
            || $opening->previous !== null || $opening->previousRow !== null) {
            return;
        }
        foreach ($this->fileRequests($opening->acceptKey, $opening->file) as $candidate) {
            if ($candidate !== $opening) {
                return;
            }
        }
        if ($this->finishTerminal($opening->acceptKey, $offer->terminal, direct: $write !== null && !$opening->readyQueued)) {
            $this->publishState($opening, $offer->terminal, $write);
        }
    }

    /** Reused ids need the fresh phase and byte count of the bound file even when the issuer stayed on the same node. */
    private function releaseProgress(UploadMemoryInput $input, UploadMemoryOpening $opening, ?Closure $write): void
    {
        $pending = $this->pendingProgress[$opening] ?? [];
        if ($input->opening($opening->file) !== $opening || $opening->terminal !== null) {
            unset($this->pendingProgress[$opening]);
            return;
        }
        $row = $this->readDeclaration($opening->acceptKey, $opening->file);
        $opening->observeRow($row);
        if ($row === null || $row->staleSince() !== null || $row->tmpIndex === null || $row->tmpIndex !== $opening->declaration) {
            return;
        }
        $state = $pending[$row->phase->value] ?? null;
        if ($state === null || $state->declaredSize !== $row->declaredSize) {
            return;
        }
        if ($row->receivedBytes >= $state->receivedBytes) {
            unset($pending[$state->phase]);
        }
        if ($state->receivedBytes !== $row->receivedBytes) {
            $state = UploadStateSignalData::fromUpload($row);
        }
        if ($pending === []) {
            unset($this->pendingProgress[$opening]);
        } else {
            $this->pendingProgress[$opening] = $pending;
        }
        if ($row->phase === UploadPhase::COMPLETE) {
            $this->finishTerminal($opening->acceptKey, $state);
        } elseif ($state->receivedBytes > $opening->publishedBytes) {
            $opening->publishedBytes = $state->receivedBytes;
            $this->publishState($opening, $state, $write);
        }
    }

    /** The peer entry delivers synchronously. A local dispatch carries its opening guard through the physical send. */
    private function publishState(UploadMemoryOpening $opening, UploadStateSignalData $state, ?Closure $write, ?Closure $source = null): void
    {
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($state, targetAcceptKey: $opening->acceptKey));
        if ($write !== null) {
            $write($signal);
            return;
        }
        $check = $opening->ownerCheck;
        Hilos::$sr->queueGuardedSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data,
            fn (): bool => ($this->inputs[$opening->acceptKey] ?? null)?->opening($opening->file) === $opening
                && ($state->phase !== UploadPhase::READY->value || ($opening->ownerCheck === $check && $opening->ownerStillAccepts()
                    && ($source === null || $source())))
                && ($state->phase !== UploadPhase::UPLOADING->value || $opening->terminal === null));
    }

    /**
     * @param WebSocketFrameBinarySignalDTO $frame The same raw object entering SignalRouter
     * @param UploadMemoryReceipt $receipt Existing input's combined pending receipt
     */
    public function onUploadFrameQueued(WebSocketFrameBinarySignalDTO $frame, UploadMemoryReceipt $receipt): void
    {
        $this->trackPending($frame, $receipt);
        $source = $receipt->source;
        if ($source?->session !== null) {
            $this->pendingFiles[$receipt->id] = $source;
            if ($source->session->acceptsUploads()) {
                $request = $source->request;
                $source->session->sentUploadFiles->begin(StateHilosUpload::keyFor($request->acceptKey, $request->clientUploadId));
            }
        }
    }

    /**
     * @param WebSocketFrameBinarySignalDTO $frame Exact raw object on either node
     * @param UploadMemoryReceipt $receipt Charge for the lifetime of the unassigned frame
     */
    private function trackPending(WebSocketFrameBinarySignalDTO $frame, UploadMemoryReceipt $receipt): void
    {
        $this->frameReceipts[$frame] = $receipt;
        $this->pendingReceipts[$receipt->id] = WeakReference::create($frame);
    }

    /** @param string $id Original receipt handed over or finally discarded */
    private function finishPending(string $id): void
    {
        $binding = $this->pendingFiles[$id] ?? null;
        unset($this->pendingReceipts[$id], $this->pendingFiles[$id], $this->pendingWrites[$id]);
        if ($binding instanceof UploadMemoryCreditDemand && $binding->session->acceptsUploads()) {
            $request = $binding->request;
            $binding->session->sentUploadFiles->finish(StateHilosUpload::keyFor($request->acceptKey, $request->clientUploadId));
        }
    }

    /**
     * @param WebSocketFrameBinarySignalDTO $frame Admitted raw object, including after agent-start parking
     * @param WorkerClient $worker Actual destination
     * @param ?Closure(UploadWorkerWrite): void $enqueue Queue this line until its first byte, absent for a synchronous handoff
     * @return string|UploadFrameAssignment|null IPC receipt, interruption of a remote window, or null for unbudgeted input
     * @throws LogicException When the pending receipt cannot be assigned
     * @throws PeerTransportException When the original peer grant cannot be canceled
     * @throws InvalidArgumentException When the interruption signal cannot be named
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws RtCollectionNotReadableException When the declaration cannot be read
     * @throws InvalidFormatException When the worker line cannot be formed
     */
    public function assignUploadFrame(
        WebSocketFrameBinarySignalDTO $frame, WorkerClient $worker, ?Closure $enqueue = null,
    ): string|UploadFrameAssignment|null {
        $receipt = $this->frameReceipts[$frame] ?? null;
        if ($receipt === null) {
            return null;
        }
        $receiptId = $receipt->id;
        $binding = $receipt->source;
        if ($binding !== null && ($binding->session !== null || !$binding->isCurrent())) {
            $request = $binding->request;
            // Another parked portion may have closed this demand, and the browser may have reused its file id.
            if (($this->demands[$request->acceptKey][$request->clientUploadId] ?? null) === $binding) {
                $this->interrupt($request->acceptKey, $request->clientUploadId);
            }
            return UploadFrameAssignment::Interrupted;
        }
        $incoming = $this->pendingFiles[$receiptId] ?? null;
        if ($incoming instanceof UploadMemoryPeerWindow) {
            if (!$incoming->session->acceptsUploads()) {
                throw new LogicException('A file portion parked on an ended peer session cannot enter a new worker delivery');
            }
            if (!$incoming->isCurrent()) {
                return UploadFrameAssignment::Interrupted;
            }
        }
        if (isset($this->pendingWrites[$receiptId]) || ($enqueue !== null && !isset($this->pendingReceipts[$receiptId]))) {
            return UploadFrameAssignment::Interrupted;
        }
        $channel = $this->channels[$worker] ??= $this->generation . ':worker:' . ++$this->channelSequence;
        $started = function () use ($receiptId, $channel): void {
            if ($this->pool->assign($receiptId, $channel) === null) {
                throw new LogicException('Upload receipt cannot enter another worker incarnation');
            }
            $this->finishPending($receiptId);
        };
        if ($enqueue === null) {
            $started();
        } else {
            $permitted = $incoming instanceof UploadMemoryPeerWindow
                ? static fn (): bool => $incoming->session->acceptsUploads() && $incoming->isCurrent()
                : static fn (): bool => $binding === null || ($binding->session === null && $binding->isCurrent());
            // The RT turn holds this admission beside its JSON, then the write permission holds it beside the buffered line.
            $this->pendingWrites[$receiptId] = WeakReference::create($permitted);
            $enqueue(new UploadWorkerWrite($receiptId, $permitted, $started));
        }
        return $receiptId;
    }

    /**
     * Called after a complete router/start-queue mutation, outside the drain's local payload scope.
     * An unstarted worker line remains charged until both its raw frame and its serialized copy are gone.
     * A retired RT queue retains the same admission until its deferred cleanup removes the turn.
     *
     * @throws EnvException When placement configuration is invalid
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws LogicException When a ledger invariant is broken
     * @throws InvalidFormatException When an internally produced permission is invalid
     * @throws InvalidArgumentException When an internally queued credit signal cannot be named
     * @throws PeerTransportException When an ordered peer reservation is inconsistent
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function afterDispatch(): void
    {
        foreach ($this->firstCreditWrites as $source => $write) {
            if ($write->get() === null) {
                if (!$source->canceled) {
                    $source->opening->receivedCredit = true;
                    ($this->inputs[$source->request->acceptKey] ?? null)?->forgetCancels($source->opening);
                }
                unset($this->firstCreditWrites[$source]);
            }
        }
        foreach ($this->checkedReadyWrites as $opening => $write) {
            if ($write->get() === null) {
                unset($this->checkedReadyWrites[$opening]);
                if ($opening->ownerStillAccepts()) {
                    $opening->declaration = $opening->ownerTmpIndex;
                    $opening->ready = true;
                }
                $this->needsWake = true;
            }
        }
        // A rejected guard withdraws its write. A completed dispatch releases the last reference to the guard.
        foreach ($this->absenceWrites as $opening => $write) {
            if ($write->get() !== null) {
                continue;
            }
            if ($opening->ownerCheck?->accepting === false && $opening->ownerCheck->isCurrent() && $this->canReportAbsence($opening)) {
                $opening->earlyCredit = null;
                $opening->declaration = $opening->ownerTmpIndex;
                $input = $this->inputs[$opening->acceptKey];
                $input->beginOpening($opening);
                $input->endOpening($opening, UploadPhase::FAILED->value);
                $this->cancel($opening->acceptKey, $opening->file);
            }
            $this->forgetInit($opening);
        }
        $usedBytes = $this->pool->getUsedBytes();
        foreach ($this->pendingReceipts as $receiptId => $frame) {
            if ($frame->get() === null && ($this->pendingWrites[$receiptId] ?? null)?->get() === null) {
                $this->pool->discardPending($receiptId);
                $this->finishPending($receiptId);
            }
        }
        $this->settlePeerTransfers();
        $assignment = Hilos::$cluster?->placement()?->uploadWorkerAssignment();
        if ($assignment !== $this->lastUploadAssignment) {
            $this->lastUploadAssignment = $assignment;
            $this->needsWake = true;
        }
        if ($usedBytes !== $this->pool->getUsedBytes() || $this->needsWake) {
            $this->needsWake = false;
            foreach ($this->peers as $peer) {
                $peer->wake();
            }
            $this->advanceTestDeliveries();
            $this->wake();
        }
    }

    /** Recheck removed outbound bytes without issuing new grants during terminal shutdown. */
    public function settlePeerTransfers(): void
    {
        foreach ($this->peers as $id => $peer) {
            $peer->afterDispatch();
            if ($peer->canResumeReservations()) {
                $this->needsWake = true;
            }
            if ($peer->canForget()) {
                unset($this->peers[$id]);
            }
        }
    }

    /**
     * @param string $acceptKey Parser already cleared its bytes and unused permission
     * @throws PeerTransportException When peer cancellation metadata is inconsistent
     * @throws LogicException When local unused capacity is inconsistent
     */
    public function onUploadConnectionClosed(string $acceptKey): void
    {
        foreach ($this->pendingInits[$acceptKey] ?? [] as $pending) {
            $this->forgetInit($pending['next']);
        }
        foreach ($this->remoteUploads[$acceptKey] ?? [] as $remote) {
            $remote->cancel();
        }
        unset($this->remoteUploads[$acceptKey]);
        unset($this->inputs[$acceptKey], $this->demands[$acceptKey]);
        $this->needsWake = true;
    }

    /**
     * @param WorkerClient $worker Registered reporter
     * @param int $memoryPoolBytes Positive effective setting
     * @throws EnvException When placement configuration is invalid
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws LogicException When a ledger invariant is broken
     * @throws InvalidFormatException When an internally produced permission is invalid
     * @throws InvalidArgumentException When an internally queued credit signal cannot be named
     * @throws PeerTransportException When an ordered peer reservation is inconsistent
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onUploadSettings(WorkerClient $worker, int $memoryPoolBytes): void
    {
        if (!$worker->isRegistered() || $memoryPoolBytes <= 0) {
            return;
        }
        $this->pool->setLimitBytes($memoryPoolBytes);
        $this->needsWake = true;
        $this->wake();
    }

    /**
     * @param WorkerClient $worker Exact registered channel that processed these receipts
     * @param list<string> $receiptIds Ids only; byte counts come from the ledger
     * @throws EnvException When placement configuration is invalid
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws LogicException When a ledger invariant is broken
     * @throws InvalidFormatException When an internally produced permission is invalid
     * @throws InvalidArgumentException When an internally queued credit signal cannot be named
     * @throws PeerTransportException When an ordered peer reservation is inconsistent
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onUploadConsumed(WorkerClient $worker, array $receiptIds): void
    {
        $channel = $this->channels[$worker] ?? null;
        if (!$worker->isRegistered() || $channel === null) {
            return;
        }
        foreach ($receiptIds as $receiptId) {
            $this->pool->settle($receiptId, $channel);
        }
        $this->needsWake = true;
        $this->wake();
    }

    /** @param WorkerClient $worker Channel with confirmed process exit and discarded transport buffers */
    public function discardUploadWorker(WorkerClient $worker): void
    {
        $channel = $this->channels[$worker] ?? null;
        if ($channel !== null) {
            $this->pool->discardChannel($channel);
            unset($this->channels[$worker]);
            $this->needsWake = true;
        }
    }

    /** @return array{limitBytes: int, usedBytes: int, waitingUploads: int, pendingPeerReservations: int} Live ledger boundary */
    public function inspect(): array
    {
        $waitingUploads = count($this->testDeliveries);
        foreach ($this->pendingInits as $requests) {
            $early = [];
            foreach ($requests as $entry) {
                $credit = $entry['next']->earlyCredit;
                if ($credit !== null) {
                    $early[spl_object_id($credit)] = true;
                }
            }
            $waitingUploads += count($early);
        }
        foreach ($this->demands as $uploads) {
            foreach ($uploads as $demand) {
                if (($this->pool->getSendUpToBytes($demand->request->acceptKey, $demand->request->clientUploadId) ?? 0)
                    < $demand->request->bytes) {
                    $waitingUploads++;
                }
            }
        }
        $pendingPeerReservations = 0;
        foreach ($this->peers as $peer) {
            $pendingPeerReservations += $peer->pendingReservations();
        }

        return ['limitBytes' => $this->pool->getLimitBytes(), 'usedBytes' => $this->pool->getUsedBytes(),
            'waitingUploads' => $waitingUploads, 'pendingPeerReservations' => $pendingPeerReservations];
    }

    /**
     * Called only behind both ordinary test:* environment gates, without a DB setting write.
     *
     * @param int $bytes Nonnegative test capacity, including suspension at zero
     * @throws LogicException When the requested limit is negative
     */
    public function setTestLimit(int $bytes): void
    {
        $this->pool->setLimitBytes($bytes);
        $this->needsWake = true;
    }

    /**
     * @param string $targetNodeId Validated live test-agent node
     * @param string $agentType Validated test-agent type
     * @param ?string $agentIndex Validated test-agent instance
     * @param int $bytes Raw fixture length, validated by the command boundary
     * @param Closure(UploadMemoryTestDelivery, SignalDTO): void $deliver Production daemon delivery helper
     * @throws LogicException When a local reservation invariant is broken
     * @throws PeerTransportException When the destination session disappears before admission
     * @throws InvalidArgumentException When the binary signal cannot be named
     */
    public function enqueueTest(string $targetNodeId, string $agentType, ?string $agentIndex, int $bytes, Closure $deliver): void
    {
        $id = 'pool_' . ++$this->testSequence;
        $delivery = new UploadMemoryTestDelivery($id, $targetNodeId, $agentType, $agentIndex, $bytes, $deliver);
        if ($this->nodeId !== null && $targetNodeId !== $this->nodeId) {
            $session = $this->peerServer?->uploadSessionToNode($targetNodeId);
            if ($session === null) {
                throw new PeerTransportException('Upload fixture target has no live peer session');
            }
            $this->remoteUploads[$id][$id] = new UploadMemoryRemoteUpload(
                $this->pool, $this->peer($session), $id, $id, $bytes, strcmp($this->nodeId, $targetNodeId) < 0,
            );
        }
        $this->testDeliveries[$id] = $delivery;
        $this->needsWake = true;
        $this->advanceTestDeliveries();
    }

    /**
     * @param PeerServer $server This node's existing peer transport
     * @param string $nodeId Stable lexicographic acquisition identity
     */
    public function setPeerServer(PeerServer $server, string $nodeId): void
    {
        $this->peerServer = $server;
        $this->nodeId = $nodeId;
    }

    /**
     * @param PeerLink $link Actual incarnation supplying the control frame
     * @param PeerDTO $frame Validated upload control metadata
     * @throws PeerTransportException When link or request metadata is invalid
     * @throws LogicException When a pool invariant is broken
     */
    public function onPeerControl(PeerLink $link, PeerDTO $frame): void
    {
        $this->peer($this->receivingSession($link))->receive($frame);
        $this->needsWake = true;
    }

    /**
     * @param PeerNodeSession $session Exact generation relinquishing its windows
     * @throws RandomException When an interruption observer cannot obtain entropy
     * @throws LogicException When unused peer capacity is inconsistent
     * @throws PeerTransportException When the original peer window cannot be canceled
     * @throws InvalidArgumentException When the upload interruption signal cannot be named
     */
    public function onPeerClosed(PeerNodeSession $session): void
    {
        $failure = null;
        try {
            ($this->peers[spl_object_id($session)] ?? null)?->close();
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        foreach ($this->pendingInits as $key => $requests) {
            foreach ($requests as $id => $pending) {
                if ($pending['session'] === $session) {
                    $session->sentUploadFiles->releaseBytes($pending['bytes']);
                    $this->pendingInits[$key][$id]['session'] = null;
                    $this->pendingInits[$key][$id]['bytes'] = 0;
                }
            }
        }
        foreach ($this->remoteUploads as $acceptKey => $uploads) {
            foreach ($uploads as $clientUploadId => $remote) {
                if ($remote->peer->session !== $session) {
                    continue;
                }
                try {
                    if (isset($this->demands[$acceptKey][$clientUploadId])) {
                        $this->interrupt($acceptKey, (string)$clientUploadId);
                    } else {
                        $this->cancel($acceptKey, (string)$clientUploadId);
                        unset($this->testDeliveries[$acceptKey]);
                    }
                } catch (RandomException $fatal) {
                    if (!$failure instanceof RandomException) {
                        $failure = $fatal;
                    }
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
        }
        $this->needsWake = true;
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Remember a link/placement fact without doing work in its notification stack. */
    public function onPeerChanged(): void
    {
        $this->needsWake = true;
    }

    /**
     * @param WebSocketFrameBinarySignalDTO $frame Raw object entering the production delivery path
     * @return bool Whether input admission has already budgeted its raw bytes
     */
    public function isBudgeted(WebSocketFrameBinarySignalDTO $frame): bool
    {
        return isset($this->frameReceipts[$frame]);
    }

    /**
     * Split a logical receipt along its existing windows without adding a byte obligation.
     * Every part retains the original signature, source, target and analytics metadata.
     *
     * @param PeerNodeSession $session Destination generation, checked before serialization
     * @param string $agentType Already resolved receiver
     * @param ?string $agentIndex Already resolved receiver instance
     * @param SignalDTO $signal Original admitted binary signal
     * @throws PeerTransportException When the original two-node window is no longer usable or a portion cannot be packed
     * @throws LogicException When a receipt cannot be split or assigned
     * @throws InvalidArgumentException When a portion signal cannot be named
     * @throws InvalidFormatException When a portion has invalid reservation metadata
     */
    public function sendPeerSignal(PeerNodeSession $session, string $agentType, ?string $agentIndex, SignalDTO $signal): void
    {
        if (!$signal->data instanceof WebSocketFrameBinarySignalDTO) {
            throw new PeerTransportException('Budgeted peer delivery needs the original raw binary DTO');
        }
        $frame = $signal->data;
        $chunk = UploadFrame::parse($frame->payload);
        $remote = $chunk === null ? null : ($this->remoteUploads[$frame->acceptKey][$chunk->clientUploadId] ?? null);
        if ($remote === null || $remote->peer->session !== $session || !$remote->peer->isOpen()) {
            throw new PeerTransportException('Upload placement or session changed after its browser grant');
        }
        $original = $this->frameReceipts[$frame] ?? null;
        if ($original === null) {
            throw new PeerTransportException('Upload peer frame has no admitted receipt');
        }
        if ($original->source !== null && ($original->source->session !== $session || !$original->source->isCurrent())) {
            throw new PeerTransportException('The admitted portion belongs to an earlier upload declaration or placement');
        }
        $receiptId = $original->id;
        $pinned = $this->pendingFiles[$receiptId] ?? null;
        if ($pinned instanceof UploadMemoryCreditDemand) {
            if (($this->demands[$frame->acceptKey][$chunk->clientUploadId] ?? null) !== $pinned) {
                throw new PeerTransportException('The admitted browser frame belongs to an earlier upload credit');
            }
            $pinned = $pinned->session;
        }
        if ($pinned !== null && $pinned !== $session) {
            throw new PeerTransportException('The admitted browser frame belongs to an earlier upload session');
        }
        if ($original->byteCount !== strlen($chunk->bytes)) {
            throw new PeerTransportException('Upload peer frame length disagrees with its admitted receipt');
        }
        $offsetBytes = 0;
        $packed = [];
        $parts = $this->pool->splitPending($receiptId, function (UploadMemoryReceipt $part) use (
            $remote, $frame, $chunk, $agentType, $agentIndex, $signal, &$offsetBytes, &$packed,
        ): void {
            $localWindowId = array_key_first($part->reservationBytes);
            $envelope = $remote->portionEnvelope($localWindowId, $part->id, $part->byteCount);
            $portion = new WebSocketFrameBinarySignalDTO($frame->acceptKey,
                chr(strlen($chunk->clientUploadId)) . $chunk->clientUploadId . substr($chunk->bytes, $offsetBytes, $part->byteCount));
            $packed[$part->id] = PeerPackedUpload::pack(new PeerSignalDTO($this->nodeId, $remote->peer->nodeId, $agentType, $agentIndex,
                new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $portion, $signal->meta), $envelope));
            $offsetBytes += $part->byteCount;
        });
        $file = $agentType === HilosAgentType::HILOS_UPLOADS ? StateHilosUpload::keyFor($frame->acceptKey, $chunk->clientUploadId) : null;
        try {
            foreach ($parts as $part) {
                $remote->peer->sendPortion($frame, $packed[$part->id], $file);
                $remote->afterSend(array_key_first($part->reservationBytes), $part->byteCount);
            }
        } finally {
            $this->finishPending($receiptId);
        }
    }

    /**
     * @param PeerLink $link Original established receiver channel
     * @param PeerSignalDTO $frame Decoded signal with receiver reservation
     * @return ?UploadMemoryReceipt Deliverable portion, or null after acknowledging a duplicate or an interrupted grant
     * @throws PeerTransportException When raw bytes are not covered by the original receiver grant
     * @throws LogicException When a receiver ledger invariant is broken
     */
    public function acceptPeerSignal(PeerLink $link, PeerSignalDTO $frame): ?UploadMemoryReceipt
    {
        if (!$frame->signal->data instanceof WebSocketFrameBinarySignalDTO || $frame->uploadReservation === null) {
            throw new PeerTransportException('Reserved peer signal needs a signed binary upload portion');
        }
        $chunk = UploadFrame::parse($frame->signal->data->payload);
        if ($chunk === null) {
            throw new PeerTransportException('Reserved peer upload has no valid signature');
        }
        $session = $this->receivingSession($link);
        $file = $frame->agentType === HilosAgentType::HILOS_UPLOADS
            ? StateHilosUpload::keyFor($frame->signal->data->acceptKey, $chunk->clientUploadId) : null;
        $peer = $this->peer($session);
        $receipt = $peer->accept($frame->uploadReservation, strlen($chunk->bytes), $file);
        if ($receipt !== null) {
            $this->trackPending($frame->signal->data, $receipt);
            if ($file !== null) {
                $window = $this->pendingFiles[$receipt->id] = $peer->fileWindow($frame->uploadReservation->reservationId, $file);
                if (!$window->isCurrent()) {
                    $receipt = null;
                }
            }
        }
        $session->uploadStream()->send(new PeerUploadAcceptedDTO($frame->uploadReservation->receiptId));

        return $receipt;
    }

    /**
     * Reconcile only metadata; the declared upload is read by its existing composite finder.
     *
     * @throws EnvException When placement configuration is invalid
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws LogicException When a ledger invariant is broken
     * @throws InvalidFormatException When an internally produced permission is invalid
     * @throws InvalidArgumentException When an internally queued credit signal cannot be named
     * @throws RtCollectionNotReadableException When the declaration cannot be read
     * @throws PeerTransportException When the original reservation cannot be released
     */
    private function wake(): void
    {
        $readable = Hilos::$rt !== null && SourceInterestRegistry::isReady(SourceChange::KIND_RT, StateHilosUpload::RT_COLLECTION);
        foreach ($this->pendingInits as $key => $requests) {
            $input = $this->inputs[$key];
            foreach ($requests as $entry) {
                $next = $entry['next'];
                if ($next->awaitingOwner) {
                    $this->advanceOwnerCheck($input, $next);
                    continue;
                }
                if (!$readable) {
                    continue;
                }
                $reply = $next->waitingReply;
                if ($reply === null) {
                    if ($next->readyOffers !== [] && !$next->ready) {
                        $this->resolveReady((string)$key, $next->file);
                    }
                    continue;
                }
                $next->observeRow($this->readDeclaration((string)$key, $next->file));
                $active = $next->follows($input->opening($next->file));
                if ($active === null || ($active && !$this->canAcceptOpening($input, $next))) {
                    continue;
                }
                $next->waitingReply = null;
                if ($active) {
                    $this->acceptOpening($input, $next, null);
                } else {
                    $this->forgetInit($next);
                }
                $this->queueInitReply((string)$key, $input, $reply);
            }
        }
        if (!$readable) {
            return;
        }
        foreach ($this->untrackedReady as $previous => $offer) {
            $input = $this->inputs[$previous->acceptKey] ?? null;
            if ($input !== null) {
                $this->releaseUntracked($input, $previous, $offer, null);
            }
        }
        foreach ($this->pendingProgress as $opening => $states) {
            $input = $this->inputs[$opening->acceptKey] ?? null;
            if ($input !== null) {
                $this->releaseProgress($input, $opening, null);
            }
        }
        foreach ($this->pendingTerminals as $opening => $waiting) {
            $key = $opening->acceptKey;
            $file = $opening->file;
            $current = ($this->inputs[$key] ?? null)?->opening($file) ?? ($this->demands[$key][$file] ?? null)?->opening;
            if ($current !== $opening) {
                unset($this->pendingTerminals[$opening]);
                continue;
            }
            $row = Hilos::$rt->hilosUploads->find($key, $file);
            $opening->observeRow($row);
            if ($row === null && $opening->declaration !== null) {
                $this->finishTerminal($key, UploadStateSignalData::gone($file));
            } elseif ($row?->phase === UploadPhase::FAILED && $row->staleSince() === null && $opening->matchesFailedRow($row)) {
                $this->finishTerminal($key, UploadStateSignalData::fromUpload($row));
            }
        }
        foreach ($this->demands as $acceptKey => $uploads) {
            foreach ($uploads as $clientUploadId => $demand) {
                if ($demand->awaitingInit) {
                    $input = $this->inputs[$acceptKey];
                    if ($this->fileRequests((string)$acceptKey, (string)$clientUploadId) === []) {
                        $this->cancel((string)$acceptKey, (string)$clientUploadId);
                    }
                    continue;
                }
                $opening = $demand->opening;
                $upload = Hilos::$rt->hilosUploads->find($acceptKey, (string)$clientUploadId);
                $opening->observeRow($upload);
                if (($opening->requestId !== null || $opening->previous !== null || $opening->previousRow !== null)
                    && $opening->declaration === null) {
                    continue;
                }
                if ($opening->requestId !== null && $demand->tmpIndex === null
                    && ($upload?->tmpIndex !== $opening->declaration || $upload?->staleSince() !== null)) {
                    continue;
                }
                if ($upload === null) {
                    if ($demand->admitted || isset($this->remoteUploads[$acceptKey][$clientUploadId])) {
                        $this->cancel($acceptKey, (string)$clientUploadId);
                    }
                    continue;
                }
                if ($upload->declaredSize !== $demand->request->bytes || !$upload->phase->isReceiving()) {
                    if ($upload->staleSince() === null || !isset($this->pendingTerminals[$opening])) {
                        $this->cancel($acceptKey, (string)$clientUploadId);
                    }
                    continue;
                }
                if (($opening->requestId !== null && $upload->tmpIndex !== $opening->declaration)
                    || ($demand->tmpIndex !== null && $demand->tmpIndex !== $upload->tmpIndex)) {
                    $this->cancel($acceptKey, (string)$clientUploadId);
                    continue;
                }
                if ($demand->deferredCredit !== null && $demand->isCurrent(requireFresh: true)) {
                    $retry = $demand->deferredCredit;
                    $demand->deferredCredit = null;
                    $this->publishCredit($retry, $demand);
                }
                $destination = Hilos::$sr->placeAgentDestination(new AgentDestination(HilosAgentType::HILOS_UPLOADS));
                $placement = Hilos::$cluster?->placement();
                $assignment = $placement?->uploadWorkerAssignment();
                if (!$opening->ownerStillAccepts() || ($demand->tmpIndex !== null && $demand->assignment !== $assignment)) {
                    $this->interrupt($acceptKey, (string)$clientUploadId);
                    continue;
                }
                if ($demand->tmpIndex !== null && $demand->session === null && !$destination instanceof AgentDestination) {
                    $this->interrupt($acceptKey, (string)$clientUploadId);
                    continue;
                }
                $remote = $this->remoteUploads[$acceptKey][$clientUploadId] ?? null;
                if ($remote !== null && (!$destination instanceof RemoteAgentDestination
                    || $destination->nodeId !== $remote->peer->nodeId || !$remote->peer->isOpen()
                    || $this->peerServer?->uploadSessionToNode($destination->nodeId) !== $remote->peer->session)) {
                    // Looking up the route can expire the session and interrupt this demand on that stack.
                    if (($this->demands[$acceptKey][$clientUploadId] ?? null) === $demand) {
                        $this->interrupt($acceptKey, (string)$clientUploadId);
                    }
                    continue;
                }
                if ($upload->staleSince() !== null || $upload->tmpIndex === null || ($placement !== null && ($assignment === null
                    || ($destination instanceof AgentDestination && !$assignment->local)
                    || ($destination instanceof RemoteAgentDestination && $assignment->nodeId !== $destination->nodeId)))) {
                    continue;
                }
                if ($destination instanceof RemoteAgentDestination) {
                    $session = $this->peerServer?->uploadSessionToNode($destination->nodeId);
                    if ($session === null) {
                        continue;
                    }
                    $demand->assignment = $assignment;
                    $demand->tmpIndex = $upload->tmpIndex;
                    $demand->session = $session;
                    $opening->noteDestination($session);
                    $remote ??= $this->remoteUploads[$acceptKey][$clientUploadId] = new UploadMemoryRemoteUpload(
                        $this->pool, $this->peer($session), $acceptKey, (string)$clientUploadId, $upload->declaredSize,
                        strcmp($this->nodeId, $destination->nodeId) < 0,
                    );
                    while (($published = $remote->reserveNext()) !== null) {
                        $demand->admitted = true;
                        $this->publishCredit($published, $demand);
                    }
                    continue;
                }
                if (!$destination instanceof AgentDestination) {
                    continue;
                }
                $demand->assignment = $assignment;
                $demand->tmpIndex = $upload->tmpIndex;
                $opening->noteDestination(null);
                $this->pool->request($acceptKey, (string)$clientUploadId, $upload->declaredSize);
                $demand->admitted = true;
            }
        }

        $deferred = [];
        while (($held = $this->pool->reserveNext()) !== null) {
            $upload = Hilos::$rt->hilosUploads->find($held->acceptKey, $held->clientUploadId);
            if ($upload === null || !$upload->phase->isReceiving()) {
                $this->cancel($held->acceptKey, $held->clientUploadId);
                continue;
            }
            if ($upload->staleSince() !== null
                || !Hilos::$sr->placeAgentDestination(new AgentDestination(HilosAgentType::HILOS_UPLOADS)) instanceof AgentDestination) {
                $this->pool->releaseUnused($held->id, 0);
                if (isset($deferred[$held->requestId])) {
                    break;
                }
                $deferred[$held->requestId] = true;
                continue;
            }
            $published = $this->pool->publish($held->id);
            if ($published === null) {
                throw new LogicException('Upload memory reservation disappeared before publication');
            }
            $this->publishCredit($published, $this->demands[$held->acceptKey][$held->clientUploadId]);
        }
    }

    /**
     * @param PeerLink $link Source of the decoded frame
     * @return PeerNodeSession Generation certified by this writer
     * @throws PeerTransportException When the source is no longer its session's active writer
     */
    private function receivingSession(PeerLink $link): PeerNodeSession
    {
        $session = $link->nodeSession();
        if ($session === null || $session->writer() !== $link || !$session->acceptsUploads() || $link->isReplaced()) {
            throw new PeerTransportException('Upload control needs an established live peer session');
        }
        return $session;
    }

    /**
     * @param PeerNodeSession $session Owner of the upload windows
     * @return UploadMemoryPeer Session accounting over the existing node pool
     */
    private function peer(PeerNodeSession $session): UploadMemoryPeer
    {
        return $this->peers[spl_object_id($session)] ??= new UploadMemoryPeer(
            $this->pool, $session, $this->generation . ':peer:' . ++$this->channelSequence . ':' . $session->nodeId, $session->nodeId,
        );
    }

    /**
     * @param UploadMemoryReservation $published Window already held on every required node
     * @param UploadMemoryCreditDemand $source Declaration and assignment that issued this permission
     * @throws LogicException When admission cannot install the window
     * @throws InvalidFormatException When its cumulative boundary is invalid
     * @throws InvalidArgumentException When the credit signal cannot be named
     */
    private function publishCredit(UploadMemoryReservation $published, UploadMemoryCreditDemand $source): void
    {
        $input = $this->inputs[$published->acceptKey];
        $input->allow($published, $source);
        $track = $source->opening->ownerTmpIndex !== null && !$source->opening->receivedCredit && !isset($this->firstCreditWrites[$source]);
        $current = function () use ($input, $published, $source, $track): bool {
            if ($input->permits($published) && $source->isCurrent()) {
                if ($source->isCurrent(requireFresh: true)) {
                    return true;
                }
                if ($published->sendUpToBytes > ($source->deferredCredit?->sendUpToBytes ?? 0)) {
                    $source->deferredCredit = $published;
                }
            }
            if ($track) {
                unset($this->firstCreditWrites[$source]);
            }
            return false;
        };
        if ($track) {
            $this->firstCreditWrites[$source] = WeakReference::create($current);
        }
        Hilos::$sr->queueGuardedSignal(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_CREDIT),
            new WebSocketSignalData(
                new UploadCreditSignalData($published->clientUploadId, $published->sendUpToBytes),
                targetAcceptKey: $published->acceptKey,
            ),
            $current,
        );
    }

    /**
     * @param string $acceptKey Browser whose original owner or peer session disappeared
     * @param string $clientUploadId Upload to close through the existing gone contract
     * @throws LogicException When unused capacity cannot be canceled
     * @throws PeerTransportException When peer cancellation metadata is inconsistent
     * @throws InvalidArgumentException When the gone signal cannot be named
     */
    private function interrupt(string $acceptKey, string $clientUploadId): void
    {
        $demand = $this->demands[$acceptKey][$clientUploadId] ?? null;
        $opening = ($this->inputs[$acceptKey] ?? null)?->opening($clientUploadId);
        if ($demand !== null && $opening !== null && $demand->opening !== $opening) {
            $this->cancel($acceptKey, $clientUploadId);
            return;
        }
        $this->finishTerminal($acceptKey, UploadStateSignalData::gone($clientUploadId));
    }

    /**
     * @param string $acceptKey Socket whose original demand ends
     * @param UploadStateSignalData $state Terminal belonging to this declaration
     * @param bool $direct Whether the authenticated peer caller can write to the socket on this stack
     * @return bool Whether that direct delivery still belongs to the socket
     * @throws InvalidArgumentException When the terminal signal cannot be named
     * @throws LogicException When unused capacity cannot be canceled
     * @throws PeerTransportException When the original peer reservation cannot be released
     */
    private function finishTerminal(string $acceptKey, UploadStateSignalData $state, bool $direct = false): bool
    {
        $input = $this->inputs[$acceptKey] ?? null;
        $opening = $input?->opening($state->clientUploadId);
        $declaration = $opening?->declaration;
        if ($opening !== null) {
            unset($this->pendingTerminals[$opening]);
        }
        $current = $input?->observeTerminal($state);
        $demand = $this->demands[$acceptKey][$state->clientUploadId] ?? null;
        $this->cancel($acceptKey, $state->clientUploadId);
        if ($demand?->awaitingInit && $demand->opening !== $opening) {
            $this->demands[$acceptKey][$state->clientUploadId] = $demand;
        }
        if ($current === null || !$current()) {
            return false;
        }
        if ($direct) {
            return true;
        }
        Hilos::$sr->queueGuardedSignal(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(HilosSignalConstants::HILOS_UPLOAD_STATE), new WebSocketSignalData($state, targetAcceptKey: $acceptKey),
            function () use ($acceptKey, $state, $declaration, $input, $current): bool {
                if (($this->inputs[$acceptKey] ?? null) !== $input || !$current()) {
                    return false;
                }
                if ($declaration === null) {
                    return true;
                }
                $row = Hilos::$rt?->hilosUploads->find($acceptKey, $state->clientUploadId);
                return !$row?->phase->isReceiving() || $row->tmpIndex === $declaration;
            });
        return false;
    }

    /** Materialize exactly one signed fixture only after every required window has been granted. */
    private function advanceTestDeliveries(): void
    {
        foreach ($this->testDeliveries as $id => $delivery) {
            $remote = $this->remoteUploads[$id][$id] ?? null;
            if ($remote !== null && (!$remote->peer->isOpen()
                || $this->peerServer?->uploadSessionToNode($delivery->targetNodeId) !== $remote->peer->session)) {
                $remote->cancel();
                unset($this->remoteUploads[$id], $this->testDeliveries[$id]);
                continue;
            }
            while ($delivery->reservedBytes < $delivery->bytes) {
                $held = $remote === null ? $this->pool->hold($id, $id, $delivery->bytes) : $remote->reserveNext();
                if ($held === null) {
                    break;
                }
                if ($remote === null) {
                    $held = $this->pool->publish($held->id);
                }
                $delivery->requestId = $held->requestId;
                $delivery->reservedBytes += $held->remainingBytes;
            }
            if ($delivery->reservedBytes !== $delivery->bytes) {
                continue;
            }
            $receipt = $this->pool->acceptPending($delivery->requestId, 0, $delivery->bytes);
            if ($receipt === null) {
                throw new LogicException('Upload fixture lost its admitted windows');
            }
            $frame = new WebSocketFrameBinarySignalDTO($id, chr(strlen($id)) . $id . str_repeat('x', $delivery->bytes));
            $this->onUploadFrameQueued($frame, $receipt);
            unset($this->testDeliveries[$id]);
            try {
                ($delivery->deliver)($delivery, new SignalDTO(new SignalSource(SignalSource::DAEMON),
                    new SignalType(SignalTypeConstants::FRAME_BINARY), new SignalName(SignalTypeConstants::FRAME_BINARY), $frame));
            } finally {
                if ($remote === null) {
                    $this->pool->cancel($id, $id);
                } else {
                    $remote->cancel();
                    unset($this->remoteUploads[$id]);
                }
            }
        }
    }

}
