<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;


use Demo\Chat\Constants\ConnectionRuntimeConstants;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Files\ChatAttachmentUploadTarget;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileNotificationsPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Runtime\State\Item\Connection;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\DataExport as EntityDataExport;
use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Entity\Item\Session as EntitySession;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Session;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Object\Objects;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\DataExport\DataExportState;
use Hilos\Legal\LegalDocument;
use Hilos\Notification\DTO\NotificationChannelState;
use Hilos\Notification\DTO\NotificationPreferencesSectionData;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\State\Item\HilosUpload;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use Hilos\Utils\Helpers\TimeHelper;
use ReflectionMethod;
use ReflectionProperty;
use SensitiveParameter;

/** The production chat worker over a runtime of the case's own; its agents are started by the master's frame. */
trait ChatProfilePageOwnerFixture
{
    protected const string FIRST = 'chat-profile-owner-first';
    protected const string SECOND = 'chat-profile-owner-second';
    protected const string EXTRA_TAB = 'chat-profile-owner-extra';
    protected const string FOREIGN_TAB = 'chat-profile-owner-foreign';

    /** Writes the connections and the uploads the way their owners do on other workers. */
    private const string RUNTIME_WRITER = 'chat-profile-owner-runtime';

    /**
     * Most RT passes one streamed fact is given under a loaded box.
     *
     * A pass stops at its wall-clock budget, and under load one pass may finish
     * only a single retirement round at an eighth of the default allowance, so
     * clearing the shared arena backlog takes up to 512 passes.
     *
     * @var int Round count of that bound, so a stuck debt still fails the test
     */
    private const int MAX_OWED_RT_PASSES = 512;

    protected AgentManager $agents;

    /** @var array<string, list<string>> Groups each tab was put into by the frames last taken */
    protected array $joins = [];

    private ?ChatDatabaseReader $databaseReader = null;
    private ?ChatPageRuntime $runtime = null;
    private ChatWorkerManager $worker;
    private ?RtSyncStreamChannel $masterRtStream = null;

    /** @var list<string> Tabs registered in this case so AgentStartDTO treats them as live sockets */
    private array $connectedTabs = [];

    /** @var list<array{ReflectionProperty, array<string, mixed>}> Reader interest of the process before the case */
    private array $previousInterest = [];

    /** Mounts a worker that has declared its process-wide reads and holds no agent yet. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
        Hilos::$db->forgetLoadedDataForTest();
        AccountStandingResolver::forgetAll();
        RtOrdinaryAdmission::reset();
        $this->runtime = new ChatPageRuntime();
        // The claims other cases left stand for agents this worker does not run; the runtime fixture puts them back.
        foreach ([TruthSourceRegistry::class, RtTruthSourceRegistry::class] as $registry) {
            new ReflectionProperty($registry, 'sources')->setValue(null, []);
        }
        foreach (['states', 'byConsumer'] as $name) {
            $property = new ReflectionProperty(SourceInterestRegistry::class, $name);
            $this->previousInterest[] = [$property, $property->getValue()];
            $property->setValue(null, []);
        }
        $this->runtime->open(self::RUNTIME_WRITER, new ChatSignalRouter(), self::RUNTIME_WRITER, adminView: false);
        ExecutionContext::setCurrentAgentId(null);
        RtTruthSourceRegistry::register(HilosUpload::RT_COLLECTION, TruthSourceKeys::all(), self::RUNTIME_WRITER);
        Hilos::$db->declareProcessWideReads();
        Hilos::$rt->declareProcessWideReads();

        $this->worker = new ChatWorkerManager(1);
        $this->agents = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($this->worker);
        Hilos::$browser->bindPageResender($this->worker);
        Hilos::$browser->bindSourceOwnerLocator($this->worker);
    }

    /** Returns the process to the state other cases expect. */
    protected function releaseIntegrationEnvironment(): void
    {
        $this->masterRtStream = null;
        $this->connectedTabs = [];
        FixtureCleanup::run(
            static fn () => RtOrdinaryAdmission::reset(),
            static fn () => AccountStandingResolver::forgetAll(),
            static fn () => SourceInterestRegistry::readsWhatItMounts(),
            function (): void {
                foreach ($this->previousInterest as [$property, $value]) {
                    $property->setValue(null, $value);
                }
            },
            fn () => $this->runtime?->close(),
            fn () => $this->databaseReader?->restore(),
        );
    }

