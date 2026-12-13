<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Pages\Contacts;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsContactDeleteSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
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
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsContactDeleteActionDTO;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/**
 * End-to-end contact deletion: page → worker → ContactsLibraryAgent → MySQL + journal trigger → page.
 *
 * Runs with real commits so DB sync, journal receipts, and ownership/access gates behave as in production.
 */
final class ContactsContactDeleteIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ACCEPT = 'contacts-delete-admin';
    private const string RT_OWNER = 'contacts-delete-rt-owner';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousApp;
    /** @var array<string, mixed> */
    private array $previousBus = [];
    /** @var array<string, mixed> */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsContactDeleteWorker $worker;
    private PageSignalRouter $gatekeeper;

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
        foreach (['standings', 'lapsedUserIds', 'epoch'] as $property) {
            $this->previousStanding[$property] = new ReflectionProperty(AccountStandingResolver::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsContactDeleteHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$setting = null;

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }

        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Visitor', 0)");
        Database::sqlRun(
            "INSERT INTO hilos_contact_block (id, title, description, position) VALUES "
            . "(1, 'General', 'Main desk', 1), (2, 'Project', NULL, 2)",
        );
        Database::sqlRun(
            'INSERT INTO hilos_contact (id, block_id, type, label, value, position, visible) VALUES '
            . '(1, 1, ?, ?, ?, 1, 1), (2, 1, ?, ?, ?, 2, 1), (3, 1, ?, ?, ?, 3, 0), (4, 2, ?, NULL, ?, 1, 1)',
            [
                ContactType::EMAIL->value, 'Support', 'support@example.com',
                ContactType::PHONE->value, 'Desk', '+15551234567',
                ContactType::TELEGRAM->value, 'Private', '@hilos_private',
                ContactType::GITHUB->value, 'hilos-dev/hilos',
            ],
        );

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
            (string) file_get_contents(dirname(__DIR__, 4) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));

        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsContactDeleteDbContext();
        Hilos::$db->configure();
        $schema = LiveSchemaReader::read(0)[EntityContact::_table];
        foreach (
            JournalTriggerRenderer::render(
                $schema,
                JournalColumnPolicy::forTable(EntityContact::class, $schema, PiiRegistry::collect()),
                JournalTriggerColumnTypes::read(0),
                1,
            ) as $trigger
        ) {
            Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
        }

        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER);
        Hilos::$rt = new ContactsContactDeleteRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        ContactsContactDeleteHilos::initBrowser(new IdentityTestBrowser(7, true));

        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsContactDeleteWorker($this->owner);
        $this->gatekeeper = ContactsContactDeleteWorker::pageRouter(new ContactsContactDeleteGatekeeperAgent());
        $this->switchAdminViewMode(false);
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
            RtTruthSourceRegistry::unregisterAgent(self::RT_OWNER);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->owner->getId()));
            foreach ($this->previousBus as $property => $value) {
                new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
            }
            foreach ($this->previousStanding as $property => $value) {
                new ReflectionProperty(AccountStandingResolver::class, $property)->setValue(null, $value);
            }
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            Hilos::$browser = $this->previousBrowser;
            parent::tearDown();
        }
    }

    public function testCommittedDeleteJournalsWebReceiptPreservesSiblingPositionsAndAcknowledges(): void
    {
        $before = $this->rows();
        $ask = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], 'contact-req-1');
        self::assertSame($before, $this->rows());
        self::assertInstanceOf(ContactsContactDeleteSignalData::class, $ask->data->data);
        self::assertSame(1, $ask->data->data->id);
        self::assertSame('Contact deleted.', $ask->data->data->successMessage);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame($receiptId, $done->data->receiptId);

        $remaining = $this->rows();
        self::assertSame(array_slice($before, 1), $remaining);
        self::assertSame(['2', '3', '1'], array_column($remaining, 'position'));
        self::assertArrayNotHasKey(1, Hilos::$db->contacts);

        $deleted = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncDeletedSignalData,
        ));
        self::assertCount(1, $deleted);
        self::assertSame(HilosDbContext::contacts, $deleted[0]->data->collectionKey);
        self::assertSame('1', $deleted[0]->data->idString);
        self::assertSame('support@example.com', $deleted[0]->data->row['value']);
        self::assertSame(self::ACCEPT, $deleted[0]->data->origin);
        self::assertSame('contact-req-1', $deleted[0]->data->originRequestId);
        self::assertSame($receiptId, $deleted[0]->data->receiptId);
        self::assertSame($this->owner->getId(), $deleted[0]->data->writerAgentId);

        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'contact-req-1');
        self::assertSame('Contact deleted.', $acks[0]->data->data->message);

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql("SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt")->rows();
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
            'open_handovers' => '0',
        ]], $receipts);
        $entries = Database::sql("SELECT receipt_id FROM {$database}.hilos_change_log")->rows();
        self::assertSame([['receipt_id' => (string) $receiptId]], $entries);
    }

    public function testMissingAndRepeatedContactDeletesAreRefusedWithoutMutation(): void
    {
        $before = $this->rows();
        $ask = $this->forward([HilosContactsContactDeleteActionDTO::id => 999999], 'missing-req');
        $this->worker->deliver($ask);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No DB sync announcement on domain refusal');
        $done = $this->doneFrame($frames);
        self::assertSame('This contact no longer exists.', $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, false, 'missing-req');
        self::assertSame('This contact no longer exists.', $acks[0]->data->data->reason);
        self::assertNull($acks[0]->data->data->errorType);
        self::assertNull($acks[0]->data->data->errorDetail);
        self::assertSame($before, $this->rows());

        // Delete contact 1 once, then repeat for the same id.
        $firstAsk = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], 'first-delete');
        $this->worker->deliver($firstAsk);
        $firstDone = $this->doneFrame($this->drain());
        $this->worker->deliver($firstDone);
        $this->assertAck($this->drain(), true, 'first-delete');

        $afterFirst = $this->rows();
        $repeatAsk = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], 'repeat-delete');
        $this->worker->deliver($repeatAsk);
        $repeatFrames = $this->drain();
        self::assertCount(1, $repeatFrames);
        $repeatDone = $this->doneFrame($repeatFrames);
        self::assertSame('This contact no longer exists.', $repeatDone->data->data->error);
        $this->worker->deliver($repeatDone);
        $repeatAcks = $this->drain();
        $this->assertAck($repeatAcks, false, 'repeat-delete');
        self::assertSame('This contact no longer exists.', $repeatAcks[0]->data->data->reason);
        self::assertSame($afterFirst, $this->rows());
    }

    public function testGuestNonAdminAndAdminViewModeViewerAreRefusedBeforeForwarding(): void
    {
        $before = $this->rows();

        $this->switchAdminViewMode(false);
        foreach ([[null, 'unauthorized'], [5, 'forbidden']] as [$userId, $expectedCode]) {
            ContactsContactDeleteHilos::initBrowser(new IdentityTestBrowser($userId, false));
            $this->dispatch([HilosContactsContactDeleteActionDTO::id => 1], 'gate-off');
            $frames = $this->drain();
            $this->assertAck($frames, false, 'gate-off');
            self::assertSame($expectedCode, $frames[0]->data->data->errorCode);
            self::assertNull($frames[0]->data->data->errorType);
            self::assertNull($frames[0]->data->data->errorDetail);
        }

        $this->switchAdminViewMode(true);
        foreach ([null, 5] as $userId) {
            ContactsContactDeleteHilos::initBrowser(new IdentityTestBrowser($userId, false));
            $this->dispatch([HilosContactsContactDeleteActionDTO::id => 1], 'gate-view-mode');
            $frames = $this->drain();
            $this->assertAck($frames, false, 'gate-view-mode');
            self::assertSame('view_mode', $frames[0]->data->data->errorCode);
            self::assertNull($frames[0]->data->data->errorType);
            self::assertNull($frames[0]->data->data->errorDetail);
        }

        self::assertSame($before, $this->rows());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_CONTACT_DELETE, ContactsContactDeleteHilos::getActionAgentRoutes());
    }

    public function testUntrackedCallsDoNotDeferAndReturnActionErrorWithoutDiagnosticsOnRefusal(): void
    {
        $this->dispatch([HilosContactsContactDeleteActionDTO::id => 2], null);
        $forwarded = $this->drain();
        self::assertCount(1, $forwarded);
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_DELETE, $forwarded[0]->signalName->getName());
        $this->worker->deliver(SignalDTO::fromArray($forwarded[0]->toArray()));
        $done = $this->doneFrame($this->drain());
        self::assertNull($done->data->data->requestId);
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        self::assertSame([], $this->drain(), 'Untracked success stays silent on the wire');
        self::assertArrayNotHasKey(2, Hilos::$db->contacts);

        $this->dispatch([HilosContactsContactDeleteActionDTO::id => 999999], null);
        $missingForward = $this->drain();
        self::assertCount(1, $missingForward);
        $this->worker->deliver(SignalDTO::fromArray($missingForward[0]->toArray()));
        $missingDone = $this->doneFrame($this->drain());
        $this->worker->deliver($missingDone);
        $missingAcks = $this->drain();
        $this->assertAck($missingAcks, false, null);
        self::assertSame('This contact no longer exists.', $missingAcks[0]->data->data->reason);
        self::assertNull($missingAcks[0]->data->data->errorType);
        self::assertNull($missingAcks[0]->data->data->errorDetail);

        // Untracked internal failure must not leak diagnostics.
        Database::sqlRun(
            "CREATE TRIGGER refuse_test_contact_delete_untracked BEFORE DELETE ON hilos_contact "
            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Private contact failure'",
        );
        try {
            $this->dispatch([HilosContactsContactDeleteActionDTO::id => 1], null);
            $failForward = $this->drain();
            self::assertCount(1, $failForward);
            $this->worker->deliver(SignalDTO::fromArray($failForward[0]->toArray()));
            $failDone = $this->doneFrame($this->drain());
            self::assertNotNull($failDone->data->data->errorType);
            self::assertNotNull($failDone->data->data->errorDetail);
            $this->worker->deliver($failDone);
            $failAcks = $this->drain();
            $this->assertAck($failAcks, false, null);
            self::assertNotSame('Private contact failure', $failAcks[0]->data->data->reason);
            self::assertNull($failAcks[0]->data->data->errorType);
            self::assertNull($failAcks[0]->data->data->errorDetail);
        } finally {
            Database::sqlRun('DROP TRIGGER IF EXISTS refuse_test_contact_delete_untracked');
        }
    }

    public function testInternalFailureDiagnosticsAreSentToAdminAndHiddenFromNonAdmin(): void
    {
        $before = $this->rows();
        Database::sqlRun(
            "CREATE TRIGGER refuse_test_contact_delete BEFORE DELETE ON hilos_contact "
            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Private contact storage failure'",
        );
        try {
            $adminAsk = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], 'diag-admin');
            $this->worker->deliver($adminAsk);
            $adminDone = $this->doneFrame($this->drain());
            self::assertNotNull($adminDone->data->data->error);
            self::assertNotNull($adminDone->data->data->errorType);
            self::assertNotNull($adminDone->data->data->errorDetail);
            self::assertNotSame($adminDone->data->data->errorDetail, $adminDone->data->data->error);

            $this->worker->deliver($adminDone);
            $adminAcks = $this->drain();
            $this->assertAck($adminAcks, false, 'diag-admin');
            self::assertSame($adminDone->data->data->errorType, $adminAcks[0]->data->data->errorType);
            self::assertSame($adminDone->data->data->errorDetail, $adminAcks[0]->data->data->errorDetail);

            // If rights drop before the writer answers, diagnostics are withheld.
            $demotedAsk = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], 'diag-demoted');
            $this->worker->deliver($demotedAsk);
            $demotedDone = $this->doneFrame($this->drain());
            ContactsContactDeleteHilos::initBrowser(new IdentityTestBrowser(5, false));
            $this->worker->deliver($demotedDone);
            $demotedAcks = $this->drain();
            $this->assertAck($demotedAcks, false, 'diag-demoted');
            self::assertSame($demotedDone->data->data->error, $demotedAcks[0]->data->data->reason);
            self::assertNull($demotedAcks[0]->data->data->errorType);
            self::assertNull($demotedAcks[0]->data->data->errorDetail);
        } finally {
            Database::sqlRun('DROP TRIGGER IF EXISTS refuse_test_contact_delete');
        }

        self::assertSame($before, $this->rows());
    }

    public function testWireContractSampleMatchesEndToEndPipeline(): void
    {
        $factory = new HilosPageFactory(new ContactsContactDeleteGatekeeperAgent(), ContactsContactDeleteHilos::class);

        WireContract::read('action/hilos_contacts_contact_delete.json')->prove([
            'request' => static function (WireContractCase $case) use ($factory): void {
                MaintenanceActionWireProof::request(
                    $case,
                    $factory,
                    self::ACCEPT,
                    HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                    HilosContactsContactDeleteActionDTO::class,
                    [HilosContactsContactDeleteActionDTO::id => 1],
                );
            },
            'reply' => function (WireContractCase $case): void {
                $ask = $this->forward([HilosContactsContactDeleteActionDTO::id => 1], MaintenanceActionWireProof::REQUEST_ID);
                $this->worker->deliver($ask);
                $done = $this->doneFrame($this->drain());
                $this->worker->deliver($done);
                $acks = $this->drain();
                self::assertCount(1, $acks);
                $case->assertSent(WireContractServer::frame($acks[0]));
            },
            'refused' => function (WireContractCase $case): void {
                $ask = $this->forward([HilosContactsContactDeleteActionDTO::id => 999999], MaintenanceActionWireProof::REQUEST_ID);
                $this->worker->deliver($ask);
                $done = $this->doneFrame($this->drain());
                $this->worker->deliver($done);
                $acks = $this->drain();
                self::assertCount(1, $acks);
                $case->assertSent(WireContractServer::frame($acks[0]));
            },
        ]);
    }

    private function switchAdminViewMode(bool $enabled): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::RT_OWNER),
            static fn () => Hilos::$rt?->hilosAdminViewModeRuntime?->actions->set($enabled),
        );
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalSource::RT, $signal->signalSource->getSource());
        }
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param ?string $requestId Correlation id, or null for an untracked call
     */
    private function dispatch(array $payload, ?string $requestId = 'contact-req'): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(
                    self::ACCEPT,
                    HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE,
                    $payload,
                    $requestId,
                ),
                'websocket',
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Correlation id
     * @return SignalDTO Single internal ask routed to the contacts library
     */
    private function forward(array $payload, string $requestId = 'contact-req'): SignalDTO
    {
        $this->dispatch($payload, $requestId);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No early browser ack before the contacts library runs');
        self::assertSame(HilosSignalConstants::CONTACTS_CONTACT_DELETE, $frames[0]->signalName->getName());
        $frame = SignalDTO::fromArray($frames[0]->toArray());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);
        self::assertNull($destinations[0]->agentIndex);

        return $frame;
    }

    /**
     * @param list<SignalDTO> $frames Writer output
     * @return SignalDTO Page-owned answer after any sync announcements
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
     * @param ?string $requestId Expected correlation id
     */
    private function assertAck(array $frames, bool $success, ?string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE, $frames[0]->data->data->action);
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
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        $path = dirname(__DIR__, 4) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
        Database::sqlRun((string) file_get_contents($path));
    }

    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

abstract class ContactsContactDeleteHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsContactDeleteGatekeeperAgent::class],
    ];
    public const array PAGES = [ContactsContactDeletePage::PAGE => ContactsContactDeletePage::class];
    protected const array FEATURES = [HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
}

final class ContactsContactDeleteDbContext extends HilosDbContext
{
}

final class ContactsContactDeleteRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class ContactsContactDeletePage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsContactDeleteGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactsContactDeleteWorker extends WorkerManager
{
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_CONTACT_DELETE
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
            new HilosPageFactory($agent, ContactsContactDeleteHilos::class),
            new ActionRouteConfig(ContactsContactDeleteHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsContactDeleteHilos::getPageSignalRoutes()),
        );
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsContactDeleteRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsContactDeleteAgentManager();
        $agent = new ContactsContactDeleteGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsContactDeleteAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsContactDeleteRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return ContactsContactDeleteHilos::class;
    }
}
