<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Probe;

use Hilos\Cluster\Probe\AddresseeProbeAgent;
use Hilos\Cluster\Probe\AddresseeProbeAgentDaemon;
use Hilos\Cluster\Probe\BallastProbeAgent;
use Hilos\Cluster\Probe\BallastProbeAgentDaemon;
use Hilos\Cluster\Probe\ClaimerProbeAgent;
use Hilos\Cluster\Probe\ClaimerProbeAgentDaemon;
use Hilos\Cluster\Probe\ClusterProbe;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Cluster\Probe\DbProbeAgent;
use Hilos\Cluster\Probe\DbProbeAgentDaemon;
use Hilos\Cluster\Probe\FleetProbeAgent;
use Hilos\Cluster\Probe\FleetProbeAgentDaemon;
use Hilos\Cluster\Probe\PinnedProbeAgent;
use Hilos\Cluster\Probe\PinnedProbeAgentDaemon;
use Hilos\Cluster\Probe\RtSetProbeAgent;
use Hilos\Cluster\Probe\RtSetProbeAgentDaemon;
use Hilos\Cluster\Probe\SenderProbeAgent;
use Hilos\Cluster\Probe\SenderProbeAgentDaemon;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Topology\AgentCommandRouteRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Runtime\State\Item\HilosProbeFleetStatus;
use Hilos\Runtime\State\Item\HilosProbeNote;
use PHPUnit\Framework\TestCase;

/**
 * The records a project copies when it lists a cluster probe, and what each of them declares.
 *
 * A project writes nothing of these rows but the key: the value is {@see ClusterProbe::AGENTS},
 * so the flags every cluster stand stands on are pinned here, once, rather than in each demo.
 */
final class ClusterProbeRegistryTest extends TestCase
{
    public function testTheRegistryHoldsTheEightProbesUnderTheirFrameworkTypes(): void
    {
        $this->assertSame(
            [
                HilosAgentType::HILOS_PROBE_FLEET,
                HilosAgentType::HILOS_PROBE_CLAIMER,
                HilosAgentType::HILOS_PROBE_BALLAST,
                HilosAgentType::HILOS_PROBE_PINNED,
                HilosAgentType::HILOS_PROBE_DB,
                HilosAgentType::HILOS_PROBE_RT_SET,
                HilosAgentType::HILOS_PROBE_SENDER,
                HilosAgentType::HILOS_PROBE_ADDRESSEE,
            ],
            array_keys(ClusterProbe::AGENTS),
        );
        $this->assertSame('hilos_probe_fleet', HilosAgentType::HILOS_PROBE_FLEET, 'The harness addresses the fleet by this id');
        $this->assertSame('hilos_probe_claimer', HilosAgentType::HILOS_PROBE_CLAIMER);
        $this->assertSame('hilos_probe_ballast', HilosAgentType::HILOS_PROBE_BALLAST);
        $this->assertSame('hilos_probe_pinned', HilosAgentType::HILOS_PROBE_PINNED);
    }

    public function testTheFleetIsAnIndexedPoolPlacedByPolicy(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_FLEET];
        $this->assertSame(FleetProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(FleetProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        // The leader places a fleet, so the registry must hand each instance its index.
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        // Both placement axes, so the declaration the harness depends on cannot change in
        // silence: one instance per fleet index cluster-wide, on the node the policy picked.
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        $this->assertTrue(is_subclass_of(FleetProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_FLEET, FleetProbeAgent::AGENT_TYPE);

        // Its own row by its index, and nothing else of the collection.
        $this->assertSame(
            [HilosProbeFleetStatus::RT_COLLECTION => TruthSourceOperation::BY_KIND],
            FleetProbeAgent::OWNS_RT_ROWS,
        );
        $this->assertSame(['3'], (new FleetProbeAgent('3'))->ownedRtRowKeys(HilosProbeFleetStatus::RT_COLLECTION));
    }

    /**
     * The fleet can run beside the index agent without taking over any of its commands.
     */
    public function testTheFleetDoesNotOwnIndexCommands(): void
    {
        $fleetRoutes = AgentCommandRouteRegistry::routes([
            HilosAgentType::HILOS_PROBE_FLEET => ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_FLEET],
        ]);
        $indexRoutes = AgentCommandRouteRegistry::routes([
            HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => AbstractHilosIndexAgent::class],
        ]);

        $this->assertSame([], array_intersect_key($fleetRoutes, $indexRoutes));
    }

