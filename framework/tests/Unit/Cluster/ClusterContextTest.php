<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster;

use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Cluster\BrowserEntrance;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\PlacementCapabilityException;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\LocalNodeAnnouncer;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeLifecycleState;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\ConnectionPolicy;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\FullMeshConnectionPolicy;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\PeerSessionInspector;
use Hilos\Cluster\Placement\BestFitPlacementPolicy;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\PlacementCandidate;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\PendingLeadership;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\Exception\MissingEnvironmentVariableException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\AdminViewModeRuntime as StateAdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Unit\Cluster\Placement\ControlTestMesh;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the cluster facade context: mode gating and identity access (HIL-177), and the
 * inspect reply, why placed work does not run included (HIL-447).
 */
final class ClusterContextTest extends TestCase
{
    use MembershipLeadershipFixture;

    private ?EnvAccessor $previousEnv = null;

    /** @var array<string, string|false> Cluster variables before the test */
    private array $previousClusterEnv = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        foreach ([
            EnvConstants::CLUSTER_ENABLED,
            EnvConstants::CLUSTER_NODE_ID,
            EnvConstants::CLUSTER_NODE_NAME,
            EnvConstants::CLUSTER_NODE_ROLE,
            EnvConstants::CLUSTER_NODE_CAPABILITIES,
            EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS,
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
            EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES,
            EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES,
        ] as $key) {
            $this->previousClusterEnv[$key->name] = getenv($key->name);
        }
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        foreach ($this->previousClusterEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testDisabledByDefault(): void
    {
        $this->assertFalse(new ClusterContext()->isEnabled());
    }

    public function testEnabledWhenFlagSet(): void
    {
        putenv('CLUSTER_ENABLED=true');

        $this->assertTrue(new ClusterContext()->isEnabled());
    }

    public function testIdentityThrowsWhenDisabled(): void
    {
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $this->expectException(ClusterDisabledException::class);

        new ClusterContext()->identity();
    }

    public function testIdentityResolvedWhenEnabled(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $this->assertSame('node-a', new ClusterContext()->identity()->nodeId);
    }

    public function testLocalNodeIdUsesConfiguredStandaloneId(): void
    {
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $this->assertSame('node-a', new ClusterContext()->localNodeId());
    }

    public function testLocalNodeIdDefaultsToStandalone(): void
    {
        $this->assertSame('standalone', new ClusterContext()->localNodeId());
    }

    public function testLocalNodeIdIsThisNodesIdentity(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $this->assertSame('node-a', new ClusterContext()->localNodeId());
    }

    public function testLocalNodeNameUsesTheStandaloneEnvironment(): void
    {
        putenv('CLUSTER_NODE_NAME=  Standalone node  ');

        $this->assertSame('Standalone node', new ClusterContext()->localNodeName());
    }

    public function testLocalNodeNameUsesTheClusterIdentityUntilReload(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_NAME=Original name');
        $context = new ClusterContext();
        $context->registry();

        putenv('CLUSTER_NODE_NAME=Renamed node');
        $this->assertSame('Original name', $context->localNodeName());
        $this->assertTrue($context->reload());
        $this->assertSame('Renamed node', $context->localNodeName());
        $this->assertSame('Renamed node', $context->identity()->name);
        $this->assertSame('Renamed node', $context->registry()->snapshot()[0]->name);
        $this->assertSame(2, $context->registry()->version());
        $this->assertFalse($context->reload());
        $this->assertSame(2, $context->registry()->version());
    }

    /** @return iterable<string, array{EnvConstants, string}> Operator mistakes in ceiling settings */
    public static function invalidReloadCeilings(): iterable
    {
        yield 'non-numeric browser write ceiling' => [EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES, 'twenty'];
        yield 'JSON ceiling below the startup ratio' => [EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES, '1'];
    }

    /**
     * @param EnvConstants $key Ceiling edited on disk
     * @param string $value Invalid value in the candidate environment
     */
    #[DataProvider('invalidReloadCeilings')]
    public function testInvalidCeilingRefusesTheWholeClusterReload(EnvConstants $key, string $value): void
    {
        $this->withReloadFiles(function (string $envPath, string $examplePath, string $nodeConfig) use ($key, $value): void {
            $context = new ClusterContext();
            $identity = $context->identity();
            $registry = $context->registry();
            $nodes = $registry->snapshot();
            $version = $registry->version();
            $ceilings = Hilos::$env->nodeMemoryCeilings();
            $announcer = $this->createMock(LocalNodeAnnouncer::class);
            $announcer->expects($this->never())->method('announceLocalNode');
            $context->registerLocalAnnouncer($announcer);
            $observer = $this->createMock(MembershipObserver::class);
            $observer->expects($this->never())->method('onNodeJoined');
            $context->registerMembershipObserver($observer);

            $name = EnvConstants::CLUSTER_NODE_NAME;
            $capabilities = EnvConstants::CLUSTER_NODE_CAPABILITIES;
            $timeout = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
            file_put_contents($envPath, $nodeConfig . "{$name->name}=Renamed node\n{$timeout->name}=3000\n{$key->name}={$value}\n");
            file_put_contents($examplePath, "{$capabilities->name}=changed\n");

            try {
                $context->reload();
                self::fail('An invalid memory ceiling must refuse the reload');
            } catch (EnvInvalidValueException $error) {
                self::assertStringContainsString($key->name, $error->getMessage());
            }

            self::assertSame('Original name', Hilos::$env[$name]->string());
            self::assertSame('original', Hilos::$env[$capabilities]->string());
            self::assertSame(2_000, Hilos::$env[$timeout]->int());
            self::assertSame($ceilings, Hilos::$env->nodeMemoryCeilings());
            self::assertSame($identity, $context->identity());
            self::assertSame($registry, $context->registry());
            self::assertSame($nodes, $registry->snapshot());
            self::assertSame($version, $registry->version());
        });
    }

    /** @return iterable<string, array{bool, bool}> Reload entry point and misplaced file */
    public static function misplacedReloadFiles(): iterable
    {
        yield 'cluster reload, active env' => [true, false];
        yield 'cluster reload, example env' => [true, true];
        yield 'manager reload, active env' => [false, false];
        yield 'manager reload, example env' => [false, true];
    }

    /**
     * @param bool $clusterReload Whether to use the cluster command's entry point
     * @param bool $misplacedExample Whether the example path holds the directory
     */
    #[DataProvider('misplacedReloadFiles')]
    public function testReloadRefusesADirectoryInPlaceOfAnEnvironmentFile(bool $clusterReload, bool $misplacedExample): void
    {
        $this->withReloadFiles(function (string $envPath, string $examplePath, string $nodeConfig) use ($clusterReload, $misplacedExample): void {
            $context = new ClusterContext();
            $identity = $context->identity();
            $registry = $context->registry();
            $version = $registry->version();
            $ceilings = Hilos::$env->nodeMemoryCeilings();
            $announcer = $this->createMock(LocalNodeAnnouncer::class);
            $announcer->expects($this->never())->method('announceLocalNode');
            $context->registerLocalAnnouncer($announcer);

            $name = EnvConstants::CLUSTER_NODE_NAME;
            $capabilities = EnvConstants::CLUSTER_NODE_CAPABILITIES;
            $timeout = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
            $ceiling = EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES;
            $misplacedPath = $misplacedExample ? $examplePath : $envPath;
            $readablePath = $misplacedExample ? $envPath : $examplePath;
            file_put_contents(
                $readablePath,
                $nodeConfig . "{$name->name}=Renamed node\n{$capabilities->name}=changed\n{$timeout->name}=3000\n{$ceiling->name}=40\n",
            );
            $backupPath = $misplacedPath . '.original';
            rename($misplacedPath, $backupPath);

            try {
                mkdir($misplacedPath);
                try {
                    if ($clusterReload) {
                        $context->reload();
                    } else {
                        Hilos::$env->reload();
                    }
                    self::fail('A directory in place of an env file must refuse the reload');
                } catch (EnvException $error) {
                    self::assertStringContainsString('Cannot', $error->getMessage());
                    self::assertStringContainsString($misplacedPath, $error->getMessage());
                    self::assertStringNotContainsString('Renamed node', $error->getMessage());
                }

                self::assertSame('Original name', Hilos::$env[$name]->string());
                self::assertSame('original', Hilos::$env[$capabilities]->string());
                self::assertSame(2_000, Hilos::$env[$timeout]->int());
                self::assertSame(20, Hilos::$env[$ceiling]->int());
                self::assertSame($ceilings, Hilos::$env->nodeMemoryCeilings());
                self::assertSame($identity, $context->identity());
                self::assertSame($registry, $context->registry());
                self::assertSame($version, $registry->version());
            } finally {
                if (is_dir($misplacedPath)) {
                    rmdir($misplacedPath);
                }
                rename($backupPath, $misplacedPath);
            }
        });
    }

    public function testRepeatedClusterReloadReportsTheSameCeilingsAgainstStartup(): void
    {
        $this->withReloadFiles(function (string $envPath, string $examplePath, string $nodeConfig): void {
            $context = new ClusterContext();
            $context->registry();
            $startup = Hilos::$env->nodeMemoryCeilings();
            $browserLimit = EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES;
            $afterHoldLimit = EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES;
            $afterHold = $startup->requireCluster()->sessionAfterHoldMaxBytes + 1;
            file_put_contents($envPath, $nodeConfig . "CLUSTER_NODE_NAME=Renamed node\nHTTP_REQUEST_HEAD_TIMEOUT_MS=3000\n"
                . "{$afterHoldLimit->name}={$afterHold}\n{$browserLimit->name}=40\n");

            $first = $context->reloadWithResult();
            $second = $context->reloadWithResult();

            self::assertTrue($first->changed);
            self::assertFalse($second->changed);
            self::assertSame([$browserLimit->name, $afterHoldLimit->name], $first->restartRequiredKeys);
            self::assertSame($first->restartRequiredKeys, $second->restartRequiredKeys);
            self::assertSame('Renamed node', $context->identity()->name);
            self::assertSame(3_000, Hilos::$env[EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS]->int());
            self::assertSame(40, Hilos::$env[$browserLimit]->int());
            self::assertSame($startup, Hilos::$env->nodeMemoryCeilings());
        });
    }

    public function testClusterReloadDropsTheRestartHintOnReturnToTheEffectiveStartupNumber(): void
    {
        $this->withReloadFiles(function (string $envPath, string $examplePath, string $nodeConfig): void {
            $context = new ClusterContext();
            $context->registry();
            $key = EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES;

            file_put_contents($examplePath, "CLUSTER_NODE_CAPABILITIES=original\n{$key->name}=40\n");
            $changedCeiling = $context->reloadWithResult();
            self::assertFalse($changedCeiling->changed);
            self::assertSame([$key->name], $changedCeiling->restartRequiredKeys);

            file_put_contents($examplePath, "CLUSTER_NODE_CAPABILITIES=original\n{$key->name}=020\n");
            $restoredCeiling = $context->reloadWithResult();
            self::assertFalse($restoredCeiling->changed);
            self::assertSame([], $restoredCeiling->restartRequiredKeys);
            self::assertSame(20, Hilos::$env[$key]->int());
        });
    }

    /** @param callable(string, string, string): void $check Receives the paths and the fixed node settings */
    private function withReloadFiles(callable $check): void
    {
        $root = sys_get_temp_dir() . '/hilos-cluster-reload-' . uniqid();
        mkdir($root);
        $envPath = $root . '/.env';
        $examplePath = $root . '/.env.example';

        try {
            foreach (array_keys($this->previousClusterEnv) as $key) {
                putenv($key);
            }
            $nodeConfig = "CLUSTER_ENABLED=true\nCLUSTER_NODE_ID=node-a\nCLUSTER_NODE_ROLE=master\n";
            file_put_contents($envPath, $nodeConfig . "CLUSTER_NODE_NAME=Original name\nHTTP_REQUEST_HEAD_TIMEOUT_MS=2000\n");
            file_put_contents($examplePath, "CLUSTER_NODE_CAPABILITIES=original\nWEBSOCKET_WRITE_BUFFER_MAX_BYTES=20\n");
            Hilos::$env->init($root);
            Hilos::$env->prepareHttpRequestHeadTimeout();
            Hilos::$env->prepareNodeMemoryCeilings();
            $check($envPath, $examplePath, $nodeConfig);
        } finally {
            unlink($envPath);
            unlink($examplePath);
            rmdir($root);
        }
    }

    /** @return iterable<string, array{?string}> Invalid reload names */
    public static function invalidReloadNames(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'too long' => [str_repeat('🌍', 65)];
        yield 'control character' => ["Main\nnode"];
        yield 'Unicode line separator' => ["Main\u{2028}node"];
        yield 'Unicode paragraph separator' => ["Main\u{2029}node"];
    }

    /** @param ?string $name Invalid name, absent when null */
    #[DataProvider('invalidReloadNames')]
    public function testInvalidNameReloadKeepsThePreviousIdentityAndRegistry(?string $name): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_NAME=Original name');
        $context = new ClusterContext();
        $previousIdentity = $context->identity();
        $previousNode = $context->registry()->snapshot()[0];
        $announcer = $this->createMock(LocalNodeAnnouncer::class);
        $announcer->expects($this->never())->method('announceLocalNode');
        $context->registerLocalAnnouncer($announcer);
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->never())->method('onNodeJoined');
        $context->registerMembershipObserver($observer);
        putenv($name === null ? 'CLUSTER_NODE_NAME' : 'CLUSTER_NODE_NAME=' . $name);

