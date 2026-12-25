<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Admission;

use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\Admission\NodeAdmissionMesh;
use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * What the leader 'a' answers when it is asked to admit node 'b'.
 *
 * The transport is a fake here: the test says which links, sessions and refusals it has. The registry is
 * a real one, and a run of the node is a start it named in a handshake with the leader.
 */
final class NodeAdmissionControlTest extends TestCase
{
    /** @var array<string, string|false> Process values displaced by this test */
    private array $previousSettings = [];

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private AdmissionTestLeadership $leadership;

    private AdmissionTestMesh $mesh;

    private NodeAdmissionControl $control;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$env = new EnvAccessor();
        foreach ([
            EnvConstants::CLUSTER_ENABLED->name => 'true',
            EnvConstants::CLUSTER_NODE_ID->name => 'a',
            EnvConstants::CLUSTER_NODE_NAME->name => 'Node a',
            EnvConstants::CLUSTER_NODE_ROLE->name => NodeRole::Master->value,
            EnvConstants::CLUSTER_NODE_CAPABILITIES->name => '',
            EnvConstants::CLUSTER_PEER_ADVERTISE->name => '',
            EnvConstants::CLUSTER_PEER_HOST->name => '127.0.0.1',
            EnvConstants::CLUSTER_PEER_PORT->name => '0',
        ] as $key => $value) {
            $this->previousSettings[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        Hilos::$cluster = new ClusterContext();
        $this->leadership = new AdmissionTestLeadership();
        Hilos::$cluster->registerLeadership($this->leadership);
        Hilos::$cluster->registerLocalStart('run-a');
        $this->mesh = new AdmissionTestMesh();
        $this->control = new NodeAdmissionControl('a', $this->mesh);
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        foreach ($this->previousSettings as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    /**
     * @param bool $leads Whether the asked node leads the cluster
     * @param NodeAdmissionRefusal $refusal Why it accepts nobody
     */
    #[TestWith([false, NodeAdmissionRefusal::NotLeader], 'a follower')]
    #[TestWith([true, NodeAdmissionRefusal::NoQuorum], 'a leader that sees no quorum')]
    public function testOnlyALeaderThatSeesAQuorumAccepts(bool $leads, NodeAdmissionRefusal $refusal): void
    {
        $this->comesIn('run-1');
        $this->mesh->refusals['b'] = 'A refusal of an earlier handshake';
        $this->leadership->leads = $leads;
        $this->leadership->quorum = false;

        self::assertEquals(
            new NodeAdmissionOutcome('b', NodeAdmissionResult::Refused, $refusal, null, null, null, null, false, null),
            $this->control->admit('b'),
        );

        $this->leadership->leads = true;
        $this->leadership->quorum = true;
        self::assertSame(NodeAdmissionResult::Admitted, $this->control->admit('b')->result, 'The refusal accepted nothing');
    }

    public function testANameNothingWasHeardOfIsUnknown(): void
    {
        self::assertEquals($this->refused(NodeAdmissionRefusal::UnknownNode, known: false), $this->control->admit('b'));
    }

    public function testANodeWithNoWorkingLinkIsOffline(): void
    {
        $this->registry()->mergeMembership($this->identity(), 1.0);
        self::assertEquals($this->refused(NodeAdmissionRefusal::NodeOffline), $this->control->admit('b'), 'Known from gossip alone');

        $this->comesIn('run-1');
        $this->mesh->routes = [];
        self::assertEquals($this->refused(NodeAdmissionRefusal::NodeOffline), $this->control->admit('b'), 'Its session waits without a link');

        $this->mesh->routes = ['b'];
        $this->registry()->markOffline('b', 2.0);
        self::assertEquals($this->refused(NodeAdmissionRefusal::NodeOffline), $this->control->admit('b'), 'It announced its leave');
    }

    public function testTheReasonOfARefusedHandshakeIsTold(): void
    {
        $this->mesh->refusals['b'] = 'The two nodes do not read one database';
        $refused = $this->refused(NodeAdmissionRefusal::HandshakeRefused, 'The two nodes do not read one database', known: false);
        self::assertEquals($refused, $this->control->admit('b'), 'The leader never met the node');

        $this->registry()->mergeMembership($this->identity(), 1.0);
        self::assertEquals(
            $this->refused(NodeAdmissionRefusal::HandshakeRefused, 'The two nodes do not read one database'),
            $this->control->admit('b'),
            'A neighbor told of the node',
        );

        $this->comesIn('run-1');
        self::assertNull($this->control->admit('b')->refusal, 'The node works, whoever was refused under its name');
    }

    public function testAHandshakeUnderWayIsPendingUntilItGivesAWorkingLink(): void
    {
        $this->mesh->handshakes = ['b'];
        $this->mesh->refusals['b'] = 'A refusal of an earlier handshake';
        $this->mesh->voters = ['b'];
        self::assertEquals(
            new NodeAdmissionOutcome('b', NodeAdmissionResult::Pending, null, null, null, null, null, true, null),
            $this->control->admit('b'),
        );

        $this->registry()->mergeMembership($this->identity(), 1.0);
        self::assertEquals(
            new NodeAdmissionOutcome('b', NodeAdmissionResult::Pending, null, null, 'Node b', NodeRole::Slave, null, true, null),
            $this->control->admit('b'),
        );

        $this->comesIn('run-1');
        self::assertSame(NodeAdmissionResult::Admitted, $this->control->admit('b')->result, 'A second link on its way holds nothing back');
    }

    public function testARunIsAcceptedOnceAndTheNextRunRejoins(): void
    {
        $this->comesIn('run-1');

        self::assertEquals($this->accepted(NodeAdmissionResult::Admitted, 'run-1'), $this->control->admit('b'));
        self::assertEquals($this->accepted(NodeAdmissionResult::AlreadyAdmitted, 'run-1'), $this->control->admit('b'));

        $this->registry()->markOffline('b', 2.0);
        $this->comesIn('run-1');
        self::assertEquals($this->accepted(NodeAdmissionResult::AlreadyAdmitted, 'run-1'), $this->control->admit('b'), 'The same run is back');

        $this->comesIn('run-2');
        self::assertEquals($this->accepted(NodeAdmissionResult::Rejoined, 'run-2'), $this->control->admit('b'));
        self::assertEquals($this->accepted(NodeAdmissionResult::AlreadyAdmitted, 'run-2'), $this->control->admit('b'));
    }

    public function testANodeTheStartupConfigurationKnowsIsInWithItsFirstRunAndRejoinsWithTheNext(): void
    {
        $this->mesh->startupKnown = ['b'];
        $this->mesh->voters = ['b'];
        $this->comesIn('run-1');
        self::assertEquals($this->accepted(NodeAdmissionResult::AlreadyAdmitted, 'run-1', hasVote: true), $this->control->admit('b'));

        $this->comesIn('run-2');
        self::assertEquals($this->accepted(NodeAdmissionResult::Rejoined, 'run-2', hasVote: true), $this->control->admit('b'));
    }

    /** The leader saw both runs and was asked about neither: the later one is no first run of the node. */
    public function testANodeThatRestartedBeforeItsFirstAdmissionRejoins(): void
    {
        $this->mesh->startupKnown = ['b'];
        $this->comesIn('run-1');
        $this->comesIn('run-2');

        self::assertEquals($this->accepted(NodeAdmissionResult::Rejoined, 'run-2'), $this->control->admit('b'));
    }

    public function testTheLeaderItselfNeedsNoLinkToBeIn(): void
    {
        $this->mesh->startupKnown = ['a'];
        $this->mesh->voters = ['a'];

        self::assertEquals(
            new NodeAdmissionOutcome(
                'a', NodeAdmissionResult::AlreadyAdmitted, null, null, 'Node a', NodeRole::Master, 'run-a', true,
                NodeWorkReadiness::NoDeclaredCapacity,
            ),
            $this->control->admit('a'),
        );
    }

    /**
     * @param ?NodePlacementMode $mode Mode the node states on its session, null while it states none
     * @param list<string> $capabilities Tags the node declares
     * @param NodeWorkReadiness $readiness What the leader says of placed work on it
     */
    #[TestWith([null, ['slots=2'], NodeWorkReadiness::WaitingPlacementMode], 'no word of the node yet')]
    #[TestWith([NodePlacementMode::Blocked, ['slots=2'], NodeWorkReadiness::PlacementBlocked], 'blocked')]
    #[TestWith([NodePlacementMode::Open, ['gpu'], NodeWorkReadiness::NoDeclaredCapacity], 'open with no capacity')]
    #[TestWith([NodePlacementMode::Open, ['cpu=8', 'slots=0'], NodeWorkReadiness::NoDeclaredCapacity], 'open with no slot')]
    #[TestWith([NodePlacementMode::Open, ['slots=1'], NodeWorkReadiness::Ready], 'open with one slot')]
    public function testAnAcceptedNodeIsToldReadyForWorkOrWhatItLacks(
        ?NodePlacementMode $mode, array $capabilities, NodeWorkReadiness $readiness,
    ): void {
        $this->comesIn('run-1', $capabilities);
        if ($mode !== null) {
            $this->registry()->notePlacementMode('b', $mode, 0, 1.0);
        }

        self::assertEquals($this->accepted(NodeAdmissionResult::Admitted, 'run-1', readiness: $readiness), $this->control->admit('b'));
    }

    public function testAnAnswerMatchesTheRunItAcceptedAndNoOther(): void
    {
        $accepted = $this->accepted(NodeAdmissionResult::Rejoined, 'run-2');
        self::assertTrue($accepted->isAccepted());
        self::assertTrue($accepted->matchesAccepted('b', 'run-2'));
        self::assertFalse($accepted->matchesAccepted('b', 'run-1'), 'A late answer about another run');
        self::assertFalse($accepted->matchesAccepted('c', 'run-2'), 'An answer about another node');
        self::assertFalse($this->accepted(NodeAdmissionResult::Admitted, '')->matchesAccepted('b', ''), 'No run is no run to wait for');

        foreach ([NodeAdmissionResult::Admitted, NodeAdmissionResult::AlreadyAdmitted] as $result) {
            self::assertTrue($this->accepted($result, 'run-2')->isAccepted());
        }
        foreach ([NodeAdmissionResult::Pending, NodeAdmissionResult::Refused] as $result) {
            self::assertFalse($this->accepted($result, 'run-2')->isAccepted());
            self::assertFalse($this->accepted($result, 'run-2')->matchesAccepted('b', 'run-2'));
        }
    }

    /**
     * The leader completes a handshake with node 'b' over a link that works.
     *
     * @param string $start Run of the node
     * @param list<string> $capabilities Tags the node declares
     */
    private function comesIn(string $start, array $capabilities = []): void
    {
        $this->registry()->recordPeer($this->identity($capabilities), 1.0, $start);
        $this->mesh->routes = ['b'];
    }

    /**
     * @param list<string> $capabilities Tags the node declares
     * @return NodeIdentity Node 'b' as it names itself
     */
    private function identity(array $capabilities = []): NodeIdentity
    {
        return NodeIdentity::of('b', 'Node b', NodeRole::Slave, $capabilities);
    }

    /**
     * @param NodeAdmissionResult $result How the leader accepted node 'b'
     * @param string $start Run it accepted
     * @param bool $hasVote Whether the master set names the node
     * @param NodeWorkReadiness $readiness What the leader says of placed work on the node
     * @return NodeAdmissionOutcome The whole answer
     */
    private function accepted(
        NodeAdmissionResult $result, string $start, bool $hasVote = false, NodeWorkReadiness $readiness = NodeWorkReadiness::WaitingPlacementMode,
    ): NodeAdmissionOutcome {
        return new NodeAdmissionOutcome('b', $result, null, null, 'Node b', NodeRole::Slave, $start, $hasVote, $readiness);
    }

    /**
     * @param NodeAdmissionRefusal $refusal Why node 'b' is refused
     * @param ?string $detail Reason of its refused handshake
     * @param bool $known Whether the registry holds a record of the node
     * @return NodeAdmissionOutcome The whole answer
     */
    private function refused(NodeAdmissionRefusal $refusal, ?string $detail = null, bool $known = true): NodeAdmissionOutcome
    {
        return new NodeAdmissionOutcome(
            'b', NodeAdmissionResult::Refused, $refusal, $detail, $known ? 'Node b' : null, $known ? NodeRole::Slave : null, null, false, null,
        );
    }

    private function registry(): ClusterRegistry
    {
        return Hilos::$cluster->registry();
    }
}

/** Leadership a test hands out and takes away. */
final class AdmissionTestLeadership implements Leadership
{
    public bool $leads = true;

    public bool $quorum = true;

    public function amLeader(): bool
    {
        return $this->leads;
    }

    public function leaderId(): ?string
    {
        return $this->leads ? 'a' : null;
    }

    public function leaderWebSocketOpen(): bool
    {
        return false;
    }

    public function hasQuorum(): bool
    {
        return $this->quorum;
    }
}

/** Transport whose links, handshakes and configuration are lists of node ids the test fills in. */
final class AdmissionTestMesh implements NodeAdmissionMesh
{
    /** @var list<string> Nodes a working link reaches */
    public array $routes = [];

    /** @var list<string> Nodes with a handshake under way */
    public array $handshakes = [];

    /** @var array<string, string> Reason of the last refused handshake, keyed by node id */
    public array $refusals = [];

    /** @var list<string> Nodes the startup configuration knows */
    public array $startupKnown = [];

    /** @var list<string> Nodes the master set names */
    public array $voters = [];

    public function hasActiveRoute(string $nodeId): bool
    {
        return in_array($nodeId, $this->routes, true);
    }

    public function hasHandshakeInProgress(string $nodeId): bool
    {
        return in_array($nodeId, $this->handshakes, true);
    }

    public function lastHandshakeRefusal(string $nodeId): ?string
    {
        return $this->refusals[$nodeId] ?? null;
    }

    public function isStartupKnownNode(string $nodeId): bool
    {
        return in_array($nodeId, $this->startupKnown, true);
    }

    public function isVoter(string $nodeId): bool
    {
        return in_array($nodeId, $this->voters, true);
    }
}