    public function testTheClaimerIsDeclaredSoThatNothingStartsItByItself(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_CLAIMER];
        $this->assertSame(ClaimerProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(ClaimerProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(is_subclass_of(ClaimerProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_CLAIMER, ClaimerProbeAgent::AGENT_TYPE);

        // The load-bearing pair, and the reason this agent can live in the registry at all: an
        // agent that stages a two-owner split must reach the mesh only when a scenario asks for
        // it. INDEXED keeps it out of the framework's policy-placement sweep, which places the
        // unindexed ones by itself, and POLICY keeps it off the leader's own node - it has to
        // land on the data plane, where the fleet writes, or it would clash with nobody.
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));

        // Gated to the data plane like a fleet member, because that is where the rows it means
        // to claim are already written; a claimer the policy could only put on a coordination
        // node would clash with nobody and the scenario would pass on nothing.
        $daemon = new ClaimerProbeAgentDaemon('0');
        $this->assertSame([ClusterProbe::CAPABILITY_WORKER], $daemon->requiredCapabilities());
        $this->assertFalse($daemon->requiresMonopolisticProcess());

        // The whole collection the fleet owns by rows, which is the overlap the guard names.
        $this->assertSame(
            [HilosProbeFleetStatus::RT_COLLECTION => TruthSourceOperation::BY_KIND],
            ClaimerProbeAgent::OWNS_RT,
        );
    }

    public function testTheBallastCostsRamAndRequiresNoTag(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_BALLAST];
        $this->assertSame(BallastProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(BallastProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(is_subclass_of(BallastProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_BALLAST, BallastProbeAgent::AGENT_TYPE);

        // Indexed and policy-placed like the claimer: only a scenario brings one up, and the
        // leader chooses its node.
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));

        // No tag, so only the rule "no declared capacity, no placed work" keeps it off the
        // masters - the rule the capacity scenario checks (HIL-448). The cost is what it is for.
        $daemon = new BallastProbeAgentDaemon('0');
        $this->assertSame([], $daemon->requiredCapabilities());
        $this->assertSame(
            [ClusterProbe::RESOURCE_RAM => BallastProbeAgentDaemon::RAM_COST],
            $daemon->placementProfile()->costs,
        );
        $this->assertSame(['ram' => 2.0], $daemon->placementProfile()->costs, 'The scenario mirrors ram=2');
        $this->assertFalse($daemon->requiresMonopolisticProcess());
        // Work that may be moved, which is what a scenario puts beside the pinned probe.
        $this->assertFalse(AgentRegistry::pinned($entry));
    }

    public function testThePinnedProbeIsStagedLikeTheBallastAndMayNotBeMoved(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_PINNED];
        $this->assertSame(PinnedProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(PinnedProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(is_subclass_of(PinnedProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_PINNED, PinnedProbeAgent::AGENT_TYPE);

        // Indexed and policy-placed like the ballast: only a scenario brings one up, and the
        // leader chooses its first node. The mark is what keeps it there afterwards.
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));
        $this->assertTrue(AgentRegistry::pinned($entry));
    }

