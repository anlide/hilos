<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use ErrorException;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Transport\SocketWriteRetention;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use ReflectionProperty;
use Throwable;

/**
 * Direct peer exchanges use real file snapshots and scripted links. A master stands for election only when a
 * test turns its clock, so the result of a reconciliation is checked before an election can follow from it.
 */
final class VoterSetNetworkTest extends TestCase
{
    use ScriptedVoterMasters;

    protected function setUp(): void
    {
        $this->openNetwork();
    }

    protected function tearDown(): void
    {
        $this->closeNetwork();
    }

    public function testEveryDirectMasterMustKeepTheSameFirstRecordBeforeTheBarrierOpens(): void
    {
        $this->addMaster('a', ['c', 'a', 'b']);
        $this->addMaster('b');
        $this->addMaster('c');
        $this->addWorkerWithTerm(19);
        $workerLink = $this->network->link('worker', 'a');
        $this->network->link('a', 'b');
        $ac = $this->network->link('a', 'c');
        $this->network->run();

        self::assertNull($this->state('b'));
        self::assertFalse($this->coordinator('b')->voterSetReady());
        $empty = $this->inspection('b');
        self::assertNull($empty['voterSet']);
        self::assertNull($empty['quorumSize']);
        self::assertFalse($empty['hasVote']);
        self::assertSame('empty', $empty['votingState']);
        self::assertFalse($empty[ClusterCommandConstants::FIELD_HAS_QUORUM]);
        self::assertStringContainsString('first assembly is waiting for direct links to c', $this->diagnostics('b'));

        $record = new VoterSetRecord(0, 1, $this->pairs(...self::INITIAL), null);
        self::assertEquals($record, $this->state('a')->record);
        self::assertFalse($this->coordinator('a')->voterSetReady());
        self::assertSame(MembershipVoting::STATE_INITIAL, $this->network->server('a')->localVoting()->state);
        self::assertSame(2, $this->network->server('a')->localVoting()->quorumSize);
        self::assertNull($this->network->server('a')->localVoting()->record);
        $initial = $this->inspection('a');
        self::assertSame($record->toArray(), $initial['voterSet']);
        self::assertSame(2, $initial['quorumSize']);
        self::assertFalse($initial['hasVote']);
        self::assertSame('initial', $initial['votingState']);
        self::assertFalse($initial[ClusterCommandConstants::FIELD_HAS_QUORUM]);
        self::assertStringContainsString('first assembly is waiting for saved records from b, c', $this->diagnostics('a'));

        $workerLink->cut();
        $ac->hold('c');
        $this->network->link('c', 'b');
        $this->network->run();
        self::assertEquals($record, $this->state('c')->record, 'The last master saved, but its direct notice is still in flight');
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        self::assertFalse($this->coordinator('a')->voterSetReady());
        self::assertSame(0, $this->coordinator('a')->term());
        self::assertNull($this->coordinator('a')->quorumSize());
        self::assertNull($this->state('a')->votedFor);

        $ac->release('c');
        $this->network->run();
        foreach (self::INITIAL as $node) {
            self::assertEquals($record, $this->state($node)->record);
            self::assertSame(0, $this->state($node)->currentTerm);
            self::assertNull($this->state($node)->votedFor);
            self::assertTrue($this->coordinator($node)->voterSetReady());
            self::assertSame(3, $this->coordinator($node)->onlineMasterCount());
        }
        self::assertSame(19, $this->coordinator('a')->voterSetTermFloor());
        self::assertNull($this->network->server('worker')->localVoting());
        self::assertNull($this->state('worker'));

        $this->tick('a', 2.0);
        self::assertSame(0, $this->state('a')->currentTerm, 'A poll saves nothing');
        $coordinator = $this->coordinator('a');
        $this->network->within('a', static fn () => $coordinator->onVoteReply(PeerTestVoting::reply($coordinator, 20, 'b', VoteStage::Poll)));
        self::assertSame(20, $this->state('a')->currentTerm);
        self::assertEquals($record->voters[0], $this->state('a')->votedFor);
        $candidate = $this->inspection('a');
        self::assertSame($record->toArray(), $candidate['voterSet']);
        self::assertSame('active', $candidate['votingState']);
        $this->network->run();

        self::assertTrue($this->coordinator('a')->amLeader());
        foreach (self::INITIAL as $node) {
            $saved = $this->state($node);
            self::assertEquals(new VoterSetRecord(20, 1, $record->voters, null), $saved->record);
            self::assertEquals($record->voters[0], $saved->votedFor);
        }
    }

    public function testFirstCampaignReachesMastersThatLostTheirLinkToEachOther(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $ab = $this->network->link('a', 'b');
        $ac = $this->network->link('a', 'c');
        $bc = $this->network->link('b', 'c');
        $this->network->run();
        $first = $this->state('a')->record;
        foreach (self::INITIAL as $node) {
            self::assertEquals($first, $this->state($node)->record);
            self::assertTrue($this->coordinator($node)->voterSetReady());
        }

        $bc->cut();
        $this->network->run();
        $ba = $this->session('b', 'a');
        $ca = $this->session('c', 'a');
        self::assertTrue($this->coordinator('a')->voterSetReady());
        self::assertFalse($this->coordinator('b')->voterSetReady());
        self::assertFalse($this->coordinator('c')->voterSetReady());

        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        self::assertEquals($first, $this->state('a')->record);
        self::assertSame(0, $this->state('a')->currentTerm, 'A poll saves nothing');
        $this->network->run();

        self::assertSame($ba, $this->session('b', 'a'));
        self::assertSame($ca, $this->session('c', 'a'));
        self::assertTrue($this->coordinator('a')->amLeader());
        foreach (['b' => $ab, 'c' => $ac] as $node => $pipe) {
            $this->assertVotingWireOrder($pipe, 'a', PeerRequestVoteDTO::MESSAGE_TYPE, $first);
            $this->assertVotingWireOrder($pipe, $node, PeerVoteReplyDTO::MESSAGE_TYPE, $first);
        }
        foreach (self::INITIAL as $node) {
            self::assertSame(1, $this->state($node)->currentTerm);
            self::assertEquals($first->voters[0], $this->state($node)->votedFor);
            self::assertEquals(new VoterSetRecord(1, 1, $first->voters, null), $this->state($node)->record);
        }
    }

