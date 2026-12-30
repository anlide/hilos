<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\PlacementId;
use PHPUnit\Framework\TestCase;

/** The array form of a drain report, as an inspection shows it. */
final class NodeDrainReportTest extends TestCase
{
    /** A field added to the report later has to be shown as well. */
    public function testTheArrayCarriesEveryFieldOfTheReportUnderItsOwnName(): void
    {
        $order = new PlacementId('leader', 3, 8);
        $busy = new NodeDrainEntry('job', '1', $order, NodeDrainEntry::REMAINING, 'source', NodeDrainEntry::BUSY, 321);
        $canceled = new NodeDrainEntry('job', '2', null, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED);
        $report = new NodeDrainReport('source', 'first-start', 'blocked', 4, true, 9, NodeDrainReport::PARTIAL, null,
            5, 3, [$busy], [$canceled], ['node-duty'], ['leader-duty'], 'leaving', 2);

        self::assertSame(array_keys(get_object_vars($report)), array_keys($report->toArray()));
        self::assertSame([
            'nodeId' => 'source', 'start' => 'first-start', 'mode' => 'blocked', 'revision' => 4, 'confirmed' => true,
            'version' => 9, 'status' => 'partial', 'reason' => null, 'total' => 5, 'moved' => 3,
            'remaining' => [[
                'agentType' => 'job', 'agentIndex' => '1',
                'placementId' => ['leaderNodeId' => 'leader', 'term' => 3, 'sequence' => 8],
                'state' => 'remaining', 'nodeId' => 'source', 'reason' => 'busy', 'busyUntilMs' => 321,
            ]],
            'withdrawn' => [[
                'agentType' => 'job', 'agentIndex' => '2', 'placementId' => null,
                'state' => 'withdrawn', 'nodeId' => null, 'reason' => 'canceled', 'busyUntilMs' => null,
            ]],
            'nodeDuties' => ['node-duty'], 'leaderDuties' => ['leader-duty'],
            'browserEntrance' => 'leaving', 'browsers' => 2,
        ], $report->toArray());
        self::assertSame('no_quorum', NodeDrainReport::refused('source', NodeDrainReport::NO_QUORUM)->toArray()['reason']);
    }

    /** Nothing known, nothing begun, nothing counted yet and nothing left are four different answers. */
    public function testAnUnknownAnAbsentAStartedAndAnEmptyDrainReadDifferently(): void
    {
        $state = new NodeDrainState('source', []);
        $read = static function () use ($state): array {
            $report = $state->read('source', 'first-start', 4, false)->toArray();
            return [$report['status'], $report['version'], $report['total'], $report['moved'], $report['remaining'], $report['withdrawn']];
        };

        self::assertSame(['unknown', null, null, null, null, null], $read());
        $state->confirmLocalContext('first-start', new NodePlacementModeState(NodePlacementMode::Blocked, 4));
        self::assertSame(['none', 0, 0, 0, [], []], $read());
        $state->begin('source', 'first-start', 4, 0, false);
        self::assertSame(['in_progress', 1, null, null, null, null], $read());
        $state->finish('source', 'first-start', 4, 1, true, false);
        self::assertSame(['complete', 2, 0, 0, [], []], $read());
    }
}
