<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\ObjectCollectionNotFoundException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Exception\Transaction\TransactionLeftOpenException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Object\Collection\AccountDeletions;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtMutation;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtPreparedIdentity;
use Hilos\Runtime\Snapshot\RtPreparedRow;
use Hilos\Runtime\Snapshot\RtVersionStore;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\State\Item\HilosProbeNote;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Utils\Logger;
use RuntimeException;
use Throwable;

/**
 * A transaction holds its announcements until it commits (HIL-1164), and takes this process's
 * memory back with its rows when it does not (HIL-1165).
 *
 * The rows are written the way the framework writes them - through a collection's actions - so
 * both announcements a write makes are exercised: the DB-sync frame to the other processes and
 * the fact on the source bus. What is pinned is the moment each reaches its listener: the mirror
 * at the write, the frame and the reaction at the commit of the outermost level, neither after a
 * rollback. The row cache is pinned beside the rows: after a rollback, a lost connection or a
 * failed commit it holds what the table holds. The nesting rules, the lazy BEGIN, the lost link
 * and the end-of-handler cleanup are pinned here too, against a real MySQL transaction: a
 * savepoint and a link that dies cannot be faked.
 */
final class DatabaseTransactionIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const int FIRST_USER_ID = 1164;
    private const int SECOND_USER_ID = 1165;
    private const int THIRD_USER_ID = 1166;

    private const int EFFECTIVE_AT = 1767225600000;

    /** Moment a write inside a transaction moves a request to, which a rollback has to take back. */
    private const int LATER_EFFECTIVE_AT = 1798761600000;

    /** Connection index a second session is opened on, to kill the first one from outside. */
    private const int KILLER_INDEX = 2;

    /** Key of a database collection nothing mounts, for a fact published by hand. */
    private const string UNMOUNTED_DB_COLLECTION = 'transaction-test-db';

    /** Key of a runtime collection nothing mounts, for a runtime fact published by hand. */
    private const string UNMOUNTED_RT_COLLECTION = 'transaction-test-rt';

    private ?SignalRouter $previousSignalRouter = null;

    private ?RtContext $previousRt = null;

    private TransactionTestMirror $mirror;

    private TransactionTestReaction $reaction;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSignalRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
        $this->mirror = new TransactionTestMirror();
        $this->reaction = new TransactionTestReaction();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe($this->mirror);
        SourceChangeBus::subscribe($this->reaction);
    }

    protected function tearDown(): void
    {
        SourceChangeBus::reset();
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;

        parent::tearDown();
    }

    /** A real SQL COMMIT installs the whole prepared Runtime prefix before even the earliest observer. */
    public function testSqlCommitInstallsPreparedRuntimeRootBeforeHeldObservers(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        $seen = [];
        Database::transactionStart();
        Database::afterCommit(function () use ($store, &$seen): void {
            $seen[] = [$store->cut()->revision(), $this->versionText($store), self::requestRows()];
        });
        $this->request(self::FIRST_USER_ID);
        $this->stageVersion($store, TableMutationType::Create, 'first');
        $this->request(self::SECOND_USER_ID);
        $this->stageVersion($store, TableMutationType::Update, 'final');
        self::assertSame(0, $store->cut()->revision());
        self::assertNull($this->versionText($store));
        Database::transactionCommit();
        self::assertSame([[2, 'final', 2]], $seen);
        self::assertSame('final', $this->versionText($store));
        unset($store);
        $this->retireVersions($arena);
    }

    /** Ordinary admission finishes before SQL; a killed COMMIT returns its reserve and never opens its FIFO prefix. */
    public function testSqlCommitAndFailureOwnThePreviouslyReservedOrdinaryPrefix(): void
    {
        $this->configureNamedRowConnection();
        $queue = new RtOrdinaryQueue(RtRowArena::process(), 2);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        try {
            foreach ([true, false] as $killCommit) {
                // Reopen the session killed by the previous case before the next SQL transaction.
                Database::sql('SELECT 1', index: 2);
                // An unsettled head keeps the committed cell in the FIFO for this case to read.
                $head = RtOrdinaryAdmission::reserve(1);
                $head->seal([[]]);
                $row = HilosProbeNote::create('ordinary-row', 'node', 'admitted before SQL');
                $seen = false;
                try {
                    Database::transaction('archive', function () use ($row, $queue, $killCommit, &$seen): void {
                        Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('ordinary transaction')", index: 2);
                        $admission = RtOrdinaryAdmission::reserve(1);
                        $admission->seal([
                            RtOrdinaryAdmission::operation(TableMutationType::Create, self::UNMOUNTED_RT_COLLECTION, null, $row),
                        ]);
                        $admission->settle();
                        self::assertSame(2, $queue->pendingOperations());
                        Database::afterCommit(static function () use (&$seen): void {
                            $seen = true;
                        });
                        if ($killCommit) {
                            $session = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
                            Database::sql('KILL ?', [$session], index: 0);
                        }
                    });
                    self::assertFalse($killCommit, 'The killed SQL transaction must fail');
                } catch (DatabaseRuntimeException $failure) {
                    if (!$killCommit) {
                        throw $failure;
                    }
                    self::assertTrue($killCommit);
                    self::assertStringContainsString('Query: COMMIT', $failure->getMessage());
                }
                self::assertSame(!$killCommit, $seen);
                self::assertFalse(Database::hasOpenTransactions());
                self::assertSame($killCommit ? 0 : 1, (int) Database::sql('SELECT COUNT(*) AS total FROM `hilos_user`')->field('total'));
                unset($head);
                $queue->advance(new RtWorkBudget());
                if (!$killCommit) {
                    $cursor = $queue->head();
                    self::assertNotNull($cursor);
                    $page = RtWorkDriver::runSynchronously($cursor->advance());
                    $fact = new RtMutation($queue->arena, $page);
                    self::assertSame('admitted before SQL', $fact->after()->values()->toNative()[HilosProbeNote::text]);
                    $cursor->cancel();
                    $queue->releaseHead();
                } else {
                    self::assertNull($queue->head());
                }
                while ($queue->arena->retention()->pendingReleases > 0) {
                    $queue->arena->advanceRetirement(new RtWorkBudget(11, 17));
                    $queue->advance(new RtWorkBudget(3, 5));
                }
                $queue->advance(new RtWorkBudget());
                self::assertSame(0, $queue->pendingOperations());
            }
        } finally {
            RtOrdinaryAdmission::reset();
        }
    }

    /**
     * The frames and the reaction wait for the commit and then come in the order of the writes;
     * the mirror is told at each write, because the code inside the transaction reads through it.
     *
     * @throws HilosException When a write or the transaction fails
     */
    public function testACommitReleasesTheAnnouncementsInTheOrderOfTheWrites(): void
    {
        Database::transactionStart();
        $first = $this->request(self::FIRST_USER_ID);
        $second = $this->request(self::SECOND_USER_ID);

        self::assertSame([], $this->drainDbFrames(), 'No frame leaves before the commit');
        self::assertSame([], $this->reaction->seen, 'No reaction hears a write before the commit');
        self::assertSame([$first, $second], $this->mirror->seen, 'The mirror is told at the write');
        self::assertSame(2, self::requestRows(), 'The rows are visible inside the transaction');

        Database::transactionCommit();

        self::assertSame([$first, $second], $this->drainDbFrames());
        self::assertSame([$first, $second], $this->reaction->seen);
        self::assertSame(2, self::requestRows());
    }

    /**
     * @throws HilosException When a write or the transaction fails
     */
    public function testARollbackDropsTheAnnouncementsWithTheRows(): void
    {
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);
        Database::transactionRollback();

        self::assertSame([], $this->drainDbFrames());
        self::assertSame([], $this->reaction->seen);
        self::assertSame(0, self::requestRows());
    }

    /**
     * @throws HilosException When a write or the transaction fails
     */
    public function testAPlainStartInsideAnOpenTransactionIsRefusedAndTheOpenOneStands(): void
    {
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);

        try {
            Database::transactionStart();
            self::fail('A plain start never nests');
        } catch (NestedTransactionRefusedException $refusal) {
            self::assertSame(
                'A transaction is already open on connection 0 at depth 1; a nested start needs every level started'
                . ' with Database::transactionStartNestable(), and this start was not',
                $refusal->getMessage(),
            );
        }

        self::assertSame(1, self::requestRows(), 'The open transaction is untouched: its row is still there');
        Database::transactionRollback();
        self::assertSame(0, self::requestRows(), 'And it is still one transaction, so the rollback takes the row');
        self::assertSame([], $this->drainDbFrames());
    }

    /**
     * @throws HilosException When the transaction fails
     */
    public function testOneUnmarkedLevelInTheChainRefusesTheNestedStart(): void
    {
        Database::transactionStart();
        try {
            Database::transactionStartNestable();
            self::fail('A marked start inside a plain transaction is refused');
        } catch (NestedTransactionRefusedException $refusal) {
            self::assertStringEndsWith('and level 1 was not', $refusal->getMessage());
        }
        Database::transactionRollback();

        Database::transactionStartNestable();
        try {
            Database::transactionStart();
            self::fail('A plain start inside a marked transaction is refused');
        } catch (NestedTransactionRefusedException $refusal) {
            self::assertStringEndsWith('and this start was not', $refusal->getMessage());
        }
        Database::transactionRollback();

        self::assertSame([], Database::handlerEnd(), 'Both refusals left the open transaction to its own rollback');
    }

    /**
     * @throws HilosException When a write or the transaction fails
     */
    public function testANestedRollbackTakesOnlyItsOwnRowsAndAnnouncements(): void
    {
        Database::transactionStartNestable();
        $outer = $this->request(self::FIRST_USER_ID);
        Database::transactionStartNestable();
        $this->request(self::SECOND_USER_ID);
        self::assertSame(2, self::requestRows());

        Database::transactionRollback();

        self::assertSame(1, self::requestRows(), 'The nested rollback takes its own row and leaves the outer one');
        self::assertSame([], $this->drainDbFrames(), 'Nothing leaves before the outermost commit');

        Database::transactionCommit();

        self::assertSame([$outer], $this->drainDbFrames());
        self::assertSame([$outer], $this->reaction->seen);
        self::assertSame(1, self::requestRows());
    }

    /**
     * @throws HilosException When a write or the transaction fails
     */
    public function testANestedCommitWaitsForTheOutermostOneWhoseRollbackTakesItAlong(): void
    {
        Database::transactionStartNestable();
        Database::transactionStartNestable();
        $this->request(self::FIRST_USER_ID);

        Database::transactionCommit();

        self::assertSame([], $this->drainDbFrames(), 'A nested commit releases nothing yet');
        self::assertSame([], $this->reaction->seen);
        self::assertSame(1, self::requestRows());

        Database::transactionRollback();

        self::assertSame([], $this->drainDbFrames());
        self::assertSame([], $this->reaction->seen);
        self::assertSame(0, self::requestRows());
    }

    /**
     * @throws HilosException When the rollback fails
     */
    public function testACommitWithNoTransactionIsRefusedAndARollbackWithNoneIsSilent(): void
    {
        try {
            Database::transactionCommit();
            self::fail('A commit with nothing to commit is a caller that believes its writes are saved');
        } catch (TransactionNotOpenException $refusal) {
            self::assertSame('No open transaction to commit on connection 0', $refusal->getMessage());
        }

        Database::transactionRollback();

        self::assertSame([], Database::handlerEnd());
    }

    /**
     * Closing the connection under a transaction leaves the level standing as failed: the next
     * query is refused rather than reconnected, the commit is refused, and the rollback closes it.
     *
     * @throws HilosException When a write, the rollback or the reconnect fails
     */
    public function testAClosedConnectionEndsItsTransactionAsFailed(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);
        $this->stageVersion($store, TableMutationType::Create, 'closed');

        Database::close();
        self::assertSame(0, $store->cut()->revision());
        self::assertNull($this->versionText($store));

        try {
            Database::sql('SELECT 1');
            self::fail('A query on the closed connection is not reconnected inside a transaction');
        } catch (DatabaseConnectionException) {
            self::assertFalse(Database::isConnected());
        }
        try {
            Database::transactionCommit();
            self::fail('The commit of a transaction that went with its session is refused');
        } catch (TransactionNotOpenException $refusal) {
            self::assertSame(
                'The transaction at depth 1 on connection 0 is already rolled back - its commit did not stand, or its'
                . ' connection was closed; roll it back to close it',
                $refusal->getMessage(),
            );
        }
        Database::transactionRollback();

        self::assertSame([], Database::handlerEnd(), 'The rollback closed the failed level');
        self::assertSame([], $this->drainDbFrames());
        self::assertSame([], $this->reaction->seen);

        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertSame(0, self::requestRows());
        $this->stageVersion($store, TableMutationType::Create, 'fresh');
        self::assertSame(1, $store->cut()->revision());
        unset($store);
        $this->retireVersions($arena);
    }

    /**
     * A link lost inside a transaction is not reconnected: reconnected, the transaction would be
     * gone without a word, the next writes would autocommit, and the commit would release the
     * announcements of rows the broken transaction never wrote. The query is refused, the commit
     * fails and marks the level, the caller's rollback closes it.
     *
     * @throws HilosException When a write, the kill, the rollback or the reconnect fails
     */
    public function testALostLinkInsideATransactionIsNotReconnectedAndEndsIt(): void
    {
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);
        $this->stageVersion($store, TableMutationType::Create, 'lost link');
        Database::sql('SELECT CONNECTION_ID() AS id');
        $this->killFromAnotherSession((int)Database::field('id'));

        try {
            Database::sql('SELECT 1');
            self::fail('A query on a lost link is not reconnected inside a transaction');
        } catch (DatabaseRuntimeException) {
            self::assertTrue(Database::isConnected(), 'The handle is the one that died: nothing reconnected');
        }
        try {
            Database::transactionCommit();
            self::fail('A commit on the lost link fails');
        } catch (DatabaseRuntimeException) {
            // The level is now failed and awaits the rollback below
        }
        try {
            Database::transactionCommit();
            self::fail('A second commit of the failed level is refused without SQL');
        } catch (TransactionNotOpenException) {
            // Refused by the stack, not by the link
        }
        self::assertSame(0, $store->cut()->revision());
        self::assertNull($this->versionText($store));
        Database::transactionRollback();
        unset($store);
        $this->retireVersions($arena);

        self::assertSame([], Database::handlerEnd(), 'The rollback closed the failed level');
        self::assertSame([], $this->drainDbFrames());
        self::assertSame([], $this->reaction->seen);

        Database::close();
        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertSame(0, self::requestRows(), 'The writes went with the link');
    }

    /**
     * A silent rollback is the first statement on a link that was killed, so the SQL that fails is
     * ROLLBACK itself. The caller raises the same error it held, the failure is logged with its
     * prefix, the handler owes nothing and no announcement leaves.
     *
     * @throws HilosException When a write, the kill or the reconnect fails
     */
    public function testASilentRollbackOfAKilledSessionLogsTheSqlFailureAndKeepsTheOperationError(): void
    {
        $operation = new LogicException('the write was refused');
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-transaction-silent-rollback');
        Logger::setLogFile($logFile);
        try {
            try {
                Database::transactionStart();
                $this->request(self::FIRST_USER_ID);
                Database::sql('SELECT CONNECTION_ID() AS id');
                $this->killFromAnotherSession((int)Database::field('id'));
                throw $operation;
            } catch (LogicException $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            self::fail('The operation failure still reaches the caller');
        } catch (LogicException $failure) {
            self::assertSame($operation, $failure);
            $log = (string)file_get_contents($logFile);
            self::assertStringContainsString('A silent transaction rollback failed: ', $log);
            self::assertStringContainsString("Query: ROLLBACK\n", $log);
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        self::assertSame([], Database::handlerEnd(), 'The silent rollback closed the level');
        self::assertSame([], $this->drainDbFrames(), 'No frame leaves for a write that did not stand');
        self::assertSame([], $this->reaction->seen, 'No reaction hears a write that did not stand');

        Database::close();
        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertSame(0, self::requestRows(), 'The writes went with the link');
    }

    /**
     * A connect by hand under a transaction whose BEGIN reached the server would take its session
     * away without a word: the next writes would autocommit, and the commit would release the
     * announcements of rows the server rolled back. It is refused before a new session opens, and
     * the transaction keeps its own one until its caller rolls it back.
     *
     * @throws HilosException When a write, a query or the rollback fails
     */
    public function testAConnectUnderATransactionThatReachedTheServerIsRefused(): void
    {
        Database::transactionStart();
        try {
            $this->request(self::FIRST_USER_ID);
            Database::sql('SELECT CONNECTION_ID() AS id');
            $session = (int)Database::field('id');
            try {
                Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
                self::fail('A connect must not replace the session of a transaction that reached the server');
            } catch (DatabaseConnectionException $refusal) {
                self::assertSame(
                    'Cannot replace connection 0 while a transaction that reached the server is open on it',
                    $refusal->getMessage(),
                );
            }
            Database::sql('SELECT CONNECTION_ID() AS id');
            self::assertSame($session, (int)Database::field('id'), 'The refused connect left the transaction its session');
            Database::transactionRollback();

            self::assertSame(0, self::requestRows());
            self::assertSame([], Database::handlerEnd(), 'The rollback closed the transaction');
        } finally {
            self::releaseWhatTheCaseLeft();
        }
    }

    /**
     * A rollback step that starts a transaction on the connection whose level it rolls back is
     * refused: let through, its BEGIN would commit the very rows the rollback is taking back.
     *
     * @throws HilosException When a write, the rollback or the count fails
     */
    public function testARollbackStepIsRefusedAStartOnTheConnectionItRollsBack(): void
    {
        $refusal = null;
        Database::transactionStart();
        try {
            $this->request(self::FIRST_USER_ID);
            Database::onRollback(static function () use (&$refusal): void {
                try {
                    Database::transactionStart();
                } catch (NestedTransactionRefusedException $failure) {
                    $refusal = $failure;
                }
            });
            Database::transactionRollback();

            self::assertInstanceOf(NestedTransactionRefusedException::class, $refusal, 'The rollback step started a transaction');
            self::assertSame(0, self::requestRows());
            self::assertSame([], Database::handlerEnd(), 'The rollback closed its transaction, and the step opened none');
        } finally {
            self::releaseWhatTheCaseLeft();
        }
    }

    /**
     * A rollback step cannot end the level it rolls back, nor pass that end on to the level under
     * it: its commit is refused, its rollback does nothing, and the parent stays open for its own
     * caller, who commits the parent's row without the child's.
     *
     * @throws HilosException When a write, a query or the transaction fails
     */
    public function testARollbackStepCannotEndTheLevelItRollsBack(): void
    {
        $commitRefusal = null;
        $rollbackFailure = null;
        Database::transactionStartNestable();
        try {
            $parent = $this->request(self::FIRST_USER_ID);
            Database::sql('SELECT 1');
            Database::transactionStartNestable();
            $this->request(self::SECOND_USER_ID);
            Database::sql('SELECT 1');
            Database::onRollback(static function () use (&$commitRefusal): void {
                try {
                    Database::transactionCommit();
                } catch (TransactionNotOpenException $refusal) {
                    $commitRefusal = $refusal;
                }
                Database::transactionRollback();
            });
            try {
                Database::transactionRollback();
            } catch (HilosException $failure) {
                // Read after the step's own outcome: a commit from the step is what takes the savepoint away
                $rollbackFailure = $failure;
            }

            self::assertInstanceOf(TransactionNotOpenException::class, $commitRefusal, 'The rollback step committed a level');
            self::assertNull($rollbackFailure?->getMessage(), 'The rollback of the child stands');
            Database::transactionCommit();
            self::assertSame(1, self::requestRows(), 'The parent row stands, the child row went with its rollback');
            self::assertSame([$parent], $this->drainDbFrames());
        } finally {
            self::releaseWhatTheCaseLeft();
        }
    }

    /**
     * The SQL of a rollback step after the link was lost is not reconnected: reconnected, it would
     * run with autocommit on a new session, outside the transaction it undoes. The step hears the
     * driver's loss, and no return after a loss is counted.
     *
     * @throws HilosException When a write, the kill or the reconnect fails
     */
    public function testARollbackStepAfterALostLinkIsNotReconnected(): void
    {
        $returns = Database::returnsAfterLoss();
        $stepOutcome = null;
        Database::transactionStart();
        try {
            $this->request(self::FIRST_USER_ID);
            Database::onRollback(static function () use (&$stepOutcome): void {
                try {
                    Database::sql('SELECT CONNECTION_ID() AS id');
                    $stepOutcome = (int)Database::field('id');
                } catch (GoneAwayException | LostConnectionException $loss) {
                    $stepOutcome = $loss;
                }
            });
            Database::sql('SELECT CONNECTION_ID() AS id');
            $this->killFromAnotherSession((int)Database::field('id'));
            Database::transactionRollbackSilent();

            self::assertTrue(
                $stepOutcome instanceof GoneAwayException || $stepOutcome instanceof LostConnectionException,
                is_int($stepOutcome) ? "The rollback step reached a new session {$stepOutcome}" : 'The rollback step did not hear of the loss',
            );
            self::assertSame($returns, Database::returnsAfterLoss(), 'Nothing came back after the loss');

            Database::close();
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            self::assertSame(0, self::requestRows(), 'The writes went with the link');
        } finally {
            self::releaseWhatTheCaseLeft();
        }
    }

    /**
     * A level that loses its connection while it rolls back plays its whole journal before the
     * levels under it fall: a step that closes the connection does not run the parent's steps in
     * the middle of the child's. The parent stands as failed until its own rollback closes it.
     *
     * @throws HilosException When a query or the reconnect fails
     */
    public function testARollingBackLevelPlaysItsWholeJournalBeforeTheLevelsUnderItFall(): void
    {
        $steps = [];
        Database::transactionStartNestable();
        try {
            Database::sql('SELECT 1');
            Database::onRollback(static function () use (&$steps): void {
                $steps[] = 'P';
            });
            Database::transactionStartNestable();
            Database::sql('SELECT 1');
            Database::onRollback(static function () use (&$steps): void {
                $steps[] = 'C1';
            });
            Database::onRollback(static function () use (&$steps): void {
                $steps[] = 'C2';
                Database::close();
            });
            try {
                Database::transactionRollback();
                self::fail('The rollback of the child reports the connection its step closed');
            } catch (DatabaseConnectionException $failure) {
                self::assertStringStartsWith('Not connected', $failure->getMessage());
            }

            self::assertSame(['C2', 'C1', 'P'], $steps, 'The child plays its whole journal before its parent falls');
            try {
                Database::transactionCommit();
                self::fail('The parent fell with the connection, and its commit is refused');
            } catch (TransactionNotOpenException) {
                // The parent stands as failed until the rollback below closes it
            }
            Database::transactionRollback();
            self::assertFalse(Database::hasOpenTransactions(), 'The rollback closed the failed parent');
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        } finally {
            self::releaseWhatTheCaseLeft();
        }
    }

    /**
     * @throws HilosException When a write fails
     */
    public function testAHandlerThatLeavesATransactionOpenIsRolledBackAndReported(): void
    {
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);

        $owed = Database::handlerEnd();

        self::assertCount(1, $owed);
        self::assertInstanceOf(TransactionLeftOpenException::class, $owed[0]);
        self::assertMatchesRegularExpression(
            '/^A transaction was left open on connection 0 at depth 1; it was rolled back and its [1-9]\d* held'
            . ' announcements were dropped$/',
            $owed[0]->getMessage(),
        );
        self::assertSame(0, self::requestRows());
        self::assertSame([], $this->drainDbFrames());
        self::assertSame([], $this->reaction->seen);
        self::assertSame([], Database::handlerEnd(), 'The second call finds nothing left');
    }

    /**
     * The MySQL part opens at the first query: a transaction that sent none lost nothing when its
     * connection closed and commits without SQL, while one that sent a query went with its session.
     *
     * @throws HilosException When the query, the rollback or the reconnect fails
     */
    public function testTheMySqlPartOfATransactionOpensAtItsFirstQuery(): void
    {
        Database::transactionStart();
        Database::close();
        Database::transactionCommit();
        self::assertSame([], Database::handlerEnd(), 'The commit closed a level that never reached the server');

        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::transactionStart();
        Database::sql('SELECT 1');
        Database::close();
        try {
            Database::transactionCommit();
            self::fail('The first query opened the transaction, and it went with the session');
        } catch (TransactionNotOpenException) {
            // The level stands as failed until the rollback below closes it
        }
        Database::transactionRollback();

        self::assertSame([], Database::handlerEnd());
        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** Empty snapshots stay lazy, and an exception closes the snapshot without changing the next transaction. */
    public function testReadSnapshotKeepsTheSessionIsolationAndRestoresTheTransactionScope(): void
    {
        Database::close();
        self::assertSame(42, Database::readSnapshot(DatabaseNames::PRIMARY, static fn (): int => 42));
        self::assertFalse(Database::isConnected());
        Database::connect();

        $this->configureNamedRowConnection();
        Database::sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        try {
            $connection = Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
            $failure = new RuntimeException('The snapshot read failed');
            $undone = false;
            try {
                Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($failure, &$undone): void {
                    self::assertSame(1, (int) Database::sql('SELECT @@in_transaction AS active')->field('active'));
                    Database::onRollback(static function () use (&$undone): void {
                        $undone = true;
                    });
                    throw $failure;
                });
                self::fail('The snapshot should preserve its callback failure');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertTrue($undone);
            self::assertFalse(Database::hasOpenTransactions());
            self::assertSame($connection, Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
            Database::transaction(DatabaseNames::PRIMARY, static function (): void {
                $read = static fn (): int => (int) Database::sql('SELECT COUNT(*) AS total FROM hilos_user')->field('total');
                $before = $read();
                Database::sql('INSERT INTO hilos_user (name) VALUES (?)', ['Committed between reads'], index: self::KILLER_INDEX);
                self::assertSame($before + 1, $read());
            });
        } finally {
            Database::close();
            Database::connect();
        }
    }

    /** The executor owns the actual commit and rollback, and cleanup preserves the read failure. */
    public function testReadSnapshotFinalizesInsideTheExecutor(): void
    {
        $finished = 0;
        $finish = static function (Closure $work) use (&$finished): void {
            self::assertTrue(Database::hasOpenTransactions());
            $work();
            self::assertFalse(Database::hasOpenTransactions());
            ++$finished;
        };
        $read = static fn (): mixed => Database::sql('SELECT @@in_transaction AS active')->field('active');
        self::assertSame(1, (int)Database::readSnapshot(DatabaseNames::PRIMARY, $read, $finish));
        self::assertSame(1, $finished);

        $refusal = new RuntimeException('read interrupted');
        try {
            Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($read, $refusal): void {
                $read();
                throw $refusal;
            }, $finish);
            self::fail('The snapshot callback must preserve its refusal');
        } catch (RuntimeException $failure) {
            self::assertSame($refusal, $failure);
        }
        self::assertSame(2, $finished);
    }

    /** A refused finalizer cannot leak the snapshot or replace the read failure. */
    public function testReadSnapshotClosesWhenTheExecutorRefusesRollback(): void
    {
        $refusal = new RuntimeException('read interrupted');
        try {
            Database::readSnapshot(
                DatabaseNames::PRIMARY,
                static function () use ($refusal): void {
                    Database::sql('SELECT 1');
                    throw $refusal;
                },
                static function (Closure $work): void {
                    self::assertTrue(Database::hasOpenTransactions());
                    throw new RuntimeException('executor stopped');
                },
            );
            self::fail('The snapshot callback must preserve its refusal');
        } catch (RuntimeException $failure) {
            self::assertSame($refusal, $failure);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(0, (int)Database::sql('SELECT @@in_transaction AS active')->field('active'));
    }

    /** Failure to open a snapshot leaves no application level and allows the next query to get a live session. */
    public function testReadSnapshotCanRecoverAfterItsOpeningStatementFails(): void
    {
        $connection = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $this->killFromAnotherSession($connection);

        try {
            Database::readSnapshot(DatabaseNames::PRIMARY, static fn () => Database::sql('SELECT 1'));
            self::fail('A dead session must refuse the snapshot start');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString(DatabaseSql::NEXT_TRANSACTION_REPEATABLE_READ, $failure->getMessage());
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNotSame($connection, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        self::assertSame([], Database::handlerEnd());
    }

    /**
     * A rollback puts the row cache back with the rows: the edited object holds its saved value
     * and stays tied to its row, the deleted one is back under its key as the same instance, and
     * the inserted one is gone from the collection.
     *
     * @throws HilosException When a write or the transaction fails
     */
    public function testARollbackPutsTheRowCacheBackWithTheRows(): void
    {
        $edited = (int)$this->request(self::FIRST_USER_ID);
        $deleted = (int)$this->request(self::SECOND_USER_ID);
        $objects = $this->deletionObjects();
        $editedObject = $objects[$edited];
        $deletedObject = $objects[$deleted];
        self::assertNotNull($editedObject);
        self::assertNotNull($deletedObject);

        Database::transactionStart();
        $editedObject->effectiveAt = self::LATER_EFFECTIVE_AT;
        $editedObject->sync();
        $deletedObject->delete();
        unset($objects[$deleted]);
        $inserted = (int)$this->request(self::THIRD_USER_ID);
        Database::transactionRollback();

        self::assertSame(self::EFFECTIVE_AT, $editedObject->effectiveAt);
        self::assertTrue($editedObject->isRelated(), 'Still tied to its row: the next save is an update');
        self::assertSame($deletedObject, $objects[$deleted]);
        self::assertTrue($deletedObject->isRelated());
        self::assertFalse(isset($objects[$inserted]));
        self::assertSame(2, self::requestRows());

        $editedObject->effectiveAt = self::LATER_EFFECTIVE_AT;
        $editedObject->sync();
        self::assertSame(2, self::requestRows(), 'The save after the rollback updated the row, not inserted one');
    }

    /**
     * A row read inside a transaction may carry what the transaction wrote past the doors, so a
     * rollback forgets it, and the next read comes from the table.
     *
     * @throws HilosException When a write, a read or the transaction fails
     */
    public function testARowReadInsideARolledBackTransactionIsForgotten(): void
    {
        $id = (int)$this->request(self::FIRST_USER_ID);
        $objects = $this->deletionObjects();
        $objects->clearInMemory();

        Database::transactionStart();
        Database::sqlRun('UPDATE `hilos_account_deletion` SET `effective_at` = ? WHERE `id` = ?', [self::LATER_EFFECTIVE_AT, $id]);
        self::assertSame(self::LATER_EFFECTIVE_AT, $objects[$id]?->effectiveAt, 'Read inside, the row carries the raw write');
        Database::transactionRollback();

        self::assertFalse(isset($objects[$id]), 'The row read inside is forgotten');
        self::assertSame(self::EFFECTIVE_AT, $objects[$id]?->effectiveAt);
    }

    /**
     * A closed connection takes the memory back at the moment it takes the rows, before the
     * caller's rollback: the code running between the loss and its catch reads what the table holds.
     *
     * @throws HilosException When a write, the rollback or the reconnect fails
     */
    public function testAClosedConnectionPutsTheMemoryBackAtOnce(): void
    {
        $id = (int)$this->request(self::FIRST_USER_ID);
        $object = $this->deletionObjects()[$id];
        self::assertNotNull($object);

        Database::transactionStart();
        $object->effectiveAt = self::LATER_EFFECTIVE_AT;
        $object->sync();
        Database::close();

        self::assertSame(self::EFFECTIVE_AT, $object->effectiveAt);

        Database::transactionRollback();
        self::assertSame([], Database::handlerEnd());
        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /**
     * @throws HilosException When a write fails
     */
    public function testAnAnnouncementMadeOutsideATransactionIsMadeAtOnce(): void
    {
        $made = false;
        Database::afterCommit(static function () use (&$made): void {
            $made = true;
        });
        self::assertTrue($made);

        $id = $this->request(self::FIRST_USER_ID);

        self::assertSame([$id], $this->drainDbFrames());
        self::assertSame([$id], $this->reaction->seen);
        self::assertSame([$id], $this->mirror->seen);
    }

    /**
     * A runtime fact made under a transaction waits for the commit like a row's: one transaction
     * covers the database and the runtime (HIL-1165). The mirror hears it at the write; a rollback
     * drops it unheard by the reaction.
     *
     * @throws HilosException When the transaction fails
     */
    public function testARuntimeFactInsideATransactionReachesTheReactionAtTheCommit(): void
    {
        Database::transactionStart();
        SourceChangeBus::publish(SourceChange::rtCreated(self::UNMOUNTED_RT_COLLECTION, 'a', []));

        self::assertSame([], $this->reaction->seen);
        self::assertSame(['a'], $this->mirror->seen, 'The mirror is told at the write');

        Database::transactionCommit();

        self::assertSame(['a'], $this->reaction->seen);

        Database::transactionStart();
        SourceChangeBus::publish(SourceChange::rtCreated(self::UNMOUNTED_RT_COLLECTION, 'b', []));
        Database::transactionRollback();

        self::assertSame(['a'], $this->reaction->seen, 'A rolled-back runtime fact is never heard by a reaction');
    }

    /**
     * The provenance a reaction is handed is the one the write had, not the one in force when
     * the commit releases it.
     *
     * @throws HilosException When the transaction fails
     */
    public function testAReactionHearsTheProvenanceTheWriteHad(): void
    {
        Database::transactionStart();
        SourceChangeBus::whileApplyingRemote(static function (): void {
            SourceChangeBus::publish(SourceChange::dbCreated(self::UNMOUNTED_DB_COLLECTION, 'a', []));
        });
        self::assertSame([], $this->reaction->seen);

        Database::transactionCommit();

        self::assertSame(['a'], $this->reaction->seen);
        self::assertSame([SourceChangeProvenance::AppliedRemote], $this->reaction->provenances);
    }

    /**
     * A reaction that fails when the commit releases it does not fail the commit: the commit
     * returns, every other held announcement is made, and the failure - wrapped in the commit's
     * AnnouncementFailedException even though it is a Hilos exception - waits for the end of the
     * handler, which hands it over once.
     *
     * @throws HilosException When a write or the commit fails
     */
    public function testAFailingReactionAtTheCommitIsHeldForTheEndOfTheHandler(): void
    {
        SourceChangeBus::subscribe(new TransactionTestFailingReaction(new RuntimeException('the reaction could not be served')));
        Database::transactionStart();
        $id = $this->request(self::FIRST_USER_ID);

        Database::transactionCommit();

        self::assertSame(1, self::requestRows(), 'The commit stood');
        self::assertSame([$id], $this->drainDbFrames(), 'The other announcements were still made');
        self::assertSame([$id], $this->reaction->seen);

        $owed = Database::handlerEnd();
        self::assertCount(1, $owed, 'One card for the one commit');
        self::assertInstanceOf(AnnouncementFailedException::class, $owed[0]);
        $wrapped = $owed[0]->getPrevious();
        self::assertInstanceOf(SourceChangeSubscriberException::class, $wrapped, 'A Hilos exception is wrapped all the same');
        self::assertSame('the reaction could not be served', $wrapped->getPrevious()?->getMessage());
        self::assertStringContainsString('stood', $owed[0]->getMessage());
        self::assertStringContainsString('1 of its', $owed[0]->getMessage());
        self::assertSame([], Database::handlerEnd(), 'The failure is handed over once');
    }

    /**
     * Outside a handler there is nobody to hold the failure for: it reaches the caller of the
     * commit at once, wrapped the same way, while the commit stands - and the caller's rollback
     * then has nothing to roll back.
     *
     * @throws HilosException When a write or the rollback fails
     */
    public function testOutsideAHandlerAFailedAnnouncementReachesTheCallerOfTheCommitAtOnce(): void
    {
        // The base opened a handler for the case; this one runs without.
        Database::handlerEnd();
        SourceChangeBus::subscribe(new TransactionTestFailingReaction(new RuntimeException('the reaction could not be served')));
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);

        try {
            Database::transactionCommit();
            self::fail('Outside a handler the failure reaches the caller of the commit');
        } catch (AnnouncementFailedException $card) {
            self::assertInstanceOf(SourceChangeSubscriberException::class, $card->getPrevious());
        }
        self::assertSame(1, self::requestRows(), 'The commit stood');

        Database::transactionRollback();

        self::assertSame(1, self::requestRows(), 'There was nothing left to roll back');
        self::assertSame([], Database::handlerEnd(), 'Nothing was held');
    }

    /**
     * Two commits of one handler, each with a failed announcement: one card per commit, handed
     * over in the order of the commits.
     *
     * @throws HilosException When a write or a commit fails
     */
    public function testEachCommitWithAFailedAnnouncementIsOneCardInTheOrderOfTheCommits(): void
    {
        SourceChangeBus::subscribe(new TransactionTestFailingReaction(new RuntimeException('the reaction could not be served')));
        Database::transactionStart();
        $first = $this->request(self::FIRST_USER_ID);
        Database::transactionCommit();
        Database::transactionStart();
        $second = $this->request(self::SECOND_USER_ID);
        Database::transactionCommit();

        self::assertSame(2, self::requestRows(), 'Both commits stood');
        $owed = Database::handlerEnd();
        self::assertCount(2, $owed);
        self::assertContainsOnlyInstancesOf(AnnouncementFailedException::class, $owed);
        self::assertStringContainsString("[{$first}]", $owed[0]->getMessage());
        self::assertStringContainsString("[{$second}]", $owed[1]->getMessage());
    }

    /**
     * Two announcements of one commit fail: one card names both, keeps the first in previous, and
     * nothing reaches the journal before the handler ends.
     *
     * @throws HilosException When a write or the commit fails
     */
    public function testTwoFailedAnnouncementsOfOneCommitAreOneCardAndNothingIsLoggedAtTheFailure(): void
    {
        $logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-transaction-announcement');
        Logger::setLogFile($logFile);
        try {
            SourceChangeBus::subscribe(new TransactionTestFailingReaction(new RuntimeException('the reaction could not be served')));
            Database::transactionStart();
            $first = $this->request(self::FIRST_USER_ID);
            $second = $this->request(self::SECOND_USER_ID);
            Database::transactionCommit();

            self::assertStringNotContainsString(
                'the reaction could not be served',
                (string)file_get_contents($logFile),
                'Nothing is logged at the moment of the failure',
            );
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }

        $owed = Database::handlerEnd();
        self::assertCount(1, $owed, 'One card for the one commit');
        self::assertInstanceOf(AnnouncementFailedException::class, $owed[0]);
        self::assertStringContainsString("[{$first}]", (string)$owed[0]->getPrevious()?->getMessage(), 'The first failure is previous');
        self::assertStringContainsString("[{$first}]", $owed[0]->getMessage());
        self::assertStringContainsString("[{$second}]", $owed[0]->getMessage());
        self::assertStringContainsString('2 of its', $owed[0]->getMessage());
    }

    /**
     * A handler that commits with a failed announcement and then leaves a transaction open owes
     * both: the commit's card first, the transaction left open after it.
     *
     * @throws HilosException When a write or the commit fails
     */
    public function testTheCardsOfTheCommitsComeBeforeTheTransactionLeftOpen(): void
    {
        SourceChangeBus::subscribe(new TransactionTestFailingReaction(new RuntimeException('the reaction could not be served')));
        Database::transactionStart();
        $this->request(self::FIRST_USER_ID);
        Database::transactionCommit();
        Database::transactionStart();
        $this->request(self::SECOND_USER_ID);

        $owed = Database::handlerEnd();

        self::assertCount(2, $owed);
        self::assertInstanceOf(AnnouncementFailedException::class, $owed[0]);
        self::assertInstanceOf(TransactionLeftOpenException::class, $owed[1]);
        self::assertSame(1, self::requestRows(), 'The commit stood, the transaction left open went back');
    }

    /** A foreign query cannot redirect an indexed result collection, its counters or its remaining result sets. */
    public function testExplicitSqlResultsCountersAndMultiQueryStayOnTheirConnection(): void
    {
        $this->configureNamedRowConnection();
        Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('primary')", null, false);
        $primaryId = Database::lastInsertId();
        $secondaryWrite = Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('second'), ('third')", [], false, 2);
        $secondaryId = Database::lastInsertId(2);
        self::assertGreaterThan($primaryId, $secondaryId);
        self::assertSame($primaryId, Database::lastInsertId());
        self::assertSame(1, Database::affectedRows());
        self::assertSame(2, Database::affectedRows(2));
        self::assertSame(2, $secondaryWrite->affectedRows());
        self::assertSame(0, Database::getCurrentIndex());

        $secondary = Database::sql('SELECT ? AS value; SELECT ? AS value', ['secondary-first', 'secondary-next'], true, 2);
        $primary = Database::sql('SELECT ? AS value', ['primary']);
        self::assertSame([['value' => 'primary']], $primary->rows());
        self::assertSame([['value' => 'secondary-first']], $secondary->rows());
        self::assertSame([['value' => 'secondary-next']], $secondary->getResultSet(1)?->rows());
        self::assertSame(2, $secondary->collectAll()->count());
        self::assertSame('primary', Database::getCachedResultSet(0)?->first()['value']);
        self::assertNull(Database::getCachedResultSet(2));
        self::assertSame(0, Database::getCurrentIndex());
    }

    /** The timeout probe, query result and timeout restoration use the explicit session on both exit paths. */
    public function testExplicitSqlRunTimeoutAndCachedResultAreIsolatedOnSuccessAndFailure(): void
    {
        $this->configureNamedRowConnection();
        Database::sql('SET SESSION max_statement_time = 11', index: 0);
        Database::sql('SET SESSION max_statement_time = 22', index: 2);
        $primary = Database::sql("SELECT 'ambient' AS value");
        Database::sqlRun('SELECT @@max_statement_time AS timeout', [], 3, false, 2);
        self::assertSame(3000.0, (float) Database::getCachedResultSet(2)?->first()['timeout']);
        self::assertSame([['value' => 'ambient']], $primary->rows());
        self::assertSame('ambient', Database::getCachedResultSet(0)?->first()['value']);
        self::assertSame(22.0, (float) Database::sql('SELECT @@max_statement_time AS timeout', index: 2)->field('timeout'));
        self::assertSame(11.0, (float) Database::sql('SELECT @@max_statement_time AS timeout')->field('timeout'));
        try {
            Database::sqlRun('SELECT * FROM `absent_named_transaction_table`', timeout: 5, index: 2);
            self::fail('An invalid query must fail on its explicit connection');
        } catch (DatabaseRuntimeException) {
            self::assertSame(22.0, (float) Database::sql('SELECT @@max_statement_time AS timeout', index: 2)->field('timeout'));
            self::assertSame(11.0, (float) Database::sql('SELECT @@max_statement_time AS timeout')->field('timeout'));
        }
        self::assertSame(0, Database::getCurrentIndex());
    }

    /** A lost indexed session reconnects without replacing or selecting the ambient connection. */
    public function testExplicitSqlReconnectDoesNotChangeTheAmbientConnection(): void
    {
        $this->configureNamedRowConnection();
        $primary = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $secondary = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
        Database::sql('KILL ?', [$secondary], index: 0);
        $replacement = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
        self::assertNotSame($secondary, $replacement);
        self::assertSame($primary, (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        self::assertSame(0, Database::getCurrentIndex());
    }

    /** Raw SQL keeps its legacy default while explicitly indexed SQL participates in the named transaction. */
    public function testNamedTransactionCommitsTheSelectedRowConnectionAndLeavesRawSqlOnAmbient(): void
    {
        $this->configureNamedRowConnection();
        $primary = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $secondary = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
        $made = [];
        $value = Database::transaction('archive', static function () use ($primary, $secondary, &$made): int {
            self::assertSame(0, Database::getCurrentIndex());
            $ambient = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
            self::assertSame($primary, (int) $ambient['id']);
            self::assertSame(0, (int) $ambient['active']);
            $scoped = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active', index: 2)->row();
            self::assertSame($secondary, (int) $scoped['id']);
            self::assertSame(1, (int) $scoped['active']);
            Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('committed archive')", index: 2);
            $id = Database::lastInsertId(2);
            Database::afterCommit(static function () use (&$made): void { $made[] = 'archive'; });
            self::assertSame([], $made);

            return $id;
        });
        self::assertGreaterThan(0, $value);
        self::assertSame(['archive'], $made);
        self::assertSame('committed archive', Database::sql('SELECT `name` FROM `hilos_user` WHERE `id` = ?', [$value])->field('name'));
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** A named rollback undoes its SQL and memory while an ambient autocommit write stands. */
    public function testNamedCallbackFailureRollsBackOnlyTheSelectedConnectionAndItsMemory(): void
    {
        $this->configureNamedRowConnection();
        $failure = new RuntimeException('named callback failed');
        $undone = false;
        $made = [];
        try {
            Database::transaction('archive', static function () use ($failure, &$undone, &$made): void {
                Database::sqlRun("INSERT INTO `hilos_user` (`name`) VALUES ('legacy ambient')");
                Database::sqlRun("INSERT INTO `hilos_user` (`name`) VALUES ('rolled back archive')", index: 2);
                Database::onRollback(static function () use (&$undone): void { $undone = true; });
                Database::afterCommit(static function () use (&$made): void { $made[] = 'archive'; });
                Database::afterCommit(static function () use (&$made): void { $made[] = 'primary'; }, 0);
                throw $failure;
            });
            self::fail('The callback must fail');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertTrue($undone);
        self::assertSame(['primary'], $made);
        self::assertSame([['name' => 'legacy ambient']], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
        Database::transactionStart();
        self::assertSame(1, (int) Database::sql('SELECT @@in_transaction AS active')->field('active'));
        Database::transactionRollback();
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** A killed session fails COMMIT, restores its memory and cannot leave a transaction default behind. */
    public function testNamedCommitFailurePreservesItsSqlFailureAndRestoresTheScope(): void
    {
        $this->configureNamedRowConnection();
        $arena = new RtRowArena();
        $store = new RtVersionStore($arena);
        $made = [];
        $undone = false;
        try {
            Database::transaction('archive', function () use ($store, &$made, &$undone): void {
                Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('lost archive')", index: 2);
                $session = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
                Database::onRollback(static function () use (&$undone): void { $undone = true; });
                Database::afterCommit(static function () use (&$made): void { $made[] = 'must not leave'; });
                $this->stageVersion($store, TableMutationType::Create, 'commit refused');
                Database::sql('KILL ?', [$session], index: 0);
            });
            self::fail('A commit on a killed session must fail');
        } catch (DatabaseRuntimeException $failure) {
            self::assertStringContainsString('Query: COMMIT', $failure->getMessage());
        }
        self::assertTrue($undone);
        self::assertSame([], $made);
        self::assertSame(0, $store->cut()->revision());
        self::assertNull($this->versionText($store));
        self::assertSame([], Database::handlerEnd());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
        Database::transactionStart();
        Database::afterCommit(static function () use (&$made): void { $made[] = 'primary'; });
        self::assertSame([], $made);
        Database::transactionCommit();
        self::assertSame(['primary'], $made);
        $this->stageVersion($store, TableMutationType::Create, 'fresh after failed SQL commit');
        self::assertSame(1, $store->cut()->revision());
        unset($store, $failure);
        $this->retireVersions($arena);
    }

    /** A failed driver rollback must not replace the callback's original refusal. */
    public function testNamedRollbackFailurePreservesTheOriginalCallbackError(): void
    {
        $this->configureNamedRowConnection();
        $operation = new LogicException('named operation refused');
        $logFile = (string) tempnam(sys_get_temp_dir(), 'hilos-named-rollback');
        Logger::setLogFile($logFile);
        try {
            try {
                Database::transaction('archive', static function () use ($operation): void {
                    Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('lost archive')", index: 2);
                    $session = (int) Database::sql('SELECT CONNECTION_ID() AS id', index: 2)->field('id');
                    Database::sql('KILL ?', [$session], index: 0);
                    throw $operation;
                });
                self::fail('The original callback failure must be raised');
            } catch (LogicException $failure) {
                self::assertSame($operation, $failure);
                self::assertStringContainsString('A silent transaction rollback failed: ', (string) file_get_contents($logFile));
                self::assertStringContainsString('Query: ROLLBACK', (string) file_get_contents($logFile));
            }
        } finally {
            Logger::resetLogFile();
            unlink($logFile);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([], Database::handlerEnd());
        self::assertSame([], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
    }

    /** A failure after COMMIT cannot take back its row or retain its transaction scope. */
    public function testNamedAnnouncementFailureLeavesTheCommittedRowAndRestoresTheDefault(): void
    {
        $this->configureNamedRowConnection();
        self::assertSame([], Database::handlerEnd());
        try {
            Database::transaction('archive', static function (): void {
                Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('committed archive')", index: 2);
                Database::afterCommit(static fn (): never => throw new RuntimeException('named announcement failed'));
            });
            self::fail('Outside a handler the announcement must fail at commit');
        } catch (AnnouncementFailedException $failure) {
            self::assertSame('named announcement failed', $failure->getPrevious()?->getMessage());
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([['name' => 'committed archive']], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
        Database::transactionStart();
        Database::transactionCommit();
        self::assertSame([], Database::handlerEnd());
    }

    /** The caller closes only a failed child before rolling its parent back on the same explicit connection. */
    public function testExplicitNestedCleanupKeepsItsParentOnTheSelectedConnection(): void
    {
        $this->configureNamedRowConnection();
        Database::transactionStartNestable(2);
        Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('parent')", index: 2);
        Database::transactionStartNestable(2);
        Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('child')", index: 2);
        // Losing the savepoint makes RELEASE fail without destroying the parent transaction.
        Database::sql('RELEASE SAVEPOINT hilos_tx_2', index: 2);
        try {
            Database::transactionCommit(2);
            self::fail('The missing child savepoint must refuse its commit');
        } catch (DatabaseRuntimeException) {
            Database::transactionRollbackSilent(2);
        }
        Database::assertCanWrite(2);
        self::assertSame(0, Database::getCurrentIndex());
        Database::transactionRollback(2);
        self::assertSame([], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** A handler boundary cleans every connection even when called inside an indexed transaction scope. */
    public function testHandlerEndStillCleansEveryConnectionInsideANamedCallback(): void
    {
        $this->configureNamedRowConnection();
        try {
            Database::transaction('archive', static function (): void {
                Database::transactionStart(0);
                Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('primary rollback')", index: 0);
                Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('archive rollback')", index: 2);
                $owed = Database::handlerEnd();
                self::assertCount(1, $owed);
                self::assertInstanceOf(TransactionLeftOpenException::class, $owed[0]);
                self::assertStringContainsString('connection 0', $owed[0]->getMessage());
                self::assertStringContainsString('connection 2', $owed[0]->getMessage());
            });
            self::fail('The named level was closed by the handler boundary');
        } catch (TransactionNotOpenException) {
            self::assertFalse(Database::hasOpenTransactions());
        }
        self::assertSame([], Database::sql('SELECT `name` FROM `hilos_user`')->rows());
        self::assertSame(0, Database::getCurrentIndex());
    }

    /** A selected secondary remains the raw SQL and legacy transaction default around a named primary scope. */
    public function testNonPrimaryAmbientConnectionRemainsSelectedAroundANamedPrimaryScope(): void
    {
        $this->configureNamedRowConnection();
        $primary = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        Database::useConnection(2);
        $secondary = (int) Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        self::assertNotSame($primary, $secondary);
        try {
            Database::transaction('primary', static function () use ($primary, $secondary): void {
                $ambient = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active')->row();
                self::assertSame($secondary, (int) $ambient['id']);
                self::assertSame(0, (int) $ambient['active']);
                $named = Database::sql('SELECT CONNECTION_ID() AS id, @@in_transaction AS active', index: 0)->row();
                self::assertSame($primary, (int) $named['id']);
                self::assertSame(1, (int) $named['active']);
            });
            self::assertSame(2, Database::getCurrentIndex());
            Database::transactionStart();
            self::assertSame(1, (int) Database::sql('SELECT @@in_transaction AS active')->field('active'));
            self::assertSame(0, (int) Database::sql('SELECT @@in_transaction AS active', index: 0)->field('active'));
            Database::transactionRollback();
            self::assertFalse(Database::hasOpenTransactions());
        } finally {
            Database::useConnection(0);
        }
    }

    /**
     * @param RtVersionStore $store Isolated selector with real transaction hooks
     * @param TableMutationType $type Example write
     * @param string $text Prepared example value
     */
    private function stageVersion(RtVersionStore $store, TableMutationType $type, string $text): void
    {
        $id = RtRowValues::fromNative('version-row', $store->arena);
        $values = RtRowValues::fromNative(['mark' => $text], $store->arena);
        $identity = RtWorkDriver::runSynchronously(RtPreparedIdentity::prepare($id));
        $row = RtWorkDriver::runSynchronously(RtPreparedRow::prepare($identity, $values, $values, 1));
        $batch = $store->begin();
        RtWorkDriver::runSynchronously($batch->change($type, $row));
        $store->apply($batch);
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
     * @param RtRowArena $arena Owner after all holders close
     */
    private function retireVersions(RtRowArena $arena): void
    {
        while ($arena->retention()->pendingReleases > 0) {
            $arena->advanceRetirement(new RtWorkBudget(7, 11));
        }
        self::assertSame(0, $arena->retention()->physicalBytes);
        self::assertSame(0, $arena->retention()->bytes(RtRowRole::Retired));
    }

    /** A real second session on the existing framework database; no remote service or SQL double. */
    private function configureNamedRowConnection(): void
    {
        $primary = Database::getConnectionConfig(0);
        Database::configure(
            index: 2,
            host: $primary->host,
            user: $primary->user,
            password: $primary->password,
            database: $primary->database,
            port: $primary->port,
            charset: $primary->charset,
            socket: $primary->socket,
        );
        Database::registerDatabase('archive', 2);
        Database::connect(2);
    }

    /**
     * Writes one deletion request the way the framework does, through the collection's actions.
     *
     * @param int $userId Person the request is opened for
     * @return string Id of the written row, as the frames and the facts carry it
     * @throws HilosException When the write fails
     */
    private function request(int $userId): string
    {
        return (string)Hilos::$db->accountDeletions->actions->request($userId, self::EFFECTIVE_AT)->id;
    }

    /**
     * @return AccountDeletions The object collection of the deletion requests, the row cache these cases check
     * @throws HilosException When the framework context does not mount it
     */
    private function deletionObjects(): AccountDeletions
    {
        $objects = Hilos::$db?->getObjectCollection(HilosDbContext::accountDeletions);

        return $objects instanceof AccountDeletions
            ? $objects
            : throw new ObjectCollectionNotFoundException('The deletion requests are not mounted');
    }

    /**
     * Drains the queue and names the rows the DB-sync frames in it announced.
     *
     * @return list<string> Row id of each DB-sourced frame, in queue order
     */
    private function drainDbFrames(): array
    {
        $ids = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalSource->getSource() !== SignalSource::DB) {
                continue;
            }
            self::assertSame(SignalConstants::DB_SYNC_CREATED, $signal->signalType->getType());
            self::assertInstanceOf(DbSyncSignalDataInterface::class, $signal->data);
            self::assertSame(HilosDbContext::accountDeletions, $signal->data->collectionKey);
            $ids[] = $signal->data->idString;
        }

        return $ids;
    }

    /**
     * @return int Deletion requests the database holds, read past the collection and its cache
     * @throws DatabaseException When the count fails
     */
    private static function requestRows(): int
    {
        Database::sql('SELECT COUNT(*) AS total FROM `hilos_account_deletion`');

        return (int)Database::row()['total'];
    }

    /**
     * Kills one server session from a second connection, the way a network failure would end it.
     *
     * @param int $connectionId Server-side id of the session to kill
     * @throws HilosException When the second connection or the kill fails
     */
    private function killFromAnotherSession(int $connectionId): void
    {
        Database::configure(
            index: self::KILLER_INDEX,
            host: Hilos::$env[EnvConstants::DB_HOST]->string(),
            user: Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            password: Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            database: Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            port: Hilos::$env[EnvConstants::DB_PORT]->int(),
            charset: DatabaseConnectionDefaults::CHARSET,
        );
        Database::connect(self::KILLER_INDEX);
        Database::useConnection(self::KILLER_INDEX);
        try {
            Database::sqlRun('KILL ?', [$connectionId]);
        } finally {
            Database::close(self::KILLER_INDEX);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
    }

    /**
     * Rolls back every level a case left on a stack and opens a fresh session on the primary index.
     *
     * A case whose rollback step misbehaves, or whose session was closed or killed, can end with a
     * level a step opened, a failed level, or no live session; none of it may reach the next case,
     * and the stub tables are dropped over this session.
     *
     * @throws HilosException When the reconnect fails
     */
    private static function releaseWhatTheCaseLeft(): void
    {
        Database::handlerEnd();
        Database::close();
        Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
    }
}

/**
 * Reaction of this process to a changed row: records the id and the provenance it was handed.
 */
final class TransactionTestReaction implements SourceChangeSubscriberInterface
{
    /** @var list<string> Ids of the changes heard, in order */
    public array $seen = [];

    /** @var list<SourceChangeProvenance> Provenance each change was heard with, in order */
    public array $provenances = [];

    /**
     * @param SourceChange $change Announced change whose id is recorded
     * @param SourceChangeProvenance $provenance Provenance to record
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->seen[] = $change->sourceId;
        $this->provenances[] = $provenance;
    }
}

/**
 * Mirror of this process's memory: records the id of every change, at the moment it is told.
 */
final class TransactionTestMirror implements SourceMirrorSubscriberInterface
{
    /** @var list<string> Ids of the changes heard, in order */
    public array $seen = [];

    /**
     * @param SourceChange $change Announced change whose id is recorded
     * @param SourceChangeProvenance $provenance Announced provenance, not read here
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->seen[] = $change->sourceId;
    }
}

/**
 * Reaction that raises the failure it was built with on every change.
 */
final class TransactionTestFailingReaction implements SourceChangeSubscriberInterface
{
    /**
     * @param Throwable $failure Failure raised on every announcement
     */
    public function __construct(private readonly Throwable $failure)
    {
    }

    /**
     * @param SourceChange $change Announced change, not read here
     * @param SourceChangeProvenance $provenance Announced provenance, not read here
     * @throws Throwable The failure this reaction stands for
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        throw $this->failure;
    }
}
