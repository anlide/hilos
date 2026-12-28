<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Constants\AgentType;
use Demo\Chat\Core\Daemon\ChatAgentManagerDaemon;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Pages\Hilos\ProfileSecurityPage;
use Demo\Chat\Pages\MainPage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\SecondFactor\DTO\ProfileSecondFactorResetWaitSetActionDTO;
use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionToken;
use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageReassessmentSource;
use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\GroupSubscription;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Session as EntitySession;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\PasskeyCredential;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Testing\BreaksOrmState;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

/**
 * Bridges the production chat socket master and chat worker over real AF_UNIX WebSocket pairs
 * and serialized worker IPC so identity changes and page delivery run end to end.
 */
trait ChatProfileSocketBridge
{
    protected const string GUEST_TAB = 'chat-security-guest';
    protected const string TAB_ONE = 'chat-security-tab-one';
    protected const string TAB_TWO = 'chat-security-tab-two';
    protected const string NEIGHBOR_TAB = 'chat-security-neighbor';
    protected const string FOLDED_TAB = 'chat-security-folded';

    private const string UPLOAD_WRITER = 'chat-security-upload-writer';

    protected AgentManager $agents;
    protected ChatProfileSecurityTestWorkerServer $workerServer;

    /** @var array<string, list<string>> Worker-emitted group joins recorded across the scenario */
    protected array $workerGroupJoins = [];

    private ?ChatDatabaseReader $databaseReader = null;
    private ?ChatPageRuntime $runtime = null;
    private ChatWorkerManager $worker;
    private ChatSignalRouter $workerRouter;
    private ChatProfileSecurityTestMaster $master;
    private ChatSignalRouter $masterRouter;
    private ChatProfileSecurityTestWebSocketServer $socketServer;

    /** @var array<string, array{ChatProfileSecurityTestClient, Socket}> Connected browser sockets by accept key */
    private array $sockets = [];

    /** @var list<array{ReflectionProperty, array<string, mixed>}> Process reader interest before the case */
    private array $previousInterest = [];

    /** Mounts the production chat worker alongside a real socket master with ChatSignalRouter. */
    protected function openSocketBridge(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
        Hilos::$db->forgetLoadedDataForTest();
        $this->runtime = new ChatPageRuntime();

        foreach ([TruthSourceRegistry::class, RtTruthSourceRegistry::class] as $registry) {
            new ReflectionProperty($registry, 'sources')->setValue(null, []);
        }
        foreach (['states', 'byConsumer'] as $name) {
            $property = new ReflectionProperty(SourceInterestRegistry::class, $name);
            $this->previousInterest[] = [$property, $property->getValue()];
            $property->setValue(null, []);
        }

        $this->runtime->open(AgentType::CHAT, new ChatSignalRouter(), AgentType::CHAT, adminView: false);
        ExecutionContext::setCurrentAgentId(null);
        RtTruthSourceRegistry::register(HilosUpload::RT_COLLECTION, TruthSourceKeys::all(), self::UPLOAD_WRITER);
        Hilos::$db->declareProcessWideReads();
        Hilos::$rt->declareProcessWideReads();

        $this->worker = new ChatWorkerManager(1);
        self::assertInstanceOf(ChatSignalRouter::class, Hilos::$sr);
        $this->workerRouter = Hilos::$sr;
        $this->agents = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($this->worker);
        Hilos::$browser->bindPageResender($this->worker);
        Hilos::$browser->bindSourceOwnerLocator($this->worker);

        $this->master = new ChatProfileSecurityTestMaster();
        self::assertInstanceOf(ChatSignalRouter::class, Hilos::$sr);
        $this->masterRouter = Hilos::$sr;
        $this->masterRouter->setSubscriptionCleanup($this->master->deliveryCleanup());
        $this->socketServer = new ChatProfileSecurityTestWebSocketServer();
        $this->workerServer = new ChatProfileSecurityTestWorkerServer($this->master->getAgentManagerDaemon());
        $this->master->registerServer($this->socketServer);
        $this->master->registerServer($this->workerServer);
        $this->master->rtCopyConfirmation()->awaitPeers(true);
        $this->master->rtCopyConfirmation()->announce([ChatRtContext::connections], [], null);

        Hilos::$sr = $this->workerRouter;
        $this->workerGroupJoins = [];
    }

    /** Starts the chat room agent and users library for the socket bridge. */
    protected function startChatAndUsersLibrary(): void
    {
        $this->startAgent(AgentType::CHAT);
        $this->startAgent(HilosAgentType::HILOS_USERS_LIBRARY);
    }

    /** Closes every browser socket, retires master native owners, and restores process globals. */
    protected function closeSocketBridge(): void
    {
        FixtureCleanup::run(
            fn () => $this->closeMasterAndSockets(),
            static fn () => AccountStandingResolver::forgetAll(),
            static fn () => RtStaleness::reset(),
            static fn () => SourceInterestRegistry::readsWhatItMounts(),
            function (): void {
                foreach ($this->previousInterest as [$property, $value]) {
                    $property->setValue(null, $value);
                }
                $this->previousInterest = [];
            },
            fn () => $this->runtime?->close(),
            fn () => $this->databaseReader?->restore(),
            static fn () => gc_collect_cycles(),
        );
    }

    /**
     * Starts an agent in the production chat worker and marks it ready on the socket master.
     *
     * @param string $agentType Agent type constant
     * @param ?string $agentIndex Optional instance index
     * @return string Full started agent id
     */
    protected function startAgent(string $agentType, ?string $agentIndex = null): string
    {
        $agentId = $this->agents->buildAgentId($agentType, $agentIndex);
        self::assertNotNull($agentId);
        $this->inWorker(function () use ($agentId): void {
            ExecutionContext::run(
                new ExecutionFrame(),
                fn () => $this->worker->handleDaemonMessage(new AgentStartDTO($agentId, array_keys($this->sockets))),
            );
            while ($this->workerRouter->getNextQueuedSignal() !== null) {
            }
        });
        self::assertTrue($this->agents->hasAgent($agentId));
        $this->master->markAgentStarted($agentId);

        return $agentId;
    }

    /**
     * Inserts a durable person row for the test scenario.
     *
     * @param string $name Display name
     * @return int New user id
     */
    protected static function createPerson(string $name): int
    {
        Database::sql('INSERT INTO hilos_user (name, admin, block) VALUES (?, 0, 0)', [$name]);

        return Database::lastInsertId();
    }

