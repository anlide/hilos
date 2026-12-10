<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Core\Daemon\SignalHoldIndex;

/** Entry-time working routes, retaining only original slots withdrawn ahead of the walk. */
final class FreezeRouteCohort
{
    private ?int $visited = null;

    /** @var array<int, string> Original node identities whose working routes were withdrawn */
    private array $withdrawn = [];

    private readonly SignalHoldIndex $withdrawnSlots;

    /**
     * @param int $lastSlot Last logical session admitted before entry
     * @param int $routeRevision Last writer admitted before entry
     * @param Closure(Generator<int, ?int>): void $retire Owner of an abandoned selection's cleanup
     */
    public function __construct(
        private readonly int $lastSlot,
        private readonly int $routeRevision,
        private readonly Closure $retire,
    ) {
        $this->withdrawnSlots = new SignalHoldIndex();
    }

    public function __destruct()
    {
        if ($this->withdrawn !== []) {
            ($this->retire)(self::retireWithdrawn($this->withdrawnSlots, $this->withdrawn));
        }
    }

    /**
     * @param int $slot Exact original session slot
     * @param int $since Revision in which its departing route became usable
     * @param string $nodeId Participant whose fact is still owed
     */
    public function retainWithdrawal(int $slot, int $since, string $nodeId): void
    {
        if ($slot <= $this->lastSlot && $since <= $this->routeRevision && ($this->visited === null || $slot > $this->visited)) {
            $this->withdrawn[$slot] = $nodeId;
            $this->withdrawnSlots->add($slot);
        }
    }

    /**
     * @param SignalHoldIndex $sessions The peer server's live session slots positioned by writer activation
     * @param Closure(int): string $nodeAt Resolves an unchanged slot to its original node
     * @return Generator<int, string> Original participants in session admission order
     */
    public function participants(SignalHoldIndex $sessions, Closure $nodeAt): Generator
    {
        while (true) {
            $live = $sessions->candidateAfter($this->visited, $this->lastSlot, $this->routeRevision);
            $lost = $this->withdrawnSlots->successor($this->visited);
            if ($lost !== null && ($live === null || $lost < $live)) {
                $nodeId = $this->withdrawn[$lost];
                $this->visited = $lost;
                $this->withdrawnSlots->remove($lost);
                unset($this->withdrawn[$lost]);
                yield $nodeId;
            } elseif ($live !== null) {
                $this->visited = $live;
                yield $nodeAt($live);
            } else {
                return;
            }
        }
    }

    /**
     * @param SignalHoldIndex $slots Owned index of the remaining withdrawals
     * @param array<int, string> $withdrawn Remaining original node identities
     * @return Generator<int, int> Paid retirement without releasing the entire index in one dispatch
     */
    private static function retireWithdrawn(SignalHoldIndex $slots, array $withdrawn): Generator
    {
        while (($slot = $slots->successor(null)) !== null) {
            yield from FreezePayloadRetirement::portions(strlen($withdrawn[$slot]));
            $slots->remove($slot);
            unset($withdrawn[$slot]);
        }
    }
}
