<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Constants\EnvConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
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
                    $coordinator->onRequestVote(new PeerRequestVoteDTO(3, 'b'));
                    $coordinator->onVoteReply(new PeerVoteReplyDTO(4, true, 'b'));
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
            $coordinator->onVoteReply(new PeerVoteReplyDTO(2, true, 'b'));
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
            self::assertCount(1, $mesh->requestVotes());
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
            if ($frame instanceof PeerRequestVoteDTO) {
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
        $mesh->online = ['a'];
        $coordinator->noteMembershipChanged();
        self::assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $mesh->online = self::MASTER_SET;
        $coordinator->noteMembershipChanged();
        $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'b'));
        self::assertFalse($mesh->lastVoteReply()->voteGranted);
        $coordinator->onRequestVote(new PeerRequestVoteDTO(3, 'b'));
        self::assertSame(['self', 'peer'], $observed);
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
        $publications = [];
        $mesh->onPublication = static function (int $term, bool $leads) use ($mesh, $coordinator, &$publications): void {
            $publications[] = [$term, $leads];
            if ($leads && $mesh->online === ['a', 'b']) {
                $mesh->online = ['a'];
                $coordinator->noteMembershipChanged();
            }
        };
        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));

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
        $this->assertSame([0, 1, 2], $facts, 'Quorum and the new election term are separate facts');
        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
        $this->assertSame(3, $coordinator->epochRevision());
        $coordinator->noteWebSocketOpen();
        $coordinator->tick(1.1);
        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
        $this->assertSame(3, $coordinator->epochRevision(), 'Heartbeat sends and duplicate votes change no epoch');
        $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'b'));
        $this->assertSame(4, $coordinator->epochRevision());
        $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'b'));
        $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'c'));
        $this->assertSame(4, $coordinator->epochRevision(), 'Granting or refusing a vote in the same term is silent');
        $coordinator->onVoteReply(new PeerVoteReplyDTO(3, false, 'c'));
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

        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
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

        $coordinator->onRequestVote(new PeerRequestVoteDTO(1, 'b'));
        $first = $mesh->lastVoteReply();
        $this->assertTrue($first->voteGranted);
        $this->assertSame('b', $mesh->lastUnicastNodeId());

        $coordinator->onRequestVote(new PeerRequestVoteDTO(1, 'c'));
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
        $this->assertCount(1, $mesh->requestVotes(), 'Precondition: node is now a candidate');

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

        $votes = $mesh->requestVotes();
        $this->assertCount(1, $votes);
        $this->assertSame(PHP_INT_MAX, $votes[0]->term);
        $this->assertSame(ConsensusRole::Candidate, $coordinator->consensusRole());

        $coordinator->tick(2.0);

        $this->assertSame(PHP_INT_MAX, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertCount(1, $mesh->requestVotes());
    }

    /** Covers a vote granted before the election deadline expires in the maximum term. */
    public function testFollowerAtTheLastTermKeepsTheVoteItGranted(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $coordinator->onRequestVote(new PeerRequestVoteDTO(PHP_INT_MAX, 'b'));
        $this->assertSame('b', $mesh->lastUnicastNodeId());
        $this->assertTrue($mesh->lastVoteReply()->voteGranted);

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);

        $this->assertSame(PHP_INT_MAX, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());
        $this->assertSame([], $mesh->requestVotes());

        $coordinator->onRequestVote(new PeerRequestVoteDTO(PHP_INT_MAX, 'c'));
        $this->assertSame('c', $mesh->lastUnicastNodeId());
        $this->assertFalse($mesh->lastVoteReply()->voteGranted, 'The follower already voted in this term');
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

    public function testLeaderLossFastPathElectsWithoutWaitingTheTimeout(): void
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
        $this->assertCount(1, $votes, 'Election starts at once instead of waiting a full timeout');
        $this->assertSame(2, $votes[0]->term);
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

        $coordinator->onRequestVote(new PeerRequestVoteDTO(2, 'c'));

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

        $coordinator->onRequestVote(new PeerRequestVoteDTO(7, 'd'));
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

    public function testTermAndRoleAreReadableThroughTheInspectionSeam(): void
    {
        $mesh = $this->mesh(self::MASTER_SET);
        $coordinator = PeerTestVoting::coordinator($this->config(), $mesh, new RecordingLeadershipObserver());

        $this->assertSame(0, $coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $coordinator->consensusRole());

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));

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
        $coordinator->onVoteReply(new PeerVoteReplyDTO(1, true, 'b'));
        $this->assertTrue($coordinator->amLeader(), 'Precondition: node is leader');

        return $coordinator;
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