    /**
     * Seeds sign-in identities, passkey credential, confirmed authenticator app, and backup codes for one person.
     *
     * @param int $userId Person to seed security facts for
     * @param string $appLabel Confirmed authenticator label
     * @return array{0: int, 1: int, 2: int} OAuth identity id, passkey identity id, and passkey credential id
     */
    protected static function seedSecurityFacts(int $userId, string $appLabel): array
    {
        $now = TimeHelper::nowMs();
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, provider, verified, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::OAUTH, 'github:security-' . $userId, 'github', $now, $now],
        );
        $oauthIdentityId = Database::lastInsertId();
        $credentialId = 'cred-security-' . $userId;
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at)'
            . ' VALUES (?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::PASSKEY, $credentialId, $now, $now],
        );
        $passkeyIdentityId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_passkey_credential'
            . ' (identity_id, user_id, credential_id, public_key, algorithm, sign_count, user_handle, label, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [
                $passkeyIdentityId,
                $userId,
                $credentialId,
                '-----BEGIN PUBLIC KEY-----',
                PasskeyAlgorithm::Es256->value,
                'handle-' . $userId,
                'Desk key',
                $now,
            ],
        );
        $credentialRowId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
            [$userId, $appLabel, 'JBSWY3DPEHPK3PXP', $now, $now],
        );
        Database::sql(
            'INSERT INTO hilos_second_factor_backup_code (user_id, code, created_at) VALUES (?, ?, ?), (?, ?, ?)',
            [$userId, 'sec-a-' . $userId, $now, $userId, 'sec-b-' . $userId, $now],
        );

        return [$oauthIdentityId, $passkeyIdentityId, $credentialRowId];
    }

    /**
     * Opens a live browser WebSocket pair backed by a durable session and registered RT connection row.
     *
     * @param string $tab Socket accept key
     * @param ?int $userId Authenticated user id, or null for a guest
     * @return int Created durable session id
     */
    protected function openTab(string $tab, ?int $userId): int
    {
        $token = SessionToken::mint();
        $now = TimeHelper::nowMs();
        Database::sql(
            'INSERT INTO hilos_session (token, created_at, last_seen_at, expires_at, user_id) VALUES (?, ?, ?, NULL, ?)',
            [$token, $now, $now, $userId],
        );
        $sessionId = Database::lastInsertId();
        $this->runtime?->registerConnection($tab, $userId, $token, $sessionId);
        if ($userId !== null) {
            ExecutionContext::run(
                new ExecutionFrame(agentId: AgentType::CHAT),
                static fn () => Hilos::$rt->userStates->actions->ensure($userId),
            );
        }

        $this->attachBrowserSocket($tab);

        return $sessionId;
    }

    /**
     * Queues the framework handshake on a newly upgraded socket, before a worker registers its RT row.
     *
     * @param string $tab Socket accept key
     * @param string $token Session token resolved at the upgrade
     * @param bool $hasCookie Whether the browser already presented the session cookie
     */
    protected function handshakeBrowser(string $tab, string $token, bool $hasCookie = true): void
    {
        $client = $this->attachBrowserSocket($tab);
        $this->inMaster(static fn () => $client->acceptHandshake($token, $hasCookie));
    }

    /** @param string $tab Socket accept key of the browser that disconnects */
    protected function closeBrowser(string $tab): void
    {
        [$client, $peer] = $this->sockets[$tab];
        unset($this->sockets[$tab]);
        try {
            $this->inMaster(fn () => $this->socketServer->dropClient($client));
        } finally {
            socket_close($peer);
        }
        $this->pump();
    }

    /**
     * @param string $tab Socket accept key
     * @return ChatProfileSecurityTestClient Attached client at the master end of the socket pair
     */
    private function attachBrowserSocket(string $tab): ChatProfileSecurityTestClient
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
        }
        $client = new ChatProfileSecurityTestClient($pair[0], $tab);
        $this->socketServer->attach($client);
        $this->sockets[$tab] = [$client, $pair[1]];

        return $client;
    }

    /**
     * Drives a real browser page_subscribe JSON frame through the socket master and chat worker.
     *
     * @param string $tab Subscribing browser socket
     * @param string $page Target page key
     * @param array<string, mixed> $params Optional route parameters
     * @return string Socket-minted opening delivery token
     */
    protected function subscribeBrowser(string $tab, string $page, array $params = []): string
    {
        $client = $this->sockets[$tab][0];
        $frame = ['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page];
        if ($params !== []) {
            $frame['params'] = $params;
        }
        $deliveryId = $this->inMaster(static function () use ($client, $frame): string {
            $client->acceptJson(json_encode($frame, JSON_THROW_ON_ERROR));
            $pending = $client->pendingPageSubscribe();
            self::assertNotNull($pending);
            self::assertIsString($pending->deliveryId);

            return $pending->deliveryId;
        });
        $this->pump();

        return $deliveryId;
    }

    /**
     * Sends a real browser action JSON frame through the socket master and runs the full agent roundtrip.
     *
     * @param string $tab Submitting browser socket
     * @param string $action Wire action name
     * @param array<string, mixed> $data Action payload data
     * @param string $requestId Client correlation id
     */
    protected function sendBrowserAction(string $tab, string $action, array $data, string $requestId): void
    {
        $this->queueBrowserAction($tab, $action, $data, $requestId);
        $this->pump();
    }

    /**
     * @param string $tab Submitting browser socket
     * @param string $action Wire action name
     * @param array<string, mixed> $data Action payload data
     * @param string $requestId Client correlation id
     */
    protected function queueBrowserAction(string $tab, string $action, array $data, string $requestId): void
    {
        $client = $this->sockets[$tab][0];
        $frame = [
            'type' => SignalTypeConstants::ACTION,
            'action' => $action,
            'data' => $data,
            'requestId' => $requestId,
        ];
        $this->inMaster(static fn () => $client->acceptJson(json_encode($frame, JSON_THROW_ON_ERROR)));
    }

    /**
     * Delivers one page_subscribe directly to a specific worker agent and drains any worker-emitted replies through the master.
     *
     * @param string $agentId Target worker agent id
     * @param string $tab Subscribing browser socket
     * @param string $page Target page key
     */
    protected function deliverDirectWorkerSubscribe(string $agentId, string $tab, string $page): void
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO($tab, $page),
        );
        $this->inWorker(fn () => ExecutionContext::run(
            new ExecutionFrame(),
            fn () => $this->worker->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, $signal)),
        ));
        $this->pump();
    }

    /**
     * Triggers a full worker resend of the currently open page for one tab and delivers it through the master.
     *
     * @param string $page Open page key
     * @param string $tab Target browser socket
     */
    protected function resendWholePage(string $page, string $tab): void
    {
        $this->inWorker(static function () use ($page, $tab): void {
            // Clear any prior tick's resend deduplication mark before issuing a fresh full resend.
            self::assertSame([], ExecutionContext::run(
                new ExecutionFrame(),
                static fn (): array => Hilos::$browser->flushToSignalRouter(),
            ));
            ExecutionContext::run(
                new ExecutionFrame(),
                static fn () => Hilos::$browser->resendPageWhole($page, $tab),
            );
        });
        $this->pump();
    }

    /**
     * Performs an ordinary sign-out or sign-in on one open tab: updates the session, bumps connection
     * generation, applies the master group cutoff, and drives real PAGE_ACCESS_REASSESS handoff.
     *
     * @param string $tab Open browser socket
     * @param ?int $nextUserId Next signed-in user id, or null for sign-out
     * @param string $openPage Page currently open on the tab
     */
    protected function bindTabUser(string $tab, ?int $nextUserId, string $openPage): void
    {
        $connection = Hilos::$rt->connections[$tab];
        self::assertNotNull($connection);
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);
        $previousUserId = $connection->userId;
        $previousGeneration = $connection->membershipGeneration;

        Database::sql('UPDATE hilos_session SET user_id = ? WHERE id = ?', [$nextUserId, $sessionId]);
        $this->inWorker(function () use ($sessionId, $nextUserId, $previousUserId): void {
            ExecutionContext::run(
                new ExecutionFrame(),
                fn () => $this->worker->handleDaemonMessage(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
                    ChatDbContext::sessions,
                    (string)$sessionId,
                    [EntitySession::user_id => $nextUserId],
                    previous: [EntitySession::user_id => $previousUserId],
                ))),
            );
        });
        ExecutionContext::run(
            new ExecutionFrame(agentId: AgentType::CHAT),
            static fn () => Hilos::$rt->connections[$tab]->actions->bindUser($nextUserId),
        );
        $this->inWorker(static function (): void {
            self::assertSame([], ExecutionContext::run(
                new ExecutionFrame(),
                static fn (): array => Hilos::$browser->flushToSignalRouter(),
            ));
        });
        $this->inMaster(function () use ($tab, $previousGeneration, $openPage): void {
            $target = $this->socketServer->clientTarget($tab);
            self::assertNotNull($target);
            $this->master->applyLocalGroupLeaveThrough($target, $previousGeneration);
            $subscription = $this->masterRouter->pageSubscription($tab);
            self::assertNotNull($subscription);
            $this->masterRouter->queueSignalEnvelope(new SignalDTO(
                new PageReassessmentSource(
                    SignalSource::DAEMON,
                    new PageSubscriptionContext($this->masterRouter, $tab, $subscription),
                    identityChanged: true,
                ),
                new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS),
                new SignalName($openPage),
                new WebSocketPageSubscribeSignalDTO($tab, $openPage),
            ));
        });
        $this->pump();
    }

    /**
     * Flushes a tab's real socket transport and decodes every logical JSON frame delivered to the browser.
     *
     * @param string $tab Browser socket accept key
     * @return list<array<string, mixed>> Logical JSON frames in wire order (signal_batch unpacked)
     */
    protected function takeBrowserFrames(string $tab): array
    {
        [$client, $peer] = $this->sockets[$tab];
        $client->now += 5000;
        $bytes = '';
        $transport = new PlainSocketTransport($peer);
        $this->inMaster(static function () use ($client, $transport, &$bytes): void {
            for ($pass = 0; $pass < 32; $pass++) {
                $client->write();
                while (($chunk = $transport->read(65536)) !== false && $chunk !== '') {
                    $bytes .= $chunk;
                }
                if (!$client->hasPendingWrite()) {
                    break;
                }
            }
        });
        self::assertFalse($client->hasPendingWrite(), 'Every queued browser byte flushed cleanly');

        return self::decodeLogicalFrames($bytes);
    }

    /**
     * Returns the live master page-scoped second-factor group subscriptions for one user keyed by accept key.
     *
     * @param int $userId Person whose second-factor group is inspected
     * @return array<string, GroupSubscription> Active local subscriptions indexed by accept key
     */
    protected function secondFactorSubscriptions(int $userId): array
    {
        return $this->inMaster(function () use ($userId): array {
            $probe = new SignalDTO(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::WS_GROUP),
                new SignalName(HilosSignalConstants::HILOS_SECOND_FACTOR_STATE),
                new WebSocketSignalData(
                    SecondFactorStateProjector::stateFor($userId),
                    targetGroup: SecondFactorGroup::forUser($userId),
                ),
            );
            $result = [];
            foreach ($this->masterRouter->localClientDestinations($probe) as $destination) {
                if ($destination instanceof WebSocketDestination && $destination->subscription instanceof GroupSubscription) {
                    self::assertArrayNotHasKey($destination->acceptKey, $result, 'No duplicate second-factor subscription per socket');
                    $result[$destination->acceptKey] = $destination->subscription;
                }
            }

            return $result;
        });
    }

    /**
     * Returns the current master page subscription summary for one tab.
     *
     * @param string $tab Browser socket accept key
     * @return array{0: ?string, 1: ?string, 2: ?string} Page key, bound agent type, and bound agent index
     */
    protected function masterPageBinding(string $tab): array
    {
        return $this->inMaster(function () use ($tab): array {
            $subscription = $this->masterRouter->pageSubscription($tab);

            return [$subscription?->page, $subscription?->agentType, $subscription?->agentIndex];
        });
    }

    /**
     * Returns the running person agent instance from the chat worker.
     *
     * @param int $userId Person id
     * @return AbstractUserAgent Running person agent
     */
    protected function personAgent(int $userId): AbstractUserAgent
    {
        $agentId = $this->agents->buildAgentId(HilosAgentType::HILOS_USER, (string)$userId);
        self::assertNotNull($agentId);
        $agent = $this->agents->getAgent($agentId);
        self::assertInstanceOf(AbstractUserAgent::class, $agent);

        return $agent;
    }

    /**
     * Runs a callback with the worker's ChatSignalRouter mounted.
     *
     * @template T
     * @param callable(): T $work Worker-side callback
     * @return T Callback return value
     */
    protected function inWorker(callable $work): mixed
    {
        $previous = Hilos::$sr;
        Hilos::$sr = $this->workerRouter;
        try {
            return $work();
        } finally {
            Hilos::$sr = $previous;
        }
    }

    /**
     * Counts SQL SELECT statements executed by a block, subtracting the probe's own session status query.
     *
     * @param callable(): mixed $work Work to measure
     * @return int Net SELECT statement count
     */
    protected static function selectsOf(callable $work): int
    {
        $idle = self::selectCount();
        $before = self::selectCount();
        $work();

        return self::selectCount() - $before - ($before - $idle);
    }

    /**
     * Filters decoded browser frames by exact wire frame type.
     *
     * @param list<array<string, mixed>> $frames Logical frames read from a socket
     * @param string $type Wire frame type
     * @return list<array<string, mixed>> Matching frames in wire order
     */
    protected static function framesOfType(array $frames, string $type): array
    {
        return array_values(array_filter(
            $frames,
            static fn (array $frame): bool => ($frame['type'] ?? null) === $type,
        ));
    }

    /**
     * Runs the master and worker dispatch loops in lockstep until all IPC and signal queues settle.
     *
     * @param ?Closure(list<DaemonAgentMessageDTO>): list<DaemonAgentMessageDTO> $schedule Optional controlled delivery of queued worker frames
     */
    protected function pump(?Closure $schedule = null): void
    {
        for ($round = 0; $round < 64; $round++) {
            $progressed = false;

            $this->inMaster(function (): void {
                $this->master->drain();
            });

            $requests = $this->workerServer->takeRequests();
            if ($requests !== []) {
                $progressed = true;
                $requests = $schedule === null ? $requests : $schedule($requests);
                $this->inWorker(function () use ($requests): void {
                    foreach ($requests as $request) {
                        ExecutionContext::run(
                            new ExecutionFrame(),
                            fn () => $this->worker->handleDaemonMessage($request),
                        );
                    }
                });
            }

            $workerSignals = $this->inWorker(function (): array {
                $queued = [];
                while (($signal = $this->workerRouter->getNextQueuedSignal()) !== null) {
                    if (!$this->workerRouter->isSignalApplicable($signal)) {
                        continue;
                    }
                    if ($signal instanceof GroupOperationDispatch && $signal->socketReplies !== null
                        && $signal->operation->kind === ConnectionsOrderKind::LeaveGroupFamily) {
                        $this->confirmHandshakeGroupLeave($signal);
                        continue;
                    }
                    $data = $signal->data;
                    if (($data instanceof RtSyncCreatedSignalData || $data instanceof RtSyncUpdatedSignalData
                            || $data instanceof RtSyncDeletedSignalData)
                        && $data->collectionKey === ChatRtContext::connections) {
                        $this->announceConnectionRow($data);
                    }
                    $queued[] = $signal;
                }

                return $queued;
            });

            if ($workerSignals !== []) {
                $progressed = true;
                foreach ($workerSignals as $signal) {
                    if ($signal instanceof GroupOperationDispatch) {
                        $this->workerGroupJoins[$signal->acceptKey][] = $signal->operation->group;
                        continue;
                    }
                    if ($signal->data instanceof GroupLeaveAllSignalData) {
                        $leaveAll = $signal->data;
                        $this->inMaster(function () use ($leaveAll): void {
                            foreach ($leaveAll->acceptKeys as $acceptKey) {
                                $target = $this->socketServer->clientTarget($acceptKey);
                                if ($target !== null) {
                                    $this->master->applyLocalGroupLeaveThrough($target, $leaveAll->throughMembershipGeneration);
                                }
                            }
                        });
                        continue;
                    }
                    $senderId = $this->agents->buildAgentId(
                        $signal->signalSource->getType(),
                        $signal->signalSource->getIndex(),
                    );
                    $ipc = WorkerDTO::factoryWorkerDTO((new WorkerAgentMessageDTO(
                        $senderId,
                        $signal,
                        $signal->localSend?->sendId,
                        $signal->localSend?->reportDone ?? false,
                    ))->toJson());
                    self::assertInstanceOf(WorkerAgentMessageDTO::class, $ipc);
                    $this->inMaster(function () use ($ipc): void {
                        $this->master->getAgentManagerDaemon()->handleAgentMessage($ipc);
                    });
                }
            }

            if (!$progressed && !$this->hasPendingMasterWork()) {
                return;
            }
        }

        self::fail('Master-worker bridge did not settle within 64 rounds');
    }

    /**
     * Notifies the local sessions library once the worker's copy holds the connection change.
     *
     * @param RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change Queued connection change
     */
    private function announceConnectionRow(
        RtSyncCreatedSignalData|RtSyncUpdatedSignalData|RtSyncDeletedSignalData $change,
    ): void {
        $libraryId = $this->agents->buildAgentId(HilosAgentType::HILOS_SESSIONS_LIBRARY, null);
        $library = $libraryId === null ? null : $this->agents->getAgent($libraryId);
        if (!$library instanceof AbstractSessionsLibraryAgent) {
            return;
        }

        ExecutionContext::run(new ExecutionFrame(agentId: $library->getId()), static fn () => match (true) {
            $change instanceof RtSyncCreatedSignalData
                => $library->onSignalRtSyncCreated($change, SignalSource::RT, SignalConstants::RT_SYNC_CREATED),
            $change instanceof RtSyncUpdatedSignalData
                => $library->onSignalRtSyncUpdated($change, SignalSource::RT, SignalConstants::RT_SYNC_UPDATED),
            $change instanceof RtSyncDeletedSignalData
                => $library->onSignalRtSyncDeleted($change, SignalSource::RT, SignalConstants::RT_SYNC_DELETED),
        });
    }

    /** @param GroupOperationDispatch $signal Family leave that the guest handshake waits for */
    private function confirmHandshakeGroupLeave(GroupOperationDispatch $signal): void
    {
        $operation = $signal->operation;
        $result = $this->inMaster(function () use ($signal, $operation) {
            $target = $this->socketServer->clientTarget($signal->acceptKey);
            self::assertNotNull($target);
            self::assertSame($operation->membershipGeneration, $this->master->currentLocalGroupGeneration($target));
            foreach ($this->masterRouter->finishLocalGroupRetirement($target) as $_) {
            }

            return $this->masterRouter->leaveLocalGroupFamily($target, $operation->family, $operation->membershipGeneration);
        });
        $signal->complete?->__invoke($result, null);
    }

    /**
     * Runs a callback with the socket master's ChatSignalRouter mounted.
     *
     * @template T
     * @param callable(): T $work Master-side callback
     * @return T Callback return value
     */
    private function inMaster(callable $work): mixed
    {
        $previous = Hilos::$sr;
        Hilos::$sr = $this->masterRouter;
        try {
            return $work();
        } finally {
            Hilos::$sr = $previous;
        }
    }

    /** @return bool True when the master still has queued or in-flight dispatches */
    private function hasPendingMasterWork(): bool
    {
        return $this->inMaster(fn (): bool => $this->master->hasPendingWork());
    }

    /** Closes every open AF_UNIX browser pair and retires master-owned native RT arenas. */
    private function closeMasterAndSockets(): void
    {
        if (!isset($this->master)) {
            return;
        }

        $arena = RtRowArena::process();
        $arenaWake = new ReflectionProperty(RtRowArena::class, 'passWake');
        $nativeQueue = new ReflectionProperty(RtNativeRetirement::class, 'pending');
        $nativeWake = new ReflectionProperty(RtNativeRetirement::class, 'wake');
        $previousArenaWake = $arenaWake->getValue($arena);
        $previousNativeQueue = $nativeQueue->getValue();
        $previousNativeWake = $nativeWake->getValue();

        $arena->bindPassWake(static function (): void {});
        $arena->openDoor();
        $nativeQueue->setValue(null, null);
        RtNativeRetirement::bindWake(null);
        try {
            $this->inMaster(function (): void {
                try {
                    foreach ($this->sockets as [$client, $peer]) {
                        try {
                            $this->socketServer->dropClient($client);
                        } finally {
                            socket_close($peer);
                        }
                    }
                } finally {
                    $this->sockets = [];
                    new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master);
                }
            });
        } finally {
            unset($this->socketServer, $this->workerServer, $this->master);
            try {
                gc_collect_cycles();
                while (RtNativeRetirement::hasPending() || $arena->retention()->pendingReleases > 0) {
                    RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
                    gc_collect_cycles();
                }
            } finally {
                try {
                    $arena->closeDoor();
                } finally {
                    $arenaWake->setValue($arena, $previousArenaWake);
                    $nativeQueue->setValue(null, $previousNativeQueue);
                    $nativeWake->setValue(null, $previousNativeWake);
                }
            }
        }
    }

    /** @return int Session Com_select counter */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }

    /**
     * Decodes raw WebSocket text frames into logical JSON messages, unpacking signal_batch envelopes.
     *
     * @param string $bytes Raw WebSocket frames read from a browser socket
     * @return list<array<string, mixed>> Logical JSON frames in wire order
     */
    private static function decodeLogicalFrames(string $bytes): array
    {
        $logical = [];
        while ($bytes !== '') {
            self::assertSame(1, ord($bytes[0]) & 15, 'Browser receives WebSocket text frames');
            $length = ord($bytes[1]);
            $offset = 2;
            if ($length === 126) {
                $length = unpack('n', substr($bytes, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                $length = unpack('J', substr($bytes, 2, 8))[1];
                $offset = 10;
            }
            self::assertGreaterThanOrEqual($offset + $length, strlen($bytes));
            $json = substr($bytes, $offset, $length);
            self::assertStringNotContainsString(SignalConstants::DELIVERY_COMPLETE, $json);
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (($decoded['type'] ?? null) === SignalTypeConstants::SIGNAL_BATCH) {
                foreach ($decoded['data']['frames'] as $inner) {
                    $logical[] = $inner;
                }
            } else {
                $logical[] = $decoded;
            }
            $bytes = substr($bytes, $offset + $length);
        }

        return $logical;
    }
}

/** Owns the rollback lifecycle of the Chat profile security cases. */
abstract class ChatProfileSecurityOwnerEnvironment extends RollbackIntegrationTestCase
{
    use ChatProfileSocketBridge;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->openSocketBridge();
    }

    protected function setUpInTransaction(): void
    {
        $this->startChatAndUsersLibrary();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        $this->closeSocketBridge();
    }
}

