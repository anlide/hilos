<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster;

use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Hilos\Cluster\Admission\NodeAdmissionControl;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Exception\NodePlacementModeUnreadableException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\ConnectionPolicy;
use Hilos\Cluster\Peer\FullMeshConnectionPolicy;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerDial;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipBrowserEntrance;
use Hilos\Cluster\Peer\Topic\MembershipPlacement;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeStore;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\Tls\ClusterCertificateIssuer;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonContext;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\Module\PeerModule;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Server\ServerInterface;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Unit tests that a project's cluster policies reach the places that decide (HIL-724).
 *
 * The two policy seams were reachable only from a constructor argument no production caller
 * filled, so a project could not swap either one. These cases follow both the whole way: the
 * daemon asks the project at boot and hands the answer to the facade, the peer transport takes
 * it from there, and the policy is the one actually consulted where a dial target and a hosting
 * node are chosen.
 *
 * The same module reads the placement mode the node was left with before it builds the server
 * (HIL-2777), so the cases about that read stand here too, and the ones about the commands the
 * started server registers: the one that changes the mode and the one that admits nodes.
 */
final class ClusterPolicySeamTest extends TestCase
{
    private const string FILE_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var ?EnvAccessor Previous env accessor to restore after the test */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Previous cluster context to restore after the test */
    private ?ClusterContext $previousCluster = null;

    /** @var ?RtContext Previous runtime overlay to restore after the test */
    private ?RtContext $previousRt = null;

    /** @var list<string> TLS files of the node, issued for each test and removed after it */
    private array $tlsFiles = [];

    /** Daemon log directory of the node, where its placement mode is kept */
    private string $logDirectory = '';

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;

        // boot() carries a tail this seam has no part in: with a runtime overlay present it
        // registers daemon truth sources and reads the protected-mode freeze off disk. Pinning
        // both the overlay and the backup flag keeps these cases about the policies alone,
        // whatever a neighbouring test left behind.
        Hilos::$rt = null;

        Hilos::$env = new EnvAccessor();
        putenv('BACKUP_ENABLED=false');
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=slave');
        putenv('CLUSTER_MASTER_SET=node-a');
        putenv('CLUSTER_PEER_HOST=127.0.0.1');
        putenv('CLUSTER_PEER_PORT=0');
        putenv('CLUSTER_SEEDS=');
        putenv('CLUSTER_FAILOVER_GRACE_MS=8000');
        putenv('CLUSTER_SLAVE_WORK_GRACE_MS=4000');

        // The module checks the node's TLS files before it builds the server (HIL-1034), so the
        // node gets real ones, issued the way an operator would.
        $authorityPem = ClusterCertificateIssuer::issueAuthority();
        putenv('CLUSTER_TLS_CERT_FILE=' . $this->writeTlsFile(ClusterCertificateIssuer::issueNode('node-a', $authorityPem)));
        putenv('CLUSTER_TLS_CA_FILE=' . $this->writeTlsFile(ClusterCertificateIssuer::trustOf($authorityPem)));

