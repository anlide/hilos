<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use WeakMap;
use WeakReference;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Random\RandomException;
use SplQueue;
use Throwable;

/** The local freeze publication and the last picture received from each peer owner. */
final class FreezeTopic
{
    private const int BOOTSTRAP_STEPS = 16;

    public readonly PeerTopicPublisher $publisher;

    /** @var array<string, PeerTopicCopy> Last complete picture of each owner, retained across sessions */
    private array $copies = [];

    /** @var ?Generator<int, void> Publisher's single walk of all waiting versions */
    private ?Generator $delivery = null;

    /** @var SplQueue<Generator<int, ?int>> Historical storage ready for paid release */
    private SplQueue $retirements;

    /** @var ?Closure(Generator<int, ?int>): void Live retirement callback, released at terminal disposal */
    private ?Closure $deferRelease;

    private ?EventLoop $deliveryLoop = null;

    private ?ReadyWork $deliveryWork = null;

    private FreezeDispatchBudget $workBudget;
    private ?int $transportDemandThrough = null;

    /** @var WeakMap<PeerNodeSession, FreezePeerInput> Assemblies on the exact authenticated owner sessions */
    private readonly WeakMap $receivers;
    /** @var SplQueue<PeerNodeSession> Sessions whose bounded part can now be advanced */
    private SplQueue $incoming;
    /** @var WeakMap<PeerNodeSession, FreezePeerOutput> Pending versions on exact recipient sessions */
    private readonly WeakMap $senders;
    /** @var WeakMap<PeerTopicSnapshotDTO|PeerTopicChangeDTO, FreezePublicationEncoding> Optional single part of each pinned version */
    private readonly WeakMap $encodings;
    /** @var SplQueue<FreezePeerOutput> Runnable recipients, revisited in order */
    private SplQueue $outgoing;
    private bool $advancing = false;
    private int $windowInputVersion = 0;

