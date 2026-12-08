<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReleaseDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerPackedUpload;

/** The master's upload positions and packed frames for one node session, across all of its writers. */
final class PeerUploadStream
{
    public const string FIELD_SEQUENCE = 'uploadSeq';
    public const string FIELD_ACKNOWLEDGED = 'uploadAck';

    /** Number of new reservations one direction may originate without a reverse receipt. */
    public const int RESERVE_WINDOW = 64;

    /** @var array<int, int> Last reserve position in each slot of the circular admission window */
    private array $reserves = [];
    private int $reserveSlot = 0;
    private int $acknowledged = 0;
    private int $released = 0;
    private bool $cleanupQueued = false;

    /** @var array<int, array{string, bool, ?Closure(PeerLink, int): void}> Packed payload, budget and physical handoff observer */
    private array $kept = [];
    private int $admitted = 0;
    private int $written = 0;
    private int $next = 1;
    private int $received = 0;

    /**
     * @param PeerNodeSession $owner Session supplying the current writer
     * @param PeerCleanup $cleanup Shared release allowance of the master
     */
    public function __construct(private readonly PeerNodeSession $owner, private readonly PeerCleanup $cleanup)
    {
    }

    /** @param PeerDTO $frame Frame whose instance determines its stream */
    public static function carries(PeerDTO $frame): bool
    {
        return $frame instanceof PeerUploadReserveDTO || $frame instanceof PeerUploadGrantedDTO
            || $frame instanceof PeerUploadAcceptedDTO || $frame instanceof PeerUploadReleaseDTO
            || ($frame instanceof PeerSignalDTO && $frame->uploadReservation !== null);
    }

    /**
     * @param PeerDTO $frame Upload control or reserved portion
     * @param ?string $json Payload already packed by its sender
     * @param ?Closure(PeerLink, int): void $handed Records the end of each physical copy of a portion
     * @return int Stable position of the admitted payload
     * @throws PeerTransportException When the frame cannot be encoded or a new reserve has no replay slot
     */
    public function send(PeerDTO $frame, ?string $json = null, ?Closure $handed = null): int
    {
        return $this->sendPacked(PeerPackedUpload::pack($frame, $json), $handed);
    }

    /**
     * @param PeerPackedUpload $frame Bytes validated before assigning source debt or a position
     * @param ?Closure(PeerLink, int): void $handed Observer of each physical copy
     * @return int Stable upload position
     * @throws PeerTransportException When a new reserve has no replay slot
     */
    public function sendPacked(PeerPackedUpload $frame, ?Closure $handed = null): int
    {
        if ($frame->reserve) {
            if (!$this->canReserve()) {
                throw new PeerTransportException('Upload reservation replay window is full');
            }
            $this->reserves[$this->reserveSlot] = $this->admitted + 1;
            $this->reserveSlot = ($this->reserveSlot + 1) % self::RESERVE_WINDOW;
        }
        // Reusing an acknowledged slot also pays for one physical deletion if cleanup is behind.
        if ($this->released < $this->acknowledged) {
            unset($this->kept[++$this->released]);
        }
        $position = ++$this->admitted;
        $this->kept[$position] = [$frame->json, $frame->receiptId !== null, $handed];
        if ($position === $this->next) {
            $this->owner->writer()?->wakeUploadWriter();
        }
        return $position;
    }

    /** @return bool Whether a new reserve has room without spending a live window's release or acceptance */
    public function canReserve(): bool
    {
        return ($this->reserves[$this->reserveSlot] ?? 0) <= $this->acknowledged;
    }

    /** Release the packed payloads and physical handoff observers at session end. */
    public function close(): void
    {
        $this->next = $this->admitted + 1;
        $this->acknowledged = $this->admitted;
        $this->queueCleanup();
    }

    /** Start replay at the oldest unacknowledged position after handshake and control/RT replay. */
    public function resume(): void
    {
        $this->next = $this->acknowledged + 1;
        if ($this->hasWritableFrame()) {
            $this->owner->writer()?->wakeUploadWriter();
        }
    }

    /** @return bool Whether a writer can take one upload frame now */
    public function hasWritableFrame(): bool
    {
        return $this->next <= $this->admitted;
    }

    /** @param int $position Position whose serialized bytes may still be needed for replay */
    public function retains(int $position): bool
    {
        return isset($this->kept[$position]);
    }

    /** @param PeerLink $writer Current writer with a free data slot */
    public function writeNext(PeerLink $writer): void
    {
        $position = $this->next++;
        [$json, $budgeted, $handed] = $this->kept[$position];
        $line = sprintf('{"%s":%d,"%s":%d,', self::FIELD_SEQUENCE, $position, self::FIELD_ACKNOWLEDGED, $this->received) . substr($json, 1);
        $end = $writer->stageUpload($line, $budgeted);
        $this->written = max($position, $this->written);
        if ($handed !== null) {
            $handed($writer, $end);
        }
    }

    /**
     * @param array<string, mixed> $data Decoded wire fields
     * @param Closure(): void $deliver Handles this position once, after its reverse receipt is applied
     * @throws PeerTransportException When the positions are malformed, skip input or exceed actual handoff
     */
    public function receive(array $data, Closure $deliver): void
    {
        $sequence = $data[self::FIELD_SEQUENCE] ?? null;
        $ack = $data[self::FIELD_ACKNOWLEDGED] ?? null;
        if (!is_int($sequence) || $sequence < 1 || !is_int($ack) || $ack < 0) {
            throw new PeerTransportException('Upload frames require a positive uploadSeq and a nonnegative uploadAck');
        }
        if ($sequence > $this->received + 1) {
            throw new PeerTransportException("Upload position {$sequence} skips a position after {$this->received}");
        }
        if ($ack > $this->written) {
            throw new PeerTransportException("Upload receipt {$ack} exceeds the highest written position {$this->written}");
        }
        $this->next = max($this->next, $ack + 1);
        if ($ack > $this->acknowledged) {
            $this->acknowledged = $ack;
            // A small receipt releases its raw copies on this read. A longer prefix joins shared cleanup.
            $this->releaseBlock();
            $this->queueCleanup();
        }
        if ($sequence > $this->received) {
            $this->received = $sequence;
            $deliver();
        }
    }

    /** Physically release at most one block of acknowledged copies, even if a single receipt covered the entire stream. */
    private function releaseBlock(): void
    {
        $end = min($this->acknowledged, $this->released + PeerPayloadSpan::BLOCK_FRAMES);
        while ($this->released < $end) {
            unset($this->kept[++$this->released]);
        }
    }

    /** Give the remaining prefix to the master's existing close and disposal queue. */
    private function queueCleanup(): void
    {
        if ($this->released < $this->acknowledged && !$this->cleanupQueued) {
            $this->cleanupQueued = true;
            $this->cleanup->start(function (): bool {
                $this->releaseBlock();
                $this->cleanupQueued = $this->released < $this->acknowledged;
                return $this->cleanupQueued;
            });
        }
    }
}