/**
 * Verifies Chat's profile security page ownership, warm memory reads, real socket-master page-scoped
 * second-factor group binding, live updates, navigation cleanup, and user isolation (HIL-2703).
 */
#[IntegrationTest]
final class ChatProfileSecurityOwnerIntegrationTest extends ChatProfileSecurityOwnerEnvironment implements BreaksOrmState
{
    /**
     * First answer from the person's agent and warm repeat from memory establish page-scoped second-factor
     * membership at the socket master; changing reset wait from another tab delivers live hilos_second_factor_state
     * and matches the subsequent warm full answer without re-reading second-factor tables.
     */
    public function testFirstAndWarmRepeatAnswersAndLiveWaitUpdateReachTheOpenTab(): void
    {
        // Guest refusal at UsersLibraryAgent starts no UserAgent and joins no second-factor group.
        $this->openTab(self::GUEST_TAB, null);
        $this->subscribeBrowser(self::GUEST_TAB, ProfileSecurityPage::PAGE);
        $guestFrames = $this->takeBrowserFrames(self::GUEST_TAB);
        $guestErrors = self::framesOfType($guestFrames, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
        self::assertCount(1, $guestErrors);
        self::assertSame(ProfileSecurityPage::PAGE, $guestErrors[0]['data']['page']);
        self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $guestErrors[0]['data']['httpCode']);
        self::assertSame('unauthorized', $guestErrors[0]['data']['errorCode']);
        self::assertSame([], self::framesOfType($guestFrames, SignalTypeConstants::PAGE_RESPONSE));
        self::assertSame([ProfileSecurityPage::PAGE, HilosAgentType::HILOS_USERS_LIBRARY, null], $this->masterPageBinding(self::GUEST_TAB));
        self::assertSame(0, $this->workerServer->startRequests);
        self::assertEqualsCanonicalizing(
            [AgentType::CHAT, HilosAgentType::HILOS_USERS_LIBRARY],
            array_keys($this->agents->getAgents()),
        );
        self::assertSame([], $this->workerGroupJoins);

        $aliceId = self::createPerson('Alice');
        $bobId = self::createPerson('Bob');
        [$oauthIdentityId, $passkeyIdentityId, $credentialId] = self::seedSecurityFacts($aliceId, 'Alice app');
        $aliceAgentId = $this->startAgent(HilosAgentType::HILOS_USER, (string)$aliceId);
        $bobAgentId = $this->startAgent(HilosAgentType::HILOS_USER, (string)$bobId);
        $this->openTab(self::TAB_ONE, $aliceId);
        $this->openTab(self::TAB_TWO, $aliceId);

        // Mismatched agent refuses with 409 before reading personal tables or creating group membership.
        AccountStandingResolver::of($aliceId);
        foreach ([$bobAgentId, HilosAgentType::HILOS_USERS_LIBRARY] as $wrongAgentId) {
            self::assertSame(
                0,
                self::selectsOf(fn () => $this->deliverDirectWorkerSubscribe($wrongAgentId, self::TAB_ONE, ProfileSecurityPage::PAGE)),
                'A mismatched agent refuses ProfileSecurityPage before reading DB tables',
            );
            $refusalFrames = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalConstants::SUBSCRIPTION_PAGE_ERROR);
            self::assertCount(1, $refusalFrames);
            self::assertSame(ProfileSecurityPage::PAGE, $refusalFrames[0]['data']['page']);
            self::assertSame(HttpConstants::HTTP_CONFLICT, $refusalFrames[0]['data']['httpCode']);
            self::assertSame('conflict', $refusalFrames[0]['data']['errorCode']);
            self::assertSame([], $this->secondFactorSubscriptions($aliceId));
            self::assertSame([], $this->workerGroupJoins);
        }

