<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Cluster\NodeRole;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitBuild;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitInput;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionReader;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the loaded facts and the current runtime prove about the connections of one session (HIL-2742).
 *
 * A case goes the whole way: a master's collector, the lines of its journal file, the writer's
 * load under the node of that master, the answer. Collectors stand in for masters, so each has a
 * launch of its own. All records of one file get the moment the case names, which is what makes
 * the bounds comparable; the lines are otherwise the ones the collector wrote.
 *
 * Every case but the last keeps a control tab of the same session on another node.
 */
final class AnalyticsWsConnectionReaderIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string AGENT_ID = 'ws_connection_reader_test_agent';

    private const string NODE = HilosClusterNode::STANDALONE_NODE_ID;

    private const string OTHER_NODE = 'node-b';

    private const string TOKEN = 'hil-2742-session';

    private const string FOREIGN_TOKEN = 'hil-2742-foreign-session';

    private const string TAB = 'hil-2742-tab';

    private const string SECOND_TAB = 'hil-2742-second-tab';

    private const string CONTROL_TAB = 'hil-2742-control-tab';

    private const string RUN_KEY = '11111111111111111111111111111111';

    private const int OPENED_TS = 1_800_000_000_000;

    private const int ACTION_TS = self::OPENED_TS + 1_000;

    private const int LEFT_TS = self::OPENED_TS + 1_500;

    private const int STOPPED_TS = self::OPENED_TS + 2_000;

    private const int FOUND_TS = self::OPENED_TS + 9_000;

    /** @var list<?int|bool|AnalyticsWsConnectionState> A tab that opened, did nothing and is still there */
    private const array LIVE_FACTS = [self::OPENED_TS, self::OPENED_TS, null, null, AnalyticsWsConnectionState::Live, false];

    private AnalyticsWsConnectionReader $reader;

    /** Collector of the master whose tabs a case is about */
    private AnalyticsCollector $master;

    private int $fileNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ExecutionContext::setCurrentAgentId(self::AGENT_ID);
        RtTruthSourceRegistry::register(WsConnectionReaderTestRtContext::connections, TruthSourceKeys::all(), self::AGENT_ID);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        $this->mountRuntime([self::NODE, self::OTHER_NODE], [self::TAB, self::SECOND_TAB, self::CONTROL_TAB]);
        $this->reader = new AnalyticsWsConnectionReader();
        $this->master = new AnalyticsCollector();
    }

    protected function tearDown(): void
    {
        Hilos::$rt = null;
        RtStaleness::reset();
        RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterAgent(self::AGENT_ID);
        ExecutionContext::setCurrentAgentId(null);

        parent::tearDown();
    }

    /**
     * @throws HilosException When a file cannot be loaded or the evidence read
     */
    public function testATabThatDoesNothingIsLiveAndReadingItRecordsNoMoment(): void
    {
        $this->openTabs($this->master, self::NODE, self::TAB);
        $this->openTabs(new AnalyticsCollector(), self::OTHER_NODE, self::CONTROL_TAB);
        $stored = $this->storedConnections();

        $this->assertSame([self::TAB => self::LIVE_FACTS, self::CONTROL_TAB => self::LIVE_FACTS], $this->facts());
        $this->assertSame([self::TAB => self::LIVE_FACTS, self::CONTROL_TAB => self::LIVE_FACTS], $this->facts());
        $this->assertSame($stored, $this->storedConnections());

        $sessionId = $this->sessionId(self::TOKEN);
        $input = AnalyticsVisitInput::capture(0);
        $builder = new AnalyticsVisitBuild();
        $live = $builder->calculate($input, $sessionId, 0);
        self::assertTrue($live->histories[$sessionId]->needsLiveness);
        self::assertSame(AnalyticsVisitEnd::LIVE, $live->histories[$sessionId]->visits[0]->visit->end);
        self::assertSame(array_map(intval(...), array_column($stored, 'id')), array_keys($live->histories[$sessionId]->visits[0]->anchors));

        // A process without a runtime has no current snapshot to prove a life with.
        Hilos::$rt = null;
        $unknown = [self::OPENED_TS, self::OPENED_TS, null, null, AnalyticsWsConnectionState::Unknown, true];
        $this->assertSame([self::TAB => $unknown, self::CONTROL_TAB => $unknown], $this->facts());
        $lost = $builder->calculate($input, $sessionId, 0);
        self::assertSame($live->observedInputId, $lost->observedInputId);
        self::assertTrue($lost->histories[$sessionId]->needsLiveness);
        self::assertSame(AnalyticsVisitEnd::UNCERTAIN, $lost->histories[$sessionId]->visits[0]->visit->end);
        self::assertSame($stored, $this->storedConnections());
    }

    /**
     * @return iterable<string, array{Closure(self): void}> What takes the proof of life away from the tab
     */
    public static function lostProofsOfLife(): iterable
    {
        yield 'its node is out of reach' => [static fn (self $case) => $case->publishNode(self::NODE, false)];
        yield 'its node is not in the register' => [static fn (self $case) => $case->mountRuntime(
            [self::OTHER_NODE], [self::TAB, self::CONTROL_TAB],
        )];
        yield 'the row of its node is stale' => [static fn () => RtStaleness::mark(HilosClusterNode::RT_COLLECTION, [self::NODE], 1.0)];
        yield 'its own row is stale' => [static fn () => RtStaleness::mark(WsConnectionReaderTestRtContext::connections, [self::TAB], 1.0)];
        yield 'its own row is gone' => [static fn () => Hilos::$rt?->connectionsRegistry()[self::TAB]?->actions->unregister()];
        yield 'its socket went silent' => [
            static fn () => Hilos::$rt?->connectionsRegistry()[self::TAB]?->actions->setProbablyOffline(true),
        ];
    }

    /**
     * None of these says that the visitor left, and the tab is live again once the proof is back.
     *
     * @param Closure(self): void $lose Takes the proof away
     * @throws HilosException When a file cannot be loaded or the evidence read
     */
    #[DataProvider('lostProofsOfLife')]
    public function testATabWithoutACurrentProofOfLifeIsUnknownAndNotGone(Closure $lose): void
    {
        $this->openTabs($this->master, self::NODE, self::TAB);
        $this->openTabs(new AnalyticsCollector(), self::OTHER_NODE, self::CONTROL_TAB);
        $this->assertSame([self::TAB => self::LIVE_FACTS, self::CONTROL_TAB => self::LIVE_FACTS], $this->facts());

        $lose($this);
        $this->assertSame([
            self::TAB => [self::OPENED_TS, self::OPENED_TS, null, null, AnalyticsWsConnectionState::Unknown, true],
            self::CONTROL_TAB => self::LIVE_FACTS,
        ], $this->facts());

        RtStaleness::reset();
        $this->mountRuntime([self::NODE, self::OTHER_NODE], [self::TAB, self::CONTROL_TAB]);
        $this->assertSame([self::TAB => self::LIVE_FACTS, self::CONTROL_TAB => self::LIVE_FACTS], $this->facts());
    }

    /**
     * The rows of the runtime outlive the master here, as they do until its node is reconciled.
     *
     * @throws HilosException When a file cannot be loaded or the evidence read
     */
    public function testAnOrderlyStopThatLostOneCloseLeavesThatTabBetweenItsBounds(): void
    {
        $this->openTabs($this->master, self::NODE, self::TAB, self::SECOND_TAB);
        $this->openTabs(new AnalyticsCollector(), self::OTHER_NODE, self::CONTROL_TAB);
        $this->master->logUserAction(self::TAB, 'send', null);
        $this->loadBatch($this->master, self::NODE, self::ACTION_TS);

        $this->master->closeOpenConnections();
        $lost = $this->loadBatch($this->master, self::NODE, self::STOPPED_TS, static fn (array $record): bool =>
            $record[AnalyticsJournalRecord::KEY_TYPE] !== AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE
            || $record[AnalyticsJournalRecord::KEY_ACCEPT_KEY] !== self::TAB);

        $this->assertSame(1, $lost);
        $this->assertSame([
            self::TAB => [self::OPENED_TS, self::ACTION_TS, null, self::STOPPED_TS, AnalyticsWsConnectionState::Incomplete, true],
            self::SECOND_TAB => [
                self::OPENED_TS, self::OPENED_TS, self::STOPPED_TS, self::STOPPED_TS, AnalyticsWsConnectionState::Closed, false,
            ],
            self::CONTROL_TAB => self::LIVE_FACTS,
        ], $this->facts());
    }

    /**
     * @throws HilosException When a file cannot be loaded or the evidence read
     */
    public function testACrashIsBoundedOnceItIsFoundAndALateCloseIsStillExact(): void
    {
        $this->openTabs($this->master, self::NODE, self::TAB);
        $this->master->logUserAction(self::TAB, 'send', null);
        $this->loadBatch($this->master, self::NODE, self::ACTION_TS);

        // The node is back with another launch, and the runtime no longer holds the tab of the crashed one.
        $this->openTabs(new AnalyticsCollector(), self::NODE, self::CONTROL_TAB);
        $this->mountRuntime([self::NODE], [self::CONTROL_TAB]);
        $this->assertSame([
            self::TAB => [self::OPENED_TS, self::ACTION_TS, null, null, AnalyticsWsConnectionState::Unknown, true],
            self::CONTROL_TAB => self::LIVE_FACTS,
        ], $this->facts());

        $this->loadRecords(self::NODE, [AnalyticsJournalRecord::wsRunEnd($this->master->wsRunKey(), self::FOUND_TS)]);
        $this->assertSame([
            self::TAB => [self::OPENED_TS, self::ACTION_TS, null, self::FOUND_TS, AnalyticsWsConnectionState::Incomplete, true],
            self::CONTROL_TAB => self::LIVE_FACTS,
        ], $this->facts());

        $this->master->closeWsConnection(self::TAB);
        $this->loadBatch($this->master, self::NODE, self::LEFT_TS);
        $this->assertSame([
            self::TAB => [self::OPENED_TS, self::ACTION_TS, self::LEFT_TS, self::FOUND_TS, AnalyticsWsConnectionState::Closed, false],
            self::CONTROL_TAB => self::LIVE_FACTS,
        ], $this->facts());
    }

    /**
     * Facts that cannot all be true keep their exact moments and lose the bound; pages never mix sessions.
     *
     * @throws HilosException When a file cannot be loaded or the evidence read
     */
    public function testUnprovenAndContradictoryHistoriesAreMarkedAndPagedWithinTheirSession(): void
    {
        $expected = [
            'attached only' => [null, null, null, null, AnalyticsWsConnectionState::Unknown, true],
            'closed before its opening is loaded' => [null, null, self::LEFT_TS, null, AnalyticsWsConnectionState::Closed, true],
            'launch ended before its action' => [self::OPENED_TS, self::FOUND_TS, null, null, AnalyticsWsConnectionState::Incomplete, true],
            'launch ended at its action' => [
                self::OPENED_TS, self::STOPPED_TS, null, self::STOPPED_TS, AnalyticsWsConnectionState::Incomplete, true,
            ],
            'closed before its action' => [
                self::OPENED_TS, self::ACTION_TS, self::OPENED_TS, self::STOPPED_TS, AnalyticsWsConnectionState::Closed, true,
            ],
            'closed after its launch ended' => [self::OPENED_TS, self::OPENED_TS, self::FOUND_TS, null, AnalyticsWsConnectionState::Closed, true],
            'closed at its action' => [
                self::OPENED_TS, self::ACTION_TS, self::ACTION_TS, self::STOPPED_TS, AnalyticsWsConnectionState::Closed, false,
            ],
            'without a launch key' => self::LIVE_FACTS,
            'same launch key on another node' => self::LIVE_FACTS,
        ];
        $this->mountRuntime([self::NODE, self::OTHER_NODE], array_keys($expected));

        foreach (array_keys($expected) as $tab) {
            $this->loadRecords(self::NODE, [
                AnalyticsJournalRecord::wsConnectionAttach($tab, self::TOKEN, null, null, self::OPENED_TS),
                AnalyticsJournalRecord::wsConnectionAttach('foreign ' . $tab, self::FOREIGN_TOKEN, null, null, self::OPENED_TS),
            ]);
        }
        $this->loadRecords(self::NODE, [
            AnalyticsJournalRecord::wsConnectionClose('closed before its opening is loaded', self::LEFT_TS),
            AnalyticsJournalRecord::wsConnectionOpen('without a launch key', null, self::OPENED_TS),
            ...array_map(
                static fn (string $tab): array => AnalyticsJournalRecord::wsConnectionOpen($tab, null, self::OPENED_TS, self::RUN_KEY),
                array_slice(array_keys($expected), 2, 5),
            ),
            $this->action('launch ended before its action', self::FOUND_TS),
            $this->action('launch ended at its action', self::STOPPED_TS),
            $this->action('closed before its action', self::ACTION_TS),
            AnalyticsJournalRecord::wsConnectionClose('closed before its action', self::OPENED_TS),
            AnalyticsJournalRecord::wsConnectionClose('closed after its launch ended', self::FOUND_TS),
            $this->action('closed at its action', self::ACTION_TS),
            AnalyticsJournalRecord::wsConnectionClose('closed at its action', self::ACTION_TS),
            AnalyticsJournalRecord::wsRunEnd(self::RUN_KEY, self::STOPPED_TS),
        ]);
        $this->loadRecords(self::OTHER_NODE, [
            AnalyticsJournalRecord::wsConnectionOpen('same launch key on another node', null, self::OPENED_TS, self::RUN_KEY),
        ]);

        $sessionId = $this->sessionId(self::TOKEN);
        $paged = [];
        $afterId = 0;
        while (($page = $this->reader->forSession($sessionId, $afterId, 2)) !== []) {
            $this->assertLessThanOrEqual(2, count($page));
            array_push($paged, ...$page);
            $afterId = $page[array_key_last($page)]->connectionId;
        }
        $this->assertSame($expected, $this->factsOf($paged));
        $this->assertSame($expected, $this->facts());

        // One page holds at least one connection and at most the ceiling, whatever was asked for.
        Database::sql(
            'INSERT INTO `hilos_analytics_ws_connection` (`browser_session_id`, `accept_key`, `opened_ts`) VALUES '
            . implode(', ', array_map(
                static fn (int $tab): string => "({$sessionId}, 'crowd-{$tab}', " . self::OPENED_TS . ')',
                range(1, AnalyticsWsConnectionReader::MAX_PAGE_ROWS),
            )),
        );
        $this->assertCount(1, $this->reader->forSession($sessionId, 0, 0));
        $this->assertCount(AnalyticsWsConnectionReader::MAX_PAGE_ROWS, $this->reader->forSession($sessionId, 0, PHP_INT_MAX));
    }

    /**
     * Gives the case a fresh runtime with these reachable nodes and connections.
     *
     * @param list<string> $nodes Nodes of the register, all reachable
     * @param list<string> $tabs Accept keys the connection registry holds
     * @throws HilosException When a row cannot be written
     */
    private function mountRuntime(array $nodes, array $tabs): void
    {
        Hilos::$rt = new WsConnectionReaderTestRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        foreach ($nodes as $node) {
            $this->publishNode($node, true);
        }
        foreach ($tabs as $tab) {
            Hilos::$rt->connectionsRegistry()?->actions->register($tab, null);
        }
    }

    /**
     * Writes a row of the register as the master does, outside any agent.
     *
     * @param string $node Node id
     * @param bool $online Whether this node's master reaches it
     * @throws HilosException When the row cannot be written
     */
    private function publishNode(string $node, bool $online): void
    {
        ExecutionContext::run(
            new ExecutionFrame(),
            static fn () => Hilos::$rt?->hilosClusterNodes->actions->publish(
                $node, 'Node ' . $node, NodeRole::Master->value, [], null, $online, 1.0,
            ),
        );
    }

    /**
     * Opens tabs of the case's session at {@see self::OPENED_TS} and loads the file of their node.
     *
     * @param AnalyticsCollector $master Collector of the master that takes the connections
     * @param string $node Node of that master
     * @param string ...$tabs Accept keys
     * @throws HilosException When the file cannot be loaded
     */
    private function openTabs(AnalyticsCollector $master, string $node, string ...$tabs): void
    {
        $worker = new AnalyticsCollector();
        foreach ($tabs as $tab) {
            $master->openWsConnection($tab, '203.0.113.7');
            $worker->attachWsConnectionToBrowserSession($tab, self::TOKEN, null, null);
        }
        $worker->flush();
        $this->loadBatch($master, $node, self::OPENED_TS);
    }

    /**
     * Loads everything the collectors sent as one file of a node, its records at one moment.
     *
     * @param AnalyticsCollector $collector Collector whose batch is due
     * @param string $node Node of the file
     * @param int $ts Moment of every record of the file
     * @param ?Closure(array<string, mixed>): bool $keep Records that reached the file, null for all
     * @return int Records that did not reach the file
     * @throws HilosException When the file cannot be loaded
     */
    private function loadBatch(AnalyticsCollector $collector, string $node, int $ts, ?Closure $keep = null): int
    {
        $collector->flush();
        $sent = array_map(
            static fn (string $line): array => [...json_decode($line, true, flags: JSON_THROW_ON_ERROR), AnalyticsJournalRecord::KEY_TS => $ts],
            $this->queuedJournalLines(),
        );
        $kept = array_values(array_filter($sent, $keep ?? static fn (): bool => true));
        $this->loadRecords($node, $kept);

        return count($sent) - count($kept);
    }

    /**
     * @param string $node Node of the file
     * @param list<array<string, mixed>> $records Records of the file
     * @throws HilosException When the file cannot be loaded
     */
    private function loadRecords(string $node, array $records): void
    {
        $this->fileNumber++;
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load(
            $node,
            sprintf('%012d-0000000000000000.jsonl', $this->fileNumber),
            array_map(static fn (array $record): string => (string)AnalyticsJournalRecord::encode($record), $records),
        );
        $this->assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
    }

    /**
     * @param string $tab Accept key
     * @param int $ts Moment of the action
     * @return array<string, mixed> An action of the tab outside any page
     */
    private function action(string $tab, int $ts): array
    {
        return AnalyticsJournalRecord::userAction(md5($tab), $tab, null, 'send', null, $ts);
    }

    /**
     * @return array<string, list<?int|bool|AnalyticsWsConnectionState>> Evidence of the case's session by accept key
     * @throws HilosException When the evidence cannot be read
     */
    private function facts(): array
    {
        return $this->factsOf($this->reader->forSession($this->sessionId(self::TOKEN)));
    }

    /**
     * @param list<AnalyticsWsConnectionEvidence> $evidence Connections as they were read
     * @return array<string, list<?int|bool|AnalyticsWsConnectionState>> Their facts in the same order, by accept key
     * @throws DatabaseException When a connection cannot be looked up
     */
    private function factsOf(array $evidence): array
    {
        $facts = [];
        foreach ($evidence as $connection) {
            Database::sql('SELECT `accept_key` FROM `hilos_analytics_ws_connection` WHERE `id` = ?', [$connection->connectionId]);
            $facts[(string)Database::field('accept_key')] = [
                $connection->openedTs, $connection->lastPresentTs, $connection->closedTs, $connection->endedByTs,
                $connection->state, $connection->incomplete,
            ];
        }

        return $facts;
    }

    /**
     * @param string $token Browser session token
     * @return int Row number of the session
     * @throws DatabaseException When the session cannot be looked up
     */
    private function sessionId(string $token): int
    {
        Database::sql('SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ?', [$token]);

        return (int)Database::field('id');
    }

    /**
     * @return list<array<string, mixed>> Connection rows as they are stored
     * @throws DatabaseException When the query fails
     */
    private function storedConnections(): array
    {
        Database::sql('SELECT * FROM `hilos_analytics_ws_connection` ORDER BY `id`');

        return Database::rows();
    }
}

