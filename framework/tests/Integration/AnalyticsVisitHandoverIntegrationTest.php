<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublicationReader;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStart;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Actions\Collection\AnalyticsVisitHeadsActions;
use Hilos\Database\Actions\Item\AnalyticsVisitHeadActions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Hilos;
use Hilos\Log\AgentLogStream;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use stdClass;

/** Two real connections share the primary schema. The insert and publication boundaries are shorter than a stand tick. */
final class AnalyticsVisitHandoverIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string LOSS = "INSERT INTO hilos_analytics_loss (node_id, reason, event_count, from_ts, to_ts) VALUES ('west', 'restore', 1, 0, 5)";

    /**
     * The peer commits after the ordinary read and before the first insert.
     * Term 10 and dispatch 2 would succeed if the losing claim switched to the winner.
     *
     * @param int $term Issuing term before or after the winning insert's term
     */
    #[TestWith([8])]
    #[TestWith([10])]
    public function testTheLosingInsertCannotTransferTheWinningHead(int $term): void
    {
        Hilos::$db->analyticsVisitHeads->setActionsClass(VisitObservedInsertActions::class);
        $actions = Hilos::$db->analyticsVisitHeads->actions;
        self::assertInstanceOf(VisitObservedInsertActions::class, $actions);
        $actions->beforeInsert = static function (): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_head', index: self::PEER)->rows());
                Database::sql(
                    "INSERT INTO hilos_analytics_visit_head
                     (id, leader_node_id, placement_term, placement_sequence, master_start, start_sequence, owner_epoch, owner_key,
                      attempt, rule_version, gap_ms, phase, build_generation, next_visit_no)
                     VALUES (1, 'west', 9, 4, ?, 1, 1, REPEAT('ab', 16), 1, 1, 60000, 'waiting', 0, 1)",
                    [self::MASTER],
                    index: self::PEER,
                );
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };
        $start = new AnalyticsVisitStart(new PlacementId('east', $term, 1), 2, self::MASTER);
        $claim = $start->prepareClaim();
        self::assertNull($claim->previousKey);
        self::assertNull($claim->previousEpoch);
        $admission = new VisitAdmissionFixture($claim->claimId);
        $loss = $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertInstanceOf(DuplicateEntryException::class, $loss->getPrevious());
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame(['west', 9, 4, self::MASTER, 1, 1, str_repeat('ab', 16)], [
            $head->leaderNodeId, $head->placementTerm, $head->placementSequence, $head->masterStart,
            $head->startSequence, $head->ownerEpoch, $head->ownerKey,
        ]);
        self::assertSame(1, $actions->inserts);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame(1, (int)Database::sql('SELECT id FROM hilos_analytics_visit_head FOR UPDATE NOWAIT', index: self::PEER)->field('id'));
    }

    /** A deadlock reported by the write rolls back the insert and spends the admission. */
    public function testDeadlockEndsTheAttemptWithoutASecondInsert(): void
    {
        Hilos::$db->analyticsVisitHeads->setActionsClass(VisitObservedInsertActions::class);
        $actions = Hilos::$db->analyticsVisitHeads->actions;
        self::assertInstanceOf(VisitObservedInsertActions::class, $actions);
        $actions->afterInsert = static function (): void {
            throw new DeadlockDetectedException('Visit insert rolled back');
        };
        $start = new AnalyticsVisitStart(new PlacementId('west', 7, 5), 1, self::MASTER);
        $admission = new VisitAdmissionFixture($start->prepareClaim()->claimId);
        $loss = $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertInstanceOf(DeadlockDetectedException::class, $loss->getPrevious());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_head', index: self::PEER)->rows());
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertSame(1, $actions->inserts);
    }

    /**
     * The fixture commits the real insert, then reports a missing reply. A peer can move the head before readback.
     *
     * @param string $change State seen after the commit
     * @param bool $withRestore Whether the installation accepts its first restore
     */
    #[TestWith(['unchanged'])]
    #[TestWith(['key'])]
    #[TestWith(['epoch'])]
    #[TestWith(['removed'])]
    #[TestWith(['unchanged', true])]
    #[TestWith(['restoreAttempt', true])]
    #[TestWith(['restoreFreeze', true])]
    public function testLostCommitReplyChecksBothWrittenCoordinates(string $change, bool $withRestore = false): void
    {
        Hilos::$db->analyticsVisitHeads->setActionsClass(VisitObservedInsertActions::class);
        $actions = Hilos::$db->analyticsVisitHeads->actions;
        self::assertInstanceOf(VisitObservedInsertActions::class, $actions);
        $round = $withRestore ? new VisitRestore(str_repeat('b', 32), 'West:07') : null;
        $actions->afterInsert = static function () use ($change, $round): void {
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_head', index: self::PEER)->rows());
            Database::transactionCommit();
            self::assertFalse(Database::hasOpenTransactions());
            $written = Database::sql('SELECT * FROM hilos_analytics_visit_head', index: self::PEER)->rows()[0];
            self::assertSame(1, (int)$written['owner_epoch']);
            self::assertSame($round?->freezeAttemptId, $written['restore_attempt_id']);
            self::assertSame($round?->freezeId, $written['restore_freeze_id']);
            if ($change !== 'unchanged') {
                self::changePredecessor($change);
            }
            throw new LostConnectionException('Visit commit reply lost')->setQuery(DatabaseSql::COMMIT);
        };
        $start = new AnalyticsVisitStart(new PlacementId('west', 7, 5), 1, self::MASTER, $round);
        $claim = $start->prepareClaim();
        $check = $round === null ? null : new AnalyticsVisitsRestoreCheckedSignalData($claim->claimId, $round, VisitRestoreResult::Untouched);
        $admission = new VisitAdmissionFixture($claim->claimId, restoreCheck: $check);
        try {
            $owner = AnalyticsVisitAuthority::acquire($start, $admission);
            self::assertSame('unchanged', $change);
            self::assertSame(1, $owner->ownerEpoch);
            self::assertSame($owner->ownerKey, Database::sql(
                'SELECT owner_key FROM hilos_analytics_visit_head', index: self::PEER,
            )->field('owner_key'));
            self::assertSame($owner->ownerKey, Database::transaction(DatabaseNames::PRIMARY, static fn () => $owner->lockForBuild(1, 0)->ownerKey));
        } catch (LostConnectionException $failure) {
            self::assertNotSame('unchanged', $change);
            self::assertSame(DatabaseSql::COMMIT, $failure->getQuery());
        }
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertSame(1, $actions->inserts);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /**
     * A failure after the ORM update leaves the original writer in place and the failed binding spent.
     *
     * @param bool $withRestore Whether the update would also accept a new round
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testInterruptedTransferRollsBackBeforeAnotherStart(bool $withRestore): void
    {
        $first = self::install(new AnalyticsVisitStart(new PlacementId('west', 3, 5), 1, self::MASTER));
        $round = $withRestore ? new VisitRestore(str_repeat('b', 32), 'West:07') : null;
        $replacement = new AnalyticsVisitStart(new PlacementId('west', 3, 6), 2, self::MASTER, $round);
        $claim = $replacement->prepareClaim();
        $check = $round === null ? null : new AnalyticsVisitsRestoreCheckedSignalData($claim->claimId, $round, VisitRestoreResult::Restored);
        $admission = new VisitAdmissionFixture($claim->claimId, restoreCheck: $check);
        Hilos::$db->analyticsVisitHeads->setItemActionsClass(VisitInterruptedTransferActions::class);
        try {
            AnalyticsVisitAuthority::acquire($replacement, $admission);
            self::fail('The interrupted handover committed');
        } catch (RuntimeException $failure) {
            self::assertSame('Visit transfer interrupted', $failure->getMessage());
        } finally {
            Hilos::$db->analyticsVisitHeads->setItemActionsClass(AnalyticsVisitHeadActions::class);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame($first->ownerKey, Database::sql(
            'SELECT owner_key FROM hilos_analytics_visit_head WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER,
        )->field('owner_key'));
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->restoreAttemptId);
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->restoreFreezeId);
        self::assertSame(1, Database::transaction(DatabaseNames::PRIMARY, static fn () => $first->lockForBuild(1, 0)->ownerEpoch));
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($replacement, $admission));
        $next = self::install(new AnalyticsVisitStart(new PlacementId('west', 3, 7), 3, self::MASTER));
        self::assertSame(2, $next->ownerEpoch);
    }

    /** A later order takes over an existing publication between the old reader's calculation and write. */
    public function testHandoverKeepsTheWholeBasisAndFencesTheFormerInstance(): void
    {
        $order = new PlacementId('west', 7, 5);
        $start = new AnalyticsVisitStart($order, 41, self::MASTER);
        $first = self::install($start);
        $initial = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame(['west', 7, 5, self::MASTER, 41, 1, $first->ownerKey], [
            $initial->leaderNodeId, $initial->placementTerm, $initial->placementSequence, $initial->masterStart, $initial->startSequence,
            $initial->ownerEpoch, $initial->ownerKey,
        ]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $initial->ownerKey);
        self::assertSame([1, 1, 60000, 'waiting', 0, null, null, null, null, null, 1], [
            $initial->attempt, $initial->ruleVersion, $initial->gapMs, $initial->phase, $initial->buildGeneration,
            $initial->publishedGeneration, $initial->publishedAttempt, $initial->throughInputId, $initial->coveredThroughTs,
            $initial->throughLossId, $initial->nextVisitNo,
        ]);
        $successor = new AnalyticsVisitStart(new PlacementId('east', 8, 1), 2, self::NEXT_MASTER);
        $admission = new VisitAdmissionFixture($successor->prepareClaim()->claimId, freshPlace: true);
        Database::sql(
            "UPDATE hilos_analytics_visit_head SET attempt = 3, rule_version = 2, gap_ms = 90000, phase = 'ready',
             build_generation = 8, published_generation = 8, published_attempt = 3,
             through_input_id = 71, covered_through_ts = 0, through_loss_id = 6, next_visit_no = 44",
            index: self::PEER,
        );
        $captured = Database::transaction(DatabaseNames::PRIMARY, static fn () => $first->lockForBuild(3, 8));
        self::assertNotSame($initial, $captured);
        self::assertSame(1, $initial->attempt);
        $this->assertRefused(static fn () => $start->prepareClaim());
        $this->assertRefused(static fn () => self::install(new AnalyticsVisitStart($order, 41, self::MASTER)));
        $other = new AnalyticsVisitStart(new PlacementId('east', 7, 6), 82, self::MASTER);
        $this->assertRefused(static fn () => self::install($other));

        Database::useConnection(self::PEER);
        $second = AnalyticsVisitAuthority::acquire($successor, $admission);
        self::assertSame(self::PEER, Database::getCurrentIndex());
        self::assertNotSame($first->ownerKey, $second->ownerKey);
        self::assertSame(2, $second->ownerEpoch);
        $after = Database::transaction(DatabaseNames::PRIMARY, static function () use ($second): AnalyticsVisitHead {
            $head = $second->lockForBuild(3, 8);
            self::assertHeadLocked();
            return $head;
        });
        self::assertSame(['east', 8, 1, self::NEXT_MASTER, 2, 2, $second->ownerKey], [
            $after->leaderNodeId, $after->placementTerm, $after->placementSequence, $after->masterStart,
            $after->startSequence, $after->ownerEpoch, $after->ownerKey,
        ]);
        self::assertSame([3, 2, 90000, 'ready', 8, 8, 3, 71, 0, 6, 44], [
            $after->attempt, $after->ruleVersion, $after->gapMs, $after->phase, $after->buildGeneration,
            $after->publishedGeneration, $after->publishedAttempt, $after->throughInputId, $after->coveredThroughTs,
            $after->throughLossId, $after->nextVisitNo,
        ]);
        self::assertSame($first->ownerKey, $captured->ownerKey);
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static fn () => $first->lockForNewAttempt()));
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static function () use ($first, $captured): void {
            $first->lockForBuild($captured->attempt, $captured->buildGeneration);
            Database::sql("UPDATE hilos_analytics_visit_head SET phase = 'failed'", index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        }));
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static fn () => $captured->actions->transferTo($first)));
        self::assertSame('ready', Hilos::$db->analyticsVisitHeads[1]->phase);
        self::assertSame($second->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
    }

    /** A successor commits just before the second group's locking read, after the calculation snapshot closed. */
    public function testReplacementBetweenCalculationAndWriteStopsThePassAndItsCleanup(): void
    {
        $owner = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('one', 0, 0), ('two', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 100), (2, 'two', 'west', 1, 200)");
        $db = new class extends HilosDbContext {
            public ?Closure $beforeLock = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer takes the writer's place
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitHeads && $this->beforeLock !== null) {
                    ($this->beforeLock)();
                    $this->beforeLock = null;
                }
                return parent::__get($name);
            }
        };
        Hilos::$db = $db;
        $db->configure();
        $pass = AnalyticsVisitPublisher::start($owner);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $abandoned = $versions->forSession(1, 1);
        self::assertSame(2, $abandoned->cubeSliceCount);
        self::assertClosedIntervals($abandoned->id, 0, 100);
        $db->beforeLock = static function (): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::sql("UPDATE hilos_analytics_visit_head SET owner_epoch = 2, owner_key = REPEAT('ab', 16),
                start_sequence = 2", index: self::PEER);
        };
        $this->assertRefused($pass->step(...));
        self::assertNull($db->beforeLock);
        $this->assertRefused($pass->step(...));
        $this->assertRefused(static fn () => AnalyticsVisitPublisher::start($owner));
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame([2, 2, 'building', null], [$head->ownerEpoch, $head->nextVisitNo, $head->phase, $head->publishedGeneration]);
        self::assertCount(1, Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
        self::assertNull(Hilos::$db->analyticsVisitSnapshots->forSession(2, 1));
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($abandoned->id, 0, 100);
        self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_slice', index: self::PEER)->field('n'));
        $replacement = self::writer(3);
        $next = self::startCovered($replacement, 70_000);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertCount(0, Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($abandoned->id));
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::complete($next);
        self::assertSame(4, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);

        // Transfer again after the switch, while the previous writer still has a cleanup step to run.
        $previous = $versions->forSession(1, 2);
        Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 75 WHERE browser_session_id = 1');
        Database::sql('INSERT INTO hilos_analytics_visit_input (kind, browser_session_id) VALUES (?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        Database::sql(self::LOSS);
        $input = AnalyticsVisitInput::latestId();
        $update = self::startCovered($replacement, 80_000);
        self::assertSame(AnalyticsVisitStep::More, $update->step());
        self::assertBoundaries([2, 70_000, 0, 0, 0]);
        $switched = false;
        Hilos::$db->analyticsVisitHeads->setItemActionsClass(VisitLostSwitchActions::class);
        VisitLostSwitchActions::$afterWrite = static function () use ($input, &$switched): void {
            self::assertBoundaries([3, 80_000, $input, $input, 1], peer: [2, 70_000, 0, 0, 0]);
            $switched = true;
        };
        try {
            self::assertSame(AnalyticsVisitStep::Published, $update->step());
        } finally {
            VisitLostSwitchActions::$afterWrite = null;
            Hilos::$db->analyticsVisitHeads->setItemActionsClass(AnalyticsVisitHeadActions::class);
        }
        self::assertTrue($switched);
        self::assertBoundaries([3, 80_000, $input, $input, 1]);
        $current = $versions->forSession(1, 3);
        self::assertNotSame($previous->id, $current->id);
        $successor = self::writer(4);
        $this->assertRefused($update->step(...));
        self::assertBoundaries([3, 80_000, $input, $input, 1]);
        self::assertSame(3, $versions->forSession(1, 2)->untilGeneration);
        self::assertNull($versions->forSession(1, 3)->untilGeneration);
        self::assertClosedIntervals($previous->id, 0, 100);
        self::assertClosedIntervals($current->id, 0, 75);
        self::complete(AnalyticsVisitPublisher::start($successor), false);
        self::assertBoundaries([3, 80_000, $input, $input, 1]);
        self::assertNull($versions->forSession(1, 2));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($previous->id));
        self::assertClosedIntervals($current->id, 0, 75);
        self::assertClosedIntervals($versions->forSession(2, 3)->id, 1, 200);
    }

    /** A successor starts while the former writer has a page of legacy versions in memory. */
    public function testReplacementBetweenCalculationAndWriteStopsThePassAndItsCleanupDuringPreparation(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('one', 0, 0), ('two', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 10), (2, 'two', 'west', 20, 30)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('DELETE FROM hilos_analytics_visit_slice');
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $old = $reader->read();
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        $abandoned = $versions->forSession(1, 2);
        self::assertClosedIntervals($abandoned->id, 0, 10);
        self::assertSame([1, 2, null], [
            $reader->read()->publishedGeneration, $versions->forSession(1, 1)->untilGeneration, $versions->forSession(2, 1)->untilGeneration,
        ]);
        $replacement = self::writer(2);
        $next = AnalyticsVisitPublisher::start($replacement);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($abandoned->id));
        self::assertSame(2, $versions->forSession(1, 1)->untilGeneration);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertSame(AnalyticsVisitStep::More, $next->step());
        $fresh = $versions->forSession(1, 3);
        self::assertNotSame($fresh->id, $abandoned->id);
        $this->assertRefused($pass->step(...));
        self::assertSame([1], $versions->stagedSessions(3, 0));
        self::assertSame([], $versions->stagedSessions(2, 0));
        self::assertSame(3, $versions->forSession(1, 1)->untilGeneration);
        self::assertNull($versions->forSession(2, 1)->untilGeneration);
        self::assertClosedIntervals($fresh->id, 0, 10);
        self::assertSame($old->snapshots[1]->id, $reader->read()->snapshots[1]->id);
        self::complete($next);
        $whole = $reader->read();
        self::assertSame([1, 3, 0, $fresh->id, 1, 2, 3], [
            $whole->attempt, $whole->publishedGeneration, $versions->marker(3)->cubeSliceCount, $whole->snapshots[1]->id,
            $whole->records[1][0]->visitNo, $whole->records[2][0]->visitNo, Hilos::$db->analyticsVisitHeads[1]->nextVisitNo,
        ]);
        self::assertClosedIntervals($whole->snapshots[2]->id, 20, 30);
    }

    /** The same definition returns under a new attempt. Neither an old switch nor old cleanup can follow it. */
    public function testReturningToTheFirstDefinitionRequiresAnotherWholePass(): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('old', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 10)");
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $first = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $first->step());
        self::assertSame(AnalyticsVisitStep::Published, $first->step());
        self::assertNotNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        $original = $versions->forSession(1, 1);
        Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 8 WHERE id = 1', index: self::PEER);
        $update = AnalyticsVisitPublisher::start($writer);
        self::assertSame(1, $update->attempt);
        self::assertNotNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        $second = AnalyticsVisitPublisher::start($writer, ruleVersion: 2);
        self::assertSame(2, $second->attempt);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->ruleVersion);
        self::assertNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        $again = AnalyticsVisitPublisher::start($writer, ruleVersion: 2);
        self::assertSame(2, $again->attempt);
        self::assertSame(AnalyticsVisitStep::More, $again->step());
        self::assertSame(4, $versions->forSession(1, 4)->fromGeneration);
        self::assertSame(AnalyticsVisitStep::More, $again->step());
        self::assertCount(1, $versions->stagedSessions(4, 0));
        $interrupted = $versions->forSession(1, 4);
        self::assertSame(4, $versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($original->id, 0, 10);
        self::assertClosedIntervals($interrupted->id, 0, 8);
        $third = AnalyticsVisitPublisher::start($writer);
        self::assertSame(3, $third->attempt);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->ruleVersion);
        self::assertNull($versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]));
        $this->assertRefused($first->step(...));
        $this->assertRefused($update->step(...));
        $this->assertRefused($again->step(...));
        self::assertCount(1, $versions->stagedSessions(4, 0));
        self::assertSame(4, $versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($interrupted->id, 0, 8);
        self::assertSame(AnalyticsVisitStep::More, $third->step());
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($interrupted->id));
        self::assertSame(AnalyticsVisitStep::More, $third->step());
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($original->id, 0, 10);
        self::complete($third);
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame([3, 5, 3, 0], [$head->attempt, $head->publishedGeneration, $head->publishedAttempt, $head->throughInputId]);
        self::assertSame(5, $versions->publishedMarker($head)->fromGeneration);
        self::assertSame(5, $versions->forSession(1, 5)->fromGeneration);
        self::assertCount(0, $versions->stagedSessions(4, 0));
        self::assertSame(0, $versions->publishedMarker($head)->cubeSliceCount);
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($original->id));
        self::assertClosedIntervals($versions->forSession(1, 5)->id, 0, 8);
    }

    /** A complete incremental batch cannot stand for a full rebuild once the publication it relied on has disappeared. */
    public function testLossOfPreviousMarkerBeforeSwitchForcesANewFullPass(): void
    {
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('changed', 0, 0), ('unmarked', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 10), (2, 'two', 'west', 1, 20)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $marker = $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1]);
        self::assertSame(1, $marker->fromGeneration);
        $previous = $versions->forSession(1, 1);
        Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 8 WHERE browser_session_id = 1');
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, ?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $incremental = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $incremental->step());
        self::assertSame([1], $versions->stagedSessions(2, 0));
        $future = $versions->forSession(1, 2);
        self::assertSame([2, 2], [$future->fromGeneration, $future->cubeSliceCount]);
        self::assertClosedIntervals($future->id, 0, 8);
        $visible = $reader->read();
        self::assertSame(['ready', 1, $previous->id, 2, 10], [
            $visible->state, $visible->publishedGeneration, $visible->snapshots[1]->id, $visible->snapshots[1]->untilGeneration,
            $visible->records[1][0]->endedTs,
        ]);
        self::assertClosedIntervals($visible->snapshots[1]->id, 0, 10);
        $published = Database::sql('SELECT s.id, s.cube_slice_count, c.valid_from_ts
            FROM hilos_analytics_visit_head h
            JOIN hilos_analytics_visit_snapshot m ON m.from_generation = h.published_generation AND m.browser_session_id IS NULL
            JOIN hilos_analytics_visit_snapshot s ON s.from_generation <= h.published_generation
                AND (s.until_generation IS NULL OR s.until_generation > h.published_generation)
            JOIN hilos_analytics_visit_slice c ON c.snapshot_id = s.id
            WHERE s.browser_session_id = 1 ORDER BY c.visit_seq, c.valid_from_ts', index: self::PEER)->rows();
        self::assertSame([[$previous->id, 2, 0], [$previous->id, 2, 10]], array_map(
            static fn (array $row): array => array_map(intval(...), array_values($row)), $published,
        ));
        Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE id = ?', [$marker->id], index: self::PEER);
        self::assertSame(AnalyticsVisitStep::Restart, $incremental->step());
        self::assertFalse(Database::hasOpenTransactions());
        self::assertNull($versions->marker(2));
        self::assertSame('unavailable', $reader->read()->state);
        self::assertSame(0, Hilos::$db->analyticsVisitHeads[1]->throughInputId);
        $retry = AnalyticsVisitPublisher::start($writer);
        self::assertSame(3, $retry->buildGeneration);
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($future->id));
        self::assertSame(2, $versions->forSession(1, 1)->untilGeneration);
        self::assertSame(AnalyticsVisitStep::More, $retry->step());
        self::assertNull($versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($previous->id, 0, 10);
        self::complete($retry);
        $whole = $reader->read();
        self::assertSame([3, 7, 2], [$whole->publishedGeneration, $whole->throughInputId, $whole->visitCount]);
        self::assertSame([3, 3], [$whole->snapshots[1]->fromGeneration, $whole->snapshots[2]->fromGeneration]);
        self::assertSame([1, 2], [$whole->records[1][0]->visitNo, $whole->records[2][0]->visitNo]);
        self::assertSame([], $versions->stagedSessions(2, 0));
        self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($future->id));
        self::assertClosedIntervals($whole->snapshots[1]->id, 0, 8);
        self::assertClosedIntervals($whole->snapshots[2]->id, 1, 20);
    }

    /**
     * The second inherited session is already on the page held across steps.
     *
     * @param bool $marker Whether the marker changed or the same session acquired a different version
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLossOfPreviousMarkerBeforeSwitchForcesANewFullPassOrRejectsAStaleVersion(bool $marker): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('one', 0, 0), ('two', 0, 0)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = NULL');
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1], $versions->stagedSessions(2, 0));
        if ($marker) {
            Database::sql('DELETE FROM hilos_analytics_visit_snapshot WHERE browser_session_id IS NULL', index: self::PEER);
            self::assertSame(AnalyticsVisitStep::Restart, $pass->step());
        } else {
            Database::sql('UPDATE hilos_analytics_visit_snapshot SET id = 90 WHERE browser_session_id = 2', index: self::PEER);
            try {
                $pass->step();
                self::fail('A prepared copy replaced a different predecessor.');
            } catch (ValidationException $failure) {
                self::assertStringContainsString('version changed', $failure->getMessage());
            }
            self::assertSame(90, $versions->forSession(2, 1)->id);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([1], $versions->stagedSessions(2, 0));
        self::assertNull($versions->forSession(2, 1)->untilGeneration);
        self::assertNull($versions->marker(2));
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = (new AnalyticsVisitPublicationReader())->read();
        self::assertSame([3, 0, 0, 0], [
            $whole->publishedGeneration, $versions->marker(3)->cubeSliceCount,
            $whole->snapshots[1]->cubeSliceCount, $whole->snapshots[2]->cubeSliceCount,
        ]);
    }

    /**
     * The peer enters after the head lock. Its ordinary change can wait for the next cutoff.
     *
     * @param bool $move Whether the input moves the connection to another history
     * @param bool $guardFirst Whether the publisher already holds the input guard
     */
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function testCurrentTransferReadOnBothSidesOfTheGuard(bool $move, bool $guardFirst): void
    {
        $db = new class extends HilosDbContext {
            public ?Closure $beforeGuard = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after establishing the switch transaction's snapshot
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitSnapshots && $this->beforeGuard !== null
                    && Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY)) {
                    $observe = $this->beforeGuard;
                    $this->beforeGuard = null;
                    $observe();
                }
                return parent::__get($name);
            }
        };
        Hilos::$db = $db;
        $db->configure();
        $writer = self::writer();
        $reader = new AnalyticsVisitPublicationReader();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts)
            VALUES ('one', 0, 0), ('two', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'tab', 'west', 0, 10)");
        self::complete(AnalyticsVisitPublisher::start($writer));
        Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, ?, 1)', [AnalyticsVisitInputBatch::SESSION]);
        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame([1], $db->analyticsVisitSnapshots->stagedSessions(2, 0));

        $begin = static function () use ($move): void {
            self::assertHeadLocked();
            Database::transactionStart(self::PEER);
            Database::sql($move
                ? 'UPDATE hilos_analytics_ws_connection SET browser_session_id = 2 WHERE id = 1'
                : 'UPDATE hilos_analytics_ws_connection SET closed_ts = 20 WHERE id = 1', index: self::PEER);
        };
        $commit = static function () use ($move): void {
            self::assertSame(1, (int)Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT',
                index: self::PEER)->field('id'));
            Database::sql('INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id, target_session_id) VALUES (8, ?, 1, ?)',
                [$move ? AnalyticsVisitInputBatch::MOVE : AnalyticsVisitInputBatch::SESSION, $move ? 2 : null], index: self::PEER);
            Database::transactionCommit(self::PEER);
        };
        $observed = false;
        if ($guardFirst) {
            $db->analyticsVisitHeads->setItemActionsClass(VisitLostSwitchActions::class);
            VisitLostSwitchActions::$afterWrite = static function () use ($begin, &$observed): void {
                $begin();
                try {
                    Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER);
                    self::fail('The input guard was released before the switch committed.');
                } catch (DatabaseRuntimeException $failure) {
                    self::assertSame(1205, $failure->getMysqlErrorCode());
                }
                self::assertSame(1, (int)Database::sql('SELECT published_generation FROM hilos_analytics_visit_head', index: self::PEER)
                    ->field('published_generation'));
                $observed = true;
            };
        } else {
            $versions = $db->analyticsVisitSnapshots;
            $db->beforeGuard = static function () use ($versions, $begin, $commit, &$observed): void {
                self::assertSame(1, $versions->publishedMarker(Hilos::$db->analyticsVisitHeads[1])->fromGeneration);
                self::assertSame(7, AnalyticsVisitInput::latestId());
                $begin();
                $commit();
                self::assertSame(8, (int)Database::sql('SELECT MAX(id) AS last_id FROM hilos_analytics_visit_input',
                    index: self::PEER)->field('last_id'));
                self::assertSame(7, AnalyticsVisitInput::latestId());
                $observed = true;
            };
        }
        $restart = $move && !$guardFirst;
        try {
            self::assertSame($restart ? AnalyticsVisitStep::Restart : AnalyticsVisitStep::Published, $pass->step());
            self::assertTrue($observed);
            if ($guardFirst) {
                self::assertSame(2, $reader->read()->publishedGeneration);
                $commit();
            }
        } finally {
            Database::transactionRollback(self::PEER);
            VisitLostSwitchActions::$afterWrite = null;
            $db->analyticsVisitHeads->setItemActionsClass(AnalyticsVisitHeadActions::class);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame($restart ? 1 : 2, $db->analyticsVisitHeads[1]->publishedGeneration);
        self::assertSame($restart ? null : 7, $db->analyticsVisitSnapshots->marker(2)?->observedInputId);
        if ($move) {
            foreach ([null, 1, 2] as $requested) {
                self::assertSame('unavailable', $reader->read($requested)->state);
            }
        } else {
            self::assertSame(7, $reader->read()->throughInputId);
            self::assertSame(10, $reader->read()->records[1][0]->endedTs);
        }
        self::complete(AnalyticsVisitPublisher::start($writer));
        $whole = $reader->read();
        self::assertSame([3, 8, 1, 2], [
            $whole->publishedGeneration, $whole->throughInputId, $whole->visitCount, $db->analyticsVisitHeads[1]->nextVisitNo,
        ]);
        self::assertSame([$move ? 3 : 1, 3], [$whole->snapshots[2]->fromGeneration, $whole->snapshots[1]->fromGeneration]);
        self::assertSame([], $whole->records[$move ? 1 : 2]);
        $record = $whole->records[$move ? 2 : 1][0];
        self::assertSame([1, $move ? 10 : 20], [$record->visitNo, $record->endedTs]);
    }

    /** @param bool $purged Whether the committed marker disappears before verification */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLostSwitchReplyRequiresTheMatchingWholeMarker(bool $purged): void
    {
        $writer = self::writer();
        $pass = self::startCovered($writer, 0);
        Hilos::$db->analyticsVisitHeads->setItemActionsClass(VisitLostSwitchActions::class);
        VisitLostSwitchActions::$afterWrite = static function () use ($purged): void {
            self::assertHeadLocked();
            try {
                Database::sql('SELECT id FROM hilos_analytics_visit_input WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER);
                self::fail('The input guard was free during the switch');
            } catch (DatabaseRuntimeException $failure) {
                self::assertSame(1205, $failure->getMysqlErrorCode());
            }
            self::assertNull(Database::sql('SELECT published_generation FROM hilos_analytics_visit_head', index: self::PEER)
                ->field('published_generation'));
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_snapshot', index: self::PEER)->rows());
            Database::transactionCommit();
            self::assertSame(1, (int)Database::sql('SELECT published_generation FROM hilos_analytics_visit_head', index: self::PEER)
                ->field('published_generation'));
            self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_snapshot', index: self::PEER)->field('n'));
            if ($purged) {
                Database::sql('DELETE FROM hilos_analytics_visit_snapshot', index: self::PEER);
            }
            throw new LostConnectionException('Visit switch reply lost')->setQuery(DatabaseSql::COMMIT);
        };
        try {
            self::assertSame(AnalyticsVisitStep::Published, $pass->step());
            self::assertFalse($purged);
        } catch (LostConnectionException $failure) {
            self::assertTrue($purged);
            self::assertSame(DatabaseSql::COMMIT, $failure->getQuery());
        } finally {
            VisitLostSwitchActions::$afterWrite = null;
            Hilos::$db->analyticsVisitHeads->setItemActionsClass(AnalyticsVisitHeadActions::class);
        }
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame('ready', Hilos::$db->analyticsVisitHeads[1]->phase);
        self::complete(self::startCovered(self::writer(2), 0), $purged);
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame($purged ? 2 : 1, $head->publishedGeneration);
        self::assertSame(0, $head->throughInputId);
        self::assertSame(0, $head->coveredThroughTs);
        self::assertSame(1, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_snapshot', index: self::PEER)->field('n'));
    }

    /**
     * The peer observes the switch itself, before the writer can receive a reply or run cleanup.
     *
     * @param bool $publish Whether to change the cutoff and one history
     * @param string $change What happened between commit and confirmation
     */
    #[TestWith([true, 'intact'])]
    #[TestWith([true, 'rollback'])]
    #[TestWith([true, 'missing'])]
    #[TestWith([true, 'legacy'])]
    #[TestWith([true, 'wrong'])]
    #[TestWith([true, 'attempt'])]
    #[TestWith([true, 'coverage'])]
    #[TestWith([true, 'input'])]
    #[TestWith([true, 'build'])]
    #[TestWith([false, 'intact'])]
    #[TestWith([false, 'legacy'])]
    #[TestWith([false, 'replaced'])]
    public function testLostSwitchReplyRequiresTheMatchingWholeMarkerWithHistory(bool $publish, string $change): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('one', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 10)");
        self::complete(self::startCovered($writer, 70_000));
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $old = $versions->forSession(1, 1);
        if ($publish) {
            Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 12 WHERE id = 1');
            Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, 'session', 1)");
            Database::sql(self::LOSS);
        }
        $covered = $publish ? 80_000 : 70_000;
        $loss = $publish ? 1 : 0;
        $pass = self::startCovered($writer, $covered);
        if ($publish) {
            self::assertSame(AnalyticsVisitStep::More, $pass->step());
        }
        $generation = $publish ? 2 : 1;
        $through = $publish ? 7 : 0;
        $end = $publish ? 12 : 10;
        $current = $versions->forSession(1, $generation);
        self::assertSame($publish, $old->id !== $current->id);
        $observed = false;
        Hilos::$db->analyticsVisitHeads->setItemActionsClass(VisitLostSwitchActions::class);
        VisitLostSwitchActions::$afterWrite = static function () use (
            $change, $generation, $through, $covered, $loss, $end, $current, &$observed,
        ): void {
            self::assertBoundaries([$generation, $covered, $through, $through, $loss], peer: [1, 70_000, 0, 0, 0]);
            if ($change === 'rollback') {
                self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->publishedGeneration);
                self::assertSame(0, Hilos::$db->analyticsVisitSnapshots->marker(2)->cubeSliceCount);
                self::assertSame(2, Hilos::$db->analyticsVisitSnapshots->marker(1)->untilGeneration);
                self::assertNull(Database::sql('SELECT until_generation FROM hilos_analytics_visit_snapshot
                    WHERE browser_session_id IS NULL AND from_generation = 1', index: self::PEER)->field('until_generation'));
                Database::transactionRollback();
                $observed = true;
                throw new LostConnectionException('Visit switch did not commit')->setQuery(DatabaseSql::COMMIT);
            }
            Database::transactionCommit();
            $readCommitted = static fn (): array => array_map(
                static fn (array $row): array => array_map(static fn ($value) => $value === null ? null : (int)$value, array_values($row)),
                Database::sql('SELECT h.attempt, h.published_attempt, h.build_generation, h.published_generation, h.through_input_id,
                        m.observed_input_id, h.covered_through_ts, h.through_loss_id, m.cube_slice_count, s.id, s.cube_slice_count AS n,
                        c.valid_from_ts
                    FROM hilos_analytics_visit_head h
                    JOIN hilos_analytics_visit_snapshot m ON m.browser_session_id IS NULL AND m.from_generation = h.published_generation
                    JOIN hilos_analytics_visit_snapshot s ON s.browser_session_id = 1 AND s.from_generation <= h.published_generation
                        AND (s.until_generation IS NULL OR s.until_generation > h.published_generation)
                    JOIN hilos_analytics_visit_slice c ON c.snapshot_id = s.id ORDER BY c.valid_from_ts', index: self::PEER)->rows(),
            );
            $expected = [1, 1, 2, $generation, $through, $through, $covered, $loss, 0, $current->id, 2];
            self::assertSame([[...$expected, 0], [...$expected, $end]], $readCommitted());
            self::assertBoundaries([$generation, $covered, $through, $through, $loss]);
            $observed = true;
            $marker = ' WHERE browser_session_id IS NULL AND from_generation = ?';
            if ($change === 'missing') {
                Database::sql('DELETE FROM hilos_analytics_visit_snapshot' . $marker, [$generation], index: self::PEER);
            } elseif ($change === 'attempt') {
                Database::sql('UPDATE hilos_analytics_visit_head SET attempt = 2, published_attempt = 2', index: self::PEER);
            } elseif ($change === 'replaced') {
                Database::sql('UPDATE hilos_analytics_visit_snapshot SET id = 100' . $marker, [$generation], index: self::PEER);
            } elseif ($change === 'coverage') {
                Database::sql('UPDATE hilos_analytics_visit_head SET covered_through_ts = 0', index: self::PEER);
                $expected[6] = 0;
            } elseif ($change === 'input') {
                Database::transactionStart(self::PEER);
                try {
                    Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (8, 'session', 1)",
                        index: self::PEER);
                    Database::sql('UPDATE hilos_analytics_visit_head SET through_input_id = 8', index: self::PEER);
                    Database::sql(
                        'UPDATE hilos_analytics_visit_snapshot SET observed_input_id = 8' . $marker, [$generation], index: self::PEER,
                    );
                    Database::transactionCommit(self::PEER);
                } finally {
                    if (Database::hasOpenTransactions()) {
                        Database::transactionRollback(self::PEER);
                    }
                }
                $expected[4] = $expected[5] = 8;
            } elseif ($change === 'build') {
                Database::sql('UPDATE hilos_analytics_visit_head SET build_generation = 3', index: self::PEER);
                $expected[2] = 3;
            } elseif ($change !== 'intact') {
                Database::sql('UPDATE hilos_analytics_visit_snapshot SET cube_slice_count = ?' . $marker,
                    [$change === 'legacy' ? null : 1, $generation], index: self::PEER);
            }
            if (in_array($change, ['coverage', 'input', 'build'], true)) {
                self::assertSame([[...$expected, 0], [...$expected, $end]], $readCommitted());
            }
            throw new LostConnectionException('Visit switch reply lost')->setQuery(DatabaseSql::COMMIT);
        };
        try {
            self::assertSame($publish ? AnalyticsVisitStep::Published : AnalyticsVisitStep::Finished, $pass->step());
            self::assertSame('intact', $change);
        } catch (LostConnectionException $failure) {
            self::assertContains($change, ['missing', 'wrong', 'legacy', 'replaced', 'rollback', 'coverage', 'input', 'build']);
            self::assertSame(DatabaseSql::COMMIT, $failure->getQuery());
        } catch (WriteNotAllowedException $failure) {
            self::assertContains($change, ['attempt', 'build']);
            self::assertSame('The visit build has been superseded.', $failure->getMessage());
        } finally {
            VisitLostSwitchActions::$afterWrite = null;
            Hilos::$db->analyticsVisitHeads->setItemActionsClass(AnalyticsVisitHeadActions::class);
        }
        self::assertTrue($observed);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame($publish ? 2 : null, $versions->forSession(1, 1)->untilGeneration);
        self::assertClosedIntervals($old->id, 0, 10);
        self::assertClosedIntervals($current->id, 0, $end);
        $reader = new AnalyticsVisitPublicationReader();
        $visible = $reader->read();
        self::assertSame($change === 'missing' ? 'unavailable' : 'ready', $visible->state);
        if ($change === 'rollback') {
            self::assertNull($versions->marker(2));
            self::assertNull($versions->marker(1)->untilGeneration);
            self::assertSame(['failed', 1, 0, $old->id, 1, 10], [
                $visible->phase, $visible->publishedGeneration, $visible->throughInputId, $visible->snapshots[1]->id,
                $visible->records[1][0]->visitNo, $visible->records[1][0]->endedTs,
            ]);
            self::assertBoundaries([1, 70_000, 0, 0, 0]);
        }
        $covered = $change === 'coverage' ? 0 : $covered;
        $through = $change === 'input' ? 8 : $through;
        if (in_array($change, ['coverage', 'input', 'build'], true)) {
            self::assertSame(['ready', 1, $generation, $through, $covered, $current->id, 1, $end], [
                $visible->phase, $visible->attempt, $visible->publishedGeneration, $visible->throughInputId, $visible->coveredThroughTs,
                $visible->snapshots[1]->id, $visible->records[1][0]->visitNo, $visible->records[1][0]->endedTs,
            ]);
        }
        $repair = in_array($change, ['missing', 'wrong', 'legacy', 'rollback'], true);
        self::complete(self::startCovered(self::writer(2), $covered), $repair);
        $whole = $reader->read();
        $expected = $repair ? 3 : $generation;
        self::assertBoundaries([$expected, $covered, $through, $through, $loss]);
        self::assertSame([$change === 'attempt' ? 2 : 1, $expected, $through, 0, $covered, 1, 1, $end, 2], [
            $whole->attempt, $whole->publishedGeneration, $whole->throughInputId, $versions->marker($expected)->cubeSliceCount,
            $whole->coveredThroughTs, $whole->visitCount, $whole->records[1][0]->visitNo, $whole->records[1][0]->endedTs,
            Hilos::$db->analyticsVisitHeads[1]->nextVisitNo,
        ]);
        if ($change === 'missing' || $change === 'rollback') {
            self::assertNotSame($current->id, $whole->snapshots[1]->id);
            self::assertSame(0, Hilos::$db->analyticsVisitSlices->countForSnapshot($current->id));
        } else {
            self::assertSame($current->id, $whole->snapshots[1]->id);
        }
        self::assertClosedIntervals($whole->snapshots[1]->id, 0, $end);
        self::assertSame(2, (int)Database::sql('SELECT COUNT(*) AS n FROM hilos_analytics_visit_snapshot', index: self::PEER)->field('n'));
    }

    /**
     * The captured proof stops being the common one when another node is required before the switch. The next pass
     * counts both nodes, and without a later common moment keeps the published one.
     *
     * @param ?int $joined Moment the new node is proven through, null for a node that has proven nothing
     * @param int $expected Moment of the publication that takes in the new input
     */
    #[TestWith([null, 70_000])]
    #[TestWith([75_000, 75_000])]
    #[TestWith([80_000, 80_000])]
    public function testANodeRequiredBeforeTheSwitchRestartsAPassItDoesNotCover(?int $joined, int $expected): void
    {
        $writer = self::writer();
        Database::sql("INSERT INTO hilos_analytics_browser_session (session_token, first_seen_ts, last_seen_ts) VALUES ('one', 0, 0)");
        Database::sql("INSERT INTO hilos_analytics_ws_connection (browser_session_id, accept_key, node_id, opened_ts, closed_ts)
            VALUES (1, 'one', 'west', 0, 10)");
        self::complete(self::startCovered($writer, 70_000));
        Database::sql('UPDATE hilos_analytics_ws_connection SET closed_ts = 12 WHERE id = 1');
        Database::sql("INSERT INTO hilos_analytics_visit_input (id, kind, browser_session_id) VALUES (7, 'session', 1)");
        Database::sql(self::LOSS);
        $pass = self::startCovered($writer, 80_000);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        if ($joined === null) {
            self::requireNode('east');
        } else {
            self::proveJournal($joined, 'east');
        }
        $versions = Hilos::$db->analyticsVisitSnapshots;
        $reader = new AnalyticsVisitPublicationReader();
        if ($joined === null || $joined < 80_000) {
            self::assertSame(AnalyticsVisitStep::Restart, $pass->step());
            self::assertFalse(Database::hasOpenTransactions());
            self::assertNull($versions->marker(2));
            self::assertBoundaries([1, 70_000, 0, 0, 0]);
            self::assertSame(['ready', 10], [$reader->read()->state, $reader->read()->records[1][0]->endedTs]);
            $pass = AnalyticsVisitPublisher::start($writer);
        }
        $generation = $pass->buildGeneration;
        self::complete($pass);
        self::assertBoundaries([$generation, $expected, 7, 7, 1]);
        self::assertSame(12, $reader->read()->records[1][0]->endedTs);

        self::proveJournal(90_000);
        self::proveJournal(85_000, 'east');
        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertBoundaries([$generation + 1, 85_000, 7, 7, 1]);
    }

    /** An open transaction on the peer does not lock the primary. A primary rollback releases its own lock. */
    public function testEachPortionLocksFreshCoordinatesOnThePrimary(): void
    {
        $owner = self::install(new AnalyticsVisitStart(new PlacementId('west', 1, 1), 1, self::MASTER));
        Database::transactionStart(self::PEER);
        try {
            $owner->lockForBuild(1, 0);
            self::fail('A transaction on the other connection cannot authorize this write');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('PRIMARY', $failure->getMessage());
        } finally {
            Database::transactionRollback(self::PEER);
        }

        Database::transactionStart();
        try {
            $before = $owner->lockForBuild(1, 0);
            Database::sql('UPDATE hilos_analytics_visit_head SET build_generation = 1');
            self::assertSame(1, $owner->lockForBuild(1, 1)->buildGeneration);
        } finally {
            Database::transactionRollback();
        }
        self::assertSame(0, (int)Database::sql(
            'SELECT build_generation FROM hilos_analytics_visit_head WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER,
        )->field('build_generation'));

        Database::transactionStart();
        try {
            self::assertSame(0, Hilos::$db->analyticsVisitHeads[1]->buildGeneration);
            Database::sql('UPDATE hilos_analytics_visit_head SET build_generation = 2', index: self::PEER);
            $this->assertRefused(static fn () => $owner->lockForBuild(1, 0));
            $fresh = $owner->lockForBuild(1, 2);
            self::assertNotSame($before, $fresh);
            self::assertSame(2, $fresh->buildGeneration);
            $this->assertRefused(static fn () => $owner->lockForBuild(2, 2));
        } finally {
            Database::transactionRollback();
        }
        Database::sql('UPDATE hilos_analytics_visit_head SET owner_epoch = 2', index: self::PEER);
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static fn () => $owner->lockForNewAttempt()));
        Database::sql("UPDATE hilos_analytics_visit_head SET owner_epoch = 1, owner_key = REPEAT('03', 16)", index: self::PEER);
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static fn () => $owner->lockForNewAttempt()));
        $this->rebuildAnalyticsSchema();
        $this->assertRefused(static fn () => Database::transaction(DatabaseNames::PRIMARY, static fn () => $owner->lockForNewAttempt()));
        self::assertArrayNotHasKey(1, Hilos::$db->analyticsVisitHeads);
    }

    /** @param string $end Outcome after a retry with a fresh observation */
    #[TestWith(['installed'])]
    #[TestWith(['lost'])]
    #[TestWith(['expired'])]
    #[TestWith(['disconnected'])]
    #[TestWith(['stopped'])]
    public function testTheVisitWorkerInstallsOnlyItsLiveConfirmedClaim(string $end): void
    {
        $agentId = AnalyticsVisitsAgent::AGENT_TYPE;
        $first = self::install(new AnalyticsVisitStart(new PlacementId('west', 8, 1), 1, self::MASTER));
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        $frames = [];
        $worker = $this->visitWorker($frames);
        $link = new ReflectionProperty(WorkerManager::class, 'daemonClient');
        $start = new AgentStartDTO($agentId, [], new PlacementId('east', 1, 1), 2, self::NEXT_MASTER);
        $deliver = static fn (WorkerDTO $frame) => ExecutionContext::run(new ExecutionFrame(),
            static fn () => $worker->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($frame->toJson())));
        try {
            $deliver($start);
            self::assertCount(1, $frames);
            self::assertInstanceOf(WorkerAgentStartedDTO::class, $frames[0]);
            $agent = $worker->writer();
            $tick = static fn () => ExecutionContext::run(new ExecutionFrame(agentId: $agentId), $agent->onTick(...));
            $tick();
            $tick();
            self::assertCount(2, $frames);
            $original = $frames[1];
            self::assertInstanceOf(WorkerVisitClaimDTO::class, $original);
            self::assertTrue($original->claim->requireNewPlace);
            self::assertSame(self::NEXT_MASTER, $original->claim->masterStart);
            self::assertSame(2, $original->claim->startSequence);
            self::assertTrue($start->placementId->equals($original->claim->placementId));
            self::assertFalse(Database::hasOpenTransactions());
            $deliver(new VisitClaimOutcomeDTO($agentId, $original->claim->claimId, $original->requestId, DeliveryOutcome::Unknown));
            $tick();
            self::assertCount(2, $frames);
            $retry = new ReflectionProperty(AnalyticsVisitsAgent::class, 'retryAtMs');
            self::assertGreaterThan(TimeHelper::nowMs(), $retry->getValue($agent));
            $retry->setValue($agent, TimeHelper::nowMs());
            $tick();
            self::assertCount(3, $frames);
            $request = $frames[2];
            self::assertNotSame($original->claim->claimId, $request->claim->claimId);
            self::assertGreaterThan($original->requestId, $request->requestId);
            $deliver(new VisitClaimOutcomeDTO($agentId, $original->claim->claimId, $original->requestId, DeliveryOutcome::Done));
            $deliver(new VisitClaimOutcomeDTO($agentId, $original->claim->claimId, $request->requestId, DeliveryOutcome::Done));
            $deliver(new VisitClaimOutcomeDTO($agentId, $request->claim->claimId, $original->requestId, DeliveryOutcome::Done));
            self::assertCount(3, $frames);
            self::assertSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);

            $expected = $first;
            if ($end === 'lost') {
                $expected = ExecutionContext::run(new ExecutionFrame(agentId: $agentId), static fn () =>
                    self::install(new AnalyticsVisitStart(new PlacementId('west', 8, 2), 3, self::MASTER)));
            } elseif ($end === 'expired') {
                $late = new WorkerVisitClaimDTO($request->claim, $request->requestId, TimeHelper::nowMs());
                new ReflectionProperty(AnalyticsVisitsAgent::class, 'pending')->setValue($agent, $late);
            } elseif ($end === 'disconnected') {
                $replacement = $this->createStub(WorkerDaemonClient::class);
                $replacement->method('isConnected')->willReturn(true);
                $link->setValue($worker, $replacement);
            } elseif ($end === 'stopped') {
                $deliver(new AgentStopDTO($agentId));
            }
            $done = new VisitClaimOutcomeDTO($agentId, $request->claim->claimId, $request->requestId, DeliveryOutcome::Done);
            $deliver($done);
            $deliver($done);
            $tick();
            $owner = new ReflectionProperty(AnalyticsVisitsAgent::class, 'authority')->getValue($agent);
            if ($end === 'installed') {
                self::assertInstanceOf(AnalyticsVisitAuthority::class, $owner);
                self::assertSame($first->ownerEpoch + 1, $owner->ownerEpoch);
                self::assertSame(self::NEXT_MASTER, $owner->masterStart);
                $expected = $owner;
            } else {
                self::assertNull($owner);
            }
            self::assertSame($expected->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
            if ($end === 'lost' || $end === 'installed') {
                self::assertCount(4, $frames);
                self::assertEquals(new WorkerVisitSettledDTO($agentId, $request->claim->claimId, $end === 'installed'), $frames[3]);
            } else {
                self::assertCount(3, $frames);
            }
        } finally {
            $deliver(new AgentStopDTO($agentId));
        }
    }

    /** A real worker starts without a hint, coalesces later commits and recovers a lost notice on the next liveness pass. */
    public function testTheAdmittedWorkerPublishesInPortionsAndRechecksPrimaryAfterSilence(): void
    {
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        $frames = [];
        $worker = $this->visitWorker($frames);
        $deliver = static fn (WorkerDTO $frame) => ExecutionContext::run(new ExecutionFrame(),
            static fn () => $worker->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($frame->toJson())));
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        $load = static function (string $key) use ($loader): int {
            $file = $loader->load('west', $key, array_map(AnalyticsJournalRecord::encode(...), [
                AnalyticsJournalRecord::wsConnectionOpen($key, null, 10),
                AnalyticsJournalRecord::wsConnectionAttach($key, $key, null, null, 10),
                AnalyticsJournalRecord::wsConnectionClose($key, 20),
            ]));
            self::assertNotNull($file->visitInputId);
            return $file->visitInputId;
        };
        $reader = new AnalyticsVisitPublicationReader();
        $first = $load('first');
        try {
            $deliver(new AgentStartDTO($type, [], new PlacementId('west', 1, 1), 1, self::MASTER));
            $agent = $worker->writer();
            $tick = static fn () => ExecutionContext::run(new ExecutionFrame(agentId: $type), $agent->onTick(...));
            $tick();
            self::assertInstanceOf(WorkerAgentStartedDTO::class, $frames[0]);
            $request = $frames[1];
            self::assertInstanceOf(WorkerVisitClaimDTO::class, $request);
            self::assertNull($reader->read()->phase);
            $deliver(new VisitClaimOutcomeDTO($type, $request->claim->claimId, $request->requestId, DeliveryOutcome::Done));
            self::assertEquals(new WorkerVisitSettledDTO($type, $request->claim->claimId, true), $frames[2]);
            self::assertSame('waiting', $reader->read()->phase);
            $pass = new ReflectionProperty($agent, 'pass');
            $due = new ReflectionProperty($agent, 'nextPassAtMs');
            $tick();
            $original = $pass->getValue($agent);
            self::assertInstanceOf(AnalyticsVisitPublisher::class, $original);
            self::assertSame('building', $reader->read()->phase);
            self::assertSame([], Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
            $tick();
            self::assertSame([1], Hilos::$db->analyticsVisitSnapshots->stagedSessions(1, 0));
            self::assertSame('waiting', $reader->read()->state);
            self::assertFalse(Database::hasOpenTransactions());
            while (($sync = Hilos::$sr->getNextQueuedSignal()) !== null) {
                self::assertInstanceOf(DbSyncSignalDataInterface::class, $sync->data);
            }
            foreach ([1 => 'second', 2 => 'third'] as $delivery => $name) {
                $latest = $load($name);
                new AnalyticsWriterAgent()->sendToAgent(
                    HilosSignalConstants::ANALYTICS_VISITS_CHANGED, new AnalyticsVisitsChangedSignalData($latest),
                );
                $signal = SignalDTO::fromArray(Hilos::$sr->getNextQueuedSignal()->toArray());
                $deliver(new DaemonAgentMessageDTO($type, $signal, deliveryId: $delivery, deadlineAtMs: TimeHelper::nowMs() + 5000));
                self::assertSame($original, $pass->getValue($agent));
            }
            $this->finishWorkerPass($agent, $tick);
            $published = $reader->read();
            self::assertSame(['ready', 1, $first, null, 1, 60000], [
                $published->state, $published->publishedGeneration, $published->throughInputId, $published->coveredThroughTs,
                $published->ruleVersion, $published->gapMs,
            ]);
            $tick();
            self::assertSame(2, $pass->getValue($agent)->buildGeneration);
            $before = TimeHelper::nowMs();
            $this->finishWorkerPass($agent, $tick);
            self::assertGreaterThanOrEqual($before + 5000, $due->getValue($agent));
            self::assertLessThanOrEqual(TimeHelper::nowMs() + 5000, $due->getValue($agent));
            self::assertSame($latest, $reader->read()->throughInputId);
            self::assertSame(3, $reader->read()->visitCount);
            self::assertNull(Hilos::$db->analyticsVisitSnapshots->marker(1));
            $missing = $load('lost');
            $tick();
            $tick();
            self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->buildGeneration);
            $due->setValue($agent, TimeHelper::nowMs());
            $tick();
            $this->finishWorkerPass($agent, $tick);
            self::assertSame($missing, $reader->read()->throughInputId);
            self::assertSame(4, $reader->read()->visitCount);

            // A transfer beyond the captured cutoff asks for a restart without another admission.
            $due->setValue($agent, TimeHelper::nowMs());
            $tick();
            $move = $loader->load('west', 'move', [
                AnalyticsJournalRecord::encode(AnalyticsJournalRecord::wsConnectionAttach('first', 'second', null, null, 11)),
            ]);
            self::assertNotNull($move->visitInputId);
            $this->finishWorkerPass($agent, $tick);
            self::assertSame('unavailable', $reader->read()->state);
            $tick();
            self::assertSame(5, $pass->getValue($agent)->buildGeneration);
            $this->finishWorkerPass($agent, $tick);
            self::assertSame($move->visitInputId, $reader->read()->throughInputId);
            self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->ownerEpoch);

            $due->setValue($agent, TimeHelper::nowMs());
            $tick();
            self::assertInstanceOf(AnalyticsVisitPublisher::class, $pass->getValue($agent));
            ExecutionContext::run(new ExecutionFrame(agentId: $type), static fn () => self::writer(2));
            $tick();
            self::assertNull($pass->getValue($agent));
            self::assertNull(new ReflectionProperty($agent, 'authority')->getValue($agent));
            $tick();
            self::assertCount(3, $frames);
            self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->ownerEpoch);
        } finally {
            $deliver(new AgentStopDTO($type));
        }
    }

    /** Lost IPC and a freeze suspend work. Transient errors discard the pass but preserve its installed writer. */
    public function testTheWriterWaitsAfterFailureAndReportsOnlyChangesUntilRecovery(): void
    {
        $agent = new AnalyticsVisitsAgent();
        $agent->bindPlacement(new PlacementId('west', 1, 1), 1, self::MASTER);
        $agent->onStart();
        $messages = [];
        $live = true;
        $agent->afterStartReport(
            static function () use (&$live): bool {
                return $live;
            },
            static fn (VisitClaimData $claim, int $deadline) => new WorkerVisitClaimDTO($claim, 1, $deadline),
            static function (WorkerVisitClaimDTO|WorkerVisitSettledDTO $message) use (&$messages): void {
                $messages[] = $message;
            },
        );
        $agent->onTick();
        self::assertInstanceOf(WorkerVisitClaimDTO::class, $messages[0]);
        $agent->receiveClaimOutcome(new VisitClaimOutcomeDTO($agent->getId(), $messages[0]->claim->claimId, 1, DeliveryOutcome::Done));
        self::assertTrue($messages[1]->installed);
        $before = Hilos::$rt;
        $directory = sys_get_temp_dir() . '/visit-errors-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $errors = AgentLogStream::pathFor($directory, $agent->getId(), true);
        $operations = [];
        $failure = null;
        $agent->bindLongOperation(static function (string $what, float $seconds) use (&$operations, &$failure): void {
            $operations[] = [$what, $seconds];
            if ($failure !== null) {
                throw new RuntimeException($failure);
            }
        });
        $due = new ReflectionProperty($agent, 'nextPassAtMs');
        $pass = new ReflectionProperty($agent, 'pass');
        try {
            Logger::setLogFile($directory . '/daemon.log');
            $live = false;
            $agent->onTick();
            $live = true;
            Hilos::$rt = new class extends RtContext {
                public function configure(): void
                {
                }
            };
            $freeze = ProtectedModeRuntime::create();
            $freeze->phase = ProtectedModeRuntime::PHASE_ACTIVE;
            Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, $freeze);
            $agent->onTick();
            self::assertSame([], $operations);
            Hilos::$rt = $before;
            $agent->onTick();
            self::assertSame([['Start visit publication', 5.0]], $operations);
            self::assertSame(1, $pass->getValue($agent)->buildGeneration);
            foreach (['busy', 'busy', 'interrupted'] as $index => $failure) {
                $due->setValue($agent, TimeHelper::nowMs());
                $start = TimeHelper::nowMs();
                $agent->onTick();
                self::assertNull($pass->getValue($agent));
                self::assertGreaterThanOrEqual($start + 5000, $due->getValue($agent));
                $agent->onSignalAgent(new AgentSignalData(new AnalyticsVisitsChangedSignalData(2)), 'writer',
                    HilosSignalConstants::ANALYTICS_VISITS_CHANGED);
                $agent->onTick();
                self::assertCount($index + 2, $operations);
            }
            self::assertSame(['Advance visit publication', 5.0], $operations[1]);
            self::assertSame(1, substr_count(file_get_contents($errors), 'publication failed: busy'));
            self::assertSame(1, substr_count(file_get_contents($errors), 'publication failed: interrupted'));
            $failure = null;
            $due->setValue($agent, TimeHelper::nowMs());
            $agent->onTick();
            self::assertSame(2, $pass->getValue($agent)->buildGeneration);
            $this->finishWorkerPass($agent, $agent->onTick(...));
            self::assertSame('ready', new AnalyticsVisitPublicationReader()->read()->state);
            self::assertNull(new ReflectionProperty($agent, 'lastFailure')->getValue($agent));
            $agent->onSignalAgent(new AgentSignalData(new AnalyticsVisitsChangedSignalData(3)), 'writer',
                HilosSignalConstants::ANALYTICS_VISITS_CHANGED);
            $agent->onTick();
            self::assertSame(3, $pass->getValue($agent)->buildGeneration);
            $agent->onStop();
            $agent->onTick();
            self::assertNull($pass->getValue($agent));
            self::assertNull(new ReflectionProperty($agent, 'authority')->getValue($agent));
            self::assertSame(0, $due->getValue($agent));
            self::assertCount(2, $messages);
        } finally {
            Hilos::$rt = $before;
            Logger::resetLogFile();
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /**
     * @param bool $restored Whether Backup confirms replacement or an untouched database
     * @param bool $changed Whether another writer changes the predecessor during the Backup wait
     * @param bool $standalone Whether the freeze and dispatch omit cluster coordinates
     */
    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, false, false])]
    #[TestWith([true, false, true])]
    public function testTheVisitWorkerKeepsOneObservationThroughBackupAndAdmission(bool $restored, bool $changed, bool $standalone): void
    {
        if ($standalone) {
            putenv('CLUSTER_ENABLED=false');
        }
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        $first = self::install(new AnalyticsVisitStart($standalone ? null : new PlacementId('west', 8, 1), 41, self::MASTER));
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        $frames = [];
        $worker = $this->visitWorker($frames);
        $round = new VisitRestore(str_repeat('b', 32), $standalone ? null : 'generation');
        $start = new AgentStartDTO($type, [], $standalone ? null : new PlacementId('east', 3, 1), 2,
            $restored ? self::MASTER : self::NEXT_MASTER, $round);
        $deliver = static fn (WorkerDTO $frame) => ExecutionContext::run(new ExecutionFrame(),
            static fn () => $worker->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($frame->toJson())));
        $answer = static function (string $id, VisitRestore $restore, VisitRestoreResult $result) use ($deliver, $type): void {
            new BackupAgent()->sendToAgent(HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED,
                new AnalyticsVisitsRestoreCheckedSignalData($id, $restore, $result));
            $deliver(new DaemonAgentMessageDTO($type, Hilos::$sr->getNextQueuedSignal(), deliveryId: 1, deadlineAtMs: TimeHelper::nowMs() + 5000));
        };
        try {
            $deliver($start);
            self::assertInstanceOf(WorkerAgentStartedDTO::class, $frames[0]);
            $agent = $worker->writer();
            $tick = static fn () => ExecutionContext::run(new ExecutionFrame(agentId: $type), $agent->onTick(...));
            $retry = new ReflectionProperty(AnalyticsVisitsAgent::class, 'retryAtMs');
            $before = TimeHelper::nowMs();
            $tick();
            $tick();
            $lost = $this->takeVisitCheck($round);
            self::assertGreaterThanOrEqual($before + 5000, $retry->getValue($agent));
            self::assertLessThanOrEqual(TimeHelper::nowMs() + 5000, $retry->getValue($agent));
            self::assertCount(1, $frames);
            self::assertFalse(Database::hasOpenTransactions());
            $retry->setValue($agent, TimeHelper::nowMs());
            $answer($lost->claimId, $round, VisitRestoreResult::Restored);
            $tick();
            $unknown = $this->takeVisitCheck($round);
            self::assertNotSame($lost->claimId, $unknown->claimId);
            $answer($unknown->claimId, $round, VisitRestoreResult::Unknown);
            $answer($unknown->claimId, $round, VisitRestoreResult::Restored);
            $tick();
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertCount(1, $frames);
            $retry->setValue($agent, TimeHelper::nowMs());
            $tick();
            $check = $this->takeVisitCheck($round);
            self::assertNotSame($unknown->claimId, $check->claimId);
            $answer($lost->claimId, $round, VisitRestoreResult::Restored);
            $answer($check->claimId, new VisitRestore(str_repeat('c', 32), $round->freezeId), VisitRestoreResult::Restored);
            $answer($check->claimId, new VisitRestore($round->freezeAttemptId, 'other'), VisitRestoreResult::Restored);
            self::assertCount(1, $frames);

            // A lost master reply expires on the original deadline, even when a late reply arrives before the tick.
            $answer($check->claimId, $round, VisitRestoreResult::Restored);
            self::assertCount(2, $frames);
            $expired = $frames[1];
            self::assertSame($check->claimId, $expired->claim->claimId);
            self::assertFalse($expired->claim->requireNewPlace);
            self::assertSame($expired->deadlineAtMs, $retry->getValue($agent));
            $due = TimeHelper::nowMs();
            $retry->setValue($agent, $due);
            new ReflectionProperty(AnalyticsVisitsAgent::class, 'pending')->setValue(
                $agent, new WorkerVisitClaimDTO($expired->claim, $expired->requestId, $due),
            );
            $stale = new VisitClaimOutcomeDTO($type, $check->claimId, $expired->requestId, DeliveryOutcome::Done);
            if ($restored) {
                $deliver($stale);
            }
            $tick();
            $check = $this->takeVisitCheck($round);
            self::assertNotSame($expired->claim->claimId, $check->claimId);
            $deliver($stale);
            self::assertCount(2, $frames);
            if ($changed) {
                self::changePredecessor('epoch');
            }
            $answer($check->claimId, $round, $restored ? VisitRestoreResult::Restored : VisitRestoreResult::Untouched);
            $answer($check->claimId, $round, VisitRestoreResult::Restored);
            self::assertCount(3, $frames);
            $claim = $frames[2];
            self::assertInstanceOf(WorkerVisitClaimDTO::class, $claim);
            self::assertGreaterThan($expired->requestId, $claim->requestId);
            self::assertSame($check->claimId, $claim->claim->claimId);
            self::assertSame(!$restored, $claim->claim->requireNewPlace);
            self::assertEquals($start->placementId, $claim->claim->placementId);
            self::assertSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
            self::assertNull(Hilos::$db->analyticsVisitHeads[1]->restoreAttemptId);
            self::assertNull(Hilos::$db->analyticsVisitHeads[1]->restoreFreezeId);
            $done = new VisitClaimOutcomeDTO($type, $check->claimId, $claim->requestId, DeliveryOutcome::Done);
            $deliver($done);
            $deliver($done);
            $tick();
            self::assertCount(4, $frames);
            self::assertEquals(new WorkerVisitSettledDTO($type, $check->claimId, !$changed), $frames[3]);
            $head = Hilos::$db->analyticsVisitHeads[1];
            self::assertSame(2, $head->ownerEpoch);
            self::assertSame($changed, $head->ownerKey === $first->ownerKey);
            self::assertSame($changed ? 41 : 2, $head->startSequence);
            self::assertSame($changed ? null : $round->freezeAttemptId, $head->restoreAttemptId);
            self::assertSame($changed ? null : $round->freezeId, $head->restoreFreezeId);
        } finally {
            $deliver(new AgentStopDTO($type));
        }
    }

    /** @param bool $newAttempt Whether the next freeze changes the attempt or the generation */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnAcceptedRestoreSurvivesBackupLossButDoesNotCoverTheNextRound(bool $newAttempt): void
    {
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        $type = AnalyticsVisitsAgent::AGENT_TYPE;
        $round = new VisitRestore(str_repeat('b', 32), 'West:07');
        $order = new PlacementId('west', 7, 5);
        $frames = [];
        $worker = $this->visitWorker($frames);
        $deliver = static fn (WorkerDTO $frame) => ExecutionContext::run(new ExecutionFrame(),
            static fn () => $worker->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($frame->toJson())));
        $tick = static fn () => ExecutionContext::run(new ExecutionFrame(agentId: $type), $worker->writer()->onTick(...));
        $answer = static function (BackupVisitCheckSignalData $check, VisitRestoreResult $result) use ($type, $deliver): void {
            new BackupAgent()->sendToAgent(HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED,
                new AnalyticsVisitsRestoreCheckedSignalData($check->claimId, $check->restore, $result));
            $deliver(new DaemonAgentMessageDTO($type, Hilos::$sr->getNextQueuedSignal(), deliveryId: 1, deadlineAtMs: TimeHelper::nowMs() + 5000));
        };
        $confirm = static function (WorkerVisitClaimDTO $request) use ($deliver, $type, &$frames): void {
            $deliver(new VisitClaimOutcomeDTO($type, $request->claim->claimId, $request->requestId, DeliveryOutcome::Done));
            self::assertEquals(new WorkerVisitSettledDTO($type, $request->claim->claimId, true), end($frames));
        };
        try {
            $deliver(new AgentStartDTO($type, [], $order, 41, self::MASTER, $round));
            $tick();
            $check = $this->takeVisitCheck($round);
            $answer($check, VisitRestoreResult::Restored);
            self::assertSame([], Database::sql('SELECT id FROM hilos_analytics_visit_head', index: self::PEER)->rows());
            $confirm($frames[1]);
            $first = Hilos::$db->analyticsVisitHeads[1];
            $deliver(new AgentStopDTO($type));

            // The new host still carries this round after the initiating Backup instance has gone.
            $frames = [];
            $deliver(new AgentStartDTO($type, [], $order, 1, self::NEXT_MASTER, $round));
            $tick();
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertCount(2, $frames);
            self::assertTrue($frames[1]->claim->requireNewPlace);
            self::assertSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
            $confirm($frames[1]);
            self::assertNotSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
            $deliver(new AgentStopDTO($type));

            $frames = [];
            $deliver(new AgentStartDTO($type, [], $order, 2, self::NEXT_MASTER));
            $tick();
            self::assertFalse($frames[1]->claim->requireNewPlace);
            $confirm($frames[1]);
            $deliver(new AgentStopDTO($type));
            $accepted = Database::sql('SELECT * FROM hilos_analytics_visit_head', index: self::PEER)->rows();
            self::assertSame(3, (int)$accepted[0]['owner_epoch']);
            self::assertSame($round->freezeAttemptId, $accepted[0]['restore_attempt_id']);
            self::assertSame($round->freezeId, $accepted[0]['restore_freeze_id']);

            $frames = [];
            $next = $newAttempt ? new VisitRestore(str_repeat('c', 32), $round->freezeId) : new VisitRestore($round->freezeAttemptId, 'west:07');
            $deliver(new AgentStartDTO($type, [], $order, 3, self::NEXT_MASTER, $next));
            $tick();
            $nextCheck = $this->takeVisitCheck($next);
            self::assertNotSame($check->claimId, $nextCheck->claimId);
            $answer($check, VisitRestoreResult::Restored);
            self::assertCount(1, $frames);
            $answer($nextCheck, VisitRestoreResult::Untouched);
            self::assertSame($nextCheck->claimId, $frames[1]->claim->claimId);
            self::assertSame($accepted, Database::sql('SELECT * FROM hilos_analytics_visit_head', index: self::PEER)->rows());
            $confirm($frames[1]);
            $installed = Database::sql('SELECT * FROM hilos_analytics_visit_head', index: self::PEER)->rows()[0];
            self::assertSame(4, (int)$installed['owner_epoch']);
            self::assertSame($next->freezeAttemptId, $installed['restore_attempt_id']);
            self::assertSame($next->freezeId, $installed['restore_freeze_id']);
        } finally {
            $deliver(new AgentStopDTO($type));
        }
    }

    /** The same local frame has no cluster placement. A standalone installation can initialize its empty head. */
    public function testStandaloneRequiresANumberedLocalDispatchAndAnAgent(): void
    {
        $unplaced = new AnalyticsVisitStart(null, 1, self::MASTER);
        $this->assertRefused(static fn () => $unplaced->prepareClaim());
        putenv('CLUSTER_ENABLED=false');
        $this->assertRefused(static fn () => $unplaced->prepareClaim());
        $this->assertRefused(static fn () => new AnalyticsVisitStart(null, null, self::MASTER)->prepareClaim());
        $this->assertRefused(static fn () => new AnalyticsVisitStart(null, 1, null)->prepareClaim());
        ExecutionContext::setCurrentAgentId(null);
        $this->assertRefused(static fn () => new AnalyticsVisitStart(null, 1, self::MASTER)->prepareClaim());
        ExecutionContext::setCurrentAgentId(self::WRITER);
        self::assertArrayNotHasKey(1, Hilos::$db->analyticsVisitHeads);
        $local = self::install(new AnalyticsVisitStart(null, 1, self::MASTER));
        $head = Database::transaction(DatabaseNames::PRIMARY, static fn () => $local->lockForNewAttempt());
        self::assertSame([null, null, null, self::MASTER, 1], [
            $head->leaderNodeId, $head->placementTerm, $head->placementSequence, $head->masterStart, $head->startSequence,
        ]);
    }

    /** Dispatch A1 loses after A2, while a confirmed B1 can start a new scale on the same standalone database. */
    public function testStandaloneRestartsCompareNumbersOnlyWithinOneMaster(): void
    {
        putenv('CLUSTER_ENABLED=false');
        $a2 = self::install(new AnalyticsVisitStart(null, 2, self::MASTER));
        $this->assertRefused(static fn () => self::install(new AnalyticsVisitStart(null, 1, self::MASTER)));
        $this->assertRefused(static fn () => self::install(new AnalyticsVisitStart(null, 2, self::MASTER)));
        self::assertSame($a2->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);

        $b1 = self::install(new AnalyticsVisitStart(null, 1, self::NEXT_MASTER));
        self::assertSame(2, $b1->ownerEpoch);
        self::assertNotSame($a2->ownerKey, $b1->ownerKey);
        self::assertSame(self::NEXT_MASTER, Hilos::$db->analyticsVisitHeads[1]->masterStart);
        $b2 = self::install(new AnalyticsVisitStart(null, 2, self::NEXT_MASTER));
        self::assertSame(3, $b2->ownerEpoch);
        self::assertSame(2, Hilos::$db->analyticsVisitHeads[1]->startSequence);
    }

    /**
     * @param int $term Lower, equal or higher issuing term after a cold start
     * @param bool $legacy Whether the previous head predates launch labels
     */
    #[TestWith([1, false])]
    #[TestWith([7, false])]
    #[TestWith([9, false])]
    #[TestWith([7, true])]
    public function testAColdClusterStartNeedsANewPlacementEvenForAnEqualOrder(int $term, bool $legacy): void
    {
        $first = self::install(new AnalyticsVisitStart(new PlacementId('west', 7, 5), 20, self::MASTER));
        if ($legacy) {
            Database::sql('UPDATE hilos_analytics_visit_head SET master_start = NULL', index: self::PEER);
        }
        $order = new PlacementId('west', $term, 5);
        $ordinary = new AnalyticsVisitStart($order, 1, self::NEXT_MASTER);
        $claim = $ordinary->prepareClaim();
        self::assertTrue($claim->requireNewPlace());
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($ordinary, new VisitAdmissionFixture($claim->claimId)));
        self::assertSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);

        $next = self::install(new AnalyticsVisitStart($order, 2, self::NEXT_MASTER), freshPlace: true);
        $head = Hilos::$db->analyticsVisitHeads[1];
        self::assertSame([$term, self::NEXT_MASTER, 2, $next->ownerKey, 2], [
            $head->placementTerm, $head->masterStart, $head->startSequence, $head->ownerKey, $head->ownerEpoch,
        ]);
        $restart = self::install(new AnalyticsVisitStart($order, 3, self::NEXT_MASTER));
        self::assertSame(3, $restart->ownerEpoch);
    }

    /** A retained order is usable after a confirmed restore, with a new master admission and the same archived predecessor. */
    public function testTheRestoreBoundaryRequiresItsOwnAdmittedClaim(): void
    {
        $order = new PlacementId('west', 7, 5);
        $first = self::install(new AnalyticsVisitStart($order, 20, self::MASTER));
        $round = new VisitRestore(str_repeat('b', 32), 'West:07');
        $restart = new AnalyticsVisitStart($order, 1, self::MASTER, $round);
        $claim = $restart->prepareClaim();
        self::assertSame($first->ownerKey, $claim->previousKey);
        $untouched = new AnalyticsVisitsRestoreCheckedSignalData($claim->claimId, $round, VisitRestoreResult::Untouched);
        $this->assertRefused(static fn () => $claim->requireNewPlace($untouched));
        $check = new AnalyticsVisitsRestoreCheckedSignalData($claim->claimId, $round, VisitRestoreResult::Restored);
        self::assertFalse($claim->requireNewPlace($check));
        $restored = AnalyticsVisitAuthority::acquire($restart, new VisitAdmissionFixture($claim->claimId, restoreCheck: $check));
        self::assertSame(2, $restored->ownerEpoch);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->startSequence);
        self::assertSame($round->freezeAttemptId, Hilos::$db->analyticsVisitHeads[1]->restoreAttemptId);
        self::assertSame($round->freezeId, Hilos::$db->analyticsVisitHeads[1]->restoreFreezeId);

        $repeat = new AnalyticsVisitStart($order, 1, self::MASTER, $round);
        $this->assertRefused(static fn () => self::install($repeat));
        $otherHost = new AnalyticsVisitStart($order, 1, self::NEXT_MASTER, $round);
        $this->assertRefused(static fn () => self::install($otherHost));
        self::assertSame($restored->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
    }

    /** @param string $missing Which part of the current observation's Backup confirmation is missing */
    #[TestWith(['reply'])]
    #[TestWith(['claim'])]
    #[TestWith(['attempt'])]
    #[TestWith(['generation'])]
    #[TestWith(['result'])]
    public function testANewRoundNeedsItsOwnResultAtBothAdmissionChecks(string $missing): void
    {
        $order = new PlacementId('west', 7, 5);
        $first = self::install(new AnalyticsVisitStart($order, 1, self::MASTER));
        $round = new VisitRestore(str_repeat('b', 32), 'West:07');
        $start = new AnalyticsVisitStart($order, 2, self::MASTER, $round);
        $old = $start->prepareClaim();
        $claim = $start->prepareClaim();
        $check = $missing === 'reply' ? null : new AnalyticsVisitsRestoreCheckedSignalData(
            $missing === 'claim' ? $old->claimId : $claim->claimId,
            match ($missing) {
                'attempt' => new VisitRestore(str_repeat('c', 32), $round->freezeId),
                'generation' => new VisitRestore($round->freezeAttemptId, 'west:07'),
                default => $round,
            },
            $missing === 'result' ? VisitRestoreResult::Unknown : VisitRestoreResult::Untouched,
        );
        $this->assertRefused(static fn () => $claim->requireNewPlace($check));
        $admission = new VisitAdmissionFixture($claim->claimId, restoreCheck: $check);
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        $this->assertRefused(static fn () => $start->prepareClaim());
        self::assertSame($first->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
        self::assertNull(Hilos::$db->analyticsVisitHeads[1]->restoreAttemptId);
    }

    /**
     * @param string $change The peer changes one coordinate or removes the row while the worker is waiting
     * @param bool $withRestore Whether the new dispatch repeats an accepted round
     */
    #[TestWith(['epoch'])]
    #[TestWith(['key'])]
    #[TestWith(['removed'])]
    #[TestWith(['restoreAttempt', true])]
    #[TestWith(['restoreFreeze', true])]
    public function testAdmissionCannotFollowAChangedPredecessor(string $change, bool $withRestore = false): void
    {
        $order = new PlacementId('west', 1, 1);
        $round = $withRestore ? new VisitRestore(str_repeat('b', 32), 'West:07') : null;
        $initial = new AnalyticsVisitStart($order, 1, self::MASTER, $round);
        $request = $initial->prepareClaim();
        $check = $round === null ? null : new AnalyticsVisitsRestoreCheckedSignalData($request->claimId, $round, VisitRestoreResult::Restored);
        $first = AnalyticsVisitAuthority::acquire($initial, new VisitAdmissionFixture($request->claimId, restoreCheck: $check));
        $start = new AnalyticsVisitStart($order, 2, self::MASTER, $round);
        $claim = $start->prepareClaim();
        self::assertSame([$first->ownerKey, 1], [$claim->previousKey, $claim->previousEpoch]);
        self::assertEquals($round, $claim->previousRestore);
        self::assertNull($claim->restoreToCheck);
        self::assertFalse(Database::hasOpenTransactions());
        $admission = new VisitAdmissionFixture($claim->claimId);
        self::changePredecessor($change);
        $before = Database::sql('SELECT * FROM hilos_analytics_visit_head', index: self::PEER)->rows();
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame($before, Database::sql('SELECT * FROM hilos_analytics_visit_head FOR UPDATE NOWAIT', index: self::PEER)->rows());
        $this->assertRefused(static fn () => $start->prepareClaim());
    }

    /** A reply delivered outside the agent callback cannot write or be replayed after the callback resumes. */
    public function testTheAdmissionMustReturnToAnAgentContext(): void
    {
        $start = new AnalyticsVisitStart(new PlacementId('west', 7, 5), 1, self::MASTER);
        $admission = new VisitAdmissionFixture($start->prepareClaim()->claimId);
        self::assertArrayNotHasKey(1, Hilos::$db->analyticsVisitHeads);
        ExecutionContext::setCurrentAgentId(null);
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        ExecutionContext::setCurrentAgentId(self::WRITER);
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $admission));
        self::assertArrayNotHasKey(1, Hilos::$db->analyticsVisitHeads);
    }

    /** A new request retires its previous id. The current answer installs once. */
    public function testOnlyOnePendingAnswerCanInstallAndOnlyOnce(): void
    {
        $order = new PlacementId('west', 7, 5);
        $start = new AnalyticsVisitStart($order, 1, self::MASTER);
        Database::transaction(DatabaseNames::PRIMARY, function () use ($start): void {
            $this->assertRefused(static fn () => $start->prepareClaim());
        });
        $first = $start->prepareClaim();
        $pending = $start->prepareClaim();
        self::assertNotSame($first->claimId, $pending->claimId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $pending->claimId);
        $late = new VisitAdmissionFixture($first->claimId);
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $late));
        self::assertArrayNotHasKey(1, Hilos::$db->analyticsVisitHeads);
        $current = new VisitAdmissionFixture($pending->claimId);
        $owner = AnalyticsVisitAuthority::acquire($start, $current);
        $this->assertRefused(static fn () => AnalyticsVisitAuthority::acquire($start, $current));
        $this->assertRefused(static fn () => $start->prepareClaim());
        self::assertSame($owner->ownerKey, Hilos::$db->analyticsVisitHeads[1]->ownerKey);
        self::assertSame(1, Hilos::$db->analyticsVisitHeads[1]->ownerEpoch);
    }

    /**
     * @param list<?int> $primary Generation, moment, accepted input, input on its marker and losses the writer's side sees
     * @param ?list<?int> $peer The same on the other side, null when both must see one publication
     */
    private static function assertBoundaries(array $primary, ?array $peer = null): void
    {
        foreach ([DatabaseConnectionDefaults::PRIMARY_INDEX => $primary, self::PEER => $peer ?? $primary] as $index => $expected) {
            $row = Database::sql('SELECT h.published_generation, h.covered_through_ts, h.through_input_id, m.observed_input_id, h.through_loss_id
                FROM hilos_analytics_visit_head h
                JOIN hilos_analytics_visit_snapshot m ON m.browser_session_id IS NULL AND m.from_generation = h.published_generation',
                index: $index)->row();
            self::assertSame($expected, array_map(
                static fn (mixed $value): ?int => $value === null ? null : (int)$value, array_values($row ?? []),
            ), "Connection {$index}");
        }
    }

    /** A competing transaction must be unable to take the row even before an UPDATE is issued. */
    public static function assertHeadLocked(): void
    {
        Database::transactionStart(self::PEER);
        try {
            Database::sql('SELECT id FROM hilos_analytics_visit_head WHERE id = 1 FOR UPDATE NOWAIT', index: self::PEER);
            self::fail('The second connection acquired the head before commit');
        } catch (DatabaseRuntimeException $failure) {
            self::assertSame(1205, $failure->getMysqlErrorCode());
        } finally {
            Database::transactionRollback(self::PEER);
        }
    }

    /**
     * @param int $snapshotId Session version to check
     * @param int $start Proven opening
     * @param int $end Exact disconnect
     */
    private static function assertClosedIntervals(int $snapshotId, int $start, int $end): void
    {
        $rows = [];
        foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($snapshotId) as $slice) {
            $rows[] = array_values($slice->toArray(withId: false));
        }
        self::assertSame([
            [$snapshotId, 1, $start, $start, $end, 'unknown', 'open', null, null, null, false],
            [$snapshotId, 1, $start, $end, null, 'unknown', 'closed', $end, null, null, false],
        ], $rows);
    }

    /**
     * @param AnalyticsVisitsAgent $agent Admitted worker instance
     * @param Closure(): void $tick One worker tick under its own execution frame
     */
    private function finishWorkerPass(AnalyticsVisitsAgent $agent, Closure $tick): void
    {
        $pass = new ReflectionProperty($agent, 'pass');
        $original = $pass->getValue($agent);
        self::assertInstanceOf(AnalyticsVisitPublisher::class, $original);
        for ($i = 0; $i < 30; ++$i) {
            $tick();
            self::assertFalse(Database::hasOpenTransactions());
            if ($pass->getValue($agent) === null) {
                return;
            }
            self::assertSame($original, $pass->getValue($agent));
        }
        self::fail('The small publication did not finish');
    }

    /**
     * @param list<WorkerDTO> $frames Lifecycle and admission reports from the original IPC
     * @return VisitAdmissionWorker Real manager with a recording daemon connection
     */
    private function visitWorker(array &$frames): VisitAdmissionWorker
    {
        $client = $this->createStub(WorkerDaemonClient::class);
        $client->method('getSocket')->willReturn(new stdClass());
        $client->method('isConnected')->willReturn(true);
        $client->method('send')->willReturnCallback(static function (WorkerDTO|array $frame) use (&$frames): void {
            $message = WorkerDTO::factoryWorkerDTO(WorkerDaemonClient::encodeLine($frame));
            if ($message instanceof WorkerAgentStartedDTO || $message instanceof WorkerVisitClaimDTO || $message instanceof WorkerVisitSettledDTO) {
                $frames[] = $message;
            }
        });
        $worker = new VisitAdmissionWorker(1);
        $link = new ReflectionProperty(WorkerManager::class, 'daemonClient');
        $link->setValue($worker, $client);
        return $worker;
    }

    /**
     * @param VisitRestore $round Expected freeze on the worker
     * @return BackupVisitCheckSignalData Only check in the worker queue
     */
    private function takeVisitCheck(VisitRestore $round): BackupVisitCheckSignalData
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $signal);
        self::assertSame(HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK, $signal->signalName->getName());
        $check = SignalDTO::fromArray($signal->toArray())->data->data;
        self::assertInstanceOf(BackupVisitCheckSignalData::class, $check);
        self::assertEquals($round, $check->restore);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        return $check;
    }

    /** @param string $change Peer write between two observations of the owner */
    private static function changePredecessor(string $change): void
    {
        Database::sql(match ($change) {
            'epoch' => 'UPDATE hilos_analytics_visit_head SET owner_epoch = 2',
            'key' => "UPDATE hilos_analytics_visit_head SET owner_key = REPEAT('ab', 16)",
            'restoreAttempt' => "UPDATE hilos_analytics_visit_head SET restore_attempt_id = REPEAT('c', 32)",
            'restoreFreeze' => "UPDATE hilos_analytics_visit_head SET restore_freeze_id = 'west:07'",
            'removed' => 'DELETE FROM hilos_analytics_visit_head',
        }, index: self::PEER);
    }

    /**
     * @param Closure $operation Ordinary step whose start or work no longer applies
     * @return WriteNotAllowedException Refusal with its original cause, if any
     */
    private function assertRefused(Closure $operation): WriteNotAllowedException
    {
        try {
            $operation();
            self::fail('The superseded or unbound writer was accepted');
        } catch (WriteNotAllowedException $failure) {
            self::assertStringContainsString('visit', $failure->getMessage());
            return $failure;
        }
    }
}

