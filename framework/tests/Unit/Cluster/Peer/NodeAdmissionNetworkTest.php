<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Socket;

/**
 * Prepared nodes come into a running cluster, and its leader answers for each of them, over real peer servers.
 *
 * Masters 'm1' and 'm2' are the whole master set, and 'm1' leads. A scenario brings the newcomers itself. No node
 * here advertises an address, so none dials another by itself: the scenario lays every link, the ones to nodes
 * learned of from gossip too.
 */
final class NodeAdmissionNetworkTest extends TestCase
{
    /** Masters with a vote, a quorum of which is both */
    private const array VOTERS = ['m1', 'm2'];

    /** Database marker of another cluster */
    private const string FOREIGN_MARKER = 'ffffffffffffffffffffffffffffffff';

    private ScriptedPeerNetwork $network;

    /** Link between the two masters */
    private ScriptedPeerPipe $masters;

    private ?EventLoop $loop = null;

    /** State directory of the node that comes back blocked, once a scenario needs one */
    private string $directory = '';

    /** @var list<array{CommandClient, Socket}> Open command socket pairs */
    private array $consoles = [];

    /** @var array<string, PlacementEvents> Observers on the masters running placement */
    private array $events = [];

    /** @var array<string, NativePlacementExecutor> Starts and stops on each participating host */
    private array $executors = [];