        // A folded person's memory refusal fails the whole response without DB fallback or group join.
        $foldedId = self::createPerson('Folded');
        Database::sql(
            'INSERT INTO hilos_user_merge (user_id, survivor_user_id, merged_at) VALUES (?, ?, ?)',
            [$foldedId, $bobId, TimeHelper::nowMs()],
        );
        $this->startAgent(HilosAgentType::HILOS_USER, (string)$foldedId);
        $this->openTab(self::FOLDED_TAB, $foldedId);
        $this->subscribeBrowser(self::FOLDED_TAB, ProfileSecurityPage::PAGE);
        $foldedFrames = $this->takeBrowserFrames(self::FOLDED_TAB);
        $foldedErrors = self::framesOfType($foldedFrames, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
        self::assertCount(1, $foldedErrors);
        self::assertSame(ProfileSecurityPage::PAGE, $foldedErrors[0]['data']['page']);
        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $foldedErrors[0]['data']['httpCode']);
        self::assertSame('internal_error', $foldedErrors[0]['data']['errorCode']);
        self::assertSame([], self::framesOfType($foldedFrames, SignalTypeConstants::PAGE_RESPONSE));
        self::assertSame([], $this->secondFactorSubscriptions($foldedId));
        self::assertSame([], $this->workerGroupJoins);