/**
 * Fake mesh capturing what the coordinator sends and reporting a settable liveness.
 */
final class FakeConsensusMesh implements ConsensusMesh
{
    /** @var list<string> Online master node ids returned to the coordinator */
    public array $online = [];

    /** @var list<PeerDTO> Frames broadcast to the master set */
    public array $broadcasts = [];

    /** @var list<array{nodeId: string, frame: PeerDTO}> Frames unicast to a single master */
    public array $unicasts = [];

    /** @var ?Closure(int, bool): void Records or reacts to the local leadership claim */
    public ?Closure $onPublication = null;

    /** @var ?Closure(PeerDTO): void Observes the exact outgoing frame at admission */
    public ?Closure $onSend = null;

    public function liveMasterFileId(string $nodeId): ?string
    {
        return in_array($nodeId, $this->online, true) ? PeerTestVoting::fileId($nodeId) : null;
    }

    public function publishLocalVoting(): void
    {
    }

    /**
     * @param int $term Term passed to the test's publication callback
     * @param bool $leads Local claim at this epoch
     */
    public function publishLeadership(int $term, bool $leads): void
    {
        $this->onPublication?->__invoke($term, $leads);
    }

    public function broadcastToMasters(PeerDTO $frame): void
    {
        $this->onSend?->__invoke($frame);
        $this->broadcasts[] = $frame;
    }

    public function sendToMaster(string $nodeId, PeerDTO $frame): void
    {
        $this->onSend?->__invoke($frame);
        $this->unicasts[] = ['nodeId' => $nodeId, 'frame' => $frame];
    }

    /**
     * @return list<PeerRequestVoteDTO> Request-vote frames broadcast so far
     */
    public function requestVotes(): array
    {
        return array_values(array_filter(
            $this->broadcasts,
            static fn(PeerDTO $frame): bool => $frame instanceof PeerRequestVoteDTO,
        ));
    }

    /**
     * @return list<PeerHeartbeatDTO> Heartbeat frames broadcast so far
     */
    public function heartbeats(): array
    {
        return array_values(array_filter(
            $this->broadcasts,
            static fn(PeerDTO $frame): bool => $frame instanceof PeerHeartbeatDTO,
        ));
    }

    /**
     * @return PeerVoteReplyDTO The most recent vote-reply unicast
     */
    public function lastVoteReply(): PeerVoteReplyDTO
    {
        $frame = $this->unicasts[array_key_last($this->unicasts)]['frame'];
        assert($frame instanceof PeerVoteReplyDTO);

        return $frame;
    }

    /**
     * @return string Node id targeted by the most recent unicast
     */
    public function lastUnicastNodeId(): string
    {
        return $this->unicasts[array_key_last($this->unicasts)]['nodeId'];
    }
}

/**
 * Leadership observer that records every transition for assertions.
 */
final class RecordingLeadershipObserver implements LeadershipObserver
{
    /** @var list<int> Terms in which leadership was won */
    public array $becameLeader = [];

    /** @var list<int> Terms in which leadership was lost */
    public array $lostLeadership = [];

    /** @var int Count of quorum-gained transitions */
    public int $quorumGained = 0;

    /** @var int Count of quorum-lost transitions */
    public int $quorumLost = 0;

    public function onBecameLeader(int $term): void
    {
        $this->becameLeader[] = $term;
    }

    public function onLostLeadership(int $term): void
    {
        $this->lostLeadership[] = $term;
    }

    public function onQuorumGained(): void
    {
        $this->quorumGained++;
    }

    public function onQuorumLost(): void
    {
        $this->quorumLost++;
    }
}
