<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Closure;
use Throwable;
use Hilos\BaseDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerPayloadBlocks;
use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerSession;

/** Packed numbered prefix selected by placement. Unsent RT turns can release their blocks after the link closes. */
final class PeerPlacementPrefix
{
    private ?PeerPayloadSpan $root = null;
    private ?PeerPayloadBlocks $blocks = null;
    /** Bytes borrowed from an existing index until this version enters a session. */
    private int $indexedBytes = 0;
    public private(set) bool $valid = true;

    /**
     * @param PeerCleanup $cleanup Master's release queue
     * @param ?Closure(): ?self $prepare Current prefix at admission, or null when the turn is no longer authorized
     * @param ?Closure(): void $positionAssigned Told once the whole turn takes its session position
     */
    public function __construct(
        private readonly PeerCleanup $cleanup,
        private readonly ?Closure $prepare = null,
        public readonly ?Closure $positionAssigned = null,
    ) {
    }

    /** A branch shares the immutable prefix and takes its own copy of the unfinished builder. */
    public function __clone(): void
    {
        if ($this->blocks !== null) {
            $this->blocks = clone $this->blocks;
        }
    }

    /**
     * @param string $payload Packed authority announcement or Stop in placement order
     * @param string|PeerFrameReply $slot Packed type or compact reply of this numbered frame
     */
    public function append(string $payload, string|PeerFrameReply $slot): void
    {
        $this->cleanup->reuse(strlen($payload), PeerSession::RESEND_LIMIT_BYTES);
        $this->valid = $this->valid && $payload !== BaseDTO::JSON_ENCODING_FAILURE;
        $this->blocks ??= new PeerPayloadBlocks();
        $this->blocks->append($payload, $slot);
    }

    /**
     * @param PeerPayloadSpan $span Packed positions already indexed by their producer
     * @param bool $valid Whether every position packed successfully
     */
    public function appendSpan(PeerPayloadSpan $span, bool $valid): void
    {
        $this->indexedBytes += $span->bytes;
        $this->freezeBlocks();
        $this->root = PeerPayloadSpan::join($this->root, $span);
        $this->valid = $this->valid && $valid;
    }

    /** @return PeerPayloadSpan Borrowed packed version for the synchronous writer reservation */
    public function packed(): PeerPayloadSpan
    {
        $this->freezeBlocks();
        return $this->root ?? PeerPayloadSpan::block([], 0);
    }

    /** @return PeerPayloadSnapshot Immutable version owned until the reader releases it */
    public function span(): PeerPayloadSnapshot
    {
        return new PeerPayloadSnapshot($this->packed(), $this->cleanup, $this->indexedBytes);
    }

    /**
     * @param string $query Packed main query, validated before the turn can take session positions
     * @param string|PeerFrameReply $slot Packed type or compact reply of the main query
     * @return self Numbered prefix and query
     */
    public function withQuery(string $query, string|PeerFrameReply $slot): self
    {
        if ($this->prepare !== null) {
            $prepare = $this->prepare;
            return new self($this->cleanup, static function () use ($prepare, $query, $slot): ?self {
                $prefix = $prepare();
                return $prefix?->valid ? $prefix->withQuery($query, $slot) : null;
            });
        }
        $this->cleanup->reuse(strlen($query), PeerSession::RESEND_LIMIT_BYTES);
        $turn = new self($this->cleanup);
        $this->freezeBlocks();
        $turn->root = PeerPayloadSpan::join($this->root, PeerPayloadSpan::single($query, $slot));
        $turn->indexedBytes = $this->indexedBytes;
        return $turn;
    }

    /** @return ?self Numbered turn ready for the session, or null when withdrawn */
    public function forAdmission(): ?self
    {
        return $this->prepare === null ? $this : ($this->prepare)();
    }

    /**
     * @param PeerSession $session Logical writer taking ownership of this numbered turn
     * @param ?Closure(int, int, int, ?int): void $reserve Writer reserving mixed lines at admission
     * @return PeerSendAdmission Disposition of the final numbered frame
     * @throws InvalidArgumentException When a retained position cannot form its envelope
     * @throws LogicException When the session has ended
     */
    public function sendTo(PeerSession $session, ?Closure $reserve = null): PeerSendAdmission
    {
        $this->freezeBlocks();
        $span = $this->root;
        $indexedBytes = $this->indexedBytes;
        $this->root = null;
        $this->indexedBytes = 0;
        if ($span !== null) {
            try {
                return $session->sendSpan($span, $reserve, $this->cleanup, $indexedBytes);
            } catch (Throwable $failure) {
                $this->cleanup->retire($span);
                throw $failure;
            }
        }
        return PeerSendAdmission::Accepted;
    }

    /** @return PeerPayloadSnapshot Complete version transferred to the next reader */
    public function takeSpan(): PeerPayloadSnapshot
    {
        $span = $this->span();
        $this->root = null;
        $this->indexedBytes = 0;
        return $span;
    }

    /** Join the directory of newly packed blocks to the existing prefix. */
    private function freezeBlocks(): void
    {
        if ($this->blocks !== null) {
            $this->root = PeerPayloadSpan::join($this->root, $this->blocks->freeze());
            $this->blocks = null;
        }
    }

    /** An unavailable route or an abandoned turn still leaves its blocks with a live release owner. */
    public function __destruct()
    {
        $this->freezeBlocks();
        $this->cleanup->retire($this->root);
    }
}
