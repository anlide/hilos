<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** One cue to ask the original holders about a collection during the same reading. */
final readonly class RtHolderQuery
{
    /**
     * @param string $collectionKey Name being asked about
     * @param RtReadInterest $read Period of interest that opened the question
     * @param bool $first Whether a previously admitted first question covers this one
     * @param bool $evenHeld Whether rows already here can leave the question applicable
     */
    public function __construct(
        public string $collectionKey,
        public RtReadInterest $read,
        public bool $first,
        public bool $evenHeld,
    ) {
    }
}
