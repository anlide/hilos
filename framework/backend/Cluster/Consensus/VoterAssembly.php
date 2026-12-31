<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Hilos\Cluster\Peer\Topic\MembershipVoting;
use InvalidArgumentException;

/** Result of comparing the initial list with its directly observed masters and their saved pairs. */
final readonly class VoterAssembly
{
    /**
     * @param ?VoterSetRecord $record First record to keep or save, once every live pair agrees
     * @param list<string> $missing Initial masters without a usable direct observation
     * @param list<string> $unsaved Observed initial masters that still need to save
     * @param list<string> $mismatched Masters implicated in differing names, pairs or a reported conflict
     */
    private function __construct(
        public ?VoterSetRecord $record,
        public array $missing,
        public array $unsaved,
        public array $mismatched,
    ) {
    }

    /**
     * @param string $localNodeId Master making the comparison
     * @param MembershipVoting $local Its own file and normalized initial list
     * @param array<string, list<MembershipVoting>> $peers Separate handshake and topic facts from each direct master
     * @return self Progress of the comparison before any disk write
     * @throws InvalidArgumentException When a local or accepted file identity cannot form a voter pair
     */
    public static function inspect(string $localNodeId, MembershipVoting $local, array $peers): self
    {
        $peers[$localNodeId] = [$local];
        $missing = [];
        $unsaved = [];
        $mismatched = [];
        $files = [];
        $proofs = [];
        $names = $local->initialVoters;
        foreach ($names as $nodeId) {
            $reports = $peers[$nodeId] ?? [];
            if ($reports === []) {
                $missing[] = $nodeId;
                continue;
            }
            $files[$nodeId] = $reports[0]->fileId;
            $saved = false;
            foreach ($reports as $report) {
                $initial = $report->initialVoters;
                sort($initial, SORT_STRING);
                if ($initial !== $names || $report->state === MembershipVoting::STATE_CONFLICT) {
                    $mismatched[$nodeId] = true;
                }
                if ($report->initialPairs !== null) {
                    $proofs[] = [$nodeId, $report->initialPairs];
                    $saved = $saved || $report->state === MembershipVoting::STATE_INITIAL;
                }
            }
            if (!$saved) {
                $unsaved[] = $nodeId;
            }
        }

        foreach ($proofs as [$source, $pairs]) {
            if (array_column($pairs, 'nodeId') !== $names) {
                $mismatched[$source] = true;
                continue;
            }
            foreach ($pairs as $pair) {
                $files[$pair->nodeId] ??= $pair->fileId;
                if ($files[$pair->nodeId] !== $pair->fileId) {
                    $mismatched[$source] = true;
                    $mismatched[$pair->nodeId] = true;
                }
            }
        }

        $owners = [];
        foreach ($files as $nodeId => $fileId) {
            if (isset($owners[$fileId])) {
                $mismatched[$owners[$fileId]] = true;
                $mismatched[$nodeId] = true;
            }
            $owners[$fileId] = $nodeId;
        }
        $mismatched = array_map(strval(...), array_keys($mismatched));
        sort($mismatched, SORT_STRING);
        $record = $missing === [] && $mismatched === [] ? new VoterSetRecord(
            0,
            VoterSetRecord::FIRST_RECORD_NUMBER,
            array_map(static fn (string $nodeId): VoterPair => new VoterPair($nodeId, $files[$nodeId]), $names),
            null,
        ) : null;
        return new self($record, $missing, $unsaved, $mismatched);
    }
}
