<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Core\Daemon\SignalHoldIndex;

/** Applied decisions that have stayed continuously active in one publisher term and start. */
final class RtClaimRefusalDecisions
{
    /** @var array<string, int> Live decision keys and their positions */
    private array $positions = [];
    /** @var array<int, string> Decision keys visited by bounded removal cursors */
    private array $keys = [];
    /** @var array<int, int> Local continuity generations with a confirmed sink */
    private array $local = [];
    /** @var array<int, true> Stops handed to the placement executor */
    private array $localStops = [];
    private readonly SignalHoldIndex $index;
    private int $last = 0;

    /**
     * @param string $nodeId Leader that published the decisions
     * @param string $start Leader's process start
     * @param int $term Authority term
     */
    public function __construct(public readonly string $nodeId, public readonly string $start, public readonly int $term)
    {
        $this->index = new SignalHoldIndex();
    }

    /**
     * @param string $key Decision identity in one prepared picture
     * @param ?int $generation Local continuity generation
     * @return bool Whether the decision has already been applied
     */
    public function contains(string $key, ?int $generation = null): bool
    {
        $id = $this->positions[$key] ?? null;
        return $id !== null && ($generation === null || ($this->local[$id] ?? null) === $generation);
    }

    /**
     * @param string $key Newly applied decision
     * @param ?int $generation Local continuity generation
     */
    public function remember(string $key, ?int $generation = null): void
    {
        $id = $this->positions[$key] ?? null;
        if ($id === null) {
            $id = ++$this->last;
            $this->positions[$key] = $id;
            $this->keys[$id] = $key;
            $this->index->add($id);
        }
        if ($generation !== null && ($this->local[$id] ?? null) !== $generation) {
            $this->local[$id] = $generation;
            unset($this->localStops[$id]);
        }
    }

    /**
     * @param string $key Decision with a confirmed sink
     * @return bool Whether placement already handed its Stop to the executor
     */
    public function hasLocalStop(string $key): bool
    {
        return isset($this->localStops[$this->positions[$key]]);
    }

    /** @param string $key Decision whose Stop has just been handed to the executor */
    public function admitLocalStop(string $key): void
    {
        $this->localStops[$this->positions[$key]] = true;
    }

    /**
     * @param RtClaimRefusalVersion $version Next accepted version of this authority
     * @param ?Closure(): bool $current Whether the authority still owns this history
     * @return Generator<int, void> One existing decision checked per step
     */
    public function withdrawMissing(RtClaimRefusalVersion $version, ?Closure $current = null): Generator
    {
        foreach ($this->index->candidates() as $id) {
            if ($current !== null && !$current()) {
                return;
            }
            if (!isset($version->decisions[$this->keys[$id]])) {
                $this->remove($id);
            }
            yield;
        }
    }

    /** @return Generator<int, void> One retired key released per step */
    public function release(): Generator
    {
        foreach ($this->index->candidates() as $id) {
            $this->remove($id);
            yield;
        }
    }

    /** @param int $id Position of a withdrawn or retired decision */
    private function remove(int $id): void
    {
        unset($this->positions[$this->keys[$id]], $this->keys[$id], $this->local[$id], $this->localStops[$id]);
        $this->index->remove($id);
    }
}