    /**
     * Starts the agent the page's own route names for a connection.
     *
     * @param ?int $userId Person behind the connection, or null for a guest
     * @param string $page Page whose route names the owner
     * @return string Id of the started agent
     */
    protected function startOwner(?int $userId, string $page = ProfilePage::PAGE): string
    {
        $agentId = $userId === null
            ? $this->agents->buildAgentId(Hilos::getPageAgentIndexRoutes()[$page]->fallbackAgentType, null)
            : $this->agents->buildAgentId(Hilos::getPageRoutes()[$page], (string)$userId);
        self::assertNotNull($agentId);

        return $this->startAgent($agentId);
    }

    /**
     * @param string $agentId Resolved worker agent address
     * @return string Id of the started agent
     */
    protected function startAgent(string $agentId): string
    {
        $this->receive(new AgentStartDTO($agentId, array_values(array_unique([self::FIRST, self::SECOND, ...$this->connectedTabs]))));
        self::assertTrue($this->agents->hasAgent($agentId));

        return $agentId;
    }

    /**
     * @param string $agentId Agent the subscription is addressed to
     * @param string $tab Subscribing connection
     * @param string $page Subscribed page key
     */
    protected function subscribe(string $agentId, string $tab, string $page = ProfilePage::PAGE): void
    {
        $this->deliver(
            $agentId, SignalTypeConstants::PAGE_SUBSCRIBE,
            new WebSocketPageSubscribeSignalDTO($tab, $page),
            SignalSource::WEBSOCKET,
            page: $page,
        );
    }

    /**
     * @param string $agentId Agent serving the tab
     * @param string $tab Connection leaving the page
     * @param string $page Left page key
     */
    protected function unsubscribe(string $agentId, string $tab, string $page = ProfilePage::PAGE): void
    {
        $this->deliver($agentId, SignalTypeConstants::PAGE_UNSUBSCRIBE, new WebSocketPageUnsubscribeSignalDTO($tab), page: $page);
        $this->assertReleased($tab);
    }

    /**
     * Moves the first tab between owners the way the master does after its person changed.
     *
     * @param string $previous Agent the master releases
     * @param string $next Agent it asks to answer instead
     * @param string $page Page being handed off
     */
    protected function handoff(string $previous, string $next, string $page = ProfilePage::PAGE): void
    {
        self::assertNotNull(Hilos::$sr->pageSubscription(self::FIRST));
        $this->unsubscribe($previous, self::FIRST, $page);
        $identity = PageHandoffIdentity::current(self::FIRST);
        self::assertNotNull($identity);
        $this->deliver(
            $next, SignalTypeConstants::PAGE_ACCESS_REASSESS,
            new WebSocketPageSubscribeSignalDTO(self::FIRST, $page),
            meta: $identity->toMeta(),
            page: $page,
        );
    }

    /**
     * Delivers a rename another worker wrote and ends the tick of this one.
     *
     * @param int $userId Person renamed
     * @param string $name New name
     */
    protected function rename(int $userId, string $name): void
    {
        self::storeName($userId, $name);
        $this->hearRename($userId, $name);
        $this->endTick();
    }

    /**
     * @param int $userId Person another worker renames
     * @param string $name New name
     */
    protected static function storeName(int $userId, string $name): void
    {
        Database::sql('UPDATE hilos_user SET name = ? WHERE id = ?', [$name, $userId]);
    }

