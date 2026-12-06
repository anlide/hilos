<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Runtime\Snapshot\RtWork;
use SplQueue;
use WeakReference;

/** @internal Loss cuts spanning collections, pinned lazily before each collection's first subsequent mutation. */
final class RtStalenessCheckpoints
{
    /** @var RtMetadataMap<RtStalenessCheckpointHistory> Collection reads by the loss through which they are valid */
    private readonly RtMetadataMap $history;

    /** @var array<int, Closure(string): bool> Losses whose original collections are not all materialized yet */
    private array $readers = [];

    private readonly SignalHoldIndex $active;

    /** @var RtMetadataMap<SplQueue<array{string, int}>> Saved read intervals waiting for a covering loss to close */
    private readonly RtMetadataMap $blocked;

    /** @var RtMetadataMap<int> Latest loss already assigned an interval for each collection */
    private readonly RtMetadataMap $savedThrough;

    private int $last = 0;

    public function __construct()
    {
        $this->history = new RtMetadataMap();
        $this->blocked = new RtMetadataMap();
        $this->savedThrough = new RtMetadataMap();
        $this->active = new SignalHoldIndex();
    }

    /** Releases the remaining loss positions on the process share at runtime reset. */
    public function __destruct()
    {
        RtNativeRetirement::retireIndex($this->active);
    }

    /**
     * @param int $loss Exact loss whose worker preparation will use this cut
     * @param Closure(string): bool $covers Original collection membership
     * @return RtStalenessCheckpoint Reader of the original moments
     */
    public function open(int $loss, Closure $covers): RtStalenessCheckpoint
    {
        $this->readers[$loss] = $covers;
        $this->active->add($loss);
        $this->last = $loss;
        return new RtStalenessCheckpoint($this, $loss);
    }

    /** @return bool Whether a departure still needs the early logical marks */
    public function isOpen(): bool
    {
        return $this->readers !== [];
    }

    /**
     * @param string $collection Collection about to mutate
     * @return bool Whether a cut still needs the live collection preserved
     */
    public function needs(string $collection): bool
    {
        $last = $this->active->lastIdentity();
        return $last !== null && ($this->savedThrough->get($collection) ?? 0) < $last;
    }

    /**
     * @param string $collection Collection about to mutate
     * @param RtStalenessRead $read Collection values before its first mutation after the latest cut
     */
    public function save(string $collection, RtStalenessRead $read): void
    {
        $last = $this->active->lastIdentity();
        $after = $this->savedThrough->get($collection) ?? 0;
        if ($last === null || $last <= $after) {
            return;
        }
        $history = $this->history->get($collection);
        if ($history === null) {
            $history = new RtStalenessCheckpointHistory();
            $this->history->put($collection, $history);
        }
        $history->ends->add($last);
        $history->reads->put((string)$last, [$after, $read]);
        $this->savedThrough->put($collection, $last);
        $this->cueCollectionRelease($collection, $last, $after);
    }

    /**
     * @param string $collection Original read's collection
     * @param int $revision Original process loss revision
     * @return ?RtStalenessRead Saved values, absent if the collection can still use the live backing
     */
    public function at(string $collection, int $revision): ?RtStalenessRead
    {
        $history = $this->history->get($collection);
        $end = $history?->ends->successor($revision - 1);
        if ($end === null) {
            return null;
        }
        [$after, $read] = $history->reads->get((string)$end);
        return $revision > $after ? $read : null;
    }

    /**
     * @param string $collection Collection whose prepared marks are being validated
     * @param int $revision Latest already materialized event or point change
     * @return int Latest effective revision, including a loss preceding physical preparation
     */
    public function revision(string $collection, int $revision): int
    {
        if ($revision >= $this->last) {
            return $revision;
        }
        foreach ($this->readers as $loss => $covers) {
            if ($loss > $revision && $covers($collection)) {
                $revision = $loss;
            }
        }
        return $revision;
    }

    /**
     * @param string $collection Source whose prepared marks are being verified
     * @param int $after Last loss already known to the cut
     * @param int $through Last loss visible at the start of this verification
     * @return Generator<int, RtWork, int, bool> Whether an unmaterialized loss affects these marks
     */
    public function hasLossSince(string $collection, int $after, int $through): Generator
    {
        for ($loss = $this->active->successor($after); $loss !== null && $loss <= $through; $loss = $this->active->successor($loss)) {
            yield new RtWork();
            if (($this->readers[$loss] ?? null)?->__invoke($collection)) {
                return true;
            }
        }
        return false;
    }

    /** @param int $loss Departure giving up its original moments after preparation */
    public function close(int $loss): void
    {
        unset($this->readers[$loss]);
        $this->active->remove($loss);
        $blocked = $this->blocked->get((string)$loss);
        if ($blocked === null) {
            return;
        }
        $this->blocked->forget((string)$loss);
        $owner = WeakReference::create($this);
        RtNativeRetirement::schedule(static function () use ($owner, $blocked, $loss): bool {
            [$collection, $through] = $blocked->dequeue();
            $owner->get()?->cueCollectionRelease($collection, $through, $loss);
            return !$blocked->isEmpty();
        });
    }

    /**
     * @param string $collection Source whose saved read may be unreachable
     * @param int $through Inclusive end of the read's interval
     * @param int $after Last loss already passed in that read's interval
     */
    private function cueCollectionRelease(string $collection, int $through, int $after): void
    {
        $owner = WeakReference::create($this);
        RtNativeRetirement::schedule(static function () use ($owner, $collection, $through, &$after): bool {
            return $owner->get()?->releaseRead($collection, $through, $after) ?? false;
        });
    }

    /**
     * @param string $collection Source whose saved read is being checked
     * @param int $through Inclusive end of the read's interval
     * @param int $after Position already checked in that read's interval
     * @return bool Whether this interval may still contain an unexamined loss
     */
    private function releaseRead(string $collection, int $through, int &$after): bool
    {
        $loss = $this->active->successor($after);
        if ($loss !== null && $loss <= $through) {
            $after = $loss;
            if ($this->readers[$loss]($collection)) {
                $blocked = $this->blocked->get((string)$loss);
                if ($blocked === null) {
                    $blocked = new SplQueue();
                    $this->blocked->put((string)$loss, $blocked);
                }
                $blocked->enqueue([$collection, $through]);
                return false;
            }
            return true;
        }
        $history = $this->history->get($collection);
        $history->reads->forget((string)$through);
        $history->ends->remove($through);
        if ($history->ends->isEmpty()) {
            $this->history->forget($collection);
        }
        return false;
    }
}
