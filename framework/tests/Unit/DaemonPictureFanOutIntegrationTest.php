<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\NodeRole;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosDaemonAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\DaemonNodeAgent;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\DaemonSection\ClusterDaemonPictureMirror;
use Hilos\DaemonSection\DaemonAgentPicture;
use Hilos\DaemonSection\DaemonCronRuleReport;
use Hilos\DaemonSection\DaemonProcessRoster;
use Hilos\DaemonSection\DaemonWorkerPicture;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterProcessRosterSignalData;
use Hilos\DaemonSection\DTO\DaemonMasterCronSignalData;
use Hilos\DaemonSection\DTO\DaemonNodePictureSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\DaemonSection\NodeDaemonPicture;
use Hilos\DaemonSection\NodeEnvironmentKey;
use Hilos\DaemonSection\NodeEnvironmentReading;
use Hilos\DaemonSection\NodeEnvironmentSummary;
use Hilos\DaemonSection\NodeEnvironmentFingerprint;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvSource;
use Hilos\Environment\EnvResolution;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ServiceKeyRow;
use Hilos\Integrations\ServiceKey\ServiceKeySource;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;

/** All three Daemon frames travel through their real array serialization. */
final class DaemonPictureFanOutIntegrationTest extends TestCase
{
    private float $startedAt;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRt = null;
    private ?ClusterContext $previousCluster = null;
    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousCluster = Hilos::$cluster;
        $this->previousEnv = Hilos::$env;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
        Hilos::$cluster = null;
        ClusterDaemonPictureMirror::forgetPicture();
        $this->startedAt = microtime(true);
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
        ClusterDaemonPictureMirror::forgetPicture();
        foreach (ClusterDaemonPictureMirror::viewerKeys() as $key) {
            ClusterDaemonPictureMirror::removeViewer($key);
        }
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        ClusterServiceKeyPresence::forget();
        parent::tearDown();
    }

    public function testTwoNodesReachTheMirrorAndOneChangedNodeTravelsAsAPortion(): void
    {
        $collector = $this->collector();
        $this->report($collector, 'n2', NodeRole::Slave);
        $this->report($collector, 'n1', NodeRole::Master);
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(0.0));
        self::assertSame(1, $this->carryClaim($collector));
        $snapshot = $this->carryPortion($pages);
        self::assertTrue($snapshot->snapshot);
        self::assertSame(['n1', 'n2'], array_map(static fn ($node): string => $node->nodeId, $snapshot->nodes));
        self::assertSame(NodeRole::Slave, ClusterDaemonPictureMirror::picture()?->node('n2')?->slot?->picture->role);

        $this->report($collector, 'n1', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(0.6));
        $portion = $this->carryPortion($pages);
        self::assertFalse($portion->snapshot);
        self::assertSame(['n1'], array_map(static fn ($node): string => $node->nodeId, $portion->nodes));
        self::assertSame(NodeRole::Slave, ClusterDaemonPictureMirror::picture()?->node('n1')?->slot?->picture->role);
        self::assertCount(2, ClusterDaemonPictureMirror::picture()?->nodes());
    }

    public function testEnvironmentCountsCrossCollectorAndMirrorWithoutValues(): void
    {
        $collector = $this->collector();
        $summary = new NodeEnvironmentSummary(7, 1, 2, 3, 4, []);
        $wire = new DaemonNodePictureSignalData(new NodeDaemonPicture('n1', NodeRole::Master, 10, environment: $summary));
        $collector->onSignalAgent(
            new AgentSignalData(data: DaemonNodePictureSignalData::fromArray($wire->toArray())),
            'agent/hilos_daemon_node',
            HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT,
        );
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(0.0));
        $this->carryClaim($collector);
        $portion = $this->carryPortion($pages);

        $this->assertEquals($summary, $portion->nodes[0]->slot?->picture->environment);
        $this->assertEquals($summary, ClusterDaemonPictureMirror::picture()?->node('n1')?->slot?->picture->environment);
        $this->assertSame(
            ['catalogKeys', 'missingRequired', 'fromExample', 'drifted', 'orphans', 'fingerprints'],
            array_keys($wire->toArray()[DaemonNodePictureSignalData::environment]),
        );
    }

    public function testThreeNodeEnvironmentLabelsReachMirrorAndProduceTheSameVerdict(): void
    {
        Hilos::$rt = new DaemonPictureFanOutRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        foreach (['n1', 'n2', 'n3'] as $nodeId) {
            Hilos::$rt->hilosClusterNodes->actions->publish($nodeId, 'Node ' . $nodeId, 'master', [], null, true, microtime(true));
        }
        $this->drain();

        $collector = $this->collector();
        $inputDigest = NodeEnvironmentFingerprint::of(
            'SECRET',
            EnvCatalogConstants::TYPE_STRING,
            new EnvResolution(EnvSource::PROCESS, 'secret-value'),
            false,
        )->digest;
        foreach (['n1' => $inputDigest, 'n2' => 'fedcba9876543210', 'n3' => $inputDigest] as $nodeId => $digest) {
            $summary = new NodeEnvironmentSummary(1, 0, 0, 0, 0, [
                new NodeEnvironmentFingerprint('SECRET', 'string', EnvSource::PROCESS, false, $digest),
            ]);
            $wire = new DaemonNodePictureSignalData(new NodeDaemonPicture($nodeId, NodeRole::Master, 10, environment: $summary));
            self::assertStringNotContainsString('secret-value', (string)json_encode($wire->toArray()));
            $collector->onSignalAgent(
                new AgentSignalData(data: DaemonNodePictureSignalData::fromArray($wire->toArray())),
                'agent/hilos_daemon_node',
                HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT,
            );
        }

        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(0.0));
        $this->carryClaim($collector);
        $portion = $this->carryPortion($pages);
        $mirror = ClusterDaemonPictureMirror::picture();
        $firstLabel = $mirror?->node('n1')?->slot?->picture->environment?->fingerprints[0]->digest;
        self::assertNotSame($inputDigest, $firstLabel);
        self::assertSame($firstLabel, $mirror?->node('n3')?->slot?->picture->environment?->fingerprints[0]->digest);
        self::assertNotSame($firstLabel, $mirror?->node('n2')?->slot?->picture->environment?->fingerprints[0]->digest);
        self::assertSame(['SECRET'], array_map(
            static fn ($row): string => $row->key, $mirror?->environmentComparison()->diverged ?? [],
        ));
        self::assertStringNotContainsString($inputDigest, (string)json_encode($portion->toArray()));
        self::assertStringNotContainsString('secret-value', (string)json_encode($portion->toArray()));
    }

    public function testAFirstClaimOrSnapshotLossKeepsTheOneSecondRetry(): void
    {
        foreach ([false, true] as $deliverClaim) {
            $this->drain();
            ClusterDaemonPictureMirror::forgetPicture();
            $collector = $this->collector();
            $this->report($collector, 'n1', NodeRole::Master);
            $pages = new DaemonPictureFanOutProbeAgent();
            ClusterDaemonPictureMirror::addViewer('ak');
            $pages->tickAt($this->at(0.0));
            if ($deliverClaim) {
                $this->carryClaim($collector);
            }
            $this->drain(); // Lose the claim, or the snapshot it generated.
            $pages->tickAt($this->at(0.9));
            self::assertSame([], $this->drain());

            if ($deliverClaim) {
                $this->report($collector, 'n1', NodeRole::Slave);
                $collector->fanOutIfDue($this->at(0.6));
                $early = $this->carryPortion($pages);
                self::assertFalse($early->snapshot);
                self::assertTrue(ClusterDaemonPictureMirror::known());
                self::assertFalse(ClusterDaemonPictureMirror::hasFullSnapshot());
            }

            $pages->tickAt($this->at(1.1));
            self::assertSame(1, $this->carryClaim($collector));
            self::assertTrue($this->carryPortion($pages)->snapshot);
            self::assertTrue(ClusterDaemonPictureMirror::hasFullSnapshot());
            ClusterDaemonPictureMirror::removeViewer('ak');
        }
    }

    public function testZeroStopsPortionsAndRestartIsRecoveredByKeepalive(): void
    {
        $collector = $this->collector();
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(0.0));
        $this->carryClaim($collector);
        $this->carryPortion($pages);

        $restarted = $this->collector();
        $this->report($restarted, 'n1', NodeRole::Master);
        $restarted->fanOutIfDue($this->at(1.0));
        self::assertSame([], $this->drain());
        $pages->tickAt($this->at(30.0));
        $this->carryClaim($restarted);
        self::assertTrue($this->carryPortion($pages)->snapshot);

        ClusterDaemonPictureMirror::removeViewer('ak');
        $pages->tickAt($this->at(30.1));
        $this->carryClaim($restarted);
        self::assertSame([], $this->drain());
        $this->report($restarted, 'n2', NodeRole::Slave);
        $restarted->fanOutIfDue($this->at(31.0));
        self::assertSame([], $this->drain());
    }

    public function testPageAndStatusConsumersReceiveTheirOwnSerializedSnapshotsAndPortions(): void
    {
        $collector = $this->collector();
        $this->report($collector, 'n1', NodeRole::Master);
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(0.0));
        $this->carryClaim($collector);
        $pageSnapshot = $this->carryPortion($pages);

        $claim = new DaemonPictureWatchSignalData(1);
        $collector->onSignalAgent(
            new AgentSignalData(data: DaemonPictureWatchSignalData::fromArray($claim->toArray())),
            'agent/hilos_status',
            HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH,
        );
        $snapshots = $this->drain();
        self::assertCount(1, $snapshots);
        self::assertSame(HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION, $snapshots[0]->signalName->getName());
        $statusSnapshot = DaemonClusterPicturePortionSignalData::fromArray($snapshots[0]->data->data->toArray());
        self::assertSame($pageSnapshot->toArray(), $statusSnapshot->toArray(), 'Response name adds no fields to either DTO');
        self::assertSame(['snapshot', 'nodes'], array_keys($statusSnapshot->toArray()));
        self::assertSame(['nodeId', 'name', 'online', 'receivedAt', 'picture'], array_keys($statusSnapshot->toArray()['nodes'][0]));

        $this->report($collector, 'n1', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(0.6));
        $portions = $this->drain();
        self::assertCount(2, $portions);
        self::assertSame([
            HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION,
            HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION,
        ], array_map(static fn (SignalDTO $frame): string => $frame->signalName->getName(), $portions));
        foreach ($portions as $frame) {
            $portion = DaemonClusterPicturePortionSignalData::fromArray($frame->data->data->toArray());
            self::assertFalse($portion->snapshot);
            self::assertSame(NodeRole::Slave, $portion->nodes[0]->slot->picture->role);
        }
        $pages->onSignalAgent(new AgentSignalData(data: DaemonClusterPicturePortionSignalData::fromArray(
            $portions[0]->data->data->toArray(),
        )), 'agent/hilos_daemon_collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
        self::assertSame(NodeRole::Slave, ClusterDaemonPictureMirror::picture()->node('n1')->slot->picture->role);

        ClusterDaemonPictureMirror::removeViewer('ak');
        $pages->tickAt($this->at(1.0));
        $this->carryClaim($collector);
        $this->report($collector, 'n2', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(1.2));
        $onlyStatus = $this->drain();
        self::assertCount(1, $onlyStatus);
        self::assertSame(HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION, $onlyStatus[0]->signalName->getName());
    }

    public function testIntegrationsReceivesStringKeyPresenceAndWaitsForAReportAfterReconnect(): void
    {
        Hilos::$rt = new DaemonPictureFanOutRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $this->publishNode('n1', true);
        $this->publishNode('n2', true);
        $collector = $this->collector();
        $index = new DaemonPictureFanOutIndexAgent();

        $secret = 'sample-service-secret';
        $set = $this->environmentSummary('n1', $secret, EnvSource::PROCESS);
        $empty = $this->environmentSummary('n2', '', EnvSource::EXAMPLE);
        $nodeWire = $this->report($collector, 'n1', NodeRole::Master, $set)->toArray();
        $this->report($collector, 'n2', NodeRole::Master, $this->environmentSummary('n2', '0', EnvSource::ENV_FILE));
        self::assertSame(['SERVICE_SECRET'], $nodeWire['environment']['nonEmptyStringKeys']);
        self::assertStringNotContainsString($secret, json_encode($nodeWire, JSON_THROW_ON_ERROR));

        $this->sendIntegrationsWatch($collector, $index, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => ['SERVICE_SECRET'], 'n2' => ['SERVICE_SECRET']]);

        $this->report($collector, 'n2', NodeRole::Master, $empty);
        $collector->fanOutIfDue($this->at(0.6));
        $this->assertIntegrationsPortion($index, false, ['n2' => []]);
        $this->report($collector, 'n1', NodeRole::Master, $this->environmentSummary('n1', '', EnvSource::PROCESS));
        $collector->fanOutIfDue($this->at(1.2));
        $this->assertIntegrationsPortion($index, false, ['n1' => []]);
        $this->sendIntegrationsWatch($collector, $index, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => [], 'n2' => []]);

        $this->report($collector, 'n1', NodeRole::Master, $set);
        $collector->fanOutIfDue($this->at(1.8));
        $this->assertIntegrationsPortion($index, false, ['n1' => ['SERVICE_SECRET']]);
        $this->publishNode('n1', false);
        $collector->fanOutIfDue($this->at(2.4));
        $this->assertIntegrationsPortion($index, false, ['n1' => null]);
        $this->publishNode('n1', true);
        $collector->fanOutIfDue($this->at(3.0));
        $this->assertIntegrationsPortion($index, false, ['n1' => null]);
        $this->report($collector, 'n1', NodeRole::Master, $set);
        $collector->fanOutIfDue($this->at(3.6));
        $this->assertIntegrationsPortion($index, false, ['n1' => ['SERVICE_SECRET']]);

        $this->publishNode('n1', false);
        $collector->onSignalRtSyncUpdated(
            new RtSyncUpdatedSignalData(HilosClusterNode::RT_COLLECTION, 'n1', [HilosClusterNode::online => false]),
            SignalSource::RT,
            SignalConstants::RT_SYNC_UPDATED,
        );
        $this->publishNode('n1', true);
        $this->publishNode('n3', true);
        $this->publishNode('n4', true);
        $oldSummary = new NodeEnvironmentSummary(0, 0, 0, 0, 0, []);
        $oldWire = $this->report($collector, 'n3', NodeRole::Master, $oldSummary)->toArray();
        self::assertArrayNotHasKey('nonEmptyStringKeys', $oldWire['environment']);
        $collector->fanOutIfDue($this->at(4.2));
        $this->assertIntegrationsPortion($index, false, ['n1' => null, 'n3' => null, 'n4' => null]);

        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(4.8));
        $this->carryClaim($collector);
        $nested = $this->carryPortion($pages)->toArray()['nodes'];
        self::assertSame(['SERVICE_SECRET'], $nested[0]['picture']['environment']['nonEmptyStringKeys']);
        self::assertSame([], $nested[1]['picture']['environment']['nonEmptyStringKeys']);
        self::assertArrayNotHasKey('nonEmptyStringKeys', $nested[2]['picture']['environment']);
    }

    public function testIntegrationsLeaseClosesAndReopensIndependentlyOfDaemonAndStatus(): void
    {
        $collector = $this->collector();
        $index = new DaemonPictureFanOutIndexAgent();
        $this->sendIntegrationsWatch($collector, $index, 1);
        $this->assertIntegrationsPortion($index, true, []);

        $this->report($collector, 'n1', NodeRole::Master);
        $collector->fanOutIfDue($this->at(0.6));
        $this->assertIntegrationsPortion($index, false, ['n1' => null]);
        $this->sendIntegrationsWatch($collector, $index, 0);
        $this->report($collector, 'n2', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(1.2));
        self::assertSame([], $this->drain());

        $this->sendIntegrationsWatch($collector, $index, 2);
        $this->assertIntegrationsPortion($index, true, ['n1' => null, 'n2' => null]);
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(1.8));
        $this->carryClaim($collector);
        $this->carryPortion($pages);
        $collector->onSignalAgent(
            AgentSignalData::fromArray(new AgentSignalData(data: new DaemonPictureWatchSignalData(1))->toArray()),
            'agent/' . HilosAgentType::HILOS_STATUS,
            HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH,
        );
        $status = $this->drain();
        self::assertCount(1, $status);
        self::assertSame(HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION, $status[0]->signalName->getName());

        $this->sendIntegrationsWatch($collector, $index, 0);
        $this->report($collector, 'n3', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(2.4));
        self::assertSame([
            HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION,
            HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION,
        ], array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $this->drain()));

        $this->sendIntegrationsWatch($collector, $index, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => null, 'n2' => null, 'n3' => null]);
        $this->report($collector, 'n4', NodeRole::Slave);
        $collector->fanOutIfDue($this->at(91.0));
        self::assertSame([], $this->drain());
    }

    public function testIndexProjectsTheWholeRosterAndUpdatesOnlyReportedSlots(): void
    {
        Hilos::$rt = new DaemonPictureFanOutRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $this->publishNode('n1', true);
        $this->publishNode('n2', true);
        $collector = $this->collector();
        $index = $this->clusteredIndex();
        $index->watchIntegrationsPage('ak', HilosPageConstants::HILOS_INTEGRATIONS);
        $secret = $this->environmentSummary('n1', 'ordinary-test-secret', EnvSource::PROCESS);
        $empty = $this->environmentSummary('n2', '', EnvSource::PROCESS);
        $this->report($collector, 'n1', NodeRole::Master, $secret);
        $this->report($collector, 'n2', NodeRole::Slave, $secret);

        $index->tickAt($this->at(0.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => ['SERVICE_SECRET'], 'n2' => ['SERVICE_SECRET']]);
        $this->assertKeyPresence(2, 2, 0);

        $this->report($collector, 'n2', NodeRole::Slave, $empty);
        $collector->fanOutIfDue($this->at(0.6));
        $this->assertIntegrationsPortion($index, false, ['n2' => []]);
        $this->assertKeyPresence(1, 2, 0);
        $this->report($collector, 'n1', NodeRole::Master, $empty);
        $collector->fanOutIfDue($this->at(1.2));
        $this->assertIntegrationsPortion($index, false, ['n1' => []]);
        $this->assertKeyPresence(0, 2, 0);

        $this->report($collector, 'n2', NodeRole::Slave, new NodeEnvironmentSummary(0, 0, 0, 0, 0, []));
        $collector->fanOutIfDue($this->at(1.8));
        $this->assertIntegrationsPortion($index, false, ['n2' => null]);
        $this->assertKeyPresence(0, 2, 1);
        $this->report($collector, 'n2', NodeRole::Slave, $secret);
        $collector->fanOutIfDue($this->at(2.4));
        $this->assertIntegrationsPortion($index, false, ['n2' => ['SERVICE_SECRET']]);
        $this->assertKeyPresence(1, 2, 0);
    }

    public function testIndexRenewsItsOwnLeaseAndDiscardsPicturesWhenInterestEnds(): void
    {
        $collector = $this->collector();
        $index = $this->clusteredIndex();
        $key = 'ak';
        $overview = HilosPageConstants::HILOS_INTEGRATIONS;
        $secrets = HilosPageConstants::HILOS_INTEGRATIONS_SECRETS;
        $index->watchIntegrationsPage($key, $overview);
        $index->watchIntegrationsPage($key, $secrets);
        $index->unwatchIntegrationsPage($key, $overview);
        $index->tickAt($this->at(0.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->drain(); // The first snapshot did not arrive.

        $this->report($collector, 'n1', NodeRole::Master);
        $collector->fanOutIfDue($this->at(0.6));
        $this->assertIntegrationsPortion($index, false, ['n1' => null]);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        self::assertSame('pending', ClusterServiceKeyPresence::picture()->coverage());
        $index->tickAt($this->at(0.9));
        self::assertSame([], $this->drain());

        $index->tickAt($this->at(1.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => null]);
        $index->tickAt($this->at(30.9));
        self::assertSame([], $this->drain());
        $index->tickAt($this->at(31.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => null]);

        $index->onSignalConnectionClose(new WebSocketCloseSignalDTO(acceptKey: $key), 'ws', SignalTypeConstants::CONNECTION_CLOSE);
        $this->carryIntegrationsClaim($collector, 0);
        $late = new IntegrationsEnvPortionSignalData(true, [new IntegrationsEnvNodePresence('n1', [])]);
        $index->onSignalAgent(new AgentSignalData($late), 'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);

        $index->watchIntegrationsPage($key, $overview);
        $index->tickAt($this->at(31.1));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n1' => null]);
        $index->onStop();
        $this->carryIntegrationsClaim($collector, 0);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
    }

    public function testIndexReleasesTheDepartedNodesViewersFromTheMembershipRoster(): void
    {
        Hilos::$rt = new DaemonPictureFanOutRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $collector = $this->collector();
        $index = $this->clusteredIndex(failoverGraceMs: 8000);
        $remote = ClusterAcceptKey::compose('n2', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH));
        $other = ClusterAcceptKey::compose('n3', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $page = HilosPageConstants::HILOS_INTEGRATIONS;
        $this->publishNode('n2', true);
        $this->publishNode('n3', true);
        $index->watchIntegrationsPage($remote, $page);
        $index->tickAt($this->at(1.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n2' => null, 'n3' => null]);

        RtStaleness::mark(HilosClusterNode::RT_COLLECTION, ['n2'], $this->at(2.0));
        try {
            $this->publishNode('n2', false, $this->at(2.0));
            $index->tickAt($this->at(3.0));
            self::assertSame([], $this->drain());
            self::assertTrue(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
            $this->publishNode('n2', true, $this->at(4.0));
        } finally {
            RtStaleness::clear(HilosClusterNode::RT_COLLECTION, ['n2']);
        }

        $index->watchIntegrationsPage($other, $page);
        $index->tickAt($this->at(5.0));
        $this->carryIntegrationsClaim($collector, 2);
        $this->assertIntegrationsPortion($index, true, ['n2' => null, 'n3' => null]);
        $this->publishNode('n3', false, $this->at(6.0));
        $index->tickAt($this->at(14.0));
        $this->carryIntegrationsClaim($collector, 1);
        $this->assertIntegrationsPortion($index, true, ['n2' => null, 'n3' => null]);

        $index->onSignalConnectionClose(new WebSocketCloseSignalDTO(acceptKey: $other), 'ws', SignalTypeConstants::CONNECTION_CLOSE);
        self::assertSame([], $this->drain());
        RtStaleness::mark(HilosClusterNode::RT_COLLECTION, ['n2'], $this->at(15.0));
        try {
            $this->publishNode('n2', false, $this->at(15.0));
            $index->tickAt($this->at(22.9));
            self::assertSame([], $this->drain());
            self::assertTrue(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
            $index->tickAt($this->at(23.0));
            $this->carryIntegrationsClaim($collector, 0);
            self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
        } finally {
            RtStaleness::clear(HilosClusterNode::RT_COLLECTION, ['n2']);
        }
        $index->tickAt($this->at(38.0));
        self::assertSame([], $this->drain());
    }

    public function testMasterRosterReachesNodeCollectorAndMirrorAsOneWholeSlot(): void
    {
        $node = new DaemonNodeAgent();
        $node->onStart();
        $this->drain(); // The first base report is lost; the new whole report repairs it.
        $roster = new DaemonProcessRoster([
            new DaemonWorkerPicture(1, 'regular', 101, 4096, [new DaemonAgentPicture('a', 'node', 'node')]),
        ], [], 1);
        $master = new DaemonMasterProcessRosterSignalData('standalone', $roster);
        $node->onSignalAgent(
            new AgentSignalData(data: DaemonMasterProcessRosterSignalData::fromArray($master->toArray())),
            SignalSource::DAEMON,
            HilosSignalConstants::DAEMON_MASTER_PROCESS_ROSTER,
        );
        $cron = new DaemonMasterCronSignalData('standalone', null, [
            new DaemonCronRuleReport('daily', '0 3 * * *', 123000),
        ]);
        $node->onSignalAgent(
            new AgentSignalData(data: DaemonMasterCronSignalData::fromArray($cron->toArray())),
            SignalSource::DAEMON,
            HilosSignalConstants::DAEMON_MASTER_CRON,
        );
        $node->reportIfDue($this->at(6.0));
        $reports = $this->drain();
        self::assertCount(1, $reports);
        $nodeFrame = $reports[0]->data?->data;
        self::assertInstanceOf(DaemonNodePictureSignalData::class, $nodeFrame);

        $collector = $this->collector();
        $collector->onSignalAgent(
            new AgentSignalData(data: DaemonNodePictureSignalData::fromArray($nodeFrame->toArray())),
            'agent/hilos_daemon_node',
            HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT,
        );
        $pages = new DaemonPictureFanOutProbeAgent();
        ClusterDaemonPictureMirror::addViewer('ak');
        $pages->tickAt($this->at(6.1));
        $this->carryClaim($collector);
        $this->carryPortion($pages);

        $mirrorRoster = ClusterDaemonPictureMirror::picture()?->node('standalone')?->slot?->picture->processes;
        self::assertEquals($roster, $mirrorRoster);
        self::assertSame(1, $mirrorRoster?->workerRestarts24h);
        self::assertSame(
            'daily',
            ClusterDaemonPictureMirror::picture()?->node('standalone')?->slot?->picture->cron?->rules[0]->name,
        );
    }

    private function collector(): DaemonCollectorAgent
    {
        $agent = new DaemonCollectorAgent();
        $agent->onStart();

        return $agent;
    }

    private function report(
        DaemonCollectorAgent $collector,
        string $nodeId,
        NodeRole $role,
        ?NodeEnvironmentSummary $environment = null,
    ): DaemonNodePictureSignalData {
        $wire = new DaemonNodePictureSignalData(new NodeDaemonPicture($nodeId, $role, 10, environment: $environment));
        $collector->onSignalAgent(
            AgentSignalData::fromArray(new AgentSignalData(data: $wire)->toArray()),
            'agent/hilos_daemon_node',
            HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT,
        );

        return $wire;
    }

    private function publishNode(string $nodeId, bool $online, ?float $at = null): void
    {
        Hilos::$rt->hilosClusterNodes->actions->publish(
            $nodeId, 'Node ' . $nodeId, NodeRole::Master->value, [], null, $online, $at ?? $this->startedAt,
        );
        $this->drain();
    }

    private function environmentSummary(string $nodeId, string $value, EnvSource $source): NodeEnvironmentSummary
    {
        return new NodeEnvironmentReading($nodeId, 10, [
            new NodeEnvironmentKey(
                'SERVICE_SECRET',
                EnvCatalogConstants::TYPE_STRING,
                false,
                false,
                true,
                false,
                false,
                new EnvResolution($source, $value),
                null,
            ),
            new NodeEnvironmentKey(
                'REQUEST_LIMIT',
                EnvCatalogConstants::TYPE_INTEGER,
                false,
                false,
                false,
                false,
                true,
                new EnvResolution(EnvSource::PROCESS, 1),
                null,
            ),
        ], [])->summary();
    }

    private function clusteredIndex(int $failoverGraceMs = 8000): DaemonPictureFanOutIndexAgent
    {
        Hilos::$cluster = new ClusterContext();
        $env = $this->getMockBuilder(EnvAccessor::class)->onlyMethods(['effectiveValueFor'])->getMock();
        $env->method('effectiveValueFor')->willReturnMap([
            [EnvConstants::CLUSTER_ENABLED->name, true],
            [EnvConstants::CLUSTER_FAILOVER_GRACE_MS->name, $failoverGraceMs],
        ]);
        Hilos::$env = $env;

        return new DaemonPictureFanOutIndexAgent();
    }

    private function assertKeyPresence(int $set, int $total, int $unanswered): void
    {
        $row = new ServiceKeyRow('service', 'Secret', 'Service', null, ServiceKeySource::NONE, 'SERVICE_SECRET');
        self::assertSame([
            'state' => 'ready',
            'setNodes' => $set,
            'totalNodes' => $total,
            'unansweredNodes' => $unanswered,
        ], ClusterServiceKeyPresence::picture()->presenceFor($row)?->toArray());
    }

    private function sendIntegrationsWatch(DaemonCollectorAgent $collector, DaemonPictureFanOutIndexAgent $index, int $viewers): void
    {
        $index->sendToAgent(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, new DaemonPictureWatchSignalData($viewers));
        $this->carryIntegrationsClaim($collector, $viewers);
    }

    private function carryIntegrationsClaim(DaemonCollectorAgent $collector, int $viewers): void
    {
        $signals = $this->drain();
        self::assertCount(1, $signals);
        $signal = SignalDTO::fromArray($signals[0]->toArray());
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $signal->signalName->getName());
        self::assertSame(HilosAgentType::HILOS_INDEX, $signal->signalSource->getType());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertInstanceOf(DaemonPictureWatchSignalData::class, $signal->data->data);
        self::assertSame($viewers, $signal->data->data->viewers);
        $collector->onSignalAgent($signal->data, 'agent/' . HilosAgentType::HILOS_INDEX, $signal->signalName->getName());
    }

    /** @param array<string, ?list<string>> $expected Exact presence per node in wire order */
    private function assertIntegrationsPortion(DaemonPictureFanOutIndexAgent $index, bool $snapshot, array $expected): void
    {
        $signals = $this->drain();
        self::assertCount(1, $signals);
        $signal = SignalDTO::fromArray($signals[0]->toArray());
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_PORTION, $signal->signalName->getName());
        self::assertSame(HilosAgentType::HILOS_DAEMON_COLLECTOR, $signal->signalSource->getType());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertInstanceOf(IntegrationsEnvPortionSignalData::class, $signal->data->data);
        $index->onSignalAgent($signal->data, 'agent/' . HilosAgentType::HILOS_DAEMON_COLLECTOR, $signal->signalName->getName());
        self::assertSame([
            'snapshot' => $snapshot,
            'nodes' => array_map(static fn (string $nodeId, ?array $keys): array => [
                'nodeId' => $nodeId, 'nonEmptyStringKeys' => $keys,
            ], array_keys($expected), array_values($expected)),
        ], $signal->data->data->toArray());
    }

    private function carryClaim(DaemonCollectorAgent $collector): int
    {
        $signals = $this->drain();
        foreach ($signals as $signal) {
            self::assertSame(HilosSignalConstants::DAEMON_PICTURE_WATCH, $signal->signalName->getName());
            $wire = $signal->data?->data;
            self::assertInstanceOf(DaemonPictureWatchSignalData::class, $wire);
            $collector->onSignalAgent(
                new AgentSignalData(data: DaemonPictureWatchSignalData::fromArray($wire->toArray())),
                'agent/hilos_daemon',
                HilosSignalConstants::DAEMON_PICTURE_WATCH,
            );
        }

        return count($signals);
    }

    private function carryPortion(DaemonPictureFanOutProbeAgent $pages): DaemonClusterPicturePortionSignalData
    {
        $signals = $this->drain();
        self::assertCount(1, $signals);
        self::assertSame(HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION, $signals[0]->signalName->getName());
        $wire = $signals[0]->data?->data;
        self::assertInstanceOf(DaemonClusterPicturePortionSignalData::class, $wire);
        $frame = DaemonClusterPicturePortionSignalData::fromArray($wire->toArray());
        $pages->onSignalAgent(
            new AgentSignalData(data: $frame),
            'agent/hilos_daemon_collector',
            HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION,
        );

        return $frame;
    }

    /** @return list<SignalDTO> Queued frames */
    private function drain(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    private function at(float $seconds): float
    {
        return $this->startedAt + $seconds;
    }
}

/** Public clock seam for the Daemon page agent's claim interval. */
final class DaemonPictureFanOutProbeAgent extends AbstractHilosDaemonAgent
{
    public function tickAt(float $now): void
    {
        $this->watchIfDue($now);
    }
}

/** Receives the typed Integrations portion on the existing index agent route. */
final class DaemonPictureFanOutIndexAgent extends AbstractHilosIndexAgent
{
    public function tickAt(float $now): void
    {
        $this->watchIntegrationsIfDue($now);
    }
}

/** Runtime context carrying the cluster roster for picture fan-out tests. */
final class DaemonPictureFanOutRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
