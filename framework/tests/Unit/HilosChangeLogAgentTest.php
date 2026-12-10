<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipt;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipts;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerRowsPortions;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\Section\ChangeLogEntry as SectionChangeLogEntry;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\View\Collection\ChangeLogEntries as DbChangeLogEntries;
use Hilos\Database\View\Collection\ChangeLogReceipts as DbChangeLogReceipts;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogAgent;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Collection\ChangeLogReceipts as ObjectChangeLogReceipts;
use Hilos\Database\Object\Collection\Settings as ObjectSettings;
use Hilos\Database\Object\Collection\Users as ObjectUsers;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tests\Fixtures\TriggerSourceState;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

/** The journal reader's interest follows mounted metadata without reading persisted rows. */
final class HilosChangeLogAgentTest extends TestCase
{
    private const array JOURNAL_READS = [
        HilosDbContext::changeLogTables,
        HilosDbContext::changeLogFields,
        HilosDbContext::changeLogEntries,
        HilosDbContext::changeLogChanges,
        HilosDbContext::changeLogValues,
        HilosDbContext::changeLogBatches,
    ];

    private ?HilosDbContext $previousDb;

    private ?SignalRouter $previousRouter;

    private ?BrowserContext $previousBrowser;

    private ?EnvAccessor $previousEnv = null;

    /** @var string|false APP_ENV the suite runs under, put back so this file does not decide what the next one reads */
    private string|false $previousAppEnv = false;

