<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Probe;

use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveObstacle;
use Hilos\Cluster\Placement\MoveVerdict;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\PinnedProbeAgentDaemon;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins the placement contract of the pinned probe: a project may list its record as it is, it
 * takes a slot and nothing else, and a planned move leaves a running one on its node.
 */
final class PinnedProbePlacementContractTest extends TestCase
{
    private const string SELF = 'node-a';
    private const string HOST = 'node-b';
    private const string OTHER = 'node-c';
    private const int TERM = 2;
    private const string INDEX = '3';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PinnedProbeTestHilos::class);
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);

        parent::tearDown();
    }

    public function testTheRecordPassesTopologyValidationPinned(): void
    {
        new TopologyValidator()->validate(PinnedProbeTestHilos::class);

        self::assertTrue(AgentRegistry::pinned(PinnedProbeTestHilos::AGENTS[HilosAgentType::HILOS_PROBE_PINNED]));
    }

    public function testTheDaemonDeclaresNeitherACostNorATag(): void
    {
        $daemon = new PinnedProbeAgentDaemon(self::INDEX);

        self::assertSame(HilosAgentType::HILOS_PROBE_PINNED, $daemon->getType());
        self::assertSame(self::INDEX, $daemon->getIndex());
        self::assertSame([], $daemon->placementProfile()->costs);
        self::assertSame([], $daemon->requiredCapabilities());
        self::assertSame([], $daemon->fixedRequiredCapabilities());
        self::assertFalse($daemon->requiresMonopolisticProcess());
    }

    /** The ballast runs beside it on the same node and may go, so the mark is what holds the probe. */
    public function testAPlannedMoveLeavesTheRunningProbeAndTakesTheBallast(): void
    {
        $mesh = new FakePlacementMesh(
            [self::SELF => ['slots=10'], self::HOST => ['slots=10'], self::OTHER => ['slots=10']],
            linked: [self::HOST, self::OTHER],
            online: [self::SELF, self::HOST, self::OTHER],
        );
        $leader = new ClusterPlacement(self::SELF, $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture(self::SELF, $leader, rejoinStops: true);
        $leader->onBecameLeader(1000.0, self::TERM);
        $topics->hosted(self::OTHER, new HostedAgentsPicture([], null));
        $topics->hosted(self::HOST, new HostedAgentsPicture([
            $this->running(HilosAgentType::HILOS_PROBE_PINNED, 1),
            $this->running(HilosAgentType::HILOS_PROBE_BALLAST, 2),
        ], null));
        // Applying a fact queues the same address once more, so one pass does not empty the queue.
        for ($pass = 0; $pass < 3; ++$pass) {
            $leader->tick(1000.1);
        }
        $probe = $leader->registry()->get('hilos_probe_pinned:3');
        self::assertSame(PlacementState::Started, $probe?->state);
        self::assertSame(self::HOST, $probe->nodeId);

        self::assertSame(MoveObstacle::Pinned, $this->move($leader, HilosAgentType::HILOS_PROBE_PINNED)->obstacle);
        self::assertSame([], $mesh->sent);
        self::assertSame($probe, $leader->registry()->get('hilos_probe_pinned:3'));

        self::assertTrue($this->move($leader, HilosAgentType::HILOS_PROBE_BALLAST)->isAllowed());
        self::assertCount(1, $mesh->sent);
        self::assertSame(self::HOST, $mesh->sent[0][0]);
    }

    /**
     * @param string $agentType Probe the host reports
     * @param int $sequence Order number that tells the two placements apart
     * @return PeerPlacedAgentEntry Copy the host's worker has started
     */
    private function running(string $agentType, int $sequence): PeerPlacedAgentEntry
    {
        return new PeerPlacedAgentEntry(
            $agentType, self::INDEX, new PlacementId(self::SELF, self::TERM, $sequence), PlacementState::Started, workerStarted: true,
        );
    }

    /**
     * @param string $agentType Probe to move to the node that hosts nothing
     * @return MoveVerdict Allowed when the move has started
     */
    private function move(ClusterPlacement $leader, string $agentType): MoveVerdict
    {
        return $leader->movePlanned($agentType, self::INDEX, self::OTHER, static function (): void {
            self::fail('No host refused a stop here');
        });
    }
}

/**
 * Project facade that lists the pinned probe and the movable ballast the way a cluster stand does.
 *
 * Abstract because only its registry constant is read: nothing here builds a database.
 */
abstract class PinnedProbeTestHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_PROBE_BALLAST => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_BALLAST],
        HilosAgentType::HILOS_PROBE_PINNED => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_PINNED],
    ];
}