        try {
            $context->reload();
            $this->fail('Invalid name must refuse reload');
        } catch (ClusterConfigurationException | MissingEnvironmentVariableException $exception) {
            $this->assertStringContainsString('CLUSTER_NODE_NAME', $exception->getMessage());
        }

        $this->assertSame($previousIdentity, $context->identity());
        $this->assertSame('Original name', $context->localNodeName());
        $this->assertSame($previousNode, $context->registry()->snapshot()[0]);
        $this->assertSame(1, $context->registry()->version());
    }

    public function testRenameReloadAnnouncesToPeersAndTheMembershipObserver(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_NAME=Original name');
        $context = new ClusterContext();
        $context->registry();
        $announcer = $this->createMock(LocalNodeAnnouncer::class);
        $announcer->expects($this->once())->method('announceLocalNode');
        $context->registerLocalAnnouncer($announcer);
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->once())->method('onNodeJoined')->with(
            $this->callback(static fn(ClusterNode $node): bool => $node->nodeId === 'node-a' && $node->name === 'Renamed node'),
        );
        $context->registerMembershipObserver($observer);
        putenv('CLUSTER_NODE_NAME=Renamed node');

        $this->assertTrue($context->reload());
        $this->assertFalse($context->reload());
    }

    /** @param bool $registryFirst Whether the registry was read before the transport registered the start */
    #[DataProvider('localStartOrders')]
    public function testTheLocalRecordCarriesTheStartOfThisMaster(bool $registryFirst): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_NAME=Original name');
        $context = new ClusterContext();
        if ($registryFirst) {
            $this->assertNull($context->registry()->node('node-a')?->start);
        }

        $context->registerLocalStart('local-start');
        $this->assertSame('local-start', $context->registry()->node('node-a')?->start);

        $context->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 1));
        putenv('CLUSTER_NODE_NAME=Renamed node');
        $this->assertTrue($context->reload());

        $record = $context->registry()->node('node-a');
        $this->assertSame('Renamed node', $record?->name);
        $this->assertSame(NodePlacementMode::Blocked, $record->placementMode);
        $this->assertSame(['local-start', null], [$record->start, $record->previousStart]);
    }

    /** @return iterable<string, array{bool}> Either order of building the registry and registering the start */
    public static function localStartOrders(): iterable
    {
        yield 'registry already seeded' => [true];
        yield 'registry built later' => [false];
    }

    public function testIdentityIsMemoized(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $context = new ClusterContext();

        $this->assertSame($context->identity(), $context->identity());
    }

    public function testSnapshotWhenDisabledHasNoNodes(): void
    {
        $snapshot = new ClusterContext()->snapshot();

        $this->assertFalse($snapshot[ClusterCommandConstants::FIELD_ENABLED]);
        $this->assertSame([], $snapshot[ClusterCommandConstants::FIELD_NODES]);
    }

    public function testSnapshotWhenEnabledCarriesTheLocalNode(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_CAPABILITIES=gpu-local');

        $snapshot = new ClusterContext()->snapshot();

        $this->assertTrue($snapshot[ClusterCommandConstants::FIELD_ENABLED]);
        $this->assertSame(
            [[
                ClusterCommandConstants::FIELD_NODE_ID => 'node-a',
                ClusterCommandConstants::FIELD_NODE_NAME => 'Local node',
                ClusterCommandConstants::FIELD_NODE_ROLE => 'master',
                ClusterCommandConstants::FIELD_NODE_CAPABILITIES => ['gpu-local'],
                ClusterCommandConstants::FIELD_NODE_ONLINE => true,
            ]],
            $snapshot[ClusterCommandConstants::FIELD_NODES],
        );
    }

    public function testReloadThrowsWhenDisabled(): void
    {
        $this->expectException(ClusterDisabledException::class);

        new ClusterContext()->reload();
    }

    public function testReloadRebuildsLocalNodeFromChangedConfig(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_CAPABILITIES=gpu-local');

        $context = new ClusterContext();
        // Seed the registry with the original identity, as the daemon does at start.
        $context->snapshot();

        putenv('CLUSTER_NODE_CAPABILITIES=gpu-remote,fast-disk');
        $changed = $context->reload();

        $this->assertTrue($changed);
        $this->assertSame(
            ['gpu-remote', 'fast-disk'],
            $context->snapshot()[ClusterCommandConstants::FIELD_NODES][0][ClusterCommandConstants::FIELD_NODE_CAPABILITIES],
        );
    }

    public function testInvalidRoleReloadKeepsTheAcceptedClusterMode(): void
    {
        foreach ([EnvConstants::CLUSTER_ENABLED, EnvConstants::CLUSTER_NODE_ID, EnvConstants::CLUSTER_NODE_ROLE] as $key) {
            putenv($key->name);
        }

        $root = sys_get_temp_dir() . '/hilos-cluster-env-' . uniqid();
        mkdir($root);
        $envPath = $root . '/.env';
        $examplePath = $root . '/.env.example';

        try {
            file_put_contents($envPath, "CLUSTER_ENABLED=true\nCLUSTER_NODE_ID=node-a\nCLUSTER_NODE_ROLE=master\n");
            file_put_contents($examplePath, "CLUSTER_ENABLED=false\n");
            Hilos::$env->init($root);
            $context = new ClusterContext();
            $this->assertTrue($context->isEnabled());

            file_put_contents($envPath, "CLUSTER_NODE_ID=node-a\nCLUSTER_NODE_ROLE=mastre\n");
            try {
                $context->reload();
                $this->fail('Invalid role must refuse reload');
            } catch (ClusterConfigurationException $exception) {
                $this->assertStringContainsString("Invalid cluster node role 'mastre'", $exception->getMessage());
            }

            $this->assertTrue($context->isEnabled());
            $this->assertSame(
                'false',
                Hilos::$env->resolutionOnDisk(EnvConstants::CLUSTER_ENABLED, Hilos::$env->readFilesFromDisk())->value,
            );

            file_put_contents($examplePath, "CLUSTER_ENABLED=true\n");
            $this->assertTrue($context->isEnabled());
            $this->assertSame(
                'true',
                Hilos::$env->resolutionOnDisk(EnvConstants::CLUSTER_ENABLED, Hilos::$env->readFilesFromDisk())->value,
            );
        } finally {
            foreach ([$envPath, $examplePath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($root);
        }
    }

    public function testReloadReturnsFalseWhenConfigUnchanged(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_CAPABILITIES=gpu-local');

        $context = new ClusterContext();
        $context->snapshot();

        $this->assertFalse($context->reload());
    }

    public function testReloadAnnouncesARenameAndRefusesAChangeToTheStartupRole(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_CAPABILITIES=gpu-local');

        $announcer = new class implements LocalNodeAnnouncer {
            public int $announced = 0;

            public function announceLocalNode(): void
            {
                $this->announced++;
            }

            public function announceBrowserEntrance(): void
            {
                throw new LogicException('A reload changes no browser entrance');
            }
        };

        $context = new ClusterContext();
        $context->snapshot();
        $context->registerLocalAnnouncer($announcer);

        $context->reload();
        $this->assertSame(0, $announcer->announced);

        putenv('CLUSTER_NODE_NAME=Renamed node');
        $this->assertTrue($context->reload());
        $this->assertSame(1, $announcer->announced);
        $previousIdentity = $context->identity();
        $previousNode = $context->registry()->snapshot()[0];
        $revision = $context->registry()->version();
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->never())->method('onNodeJoined');
        $context->registerMembershipObserver($observer);

        putenv('CLUSTER_NODE_ROLE=slave');
        try {
            $context->reload();
            $this->fail('Changing the node role must refuse reload');
        } catch (ClusterConfigurationException $exception) {
            $this->assertSame('CLUSTER_NODE_ROLE takes effect at startup; restart the node to change its role', $exception->getMessage());
        }

        $this->assertSame($previousIdentity, $context->identity());
        $this->assertSame($previousNode, $context->registry()->snapshot()[0]);
        $this->assertSame($revision, $context->registry()->version());
        $this->assertSame(1, $announcer->announced);
    }

    public function testLeadershipIsStandaloneWhenDisabled(): void
    {
        $leadership = new ClusterContext()->leadership();

        $this->assertInstanceOf(StandaloneLeadership::class, $leadership);
        $this->assertTrue($leadership->amLeader());
        $this->assertTrue($leadership->hasQuorum());
        $this->assertNull($leadership->leaderId());
    }

    public function testLeadershipIsPendingWhenEnabled(): void
    {
        putenv('CLUSTER_ENABLED=true');

        $leadership = new ClusterContext()->leadership();

        $this->assertInstanceOf(PendingLeadership::class, $leadership);
        $this->assertFalse($leadership->amLeader());
        $this->assertFalse($leadership->hasQuorum());
        $this->assertNull($leadership->leaderId());
    }

    public function testLeadershipIsMemoized(): void
    {
        $context = new ClusterContext();

        $this->assertSame($context->leadership(), $context->leadership());
    }

    public function testLifecycleStateIsStandaloneWhenDisabled(): void
    {
        $this->assertSame(NodeLifecycleState::Standalone, new ClusterContext()->lifecycleState());
    }

    public function testLifecycleStateIsSlaveForAClusteredSlave(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=slave');

        $this->assertSame(NodeLifecycleState::Slave, new ClusterContext()->lifecycleState());
    }

    public function testLifecycleStateIsMasterNoQuorumForAClusteredMaster(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        // In this slice PendingLeadership reports no quorum, so a master is dormant.
        $this->assertSame(NodeLifecycleState::MasterNoQuorum, new ClusterContext()->lifecycleState());
    }

    public function testMembershipTransitionsReachTheRegisteredObserver(): void
    {
        $observer = new class implements MembershipObserver {
            /** @var list<string> Node ids reported joined */
            public array $joined = [];

            /** @var list<string> Node ids reported left */
            public array $left = [];

            /** @var list<ClusterNode> Accepted offline records */
            public array $recordsChanged = [];

            public function onNodeJoined(ClusterNode $node): void
            {
                $this->joined[] = $node->nodeId;
            }

            public function onNodeLeft(ClusterNode $node): void
            {
                $this->left[] = $node->nodeId;
            }

            /** @param ClusterNode $node Accepted offline record */
            public function onNodeRecordChanged(ClusterNode $node): void
            {
                $this->recordsChanged[] = $node;
            }
        };

        $context = new ClusterContext();
        $context->registerMembershipObserver($observer);

        $node = ClusterNode::fromIdentity(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []), true, 100.0);
        $context->notifyNodeJoined($node);
        $context->notifyNodeLeft($node->asOffline(200.0));
        $offlineRecord = $node->asOffline(300.0);
        $context->notifyNodeRecordChanged($offlineRecord);

        $this->assertSame(['node-b'], $observer->joined);
        $this->assertSame(['node-b'], $observer->left);
        $this->assertSame([$offlineRecord], $observer->recordsChanged);
    }

    public function testMembershipNotificationsAreSafeWithoutAnObserver(): void
    {
        $node = ClusterNode::fromIdentity(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []), true, 100.0);

        $context = new ClusterContext();
        $context->notifyNodeJoined($node);
        $context->notifyNodeLeft($node);
        $context->notifyNodeRecordChanged($node->asOffline(200.0));

        $this->expectNotToPerformAssertions();
    }

    public function testInspectWhenDisabledReportsOnlyDisabled(): void
    {
        $this->assertSame(
            [ClusterCommandConstants::FIELD_ENABLED => false],
            new ClusterContext()->inspect(),
        );
    }

    public function testInspectWhenEnabledReportsMembershipAndAPendingConsensusView(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        putenv('CLUSTER_NODE_CAPABILITIES=gpu-local');

        $inspection = new ClusterContext()->inspect();

        $this->assertTrue($inspection[ClusterCommandConstants::FIELD_ENABLED]);
        $this->assertSame('node-a', $inspection[ClusterCommandConstants::FIELD_LOCAL_NODE_ID]);
        // A clustered master before the coordinator lands is dormant with no consensus values.
        $this->assertSame('MasterNoQuorum', $inspection[ClusterCommandConstants::FIELD_LIFECYCLE_STATE]);
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_LEADER_ID]);
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_TERM]);
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_CONSENSUS_ROLE]);
        $this->assertFalse($inspection[ClusterCommandConstants::FIELD_HAS_QUORUM]);
        $this->assertNull($inspection['voterSet']);
        $this->assertNull($inspection['quorumSize']);
        $this->assertFalse($inspection['hasVote']);
        $this->assertNull($inspection['votingState']);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_PLACEMENTS]);
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_PLACEMENT_SNAPSHOT]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]);
        $this->assertFalse($inspection[ClusterCommandConstants::FIELD_ADMIN_VIEW_MODE]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_PEER_SESSIONS]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS]);

        $nodes = $inspection[ClusterCommandConstants::FIELD_NODES];
        $this->assertCount(1, $nodes);
        $this->assertSame('node-a', $nodes[0][ClusterCommandConstants::FIELD_NODE_ID]);
        $this->assertSame('Local node', $nodes[0][ClusterCommandConstants::FIELD_NODE_NAME]);
        $this->assertSame(['gpu-local'], $nodes[0][ClusterCommandConstants::FIELD_NODE_CAPABILITIES]);
        $this->assertTrue($nodes[0][ClusterCommandConstants::FIELD_NODE_ONLINE]);
        $this->assertArrayHasKey(ClusterCommandConstants::FIELD_NODE_LAST_SEEN, $nodes[0]);
        $this->assertArrayHasKey(ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE, $nodes[0]);
        $this->assertNull($nodes[0][ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE], 'A node that names no entrance has none');
    }

    /** @param bool $registryFirst Whether the registry is built before the entrance is named or after it */
    #[DataProvider('browserEntranceOrders')]
    public function testInspectReportsTheBrowserEntranceEachNodeNames(bool $registryFirst): void
    {
        $this->enableClusterNode();
        $context = new ClusterContext();
        if ($registryFirst) {
            $context->registry();
        }
        $context->noteBrowserEntrance(BrowserEntranceState::Starting);
        $this->assertSame(BrowserEntranceState::Starting, $context->localBrowserEntrance());
        $this->assertSame(BrowserEntranceState::Starting, $context->registry()->node($context->localNodeId())?->browserEntrance);

        $context->registry()->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []), 100.0);
        $context->registry()->recordPeer(NodeIdentity::of('node-c', 'Node node-c', NodeRole::Slave, []), 100.0);
        $context->registry()->noteBrowserEntrance('node-b', BrowserEntranceState::Leaving);
        $context->noteBrowserEntrance(BrowserEntranceState::Open);

        $this->assertSame(
            [$context->localNodeId() => 'open', 'node-b' => 'leaving', 'node-c' => null],
            array_column(
                $context->inspect()[ClusterCommandConstants::FIELD_NODES],
                ClusterCommandConstants::FIELD_NODE_BROWSER_ENTRANCE,
                ClusterCommandConstants::FIELD_NODE_ID,
            ),
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function browserEntranceOrders(): iterable
    {
        yield 'registry first' => [true];
        yield 'entrance first' => [false];
    }

    public function testARegisteredBrowserEntranceNamesNoStateByItself(): void
    {
        $context = new ClusterContext();
        $this->assertNull($context->browserEntrance());

        $entrance = $this->createStub(BrowserEntrance::class);
        $context->registerBrowserEntrance($entrance);

        $this->assertSame($entrance, $context->browserEntrance());
        $this->assertNull($context->localBrowserEntrance());
    }

    public function testInspectPassesThroughPeerSessionRows(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        $context = new ClusterContext();
        $this->assertNull($context->peerSessionInspector());

        $live = [
            ClusterCommandConstants::FIELD_NODE_ID => 'node-b',
            ClusterCommandConstants::FIELD_SESSION_ID => '0123456789abcdef',
            ClusterCommandConstants::FIELD_SESSION_LINKED => true,
            ClusterCommandConstants::FIELD_SESSION_LINK_LOSSES => 1,
            ClusterCommandConstants::FIELD_SESSION_SENT => 120,
            ClusterCommandConstants::FIELD_SESSION_ACKNOWLEDGED => 118,
            ClusterCommandConstants::FIELD_SESSION_RESENT => 3,
            ClusterCommandConstants::FIELD_SESSION_DUPLICATES_DROPPED => 2,
            ClusterCommandConstants::FIELD_SESSION_END_REASON => null,
        ];
        $ended = [
            ...$live,
            ClusterCommandConstants::FIELD_SESSION_ID => 'fedcba9876543210',
            ClusterCommandConstants::FIELD_SESSION_LINKED => false,
            ClusterCommandConstants::FIELD_SESSION_END_REASON => PeerSessionEndReason::NewStart->value,
        ];
        $inspector = $this->createStub(PeerSessionInspector::class);
        $inspector->method('inspectPeerSessions')->willReturn([
            ClusterCommandConstants::FIELD_PEER_SESSIONS => [$live],
            ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS => [$ended],
        ]);
        $context->registerPeerSessionInspector($inspector);

        $this->assertSame($inspector, $context->peerSessionInspector());
        $inspection = $context->inspect();
        $this->assertSame([$live], $inspection[ClusterCommandConstants::FIELD_PEER_SESSIONS]);
        $this->assertSame([$ended], $inspection[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS]);
    }

    public function testInspectSeparatesReceiptTrafficFromSettingsFactsWithoutLosingTheTotal(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        $context = new ClusterContext();

        $this->assertSame([], $context->inspect()[ClusterCommandConstants::FIELD_DB_REPLICAS_BY_COLLECTION]);
        $context->noteDbReplica('changeLogReceipts');
        $context->noteDbReplica('settings');
        $context->noteDbReplica('changeLogReceipts');
        $context->noteDbReplica('settings');
        $context->noteDbReplica(null);

        $inspection = $context->inspect();
        $this->assertSame(5, $inspection[ClusterCommandConstants::FIELD_DB_REPLICAS]);
        $this->assertSame(
            ['changeLogReceipts' => 2, 'settings' => 2],
            $inspection[ClusterCommandConstants::FIELD_DB_REPLICAS_BY_COLLECTION],
        );
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_LAST_DB_REPLICA_COLLECTION]);
        $this->assertSame($inspection, $context->inspect(), 'Inspection must not consume acceptance counts');
        $this->assertSame([], (new ClusterContext())->inspect()[ClusterCommandConstants::FIELD_DB_REPLICAS_BY_COLLECTION]);
    }

    public function testInspectReportsTheAdminViewModeOfThisNode(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        $previousRt = Hilos::$rt;
        $previousSignalRouter = Hilos::$sr;
        try {
            Hilos::$sr = new SignalRouter();
            Hilos::$rt = new ClusterContextTestRtContext();
            Hilos::$rt->mountFeatureRuntime([]);
            RtTruthSourceRegistry::registerDaemon(StateAdminViewModeRuntime::RT_ITEM);
            Hilos::$rt->hilosAdminViewModeRuntime->actions->set(true);

            $this->assertTrue((new ClusterContext())->inspect()[ClusterCommandConstants::FIELD_ADMIN_VIEW_MODE]);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateAdminViewModeRuntime::RT_ITEM);
            Hilos::$rt = $previousRt;
            Hilos::$sr = $previousSignalRouter;
        }
    }

    public function testInspectReportsConsensusTermAndRoleFromARegisteredCoordinator(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        $leadership = new class implements Leadership, ConsensusInspection {
            public function amLeader(): bool
            {
                return true;
            }

            public function leaderId(): ?string
            {
                return 'node-a';
            }

            /** @return bool This test leader has no remote leader to follow */
            public function leaderWebSocketOpen(): bool
            {
                return false;
            }

            public function hasQuorum(): bool
            {
                return true;
            }

            public function term(): int
            {
                return 7;
            }

            public function consensusRole(): ConsensusRole
            {
                return ConsensusRole::Leader;
            }

            public function onlineMasterCount(): int
            {
                return 1;
            }

            public function masterSetSize(): int
            {
                return 1;
            }

            public function quorumSize(): int
            {
                return 1;
            }
        };

        $context = new ClusterContext();
        $context->registerLeadership($leadership);

        $inspection = $context->inspect();

        $this->assertSame('MasterLeader', $inspection[ClusterCommandConstants::FIELD_LIFECYCLE_STATE]);
        $this->assertSame('node-a', $inspection[ClusterCommandConstants::FIELD_LEADER_ID]);
        $this->assertSame(7, $inspection[ClusterCommandConstants::FIELD_TERM]);
        $this->assertSame('leader', $inspection[ClusterCommandConstants::FIELD_CONSENSUS_ROLE]);
        $this->assertTrue($inspection[ClusterCommandConstants::FIELD_HAS_QUORUM]);
    }

    /**
     * A failed record says why in its row, a running one says nothing, and every other field of
     * the row is what it was (HIL-447).
     */
    public function testInspectCarriesTheReasonAndRefusalsBesideTheRecord(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader();
        $refusal = PlacementRefusal::insufficientCapacity('node-b', ['slots' => ['cost' => 1.0, 'free' => 0.0]]);
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', state: PlacementState::Started),
        ], null));
        $placement->tick(1000.0);
        $placement->placeAgentOnNode('render', '9', 'node-b');
        $sequence = $placement->registry()->get('render:9')?->placementId?->sequence;
        $this->assertNotNull($sequence);
        FakePlacementMesh::status($placement, 'node-b', PeerAgentStatusDTO::failed('render', '9', 'node-b is full', [$refusal]));

        $rows = [];
        foreach ($context->inspect()[ClusterCommandConstants::FIELD_PLACEMENTS] as $row) {
            $rows[$row[ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID]] = $row;
        }

        $this->assertSame([
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_TYPE => 'render',
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_INDEX => '1',
            ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID => 'render:1',
            ClusterCommandConstants::FIELD_NODE_ID => 'node-c',
            ClusterCommandConstants::FIELD_PLACEMENT_STATE => 'started',
            ClusterCommandConstants::FIELD_PLACEMENT_REASON => null,
            ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS => [],
            ClusterCommandConstants::FIELD_PLACEMENT_ID => null,
            ClusterCommandConstants::FIELD_PLACEMENT_WORKER_STARTED => false,
        ], $rows['render:1']);
        $this->assertSame(
            '{"agentType":"render","agentIndex":"9","agentId":"render:9","nodeId":"node-b","state":"failed",'
            . '"reason":"node-b is full","refusals":[{"nodeId":"node-b","reasonCode":"insufficient_capacity",'
            . '"missingCapabilities":[],"shortfalls":{"slots":{"cost":1,"free":0}}}],'
            . '"placementId":{"leaderNodeId":"node-a","term":0,"sequence":' . $sequence . '},"workerStarted":false}',
            json_encode($rows['render:9']),
        );
    }

    /** Inspection carries a literal null host alongside the unchanged diagnosis fields. */
    public function testInspectPreservesNullNodesAndTheirFailureDiagnosis(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader();
        $placement->registry()->put(new PlacementRecord(
            'render', 'failed', null, PlacementState::Failed, 'no nodes', [PlacementRefusal::noOnlineNodes()],
        ));
        $placement->registry()->put(new PlacementRecord(
            'render', 'waiting', null, PlacementState::Unplaced, 'no room', [PlacementRefusal::noDeclaredCapacity('node-b')],
        ));
        $placement->registry()->put(new PlacementRecord('render', 'stopped', null, PlacementState::Stopped));
        $placement->registry()->put(new PlacementRecord('render', 'stopping', 'node-b', PlacementState::Stopped));

        $this->assertSame(
            '[{"agentType":"render","agentIndex":"failed","agentId":"render:failed","nodeId":null,"state":"failed",'
            . '"reason":"no nodes","refusals":[{"nodeId":null,"reasonCode":"no_online_nodes",'
            . '"missingCapabilities":[],"shortfalls":{}}],"placementId":null,"workerStarted":false},'
            . '{"agentType":"render","agentIndex":"waiting","agentId":"render:waiting","nodeId":null,"state":"unplaced",'
            . '"reason":"no room","refusals":[{"nodeId":"node-b","reasonCode":"no_declared_capacity",'
            . '"missingCapabilities":[],"shortfalls":{}}],"placementId":null,"workerStarted":false}]',
            json_encode($context->inspect()[ClusterCommandConstants::FIELD_PLACEMENTS]),
        );
    }

    /**
     * New work no node takes has one Unplaced record with no host, beside the leader's snapshot
     * carrying every node's refusal in wire form (HIL-447, HIL-446).
     */
    public function testInspectListsAWaitingRecordAndItsLastRefusal(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader(nodeB: ['worker']);
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', state: PlacementState::Started),
        ], null));
        $placement->tick(1000.0);

        $this->assertNull($placement->placeAgentOnBestNode('render', '9'));
        $inspection = $context->inspect();

        $this->assertSame(
            ['render:1', 'render:9'],
            array_column($inspection[ClusterCommandConstants::FIELD_PLACEMENTS], ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID),
            'The waiting agent has exactly one row beside the hosted agent',
        );
        $waiting = $inspection[ClusterCommandConstants::FIELD_PLACEMENTS][1];
        $this->assertNull($waiting[ClusterCommandConstants::FIELD_NODE_ID]);
        $this->assertSame('unplaced', $waiting[ClusterCommandConstants::FIELD_PLACEMENT_STATE]);
        $this->assertSame('no capable and online node fits the agent', $waiting[ClusterCommandConstants::FIELD_PLACEMENT_REASON]);
        $this->assertSame(
            json_encode(
                $inspection[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT][0][ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS],
            ),
            json_encode($waiting[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS]),
        );
        $this->assertSame(
            '[{"agentType":"render","agentIndex":"9","agentId":"render:9",'
            . '"reason":"no capable and online node fits the agent","refusals":['
            . '{"nodeId":"node-a","reasonCode":"missing_capabilities","missingCapabilities":["worker"],"shortfalls":{}},'
            . '{"nodeId":"node-b","reasonCode":"no_declared_capacity","missingCapabilities":[],"shortfalls":{}},'
            . '{"nodeId":"node-c","reasonCode":"insufficient_capacity","missingCapabilities":[],'
            . '"shortfalls":{"slots":{"cost":1,"free":0}}}]}]',
            json_encode($inspection[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]),
        );
    }

    /**
     * A refused move keeps the agent's record running and its row clean, while the snapshot shows
     * the attempt (HIL-447).
     */
    public function testInspectShowsARefusedMoveBesideTheRecordThatStillRuns(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader(nodeB: ['worker']);
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', state: PlacementState::Started),
        ], null));
        $placement->tick(1000.0);

        try {
            $placement->placeAgentOnNode('render', '9', 'node-b');
            $this->fail('node-b declares no capacity');
        } catch (PlacementCapabilityException) {
            // expected
        }
        $inspection = $context->inspect();

        $row = $inspection[ClusterCommandConstants::FIELD_PLACEMENTS][0];
        $this->assertSame('node-c', $row[ClusterCommandConstants::FIELD_NODE_ID]);
        $this->assertSame('started', $row[ClusterCommandConstants::FIELD_PLACEMENT_STATE]);
        $this->assertNull($row[ClusterCommandConstants::FIELD_PLACEMENT_REASON]);
        $this->assertSame([], $row[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS]);

        $snapshots = $inspection[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT];
        $this->assertCount(1, $snapshots);
        $this->assertSame('render:9', $snapshots[0][ClusterCommandConstants::FIELD_PLACEMENT_AGENT_ID]);
        $this->assertSame(
            'no_declared_capacity',
            $snapshots[0][ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS][0][PlacementRefusal::FIELD_REASON_CODE],
        );
    }

    public function testInspectOfANodeThatDoesNotLeadListsNoRefusals(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader(nodeB: ['worker']);
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', state: PlacementState::Started),
        ], null));
        $placement->tick(1000.0);
        $this->assertNull($placement->placeAgentOnBestNode('render', '9'));
        $this->assertCount(1, $context->inspect()[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]);

        $placement->onLostLeadership();

        $this->assertSame([], $context->inspect()[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]);
    }

    public function testInspectIncludesTheLeadersCompleteSnapshotBesideItsWorkingPlacements(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader();
        $placement->registry()->put(new PlacementRecord('render', 'waiting', null, PlacementState::Failed, 'no room'));
        $placement->registry()->put(new PlacementRecord('render', 'canceled', null, PlacementState::Stopped));
        $placement->tick(1000.0);
        $inspection = $context->inspect();
        $snapshot = $inspection[ClusterCommandConstants::FIELD_PLACEMENT_SNAPSHOT];
        self::assertSame($placement->placementSnapshot()?->toArray(), $snapshot);
        self::assertSame(['leaderNodeId', 'term', 'revision', 'records'], array_keys($snapshot));
        self::assertCount(2, $snapshot[PlacementSnapshot::FIELD_RECORDS]);
        self::assertSame('stopped', $snapshot[PlacementSnapshot::FIELD_RECORDS][1][PlacementRecord::FIELD_STATE]);
        self::assertCount(1, $inspection[ClusterCommandConstants::FIELD_PLACEMENTS]);
        self::assertNull($inspection[ClusterCommandConstants::FIELD_PLACEMENTS][0][ClusterCommandConstants::FIELD_NODE_ID]);
        self::assertSame($inspection, $context->inspect(), 'Inspection consumes no state');
    }

    public function testInspectRetainsTheFollowersMirrorWithoutACurrentLeader(): void
    {
        $this->enableClusterNode();
        putenv('CLUSTER_NODE_ROLE=slave');
        $previousCluster = Hilos::$cluster;
        try {
            Hilos::$cluster = $context = new ClusterContext();
            $placement = new ClusterPlacement('node-a', new FakePlacementMesh([]), new FakePlacementExecutor());
            $context->registerPlacement($placement);
            $this->observeMaster('leader', 7);
            PlacementTopicsFixture::recognize($placement, 'leader', 7);
            $snapshot = new PlacementSnapshot('leader', 7, 19, [
                new PlacementRecord('render', 'waiting', null, PlacementState::Unplaced, 'no room'),
                new PlacementRecord('render', 'canceled', null, PlacementState::Stopped),
            ]);
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], $snapshot));
            $before = $context->inspect();
            self::assertSame('leader', $before[ClusterCommandConstants::FIELD_LEADER_ID]);
            self::assertNull($before[ClusterCommandConstants::FIELD_TERM]);
            $this->observeMaster('leader', 7, false);
            $placement->onPlacementRelease('leader', 1000.0);
            $after = $context->inspect();
            self::assertNull($after[ClusterCommandConstants::FIELD_LEADER_ID]);
            self::assertSame($snapshot->toArray(), $before[ClusterCommandConstants::FIELD_PLACEMENT_SNAPSHOT]);
            self::assertSame([...$before, ClusterCommandConstants::FIELD_LEADER_ID => null], $after);
            self::assertSame($after, $context->inspect());
            self::assertSame([], $after[ClusterCommandConstants::FIELD_PLACEMENTS]);
            self::assertSame([], $after[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]);
        } finally {
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * The record of a node nobody has heard says open by default, and the row does not pass it off as the node's word.
     *
     * @param ?int $stated Revision the node states, or null when it states nothing
     * @param bool $withdrawn Whether the session that carried the statement is gone
     * @param array{mode: ?string, revision: ?int, confirmed: bool} $expected Placement mode of the row
     */
    #[DataProvider('statedPlacementModes')]
    public function testInspectTellsANodesPlacementModeFromOneItNeverStated(?int $stated, bool $withdrawn, array $expected): void
    {
        $this->enableClusterNode();
        $context = new ClusterContext();
        $context->registry()->recordPeer(NodeIdentity::of('node-b', 'Node B', NodeRole::Slave, []), 1000.0, 'start-b');
        if ($stated !== null) {
            $context->registry()->notePlacementMode(
                'node-b', $stated === 0 ? NodePlacementMode::Open : NodePlacementMode::Blocked, $stated, 1000.0,
            );
        }
        if ($withdrawn) {
            $this->assertTrue($context->registry()->withdrawPlacementStatement('node-b'));
        }

        $rows = array_column($context->inspect()[ClusterCommandConstants::FIELD_NODES], null, ClusterCommandConstants::FIELD_NODE_ID);

        $this->assertSame('start-b', $rows['node-b'][ClusterCommandConstants::FIELD_NODE_START]);
        $this->assertSame($expected, $rows['node-b'][ClusterCommandConstants::FIELD_NODE_PLACEMENT_MODE]);
    }

    /** @return iterable<string, array{?int, bool, array{mode: ?string, revision: ?int, confirmed: bool}}> */
    public static function statedPlacementModes(): iterable
    {
        yield 'never stated' => [null, false, ['mode' => null, 'revision' => null, 'confirmed' => false]];
        yield 'stated and never changed' => [0, false, ['mode' => 'open', 'revision' => 0, 'confirmed' => true]];
        yield 'never changed and the session is gone' => [0, true, ['mode' => null, 'revision' => null, 'confirmed' => false]];
        yield 'stated on this session' => [3, false, ['mode' => 'blocked', 'revision' => 3, 'confirmed' => true]];
        yield 'remembered from an earlier session' => [3, true, ['mode' => 'blocked', 'revision' => 3, 'confirmed' => false]];
    }

    /** An accepted order is not a running agent, and an agent being stopped is still held by the node. */
    public function testInspectTellsAnAcceptedOrderFromAWorkerThatConfirmedIt(): void
    {
        $this->enableClusterNode();
        $this->assertNull(new ClusterContext()->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = $executor->holdStopped = true;
        $placement = new ClusterPlacement('node-a', new FakePlacementMesh(['node-a' => ['slots=4']], online: ['node-a']), $executor);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0, 7);
        $placement->tick(1000.0);
        $context = new ClusterContext();
        $context->registerPlacement($placement);
        $this->assertSame([], $context->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);

        $placement->placeAgentOnNode('render', '9', 'node-a');
        $placement->placeAgentOnNode('render', '10', 'node-a');
        $firstOrder = $placement->registry()->get('render:9')?->placementId;
        $secondOrder = $placement->registry()->get('render:10')?->placementId;
        $this->assertNotNull($firstOrder);
        $this->assertNotNull($secondOrder);
        $this->assertFalse($firstOrder->equals($secondOrder));
        $accepted = [
            'agentType' => 'render', 'agentIndex' => '9', 'agentId' => 'render:9',
            'placementId' => ['leaderNodeId' => 'node-a', 'term' => 7, 'sequence' => $firstOrder->sequence],
            'state' => 'placing', 'workerStarted' => false, 'stopping' => false,
        ];
        $other = [...$accepted, 'agentIndex' => '10', 'agentId' => 'render:10',
            'placementId' => ['leaderNodeId' => 'node-a', 'term' => 7, 'sequence' => $secondOrder->sequence]];
        $inspection = $context->inspect();
        $this->assertSame([$other, $accepted], $inspection[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $this->assertSame(
            [$accepted['placementId'], $other['placementId']],
            array_column($inspection[ClusterCommandConstants::FIELD_PLACEMENTS], ClusterCommandConstants::FIELD_PLACEMENT_ID),
            'The leader names the same orders',
        );

        $executor->seatedWorkerId = 1;
        $placement->noteAgentStarted('render', '9', placementId: $placement->localPlacementId('render:9'));
        $confirmed = [...$accepted, 'state' => 'started', 'workerStarted' => true];
        $inspection = $context->inspect();
        $this->assertSame([$other, $confirmed], $inspection[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $this->assertSame(
            [true, false],
            array_column($inspection[ClusterCommandConstants::FIELD_PLACEMENTS], ClusterCommandConstants::FIELD_PLACEMENT_WORKER_STARTED),
        );
        $this->assertSame($inspection, $context->inspect(), 'Inspection consumes no state');

        $placement->stopAgentOnNode('render', '9', 'node-a');
        $this->assertSame([$other, [...$confirmed, 'stopping' => true]], $context->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $executor->releaseStopped();
        $this->assertSame([$other], $context->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
    }

    /** A node told to replace its copy shows the order it accepted last, marked while the earlier copy is still being stopped. */
    public function testInspectShowsTheNewOrderWhileTheCopyItReplacesIsStillStopping(): void
    {
        $this->enableClusterNode();
        $mesh = new FakePlacementMesh(['node-a' => ['slots=4']], linked: ['node-b']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('node-a', $mesh, $executor);
        PlacementTopicsFixture::recognize($placement, 'node-b', 7);
        $context = new ClusterContext();
        $context->registerPlacement($placement);
        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 7, 1)));
        $executor->holdStopped = $executor->waitsForWorker = true;

        $mesh->receivePlaceRequest($placement, 'node-b', new PeerPlaceAgentDTO('render', '9', new PlacementId('node-b', 7, 2)));

        $replacement = [
            'agentType' => 'render', 'agentIndex' => '9', 'agentId' => 'render:9',
            'placementId' => ['leaderNodeId' => 'node-b', 'term' => 7, 'sequence' => 2],
            'state' => 'placing', 'workerStarted' => false, 'stopping' => true,
        ];
        $this->assertSame([$replacement], $context->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $executor->releaseStopped();
        $this->assertSame([[...$replacement, 'stopping' => false]], $context->inspect()[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
    }

    /** Moves and drain passes are the leader's: another node does not know them, while the older lists stay empty there. */
    public function testInspectOfANodeThatDoesNotLeadKnowsNoMoves(): void
    {
        $this->enableClusterNode();
        [$context, $placement] = $this->contextWithALeader();
        $context->registerNodeDrainControl(new NodeDrainControl('node-a', new NodePlacementModeControl('node-a', new ControlTestMesh()),
            $this->createStub(NodeDrainMesh::class), new NodeDrainState('node-a', []), $placement));
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '1', state: PlacementState::Started),
        ], null));
        $placement->tick(1000.0);
        $this->assertSame([], $context->inspect()[ClusterCommandConstants::FIELD_MOVES]);
        $placement->restartElsewhere('render', '1', 'node-c', 'node-b');
        $this->assertSame([[
            'agentType' => 'render', 'agentIndex' => '1', 'agentId' => 'render:1',
            'fromNodeId' => 'node-c', 'toNodeId' => 'node-b', 'stage' => 'stopping', 'reason' => null,
        ]], $context->inspect()[ClusterCommandConstants::FIELD_MOVES], 'A restart elsewhere is a move too');

        $placement->onLostLeadership();

        $inspection = $context->inspect();
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_MOVES]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_PLACEMENTS]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_PLACEMENT_REFUSALS_SNAPSHOT]);
        $this->assertSame([], $inspection[ClusterCommandConstants::FIELD_HOSTED_AGENTS]);
        $this->assertNull($inspection[ClusterCommandConstants::FIELD_DRAIN_PASSES]);
        $this->assertSame('unknown', $inspection[ClusterCommandConstants::FIELD_DRAIN]['status'], 'The start is not registered yet');
        $bare = new ClusterContext()->inspect();
        $this->assertNull($bare[ClusterCommandConstants::FIELD_MOVES]);
        $this->assertNull($bare[ClusterCommandConstants::FIELD_DRAIN_PASSES]);
        $this->assertNull($bare[ClusterCommandConstants::FIELD_DRAIN]);
    }

    /**
     * Turns cluster mode on for this node, the way the inspect cases need it.
     */
    private function enableClusterNode(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
    }

    /**
     * Builds a context whose placement coordinator leads a settled term over node-a (itself, with
     * no tags at all), node-b and node-c (one slot), all online and hosting nothing yet.
     *
     * @param list<string> $nodeB Capability tags node-b advertises
     * @return array{0: ClusterContext, 1: ClusterPlacement} Context and the coordinator it inspects
     */
    private function contextWithALeader(array $nodeB = ['worker', 'slots=4']): array
    {
        $mesh = new FakePlacementMesh(
            capabilities: ['node-b' => $nodeB, 'node-c' => ['worker', 'slots=1']],
            linked: ['node-b', 'node-c'],
            online: ['node-a', 'node-b', 'node-c'],
        );
        $placement = new ClusterPlacement('node-a', $mesh, new FakePlacementExecutor(['worker']));
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(1000.0);
        FakePlacementMesh::hosted($placement, 'node-b', new HostedAgentsPicture([], null));
        FakePlacementMesh::hosted($placement, 'node-c', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        $context = new ClusterContext();
        $context->registerPlacement($placement);

        return [$context, $placement];
    }

    public function testPlacementPolicyDefaultsToBestFitWhenNoneIsRegistered(): void
    {
        $this->assertInstanceOf(BestFitPlacementPolicy::class, new ClusterContext()->placementPolicy());
    }

    public function testConnectionPolicyDefaultsToFullMeshWhenNoneIsRegistered(): void
    {
        $this->assertInstanceOf(FullMeshConnectionPolicy::class, new ClusterContext()->connectionPolicy());
    }

    public function testRegisteredPlacementPolicyIsHandedBack(): void
    {
        $policy = $this->placementPolicyPicking('node-b');

        $context = new ClusterContext();
        $context->registerPlacementPolicy($policy);

        $this->assertSame($policy, $context->placementPolicy());
    }

    public function testRegisteredConnectionPolicyIsHandedBack(): void
    {
        $policy = $this->connectionPolicyAnswering(false);

        $context = new ClusterContext();
        $context->registerConnectionPolicy($policy);

        $this->assertSame($policy, $context->connectionPolicy());
    }

    public function testSecondPlacementPolicyBeforeTheFirstReadWins(): void
    {
        $second = $this->placementPolicyPicking('node-c');

        $context = new ClusterContext();
        $context->registerPlacementPolicy($this->placementPolicyPicking('node-b'));
        $context->registerPlacementPolicy($second);

        $this->assertSame($second, $context->placementPolicy());
    }

    public function testSecondConnectionPolicyBeforeTheFirstReadWins(): void
    {
        $second = $this->connectionPolicyAnswering(true);

        $context = new ClusterContext();
        $context->registerConnectionPolicy($this->connectionPolicyAnswering(false));
        $context->registerConnectionPolicy($second);

        $this->assertSame($second, $context->connectionPolicy());
    }

    public function testPlacementPolicyRegisteredAfterTheFirstReadIsRefused(): void
    {
        $context = new ClusterContext();
        $context->placementPolicy();

        $this->expectException(ClusterConfigurationException::class);
        $this->expectExceptionMessage('Cluster placement policy was registered after the transport already took it');

        $context->registerPlacementPolicy($this->placementPolicyPicking('node-b'));
    }

    public function testConnectionPolicyRegisteredAfterTheFirstReadIsRefused(): void
    {
        $context = new ClusterContext();
        $context->connectionPolicy();

        $this->expectException(ClusterConfigurationException::class);
        $this->expectExceptionMessage('Cluster connection policy was registered after the transport already took it');

        $context->registerConnectionPolicy($this->connectionPolicyAnswering(false));
    }

    public function testReadingOnePolicyDoorLeavesTheOtherOpen(): void
    {
        $connectionPolicy = $this->connectionPolicyAnswering(false);
        $placementPolicy = $this->placementPolicyPicking('node-b');

        $context = new ClusterContext();
        $context->placementPolicy();
        $context->registerConnectionPolicy($connectionPolicy);

        $this->assertSame($connectionPolicy, $context->connectionPolicy());

        $reopened = new ClusterContext();
        $reopened->connectionPolicy();
        $reopened->registerPlacementPolicy($placementPolicy);

        $this->assertSame($placementPolicy, $reopened->placementPolicy());
    }

    /**
     * Builds a placement policy that always names one node, to be recognised by identity.
     *
     * @param string $nodeId Node id the policy answers with
     * @return PlacementPolicy Policy naming that node
     */
    private function placementPolicyPicking(string $nodeId): PlacementPolicy
    {
        return new class ($nodeId) implements PlacementPolicy {
            /** @var string Node id this policy always names */
            private string $nodeId;

            /**
             * @param string $nodeId Node id this policy always names
             */
            public function __construct(string $nodeId)
            {
                $this->nodeId = $nodeId;
            }

            /**
             * @param list<string> $requiredTags Boolean capability tags the agent must have
             * @param ResourceProfile $cost Resource cost of the agent
             * @param array<string, PlacementCandidate> $candidates Online candidate nodes keyed by node id
             * @return ?string The one node id this policy names
             */
            public function selectNode(array $requiredTags, ResourceProfile $cost, array $candidates): ?string
            {
                return $this->nodeId;
            }
        };
    }

    /**
     * Builds a connection policy that always gives the same answer, to be recognised by identity.
     *
     * @param bool $answer What the policy says about every candidate
     * @return ConnectionPolicy Policy answering that way
     */
    private function connectionPolicyAnswering(bool $answer): ConnectionPolicy
    {
        return new class ($answer) implements ConnectionPolicy {
            /** @var bool What this policy says about every candidate */
            private bool $answer;

            /**
             * @param bool $answer What this policy says about every candidate
             */
            public function __construct(bool $answer)
            {
                $this->answer = $answer;
            }

            /**
             * @param NodeIdentity $local Local node identity
             * @param ClusterNode $candidate Known peer weighed as a dial target
             * @return bool The fixed answer this policy was built with
             */
            public function shouldDial(NodeIdentity $local, ClusterNode $candidate): bool
            {
                return $this->answer;
            }
        };
    }
}

/** Runtime context for the inspect case; it mounts only framework-owned rows. */
final class ClusterContextTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