    /** Saves the facade without initializing it, under a non-production APP_ENV the aging gate admits. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        Hilos::$db = null;
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = null;
        $this->previousBrowser = Hilos::$browser;
        Hilos::$browser = null;
        $this->previousAppEnv = getenv('APP_ENV');
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        putenv('APP_ENV=test');
        Hilos::$env = new EnvAccessor();
    }

    /** Restores the process's original context. */
    protected function tearDown(): void
    {
        TruthSourceRegistry::unregisterAgent(ChangeLogReceiverAgent::AGENT_TYPE);
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent(ChangeLogReceiverAgent::AGENT_TYPE));
        Hilos::$db = $this->previousDb;
        Hilos::$sr = $this->previousRouter;
        Hilos::$browser = $this->previousBrowser;
        if ($this->previousEnv !== null) {
            Hilos::$env = $this->previousEnv;
        }
        $this->previousAppEnv === false ? putenv('APP_ENV') : putenv('APP_ENV=' . $this->previousAppEnv);
        parent::tearDown();
    }

    public function testTheDefaultHookKeepsConstantReplacementAndExplicitParentReads(): void
    {
        $this->assertSame([], AbstractAgent::readDbCollections());
        $this->assertSame(['parent_read'], ChangeLogReadParentAgent::readDbCollections());
        $this->assertSame(['replacement_read'], ChangeLogReadReplacementAgent::readDbCollections());
        $this->assertSame(['parent_read', 'extra_read'], ChangeLogReadExtendedAgent::readDbCollections());
    }

    public function testTheHookNeedsNeitherAnInstanceNorADatabaseContext(): void
    {
        $this->assertSame(self::JOURNAL_READS, AbstractHilosChangeLogAgent::readDbCollections());
        $this->assertNull(Hilos::$db);

        Hilos::$db = new ChangeLogReadMetadataContext();
        $this->assertSame(self::JOURNAL_READS, AbstractHilosChangeLogAgent::readDbCollections());
    }

    public function testMountedFrameworkAndProjectJournaledKeysBecomeReadsWithoutRows(): void
    {
        $context = new ChangeLogReadMetadataContext();
        $context->mount(HilosDbContext::users, ObjectUsers::initEmpty());
        $context->mount('project_journaled', ChangeLogReadProjectObjects::initEmpty());
        $context->mount(HilosDbContext::changeLogReceipts, ObjectChangeLogReceipts::initEmpty());
        $context->mount(HilosDbContext::settings, ObjectSettings::initEmpty());
        Hilos::$db = $context;

        $this->assertSame([
            ...self::JOURNAL_READS,
            HilosDbContext::users,
            'project_journaled',
            HilosDbContext::settings,
        ], AbstractHilosChangeLogAgent::readDbCollections());
        $this->assertNotContains(HilosDbContext::changeLogReceipts, AbstractHilosChangeLogAgent::readDbCollections());

        // Metadata follows the active facade rather than a cached result from the first call.
        Hilos::$db = new ChangeLogReadMetadataContext();
        $this->assertSame(self::JOURNAL_READS, AbstractHilosChangeLogAgent::readDbCollections());
    }

    public function testAllThreeCallbacksUseThePayloadWriterAndEachDeliveredFact(): void
    {
        [$agent, $objects] = $this->receiver();
        $facts = [
            new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], emitter: 'foreign-process', receiptId: 41, writerAgentId: 'business-writer'),
            new DbSyncUpdatedSignalData('project_journaled', '7', [], receiptId: 41, writerAgentId: 'next-writer'),
            new DbSyncDeletedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: 'last-writer'),
        ];
        ExecutionContext::run(new ExecutionFrame($agent->getId()), static function () use ($agent, $facts): void {
            $agent->onSignalDbSyncCreated($facts[0], 'transport-source', SignalConstants::DB_SYNC_CREATED);
            $agent->onSignalDbSyncUpdated($facts[1], 'transport-source', SignalConstants::DB_SYNC_UPDATED);
            $agent->onSignalDbSyncDeleted($facts[2], 'transport-source', SignalConstants::DB_SYNC_DELETED);
            $agent->onSignalDbSyncDeleted($facts[2], 'transport-source', SignalConstants::DB_SYNC_DELETED);
        });
        $this->assertSame([[41, 'business-writer'], [41, 'next-writer'], [41, 'last-writer'], [41, 'last-writer']], $objects->writers);
        $this->assertSame([], $agent->errors);
    }

    public function testInvalidMetadataAndNonjournaledCollectionsNeverReachTheAction(): void
    {
        [$agent, $objects] = $this->receiver();
        foreach ([
            [null, 'writer'], [0, 'writer'], [-1, 'writer'], [41, null], [41, ''],
        ] as [$receiptId, $writerAgentId]) {
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: $receiptId, writerAgentId: $writerAgentId),
                'source', SignalConstants::DB_SYNC_CREATED,
            );
        }
        foreach (['unmounted', ...self::JOURNAL_READS, HilosDbContext::changeLogReceipts] as $key) {
            $agent->onSignalDbSyncUpdated(
                new DbSyncUpdatedSignalData($key, '7', [], receiptId: 41, writerAgentId: 'writer'),
                'source', SignalConstants::DB_SYNC_UPDATED,
            );
        }
        $this->assertSame([], $objects->writers);
        $this->assertSame([], $agent->errors);
    }

    public function testAttributionFailureIsLoggedOnceWithoutRetryOrPropagation(): void
    {
        [$agent, $objects] = $this->receiver();
        $objects->failure = new DatabaseException('writer update failed');
        ExecutionContext::run(new ExecutionFrame($agent->getId()), static fn () => $agent->onSignalDbSyncUpdated(
            new DbSyncUpdatedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: 'writer'),
            'source', SignalConstants::DB_SYNC_UPDATED,
        ));
        $this->assertSame([[41, 'writer']], $objects->writers);
        $this->assertSame(['Cannot attribute journal receipt 41: writer update failed'], $agent->errors);
    }

    public function testMetadataReadsPreserveSubclassDeclarationsAndReturnADenseUniqueList(): void
    {
        $context = new ChangeLogReadMetadataContext();
        $context->mount(HilosDbContext::users, ObjectUsers::initEmpty());
        $context->mount('project_journaled', ChangeLogReadProjectObjects::initEmpty());
        Hilos::$db = $context;

        $this->assertSame([
            ...self::JOURNAL_READS,
            'extra_read',
            HilosDbContext::users,
            'project_journaled',
        ], ChangeLogReadExtendedJournalAgent::readDbCollections());
    }

    public function testCommittedSourceWriteForwardsAllMutationKindsToTheWholeOwner(): void
    {
        [$agent, $objects] = $this->forwardCustomTriggerRows(ChangeLogReadOwnerApp::class, [
            [ChangeLogEntry::record_key => [7, 'floor:2'], ChangeLogEntry::mutation_type => 'create'],
            [ChangeLogEntry::record_key => [7, 'floor:2'], ChangeLogEntry::mutation_type => 'update'],
            [ChangeLogEntry::record_key => [7, 'floor:2'], ChangeLogEntry::mutation_type => 'delete'],
            [ChangeLogEntry::record_key => [8, '002'], ChangeLogEntry::mutation_type => 'update'],
        ]);

        self::assertSame([[41, 'business-writer']], $objects->writers);
        self::assertSame([], $agent->errors);
        self::assertCount(1, $agent->outgoing);
        [[$name, $rows]] = $agent->outgoing;
        self::assertSame(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, $name);
        self::assertInstanceOf(CustomTriggerRowsSignalData::class, $rows);
        self::assertSame('project_journaled', $rows->collectionKey);
        self::assertSame(['inventory_recount'], $rows->triggers);
        self::assertSame([[7, 'floor:2']], $rows->created);
        self::assertSame([[7, 'floor:2'], [8, '002']], $rows->updated);
        self::assertSame([[7, 'floor:2']], $rows->deleted);
    }

    public function testRepeatedTouchesOfOneRowForwardItsKeyOnce(): void
    {
        [$agent] = $this->forwardCustomTriggerRows(ChangeLogReadOwnerApp::class, [
            [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
            [ChangeLogEntry::record_key => [8, '002'], ChangeLogEntry::mutation_type => 'update'],
            [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
            [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
        ]);

        self::assertSame([], $agent->errors);
        self::assertEquals([[
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
            new CustomTriggerRowsSignalData('project_journaled', ['inventory_recount'], [], [[7, '001'], [8, '002']], []),
        ]], $agent->outgoing);
    }

    public function testARecountOfMoreRowsThanOnePortionHoldsForwardsTwoPortionsTheWindowWaitsFor(): void
    {
        $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer']]);
        $keys = array_map(static fn (int $unit): array => [$unit, "unit-{$unit}"], range(1, CustomTriggerRowsPortions::MAX_KEYS + 1));
        [$agent] = $this->forwardCustomTriggerRows(
            ChangeLogReadOwnerApp::class,
            array_map(static fn (array $key): array => [
                ChangeLogEntry::record_key => $key,
                ChangeLogEntry::mutation_type => 'update',
            ], $keys),
            journalFailure: new DatabaseException('journal read failed'),
        );

        self::assertEquals([
            [
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
                new CustomTriggerRowsSignalData(
                    'project_journaled',
                    ['inventory_recount'],
                    [],
                    array_slice($keys, 0, CustomTriggerRowsPortions::MAX_KEYS),
                    [],
                ),
            ],
            [
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
                new CustomTriggerRowsSignalData('project_journaled', ['inventory_recount'], [], [end($keys)], []),
            ],
        ], $agent->outgoing);

        $agent->resetSentSignals(1);
        foreach ([1, 2] as $sendId) {
            $agent->watchSentSignal($sendId);
        }
        $agent->publishLiveWindows();
        $agent->handleSentSignalOutcome(new SentSignalOutcome(
            1, HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, ChangeLogReadOwnerAgent::AGENT_TYPE, DeliveryOutcome::Done,
        ));
        $agent->publishLiveWindows();
        self::assertSame([], $agent->errors);

        $agent->handleSentSignalOutcome(new SentSignalOutcome(
            2, HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, ChangeLogReadOwnerAgent::AGENT_TYPE, DeliveryOutcome::Done,
        ));
        $agent->publishLiveWindows();
        self::assertSame(['Cannot publish journal receipt 41 to live windows: journal read failed'], $agent->errors);
    }

    public function testAnEmptyReceiptSkipsAttributionAndSendsNoRows(): void
    {
        [$agent, $objects] = $this->forwardCustomTriggerRows(ChangeLogReadOwnerApp::class, []);

        self::assertSame([], $objects->writers);
        self::assertSame([], $agent->outgoing);
    }

    public function testAChangedTableWithoutAWholeOwnerIsLoggedWithoutSendingRows(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'custom-trigger-delivery-');
        Logger::setLogFile($log);
        try {
            [$agent, $objects] = $this->forwardCustomTriggerRows(Hilos::class, [
                [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
            ]);

            self::assertSame([[41, 'business-writer']], $objects->writers);
            self::assertSame([], $agent->outgoing);
            self::assertStringContainsString(
                'Custom trigger inventory_recount changed unit_project_journaled: no single whole owner, nothing delivered',
                file_get_contents($log),
            );
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testMissingTriggerWriterStillDeliversTheTouchedKeys(): void
    {
        [$agent, $objects] = $this->forwardCustomTriggerRows(ChangeLogReadOwnerApp::class, [
            [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
        ], writerAgentId: null);

        self::assertSame([], $objects->writers);
        self::assertSame([], $agent->errors);
        self::assertEquals([[
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
            new CustomTriggerRowsSignalData('project_journaled', ['inventory_recount'], [], [[7, '001']], []),
        ]], $agent->outgoing);
    }

    public function testTriggerAttributionFailureIsLoggedOnceAndStillDeliversTheTouchedKeys(): void
    {
        [$agent, $objects] = $this->forwardCustomTriggerRows(ChangeLogReadOwnerApp::class, [
            [ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update'],
        ], failure: new DatabaseException('writer update failed'));

        self::assertSame([[41, 'business-writer']], $objects->writers);
        self::assertSame(['Cannot attribute journal receipt 41: writer update failed'], $agent->errors);
        self::assertEquals([[
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
            new CustomTriggerRowsSignalData('project_journaled', ['inventory_recount'], [], [[7, '001']], []),
        ]], $agent->outgoing);
    }

    public function testWithoutAnOpenWindowAWriteIsNotRememberedAndNoTickReadsTheJournal(): void
    {
        [$agent, $objects, $entries] = $this->windowReceiver();
        $windows = $this->openWindows([]);
        $entries->expects(self::never())->method('receiptEntries');
        ExecutionContext::run(new ExecutionFrame($agent->getId()), static fn () => $agent->onSignalDbSyncCreated(
            new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: 'writer'),
            'source', SignalConstants::DB_SYNC_CREATED,
        ));

        // A window opened after the write does not bring the unremembered receipt back.
        $windows->acceptKeys = [HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer']];
        $agent->publishLiveWindows();
        $agent->publishLiveWindows();

        self::assertSame([[41, 'writer']], $objects->writers);
        self::assertSame([], $windows->published);
        self::assertSame([], $agent->errors);
    }

    public function testInvalidReceiptsAndNonjournaledCollectionsAreNeverPublished(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $entries->expects(self::never())->method('receiptEntries');
        foreach ([null, 0, -1] as $receiptId) {
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: $receiptId, writerAgentId: 'writer'),
                'source', SignalConstants::DB_SYNC_CREATED,
            );
        }
        foreach (['unmounted', ...self::JOURNAL_READS, HilosDbContext::changeLogReceipts] as $key) {
            $agent->onSignalDbSyncUpdated(
                new DbSyncUpdatedSignalData($key, '7', [], receiptId: 41, writerAgentId: 'writer'),
                'source', SignalConstants::DB_SYNC_UPDATED,
            );
        }
        $agent->publishLiveWindows();

        self::assertSame([], $windows->published);
        self::assertSame([], $agent->errors);
    }

    public function testATickWithoutAWriteReadsNothing(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $entries->expects(self::never())->method('receiptEntries');
        $agent->publishLiveWindows();
        $agent->publishLiveWindows();

        self::assertSame([], $windows->published);
    }

    public function testManyWritesUnderOneReceiptPublishItOnceAtTheNextTick(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $entries->expects(self::once())->method('receiptEntries')
            ->with(41, null, DbChangeLogEntries::MAX_WINDOW_ROWS)
            ->willReturn($this->receiptRows(41, [501, 502, 503]));
        ExecutionContext::run(new ExecutionFrame($agent->getId()), static function () use ($agent): void {
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: 'writer'),
                'source', SignalConstants::DB_SYNC_CREATED,
            );
            $agent->onSignalDbSyncUpdated(
                new DbSyncUpdatedSignalData('project_journaled', '7', [], receiptId: 41, writerAgentId: 'writer'),
                'source', SignalConstants::DB_SYNC_UPDATED,
            );
            // A write without its writer is not attributed, but the windows still show it.
            $agent->onSignalDbSyncDeleted(
                new DbSyncDeletedSignalData(HilosDbContext::users, '8', [], receiptId: 41, writerAgentId: null),
                'source', SignalConstants::DB_SYNC_DELETED,
            );
        });
        $agent->publishLiveWindows();
        $agent->publishLiveWindows();

        self::assertSame([
            [HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'feed-viewer', HilosChangeLogFeedTable::TABLE],
            [HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY, 'history-viewer', HilosChangeLogHistoryTable::TABLE],
        ], $windows->published);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true]], $windows->feed);
        self::assertSame([[501, 502, 503]], $windows->history);
        self::assertSame([], $agent->errors);
    }

    public function testFeedWindowsShareOneReadOfTheRow(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['first-viewer', 'second-viewer']]);
        $entries->expects(self::once())->method('receiptEntries')->willReturn($this->receiptRows(41, [501]));
        $agent->onSignalDbSyncCreated(
            new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: null),
            'source', SignalConstants::DB_SYNC_CREATED,
        );
        $agent->publishLiveWindows();

        self::assertSame([
            [HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'first-viewer', HilosChangeLogFeedTable::TABLE],
            [HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'second-viewer', HilosChangeLogFeedTable::TABLE],
        ], $windows->published);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true]], $windows->feed);
    }

    public function testHistoryWindowsOfOneTableShareOneBuild(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['first-viewer', 'second-viewer', 'other-table-viewer'],
        ]);
        $journaled = new TableQueryDTO(filter: [HilosChangeLogHistoryTable::FILTER_TABLE => ChangeLogReadProjectEntity::_table]);
        $windows->queries = [
            'first-viewer' => $journaled,
            'second-viewer' => $journaled,
            'other-table-viewer' => new TableQueryDTO(filter: [HilosChangeLogHistoryTable::FILTER_TABLE => 'bot']),
        ];
        $entries->expects(self::once())->method('receiptEntries')->willReturn($this->receiptRows(41, [501, 502]));
        $this->write($agent, 41);
        $agent->publishLiveWindows();

        self::assertSame([[501, 502], [501, 502]], $windows->history);
        self::assertCount(3, $windows->built);
    }

    public function testALaterWriteUnderAPublishedReceiptReadsOnlyItsNewRowsAndUpdatesTheFeedRow(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $reads = [];
        $entries->expects(self::exactly(2))->method('receiptEntries')
            ->willReturnCallback(function (int $receiptId, ?int $afterEntryId) use (&$reads): ChangeLogReadCollection {
                $reads[] = [$receiptId, $afterEntryId];
                return $this->receiptRows($receiptId, $afterEntryId === null ? [501, 502] : [503]);
            });
        foreach (['7', '8'] as $key) {
            $agent->onSignalDbSyncUpdated(
                new DbSyncUpdatedSignalData(HilosDbContext::users, $key, [], receiptId: 41, writerAgentId: null),
                'source', SignalConstants::DB_SYNC_UPDATED,
            );
            $agent->publishLiveWindows();
        }

        self::assertSame([[41, null], [41, 502]], $reads);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true], [ChangeLogFeedItemKind::RECEIPT, 41, false]], $windows->feed);
        self::assertSame([[501, 502], [503]], $windows->history);
    }

    public function testAFullPortionIsFollowedWithinTheSamePublication(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer']]);
        $portion = range(1, DbChangeLogEntries::MAX_WINDOW_ROWS);
        $reads = [];
        $entries->expects(self::exactly(2))->method('receiptEntries')
            ->willReturnCallback(function (int $receiptId, ?int $afterEntryId) use (&$reads, $portion): ChangeLogReadCollection {
                $reads[] = $afterEntryId;
                return $this->receiptRows($receiptId, $afterEntryId === null ? $portion : [count($portion) + 1]);
            });
        $agent->onSignalDbSyncCreated(
            new DbSyncCreatedSignalData(HilosDbContext::users, '7', [], receiptId: 41, writerAgentId: null),
            'source', SignalConstants::DB_SYNC_CREATED,
        );
        $agent->publishLiveWindows();
        self::assertSame([null, count($portion)], $reads);
        $agent->publishLiveWindows();

        self::assertSame([null, count($portion)], $reads);
        self::assertSame([[...$portion, count($portion) + 1]], $windows->history);
    }

    public function testAFailedPublicationIsLoggedAfterAttributionAndRowDelivery(): void
    {
        $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer']]);
        [$agent, $objects] = $this->forwardCustomTriggerRows(
            ChangeLogReadOwnerApp::class,
            [[ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update']],
            journalFailure: new DatabaseException('journal read failed'),
        );
        $agent->resetSentSignals(1);
        $agent->watchSentSignal(1);
        $agent->handleSentSignalOutcome(new SentSignalOutcome(
            1, HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, ChangeLogReadOwnerAgent::AGENT_TYPE, DeliveryOutcome::Done,
        ));
        $agent->publishLiveWindows();

        self::assertSame([[41, 'business-writer']], $objects->writers);
        self::assertEquals([[
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
            new CustomTriggerRowsSignalData('project_journaled', ['inventory_recount'], [], [[7, '001']], []),
        ]], $agent->outgoing);
        self::assertSame(['Cannot publish journal receipt 41 to live windows: journal read failed'], $agent->errors);
    }

    public function testAJournalReadThatFailsWhileForwardingStillFreezesTheOpenWindows(): void
    {
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        [$agent, $objects] = $this->forwardCustomTriggerRows(
            ChangeLogReadOwnerApp::class,
            [[ChangeLogEntry::record_key => [7, '001'], ChangeLogEntry::mutation_type => 'update']],
            journalFailure: new DatabaseException('journal read failed'),
            touchesFailure: new DatabaseException('journal read failed'),
        );
        $agent->publishLiveWindows();

        self::assertSame([
            ['feed-viewer', 'journal read failed'],
            ['history-viewer', 'journal read failed'],
        ], $windows->frozen);
        self::assertSame([], $agent->outgoing);
        self::assertSame([], $objects->writers);
        self::assertSame(['Cannot publish journal receipt 41 to live windows: journal read failed'], $agent->errors);
    }

    public function testTriggerDeliveryLeavesTheWorkerBeforeAHistoryReadThatFails(): void
    {
        $this->assertDeliveryPrecedesHistoryRead();
    }

    public function testHistoryReadProceedsWhileAnUnrelatedReplyStillNeedsWriting(): void
    {
        $this->assertDeliveryPrecedesHistoryRead(unrelatedReply: true);
    }

    public function testAnAcceptedContinuationOfTheReceiptLeavesTheWorkerBeforeHistoryReadsIt(): void
    {
        $this->assertDeliveryPrecedesHistoryRead(continuedReceipt: true);
    }

    public function testATerminalTriggerRefusalReleasesHistoryRead(): void
    {
        $this->assertDeliveryPrecedesHistoryRead(refusal: new DeliveryRefusal(DeliveryRefusalReason::AgentStopped));
    }

    public function testAFailedReadFreezesEveryWindowThroughItsDoorAndIsNotRemembered(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer', 'other-history-viewer'],
        ]);
        $journaled = new TableQueryDTO(filter: [HilosChangeLogHistoryTable::FILTER_TABLE => ChangeLogReadProjectEntity::_table]);
        $windows->queries = ['history-viewer' => $journaled, 'other-history-viewer' => $journaled];
        $reads = [];
        $entries->expects(self::exactly(2))->method('receiptEntries')
            ->willReturnCallback(function (int $receiptId, ?int $afterEntryId) use (&$reads): ChangeLogReadCollection {
                $reads[] = $afterEntryId;
                if (count($reads) === 1) {
                    throw new DatabaseException('journal read failed');
                }
                return $this->receiptRows($receiptId, [501]);
            });
        $this->write($agent, 41);
        $agent->publishLiveWindows();

        self::assertSame([
            ['feed-viewer', 'journal read failed'],
            ['history-viewer', 'journal read failed'],
            ['other-history-viewer', 'journal read failed'],
        ], $windows->frozen);
        self::assertSame([], $windows->feed);
        self::assertSame([], $windows->history);
        self::assertSame(['Cannot publish journal receipt 41 to live windows: journal read failed'], $agent->errors);

        // Nothing was remembered: the next write reads the receipt from its start, and its row is still new.
        $this->write($agent, 41);
        $agent->publishLiveWindows();

        self::assertSame([null, null], $reads);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true]], $windows->feed);
        self::assertSame([[501]], $windows->history);
    }

    public function testAnEmptyReadPastAGoneCursorReadsTheReceiptAgainFromItsStart(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $reads = [];
        $entries->expects(self::exactly(3))->method('receiptEntries')
            ->willReturnCallback(function (int $receiptId, ?int $afterEntryId) use (&$reads): ChangeLogReadCollection {
                $reads[] = $afterEntryId;
                return $this->receiptRows($receiptId, match (count($reads)) {
                    1 => [501, 502],
                    2 => [],
                    default => [503],
                });
            });
        $entries->expects(self::once())->method('sectionEntriesByIds')->with([502], false)
            ->willReturn(ChangeLogReadCollection::fromArray([]));
        $this->write($agent, 41);
        $agent->publishLiveWindows();
        $this->write($agent, 41);
        $agent->publishLiveWindows();

        self::assertSame([null, 502, null], $reads);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true], [ChangeLogFeedItemKind::RECEIPT, 41, true]], $windows->feed);
        self::assertSame([[501, 502], [503]], $windows->history);
        self::assertSame([], $agent->errors);
    }

    public function testAnEmptyReadPastAStandingCursorPublishesNothingAndKeepsTheReceipt(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer']]);
        $reads = [];
        $entries->expects(self::exactly(3))->method('receiptEntries')
            ->willReturnCallback(function (int $receiptId, ?int $afterEntryId) use (&$reads): ChangeLogReadCollection {
                $reads[] = $afterEntryId;
                return $this->receiptRows($receiptId, match (count($reads)) {
                    1 => [501],
                    2 => [],
                    default => [502],
                });
            });
        $entries->expects(self::once())->method('sectionEntriesByIds')->with([501], false)
            ->willReturn(ChangeLogReadCollection::fromArray([501 => $this->receiptRows(41, [501])->first()]));
        // A write of noisy columns alone leaves no journal row; the next write under the receipt is no new row to the feed.
        foreach (range(1, 3) as $tick) {
            $this->write($agent, 41);
            $agent->publishLiveWindows();
        }

        self::assertSame([null, 501, 501], $reads);
        self::assertSame([[ChangeLogFeedItemKind::RECEIPT, 41, true], [ChangeLogFeedItemKind::RECEIPT, 41, false]], $windows->feed);
    }

    public function testAReceiptPastOnePortionIsPublishedWholeAsADeclaredLongStep(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([
            HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['feed-viewer'],
            HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer'],
        ]);
        $declared = [];
        $agent->bindLongOperation(static function (string $what, float $seconds) use (&$declared): void {
            $declared[] = $what;
        });
        $portion = range(1, DbChangeLogEntries::MAX_WINDOW_ROWS);
        $entries->method('receiptEntries')->willReturnCallback(
            fn (int $receiptId, ?int $afterEntryId): ChangeLogReadCollection => $this->receiptRows($receiptId, match ($afterEntryId) {
                null => $receiptId === 41 ? $portion : [1],
                count($portion) => [count($portion) + 1],
                default => [],
            }),
        );
        $this->write($agent, 42);
        $agent->publishLiveWindows();
        self::assertSame([], $declared);

        $this->write($agent, 41);
        $agent->publishLiveWindows();

        self::assertSame(['publish journal receipt 41 to live windows'], $declared);
        self::assertSame([
            [ChangeLogFeedItemKind::RECEIPT, 42, true],
            [ChangeLogFeedItemKind::RECEIPT, 41, true],
        ], $windows->feed);
        self::assertSame([[1], [...$portion, count($portion) + 1]], $windows->history);
        self::assertSame([], $windows->frozen);
        self::assertSame([], $agent->errors);
    }

    public function testAFeedWindowCutToOneTableIsToldTheReceiptIsNewWhenALaterWriteFirstTouchesThatTable(): void
    {
        [$agent, , $entries] = $this->windowReceiver();
        $windows = $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_FEED => ['all-viewer', 'bot-viewer']]);
        $windows->queries['bot-viewer'] = new TableQueryDTO(filter: [HilosChangeLogFeedTable::FILTER_TABLE => 'bot']);
        $portions = [[501, 'setting'], [502, 'bot'], [503, 'bot']];
        $entries->method('receiptEntries')->willReturnCallback(
            function (int $receiptId, ?int $afterEntryId) use (&$portions): ChangeLogReadCollection {
                [$id, $table] = array_shift($portions);
                return $this->receiptRows($receiptId, [$id], $table);
            },
        );
        foreach (range(1, 3) as $tick) {
            $this->write($agent, 41);
            $agent->publishLiveWindows();
        }

        $created = [[ChangeLogFeedItemKind::RECEIPT, 41, true]];
        $updated = [[ChangeLogFeedItemKind::RECEIPT, 41, false]];
        self::assertSame([$created, $updated, $updated], $windows->built['all-viewer']);
        self::assertSame([$created, $created, $updated], $windows->built['bot-viewer']);
    }

    public function testTheRequestReachesAgeForTestAndTheReplyCarriesTheReceipts(): void
    {
        $monthsAgo = 2;
        $expected = $this->targetMonth($monthsAgo);
        $aged = [
            new ChangeLogAgedReceipt(11, 1789473600123, 4),
            new ChangeLogAgedReceipt(7, 1789473600000, 2),
        ];
        [$agent, $objects] = $this->age(new ChangeLogAgeCommandData([11, 7], $monthsAgo, false), $aged);

        $this->assertSame([[11, 7]], $objects->agedIds);
        $this->assertEquals([$expected], $objects->agedMonths);
        $this->assertSame([false], $objects->agedSplits);
        $this->assertCount(1, $agent->replies);
        $this->assertSame(CommandConstants::STATUS_OK, $agent->replies[0]->status);
        $this->assertSame('cid', $agent->replies[0]->correlationId);
        $month = $expected->format('Y-m');
        $this->assertSame([
            ChangeLogAgeCommandData::month => $month,
            ChangeLogAgeCommandData::changesMonth => $month,
            ChangeLogAgeCommandData::receipts => [
                [
                    ChangeLogAgeCommandData::id => 11,
                    ChangeLogAgeCommandData::createdAt => 1789473600123,
                    ChangeLogAgeCommandData::entries => 4,
                ],
                [
                    ChangeLogAgeCommandData::id => 7,
                    ChangeLogAgeCommandData::createdAt => 1789473600000,
                    ChangeLogAgeCommandData::entries => 2,
                ],
            ],
        ], $agent->replies[0]->payload);
    }

    public function testSplitPutsTheChangesInTheNextMonth(): void
    {
        $monthsAgo = 3;
        $expected = $this->targetMonth($monthsAgo);
        [$agent, $objects] = $this->age(
            new ChangeLogAgeCommandData([7], $monthsAgo, true),
            [new ChangeLogAgedReceipt(7, 1789473600000, 1)],
        );

        $this->assertSame([true], $objects->agedSplits);
        $this->assertEquals([$expected], $objects->agedMonths);
        $this->assertSame(CommandConstants::STATUS_OK, $agent->replies[0]->status);
        $this->assertSame($expected->format('Y-m'), $agent->replies[0]->payload[ChangeLogAgeCommandData::month]);
        $this->assertSame(
            $expected->modify('+1 month')->format('Y-m'),
            $agent->replies[0]->payload[ChangeLogAgeCommandData::changesMonth],
        );
    }

    public function testAValidationExceptionIsTheErrorReply(): void
    {
        [$agent, $objects] = $this->age(
            new ChangeLogAgeCommandData([7], 1, false),
            failure: new ValidationException('No journal receipt 7'),
        );

        $this->assertSame([[7]], $objects->agedIds);
        $this->assertCount(1, $agent->replies);
        $this->assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        $this->assertSame('No journal receipt 7', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testAnUnknownCommandIsAnError(): void
    {
        [$agent, $objects] = $this->receiver();
        $this->command($agent, new CommandRequestDTO('cid', CliCommands::BACKUP_TEST_AGE));

        $this->assertSame([], $objects->agedIds);
        $this->assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        $this->assertSame(
            'Unknown command: ' . CliCommands::BACKUP_TEST_AGE,
            $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    public function testAPayloadThatIsNotAnAgeRequestIsAnError(): void
    {
        [$agent, $objects] = $this->receiver();
        $this->command($agent, new CommandRequestDTO('cid', CliCommands::CHANGE_LOG_TEST_AGE));

        $this->assertSame([], $objects->agedIds);
        $this->assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
        $this->assertSame(
            'Change log age did not receive an age request',
            $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    /**
     * @param bool $unrelatedReply Whether a later pong stays buffered after the trigger delivery
     * @param bool $continuedReceipt Whether the daemon already sent a later commit of this receipt
     * @param ?DeliveryRefusal $refusal Terminal refusal from the daemon, or null for success
     */
    private function assertDeliveryPrecedesHistoryRead(
        bool $unrelatedReply = false,
        bool $continuedReceipt = false,
        ?DeliveryRefusal $refusal = null,
    ): void {
        $windows = $this->openWindows([HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ['history-viewer']]);
        $pending = '';
        $written = '';
        $reads = [];
        $writeAttempts = 0;
        $pass = 1;
        $firstKey = [7, '001'];
        $secondKey = [8, '002'];
        $reply = WorkerDaemonClient::encodeLine(new WorkerPongDTO());
        [$agent, $objects] = $this->forwardCustomTriggerRows(
            ChangeLogReadOwnerApp::class,
            [[ChangeLogEntry::record_key => $firstKey, ChangeLogEntry::mutation_type => 'update']],
            readOnWorker: static function () use (&$reads, &$written, &$pending, &$pass): never {
                $reads[] = [$written, $pending, $pass];
                throw new DatabaseException('journal read failed');
            },
            continuedTouches: $continuedReceipt
                ? [[ChangeLogEntry::record_key => $secondKey, ChangeLogEntry::mutation_type => 'update']]
                : null,
            runOnWorker: function (ChangeLogReceiverAgent $agent, AgentSignalData $source) use (
                &$pending, &$written, &$writeAttempts, &$pass, $unrelatedReply, $continuedReceipt, $refusal,
            ): void {
                $this->runDeliveryWorker(
                    $agent, $source, $pending, $written, $writeAttempts, $pass, $unrelatedReply, $continuedReceipt, $refusal,
                );
            },
        );

        self::assertSame(array_fill(0, $continuedReceipt ? 2 : 1, [41, 'business-writer']), $objects->writers);
        self::assertSame($continuedReceipt ? 3 : 2, $writeAttempts);
        self::assertSame($continuedReceipt ? 2 : 1, substr_count($written, HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS));
        self::assertStringContainsString(json_encode($firstKey, JSON_THROW_ON_ERROR), $written);
        if ($continuedReceipt) {
            self::assertStringContainsString(json_encode($secondKey, JSON_THROW_ON_ERROR), $written);
        }
        self::assertStringEndsWith("\n", $written);
        if ($unrelatedReply) {
            self::assertSame($reply, $pending);
        } else {
            self::assertSame('', $pending);
        }
        self::assertSame([[$written, $pending, $continuedReceipt ? 6 : 4]], $reads);
        self::assertSame([['history-viewer', 'journal read failed']], $windows->frozen);
        self::assertSame(['Cannot publish journal receipt 41 to live windows: journal read failed'], $agent->errors);
    }

    /**
     * @param ChangeLogReceiverAgent $agent Journal agent using the real signal router
     * @param AgentSignalData $source Committed source write, reused for the continuation
     * @param string $pending Bytes the socket has yet to accept
     * @param string $written Bytes the socket accepted
     * @param int $writeAttempts Attempts to write a trigger delivery
     * @param int $pass Current worker pass, starting with the first dispatch
     * @param bool $unrelatedReply Whether to add a later pong
     * @param bool $continuedReceipt Whether to receive a second trigger frame
     * @param ?DeliveryRefusal $refusal Terminal refusal from the daemon, or null for success
     */
    private function runDeliveryWorker(
        ChangeLogReceiverAgent $agent,
        AgentSignalData $source,
        string &$pending,
        string &$written,
        int &$writeAttempts,
        int &$pass,
        bool $unrelatedReply,
        bool $continuedReceipt,
        ?DeliveryRefusal $refusal,
    ): void {
        $client = $this->createMock(WorkerDaemonClient::class);
        $client->method('isConnected')->willReturn(true);
        $client->method('hasPendingWrite')->willReturnCallback(static function () use (&$pending): bool {
            return $pending !== '';
        });
        $client->method('send')->willReturnCallback(static function (WorkerDTO $frame) use (&$pending): void {
            $pending .= WorkerDaemonClient::encodeLine($frame);
        });
        $client->method('sendEncodedLine')->willReturnCallback(static function (string $line) use (&$pending): void {
            $pending .= $line;
        });
        $client->method('write')->willReturnCallback(static function () use (&$pending, &$written, &$writeAttempts, $unrelatedReply): void {
            if ($pending === '' || ($unrelatedReply && $writeAttempts === 2)) {
                return;
            }
            // First only a prefix, then exactly the rest of the trigger frame, leaving any later reply buffered.
            $bytes = ++$writeAttempts === 1 ? 1 : strpos($pending, "\n") + 1;
            $written .= substr($pending, 0, $bytes);
            $pending = substr($pending, $bytes);
        });

        $incoming = [];
        $client->method('getNextMessage')->willReturnCallback(static function () use (&$incoming): ?WorkerDTO {
            return array_shift($incoming);
        });
        $client->method('read')->willReturnCallback(static function () use (
            &$incoming, &$pass, &$written, $agent, $source, $unrelatedReply, $continuedReceipt, $refusal,
        ): void {
            if ($pass === 2 && $unrelatedReply) {
                $incoming[] = new WorkerPingDTO();
            }
            if ($pass === 4 || ($pass === 6 && $continuedReceipt)) {
                $lines = explode("\n", trim($written));
                $sent = WorkerAgentMessageDTO::fromArray(json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR));
                self::assertNotNull($sent->sendId);
                self::assertTrue($sent->reportDone);
                $incoming[] = new DaemonAgentSignalOutcomeDTO(
                    $agent->getId(),
                    $sent->signal->signalName->getName(),
                    ChangeLogReadOwnerAgent::AGENT_TYPE,
                    $sent->sendId,
                    $refusal === null ? DeliveryOutcome::Done : DeliveryOutcome::Refused,
                    $refusal,
                );
            }
            if ($pass === 4 && $continuedReceipt) {
                $incoming[] = new DaemonAgentMessageDTO($agent->getId(), new SignalDTO(
                    new SignalSource(SignalSource::AGENT),
                    new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED),
                    $source,
                ));
            }
        });

        $roster = $this->getMockBuilder(AgentManager::class)->onlyMethods(['createAgent'])->getMock();
        $roster->addAgent($agent->getId(), $agent);
        $worker = $this->getMockBuilder(WorkerManager::class)->disableOriginalConstructor()
            ->onlyMethods([
                'createSignalRouter', 'createAgentManager', 'connectToDaemon', 'setupSignalHandlers',
                'setupErrorHandling', 'sleepWithPreciseTiming', 'waitTime', 'cleanup', 'createPageSignalRouter',
            ])->getMock();
        $worker->method('createSignalRouter')->willReturn(Hilos::$sr);
        $worker->method('createAgentManager')->willReturn($roster);
        $worker->method('createPageSignalRouter')->willReturn($this->createStub(PageSignalRouter::class));
        $worker->__construct(1);
        $worker->method('waitTime')->willReturn(1.0);
        $worker->method('connectToDaemon')->willReturnCallback(static function () use ($worker, $client): void {
            new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $client);
        });
        $worker->method('sleepWithPreciseTiming')->willReturnCallback(static function () use (&$pass, $worker): void {
            if (++$pass === 7) {
                new ReflectionProperty(WorkerManager::class, 'shouldExit')->setValue($worker, true);
            }
        });
        try {
            $worker->run();
        } finally {
            $wake = new ReflectionProperty(WorkerManager::class, 'rtPassWake')->getValue($worker);
            RtRowArena::process()->unbindPassWake($wake);
            SourceInterestRegistry::readsWhatItMounts();
            ExecutionContext::clear();
        }

    }

    /**
     * @param class-string<Hilos> $app Topology declaring the affected collection's owner, if any
     * @param list<array{record_key: list<int|string>, mutation_type: string}> $touches Receipt rows for the affected table
     * @param ?string $writerAgentId Original writer carried by the trigger frame
     * @param ?DatabaseException $failure Failure returned by the writer update
     * @param ?DatabaseException $journalFailure Failure returned by the live windows' journal read
     * @param ?Closure(): ChangeLogReadCollection $readOnWorker Live read when the delivery uses the worker router
     * @param ?list<array{record_key: list<int|string>, mutation_type: string}> $continuedTouches Rows returned for a later commit
     * @param ?Closure(ChangeLogReceiverAgent, AgentSignalData): void $runOnWorker Runs the worker while the trigger catalog is installed
     * @param ?DatabaseException $touchesFailure Failure thrown by the forwarding journal read
     * @return array{ChangeLogReceiverAgent, ChangeLogReceiverObjects} Agent and recording ORM door
     */
    private function forwardCustomTriggerRows(
        string $app,
        array $touches,
        ?string $writerAgentId = 'business-writer',
        ?DatabaseException $failure = null,
        ?DatabaseException $journalFailure = null,
        ?Closure $readOnWorker = null,
        ?array $continuedTouches = null,
        ?Closure $runOnWorker = null,
        ?DatabaseException $touchesFailure = null,
    ): array {
        $triggerSource = new TriggerSourceState();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $databaseProperties = [];
        foreach ([
            'configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand',
            'transactionIndex', 'sessionNumbers',
        ] as $property) {
            $reflection = new ReflectionProperty(Database::class, $property);
            $databaseProperties[] = [$reflection, $reflection->getValue()];
        }

        [$agent, $objects] = $this->receiver();
        $objects->failure = $failure;
        $entries = $this->createMock(DbChangeLogEntries::class);
        $touchReads = $continuedTouches === null ? [$touches] : [$touches, $continuedTouches];
        $entries->expects(self::exactly(count($touchReads)))->method('receiptTouches')
            ->with(41, [ChangeLogReadProjectEntity::_table])
            ->willReturnCallback(static function () use (&$touchReads, $touchesFailure): array {
                if ($touchesFailure !== null) {
                    throw $touchesFailure;
                }
                $rows = array_shift($touchReads);
                return [
                    DbChangeLogEntries::HAS_TARGET_ENTRIES => $rows !== [],
                    DbChangeLogEntries::ROWS_BY_TABLE => $rows === [] ? [] : [ChangeLogReadProjectEntity::_table => $rows],
                ];
            });
        if ($journalFailure !== null) {
            $entries->method('receiptEntries')->willThrowException($journalFailure);
        }
        if ($readOnWorker !== null) {
            $agent->sendThroughRouter = true;
            $agent->resetSentSignals(Hilos::$sr->firstAvailableAgentSendId());
            $entries->method('receiptEntries')->willReturnCallback($readOnWorker);
        }
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([
            [HilosDbContext::changeLogEntries, $entries],
            [HilosDbContext::changeLogReceipts, Hilos::$db->changeLogReceipts],
        ]);
        $db->method('getMountedEntities')->willReturn([
            'project_source' => ChangeLogReadSourceEntity::class,
            'project_journaled' => ChangeLogReadProjectEntity::class,
        ]);

        try {
            $appClass->setValue(null, $app);
            Hilos::$db = $db;
            Database::configure(database: 'trigger_delivery_fixture');
            JournalTriggerFiles::setPath(__DIR__);
            CustomTriggerWriteColumnSource::publish([new CustomTriggerFile(
                'inventory_recount',
                0,
                false,
                'fixture statement',
                ChangeLogReadSourceEntity::_table,
                'AFTER',
                CustomTriggerFiredSignalData::INSERT,
                new CustomTriggerHeader([ChangeLogReadProjectEntity::_table => ['count']], [], []),
            )]);
            $source = new AgentSignalData(new CustomTriggerFiredSignalData(
                'project_source',
                CustomTriggerFiredSignalData::INSERT,
                41,
                $writerAgentId,
            ));
            $forward = static fn () => $agent->onSignalAgent(
                $source, 'transport-source', HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED,
            );
            if ($touchesFailure !== null) {
                try {
                    ExecutionContext::run(new ExecutionFrame($agent->getId()), $forward);
                    self::fail('The forwarding journal read must throw');
                } catch (DatabaseException $caught) {
                    self::assertSame($touchesFailure, $caught);
                }
            } else {
                ExecutionContext::run(new ExecutionFrame($agent->getId()), $forward);
            }
            $runOnWorker?->__invoke($agent, $source);

            return [$agent, $objects];
        } finally {
            foreach ($databaseProperties as [$property, $value]) {
                $property->setValue(null, $value);
            }
            $triggerSource->restore();
            $appClass->setValue(null, $previousApp);
        }
    }

    /**
     * @param list<ChangeLogAgedReceipt> $aged Rows the recording door returns
     * @return array{ChangeLogReceiverAgent, ChangeLogReceiverObjects} Agent and the door it called
     */
    private function age(ChangeLogAgeCommandData $request, array $aged = [], ?ValidationException $failure = null): array
    {
        [$agent, $objects] = $this->receiver();
        $objects->agedResult = $aged;
        $objects->ageFailure = $failure;
        $this->command($agent, new CommandRequestDTO(
            'cid',
            CliCommands::CHANGE_LOG_TEST_AGE,
            $request->toArray(),
            parsedPayload: $request,
        ));

        return [$agent, $objects];
    }

    /** Sends one command inside the agent's own execution frame. */
    private function command(ChangeLogReceiverAgent $agent, CommandRequestDTO $request): void
    {
        ExecutionContext::run(new ExecutionFrame($agent->getId()), static function () use ($agent, $request): void {
            $agent->onSignalCommand($request, 'source', $request->command);
        });
    }

    /** First instant of the UTC month that is $monthsAgo months before the current one. */
    private function targetMonth(int $monthsAgo): DateTimeImmutable
    {
        $nowMs = TimeHelper::nowMs();
        $instant = DateTimeImmutable::createFromFormat(
            'U.v',
            sprintf(
                '%d.%03d',
                intdiv($nowMs, TimeConstants::MS_PER_SECOND),
                $nowMs % TimeConstants::MS_PER_SECOND,
            ),
        );
        $this->assertInstanceOf(DateTimeImmutable::class, $instant);

        return $instant->setTimezone(new DateTimeZone(TimeConstants::UTC_TIME_ZONE))
            ->modify('first day of this month')
            ->setTime(0, 0)
            ->modify('-' . $monthsAgo . ' months');
    }

    /** @return array{ChangeLogReceiverAgent, ChangeLogReceiverObjects, DbChangeLogEntries&MockObject} Agent, ORM door and journal reads */
    private function windowReceiver(): array
    {
        [$agent, $objects] = $this->receiver();
        $entries = $this->createMock(DbChangeLogEntries::class);
        $context = Hilos::$db;
        self::assertInstanceOf(ChangeLogReadMetadataContext::class, $context);
        $context->mountEntries($entries);

        return [$agent, $objects, $entries];
    }

    /**
     * Serves the pages from a router stub and records every publication, building it against table doubles.
     *
     * @param array<string, list<string>> $acceptKeys Connections per page this worker serves
     * @return ChangeLogLiveWindowsRecorder Open pages, publications and what each build read
     */
    private function openWindows(array $acceptKeys): ChangeLogLiveWindowsRecorder
    {
        $windows = new ChangeLogLiveWindowsRecorder();
        $windows->acceptKeys = $acceptKeys;
        $router = $this->getMockBuilder(SignalRouter::class)->onlyMethods(['getAcceptKeysForPage'])->getMock();
        $router->method('getAcceptKeysForPage')
            ->willReturnCallback(static fn (string $page): array => $windows->acceptKeys[$page] ?? []);
        Hilos::$sr = $router;

        $feed = $this->createStub(HilosChangeLogFeedTable::class);
        $feed->method('publicationMutations')->willReturnCallback(
            static function (ChangeLogFeedItemKind $kind, int $id, bool $first) use ($windows): array {
                $windows->feed[] = [$kind, $id, $first];
                return [[$kind, $id, $first]];
            },
        );
        $history = $this->createStub(HilosChangeLogHistoryTable::class);
        $history->method('publicationMutations')->willReturnCallback(
            static function (array $entryIds) use ($windows): array {
                $windows->history[] = $entryIds;
                return [];
            },
        );
        $browser = $this->createStub(BrowserContext::class);
        $browser->method('publishTableMutations')->willReturnCallback(
            static function (string $page, string $acceptKey, string $tableKey, Closure $build) use ($windows, $feed, $history): void {
                $windows->published[] = [$page, $acceptKey, $tableKey];
                // The door freezes the window its build failed for, and nothing leaves it.
                try {
                    $windows->built[$acceptKey][] = $build(
                        $tableKey === HilosChangeLogFeedTable::TABLE ? $feed : $history,
                        $windows->queries[$acceptKey] ?? new TableQueryDTO(),
                    );
                } catch (Throwable $failure) {
                    $windows->frozen[] = [$acceptKey, $failure->getMessage()];
                }
            },
        );
        Hilos::$browser = $browser;

        return $windows;
    }

    /**
     * @param int $receiptId Receipt the rows were written under
     * @param list<int> $entryIds Journal row numbers in source order
     * @param string $table Journaled table the rows changed
     * @return ChangeLogReadCollection<SectionChangeLogEntry> One portion of the receipt's rows
     */
    private function receiptRows(int $receiptId, array $entryIds, string $table = ChangeLogReadProjectEntity::_table): ChangeLogReadCollection
    {
        return ChangeLogReadCollection::fromArray(array_map(
            static fn (int $id): SectionChangeLogEntry => new SectionChangeLogEntry(
                $id, 1789473600000, $receiptId, $table, [7], 'update', [],
            ),
            $entryIds,
        ));
    }

    /**
     * @param ChangeLogReceiverAgent $agent Journal agent
     * @param int $receiptId Receipt of the committed write
     */
    private function write(ChangeLogReceiverAgent $agent, int $receiptId): void
    {
        $agent->onSignalDbSyncUpdated(
            new DbSyncUpdatedSignalData(HilosDbContext::users, '7', [], receiptId: $receiptId, writerAgentId: null),
            'source', SignalConstants::DB_SYNC_UPDATED,
        );
    }

    /** @return array{ChangeLogReceiverAgent, ChangeLogReceiverObjects} Real agent and recording ORM door */
    private function receiver(): array
    {
        $context = new ChangeLogReadMetadataContext();
        $context->mount(HilosDbContext::users, ObjectUsers::initEmpty());
        $context->mount('project_journaled', ChangeLogReadProjectObjects::initEmpty());
        $objects = ChangeLogReceiverObjects::initEmpty();
        $receipts = DbChangeLogReceipts::forMigration();
        $receipts->setObjectCollection($objects);
        $context->mount(HilosDbContext::changeLogReceipts, $objects);
        $context->mountReceipts($receipts);
        Hilos::$db = $context;
        $agent = new ChangeLogReceiverAgent();
        OwnershipDeclaration::claimDb($agent::class, $agent->getId());

        return [$agent, $objects];
    }

}

abstract class ChangeLogReadParentAgent extends AbstractAgent
{
    public const array READS_DB = ['parent_read'];
}

abstract class ChangeLogReadReplacementAgent extends ChangeLogReadParentAgent
{
    public const array READS_DB = ['replacement_read'];
}

abstract class ChangeLogReadExtendedAgent extends ChangeLogReadParentAgent
{
    public const array READS_DB = [...parent::READS_DB, 'extra_read'];
}

abstract class ChangeLogReadExtendedJournalAgent extends AbstractHilosChangeLogAgent
{
    public const array READS_DB = [...parent::READS_DB, 'extra_read', HilosDbContext::users, HilosDbContext::users];
}

/** Empty object collections provide only the mounted Entity metadata. */
final class ChangeLogReadMetadataContext extends HilosDbContext
{
    /** Mounts no production data or connections. */
    public function configure(): void
    {
    }

    /**
     * @param string $key Actual project mount key
     * @param Objects $objects Empty object collection
     */
    public function mount(string $key, Objects $objects): void
    {
        $this->_objectCollections[$key] = $objects;
    }

    /** @param DbChangeLogReceipts $receipts View over the recording ORM collection */
    public function mountReceipts(DbChangeLogReceipts $receipts): void
    {
        $this->_dbItemCollections[self::changeLogReceipts] = $receipts;
    }

    /** @param DbChangeLogEntries $entries Journal reads the live windows make */
    public function mountEntries(DbChangeLogEntries $entries): void
    {
        $this->_dbItemCollections[self::changeLogEntries] = $entries;
    }
}

/** What the journal agent's live windows published, and what each publication read for its rows. */
final class ChangeLogLiveWindowsRecorder
{
    /** @var array<string, list<string>> Connections per page the worker serves; a test may open a page later */
    public array $acceptKeys = [];

    /** @var list<array{string, string, string}> Page, connection and table of every publication */
    public array $published = [];

    /** @var list<array{ChangeLogFeedItemKind, int, bool}> Every feed row a publication read */
    public array $feed = [];

    /** @var list<list<int>> Journal rows every history publication read */
    public array $history = [];

    /** @var array<string, TableQueryDTO> Window query per connection; a connection without one shows the whole set */
    public array $queries = [];

    /** @var array<string, list<list<mixed>>> What each build gave its window, per connection */
    public array $built = [];

    /** @var list<array{string, string}> Connection and failure of every window the door froze */
    public array $frozen = [];
}

final class ChangeLogReadProjectEntity extends Entity
{
    public const string _table = 'unit_project_journaled';
    public const bool _journaled = true;
}

final class ChangeLogReadSourceEntity extends Entity
{
    public const string _table = 'unit_project_source';
}

abstract class ChangeLogReadOwnerApp extends Hilos
{
    public const array AGENTS = [ChangeLogReadOwnerAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => ChangeLogReadOwnerAgent::class]];
}

abstract class ChangeLogReadOwnerAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'inventory_owner';
    public const array OWNS_DB = ['project_journaled' => [TruthSourceOperation::Update]];
}

