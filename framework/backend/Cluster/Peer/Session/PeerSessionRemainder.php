<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Countable;
use Hilos\Cluster\Peer\PeerCleanup;

/** Single-owner read cursor over the frozen unacknowledged suffix. Its original count survives consumption. */
final class PeerSessionRemainder implements Countable
{
    private int $next;

    /**
     * @param int $acknowledged Last acknowledged position at end
     * @param int $writtenThrough Highest handoff to any writer
     * @param int $lastSequence Last accepted or refused position
     * @param ?PeerPayloadSpan $span Exact original payloads after the receipt
     * @param PeerCleanup $owner Release queue that outlives the socket
     */
    public function __construct(
        public readonly int $acknowledged,
        public readonly int $writtenThrough,
        public readonly int $lastSequence,
        private ?PeerPayloadSpan $span,
        private readonly PeerCleanup $owner,
    ) {
        $this->next = $acknowledged + 1;
    }

    /** @return int Original number of outstanding frames */
    public function count(): int
    {
        return $this->lastSequence - $this->acknowledged;
    }

    /**
     * @param int $limit Maximum requested positions
     * @return list<PeerSessionLeftover> Next portion in order, empty at the end
     */
    public function take(int $limit = PeerPayloadSpan::BLOCK_FRAMES): array
    {
        $frames = min(max(0, $limit), PeerPayloadSpan::BLOCK_FRAMES, $this->span?->frames ?? 0);
        $items = [];
        for ($index = 0; $index < $frames; ++$index) {
            $items[] = new PeerSessionLeftover($this->next, $this->span->payload($index), $this->next <= $this->writtenThrough);
            ++$this->next;
        }
        if ($frames > 0) {
            [, $this->span] = $this->span->split($frames);
        }
        return $items;
    }

    /**
     * @param PeerSessionEnd $end Identity of this frozen session
     * @param ?string $leaderId Leader known when this generation ended
     * @return PeerOutcomeCursor Independent type cursor, with the payload bytes surrendered to cleanup
     */
    public function releaseOutcomes(PeerSessionEnd $end, ?string $leaderId = null): PeerOutcomeCursor
    {
        $cursor = new PeerOutcomeCursor($end, $this->next, $this->writtenThrough, $this->span?->frameIndex, $leaderId);
        $this->discard();
        return $cursor;
    }

    /** Give the unread suffix back to its release owner. */
    public function discard(): void
    {
        $this->owner->retire($this->span);
        $this->span = null;
    }

    /** A reader that retained only the count also gives up its blocks in portions. */
    public function __destruct()
    {
        $this->discard();
    }
}