    public function testAMasterWithoutASavedRecordAnswersNoPoll(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNull($this->state('b'), 'The first assembly still waits for C');
        $poll = new PeerRequestVoteDTO(1, 'a', VoteStage::Poll, new VoterSetRecord(0, 1, $this->pairs('a', 'b'), null));
        $this->network->within('a', fn () => $this->network->server('a')->sendToNode('b', $poll));
        $this->network->run();
        self::assertContains($poll->toJson(), $pipe->deliveredFrames('a'));
        self::assertNotContains(PeerVoteReplyDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('b')));
        self::assertNull($this->state('b'));
    }

    /** @param ?ConsensusRole $closesAs Role of the campaigner whose next publication closes the deciding writer, null to close it beforehand */
    #[TestWith([null], 'writer already closing at the next reply')]
    #[TestWith([ConsensusRole::Candidate], 'writer closes during record admission')]
    #[TestWith([ConsensusRole::Leader], 'writer closes during claim admission')]
    public function testClosingWriterCannotSupplyTheDecidingGrantFromTheCurrentCampaign(?ConsensusRole $closesAs): void
    {
        $names = ['a', 'b', 'c', 'd', 'e'];
        foreach ($names as $node) {
            $this->addMaster($node, $names);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...$names), null);
        foreach (['a', 'b', 'c', 'd'] as $node) {
            $this->save($node, $record, 1);
            $this->network->restart($node);
        }
        foreach (['b', 'c', 'd'] as $node) {
            $this->network->link('a', $node);
        }
        $this->network->run();

        $wins = [];
        $coordinator = $this->coordinator('a');
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onBecameLeader')->willReturnCallback(static function (int $term) use (&$wins): void {
            $wins[] = $term;
        });
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $a = $this->network->server('a');
        $this->network->within('a', function () use ($a, $coordinator, &$wins, $closesAs): void {
            $held = $this->session('a', 'b');
            $b = $held->writer();
            foreach (['b', 'c'] as $node) {
                $a->onVoteReply(PeerTestVoting::reply($coordinator, 2, $node, VoteStage::Poll), $this->session('a', $node)->writer());
            }
            $a->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'b'), $b);
            self::assertSame(ConsensusRole::Candidate, $coordinator->consensusRole());
            if ($closesAs !== null) {
                self::assertTrue($held->session->attach($b->writeSessionEnvelope(...), $held->session->writtenThrough(),
                    static function () use ($coordinator, $closesAs, $b): void {
                        if ($coordinator->consensusRole() === $closesAs) {
                            $b->markShouldClose();
                        }
                    }));
                self::assertNotNull($a->liveMasterFileId('b'));
            } else {
                $b->markShouldClose();
            }

            $a->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'c'), $this->session('a', 'c')->writer());
            self::assertNull($a->liveMasterFileId('b'));
            self::assertTrue($coordinator->hasQuorum());
            self::assertSame([], $wins);
            self::assertSame($closesAs === ConsensusRole::Leader ? ConsensusRole::Follower : ConsensusRole::Candidate, $coordinator->consensusRole());
            self::assertSame($closesAs === null ? 1 : 2, $this->state('a')->record->term);
            // A record already rewritten ends the attempt, and a later grant waits for the next campaign.
            $a->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'd'), $this->session('a', 'd')->writer());
            self::assertSame($closesAs === null, $coordinator->amLeader());
            self::assertSame($closesAs === null ? [2] : [], $wins);
            self::assertSame(2, $this->state('a')->currentTerm);
        });
    }

    /**
     * @param list<string> $failAt Transition steps that fail after recording their observation
     * @param ?string $expectedFailure Failure the caller must receive
     * @param bool $newerHeartbeat Whether the leadership observer accepts a higher term
     */
    #[TestWith([[], null], 'normal reconciliation')]
    #[TestWith([['leadership'], 'leadership'], 'leadership observer raises')]
    #[TestWith([['quorum info'], 'quorum info'], 'quorum diagnostic raises')]
    #[TestWith([['leadership', 'quorum info'], 'leadership'], 'leadership observer and quorum diagnostic raise')]
    #[TestWith([['leadership', 'quorum'], 'leadership'], 'both observers raise')]
    #[TestWith([['publication'], 'publication'], 'record publication raises')]
    #[TestWith([['leadership', 'publication'], 'leadership'], 'leadership observer and record publication raise')]
    #[TestWith([['leadership', 'entropy'], 'entropy'], 'late entropy failure takes priority')]
    #[TestWith([[], null, true], 'leadership observer accepts a newer heartbeat')]
    #[TestWith([['leadership', 'quorum info'], 'leadership', true], 'newer heartbeat followed by two ordinary failures')]
    #[TestWith([['leadership', 'entropy'], 'entropy', true], 'newer heartbeat followed by a late entropy failure')]
    public function testNewTermAndSetAreVisibleAtTheFirstLossNotification(
        array $failAt,
        ?string $expectedFailure,
        bool $newerHeartbeat = false,
    ): void {
        foreach (['a', 'b', 'c', 'd', 'e'] as $node) {
            $this->addMaster($node);
        }
        $initial = new VoterSetRecord(1, 1, $this->pairs('a', 'b', 'c'), null);
        $expanded = new VoterSetRecord(3, 2, $this->pairs('a', 'b', 'c', 'd'), 'add d');
        $this->save('e', $expanded, 3);
        $this->electAWithSavedSet($initial, 'b');
        $coordinator = $this->coordinator('a');
        $notifications = [];
        $observe = static fn (): array => [$coordinator->term(), $coordinator->hasQuorum(), $coordinator->onlineMasterCount(),
            $coordinator->masterSetSize(), $coordinator->quorumSize(), $coordinator->amLeader()];
        $failures = [
            'leadership' => new RuntimeException('leadership observer failed'),
            'quorum info' => new ErrorException('quorum diagnostic could not be written'),
            'quorum' => new RuntimeException('quorum observer failed'),
            'publication' => new RuntimeException('saved record publication failed'),
            'entropy' => new RandomException('entropy unavailable during publication'),
        ];
        $logDirectory = $this->directory . '/a';
        $observer = $this->createStub(LeadershipObserver::class);
        $writer = $this->session('a', 'b')->writer();
        $observer->method('onLostLeadership')->willReturnCallback(
            function (int $term) use (&$notifications, $observe, $failures, $failAt, $coordinator, $logDirectory, $newerHeartbeat, $writer): void {
                $notifications['leadership'][] = [$term, $observe()];
                if ($newerHeartbeat) {
                    $this->network->server('a')->onHeartbeat(new PeerHeartbeatDTO(4, 'b', true), $writer);
                    self::assertSame(4, $this->state('a')->currentTerm);
                    self::assertSame('b', $coordinator->leaderId());
                }
                $coordinator->noteMembershipChanged();
                if (in_array('quorum info', $failAt, true)) {
                    Logger::setLogFile($logDirectory);
                }
                if (in_array('leadership', $failAt, true)) {
                    throw $failures['leadership'];
                }
            },
        );
        $observer->method('onQuorumLost')->willReturnCallback(static function () use (&$notifications, $observe, $failures, $failAt): void {
            $notifications['quorum'][] = $observe();
            if (in_array('quorum', $failAt, true)) {
                throw $failures['quorum'];
            }
        });
        $publish = static function (bool $conflicted) use (&$notifications, $observe, $failures, $failAt): void {
            $notifications['publication'][] = [$conflicted, $observe()];
            foreach (['publication', 'entropy'] as $step) {
                if (in_array($step, $failAt, true)) {
                    throw $failures[$step];
                }
            }
        };
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);
        $peer = $this->network->server('e')->localVoting();
        $raised = null;
        $logFailures = 0;
        set_error_handler(static function (int $level, string $message) use ($logDirectory, $failures, &$logFailures): never {
            self::assertSame(E_WARNING, $level);
            self::assertStringContainsString("file_put_contents({$logDirectory})", $message);
            ++$logFailures;
            Logger::resetLogFile();
            throw $failures['quorum info'];
        });
        try {
            $this->network->within('a', static fn () => $coordinator->reconcileVoterSet(['e' => [$peer]], 3, $publish));
        } catch (Throwable $failure) {
            $raised = $failure;
        } finally {
            restore_error_handler();
        }

        $expected = [$newerHeartbeat ? 4 : 3, false, 2, 4, 3, false];
        self::assertEquals($expanded, $this->state('a')->record);
        $expectedNotifications = [
            'leadership' => [[2, [3, false, 2, 4, 3, false]]],
            'quorum' => [$expected],
            'publication' => [[false, $expected]],
        ];
        self::assertSame($expectedNotifications, $notifications, 'The same losses and the saved record survive a higher election term');
        self::assertSame(in_array('quorum info', $failAt, true) ? 1 : 0, $logFailures);
        $this->network->within('a', $coordinator->noteMembershipChanged(...));
        self::assertSame($expectedNotifications, $notifications);
        self::assertSame($expected, $observe());
        self::assertSame($expectedFailure === null ? null : $failures[$expectedFailure], $raised);
    }

    public function testLinkLossReportsQuorumThenLeadershipEvenWhenTheQuorumObserverAcceptsANewerTerm(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs('a', 'b', 'c', 'd'), null);
        $this->electAWithSavedSet($record, 'b', 'c');

        $coordinator = $this->coordinator('a');
        $writer = $this->session('a', 'b')->writer();
        $departing = $this->session('a', 'c');
        $notifications = [];
        $observe = static fn (): array => [
            $coordinator->term(), $coordinator->amLeader(), $coordinator->hasQuorum(),
            $coordinator->onlineMasterCount(), $coordinator->quorumSize(), $coordinator->leaderId(),
        ];
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onQuorumLost')->willReturnCallback(function () use (&$notifications, $observe, $writer): void {
            $notifications[] = ['quorum', $observe()];
            $this->network->server('a')->onHeartbeat(new PeerHeartbeatDTO(3, 'b', true), $writer);
        });
        $observer->method('onLostLeadership')->willReturnCallback(static function (int $term) use (&$notifications, $observe): void {
            $notifications[] = ['leadership', $term, $observe()];
        });
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);

        $this->network->within('a', static fn () => $departing->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        self::assertSame(3, $this->state('a')->currentTerm);
        self::assertEquals(new VoterSetRecord(2, 1, $record->voters, null), $this->state('a')->record);
        $afterHeartbeat = [3, false, false, 2, 3, 'b'];
        self::assertSame($afterHeartbeat, $observe());
        $expected = [
            ['quorum', [2, false, false, 2, 3, null]],
            ['leadership', 2, $afterHeartbeat],
        ];
        self::assertSame($expected, $notifications);
        $this->network->within('a', $coordinator->noteMembershipChanged(...));
        self::assertSame($expected, $notifications);
    }

    #[TestWith([null], 'ordinary leave and return')]
    #[TestWith(['lost'], 'quorum loss observer fails')]
    #[TestWith(['gained'], 'quorum gain observer fails')]
    #[TestWith([null, true], 'entropy refusal alone')]
    #[TestWith(['gained', true], 'entropy refusal after an ordinary failure')]
    #[TestWith([null, false, true], 'another departure supersedes the returning observation')]
    #[TestWith([null, false, false, true], 'writer closes during announced departure')]
    #[TestWith([null, true, false, false, true], 'Membership release fails after entropy refusal')]
    public function testAnnouncedLeaveAndLiveReplacementExposeTheCurrentMembership(
        ?string $failAt, bool $failOnEntropy = false, bool $leaveDuringGain = false,
        bool $closeDuringLeave = false, bool $failMembershipRelease = false,
    ): void {
        $capabilities = ['render'];
        $this->addMaster('a', ['a', 'b']);
        $this->addMaster('b', ['a', 'b'], $capabilities);
        $record = new VoterSetRecord(1, 1, $this->pairs('a', 'b'), null);
        foreach (['a', 'b'] as $node) {
            $this->save($node, $record, 1);
        }
        $this->network->link('a', 'b');
        $this->network->run();
        $a = $this->network->server('a');
        $held = $this->session('a', 'b');
        $old = $held->writer();
        $start = $held->remoteStart;
        $coordinator = $this->coordinator('a');
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server('b'));
        self::assertInstanceOf(MembershipTopic::class, $topic);
        $observe = static fn (): array => [
            $coordinator->hasQuorum(),
            Hilos::$cluster->registry()->isOnline('b'),
            $a->nodePlacementReading('b'),
            $a->nodeCapabilities('b'),
            Hilos::$cluster->registry()->node('b')->start,
        ];
        $offline = [false, false, NodePlacementReading::Unknown, null, null];
        $online = [true, true, NodePlacementReading::Open, $capabilities, $start];
        self::assertNotNull($start);
        self::assertSame($online, $this->network->within('a', $observe));

        $events = [];
        $failure = new RuntimeException('Quorum observer could not finish');
        $entropyFailure = $failOnEntropy ? new RandomException('Record observer could not obtain entropy') : null;
        $pendingFailure = $failAt;
        $quorumEdge = static function (string $edge) use (&$events, $observe, $failure, &$pendingFailure): void {
            $events[] = [$edge, $observe()];
            if ($edge === $pendingFailure) {
                $pendingFailure = null;
                throw $failure;
            }
        };
        $quorum = $this->createStub(LeadershipObserver::class);
        $quorum->method('onQuorumLost')->willReturnCallback(static function () use ($quorumEdge, $closeDuringLeave, $old): void {
            $quorumEdge('lost');
            if ($closeDuringLeave) {
                $old->close();
            }
        });
        $quorum->method('onQuorumGained')->willReturnCallback(static function () use ($quorumEdge, $leaveDuringGain, $a, $held): void {
            $quorumEdge('gained');
            if ($leaveDuringGain) {
                $incoming = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($a)->copyFor($held);
                $a->onTopicChangeReceived($held, PeerTestMembership::change($incoming->version + 1, new MembershipLeaving(null)));
            }
        });
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $quorum);
        $membership = $this->createStub(MembershipObserver::class);
        $membership->method('onNodeLeft')->willReturnCallback(static function (ClusterNode $node) use (&$events, $observe): void {
            $events[] = ['left', $observe()];
        });
        $membership->method('onNodeJoined')->willReturnCallback(static function (ClusterNode $node) use (&$events, $observe): void {
            $events[] = ['joined', $observe()];
        });
        $membership->method('onNodeRecordChanged')->willReturnCallback(
            static function (ClusterNode $node) use (&$events, $observe, $entropyFailure, $failMembershipRelease, $held): void {
                $events[] = ['record', $observe()];
                if ($failMembershipRelease) {
                    $held->writeBootstrapMembership(static function () use (&$events, $observe): never {
                        $events[] = ['membership release', $observe()];
                        throw new RuntimeException('Pending Membership could not take its place');
                    });
                }
                if ($entropyFailure !== null) {
                    throw $entropyFailure;
                }
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($membership));

        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->within('b', $this->session('b', 'a')->writer()->write(...));
        $leaveFailure = null;
        try {
            $this->network->within('a', $old->read(...));
        } catch (RuntimeException $raised) {
            $leaveFailure = $raised;
        }
        self::assertSame($failAt === 'lost' ? $failure : null, $leaveFailure);
        $leaving = [['lost', $offline], ['left', $offline]];
        if ($closeDuringLeave) {
            self::assertSame(PeerSessionEndReason::Left, $held->session->endReason());
            $this->network->run();
            self::assertSame($leaving, $events);
            return;
        }
        self::assertSame($old, $held->writer());
        self::assertFalse($old->shouldClose());
        self::assertNull($held->session->endReason());
        self::assertSame(1, $held->announcedLeaves);
        $leaveEvents = $events;

        $replacement = $this->network->link('a', 'b');
        $returnFailure = null;
        try {
            $this->network->settleResumeBeforeOldClose($replacement, 'a', 'b');
        } catch (RuntimeException | RandomException $raised) {
            $returnFailure = $raised;
        }
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotSame($old, $held->writer());
        self::assertSame($replacement->dialerEnd(), $held->writer()->getSocket());
        self::assertSame($start, $held->remoteStart);
        self::assertNull($held->session->endReason());
        self::assertSame($leaveDuringGain, $held->announcedLeave);
        self::assertSame($leaveDuringGain ? 2 : 1, $held->announcedLeaves);
        self::assertSame(
            $entropyFailure ?? ($failAt === 'gained' ? $failure : null),
            $returnFailure,
            $returnFailure?->getMessage() ?? 'No return failure escaped',
        );
        if ($leaveDuringGain) {
            self::assertSame([...$leaving, ['gained', $online], ...$leaving], $events);
            return;
        }
        if ($entropyFailure !== null) {
            $expected = [...$leaving, ['gained', $online], ['record', $online]];
            if ($failMembershipRelease) {
                $expected[] = ['membership release', $online];
            }
            self::assertSame($expected, $events);
            self::assertFalse($held->hasPendingBootstrapMembership());
            return;
        }
        $returning = [['gained', $online], ['record', $online], ['joined', $online]];
        self::assertSame([...$leaving, ...$returning], $events);
        self::assertSame($leaving, $leaveEvents);

        $this->network->within('a', $a->reconcileVoterSet(...));
        $this->network->run();
        self::assertSame([...$leaving, ...$returning], $events);

        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->run();
        self::assertSame([...$leaving, ...$returning, ...$leaving], $events);
        self::assertSame(2, $held->announcedLeaves);
    }

    /** @param bool $failRetirement Whether the retiring writer also refuses its cleanup */
    #[TestWith([false], 'initial reconciliation alone fails')]
    #[TestWith([true], 'retiring the old writer also fails')]
    public function testAcceptedReturnSurvivesInitialQuorumAndWriterRetirementFailures(bool $failRetirement): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        foreach (self::INITIAL as $node) {
            $this->save($node, $record, 1);
        }
        $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->run();

        $held = $this->session('a', 'b');
        $old = $held->writer();
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server('b'));
        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->within('b', $this->session('b', 'a')->writer()->write(...));
        $this->network->within('a', $old->read(...));
        self::assertTrue($held->announcedLeave);
        $coordinator = $this->coordinator('a');
        self::assertTrue($coordinator->hasQuorum());

        $events = [];
        $first = new RuntimeException('Initial reconciliation observer failed');
        $later = new RuntimeException('Old writer cleanup failed');
        $transport = new ReflectionProperty(PeerLink::class, 'transport');
        $original = $transport->getValue($old);
        $refusing = $this->createMockForIntersectionOfInterfaces([SocketTransportInterface::class, SocketWriteRetention::class]);
        $refusing->method('pendingWriteBytes')->willReturnCallback(static function () use (&$events, $old, $later): never {
            self::assertTrue($old->isReplaced());
            $events[] = 'retire';
            throw $later;
        });
        $quorum = $this->createStub(LeadershipObserver::class);
        $quorum->method('onQuorumLost')->willReturnCallback(
            static function () use (&$events, $held, $old, $first, $failRetirement, $transport, $refusing): never {
                self::assertTrue($held->announcedLeave);
                self::assertNotSame($old, $held->writer());
                $events[] = 'reconcile';
                if ($failRetirement) {
                    $transport->setValue($old, $refusing);
                }
                throw $first;
            },
        );
        $quorum->method('onQuorumGained')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'gained';
        });
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $quorum);
        $before = count($this->network->membership('a')->joined);
        $replacement = $this->network->link('a', 'b');
        $this->network->within('a', $this->session('a', 'c')->writer()->markShouldClose(...));
        $raised = null;
        try {
            $this->network->settleResumeBeforeOldClose($replacement, 'a', 'b');
        } catch (RuntimeException $failure) {
            $raised = $failure;
        } finally {
            $transport->setValue($old, $original);
        }
        $failedPhases = $failRetirement ? ['reconcile', 'retire'] : ['reconcile'];
        self::assertSame($failedPhases, array_slice($events, 0, count($failedPhases)));
        self::assertSame($first, $raised, $raised?->getMessage() ?? 'No failure escaped');
        self::assertSame([...$failedPhases, 'gained'], $events);
        self::assertFalse($held->announcedLeave);
        self::assertSame($replacement->dialerEnd(), $held->writer()?->getSocket());
        self::assertTrue($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertSame(['b'], array_slice($this->network->membership('a')->joined, $before));
    }

    public function testTheLatestQuorumEdgeOwnsItsNotificationAfterQuorumReturnsAndIsLostAgain(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $node) {
            $this->addMaster($node);
        }
        $initial = new VoterSetRecord(1, 1, $this->pairs('a', 'b', 'c'), null);
        $expanded = new VoterSetRecord(3, 2, $this->pairs('a', 'b', 'c', 'd'), 'add d');
        $this->electAWithSavedSet($initial, 'b');
        $this->save('c', $expanded, 3);
        $this->network->restart('c');

        $coordinator = $this->coordinator('a');
        $notifications = [];
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onLostLeadership')->willReturnCallback(function (int $term) use (&$notifications, $coordinator): void {
            $notifications[] = ['leadership', $term, $coordinator->hasQuorum()];
            $this->network->link('a', 'c');
            $this->network->run();
            $this->session('a', 'c')->session->end(PeerSessionEndReason::PeerEnded);
        });
        $observer->method('onQuorumGained')->willReturnCallback(static function () use (&$notifications, $coordinator): void {
            $notifications[] = ['quorum gained', $coordinator->hasQuorum(), $coordinator->onlineMasterCount()];
        });
        $observer->method('onQuorumLost')->willReturnCallback(static function () use (&$notifications, $coordinator): void {
            $notifications[] = ['quorum lost', $coordinator->hasQuorum(), $coordinator->onlineMasterCount()];
        });
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);

        $peer = $this->network->server('c')->localVoting();
        $a = $this->network->server('a');
        $this->network->within('a', static fn () => $coordinator->reconcileVoterSet(['c' => [$peer]], 3, $a->publishLocalVoting(...)));
        self::assertSame(3, $this->state('a')->currentTerm);
        self::assertEquals($expanded, $this->state('a')->record);
        self::assertSame([
            ['leadership', 2, false],
            ['quorum gained', true, 3],
            ['quorum lost', false, 2],
        ], $notifications);
    }

    /** @param bool $replace Whether another reconciliation replaces the saved record inside the observer */
    #[TestWith([false], 'same saved record')]
    #[TestWith([true], 'record replaced by nested reconciliation')]
    public function testSavedSetIsPublishedOnTheExistingSessionAfterAcceptingANewerElectionTerm(bool $replace): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $node) {
            $this->addMaster($node);
        }
        $initial = new VoterSetRecord(1, 1, $this->pairs('a', 'b', 'c'), null);
        $expanded = new VoterSetRecord(3, 2, $this->pairs('a', 'b', 'c', 'd'), 'add d');
        $latest = $replace ? new VoterSetRecord(3, 3, $this->pairs('b', 'c', 'd', 'e'), 'replace a with e') : $expanded;
        $pipe = $this->electAWithSavedSet($initial, 'b');
        $this->save('e', $expanded, 3);
        $this->network->restart('e');
        if ($replace) {
            $this->save('c', $latest, 4);
        }

        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $writer = $this->session('a', 'b')->writer();
        $receiver = $this->session('b', 'a');
        $before = count($pipe->deliveredFrames('a'));
        self::assertEquals(new VoterSetRecord(2, 1, $initial->voters, null), $b->peerMembershipVoting($receiver)->record);
        $coordinator = $this->coordinator('a');
        $replacement = $replace ? $this->network->server('c')->localVoting() : null;
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onLostLeadership')->willReturnCallback(
            static function () use ($a, $writer, $coordinator, $replacement): void {
                $a->onHeartbeat(new PeerHeartbeatDTO(4, 'b', true), $writer);
                if ($replacement !== null) {
                    $coordinator->reconcileVoterSet(['c' => [$replacement]], 4, $a->publishLocalVoting(...));
                }
            },
        );
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);

        $this->network->link('e', 'a');
        $this->network->run();
        self::assertSame(4, $this->state('a')->currentTerm);
        self::assertEquals($latest, $this->state('a')->record);
        self::assertSame('b', $coordinator->leaderId());
        self::assertFalse($coordinator->amLeader());
        self::assertFalse($coordinator->hasQuorum());
        self::assertSame($receiver, $this->session('b', 'a'));
        $received = $b->peerMembershipVoting($receiver);
        self::assertEquals($latest, $received->record);
        self::assertSame(3, $received->quorumSize);

        $this->network->within('a', $a->reconcileVoterSet(...));
        $this->network->run();
        $frames = array_map(PeerDTO::fromWire(...), array_slice($pipe->deliveredFrames('a'), $before));
        $voting = [];
        $claims = [];
        foreach ($frames as $frame) {
            if (!$frame instanceof PeerTopicChangeDTO || !$frame->change instanceof MembershipChange) {
                continue;
            }
            if ($frame->change->value instanceof MembershipVoting) {
                $voting[] = $frame->change->value;
            } elseif ($frame->change->value instanceof MembershipLeadershipClaim) {
                $claims[] = $frame->change->value;
            }
        }
        self::assertEquals([$received], $voting);
        self::assertEquals([new MembershipLeadershipClaim(4, false)], $claims);
    }

    public function testLostVoterFileReturnsAsAnObserverAndCannotMaintainTheOldMajority(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $this->addWorkerWithTerm(0);
        $ab = $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->link('b', 'c');
        $workerLink = $this->network->link('a', 'worker');
        $this->network->run();
        $this->assertWorkerInspection(null);

        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        $this->tick('a', 2.0);
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        $original = $this->state('a')->record;
        $worker = $this->network->server('worker');
        self::assertEquals($original, $worker->leaderVoterRecord());
        $this->assertWorkerInspection($original);
        self::assertNull($this->state('worker'));
        $active = $this->inspection('a');
        self::assertSame($original->toArray(), $active['voterSet']);
        self::assertSame(2, $active['quorumSize']);
        self::assertTrue($active['hasVote']);
        self::assertSame('active', $active['votingState']);

        unlink($this->directory . '/c/' . VoterSetStore::FILE_NAME);
        $this->network->restart('c');
        $this->network->link('c', 'a');
        $this->network->link('b', 'c');
        $this->network->run();
        $this->tick('a', 3.0);
        $this->network->run();

        self::assertEquals($original, $this->state('c')->record);
        self::assertNotSame($original->voters[2]->fileId, $this->state('c')->fileId);
        self::assertFalse($this->coordinator('c')->hasVote());
        self::assertSame('a', $this->coordinator('c')->leaderId());
        self::assertFalse($this->inspection('c')['hasVote']);
        foreach (self::INITIAL as $node) {
            self::assertSame(2, $this->coordinator($node)->onlineMasterCount());
            self::assertSame(2, $this->coordinator($node)->quorumSize());
        }

        $workerLink->cut();
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertNull($worker->leaderVoterRecord());
        $this->assertWorkerInspection(null);
        $this->network->link('a', 'worker');
        $this->network->run();
        $this->assertWorkerInspection($original);

        $ab->cut();
        $this->network->run();
        self::assertFalse($this->coordinator('a')->amLeader());
        self::assertSame(1, $this->coordinator('a')->onlineMasterCount());
        self::assertSame(2, $this->coordinator('a')->quorumSize());
        self::assertNull($worker->leaderVoterRecord());
        $this->assertWorkerInspection(null);
    }

    public function testWorkerInspectionUsesTheNewerRecordFromTheResumedLeadersHandshake(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $this->addWorkerWithTerm(0);
        $first = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        $this->save('a', $first, 1);
        $this->network->link('a', 'b');
        $link = $this->network->link('a', 'worker');
        $this->network->run();
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        $written = new VoterSetRecord(2, 1, $first->voters, null);
        $this->assertWorkerInspection($written);

        $held = $this->session('worker', 'a');
        $worker = $this->network->server('worker');
        $link->cut();
        $this->network->run();
        $this->assertWorkerInspection(null);

        $currentTerm = $this->coordinator('a')->term();
        $new = new VoterSetRecord($currentTerm, 2, $this->pairs('a', 'b'), 'remove c');
        $this->save('a', $new, $currentTerm, $first->voters[0]);
        $observedOnResume = false;
        $observer = $this->createStub(ProtectedModeCoordinator::class);
        $observer->method('onFreezeSessionReady')->willReturnCallback(
            function (PeerNodeSession $current) use ($held, $worker, $new, $written, &$observedOnResume): void {
                if ($current === $held) {
                    self::assertEquals($written, $worker->peerMembershipVoting($held)->record);
                    $this->assertWorkerInspection($new);
                    $observedOnResume = true;
                }
            },
        );
        $worker->registerProtectedMode($observer);
        $this->network->link('a', 'worker');
        $this->network->run();
        self::assertTrue($observedOnResume);
        $this->assertWorkerInspection($new);
        self::assertNull($this->state('worker'));
    }

    public function testAnExcludedMasterKeepsItsFileAndCannotRegainAVoteFromTheInitialList(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $old = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        $current = new VoterSetRecord(2, 2, $this->pairs('a', 'b'), 'remove c');
        foreach (self::INITIAL as $node) {
            $this->save($node, $node === 'c' ? $old : $current, 2);
            $this->network->restart($node);
        }

        $this->network->link('c', 'a');
        $this->network->run();
        self::assertEquals($current, $this->state('c')->record);
        self::assertSame($old->voters[2]->fileId, $this->state('c')->fileId);
        self::assertTrue($this->network->server('a')->isStartupKnownNode('c'));
        self::assertFalse($this->coordinator('c')->hasVote());
        self::assertFalse($this->coordinator('a')->hasQuorum());

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertTrue($this->coordinator('a')->hasQuorum());
        self::assertSame(2, $this->coordinator('a')->masterSetSize());
    }

    public function testTheThresholdChangesEvenWhenTheNumberOfLiveVotersDoesNot(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $node) {
            $this->addMaster($node);
        }
        $old = new VoterSetRecord(1, 1, $this->pairs('a', 'b', 'c'), null);
        $expanded = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), 'add d');
        foreach (['a', 'b'] as $node) {
            $this->save($node, $old, 1);
            $this->network->restart($node);
        }
        $this->save('e', $expanded, 2);
        $this->network->restart('e');
        $this->network->link('a', 'b');
        $this->network->run();
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame(2, $this->coordinator('a')->term());
        self::assertSame(2, $this->coordinator('a')->onlineMasterCount());
        self::assertSame(2, $this->coordinator('a')->quorumSize());

        $this->network->link('e', 'a');
        $this->network->run();
        self::assertEquals($expanded, $this->state('a')->record);
        self::assertEquals($old->voters[0], $this->state('a')->votedFor);
        self::assertSame(2, $this->coordinator('a')->term());
        self::assertSame(2, $this->coordinator('a')->onlineMasterCount());
        self::assertSame(3, $this->coordinator('a')->quorumSize());
        self::assertSame(3, $this->inspection('a')['quorumSize']);
        self::assertFalse($this->coordinator('a')->amLeader());
        self::assertFalse($this->coordinator('e')->hasVote());
    }

    public function testTheSameVoteCanBeRepeatedAfterRestartButTheOtherCandidateIsRefused(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->link('c', 'b');
        $this->network->run();

        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        $expected = $this->pairs('a')[0];
        self::assertEquals($expected, $this->state('b')->votedFor);
        self::assertTrue($this->coordinator('a')->amLeader());

        $this->network->restart('b');
        $ab = $this->network->link('a', 'b');
        $bc = $this->network->link('c', 'b');
        $this->network->run();
        self::assertEquals($expected, $this->state('b')->votedFor);
        $before = [count($ab->deliveredFrames('b')), count($bc->deliveredFrames('b'))];
        foreach (['a', 'c'] as $candidate) {
            $this->network->within($candidate, fn () => $this->network->server($candidate)->sendToNode(
                'b', PeerTestVoting::request($this->coordinator($candidate), 1, $candidate),
            ));
        }
        $this->network->run();
        foreach ([$ab, $bc] as $index => $pipe) {
            $frames = array_map(PeerDTO::fromWire(...), array_slice($pipe->deliveredFrames('b'), $before[$index]));
            $replies = array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerVoteReplyDTO));
            self::assertEquals([new PeerVoteReplyDTO(1, $index === 0, 'b', VoteStage::Election, 1, 1, 1)], $replies);
        }
        self::assertEquals($expected, $this->state('b')->votedFor);
    }

    public function testACutBetweenTheLeaderAndOneFollowerLeavesTheLeaderAndItsTermInPlace(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $ab = $this->electAWithSavedSet(new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null), 'b', 'c');
        $this->network->link('b', 'c');
        $this->network->run();

        // A master that loses a role on a membership observation takes its next deadline from the process clock.
        $now = $this->advance(hrtime(true) / 1e9, 0.5);
        foreach (['b', 'c'] as $node) {
            self::assertSame('a', $this->coordinator($node)->leaderId());
        }

        $ab->cut();
        $this->network->run();
        $now = $this->advance($now, 5.0);
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertFalse($this->coordinator('b')->amLeader(), 'A still leads with C, so B must not lead beside it');
        self::assertSame('a', $this->coordinator('c')->leaderId());
        self::assertNull($this->coordinator('b')->leaderId());
        foreach (self::INITIAL as $node) {
            self::assertSame(2, $this->coordinator($node)->term(), "Term of {$node} during the cut");
        }

        $this->network->link('a', 'b');
        $this->network->run();
        $this->advance($now, 3.0);
        self::assertTrue($this->coordinator('a')->amLeader());
        foreach (self::INITIAL as $node) {
            self::assertSame('a', $this->coordinator($node)->leaderId());
            self::assertSame(2, $this->coordinator($node)->term(), "Term of {$node} after the link returned");
        }
    }

    public function testTheFormerLeaderLearnsTheTermOfItsSuccessorFromTheNeighborTheyShare(): void
    {
        [$ab, $ac, $now] = $this->followAWithEveryLink();
        $ab->cut();
        $ac->hold('a');
        $this->network->run();
        // C is the first to doubt the silent leader, but B is the first whose own timeout expires.
        $this->tick('c', $now + 0.95);
        $this->tick('b', $now + 1.05);
        self::assertTrue($this->coordinator('a')->amLeader(), 'A still sees C, and no link joins it to B');
        $this->network->run();

        self::assertTrue($this->coordinator('b')->amLeader());
        self::assertSame(3, $this->coordinator('b')->term());
        self::assertFalse($this->coordinator('a')->amLeader());
        self::assertSame(3, $this->coordinator('a')->term());
        self::assertNull($this->coordinator('a')->leaderId());

        $ac->release('a');
        $this->network->run();
        $this->advance($now + 1.05, 3.0);
        self::assertTrue($this->coordinator('b')->amLeader());
        self::assertSame('b', $this->coordinator('c')->leaderId());
        self::assertSame(3, $this->coordinator('c')->term(), 'A, which hears no leader, does not win C over');
    }

    public function testANamedSuccessorWinsTheVoteOfAMasterThatHasNotHeardOfTheLeave(): void
    {
        [, $ac, $now] = $this->followAWithEveryLink();
        $ac->hold('a');
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server('a'));
        $this->network->within('a', static fn () => $topic->publishLeaving('b'));
        $this->network->run();
        self::assertSame('a', $this->coordinator('c')->leaderId());

        $this->tick('b', $now + 0.01);
        $this->network->run();
        self::assertTrue($this->coordinator('b')->amLeader());
        self::assertSame(3, $this->coordinator('b')->term());
        self::assertSame(3, $this->state('c')->currentTerm);
        self::assertEquals($this->pairs('b')[0], $this->state('c')->votedFor);
    }

    public function testOnlyTheAnswersToItsOwnRequestsConfirmTheRecordOfANewLeader(): void
    {
        [$ab, $ac] = $this->electAAmongLinkedMasters();
        $written = new VoterSetRecord(2, 1, $this->pairs(...self::INITIAL), null);
        $known = [];
        foreach (self::INITIAL as $node) {
            self::assertEquals($written, $this->state($node)->record);
            $known[$node] = $this->coordinator($node)->voterRecord();
        }
        self::assertSame(['a'], $this->coordinator('a')->confirmedVoterIds(), 'The topic has brought the record, and nobody has answered for it');
        self::assertSame([], $this->deliveredRecordRequests($ab));

        $this->tick('a', 1.5);
        $this->network->run();
        self::assertSame(self::INITIAL, $this->coordinator('a')->confirmedVoterIds());
        foreach (['b' => $ab, 'c' => $ac] as $node => $pipe) {
            self::assertEquals([new PeerVoterRecordDTO($written)], $this->deliveredRecordRequests($pipe));
            $frames = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($node));
            $answers = array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
            self::assertCount(1, $answers);
            $linked = array_values(array_diff(self::INITIAL, [$node]));
            self::assertEquals(new PeerVoterRecordStatusDTO($this->state($node)->fileId, 2, 2, 1, $linked), $answers[0]->reply);
            self::assertSame($known[$node], $this->coordinator($node)->voterRecord(), 'The record brought by the topic is not written again');
        }

        $this->tick('a', 2.0);
        $this->tick('a', 2.5);
        $this->network->run();
        self::assertCount(1, $this->deliveredRecordRequests($ab));
        self::assertCount(1, $this->deliveredRecordRequests($ac));
    }

    public function testALeavingLeaderNamesAMasterThatConfirmedItsRecordBeforeAFresherLink(): void
    {
        [$ab, $ac] = $this->electAAmongLinkedMasters(silent: 'c');
        $this->tick('a', 1.5);
        $this->network->run();
        self::assertSame(['a', 'b'], $this->coordinator('a')->confirmedVoterIds());
        $seen = $this->network->within('a', static fn (): array => array_map(
            static fn (string $node): float => Hilos::$cluster->registry()->node($node)->lastSeen, ['b', 'c'],
        ));
        self::assertLessThan($seen[1], $seen[0], 'C was met last, so the freshest link is not the one to follow');

        $this->network->within('a', $this->network->server('a')->prepareShutdown(...));
        $this->network->run();
        $last = PeerDTO::fromWire(array_last(array_filter($ab->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerTopicChangeDTO::MESSAGE_TYPE)));
        self::assertEquals(new MembershipLeaving('b'), $last->change->value);
    }

    public function testALeavingLeaderStopsAskingForItsRecord(): void
    {
        [$ab, $ac] = $this->electAAmongLinkedMasters();
        $a = $this->network->server('a');
        $this->network->within('a', $a->prepareShutdown(...));
        $this->network->run();
        $this->tick('a', 1.5);
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertFalse(new ReflectionProperty(PeerServer::class, 'requests')->getValue($a)->hasPending(), 'No outcome holds the shutdown back');
        $this->network->run();
        self::assertSame([], [...$this->deliveredRecordRequests($ab), ...$this->deliveredRecordRequests($ac)]);
    }

    public function testARecordRequestIsRefusedByAMasterThatCannotConfirmItsSender(): void
    {
        $this->electAAmongLinkedMasters();
        $this->network->addNode('worker', NodeRole::Slave, stateDirectory: $this->nodeDirectory('worker'));
        $this->network->link('a', 'worker');
        $this->network->run();
        $notLeader = [new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)];
        $kept = $this->coordinator('b')->voterRecord();
        $withoutSender = new VoterSetRecord(3, 2, $this->pairs('b', 'c'), 'remove a');
        $later = new VoterSetRecord(3, 1, $kept->voters, null);

        self::assertEquals($notLeader, $this->requestRecord('b', $withoutSender), 'The record gives its author no vote');
        self::assertEquals($notLeader, $this->requestRecord('worker', $later), 'A slave keeps no voter file');
        new ReflectionProperty(PeerServer::class, 'preparingShutdown')->setValue($this->network->server('b'), true);
        self::assertEquals($notLeader, $this->requestRecord('b', $later), 'B is leaving');
        self::assertSame($kept, $this->coordinator('b')->voterRecord());
        self::assertSame(2, $this->state('b')->currentTerm);

        $saved = $this->requestRecord('c', $later);
        self::assertSame(DeliveryOutcome::Done, $saved[0]->outcome);
        self::assertTrue($saved[0]->reply->confirms($later));
        self::assertEquals($later, $this->state('c')->record);
        self::assertEquals($later, $this->state('a')->record, 'C has passed it on by the topic');
    }

    public function testARecordTheNodeDoesNotLeadWithIsNotSent(): void
    {
        [$ab] = $this->electAAmongLinkedMasters();
        $outcomes = [];
        $sameContents = new VoterSetRecord(2, 1, $this->pairs(...self::INITIAL), null);
        $tell = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };
        $this->network->within('a', fn () => $this->network->server('a')->sendVoterRecord('b', $sameContents, $tell));
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $outcomes);
        self::assertSame([], $this->deliveredRecordRequests($ab));
    }

    public function testAVoteGivenToALinkedMasterIsSavedByAllFourMastersAndRaisesTheThresholdToThree(): void
    {
        [, , $now] = $this->followAWithEveryLink();
        $this->addMaster('d');
        $this->network->addNode('worker', NodeRole::Slave, stateDirectory: $this->nodeDirectory('worker'));
        foreach (self::INITIAL as $node) {
            $this->network->link($node, 'd');
            $this->network->run();
        }
        // A master that was never given a turn takes its leader for alive whatever the clock says.
        $this->tick('d', $now);
        $now = $this->advance($now, 0.5);
        $base = $this->coordinator('a')->voterRecord();
        self::assertSame(self::INITIAL, $this->coordinator('a')->confirmedVoterIds());
        self::assertEquals($base, $this->state('d')->record, 'D has saved the record of the leader in its own file');
        self::assertFalse($this->coordinator('d')->hasVote());
        $this->network->within('worker', $this->network->server('worker')->bindVoterSetControl(...));
        self::assertNull($this->network->within('worker', static fn (): ?VoterSetControl => Hilos::$cluster->voterSetControl()));

        $told = [];
        $tell = static function (VoterChangeOutcome $outcome) use (&$told): void {
            $told[] = $outcome;
        };
        $this->network->within('a', static fn () => Hilos::$cluster->voterSetControl()->grant('d', $base->number, 'grant d', $tell));
        $this->network->run();
        self::assertSame([], $told, 'The answer waits for a majority of the new voter set');
        for ($turn = 0; $turn < 5; ++$turn) {
            $now = $this->advance($now, 0.1);
            $this->tick('d', $now);
            $this->network->run();
        }

        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), 'grant d');
        self::assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 3)], $told);
        foreach (['a', 'b', 'c', 'd'] as $node) {
            self::assertEquals($written, $this->state($node)->record, "Record of {$node}");
            self::assertSame(3, $this->coordinator($node)->quorumSize(), "Threshold of {$node}");
            self::assertSame($written->toArray(), $this->inspection($node)['voterSet']);
            self::assertSame(2, $this->coordinator($node)->term(), "Term of {$node}");
        }
        self::assertTrue($this->coordinator('d')->hasVote());
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame('a', $this->coordinator('d')->leaderId());
    }

    public function testASnapshotCarriesTheTermOfAClaimLikeAChangeDoes(): void
    {
        $this->addMaster('a');
        $this->addMaster('b');
        $this->save('b', new VoterSetRecord(5, 1, $this->pairs('a', 'b'), null), 5);
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(5, $this->coordinator('a')->term());
        $b = $this->network->server('b');
        $snapshot = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($b)->publisher->snapshot();
        $gap = PeerTestMembership::change($snapshot->version + 2, $b->localVoting());
        $covering = new PeerTopicSnapshotDTO($snapshot->topic, $gap->version, $snapshot->picture->withChange(
            new MembershipChange(new MembershipLeadershipClaim(9, false)),
        ));
        $this->network->within('b', static function () use ($b, $gap, $covering): void {
            $b->sendToNode('a', $gap);
            $b->sendToNode('a', $covering);
        });
        $this->network->run();
        self::assertSame(9, $this->coordinator('a')->term());
        self::assertSame(9, $this->state('a')->currentTerm);
    }

    /** @return array{ScriptedPeerPipe, ScriptedPeerPipe, float} Links A–B and A–C of three linked masters that follow A, and their clock */
    private function followAWithEveryLink(): array
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        $this->save('b', $record, 1);
        $this->network->restart('b');
        $ac = $this->electAWithSavedSet($record, 'c');
        $ab = $this->network->link('a', 'b');
        $this->network->link('b', 'c');
        $this->network->run();
        $now = $this->advance(hrtime(true) / 1e9, 0.5);
        foreach (['b', 'c'] as $node) {
            self::assertSame('a', $this->coordinator($node)->leaderId());
        }
        return [$ab, $ac, $now];
    }

    /**
     * Elects A in term 2 while every master keeps a link to the others, B met before C. A has yet to send its first heartbeat.
     *
     * @param ?string $silent Master whose frames A stops receiving once the links stand
     * @return array{ScriptedPeerPipe, ScriptedPeerPipe} Links A–B and A–C
     */
    private function electAAmongLinkedMasters(?string $silent = null): array
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        foreach (self::INITIAL as $node) {
            $this->save($node, $record, 1);
            $this->network->restart($node);
        }
        $pipes = [];
        foreach (['b', 'c'] as $node) {
            $pipes[$node] = $this->network->link('a', $node);
            $this->network->run();
        }
        $this->network->link('b', 'c');
        $this->network->run();
        if ($silent !== null) {
            $pipes[$silent]->hold($silent);
        }
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame(2, $this->coordinator('a')->term());
        return array_values($pipes);
    }

    /**
     * @param string $to Node A sends the request to, past the check of its own leadership
     * @param VoterSetRecord $record Record to save
     * @return list<PeerRequestOutcome> Outcomes told to A
     */
    private function requestRecord(string $to, VoterSetRecord $record): array
    {
        $outcomes = [];
        $a = $this->network->server('a');
        $tell = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };
        $this->network->within('a', static fn () => $a->request($to, new PeerVoterRecordDTO($record), $tell));
        $this->network->run();
        return $outcomes;
    }

    /** @return list<PeerVoterRecordDTO> Requests of A to save a record delivered over this link */
    private function deliveredRecordRequests(ScriptedPeerPipe $pipe): array
    {
        $requests = array_filter($pipe->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerVoterRecordDTO::MESSAGE_TYPE);
        return array_map(PeerDTO::fromWire(...), array_values($requests));
    }

    /**
     * Gives each initial master a turn every tenth of a second, A first, and settles the wire after each turn.
     *
     * @param float $from Process-clock seconds of the last turn already taken
     * @param float $seconds Virtual time to play
     * @return float Process-clock seconds of the last turn taken
     */
    private function advance(float $from, float $seconds): float
    {
        $turns = (int)round($seconds * 10);
        for ($turn = 1; $turn <= $turns; ++$turn) {
            foreach (self::INITIAL as $node) {
                $this->tick($node, $from + $turn / 10);
                $this->network->run();
            }
        }
        return $from + $turns / 10;
    }

    /**
     * @param VoterSetRecord $record Saved set shared by the connected masters
     * @param string ...$peers The direct voters that grant A their votes
     * @return ScriptedPeerPipe Connection from A to the first direct voter
     */
    private function electAWithSavedSet(VoterSetRecord $record, string ...$peers): ScriptedPeerPipe
    {
        foreach (['a', ...$peers] as $node) {
            $this->save($node, $record, 1);
            $this->network->restart($node);
        }
        $links = [];
        foreach ($peers as $node) {
            $links[] = $this->network->link('a', $node);
        }
        $this->network->run();
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame(2, $this->coordinator('a')->term());
        return $links[0];
    }

    public function testOneInitialMasterAssemblesWithoutWaitingForAnOutsideMaster(): void
    {
        $this->addMaster('a', ['a']);
        $this->addMaster('b', ['a']);
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertTrue($this->coordinator('a')->voterSetReady());
        self::assertEquals(new VoterSetRecord(0, 1, $this->pairs('a'), null), $this->state('a')->record);
        self::assertNull($this->state('b'));
        self::assertFalse($this->coordinator('b')->voterSetReady());
    }

    public function testAnInitialMasterWithADifferentListIsReportedEvenWhileAnotherIsMissing(): void
    {
        $this->addMaster('a');
        $this->addMaster('b', ['a', 'b']);
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertNull($this->state('a'));
        self::assertFalse($this->coordinator('a')->voterSetReady());
        self::assertSame(MembershipVoting::STATE_CONFLICT, $this->network->server('a')->localVoting()->state);
        self::assertStringContainsString('Voter set conflict: first assembly disagrees at masters b', $this->diagnostics('a'));
    }

    public function testInterruptedAssemblyDoesNotReplaceARecordOnMeetingANewFileForTheSameName(): void
    {
        $this->addMaster('a', ['a', 'b']);
        $this->addMaster('b', ['a', 'b']);
        $record = new VoterSetRecord(0, 1, $this->pairs('a', 'b'), null);
        $this->save('a', $record, 0);
        $this->network->restart('a');
        $this->network->restart('b');
        self::assertNotSame($record->voters[1]->fileId, $this->pairs('b')[0]->fileId);

        $this->network->link('a', 'b');
        $this->network->run();
        foreach (['a', 'b'] as $node) {
            self::assertSame(MembershipVoting::STATE_CONFLICT, $this->network->server($node)->localVoting()->state);
            self::assertFalse($this->coordinator($node)->voterSetReady());
            self::assertStringContainsString('Voter set conflict: first assembly disagrees at masters a, b', $this->diagnostics($node));
        }
        self::assertEquals($record, $this->state('a')->record);
        self::assertNull($this->state('b'));
    }

    public function testAnActiveTermZeroRecordProvesElectionsBeganWithoutGivingAnEmptyMasterAFile(): void
    {
        $this->addMaster('a', ['a', 'b']);
        $this->addMaster('b', ['a', 'b']);
        $first = new VoterSetRecord(0, 1, $this->pairs('a', 'b'), null);
        $this->save('b', $first, 5);
        $link = $this->network->link('a', 'b');
        $this->network->run();
        self::assertFalse($this->coordinator('a')->voterSetReady());
        self::assertNull($this->state('a'));
        self::assertStringContainsString('waiting for a voter record with a positive author term', $this->diagnostics('a'));

        $link->cut();
        $this->network->run();
        unlink($this->directory . '/b/' . VoterSetStore::FILE_NAME);
        $this->network->restart('b');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertNull($this->state('a'), 'Losing the active observation does not reopen assembly');

        $this->save('b', new VoterSetRecord(5, 1, $first->voters, null), 5);
        $this->network->run();
        self::assertSame(5, $this->state('a')->currentTerm);
        self::assertSame(5, $this->state('a')->record->term);
        self::assertTrue($this->coordinator('a')->voterSetReady());
    }

    public function testFreshnessComparesAuthorTermThenNumberAndKeepsTheLocalVoteAtTheSameTerm(): void
    {
        $this->addMaster('a');
        $this->addMaster('b', ['b']);
        $this->addMaster('c', ['c']);
        $vote = $this->pairs('a')[0];
        $older = new VoterSetRecord(2, 4, $this->pairs('a', 'b'), 'older set');
        $higherTerm = new VoterSetRecord(3, 1, $this->pairs('b'), null);
        $higherNumber = new VoterSetRecord(3, 2, $this->pairs('c'), 'newer set');
        $this->save('a', $older, 7, $vote);
        $this->save('b', $higherTerm, 3);
        $this->save('c', $higherNumber, 3);

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertEquals(new VoterSetState($vote->fileId, 7, $vote, $higherTerm), $this->state('a'));
        self::assertEquals($higherTerm, $this->network->server('a')->localVoting()->record);

        $this->network->link('c', 'a');
        $this->network->run();
        self::assertEquals(new VoterSetState($vote->fileId, 7, $vote, $higherNumber), $this->state('a'));

        $this->addWorkerWithTerm(11);
        $this->network->link('worker', 'a');
        $this->network->run();
        self::assertEquals(new VoterSetState($vote->fileId, 11, null, $higherNumber), $this->state('a'));
    }

    public function testEqualVersionsWithDifferentSavedContentsPublishConflictAndKeepTheOriginalFile(): void
    {
        $this->addMaster('a');
        $this->addMaster('b');
        $local = new VoterSetRecord(5, 2, $this->pairs('a'), 'retained a');
        $neighbor = new VoterSetRecord(5, 2, $this->pairs('b'), 'retained b');
        $this->save('a', $local, 6);
        $this->save('b', $neighbor, 5);
        $this->network->link('b', 'a');
        $this->network->run();
        $original = $this->state('a');

        $this->network->run();
        $b = $this->network->server('b');
        $observed = $b->peerMembershipVoting($this->session('b', 'a'));
        self::assertSame(MembershipVoting::STATE_CONFLICT, $observed->state);
        self::assertEquals($local, $observed->record);
        self::assertEquals($original, $this->state('a'));
        self::assertFalse($this->coordinator('a')->voterSetReady());
        $conflict = $this->inspection('a');
        self::assertSame($local->toArray(), $conflict['voterSet']);
        self::assertSame(1, $conflict['quorumSize']);
        self::assertFalse($conflict['hasVote']);
        self::assertSame('conflict', $conflict['votingState']);
        self::assertFalse($conflict[ClusterCommandConstants::FIELD_HAS_QUORUM]);
        self::assertSame(1, substr_count($this->diagnostics('a'), 'Voter set conflict: masters a and b disagree at term 5, set 2'));
    }

    public function testResumeCanReconcileItsNewHandshakeAheadOfTheOldTopicWithoutRollingBack(): void
    {
        $this->addMaster('a');
        $this->addMaster('b');
        $old = new VoterSetRecord(5, 1, $this->pairs('a', 'b'), null);
        $new = new VoterSetRecord(6, 1, $old->voters, null);
        $this->save('b', $old, 5);
        $link = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $a = $this->network->server('a');
        $staleVoting = $a->peerMembershipVoting($held);
        self::assertEquals($old, $staleVoting->record);

        $link->cut();
        $this->network->run();
        self::assertEquals($old, $this->state('a')->record);
        self::assertSame(1, $this->coordinator('a')->onlineMasterCount());
        $this->save('b', $new, 6);
        $reconciledOnResume = false;
        $observer = $this->createStub(ProtectedModeCoordinator::class);
        $observer->method('onFreezeSessionReady')->willReturnCallback(
            function (PeerNodeSession $current) use ($a, $held, $new, $old, &$reconciledOnResume): void {
                if ($current === $held) {
                    self::assertEquals($new, $a->peerHandshakeVoting($held)->record);
                    self::assertEquals($old, $a->peerMembershipVoting($held)->record);
                    self::assertEquals($new, $this->state('a')->record);
                    $reconciledOnResume = true;
                }
            },
        );
        $a->registerProtectedMode($observer);
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertTrue($reconciledOnResume);
        self::assertSame($held, $this->session('a', 'b'));
        self::assertEquals($new, $this->state('a')->record);

        $this->network->within('a', static fn () => $held->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $this->session('a', 'b'));
        $this->network->within('a', static fn () => $a->onTopicChangeReceived($held, PeerTestMembership::change(3, $staleVoting)));
        self::assertNull($a->peerHandshakeVoting($held));
        self::assertNull($a->peerMembershipVoting($held));
        self::assertEquals($new, $this->state('a')->record);
    }

    /**
     * @param bool $observerFails Whether the quorum loss observer reports an ordinary failure
     * @param bool $recoverDuringLoss Whether a covering snapshot supersedes the gap during reconciliation
     */
    #[TestWith([false], 'ordinary gap')]
    #[TestWith([true], 'quorum loss observer fails')]
    #[TestWith([true, true], 'a covering snapshot supersedes deferred gap notifications')]
    public function testAMembershipGapSuspendsBothObservationsUntilACoveringSnapshot(
        bool $observerFails, bool $recoverDuringLoss = false,
    ): void
    {
        $this->addMaster('a');
        $this->addMaster('b');
        $record = new VoterSetRecord(5, 1, $this->pairs('a', 'b'), null);
        $this->save('b', $record, 5);
        $this->network->link('a', 'b');
        $this->network->run();
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $held = $this->session('a', 'b');
        $writer = $held->writer();
        $coordinator = $this->coordinator('a');
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($b);
        $this->network->within('b', static fn () => $topic->publishBrowserEntrance(BrowserEntranceState::Open));
        $this->network->run();
        $membership = $this->network->membership('a');
        $membership->recordsChanged = [];
        $observe = static function () use ($coordinator): array {
            $node = Hilos::$cluster->registry()->node('b');
            return [$node->online, $node->browserEntrance, $node->placementConfirmed(), $coordinator->onlineMasterCount()];
        };
        $open = [true, BrowserEntranceState::Open, true, 2];
        $stale = [true, null, false, 1];
        self::assertSame($open, $this->network->within('a', $observe));
        self::assertSame(2, $coordinator->quorumSize());
        self::assertTrue($coordinator->hasQuorum());
        self::assertEquals($record, $a->peerHandshakeVoting($held)->record);
        self::assertEquals($record, $a->peerMembershipVoting($held)->record);

        $snapshot = $topic->publisher->snapshot();
        $gap = PeerTestMembership::change($snapshot->version + 2, $b->localVoting());
        $coveringDuringLoss = $recoverDuringLoss ? new PeerTopicSnapshotDTO($snapshot->topic, $gap->version, $snapshot->picture) : null;
        $quorumObservations = [];
        $failure = new RuntimeException('Quorum observer could not finish');
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onQuorumLost')->willReturnCallback(
            static function () use (&$quorumObservations, $observe, $membership, $a, $writer, $coveringDuringLoss, $observerFails, $failure): void {
                $quorumObservations[] = [$observe(), $membership->recordsChanged];
                if ($coveringDuringLoss !== null) {
                    $a->onTopicSnapshotReceived($writer, $coveringDuringLoss);
                }
                if ($observerFails) {
                    throw $failure;
                }
            },
        );
        new ReflectionProperty(ClusterCoordinator::class, 'observer')->setValue($coordinator, $observer);

        $this->network->within('b', static fn () => $b->sendToNode('a', $gap));
        $this->network->within('b', $this->session('b', 'a')->writer()->write(...));
        $raised = null;
        try {
            $this->network->within('a', $writer->read(...));
        } catch (RuntimeException $raised) {
            // Observe the registry before the next tick can process any consequences of the failure.
        }
        self::assertSame($observerFails ? $failure : null, $raised);
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame($writer, $held->writer());
        self::assertNull($held->session->endReason());
        self::assertSame([[$stale, []]], $quorumObservations);
        $node = $this->network->within('a', static fn () => Hilos::$cluster->registry()->node('b'));
        self::assertSame([$node], $membership->recordsChanged);
        if ($recoverDuringLoss) {
            self::assertSame($open, $this->network->within('a', $observe));
            self::assertTrue($coordinator->hasQuorum());
            return;
        }

        self::assertSame($stale, $this->network->within('a', $observe));
        self::assertEquals($record, $this->state('a')->record);
        self::assertNull($a->peerHandshakeVoting($held));
        self::assertNull($a->peerMembershipVoting($held));
        self::assertFalse($coordinator->hasQuorum());

        $later = PeerTestMembership::change($gap->version + 1, $b->localVoting());
        $tooEarly = new PeerTopicSnapshotDTO($snapshot->topic, $gap->version, $snapshot->picture);
        $this->network->within('b', static function () use ($b, $later, $tooEarly): void {
            $b->sendToNode('a', $later);
            $b->sendToNode('a', $tooEarly);
        });
        $this->network->run();
        self::assertSame($stale, $this->network->within('a', $observe));
        self::assertFalse($coordinator->hasQuorum());
        self::assertSame([$node], $membership->recordsChanged);

        $covering = new PeerTopicSnapshotDTO($snapshot->topic, $later->version, $snapshot->picture);
        $this->network->within('b', static fn () => $b->sendToNode('a', $covering));
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame($open, $this->network->within('a', $observe));
        self::assertCount(2, $membership->recordsChanged);
        self::assertEquals($record, $this->state('a')->record);
        self::assertEquals($record, $a->peerHandshakeVoting($held)->record);
        self::assertEquals($record, $a->peerMembershipVoting($held)->record);
        self::assertTrue($coordinator->hasQuorum());
    }

    public function testTheFailedSaveNeverPublishesAConfirmedRecordOrRetriesInThisProcess(): void
    {
        $this->addMaster('a', ['a']);
        $temporary = $this->directory . '/a/' . VoterSetStore::FILE_NAME . '.tmp';
        mkdir($temporary);
        try {
            $this->tick('a', 0.0);
            $this->tick('a', 1.0);
            self::assertTrue($this->coordinator('a')->voterSetFailed());
            self::assertFalse($this->coordinator('a')->voterSetReady());
            self::assertFalse($this->coordinator('a')->amLeader());
            self::assertSame(0, $this->state('a')->currentTerm);
            self::assertSame(MembershipVoting::STATE_INITIAL, $this->network->server('a')->localVoting()->state);
        } finally {
            rmdir($temporary);
        }

        $this->tick('a', 5.0);
        self::assertNull($this->state('a')->votedFor);
        $this->network->restart('a');
        self::assertTrue($this->coordinator('a')->voterSetReady());
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame(1, $this->state('a')->record->term);
    }

    /**
     * @param ScriptedPeerPipe $pipe Same connection opened during first assembly
     * @param string $sender Master that first saved its vote
     * @param string $voteType Vote request or reply using the active fact; the poll before it needs none
     * @param VoterSetRecord $first Initial set kept by all three masters
     */
    private function assertVotingWireOrder(ScriptedPeerPipe $pipe, string $sender, string $voteType, VoterSetRecord $first): void
    {
        $facts = [];
        $voteAt = null;
        $firstActiveAt = null;
        $winnerAt = null;
        foreach ($pipe->deliveredFrames($sender) as $position => $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame->getType() === $voteType && $frame->stage !== VoteStage::Poll) {
                self::assertNull($voteAt);
                $voteAt = $position;
            }
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange
                && $frame->change->value instanceof MembershipVoting && $frame->change->value->state === MembershipVoting::STATE_ACTIVE) {
                $voting = $frame->change->value;
                $facts[] = $voting->record?->term ?? 0;
                if ($voting->record === null) {
                    self::assertEquals($first->voters, $voting->initialPairs);
                    $firstActiveAt = $position;
                } else {
                    self::assertEquals($first->voters, $voting->record->voters);
                    $winnerAt = $position;
                }
            }
        }
        self::assertSame([0, 1], $facts);
        self::assertNotNull($firstActiveAt);
        self::assertNotNull($voteAt);
        self::assertNotNull($winnerAt);
        self::assertGreaterThan($firstActiveAt, $voteAt);
        self::assertGreaterThan($voteAt, $winnerAt);
    }

    private function addWorkerWithTerm(int $term): void
    {
        $this->network->addNode('worker', NodeRole::Slave, stateDirectory: $this->nodeDirectory('worker'));
        $worker = $this->network->server('worker');
        $leadership = new MembershipLeadership();
        $leadership->refresh(['a' => new MembershipLeadershipClaim($term, true)]);
        new ReflectionProperty(PeerServer::class, 'membershipLeadership')->setValue($worker, $leadership);
        $this->network->within('worker', static function () use ($worker, $leadership): void {
            Hilos::$cluster->registerLeadership($leadership);
            Hilos::$cluster->registerPeerSessionInspector($worker);
        });
    }

    /** @return array<string, mixed> Local cluster command reply */
    private function inspection(string $node): array
    {
        return $this->network->within($node, static fn () => Hilos::$cluster->inspect());
    }

    private function assertWorkerInspection(?VoterSetRecord $record): void
    {
        $inspection = $this->inspection('worker');
        self::assertSame($record?->toArray(), $inspection['voterSet']);
        self::assertSame($record === null ? null : 2, $inspection['quorumSize']);
        self::assertNull($inspection['votingState']);
        self::assertNull($inspection[ClusterCommandConstants::FIELD_CONSENSUS_ROLE]);
        self::assertFalse($inspection['hasVote']);
        self::assertFalse($inspection[ClusterCommandConstants::FIELD_HAS_QUORUM]);
    }

    private function session(string $local, string $remote): PeerNodeSession
    {
        $link = array_find($this->network->server($local)->getClients(), static fn (PeerLink $link): bool =>
            $link->remoteIdentity()?->nodeId === $remote && $link->nodeSession()?->writer() === $link);
        return $link->nodeSession();
    }
}
