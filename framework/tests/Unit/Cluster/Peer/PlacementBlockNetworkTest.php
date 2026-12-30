<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterLeaderCommandEnd;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandResultDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\CommandServer;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionProperty;
use Socket;

/**
 * What a placement block does to work, over real peer servers and registries (HIL-2778).
 *
 * Master 'a' leads and has no room of its own unless a case gives it some; slave 's' has the most room and slave
 * 't' less, so new work goes to 's' whenever its mode allows. Master 'b' leads a set of its own and takes the
 * nodes over with a later term. Retries are driven by the time a case gives to the placement pass.
 */
final class PlacementBlockNetworkTest extends TestCase
{
    private const float RETRY_INTERVAL_SECONDS = 5.0;

    private const int NATIVE_TURNS = 64;

    /** Less than a frame of a handshake, so what follows the welcome of a node is still unsent when it is read */
    private const int NARROW_PIPE_BYTES = 256;

    private ScriptedPeerNetwork $network;

    private ScriptedPeerPipe $targetLink;

    private string $root = '';

    /** @var array<string, ClusterPlacement> Placement of each node, in its current incarnation */
    private array $placements = [];

    /** @var array<string, NativePlacementExecutor> What each node started and stopped */
    private array $executors = [];

    /** @var array<string, PlacementEvents> What the peer server of each master reported */
    private array $events = [];

    private ?EventLoop $loop = null;

    private ?int $requestNowMs = null;

    /** @var list<array{CommandClient, Socket}> Open command socket pairs */
    private array $consoles = [];

