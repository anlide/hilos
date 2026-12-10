<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Tables\ProtectedMode\HilosMaintenanceNodesTableRow;
use stdClass;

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
            $nodes[] = self::row($nodeId, $names[$nodeId]?->name ?? null, $linked, $report, $round, $term !== null && $leaderNodeId === $nodeId,
                isset($participants[$nodeId]), isset($pending[$nodeId]));
        }

        usort($nodes, static fn (array $first, array $second): int => strcmp(
            $first[HilosMaintenanceNodesTableRow::nodeName] ?? $first[HilosMaintenanceNodesTableRow::nodeId],
            $second[HilosMaintenanceNodesTableRow::nodeName] ?? $second[HilosMaintenanceNodesTableRow::nodeId],
        ) ?: strcmp($first[HilosMaintenanceNodesTableRow::nodeId], $second[HilosMaintenanceNodesTableRow::nodeId]));

        return $nodes;
    }

    /**
     * @param ClusterRegistry $registry Existing membership including offline nodes
     * @param Closure(string): bool $linked Current working route lookup
     * @param Closure(string): (?PeerProtectedModeNodeReportDTO) $reported Current link's complete report, or the local report
     * @param ?string $leaderId Recognized leader at the captured source basis
     * @param ?int $term Consensus term at that basis
     * @param Closure(Generator<int, ?int>): void $retire Schedules abandoned projection rows for release
     * @return Generator<int, int, mixed, array{list<array<string, string|bool|null>>, bool}> Sorted rows and readiness for a direct lift notice
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws InvalidFormatException When an installed name is not text
     */
    public static function prepare(
        ClusterRegistry $registry, Closure $linked, Closure $reported, ?string $leaderId, ?int $term, Closure $retire,
    ): Generator {
        yield 0;
        $round = $leaderId !== null && $term !== null && $linked($leaderId) ? $reported($leaderId) : null;
        if ($round?->term !== $term || $round?->hasPendingList() !== true) {
            $round = null;
        }
        $liftReady = $round === null;
        $names = Hilos::$rt?->hilosClusterNodes;
        $owner = new stdClass();
        FreezePayloadRetirement::bind($owner, $retire);
        $rows = [];
        $sorted = [];
        try {
            foreach (self::candidates($registry, $round) as $nodeId) {
                yield 0;
                if ($nodeId === null) {
                    continue;
                }
                yield from FreezePayloadRetirement::portions(strlen($nodeId));
                $live = $linked($nodeId);
                $report = $live ? $reported($nodeId) : null;
                if ($report?->phase !== null && $report->phase !== ProtectedModeRuntime::PHASE_INACTIVE) {
                    $liftReady = false;
                }
                $name = $names[$nodeId]?->nameValue();
                if ($name instanceof RtRowValues) {
                    $name = yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::readRow($name->reader()));
                }
                [$participant, $pending] = $round === null ? [false, false] : yield from $round->inspectNode($nodeId);
                $rows[] = self::row($nodeId, $name, $live, $report, $round, $term !== null && $leaderId === $nodeId,
                    $participant, $pending);
            }
            $length = count($rows);
            for ($width = 1; $width < $length; $width *= 2) {
                for ($start = 0; $start < $length; $start += 2 * $width) {
                    $middle = min($start + $width, $length);
                    $end = min($middle + $width, $length);
                    $left = $start;
                    $right = $middle;
                    while ($left < $middle || $right < $end) {
                        yield 0;
                        $first = $right >= $end || ($left < $middle && (yield from self::order($rows[$left], $rows[$right])) <= 0);
                        $at = $first ? $left++ : $right++;
                        $sorted[] = $rows[$at];
                        unset($rows[$at]);
                    }
                }
                $rows = $sorted;
                $sorted = [];
            }
            $result = $rows;
            $rows = [];
            return [$result, $liftReady];
        } finally {
            FreezePayloadRetirement::release($owner, $rows, $sorted);
        }
    }

    /**
     * @param ClusterRegistry $registry Existing membership including offline nodes
     * @param ?PeerProtectedModeNodeReportDTO $round Current authoritative round
     * @return Generator<int, ?string> Registry members and the additional members of the round
     */
    private static function candidates(ClusterRegistry $registry, ?PeerProtectedModeNodeReportDTO $round): Generator
    {
        foreach ($registry->visitNodes() as $node) {
            yield $node->nodeId;
        }
        foreach ($round?->participants() ?? [] as $nodeId) {
            yield null;
            if ($registry->node($nodeId) === null) {
                yield $nodeId;
            }
        }
    }

    /**
     * @param string $id Registry or roster node id
     * @param ?string $name Committed runtime display name
     * @param bool $linked Whether its exact working route exists
     * @param ?PeerProtectedModeNodeReportDTO $report Phase fact of that route
     * @param ?PeerProtectedModeNodeReportDTO $round Recognized leader's complete report for the current term
     * @param bool $leader Whether this row is the recognized leader
     * @param bool $participant Whether it belongs to the authoritative roster
     * @param bool $pending Whether the round still waits for it
     * @return array<string, string|bool|null> One row in the existing RT contract
     */
    private static function row(
        string $id, ?string $name, bool $linked, ?PeerProtectedModeNodeReportDTO $report, ?PeerProtectedModeNodeReportDTO $round,
        bool $leader, bool $participant, bool $pending,
    ): array {
        return [
            'nodeId' => $id,
            HilosMaintenanceNodesTableRow::nodeName => $name,
            'phase' => $report?->phase,
            'quiesced' => match (true) {
                $round === null => null,
                $participant => !$pending,
                $leader && in_array($report?->phase, self::LEADER_OUTSIDE_ROUND_QUIET_PHASES, true) => true,
                default => null,
            },
            'isLeader' => $leader,
            'isInitiator' => $round !== null && $round->initiatorNodeId === $id,
            'reportState' => !$linked ? self::REPORT_SILENT : ($report?->phase === null ? self::REPORT_MISSING : self::REPORT_CURRENT),
        ];
    }

    /**
     * @param array<string, string|bool|null> $first One projected row
     * @param array<string, string|bool|null> $second Another projected row
     * @return Generator<int, int, mixed, int> Name order, breaking ties by node id, over paid text slices
     */
    private static function order(array $first, array $second): Generator
    {
        $firstId = $first[HilosMaintenanceNodesTableRow::nodeId];
        $secondId = $second[HilosMaintenanceNodesTableRow::nodeId];
        return (yield from FreezeScannedText::order(
            $first[HilosMaintenanceNodesTableRow::nodeName] ?? $firstId, $second[HilosMaintenanceNodesTableRow::nodeName] ?? $secondId,
        )) ?: (yield from FreezeScannedText::order($firstId, $secondId));
    }
}
