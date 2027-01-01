<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database;

use ErrorException;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Actions\Collection\I18nCatalogUpdatesActions;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as CatalogUpdateEntity;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\TestRollbackRefusedException;
use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LockWaitTimeoutException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Filter\FilterInterface;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\Database\Object\Collection\I18nCatalogUpdates;
use Hilos\Database\Object\Item\I18nCatalogUpdate;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Hilos\Database\View\Collection\I18nCatalogUpdates as CatalogUpdateHistory;
use Hilos\Database\View\Item\I18nCatalogUpdate as CatalogUpdateView;
use Hilos\Hilos;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRequest;
use Hilos\I18n\Update\CatalogUpdateRun;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\I18n\Update\I18nCatalogUpdateAgent;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use Hilos\Tests\Unit\I18n\Update\ScriptedCatalogUpdateWork;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;

/** Exercises the production SQL transaction and ORM with a deterministic connection loss. */
final class CatalogHistoryConnectionTest extends TestCase
{
    use IsolatedTestTimeLimit;

    private const int COMMANDS_OUT_OF_SYNC = 2014;
    public const string FIXTURE_HOLDER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var ?array<string, mixed> */
    public static ?array $row = null;
    /** @var ?array<string, mixed> */
    private static ?array $historyNeighbor = null;
    /** @var ?array<string, mixed> */
    public static ?array $committingRow = null;
    /** @var array<int, array<string, mixed>> */
    public static array $writes = [];
    /** @var array<int, array<string, mixed>> */
    public static array $committingWrites = [];
    public static int $connections = 0;
    public static int $begins = 0;
    public static int $commits = 0;
    public static int $sentCommits = 0;
    public static int $savepoints = 0;
    public static int $savepointRollbacks = 0;
    public static int $savepointReleases = 0;
    public static int $ordinaryValue = 0;
    public static int $committingOrdinaryValue = 0;
    public static int $stateProbes = 0;
    public static int $multiQueryProbes = 0;
    public static string $serverInfo = '11.8.0-MariaDB';
    public static bool $failSavepointRollback = false;
    public static bool $failRelease = false;
    public static int $rollbacks = 0;
    public static int $historyChanges = 0;
    public static int $locks = 0;
    public static int $closes = 0;
    public static int $sqlQueries = 0;
    public static int $advanceError = 0;
    public static int $storeError = 0;
    public static bool $failClose = false;
    public static bool $failFree = false;
    public static bool $failRollback = false;
    private static int $statementError = 0;
    public static bool $abortOnTimeout = false;
    public static bool $rollbackOnTimeout = false;
    private static bool $failStateProbe = false;
    private static bool $missBeginEvent = false;
    public static bool $replaceOnTimeout = false;
    public static int $serverRollbacks = 0;
    private static int $evidenceReads = 0;
    public static ?int $witnessError = null;
    public static bool $falseCommit = false;
    public static bool $falseBegin = false;
    public static bool $falseWitness = false;
    public static int $errorCode = 0;
    private static bool $busy = false;
    private static bool $loseEvidenceRead = false;
    public static bool $loseDrain = false;
    public static bool $loseCommit = false;
    public static ?ErrorException $commitWarning = null;
    public static ?ErrorException $releaseWarning = null;
    public static bool $releaseBeforeWarning = false;
    /** @var array<string, ErrorException|mysqli_sql_exception|RuntimeException> */
    private static array $driverFailures = [];
    private static ?string $abortAtDriverPhase = null;
    public static ?string $probeSql = null;
    public static bool $falseProbe = false;
    public static bool $extraProbeResult = false;
    public static bool $falseBuffer = false;
    private static string $threadAfterBegin = '18446744073709551615';
    private static bool $omitEventAfterBegin = false;
    /** @var list<?string> If supplied, use these readings in place of the driver counter. */
    public static array $queryReadings = [];
    public static bool $refuseCommit = false;
    public static bool $refuseCommitLocally = false;
    public static int $commitRefusalCode = DeadlockDetectedException::MYSQL_ERROR_CODE;
    private static bool $expectNonlockingReload = false;
    private static bool $loseUpdate = false;
    private static bool $loseReadBack = false;
    private static bool $loseHistoryRead = false;
    private static int $historyReads = 0;
    private static int $openAttemptScans = 0;
    private static bool $loseOpenAttemptScan = false;

    private ?string $cleanupLog = null;

    private function captureCleanupLog(): void
    {
        $this->cleanupLog = (string)tempnam(sys_get_temp_dir(), 'hilos-transaction-cleanup');
        Logger::setLogFile($this->cleanupLog);
    }

    protected function tearDown(): void
    {
        if ($this->cleanupLog !== null) {
            Logger::resetLogFile();
            unlink($this->cleanupLog);
        }
    }

    /**
     * The connection double replaces PHP driver functions for the whole process.
     * A stand gateway cannot pick the DML send and the subsequent row read independently.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheNextWriteReopensTheLinkAfterBothLossesAndAnnouncesOnlyCommittedChanges(): void
    {
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqli.php';
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqliResult.php';
        Database::configure(database: 'catalog_history_test');
        self::$loseUpdate = true;
        self::$loseReadBack = true;
        $initial = CatalogUpdateEntity::fromRow([
            'id' => 1,
            'kind' => 'external',
            'run_id' => str_repeat('a', 32),
            'started_at' => 100,
        ]);
        self::$row = $initial->toArray();
        $attempt = I18nCatalogUpdate::fromEntity($initial);
        $stale = I18nCatalogUpdate::fromEntity(CatalogUpdateEntity::fromRow(self::$row));
        $held = I18nCatalogUpdates::initEmpty();
        $held[1] = $stale;
        $view = new CatalogUpdateView($stale);
        $writer = 'catalog-history-connection-test';
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        TruthSourceRegistry::register(HilosDbContext::i18nCatalogUpdates, TruthSourceKeys::all(), $writer);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        $frame = ExecutionContext::push(new ExecutionFrame(agentId: $writer));
        self::claimFixtureHolder();
        $updates = [];
        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects($this->exactly(2))->method('onSourceChange')->willReturnCallback(
            static function (SourceChange $change) use (&$updates): void {
                $updates[] = $change->row;
            },
        );
        SourceChangeBus::subscribe($subscriber);
        $mirrorUpdates = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrorUpdates): void {
            $mirrorUpdates[] = $change->row;
        });
        SourceChangeBus::subscribe($mirror);

        try {
            $versions = new CatalogSourceVersions('48', null);
            try {
                $attempt->recordSources($versions, self::FIXTURE_HOLDER);
                self::fail('The source UPDATE lost its connection before reaching storage.');
            } catch (LostConnectionException) {
                self::assertNull(self::$row['cldr_version']);
                self::assertNull($attempt->cldrVersion);
                self::assertSame([], $updates);
            }
            self::$refuseCommit = true;
            try {
                $attempt->recordSources($versions, self::FIXTURE_HOLDER);
                self::fail('The database refused COMMIT for the source update.');
            } catch (DeadlockDetectedException) {
                self::assertNull(self::$row['cldr_version']);
                self::assertNull($attempt->cldrVersion);
                self::assertSame([], $updates);
            }
            self::assertTrue($attempt->recordSources($versions, self::FIXTURE_HOLDER));
            self::assertSame('48', self::$row['cldr_version']);
            self::assertTrue($attempt->recordSources($versions, self::FIXTURE_HOLDER));
            self::assertSame([['cldr_version' => '48']], $updates);

            Database::transactionStart();
            try {
                self::assertTrue($attempt->recordSources(new CatalogSourceVersions('49', null), self::FIXTURE_HOLDER));
                self::assertSame('49', $attempt->cldrVersion);
                self::assertSame('48', self::$row['cldr_version']);
            } finally {
                Database::transactionRollback();
            }
            self::assertSame('48', $attempt->toArray()['cldrVersion']);
            self::assertSame('48', $attempt->cldrVersion);
            self::assertSame('48', self::$row['cldr_version']);
            self::assertCount(1, $updates);
            self::assertSame([
                ['cldr_version' => '48'],
                ['cldr_version' => null],
                ['cldr_version' => '48'],
                ['cldr_version' => '49'],
                ['cldr_version' => '48'],
            ], $mirrorUpdates);

            try {
                $attempt->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER);
                self::fail('The result read lost its connection after the finish UPDATE.');
            } catch (LostConnectionException) {
                self::assertNull(self::$row['finished_at']);
                self::assertNull($attempt->finishedAt);
                self::assertCount(1, $updates);
            }
            self::$refuseCommit = true;
            try {
                $attempt->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER);
                self::fail('The database refused COMMIT for the finish.');
            } catch (DeadlockDetectedException) {
                self::assertNull(self::$row['finished_at']);
                self::assertNull($attempt->finishedAt);
                self::assertCount(1, $updates);
            }
            self::assertTrue($attempt->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
            self::assertFalse($attempt->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
            self::assertFalse($attempt->finish(CatalogUpdateOutcome::Failed, 1, 201, self::FIXTURE_HOLDER));
            self::assertSame(['finished_at' => 200, 'outcome' => 'succeeded', 'exit_code' => 0], $updates[1]);
            self::assertSame($updates[1], array_intersect_key(self::$row, $updates[1]));
            self::assertSame(200, $attempt->finishedAt);
            self::assertSame(5, self::$connections);
            self::assertSame(4, self::$closes, 'Both lost links and both server rollbacks retire their handles.');
            self::assertSame(['claim', 'sources', 'finish'], array_column(self::$writes, 'kind'));
            self::assertSame([1, 2, 3], array_keys(self::$writes));

            self::assertNull($stale->finishedAt);
            $afterFinish = $mirrorUpdates;
            Database::transactionStart();
            try {
                self::assertFalse($stale->finish(CatalogUpdateOutcome::Failed, 1, 201, self::FIXTURE_HOLDER));
                self::assertSame(200, $stale->finishedAt);
            } finally {
                Database::transactionRollback();
            }
            self::$expectNonlockingReload = true;
            self::assertSame(200, $stale->toArray()['finishedAt']);
            self::assertFalse(self::$expectNonlockingReload);
            self::assertSame(200, $stale->finishedAt);
            self::assertSame('succeeded', $stale->outcome);
            self::assertSame(200, $view->toArray()['finishedAt']);
            self::assertSame(200, $held->toArray()[1]['finishedAt']);
            self::assertSame($afterFinish, $mirrorUpdates);
        } finally {
            SourceChangeBus::reset();
            ExecutionContext::pop($frame);
            TruthSourceRegistry::unregisterAgent($writer);
        }
    }

    /** @return iterable<string, array{bool}> The prior transaction's eventual outcome */
    public static function commitOutcomes(): iterable
    {
        yield 'commit' => [true];
        yield 'rollback' => [false];
    }

    /**
     * The driver double separates the failure to drain, the unresolved COMMIT and a
     * post-insert subscriber failure. These boundaries would race on an external server.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testAnOpenIsUncertainOnlyAfterTheInsertHasSucceeded(bool $commit): void
    {
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqli.php';
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqliResult.php';
        Database::configure(database: 'catalog_history_test');
        $history = CatalogUpdateHistory::init();
        $history->setObjectCollection(I18nCatalogUpdates::initEmpty());
        $history->setActionsClass(I18nCatalogUpdatesActions::class);
        $writer = 'catalog-history-opener-test';
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        TruthSourceRegistry::register(HilosDbContext::i18nCatalogUpdates, TruthSourceKeys::all(), $writer);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        $frame = ExecutionContext::push(new ExecutionFrame(agentId: $writer));
        self::claimFixtureHolder();
        try {
            $run = new CatalogUpdateRun(str_repeat('b', 32), CatalogUpdateRequest::manual());
            Database::sql("SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `id` = ?", ['1']);
            self::$loseDrain = true;
            try {
                $history->actions->open($run, 100, self::FIXTURE_HOLDER);
                self::fail('Opening with a lost result from the previous statement must fail.');
            } catch (LostConnectionException $failure) {
                self::assertStringStartsWith('SELECT', $failure->getQuery());
            }
            self::assertNull(self::$row);
            self::assertNull(self::$committingRow);

            self::$loseCommit = true;
            try {
                $history->actions->open($run, 100, self::FIXTURE_HOLDER);
                self::fail('Opening with a lost reply to COMMIT must fail.');
            } catch (CatalogHistoryCommitUnknownException $failure) {
                self::assertInstanceOf(LostConnectionException::class, $failure->getPrevious());
                $pending = $failure->commit;
            }
            self::assertFalse(Database::hasOpenTransactions());
            self::assertFalse(Database::isConnected());
            self::assertNull($pending->isCommitted());
            self::assertSame(self::$committingWrites[2]['operation_id'], $pending->writes[0]->operationId);
            self::assertSame(1, $pending->writes[0]->historyId);
            self::assertNull($pending->writes[0]->history->id);
            self::assertNull(self::$row);
            self::assertSame($run->runId, self::$committingRow['run_id']);
            try {
                $history->attemptAfterOpenFailure($run->runId);
                self::fail('The unresolved insert must not be reported absent.');
            } catch (LockWaitTimeoutException) {
                self::assertNull(self::$row);
            }

            self::$writes = $commit ? self::$committingWrites : self::$writes;
            self::$row = $commit ? self::$committingRow : null;
            self::assertSame($commit ? true : null, $pending->isCommitted());
            self::$committingRow = null;
            self::assertSame($commit ? $run->runId : null, $history->attemptAfterOpenFailure($run->runId)?->runId);
            self::assertNull($history->attemptAfterOpenFailure(str_repeat('c', 32)));
            if ($commit) {
                return;
            }

            $subscriber = $this->createStub(SourceMirrorSubscriberInterface::class);
            $subscriber->method('onSourceChange')->willReturnCallback(static function (SourceChange $change): void {
                if ($change->mutationType === TableMutationType::Create) {
                    throw new RuntimeException('Mirror did not accept the stored row');
                }
            });
            $changes = [];
            $observer = $this->createStub(SourceMirrorSubscriberInterface::class);
            $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$changes): void {
                $changes[] = [$change->mutationType, $change->sourceId];
            });
            SourceChangeBus::subscribe($observer);
            SourceChangeBus::subscribe($subscriber);
            $commits = self::$commits;
            $rollbacks = self::$rollbacks;
            try {
                $history->actions->open($run, 100, self::FIXTURE_HOLDER);
                self::fail('Opening with a failed collection announcement must fail.');
            } catch (SourceChangeSubscriberException $failure) {
                self::assertStringContainsString('Mirror did not accept', $failure->getMessage());
            }
            self::assertSame($commits, self::$commits);
            self::assertSame($rollbacks + 1, self::$rollbacks);
            self::assertSame([[TableMutationType::Create, '1'], [TableMutationType::Delete, '1']], $changes);
            self::assertNull(self::$row);
            self::assertSame(['claim'], array_column(self::$writes, 'kind'));
            self::assertNull($history->attemptAfterOpenFailure($run->runId));
        } finally {
            SourceChangeBus::reset();
            ExecutionContext::pop($frame);
            TruthSourceRegistry::unregisterAgent($writer);
        }
    }

    /** @return iterable<string, array{class-string<DatabaseRuntimeException>, int}> First-position refusals */
    public static function firstPositionRefusals(): iterable
    {
        yield 'committed competitor' => [DuplicateEntryException::class, DuplicateEntryException::MYSQL_ERROR_CODE];
        yield 'uncommitted competitor' => [LockWaitTimeoutException::class, LockWaitTimeoutException::MYSQL_ERROR_CODE];
    }