        // First cold subscription on TAB_ONE is served by Alice's UserAgent and binds page-scoped group on master.
        $openingId = $this->subscribeBrowser(self::TAB_ONE, ProfileSecurityPage::PAGE);
        $initialResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $initialResponses);
        $initialData = $initialResponses[0]['data']['payload']['data'];
        $initialLists = $initialResponses[0]['data']['payload']['lists'];
        $expectedInitialSecondFactor = SecondFactorStateProjector::stateFor($aliceId)->toArray();

        self::assertSame(ProfileSecurityPage::PAGE, $initialResponses[0]['data']['page']);
        self::assertSame(Hilos::hasFeature(HilosFeature::PROFILE_PHOTO), $initialData[AbstractHilosProfileSectionPage::PROFILE_PHOTO_SECTION]);
        self::assertSame($expectedInitialSecondFactor, $initialData[AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION]);
        self::assertTrue($initialData[AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION][SecondFactorStateSignalData::enabled]);
        self::assertSame(
            ['Alice app'],
            array_column(
                $initialData[AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION][SecondFactorStateSignalData::authenticators],
                SecondFactorStateSignalData::label,
            ),
        );
        self::assertSame(
            SecondFactorSettings::DEFAULT_RESET_WAIT_DAYS,
            $initialData[AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION]
                [SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days],
        );

        $identityItem = $initialLists[HilosProfileIdentitiesBrowserList::LIST][PagePayload::items][0];
        self::assertSame($aliceId, $identityItem[PagePayload::itemKey]);
        self::assertEqualsCanonicalizing(
            [$oauthIdentityId, $passkeyIdentityId],
            array_column($identityItem[PagePayload::slots][HilosDbContext::identities], Identity::id),
        );
        self::assertSame(
            [$credentialId],
            array_column($identityItem[PagePayload::slots][HilosDbContext::passkeyCredentials], PasskeyCredential::id),
        );

        self::assertSame([ProfileSecurityPage::PAGE, HilosAgentType::HILOS_USER, (string)$aliceId], $this->masterPageBinding(self::TAB_ONE));
        self::assertSame([], $this->workerGroupJoins, 'Worker skips SecondFactorGroup::join when router uses page-scoped binding');
        $boundSubscriptions = $this->secondFactorSubscriptions($aliceId);
        self::assertSame([self::TAB_ONE], array_keys($boundSubscriptions));
        self::assertSame(ProfileSecurityPage::PAGE, $boundSubscriptions[self::TAB_ONE]->pageScope);
        self::assertSame($openingId, $boundSubscriptions[self::TAB_ONE]->pageOpeningId);

        // Warm repeat full resend reads zero DB statements and preserves the live page-scoped subscription.
        self::assertSame(
            0,
            self::selectsOf(fn () => $this->resendWholePage(ProfileSecurityPage::PAGE, self::TAB_ONE)),
            'Warm full resend of ProfileSecurityPage reads zero DB statements',
        );
        $warmRepeatResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $warmRepeatResponses);
        self::assertSame(
            $expectedInitialSecondFactor,
            $warmRepeatResponses[0]['data']['payload']['data'][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION],
        );
        self::assertSame($boundSubscriptions[self::TAB_ONE], $this->secondFactorSubscriptions($aliceId)[self::TAB_ONE]);

        // Alice updates reset wait via standard command from TAB_TWO; TAB_ONE receives live hilos_second_factor_state.
        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(20)->toArray(),
            'wait-update-1',
        );

        $tabTwoFrames = $this->takeBrowserFrames(self::TAB_TWO);
        $tabTwoAcks = self::framesOfType($tabTwoFrames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $tabTwoAcks);
        self::assertSame(HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET, $tabTwoAcks[0]['data']['action']);
        self::assertSame('wait-update-1', $tabTwoAcks[0]['requestId']);
        self::assertSame([], self::framesOfType($tabTwoFrames, HilosSignalConstants::HILOS_SECOND_FACTOR_STATE));

        $tabOneLiveFrames = $this->takeBrowserFrames(self::TAB_ONE);
        $stateFrames = self::framesOfType($tabOneLiveFrames, HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $stateFrames);
        $liveSecondFactor = $stateFrames[0]['data'];
        self::assertSame(20, $liveSecondFactor[SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame(
            ['Alice app'],
            array_column($liveSecondFactor[SecondFactorStateSignalData::authenticators], SecondFactorStateSignalData::label),
        );
        self::assertSame(2, $liveSecondFactor[SecondFactorStateSignalData::backupCodesLeft]);

        $persistedRows = Database::sql('SELECT reset_wait_days FROM hilos_second_factor_setting WHERE user_id = ?', [$aliceId])->rows();
        self::assertCount(1, $persistedRows);
        self::assertSame(20, (int)$persistedRows[0]['reset_wait_days']);

        // Warm repeat full delivery after the wait update serves the same updated state from UserAgent memory with 0 SELECTs.
        $aliceAgent = $this->personAgent($aliceId);
        self::assertSame(
            0,
            self::selectsOf(static fn () => ExecutionContext::run(
                new ExecutionFrame(agentId: $aliceAgentId, acceptKey: self::TAB_ONE),
                static fn () => $aliceAgent->profileSecondFactorState($aliceId),
            )),
            'UserAgent::profileSecondFactorState serves the updated wait from warm memory',
        );
        self::assertSame(
            0,
            self::selectsOf(fn () => $this->resendWholePage(ProfileSecurityPage::PAGE, self::TAB_ONE)),
            'Repeat full page delivery after the wait change reads zero DB statements',
        );
        $afterUpdateResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $afterUpdateResponses);
        self::assertSame(
            $liveSecondFactor,
            $afterUpdateResponses[0]['data']['payload']['data'][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION],
        );

        // Confirm SELECT counter observes an actual DB read against the same second-factor table.
        self::assertGreaterThan(
            0,
            self::selectsOf(static fn () => Hilos::$db->secondFactors->listByUser($aliceId)),
            'An uncached DB query registers positive SELECT statements',
        );
        self::assertSame([], $this->workerGroupJoins);
    }

    /**
     * Across two open tabs of one user, leaving the profile stops second-factor updates on the leaving tab alone,
     * returning and opening a neighboring profile section replaces the opening cleanly without duplicate delivery,
     * and ordinary sign-out, sign-in, and a second user's tab keep group delivery strictly isolated.
     */
    public function testTwoTabsNavigationNeighborSectionAndAccountIsolation(): void
    {
        $aliceId = self::createPerson('Alice');
        $bobId = self::createPerson('Bob');
        self::seedSecurityFacts($aliceId, 'Alice app');
        self::seedSecurityFacts($bobId, 'Bob app');
        $this->startAgent(HilosAgentType::HILOS_USER, (string)$aliceId);
        $this->startAgent(HilosAgentType::HILOS_USER, (string)$bobId);

        $this->openTab(self::TAB_ONE, $aliceId);
        $this->openTab(self::TAB_TWO, $aliceId);
        $this->openTab(self::NEIGHBOR_TAB, $bobId);

        $tabOneOpening = $this->subscribeBrowser(self::TAB_ONE, ProfileSecurityPage::PAGE);
        $tabTwoOpening = $this->subscribeBrowser(self::TAB_TWO, ProfileSecurityPage::PAGE);
        $bobOpening = $this->subscribeBrowser(self::NEIGHBOR_TAB, ProfileSecurityPage::PAGE);
        self::assertCount(1, self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE));
        self::assertCount(1, self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), SignalTypeConstants::PAGE_RESPONSE));
        self::assertCount(1, self::framesOfType($this->takeBrowserFrames(self::NEIGHBOR_TAB), SignalTypeConstants::PAGE_RESPONSE));
        self::assertSame([], $this->workerGroupJoins);

        $aliceSubs = $this->secondFactorSubscriptions($aliceId);
        self::assertEqualsCanonicalizing([self::TAB_ONE, self::TAB_TWO], array_keys($aliceSubs));
        self::assertSame($tabOneOpening, $aliceSubs[self::TAB_ONE]->pageOpeningId);
        self::assertSame($tabTwoOpening, $aliceSubs[self::TAB_TWO]->pageOpeningId);
        $bobSubs = $this->secondFactorSubscriptions($bobId);
        self::assertSame([self::NEIGHBOR_TAB], array_keys($bobSubs));
        self::assertSame($bobOpening, $bobSubs[self::NEIGHBOR_TAB]->pageOpeningId);

        // Both of Alice's tabs receive the first update; Bob's tab receives nothing.
        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(15)->toArray(),
            'wait-15',
        );
        $firstTabOneUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        $firstTabTwoUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $firstTabOneUpdates);
        self::assertCount(1, $firstTabTwoUpdates);
        self::assertSame(15, $firstTabOneUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame(15, $firstTabTwoUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::NEIGHBOR_TAB));

        // TAB_ONE navigates outside profile to MainPage; only TAB_TWO continues receiving Alice's updates.
        $this->subscribeBrowser(self::TAB_ONE, MainPage::PAGE);
        $mainResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $mainResponses);
        self::assertSame(MainPage::PAGE, $mainResponses[0]['data']['page']);
        self::assertSame([self::TAB_TWO], array_keys($this->secondFactorSubscriptions($aliceId)));
        self::assertSame($aliceSubs[self::TAB_TWO], $this->secondFactorSubscriptions($aliceId)[self::TAB_TWO]);

        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(20)->toArray(),
            'wait-20',
        );
        self::assertSame([], $this->takeBrowserFrames(self::TAB_ONE), 'Tab on MainPage receives no second-factor updates');
        $secondTabTwoUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $secondTabTwoUpdates);
        self::assertSame(20, $secondTabTwoUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::NEIGHBOR_TAB));

        // TAB_ONE returns to ProfileSecurityPage, sees current wait 20, then switches to neighboring ProfileNotificationsPage.
        $returnedOpening = $this->subscribeBrowser(self::TAB_ONE, ProfileSecurityPage::PAGE);
        $returnedResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $returnedResponses);
        self::assertSame(
            20,
            $returnedResponses[0]['data']['payload']['data'][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION]
                [SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days],
        );
        $returnedSub = $this->secondFactorSubscriptions($aliceId)[self::TAB_ONE];
        self::assertSame(ProfileSecurityPage::PAGE, $returnedSub->pageScope);
        self::assertSame($returnedOpening, $returnedSub->pageOpeningId);

        $neighborOpening = $this->subscribeBrowser(self::TAB_ONE, ProfileNotificationsPage::PAGE);
        $neighborResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $neighborResponses);
        self::assertSame(ProfileNotificationsPage::PAGE, $neighborResponses[0]['data']['page']);
        self::assertSame(
            20,
            $neighborResponses[0]['data']['payload']['data'][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION]
                [SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days],
        );
        self::assertSame([], $this->workerGroupJoins);

        $neighborSub = $this->secondFactorSubscriptions($aliceId)[self::TAB_ONE];
        self::assertNotSame($returnedSub, $neighborSub, 'Neighboring profile section replaces the prior opening membership');
        self::assertSame(ProfileNotificationsPage::PAGE, $neighborSub->pageScope);
        self::assertSame($neighborOpening, $neighborSub->pageOpeningId);

        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(25)->toArray(),
            'wait-25',
        );
        $neighborTabUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        $tabTwoAfterNeighbor = self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $neighborTabUpdates, 'Current tab receives exactly one update with no duplicate membership');
        self::assertCount(1, $tabTwoAfterNeighbor);
        self::assertSame(25, $neighborTabUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame(25, $tabTwoAfterNeighbor[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::NEIGHBOR_TAB));

        // Return TAB_ONE to ProfileSecurityPage, then sign out: old group stops delivering to TAB_ONE.
        $beforeSignOutOpening = $this->subscribeBrowser(self::TAB_ONE, ProfileSecurityPage::PAGE);
        self::assertCount(1, self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE));
        self::assertSame($beforeSignOutOpening, $this->secondFactorSubscriptions($aliceId)[self::TAB_ONE]->pageOpeningId);

        $this->bindTabUser(self::TAB_ONE, null, ProfileSecurityPage::PAGE);
        $signedOutFrames = $this->takeBrowserFrames(self::TAB_ONE);
        $signedOutErrors = self::framesOfType($signedOutFrames, SignalConstants::SUBSCRIPTION_PAGE_ERROR);
        self::assertCount(1, $signedOutErrors);
        self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $signedOutErrors[0]['data']['httpCode']);
        self::assertSame([ProfileSecurityPage::PAGE, HilosAgentType::HILOS_USERS_LIBRARY, null], $this->masterPageBinding(self::TAB_ONE));
        self::assertSame([self::TAB_TWO], array_keys($this->secondFactorSubscriptions($aliceId)));

        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(28)->toArray(),
            'wait-28',
        );
        self::assertSame([], $this->takeBrowserFrames(self::TAB_ONE), 'Signed-out tab receives no further updates for Alice');
        $tabTwoAfterSignOut = self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $tabTwoAfterSignOut);
        self::assertSame(28, $tabTwoAfterSignOut[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::NEIGHBOR_TAB));

        // Sign TAB_ONE in as Bob: handoff binds TAB_ONE to Bob's agent and Bob's second-factor group alone.
        $this->bindTabUser(self::TAB_ONE, $bobId, ProfileSecurityPage::PAGE);
        $bobSignInResponses = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), SignalTypeConstants::PAGE_RESPONSE);
        self::assertCount(1, $bobSignInResponses);
        $bobSection = $bobSignInResponses[0]['data']['payload']['data'][AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION];
        self::assertSame(
            ['Bob app'],
            array_column($bobSection[SecondFactorStateSignalData::authenticators], SecondFactorStateSignalData::label),
        );
        self::assertSame(
            SecondFactorSettings::DEFAULT_RESET_WAIT_DAYS,
            $bobSection[SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days],
        );
        self::assertSame([ProfileSecurityPage::PAGE, HilosAgentType::HILOS_USER, (string)$bobId], $this->masterPageBinding(self::TAB_ONE));
        self::assertSame([self::TAB_TWO], array_keys($this->secondFactorSubscriptions($aliceId)));
        self::assertEqualsCanonicalizing([self::TAB_ONE, self::NEIGHBOR_TAB], array_keys($this->secondFactorSubscriptions($bobId)));

        // Alice's update reaches only TAB_TWO; Bob's update reaches only TAB_ONE and NEIGHBOR_TAB.
        $this->sendBrowserAction(
            self::TAB_TWO,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(30)->toArray(),
            'wait-30-alice',
        );
        $aliceFinalUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_TWO), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $aliceFinalUpdates);
        self::assertSame(30, $aliceFinalUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::TAB_ONE));
        self::assertSame([], $this->takeBrowserFrames(self::NEIGHBOR_TAB));

        $this->sendBrowserAction(
            self::NEIGHBOR_TAB,
            HilosSignalConstants::PROFILE_SECOND_FACTOR_RESET_WAIT_SET,
            new ProfileSecondFactorResetWaitSetActionDTO(22)->toArray(),
            'wait-22-bob',
        );
        $bobTabOneUpdates = self::framesOfType($this->takeBrowserFrames(self::TAB_ONE), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        $bobNeighborUpdates = self::framesOfType($this->takeBrowserFrames(self::NEIGHBOR_TAB), HilosSignalConstants::HILOS_SECOND_FACTOR_STATE);
        self::assertCount(1, $bobTabOneUpdates);
        self::assertCount(1, $bobNeighborUpdates);
        self::assertSame(22, $bobTabOneUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame(
            ['Bob app'],
            array_column($bobTabOneUpdates[0]['data'][SecondFactorStateSignalData::authenticators], SecondFactorStateSignalData::label),
        );
        self::assertSame(22, $bobNeighborUpdates[0]['data'][SecondFactorStateSignalData::resetWait][SecondFactorStateSignalData::days]);
        self::assertSame([], $this->takeBrowserFrames(self::TAB_TWO), 'Alice tab never receives Bob second-factor updates');
        self::assertSame([], $this->workerGroupJoins);
    }
}

