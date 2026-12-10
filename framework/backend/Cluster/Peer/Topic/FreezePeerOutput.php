<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use JsonException;
use SplQueue;
use Throwable;

/** One session's ordered freeze publications, with only one authorizable part prepared ahead. */
final class FreezePeerOutput
{
    /** Envelope keys, sequence-independent version and part integers, and JSON punctuation. */
    private const int PART_OVERHEAD_BYTES = 128;

    /** @var SplQueue<array{PeerTopicSnapshotDTO|PeerTopicChangeDTO, FreezePublicationEncoding, FreezePeerTurn}> Ordered pinned versions */
    private readonly SplQueue $pending;

    private ?FreezeJsonWriter $writer = null;
    private int $partBytes = 0;
    private ?string $raw = null;
    private ?PeerFreezePartDTO $part = null;
    private ?string $packed = null;
    private int $partIndex = 0;
    private bool $awaitingCapacity = false;
    private bool $retired = false;
    public private(set) int $positionedVersion = 0;

    public bool $queued = false;

    /**
     * @param PeerNodeSession $session Exact destination of every version
     * @param Closure(): void $wake Makes this cursor runnable
     */
    public function __construct(public readonly PeerNodeSession $session, private readonly Closure $wake)
    {
        $this->pending = new SplQueue();
    }

    /**
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $publication Snapshot or consecutive change
     * @param FreezePublicationEncoding $shared Shared encoding when the publication fits in one part
     * @param Closure(PeerNodeSession, FreezePeerTurn): void $reserve Holds this publication's place before any part is prepared
     * @throws Throwable When synchronous unbound output fails
     */
    public function enqueue(
        PeerTopicSnapshotDTO|PeerTopicChangeDTO $publication, FreezePublicationEncoding $shared, Closure $reserve,
    ): void {
        $turn = new FreezePeerTurn($this->wake);
        $this->pending->enqueue([$publication, $shared, $turn]);
        $reserve($this->session, $turn);
    }

    /** @return bool Whether the next step can advance without an ACK or RT turn */
    public function isRunnable(): bool
    {
        return !$this->retired && !$this->pending->isEmpty() && !$this->awaitingCapacity
            && $this->pending->bottom()[2]->isOpen();
    }

    /** @return Generator<int, int> One detached logical publication per step */
    public function retire(): Generator
    {
        $this->retired = true;
        if (!$this->pending->isEmpty()) {
            $this->pending->bottom()[2]->close();
        }

        return $this->retirePending();
    }

    /** @return Generator<int, int> Visits the now abandoned part and logical publications in order */
    private function retirePending(): Generator
    {
        if ($this->raw !== null || $this->part !== null) {
            $bytes = $this->part?->decodedLength() ?? strlen($this->raw);
            yield from FreezePayloadRetirement::portions($bytes);
        }
        $this->writer?->cancel();
        $this->writer = null;
        $this->part = null;
        $this->packed = null;
        $this->raw = null;
        while (!$this->pending->isEmpty()) {
            yield 0;
            $this->pending->dequeue()[2]->close();
        }
    }

    /**
     * @param RtWorkBudget $budget Shared allowance for this dispatch
     * @param Closure(PeerNodeSession, FreezePeerTurn, bool): void $release Releases the completed turn and, on a snapshot, the handshake
     * @param Closure(PeerNodeSession, PeerFreezePartDTO, string, PeerTopicSnapshotDTO|PeerTopicChangeDTO): PeerSendAdmission $write
     *        Numbers the part in its open RT turn
     * @throws PeerTransportException When the next part cannot fit in an empty session or cannot be admitted
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws JsonException When a publication cannot be encoded
     * @throws Throwable When a transport callback fails
     */
    public function advance(RtWorkBudget $budget, Closure $release, Closure $write): void
    {
        [$publication, $shared, $turn] = $this->pending->bottom();
        if ($this->partBytes === 0) {
            if ($budget->takeExact() === null) {
                return;
            }
            $window = $this->session->session->resendWindowBytes() - self::PART_OVERHEAD_BYTES;
            // Each three raw bytes require four base64 characters. A slash can be escaped in the envelope.
            $bytes = min(PeerFreezePartDTO::MAX_PART_BYTES, intdiv($window, 8) * 3);
            if ($bytes < 1) {
                throw new PeerTransportException('Peer resend window cannot carry a freeze part');
            }
            $this->partBytes = $bytes;

            return;
        }
        if ($this->packed === null && $this->partBytes === PeerFreezePartDTO::MAX_PART_BYTES && !$shared->needsOwnCursor) {
            if ($shared->packed === null) {
                $shared->advance($budget);
                return;
            }
            if ($budget->takeExact() === null) {
                return;
            }
            $this->part = $shared->part;
            $this->packed = $shared->packed;
            return;
        }
        if ($this->packed === null && $this->raw === null) {
            $value = $publication instanceof PeerTopicSnapshotDTO ? $publication->picture : $publication->change;
            $this->writer ??= new FreezeJsonWriter($value, $this->partBytes);
            $this->raw = $this->writer->advance($budget);
            return;
        }
        if ($this->packed === null) {
            if ($budget->takeExact(strlen($this->raw)) === null) {
                return;
            }
            $this->part = new PeerFreezePartDTO(
                $publication->version,
                $publication instanceof PeerTopicSnapshotDTO ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE,
                $this->partIndex,
                $this->writer->isFinished(),
                base64_encode($this->raw),
            );
            $this->packed = $this->part->toJson();

            return;
        }
        $peer = $this->session->session;
        $needed = strlen($this->packed);
        if (!$peer->canAdmitFreezePart($needed)) {
            if ($budget->takeExact() === null) {
                return;
            }
            $this->awaitingCapacity = true;
            $peer->waitForFreezeCapacity($needed, $this->capacityOpened(...));

            return;
        }
        if ($budget->takeExact($this->part->decodedLength()) === null) {
            return;
        }
        $last = $this->part->last;
        if ($write($this->session, $this->part, $this->packed, $publication) !== PeerSendAdmission::Accepted) {
            throw new PeerTransportException('Could not number freeze part into its exact session');
        }
        if ($this->retired) {
            return;
        }
        $this->raw = null;
        $this->packed = null;
        $this->part = null;
        if ($last) {
            $this->writer?->cancel();
            $this->writer = null;
            $this->pending->dequeue();
            $this->partIndex = 0;
            $this->partBytes = 0;
            $this->positionedVersion = $publication->version;
            $turn->close();
            $release($this->session, $turn, $publication instanceof PeerTopicSnapshotDTO);
        } else {
            ++$this->partIndex;
        }
    }

    /** The resend window released enough bytes for the one retained part. */
    private function capacityOpened(): void
    {
        $this->awaitingCapacity = false;
        ($this->wake)();
    }
}
