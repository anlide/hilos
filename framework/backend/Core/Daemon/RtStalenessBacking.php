<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use SplQueue;
use WeakMap;
use WeakReference;

/**
 * Native point values and shared history for one process-local generation.
 *
 * @template TValue
 */
final class RtStalenessBacking
{
    /** @var WeakMap<RtMetadataRead<TValue>, true> Live cuts of this backing */
    public readonly WeakMap $reads;

    /** @var RtMetadataMap<array{TValue, int, int, int}> Value, slot, insertion revision and last write revision */
    private readonly RtMetadataMap $rows;

    /** @var RtMetadataMap<array{string, int, ?int}> Original id, birth revision and removal revision by insertion position */
    private readonly RtMetadataMap $entries;

    private readonly SignalHoldIndex $liveSlots;

    private readonly SignalHoldIndex $retiredSlots;

    /** @var RtMetadataMap<RtMetadataHistory<TValue>> Prior values by point and change revision */
    private readonly RtMetadataMap $history;

    private readonly SignalHoldIndex $readRevisions;

    /** @var RtMetadataMap<RtMetadataReaders> Active readers and retirement work by exact cut revision */
    private readonly RtMetadataMap $readers;

    private int $revision = 0;
    private int $sequence = 0;
    private int $count = 0;

    public function __construct()
    {
        $this->reads = new WeakMap();
        $this->rows = new RtMetadataMap();
        $this->entries = new RtMetadataMap();
        $this->liveSlots = new SignalHoldIndex();
        $this->retiredSlots = new SignalHoldIndex();
        $this->history = new RtMetadataMap();
        $this->readRevisions = new SignalHoldIndex();
        $this->readers = new RtMetadataMap();
    }

    /** Hands the last owner's metadata to the process before PHP releases the maps. */
    public function __destruct()
    {
        RtNativeRetirement::retireIndex($this->liveSlots);
        RtNativeRetirement::retireIndex($this->retiredSlots);
        RtNativeRetirement::retireIndex($this->readRevisions);
    }

    /**
     * @param string $id Exact row id
     * @return TValue|null Current value
     */
    public function current(string $id): mixed
    {
        return $this->rows->get($id)[0] ?? null;
    }

    /** @return int Latest point write in this storage generation */
    public function revision(): int
    {
        return $this->revision;
    }

    /** @return bool Whether any entries exist in this generation */
    public function isEmpty(): bool
    {
        return $this->rows->isEmpty();
    }

    /** @return int Number of current entries */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * @return ?array{string, TValue} Last current entry, or null when empty
     */
    public function lastEntry(): ?array
    {
        $position = $this->liveSlots->lastIdentity();
        if ($position === null) {
            return null;
        }
        [$id] = $this->entries->get((string)$position);
        return [$id, $this->current($id)];
    }

    /**
     * @return ?array{string, TValue} First entry removed, or null when empty
     */
    public function takeFirst(): ?array
    {
        $position = $this->liveSlots->successor(null);
        if ($position === null) {
            return null;
        }
        [$id] = $this->entries->get((string)$position);
        $value = $this->current($id);
        $this->write($id, null);
        return [$id, $value];
    }

    /** @return TValue|null Earliest live mark for the physical staleness store */
    public function earliest(): mixed
    {
        $first = null;
        foreach ($this->rows->values() as [$value]) {
            $first = $first === null ? $value : min($first, $value);
        }
        return $first;
    }

    /**
     * @param string $id Exact row id
     * @param TValue|null $value Replacement value, or null to remove the entry
     */
    public function write(string $id, mixed $value): void
    {
        [$before, $position, $born, $since] = $this->rows->get($id) ?? [null, null, null, null];
        $revision = ++$this->revision;
        $reader = $this->readRevisions->lastIdentity();
        if ($position !== null) {
            if ($reader !== null && $reader >= $since) {
                $history = $this->history->get($id);
                if ($history === null) {
                    $history = new RtMetadataHistory();
                    $this->history->put($id, $history);
                }
                $history->ends->add($revision);
                $history->changes->put((string)$revision, [$before, $since]);
                $this->readers->get((string)$reader)->retirements->enqueue([$since, $revision, $id, null]);
            }
            if ($value === null) {
                if ($reader !== null && $reader >= $born) {
                    $this->retiredSlots->add($position);
                    $this->entries->put((string)$position, [$id, $born, $revision]);
                    $this->readers->get((string)$reader)->retirements->enqueue([$born, $revision, $id, $position]);
                } else {
                    $this->entries->forget((string)$position);
                }
            }
        }
        if ($value === null) {
            if ($position !== null) {
                --$this->count;
                $this->liveSlots->remove($position);
            }
            $this->rows->forget($id);
            return;
        }
        if ($position === null) {
            ++$this->count;
            $position = ++$this->sequence;
            $born = $revision;
            $this->liveSlots->add($position);
            $this->entries->put((string)$position, [$id, $born, null]);
        }
        $this->rows->put($id, [$value, $position, $born, $revision]);
    }

