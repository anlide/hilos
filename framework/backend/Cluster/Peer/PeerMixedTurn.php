<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSessionWire;

/**
 * One packed PHP placement turn. Its numbered subsequence enters the session in a single admission.
 * The master's link owns the FIFO cursor through physical write or close.
 */
final class PeerMixedTurn
{
    public readonly PeerPlacementPrefix $numbered;
    private readonly PeerMixedLines $lines;
    private int $numberedCount = 0;
    private int $numberedBytes = 0;
    private int $lineCount = 0;
    private int $nextLine = 0;
    private int $nextFrame = 0;
    private int $takenPayloadBytes = 0;
    private int $first = 0;
    private int $ack = 0;
    private int $position = 0;
    /** Numbered payloads on a physical link without an active session. */
    private ?PeerPayloadSnapshot $plain = null;
    /** @var array<int, array{int, int}> Payload offset and length of individually paced frames */
    private array $oversized = [];
    public private(set) int $ordinaryBytes = 0;
    public private(set) int $lastRawEnd = 0;

    /** @param PeerCleanup $cleanup Master responsible for discarded turns */
    public function __construct(private readonly PeerCleanup $cleanup)
    {
        $this->numbered = new PeerPlacementPrefix($cleanup);
        $this->lines = new PeerMixedLines();
    }

    /**
     * @param string $json Already validated by the packer before dispatch
     * @param string|PeerFrameReply|null $slot Packed type or compact reply, null for an ordinary line
     */
    public function append(string $json, string|PeerFrameReply|null $slot): void
    {
        if ($slot !== null) {
            ++$this->numberedCount;
            $this->numberedBytes += strlen($json);
            $this->numbered->append($json, $slot);
        } else {
            $this->lines->append($json, $this->numberedCount, $this->numberedBytes);
        }
    }

    /** @return bool Whether numbering must be interleaved with ordinary lines */
    public function hasLines(): bool
    {
        return $this->lines->count > 0;
    }

    /**
     * @param PeerPayloadSpan $payloads Packed numbered subsequence before admission
     * @param int $first First sequence, zero on a link without a session
     * @param int $count Frames admitted now, excluding those waiting for a later receipt
     * @param int $bytes Admitted payload bytes
     * @param int $ack Reverse receipt of this writer
     * @param ?int $refused Index of the first refused numbered frame
     * @param int $position Current absolute FIFO end
     * @param int $cap Inclusive socket cap
     * @return int End reserved for the whole physical turn
     */
    public function reserve(PeerPayloadSpan $payloads, int $first, int $count, int $bytes, int $ack, ?int $refused, int $position, int $cap): int
    {
        $this->position = $position;
        $this->first = $first;
        $this->ack = $ack;
        $this->numberedCount = $count;
        $this->numberedBytes = $bytes;
        [$this->lineCount, $before, $payloadBytes, $rawBytes] = $this->lines->boundary($refused);
        if ($this->lineCount > 0) {
            $this->lastRawEnd = $position + $rawBytes + $this->wireBytes(0, min($before, $count), min($payloadBytes, $bytes));
        }
        $size = $rawBytes + $this->wireBytes(0, $count, $bytes);
        $this->ordinaryBytes = $size;
        if ($first === 0) {
            $this->plain = $this->numbered->takeSpan();
        } elseif ($size > $cap) {
            foreach (PeerSessionWire::oversizedFrames($payloads, $first, $count, $ack, $cap) as $index => $length) {
                $this->oversized[$index] = [$payloads->prefixBytes($index), $length];
                $this->ordinaryBytes -= $this->wireBytes($index, 1, $length);
            }
        }
        return $position + $size;
    }

    /**
     * @param int $offset Numbered offset in this turn
     * @param int $frames Consecutive admitted positions
     * @param int $bytes Their payload bytes
     * @return int Exact wire length, including delimiters
     */
    private function wireBytes(int $offset, int $frames, int $bytes): int
    {
        if ($this->first === 0 || $frames === 0) {
            return $bytes + $frames;
        }
        $first = $this->first + $offset;
        return PeerSessionWire::spanBytes($first, $first + $frames - 1, $this->ack, $bytes);
    }

    /**
     * @param ?PeerPayloadSpan $individual Source for sizing a single immediate handoff
     * @return PeerOutboundSegment Next consecutive range or ordinary line while hasMore() holds
     */
    public function nextSegment(?PeerPayloadSpan $individual = null): PeerOutboundSegment
    {
        $line = $this->nextLine < $this->lineCount ? $this->lines->peek() : null;
        $end = min($line[0] ?? $this->numberedCount, $this->numberedCount);
        if ($this->nextFrame === $end) {
            $this->lines->consume();
            ++$this->nextLine;
            $bytes = $line[2] . "\n";
            $this->ordinaryBytes -= strlen($bytes);
            $this->position += strlen($bytes);
            return new PeerOutboundSegment($bytes, $this->position, false);
        }
        if ($this->plain !== null) {
            $bytes = $this->plain->payload($this->nextFrame++) . "\n";
            $this->ordinaryBytes -= strlen($bytes);
            $this->position += strlen($bytes);
            return new PeerOutboundSegment($bytes, $this->position, false);
        }
        $large = array_key_first($this->oversized);
        $paced = $large === $this->nextFrame;
        if ($paced) {
            $end = $large + 1;
            $payloadEnd = $this->takenPayloadBytes + $this->oversized[$large][1];
            unset($this->oversized[$large]);
        } elseif ($individual !== null) {
            $end = $this->nextFrame + 1;
            $payloadEnd = $this->takenPayloadBytes + strlen($individual->payload($this->nextFrame));
        } elseif ($large !== null && $large < $end) {
            $end = $large;
            $payloadEnd = $this->oversized[$large][0];
        } else {
            $payloadEnd = min($line[1] ?? $this->numberedBytes, $this->numberedBytes);
        }
        $size = $this->wireBytes($this->nextFrame, $end - $this->nextFrame, $payloadEnd - $this->takenPayloadBytes);
        if (!$paced) {
            $this->ordinaryBytes -= $size;
        }
        $this->position += $size;
        $this->nextFrame = $end;
        $this->takenPayloadBytes = $payloadEnd;
        $range = new PeerSessionRange($this->first + $end - 1, $this->ack, $size);
        return new PeerOutboundSegment('', $this->position, $paced, $range);
    }

    /** @return int Admitted numbered and ordinary frames in this reservation */
    public function reservedFrames(): int
    {
        return $this->numberedCount + $this->lineCount;
    }

    /** @return bool Whether any wire segment still needs materialization */
    public function hasMore(): bool
    {
        return $this->nextFrame < $this->numberedCount || $this->nextLine < $this->lineCount;
    }

    /** @return bool Whether another block of ordinary lines must be released before retiring the socket position */
    public function discardBlock(): bool
    {
        $this->plain = null;
        return $this->lines->discardBlock();
    }

    /** An abandoned RT turn leaves its ordinary blocks with the physical release owner. */
    public function __destruct()
    {
        if ($this->lines->hasBlocks()) {
            $this->cleanup->discard($this->lines->discardBlock(...));
        }
    }
}
