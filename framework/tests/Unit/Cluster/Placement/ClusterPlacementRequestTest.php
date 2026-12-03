<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\DeliveryOutcome;
use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\TimeConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementAsks;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\PendingLeadership;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** A slave requests delivery-pool placement from the leader that already placed its library. */
    public function testASlaveAsksTheLeaderThatPlacedItsWork(): void
    {
        $mesh = $this->hostingMesh();
        $placement = $this->follower($mesh, leaderId: null);
        Hilos::$cluster->registerLeadership(new PendingLeadership());
        $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));
        $mesh->sent = [];

        $placement->requirePlacement('mail', '1');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-b', $nodeId);
        $this->assertInstanceOf(PeerPlacementRequestDTO::class, $frame);
        $this->assertSame('mail', $frame->agentType);
        $this->assertSame('1', $frame->agentIndex);
    }

    /** A master between terms must respect consensus even when an old placement names a leader. */
    public function testAMasterDoesNotAskAnOldPlacerWhenConsensusNamesNobody(): void
    {
        $mesh = $this->hostingMesh();
        $placement = $this->follower($mesh, leaderId: null);
        $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO('library', null, new PlacementId('node-b', 0, 1)));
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
        FakePlacementMesh::reply($placement, 'node-b', new PeerPlacementReportDTO([new PeerPlacedAgentEntry('render', '1')]));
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
        FakePlacementMesh::reply($placement, 'node-b', new PeerPlacementReportDTO([new PeerPlacedAgentEntry('render', '1')]));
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
        FakePlacementMesh::reply($placement, 'node-b', new PeerPlacementReportDTO([new PeerPlacedAgentEntry('render', '9')]));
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
        $placement->onPlacementQuery('node-b', new PeerPlacementQueryDTO('next-term', 1));
        self::assertNull($address->invoke($placement, 'render:9'));
    }

    public function testANewTermReplacesAnOpenRequestBeforeItsOutcome(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $placement->requirePlacement('render', '9');
        $first = $mesh->sent[0][1];

        $placement->onPlacementQuery('node-b', new PeerPlacementQueryDTO('next-term', 1));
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

    public function testLocalWaitsObserveOnlyAcceptedAnswersForTheirAddress(): void
    {
        $mesh = $this->mesh();
        $placement = $this->follower($mesh, 'node-b');
        $view = static fn (int $term, int $revision, PlacementId $order) => new PeerPlacementViewDTO('node-b',
            [self::SELF => [new PeerPlacedAgentEntry('render', '9')]],
            new PlacementSnapshot('node-b', $term, $revision, [
                new PlacementRecord('render', '9', self::SELF, PlacementState::Started, placementId: $order, workerStarted: true),
            ]));
        $order = new PlacementId('node-b', 0, 1);
        $placement->onPlacementView('node-b', $view(0, 1, $order));
        $waiting = $placement->observeLocalSignalPlacement('render:9');
        self::assertNotNull($waiting);
        $placement->requirePlacement('render', '8');
        $mesh->answerRequest($this->lastSent($mesh)[1], PeerPlacementVerdictDTO::placed('render', '8', self::SELF));
        self::assertTrue($waiting($placement));

        $placed = PeerPlacementVerdictDTO::placed('render', '9', self::SELF);
        $placement->requirePlacement('render', '9');
        $oldTerm = $this->lastSent($mesh)[1];
        $placement->onPlacementQuery('node-b', new PeerPlacementQueryDTO('next-term', 1));
        $adopted = $view(1, 2, $order);
        $placement->onPlacementView('node-b', $adopted);
        $mesh->answerRequest($oldTerm, $placed);
        self::assertTrue($waiting($placement));
        $placement->onPlacementView('node-b', $view(1, 1, new PlacementId('node-b', 1, 2)));
        self::assertSame($adopted->placementSnapshot, $placement->placementSnapshot());
        self::assertTrue($waiting($placement));

        $placement->requirePlacement('render', '9');
        $first = $this->lastSent($mesh)[1];
        $placement->onPlacementQuery('node-b', new PeerPlacementQueryDTO('following-term', 2));
        $placement->onPlacementView('node-b', $view(2, 1, $order));
        $placement->requirePlacement('render', '9');
        $second = $this->lastSent($mesh)[1];
        self::assertSame(2, $second->authorityTerm);
        $mesh->answerRequest($first, $placed);
        self::assertTrue($waiting($placement));
        $peerWait = $placement->observeLocalSignalPlacement('render:9');
        $mesh->answerRequest($second, $placed);
        $later = $placement->observeLocalSignalPlacement('render:9');
        $placement->onPlacementView('node-b', $view(2, 2, $order));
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

    public function testMissingHostReportAnswersOnlyAfterReconciliationFindsNoHost(): void
    {
        $mesh = $this->mesh();
        $placement = $this->settledLeader($mesh);
        $mesh->receivePlacementRequest($placement, 'node-c', new PeerPlacementRequestDTO('render', '9', 0));
        $placement->tick(1001.0);
        $placement->tick(1100.0);
        $query = $mesh->takeFixtureQuery('node-b');
        self::assertNotNull($query);
        self::assertSame([], $mesh->outcomes);
        $mesh->capabilities = [];
        $report = new PeerPlacementReportDTO([], queryId: $query->queryId);
        $placement->onPlacementReport('node-b', $report);
        $placement->onPlacementReport('node-b', $report);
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

    /**
     * The other end of the life: the agent stopped itself, so the node it ran on drops it from
     * what it hosts and tells the leader with the stopped status a revoke would have sent.
     */
    public function testAStoppedAgentLeavesWhatTheNodeHostsAndIsReported(): void
    {
        $mesh = $this->hostingMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 0, 1)));

        $placement->noteAgentStopped('render', '9');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-b', $nodeId, 'The report goes to the leader that placed this work');
        $this->assertInstanceOf(PeerAgentStatusDTO::class, $frame);
        $this->assertSame(PlacementState::Stopped, $frame->state);

        $placement->onPlacementQuery('node-b', new PeerPlacementQueryDTO('query', 0));
        [, $report] = $this->lastSent($mesh);
        $this->assertInstanceOf(PeerPlacementReportDTO::class, $report);
        $this->assertSame([], $report->agents, 'A stopped agent is no longer reported as hosted');
    }

    /**
     * A rebuild query moves later stop reports to the leader that now owns the placement record.
     */
    public function testAStoppedAgentIsReportedToTheLeaderThatRebuiltThisNodesPicture(): void
    {
        $mesh = $this->hostingMesh();
        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 0, 1)));
        $placement->onPlacementQuery('node-c', new PeerPlacementQueryDTO('query', 1));

        $placement->noteAgentStopped('render', '9');

        [$nodeId, $frame] = $this->lastSent($mesh);
        $this->assertSame('node-c', $nodeId);
        $this->assertInstanceOf(PeerAgentStatusDTO::class, $frame);
        $this->assertSame(PlacementState::Stopped, $frame->state);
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
        $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 0, 1)));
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
        $placement->onBecameLeader(1000.0);
        foreach ($mesh->online as $nodeId) {
            if ($nodeId !== self::SELF) {
                FakePlacementMesh::reply($placement, $nodeId, new PeerPlacementReportDTO([]));
            }
        }
        $placement->tick(1000.0);

        return $placement;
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
        $context->registerLeadership(new LocateTestLeadership($leaderId, false));
        Hilos::$cluster = $context;

        $placement = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor(['worker']));
        if ($leaderId !== null) {
            $placement->onPlacementQuery($leaderId, new PeerPlacementQueryDTO('authority', 0));
            $mesh->sent = [];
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
