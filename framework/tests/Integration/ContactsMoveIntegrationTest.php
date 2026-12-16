<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Contacts\ContactType;
use Hilos\Contacts\DTO\ContactsBlockMoveSignalData;
use Hilos\Contacts\DTO\ContactsContactMoveSignalData;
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
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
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
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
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
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockMoveActionDTO;
use Hilos\Pages\Contacts\DTO\HilosContactsContactMoveActionDTO;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/**
 * End-to-end ↑ / ↓ of contact blocks and contacts: page → worker → ContactsLibraryAgent → MySQL + journal → page.
 *
 * Runs with real commits so DB sync, journal receipts, guest list delivery and the handover behave as in
 * production. Lives at the root of the integration suite so the full run carries it.
 */
final class ContactsMoveIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = [
        'hilos_user',
        'hilos_user_merge',
        'hilos_account_deletion',
        EntitySetting::_table,
        EntityContactBlock::_table,
        EntityContact::_table,
    ];
    private const string ACCEPT = 'contacts-move-admin';
    private const string SECOND_ACCEPT = 'contacts-move-second-admin';
    private const string GUEST = 'contacts-move-guest';
    private const string RT_OWNER = 'contacts-move-rt-owner';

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
    /** @var array<string, mixed> */
    private array $previousInterests = [];
    private ContactsLibraryAgent $owner;
    private ContactsMoveWorker $worker;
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
        foreach (['byConsumer', 'states', 'readsWhatIsDelivered'] as $property) {
            $this->previousInterests[$property] = new ReflectionProperty(SourceInterestRegistry::class, $property)->getValue();
        }
        new ReflectionProperty(AccountStandingResolver::class, 'standings')->setValue(null, []);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsMoveHilos::class);
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new ContactsMoveGuestForwarder());
        Hilos::$setting = new SettingsAccessor(ContactsSettingsCatalog::class);

        foreach (array_reverse(self::TABLES) as $table) {
            $this->stub($table, true);
        }
        foreach (self::TABLES as $table) {
            $this->stub($table, false);
        }

        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Visitor', 0)");
        Database::sqlRun(
            "INSERT INTO hilos_contact_block (id, title, description, position) VALUES "
            . "(1, 'General', 'Main desk', 1), (2, 'Project', NULL, 2), (3, 'Social', NULL, 3)",
        );
        Database::sqlRun(
            'INSERT INTO hilos_contact (id, block_id, type, label, value, position, visible) VALUES '
            . '(1, 1, ?, ?, ?, 1, 1), (2, 1, ?, ?, ?, 2, 1), (3, 1, ?, ?, ?, 3, 0), '
            . '(4, 2, ?, NULL, ?, 1, 1), (5, 2, ?, NULL, ?, 2, 1), (6, 3, ?, NULL, ?, 1, 1)',
            [
                ContactType::EMAIL->value, 'Support', 'support@example.com',
                ContactType::PHONE->value, 'Desk', '+15551234567',
                ContactType::TELEGRAM->value, 'Private', '@hilos_private',
                ContactType::GITHUB->value, 'hilos-dev/hilos',
                ContactType::WEBSITE->value, 'https://example.com/docs',
                ContactType::LINKEDIN->value, 'company/hilos',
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
            (string) file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));

        Schema::reset();
        Schema::initialize();
        Hilos::$db = new ContactsMoveDbContext();
        Hilos::$db->configure();
        foreach ([EntityContactBlock::class, EntityContact::class] as $entity) {
            $schema = LiveSchemaReader::read(0)[$entity::_table];
            foreach (
                JournalTriggerRenderer::render(
                    $schema,
                    JournalColumnPolicy::forTable($entity, $schema, PiiRegistry::collect()),
                    JournalTriggerColumnTypes::read(0),
                    1,
                ) as $trigger
            ) {
                Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
            }
        }

        RtTruthSourceRegistry::register(AdminViewModeRuntime::RT_ITEM, TruthSourceKeys::all(), self::RT_OWNER);
        Hilos::$rt = new ContactsMoveRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        ContactsMoveHilos::initBrowser(new IdentityTestBrowser(7, true));
        foreach ([HilosDbContext::contactBlocks, HilosDbContext::contacts, HilosDbContext::settings] as $key) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $key, SourceConsumer::page(HilosPageConstants::HILOS_PUBLIC_CONTACTS));
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, $key);
        }

        $this->owner = new ContactsLibraryAgent();
        OwnershipDeclaration::claimAll($this->owner);
        $this->worker = new ContactsMoveWorker($this->owner);
        $this->gatekeeper = ContactsMoveWorker::pageRouter(new ContactsMoveGatekeeperAgent());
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
            foreach ($this->previousInterests as $property => $value) {
                new ReflectionProperty(SourceInterestRegistry::class, $property)->setValue(null, $value);
            }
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

    public function testABlockStepsDownAndBackUpTradingPlacesWithItsNeighborUnderTheActionReceipt(): void
    {
        $contacts = $this->contactRows();
        $ask = $this->forward(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 1, 'down', 'block-down');
        self::assertInstanceOf(ContactsBlockMoveSignalData::class, $ask->data->data);
        self::assertSame(1, $ask->data->data->id);
        self::assertSame(ContactsMoveDirection::Down, $ask->data->data->direction);
        self::assertNull($ask->data->data->successMessage);
        $receiptId = $ask->data->receiptId;
        self::assertNotNull($receiptId);

        $this->worker->deliver($ask);
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        self::assertSame([[1, '2'], [2, '1']], $this->updatedPlaces($frames, HilosDbContext::contactBlocks));
        self::assertSame(['1' => '2', '2' => '1', '3' => '3'], $this->blockPlaces());
        self::assertSame($contacts, $this->contactRows());
        self::assertFalse(Database::hasOpenTransactions());

        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, 'block-down', HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE);
        self::assertNull($acks[0]->data->data->message);

        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $receipts = Database::sql("SELECT id, actor_user_id, channel, action FROM {$database}.hilos_change_log_receipt")->rows();
        self::assertSame([[
            'id' => (string) $receiptId,
            'actor_user_id' => '7',
            'channel' => 'web',
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE,
        ]], $receipts);
        $entries = Database::sql("SELECT receipt_id, mutation_type FROM {$database}.hilos_change_log ORDER BY id")->rows();
        self::assertSame(
            [
                ['receipt_id' => (string) $receiptId, 'mutation_type' => 'update'],
                ['receipt_id' => (string) $receiptId, 'mutation_type' => 'update'],
            ],
            $entries,
        );

        $this->moveAndAcknowledge(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 1, 'up', 'block-up');
        self::assertSame(['1' => '1', '2' => '2', '3' => '3'], $this->blockPlaces());
        self::assertSame($contacts, $this->contactRows());
    }

    public function testAContactStepsOnlyAmongTheContactsOfItsBlockHiddenOnesIncluded(): void
    {
        $blocks = $this->blockPlaces();

        $frames = $this->moveAndAcknowledge(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 2, 'down', 'contact-down');
        self::assertSame([[2, '3'], [3, '2']], $this->updatedPlaces($frames, HilosDbContext::contacts));
        self::assertSame(
            ['1' => '1', '2' => '3', '3' => '2', '4' => '1', '5' => '2', '6' => '1'],
            $this->contactPlaces(),
        );

        $frames = $this->moveAndAcknowledge(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 5, 'up', 'contact-up');
        self::assertSame([[5, '1'], [4, '2']], $this->updatedPlaces($frames, HilosDbContext::contacts));
        self::assertSame(
            ['1' => '1', '2' => '3', '3' => '2', '4' => '2', '5' => '1', '6' => '1'],
            $this->contactPlaces(),
        );
        self::assertSame($blocks, $this->blockPlaces());
    }

    public function testAStepPastTheEdgeSucceedsWithoutWriting(): void
    {
        $blocks = $this->blockPlaces();
        $contacts = $this->contactRows();
        foreach ([
            [HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 1, 'up'],
            [HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 3, 'down'],
            [HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 1, 'up'],
            [HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 3, 'down'],
            [HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 6, 'up'],
            [HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 6, 'down'],
        ] as [$action, $id, $direction]) {
            $frames = $this->moveAndAcknowledge($action, $id, $direction, 'edge');
            self::assertCount(1, $frames, 'Only the answer; no DB sync announcement at the edge');
        }

        self::assertSame($blocks, $this->blockPlaces());
        self::assertSame($contacts, $this->contactRows());
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        self::assertSame([], Database::sql("SELECT id FROM {$database}.hilos_change_log")->rows());
    }

    public function testAGoneBlockAndAGoneContactAreRefusedWithTheirOwnSentenceWithoutWriting(): void
    {
        $blocks = $this->blockPlaces();
        $contacts = $this->contactRows();
        foreach ([
            [HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 'The contact block no longer exists.'],
            [HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 'This contact no longer exists.'],
        ] as [$action, $reason]) {
            $ask = $this->forward($action, 999999, 'down', 'gone');
            $this->worker->deliver($ask);
            $frames = $this->drain();
            self::assertCount(1, $frames, 'No DB sync announcement on a domain refusal');
            $done = $this->doneFrame($frames);
            self::assertSame($reason, $done->data->data->error);
            self::assertNull($done->data->data->errorType);
            self::assertNull($done->data->data->errorDetail);

            $this->worker->deliver($done);
            $acks = $this->drain();
            $this->assertAck($acks, false, 'gone', $action);
            self::assertSame($reason, $acks[0]->data->data->reason);
        }

        self::assertSame($blocks, $this->blockPlaces());
        self::assertSame($contacts, $this->contactRows());
    }

    public function testTwoAdministratorsAreServedInTurnOnTheCurrentPlaces(): void
    {
        // Two ↓ on the same block, both asked before either runs, make two steps.
        $first = $this->forward(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 1, 'down', 'first-down');
        $second = $this->forward(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 1, 'down', 'second-down', self::SECOND_ACCEPT);
        foreach ([[$first, self::ACCEPT, 'first-down'], [$second, self::SECOND_ACCEPT, 'second-down']] as [$ask, $acceptKey, $requestId]) {
            $this->worker->deliver($ask);
            $frames = $this->drain();
            self::assertCount(2, $this->updatedPlaces($frames, HilosDbContext::contactBlocks));
            $this->worker->deliver($this->doneFrame($frames));
            $acks = $this->drain();
            $this->assertAck($acks, true, $requestId, HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE);
            self::assertSame($acceptKey, $acks[0]->data->targetAcceptKey);
        }
        self::assertSame(['1' => '3', '2' => '1', '3' => '2'], $this->blockPlaces());

        // Opposite steps of the same pair: the first trades the places, the second finds its row at the edge.
        $down = $this->forward(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 4, 'down', 'upper-down');
        $up = $this->forward(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 5, 'up', 'lower-up', self::SECOND_ACCEPT);
        $this->worker->deliver($down);
        $downFrames = $this->drain();
        self::assertSame([[4, '2'], [5, '1']], $this->updatedPlaces($downFrames, HilosDbContext::contacts));
        $this->worker->deliver($this->doneFrame($downFrames));
        $this->assertAck($this->drain(), true, 'upper-down', HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE);

        $this->worker->deliver($up);
        $upFrames = $this->drain();
        self::assertCount(1, $upFrames, 'The second step writes nothing');
        $this->worker->deliver($this->doneFrame($upFrames));
        $this->assertAck($this->drain(), true, 'lower-up', HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE);
        self::assertSame(['4' => '2', '5' => '1'], array_slice($this->contactPlaces(), 3, 2, true));
    }

    public function testAnOpenGuestListReceivesTheNewPlacesAfterTheCommit(): void
    {
        Hilos::$sr->subscribeToPage(
            HilosPageConstants::HILOS_PUBLIC_CONTACTS,
            new WebSocketPageSubscribeSignalDTO(self::GUEST, HilosPageConstants::HILOS_PUBLIC_CONTACTS),
        );
        (new ContactsMovePublicPage(new ContactsMoveGatekeeperAgent()))->onSubscribe(self::GUEST, new PageRouteParams([]));
        $answers = $this->guestAnswers($this->drain());
        self::assertCount(1, $answers);
        $guestItems = $this->mergeGuestItems([], $answers[0]);
        self::assertSame([1, 2, 4, 5, 6], self::guestOrder($guestItems));

        $this->moveAndAcknowledge(HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE, 2, 'up', 'guest-block');
        self::assertSame([], $this->guestAnswers($this->drain()), 'Nothing reaches the guest before the flush');
        self::assertSame([], Hilos::$browser?->flushToSignalRouter());
        $answers = $this->guestAnswers($this->drain());
        self::assertCount(1, $answers);
        $guestItems = $this->mergeGuestItems($guestItems, $answers[0]);
        self::assertSame([4, 5, 1, 2, 6], self::guestOrder($guestItems));

        $this->moveAndAcknowledge(HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE, 2, 'up', 'guest-contact');
        self::assertSame([], Hilos::$browser?->flushToSignalRouter());
        $answers = $this->guestAnswers($this->drain());
        self::assertCount(1, $answers);
        $guestItems = $this->mergeGuestItems($guestItems, $answers[0]);
        self::assertSame([4, 5, 2, 1, 6], self::guestOrder($guestItems));
    }

    public function testWireContractSamplesMatchTheEndToEndPipeline(): void
    {
        $factory = new HilosPageFactory(new ContactsMoveGatekeeperAgent(), ContactsMoveHilos::class);
        foreach ([
            'action/hilos_contacts_block_move.json' => [
                HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE,
                HilosContactsBlockMoveActionDTO::class,
                'down',
            ],
            'action/hilos_contacts_contact_move.json' => [
                HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE,
                HilosContactsContactMoveActionDTO::class,
                'up',
            ],
        ] as $sample => [$action, $payloadClass, $direction]) {
            WireContract::read($sample)->prove([
                'request' => static function (WireContractCase $case) use ($factory, $action, $payloadClass, $direction): void {
                    MaintenanceActionWireProof::request(
                        $case,
                        $factory,
                        self::ACCEPT,
                        $action,
                        $payloadClass,
                        ['id' => 1, 'direction' => $direction],
                    );
                },
                'reply' => function (WireContractCase $case) use ($action, $direction): void {
                    $acks = $this->move($action, 2, $direction, MaintenanceActionWireProof::REQUEST_ID);
                    self::assertCount(1, $acks);
                    $case->assertSent(WireContractServer::frame($acks[0]));
                },
                'refused' => function (WireContractCase $case) use ($action, $direction): void {
                    $acks = $this->move($action, 999999, $direction, MaintenanceActionWireProof::REQUEST_ID);
                    self::assertCount(1, $acks);
                    $case->assertSent(WireContractServer::frame($acks[0]));
                },
            ]);
        }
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
     * @param string $action Browser move action
     * @param int $id Target block or contact id
     * @param string $direction Wire direction
     * @param string $requestId Correlation id
     * @param string $acceptKey Initiating administrator connection
     * @return SignalDTO Single internal ask routed to the contacts library
     */
    private function forward(string $action, int $id, string $direction, string $requestId, string $acceptKey = self::ACCEPT): SignalDTO
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->gatekeeper->dispatchAction(
                new WebSocketActionSignalDTO($acceptKey, $action, ['id' => $id, 'direction' => $direction], $requestId),
                'websocket',
            ),
        );
        $frames = $this->drain();
        self::assertCount(1, $frames, 'No early browser ack before the contacts library runs');
        self::assertSame(
            $action === HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE
                ? HilosSignalConstants::CONTACTS_BLOCK_MOVE
                : HilosSignalConstants::CONTACTS_CONTACT_MOVE,
            $frames[0]->signalName->getName(),
        );
        $frame = SignalDTO::fromArray($frames[0]->toArray());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(HilosAgentType::HILOS_CONTACTS_LIBRARY, $destinations[0]->agentType);

        return $frame;
    }

    /**
     * Runs one move through the whole pipeline and returns what the initiating connection is sent.
     *
     * @param string $action Browser move action
     * @param int $id Target block or contact id
     * @param string $direction Wire direction
     * @param string $requestId Correlation id
     * @return list<SignalDTO> Frames the gatekeeper sends once the library answered
     */
    private function move(string $action, int $id, string $direction, string $requestId): array
    {
        $this->worker->deliver($this->forward($action, $id, $direction, $requestId));
        $this->worker->deliver($this->doneFrame($this->drain()));

        return $this->drain();
    }

    /**
     * Runs one move through the whole pipeline and asserts a success without words.
     *
     * @param string $action Browser move action
     * @param int $id Target block or contact id
     * @param string $direction Wire direction
     * @param string $requestId Correlation id
     * @return list<SignalDTO> Writer output: DB sync announcements and the answer
     */
    private function moveAndAcknowledge(string $action, int $id, string $direction, string $requestId): array
    {
        $this->worker->deliver($this->forward($action, $id, $direction, $requestId));
        $frames = $this->drain();
        $done = $this->doneFrame($frames);
        self::assertNull($done->data->data->error);
        $this->worker->deliver($done);
        $acks = $this->drain();
        $this->assertAck($acks, true, $requestId, $action);
        self::assertNull($acks[0]->data->data->message);

        return $frames;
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

        return SignalDTO::fromArray($answers[0]->toArray());
    }

    /**
     * @param list<SignalDTO> $frames Gatekeeper output
     * @param bool $success Expected outcome
     * @param string $requestId Expected correlation id
     * @param string $action Expected action name
     */
    private function assertAck(array $frames, bool $success, string $requestId, string $action): void
    {
        self::assertCount(1, $frames);
        self::assertSame($success ? SignalConstants::ACTION_SUCCESS : SignalConstants::ACTION_ERROR, $frames[0]->signalName->getName());
        self::assertSame($requestId, $frames[0]->data->data->requestId);
        self::assertSame($action, $frames[0]->data->data->action);
    }

    /**
     * @param list<SignalDTO> $frames Writer output
     * @param string $collectionKey Collection whose updates are read
     * @return list<array{0: int, 1: string}> Updated row id and its announced place, in announcement order
     */
    private function updatedPlaces(array $frames, string $collectionKey): array
    {
        $places = [];
        foreach ($frames as $frame) {
            if ($frame->data instanceof DbSyncUpdatedSignalData && $frame->data->collectionKey === $collectionKey) {
                $places[] = [(int) $frame->data->idString, (string) $frame->data->row['position']];
            }
        }

        return $places;
    }

    /** @return array<string, string> Committed block id => position */
    private function blockPlaces(): array
    {
        return array_column(Database::sql('SELECT id, position FROM hilos_contact_block ORDER BY id')->rows(), 'position', 'id');
    }

    /** @return array<string, string> Committed contact id => position */
    private function contactPlaces(): array
    {
        return array_column($this->contactRows(), 'position', 'id');
    }

    /** @return list<array<string, ?string>> Committed contact rows */
    private function contactRows(): array
    {
        return Database::sql('SELECT id, block_id, type, label, value, position, visible FROM hilos_contact ORDER BY id')->rows();
    }

    /**
     * @param list<SignalDTO> $frames Queued frames
     * @return list<PageResponseSignalData> Page answers sent to the guest connection
     */
    private function guestAnswers(array $frames): array
    {
        $answers = [];
        foreach ($frames as $frame) {
            if ($frame->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertSame(self::GUEST, $frame->data->targetAcceptKey);
            self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
            $answers[] = $frame->data->data;
        }

        return $answers;
    }

    /**
     * @param array<int, array<string, array<string, mixed>>> $items Guest list item slots by contact id
     * @param PageResponseSignalData $answer Page answer carrying the guest list
     * @return array<int, array<string, array<string, mixed>>> Guest list item slots after the answer
     */
    private function mergeGuestItems(array $items, PageResponseSignalData $answer): array
    {
        foreach ($answer->payload->lists[HilosPublicContactsBrowserList::LIST][PagePayload::items] as $item) {
            $items[$item[PagePayload::itemKey]] = $item[PagePayload::slots];
        }

        return $items;
    }

    /**
     * @param array<int, array<string, array<string, mixed>>> $items Guest list item slots by contact id
     * @return list<int> Contact ids in the order the guest page draws them
     */
    private static function guestOrder(array $items): array
    {
        uksort($items, static fn (int $a, int $b): int => [
            $items[$a][HilosDbContext::contactBlocks]['position'],
            $items[$a][HilosDbContext::contacts]['blockId'],
            $items[$a][HilosDbContext::contacts]['position'],
            $a,
        ] <=> [
            $items[$b][HilosDbContext::contactBlocks]['position'],
            $items[$b][HilosDbContext::contacts]['blockId'],
            $items[$b][HilosDbContext::contacts]['position'],
            $b,
        ]);

        return array_keys($items);
    }

    /** @return list<SignalDTO> Business sync, replies and page answers, excluding receipt bookkeeping sync */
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
        $path = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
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

abstract class ContactsMoveHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsMoveGatekeeperAgent::class],
    ];
    public const array PAGES = [
        ContactsMovePage::PAGE => ContactsMovePage::class,
        ContactsMovePublicPage::PAGE => ContactsMovePublicPage::class,
    ];
    public const array BROWSER_LISTS = [
        HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::class,
    ];
    public const array PAGE_LISTS = [
        HilosPageConstants::HILOS_PUBLIC_CONTACTS => [
            HilosPublicContactsBrowserList::LIST => HilosPublicContactsBrowserList::BINDING,
        ],
    ];
    protected const array FEATURES = [HilosFeature::SETTINGS, HilosFeature::CONTACTS, HilosFeature::CHANGE_LOG];
    protected const string SETTINGS_CATALOG = ContactsSettingsCatalog::class;
}

