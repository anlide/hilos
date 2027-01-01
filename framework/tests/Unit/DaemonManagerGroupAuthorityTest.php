<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\Daemon\SignalDispatchPhase;
use Hilos\Core\Daemon\SignalDispatchPrefix;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\DTO\TranslatedGroupEdition;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Core\Router\Destination\RemoteClientDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Environment\EnvAccessor;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\Hilos;
use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TranslationPair;
use Hilos\I18n\Weekday;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsCatalog;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use Throwable;
use WeakReference;

require_once __DIR__ . '/HilosConnectionsViewTest.php';
require_once __DIR__ . '/Socket/WebSocket/DaemonManagerDeliveryTest.php';
require_once __DIR__ . '/Socket/WebSocket/WebSocketClientDeliveryTest.php';

/**
 * The selection-to-send window is inside one master pass, shorter than a stand tick.
 * Real worker receipt parsing and peer bytes exercise it in one process without a clock wait.
 */
final class DaemonManagerGroupAuthorityTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?ClusterContext $previousCluster;
    private ?RtContext $previousRt;
    private string $previousApp;
    private const string CONNECTION_OWNER = 'group-authority-connections';
    private const string LANGUAGES_GROUP = AbstractHilosLanguagesGroup::GROUP;
    private GroupAuthorityManager $manager;
    private GroupAuthorityWorkers $workers;
    private WorkerClient $worker;
    /** @var list<Socket> Socket pairs owned by the fixture */
    private array $sockets = [];
    private Socket $workerEnd;
    private PeerServer $peers;
    private PeerLink $link;
    private Socket $peerEnd;
    private GroupAuthorityConsumer $consumer;
    private SignalRouter $mirror;
    private DeliveryTestServer $socketServer;
    private DeliveryTestClient $browser;
    private Socket $browserEnd;
    private WorkerDaemonClient $ipc;
    private bool $legacyAddressedFixture = false;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;
        $this->previousApp = Hilos::appClass();
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = null;
        $this->manager = new GroupAuthorityManager();
        $master = Hilos::$sr;
        $this->consumer = new GroupAuthorityConsumer();
        $this->mirror = Hilos::$sr;
        Hilos::$rt = new BindUserGroupsRtContext();
        Hilos::$rt->configure();
        RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), self::CONNECTION_OWNER);
        ExecutionContext::setCurrentAgentId(self::CONNECTION_OWNER);
        Hilos::$rt->connectionsRegistry()->actions->register('C', null);
        ExecutionContext::setCurrentAgentId(null);
        $this->consumeMirrorSignals();
        Hilos::$sr = $master;
        $roster = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->manager);
        $this->workers = new GroupAuthorityWorkers($roster);
        $this->manager->registerServer($this->workers);
        $this->socketServer = new DeliveryTestServer();
        $this->manager->registerServer($this->socketServer);
        [$browser, $this->browserEnd] = $this->pair();
        $this->browser = new DeliveryTestClient($browser);
        $this->browser->acceptKey = 'C';
        $this->socketServer->attach($this->browser);
        [$local, $this->workerEnd] = $this->pair();
        $this->ipc = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($this->ipc, $this->workerEnd);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($this->ipc, DaemonConnectionState::CONNECTED);
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($this->consumer, $this->ipc);
        $this->worker = new WorkerClient($local, $roster, $this->workers);
        $this->worker->setWorkerIndex(1);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($this->worker, true);
        $agent = new GroupAuthorityAgent();
        $agent->setWorkerClient($this->worker);
        $roster->addAgent(GroupAuthorityAgent::AGENT_TYPE, $agent, 1, false);
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(GroupAuthorityAgent::AGENT_TYPE, GroupAuthorityAgent::AGENT_TYPE));
        $this->peers = new ReflectionClass(PeerServer::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(PeerServer::class, 'localIdentity')->setValue(
            $this->peers, NodeIdentity::of('A', 'A', NodeRole::Master, []),
        );
        new ReflectionProperty(PeerServer::class, 'sessionResendWindowBytes')->setValue(
            $this->peers, Hilos::$env[EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES]->int(),
        );
        [$local, $this->peerEnd] = $this->pair();
        $this->link = $this->attachPeer($local);
    }

    protected function tearDown(): void
    {
        new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($this->manager);
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        ExecutionContext::setCurrentAgentId(null);
        RtTruthSourceRegistry::unregisterAgent(self::CONNECTION_OWNER);
    }

    public function testOnlyTheMatchingLanguageStartsTheWalkAndAFormatChangeDoesNotRepeatIt(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'initial');
        $this->queueStringsAnswer($group, 'initial', 1);
        $this->queueLanguage(2);
        self::assertNull($this->browser->translations()->confirmedRevision);
        self::assertFalse($this->worker->hasPendingWrite());
        $send = function (string $date): void {
            $formats = new LocaleFormats(
                $date, 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX', 'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
            );
            $tab = new TabLanguage(7, 'en', false, 12, 'en-GB', $formats);
            $frame = new HandshakeResponseSignalData(tabLanguage: $tab->toArray(), translationRevision: 2);
            $signal = new SignalDTO(
                new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER), new SignalName('session_answer'),
                new WebSocketSignalData($frame, targetAcceptKey: 'C'),
            );
            Hilos::$sr->queueWorkerSignal(SignalDTO::fromArray($signal->toArray()), null);
            $this->drainScheduler();
        };
        $send('DD/MM/YYYY');
        self::assertSame(2, $this->browser->translations()->confirmedRevision);
        self::assertEquals(new TranslatedGroupRefreshSignalData('C', $group, 4, 'initial', 2, 7, 18), $this->readRefresh()->signal->data->data);
        $this->acceptStringsJoin($target, 'hilos_strings:later', 'later');
        $send('YYYY-MM-DD');
        self::assertFalse($this->worker->hasPendingWrite());
        $this->browser->write();
        $bytes = $this->readBytes($this->browserEnd);
        self::assertStringContainsString('DD/MM/YYYY', $bytes);
        self::assertStringContainsString('YYYY-MM-DD', $bytes);
    }

    public function testConfirmationBetweenPortionsResumesOnlyTheRemainingOriginalJoins(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->applyDecision(3);
        $this->queueLanguage(3);
        foreach (['first', 'second', 'last'] as $name) {
            $this->acceptStringsJoin($target, 'hilos_strings:' . $name, $name);
        }
        $walk = $this->refreshWalk($target);
        self::assertTrue($walk->valid());
        self::assertSame('first', $this->readRefresh()->signal->data->data->groupOperationId);
        $confirmation = $this->manager->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $walk->next();
        self::assertFalse($walk->valid());
        self::assertNotNull($this->browser->translations()->interrupted);
        self::assertFalse($this->worker->hasPendingWrite());
        $this->acceptStringsJoin($target, 'hilos_strings:second', 'replacement');
        $this->acceptStringsJoin($target, 'hilos_strings:later', 'later');
        $confirmation->awaitPeers(false);
        $this->applyDecision(3);
        self::assertNull($this->browser->translations()->interrupted);
        self::assertSame('last', $this->readRefresh()->signal->data->data->groupOperationId);
        self::assertFalse($this->worker->hasPendingWrite());
    }

    public function testARefreshThatCannotBePreparedAtConfirmationRefusesOnlyTheCurrentJoin(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'original');
        $this->queueStringsAnswer($group, 'original', 2);
        $this->browser->write();
        self::assertStringContainsString('"translationRevision":2', $this->readBytes($this->browserEnd));

        $confirmation = $this->manager->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $this->queueLanguage(3);
        $this->browser->write();
        self::assertStringContainsString('"translationRevision":3', $this->readBytes($this->browserEnd));
        self::assertSame(3, $this->browser->translations()->pending?->translationRevision);
        // A producer cleared the language but forgot to clear its previous variant.
        Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([
            SessionViewConnection::translationRevision => 3, SessionViewConnection::languageId => null,
        ]);
        $confirmation->awaitPeers(false);
        $this->manager->noteSignalWorkerFact(null);
        $this->drainScheduler();
        self::assertSame(3, $this->browser->translations()->confirmedRevision);
        self::assertFalse($this->worker->hasPendingWrite());
        self::assertTrue($this->browser->hasPendingWrite());
        $this->browser->write();
        $bytes = $this->readBytes($this->browserEnd);
        self::assertStringContainsString('"type":"subscription_group_error"', $bytes);
        self::assertStringContainsString('"group":"hilos_strings:layout","translationRevision":3,"httpCode":500', $bytes);
        self::assertFalse($this->browser->hasPendingWrite());
        $this->applyDecision(4);
        $this->queueLanguage(4);
        self::assertEquals(new TranslatedGroupRefreshSignalData('C', $group, 4, 'original', 4, null, null), $this->readRefresh()->signal->data->data);
    }

    public function testHandshakeWaitsForItsOwnDecisionAndCatchesUpOneLateFirstAnswer(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'first');
        $this->queueLanguage(null);
        $this->queueLanguage(3);
        $this->queueLanguage(1);
        self::assertNull($this->browser->translations()->confirmedRevision);
        self::assertSame(3, $this->browser->translations()->pending?->translationRevision);
        $confirmation = $this->manager->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $this->applyDecision(3);
        self::assertNull($this->browser->translations()->confirmedRevision);
        $confirmation->awaitPeers(false);
        $this->manager->noteSignalWorkerFact(null);
        $this->drainScheduler();
        self::assertSame(3, $this->browser->translations()->confirmedRevision);
        self::assertFalse($this->worker->hasPendingWrite(), 'The first group response may already carry this decision');
        $this->browser->write();
        $handshakes = $this->readBytes($this->browserEnd);
        self::assertStringContainsString('"translationRevision":3', $handshakes);
        self::assertStringContainsString('"translationRevision":1', $handshakes);

        $this->queueStringsAnswer($group, 'first', 2);
        $delivery = Hilos::$sr->confirmedGroupDestination($target, $group, 4, 'first')->subscription->translations;
        self::assertTrue($delivery->answered);
        self::assertSame(3, $delivery->requestedRevision);
        self::assertTrue($this->worker->hasPendingWrite());
        $request = $this->readRefresh();
        self::assertEquals(new TranslatedGroupRefreshSignalData('C', $group, 4, 'first', 3, null, null), $request->signal->data->data);
        $this->receive(new WorkerAgentSignalOutcomeDTO($request->deliveryId, DeliveryOutcome::Done));
        self::assertFalse($this->browser->hasPendingWrite());
        $this->queueStringsAnswer($group, 'first', 3);
        $this->queueStringsAnswer($group, 'first', 3, refusal: true);
        self::assertSame(3, $delivery->queuedRevision);
        self::assertNull($delivery->deliveredRevision);
        $this->browser->write();
        self::assertSame(3, $delivery->deliveredRevision);
        self::assertSame(1, substr_count($this->readBytes($this->browserEnd), '"translationRevision":3'));
        self::assertFalse($this->browser->hasPendingWrite());

        $this->acceptStringsJoin($target, 'hilos_strings:other', 'other');
        Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::localeId => 14]);
        $this->queueLanguage(3);
        self::assertFalse($this->worker->hasPendingWrite(), 'Equal decision must not walk later joins');
        $this->browser->write();
        $this->readBytes($this->browserEnd);
        $this->applyDecision(4);
        $this->queueLanguage(4);
        $this->worker->write();
        $lines = explode("\n", trim($this->readBytes($this->workerEnd)));
        self::assertCount(2, $lines);
        foreach (['first', 'other'] as $index => $operation) {
            $refresh = WorkerDTO::factoryWorkerDTO($lines[$index]);
            self::assertSame($operation, $refresh->signal->data->data->groupOperationId);
            self::assertSame(4, $refresh->signal->data->data->translationRevision);
        }
    }

    /** @return iterable<string, array{string}> Membership changes before the first byte */
    public static function queuedStringsChanges(): iterable
    {
        foreach (['params', 'replace', 'leave', 'generation', 'revision', 'page', 'close'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param string $change Fact that arrives between packing and the first write */
    #[DataProvider('queuedStringsChanges')]
    public function testNumberedGroupOutcomeChecksTheJoinAndDecisionAtTheFirstByte(string $change): void
    {
        $target = $this->stringsTarget();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'initial');
        $delivery = Hilos::$sr->confirmedGroupDestination($target, $group, 4, 'initial')->subscription->translations;
        $this->queueStringsAnswer($group, 'initial', 2, refusal: true);
        self::assertGreaterThan(0, $this->browser->outboundBytes());
        new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($this->browser);
        self::assertGreaterThan(0, $this->browser->transportBytes());
        self::assertNull($delivery->deliveredRevision);
        if ($change === 'replace') {
            $this->acceptStringsJoin($target, $group, 'new');
        } elseif ($change === 'leave') {
            Hilos::$sr->unsubscribeFromGroup($group, new WebSocketGroupUnsubscribeSignalDTO('C', $group));
        } elseif ($change === 'generation') {
            Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::membershipGeneration => 5]);
        } elseif ($change === 'revision') {
            $this->applyDecision(3);
        } elseif ($change === 'params') {
            Hilos::$sr->updateGroupSubscription($group, new WebSocketGroupUpdateSubscriptionSignalDTO('C', $group, ['mode' => 'compact']));
        } elseif ($change === 'close') {
            $this->browser->markShouldClose();
        } else {
            $this->browser->acceptJson('{"type":"page_subscribe","page":"product","params":{}}');
        }
        $this->browser->write();
        $bytes = $this->readBytes($this->browserEnd);
        if ($change === 'params' || $change === 'page') {
            self::assertSame(2, $delivery->deliveredRevision);
            self::assertStringContainsString('"type":"subscription_group_error"', $bytes);
            self::assertSame(1, substr_count($bytes, '"translationRevision":2'));
        } else {
            self::assertNull($delivery->deliveredRevision);
            self::assertSame('', $bytes);
        }
    }

    public function testGracefulCloseDoesNotWaitForAnUnconfirmedFirstResponse(): void
    {
        $target = $this->stringsTarget();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'pending');
        $this->queueStringsAnswer($group, 'pending', 3);
        $this->browser->write();
        self::assertGreaterThan(0, $this->browser->transportBytes());
        self::assertSame('', $this->readBytes($this->browserEnd));
        $this->browser->closeOnceWritten();
        $this->browser->write();
        self::assertTrue($this->browser->shouldClose());
        self::assertSame('', $this->readBytes($this->browserEnd));
    }

    public function testNewerFirstResponseAndPendingRefreshShareOneOutcomeAfterConfirmation(): void
    {
        $target = $this->stringsTarget();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'same');
        $this->startStringsLibrary();
        $this->queueStringsAnswer($group, 'same', 3);
        $this->browser->write();
        self::assertGreaterThan(0, $this->browser->transportBytes());
        self::assertSame('', $this->readBytes($this->browserEnd));
        $this->applyDecision(3);
        $this->queueLanguage(3);
        self::assertFalse($this->worker->hasPendingWrite());
        $this->browser->write();
        self::assertStringContainsString('"strings":[]', $this->readBytes($this->browserEnd));

        $this->applyDecision(4);
        $this->queueLanguage(4);
        $pending = $this->readRefresh();
        $this->browser->write();
        $this->readBytes($this->browserEnd);
        $this->queueStringsAnswer($group, 'same', 3, refusal: true);
        self::assertFalse($this->browser->hasPendingWrite());
        $this->queueStringsAnswer($group, 'same', 4);
        $this->receive(new WorkerAgentSignalOutcomeDTO($pending->deliveryId, DeliveryOutcome::Expired));
        $this->drainScheduler();
        $this->browser->write();
        $bytes = $this->readBytes($this->browserEnd);
        self::assertStringContainsString('"strings":[]', $bytes);
        self::assertSame(1, substr_count($bytes, '"translationRevision":4'));
        self::assertFalse($this->browser->hasPendingWrite());
    }

    public function testOneUpdateGivesEachTabItsOwnListPreparedOnceAndNeverTheEditions(): void
    {
        $target = $this->stringsTarget();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'answered');
        $this->queueListAnswer('answered', 2, 'first answer');
        self::assertSame(['session_answer', 'group_response#2 first answer'], $this->takeFrames());
        [$second, $secondEnd] = $this->unansweredTab('D', 8);
        [$third, $thirdEnd] = $this->unansweredTab('E', 8);
        $logFile = sys_get_temp_dir() . '/group-authority-' . uniqid() . '.log';
        Logger::setLogFile($logFile);
        try {
            foreach ([new SignalData(['editions' => [['readers' => 'nobody']]]), self::languages('untranslated')] as $content) {
                $this->queueListUpdate($content);
                self::assertSame([[], [], []], [
                    $this->takeFrames(), $this->takeFrames($second, $secondEnd), $this->takeFrames($third, $thirdEnd),
                ]);
            }
            self::assertSame(2, substr_count(
                file_get_contents($logFile), 'Translated group update dropped: hilos_languages_state for hilos_languages',
            ));
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        $encoded = $this->manager->encodedFrames;
        $this->queueLists(['Estados Unidos' => [[null, null], [7, null]], 'USA' => [[7, 18]], 'United States' => [[8, null]]]);
        self::assertSame(2, $this->manager->encodedFrames - $encoded, 'Two tabs of one list and one number share their frame');
        self::assertSame(['hilos_languages_state USA'], $this->takeFrames());
        self::assertSame(['group_response#1 United States'], $this->takeFrames($second, $secondEnd));
        self::assertSame(['group_response#1 United States'], $this->takeFrames($third, $thirdEnd));
    }

    public function testTheListIsTheNumberedAnswerOfADecisionUntilTheTabReceivesItsOutcome(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'list');
        $this->takeFrames();
        $this->queueLists(['before the first answer left' => [[7, 18]]]);
        $this->queueLists(['newest' => [[7, 18]]]);
        $this->queueListAnswer('list', null, 'late without a number');
        $this->queueListAnswer('list', 2, 'late');
        self::assertSame(['group_response#2 newest'], $this->takeFrames());
        $this->queueLists(['replaced in the queue' => [[7, 18]]]);
        $this->queueLists(['next' => [[7, 18]]]);
        self::assertSame(['hilos_languages_state next'], $this->takeFrames());

        $this->applyDecision(3, 8);
        $this->queueLanguage(3, 8);
        self::assertSame(['list#3'], $this->readRequests());
        $this->queueLists(['between the request and its answer' => [[8, null]]]);
        $this->queueListAnswer('list', 3, 'late');
        self::assertSame(['session_answer', 'group_response#3 between the request and its answer'], $this->takeFrames());
        $this->queueLists(['later' => [[8, null]]]);
        self::assertSame(['hilos_languages_state later'], $this->takeFrames());

        $this->applyDecision(4, 8);
        $this->queueLanguage(4, 8);
        self::assertSame(['list#4'], $this->readRequests());
        $this->queueStringsAnswer(self::LANGUAGES_GROUP, 'list', 4, refusal: true);
        self::assertSame(['session_answer', 'subscription_group_error#4'], $this->takeFrames());
        $this->queueLists(['after the refusal' => [[8, null]]]);
        self::assertSame(['hilos_languages_state after the refusal'], $this->takeFrames());
        self::assertSame([], $this->readRequests());
    }

    public function testAJoinWhoseFirstAnswerWasLostGetsTheNextUpdate(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'list');
        $this->queueLanguage(2, 7);
        self::assertSame([], $this->readRequests(), 'The handshake leaves the first answer to the join itself');
        self::assertSame(['session_answer'], $this->takeFrames());
        // The worker that owed the first answer is gone, and nobody else knows about the debt.
        $this->queueLists(['next update' => [[7, 18]]]);
        self::assertSame(['group_response#2 next update'], $this->takeFrames());
        self::assertSame([], $this->readRequests());
    }

    /** @return iterable<string, array{string}> Reasons a tab cannot be given the new list at once */
    public static function unconfirmedReaders(): iterable
    {
        foreach (['decision not reported', 'copy', 'copy twice'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param string $case What the socket master still waits for when the update arrives */
    #[DataProvider('unconfirmedReaders')]
    public function testATabThatCannotBeServedAsksOnceForTheMissedListAfterConfirmation(string $case): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, 'hilos_strings:layout', 'strings');
        $this->queueStringsAnswer('hilos_strings:layout', 'strings', 2);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'answered');
        $this->queueListAnswer('answered', 2, 'first answer');
        self::assertSame(['session_answer', 'group_response#2', 'group_response#2 first answer'], $this->takeFrames());
        // Its own first answer is on the way, and the missed list is no reason to ask for it.
        $this->acceptStringsJoin($target, 'hilos_strings:pending', 'pending');
        $reported = $case !== 'decision not reported';
        [$second, $secondEnd] = $this->unansweredTab('D', 8, $reported);
        $revision = $reported ? 2 : 3;
        $confirmation = $this->manager->rtCopyConfirmation();
        if ($reported) {
            $confirmation->awaitPeers(true);
        } else {
            $this->applyDecision(3, 8);
        }

        $this->queueLists(['missed' => [[7, 18], [8, null]]]);
        if ($reported) {
            // Composed before the catalog changed, so it cannot stand for the missed list.
            $this->queueListAnswer('D', 1, 'late first answer', 'D');
        }
        if ($case === 'copy twice') {
            $this->manager->noteSignalWorkerFact(null);
            $this->drainScheduler();
            Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::translationRevision => 1]);
            $confirmation->awaitPeers(false);
            $this->manager->noteSignalWorkerFact('unrelated');
            $this->drainScheduler();
            self::assertSame(['D#1'], $this->readRequests(), 'A copy restored behind the reported decision is not confirmed yet');
            Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::translationRevision => 2]);
        }
        self::assertSame([], $this->readRequests());
        self::assertSame([], $this->takeFrames());
        if ($reported) {
            $confirmation->awaitPeers(false);
            $this->manager->noteSignalWorkerFact(null);
            $this->drainScheduler();
        } else {
            $this->queueLanguage(3, 8);
            $this->queueLanguage(1, 8, 'D');
        }
        self::assertEqualsCanonicalizing(match ($case) {
            'decision not reported' => ['strings#3', 'answered#3', 'pending#3', 'D#1'],
            'copy' => ['answered#2', 'D#1'],
            default => ['answered#2'],
        }, $this->readRequests());
        $this->manager->noteSignalWorkerFact(null);
        $this->drainScheduler();
        self::assertSame([], $this->readRequests());

        $this->queueListAnswer('answered', $revision, 'fresh');
        $this->queueListAnswer('D', 1, 'fresh', 'D');
        self::assertSame([...($reported ? [] : ['session_answer']), "group_response#{$revision} fresh"], $this->takeFrames());
        self::assertSame([...($reported ? [] : ['session_answer']), 'group_response#1 fresh'], $this->takeFrames($second, $secondEnd));
        // The update that reaches the tab before the wake pays the debt of the one it missed.
        $confirmation->awaitPeers(true);
        $this->queueLists(['missed again' => [[7, 18], [8, null]]]);
        $confirmation->awaitPeers(false);
        $this->queueLists(['next' => [[7, 18], [8, null]]]);
        $this->manager->noteSignalWorkerFact(null);
        $this->drainScheduler();
        self::assertSame([], $this->readRequests());
        self::assertSame(['hilos_languages_state next'], $this->takeFrames());
        self::assertSame(['hilos_languages_state next'], $this->takeFrames($second, $secondEnd));
    }

    public function testALateRefusalOfAnEarlierRequestKeepsTheNewAnswer(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'list');
        $this->queueListAnswer('list', 2, 'first answer');
        $this->takeFrames();
        $this->applyDecision(3, 8);
        $this->queueLanguage(3, 8);
        $earlier = $this->readRefresh();
        // The language's row is gone from the catalog, so the update has no list for this tab yet.
        $this->queueLists(['base' => [[null, null]]]);
        $later = $this->readRefresh();
        self::assertEquals(new TranslatedGroupRefreshSignalData('C', self::LANGUAGES_GROUP, 4, 'list', 3, 8, null), $later->signal->data->data);
        $this->receive(new WorkerAgentSignalOutcomeDTO($earlier->deliveryId, DeliveryOutcome::Expired));
        $this->drainScheduler();
        self::assertSame(['session_answer'], $this->takeFrames());
        $this->queueListAnswer('list', 3, 'asked for');
        self::assertSame(['group_response#3 asked for'], $this->takeFrames());

        $this->applyDecision(4, 8);
        $this->queueLanguage(4, 8);
        self::assertSame(['list#4'], $this->readRequests());
        $this->queueStringsAnswer(self::LANGUAGES_GROUP, 'list', 4, refusal: true);
        $this->queueLists(['newer than the refusal' => [[8, null]]]);
        self::assertSame(['session_answer', 'group_response#4 newer than the refusal'], $this->takeFrames());
    }

    public function testATabWithoutADecisionReadsTheListOfNoReaderUntilItsDecisionIsOnTheWay(): void
    {
        $this->stringsTarget();
        $this->startStringsLibrary();
        [$tab, $end] = $this->attachTab('D');
        $this->acceptStringsJoin($this->socketServer->clientTarget('D'), self::LANGUAGES_GROUP, 'D');
        $this->queueLists(['base' => [[null, null]], 'other' => [[8, null]]]);
        $this->queueListAnswer('D', null, 'late first answer', 'D');
        self::assertSame(['group_response base'], $this->takeFrames($tab, $end));
        $this->queueLists(['changed base' => [[null, null]], 'other' => [[8, null]]]);
        self::assertSame(['group_response changed base'], $this->takeFrames($tab, $end));

        $this->queueLanguage(1, 8, 'D');
        $this->queueLists(['newest base' => [[null, null]], 'other' => [[8, null]]]);
        self::assertSame(['session_answer'], $this->takeFrames($tab, $end));
        self::assertSame([], $this->readRequests());
        $this->applyDecision(1, 8, 'D');
        self::assertSame(['D#1'], $this->readRequests());
    }

    /** @return iterable<string, array{string}> Facts that retire a list already packed for the socket */
    public static function retiredLists(): iterable
    {
        yield 'decision' => ['decision'];
        yield 'generation' => ['generation'];
    }

    /** @param string $change Fact that arrives before the first byte */
    #[DataProvider('retiredLists')]
    public function testAListOfAnEarlierDecisionOrPersonIsNeverStarted(string $change): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'list');
        $this->takeFrames();
        $this->queueLists(['retired' => [[7, 18]]]);
        $this->browser->now += DeliverySettingsCatalog::DEFAULT_WINDOW_MS;
        new ReflectionMethod(WebSocketClient::class, 'drainDelivery')->invoke($this->browser);
        self::assertGreaterThan(0, $this->browser->transportBytes());
        if ($change === 'decision') {
            $this->applyDecision(3, 8);
            $this->queueLanguage(3, 8);
            self::assertSame(['list#3'], $this->readRequests());
            self::assertSame(['session_answer'], $this->takeFrames());
        } else {
            Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::membershipGeneration => 5]);
            self::assertSame([], $this->takeFrames());
        }
    }

    public function testAListSurvivesMovingToAnotherPageBeforeItIsSent(): void
    {
        $target = $this->stringsTarget();
        $this->queueLanguage(2, 7);
        $this->acceptStringsJoin($target, self::LANGUAGES_GROUP, 'list');
        $this->queueListAnswer('list', 2, 'first answer');
        $this->takeFrames();
        $this->browser->acceptJson('{"type":"page_subscribe","page":"catalog","params":{}}');
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, Hilos::$sr->takeNextQueuedSignal()?->signalType->getType());
        $this->queueLists(['kept' => [[7, 18]]]);
        self::assertSame([], $this->takeFrames());
        $this->browser->acceptJson('{"type":"page_subscribe","page":"product","params":{}}');
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, Hilos::$sr->takeNextQueuedSignal()?->signalType->getType());
        self::assertSame([], $this->takeFrames());
        $this->browser->completeDelivery('product', 'C:2');
        self::assertSame(['hilos_languages_state kept'], $this->takeFrames());
    }

    /**
     * @param string $acceptKey Another tab of the same socket master, without a decision of its own
     * @return array{DeliveryTestClient, Socket} Its socket and the browser's end of it
     */
    private function attachTab(string $acceptKey): array
    {
        [$local, $end] = $this->pair();
        $client = new DeliveryTestClient($local);
        $client->acceptKey = $acceptKey;
        $this->socketServer->attach($client);
        $connection = SessionViewConnection::create($acceptKey, null);
        $connection->applyDiff([SessionViewConnection::membershipGeneration => 4]);
        Hilos::$rt->sessionConnectionsSource()->add($connection);
        Hilos::$sr->observeLocalGroupGeneration($this->socketServer->clientTarget($acceptKey), 4);
        return [$client, $end];
    }

    /**
     * @param string $acceptKey Another tab, also the operation of its join to the language list
     * @param int $languageId Language of its first decision
     * @param bool $reported Whether its handshake has already brought that decision
     * @return array{DeliveryTestClient, Socket} Its socket and the browser's end of it
     */
    private function unansweredTab(string $acceptKey, int $languageId, bool $reported = true): array
    {
        $tab = $this->attachTab($acceptKey);
        $this->applyDecision(1, $languageId, $acceptKey);
        if ($reported) {
            $this->queueLanguage(1, $languageId, $acceptKey);
            self::assertSame(['session_answer'], $this->takeFrames(...$tab));
        }
        $this->acceptStringsJoin($this->socketServer->clientTarget($acceptKey), self::LANGUAGES_GROUP, $acceptKey);
        return $tab;
    }

    /**
     * @param string $country Country name telling this list from the others
     * @return AvailableLanguagesSignalData One language with one named variant
     */
    private static function languages(string $country): AvailableLanguagesSignalData
    {
        return new AvailableLanguagesSignalData([
            new AvailableLanguageRow(8, 'en', 'English', [new AvailableLocaleRow(18, 'en-US', 'us', $country)]),
        ]);
    }

    /** @param array<string, list<array{?int, ?int}>> $lists Language pairs reading each list, by its country name */
    private function queueLists(array $lists): void
    {
        $editions = [];
        foreach ($lists as $country => $readers) {
            $editions[] = new TranslatedGroupEdition(
                array_map(static fn (array $reader): TranslationPair => new TranslationPair(...$reader), $readers), self::languages($country),
            );
        }
        $this->queueListUpdate(new TranslatedGroupSignalData($editions));
    }

    /** @param SignalDataInterface $content Update as the library's worker queues it */
    private function queueListUpdate(SignalDataInterface $content): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY), new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName(HilosSignalConstants::HILOS_LANGUAGES_STATE), new WebSocketSignalData($content, targetGroup: self::LANGUAGES_GROUP),
        );
        Hilos::$sr->queueWorkerSignal(SignalDTO::fromArray($signal->toArray()), null);
        $this->drainScheduler();
    }

    private function queueListAnswer(string $operation, ?int $revision, string $country, string $acceptKey = 'C'): void
    {
        Hilos::$sr->queueGroupSubscriptionAnswer(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY), $acceptKey,
            new GroupResponseSignalData(self::LANGUAGES_GROUP, self::languages($country), $revision), 4, $operation,
        );
        $this->drainScheduler();
    }

    /** @return list<string> Every request written to the library, as the join's operation and the decision */
    private function readRequests(): array
    {
        $this->worker->write();
        $requests = [];
        foreach (array_filter(explode("\n", $this->readBytes($this->workerEnd))) as $line) {
            $request = WorkerDTO::factoryWorkerDTO($line)->signal->data->data;
            self::assertInstanceOf(TranslatedGroupRefreshSignalData::class, $request);
            $requests[] = "{$request->groupOperationId}#{$request->translationRevision}";
        }
        return $requests;
    }

    /**
     * @param ?DeliveryTestClient $tab Socket of another tab, or null for the fixture's own
     * @param ?Socket $end Browser's end of that socket
     * @return list<string> Received frames in order: the type, the number of an answer and the country name of a list
     */
    private function takeFrames(?DeliveryTestClient $tab = null, ?Socket $end = null): array
    {
        $tab ??= $this->browser;
        $tab->now += DeliverySettingsCatalog::DEFAULT_WINDOW_MS;
        $bytes = '';
        do {
            // Each frame that is checked at its first byte leaves in a write of its own.
            $tab->write();
            $part = $this->readBytes($end ?? $this->browserEnd);
            $bytes .= $part;
        } while ($part !== '');
        $frames = [];
        while ($bytes !== '') {
            [$offset, $length] = match (ord($bytes[1])) {
                126 => [4, unpack('n', substr($bytes, 2, 2))[1]],
                127 => [10, unpack('J', substr($bytes, 2, 8))[1]],
                default => [2, ord($bytes[1])],
            };
            $frame = json_decode(substr($bytes, $offset, $length), true, flags: JSON_THROW_ON_ERROR);
            array_push($frames, ...($frame['type'] === SignalTypeConstants::SIGNAL_BATCH ? $frame['data']['frames'] : [$frame]));
            $bytes = substr($bytes, $offset + $length);
        }
        return array_map(static function (array $frame): string {
            self::assertArrayNotHasKey(TranslatedGroupSignalData::editions, $frame['data']);
            $number = $frame['type'] === 'session_answer' ? null : ($frame['data']['translationRevision'] ?? null);
            $list = $frame['type'] === SignalTypeConstants::GROUP_RESPONSE ? $frame['data']['payload'] : $frame['data'];
            $country = $list['languages'][0]['locales'][0]['countryName'] ?? null;
            return $frame['type'] . ($number === null ? '' : "#{$number}") . ($country === null ? '' : " {$country}");
        }, $frames);
    }

    private function queueLanguage(?int $revision, ?int $languageId = null, string $acceptKey = 'C'): void
    {
        $formats = new LocaleFormats(
            'DD/MM/YYYY', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX', 'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
        );
        $tab = $languageId === null ? null : new TabLanguage($languageId, 'en', false, 12, 'en-GB', $formats)->toArray();
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER), new SignalName('session_answer'),
            new WebSocketSignalData(new HandshakeResponseSignalData(tabLanguage: $tab, translationRevision: $revision), targetAcceptKey: $acceptKey),
        );
        $this->drainScheduler();
    }

    private function applyDecision(int $revision, ?int $languageId = null, string $acceptKey = 'C'): void
    {
        new ReflectionMethod(DaemonManager::class, 'handleDaemonSignal')->invoke($this->manager, new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED), new SignalName('connections'),
            new RtSyncUpdatedSignalData(BindUserGroupsRtContext::connections, $acceptKey, [
                SessionViewConnection::translationRevision => $revision, SessionViewConnection::languageId => $languageId,
                SessionViewConnection::translationVariantId => null, SessionViewConnection::translationGeneration => 4,
            ]),
        ));
        $this->drainScheduler();
    }

    private function queueStringsAnswer(string $group, string $operation, int $revision, bool $refusal = false): void
    {
        Hilos::$sr->queueGroupSubscriptionAnswer(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY), 'C',
            $refusal ? GroupSubscriptionErrorSignalData::internalError($group, $revision)
                : new GroupResponseSignalData($group, new SignalData(['strings' => []]), $revision),
            4, $operation, acceptedGroup: $group,
        );
        $this->drainScheduler();
    }

    public function testRefreshVisitsTheOriginalJoinsAcrossParameterChangesAndSkips(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        foreach (['hilos_strings:first', 'ordinary', 'hilos_strings:gone', 'hilos_strings:again', 'hilos_strings:last:part'] as $group) {
            $this->acceptStringsJoin($target, $group, 'join-' . $group);
        }
        [$local] = $this->pair();
        $other = new DeliveryTestClient($local);
        $other->acceptKey = 'D';
        $this->socketServer->attach($other);
        $neighbor = $this->socketServer->clientTarget('D');
        Hilos::$sr->observeLocalGroupGeneration($neighbor, 4);
        $this->acceptStringsJoin($neighbor, 'hilos_strings:first', 'other-tab');

        $walk = $this->refreshWalk($target);
        $this->acceptStringsJoin($target, 'hilos_strings:later', 'late');
        self::assertTrue($walk->valid());
        $first = $this->readRefresh();
        self::assertEquals(
            new TranslatedGroupRefreshSignalData('C', 'hilos_strings:first', 4, 'join-hilos_strings:first', 2, 7, 18), $first->signal->data->data,
        );
        $this->receive(new WorkerAgentSignalOutcomeDTO($first->deliveryId, DeliveryOutcome::Done));
        self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'A transport receipt cannot supply browser content');

        Hilos::$sr->updateGroupSubscription(
            'hilos_strings:last:part', new WebSocketGroupUpdateSubscriptionSignalDTO('C', 'hilos_strings:last:part', ['view' => 'new']),
        );
        Hilos::$sr->unsubscribeFromGroup('hilos_strings:gone', new WebSocketGroupUnsubscribeSignalDTO('C', 'hilos_strings:gone'));
        $this->acceptStringsJoin($target, 'hilos_strings:again', 'replacement');
        foreach (['ordinary', 'replacement'] as $skip) {
            $walk->next();
            self::assertTrue($walk->valid(), $skip);
            self::assertFalse($this->worker->hasPendingWrite(), $skip);
        }
        $walk->next();
        $last = $this->readRefresh();
        self::assertEquals(
            new TranslatedGroupRefreshSignalData('C', 'hilos_strings:last:part', 4, 'join-hilos_strings:last:part', 2, 7, 18),
            $last->signal->data->data,
        );
        $walk->next();
        self::assertFalse($walk->valid());
        self::assertFalse($this->worker->hasPendingWrite());
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
    }

    public function testWaitingForTheLibraryPreservesBothOperationsAndTheirOutcomeOrder(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $roster = $this->manager->getAgentManagerDaemon();
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue($roster, []);
        $this->acceptStringsJoin($target, 'hilos_strings:first', 'first');
        $this->finish($this->refreshWalk($target));
        self::assertSame(1, $this->manager->agentSignalHolds()->getParkedCount());
        self::assertFalse($this->worker->hasPendingWrite());
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(HilosAgentType::HILOS_I18N_LIBRARY, HilosAgentType::HILOS_I18N_LIBRARY));
        $this->acceptStringsJoin($target, 'hilos_strings:second', 'second');
        $this->finish($this->refreshWalk($target));
        self::assertFalse($this->worker->hasPendingWrite());
        $this->drainScheduler();
        $this->worker->write();
        $lines = explode("\n", trim($this->readBytes($this->workerEnd)));
        self::assertCount(2, $lines);
        foreach (['first', 'second'] as $index => $operation) {
            $frame = WorkerDTO::factoryWorkerDTO($lines[$index]);
            self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
            self::assertSame($operation, $frame->signal->data->data->groupOperationId);
            $this->receive(new WorkerAgentSignalOutcomeDTO($frame->deliveryId, DeliveryOutcome::Expired));
            $error = Hilos::$sr->takeNextQueuedSignal();
            self::assertSame(SignalConstants::SUBSCRIPTION_GROUP_ERROR, $error->signalName->getName());
            self::assertSame($operation, $error->meta[SignalDTO::GROUP_OPERATION_ID]);
            self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        }
    }

    public function testAnOlderWalkStopsBetweenPortionsAndTheNextDecisionCanVisitBothGroups(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->acceptStringsJoin($target, 'hilos_strings:first', 'first');
        $this->acceptStringsJoin($target, 'hilos_strings:second', 'second');
        $walk = $this->refreshWalk($target);
        self::assertTrue($walk->valid());
        $old = $this->readRefresh();
        $row = Hilos::$rt->sessionConnectionsSource()->get('C');
        $row->applyDiff([
            SessionViewConnection::translationRevision => 3, SessionViewConnection::languageId => null,
            SessionViewConnection::translationVariantId => null,
        ]);
        $walk->next();
        self::assertFalse($walk->valid());
        self::assertFalse($this->worker->hasPendingWrite());

        $next = $this->refreshWalk($target);
        foreach (['first', 'second'] as $operation) {
            self::assertTrue($next->valid());
            $message = $this->readRefresh();
            self::assertEquals(
                new TranslatedGroupRefreshSignalData('C', 'hilos_strings:' . $operation, 4, $operation, 3, null, null), $message->signal->data->data,
            );
            $next->next();
        }
        self::assertFalse($next->valid());
        $this->receive(new WorkerAgentSignalOutcomeDTO($old->deliveryId, DeliveryOutcome::Expired));
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
    }

    public function testTheFailureWaitsForEarlierStreamedDecisionsBeforeCheckingTheRevision(): void
    {
        $target = $this->stringsTarget();
        $this->startStringsLibrary();
        $this->acceptStringsJoin($target, 'hilos_strings:layout', 'layout');
        $this->finish($this->refreshWalk($target));
        $message = $this->readRefresh();
        $this->manager->getAgentManagerDaemon()->handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData(new RtSyncUpdatedSignalData(
                BindUserGroupsRtContext::connections, 'C',
                [SessionViewConnection::translationRevision => 3, SessionViewConnection::translationVariantId => null],
            ), 1),
            static function (): void {},
        );
        $write = Hilos::$sr->consumeDispatchEntry()->data;
        self::assertInstanceOf(RtSyncUpdatedSignalData::class, $write);
        $this->receive(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Expired));
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        RtSyncApplicator::applyUpdated($write, false);
        RtSyncStreamSettle::settle($write, true);
        self::assertSame(3, TabTranslationDecision::capture('C')->revision);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
    }

    /** @return iterable<string, array{string}> Terminal facts before and after the original join ends */
    public static function refreshFailures(): iterable
    {
        foreach (['no server', 'unknown placement', 'worker refused', 'expired', 'left', 'replaced', 'new decision', 'released'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param string $case Delivery outcome and state of the membership at settlement */
    #[DataProvider('refreshFailures')]
    public function testOnlyTheLiveRefreshReceivesOneAddressedFailure(string $case): void
    {
        $target = $this->stringsTarget();
        $group = 'hilos_strings:layout';
        $this->acceptStringsJoin($target, $group, 'original');
        if ($case === 'no server') {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($this->manager, [$this->socketServer]);
        } elseif ($case === 'unknown placement') {
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerWorkerPlacement(new class implements WorkerPlacement {
                public function locate(string $agentType, ?string $agentIndex): AgentLocation
                {
                    return AgentLocation::unknown();
                }
            });
        } else {
            $this->startStringsLibrary();
        }
        $this->finish($this->refreshWalk($target));
        if ($case !== 'no server' && $case !== 'unknown placement') {
            self::assertNull(Hilos::$sr->takeNextQueuedSignal());
            $message = $this->readRefresh();
            Hilos::$sr->updateGroupSubscription($group, new WebSocketGroupUpdateSubscriptionSignalDTO('C', $group, ['view' => 'new']));
            $this->finish($this->refreshWalk($target));
            self::assertFalse($this->worker->hasPendingWrite(), 'A parameter edit keeps the outstanding request');
            if ($case === 'left') {
                Hilos::$sr->unsubscribeFromGroup($group, new WebSocketGroupUnsubscribeSignalDTO('C', $group));
            } elseif ($case === 'replaced') {
                $this->acceptStringsJoin($target, $group, 'next');
            } elseif ($case === 'new decision') {
                Hilos::$rt->sessionConnectionsSource()->get('C')->applyDiff([SessionViewConnection::translationRevision => 3]);
            } elseif ($case === 'released') {
                Hilos::$sr->releaseLocalGroups($target);
            }
            $this->receive($case === 'expired'
                ? new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Expired)
                : new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
            if (in_array($case, ['left', 'replaced', 'new decision', 'released'], true)) {
                self::assertNull(Hilos::$sr->takeNextQueuedSignal());
                return;
            }
        }
        $this->finish($this->refreshWalk($target));
        $queued = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $queued);
        $answer = SignalDTO::fromArray($queued->toArray());
        self::assertSame(SignalSource::DAEMON, $answer->signalSource->getSource());
        self::assertSame(SignalTypeConstants::WS_USER, $answer->signalType->getType());
        self::assertSame(SignalConstants::SUBSCRIPTION_GROUP_ERROR, $answer->signalName->getName());
        self::assertSame([
            SignalDTO::GROUP_MEMBERSHIP_GENERATION => 4, SignalDTO::GROUP_OPERATION_ID => 'original', SignalDTO::RESOLVED_GROUP => $group,
        ], SignalDTO::groupMeta($answer->meta));
        self::assertInstanceOf(WebSocketSignalData::class, $answer->data);
        self::assertSame('C', $answer->data->targetAcceptKey);
        self::assertEquals(new GroupSubscriptionErrorSignalData(
            $group, 500, 'internal_error', 'Internal error during group subscription', 2,
        ), $answer->data->data);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        self::assertFalse($this->worker->hasPendingWrite());
    }

    /** @return iterable<string, array{int, string}> All physical yield boundaries and unchanged control */
    public static function remoteWindows(): iterable
    {
        foreach ([0, 1, 2] as $step) {
            foreach (['leave', 'rejoin', 'keep'] as $change) {
                yield $step . '-' . $change => [$step, $change];
            }
        }
    }

    /**
     * @param int $step Advances after the destination's effect-free yield, through both addressed-delivery yields
     * @param string $change Worker person-change outcome
     */
    #[DataProvider('remoteWindows')]
    public function testRemoteGroupForwardKeepsOriginalMembershipAtEveryPhysicalYield(int $step, string $change): void
    {
        $this->legacyAddressedFixture = true;
        $this->join('g', ['person' => 'old']);
        $location = new ClusterClientLocation('A');
        $location->applySnapshot('B', ['C']);
        Hilos::$cluster = new ReflectionClass(ClusterContext::class)->newInstanceWithoutConstructor();
        Hilos::$cluster->registerClientLocation($location);
        $old = $this->groupSignal('old');
        $work = $this->remoteWork($old);
        $work->current();
        for ($advance = 0; $advance < $step; $advance++) {
            $work->next();
        }
        self::assertTrue($work->valid());
        self::assertFalse($this->link->hasPendingWrite(), 'The interleaving precedes any encoded peer frame');
        if ($change !== 'keep') {
            $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
            if ($change === 'rejoin') {
                // Equal names and params still denote a different admission.
                $this->join('g', ['person' => 'old']);
            }
        }
        while ($work->valid()) {
            $work->next();
        }
        $this->link->write();
        if ($change === 'keep') {
            self::assertSame($this->peerBytes($old), $this->readBytes($this->peerEnd));
        } else {
            self::assertSame('', $this->readBytes($this->peerEnd));
        }
        self::assertFalse($this->link->hasPendingWrite());
        $this->join('g', ['person' => 'new']);
        $fresh = $this->groupSignal('fresh');
        $this->finish($this->remoteWork($fresh));
        $this->link->write();
        self::assertSame($this->peerBytes($fresh), $this->readBytes($this->peerEnd));
        self::assertFalse($this->link->hasPendingWrite());
    }

    public function testPlainAddressedRemoteSendSurvivesGroupDepartureButNeverBorrowsAReplacedPeer(): void
    {
        $signal = $this->groupSignal('addressed');
        $work = $this->remoteWork($signal, new RemoteClientDestination('B', 'C'));
        $work->current();
        $work->next();
        $work->next();
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->finish($work);
        $this->link->write();
        self::assertSame($this->peerBytes($signal), $this->readBytes($this->peerEnd));
        $work = $this->remoteWork($signal, new RemoteClientDestination('B', 'C'));
        $work->current();
        $work->next();
        $work->next();
        [$local, $remote] = $this->pair();
        $replacement = $this->attachPeer($local);
        $this->finish($work);
        self::assertFalse($replacement->hasPendingWrite());
        self::assertFalse($this->link->hasPendingWrite());
        self::assertSame('', $this->readBytes($remote));
        self::assertSame('', $this->readBytes($this->peerEnd));
        $this->finish($this->remoteWork($signal, new RemoteClientDestination('B', 'C')));
        $replacement->write();
        self::assertSame($this->peerBytes($signal), $this->readBytes($remote));
    }

    /** @return iterable<string, array{bool, bool, string}> Exact and server-addressed names, rejoined or originally absent */
    public static function nameWindows(): iterable
    {
        foreach ([true, false] as $update) {
            foreach ([true, false] as $present) {
                foreach (['g', 'g:7'] as $fullName) {
                    yield ($update ? 'update' : 'unsubscribe') . ($present ? '-rejoin-' : '-future-join-') . $fullName
                        => [$update, $present, $fullName];
                }
            }
        }
    }

    /**
     * @param bool $update Update params rather than unsubscribe
     * @param bool $present Whether the original exact name was joined before lookup
     * @param string $fullName Singleton name or server-addressed membership resolved from its head
     */
    #[DataProvider('nameWindows')]
    public function testOldNameLookupCannotMutateOrForwardIntoANewJoin(bool $update, bool $present, string $fullName): void
    {
        if ($present) {
            $this->join($fullName, ['seat' => 'old']);
        } else {
            for ($index = 0; $index < 70; $index++) {
                $this->join('other:' . $index);
            }
        }
        $old = $this->operation($update, ['seat' => 'stale']);
        $dispatch = $this->operationWork($old);
        // Socket lookup, admission, preparation, then the original name cursor's first effect-free yield.
        $this->portion($dispatch, 4);
        if (!$present) {
            $this->portion($dispatch, 64);
            self::assertTrue($dispatch->hasWork(), 'A whole portion cannot complete the original nonmatching name scan');
        }
        self::assertSame(SignalDispatchPhase::Preparation, $dispatch->phase);
        self::assertFalse($this->worker->hasPendingWrite());
        if ($present) {
            $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        }
        $this->join($fullName, ['seat' => 'fresh']);
        $this->drain($dispatch);
        $this->worker->write();
        self::assertSame([['seat' => 'fresh'], ''], [$this->params($fullName), $this->readBytes($this->workerEnd)],
            'The new registry incarnation survives and no stale operation crosses to the worker');
        self::assertFalse($this->worker->hasPendingWrite());
        $fresh = $this->operation($update, ['seat' => 'updated']);
        $this->drain($this->operationWork($fresh));
        self::assertSame($update ? ['seat' => 'fresh'] : null, $this->params($fullName));
        $this->assertGroupForward($fresh, $this->consumeWorker(), $fullName);
        self::assertSame($update ? ['seat' => 'updated'] : null, $this->params($fullName));
    }

    /** @param bool $update Update params rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testAbsentAndServerAddressedOperationsKeepTheirOrdinaryForward(bool $update): void
    {
        $absent = $this->operation($update, ['seat' => 'absent']);
        $this->drain($this->operationWork($absent));
        self::assertNull($this->params('g'));
        $this->worker->write();
        $this->assertGroupForward($absent, $this->readBytes($this->workerEnd));
        $this->join('g:7', ['seat' => 'original']);
        $held = $this->operation($update, ['seat' => 'updated']);
        $this->drain($this->operationWork($held));
        self::assertSame($update ? ['seat' => 'original'] : null, $this->params('g:7'));
        $this->assertGroupForward($held, $this->consumeWorker(), 'g:7');
        self::assertSame($update ? ['seat' => 'updated'] : null, $this->params('g:7'));
    }

    /** @return iterable<string, array{bool}> Both ordinary group operations */
    public static function ordinaryOperations(): iterable
    {
        yield 'update' => [true];
        yield 'unsubscribe' => [false];
    }

    /** @return iterable<string, array{bool, bool, string, int, string}> Original membership, request and physical boundary */
    public static function preparedWindows(): iterable
    {
        foreach (self::nameWindows() as $name => [$update, $present, $fullName]) {
            foreach (array_unique(['g', $fullName]) as $requested) {
                foreach ([0, 1, 2] as $step) {
                    yield $name . '-physical-' . $step . '-request-' . $requested => [$update, $present, $fullName, $step, $requested];
                }
            }
        }
    }

    /**
     * @param bool $update Update rather than unsubscribe
     * @param bool $present Original membership was present
     * @param string $fullName Admitted name
     * @param int $step Physical yields after successful preparation
     * @param string $requested Exact full name or server-addressed head
     */
    #[DataProvider('preparedWindows')]
    public function testPreparedOperationNeverReachesANewMembership(
        bool $update, bool $present, string $fullName, int $step, string $requested,
    ): void {
        if ($present) {
            $this->join($fullName, ['seat' => 'old']);
        }
        $old = $this->operation($update, ['seat' => 'stale'], $requested);
        $dispatch = $this->operationWork($old);
        for ($portion = 0; $portion < 20 && $dispatch->phase !== SignalDispatchPhase::Destinations; $portion++) {
            $this->portion($dispatch, 1);
        }
        self::assertSame(SignalDispatchPhase::Destinations, $dispatch->phase);
        self::assertSame($present && $update ? ['seat' => 'old'] : null, $this->params($fullName));
        $this->portion($dispatch, $step);
        self::assertFalse($this->worker->hasPendingWrite(), 'Preparation and physical selection still precede the worker frame');
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $params = $step === 1 ? ['seat' => 'old'] : ['seat' => 'fresh'];
        $this->join($fullName, $params);
        if ($step === 2) {
            $this->finishPhysicalPortion($dispatch);
        } else {
            $this->drain($dispatch);
        }
        $bytes = $this->consumeWorker();
        self::assertSame([$params, null, []], [$this->params($fullName), $this->mirrorParams($fullName), $this->consumer->agent->operations],
            'The actual worker consumer must leave both mirrors on the newly admitted membership');
        self::assertSame('', $bytes, 'An old prepared operation must emit no worker frame');
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        $fresh = $this->operation($update, ['seat' => 'updated'], $requested);
        $this->drain($this->operationWork($fresh));
        $this->assertGroupForward($fresh, $this->consumeWorker(), $fullName);
        $expected = $update ? ['seat' => 'updated'] : null;
        self::assertSame([$expected, null], [$this->params($fullName), $this->mirrorParams($fullName)]);
        self::assertSame([$update ? SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION : SignalTypeConstants::GROUP_UNSUBSCRIBE],
            $this->consumer->agent->operations);
    }

    /**
     * @param bool $update Update rather than unsubscribe
     * @param bool $present Original membership was present
     * @param string $fullName Admitted name
     * @param int $step Physical yields after successful preparation
     * @param string $requested Exact full name or server-addressed head
     */
    #[DataProvider('preparedWindows')]
    public function testPreparedRemoteOperationKeepsAuthorityThroughAddressedDelivery(
        bool $update, bool $present, string $fullName, int $step, string $requested,
    ): void {
        if ($present) {
            $this->join($fullName, ['seat' => 'old']);
        }
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerWorkerPlacement(new class implements WorkerPlacement {
            /**
             * @param string $agentType Fixture group owner
             * @param ?string $agentIndex Fixture index
             * @return AgentLocation Real peer route to the fixture node
             */
            public function locate(string $agentType, ?string $agentIndex): AgentLocation
            {
                return AgentLocation::onNode('B');
            }
        });
        $old = $this->operation($update, ['seat' => 'stale'], $requested);
        $dispatch = $this->prepared($old, $this->peers);
        // Destination, agent physical boundary, then the two real peer addressedDelivery yields.
        $this->portion($dispatch, $step + 2);
        self::assertTrue($dispatch->hasWork());
        self::assertFalse($this->link->hasPendingWrite());
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->join($fullName, ['seat' => 'new']);
        if ($step === 2) {
            $this->finishPhysicalPortion($dispatch);
        } else {
            $this->drain($dispatch);
        }
        $this->link->write();
        self::assertSame('', $this->readBytes($this->peerEnd));
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        self::assertSame([['seat' => 'new'], null, []],
            [$this->params($fullName), $this->mirrorParams($fullName), $this->consumer->agent->operations]);
        $fresh = $this->operation($update, ['seat' => 'updated'], $requested);
        $this->drain($this->operationWork($fresh, $this->peers));
        $this->link->write();
        $bytes = $this->readBytes($this->peerEnd);
        $frame = PeerSignalDTO::fromArray(json_decode(trim($bytes), true, flags: JSON_THROW_ON_ERROR));
        $forward = $this->forwardedGroupSignal($fresh, $frame->signal, $fullName);
        $signalJson = (new PeerSignalDTO('A', 'B', GroupAuthorityAgent::AGENT_TYPE, null, $forward))->toJson();
        self::assertSame('{"after":0,' . substr($signalJson, 1) . "\n", $bytes);
        $this->consumeSignal($frame->signal);
        $expected = $update ? ['seat' => 'updated'] : null;
        self::assertSame([$expected, null], [$this->params($fullName), $this->mirrorParams($fullName)]);
    }

    /** @param bool $update Update rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testUnrelatedMutationsKeepThePreparedEffectAndBothMirrors(bool $update): void
    {
        $this->join('g:7', ['seat' => 'old']);
        $operation = $this->operation($update, ['seat' => 'updated']);
        $dispatch = $this->prepared($operation);
        $this->join('other', ['other' => 'C']);
        $this->join('other:second', ['other' => 'D']);
        $this->drain($dispatch);
        $this->assertGroupForward($operation, $this->consumeWorker(), 'g:7');
        $expected = $update ? ['seat' => 'updated'] : null;
        self::assertSame([$expected, null, ['other' => 'C']],
            [$this->params('g:7'), $this->mirrorParams('g:7'), $this->params('other')]);
        self::assertSame(SignalDispatchPhase::Complete, $dispatch->phase);
    }

    /** @param bool $update Update rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testUnchangedAbsenceStillRunsTheActualWorkerCallbackAndRefusal(bool $update): void
    {
        $operation = $this->operation($update, ['seat' => 'absent']);
        $this->drain($this->operationWork($operation));
        $this->assertGroupForward($operation, $this->consumeWorker());
        self::assertSame([$update ? SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION : SignalTypeConstants::GROUP_UNSUBSCRIBE],
            $this->consumer->agent->operations);
        self::assertNull($this->mirrorParams('g'));
        $answers = $this->consumeMirrorSignals();
        self::assertCount($update ? 1 : 0, $answers);
        if ($update) {
            self::assertSame(SignalTypeConstants::WS_USER, $answers[0]->signalType->getType());
        }
    }

    /** @return iterable<string, array{bool, bool}> Both held operations, with and without replacement */
    public static function heldOperations(): iterable
    {
        foreach ([true, false] as $update) {
            foreach ([true, false] as $replace) {
                yield ($update ? 'update-' : 'unsubscribe-') . ($replace ? 'replace' : 'keep') => [$update, $replace];
            }
        }
    }

    /**
     * @param bool $update Update rather than unsubscribe
     * @param bool $replace Replace the original membership while the real hold is parked
     */
    #[DataProvider('heldOperations')]
    public function testRealParkAndReleaseNeverRefreshesPreparedAuthority(bool $update, bool $replace): void
    {
        $this->join('g:7', ['seat' => 'old']);
        $roster = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->manager);
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue($roster, []);
        $operation = $this->operation($update, ['seat' => 'updated']);
        $dispatch = $this->prepared($operation);
        $authority = WeakReference::create($dispatch->groupOperation);
        $this->drain($dispatch);
        $holds = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($this->manager);
        self::assertSame(1, $holds->getParkedCount());
        self::assertNotNull($authority->get(), 'The original authority belongs to the parked obligation');
        self::assertSame('', $this->consumeWorker());
        if ($replace) {
            $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
            $this->join('g:7', ['seat' => 'new']);
        }
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(GroupAuthorityAgent::AGENT_TYPE, GroupAuthorityAgent::AGENT_TYPE));
        $id = $holds->candidates()->current();
        $holds->release($id);
        $released = new ReflectionMethod(SignalDispatcher::class, 'createReleasedAgentDispatch')->invoke(
            new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
            $holds->get($id), $this->workers, null,
        );
        self::assertSame($authority->get(), $released->groupOperation);
        $holds->begin($id, $released);
        $this->drain($released);
        $holds->settle($id);
        $bytes = $this->consumeWorker();
        if ($replace) {
            self::assertSame('', $bytes);
            self::assertSame([['seat' => 'new'], null, []],
                [$this->params('g:7'), $this->mirrorParams('g:7'), $this->consumer->agent->operations]);
        } else {
            $this->assertGroupForward($operation, $bytes, 'g:7');
            $expected = $update ? ['seat' => 'updated'] : null;
            self::assertSame([$expected, null], [$this->params('g:7'), $this->mirrorParams('g:7')]);
        }
        self::assertNull($authority->get());
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($holds->get($id));
    }

    /** A real parked delivery leaves ordinary preparation free to remove the connection's last other membership. */
    public function testLastUnrelatedRemovalKeepsParkedUnsubscribeThroughTheRealScheduler(): void
    {
        $this->join('g:7', ['seat' => 'first']);
        $this->join('g:8', ['seat' => 'last']);
        $roster = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->manager);
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue($roster, []);
        $first = $this->operation(false, [], 'g');
        Hilos::$sr->queueSignal($first->signalSource, $first->signalType, $first->signalName, $first->data);
        $this->drainScheduler();
        $holds = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($this->manager);
        self::assertSame(1, $holds->getParkedCount());
        $firstId = $holds->candidates()->current();
        $authority = WeakReference::create($holds->get($firstId)->parked->groupOperation);
        self::assertSame([null, null], [$this->params('g:7'), $this->mirrorParams('g:7')]);
        self::assertSame('', $this->consumeWorker(), 'The first prepared removal is parked before any worker frame');
        $last = $this->operation(false, [], 'g:8');
        Hilos::$sr->queueSignal($last->signalSource, $last->signalType, $last->signalName, $last->data);
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $prefix = new ReflectionMethod(DaemonManager::class, 'newSignalDispatchPrefix')->invoke($this->manager);
        $state->browsers = $prefix;
        $this->drainScheduler();
        self::assertSame(2, $holds->getParkedCount(), 'A parked predecessor permits the next ordinary preparation');
        self::assertSame([null, null], [$this->params('g:7'), $this->params('g:8')]);
        self::assertSame([null, null], [$this->mirrorParams('g:7'), $this->mirrorParams('g:8')]);
        self::assertSame('', $this->consumeWorker());
        $currentAfterLastRemoval = $authority->get()?->isCurrent();
        $this->receive(new WorkerAgentStartedDTO(GroupAuthorityAgent::AGENT_TYPE, GroupAuthorityAgent::AGENT_TYPE));
        $this->drainScheduler();
        $lines = explode("\n", rtrim($this->consumeWorker(), "\n"));
        self::assertCount(2, $lines, 'Both actual worker frames arrive once');
        $this->assertGroupForward($first, $lines[0] . "\n", 'g:7');
        $this->assertGroupForward($last, $lines[1] . "\n", 'g:8');
        self::assertSame([null, null, null, null],
            [$this->params('g:7'), $this->params('g:8'), $this->mirrorParams('g:7'), $this->mirrorParams('g:8')]);
        self::assertSame([SignalTypeConstants::GROUP_UNSUBSCRIBE, SignalTypeConstants::GROUP_UNSUBSCRIBE],
            $this->consumer->agent->operations);
        self::assertTrue($currentAfterLastRemoval);
        self::assertFalse($prefix->failed, 'Structural cleanup cannot fail the captured completion prefix');
        self::assertTrue($prefix->complete);
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($holds->get($firstId));
        self::assertNull($authority->get());
        $this->drainScheduler();
        self::assertSame('', $this->consumeWorker(), 'Settled releases cannot run twice');
    }

    /** @param bool $update Update rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testCanceledPreparedEffectPaysItsCapturedCompletionPrefixes(bool $update): void
    {
        $this->join('g', ['seat' => 'old']);
        $dispatch = $this->prepared($this->operation($update, ['seat' => 'stale']));
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->stop = new SignalDispatchPrefix(1, $state->intake, [], 0, 0, 0);
        $state->browsers = new SignalDispatchPrefix(2, $state->intake, [], 0, 0, 0);
        $dispatch->stopPrefixId = 1;
        $dispatch->browserPrefixId = 2;
        $state->stop->captureActive($dispatch);
        $state->browsers->captureActive($dispatch);
        self::assertFalse($state->stop->isReadyForAccounting());
        self::assertFalse($state->browsers->isReadyForAccounting());
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)), nextUser: 41);
        $this->join('g', ['seat' => 'new']);
        self::assertSame(41, Hilos::$rt->connectionsRegistry()['C']->userId);
        self::assertSame(1, Hilos::$rt->connectionsRegistry()['C']->membershipGeneration);
        $this->drain($dispatch);
        $state->stop->settle($dispatch);
        $state->browsers->settle($dispatch);
        $holds = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($this->manager);
        for ($portion = 0; $portion < 20; $portion++) {
            $state->stop->advanceValidation($holds);
            $state->browsers->advanceValidation($holds);
        }
        self::assertFalse($state->stop->failed);
        self::assertFalse($state->browsers->failed);
        self::assertTrue($state->stop->isReadyForAccounting());
        self::assertTrue($state->browsers->isReadyForAccounting());
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        self::assertSame('', $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null, []],
            [$this->params('g'), $this->mirrorParams('g'), $this->consumer->agent->operations]);
    }

    /** @param bool $update Update rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testSchedulerAccountsStaleGroupWorkBeforeReleasingBrowsersOnce(bool $update): void
    {
        $releases = 0;
        $browsers = $this->createMock(WebSocketServer::class);
        $browsers->expects(self::once())->method('closeClientsOnceWritten')->willReturnCallback(
            static function () use (&$releases): void { $releases++; },
        );
        $browsers->method('clientTarget')->willReturnCallback($this->socketServer->clientTarget(...));
        $this->manager->registerServer($browsers);
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($this->manager, [$this->workers, $browsers, $this->socketServer]);
        $this->join('g', ['seat' => 'old']);
        $dispatch = $this->prepared($this->operation($update, ['seat' => 'stale']));
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->active = $dispatch;
        $neighbor = $this->queueSlowCapturedDispatch();
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->manager, microtime(true));
        new ReflectionMethod(DaemonManager::class, 'captureSignalDispatchPrefixes')->invoke($this->manager);
        $prefix = $state->browsers;
        self::assertSame($prefix->id, $dispatch->browserPrefixId);
        self::assertTrue($this->workers->isReadyToShutdown());
        $release = new ReflectionMethod(DaemonManager::class, 'releaseBrowsersOnceWorkersLeft');
        $release->invoke($this->manager);
        self::assertSame(0, $releases, 'Worker readiness still owes the captured active lifetime');
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->join('g', ['seat' => 'new']);

        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);

        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        self::assertNotSame($dispatch, $state->active);
        self::assertTrue($neighbor->hasWork(), 'Other captured work still owes bounded scheduler portions');
        self::assertFalse($prefix->complete);
        self::assertFalse($prefix->failed);
        $release->invoke($this->manager);
        self::assertSame(0, $releases);
        $this->drainScheduler();
        self::assertTrue($prefix->complete);
        self::assertFalse($prefix->failed);
        self::assertSame([], $state->peers);
        self::assertNull($state->active);
        self::assertFalse($neighbor->hasWork());
        $release->invoke($this->manager);
        $release->invoke($this->manager);
        self::assertSame(1, $releases);
        self::assertSame('', $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null, []],
            [$this->params('g'), $this->mirrorParams('g'), $this->consumer->agent->operations]);
    }

    /** @param bool $update Update rather than unsubscribe */
    #[DataProvider('ordinaryOperations')]
    public function testSchedulerAccountsStaleReleasedAuthorityBeforeAcknowledgingItsExactStopGeneration(bool $update): void
    {
        $this->join('g', ['seat' => 'old']);
        $roster = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->manager);
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue($roster, []);
        $dispatch = $this->prepared($this->operation($update, ['seat' => 'stale']));
        $authority = WeakReference::create($dispatch->groupOperation);
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->active = $dispatch;
        $this->drainScheduler();
        $holds = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($this->manager);
        self::assertSame(1, $holds->getParkedCount());
        self::assertNull($state->active);
        $id = $holds->candidates()->current();
        self::assertSame($authority->get(), $holds->get($id)->parked->groupOperation);
        self::assertNotNull($authority->get());
        self::assertSame('', $this->consumeWorker());
        $neighbor = $this->queueSlowCapturedDispatch();
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->workers, $this->worker);
        $key = WorkerConstants::TYPE_REGULAR . WorkerConstants::KEY_SEPARATOR . '1';
        new ReflectionProperty(WorkerServer::class, 'secondStopWave')->setValue($this->workers,
            [$key => [GroupAuthorityAgent::AGENT_TYPE]]);
        new ReflectionProperty(WorkerServer::class, 'heldStopClients')->setValue($this->workers, [$key => $this->worker]);
        new ReflectionProperty(WorkerServer::class, 'secondStopAgents')->setValue($this->workers,
            [GroupAuthorityAgent::AGENT_TYPE => true]);
        new ReflectionProperty(WorkerServer::class, 'secondStopWaveStep')->setValue($this->workers,
            new ReflectionClass(WorkerServer::class)->getConstant('SECOND_WAVE_FIRST_GONE'));
        new ReflectionProperty(WorkerServer::class, 'stopDispatchGeneration')->setValue($this->workers, 7);
        new ReflectionMethod(DaemonManager::class, 'captureSignalDispatchPrefixes')->invoke($this->manager);
        $prefix = $state->stop;
        self::assertSame($this->workers, $prefix->workerServer);
        self::assertSame(7, $prefix->workerGeneration);
        $this->workers->completeStopDispatch(6);
        self::assertSame(7, $this->workers->pendingStopDispatch(), 'Another generation cannot pay this barrier');
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(GroupAuthorityAgent::AGENT_TYPE, GroupAuthorityAgent::AGENT_TYPE));
        $holds->release($id);
        $state->released = new ReflectionMethod(SignalDispatcher::class, 'createReleasedAgentDispatch')->invoke(
            new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
            $holds->get($id), $this->workers, null,
        );
        $holds->begin($id, $state->released);
        self::assertSame($authority->get(), $state->released->groupOperation);
        $released = WeakReference::create($state->released);
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->join('g', ['seat' => 'new']);

        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);

        self::assertNull($state->released);
        self::assertNull($released->get(), 'The scheduler must clear the retained release slot');
        self::assertNull($holds->get($id));
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($authority->get());
        self::assertTrue($neighbor->hasWork());
        self::assertFalse($prefix->complete);
        self::assertFalse($prefix->failed);
        self::assertSame(7, $this->workers->pendingStopDispatch(), 'Cancellation cannot acknowledge its live captured neighbor');
        $this->drainScheduler();
        self::assertTrue($prefix->complete);
        self::assertFalse($prefix->failed);
        self::assertSame([], $state->peers);
        self::assertNull($state->active);
        self::assertFalse($neighbor->hasWork());
        self::assertNull($this->workers->pendingStopDispatch());
        self::assertSame('', $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null, []],
            [$this->params('g'), $this->mirrorParams('g'), $this->consumer->agent->operations]);
        $this->drainScheduler();
        self::assertSame('', $this->consumeWorker());
    }

    /** @return iterable<string, array{bool, bool}> Both owners together and each beside an independent prefix */
    public static function cancellationFailureOwners(): iterable
    {
        yield 'both' => [true, true];
        yield 'stop-only' => [true, false];
        yield 'browsers-only' => [false, true];
    }

    /**
     * @param bool $stopOwned Whether the stop prefix owns the canceled delivery
     * @param bool $browserOwned Whether the browser prefix owns the canceled delivery
     */
    #[DataProvider('cancellationFailureOwners')]
    public function testStaleCancellationDisposalFailureEscapesAndFailsOnlyItsOwningPrefixes(bool $stopOwned, bool $browserOwned): void
    {
        $this->join('g', ['seat' => 'old']);
        $dispatch = $this->prepared($this->operation(false, []));
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $state->stop = new SignalDispatchPrefix(1, $state->intake, [], 0, 0, 0);
        $state->browsers = new SignalDispatchPrefix(2, $state->intake, [], 0, 0, 0);
        if ($stopOwned) {
            $dispatch->stopPrefixId = $state->stop->id;
            $state->stop->captureActive($dispatch);
        }
        if ($browserOwned) {
            $dispatch->browserPrefixId = $state->browsers->id;
            $state->browsers->captureActive($dispatch);
        }
        $failure = new RuntimeException('canceled group operation disposal failed');
        $dispatch->physical = (static function () use ($failure): Generator {
            try {
                yield;
                yield;
            } finally {
                throw $failure;
            }
        })();
        $dispatch->physical->valid();
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->join('g', ['seat' => 'new']);
        $caught = null;
        try {
            $this->portion($dispatch, 1);
        } catch (Throwable $problem) {
            $caught = $problem;
        }
        self::assertSame($failure, $caught);
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        self::assertFalse($dispatch->hasWork());
        self::assertNull($dispatch->physical);
        self::assertNull($dispatch->groupOperation);
        self::assertSame($stopOwned, $state->stop->failed);
        self::assertSame($browserOwned, $state->browsers->failed);
        self::assertFalse($state->stop->complete);
        self::assertFalse($state->browsers->complete);
        self::assertSame('', $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null, []],
            [$this->params('g'), $this->mirrorParams('g'), $this->consumer->agent->operations]);
    }

    public function testReplacedRouterCancelsThePreparedCursorWithoutPinningItsSource(): void
    {
        $this->join('g', ['seat' => 'old']);
        $dispatch = $this->prepared($this->operation(false, []));
        $router = WeakReference::create(Hilos::$sr);
        $registry = WeakReference::create(new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue(Hilos::$sr));
        Hilos::$sr = new GroupAuthorityRouter();
        $this->join('g', ['seat' => 'new']);
        $this->drain($dispatch);
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        // The existing intake still owns preparation cleanup until the manager's final retirement.
        new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($this->manager);
        self::assertNull($router->get());
        self::assertNull($registry->get());
        self::assertSame('', $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null], [$this->params('g'), $this->mirrorParams('g')]);
    }

    public function testIndependentReentrantHoldDoesNotInheritTheOriginalGroupQualification(): void
    {
        $this->join('g', ['seat' => 'old']);
        $dispatch = $this->prepared($this->operation(false, []));
        $roster = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->manager);
        new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds')->setValue($roster, []);
        $independent = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::GROUP_UNSUBSCRIBE),
            new SignalName('other'), new WebSocketGroupUnsubscribeSignalDTO('D', 'other'));
        new ReflectionMethod(DaemonManager::class, 'deliverToAgentDestination')->invoke(
            $this->manager, SignalDispatcherFixture::direct($independent), $this->workers, null,
            new AgentDestination(GroupAuthorityAgent::AGENT_TYPE), $independent,
        );
        $holds = new ReflectionMethod(DaemonManager::class, 'agentSignalHolds')->invoke($this->manager);
        self::assertSame(1, $holds->getParkedCount());
        $id = $holds->candidates()->current();
        $this->receive(new WorkerGroupLeaveAllDTO(new GroupLeaveAllSignalData(['C'], throughMembershipGeneration: 0)));
        $this->join('g', ['seat' => 'new']);
        $this->drain($dispatch);
        self::assertSame(SignalDispatchPhase::Canceled, $dispatch->phase);
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(GroupAuthorityAgent::AGENT_TYPE, GroupAuthorityAgent::AGENT_TYPE));
        $holds->release($id);
        $released = new ReflectionMethod(SignalDispatcher::class, 'createReleasedAgentDispatch')->invoke(
            new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
            $holds->get($id), $this->workers, null,
        );
        $holds->begin($id, $released);
        $this->drain($released);
        $holds->settle($id);
        self::assertSame((new DaemonAgentMessageDTO(GroupAuthorityAgent::AGENT_TYPE, $independent))->toJson() . "\n", $this->consumeWorker());
        self::assertSame([['seat' => 'new'], null], [$this->params('g'), $this->mirrorParams('g')]);
    }

    /** @return BrowserDeliveryTarget Live socket whose formatting locale differs from its text variant */
    private function stringsTarget(): BrowserDeliveryTarget
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, StringsAuthorityTestHilos::class);
        Hilos::$rt = new class extends RtContext {
            public function configure(): void
            {
                $connection = SessionViewConnection::create('C', null);
                $connection->applyDiff([
                    SessionViewConnection::membershipGeneration => 4, SessionViewConnection::translationGeneration => 4,
                    SessionViewConnection::languageId => 7, SessionViewConnection::localeId => 12,
                    SessionViewConnection::translationVariantId => 18, SessionViewConnection::translationRevision => 2,
                ]);
                $states = SessionViewStates::init();
                $states->add($connection);
                $this->_stateCollections[BindUserGroupsRtContext::connections] = $states;
                $this->setRepresent(BindUserGroupsRtContext::connections, SessionViewConnections::class);
            }
        };
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        $target = $this->socketServer->clientTarget('C');
        self::assertSame(4, Hilos::$sr->observeLocalGroupGeneration($target, 4));
        return $target;
    }

    private function startStringsLibrary(): void
    {
        $roster = $this->manager->getAgentManagerDaemon();
        $agent = new I18nLibraryAgentDaemon();
        $agent->setWorkerClient($this->worker);
        $roster->addAgent(HilosAgentType::HILOS_I18N_LIBRARY, $agent, 1, true);
        $roster->handleAgentStarted(new WorkerAgentStartedDTO(HilosAgentType::HILOS_I18N_LIBRARY, HilosAgentType::HILOS_I18N_LIBRARY));
    }

    private function acceptStringsJoin(BrowserDeliveryTarget $target, string $group, string $operation): void
    {
        Hilos::$sr->subscribeLocalGroup($target, new GroupJoinSignalData($group, $target->acceptKey, [], 4), groupOperationId: $operation);
        self::assertNotNull(Hilos::$sr->confirmedGroupDestination($target, $group, 4, $operation));
    }

    /**
     * @param BrowserDeliveryTarget $target Original tab
     * @return Generator<int, void> Finite refresh walk started from the current accepted row
     */
    private function refreshWalk(BrowserDeliveryTarget $target): Generator
    {
        return new ReflectionMethod(DaemonManager::class, 'refreshTranslatedGroups')->invoke(
            $this->manager, $target, TabTranslationDecision::capture($target->acceptKey),
        );
    }

    /** @return DaemonAgentMessageDTO Actual numbered daemon-to-worker request */
    private function readRefresh(): DaemonAgentMessageDTO
    {
        $this->worker->write();
        $line = trim($this->readBytes($this->workerEnd));
        self::assertJson($line);
        $frame = WorkerDTO::factoryWorkerDTO($line);
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
        self::assertSame(HilosAgentType::HILOS_I18N_LIBRARY, $frame->agentId);
        self::assertNotNull($frame->deliveryId);
        $request = SignalDTO::fromArray($frame->signal->toArray());
        self::assertSame(SignalSource::DAEMON, $request->signalSource->getSource());
        self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $request->signalType->getType());
        self::assertSame(HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH, $request->signalName->getName());
        self::assertTrue(SignalDelivery::confirms($request));
        self::assertInstanceOf(AgentSignalData::class, $request->data);
        self::assertInstanceOf(TranslatedGroupRefreshSignalData::class, $request->data->data);
        return $frame;
    }

    /**
     * @param SignalDTO $signal Operation to prepare
     * @param ?PeerServer $peers Optional real peer transport
     * @return SignalDispatch Operation stopped exactly at its successful preparation boundary
     */
    private function prepared(SignalDTO $signal, ?PeerServer $peers = null): SignalDispatch
    {
        $dispatch = $this->operationWork($signal, $peers);
        for ($portion = 0; $portion < 20 && $dispatch->phase !== SignalDispatchPhase::Destinations; $portion++) {
            $this->portion($dispatch, 1);
        }
        self::assertSame(SignalDispatchPhase::Destinations, $dispatch->phase);
        return $dispatch;
    }

    /**
     * Isolates the final physical door after guarded preparation and selection. Keeping the
     * dispatch context while bypassing only the resume guard makes its last callback observable.
     *
     * @param SignalDispatch $dispatch Production continuation stopped at its final physical yield
     */
    private function finishPhysicalPortion(SignalDispatch $dispatch): void
    {
        $dispatch->runPortion(64);
        self::assertFalse($dispatch->hasWork());
    }

    /** @return array{Socket, Socket} Nonblocking connected endpoints */
    private function pair(): array
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
            $this->sockets[] = $socket;
        }
        return $pair;
    }

    /**
     * @param Socket $socket Local endpoint
     * @return PeerLink Registered active route to B
     */
    private function attachPeer(Socket $socket): PeerLink
    {
        $link = new PeerLink($socket, $this->peers, NodeIdentity::of('A', 'A', NodeRole::Master, []), false,
            new PlainSocketTransport($socket));
        $link->activate(NodeIdentity::of('B', 'B', NodeRole::Master, []));
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->peers, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->peers, $link);
        new ReflectionProperty(PeerServer::class, 'activeLinks')->setValue($this->peers, ['B' => $link]);
        return $link;
    }

    /**
     * @param WorkerDTO $frame Actual worker receipt to parse
     * @param ?int $nextUser Person bound during the identity write that precedes a cutoff
     */
    private function receive(WorkerDTO $frame, ?int $nextUser = null): void
    {
        if ($frame instanceof WorkerGroupLeaveAllDTO) {
            $master = Hilos::$sr;
            Hilos::$sr = $this->mirror;
            try {
                ExecutionContext::setCurrentAgentId(self::CONNECTION_OWNER);
                Hilos::$rt->connectionsRegistry()['C']->actions->bindUser($nextUser, resetMemberships: true);
                foreach ($this->consumeMirrorSignals() as $signal) {
                    if ($signal->data instanceof GroupLeaveAllSignalData) {
                        $frame = new WorkerGroupLeaveAllDTO($signal->data);
                    }
                }
            } finally {
                ExecutionContext::setCurrentAgentId(null);
                Hilos::$sr = $master;
            }
        }
        $bytes = $frame->toJson() . "\n";
        self::assertSame(strlen($bytes), socket_write($this->workerEnd, $bytes));
        $this->worker->read();
    }

    /**
     * @param string $group Admitted full name
     * @param array<string, mixed> $params Admitted params
     */
    private function join(string $group, array $params = []): void
    {
        $generation = GroupMembership::generation('C');
        self::assertNotNull($generation);
        if ($this->legacyAddressedFixture) {
            Hilos::$sr->subscribeToGroup('g', new WebSocketGroupSubscribeSignalDTO('C', $group, $params), $generation);
            return;
        }
        $target = $this->socketServer->clientTarget('C');
        self::assertNotNull($target);
        $this->manager->applyLocalGroupJoin($target, new GroupJoinSignalData($group, 'C', $params, $generation));
    }

    /** @return string Complete bytes delivered through the actual worker consumer */
    private function consumeWorker(): string
    {
        $this->worker->write();
        $bytes = $this->readBytes($this->workerEnd);
        foreach (explode("\n", trim($bytes)) as $line) {
            if ($line !== '') {
                $frame = WorkerDTO::factoryWorkerDTO($line);
                self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
                $this->consumeSignal($frame->signal);
            }
        }
        return $bytes;
    }

    /**
     * @param SignalDTO $original Ordinary client request
     * @param string $bytes Exact worker frame including delimiter
     * @param ?string $resolved Full name held by the original socket
     */
    private function assertGroupForward(SignalDTO $original, string $bytes, ?string $resolved = null): void
    {
        $frame = WorkerDTO::factoryWorkerDTO(trim($bytes));
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $frame);
        $expected = $this->forwardedGroupSignal($original, $frame->signal, $resolved);
        self::assertSame((new DaemonAgentMessageDTO(GroupAuthorityAgent::AGENT_TYPE, $expected))->toJson() . "\n", $bytes);
    }

    /**
     * @param SignalDTO $original Ordinary client request with the requested name
     * @param SignalDTO $forward Routed signal bearing the original generation and prepared operation
     * @param ?string $resolved Full name held by the original socket
     * @return SignalDTO Expected trusted envelope with the original client data
     */
    private function forwardedGroupSignal(SignalDTO $original, SignalDTO $forward, ?string $resolved): SignalDTO
    {
        $meta = [SignalDTO::GROUP_MEMBERSHIP_GENERATION => GroupMembership::generation('C')];
        if ($resolved !== null) {
            $meta[SignalDTO::RESOLVED_GROUP] = $resolved;
        }
        $id = $forward->meta[SignalDTO::GROUP_OPERATION_ID] ?? null;
        self::assertIsString($id);
        self::assertNotSame('', $id);
        $meta[SignalDTO::GROUP_OPERATION_ID] = $id;
        return new SignalDTO($original->signalSource, $original->signalType, $original->signalName, $original->data, $meta);
    }

    /** @return list<SignalDTO> Actual worker output drained in FIFO order */
    private function consumeMirrorSignals(): array
    {
        $signals = [];
        while (($signal = $this->mirror->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }
        return $signals;
    }

    /** @param SignalDTO $signal Decoded worker or peer operation */
    private function consumeSignal(SignalDTO $signal): void
    {
        $master = Hilos::$sr;
        Hilos::$sr = $this->mirror;
        try {
            new ReflectionMethod(WorkerManager::class, 'handleAgentMessage')->invoke(
                $this->consumer, new DaemonAgentMessageDTO(GroupAuthorityAgent::AGENT_TYPE, $signal),
            );
            if (Hilos::$sr->hasQueuedSignals() && $signal->data instanceof WebSocketGroupUpdateSubscriptionSignalDTO
                && isset($signal->meta[SignalDTO::RESOLVED_GROUP])) {
                $effect = Hilos::$sr->takeNextQueuedSignal();
                self::assertInstanceOf(GroupOperationDispatch::class, $effect);
                new ReflectionMethod(WorkerManager::class, 'dispatchGroupOperation')->invoke($this->consumer, $effect);
            }
        } finally {
            Hilos::$sr = $master;
        }
        if ($this->ipc->hasPendingWrite()) {
            $this->ipc->write();
            $this->worker->read();
            $this->drainScheduler();
            $this->worker->write();
            $this->ipc->read();
            $result = $this->ipc->getNextMessage();
            self::assertInstanceOf(GroupOperationResultDTO::class, $result);
            $this->consumer->handleDaemonMessage($result);
        }
    }

    /**
     * @param string $group Exact full group name
     * @return ?array<string, mixed> Params on the real worker mirror
     */
    private function mirrorParams(string $group): ?array
    {
        $registry = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue($this->mirror);
        return $registry->groupSubscriptionCandidates($group)->current()?->params;
    }

    /**
     * @param string $marker Payload marker
     * @return SignalDTO Actual group data
     */
    private function groupSignal(string $marker): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName('group_data'), new WebSocketSignalData(new SignalData(['marker' => $marker]), targetGroup: 'g'));
    }

    /**
     * @param SignalDTO $signal Original envelope
     * @return string Full expected physical bytes
     */
    private function peerBytes(SignalDTO $signal): string
    {
        return (new PeerClientSignalDTO('A', 'B', 'C', $signal))->toJson() . "\n";
    }

    /**
     * @param SignalDTO $signal Actual group signal
     * @param ?RemoteClientDestination $address Explicit address, otherwise production lazy placement
     * @return Generator<int, void> Production physical delivery
     */
    private function remoteWork(SignalDTO $signal, ?RemoteClientDestination $address = null): Generator
    {
        $candidate = $address ?? Hilos::$sr->destinationCandidates($signal)->current();
        self::assertInstanceOf(RemoteClientDestination::class, $candidate);
        $dispatch = new SignalDispatch($signal, static function (): Generator { yield; });
        return new ReflectionMethod(SignalDispatcher::class, 'walkSignalDestination')->invoke(
            new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
            $dispatch, $candidate, $this->workers, null, null, null, $this->peers,
        );
    }

    /**
     * @param bool $update Update rather than unsubscribe
     * @param array<string, mixed> $params Params
     * @param string $requested Original client name
     * @return SignalDTO Operation
     */
    private function operation(bool $update, array $params, string $requested = 'g'): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::WEBSOCKET),
            new SignalType($update ? SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION : SignalTypeConstants::GROUP_UNSUBSCRIBE),
            new SignalName($requested), $update ? new WebSocketGroupUpdateSubscriptionSignalDTO('C', $requested, $params)
                : new WebSocketGroupUnsubscribeSignalDTO('C', $requested));
    }

    /**
     * @param SignalDTO $signal Original operation
     * @param ?PeerServer $peers Optional real peer transport
     * @return SignalDispatch Production preparation and routing consumer
     */
    private function operationWork(SignalDTO $signal, ?PeerServer $peers = null): SignalDispatch
    {
        return new SignalDispatch($signal, fn(SignalDispatch $dispatch): Generator =>
            new ReflectionMethod(SignalDispatcher::class, 'walkSignal')->invoke(
                new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager),
                $dispatch, true, $this->workers, $this->socketServer, null, null, $peers,
            ));
    }

    /**
     * @param SignalDispatch $dispatch Original operation
     * @param int $steps Bounded step budget
     */
    private function portion(SignalDispatch $dispatch, int $steps): void
    {
        new ReflectionMethod(DaemonManager::class, 'signalDispatcher')->invoke($this->manager)->runSignalPortion($dispatch, $steps);
    }

    /** @param SignalDispatch $dispatch Original operation */
    private function drain(SignalDispatch $dispatch): void
    {
        for ($portion = 0; $portion < 20 && $dispatch->hasWork(); $portion++) {
            $this->portion($dispatch, 64);
        }
        self::assertFalse($dispatch->hasWork());
    }

    /** @return SignalDispatch Another captured lifetime that needs several scheduler portions */
    private function queueSlowCapturedDispatch(): SignalDispatch
    {
        $state = SignalDispatcherFixture::owner($this->manager)->signalDispatchState();
        $dispatch = new SignalDispatch(null, static function (): Generator {
            yield;
            for ($step = 0; $step < 130; $step++) {
                yield;
            }
        });
        $dispatch->peerFanoutId = ++$state->peerSequence;
        $state->peers[$dispatch->peerFanoutId] = $dispatch;
        return $dispatch;
    }

    /** Runs only the production scheduler's runnable portions; parked occupancy never drives this loop. */
    private function drainScheduler(): void
    {
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        for ($portion = 0; $portion < 100 && $runnable->invoke($this->manager); $portion++) {
            new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this->manager);
        }
        self::assertFalse($runnable->invoke($this->manager));
    }

    /** @param Generator<int, void> $work Retained physical cursor */
    private function finish(Generator $work): void
    {
        while ($work->valid()) {
            $work->next();
        }
    }

    /**
     * @param string $group Exact full name
     * @return ?array<string, mixed> Current params or absent membership
     */
    private function params(string $group): ?array
    {
        $registry = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue(Hilos::$sr);
        return $registry->groupSubscriptionCandidates($group)->current()?->params;
    }

    /**
     * @param Socket $socket Remote endpoint
     * @return string All currently available bytes, with no frame filtering
     */
    private function readBytes(Socket $socket): string
    {
        $bytes = '';
        while (true) {
            $length = socket_recv($socket, $part, 65536, MSG_DONTWAIT);
            if ($length === false) {
                self::assertContains(socket_last_error($socket), [SOCKET_EAGAIN, SOCKET_EWOULDBLOCK]);
                socket_clear_error($socket);
                return $bytes;
            }
            if ($length === 0) {
                return $bytes;
            }
            $bytes .= $part;
        }
    }
}