        // The module reads the placement mode kept beside the daemon log (HIL-2777).
        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'hilos-policy-seam-logs');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);
        putenv('DAEMON_LOG_FILE=' . $this->logDirectory . '/daemon.log');

        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        // Every manager built here installed itself as the global signal router.
        Hilos::$sr = null;
        foreach ([
            'BACKUP_ENABLED',
            'SOCKET_READ_BUFFER_SIZE',
            'CLUSTER_ENABLED',
            'CLUSTER_NODE_ID',
            'CLUSTER_NODE_NAME',
            'CLUSTER_NODE_ROLE',
            'CLUSTER_MASTER_SET',
            'CLUSTER_PEER_HOST',
            'CLUSTER_PEER_PORT',
            'CLUSTER_SEEDS',
            'CLUSTER_FAILOVER_GRACE_MS',
            'CLUSTER_SLAVE_WORK_GRACE_MS',
            'CLUSTER_TLS_CERT_FILE',
            'CLUSTER_TLS_CA_FILE',
            'DAEMON_LOG_FILE',
        ] as $key) {
            putenv($key);
        }

        Logger::resetLogFile();
        foreach ((array)glob($this->logDirectory . '/*') as $leftover) {
            unlink((string)$leftover);
        }
        rmdir($this->logDirectory);

        foreach ($this->tlsFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testBootCarriesThePoliciesTheProjectDeclaredToTheFacade(): void
    {
        $placementPolicy = new SpyPlacementPolicy(null);
        $connectionPolicy = new SpyConnectionPolicy(false);

        new PolicySeamTestManager($placementPolicy, $connectionPolicy)->boot($this->context());

        $this->assertSame($placementPolicy, Hilos::$cluster->placementPolicy());
        $this->assertSame($connectionPolicy, Hilos::$cluster->connectionPolicy());
    }

    public function testBootLeavesTheFrameworkDefaultsWhenTheProjectDeclaresNothing(): void
    {
        new PolicySeamTestManager()->boot($this->context());

        $this->assertInstanceOf(BestFitPlacementPolicy::class, Hilos::$cluster->placementPolicy());
        $this->assertInstanceOf(FullMeshConnectionPolicy::class, Hilos::$cluster->connectionPolicy());
    }

    public function testAConnectionPolicyRefusingAPeerLeavesItUndialed(): void
    {
        $policy = new SpyConnectionPolicy(false);
        $server = $this->peerServerBuiltWith(connectionPolicy: $policy);
        $this->learnPeer('node-b');

        new ReflectionMethod($server, 'reconcilePeerDials')->invoke($server);

        $this->assertSame(['node-b'], $policy->weighed, 'the policy is the one asked about the peer');
        $this->assertSame([], $this->peerDials($server), 'a peer the policy refused gets no dial');
    }

    public function testAConnectionPolicyAcceptingAPeerOpensTheDial(): void
    {
        $policy = new SpyConnectionPolicy(true);
        $server = $this->peerServerBuiltWith(connectionPolicy: $policy);
        $this->learnPeer('node-b');

        new ReflectionMethod($server, 'reconcilePeerDials')->invoke($server);

        $this->assertSame(['node-b'], $policy->weighed);
        $this->assertArrayHasKey('node-b', $this->peerDials($server), 'an accepted peer gets its dial');
    }

    public function testThePlacementPolicyIsTheOneAskedWhichNodeHostsAnAgent(): void
    {
        $policy = new SpyPlacementPolicy(null);
        $server = $this->peerServerBuiltWith(placementPolicy: $policy);
        Hilos::$cluster->registerPlacementExecutor(new FakeSeamPlacementExecutor());

        new ReflectionMethod($server, 'onStart')->invoke($server);
        $placement = Hilos::$cluster->placement();

        $this->assertNotNull($placement, 'the transport builds the coordinator once an executor is registered');
        $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $placement->onBecameLeader($now);
        $placement->tick($now);
        $this->assertNull($placement->placeAgentOnBestNode('render', null));
        $this->assertSame(1, $policy->asked, 'the project policy is what ranked the candidate nodes');
    }

    public function testAStartedPeerServerCarriesTheCommandOfPlacementModes(): void
    {
        $server = $this->peerServerBuiltWith();
        $this->assertNull(Hilos::$cluster->placementModeControl());

        new ReflectionMethod($server, 'onStart')->invoke($server);

        $this->assertInstanceOf(NodePlacementModeControl::class, Hilos::$cluster->placementModeControl());
    }

    public function testAStartedPeerServerCarriesTheCommandThatAdmitsNodesAndTheStartOfThisOne(): void
    {
        $server = $this->peerServerBuiltWith();
        $this->assertNull(Hilos::$cluster->nodeAdmissionControl());
        $this->assertNull(Hilos::$cluster->registry()->node('node-a')?->start);

        new ReflectionMethod($server, 'onStart')->invoke($server);

        $this->assertInstanceOf(NodeAdmissionControl::class, Hilos::$cluster->nodeAdmissionControl());
        $this->assertSame($server->localStart(), Hilos::$cluster->registry()->node('node-a')?->start);
    }

    public function testAStartedMasterCarriesTheCommandThatChangesTheVoterSetAndAWorkerNodeDoesNot(): void
    {
        $worker = $this->peerServerBuiltWith();
        new ReflectionMethod($worker, 'onStart')->invoke($worker);
        $this->assertNull(Hilos::$cluster->voterSetControl());

        putenv('CLUSTER_NODE_ROLE=master');
        Hilos::$cluster = new ClusterContext();
        $master = $this->peerServerBuiltWith();
        $this->assertNull(Hilos::$cluster->voterSetControl());
        new ReflectionMethod($master, 'onStart')->invoke($master);
        $this->assertInstanceOf(VoterSetControl::class, Hilos::$cluster->voterSetControl());
    }

    public function testANodeLeftBlockedComesUpBlockedAndSaysSo(): void
    {
        $this->leavePlacementMode('{"version":1,"mode":"blocked","revision":3}');

        $this->peerServerBuiltWith();

        $state = Hilos::$cluster->localPlacementMode();
        $this->assertSame(NodePlacementMode::Blocked, $state->mode);
        $this->assertSame(3, $state->revision);
        $this->assertStringContainsString('WARNING: Placement mode: this node came up blocked, revision 3', $this->writtenLog());
    }

    public function testTheFirstMembershipPictureStatesTheModeTheNodeWasLeftWith(): void
    {
        $this->leavePlacementMode('{"version":1,"mode":"blocked","revision":3}');

        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->peerServerBuiltWith());

        $snapshot = $topic->publisher->snapshot();
        $this->assertSame(1, $snapshot->version);
        $this->assertEquals(new MembershipPlacement(NodePlacementMode::Blocked, 3), $snapshot->picture->placement);
    }

    public function testTheFirstMembershipPictureStatesTheBrowserEntranceNamedByThen(): void
    {
        Hilos::$cluster->noteBrowserEntrance(BrowserEntranceState::Starting);

        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($this->peerServerBuiltWith());

        $snapshot = $topic->publisher->snapshot();
        $this->assertSame(1, $snapshot->version);
        $this->assertEquals(new MembershipBrowserEntrance(BrowserEntranceState::Starting), $snapshot->picture->browserEntrance);
    }

    public function testANodeLeftOpenKeepsItsRevisionAndWritesNoLine(): void
    {
        $this->leavePlacementMode('{"version":1,"mode":"open","revision":4}');

        $this->peerServerBuiltWith();

        $state = Hilos::$cluster->localPlacementMode();
        $this->assertSame(NodePlacementMode::Open, $state->mode);
        $this->assertSame(4, $state->revision);
        $this->assertStringNotContainsString('Placement mode', $this->writtenLog());
    }

    public function testANodeWhoseModeWasNeverChangedComesUpOpenAtRevisionZero(): void
    {
        $this->peerServerBuiltWith();

        $state = Hilos::$cluster->localPlacementMode();
        $this->assertSame(NodePlacementMode::Open, $state->mode);
        $this->assertSame(0, $state->revision);
    }

    public function testAPlacementModeThatCannotBeUnderstoodRefusesTheStartBeforeThePeerServerIsBuilt(): void
    {
        $this->leavePlacementMode('');
        $daemon = new PolicySeamTestManager();

        try {
            new PeerModule(static fn (): PeerMarkers => PeerTestMarkers::shared())->register($daemon, $this->context());
            $this->fail('A placement mode that cannot be understood must refuse the start');
        } catch (NodePlacementModeUnreadableException) {
            $this->assertNull($daemon->captured, 'no peer server is built on a refused start');
        }
    }

    public function testTheMasterRepublishesItsWholeSnapshotBeforeReadingMarkersOrRegistering(): void
    {
        putenv('CLUSTER_NODE_ROLE=master');
        $vote = new VoterPair('node-a', self::FILE_ID);
        $saved = new VoterSetState(self::FILE_ID, 4, $vote, new VoterSetRecord(0, 1, [$vote], null));
        $path = $this->logDirectory . '/' . VoterSetStore::FILE_NAME;
        file_put_contents($path, json_encode($saved->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $daemon = new PolicySeamTestManager();
        $module = new PeerModule(function () use ($daemon, $path, $saved): PeerMarkers {
            self::assertNull($daemon->captured);
            self::assertSame(json_encode($saved->toArray(), JSON_THROW_ON_ERROR), file_get_contents($path));
            return PeerTestMarkers::shared();
        });

        $module->register($daemon, $this->context());

        self::assertInstanceOf(PeerServer::class, $daemon->captured);
        $local = new ReflectionProperty(PeerServer::class, 'localVoterSet')->getValue($daemon->captured);
        self::assertSame(self::FILE_ID, $local->fileId);
        self::assertSame($saved->toArray(), $local->state()->toArray());
        self::assertSame([
            'fileId' => self::FILE_ID,
            'initialVoters' => ['node-a'],
            'state' => 'active',
            'initialPairs' => [$vote->toArray()],
            'record' => null,
            'quorumSize' => 1,
        ], $daemon->captured->localVoting()?->toArray());
    }

    public function testTheMasterRefusesBootWhenDirectorySyncFailsAfterReplacingTheSnapshot(): void
    {
        putenv('CLUSTER_NODE_ROLE=master');
        $pair = new VoterPair('node-a', self::FILE_ID);
        $saved = new VoterSetState(self::FILE_ID, 0, null, new VoterSetRecord(0, 1, [$pair], null));
        $path = $this->logDirectory . '/' . VoterSetStore::FILE_NAME;
        file_put_contents($path, json_encode($saved->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $daemon = new PolicySeamTestManager();
        $module = new PeerModule(
            static fn (): never => self::fail('Markers must wait for confirmed recovery'),
            fn (): LocalVoterSet => LocalVoterSet::restore(
                fn (string $operation, string $target, Closure $perform): mixed =>
                    $operation === 'sync' && $target === $this->logDirectory ? false : $perform(),
            ),
        );

        try {
            $module->register($daemon, $this->context());
            self::fail('Directory synchronization must succeed before registration');
        } catch (FileWriteException) {
            self::assertNull($daemon->captured);
            self::assertSame(json_encode($saved->toArray(), JSON_THROW_ON_ERROR), file_get_contents($path));
        }
    }

    public function testAnAbsentSnapshotLeavesOnlyTheMasterFileIdentityInMemory(): void
    {
        putenv('CLUSTER_NODE_ROLE=master');
        $server = $this->peerServerBuiltWith();

        $local = new ReflectionProperty(PeerServer::class, 'localVoterSet')->getValue($server);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $local->fileId);
        self::assertNull($local->state());
        self::assertFileDoesNotExist($this->logDirectory . '/' . VoterSetStore::FILE_NAME);
        self::assertSame([
            'fileId' => $local->fileId,
            'initialVoters' => ['node-a'],
            'state' => 'empty',
            'initialPairs' => null,
            'record' => null,
            'quorumSize' => null,
        ], $server->localVoting()?->toArray());
    }

    public function testAnEntropyRefusalOnEmptyDiskPreventsMasterRegistration(): void
    {
        putenv('CLUSTER_NODE_ROLE=master');
        $daemon = new PolicySeamTestManager();
        $refusal = new RandomException('No entropy for the local voter identity');
        $module = new PeerModule(
            static fn (): never => self::fail('Markers must wait for the local voter identity'),
            static fn (): LocalVoterSet => LocalVoterSet::restore(mintFileId: static fn (): never => throw $refusal),
        );

        try {
            $module->register($daemon, $this->context());
            self::fail('Boot must propagate the entropy refusal');
        } catch (RandomException $actual) {
            self::assertSame($refusal, $actual);
            self::assertNull($daemon->captured);
            self::assertFileDoesNotExist($this->logDirectory . '/' . VoterSetStore::FILE_NAME);
        }
    }

    public function testAnUnreadableSnapshotRefusesOnlyMasterBoot(): void
    {
        $path = $this->logDirectory . '/' . VoterSetStore::FILE_NAME;
        file_put_contents($path, '{');
        $slave = $this->peerServerBuiltWith();
        self::assertNull(new ReflectionProperty(PeerServer::class, 'localVoterSet')->getValue($slave));
        self::assertSame('{', file_get_contents($path));

        putenv('CLUSTER_NODE_ROLE=master');
        Hilos::$cluster = new ClusterContext();
        $daemon = new PolicySeamTestManager();
        try {
            new PeerModule(static fn (): never => self::fail('Markers must wait for a readable snapshot'))->register($daemon, $this->context());
            self::fail('A damaged snapshot must refuse master boot');
        } catch (FileReadException) {
            self::assertNull($daemon->captured);
        }

        putenv('CLUSTER_ENABLED=false');
        Hilos::$cluster = new ClusterContext();
        self::assertFalse(new PeerModule()->isActive());
        self::assertSame('{', file_get_contents($path));
    }

    /**
     * Leaves a placement mode on the node's disk, and turns the daemon log on to read its lines back.
     *
     * @param string $contents What the state file holds
     */
    private function leavePlacementMode(string $contents): void
    {
        file_put_contents($this->logDirectory . '/' . NodePlacementModeStore::FILE_NAME, $contents);
        file_put_contents($this->logDirectory . '/daemon.log', '');
        Logger::setLogFile($this->logDirectory . '/daemon.log');
    }

    /**
     * @return string Everything the daemon log holds so far
     */
    private function writtenLog(): string
    {
        return (string)file_get_contents($this->logDirectory . '/daemon.log');
    }

    /**
     * Builds the peer server the way the daemon does: policies onto the facade first, exactly as
     * boot() puts them there, then the module that constructs the server against them.
     *
     * @param ?PlacementPolicy $placementPolicy Policy the project declares for placement, or null for the default
     * @param ?ConnectionPolicy $connectionPolicy Policy the project declares for dialing, or null for the default
     * @return PeerServer Server the module built, captured instead of registered
     */
    private function peerServerBuiltWith(
        ?PlacementPolicy $placementPolicy = null,
        ?ConnectionPolicy $connectionPolicy = null,
    ): PeerServer {
        if ($placementPolicy !== null) {
            Hilos::$cluster->registerPlacementPolicy($placementPolicy);
        }

        if ($connectionPolicy !== null) {
            Hilos::$cluster->registerConnectionPolicy($connectionPolicy);
        }

        $daemon = new PolicySeamTestManager();
        // The markers are handed in: the module would read them from a database this suite has not.
        new PeerModule(static fn (): PeerMarkers => PeerTestMarkers::shared())->register($daemon, $this->context());

        $server = $daemon->captured;
        $this->assertInstanceOf(PeerServer::class, $server);

        return $server;
    }

    /**
     * Writes one TLS file of the node for the duration of the test.
     *
     * @param string $pem PEM the issuer printed
     * @return string Path of the written file
     */
    private function writeTlsFile(string $pem): string
    {
        $file = tempnam(sys_get_temp_dir(), 'hilos-policy-seam-tls');
        $this->assertIsString($file);
        $this->tlsFiles[] = $file;
        $this->assertNotFalse(file_put_contents($file, $pem));

        return $file;
    }

    /**
     * Lets the local node learn a reachable peer, as a handshake would.
     *
     * @param string $nodeId Node id the peer announces itself under
     */
    private function learnPeer(string $nodeId): void
    {
        Hilos::$cluster->registry()->merge(
            NodeIdentity::of($nodeId, 'Node ' . $nodeId, NodeRole::Master, [], new PeerAddress('10.0.0.1', 1111)),
            true,
            microtime(true),
        );
    }

    /**
     * Reads the server's private dial-on-learn map.
     *
     * @param PeerServer $server Server under test
     * @return array<string, PeerDial> Dial-on-learn state keyed by node id
     */
    private function peerDials(PeerServer $server): array
    {
        return new ReflectionProperty($server, 'peerDials')->getValue($server);
    }

    /**
     * @return DaemonContext Path context for a daemon that binds nothing
     */
    private function context(): DaemonContext
    {
        return new DaemonContext(__DIR__, __DIR__);
    }
}

/**
 * Project daemon that declares the policies under test and keeps the servers it is handed.
 *
 * Overriding {@see DaemonManager::registerServer()} is what keeps this a unit test: the base
 * method wires the server into failure reporting and the command channel, and the point here is
 * only what the module constructed.
 */
final class PolicySeamTestManager extends DaemonManager
{
    /** @var ?ServerInterface Last server the daemon was handed, kept instead of registered */
    public ?ServerInterface $captured = null;

    /** @var ?PlacementPolicy Policy this project declares for placement, or null to keep the default */
    private ?PlacementPolicy $placementPolicy;

    /** @var ?ConnectionPolicy Policy this project declares for dialing, or null to keep the default */
    private ?ConnectionPolicy $connectionPolicy;

    /**
     * @param ?PlacementPolicy $placementPolicy Policy this project declares for placement, or null for none
     * @param ?ConnectionPolicy $connectionPolicy Policy this project declares for dialing, or null for none
     */
    public function __construct(?PlacementPolicy $placementPolicy = null, ?ConnectionPolicy $connectionPolicy = null)
    {
        parent::__construct();

        $this->placementPolicy = $placementPolicy;
        $this->connectionPolicy = $connectionPolicy;
    }

    public function registerServer(ServerInterface $server): void
    {
        $this->captured = $server;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new PolicySeamTestAgentManagerDaemon();
    }

    protected function createPlacementPolicy(): ?PlacementPolicy
    {
        return $this->placementPolicy;
    }

    protected function createConnectionPolicy(): ?ConnectionPolicy
    {
        return $this->connectionPolicy;
    }
}

/**
 * Agent manager that builds nothing: these cases never start an agent.
 */
final class PolicySeamTestAgentManagerDaemon extends AgentManagerDaemon
{
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}

/**
 * Connection policy that answers the same way about every peer and records who it was asked about.
 */
final class SpyConnectionPolicy implements ConnectionPolicy
{
    /** @var list<string> Node ids this policy was asked to weigh */
    public array $weighed = [];

    /** @var bool The answer this policy gives about every candidate */
    private bool $answer;

    /**
     * @param bool $answer The answer this policy gives about every candidate
     */
    public function __construct(bool $answer)
    {
        $this->answer = $answer;
    }

    public function shouldDial(NodeIdentity $local, ClusterNode $candidate): bool
    {
        $this->weighed[] = $candidate->nodeId;

        return $this->answer;
    }
}

/**
 * Placement policy that names a fixed node and counts how often it was consulted.
 */
final class SpyPlacementPolicy implements PlacementPolicy
{
    /** @var int How many times this policy was asked to rank candidates */
    public int $asked = 0;

    /** @var ?string Node id this policy names, or null when it fits nowhere */
    private ?string $nodeId;

    /**
     * @param ?string $nodeId Node id this policy names, or null when it fits nowhere
     */
    public function __construct(?string $nodeId)
    {
        $this->nodeId = $nodeId;
    }

    public function selectNode(array $requiredTags, ResourceProfile $cost, array $candidates): ?string
    {
        $this->asked++;

        return $this->nodeId;
    }
}

/**
 * Executor that reports an agent nothing constrains, so the choice is the policy's alone.
 */
final class FakeSeamPlacementExecutor implements PlacementExecutor
{
    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @return int Fixture placement result
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): int
    {
        return 1;
    }

    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     * @return ?int Worker id a placement lands on; this fake never waits for a worker
     */
    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return 1;
    }

    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        return null;
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?Closure $stopped Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $stopped?->__invoke();
    }
}