    /**
     * The driver double separates an occupied tail from a conflicting INSERT without a timed race.
     *
     * @param class-string<DatabaseRuntimeException> $exception Exception mapped from the server error
     * @param int $error Server error when attempting the first position
     */
    #[DataProvider('firstPositionRefusals')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheTailIsLockedBeforeDmlAndAnOccupiedPositionRollsBackBothTables(string $exception, int $error): void
    {
        $history = self::mount();
        self::$busy = true;
        try {
            $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
            self::fail('The predecessor is locked.');
        } catch (LockWaitTimeoutException $failure) {
            self::assertStringEndsWith('FOR UPDATE NOWAIT', $failure->getQuery());
            self::assertSame(0, self::$historyChanges);
        }
        self::$busy = false;
        self::$witnessError = $error;
        try {
            $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
            self::fail('The witness cannot take the first position.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertInstanceOf($exception, $failure);
            self::assertStringStartsWith('SET STATEMENT innodb_lock_wait_timeout=0 FOR INSERT INTO ', $failure->getQuery());
            self::assertSame($error, $failure->getCode());
            self::assertSame(1, self::$historyChanges);
            self::assertNull(self::$row);
            self::assertSame([], self::$writes);
            self::assertFalse(Database::hasOpenTransactions());
        }
        self::$witnessError = null;
        $event = $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
        self::assertSame($event->id, self::$writes[1]['history_id']);
        self::assertSame(2, self::$rollbacks);
        self::assertSame(1, self::$commits);
    }

    /** The double supplies the last representable position without filling the table. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSequenceEndsAtTheLastRepresentablePositionBeforeHistoryDml(): void
    {
        $history = self::mountClaimed();
        self::$writes[PHP_INT_MAX - 1] = [
            'id' => (string)(PHP_INT_MAX - 1),
            'operation_id' => str_repeat('f', 32),
            'kind' => 'built_in',
            'history_id' => 80,
            'holder_id' => self::FIXTURE_HOLDER,
        ];
        $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::assertSame('open', self::$writes[PHP_INT_MAX]['kind']);
        try {
            $event->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER);
            self::fail('No further position can be represented.');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString('No next catalog history position', $failure->getMessage());
        }
        self::assertSame(1, self::$historyChanges);
        self::assertNull(self::$row['finished_at']);
        self::assertNull($event->finishedAt);
    }

    /** An isolated driver sees the publication and the witness under exactly the two create grants. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPublicationCopiesTheHolderAndNeedsBothCreateGrants(): void
    {
        $history = self::mount();
        try {
            ExecutionContext::run(new ExecutionFrame(), static fn () => $history->actions->open(self::runRequest(), 100));
            self::fail('The process alone cannot open a run.');
        } catch (WriteNotAllowedException) {
            self::assertSame(0, self::$locks);
        }
        $writer = 'catalog-publication-test';
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogUpdates, $writer);
        $token = ExecutionContext::push(new ExecutionFrame(agentId: $writer));
        try {
            $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
            self::fail('The publication needs its own witness grant.');
        } catch (CreateNotAllowedException) {
            self::assertSame(0, self::$locks);
        }
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        try {
            $history->actions->open(self::runRequest(), 100);
            self::fail('The publication writer cannot open an external update.');
        } catch (WriteNotAllowedException) {
            self::assertSame(0, self::$locks);
        }
        $holder = str_repeat('d', 32);
        self::$writes[1] = [
            'id' => 1,
            'operation_id' => str_repeat('e', 32),
            'kind' => 'claim',
            'history_id' => null,
            'holder_id' => $holder,
        ];
        $event = $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
        self::assertSame('built_in', self::$row['kind']);
        self::assertSame('built_in', self::$writes[2]['kind']);
        self::assertSame($holder, self::$writes[2]['holder_id']);
        self::assertSame($event->id, self::$writes[2]['history_id']);
        ExecutionContext::pop($token);
        try {
            $history->actions->open(self::runRequest(), 100);
            self::fail('This writer has not acquired the stored claim.');
        } catch (WriteNotAllowedException) {
            self::assertSame(1, self::$historyChanges);
        }
        self::assertSame(1, self::$commits);
    }

    /** @return iterable<string, array{bool}> Whether a built-in event preceded startup */
    public static function preclaimHistory(): iterable
    {
        yield 'empty history' => [false];
        yield 'after a built-in event' => [true];
    }

    /** An ordinary history call made before startup finishes leaves the existing prefix intact. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('preclaimHistory')]
    public function testOpeningRequiresAClaimEvenWhenTheTailHasNoHolder(bool $published): void
    {
        $history = self::mount();
        if ($published) {
            $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
        }
        $prefix = self::$writes;
        $row = self::$row;
        $mutations = self::$historyChanges;
        self::assertNull(Hilos::$db->i18nCatalogWrites->currentHolder());

        try {
            $history->actions->open(self::runRequest(), 200);
            self::fail('Opening must wait for the startup claim.');
        } catch (WriteNotAllowedException) {
            self::assertSame($mutations, self::$historyChanges);
            self::assertSame($row, self::$row);
            self::assertSame($prefix, self::$writes);
            self::assertFalse(Database::hasOpenTransactions());
        }
    }

    /** The driver double exposes claim order and the actual history row writes independently. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClaimsFollowTheExpectedHolderAndLeaveHistoryAlone(): void
    {
        $history = self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        $first = str_repeat('a', 32);
        $second = str_repeat('b', 32);
        self::assertNull($evidence->currentHolder());
        self::assertTrue($evidence->actions->claim(null, $first));
        self::assertSame($first, $evidence->currentHolder());
        $event = $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
        self::assertTrue($evidence->actions->claim($first, $second));
        self::assertFalse($evidence->actions->claim($first, str_repeat('d', 32)));
        self::assertSame($second, $evidence->currentHolder());
        self::assertSame([1, 2, 3], array_keys(self::$writes));
        self::assertSame(['claim', 'built_in', 'claim'], array_column(self::$writes, 'kind'));
        self::assertSame([null, $event->id, null], array_column(self::$writes, 'history_id'));
        self::assertSame([$first, $first, $second], array_column(self::$writes, 'holder_id'));
        self::assertSame(1, self::$historyChanges);
        self::assertSame(0, self::$historyReads);
    }

    /** @return iterable<string, array{bool}> Whether an updater already owns history */
    public static function publicationHolderStates(): iterable
    {
        yield 'before the first claim' => [false];
        yield 'with an existing holder' => [true];
    }

    /** The driver lets Add-only resolve its own publication without changing the catalog holder. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('publicationHolderStates')]
    public function testAnAddOnlyWriterCanSettleItsPublicationWithoutTakingOwnership(bool $claimed): void
    {
        $history = self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        $holder = $claimed ? self::FIXTURE_HOLDER : null;
        if ($claimed) {
            self::assertTrue($evidence->actions->claim(null, $holder));
        }
        $prefix = self::$writes;
        $locks = self::$locks;
        $writer = 'built-in-publisher';
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogUpdates, $writer);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        $frame = ExecutionContext::push(new ExecutionFrame(agentId: $writer));
        try {
            try {
                $evidence->actions->claim($holder, str_repeat('b', 32));
                self::fail('Changing the holder requires Update on history.');
            } catch (WriteNotAllowedException) {
                self::assertSame($prefix, self::$writes);
                self::assertSame($locks, self::$locks);
            }

            self::$loseCommit = true;
            try {
                $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
                self::fail('Publication lost its COMMIT reply.');
            } catch (CatalogHistoryCommitUnknownException $failure) {
                $pending = $failure->commit;
            }
            self::assertSame($holder, $pending->writes[0]->holderId);
            self::assertFalse($pending->settle());
            self::assertFalse($pending->settle());
            self::assertSame($claimed ? ['claim', 'barrier'] : ['barrier'], array_column(self::$writes, 'kind'));
            self::assertSame($claimed ? [$holder, $holder] : [null], array_column(self::$writes, 'holder_id'));
            self::assertSame(0, self::$historyReads);
            self::assertNull(self::$row);
        } finally {
            ExecutionContext::pop($frame);
            TruthSourceRegistry::unregisterAgent($writer);
        }
    }

    /** Two logged-in writers contend for the same next witness through separate physical sessions. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testTheOldWriterCanOnlyFinishItsCommitBeforeTheReplacementClaim(bool $commit): void
    {
        $history = self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        $first = str_repeat('a', 32);
        $second = str_repeat('b', 32);
        self::assertTrue($evidence->actions->claim(null, $first));

        self::$loseCommit = true;
        try {
            $history->actions->open(self::runRequest(), 100, $first);
            self::fail('The previous writer lost its COMMIT reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::assertSame(2, $pending->writes[0]->id);
        self::assertSame($first, $pending->writes[0]->holderId);
        if ($commit) {
            self::$row = self::$committingRow;
            self::$writes = self::$committingWrites;
        }

        $replacement = 'replacement-catalog-writer';
        TruthSourceRegistry::register(HilosDbContext::i18nCatalogUpdates, TruthSourceKeys::all(), $replacement);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $replacement);
        $frame = ExecutionContext::push(new ExecutionFrame(agentId: $replacement));
        try {
            self::assertTrue($evidence->actions->claim($first, $second));
        } finally {
            ExecutionContext::pop($frame);
            TruthSourceRegistry::unregisterAgent($replacement);
        }
        self::assertSame($commit, $pending->settle());
        self::assertSame($commit, $pending->settle());
        self::assertSame($second, $evidence->currentHolder());
        self::assertSame(2, self::$connections);
        self::assertSame($commit ? ['claim', 'open', 'claim'] : ['claim', 'claim'], array_column(self::$writes, 'kind'));

        $writes = self::$writes;
        $row = self::$row;
        $mutations = self::$historyChanges;
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($history, $first): void {
                try {
                    $history->actions->open(self::runRequest(), 100, $first);
                    self::fail('The old writer lost its holder.');
                } catch (WriteNotAllowedException) {
                    // A caller cannot turn the refused pair into a commit.
                }
            });
            self::fail('The stale writer must roll back even when it catches the refusal.');
        } catch (TransactionNotOpenException) {
            self::assertSame($mutations, self::$historyChanges);
            self::assertSame($writes, self::$writes);
            self::assertSame($row, self::$row);
            self::assertFalse(Database::hasOpenTransactions());
        }
    }

    /** The driver returns a claimed position after losing COMMIT, without reading a history row. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testAnUncertainClaimChecksItsExactServiceWitness(bool $commit): void
    {
        self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        $holder = str_repeat('a', 32);
        self::$loseCommit = true;
        try {
            $evidence->actions->claim(null, $holder);
            self::fail('The claim lost its COMMIT reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(1, $pending->writes[0]->id);
        self::assertSame($holder, $pending->writes[0]->holderId);
        self::assertNull($pending->writes[0]->historyId);
        self::assertNull($pending->isCommitted());
        self::$writes = self::$committingWrites;
        self::$writes[1]['history_id'] = 1;
        self::assertNull($pending->isCommitted());

        if ($commit) {
            self::$writes[1]['history_id'] = null;
        } else {
            self::$writes = [];
            self::assertTrue($evidence->actions->claim(null, str_repeat('b', 32)));
        }
        self::assertSame($commit, $pending->isCommitted());
        self::assertSame($commit, $pending->isCommitted());
        self::assertSame(0, self::$historyReads);
        self::assertSame(0, self::$historyChanges);
        self::assertNull(self::$row);
    }

    /** The driver separates a pending opening from the durable history and its publications. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testTheUpdaterSettlesAnUnacceptedOpeningOnStop(bool $commit): void
    {
        $agent = self::updater();
        $agent->onStart();
        $work = new ScriptedCatalogUpdateWork();
        $changes = [];
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$changes): void {
            $changes[] = [$change->mutationType, $change->sourceId];
        });
        SourceChangeBus::subscribe($observer);

        self::$loseCommit = true;
        try {
            $agent->startUpdate(CatalogUpdateRequest::scheduled(), $work);
            self::fail('Opening lost its physical commit reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame('COMMIT', $failure->getQuery());
        }
        $runId = self::$committingRow['run_id'];
        self::assertSame('scheduled', self::$committingRow['trigger']);
        self::assertSame(['claim', 'open'], array_column(self::$committingWrites, 'kind'));
        self::assertNull(self::$row);
        self::assertNull($agent->activeRun());
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), $work));

        self::$busy = true;
        try {
            $agent->onStop();
            self::fail('The unresolved first missing position still has a writer.');
        } catch (LockWaitTimeoutException) {
            self::assertNull($agent->startUpdate(CatalogUpdateRequest::scheduled(), $work));
            self::assertSame([], $changes);
        }
        self::$busy = false;

        if ($commit) {
            self::$row = self::$committingRow;
            self::$writes = self::$committingWrites;
        }
        $agent->onStop();
        $agent->onStop();
        self::assertNull($agent->activeRun());
        self::assertSame([], $work->steps);
        self::assertSame(0, $work->closes);
        if ($commit) {
            self::assertSame($runId, self::$row['run_id']);
            self::assertSame('interrupted', self::$row['outcome']);
            self::assertSame(143, self::$row['exit_code']);
            self::assertSame(['claim', 'open', 'finish'], array_column(self::$writes, 'kind'));
            self::assertSame([[TableMutationType::Create, '1'], [TableMutationType::Update, '1']], $changes);
        } else {
            self::assertNull(self::$row);
            self::assertSame(['claim', 'barrier'], array_column(self::$writes, 'kind'));
            self::assertSame([], $changes);
        }
    }

    /** @return iterable<string, array{bool}> Whether work was accepted before the holder changes */
    public static function workAtHandover(): iterable
    {
        yield 'active run' => [true];
        yield 'idle agent' => [false];
    }

    /** A ready updater reads the holder only when there is work or a new request. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('workAtHandover')]
    public function testIdleTicksDoNotReadTheHolderButWorkStillRequiresIt(bool $active): void
    {
        $agent = self::updater();
        $agent->onStart();
        $queries = self::$sqlQueries;
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();
        self::assertSame($queries, self::$sqlQueries);

        $work = new ScriptedCatalogUpdateWork();
        $steps = [];
        if ($active) {
            $run = $agent->startUpdate(CatalogUpdateRequest::manual(), $work);
            self::assertNotNull($run);
            $agent->onTick();
            $steps = [$run];
            self::assertSame($steps, $work->steps);
        }

        $evidence = Hilos::$db->i18nCatalogWrites;
        self::assertTrue($evidence->actions->claim($evidence->currentHolder(), str_repeat('b', 32)));
        $queries = self::$sqlQueries;
        $agent->onTick();
        self::assertSame($queries + (int)$active, self::$sqlQueries);
        self::assertSame($steps, $work->steps);
        self::assertSame((int)$active, $work->closes);
        self::assertNull($agent->activeRun());

        $queries = self::$sqlQueries;
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        self::assertSame($queries + (int)!$active, self::$sqlQueries);
        if ($active) {
            self::assertNull(self::$row['finished_at']);
        } else {
            self::assertNull(self::$row);
        }
        self::assertSame($active ? ['claim', 'open', 'claim'] : ['claim', 'claim'], array_column(self::$writes, 'kind'));
        $agent->onStop();
        self::assertSame((int)$active, $work->closes);
    }

    /** The outcome of a lost startup commit is resolved before the first history scan. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testTheUpdaterCompletesItsOriginalStartupAfterAClaimReplyIsLost(bool $commit): void
    {
        $agent = self::updater();
        self::$loseCommit = true;
        try {
            $agent->onStart();
            self::fail('Startup lost the claim reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame('COMMIT', $failure->getQuery());
        }
        $candidate = self::$committingWrites[1];
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        self::assertSame(0, self::$openAttemptScans);

        self::$loseEvidenceRead = true;
        try {
            $agent->onTick();
            self::fail('The failed witness read must hold startup.');
        } catch (LostConnectionException) {
            self::assertSame(0, self::$openAttemptScans);
            self::assertSame([], self::$writes);
        }
        if ($commit) {
            self::$writes = self::$committingWrites;
        }
        $agent->onTick();
        self::assertSame(0, self::$openAttemptScans);
        $agent->onTick();
        self::assertSame(2, self::$openAttemptScans);
        self::assertSame($commit ? ['claim'] : ['barrier', 'claim'], array_column(self::$writes, 'kind'));
        $claim = self::$writes[array_key_last(self::$writes)];
        self::assertSame($candidate['holder_id'], $claim['holder_id']);
        if ($commit) {
            self::assertSame($candidate['operation_id'], $claim['operation_id']);
        } else {
            self::assertNotSame($candidate['operation_id'], $claim['operation_id']);
        }
        self::assertNotNull($agent->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
    }

    /** The driver retains the old startup's pending claim while a replacement acquires the first position. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAStartupWithACompetingClaimCannotTakeOwnershipFromTheReplacement(): void
    {
        $old = self::updater();
        self::$loseCommit = true;
        try {
            $old->onStart();
            self::fail('The startup claim lost its COMMIT reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame('COMMIT', $failure->getQuery());
        }
        self::assertSame(0, self::$openAttemptScans);
        self::assertNull($old->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        $oldHolder = self::$committingWrites[1]['holder_id'];

        $replacement = new I18nCatalogUpdateAgent();
        $replacement->onStart();
        $replacementHolder = self::$writes[1]['holder_id'];
        self::assertNotSame($oldHolder, $replacementHolder);

        $old->onTick();
        $old->onTick();
        $old->onTick();
        self::assertNull($old->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        self::assertSame(2, self::$openAttemptScans);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertSame($replacementHolder, self::$writes[1]['holder_id']);
        self::assertNotNull($replacement->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        self::assertSame($replacementHolder, self::$writes[2]['holder_id']);
    }

    /** @return iterable<string, array{bool}> Whether the old holder changes before the retry */
    public static function claimRetryOutcomes(): iterable
    {
        yield 'the writer still holds history' => [false];
        yield 'another instance has claimed history' => [true];
    }

    /** The previous holder can win the started claim's position with an ordinary history write. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('claimRetryOutcomes')]
    public function testStartupRetriesItsCandidateOnlyWhileThePreviousHolderStillOwnsHistory(bool $replaced): void
    {
        $old = self::updater();
        $old->onStart();
        $previousHolder = self::$writes[1]['holder_id'];
        $incoming = new I18nCatalogUpdateAgent();
        self::$loseCommit = true;
        try {
            $incoming->onStart();
            self::fail('The incoming claim lost its COMMIT reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame('COMMIT', $failure->getQuery());
        }
        $candidate = self::$committingWrites[2];
        self::assertSame('claim', $candidate['kind']);
        self::assertNotSame($previousHolder, $candidate['holder_id']);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));

        $work = new ScriptedCatalogUpdateWork();
        $run = $old->startUpdate(CatalogUpdateRequest::manual(), $work);
        self::assertNotNull($run);
        self::assertSame('open', self::$writes[2]['kind']);
        self::assertSame($previousHolder, self::$writes[2]['holder_id']);
        self::assertNotSame($candidate['operation_id'], self::$writes[2]['operation_id']);
        $prefix = self::$writes;
        $scans = self::$openAttemptScans;
        $incoming->onTick();
        self::assertSame($prefix, self::$writes);
        self::assertSame($scans, self::$openAttemptScans);
        self::assertNull($incoming->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));

        if ($replaced) {
            $other = str_repeat('d', 32);
            self::assertTrue(Hilos::$db->i18nCatalogWrites->actions->claim($previousHolder, $other));
            $prefix = self::$writes;
            $incoming->onTick();
            $incoming->onTick();
            self::assertSame($prefix, self::$writes);
            self::assertSame($scans, self::$openAttemptScans);
            self::assertNull(self::$row['finished_at']);
            self::assertNull($incoming->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
            return;
        }

        $incoming->onTick();
        self::assertSame($prefix, array_slice(self::$writes, 0, 2, preserve_keys: true));
        self::assertSame(['claim', 'open', 'claim', 'finish'], array_column(self::$writes, 'kind'));
        self::assertSame($candidate['holder_id'], self::$writes[3]['holder_id']);
        self::assertNotSame($candidate['operation_id'], self::$writes[3]['operation_id']);
        self::assertSame($candidate['holder_id'], self::$writes[4]['holder_id']);
        self::assertSame($scans + 2, self::$openAttemptScans);
        self::assertSame($run->runId, self::$row['run_id']);
        self::assertSame('interrupted', self::$row['outcome']);
        self::assertSame(143, self::$row['exit_code']);
        self::assertSame([], $work->steps);
    }

    /** @return iterable<string, array{bool, bool}> Pending write and physical commit outcome */
    public static function pendingUpdaterWrites(): iterable
    {
        yield 'stored sources' => [true, true];
        yield 'refused sources' => [true, false];
        yield 'stored finish' => [false, true];
        yield 'refused finish' => [false, false];
    }

    /**
     * The driver stops a physical commit at either boundary without calling the work again.
     *
     * @param bool $sources Whether the source snapshot is the uncertain write
     * @param bool $commit Whether the write stood despite the lost reply
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('pendingUpdaterWrites')]
    public function testTheUpdaterDoesNotRepeatWorkWhenSourcesOrFinishLoseTheCommitReply(bool $sources, bool $commit): void
    {
        $agent = self::updater();
        $agent->onStart();
        $work = new ScriptedCatalogUpdateWork();
        $work->answer = CatalogUpdateStep::Succeeded;
        if ($sources) {
            $work->versions = new CatalogSourceVersions('48', null);
        }
        $run = $agent->startUpdate(CatalogUpdateRequest::manual(), $work);
        self::assertNotNull($run);
        self::$loseCommit = true;
        try {
            $agent->onTick();
            self::fail('The write lost its physical commit reply.');
        } catch (LostConnectionException $failure) {
            self::assertSame('COMMIT', $failure->getQuery());
        }
        self::assertSame($sources ? 'sources' : 'finish', self::$committingWrites[3]['kind']);
        self::assertSame($sources ? 0 : 1, $work->closes);
        self::assertSame([$run], $work->steps);
        self::assertSame($run, $agent->activeRun());
        self::assertNull($agent->startUpdate(CatalogUpdateRequest::manual(), new ScriptedCatalogUpdateWork()));
        $finishedAt = self::$committingRow['finished_at'];
        self::$loseEvidenceRead = true;
        try {
            $agent->onStop();
            self::fail('A failed witness read must hold the original result.');
        } catch (LostConnectionException) {
            self::assertSame(1, $work->closes);
            self::assertSame($run, $agent->activeRun());
        }

        if ($commit) {
            self::$row = self::$committingRow;
            self::$writes = self::$committingWrites;
        }
        $agent->onTick();
        $agent->onTick();
        $agent->onTick();

        self::assertSame($run->runId, self::$row['run_id']);
        self::assertSame('succeeded', self::$row['outcome']);
        self::assertSame(0, self::$row['exit_code']);
        self::assertSame($sources ? '48' : null, self::$row['cldr_version']);
        if (!$sources) {
            self::assertSame($finishedAt, self::$row['finished_at']);
        }
        $kinds = ['claim', 'open'];
        if (!$commit) {
            $kinds[] = 'barrier';
        }
        if ($sources) {
            $kinds[] = 'sources';
        }
        $kinds[] = 'finish';
        self::assertSame($kinds, array_column(self::$writes, 'kind'));
        self::assertSame([$run], $work->steps);
        self::assertSame(1, $work->closes);
        self::assertNull($agent->activeRun());
    }

    /** The driver double keeps the committed prefix separate from a lost COMMIT's positions. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheBarrierClaimsOnlyTheFirstMissingPositionWithThePredecessorHolder(): void
    {
        self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        $first = str_repeat('a', 32);
        $second = str_repeat('b', 32);
        self::assertTrue($evidence->actions->claim(null, $first));

        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($evidence, $first, $second): void {
                self::assertTrue($evidence->actions->claim($first, $second));
                self::assertTrue($evidence->actions->claim($second, str_repeat('c', 32)));
                self::$loseCommit = true;
            });
            self::fail('The group lost its COMMIT reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertSame([2, 3], array_column($pending->writes, 'id'));
        self::$writes[2] = self::$committingWrites[2];
        self::assertNull($pending->settle());
        unset(self::$writes[2]);

        self::assertFalse($pending->settle());
        self::assertSame([1, 2], array_keys(self::$writes));
        self::assertSame(['claim', 'barrier'], array_column(self::$writes, 'kind'));
        self::assertSame([$first, $first], array_column(self::$writes, 'holder_id'));
        self::assertSame([null, null], array_column(self::$writes, 'history_id'));
        self::assertNotSame($pending->writes[0]->operationId, self::$writes[2]['operation_id']);
        self::assertFalse($pending->settle());
        self::assertSame(0, self::$historyReads);
        self::assertSame(0, self::$historyChanges);
    }

    /** The double can leave an unknown barrier empty or expose its exact position after COMMIT. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testALostBarrierReplyKeepsTheSamePosition(bool $commit): void
    {
        self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        self::$loseCommit = true;
        try {
            $evidence->actions->claim(null, str_repeat('a', 32));
            self::fail('The claim lost its COMMIT reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::$loseCommit = true;
        try {
            $pending->settle();
            self::fail('The barrier lost its COMMIT reply.');
        } catch (LostConnectionException) {
            self::assertSame('barrier', self::$committingWrites[1]['kind']);
        }
        $locks = self::$locks;
        self::assertNull($pending->settle());
        self::assertNull($pending->settle());
        self::assertSame($locks, self::$locks);
        self::assertSame([], self::$writes);

        if ($commit) {
            self::$writes = self::$committingWrites;
            self::$writes[1]['holder_id'] = str_repeat('d', 32);
            self::assertNull($pending->settle());
            self::$writes[1]['holder_id'] = null;
        } else {
            self::assertTrue($evidence->actions->claim(null, str_repeat('b', 32)));
        }
        self::assertFalse($pending->settle());
        self::assertSame([1], array_keys(self::$writes));
        self::assertSame(0, self::$historyReads);
        self::assertSame(0, self::$historyChanges);
    }

    /** Only the two history changes in the mixed group produce reactions and DB sync. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testAMixedClaimAndHistoryCommitPublishesOnlyItsHistoryFacts(bool $committed): void
    {
        $history = self::mount();
        $evidence = Hilos::$db->i18nCatalogWrites;
        Hilos::$sr = new SignalRouter();
        $changes = [];
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$changes): void {
            $changes[] = $change;
        });
        SourceChangeBus::subscribe($observer);

        $held = null;
        $holder = self::FIXTURE_HOLDER;
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($evidence, $history, $holder, &$held): void {
                self::assertTrue($evidence->actions->claim(null, $holder));
                $held = $history->actions->open(self::runRequest(), 100, $holder);
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), $holder));
                self::$loseCommit = true;
            });
            self::fail('The mixed group lost its COMMIT reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertSame(['claim', 'open', 'sources'], array_column($pending->writes, 'kind'));
        self::assertSame([null, 1, 1], array_column($pending->writes, 'historyId'));
        self::assertNull($held->id);
        self::assertSame([], $changes);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        if ($committed) {
            self::$row = self::$committingRow;
            self::$writes = self::$committingWrites;
        }
        $reads = self::$historyReads;
        self::assertSame($committed, $pending->settle());
        $queries = self::$sqlQueries;
        self::assertSame($committed, $pending->settle());
        self::assertSame($queries, self::$sqlQueries);
        if (!$committed) {
            self::assertSame(['barrier'], array_column(self::$writes, 'kind'));
            self::assertSame([1], array_keys(self::$writes));
            self::assertSame($reads, self::$historyReads);
            self::assertNull(self::$row);
            self::assertNull($held->id);
            self::assertSame([], $changes);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            return;
        }

        self::assertSame($reads + 1, self::$historyReads);
        self::assertSame($held, $history[1]);
        self::assertSame([TableMutationType::Create, TableMutationType::Update], array_column($changes, 'mutationType'));
        self::assertSame([HilosDbContext::i18nCatalogUpdates, HilosDbContext::i18nCatalogUpdates], array_column($changes, 'sourceKey'));
        self::assertSame(['1', '1'], array_column($changes, 'sourceId'));
        self::assertSame(self::runRequest()->runId, $changes[0]->row['runId']);
        self::assertNull($changes[0]->row['cldrVersion']);
        self::assertSame(['cldr_version' => '48'], $changes[1]->row);

        $create = Hilos::$sr->getNextQueuedSignal()?->data;
        $update = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $create);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $update);
        self::assertSame($changes[0]->row['runId'], $create->row['run_id']);
        self::assertNull($create->row['cldr_version']);
        self::assertSame($changes[1]->row, $update->row);
        self::assertSame($changes[1]->previous, $update->previous);
        self::assertSame(HilosDbContext::i18nCatalogUpdates, $create->collectionKey);
        self::assertSame(HilosDbContext::i18nCatalogUpdates, $update->collectionKey);
        self::assertSame('1', $create->idString);
        self::assertSame('1', $update->idString);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** A second session can expose a partial group, a changed row or an identical independent attempt. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testOnlyTheCompleteOriginalGroupCanConfirmTheCallback(bool $commit): void
    {
        $history = self::mountClaimed();
        $calls = 0;
        $announced = 0;
        $held = null;
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($history, &$calls, &$announced, &$held): void {
                $calls++;
                Database::afterCommit(static function () use (&$announced): void {
                    $announced++;
                });
                $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
                self::assertSame(2, self::$historyChanges);
                self::assertNull(self::$row);
                self::assertSame(['claim'], array_column(self::$writes, 'kind'));
                self::$loseCommit = true;
            });
            self::fail('The callback lost its physical commit reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
            self::assertInstanceOf(LostConnectionException::class, $failure->getPrevious());
        }
        self::assertSame(1, $calls);
        self::assertSame(0, $announced);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertFalse(Database::isConnected());
        self::assertNull($held->id);
        self::assertSame($held->getObject(), $pending->writes[0]->history);
        self::assertSame([2, 3], array_column($pending->writes, 'id'));
        self::assertSame(['open', 'sources'], array_column($pending->writes, 'kind'));
        self::assertSame(['cldr_version' => '48', 'flag_icons_version' => null], $pending->writes[1]->values);
        self::assertSame('48', self::$committingRow['cldr_version']);
        self::assertSame(['claim', 'open', 'sources'], array_column(self::$committingWrites, 'kind'));
        self::assertSame(array_column(array_slice(self::$committingWrites, 1), 'operation_id'), array_column($pending->writes, 'operationId'));
        self::assertCount(3, array_unique(array_column(self::$committingWrites, 'operation_id')));
        self::$loseEvidenceRead = true;
        try {
            $pending->isCommitted();
            self::fail('A failed check cannot resolve the group.');
        } catch (LostConnectionException) {
            self::assertSame(2, self::$connections);
        }
        self::assertNull($pending->isCommitted());
        self::$row = self::$committingRow;
        self::assertNull($pending->isCommitted());
        self::$writes = array_slice(self::$committingWrites, 0, 2, preserve_keys: true);
        self::assertNull($pending->isCommitted());
        self::$writes = self::$committingWrites;
        foreach ([
            'history_id' => 7,
            'holder_id' => str_repeat('d', 32),
            'kind' => 'finish',
            'operation_id' => str_repeat('e', 32),
        ] as $key => $other) {
            self::$writes[3][$key] = $other;
            self::assertNull($pending->isCommitted(), $key);
            self::$writes[3] = self::$committingWrites[3];
        }
        if ($commit) {
            self::$row['cldr_version'] = '49';
        } else {
            self::$writes[2]['operation_id'] = str_repeat('f', 32);
            self::assertNull($pending->isCommitted(), 'A competing first key contradicts our own second witness.');
            self::$writes[3]['operation_id'] = str_repeat('e', 32);
        }
        self::assertSame($commit, $pending->isCommitted());
        self::assertSame($commit, $pending->isCommitted());
        self::assertSame(0, $announced);
        self::assertSame(1, $calls);
        self::assertSame(1, self::$commits);
        self::assertSame(3, self::$connections);
    }

    /** The process-local driver separates a visible witness from a failing read of the history itself. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testHistoryPublicationFollowsTheOriginalGroupAndRepairsTheHeldView(bool $commit): void
    {
        $history = self::mountClaimed();
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $mirrors = [];
        $reactions = [];
        $nested = 0;
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors, &$nested): void {
            $mirrors[] = $change;
            if (count($mirrors) === 1) {
                Database::afterCommit(static function () use (&$nested): void {
                    $nested++;
                });
                // A mirror can report other work even for the same key before the outer publish returns.
                SourceChangeBus::publish(SourceChange::dbUpdated($change->sourceKey, $change->sourceId, ['cldr_version' => '47']));
                Hilos::$sr->queueDbSyncSignal(SignalConstants::DB_SYNC_UPDATED,
                    new DbSyncUpdatedSignalData($change->sourceKey, $change->sourceId, ['cldr_version' => '47']));
                SourceChangeBus::publish(SourceChange::dbCreated(HilosDbContext::settings, '1', ['id' => 1]));
                SourceChangeBus::publish(SourceChange::rtCreated('progress', '1', ['step' => 1]));
            }
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(
            static function (SourceChange $change, SourceChangeProvenance $provenance) use (&$reactions): void {
                $reactions[] = [$change, $provenance, ExecutionContext::currentRequestId(), Hilos::$sr->getNextQueuedSignal()?->data];
            },
        );
        SourceChangeBus::subscribe($observer);

        $receipt = new ReflectionProperty(JournalReceiptScope::class, 'ids');
        $before = $receipt->getValue();
        Database::transactionStart();
        try {
            $receipt->setValue(null, [['id' => 41, 'handovers' => 0, 'receipt' => null]]);
            $held = ExecutionContext::withOrigin(
                'tab-one',
                'open-request',
                static fn () => $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER),
            );
            $original = $held->getObject()->toArray();
            $receipt->setValue(null, [['id' => 42, 'handovers' => 0, 'receipt' => null]]);
            ExecutionContext::withOrigin('tab-two', 'sources-request', static function () use ($held): void {
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
            });
        } finally {
            $receipt->setValue(null, $before);
        }
        self::assertCount(5, $mirrors);
        self::assertSame($held->getObject(), $history[1]->getObject());
        self::$loseCommit = true;
        try {
            Database::transactionCommit();
            self::fail('The direct commit lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertNull($held->id);
        self::assertFalse(isset($history->getObjectCollection()[1]));
        self::assertSame(TableMutationType::Delete, $mirrors[6]->mutationType);
        self::assertSame([], $reactions);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertNull($pending->isCommitted());
        self::$writes = self::$committingWrites;
        self::$row = self::$committingRow;
        self::assertSame(['claim', 'open', 'sources'], array_column(self::$writes, 'kind'));
        self::assertSame('48', self::$row['cldr_version']);
        if (!$commit) {
            self::$writes[2]['operation_id'] = str_repeat('d', 32);
            self::$writes[3]['operation_id'] = str_repeat('e', 32);
            self::assertFalse($pending->isCommitted());
            self::assertFalse($pending->isCommitted());
            self::assertNull($held->id);
            self::assertFalse(isset($history->getObjectCollection()[1]));
            self::assertCount(7, $mirrors);
            self::assertSame([], $reactions);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertSame(0, $nested);
            return;
        }

        self::$loseHistoryRead = true;
        try {
            $pending->isCommitted();
            self::fail('A failed history read must leave publication pending.');
        } catch (LostConnectionException) {
            self::assertNull($held->id);
            self::assertSame([], $reactions);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }
        self::$row['cldr_version'] = '49';
        ExecutionContext::withOrigin('later', 'retry', static function () use ($pending): void {
            self::assertTrue($pending->isCommitted());
            self::assertSame('retry', ExecutionContext::currentRequestId());
        });
        $queries = self::$sqlQueries;
        self::assertTrue($pending->isCommitted());
        self::assertSame(1, $held->id);
        self::assertTrue($held->getObject()->isRelated());
        self::assertFalse($held->getObject()->hasChanges());
        self::assertSame($held->getObject(), $history->getObjectCollection()[1]);
        self::assertSame($held, $history[1]);
        self::assertSame('49', $held->cldrVersion);
        self::assertSame('49', $history->getObjectCollection()->toArray()[1]['cldrVersion']);
        self::assertSame($queries, self::$sqlQueries);
        self::assertCount(8, $mirrors);
        self::assertSame(TableMutationType::Create, $mirrors[7]->mutationType);
        self::assertSame('49', $mirrors[7]->row['cldrVersion']);
        self::assertCount(2, $reactions);
        self::assertSame($original, $reactions[0][0]->row);
        self::assertSame($mirrors[0], $reactions[0][0]);
        self::assertSame($mirrors[4], $reactions[1][0]);
        self::assertSame(['cldr_version' => '48'], $reactions[1][0]->row);
        self::assertSame(['cldr_version' => null], $reactions[1][0]->previous);
        self::assertSame(['open-request', 'sources-request'], array_column($reactions, 2));
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $reactions[0][3]);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $reactions[1][3]);
        self::assertNull($reactions[0][3]->row['cldr_version']);
        self::assertSame(['cldr_version' => '48'], $reactions[1][3]->row);
        self::assertSame(['cldr_version' => null], $reactions[1][3]->previous);
        foreach ($reactions as $i => [$change, $provenance, $request, $data]) {
            self::assertSame(SourceChangeProvenance::LocalWrite, $provenance);
            self::assertSame(HilosDbContext::i18nCatalogUpdates, $data->collectionKey);
            self::assertSame('1', $data->idString);
            self::assertSame(['tab-one', 'tab-two'][$i], $change->origin);
            self::assertSame($change->origin, $data->origin);
            self::assertSame($request, $change->originRequestId);
            self::assertSame($request, $data->originRequestId);
            self::assertSame(41 + $i, $data->receiptId);
            self::assertSame('catalog-history-writer', $data->writerAgentId);
            self::assertTrue(Hilos::$sr->shouldSkipDbSyncApply($data->emitter));
        }
        self::assertSame(0, $nested);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return iterable<string, array{bool}> Failure reporting boundaries */
    public static function announcementScopes(): iterable
    {
        yield 'inside a handler' => [true];
        yield 'outside a handler' => [false];
    }

    /** The isolated driver commits before a reaction can recheck the same lost reply. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('announcementScopes')]
    public function testHistoryPublicationReportsTheFirstFailureAfterTheRemainingFacts(bool $handler): void
    {
        $history = self::mountClaimed();
        Hilos::$sr = new SignalRouter();
        $seen = [];
        $pending = null;
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$seen, &$pending, $history): void {
            $seen[] = [$change->mutationType, $history[1]->cldrVersion, count(self::$writes)];
            if (count($seen) === 1) {
                self::assertTrue($pending->isCommitted());
                throw new RuntimeException('Creation reaction failed');
            }
        });
        SourceChangeBus::subscribe($observer);
        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($history): void {
                $attempt = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
                $attempt->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER);
                self::$loseCommit = true;
            });
            self::fail('The callback lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::$writes = self::$committingWrites;
        self::$row = self::$committingRow;
        if ($handler) {
            Database::handlerStart();
            self::assertTrue($pending->isCommitted());
            $owed = Database::handlerEnd();
            self::assertCount(1, $owed);
            $failure = $owed[0];
        } else {
            try {
                $pending->isCommitted();
                self::fail('A post-commit failure outside a handler must reach the caller.');
            } catch (AnnouncementFailedException $caught) {
                $failure = $caught;
            }
        }
        self::assertInstanceOf(AnnouncementFailedException::class, $failure);
        self::assertInstanceOf(SourceChangeSubscriberException::class, $failure->getPrevious());
        self::assertSame('Creation reaction failed', $failure->getPrevious()->getPrevious()->getMessage());
        self::assertTrue($pending->isCommitted());
        self::assertSame([], Database::handlerEnd());
        self::assertSame([[TableMutationType::Create, '48', 3], [TableMutationType::Update, '48', 3]], $seen);
        self::assertInstanceOf(DbSyncCreatedSignalData::class, Hilos::$sr->getNextQueuedSignal()->data);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, Hilos::$sr->getNextQueuedSignal()->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(1, self::$commits);
    }

    /** Only the driver double can remove the row after COMMIT but before its caller reads the evidence. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryPublicationAfterDeletionCannotRestoreTheRow(): void
    {
        $history = self::mountClaimed();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $cached = $history[1];
        Hilos::$sr = new SignalRouter();
        $seen = [];
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$seen, $history): void {
            $seen[] = [$change->row, isset($history[1])];
        });
        SourceChangeBus::subscribe($observer);
        self::$loseCommit = true;
        try {
            $held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER);
            self::fail('The update lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::assertSame($cached, $history[1]);
        self::$writes = self::$committingWrites;
        self::$row = null;
        self::assertTrue($pending->isCommitted());
        self::assertTrue($pending->isCommitted());
        self::assertSame([[['cldr_version' => '48'], false]], $seen);
        self::assertSame([], $history->getObjectCollection()->toArray());
        self::assertNull($history[1] ?? null);
        $data = Hilos::$sr->getNextQueuedSignal()->data;
        self::assertSame(['cldr_version' => '48'], $data->row);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertTrue(DbSyncApplicator::applyUpdated($data, skipSelfBroadcastCheck: false)->accepted);
        self::assertNull($history[1] ?? null);
        self::assertCount(1, $seen);
    }

    /** The driver keeps the second context's first load inside the transaction whose COMMIT reply is lost. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryPublicationRestoresTheCachedViewsInBothContexts(): void
    {
        $history = self::mountClaimed();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $first = $history[1];
        $firstObject = $first->getObject();
        $otherDb = new class extends HilosDbContext {};
        $otherDb->configure();
        $otherHistory = $otherDb->i18nCatalogUpdates;
        $mirrors = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors): void {
            $mirrors[] = $change;
        });
        SourceChangeBus::subscribe($mirror);
        $reactions = [];
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$reactions): void {
            $reactions[] = $change;
        });
        SourceChangeBus::subscribe($observer);
        Hilos::$sr = new SignalRouter();

        Database::transactionStart();
        self::assertTrue($first->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
        self::assertFalse(isset($otherHistory->getObjectCollection()[1]));
        $second = $otherHistory[1];
        $secondObject = $second->getObject();
        self::assertTrue($second->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
        self::assertNotSame($history->getObjectCollection(), $otherHistory->getObjectCollection());
        self::assertNotSame($first, $second);
        self::assertNotSame($firstObject, $secondObject);
        self::assertSame($first, $history[1]);
        self::assertSame($second, $otherHistory[1]);
        self::assertSame($firstObject, $history->getObjectCollection()[1]);
        self::assertSame($secondObject, $otherHistory->getObjectCollection()[1]);
        self::assertSame('48', $second->cldrVersion);

        self::$loseCommit = true;
        try {
            Database::transactionCommit();
            self::fail('The completed transaction lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertSame([], $reactions);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertFalse(isset($otherHistory->getObjectCollection()[1]));
        self::$row = self::$committingRow;
        self::$writes = self::$committingWrites;
        $mirrors = [];
        $reads = self::$historyReads;
        self::assertTrue($pending->isCommitted());
        $queries = self::$sqlQueries;
        self::assertTrue($pending->isCommitted());
        self::assertSame($reads + 1, self::$historyReads);
        self::assertSame([TableMutationType::Update, TableMutationType::Create], array_column($mirrors, 'mutationType'));
        self::assertSame($firstObject, $history->getObjectCollection()[1]);
        self::assertSame($secondObject, $otherHistory->getObjectCollection()[1]);
        self::assertSame($first, $history[1]);
        self::assertSame($second, $otherHistory[1]);
        self::assertSame('48', $first->cldrVersion);
        self::assertSame('48', $second->cldrVersion);
        self::assertSame(200, $first->finishedAt);
        self::assertSame(200, $second->finishedAt);
        self::assertSame($queries, self::$sqlQueries);

        $diffs = [['cldr_version' => '48'], ['finished_at' => 200, 'outcome' => 'succeeded', 'exit_code' => 0]];
        $previous = [['cldr_version' => null], ['finished_at' => null, 'outcome' => null, 'exit_code' => null]];
        self::assertSame($diffs, array_column($reactions, 'row'));
        self::assertSame($previous, array_column($reactions, 'previous'));
        foreach ($reactions as $i => $reaction) {
            $fact = Hilos::$sr->getNextQueuedSignal()->data;
            self::assertInstanceOf(DbSyncUpdatedSignalData::class, $fact);
            self::assertSame('1', $reaction->sourceId);
            self::assertSame($reaction->sourceId, $fact->idString);
            self::assertSame($diffs[$i], $fact->row);
            self::assertSame($previous[$i], $fact->previous);
        }
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return iterable<string, array{string, string, bool}> Global holding, writer entrance and later deletion */
    public static function historyPublicationReaders(): iterable
    {
        yield 'wrapper, writer loaded during transaction' => ['view', 'new view', false];
        yield 'wrapper, writer already loaded' => ['view', 'held view', false];
        yield 'wrapper, later deleted' => ['view', 'new view', true];
        yield 'object only, writer already loaded' => ['object', 'held view', false];
        yield 'wrapper, distinct direct writer' => ['view', 'object', false];
        yield 'cold global key, writer with wrapper' => ['cold', 'new view', false];
        yield 'cold global key, direct writer' => ['cold', 'object', false];
    }

    /** The driver supplies the lost commit reply and lets the first original reaction inspect both caches. */
    #[DataProvider('historyPublicationReaders')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryPublicationRepairsTheNonWritingGlobalReader(string $holding, string $writer, bool $deleted): void
    {
        $history = self::mountClaimed();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $objects = $history->getObjectCollection();
        $objects->clearInMemory();
        $history->forgetCachedItem(1);
        $view = $holding === 'view' ? $history[1] : null;
        $reader = $holding === 'cold' ? null : $objects[1];
        $otherDb = new class extends HilosDbContext {};
        $otherDb->configure();
        $otherHistory = $otherDb->i18nCatalogUpdates;
        if ($deleted) {
            $objects->preloadAll();
            $otherHistory->getObjectCollection()->preloadAll();
        }
        $otherView = $writer === 'held view' ? $otherHistory[1] : null;

        Hilos::$sr = new SignalRouter();
        Database::transactionStart();
        if ($writer !== 'object') {
            $otherView ??= $otherHistory[1];
        }
        $author = $otherView?->getObject() ?? I18nCatalogUpdate::fromEntity(CatalogUpdateEntity::fromRow(self::$row));
        self::assertNotSame($reader, $author);

        $reactions = [];
        $inspect = static function () use ($objects, $history, $otherHistory, $reader, $view, $author, $otherView, $deleted): void {
            self::assertSame(!$deleted, $author->isAvailableForRead());
            self::assertSame($deleted ? null : '48', $author->valueForColumn(CatalogUpdateEntity::cldr_version));
            if ($otherView !== null) {
                self::assertSame($deleted ? null : $otherView, $otherHistory[1] ?? null);
            }
            if ($reader === null) {
                self::assertFalse(isset($objects[1]), 'Confirmation must leave the global key cold.');
                return;
            }
            if ($deleted) {
                self::assertFalse(isset($objects[1]));
                self::assertFalse($reader->isAvailableForRead());
                self::assertNull($history[1] ?? null);
                return;
            }
            self::assertSame($reader, $objects[1]);
            self::assertSame('48', $reader->cldrVersion);
            self::assertSame($view, $history->cachedItemForObject(1, $reader));
            if ($view !== null) {
                self::assertSame($view, $history[1]);
            }
        };
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$reactions, $inspect): void {
            $reactions[] = [$change->row, $change->previous];
            $inspect();
        });
        SourceChangeBus::subscribe($observer);

