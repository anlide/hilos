<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Contacts;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsContactAddSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Contacts\Library\ContactsLibraryAgentDaemon;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\Library\SettingsLibraryAgentDaemon;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosContactBlocksBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * Production page → worker → ContactsLibraryAgent → page handover for `hilos_contact_add`.
 *
 * Uses the commit-capable lifecycle outside an always-rollback scope because committed writes
 * drive Change Log triggers, DbSyncCreatedSignalData, and live `/hilos/contacts` and `/contacts`
 * browser fan-out.
 */
final class ContactAddIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ADMIN_ACCEPT = 'contact-add-admin';
    private const string GUEST_ACCEPT = 'contact-add-guest';
    private const string MEMBER_ACCEPT = 'contact-add-member';
    private const string RT_OWNER_AGENT_ID = 'contact-add-rt-owner';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousApp = Hilos::class;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousInterests = [];
    /** @var array<string, mixed> */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactAddWorker $worker;
    private PageSignalRouter $gatekeeper;
    private ContactAddBrowser $browser;
    private int $blockId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousSettings = Hilos::$setting;
        $this->previousBrowser = Hilos::$browser;
        foreach (['mirrors', 'reactions', 'provenance'] as $property) {
            $this->previousBus[$property] = new ReflectionProperty(SourceChangeBus::class, $property)->getValue();
        }
        foreach (['byConsumer', 'states', 'readsWhatIsDelivered'] as $property) {
            $this->previousInterests[$property] = new ReflectionProperty(SourceInterestRegistry::class, $property)->getValue();
        }
        foreach (['standings', 'lapsedUserIds', 'epoch'] as $property) {
            $this->previousStanding[$property] = new ReflectionProperty(AccountStandingResolver::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactAddHilos::class);

        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new ContactAddChangeForwarder());

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Member', 0)");

        $primary = Database::getConnectionConfig(0);
        Database::configure(
            1,
            $primary->host,
            $primary->user,
            $primary->password,
            ChangeLogDatabase::configuredName(),
            $primary->port,
            $primary->charset,
        );
        $this->dropJournalTables();
        Database::sqlRun(str_replace(
            JournalTriggerRenderer::DATABASE_TOKEN,
            ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()),
            (string)file_get_contents(dirname(__DIR__, 3) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));

        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactAddDbContext();
        Hilos::$db->configure();
        Hilos::$rt = new ContactAddRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$setting = new SettingsAccessor(ContactAddSettingsCatalog::class);

        $schemas = LiveSchemaReader::read(0);
        $pii = PiiRegistry::collect();
        $columnTypes = JournalTriggerColumnTypes::read(0);
        $journalDb = ChangeLogDatabase::configuredName();
        foreach ([EntityContactBlock::_table => EntityContactBlock::class, EntityContact::_table => EntityContact::class] as $table => $entityClass) {
            $policy = JournalColumnPolicy::forTable($entityClass, $schemas[$table], $pii);
            foreach (JournalTriggerRenderer::render($schemas[$table], $policy, $columnTypes, 1) as $trigger) {
                Database::sqlRun($trigger->sql($journalDb));
            }
        }

        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER_AGENT_ID);
        $this->browser = new ContactAddBrowser(
            identities: [
                self::ADMIN_ACCEPT => 7,
                self::GUEST_ACCEPT => null,
                self::MEMBER_ACCEPT => 5,
            ],
            adminUserIds: [7],
        );
        ContactAddHilos::initBrowser($this->browser);

        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactAddWorker($this->owner);
        $this->gatekeeper = ContactAddWorker::pageRouter(new ContactAddGatekeeperAgent());
        $this->switchAdminViewMode(false);

        foreach ([HilosPageConstants::HILOS_CONTACTS, HilosPageConstants::HILOS_PUBLIC_CONTACTS] as $page) {
            foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts, HilosDbContext::settings] as $key) {
                SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page($page));
                SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
            }
        }

        $this->blockId = ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            static fn (): int => (int)Hilos::$db->contactBlocks->actions->create('General', 'Direct lines.')->id,
        );
        $this->browser->flushToSignalRouter();
        $this->drain();
    }

    protected function tearDown(): void
    {
        try {
            Database::handlerEnd();
            Database::setJournalReceiptId(null);
            foreach (array_reverse(self::TABLES) as $table) {
                $this->stub($table, true);
            }
            $this->dropJournalTables();
        } finally {
            TruthSourceRegistry::unregisterAgent($this->owner->getId());
            RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER_AGENT_ID);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->owner->getId()));
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousInterests as $property => $value) {
                new ReflectionProperty(SourceInterestRegistry::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            $this->previousApp::initBrowser($this->previousBrowser);
            if ($this->previousBrowser === null) {
                Hilos::resetBrowser();
            }
            parent::tearDown();
        }
    }

    public function testHandoverCreatesContactWithJournalReceiptDbSyncAndLiveDeliveryToAdminAndPublicPages(): void
    {
        $this->subscribePage(HilosPageConstants::HILOS_CONTACTS, self::ADMIN_ACCEPT);
        $this->subscribePage(HilosPageConstants::HILOS_PUBLIC_CONTACTS, self::GUEST_ACCEPT);

        $ask = $this->forward([
            'blockId' => $this->blockId,
            'type' => ContactType::EMAIL->value,
            'label' => '  Support  ',
            'value' => '  support@example.com  ',
        ], 'req-add-1');
        self::assertSame([], $this->rows());
        self::assertInstanceOf(ContactsContactAddSignalData::class, $ask->data->data);
        self::assertSame('Contact added.', $ask->data->data->successMessage);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame($receiptId, $done->data->receiptId);

        self::assertSame([[
            'id' => '1',
            'block_id' => (string)$this->blockId,
            'type' => 'email',
            'label' => 'Support',
            'value' => 'support@example.com',
            'position' => '1',
            'visible' => '1',
        ]], $this->rows());

        $created = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncCreatedSignalData
                && $frame->data->collectionKey === HilosDbContext::contacts,
        ));
        self::assertCount(1, $created);
        self::assertSame(self::ADMIN_ACCEPT, $created[0]->data->origin);
        self::assertSame('req-add-1', $created[0]->data->originRequestId);
        self::assertSame($receiptId, $created[0]->data->receiptId);
        self::assertSame($this->owner->getId(), $created[0]->data->writerAgentId);
        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, true, 'req-add-1');
        self::assertSame('Contact added.', $ackFrames[0]->data->data->message);

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql(
            "SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt WHERE id = ?",
            [$receiptId],
        )->rows();
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACT_ADD,
            'open_handovers' => '0',
        ]], $receipts);
        $entries = Database::sql(
            "SELECT receipt_id FROM {$database}.hilos_change_log WHERE receipt_id = ?",
            [$receiptId],
        )->rows();
        self::assertSame([['receipt_id' => (string)$receiptId]], $entries);

        // Live fan-out delivers the created visible contact to both `/hilos/contacts` and `/contacts`.
        self::assertSame([], $this->browser->flushToSignalRouter());
        $byTarget = [];
        foreach ($this->drain() as $frame) {
            if ($frame->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
            $byTarget[$frame->data->targetAcceptKey][] = $frame->data->data;
        }

        self::assertCount(1, $byTarget[self::ADMIN_ACCEPT]);
        self::assertSame(HilosPageConstants::HILOS_CONTACTS, $byTarget[self::ADMIN_ACCEPT][0]->pageKey);
        $adminSlot = $byTarget[self::ADMIN_ACCEPT][0]
            ->payload->lists[HilosAdminContactsBrowserList::LIST][PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts];
        self::assertSame('support@example.com', $adminSlot['value']);
        self::assertSame('Support', $adminSlot['label']);
        self::assertTrue($adminSlot['visible']);
        self::assertSame('bi-envelope', $adminSlot[HilosAdminContactsBrowserList::FIELD_ICON]);
        self::assertSame('mailto:support@example.com', $adminSlot[HilosAdminContactsBrowserList::FIELD_HREF]);
        self::assertSame('Email', $adminSlot[HilosAdminContactsBrowserList::FIELD_TYPE_LABEL]);

        self::assertCount(1, $byTarget[self::GUEST_ACCEPT]);
        self::assertSame(HilosPageConstants::HILOS_PUBLIC_CONTACTS, $byTarget[self::GUEST_ACCEPT][0]->pageKey);
        $publicSlot = $byTarget[self::GUEST_ACCEPT][0]
            ->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items][0][PagePayload::slots][HilosDbContext::contacts];
        self::assertSame('support@example.com', $publicSlot['value']);
        self::assertSame('Support', $publicSlot['label']);
        self::assertSame('bi-envelope', $publicSlot[HilosPublicContactsBrowserList::FIELD_ICON]);
        self::assertSame('mailto:support@example.com', $publicSlot[HilosPublicContactsBrowserList::FIELD_HREF]);
    }

    public function testAllSixTypesNormalizeValuesAndLabelsAndAppendPositionPerBlock(): void
    {
        $secondBlockId = ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            static fn (): int => (int)Hilos::$db->contactBlocks->actions->create('Community', null)->id,
        );
        $this->browser->flushToSignalRouter();
        $this->drain();

        $cases = [
            [
                'blockId' => $this->blockId,
                'type' => 'email',
                'label' => '  Desk  ',
                'value' => '  team@example.com  ',
                'expectedLabel' => 'Desk',
                'expectedValue' => 'team@example.com',
                'expectedPos' => '1',
            ],
            [
                'blockId' => $this->blockId,
                'type' => 'phone',
                'label' => '',
                'value' => '  +1 (555) 123-4567  ',
                'expectedLabel' => null,
                'expectedValue' => '+1 (555) 123-4567',
                'expectedPos' => '2',
            ],
            [
                'blockId' => $this->blockId,
                'type' => 'website',
                'label' => null,
                'value' => '  HTTPS://Example.com/docs  ',
                'expectedLabel' => null,
                'expectedValue' => 'https://Example.com/docs',
                'expectedPos' => '3',
            ],
            [
                'blockId' => $this->blockId,
                'type' => 'telegram',
                'label' => '   ',
                'value' => 'https://t.me/hilos_team/',
                'expectedLabel' => null,
                'expectedValue' => '@hilos_team',
                'expectedPos' => '4',
            ],
            [
                'blockId' => $secondBlockId,
                'type' => 'linkedin',
                'label' => 'Company',
                'value' => 'https://www.linkedin.com/Company/hilos-inc/',
                'expectedLabel' => 'Company',
                'expectedValue' => 'company/hilos-inc',
                'expectedPos' => '1',
            ],
            [
                'blockId' => $secondBlockId,
                'type' => 'github',
                'label' => null,
                'value' => 'https://github.com/hilos-dev/hilos/',
                'expectedLabel' => null,
                'expectedValue' => 'hilos-dev/hilos',
                'expectedPos' => '2',
            ],
        ];

        foreach ($cases as $index => $case) {
            $this->submit(
                [
                    'blockId' => $case['blockId'],
                    'type' => $case['type'],
                    'label' => $case['label'],
                    'value' => $case['value'],
                ],
                'type-' . $index,
            );
        }

        $rows = $this->rows();
        self::assertCount(6, $rows);
        foreach ($cases as $index => $case) {
            self::assertSame((string)$case['blockId'], $rows[$index]['block_id']);
            self::assertSame($case['type'], $rows[$index]['type']);
            self::assertSame($case['expectedLabel'], $rows[$index]['label']);
            self::assertSame($case['expectedValue'], $rows[$index]['value']);
            self::assertSame($case['expectedPos'], $rows[$index]['position']);
            self::assertSame('1', $rows[$index]['visible']);
        }
    }

    /** @return iterable<string, array{int, string, ?string, string, string}> Honest user input mistakes */
    public static function invalidContactInputs(): iterable
    {
        yield 'invalid email' => [0, 'email', 'Support', 'not-an-email', 'Enter a valid email address.'];
        yield 'invalid phone' => [0, 'phone', null, '12345', 'Enter a valid phone number with 8 to 15 digits.'];
        yield 'non-https website' => [0, 'website', null, 'http://example.com', 'Enter a valid https:// website address.'];
        yield 'short telegram handle' => [0, 'telegram', null, 'abc', 'Enter a valid Telegram username or https://t.me/<username> link.'];
        yield 'unknown linkedin section' => [
            0,
            'linkedin',
            null,
            'feed/update',
            'Enter a valid LinkedIn path (in/, company/, or school/) or https://www.linkedin.com link.',
        ];
        yield 'invalid github handle' => [0, 'github', null, 'my--org', 'Enter a valid GitHub owner, owner/repo, or https://github.com link.'];
        yield 'unknown contact type' => [0, 'skype', null, 'live:team', 'Unknown contact type.'];
        yield 'missing block' => [9999, 'email', null, 'support@example.com', 'Contact block does not exist.'];
        yield 'zero block id' => [-1, 'email', null, 'support@example.com', 'Contact block does not exist.'];
        yield 'too long label' => [0, 'email', str_repeat('a', 256), 'support@example.com', 'Contact label must be at most 255 characters.'];
    }

    #[DataProvider('invalidContactInputs')]
    public function testValidationRefusalReturnsPersonFacingReasonWithoutDiagnosticsOrWrite(
        int $blockOverride,
        string $type,
        ?string $label,
        string $value,
        string $expectedReason,
    ): void {
        $blockId = $blockOverride === 0 ? $this->blockId : ($blockOverride === -1 ? 0 : $blockOverride);
        $ask = $this->forward([
            'blockId' => $blockId,
            'type' => $type,
            'label' => $label,
            'value' => $value,
        ], 'req-invalid');

        $this->worker->deliver($ask);
        $done = $this->doneFrame($this->drain());
        self::assertSame($expectedReason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);

        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, false, 'req-invalid');
        self::assertSame($expectedReason, $ackFrames[0]->data->data->reason);
        self::assertNull($ackFrames[0]->data->data->errorType);
        self::assertNull($ackFrames[0]->data->data->errorDetail);
        self::assertSame([], $this->rows());
    }

    /** @return iterable<string, array{bool, bool}> Database/ownership failures and whether actor stays admin */
    public static function infrastructureFailures(): iterable
    {
        yield 'database failure for admin' => [true, true];
        yield 'ownership failure for admin' => [false, true];
        yield 'database failure after admin rights revoked' => [true, false];
    }

    #[DataProvider('infrastructureFailures')]
    public function testInfrastructureFailureIncludesDiagnosticsOnlyForProvenAdmin(
        bool $databaseFailure,
        bool $staysAdmin,
    ): void {
        $ask = $this->forward([
            'blockId' => $this->blockId,
            'type' => ContactType::EMAIL->value,
            'label' => 'Support',
            'value' => 'support@example.com',
        ], 'req-infra');

        if ($databaseFailure) {
            $this->stub(EntityContact::_table, true);
        } else {
            TruthSourceRegistry::unregisterAgent($this->owner->getId());
        }

        $this->worker->deliver($ask);
        $done = $this->doneFrame($this->drain());
        self::assertNotNull($done->data->data->error);
        self::assertNotNull($done->data->data->errorType);
        self::assertNotNull($done->data->data->errorDetail);

        if (!$staysAdmin) {
            $this->browser->adminUserIds = [];
        }

        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, false, 'req-infra');
        if ($staysAdmin) {
            self::assertSame($done->data->data->errorType, $ackFrames[0]->data->data->errorType);
            self::assertSame($done->data->data->errorDetail, $ackFrames[0]->data->data->errorDetail);
        } else {
            self::assertNull($ackFrames[0]->data->data->errorType);
            self::assertNull($ackFrames[0]->data->data->errorDetail);
        }

        if ($databaseFailure) {
            $this->stub(EntityContact::_table, false);
        }
        self::assertSame([], $this->rows());
    }

    public function testGuestMemberAndViewModeViewerAreRefusedBeforeReachingContactsLibrary(): void
    {
        $payload = [
            'blockId' => $this->blockId,
            'type' => ContactType::EMAIL->value,
            'label' => 'Support',
            'value' => 'support@example.com',
        ];

        $this->switchAdminViewMode(false);
        $this->dispatch($payload, 'req-guest', self::GUEST_ACCEPT);
        $guestFrames = $this->drain();
        $this->assertAck($guestFrames, false, 'req-guest');
        self::assertSame('unauthorized', $guestFrames[0]->data->data->errorCode);

        $this->dispatch($payload, 'req-member', self::MEMBER_ACCEPT);
        $memberFrames = $this->drain();
        $this->assertAck($memberFrames, false, 'req-member');
        self::assertSame('forbidden', $memberFrames[0]->data->data->errorCode);

        $this->switchAdminViewMode(true);
        foreach ([self::GUEST_ACCEPT, self::MEMBER_ACCEPT] as $viewerKey) {
            $this->dispatch($payload, 'req-viewer', $viewerKey);
            $viewerFrames = $this->drain();
            $this->assertAck($viewerFrames, false, 'req-viewer');
            self::assertSame('view_mode', $viewerFrames[0]->data->data->errorCode);
        }

        self::assertSame([], $this->rows());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACT_ADD, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_ADD, ContactAddHilos::getActionAgentRoutes());
    }

    private function switchAdminViewMode(bool $enabled): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::RT_OWNER_AGENT_ID),
            static fn () => Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled),
        );
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalSource::RT, $signal->signalSource->getSource());
        }
    }

    private function subscribePage(string $pageKey, string $acceptKey): void
    {
        Hilos::$sr->subscribeToPage($pageKey, new WebSocketPageSubscribeSignalDTO($acceptKey, $pageKey));
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('contact-add-sub-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $page = $pageKey === HilosPageConstants::HILOS_CONTACTS
            ? new ContactAddAdminPage($agent)
            : new ContactAddPublicPage($agent);
        $page->onSubscribe($acceptKey, new PageRouteParams([]));
        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param ?string $requestId Correlation, or null for an untracked action
     * @param string $acceptKey Initiating connection
     */
    private function dispatch(array $payload, ?string $requestId = 'req-add', string $acceptKey = self::ADMIN_ACCEPT): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO($acceptKey, HilosSignalConstants::HILOS_CONTACT_ADD, $payload, $requestId),
                'websocket',
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Original correlation
     * @return SignalDTO Single internal ask; no early browser ack
     */
    private function forward(array $payload, string $requestId = 'req-add'): SignalDTO
    {
        $this->dispatch($payload, $requestId);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No success before the contacts library runs');
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_ADD, $frames[0]->signalName->getName());
        $frame = SignalDTO::fromArray($frames[0]->toArray());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);
        self::assertNull($destinations[0]->agentIndex);

        return $frame;
    }

    /**
     * @param array<string, mixed> $payload Valid browser body
     * @param string $requestId Original correlation
     */
    private function submit(array $payload, string $requestId): void
    {
        $this->worker->deliver($this->forward($payload, $requestId));
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $this->assertAck($this->drain(), true, $requestId);
    }

    /**
     * @param list<SignalDTO> $frames Writer output
     * @return SignalDTO Page-owned answer after all sync announcements
     */
    private function doneFrame(array $frames): SignalDTO
    {
        $answers = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->signalName->getName() === HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
        ));
        self::assertCount(1, $answers);
        self::assertSame($answers[0], $frames[array_key_last($frames)]);
        self::assertInstanceOf(AgentSignalData::class, $answers[0]->data);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $answers[0]->data->data);
        foreach ($frames as $frame) {
            self::assertNotSame(SignalConstants::ACTION_SUCCESS, $frame->signalName->getName());
        }

        return SignalDTO::fromArray($answers[0]->toArray());
    }

    /**
     * @param list<SignalDTO> $frames Gatekeeper output
     * @param bool $success Expected outcome
     * @param string $requestId Original correlation
     */
    private function assertAck(array $frames, bool $success, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACT_ADD, $frames[0]->data->data->action);
    }

    /** @return list<array<string, ?string>> Committed contact rows */
    private function rows(): array
    {
        return Database::sql('SELECT id, block_id, type, label, value, position, visible FROM hilos_contact ORDER BY id')->rows();
    }

    /** @return list<SignalDTO> Business sync and replies, excluding receipt bookkeeping sync */
    private function drain(): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->data instanceof DbSyncSignalDataInterface && $frame->data->collectionKey === HilosDbContext::changeLogReceipts) {
                continue;
            }
            $frames[] = $frame;
        }

        return $frames;
    }

    private function stub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 3) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }

    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