final class ChangeLogReadProjectObject extends Object_
{
    public const string ENTITY_CLASS = ChangeLogReadProjectEntity::class;
}

/** @extends Objects<ChangeLogReadProjectObject> */
final class ChangeLogReadProjectObjects extends Objects
{
    public const string OBJECT_CLASS = ChangeLogReadProjectObject::class;
}

/** Keeps the production callbacks and records only their logger output. */
final class ChangeLogReceiverAgent extends AbstractHilosChangeLogAgent
{
    /** @var list<string> Failures contained by the attribution boundary */
    public array $errors = [];

    /** @var list<CommandReplyDTO> Replies the command handler sent */
    public array $replies = [];

    /** @var list<array{string, SignalDataInterface}> Signals sent by the journal agent */
    public array $outgoing = [];

    public bool $sendThroughRouter = false;

    /** @param CommandReplyDTO $reply Reply the handler built */
    public function replyToCommand(CommandReplyDTO $reply): void
    {
        $this->replies[] = $reply;
    }

    /**
     * @param string $signalName Name selected by the sender
     * @param SignalDataInterface $data Inner payload delivered to the owner
     * @param ?string $commandAttemptId Parking identity explicitly passed by the sender
     * @return int Send number for the captured signal
     */
    public function sendToAgent(string $signalName, SignalDataInterface $data, ?string $commandAttemptId = null): int
    {
        $this->outgoing[] = [$signalName, $data];
        if ($this->sendThroughRouter) {
            return parent::sendToAgent($signalName, $data, $commandAttemptId);
        }
        return count($this->outgoing);
    }

