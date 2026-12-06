<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipt;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipts;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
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
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Fixtures\TriggerSourceState;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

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

    private ?EnvAccessor $previousEnv = null;

    /** @var string|false APP_ENV the suite runs under, put back so this file does not decide what the next one reads */
    private string|false $previousAppEnv = false;

    /** Saves the facade without initializing it, under a non-production APP_ENV the aging gate admits. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        Hilos::$db = null;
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
     * @param class-string<Hilos> $app Topology declaring the affected collection's owner, if any
     * @param list<array{record_key: list<int|string>, mutation_type: string}> $touches Receipt rows for the affected table
     * @param ?string $writerAgentId Original writer carried by the trigger frame
     * @param ?DatabaseException $failure Failure returned by the writer update
     * @return array{ChangeLogReceiverAgent, ChangeLogReceiverObjects} Agent and recording ORM door
     */
    private function forwardCustomTriggerRows(
        string $app,
        array $touches,
        ?string $writerAgentId = 'business-writer',
        ?DatabaseException $failure = null,
    ): array {
        $triggerSource = new TriggerSourceState();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $databaseProperties = [];
        foreach ([
            'configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand',
            'transactionIndex', 'transactionSessions',
        ] as $property) {
            $reflection = new ReflectionProperty(Database::class, $property);
            $databaseProperties[] = [$reflection, $reflection->getValue()];
        }

        [$agent, $objects] = $this->receiver();
        $objects->failure = $failure;
        $entries = $this->createMock(DbChangeLogEntries::class);
        $entries->expects(self::once())->method('receiptTouches')
            ->with(41, [ChangeLogReadProjectEntity::_table])
            ->willReturn([
                DbChangeLogEntries::HAS_TARGET_ENTRIES => $touches !== [],
                DbChangeLogEntries::ROWS_BY_TABLE => $touches === [] ? [] : [ChangeLogReadProjectEntity::_table => $touches],
            ]);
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
            ExecutionContext::run(new ExecutionFrame($agent->getId()), static fn () => $agent->onSignalAgent(
                $source, 'transport-source', HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED,
            ));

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