abstract class StringsAuthorityTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}

final class GroupAuthorityAgent extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = 'group_authority';

    /** @return bool This fixture shares its seeded worker */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}

final class GroupAuthorityRoster extends AgentManagerDaemon
{
    /**
     * @param string $agentType Fixture type
     * @param ?string $agentIndex Fixture index
     * @return AgentDaemonInterface Fixture agent
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new GroupAuthorityAgent();
    }
}

final class GroupAuthorityRouter extends SignalRouter
{
    /** @return ?string The seeded worker owns all group operations in this fixture */
    protected function getDefaultGroupSubscriptionAgentType(): ?string
    {
        return GroupAuthorityAgent::AGENT_TYPE;
    }
}

final class GroupAuthorityManager extends DaemonManager
{
    public int $encodedFrames = 0;

    /**
     * @param SignalDTO $signal Browser frame about to be encoded
     * @return ?string Production encoding
     */
    protected function encodeSignalFrame(SignalDTO $signal): ?string
    {
        ++$this->encodedFrames;
        return parent::encodeSignalFrame($signal);
    }

    /** @return SignalRouter Production lazy router with a fixture group owner */
    protected function createSignalRouter(): SignalRouter
    {
        return new GroupAuthorityRouter();
    }

    /** @return AgentManagerDaemon In-process agent roster */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new GroupAuthorityRoster();
    }
}

