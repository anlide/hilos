<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Utils\Logger;
use SplPriorityQueue;
use SplQueue;
use Throwable;

/** Both directions of one placement topic on an exact node session. */
final class PeerPlacementTopicSession
{
    /** Retiring covers still take up a slot and count toward the wire-size window. */
    public const int MAX_HOSTED_COVERS = 4;
    public const int HOSTED_COVER_WINDOW_BYTES = 1024 * 1024;

    private const int DEPENDENT_TURNS_PER_PASS = 32;

    private readonly PeerTopicCopy $copy;
    private ?ReadyWork $ready = null;
    private bool $closed = false;
    private bool $subscribed = false;
    private bool $waitingForSnapshotBarrier = false;
    private bool $preparingSnapshot = false;
    private ?int $freshSinceVersion = null;

    private int $retainedCoverCount = 0;
    private int $retainedCoverBytes = 0;
    private ?PeerLink $snapshotReader = null;
    private int $waitingCoverBytes = 0;
    /** @var ?array{int, Closure(): void} Ready held snapshot awaiting cover capacity */
    private ?array $waitingCoverDispatch = null;

    private int $positionedVersion = 0;
    private int $subscriptionVersion = 0;
    private ?int $snapshotPosition = null;
    private int $lastSnapshot = 0;
    private int $positionedSnapshot = 0;
    private ?int $sendingSnapshot = null;
    private ?int $sendingSnapshotVersion = null;
    private ?int $owedSnapshot = null;
    private PeerTopicSnapshotDTO|PeerTopicChangeDTO|null $sending = null;
    private bool $snapshotOwed = false;
    private bool $sendReady = false;
    private bool $sendWarned = false;

    /** @var array<string, PeerPlacedAgentEntry> Addresses the recipient can know from its numbered prefix */
    private array $knownAgents = [];

    /** @var array<string, PeerPlacedAgentEntry> Immutable address index of the snapshot currently taking its turn */
    private array $snapshotAgents = [];

    /** @var array<string, PeerPlacedAgentEntry> Address index of the last unpositioned snapshot */
    private array $refusedSnapshotAgents = [];

    /** @var array<string, array<string, HostedAgentFailure>> Failed orders known from the numbered prefix */
    private array $knownFailures = [];

    /** @var array<string, array<string, HostedAgentFailure>> Failed orders in the snapshot taking its turn */
    private array $snapshotFailures = [];

    /** @var array<string, array<string, HostedAgentFailure>> Failed orders in the last unpositioned snapshot */
    private array $refusedSnapshotFailures = [];

    /** @var array<string, int> Addresses skipped or refused before a position */
    private array $owedKeys = [];

    /** @var array<string, int> Addresses covered when the pending turn takes its position */
    private array $sendingKeys = [];

    /** @var SplQueue<array{PeerTopicChangeDTO, string, array<string, int>}> Consecutive changes waiting for a healthy predecessor */
    private SplQueue $pendingChanges;

    /** @var array<string, int> Latest queued change for each address */
    private array $pendingKeys = [];

    private bool $resyncReady = false;
    private bool $resyncOutstanding = false;
    private bool $resyncWarned = false;

    /**
     * @var SplPriorityQueue<array{int, int, int}, array{Closure(): void, list<string>, int, ?Closure(): void}>
     *      Turns ordered by required version and then arrival
     */
    private SplPriorityQueue $dependents;
    private int $lastDependent = 0;

    /** @var array<string, array{int, int, int}> Required version, snapshot and ordinal of the last parked turn for each address */
    private array $dependentThrough = [];

    /** @var ?array{int, int, int} Required version, snapshot and ordinal of the last placement turn parked by this topic */
    private ?array $dependentPlacement = null;