    /**
     * @param Closure(PeerNodeSession): bool $isCurrent Checks the peer server's live session for this owner
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, string): bool $send Admits a publication to its exact session
     * @param ?Closure(): iterable<?PeerNodeSession> $candidates Captures original session slots without walking them
     * @param ?Closure(): bool $hasSyncDemand Checks for the coordinator's already scheduled work
     * @param ?Closure(PeerNodeSession, ?int, FreezePicture|FreezeChange|null): void $accepted Delivers the new value and releases input
     * @param ?Closure(PeerNodeSession, PeerTransportException): void $inputRefused Drops a session with an unusable freeze version
     * @param ?Closure(PeerNodeSession, FreezePeerTurn): void $reserve Holds one turn until its final part is numbered
     * @param ?Closure(PeerNodeSession, FreezePeerTurn, bool): void $release Releases the completed turn and, on a snapshot, the handshake
     * @param ?Closure(PeerNodeSession, PeerFreezePartDTO, string, PeerTopicSnapshotDTO|PeerTopicChangeDTO): PeerSendAdmission $write
     *        Numbers the part in its open RT turn
     */
    public function __construct(
        private readonly Closure $isCurrent,
        Closure $send,
        ?Closure $candidates = null,
        private readonly ?Closure $hasSyncDemand = null,
        private readonly ?Closure $accepted = null,
        private readonly ?Closure $inputRefused = null,
        private readonly ?Closure $reserve = null,
        private readonly ?Closure $release = null,
        private readonly ?Closure $write = null,
    ) {
        $owner = WeakReference::create($this);
        $this->retirements = new SplQueue();
        $this->incoming = new SplQueue();
        $this->receivers = new WeakMap();
        $this->outgoing = new SplQueue();
        $this->senders = new WeakMap();
        $this->encodings = new WeakMap();
        $this->shareWorkBudget(new FreezeDispatchBudget());
        $this->deferRelease = static fn (Generator $release) => $owner->get()?->queueRetirement($release);
        FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, false);
        $this->publisher = new PeerTopicPublisher(
            PeerTopicName::Freeze,
            new FreezePicture(null, null),
            $send,
            $candidates,
            static fn (Generator $delivery) => $owner->get()?->continueDelivery($delivery),
            packWhole: $this->write === null,
        );
    }

    /** @param ?EventLoop $loop Native FIFO used by either node role, absent while detached */
    public function bindDeliveryLoop(?EventLoop $loop): void
    {
        if ($this->deliveryLoop === $loop || ($loop !== null && $this->deferRelease === null)) {
            return;
        }
        $this->deliveryWork?->close();
        $this->deliveryLoop = $loop;
        $this->transportDemandThrough = null;
        if ($loop !== null) {
            FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, true);
        }
        $owner = WeakReference::create($this);
        $this->deliveryWork = $loop?->createReadyWork(static fn () => $owner->get()?->advanceDelivery());
        if ($this->hasDelivery()) {
            $this->deliveryWork?->markReady();
        }
    }

    /** @return bool Whether a bound delivery still owes visits or completion work */
    public function hasDelivery(): bool
    {
        return $this->deliveryWork !== null
            && ($this->delivery !== null || !$this->retirements->isEmpty() || !$this->incoming->isEmpty() || !$this->outgoing->isEmpty());
    }

    /** Releases the native owner and its registrations when the peer server terminates. */
    public function retireDelivery(): void
    {
        $this->bindDeliveryLoop(null);
        if ($this->deferRelease !== null) {
            FreezePayloadRetirement::setOwnerAvailable($this->deferRelease, false);
        }
        $this->deferRelease = null;
        $this->delivery = null;
        foreach ($this->senders as $cursor) {
            $this->unsubscribe($cursor->session);
        }
        foreach ($this->receivers as $session => $_) {
            $this->markStale($session);
        }
        $this->copies = [];
        $this->outgoing = new SplQueue();
        $this->incoming = new SplQueue();
        $this->publisher->discardPendingDelivery();
        $this->retirements = new SplQueue();
    }

    /** @param Generator<int, void> $delivery Publisher's ordered delivery with an effect-free first yield */
    private function continueDelivery(Generator $delivery): void
    {
        if ($this->deliveryWork === null) {
            foreach ($delivery as $_) {
            }
            return;
        }
        $this->delivery = $delivery;
        $this->deliveryWork->markReady();
    }

    /**
     * @internal The guarded coordinator phase shares the native topic owner's allowance.
     * @return ?RtWorkBudget Coordinator share of this dispatch, absent on the unbound path
     * @throws InvalidArgumentException Never: the fixed allowances are nonnegative
     */
    public function syncBudget(): ?RtWorkBudget
    {
        return $this->deliveryLoop === null ? null : $this->workBudget->reduction($this->deliveryLoop);
    }

    /**
     * @return ?RtWorkBudget Allowance also shared by the link's next physical stage
     * @throws InvalidArgumentException Never: the fixed allowances are nonnegative
     */
    public function transportBudget(): ?RtWorkBudget
    {
        if ($this->deliveryLoop === null) {
            return null;
        }
        $this->transportDemandThrough = $this->deliveryLoop->dispatchNumber() + 1;
        return $this->workBudget->peer($this->deliveryLoop);
    }

    /** @return bool Whether topic or link work needs a share of the dispatch */
    private function hasPeerDemand(): bool
    {
        return $this->hasDelivery() || ($this->deliveryLoop !== null && $this->transportDemandThrough !== null
            && $this->deliveryLoop->dispatchNumber() <= $this->transportDemandThrough);
    }

    /** @param FreezeDispatchBudget $budget Shared allowance for the owning master */
    public function shareWorkBudget(FreezeDispatchBudget $budget): void
    {
        $this->workBudget = $budget;
        $owner = WeakReference::create($this);
        $budget->peerDemand = static fn (): bool => $owner->get()?->hasPeerDemand() === true;
        $budget->reductionDemand = $this->hasSyncDemand;
    }

    /** @throws Throwable When a recipient send failed */
    private function advanceDelivery(): void
    {
        $this->advancing = true;
        try {
            $budget = $this->deliveryLoop === null ? null : $this->workBudget->peer($this->deliveryLoop);
            while ($budget !== null && $this->hasDelivery()) {
                $spent = $budget->usedSteps();
                if (!$this->incoming->isEmpty()) {
                    $this->advanceIncoming($budget);
                }
                if (!$this->outgoing->isEmpty()) {
                    $this->advanceOutgoing($budget);
                }
                $delivery = $this->delivery;
                if ($delivery !== null) {
                    if ($budget->takeExact() === null) {
                        break;
                    }
                    $delivery->next();
                    if ($this->delivery === $delivery && !$delivery->valid()) {
                        $this->delivery = null;
                    }
                }
                if (!$this->retirements->isEmpty()) {
                    $release = $this->retirements->bottom();
                    $bytes = $release->current() ?? 0;
                    if ($budget->takeExact($bytes) === null) {
                        break;
                    }
                    $release->next();
                    if (!$release->valid()) {
                        $this->retirements->dequeue();
                    }
                }
                if ($budget->usedSteps() === $spent) {
                    break;
                }
            }
        } catch (Throwable $failure) {
            $this->delivery = null;
            $loop = $this->deliveryLoop;
            $this->bindDeliveryLoop(null);
            $this->bindDeliveryLoop($loop);
            throw $failure;
        } finally {
            $this->advancing = false;
        }
        if ($this->hasDelivery()) {
            $this->deliveryWork?->markReady();
        }
    }

    /**
     * @param PeerNodeSession $source Current authenticated owner
     * @param PeerFreezePartDTO $part One accepted position, before the next position is read
     * @throws PeerTransportException If an application position is out of order
     * @throws Throwable When releasing the assembled frame to its owner fails
     */
    public function receivePart(PeerNodeSession $source, PeerFreezePartDTO $part): void
    {
        if ($this->deferRelease === null || !($this->isCurrent)($source)) {
            return;
        }
        $input = $this->receivers[$source] ??= new FreezePeerInput($this->deferRelease);
        $input->enqueue($part);
        $this->incoming->enqueue($source);
        $this->wakeCursors();
    }

    /**
     * @param PeerNodeSession $source Peer whose input cursor may need more work
     * @return bool Whether its next transport position has to wait on the current part
     */
    public function holdsRead(PeerNodeSession $source): bool
    {
        return ($this->receivers[$source] ?? null)?->hasPendingPart() ?? false;
    }

    /**
     * @param RtWorkBudget $budget Shared allowance for this dispatch
     * @throws Throwable When a completed or refused publication cannot be reported
     */
    private function advanceIncoming(RtWorkBudget $budget): void
    {
        if (!$budget->hasExactStep()) {
            return;
        }
        $source = $this->incoming->bottom();
        $input = $this->receivers[$source] ?? null;
        if ($input === null || !($this->isCurrent)($source)) {
            if ($budget->takeExact() !== null) {
                $this->incoming->dequeue();
            }
            return;
        }
        $spent = $budget->usedSteps();
        try {
            $value = $input->advance($budget);
        } catch (PeerTransportException $failure) {
            $this->incoming->dequeue();
            $this->markStale($source);
            $this->inputRefused?->__invoke($source, $failure);
            return;
        }
        if ($budget->usedSteps() === $spent && $budget->takeExact() === null) {
            return;
        }
        $this->incoming->dequeue();
        if ($input->hasPendingPart()) {
            $this->incoming->enqueue($source);
        } else {
            $this->accepted?->__invoke($source, $input->acceptedVersion(), $value);
        }
    }

    /** @throws Throwable When the unbound reader's owner cannot apply its frame */
    private function wakeCursors(): void
    {
        if ($this->advancing) {
            return;
        }
        if ($this->deliveryWork !== null) {
            $this->deliveryWork->markReady();
            return;
        }
        $this->advancing = true;
        try {
            while (!$this->incoming->isEmpty() || !$this->outgoing->isEmpty()) {
                $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES);
                if (!$this->incoming->isEmpty()) {
                    $this->advanceIncoming($budget);
                }
                if (!$this->outgoing->isEmpty()) {
                    $this->advanceOutgoing($budget);
                }
            }
        } finally {
            $this->advancing = false;
        }
    }

    /**
     * @param PeerNodeSession $recipient Exact session serving the topic
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $publication Pinned logical version
     * @throws Throwable When synchronous unbound output fails
     */
    public function queuePublication(PeerNodeSession $recipient, PeerTopicSnapshotDTO|PeerTopicChangeDTO $publication): void
    {
        if ($this->deferRelease === null || !($this->isCurrent)($recipient)) {
            return;
        }
        if (!isset($this->senders[$recipient])) {
            $owner = WeakReference::create($this);
            $exact = WeakReference::create($recipient);
            $this->senders[$recipient] = new FreezePeerOutput($recipient, static function () use ($owner, $exact): void {
                $session = $exact->get();
                if ($session !== null) {
                    $owner->get()?->wakeOutput($session);
                }
            });
        }
        $snapshot = $publication instanceof PeerTopicSnapshotDTO;
        $value = $snapshot ? $publication->picture : $publication->change;
        if (!$value instanceof FreezePayload) {
            throw new PeerTransportException('Freeze cursor requires a freeze value');
        }
        $encoding = $this->encodings[$publication] ??= new FreezePublicationEncoding($value, $publication->version, $snapshot);
        $this->senders[$recipient]->enqueue($publication, $encoding, $this->reserve);
    }

    /**
     * @param PeerNodeSession $recipient Exact session whose current version can now advance
     * @throws Throwable When synchronous unbound output fails
     */
    private function wakeOutput(PeerNodeSession $recipient): void
    {
        $cursor = $this->senders[$recipient] ?? null;
        if ($cursor === null || $cursor->queued || !$cursor->isRunnable()) {
            return;
        }
        $cursor->queued = true;
        $this->outgoing->enqueue($cursor);
        $this->wakeCursors();
    }

    /**
     * @param RtWorkBudget $budget Shared allowance for this dispatch
     * @throws Throwable When a part cannot take its transport position
     */
    private function advanceOutgoing(RtWorkBudget $budget): void
    {
        if (!$budget->hasExactStep()) {
            return;
        }
        $cursor = $this->outgoing->bottom();
        if (!$cursor->isRunnable() || !($this->isCurrent)($cursor->session) || ($this->senders[$cursor->session] ?? null) !== $cursor) {
            if ($budget->takeExact() !== null) {
                $this->outgoing->dequeue();
                $cursor->queued = false;
            }
            return;
        }
        $spent = $budget->usedSteps();
        $this->advanceOutputCursor($cursor, $budget);
        if ($budget->usedSteps() === $spent && $budget->takeExact() === null) {
            return;
        }
        $this->outgoing->dequeue();
        $cursor->queued = false;
        $this->wakeOutput($cursor->session);
    }

    /**
     * @param FreezePeerOutput $cursor Exact recipient's prepared portion
     * @param RtWorkBudget $budget Shared allowance for this dispatch
     * @throws Throwable When the part cannot take its transport position
     */
    private function advanceOutputCursor(FreezePeerOutput $cursor, RtWorkBudget $budget): void
    {
        try {
            $cursor->advance($budget, $this->release, $this->write);
        } catch (PeerTransportException $failure) {
            $this->inputRefused?->__invoke($cursor->session, $failure);
        }
    }

    /**
     * @param PeerNodeSession $recipient Recipient still on the handshake stack
     * @throws Throwable When the first publication cannot be prepared or sent
     */
    private function advanceBootstrap(PeerNodeSession $recipient): void
    {
        if ($this->advancing || $this->deliveryWork === null) {
            return;
        }
        $cursor = $this->senders[$recipient] ?? null;
        if ($cursor === null) {
            return;
        }
        $budget = $this->deliveryLoop === null ? null : $this->workBudget->peer($this->deliveryLoop);
        if ($budget === null) {
            return;
        }
        $this->advancing = true;
        try {
            for ($step = 0; $step < self::BOOTSTRAP_STEPS && $cursor->isRunnable() && ($this->isCurrent)($recipient); ++$step) {
                $before = $budget->usedSteps();
                $this->advanceOutputCursor($cursor, $budget);
                if ($budget->usedSteps() === $before) {
                    break;
                }
            }
        } finally {
            $this->advancing = false;
        }
    }

    /**
     * @param PeerNodeSession $source Exact session carrying an incoming fact
     * @return ?PeerTopicCopy Owner's copy, or null if its session is no longer current
     */
    public function copyFor(PeerNodeSession $source): ?PeerTopicCopy
    {
        if (!($this->isCurrent)($source)) {
            return null;
        }
        if (isset($this->copies[$source->nodeId])) {
            return $this->copies[$source->nodeId];
        }
        $owner = WeakReference::create($this);
        return $this->copies[$source->nodeId] = new PeerTopicCopy(
            PeerTopicName::Freeze,
            $source->nodeId,
            static fn (FreezeIntent|FreezeWindowInput $value) => $owner->get()?->retainFact($value),
        );
    }

    /**
     * @param PeerNodeSession $source Current owner session
     * @return ?FreezePicture Picture established on this exact session, if still fresh
     */
    public function freshPictureFor(PeerNodeSession $source): ?FreezePicture
    {
        $copy = $this->copyFor($source);
        return $copy?->isFreshFor($source) && $copy->picture instanceof FreezePicture ? $copy->picture : null;
    }

    /**
     * Retires the exact session's window payloads. The coordinator keeps decisions it checked under authority.
     *
     * @param PeerNodeSession $source Exact session whose copy has ended
     */
    public function markStale(PeerNodeSession $source): void
    {
        $receiver = $this->receivers[$source] ?? null;
        unset($this->receivers[$source]);
        if ($receiver !== null && $receiver->hasIncompleteVersion()) {
            $this->queueRetirement($receiver->retire());
        }
        ($this->copies[$source->nodeId] ?? null)?->markStale($source);
    }

    /**
     * @param PeerNodeSession $recipient Fresh session that needs a snapshot before its changes
     * @throws PeerTransportException When the snapshot cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function subscribe(PeerNodeSession $recipient): void
    {
        try {
            $this->publisher->subscribe($recipient);
            $this->advanceBootstrap($recipient);
        } catch (RandomException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new PeerTransportException("Could not publish freeze to {$recipient->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /** @param PeerNodeSession $recipient Session that ended */
    public function unsubscribe(PeerNodeSession $recipient): void
    {
        $cursor = $this->senders[$recipient] ?? null;
        unset($this->senders[$recipient]);
        if ($cursor !== null) {
            $this->queueRetirement($cursor->retire());
        }
        $this->publisher->unsubscribe($recipient);
    }

    /**
     * @param ?FreezeIntent $intent Authority to publish, including its target and release evidence
     * @param ?Closure(int): void $onAccepted Registers the assigned version before fan-out
     * @return PeerTopicChangeDTO Version assigned to this intent
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishIntent(?FreezeIntent $intent, ?Closure $onAccepted = null): PeerTopicChangeDTO
    {
        if ($intent !== null) {
            $this->retainIntent($intent);
        }
        return $this->publish(new FreezeChange(FreezeChange::KIND_INTENT, $intent), $onAccepted);
    }

    /**
     * @param ?FreezeApplied $applied Locally established phase and readiness
     * @return PeerTopicChangeDTO Version assigned to this local fact
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function publishApplied(?FreezeApplied $applied): PeerTopicChangeDTO
    {
        return $this->publish(new FreezeChange(FreezeChange::KIND_APPLIED, $applied));
    }

    /** @return ?FreezeWindowInput This master's own facts, including while there are no recipients */
    public function localWindowInput(): ?FreezeWindowInput
    {
        $picture = $this->publisher->currentPicture();
        return $picture instanceof FreezePicture ? $picture->windowInput : null;
    }

    /**
     * @param ?FreezeWindowInput $input This node's contribution, or null after its generation ends
     * @throws PeerTransportException When the replacement cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function retainLocalWindowInput(?FreezeWindowInput $input): void
    {
        if ($this->deferRelease === null) {
            throw new PeerTransportException('Retired freeze topic cannot retain window input');
        }
        $input?->deferRelease($this->deferRelease);
        $this->publish(new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, $input), function (int $version): void {
            $this->windowInputVersion = $version;
        });
    }

    /**
     * @param PeerNodeSession $recipient Exact session serving the first Maintenance subscribe
     * @return ?Closure(Closure(): void, ?Closure(): void=): void Registers the continuation behind this contribution
     */
    public function pendingWindowInputVisit(PeerNodeSession $recipient): ?Closure
    {
        if ($this->windowInputVersion <= ($this->senders[$recipient]->positionedVersion ?? 0)) {
            return null;
        }

        return function (Closure $attach, ?Closure $unwritten = null) use ($recipient): void {
            $visited = false;
            $this->publisher->afterCurrent(static function () use ($attach, &$visited): void {
                $attach();
                $visited = true;
            }, static function () use ($unwritten, &$visited): void {
                if (!$visited) {
                    $unwritten?->__invoke();
                }
            }, recipient: $recipient);
        };
    }

    /** @param ?FreezeBarrierRoster $roster Participants retained by a local diagnostic report */
    public function retainRoster(?FreezeBarrierRoster $roster): void
    {
        if ($this->deferRelease !== null) {
            $roster?->deferRelease($this->deferRelease);
        }
    }

    /** @return ?Closure(Generator<int, ?int>): void Stable owner shared by freeze diagnostics */
    public function retirementOwner(): ?Closure
    {
        return $this->deferRelease;
    }

    /** @param FreezeIntent|FreezeWindowInput $value Fact becoming part of the local publisher or one of its copies */
    private function retainFact(FreezeIntent|FreezeWindowInput $value): void
    {
        if ($value instanceof FreezeIntent) {
            $this->retainIntent($value);
        } elseif ($this->deferRelease !== null) {
            $value->deferRelease($this->deferRelease);
        }
    }

    /** @param FreezeIntent $intent Decision becoming part of the local publisher or one of its copies */
    private function retainIntent(FreezeIntent $intent): void
    {
        if ($this->deferRelease === null) {
            return;
        }
        FreezePayloadRetirement::bind($intent->releases, $this->deferRelease);
        $this->retainRoster($intent->target?->roster);
        $intent->target?->deferWindowRelease($this->deferRelease);
    }

    /**
     * @internal Also receives the remaining cursor from a displaced freeze coordinator.
     * @param Generator<int, ?int> $release Storage to release on this topic's budget
     */
    public function queueRetirement(Generator $release): void
    {
        if ($this->deferRelease !== null) {
            $this->retirements->enqueue($release);
            if ($this->delivery === null) {
                $this->deliveryWork?->markReady();
            }
        }
    }

    /**
     * @param FreezeChange $change Current local fact
     * @param ?Closure(int): void $begin Records the version before any recipient can take a position
     * @return PeerTopicChangeDTO Version assigned to the fact
     * @throws PeerTransportException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    private function publish(FreezeChange $change, ?Closure $begin = null): PeerTopicChangeDTO
    {
        try {
            return $this->publisher->change($change, $begin);
        } catch (RandomException|PeerTransportException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new PeerTransportException('Could not publish freeze: ' . $failure->getMessage(), previous: $failure);
        }
    }
}
