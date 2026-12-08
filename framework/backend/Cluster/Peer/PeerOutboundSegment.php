<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Core\Exception\InvalidArgumentException;

/** Process-private serialized FIFO span; no raw DTO or replicated state is retained. */
final class PeerOutboundSegment
{
    /** Bytes already copied from an ordinary staged line. */
    private int $offset = 0;
    private int $frameIndex = 0;

    /** End of this reservation in admission order, shared by its ordered children. */
    public int $endPosition = 0;

    /**
     * @param string $bytes Serialized bytes not yet appended to the native buffer
     * @param int $remainingBytes Wire bytes still to materialize from this reservation
     * @param ?PeerWriteLane $lane Writer destination, or null for a mixed turn that carries a destination per line
     * @param bool $budgeted Whether pacing or existing upload grants cover this span outside the ordinary cap
     * @param ?PeerSessionRange $range Numbered positions to acquire as the socket makes room
     * @param ?PeerPayloadSnapshot $prefix Prepared lines on a transport without session numbering
     * @param ?PeerMixedTurn $turn Interleaved segments to materialize when this reservation reaches the head
     */
    public function __construct(
        public string $bytes,
        public int $remainingBytes,
        public readonly ?PeerWriteLane $lane,
        public readonly bool $budgeted,
        public readonly ?PeerSessionRange $range = null,
        public readonly ?PeerPayloadSnapshot $prefix = null,
        public readonly ?PeerMixedTurn $turn = null,
    ) {
    }

    /**
     * @param ?PeerSession $session Current session for a numbered range
     * @param int $room Remaining native buffer space
     * @return string Next bytes of a single frame
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     */
    public function takeBytes(?PeerSession $session, int $room): string
    {
        if ($this->range !== null) {
            return $this->range->takeBytes($session, $room);
        }
        if ($this->prefix !== null && $this->bytes === '') {
            $this->bytes = $this->prefix->payload($this->frameIndex++) . "\n";
        }
        $bytes = substr($this->bytes, $this->offset, $room);
        $this->offset += strlen($bytes);
        if ($this->offset === strlen($this->bytes)) {
            $this->bytes = '';
            $this->offset = 0;
        }
        return $bytes;
    }

    /** @return bool Whether the next native portion must continue this frame before another lane can write */
    public function isPartialFrame(): bool
    {
        return $this->range !== null ? !$this->range->needsFrame() : $this->offset > 0;
    }
}
