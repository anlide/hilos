<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\NodeRole;

/** Process-local observation book of one leadership. */
final class ProtectedModeCatchUpPeers
{
    /** @var list<ProtectedModeCatchUpPeer> Observers in admission order */
    public private(set) array $inOrder = [];

    /** @var array<string, ProtectedModeCatchUpPeer> Observers by node id */
    private array $byId = [];

    /** @return ?ProtectedModeCatchUpPeer Previously admitted observer */
    public function peer(string $nodeId): ?ProtectedModeCatchUpPeer
    {
        return $this->byId[$nodeId] ?? null;
    }

    /**
     * @param string $nodeId Participant or authenticated node
     * @param ?NodeRole $role Last authenticated role, if available
     * @return ProtectedModeCatchUpPeer Observer in this leadership's book
     */
    public function remember(string $nodeId, ?NodeRole $role): ProtectedModeCatchUpPeer
    {
        $peer = $this->peer($nodeId);
        if ($peer === null) {
            $peer = new ProtectedModeCatchUpPeer($nodeId, $role);
            $this->byId[$nodeId] = $peer;
            $this->inOrder[] = $peer;
        } elseif ($role !== null) {
            $peer->role = $role;
        }
        return $peer;
    }

    /** @return Generator<int, void> Retire a detached book without freeing its entire payload on the leadership stack */
    public function retire(): Generator
    {
        yield;
        while ($this->inOrder !== []) {
            $peer = array_pop($this->inOrder);
            unset($this->byId[$peer->id]);
            yield;
            yield from $peer->retire();
        }
    }
}
