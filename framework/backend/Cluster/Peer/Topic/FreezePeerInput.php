<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;

/** Partial freeze version belonging to one authenticated logical peer session. */
final class FreezePeerInput
{
    private ?int $acceptedVersion = null;
    private ?int $version = null;
    private ?string $kind = null;
    private int $nextPart = 0;
    private ?FreezeJsonReader $reader = null;
    private ?PeerFreezePartDTO $pending = null;
    /** @var ?Generator<int, FreezeJsonScan|int> Byte work still owed for the one pending part */
    private ?Generator $feed = null;

    /** @param Closure(Generator<int, ?int>): void $retire Receives storage from abandoned preparation */
    public function __construct(private readonly Closure $retire)
    {
    }

    /**
     * @param PeerFreezePartDTO $part Next accepted transport position on the owner session
     * @throws PeerTransportException When the part would break application sequence
     */
    public function enqueue(PeerFreezePartDTO $part): void
    {
        if ($this->pending !== null || $part->part !== $this->nextPart) {
            throw new PeerTransportException('Unexpected freeze part position');
        }
        if ($this->version === null) {
            $expectedKind = $this->acceptedVersion === null ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE;
            if ($part->kind !== $expectedKind || ($this->acceptedVersion !== null && $part->version !== $this->acceptedVersion + 1)) {
                throw new PeerTransportException('Unexpected freeze publication version');
            }
            $this->kind = $part->kind;
            $this->version = $part->version;
        } elseif ($this->version !== $part->version || $this->kind !== $part->kind) {
            throw new PeerTransportException('Cannot mix freeze publications in one session');
        }
        $this->pending = $part;
    }

    /** @return bool Whether input delivery is waiting for its one admitted part to be parsed */
    public function hasPendingPart(): bool
    {
        return $this->pending !== null;
    }

    /** @return bool Whether a version is still unaccepted */
    public function hasIncompleteVersion(): bool
    {
        return $this->version !== null;
    }

    /**
     * @param RtWorkBudget $budget Shared allowance for this dispatch
     * @return ?FreezePicture|FreezeChange Completed version, or no publication yet
     * @throws PeerTransportException When the part or assembled value cannot be accepted
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     */
    public function advance(RtWorkBudget $budget): FreezePicture|FreezeChange|null
    {
        $part = $this->pending;
        if ($part === null) {
            return null;
        }
        if ($this->feed === null) {
            if ($budget->takeExact($part->decodedLength()) === null) {
                return null;
            }
            $shape = $this->kind === PeerFreezePartDTO::SNAPSHOT ? FreezeWireShape::Picture : FreezeWireShape::Change;
            $this->reader ??= new FreezeJsonReader(new FreezeJsonReaderContainer($shape, true, $this->retire));
            $this->feed = $this->reader->feed($part->bytes());
            return null;
        }
        if ($this->feed->valid()) {
            $step = $this->feed->current();
            $granted = FreezeJsonScan::reserve($budget, $step);
            if ($granted !== null) {
                FreezeJsonScan::resume($this->feed, $budget, $step, $granted);
            }
            return null;
        }
        if ($budget->takeExact() === null) {
            return null;
        }
        $this->feed = null;
        $this->pending = null;
        if (!$part->last) {
            ++$this->nextPart;
            return null;
        }
        $value = $this->reader->finish();
        if (!$value instanceof FreezePicture && !$value instanceof FreezeChange) {
            throw new PeerTransportException('Freeze JSON did not close a publication');
        }
        $this->acceptedVersion = $part->version;
        $this->version = null;
        $this->kind = null;
        $this->nextPart = 0;
        $this->reader = null;

        return $value;
    }

    /** @return Generator<int, int> Work to release the unfinished part and partial structure */
    public function retire(): Generator
    {
        if ($this->pending !== null) {
            yield from FreezePayloadRetirement::portions($this->pending->decodedLength());
        }
        $this->feed = null;
        $this->pending = null;
        if ($this->reader !== null) {
            yield from $this->reader->retireString();
            $this->reader = null;
        }
    }

    /** @return ?int Latest version assembled in this session */
    public function acceptedVersion(): ?int
    {
        return $this->acceptedVersion;
    }
}
