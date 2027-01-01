<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionToken;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupSubscription;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\DataExport\DataExportGroup;
use Hilos\Hilos as HilosFacade;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\Library\I18nLibraryAgentDaemon;
use Hilos\I18n\LocaleTemplates;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use ReflectionMethod;
use ReflectionProperty;

/** Mounts one Chat worker and one socket master over a fresh runtime for each rollback scope. */
abstract class I18nStringsGroupEnvironment extends RollbackIntegrationTestCase implements SourceMirrorSubscriberInterface
{
    protected ChatAgent $chat;
    protected ChatWorkerManager $worker;
    protected WorkerDaemonClient $ipc;
    protected I18nLibraryAgentDaemon $libraryDaemon;
    protected WorkerClient $origin;
    protected DaemonManager $master;
    protected WebSocketServer $server;
    protected GroupSocketFixture $socket;

    /** @var list<array{SourceChange, SourceChangeProvenance, ?string}> First-use facts, their provenance and the agent at the write */
    protected array $creations = [];

    /** @var list<array{ReflectionProperty, mixed}> Process bindings replaced by the fixture */
    private array $bindings = [];
    private ChatDatabaseReader $database;
    private string|false $defaultLanguage;

    /**
     * @param SourceChange $change Local view change, including rollback repairs
     * @param SourceChangeProvenance $provenance Origin of the change
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($change->isRt() && $change->sourceKey === HilosUsedStringGroup::RT_COLLECTION && $change->mutationType === TableMutationType::Create) {
            $this->creations[] = [$change, $provenance, ExecutionContext::currentAgentId()];
        }
    }

    /** Keep the caller's claims and reader readiness, including those held under the same agent ids. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->defaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        $this->database = new ChatDatabaseReader();
        $this->database->open();
        foreach ([
            HilosFacade::class => ['db', 'rt', 'browser', 'appClass', 'sr'],
            SourceInterestRegistry::class => ['byConsumer', 'states'],
            SourceChangeBus::class => ['mirrors'],
            TruthSourceRegistry::class => ['sources'],
            RtTruthSourceRegistry::class => ['sources'],
        ] as $class => $fields) {
            foreach ($fields as $field) {
                $property = new ReflectionProperty($class, $field);
                $this->bindings[] = [$property, $property->getValue()];
            }
        }

        Hilos::initBrowser();
        Hilos::$db = new ChatDbContext();
        Hilos::$db->configure();
        Hilos::$rt = new ChatRtContext();
        Hilos::$rt->mountFeatureRuntime(array_map(new FeatureRegistry()->definition(...), Hilos::features()));
        Hilos::$rt->configure();
        Hilos::$rt->assertFeatureRuntimeIntact();
        Hilos::$rt->declareProcessWideReads();
        Hilos::$rt->bindStateCollectionNames();
        SourceChangeBus::subscribe($this);

        $this->worker = new ChatWorkerManager(1);
        $agents = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($this->worker);
        $this->chat = new ChatAgent();
        foreach ([$this->chat, new I18nLibraryAgent()] as $agent) {
            OwnershipDeclaration::claimAll($agent);
            $agents->addAgent($agent->getId(), $agent);
        }

        // Share the fixture's actual IPC so the worker owns both the wait and its continuation.
        $this->socket = new GroupSocketFixture();
        $this->libraryDaemon = new I18nLibraryAgentDaemon();
        $this->master = new ReflectionProperty(GroupSocketFixture::class, 'master')->getValue($this->socket);
        $this->server = new ReflectionProperty(GroupSocketFixture::class, 'server')->getValue($this->socket);
        $this->origin = new ReflectionProperty(GroupSocketFixture::class, 'origin')->getValue($this->socket);
        $this->ipc = new ReflectionProperty(GroupSocketFixture::class, 'ipc')->getValue($this->socket);
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($this->worker, $this->ipc);
    }

    /** Seed the reference pairs through the same owner the group runs under. */
    protected function setUpInTransaction(): void
    {
        ExecutionContext::run(new ExecutionFrame(I18nLibraryAgent::AGENT_TYPE), static function (): void {
            foreach (['en' => 'English', 'ru' => 'Русский', 'he' => 'עברית'] as $code => $name) {
                $language = Hilos::$db->languages[$code] ?? Hilos::$db->languages->actions->create($code, $name, $code === 'he');
                $language->actions->switchOn();
                $locale = Hilos::$db->locales[$code] ?? Hilos::$db->locales->actions->create($language, null, LocaleTemplates::firsts());
                $locale->actions->switchOn();
            }
        });
    }

