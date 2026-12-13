<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\Pages\Contacts;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\DTO\ContactsBlockAddSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\OwnershipDeclaration;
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
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Integration\FrameworkIntegrationTestCase;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * Production `/hilos/contacts` page → worker → ContactsLibraryAgent → page handover,
 * including real Change Log triggers, web receipt, and raw SQL verification.
 * Uses the commit-capable lifecycle: rollback-scoped tests cannot release sync or prove commit.
 */
final class HilosContactsBlockAddIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ACCEPT = 'contacts-block-admin';

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    private string $previousApp;
    /** @var array<string, mixed> Source bus restored after the isolated fixture */
    private array $previousBus = [];
    /** @var array<string, mixed> Account-standing memory of the previous context */
    private array $previousStanding = [];
    private ContactsLibraryAgent $owner;
    private ContactsBlockAddWorker $worker;
    private PageSignalRouter $gatekeeper;

    /** Builds only existing table stubs and real journal triggers for the contact blocks table. */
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
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsBlockAddHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$rt = null;
        Hilos::$setting = null;
        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Visitor', 0)");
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
            file_get_contents(dirname(__DIR__, 4) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsBlockAddDbContext();
        Hilos::$db->configure();
        $schema = LiveSchemaReader::read(0)[EntityContactBlock::_table];
        foreach (JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(EntityContactBlock::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read(0),
            1,
        ) as $trigger) {
            Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
        }
        ContactsBlockAddHilos::initBrowser(new ContactsBlockAddBrowser(7, true, false));
        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsBlockAddWorker($this->owner);
        $this->gatekeeper = ContactsBlockAddWorker::pageRouter(new ContactsBlockAddGatekeeperAgent());
        $this->drain();
    }

    /** Releases storage, source interests and process-global fixture state. */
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

    public function testCommittedBlockAddAppendsLastWithWebReceiptOriginAndDeferredSuccess(): void
    {
        $ask = $this->forward(['title' => '  Support  ', 'description' => '  Direct lines for the team.  '], 'req-1');
        self::assertSame([], $this->rows());
        self::assertInstanceOf(ContactsBlockAddSignalData::class, $ask->data->data);
        self::assertSame('  Support  ', $ask->data->data->title);
        self::assertSame('  Direct lines for the team.  ', $ask->data->data->description);
        self::assertSame('Contact block added.', $ask->data->data->successMessage);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame($receiptId, $done->data->receiptId);
        self::assertSame(
            [['id' => '1', 'title' => 'Support', 'description' => 'Direct lines for the team.', 'position' => '1']],
            $this->rows(),
        );

        $created = array_values(array_filter(
            $frames,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncCreatedSignalData,
        ));
        self::assertCount(1, $created);
        self::assertSame(self::ACCEPT, $created[0]->data->origin);
        self::assertSame('req-1', $created[0]->data->originRequestId);
        self::assertSame($receiptId, $created[0]->data->receiptId);
        self::assertSame($this->owner->getId(), $created[0]->data->writerAgentId);
        self::assertNull(ExecutionContext::currentAcceptKey());
        self::assertNull(ExecutionContext::currentRequestId());
        self::assertNull(JournalReceiptScope::currentId());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, true, 'req-1');
        self::assertSame('Contact block added.', $ackFrames[0]->data->data->message);

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql("SELECT actor_user_id, channel, action, open_handovers FROM {$database}.hilos_change_log_receipt")->rows();
        self::assertSame([[
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD,
            'open_handovers' => '0',
        ]], $receipts);
        $entries = Database::sql("SELECT receipt_id FROM {$database}.hilos_change_log")->rows();
        self::assertSame([['receipt_id' => (string)$receiptId]], $entries);

        // Adding a second block without description appends after max(position) + 1.
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->owner->getId()),
            static fn () => Hilos::$db->contactBlocks[1]->actions->setPosition(4),
        );
        $this->drain();

        $secondAsk = $this->forward(['title' => 'Project', 'description' => null], 'req-2');
        $this->worker->deliver($secondAsk);
        $secondDone = $this->doneFrame($this->drain());
        self::assertNull($secondDone->data->data->error);
        $this->worker->deliver($secondDone);
        $secondAck = $this->drain();
        $this->assertAck($secondAck, true, 'req-2');
        self::assertSame('Contact block added.', $secondAck[0]->data->data->message);

        self::assertSame([
            ['id' => '1', 'title' => 'Support', 'description' => 'Direct lines for the team.', 'position' => '4'],
            ['id' => '2', 'title' => 'Project', 'description' => null, 'position' => '5'],
        ], $this->rows());
    }

    /** @return iterable<string, array{string, ?string, string}> ORM validation refusals and exact server sentences */
    public static function invalidBlockInputs(): iterable
    {
        yield 'empty title' => ['', null, 'Block title cannot be empty.'];
        yield 'whitespace title' => ['   ', null, 'Block title cannot be empty.'];
        yield 'title over 255 characters' => [str_repeat('a', 256), null, 'Block title must be at most 255 characters.'];
        yield 'newline in title' => ["First line\nSecond line", null, 'Block title must be a single line without control characters.'];
        yield 'description over 500 characters' => [
            'Support',
            str_repeat('b', 501),
            'Block description must be at most 500 characters.',
        ];
    }

    /**
     * @param string $title Raw invalid title or valid title paired with invalid description
     * @param ?string $description Raw description or null
     * @param string $expectedReason Exact server refusal sentence
     */
    #[DataProvider('invalidBlockInputs')]
    public function testWriterValidationRefusesWithExactServerSentenceAndNoDiagnostics(
        string $title,
        ?string $description,
        string $expectedReason,
    ): void {
        $ask = $this->forward(['title' => $title, 'description' => $description]);
        self::assertSame($title, $ask->data->data->title);
        self::assertSame($description, $ask->data->data->description);
        $this->worker->deliver($ask);
        $done = $this->doneFrame($this->drain());
        self::assertSame($expectedReason, $done->data->data->error);
        self::assertNull($done->data->data->errorType);
        self::assertNull($done->data->data->errorDetail);
        $this->worker->deliver($done);
        $ackFrames = $this->drain();
        $this->assertAck($ackFrames, false, 'block-request');
        self::assertSame($expectedReason, $ackFrames[0]->data->data->reason);
        self::assertNull($ackFrames[0]->data->data->errorType);
        self::assertNull($ackFrames[0]->data->data->errorDetail);
        self::assertSame([], $this->rows());
    }

    /** @return iterable<string, array{bool, bool}> Infrastructure and ownership failures for admin and non-admin */
    public static function failedWrites(): iterable
    {
        yield 'database failure to admin' => [true, true];
        yield 'ownership failure to admin' => [false, true];
        yield 'database failure hidden from non-admin' => [true, false];
        yield 'ownership failure hidden from non-admin' => [false, false];
    }

    /**
     * @param bool $databaseFailure Whether to drop storage rather than unregister ownership
     * @param bool $adminAtAnswer Whether the connection still proves admin when the answer arrives
     */
    #[DataProvider('failedWrites')]
    public function testWriteFailureReturnsDiagnosticsToAdminAndHidesThemFromNonAdmin(
        bool $databaseFailure,
        bool $adminAtAnswer,
    ): void {
        $ask = $this->forward(['title' => 'Retained block', 'description' => 'Retained line']);
        if ($databaseFailure) {
            $this->stub(EntityContact::_table, true);
            $this->stub(EntityContactBlock::_table, true);
        } else {
            TruthSourceRegistry::unregisterAgent($this->owner->getId());
        }
        $this->worker->deliver($ask);
        $done = $this->doneFrame($this->drain());
        self::assertNotNull($done->data->data->error);
        self::assertNotNull($done->data->data->errorType);
        self::assertNotNull($done->data->data->errorDetail);

        if (!$adminAtAnswer) {
            ContactsBlockAddHilos::initBrowser(new ContactsBlockAddBrowser(5, false, false));
        }

        $this->worker->deliver($done);
        $frames = $this->drain();
        $this->assertAck($frames, false, 'block-request');
        if ($adminAtAnswer) {
            self::assertSame($done->data->data->errorType, $frames[0]->data->data->errorType);
            self::assertSame($done->data->data->errorDetail, $frames[0]->data->data->errorDetail);
        } else {
            self::assertNull($frames[0]->data->data->errorType);
            self::assertNull($frames[0]->data->data->errorDetail);
        }
        if ($databaseFailure) {
            $this->stub(EntityContactBlock::_table, false);
            $this->stub(EntityContact::_table, false);
        }
        self::assertSame([], $this->rows());
    }

    public function testAnswerTransportFailureDoesNotReportCommittedWriteAsRefusedOrRepeatCreate(): void
    {
        $ask = $this->forward(['title' => 'Committed once', 'description' => null]);
        $router = Hilos::$sr;
        self::assertInstanceOf(ContactsBlockAddRouter::class, $router);
        $router->rejectAnswer = true;
        try {
            ExecutionContext::run(
                new ExecutionFrame(agentId: $this->owner->getId()),
                fn () => $this->owner->onSignalAgent($ask->data, 'test', HilosSignalConstants::CONTACTS_BLOCK_ADD),
            );
            self::fail('Transport failure must leave the write handler.');
        } catch (RuntimeException $failure) {
            self::assertSame('Answer transport failed', $failure->getMessage());
        }
        self::assertSame(1, $router->answerAttempts);
        self::assertCount(1, $this->rows());
        foreach ($this->drain() as $frame) {
            self::assertInstanceOf(DbSyncCreatedSignalData::class, $frame->data);
        }
    }

    public function testViewerGuestAndNonAdminCannotForwardToContactsLibrary(): void
    {
        $cases = [
            ['userId' => null, 'viewer' => true, 'errorCode' => 'view_mode'],
            ['userId' => 5, 'viewer' => true, 'errorCode' => 'view_mode'],
            ['userId' => null, 'viewer' => false, 'errorCode' => 'unauthorized'],
            ['userId' => 5, 'viewer' => false, 'errorCode' => 'forbidden'],
        ];

        foreach ($cases as $case) {
            ContactsBlockAddHilos::initBrowser(new ContactsBlockAddBrowser($case['userId'], false, $case['viewer']));
            $this->dispatch(['title' => 'Support', 'description' => null]);
            $frames = $this->drain();
            $this->assertAck($frames, false, 'block-request');
            self::assertSame($case['errorCode'], $frames[0]->data->data->errorCode);
        }

        self::assertSame([], $this->rows());
        self::assertArrayNotHasKey(HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD, ContactsLibraryAgent::AGENT_ACTIONS);
        self::assertArrayNotHasKey(HilosSignalConstants::CONTACTS_BLOCK_ADD, ContactsBlockAddHilos::getActionAgentRoutes());
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param ?string $requestId Correlation, or null for an untracked action
     */
    private function dispatch(array $payload, ?string $requestId = 'block-request'): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO(self::ACCEPT, HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD, $payload, $requestId),
                'websocket',
            ),
        );
    }

    /**
     * @param array<string, mixed> $payload Browser body
     * @param string $requestId Original correlation
     * @return SignalDTO Single internal ask; no early browser ack
     */
    private function forward(array $payload, string $requestId = 'block-request'): SignalDTO
    {
        $this->dispatch($payload, $requestId);
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No success before the writer runs');
        self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_ADD, $frames[0]->signalName->getName());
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
     * @param bool $success Expected result
     * @param string $requestId Original correlation
     */
    private function assertAck(array $frames, bool $success, string $requestId): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD, $frames[0]->data->data->action);
    }

    /** @return list<array<string, ?string>> Independently read committed contact block rows */
    private function rows(): array
    {
        return Database::sql('SELECT id, title, description, position FROM hilos_contact_block ORDER BY id')->rows();
    }

    /** @return list<SignalDTO> Business sync and replies, excluding the receipt's own bookkeeping sync */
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

    /**
     * @param string $table Existing stub table
     * @param bool $down Whether to drop it
     */
    private function stub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun(file_get_contents(dirname(__DIR__, 4) . '/backend/Database/Migration/Stub/' . $name . '.sql'));
    }

    /** Drops only the isolated fixture's journal tables, after its source table and triggers. */
    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