    private ?int $requestNowMs = null;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
    }

    protected function tearDown(): void
    {
        foreach ($this->consoles as [$client, $console]) {
            $client->close();
            socket_close($console);
        }
        if ($this->loop !== null) {
            $server = $this->network->server('m1');
            $this->network->within('m1', static fn () => $server->detachEventLoop());
            $this->loop->close();
        }
        $this->network->close();
        if ($this->directory !== '') {
            array_map(unlink(...), glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    /** The entry slave has no record of the newcomer when it asks the leader. */
    public function testJoinAndRepeatKeepTheMastersAndRunningWorkWhileNewWorkStartsOnTheAcceptedNode(): void
    {
        $this->elect(placement: true);
        $this->addWorker('entry', ['slots=1']);
        $this->host('entry');
        $pipe = $this->network->link('entry', 'm1');
        $this->network->run();
        $leader = $this->network->within('m1', static fn (): ClusterPlacement => Hilos::$cluster->placement());
        $this->network->within('m1', static fn () => $leader->tick(self::now()));
        $this->network->run();
        $this->assertPlacement($leader, 'old', 'entry');
        $old = $leader->registry()->get('render:old');
        $starts = [];
        $lost = [];
        foreach (self::VOTERS as $id) {
            $starts[$id] = $this->network->server($id)->localStart();
            $this->events[$id]->onLostQuorum = static function () use (&$lost, $id): void {
                $lost[] = $id;
            };
        }
        $this->assertMasters($starts);
        self::assertFalse($this->network->within('entry', static fn (): bool => Hilos::$cluster->leadership()->hasQuorum()));

        $pipe->hold('m1');
        $this->addWorker('New', ['slots=4']);
        $this->host('New');
        $this->network->link('New', 'm1');
        $this->network->run();
        self::assertNull($this->registry('entry')->node('New'));
        $read = $this->sendJoin('entry', ' New ');
        $this->network->run();
        self::assertSame([], $read());
        self::assertNull($this->registry('entry')->node('New'));
        $this->assertMasters($starts);

        $pipe->release('m1');
        $this->network->run();
        self::assertEquals([$this->acceptance('New', 'admitted', 'ready')], $read());
        self::assertFalse($this->network->server('entry')->hasActiveRoute('New'));
        $this->assertMasters($starts);
        self::assertEquals($this->acceptance('New', 'already_admitted', 'ready'), $this->join('entry', 'New'));
        self::assertCount(2, array_filter($pipe->deliveredFrames('entry'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerLeaderCommandDTO::MESSAGE_TYPE));
        self::assertSame([], $this->executors['New']->executed);
        self::assertEquals($old, $leader->registry()->get('render:old'));
        $this->assertPlacement($leader, 'new', 'New');
        $this->assertMasters($starts);
        self::assertSame([], $lost);
        self::assertContains('joined New', $this->events['m1']->heard);
        self::assertContains('m1', $this->network->membership('entry')->joined);
        self::assertSame([], $this->network->membership('entry')->left);
        self::assertEquals($old, $leader->registry()->get('render:old'));
        self::assertSame([['render', 'old']], $this->executors['entry']->executed);
        foreach (self::VOTERS as $id) {
            self::assertSame([], $this->executors[$id]->executed);
        }
        foreach ($this->executors as $executor) {
            self::assertSame([], $executor->revoked);
        }
    }

    /** Local execution and a forwarded self-admission both identify the target's own start. */
    public function testLocalLeaderVoterAndSelfAdmission(): void
    {
        $this->elect();
        self::assertEquals($this->acceptance('m1', 'already_admitted', 'no_declared_capacity'), $this->join('m1', 'm1'));
        self::assertEquals($this->acceptance('m2', 'already_admitted', 'no_declared_capacity'), $this->join('m1', 'm2'));
        $this->addWorker('s', ['slots=1']);
        $this->network->link('s', 'm1');
        $this->network->run();
        self::assertEquals($this->acceptance('s', 'admitted', 'ready'), $this->join('s', 's'));
    }

    /** The command reports the new run and never orders a change to the saved placement mode. */
    public function testJoinAfterARestartRetainsTheBlockAndTheSingleRecord(): void
    {
        $this->elect();
        $this->addBlockedWorker();
        $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->join('m2', 's1');
        self::assertEquals($this->acceptance('s1', 'admitted', 'placement_blocked'), $first);

        $this->network->restart('s1');
        $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertEquals($this->acceptance('s1', 'rejoined', 'placement_blocked'), $this->join('m2', 's1'));
        self::assertSame($first->payload['acceptedStart'], $this->record('m1', 's1')->previousStart);
        self::assertNotSame($first->payload['acceptedStart'], $this->record('m1', 's1')->start);
        self::assertSame(['m1' => true, 'm2' => true, 's1' => true], $this->seenBy('m1'));
    }

    /** A cut link leaves the old start in the entry's registry until its session ends. */
    public function testJoinHonorsANewStartWhenTheEntryHasOnlyADisconnectedObservation(): void
    {
        $this->elect();
        $this->addWorker('s', ['slots=1']);
        $this->network->link('s', 'm1');
        $this->network->link('s', 'm2');
        $this->network->run();
        $first = $this->join('m2', 's');
        self::assertEquals($this->acceptance('s', 'admitted', 'ready'), $first);

        $this->network->restart('s');
        $this->network->link('s', 'm1');
        $this->network->run();
        self::assertFalse($this->network->server('m2')->hasActiveRoute('s'));
        self::assertSame($first->payload['acceptedStart'], $this->record('m2', 's')->start);
        self::assertNotSame($first->payload['acceptedStart'], $this->network->server('s')->localStart());
        self::assertEquals($this->acceptance('s', 'rejoined', 'ready'), $this->join('m2', 's'));
    }

    /** The operator can ask again after each final answer, including before the node states its mode. */
    public function testJoinReportsPendingThenRereadsReadinessForTheSameRun(): void
    {
        $this->elect();
        $this->addWorker('d1', ['slots=1']);
        $own = $this->network->link('m1', 'd1');
        $own->hold('m1');
        $this->network->run();
        self::assertEquals(CommandReplyDTO::ok('join', ['nodeId' => 'd1', 'result' => 'pending']), $this->join('m2', 'd1'));

        $counter = $this->network->link('d1', 'm1');
        $this->turn('d1', 'm1');
        $counter->hold('d1');
        $this->network->run();
        self::assertEquals($this->acceptance('d1', 'admitted', 'waiting_placement_mode'), $this->join('m2', 'd1'));
        $counter->release('d1');
        $own->release('m1');
        $this->network->run();
        self::assertEquals($this->acceptance('d1', 'already_admitted', 'ready'), $this->join('m2', 'd1'));
    }

    /** Only the leader's own refusal has a known explanation. */
    public function testJoinReportsOnlyTheHandshakeFactsTheLeaderKnows(): void
    {
        $this->elect();
        $foreign = new PeerMarkers([PeerMarkers::DATABASE => self::FOREIGN_MARKER], [PeerMarkers::DATABASE => 'another database']);
        $this->network->addNode('s1', NodeRole::Slave, markers: $foreign);
        self::assertEquals(CommandReplyDTO::error('join', 'Node s1: unknown_node'), $this->join('m2', 's1'));
        $this->network->link('s1', 'm1');
        $this->network->run();
        $detail = $this->network->server('m1')->lastHandshakeRefusal('s1');
        self::assertNotNull($detail);
        self::assertEquals(CommandReplyDTO::error('join', "Node s1: handshake_refused ({$detail})"), $this->join('m2', 's1'));

        $this->network->restart('s1', markers: PeerTestMarkers::shared());
        $link = $this->network->link('s1', 'm1');
        $this->network->run();
        $link->cut();
        $this->network->run();
        self::assertEquals(CommandReplyDTO::error('join', 'Node s1: node_offline'), $this->join('m2', 's1'));
    }

    /** The command stops routing as soon as the local leader loses its quorum. */
    public function testJoinRequiresQuorumOnTheLeaderAndAKnownLeaderAtEntry(): void
    {
        $this->elect(placement: true);
        $replies = [];
        $this->events['m1']->onLostQuorum = function () use (&$replies): void {
            self::assertFalse(Hilos::$cluster->leadership()->hasQuorum());
            $replies = ($this->sendJoin('m1', 'm1'))();
        };
        $this->masters->cut();
        $this->network->run();
        $this->network->outlast('m1', 'm2');
        self::assertEquals([CommandReplyDTO::error('join', 'Node m1: no_leader')], $replies);
        self::assertEquals(CommandReplyDTO::error('join', 'Node m1: no_leader'), $this->join('m1', 'm1'));
    }

    /** @param string $reason Why this attempt ends before the leader enters admission */
    #[TestWith(['not_leader'])]
    #[TestWith(['not_delivered'])]
    #[TestWith(['expired'])]
    public function testJoinEndsBeforeAdmission(string $reason): void
    {
        $this->requestNowMs = 100_000;
        $this->elect();
        $this->addWorker('s');
        $this->network->link('s', 'm1');
        $entry = 'm2';
        $requestLink = $this->masters;
        if ($reason === 'not_delivered') {
            $entry = 'entry';
            $this->addWorker($entry);
            $requestLink = $this->network->link($entry, 'm1');
        }
        $this->network->run();
        if ($reason === 'not_delivered') {
            $requestLink->cut();
        } else {
            $requestLink->hold($entry);
        }
        $this->network->run();
        $read = $this->sendJoin($entry, 's');
        $this->network->run();
        self::assertSame([], $read());
        if ($reason === 'not_delivered') {
            $this->network->outlast($entry, 'm1');
        } else {
            if ($reason === 'expired') {
                $this->requestNowMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
            } else {
                $this->network->within('m1', fn () => $this->leadership('m1')->noteTermSeen(2, 'm2'));
            }
            $requestLink->release($entry);
        }
        $this->network->run();
        self::assertEquals([CommandReplyDTO::error('join', "Node s: {$reason}")], $read());
        if ($reason === 'expired') {
            self::assertEquals($this->acceptance('s', 'admitted', 'no_declared_capacity'), $this->join('m2', 's'));
        }
    }

    /** @param bool $expiresOnReceipt Whether the receiving clock reaches the deadline as the session accepts the request */
    #[TestWith([false], 'before deadline')]
    #[TestWith([true], 'at deadline')]
    public function testForwardedJoinAnswersAfterTheLeaderFindsAConflictingVoterSet(bool $expiresOnReceipt): void
    {
        $this->requestNowMs = 100_000;
        $session = null;
        $requestPosition = null;
        $deadline = null;
        // The numbered receipt separates the incoming hold's deadline check from control dispatch.
        $this->elect(leaderRequestNowMs: function () use (
            $expiresOnReceipt, &$session, &$requestPosition, &$deadline,
        ): int {
            if ($expiresOnReceipt && $requestPosition !== null && $session->session->receivedThrough() >= $requestPosition) {
                return $deadline;
            }
            return $this->requestNowMs;
        });
        $this->addWorker('entry', requestNowMs: fn (): int => $this->requestNowMs);
        $this->addWorker('s');
        $pipe = $this->network->link('entry', 'm1');
        $this->network->link('s', 'm1');
        $this->network->run();
        $receiver = $this->endpoint($pipe, 'm1');
        $session = $receiver->nodeSession();
        self::assertNotNull($session);
        self::assertTrue($this->network->server('m1')->hasActiveRoute('s'));
        $admission = $this->network->within('m1', static fn (): NodeAdmissionControl => Hilos::$cluster->nodeAdmissionControl());
        $admittedStarts = new ReflectionProperty(NodeAdmissionControl::class, 'admittedStarts');
        self::assertArrayNotHasKey('s', $admittedStarts->getValue($admission));

        $pipe->hold('entry');
        $readReplies = $this->sendJoin('entry', 's');
        $read = static fn (): array => array_map(static fn (CommandReplyDTO $reply): array => $reply->toArray(), $readReplies());
        $this->network->run();
        self::assertSame([], $read());
        $held = $pipe->endFor('m1')->heldInput();
        self::assertNotNull($held);
        $line = array_find(explode("\n", $held),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerLeaderCommandDTO::MESSAGE_TYPE);
        self::assertNotNull($line, 'The join is already on its way to the leader');
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $request = PeerRequestWire::envelopeOf($data);
        self::assertNotNull($request);
        $deadline = $request->deadlineAtMs;
        $requestPosition = $data[PeerSessionWire::FIELD_SEQUENCE];
        self::assertLessThan($requestPosition, $session->session->receivedThrough());

        $leader = $this->leadership('m1');
        $saved = $leader->voterRecord();
        self::assertNotNull($saved);
        $this->addMaster('m3');
        $this->network->within('m3', function () use ($saved): void {
            $different = new VoterSetRecord($saved->term, $saved->number, [$saved->voters[0]], null);
            $this->leadership('m3')->persistVoterSet($saved->term, null, $different);
            $this->network->server('m3')->publishLocalVoting();
        });
        $this->network->link('m3', 'm1');
        $this->network->run();
        self::assertTrue($leader->voterSetConflicted());
        self::assertEquals($saved, $leader->voterRecord());
        self::assertSame($session, $receiver->nodeSession());
        self::assertSame($receiver, $session->writer());
        self::assertLessThan($deadline, $this->network->server('m1')->requestTimeMs());

        $pipe->release('entry');
        $this->network->run();
        $immediate = $read();
        self::assertGreaterThanOrEqual($requestPosition, $session->session->receivedThrough());
        self::assertSame($expiresOnReceipt ? $deadline : $this->requestNowMs, $this->network->server('m1')->requestTimeMs());
        self::assertArrayNotHasKey('s', $admittedStarts->getValue($admission));
        $this->requestNowMs = $deadline + TimeConstants::SECONDS_PER_HOUR * TimeConstants::MS_PER_SECOND;
        $this->network->run();
        $reason = $expiresOnReceipt ? 'expired' : 'not_leader';
        self::assertSame(
            ['before sender timeout' => [CommandReplyDTO::error('join', "Node s: {$reason}")->toArray()], 'after sender timeout' => []],
            ['before sender timeout' => $immediate, 'after sender timeout' => $read()],
        );
        $outcomes = array_filter($pipe->deliveredFrames('m1'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertEquals(
            [$expiresOnReceipt
                ? new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Expired)
                : new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)],
            array_values(array_map(PeerDTO::fromWire(...), $outcomes)),
        );
    }

    /** @param string $change What happens after the leader decides but before the entry reads the answer */
    #[TestWith(['term'])]
    #[TestWith(['deadline'])]
    #[TestWith(['lost'])]
    #[TestWith(['restart'])]
    #[TestWith(['resume'])]
    public function testJoinConfirmationAndIndependentRepeat(string $change): void
    {
        $this->requestNowMs = 100_000;
        $this->elect();
        $this->addWorker('s', ['slots=1']);
        $this->network->link('s', 'm1');
        $entry = 'm2';
        $requestLink = $this->masters;
        if ($change === 'resume') {
            $entry = 'entry';
            $this->addWorker($entry);
            $requestLink = $this->network->link($entry, 'm1');
        }
        $this->network->run();
        $requestLink->hold('m1');
        $read = $this->sendJoin($entry, 's');
        $this->network->run();
        self::assertSame([], $read());
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('s')->result, 'The leader already took the first decision');
        $accepted = $this->acceptance('s', 'admitted', 'ready');
        if ($change === 'lost' || $change === 'resume') {
            $requestLink->cut();
            $this->network->run();
            if ($change === 'lost') {
                $this->network->outlast($entry, 'm1');
            } else {
                $this->network->link($entry, 'm1');
            }
        } else {
            if ($change === 'deadline') {
                $this->requestNowMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
            } elseif ($change === 'term') {
                $this->network->within('m2', fn () => $this->leadership('m2')->onHeartbeat(new PeerHeartbeatDTO(2, 'm1', false)));
                self::assertSame('m1', $this->leadership('m2')->leaderId());
                self::assertSame(2, $this->leadership('m2')->term());
            } else {
                $this->network->restart('s');
                $this->network->link('s', 'm2');
                $this->network->run();
                self::assertTrue($this->network->server('m2')->hasActiveRoute('s'));
                self::assertNotSame($accepted->payload['acceptedStart'], $this->record('m2', 's')->start);
            }
            $requestLink->release('m1');
        }
        $this->network->run();
        if ($change === 'deadline' || $change === 'term' || $change === 'restart') {
            self::assertContains(PeerRequestOutcomeDTO::MESSAGE_TYPE,
                array_map(ScriptedPeerTransport::frameType(...), $requestLink->deliveredFrames('m1')));
        }
        if ($change === 'resume') {
            self::assertEquals([$accepted], $read());
        } else {
            self::assertEquals([CommandReplyDTO::ok('join', ['nodeId' => 's', 'result' => 'unknown'])], $read());
        }
        if ($change === 'restart') {
            $this->network->link('s', 'm1');
            $this->network->run();
        }
        if ($change === 'lost') {
            $this->network->link('m2', 'm1');
            $this->network->run();
            // The new session ended the leader's old one, costing it the majority until the next election.
            self::assertNull($this->leadership('m1')->leaderId());
            $this->network->within('m1', fn () => $this->leadership('m1')->tick(self::now() + 2.0));
            $this->network->run();
            self::assertTrue($this->leadership('m1')->amLeader());
            self::assertSame(2, $this->leadership('m1')->term());
        }
        if ($change === 'term') {
            // The neighbor's own claim told the leader of the later term, costing it the leadership until the next election.
            self::assertFalse($this->leadership('m1')->amLeader());
            self::assertSame(2, $this->leadership('m1')->term());
            foreach (['m1' => 1002.2, 'm2' => 1003.0] as $nodeId => $now) {
                $this->network->within($nodeId, fn () => $this->leadership($nodeId)->tick($now));
            }
            $this->network->within('m1', fn () => $this->leadership('m1')->tick(1003.2));
            $this->network->run();
            self::assertTrue($this->leadership('m1')->amLeader());
            self::assertSame(3, $this->leadership('m1')->term());
        }
        $result = $change === 'restart' ? 'rejoined' : 'already_admitted';
        self::assertEquals($this->acceptance('s', $result, 'ready'), $this->join('m1', 's'));
    }

    public function testAPreparedSlaveAndAMasterWithoutAVoteComeInWhileTheOthersKeepRunning(): void
    {
        $this->elect();
        $this->network->addNode('s1', NodeRole::Slave, ['slots=4']);
        $this->addMaster('m3');
        $this->network->link('s1', 'm1');
        $this->network->link('m3', 'm1');
        $this->network->run();

        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::Ready), $this->admit('s1'));
        self::assertEquals(
            $this->accepted('m3', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $this->admit('m3'),
        );
        self::assertSame(['m1' => true, 'm2' => true, 'm3' => false, 's1' => false], $this->seenBy('m2'), 'The leader told its neighbor of them');

        $this->network->link('s1', 'm2');
        $this->network->link('m3', 'm2');
        $this->network->link('m3', 's1');
        $this->network->run();

        foreach (['m1', 'm2', 'm3', 's1'] as $nodeId) {
            self::assertSame(['m1' => true, 'm2' => true, 'm3' => true, 's1' => true], $this->seenBy($nodeId));
        }
        foreach (['m1' => 'm2', 'm2' => 'm1'] as $nodeId => $neighbor) {
            self::assertSame([], $this->network->membership($nodeId)->left);
            self::assertNull($this->record($nodeId, $neighbor)->previousStart, 'The masters met once and never restarted');
        }
        self::assertTrue($this->leadership('m1')->amLeader());
        self::assertSame(1, $this->leadership('m1')->term(), 'Nobody asked for another election');
        self::assertFalse($this->leadership('m3')->hasVote());
        $this->network->within('m1', fn () => $this->leadership('m1')->tick(1003.0));
        $this->network->run();
        self::assertSame('m1', $this->leadership('m3')->leaderId());
    }

    /** The master without a vote was heard last, and still the leader hands over to the one that can win. */
    public function testALeavingLeaderNamesTheFollowerWithAVoteAndNotTheNewcomer(): void
    {
        $this->elect();
        $this->addMaster('m3');
        $links = ['m2' => $this->masters, 'm3' => $this->network->link('m3', 'm1')];
        $this->network->link('m3', 'm2');
        $this->network->run();
        self::assertTrue($this->admit('m3')->isAccepted());
        self::assertGreaterThan($this->record('m1', 'm2')->lastSeen, $this->record('m1', 'm3')->lastSeen);

        $this->network->within('m1', $this->network->server('m1')->prepareShutdown(...));
        $this->network->run();

        foreach ($links as $nodeId => $link) {
            $leaving = [];
            foreach (array_map(PeerDTO::fromWire(...), $link->deliveredFrames('m1')) as $frame) {
                if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange
                    && $frame->change->value instanceof MembershipLeaving) {
                    $leaving[] = $frame->change->value->successor;
                }
            }
            self::assertSame(['m2'], $leaving, "What {$nodeId} was told");
        }
    }

    public function testABlockedNodeThatRestartsRejoinsWithItsNewRunAndStaysBlocked(): void
    {
        $this->elect();
        $this->addBlockedWorker();
        $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::PlacementBlocked), $first);
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::AlreadyAdmitted, NodeWorkReadiness::PlacementBlocked), $this->admit('s1'));

        $this->network->restart('s1');
        $this->network->link('s1', 'm1');
        $this->network->run();

        $second = $this->admit('s1');
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Rejoined, NodeWorkReadiness::PlacementBlocked), $second);
        self::assertNotSame($first->acceptedStart, $second->acceptedStart);
        self::assertSame($first->acceptedStart, $this->record('m1', 's1')->previousStart);
        $snapshot = $this->registry('m1')->snapshot();
        self::assertSame(['m1', 'm2', 's1'], array_map(static fn (ClusterNode $node): string => $node->nodeId, $snapshot));
    }

    public function testANodeOfAnotherClusterIsRefusedWithItsReasonUntilItComesInWithTheRightMarkers(): void
    {
        $this->elect();
        $foreign = new PeerMarkers([PeerMarkers::DATABASE => self::FOREIGN_MARKER], [PeerMarkers::DATABASE => 'another database']);
        $this->network->addNode('s1', NodeRole::Slave, markers: $foreign);
        self::assertEquals($this->refused('s1', NodeAdmissionRefusal::UnknownNode), $this->admit('s1'));

        $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertEquals(
            $this->refused(
                's1',
                NodeAdmissionRefusal::HandshakeRefused,
                "Peer handshake from node 's1' names database marker '" . self::FOREIGN_MARKER . "', but this node reads '"
                . PeerTestMarkers::DATABASE_MARKER . "' from " . PeerTestMarkers::DATABASE_PLACE . ': the two nodes do not read one database',
            ),
            $this->admit('s1'),
        );
        self::assertEquals($this->refused('s2', NodeAdmissionRefusal::UnknownNode), $this->admit('s2'), 'Nobody refused another name');

        $this->network->restart('s1', markers: PeerTestMarkers::shared());
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertEquals($this->accepted('s1', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity), $this->admit('s1'));

        $pipe->cut();
        $this->network->run();
        self::assertTrue($this->registry('m1')->isOnline('s1'), 'Its session waits for the node to return');
        $offline = $this->refused('s1', NodeAdmissionRefusal::NodeOffline, name: 'Node s1', role: NodeRole::Slave);
        self::assertEquals($offline, $this->admit('s1'), 'The old reason went with the handshake that succeeded');
        $this->network->outlast('m1', 's1');
        self::assertEquals($offline, $this->admit('s1'));
    }

    /** The leader dials the newcomer while the newcomer dials the leader; the smaller id keeps the link it dialed. */
    public function testACounterDialIsPendingThenWaitsForTheModeAndThenIsReady(): void
    {
        $this->elect();
        $this->network->addNode('d1', NodeRole::Slave, ['slots=1']);
        $own = $this->network->link('m1', 'd1');
        $own->hold('m1');
        $this->network->run();
        $pending = new NodeAdmissionOutcome('d1', NodeAdmissionResult::Pending, null, null, null, null, null, false, null);
        self::assertEquals($pending, $this->admit('d1'), 'The hello of the leader is on its way');

        $counter = $this->network->link('d1', 'm1');
        $this->turn('d1', 'm1');
        $counter->hold('d1');
        $this->network->run();
        $first = $this->admit('d1');
        self::assertEquals(
            $this->accepted('d1', NodeAdmissionResult::Admitted, NodeWorkReadiness::WaitingPlacementMode), $first, 'No word of its mode yet',
        );

        $counter->release('d1');
        $own->release('m1');
        $this->network->run();
        self::assertEquals($this->accepted('d1', NodeAdmissionResult::AlreadyAdmitted, NodeWorkReadiness::Ready), $this->admit('d1'));

        $this->network->restart('d1');
        $this->network->link('d1', 'm1');
        $this->network->run();
        $start = $this->network->server('d1')->localStart();
        self::assertFalse($first->matchesAccepted('d1', $start), 'A late answer accepts the run that is gone');
        self::assertTrue($this->admit('d1')->matchesAccepted('d1', $start));
    }

    /** The leader still owes the node a freeze picture on its loop, and that holds the handshake back past a cut of the link. */
    public function testASessionThatIsNotHandedOverYetIsPending(): void
    {
        $this->elect();
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $server = $this->network->server('m1');
        $this->network->within('m1', static fn () => $server->attachEventLoop($loop));
        $this->network->addNode('s1', NodeRole::Slave);
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        self::assertFalse($this->registry('m1')->isOnline('s1'));
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        $this->network->within('m1', $this->endpoint($pipe, 'm1')->close(...));
        self::assertNotNull($server->placementModeSession('s1'), 'The session waits for the node to return');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        $this->network->link('s1', 'm1');
        $this->network->run();
        for ($turn = 0; $turn < 32 && !$this->registry('m1')->isOnline('s1'); ++$turn) {
            $this->network->within('m1', $loop->tick(...));
        }
        self::assertSame(NodeAdmissionResult::Admitted, $this->admit('s1')->result);
    }

    /**
     * A new run waits until every link of the previous one is closed, and that takes the leader more than one turn.
     * The leader accepts neither run meanwhile, whatever happens to the link of the new one.
     *
     * @param bool $lost Whether the link of the new run closes during that wait
     */
    #[TestWith([false], 'the new run stays')]
    #[TestWith([true], 'the new run loses its link')]
    public function testANewRunIsPendingWhileTheLinksOfThePreviousOneClose(bool $lost): void
    {
        $this->elect();
        $this->network->addNode('s1', NodeRole::Slave);
        $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        for ($link = 0; $link <= PeerCleanup::STEPS_PER_TURN; ++$link) {
            $this->network->settleResumeBeforeOldClose($this->network->link('s1', 'm1'), 's1', 'm1');
        }
        $this->network->restart('s1', silently: true);
        self::assertSame($first->acceptedStart, $this->admit('s1')->acceptedStart, 'Nobody heard of the restart yet');

        $fresh = $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);

        if ($lost) {
            $this->network->within('m1', $this->endpoint($fresh, 'm1')->close(...));
            self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        }
        $this->network->run();
        self::assertEquals(
            $lost
                ? $this->refused('s1', NodeAdmissionRefusal::NodeOffline, name: 'Node s1', role: NodeRole::Slave)
                : $this->accepted('s1', NodeAdmissionResult::Rejoined, NodeWorkReadiness::NoDeclaredCapacity),
            $this->admit('s1'),
        );
    }

    /** The node returns on the session that lost its link: the leader has read its hello and waits for its confirmation. */
    public function testANodeThatResumesItsSessionIsPendingUntilTheLinkWorks(): void
    {
        $this->elect();
        $this->network->addNode('s1', NodeRole::Slave);
        $pipe = $this->network->link('s1', 'm1');
        $this->network->run();
        $first = $this->admit('s1');
        $pipe->cut();
        $this->network->run();
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('s1')->refusal);

        $lost = $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertTrue($this->registry('m1')->isOnline('s1'), 'The node never left');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        $this->network->within('m1', $this->endpoint($lost, 'm1')->markShouldClose(...));
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('s1')->refusal, 'A link that closes brings nobody in');

        $this->network->run();
        $this->network->link('s1', 'm1');
        $this->turn('s1', 'm1');
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('s1')->result);
        $this->network->run();
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('s1')->result);
        self::assertSame($first->acceptedStart, $this->admit('s1')->acceptedStart);
    }

    /**
     * The leader dials the newcomer, its dial wins the tie-break, and the hello of the newcomer is refused for it.
     * A new name has one run, so the dial that won leads to that run and brings it in with no other attempt.
     */
    public function testANewNameComesInOverTheDialOfTheLeaderThatItsOwnHelloLostTo(): void
    {
        $this->elect();
        $this->network->addNode('node-d', NodeRole::Slave);
        $own = $this->network->link('m1', 'node-d');
        $own->hold('node-d');
        $this->network->run();

        $counter = $this->network->link('node-d', 'm1');
        $this->network->run();
        self::assertFalse($this->welcome($counter, 'm1')->keepNew);
        self::assertSame(NodeAdmissionResult::Pending, $this->admit('node-d')->result);

        $own->release('node-d');
        $this->network->run();
        self::assertTrue($this->welcome($own, 'node-d')->keepNew);
        self::assertEquals($this->accepted('node-d', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity), $this->admit('node-d'));
    }

    /**
     * The same tie-break on a known name: the leader still dials the run that is gone, and cannot tell its silence from
     * that of the new run. The hello of the new run is refused until that dial ends, and the leader accepts neither run.
     */
    public function testARestartedNodeIsPendingWhileTheLeaderStillDialsItsPreviousRun(): void
    {
        $this->elect();
        $this->addMaster('m3');
        $working = $this->network->link('m3', 'm1');
        $this->network->run();
        $first = $this->admit('m3');
        self::assertEquals($this->accepted('m3', NodeAdmissionResult::Admitted, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $first);

        $working->cut();
        $this->network->run();
        $stale = $this->network->link('m1', 'm3');
        $stale->hold('m3');
        $this->network->run();
        $this->network->restart('m3', silently: true);
        $this->registerCoordinator('m3');
        $counter = $this->network->link('m3', 'm1');
        $this->network->run();
        self::assertFalse($this->welcome($counter, 'm1')->keepNew);
        self::assertSame($first->acceptedStart, $this->record('m1', 'm3')->start, 'The registry knows the previous run alone');
        self::assertEquals(
            new NodeAdmissionOutcome('m3', NodeAdmissionResult::Pending, null, null, 'Node m3', NodeRole::Master, null, false, null),
            $this->admit('m3'),
        );

        $stale->cut();
        $this->network->run();
        self::assertSame(NodeAdmissionRefusal::NodeOffline, $this->admit('m3')->refusal, 'The refused hello is not taken up again');

        $fresh = $this->network->link('m3', 'm1');
        $this->network->run();
        self::assertTrue($this->welcome($fresh, 'm1')->keepNew);
        $second = $this->admit('m3');
        self::assertEquals($this->accepted('m3', NodeAdmissionResult::Rejoined, NodeWorkReadiness::NoDeclaredCapacity, NodeRole::Master), $second);
        self::assertNotSame($first->acceptedStart, $second->acceptedStart);
        self::assertSame($first->acceptedStart, $this->record('m1', 'm3')->previousStart);
    }

    public function testTheServerRemembersTheLastRefusalOfTheLast64Names(): void
    {
        $this->elect();
        $server = $this->network->server('m1');
        $server->recordHandshakeRefusal('n0', 'first');
        $server->recordHandshakeRefusal('n1', 'first');
        $server->recordHandshakeRefusal('n0', 'second');
        for ($number = 2; $number < 64; ++$number) {
            $server->recordHandshakeRefusal('n' . $number, 'first');
        }
        self::assertSame('first', $server->lastHandshakeRefusal('n1'), 'All 64 names fit');

        $server->recordHandshakeRefusal('n64', 'first');

        self::assertNull($server->lastHandshakeRefusal('n1'), 'The name refused longest ago gave its place up');
        self::assertSame('second', $server->lastHandshakeRefusal('n0'), 'A repeated refusal is a later one');
        self::assertSame('first', $server->lastHandshakeRefusal('n64'));
    }

    /** A seed is known by its address before any link named it, and by its name after the first one did. */
    public function testTheStartupConfigurationKnowsVotersSeedsAndTheNodeItself(): void
    {
        $this->elect();
        $seed = new PeerAddress('10.0.0.5', 9000);
        $this->network->addNode('s1', NodeRole::Slave);
        $this->network->addNode('s2', NodeRole::Slave);
        $this->network->link('m1', 's1', seedAddress: $seed);
        $this->network->link('s2', 'm1');
        $this->network->run();
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('m1')->result);
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('m2')->result);
        self::assertTrue($this->admit('m2')->hasVote);
        self::assertSame(NodeAdmissionResult::AlreadyAdmitted, $this->admit('s1')->result);
        self::assertSame(NodeAdmissionResult::Admitted, $this->admit('s2')->result);
        self::assertTrue($this->network->server('s2')->isStartupKnownNode('s2'), 'A slave has no master set to name it');
        self::assertTrue($this->network->server('s2')->hasActiveRoute('s2'), 'Nor does it need a link to itself');

        $this->network->within('m1', static function () use ($seed): void {
            $server = new PeerServer(
                '127.0.0.1', 0, Hilos::$cluster->identity(), [$seed], PeerTestTls::unread(), PeerTestMarkers::shared(),
                ...PeerTestVoting::startup(Hilos::$cluster->identity()),
            );
            $registry = Hilos::$cluster->registry();
            $registry->mergeMembership(NodeIdentity::of('s3', 'Node s3', NodeRole::Slave, [], new PeerAddress('10.0.0.5', 9000)), 1.0);
            $registry->mergeMembership(NodeIdentity::of('s4', 'Node s4', NodeRole::Slave, [], new PeerAddress('10.0.0.5', 9001)), 1.0);
            self::assertTrue($server->isStartupKnownNode('s3'));
            self::assertFalse($server->isStartupKnownNode('s4'));
        });
    }

    /**
     * @param bool $placement Install the placement observers before the election
     * @param ?Closure(): int $leaderRequestNowMs Override only the leader's request clock
     */
    private function elect(bool $placement = false, ?Closure $leaderRequestNowMs = null): void
    {
        foreach (self::VOTERS as $nodeId) {
            $this->addMaster($nodeId, $placement, $nodeId === 'm1' ? $leaderRequestNowMs : null);
        }
        $this->masters = $this->network->link('m2', 'm1');
        $this->network->run();
        $this->network->within('m1', static function (): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        self::assertTrue($this->leadership('m1')->amLeader());
        $this->network->within('m1', fn () => $this->leadership('m1')->tick(1002.1));
        $this->network->run();
        self::assertSame('m1', $this->leadership('m2')->leaderId());
    }

    /** Add the same saved block for the direct and socket checks. */
    private function addBlockedWorker(): void
    {
        $this->directory = (string)tempnam(sys_get_temp_dir(), 'hilos-node-admission');
        unlink($this->directory);
        mkdir($this->directory);
        file_put_contents($this->directory . '/' . NodePlacementModeStore::FILE_NAME, '{"version":1,"mode":"blocked","revision":3}');
        $this->network->addNode('s1', NodeRole::Slave, ['slots=4'], stateDirectory: $this->directory);
    }

    /**
     * @param string $nodeId Slave that learns its leader through membership
     * @param list<string> $capabilities Tags advertised by the slave
     * @param ?Closure(): int $requestNowMs Request clock for this node
     */
    private function addWorker(string $nodeId, array $capabilities = [], ?Closure $requestNowMs = null): void
    {
        $this->network->addNode($nodeId, NodeRole::Slave, $capabilities, requestNowMs: $requestNowMs);
        $server = $this->network->server($nodeId);
        $this->network->within($nodeId, static function () use ($server): void {
            Closure::bind(static function () use ($server): void {
                $server->membershipLeadership = new MembershipLeadership();
                Hilos::$cluster->registerLeadership($server->membershipLeadership);
            }, null, PeerServer::class)();
            $server->bindLeaderCommands();
        });
    }

    /** @param string $nodeId Node running the placement protocol */
    private function host(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $executor = new NativePlacementExecutor();
        $this->executors[$nodeId] = $executor;
        $placement = new ClusterPlacement($nodeId, $server, $executor);
        $this->network->within($nodeId, function () use ($nodeId, $server, $placement): void {
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
            if (in_array($nodeId, self::VOTERS, true)) {
                $this->events[$nodeId] = new PlacementEvents($placement);
                Hilos::$cluster->registerMembershipObserver($this->events[$nodeId]);
            }
        });
    }

    /** @return float Placement's monotonic clock in seconds */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /** @param array<string, string> $starts Original runs of the two voting masters */
    private function assertMasters(array $starts): void
    {
        foreach ($starts as $id => $start) {
            $coordinator = $this->leadership($id);
            self::assertSame($start, $this->network->server($id)->localStart());
            $this->network->within($id, function () use ($coordinator, $id, $starts): void {
                self::assertTrue($coordinator->hasQuorum());
                self::assertSame('m1', $coordinator->leaderId());
                self::assertSame(1, $coordinator->term());
                self::assertSame($id === 'm1', $coordinator->amLeader());
                self::assertSame(2, $coordinator->masterSetSize());
                self::assertSame(2, $coordinator->quorumSize());
                foreach (self::VOTERS as $voter) {
                    self::assertTrue($coordinator->isVoter($voter));
                    self::assertSame($starts[$voter], $this->record($id, $voter)->start);
                }
                self::assertFalse($coordinator->isVoter('New'));
            });
            self::assertFalse(array_any($this->events[$id]->heard, static fn (string $event): bool => str_starts_with($event, 'left ')));
        }
    }

    /**
     * @param ClusterPlacement $leader Leader's placement engine
     * @param string $index New demand for this instance
     * @param string $host Expected executing node
     */
    private function assertPlacement(ClusterPlacement $leader, string $index, string $host): void
    {
        $this->executors[$host]->waitsForWorker = true;
        self::assertSame($host, $this->network->within('m1', static fn () => $leader->placeAgentOnBestNode('render', $index)));
        $this->network->run();
        self::assertSame([['render', $index]], $this->executors[$host]->executed);
        self::assertSame(PlacementState::Placing, $leader->registry()->get('render:' . $index)->state);
        $this->executors[$host]->waitsForWorker = false;
        $this->network->within($host, static function () use ($index): void {
            $hosting = Hilos::$cluster->placement();
            $hosting->noteAgentStarted('render', $index, placementId: $hosting->localPlacementId('render:' . $index));
        });
        $this->network->run();
        $record = $leader->registry()->get('render:' . $index);
        self::assertSame(PlacementState::Started, $record->state);
        self::assertTrue($record->workerStarted);
        self::assertSame($host, $record->nodeId);
    }

    /**
     * @param string $origin Master process that reads the command
     * @param string $nodeId Requested node
     * @return Closure(): list<CommandReplyDTO> Reads every reply now available on the command socket
     */
    private function sendJoin(string $origin, string $nodeId): Closure
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $console] = $pair;
        self::assertTrue(socket_set_nonblock($socket));
        self::assertTrue(socket_set_nonblock($console));
        $client = new CommandClient($socket, new CommandServer('127.0.0.1', 0));
        $this->consoles[] = [$client, $console];
        $request = new CommandRequestDTO('join', CliCommands::CLUSTER_JOIN, [CommandConstants::FIELD_NODE_ID => $nodeId]);
        $line = $request->toJson() . "\n";
        self::assertSame(strlen($line), socket_write($console, $line));
        $this->network->within($origin, $client->read(...));
        return function () use ($origin, $client, $console): array {
            $this->network->within($origin, $client->write(...));
            $bytes = '';
            // warning-suppressed: a nonblocking console may have no reply yet
            while (($chunk = @socket_read($console, 65_536)) !== false && $chunk !== '') {
                $bytes .= $chunk;
            }
            socket_clear_error($console);
            return array_map(CommandReplyDTO::fromJson(...), array_values(array_filter(explode("\n", $bytes))));
        };
    }

    /**
     * @param string $origin Node taking the request
     * @param string $nodeId Requested node
     * @return CommandReplyDTO The single answer after the network settles
     */
    private function join(string $origin, string $nodeId): CommandReplyDTO
    {
        $read = $this->sendJoin($origin, $nodeId);
        $this->network->run();
        $replies = $read();
        self::assertCount(1, $replies);
        return $replies[0];
    }

    /**
     * @param string $nodeId Node with a known run in the test network
     * @param string $result Expected acceptance
     * @param string $readiness Expected work readiness
     * @return CommandReplyDTO Exact accepted payload for this run
     */
    private function acceptance(string $nodeId, string $result, string $readiness): CommandReplyDTO
    {
        $voter = in_array($nodeId, self::VOTERS, true);
        return CommandReplyDTO::ok('join', [
            'nodeId' => $nodeId, 'result' => $result, 'name' => 'Node ' . $nodeId, 'role' => $voter ? 'master' : 'slave',
            'acceptedStart' => $this->network->server($nodeId)->localStart(), 'hasVote' => $voter, 'workReadiness' => $readiness,
        ]);
    }

    /**
     * Brings up a master that counts the quorum over the master set, whether the set names it or not.
     *
     * @param string $nodeId Id of the master
     * @param bool $placement Whether to bind placement before electing a leader
     * @param ?Closure(): int $requestNowMs Request clock for this node
     */
    private function addMaster(string $nodeId, bool $placement = false, ?Closure $requestNowMs = null): void
    {
        $this->network->addNode($nodeId, requestNowMs: $requestNowMs ?? fn (): int => $this->requestNowMs ?? TimeHelper::nowMs());
        if ($placement) {
            $this->host($nodeId);
        }
        $this->registerCoordinator($nodeId);
    }

    /** @param string $nodeId Master whose present run gets its consensus: a restart leaves the one before behind */
    private function registerCoordinator(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $events = $this->events[$nodeId] ?? new NullLeadershipObserver();
        $this->network->within($nodeId, static function () use ($nodeId, $server, $events): void {
            $coordinator = PeerTestVoting::coordinator(
                new ClusterConsensusConfig($nodeId, self::VOTERS, 2, 1000, 1000, 100), $server, $events,
            );
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            $server->bindLeaderCommands();
        });
    }

    /** @param string ...$nodeIds Nodes that take one turn each, in this order */
    private function turn(string ...$nodeIds): void
    {
        foreach ($nodeIds as $nodeId) {
            $server = $this->network->server($nodeId);
            $this->network->within($nodeId, static fn () => $server->onTick());
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to look at
     * @param string $nodeId Node at one of its ends
     * @return PeerLink Link of that node on the connection
     */
    private function endpoint(ScriptedPeerPipe $pipe, string $nodeId): PeerLink
    {
        $link = array_find($this->network->server($nodeId)->getClients(), static fn ($link): bool => $link->getSocket() === $pipe->endFor($nodeId));
        self::assertInstanceOf(PeerLink::class, $link);

        return $link;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection whose dialer has read the answer to its hello
     * @param string $acceptor Node that accepted the connection
     * @return PeerWelcomeDTO That answer, with the verdict on the link
     */
    private function welcome(ScriptedPeerPipe $pipe, string $acceptor): PeerWelcomeDTO
    {
        $welcome = PeerDTO::fromWire($pipe->deliveredFrames($acceptor)[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);

        return $welcome;
    }

    /**
     * @param string $nodeId Node to admit
     * @return NodeAdmissionOutcome Answer of master 'm1'
     */
    private function admit(string $nodeId): NodeAdmissionOutcome
    {
        return $this->network->within('m1', static fn (): NodeAdmissionOutcome => Hilos::$cluster->nodeAdmissionControl()->admit($nodeId));
    }

    /**
     * @param string $nodeId Node without a vote that is accepted with its present run
     * @param NodeAdmissionResult $result How it is accepted
     * @param NodeWorkReadiness $readiness What the leader says of placed work on it
     * @param NodeRole $role Role it announced
     * @return NodeAdmissionOutcome The whole answer
     */
    private function accepted(
        string $nodeId, NodeAdmissionResult $result, NodeWorkReadiness $readiness, NodeRole $role = NodeRole::Slave,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome(
            $nodeId, $result, null, null, 'Node ' . $nodeId, $role, $this->network->server($nodeId)->localStart(), false, $readiness,
        );
    }

    /**
     * @param string $nodeId Node without a vote that is refused
     * @param NodeAdmissionRefusal $refusal Why it is refused
     * @param ?string $detail Reason of its refused handshake
     * @param ?string $name Name the leader knows of it
     * @param ?NodeRole $role Role the leader knows of it
     * @return NodeAdmissionOutcome The whole answer
     */
    private function refused(
        string $nodeId, NodeAdmissionRefusal $refusal, ?string $detail = null, ?string $name = null, ?NodeRole $role = null,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome($nodeId, NodeAdmissionResult::Refused, $refusal, $detail, $name, $role, null, false, null);
    }

    /**
     * @param string $nodeId Master to ask
     * @return ClusterCoordinator Its consensus
     */
    private function leadership(string $nodeId): ClusterCoordinator
    {
        $leadership = $this->network->within($nodeId, static fn (): mixed => Hilos::$cluster->leadership());
        self::assertInstanceOf(ClusterCoordinator::class, $leadership);

        return $leadership;
    }

    /**
     * @param string $nodeId Node to ask
     * @return ClusterRegistry Its registry
     */
    private function registry(string $nodeId): ClusterRegistry
    {
        return $this->network->within($nodeId, static fn (): ClusterRegistry => Hilos::$cluster->registry());
    }

    /**
     * @param string $nodeId Node to ask
     * @param string $peerId Node to ask about
     * @return ClusterNode Record the first holds of the second
     */
    private function record(string $nodeId, string $peerId): ClusterNode
    {
        $record = $this->registry($nodeId)->node($peerId);
        self::assertNotNull($record);

        return $record;
    }

    /**
     * @param string $nodeId Node to ask
     * @return array<string, bool> Whether each node it knows is online, keyed by node id in the order of the ids
     */
    private function seenBy(string $nodeId): array
    {
        $seen = [];
        foreach ($this->registry($nodeId)->snapshot() as $node) {
            $seen[$node->nodeId] = $node->online;
        }
        ksort($seen);

        return $seen;
    }
}
