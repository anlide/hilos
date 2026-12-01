<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;

/** Process-private serialized FIFO span; no raw DTO or replicated state is retained. */
final class PeerOutboundSegment
{
    /** Bytes already copied from an ordinary staged line. */
    public int $offset = 0;
    public int $frameIndex = 0;

    /**
     * @param string $bytes Serialized bytes not yet appended to the native buffer
     * @param int $endPosition Absolute FIFO end, including bytes still staged
     * @param bool $budgeted Whether pacing or existing upload grants cover this span outside the ordinary cap
     * @param ?PeerSessionRange $range Numbered positions to acquire as the socket makes room
     * @param ?PeerPayloadSnapshot $prefix Prepared lines on a transport without session numbering
     * @param ?PeerMixedTurn $turn Interleaved segments to materialize when this reservation reaches the head
     */
    public function __construct(
        public string $bytes,
        public readonly int $endPosition,
        public readonly bool $budgeted,
        public readonly ?PeerSessionRange $range = null,
        public readonly ?PeerPayloadSnapshot $prefix = null,
        public readonly ?PeerMixedTurn $turn = null,
    ) {
    }
}
