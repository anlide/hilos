<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Cluster\NodeRole;
use Hilos\Core\Analytics\AnalyticsJournalNodeProgress;
use Hilos\Core\Analytics\AnalyticsJournalProgress;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossCount;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Logger;

/**
 * The cluster's analytics writer (HIL-1154), driven by the frames it would get from a journal agent.
 *
 * The clock is handed in: every case sends the writer's tick and the portions it reads at chosen
 * moments, and reads what the writer queued in answer. The cases of the proven moment (HIL-2845)
 * read it the way the visits will, from the database and the node register.
 */
final class AnalyticsWriterAgentIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const int T0 = 1_800_000_000_000;

    private const string FILE = '000000000001-0123456789abcdef.jsonl';

    private const string SECOND_FILE = '000000000002-0123456789abcdef.jsonl';

    private const string WORKER_KEY = '0123456789abcdef0123456789abcdef';

    private const int HOUR_MS = 3_600_000;

    private const int NINE = self::T0;

    private const int TEN = self::NINE + self::HOUR_MS;

    private const int ELEVEN = self::TEN + self::HOUR_MS;

    private const int TWELVE = self::ELEVEN + self::HOUR_MS;

    private string $logDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        // An agent writes its lines into a stream beside the process log, so the case reads the directory.
        $this->logDir = sys_get_temp_dir() . '/hilos-analytics-writer-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);
        Logger::setLogFile($this->logDir . '/daemon.log');
        Hilos::$sr = new SignalRouter();
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $this->mountNodes([HilosClusterNode::STANDALONE_NODE_ID => true]);
    }

    protected function tearDown(): void
    {
        Hilos::$sr = null;
        RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
        Hilos::$rt = null;
        Logger::resetLogFile();
        foreach (array_diff((array)scandir($this->logDir), ['.', '..']) as $entry) {
            unlink($this->logDir . '/' . $entry);
        }
        rmdir($this->logDir);

        parent::tearDown();
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAnEmptyNodeSleepsUntilAReadyNotice(): void
    {
        $writer = $this->startedWriter();

        $writer->step(self::T0);
        $this->assertRead('', 0);

        $writer->applyPortion($this->noReadyFile(), self::T0 + 10);
        $writer->step(self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $this->assertNothingSent();

        $writer->applyReady(new AnalyticsJournalReadySignalData(HilosClusterNode::STANDALONE_NODE_ID), self::T0);
        $writer->step(self::T0);
        $this->assertRead('', 0);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testPortionsAddUpToTheFileWhichIsLoadedAndConfirmed(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);

        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0)),
            $this->line(AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::T0)),
        ], false), self::T0);
        $this->assertRead(self::FILE, 50);
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));

        $writer->applyPortion($this->portion(self::FILE, 50, 90, [
            $this->line(AnalyticsJournalRecord::workerSessionStop(self::WORKER_KEY, self::T0 + 5)),
        ], true), self::T0);

        $this->assertLoaded(self::FILE);
        $this->assertSame(
            [[(string)(self::T0 + 5)]],
            $this->rows('SELECT `stopped_ts` FROM `hilos_analytics_worker_session`'),
        );

        // The next file is asked for at once, without waiting out the poll interval.
        $writer->step(self::T0 + 1);
        $this->assertRead('', 0);
    }

    /**
     * @throws HilosException When a file cannot be loaded
     */
    public function testOversizedLineCountsAccumulateAcrossPortionsOfOneFile(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0)),
        ], false, passedOver: 1), self::T0);
        $this->assertRead(self::FILE, 50);
        $writer->applyPortion($this->portion(self::FILE, 50, 90, [
            $this->line(AnalyticsJournalRecord::journalEnd(0, self::T0 + 10)),
        ], true, passedOver: 2), self::T0);
        $this->assertLoaded(self::FILE);

        $this->assertSame([['line_too_long', '3', (string)self::T0, (string)(self::T0 + 10)]], $this->rows(
            'SELECT `reason`, `event_count`, `from_ts`, `to_ts` FROM `hilos_analytics_loss`',
        ));
    }

    /**
     * @throws HilosException When a file cannot be loaded
     */
    public function testAbandonedReadDoesNotCarryItsSkippedLineCountIntoTheNextFile(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0)),
        ], false, passedOver: 2), self::T0);
        $this->assertRead(self::FILE, 50);
        $writer->applyPortion(
            new AnalyticsJournalPortionSignalData(HilosClusterNode::STANDALONE_NODE_ID, self::FILE, 50, 50, [], false, true),
            self::T0,
        );

        $writer->step(self::T0 + 1);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::SECOND_FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0 + 1)),
        ], true, passedOver: 1), self::T0 + 1);
        $this->assertLoaded(self::SECOND_FILE);
        $this->assertSame([['line_too_long', '1']], $this->rows(
            'SELECT `reason`, `event_count` FROM `hilos_analytics_loss`',
        ));
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAFileLoadedBeforeIsOnlyConfirmedAgain(): void
    {
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_file` (`node_id`, `file_name`, `record_count`, `loaded_ts`) VALUES (?, ?, 1, ?)',
            [HilosClusterNode::STANDALONE_NODE_ID, self::FILE, self::T0],
        );
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);

        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::T0)),
        ], true), self::T0);

        $this->assertLoaded(self::FILE);
        $this->assertSame([['0']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));
    }

    public function testOnlyNewWorkWakesVisitsAfterConfirmationEvenIfTheNoticeCannotBeQueued(): void
    {
        Hilos::$sr = $router = new class extends SignalRouter {
            public bool $refuseNotice = false;
            public bool $insideTransaction = false;

            public function queueSignal(
                SignalSourceInterface $signalSource,
                SignalTypeInterface $signalType,
                SignalNameInterface $signalName,
                SignalDataInterface $signalData,
            ): void {
                if ($signalName->getName() === HilosSignalConstants::ANALYTICS_VISITS_CHANGED) {
                    $this->insideTransaction = Database::hasOpenTransactions();
                    if ($this->refuseNotice) {
                        throw new InvalidArgumentException('Cannot queue test notice');
                    }
                }
                parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
            }
        };
        $writer = $this->startedWriter();
        $lastId = 0;
        foreach ([self::FILE, self::SECOND_FILE] as $file) {
            $lines = [
                $this->line(AnalyticsJournalRecord::wsConnectionAttach($file, 'one', null, null, self::T0)),
                $this->line(AnalyticsJournalRecord::wsConnectionAttach('other-' . $file, 'two', null, null, self::T0)),
            ];
            $writer->step(self::T0);
            $this->assertRead('', 0);
            $writer->applyPortion($this->portion($file, 0, 90, $lines, true), self::T0);
            $receipt = $this->nextFrame(HilosSignalConstants::ANALYTICS_JOURNAL_LOADED);
            self::assertSame($file, $receipt->file);
            $id = AnalyticsVisitInput::latestId();
            self::assertGreaterThan($lastId, $id);
            self::assertFalse($router->insideTransaction);
            if ($router->refuseNotice) {
                self::assertSame(1, substr_count($this->agentLog(), 'Cannot queue test notice'));
            } else {
                $notice = $this->nextFrame(HilosSignalConstants::ANALYTICS_VISITS_CHANGED);
                self::assertInstanceOf(AnalyticsVisitsChangedSignalData::class, $notice);
                self::assertSame($id, $notice->inputId);
            }
            $this->assertNothingSent();
            $writer->step(self::T0);
            $this->assertRead('', 0);
            $writer->applyPortion($this->portion($file, 0, 90, $lines, true), self::T0);
            $this->assertLoaded($file);
            self::assertSame($id, AnalyticsVisitInput::latestId());
            $lastId = $id;
            $router->refuseNotice = true;
        }
        self::assertSame([['2']], $this->rows('SELECT COUNT(*) FROM hilos_analytics_journal_file'));
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testADatabaseFailurePausesAndTheSameFileComesFirstAfterwards(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $lines = [$this->line(AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::T0))];

        Database::sql('RENAME TABLE `hilos_analytics_journal_file` TO `hilos_analytics_journal_file_away`');
        try {
            $writer->applyPortion($this->portion(self::FILE, 0, 50, $lines, true), self::T0);
        } finally {
            Database::sql('RENAME TABLE `hilos_analytics_journal_file_away` TO `hilos_analytics_journal_file`');
        }
        $this->assertNothingSent();
        $this->assertStringContainsString('loading ' . self::FILE . ' failed', $this->agentLog());

        $writer->step(self::T0 + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();

        $writer->step(self::T0 + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertRead(self::FILE, 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, $lines, true), self::T0 + AnalyticsWriterAgent::RETRY_MIN_MS);

        $this->assertLoaded(self::FILE);
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_worker_session`'));
        $this->assertStringContainsString('takes files again', $this->agentLog());
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAFileThatIsGoneLeavesTheWriterFree(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0)),
        ], false), self::T0);
        $this->assertRead(self::FILE, 50);

        $writer->applyPortion(
            new AnalyticsJournalPortionSignalData(HilosClusterNode::STANDALONE_NODE_ID, self::FILE, 50, 50, [], false, true),
            self::T0,
        );

        $this->assertNothingSent();
        $writer->step(self::T0 + 1);
        $this->assertRead('', 0);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testASilenceOfTenSecondsKeepsTheNodeWaitingAndDropsALateAnswer(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, self::T0)),
        ], false), self::T0);
        $this->assertRead(self::FILE, 50);

        $writer->step(self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS - 1);
        $this->assertNothingSent();
        $writer->step(self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $this->assertRead('', 0);

        // An answer to some other file or offset is not the one asked for.
        $writer->applyPortion($this->portion(self::SECOND_FILE, 50, 60, [], true), self::T0);
        $writer->applyPortion($this->portion(self::FILE, 50, 60, [], false), self::T0);
        $this->assertNothingSent();
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testTwoNodesAreReadInRoundsAndMarkedUnderTheirOwnIds(): void
    {
        $this->publishMembership(HilosClusterNode::STANDALONE_NODE_ID, false, 2.0);
        $this->publishMembership('a', true, 1.0);
        $this->publishMembership('b', true, 1.0);
        $this->publishMembership('c', false, 1.0);
        $writer = $this->startedWriter();

        $writer->step(self::T0);
        $this->assertRead('', 0, 'a');
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal('a', self::T0)),
        ], true, 'a'), self::T0);
        $this->assertLoaded(self::FILE, 'a');

        $writer->step(self::T0 + 1);
        $this->assertRead('', 0, 'b');
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal('b', self::T0)),
        ], true, 'b'), self::T0 + 1);
        $this->assertLoaded(self::FILE, 'b');

        $writer->step(self::T0 + 2);
        $this->assertRead('', 0, 'a');
        $this->assertSame(
            [['a', self::FILE], ['b', self::FILE]],
            $this->rows('SELECT `node_id`, `file_name` FROM `hilos_analytics_journal_file` ORDER BY `node_id`'),
        );
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAnOfflineNodeDropsItsReadAndRestartsFromZeroOnReturn(): void
    {
        $this->publishMembership(HilosClusterNode::STANDALONE_NODE_ID, false, 2.0);
        $this->publishMembership('a', true, 1.0);
        $this->publishMembership('b', true, 1.0);
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0, 'a');
        $writer->applyPortion($this->portion(self::FILE, 0, 50, ['first'], false, 'a'), self::T0);
        $this->assertRead(self::FILE, 50, 'a');

        $this->publishMembership('a', false, 2.0);
        $writer->step(self::T0 + 1);
        $this->assertRead('', 0, 'b');
        $writer->applyPortion($this->portion(self::FILE, 50, 100, ['late'], true, 'a'), self::T0 + 1);
        $this->assertNothingSent();

        $writer->applyPortion($this->noReadyFile('b'), self::T0 + 2);
        $this->publishMembership('a', true, 3.0);
        $writer->step(self::T0 + 3);
        $this->assertRead('', 0, 'a');
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testSilenceLetsAnotherNodeProceedAndRecoveryIsLoggedOnce(): void
    {
        $this->publishMembership(HilosClusterNode::STANDALONE_NODE_ID, false, 2.0);
        $this->publishMembership('a', true, 1.0);
        $this->publishMembership('b', true, 1.0);
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0, 'a');

        $writer->step(self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $this->assertRead('', 0, 'b');
        $this->assertSame(1, substr_count($this->agentLog(), 'node a does not answer'));
        $writer->applyPortion($this->noReadyFile('b'), self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $writer->step(self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS + 1);
        $this->assertRead('', 0, 'a');
        $writer->applyPortion($this->noReadyFile('a'), self::T0 + AnalyticsWriterAgent::READ_TIMEOUT_MS + 2);
        $this->assertSame(1, substr_count($this->agentLog(), 'node a answers again'));
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testReadyWhileReadingRepeatsTheSameRequest(): void
    {
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, ['first'], false), self::T0);
        $this->assertRead(self::FILE, 50);

        $writer->applyReady(new AnalyticsJournalReadySignalData(HilosClusterNode::STANDALONE_NODE_ID), self::T0 + 1);
        $this->assertRead(self::FILE, 50);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testDatabaseFailurePausesOnlyTheFileNodesQueue(): void
    {
        $this->publishMembership(HilosClusterNode::STANDALONE_NODE_ID, false, 2.0);
        $this->publishMembership('a', true, 1.0);
        $this->publishMembership('b', true, 1.0);
        $writer = $this->startedWriter();
        $writer->step(self::T0);
        $this->assertRead('', 0, 'a');

        Database::sql('RENAME TABLE `hilos_analytics_journal_file` TO `hilos_analytics_journal_file_away`');
        try {
            $writer->applyPortion($this->portion(self::FILE, 0, 50, [
                $this->line(AnalyticsJournalRecord::journal('a', self::T0)),
            ], true, 'a'), self::T0);
        } finally {
            Database::sql('RENAME TABLE `hilos_analytics_journal_file_away` TO `hilos_analytics_journal_file`');
        }

        $writer->step(self::T0 + 1);
        $this->assertRead('', 0, 'b');
        $writer->applyPortion($this->noReadyFile('b'), self::T0 + 1);
        $writer->step(self::T0 + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();
        $writer->step(self::T0 + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertRead(self::FILE, 0, 'a');
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testTheSharedMomentIsTheLeastProvenOneWhicheverNodeLoadsFirst(): void
    {
        $this->mountNodes(['a' => true, 'b' => true]);
        $writer = $this->startedWriter();

        $keyA = $this->readQuietNode($writer, 'a', self::NINE);
        $this->report($writer, 'a', $keyA, self::NINE, true, self::NINE + 5);
        $this->assertNull(AnalyticsJournalProgress::capture()->coveredThroughTs);
        $keyB = $this->readQuietNode($writer, 'b', self::NINE);
        $this->assertNotSame($keyA, $keyB);
        $this->report($writer, 'b', $keyB, self::NINE, true, self::NINE + 5);
        $this->assertSame(self::NINE, AnalyticsJournalProgress::capture()->coveredThroughTs);

        // The file of a reaches past noon and is loaded while the older one of b still waits.
        $writer->applyReady(new AnalyticsJournalReadySignalData('a'), self::TWELVE);
        $writer->applyReady(new AnalyticsJournalReadySignalData('b'), self::TWELVE);
        $this->loadNextFile($writer, 'a', self::FILE, $keyA, self::TWELVE);
        $this->report($writer, 'a', $keyA, self::TWELVE, false, self::TWELVE);
        $this->assertSame(self::NINE, AnalyticsJournalProgress::capture()->coveredThroughTs);

        $this->loadNextFile($writer, 'b', self::FILE, $keyB, self::TWELVE);
        $this->report($writer, 'b', $keyB, self::TEN, false, self::TWELVE + 1);
        $progress = Database::readSnapshot(DatabaseNames::PRIMARY, AnalyticsJournalProgress::capture(...));
        $this->assertSame(self::TEN, $progress->coveredThroughTs);
        $this->assertEquals([
            new AnalyticsJournalNodeProgress('a', true, self::TWELVE, self::TWELVE, false, null),
            new AnalyticsJournalNodeProgress('b', true, self::TEN, self::TWELVE + 1, false, null),
        ], $progress->nodes);
        $this->assertSame(0, $progress->nodes[0]->lagMs(self::TWELVE));
        $this->assertSame(2 * self::HOUR_MS, $progress->nodes[1]->lagMs(self::TWELVE));

        $this->report($writer, 'b', $keyB, self::ELEVEN, true, self::TWELVE + 2);
        $this->assertSame(self::ELEVEN, AnalyticsJournalProgress::capture()->coveredThroughTs);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAnUnknownNodeHidesTheSharedMomentAndAnUnreachableOneHoldsItUntilItReturns(): void
    {
        $this->mountNodes(['a' => true, 'b' => false]);
        $writer = $this->startedWriter();
        $keyA = $this->readQuietNode($writer, 'a', self::TEN);
        $this->report($writer, 'a', $keyA, self::TEN, true, self::TEN);
        $progress = AnalyticsJournalProgress::capture();
        $this->assertNull($progress->coveredThroughTs);
        $this->assertEquals(new AnalyticsJournalNodeProgress('b', false, null, null, null, null), $progress->nodes[1]);
        $this->assertNull($progress->nodes[1]->lagMs(self::TWELVE));
        $keyWhileAway = $this->storedKey('b');

        $this->publishMembership('b', true, 2.0);
        $keyB = $this->readQuietNode($writer, 'b', self::TEN);
        $this->assertNotSame($keyWhileAway, $keyB);
        $this->report($writer, 'b', $keyB, self::TEN, true, self::TEN);
        $this->assertSame(self::TEN, AnalyticsJournalProgress::capture()->coveredThroughTs);

        $this->publishMembership('b', false, 3.0);
        $writer->step(self::TWELVE);
        $this->report($writer, 'a', $keyA, self::TWELVE, true, self::TWELVE);
        $progress = AnalyticsJournalProgress::capture();
        $this->assertSame(self::TEN, $progress->coveredThroughTs);
        $this->assertFalse($progress->nodes[1]->online);
        $this->assertSame(self::TEN, $progress->nodes[1]->coveredThroughTs);

        // It comes back while its fresh key cannot be written: its files are read, its reports are not taken.
        $this->publishMembership('b', true, 4.0);
        $this->withoutProgressTable(function () use ($writer): void {
            $writer->step(self::TWELVE);
        });
        $this->assertNull($this->nextRead('b')->watchKey);
        $writer->applyPortion($this->noReadyFile('b'), self::TWELVE);
        $this->report($writer, 'b', $keyB, self::ELEVEN, true, self::TWELVE);
        $this->assertSame(self::TEN, AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->assertSame(1, substr_count($this->agentLog(), 'the progress of the journals is not stored'));

        $writer->step(self::TWELVE + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNull($this->nextRead('b')->watchKey);
        $writer->applyPortion($this->noReadyFile('b'), self::TWELVE + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $keyAfterReturn = $this->readQuietNode($writer, 'b', self::TWELVE + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertNotSame($keyB, $keyAfterReturn);
        $this->report($writer, 'b', $keyAfterReturn, self::ELEVEN, true, self::TWELVE + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertSame(self::ELEVEN, AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->assertStringContainsString('the progress of the journals is stored again', $this->agentLog());

        // Neither a node that left the register nor a register that names nobody stands for a proof.
        $this->mountNodes(['a' => true]);
        $progress = AnalyticsJournalProgress::capture();
        $this->assertSame(self::ELEVEN, $progress->coveredThroughTs);
        $this->assertFalse($progress->nodes[1]->online);
        $this->mountNodes([]);
        $this->assertNull(AnalyticsJournalProgress::capture()->coveredThroughTs);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAFailedLoadALostProofAndALateReportMoveNothing(): void
    {
        $node = HilosClusterNode::STANDALONE_NODE_ID;
        $writer = $this->startedWriter();
        $writer->step(self::NINE);
        $key = (string)$this->nextRead($node)->watchKey;
        $lines = [$this->line(AnalyticsJournalRecord::workerSession(self::WORKER_KEY, 1, false, self::NINE))];

        // Rolled back: no receipt, and no report is taken while the file has not been loaded.
        $this->withoutTable('hilos_analytics_journal_file', function () use ($writer, $lines): void {
            $writer->applyPortion($this->portion(self::FILE, 0, 50, $lines, true), self::NINE);
        });
        $this->assertNothingSent();
        $this->report($writer, $node, $key, self::NINE, false, self::NINE);
        $this->assertNull(AnalyticsJournalProgress::capture()->coveredThroughTs);

        $retryAt = self::NINE + AnalyticsWriterAgent::RETRY_MIN_MS;
        $writer->step($retryAt);
        $this->assertRead(self::FILE, 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, $lines, true), $retryAt);
        $this->assertSame($key, $this->nextReceipt()->watchKey);

        // The confirmation was lost on its way: the same file is only confirmed again, under the same key.
        $writer->step($retryAt);
        $this->assertRead('', 0);
        $writer->applyPortion($this->portion(self::FILE, 0, 50, $lines, true), $retryAt);
        $this->assertSame($key, $this->nextReceipt()->watchKey);
        $this->assertSame([['1']], $this->rows('SELECT COUNT(*) FROM `hilos_analytics_journal_file`'));

        // A proof that could not be stored is not remembered, and during the pause none is tried.
        $this->withoutProgressTable(function () use ($writer, $node, $key, $retryAt): void {
            $this->report($writer, $node, $key, self::TEN, false, $retryAt);
        });
        $this->report($writer, $node, $key, self::TEN, false, $retryAt + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNull(AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->report($writer, $node, $key, self::TEN, false, self::TEN);
        $this->assertProven($node, self::TEN, self::TEN, false);

        // A repeat and a late report of the same exchange leave the proof with its own moment.
        $this->report($writer, $node, $key, self::TEN, true, self::ELEVEN);
        $this->report($writer, $node, $key, self::NINE, true, self::ELEVEN);
        $this->assertProven($node, self::TEN, self::TEN, false);

        // One of another exchange asks for the node again, and the outstanding read keeps its deadline.
        $writer->step(self::ELEVEN);
        $this->assertRead('', 0);
        $this->report($writer, $node, self::WORKER_KEY, self::TWELVE, true, self::ELEVEN + 1);
        $this->assertNothingSent();
        $writer->step(self::ELEVEN + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $this->assertSame($key, $this->nextRead($node)->watchKey);
        $writer->applyPortion($this->noReadyFile(), self::ELEVEN + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $writer->step(self::TWELVE);
        $this->assertNothingSent();
        $this->report($writer, $node, self::WORKER_KEY, self::TWELVE, true, self::TWELVE);
        $this->assertSame($key, $this->readQuietNode($writer, $node, self::TWELVE));

        // Another writer took the node over: the former one moves nothing with the key it still holds.
        $successor = $this->startedWriter();
        $successorKey = $this->readQuietNode($successor, $node, self::TWELVE);
        $this->assertNotSame($key, $successorKey);
        $this->report($writer, $node, $key, self::TWELVE, true, self::TWELVE);
        $this->assertProven($node, self::TEN, self::TEN, false);
        $this->assertSame($key, $this->readQuietNode($writer, $node, self::TWELVE));
        $this->assertSame($successorKey, $this->storedKey($node));
        $this->report($successor, $node, $successorKey, self::TWELVE, true, self::TWELVE);
        $this->assertProven($node, self::TWELVE, self::TWELVE, true);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAFileThatVanishedWithoutAReceiptHoldsTheProofThroughARestartUntilItIsLoaded(): void
    {
        $node = HilosClusterNode::STANDALONE_NODE_ID;
        $writer = $this->startedWriter();
        $key = $this->readQuietNode($writer, $node, self::NINE);
        $this->report($writer, $node, $key, self::NINE, true, self::NINE);

        $this->loseFile($writer, self::FILE, self::NINE);
        $this->report($writer, $node, $key, self::TEN, false, self::NINE);
        $this->assertProven($node, self::NINE, self::NINE, true, self::FILE);

        // The loading goes on, the proof stands.
        $this->loadNextFile($writer, $node, self::SECOND_FILE, $key, self::NINE);
        $writer->step(self::NINE);
        $this->assertRead('', 0);
        $writer->applyPortion($this->noReadyFile(), self::NINE);
        $this->report($writer, $node, $key, self::TEN, false, self::NINE);
        $this->assertProven($node, self::NINE, self::NINE, true, self::FILE);

        // The missing file is looked for after five seconds, then after ten, and no sooner when the journal stays silent about it.
        $writer->step(self::NINE + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();
        $writer->step(self::NINE + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertRead(self::FILE, 0);
        $writer->applyPortion($this->goneFile(self::FILE, 0), self::NINE + AnalyticsWriterAgent::RETRY_MIN_MS);
        $writer->step(self::NINE + 3 * AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();
        $writer->step(self::NINE + 3 * AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertRead(self::FILE, 0);
        $writer->step(self::NINE + 3 * AnalyticsWriterAgent::RETRY_MIN_MS + AnalyticsWriterAgent::READ_TIMEOUT_MS);
        $this->assertNothingSent();

        // The next writer learns of the gap from the database.
        $successor = $this->startedWriter();
        $successor->step(self::TEN);
        $read = $this->nextRead($node);
        $this->assertSame(self::FILE, $read->file);
        $successorKey = (string)$read->watchKey;
        $this->assertNotSame($key, $successorKey);
        $successor->applyPortion($this->goneFile(self::FILE, 0), self::TEN);
        $this->assertSame($successorKey, $this->readQuietNode($successor, $node, self::TEN));
        $this->report($successor, $node, $successorKey, self::TEN, true, self::TEN);
        $this->assertProven($node, self::NINE, self::NINE, true, self::FILE);
        $this->assertSame(1, substr_count($this->agentLog(), self::FILE . ' of node ' . $node . ' vanished without a receipt'));

        // The file is there again and is loaded, but the database cannot close the gap yet.
        $successor->step(self::ELEVEN);
        $this->assertRead(self::FILE, 0);
        $this->withoutProgressTable(function () use ($successor, $node): void {
            $successor->applyPortion($this->portion(self::FILE, 0, 50, [
                $this->line(AnalyticsJournalRecord::journal($node, self::NINE)),
            ], true), self::ELEVEN);
        });
        $this->assertLoaded(self::FILE);
        $this->assertProven($node, self::NINE, self::NINE, true, self::FILE);

        // The next look finds it gone and its receipt standing: that closes the gap, and only a new report moves the proof.
        $successor->step(self::TWELVE);
        $this->assertRead(self::FILE, 0);
        $successor->applyPortion($this->goneFile(self::FILE, 0), self::TWELVE);
        $this->assertProven($node, self::NINE, self::NINE, true);
        $this->report($successor, $node, $successorKey, self::TWELVE, false, self::TWELVE);
        $this->assertProven($node, self::TWELVE, self::TWELVE, false);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAVanishedFileWithAReceiptIsNoGapAndOneThatCannotBeJudgedStopsItsNode(): void
    {
        $node = HilosClusterNode::STANDALONE_NODE_ID;
        $writer = $this->startedWriter();

        // Another writer had loaded it, under the empty id an older installation without a cluster used.
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_file` (`node_id`, `file_name`, `record_count`, `loaded_ts`) VALUES (?, ?, 1, ?)',
            ['', self::FILE, self::NINE],
        );
        $key = $this->loseFile($writer, self::FILE, self::NINE);
        $this->report($writer, $node, $key, self::NINE, false, self::NINE);
        $this->assertProven($node, self::NINE, self::NINE, false);

        // The database cannot tell: no later file of the node is begun and no report is taken.
        $this->withoutProgressTable(function () use ($writer): void {
            $this->loseFile($writer, self::SECOND_FILE, self::TEN);
        });
        $this->report($writer, $node, $key, self::TEN, false, self::TEN);
        $this->assertProven($node, self::NINE, self::NINE, false);
        $writer->step(self::TEN + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();
        $writer->step(self::TEN + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertRead(self::SECOND_FILE, 0);
        $writer->applyPortion($this->goneFile(self::SECOND_FILE, 0), self::TEN + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertProven($node, self::NINE, self::NINE, false, self::SECOND_FILE);

        // A second missing file waits behind the first and takes its place in the database.
        $third = '000000000003-0123456789abcdef.jsonl';
        $this->loseFile($writer, $third, self::TEN + AnalyticsWriterAgent::RETRY_MIN_MS);
        $this->assertProven($node, self::NINE, self::NINE, false, self::SECOND_FILE);
        foreach ([self::SECOND_FILE => $third, $third => null] as $file => $next) {
            $at = $next === null ? self::TWELVE : self::ELEVEN;
            $writer->step($at);
            $this->assertRead($file, 0);
            $writer->applyPortion($this->portion($file, 0, 50, [$this->line(AnalyticsJournalRecord::journal($node, self::TEN))], true), $at);
            $this->assertLoaded($file);
            $this->assertProven($node, self::NINE, self::NINE, false, $next);
        }
        $this->report($writer, $node, $key, self::TWELVE, false, self::TWELVE);
        $this->assertProven($node, self::TWELVE, self::TWELVE, false);

        // A writer that was replaced records nothing and begins no later file of the node.
        $this->readQuietNode($this->startedWriter(), $node, self::TWELVE);
        $this->loseFile($writer, '000000000004-0123456789abcdef.jsonl', self::TWELVE);
        $this->assertProven($node, self::TWELVE, self::TWELVE, false);
        $writer->step(self::TWELVE + AnalyticsWriterAgent::RETRY_MIN_MS - 1);
        $this->assertNothingSent();
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testACountedLossLetsTheProofMoveOn(): void
    {
        $node = HilosClusterNode::STANDALONE_NODE_ID;
        $writer = $this->startedWriter();
        $writer->step(self::NINE);
        $key = (string)$this->nextRead($node)->watchKey;
        $writer->applyPortion($this->portion(self::FILE, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal($node, self::NINE)),
            (new AnalyticsLossCount(AnalyticsLossReason::RESTORE, 7, self::NINE, self::NINE + 10))->toLine(),
        ], true), self::NINE);
        $this->assertLoaded(self::FILE);

        $this->report($writer, $node, $key, self::TEN, false, self::TEN);
        $this->assertProven($node, self::TEN, self::TEN, false);
        $this->loadNextFile($writer, $node, self::SECOND_FILE, $key, self::TEN);
        $this->report($writer, $node, $key, self::ELEVEN, false, self::ELEVEN);
        $this->assertSame(self::ELEVEN, AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->assertSame([[$node, 'restore', '7']], $this->rows('SELECT `node_id`, `reason`, `event_count` FROM `hilos_analytics_loss`'));
    }

    /**
     * @return AnalyticsWriterAgent A writer started off a cluster
     */
    private function startedWriter(): AnalyticsWriterAgent
    {
        $writer = new AnalyticsWriterAgent();
        $writer->onStart();

        return $writer;
    }

    /**
     * @param array<string, mixed> $record Record
     * @return string Its line
     */
    private function line(array $record): string
    {
        return (string)AnalyticsJournalRecord::encode($record);
    }

    /**
     * @param string $file Ready file
     * @param int $offset Offset of the portion
     * @param int $nextOffset Offset after it
     * @param list<string> $lines Lines of the portion
     * @param bool $complete Whether the file ends here
     * @param string $node Node whose journal answered
     * @param int $passedOver Oversized lines omitted from this portion
     * @return AnalyticsJournalPortionSignalData Portion as the journal agent would send it
     */
    private function portion(
        string $file,
        int $offset,
        int $nextOffset,
        array $lines,
        bool $complete,
        string $node = HilosClusterNode::STANDALONE_NODE_ID,
        int $passedOver = 0,
    ): AnalyticsJournalPortionSignalData
    {
        return new AnalyticsJournalPortionSignalData($node, $file, $offset, $nextOffset, $lines, $complete, false, $passedOver);
    }

    /**
     * @return AnalyticsJournalPortionSignalData The answer of a journal with no ready file
     */
    private function noReadyFile(string $node = HilosClusterNode::STANDALONE_NODE_ID): AnalyticsJournalPortionSignalData
    {
        return new AnalyticsJournalPortionSignalData($node, '', 0, 0, [], false, false);
    }

    /**
     * @param string $file File the read must name
     * @param int $offset Offset it must name
     */
    private function assertRead(string $file, int $offset, string $node = HilosClusterNode::STANDALONE_NODE_ID): void
    {
        $data = $this->nextFrame(HilosSignalConstants::ANALYTICS_JOURNAL_READ);
        $this->assertInstanceOf(AnalyticsJournalReadSignalData::class, $data);
        $this->assertSame($node, $data->nodeId);
        $this->assertSame([$file, $offset], [$data->file, $data->offset]);
        $this->assertNothingSent();
    }

    /**
     * @param string $file File the confirmation must name
     */
    private function assertLoaded(string $file, string $node = HilosClusterNode::STANDALONE_NODE_ID): void
    {
        $data = $this->nextFrame(HilosSignalConstants::ANALYTICS_JOURNAL_LOADED);
        $this->assertInstanceOf(AnalyticsJournalLoadedSignalData::class, $data);
        $this->assertSame($node, $data->nodeId);
        $this->assertSame($file, $data->file);
        $this->assertNothingSent();
    }

    /**
     * @param string $name Name the next queued frame must carry
     * @return mixed Its inner payload
     */
    private function nextFrame(string $name): mixed
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($signal, "Nothing was sent where {$name} was due");
        $this->assertSame($name, $signal->signalName->getName());
        $this->assertInstanceOf(AgentSignalData::class, $signal->data);

        return $signal->data->data;
    }

    /**
     * @param string $node Node the read must go to
     * @return AnalyticsJournalReadSignalData The read the writer sent, the only frame it did
     */
    private function nextRead(string $node): AnalyticsJournalReadSignalData
    {
        $read = $this->nextFrame(HilosSignalConstants::ANALYTICS_JOURNAL_READ);
        $this->assertInstanceOf(AnalyticsJournalReadSignalData::class, $read);
        $this->assertSame($node, $read->nodeId);
        $this->assertNothingSent();

        return $read;
    }

    /**
     * @return AnalyticsJournalLoadedSignalData The confirmation the writer sent, the only frame it did
     */
    private function nextReceipt(): AnalyticsJournalLoadedSignalData
    {
        $receipt = $this->nextFrame(HilosSignalConstants::ANALYTICS_JOURNAL_LOADED);
        $this->assertInstanceOf(AnalyticsJournalLoadedSignalData::class, $receipt);
        $this->assertNothingSent();

        return $receipt;
    }

    /**
     * Steps the writer onto a node that answers it has no ready file.
     *
     * @param AnalyticsWriterAgent $writer Writer due to read the node
     * @param string $node Node it must read
     * @param int $atMs Moment of the step and of the answer
     * @return string Key the read carried, which must be the one the database names unless another writer took over
     * @throws HilosException When a frame cannot be handled
     */
    private function readQuietNode(AnalyticsWriterAgent $writer, string $node, int $atMs): string
    {
        $writer->step($atMs);
        $read = $this->nextRead($node);
        $this->assertSame(AnalyticsJournalReadSignalData::OLDEST_READY, $read->file);
        $this->assertNotNull($read->watchKey);
        $writer->applyPortion($this->noReadyFile($node), $atMs);

        return $read->watchKey;
    }

    /**
     * Steps the writer onto a node that answers with one whole file, and takes the confirmation.
     *
     * @param AnalyticsWriterAgent $writer Writer due to read the node
     * @param string $node Node it must read
     * @param string $file Ready file the node answers with
     * @param string $watchKey Key the read and the confirmation must carry
     * @param int $atMs Moment of the step and of the answer
     * @throws HilosException When a frame cannot be handled
     */
    private function loadNextFile(AnalyticsWriterAgent $writer, string $node, string $file, string $watchKey, int $atMs): void
    {
        $writer->step($atMs);
        $read = $this->nextRead($node);
        $this->assertSame([AnalyticsJournalReadSignalData::OLDEST_READY, $watchKey], [$read->file, $read->watchKey]);
        $writer->applyPortion($this->portion($file, 0, 50, [$this->line(AnalyticsJournalRecord::journal($node, $atMs))], true, $node), $atMs);
        $receipt = $this->nextReceipt();
        $this->assertSame([$node, $file, $watchKey], [$receipt->nodeId, $receipt->file, $receipt->watchKey]);
    }

    /**
     * Lets the writer learn a file's name from its first portion and then hear that the file is gone.
     *
     * @param AnalyticsWriterAgent $writer Writer of the standalone node
     * @param string $file File that vanishes
     * @param int $atMs Moment of the whole exchange
     * @return ?string Key the first read carried
     * @throws HilosException When a frame cannot be handled
     */
    private function loseFile(AnalyticsWriterAgent $writer, string $file, int $atMs): ?string
    {
        $writer->applyReady(new AnalyticsJournalReadySignalData(HilosClusterNode::STANDALONE_NODE_ID), $atMs);
        $writer->step($atMs);
        $read = $this->nextRead(HilosClusterNode::STANDALONE_NODE_ID);
        $this->assertSame(AnalyticsJournalReadSignalData::OLDEST_READY, $read->file);
        $writer->applyPortion($this->portion($file, 0, 50, [
            $this->line(AnalyticsJournalRecord::journal(HilosClusterNode::STANDALONE_NODE_ID, $atMs)),
        ], false), $atMs);
        $this->assertRead($file, 50);
        $writer->applyPortion($this->goneFile($file, 50), $atMs);
        $this->assertNothingSent();

        return $read->watchKey;
    }

    /**
     * @param string $file File asked for
     * @param int $offset Offset asked for
     * @return AnalyticsJournalPortionSignalData The answer of a journal that no longer has the file
     */
    private function goneFile(string $file, int $offset): AnalyticsJournalPortionSignalData
    {
        return new AnalyticsJournalPortionSignalData(HilosClusterNode::STANDALONE_NODE_ID, $file, $offset, $offset, [], false, true);
    }

    /**
     * Hands the writer a report of progress as it comes off the wire.
     *
     * @param AnalyticsWriterAgent $writer Writer that takes it
     * @param string $node Node that reports
     * @param string $watchKey Key the report carries
     * @param int $throughTs Moment it proves
     * @param bool $quiet Whether the journal was empty then
     * @param int $atMs Moment it arrives
     * @throws HilosException When the frame cannot be restored
     */
    private function report(AnalyticsWriterAgent $writer, string $node, string $watchKey, int $throughTs, bool $quiet, int $atMs): void
    {
        $writer->applyProgress(AnalyticsJournalProgressSignalData::fromArray(
            (new AnalyticsJournalProgressSignalData($node, $watchKey, $throughTs, $quiet))->toArray(),
        ), $atMs);
    }

    /**
     * @param string $node Node to look at
     * @param int $throughTs Moment it must be proven through
     * @param int $confirmedTs Moment that proof must have been taken
     * @param bool $quiet Whether the journal was empty then
     * @param ?string $gapFile File it must miss, or null for none
     * @throws HilosException When the progress cannot be read
     */
    private function assertProven(string $node, int $throughTs, int $confirmedTs, bool $quiet, ?string $gapFile = null): void
    {
        $this->assertEquals(
            [new AnalyticsJournalNodeProgress($node, true, $throughTs, $confirmedTs, $quiet, $gapFile)],
            AnalyticsJournalProgress::capture()->nodes,
        );
    }

    /**
     * @param string $node Node to look at
     * @return ?string Key the database names for it
     * @throws DatabaseException When the query fails
     */
    private function storedKey(string $node): ?string
    {
        return array_column($this->rows('SELECT `node_id`, `watch_key` FROM `hilos_analytics_journal_progress`'), 1, 0)[$node] ?? null;
    }

    /**
     * @param callable(): void $work Work during which progress cannot be stored
     * @throws DatabaseException When the table cannot be moved
     */
    private function withoutProgressTable(callable $work): void
    {
        $this->withoutTable('hilos_analytics_journal_progress', $work);
    }

    /**
     * @param string $table Table to take away for the time of the work
     * @param callable(): void $work Work that meets the failure
     * @throws DatabaseException When the table cannot be moved
     */
    private function withoutTable(string $table, callable $work): void
    {
        Database::sql("RENAME TABLE `{$table}` TO `{$table}_away`");
        try {
            $work();
        } finally {
            Database::sql("RENAME TABLE `{$table}_away` TO `{$table}`");
        }
    }

    /**
     * @return string Every line the writer logged, whatever stream file it went to
     */
    private function agentLog(): string
    {
        $log = '';
        foreach (array_diff((array)scandir($this->logDir), ['.', '..']) as $entry) {
            $log .= (string)file_get_contents($this->logDir . '/' . $entry);
        }

        return $log;
    }

    private function assertNothingSent(): void
    {
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * @param string $sql Query
     * @return list<list<?string>> Every row as a list of its values
     * @throws DatabaseException When the query fails
     */
    private function rows(string $sql): array
    {
        Database::sql($sql);

        $rows = [];
        foreach (Database::rows() as $row) {
            $rows[] = array_map(static fn(mixed $value): ?string => $value === null ? null : (string)$value, array_values($row));
        }

        return $rows;
    }

    /**
     * Mounts a register of these nodes alone, as the writer's node would hold it.
     *
     * @param array<string, bool> $nodes Whether each node is reachable, by id
     */
    private function mountNodes(array $nodes): void
    {
        Hilos::$rt = new AnalyticsWriterTestRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        foreach ($nodes as $node => $online) {
            $this->publishMembership($node, $online, 1.0);
        }
    }

    /**
     * Publishes one row as the master would, with a controlled change stamp.
     *
     * @param string $node Node id
     * @param bool $online Whether the node is reachable
     * @param float $seen Last meaningful membership change
     */
    private function publishMembership(string $node, bool $online, float $seen): void
    {
        Hilos::$rt?->hilosClusterNodes->actions->publish($node, 'Node ' . $node, NodeRole::Master->value, [], null, $online, $seen);
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertContains($signal->signalName->getName(), [SignalConstants::RT_SYNC_CREATED, SignalConstants::RT_SYNC_UPDATED]);
        }
    }
}

/** Framework runtime mounts, including the cluster register, for the writer's tests. */
final class AnalyticsWriterTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
