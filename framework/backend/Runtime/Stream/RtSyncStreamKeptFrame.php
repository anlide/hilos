<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

/**
 * One frame the sending direction of an RT stream keeps until the receiver answers it, so that it
 * can be written again on another writer ({@see RtSyncStreamChannel::resumeOnWriter()}), with the
 * mark the stream's host gave it when it was first written.
 */
final readonly class RtSyncStreamKeptFrame
{
    /**
     * @param RtSyncStreamFrame $frame Part or skip as it was written
     * @param ?int $mark What the host said of its own writing when the frame was written, by which it puts the
     *     frame back among the frames of its own it sends again; null on a host that gives no mark
     */
    public function __construct(
        public RtSyncStreamFrame $frame,
        public ?int $mark,
    ) {
    }
}
