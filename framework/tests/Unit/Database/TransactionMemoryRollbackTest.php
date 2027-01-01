<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\OutboundRtSyncSubscriber;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\Transaction\MemoryRollbackFailedException;
use Hilos\Database\Exception\Transaction\TransactionLeftOpenException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowPage;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtMembershipVersion;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtSnapshotRead;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Snapshot\RtPreparedIdentity;
use Hilos\Runtime\Snapshot\RtPreparedRow;
use Hilos\Runtime\Snapshot\RtSnapshotExport;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtVersionStore;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\RtActions;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Tests\Fixtures\TriggerSourceState;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

/**
 * Unit tests for the memory of a process going back with the database (HIL-1165).
 *
 * MySQL takes back only its own rows. What this process read or wrote in the meantime - the
 * object of a row, the rows a collection holds - stayed as the failed work left it, so every
 * reader after it saw what the table never kept. Now every write door leaves a step on the open
 * transaction level, and a rollback runs the steps backwards: the object goes back to what was
 * last saved, tied to its row, the collection holds again what it held, and rows read inside the
 * transaction are forgotten. The mirrors hear what the rollback put back; the reactions never
 * hear what they were never told.
 *
 * The object of a row has a door of its own outside any transaction too: a revert, and a save the
 * table refused, put it back to what was last saved, in the same entity instance, and the next
 * save writes the difference rather than inserting a row the table already holds.
 *
 * The runtime is covered by the same transaction: a state added, removed, wiped or edited goes
 * back with it, and its frames to the other processes leave only at the commit, as the frames
 * of the rows do.
 *
 * Nothing here needs a database: the MySQL part of a transaction opens only at its first query,
 * the entity fixture reports its writes without making them and can be told to refuse them, and
 * a static table stands in for what the collection reads.
 */
final class TransactionMemoryRollbackTest extends TestCase
{
    use IsolatedTestTimeLimit;

    private const string AGENT = 'unit-transaction-memory-rollback-host';

    private ?SignalRouter $previousSignalRouter = null;

    private ?DbContext $previousDb = null;

    private ?RtContext $previousRt = null;

    /** @var array<string, mixed> Private Database configuration restored after memory-only cases */
    private array $previousDatabaseConfiguration = [];

    private MemoryRollbackMirror $mirror;

