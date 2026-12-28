<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Generator;
use Hilos\Cluster\Peer\PeerCleanup;

/** Live insertion order for bounded placement walks. Readers retain positions, never the owner's keyed map. */
final class PlacementAddressIndex
{
    /** @var array<string, PlacementAddressPosition> Live positions by address */
    private array $positions = [];
    private ?PlacementAddressPosition $first = null;
    private ?PlacementAddressPosition $last = null;
    private int $sequence = 0;

    /** @param ?PeerCleanup $release Master cleanup owner for canceled readers */
    public function __construct(private readonly ?PeerCleanup $release = null)
    {
    }

    /** @param string $address Address newly held by the inventory, or updated in place */
    public function put(string $address): void
    {
        if (isset($this->positions[$address])) {
            return;
        }
        $position = new PlacementAddressPosition($address, ++$this->sequence, $this->last?->address);
        if ($this->last === null) {
            $this->first = $position;
        } else {
            $this->last->next = $position;
        }
        $this->last = $this->positions[$address] = $position;
    }

    /** @param string $address Address no longer held by the inventory */
    public function forget(string $address): void
    {
        $position = $this->positions[$address] ?? null;
        if ($position === null) {
            return;
        }
        $previous = $position->previous === null ? null : $this->positions[$position->previous];
        if ($previous === null) {
            $this->first = $position->next;
        } else {
            $previous->next = $position->next;
        }
        if ($position->next === null) {
            $this->last = $previous;
        } else {
            $position->next->previous = $position->previous;
        }
        $position->removed = true;
        unset($this->positions[$address]);
    }

    /**
     * @param string $address Address still held by the inventory
     * @return ?int Current insertion position, absent when that address is gone
     */
    public function position(string $address): ?int
    {
        return ($this->positions[$address] ?? null)?->sequence;
    }

    /** @return bool Whether the inventory currently contains any addresses */
    public function isEmpty(): bool
    {
        return $this->first === null;
    }

    /** @return Generator<int, ?string> One original position per step, null when that insertion was removed */
    public function addresses(): Generator
    {
        return $this->walk(new PlacementAddressCursor($this->first, $this->release), $this->sequence);
    }

    /**
     * @param PlacementAddressCursor $cursor Owner of the captured position
     * @param int $through Last insertion admitted to this walk
     * @return Generator<int, ?string> Live addresses at the original positions
     */
    private function walk(PlacementAddressCursor $cursor, int $through): Generator
    {
        while ($cursor->position !== null && $cursor->position->sequence <= $through) {
            yield $cursor->position->removed ? null : $cursor->position->address;
            $cursor->position = $cursor->position->next;
        }
    }
}