    /**
     * @param string $id Exact row id
     * @param int $revision Original revision of the reader
     * @return TValue|null Value the cut held, including absence
     */
    public function at(string $id, int $revision): mixed
    {
        $row = $this->rows->get($id);
        if ($row !== null && $row[3] <= $revision) {
            return $row[0];
        }
        $history = $this->history->get($id);
        $end = $history?->ends->successor($revision);
        if ($end === null) {
            return null;
        }
        [$value, $since] = $history->changes->get((string)$end);
        return $since <= $revision ? $value : null;
    }

    /** @return RtMetadataRead<TValue> Reader of the current revision and insertion positions */
    public function capture(): RtMetadataRead
    {
        $key = (string)$this->revision;
        $readers = $this->readers->get($key);
        if ($readers === null) {
            $readers = new RtMetadataReaders();
            $this->readers->put($key, $readers);
            $this->readRevisions->add($this->revision);
        }
        $readers->count++;
        $read = new RtMetadataRead($this, $this->revision, $this->sequence);
        $this->reads[$read] = true;

        return $read;
    }

    /**
     * @param RtMetadataRead<TValue> $read Cut whose last reference is leaving
     * @param int $revision Exact revision of the leaving cut
     */
    public function release(RtMetadataRead $read, int $revision): void
    {
        unset($this->reads[$read]);
        $key = (string)$revision;
        $readers = $this->readers->get($key);
        if (--$readers->count > 0) {
            return;
        }
        $this->readRevisions->remove($revision);
        $this->readers->forget($key);
        if (!$readers->retirements->isEmpty()) {
            $weak = WeakReference::create($this);
            RtNativeRetirement::schedule(static fn (): bool => $weak->get()?->forgetNextRevision($readers->retirements) ?? false);
        }
    }

    /**
     * @param int $last Final insertion visible when the cut was opened
     * @param int $revision Original revision of the cut
     * @return Generator<int, array{string, TValue}|null> One insertion slot or value per step
     */
    public function entries(int $last, int $revision): Generator
    {
        for ($position = $this->nextOriginalSlot(null); $position !== null && $position <= $last; $position = $this->nextOriginalSlot($position)) {
            [$id, $born, $removed] = $this->entries->get((string)$position);
            if ($born <= $revision && ($removed === null || $removed > $revision)) {
                $value = $this->at($id, $revision);
                if ($value !== null) {
                    yield [$id, $value];
                    continue;
                }
            }
            yield null;
        }
    }

    /** @return Generator<string, TValue> Live entries in insertion order, for callers that finish in the current turn */
    public function currentEntries(): Generator
    {
        foreach ($this->liveSlots->candidates() as $position) {
            [$id] = $this->entries->get((string)$position);
            yield $id => $this->current($id);
        }
    }

    /** @return array<string, TValue> Materialized compatibility view, separate from the live backing */
    public function rows(): array
    {
        return iterator_to_array($this->currentEntries());
    }

    /**
     * @param SplQueue<array{int, int, string, ?int}> $retirements Value intervals and slots released by one cut
     * @return bool Whether another interval from the same cut is ready
     */
    private function forgetNextRevision(SplQueue $retirements): bool
    {
        $entry = $retirements->dequeue();
        [$since, $end, $id, $slot] = $entry;
        $reader = $this->readRevisions->predecessor($end);
        if ($reader !== null && $reader >= $since) {
            // The interval belongs to its youngest remaining reader. Older cuts block only what they can read.
            $this->readers->get((string)$reader)->retirements->enqueue($entry);
        } elseif ($slot !== null) {
            $this->retiredSlots->remove($slot);
            $this->entries->forget((string)$slot);
        } else {
            $history = $this->history->get($id);
            $history->ends->remove($end);
            $history->changes->forget((string)$end);
            if ($history->ends->isEmpty()) {
                $this->history->forget($id);
            }
        }
        return !$retirements->isEmpty();
    }

    /**
     * @param ?int $after Last insertion slot visited by this cut
     * @return ?int Next retained slot in insertion order
     */
    private function nextOriginalSlot(?int $after): ?int
    {
        $live = $this->liveSlots->successor($after);
        $retired = $this->retiredSlots->successor($after);
        return $live === null ? $retired : min($live, $retired ?? $live);
    }
}
