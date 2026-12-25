<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\DeliveryOutcome;
use Closure;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\TimeConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementAsks;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Core\EventLoop\EventLoop;
use RuntimeException;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use WeakReference;

/**
 * Placement driven by an agent being ADDRESSED, and the map kept honest when it stops (HIL-628).
 *
 * An instance agent has no bootstrap that starts it: the first frame to it is its start. On one
 * node that already worked, because the frame reaches the worker server and it starts what it
 * cannot find. On a cluster it does not, and for a reason no log reports: the frame can land on
 * any node, only the leader may decide where an agent runs, and the address lookup answers
 * "unknown" — so the frame is dropped and the next one is dropped the same way, forever.
 *
 * What closes it is one frame travelling the direction no placement frame travelled before, from
 * a node UP to the leader. The cases below are the four things that must hold for it not to
 * become a second placer: the leader acts alone, a follower only asks, asking does not repeat per
 * frame, and an agent already placed is left where it is.
 *
 * The last pair covers the other end of the same life — the agent stopping itself after its
 * silence — because a map that keeps naming a host the agent has left would send every later
 * frame to a node that drops it.
 */
final class ClusterPlacementRequestTest extends TestCase
{
    use MembershipLeadershipFixture;

    private const string SELF = 'node-a';

    /** @var string Capacity tag a node that takes placed work declares: the slot each placed agent takes (HIL-447) */
    private const string SLOTS = 'slots=10';

    protected function tearDown(): void
    {
        Hilos::$cluster = null;

        parent::tearDown();
    }