final class ContactsBlockAddSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> */
    public static function getCatalog(): array
    {
        return ContactsSettingsCatalog::getCatalog();
    }
}

/** Real production declarations for the Contacts admin page and library writer. */
abstract class ContactsBlockAddHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsBlockAddGatekeeperAgent::class],
    ];
    public const array PAGES = [ContactsBlockAddPage::PAGE => ContactsBlockAddPage::class];
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactsBlockAddSettingsCatalog::class;
}

final class ContactsBlockAddDbContext extends HilosDbContext
{
}

/** No project forwarding implementation; the production base owns the action and DONE. */
final class ContactsBlockAddPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsBlockAddGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    /** No background fixture work. */
    public function onStop(): void
    {
    }
}

final class ContactsBlockAddBrowser extends IdentityTestBrowser
{
    public function __construct(
        ?int $userId,
        bool $admin,
        private readonly bool $viewer,
    ) {
        parent::__construct($userId, $admin);
    }

    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

/** Runs the production worker dispatch, hydration, origin scope and receipt join in this process. */
final class ContactsBlockAddWorker extends WorkerManager
{
    /** @param ContactsLibraryAgent $owner Real contacts library writer */
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    /** @param SignalDTO $frame Serialized ask or page-owned answer */
    public function deliver(SignalDTO $frame): void
    {
        $agentId = $frame->signalName->getName() === HilosSignalConstants::CONTACTS_BLOCK_ADD
            ? HilosAgentType::HILOS_CONTACTS_LIBRARY
            : HilosAgentType::HILOS_INDEX;
        $dispatch = Closure::bind(static function (self $worker, string $agentId, SignalDTO $frame): void {
            $worker->handleAgentMessage(new DaemonAgentMessageDTO($agentId, $frame));
        }, null, WorkerManager::class);
        ExecutionContext::run(new ExecutionFrame(agentId: $agentId), fn () => $dispatch($this, $agentId, $frame));
    }