final class ContactAddSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

abstract class ContactAddHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactAddSettingsCatalog::class;

    public const array AGENTS = [
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactAddGatekeeperAgent::class],
        ContactsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => ContactsLibraryAgent::class,
            AgentRegistryKey::DAEMON => ContactsLibraryAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
        SettingsLibraryAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => SettingsLibraryAgent::class,
            AgentRegistryKey::DAEMON => SettingsLibraryAgentDaemon::class,
        ],
    ];

    public const array PAGES = [
        HilosPageConstants::HILOS_CONTACTS => ContactAddAdminPage::class,
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => ContactAddPublicPage::class,
    ];

    public const array BROWSER_LISTS = [
        HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::class,
        HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::class,
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
    ];

    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_CONTACTS => [
            HilosContactBlocksBrowserList::LIST => HilosContactBlocksBrowserList::BINDING,
            HilosAdminContactsBrowserList::LIST => HilosAdminContactsBrowserList::BINDING,
        ],
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
    ];
}

final class ContactAddDbContext extends HilosDbContext
{
}

final class ContactAddRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class ContactAddAdminPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactAddPublicPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactAddGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactAddBrowser extends BrowserContext
{
    /**
     * @param array<string, ?int> $identities Map of acceptKey to authenticated user id, or null for guests
     * @param list<int> $adminUserIds User ids recognized as administrators
     */
    public function __construct(
        private readonly array $identities,
        public array $adminUserIds,
    ) {
        parent::__construct();
    }

    public function isAdmin(int $userId): bool
    {
        return in_array($userId, $this->adminUserIds, true);
    }

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved($this->identities[$acceptKey] ?? null);
    }
}

final class ContactAddChangeForwarder implements SourceChangeSubscriberInterface
{
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

final class ContactAddWorker extends WorkerManager
{
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_CONTACT_ADD
            ? HilosAgentType::HILOS_CONTACTS_LIBRARY
            : HilosAgentType::HILOS_INDEX;
        $dispatch = Closure::bind(static function (self $worker, string $agentId, SignalDTO $frame): void {
            $worker->handleAgentMessage(new DaemonAgentMessageDTO($agentId, $frame));
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $dispatch($this, $agentId, $frame));
    }

    public static function pageRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ContactAddHilos::class),
            new ActionRouteConfig(ContactAddHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactAddHilos::getPageSignalRoutes()),
        );
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new ContactAddRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactAddAgentManager();
        $agent = new ContactAddGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactAddAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactAddRouter extends SignalRouter
{
    protected function hilosClass(): string
    {
        return ContactAddHilos::class;
    }
}
