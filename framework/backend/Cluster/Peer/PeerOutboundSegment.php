<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Core\Exception\InvalidArgumentException;

/** Process-private serialized FIFO span; no raw DTO or replicated state is retained. */
final class PeerOutboundSegment
{
    /** Bytes already copied from an ordinary staged line. */
    private int $offset = 0;

    /** Next piece of a prepared diagnostic line. */
    private int $frameIndex = 0;

    /** End of this reservation in admission order, shared by its ordered children. */
    public int $endPosition = 0;

    /**
     * @param string $bytes Serialized bytes not yet appended to the native buffer
     * @param int $remainingBytes Wire bytes still to materialize from this reservation
     * @param PeerWriteLane $lane Writer destination
     * @param bool $budgeted Whether pacing or existing upload grants cover this span outside the ordinary cap
     * @param ?PeerSessionRange $range Numbered positions to acquire as the socket makes room
     * @param ?ProtectedModeNodeReportWire $nodeReport Prepared pieces of one unnumbered diagnostic line
     * @param ?Closure(): bool $reportCurrent Source basis and link still own a report that has yet to start
     * @param int $sequence Position of a single eager numbered line, or zero for other segments
     */
    public function __construct(
        public string $bytes,
        public int $remainingBytes,
        public readonly PeerWriteLane $lane,
        public readonly bool $budgeted,
        public readonly ?PeerSessionRange $range = null,
        public readonly ?ProtectedModeNodeReportWire $nodeReport = null,
        public readonly ?Closure $reportCurrent = null,
        public readonly int $sequence = 0,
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
        if ($this->nodeReport !== null && $this->bytes === '') {
            $this->bytes = $this->nodeReport->piece($this->frameIndex++);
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
        return match (true) {
            $this->range !== null => !$this->range->needsFrame(),
            $this->nodeReport !== null => $this->frameIndex > 0 && $this->remainingBytes > 0,
            default => $this->offset > 0,
        };
    }

    /** @return ?int Next bounded diagnostic piece, or null for another line type */
    public function nextReportBytes(): ?int
    {
        if ($this->nodeReport === null) {
            return null;
        }
        return $this->bytes === '' ? strlen($this->nodeReport->piece($this->frameIndex)) : strlen($this->bytes) - $this->offset;
    }
}
