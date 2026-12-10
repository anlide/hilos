<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Closure;
use Generator;
use Hilos\Cluster\Peer\PeerCleanup;

/** A reader can retain this immutable sequence beyond the lifetime of its producer or master. */
final readonly class PeerPayloadSnapshot
{
    public int $frames;
    public int $bytes;

    /**
     * @param PeerPayloadSpan $root Version retained by this reader
     * @param PeerCleanup $owner Master responsible for reclaiming surrendered blocks
     * @param int $indexedBytes Portion shared from a prepared index before admission
     * @param ?int $packedWindowBytes Resend window bytes already charged by the packer, or null when uncharged
     */
    public function __construct(
        private PeerPayloadSpan $root,
        private PeerCleanup $owner,
        private int $indexedBytes = 0,
        private ?int $packedWindowBytes = null,
    ) {
        $this->frames = $root->frames;
        $this->bytes = $root->bytes;
    }

    /**
     * @param int $index Zero-based payload position
     * @return string Original packed frame
     */
    public function payload(int $index): string
    {
        return $this->root->payload($index);
    }

    /**
     * @param int $frames Number of leading positions
     * @return int Bytes occupied by the selected prefix
     */
    public function prefixBytes(int $frames): int
    {
        return $this->root->prefixBytes($frames);
    }

    /**
     * @param int $first First session position
     * @param int $count Admitted frames
     * @param int $ack Reverse receipt
     * @param int $cap Inclusive ordinary wire limit
     * @return Generator<int, int> Offset and size of each individually paced payload
     */
    public function oversizedFrames(int $first, int $count, int $ack, int $cap): Generator
    {
        yield from PeerSessionWire::oversizedFrames($this->root, $first, $count, $ack, $cap);
    }

    /**
     * @param PeerSession $session Logical writer acquiring this version
     * @param ?Closure(int, int, int, ?int): void $reserve Mixed turn's ordered reservation
     * @throws InvalidArgumentException When a retained position cannot form its envelope
     * @throws LogicException When the session has ended
     */
    public function sendTo(PeerSession $session, ?Closure $reserve = null): void
    {
        $session->sendSpan($this->root, $reserve, $this->owner, $this->indexedBytes, packedWindowBytes: $this->packedWindowBytes);
    }

    /** Surrender the reader's ownership when its last alias leaves. */
    public function __destruct()
    {
        $this->owner->retire($this->root);
    }
}
