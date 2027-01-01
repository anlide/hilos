<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Constants\EnvConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the raft-like consensus state machine (HIL-339).
 *
 * The machine is driven with an injected clock and a fake mesh/observer, so
 * elections, quorum transitions, and step-down are exercised without sockets,
 * sleeps, or a mocked global clock. Timings use a collapsed window (min == max) so
 * the randomized election timeout is deterministic at exactly 1.0s.
 */
final class ClusterCoordinatorTest extends TestCase
{
    /** @var list<string> The three-master expected set: quorum is 2. */
    private const array MASTER_SET = ['a', 'b', 'c'];

    public function testPublicationFailureWithdrawsAuthorityBeforeTheStopCallbackAndCannotBeRetried(): void
    {
        $directory = (string)tempnam(sys_get_temp_dir(), 'hilos-voter-stop');
        unlink($directory);
        mkdir($directory);
        $previousEnv = Hilos::$env;
        $logKey = EnvConstants::DAEMON_LOG_FILE->name;
        $previousLogPath = getenv($logKey);
        putenv($logKey . '=' . $directory . '/daemon.log');
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        try {
            $local = LocalVoterSet::restore();
            $self = new VoterPair('a', $local->fileId);
            $record = new VoterSetRecord(1, 1, [
                $self, new VoterPair('b', PeerTestVoting::fileId('b')), new VoterPair('c', PeerTestVoting::fileId('c')),
            ], null);
            $local->save(1, $self, $record);
            $mesh = $this->mesh(self::MASTER_SET);
            $observer = new RecordingLeadershipObserver();
            $stopReasons = [];
            $coordinator = new ClusterCoordinator(
                $this->config(), $mesh, $observer, $local,
                static function (FileWriteException $failure) use (&$coordinator, &$stopReasons, $loop, $record): void {
                    $stopReasons[] = $failure;
                    self::assertTrue($coordinator->voterSetFailed());
                    self::assertFalse($coordinator->amLeader());
                    self::assertFalse($coordinator->hasQuorum());
                    self::assertFalse($coordinator->hasVote());
                    self::assertFalse($coordinator->hasReadyWork());
                    self::assertNull($coordinator->leaderId());
                    $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 3, 'b', VoteStage::Poll));
                    $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 3, 'b'));
                    $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 4, 'b'));
                    $coordinator->onHeartbeat(new PeerHeartbeatDTO(5, 'c', true));
                    $coordinator->noteTermSeen(6, 'b');
                    $coordinator->noteMembershipChanged();
                    $coordinator->triggerDesignatedElection();
                    $coordinator->tick(10.0);
                    $coordinator->attachEventLoop($loop);
                    $loop->tick();
                    $coordinator->dispatchReady();
                    $coordinator->persistVoterSet(6, null, $record, static fn (): never => self::fail('A failed owner cannot write again'));
                },
            );
            self::assertSame($local->state()->toArray(), new VoterSetStore()->load()->toArray());
            $coordinator->tick(0.0);
            $coordinator->tick(1.0);
            PeerTestVoting::elect($coordinator, 2, 'b');
            self::assertTrue($coordinator->amLeader());
            $coordinator->attachEventLoop($loop);
            self::assertTrue($coordinator->hasReadyWork());
            $coordinator->persistVoterSet(
                3, null, $record,
                static fn (string $operation, string $path, Closure $perform): mixed =>
                    $operation === 'sync' && $path === $directory ? false : $perform(),
            );
            $coordinator->attachEventLoop($loop);
            self::assertFalse($coordinator->hasReadyWork());
            self::assertCount(1, $stopReasons);
            self::assertSame(2, $coordinator->term());
            self::assertSame(2, $local->state()->currentTerm);
            self::assertSame(3, new VoterSetStore()->load()->currentTerm);
            self::assertSame(
                [VoteStage::Poll, VoteStage::Election],
                array_map(static fn (PeerRequestVoteDTO $frame): VoteStage => $frame->stage, $mesh->requestVotes()),
            );
            self::assertSame([], $mesh->heartbeats());
            self::assertSame([], $mesh->unicasts);
            self::assertSame([2], $observer->becameLeader);
            self::assertSame(1, $observer->quorumGained);
        } finally {
            Hilos::$env = $previousEnv;
            putenv($previousLogPath === false ? $logKey : $logKey . '=' . $previousLogPath);
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testOutboundElectionFramesObserveTheDurableVote(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $local = new ReflectionProperty(ClusterCoordinator::class, 'localVoterSet')->getValue($coordinator);
        $store = new ReflectionProperty(LocalVoterSet::class, 'store')->getValue($local);
        $observed = [];
        $mesh->onSend = static function (PeerDTO $frame) use ($store, &$observed): void {
            $state = $store->load();
            if ($frame instanceof PeerRequestVoteDTO && $frame->stage === VoteStage::Poll) {
                self::assertSame($frame->term - 1, $state->currentTerm);
                self::assertNull($state->votedFor);
                $observed[] = 'poll';
            } elseif ($frame instanceof PeerRequestVoteDTO) {
                self::assertSame($frame->term, $state->currentTerm);
                self::assertEquals(new VoterPair('a', PeerTestVoting::fileId('a')), $state->votedFor);
                $observed[] = 'self';
            } elseif ($frame instanceof PeerVoteReplyDTO && $frame->voteGranted) {
                self::assertSame($frame->term, $state->currentTerm);
                self::assertEquals(new VoterPair('b', PeerTestVoting::fileId('b')), $state->votedFor);
                $observed[] = 'peer';
            }
        };
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'b', VoteStage::Poll));
        $mesh->online = ['a'];
        $coordinator->noteMembershipChanged();
        self::assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $mesh->online = self::MASTER_SET;
        $coordinator->noteMembershipChanged();
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b'));
        self::assertFalse($mesh->lastVoteReply()->voteGranted);
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 3, 'b'));
        self::assertSame(['poll', 'self', 'peer'], $observed);
    }

    /** @param ?int $heartbeatTerm Term announced by another leader, or null for a voting peer's departure */
    #[DataProvider('leadershipLosses')]
    public function testTheMeshSeesTheWinBeforeTheObserverAndTheLossAfterIt(?int $heartbeatTerm): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $observer = new RecordingLeadershipObserver();
        $publications = [];
        $mesh->onPublication = static function (int $term, bool $leads) use ($observer, &$publications): void {
            $publications[] = [$term, $leads, $observer->becameLeader, $observer->lostLeadership];
        };
        $coordinator = $this->electedLeader($mesh, $observer);
        self::assertSame([[0, false, [], []], [1, false, [], []], [1, true, [], []]], $publications);
        self::assertSame([1], $observer->becameLeader);

        $publications = [];
        if ($heartbeatTerm === null) {
            $mesh->online = ['a'];
            $coordinator->noteMembershipChanged();
            self::assertSame([[1, false, [1], [1]]], $publications);
            self::assertSame(1, $observer->quorumLost);
        } else {
            $coordinator->onHeartbeat(new PeerHeartbeatDTO($heartbeatTerm, 'b', false));
            $loss = [$heartbeatTerm, false, [1], [1]];
            // Adopting a higher term and then learning its leader change the epoch separately.
            self::assertSame($heartbeatTerm === 1 ? [$loss] : [$loss, $loss], $publications);
        }
    }

    /** @return iterable<string, array{?int}> Three paths by which a leader gives up its claim */
    public static function leadershipLosses(): iterable
    {
        yield 'quorum loss' => [null];
        yield 'same-term heartbeat' => [1];
        yield 'higher-term heartbeat' => [2];
    }

    /** The outbound mesh can report a departure before it returns to the election winner. */
    public function testVotingPeerLeavingDuringPublicationRetiresTheWinBeforePlacementStarts(): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b', VoteStage::Poll));
        $publications = [];
        $mesh->onPublication = static function (int $term, bool $leads) use ($mesh, $coordinator, &$publications): void {
            $publications[] = [$term, $leads];
            if ($leads && $mesh->online === ['a', 'b']) {
                $mesh->online = ['a'];
                $coordinator->noteMembershipChanged();
            }
        };
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b'));

        self::assertSame([[1, true], [1, false]], $publications);
        self::assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        self::assertSame(1, $observer->quorumLost);
        self::assertSame([1], $observer->lostLeadership);
        self::assertSame([], $observer->becameLeader);
    }

    public function testEpochFactsFollowEffectiveConsensusMutationsAndIgnoreOrdinaryActivity(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $facts = [];
        $coordinator->setEpochWake(static function () use ($coordinator, &$facts): void {
            $facts[] = $coordinator->epochRevision();
        });
        $this->assertSame([0], $facts);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $this->assertSame([0, 1], $facts, 'A poll changes no epoch');
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b', VoteStage::Poll));
        $this->assertSame([0, 1, 2], $facts, 'Quorum and the new election term are separate facts');
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b'));
        $this->assertSame(3, $coordinator->epochRevision());
        $coordinator->noteWebSocketOpen();
        $coordinator->tick(1.1);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b'));
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b', VoteStage::Poll));
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b'));
        $this->assertSame(3, $coordinator->epochRevision(), 'Heartbeat sends, duplicate votes and refusals of a live leader change no epoch');
        $coordinator->noteTermSeen(2, 'b');
        $this->assertSame(4, $coordinator->epochRevision());
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b'));
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b'));
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'c'));
        $this->assertSame(4, $coordinator->epochRevision(), 'Granting or refusing a vote in the same term is silent');
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'c', granted: false, voterTerm: 3));
        $this->assertSame(5, $coordinator->epochRevision());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(3, 'b', true));
        $this->assertSame(6, $coordinator->epochRevision());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(3, 'b', false));
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(2, 'c', true));
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(9, 'a', true));
        $this->assertSame(6, $coordinator->epochRevision(), 'Open-state, stale and self heartbeats change no epoch');
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(3, 'c', true));
        $this->assertSame(7, $coordinator->epochRevision(), 'A follower can change leader within one term');
        $coordinator->noteNodeOffline('b');
        $coordinator->noteNodeOffline('c');
        $coordinator->noteNodeOffline('c');
        $this->assertSame(8, $coordinator->epochRevision());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(3, 'b', true));
        $coordinator->triggerDesignatedElection();
        $coordinator->triggerDesignatedElection();
        $this->assertSame(10, $coordinator->epochRevision());
        $coordinator->tick(1.2);
        $this->assertSame(11, $coordinator->epochRevision());
        $mesh->online = ['a'];
        $coordinator->tick(1.3);
        $coordinator->tick(1.4);
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame(12, $coordinator->epochRevision(), 'Canceled candidacy is already covered by quorum loss');
        $this->assertSame(range(0, 12), $facts);
    }

    public function testEpochBindingRemovalCannotRemoveAReplacementOrTheReadinessBinding(): void
    {
        $coordinator = PeerTestVoting::coordinator($this->config(), $this->mesh(self::MASTER_SET), new RecordingLeadershipObserver());
        $oldFacts = 0;
        $newFacts = 0;
        $readiness = 0;
        $old = static function () use (&$oldFacts): void { ++$oldFacts; };
        $replacement = static function () use (&$newFacts): void { ++$newFacts; };
        $coordinator->setReadinessWake(static function () use (&$readiness): void { ++$readiness; });
        $coordinator->setEpochWake($old);
        $coordinator->setEpochWake($replacement);
        $coordinator->removeEpochWake($old);
        $coordinator->tick(0.0);
        $this->assertSame(1, $oldFacts);
        $this->assertSame(2, $newFacts);
        $this->assertSame(2, $readiness);
        $coordinator->setReadinessWake(null);
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', true));
        $this->assertSame(4, $newFacts);
        $coordinator->removeEpochWake($replacement);
        $coordinator->noteNodeOffline('b');
        $this->assertSame(4, $newFacts);
    }

    public function testQuorumViewFollowsTheLastTickAndKeepsTheStaticDenominator(): void
    {
        $mesh = $this->mesh(['a', 'b', 'unknown']);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        self::assertSame(0, $coordinator->onlineMasterCount());
        self::assertSame(3, $coordinator->masterSetSize());
        self::assertSame(2, $coordinator->quorumSize());

        $coordinator->tick(0.0);
        self::assertSame(2, $coordinator->onlineMasterCount());
        $mesh->online = ['a'];
        self::assertSame(2, $coordinator->onlineMasterCount());
        $coordinator->tick(0.1);
        self::assertSame(1, $coordinator->onlineMasterCount());
    }

    public function testFollowerWithQuorumWinsElectionOnMajority(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);

        $coordinator->tick(0.0);
        $this->assertSame(1, $observer->quorumGained);
        $this->assertFalse($coordinator->amLeader());

        $coordinator->tick(0.5);
        $this->assertCount(0, $mesh->requestVotes(), 'No election before the timeout expires');

        $coordinator->tick(1.0);
        $votes = $mesh->requestVotes();
        $this->assertCount(1, $votes);
        $this->assertSame(1, $votes[0]->term);
        $this->assertSame(VoteStage::Poll, $votes[0]->stage);
        $this->assertSame(0, $coordinator->term(), 'A poll names the next term without opening it');

        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b', VoteStage::Poll));
        $votes = $mesh->requestVotes();
        $this->assertCount(2, $votes, 'A majority of consents starts the campaign at once');
        $this->assertSame(1, $votes[1]->term);
        $this->assertSame(VoteStage::Election, $votes[1]->stage);
        $this->assertSame(1, $coordinator->term());
        $this->assertFalse($coordinator->amLeader());

        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b'));
        $this->assertTrue($coordinator->amLeader());
        $this->assertSame([1], $observer->becameLeader);
        $this->assertSame('a', $coordinator->leaderId());

        $coordinator->tick(1.1);
        $this->assertNotEmpty($mesh->heartbeats(), 'A fresh leader heartbeats at once');
    }

    public function testMinorityWithoutQuorumNeverCampaigns(): void
    {
        $mesh = $this->mesh(['a']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);

        $coordinator->tick(0.0);
        $coordinator->tick(2.0);
        $coordinator->tick(4.0);

        $this->assertCount(0, $mesh->requestVotes());
        $this->assertFalse($coordinator->amLeader());
        $this->assertSame(0, $observer->quorumGained);
    }

    public function testGrantsAtMostOneVotePerTerm(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 1, 'b'));
        $first = $mesh->lastVoteReply();
        $this->assertTrue($first->voteGranted);
        $this->assertSame('b', $mesh->lastUnicastNodeId());

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 1, 'c'));
        $second = $mesh->lastVoteReply();
        $this->assertFalse($second->voteGranted, 'A second candidate in the same term is denied');
        $this->assertSame('c', $mesh->lastUnicastNodeId());
    }

    public function testCandidateYieldsToAnEqualTermLeaderHeartbeat(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 1, 'b', VoteStage::Poll));
        $this->assertSame(ConsensusRole::Candidate, $coordinator->consensusRole(), 'Precondition: node is now a candidate');

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));

        $this->assertFalse($coordinator->amLeader());
        $this->assertSame('b', $coordinator->leaderId());
        $this->assertSame([], $observer->lostLeadership, 'A candidate never held leadership to lose');
    }

    public function testLeaderHeartbeatsReportTheWebSocketAfterItOpens(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());

        $coordinator->tick(1.1);
        $this->assertFalse($mesh->heartbeats()[0]->webSocketOpen);

        $coordinator->noteWebSocketOpen();
        $coordinator->tick(1.3);
        $this->assertTrue($mesh->heartbeats()[1]->webSocketOpen);
        $this->assertFalse($coordinator->leaderWebSocketOpen(), 'A leader does not follow its own heartbeat');
    }

    public function testTheHeartbeatsOfALeaderAreCountedAndAFollowerAddsNone(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $this->assertSame(0, $coordinator->heartbeatsSent());

        $coordinator->tick(1.1);
        $this->assertSame(1, $coordinator->heartbeatsSent());
        $coordinator->tick(1.15);
        $this->assertSame(1, $coordinator->heartbeatsSent(), 'No heartbeat was due');
        $coordinator->tick(1.3);
        $this->assertSame(2, $coordinator->heartbeatsSent());
        $this->assertCount(2, $mesh->heartbeats());

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(2, 'b', false));
        $coordinator->tick(1.5);
        $this->assertFalse($coordinator->amLeader());
        $this->assertSame(2, $coordinator->heartbeatsSent());
    }

    public function testOpenWebSocketWordBelongsOnlyToTheCurrentLeader(): void
    {
        $coordinator = PeerTestVoting::coordinator(
            $this->config(),
            $this->mesh(self::MASTER_SET),
            new RecordingLeadershipObserver(),
        );

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', true));
        $this->assertTrue($coordinator->leaderWebSocketOpen());

        $coordinator->noteNodeOffline('b');
        $this->assertFalse($coordinator->leaderWebSocketOpen());

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(2, 'c', false));
        $this->assertFalse($coordinator->leaderWebSocketOpen());

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(2, 'c', true));
        $this->assertTrue($coordinator->leaderWebSocketOpen());
    }

    public function testLeaderStepsDownOnNewerTerm(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(5, 'b', false));

        $this->assertFalse($coordinator->amLeader());
        $this->assertSame([1], $observer->lostLeadership);
        $this->assertSame('b', $coordinator->leaderId());
        $this->assertSame(0, $observer->quorumLost, 'A leader change with a live majority does not stop survivors');
    }

    public function testTermSeenFromASlaveRaisesTheNextElectionTerm(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $this->assertSame(0, $coordinator->term());

        $coordinator->noteTermSeen(5, 's1');

        $this->assertSame(0, $coordinator->term());
        $this->assertSame(5, $coordinator->voterSetTermFloor());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertNull($coordinator->leaderId());
        $coordinator->tick(0.0);
        $this->assertSame([], $mesh->requestVotes());
        $coordinator->tick(1.0);
        $votes = $mesh->requestVotes();
        $this->assertCount(1, $votes);
        $this->assertSame(6, $votes[0]->term);
    }

    public function testLeaderStepsDownOnHigherTermSeenFromASlave(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);

        $coordinator->noteTermSeen(5, 's1');

        $this->assertFalse($coordinator->amLeader());
        $this->assertSame([1], $observer->lostLeadership);
        $this->assertSame(5, $coordinator->term());
        $this->assertNull($coordinator->leaderId());
    }

    public function testLeaderIgnoresEqualAndLowerTermsSeenFromASlave(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);

        $coordinator->noteTermSeen(1, 's1');
        $coordinator->noteTermSeen(0, 's1');

        $this->assertTrue($coordinator->amLeader());
        $this->assertSame([], $observer->lostLeadership);
        $this->assertSame(1, $coordinator->term());
    }

    /** Covers election timeouts with a live quorum after a slave reports the maximum term. */
    public function testFollowerAtTheLastTermNeverCampaigns(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $readiness = 0;
        $coordinator->setReadinessWake(static function () use (&$readiness): void {
            ++$readiness;
        });

        $coordinator->noteTermSeen(PHP_INT_MAX, 's1');
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $readinessAfterRefusal = $readiness;

        $coordinator->tick(1.5);
        $this->assertSame($readinessAfterRefusal, $readiness, 'No new refusal before the fresh election timeout');

        $coordinator->tick(2.0);
        $this->assertSame($readinessAfterRefusal + 1, $readiness, 'One new refusal when the fresh election timeout expires');

        $this->assertSame(0, $coordinator->term());
        $this->assertSame(PHP_INT_MAX, $coordinator->voterSetTermFloor());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame([], $mesh->requestVotes());
    }

    /** Covers a campaign that times out in the maximum term while a quorum stays online. */
    public function testCandidateAtTheLastTermGivesUpInsteadOfRetrying(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $coordinator->noteTermSeen(PHP_INT_MAX - 1, 's1');
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);

        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, PHP_INT_MAX, 'b', VoteStage::Poll));
        $votes = $mesh->requestVotes();
        $this->assertCount(2, $votes);
        $this->assertSame(PHP_INT_MAX, $votes[0]->term);
        $this->assertSame(PHP_INT_MAX, $votes[1]->term);
        $this->assertSame(ConsensusRole::Candidate, $coordinator->consensusRole());

        $coordinator->tick(2.0);

        $this->assertSame(PHP_INT_MAX, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertCount(2, $mesh->requestVotes(), 'Neither a poll nor a campaign follows the last term');
    }

    /** Covers a vote granted before the election deadline expires in the maximum term. */
    public function testFollowerAtTheLastTermKeepsTheVoteItGranted(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, PHP_INT_MAX, 'b'));
        $this->assertSame('b', $mesh->lastUnicastNodeId());
        $this->assertTrue($mesh->lastVoteReply()->voteGranted);

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);

        $this->assertSame(PHP_INT_MAX, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame([], $mesh->requestVotes());

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, PHP_INT_MAX, 'c'));
        $this->assertSame('c', $mesh->lastUnicastNodeId());
        $this->assertFalse($mesh->lastVoteReply()->voteGranted, 'The follower already voted in this term');
    }

    public function testAPollChangesNothingForEitherSide(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $asking = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 4);
        $asking->tick(0.0);
        $before = $this->savedState($asking);
        $revision = $asking->epochRevision();
        $asking->tick(1.0);
        $this->assertEquals([PeerTestVoting::request($asking, 5, 'a', VoteStage::Poll)], $mesh->requestVotes());
        $this->assertSame($before, $this->savedState($asking));
        $this->assertSame([4, 4, ConsensusRole::Follower], [$asking->term(), $asking->voterSetTermFloor(), $asking->consensusRole()]);
        $this->assertSame($revision, $asking->epochRevision());
        $asking->tick(1.9);
        $this->assertCount(1, $mesh->requestVotes(), 'The next poll waits out its own timeout');
        $asking->tick(2.0);
        $this->assertEquals(array_fill(0, 2, PeerTestVoting::request($asking, 5, 'a', VoteStage::Poll)), $mesh->requestVotes());

        $asked = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 4);
        $asked->tick(0.0);
        $before = $this->savedState($asked);
        $revision = $asked->epochRevision();
        $asked->tick(0.6);
        $asked->onRequestVote(PeerTestVoting::request($asked, 5, 'b', VoteStage::Poll));
        $asked->onRequestVote(PeerTestVoting::request($asked, 5, 'c', VoteStage::Poll));
        $this->assertEquals(
            [PeerTestVoting::reply($asked, 5, 'a', VoteStage::Poll), PeerTestVoting::reply($asked, 5, 'a', VoteStage::Poll)],
            array_column($mesh->unicasts, 'frame'),
            'Consent to one candidate binds nobody, so the other gets it too',
        );
        $this->assertSame($before, $this->savedState($asked));
        $this->assertSame([4, 4], [$asked->term(), $asked->voterSetTermFloor()]);
        $this->assertSame($revision, $asked->epochRevision());
        $asked->tick(1.0);
        $this->assertCount(3, $mesh->requestVotes(), 'Its own timer was not put off');
    }

    public function testAMasterThatHearsItsLeaderRefusesWithoutRaisingItsTermUntilTheShortestTimeoutPasses(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(5.0);
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        foreach ([5.0, 5.9] as $now) {
            $coordinator->tick($now);
            foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
                $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'c', $stage));
                $this->assertEquals(PeerTestVoting::reply($coordinator, 2, 'a', $stage, granted: false, voterTerm: 1), $mesh->lastVoteReply());
            }
            $this->assertSame([1, 'b'], [$coordinator->term(), $coordinator->leaderId()]);
        }

        $coordinator->tick(6.0);
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'c', $stage));
            $this->assertEquals(PeerTestVoting::reply($coordinator, 2, 'a', $stage), $mesh->lastVoteReply());
        }
        $this->assertSame([2, null], [$coordinator->term(), $coordinator->leaderId()]);
    }

    public function testAMasterThatLostItsLeaderAnswersAtOnce(): void
    {
        foreach (['link', 'session'] as $loss) {
            $mesh = $this->mesh(self::MASTER_SET);
            $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
            $coordinator->tick(5.0);
            $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
            $coordinator->tick(5.1);
            if ($loss === 'link') {
                $mesh->online = ['a', 'c'];
                $coordinator->noteMembershipChanged();
            } else {
                $coordinator->noteNodeOffline('b');
            }
            $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'c', VoteStage::Poll));
            $this->assertTrue($mesh->lastVoteReply()->voteGranted, "Leader lost with its {$loss}");
        }
    }

    public function testALeaderWithAMajorityRefusesAndKeepsItsTermButAHandoverPassesEveryLiveLeader(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $leader = $this->electedLeader($mesh, $observer);
        $leader->tick(9.0);
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            $leader->onRequestVote(PeerTestVoting::request($leader, 2, 'b', $stage));
            $this->assertEquals(PeerTestVoting::reply($leader, 2, 'a', $stage, granted: false, voterTerm: 1), $mesh->lastVoteReply());
        }
        $this->assertTrue($leader->amLeader());
        $this->assertSame(1, $leader->term());
        $leader->onRequestVote(PeerTestVoting::request($leader, 2, 'b', VoteStage::Handover));
        $this->assertEquals(PeerTestVoting::reply($leader, 2, 'a', VoteStage::Handover), $mesh->lastVoteReply());
        $this->assertSame([1], $observer->lostLeadership);

        $follower = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $follower->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $this->assertSame('b', $follower->leaderId(), 'Word of the leave has not come yet');
        $follower->onRequestVote(PeerTestVoting::request($follower, 2, 'c', VoteStage::Handover));
        $this->assertEquals(PeerTestVoting::reply($follower, 2, 'a', VoteStage::Handover), $mesh->lastVoteReply());
        $this->assertSame([2, null], [$follower->term(), $follower->leaderId()]);
    }

    /**
     * @param ?int $recordTerm Author term of the candidate's record, or null to send the voter's own
     * @param int $recordNumber Number of the candidate's record
     * @param bool $granted Whether the voter consents
     */
    #[DataProvider('candidateRecords')]
    public function testTheCandidatesRecordDecidesAPollAndAVote(?int $recordTerm, int $recordNumber, bool $granted): void
    {
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            $mesh = $this->mesh(self::MASTER_SET);
            $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 3);
            $own = $coordinator->voterRecord();
            $record = $recordTerm === null ? $own : new VoterSetRecord(
                $recordTerm, $recordNumber, $own->voters, $recordNumber === 1 ? null : 'change',
            );
            $coordinator->onRequestVote(new PeerRequestVoteDTO(9, 'b', $stage, $record));
            $adopted = $granted && $stage === VoteStage::Election;
            $this->assertEquals(
                new PeerVoteReplyDTO($adopted ? 9 : 3, $granted, 'a', $stage, 9, $record->term, $record->number), $mesh->lastVoteReply(),
            );
            $this->assertSame($adopted ? 9 : 3, $coordinator->term(), 'A refusal raises no term');
            $this->assertSame($own, $coordinator->voterRecord(), 'A vote brings no record with it');
        }
    }

    /** @return iterable<string, array{?int, int, bool}> Records beside the voter's own term 3, set 1 */
    public static function candidateRecords(): iterable
    {
        yield 'the same record' => [null, 1, true];
        yield 'a later author term' => [4, 1, true];
        yield 'a later set of the same term' => [3, 2, true];
        yield 'an earlier author term with a later set' => [2, 2, false];
    }

    public function testAMasterThatItsOwnRecordDoesNotNameVotesByTheCandidatesNewerRecord(): void
    {
        $mesh = $this->mesh(['a', 'b', 'c', 'd']);
        $coordinator = PeerTestVoting::coordinator($this->votelessConfig(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $pairs = array_map(static fn (string $node): VoterPair => new VoterPair($node, PeerTestVoting::fileId($node)), ['a', 'b', 'c', 'd']);
        $named = new VoterSetRecord(1, 2, $pairs, 'add d');
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'a', $stage, $named));
            $reply = $mesh->lastVoteReply();
            $this->assertTrue($reply->voteGranted);
            $this->assertTrue($coordinator->ownsVoteReply($reply), 'The consent may leave although the voter has no vote of its own');
        }
        $this->assertFalse($coordinator->hasVote());
        $this->assertSame($pairs[0]->toArray(), $this->savedState($coordinator)['votedFor']);

        $otherFile = [...array_slice($pairs, 0, 3), new VoterPair('d', PeerTestVoting::fileId('the file d had before'))];
        $coordinator->onRequestVote(new PeerRequestVoteDTO(3, 'a', VoteStage::Poll, new VoterSetRecord(1, 2, $otherFile, 'add d')));
        $this->assertFalse($mesh->lastVoteReply()->voteGranted, 'The name without the exact file is no vote');
        $otherFile = [new VoterPair('a', PeerTestVoting::fileId('the file a had before')), ...array_slice($pairs, 1)];
        $coordinator->onRequestVote(new PeerRequestVoteDTO(3, 'a', VoteStage::Poll, new VoterSetRecord(1, 2, $otherFile, 'add d')));
        $this->assertFalse($mesh->lastVoteReply()->voteGranted, 'Nor is a candidate under the file it lost');
    }

    public function testAReplyCountsOnlyForTheAttemptItAnswers(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 2);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $strangers = [
            'a vote' => new PeerVoteReplyDTO(2, true, 'b', VoteStage::Election, 3, 2, 1),
            'an earlier term' => new PeerVoteReplyDTO(2, true, 'b', VoteStage::Poll, 2, 2, 1),
            'an earlier record' => new PeerVoteReplyDTO(2, true, 'b', VoteStage::Poll, 3, 1, 1),
            'another set' => new PeerVoteReplyDTO(2, true, 'b', VoteStage::Poll, 3, 2, 2),
            'a refusal' => new PeerVoteReplyDTO(2, false, 'b', VoteStage::Poll, 3, 2, 1),
        ];
        foreach ($strangers as $what => $reply) {
            $coordinator->onVoteReply($reply);
            $this->assertSame(2, $coordinator->term(), "{$what} starts no campaign");
        }
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 3, 'b', VoteStage::Poll));
        $this->assertSame(3, $coordinator->term());

        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 3, 'c', VoteStage::Poll));
        $this->assertSame(ConsensusRole::Candidate, $coordinator->consensusRole(), 'A late consent is no vote');
        $coordinator->tick(2.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 4, 'b', VoteStage::Poll));
        $this->assertSame(4, $coordinator->term());
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 3, 'b'));
        $this->assertFalse($coordinator->amLeader(), 'A late vote of the failed campaign is none in the next one');
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 4, 'b'));
        $this->assertTrue($coordinator->amLeader());
    }

    public function testAVoterBehindInItsTermStillCountsInAPollAndOneAheadEndsIt(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->noteTermSeen(7, 'c');
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 8, 'c', VoteStage::Poll, granted: false, voterTerm: 9));
        $this->assertSame(9, $coordinator->term());
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 8, 'b', VoteStage::Poll));
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole(), 'The later term ended the poll');

        $coordinator->tick(1.0);
        $coordinator->tick(2.0);
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 10, 'b', VoteStage::Poll, voterTerm: 1));
        $this->assertSame([10, ConsensusRole::Candidate], [$coordinator->term(), $coordinator->consensusRole()]);
    }

    public function testAPollLearnsTheTermAVoterRemembersFromASlaveDuringFirstAssembly(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $voter = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $voter->noteTermSeen(19, 's1');
        $voter->onRequestVote(PeerTestVoting::request($voter, 1, 'b', VoteStage::Poll));
        $reply = $mesh->lastVoteReply();
        $this->assertEquals(PeerTestVoting::reply($voter, 1, 'a', VoteStage::Poll, granted: false, voterTerm: 19), $reply);
        $this->assertTrue($voter->ownsVoteReply($reply));

        $candidate = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $candidate->tick(0.0);
        $candidate->tick(1.0);
        $candidate->onVoteReply(PeerTestVoting::reply($candidate, 1, 'b', VoteStage::Poll, granted: false, voterTerm: 19));
        $this->assertSame([0, 19], [$candidate->term(), $candidate->voterSetTermFloor()]);
        $candidate->onVoteReply(PeerTestVoting::reply($candidate, 1, 'c', VoteStage::Poll));
        $this->assertSame(0, $candidate->term(), 'The poll ended with the term it asked about');
        $candidate->tick(2.0);
        PeerTestVoting::elect($candidate, 20, 'c');
        $this->assertSame([20, true], [$candidate->term(), $candidate->amLeader()]);
    }

    /** @param string $event What happens between the poll and the consent that would complete its majority */
    #[DataProvider('pollEndings')]
    public function testAConsentAfterTheEndOfItsPollStartsNoCampaign(string $event): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $poll = $mesh->requestVotes()[0];
        $consent = PeerTestVoting::reply($coordinator, 2, 'b', VoteStage::Poll);
        $this->assertTrue($coordinator->ownsVoteRequest($poll), 'Precondition: the poll runs');
        match ($event) {
            'heartbeat' => $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'c', false)),
            'vote' => $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 1, 'c')),
            'quorum' => $this->blinkQuorum($coordinator, $mesh),
            'record' => $coordinator->reconcileVoterSet(
                ['c' => [MembershipVoting::fromLocal(PeerTestVoting::local('c', 1, 1, self::MASTER_SET), self::MASTER_SET)]], 1,
                static function (): void {},
            ),
            'term' => $coordinator->noteTermSeen(2, 'c'),
            'handover' => $coordinator->triggerDesignatedElection(),
        };
        $ends = $event !== 'record';
        $this->assertSame(!$ends, $coordinator->ownsVoteRequest($poll));
        $coordinator->onVoteReply($consent);
        $this->assertSame($ends ? ConsensusRole::Follower : ConsensusRole::Candidate, $coordinator->consensusRole());
    }

    /** @return iterable<string, array{string}> Facts that end a poll, and a repeated record that does not */
    public static function pollEndings(): iterable
    {
        yield 'the leader is heard' => ['heartbeat'];
        yield 'this master voted for another' => ['vote'];
        yield 'the majority was lost, even for a moment' => ['quorum'];
        yield 'a repeat of the saved record leaves the poll running' => ['record'];
        yield 'a later term' => ['term'];
        yield 'the leaving leader named this master' => ['handover'];
    }

    public function testANewerRecordEndsAPollAndACampaignInTheSameTerm(): void
    {
        foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
            $mesh = $this->mesh(self::MASTER_SET);
            $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 2);
            $coordinator->tick(0.0);
            $coordinator->tick(1.0);
            $answer = PeerTestVoting::reply($coordinator, 3, 'b', $stage);
            if ($stage === VoteStage::Election) {
                $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 3, 'b', VoteStage::Poll));
            }
            $request = $mesh->requestVotes()[$stage === VoteStage::Poll ? 0 : 1];
            $this->assertTrue($coordinator->ownsVoteRequest($request));
            $term = $coordinator->term();
            $record = new VoterSetRecord(2, 2, $coordinator->voterRecord()->voters, 'change');
            $newer = MembershipVoting::fromArray([
                ...MembershipVoting::fromLocal(PeerTestVoting::local('c', 2, 2, self::MASTER_SET), self::MASTER_SET)->toArray(),
                MembershipVoting::FIELD_RECORD => $record->toArray(),
            ]);
            $coordinator->reconcileVoterSet(['c' => [$newer]], 2, static function (): void {});
            $this->assertEquals($record, $coordinator->voterRecord());
            $this->assertSame($term, $coordinator->term());
            $this->assertFalse($coordinator->ownsVoteRequest($request));
            $coordinator->onVoteReply($answer);
            $this->assertSame([$term, ConsensusRole::Follower], [$coordinator->term(), $coordinator->consensusRole()]);
        }
    }

    public function testAConsentCountsWhileItsVoterKeepsTheSessionThatDeliveredIt(): void
    {
        $masters = ['a', 'b', 'c', 'd', 'e'];
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('a', $masters, 3, 1000, 1000, 100), $this->mesh($masters), new RecordingLeadershipObserver(), savedTerm: 1,
        );
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $connected = true;
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'b', VoteStage::Poll), static function () use (&$connected): bool {
            return $connected;
        });
        $connected = false;
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'c', VoteStage::Poll));
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'c', VoteStage::Poll));
        $this->assertSame(1, $coordinator->term(), 'One voter gone and one counted twice make no majority');
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'd', VoteStage::Poll));
        $this->assertSame(2, $coordinator->term());
    }

    public function testAMasterInConflictAnswersNoPoll(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $pairs = array_map(static fn (string $node): VoterPair => new VoterPair($node, PeerTestVoting::fileId($node)), ['b', 'c']);
        $coordinator->reconcileVoterSet(['c' => [MembershipVoting::fromArray([
            ...MembershipVoting::fromLocal(PeerTestVoting::local('c', 1, 1, self::MASTER_SET), self::MASTER_SET)->toArray(),
            MembershipVoting::FIELD_RECORD => new VoterSetRecord(1, 1, $pairs, null)->toArray(),
        ])]], 1, static function (): void {});
        $this->assertTrue($coordinator->voterSetConflicted());
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b', VoteStage::Poll));
        $this->assertSame([], $mesh->unicasts);
    }

    public function testASetOfOneVoterPassesItsPollWithoutAskingAnybody(): void
    {
        $mesh = $this->mesh(['a']);
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('a', ['a'], 1, 1000, 1000, 100), $mesh, new RecordingLeadershipObserver(),
        );
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $this->assertTrue($coordinator->amLeader());
        $this->assertSame([VoteStage::Election], array_map(static fn (PeerRequestVoteDTO $frame): VoteStage => $frame->stage, $mesh->requestVotes()));
    }

    public function testOnlyTheFirstCampaignOfANamedSuccessorIsAHandover(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->triggerDesignatedElection();
        $coordinator->tick(0.1);
        $coordinator->tick(1.1);
        $this->assertEquals([
            PeerTestVoting::request($coordinator, 2, 'a', VoteStage::Handover), PeerTestVoting::request($coordinator, 3, 'a', VoteStage::Poll),
        ], $mesh->requestVotes());
        $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'b', VoteStage::Handover));
        $this->assertFalse($coordinator->amLeader());
        PeerTestVoting::elect($coordinator, 3, 'b');
        $this->assertTrue($coordinator->amLeader());
    }

    public function testASuccessorNamedWithoutAMajorityLaterStandsByTheOrdinaryWay(): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $mesh->online = ['a'];
        $coordinator->noteMembershipChanged();
        $coordinator->triggerDesignatedElection();
        $coordinator->tick(0.1);
        $this->assertSame([], $mesh->requestVotes());
        $mesh->online = ['a', 'c'];
        $coordinator->tick(1.1);
        $this->assertEquals([PeerTestVoting::request($coordinator, 2, 'a', VoteStage::Poll)], $mesh->requestVotes());
    }

    /** @param string $event What the named successor observes before its campaign */
    #[DataProvider('handoverEndings')]
    public function testAHandoverDoesNotOutliveAFactThatMakesTheSuccessorWait(string $event): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->triggerDesignatedElection();
        match ($event) {
            'heartbeat' => $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'c', false)),
            'vote' => $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 1, 'c')),
            'term' => $coordinator->noteTermSeen(4, 'c'),
        };
        $coordinator->tick(0.1);
        $this->assertSame([], $mesh->requestVotes(), 'The successor waits again');
        $coordinator->tick(1.1);
        $this->assertSame([VoteStage::Poll], array_map(static fn (PeerRequestVoteDTO $frame): VoteStage => $frame->stage, $mesh->requestVotes()));
    }

    /** @return iterable<string, array{string}> Facts after which a successor waits its timeout */
    public static function handoverEndings(): iterable
    {
        yield 'another leader is heard' => ['heartbeat'];
        yield 'this master voted for another' => ['vote'];
        yield 'a later term' => ['term'];
    }

    public function testDesignatedSuccessorCampaignsWithoutWaitingTheTimeout(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        // Follow leader 'b', then it announces a graceful leave naming this node successor.
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $coordinator->tick(0.0);
        $this->assertSame('b', $coordinator->leaderId());
        $this->assertCount(0, $mesh->requestVotes());

        $coordinator->triggerDesignatedElection();
        $coordinator->tick(0.001);

        $votes = $mesh->requestVotes();
        $this->assertCount(1, $votes, 'The designated successor campaigns at once');
        $this->assertSame(2, $votes[0]->term);
        $this->assertSame(VoteStage::Handover, $votes[0]->stage, 'No poll stands between the leave and the campaign');
        $this->assertSame(2, $coordinator->term());
        $this->assertNull($coordinator->leaderId(), 'The leaving leader is cleared before the campaign');
    }

    public function testDesignatedElectionIsIgnoredWhenNotAFollower(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $before = count($mesh->requestVotes());

        // A stray designation reaching the sitting leader must not restart an election.
        $coordinator->triggerDesignatedElection();
        $coordinator->tick(1.2);

        $this->assertTrue($coordinator->amLeader());
        $this->assertCount($before, $mesh->requestVotes());
    }

    public function testLeaderStepsDownWhenQuorumIsLost(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);

        // A partition drops two peers: only the local node stays online.
        $mesh->online = ['a'];
        $coordinator->tick(2.0);

        $this->assertFalse($coordinator->amLeader());
        $this->assertSame([1], $observer->lostLeadership);
        $this->assertSame(1, $observer->quorumLost);
    }

    public function testQuorumTransitionsFireOnTheEdge(): void
    {
        $mesh = $this->mesh(['a']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);

        $coordinator->tick(0.0);
        $this->assertSame(0, $observer->quorumGained);

        $mesh->online = ['a', 'b'];
        $coordinator->tick(0.001);
        $this->assertSame(1, $observer->quorumGained);
        $this->assertSame(0, $observer->quorumLost);

        $mesh->online = ['a'];
        $coordinator->tick(0.002);
        $this->assertSame(1, $observer->quorumLost);
    }

    public function testLeaderLossFastPathPollsWithoutWaitingTheTimeout(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $coordinator->tick(0.0);
        $this->assertSame('b', $coordinator->leaderId());
        $this->assertCount(0, $mesh->requestVotes());

        // The leader's link drops: the transport reports it offline instantly.
        $coordinator->noteNodeOffline('b');
        $coordinator->tick(0.001);

        $votes = $mesh->requestVotes();
        $this->assertCount(1, $votes, 'The poll starts at once instead of waiting a full timeout');
        $this->assertSame(2, $votes[0]->term);
        $this->assertSame(VoteStage::Poll, $votes[0]->stage);
    }

    public function testLeaderLossOverridesAHeartbeatResetStillWaitingForItsOwnerPass(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $coordinator->tick(0.0);
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $mesh->online = ['a', 'c'];
        $coordinator->noteNodeOffline('b');

        $coordinator->tick(0.001);

        $this->assertCount(1, $mesh->requestVotes(), 'The later leader loss must expire the pending heartbeat reset');
        $this->assertSame(2, $mesh->requestVotes()[0]->term);
    }

    public function testANewerHeartbeatOverridesLeaderLossBeforeTheOwnerPass(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $coordinator->noteNodeOffline('b');
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'c', false));

        $coordinator->tick(0.001);

        $this->assertSame('c', $coordinator->leaderId());
        $this->assertCount(0, $mesh->requestVotes());
        $coordinator->tick(1.001);
        $this->assertCount(1, $mesh->requestVotes());
        $this->assertSame(2, $mesh->requestVotes()[0]->term);
    }

    public function testAMasterWithoutAVoteCountsTheQuorumAndFollowsTheLeader(): void
    {
        $mesh = $this->mesh(['a', 'b', 'd']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = PeerTestVoting::coordinator($this->votelessConfig(), $mesh, $observer);
        $this->assertFalse($coordinator->hasVote());
        $this->assertTrue($coordinator->isVoter('a'));
        $this->assertFalse($coordinator->isVoter('d'));

        $coordinator->tick(0.0);
        $this->assertTrue($coordinator->hasQuorum());
        $this->assertSame(2, $coordinator->onlineMasterCount(), 'The local master is outside the count');
        $this->assertSame(3, $coordinator->masterSetSize());

        $coordinator->noteTermSeen(3, 'b');
        $this->assertSame(3, $coordinator->voterSetTermFloor());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(4, 'b', true));
        $this->assertSame(4, $coordinator->term());
        $this->assertSame('b', $coordinator->leaderId());
        $this->assertTrue($coordinator->leaderWebSocketOpen());

        $mesh->online = ['a', 'd'];
        $coordinator->tick(0.1);
        $this->assertFalse($coordinator->hasQuorum(), 'One voter and a master without a vote are no majority');
        $this->assertSame(1, $observer->quorumLost);
    }

    public function testAMasterWithoutAVoteNeverCampaigns(): void
    {
        $mesh = $this->mesh(['a', 'b', 'c', 'd']);
        $coordinator = PeerTestVoting::coordinator($this->votelessConfig(), $mesh, new RecordingLeadershipObserver());
        $coordinator->tick(0.0);
        $this->assertTrue($coordinator->hasQuorum(), 'Precondition: a master with a vote would campaign from here');

        $coordinator->tick(1.0);
        $this->assertSame(
            2.0,
            new ReflectionProperty($coordinator, 'electionDeadline')->getValue($coordinator),
            'An expired timer moves on instead of staying due',
        );
        $coordinator->tick(2.0);
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame(0, $coordinator->term(), 'An expired timer opens no term');

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $coordinator->triggerDesignatedElection();
        $this->assertSame('b', $coordinator->leaderId(), 'Named successor by mistake, it keeps following');
        $coordinator->tick(2.1);

        $coordinator->noteNodeOffline('b');
        $coordinator->tick(2.2);
        $coordinator->tick(3.2);
        $this->assertNull($coordinator->leaderId());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame(1, $coordinator->term());
        $this->assertSame([], $mesh->requestVotes());
    }

    public function testAMasterWithoutAVoteRefusesACandidateAndKeepsFollowingTheLeaderUntilTheWinnerIsHeard(): void
    {
        $mesh = $this->mesh(['a', 'b', 'c', 'd']);
        $coordinator = PeerTestVoting::coordinator($this->votelessConfig(), $mesh, new RecordingLeadershipObserver());
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', false));
        $coordinator->tick(1.0);

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'c'));

        $reply = $mesh->lastVoteReply();
        $this->assertFalse($reply->voteGranted);
        $this->assertSame(1, $reply->term, 'The refusal names the term of the node that answers');
        $this->assertSame('d', $reply->voterId);
        $this->assertSame('c', $mesh->lastUnicastNodeId());
        $this->assertSame(1, $coordinator->term());
        $this->assertSame('b', $coordinator->leaderId());

        $this->assertFalse($coordinator->leaderWebSocketOpen(), 'Precondition: only the next heartbeat reports it open');
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'b', true));
        $this->assertTrue($coordinator->leaderWebSocketOpen(), 'The living leader is still heard in its own term');

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(2, 'c', false));
        $this->assertSame(2, $coordinator->term());
        $this->assertSame('c', $coordinator->leaderId());
    }

    public function testAMasterOutsideTheSetIsTakenForNeitherACandidateNorALeader(): void
    {
        $mesh = $this->mesh(['a', 'b', 'c', 'd']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);

        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 7, 'd', VoteStage::Handover));
        $reply = $mesh->lastVoteReply();
        $this->assertFalse($reply->voteGranted);
        $this->assertSame(1, $reply->term, 'The term of a candidate outside the set is not adopted');
        $this->assertSame('d', $mesh->lastUnicastNodeId());

        $coordinator->onHeartbeat(new PeerHeartbeatDTO(7, 'd', true));
        $this->assertTrue($coordinator->amLeader());
        $this->assertSame('a', $coordinator->leaderId());
        $this->assertSame(1, $coordinator->term());
        $this->assertSame([], $observer->lostLeadership);
    }

    public function testEveryWinnerWritesItsRecordInTheWonTermAndKeepsTheNumberVotersAndChange(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $changed = new VoterSetRecord(1, 4, $coordinator->voterRecord()->voters, 'return c');
        $coordinator->persistVoterSet(1, null, $changed);
        $published = [];
        $mesh->onVotingPublication = static function () use ($coordinator, &$published): void {
            $published[] = [$coordinator->voterRecord()->term, $coordinator->amLeader()];
        };
        foreach ([[2, 0.0], [6, 10.0]] as [$wonTerm, $now]) {
            $coordinator->noteTermSeen($wonTerm - 1, 's');
            $coordinator->tick($now);
            $coordinator->tick($now + 1.0);
            PeerTestVoting::elect($coordinator, $wonTerm, 'b');
            $this->assertTrue($coordinator->amLeader());
            $written = new VoterSetRecord($wonTerm, 4, $changed->voters, 'return c');
            $this->assertEquals($written, $coordinator->voterRecord());
            $saved = $this->savedState($coordinator);
            $this->assertSame($written->toArray(), $saved['record']);
            $this->assertSame($wonTerm, $saved['currentTerm']);
            $this->assertSame('a', $saved['votedFor']['nodeId'], 'The rewrite keeps the vote of the term');
        }
        $this->assertSame([[2, false], [6, false]], $published, 'Each record is announced before the node leads by it');
    }

    public function testALeaderAsksAgainOnlyMastersThatHaveNotAnsweredUntilAMajorityHasSavedItsRecord(): void
    {
        $mesh = $this->mesh(['a', 'b', 'c', 'd']);
        $config = new ClusterConsensusConfig('a', ['a', 'b', 'c', 'd', 'e'], 3, 1000, 1000, 100);
        $coordinator = PeerTestVoting::coordinator($config, $mesh, new RecordingLeadershipObserver());
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 1, 'b', 'c');
        $this->assertTrue($coordinator->amLeader());
        $record = $coordinator->voterRecord();
        $this->assertSame([], $mesh->recordRequests, 'The requests leave with the heartbeat');

        $coordinator->tick(1.5);
        $this->assertSame(['b', 'c', 'd'], $mesh->askedForRecord());
        $this->assertSame([$record, $record, $record], array_column($mesh->recordRequests, 1));
        $coordinator->tick(1.55);
        $coordinator->tick(2.0);
        $this->assertCount(3, $mesh->recordRequests, 'Every master has a request open');

        $mesh->answerRecordRequest(0, $this->recordSavedBy('b', $record));
        $mesh->answerRecordRequest(1, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        $this->assertSame(['a', 'b'], $coordinator->confirmedVoterIds());
        $this->assertCount(3, $mesh->recordRequests, 'An end asks nothing by itself');
        $mesh->online[] = 'e';
        $coordinator->tick(2.5);
        $this->assertSame(['b', 'c', 'd', 'c', 'e'], $mesh->askedForRecord());

        $mesh->answerRecordRequest(3, $this->recordSavedBy('c', $record));
        $mesh->answerRecordRequest(2, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->assertSame(['a', 'b', 'c'], $coordinator->confirmedVoterIds());
        $coordinator->tick(3.0);
        $coordinator->tick(3.5);
        $this->assertCount(5, $mesh->recordRequests, 'A majority has saved the record, so D is left to catch-up');

        $mesh->answerRecordRequest(4, $this->recordSavedBy('e', $record));
        $this->assertSame(['a', 'b', 'c', 'e'], $coordinator->confirmedVoterIds(), 'A request that was open still counts');
    }

    /** @param PeerRequestOutcome $outcome End of the request to B that proves no save */
    #[DataProvider('unconfirmedRecords')]
    public function testAnOutcomeThatProvesNoSaveIsNotCountedAndTheMasterIsAskedAgain(PeerRequestOutcome $outcome): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver(), savedTerm: 1);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 2, 'b');
        $coordinator->tick(1.5);
        $mesh->answerRecordRequest(0, $outcome);
        $this->assertSame(['a'], $coordinator->confirmedVoterIds());
        $this->assertTrue($coordinator->amLeader());
        $coordinator->tick(2.0);
        $this->assertSame(['b', 'b'], $mesh->askedForRecord());
    }

    /** @return iterable<string, array{PeerRequestOutcome}> */
    public static function unconfirmedRecords(): iterable
    {
        $file = PeerTestVoting::fileId('b');
        $status = static fn (string $fileId, int $term, int $recordTerm, int $recordNumber): PeerRequestOutcome => new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO($fileId, $term, $recordTerm, $recordNumber, []),
        );
        yield 'saved in a file the record does not name' => [$status(PeerTestVoting::fileId('former b'), 2, 2, 1)];
        yield 'still in the term before' => [$status($file, 1, 1, 1)];
        yield 'older record in the same term' => [$status($file, 2, 1, 1)];
        yield 'another number' => [$status($file, 2, 2, 2)];
        yield 'nothing saved' => [$status($file, 2, 0, 0)];
        yield 'done without a status' => [new PeerRequestOutcome(DeliveryOutcome::Done)];
        yield 'refused' => [new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)];
        yield 'not delivered' => [new PeerRequestOutcome(DeliveryOutcome::NotDelivered)];
        yield 'expired' => [new PeerRequestOutcome(DeliveryOutcome::Expired)];
        yield 'unknown' => [new PeerRequestOutcome(DeliveryOutcome::Unknown)];
    }

    public function testASaveInAFileTheRecordDoesNotNameEndsTheAskingAndGivesNoVoice(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $mesh->fileIds['c'] = PeerTestVoting::fileId('new disk of c');
        $coordinator->tick(1.5);
        $this->assertSame(['b', 'c'], $mesh->askedForRecord());
        $mesh->answerRecordRequest(1, $this->recordSavedBy('new disk of c', $coordinator->voterRecord()));
        $mesh->answerRecordRequest(0, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $this->assertSame(['a'], $coordinator->confirmedVoterIds());
        $coordinator->tick(2.0);
        $this->assertSame(['b', 'c', 'b'], $mesh->askedForRecord());
    }

    public function testASaveInAFileLostBeforeItsAnswerCameIsNotCounted(): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $coordinator->tick(1.5);
        $mesh->fileIds['b'] = PeerTestVoting::fileId('new disk of b');
        $mesh->answerRecordRequest(0, $this->recordSavedBy('b', $coordinator->voterRecord()));
        $mesh->fileIds = [];
        $this->assertSame(['a'], $coordinator->confirmedVoterIds());
    }

    public function testALaterTermInAnAnswerEndsTheLeadership(): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $observer = new RecordingLeadershipObserver();
        $coordinator = $this->electedLeader($mesh, $observer);
        $coordinator->tick(1.5);
        $mesh->answerRecordRequest(0, new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO(PeerTestVoting::fileId('b'), 5, 1, 1, []),
        ));
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame(5, $coordinator->term());
        $this->assertSame([], $coordinator->confirmedVoterIds());
    }

    public function testAnAnswerToAFormerLeadershipLeavesTheCountOfTheNextOneAlone(): void
    {
        $mesh = $this->mesh(['a', 'b']);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $coordinator->tick(1.5);
        $coordinator->noteTermSeen(5, 'b');
        $coordinator->tick(10.0);
        $coordinator->tick(11.0);
        PeerTestVoting::elect($coordinator, 6, 'b');
        $coordinator->tick(11.5);
        $this->assertSame(['b', 'b'], $mesh->askedForRecord());
        $this->assertSame([1, 6], array_column(array_column($mesh->recordRequests, 1), 'term'));

        $mesh->answerRecordRequest(0, $this->recordSavedBy('b', $coordinator->voterRecord()));
        $this->assertSame(['a'], $coordinator->confirmedVoterIds());
        $coordinator->tick(12.0);
        $this->assertCount(2, $mesh->recordRequests, 'The request of this leadership is still open');
        $mesh->answerRecordRequest(1, $this->recordSavedBy('b', $coordinator->voterRecord()));
        $this->assertSame(['a', 'b'], $coordinator->confirmedVoterIds());
    }

    public function testALeadershipLostWhileAskingAsksNobodyElse(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = $this->electedLeader($mesh, new RecordingLeadershipObserver());
        $record = $coordinator->voterRecord();
        $this->assertTrue($coordinator->ownsVoterRecord($record));
        $mesh->onRecordRequest = static function () use ($mesh, $coordinator): void {
            $mesh->online = ['a'];
            $coordinator->noteMembershipChanged();
            $mesh->online = self::MASTER_SET;
        };
        $coordinator->tick(1.5);
        $this->assertSame(['b'], $mesh->askedForRecord());
        $this->assertFalse($coordinator->ownsVoterRecord($record));
    }

    public function testANewerRecordOfALeaderIsSavedOnceAndKeepsTheVoteOfItsTerm(): void
    {
        $coordinator = PeerTestVoting::coordinator($this->config(), $this->mesh(self::MASTER_SET), new RecordingLeadershipObserver(), savedTerm: 1);
        $voters = $coordinator->voterRecord()->voters;
        $coordinator->tick(0.0);
        $coordinator->onRequestVote(PeerTestVoting::request($coordinator, 2, 'b'));
        $published = [];
        $publish = static function (bool $conflict) use (&$published): void {
            $published[] = $conflict;
        };

        $record = new VoterSetRecord(2, 1, $voters, null);
        $this->assertTrue($coordinator->acceptsVoterRecord('b', $record));
        $coordinator->onVoterRecord('b', $record, $publish);
        $saved = $this->savedState($coordinator);
        $this->assertSame($record->toArray(), $saved['record']);
        $this->assertSame('b', $saved['votedFor']['nodeId']);
        $this->assertEquals(new PeerVoterRecordStatusDTO(PeerTestVoting::fileId('a'), 2, 2, 1, ['b']), $coordinator->voterRecordStatus(['b']));

        $coordinator->onVoterRecord('b', new VoterSetRecord(2, 1, $voters, null), $publish);
        $this->assertSame($record, $coordinator->voterRecord(), 'The same record needs no second write');
        $this->assertSame([false], $published);

        $later = new VoterSetRecord(4, 1, $voters, null);
        $coordinator->onVoterRecord('c', $later, $publish);
        $this->assertSame(4, $coordinator->term());
        $this->assertSame($later->toArray(), $this->savedState($coordinator)['record']);
        $this->assertNull($this->savedState($coordinator)['votedFor']);
        $this->assertSame([false, false], $published);
    }

    public function testAnOlderRecordOrAnyRecordBehindALaterOwnTermChangesNothing(): void
    {
        $coordinator = PeerTestVoting::coordinator($this->config(), $this->mesh(self::MASTER_SET), new RecordingLeadershipObserver(), savedTerm: 3);
        $voters = $coordinator->voterRecord()->voters;
        $current = new VoterSetRecord(3, 2, $voters, 'return c');
        $coordinator->persistVoterSet(3, null, $current);
        $publish = fn () => $this->fail('Nothing changed, so there is nothing to publish');

        $coordinator->onVoterRecord('b', new VoterSetRecord(3, 1, $voters, null), $publish);
        $this->assertSame($current, $coordinator->voterRecord());
        $coordinator->noteTermSeen(5, 's');
        $coordinator->onVoterRecord('b', new VoterSetRecord(4, 1, $voters, null), $publish);
        $coordinator->onVoterRecord('b', new VoterSetRecord(3, 2, $voters, 'return d'), $publish);
        $this->assertSame($current, $coordinator->voterRecord());
        $this->assertFalse($coordinator->voterSetConflicted());
        $this->assertEquals(new PeerVoterRecordStatusDTO(PeerTestVoting::fileId('a'), 5, 3, 2, []), $coordinator->voterRecordStatus([]));
    }

    public function testOtherContentsAtTheSavedVersionAreAConflict(): void
    {
        $coordinator = PeerTestVoting::coordinator($this->config(), $this->mesh(self::MASTER_SET), new RecordingLeadershipObserver(), savedTerm: 3);
        $current = $coordinator->voterRecord();
        $other = new VoterSetRecord(3, 1, [$current->voters[0], $current->voters[1]], null);
        $published = [];
        $coordinator->onVoterRecord('b', $other, static function (bool $conflict) use (&$published): void {
            $published[] = $conflict;
        });
        $this->assertTrue($coordinator->voterSetConflicted());
        $this->assertSame([true], $published);
        $this->assertSame($current, $coordinator->voterRecord());
        $this->assertFalse($coordinator->acceptsVoterRecord('b', $current), 'A master in conflict confirms nothing');
    }

    public function testAMasterWithoutAVoteAndWithoutAFileSavesTheRecord(): void
    {
        $coordinator = PeerTestVoting::coordinator($this->votelessConfig(), $this->mesh(self::MASTER_SET), new RecordingLeadershipObserver());
        $record = new VoterSetRecord(2, 1, $coordinator->voterRecord()->voters, null);
        $local = new ReflectionProperty(ClusterCoordinator::class, 'localVoterSet')->getValue($coordinator);
        new ReflectionProperty(LocalVoterSet::class, 'state')->setValue($local, null);

        $this->assertTrue($coordinator->acceptsVoterRecord('a', $record));
        $coordinator->onVoterRecord('a', $record, static function (): void {});
        $this->assertSame($record->toArray(), $this->savedState($coordinator)['record']);
        $this->assertTrue($coordinator->voterRecordStatus(['a'])->confirms($record));
        $this->assertFalse($coordinator->hasVote());
    }

    public function testTermAndRoleAreReadableThroughTheInspectionSeam(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $this->assertSame(0, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 1, 'b');

        $this->assertTrue($coordinator->amLeader());
        $this->assertSame(1, $coordinator->term());
        $this->assertSame(ConsensusRole::Leader, $coordinator->consensusRole());
    }

    /**
     * Drives a fresh coordinator through one full election into leadership.
     *
     * @param FakeConsensusMesh $mesh Mesh to drive
     * @param RecordingLeadershipObserver $observer Observer to record into
     * @return ClusterCoordinator Coordinator now holding leadership in term 1
     */
    private function electedLeader(FakeConsensusMesh $mesh, RecordingLeadershipObserver $observer): ClusterCoordinator
    {
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, $observer);
        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 1, 'b');
        $this->assertTrue($coordinator->amLeader(), 'Precondition: node is leader');

        return $coordinator;
    }

    /**
     * @param string $file Name the fixture derives the answering file from, the master's own for a voter
     * @param VoterSetRecord $record Record it has on disk, in the term that wrote it
     * @return PeerRequestOutcome Answer of a master that saved the record
     */
    private function recordSavedBy(string $file, VoterSetRecord $record): PeerRequestOutcome
    {
        return new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: PeerVoterRecordStatusDTO::of(PeerTestVoting::fileId($file), $record->term, $record, []),
        );
    }

    /**
     * @param ClusterCoordinator $coordinator Master whose majority goes and returns between two ticks
     * @param FakeConsensusMesh $mesh Its links
     */
    private function blinkQuorum(ClusterCoordinator $coordinator, FakeConsensusMesh $mesh): void
    {
        foreach ([['a'], self::MASTER_SET] as $online) {
            $mesh->online = $online;
            $coordinator->noteMembershipChanged();
        }
    }

    /**
     * @param ClusterCoordinator $coordinator Master whose file is read
     * @return array<string, mixed> Term, vote and record on disk
     */
    private function savedState(ClusterCoordinator $coordinator): array
    {
        $local = new ReflectionProperty(ClusterCoordinator::class, 'localVoterSet')->getValue($coordinator);
        return new ReflectionProperty(LocalVoterSet::class, 'store')->getValue($local)->load()->toArray();
    }

    /**
     * @param list<string> $online Online master node ids
     * @return FakeConsensusMesh Fake mesh seeded with the given online set
     */
    private function mesh(array $online): FakeConsensusMesh
    {
        $mesh = new FakeConsensusMesh();
        $mesh->online = $online;

        return $mesh;
    }

    /**
     * @return ClusterConsensusConfig Config for master 'a' over a 3-node set, quorum 2, 1.0s timeout
     */
    private function config(): ClusterConsensusConfig
    {
        return new ClusterConsensusConfig('a', self::MASTER_SET, 2, 1000, 1000, 100);
    }

    /**
     * @return ClusterConsensusConfig Config for master 'd', which the same 3-node set does not name
     */
    private function votelessConfig(): ClusterConsensusConfig
    {
        return new ClusterConsensusConfig('d', self::MASTER_SET, 2, 1000, 1000, 100);
    }
}
