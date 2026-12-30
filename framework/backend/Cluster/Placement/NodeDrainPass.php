<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Generator;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;

/** One leader's cursor over a source record. No counter here competes with the source. */
final class NodeDrainPass
{
    public int $version = 0;
    public bool $partial = false;
    public ?PeerNodeDrainDTO $request = null;
    public ?Generator $reading = null;
    public ?int $cursor = 0;
    public bool $retryRead = true;

    /** Whether the addresses of this pass are all known. Set by the walk itself: asking the inventory would start it. */
    public bool $collected = false;

    public ?PeerNodeDrainDTO $unconfirmed = null;
    public bool $awaitChange = false;

    /** Previous pass whose intentions may still match the entries read after a version change before Stop admission. */
    public ?self $beforeStop = null;

    public ?NodeDrainEntry $recovering = null;
    public bool $awaitingPicture = false;

    /** Whether the finish waits for the browsers still connected to the source's closed entrance. */
    public bool $awaitingBrowsers = false;

    public ?NodeDrainEntry $starting = null;
    public ?DrainPlacementSearch $selecting = null;
    public ?string $cleanupAddress = null;
    public ?DrainHostedProof $cleanupProof = null;
    public ?NodeDrainMove $move = null;
    public MoveEnd|MoveVerdict|null $end = null;

    /** @var ?Generator<int, null, void, bool> Retry precheck at the head of this source's queue */
    public ?Generator $destinationCheck = null;

    public ?string $checkingAddress = null;
    public bool $checkAgain = false;

    /** @var array<string, NodeDrainEntry> Confirmed source entries */
    public array $entries = [];

    /** @var array<string, NodeDrainEntry> Reservations to add before starting moves */
    public array $missing = [];

    /** @var array<string, true> Addresses awaiting their turn */
    public array $todo = [];

    /** @var array<string, true> Temporary obstacles for the next five-second wake */
    public array $timed = [];

    /** @var array<string, true> Due prefix kept apart from new obstacles encountered during its walk */
    public array $retry = [];

    /** @var array<string, true> Unsettled addresses awaiting an addressed change */
    public array $held = [];

    /** @var array<string, true> Confirmed returns and fresh opportunities to visit after the current pass */
    public array $nextPass = [];

    /** @var array<string, true> Addresses handed to the ordinary retry after a confirmed stop */
    public array $waiting = [];

    /** @var array<string, array<string, true>> Exclusions in that additional pass */
    public array $excluded = [];

    /**
     * @param string $nodeId Source node
     * @param int $term Issuing leader's term
     * @param string $start Source process start
     * @param int $revision Confirmed block revision
     * @param ?Generator $inventory Registry and hosted facts captured at admission
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly int $term,
        public readonly string $start,
        public readonly int $revision,
        public ?Generator $inventory,
    ) {
    }

    /** @param NodeDrainEntry $entry Newly observed address */
    public function discover(NodeDrainEntry $entry): void
    {
        $id = $entry->agentId();
        if (!$this->partial && !isset($this->entries[$id])) {
            $this->missing[$id] ??= $entry;
            $this->todo[$id] = true;
        }
    }

    /** @param NodeDrainEntry $entry One address from the source's read */
    public function includeEntry(NodeDrainEntry $entry): void
    {
        $id = $entry->agentId();
        unset($this->missing[$id], $this->todo[$id]);
        $this->entries[$id] = $entry;
        if ($entry->reason === NodeDrainEntry::WAITING && $entry->placementId !== null) {
            $this->waiting[$id] = true;
        }
        if ($this->partial) {
            return;
        }
        if ($entry->state === NodeDrainEntry::MOVING) {
            $this->recovering = $entry;
        } elseif ($entry->state === NodeDrainEntry::PENDING || $entry->reason === NodeDrainEntry::STATE_UNKNOWN
            || $entry->reason === NodeDrainEntry::INTERRUPTED || $entry->reason === NodeDrainEntry::WAITING) {
            $this->todo[$id] = true;
        }
    }
}
