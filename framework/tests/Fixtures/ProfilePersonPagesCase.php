<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\AccountDeletion\AccountDeletionStateProjector;
use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\PushSubscription;
use Hilos\Database\Object\Item\Session;
use Hilos\Database\Object\Item\User;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\DataExport\DataExportGroup;
use Hilos\DataExport\DataExportState;
use Hilos\DataExport\DataExportStateProjector;
use Hilos\DataExport\DTO\DataExportStateSignalData;
use Hilos\Hilos;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Mail\Delivery\MailDeliveryChannel;
use Hilos\Notification\Delivery\DeliveryChannelSettings;
use Hilos\Notification\DTO\NotificationChannelState;
use Hilos\Notification\DTO\NotificationPreferencesSectionData;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\Profile\HilosProfileIdentitiesBrowserList;
use Hilos\Pages\Profile\HilosProfileTimeZones;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * The own-profile pages of one project, each answered by the agent its address names (HIL-2713).
 *
 * A project's case names its pages, its database bootstrap and its worker. The rest goes the way a
 * node goes: the production worker starts the agent the page's route names, takes the subscription
 * from the master's frame and hears the facts other workers wrote. Two people hold a row of every
 * kind the profile shows, and the answers are checked for the first of them. The rows live inside
 * the rollback scope, so a case leaves nothing in the database.
 */
abstract class ProfilePersonPagesCase extends RollbackIntegrationTestCase
{
    /** Whether the project's own-connection block also names the person. */
    protected const bool SELF_CONNECTION_NAMES_PERSON = false;

    protected const string OWN_TAB = 'profile-person-own';
    protected const string SECOND_TAB = 'profile-person-second';
    protected const string FOREIGN_TAB = 'profile-person-foreign';
    protected const string GUEST_TAB = 'profile-person-guest';

    /** 2026-09-27T10:00:00Z in epoch milliseconds. */
    protected const int OWN_MOMENT = 1790503200000;
    /** 2026-09-29T10:00:00Z in epoch milliseconds. */
    protected const int FOREIGN_MOMENT = 1790676000000;
    /** How long after its request either account is to be deleted, in milliseconds. */
    private const int DELETION_WAIT_MS = 2592000000;

    private const string OWN = 'Own';
    private const string FOREIGN = 'Foreign';

    /** Runtime collection every project keeps its connections in. */
    private const string CONNECTIONS = 'connections';

    /** Page data block a project shows the tab its own connection in. */
    private const string SELF_CONNECTION = 'selfConnection';

    /** Writes the connections and the settings the way their owners do on other workers. */
    private const string OUTSIDE_WRITER = 'profile-person-outside';

    protected int $ownId;
    protected int $foreignId;

    /** @var array<string, list<string>> Groups each tab was put into by the frames last taken */
    protected array $joins = [];

    /** Agents living in the worker of the case. */
    protected AgentManager $agents;

    private WorkerManager $worker;
    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;

    /** @var list<array{ReflectionProperty, array<string, mixed>}> Claims and reader interest of the process before the case */
    private array $previousRegistries = [];

    /** @var array<string, int> Session of each connected tab */
    private array $sessions = [];

    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page the project serves */
    abstract public static function pages(): iterable;

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    abstract protected function initializeDatabase(bool $initHilos): void;

    /** @return WorkerManager The project's production worker */
    abstract protected function createWorker(): WorkerManager;

