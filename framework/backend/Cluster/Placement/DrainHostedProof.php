<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;

/** Evidence retained between portions of one exact drain duty. */
final class DrainHostedProof
{
    /** @var array<string, true> Addressed facts that must be read again */
    public array $dirty = [];

    /** The first live obstacle; a wake must read it again before granting admission. */
    public ?string $blocked = null;

    /** @var ?list<string> Fixed capability requirements read from the project port */
    public ?array $requirements = null;

    public bool $finished = false;

    public ?PlacementRecord $record = null;
    public ?PlacementRecord $previous = null;
    public ?PlacementRecord $inherited = null;
    public ?PlacementRecord $historical = null;
    public ?string $target = null;

    private bool $advanceHost = false;
    private ?HostedHolderJournal $journal;
    private ?HostedHolderChange $changes;
    private int $changeVersion;
    private ?int $parkedRevision = null;

    /** @var ?Closure(): void Releases the proof's address subscription */
    private ?Closure $release = null;

    /**
     * @param Generator<int, ?string> $hosts Original positions in the hosting inventory
     * @param HostedHolderJournal $journal Owner of the active reader's position
     * @param bool $localAdmission Whether the address already excluded silent peers
     */
    public function __construct(
        private Generator $hosts,
        HostedHolderJournal $journal,
        public readonly bool $localAdmission = false,
    ) {
        $this->journal = $journal;
        $this->changes = $journal->openReader();
        $this->changeVersion = $this->changes->version;
    }

    public function __destruct()
    {
        if ($this->changes !== null) {
            $this->journal->closeReader($this->changes);
        }
        $this->release?->__invoke();
    }

    /** @param Closure(): void $release Disposes of the exact subscription */
    public function releaseWith(Closure $release): void
    {
        $this->release = $release;
    }

    /** @param int $revision Current revision of the live holder picture */
    public function parkChanges(int $revision): void
    {
        $changes = $this->changes;
        if ($changes !== null) {
            $this->parkedRevision = $changes === $this->journal->tail && $this->changeVersion === $changes->version ? $revision : null;
            $this->journal->closeReader($changes);
            $this->changes = null;
            $this->journal = null;
        }
    }

    /** @return bool Whether this proof has surrendered its journal position while waiting for evidence */
    public function isParked(): bool
    {
        return $this->changes === null;
    }

    /**
     * @param HostedHolderJournal $journal Owner of the newly registered reader
     * @param int $revision Current revision of the live holder picture
     * @param PlacementAddressIndex $hosts Current holder inventory, read afresh when the prefix lost its basis
     */
    public function resumeChanges(HostedHolderJournal $journal, int $revision, PlacementAddressIndex $hosts): void
    {
        if ($this->parkedRevision !== $revision) {
            $this->hosts = $hosts->addresses();
            $this->advanceHost = $this->finished = false;
        }
        $this->journal = $journal;
        $this->changes = $journal->openReader();
        $this->changeVersion = $this->changes->version;
    }

    /** @return ?string Next affected node or roster position, absent at an empty or removed position */
    public function nextHost(): ?string
    {
        if (($node = array_key_first($this->dirty)) !== null) {
            unset($this->dirty[$node]);
            return (string)$node;
        }
        if ($this->changes !== null && $this->changeVersion !== $this->changes->version) {
            $this->changeVersion = $this->changes->version;
            return $this->changes->nodeId;
        }
        if (($change = $this->changes?->next) !== null) {
            $this->journal->moveReader($this->changes, $change);
            $this->changes = $change;
            $this->changeVersion = $change->version;
            return $change->nodeId;
        }
        if ($this->advanceHost) {
            $this->hosts->next();
        }
        $node = $this->hosts->current();
        $this->finished = !$this->hosts->valid();
        $this->advanceHost = !$this->finished;
        return $node;
    }

    /** @return bool Whether all captured holder facts and their changes have been read */
    public function isClear(): bool
    {
        return $this->changes !== null && $this->blocked === null && $this->dirty === [] && $this->changes->next === null
            && $this->finished && $this->changeVersion === $this->changes->version;
    }
}