/** Observe both sides of the real insert at the existing collection action. */
final class VisitObservedInsertActions extends AnalyticsVisitHeadsActions
{
    public ?Closure $beforeInsert = null;
    public ?Closure $afterInsert = null;
    public int $inserts = 0;

    /** @param AnalyticsVisitAuthority $owner First candidate on the primary connection */
    public function initialize(AnalyticsVisitAuthority $owner): void
    {
        ++$this->inserts;
        if ($this->beforeInsert !== null) {
            ($this->beforeInsert)();
        }
        parent::initialize($owner);
        if ($this->afterInsert !== null) {
            ($this->afterInsert)();
        }
    }
}

/** Interrupt the update between its write and the enclosing transaction's commit. */
final class VisitInterruptedTransferActions extends AnalyticsVisitHeadActions
{
    /** @param AnalyticsVisitAuthority $owner Successor chosen under the lock */
    public function transferTo(AnalyticsVisitAuthority $owner): void
    {
        AnalyticsVisitHandoverIntegrationTest::assertHeadLocked();
        parent::transferTo($owner);
        throw new RuntimeException('Visit transfer interrupted');
    }
}

/** Uses the regular factory and worker startup sequence with a controlled IPC. */
final class VisitAdmissionWorker extends WorkerManager
{
    /** @return AnalyticsVisitsAgent Instance created for the received dispatch */
    public function writer(): AnalyticsVisitsAgent
    {
        return $this->agentManager->getAgent(AnalyticsVisitsAgent::AGENT_TYPE);
    }

    /** @return SignalRouter Router belonging to this worker */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManager Manager using the integration topology */
    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            /**
             * @param string $agentType Type requested by the master
             * @param ?string $agentIndex Index from the dispatch
             * @return AgentInterface Fresh worker instance
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return TopologyAgentFactory::createWorker(AnalyticsVisitHandoverHilos::class, $agentType, $agentIndex);
            }
        };
    }
}

/** Simulate loss of the reply after a real switch and commit. */
final class VisitLostSwitchActions extends AnalyticsVisitHeadActions
{
    public static ?Closure $afterWrite = null;

    /**
     * @param int $cutoffId Last mark
     * @param ?int $coveredThroughTs Proven coverage
     * @param int $throughLossId Last loss counted by the pass, zero without any
     */
    public function publish(int $cutoffId, ?int $coveredThroughTs, int $throughLossId): void
    {
        parent::publish($cutoffId, $coveredThroughTs, $throughLossId);
        (self::$afterWrite)();
    }

    /** Observe the unchanged publication at the same commit boundary. */
    public function keepPublication(): void
    {
        parent::keepPublication();
        (self::$afterWrite)();
    }
}