    /** Mounts the project's worker with no agent in it and no claim left by another case. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->initializeDatabase(Hilos::$db === null);
        Hilos::$db->forgetLoadedDataForTest();
        AccountStandingResolver::forgetAll();
        RtOrdinaryAdmission::reset();
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        foreach ([
            [TruthSourceRegistry::class, 'sources'],
            [RtTruthSourceRegistry::class, 'sources'],
            [SourceInterestRegistry::class, 'states'],
            [SourceInterestRegistry::class, 'byConsumer'],
        ] as [$registry, $name]) {
            $property = new ReflectionProperty($registry, $name);
            $this->previousRegistries[] = [$property, $property->getValue()];
            $property->setValue(null, []);
        }
        Hilos::$db->declareProcessWideReads();
        Hilos::$rt->declareProcessWideReads();
        RtTruthSourceRegistry::register(self::CONNECTIONS, TruthSourceKeys::all(), self::OUTSIDE_WRITER);
        self::fromOutside(static fn () => Hilos::$rt->connections->actions->clear());

        $this->worker = $this->createWorker();
        $this->agents = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($this->worker);
        Hilos::appClass()::initBrowser();
        Hilos::$browser->bindPageResender($this->worker);
        Hilos::$browser->bindSourceOwnerLocator($this->worker);
    }

    /** Seeds both people, a tab of each and the mail channel their notification sections show. */
    protected function setUpInTransaction(): void
    {
        self::enableMailChannel();
        $this->ownId = self::person(self::OWN, self::OWN_MOMENT);
        $this->foreignId = self::person(self::FOREIGN, self::FOREIGN_MOMENT);
        Database::sql(
            'INSERT INTO hilos_notification_preference (user_id, channel, enabled, created_at, updated_at) VALUES (?, ?, 0, ?, ?)',
            [$this->ownId, MailDeliveryChannel::NAME, self::OWN_MOMENT, self::OWN_MOMENT],
        );
        $this->connect(self::OWN_TAB, $this->ownId, 'Own browser');
        $this->connect(self::FOREIGN_TAB, $this->foreignId, 'Foreign browser');
    }