        $versions = new CatalogSourceVersions('48', null);
        self::assertTrue($otherView === null
            ? $author->recordSources($versions, self::FIXTURE_HOLDER)
            : $otherView->actions->recordSources($versions, self::FIXTURE_HOLDER));
        self::assertNull($reader?->valueForColumn(CatalogUpdateEntity::cldr_version));
        $queries = self::$sqlQueries;
        self::$loseCommit = true;
        try {
            Database::transactionCommit();
            self::fail('The completed transaction lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::assertSame($queries, self::$sqlQueries);
        self::$writes = self::$committingWrites;
        self::$row = $deleted ? null : self::$committingRow;

        $reads = self::$historyReads;
        self::$loseHistoryRead = true;
        try {
            $pending->isCommitted();
            self::fail('The first read-back must fail.');
        } catch (LostConnectionException) {
            self::assertSame($reads + 1, self::$historyReads);
            self::assertSame($reader !== null, isset($objects[1]));
            self::assertSame($deleted || $writer === 'held view', isset($otherHistory->getObjectCollection()[1]));
            self::assertNull($reader?->valueForColumn(CatalogUpdateEntity::cldr_version));
            self::assertNull($author->valueForColumn(CatalogUpdateEntity::cldr_version));
            self::assertSame([], $reactions);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }

        self::assertTrue($pending->isCommitted());
        $inspect();
        self::assertTrue($pending->isCommitted());
        self::assertSame($reads + 2, self::$historyReads);
        self::assertSame([[['cldr_version' => '48'], ['cldr_version' => null]]], $reactions);
        $fact = Hilos::$sr->getNextQueuedSignal()->data;
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $fact);
        self::assertSame('1', $fact->idString);
        self::assertSame($reactions[0], [$fact->row, $fact->previous]);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The driver keeps the earlier release distinct from the committed write and the later stored value. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryPublicationKeepsTheOriginalPreviousValueAndRepairsTheCurrentMirror(): void
    {
        $history = self::mountClaimed();
        $attempt = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $cached = $history[1];
        self::assertTrue($attempt->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
        Hilos::$sr = new SignalRouter();
        $mirrors = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors): void {
            $mirrors[] = $change;
        });
        SourceChangeBus::subscribe($mirror);
        self::$loseCommit = true;
        try {
            $attempt->actions->recordSources(new CatalogSourceVersions('49', null), self::FIXTURE_HOLDER);
            self::fail('The second release lost its commit reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }

        self::assertSame('48', $cached->cldrVersion);
        self::$row = self::$committingRow;
        self::$writes = self::$committingWrites;
        self::$row['cldr_version'] = '50';
        self::assertTrue($pending->isCommitted());
        self::assertSame($cached, $history[1]);
        self::assertSame('50', $attempt->cldrVersion);
        self::assertFalse($attempt->getObject()->hasChanges());
        self::assertSame([['cldr_version' => '49'], ['cldr_version' => '48'], ['cldr_version' => '50']], array_column($mirrors, 'row'));
        self::assertSame(['cldr_version' => '48'], $mirrors[2]->previous);
        $data = Hilos::$sr->getNextQueuedSignal()->data;
        self::assertSame(['cldr_version' => '48'], $data->previous);
        self::assertSame(['cldr_version' => '49'], $data->row);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The process-local driver lets storage move ahead of both kinds of incoming fact, then disappear. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryReceiverRefreshesHeldRowsAndKeepsUnheldKeysLazy(): void
    {
        $history = self::mountClaimed();
        $attempt = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $view = $history[1];
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);
        $key = HilosDbContext::i18nCatalogUpdates;
        $created = new DbSyncCreatedSignalData($key, '1', self::$row);
        $updated = new DbSyncUpdatedSignalData($key, '1', ['cldr_version' => '48'], previous: ['cldr_version' => null]);
        self::$row['cldr_version'] = '49';
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated($updated);
            self::fail('A lost primary read must leave the held object awaiting a fresh answer.');
        } catch (LostConnectionException) {
            self::assertNull($view->getObject()->valueForColumn(CatalogUpdateEntity::cldr_version));
        }
        self::assertSame('49', $history->getObjectCollection()->toArray()[1]['cldrVersion']);
        self::$row['flag_icons_version'] = '7.5';
        self::assertTrue(DbSyncApplicator::applyUpdated($updated)->memoryChanged);
        self::assertSame('7.5', $view->flagIconsVersion);
        self::assertSame('49', $attempt->cldrVersion);
        self::assertSame($view, $history[1]);
        self::assertFalse($view->getObject()->hasChanges());
        self::$row['finished_at'] = 200;
        self::assertTrue(DbSyncApplicator::applyCreated($created, originNodeId: 'peer')->memoryChanged);
        self::assertSame(200, $view->finishedAt);
        self::assertSame(200, $history->getObjectCollection()->toArray()[1]['finishedAt']);
        self::assertFalse(DbSyncApplicator::applyUpdated($updated, originNodeId: 'peer')->memoryChanged);
        self::$row = null;
        self::assertTrue(DbSyncApplicator::applyUpdated($updated)->memoryChanged);
        self::assertNull($history[1] ?? null);
        $queries = self::$sqlQueries;
        self::assertFalse(DbSyncApplicator::applyUpdated($updated)->memoryChanged);
        self::assertFalse(DbSyncApplicator::applyCreated($created, originNodeId: 'peer')->memoryChanged);
        self::assertSame($queries, self::$sqlQueries);
        self::assertFalse(DbSyncApplicator::applyCreated($created)->memoryChanged);
        self::assertSame([], $history->getObjectCollection()->toArray());
        self::$row = $created->row;
        self::$row['cldr_version'] = '50';
        $result = DbSyncApplicator::applyCreated($created);
        self::assertTrue($result->accepted);
        self::assertFalse($result->memoryChanged);
        self::assertSame($queries, self::$sqlQueries);
        self::assertSame('50', $history[1]->cldrVersion);
        self::assertNotSame($view, $history[1]);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The driver fails the update's read without failing the later worker message. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryReceiverDeleteClosesPendingReadBeforeNotifyingConsumers(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $view = $history[1];
        $objects = $history->getObjectCollection();
        self::assertSame($view->getObject(), $objects[1]);
        $snapshot = $view->toArray();
        $mirrors = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors): void {
            $mirrors[] = $change;
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);
        $key = HilosDbContext::i18nCatalogUpdates;
        $delete = new DbSyncDeletedSignalData($key, '1', array_replace(self::$row, ['cldr_version' => '48']));
        $consumer = $this->createMock(AbstractAgent::class);
        $consumer->expects(self::exactly(2))->method('onSignalDbSyncDeleted')->with(self::identicalTo($delete));
        $worker = $this->workerWithConsumer($consumer);

        $reads = self::$historyReads;
        self::$loseHistoryRead = true;
        try {
            $worker->handleDaemonMessage(new WorkerDbSyncUpdatedMessageDTO(
                new DbSyncUpdatedSignalData($key, '1', ['cldr_version' => '48']),
            ));
            self::fail('The worker update must leave the held row awaiting a fresh answer.');
        } catch (LostConnectionException) {
            self::assertSame($reads + 1, self::$historyReads);
            self::assertTrue(isset($objects[1]));
        }

        self::$row = null;
        $reads = self::$historyReads;
        $message = new WorkerDbSyncDeletedMessageDTO($delete);
        $worker->handleDaemonMessage($message);
        $worker->handleDaemonMessage($message);
        self::assertSame($reads, self::$historyReads);
        self::assertFalse(isset($objects[1]));
        self::assertNull($history->cachedItemForObject(1, $view->getObject()));
        self::assertCount(1, $mirrors);
        self::assertSame(TableMutationType::Delete, $mirrors[0]->mutationType);
        self::assertSame($snapshot, $mirrors[0]->row);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        try {
            $history[1];
            self::fail('Required access must report the missing item.');
        } catch (ItemNotFoundException) {
            self::assertNull($history[1] ?? null);
        }

        $reads = self::$historyReads;
        try {
            $view->toArray();
            self::fail('A retained reference must report the confirmed deletion.');
        } catch (DatabaseException $failure) {
            self::assertSame('The synchronized catalog update no longer exists.', $failure->getMessage());
            self::assertSame($reads, self::$historyReads);
        }
    }