    private MemoryRollbackReaction $reaction;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand',
            'currentIndex', 'transactionIndex', 'sessionNumbers'] as $property) {
            $reflection = new ReflectionProperty(Database::class, $property);
            $this->previousDatabaseConfiguration[$property] = $reflection->getValue();
            $reflection->setValue(null, match ($property) {
                'currentIndex' => 0,
                'transactionIndex' => null,
                default => [],
            });
        }
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        $this->mirror = new MemoryRollbackMirror();
        $this->reaction = new MemoryRollbackReaction();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe($this->mirror);
        SourceChangeBus::subscribe($this->reaction);
        SourceChangeBus::subscribe(new OutboundRtSyncSubscriber());
        MemoryRollbackEntity::$writes = [];
        MemoryRollbackEntity::$refuseWrites = false;
        MemoryRollbackEntity::$table = [];
        TruthSourceRegistry::register(MemoryRollbackObjects::COLLECTION_KEY, TruthSourceKeys::all(), self::AGENT);
        RtTruthSourceRegistry::register(MemoryRollbackRtContext::COLLECTION, TruthSourceKeys::all(), self::AGENT);
    }

    protected function tearDown(): void
    {
        Database::handlerEnd();
        TruthSourceRegistry::unregister(MemoryRollbackObjects::COLLECTION_KEY, self::AGENT);
        RtTruthSourceRegistry::unregister(MemoryRollbackRtContext::COLLECTION, self::AGENT);
        SourceChangeBus::reset();
        Hilos::$rt = $this->previousRt;
        Hilos::$db = $this->previousDb;
        Hilos::$sr = $this->previousSignalRouter;
        foreach ($this->previousDatabaseConfiguration as $property => $value) {
            new ReflectionProperty(Database::class, $property)->setValue(null, $value);
        }

        parent::tearDown();
    }

    /** A process-local driver can keep the outer commit pending after two different savepoint outcomes. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testThePhysicalCommitReceivesOnlyReleasedCatalogWritesInOrder(): void
    {
        $history = CatalogHistoryConnectionTest::mountClaimed();
        Database::transactionStartNestable();
        $attempt = $history->actions->open(CatalogHistoryConnectionTest::runRequest(), 100, CatalogHistoryConnectionTest::FIXTURE_HOLDER);
        Database::transactionStartNestable();
        self::assertTrue($attempt->actions->recordSources(new CatalogSourceVersions('48', null), CatalogHistoryConnectionTest::FIXTURE_HOLDER));
        Database::transactionRollback();
        self::assertNull($attempt->cldrVersion);
        Database::transactionStartNestable();
        self::assertTrue($attempt->actions->recordSources(new CatalogSourceVersions('49', null), CatalogHistoryConnectionTest::FIXTURE_HOLDER));
        Database::transactionCommit();
        self::assertSame('49', $attempt->cldrVersion);
        self::assertSame([], $this->reaction->seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(['claim'], array_column(CatalogHistoryConnectionTest::$writes, 'kind'));
        self::assertSame(0, CatalogHistoryConnectionTest::$commits);
        self::assertTrue($attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, CatalogHistoryConnectionTest::FIXTURE_HOLDER));
        CatalogHistoryConnectionTest::$loseCommit = true;
        try {
            Database::transactionCommit();
            self::fail('The outer commit lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertFalse(Database::hasOpenTransactions());
        self::assertNull($attempt->id);
        self::assertNull($attempt->cldrVersion);
        self::assertNull($attempt->finishedAt);
        self::assertSame(['open', 'sources', 'finish'], array_column($pending->writes, 'kind'));
        self::assertSame([2, 3, 4], array_column($pending->writes, 'id'));
        self::assertSame('49', $pending->writes[1]->values['cldr_version']);
        self::assertSame([1, 2, 3, 4], array_keys(CatalogHistoryConnectionTest::$committingWrites));
        self::assertSame('49', CatalogHistoryConnectionTest::$committingRow['cldr_version']);
        self::assertSame(200, CatalogHistoryConnectionTest::$committingRow['finished_at']);
        self::assertSame([], $this->reaction->seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        CatalogHistoryConnectionTest::$writes = CatalogHistoryConnectionTest::$committingWrites;
        CatalogHistoryConnectionTest::$row = CatalogHistoryConnectionTest::$committingRow;
        self::assertTrue($pending->isCommitted());
        self::assertTrue($pending->isCommitted());
        self::assertSame(1, CatalogHistoryConnectionTest::$commits);
        self::assertSame(200, $attempt->finishedAt);
        self::assertSame($attempt->getObject(), $history[1]->getObject());
        self::assertSame([TableMutationType::Create, TableMutationType::Update, TableMutationType::Update],
            array_column($this->reaction->seen, 0));
        self::assertSame(['cldr_version' => '49'], $this->reaction->seen[1][2]);
        self::assertSame(200, $this->reaction->seen[2][2]['finished_at']);
        self::assertInstanceOf(DbSyncCreatedSignalData::class, Hilos::$sr->getNextQueuedSignal()->data);
        self::assertSame(['cldr_version' => '49'], Hilos::$sr->getNextQueuedSignal()->data->row);
        self::assertSame(200, Hilos::$sr->getNextQueuedSignal()->data->row['finished_at']);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The isolated driver refuses only the witness, after the history mutation and mirror updates. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCatchingAConflictCannotCommitAnEarlierPairOrLeaveTheConnectionFailed(): void
    {
        $history = CatalogHistoryConnectionTest::mountClaimed();
        $called = [];
        foreach ([false, true] as $callback) {
            $body = static function () use ($history, &$called, &$held): void {
                $held = $history->actions->open(CatalogHistoryConnectionTest::runRequest(), 100, CatalogHistoryConnectionTest::FIXTURE_HOLDER);
                Database::afterCommit(static function () use (&$called): void {
                    $called[] = 'released';
                });
                Database::onRollback(static function () use (&$called): void {
                    $called[] = 'undo';
                });
                CatalogHistoryConnectionTest::$witnessError = DuplicateEntryException::MYSQL_ERROR_CODE;
                try {
                    $held->actions->recordSources(new CatalogSourceVersions('48', null), CatalogHistoryConnectionTest::FIXTURE_HOLDER);
                    self::fail('The second position is unavailable.');
                } catch (DuplicateEntryException) {
                    self::assertSame('48', $held->cldrVersion);
                } finally {
                    CatalogHistoryConnectionTest::$witnessError = null;
                }
                try {
                    Database::sql('SELECT 1');
                    self::fail('A new statement must not reach a session that may have aborted the transaction.');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertStringContainsString('until the catalog history transaction rolls back', $failure->getMessage());
                }
            };
            try {
                if ($callback) {
                    Database::transaction(DatabaseNames::PRIMARY, $body);
                } else {
                    Database::transactionStart();
                    $body();
                    Database::transactionCommit();
                }
                self::fail('The incomplete transaction was allowed to commit.');
            } catch (TransactionNotOpenException $failure) {
                self::assertStringContainsString('required rollback', $failure->getMessage());
            }
            self::assertFalse(Database::hasOpenTransactions());
            self::assertNull($held->id);
            self::assertNull($held->cldrVersion);
            self::assertNull(CatalogHistoryConnectionTest::$row);
            self::assertSame(['claim'], array_column(CatalogHistoryConnectionTest::$writes, 'kind'));
            self::assertSame(0, CatalogHistoryConnectionTest::$commits);
        }
        self::assertSame(2, CatalogHistoryConnectionTest::$rollbacks);
        self::assertSame(['undo', 'undo'], $called);

        Database::transactionStartNestable();
        $first = $history->actions->open(CatalogHistoryConnectionTest::runRequest(), 100, CatalogHistoryConnectionTest::FIXTURE_HOLDER);
        Database::transactionStartNestable();
        try {
            ExecutionContext::run(
                new ExecutionFrame(agentId: 'other-test-writer'),
                static fn () => $first->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, CatalogHistoryConnectionTest::FIXTURE_HOLDER),
            );
            self::fail('The other writer lacks the item grant.');
        } catch (WriteNotAllowedException) {
            Database::transactionRollback();
        }
        try {
            Database::transactionCommit();
            self::fail('The parent cannot commit after a refused child write.');
        } catch (TransactionNotOpenException) {
            self::assertSame(0, CatalogHistoryConnectionTest::$commits);
            self::assertNull($first->id);
            self::assertNull(CatalogHistoryConnectionTest::$row);
            self::assertFalse(Database::hasOpenTransactions());
        }

        self::assertSame([], $this->reaction->seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $next = $history->actions->open(CatalogHistoryConnectionTest::runRequest(), 100, CatalogHistoryConnectionTest::FIXTURE_HOLDER);
        self::assertSame($next->id, CatalogHistoryConnectionTest::$writes[2]['history_id']);
        self::assertSame(1, CatalogHistoryConnectionTest::$commits);
        self::assertSame([TableMutationType::Create], array_column($this->reaction->seen, 0));
        self::assertInstanceOf(DbSyncCreatedSignalData::class, Hilos::$sr->getNextQueuedSignal()->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The isolated driver separates the lost primary session from an independent callback on another connection. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPendingCatalogCommitDoesNotReplayOtherConnectionWorkOrCallbacks(): void
    {
        $history = CatalogHistoryConnectionTest::mountClaimed();
        Database::configure(index: 2, database: 'memory_archive');
        Database::registerDatabase('archive', 2);
        Database::useConnection(2);
        $calls = [];
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($history, &$calls): void {
                $calls[] = 'primary';
                $history->actions->open(CatalogHistoryConnectionTest::runRequest(), 100, CatalogHistoryConnectionTest::FIXTURE_HOLDER);
                Database::afterCommit(static function () use (&$calls): void {
                    $calls[] = 'primary reaction';
                });
                Database::transaction('archive', static function () use (&$calls): void {
                    $calls[] = 'archive';
                    Database::afterCommit(static function () use (&$calls): void {
                        $calls[] = 'archive reaction';
                    });
                });
                CatalogHistoryConnectionTest::$loseCommit = true;
            });
            self::fail('The primary commit lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::assertSame(2, Database::getCurrentIndex());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNull($pending->isCommitted());
        CatalogHistoryConnectionTest::$row = CatalogHistoryConnectionTest::$committingRow;
        CatalogHistoryConnectionTest::$writes = CatalogHistoryConnectionTest::$committingWrites;
        self::assertTrue($pending->isCommitted());
        self::assertTrue($pending->isCommitted());
        self::assertSame(['primary', 'archive', 'archive reaction'], $calls);
        self::assertSame(2, Database::getCurrentIndex());
        self::assertSame([TableMutationType::Create], array_column($this->reaction->seen, 0));
        self::assertInstanceOf(DbSyncCreatedSignalData::class, Hilos::$sr->getNextQueuedSignal()->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** Even an observer registered before any RT write sees the entire committed revision prefix. */
    public function testPreparedRuntimeRootInstallsBeforeEveryObserverAndIncludesBothWrites(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        $store->retainChanges();
        $seen = [];
        Database::transactionStart();
        Database::afterCommit(function () use ($store, &$seen): void {
            $seen[] = [$store->cut()->revision(), $this->versionText($store)];
        });
        $this->stageVersion($store, TableMutationType::Create, 'first');
        Database::afterCommit(function () use ($store, &$seen): void {
            $seen[] = [$store->cut()->revision(), $this->versionText($store)];
        });
        $this->stageVersion($store, TableMutationType::Update, 'second');
        self::assertSame(0, $store->cut()->revision());
        self::assertNull($this->versionText($store));
        while ($arena->retention()->pendingReleases > 0) {
            $arena->advanceRetirement(new RtWorkBudget());
        }
        self::assertSame(RtRowPage::OVERHEAD_BYTES, $arena->retention()->bytes(RtRowRole::Resident));
        self::assertGreaterThan(0, $arena->retention()->bytes(RtRowRole::Candidate));
        Database::transactionCommit();
        self::assertSame([[2, 'second'], [2, 'second']], $seen);
        self::assertSame([[1, 'create'], [2, 'update']], $this->versionChanges($store));
        unset($store);
        $this->retireVersions($arena);
    }

    /** Named archive installation is independent of an explicit primary level and its later rollback. */
    public function testPreparedRuntimeParticipantsKeepNamedAndExplicitConnectionScopesIndependent(): void
    {
        $this->configureNamedArchive();
        $arena = new RtRowArena();
        $primary = new RtVersionStore($arena);
        $primary->retainChanges();
        $archive = new RtVersionStore($arena);
        Database::transactionStart(0);
        $this->stageVersion($primary, TableMutationType::Create, 'primary pending', 0);
        $seen = [];
        Database::transaction('archive', function () use ($primary, $archive, &$seen): void {
            Database::afterCommit(function () use ($archive, &$seen): void {
                $seen[] = [$archive->cut()->revision(), $this->versionText($archive)];
            });
            $this->stageVersion($archive, TableMutationType::Create, 'archive first');
            $this->stageVersion($primary, TableMutationType::Update, 'primary second', 0);
            $this->stageVersion($archive, TableMutationType::Update, 'archive final');
            self::assertSame(0, $primary->cut()->revision());
            self::assertSame(0, $archive->cut()->revision());
        });
        self::assertSame([[2, 'archive final']], $seen);
        self::assertSame(0, $primary->cut()->revision());
        Database::transactionRollback(0);
        self::assertSame(0, $primary->cut()->revision());
        self::assertSame([], $this->versionChanges($primary));
        self::assertSame('archive final', $this->versionText($archive));
        self::assertSame(2, $archive->cut()->revision());
        $this->stageVersion($primary, TableMutationType::Create, 'primary committed');
        self::assertSame(1, $primary->cut()->revision(), 'Rollback consumed no committed revision');
        unset($primary, $archive);
        $this->retireVersions($arena);
    }

    /** Project savepoints forward only prepared roots; an inner rollback restores its parent's prepared prefix. */
    public function testPreparedRuntimeParticipantsFollowNestedCommitAndRollbackWithoutPublishingEarly(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        $store->retainChanges();
        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Create, 'outer');
        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Update, 'inner');
        Database::transactionCommit();
        self::assertSame(0, $store->cut()->revision());
        Database::transactionRollback();
        self::assertNull($this->versionText($store));
        self::assertSame([], $this->versionChanges($store));

        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Create, 'outer stands');
        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Update, 'inner rolled back');
        Database::transactionRollback();
        Database::transactionCommit();
        self::assertSame(1, $store->cut()->revision());
        self::assertSame('outer stands', $this->versionText($store));
        self::assertSame([[1, 'create']], $this->versionChanges($store));

        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Update, 'next outer');
        Database::transactionStartNestable();
        $this->stageVersion($store, TableMutationType::Update, 'next inner');
        Database::transactionCommit();
        Database::transactionCommit();
        self::assertSame(3, $store->cut()->revision());
        self::assertSame('next inner', $this->versionText($store));
        self::assertSame([[2, 'update'], [3, 'update']], $this->versionChanges($store));
        unset($store);
        $this->retireVersions($arena);
    }

    /** Handler cleanup cancels the participant before ordinary undo and permits a fresh generation. */
    public function testHandlerCleanupClosesPreparedRuntimeRootsBesideOrdinaryMemoryUndo(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        Database::handlerStart();
        Database::transactionStart();
        $level = WeakReference::create(Database::runtimeTransactionLevel());
        $canceled = $store->begin();
        $canceled->cancel();
        $undone = false;
        Database::onRollback(function () use ($store, &$undone): void {
            self::assertSame(0, $store->cut()->revision());
            $undone = true;
        });
        $this->stageVersion($store, TableMutationType::Create, 'never committed');
        $failures = Database::handlerEnd();
        self::assertCount(1, $failures);
        self::assertInstanceOf(TransactionLeftOpenException::class, $failures[0]);
        self::assertTrue($undone);
        self::assertNull($level->get(), 'A canceled batch cannot retain the completed level and its undo journal');
        self::assertSame(0, $store->cut()->revision());
        self::assertSame([], $this->versionChanges($store));
        $this->stageVersion($store, TableMutationType::Create, 'fresh');
        self::assertSame(1, $store->cut()->revision());
        unset($store, $canceled);
        $this->retireVersions($arena);
    }

    /**
     * The edit goes back to the value saved before it, and the object stays tied to the row:
     * the next save is an UPDATE. The mirror hears the update undone; the reaction heard nothing
     * at the write and hears nothing at the rollback.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testARolledBackEditLeavesTheObjectOnTheSavedValue(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');

        Database::transactionStart();
        $object->remark('after');
        $object->sync();
        Database::transactionRollback();

        $this->assertSame('before', $object->mark());
        $this->assertTrue($object->isRelated());
        $this->assertSame(
            [[TableMutationType::Update, '7', ['mark' => 'after']], [TableMutationType::Update, '7', ['mark' => 'before']]],
            $this->mirror->seen,
        );
        $this->assertSame([], $this->reaction->seen);

        $object->remark('again');
        $object->sync();

        $this->assertSame([MemoryRollbackEntity::WRITE_UPDATE, MemoryRollbackEntity::WRITE_UPDATE], MemoryRollbackEntity::$writes);
    }

    /** Primary Object undo, membership undo and deferred announcements ignore a foreign ambient index. */
    public function testObjectAndBackedCollectionMemoryFollowPrimaryWithAnotherAmbientConnection(): void
    {
        $this->configureNamedArchive();
        $objects = $this->mounted();
        $object = MemoryRollbackObject::stored(7, 'before');
        $objects->load(7, $object);
        $view = $this->view()[7];
        Database::useConnection(2);
        Database::transactionStart(0);
        $object->remark('after');
        $object->sync();
        $objects->clearInMemory();
        self::assertSame([], $this->reaction->seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        Database::transactionRollback(0);

        self::assertSame('before', $view->getObject()->mark());
        self::assertSame($object, $objects[7]);
        self::assertSame($object, $this->view()[7]->getObject());
        self::assertTrue($object->isRelated());
        self::assertSame([], $this->reaction->seen);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(2, Database::getCurrentIndex());
    }

    /** A manual collection without a backing Entity keeps the legacy transaction default. */
    public function testManualCollectionMembershipRetainsTheAmbientRollbackStack(): void
    {
        $this->configureNamedArchive();
        $objects = MemoryRollbackObjects::initEmpty();
        Database::useConnection(2);
        Database::transactionStart();
        $objects[7] = MemoryRollbackObject::stored(7, 'held');
        self::assertNull($objects->getDatabase());
        self::assertSame([], $this->reaction->seen);
        Database::transactionRollback();

        self::assertFalse(isset($objects[7]));
        self::assertSame([], $this->reaction->seen);
    }

    /**
     * The object of a rolled-back insert is new again, without the key the insert gave it, and the
     * collection no longer holds it; the view forgets its wrapper, which the mirror fact tells it to.
     *
     * @throws HilosException When the fixture cannot be mounted or the object cannot be saved
     */
    public function testARolledBackInsertLeavesTheObjectNewAndOutOfItsCollection(): void
    {
        $objects = $this->mounted();
        $view = $this->view();

        Database::transactionStart();
        $object = MemoryRollbackObject::fresh('first');
        $object->sync();
        $objects[MemoryRollbackEntity::MINTED_ID] = $object;
        $this->assertArrayHasKey(MemoryRollbackEntity::MINTED_ID, $view, 'The read caches a wrapper the rollback must drop');
        $cached = $view[MemoryRollbackEntity::MINTED_ID];
        Database::transactionRollback();

        $this->assertFalse($object->isRelated());
        $this->assertNull($object->id());
        $this->assertSame('first', $object->mark());
        $this->assertFalse(isset($objects[MemoryRollbackEntity::MINTED_ID]));
        $this->assertArrayNotHasKey(MemoryRollbackEntity::MINTED_ID, $view);

        $freshObject = MemoryRollbackObject::stored(MemoryRollbackEntity::MINTED_ID, 'second');
        $objects->load(MemoryRollbackEntity::MINTED_ID, $freshObject);

        $this->assertSame($freshObject, $view[MemoryRollbackEntity::MINTED_ID]->getObject());
        $this->assertNotSame($cached, $view[MemoryRollbackEntity::MINTED_ID]);
        $this->assertSame([], $this->reaction->seen);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'No frame leaves for a rolled-back insert');
    }

    /**
     * A rolled-back delete puts the very instance back under its key, tied to its row again, so a
     * caller and a View wrapper holding it keep their object.
     *
     * @throws HilosException When the fixture cannot be mounted or the object cannot be deleted
     */
    public function testARolledBackDeletePutsTheSameInstanceBack(): void
    {
        $objects = $this->mounted();
        $object = MemoryRollbackObject::stored(7, 'kept');
        $objects[7] = $object;

        Database::transactionStart();
        $object->delete();
        $objects->forget(7);
        Database::transactionRollback();

        $this->assertSame($object, $objects[7]);
        $this->assertTrue($object->isRelated());
        $this->assertSame('kept', $object->mark());
    }

    /**
     * Rows read inside a transaction may carry what it never commits, so a rollback forgets them,
     * and the completeness the whole read declared goes with them.
     *
     * @throws HilosException When the fixture cannot be mounted or read
     */
    public function testRowsReadInsideARolledBackTransactionAreForgotten(): void
    {
        MemoryRollbackEntity::$table = [7 => 'seven', 8 => 'eight'];
        $objects = $this->mounted();

        Database::transactionStart();
        $this->assertSame('seven', $objects[7]?->mark());
        $objects->preloadAll();
        $this->assertTrue($objects->isAllLoaded());
        Database::transactionRollback();

        $this->assertFalse(isset($objects[7]));
        $this->assertFalse(isset($objects[8]));
        $this->assertFalse($objects->isAllLoaded());
    }

    /**
     * A collection cleared inside a rolled-back transaction holds its rows again, the same instances.
     *
     * @throws HilosException When the fixture cannot be mounted or read
     */
    public function testAClearRolledBackBringsTheRowsBack(): void
    {
        $objects = $this->mounted();
        $seven = MemoryRollbackObject::stored(7, 'seven');
        $objects[7] = $seven;

        Database::transactionStart();
        $objects->clearInMemory();
        Database::transactionRollback();

        $this->assertSame($seven, $objects[7]);
    }

    /**
     * A commit keeps the memory as the writes left it and takes the journal with it, so a stray
     * rollback afterwards has nothing to put back.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testACommitKeepsTheMemoryAndLeavesNothingToRollBack(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');

        Database::transactionStart();
        $object->remark('after');
        $object->sync();
        Database::transactionCommit();
        Database::transactionRollback();

        $this->assertSame('after', $object->mark());
        $this->assertSame([TableMutationType::Update, '7', ['mark' => 'after']], $this->reaction->seen[0] ?? null);
    }

    public function testOnlyCommittedSourceWritesQueueFiredWithTheirOriginalReceiptAndWriter(): void
    {
        $catalog = new TriggerSourceState();
        $receipt = new ReflectionProperty(JournalReceiptScope::class, 'ids');
        $previousReceipt = $receipt->getValue();
        $activeReceipt = [['id' => 41, 'handovers' => 0, 'receipt' => null]];
        try {
            Database::configure(database: 'trigger_source_fixture');
            JournalTriggerFiles::setPath(__DIR__);
            $files = [];
            foreach ([CustomTriggerFiredSignalData::INSERT, CustomTriggerFiredSignalData::UPDATE, CustomTriggerFiredSignalData::DELETE] as $event) {
                $files[] = new CustomTriggerFile(
                    'memory_rows_' . strtolower($event),
                    0,
                    false,
                    'fixture statement',
                    MemoryRollbackEntity::_table,
                    'AFTER',
                    $event,
                    new CustomTriggerHeader(['target_table' => ['total']], [], []),
                );
            }
            CustomTriggerWriteColumnSource::publish($files);

            $receipt->setValue(null, $activeReceipt);
            Database::transactionStart();
            ExecutionContext::run(new ExecutionFrame(self::AGENT), static function (): void {
                $object = MemoryRollbackObject::fresh('initial');
                $object->sync();
                $object->sync();
                $object->acceptStoredRow(MemoryRollbackEntity::stored(MemoryRollbackEntity::MINTED_ID, 'read-back'));
                $object->remark('edited');
                $object->sync();
                $object->delete();
            });
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame($activeReceipt, $receipt->getValue());
            $receipt->setValue(null, $previousReceipt);
            Database::transactionCommit();

            $fired = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal->signalName->getName() === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED) {
                    self::assertInstanceOf(AgentSignalData::class, $signal->data);
                    self::assertNull($signal->data->receiptId);
                    $fired[] = $signal->data->data;
                }
            }
            self::assertEquals(array_map(
                static fn (string $event): CustomTriggerFiredSignalData => new CustomTriggerFiredSignalData(
                    MemoryRollbackObjects::COLLECTION_KEY, $event, 41, self::AGENT,
                ),
                [CustomTriggerFiredSignalData::INSERT, CustomTriggerFiredSignalData::UPDATE, CustomTriggerFiredSignalData::DELETE],
            ), $fired);

            $receipt->setValue(null, $activeReceipt);
            Database::transactionStart();
            MemoryRollbackObject::fresh('rolled-back')->sync();
            Database::transactionRollback();
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $receipt->setValue(null, $previousReceipt);
            $catalog->restore();
        }
    }

    /**
     * A nested rollback takes back its own memory alone; a nested commit hands its steps to the
     * level under it, whose rollback then takes both.
     *
     * @throws HilosException When the fixture objects cannot be saved
     */
    public function testANestedLevelRollsBackItsOwnMemoryAndHandsItUpOnCommit(): void
    {
        $outer = MemoryRollbackObject::stored(7, 'outer-before');
        $inner = MemoryRollbackObject::stored(8, 'inner-before');

        Database::transactionStartNestable();
        $outer->remark('outer-after');
        $outer->sync();
        Database::transactionStartNestable();
        $inner->remark('inner-after');
        $inner->sync();
        Database::transactionRollback();

        $this->assertSame('outer-after', $outer->mark(), 'The nested rollback leaves the outer write');
        $this->assertSame('inner-before', $inner->mark());

        Database::transactionStartNestable();
        $inner->remark('inner-again');
        $inner->sync();
        Database::transactionCommit();
        $this->assertSame('inner-again', $inner->mark(), 'A nested commit puts nothing back');
        Database::transactionRollback();

        $this->assertSame('outer-before', $outer->mark());
        $this->assertSame('inner-before', $inner->mark());
    }

    /**
     * A failing step stops neither the others nor the rollback: every object is back, and what
     * reaches the caller is the first failure in the order the steps ran - the newest write first -
     * wrapped, because it is not one of the framework's.
     *
     * @throws HilosException When the fixture objects cannot be saved
     */
    public function testAFailingStepLetsTheOthersRunAndTheFirstFailureIsRaised(): void
    {
        $first = MemoryRollbackObject::stored(7, 'first-before');
        $second = MemoryRollbackObject::stored(8, 'second-before');

        Database::transactionStart();
        $first->remark('first-after');
        $first->sync();
        Database::onRollback(static function (): void {
            throw new RuntimeException('older step');
        });
        $second->remark('second-after');
        $second->sync();
        Database::onRollback(static function (): void {
            throw new RuntimeException('newer step');
        });

        try {
            Database::transactionRollback();
            $this->fail('A failing step reaches the caller of the rollback');
        } catch (MemoryRollbackFailedException $failure) {
            $this->assertSame('newer step', $failure->getPrevious()?->getMessage());
        }

        $this->assertSame('first-before', $first->mark());
        $this->assertSame('second-before', $second->mark());
        $this->assertSame([], Database::handlerEnd(), 'The level left the stack all the same');
    }

    /**
     * A failure of the framework's own tree is raised as it is: the caller catches it by its kind.
     */
    public function testAFailingStepOfTheFrameworkIsRaisedAsItIs(): void
    {
        Database::transactionStart();
        Database::onRollback(static function (): void {
            throw new LogicException('a framework step failed');
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('a framework step failed');
        Database::transactionRollback();
    }

    /**
     * A silent rollback puts the memory back and drops what the level held. Neither a rollback
     * that succeeds nor a second call with nothing open writes an error.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testASilentRollbackRestoresMemoryDropsWhatItHeldAndLogsNoError(): void
    {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-silent-rollback');
        Logger::setLogFile($logFile);
        try {
            $object = MemoryRollbackObject::stored(7, 'before');

            Database::transactionStart();
            $object->remark('after');
            $object->sync();
            Database::transactionRollbackSilent();

            $this->assertSame('before', $object->mark());
            $this->assertTrue($object->isRelated());
            $this->assertSame(
                [[TableMutationType::Update, '7', ['mark' => 'after']], [TableMutationType::Update, '7', ['mark' => 'before']]],
                $this->mirror->seen,
            );
            $this->assertSame([], $this->reaction->seen);
            $this->assertSame([], Database::handlerEnd(), 'The level is closed');
            Database::transactionStart();
            Database::transactionRollback();
            Database::transactionRollbackSilent();

            $this->assertStringNotContainsString('ERROR', (string)file_get_contents($logFile));
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
    }

    /**
     * A framework undo does not replace the operation's own exception: the caller raises that
     * same object again, the other steps still put the memory back, and the log names the silent
     * rollback together with the undo's own text.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testASilentRollbackKeepsTheOperationFailureWhenAFrameworkUndoFails(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');
        $operation = new LogicException('the write was refused');
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-silent-rollback');
        Logger::setLogFile($logFile);
        try {
            try {
                Database::transactionStart();
                $object->remark('after');
                $object->sync();
                Database::onRollback(static function (): void {
                    throw new LogicException('a framework step failed');
                });
                throw $operation;
            } catch (LogicException $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            $this->fail('The operation failure still reaches the caller');
        } catch (LogicException $failure) {
            $this->assertSame($operation, $failure);
            $this->assertStringContainsString(
                'A silent transaction rollback failed: a framework step failed',
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        $this->assertSame('before', $object->mark());
        $this->assertSame([], Database::handlerEnd(), 'The level is closed');
        Database::transactionStart();
        Database::transactionRollback();
    }

    /**
     * A foreign undo is wrapped inside the rollback and still does not replace the operation's
     * own exception. The caller raises that same object again, the other steps still put the
     * memory back, and the log names the silent rollback together with the undo's own text.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testASilentRollbackKeepsTheOperationFailureWhenAForeignUndoFails(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');
        $operation = new LogicException('the write was refused');
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-silent-rollback');
        Logger::setLogFile($logFile);
        try {
            try {
                Database::transactionStart();
                $object->remark('after');
                $object->sync();
                Database::onRollback(static function (): void {
                    throw new RuntimeException('a foreign step failed');
                });
                throw $operation;
            } catch (LogicException $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            $this->fail('The operation failure still reaches the caller');
        } catch (LogicException $failure) {
            $this->assertSame($operation, $failure);
            $this->assertStringContainsString(
                'A silent transaction rollback failed: A step restoring this process\'s memory on a rollback failed: a foreign step failed',
                (string)file_get_contents($logFile),
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        $this->assertSame('before', $object->mark());
        $this->assertSame([], Database::handlerEnd(), 'The level is closed');
        Database::transactionStart();
        Database::transactionRollback();
    }

    /**
     * The MySQL part opens at the first query, so a transaction that sends none needs no
     * connection - here there is none at all - to start, commit and roll back, nested too.
     *
     * @throws HilosException When the transaction refuses a step
     */
    public function testATransactionWithoutAQueryNeedsNoConnection(): void
    {
        $this->assertFalse(Database::isConnected());

        Database::transactionStart();
        Database::transactionCommit();
        Database::transactionStartNestable();
        Database::transactionStartNestable();
        Database::transactionCommit();
        Database::transactionRollback();

        $this->assertSame([], Database::handlerEnd());
    }

    /**
     * Runtime membership goes back with the transaction: the state added inside is gone, the one
     * removed is back as the same instance, and no frame leaves for either; a foreign frame of the
     * added row is applied afterwards. Inside the transaction the code reads its own writes.
     *
     * @throws HilosException When the fixture collection cannot be mounted or written
     */
    public function testRolledBackRuntimeMembershipComesBack(): void
    {
        $collection = $this->mountedRt();
        $collection->actions->put('kept', 'kept');
        $collection->actions->put('dropped', 'dropped');
        $dropped = $collection->getStateCollection()->get('dropped');
        // The setup's own frames are not what is judged below.
        Hilos::$sr = new SignalRouter();

        Database::transactionStart();
        $collection->actions->put('added', 'added');
        $collection->actions->drop('dropped');
        $this->assertSame('added', $collection['added']?->mark());
        $this->assertNull($collection['dropped']);
        $beforeRollback = RtMembershipVersion::current();
        Database::transactionRollback();

        $this->assertGreaterThan($beforeRollback, RtMembershipVersion::current(), 'Restored membership must invalidate the failed basis');
        $this->assertNull($collection['added']);
        $this->assertSame($dropped, $collection->getStateCollection()->get('dropped'));
        $this->assertSame('dropped', $collection['dropped']?->mark());
        $this->assertSame('kept', $collection['kept']?->mark());
        $this->assertSame([], $this->drainRtFrames());
        RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData(
            MemoryRollbackRtContext::COLLECTION,
            'added',
            ['id' => 'added', 'mark' => 'foreign'],
            emitter: 'another-process',
        ));
        $this->assertSame('foreign', $collection['added']?->mark());
    }

    /**
     * A wipe inside a rolled-back transaction leaves every state where it was, the same instances.
     *
     * @throws HilosException When the fixture collection cannot be mounted or written
     */
    public function testARolledBackWipeBringsTheStatesBack(): void
    {
        $collection = $this->mountedRt();
        $collection->actions->put('a', 'first');
        $collection->actions->put('b', 'second');
        $first = $collection->getStateCollection()->get('a');
        $this->drainRtFrames();

        Database::transactionStart();
        $collection->actions->wipe();
        $this->assertNull($collection['a']);
        $beforeRollback = RtMembershipVersion::current();
        Database::transactionRollback();

        $this->assertGreaterThan($beforeRollback, RtMembershipVersion::current(), 'A restored whole map must invalidate the failed basis');
        $this->assertSame($first, $collection->getStateCollection()->get('a'));
        $this->assertSame('second', $collection['b']?->mark());
        $this->assertSame([], $this->drainRtFrames());
    }

    public function testAnOpenTransactionNeverEntersASnapshotCutAndItsRollbackLeavesTheCutAsCommitted(): void
    {
        $collection = $this->mountedRt();
        $collection->actions->put('kept', 'before');
        $collection->actions->put('restored', 'before');
        $committed = ['kept' => ['id' => 'kept', 'mark' => 'before'], 'restored' => ['id' => 'restored', 'mark' => 'before']];
        $original = RtSnapshot::capture(MemoryRollbackRtContext::COLLECTION, RtSnapshotScope::whole());
        Database::transactionStart();
        $collection->actions->drop('restored');
        $collection->actions->put('temporary', 'inside');
        $failed = RtSnapshot::capture(MemoryRollbackRtContext::COLLECTION, RtSnapshotScope::whole());
        Database::transactionRollback();

        $this->assertSame($committed, $this->readOut($original));
        $this->assertSame($committed, $this->readOut($failed));
        $this->assertSame($committed, $this->readOut(RtSnapshot::capture(MemoryRollbackRtContext::COLLECTION, RtSnapshotScope::whole())));

        $beforeClear = new RtSnapshotRead(MemoryRollbackRtContext::COLLECTION);
        Database::transactionStart();
        $collection->actions->wipe();
        $duringClear = RtSnapshot::capture(MemoryRollbackRtContext::COLLECTION, RtSnapshotScope::whole());
        Database::transactionRollback();
        $this->assertFalse($beforeClear->isCurrent());
        $this->assertSame($committed, $this->readOut($beforeClear->export));
        $this->assertSame($committed, $this->readOut($duringClear));
        $this->assertSame($committed, $this->readOut(RtSnapshot::capture(MemoryRollbackRtContext::COLLECTION, RtSnapshotScope::whole())));
    }

    /**
     * A state's own edit goes back through applyDiff(), and so does its baseline: the next sync()
     * after the rollback sends the very diff the rolled-back one would have sent.
     *
     * @throws HilosException When the fixture collection cannot be mounted or written
     */
    public function testARolledBackStateSyncIsSentAgainByTheNextOne(): void
    {
        $collection = $this->mountedRt();
        $collection->actions->put('a', 'first');
        $state = $collection->getStateCollection()->get('a');
        $this->assertInstanceOf(MemoryRollbackRtState::class, $state);
        $this->drainRtFrames();

        Database::transactionStart();
        $state->remark('second');
        $state->sync();
        Database::transactionRollback();

        $this->assertSame('first', $state->getMark());
        $this->assertSame([], $this->drainRtFrames());

        $state->remark('second');
        $state->sync();

        $this->assertSame([[SignalConstants::RT_SYNC_UPDATED, 'a']], $this->drainRtFrames());
    }

    /**
     * An edit by diff through the collection actions goes back too, baseline and all: nothing is
     * left for a later sync() to send.
     *
     * @throws HilosException When the fixture collection cannot be mounted or written
     */
    public function testARolledBackEditByDiffLeavesNothingToSend(): void
    {
        $collection = $this->mountedRt();
        $collection->actions->put('a', 'first');
        $state = $collection->getStateCollection()->get('a');
        $this->assertNotNull($state);
        $this->drainRtFrames();

        Database::transactionStart();
        $collection->actions->remark('a', 'second');
        Database::transactionRollback();

        $this->assertSame('first', $collection['a']?->mark());
        $state->sync();
        $this->assertSame([], $this->drainRtFrames());
    }

    /**
     * The frames of the runtime wait for the commit, as the frames of the rows do. A mirror hears
     * the fact at the write; a reaction at the commit. And none of it needs a connection: the
     * transaction never sent a query.
     *
     * @throws HilosException When the fixture collection cannot be mounted or written
     */
    public function testRuntimeFramesAndReactionsWaitForTheCommit(): void
    {
        $this->assertFalse(Database::isConnected());
        $collection = $this->mountedRt();

        Database::transactionStart();
        $collection->actions->put('a', 'first');
        $collection->actions->remark('a', 'second');

        $this->assertSame([], $this->drainRtFrames());
        $this->assertSame([[TableMutationType::Create, 'a', ['id' => 'a', 'mark' => 'first']]], $this->mirror->seen);
        $this->assertSame([], $this->reaction->seen);

        Database::transactionCommit();

        $this->assertSame(
            [[SignalConstants::RT_SYNC_CREATED, 'a'], [SignalConstants::RT_SYNC_UPDATED, 'a']],
            $this->drainRtFrames(),
        );
        $this->assertSame([[TableMutationType::Create, 'a', ['id' => 'a', 'mark' => 'first']]], $this->reaction->seen);
        $this->assertSame('second', $collection['a']?->mark());
    }

    /** Runtime undo and deferred frames belong to the named level beside an independent primary level. */
    public function testRuntimeMemoryRollbackFollowsTheNamedScopeInsteadOfAmbientConnection(): void
    {
        $this->configureNamedArchive();
        $collection = $this->mountedRt();
        $collection->actions->put('kept', 'before');
        $beforeReactions = $this->reaction->seen;
        Hilos::$sr = new SignalRouter();
        Database::transactionStart(0);
        $primaryUndone = false;
        Database::onRollback(static function () use (&$primaryUndone): void { $primaryUndone = true; }, 0);
        $failure = new RuntimeException('named runtime work failed');
        try {
            Database::transaction('archive', function () use ($collection, $failure): void {
                $collection->actions->remark('kept', 'after');
                $collection->actions->put('added', 'added');
                self::assertSame(0, Database::getCurrentIndex());
                self::assertSame([], $this->drainRtFrames());
                throw $failure;
            });
            self::fail('The named callback must fail');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertFalse($primaryUndone);
        self::assertSame('before', $collection['kept']?->mark());
        self::assertNull($collection['added']);
        self::assertSame([], $this->drainRtFrames());
        self::assertSame($beforeReactions, $this->reaction->seen);
        Database::transactionRollback();
        self::assertTrue($primaryUndone, 'Outside the callback the low-level default is the ambient connection again');
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** The primary rollback cannot undo runtime work already committed by the named connection. */
    public function testNamedRuntimeCommitReleasesFramesIndependentlyOfAnExplicitPrimaryLevel(): void
    {
        $this->configureNamedArchive();
        $collection = $this->mountedRt();
        Database::transactionStart(0);
        $primaryUndone = false;
        Database::transaction('archive', function () use ($collection, &$primaryUndone): void {
            Database::onRollback(static function () use (&$primaryUndone): void { $primaryUndone = true; }, 0);
            $collection->actions->put('added', 'first');
            $collection->actions->remark('added', 'second');
            self::assertSame([], $this->drainRtFrames());
            self::assertSame([], $this->reaction->seen);
        });
        self::assertSame(
            [[SignalConstants::RT_SYNC_CREATED, 'added'], [SignalConstants::RT_SYNC_UPDATED, 'added']],
            $this->drainRtFrames(),
        );
        self::assertSame([[TableMutationType::Create, 'added', ['id' => 'added', 'mark' => 'first']]], $this->reaction->seen);
        Database::transactionRollback(0);
        self::assertTrue($primaryUndone);
        self::assertSame('second', $collection['added']?->mark());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Indexed source and DB-sync callbacks follow the selected connection through commit. */
    public function testIndexedSourceAndDbSyncCallbacksWaitForTheirExplicitConnection(): void
    {
        $this->configureNamedArchive();
        $router = Hilos::$sr;
        $change = SourceChange::dbCreated('source_changes', 'source-row', ['id' => 'source-row']);

        Database::transactionStart(0);
        Database::transactionStart(2);
        SourceChangeBus::whileApplyingRemote(static function () use ($change): void {
            SourceChangeBus::publish($change, 2);
        });
        $router->queueDbSyncSignal(
            SignalConstants::DB_SYNC_CREATED,
            new DbSyncCreatedSignalData('events', 'indexed-row', ['id' => 'indexed-row'], 'accept-key'),
            2,
        );
        $router->queueDbSyncClearedSignal(new DbSyncClearedSignalData('events', 'accept-key'), 2);

        self::assertSame(
            [[TableMutationType::Create, 'source-row', ['id' => 'source-row']]],
            $this->mirror->seen,
        );
        self::assertSame([], $this->reaction->seen);
        self::assertSame([], $this->reaction->provenances);
        self::assertNull($router->getNextQueuedSignal());

        Database::transactionCommit(0);

        self::assertSame([], $this->reaction->seen);
        self::assertNull($router->getNextQueuedSignal());

        Database::transactionCommit(2);

        self::assertSame(
            [[TableMutationType::Create, 'source-row', ['id' => 'source-row']]],
            $this->reaction->seen,
        );
        self::assertSame([SourceChangeProvenance::AppliedRemote], $this->reaction->provenances);

        $rowSignal = $router->getNextQueuedSignal();
        $clearSignal = $router->getNextQueuedSignal();
        self::assertNotNull($rowSignal);
        self::assertNotNull($clearSignal);
        self::assertNull($router->getNextQueuedSignal());
        self::assertSame(SignalConstants::DB_SYNC_CREATED, $rowSignal->signalType->getType());
        self::assertSame(SignalConstants::DB_SYNC_CLEARED, $clearSignal->signalType->getType());
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $rowSignal->data);
        self::assertInstanceOf(DbSyncClearedSignalData::class, $clearSignal->data);
        self::assertSame('events', $rowSignal->data->collectionKey);
        self::assertSame('indexed-row', $rowSignal->data->idString);
        self::assertSame('events', $clearSignal->data->collectionKey);
        self::assertSame($router->getEmitter(), $rowSignal->data->emitter);
        self::assertSame($router->getEmitter(), $clearSignal->data->emitter);
        self::assertSame('accept-key', $rowSignal->data->origin);
        self::assertArrayNotHasKey('connectionIndex', $change->toArray());
        self::assertArrayNotHasKey('connectionIndex', $rowSignal->data->toArray());
        self::assertArrayNotHasKey('connectionIndex', $clearSignal->data->toArray());
        self::assertFalse($router->shouldSkipDbSyncApply('another-process'));
        self::assertTrue($router->shouldSkipDbSyncApply($rowSignal->data->emitter));
        self::assertTrue($router->shouldSkipDbSyncApply($clearSignal->data->emitter));
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Rolling back the ambient connection leaves callbacks selected for the named connection intact. */
    public function testIndexedCallbacksSurviveRollbackOfTheOtherConnection(): void
    {
        $this->configureNamedArchive();
        $router = Hilos::$sr;
        $change = SourceChange::dbCreated('source_changes', 'survivor', ['id' => 'survivor']);

        Database::transactionStart(0);
        Database::transactionStart(2);
        SourceChangeBus::publish($change, 2);
        $router->queueDbSyncSignal(
            SignalConstants::DB_SYNC_CREATED,
            new DbSyncCreatedSignalData('events', 'survivor', ['id' => 'survivor']),
            2,
        );

        Database::transactionRollback(0);

        self::assertSame([], $this->reaction->seen);
        self::assertNull($router->getNextQueuedSignal());

        Database::transactionCommit(2);

        self::assertSame(
            [[TableMutationType::Create, 'survivor', ['id' => 'survivor']]],
            $this->reaction->seen,
        );
        $signal = $router->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalConstants::DB_SYNC_CREATED, $signal->signalType->getType());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Rolling back the selected connection drops its DB frame. */
    public function testIndexedDbSyncRollbackDropsTheFrame(): void
    {
        $this->configureNamedArchive();
        $router = Hilos::$sr;
        $change = SourceChange::dbCreated('source_changes', 'rolled-back', ['id' => 'rolled-back']);
        Database::transactionStart(2);
        SourceChangeBus::publish($change, 2);
        $router->queueDbSyncSignal(
            SignalConstants::DB_SYNC_CREATED,
            new DbSyncCreatedSignalData('events', 'rolled-back', ['id' => 'rolled-back']),
            2,
        );
        $router->queueDbSyncClearedSignal(new DbSyncClearedSignalData('events'), 2);

        self::assertNull($router->getNextQueuedSignal());

        Database::transactionRollback(2);

        self::assertSame([], $this->reaction->seen);
        self::assertSame(
            [[TableMutationType::Create, 'rolled-back', ['id' => 'rolled-back']]],
            $this->mirror->seen,
        );
        self::assertNull($router->getNextQueuedSignal());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Explicit connection zero and an omitted index keep their independent stacks in a named callback. */
    public function testExplicitZeroAndOmittedIndexUseTheirSeparateStacks(): void
    {
        $this->configureNamedArchive();
        $router = Hilos::$sr;
        Database::transactionStart(0);

        Database::transaction('archive', function () use ($router): void {
            SourceChangeBus::publish(SourceChange::dbCreated('source_changes', 'zero', ['id' => 'zero']), 0);
            SourceChangeBus::publish(SourceChange::dbCreated('source_changes', 'named', ['id' => 'named']));
            $router->queueDbSyncSignal(
                SignalConstants::DB_SYNC_CREATED,
                new DbSyncCreatedSignalData('events', 'zero', ['id' => 'zero']),
                0,
            );
            $router->queueDbSyncClearedSignal(new DbSyncClearedSignalData('zero-clear'), 0);
            $router->queueDbSyncSignal(
                SignalConstants::DB_SYNC_CREATED,
                new DbSyncCreatedSignalData('events', 'named', ['id' => 'named']),
            );
            $router->queueDbSyncClearedSignal(new DbSyncClearedSignalData('named-clear'));
            Database::useConnection(2);
        });

        self::assertSame(
            [[TableMutationType::Create, 'named', ['id' => 'named']]],
            $this->reaction->seen,
        );
        $rowSignal = $router->getNextQueuedSignal();
        self::assertNotNull($rowSignal);
        self::assertSame(SignalConstants::DB_SYNC_CREATED, $rowSignal->signalType->getType());
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $rowSignal->data);
        self::assertSame('events', $rowSignal->data->collectionKey);
        self::assertSame('named', $rowSignal->data->idString);
        $clearSignal = $router->getNextQueuedSignal();
        self::assertNotNull($clearSignal);
        self::assertSame(SignalConstants::DB_SYNC_CLEARED, $clearSignal->signalType->getType());
        self::assertInstanceOf(DbSyncClearedSignalData::class, $clearSignal->data);
        self::assertSame('named-clear', $clearSignal->data->collectionKey);
        self::assertNull($router->getNextQueuedSignal());
        self::assertTrue($router->shouldSkipDbSyncApply($clearSignal->data->emitter));

        Database::transactionRollback(0);

        self::assertSame(
            [[TableMutationType::Create, 'named', ['id' => 'named']]],
            $this->reaction->seen,
        );
        self::assertNull($router->getNextQueuedSignal());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** The ambient index is selected when a legacy call queues its callback. */
    public function testOmittedIndexCapturesAmbientConnectionBeforeItChanges(): void
    {
        $this->configureNamedArchive();
        $router = Hilos::$sr;
        Database::useConnection(2);
        Database::transactionStart();
        SourceChangeBus::publish(SourceChange::dbCreated('source_changes', 'ambient', ['id' => 'ambient']));
        $router->queueDbSyncSignal(
            SignalConstants::DB_SYNC_CREATED,
            new DbSyncCreatedSignalData('events', 'ambient', ['id' => 'ambient']),
        );
        Database::useConnection(0);

        self::assertSame([], $this->reaction->seen);
        self::assertNull($router->getNextQueuedSignal());

        Database::transactionCommit(2);

        self::assertSame(
            [[TableMutationType::Create, 'ambient', ['id' => 'ambient']]],
            $this->reaction->seen,
        );
        self::assertSame(SignalConstants::DB_SYNC_CREATED, $router->getNextQueuedSignal()?->signalType->getType());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /**
     * The defect P-431 named: the revert used to put a clone of the saved state in, a clone is a
     * new row, and the next save inserted under a key the table already held.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testARevertedObjectStaysTiedToItsRow(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');
        $object->remark('refused');

        $object->revert();

        $this->assertSame('before', $object->mark());
        $this->assertTrue($object->isRelated());

        $object->remark('after');
        $object->sync();

        $this->assertSame([MemoryRollbackEntity::WRITE_UPDATE], MemoryRollbackEntity::$writes);
    }

    public function testARevertOfAnUnsavedObjectLeavesItAsItIs(): void
    {
        $object = MemoryRollbackObject::fresh('first');

        $object->revert();

        $this->assertSame('first', $object->mark());
        $this->assertFalse($object->isRelated());
    }

    /**
     * Memory follows the database: the table did not take the value, so no reader of this process
     * sees it, and the next save does not carry it in its diff.
     *
     * @throws HilosException When the fixture object cannot be saved
     */
    public function testAnEditTheDatabaseRefusesPutsTheObjectBack(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');
        $object->remark('refused');
        MemoryRollbackEntity::$refuseWrites = true;

        try {
            $object->sync();
            $this->fail('The fixture refuses every write');
        } catch (DatabaseException) {
            $this->assertSame('before', $object->mark());
            $this->assertTrue($object->isRelated());
        }

        MemoryRollbackEntity::$refuseWrites = false;
        $object->remark('after');
        $object->sync();

        $this->assertSame([MemoryRollbackEntity::WRITE_UPDATE], MemoryRollbackEntity::$writes);
    }

    /**
     * The write guard refusing is the same outcome for memory as the database refusing: the
     * table did not take the value, whoever stopped it.
     */
    public function testAnEditTheWriteGuardRefusesPutsTheObjectBack(): void
    {
        $object = MemoryRollbackObject::stored(7, 'before');
        $object->remark('refused');
        TruthSourceRegistry::unregister(MemoryRollbackObjects::COLLECTION_KEY, self::AGENT);

        try {
            $object->sync();
            $this->fail('No truth source covers the fixture collection any more');
        } catch (WriteNotAllowedException) {
            $this->assertSame('before', $object->mark());
            $this->assertTrue($object->isRelated());
        }
    }

    /**
     * An insert has nothing saved to go back to: the object stays new, holding what the caller
     * gave it, for the caller to fix or drop.
     */
    public function testAnInsertTheDatabaseRefusesKeepsTheCallersValues(): void
    {
        $object = MemoryRollbackObject::fresh('first');
        MemoryRollbackEntity::$refuseWrites = true;

        try {
            $object->sync();
            $this->fail('The fixture refuses every write');
        } catch (DatabaseException) {
            $this->assertSame('first', $object->mark());
            $this->assertFalse($object->isRelated());
            $this->assertNull($object->id());
        }
    }

    /**
     * @param RtVersionStore $store Isolated selector under the real Database lifecycle
     * @param TableMutationType $type Example write
     * @param string $text Prepared row value
     * @param ?int $index Explicit connection or named/ambient scope
     */
    private function stageVersion(RtVersionStore $store, TableMutationType $type, string $text, ?int $index = null): void
    {
        $id = RtRowValues::fromNative('version-row', $store->arena);
        $values = RtRowValues::fromNative(['mark' => $text], $store->arena);
        $identity = RtWorkDriver::runSynchronously(RtPreparedIdentity::prepare($id));
        $row = RtWorkDriver::runSynchronously(RtPreparedRow::prepare($identity, $values, $values, 1));
        $batch = $store->begin($index);
        RtWorkDriver::runSynchronously($batch->change($type, $row));
        $store->apply($batch, $index);
    }

    /**
     * @param RtVersionStore $store Committed selector
     * @return ?string Explicit application read of the example row
     */
    private function versionText(RtVersionStore $store): ?string
    {
        $cursor = $store->cut()->rows();
        $entry = RtWorkDriver::runSynchronously($cursor->advance());
        if ($entry === null) {
            return null;
        }
        $record = new RtPreparedRow(
            $store->arena,
            new RtRowValues($store->arena, $entry->rootIn($store->arena)->first, RtRowRole::Transient),
        );

        return $record->values()->toNative()['mark'];
    }

    /**
     * @param RtVersionStore $store Committed selector
     * @return list<array{int, string}> Observable prefix of the latest committed batch
     */
    private function versionChanges(RtVersionStore $store): array
    {
        $cursor = $store->cut()->changes();
        $changes = [];
        while (($change = RtWorkDriver::runSynchronously($cursor->advance())) !== null) {
            $page = $change->rootIn($store->arena);
            $changes[] = [$page->scalar, $page->first->scalar];
        }

        return $changes;
    }

    /**
     * @param RtRowArena $arena Owner after all test holders close
     */
    private function retireVersions(RtRowArena $arena): void
    {
        while ($arena->retention()->pendingReleases > 0) {
            $arena->advanceRetirement(new RtWorkBudget(7, 11));
        }
        self::assertSame(0, $arena->retention()->physicalBytes);
        self::assertSame(0, $arena->retention()->bytes(RtRowRole::Retired));
    }

    private function configureNamedArchive(): void
    {
        Database::configure(database: 'memory_primary');
        Database::configure(index: 2, database: 'memory_archive');
        Database::registerDatabase('archive', 2);
        Database::useConnection(0);
    }

    /**
     * Reads a whole export out, as an explicit test materialization.
     *
     * @param RtSnapshotExport $export Unfinished read
     * @return array<string, array<string, mixed>> Rows by state id, in the order read
     */
    private function readOut(RtSnapshotExport $export): array
    {
        $rows = [];
        while (!$export->isFinished()) {
            $portion = $export->advance(new RtWorkBudget(5, 11));
            foreach ($portion?->ids ?? [] as $position => $stateId) {
                $rows[$stateId] = $portion->values[$position]->toNative();
            }
        }

        return $rows;
    }

    /**
     * Mounts the fixture runtime collection through a context, so the view cache subscriber finds
     * the view by the name a fact carries.
     *
     * @return MemoryRollbackRtCollection Mounted view of a fresh state collection
     * @throws HilosException When the fixture context cannot represent its own collection
     */
    private function mountedRt(): MemoryRollbackRtCollection
    {
        $context = new MemoryRollbackRtContext();
        $context->configure();
        $context->bindStateCollectionNames();
        Hilos::$rt = $context;

        return $context->collection();
    }

    /**
     * Drains the queue and names the runtime frames in it.
     *
     * @return list<array{string, string}> Signal type and state id of each RT-sourced frame, in queue order
     */
    private function drainRtFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() !== SignalSource::RT) {
                continue;
            }
            $this->assertInstanceOf(RtSyncSignalDataInterface::class, $signal->data);
            $frames[] = [$signal->signalType->getType(), $signal->data->stateId];
        }

        return $frames;
    }

    /**
     * Mounts the fixture collection through a DB context, the way a project context mounts it,
     * so the view cache subscriber finds the view by the name a fact carries.
     *
     * @return MemoryRollbackObjects Mounted lazy collection reading the fixture table
     * @throws HilosException When the fixture collection cannot be built
     */
    private function mounted(): MemoryRollbackObjects
    {
        $objects = MemoryRollbackObjects::initDB();
        $view = MemoryRollbackDbCollection::init();
        $view->setObjectCollection($objects);
        Hilos::$db = MemoryRollbackDbContext::create($objects, $view);

        return $objects;
    }

    /**
     * @return MemoryRollbackDbCollection View mounted by the last {@see self::mounted()} call
     * @throws HilosException When no DB context is mounted
     */
    private function view(): MemoryRollbackDbCollection
    {
        $view = Hilos::$db?->getDbItemCollection(MemoryRollbackObjects::COLLECTION_KEY);

        return $view instanceof MemoryRollbackDbCollection
            ? $view
            : throw new CollectionNotFoundException('Memory-rollback fixture DB collection is not mounted');
    }
}

/**
 * Mirror of this process's memory: records every change it is told, at the moment it is told.
 */
final class MemoryRollbackMirror implements SourceMirrorSubscriberInterface
{
    /** @var list<array{TableMutationType, string, array<string, mixed>}> Kind, id and row of each change, in order */
    public array $seen = [];

    /**
     * @param SourceChange $change Announced change to record
     * @param SourceChangeProvenance $provenance Announced provenance, not read here
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->seen[] = [$change->mutationType, $change->sourceId, $change->row];
    }
}

/**
 * Reaction of this process to a change: records every change it hears.
 */
final class MemoryRollbackReaction implements SourceChangeSubscriberInterface
{
    /** @var list<array{TableMutationType, string, array<string, mixed>}> Kind, id and row of each change, in order */
    public array $seen = [];

    /** @var list<SourceChangeProvenance> Provenance captured for each delivered change */
    public array $provenances = [];

    /**
     * @param SourceChange $change Announced change to record
     * @param SourceChangeProvenance $provenance Announced provenance, not read here
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->seen[] = [$change->mutationType, $change->sourceId, $change->row];
        $this->provenances[] = $provenance;
    }
}

/**
 * Entity fixture that reports its writes without making them, and refuses them on demand.
 *
 * Unlike the fixture of the update announcement it keeps the base isRelated(): the tie to the row
 * is what a revert used to cut, and a fixture reading it off the id would hide exactly that.
 */
final class MemoryRollbackEntity extends Entity
{
    public const string _table = 'memory_rollback_test';
    public const string _primary = 'id';
    public const array _columns = ['id', 'mark'];
    public const array _types = ['id' => 'integer', 'mark' => 'string'];

    public const string WRITE_INSERT = 'insert';
    public const string WRITE_UPDATE = 'update';
    public const string WRITE_DELETE = 'delete';

    /** Id an insert mints when the row brings none. */
    public const int MINTED_ID = 100;

    /** @var list<string> Writes taken, in order, by kind */
    public static array $writes = [];

    /** Whether the next write is refused the way the database refuses one. */
    public static bool $refuseWrites = false;

    /** @var array<int, string> The table the collection reads: id => mark */
    public static array $table = [];

    public ?int $id = null;

    public string $mark = '';

    /**
     * Builds an entity standing for a row the table holds.
     *
     * @param int $id Row id
     * @param string $mark Stored value
     * @return self Entity tied to that row
     */
    public static function stored(int $id, string $mark): self
    {
        return self::fromRow(['id' => $id, 'mark' => $mark]);
    }

    /**
     * Reports the row as inserted without inserting it, minting an id as a real insert would.
     *
     * @param list<string> $columns Columns a real write would take; unused, nothing is written
     * @return bool Always true, the write having been skipped
     * @throws DatabaseException When the fixture is set to refuse writes
     */
    public function save(array $columns = []): bool
    {
        self::refuseIfAsked();
        self::$writes[] = self::WRITE_INSERT;
        $this->id ??= self::MINTED_ID;
        $this->flushRelated();

        return true;
    }

    /**
     * Reports the difference as written without writing it.
     *
     * @param Entity $originalEntity State the diff is taken against
     * @return bool Always true, the write having been skipped
     * @throws DatabaseException When the fixture is set to refuse writes
     */
    public function saveDiff(Entity $originalEntity): bool
    {
        self::refuseIfAsked();
        self::$writes[] = self::WRITE_UPDATE;
        $this->flushRelated();

        return true;
    }

    /**
     * Reports the row as deleted without deleting it, cutting the tie the way a real delete does.
     *
     * @throws DatabaseException When the fixture is set to refuse writes
     */
    public function delete(): void
    {
        self::refuseIfAsked();
        self::$writes[] = self::WRITE_DELETE;
        $this->restoreStored($this->toArray(), related: false);
    }

    /**
     * @throws DatabaseException When the fixture is set to refuse writes
     */
    private static function refuseIfAsked(): void
    {
        if (self::$refuseWrites) {
            throw new DatabaseException('The memory-rollback fixture refuses this write');
        }
    }
}

/**
 * Object fixture wrapping the memory-rollback entity, named so its writes are guarded and announced.
 */
final class MemoryRollbackObject extends Object_
{
    public const string ENTITY_CLASS = MemoryRollbackEntity::class;
    public const string OBJECT_COLLECTION_CLASS = MemoryRollbackObjects::class;

    /**
     * Builds an object standing for a row the table holds.
     *
     * @param int $id Row id
     * @param string $mark Stored value
     * @return self Object holding that row
     */
    public static function stored(int $id, string $mark): self
    {
        return self::fromEntity(MemoryRollbackEntity::stored($id, $mark));
    }

    /**
     * Builds an object standing for a row the table does not hold yet.
     *
     * @param string $mark Value to store
     * @return self Object holding that row
     */
    public static function fresh(string $mark): self
    {
        $object = self::create();
        $object->remark($mark);

        return $object;
    }

    /**
     * @return ?int Row id, null before the row is inserted
     */
    public function id(): ?int
    {
        return $this->entity->id;
    }

    /**
     * @return string Value the object holds now
     */
    public function mark(): string
    {
        return $this->entity->mark;
    }

    /**
     * Changes the one column the fixture carries, without saving it.
     *
     * @param string $mark New value
     */
    public function remark(string $mark): void
    {
        $this->entity->mark = $mark;
    }

}

/**
 * Entity collection fixture whose whole read is the fixture table, not a query.
 */
final class MemoryRollbackEntities extends EntityCollection
{
    public const string ENTITY_CLASS = MemoryRollbackEntity::class;

    /**
     * @return static Every row of the fixture table
     */
    public static function initFullDB(): static
    {
        $entities = [];
        foreach (MemoryRollbackEntity::$table as $id => $mark) {
            $entities[$id] = MemoryRollbackEntity::stored($id, $mark);
        }

        return static::fromArray($entities);
    }
}

/**
 * Object collection fixture reading the fixture table by key and whole, named so its changes are announced.
 *
 * @extends Objects<MemoryRollbackObject>
 */
final class MemoryRollbackObjects extends Objects
{
    public const string OBJECT_CLASS = MemoryRollbackObject::class;
    public const string ENTITY_COLLECTION_CLASS = MemoryRollbackEntities::class;
    public const string COLLECTION_KEY = 'unit-memory-rollback-db';

    /**
     * Drops one row the way the actions of a collection drop a deleted one - through the door.
     *
     * @param int $key Key whose row goes
     * @throws HilosException Whatever a subscriber to the store announcement raises
     */
    public function forget(int $key): void
    {
        unset($this[$key]);
    }

    /**
     * Loads a stored row without announcing a membership change.
     *
     * @param int|string $key Key the row is stored under
     * @param MemoryRollbackObject $object Object standing for the stored row
     */
    public function load(int|string $key, MemoryRollbackObject $object): void
    {
        $this->hydrate($key, $object);
    }

    protected function lazyLoadObject(int|string|null $key): ?Object_
    {
        $mark = MemoryRollbackEntity::$table[(int)$key] ?? null;

        return $mark === null ? null : MemoryRollbackObject::stored((int)$key, $mark);
    }
}

/**
 * DB view collection fixture over the memory-rollback store.
 */
final class MemoryRollbackDbCollection extends DbCollection
{
    protected function createDbItem(Object_ $object): DbItem
    {
        return new MemoryRollbackDbItem($object);
    }
}

/**
 * DB view item fixture; the cases only ask whether a key answers.
 */
final class MemoryRollbackDbItem extends DbItem
{
}

/**
 * DB context mounting the one store these cases change.
 */
final class MemoryRollbackDbContext extends HilosDbContext
{
    /**
     * @param MemoryRollbackObjects $objects Store to mount
     * @param MemoryRollbackDbCollection $view View of the store to mount
     * @return self Mounted context
     */
    public static function create(MemoryRollbackObjects $objects, MemoryRollbackDbCollection $view): self
    {
        $context = new self();
        $context->_objectCollections[MemoryRollbackObjects::COLLECTION_KEY] = $objects;
        $context->_dbItemCollections[MemoryRollbackObjects::COLLECTION_KEY] = $view;

        return $context;
    }

    public function configure(): void
    {
    }
}

/**
 * Runtime context mounting the one collection these cases change.
 */
final class MemoryRollbackRtContext extends RtContext
{
    public const string COLLECTION = 'unit-memory-rollback-rt';

    /**
     * Registers the state collection and its view, as a project context does.
     *
     * @throws StateCollectionNotFoundException When the state collection was not registered first
     */
    public function configure(): void
    {
        $this->_stateCollections[self::COLLECTION] = MemoryRollbackRtStates::init();
        $this->setRepresent(self::COLLECTION, MemoryRollbackRtCollection::class, MemoryRollbackRtActions::class);
    }

    /**
     * @return MemoryRollbackRtCollection Mounted view collection
     * @throws RtCollectionNotFoundException When configure() has not run
     */
    public function collection(): MemoryRollbackRtCollection
    {
        $collection = $this->getRtCollection(self::COLLECTION);

        return $collection instanceof MemoryRollbackRtCollection
            ? $collection
            : throw new RtCollectionNotFoundException('Memory-rollback fixture runtime collection is not mounted');
    }
}

/**
 * Runtime state fixture with one field that a foreign edit - and so a rollback - can change.
 */
final class MemoryRollbackRtState extends RtState
{
    private string $id = '';

    private string $mark = '';

    /**
     * @param string $id State id
     * @param string $mark Value telling one edit from another
     * @return self State with its baseline set
     */
    public static function create(string $id, string $mark): self
    {
        $state = new self();
        $state->id = $id;
        $state->mark = $mark;
        $state->markRtSyncBaseline();

        return $state;
    }

    public static function fromRow(array $row): static
    {
        return self::create(self::requireString($row, 'id'), self::requireString($row, 'mark'));
    }

    public static function getRtCollectionKey(): string
    {
        return MemoryRollbackRtContext::COLLECTION;
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return string Value the state holds now
     */
    public function getMark(): string
    {
        return $this->mark;
    }

    /**
     * Changes the one field, without syncing it.
     *
     * @param string $mark New value
     */
    public function remark(string $mark): void
    {
        $this->mark = $mark;
    }

    public function applyDiff(array $diff): void
    {
        $this->mark = self::patchString($diff, 'mark', $this->mark);
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'mark' => $this->mark];
    }
}

/**
 * Runtime state collection fixture.
 *
 * @extends RtStates<MemoryRollbackRtState>
 */
final class MemoryRollbackRtStates extends RtStates
{
    public const string STATE_CLASS = MemoryRollbackRtState::class;
}

/**
 * Runtime view item fixture reporting the mark of the state it wraps.
 *
 * @extends RtItem<MemoryRollbackRtState>
 */
final class MemoryRollbackRtItem extends RtItem
{
    /**
     * @return string Mark of the wrapped state
     */
    public function mark(): string
    {
        return $this->_state->getMark();
    }

    public function toArray(): array
    {
        return $this->_state->toArray();
    }
}

/**
 * Runtime view collection fixture.
 *
 * @extends RtCollection<MemoryRollbackRtItem, MemoryRollbackRtActions>
 */
final class MemoryRollbackRtCollection extends RtCollection
{
    protected function createRtItem(RtState $state): RtItem
    {
        return new MemoryRollbackRtItem($state);
    }
}

/**
 * Opens the protected write doors of the base runtime actions to the cases.
 *
 * @extends RtActions<MemoryRollbackRtItem, MemoryRollbackRtCollection, MemoryRollbackRtStates>
 */
final class MemoryRollbackRtActions extends RtActions
{
    /**
     * @param string $id State id to add
     * @param string $mark Value of the new state
     * @throws HilosException On a truth-source refusal or a failing subscriber
     */
    public function put(string $id, string $mark): void
    {
        $this->addStateToCollection(MemoryRollbackRtState::create($id, $mark));
    }

    /**
     * @param string $id State id to remove
     * @throws HilosException On a truth-source refusal or a failing subscriber
     */
    public function drop(string $id): void
    {
        $this->removeStateFromCollection($id);
    }

    /**
     * Edits one state by diff, the way an action that knows its diff does.
     *
     * @param string $id State id to edit
     * @param string $mark New value
     * @throws ItemNotFoundForUpdateException When no state stands under the id
     * @throws HilosException On a truth-source refusal or a failing queue
     */
    public function remark(string $id, string $mark): void
    {
        $state = $this->getStateCollection()->get($id)
            ?? throw new ItemNotFoundForUpdateException("No memory-rollback fixture state under '{$id}'");
        $this->applyDiffToState($state, ['mark' => $mark]);
    }

    /**
     * @throws HilosException On a truth-source refusal, a missing callback or a failing queue
     */
    public function wipe(): void
    {
        $this->clearAllStates();
    }
}