    /**
     * @param AgentInterface $agent Page-serving agent
     * @return PageSignalRouter Normal topology-driven gatekeeper
     */
    public static function pageRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(
            new HilosPageFactory($agent, ContactsBlockAddHilos::class),
            new ActionRouteConfig(ContactsBlockAddHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsBlockAddHilos::getPageSignalRoutes()),
        );
    }

    /** @return SignalRouter Fixture router with production signal declarations */
    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsBlockAddRouter();
    }

    /** @return AgentManager Registry of the page's serving agent */
    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsBlockAddAgentManager();
        $agent = new ContactsBlockAddGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    /**
     * @param AgentInterface $agent Page-serving agent
     * @return PageSignalRouter Normal fixture page router
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsBlockAddAgentManager extends AgentManager
{
    /**
     * @param string $agentType Requested fixture type
     * @param ?string $agentIndex Unused singleton index
     * @return AgentInterface Real contacts owner
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsBlockAddRouter extends SignalRouter
{
    public bool $rejectAnswer = false;
    public int $answerAttempts = 0;

    /**
     * @param SignalSourceInterface $signalSource Original source
     * @param SignalTypeInterface $signalType Original type
     * @param SignalNameInterface $signalName Original name
     * @param SignalDataInterface $signalData Original payload
     */
    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        if ($this->rejectAnswer && $signalName->getName() === HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE) {
            $this->answerAttempts++;
            throw new RuntimeException('Answer transport failed');
        }
        parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
    }

    /** @return class-string<Hilos> Isolated production declarations */
    protected function hilosClass(): string
    {
        return ContactsBlockAddHilos::class;
    }
}