/** Browser socket client running Chat's real action whitelist and controllable delivery clock. */
final class ChatProfileSecurityTestClient extends WebSocketClient
{
    public int $now = 0;

    /**
     * @param Socket $socket Local end of the AF_UNIX socket pair
     * @param string $acceptKey Connection identifier registered in ChatRtContext
     */
    public function __construct(Socket $socket, string $acceptKey)
    {
        parent::__construct($socket);
        $this->handshakeCompleted = true;
        $this->acceptKey = $acceptKey;
    }

    /** @param string $json Raw browser JSON frame to parse through WebSocketClient::onFrame */
    public function acceptJson(string $json): void
    {
        $this->onFrame($json);
    }

    /**
     * @param string $token Session token resolved by the WebSocket upgrade
     * @param bool $hasCookie Whether the request carried the session cookie
     */
    public function acceptHandshake(string $token, bool $hasCookie): void
    {
        $cookies = $hasCookie ? [SessionCookieName::resolve() => $token] : [];
        $this->handleHandshakeInternal(
            [], $this->acceptKey, $cookies, '127.0.0.1', RequestQueryParams::empty(), $token,
        );
    }

    /** @return int Deterministic test clock in milliseconds */
    protected function deliveryNowMs(): int
    {
        return $this->now;
    }

