<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Placement\NodeDrainEntry;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NodeDrainStateTest extends TestCase
{
    private const string SOURCE = 'source';
    private const string START = 'first-start';
    private const int BLOCK_REVISION = 4;
    private const string POLICY_TYPE = 'job';
    private const string OTHER_POLICY_TYPE = 'other-job';
    private const string NODE_DUTY = 'node-duty';
    private const string LEADER_DUTY = 'leader-duty';

    public function testKnownAbsenceDiffersFromAProvenEmptyDrain(): void
    {
        $state = new NodeDrainState(self::SOURCE, []);
        $unknown = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false);
        self::assertSame('unknown', $unknown->status);
        self::assertFalse($unknown->confirmed);
        self::assertNull($unknown->start);
        self::assertNull($unknown->mode);
        self::assertNull($unknown->revision);
        self::assertNull($unknown->version);
        self::assertNull($unknown->total);
        self::assertNull($unknown->moved);
        self::assertNull($unknown->remaining);
        self::assertNull($unknown->withdrawn);
        self::assertNull($unknown->nodeDuties);
        self::assertNull($unknown->leaderDuties);
        self::assertNull($unknown->reason);

        $state->confirmLocalContext(self::START, new NodePlacementModeState(NodePlacementMode::Blocked, self::BLOCK_REVISION));
        $absent = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false);
        self::assertSame('none', $absent->status);
        self::assertSame(0, $absent->version);
        self::assertTrue($absent->confirmed);
        self::assertSame(NodePlacementMode::Blocked->value, $absent->mode);
        self::assertEquals($absent, $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false));
        $this->assertRecordRefuses(fn () => $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 0, 0, 1));
        $this->assertRecordRefuses(fn () => $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 1, false));
        $started = $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        self::assertSame('in_progress', $started->status);
        self::assertSame(1, $started->version);
        self::assertNull($started->total);
        self::assertNull($started->moved);
        self::assertNull($started->remaining);
        self::assertNull($started->withdrawn);

        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 1, false, false));
        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 1, true, true));
        self::assertEquals($started, $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false));

        self::assertSame(2, $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 1, true, false));
        $complete = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false);
        self::assertSame('complete', $complete->status);
        self::assertSame(0, $complete->total);
        self::assertSame(0, $complete->moved);
        self::assertSame([], $complete->remaining);
        self::assertSame([], $complete->withdrawn);
        self::assertEquals($complete, $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false));
        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 2, true, false));
    }

    public function testVersionedReplacementAndRepeatedBeginKeepTheSameRecord(): void
    {
        $state = $this->blockedSource();
        $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        $pending = new NodeDrainEntry(self::POLICY_TYPE, 'a', null, NodeDrainEntry::PENDING, self::SOURCE);
        $pinned = new NodeDrainEntry(self::POLICY_TYPE, 'a', null, NodeDrainEntry::REMAINING, self::SOURCE, NodeDrainEntry::PINNED);
        self::assertSame(2, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 1, $pending));
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 1, $pinned));
        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 1, true, false));
        $this->assertRecordRefuses(fn () => $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 1, 0, 1));
        self::assertSame([$pending], $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 2, 0, 1));

        $state->confirmLocalContext(self::START, new NodePlacementModeState(NodePlacementMode::Blocked, self::BLOCK_REVISION));
        $repeat = $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        self::assertSame(2, $repeat->version);
        self::assertSame([$pending], $repeat->remaining);
        self::assertSame(3, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 2, $pinned));
        self::assertSame(4, $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 3, true, false));
        $partial = $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        self::assertSame(4, $partial->version);
        self::assertSame('partial', $partial->status);
        self::assertSame([$pinned], $partial->remaining);

        self::assertSame(5, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 4, $pending));
        self::assertSame('in_progress', $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false)->status);
        $this->assertInvalidArguments(fn () => $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 5, -1, 1));
        $this->assertInvalidArguments(fn () => $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 5, 0, 0));
    }

    public function testOnlyOneAddressCanBeMovingAgainstItsConfirmedSourceOrder(): void
    {
        $state = $this->blockedSource();
        $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        $firstOrder = new PlacementId('leader', 3, 1);
        $secondOrder = new PlacementId('leader', 3, 2);
        $firstMoving = new NodeDrainEntry(
            self::POLICY_TYPE, 'a', new PlacementId('leader', 3, 1), NodeDrainEntry::MOVING, self::SOURCE,
        );
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 1, $firstMoving));
        $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 1,
            new NodeDrainEntry(self::POLICY_TYPE, 'a', $firstOrder, NodeDrainEntry::PENDING, self::SOURCE));
        $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 2,
            new NodeDrainEntry(self::POLICY_TYPE, 'b', $secondOrder, NodeDrainEntry::PENDING, self::SOURCE));
        $wrongOrder = new NodeDrainEntry(self::POLICY_TYPE, 'a', $secondOrder, NodeDrainEntry::MOVING, self::SOURCE);
        $wrongHolder = new NodeDrainEntry(self::POLICY_TYPE, 'a', $firstOrder, NodeDrainEntry::MOVING, 'other');
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 3, $wrongOrder));
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 3, $wrongHolder));

        self::assertSame(4, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 3, $firstMoving));
        $secondMoving = new NodeDrainEntry(self::POLICY_TYPE, 'b', $secondOrder, NodeDrainEntry::MOVING, self::SOURCE);
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 4, $secondMoving));
        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 4, true, false));
        self::assertSame([$firstMoving], $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, 4, 0, 1));

        $moved = new NodeDrainEntry(self::POLICY_TYPE, 'a', null, NodeDrainEntry::MOVED, 'destination');
        self::assertSame(5, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 4, $moved));
        self::assertSame(6, $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 5, $secondMoving));
        $report = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false);
        self::assertSame([$secondMoving], $report->remaining);
        self::assertSame(1, $report->moved);
        $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 6,
            new NodeDrainEntry(self::POLICY_TYPE, 'b', null, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED));
        self::assertSame(8, $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, 7, true, false));
        self::assertSame('complete', $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false)->status);
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 8, $moved));
    }

    public function testReportBalancesUniquePolicyAddressesAndPreservesReasonsAndDuties(): void
    {
        $state = $this->blockedSource();
        $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        $pending = new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::PENDING, self::SOURCE);
        $pinned = new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::REMAINING, self::SOURCE, NodeDrainEntry::PINNED);
        $busy = new NodeDrainEntry(
            self::POLICY_TYPE, '0', null, NodeDrainEntry::REMAINING, self::SOURCE, NodeDrainEntry::BUSY, 1_798_000_000_000,
        );
        $withdrawn = new NodeDrainEntry(self::OTHER_POLICY_TYPE, '0', null, NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED);
        $moved = new NodeDrainEntry(self::POLICY_TYPE, 'done', null, NodeDrainEntry::MOVED, 'destination');
        $version = 1;
        foreach ([$pending, $busy, $withdrawn, $moved, $pinned] as $entry) {
            $version = $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, $version, $entry);
        }
        foreach ([self::NODE_DUTY, self::LEADER_DUTY] as $duty) {
            $entry = new NodeDrainEntry($duty, null, null, NodeDrainEntry::PENDING, self::SOURCE);
            $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, $version, $entry));
        }
        $version = $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, $version, true, false);
        $report = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, true);
        self::assertSame('partial', $report->status);
        self::assertNull($report->reason);
        self::assertSame(4, $report->total);
        self::assertSame(1, $report->moved);
        self::assertSame([$pinned, $busy], $report->remaining);
        self::assertSame('pinned', $report->remaining[0]->reason);
        self::assertSame('busy', $report->remaining[1]->reason);
        self::assertSame(1_798_000_000_000, $report->remaining[1]->busyUntilMs);
        self::assertSame([$withdrawn], $report->withdrawn);
        self::assertSame('canceled', $report->withdrawn[0]->reason);
        self::assertSame($report->total, $report->moved + count($report->remaining) + count($report->withdrawn));
        self::assertSame([self::NODE_DUTY], $report->nodeDuties);
        self::assertSame([self::LEADER_DUTY], $report->leaderDuties);
        self::assertSame([], $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false)->leaderDuties);
        self::assertSame([$pinned, $busy], $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, $version, 0, 2));
        self::assertSame([$withdrawn, $moved], $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, $version, 2, 2));

        $this->assertInvalidArguments(fn () => new NodeDrainEntry(' ', null, null, NodeDrainEntry::PENDING, null));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(self::POLICY_TYPE, null, null, 'unrecorded', null));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::MOVING, self::SOURCE));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::REMAINING, null));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::WITHDRAWN, null));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(
            self::POLICY_TYPE, null, null, NodeDrainEntry::PENDING, null, NodeDrainEntry::WAITING,
        ));
        $this->assertInvalidArguments(fn () => new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::REMAINING, self::SOURCE,
            NodeDrainEntry::PINNED, 1_798_000_000_000));
    }

    public function testOpeningInvalidatesLateUpdatesEvenIfTheNewRecordHasTheSameVersion(): void
    {
        $state = $this->blockedSource();
        $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false);
        $pending = new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::PENDING, self::SOURCE);
        $late = new NodeDrainEntry(self::POLICY_TYPE, null, null, NodeDrainEntry::MOVED, 'destination');
        $oldVersion = $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, 1, $pending);
        self::assertSame([$pending], $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false)->remaining);

        $state->confirmLocalContext(self::START, new NodePlacementModeState(NodePlacementMode::Open, self::BLOCK_REVISION + 1));
        $retired = $state->read(self::SOURCE, self::START, self::BLOCK_REVISION, false);
        self::assertSame('unknown', $retired->status);
        self::assertNull($retired->version);
        self::assertNull($retired->remaining);
        self::assertTrue($retired->confirmed);
        self::assertSame(NodePlacementMode::Open->value, $retired->mode);
        $refused = $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION + 1, 0, false);
        self::assertSame('refused', $refused->status);
        self::assertSame('node_refused', $refused->reason);
        self::assertNull($refused->total);
        self::assertSame('none', $state->read(self::SOURCE, self::START, self::BLOCK_REVISION + 1, false)->status);

        $newRevision = self::BLOCK_REVISION + 2;
        $mode = new NodePlacementModeState(NodePlacementMode::Blocked, $newRevision);
        $state->confirmLocalContext(self::START, $mode);
        self::assertSame('unknown', $state->begin(self::SOURCE, self::START, self::BLOCK_REVISION, 0, false)->status);
        $state->begin(self::SOURCE, self::START, $newRevision, 0, false);
        $newVersion = $state->put(self::SOURCE, self::START, $newRevision, 1, $pending);
        self::assertSame($oldVersion, $newVersion);
        $this->assertRecordRefuses(fn () => $state->put(self::SOURCE, self::START, self::BLOCK_REVISION, $oldVersion, $late));
        $this->assertRecordRefuses(fn () => $state->finish(self::SOURCE, self::START, self::BLOCK_REVISION, $oldVersion, true, false));
        $this->assertRecordRefuses(fn () => $state->entries(self::SOURCE, self::START, self::BLOCK_REVISION, $oldVersion, 0, 1));
        $this->assertRecordRefuses(fn () => $state->put('other-node', self::START, $newRevision, $newVersion, $late));
        self::assertFalse($state->read('other-node', self::START, $newRevision, false)->confirmed);
        $current = $state->read(self::SOURCE, self::START, $newRevision, false);
        self::assertSame($newVersion, $current->version);
        self::assertSame('in_progress', $current->status);
        self::assertSame([$pending], $current->remaining);
        self::assertSame(0, $current->moved);

        $state->confirmLocalContext('next-start', $mode);
        $previousStart = $state->read(self::SOURCE, self::START, $newRevision, false);
        self::assertSame('unknown', $previousStart->status);
        self::assertSame(NodePlacementMode::Blocked->value, $previousStart->mode);
        self::assertSame('none', $state->read(self::SOURCE, 'next-start', $newRevision, false)->status);
    }

    /** @return NodeDrainState Source with a confirmed block and a mixed agent catalog */
    private function blockedSource(): NodeDrainState
    {
        $source = new NodeDrainState(self::SOURCE, [
            self::POLICY_TYPE => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
            self::OTHER_POLICY_TYPE => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
            self::NODE_DUTY => [AgentRegistryKey::SCOPE => AgentScope::NODE],
            self::LEADER_DUTY => [AgentRegistryKey::PLACEMENT => AgentPlacement::LEADER],
        ]);
        $source->confirmLocalContext(self::START, new NodePlacementModeState(NodePlacementMode::Blocked, self::BLOCK_REVISION));

        return $source;
    }

    /** @param Closure $operation Record call that should fail */
    private function assertRecordRefuses(Closure $operation): void
    {
        try {
            $operation();
        } catch (ClusterException) {
            return;
        }
        self::fail('Expected the drain record to refuse the operation');
    }

    /** @param Closure $operation Call with invalid arguments */
    private function assertInvalidArguments(Closure $operation): void
    {
        try {
            $operation();
        } catch (InvalidArgumentException) {
            return;
        }
        self::fail('Expected the drain contract to reject invalid arguments');
    }
}