    /** @param string $message Attribution diagnostic */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

/** The normal collection action reaches this recording object door without SQL. */
final class ChangeLogReceiverObjects extends ObjectChangeLogReceipts
{
    /** @var list<array{int, string}> Delivered receipt and original writer */
    public array $writers = [];

    public ?DatabaseException $failure = null;

    /** @var list<list<int>> Receipt ids each ageForTest call received */
    public array $agedIds = [];

    /** @var list<DateTimeImmutable> Target month each ageForTest call received */
    public array $agedMonths = [];

    /** @var list<bool> Split flag each ageForTest call received */
    public array $agedSplits = [];

    /** @var list<ChangeLogAgedReceipt> Rows the next successful call returns */
    public array $agedResult = [];

    public ?ValidationException $ageFailure = null;

    /**
     * @param int $receiptId Receipt carried by the fact
     * @param string $writerAgentId Writer carried by the fact
     */
    public function recordWriter(int $receiptId, string $writerAgentId): void
    {
        $this->writers[] = [$receiptId, $writerAgentId];
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    /**
     * @param array<mixed> $receiptIds Receipt ids in request order
     * @param DateTimeImmutable $month First instant of the target month
     * @param bool $split Split flag from the command
     * @return ChangeLogAgedReceipts Canned rows, in the order the test stored
     */
    public function ageForTest(array $receiptIds, DateTimeImmutable $month, bool $split): ChangeLogAgedReceipts
    {
        $this->agedIds[] = $receiptIds;
        $this->agedMonths[] = $month;
        $this->agedSplits[] = $split;
        if ($this->ageFailure !== null) {
            throw $this->ageFailure;
        }

        return ChangeLogAgedReceipts::fromArray($this->agedResult);
    }
}