    /** @param string $actionName Action name validated against Chat's real topology routes */
    protected function onActionValidated(string $actionName): void
    {
        if (
            !array_key_exists($actionName, Hilos::getPageActionRoutes())
            && !array_key_exists($actionName, Hilos::getAgentActionRoutes())
        ) {
            throw new AgentUnknownActionException("Unknown websocket action type: {$actionName}");
        }
    }

    /**
     * @param array<string, string> $headers Request headers
     * @param string $acceptKey Connection identifier
     * @param array<string, string> $cookies Request cookies
     * @param ?string $clientIp Client IP address
     * @param RequestQueryParams $queryParams Query parameters
     */
    protected function onHandshake(
        array $headers,
        string $acceptKey,
        array $cookies,
        ?string $clientIp,
        RequestQueryParams $queryParams,
    ): void {
    }
}

/** Standalone WebSocketServer exposing client attachment for AF_UNIX test sockets. */
final class ChatProfileSecurityTestWebSocketServer extends WebSocketServer
{
    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    /** @param WebSocketClient $client Socket client to attach to the live roster */
    public function attach(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    protected function onStart(): void
    {
    }

    /**
     * @param Socket $socket Accepted client socket
     * @return WebSocketClientInterface Socket client wrapper
     */
    protected function onCreateClient($socket): WebSocketClientInterface
    {
        return new ChatProfileSecurityTestClient($socket, 'accepted-' . spl_object_id($socket));
    }
}

/** Worker transport capturing master->worker frames after full WorkerDTO JSON serialization roundtrip. */
final class ChatProfileSecurityTestWorkerServer extends WorkerServer
{
    public int $startRequests = 0;

