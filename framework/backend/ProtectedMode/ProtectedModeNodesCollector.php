<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTableRow;

/** Projection of membership, registry names and the master's current-link transport inbox. */
final class ProtectedModeNodesCollector
{
    public const string REPORT_CURRENT = 'current';
    public const string REPORT_MISSING = 'missing';
    public const string REPORT_SILENT = 'silent';

    /** Own phases in which a leader left out of its own round (a direct window) has already gone quiet. */
    private const array LEADER_OUTSIDE_ROUND_QUIET_PHASES = [ProtectedModeRuntime::PHASE_VERIFYING, ProtectedModeRuntime::PHASE_ACTIVE];

    /**
     * Arrays here are infrastructure snapshots, not a second membership register.
     * Only the recognized leader's complete report in the current term describes a round.
     * A fresh report with no RT phase still leaves the node's phase fact missing.
     * A direct window leaves the leader out of the round it opened, so its own phase answers for it.
     *
     * @param list<string> $nodeIds Existing membership, including offline and slave nodes
     * @param list<string> $linkedNodeIds Reachable nodes, including the local process
     * @param array<string, PeerProtectedModeNodeReportDTO> $reports Reports from current links plus local self
     * @param ?string $leaderNodeId Recognized current leader, null when unknown
     * @param ?int $term Current consensus term, null without inspection
     * @return list<array<string, string|bool|null>> RT projection ordered by node name, then id
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public static function project(array $nodeIds, array $linkedNodeIds, array $reports, ?string $leaderNodeId, ?int $term): array
    {
        $linkedNodes = array_fill_keys($linkedNodeIds, true);
        $leader = $leaderNodeId !== null && $term !== null && isset($linkedNodes[$leaderNodeId])
            ? ($reports[$leaderNodeId] ?? null)
            : null;
        $round = $leader !== null && $leader->term === $term && $leader->pendingNodeIds !== null
            ? $leader
            : null;
        $participants = [];
        foreach ($round?->participants() ?? [] as $nodeId) {
            $participants[$nodeId] = true;
        }
        $knownNodes = array_fill_keys($nodeIds, true) + $participants;
        $pending = array_fill_keys($round?->pendingNodeIds ?? [], true);
        $names = Hilos::$rt?->hilosClusterNodes;

        $nodes = [];
        foreach ($knownNodes as $knownId => $_) {
            $nodeId = (string) $knownId;
            $linked = isset($linkedNodes[$nodeId]);
            $report = $linked ? ($reports[$nodeId] ?? null) : null;
            $nodes[] = [
                'nodeId' => $nodeId,
                HilosMaintenanceNodesTableRow::nodeName => $names[$nodeId]?->name ?? null,
                'phase' => $report?->phase,
                'quiesced' => match (true) {
                    $round === null => null,
                    isset($participants[$nodeId]) => !isset($pending[$nodeId]),
                    $nodeId === $leaderNodeId && in_array($report?->phase, self::LEADER_OUTSIDE_ROUND_QUIET_PHASES, true) => true,
                    default => null,
                },
                'isLeader' => $term !== null && $leaderNodeId === $nodeId,
                'isInitiator' => $round !== null && $round->initiatorNodeId === $nodeId,
                'reportState' => !$linked ? self::REPORT_SILENT
                    : ($report?->phase === null ? self::REPORT_MISSING : self::REPORT_CURRENT),
            ];
        }

        usort($nodes, static fn (array $first, array $second): int => strcmp(
            $first[HilosMaintenanceNodesTableRow::nodeName] ?? $first[HilosMaintenanceNodesTableRow::nodeId],
            $second[HilosMaintenanceNodesTableRow::nodeName] ?? $second[HilosMaintenanceNodesTableRow::nodeId],
        ) ?: strcmp($first[HilosMaintenanceNodesTableRow::nodeId], $second[HilosMaintenanceNodesTableRow::nodeId]));

        return $nodes;
    }
}
