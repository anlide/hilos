<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Cluster\NodeRole;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalProgress;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalProgressSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Database\Database;
use Hilos\Database\Exception\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration coverage for the analytics collector across a protected-mode restore (HIL-910).
 *
 * The collector is in no agent roster, so it answers the freeze itself: it discards its
 * gathered journal batch while the database may be replaced. The master still remembers
 * its live connections during the freeze, then forgets them at re-hydrate because browsers
 * reconnect. A worker keeps its live session keys, whose descriptions travel with every
 * later batch. Each case replaces the schema under a running collector and loads its new
 * records through a fresh writer, so no stale row number can label a fact after restore.
 *
 * One case plays the node's journal and the writer themselves: what the journal had proven for the
 * replaced database proves nothing for the one in its place (HIL-2845).
 */
final class AnalyticsDatabaseSwapIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string ACCEPT_KEY = 'accept-key-hil-910';

    private const string ACCEPT_KEY_AFTER_SWAP = 'accept-key-hil-910-after-swap';

    private const string ACCEPT_KEY_OF_ANOTHER_PROCESS = 'accept-key-hil-910-another-process';

    private const string ACTION_SEND = 'send';

    private const string ACTION_EDIT = 'edit';

    private const int WORKER_INDEX = 3;

    private const string AGENT_TYPE = 'chat';

    private const string AGENT_INDEX = '7';

    private const string SIGNAL_NAME = 'agent_start';

    /** Pause between an agent's stop under the freeze and the resume, so the two moments read apart */
    private const int HELD_SPAN_MICROSECONDS = 50_000;

    /** Key of the exchange the archived database remembers */
    private const string ARCHIVED_KEY = '0123456789abcdef0123456789abcdef';

    /** @var ?string Journal directory of the case that runs the journal itself, null elsewhere */
    private ?string $journalPath = null;

    /**
     * @throws DatabaseException When the stub schema cannot be dropped
     */
    protected function tearDown(): void
    {
        Hilos::$rt = null;
        if ($this->journalPath !== null) {
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
            foreach (array_diff((array)scandir($this->journalPath), ['.', '..']) as $entry) {
                unlink($this->journalPath . '/' . $entry);
            }
            rmdir($this->journalPath);
        }

        parent::tearDown();
    }

    public function testAQueuedBatchDiscardedByTheDatabaseSwapIsReportedAfterIt(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);

        $collector->forgetReplacedDatabase();
        $collector->flush();

        $signal = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertInstanceOf(AgentSignalData::class, $signal->data);
        $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);
        $frame = $signal->data->data;
        $this->assertSame([], $frame->lines);
        $this->assertSame(0, $frame->events);
        $this->assertSame(AnalyticsLossReason::RESTORE, $frame->losses[0]->reason);
        $this->assertSame(1, $frame->losses[0]->events);
    }

    /**
     * New master actions after a restore are named by fresh keys and loaded by the writer.
     *
     * @throws DatabaseException When the schema cannot be rebuilt or the rows read back
     */
    public function testTheMasterRecordsFreshActionsAfterTheSwap(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $this->assertNotNull($collector->logUserAction(self::ACCEPT_KEY, self::ACTION_SEND, null));
        $this->loadJournal($collector);

        $this->rebuildAnalyticsSchema();
        $collector->forgetReplacedDatabase();

        $collector->openWsConnection(self::ACCEPT_KEY_AFTER_SWAP, null);
        $first = $collector->logUserAction(self::ACCEPT_KEY_AFTER_SWAP, self::ACTION_SEND, null);
        $second = $collector->logUserAction(self::ACCEPT_KEY_AFTER_SWAP, self::ACTION_SEND, null);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->loadJournal($collector);
        $this->assertSame(self::ACTION_SEND, $this->actionNameOf($first));
        $this->assertSame(self::ACTION_SEND, $this->actionNameOf($second));
    }

    /**
     * Another process may give the restored dictionary rows different numbers; each action's
     * own journal key still leads to its right name.
     *
     * @throws DatabaseException When the schema cannot be rebuilt or the rows read back
     */
    public function testRowsFromAnotherProcessDoNotRelabelAnActionAfterTheSwap(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logUserAction(self::ACCEPT_KEY, self::ACTION_SEND, null);
        $collector->logUserAction(self::ACCEPT_KEY, self::ACTION_EDIT, null);
        $this->loadJournal($collector);

        $this->rebuildAnalyticsSchema();

        // The other process records the names in the opposite order after the schema swap.
        $anotherProcess = new AnalyticsCollector();
        $anotherProcess->openWsConnection(self::ACCEPT_KEY_OF_ANOTHER_PROCESS, null);
        $anotherProcess->logUserAction(self::ACCEPT_KEY_OF_ANOTHER_PROCESS, self::ACTION_EDIT, null);
        $anotherProcess->logUserAction(self::ACCEPT_KEY_OF_ANOTHER_PROCESS, self::ACTION_SEND, null);
        $this->loadJournal($anotherProcess);

        $collector->forgetReplacedDatabase();

        $collector->openWsConnection(self::ACCEPT_KEY_AFTER_SWAP, null);
        $action = $collector->logUserAction(self::ACCEPT_KEY_AFTER_SWAP, self::ACTION_SEND, null);

        $this->assertNotNull($action);
        $this->loadJournal($collector);
        $this->assertSame(self::ACTION_SEND, $this->actionNameOf($action));
    }

    /**
     * What the process owns lived through the swap and comes back by its description; what a
     * browser owns does not.
     *
     * The writer is stopped by the freeze and starts again with nothing in memory, so the second
     * file is loaded by a fresh loader - and the first event of the agent after the swap carries
     * the descriptions of its worker and of itself (HIL-1154).
     *
     * @throws HilosException When the schema cannot be rebuilt, the journal loaded or the rows read back
     */
    public function testTheWorkerAndItsAgentComeBackByTheirDescriptionsButTheConnectionDoesNot(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->openAgentSession(self::AGENT_TYPE, self::AGENT_INDEX);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $this->loadJournal($collector);

        $this->rebuildAnalyticsSchema();
        $collector->forgetReplacedDatabase();
        $collector->logAgentSystemSignal(self::AGENT_TYPE, self::AGENT_INDEX, self::SIGNAL_NAME, null);
        $this->loadJournal($collector);

        $workers = $this->rowsOf('SELECT `id`, `worker_index` FROM `hilos_analytics_worker_session`');
        $this->assertCount(1, $workers);
        $this->assertSame(self::WORKER_INDEX, (int)$workers[0]['worker_index']);

        $agents = $this->rowsOf('SELECT `id`, `worker_session_id`, `agent_type`, `agent_index` FROM `hilos_analytics_agent_session`');
        $this->assertCount(1, $agents);
        $this->assertSame((int)$workers[0]['id'], (int)$agents[0]['worker_session_id']);
        $this->assertSame(self::AGENT_TYPE, $agents[0]['agent_type']);
        $this->assertSame(self::AGENT_INDEX, $agents[0]['agent_index']);
        $signals = $this->rowsOf('SELECT `agent_session_id` FROM `hilos_analytics_agent_system_signal`');
        $this->assertSame([(int)$agents[0]['id']], array_map(static fn(array $row): int => (int)$row['agent_session_id'], $signals));

        $this->assertNull($collector->logUserAction(self::ACCEPT_KEY, self::ACTION_SEND, null));
        $this->assertSame([], $this->rowsOf('SELECT `id` FROM `hilos_analytics_user_action`'));
    }

    /**
     * While the operation may replace the database the collector records nothing and throws away
     * the batch it had gathered: what was recorded before the freeze belongs to a database that
     * may not be there any more. Once the phase moves on, recording resumes.
     *
     * Activating holds as well as active (HIL-1060): a follower reaches active only on its
     * leader's word that every node has stopped (HIL-1128), and the database may change under it
     * while its row reads activating.
     *
     * @param string $phase Freeze phase that must hold the collector
     * @throws HilosException When the journal cannot be loaded or the rows read back
     */
    #[DataProvider('silencingPhases')]
    public function testNothingIsRecordedWhileTheFreezeSilencesTheCollector(string $phase): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);

        $this->freeze($phase);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);
        $collector->flush();

        $this->assertSame([], $this->queuedJournalLines());
        $this->assertSame([], $this->rowsOf('SELECT `id` FROM `hilos_analytics_ws_connection`'));

        $this->freeze(ProtectedModeRuntime::PHASE_VERIFYING);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);
        $this->loadJournal($collector);

        // The signal recorded after the freeze, and neither the one thrown away nor the one dropped under it.
        $this->assertCount(1, $this->rowsOf('SELECT `id` FROM `hilos_analytics_worker_system_signal`'));
        $this->assertCount(1, $this->rowsOf('SELECT `id` FROM `hilos_analytics_worker_session`'));
    }

    /**
     * @throws HilosException When the journal cannot be loaded or its rows read back
     */
    public function testDirectVerificationWindowKeepsTheCollectorWritingWithoutRestoreLoss(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);

        $this->freeze(ProtectedModeRuntime::PHASE_VERIFYING, ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);
        $this->loadJournal($collector);

        $this->assertCount(2, $this->rowsOf('SELECT `id` FROM `hilos_analytics_worker_system_signal`'));
        $this->assertSame([], $this->rowsOf('SELECT `id` FROM `hilos_analytics_loss`'));
    }

    /**
     * @return array<string, array{string}> Every phase in which the freeze silences the collector
     */
    public static function silencingPhases(): array
    {
        return [
            'activating' => [ProtectedModeRuntime::PHASE_ACTIVATING],
            'active' => [ProtectedModeRuntime::PHASE_ACTIVE],
        ];
    }

    /**
     * A freeze that ends with no swap leaves the old rows standing, and the stop that happened
     * under it is a true fact of that database - handed over once the freeze lets go, stamped
     * with its own moment.
     *
     * @throws HilosException When the journal cannot be loaded or the rows read back
     */
    public function testAnAgentStoppedUnderTheFreezeIsStampedWithTheMomentItStopped(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->openAgentSession(self::AGENT_TYPE, self::AGENT_INDEX);
        $this->loadJournal($collector);

        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $before = $this->nowMs();
        $collector->closeAgentSession(self::AGENT_TYPE, self::AGENT_INDEX);
        $after = $this->nowMs();
        $collector->flush();
        $this->assertSame([], $this->queuedJournalLines());

        usleep(self::HELD_SPAN_MICROSECONDS);
        $this->freeze(ProtectedModeRuntime::PHASE_VERIFYING);
        $collector->tick();
        $this->loadJournal($collector);

        $agents = $this->rowsOf('SELECT `stopped_ts` FROM `hilos_analytics_agent_session`');
        $this->assertCount(1, $agents);
        $this->assertGreaterThanOrEqual($before, (int)$agents[0]['stopped_ts']);
        $this->assertLessThanOrEqual($after, (int)$agents[0]['stopped_ts']);
    }

    /**
     * A database swap drops the master's remembered connections and its old batch.
     *
     * @throws HilosException When the schema cannot be rebuilt or the journal loaded
     */
    public function testTheMasterForgetsConnectionsFromBeforeTheSwap(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, '203.0.113.7');
        $this->loadJournal($collector);

        $this->rebuildAnalyticsSchema();
        $collector->forgetReplacedDatabase();
        $this->assertNull($collector->logUserAction(self::ACCEPT_KEY, self::ACTION_SEND, null));

        $collector->openWsConnection(self::ACCEPT_KEY_AFTER_SWAP, null);
        $action = $collector->logUserAction(self::ACCEPT_KEY_AFTER_SWAP, self::ACTION_SEND, null);
        $this->assertNotNull($action);
        $this->loadJournal($collector);
        $this->assertSame(self::ACTION_SEND, $this->actionNameOf($action));
    }

    /**
     * A restore stops the journal and the writer and puts an older database in place. The boundary of
     * that database stands; a report on its way from before the freeze, and one under the key the
     * archive remembers, move nothing. The journal proves the rest anew, its discarded event counted.
     *
     * Steps are counted from the real moment, because the journal stamps a batch by the real clock.
     *
     * @throws HilosException When a frame cannot be handled or the schema rebuilt
     */
    public function testWhatWasProvenForTheReplacedDatabaseMovesNothingInTheRestoredOne(): void
    {
        $node = HilosClusterNode::STANDALONE_NODE_ID;
        $this->journalPath = sys_get_temp_dir() . '/hilos-analytics-swap-' . bin2hex(random_bytes(6));
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $this->mountNode();
        $now = $this->nowMs();
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);

        // One file goes the whole way, and the cut that waited for it becomes the proven moment.
        [$journal, $writer] = [$this->startedJournal(), $this->startedWriter()];
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);
        $collector->flush();
        $writer->step($now);
        $this->exchange($journal, $writer);
        $journal->step($now + 1);
        $journal->step($now + AnalyticsJournalDirectory::ROTATE_AGE_MS * 2);
        $this->exchange($journal, $writer);
        $this->assertNull(AnalyticsJournalProgress::capture()->coveredThroughTs);
        $writer->step($now + AnalyticsJournalDirectory::ROTATE_AGE_MS * 2);
        $this->exchange($journal, $writer);
        $this->assertSame($now + 1, AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->assertCount(1, $this->rowsOf('SELECT `id` FROM `hilos_analytics_worker_system_signal`'));

        // The empty journal proves one moment more; the freeze comes before the writer hears of it.
        $beforeFreeze = $now + AnalyticsJournalDirectory::ROTATE_AGE_MS * 4;
        $journal->step($beforeFreeze);
        $late = Hilos::$sr?->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(AgentSignalData::class, $late);
        $this->assertInstanceOf(AnalyticsJournalProgressSignalData::class, $late->data);
        $this->assertSame($beforeFreeze, $late->data->throughTs);
        $collector->logWorkerSystemSignal(self::SIGNAL_NAME, null);
        $collector->flush();
        $this->exchange($journal, $writer);
        $this->mountNode(ProtectedModeRuntime::PHASE_ACTIVE);
        $journal->onStop();
        $writer->onStop();

        $this->rebuildAnalyticsSchema();
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_progress` (`node_id`, `watch_key`, `covered_through_ts`, `confirmed_ts`, `quiet`)
             VALUES (?, ?, ?, ?, 1)',
            [$node, self::ARCHIVED_KEY, $now - 1, $now],
        );
        $this->mountNode();

        $writer = $this->startedWriter();
        $writer->step($beforeFreeze);
        foreach ([$late, new AgentSignalData(new AnalyticsJournalProgressSignalData($node, self::ARCHIVED_KEY, $beforeFreeze, true))] as $report) {
            $writer->onSignalAgent($report, self::AGENT_TYPE, HilosSignalConstants::ANALYTICS_JOURNAL_PROGRESS);
            $this->assertSame($now - 1, AnalyticsJournalProgress::capture()->coveredThroughTs);
        }

        $journal = $this->startedJournal();
        $this->exchange($journal, $writer);
        $writer->step($beforeFreeze);
        $this->exchange($journal, $writer);
        $this->assertSame($now - 1, AnalyticsJournalProgress::capture()->coveredThroughTs);
        $this->assertSame(
            [['reason' => AnalyticsLossReason::RESTORE->value, 'event_count' => 1]],
            array_map(
                static fn(array $row): array => ['reason' => $row['reason'], 'event_count' => (int)$row['event_count']],
                $this->rowsOf('SELECT `reason`, `event_count` FROM `hilos_analytics_loss`'),
            ),
        );
        $journal->step($beforeFreeze + 1);
        $this->exchange($journal, $writer);
        $progress = AnalyticsJournalProgress::capture();
        $this->assertSame($beforeFreeze + 1, $progress->coveredThroughTs);
        $this->assertTrue($progress->nodes[0]->quiet);
    }

    /**
     * Mounts a register with this node alone and, for a freeze, its row in the given phase.
     *
     * @param ?string $phase Freeze phase, or null without a freeze
     */
    private function mountNode(?string $phase = null): void
    {
        Hilos::$rt = new AnalyticsDatabaseSwapTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        if ($phase !== null) {
            Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, $this->freezeRow($phase, null));
        }
        Hilos::$rt->hilosClusterNodes->actions->publish(
            HilosClusterNode::STANDALONE_NODE_ID, 'Node under restore', NodeRole::Master->value, [], null, true, 1.0,
        );
    }

    /**
     * @return AnalyticsJournalAgent Journal of this node over the directory of the case
     * @throws HilosException When the journal cannot be opened
     */
    private function startedJournal(): AnalyticsJournalAgent
    {
        $journal = new AnalyticsJournalAgent();
        $journal->openJournal(
            new AnalyticsJournalDirectory((string)$this->journalPath, HilosClusterNode::STANDALONE_NODE_ID),
            HilosClusterNode::STANDALONE_NODE_ID,
            AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES,
        );

        return $journal;
    }

    /**
     * @return AnalyticsWriterAgent Writer with nothing in its memory
     */
    private function startedWriter(): AnalyticsWriterAgent
    {
        $writer = new AnalyticsWriterAgent();
        $writer->onStart();

        return $writer;
    }

    /**
     * Carries every queued frame between the journal and the writer until both are silent.
     *
     * @param AnalyticsJournalAgent $journal Journal of the node
     * @param AnalyticsWriterAgent $writer Writer of the cluster
     * @throws HilosException When a frame cannot be handled
     */
    private function exchange(AnalyticsJournalAgent $journal, AnalyticsWriterAgent $writer): void
    {
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            $receiver = match (true) {
                isset(AnalyticsJournalAgent::AGENT_SIGNALS[$name]) => $journal,
                isset(AnalyticsWriterAgent::AGENT_SIGNALS[$name]) => $writer,
                default => null,
            };
            if ($receiver !== null) {
                $this->assertInstanceOf(AgentSignalData::class, $signal->data);
                $receiver->onSignalAgent($signal->data, self::AGENT_TYPE, $name);
            }
        }
    }

    /**
     * Mounts this node's freeze row in the phase the case needs.
     *
     * Built through the deserialization path an inbound RT sync uses, as the protected-mode
     * gate tests do: only the phase matters to the collector.
     *
     * @param string $phase Freeze phase to mount
     * @param ?string $entryMode Entry variant, inferred for legacy rows when null
     */
    private function freeze(string $phase, ?string $entryMode = null): void
    {
        Hilos::$rt = new AnalyticsDatabaseSwapTestRtContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, $this->freezeRow($phase, $entryMode));
    }

    /**
     * @param string $phase Freeze phase of the row
     * @param ?string $entryMode Entry variant, inferred for legacy rows when null
     * @return ProtectedModeRuntime The freeze row
     */
    private function freezeRow(string $phase, ?string $entryMode): ProtectedModeRuntime
    {
        $row = [
            ProtectedModeRuntime::phase => $phase,
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ];
        if ($entryMode !== null) {
            $row[ProtectedModeRuntime::entryMode] = $entryMode;
        }

        return ProtectedModeRuntime::fromRow($row);
    }

    /**
     * @param string $userActionKey User action key
     * @return string Name the action is filed under
     * @throws DatabaseException When the query fails
     */
    private function actionNameOf(string $userActionKey): string
    {
        $rows = $this->rowsOf(
            'SELECT `n`.`name` FROM `hilos_analytics_user_action` `a`
             JOIN `hilos_analytics_action_name` `n` ON `n`.`id` = `a`.`action_name_id`
             WHERE `a`.`action_key` = UNHEX(?)',
            [$userActionKey],
        );
        $this->assertCount(1, $rows);

        return (string)$rows[0]['name'];
    }

    /**
     * @param string $sql Query to run
     * @param list<int|string> $params Query parameters
     * @return list<array<string, mixed>> Rows of the result
     * @throws DatabaseException When the query fails
     */
    private function rowsOf(string $sql, array $params = []): array
    {
        Database::sql($sql, $params);

        return Database::rows();
    }

    /**
     * @return int Current wall-clock time in milliseconds, on the collector's own scale
     */
    private function nowMs(): int
    {
        return (int)floor(microtime(true) * 1000);
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class AnalyticsDatabaseSwapTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