    /** Returns the process to the state other cases expect. */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            static fn () => self::fromOutside(static fn () => Hilos::$rt->connections->actions->clear()),
            static fn () => RtOrdinaryAdmission::reset(),
            static fn () => AccountStandingResolver::forgetAll(),
            function (): void {
                foreach ($this->previousRegistries as [$property, $value]) {
                    $property->setValue(null, $value);
                }
                $this->previousRegistries = [];
            },
            function (): void {
                Hilos::$sr = $this->previousRouter;
                Hilos::$browser = $this->previousBrowser;
            },
        );
    }

    /** The cases below run over every profile page the project registers, so a page added later is not left out. */
    public function testTheCasesCoverEveryRegisteredProfilePage(): void
    {
        self::assertEqualsCanonicalizing(
            array_values(array_filter(
                Hilos::appClass()::PAGES,
                static fn (string $page): bool => is_subclass_of($page, AbstractHilosProfileSectionPage::class),
            )),
            array_column([...static::pages()], 0),
        );
    }

    /**
     * The person's own agent gives the tab one full answer: the common sections, the page's own one, and nothing of the other person.
     * No other agent is started for the page, the project's shared one included.
     *
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Opened profile page
     */
    #[DataProvider('pages')]
    public function testThePersonsAgentAnswersOnceWithTheirDataAlone(string $pageClass): void
    {
        $this->open(self::OWN_TAB, $this->ownId, $pageClass);

        $frames = $this->takeFrames();
        self::assertSame([self::OWN_TAB], array_keys($frames));
        $payload = self::fullAnswer($frames[self::OWN_TAB], $pageClass);
        $subscription = Hilos::$sr->pageSubscription(self::OWN_TAB);
        self::assertSame([HilosAgentType::HILOS_USER, (string)$this->ownId], [$subscription?->agentType, $subscription?->agentIndex]);
        self::assertSame(
            [$this->agents->buildAgentId(HilosAgentType::HILOS_USER, (string)$this->ownId)],
            array_keys($this->agents->getAgents()),
        );

        $this->assertCommonSections($payload);
        $this->assertSelfConnection($pageClass, $payload);
        $this->assertOwnSection($pageClass, $payload);
        $this->assertNothingForeign($payload);
    }

    /**
     * A guest is refused at the users library: no person's agent is started for the page, and the tab joins no group.
     *
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Opened profile page
     */
    #[DataProvider('pages')]
    public function testAGuestIsRefusedAtTheUsersLibrary(string $pageClass): void
    {
        $this->connect(self::GUEST_TAB, null, 'Guest browser');

        $this->open(self::GUEST_TAB, null, $pageClass);

        $frames = $this->takeFrames();
        self::assertSame([self::GUEST_TAB], array_keys($frames));
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $frames[self::GUEST_TAB]);
        self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $frames[self::GUEST_TAB]->httpCode);
        self::assertSame($pageClass::PAGE, $frames[self::GUEST_TAB]->page);
        self::assertSame([], $this->joins);
        self::assertSame([HilosAgentType::HILOS_USERS_LIBRARY], array_keys($this->agents->getAgents()));
    }

    /**
     * Opens a page the way the master does: at the agent the page's own route names for the person of the tab.
     *
     * @param string $tab Subscribing connection
     * @param ?int $userId Person behind it, or null for a guest
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Opened profile page
     */
    protected function open(string $tab, ?int $userId, string $pageClass): void
    {
        $page = $pageClass::PAGE;
        $agentId = $userId === null
            ? $this->agents->buildAgentId(Hilos::appClass()::getPageAgentIndexRoutes()[$page]->fallbackAgentType, null)
            : $this->agents->buildAgentId(Hilos::appClass()::getPageRoutes()[$page], (string)$userId);
        self::assertNotNull($agentId);
        if (!$this->agents->hasAgent($agentId)) {
            $this->receive(new AgentStartDTO($agentId, array_keys($this->sessions)));
        }
        self::assertTrue($this->agents->hasAgent($agentId));
        // What starting the agent sent is no answer to the page.
        $this->takeFrames();
        $this->receive(new DaemonAgentMessageDTO($agentId, new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO($tab, $page),
        )));
    }

    /**
     * @param string $tab Connection to open
     * @param ?int $userId Person signed in on it, or null for a guest
     * @param string $deviceName Label of its session
     */
    protected function connect(string $tab, ?int $userId, string $deviceName): void
    {
        $token = SessionToken::mint();
        Database::sql(
            'INSERT INTO hilos_session (token, created_at, last_seen_at, user_id, device_name) VALUES (?, ?, ?, ?, ?)',
            [$token, self::OWN_MOMENT, self::OWN_MOMENT, $userId, $deviceName],
        );
        $this->sessions[$tab] = Database::lastInsertId();
        self::fromOutside(fn () => Hilos::$rt->connections->actions->register($tab, $userId, $token, $this->sessions[$tab]));
    }

    /**
     * Delivers a row another worker created and ends the tick of this one.
     *
     * @param string $collectionKey Collection of the row
     * @param int $id Stored row id
     */
    protected function hearCreated(string $collectionKey, int $id): void
    {
        $this->receive(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(
            $collectionKey, (string)$id, Hilos::$db->{$collectionKey}[$id]->toArray(),
        )));
        $this->endTick();
    }

    /** Sends the open pages what the worker heard, as the end of its tick does. */
    protected function endTick(): void
    {
        self::assertSame([], ExecutionContext::run(new ExecutionFrame(), static fn (): array => Hilos::$browser->flushToSignalRouter()));
    }

    /** @param WorkerDTO $message Frame of the master, handled outside any agent */
    protected function receive(WorkerDTO $message): void
    {
        ExecutionContext::run(new ExecutionFrame(), fn () => $this->worker->handleDaemonMessage($message));
    }

    /** @return array<string, PageResponseSignalData|PageSubscriptionErrorSignalData> The one page frame each tab was sent, in the order of sending */
    protected function takeFrames(): array
    {
        $this->joins = [];
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch) {
                $this->joins[$signal->acceptKey][] = $signal->operation->group;
                continue;
            }
            $frame = $signal->data instanceof WebSocketSignalData ? $signal->data->data : null;
            if ($frame instanceof PageResponseSignalData || $frame instanceof PageSubscriptionErrorSignalData) {
                $tab = $signal->data->targetAcceptKey;
                self::assertNotNull($tab);
                self::assertArrayNotHasKey($tab, $frames, 'One page frame for a tab');
                $frames[$tab] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @param PageResponseSignalData|PageSubscriptionErrorSignalData $frame Frame a tab was sent
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Page it is to answer
     * @return PagePayload Wire-roundtripped payload of a full answer of that page
     */
    protected static function fullAnswer(PageResponseSignalData|PageSubscriptionErrorSignalData $frame, string $pageClass): PagePayload
    {
        self::assertInstanceOf(PageResponseSignalData::class, $frame);
        self::assertSame($pageClass::PAGE, $frame->pageKey);
        $payload = PageResponseSignalData::fromArray($frame->toArray())->payload;
        self::assertArrayHasKey(AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION, $payload->data);

        return $payload;
    }

    /**
     * @param PagePayload $payload Answer or list update of the Devices page
     * @return array<int, ?int> Gone moment by device id, in list order
     */
    protected static function goneAtByDevice(PagePayload $payload): array
    {
        return array_column(
            self::slot($payload, 'profileDevices', HilosDbContext::pushSubscriptions), PushSubscription::goneAt, PushSubscription::id,
        );
    }

    /**
     * @param PagePayload $payload Full answer of any profile page
     * @return list<string> Addresses of the person's sign-in methods, in list order
     */
    protected static function addresses(PagePayload $payload): array
    {
        return array_column(self::slot($payload, HilosProfileIdentitiesBrowserList::LIST, HilosDbContext::identities), Identity::identifier);
    }

    /**
     * @param int $userId Person the address belongs to
     * @param string $address Confirmed email address
     * @param int $confirmedAt Moment it was confirmed at, in epoch milliseconds
     * @return int Stored sign-in method id
     */
    protected static function confirmedAddress(int $userId, string $address, int $confirmedAt): int
    {
        Database::sql(
            'INSERT INTO hilos_identity (user_id, type, identifier, verified, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?)',
            [$userId, IdentityType::MAGIC_LINK, $address, $confirmedAt, $confirmedAt],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $userId Person holding the device
     * @param string $deviceName Device label
     * @param ?int $goneAt Moment a delivery found the device gone, or null while it answers
     * @return int Stored device id
     */
    protected static function device(int $userId, string $deviceName, ?int $goneAt = null): int
    {
        $endpoint = 'https://push.example.test/' . $userId . '/' . rawurlencode($deviceName);
        Database::sql(
            'INSERT INTO hilos_push_subscription'
            . ' (user_id, endpoint, p256dh, auth, device_name, endpoint_hash, gone_at, created_at, revision)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)',
            [$userId, $endpoint, 'browser-key', 'browser-auth', $deviceName, hash('sha256', $endpoint), $goneAt, self::OWN_MOMENT],
        );

        return Database::lastInsertId();
    }

    /**
     * @param int $userId Person who accepted
     * @param LegalDocument $document Accepted document
     * @param int $acceptedAt Acceptance moment in epoch milliseconds
     * @return int Stored acceptance id of the document's latest revision
     */
    protected static function acceptance(int $userId, LegalDocument $document, int $acceptedAt): int
    {
        Database::sql(
            'INSERT INTO hilos_legal_acceptance (user_id, document, revision_id, accepted_at) VALUES (?, ?, ?, ?)',
            [$userId, $document->value, LegalCatalogResolver::latestRevision($document)->id, $acceptedAt],
        );

        return Database::lastInsertId();
    }

    /**
     * @param PagePayload $payload Answer carrying the agreements state
     * @return array<string, list<array{revisionId: string, acceptedAt: int}>> The person's acceptance marks by document
     */
    protected static function acceptanceMarks(PagePayload $payload): array
    {
        return array_column($payload->data[LegalAgreementsProjector::SECTION]['documents'], 'accepted', 'document');
    }

    /** @param PagePayload $payload Full answer of any profile page */
    private function assertCommonSections(PagePayload $payload): void
    {
        self::assertSame(
            Hilos::hasFeature(HilosFeature::PROFILE_PHOTO),
            $payload->data[AbstractHilosProfileSectionPage::PROFILE_PHOTO_SECTION],
        );
        $secondFactor = $payload->data[AbstractHilosProfileSectionPage::SECOND_FACTOR_SECTION];
        self::assertSame(['Own app'], array_column($secondFactor['authenticators'], 'label'));
        self::assertSame([1, 1], [$secondFactor['backupCodesLeft'], $secondFactor['backupCodesTotal']]);
        self::assertSame(['own@example.test'], self::addresses($payload));
        self::assertSame(
            HilosPageConstants::HILOS_PROFILE,
            $payload->data[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER][PageCatalogConstants::WIRE_CHILD_PAGE],
        );
    }

    /**
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Opened profile page
     * @param PagePayload $payload Its full answer
     */
    private function assertOwnSection(string $pageClass, PagePayload $payload): void
    {
        $joined = [];
        switch ($pageClass::PAGE) {
            case HilosPageConstants::HILOS_PROFILE:
                self::assertSame([
                    AccountDeletionStateSignalData::requestedAt => self::OWN_MOMENT,
                    AccountDeletionStateSignalData::effectiveAt => self::OWN_MOMENT + self::DELETION_WAIT_MS,
                ], $payload->data[AccountDeletionStateProjector::SECTION][AccountDeletionStateSignalData::deletion]);
                self::assertNotSame([], $payload->lists[HilosProfileTimeZones::LIST]);
                $joined = [AccountDeletionGroup::forUser($this->ownId)];
                break;
            case HilosPageConstants::HILOS_PROFILE_SESSIONS:
                self::assertSame(
                    [$this->sessions[self::OWN_TAB] => 'Own browser'],
                    array_column(self::slot($payload, 'profileSessions', HilosDbContext::sessions), Session::deviceName, Session::id),
                );
                break;
            case HilosPageConstants::HILOS_PROFILE_DEVICES:
                $this->assertMailMuted($payload);
                self::assertSame([null, self::OWN_MOMENT], array_values(self::goneAtByDevice($payload)));
                break;
            case HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS:
                $this->assertMailMuted($payload);
                self::assertSame(
                    isset(Hilos::appClass()::PAGES[HilosPageConstants::HILOS_PROFILE_SIGN_IN]) ? HilosPageConstants::HILOS_PROFILE_SIGN_IN : null,
                    $payload->data[AbstractHilosProfileNotificationsPage::ADDRESS_SECTION][PageCatalogConstants::WIRE_CHILD_PAGE] ?? null,
                );
                break;
            case HilosPageConstants::HILOS_PROFILE_AGREEMENTS:
                $this->assertOwnAcceptance($payload);
                self::assertSame(
                    LegalAgreementsProjector::textsFor($this->ownId, LegalStandingResolver::today()),
                    $payload->data[LegalAgreementsProjector::TEXTS_SECTION],
                );
                break;
            case HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY:
                $this->assertOwnAcceptance($payload);
                self::assertSame(LegalAgreementsProjector::revisions(), $payload->data[LegalAgreementsProjector::REVISIONS_SECTION]);
                break;
            case HilosPageConstants::HILOS_PROFILE_DATA:
                self::assertSame([
                    DataExportStateSignalData::state => DataExportState::PREPARING,
                    DataExportStateSignalData::requestedAt => self::OWN_MOMENT,
                    DataExportStateSignalData::finishedAt => null,
                    DataExportStateSignalData::expiresAt => null,
                    DataExportStateSignalData::sizeBytes => null,
                ], $payload->data[DataExportStateProjector::SECTION]);
                $joined = [DataExportGroup::forUser($this->ownId)];
                break;
            case HilosPageConstants::HILOS_PROFILE_SIGN_IN:
            case HilosPageConstants::HILOS_PROFILE_SECURITY:
                // Their own sections are the sign-in methods and the second factor every profile page carries.
                break;
            default:
                self::fail("No expectation for {$pageClass}");
        }
        self::assertSame($joined === [] ? [] : [self::OWN_TAB => $joined], $this->joins);
    }

    /**
     * The tab's own connection is in the answer of the pages the project binds it to in PAGE_DATA, and no other page names it.
     *
     * @param class-string<AbstractHilosProfileSectionPage> $pageClass Opened profile page
     * @param PagePayload $payload Its full answer
     */
    private function assertSelfConnection(string $pageClass, PagePayload $payload): void
    {
        if (!isset(Hilos::appClass()::PAGE_DATA[$pageClass::PAGE][self::SELF_CONNECTION])) {
            self::assertArrayNotHasKey(self::SELF_CONNECTION, $payload->data);

            return;
        }

        $connection = $payload->data[self::SELF_CONNECTION];
        self::assertSame(
            [self::OWN_TAB, $this->ownId, $this->sessions[self::OWN_TAB], static::SELF_CONNECTION_NAMES_PERSON ? 'Own person' : null],
            [
                $connection[HilosSessionConnection::acceptKey],
                $connection[HilosSessionConnection::userId],
                $connection[HilosSessionConnection::sessionId],
                $connection[User::name] ?? null,
            ],
        );
    }

    /** @param PagePayload $payload Answer carrying the notification section, where this person muted the mail and the other did not */
    private function assertMailMuted(PagePayload $payload): void
    {
        $channels = array_column(
            $payload->data[AbstractHilosProfileNotificationsPage::NOTIFICATION_SECTION][NotificationPreferencesSectionData::channels],
            null,
            NotificationChannelState::channel,
        );
        $mail = $channels[MailDeliveryChannel::NAME];
        self::assertSame(
            [false, true, 'own@example.test'],
            [$mail[NotificationChannelState::allowed], $mail[NotificationChannelState::hasAddress], $mail[NotificationChannelState::address]],
        );
    }

    /** @param PagePayload $payload Answer carrying the agreements state, where this person accepted the Terms alone */
    private function assertOwnAcceptance(PagePayload $payload): void
    {
        self::assertSame([
            LegalDocument::TERMS->value => [
                ['revisionId' => LegalCatalogResolver::latestRevision(LegalDocument::TERMS)->id, 'acceptedAt' => self::OWN_MOMENT],
            ],
            LegalDocument::PRIVACY->value => [],
        ], self::acceptanceMarks($payload));
    }

    /**
     * Every row of the second person carries a word or a moment of theirs, and none of these is in the answer.
     *
     * @param PagePayload $payload Full answer to the first person
     */
    private function assertNothingForeign(PagePayload $payload): void
    {
        $answer = json_encode($payload->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('own@example.test', $answer);
        foreach (['Foreign', 'foreign@example.test', self::FOREIGN_TAB, (string)self::FOREIGN_MOMENT] as $mark) {
            self::assertStringNotContainsString($mark, $answer);
        }
    }

    /**
     * @param PagePayload $payload Answer or list update
     * @param string $list Browser list of one item
     * @param string $collectionKey Source of the item's rows
     * @return list<array<string, mixed>> Rows of that source
     */
    private static function slot(PagePayload $payload, string $list, string $collectionKey): array
    {
        $items = $payload->lists[$list][PagePayload::items];
        self::assertCount(1, $items);

        return $items[0][PagePayload::slots][$collectionKey];
    }

    /**
     * Stores a person with one row of every kind the profile shows.
     *
     * @param string $word Word every visible row of the person starts with
     * @param int $moment Moment their dated rows carry
     * @return int Their id
     */
    private static function person(string $word, int $moment): int
    {
        Database::sql('INSERT INTO hilos_user (name, admin, block) VALUES (?, 0, 0)', ["{$word} person"]);
        $userId = Database::lastInsertId();
        self::confirmedAddress($userId, strtolower($word) . '@example.test', $moment);
        Database::sql(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, created_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, "{$word} app", 'JBSWY3DPEHPK3PXP', $moment, $moment],
        );
        Database::sql(
            'INSERT INTO hilos_second_factor_backup_code (user_id, code, created_at) VALUES (?, ?, ?)',
            [$userId, strtolower($word) . '-code', $moment],
        );
        Database::sql(
            'INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at) VALUES (?, ?, ?)',
            [$userId, $moment, $moment + self::DELETION_WAIT_MS],
        );
        Database::sql(
            'INSERT INTO hilos_data_export (user_id, state, requested_at) VALUES (?, ?, ?)',
            [$userId, DataExportState::PREPARING, $moment],
        );
        self::device($userId, "{$word} laptop");
        self::device($userId, "{$word} phone", $moment);
        self::acceptance($userId, LegalDocument::TERMS, $moment);

        return $userId;
    }

    /** Switches the mail channel of the installation on, as the settings library does. */
    private static function enableMailChannel(): void
    {
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::OUTSIDE_WRITER);
        self::fromOutside(static function (): void {
            $key = DeliveryChannelSettings::enabledKey(MailDeliveryChannel::NAME);
            $setting = Hilos::$db->settings[$key] ?? null;
            if ($setting === null) {
                Hilos::$db->settings->actions->add($key, true, Hilos::$setting->catalog());
            } else {
                $setting->actions->updateValue(true);
            }
        });
    }

    /** @param callable(): mixed $write Write of an owner outside this worker */
    private static function fromOutside(callable $write): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::OUTSIDE_WRITER), $write);
    }
}