final class GroupAuthorityWorkers extends WorkerServer
{
    /** @param AgentManagerDaemon $roster Real agent-to-worker mapping */
    public function __construct(AgentManagerDaemon $roster)
    {
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $roster);
    }

    /** The fixture seeds a worker channel without starting a child process. */
    protected function onStart(): void
    {
    }
}

final class GroupAuthorityConsumer extends WorkerManager
{
    public readonly GroupAuthorityWorkerAgent $agent;

    public function __construct()
    {
        parent::__construct(1);
        $this->agent = new GroupAuthorityWorkerAgent();
        $this->agentManager->addAgent(GroupAuthorityAgent::AGENT_TYPE, $this->agent);
    }

    /** @return SignalRouter Worker mirror with the real group dispatcher */
    protected function createSignalRouter(): SignalRouter
    {
        return new GroupAuthorityMirrorRouter();
    }

    /** @return AgentManager Worker-local agents, without starting another process */
    protected function createAgentManager(): AgentManager
    {
        return new GroupAuthorityWorkerRoster();
    }
}

final class GroupAuthorityWorkerRoster extends AgentManager
{
    /**
     * @param string $agentType Fixture agent type
     * @param ?string $agentIndex Fixture index
     * @return AgentInterface Fixture worker agent
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new GroupAuthorityWorkerAgent();
    }
}

final class GroupAuthorityMirrorRouter extends SignalRouter
{
    /**
     * @param string $group Original singleton or addressed full name
     * @return ?GroupNameMatch Real group class for the worker update consumer
     */
    public function resolveGroupName(string $group): ?GroupNameMatch
    {
        return GroupNameMatch::resolve($group, ['g' => GroupAuthorityGroup::class]);
    }
}