    /** @return iterable<string, array{string, 1?: bool}> The first read after a failed refresh, optionally through a manual view */
    public static function historyReadEntrances(): iterable
    {
        yield 'optional view' => ['optional'];
        yield 'required view' => ['required'];
        yield 'object key' => ['object'];
        yield 'view collection serialization' => ['view array'];
        yield 'object collection serialization' => ['object array'];
        yield 'manual view lookup' => ['required', true];
        yield 'manual view serialization' => ['view array', true];
    }

    /** The driver loses two reads so the collection has to distinguish a failed check from an absent row. */
    #[DataProvider('historyReadEntrances')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryReadHandlesAbsenceAfterARefreshFailure(string $entrance, bool $manual = false): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $objects = $history->getObjectCollection();
        $objects->preloadAll();
        $view = $history[1];
        if ($manual) {
            $history = CatalogUpdateHistory::initEmpty();
            $history->add($view);
        }
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, '1', ['cldr_version' => '48']));
            self::fail('The worker read must fail before the first collection access.');
        } catch (LostConnectionException) {
            self::assertTrue(isset($objects[1]));
        }

        $read = static fn () => match ($entrance) {
            'optional' => $history[1] ?? null,
            'required' => $history[1],
            'object' => $objects[1],
            'view array' => $history->toArray(),
            'object array' => $objects->toArray(),
        };
        $reads = self::$historyReads;
        self::$row = null;
        self::$loseHistoryRead = true;
        try {
            $read();
            self::fail('A failed check cannot answer for the pending row.');
        } catch (DatabaseException $failure) {
            self::assertInstanceOf(LostConnectionException::class, $failure->getPrevious());
            self::assertSame($reads + 1, self::$historyReads);
            self::assertTrue(isset($objects[1]));
        }

        if ($entrance === 'required') {
            try {
                $read();
                self::fail('Required access must report the missing item.');
            } catch (ItemNotFoundException) {
                self::assertSame($reads + 2, self::$historyReads);
            }
        } else {
            self::assertSame(in_array($entrance, ['view array', 'object array'], true) ? [] : null, $read());
        }
        self::assertSame($reads + 2, self::$historyReads);
        self::assertFalse(isset($objects[1]));
        self::assertNull($history[1] ?? null);
        self::assertSame([], $history->toArray());
        self::assertFalse($view->getObject()->isRelated());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** @return iterable<string, array{string, string, bool}> First read, holding mode and accepted deletion */
    public static function historyCollectionReaders(): iterable
    {
        foreach ([false, true] as $deleted) {
            $state = $deleted ? 'delete' : 'pending';
            foreach (['manual', 'automatic'] as $mode) {
                foreach (['first', 'last', 'walk', 'filter', 'map', 'merge'] as $entrance) {
                    yield "$mode $entrance $state" => [$entrance, $mode, $deleted];
                }
            }
            foreach (['first', 'last', 'filter'] as $entrance) {
                yield "object $entrance $state" => [$entrance, 'object', $deleted];
            }
        }
    }

    /** Each entrance starts with the same membership, before any lookup can resolve its pending row. */
    #[DataProvider('historyCollectionReaders')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryCollectionYieldsOnlyAvailableRows(string $entrance, string $mode, bool $deleted): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$historyNeighbor = array_replace(self::$row, ['id' => 2, 'run_id' => str_repeat('c', 32)]);
        $objects = $history->getObjectCollection();
        $objects->preloadAll();
        $view = $mode === 'manual' ? $history->openAttempts() : $history;
        $missingId = $entrance === 'last' ? 2 : 1;
        $liveId = $missingId === 1 ? 2 : 1;
        $missing = $view[$missingId];
        $live = $view[$liveId];
        $retainedKeys = [1, 2];
        self::assertSame($retainedKeys, array_keys(iterator_to_array($view)));

        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$sr = new SignalRouter();
        $source = HilosDbContext::i18nCatalogUpdates;
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData($source, (string)$missingId, ['cldr_version' => '48']));
            self::fail('The refresh must fail before the first collection access.');
        } catch (LostConnectionException) {
            self::assertTrue(isset($objects[$missingId]));
        }

        $snapshot = $missingId === 1 ? self::$row : self::$historyNeighbor;
        if ($missingId === 1) {
            self::$row = null;
        } else {
            self::$historyNeighbor = null;
        }

        $reads = self::$historyReads;
        $keys = $objects->keys();
        self::assertSame($retainedKeys, $keys);
        self::assertSame($missing->getObject(), iterator_to_array($objects)[$missingId]);
        self::assertCount(2, $objects);
        self::assertTrue(isset($objects[$missingId]));
        self::assertSame($reads, self::$historyReads);
        if ($deleted) {
            self::assertTrue(DbSyncApplicator::applyDeleted(new DbSyncDeletedSignalData($source, (string)$missingId, $snapshot))->accepted);
        }

        $called = [];
        $predicate = static function (CatalogUpdateView $item, int $key) use (&$called): bool {
            $called[$key] = $item;
            return true;
        };
        $map = static function (CatalogUpdateView $item, int $key) use (&$called): CatalogUpdateView {
            $called[$key] = $item;
            return $item;
        };
        $objectFilter = $this->createStub(FilterInterface::class);
        $objectFilter->method('matches')->willReturnCallback(static function (I18nCatalogUpdate $item) use (&$called): bool {
            $called[(int)$item->getIdString()] = $item;
            return true;
        });
        $read = static fn () => match ([$mode, $entrance]) {
            ['object', 'first'] => $objects->first(),
            ['object', 'last'] => $objects->last(),
            ['object', 'filter'] => iterator_to_array($objects->filter($objectFilter)),
            default => match ($entrance) {
                'first' => $view->first(),
                'last' => $view->last(),
                'walk' => iterator_to_array($view),
                'filter' => $view->filter($predicate),
                'map' => $view->map($map),
                'merge' => CatalogUpdateHistory::initEmpty()->mergeWith($view),
            },
        };

        if (!$deleted) {
            self::$loseHistoryRead = true;
            try {
                $read();
                self::fail('The first entrance must surface the failed refresh.');
            } catch (DatabaseException $failure) {
                self::assertInstanceOf(LostConnectionException::class, $failure->getPrevious());
                self::assertTrue(isset($objects[$missingId]));
                self::assertSame($reads + 1, self::$historyReads);
                self::assertSame([], $called);
            }
        }
        $expected = $mode === 'object' ? $live->getObject() : $live;
        $result = $read();
        if ($result instanceof CatalogUpdateHistory) {
            self::assertCount(1, $result);
            $result = iterator_to_array($result);
        }
        self::assertSame(in_array($entrance, ['first', 'last'], true) ? $expected : [$liveId => $expected], $result);
        if (in_array($entrance, ['filter', 'map'], true)) {
            self::assertSame([$liveId => $expected], $called);
        }
        self::assertSame($reads + ($deleted ? 0 : 2), self::$historyReads);
        self::assertFalse(isset($objects[$missingId]));
        self::assertCount($mode === 'manual' ? 2 : 1, $view);
        self::assertNull($view[$missingId] ?? null);
        try {
            $view[$missingId];
            self::fail('Required access must report the missing item.');
        } catch (ItemNotFoundException) {
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }
        self::assertSame($reads + ($deleted ? 0 : 2), self::$historyReads);
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('The synchronized catalog update no longer exists.');
        $missing->toArray();
    }

    /** The driver can silently reload the key while its mounted View cache still has the old pair. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryCollectionWrapsTheCurrentObjectAtAnAlreadyCachedKey(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $old = $history[1];
        $objects = $history->getObjectCollection();
        $objects->clearInMemory();
        self::$row['cldr_version'] = '48';
        $objects->preloadAll();
        $current = $objects[1];
        $reads = self::$historyReads;
        self::assertNotSame($old->getObject(), $current);
        self::assertSame($old, $history->cachedItemForObject(1, $old->getObject()));
        $first = $history->first();
        self::assertSame($current, $first?->getObject());
        self::assertSame('48', $first->cldrVersion);
        self::assertSame($first, $history->last());
        self::assertSame($first, $history[1]);
        self::assertSame([1 => $first], iterator_to_array($history));
        self::assertSame($reads, self::$historyReads);
    }

    /** The manual walk retains its keys while a nested walk delivers a deletion and the selection grows. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testManualHistoryWalkSkipsTheNextDeletedRowAndKeepsItsKeySnapshot(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$historyNeighbor = array_replace(self::$row, ['id' => 2, 'run_id' => str_repeat('c', 32)]);
        $manual = $history->openAttempts();
        $first = $manual[1];
        $second = $manual[2];
        $new = new CatalogUpdateView(I18nCatalogUpdate::fromEntity(CatalogUpdateEntity::fromRow(array_replace(self::$row, ['id' => 3]))));
        $reads = self::$historyReads;
        $outer = [];
        foreach ($manual as $id => $item) {
            $outer[$id] = $item;
            if ($id === 1) {
                self::assertSame([1 => $first, 2 => $second], iterator_to_array($manual));
                $fact = new DbSyncDeletedSignalData(HilosDbContext::i18nCatalogUpdates, '2', self::$historyNeighbor);
                self::$historyNeighbor = null;
                self::assertTrue(DbSyncApplicator::applyDeleted($fact)->accepted);
                $manual->add($new);
                self::assertSame([1 => $first, 3 => $new], iterator_to_array($manual));
            }
        }
        self::assertSame([1 => $first], $outer);
        self::assertSame($reads, self::$historyReads);
    }

    /** The process-local driver can fail the id lookup independently of the open-attempt scan. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFreshOpenAttemptScanSettlesPendingHistoryBeforeTheFirstWalk(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $held = $history[1];
        $object = $held->getObject();
        self::assertSame($object, $history->getObjectCollection()[1]);
        self::assertNull($held->cldrVersion);

        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $repairs = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(
            static function (SourceChange $change, SourceChangeProvenance $provenance) use (&$repairs): void {
                $repairs[] = [$change, $provenance];
            },
        );
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);

        self::$row['cldr_version'] = '49';
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, '1', ['cldr_version' => '48']));
            self::fail('The update must leave the held row awaiting a fresh answer.');
        } catch (LostConnectionException) {
            self::assertNull($object->valueForColumn(CatalogUpdateEntity::cldr_version));
            self::assertSame([], $repairs);
        }

        $reads = self::$historyReads;
        self::$loseHistoryRead = true;
        $manual = $history->openAttempts();
        $walked = [];
        foreach ($manual as $id => $attempt) {
            $walked[$id] = $attempt;
            self::assertSame($object, $attempt->getObject());
            self::assertSame('49', $attempt->cldrVersion);
        }
        self::assertSame([1 => $held], $walked);
        self::assertSame($held, $history[1]);
        self::assertSame(1, self::$openAttemptScans);
        self::assertSame($reads, self::$historyReads);
        self::assertTrue(self::$loseHistoryRead);
        self::assertCount(1, $repairs);
        [[$change, $provenance]] = $repairs;
        self::assertSame(HilosDbContext::i18nCatalogUpdates, $change->sourceKey);
        self::assertSame('1', $change->sourceId);
        self::assertSame(TableMutationType::Update, $change->mutationType);
        self::assertSame(['cldr_version' => null], $change->previous);
        self::assertSame(['cldr_version' => '49'], $change->row);
        self::assertSame(SourceChangeProvenance::AppliedRemote, $provenance);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The driver loses a new sync read after the manual selection already holds the row. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptWalkChecksAnUpdateThatArrivedAfterSelection(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $held = $history[1];
        $manual = $history->openAttempts();
        self::assertCount(1, $manual);

        self::$row = null;
        self::leaveHistorySyncPending();
        $reads = self::$historyReads;
        self::assertSame([], iterator_to_array($manual));
        self::assertSame(1, self::$openAttemptScans);
        self::assertSame($reads + 1, self::$historyReads);
        self::assertFalse($held->getObject()->isRelated());
    }

    /** A mirror for the first row receives a new fact for the second row in the same scan. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptScanPreservesANewerPendingReadDuringMirrorRepair(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$historyNeighbor = array_replace(self::$row, ['id' => 2, 'run_id' => str_repeat('c', 32)]);
        $first = $history[1];
        $second = $history[2];
        self::$row['cldr_version'] = '49';
        self::$historyNeighbor['cldr_version'] = '49';
        self::leaveHistorySyncPending();
        self::leaveHistorySyncPending('2');
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change): void {
            if ($change->sourceId === '1') {
                self::$historyNeighbor = null;
                self::leaveHistorySyncPending('2');
            }
        });
        SourceChangeBus::subscribe($mirror);

        $reads = self::$historyReads;
        $manual = $history->openAttempts();
        self::assertCount(2, $manual);
        self::assertSame($reads + 1, self::$historyReads);
        self::assertSame([1 => $first], iterator_to_array($manual));
        self::assertFalse($second->getObject()->isRelated());
        self::assertSame($reads + 2, self::$historyReads);
        self::assertSame(1, self::$openAttemptScans);
    }

    /** @return iterable<string, array{?array<string, string>, array<string, ?string>}> Nested update diff and its prior values */
    public static function openAttemptScanNestedChanges(): iterable
    {
        yield 'same field' => [['cldr_version' => '50'], ['cldr_version' => '49']];
        yield 'different field' => [['flag_icons_version' => '8'], ['flag_icons_version' => null]];
        yield 'delete' => [null, []];
    }

    /**
     * The driver supplies two scan rows before a mirror callback applies a newer fact for the second row.
     *
     * @param ?array<string, string> $diff Nested update fields or null for a deletion
     * @param array<string, ?string> $previous Previous fields from the nested update
     */
    #[DataProvider('openAttemptScanNestedChanges')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptScanPublishesNestedHistoryRepairsInOrder(?array $diff, array $previous): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$historyNeighbor = array_replace(self::$row, ['id' => 2, 'run_id' => str_repeat('c', 32)]);
        $first = $history[1];
        $second = $history[2];
        $secondObject = $second->getObject();
        $mirrorRows = [1 => self::$row, 2 => self::$historyNeighbor];
        $scanDiff = ['cldr_version' => '49'];
        $scannedSecond = array_replace($secondObject->rollbackMirrorRow(), ['cldrVersion' => '49']);
        self::$row = array_replace(self::$row, $scanDiff);
        self::$historyNeighbor = array_replace(self::$historyNeighbor, $scanDiff);
        self::leaveHistorySyncPending();
        self::leaveHistorySyncPending('2');

        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $repairs = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (
            SourceChange $change,
            SourceChangeProvenance $provenance,
        ) use (&$mirrorRows, &$repairs, $secondObject, $diff): void {
            $id = $change->sourceId;
            self::assertSame(HilosDbContext::i18nCatalogUpdates, $change->sourceKey);
            self::assertSame(SourceChangeProvenance::AppliedRemote, $provenance);
            $repairs[] = [$id, $change->mutationType, $change->previous, $change->row];
            if ($change->mutationType === TableMutationType::Delete) {
                unset($mirrorRows[$id]);
            } else {
                $mirrorRows[$id] = array_replace($mirrorRows[$id] ?? [], $change->row);
            }
            if ($id === '1') {
                self::assertSame('49', $secondObject->valueForColumn(CatalogUpdateEntity::cldr_version));
                if ($diff === null) {
                    $fact = new DbSyncDeletedSignalData(HilosDbContext::i18nCatalogUpdates, '2', self::$historyNeighbor);
                    self::$historyNeighbor = null;
                    $applied = DbSyncApplicator::applyDeleted($fact);
                } else {
                    self::$historyNeighbor = array_replace(self::$historyNeighbor, $diff);
                    $applied = DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, '2', $diff));
                }
                self::assertTrue($applied->accepted);
                self::assertTrue($applied->memoryChanged);
            }
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);

        $reads = self::$historyReads;
        $manual = $history->openAttempts();
        if ($diff === null) {
            self::assertSame([1 => $first], iterator_to_array($manual));
            self::assertFalse(isset($history->getObjectCollection()[2]));
            self::assertFalse($secondObject->isRelated());
        } else {
            self::assertSame([1 => $first, 2 => $second], iterator_to_array($manual));
            self::assertSame($second, $history[2]);
            self::assertSame($diff['cldr_version'] ?? '49', $second->cldrVersion);
            self::assertSame($diff['flag_icons_version'] ?? null, $second->flagIconsVersion);
        }
        self::assertSame(1, self::$openAttemptScans);
        self::assertSame($diff === null ? $reads : $reads + 1, self::$historyReads);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([
            ['1', TableMutationType::Update, ['cldr_version' => null], $scanDiff],
            ['2', TableMutationType::Update, ['cldr_version' => null], $scanDiff],
            $diff === null ? ['2', TableMutationType::Delete, [], $scannedSecond] : ['2', TableMutationType::Update, $previous, $diff],
        ], $repairs);
        self::assertSame($first->cldrVersion, $mirrorRows[1]['cldr_version']);
        if ($diff === null) {
            self::assertArrayNotHasKey(2, $mirrorRows);
        } else {
            self::assertSame(self::$historyNeighbor, $mirrorRows[2]);
            self::assertSame($second->cldrVersion, $mirrorRows[2]['cldr_version']);
            self::assertSame($second->flagIconsVersion, $mirrorRows[2]['flag_icons_version']);
        }
    }

    /** A subscriber fails with both a scanned repair and a newer nested repair waiting for delivery. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptScanDiscardsUndeliveredRepairsAfterMirrorFailure(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$historyNeighbor = array_replace(self::$row, ['id' => 2, 'run_id' => str_repeat('c', 32)]);
        $first = $history[1];
        $second = $history[2];
        self::$row['cldr_version'] = '49';
        self::$historyNeighbor['cldr_version'] = '49';
        self::leaveHistorySyncPending();
        self::leaveHistorySyncPending('2');

        Hilos::$sr = new SignalRouter();
        $repairs = [];
        $cause = new RuntimeException('Mirror stopped during scan repair');
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (
            SourceChange $change,
            SourceChangeProvenance $provenance,
        ) use (&$repairs, $cause): void {
            self::assertSame(SourceChangeProvenance::AppliedRemote, $provenance);
            $repairs[] = [$change->sourceId, $change->previous, $change->row];
            if ($change->sourceId === '1') {
                self::$historyNeighbor['cldr_version'] = '50';
                $applied = DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(
                    HilosDbContext::i18nCatalogUpdates,
                    '2',
                    ['cldr_version' => '50'],
                ));
                self::assertTrue($applied->accepted);
                self::assertTrue($applied->memoryChanged);
                throw $cause;
            }
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);

        $reads = self::$historyReads;
        try {
            $history->openAttempts();
            self::fail('The failed mirror must stop the scan.');
        } catch (SourceChangeSubscriberException $failure) {
            self::assertSame($cause, $failure->getPrevious());
        }
        $firstRepair = ['1', ['cldr_version' => null], ['cldr_version' => '49']];
        self::assertSame([$firstRepair], $repairs);
        self::assertSame('49', $first->cldrVersion);
        self::assertSame('50', $second->cldrVersion);
        self::assertSame($reads + 1, self::$historyReads);

        self::$historyNeighbor['cldr_version'] = '51';
        $applied = DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, '2', ['cldr_version' => '51']));
        self::assertTrue($applied->accepted);
        self::assertTrue($applied->memoryChanged);
        self::assertSame([$firstRepair, ['2', ['cldr_version' => '50'], ['cldr_version' => '51']]], $repairs);
        self::assertSame('51', $second->cldrVersion);
        self::assertSame($reads + 2, self::$historyReads);
        self::assertSame(1, self::$openAttemptScans);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** The driver distinguishes a failed scan and a filtered miss from a confirmed deletion. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptScanMissAndFailureLeaveHistorySyncPending(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $held = $history[1];
        $mirrors = $this->createMock(SourceMirrorSubscriberInterface::class);
        $mirrors->expects(self::once())->method('onSourceChange')->with(
            self::callback(static fn (SourceChange $change): bool => $change->mutationType === TableMutationType::Update),
            SourceChangeProvenance::AppliedRemote,
        );
        SourceChangeBus::subscribe($mirrors);

        self::$row['finished_at'] = 200;
        self::$row['cldr_version'] = '49';
        self::leaveHistorySyncPending();
        $reads = self::$historyReads;
        self::$loseOpenAttemptScan = true;
        try {
            $history->openAttempts();
            self::fail('A failed scan must surface its first SQL error.');
        } catch (LostConnectionException $failure) {
            self::assertStringContainsString('Open attempt scan lost', $failure->getMessage());
            self::assertSame(1, self::$openAttemptScans);
        }

        self::assertSame([], iterator_to_array($history->openAttempts()));
        self::assertSame(2, self::$openAttemptScans);
        self::assertSame($reads, self::$historyReads);
        self::assertTrue(isset($history->getObjectCollection()[1]));
        self::assertTrue($held->getObject()->isRelated());
        self::assertSame($held, $history[1]);
        self::assertSame('49', $held->cldrVersion);
        self::assertSame(200, $held->finishedAt);
        self::assertSame($reads + 1, self::$historyReads);
    }

    /** @return iterable<string, array{bool}> Transaction snapshots in which the scan can run */
    public static function openAttemptScanScopes(): iterable
    {
        yield 'application transaction' => [false];
        yield 'test rollback scope' => [true];
    }

    /** The driver supplies a scan row inside the scope and a newer committed row after rollback. */
    #[DataProvider('openAttemptScanScopes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOpenAttemptScanInATransactionLeavesHistorySyncPending(bool $synthetic): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $held = $history[1];
        self::leaveHistorySyncPending();
        $reads = self::$historyReads;
        self::$row['cldr_version'] = '49';
        $scope = $synthetic ? Database::beginRollbackScopeForTest() : null;
        if ($scope === null) {
            Database::transactionStart();
        }
        try {
            $manual = $history->openAttempts();
            self::assertCount(1, $manual);
            self::assertSame('49', $held->getObject()->valueForColumn(CatalogUpdateEntity::cldr_version));
            try {
                iterator_to_array($manual);
                self::fail('The snapshot cannot settle an external pending read.');
            } catch (DatabaseException $failure) {
                self::assertInstanceOf(DatabaseException::class, $failure->getPrevious());
                self::assertSame('A catalog commit requires a fresh primary read.', $failure->getPrevious()->getMessage());
                self::assertSame($reads, self::$historyReads);
            }
        } finally {
            if ($scope === null) {
                Database::transactionRollback();
            } else {
                $scope->rollback();
            }
        }
        self::$row['cldr_version'] = '50';
        self::assertSame($held, $history[1]);
        self::assertSame('50', $held->cldrVersion);
        self::assertSame(1, self::$openAttemptScans);
        self::assertSame($reads + 1, self::$historyReads);
    }

    /** The full cache holds a stale scalar until the first live selection resolves a failed sync. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryColumnSelectionRefreshesBeforeMatchingTheFullCache(): void
    {
        $history = self::mountClaimed();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $objects = $history->getObjectCollection();
        $objects->preloadAll();
        $old = $history[1];
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, '1', ['cldr_version' => '48']));
            self::fail('The refresh must fail before the selection.');
        } catch (LostConnectionException) {
            self::assertTrue(isset($objects[1]));
        }
        $reads = self::$historyReads;
        self::$row['cldr_version'] = '48';
        self::assertSame([], iterator_to_array($objects->loadByColumn(CatalogUpdateEntity::cldr_version, '48')));
        self::assertSame($reads, self::$historyReads);
        $matched = $history->whereColumnIs(CatalogUpdateEntity::cldr_version, '48');
        self::assertSame([1 => $old], iterator_to_array($matched));
        self::assertSame('48', $old->cldrVersion);
        self::assertSame($reads + 1, self::$historyReads);
    }

    /** @return iterable<string, array{?string, bool, bool}> Origin, row still stored, and full worker cache */
    public static function historyCreateEntrances(): iterable
    {
        yield 'local partial updated' => [null, true, false];
        yield 'local partial deleted' => [null, false, false];
        yield 'peer partial updated' => ['peer', true, false];
        yield 'peer partial deleted' => ['peer', false, false];
        yield 'local full updated' => [null, true, true];
        yield 'peer full updated' => ['peer', true, true];
    }

    /** The driver controls the frame, the row visible on the primary and the availability of its next read. */
    #[DataProvider('historyCreateEntrances')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHistoryCreateKeepsAnUnheldPartialKeyLazyThroughWorkerDelivery(?string $origin, bool $stored, bool $full): void
    {
        $history = self::mount();
        $objects = $history->getObjectCollection();
        if ($full) {
            $objects->preloadAll();
        }
        self::assertSame($full, $objects->isAllLoaded());
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $mirror = $this->createMock(SourceMirrorSubscriberInterface::class);
        $mirror->expects($full ? self::once() : self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($mirror);

        $row = CatalogUpdateEntity::fromRow([
            'id' => 1,
            'kind' => 'built_in',
            'catalog_fingerprint' => str_repeat('c', 64),
            'started_at' => 100,
            'finished_at' => 100,
            'outcome' => CatalogUpdateOutcome::Succeeded->value,
        ])->toArray();
        self::$row = $stored ? array_replace($row, ['cldr_version' => '50']) : null;
        $create = new DbSyncCreatedSignalData(HilosDbContext::i18nCatalogUpdates, '1', $row);
        $update = new DbSyncUpdatedSignalData($create->collectionKey, $create->idString, ['cldr_version' => '48']);
        $consumer = $this->createMock(AbstractAgent::class);
        $consumer->expects(self::once())->method('onSignalDbSyncUpdated')->with(self::identicalTo($update));
        $consumer->expects(self::once())->method('onSignalDbSyncCreated')->with(self::identicalTo($create));
        $worker = $this->workerWithConsumer($consumer);
        $reads = self::$historyReads;
        self::$loseHistoryRead = !$full;
        $worker->handleDaemonMessage(new WorkerDbSyncUpdatedMessageDTO($update, $origin));
        self::assertSame($reads, self::$historyReads);
        self::assertFalse(isset($objects[1]));
        $worker->handleDaemonMessage(new WorkerDbSyncCreatedMessageDTO($create, $origin));
        self::assertSame($reads + (int)$full, self::$historyReads);
        self::assertSame($full, isset($objects[1]));
        self::assertSame(!$full, self::$loseHistoryRead);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        self::$loseHistoryRead = false;
        self::assertSame($stored ? '50' : null, ($history[1] ?? null)?->cldrVersion);
        self::assertSame($reads + 1, self::$historyReads);
        self::assertSame($stored, isset($objects[1]));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    private function workerWithConsumer(AgentInterface $consumer): WorkerManager
    {
        $agents = $this->createStub(AgentManager::class);
        $agents->method('getAgents')->willReturn([$consumer]);
        return new class ($agents) extends WorkerManager {
            public function __construct(private readonly AgentManager $agents)
            {
                parent::__construct(0);
            }

            protected function createAgentManager(): AgentManager
            {
                return $this->agents;
            }

            protected function createSignalRouter(): SignalRouter
            {
                return new SignalRouter();
            }
        };
    }

    /** Only the double can fail the final drain after both inserts but before the COMMIT send. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDrainFailureNeverBecomesAnUncertainCommit(): void
    {
        $history = self::mountClaimed();
        Database::transactionStart();
        $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$loseDrain = true;
        try {
            Database::transactionCommit();
            self::fail('Unread results prevented COMMIT.');
        } catch (LostConnectionException $failure) {
            self::assertStringStartsWith('INSERT INTO `catalog_history_test`.`hilos_i18n_catalog_write`', $failure->getQuery());
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
        }
        self::assertSame(0, self::$commits);
        self::assertNull($held->id);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertFalse(Database::hasOpenTransactions());
        self::assertFalse(Database::isConnected());
    }

    /** @return iterable<string, array{bool, bool, int}> Entry point, history pair, and ordinary statement outcome */
    public static function mixedStatementFailures(): iterable
    {
        yield 'direct deadlock after a pair' => [false, true, DeadlockDetectedException::MYSQL_ERROR_CODE];
        yield 'callback deadlock after a pair' => [true, true, DeadlockDetectedException::MYSQL_ERROR_CODE];
        yield 'direct deadlock before any pair' => [false, false, DeadlockDetectedException::MYSQL_ERROR_CODE];
        yield 'callback deadlock before any pair' => [true, false, DeadlockDetectedException::MYSQL_ERROR_CODE];
        yield 'lost session after a pair' => [true, true, LostConnectionException::MYSQL_ERROR_CODE];
    }

    /** The server loses BEGIN before the callback catches the statement error. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('mixedStatementFailures')]
    public function testAnAbortedPhysicalTransactionRefusesMoreSqlAndCommit(bool $callback, bool $withPair, int $errno): void
    {
        $history = self::mountClaimed();
        $memory = 'before';
        $announced = false;
        $event = null;
        $work = static function () use ($history, $withPair, $errno, &$memory, &$announced, &$event): void {
            Database::sql('SELECT 1');
            Database::onRollback(static function () use (&$memory): void {
                $memory = 'before';
            });
            $memory = 'changed';
            Database::afterCommit(static function () use (&$announced): void {
                $announced = true;
            });
            if ($withPair) {
                $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            }
            self::$statementError = $errno;
            $sql = 'UPDATE mixed_work SET value = 2';
            try {
                Database::sql($sql);
                self::fail('The ordinary statement must report the original error.');
            } catch (DatabaseRuntimeException $failure) {
                self::assertSame($errno, $failure->getCode());
                self::assertSame($sql, $failure->getQuery());
            }
            self::assertSame(1, self::$serverRollbacks);
            $queries = self::$sqlQueries;
            try {
                Database::sql($sql);
                self::fail('A new DML could autocommit after losing BEGIN.');
            } catch (DatabaseRuntimeException $failure) {
                self::assertStringContainsString('failed transaction', $failure->getMessage());
            }
            self::assertSame($queries, self::$sqlQueries);
        };

        try {
            if ($callback) {
                Database::transaction(DatabaseNames::PRIMARY, $work);
            } else {
                Database::transactionStart();
                $work();
                Database::transactionCommit();
            }
            self::fail('The failed level cannot commit.');
        } catch (TransactionNotOpenException) {
            self::assertSame(0, self::$commits);
            if (!$callback) {
                self::assertTrue(Database::hasOpenTransactions());
                Database::transactionRollback();
            }
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(0, self::$rollbacks, 'The server had already discarded the transaction.');
        self::assertSame('before', $memory);
        self::assertFalse($announced);
        self::assertNull($event?->id);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));

        self::$statementError = LockWaitTimeoutException::MYSQL_ERROR_CODE;
        Database::transaction(DatabaseNames::PRIMARY, static function () use ($history): void {
            Database::sql('SELECT 1');
            try {
                Database::sql('UPDATE mixed_work SET value = 2');
                self::fail('The ordinary statement must time out.');
            } catch (LockWaitTimeoutException) {
                self::assertTrue(Database::isConnected());
            }
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        });
        self::assertSame(1, self::$commits);
        self::assertSame(1, self::$row['id']);
        self::assertSame('open', self::$writes[2]['kind']);
    }

    /** @return iterable<string, array{bool, string, string}> Pair, event outcome and server version */
    public static function timeoutOutcomes(): iterable
    {
        foreach (['11.8.0-MariaDB', '8.4.0'] as $server) {
            foreach ([false, true] as $withPair) {
                $phase = $withPair ? 'after a pair' : 'before a pair';
                foreach (['live', 'ended', 'replaced', 'other thread', 'incomplete', 'unavailable', 'missing at BEGIN'] as $outcome) {
                    yield "{$server} {$outcome} {$phase}" => [$withPair, $outcome, $server];
                }
                if (!$withPair) {
                    yield "{$server} missing at BEGIN, rollback on timeout {$phase}" => [
                        false,
                        'missing at BEGIN, rollback on timeout',
                        $server,
                    ];
                    if (str_contains($server, 'MariaDB')) {
                        yield "{$server} missing at BEGIN, transaction ended {$phase}" => [
                            false,
                            'missing at BEGIN, transaction ended',
                            $server,
                        ];
                    }
                }
            }
        }
    }

    /** The same 1205 reaches the caller with or without a live physical transaction. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('timeoutOutcomes')]
    public function testTimeoutKeepsOnlyAConfirmedLiveTransaction(bool $withPair, string $outcome, string $server): void
    {
        $history = self::mountClaimed();
        self::$serverInfo = $server;
        self::$abortOnTimeout = $outcome === 'ended' || $outcome === 'missing at BEGIN, transaction ended';
        self::$rollbackOnTimeout = $outcome === 'missing at BEGIN, rollback on timeout';
        self::$replaceOnTimeout = $outcome === 'replaced';
        self::$missBeginEvent = str_starts_with($outcome, 'missing at BEGIN');
        if ($outcome === 'other thread') {
            self::$threadAfterBegin = '18446744073709551614';
        }
        self::$omitEventAfterBegin = $outcome === 'incomplete';
        $alive = $outcome === 'live' || (!$withPair && $outcome === 'missing at BEGIN');
        $sql = 'UPDATE mixed_work SET value = 2';
        $events = [];
        Database::transactionStart();
        Database::sql($sql);
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'announce';
        });
        $held = $withPair ? $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER) : null;
        if ($withPair) {
            self::assertSame(1, $held->id);
        }
        self::$failStateProbe = $outcome === 'unavailable';
        self::$statementError = LockWaitTimeoutException::MYSQL_ERROR_CODE;
        try {
            Database::sql($sql);
            self::fail('Expected lock wait timeout.');
        } catch (LockWaitTimeoutException $failure) {
            self::assertSame(LockWaitTimeoutException::MYSQL_ERROR_CODE, $failure->getCode());
            self::assertSame($sql, $failure->getQuery());
            self::assertStringContainsString('Mixed work failed', $failure->getMessage());
        }

        self::assertSame($withPair && self::$missBeginEvent ? 0 : 1, self::$stateProbes);
        self::assertSame(1, self::$begins);
        self::assertSame((int)(self::$abortOnTimeout || self::$replaceOnTimeout), self::$serverRollbacks);
        self::assertSame($alive ? [] : ['undo'], $events);
        self::assertSame($alive, Database::isConnected());
        if ($alive) {
            Database::sql('UPDATE mixed_work SET value = value + 1');
            Database::transactionCommit();
            self::assertSame(1, self::$sentCommits);
            self::assertSame(3, self::$ordinaryValue);
            self::assertSame($withPair ? 1 : null, self::$row['id'] ?? null);
            self::assertCount(1 + (int)$withPair, self::$writes);
            self::assertSame(['announce'], $events);
        } else {
            self::assertDmlRefusedBeforeDriver();
            try {
                Database::transactionCommit();
                self::fail('Cannot commit an unconfirmed BEGIN.');
            } catch (TransactionNotOpenException) {
                Database::transactionRollback();
            }
            self::assertSame(0, self::$sentCommits);
            self::assertSame(0, self::$ordinaryValue);
            self::assertNull(self::$row);
            self::assertSame(['claim'], array_column(self::$writes, 'kind'));
            self::assertNull($held?->id);
            self::assertSame(['undo'], $events);
        }
        self::assertSame(1, self::$connections);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{bool, string, bool, bool}> Pair, server info, outer BEGIN live, explicit rollback */
    public static function missingSavepointWithoutEventCases(): iterable
    {
        yield 'MariaDB ordinary failed commit with live outer BEGIN' => [false, '11.8.0-MariaDB', true, false];
        yield 'MariaDB ordinary failed commit with ended outer BEGIN' => [false, '11.8.0-MariaDB', false, false];
        yield 'MySQL ordinary failed commit without Performance Schema' => [false, '8.4.0', true, false];
        yield 'MariaDB history failed commit without Performance Schema' => [true, '11.8.0-MariaDB', true, false];
        yield 'MariaDB ordinary explicit rollback with missing savepoint' => [false, '11.8.0-MariaDB', true, true];
    }

    /** Without Performance Schema, only a live MariaDB ordinary BEGIN survives savepoint 1305 during failed commit cleanup. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('missingSavepointWithoutEventCases')]
    public function testMissingSavepointWithoutEventRetiresUnlessOrdinaryMariaDbFailedCommitIsLive(
        bool $withPair,
        string $server,
        bool $outerLive,
        bool $explicitRollback,
    ): void {
        $history = self::mountClaimed();
        self::$serverInfo = $server;
        self::$missBeginEvent = true;
        $events = [];
        Database::transactionStartNestable();
        Database::sql('SELECT 1');
        $held = $withPair ? $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER) : null;
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'root undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'root commit';
        });
        Database::transactionStartNestable();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'child undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'child commit';
        });
        if ($outerLive) {
            Database::sql('RELEASE SAVEPOINT hilos_tx_2');
        } else {
            self::$failRelease = true;
        }

        $keepsOuter = !$withPair && str_contains($server, 'MariaDB') && $outerLive && !$explicitRollback;
        $this->captureCleanupLog();
        try {
            if ($explicitRollback) {
                Database::transactionRollback();
            } else {
                Database::transactionCommit();
            }
            self::fail('Missing savepoint must raise 1305.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertSame(1305, $failure->getCode());
            self::assertSame($explicitRollback ? 'ROLLBACK TO SAVEPOINT hilos_tx_2' : 'RELEASE SAVEPOINT', $failure->getQuery());
        }

        if (!$explicitRollback) {
            Database::transactionRollback();
        }
        $expectsProbes = !$withPair && str_contains($server, 'MariaDB') && !$explicitRollback;
        self::assertSame($expectsProbes ? ($outerLive ? 2 : 1) : 0, self::$stateProbes);
        self::assertSame($keepsOuter, Database::isConnected());
        if ($keepsOuter) {
            self::assertSame(['child undo'], $events);
            Database::transactionCommit();
            self::assertSame(['child undo', 'root commit'], $events);
            self::assertSame(1, self::$sentCommits);
            self::assertSame(0, self::$closes);
        } else {
            self::assertSame(['child undo', 'root undo'], $events);
            self::assertDmlRefusedBeforeDriver();
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
            self::assertSame(0, self::$sentCommits);
            self::assertSame(1, self::$closes);
            self::assertNull($held?->id);
        }
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{bool, string}> Pair and server info with Performance Schema enabled */
    public static function missingSavepointWithEventCases(): iterable
    {
        yield 'MariaDB ordinary failed commit with live outer BEGIN' => [false, '11.8.0-MariaDB'];
        yield 'MySQL ordinary failed commit with live outer BEGIN' => [false, '8.4.0'];
        yield 'MariaDB history failed commit with live outer BEGIN' => [true, '11.8.0-MariaDB'];
        yield 'MySQL history failed commit with live outer BEGIN' => [true, '8.4.0'];
    }

    /** With Performance Schema enabled, catalog history still retires on missing savepoint 1305 despite a live outer BEGIN. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('missingSavepointWithEventCases')]
    public function testMissingSavepointWithPerformanceSchemaRetiresCatalogHistoryAndKeepsOrdinaryLiveBegin(
        bool $withPair,
        string $server,
    ): void {
        $history = self::mountClaimed();
        self::$serverInfo = $server;
        self::$missBeginEvent = false;
        $events = [];
        Database::transactionStartNestable();
        Database::sql('SELECT 1');
        $held = $withPair ? $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER) : null;
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'root undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'root commit';
        });
        Database::transactionStartNestable();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'child undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'child commit';
        });
        Database::sql('RELEASE SAVEPOINT hilos_tx_2');

        $this->captureCleanupLog();
        try {
            Database::transactionCommit();
            self::fail('Missing savepoint must raise 1305.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertSame(1305, $failure->getCode());
            self::assertSame('RELEASE SAVEPOINT', $failure->getQuery());
        }

        Database::transactionRollback();
        self::assertSame($withPair ? 0 : 2, self::$stateProbes);
        self::assertSame($withPair ? 1 : 3, self::$multiQueryProbes);
        self::assertSame($withPair ? 0 : 1, self::$savepointRollbacks);
        self::assertSame(!$withPair, Database::isConnected());
        if ($withPair) {
            self::assertSame(['child undo', 'root undo'], $events);
            self::assertDmlRefusedBeforeDriver();
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
            self::assertSame(0, self::$sentCommits);
            self::assertSame(0, self::$ordinaryValue);
            self::assertSame(1, self::$closes);
            self::assertNull($held?->id);
            self::assertNull(self::$row);
            self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        } else {
            self::assertSame(['child undo'], $events);
            Database::transactionCommit();
            self::assertSame(['child undo', 'root commit'], $events);
            self::assertSame(1, self::$sentCommits);
            self::assertSame(0, self::$closes);
        }
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{bool}> Ordinary vs catalog-history parent transaction */
    public static function ambiguousReleaseAfterServerDropCases(): iterable
    {
        yield 'ordinary transaction' => [false];
        yield 'catalog history transaction' => [true];
    }

    /** An ambiguous warning after the server released the savepoint fails closed when ROLLBACK TO SAVEPOINT gets 1305. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('ambiguousReleaseAfterServerDropCases')]
    public function testAmbiguousReleaseWarningAfterServerDroppedSavepointRetiresParent(bool $withPair): void
    {
        $history = self::mountClaimed();
        self::$missBeginEvent = false;
        $events = [];
        Database::transactionStartNestable();
        Database::sql('SELECT 1');
        $held = $withPair ? $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER) : null;
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'root undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'root commit';
        });
        Database::transactionStartNestable();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'child undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'child commit';
        });

        $warning = new ErrorException('Driver lost RELEASE SAVEPOINT reply after server released savepoint', severity: E_WARNING);
        self::$releaseWarning = $warning;
        self::$releaseBeforeWarning = true;
        $this->captureCleanupLog();
        try {
            Database::transactionCommit();
            self::fail('The warning must reach the child owner.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            self::assertSame('RELEASE SAVEPOINT', $failure->getQuery());
            self::assertSame($warning, $failure->getPrevious());
        }

        Database::transactionRollback();
        self::assertFalse(Database::isConnected());
        self::assertSame(['child undo', 'root undo'], $events);
        self::assertSame(1, self::$savepointRollbacks);
        self::assertSame(1, self::$closes);
        self::assertSame(1, self::$stateProbes);
        self::assertSame(2, self::$multiQueryProbes);
        self::assertDmlRefusedBeforeDriver();
        $this->expectFailedLevelOnCommit();
        Database::transactionRollback();
        self::assertSame(0, self::$sentCommits);
        self::assertSame(0, self::$ordinaryValue);
        self::assertNull($held?->id);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** A failing server-info read in the no-event fallback fails closed without replacing the lock wait timeout. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNoEventFallbackFailsClosedWhenServerInfoThrows(): void
    {
        self::mount();
        self::$missBeginEvent = true;
        $events = [];
        Database::transactionStart();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'undo';
        });
        self::$driverFailures['serverInfo'] = new RuntimeException('Server info unavailable');
        self::$statementError = LockWaitTimeoutException::MYSQL_ERROR_CODE;
        try {
            Database::sql('UPDATE mixed_work SET value = 2');
            self::fail('Expected lock wait timeout.');
        } catch (LockWaitTimeoutException $failure) {
            self::assertSame(LockWaitTimeoutException::MYSQL_ERROR_CODE, $failure->getCode());
        }

        self::assertFalse(Database::isConnected());
        self::assertSame(['undo'], $events);
        self::assertSame(1, self::$closes);
        self::assertSame(0, self::$stateProbes);
        self::assertSame(1, self::$multiQueryProbes);
        self::assertDmlRefusedBeforeDriver();
        $this->expectFailedLevelOnCommit();
        Database::transactionRollback();
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{?int}> Benign outcomes of the early SELECT */
    public static function optionalBeginDiagnostics(): iterable
    {
        yield 'empty successful result' => [null];
        yield 'denied table read' => [1142];
        yield 'absent instrumentation table' => [1146];
    }

    /** A successful empty result or confirmed refusal still allows the first DML and COMMIT. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('optionalBeginDiagnostics')]
    public function testSuccessfulCommitsDoNotRequireTransactionDiagnostics(?int $errno): void
    {
        $history = self::mountClaimed();
        self::$missBeginEvent = $errno === null;

        Database::transactionStart();
        Database::transactionCommit();
        self::assertSame(0, self::$begins);
        self::assertSame(0, self::$stateProbes);

        if ($errno !== null) {
            self::$driverFailures['probe'] = new mysqli_sql_exception('Instrumentation unavailable', $errno);
        }
        Database::transaction(DatabaseNames::PRIMARY, static function (): void {
            Database::sql('UPDATE mixed_work SET value = 2');
        });
        if ($errno !== null) {
            self::$driverFailures['probe'] = new mysqli_sql_exception('Instrumentation unavailable', $errno);
        }
        Database::transaction(DatabaseNames::PRIMARY, static function () use ($history): void {
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        });
        self::assertSame($errno === null ? 0 : 2, self::$stateProbes);
        self::assertSame(2, self::$multiQueryProbes);
        self::assertSame(2, self::$sentCommits);
        self::assertSame(2, self::$ordinaryValue);
        self::assertSame(1, self::$row['id']);
        self::assertSame('open', self::$writes[2]['kind']);
        self::assertSame(1, self::$connections);
        self::assertSame(0, self::$closes);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{string, string, int}> Entry, diagnostic phase and server errno */
    public static function unsafeBeginDiagnostics(): iterable
    {
        yield 'lazy stack, server rolled back' => ['lazy', 'probe', DeadlockDetectedException::MYSQL_ERROR_CODE];
        yield 'named scope, connection lost' => ['named', 'probe', LostConnectionException::MYSQL_ERROR_CODE];
        yield 'explicit, lock timeout without a baseline' => ['explicit', 'probe', LockWaitTimeoutException::MYSQL_ERROR_CODE];
        yield 'explicit, false without errno' => ['explicit', 'false', 0];
        yield 'explicit, extra diagnostic result' => ['explicit', 'extra', 0];
        yield 'explicit, fetch and secondary free' => ['explicit', 'fetch', 0];
        yield 'explicit, free warning' => ['explicit', 'free', 0];
        yield 'snapshot, warning reading the reply' => ['snapshot', 'probe', 0];
        yield 'synthetic root, server rolled back' => ['synthetic', 'probe', DeadlockDetectedException::MYSQL_ERROR_CODE];
    }

    /** The root accepted BEGIN before the diagnostic failed, even when no application SQL reached it. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('unsafeBeginDiagnostics')]
    public function testUnsafeBeginDiagnosticStopsBeforeApplicationSql(string $entry, string $phase, int $errno): void
    {
        self::mount();
        $this->captureCleanupLog();
        $scope = $entry === 'synthetic' ? Database::beginRollbackScopeForTest() : null;
        $sibling = $entry === 'named';
        if ($sibling) {
            Database::configure(index: 2, database: 'sibling');
            Database::registerDatabase('sibling', 2);
            Database::transactionStart();
            Database::sql('SELECT 1');
        }

        $cause = match (true) {
            $errno !== 0 => new mysqli_sql_exception('Diagnostic response failed', $errno),
            $phase === 'false' || $phase === 'extra' => null,
            default => new ErrorException('Diagnostic response failed'),
        };
        $probeIndex = $sibling ? 2 : Database::getCurrentIndex();
        if ($cause !== null) {
            self::$driverFailures[$phase] = $cause;
        } elseif ($phase === 'extra') {
            self::$extraProbeResult = true;
        } else {
            self::$falseProbe = true;
        }
        if ($errno === DeadlockDetectedException::MYSQL_ERROR_CODE) {
            self::$abortAtDriverPhase = 'probe';
        }
        if ($phase === 'fetch') {
            self::$failFree = true;
        }
        $events = [];
        $calls = 0;
        $work = static function () use (&$calls, &$events, $probeIndex): void {
            $calls++;
            Database::onRollback(static function () use (&$events, $probeIndex): void {
                $events[] = 'undo';
                Database::transactionRollbackSilent();
                $queries = self::$sqlQueries;
                try {
                    Database::connect($probeIndex);
                    self::fail('Undo replaced the session of its caller.');
                } catch (DatabaseConnectionException) {
                    self::assertFalse(Database::isConnected($probeIndex));
                }
                try {
                    Database::sql('UPDATE mixed_work SET value = 2', index: $probeIndex);
                    self::fail('Undo ran SQL without the original BEGIN.');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertStringContainsString('failed', $failure->getMessage());
                }
                self::assertSame($queries, self::$sqlQueries);
                $events[] = 'undo SQL refused';
            });
            Database::afterCommit(static function () use (&$events): void {
                $events[] = 'release';
            });
            Database::sql('UPDATE mixed_work SET value = 2', index: $probeIndex);
        };

        try {
            if ($entry === 'named') {
                Database::transaction('sibling', $work);
            } elseif ($entry === 'snapshot') {
                Database::readSnapshot(DatabaseNames::PRIMARY, $work);
            } else {
                if ($entry === 'lazy') {
                    Database::transactionStartNestable();
                    Database::transactionStartNestable();
                    Database::transactionStartNestable();
                } else {
                    Database::transactionStart();
                }
                $work();
            }
            self::fail('The failed diagnostic must reach the caller.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            self::assertStringContainsString('performance_schema.events_transactions_current', $failure->getQuery());
            self::assertSame(self::$probeSql, $failure->getQuery());
            self::assertSame($errno, $failure->getCode());
            if ($cause !== null) {
                self::assertSame($cause, $failure->getPrevious());
            }
        }

        self::assertSame(1, $calls);
        self::assertSame(['undo', 'undo SQL refused'], $events);
        self::assertSame(1 + (int)$sibling, self::$begins);
        self::assertSame(1 + (int)$sibling, self::$connections);
        self::assertSame(match ($entry) {
            'synthetic' => 2,
            'named', 'snapshot' => 1,
            default => 0,
        }, self::$sqlQueries);
        self::assertSame((int)($errno === DeadlockDetectedException::MYSQL_ERROR_CODE), self::$serverRollbacks);
        self::assertSame(0, self::$savepoints);
        self::assertSame(0, self::$commits);
        self::assertSame(0, self::$ordinaryValue);
        self::assertSame([], self::$driverFailures);
        if ($phase === 'fetch') {
            self::assertFalse(self::$failFree);
            self::assertStringContainsString('Result release failed', file_get_contents($this->cleanupLog));
        }

        if ($sibling) {
            Database::transactionCommit();
            self::assertSame(1, self::$sentCommits);
        } elseif ($entry !== 'snapshot') {
            $levels = $entry === 'lazy' ? 3 : 1;
            for ($position = 0; $position < $levels; $position++) {
                self::assertTrue(Database::hasOpenTransactions());
                $this->expectFailedLevelOnCommit();
                Database::transactionRollback();
            }
        }

        if ($scope !== null) {
            $this->expectException(TestRollbackRefusedException::class);
            $scope->rollback();
        }
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{string}> Driver entry with no confirmed response */
    public static function ambiguousPreCommitPhases(): iterable
    {
        foreach (['begin', 'savepoint', 'send', 'buffer', 'false buffer', 'next', 'drain', 'snapshot drain', 'release'] as $phase) {
            yield $phase => [$phase];
        }
    }

    /** Warnings in driver calls retain their SQL, and cleanup cannot use a root the response did not confirm. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('ambiguousPreCommitPhases')]
    public function testAmbiguousDriverResponseBeforeCommit(string $phase): void
    {
        self::mount();
        $this->captureCleanupLog();
        $events = [];
        $sql = 'SELECT 1';
        $batch = 'SELECT 1; SELECT 2';
        $warning = new ErrorException('Unconfirmed driver response', severity: E_WARNING);
        $child = in_array($phase, ['savepoint', 'release'], true);
        $draining = in_array($phase, ['next', 'drain', 'snapshot drain'], true);
        $snapshotFailure = new RuntimeException('Snapshot callback failed');
        $work = static function () use ($phase, $warning, $sql, $batch, $child, $draining, $snapshotFailure, &$events): void {
            if ($child) {
                Database::sql($sql);
                Database::onRollback(static function () use (&$events): void {
                    $events[] = 'parent undo';
                });
                Database::transactionStartNestable();
            }
            Database::onRollback(static function () use (&$events): void {
                self::assertDmlRefusedBeforeDriver();
                $events[] = 'undo';
            });
            Database::onRollback(static function (): void {
                Database::transactionRollbackSilent();
            });
            Database::afterCommit(static function () use (&$events): void {
                $events[] = 'release';
            });
            if ($draining || $phase === 'release') {
                Database::sql($draining ? $batch : $sql);
            }

            $driverPhase = $draining ? 'next' : $phase;
            if ($phase === 'false buffer') {
                self::$falseBuffer = true;
            } else {
                self::$driverFailures[$driverPhase] = $warning;
            }
            if (!in_array($phase, ['begin', 'false buffer'], true)) {
                self::$abortAtDriverPhase = $driverPhase;
            }

            match ($phase) {
                'next' => Database::nextResult(),
                'drain' => Database::sql($sql),
                'snapshot drain' => throw $snapshotFailure,
                'release' => Database::transactionCommit(),
                default => Database::sql($sql),
            };
        };

        try {
            if ($phase === 'snapshot drain') {
                Database::readSnapshot(DatabaseNames::PRIMARY, $work);
            } else {
                $child ? Database::transactionStartNestable() : Database::transactionStart();
                $work();
            }
            self::fail('Expected the driver failure.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            self::assertSame(match ($phase) {
                'begin' => 'START TRANSACTION',
                'savepoint' => 'SAVEPOINT',
                'release' => 'RELEASE SAVEPOINT',
                'next', 'drain' => $batch,
                default => $sql,
            }, $failure->getQuery());
            if ($phase !== 'false buffer') {
                self::assertSame($warning, $failure->getPrevious());
            }
        } catch (RuntimeException $failure) {
            self::assertSame($snapshotFailure, $failure);
            self::assertStringContainsString($warning->getMessage(), file_get_contents($this->cleanupLog));
        }

        self::assertSame($child ? ['undo', 'parent undo'] : ['undo'], $events);
        self::assertSame(1, self::$closes);
        self::assertSame(1, self::$begins);
        self::assertSame(1, self::$connections);
        self::assertSame(match ($phase) {
            'begin' => 0,
            'release', 'snapshot drain' => 2,
            default => 1,
        }, self::$sqlQueries);
        self::assertSame(0, self::$commits);
        self::assertSame(0, self::$rollbacks);
        self::assertSame(0, self::$savepointRollbacks);
        if ($phase !== 'snapshot drain') {
            self::assertDmlRefusedBeforeDriver();
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
            if ($child) {
                $this->expectFailedLevelOnCommit();
                Database::transactionRollback();
            }
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(0, self::$ordinaryValue);
        self::assertSame(1, self::$connections);
    }

    private function expectFailedLevelOnCommit(): void
    {
        try {
            Database::transactionCommit();
            self::fail('The caller still owns a failed level.');
        } catch (TransactionNotOpenException $failure) {
            self::assertStringContainsString('already rolled back', $failure->getMessage());
        }
    }

    /** @return iterable<string, array{bool, string}> Parent pair and how the child finishes */
    public static function childOutcomes(): iterable
    {
        yield 'ordinary parent and lost child connection' => [false, 'loss'];
        yield 'history parent and lost child connection' => [true, 'loss'];
        yield 'history parent and refused child rollback' => [true, 'rollback'];
        yield 'history parent and lost root during release' => [true, 'release'];
        yield 'history parent and successful child rollback' => [true, 'success'];
    }

    /** Independently observes the child journal and SQL buffer after a failed savepoint boundary. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('childOutcomes')]
    public function testParentOwnsItsLevelAfterChildCleanup(bool $withPair, string $outcome): void
    {
        $history = self::mountClaimed();
        $events = [];
        Database::configure(index: 2, database: 'sibling');
        Database::transactionStartNestable();
        Database::sql('SELECT 1');
        $held = $withPair ? $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER) : null;
        Database::transactionStart(2);
        Database::sql('SELECT 1', index: 2);
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'sibling commit';
        }, index: 2);
        Database::onRollback(static function () use (&$events): void {
            $events[] = 'root undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'root commit';
        });
        Database::transactionStartNestable();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events, $outcome, $withPair): void {
            if (($outcome === 'loss' && $withPair) || $outcome === 'release') {
                self::assertDmlRefusedBeforeDriver();
            } elseif ($outcome === 'loss') {
                $connections = self::$connections;
                try {
                    Database::sql('UPDATE mixed_work SET value = 2');
                    self::fail('Undo SQL cannot reconnect a lost ordinary transaction.');
                } catch (GoneAwayException) {
                    self::assertSame($connections, self::$connections);
                }
            }
            $events[] = 'child undo';
        });
        Database::onRollback(static function () use ($outcome): void {
            if ($outcome === 'loss' || $outcome === 'release') {
                Database::transactionRollbackSilent();
            }
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'child commit';
        });
        self::assertSame(2, self::$begins);
        self::assertSame(1, self::$savepoints);
        self::$failSavepointRollback = $outcome === 'rollback';

        $this->captureCleanupLog();
        if ($outcome === 'loss') {
            self::$statementError = LostConnectionException::MYSQL_ERROR_CODE;
            try {
                Database::sql('UPDATE mixed_work SET value = 2');
                self::fail('Expected loss of the child session.');
            } catch (LostConnectionException) {
                if ($withPair) {
                    self::assertFalse(Database::isConnected());
                    self::assertSame(['child undo', 'root undo'], $events);
                } else {
                    self::assertTrue(Database::isConnected());
                    self::assertFalse(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
                    self::assertSame([], $events);
                }
            }
            if ($withPair) {
                try {
                    Database::transactionCommit();
                    self::fail('The failed child cannot commit.');
                } catch (TransactionNotOpenException) {
                    Database::transactionRollback();
                }
            } else {
                try {
                    Database::transactionCommit();
                    self::fail('The dead ordinary handle must report the lost session on RELEASE.');
                } catch (GoneAwayException $failure) {
                    self::assertSame('RELEASE SAVEPOINT', $failure->getQuery());
                    self::assertFalse(Database::isConnected());
                    self::assertSame(['child undo', 'root undo'], $events);
                }
                $this->expectFailedLevelOnCommit();
                Database::transactionRollback();
            }
        } elseif ($outcome === 'release') {
            self::$failRelease = true;
            try {
                Database::transactionCommit();
                self::fail('Expected a refused release.');
            } catch (DatabaseRuntimeException $failure) {
                self::assertSame(1305, $failure->getCode());
                self::assertSame('RELEASE SAVEPOINT', $failure->getQuery());
                Database::transactionRollback();
            }
        } else {
            try {
                Database::transactionRollback();
                self::assertSame('success', $outcome);
            } catch (DatabaseRuntimeException $failure) {
                self::assertSame('rollback', $outcome);
                self::assertSame(1064, $failure->getCode());
                self::assertStringStartsWith('ROLLBACK TO SAVEPOINT', $failure->getQuery());
            }
        }

        self::assertSame(($outcome === 'loss' && $withPair) || $outcome === 'release' ? 0 : 1, self::$savepointRollbacks);
        self::assertSame(in_array($outcome, ['release', 'success'], true) || ($outcome === 'loss' && !$withPair) ? 1 : 0, self::$savepointReleases);
        self::assertSame(0, self::$sentCommits);
        if ($outcome === 'success') {
            self::assertSame(['child undo'], $events);
            self::assertSame(0, Database::sql('SELECT value FROM mixed_work')->firstRow()['value']);
            Database::transactionCommit();
            self::assertSame(['child undo', 'root commit'], $events);
            self::assertSame(1, self::$row['id']);
            self::assertCount(2, self::$writes);
            self::assertSame(0, self::$ordinaryValue);
            self::assertSame(0, self::$closes);
        } else {
            self::assertSame(['child undo', 'root undo'], $events);
            self::assertDmlRefusedBeforeDriver();
            try {
                Database::transactionCommit();
                self::fail('The failed parent cannot commit.');
            } catch (TransactionNotOpenException) {
                Database::transactionRollback();
            }
            self::assertSame(['child undo', 'root undo'], $events);
            self::assertSame(0, self::$sentCommits);
            self::assertSame(0, self::$ordinaryValue);
            self::assertNull($held?->id);
            self::assertNull(self::$row);
            self::assertSame(['claim'], array_column(self::$writes, 'kind'));
            self::assertSame(1, self::$closes);
        }
        self::assertSame(2, self::$connections);
        self::assertSame(['value' => 1], Database::sql('SELECT 1', index: 2)->firstRow());
        Database::transactionCommit(2);
        self::assertSame('sibling commit', $events[array_key_last($events)]);
        self::assertSame(2, self::$connections);

        Database::transaction(DatabaseNames::PRIMARY, static function (): void {
            Database::sql('UPDATE mixed_work SET value = 2');
        });
        self::assertSame(2, self::$ordinaryValue);
        self::assertSame($outcome === 'success' ? 2 : 3, self::$connections);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** A warning in RELEASE is reported on the child, which leaves its parent able to commit. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPhpWarningInReleasePreservesSavepointOwnership(): void
    {
        $history = self::mountClaimed();
        $events = [];
        Database::transactionStartNestable();
        $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        Database::transactionStartNestable();
        Database::sql('UPDATE mixed_work SET value = 2');
        Database::onRollback(static function () use (&$events): void {
            Database::sql('UPDATE mixed_work SET value = value + 1');
            $events[] = 'child undo';
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'child announce';
        });
        $warning = new ErrorException('Driver could not release the savepoint', severity: E_WARNING);
        self::$releaseWarning = $warning;
        try {
            Database::transactionCommit();
            self::fail('The warning must reach the child owner.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            self::assertSame('RELEASE SAVEPOINT', $failure->getQuery());
            self::assertSame($warning, $failure->getPrevious());
            Database::transactionRollback();
        }
        self::assertSame(['child undo'], $events);
        self::assertSame(1, self::$savepointRollbacks);
        self::assertSame(0, self::$sentCommits);
        self::assertSame(1, $held->id);
        self::assertSame(0, Database::sql('SELECT value FROM mixed_work')->firstRow()['value']);
        Database::transactionCommit();
        self::assertSame(['child undo'], $events);
        self::assertSame(1, self::$row['id']);
        self::assertSame('open', self::$writes[2]['kind']);
        self::assertSame(0, self::$ordinaryValue);
        self::assertSame(1, self::$sentCommits);
        self::assertSame(1, self::$connections);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{bool}> Explicit and callback rollback entry points */
    public static function rootRollbackEntries(): iterable
    {
        yield 'explicit rollback' => [false];
        yield 'callback failure' => [true];
    }

    /** A root with ordinary DML still owns a physical buffer when its ROLLBACK is refused. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('rootRollbackEntries')]
    public function testRefusedRootRollbackRetiresOrdinaryConnection(bool $callback): void
    {
        self::mount();
        $events = [];
        $this->captureCleanupLog();
        $primary = new RuntimeException('Callback failed');
        $work = static function () use ($callback, $primary, &$events): void {
            Database::sql('UPDATE mixed_work SET value = 2');
            Database::onRollback(static function () use (&$events): void {
                $events[] = Database::sql('SELECT value FROM mixed_work')->firstRow()['value'];
            });
            Database::afterCommit(static function () use (&$events): void {
                $events[] = 'unexpected commit';
            });
            self::$failRollback = true;
            if ($callback) {
                throw $primary;
            }
        };

        try {
            if ($callback) {
                Database::transaction(DatabaseNames::PRIMARY, $work);
            } else {
                Database::transactionStart();
                $work();
                Database::transactionRollback();
            }
            self::fail('Expected rollback failure.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertFalse($callback);
            self::assertSame(1064, $failure->getCode());
            self::assertSame('ROLLBACK', $failure->getQuery());
        } catch (RuntimeException $failure) {
            self::assertTrue($callback);
            self::assertSame($primary, $failure);
        }
        self::assertSame([2], $events, 'Undo on a live session can still read its own SQL changes.');
        self::assertSame(1, self::$rollbacks);
        self::assertSame(0, self::$sentCommits);
        self::assertSame(1, self::$closes);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertFalse(Database::isConnected());
        self::assertSame(['value' => 0], Database::sql('SELECT value FROM mixed_work')->firstRow());
        self::assertSame(2, self::$connections);
    }

    private static function assertDmlRefusedBeforeDriver(): void
    {
        $queries = self::$sqlQueries;
        try {
            Database::sql('UPDATE mixed_work SET value = 2');
            self::fail('DML would autocommit outside the original BEGIN.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString('failed transaction', $failure->getMessage());
        }
        self::assertSame($queries, self::$sqlQueries);
    }

    /** @return iterable<string, array{int, int, int}> Errors advancing, buffering or committing after the second result */
    public static function drainOutcomes(): iterable
    {
        yield 'end after both results' => [0, 0, 0];
        yield 'server error from next result' => [LockWaitTimeoutException::MYSQL_ERROR_CODE, 0, 0];
        yield 'lost reply from next result' => [LostConnectionException::MYSQL_ERROR_CODE, 0, 0];
        yield 'server error buffering the next result' => [0, LockWaitTimeoutException::MYSQL_ERROR_CODE, 0];
        yield 'server refuses commit after both results' => [0, 0, 1064];
    }

    /** The driver double separates the pending result, COMMIT and ROLLBACK on one connection. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('drainOutcomes')]
    public function testCommitDrainsBothResultsAndKeepsTheOriginalSqlError(int $advance, int $store, int $commitRefusal): void
    {
        $history = self::mountClaimed();
        Database::transactionStart();
        $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        Database::sql('UPDATE mixed_work SET value = 2');

        $errno = $advance ?: ($store ?: $commitRefusal);
        $keepsConnection = $errno !== LostConnectionException::MYSQL_ERROR_CODE;
        $events = [];
        Database::onRollback(static function () use (&$events, $keepsConnection): void {
            $events[] = 'undo';
            if ($keepsConnection) {
                $events[] = Database::sql('SELECT value FROM mixed_work')->firstRow();
            }
        });
        Database::afterCommit(static function () use (&$events): void {
            $events[] = 'announce';
        });

        $sql = 'SELECT 1; SELECT 2';
        self::assertSame(['value' => 1], Database::sql($sql)->firstRow());
        self::$advanceError = $advance;
        self::$storeError = $store;
        self::$refuseCommit = $commitRefusal !== 0;
        self::$commitRefusalCode = $commitRefusal;
        try {
            Database::transactionCommit();
            self::assertSame(0, $errno);
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotInstanceOf(CatalogHistoryCommitUnknownException::class, $failure);
            self::assertSame($errno, $failure->getCode());
            self::assertSame($commitRefusal !== 0 ? 'COMMIT' : $sql, $failure->getQuery());
            self::assertSame($commitRefusal !== 0 ? 1 : 0, self::$commits);
            self::assertSame(self::$commits, self::$sentCommits);
            self::assertSame((int)$keepsConnection, self::$rollbacks);
            self::assertSame($keepsConnection ? ['undo', ['value' => 2]] : ['undo'], $events);
            self::assertSame($keepsConnection, Database::isConnected());
            self::assertFalse(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            $this->expectFailedLevelOnCommit();

            self::assertSame(0, self::$ordinaryValue);
            self::assertDmlRefusedBeforeDriver();
            self::assertSame(0, self::$ordinaryValue);
            Database::transactionRollback();
            self::assertSame((int)$keepsConnection, self::$rollbacks);
            self::assertSame($keepsConnection ? ['undo', ['value' => 2]] : ['undo'], $events);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame((int)($errno === LockWaitTimeoutException::MYSQL_ERROR_CODE), self::$stateProbes);
        self::assertSame($errno === 0 ? 1 : null, self::$row['id'] ?? null);
        self::assertSame($errno === 0 ? 'open' : null, self::$writes[2]['kind'] ?? null);
        self::assertSame($errno === 0 ? 1 : null, $event->id);

        if ($errno !== 0 && $keepsConnection) {
            Database::transaction(DatabaseNames::PRIMARY, static function (): void {
                Database::sql('UPDATE mixed_work SET value = 2');
                self::assertSame(0, self::$ordinaryValue);
            });
            self::assertSame(2, self::$begins);
            self::assertSame($commitRefusal !== 0 ? 2 : 1, self::$commits);
            self::assertSame(self::$commits, self::$sentCommits);
            self::assertSame(1, self::$rollbacks);
            self::assertSame(1, self::$connections);
            self::assertSame(0, self::$closes);
            self::assertFalse(Database::hasOpenTransactions());
            self::assertSame(2, self::$ordinaryValue);
            self::assertSame(['undo', ['value' => 2]], $events);
        } elseif ($errno === 0) {
            self::assertSame(1, self::$commits);
            self::assertSame(['announce'], $events);
        }
    }

    /** @return iterable<string, array{bool}> Whether the same server thread has opened another event */
    public static function deferredTimeouts(): iterable
    {
        yield 'ended' => [false];
        yield 'replaced' => [true];
    }

    /** A later result may report the timeout after the server has already discarded BEGIN. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('deferredTimeouts')]
    public function testDeferredTimeoutReportsTheBatchAndRefusesMoreSql(bool $replaced): void
    {
        $history = self::mountClaimed();
        Database::transactionStart();
        $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $batch = 'SELECT 1; SELECT 2';
        $first = Database::sql($batch);
        self::$advanceError = LockWaitTimeoutException::MYSQL_ERROR_CODE;
        self::$abortOnTimeout = !$replaced;
        self::$replaceOnTimeout = $replaced;
        try {
            Database::nextResult();
            self::fail('The second result must report the original SQL error.');
        } catch (LockWaitTimeoutException $failure) {
            self::assertSame($batch, $failure->getQuery());
        }
        self::assertSame(['value' => 1], $first->firstRow());
        self::assertSame(1, self::$serverRollbacks);
        self::assertSame(1, self::$stateProbes);
        self::assertDmlRefusedBeforeDriver();
        try {
            Database::transactionCommit();
            self::fail('The failed level cannot commit.');
        } catch (TransactionNotOpenException) {
            Database::transactionRollback();
        }
        self::assertSame(0, self::$sentCommits);
        self::assertSame(0, self::$rollbacks);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertNull($held->id);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return iterable<string, array{bool, bool}> Entry point and confirmed refusal versus missing reply */
    public static function commitCleanupFailures(): iterable
    {
        yield 'direct commit without reply' => [false, false];
        yield 'callback without reply' => [true, false];
        yield 'server refusal followed by failing rollback' => [false, true];
    }

    /** The cleanup faults are injected independently of what the physical COMMIT returns. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitCleanupFailures')]
    public function testCleanupFailuresPreserveCommitOutcomeAndRetireHandle(bool $callback, bool $refused): void
    {
        $history = self::mountClaimed();
        $held = null;
        $work = static function () use ($history, $refused, &$held): void {
            $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            // Leave a buffered result in Database's slot so that freeing it can fail independently of close.
            Database::sql('SELECT 1');
            self::$refuseCommit = $refused;
            self::$commitRefusalCode = 1064;
            self::$loseCommit = !$refused;
            self::$failRollback = $refused;
            self::$failFree = true;
            self::$failClose = true;
        };
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-commit-cleanup');
        Logger::setLogFile($logFile);
        try {
            if ($callback) {
                Database::transaction(DatabaseNames::PRIMARY, $work);
            } else {
                Database::transactionStart();
                $work();
                Database::transactionCommit();
            }
            self::fail('Commit must report its actual failure.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertFalse($refused);
            self::assertInstanceOf(LostConnectionException::class, $failure->getPrevious());
            self::assertSame('COMMIT', $failure->getPrevious()->getQuery());
            self::assertCount(1, $failure->commit->writes);
            self::assertSame(self::$committingWrites[2]['operation_id'], $failure->commit->writes[0]->operationId);
        } catch (DatabaseRuntimeException $failure) {
            self::assertTrue($refused);
            self::assertSame(1064, $failure->getCode());
            self::assertSame('COMMIT', $failure->getQuery());
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
        self::assertSame(1, self::$commits);
        self::assertSame($refused ? 1 : 0, self::$rollbacks);
        self::assertSame(1, self::$closes);
        self::assertFalse(self::$failFree);
        self::assertFalse(self::$failClose);
        self::assertFalse(Database::isConnected());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNull($held->id);
        self::assertSame(['value' => 1], Database::sql('SELECT 1')->firstRow());
        self::assertSame(2, self::$connections);
    }

    /** The first disputed key is visible in the rolling-back session but is not committed evidence. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWitnessReadRefusesUndoAndLeavesTheSamePendingOutcomeRetryable(): void
    {
        $history = self::mountClaimed();
        $pending = self::loseOpenCommit($history);
        Database::transactionStart();
        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $refused = false;
        Database::onRollback(static function () use ($pending, &$refused): void {
            try {
                $pending->isCommitted();
            } catch (DatabaseException $failure) {
                self::assertStringContainsString('fresh primary read', $failure->getMessage());
                $refused = true;
            }
        });
        Database::transactionRollback();
        self::assertTrue($refused);
        self::assertSame(0, self::$evidenceReads);
        self::assertNull($pending->isCommitted());

        $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        Database::configure(index: 2, database: 'sibling');
        Database::transactionStart(2);
        Database::sql('SELECT 1', index: 2);
        self::assertFalse($pending->isCommitted());
        self::assertSame(2, self::$evidenceReads);
        Database::transactionRollback(2);
    }

    /** The exact SQL key distinguishes PHP_INT_MAX from the first larger unsigned SQL id. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWitnessReadKeepsAnUnsignedSqlIdExact(): void
    {
        $history = self::mountClaimed();
        self::$writes[PHP_INT_MAX - 1] = [
            'id' => PHP_INT_MAX - 1,
            'operation_id' => str_repeat('f', 32),
            'kind' => 'built_in',
            'history_id' => 80,
            'holder_id' => self::FIXTURE_HOLDER,
        ];
        $pending = self::loseOpenCommit($history);
        $maxWitness = self::$committingWrites[PHP_INT_MAX];
        self::assertSame(PHP_INT_MAX, $pending->writes[0]->id);
        $overflow = '9223372036854775808';
        self::$writes = [$overflow => array_replace($maxWitness, ['id' => $overflow])];
        self::assertNull($pending->isCommitted());
        self::$writes = [PHP_INT_MAX => array_replace($maxWitness, ['id' => (string)PHP_INT_MAX])];
        self::assertTrue($pending->isCommitted());
    }

    /** A normal row writer can record information and finish without owning the rest of the history. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAWriterWithOnlyItemUpdateAndWitnessAddCanUpdateTheKnownRow(): void
    {
        $history = self::mountClaimed();
        $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $writer = 'known-catalog-row-writer';
        TruthSourceRegistry::unregisterAgent('catalog-history-writer');
        TruthSourceRegistry::register(
            HilosDbContext::i18nCatalogUpdates,
            TruthSourceKeys::listed('1'),
            $writer,
            new TruthSourceOperations(TruthSourceOperation::Update),
        );
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        ExecutionContext::run(new ExecutionFrame(agentId: $writer), static function () use ($history, $event): void {
            self::assertTrue($event->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
            self::assertTrue($event->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
            try {
                $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
                self::fail('Item Update does not grant opening a history record.');
            } catch (CreateNotAllowedException) {
                self::assertSame(3, self::$historyChanges);
            }
        });
        self::assertSame(['claim', 'open', 'sources', 'finish'], array_column(self::$writes, 'kind'));
        self::assertSame('48', self::$row['cldr_version']);
        self::assertSame(200, self::$row['finished_at']);
    }

    /** A rolled-back row update can claim its first witness position with only the original item grant. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnItemUpdateWriterCanSettleItsRolledBackWriteAtTheOriginalKey(): void
    {
        $history = self::mountClaimed();
        $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $key = $event->id;
        self::assertSame(1, $key);
        $before = self::$row;
        $prefix = self::$writes;
        $writer = 'known-catalog-row-writer';
        TruthSourceRegistry::unregisterAgent('catalog-history-writer');
        TruthSourceRegistry::register(
            HilosDbContext::i18nCatalogUpdates,
            TruthSourceKeys::listed((string)$key),
            $writer,
            new TruthSourceOperations(TruthSourceOperation::Update),
        );
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        Hilos::$sr = new SignalRouter();
        $observer = $this->createMock(SourceChangeSubscriberInterface::class);
        $observer->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($observer);

        ExecutionContext::run(new ExecutionFrame(agentId: $writer), static function () use ($event, $key, $before, $prefix): void {
            self::$loseCommit = true;
            try {
                $event->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER);
                self::fail('The item update lost its COMMIT reply.');
            } catch (CatalogHistoryCommitUnknownException $failure) {
                $pending = $failure->commit;
            }

            self::assertSame([3], array_column($pending->writes, 'id'));
            self::assertSame([$key], array_column($pending->writes, 'historyId'));
            self::assertSame('48', self::$committingRow['cldr_version']);
            self::assertSame($before, self::$row);
            self::assertSame($prefix, self::$writes);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $mutations = self::$historyChanges;
            self::assertFalse($pending->settle());
            self::assertSame($mutations, self::$historyChanges);
            self::assertSame([1, 2, 3], array_keys(self::$writes));
            self::assertSame($prefix, array_slice(self::$writes, 0, 2, preserve_keys: true));
            self::assertSame(['claim', 'open', 'barrier'], array_column(self::$writes, 'kind'));
            self::assertSame(self::FIXTURE_HOLDER, self::$writes[3]['holder_id']);
            self::assertNull(self::$writes[3]['history_id']);
            self::assertSame($before, self::$row);
            self::assertSame($key, $event->id);
            self::assertNull($event->cldrVersion);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $queries = self::$sqlQueries;
            self::assertFalse($pending->settle());
            self::assertSame($queries, self::$sqlQueries);
        });
    }

    /** A read in the first ORM context marks its held object for a lazy refresh when the group rolls back. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMembershipUndoCompensatesTheOriginalCreateWithoutLazySql(): void
    {
        $history = self::mountClaimed();
        $otherDb = new class extends HilosDbContext {};
        $otherDb->configure();
        $mirrors = [];
        $reactions = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors): void {
            $mirrors[] = $change;
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$reactions): void {
            $reactions[] = $change;
        });
        SourceChangeBus::subscribe($observer);

        Database::transactionStart();
        $event = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        $other = $otherDb->i18nCatalogUpdates['1'];
        self::assertNotSame($event->getObject(), $other->getObject());
        self::assertTrue($other->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
        self::assertSame($event->getObject(), $history->lastFinishedAttempt()?->getObject());
        self::assertSame(200, $event->finishedAt);
        $queries = self::$sqlQueries;
        self::$loseCommit = true;
        try {
            Database::transactionCommit();
            self::fail('A missing COMMIT reply leaves the group pending.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertCount(2, $failure->commit->writes);
        }
        self::assertSame($queries, self::$sqlQueries);
        self::assertSame(1, self::$connections, 'Undo must not reopen the discarded session.');
        self::assertNull($event->id);
        self::assertFalse(isset($history['1']));
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertSame([], $reactions);
        $membership = array_values(array_filter(
            $mirrors,
            static fn (SourceChange $change): bool => $change->mutationType !== TableMutationType::Update,
        ));
        // Undo removes the second context's lazy entry before removing the original insertion.
        self::assertSame(
            [TableMutationType::Create, TableMutationType::Delete, TableMutationType::Delete],
            array_column($membership, 'mutationType'),
        );
        self::assertSame(['1', '1', '1'], array_column($membership, 'sourceId'));
        self::assertSame($membership[0]->row, $membership[2]->row);

        self::$row = self::$committingRow;
        self::$writes = self::$committingWrites;
        self::assertTrue($failure->commit->isCommitted());
        $queries = self::$sqlQueries;
        self::assertSame($event, $history[1]);
        self::assertSame($event->getObject(), $history->getObjectCollection()[1]);
        self::assertSame($other, $otherDb->i18nCatalogUpdates[1]);
        self::assertSame($other->getObject(), $otherDb->i18nCatalogUpdates->getObjectCollection()[1]);
        self::assertSame(200, $other->finishedAt);
        self::assertSame(200, $event->toArray()['finishedAt']);
        self::assertSame($queries, self::$sqlQueries);
        self::assertSame([TableMutationType::Create, TableMutationType::Update], array_column($reactions, 'mutationType'));
    }

    /** @return CatalogHistoryCommit Pending group from a modeled missing reply with no rows committed */
    private static function loseOpenCommit(CatalogUpdateHistory $history): CatalogHistoryCommit
    {
        self::$loseCommit = true;
        try {
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        } catch (CatalogHistoryCommitUnknownException $failure) {
            return $failure->commit;
        }

        self::fail('Expected a pending commit.');
    }

    /** @return iterable<string, array{bool, int, bool, 3?: list<?string>}> Entry point, diagnostic, send and optional readings */
    public static function falseCommitOutcomes(): iterable
    {
        foreach ([false, true] as $callback) {
            $entry = $callback ? 'callback' : 'direct';
            yield "{$entry} server deadlock" => [$callback, DeadlockDetectedException::MYSQL_ERROR_CODE, false];
            yield "{$entry} lost reply" => [$callback, LostConnectionException::MYSQL_ERROR_CODE, false];
            $wide = '18446744073709551614';
            yield "{$entry} local out of sync" => [$callback, self::COMMANDS_OUT_OF_SYNC, true, [$wide, $wide]];
            yield "{$entry} missing first reading" => [$callback, self::COMMANDS_OUT_OF_SYNC, true, [null, $wide]];
            yield "{$entry} missing second reading" => [$callback, self::COMMANDS_OUT_OF_SYNC, true, [$wide, null]];
            yield "{$entry} invalid readings" => [$callback, self::COMMANDS_OUT_OF_SYNC, true, ['unknown', 'unknown']];
            yield "{$entry} out of range readings" => [
                $callback, self::COMMANDS_OUT_OF_SYNC, true, ['18446744073709551616', '18446744073709551616'],
            ];
            yield "{$entry} unproven out of sync" => [$callback, self::COMMANDS_OUT_OF_SYNC, false];
            yield "{$entry} without diagnostic" => [$callback, 0, false];
        }
    }

    /** Driver entry and a physical COMMIT send are independent observations. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('falseCommitOutcomes')]
    public function testFalseDriverCommitFollowsThePhysicalBoundary(bool $callback, int $code, bool $local, array $readings = []): void
    {
        $history = self::mountClaimed();
        $this->captureCleanupLog();
        $events = [];
        $held = null;
        $work = static function () use ($history, $code, $local, &$events, &$held): void {
            $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            Database::onRollback(static function () use (&$events): void {
                $events[] = 'undo';
            });
            Database::onRollback(static function () use (&$events): void {
                self::assertFalse(Database::isConnected());
                self::assertDmlRefusedBeforeDriver();
                $events[] = 'refused SQL';
            });
            Database::afterCommit(static function () use (&$events): void {
                $events[] = 'announce';
            });
            self::$falseCommit = true;
            self::$errorCode = $code;
            self::$refuseCommitLocally = $local;
        };
        self::$queryReadings = $readings;
        $known = $code === DeadlockDetectedException::MYSQL_ERROR_CODE || $readings === ['18446744073709551614', '18446744073709551614'];
        try {
            if ($callback) {
                Database::transaction(DatabaseNames::PRIMARY, $work);
            } else {
                Database::transactionStart();
                $work();
                Database::transactionCommit();
            }
            self::fail('A false commit response cannot confirm the write.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertFalse($known);
            self::assertInstanceOf(DatabaseRuntimeException::class, $failure->getPrevious());
            self::assertSame($code, $failure->getPrevious()->getCode());
            self::assertSame('Driver returned false', $failure->getPrevious()->getMysqlErrorMessage());
            self::assertSame('COMMIT', $failure->getPrevious()->getQuery());
            self::assertCount(1, $failure->commit->writes);
            self::assertNull($failure->commit->isCommitted());
        } catch (DatabaseRuntimeException $failure) {
            self::assertTrue($known);
            self::assertSame($code, $failure->getCode());
            self::assertSame('Driver returned false', $failure->getMysqlErrorMessage());
            self::assertSame('COMMIT', $failure->getQuery());
            if (!$callback) {
                $this->expectFailedLevelOnCommit();
                Database::transactionRollback();
            }
        }

        self::assertSame(1, self::$commits);
        self::assertSame($local ? 0 : 1, self::$sentCommits);
        self::assertSame(0, self::$rollbacks);
        self::assertSame(1, self::$closes);
        self::assertSame(['refused SQL', 'undo'], $events);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNull($held->id);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertSame($known ? 1 : 2, self::$connections, 'Only the pending outcome read may reopen the handle.');
    }

    /** @return iterable<string, array{bool, string}> Entry and warning source */
    public static function driverWarnings(): iterable
    {
        foreach ([false, true] as $callback) {
            $entry = $callback ? 'callback' : 'direct';
            yield "{$entry} reading the commit reply" => [$callback, 'commit'];
            yield "{$entry} draining before commit" => [$callback, 'drain'];
            yield "{$entry} reading an ordinary commit reply" => [$callback, 'ordinary'];
        }
    }

    /** The driver double raises the PHP warning at the specified phase of its normal entry. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('driverWarnings')]
    public function testPhpWarningPreservesTheOutcomeOfItsDriverPhase(bool $callback, string $phase): void
    {
        $history = self::mountClaimed();
        $warning = new ErrorException('Driver could not read the response', severity: E_WARNING);
        $events = [];
        $mirrors = [];
        $reactions = [];
        $mirror = $this->createStub(SourceMirrorSubscriberInterface::class);
        $mirror->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$mirrors): void {
            $mirrors[] = $change;
        });
        SourceChangeBus::subscribe($mirror);
        $observer = $this->createStub(SourceChangeSubscriberInterface::class);
        $observer->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use (&$reactions): void {
            $reactions[] = $change;
        });
        SourceChangeBus::subscribe($observer);
        $held = null;
        $calls = 0;
        $batch = 'SELECT 1; SELECT 2';
        $work = static function () use ($history, $warning, $phase, $batch, &$events, &$held, &$calls): void {
            $calls++;
            Database::sql('UPDATE mixed_work SET value = 2');
            if ($phase !== 'ordinary') {
                $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
                self::assertTrue($held->actions->recordSources(new CatalogSourceVersions('48', null), self::FIXTURE_HOLDER));
            }
            Database::onRollback(static function () use (&$events): void {
                self::assertFalse(Database::isConnected());
                self::assertDmlRefusedBeforeDriver();
                $events[] = 'undo';
            });
            Database::onRollback(static function (): void {
                Database::transactionRollbackSilent();
            });
            Database::afterCommit(static function () use (&$events): void {
                $events[] = 'announce';
            });
            if ($phase === 'drain') {
                self::assertSame(['value' => 1], Database::sql($batch)->firstRow());
                self::$driverFailures['next'] = $warning;
                self::$abortAtDriverPhase = 'next';
            } else {
                self::$commitWarning = $warning;
            }
        };

        $pending = null;
        try {
            if ($callback) {
                Database::transaction(DatabaseNames::PRIMARY, $work);
            } else {
                Database::transactionStart();
                $work();
                Database::transactionCommit();
            }
            self::fail('A warning cannot confirm the commit.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            self::assertSame('commit', $phase);
            $pending = $failure->commit;
            self::assertInstanceOf(DatabaseRuntimeException::class, $failure->getPrevious());
            self::assertSame('COMMIT', $failure->getPrevious()->getQuery());
            self::assertSame($warning, $failure->getPrevious()->getPrevious());
        } catch (DatabaseRuntimeException $failure) {
            self::assertNotSame('commit', $phase);
            self::assertSame($phase === 'drain' ? $batch : 'COMMIT', $failure->getQuery());
            self::assertSame($warning, $failure->getPrevious());
        }

        self::assertSame(['undo'], $events);
        self::assertSame($phase === 'drain' ? 0 : 1, self::$sentCommits);
        self::assertSame(self::$sentCommits, self::$commits);
        self::assertSame(1, self::$connections);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertSame(0, self::$ordinaryValue);
        self::assertNull($held?->id);
        self::assertSame([], $reactions);
        if ($phase !== 'ordinary') {
            $membership = array_values(array_filter(
                $mirrors,
                static fn (SourceChange $change): bool => $change->mutationType !== TableMutationType::Update,
            ));
            self::assertSame([TableMutationType::Create, TableMutationType::Delete], array_column($membership, 'mutationType'));
            self::assertSame($membership[0]->sourceId, $membership[1]->sourceId);
        }
        self::assertSame((int)($phase === 'drain'), self::$serverRollbacks);
        if ($pending === null && !$callback) {
            $this->expectFailedLevelOnCommit();
            Database::transactionRollback();
        }
        self::assertFalse(Database::hasOpenTransactions());
        if ($pending === null) {
            return;
        }

        self::assertSame(1, self::$closes);
        self::assertSame(0, self::$rollbacks);
        self::assertFalse(Database::isConnected());
        self::assertSame([2, 3], array_column($pending->writes, 'id'));
        self::assertSame(['open', 'sources'], array_column($pending->writes, 'kind'));
        self::assertSame(array_column(array_slice(self::$committingWrites, 1), 'operation_id'), array_column($pending->writes, 'operationId'));
        self::assertCount(2, array_unique(array_column($pending->writes, 'operationId')));
        self::assertSame(2, self::$committingOrdinaryValue);

        self::$row = self::$committingRow;
        self::$ordinaryValue = self::$committingOrdinaryValue;
        self::$writes = array_slice(self::$committingWrites, 0, 2, preserve_keys: true);
        self::assertNull($pending->isCommitted());
        self::$writes = self::$committingWrites;
        self::assertTrue($pending->isCommitted());
        self::assertSame(2, self::$connections);
        self::assertSame(1, $calls);
        self::assertSame(1, self::$sentCommits);
        self::assertSame(['undo'], $events);
        self::assertSame([TableMutationType::Create, TableMutationType::Update], array_column($reactions, 'mutationType'));
        self::assertSame(['cldr_version' => '48'], $reactions[1]->row);
    }

    /** Failed BEGIN and failed witness insertion stay on the pre-COMMIT path. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFalseDriverResultsBeforeCommit(): void
    {
        $history = self::mountClaimed();
        self::$errorCode = DeadlockDetectedException::MYSQL_ERROR_CODE;
        self::$falseBegin = true;
        try {
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            self::fail('An unsuccessful BEGIN must stop both writes.');
        } catch (DeadlockDetectedException $failure) {
            self::assertSame('START TRANSACTION', $failure->getQuery());
            self::assertSame(0, self::$historyChanges);
            self::assertSame(0, self::$begins);
            self::assertSame(0, self::$closes);
            self::assertFalse(Database::hasOpenTransactions());
        }
        self::$errorCode = DuplicateEntryException::MYSQL_ERROR_CODE;
        self::$falseWitness = true;
        try {
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            self::fail('An unsuccessful witness insert requires rollback.');
        } catch (DuplicateEntryException $failure) {
            self::assertStringContainsString('hilos_i18n_catalog_write', $failure->getQuery());
            self::assertSame(1, self::$rollbacks);
        }
        self::assertSame(0, self::$commits);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** Failure of an observer runs after the double has already installed both rows. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnAnnouncementFailureAfterCommitKeepsBothRowsAndRunsTheRestOnce(): void
    {
        $history = self::mountClaimed();
        $calls = [];
        Database::transactionStart();
        $held = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        Database::afterCommit(static function () use (&$calls): void {
            $calls[] = 'first';
            throw new RuntimeException('Reaction failed');
        });
        Database::afterCommit(static function () use (&$calls): void {
            $calls[] = self::$writes[2]['kind'];
        });
        try {
            Database::transactionCommit();
            self::fail('The reaction failure must reach the caller outside a handler.');
        } catch (AnnouncementFailedException $failure) {
            self::assertSame('Reaction failed', $failure->getPrevious()->getMessage());
        }
        Database::transactionRollback();
        self::assertSame(['first', 'open'], $calls);
        self::assertSame($held->id, self::$row['id']);
        self::assertSame($held->id, self::$writes[2]['history_id']);
        self::assertSame(0, self::$rollbacks);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** The driver can lose the finish reply and then admit the same outcome, code and timestamp from another call. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('commitOutcomes')]
    public function testTheSameFinishIsOnlyOursWithOurWitness(bool $commit): void
    {
        $history = self::mountClaimed();
        $attempt = $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
        self::$loseCommit = true;
        try {
            $attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER);
            self::fail('The individual finish lost its reply.');
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $pending = $failure->commit;
        }
        self::assertNull($attempt->finishedAt);
        self::assertSame('finish', $pending->writes[0]->kind);
        self::assertSame(3, $pending->writes[0]->id);
        self::assertSame(200, $pending->writes[0]->values['finished_at']);
        self::assertSame($attempt->runId, $pending->writes[0]->runId);
        self::assertNull($pending->isCommitted());
        if ($commit) {
            self::$row = self::$committingRow;
            self::$writes = self::$committingWrites;
        } else {
            self::assertTrue($attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
        }
        self::assertSame(self::$committingRow, self::$row);
        self::assertSame($commit, $pending->isCommitted());
        self::assertSame(200, $attempt->finishedAt);
        self::assertFalse($attempt->getObject()->hasChanges());
        self::assertFalse($attempt->actions->finish(CatalogUpdateOutcome::Succeeded, 0, 200, self::FIXTURE_HOLDER));
        self::assertSame(200, $attempt->finishedAt);
        self::assertSame(['claim', 'open', 'finish'], array_column(self::$writes, 'kind'));
    }

    /** The driver records every lock and commit while the mirror is still inside the first pair. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCaughtMirrorReentryForcesTheWholeGroupToRollBack(): void
    {
        $history = self::mountClaimed();
        $subscriber = $this->createStub(SourceMirrorSubscriberInterface::class);
        $caught = [];
        $subscriber->method('onSourceChange')->willReturnCallback(static function (SourceChange $change) use ($history, &$caught): void {
            if ($change->mutationType !== TableMutationType::Create) {
                return;
            }
            try {
                $history->actions->recordBuiltIn(str_repeat('c', 64), 100);
            } catch (DatabaseException $failure) {
                $caught[] = $failure->getMessage();
            }
            try {
                Database::transactionCommit();
            } catch (TransactionNotOpenException $failure) {
                $caught[] = $failure->getMessage();
            }
        });
        SourceChangeBus::subscribe($subscriber);
        try {
            $history->actions->open(self::runRequest(), 100, self::FIXTURE_HOLDER);
            self::fail('Reentry cannot leave the original pair eligible for commit.');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString('until the catalog history transaction rolls back', $failure->getMessage());
            self::assertSame([
                'The transaction cannot accept another catalog history write.',
                'Cannot commit an unfinished catalog history write.',
            ], $caught);
        }
        self::assertSame(1, self::$locks);
        self::assertSame(0, self::$commits);
        self::assertSame(1, self::$rollbacks);
        self::assertNull(self::$row);
        self::assertSame(['claim'], array_column(self::$writes, 'kind'));
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** @return I18nCatalogUpdateAgent Real updater on the isolated driver and its normal execution context */
    private static function updater(): I18nCatalogUpdateAgent
    {
        $agent = new I18nCatalogUpdateAgent();
        self::mount($agent->getId());
        OwnershipDeclaration::claimAll($agent);

        return $agent;
    }

    /**
     * @param string $writer Execution identity for the mounted actions
     * @return CatalogUpdateHistory Real mounted actions over a process-local driver
     */
    public static function mount(string $writer = 'catalog-history-writer'): CatalogUpdateHistory
    {
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqli.php';
        require_once __DIR__ . '/Fixtures/CatalogHistoryMysqliResult.php';
        Database::configure(database: 'catalog_history_test');
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        TruthSourceRegistry::register(HilosDbContext::i18nCatalogUpdates, TruthSourceKeys::all(), $writer);
        TruthSourceRegistry::registerCreate(HilosDbContext::i18nCatalogWrites, $writer);
        ExecutionContext::push(new ExecutionFrame(agentId: $writer));

        return Hilos::$db->i18nCatalogUpdates;
    }

    /** @return CatalogUpdateHistory Mounted actions after the fixture writer has joined */
    public static function mountClaimed(): CatalogUpdateHistory
    {
        $history = self::mount();
        self::claimFixtureHolder();

        return $history;
    }

    /** Keep the committed claim while starting each driver's measurements with a fresh session. */
    private static function claimFixtureHolder(): void
    {
        self::assertTrue(Hilos::$db->i18nCatalogWrites->actions->claim(null, self::FIXTURE_HOLDER));
        Database::close();
        Database::configure(database: 'catalog_history_test');
        self::$begins = 0;
        self::$commits = 0;
        self::$sentCommits = 0;
        self::$connections = 0;
        self::$closes = 0;
        self::$locks = 0;
        self::$sqlQueries = 0;
        self::$multiQueryProbes = 0;
        self::$probeSql = null;
    }

    /** @return CatalogUpdateRun Request recognized by the driver */
    public static function runRequest(): CatalogUpdateRun
    {
        return new CatalogUpdateRun(str_repeat('b', 32), CatalogUpdateRequest::manual());
    }

    private static function leaveHistorySyncPending(string $id = '1'): void
    {
        $reads = self::$historyReads;
        self::$loseHistoryRead = true;
        try {
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(HilosDbContext::i18nCatalogUpdates, $id, ['cldr_version' => '48']));
            self::fail('The update must leave the held row awaiting a fresh answer.');
        } catch (LostConnectionException) {
            self::assertSame($reads + 1, self::$historyReads);
        }
    }

    private static function evidenceQuery(CatalogHistoryConnection $connection, string $sql): void
    {
        $table = '`catalog_history_test`.`hilos_i18n_catalog_write`';
        if ($sql === "SELECT * FROM {$table} ORDER BY `id` DESC LIMIT 1") {
            self::assertFalse($connection->inTransaction);
            if (self::$writes !== []) {
                $connection->result = new CatalogHistoryResult(self::$writes[array_key_last(self::$writes)]);
            }
            return;
        }
        if ($sql === "SELECT * FROM {$table} ORDER BY `id` DESC LIMIT 1 FOR UPDATE NOWAIT") {
            self::assertTrue($connection->inTransaction);
            self::$locks++;
            if (self::$busy) {
                throw new mysqli_sql_exception('Pending tail', LockWaitTimeoutException::MYSQL_ERROR_CODE);
            }
            $connection->locked = true;
            if ($connection->writes !== []) {
                $connection->result = new CatalogHistoryResult($connection->writes[array_key_last($connection->writes)]);
            }
            return;
        }
        if (str_starts_with($sql, "SELECT * FROM {$table} WHERE `id` BETWEEN ")) {
            self::$evidenceReads++;
            self::assertFalse($connection->inTransaction);
            if (self::$loseEvidenceRead) {
                self::$loseEvidenceRead = false;
                throw new mysqli_sql_exception('Evidence read lost', LostConnectionException::MYSQL_ERROR_CODE);
            }
            self::assertSame(1, preg_match('/BETWEEN (\d+) AND (\d+) OR `operation_id` IN \((.+)\) ORDER BY `id` ASC$/', $sql, $range));
            $rows = [];
            foreach (self::$writes as $row) {
                if (($row['id'] >= $range[1] && $row['id'] <= $range[2]) || str_contains($range[3], $row['operation_id'])) {
                    $rows[] = $row;
                }
            }
            if ($rows !== []) {
                $connection->result = new CatalogHistoryResult(array_shift($rows), $rows);
            }
            return;
        }
        self::assertTrue($connection->inTransaction);
        $insert = $connection->writes === [] ? 'SET STATEMENT innodb_lock_wait_timeout=0 FOR INSERT INTO ' : 'INSERT INTO ';
        self::assertStringStartsWith($insert . "{$table} (`id`, `operation_id`, `kind`, `history_id`, `holder_id`)", $sql);
        $pattern = "/VALUES \((\d+), '([0-9a-f]{32})', '([a-z_]+)', (NULL|\d+), (NULL|'[0-9a-f]{32}')\)$/";
        self::assertSame(1, preg_match($pattern, $sql, $match), $sql);
        $id = (int)$match[1];
        if (self::$witnessError !== null || isset($connection->writes[$id])) {
            throw new mysqli_sql_exception('Position already taken', self::$witnessError ?? DuplicateEntryException::MYSQL_ERROR_CODE);
        }
        $historyId = $match[4] === 'NULL' ? null : (int)$match[4];
        if ($historyId !== null) {
            self::assertSame($connection->transactionRow['id'], $historyId);
        }
        $connection->writes[$id] = [
            'id' => $id,
            'operation_id' => $match[2],
            'kind' => $match[3],
            'history_id' => $historyId,
            'holder_id' => $match[5] === 'NULL' ? null : trim($match[5], "'"),
        ];
        $connection->affected = 1;
    }

    public static function transactionState(CatalogHistoryConnection $connection, string $sql): CatalogHistoryResult|false
    {
        self::assertFalse($connection->closed);
        if (self::$failStateProbe) {
            self::$stateProbes++;
            throw new mysqli_sql_exception('Transaction state read refused', 1142);
        }
        if ($connection->pendingResult) {
            return false;
        }
        if ($sql === 'SELECT @@in_transaction, @@innodb_rollback_on_timeout') {
            self::assertStringContainsString('MariaDB', self::$serverInfo);
            self::$stateProbes++;

            return new CatalogHistoryResult(
                [
                    'in_transaction' => $connection->inTransaction ? '1' : '0',
                    'innodb_rollback_on_timeout' => self::$rollbackOnTimeout ? '1' : '0',
                ],
                transactionProbe: true,
            );
        }
        if ($sql === 'SELECT @@innodb_rollback_on_timeout') {
            self::assertStringNotContainsString('MariaDB', self::$serverInfo);
            self::$stateProbes++;

            return new CatalogHistoryResult(
                ['innodb_rollback_on_timeout' => self::$rollbackOnTimeout ? '1' : '0'],
                transactionProbe: true,
            );
        }
        self::assertStringContainsString('performance_schema.events_transactions_current', $sql);
        self::assertStringContainsString('CAST(THREAD_ID AS CHAR), CAST(EVENT_ID AS CHAR)', $sql);
        self::assertStringContainsString("STATE = 'ACTIVE' AND END_EVENT_ID IS NULL AND AUTOCOMMIT = 'NO'", $sql);
        if (str_contains(self::$serverInfo, 'MariaDB')) {
            self::assertStringContainsString('PROCESSLIST_ID = CONNECTION_ID()', $sql);
        } else {
            self::assertStringContainsString('PS_CURRENT_THREAD_ID()', $sql);
        }
        $initial = $connection->eventReads++ === 0;
        if (!$initial) {
            self::$stateProbes++;
        }
        $row = [];
        if ($connection->eventState === 'ACTIVE' && !($initial && self::$missBeginEvent)) {
            $row = ['thread' => $initial ? '18446744073709551615' : self::$threadAfterBegin];
            if ($initial || !self::$omitEventAfterBegin) {
                $row['event'] = $connection->eventId;
            }
        }

        return new CatalogHistoryResult($row, transactionProbe: true);
    }

    public static function failDriverPhase(string $phase, ?CatalogHistoryConnection $connection = null): void
    {
        $failure = self::$driverFailures[$phase] ?? null;
        if ($failure === null) {
            return;
        }
        unset(self::$driverFailures[$phase]);
        if ($connection !== null && self::$abortAtDriverPhase === $phase) {
            self::assertTrue($connection->inTransaction);
            $connection->discardTransaction();
            self::$serverRollbacks++;
        }
        if ($phase === 'probe') {
            self::$stateProbes++;
        }
        throw $failure;
    }

    public static function query(CatalogHistoryConnection $connection, string $sql): void
    {
        $sourceUpdate = "UPDATE `catalog_history_test`.`hilos_i18n_catalog_update` SET `cldr_version` = '48', `flag_icons_version` = NULL";
        $finishUpdate = 'UPDATE `catalog_history_test`.`hilos_i18n_catalog_update` SET `outcome` = ';
        $open = " WHERE `id` = '1' AND `finished_at` IS NULL";
        $select = "SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `id` = '1'";
        $selectNumeric = 'SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `id` = 1';
        $connection->result = null;
        $connection->affected = 0;
        if ($sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') {
            return;
        }
        if ($sql === 'SELECT @@SESSION.sql_mode') {
            $connection->result = new CatalogHistoryResult(['sql_mode' => 'STRICT_TRANS_TABLES']);
            return;
        }
        if ($sql === 'SELECT 1' || $sql === 'SELECT 1; SELECT 2') {
            $connection->result = new CatalogHistoryResult(['value' => 1]);
            $connection->pendingResult = $sql === 'SELECT 1; SELECT 2';
            return;
        }
        if (str_starts_with($sql, 'RELEASE SAVEPOINT ')) {
            unset($connection->savepoints[substr($sql, strlen('RELEASE SAVEPOINT '))]);
            return;
        }
        if ($sql === 'UPDATE mixed_work SET value = 2') {
            if (self::$statementError !== 0) {
                $code = self::$statementError;
                self::$statementError = 0;
                if ($code === LockWaitTimeoutException::MYSQL_ERROR_CODE) {
                    $connection->applyTimeoutOutcome();
                } else {
                    self::assertTrue($connection->inTransaction);
                    $connection->discardTransaction();
                    if (MysqlClientErrorCode::isConnectionLost($code)) {
                        $connection->lost = true;
                    }
                    self::$serverRollbacks++;
                }
                throw new mysqli_sql_exception('Mixed work failed', $code);
            }
            if ($connection->inTransaction) {
                $connection->ordinaryValue = 2;
            } else {
                self::$ordinaryValue = 2;
            }
            return;
        }
        if ($sql === 'UPDATE mixed_work SET value = value + 1') {
            self::assertTrue($connection->inTransaction);
            $connection->ordinaryValue = ($connection->ordinaryValue ?? self::$ordinaryValue) + 1;
            return;
        }
        if ($sql === 'SELECT value FROM mixed_work') {
            $connection->result = new CatalogHistoryResult(['value' => $connection->ordinaryValue ?? self::$ordinaryValue]);
            return;
        }

        $runId = str_repeat('b', 32);
        if (str_contains($sql, '`hilos_i18n_catalog_write`')) {
            self::evidenceQuery($connection, $sql);
            return;
        }
        if (str_starts_with($sql, 'INSERT INTO `catalog_history_test`.`hilos_i18n_catalog_update` ')) {
            self::assertTrue($connection->inTransaction);
            self::assertTrue($connection->locked);
            $connection->locked = false;
            self::$historyChanges++;
            if (str_contains($sql, "'built_in'")) {
                self::assertStringContainsString("'" . str_repeat('c', 64) . "'", $sql);
                $connection->transactionRow = CatalogUpdateEntity::fromRow([
                    'id' => 1,
                    'kind' => 'built_in',
                    'catalog_fingerprint' => str_repeat('c', 64),
                    'started_at' => 100,
                    'finished_at' => 100,
                    'outcome' => 'succeeded',
                ])->toArray();
                $connection->affected = 1;
                return;
            }
            $openValues = "/VALUES \('external', '([0-9a-f]{32})', '(manual|scheduled)', ([01]), ([01]), ([01]), NULL, NULL, NULL, (\d+),/";
            self::assertSame(1, preg_match($openValues, $sql, $values), $sql);
            $connection->transactionRow = CatalogUpdateEntity::fromRow([
                'id' => 1,
                'kind' => 'external',
                'run_id' => $values[1],
                'trigger' => $values[2],
                'names' => (int)$values[3] === 1,
                'countries' => (int)$values[4] === 1,
                'flags' => (int)$values[5] === 1,
                'started_at' => (int)$values[6],
            ])->toArray();
            $connection->affected = 1;
            return;
        }
        $lookup = "SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `run_id` = ";
        if (str_starts_with($sql, $lookup)) {
            self::assertStringEndsWith(' LOCK IN SHARE MODE NOWAIT', $sql);
            if ($sql === $lookup . "'{$runId}' LOCK IN SHARE MODE NOWAIT") {
                if (self::$committingRow !== null) {
                    throw new mysqli_sql_exception('Pending COMMIT still owns the unique key', LockWaitTimeoutException::MYSQL_ERROR_CODE);
                }
                $connection->result = self::$row === null ? null : new CatalogHistoryResult(self::$row);
            }
            return;
        }

        switch ($sql) {
            case "SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `kind` = 'external'"
                . ' AND `finished_at` IS NOT NULL ORDER BY `finished_at` DESC, `id` DESC LIMIT 1 OFFSET 0':
                $current = $connection->transactionRow ?? self::$row;
                if (($current['finished_at'] ?? null) !== null) {
                    $connection->result = new CatalogHistoryResult($current);
                }
                return;
            case $sourceUpdate . $open:
                if (self::$loseUpdate) {
                    self::$loseUpdate = false;
                    throw new mysqli_sql_exception('Connection lost before UPDATE', LostConnectionException::MYSQL_ERROR_CODE);
                }
                $changes = ['cldr_version' => '48', 'flag_icons_version' => null];
                break;
            case str_replace("'48'", "'49'", $sourceUpdate) . $open:
                $changes = ['cldr_version' => '49', 'flag_icons_version' => null];
                break;
            case str_starts_with($sql, $finishUpdate) ? $sql : null:
                $finishValues = "/`outcome` = '(succeeded|failed|interrupted|stopped)', `exit_code` = (\d+), `finished_at` = (\d+) WHERE/";
                self::assertSame(1, preg_match($finishValues, $sql, $values), $sql);
                self::assertStringEndsWith($open, $sql);
                $changes = ['finished_at' => (int)$values[3], 'outcome' => $values[1], 'exit_code' => (int)$values[2]];
                break;
            case "SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update` WHERE `kind` = 'external' AND `finished_at` IS NULL":
                self::$openAttemptScans++;
                if (self::$loseOpenAttemptScan) {
                    self::$loseOpenAttemptScan = false;
                    throw new mysqli_sql_exception('Open attempt scan lost', LostConnectionException::MYSQL_ERROR_CODE);
                }
                $rows = array_values(array_filter(
                    [$connection->transactionRow ?? self::$row, self::$historyNeighbor],
                    static fn (?array $row): bool => ($row['kind'] ?? null) === 'external' && $row['finished_at'] === null,
                ));
                $connection->result = $rows === [] ? null : new CatalogHistoryResult(array_shift($rows), $rows);
                return;
            case 'SELECT * FROM `catalog_history_test`.`hilos_i18n_catalog_update`':
                $rows = array_values(array_filter([self::$row, self::$historyNeighbor]));
                $connection->result = $rows === [] ? null : new CatalogHistoryResult(array_shift($rows), $rows);
                return;
            case str_replace("= '1'", "= '2'", $select):
            case str_replace('= 1', '= 2', $selectNumeric):
                self::$historyReads++;
                if (self::$loseHistoryRead) {
                    self::$loseHistoryRead = false;
                    throw new mysqli_sql_exception('Neighbor read lost', LostConnectionException::MYSQL_ERROR_CODE);
                }
                $connection->result = self::$historyNeighbor === null ? null : new CatalogHistoryResult(self::$historyNeighbor);
                return;
            case $select:
            case $selectNumeric:
                self::$historyReads++;
                if (self::$loseHistoryRead && !$connection->inTransaction) {
                    self::$loseHistoryRead = false;
                    throw new mysqli_sql_exception('History read lost', LostConnectionException::MYSQL_ERROR_CODE);
                }
                if (self::$loseReadBack && ($connection->transactionRow['finished_at'] ?? null) !== null) {
                    self::$loseReadBack = false;
                    throw new mysqli_sql_exception('Connection lost after UPDATE', LostConnectionException::MYSQL_ERROR_CODE);
                }
                // The lock and the read-back return the same transaction's row.
                // Fall through.
            case $select . ' FOR UPDATE NOWAIT':
                if (self::$expectNonlockingReload) {
                    self::assertContains($sql, [$select, $selectNumeric]);
                    self::$expectNonlockingReload = false;
                }
                $row = $connection->transactionRow ?? self::$row;
                $connection->result = $row === null ? null : new CatalogHistoryResult($row);
                return;
            default:
                self::fail("Unexpected catalog history SQL [{$sql}]");
        }
        self::assertTrue($connection->inTransaction);
        self::assertTrue($connection->locked);
        $connection->locked = false;
        self::$historyChanges++;
        $before = $connection->transactionRow;
        $connection->transactionRow = array_replace($before, $changes);
        $connection->affected = (int)($connection->transactionRow !== $before);
    }
}

