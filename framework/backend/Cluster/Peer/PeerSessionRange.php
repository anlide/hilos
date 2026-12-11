<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerMarkedPayload;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Core\Exception\InvalidArgumentException;

/** One reservation on one master's link. Only the frame already handed to this writer survives a later receipt here. */
final class PeerSessionRange
{
    public private(set) int $skippedBytes = 0;
    public private(set) int $materializedThrough = 0;
    private ?PeerSessionEnvelope $frame = null;
    private string $prefix = '';
    private int $offset = 0;

    /**
     * @param int $through Last session position reserved before the next FIFO entry
     * @param int $acknowledged Receipt captured when this range entered the FIFO
     * @param int $remainingBytes Reserved wire bytes still to append
     */
    public function __construct(public readonly int $through, private readonly int $acknowledged, public private(set) int $remainingBytes)
    {
    }

    /** @return bool Whether this reservation needs another handoff to advance */
    public function needsFrame(): bool
    {
        return $this->frame === null;
    }

    /**
     * @param ?PeerSession $session Session while this link owns the writer
     * @return ?int Complete wire size of freeze work at the next position in this reservation
     */
    public function nextFreezeWireBytes(?PeerSession $session): ?int
    {
        return $this->frame === null ? $session?->nextFreezeWireBytes($this->through, $this->acknowledged) : null;
    }

    /** @param PeerSessionEnvelope $frame Next numbered frame handed to this writer */
    public function begin(PeerSessionEnvelope $frame): void
    {
        $this->frame = $frame;
        $this->prefix = PeerSessionWire::prefix($frame->sequence, $frame->acknowledged);
        $this->offset = 0;
    }

    /**
     * @param ?PeerSession $session Session while this link owns the writer
     * @param int $limit Available native write room
     * @return string Next wire bytes from at most one frame
     * @throws InvalidArgumentException If a retained position cannot form a numbered envelope
     */
    public function takeBytes(?PeerSession $session, int $limit): string
    {
        if ($this->frame === null) {
            $next = $session?->takeNext($this->through, $this->acknowledged);
            if ($next === null) {
                // Earlier receipts and replacement can retire positions before this link takes them.
                $this->skippedBytes = $this->remainingBytes;
                $this->remainingBytes = 0;
                return '';
            }
            $this->begin($next);
        }
        $payload = $this->frame->payload;
        $headerSize = strlen($this->prefix);
        $size = $headerSize + PeerMarkedPayload::length($payload);
        $length = min($size - $this->offset, $limit);
        if ($payload instanceof PeerMarkedPayload) {
            $bytes = $payload->wireSlice($this->prefix, $this->offset, $length);
        } else {
            $header = substr($this->prefix, $this->offset, $length);
            $bodyOffset = 1 + max(0, $this->offset - $headerSize);
            $bytes = $header . substr($payload, $bodyOffset, $length - strlen($header));
            if ($this->offset + $length === $size) {
                $bytes .= "\n";
            }
        }
        $this->offset += $length;
        $this->remainingBytes -= $length;
        if ($this->offset === $size) {
            $this->materializedThrough = $this->frame->sequence;
            if ($this->frame->sequence === $this->through) {
                $this->skippedBytes = $this->remainingBytes;
                $this->remainingBytes = 0;
            }
            $this->frame = null;
        }
        return $bytes;
    }
}