    /**
     * @param PeerPlacementTopic $topic Local binding for the named topic
     * @param PeerNodeSession $held Exact peer owning both directions
     * @param Closure(
     *     PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO|PeerTopicResyncDTO, string, list<string>,
     *     Closure(PeerSession, int): void
     * ): PeerSendAdmission $admit Admits at the actual turn, reporting the acquired position separately
     * @param Closure(Closure(): bool): void $discard Releases discarded control turns in bounded portions
     */
    public function __construct(
        private readonly PeerPlacementTopic $topic,
        private readonly PeerNodeSession $held,
        private readonly Closure $admit,
        private readonly Closure $discard,
    ) {
        $this->copy = new PeerTopicCopy($topic->name, $held->nodeId, recoverySession: $held);
        $this->pendingChanges = new SplQueue();
        $this->dependents = new SplPriorityQueue();
    }

    /** @param ?EventLoop $loop Loop serving the exact session, absent during detach */
    public function bind(?EventLoop $loop): void
    {
        $this->ready?->close();
        $this->ready = $loop?->createReadyWork($this->advance(...));
        $this->wake();
    }

    /**
     * @throws PeerTransportException When the initial picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function subscribe(): void
    {
        if (!$this->subscribed && !$this->closed) {
            if ($this->topic->name === PeerTopicName::HostedAgents) {
                $this->owedSnapshot ??= ++$this->lastSnapshot;
            }
            $this->afterSnapshotBarrier(function (): void {
                $this->subscribed = true;
                $this->topic->subscribe($this->held);
            });
        }
    }

    /** @param Closure(): void $send Releases a full snapshot on this exact session */
    private function afterSnapshotBarrier(Closure $send): void
    {
        if ($this->waitingForSnapshotBarrier) {
            return;
        }
        $this->waitingForSnapshotBarrier = true;
        $this->topic->afterSnapshotBarrier($this->held, function () use ($send): void {
            $this->waitingForSnapshotBarrier = false;
            if (!$this->closed) {
                $send();
            }
        });
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Publisher's next offer
     * @param string $json Shared encoding of the offer
     * @param list<string> $keys Agent addresses fenced by the offer
     * @throws PeerTransportException When the author's snapshot belongs to another topic
     */
    public function offer(PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json, array $keys): void
    {
        if ($this->closed || $frame->version <= $this->positionedVersion) {
            return;
        }
        if ($frame instanceof PeerTopicSnapshotDTO) {
            $this->subscriptionVersion = $frame->version;
            $this->sendSnapshot($frame, $json);
            return;
        }
        $versions = array_fill_keys($keys, $frame->version);
        if ($this->sending !== null && $frame->version <= $this->sending->version) {
            $this->sendingKeys += $versions;
            return;
        }
        $hasPending = !$this->pendingChanges->isEmpty();
        $preceding = $hasPending ? $this->pendingChanges->top()[0]->version : ($this->sending?->version ?? $this->positionedVersion);
        if ($this->snapshotOwed || $this->preparingSnapshot || $this->sending instanceof PeerTopicSnapshotDTO
            || $frame->version !== $preceding + 1) {
            $this->owedKeys = $versions + $this->owedKeys;
            if (!$this->snapshotOwed && $this->sending === null && !$this->preparingSnapshot) {
                $this->sendReady = true;
            }
            $this->oweSnapshot();
            $this->wake();
            return;
        }
        if ($this->sending !== null || $hasPending) {
            $this->pendingChanges->enqueue([$frame, $json, $versions]);
            foreach ($versions as $key => $version) {
                $this->pendingKeys[$key] = $version;
            }
            return;
        }
        $this->send($frame, $json, $versions);
    }

    /** A queued snapshot can already answer this request. A failed one waits for the next progress event. */
    public function requestSnapshot(): void
    {
        if ($this->closed || !$this->subscribed || $this->preparingSnapshot || $this->snapshotOwed
            || $this->sending instanceof PeerTopicSnapshotDTO
            || ($this->snapshotPosition !== null && $this->snapshotPosition > $this->held->session->counters()->acknowledged)) {
            return;
        }
        $this->oweSnapshot();
        $this->sendReady = $this->sending === null;
        $this->wake();
    }

    /**
     * @param int $version Complete version at the next receive position
     * @return bool Whether that version is usable and would retain exact Stop coverage
     */
    public function needsStopCover(int $version): bool
    {
        return !$this->closed && $this->copy->acceptsRecoverySnapshot($this->held, $version)
            && ($this->topic->needsStopCover?->__invoke($this->held) ?? false);
    }

    /**
     * @param int $bytes Wire bytes of the incoming snapshot
     * @return bool Whether the exact session can retain another cover, including one large snapshot on its own
     */
    public function hasStopCoverCapacity(int $bytes): bool
    {
        return $this->retainedCoverCount === 0 || ($this->retainedCoverCount < self::MAX_HOSTED_COVERS
            && $bytes <= self::HOSTED_COVER_WINDOW_BYTES - $this->retainedCoverBytes);
    }

    /**
     * @param int $bytes Wire bytes of the admitted hosted snapshot
     * @param Closure(): void $wake Makes this exact receive head runnable again
     * @return bool Whether the snapshot must wait for cover capacity
     */
    public function awaitStopCoverCapacity(int $bytes, Closure $wake): bool
    {
        if ($this->hasStopCoverCapacity($bytes)) {
            return false;
        }
        $this->waitingCoverDispatch = [$bytes, $wake];
        return true;
    }

    /**
     * @param PeerLink $reader Current writer's reader parked before the next receive position
     * @param int $bytes Wire bytes waiting for capacity
     */
    public function holdSnapshotReader(PeerLink $reader, int $bytes): void
    {
        $this->snapshotReader = $reader;
        $this->waitingCoverBytes = $bytes;
    }

    /**
     * @param PeerLink $reader Physical reader about to probe the transport
     * @return bool Whether this reader must wait for cover capacity
     */
    public function holdsSnapshotReader(PeerLink $reader): bool
    {
        return $this->snapshotReader === $reader;
    }

    /** @param PeerLink $reader Link going away or losing its writer position */
    public function forgetSnapshotReader(PeerLink $reader): void
    {
        if ($this->snapshotReader === $reader) {
            $this->snapshotReader = null;
            $this->waitingCoverBytes = 0;
        }
    }

    /**
     * @param int $bytes Wire size of the cover, zero for pictures supplied without a wire reader
     * @return HostedAgentsCover Projection to populate during picture decoding
     */
    public function prepareStopCover(int $bytes): HostedAgentsCover
    {
        return new HostedAgentsCover($bytes, $this->discard);
    }

    /**
     * @param HostedAgentsPicture $picture Accepted version that an open Stop must check
     * @return HostedAgentsCover Accepted cover counted until its physical retirement
     */
    public function retainStopCover(HostedAgentsPicture $picture): HostedAgentsCover
    {
        $cover = $picture->takeStopCover($this->prepareStopCover(0));
        ++$this->retainedCoverCount;
        $this->retainedCoverBytes += $cover->bytes;
        $bytes = $cover->bytes;
        $cover->retain(fn () => $this->releaseStopCover($bytes));
        return $cover;
    }

    /** @param int $bytes Wire charge of the cover just physically released */
    private function releaseStopCover(int $bytes): void
    {
        --$this->retainedCoverCount;
        $this->retainedCoverBytes -= $bytes;
        $dispatch = $this->waitingCoverDispatch;
        if ($dispatch !== null && $this->hasStopCoverCapacity($dispatch[0])) {
            $this->waitingCoverDispatch = null;
            $dispatch[1]();
        }
        $reader = $this->snapshotReader;
        if ($reader !== null && $this->hasStopCoverCapacity($this->waitingCoverBytes)) {
            $this->forgetSnapshotReader($reader);
            if (!$this->closed && $this->held->writer() === $reader && $this->held->session->endReason() === null) {
                $reader->resumeHostedSnapshot();
            }
        }
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Numbered fact from the exact session
     * @throws PeerTransportException When the frame does not belong to this copy
     */
    public function receive(PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        if ($this->closed) {
            return;
        }
        $wasFresh = $this->copy->fresh;
        $previousVersion = $this->copy->version;
        $previousPicture = $wasFresh || $frame instanceof PeerTopicSnapshotDTO ? $this->copy->picture : null;
        $change = null;
        if ($frame instanceof PeerTopicSnapshotDTO) {
            $this->copy->applySnapshot($this->held, $frame);
        } else {
            $change = $this->copy->applyChange($this->held, $frame);
        }

        if ($this->copy->fresh) {
            $this->resyncReady = $this->resyncOutstanding = $this->resyncWarned = false;
            if (!$wasFresh) {
                $this->freshSinceVersion = $this->copy->version;
            }
            if (!$wasFresh || $previousVersion !== $this->copy->version) {
                ($this->topic->observe)($this->held, $this->copy->picture, $this->copy->version, $change, $previousPicture);
            }
            return;
        }
        $this->queueResync($wasFresh);
    }

    /**
     * Resumes the normal snapshot request after a local probe skipped a numbered publication.
     *
     * @param int $version Highest version skipped by the probe
     * @param bool $snapshotMissed Whether a skipped snapshot may have answered the outstanding request
     */
    public function recoverMissedPublication(int $version, bool $snapshotMissed): void
    {
        if ($this->closed || $this->held->session->endReason() !== null) {
            return;
        }
        $wasFresh = $this->copy->fresh;
        $this->copy->noteMissingVersion($version);
        if ($snapshotMissed) {
            $this->resyncOutstanding = false;
        }
        $this->resyncWarned = false;
        $this->queueResync($wasFresh && !$this->copy->fresh);
    }

    /** @param bool $withdrewCopy Whether readers must hear that the previously fresh copy is stale */
    private function queueResync(bool $withdrewCopy): void
    {
        if (!$this->resyncOutstanding && !$this->resyncWarned && $this->copy->needsResync()) {
            $this->resyncReady = true;
            $this->wake();
        }
        if ($withdrewCopy) {
            ($this->topic->observe)($this->held, null, $this->copy->version);
        }
    }

    /** @return ?PeerTopicPicture Complete usable picture, including an explicitly empty one */
    public function freshPicture(): ?PeerTopicPicture
    {
        return $this->copy->isFreshFor($this->held) ? $this->copy->picture : null;
    }

    /** @return ?HostedAgentsPicture Last picture applied on this exact session, including across a version gap */
    public function lastAppliedHostedPicture(): ?HostedAgentsPicture
    {
        return !$this->closed && $this->held->session->endReason() === null && $this->copy->picture instanceof HostedAgentsPicture
            ? $this->copy->picture : null;
    }

    /** @return ?int First version of the current uninterrupted usable copy */
    public function freshSinceVersion(): ?int
    {
        return $this->copy->isFreshFor($this->held) ? $this->freshSinceVersion : null;
    }

    /**
     * Address evidence from the exact live session can prevent host exclusion during repair.
     *
     * @param string $agentId Address whose hosting or failure was reported
     * @return bool Whether this session reports the address in a picture or an uncovered change
     */
    public function hasObservedHostedAddress(string $agentId): bool
    {
        return !$this->closed && $this->held->session->endReason() === null && $this->copy->hasObservedHostedAddress($agentId);
    }

    /** @return int Version of the last accepted copy, including across a temporary gap */
    public function copyVersion(): int
    {
        return $this->copy->version;
    }

    /** Cues one new attempt after a receipt, physical dequeue or writer change. */
    public function progress(): void
    {
        if ($this->closed) {
            return;
        }
        $this->sendReady = $this->sending === null && !$this->preparingSnapshot
            && ($this->snapshotOwed || !$this->pendingChanges->isEmpty());
        $this->resyncReady = !$this->resyncOutstanding && $this->copy->needsResync();
        $this->wake();
    }

    /**
     * @param string $key Agent address used by a following frame
     * @return bool Whether the address has unnumbered facts or earlier dependent turns
     */
    public function holdsAgent(string $key): bool
    {
        return isset($this->dependentThrough[$key]) || $this->requiredVersion($key) > $this->positionedVersion
            || $this->requiredSnapshot($key) > $this->positionedSnapshot;
    }

    /**
     * @param list<string> $keys Addresses named by the following control frame
     * @return array{int, int} Required fact version and local snapshot turn at the time of this offer
     */
    public function requiredPositionFor(array $keys): array
    {
        $version = $snapshot = 0;
        foreach ($keys as $key) {
            $version = max($version, $this->requiredVersion($key));
            $snapshot = max($snapshot, $this->requiredSnapshot($key));
        }
        if ($snapshot > 0) {
            // A repair covers the version it took and any publication already awaiting its next attempt.
            // Sorting turns by that floor keeps a later fact for another address from delaying a ready repair.
            $snapshotVersion = $snapshot === $this->sendingSnapshot ? $this->sendingSnapshotVersion : null;
            $version = max($version, $snapshotVersion ?? $this->topic->currentVersion());
        }
        return [$version, $snapshot];
    }

    /**
     * Parks dependent control until its earlier hosted facts take numbered positions.
     *
     * @param list<string> $keys Addresses named by the following frame
     * @param array{int, int} $position Fact version and snapshot turn owed before this frame was offered
     * @param Closure(): void $write Completes the control turn at release
     * @param bool $placement Whether the frame joins the shared placement order
     * @param ?Closure(): void $unwritten Reports an application frame whose session ended before numbering
     * @throws Throwable When an immediately runnable turn fails
     */
    public function writeAfterPublication(
        array $keys, array $position, Closure $write, bool $placement, ?Closure $unwritten = null,
    ): void
    {
        if ($this->closed) {
            return;
        }
        [$through, $snapshot] = $position;
        $predecessor = $placement && $this->dependentPlacement !== null;
        if ($predecessor) {
            $through = max($through, $this->dependentPlacement[0]);
            $snapshot = max($snapshot, $this->dependentPlacement[1]);
        }
        foreach ($keys as $key) {
            $preceding = $this->dependentThrough[$key] ?? null;
            $predecessor = $predecessor || $preceding !== null;
            $through = max($through, $preceding[0] ?? 0);
            $snapshot = max($snapshot, $preceding[1] ?? 0);
        }
        $ordinal = ++$this->lastDependent;
        foreach ($keys as $key) {
            $this->dependentThrough[$key] = [$through, $snapshot, $ordinal];
        }
        if ($placement) {
            $this->dependentPlacement = [$through, $snapshot, $ordinal];
        }
        if (!$predecessor && $through <= $this->positionedVersion && $snapshot <= $this->positionedSnapshot) {
            $this->releaseDependent($write, $keys, $ordinal);
            return;
        }
        $this->dependents->insert([$write, $keys, $ordinal, $unwritten], [-$through, -$snapshot, -$ordinal]);
        $this->wake();
    }

    /**
     * @param Closure(): void $write The exact admission owning these keys until it returns
     * @param list<string> $keys Addresses held by the admission
     * @param int $ordinal The identity of this offer, including while its callback runs
     * @throws Throwable When the admission fails
     */
    private function releaseDependent(Closure $write, array $keys, int $ordinal): void
    {
        try {
            $write();
        } finally {
            foreach ($keys as $key) {
                if (($this->dependentThrough[$key][2] ?? null) === $ordinal) {
                    unset($this->dependentThrough[$key]);
                }
            }
            if (($this->dependentPlacement[2] ?? null) === $ordinal) {
                $this->dependentPlacement = null;
            }
            $this->wake();
        }
    }

    /** Cancels both directions before reporting a fresh copy's withdrawal. */
    public function close(): void
    {
        $this->closed = true;
        $this->snapshotReader = null;
        $this->waitingCoverBytes = 0;
        $this->waitingCoverDispatch = null;
        $this->ready?->close();
        $this->ready = null;
        $this->topic->unsubscribe($this->held);
        $this->subscribed = false;
        $this->snapshotOwed = $this->sendReady = false;
        $this->resyncReady = $this->resyncOutstanding = false;
        $this->sending = null;
        $this->sendingSnapshot = $this->sendingSnapshotVersion = $this->owedSnapshot = null;
        $this->knownAgents = $this->snapshotAgents = $this->refusedSnapshotAgents = [];
        $this->knownFailures = $this->snapshotFailures = $this->refusedSnapshotFailures = [];
        $this->owedKeys = $this->sendingKeys = $this->dependentThrough = [];
        $this->dependentPlacement = null;
        $this->discardPendingChanges();
        $dependents = $this->dependents;
        $this->dependents = new SplPriorityQueue();
        if (!$dependents->isEmpty()) {
            $dependents->setExtractFlags(SplPriorityQueue::EXTR_DATA);
            ($this->discard)(static function () use ($dependents): bool {
                [, , , $unwritten] = $dependents->extract();
                $unwritten?->__invoke();
                return !$dependents->isEmpty();
            });
        }
        $hadObservation = $this->copy->fresh || ($this->topic->name === PeerTopicName::HostedAgents
            && $this->copy->version > 0 && $this->copy->needsResync());
        $this->copy->markStale($this->held);
        if ($hadObservation) {
            ($this->topic->observe)($this->held, null, $this->copy->version);
        }
    }

    /**
     * @param string $key Address a dependent frame names
     * @return int Latest publication that must acquire a position first
     */
    private function requiredVersion(string $key): int
    {
        if (!$this->subscribed) {
            return 0;
        }
        $version = $this->topic->pendingVersion($key);
        return max(
            $version > $this->subscriptionVersion ? $version : 0,
            $this->sendingKeys[$key] ?? 0,
            $this->owedKeys[$key] ?? 0,
            $this->pendingKeys[$key] ?? 0,
        );
    }

    /**
     * @param string $key Address a dependent frame names
     * @return int Local snapshot turn, including a repair of an already positioned topic version
     */
    private function requiredSnapshot(string $key): int
    {
        if ($this->topic->name !== PeerTopicName::HostedAgents) {
            return 0;
        }
        $known = isset($this->knownAgents[$key]) || isset($this->knownFailures[$key])
            || isset($this->refusedSnapshotAgents[$key]) || isset($this->refusedSnapshotFailures[$key]);
        $sending = isset($this->snapshotAgents[$key]) || isset($this->snapshotFailures[$key]) || isset($this->sendingKeys[$key]);
        if ($this->owedSnapshot !== null && ($known || $sending || isset($this->owedKeys[$key]) || isset($this->pendingKeys[$key])
            || $this->topic->mayCoverHostedAddress($key))) {
            return $this->owedSnapshot;
        }
        if ($this->sendingSnapshot === null) {
            return 0;
        }
        return $known || $sending || ($this->preparingSnapshot && $this->sendingSnapshotVersion === null
            && $this->topic->mayCoverHostedAddress($key)) ? $this->sendingSnapshot : 0;
    }

    /** Reserves the exact session's next snapshot before another caller can offer a control frame. */
    private function oweSnapshot(): void
    {
        $this->owedSnapshot ??= ++$this->lastSnapshot;
        $this->snapshotOwed = true;
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Attempt retained until it takes a numbered position
     * @param string $json Packed frame
     * @param array<string, int> $keys Address versions covered by this attempt
     */
    private function send(PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json, array $keys): void
    {
        if ($this->closed) {
            return;
        }
        $this->sendReady = false;
        $this->sending = $frame;
        $this->sendingKeys = $keys;
        // Capture the numbered prefix and the changes this turn covers before admission replaces the known picture.
        $additionalAgentKeys = $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof HostedAgentsPicture
            ? array_map('strval', array_keys($this->knownAgents + $this->knownFailures + $keys))
            : [];
        try {
            $admission = ($this->admit)(
                $this->held,
                $frame,
                $json,
                $additionalAgentKeys,
                function (PeerSession $session, int $position) use ($frame): void {
                    if ($this->closed || $session !== $this->held->session || $this->sending !== $frame) {
                        return;
                    }
                    if ($frame instanceof PeerTopicSnapshotDTO) {
                        $this->snapshotPosition = $position;
                        $this->positionedSnapshot = $this->sendingSnapshot;
                        $this->sendingSnapshot = $this->sendingSnapshotVersion = null;
                        $this->knownAgents = $this->snapshotAgents;
                        $this->snapshotAgents = $this->refusedSnapshotAgents = [];
                        $this->knownFailures = $this->snapshotFailures;
                        $this->snapshotFailures = $this->refusedSnapshotFailures = [];
                    } else {
                        $this->rememberPositionedChange($frame);
                    }
                    // Publisher visits can start before this point. Only numbering advances the live floor.
                    $this->positionedVersion = $frame->version;
                    $this->sending = null;
                    $this->sendingKeys = [];
                    $this->sendWarned = false;
                    $this->sendReady = $this->snapshotOwed || !$this->pendingChanges->isEmpty();
                    $this->wake();
                },
            );
        } finally {
            if (!$this->closed && $this->sending === $frame) {
                $this->sending = null;
                $this->owedKeys += $this->sendingKeys;
                $this->sendingKeys = [];
                if ($this->sendingSnapshot !== null) {
                    $this->owedSnapshot ??= $this->sendingSnapshot;
                    $this->sendingSnapshot = $this->sendingSnapshotVersion = null;
                    $this->refusedSnapshotAgents = $this->snapshotAgents;
                    $this->snapshotAgents = [];
                    $this->refusedSnapshotFailures = $this->snapshotFailures;
                    $this->snapshotFailures = [];
                }
                if (($admission ?? null) !== PeerSendAdmission::RetainedOnOverflow) {
                    $this->oweSnapshot();
                    $this->sendReady = false;
                    if (!$this->sendWarned) {
                        Logger::warning("Peer {$this->held->nodeId} is owed a {$this->topic->name->value} snapshot");
                        $this->sendWarned = true;
                    }
                }
            }
        }
    }

    /** @param PeerTopicChangeDTO $frame Fact just positioned in this recipient's numbered prefix */
    private function rememberPositionedChange(PeerTopicChangeDTO $frame): void
    {
        if (!$frame->change instanceof HostedAgentsChange) {
            return;
        }
        $value = $frame->change->value;
        $key = $frame->change->agentKey();
        if ($value instanceof PeerPlacedAgentEntry) {
            $this->knownAgents[$key] = $value;
        } elseif ($value instanceof HostedAgentRemoval) {
            if (isset($this->knownAgents[$key]) && $value->matches($this->knownAgents[$key])) {
                unset($this->knownAgents[$key]);
            }
        } elseif ($value instanceof HostedAgentFailure) {
            $this->knownFailures[$key][$value->key->orderKey()] = $value;
            if ($value->key->placementId->equals($this->knownAgents[$key]->placementId ?? null)) {
                unset($this->knownAgents[$key]);
            }
        } elseif ($value instanceof HostedAgentFailureKey) {
            unset($this->knownFailures[$key][$value->orderKey()]);
            if (($this->knownFailures[$key] ?? []) === []) {
                unset($this->knownFailures[$key]);
            }
        }
    }

    /** Queues one exact session and topic only while it has runnable work. */
    private function wake(): void
    {
        if (!$this->closed && ($this->sendReady || $this->resyncReady || $this->hasReadyDependent())) {
            $this->ready?->markReady();
        }
    }

    /** @return bool Whether the earliest eligible control turn has all its positions */
    private function hasReadyDependent(): bool
    {
        if ($this->dependents->isEmpty()) {
            return false;
        }
        $this->dependents->setExtractFlags(SplPriorityQueue::EXTR_PRIORITY);
        [$version, $snapshot] = $this->dependents->top();
        return -$version <= $this->positionedVersion && -$snapshot <= $this->positionedSnapshot;
    }

    /**
     * @throws PeerTransportException When the author supplies an invalid topic picture
     * @throws Throwable When a dependent transport turn fails
     */
    private function advance(): void
    {
        try {
            for ($left = self::DEPENDENT_TURNS_PER_PASS; !$this->closed && $left > 0 && $this->hasReadyDependent(); --$left) {
                $this->dependents->setExtractFlags(SplPriorityQueue::EXTR_DATA);
                [$write, $keys, $ordinal] = $this->dependents->extract();
                $this->releaseDependent($write, $keys, $ordinal);
            }
            if (!$this->closed && $this->sendReady) {
                if (!$this->snapshotOwed) {
                    $this->sendNextChange();
                } else {
                    $this->sendReady = false;
                    $this->afterSnapshotBarrier($this->sendSnapshot(...));
                }
            }
            if (!$this->closed && $this->resyncReady) {
                $this->resyncReady = false;
                $request = new PeerTopicResyncDTO($this->topic->name);
                $admission = ($this->admit)($this->held, $request, $request->toJson(), [], function (PeerSession $session): void {
                    if (!$this->closed && $session === $this->held->session && $this->copy->needsResync()) {
                        $this->resyncOutstanding = true;
                        $this->resyncReady = false;
                    }
                });
                if (!$this->closed && !$this->resyncOutstanding && $admission !== PeerSendAdmission::RetainedOnOverflow && !$this->resyncWarned) {
                    Logger::warning("Peer {$this->held->nodeId} is owed a {$this->topic->name->value} resync request");
                    $this->resyncWarned = true;
                }
            }
        } finally {
            $this->wake();
        }
    }

    /**
     * Takes a coherent version before allowing any reentrant publication to acquire a position.
     *
     * @param ?PeerTopicSnapshotDTO $frame First subscription's frame, or null to take the current picture
     * @param ?string $json First subscription's encoding, if already available
     * @throws PeerTransportException When the author's picture belongs to another topic
     */
    private function sendSnapshot(?PeerTopicSnapshotDTO $frame = null, ?string $json = null): void
    {
        $this->sendReady = $this->snapshotOwed = false;
        $this->sendingSnapshot = $this->owedSnapshot ?? ++$this->lastSnapshot;
        $this->owedSnapshot = null;
        $this->preparingSnapshot = true;
        $this->sendingKeys = $this->owedKeys + $this->pendingKeys;
        $this->owedKeys = [];
        $this->discardPendingChanges();
        try {
            if ($frame === null && $this->positionedSnapshot === 0) {
                $this->topic->captureBeforeFirstSnapshot();
            }
            $frame ??= $this->topic->snapshot();
            $this->sendingSnapshotVersion = $frame->version;
            // The snapshot binding can reenter admission while choosing its address index.
            $this->snapshotAgents = $frame->picture instanceof HostedAgentsPicture ? $frame->picture->entriesByOrderKey() : [];
            $this->snapshotFailures = $frame->picture instanceof HostedAgentsPicture ? $frame->picture->failuresByAddress() : [];
            $this->snapshotAgents = $this->topic->snapshotKeys($this->held, $frame);
            $json ??= $frame->toJson();
        } catch (Throwable $failure) {
            if (!$this->closed) {
                $this->owedKeys += $this->sendingKeys;
                $this->sendingKeys = [];
                $this->owedSnapshot ??= $this->sendingSnapshot;
                $this->sendingSnapshot = $this->sendingSnapshotVersion = null;
                $this->oweSnapshot();
            }
            throw $failure;
        } finally {
            $this->preparingSnapshot = false;
        }
        if (!$this->closed) {
            $this->send($frame, $json, $this->sendingKeys);
        }
    }


    /** Advances one healthy delta from the positioned floor before offering any later one. */
    private function sendNextChange(): void
    {
        [$frame, $json, $versions] = $this->pendingChanges->dequeue();
        foreach ($versions as $key => $version) {
            if ($this->pendingKeys[$key] === $version) {
                unset($this->pendingKeys[$key]);
            }
        }
        $this->send($frame, $json, $versions);
    }

    /** A repair covers the queued deltas as a picture, or the exact session relinquishes them. */
    private function discardPendingChanges(): void
    {
        $this->pendingKeys = [];
        if ($this->pendingChanges->isEmpty()) {
            return;
        }
        $changes = $this->pendingChanges;
        $this->pendingChanges = new SplQueue();
        ($this->discard)(static function () use ($changes): bool {
            $changes->dequeue();
            return !$changes->isEmpty();
        });
    }

}