    protected function setUp(): void
    {
        $this->root = (string)tempnam(sys_get_temp_dir(), 'hilos-placement-block-network');
        unlink($this->root);
        $this->network = new ScriptedPeerNetwork();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->consoles as [$client, $console]) {
                $client->close();
                socket_close($console);
            }
            if ($this->loop !== null) {
                $server = $this->network->server('a');
                $this->network->within('a', static fn () => $server->detachEventLoop());
                $this->loop->close();
            }
            $this->network->close();
        } finally {
            foreach (glob($this->root . '/*') ?: [] as $directory) {
                array_map(unlink(...), glob($directory . '/*') ?: []);
                rmdir($directory);
            }
            rmdir($this->root);
        }
    }

    public function testNewWorkGoesToAnotherNodeOnceTheBlockIsConfirmed(): void
    {
        $this->leaderWithTwoSlaves();
        self::assertSame('s', $this->place('a', '1'));

        $this->change('a', NodePlacementMode::Blocked);

        self::assertSame('t', $this->place('a', '2'));
        self::assertSame([['render', '1']], $this->executors['s']->executed);
        self::assertSame([['render', '2']], $this->executors['t']->executed);
        $this->assertRuns('a', '1', 's');
        $this->assertRuns('a', '2', 't');
    }

    public function testForwardedCordonReturnsTheSameResultAsTheLeadersConfirmedRepeat(): void
    {
        $pipe = $this->cordonNetwork();
        self::assertSame('s', $this->place('a', '1'));

        $forwarded = $this->sendCordon('t', ' s ');
        self::assertSame([], $forwarded());
        $this->network->run();
        self::assertContains(PeerLeaderCommandDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('t')));
        $reply = self::assertCordonResult($forwarded(), 's', 'applied', 'blocked', 1, true);
        self::assertSame('t', $this->place('a', '2'));
        self::assertSame([['render', '1']], $this->executors['s']->executed);
        self::assertSame([['render', '2']], $this->executors['t']->executed);
        $this->assertRuns('a', '1', 's');
        $this->assertRuns('a', '2', 't');

        $orders = $this->placementOrders();
        self::assertCount(1, $orders);
        $repeat = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertEquals([$reply], $repeat());
        self::assertSame($orders, $this->placementOrders());
    }

    /** An admission shares the leader entry with cordon and leaves the target open. */
    public function testJoinAdmitsWithoutOrderingAPlacementBlock(): void
    {
        $this->cordonNetwork();
        $sender = $this->network->server('t');
        $answers = [];
        $this->network->within('t', static function () use ($sender, &$answers): void {
            $leadership = Hilos::$cluster->leadership();
            self::assertInstanceOf(LeadershipTerm::class, $leadership);
            self::assertSame('a', $leadership->leaderId());
            $join = new PeerLeaderCommandDTO('s', $leadership->term(), CliCommands::CLUSTER_JOIN);
            $sender->request('a', $join, static function (PeerRequestOutcome $outcome) use (&$answers): void {
                $answers[] = $outcome;
            });
        });
        $this->network->run();

        $join = new PeerLeaderCommandDTO('s', 1, CliCommands::CLUSTER_JOIN);
        $accepted = new NodeAdmissionOutcome(
            's', NodeAdmissionResult::Admitted, null, null, 'Node s', NodeRole::Slave,
            $this->network->server('s')->localStart(), false, NodeWorkReadiness::Ready,
        );
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: new PeerLeaderCommandResultDTO($join, $accepted))], $answers);
        self::assertSame([], $this->placementOrders());
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
    }

    #[TestWith(['a'])]
    #[TestWith(['s'])]
    public function testCordonCanTargetTheNodeThatAcceptedTheCommand(string $nodeId): void
    {
        $this->cordonNetwork();
        $replies = $this->sendCordon($nodeId, $nodeId);
        if ($nodeId === 's') {
            self::assertSame([], $replies());
            $this->network->run();
        }
        self::assertCordonResult($replies(), $nodeId, 'applied', 'blocked', 1, true);
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a', $nodeId));
        $this->network->run();
        self::assertSame([], $replies());
    }

    #[TestWith(['a'])]
    #[TestWith(['t'])]
    public function testCordonPropagatesAnEntropyRefusalAfterApplyingTheBlock(string $origin): void
    {
        $pipe = $this->cordonNetwork();
        $leader = $this->network->server('a');
        $link = array_find($leader->getClients(), static fn (PeerLink $link): bool => $link->remoteIdentity()?->nodeId === 's');
        self::assertInstanceOf(PeerLink::class, $link);
        $neighbor = $link->nodeSession();
        self::assertNotNull($neighbor);
        $failure = new RandomException('Entropy unavailable while retiring a peer session');
        $pending = $failure;
        $freeze = $this->createStub(ProtectedModeCoordinator::class);
        $freeze->method('onFreezeTopicChanged')->willReturnCallback(static function (bool $windowChanged, bool $revoked) use (
            $neighbor, &$pending,
        ): void {
            if ($revoked && $neighbor->session->endReason() !== null && $pending !== null) {
                [$raised, $pending] = [$pending, null];
                throw $raised;
            }
        });
        $this->network->within('a', static function () use ($leader, $neighbor, $freeze): void {
            $leader->registerProtectedMode($freeze);
            // The mode announcement overflows this neighbor's resend window.
            $frame = new PeerPongDTO();
            $packed = str_pad($frame->toJson(), PeerSession::RESEND_LIMIT_BYTES);
            self::assertSame(PeerSendAdmission::Accepted, $neighbor->session->send($packed, $frame->getType()));
            self::assertSame(PeerSendAdmission::Accepted, $neighbor->session->send($packed, $frame->getType()));
        });

        [$client, $replies] = $this->openCordon($origin, 'a');
        $raised = null;
        try {
            $this->network->within($origin, $client->read(...));
            $this->network->run();
        } catch (RandomException $caught) {
            $raised = $caught;
        }

        self::assertNull($pending, 'Publishing the block reached the failing session retirement');
        self::assertSame(NodePlacementMode::Blocked, $this->network->within('a', static fn () => Hilos::$cluster->localPlacementMode()->mode));
        self::assertSame($failure, $raised);
        $this->network->run();
        $frameTypes = array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('a'));
        self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, $frameTypes);
        self::assertSame([], $replies());
    }

    public function testTheLeaderDecidesAnUnknownTargetAndAnIsolatedSlaveHasNoLeader(): void
    {
        $pipe = $this->cordonNetwork();
        $answers = $this->sendCordon('t', 'S');
        self::assertSame([], $answers());
        $this->network->run();
        self::assertCordonRefusal($answers(), 'Node S: unknown_node');
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));

        $pipe->cut();
        $this->network->run();
        $this->network->outlast('t', 'a');
        self::assertCordonRefusal(($this->sendCordon('t', 's'))(), 'Node s: no_leader');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCordonUsesItsWireDeadlineForEnteringTheLeader(bool $atDeadline): void
    {
        $this->requestNowMs = 100_000;
        $pipe = $this->cordonNetwork();
        $deadline = $this->requestNowMs + 500;
        $pipe->hold('t');
        $answers = [];
        $this->cordon('t', 's', $answers, $deadline);
        $this->network->run();
        self::assertSame([], $answers);

        $this->requestNowMs = $atDeadline ? $deadline : $deadline - 1;
        $pipe->release('t');
        $this->network->run();
        $requests = array_values(array_filter($pipe->deliveredFrames('t'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerLeaderCommandDTO::MESSAGE_TYPE));
        self::assertCount(1, $requests);
        self::assertSame($deadline, json_decode($requests[0], true, flags: JSON_THROW_ON_ERROR)[PeerRequestWire::FIELD_DEADLINE_AT_MS]);
        if ($atDeadline) {
            self::assertSame([ClusterLeaderCommandEnd::Expired], $answers);
            self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
        } else {
            self::assertEquals([new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 1, true)], $answers);
            self::assertSame(NodePlacementReading::Blocked, $this->reading('a', 's'));
        }
    }

    public function testTheFormerLeaderRefusesCordonBeforeChangingTheNode(): void
    {
        $pipe = $this->cordonNetwork();
        $pipe->hold('t');
        $answers = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertSame([], $answers());
        $this->network->within('a', static function (): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            $coordinator->noteTermSeen($coordinator->term() + 1, 'b');
        });
        $pipe->release('t');
        $this->network->run();

        self::assertCordonRefusal($answers(), 'Node s: not_leader');
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
    }

    public function testCordonReachesTheLeaderDuringTheLossOfItsQuorum(): void
    {
        $voters = ['a', 't'];
        $this->master('a', voters: $voters);
        $this->master('t', voters: $voters);
        $this->slave('s');
        $this->network->link('s', 'a');
        $voterLink = $this->network->link('t', 'a');
        $this->network->run();
        $this->elect('a');
        $this->network->within('a', $this->network->server('a')->bindLeaderCommands(...));
        $this->events['a']->onLostQuorum = function (): void {
            $leadership = Hilos::$cluster->leadership();
            self::assertTrue($leadership->amLeader());
            self::assertFalse($leadership->hasQuorum());
            self::assertCordonRefusal(($this->sendCordon('a', 's'))(), 'Node s: no_quorum (placement open, revision 0)');
        };

        $voterLink->cut();
        $this->network->run();
        $this->network->outlast('a', 't');
        self::assertFalse($this->network->within('a', static fn (): bool => Hilos::$cluster->leadership()->amLeader()));
        self::assertCordonRefusal(($this->sendCordon('a', 's'))(), 'Node s: no_leader');
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
        self::assertCount(2, $this->consoles);
    }

    public function testCordonThatNeverReachedTheLeaderReturnsNotDelivered(): void
    {
        $pipe = $this->cordonNetwork();
        $pipe->cut();
        $this->network->run();
        $answers = $this->sendCordon('t', 's');
        self::assertSame([], $answers());
        $this->network->outlast('t', 'a');
        $this->network->run();
        self::assertCordonRefusal($answers(), 'Node s: not_delivered');
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
    }

    public function testCordonExpiredBeforeTheLeaderEnteredTheDecision(): void
    {
        $pipe = $this->cordonNetwork();
        $pipe->hold('t');
        $this->requestNowMs = TimeHelper::nowMs();
        $deadline = $this->requestNowMs + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $answers = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertSame([], $answers());

        $this->requestNowMs = $deadline;
        $pipe->release('t');
        $this->network->run();
        self::assertCordonRefusal($answers(), 'Node s: expired');
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
        $frames = array_values(array_filter($pipe->deliveredFrames('t'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerLeaderCommandDTO::MESSAGE_TYPE));
        self::assertCount(1, $frames);
        $wire = json_decode($frames[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($deadline, $wire[PeerRequestWire::FIELD_DEADLINE_AT_MS]);
    }

    public function testCordonReportsBusyUntilTheOrderEndsAndRequiresACurrentModeStatement(): void
    {
        $this->cordonNetwork();
        $this->targetLink->hold('a');
        $answers = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertSame([], $answers());

        $busy = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertCordonRefusal($busy(), 'Node s: busy (placement open, revision 0)');

        $this->targetLink->release('a');
        $this->network->run();
        self::assertCordonResult($answers(), 's', 'applied', 'blocked', 1, true);

        $this->targetLink->cut();
        $this->network->run();
        $this->network->outlast('a', 's');
        $this->network->run();
        $withoutStatement = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertCordonRefusal($withoutStatement(), 'Node s: mode_unconfirmed');
    }

    public function testCordonWithALostConfirmationCanBeRepeatedWithoutAnotherOrder(): void
    {
        $pipe = $this->cordonNetwork();
        $pipe->hold('a');
        $answers = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a', 's'));
        self::assertSame([], $answers());

        $pipe->cut();
        $this->network->run();
        $this->network->outlast('t', 'a');
        $this->network->run();
        self::assertCordonResult($answers(), 's', 'unknown', null, null, false);
        $orders = $this->placementOrders();
        self::assertCount(1, $orders);
        $this->network->link('t', 'a');
        $this->network->run();
        $repeat = $this->sendCordon('t', 's');
        $this->network->run();
        self::assertCordonResult($repeat(), 's', 'applied', 'blocked', 1, true);
        self::assertSame($orders, $this->placementOrders());
    }

    public function testUncordonThroughAnotherNodeStartsTheWaitingWorkAndTheRunningWorkStays(): void
    {
        $pipe = $this->cordonNetwork();
        self::assertSame('s', $this->place('a', '1'));
        $this->change('a', NodePlacementMode::Blocked);
        self::assertSame('t', $this->place('a', '2'));
        $this->change('a', NodePlacementMode::Blocked, 't');
        $running = [$this->record('a', '1'), $this->record('a', '2')];
        self::assertNull($this->place('a', '9'));

        $answers = $this->sendUncordon('t', ' s ');
        self::assertSame([], $answers());
        $this->network->run();
        $requests = array_values(array_filter($pipe->deliveredFrames('t'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerLeaderCommandDTO::MESSAGE_TYPE));
        self::assertCount(1, $requests);
        self::assertFalse(json_decode($requests[0], true, flags: JSON_THROW_ON_ERROR)['cancelDrain'], 'No consent unless the operator gave it');
        self::assertUncordoned($answers(), 2);
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a', 't'), 'Only the named node is reopened');

        $this->pass('a');
        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame($running, [$this->record('a', '1'), $this->record('a', '2')]);
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['t']->revoked);
    }

    public function testARepeatedUncordonKeepsTheRevisionAndOrdersNothing(): void
    {
        $this->cordonNetwork();
        $this->change('a', NodePlacementMode::Blocked);
        $first = $this->sendUncordon('t', 's');
        $this->network->run();
        $reply = self::assertUncordoned($first(), 2);
        $orders = $this->placementOrders();
        self::assertCount(2, $orders);

        foreach (['t', 's'] as $origin) {
            $repeat = $this->sendUncordon($origin, 's');
            $this->network->run();
            self::assertEquals([$reply], $repeat());
        }
        self::assertSame($orders, $this->placementOrders());
    }

    public function testUncordonWithALostConfirmationIsUnknownUntilARepeatConfirmsIt(): void
    {
        $pipe = $this->cordonNetwork();
        $this->change('a', NodePlacementMode::Blocked);
        $pipe->hold('a');
        $answers = $this->sendUncordon('t', 's');
        $this->network->run();
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
        self::assertSame([], $answers());

        $pipe->cut();
        $this->network->run();
        $this->network->outlast('t', 'a');
        $this->network->run();
        self::assertEquals([CommandReplyDTO::ok('uncordon', [
            'nodeId' => 's', 'result' => 'unknown', 'mode' => null, 'revision' => null, 'confirmed' => false,
            'drain' => null, 'workReadiness' => null, 'browserEntrance' => null,
        ])], $answers());
        $orders = $this->placementOrders();
        self::assertCount(2, $orders);
        $this->network->link('t', 'a');
        $this->network->run();
        $repeat = $this->sendUncordon('t', 's');
        $this->network->run();
        self::assertUncordoned($repeat(), 2);
        self::assertSame($orders, $this->placementOrders());
    }

    public function testAnAuthorityLostBeforeCordonAdmissionIsReportedAsNotLeader(): void
    {
        $pipe = $this->cordonNetwork();
        $request = $this->network->within('t', static function (): PeerLeaderCommandDTO {
            $leadership = Hilos::$cluster->leadership();
            self::assertInstanceOf(LeadershipTerm::class, $leadership);
            self::assertSame('a', $leadership->leaderId());
            return new PeerLeaderCommandDTO('s', $leadership->term());
        });
        $this->master('b');
        $this->network->link('t', 'b');
        $this->elect('b');
        $server = $this->network->server('t');
        $answers = [];
        $this->network->within('t', static function () use ($server, $request, &$answers): void {
            self::assertSame('b', Hilos::$cluster->leadership()->leaderId());
            $server->forwardLeaderCommand(
                'a',
                $request,
                $server->requestTimeMs() + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS,
                static function (NodePlacementModeOutcome|ClusterLeaderCommandEnd $outcome) use (&$answers): void {
                    $answers[] = $outcome;
                },
            );
        });
        $this->network->run();
        self::assertSame([ClusterLeaderCommandEnd::NotLeader], $answers);
        self::assertNotContains(PeerLeaderCommandDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('t')));
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));
    }

    #[TestWith(['resume'])]
    #[TestWith(['lost'])]
    #[TestWith(['late'])]
    #[TestWith(['new_term'])]
    public function testCordonConfirmationUsesItsOriginalSessionDeadlineAndTerm(string $returnPath): void
    {
        $this->requestNowMs = 100_000;
        $pipe = $this->cordonNetwork();
        $deadline = $this->requestNowMs + 500;
        $pipe->hold('a');
        $answers = [];
        $this->cordon('t', 's', $answers, $deadline);
        $this->network->run();
        self::assertSame(NodePlacementReading::Blocked, $this->reading('a', 's'));
        self::assertSame([], $answers);

        if ($returnPath === 'late') {
            $this->requestNowMs = $deadline;
            $pipe->release('a');
        } elseif ($returnPath === 'new_term') {
            $this->master('b');
            $this->network->link('t', 'b');
            $this->elect('b');
            self::assertSame('b', $this->network->within('t', static fn (): ?string => Hilos::$cluster->leadership()->leaderId()));
            $pipe->release('a');
        } else {
            $pipe->cut();
            $this->network->run();
            if ($returnPath === 'lost') {
                $this->network->outlast('t', 'a');
            } else {
                $this->network->link('t', 'a');
            }
        }
        $this->network->run();
        if ($returnPath === 'resume') {
            self::assertEquals([new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 1, true)], $answers);
        } else {
            self::assertSame([ClusterLeaderCommandEnd::Unknown], $answers);
            if ($returnPath === 'late' || $returnPath === 'new_term') {
                self::assertContains(PeerRequestOutcomeDTO::MESSAGE_TYPE,
                    array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('a')));
            }
        }
    }

    /** The leader places before it hears that its order of the block was carried out, so the block meets the work on the node. */
    public function testAnOrderThatTheBlockOvertookIsRefusedByTheNodeAndRetriedOnAnother(): void
    {
        $this->leaderWithTwoSlaves();
        $before = self::now();
        $told = [];
        $this->command('a', NodePlacementMode::Blocked, 's', $told);
        self::assertSame(NodePlacementReading::Open, $this->reading('a', 's'));

        self::assertSame('s', $this->place('a', '9'));

        self::assertCount(1, $told);
        self::assertSame([], $this->executors['s']->executed);
        $failed = $this->record('a', '9');
        self::assertSame(PlacementState::Failed, $failed->state);
        self::assertSame([['s', PlacementRefusalCode::PlacementBlocked]], $this->refusals($failed));
        self::assertNull($this->network->within('s', fn () => $this->placements['s']->localPlacementId('render:9')));

        $this->pass('a', $before + self::RETRY_INTERVAL_SECONDS - 0.001);
        self::assertSame($failed, $this->record('a', '9'));
        $this->pass('a', self::now() + self::RETRY_INTERVAL_SECONDS);

        $this->assertRuns('a', '9', 't');
        self::assertSame([], $this->executors['s']->executed);
    }

    public function testAnOrderAdmittedBeforeTheBlockFinishesItsStart(): void
    {
        $this->leaderWithTwoSlaves();
        $this->executors['s']->waitsForWorker = true;
        self::assertSame('s', $this->place('a', '9'));
        self::assertSame([['render', '9']], $this->executors['s']->executed);
        self::assertSame(PlacementState::Placing, $this->record('a', '9')->state);

        $this->change('a', NodePlacementMode::Blocked);
        self::assertSame(PlacementState::Placing, $this->record('a', '9')->state);
        $this->executors['s']->waitsForWorker = false;
        $hosting = $this->placements['s'];
        $this->network->within('s', static function () use ($hosting): void {
            $hosting->noteAgentStarted('render', '9', placementId: $hosting->localPlacementId('render:9'));
        });
        $this->network->run();

        $this->assertRuns('a', '9', 's');
        self::assertSame([], $this->executors['s']->revoked);
    }

    public function testTheNextLeaderPassesOverTheBlockedNode(): void
    {
        $this->leaderWithTwoSlaves();
        $this->change('a', NodePlacementMode::Blocked);
        $this->master('b');
        $this->network->link('s', 'b');
        $this->network->link('t', 'b');
        $this->network->run();
        $this->elect('b');
        $this->pass('b');
        self::assertSame(NodePlacementReading::Blocked, $this->reading('b', 's'));

        self::assertSame('t', $this->place('b', '9'));

        $this->assertRuns('b', '9', 't');
        self::assertSame([], $this->executors['s']->executed);
    }

    /** The node came back without its last mode: it states less than the leader remembers, and that is no confirmation. */
    public function testANodeThatDoesNotConfirmItsModeTakesWorkOnlyOnceItStatesOpen(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        $this->network->link('s', 'a');
        $this->network->run();
        $this->state('s', NodePlacementMode::Open, 2);
        $this->network->restart('s');
        $this->host('s');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->pass('a');
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a', 's'));

        self::assertNull($this->place('a', '9'));

        $waiting = $this->record('a', '9');
        self::assertSame(PlacementState::Unplaced, $waiting->state);
        self::assertContains(['s', PlacementRefusalCode::PlacementModeUnknown], $this->refusals($waiting));

        $this->state('s', NodePlacementMode::Open, 3);
        self::assertSame($waiting, $this->record('a', '9'), 'The statement itself places nothing');
        $this->pass('a');

        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    public function testTheEndOfABlockStartsTheWaitingWorkAndTheRunningWorkStays(): void
    {
        $this->leaderWithTwoSlaves();
        self::assertSame('s', $this->place('a', '1'));
        $this->change('a', NodePlacementMode::Blocked);
        self::assertSame('t', $this->place('a', '2'));
        $this->change('a', NodePlacementMode::Blocked, 't');
        $running = [$this->record('a', '1'), $this->record('a', '2')];
        self::assertNull($this->place('a', '9'));
        self::assertSame(PlacementState::Unplaced, $this->record('a', '9')->state);

        $this->change('a', NodePlacementMode::Open);
        $this->pass('a');

        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
        self::assertSame($running, [$this->record('a', '1'), $this->record('a', '2')]);
        $this->assertRuns('a', '1', 's');
        $this->assertRuns('a', '2', 't');
        self::assertSame([], $this->executors['s']->revoked);
        self::assertSame([], $this->executors['t']->revoked);
    }

    /** The leader sees the node join before it reads a word of its mode, and a pass of the leader comes in between. */
    public function testANodeThatJoinsBeforeItStatesItsModeTakesTheWaitingWorkOnceItDoes(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        self::assertNull($this->place('a', '9'));
        $pipe = $this->network->link('a', 's', self::NARROW_PIPE_BYTES);
        $this->events['a']->onJoined = static fn () => $pipe->hold('s');
        $this->network->run();
        self::assertSame(['joined s'], $this->events['a']->heard);
        self::assertSame(NodePlacementReading::Unknown, $this->reading('a', 's'));
        $this->pass('a');
        self::assertSame(PlacementState::Unplaced, $this->record('a', '9')->state);

        $pipe->release('s');
        $this->network->run();
        $this->pass('a');

        self::assertSame(['joined s', 's open'], $this->events['a']->heard);
        $this->assertRuns('a', '9', 's');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    /** The other order of the same join: the reader of the master is a turn behind, and the picture comes ahead of the handshake. */
    public function testANodeThatStatesItsModeBeforeItJoinsTakesTheWaitingWorkOnItsJoin(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        self::assertNull($this->place('a', '9'));
        $this->loop = new EventLoop();
        $loop = $this->loop;
        $server = $this->network->server('a');
        $this->network->within('a', static fn () => $server->attachEventLoop($loop));
        $this->state('s', NodePlacementMode::Open, 1);
        $this->network->link('s', 'a');

        for ($turn = 0; $turn < self::NATIVE_TURNS && $this->record('a', '9')->state !== PlacementState::Started; ++$turn) {
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
        }

        self::assertSame(['s unconfirmed', 's open', 'joined s'], $this->events['a']->heard, 'Known, then open, then online');
        $this->assertRuns('a', '9', 's');
        self::assertSame(['node_online'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    public function testTheLeadersOwnNodeOpenedByACommandStartsTheWaitingWorkAndAnswersOnce(): void
    {
        $this->master('a', ['slots=10']);
        $this->elect('a');
        $this->change('a', NodePlacementMode::Blocked, 'a');
        self::assertNull($this->place('a', '9'));
        $waiting = $this->record('a', '9');
        self::assertSame([['a', PlacementRefusalCode::PlacementBlocked]], $this->refusals($waiting));

        $this->change('a', NodePlacementMode::Open, 'a');

        self::assertSame($waiting, $this->record('a', '9'), 'The command itself places nothing');
        $this->pass('a');
        $this->assertRuns('a', '9', 'a');
        self::assertSame(['placement_open'], $this->retries('a', '9'));
        self::assertSame(1, $this->waitingLines('a', '9'));
    }

    /** Only the change to open is an occasion: an open node that repeats itself is none, and neither is one that closes. */
    public function testAStatementThatDoesNotOpenTheNodeWakesNothing(): void
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s');
        $this->network->link('s', 'a');
        $this->network->run();
        $this->pass('a');
        self::assertNull($this->place('a', '9'));
        $waiting = $this->record('a', '9');
        $this->events['a']->heard = [];

        $this->state('s', NodePlacementMode::Open, 1);
        $this->pass('a');
        $this->state('s', NodePlacementMode::Blocked, 2);
        $this->pass('a');

        self::assertSame(['s open', 's blocked'], $this->events['a']->heard, 'The leader took both statements');
        self::assertSame([], $this->retries('a', '9'));
        self::assertSame($waiting, $this->record('a', '9'));
    }

    public function testANodeIsUnconfirmedWhileTheRegistryIsUnavailable(): void
    {
        $this->leaderWithTwoSlaves();
        $server = $this->network->server('a');

        $this->network->within('a', static function () use ($server): void {
            self::assertSame(NodePlacementReading::Open, $server->nodePlacementReading('s'));
            Hilos::$cluster = null;
            self::assertSame(NodePlacementReading::Unknown, $server->nodePlacementReading('s'));
        });
    }

    /** Leaves 'a' leading 's' and 't', both open and with nothing placed on them. */
    /** @return ScriptedPeerPipe Link from the second slave to the leader */
    private function leaderWithTwoSlaves(): ScriptedPeerPipe
    {
        $this->master('a');
        $this->elect('a');
        $this->slave('s', ['slots=100']);
        $this->slave('t', ['slots=10']);
        $this->targetLink = $this->network->link('s', 'a');
        $pipe = $this->network->link('t', 'a');
        $this->network->run();
        $this->pass('a');
        return $pipe;
    }

    /** @return list<string> Mode orders from the leader to s that reached the target link */
    private function placementOrders(): array
    {
        return array_values(array_filter($this->targetLink->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerPlacementModeDTO::MESSAGE_TYPE));
    }

    /** @return ScriptedPeerPipe Link from the command origin to the leader, with the daemon's command entry installed on all nodes */
    private function cordonNetwork(): ScriptedPeerPipe
    {
        $pipe = $this->leaderWithTwoSlaves();
        foreach (['a', 's', 't'] as $nodeId) {
            $this->network->within($nodeId, $this->network->server($nodeId)->bindLeaderCommands(...));
        }
        return $pipe;
    }

    /**
     * Adds a master which does not lead yet.
     *
     * @param string $nodeId Node to add
     * @param list<string> $capabilities Tags it advertises
     * @param list<string> $voters Master set for the election, empty for an election over itself alone
     */
    private function master(string $nodeId, array $capabilities = [], array $voters = []): void
    {
        $this->node($nodeId, NodeRole::Master, $capabilities);
        $server = $this->network->server($nodeId);
        $this->events[$nodeId] = new PlacementEvents($this->placements[$nodeId]);
        $events = $this->events[$nodeId];
        $voters = $voters ?: [$nodeId];
        $this->network->within($nodeId, static function () use ($nodeId, $server, $events, $voters): void {
            $config = new ClusterConsensusConfig($nodeId, $voters, intdiv(count($voters), 2) + 1, 1000, 1000, 100);
            $coordinator = new ClusterCoordinator($config, $server, $events);
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            Hilos::$cluster->registerMembershipObserver($events);
        });
    }

    /**
     * Adds a node that takes orders and reads who leads from its masters.
     *
     * @param string $nodeId Node to add
     * @param list<string> $capabilities Tags it advertises
     */
    private function slave(string $nodeId, array $capabilities = []): void
    {
        $this->node($nodeId, NodeRole::Slave, $capabilities);
    }

    /**
     * @param string $nodeId Node to add, with a directory of its own for its log and its placement mode
     * @param NodeRole $role Role it announces
     * @param list<string> $capabilities Tags it advertises
     */
    private function node(string $nodeId, NodeRole $role, array $capabilities): void
    {
        $directory = $this->root . '/' . $nodeId;
        mkdir($directory, recursive: true);
        file_put_contents($directory . '/daemon.log', '');
        $this->network->addNode(
            $nodeId,
            $role,
            $capabilities,
            requestNowMs: fn (): int => $this->requestNowMs ?? TimeHelper::nowMs(),
            logFile: $directory . '/daemon.log',
            stateDirectory: $directory,
        );
        $this->host($nodeId);
    }

    /** @param string $nodeId Node that takes part in placement from now on, in its current incarnation */
    private function host(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $executor = new NativePlacementExecutor();
        $placement = new ClusterPlacement($nodeId, $server, $executor);
        $this->network->within($nodeId, static function () use ($server, $placement): void {
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
                if ($server->localIdentity->role === NodeRole::Slave) {
                    $server->membershipLeadership = new MembershipLeadership();
                    Hilos::$cluster->registerLeadership($server->membershipLeadership);
                }
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
        });
        $this->executors[$nodeId] = $executor;
        $this->placements[$nodeId] = $placement;
    }

    /**
     * @param string $nodeId Master whose election comes due; 'b' wins a later term than 'a'
     */
    private function elect(string $nodeId): void
    {
        $this->network->within($nodeId, static function () use ($nodeId): void {
            $coordinator = Hilos::$cluster->leadership();
            self::assertInstanceOf(ClusterCoordinator::class, $coordinator);
            if ($nodeId === 'b') {
                $coordinator->noteTermSeen(1, 'a');
            }
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
        });
        $this->network->run();
        self::assertSame($nodeId, $this->network->within($nodeId, static fn (): ?string => Hilos::$cluster->leadership()->leaderId()));
    }

    /**
     * One pass of the leader's placement, and the delivery of what it sent.
     *
     * @param string $nodeId Master whose placement to advance
     * @param ?float $now Time of the pass, the present moment by default
     */
    private function pass(string $nodeId, ?float $now = null): void
    {
        $placement = $this->placements[$nodeId];
        $this->network->within($nodeId, static fn () => $placement->tick($now ?? self::now()));
        $this->network->run();
    }

    /**
     * The one request for an agent, and the delivery of what it sent.
     *
     * @param string $leader Master that places
     * @param string $index Index of the 'render' agent
     * @return ?string Node the leader chose, null when the agent waits
     */
    private function place(string $leader, string $index): ?string
    {
        $placement = $this->placements[$leader];
        $chosen = $this->network->within($leader, static fn (): ?string => $placement->placeAgentOnBestNode('render', $index));
        $this->network->run();

        return $chosen;
    }

    /**
     * @param string $origin Node accepting the command socket
     * @param string $nodeId Target as entered by the operator
     * @return Closure(): list<CommandReplyDTO> Reads the available replies from that socket
     */
    private function sendCordon(string $origin, string $nodeId): Closure
    {
        [$client, $replies] = $this->openCordon($origin, $nodeId);
        $this->network->within($origin, $client->read(...));
        return $replies;
    }

    /**
     * @param string $origin Node accepting the command socket
     * @param string $nodeId Target as entered by the operator, who gives no consent to end a drain
     * @return Closure(): list<CommandReplyDTO> Reads the available replies from that socket
     */
    private function sendUncordon(string $origin, string $nodeId): Closure
    {
        [$client, $replies] = $this->openCommand($origin,
            new CommandRequestDTO('uncordon', CliCommands::CLUSTER_UNCORDON, [CommandConstants::FIELD_NODE_ID => $nodeId]));
        $this->network->within($origin, $client->read(...));
        return $replies;
    }

    /**
     * @param string $origin Node accepting the command socket
     * @param string $nodeId Target as entered by the operator
     * @return array{CommandClient, Closure(): list<CommandReplyDTO>} Receiving client and its console reader
     */
    private function openCordon(string $origin, string $nodeId): array
    {
        return $this->openCommand($origin,
            new CommandRequestDTO('cordon', CliCommands::CLUSTER_CORDON, [CommandConstants::FIELD_NODE_ID => $nodeId]));
    }

    /**
     * @param string $origin Node accepting the command socket
     * @param CommandRequestDTO $request Command written to that socket
     * @return array{CommandClient, Closure(): list<CommandReplyDTO>} Receiving client and its console reader
     */
    private function openCommand(string $origin, CommandRequestDTO $request): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $console] = $pair;
        self::assertTrue(socket_set_nonblock($socket));
        self::assertTrue(socket_set_nonblock($console));
        $client = new CommandClient($socket, new CommandServer('127.0.0.1', 0));
        $this->consoles[] = [$client, $console];
        $line = $request->toJson() . "\n";
        self::assertSame(strlen($line), socket_write($console, $line));

        return [$client, function () use ($origin, $client, $console): array {
            $this->network->within($origin, $client->write(...));
            $bytes = '';
            // warning-suppressed: a nonblocking console may have no reply yet
            while (($chunk = @socket_read($console, 65_536)) !== false && $chunk !== '') {
                $bytes .= $chunk;
            }
            socket_clear_error($console);
            return array_map(CommandReplyDTO::fromJson(...), array_values(array_filter(explode("\n", $bytes))));
        }];
    }

    /**
     * @param list<CommandReplyDTO> $replies Replies read from the originating console
     * @param string $nodeId Target in the reply
     * @param string $result Expected result code
     * @param ?string $mode Last mode reported by the leader
     * @param ?int $revision Last revision reported by the leader
     * @param bool $confirmed Whether the leader has confirmation of those readings
     * @return CommandReplyDTO The sole reply, for comparison with a repeat
     */
    private static function assertCordonResult(
        array $replies, string $nodeId, string $result, ?string $mode, ?int $revision, bool $confirmed,
    ): CommandReplyDTO {
        self::assertCount(1, $replies);
        self::assertEquals(CommandReplyDTO::ok('cordon', [
            'nodeId' => $nodeId,
            'result' => $result,
            'mode' => $mode,
            'revision' => $revision,
            'confirmed' => $confirmed,
        ]), $replies[0]);
        return $replies[0];
    }

    /**
     * @param list<CommandReplyDTO> $replies Replies read from the originating console
     * @param int $revision Revision under which node 's' confirms that it is open
     * @return CommandReplyDTO The sole reply, for comparison with a repeat
     */
    private static function assertUncordoned(array $replies, int $revision): CommandReplyDTO
    {
        self::assertEquals([CommandReplyDTO::ok('uncordon', [
            'nodeId' => 's', 'result' => 'applied', 'mode' => 'open', 'revision' => $revision, 'confirmed' => true,
            'drain' => 'none', 'workReadiness' => 'ready', 'browserEntrance' => null,
        ])], $replies);
        return $replies[0];
    }

    /** @param list<CommandReplyDTO> $replies Replies read from the originating console
     * @param string $message Expected refusal including the node and reason
     */
    private static function assertCordonRefusal(array $replies, string $message): void
    {
        self::assertEquals([CommandReplyDTO::error('cordon', $message)], $replies);
    }

    /**
     * Changes the mode of a node by a command to the leader, which must be answered once and applied.
     *
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param string $nodeId Node whose mode to change
     */
    private function change(string $leader, NodePlacementMode $mode, string $nodeId = 's'): void
    {
        $told = [];
        $this->command($leader, $mode, $nodeId, $told);
        $this->network->run();
        self::assertCount(1, $told);
        self::assertSame(NodePlacementModeResult::Applied, $told[0]->result);
        self::assertSame($mode, $told[0]->mode);
        self::assertTrue($told[0]->confirmed);
    }

    /**
     * @param string $leader Master the command is given to
     * @param NodePlacementMode $mode Mode the node is to be in
     * @param string $nodeId Node whose mode to change
     * @param list<NodePlacementModeOutcome> $told Receives every answer of the command
     */
    private function command(string $leader, NodePlacementMode $mode, string $nodeId, array &$told): void
    {
        $server = $this->network->server($leader);
        $this->network->within($leader, static function () use ($leader, $server, $mode, $nodeId, &$told): void {
            if (Hilos::$cluster->placementModeControl() === null) {
                Hilos::$cluster->registerPlacementModeControl(new NodePlacementModeControl($leader, $server));
            }
            Hilos::$cluster->placementModeControl()->change($nodeId, $mode, static function (NodePlacementModeOutcome $outcome) use (&$told): void {
                $told[] = $outcome;
            });
        });
    }

    /**
     * @param string $origin Node accepting the command
     * @param string $nodeId Node to cordon
     * @param list<NodePlacementModeOutcome|ClusterLeaderCommandEnd> $answers Receives each terminal callback
     * @param ?int $deadlineAtMs Absolute upper limit for entering the decision
     */
    private function cordon(string $origin, string $nodeId, array &$answers, ?int $deadlineAtMs = null): void
    {
        $server = $this->network->server($origin);
        $this->network->within($origin, static function () use ($server, $nodeId, &$answers, $deadlineAtMs): void {
            $commands = Hilos::$cluster->leaderCommands();
            self::assertNotNull($commands);
            $commands->cordon(
                $nodeId,
                $deadlineAtMs ?? $server->requestTimeMs() + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS,
                static function (NodePlacementModeOutcome|ClusterLeaderCommandEnd $outcome) use (&$answers): void {
                    $answers[] = $outcome;
                },
            );
        });
    }

    /**
     * A node states its mode the way it does after a change, and the statement is delivered.
     *
     * @param string $nodeId Node that states
     * @param NodePlacementMode $mode Mode it states
     * @param int $revision Revision it states
     */
    private function state(string $nodeId, NodePlacementMode $mode, int $revision): void
    {
        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->network->server($nodeId));
        self::assertInstanceOf(MembershipTopic::class, $topic);
        $this->network->within($nodeId, static fn () => $topic->publishPlacement($mode, $revision));
        $this->network->run();
    }

    /**
     * @param string $master Master to ask
     * @param string $nodeId Node to ask about
     * @return NodePlacementReading What placement on that master reads
     */
    private function reading(string $master, string $nodeId): NodePlacementReading
    {
        $server = $this->network->server($master);

        return $this->network->within($master, static fn (): NodePlacementReading => $server->nodePlacementReading($nodeId));
    }

    /**
     * @param string $leader Master whose registry to read
     * @param string $index Index of the 'render' agent
     * @return PlacementRecord Its record there
     */
    private function record(string $leader, string $index): PlacementRecord
    {
        $record = $this->placements[$leader]->registry()->get('render:' . $index);
        self::assertNotNull($record);

        return $record;
    }

    /**
     * @param PlacementRecord $record Record to read
     * @return list<array{?string, PlacementRefusalCode}> Node and code of each refusal it carries
     */
    private function refusals(PlacementRecord $record): array
    {
        return array_map(static fn (PlacementRefusal $refusal): array => [$refusal->nodeId, $refusal->reasonCode], $record->refusals);
    }

    /**
     * @param string $leader Master whose registry to read
     * @param string $index Index of the 'render' agent
     * @param string $nodeId Node it must be running on
     */
    private function assertRuns(string $leader, string $index, string $nodeId): void
    {
        $record = $this->record($leader, $index);
        self::assertSame(PlacementState::Started, $record->state);
        self::assertSame($nodeId, $record->nodeId);
        self::assertContains(['render', $index], $this->executors[$nodeId]->executed);
    }

    /**
     * @param string $leader Master whose log to read
     * @param string $index Index of the 'render' agent
     * @return list<string> Trigger of every retry of the agent, in order
     */
    private function retries(string $leader, string $index): array
    {
        preg_match_all("/Placement retry: 'render:{$index}' trigger=(\\w+)\n/", $this->writtenLog($leader), $matches);

        return $matches[1];
    }

    /**
     * @param string $leader Master whose log to read
     * @param string $index Index of the 'render' agent
     * @return int How many times the agent was written down as waiting
     */
    private function waitingLines(string $leader, string $index): int
    {
        return substr_count($this->writtenLog($leader), "Placement waiting: 'render:{$index}'");
    }

    /**
     * @param string $nodeId Node of the network
     * @return string Everything it wrote to its daemon log so far
     */
    private function writtenLog(string $nodeId): string
    {
        return (string)file_get_contents($this->root . '/' . $nodeId . '/daemon.log');
    }

    /** @return float The clock placement keeps its deadlines on */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}