final class GroupAuthorityWorkerAgent extends AbstractAgent
{
    public const string AGENT_TYPE = GroupAuthorityAgent::AGENT_TYPE;

    /** @var list<string> Group callbacks actually reached through WorkerManager */
    public array $operations = [];

    /**
     * @param WebSocketGroupUnsubscribeSignalDTO $data Original worker operation
     * @param string $source Original source
     * @param string $name Requested group
     */
    public function onSignalGroupUnsubscribe(WebSocketGroupUnsubscribeSignalDTO $data, string $source, string $name): void
    {
        $this->operations[] = SignalTypeConstants::GROUP_UNSUBSCRIBE;
    }

    /**
     * @param WebSocketGroupUpdateSubscriptionSignalDTO $data Original worker operation
     * @param string $source Original source
     * @param string $name Requested group
     */
    public function onSignalGroupUpdateSubscription(WebSocketGroupUpdateSubscriptionSignalDTO $data, string $source, string $name): void
    {
        $this->operations[] = SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION;
    }

    /** The fixture has no external resources. */
    public function onStop(): void
    {
    }
}

final class GroupAuthorityGroup extends AbstractGroup
{
    public const string GROUP = 'g';

    /**
     * @param string $acceptKey Admitted connection
     * @param array<string, string> $params Admitted params
     */
    protected function assertSubscribable(string $acceptKey, array $params): void
    {
    }
}