    /**
     * The database probe can perform writes and reads on particular nodes, including coordinators.
     */
    public function testTheDbProbeIsANodeReplicaAndNothingElse(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_DB];
        $this->assertSame(DbProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(DbProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(is_subclass_of(DbProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_DB, DbProbeAgent::AGENT_TYPE);

        // The declaration scenario 11 stands on: one replica on every node, so the node that
        // writes and the node that reads are two particular nodes rather than wherever a
        // placement landed. Neither of the two axes a placed agent carries may stand beside it,
        // and this pins that as much as the scope - a node replica has no index to hand out and
        // no node to pick, and topology validation refuses either next to it.
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertArrayNotHasKey(AgentRegistryKey::PLACEMENT, $entry);

        // Placed on every node including the coordination ones, so it gates on no capability -
        // unlike the fleet, which only a WORKER node may host.
        $daemon = new DbProbeAgentDaemon();
        $this->assertSame([], $daemon->requiredCapabilities());
        $this->assertFalse($daemon->requiresMonopolisticProcess());
    }

    public function testTheDbProbeClaimsOnlyItsNodesProbeValuesSet(): void
    {
        // The claim reads the whole collection but writes only this node's set. Settings has
        // no claim at any width, and the probe never removes its rows.
        $claims = OwnershipDeclaration::dbSetCollectionsOf(DbProbeAgent::class);

        $this->assertSame([HilosDbContext::probeValues], array_keys($claims));
        $this->assertSame(
            [TruthSourceOperation::Add, TruthSourceOperation::Update],
            $claims[HilosDbContext::probeValues]->asList(),
        );
        $this->assertSame(
            [HilosDbContext::probeValues => [TruthSourceOperation::Add, TruthSourceOperation::Update]],
            DbProbeAgent::OWNS_DB_SET,
        );
        $this->assertSame([], OwnershipDeclaration::dbCollectionsOf(DbProbeAgent::class));
        $this->assertSame([], OwnershipDeclaration::dbRowCollectionsOf(DbProbeAgent::class));
        $this->assertNotContains(HilosDbContext::probeValues, DbProbeAgent::readDbCollections());
        $this->assertSame('', (new DbProbeAgent())->ownedDbSetKey(HilosDbContext::probeValues));
    }

    /**
     * The runtime probe can run on a particular node and owns the note set identified by that node.
     */
    public function testTheSetProbeIsANodeReplicaThatClaimsItsNodesSet(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_RT_SET];
        $this->assertSame(RtSetProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(RtSetProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertTrue(is_subclass_of(RtSetProbeAgentDaemon::class, AbstractAgentDaemon::class));
        $this->assertSame(HilosAgentType::HILOS_PROBE_RT_SET, RtSetProbeAgent::AGENT_TYPE);

        // A replica on every node, as the database probe is: scenario 20 names the node that
        // writes its set and the node refused it, and both have to be particular nodes.
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertArrayNotHasKey(AgentRegistryKey::PLACEMENT, $entry);
        $daemon = new RtSetProbeAgentDaemon();
        $this->assertSame([], $daemon->requiredCapabilities());
        $this->assertFalse($daemon->requiresMonopolisticProcess());

        // The claim the scenario stands on: the probe notes, by the set of this node, with every
        // operation - and the set is cut by the node a note belongs to.
        $this->assertSame([HilosProbeNote::RT_COLLECTION => TruthSourceOperation::BY_KIND], RtSetProbeAgent::OWNS_RT_SET);
        $this->assertSame(HilosProbeNote::nodeId, HilosProbeNote::SET_VIA);
        // Off a cluster there is no node and so no set; the start gate keeps a probe from ever
        // getting that far, and the key stays empty all the same.
        $this->assertSame('', (new RtSetProbeAgent())->ownedRtSetKey(HilosProbeNote::RT_COLLECTION));
    }

    /**
     * Every node can originate the harness's send command.
     */
    public function testTheSenderRunsOnEveryNodeAndOwnsTheSendCommand(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_SENDER];
        $this->assertSame(SenderProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(SenderProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertSame(HilosAgentType::HILOS_PROBE_SENDER, SenderProbeAgent::AGENT_TYPE);
        $this->assertSame(AgentScope::NODE, AgentRegistry::scope($entry));
        $this->assertFalse(AgentRegistry::requiresIndex($entry));
        $this->assertArrayNotHasKey(AgentRegistryKey::PLACEMENT, $entry);
        $this->assertContains(CliCommands::CLUSTER_TEST_SIGNAL_SEND, SenderProbeAgent::AGENT_COMMANDS);

        $daemon = new SenderProbeAgentDaemon();
        $this->assertSame([], $daemon->requiredCapabilities());
        $this->assertFalse($daemon->requiresMonopolisticProcess());
    }

    /**
     * The ping targets a particular addressee instance on the data plane.
     */
    public function testTheAddresseeIsPlacedOnTheDataPlaneAndReceivesPingsByIndex(): void
    {
        $entry = ClusterProbe::AGENTS[HilosAgentType::HILOS_PROBE_ADDRESSEE];
        $this->assertSame(AddresseeProbeAgent::class, AgentRegistry::workerClass($entry));
        $this->assertSame(AddresseeProbeAgentDaemon::class, AgentRegistry::daemonClass($entry));
        $this->assertSame('hilos_probe_addressee', AddresseeProbeAgent::AGENT_TYPE);
        $this->assertTrue(AgentRegistry::requiresIndex($entry));
        $this->assertSame(AgentScope::CLUSTER, AgentRegistry::scope($entry));
        $this->assertSame(AgentPlacement::POLICY, AgentRegistry::placement($entry));

        $daemon = new AddresseeProbeAgentDaemon('1');
        $this->assertSame([ClusterProbe::CAPABILITY_WORKER], $daemon->requiredCapabilities());
        $exclusive = new AddresseeProbeAgentDaemon('62');
        $this->assertSame(
            [ClusterProbe::CAPABILITY_WORKER, 'scenario62'],
            $exclusive->fixedRequiredCapabilities(),
        );
        $this->assertSame($exclusive->fixedRequiredCapabilities(), $exclusive->requiredCapabilities());
        $this->assertSame('hilos_probe_ping', HilosSignalConstants::HILOS_PROBE_PING);
        $this->assertSame(
            ProbePingSignalData::index,
            AddresseeProbeAgent::AGENT_SIGNALS[HilosSignalConstants::HILOS_PROBE_PING][AgentSignalConfigKey::INDEX_FIELD],
        );
    }

    public function testTheRuntimeKeysAreTheOnesTheHarnessReads(): void
    {
        $this->assertSame('hilosProbeFleetStatuses', HilosProbeFleetStatus::RT_COLLECTION);
        $this->assertSame('hilosProbeNotes', HilosProbeNote::RT_COLLECTION);
    }

    public function testEveryProbeIsRecognizedByItsWorkerClass(): void
    {
        foreach (ClusterProbe::AGENTS as $agentType => $entry) {
            $this->assertTrue(ClusterProbe::isProbe(AgentRegistry::workerClass($entry)), "{$agentType} is a probe");
        }

        $this->assertFalse(ClusterProbe::isProbe(self::class));
        $this->assertFalse(ClusterProbe::isProbe(null));
    }
}