/** One connection's uncommitted row and its next result. */
final class CatalogHistoryConnection extends mysqli
{
    /** @var ?array<string, mixed> */
    public ?array $transactionRow = null;
    /** @var array<int, array<string, mixed>> */
    public array $writes = [];
    /** @var array<string, array> */
    public array $savepoints = [];
    public bool $inTransaction = false;
    public string $eventId = '18446744073709551612';
    public string $eventState = 'ROLLED BACK';
    public int $eventReads = 0;
    public bool $locked = false;
    public ?CatalogHistoryResult $result = null;
    public int $affected = 0;
    public bool $closed = false;
    public bool $lost = false;
    public bool $pendingResult = false;
    public bool $storeNextResult = false;
    public int $driverErrorCode = 0;
    public int $queryCommands = 0;
    public bool $hasCatalogWrites = false;
    public ?int $ordinaryValue = null;

    public function applyTimeoutOutcome(): void
    {
        if (CatalogHistoryConnectionTest::$abortOnTimeout || CatalogHistoryConnectionTest::$replaceOnTimeout) {
            $this->discardTransaction();
            CatalogHistoryConnectionTest::$serverRollbacks++;
        }
        if (CatalogHistoryConnectionTest::$replaceOnTimeout) {
            $this->inTransaction = true;
            $this->eventState = 'ACTIVE';
            $this->eventId = '18446744073709551613';
        }
    }

    public function discardTransaction(): void
    {
        $this->inTransaction = false;
        $this->eventState = 'ROLLED BACK';
        $this->transactionRow = null;
        $this->writes = [];
        $this->ordinaryValue = null;
        $this->savepoints = [];
        $this->hasCatalogWrites = false;
    }

    public function __construct()
    {
    }
}

final class CatalogHistoryResult extends mysqli_result
{
    private int $position = 0;

    /**
     * @param array<string, mixed> $row First result
     * @param list<array<string, mixed>> $remaining Other results
     */
    public function __construct(
        public readonly array $row,
        private readonly array $remaining = [],
        public readonly bool $transactionProbe = false,
    ) {
    }

    public function rewindRow(): void
    {
        $this->position = 0;
    }

    /** @return ?array<string, mixed> */
    public function fetchRow(): ?array
    {
        $position = $this->position++;
        if ($this->transactionProbe && $this->row === []) {
            return null;
        }

        return $position === 0 ? $this->row : ($this->remaining[$position - 1] ?? null);
    }
}