    /** Restore the original installation even when setup or an assertion failed. */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            $this->assertCreationSignals(...),
            function (): void {
                if (isset($this->socket)) {
                    $this->socket->close();
                }
            },
            function (): void {
                foreach ($this->bindings as [$property, $value]) {
                    $property->setValue(null, $value);
                }
                $this->bindings = [];
            },
            fn () => $this->database->restore(),
            fn () => putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . ($this->defaultLanguage === false ? '' : '=' . $this->defaultLanguage)),
        );
    }

    /**
     * Rollback discards after-commit reactions. Exercise the outbound subscriber separately on the
     * actual creation facts once the scope has closed, without committing any fixture data.
     */
    private function assertCreationSignals(): void
    {
        foreach ($this->creations as [$creation, $provenance]) {
            new OutboundRtSyncSubscriber()->onSourceChange($creation, $provenance);
            $signal = Hilos::$sr->takeNextQueuedSignal();
            self::assertSame(SignalConstants::RT_SYNC_CREATED, $signal?->signalType->getType());
            self::assertInstanceOf(RtSyncCreatedSignalData::class, $signal->data);
            self::assertSame(HilosUsedStringGroup::RT_COLLECTION, $signal->data->collectionKey);
            self::assertSame('layout', $signal->data->stateId);
            self::assertSame(['groupKey' => 'layout'], $signal->data->row);
            self::assertSame($creation->origin, $signal->data->origin);
            self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        }
    }
}

/** Public translation groups answer the exact accepted entry and remember successful use across members. */
#[IntegrationTest]
final class I18nStringsGroupTest extends I18nStringsGroupEnvironment
{
    private const string LAYOUT = 'hilos_strings:layout';
    private const string TAB = 'strings-tab';
    private const string MEMBER_TAB = 'strings-member';

