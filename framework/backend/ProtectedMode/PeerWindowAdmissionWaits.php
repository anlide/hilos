<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Core\Daemon\SignalHoldIndex;

/** Addressed Maintenance continuations waiting for proof or watching it until the IPC handoff. */
final class PeerWindowAdmissionWaits
{
    /** @var array<int, true> Live registrations on the coordinator */
    private array $active = [];

    /** @var array<int, array{SignalHoldIndex, Closure(): void}> Sleepers removable from either an asleep or a woken cohort */
    private array $waiting = [];

    private ?SignalHoldIndex $sleeping = null;
    private int $cursors = 0;
    private int $sequence = 0;

    /** @return ?int A bounded continuation ID, or null when the reserve is full */
    public function reserve(): ?int
    {
        if (count($this->active) + $this->cursors >= PeerAfterHold::FRAME_LIMIT) {
            return null;
        }
        $id = ++$this->sequence;
        $this->active[$id] = true;

        return $id;
    }

    /**
     * @param int $id Original protected request
     * @return bool Whether the coordinator may still advance its continuation
     */
    public function owns(int $id): bool
    {
        return isset($this->active[$id]);
    }

    /** @param int $id Original protected request to remove from any pending cohort */
    public function remove(int $id): void
    {
        unset($this->active[$id]);
        $this->take($id);
    }

    /**
     * @param int $id Original protected request with a reserved cursor
     * @param Generator<int, int> $cursor Proof visits under the coordinator's budget
     * @return Generator<int, int> Accounted ready work, even if canceled before dispatch
     */
    public function cursor(int $id, Generator $cursor): Generator
    {
        ++$this->cursors;

        return $this->advance($id, $cursor);
    }

    /**
     * @param int $id Exact request
     * @param Closure(): void $visit Recheck on the next application or revocation fact
     */
    public function park(int $id, Closure $visit): void
    {
        if (!$this->owns($id)) {
            return;
        }
        $scope = $this->sleeping ??= new SignalHoldIndex();
        $scope->add($id);
        $this->waiting[$id] = [$scope, $visit];
    }

    /** @return ?Generator<int, int> Finite cohort eligible on the latest fact */
    public function wake(): ?Generator
    {
        if ($this->sleeping === null || $this->sleeping->isEmpty()) {
            return null;
        }
        $scope = $this->sleeping;
        $this->sleeping = null;

        return $this->visits($scope);
    }

    /**
     * @param int $id Exact request releasing its previous wait
     * @return ?Closure(): void The visit removed from its current cohort
     */
    private function take(int $id): ?Closure
    {
        $entry = $this->waiting[$id] ?? null;
        if ($entry === null) {
            return null;
        }
        unset($this->waiting[$id]);
        $entry[0]->remove($id);

        return $entry[1];
    }

    /**
     * @param SignalHoldIndex $scope Exactly the sleepers present at the triggering fact
     * @return Generator<int, int> One paid wake per surviving sleeper
     */
    private function visits(SignalHoldIndex $scope): Generator
    {
        foreach ($scope->candidates() as $id) {
            yield 0;
            $this->take($id)?->__invoke();
        }
    }

    /**
     * @param int $id Exact request now at a ready cursor
     * @param Generator<int, int> $cursor Original proof work
     * @return Generator<int, int> Work while the cursor is current
     */
    private function advance(int $id, Generator $cursor): Generator
    {
        try {
            foreach ($cursor as $bytes) {
                if (!$this->owns($id)) {
                    return;
                }
                yield $bytes;
            }
        } finally {
            --$this->cursors;
        }
    }
}
