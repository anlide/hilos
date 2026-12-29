<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\BrowserEntranceState;

/** Counts a single version as its pages arrive. The reader discards it on a failed continuation. */
final class NodeDrainSnapshot
{
    private int $moved = 0;

    /** @var list<NodeDrainEntry> Addresses still outstanding */
    private array $remaining = [];

    /** @var list<NodeDrainEntry> Confirmed cancellations */
    private array $withdrawn = [];

    /** @param list<NodeDrainEntry> $entries Next consecutive portion of this version */
    public function append(array $entries): void
    {
        foreach ($entries as $entry) {
            switch ($entry->state) {
                case NodeDrainEntry::MOVED:
                    $this->moved++;
                    break;
                case NodeDrainEntry::WITHDRAWN:
                    $this->withdrawn[] = $entry;
                    break;
                default:
                    $this->remaining[] = $entry;
            }
        }
    }

    /**
     * @param string $nodeId Source node
     * @param string $start Confirmed source process start
     * @param NodePlacementModeState $mode Confirmed placement mode
     * @param int $version Drain version
     * @param string $status Status read at that version
     * @param list<string> $nodeDuties Per-node duties
     * @param list<string> $leaderDuties Duties currently led by the source
     * @param ?BrowserEntranceState $browserEntrance State the source names for its browser entrance, null for none
     * @param ?int $browsers Browser connections the source still holds, null without an entrance state
     * @return NodeDrainReport Read or begin acknowledgement with the available counts
     */
    public function report(
        string $nodeId, string $start, NodePlacementModeState $mode, int $version, string $status, array $nodeDuties, array $leaderDuties,
        ?BrowserEntranceState $browserEntrance, ?int $browsers,
    ): NodeDrainReport {
        $total = $this->moved + count($this->remaining) + count($this->withdrawn);
        $counted = $total !== 0 || $status !== NodeDrainReport::IN_PROGRESS;
        return new NodeDrainReport($nodeId, $start, $mode->mode->value, $mode->revision, true, $version, $status,
            null, $counted ? $total : null, $counted ? $this->moved : null, $counted ? $this->remaining : null,
            $counted ? $this->withdrawn : null, $nodeDuties, $leaderDuties, $browserEntrance?->value, $browsers);
    }
}