    /**
     * @param int $userId Person renamed by another worker
     * @param string $name New name
     */
    protected function hearRename(int $userId, string $name): void
    {
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(HilosDbContext::users, (string)$userId, [User::name => $name])));
    }

    /** Sends the open pages what the worker heard, as the end of its tick does. */
    protected function endTick(): void
    {
        self::assertSame([], ExecutionContext::run(new ExecutionFrame(), static fn (): array => Hilos::$browser->flushToSignalRouter()));
    }

    /**
     * From here on the worker reads only what a master sends it: what is declared so far has arrived but for one copy,
     * and what is declared later is reported to the returned master and waited for.
     *
     * @param string $late RT collection whose copy is still on its way
     * @return ChatProfileOwnerMaster Master recording the worker's reports
     */
    protected function connectToMaster(string $late): ChatProfileOwnerMaster
    {
        $master = new ChatProfileOwnerMaster();
        self::markArrived(
            SourceInterestRegistry::collections(SourceChange::KIND_RT),
            SourceInterestRegistry::collections(SourceChange::KIND_DB),
            $late,
        );
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($this->worker, $master);
        SourceInterestRegistry::readsWhatIsDelivered();

        return $master;
    }

    /**
     * Sends the worker what it reported and handles the frames that waited for nothing else.
     *
     * @param WorkerSourceInterestDTO $report Collections the worker reads
     * @param ?string $late RT collection whose copy is still on its way, or null when all of them arrive
     */
    protected function answerReport(WorkerSourceInterestDTO $report, ?string $late = null): void
    {
        self::markArrived($report->rtCollections, $report->dbCollections, $late);
        // A pass of the worker's loop: it clears the execution context behind every frame, so it stands in no frame of the case.
        new ReflectionMethod(WorkerManager::class, 'releaseParkedFrames')->invoke($this->worker, microtime(true));
    }

    /**
     * @param string $tab Connection to open
     * @param ?int $userId Person signed in on it, or null for a guest
     * @param ?int $impersonatorUserId Administrator behind a takeover, or null for an ordinary session
     * @return int Its session
     */
    protected function connect(string $tab, ?int $userId, ?int $impersonatorUserId = null): int
    {
        return $this->connectWithSession($tab, $userId, impersonatorUserId: $impersonatorUserId)[0];
    }

    /**
     * Inserts a durable session with explicit metadata and registers one live tab on it.
     *
     * @param string $tab Connection to open
     * @param ?int $userId Person signed in on it, or null for a guest
     * @param ?string $deviceName Session device label
     * @param ?string $browserTimeZone Browser IANA time zone
     * @param ?int $createdAt Creation moment in UTC ms, or now when null
     * @param ?int $lastSeenAt Last-seen moment in UTC ms, or creation moment when null
     * @param ?int $expiresAt Expiry moment in UTC ms, or null for no expiry
     * @param ?int $impersonatorUserId Administrator behind a takeover, or null for an ordinary session
     * @return array{0: int, 1: string} Session id and cookie token
     */
    protected function connectWithSession(
        string $tab,
        ?int $userId,
        ?string $deviceName = null,
        ?string $browserTimeZone = null,
        ?int $createdAt = null,
        ?int $lastSeenAt = null,
        ?int $expiresAt = null,
        ?int $impersonatorUserId = null,
    ): array {
        $token = SessionToken::mint();
        $created = $createdAt ?? TimeHelper::nowMs();
        $lastSeen = $lastSeenAt ?? $created;
        Database::sql(
            'INSERT INTO hilos_session (token, created_at, last_seen_at, expires_at, user_id, device_name, browser_time_zone, impersonator_user_id)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$token, $created, $lastSeen, $expiresAt, $userId, $deviceName, $browserTimeZone, $impersonatorUserId],
        );
        $sessionId = Database::lastInsertId();
        $this->runtime?->registerConnection($tab, $userId, $token, $sessionId);
        $this->connectedTabs[] = $tab;

        return [$sessionId, $token];
    }

    /**
     * Delivers a live RT connection creation from another worker through the real worker stream and flushes open pages.
     *
     * @param string $tab Newly opened tab accept key
     * @param int $userId Signed-in person
     * @param string $token Session token
     * @param int $sessionId Existing durable session id
     * @return array<string, mixed> Full connection row streamed into the worker
     */
    protected function openLiveTab(string $tab, int $userId, string $token, int $sessionId): array
    {
        $row = Connection::create($tab, $userId, $token, $sessionId)->toArray();
        $this->connectedTabs[] = $tab;
        $this->streamRtSync(new RtSyncCreatedSignalData(ChatRtContext::connections, $tab, $row));
        $this->endTick();

        return $row;
    }

    /**
     * Delivers a live RT connection removal from another worker through the real worker stream and flushes open pages.
     *
     * @param string $tab Closed tab accept key
     * @param array<string, mixed> $previousRow Full connection row before closure
     */
    protected function closeLiveTab(string $tab, array $previousRow): void
    {
        $this->connectedTabs = array_values(array_filter(
            $this->connectedTabs,
            static fn (string $existing): bool => $existing !== $tab,
        ));
        $this->streamRtSync(new RtSyncDeletedSignalData(ChatRtContext::connections, $tab, $previousRow));
        $this->endTick();
    }

    /**
     * Delivers a DB sync update of a durable session from another worker and flushes open pages.
     *
     * @param int $sessionId Updated session id
     * @param array<string, mixed> $row Updated session fields
     * @param array<string, mixed> $previous Previous values of changed fields
     */
    protected function hearSessionUpdate(int $sessionId, array $row, array $previous = []): void
    {
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(
            new DbSyncUpdatedSignalData(ChatDbContext::sessions, (string)$sessionId, $row, previous: $previous),
        ));
        $this->endTick();
    }

    /**
     * Delivers a committed legal acceptance creation fact to the worker and flushes open pages.
     *
     * @param int $acceptanceId Created legal acceptance primary key
     * @param int $userId Person who accepted the revision
     * @param string $document Accepted document key
     * @param string $revisionId Accepted revision id
     * @param int $acceptedAt Acceptance moment in UTC milliseconds
     */
    protected function hearLegalAcceptanceCreated(
        int $acceptanceId,
        int $userId,
        string $document,
        string $revisionId,
        int $acceptedAt,
    ): void {
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            HilosDbContext::legalAcceptances,
            (string)$acceptanceId,
            [
                EntityLegalAcceptance::id => $acceptanceId,
                EntityLegalAcceptance::user_id => $userId,
                EntityLegalAcceptance::document => $document,
                EntityLegalAcceptance::revision_id => $revisionId,
                EntityLegalAcceptance::accepted_at => $acceptedAt,
            ],
        )));
        $this->endTick();
    }

    /**
     * Inserts one legal acceptance row before agents load the person's acceptance set.
     *
     * @param int $userId Person holding the revision
     * @param LegalDocument $document Declared legal document
     * @param string $revisionId Declared revision id
     * @param int $acceptedAt Acceptance moment in UTC milliseconds
     */
    protected static function seedLegalAcceptance(
        int $userId,
        LegalDocument $document,
        string $revisionId,
        int $acceptedAt,
    ): void {
        Database::sql(
            'INSERT INTO hilos_legal_acceptance (user_id, document, revision_id, accepted_at) VALUES (?, ?, ?, ?)',
            [$userId, $document->value, $revisionId, $acceptedAt],
        );
    }

    /**
     * Seeds sign-in methods, passkey credential, second-factor app, backup code and wait setting for one person.
     *
     * @param int $userId Person to seed facts for
     * @param string $appLabel Authenticator label
     * @return array{0: int, 1: int, 2: int} OAuth identity id, passkey identity id, and passkey credential id
     */
    protected static function seedProfileFacts(int $userId, string $appLabel = 'Own app'): array
    {
        $now = TimeHelper::nowMs();
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, provider, verified, created_at, updated_at)'
            . " VALUES (?, 'oauth', ?, 'github', 1, ?, ?)",
            [$userId, 'github:sessions-' . $userId, $now, $now],
        );
        $oauthIdentityId = Database::lastInsertId();
        $credentialId = 'cred-sessions-' . $userId;
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at)'
            . " VALUES (?, 'passkey', ?, 1, ?, ?)",
            [$userId, $credentialId, $now, $now],
        );
        $passkeyIdentityId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_passkey_credential'
            . ' (identity_id, user_id, credential_id, public_key, algorithm, sign_count, user_handle, label, created_at)'
            . ' VALUES (?, ?, ?, ?, -7, 0, ?, ?, ?)',
            [$passkeyIdentityId, $userId, $credentialId, '-----BEGIN PUBLIC KEY-----', 'handle-' . $userId, 'Laptop key', $now],
        );
        $credentialRowId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, created_at)'
            . " VALUES (?, ?, 'JBSWY3DPEHPK3PXP', ?, ?)",
            [$userId, $appLabel, $now, $now],
        );
        Database::sql(
            'INSERT INTO hilos_second_factor_backup_code (user_id, code, created_at) VALUES (?, ?, ?), (?, ?, ?)',
            [$userId, 'codea' . $userId, $now, $userId, 'codeb' . $userId, $now],
        );
        Database::sql(
            'INSERT INTO hilos_second_factor_setting (user_id, reset_wait_days, updated_at) VALUES (?, 10, ?)',
            [$userId, $now],
        );

        return [$oauthIdentityId, $passkeyIdentityId, $credentialRowId];
    }

    /** @param ?int $userId Person the first tab's session now belongs to, or null after a sign-out */
    protected function bindFirst(?int $userId): void
    {
        $sessionId = Hilos::$rt->connections[self::FIRST]->sessionId;
        $previousUserId = Hilos::$rt->connections[self::FIRST]->userId;
        Database::sql('UPDATE hilos_session SET user_id = ? WHERE id = ?', [$userId, $sessionId]);
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            ChatDbContext::sessions,
            (string)$sessionId,
            [EntitySession::user_id => $userId],
            previous: [EntitySession::user_id => $previousUserId],
        )));
        self::asRuntimeWriter(static fn () => Hilos::$rt->connections[self::FIRST]->actions->bindUser($userId));
        $this->endTick();
        $this->takeFrames();
    }

    /**
     * @param int $sessionId Existing session the first tab is switching to
     * @param int $userId Person signed in on that session
     * @param string $token Token of that session
     */
    protected function switchFirstSession(int $sessionId, int $userId, #[SensitiveParameter] string $token): void
    {
        self::asRuntimeWriter(static fn () => Hilos::$rt->connections[self::FIRST]->actions->applySessionIdentity(
            $sessionId, $userId, $token,
        ));
        $this->endTick();
        $this->takeFrames();
    }

    /**
     * @param string $key Catalog setting to arrange for this case
     * @param string $value Value the application reads during the case
     */
    protected static function setSignInSetting(string $key, string $value): void
    {
        $owner = new SettingsLibraryAgent()->getId();
        TruthSourceRegistry::register(
            HilosDbContext::settings,
            TruthSourceKeys::all(),
            $owner,
            TruthSourceOperations::of(TruthSourceOperation::Add, TruthSourceOperation::Update),
        );
        ExecutionContext::run(new ExecutionFrame(agentId: $owner), static function () use ($key, $value): void {
            $setting = Hilos::$db->settings[$key] ?? null;
            if ($setting === null) {
                Hilos::$db->settings->actions->add($key, $value, Hilos::$setting->catalog());
            } else {
                $setting->actions->updateValue($value);
            }
        });
    }

    /**
     * Leaves a tab with a draft whose last attachment was refused as a picture.
     *
     * @param string $tab Connection holding the draft
     * @param int $userId Person behind it
     * @param string $text Draft's text
     * @param string ...$filenames Its attachments, in order
     */
    protected static function refuseLastPicture(string $tab, int $userId, string $text, string ...$filenames): void
    {
        self::asRuntimeWriter(static function () use ($tab, $userId, $text, $filenames): void {
            foreach ($filenames as $filename) {
                Hilos::$rt->hilosUploads->actions->open(
                    $tab, "upload of {$filename}", ChatAttachmentUploadTarget::NAME, $userId, $filename, 'image/png', 1, "unused {$filename}",
                );
            }
            $uploads = array_map(static fn (string $filename): string => "upload of {$filename}", $filenames);
            Hilos::$rt->connections[$tab]->actions->startOutboundModeration($text, $uploads);
            Hilos::$rt->connections[$tab]->actions->failOutboundModeration(
                ConnectionRuntimeConstants::OUTBOUND_MODERATION_PHASE_REJECTED, 'violence', $uploads[array_key_last($uploads)],
            );
        });
    }

    /**
     * @param string $name Display name
     * @param bool $admin Whether the person holds administrator rights
     * @return int Id of the new person
     */
    protected static function person(string $name, bool $admin = false): int
    {
        Database::sql('INSERT INTO hilos_user (name, admin, block) VALUES (?, ?, 0)', [$name, $admin ? 1 : 0]);

        return Database::lastInsertId();
    }

    /**
     * Seeds one confirmed sign-in method, one confirmed authenticator and one backup code outside this worker.
     *
     * @param int $userId Owner of the profile rows
     * @param string $identifier Unique OAuth subject
     * @param string $authenticatorLabel Confirmed authenticator label
     * @param string $backupCode Unused backup code
     * @param int $createdAt Moment in epoch milliseconds
     * @return int Inserted identity id
     */
    protected static function seedProfileMethods(
        int $userId,
        string $identifier,
        string $authenticatorLabel,
        string $backupCode,
        int $createdAt,
    ): int {
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, provider, verified, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::OAUTH, $identifier, 'github', $createdAt, $createdAt],
        );
        $identityId = Database::lastInsertId();
        Database::sql(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, created_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, $authenticatorLabel, 'JBSWY3DPEHPK3PXP', $createdAt, $createdAt],
        );
        Database::sql(
            'INSERT INTO hilos_second_factor_backup_code (user_id, code, created_at) VALUES (?, ?, ?)',
            [$userId, $backupCode, $createdAt],
        );

        return $identityId;
    }

    /**
     * @param int $userId Owner of the export request
     * @param int $requestedAt Request moment in epoch milliseconds
     * @return int Inserted export id
     */
    protected static function storePreparingExport(int $userId, int $requestedAt): int
    {
        Database::sql(
            'INSERT INTO hilos_data_export (user_id, state, requested_at) VALUES (?, ?, ?)',
            [$userId, DataExportState::PREPARING, $requestedAt],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $userId Owner of the ready copy
     * @param int $requestedAt Request moment in epoch milliseconds
     * @param int $finishedAt Completion moment in epoch milliseconds
     * @param int $expiresAt Expiry moment in epoch milliseconds
     * @param string $storedName Stored archive file name
     * @param int $sizeBytes Archive size in bytes
     * @return int Inserted export id
     */
    protected static function storeReadyExport(
        int $userId,
        int $requestedAt,
        int $finishedAt,
        int $expiresAt,
        string $storedName,
        int $sizeBytes,
    ): int {
        Database::sql(
            'INSERT INTO hilos_data_export (user_id, state, requested_at, finished_at, expires_at, stored_name, size_bytes, time_zone) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, DataExportState::READY, $requestedAt, $finishedAt, $expiresAt, $storedName, $sizeBytes, 'UTC'],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $exportId Existing export row id
     * @param int $finishedAt Completion moment in epoch milliseconds
     * @param int $expiresAt Expiry moment in epoch milliseconds
     * @param string $storedName Stored archive file name
     * @param int $sizeBytes Archive size in bytes
     */
    protected static function finishExportInDatabase(
        int $exportId,
        int $finishedAt,
        int $expiresAt,
        string $storedName,
        int $sizeBytes,
    ): void {
        Database::sql(
            'UPDATE hilos_data_export SET state = ?, finished_at = ?, expires_at = ?, stored_name = ?, size_bytes = ?, time_zone = ? '
                . 'WHERE id = ?',
            [DataExportState::READY, $finishedAt, $expiresAt, $storedName, $sizeBytes, 'UTC', $exportId],
        );
    }

    /**
     * Delivers DB_SYNC_CREATED for a preparing export written by the data export worker.
     *
     * @param int $exportId Inserted export row id
     * @param int $userId Owner of the export
     * @param int $requestedAt Request moment in epoch milliseconds
     */
    protected function hearDataExportCreated(int $exportId, int $userId, int $requestedAt): void
    {
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            HilosDbContext::dataExports,
            (string)$exportId,
            [
                EntityDataExport::id => $exportId,
                EntityDataExport::user_id => $userId,
                EntityDataExport::state => DataExportState::PREPARING,
                EntityDataExport::requested_at => $requestedAt,
                EntityDataExport::finished_at => null,
                EntityDataExport::expires_at => null,
                EntityDataExport::stored_name => null,
                EntityDataExport::size_bytes => null,
                EntityDataExport::time_zone => null,
            ],
        )));
    }

    /**
     * Delivers DB_SYNC_UPDATED for an export finished ready by the data export worker.
     *
     * @param int $exportId Existing export row id
     * @param int $finishedAt Completion moment in epoch milliseconds
     * @param int $expiresAt Expiry moment in epoch milliseconds
     * @param string $storedName Stored archive file name
     * @param int $sizeBytes Archive size in bytes
     */
    protected function hearDataExportReady(
        int $exportId,
        int $finishedAt,
        int $expiresAt,
        string $storedName,
        int $sizeBytes,
    ): void {
        $this->receive(new WorkerDbSyncUpdatedMessageDTO(new DbSyncUpdatedSignalData(
            HilosDbContext::dataExports,
            (string)$exportId,
            [
                EntityDataExport::state => DataExportState::READY,
                EntityDataExport::finished_at => $finishedAt,
                EntityDataExport::expires_at => $expiresAt,
                EntityDataExport::stored_name => $storedName,
                EntityDataExport::size_bytes => $sizeBytes,
                EntityDataExport::time_zone => 'UTC',
            ],
        )));
    }

    /**
     * @param int $userId Person whose erasure has begun
     * @param int $nowMs Current moment in epoch milliseconds
     */
    protected static function startAccountErasure(int $userId, int $nowMs): void
    {
        Database::sql(
            'INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at, started_at) VALUES (?, ?, ?, ?)',
            [$userId, $nowMs, $nowMs, $nowMs],
        );
    }

    /**
     * @param int $userId Folded account id
     * @param int $survivorUserId Survivor account id
     * @param int $mergedAt Merge moment in epoch milliseconds
     */
    protected static function markAccountMerged(int $userId, int $survivorUserId, int $mergedAt): void
    {
        Database::sql(
            'INSERT INTO hilos_user_merge (user_id, survivor_user_id, merged_at) VALUES (?, ?, ?)',
            [$userId, $survivorUserId, $mergedAt],
        );
    }

    /**
     * Accepts only the superseded first chat terms revision so the person's standing is frozen.
     *
     * @param int $userId Person to freeze on lapsed terms
     * @param int $acceptedAt Acceptance moment in epoch milliseconds
     */
    protected static function freezeOnPreviousTerms(int $userId, int $acceptedAt): void
    {
        Database::sql(
            'INSERT INTO hilos_legal_acceptance (user_id, document, revision_id, accepted_at) VALUES (?, ?, ?, ?)',
            [$userId, LegalDocument::TERMS->value, '2026-09-17', $acceptedAt],
        );
        AccountStandingResolver::forgetAll();
    }

    /** @return list<int|string> Export row ids currently held in this worker's ORM cache */
    protected static function cachedDataExportIds(): array
    {
        $collection = Hilos::$db->getObjectCollection(HilosDbContext::dataExports);
        self::assertInstanceOf(Objects::class, $collection);

        return array_keys(new ReflectionProperty(Objects::class, 'objects')->getValue($collection));
    }

    /**
     * @param ?GroupSocketFixture $socket Optional socket master to apply queued group joins to
     * @return array<string, PageResponseSignalData|PageSubscriptionErrorSignalData> The one page frame each tab was sent, in the order of sending
     */
    protected function takeFrames(?GroupSocketFixture $socket = null): array
    {
        $this->joins = [];
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch) {
                $socket?->apply($signal);
                $this->joins[$signal->acceptKey][] = $signal->operation->group;
                continue;
            }
            $frame = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($frame instanceof PageResponseSignalData || $frame instanceof PageSubscriptionErrorSignalData) {
                $tab = $signal->data->targetAcceptKey;
                self::assertNotNull($tab);
                self::assertArrayNotHasKey($tab, $frames, 'One frame for a tab');
                $frames[$tab] = $frame;
            }
        }

        return $frames;
    }

    /**
     * Counts the SELECT statements of some work. The rollback scope asks for the session's SQL mode before every statement,
     * and that question is a SELECT too, so the count is taken off what counting alone costs, and zero means no statement at all.
     *
     * @param callable(): mixed $work Work to measure
     * @return int Zero when it made no statement, more otherwise
     */
    protected static function selectsOf(callable $work): int
    {
        $idle = self::selectCount();
        $before = self::selectCount();
        $work();

        return self::selectCount() - $before - ($before - $idle);
    }

    /** @return int SELECT statements made on the test connection so far */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }

    /** @param string $tab Connection that must hold neither a subscription nor any source of its page */
    private function assertReleased(string $tab): void
    {
        self::assertNull(Hilos::$sr->pageSubscription($tab));
        foreach ([SourceChange::KIND_DB, SourceChange::KIND_RT] as $kind) {
            self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::page($tab), $kind));
        }
    }

    /**
     * @param string $agentId Agent addressed by the master
     * @param string $type Page signal type
     * @param SignalDataInterface $payload Page request
     * @param string $source Logical source of the request
     * @param array<string, int|string> $meta Handoff metadata
     * @param string $page Subscribed page key
     */
    private function deliver(
        string $agentId,
        string $type,
        SignalDataInterface $payload,
        string $source = SignalSource::DAEMON,
        array $meta = [],
        string $page = ProfilePage::PAGE,
    ): void {
        $this->receive(new DaemonAgentMessageDTO($agentId, new SignalDTO(
            new SignalSource($source), new SignalType($type), new SignalName($page), $payload, $meta,
        )));
    }

    /**
     * Streams one RT sync fact from the master and drains every RT pass the worker still owes.
     *
     * @param RtSyncSignalDataInterface $signalData RT sync fact streamed from the master
     */
    private function streamRtSync(RtSyncSignalDataInterface $signalData): void
    {
        $this->masterRtStream ??= new RtSyncStreamChannel(
            fn (RtSyncStreamFrame $frame) => $this->receive(new WorkerRtSyncStreamDTO($frame)),
            static fn (): null => null,
        );
        $this->masterRtStream->send($signalData);

        $pass = new ReflectionMethod(WorkerManager::class, 'runRtPass');
        $owes = new ReflectionMethod(WorkerManager::class, 'hasRtPassWork');
        for ($passes = 0; $passes < self::MAX_OWED_RT_PASSES && $owes->invoke($this->worker); $passes++) {
            ExecutionContext::run(new ExecutionFrame(), fn () => $pass->invoke($this->worker));
        }
        self::assertFalse($owes->invoke($this->worker), 'The RT passes the worker owed are run');
    }

    /** @param WorkerDTO $message Frame of the master, handled outside any agent */
    protected function receive(WorkerDTO $message): void
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->worker->handleDaemonMessage($message));
    }

    /**
     * @param list<string> $rtCollections RT collections whose state arrived
     * @param list<string> $dbCollections DB collections whose word arrived
     * @param ?string $late RT collection to leave out
     */
    private static function markArrived(array $rtCollections, array $dbCollections, ?string $late): void
    {
        foreach ([
            SourceChange::KIND_RT => array_diff($rtCollections, [$late]),
            SourceChange::KIND_DB => $dbCollections,
        ] as $kind => $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                SourceInterestRegistry::markReady($kind, $collectionKey);
            }
        }
    }

    /** @param callable(): mixed $write Runtime write of an owner outside this worker */
    private static function asRuntimeWriter(callable $write): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::RUNTIME_WRITER), $write);
    }
    /**
     * @param string ...$tabs Tabs expecting one full answer each
     * @return array<string, PagePayload> Wire-roundtripped full notification answers
     */
    protected function notificationAnswers(string ...$tabs): array
    {
        return $this->notificationSectionAnswers(ProfileNotificationsPage::PAGE, ...$tabs);
    }

    /**
     * @param string $page Page whose full answer carries the notification section
     * @param string ...$tabs Tabs expecting one full answer each
     * @return array<string, PagePayload> Wire-roundtripped full answers of that page
     */
    protected function notificationSectionAnswers(string $page, string ...$tabs): array
    {
        $frames = $this->takeFrames();
        self::assertSame($tabs, array_keys($frames));

        return array_map(static function (PageResponseSignalData|PageSubscriptionErrorSignalData $frame) use ($page): PagePayload {
            self::assertInstanceOf(PageResponseSignalData::class, $frame);
            self::assertSame($page, $frame->pageKey);
            $payload = PageResponseSignalData::fromArray($frame->toArray())->payload;
            self::assertArrayHasKey(ProfileNotificationsPage::NOTIFICATION_SECTION, $payload->data);

            return $payload;
        }, $frames);
    }

    /**
     * @param PagePayload $payload Full answer carrying the notification section
     * @param string $channel Channel name
     * @return array<string, mixed> Channel row from the answer
     */
    protected static function notificationChannel(PagePayload $payload, string $channel): array
    {
        $channels = array_column(
            $payload->data[ProfileNotificationsPage::NOTIFICATION_SECTION][NotificationPreferencesSectionData::channels],
            null,
            NotificationChannelState::channel,
        );
        self::assertArrayHasKey($channel, $channels);

        return $channels[$channel];
    }

    /**
     * @param PagePayload $payload Full answer carrying the notification section
     * @param string $channel Channel name
     * @param bool $hasAddress Whether the channel can deliver
     * @param ?string $address Display address, when the channel has one
     */
    protected static function assertNotificationAddress(PagePayload $payload, string $channel, bool $hasAddress, ?string $address = null): void
    {
        $row = self::notificationChannel($payload, $channel);
        self::assertSame([$hasAddress, $address], [$row[NotificationChannelState::hasAddress], $row[NotificationChannelState::address]]);
    }
}

/** A master that is always connected and keeps what the worker sends it. */
final class ChatProfileOwnerMaster extends WorkerDaemonClient
{
    /** @var list<WorkerSourceInterestDTO> Reports of what the worker reads, in order */
    private array $reports = [];

    /** @param WorkerDTO|array<string, mixed> $data Frame of the worker */
    public function send(WorkerDTO|array $data): void
    {
        if ($data instanceof WorkerSourceInterestDTO) {
            $this->reports[] = $data;
        }
    }

    /** @return bool Always true: the link of the case never drops */
    public function isConnected(): bool
    {
        return true;
    }

    /** @return WorkerSourceInterestDTO What the worker last said it reads */
    public function lastReport(): WorkerSourceInterestDTO
    {
        return $this->reports[array_key_last($this->reports)];
    }
}
