<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\PeerCleanup;

/** Holder history shared by the basis and the active readers of one journal. */
final class HostedHolderJournal
{
    public private(set) ?HostedHolderChange $tail;

    private ?HostedHolderChange $head;
    private int $sequence = 0;
    private int $readers = 0;

    /** Furthest release requested by a reader, including requests made during an older cleanup. */
    private int $retiredThrough = 0;

    private bool $releasing = false;

    /** @param PeerCleanup $release Owner of bounded local data disposal */
    public function __construct(private readonly PeerCleanup $release)
    {
        $this->head = $this->tail = new HostedHolderChange($this->sequence);
    }

    /** @param string $nodeId Changed source */
    public function noteChange(string $nodeId): void
    {
        if ($this->tail === null) {
            return;
        }
        if ($this->tail->nodeId === $nodeId) {
            ++$this->tail->version;
        } else {
            $next = new HostedHolderChange(++$this->sequence, $nodeId);
            $this->tail->next = $next;
            $this->tail = $next;
        }
    }

    /** @return HostedHolderChange Position registered for a new reader of this open journal */
    public function openReader(): HostedHolderChange
    {
        ++$this->readers;
        ++$this->tail->readers;
        return $this->tail;
    }

    /**
     * @param HostedHolderChange $from Reader's current position
     * @param HostedHolderChange $to Its immediate successor
     */
    public function moveReader(HostedHolderChange $from, HostedHolderChange $to): void
    {
        ++$to->readers;
        if (--$from->readers !== 0) {
            return;
        }
        if ($this->head === $from) {
            $this->detachHead();
        } else {
            $this->retiredThrough = max($this->retiredThrough, $from->sequence);
        }
    }

    /** @param HostedHolderChange $position Reader's surrendered position */
    public function closeReader(HostedHolderChange $position): void
    {
        --$position->readers;
        if (--$this->readers === 0) {
            if ($this->head === $this->tail) {
                $this->head = null;
            }
            $this->tail = null;
        }
        $this->retiredThrough = $this->sequence;
        $this->releasePrefix();
    }

    /**
     * Only the head can be detached. A reader there owns the path to all later facts.
     *
     * @param int $through Last position included when this cleanup was queued
     * @return bool Whether one position within the captured prefix can be released
     */
    private function canDetachHead(int $through): bool
    {
        return $this->head !== null && $this->head !== $this->tail && $this->head->sequence <= $through && $this->head->readers === 0;
    }

    /** Transfer the successor to the journal before releasing the head's link. */
    private function detachHead(): void
    {
        $head = $this->head;
        $this->head = $head->next;
        $head->next = null;
    }

    private function releasePrefix(): void
    {
        if ($this->releasing || !$this->canDetachHead($this->retiredThrough)) {
            return;
        }
        $through = $this->retiredThrough;
        $this->releasing = true;
        $this->release->discard(function () use ($through): bool {
            if ($this->canDetachHead($through)) {
                $this->detachHead();
            }
            if ($this->canDetachHead($through)) {
                return true;
            }
            $this->releasing = false;
            // A live reader may already have passed the cutoff. Its retired positions get their own prefix.
            $this->releasePrefix();
            return false;
        });
    }
}