    /** @var list<DaemonAgentMessageDTO> Queued worker messages restored from wire JSON */
    private array $requests = [];

    /** @param AgentManagerDaemon $agents Master-side agent registry */
    public function __construct(AgentManagerDaemon $agents)
    {
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
    }

    /**
     * @param string $agentType Requested agent type
     * @param ?string $agentIndex Requested agent index
     * @param ?AgentStartSink $immediateStartSink Optional immediate start callback
     */
    public function ensureAgentUp(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): void
    {
        $this->startRequests++;
    }

    /**
     * @param string $agentId Target agent id
     * @return bool Always false in the synchronous test bridge
     */
    public function isAgentAwaitingWorker(string $agentId): bool
    {
        return false;
    }

    /**
     * @param string $agentType Target agent type
     * @param ?string $agentIndex Target agent index
     * @param DaemonAgentMessageDTO $messageDto Outbound worker frame
     * @param ?AgentStartSink $immediateStartSink Optional immediate start callback
     */
    public function sendSignalToAgent(
        string $agentType,
        ?string $agentIndex,
        DaemonAgentMessageDTO $messageDto,
        ?AgentStartSink $immediateStartSink = null,
    ): void {
        $restored = WorkerDTO::factoryWorkerDTO($messageDto->toJson());
        if ($restored instanceof DaemonAgentMessageDTO) {
            $this->requests[] = $restored;
        }
    }

    /** @return list<DaemonAgentMessageDTO> Pending master->worker messages in delivery order */
    public function takeRequests(): array
    {
        $requests = $this->requests;
        $this->requests = [];

        return $requests;
    }

    protected function onStart(): void
    {
    }
}

/** Socket master running Chat's production ChatSignalRouter and ChatAgentManagerDaemon. */
final class ChatProfileSecurityTestMaster extends DaemonManager
{
    public function __construct()
    {
        parent::__construct();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this, new EventLoop());
    }

    /** Runs every queued and in-flight master signal dispatch portion to completion. */
    public function drain(): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        for ($portion = 0; $portion < 128; $portion++) {
            $dispatch->invoke($this);
            if (!$runnable->invoke($this) && !Hilos::$sr->hasQueuedSignals()) {
                return;
            }
        }
    }

    /** @return bool True while queued signals or in-flight signal dispatches remain */
    public function hasPendingWork(): bool
    {
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');

        return $runnable->invoke($this) || Hilos::$sr->hasQueuedSignals();
    }

    /** @param string $agentId Agent id already started on the worker */
    public function markAgentStarted(string $agentId): void
    {
        $property = new ReflectionProperty(AgentManagerDaemon::class, 'startedAgentIds');
        $started = $property->getValue($this->agentManagerDaemon);
        $started[$agentId] = true;
        $property->setValue($this->agentManagerDaemon, $started);
    }

    /** @return SignalRouter Production Chat signal router */
    protected function createSignalRouter(): SignalRouter
    {
        return new ChatSignalRouter();
    }

    /** @return AgentManagerDaemon Production Chat agent daemon manager */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new ChatAgentManagerDaemon();
    }
}