final class ContactsMoveDbContext extends HilosDbContext
{
}

final class ContactsMoveRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

final class ContactsMovePage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsMovePublicPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsMoveGatekeeperAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactsMoveGuestForwarder implements SourceChangeSubscriberInterface
{
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        Hilos::$browser?->record($change);
    }
}

final class ContactsMoveWorker extends WorkerManager
{
    public function __construct(ContactsLibraryAgent $owner)
    {
        parent::__construct(1);
        $this->agentManager->addAgent($owner->getId(), $owner);
    }

    public function deliver(SignalDTO $frame): void
    {
        $agentId = in_array(
            $frame->signalName->getName(),
            [HilosSignalConstants::CONTACTS_BLOCK_MOVE, HilosSignalConstants::CONTACTS_CONTACT_MOVE],
            true,
        )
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
            new HilosPageFactory($agent, ContactsMoveHilos::class),
            new ActionRouteConfig(ContactsMoveHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsMoveHilos::getPageSignalRoutes()),
        );
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new ContactsMoveRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        $manager = new ContactsMoveAgentManager();
        $agent = new ContactsMoveGatekeeperAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return self::pageRouter($agent);
    }
}

final class ContactsMoveAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ContactsLibraryAgent();
    }
}

final class ContactsMoveRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return ContactsMoveHilos::class;
    }
}