/** Presence-stage row with nothing of its own. */
final class WsConnectionReaderTestConnection extends StateHilosConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row, with nothing of its own to read
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination, given nothing of its own
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update, with nothing of its own to apply
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** @extends StateHilosConnections<WsConnectionReaderTestConnection> */
final class WsConnectionReaderTestStates extends StateHilosConnections
{
    public const string STATE_CLASS = WsConnectionReaderTestConnection::class;
}

/** @extends HilosConnection<WsConnectionReaderTestConnection> */
final class WsConnectionReaderTestItem extends HilosConnection
{
}

/** @extends HilosConnectionActions<WsConnectionReaderTestItem> */
final class WsConnectionReaderTestItemActions extends HilosConnectionActions
{
}

/** @extends HilosConnectionsActions<WsConnectionReaderTestItem, WsConnectionReaderTestConnections> */
final class WsConnectionReaderTestCollectionActions extends HilosConnectionsActions
{
}

/** @extends HilosConnections<WsConnectionReaderTestItem, WsConnectionReaderTestCollectionActions> */
final class WsConnectionReaderTestConnections extends HilosConnections
{
    /**
     * @param RtState $state Backing state row
     * @return WsConnectionReaderTestItem View item over the row
     */
    protected function createRtItem(RtState $state): WsConnectionReaderTestItem
    {
        /** @var WsConnectionReaderTestConnection $state */
        return new WsConnectionReaderTestItem($state);
    }
}

/** Runtime of a project that mounts its connections beside the framework's node register. */
final class WsConnectionReaderTestRtContext extends RtContext
{
    public const string connections = 'wsConnectionReaderTestConnections';

    /** Mounts the connections with the write API the cases register tabs through. */
    public function configure(): void
    {
        $this->_stateCollections[self::connections] = WsConnectionReaderTestStates::init();
        $this->setRepresent(
            self::connections,
            WsConnectionReaderTestConnections::class,
            WsConnectionReaderTestCollectionActions::class,
            WsConnectionReaderTestItemActions::class,
        );
    }
}