    /** A catalog lookup and each refusal leave both the socket and the usage collection untouched. */
    public function testReadingAndRefusedAddressesNeverJoinOrMarkTheGroup(): void
    {
        $this->assertUnused();
        self::assertNotNull(Hilos::translationCatalog()?->group('layout')?->findString('menu_logout'));
        $this->openTab(self::TAB, null, 'ru');
        self::assertSame('Выйти', TabTranslations::forConnection(self::TAB)?->reader->groupString('layout', 'menu_logout')->text);
        self::assertNull($this->socket->router->groupSubscriptionName(self::TAB, 'hilos_strings'));
        $this->assertUnused();

        foreach ([
            ['hilos_strings', 400, 'group_address_mismatch', "Group 'hilos_strings' does not answer to the name 'hilos_strings'"],
            ['hilos_strings:', 400, 'group_address_mismatch', "Group 'hilos_strings' does not answer to the name 'hilos_strings:'"],
            ['hilos_strings:old_banner', 404, 'group_not_served', 'Unknown translation group'],
            ['hilos_strings:Layout', 404, 'group_not_served', 'Unknown translation group'],
            ['hilos_strings:layout:menu', 404, 'group_not_served', 'Unknown translation group'],
        ] as [$group, $status, $code, $message]) {
            $request = $this->dispatchGroup(SignalTypeConstants::GROUP_SUBSCRIBE, new WebSocketGroupSubscribeSignalDTO(self::TAB, $group));
            $attempt = $request->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID];
            self::assertNotEmpty($attempt);
            $this->assertRefusal($group, $status, $code, $message, [SignalDTO::GROUP_JOIN_ATTEMPT_ID => $attempt]);
            self::assertNull($this->socket->router->groupSubscriptionName(self::TAB, 'hilos_strings'));
            $this->assertUnused();
        }
    }

    /** Master acceptance alone cannot publish either the first use or the initial response. */
    public function testGuestUseStartsWhenTheLibraryConsumesTheAppliedJoin(): void
    {
        $this->openTab(self::TAB, null, 'ru');
        $this->assertUnused();
        $join = $this->pendingJoin(self::TAB, ['language' => 'en', 'key' => 'old_banner', 'menu_logout' => 'Exit']);
        self::assertNull($this->socket->router->groupSubscriptionName(self::TAB, self::LAYOUT));
        $this->assertUnused();

        $receipt = $this->applyJoin($join);
        $this->assertUnused();
        $this->consumeJoin(self::TAB, $receipt, self::layout('ru', 'Выйти', 'Обзор'), 1);
        $this->assertUsedOnce(self::TAB);
    }

    /** Overlapping joins keep their recipients, and a repeat reads the newly settled language. */
    public function testEachTabGetsItsOwnLanguageAndARepeatReadsTheNewPair(): void
    {
        $this->openTab(self::TAB, null, 'ru');
        $this->openTab(self::MEMBER_TAB, 42, 'en');
        $guest = $this->pendingJoin(self::TAB);
        $member = $this->pendingJoin(self::MEMBER_TAB);
        $english = $this->applyJoin($member);
        $this->consumeJoin(self::MEMBER_TAB, $english, self::layout('en', 'Sign out', 'Overview'), 1);
        $this->assertUsedOnce(self::MEMBER_TAB);
        $russian = $this->applyJoin($guest);
        $this->consumeJoin(self::TAB, $russian, self::layout('ru', 'Выйти', 'Обзор'), 1);
        $this->assertUsedOnce(self::MEMBER_TAB);

        $this->applyGuestSession('he');
        self::assertSame($guest->operation->membershipGeneration, GroupMembership::generation(self::TAB));
        self::assertSame(1, Hilos::$rt->sessionConnectionsRegistry()[self::MEMBER_TAB]->translationRevision);
        $this->assertMembership(self::TAB, $russian);
        $this->assertMembership(self::MEMBER_TAB, $english);
        $hebrew = $this->applyJoin($this->pendingJoin(self::TAB));
        self::assertNotSame($russian->groupOperationId, $hebrew->groupOperationId);
        $this->consumeJoin(self::TAB, $hebrew, self::layout('he', 'התנתקות', 'סקירה כללית'), 2);
        $this->assertUsedOnce(self::MEMBER_TAB);
    }

    /** The empty snapshot counts once. An update changes the held params and the last leave ends membership. */
    public function testUndecidedLanguageCountsAndUseSurvivesUpdateAndLastLeave(): void
    {
        $this->openTab(self::TAB, null, null);
        self::assertNull(TabTranslations::forConnection(self::TAB));
        $receipt = $this->applyJoin($this->pendingJoin(self::TAB));
        $this->consumeJoin(self::TAB, $receipt, [], null);
        $this->assertUsedOnce(self::TAB);

        $params = ['language' => 'ru'];
        $request = $this->dispatchGroup(
            SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION,
            new WebSocketGroupUpdateSubscriptionSignalDTO(self::TAB, self::LAYOUT, $params),
        );
        $update = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $update);
        self::assertSame(ConnectionsOrderKind::UpdateGroup, $update->operation->kind);
        self::assertSame($request->meta[SignalDTO::GROUP_OPERATION_ID], $update->operation->groupOperationId);
        $this->assertUsedOnce(self::TAB);
        $updated = $this->applyOrder($update);
        self::assertSame(ConnectionOrderResult::Applied, $updated->groupResult);
        $this->deliver($updated);
        self::assertSame([], iterator_to_array($this->ipc->pendingGroupConnections()));
        $this->assertMembership(self::TAB, $receipt, $params);
        $this->assertUsedOnce(self::TAB);

        $this->dispatchGroup(SignalTypeConstants::GROUP_UNSUBSCRIBE, new WebSocketGroupUnsubscribeSignalDTO(self::TAB, self::LAYOUT));
        self::assertNull($this->socket->router->groupSubscriptionName(self::TAB, self::LAYOUT));
        $this->assertUsedOnce(self::TAB);
    }

    /** The old generation loses its wait. A current entry whose reader fails gets one scoped refusal. */
    public function testStaleJoinAndFailedContentBeforeFirstSuccessDoNotCount(): void
    {
        $this->openTab(self::TAB, 42, 'ru');
        $old = $this->pendingJoin(self::TAB);
        $late = $this->applyJoin($old);
        $this->applyGuestSession('ru');
        self::assertNull(Hilos::$browser->connectionIdentity(self::TAB)->userId);
        self::assertGreaterThan($old->operation->membershipGeneration, GroupMembership::generation(self::TAB));
        self::assertFalse(($old->current)());
        self::assertNull($this->socket->router->groupSubscriptionName(self::TAB, self::LAYOUT));
        self::assertSame([self::TAB], iterator_to_array($this->ipc->pendingGroupConnections()));
        $this->deliver($late);
        self::assertSame([], iterator_to_array($this->ipc->pendingGroupConnections()));
        $this->assertUnused();

        $receipt = $this->applyJoin($this->pendingJoin(self::TAB));
        $this->assertUnused();
        $revision = Hilos::$rt->sessionConnectionsRegistry()[self::TAB]->translationRevision;
        self::assertSame(2, $revision);
        // Break the default-language read only after admission, while this generation still holds.
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=unknown');
        try {
            $this->deliver($receipt);
        } finally {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        }
        $this->assertRefusal(self::LAYOUT, 500, 'internal_error', 'Internal error during group subscription', [
            SignalDTO::GROUP_OPERATION_ID => $receipt->groupOperationId,
            SignalDTO::RESOLVED_GROUP => self::LAYOUT,
        ], $revision);
        $this->assertMembership(self::TAB, $receipt);
        $this->assertUnused();
    }

    /**
     * @param string $tag Expected catalog tag
     * @param string $logout Expected sign-out caption
     * @param string $overview Expected overview tab caption
     * @return list<array<string, mixed>> Complete layout strings in catalog order
     */
    private static function layout(string $tag, string $logout, string $overview): array
    {
        return [
            ['key' => 'menu_logout', 'tag' => $tag, 'params' => [], 'number' => null, 'text' => $logout],
            ['key' => 'tab_overview', 'tag' => $tag, 'params' => [], 'number' => null, 'text' => $overview],
        ];
    }

    /**
     * @param string $key Socket address
     * @param ?int $userId Identity known to the connection owner
     * @param ?string $language Settled countryless pair, absent before a decision
     */
    private function openTab(string $key, ?int $userId, ?string $language): void
    {
        $this->socket->open($key);
        ExecutionContext::run(new ExecutionFrame($this->chat->getId(), $key), static function () use ($key, $userId, $language): void {
            $actions = Hilos::$rt->connections->actions;
            $actions->register($key, $userId, SessionToken::mint());
            if ($language !== null) {
                $actions->setTabLanguage(
                    $key, TabLadderInputs::fromRow(null), Hilos::$db->languages[$language]->id, Hilos::$db->locales[$language]->id,
                );
            }
        });
        $identity = Hilos::$browser->connectionIdentity($key);
        self::assertFalse($identity->pending);
        self::assertSame($userId, $identity->userId);
        $this->assertTabPair($key, $language);
    }

    /**
     * @param string $key Address read by the group
     * @param ?string $language Expected countryless pair
     */
    private function assertTabPair(string $key, ?string $language): void
    {
        $row = Hilos::$rt->sessionConnectionsRegistry()[$key];
        self::assertNotNull($row);
        self::assertSame($language === null ? null : Hilos::$db->languages[$language]->id, $row->languageId);
        self::assertSame($language === null ? null : Hilos::$db->locales[$language]->id, $row->localeId);
        self::assertSame($language, TabTranslations::forConnection($key)?->reader->groupString('layout', 'menu_logout')->tag);
    }

    /** @param string $language Browser preference delivered to the owner on a new guest session frame */
    private function applyGuestSession(string $language): void
    {
        $state = new SessionStateSignalData(
            Hilos::$rt->connections[self::TAB]->sessionToken, null, null, [self::TAB], acceptLanguage: $language,
        );
        $this->deliver(new DaemonAgentMessageDTO($this->chat->getId(), new SignalDTO(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SESSIONS_LIBRARY),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_SESSION_STATE),
            new AgentSignalData($state),
        )));
        $leave = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $leave);
        self::assertSame(ConnectionsOrderKind::LeaveGroupFamily, $leave->operation->kind);
        self::assertSame(DataExportGroup::NAME, $leave->operation->family);
        self::assertTrue($leave->socketReplies?->isPending());
        $receipt = $this->applyOrder($leave);
        self::assertSame(ConnectionOrderResult::Absent, $receipt->groupResult);
        $this->deliver($receipt);
        self::assertTrue($leave->socketReplies->permitsReply());
        ExecutionContext::run(new ExecutionFrame($this->chat->getId()), $this->chat->onTick(...));

        $handshake = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(WebSocketSignalData::class, $handshake?->data);
        self::assertSame($leave->socketReplies, Hilos::$sr->groupReplyReceipt($handshake));
        self::assertSame(self::TAB, $handshake->data->targetAcceptKey);
        self::assertInstanceOf(HandshakeResponseSignalData::class, $handshake->data->data);
        self::assertSame($language, $handshake->data->data->tabLanguage[TabLanguage::languageCode]);
        self::assertSame(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, Hilos::$sr->takeNextQueuedSignal()?->signalName->getName());
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        $this->assertTabPair(self::TAB, $language);
    }

    /**
     * @param string $type Browser operation
     * @param WebSocketGroupSubscribeSignalDTO|WebSocketGroupUpdateSubscriptionSignalDTO|WebSocketGroupUnsubscribeSignalDTO $data Original request
     * @return SignalDTO Request with the address and attempt prepared by the socket master
     */
    private function dispatchGroup(
        string $type,
        WebSocketGroupSubscribeSignalDTO|WebSocketGroupUpdateSubscriptionSignalDTO|WebSocketGroupUnsubscribeSignalDTO $data,
    ): SignalDTO {
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType($type), new SignalName($data->group), $data);
        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertEquals([new AgentDestination(I18nLibraryAgent::AGENT_TYPE)], $destinations);
        $workerRouter = Hilos::$sr;
        try {
            Hilos::$sr = $this->socket->router;
            $dispatch = new SignalDispatch($signal, static fn () => yield);
            $dispatch->clientTarget = $this->target($data->acceptKey);
            $prepare = new ReflectionMethod(DaemonManager::class, 'prepareGroupSubscriptionOperation');
            iterator_to_array($prepare->invoke($this->master, $dispatch, $signal));
            $prepared = $dispatch->getSignal();
            self::assertNotNull($prepared);
            self::assertTrue($dispatch->groupOperation?->isCurrent());
            self::assertSame(GroupMembership::generation($data->acceptKey), $prepared->meta[SignalDTO::GROUP_MEMBERSHIP_GENERATION]);
            $this->origin->rememberBrowserGroupAdmission($prepared, $this->libraryDaemon);
        } finally {
            Hilos::$sr = $workerRouter;
        }
        $this->deliver(new DaemonAgentMessageDTO($destinations[0]->agentType, $prepared));

        return $prepared;
    }

    /**
     * @param string $key Connection requesting the layout
     * @param array<string, string> $params Extra subscription params
     * @return GroupOperationDispatch Admitted join still waiting for the socket master
     */
    private function pendingJoin(string $key, array $params = []): GroupOperationDispatch
    {
        $request = $this->dispatchGroup(SignalTypeConstants::GROUP_SUBSCRIBE, new WebSocketGroupSubscribeSignalDTO($key, self::LAYOUT, $params));
        $join = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $join);
        self::assertSame(ConnectionsOrderKind::JoinGroup, $join->operation->kind);
        self::assertSame($key, $join->acceptKey);
        self::assertSame(self::LAYOUT, $join->operation->group);
        self::assertSame($params, $join->operation->params);
        self::assertSame($request->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID], $join->operation->groupJoinAttemptId);
        self::assertSame(GroupMembership::generation($key), $join->operation->membershipGeneration);
        self::assertTrue($join->current?->__invoke());
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());

        return $join;
    }

    /**
     * @param GroupOperationDispatch $join Original worker queue entry
     * @return GroupOperationResultDTO Accepted membership before the worker consumes the receipt
     */
    private function applyJoin(GroupOperationDispatch $join): GroupOperationResultDTO
    {
        $receipt = $this->applyOrder($join);
        self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        self::assertNotEmpty($receipt->groupOperationId);
        $this->assertMembership($join->acceptKey, $receipt, $join->operation->params);
        self::assertSame([$join->acceptKey], iterator_to_array($this->ipc->pendingGroupConnections()));
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());

        return $receipt;
    }

    /**
     * Drive the socket pair as in GroupSocketFixture::apply(), keeping the worker's request and browser attempt ids.
     *
     * @param GroupOperationDispatch $order Operation whose original worker wait must own the receipt
     * @return GroupOperationResultDTO One terminal receipt, still to be delivered to the worker
     */
    private function applyOrder(GroupOperationDispatch $order): GroupOperationResultDTO
    {
        new ReflectionMethod(WorkerManager::class, 'dispatchGroupOperation')->invoke($this->worker, $order);
        self::assertSame([$order->acceptKey], iterator_to_array($this->ipc->pendingGroupConnections()));
        $this->ipc->write();

        $workerRouter = Hilos::$sr;
        try {
            Hilos::$sr = $this->socket->router;
            $this->origin->read();
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
            do {
                $dispatch->invoke($this->master);
            } while ($runnable->invoke($this->master));
            $this->origin->write();
            $this->ipc->read();
            $receipt = $this->ipc->getNextMessage();
            self::assertInstanceOf(GroupOperationResultDTO::class, $receipt);
            self::assertNull($this->ipc->getNextMessage());

            return $receipt;
        } finally {
            Hilos::$sr = $workerRouter;
        }
    }

    /** @param DaemonAgentMessageDTO|GroupOperationResultDTO $frame Worker input, with its handler's execution frame scoped to this call */
    private function deliver(DaemonAgentMessageDTO|GroupOperationResultDTO $frame): void
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->worker->handleDaemonMessage($frame));
    }

    /**
     * @param string $key Original connection
     * @return BrowserDeliveryTarget Live transport indexed at the master
     */
    private function target(string $key): BrowserDeliveryTarget
    {
        $target = $this->server->clientTarget($key);
        self::assertNotNull($target);

        return $target;
    }

    /**
     * @param string $key Connection holding the membership
     * @param GroupOperationResultDTO $receipt Exact entry expected to still be current
     * @param array<string, string> $params Expected current params
     */
    private function assertMembership(string $key, GroupOperationResultDTO $receipt, array $params = []): void
    {
        $destination = $this->socket->router->confirmedGroupDestination(
            $this->target($key), self::LAYOUT, GroupMembership::generation($key), $receipt->groupOperationId,
        );
        self::assertInstanceOf(GroupSubscription::class, $destination?->subscription);
        self::assertSame($params, $destination->subscription->params);
        self::assertNull($destination->subscription->pageScope);
    }

    /**
     * @param string $key Tab that requested the layout
     * @param GroupOperationResultDTO $receipt Receipt parsed from the real join
     * @param list<array<string, mixed>> $strings Full expected snapshot
     * @param ?int $expectedRevision Expected sequence of the tab's independently established decision
     */
    private function consumeJoin(string $key, GroupOperationResultDTO $receipt, array $strings, ?int $expectedRevision): void
    {
        $revision = Hilos::$rt->sessionConnectionsRegistry()[$key]->translationRevision;
        self::assertSame($expectedRevision, $revision);
        $this->deliver($receipt);
        self::assertSame([], iterator_to_array($this->ipc->pendingGroupConnections()));
        $frame = $this->takeAnswer($key, SignalTypeConstants::GROUP_RESPONSE, [
            SignalDTO::GROUP_OPERATION_ID => $receipt->groupOperationId,
            SignalDTO::RESOLVED_GROUP => self::LAYOUT,
        ]);
        self::assertInstanceOf(GroupResponseSignalData::class, $frame->data);
        self::assertInstanceOf(SignalData::class, $frame->data->payload);
        self::assertSame($revision, $frame->data->translationRevision);
        $expected = ['group' => self::LAYOUT];
        if ($revision !== null) {
            $expected['translationRevision'] = $revision;
        }
        self::assertSame($expected + ['payload' => ['strings' => $strings]], $frame->data->toArray());
    }

    /**
     * @param string $group Requested name
     * @param int $status Expected status
     * @param string $code Domain refusal
     * @param string $message Explanation for this request
     * @param array<string, string> $meta Attempt or accepted membership the refusal belongs to
     * @param ?int $revision Current decision for an accepted group, absent for an early refusal
     */
    private function assertRefusal(string $group, int $status, string $code, string $message, array $meta, ?int $revision = null): void
    {
        $frame = $this->takeAnswer(self::TAB, SignalConstants::SUBSCRIPTION_GROUP_ERROR, $meta);
        self::assertInstanceOf(GroupSubscriptionErrorSignalData::class, $frame->data);
        self::assertSame($revision, $frame->data->translationRevision);
        $expected = ['group' => $group];
        if ($revision !== null) {
            $expected['translationRevision'] = $revision;
        }
        self::assertSame($expected + ['httpCode' => $status, 'errorCode' => $code, 'message' => $message], $frame->data->toArray());
    }

    /**
     * @param string $key Sole intended recipient
     * @param string $name Expected browser signal
     * @param array<string, string> $meta Original socket operation
     * @return WebSocketSignalData Restored envelope after the worker IPC round trip
     */
    private function takeAnswer(string $key, string $name, array $meta): WebSocketSignalData
    {
        $queued = Hilos::$sr->takeNextQueuedSignal();
        self::assertNotNull($queued);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        $signal = SignalDTO::fromArray($queued->toArray());
        self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
        self::assertSame($name, $signal->signalName->getName());
        self::assertSame([SignalDTO::GROUP_MEMBERSHIP_GENERATION => GroupMembership::generation($key)] + $meta, $signal->meta);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($key, $signal->data->targetAcceptKey);
        self::assertNull($signal->data->targetGroup);
        self::assertNull($signal->data->targetSessionTokenHash);

        return $signal->data;
    }

    /** No mark, no creation event and no queued operation or answer. */
    private function assertUnused(): void
    {
        self::assertCount(0, Hilos::$rt->hilosUsedStringGroups);
        self::assertSame([], $this->creations);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
    }

    /** @param string $firstReader Connection whose accepted join produced the one creation */
    private function assertUsedOnce(string $firstReader): void
    {
        self::assertSame(['layout' => ['groupKey' => 'layout']], Hilos::$rt->hilosUsedStringGroups->toArray());
        self::assertCount(1, $this->creations);
        [$creation, $provenance, $agentId] = $this->creations[0];
        self::assertSame(SourceChangeProvenance::LocalWrite, $provenance);
        self::assertSame(I18nLibraryAgent::AGENT_TYPE, $agentId);
        self::assertSame($firstReader, $creation->origin);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
    }
}