/** Hands placement what the daemon hands it, on the daemon's clock, and remembers what the peer server reported. */
final class PlacementEvents implements LeadershipObserver, MembershipObserver
{
    /** @var list<string> Joins, departures and stated modes, in the order reported */
    public array $heard = [];

    /** @var ?Closure(): void Runs inside the report of a join, before placement hears of it */
    public ?Closure $onJoined = null;

    /** @var ?Closure(): void Runs while quorum is lost and the coordinator still leads */
    public ?Closure $onLostQuorum = null;

    public function __construct(private readonly ClusterPlacement $placement)
    {
    }

    public function onBecameLeader(int $term): void
    {
        $this->placement->onBecameLeader(self::now(), $term);
    }

    public function onLostLeadership(int $term): void
    {
        $this->placement->onLostLeadership();
    }

    public function onQuorumGained(): void
    {
    }

    public function onQuorumLost(): void
    {
        $this->onLostQuorum?->__invoke();
    }

    /** @param ClusterNode $node Node that joined */
    public function onNodeJoined(ClusterNode $node): void
    {
        $this->heard[] = 'joined ' . $node->nodeId;
        $this->onJoined?->__invoke();
        $this->placement->noteNodeOnline($node->nodeId, self::now());
    }

    /** @param ClusterNode $node Node that left */
    public function onNodeLeft(ClusterNode $node): void
    {
        $this->heard[] = 'left ' . $node->nodeId;
        $this->placement->noteNodeOffline($node->nodeId, self::now());
    }

    /** @param ClusterNode $node Record whose placement mode or its confirmation changed */
    public function onNodeRecordChanged(ClusterNode $node): void
    {
        $this->heard[] = $node->nodeId . ' ' . ($node->placementConfirmed() ? $node->placementMode->value : 'unconfirmed');
    }

    /** @return float The clock the daemon reads for placement */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}
