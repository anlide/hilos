<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Generator;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeSyncedDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicCopy;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtSyncSink;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeSyncScheduler;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamEncoder;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Tests\Unit\Runtime\EmptyTestRtContext;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

/** Membership publications on the real session handshake, writer and receive paths. */
final class PeerMembershipTopicTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;

    /** Start two isolated node contexts for the real peer endpoints. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(self::WINDOW_PART_BYTES);
        $this->network->addNode('a');
        $this->network->addNode('b');
    }

    /** Release the network and restore the process environment. */
    protected function tearDown(): void
    {
        $this->network->close();
    }

    /** Both ends take an initial picture, including on a fresh generation of the same process. */
    public function testFreshSessionStartsWithSnapshotAndTheJoinerReceivesItsOwnEntry(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        foreach (['a' => 'b', 'b' => 'a'] as $owner => $receiver) {
            $frames = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($owner));
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[1]);
            self::assertSame(1, $frames[1]->version);
            self::assertSame([$owner], array_column($frames[1]->picture->nodes, 'nodeId'));
            self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[2]);
            self::assertSame(2, $frames[2]->version);
            self::assertSame($receiver, $frames[2]->change->value->nodeId);
            self::assertTrue($this->copy($receiver, $owner)->fresh);
            self::assertSame(2, $this->copy($receiver, $owner)->version);
        }

        $copy = $this->copy('b', 'a');
        $generation = $this->session('b', 'a');
        $this->network->within('b', static fn () => $generation->session->end(PeerSessionEndReason::PeerEnded));
        self::assertFalse($copy->fresh);
        $this->network->run();
        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($generation, $this->session('b', 'a'));
        self::assertSame($generation->remoteStart, $this->session('b', 'a')->remoteStart);
        $frames = $this->topicFrames($next, 'a');
        self::assertCount(1, $frames);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        self::assertSame(2, $frames[0]->version);
        self::assertTrue($copy->fresh);
    }

    /** Leadership changes made between writers arrive on the resumed session. */
    public function testResumeDeliversEveryVersionOnceAndInOrderWithoutANewSnapshot(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $copy = $this->copy('b', 'a');
        $first->cut();
        $this->network->run();
        self::assertTrue($copy->fresh);
        $server = $this->network->server('a');
        $this->network->within('a', static function () use ($server): void {
            $server->publishLeadership(1, true);
            $server->publishLeadership(2, false);
        });
        self::assertSame(2, $copy->version);
        $next = $this->network->link('a', 'b');
        $this->network->run();
        $frames = $this->topicFrames($next, 'a');
        self::assertSame([3, 4], array_column($frames, 'version'));
        self::assertEquals(new MembershipLeadershipClaim(1, true), $frames[0]->change->value);
        self::assertEquals(new MembershipLeadershipClaim(2, false), $frames[1]->change->value);
        self::assertSame(4, $copy->version);
        self::assertEquals($frames[1]->change->value, $copy->picture->leadership);
    }

    /** C already knows B's new identity while A still waits for B to return. */
    public function testThirdPartyRenameAcrossACutWaitsForTheNodesOwnSession(): void
    {
        $this->network->addNode('c');
        $direct = $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->link('b', 'c');
        $this->network->run();
        $direct->cut();
        $this->network->run();
        $this->network->membership('a')->joined = [];
        $this->renameB('New name', publish: true);
        $this->network->run();
        $entries = array_column($this->copy('a', 'c')->picture->nodes, 'name', 'nodeId');
        self::assertSame('New name', $entries['b']);
        self::assertSame('Node b', $this->registeredName('a', 'b'));
        self::assertSame([], $this->network->membership('a')->joined);
        $next = $this->network->link('a', 'b');
        $this->network->run();
        $welcome = PeerDTO::fromWire($next->deliveredFrames('b')[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        self::assertSame(['render'], $welcome->capabilities);
        self::assertSame('New name', $this->registeredName('a', 'b'));
        self::assertSame(['b'], $this->network->membership('a')->joined);
    }

    /** The replacement handshake supplies a new first-hand name without starting a generation. */
    public function testReplacingALiveWriterPublishesTheNameSuppliedByItsHandshake(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $original = $this->session('a', 'b');
        $this->renameB('Name at replacement', publish: false);
        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($original, $this->session('a', 'b'));
        $frames = $this->topicFrames($next, 'a');
        self::assertCount(1, $frames);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[0]);
        self::assertSame(3, $frames[0]->version);
        self::assertSame('Name at replacement', $frames[0]->change->value->name);
        self::assertSame('Name at replacement', $this->registeredName('a', 'b'));
    }

    public function testLosingQuorumDuringCandidacyLeavesTheSurvivingMasterWithoutAVoteRequest(): void
    {
        $this->network->addNode('c');
        $this->network->link('a', 'b');
        $this->network->run();
        $surviving = $this->network->link('a', 'c');
        $this->network->run();
        $observer = $this->createMock(LeadershipObserver::class);
        $observer->expects(self::never())->method('onBecameLeader');
        $coordinator = $this->coordinator('a', ['a', 'b', 'c', 'd', 'e'], 3, $observer);
        $voter = $this->session('a', 'b');
        $this->network->within('a', static function () use ($coordinator, $voter): void {
            $coordinator->tick(1000.0);
            self::assertTrue($voter->session->attach($voter->writer()->writeSessionEnvelope(...), $voter->session->writtenThrough(),
                static fn (PeerSession $sending) => $sending->end(PeerSessionEndReason::PeerEnded)));
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        self::assertSame(PeerSessionEndReason::PeerEnded, $voter->session->endReason());
        self::assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        self::assertFalse($coordinator->hasQuorum());
        $frames = $this->topicFrames($surviving, 'a');
        self::assertSame([2, 3, 4], array_column($frames, 'version'));
        self::assertEquals(new MembershipLeadershipClaim(1, false), $frames[2]->change->value);
        self::assertTrue($this->copy('c', 'a')->fresh);
        self::assertNotContains(PeerRequestVoteDTO::MESSAGE_TYPE, array_map(
            static fn (string $line): string => PeerDTO::fromWire($line)->getType(), $surviving->deliveredFrames('a'),
        ));
    }

    /** A synchronous session end withdraws the deciding vote during fan-out to two recipients. */
    public function testLosingTheVotingSessionDuringVictoryPublishesTheLossBeforeAnyRebuild(): void
    {
        $this->network->addNode('s', NodeRole::Slave);
        $this->network->link('a', 'b');
        $this->network->run();
        $surviving = $this->network->link('a', 's');
        $this->network->run();
        $observer = $this->createMock(LeadershipObserver::class);
        $observer->expects(self::never())->method('onBecameLeader');
        $observer->expects(self::once())->method('onLostLeadership')->with(1);
        $coordinator = $this->coordinator('a', ['a', 'b', 'c'], 2, $observer);
        $this->network->within('a', static function () use ($coordinator): void {
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        $session = $this->session('a', 'b');
        $this->network->within('a', static function () use ($coordinator, $session): void {
            // The voting peer ends its generation on the offer of the victory. The other peer stays connected.
            self::assertTrue($session->session->attach($session->writer()->writeSessionEnvelope(...), $session->session->writtenThrough(),
                static fn (PeerSession $sending) => $sending->end(PeerSessionEndReason::PeerEnded)));
            $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
        });
        $this->network->run();
        self::assertFalse($coordinator->amLeader());
        self::assertSame(PeerSessionEndReason::PeerEnded, $session->session->endReason());
        $frames = array_slice($this->topicFrames($surviving, 'a'), -2);
        self::assertSame([5, 6], array_column($frames, 'version'));
        self::assertEquals(new MembershipLeadershipClaim(1, true), $frames[0]->change->value);
        self::assertEquals(new MembershipLeadershipClaim(1, false), $frames[1]->change->value);
        self::assertTrue($this->copy('s', 'a')->fresh);
    }

    /** @param string $failureSource Which callback raises while admitting the victory */
    #[TestWith(['stream close'])]
    #[TestWith(['entropy'])]
    #[TestWith(['writer after end'])]
    public function testWinningVoteWhenASlaveSessionEndsDuringPublication(string $failureSource): void
    {
        $close = $failureSource === 'entropy' ? new RandomException('Entropy unavailable') : new PeerTransportException('Stream wake failed');
        $observer = $this->createMock(LeadershipObserver::class);
        $observer->expects($failureSource === 'stream close' ? self::once() : self::never())->method('onBecameLeader')->with(1);
        [$coordinator, $surviving, $slave] = $this->campaignWithSlave($observer, $close);
        $server = $this->network->server('a');
        $writer = new PeerTransportException('Writer failed after session end');
        $reports = [];
        $sink = $this->createStub(ContainedFailureSink::class);
        $sink->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reports): void {
            $reports[] = $report->failure;
        });
        $server->setContainedFailureSink($sink);
        $this->network->within('a', static function () use ($slave, $coordinator, $failureSource, $close, $writer): void {
            self::assertTrue($slave->session->attach($slave->writer()->writeSessionEnvelope(...), $slave->session->writtenThrough(),
                static function (PeerSession $sending) use ($failureSource, $writer): void {
                    $sending->end(PeerSessionEndReason::PeerEnded);
                    if ($failureSource === 'writer after end') {
                        throw $writer;
                    }
                }));
            try {
                $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
                self::assertSame('stream close', $failureSource);
            } catch (RandomException $fatal) {
                self::assertSame($close, $fatal);
            } catch (ClusterException $failure) {
                self::assertSame('writer after end', $failureSource);
                self::assertSame($writer, $failure->getPrevious());
            }
        });
        self::assertSame(PeerSessionEndReason::PeerEnded, $slave->session->endReason());
        self::assertSame($failureSource === 'entropy' ? [] : [$close], $reports);
        self::assertTrue($coordinator->amLeader());
        $this->network->run();
        $frames = $this->topicFrames($surviving, 'a');
        self::assertSame([2, 3, 4, 5], array_column($frames, 'version'));
        self::assertEquals(new MembershipLeadershipClaim(1, true), $this->copy('b', 'a')->picture->leadership);
    }

    /**
     * @param bool $creditFails Whether another callback in the same RT turn raises first
     * @param bool $entropyFails Whether the closing stream encounters an entropy refusal
     */
    #[TestWith([false, false], 'stream close')]
    #[TestWith([true, false], 'earlier credit failure')]
    #[TestWith([false, true], 'entropy at stream close')]
    #[TestWith([true, true], 'credit failure before entropy at stream close')]
    public function testDeferredLeadershipClaimEndsTheFullSlaveSession(bool $creditFails, bool $entropyFails): void
    {
        $close = $entropyFails ? new RandomException('Entropy unavailable') : new PeerTransportException('Stream wake failed');
        $observer = $this->createMock(LeadershipObserver::class);
        $observer->expects(self::once())->method('onBecameLeader')->with(1);
        [$coordinator, $surviving, $slave] = $this->campaignWithSlave($observer, $close);
        $copy = $this->copy('a', 's');
        $server = $this->network->server('a');
        $sink = $this->createMock(ContainedFailureSink::class);
        $sink->expects($entropyFails ? self::never() : self::once())->method('reportContainedFailure')->with(
            self::callback(static fn (ContainedFailure $report): bool => $report->unit === MasterFailureUnit::CONNECTION
                && $report->address === $server->getServerName() && $report->failure === $close),
        );
        $server->setContainedFailureSink($sink);
        $credit = new PeerTransportException('Credit callback failed');
        $this->network->within('a', function () use ($coordinator, $slave, $creditFails, $entropyFails, $credit, $close): void {
            $stream = $slave->rtSyncStream();
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'a');
            while ($stream->pump(new RtWorkBudget())) {
            }
            if ($creditFails) {
                $stream->writeInTurn(static fn () => throw $credit);
            }
            $fact = $this->fact('window');
            $packed = str_pad($fact->toJson(), PeerSession::RESEND_LIMIT_BYTES);
            self::assertSame(PeerSendAdmission::Accepted, $slave->session->send($packed, $fact->getType()));
            self::assertSame(PeerSendAdmission::Accepted, $slave->session->send($packed, $fact->getType()));
            $position = $slave->session->nextPosition();
            $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
            self::assertSame($position, $slave->session->nextPosition());
            self::assertNull($slave->session->endReason());
            self::assertTrue($coordinator->amLeader());

            $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
            $expected = $entropyFails ? $close : ($creditFails ? $credit : null);
            try {
                while ($stream->pump(new RtWorkBudget())) {
                }
                self::assertNull($expected);
            } catch (PeerTransportException | RandomException $failure) {
                self::assertSame($expected, $failure);
            }
        });
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $slave->session->endReason());
        self::assertFalse($copy->fresh);
        $this->network->run();
        self::assertTrue($coordinator->hasQuorum());
        self::assertTrue($coordinator->amLeader());
        self::assertSame([2, 3, 4, 5], array_column($this->topicFrames($surviving, 'a'), 'version'));
        self::assertEquals(new MembershipLeadershipClaim(1, true), $this->copy('b', 'a')->picture->leadership);
    }

    /** A slave learns from each master's own session, even before it hosts any work. */
    public function testIdleSlaveFollowsTheHighestFreshClaimAndAnnouncesItsTermAfterSessionEnd(): void
    {
        $leadership = $this->startSlave();
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $this->network->within('a', static fn () => $a->publishLeadership(4, true));
        $this->network->link('a', 'b');
        $this->network->run();
        $this->network->link('b', 's');
        $this->network->run();
        self::assertContains('a', array_column($this->copy('s', 'b')->picture->nodes, 'nodeId'));
        self::assertNull($leadership->leaderId());
        self::assertSame(0, $leadership->term());
        $this->network->link('a', 's');
        $this->network->run();
        self::assertSame('a', $leadership->leaderId());
        self::assertSame(4, $leadership->term());
        self::assertFalse($leadership->amLeader());
        self::assertFalse($leadership->hasQuorum());
        self::assertFalse($leadership->leaderWebSocketOpen());
        $inspection = $this->network->within('s', static fn () => Hilos::$cluster->inspect());
        self::assertSame('a', $inspection[ClusterCommandConstants::FIELD_LEADER_ID]);
        self::assertNull($inspection[ClusterCommandConstants::FIELD_TERM]);

        $this->network->within('b', static fn () => $b->publishLeadership(5, false));
        $this->network->run();
        self::assertNull($leadership->leaderId());
        self::assertSame(5, $leadership->term());
        $this->network->within('b', static fn () => $b->publishLeadership(5, true));
        $this->network->run();
        self::assertSame('b', $leadership->leaderId());
        $held = $this->session('s', 'b');
        $this->network->within('s', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        self::assertNull($leadership->leaderId());
        self::assertSame(5, $leadership->term());
        self::assertTrue($this->copy('s', 'a')->fresh);

        $this->network->addNode('c');
        $pipe = $this->network->link('c', 's');
        $this->network->run();
        $welcome = PeerDTO::fromWire($pipe->deliveredFrames('s')[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        self::assertSame(5, $welcome->knownTerm);
    }

    public function testReturningLeaderSynchronizesAnActiveFreezeAfterItsQueuedClaim(): void
    {
        $executor = new NativePlacementExecutor();
        $placement = $this->startHostingSlave($executor);
        $a = $this->network->server('a');
        $s = $this->network->server('s');
        $this->network->link('a', 'b');
        $pipe = $this->network->link('a', 's');
        $this->network->link('b', 's');
        $this->network->run();
        $coordinator = $this->coordinator('a', ['a', 'b'], 2, $this->createStub(LeadershipObserver::class));
        $this->network->within('a', static function () use ($coordinator, $a): void {
            Hilos::$cluster->registerLeadership($coordinator);
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
            $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
            $a->request('s', new PeerPlaceAgentDTO('render', '9', new PlacementId('a', 1, 1)), static function (): void {});
        });
        $this->network->run();
        self::assertSame([['render', '9']], $executor->executed);
        $this->network->within('b', fn () => $this->network->server('b')->publishLeadership(2, false));
        $this->network->run();
        self::assertNull($this->network->within('s', $placement->knownLeaderId(...)));

        $this->acceptRtWrites('s');
        $target = new PeerProtectedModeSyncDTO('adopted', ProtectedModeRuntime::PHASE_ACTIVE, ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            new ProtectedModeQuiesceData('restore', 'backup', null, 'a', null, 'generation'), true, [], [], 0, []);
        $follower = $this->createMock(ProtectedModeCoordinator::class);
        $follower->expects(self::once())->method('onSync')->with('a', $target)->willReturnCallback(
            static fn (string $leader, PeerProtectedModeSyncDTO $frame) => $s->sendProtectedModeSynced($leader, $frame->syncId, $frame->phase),
        );
        $s->registerProtectedMode($follower);
        $leader = $this->createMock(ProtectedModeCoordinator::class);
        $leader->expects(self::once())->method('onSynced')->with('s', new PeerProtectedModeSyncedDTO($target->syncId, $target->phase));
        $a->registerProtectedMode($leader);
        $held = $this->session('a', 's');
        $pipe->hold('s');
        $this->network->within('a', static function () use ($held, $coordinator, $a, $target): void {
            $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'a');
            $coordinator->noteTermSeen(2, 'b');
            $coordinator->tick(1003.0);
            $coordinator->tick(1005.0);
            $coordinator->onVoteReply(new PeerVoteReplyDTO(3, true, 'b'));
            self::assertTrue($coordinator->amLeader());
            $position = $held->session->nextPosition();
            $a->sendProtectedModeSync('s', $target);
            self::assertSame($position, $held->session->nextPosition());
        });
        $this->network->run();
        self::assertNull($this->network->within('s', $placement->knownLeaderId(...)));
        $pipe->release('s');
        $this->network->run();
        self::assertEquals(new MembershipLeadershipClaim(3, true), $this->copy('s', 'a')->picture->leadership);
        self::assertTrue($this->network->within('s', static fn () => $s->isProtectedModeSyncCurrent('a', $target->syncId)));
    }

    /** @param bool $direct Whether Lift precedes the leader's first local phase change */
    #[TestWith([false], 'active freeze')]
    #[TestWith([true], 'direct verification window')]
    public function testLiftReachesTheSlaveBeforeCreditReleasesTheOldSnapshot(bool $direct): void
    {
        $leaderRt = new EmptyTestRtContext();
        $slaveRt = new EmptyTestRtContext();
        $this->network->addNode('leader', rt: $leaderRt);
        $leadership = $this->startSlave($slaveRt);
        $a = $this->network->server('leader');
        $s = $this->network->server('s');
        $pipe = $this->network->link('leader', 's');
        $this->acceptRtWrites('s');
        $consensus = $this->coordinator('leader', ['leader'], 1, $this->createStub(LeadershipObserver::class));
        $this->network->within('leader', static function () use ($consensus): void {
            Hilos::$cluster->registerLeadership($consensus);
            $consensus->tick(1000.0);
            $consensus->tick(1002.0);
        });
        $this->network->run();
        self::assertSame('leader', $leadership->leaderId());
        $held = $this->session('leader', 's');
        $pipe->hold('s');

        $follower = $this->createMock(ProtectedModeExecutor::class);
        $follower->expects(self::never())->method('enterActivating');
        $follower->expects(self::once())->method('enterInactive')->willReturnCallback(
            static fn () => Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive(),
        );
        $slave = new ClusterProtectedMode('s', $s, $follower);
        $s->registerProtectedMode($slave);
        $executor = $this->createStub(ProtectedModeExecutor::class);
        $executor->method('enterDeactivating')->willReturnCallback(
            static fn () => Hilos::$rt->hilosProtectedModeRuntime->actions->enterDeactivating(),
        );
        $executor->method('enterInactive')->willReturnCallback(function () use ($pipe, $slaveRt, $slave, $direct): void {
            // Deliver Lift and then its peer's ordinary credit before the leader finishes the release.
            $this->network->run();
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $slaveRt->hilosProtectedModeRuntime->phase);
            if (!$direct) {
                $this->network->within('s', $slave->onRosterResumed(...));
            }
            $pipe->release('s');
            $this->network->run();
            self::assertNotContains(PeerProtectedModeSyncDTO::MESSAGE_TYPE, array_map(
                static fn (string $wire): string => PeerDTO::fromWire($wire)->getType(), $pipe->deliveredFrames('leader'),
            ));
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive();
        });
        $leader = new ClusterProtectedMode('leader', $a, $executor);
        $a->registerProtectedMode($leader);
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $freeze = new ProtectedModeQuiesceData('restore', 'backup', null, 'leader', null, 'generation');
            foreach (['leader', 's'] as $node) {
                $this->network->within($node, static function () use ($freeze, $direct): void {
                    Hilos::$rt->mountFeatureRuntime([]);
                    $actions = Hilos::$rt->hilosProtectedModeRuntime->actions;
                    if ($direct) {
                        $actions->enterVerificationWindow($freeze, null);
                    } else {
                        $actions->enterActivating($freeze, null);
                        $actions->enterActive();
                    }
                });
            }
            $this->network->within('leader', static function () use ($held, $leader, $a): void {
                $leader->onBecameLeader();
                $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row',
                    ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'leader');
                Hilos::$cluster->registry()->merge(NodeIdentity::of('leader', 'Renamed leader', NodeRole::Master, []), true, microtime(true));
                $a->announceLocalNode();
                self::assertTrue($held->waitsForPlacementTurn());
                $position = $held->session->nextPosition();
                $leader->onSlaveConnected('s');
                self::assertSame($position, $held->session->nextPosition());
                $leader->onDisable('leader', 'backup', null);
                self::assertFalse($held->waitsForPlacementTurn());
                $leader->tickSlaveSync(time());
            });
            $this->network->run();
            $syncs = array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('leader')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerProtectedModeSyncDTO));
            self::assertCount(1, $syncs);
            self::assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $syncs[0]->phase);
            $acks = array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('s')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerProtectedModeSyncedDTO));
            self::assertEquals([new PeerProtectedModeSyncedDTO($syncs[0]->syncId, $syncs[0]->phase)], $acks);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
    }

    /** Losing a version retires the leader while the same peer session remains live. */
    public function testMembershipVersionGapClearsLeadershipAndKeepsTheObservedFloor(): void
    {
        $leadership = $this->startSlave();
        $master = $this->network->server('a');
        $this->network->within('a', static fn () => $master->publishLeadership(7, true));
        $this->network->link('a', 's');
        $this->network->run();
        self::assertSame('a', $leadership->leaderId());
        $copy = $this->copy('s', 'a');
        $wakes = 0;
        $sync = $this->createStubForIntersectionOfInterfaces([ProtectedModeCoordinator::class, ProtectedModeSyncScheduler::class]);
        $sync->method('noteSlaveSyncChanged')->willReturnCallback(static function () use (&$wakes): void {
            ++$wakes;
        });
        $this->network->server('s')->registerProtectedMode($sync);
        $gap = new PeerTopicChangeDTO($copy->topic, $copy->version + 2, new MembershipChange(new MembershipLeadershipClaim(8, true)));
        $this->network->within('a', static fn () => $master->sendToNode('s', $gap));
        $this->network->run();
        self::assertFalse($copy->fresh);
        self::assertSame(1, $wakes);
        self::assertNull($leadership->leaderId());
        self::assertSame(7, $leadership->term());
    }

    /** A view can arrive before its master's claim. One publication suffices. */
    public function testMembershipConfirmsAnIdleSlavesEarlyViewWithoutAnotherView(): void
    {
        $this->startSlave();
        $pipe = $this->network->link('a', 's');
        $this->network->run();
        $master = $this->network->server('a');
        $placement = $this->network->within('s', static fn () => Hilos::$cluster->placement());
        $loop = new EventLoop();
        try {
            $this->network->within('s', static fn () => $placement->attachEventLoop($loop));
            $snapshot = new PlacementSnapshot('a', 2, 1, []);
            $view = new PeerPlacementViewDTO('a', [], $snapshot);
            $this->network->within('a', static fn () => $master->sendToNode('s', $view));
            $this->network->run();
            self::assertNull($placement->placementSnapshot());
            self::assertFalse($placement->hasReadyWork());
            $this->network->within('a', static fn () => $master->publishLeadership(2, true));
            $this->network->within('a', $this->session('a', 's')->writer()->write(...));
            $this->network->within('s', $this->session('s', 'a')->writer()->read(...));
            self::assertTrue($placement->hasReadyWork());
            $this->network->within('s', $placement->dispatchReady(...));
            self::assertEquals($snapshot, $placement->placementSnapshot());
            $frames = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a'));
            self::assertCount(1, array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerPlacementViewDTO));
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    /** @param bool $snapshot Whether the first picture already releases the placing master */
    #[TestWith([true], 'first snapshot')]
    #[TestWith([false], 'leadership change')]
    public function testCurrentNonLeadingMasterFencesTheWorkItPlaced(bool $snapshot): void
    {
        $master = $this->network->server('a');
        if (!$snapshot) {
            $this->network->within('a', static fn () => $master->publishLeadership(1, true));
        }
        $executor = new NativePlacementExecutor();
        $placement = $this->startHostingSlave($executor);
        $order = new PeerPlaceAgentDTO('render', '9', new PlacementId('a', 1, 1));
        $this->network->within('s', static fn () => PlaceRequestFixture::receive($placement, 'a', $order));
        self::assertSame([['render', '9']], $executor->executed);
        $this->network->link('a', 's');
        $this->network->run();
        if (!$snapshot) {
            self::assertSame('a', $this->network->within('s', $placement->knownLeaderId(...)));
            $this->network->within('a', static fn () => $master->publishLeadership(1, false));
            $this->network->run();
        }
        self::assertNull($this->network->within('s', $placement->knownLeaderId(...)));
        self::assertSame([], $executor->revoked);
        $this->network->within('s', static fn () => $placement->tick(hrtime(true) / 1e9 + 1.0));
        self::assertSame([['render', '9']], $executor->revoked);
    }

    /** @param bool $stopped Whether a stop awaits RT answers or an accepted start awaits its worker */
    #[TestWith([false], 'worker start')]
    #[TestWith([true], 'stopped after RT answers')]
    public function testAHigherTermPreservesTheAcceptedPlacementReport(bool $stopped): void
    {
        $executor = new NativePlacementExecutor();
        $executor->waitsForWorker = !$stopped;
        $placement = $this->startHostingSlave($executor);
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $order = new PlacementId('a', 1, 1);
        $this->network->within('a', static fn () => $a->publishLeadership(1, true));
        $pipe = $this->network->link('a', 's');
        $this->network->link('b', 's');
        $this->network->run();
        $this->network->within('a', static fn () => $a->request('s', new PeerPlaceAgentDTO('render', '9', $order), static function (): void {}));
        $this->network->run();
        self::assertSame([['render', '9']], $executor->executed);
        if ($stopped) {
            $this->acceptRtWrites('a');
            $pipe->hold('a');
            $stream = $this->session('s', 'a')->rtSyncStream();
            $this->network->within('s', static function () use ($stream, $placement): void {
                $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'finished'), 's');
                $stream->pump(new RtWorkBudget());
                $placement->noteAgentStopped('render', '9');
            });
        }
        $this->network->within('b', static fn () => $b->publishLeadership(2, false));
        $this->network->run();
        self::assertNull($this->network->within('s', $placement->knownLeaderId(...)));
        self::assertFalse($this->network->within('s', static fn () => $placement->acceptsLeaderCommand('a', 1)));
        $expected = $stopped ? PeerAgentStatusDTO::stopped('render', '9', $order, 1)
            : PeerAgentStatusDTO::started('render', '9', 1, $order, 1, workerStarted: true);
        $reports = static fn (): array => array_values(array_filter(
            array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('s')),
            static fn (PeerDTO $frame): bool => $stopped ? $frame instanceof PeerAgentStatusDTO
                : $frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerAgentStatusDTO,
        ));
        self::assertSame([], $reports());
        if ($stopped) {
            $pipe->release('a');
        } else {
            $executor->waitsForWorker = false;
            $this->network->within('s', static fn () => $placement->noteAgentStarted('render', '9', placementId: $order));
        }
        $this->network->run();
        self::assertEquals([$stopped ? $expected : new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $expected)], $reports());
    }

    /** @param bool $release Whether the placing master releases the work before the worker finishes */
    #[TestWith([false], 'another master advances the term')]
    #[TestWith([true], 'the placing master also releases the work')]
    public function testAcceptedStopAndRebuildAnswerTheirPlacingMasterAfterSettlement(bool $release): void
    {
        $executor = new FakePlacementExecutor();
        $executor->holdStopped = true;
        $placement = $this->startHostingSlave($executor);
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $this->network->within('a', static fn () => $a->publishLeadership(1, true));
        $asking = $this->network->link('a', 's');
        $replica = $this->network->link('b', 's');
        $this->network->run();
        $order = new PlacementId('a', 1, 1);
        $stop = new PeerStopAgentDTO('render', '9', 1, 'stop-nine', $order);
        $query = new PeerPlacementQueryDTO('rebuild', 1);
        $outcomes = [];
        $this->network->within('a', static function () use ($a, $order, $stop, $query, &$outcomes): void {
            $a->request('s', new PeerPlaceAgentDTO('render', '9', $order), static function (): void {});
            $a->request('s', $stop, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $a->sendToNode('s', $query);
        });
        $this->network->run();
        self::assertSame([['render', '9']], $executor->executed);
        self::assertSame([['render', '9']], $executor->revoked);
        $this->network->within('b', static fn () => $b->publishLeadership(2, false));
        $this->network->run();
        self::assertNull($this->network->within('s', $placement->knownLeaderId(...)));
        $unaccepted = [];
        $this->network->within('a', static function () use ($a, $release, &$unaccepted): void {
            $a->request('s', new PeerStopAgentDTO('render', '10', 1, 'stop-ten', new PlacementId('a', 1, 2)),
                static function (PeerRequestOutcome $outcome) use (&$unaccepted): void {
                    $unaccepted[] = $outcome;
                });
            if ($release) {
                $a->publishLeadership(1, false);
            }
        });
        $this->network->run();
        self::assertSame([['render', '9']], $executor->revoked);
        $this->network->within('s', static fn () => $placement->tick(1000.0));
        $this->network->run();
        self::assertSame([], $this->placementReplies($asking));
        self::assertSame([], $outcomes);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $unaccepted);

        $this->acceptRtWrites('b');
        $replica->hold('b');
        $stream = $this->session('s', 'b')->rtSyncStream();
        $this->network->within('s', static function () use ($stream, $executor): void {
            $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'finished'), 's');
            $stream->pump(new RtWorkBudget());
            $executor->releaseStopped();
        });
        $this->network->run();
        self::assertTrue($placement->hasPendingLocalStop('render:9'));
        $this->network->within('s', static fn () => $placement->tick(1000.0));
        $this->network->run();
        self::assertSame([], $this->placementReplies($asking));
        self::assertSame([], $outcomes);
        $replica->release('b');
        $this->network->run();
        self::assertFalse($placement->hasPendingLocalStop('render:9'));
        $this->network->within('s', static fn () => $placement->tick(1000.0));
        $this->network->run();
        $this->network->within('a', static fn () => $a->sendToNode('s', new PeerPlacementQueryDTO('later-rebuild', 1)));
        $this->network->run();
        $expectedOutcome = $release ? new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)
            : new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        self::assertEquals([$expectedOutcome], $outcomes);
        self::assertEquals($release ? [] : [
            new PeerRequestOutcomeDTO(2, DeliveryOutcome::Done, reply: $stop->stoppedStatus()),
            new PeerPlacementReportDTO([], queryId: $query->queryId),
        ], $this->placementReplies($asking));
        self::assertSame([], $this->placementReplies($replica));
    }

    /** @param bool $wait Whether the old order's worker stops after the new leader's query takes over */
    #[TestWith([false], 'worker stops before takeover')]
    #[TestWith([true], 'worker stops after takeover')]
    public function testStopBeforeTakeoverQueryAnswersTheNewLeaderFirst(bool $wait): void
    {
        $executor = new FakePlacementExecutor();
        $executor->holdStopped = $wait;
        $placement = $this->startHostingSlave($executor);
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $this->network->within('a', static fn () => $a->publishLeadership(1, true));
        $this->network->link('a', 's');
        $asking = $this->network->link('b', 's');
        $this->network->run();
        $order = new PlacementId('a', 1, 1);
        $this->network->within('a', static fn () => $a->request('s', new PeerPlaceAgentDTO('render', '9', $order), static function (): void {}));
        $this->network->run();
        $stop = new PeerStopAgentDTO('render', '9', 2, 'adopted-stop', $order);
        $prefix = $b->newPlacementPrefix();
        $prefix->append($stop->toJson(), $stop->getType());
        $query = new PeerPlacementQueryDTO('takeover', 2, $prefix);
        $this->network->within('b', static function () use ($b, $query): void {
            $b->publishLeadership(2, true);
            $b->sendToNode('s', $query);
        });
        $this->network->run();
        self::assertSame([['render', '9']], $executor->revoked);
        if ($wait) {
            self::assertSame([], $this->placementReplies($asking));
            $this->network->within('s', $executor->releaseStopped(...));
            $this->network->within('s', static fn () => $placement->tick(1000.0));
            $this->network->run();
        }
        self::assertEquals([$stop->stoppedStatus(), new PeerPlacementReportDTO([], queryId: $query->queryId)], $this->placementReplies($asking));
    }

    /**
     * @param int $term Returning master's term
     * @param bool $leads Whether it still leads
     * @param bool $snapshotReady Whether to deliver the queued snapshot
     * @param float $snapshotTime Monotonic time when the next snapshot can be read
     */
    #[TestWith([1, false, true], 'returned as follower')]
    #[TestWith([1, true, true], 'same placing authority')]
    #[TestWith([2, true, true], 'new term without a takeover')]
    #[TestWith([1, true, false], 'snapshot still queued at the deadline')]
    #[TestWith([1, true, true, 1000.5], 'snapshot read when the timer is due')]
    public function testRejoiningPlacingMasterAnswersBeforeTheOriginalFence(
        int $term,
        bool $leads,
        bool $snapshotReady,
        float $snapshotTime = 1000.499,
    ): void {
        $executor = new NativePlacementExecutor();
        $placement = $this->startHostingSlave($executor);
        $master = $this->network->server('a');
        $this->network->within('a', static fn () => $master->publishLeadership(1, true));
        $this->network->link('a', 's');
        $this->network->link('b', 's');
        $this->network->run();
        $order = new PlacementId('a', 1, 1);
        $this->network->within('a', static fn () => $master->request('s', new PeerPlaceAgentDTO('render', '9', $order), static function (): void {}));
        $this->network->run();
        self::assertSame([['render', '9']], $executor->executed);

        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects(self::once())->method('onNodeLeft')->willReturnCallback(
            static fn (ClusterNode $node) => $placement->noteNodeOffline($node->nodeId, 1000.0),
        );
        $observer->expects(self::once())->method('onNodeJoined')->willReturnCallback(
            static function (ClusterNode $node) use ($placement, &$returning): void {
                $placement->noteNodeOnline($node->nodeId, 1000.4);
                $returning->hold('a');
            },
        );
        $this->network->within('s', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        $held = $this->session('s', 'a');
        $this->network->within('s', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        self::assertFalse($this->network->within('s', static fn () => $placement->isLocalPlacementCurrent('render:9', $order)));
        $this->network->within('b', fn () => $this->network->server('b')->publishLeadership(2, false));
        $this->network->run();
        $this->network->within('a', static fn () => $master->publishLeadership($term, $leads));
        $returning = $this->network->link('a', 's');
        $this->network->run();
        self::assertNotSame($held, $this->session('s', 'a'));
        self::assertFalse($this->copy('s', 'a')->fresh);
        $this->network->within('s', static fn () => $placement->tick(1000.499));
        self::assertSame([], $executor->revoked);
        if ($snapshotReady) {
            new ReflectionProperty($placement, 'tickNow')->setValue($placement, $snapshotTime);
            $returning->release('a');
            $this->network->run();
            self::assertEquals(new MembershipLeadershipClaim($term, $leads), $this->copy('s', 'a')->picture->leadership);
        }
        $sameAuthority = $snapshotReady && $leads && $term === 1 && $snapshotTime < 1000.5;
        self::assertSame($sameAuthority ? null : "isolated from placing leader 'a'",
            new ReflectionProperty($placement, 'selfFenceCause')->getValue($placement));
        $this->network->within('s', static fn () => $placement->tick(1000.5));
        self::assertSame($sameAuthority ? [] : [['render', '9']], $executor->revoked);
    }

    /** A drained socket can still owe the numbered departure behind an unacknowledged window. */
    public function testLeavingWaitsForAReceiptWhenTheSocketHasDrainedButTheWindowIsFull(): void
    {
        $sink = $this->createStub(DbSyncSink::class);
        $this->network->within('b', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
        $pipe = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $this->fillResendWindow($pipe, 'b');
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        $this->network->within('a', $server->prepareShutdown(...));
        self::assertFalse($held->writer()->hasPendingWrite());
        self::assertSame($held->session->admittedThrough() + 1, $held->leavingPosition);
        self::assertFalse($server->isReadyToShutdown());
        $pipe->release('a');
        $this->network->run();
        self::assertSame(['a'], $this->network->membership('b')->left);
        self::assertTrue($server->isReadyToShutdown());
    }

    /** An earlier departure in a snapshot leaves the session online until its owner publishes the live departure. */
    public function testOnlyTheLeavingChangeStartsTheDesignatedSuccessorsElection(): void
    {
        $this->network->addNode('c');
        $this->network->link('b', 'c');
        $this->network->run();
        $this->topic('a')->publishLeaving('b');
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        self::assertEquals(new MembershipLeaving('b'), $this->copy('b', 'a')->picture->leaving);
        self::assertSame([], $this->network->membership('b')->left);
        $masters = ['a', 'b', 'c'];
        $leader = $this->coordinator('a', $masters, 2, $this->createStub(LeadershipObserver::class));
        $successor = $this->coordinator('b', $masters, 2, $this->createStub(LeadershipObserver::class));
        $this->coordinator('c', $masters, 2, $this->createStub(LeadershipObserver::class));
        $this->network->within('a', static function () use ($leader): void {
            $leader->tick(1000.0);
            $leader->tick(1002.0);
        });
        $this->network->run();
        self::assertTrue($leader->amLeader());
        self::assertFalse($successor->amLeader());
        $this->network->within('a', $this->network->server('a')->prepareShutdown(...));
        $this->network->run();
        self::assertSame(['a'], $this->network->membership('b')->left);
        $this->network->within('b', static fn () => $successor->tick(1002.0));
        $this->network->run();
        self::assertTrue($successor->amLeader());
        self::assertSame(2, $successor->term());
        $held = $this->session('b', 'a');
        $pipe->cut();
        $this->network->run();
        self::assertSame(PeerSessionEndReason::Left, $held->session->endReason());
    }

    /** @param string $receiver Node that applies streamed writes and returns their credit */
    private function acceptRtWrites(string $receiver): void
    {
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(static fn (string $node, string $type, SignalDTO $signal) =>
            RtSyncStreamSettle::settle($signal->data, true));
        $this->network->within($receiver, static fn () => Hilos::$cluster->registerRtSyncSink($sink));
    }

    /**
     * @param LeadershipObserver $observer Leader duties when B's vote arrives
     * @param PeerTransportException|RandomException $close Failure of the slave stream's wake at session end
     * @return array{ClusterCoordinator, ScriptedPeerPipe, PeerNodeSession} Candidate A, link to voter B and exact slave session
     */
    private function campaignWithSlave(LeadershipObserver $observer, PeerTransportException|RandomException $close): array
    {
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use (&$slave, $close): void {
            if ($slave?->session->endReason() !== null && $stream === $slave->rtSyncStream()) {
                throw $close;
            }
        });
        $this->network->addNode('s', NodeRole::Slave);
        $this->network->link('a', 's');
        $this->network->run();
        $surviving = $this->network->link('a', 'b');
        $this->network->run();
        $coordinator = $this->coordinator('a', ['a', 'b', 'c'], 2, $observer);
        $this->network->within('a', static function () use ($coordinator): void {
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        $slave = $this->session('a', 's');
        $this->beginSlaveSnapshot($slave);
        return [$coordinator, $surviving, $slave];
    }

    /**
     * @param PeerNodeSession $slave Recipient with an incomplete RT snapshot
     */
    private function beginSlaveSnapshot(PeerNodeSession $slave): void
    {
        $staging = $this->createStub(RtSyncSink::class);
        $staging->method('stageRemoteRtSnapshot')->willReturnCallback(static function (string $node, RtSyncStreamSnapshot $snapshot): Generator {
            $snapshot->takeRows();
            yield new RtWork();
        });
        $streamId = $this->session('s', 'a')->rtSyncStream()->streamId;
        $this->network->within('a', static function () use ($slave, $streamId, $staging): void {
            Hilos::$cluster->registerRtSyncSink($staging);
            // The session ends between the two parts of an ordinary incoming snapshot. Closing it wakes staging.
            $snapshot = RtSyncStreamSnapshot::cut(1, 'orders', RtSnapshotScope::whole(), 's', false, []);
            $bytes = new RtSyncStreamEncoder($snapshot)->nextPart(new RtWorkBudget());
            $stream = $slave->rtSyncStream();
            $stream->receive(RtSyncStreamFrame::part($streamId, 1, 0, false, substr($bytes, 0, -1)));
            while ($stream->pump(new RtWorkBudget())) {
            }
            self::assertTrue($stream->isReading(), 'Staging waits for the final part');
        });
        $this->network->run();
    }

    /**
     * @param PlacementExecutor $executor Worker hosting the slave's placements
     * @return ClusterPlacement Slave placement with a half-second self-fence grace
     */
    private function startHostingSlave(PlacementExecutor $executor): ClusterPlacement
    {
        $this->network->addNode('s', NodeRole::Slave, [ResourceProfile::RESOURCE_SLOTS . NodeCapacities::CAPACITY_SEPARATOR . '1']);
        return $this->network->within('s', function () use ($executor): ClusterPlacement {
            $server = $this->network->server('s');
            new ReflectionMethod($server, 'onStart')->invoke($server);
            $placement = new ClusterPlacement('s', $server, $executor, slaveWorkGraceMs: 500);
            new ReflectionProperty($server, 'placement')->setValue($server, $placement);
            Hilos::$cluster->registerPlacement($placement);
            return $placement;
        });
    }

    /**
     * @param ?RtContext $rt Runtime installed on the slave's turns
     * @return MembershipLeadership Leadership installed by the peer server for an idle slave
     */
    private function startSlave(?RtContext $rt = null): MembershipLeadership
    {
        $this->network->addNode('s', NodeRole::Slave, rt: $rt);
        return $this->network->within('s', function (): MembershipLeadership {
            Hilos::$cluster->registerPlacementExecutor(new NativePlacementExecutor());
            $server = $this->network->server('s');
            new ReflectionMethod($server, 'onStart')->invoke($server);
            return Hilos::$cluster->leadership();
        });
    }

    /**
     * @param string $node Node owning this coordinator
     * @param list<string> $masters Voting members
     * @param int $quorum Votes required to lead
     * @param LeadershipObserver $observer Receives transitions on the node
     * @return ClusterCoordinator Coordinator driven by peer frames and explicit ticks
     */
    private function coordinator(string $node, array $masters, int $quorum, LeadershipObserver $observer): ClusterCoordinator
    {
        $server = $this->network->server($node);
        $coordinator = new ClusterCoordinator(new ClusterConsensusConfig($node, $masters, $quorum, 1000, 1000, 100), $server, $observer);
        new ReflectionProperty($server, 'coordinator')->setValue($server, $coordinator);
        return $coordinator;
    }

    /**
     * @param ScriptedPeerPipe $pipe Master's link to the slave
     * @return list<PeerAgentStatusDTO|PeerPlacementReportDTO|PeerRequestOutcomeDTO> Stop receipts and rebuild replies in delivery order
     */
    private function placementReplies(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('s')),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerAgentStatusDTO && $frame->stopId !== null)
                || ($frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerAgentStatusDTO && $frame->reply->stopId !== null)
                || ($frame instanceof PeerPlacementReportDTO && $frame->queryId !== null)));
    }

    /**
     * @param ScriptedPeerPipe $pipe Observed connection
     * @param string $owner Topic sender
     * @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Topic frames in delivery order
     */
    private function topicFrames(ScriptedPeerPipe $pipe, string $owner): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($owner)),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::Membership));
    }

    /**
     * @param string $node Node whose membership is inspected
     * @return MembershipTopic Local publisher and peer copies
     */
    private function topic(string $node): MembershipTopic
    {
        $server = $this->network->server($node);
        return new ReflectionProperty($server, 'membershipTopic')->getValue($server);
    }

    /**
     * @param string $receiver Node holding the copy
     * @param string $owner Node that published the picture
     * @return PeerTopicCopy Copy bound to this pair's live session
     */
    private function copy(string $receiver, string $owner): PeerTopicCopy
    {
        return $this->topic($receiver)->copyFor($this->session($receiver, $owner));
    }

    /**
     * @param string $reader Registry owner
     * @param string $node Node being described
     * @return string Display name in the registry
     */
    private function registeredName(string $reader, string $node): string
    {
        return $this->network->within($reader, static fn () => array_column(Hilos::$cluster->registry()->snapshot(), 'name', 'nodeId')[$node]);
    }

    /**
     * @param string $name New name of node B
     * @param bool $publish Whether to publish a reload including the new capability
     */
    private function renameB(string $name, bool $publish): void
    {
        $this->network->within('b', function () use ($name, $publish): void {
            Hilos::$cluster->registry()->merge(NodeIdentity::of('b', $name, NodeRole::Master, $publish ? ['render'] : []), true, microtime(true));
            if ($publish) {
                $this->network->server('b')->announceLocalNode();
            }
        });
    }
}
