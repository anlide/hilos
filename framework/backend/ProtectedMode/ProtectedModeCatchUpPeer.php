<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Placement\PlacementProofMap;

/** The observed generations of one peer under the current leader. */
final class ProtectedModeCatchUpPeer
{
    /** Exact generation key, also used by a terminal fact accepted between visits. */
    private readonly PlacementProofMap $byGeneration;

    /** Admission order, with no deleted slots for a cursor or exact removal to cross. */
    private readonly PlacementProofMap $byPosition;

    private int $admitted = 0;

    /** @param string $id Node being observed */
    public function __construct(public readonly string $id, public ?NodeRole $role)
    {
        $this->byGeneration = new PlacementProofMap();
        $this->byPosition = new PlacementProofMap();
    }

    /**
     * @param string $id Generation established by selection, a position, or occupancy
     * @param ?string $operation Operation supplied by an intent, if known
     * @return ProtectedModeCatchUpGeneration Tracked identity for this visit
     */
    public function remember(string $id, ?string $operation): ProtectedModeCatchUpGeneration
    {
        $generation = $this->generation($id);
        if ($generation !== null) {
            $generation->operation = $operation ?? $generation->operation;
            return $generation;
        }
        $position = pack('J', ++$this->admitted);
        $generation = new ProtectedModeCatchUpGeneration($id, $position, $operation);
        $this->byPosition->set($position, $generation);
        $this->byGeneration->set($id, $generation);

        return $generation;
    }

    /** @return ?ProtectedModeCatchUpGeneration Outstanding evidence for this generation */
    public function generation(string $id): ?ProtectedModeCatchUpGeneration
    {
        return $this->byGeneration->get($id);
    }

    /** @param string $id Generation proven released on this peer */
    public function settle(string $id): void
    {
        $generation = $this->generation($id);
        if ($generation !== null) {
            $this->byPosition->set($generation->position, null);
            $this->byGeneration->set($id, null);
        }
    }

    /**
     * @param string $after Previously visited position, empty before the first
     * @return ?ProtectedModeCatchUpGeneration Next live admission
     */
    public function next(string $after): ?ProtectedModeCatchUpGeneration
    {
        $next = $this->byPosition->successor($after);
        return $next === null ? null : $this->byPosition->get($next);
    }

    /** @return string Upper bound captured without visiting the generation book */
    public function boundary(): string
    {
        return pack('J', $this->admitted);
    }

    /** @return Generator<int, void> Release one live generation per step */
    public function retire(): Generator
    {
        yield;
        while (($generation = $this->next('')) !== null) {
            $this->settle($generation->id);
            yield;
        }
    }
}