    public function testImmediateVerdictPortEndsWithTheAskAndLateReportsUseTheRegisteredSink(): void
    {
        $root = new FakePlacementVerdictSink();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($root);
        $placement = $this->settledLeader(new FakePlacementMesh(capabilities: [], online: []));
        $immediate = new FakePlacementVerdictSink();
        $placement->requirePlacement('render', '9', $immediate);
        self::assertSame([['render', '9', 'unplaced: no online node to place the agent on']], $immediate->notPlaced);
        self::assertSame([], $root->notPlaced);
        self::assertSame($root, Hilos::$cluster->placementVerdictSink());
        $reference = WeakReference::create($immediate);
        unset($immediate);
        self::assertNull($reference->get());

        $placement = $this->settledLeader($this->mesh());
        $immediate = new FakePlacementVerdictSink();
        $placement->requirePlacement('render', '9', $immediate);
        self::assertSame([], $immediate->notPlaced);
        $reference = WeakReference::create($immediate);
        unset($immediate);
        self::assertNull($reference->get(), 'A pending placement must not retain its asking operation');
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'no worker'));
        self::assertSame([['render', '9', 'failed: no worker']], $root->notPlaced);
    }

    /**
     * The leader needs nobody's permission: it owns the view, so it runs the ordinary best-fit
     * placement the moment an address comes up empty.
     */
    public function testTheLeaderPlacesAnAddressedAgentItself(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);

        $placement->requirePlacement('render', '9');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-b', $nodeId);
        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $frame);
        $this->assertSame('9', $frame->agentIndex);
    }

    /**
     * A node that does not lead asks instead of placing. Placing on its own initiative is how two
     * nodes end up hosting one instance agent, which is the outcome placement exists to prevent.
     */
    public function testANodeThatDoesNotLeadAsksTheLeaderInstead(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: 'node-b');

        $placement->requirePlacement('render', '9');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-b', $nodeId, 'The ask goes to the leader, not to a node of its own choosing');
        $this->assertInstanceOf(PeerPlacementRequestDTO::class, $frame);
        $this->assertSame('render', $frame->agentType);
        $this->assertSame('9', $frame->agentIndex);
    }

    /**
     * The address is asked once per FRAME, and a page opening sends several in a row — each of
     * them arriving well before any placement could have landed. Without the memory the leader
     * would be asked once per frame for the same agent.
     */
    public function testTheSameAgentIsNotAskedForTwiceInARow(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: 'node-b');

        $placement->requirePlacement('render', '9');
        $placement->requirePlacement('render', '9');
        $placement->requirePlacement('render', '9');

        $this->assertCount(1, $mesh->sent);
    }

    public function testALateVerdictStillAnswersTheOpenRequestAfterAPlacementFact(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->requirePlacement('render', '9');

        $clock->setValue($placement, 30.0);
        $placement->invalidateOnDemandAsk('render:9');
        $placement->requirePlacement('render', '9');
        self::assertCount(1, $mesh->sent);
        self::assertNull($placement->onDemandRetryAt('render:9'));
        $mesh->answerRequest($mesh->sent[0][1], PeerPlacementVerdictDTO::placed('render', '9', 'host'));
        self::assertSame('host', new ReflectionMethod($placement, 'hostingNode')->invoke($placement, 'render:9'));
    }

    /** @return iterable<string, array{PeerRequestOutcome}> Terminal results without a verdict for the open address and term */
    public static function unansweredRequests(): iterable
    {
        yield 'refused' => [new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)];
        yield 'not delivered' => [new PeerRequestOutcome(DeliveryOutcome::NotDelivered)];
        yield 'unknown' => [new PeerRequestOutcome(DeliveryOutcome::Unknown)];
        yield 'expired' => [new PeerRequestOutcome(DeliveryOutcome::Expired)];
        yield 'done without a reply' => [new PeerRequestOutcome(DeliveryOutcome::Done)];
        yield 'another address' => [new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '10', 'host')
            ->withAuthorityTerm(0))];
        yield 'another term' => [new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')
            ->withAuthorityTerm(1))];
    }

    /** @param PeerRequestOutcome $outcome Transport result received after the original request has been open for twenty seconds */
    #[DataProvider('unansweredRequests')]
    public function testAnOutcomeWithoutAnApplicableVerdictStartsAFiveSecondPause(PeerRequestOutcome $outcome): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($placement, 10.0);
        $placement->requirePlacement('render', '9');
        $clock->setValue($placement, 30.0);
        $mesh->completeRequest($mesh->sent[0][1], $outcome);
        self::assertSame(35.0, $placement->onDemandRetryAt('render:9'));
        self::assertNull(new ReflectionMethod($placement, 'hostingNode')->invoke($placement, 'render:9'));

        $clock->setValue($placement, 34.999);
        $placement->requirePlacement('render', '9');
        self::assertCount(1, $mesh->sent);
        $clock->setValue($placement, 35.0);
        $placement->requirePlacement('render', '9');
        self::assertCount(2, $mesh->sent);
        self::assertNull($placement->onDemandRetryAt('render:9'));
    }

    /** @param bool $answered Whether the request installed a retry pause before the transport threw */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRecoveryAskSendFailurePreservesTheOutcomeAlreadyInstalled(bool $answered): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('node-b', 7));
        $late = null;
        $failure = new EventLoopException('Placement request could not be scheduled');
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->expects(self::once())->method('request')->willReturnCallback(
            static function (string $node, PeerDTO $frame, Closure $onOutcome) use (&$late, $answered, $failure): void {
                $late = $onOutcome;
                if ($answered) {
                    $onOutcome(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
                }
                throw $failure;
            },
        );
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        try {
            $placement->requirePlacement('render', '9', admittedOrder: new PlacementId('node-b', 7, 1));
            self::fail('The transport failure must reach the caller');
        } catch (EventLoopException $caught) {
            self::assertSame($failure, $caught);
        }
        $retry = $placement->onDemandRetryAt('render:9');
        if ($answered) {
            self::assertNotNull($retry);
        } else {
            self::assertNull($retry);
            self::assertTrue($placement->invalidateOnDemandAsk('render:9'), 'The failed recovery request must release its scope');
        }
        $late(new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertSame($retry, $placement->onDemandRetryAt('render:9'));
    }

    /** @param string $stage Local placement operation that fails on the first attempt for one address */
    #[TestWith(['selection'])]
    #[TestWith(['fit'])]
    #[TestWith(['start'])]
    public function testRebuildKeepsALocalPlacementFailureOnItsOwnRetry(string $stage): void
    {
        $mesh = new FakePlacementMesh([self::SELF => [self::SLOTS]], online: [self::SELF, 'observer']);
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $checks = 0;
        $executor->method('requiredCapabilities')->willReturnCallback(static function (string $type, string $index) use ($stage, &$checks): array {
            if ($index === 'first') {
                ++$checks;
                if (($stage === 'selection' && $checks === 1) || ($stage === 'fit' && $checks === 2)) {
                    throw new EventLoopException('Placement requirements unavailable');
                }
            }
            return [];
        });
        $starts = [];
        $executor->method('executePlacement')->willReturnCallback(static function (string $type, string $index) use ($stage, &$starts): int {
            $starts[] = $index;
            if ($stage === 'start' && $starts === ['first']) {
                throw new EventLoopException('Local start could not be scheduled');
            }
            return 1;
        });
        $placement = new ClusterPlacement(self::SELF, $mesh, $executor);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(10.0, 7);
        $placement->requirePlacement('render', 'first');
        $placement->requirePlacement('render', 'second');
        FakePlacementMesh::hosted($placement, 'observer', new HostedAgentsPicture([], null));
        $placement->tick(11.0);
        self::assertSame(PlacementState::Failed, $placement->registry()->get('render:first')->state);
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:second')->state);
        $placement->tick(16.0);
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:first')->state);
        self::assertSame($stage === 'start' ? ['first', 'second', 'first'] : ['second', 'first'], $starts);
    }

    /** @param string $stage Waiting record that requires native retry registration */
    #[TestWith(['no fit'])]
    #[TestWith(['repeated no fit'])]
    #[TestWith(['order'])]
    #[TestWith(['due retry'])]
    public function testARetryRegistrationFailureKeepsTheNextAddressRunnable(string $stage): void
    {
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['host']);
        $mesh->method('nodeCapabilities')->willReturn(['worker', self::SLOTS]);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $orders = [];
        $mesh->method('request')->willReturnCallback(static function (string $node, PeerPlaceAgentDTO $frame) use (&$orders, $stage): void {
            $orders[] = $frame->agentIndex;
            if ($stage === 'order' && $orders === ['first']) {
                throw new EventLoopException('Placement order could not be sent');
            }
        });
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $firstFits = false;
        $executor->method('requiredCapabilities')->willReturnCallback(
            static function (string $type, string $index) use ($stage, &$firstFits): array {
                return $stage !== 'order' && $index === 'first' && !$firstFits ? ['gpu'] : ['worker'];
            },
        );
        $placement = new ClusterPlacement(self::SELF, $mesh, $executor);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(10.0, 7);
        $placement->requirePlacement('render', 'first');
        $placement->requirePlacement('render', 'second');

        FakePlacementMesh::hosted($placement, 'host', new HostedAgentsPicture([], null));
        $original = new EventLoop();
        $placement->attachEventLoop($original);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 11.0);
        if ($stage === 'due retry') {
            $placement->dispatchReady();
            $original->tick();
        }
        $registrations = 0;
        $failures = $stage === 'repeated no fit' ? 2 : 1;
        $loop = TimerRegistrationFixture::loop(static function () use (&$registrations, $failures): void {
            if (++$registrations <= $failures) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        try {
            // The rebuild and its reports are complete. Bind only the next newly created native deadline.
            new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
            $now = $stage === 'due retry' ? 16.0 : 11.0;
            $clock->setValue($placement, $now);
            $placement->dispatchReady();
            if ($failures === 2) {
                $placement->dispatchReady();
            }
            self::assertSame($failures + 1, $registrations);
            self::assertSame($stage === 'order' ? ['first', 'second'] : ['second'], $orders);
            self::assertSame(PlacementState::Placing, $placement->registry()->get('render:second')->state);
            $diagnosis = $stage === 'order' ? 'failed: Placement order could not be sent' : 'unplaced: no capable and online node fits the agent';
            self::assertSame([['render', 'first', $diagnosis]], $sink->notPlaced);
            $timer = new ReflectionProperty($placement, 'timers')->getValue($placement)[PlacementDuty::Retry->value]['render:first'];
            self::assertSame($now + 5.0, $timer->handle->getDeadline());
            $firstFits = true;
            $clock->setValue($placement, $now + 5.0);
            $loop->tick();
            $placement->dispatchReady();
            self::assertSame(PlacementState::Placing, $placement->registry()->get('render:first')->state);
            self::assertSame('first', $orders[array_key_last($orders)]);
        } finally {
            $placement->detachEventLoop();
            $original->close();
            $loop->close();
        }
    }

    /** @param string $operation Owner of the confirmed stop or failed restart */
    #[TestWith(['direct move'])]
    #[TestWith(['after stop'])]
    #[TestWith(['operator fallback'])]
    #[TestWith(['replacement loss'])]
    #[TestWith(['in place'])]
    public function testAStopOrRestartFinishesItsWaitersWhenRetryRegistrationFails(string $operation): void
    {
        $mesh = new FakePlacementMesh([self::SELF => [self::SLOTS], 'old' => [self::SLOTS], 'target' => [self::SLOTS]],
            linked: ['old', 'target'], online: [self::SELF]);
        $executor = new FakePlacementExecutor();
        $restart = new RestartTestSink();
        $placement = new ClusterPlacement(self::SELF, $mesh, $executor, restartSink: $restart);
        $placement->onBecameLeader(10.0, 1);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $original = new EventLoop();
        $placement->attachEventLoop($original);
        $placement->registry()->put(new PlacementRecord('render', 'neighbor', null, PlacementState::Failed));
        $placement->dispatchReady();
        if ($operation === 'in place') {
            $placement->registry()->put(new PlacementRecord('render', 'first', self::SELF, PlacementState::Placing));
            $placement->beginInPlaceRestart('render', 'first');
        } else {
            $placement->placeAgentOnNode('render', 'first', 'old');
            if ($operation === 'after stop') {
                $placement->stopAgentOnNode('render', 'first', 'old');
            }
            if ($operation === 'direct move' || $operation === 'after stop') {
                $placement->placeAgentOnNode('render', 'first', 'target');
            } else {
                $placement->restartElsewhere('render', 'first', 'old', 'target');
            }
            if ($operation === 'replacement loss') {
                FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', 'first'));
            }
        }
        $mesh->receivePlacementRequest($placement, 'reader', new PeerPlacementRequestDTO('render', 'first', 1));
        self::assertSame([], $mesh->outcomes);
        $original->tick();
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts): void {
            if (++$attempts <= 2) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
        $clock->setValue($placement, 15.0);
        try {
            $mesh->linked = ['old'];
            if ($operation === 'in place') {
                $placement->endInPlaceRestart('render', 'first', false, 'no worker');
            } elseif ($operation === 'replacement loss') {
                FakePlacementMesh::status($placement, 'target', PeerAgentStatusDTO::stopped('render', 'first'));
            } else {
                if ($operation === 'operator fallback') {
                    $mesh->online = [];
                }
                FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', 'first'));
            }
            self::assertCount(1, $mesh->outcomes);
            $verdict = $mesh->outcomes[0][1]->reply;
            self::assertSame(DeliveryOutcome::Done, $mesh->outcomes[0][1]->outcome);
            self::assertSame('first', $verdict->agentIndex);
            self::assertSame($operation === 'operator fallback' ? PlacementState::Unplaced : PlacementState::Failed, $verdict->state);
            $reason = match ($operation) {
                'in place' => 'no worker',
                'replacement loss' => 'its worker was lost',
                'operator fallback' => 'no online node to place the agent on',
                default => "peer send refused for node 'target'",
            };
            self::assertSame($reason, $verdict->reason);
            self::assertSame(match ($operation) {
                'replacement loss' => [['render', 'first', 'its worker was lost']],
                'operator fallback' => [['render', 'first', 'no capable node is available']],
                default => [],
            }, $restart->notPlaced);
            $mesh->online = [self::SELF];
            $placement->dispatchReady();
            $placement->dispatchReady();
            self::assertContains(['render', 'neighbor'], $executor->executed);
            if ($operation === 'operator fallback') {
                // Capacity released by the old order can advance the Unplaced fallback.
                $loop->tick();
                $placement->dispatchReady();
            } else {
                $timer = new ReflectionProperty($placement, 'timers')->getValue($placement)[PlacementDuty::Retry->value]['render:first'];
                self::assertSame(20.0, $timer->handle->getDeadline());
            }
            $clock->setValue($placement, 20.0);
            $loop->tick();
            $placement->dispatchReady();
            self::assertContains(['render', 'first'], $executor->executed);
            self::assertCount(1, $mesh->outcomes);
            self::assertSame(3, $attempts);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
            $original->close();
        }
    }

    /** @param bool $named Whether the caller selected a named target */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testADirectPlacementPortStillThrowsWhenItsWaitingRecordCannotArm(bool $named): void
    {
        $placement = $this->settledLeader($this->incapableMesh());
        $cause = new RuntimeException('Retry timer temporarily unavailable');
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts, $cause): void {
            if (++$attempts === 1) {
                throw $cause;
            }
        });
        try {
            $placement->attachEventLoop($loop);
            try {
                if ($named) {
                    $placement->placeAgentOnNode('render', 'first', 'node-b');
                } else {
                    $placement->placeAgentOnBestNode('render', 'first');
                }
                self::fail('The direct placement port must propagate the registration failure');
            } catch (EventLoopException $error) {
                self::assertSame($cause, $error->getPrevious()->getPrevious());
            }
            self::assertSame(2, $attempts);
            self::assertSame(PlacementState::Unplaced, $placement->registry()->get('render:first')->state);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    public function testAnOrdinaryAskReceivesItsRegistrationFailureBeforeAnyPlacementDiagnosis(): void
    {
        $placement = $this->settledLeader($this->incapableMesh());
        $sink = new FakePlacementVerdictSink();
        $interruption = new RuntimeException('Retry timer temporarily unavailable');
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts, $interruption): void {
            if (++$attempts === 1) {
                throw $interruption;
            }
        });
        try {
            $placement->attachEventLoop($loop);
            try {
                $placement->requirePlacement('render', 'first', $sink);
                self::fail('The ordinary caller must receive its native registration failure');
            } catch (EventLoopException $failure) {
                self::assertSame($interruption, $failure->getPrevious());
            }
            self::assertSame([], $sink->notPlaced);
            self::assertSame(2, $attempts);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    public function testAnInterruptedSendCannotClearTheNextAuthoritysRecoveryRequest(): void
    {
        Hilos::$cluster = new ClusterContext();
        $leadership = new SnapshotTestLeadership('previous', 7);
        Hilos::$cluster->registerLeadership($leadership);
        $mesh = $this->createMock(PlacementMesh::class);
        $attempts = [];
        $failure = new EventLoopException('Previous placement send failed');
        $mesh->expects(self::exactly(2))->method('request')->willReturnCallback(
            static function (string $node, PeerDTO $frame, Closure $answer) use (&$placement, $leadership, &$attempts, $failure): void {
                $attempts[$node] = $answer;
                if ($node === 'previous') {
                    $placement->onBecameLeader(10.0, 8);
                    $placement->onLostLeadership();
                    $leadership->leader = 'next';
                    $leadership->currentTerm = 9;
                    PlacementTopicsFixture::recognize($placement, 'next', 9);
                    $placement->requirePlacement('render', '9', admittedOrder: new PlacementId('next', 9, 1));
                    throw $failure;
                }
            },
        );
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor());
        try {
            $placement->requirePlacement('render', '9');
            self::fail('The direct caller must receive the original send failure');
        } catch (EventLoopException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(['previous', 'next'], array_keys($attempts));
        $attempts['previous'](new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertNull($placement->onDemandRetryAt('render:9'));
        self::assertFalse($placement->invalidateOnDemandAsk('render:9'));
        $placement->requirePlacement('render', '9');
        $verdict = PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(9);
        $attempts['next'](new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
        self::assertSame('host', new ReflectionMethod($placement, 'hostingNode')->invoke($placement, 'render:9'));
    }

    public function testAnExpiredTargetCanAskAgainWhileOlderExpiryDebtIsStillRetained(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: 'node-b');
        $placement->requirePlacement('render', '9');
        $asks = new ReflectionProperty(ClusterPlacement::class, 'placementAsks')->getValue($placement);
        for ($index = 0; $index < 200; $index++) {
            $asks->pauseUntil('old:' . $index, 0.0);
        }
        $asks->pauseUntil('render:9', 1.0);
        $placement->requirePlacement('render', '9');
        self::assertCount(2, $mesh->sent);
        self::assertCount(185, new ReflectionProperty(PlacementAsks::class, 'pending')->getValue($asks));
        $placement->requirePlacement('render', '9');
        self::assertCount(2, $mesh->sent);
        self::assertCount(169, new ReflectionProperty(PlacementAsks::class, 'pending')->getValue($asks));
    }

    /**
     * The memory is per agent and not a global quiet period: two people opening two instances at
     * the same second must both get one, which is the whole point of an agent per instance.
     */
    public function testAnAskForOneAgentDoesNotSilenceAnother(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: 'node-b');

        $placement->requirePlacement('render', '9');
        $placement->requirePlacement('render', '10');

        $this->assertCount(2, $mesh->sent);
    }

    /**
     * A cluster between terms has nobody to ask. The ask is dropped rather than turned into a
     * local placement, because a node placing without a leader is exactly the split the consensus
     * layer exists to prevent.
     */
    public function testANodeWithNoLeaderToAskPlacesNothing(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: null);

        $placement->requirePlacement('render', '9');

        $this->assertSame([], $mesh->sent);
    }

    /** A slave requests delivery-pool placement in its membership leader's term. */
    public function testASlaveAsksItsMembershipLeaderForPlacement(): void
    {
        $mesh = $this->hostingMesh();
        $placement = $this->follower($mesh, leaderId: null);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));
        $mesh->sent = [];

        $this->observeMaster('node-c', 4);
        $placement->requirePlacement('mail', '1');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-c', $nodeId);
        $this->assertInstanceOf(PeerPlacementRequestDTO::class, $frame);
        $this->assertSame(4, $frame->authorityTerm);
        $this->assertSame('mail', $frame->agentType);
        $this->assertSame('1', $frame->agentIndex);
    }

    /** A master between terms must respect consensus even when an old placement names a leader. */
    public function testAMasterDoesNotAskAnOldPlacerWhenConsensusNamesNobody(): void
    {
        $mesh = $this->hostingMesh();
        $placement = $this->follower($mesh, leaderId: null);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));
        $mesh->sent = [];

        $placement->requirePlacement('mail', '1');

        $this->assertSame([], $mesh->sent);
    }

    /**
     * The leader answers another node's ask with the same placement it would have run for itself.
     */
    public function testTheLeaderPlacesWhatAnotherNodeAsksFor(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-b', $nodeId);
        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $frame);
    }

    /** Waiting records answer negatively during cooldown; stopped records can be placed immediately. */
    public function testAnAskForARecordWithoutAHostWaitsForARealPlacement(): void
    {
        foreach ([PlacementState::Failed, PlacementState::Unplaced, PlacementState::Stopped] as $state) {
            $mesh = $this->mesh();
            $placement = $this->settledLeader($mesh);
            $placement->registry()->put(new PlacementRecord('render', '9', null, $state));

            $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

            if ($state !== PlacementState::Stopped) {
                $this->assertSame([], $this->placeFrames($mesh));
                $verdicts = $this->verdictFrames($mesh);
                $this->assertCount(1, $verdicts);
                $this->assertSame($state, $verdicts[0][1]->state);
                $this->assertNull($verdicts[0][1]->nodeId);
                $placement->tick((hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND) + 5.0);
                $mesh->sent = array_values(array_filter(
                    $mesh->sent,
                    static fn(array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO,
                ));
            }
            $this->assertCount(1, $this->placeFrames($mesh));
            $this->assertSame('node-b', $mesh->sent[0][0]);
            $this->assertSame([], $this->verdictFrames($mesh), 'No success may name an absent host');
            $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:9')?->state);

            FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
            if ($state !== PlacementState::Stopped) {
                $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
            }

            $verdicts = $this->verdictFrames($mesh);
            $this->assertCount(1, $verdicts);
            $this->assertSame('node-c', $verdicts[0][0]);
            $this->assertSame(PlacementState::Started, $verdicts[0][1]->state);
            $this->assertSame('node-b', $verdicts[0][1]->nodeId);
        }
    }

    /**
     * Nowhere to put the agent is a verdict, not silence: the asking node has a frame waiting
     * and must hear that the ask ended, while the Unplaced record remains available for retry (HIL-1041).
     */
    public function testTheLeaderAnswersUnplacedWhenNoNodeFits(): void
    {
        $mesh = $this->incapableMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $placement->onBecameLeader(1000.0);
        $mesh->sent = [];

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-c', $nodeId);
        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $frame);
        $this->assertSame(PlacementState::Unplaced, $frame->state);
        $this->assertSame('no capable and online node fits the agent', $frame->reason);
        $this->assertNull($frame->nodeId);
    }

    /**
     * Every slot taken is no fit either (HIL-447): the agent costs nothing of its own, yet the
     * leader sends no place frame and answers the asker unplaced.
     */
    public function testTheLeaderAnswersUnplacedWhenEverySlotIsTaken(): void
    {
        $mesh = new FakePlacementMesh(
            capabilities: ['node-b' => ['worker', 'slots=1']],
            linked: ['node-b'],
            online: [self::SELF, 'node-b'],
        );
        $placement = $this->settledLeader($mesh);
        FakePlacementMesh::hosted($placement, 'node-b', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', new PlacementId('node-b', 0, 1), PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $mesh->sent = [];

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        $this->assertCount(1, $mesh->sent, 'No place frame, only the verdict');
        [$nodeId, $frame] = $mesh->sent[0];
        $this->assertSame('node-c', $nodeId);
        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $frame);
        $this->assertSame(PlacementState::Unplaced, $frame->state);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:9')?->state);
        $this->assertNull($placement->registry()->get('render:9')?->nodeId);
    }

    /**
     * The asker hears why as structure, not only as text: every online node's own refusal, in
     * node-id order, exactly as the leader keeps it (HIL-447). The frame carries it whole.
     */
    public function testANoFitVerdictCarriesEveryNodesRefusal(): void
    {
        $mesh = new FakePlacementMesh(
            capabilities: [self::SELF => ['worker'], 'node-b' => ['worker', 'slots=1'], 'node-c' => ['cpu=4', 'slots=4']],
            linked: ['node-b', 'node-c'],
            online: [self::SELF, 'node-b', 'node-c'],
        );
        $placement = $this->settledLeader($mesh);
        FakePlacementMesh::hosted($placement, 'node-b', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', new PlacementId('node-b', 0, 1), PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $mesh->sent = [];

        $mesh->receivePlacementRequest($placement, 'node-d', new PeerPlacementRequestDTO('render', '9', 0));

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-d', $nodeId);
        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $frame);
        $this->assertSame(PlacementState::Unplaced, $frame->state);
        $this->assertSame('no capable and online node fits the agent', $frame->reason);
        $this->assertSame(
            [
                [self::SELF, PlacementRefusalCode::NoDeclaredCapacity],
                ['node-b', PlacementRefusalCode::InsufficientCapacity],
                ['node-c', PlacementRefusalCode::MissingCapabilities],
            ],
            array_map(static fn(PlacementRefusal $r): array => [$r->nodeId, $r->reasonCode], $frame->refusals),
        );
        $this->assertSame(['slots' => ['cost' => 1.0, 'free' => 0.0]], $frame->refusals[1]->shortfalls);
        $this->assertSame(['worker'], $frame->refusals[2]->missingCapabilities);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:9')?->state);
        $this->assertNull($placement->registry()->get('render:9')?->nodeId);

        $kept = $placement->placementRefusals();
        $this->assertCount(1, $kept);
        $this->assertCount(3, $kept[0]->refusals);
        foreach ($frame->refusals as $position => $refusal) {
            $this->assertTrue($refusal->equals($kept[0]->refusals[$position]), 'The verdict carries what the leader kept');
        }

        $parsed = PeerDTO::fromWire($frame->toJson());
        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $parsed);
        $this->assertSame($frame->toJson(), $parsed->toJson(), 'The structure survives the hop');
    }

    public function testAVerdictWithNoOnlineNodeSaysSo(): void
    {
        $mesh = new FakePlacementMesh(capabilities: [], online: []);
        $placement = $this->settledLeader($mesh);

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        [, $frame] = $this->lastSent($mesh);
        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $frame);
        $this->assertSame(PlacementState::Unplaced, $frame->state);
        $this->assertSame('no online node to place the agent on', $frame->reason);
        $this->assertCount(1, $frame->refusals);
        $this->assertSame(PlacementRefusalCode::NoOnlineNodes, $frame->refusals[0]->reasonCode);
        $this->assertNull($frame->refusals[0]->nodeId);
    }

    /**
     * A node that refused the place frame by its own gate: the leader records its refusal and
     * hands the same structure to the asker, beside the same text (HIL-447).
     */
    public function testARemoteGateRefusalReachesTheAskerUnchanged(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->sent = [];
        $refusal = PlacementRefusal::insufficientCapacity('node-b', ['slots' => ['cost' => 1.0, 'free' => 0.0]]);

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'node-b is full', [$refusal]));

        $verdicts = $this->verdictFrames($mesh);
        $this->assertCount(1, $verdicts);
        [$nodeId, $verdict] = $verdicts[0];
        $this->assertSame('node-c', $nodeId);
        $this->assertSame(PlacementState::Failed, $verdict->state);
        $this->assertSame('node-b is full', $verdict->reason);
        $this->assertCount(1, $verdict->refusals);
        $this->assertTrue($refusal->equals($verdict->refusals[0]));

        $record = $placement->registry()->get('render:9');
        $this->assertNotNull($record);
        $this->assertSame(PlacementState::Failed, $record->state);
        $this->assertSame('node-b is full', $record->reason);
        $this->assertTrue($refusal->equals($record->refusals[0]));
        $this->assertSame('node-b is full', $placement->placementRefusals()[0]->reason);
    }

    public function testAnUntypedRemoteFailureReachesTheAskerWithItsTextAndNoRefusal(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->sent = [];

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'no worker'));

        [[, $verdict]] = $this->verdictFrames($mesh);
        $this->assertSame('no worker', $verdict->reason);
        $this->assertSame([], $verdict->refusals, 'No capacity code is invented for a failure the gate did not raise');
    }

    public function testAPlacedVerdictCarriesNoRefusal(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        FakePlacementMesh::hosted($placement, 'node-b', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', new PlacementId('node-b', 0, 9), PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $mesh->sent = [];

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        [[, $verdict]] = $this->verdictFrames($mesh);
        $this->assertSame(PlacementState::Started, $verdict->state);
        $this->assertSame([], $verdict->refusals);
    }

    /**
     * Two asks while the same agent is placing each have their own completion.
     */
    public function testANodeThatAsksTwiceGetsTwoVerdicts(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->sent = [];

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'no worker'));

        $verdicts = $this->verdictFrames($mesh);
        $this->assertCount(2, $verdicts);
        $this->assertSame('node-c', $verdicts[0][0]);
        $this->assertEquals($verdicts[0], $verdicts[1]);
        $this->assertSame(0, $verdicts[0][1]->authorityTerm);
        $this->assertSame(PlacementState::Failed, $verdicts[0][1]->state);
        $this->assertSame('no worker', $verdicts[0][1]->reason);
    }

    public function testDeferredStartedVerdictEchoesBothPeerRequests(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->receivePlacementRequest($placement, 'node-d', new PeerPlacementRequestDTO('render', '9', 0));
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 1));
        self::assertSame([], $this->verdictFrames($mesh));
        self::assertSame(DeliveryRefusalReason::NotLeader, $mesh->outcomes[0][1]->reason);

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 3));
        [[$firstNode, $first], [$secondNode, $second]] = $this->verdictFrames($mesh);
        self::assertSame(['node-c', 0, 'node-b'], [$firstNode, $first->authorityTerm, $first->nodeId]);
        self::assertSame(['node-d', 0, 'node-b'], [$secondNode, $second->authorityTerm, $second->nodeId]);
        self::assertFalse($placement->registry()->get('render:9')->workerStarted);
    }

    public function testTheLeaderKeepsTheStartedReservationWhileTheHostIsOffline(): void
    {
        $mesh = $this->mesh();
        $placement = $this->leaderWithReservation($mesh);
        $started = $placement->registry()->get('render:9');
        $request = new PeerPlacementRequestDTO('render', '9', 0);

        $mesh->receivePlacementRequest($placement, 'node-c', $request);
        self::assertEquals([['node-c', self::placedOutcome('node-b')]], $mesh->outcomes);

        $mesh->online = [self::SELF];
        $placement->noteNodeOffline('node-b', 1001.0);
        $mesh->receivePlacementRequest($placement, 'node-d', $request);
        $placement->tick(1001.4);

        self::assertEquals([['node-c', self::placedOutcome('node-b')]], $mesh->outcomes);
        self::assertSame($started, $placement->registry()->get('render:9'));
        self::assertSame([], $this->placeFrames($mesh));
    }

    /** @param bool $hosted Whether the return must be confirmed by an exact hosted report */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheReturningHostAnswersTheWaitingRequestOnce(bool $hosted): void
    {
        $mesh = $this->mesh();
        $report = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', new PlacementId('node-b', 0, 9), PlacementState::Started, workerStarted: true),
        ], null);
        if ($hosted) {
            $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']), failoverGraceMs: 500);
            $topics = new PlacementTopicsFixture(self::SELF, $placement, rejoinStops: true);
            $placement->onBecameLeader(1000.0);
            $topics->hosted('node-b', $report);
            $placement->tick(1000.0);
        } else {
            $placement = $this->leaderWithReservation($mesh);
        }
        $started = $placement->registry()->get('render:9');
        $mesh->online = [self::SELF];
        $placement->noteNodeOffline('node-b', 1001.0);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        self::assertSame([], $mesh->outcomes);

        $mesh->online = [self::SELF, 'node-b'];
        $placement->noteNodeOnline('node-b', 1001.2);
        if ($hosted) {
            $topics->reconnect('node-b');
            self::assertSame([], $mesh->outcomes);
            $topics->hosted('node-b', $report);
            $placement->tick(1001.2);
        }
        $expected = [['node-c', self::placedOutcome('node-b')]];
        self::assertEquals($expected, $mesh->outcomes);
        self::assertSame($started, $placement->registry()->get('render:9'));

        $placement->noteNodeOnline('node-b', 1001.3);
        if ($hosted) {
            $topics->hosted('node-b', $report);
        }
        $placement->tick(1001.6);
        self::assertEquals($expected, $mesh->outcomes);
        self::assertSame([], $this->placeFrames($mesh));
    }

    public function testTheSameHostSessionConfirmsTheOrderThatStartedDuringItsDeparture(): void
    {
        $mesh = $this->mesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']), failoverGraceMs: 500);
        $topics = new PlacementTopicsFixture(self::SELF, $placement, rejoinStops: true);
        $placement->onBecameLeader(1000.0);
        $empty = new HostedAgentsPicture([], null);
        $topics->hosted('node-b', $empty);
        $placement->tick(1000.0);

        $placement->placeAgentOnBestNode('render', '9');
        $orders = $this->placeFrames($mesh);
        self::assertCount(1, $orders);
        $order = $orders[0];
        $status = PeerAgentStatusDTO::started('render', '9', 1, $order->placementId, 0);
        $outcome = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $status);
        $host = $topics->session('node-b');
        $host->announcedLeave = true;
        ++$host->announcedLeaves;
        $mesh->online = [self::SELF];
        $placement->noteNodeOffline('node-b', 1001.0);
        $mesh->completeRequest($order, $outcome);
        $started = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Started, $started->state);
        self::assertSame($order->placementId, $started->placementId);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        self::assertSame([], $mesh->outcomes);

        $host->announcedLeave = false;
        $mesh->online = [self::SELF, 'node-b'];
        $placement->noteNodeOnline('node-b', 1001.2);
        $topics->hosted('node-b', $empty);
        $placement->tick(1001.2);
        self::assertSame([], $mesh->outcomes);
        $stale = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', null, PlacementState::Started),
        ], null);
        $topics->hosted('node-b', $stale);
        $placement->tick(1001.3);
        self::assertSame([], $mesh->outcomes);

        $report = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', $order->placementId, PlacementState::Started),
        ], null);
        $topics->hosted('node-b', $report);
        $placement->tick(1001.4);
        self::assertSame($host, $topics->session('node-b'));
        self::assertSame($started, $placement->registry()->get('render:9'));
        $expected = [['node-c', self::placedOutcome('node-b')]];
        self::assertEquals($expected, $mesh->outcomes);

        $topics->hosted('node-b', $report);
        $placement->tick(1001.6);
        self::assertEquals($expected, $mesh->outcomes);
        self::assertSame($orders, $this->placeFrames($mesh));
    }

    public function testFailoverAnswersAWaitingRequestWhenTheReplacementStarts(): void
    {
        $mesh = $this->mesh();
        $mesh->capabilities['node-c'] = ['worker', self::SLOTS];
        $mesh->linked[] = 'node-c';
        $mesh->online[] = 'node-c';
        $placement = $this->leaderWithReservation($mesh);
        $mesh->online = [self::SELF, 'node-c'];
        $placement->noteNodeOffline('node-b', 1001.0);
        $mesh->receivePlacementRequest($placement, 'node-d', new PeerPlacementRequestDTO('render', '9', 0));
        self::assertSame([], $mesh->outcomes);

        $placement->tick(1001.6);
        $orders = $this->placeFrames($mesh);
        self::assertCount(1, $orders);
        self::assertSame(['node-c', $orders[0]], $this->lastSent($mesh));
        self::assertSame('node-c', $placement->registry()->get('render:9')->nodeId);
        self::assertSame([], $mesh->outcomes);

        $started = PeerAgentStatusDTO::started('render', '9', 1, $orders[0]->placementId, 0, workerStarted: true);
        $placement->onAgentStatus('node-c', $started);
        $placement->onAgentStatus('node-c', $started);
        $placement->tick(1002.0);
        self::assertEquals([['node-d', self::placedOutcome('node-c')]], $mesh->outcomes);
        self::assertSame($orders, $this->placeFrames($mesh));
    }

    public function testFailoverAnswersAWaitingRequestWithTheNoFitDiagnosis(): void
    {
        $mesh = $this->mesh();
        $mesh->capabilities[self::SELF] = ['cpu=4', self::SLOTS];
        $placement = $this->leaderWithReservation($mesh);
        $mesh->online = [self::SELF];
        $placement->noteNodeOffline('node-b', 1001.0);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        self::assertSame([], $mesh->outcomes);

        $placement->tick(1001.6);
        $placement->tick(1001.7);

        self::assertCount(1, $mesh->outcomes);
        [[$nodeId, $outcome]] = $mesh->outcomes;
        self::assertSame('node-c', $nodeId);
        self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
        self::assertInstanceOf(PeerPlacementVerdictDTO::class, $outcome->reply);
        self::assertSame(PlacementState::Unplaced, $outcome->reply->state);
        self::assertNull($outcome->reply->nodeId);
        self::assertSame('no capable and online node fits the agent', $outcome->reply->reason);
        self::assertCount(1, $outcome->reply->refusals);
        self::assertSame(self::SELF, $outcome->reply->refusals[0]->nodeId);
        self::assertSame(PlacementRefusalCode::MissingCapabilities, $outcome->reply->refusals[0]->reasonCode);
        self::assertSame(['worker'], $outcome->reply->refusals[0]->missingCapabilities);
        self::assertSame([], $this->placeFrames($mesh));
    }

    public function testDepartureDuringAnAnswerLeavesOnlyLiveRequestsWaiting(): void
    {
        $mesh = $this->mesh();
        $placement = $this->leaderWithReservation($mesh, PlacementState::Placing);
        $request = new PeerPlacementRequestDTO('render', '9', 0);
        $local = NodeIdentity::of(self::SELF, 'Leader', NodeRole::Master, []);
        $server = new PeerServer('127.0.0.1', 0, $local, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $first = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use ($mesh, $placement): void {
            $mesh->outcomes[] = ['node-c', $outcome];
            $mesh->online = [self::SELF];
            $placement->noteNodeOffline('node-b', 1001.0);
        });
        $first->handle(fn (PeerRequestReply $reply) => $placement->onPlacementRequest('node-c', $request, $reply));
        $sessions = [];
        foreach (['node-d', 'node-e'] as $nodeId) {
            $sessions[$nodeId] = new PeerNodeSession($server, $nodeId, 'current', 'start', static function (): void {});
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use ($mesh, $nodeId): void {
                $mesh->outcomes[] = [$nodeId, $outcome];
            }, $sessions[$nodeId]->deferredReplies);
            $reply->handle(fn (PeerRequestReply $reply) => $placement->onPlacementRequest($nodeId, $request, $reply));
        }
        self::assertSame([], $mesh->outcomes);

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
        $placed = self::placedOutcome('node-b');
        self::assertEquals([['node-c', $placed]], $mesh->outcomes);
        self::assertCount(1, $sessions['node-d']->deferredReplies);
        self::assertCount(1, $sessions['node-e']->deferredReplies);

        $sessions['node-e']->releaseDeferredReplies();
        self::assertCount(0, $sessions['node-e']->deferredReplies);
        self::assertCount(1, $sessions['node-d']->deferredReplies);
        self::assertEquals([['node-c', $placed]], $mesh->outcomes);

        $mesh->online = [self::SELF, 'node-b'];
        $placement->noteNodeOnline('node-b', 1001.2);
        self::assertEquals([['node-c', $placed], ['node-d', $placed]], $mesh->outcomes);
        self::assertCount(0, $sessions['node-d']->deferredReplies);
        $placement->noteNodeOnline('node-b', 1001.3);
        $placement->tick(1001.6);
        self::assertEquals([['node-c', $placed], ['node-d', $placed]], $mesh->outcomes);
        self::assertSame([], $this->placeFrames($mesh));
    }

    /** @param bool $loseLeadership Whether the host departure is followed by the end of the term */
    #[TestWith([false], 'the host returns')]
    #[TestWith([true], 'the term ends before the outer handler returns')]
    public function testDepartureDuringAnAnswerLeavesTheOuterHandlerWaiting(bool $loseLeadership): void
    {
        $mesh = $this->mesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']), failoverGraceMs: 500);
        $placement->onBecameLeader(1000.0);
        $request = new PeerPlacementRequestDTO('render', '9', 0);
        $local = NodeIdentity::of(self::SELF, 'Leader', NodeRole::Master, []);
        $server = new PeerServer('127.0.0.1', 0, $local, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $session = new PeerNodeSession($server, 'node-d', 'current', 'start', static function (): void {});
        $outer = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use ($mesh): void {
            $mesh->outcomes[] = ['node-d', $outcome];
        }, $session->deferredReplies);
        $inner = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use ($mesh, $placement, $loseLeadership): void {
            $mesh->outcomes[] = ['node-c', $outcome];
            $mesh->online = [self::SELF];
            $placement->noteNodeOffline('node-b', 1001.0);
            if ($loseLeadership) {
                $placement->onLostLeadership();
            }
        });
        $mesh->whenPositioned = static function (string $nodeId, PeerPlaceAgentDTO $order) use ($mesh, $placement, $request, $inner): void {
            $inner->handle(fn (PeerRequestReply $reply) => $placement->onPlacementRequest('node-c', $request, $reply));
            $status = PeerAgentStatusDTO::started('render', '9', 1, $order->placementId, 0);
            $mesh->completeRequest($order, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $status));
        };
        $outer->handle(fn (PeerRequestReply $reply) => $placement->onPlacementRequest('node-d', $request, $reply));
        $orders = $this->placeFrames($mesh);
        self::assertCount(1, $orders);

        $placed = self::placedOutcome('node-b');
        $expected = [['node-c', $placed]];
        if ($loseLeadership) {
            $expected[] = ['node-d', new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)];
            self::assertCount(0, $session->deferredReplies);
        } else {
            self::assertTrue($outer->isDeferredInSession());
            self::assertCount(1, $session->deferredReplies);
        }
        self::assertEquals($expected, $mesh->outcomes);

        $mesh->online = [self::SELF, 'node-b'];
        $placement->noteNodeOnline('node-b', 1001.2);
        if (!$loseLeadership) {
            $expected[] = ['node-d', $placed];
        }
        $placement->tick(1001.6);
        self::assertEquals($expected, $mesh->outcomes);
        self::assertCount(0, $session->deferredReplies);
        self::assertSame($orders, $this->placeFrames($mesh));
    }

    public function testLosingLeadershipFinishesRequestsWaitingForTheOfflineHost(): void
    {
        $mesh = $this->mesh();
        $placement = $this->leaderWithReservation($mesh);
        $mesh->online = [self::SELF];
        $placement->noteNodeOffline('node-b', 1001.0);
        $request = new PeerPlacementRequestDTO('render', '9', 0);
        $mesh->receivePlacementRequest($placement, 'node-c', $request);
        $mesh->receivePlacementRequest($placement, 'node-d', $request);
        self::assertSame([], $mesh->outcomes);

        $placement->onLostLeadership();
        $refused = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        $expected = [['node-c', $refused], ['node-d', $refused]];
        self::assertEquals($expected, $mesh->outcomes);

        $mesh->online = [self::SELF, 'node-b'];
        $placement->noteNodeOnline('node-b', 1001.2);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
        self::assertEquals($expected, $mesh->outcomes);
        self::assertSame([], $this->placeFrames($mesh));
    }

    /** @param int $history Earlier decisions whose observers release them before the last request finishes */
    #[TestWith([3])]
    #[TestWith([63])]
    public function testAcceptedRequestsRetireExactlyAfterDifferentHistories(int $history): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $effects = new ReflectionProperty($placement, 'placementVerdictEffects')->getValue($placement);
        $accepted = new ReflectionProperty($placement, 'acceptedSignalOrders')->getValue($placement);
        $orders = new ReflectionProperty($accepted, 'orders')->getValue($accepted);
        $root = new ReflectionProperty($orders, 'root');
        $order = new PlacementId('node-b', 0, 3);
        $answer = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Unplaced, 'no room');
        $bases = [];
        for ($i = 0; $i < $history; ++$i) {
            $bases[] = $placement->requirePlacement('render', '9', admittedOrder: $order);
            $mesh->answerRequest($this->lastSent($mesh)[1], $answer);
            $mesh->sent = [];
        }
        for ($i = 0; $i < $history - 1; ++$i) {
            unset($sink->current[$i], $bases[$i]);
        }
        self::assertSame(1, $root->getValue($effects)->height);
        self::assertSame(1, $root->getValue($orders)->height);
        $last = $history - 1;
        $new = $placement->requirePlacement('render', '9', admittedOrder: $order);
        self::assertTrue($bases[$last]->isCurrent());
        self::assertTrue(($sink->current[$last])());
        $mesh->answerRequest($this->lastSent($mesh)[1], $answer);
        self::assertSame(2, $root->getValue($orders)->height);
        unset($bases[$last], $sink->current[$last]);
        self::assertTrue($new->isCurrent());
        self::assertTrue(($sink->current[$history])());
        self::assertSame(1, $root->getValue($effects)->height);
        self::assertSame(1, $root->getValue($orders)->height);
        $mesh->sent = [];
        unset($new, $sink->current[$history]);
        self::assertNull($root->getValue($effects));
        self::assertNull($root->getValue($orders));
    }

    /** @param bool $local Whether an equal worker order remains applicable after the host leaves the view */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAConfirmedWorkerRevokesOnlyTheApplicableRequestOrders(bool $local): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        PlacementTopicsFixture::recognize($placement, 'node-b', 3);
        $orders = [
            new PlacementId('node-b', 0, 1),
            new PlacementId('node-a', 1, 7),
            new PlacementId('node-b', 1, 1),
            new PlacementId('node-b', 1, 3),
            new PlacementId('node-b', 1, 3),
            new PlacementId('node-b', 1, 5),
            new PlacementId('node-ba', 1, 7),
            new PlacementId('node-a', 2, 1),
        ];
        $bases = [];
        $answer = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Unplaced, 'no room');
        foreach ($orders as $order) {
            $bases[] = $placement->requirePlacement('render', '9', admittedOrder: $order);
            $mesh->answerRequest($this->lastSent($mesh)[1], $answer);
        }
        $host = $local ? self::SELF : 'remote';
        $worker = new PlacementRecord('render', '9', $host, PlacementState::Started, placementId: $orders[3], workerStarted: true);
        $view = static fn (int $revision): PlacementView => new PlacementView('node-b',
            [$host => [new PeerPlacedAgentEntry('render', '9')]], new PlacementSnapshot('node-b', 3, $revision, [$worker]));
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(1));
        foreach ($sink->current as $ordinary) {
            self::assertFalse($ordinary());
        }
        $group = new ReflectionProperty($placement, 'acceptedSignalOrders')->getValue($placement);
        $entries = new ReflectionProperty($group, 'orders')->getValue($group);
        $root = new ReflectionProperty($entries, 'root');
        $checked = WeakReference::create($root->getValue($entries));
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(2));
        self::assertSame($root->getValue($entries), $checked->get(), 'The identical worker order needs no new partition');

        PlacementTopicsFixture::receiveView($placement, 'node-b', new PlacementView('node-b', [], new PlacementSnapshot('node-b', 3, 3, [])));
        self::assertSame([false, false, false, $local, $local, true, false, true],
            array_map(static fn ($basis): bool => $basis->isCurrent(), $bases));
        PlacementTopicsFixture::recognize($placement, 'node-b', 4);
        foreach ($bases as $basis) {
            self::assertFalse($basis->isCurrent());
        }
    }

    public function testAWorkerAssignmentWithdrawsTheWholeGroupBeforeItReleasesAnyOrder(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $references = [];
        $bases = [];
        $answer = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Unplaced, 'no room');
        for ($sequence = 1; $sequence <= 7; ++$sequence) {
            $order = new PlacementId('node-b', 0, $sequence);
            $references[] = WeakReference::create($order);
            $bases[] = $placement->requirePlacement('render', '9', admittedOrder: $order);
            $mesh->answerRequest($this->lastSent($mesh)[1], $answer);
            $mesh->sent = [];
        }
        unset($order);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 0, 8)));
        foreach ($bases as $i => $basis) {
            self::assertFalse($basis->isCurrent());
            self::assertFalse(($sink->current[$i])());
        }
        unset($basis, $bases);
        $sink->current = [];
        $alive = static fn (): int => count(array_filter($references, static fn (WeakReference $ref): bool => $ref->get() !== null));
        self::assertSame(7, $alive());
        $cleanup = new ReflectionProperty($placement, 'peerCleanup')->getValue($placement);
        $budget = new ReflectionProperty($cleanup, 'remaining');
        // Two seven-leaf trees each owe six branches and seven leaves, in any interleaving.
        for ($step = 0; $step < 26; ++$step) {
            $before = $alive();
            $budget->setValue($cleanup, 1);
            self::assertNull($cleanup->runPortion(newTurn: false));
            self::assertContains($before - $alive(), [0, 1]);
        }
        self::assertFalse($cleanup->hasPending());
        self::assertSame(0, $alive());
    }

    /** @param string $transition How this follower's authority generation ends */
    #[TestWith(['term'])]
    #[TestWith(['release'])]
    #[TestWith(['offline'])]
    public function testEndingFollowerAuthorityRetiresPlacementProofsWithTheirGuardsStillHeld(string $transition): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $bases = [];
        foreach (['left', 'right'] as $index) {
            $bases[] = $placement->requirePlacement('render', $index, admittedOrder: new PlacementId('node-b', 0, 1));
            $mesh->answerRequest($this->lastSent($mesh)[1],
                PeerPlacementVerdictDTO::notPlaced('render', $index, PlacementState::Unplaced, 'no room'));
        }
        $orders = new ReflectionProperty($placement, 'acceptedSignalOrders')->getValue($placement);
        $maps = [
            'signalRecoveryAsks' => new ReflectionProperty($placement, 'signalRecoveryAsks')->getValue($placement),
            'acceptedSignalOrders' => new ReflectionProperty($orders, 'orders')->getValue($orders),
            'placementVerdictEffects' => new ReflectionProperty($placement, 'placementVerdictEffects')->getValue($placement),
        ];
        $root = new ReflectionProperty($maps['signalRecoveryAsks'], 'root');
        $nodes = [];
        foreach ($maps as $map) {
            $branch = $root->getValue($map);
            $nodes[] = WeakReference::create($branch);
            $nodes[] = WeakReference::create($branch->left);
            $nodes[] = WeakReference::create($branch->right);
        }
        unset($branch);
        PlacementTopicsFixture::recognize($placement, 'node-b', 0);
        foreach ($bases as $i => $basis) {
            self::assertTrue($basis->isCurrent());
            self::assertTrue(($sink->current[$i])());
        }

        match ($transition) {
            'term' => PlacementTopicsFixture::recognize($placement, 'node-b', 1),
            'release' => $placement->onPlacementRelease('node-b', 10.0),
            'offline' => $placement->noteNodeOffline('node-b', 10.0),
        };
        foreach ($bases as $i => $basis) {
            self::assertFalse($basis->isCurrent());
            self::assertFalse(($sink->current[$i])());
        }
        self::assertSame([], array_keys(array_filter($maps, static fn ($map): bool => $root->getValue($map) !== null)));
        $alive = static fn (): int => count(array_filter($nodes, static fn (WeakReference $ref): bool => $ref->get() !== null));
        self::assertSame(9, $alive());
        $cleanup = new ReflectionProperty($placement, 'peerCleanup')->getValue($placement);
        $budget = new ReflectionProperty($cleanup, 'remaining');
        for ($remaining = 8; $remaining >= 0; --$remaining) {
            $budget->setValue($cleanup, 1);
            self::assertNull($cleanup->runPortion(newTurn: false));
            self::assertSame($remaining, $alive());
        }
        self::assertFalse($cleanup->hasPending());
    }

    public function testANestedVerdictRestoresTheOuterRecoveryProofAfterTheSinkThrows(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = $this->createStub(PlacementVerdictSink::class);
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $ordinary = $ipc = [];
        $failure = new RuntimeException('Nested sink failed');
        $sink->method('onAgentNotPlaced')->willReturnCallback(function (
            string $type, string $index, string $reason, ?PlacementRecovery $recovery, Closure $guard,
        ) use ($placement, $mesh, &$ordinary, &$ipc, $failure): void {
            $ordinary[$index] = $guard;
            $ipc[$index] = $placement->signalRecoveryVerdict($guard);
            self::assertTrue($ipc[$index]());
            if ($index === 'inner') {
                self::assertNull($placement->signalRecoveryVerdict($ordinary['outer']));
                throw $failure;
            }
            $placement->requirePlacement('render', 'inner', admittedOrder: new PlacementId('node-b', 0, 2));
            try {
                $mesh->answerRequest($this->lastSent($mesh)[1],
                    PeerPlacementVerdictDTO::notPlaced('render', 'inner', PlacementState::Unplaced, 'no room'));
                self::fail('The inner failure must reach the outer sink');
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertNull($placement->signalRecoveryVerdict($ordinary['inner']));
            self::assertTrue($placement->signalRecoveryVerdict($guard)());
        });
        $placement->requirePlacement('render', 'outer', admittedOrder: new PlacementId('node-b', 0, 1));
        $mesh->answerRequest($this->lastSent($mesh)[1], PeerPlacementVerdictDTO::notPlaced('render', 'outer', PlacementState::Unplaced, 'no room'));
        foreach ($ordinary as $index => $guard) {
            self::assertNull($placement->signalRecoveryVerdict($guard));
            self::assertTrue($ipc[$index]());
        }
    }

    public function testOnlyTheCurrentAskConsumesAPlacementVerdictInTheSameTerm(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $placement->requirePlacement('render', '9');
        $first = $mesh->sent[0][1];
        $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        self::assertNotNull($placement->onDemandRetryAt('render:9'));
        $placement->invalidateOnDemandAsk('render:9');
        $placement->requirePlacement('render', '9');
        $second = $mesh->sent[1][1];
        self::assertSame($first->authorityTerm, $second->authorityTerm);
        self::assertNotSame($first, $second);

        $old = PeerPlacementVerdictDTO::placed('render', '9', 'old-host');
        $mesh->answerRequest($first, $old);
        $address = new ReflectionMethod($placement, 'hostingNode');
        self::assertNull($address->invoke($placement, 'render:9'));
        $failed = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Unplaced, 'no fit');
        $mesh->answerRequest($first, $failed);
        self::assertSame([], $sink->notPlaced);
        $mesh->answerRequest($second, $failed);
        $mesh->answerRequest($second, $failed);
        self::assertSame([['render', '9', 'unplaced: no fit']], $sink->notPlaced);
        self::assertTrue(($sink->current[0])());

        $placement->requirePlacement('render', '9');
        $third = $mesh->sent[2][1];
        $placed = PeerPlacementVerdictDTO::placed('render', '9', 'new-host');
        $mesh->answerRequest($second, $failed);
        $mesh->answerRequest($third, $placed);
        self::assertSame('new-host', $address->invoke($placement, 'render:9'));
        self::assertFalse(($sink->current[0])());
        self::assertNull($placement->placementSnapshot());
        self::assertCount(1, $sink->notPlaced);
        PlacementTopicsFixture::recognize($placement, 'node-b', 1);
        self::assertNull($address->invoke($placement, 'render:9'));
    }

    public function testANewTermReplacesAnOpenRequestBeforeItsOutcome(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $placement->requirePlacement('render', '9');
        $first = $mesh->sent[0][1];

        PlacementTopicsFixture::recognize($placement, 'node-b', 1);
        $mesh->sent = [];
        $placement->requirePlacement('render', '9');
        self::assertCount(1, $mesh->sent);
        [$leader, $second] = $mesh->sent[0];
        self::assertSame('node-b', $leader);
        self::assertSame(1, $second->authorityTerm);
        $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Expired));
        self::assertNull($placement->onDemandRetryAt('render:9'));
        $placement->requirePlacement('render', '9');
        self::assertCount(1, $mesh->sent);
        $mesh->answerRequest($second, PeerPlacementVerdictDTO::placed('render', '9', 'new-host'));
        self::assertSame('new-host', new ReflectionMethod($placement, 'hostingNode')->invoke($placement, 'render:9'));
    }

    public function testAnOldRecoveryCallbackAndItsReceiptsLeaveTheNewRequestAndAcceptedOrderIntact(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $sink = new FakePlacementVerdictSink();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $order = new PlacementId('node-b', 0, 1);
        $answer = PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Unplaced, 'no room');
        $old = $placement->requirePlacement('render', '9', admittedOrder: $order);
        $mesh->answerRequest($this->lastSent($mesh)[1], $answer);
        $placement->requirePlacement('render', '9', admittedOrder: $order);
        $pending = $this->lastSent($mesh)[1];

        PlacementTopicsFixture::recognize($placement, 'node-b', 1);
        $new = $placement->requirePlacement('render', '9', admittedOrder: $order);
        $request = $this->lastSent($mesh)[1];
        $mesh->sent = [];
        $mesh->completeRequest($pending, new PeerRequestOutcome(DeliveryOutcome::Expired));
        unset($pending);
        self::assertNull($placement->onDemandRetryAt('render:9'));
        self::assertTrue($new->isCurrent());

        $mesh->answerRequest($request, $answer);
        unset($old, $sink->current[0]);
        self::assertTrue(($sink->current[1])());
        self::assertNotNull($placement->requirePlacement('render', '9', admittedOrder: $order));
        self::assertTrue($new->isCurrent(), 'The accepted order survives replacement of the pending scope');
    }

    public function testLocalWaitsObserveOnlyAcceptedAnswersForTheirAddress(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $view = static fn (int $term, int $revision, PlacementId $order) => new PlacementView('node-b',
            [self::SELF => [new PeerPlacedAgentEntry('render', '9')]],
            new PlacementSnapshot('node-b', $term, $revision, [
                new PlacementRecord('render', '9', self::SELF, PlacementState::Started, placementId: $order, workerStarted: true),
            ]));
        $order = new PlacementId('node-b', 0, 1);
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(0, 1, $order));
        $waiting = $placement->observeLocalSignalPlacement('render:9');
        self::assertNotNull($waiting);
        $placement->requirePlacement('render', '8');
        $mesh->answerRequest($this->lastSent($mesh)[1], PeerPlacementVerdictDTO::placed('render', '8', self::SELF));
        self::assertTrue($waiting($placement));

        $placed = PeerPlacementVerdictDTO::placed('render', '9', self::SELF);
        $placement->requirePlacement('render', '9');
        $oldTerm = $this->lastSent($mesh)[1];
        PlacementTopicsFixture::recognize($placement, 'node-b', 1);
        $adopted = $view(1, 2, $order);
        PlacementTopicsFixture::receiveView($placement, 'node-b', $adopted);
        $mesh->answerRequest($oldTerm, $placed);
        self::assertTrue($waiting($placement));
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(1, 1, new PlacementId('node-b', 1, 2)));
        self::assertSame($adopted->placementSnapshot, $placement->placementSnapshot());
        self::assertTrue($waiting($placement));

        $placement->requirePlacement('render', '9');
        $first = $this->lastSent($mesh)[1];
        PlacementTopicsFixture::recognize($placement, 'node-b', 2);
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(2, 1, $order));
        $placement->requirePlacement('render', '9');
        $second = $this->lastSent($mesh)[1];
        self::assertSame(2, $second->authorityTerm);
        $mesh->answerRequest($first, $placed);
        self::assertTrue($waiting($placement));
        $peerWait = $placement->observeLocalSignalPlacement('render:9');
        $mesh->answerRequest($second, $placed);
        $later = $placement->observeLocalSignalPlacement('render:9');
        PlacementTopicsFixture::receiveView($placement, 'node-b', $view(2, 2, $order));
        self::assertFalse($waiting($placement));
        self::assertFalse($peerWait($placement));
        self::assertTrue($later($placement));
        $readers = new ReflectionProperty(ClusterPlacement::class, 'localPlacementAnswers');
        $reference = $readers->getValue($placement)['render:9'];
        unset($waiting, $peerWait);
        self::assertNotNull($reference->get());
        $placement->requirePlacement('render', '9');
        $mesh->answerRequest($this->lastSent($mesh)[1], $placed);
        self::assertFalse($later($placement));
        unset($later);
        self::assertNull($reference->get());
        self::assertSame([], $readers->getValue($placement));
    }

    /**
     * The leader asking itself has no peer hop: the verdict reaches the master through the
     * sink, not as a frame sent to this node.
     */
    public function testTheLeaderAnswersItsOwnAskThroughTheSink(): void
    {
        $mesh = $this->incapableMesh();
        $sink = new FakePlacementVerdictSink();
        $context = new ClusterContext();
        $context->registerPlacementVerdictSink($sink);
        Hilos::$cluster = $context;

        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $placement->onBecameLeader(1000.0);
        $mesh->sent = [];

        $placement->requirePlacement('render', '9');

        $this->assertSame([], $mesh->sent);
        $this->assertCount(1, $sink->notPlaced);
        $this->assertSame('render', $sink->notPlaced[0][0]);
        $this->assertSame('9', $sink->notPlaced[0][1]);
        $this->assertSame('unplaced: no capable and online node fits the agent', $sink->notPlaced[0][2]);
    }

    public function testTheLeaderKeepsBothLocalPlacementRefusals(): void
    {
        $placement = $this->settledLeader(new FakePlacementMesh(capabilities: [], online: []));
        $sink = new FakePlacementVerdictSink();
        $placement->requirePlacement('render', '9', $sink);
        $placement->requirePlacement('render', '9', $sink);
        self::assertCount(2, $sink->current);
        self::assertTrue(($sink->current[0])());
        unset($sink->current[0]);
        self::assertTrue(($sink->current[1])());
        $placement->onLostLeadership();
        self::assertFalse(($sink->current[1])());
    }

    /**
     * Waiters belong to this term. A deposed leader must not answer an ask it is no longer
     * the one to decide; the nodes will ask the next leader themselves.
     */
    public function testLostLeadershipRefusesPlacementAskers(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $placement->onLostLeadership();
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(DeliveryOutcome::Refused, $mesh->outcomes[0][1]->outcome);
        self::assertSame(DeliveryRefusalReason::NotLeader, $mesh->outcomes[0][1]->reason);
        $mesh->sent = [];

        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'no worker'));

        $this->assertSame([], $this->verdictFrames($mesh));
    }

    public function testARejoinedHostAnswersOnlyAfterReconciliationFindsNoHost(): void
    {
        $mesh = $this->mesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $topics = new PlacementTopicsFixture(self::SELF, $placement, rejoinStops: true);
        $placement->onBecameLeader(1000.0);
        $topics->hosted('node-b', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $placement->noteNodeOffline('node-b', 1001.0);
        $placement->noteNodeOnline('node-b', 1002.0);
        $topics->reconnect('node-b');
        self::assertSame([], $mesh->outcomes);
        $mesh->capabilities = [];
        $report = new HostedAgentsPicture([], null);
        FakePlacementMesh::hosted($placement, 'node-b', $report);
        FakePlacementMesh::hosted($placement, 'node-b', $report);
        $placement->tick(1002.0);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(DeliveryOutcome::Done, $mesh->outcomes[0][1]->outcome);
        self::assertSame(PlacementState::Unplaced, $mesh->outcomes[0][1]->reply->state);
        self::assertSame('no capable and online node fits the agent', $mesh->outcomes[0][1]->reply->reason);
    }

    public function testAnOrdinaryStopWithOutstandingDemandStartsAFreshPlacement(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $original = $placement->registry()->get('render:9')->placementId;
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::stopped('render', '9'));
        $fresh = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Placing, $fresh->state);
        self::assertFalse($original->equals($fresh->placementId));
        self::assertSame([], $mesh->outcomes);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(PlacementState::Started, $mesh->outcomes[0][1]->reply->state);
    }

    public function testAnIdleContinuationLeavesTheNestedOrderItsWaitingAskers(): void
    {
        $mesh = $this->mesh();
        $executor = $this->createStub(PlacementExecutor::class);
        $placement = new ClusterPlacement(self::SELF, $mesh, $executor);
        $placingAfterIdle = false;
        $executor->method('placementProfile')->willReturnCallback(static function () use ($placement, &$placingAfterIdle): ResourceProfile {
            if ($placingAfterIdle) {
                $placingAfterIdle = false;
                $placement->placeAgentOnNode('render', '9', 'node-b');
            }
            return ResourceProfile::none();
        });
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::hosted($placement, 'node-b', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $placement->placeAgentOnNode('render', '9', 'node-b');
        $old = $placement->registry()->get('render:9')->placementId;
        $mesh->receivePlacementRequest($placement, 'waiting', new PeerPlacementRequestDTO('render', '9', 0));

        $placingAfterIdle = true;
        $capacity = $placement->registry()->capacityReleaseRevision();
        $placement->onAgentStatus('node-b', PeerAgentStatusDTO::stopped('render', '9', $old, 0));
        $nested = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Placing, $nested->state);
        self::assertTrue($old->precedes($nested->placementId));
        self::assertSame($capacity + 1, $placement->registry()->capacityReleaseRevision());
        self::assertCount(2, $this->placeFrames($mesh));
        self::assertSame([], $mesh->outcomes);

        $started = PeerAgentStatusDTO::started('render', '9', 1, $nested->placementId, 0, workerStarted: true);
        $placement->onAgentStatus('node-b', $started);
        $placement->onAgentStatus('node-b', $started);
        self::assertCount(1, $mesh->outcomes);
        self::assertSame(PlacementState::Started, $mesh->outcomes[0][1]->reply->state);
    }

    /**
     * The asking node's ignorance is not the leader's: a published view lags by a tick, so an
     * agent placed a moment ago is still unknown to a node that has not been handed the new
     * picture. Placing it again would start a SECOND copy of it.
     */
    public function testAnAgentTheLeaderAlreadyPlacesIsNotPlacedAgain(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::started('render', '9', 1));

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        $this->assertSame([], $this->placeFrames($mesh), 'An already-placed agent is left where it is');
    }

    /**
     * A node that does not lead refuses an ask sent to it: the view it holds is a copy, and
     * placing against a copy is how a deposed leader keeps placing.
     */
    public function testANodeThatDoesNotLeadRefusesAPlacementRequest(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, leaderId: 'node-b');

        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));

        self::assertCount(1, $mesh->outcomes);
        self::assertSame(DeliveryOutcome::Refused, $mesh->outcomes[0][1]->outcome);
        self::assertSame(DeliveryRefusalReason::NotLeader, $mesh->outcomes[0][1]->reason);
        $this->assertSame([], $mesh->sent);
    }

    public function testTheHostedTopicRemovesAnAgentThatStopsItself(): void
    {
        $mesh = $this->hostingMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId('node-b', 0, 1);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', $order));
        $frames = $topics->subscribe('node-b');
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        $this->assertEquals($order, $frames[0]->picture->agents[0]->placementId);

        $placement->noteAgentStopped('render', '9');

        $change = array_last($topics->frames('node-b'));
        $this->assertInstanceOf(PeerTopicChangeDTO::class, $change);
        $this->assertSame(PeerTopicName::HostedAgents, $change->topic);
        $this->assertEquals(new HostedAgentsChange(new HostedAgentRemoval('render', '9', $order)), $change->change);
        $this->assertCount(1, $mesh->placeOutcomes);
        $this->assertSame([], $placement->hostedAgentsPicture()->agents);
    }

    public function testAStoppedAgentIsRemovedFromTheCopiesOfBothLeaders(): void
    {
        $mesh = $this->hostingMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId('node-b', 0, 1);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', $order));
        $topics->subscribe('node-b');
        PlacementTopicsFixture::recognize($placement, 'node-c', 1);
        $topics->subscribe('node-c');

        $placement->noteAgentStopped('render', '9');

        foreach (['node-b', 'node-c'] as $node) {
            $change = array_last($topics->frames($node));
            $this->assertInstanceOf(PeerTopicChangeDTO::class, $change);
            $this->assertSame(PeerTopicName::HostedAgents, $change->topic);
            $this->assertEquals(new HostedAgentsChange(new HostedAgentRemoval('render', '9', $order)), $change->change);
        }
        $this->assertCount(1, $mesh->placeOutcomes);
    }

    /**
     * On the leader there is nobody to tell: it forgets the record itself, the same write an
     * inbound stopped status would have made.
     */
    public function testTheLeaderForgetsAnAgentItStoppedHostingItself(): void
    {
        // The one case where the leader hosts the agent itself, so this mesh — unlike the others —
        // advertises the local node as capable.
        $mesh = new FakePlacementMesh(
            capabilities: [self::SELF => ['worker', 'cpu=4', self::SLOTS]],
            linked: [self::SELF],
            online: [self::SELF],
        );
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $placement->onBecameLeader(1000.0);
        $placement->placeAgentOnNode('render', '9', self::SELF);

        $placement->noteAgentStopped('render', '9');

        $this->assertNull($placement->registry()->get('render:9'));
        $this->assertSame([], $mesh->sent, 'The leader tells nobody what it already knows');
    }

    /**
     * Every agent stop on the node arrives here, including the replicas and leader-hosted
     * singletons placement never put anywhere. Only what this node was PLACED with is news.
     */
    public function testAnAgentThisNodeWasNeverPlacedWithIsNotReported(): void
    {
        $mesh = $this->hostingMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 0, 1)));
        $mesh->sent = [];

        $placement->noteAgentStopped('presence', null);

        $this->assertSame([], $mesh->sent);
    }

    /**
     * Builds a mesh with one capable data-plane node to place onto.
     *
     * @return FakePlacementMesh Mesh recording what the coordinator sent
     */
    private function mesh(): FakePlacementMesh
    {
        return new FakePlacementMesh(
            capabilities: ['node-b' => ['worker', 'cpu=4', self::SLOTS]],
            linked: ['node-b'],
            online: [self::SELF, 'node-b'],
        );
    }

    /**
     * Builds the same mesh with this node advertising room as well, for the cases where it
     * receives a place frame: the node's own gate lets the agent in before it starts (HIL-447).
     *
     * @return FakePlacementMesh Mesh recording what the coordinator sent
     */
    private function hostingMesh(): FakePlacementMesh
    {
        $mesh = $this->mesh();
        $mesh->capabilities[self::SELF] = ['worker', self::SLOTS];

        return $mesh;
    }

    /**
     * Builds a mesh whose online nodes do not advertise the worker tag the agent requires.
     *
     * @return FakePlacementMesh Mesh with no capable host
     */
    private function incapableMesh(): FakePlacementMesh
    {
        return new FakePlacementMesh(
            capabilities: [self::SELF => ['cpu=4']],
            linked: [],
            online: [self::SELF],
        );
    }

    /**
     * Builds a coordinator that won a term and heard from every other node online, so its rebuild
     * no longer holds an agent it has no record of (HIL-1217).
     *
     * @param FakePlacementMesh $mesh Mesh the coordinator sends through
     * @return ClusterPlacement Coordinator under test
     */
    private function settledLeader(FakePlacementMesh $mesh): ClusterPlacement
    {
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        if ($mesh->online !== []) {
            PlacementTopicsFixture::forPlacement($placement);
        }
        $placement->onBecameLeader(1000.0);
        foreach ($mesh->online as $nodeId) {
            if ($nodeId !== self::SELF) {
                FakePlacementMesh::hosted($placement, $nodeId, new HostedAgentsPicture([], null));
            }
        }
        $placement->tick(1000.0);

        return $placement;
    }

    /**
     * Builds a leader without hosted accounting and seeds an existing reservation.
     *
     * @param FakePlacementMesh $mesh Mesh the coordinator sends through
     * @param PlacementState $state Progress of the reservation on node-b
     * @return ClusterPlacement Coordinator under test
     */
    private function leaderWithReservation(FakePlacementMesh $mesh, PlacementState $state = PlacementState::Started): ClusterPlacement
    {
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']), failoverGraceMs: 500);
        $placement->onBecameLeader(1000.0);
        $placement->registry()->put(new PlacementRecord('render', '9', 'node-b', $state));
        return $placement;
    }

    /**
     * @param string $nodeId Host named in the verdict
     * @return PeerRequestOutcome Started answer in the tests' leadership term
     */
    private static function placedOutcome(string $nodeId): PeerRequestOutcome
    {
        return new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', $nodeId)->withAuthorityTerm(0));
    }

    /**
     * Builds a coordinator on a node that has never taken a term, with leadership answering a
     * fixed id.
     *
     * @param FakePlacementMesh $mesh Mesh the coordinator sends through
     * @param ?string $leaderId Node id leadership reports, or null when nobody leads
     * @return ClusterPlacement Coordinator under test
     */
    private function follower(FakePlacementMesh $mesh, ?string $leaderId): ClusterPlacement
    {
        $context = new ClusterContext();
        $context->registerLeadership(new MembershipLeadership());
        Hilos::$cluster = $context;

        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        if ($leaderId !== null) {
            PlacementTopicsFixture::recognize($placement, $leaderId, 0);
        }
        return $placement;
    }

    /**
     * @param FakePlacementMesh $mesh Mesh the coordinator sent through
     * @return array{0: string, 1: PeerDTO} Most recently sent frame, with the node it went to
     */
    private function lastSent(FakePlacementMesh $mesh): array
    {
        $this->assertNotEmpty($mesh->sent, 'The coordinator sent nothing at all');

        return $mesh->sent[count($mesh->sent) - 1];
    }

    /**
     * @param FakePlacementMesh $mesh Mesh the coordinator sent through
     * @return list<PeerPlaceAgentDTO> Every place-agent frame sent so far, in order
     */
    private function placeFrames(FakePlacementMesh $mesh): array
    {
        return array_values(array_filter(
            array_map(static fn(array $sent): PeerDTO => $sent[1], $mesh->sent),
            static fn(PeerDTO $frame): bool => $frame instanceof PeerPlaceAgentDTO,
        ));
    }

    /**
     * @param FakePlacementMesh $mesh Mesh the coordinator sent through
     * @return list<array{0: string, 1: PeerPlacementVerdictDTO}> Verdict frames, with the node each went to
     */
    private function verdictFrames(FakePlacementMesh $mesh): array
    {
        $verdicts = [];
        foreach ($mesh->sent as $sent) {
            if ($sent[1] instanceof PeerPlacementVerdictDTO) {
                $verdicts[] = $sent;
            }
        }

        return $verdicts;
    }
}

/**
 * Fake sink that records not-placed verdicts the leader applied to itself.
 */
final class FakePlacementVerdictSink implements PlacementVerdictSink
{
    /** @var list<array{0: string, 1: ?string, 2: string}> Not-placed calls, as [type, index, reason] */
    public array $notPlaced = [];

    /** @var list<?Closure> Deferred authority for each received decision */
    public array $current = [];

    /**
     * @param string $agentType Agent type that was not placed
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @param string $reason Why the agent was not placed
     */
    public function onAgentNotPlaced(
        string $agentType,
        ?string $agentIndex,
        string $reason,
        ?PlacementRecovery $recovery = null,
        ?Closure $current = null,
    ): void
    {
        $this->notPlaced[] = [$agentType, $agentIndex, $reason];
        $this->current[] = $current;
    }
}
