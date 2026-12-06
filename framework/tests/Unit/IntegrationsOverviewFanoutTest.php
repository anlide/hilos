<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Agent\Hilos\DaemonCollectorAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestAgentManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DaemonPageViewerTest.php';
require_once __DIR__ . '/Socket/WebSocket/DaemonManagerDeliveryTest.php';

/** Integrations shares the ordinary page lifecycle and publishes its leased picture to served viewers. */
final class IntegrationsOverviewFanoutTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private string $previousHilosClass;
    private ?ClusterContext $previousCluster;
    private ?RtContext $previousRt;
    private int $executionFrame;
    private IntegrationsOverviewFanoutBrowser $browser;
    private IntegrationsOverviewFanoutWorker $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousHilosClass = Hilos::appClass();
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;
        $this->executionFrame = ExecutionContext::push(new ExecutionFrame());
        Hilos::$cluster = null;
        Hilos::$db = null;
        Hilos::$env = new IntegrationsOverviewFanoutEnv();
        $this->browser = new IntegrationsOverviewFanoutBrowser();
        IntegrationsOverviewFanoutHilos::initBrowser($this->browser);
        $this->worker = new IntegrationsOverviewFanoutWorker(1);
        $this->browser->bindPageResender($this->worker);
        $this->subscribe();
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        ExecutionContext::pop($this->executionFrame);
        foreach (ClusterServiceKeyPresence::viewerKeys() as $acceptKey) {
            ClusterServiceKeyPresence::removeViewer($acceptKey);
        }
        ClusterServiceKeyPresence::forget();
        $this->previousHilosClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testAnOAuthProviderFactResendsTheWholeOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::oauthProviders, 'google', []));
        $this->flush();
        $this->assertOverview();
        $this->flush();
        self::assertSame([], $this->frames());
    }

    public function testAForeignCollectionDoesNotResendTheOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::locales, '1', []));
        $this->flush();
        self::assertSame([], $this->frames());
    }

    public function testOnlyAWholeAnswerStartsTheLeaseAndViewerReceivesChangedCoverage(): void
    {
        Hilos::$cluster = new ClusterContext();
        $agent = $this->worker->index;
        $agent->onTick();
        self::assertSame([], $this->frames());

        $this->browser->admin = false;
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', [], true);
        self::assertCount(1, $this->frames());
        $agent->onTick();
        self::assertSame([], $this->frames());

        $this->browser->viewer = true;
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', []);
        $this->assertCoverage(0, 0, 'pending', whole: true);
        $agent->onTick();
        $this->assertWatch(1);

        $page = AbstractHilosIntegrationsPage::PAGE;
        $mirror = Hilos::$sr->pageSubscription('overview');
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($agent->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION),
            new SignalName($page),
            new WebSocketPageUpdateSubscriptionSignalDTO('overview', $page),
        )));
        self::assertNotSame($mirror, Hilos::$sr->pageSubscription('overview'));

        $nodes = [
            new IntegrationsEnvNodePresence('a', [EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name]),
            new IntegrationsEnvNodePresence('b', []),
            new IntegrationsEnvNodePresence('c', null),
        ];
        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(0, 1, 'partial');

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        self::assertSame([], $this->frames());
        $this->worker->resendPage(AbstractHilosIntegrationsPage::PAGE, 'overview', []);
        $this->assertCoverage(0, 1, 'partial', whole: true);

        Hilos::$sr->markPageDeliveryFailure('overview');
        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(0, 1, 'partial', whole: true);
        self::assertFalse(Hilos::$sr->hasPageDeliveryFailure('overview'));

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(false, [new IntegrationsEnvNodePresence('c', [])])),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        $this->flush();
        $this->assertCoverage(2, 1, 'complete');

        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($agent->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
            new SignalName($page),
            new WebSocketPageUnsubscribeSignalDTO('overview'),
        )));
        self::assertSame([], $this->frames());
        $agent->onTick();
        $this->assertWatch(0);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);

        $agent->onSignalAgent(new AgentSignalData(new IntegrationsEnvPortionSignalData(true, $nodes)),
            'collector', HilosSignalConstants::INTEGRATIONS_ENV_PORTION);
        self::assertFalse(ClusterServiceKeyPresence::picture()->hasFullSnapshot);
    }

    public function testLeavingTheSectionOnTheSameIndexAndClosingTheLastSocketReleaseTheLease(): void
    {
        Hilos::$cluster = new ClusterContext();
        $agent = $this->worker->index;
        $this->subscribeThroughWorker('overview', HilosPageConstants::HILOS_INTEGRATIONS);
        $this->subscribeThroughWorker('other', HilosPageConstants::HILOS_INTEGRATIONS_SECRETS);
        $this->assertSubscriptionsAnswered([
            HilosPageConstants::HILOS_INTEGRATIONS,
            HilosPageConstants::HILOS_INTEGRATIONS_SECRETS,
        ]);
        $agent->onTick();
        $this->assertWatch(2);

        $this->subscribeThroughWorker('overview', HilosPageConstants::HILOS_DASHBOARD);
        $this->assertSubscriptionsAnswered([HilosPageConstants::HILOS_DASHBOARD]);
        $agent->onTick();
        $this->assertWatch(1);

        $this->closeThroughWorker('other');
        self::assertSame([], $this->frames());
        $agent->onTick();
        $this->assertWatch(0);
    }

    public function testCollectorChangesReachAnOpenOverviewWhileAnotherAwaitsItsFirstWholeAnswer(): void
    {
        Hilos::$cluster = new ClusterContext();
        $page = HilosPageConstants::HILOS_INTEGRATIONS;
        $this->subscribeThroughWorker('overview', $page);
        $this->assertSubscriptionsAnswered([$page]);
        $this->worker->index->onTick();
        $this->assertWatch(1);

        $this->browser->pendingAcceptKey = 'later';
        $this->subscribeThroughWorker('later', $page);
        self::assertSame(['overview'], ClusterServiceKeyPresence::viewerKeys());

        // The identity and collector portion are read before the worker sweeps its deferred frames.
        $this->browser->pendingAcceptKey = null;
        $this->worker->index->onSignalAgent(
            new AgentSignalData(new IntegrationsEnvPortionSignalData(true, [new IntegrationsEnvNodePresence('a', [])])),
            'collector',
            HilosSignalConstants::INTEGRATIONS_ENV_PORTION,
        );
        $this->flush();
        $this->worker->indexPages->releasePendingFrames();

        $answers = [];
        foreach ($this->frames(ignoreSubscriptionTransport: true) as $frame) {
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
            $data = $frame->data->data->payload->data;
            $answers[] = [
                $frame->data->targetAcceptKey,
                isset($data[PageCatalogConstants::WIRE_PAGE_LABEL]),
                $data[HilosIntegrationsOverviewData::DATA][HilosIntegrationsOverviewData::SERVICE_KEYS][HilosIntegrationsOverviewData::ENV_COVERAGE],
            ];
        }
        self::assertSame([['overview', false, 'complete'], ['later', true, 'complete']], $answers);
        self::assertSame(['overview', 'later'], ClusterServiceKeyPresence::viewerKeys());
        $this->worker->index->onTick();
        $this->assertWatch(2);
    }

    public function testGoingToTheDashboardWhileIdentityIsPendingLeavesNoIntegrationsViewer(): void
    {
        Hilos::$cluster = new ClusterContext();
        $this->browser->pendingAcceptKey = 'overview';
        $this->subscribeThroughWorker('overview', HilosPageConstants::HILOS_INTEGRATIONS, 'overview:1');
        $this->subscribeThroughWorker('overview', HilosPageConstants::HILOS_DASHBOARD, 'overview:2');
        self::assertSame([], $this->frames(ignoreSubscriptionTransport: true));

        $this->browser->pendingAcceptKey = null;
        $this->worker->indexPages->releasePendingFrames();
        $viewerKeys = ClusterServiceKeyPresence::viewerKeys();
        $this->worker->index->onTick();
        self::assertSame([], $viewerKeys);
        $this->assertSubscriptionsAnswered([HilosPageConstants::HILOS_DASHBOARD]);
    }

    public function testResubscribingToTheSamePageWhileIdentityIsPendingAnswersOnlyTheNewSubscription(): void
    {
        Hilos::$cluster = new ClusterContext();
        $page = HilosPageConstants::HILOS_INTEGRATIONS;
        $this->browser->pendingAcceptKey = 'overview';
        $this->subscribeThroughWorker('overview', $page, 'overview:1');
        $this->subscribeThroughWorker('overview', $page, 'overview:2');
        self::assertSame([], $this->frames(ignoreSubscriptionTransport: true));

        $this->browser->pendingAcceptKey = null;
        $this->worker->indexPages->releasePendingFrames();
        $this->assertSubscriptionsAnswered([$page]);
        $this->worker->index->onTick();
        $this->assertWatch(1);
    }

    /** @param bool $wait Whether each ordinary subscribe waits for the connection identity */
    #[TestWith([false], 'direct')]
    #[TestWith([true], 'resumed')]
    public function testFullAnswersFollowTheirSocketSubscription(bool $wait): void
    {
        $workerRouter = Hilos::$sr;
        $workerEnv = Hilos::$env;
        $masterEnv = new EnvAccessor();
        Hilos::$env = $masterEnv;
        $master = new DeliveryTestManager();
        $masterRouter = Hilos::$sr;
        $server = new DeliveryTestServer();
        $master->registerServer($server);
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $client = new DeliveryTestClient($pair[0]);
        $server->attach($client);
        $browser = new PlainSocketTransport($pair[1]);
        $page = HilosPageConstants::HILOS_INTEGRATIONS;

        try {
            $open = function () use ($client, $page, $masterRouter, $workerRouter, $masterEnv, $workerEnv, $wait): array {
                Hilos::$sr = $masterRouter;
                Hilos::$env = $masterEnv;
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $request = $masterRouter->getNextQueuedSignal();
                self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $request?->data);

                Hilos::$sr = $workerRouter;
                Hilos::$env = $workerEnv;
                $this->browser->pendingAcceptKey = $wait ? $client->acceptKey : null;
                $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($this->worker->index->getId(), $request));
                if ($wait) {
                    self::assertSame([], $this->frames(ignoreSubscriptionTransport: true));
                    $this->browser->pendingAcceptKey = null;
                    $this->worker->indexPages->releasePendingFrames();
                }
                $frames = array_values(array_filter(
                    $this->frames(),
                    static fn (SignalDTO $frame): bool => $frame->signalName->getName() !== SignalTypeConstants::RT_STALENESS,
                ));
                self::assertSame([SignalTypeConstants::PAGE_RESPONSE, SignalConstants::DELIVERY_COMPLETE], array_map(
                    static fn (SignalDTO $frame): string => $frame->signalName->getName(),
                    $frames,
                ));

                return [$request->data->deliveryId, ...$frames];
            };

            [$previousId, $previous, $previousCompletion] = $open();
            [$currentId, $current, $currentCompletion] = $open();
            self::assertNotSame($previousId, $currentId);
            $workerRouter->markPageDeliveryFailure($client->acceptKey);
            $this->browser->resendPageWhole($page, $client->acceptKey);
            $resends = $this->frames();
            self::assertCount(1, $resends);
            self::assertFalse($workerRouter->hasPageDeliveryFailure($client->acceptKey));

            Hilos::$sr = $masterRouter;
            Hilos::$env = $masterEnv;
            foreach ([$previous, $previousCompletion, $current, $resends[0]] as $frame) {
                $master->deliverSignalToClient($client->acceptKey, $frame);
            }
            $client->write();
            self::assertSame('', $browser->read(4096));
            self::assertTrue($client->isDeliveryPending($page, $currentId));
            $master->deliverSignalToClient($client->acceptKey, $currentCompletion);
            self::assertFalse($client->isDeliveryPending($page, $currentId));
            $client->write();
            $bytes = $browser->read(4096);
            self::assertIsString($bytes);
            self::assertSame(2, substr_count($bytes, '"type":"page_response"'));
            self::assertStringNotContainsString('deliveryId', $bytes);
            self::assertStringNotContainsString('pageSubscriptionProof', $bytes);

            foreach ([[$previous, $previousId], [$current, $currentId], [$resends[0], $currentId]] as [$frame, $id]) {
                self::assertSame($id, $frame->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
                self::assertNull(PageHandoffIdentity::fromMeta($frame->meta));
            }
        } finally {
            Hilos::$sr = $masterRouter;
            Hilos::$env = $masterEnv;
            $client->close();
            socket_close($pair[1]);
        }
    }

    public function testAViewerClosingBetweenIndexInstancesDoesNotRenewTheLease(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt = new DaemonViewerRtContext();
        Hilos::$rt->configure();
        $roster = Hilos::$rt->connectionsSource();
        $roster->add(DaemonViewerConnection::create('overview', null));
        $this->subscribeThroughWorker('overview', HilosPageConstants::HILOS_INTEGRATIONS, 'overview:1');
        $this->assertSubscriptionsAnswered([HilosPageConstants::HILOS_INTEGRATIONS]);
        $this->worker->index->onTick();
        $this->assertWatch(1);

        $agentId = $this->worker->index->getId();
        $this->worker->handleDaemonMessage(new AgentStopDTO($agentId, AgentStopDTO::KEEP_RESTART_MIRRORS));
        $this->closeThroughWorker('overview');
        $roster->remove('overview');
        $index = $this->worker->startIndex();
        $index->onTick();

        self::assertSame([], ClusterServiceKeyPresence::viewerKeys());
        self::assertSame([], $this->frames());
    }

    public function testRestartKeepsAnOpenViewerAndTheFirstAnswerCanPrecedeItsRosterRow(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt = new DaemonViewerRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->connectionsSource()->add(DaemonViewerConnection::create('overview', null));
        $page = HilosPageConstants::HILOS_INTEGRATIONS;
        $this->subscribeThroughWorker('overview', $page, 'overview:1');
        $this->assertSubscriptionsAnswered([$page]);
        $this->worker->index->onTick();
        $this->assertWatch(1);

        $this->worker->handleDaemonMessage(new AgentStopDTO($this->worker->index->getId(), AgentStopDTO::KEEP_RESTART_MIRRORS));
        $index = $this->worker->startIndex(['overview']);
        $index->onTick();
        $this->assertWatch(1);

        $this->subscribeThroughWorker('later', $page, 'later:1');
        $this->assertSubscriptionsAnswered([$page]);
        $index->onTick();
        $this->assertWatch(2);
    }

    /** @param list<string> $pages Pages in the complete subscription answers */
    private function assertSubscriptionsAnswered(array $pages): void
    {
        $answered = [];
        foreach ($this->frames(ignoreSubscriptionTransport: true) as $frame) {
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
            self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
            $answered[] = $frame->data->data->pageKey;
        }

        self::assertSame($pages, $answered);
    }

    /** @param int $viewers Expected count in the next lease signal */
    private function assertWatch(int $viewers): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        $watch = $frames[0];
        self::assertSame(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, $watch->signalName->getName());
        self::assertSame($viewers, $watch->data->data->viewers);
        $send = $watch->localSend;
        self::assertNotNull($send);
        $frame = new WorkerAgentMessageDTO($this->worker->index->getId(), $watch, $send->sendId, $send->reportDone);
        new DeliveryTestAgentManager()->handleAgentMessage(WorkerAgentMessageDTO::fromArray($frame->toArray()));
        $accepted = $this->frames();
        self::assertCount(1, $accepted);
        self::assertSame($send->sendId, $accepted[0]->localSend?->sendId);
        self::assertSame($send->reportDone, $accepted[0]->localSend->reportDone);
        self::assertTrue(Hilos::$sr->isSignalApplicable($accepted[0]));
        self::assertSame([HilosAgentType::HILOS_DAEMON_COLLECTOR], array_column(Hilos::$sr->getDestinations($accepted[0]), 'agentType'));
    }

    /**
     * @param int $notSet Expected number of keys absent on all nodes
     * @param int $mixed Expected number of keys with differing presence
     * @param string $coverage Expected coverage state
     * @param bool $whole Whether the response carries the complete page
     */
    private function assertCoverage(int $notSet, int $mixed, string $coverage, bool $whole = false): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]->signalName->getName());
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]->data->data);
        $data = $frames[0]->data->data->payload->data;
        self::assertSame($whole, isset($data[PageCatalogConstants::WIRE_PAGE_LABEL]));
        self::assertSame([
            'count' => 3,
            'notSet' => $notSet,
            'notOnAllNodes' => $mixed,
            'envCoverage' => $coverage,
        ], $data[HilosIntegrationsOverviewData::DATA][HilosIntegrationsOverviewData::SERVICE_KEYS]);
    }

    private function subscribe(): void
    {
        Hilos::$sr->subscribeToPage(
            AbstractHilosIntegrationsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO('overview', AbstractHilosIntegrationsPage::PAGE),
        );
        Hilos::$sr->bindPageAgent(
            'overview',
            AbstractHilosIntegrationsPage::PAGE,
            HilosAgentType::HILOS_INDEX,
            null,
        );
    }

    /**
     * @param string $acceptKey Connection requesting the page
     * @param string $page Page requested from the Index
     * @param ?string $deliveryId Socket subscription generation
     */
    private function subscribeThroughWorker(string $acceptKey, string $page, ?string $deliveryId = null): void
    {
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($this->worker->index->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO($acceptKey, $page, deliveryId: $deliveryId),
        )));
    }

    /** @param string $acceptKey Connection closing */
    private function closeThroughWorker(string $acceptKey): void
    {
        $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($this->worker->index->getId(), new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
            new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            new WebSocketCloseSignalDTO(acceptKey: $acceptKey),
        )));
    }

    private function flush(): void
    {
        self::assertSame([], $this->browser->flushToSignalRouter());
    }

    /**
     * @param bool $ignoreSubscriptionTransport Whether to omit the RT notice and delivery receipt
     * @return list<SignalDTO> Queued frames in delivery order
     */
    private function frames(bool $ignoreSubscriptionTransport = false): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($ignoreSubscriptionTransport
                && in_array($frame->signalName->getName(), [SignalTypeConstants::RT_STALENESS, SignalConstants::DELIVERY_COMPLETE], true)
            ) {
                continue;
            }
            $frames[] = $frame;
        }

        return $frames;
    }

    private function assertOverview(): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame('overview', $frames[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]->data->data);
        $response = $frames[0]->data->data;
        $entry = HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_INTEGRATIONS];
        self::assertSame(AbstractHilosIntegrationsPage::PAGE, $response->pageKey);
        self::assertSame([
            HilosIntegrationsOverviewData::SERVICE_KEYS => [
                HilosIntegrationsOverviewData::COUNT => 3,
                HilosIntegrationsOverviewData::NOT_SET => 3,
            ],
        ], $response->payload->data[HilosIntegrationsOverviewData::DATA]);
        self::assertSame($entry[PageCatalogConstants::CATALOG_ENTRY_LABEL], $response->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Integrations'],
        ], $response->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([], $response->payload->windows);
    }
}

abstract class IntegrationsOverviewFanoutHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => IntegrationsOverviewFanoutIndexAgent::class],
        HilosAgentType::HILOS_DAEMON_COLLECTOR => [AgentRegistryKey::WORKER => DaemonCollectorAgent::class],
    ];

    public const array PAGES = [
        HilosPageConstants::HILOS_INTEGRATIONS => IntegrationsOverviewFanoutPage::class,
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => IntegrationsOverviewFanoutSecretsPage::class,
        HilosPageConstants::HILOS_DASHBOARD => IntegrationsOverviewFanoutDashboardPage::class,
    ];

    public const array PAGE_TABLES = [
        HilosPageConstants::HILOS_INTEGRATIONS_SECRETS => [HilosIntegrationsServiceKeysTable::TABLE => []],
    ];
}

final class IntegrationsOverviewFanoutPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationsOverviewFanoutSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationsOverviewFanoutDashboardPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_DASHBOARD;
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationsOverviewFanoutBrowser extends BrowserContext
{
    public bool $admin = true;
    public bool $viewer = false;
    public ?string $pendingAcceptKey = null;

    /**
     * @param string $acceptKey Connection being judged
     * @return ConnectionIdentity Current fixture identity
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return $this->pendingAcceptKey === $acceptKey ? ConnectionIdentity::pending() : ConnectionIdentity::resolved(1);
    }

    /**
     * @param int $userId Person being judged
     * @return bool Current privilege verdict
     */
    public function isAdmin(int $userId): bool
    {
        return $this->admin;
    }

    /**
     * @param PageAccessLevel $level Access level of the page
     * @param string $acceptKey Subscriber
     * @return bool Current view-mode verdict
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

/** Uses WorkerManager's real serving-agent lookup and execution frame without starting its loop. */
final class IntegrationsOverviewFanoutWorker extends WorkerManager
{
    public IntegrationsOverviewFanoutIndexAgent $index;
    public PageSignalRouter $indexPages;

    /** @return SignalRouter Router bound to this test's topology */
    protected function createSignalRouter(): SignalRouter
    {
        return new IntegrationsOverviewFanoutRouter();
    }

    /** @return AgentManager Holds the index agent without starting the worker loop */
    protected function createAgentManager(): AgentManager
    {
        $manager = new IntegrationsOverviewFanoutAgentManager();
        $this->index = new IntegrationsOverviewFanoutIndexAgent();
        $manager->addAgent($this->index->getId(), $this->index);

        return $manager;
    }

    /**
     * @param AgentInterface $agent Serving library
     * @return PageSignalRouter Real page builder and access verdict
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        assert($agent instanceof PageAgentInterface);

        return $this->indexPages = new PageSignalRouter(
            new HilosPageFactory($agent, IntegrationsOverviewFanoutHilos::class), new ActionRouteConfig(),
        );
    }

    /**
     * @param list<string> $liveAcceptKeys Sockets still open when the worker receives the start request
     * @return IntegrationsOverviewFanoutIndexAgent New serving Index
     */
    public function startIndex(array $liveAcceptKeys = []): IntegrationsOverviewFanoutIndexAgent
    {
        $agentId = $this->index->getId();
        $this->handleDaemonMessage(new AgentStartDTO($agentId, $liveAcceptKeys));
        $agent = $this->agentManager->getAgent($agentId);
        assert($agent instanceof IntegrationsOverviewFanoutIndexAgent);

        return $this->index = $agent;
    }
}

final class IntegrationsOverviewFanoutIndexAgent extends AbstractHilosIndexAgent
{
}

final class IntegrationsOverviewFanoutAgentManager extends AgentManager
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return AgentInterface A fresh index for the worker's restart request
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        if ($agentType === HilosAgentType::HILOS_INDEX) {
            return new IntegrationsOverviewFanoutIndexAgent();
        }

        throw new AgentCreationFailedException($agentType, $agentIndex);
    }
}

final class IntegrationsOverviewFanoutRouter extends SignalRouter
{
    /** @return class-string<Hilos> Current test facade */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class IntegrationsOverviewFanoutEnv extends EnvAccessor
{
    /**
     * @param string $key Environment variable being read
     * @return bool|string Cluster flag or empty key value
     */
    public function effectiveValueFor(string $key): mixed
    {
        return match ($key) {
            EnvConstants::CLUSTER_ENABLED->name => true,
            // external-boundary: the env accessor returns an empty string for an unset optional key
            default => '',
        };
    }
}
