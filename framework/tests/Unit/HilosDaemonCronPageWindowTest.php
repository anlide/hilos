<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosDaemonAgent;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\Definition\ViewportTable;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableViewportCountDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\TableConstants;
use Hilos\DaemonSection\ClusterDaemonNodeSlot;
use Hilos\DaemonSection\ClusterDaemonNodeView;
use Hilos\DaemonSection\ClusterDaemonPictureMirror;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\DaemonSection\DaemonCronPicture;
use Hilos\DaemonSection\DaemonCronRulePicture;
use Hilos\DaemonSection\DaemonProcessRoster;
use Hilos\DaemonSection\NodeDaemonPicture;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\Daemon\AbstractHilosDaemonCronPage;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections;
use Hilos\Runtime\State\Item\HilosConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Daemon\HilosDaemonCronTable;
use Hilos\Tables\Daemon\HilosDaemonCronTableRow;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\TestCase;

/** Node data changes resend whole pages; changed rules resend only open cron windows. */
final class HilosDaemonCronPageWindowTest extends TestCase
{
    private const string VIEWER = 'cron-viewer';
    private const string OTHER_VIEWER = 'other-viewer';

    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;
    private ?TableContext $previousTable = null;
    private ?RtContext $previousRt = null;
    private ?ClusterContext $previousCluster = null;

    /** Installs isolated delivery and connection sources. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousTable = Hilos::$table;
        $this->previousRt = Hilos::$rt;
        $this->previousCluster = Hilos::$cluster;
        ClusterDaemonPictureMirror::forgetPicture();
        AbstractHilosDaemonCronPage::onPictureForgotten();
        Hilos::$sr = new SignalRouter();
        Hilos::$browser = new DaemonCronWindowTestBrowser();
        Hilos::$rt = new DaemonCronWindowRtContext();
        Hilos::$rt->configure();
        Hilos::$cluster = null;
        ClusterDaemonPictureMirror::addViewer(self::VIEWER);
        ClusterDaemonPictureMirror::addViewer(self::OTHER_VIEWER);
        Hilos::$sr->subscribeToPage(HilosPageConstants::HILOS_DAEMON_CRON,
            new WebSocketPageSubscribeSignalDTO(self::VIEWER, HilosPageConstants::HILOS_DAEMON_CRON,
                [HilosPageRouteParams::HILOS_DAEMON_NODE_ID => 'n1']));
        Hilos::$sr->setTableViewport(self::VIEWER, new TableViewportSubscription(HilosDaemonCronTable::TABLE, filter: ['node' => 'n1']));
    }

    /** Clears page comparisons and restores the previous facade sources. */
    protected function tearDown(): void
    {
        ClusterDaemonPictureMirror::forgetPicture();
        AbstractHilosDaemonCronPage::onPictureForgotten();
        foreach (ClusterDaemonPictureMirror::viewerKeys() as $key) {
            ClusterDaemonPictureMirror::removeViewer($key);
        }
        Hilos::$sr = $this->previousRouter;
        Hilos::$browser = $this->previousBrowser;
        Hilos::$table = $this->previousTable;
        Hilos::$rt = $this->previousRt;
        Hilos::$cluster = $this->previousCluster;
        parent::tearDown();
    }

    public function testOnlyCronChangesPublishMutationsAndForgetAllowsTheSamePictureAgain(): void
    {
        $agent = new DaemonCronWindowTestAgent();
        $cron = new DaemonCronPicture(null, [new DaemonCronRulePicture(null, 'cleanup', '* * * * *', null, 120000)]);
        $agent->onSignalAgent(new AgentSignalData($this->portion($cron)), 'collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
        self::assertNull($this->browser()->rowMutations[0]->row?->toArray()['lastRunAt']);
        self::assertSame(120000, $this->browser()->rowMutations[0]->row?->toArray()['nextRunAt']);

        $this->browser()->mutations = [];
        $agent->onSignalAgent(new AgentSignalData($this->portion($cron)), 'collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
        $agent->onSignalAgent(
            new AgentSignalData($this->portion($cron, processes: true)),
            'collector',
            HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION,
        );
        self::assertSame([], $this->browser()->mutations);

        $changed = new DaemonCronPicture(null, [new DaemonCronRulePicture(null, 'cleanup', '* * * * *', 120000, 180000)]);
        $agent->onSignalAgent(new AgentSignalData($this->portion($changed)), 'collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
        self::assertSame('/cleanup', $this->browser()->rowMutations[1]->rowKey);
        self::assertSame(120000, $this->browser()->rowMutations[1]->row?->toArray()['lastRunAt']);
        self::assertSame(180000, $this->browser()->rowMutations[1]->row?->toArray()['nextRunAt']);

        $this->browser()->mutations = [];
        $agent->onStop();
        $agent->onSignalAgent(new AgentSignalData($this->portion($changed)), 'collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
    }

    /**
     * A node becoming silent refreshes its page even when its rules have not changed.
     *
     * @throws HilosException When the picture handler or schedule fixture fails
     */
    public function testSilentNodePublishesItsDataWithoutAnotherWindow(): void
    {
        $this->subscribe(self::VIEWER, 'n1');
        $agent = new DaemonCronWindowTestAgent();
        $cron = new DaemonCronPicture(null, [new DaemonCronRulePicture(null, 'cleanup', '* * * * *', null, 120000)]);
        $this->deliverNodes($agent, [$this->node('n1', true, $cron)]);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->pageData);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
        $this->browser()->mutations = [];

        $this->browser()->pageData = [];
        $this->deliverNodes($agent, [$this->node('n1', false, $cron)]);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->pageData);
        self::assertSame([], $this->browser()->mutations);
        self::assertSame([
            'clustered' => false, 'state' => 'silent', 'silentSince' => 10000, 'role' => 'master',
            'clock' => null,
            'name' => null,
        ],
            $this->browser()->pagePayloads[1]->data['node']);

        $this->browser()->pageData = [];
        $this->deliverNodes($agent, [$this->node('n1', false, $cron)]);
        self::assertSame([], $this->browser()->pageData);
        self::assertSame([], $this->browser()->mutations);

        $agent->onStop();
        $this->deliverNodes($agent, [$this->node('n1', false, $cron)]);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->pageData);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
    }

    /**
     * A portion changing another node refreshes only that node's subscribers.
     *
     * @throws HilosException When the picture handler or schedule fixture fails
     */
    public function testOtherNodeStateChangeDoesNotResendThisNodesPage(): void
    {
        $this->subscribe(self::VIEWER, 'n1');
        $this->subscribe(self::OTHER_VIEWER, 'n2');
        $agent = new DaemonCronWindowTestAgent();
        $cron = new DaemonCronPicture(null, []);
        $this->deliverNodes($agent, [$this->node('n1', true, $cron), $this->node('n2', true, $cron)]);
        $this->browser()->pageData = [];
        $this->browser()->mutations = [];

        $this->deliverNodes($agent, [$this->node('n2', false, $cron)], false);

        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::OTHER_VIEWER]], $this->browser()->pageData);
        self::assertSame([], $this->browser()->mutations);
    }

    /**
     * The first empty schedule report refreshes the page; subsequent rules need only a window.
     *
     * @throws HilosException When the picture handler or schedule fixture fails
     */
    public function testFirstCronReportPublishesDataButLaterRuleChangesPublishOnlyMutations(): void
    {
        $this->subscribe(self::VIEWER, 'n1');
        $agent = new DaemonCronWindowTestAgent();
        $this->deliverNodes($agent, [$this->node('n1', true, null)]);
        $this->browser()->pageData = [];
        $this->browser()->mutations = [];

        $this->deliverNodes($agent, [$this->node('n1', true, new DaemonCronPicture(null, []))]);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->pageData);
        self::assertSame([], $this->browser()->mutations);

        $this->browser()->pageData = [];
        $cron = new DaemonCronPicture(null, [new DaemonCronRulePicture(null, 'cleanup', '* * * * *', null, 120000)]);
        $this->deliverNodes($agent, [$this->node('n1', true, $cron)]);
        self::assertSame([], $this->browser()->pageData);
        self::assertSame([[HilosPageConstants::HILOS_DAEMON_CRON, self::VIEWER]], $this->browser()->mutations);
    }

    /**
     * A subscription with no live connection receives no whole-page resend.
     *
     * @throws HilosException When the picture handler fails
     */
    public function testClosedConnectionIsSkippedForWholePageResend(): void
    {
        $this->subscribe(self::VIEWER, 'n1', false);
        $agent = new DaemonCronWindowTestAgent();

        $this->deliverNodes($agent, [$this->node('n1', false, null)]);

        self::assertSame([], $this->browser()->pageData);
    }

    public function testPictureChangesKeepSearchAndSortThroughTheLiveClassifierAndNullTransitions(): void
    {
        Hilos::$table = new DaemonCronWindowTableContext();
        Hilos::$table->configure();
        $table = new HilosDaemonCronTable();
        $agent = new DaemonCronWindowTestAgent();
        foreach ([TableConstants::ORDER_ASC, TableConstants::ORDER_DESC] as $direction) {
            $this->browser()->classifyMutations = false;
            $this->deliverNodes($agent, [$this->node('n1', true, $this->searchedCron(200000))]);
            $this->browser()->classifyMutations = true;
            foreach ([null, 200000] as $nextRunAt) {
                $query = new TableQueryDTO(
                    search: 'JOB',
                    sort: TableSortOrderDTO::of(new TableSortDTO('nextRunAt', $direction)),
                    limit: 10,
                    filter: ['node' => 'n1', 'search' => 'JOB'],
                );
                $snapshot = $table->getPage($query);
                $viewport = new TableViewportSubscription(
                    HilosDaemonCronTable::TABLE, filter: $query->filter, sort: $query->sort, limit: 10,
                );
                $wireRows = [];
                $anchors = [];
                foreach ($snapshot->rows as $row) {
                    $wireRows[$row->requireRowKey()] = ['rowKey' => $row->requireRowKey(), 'slots' => ['rule' => $row->toArray()]];
                    $anchors[$row->requireRowKey()] = $table->anchorForRow($row, $query);
                    self::assertSame($row->toArray(), $this->browser()->hideForViewer($row->toArray(), $table->wireFields()));
                }
                $viewport->recordWindow(
                    $wireRows, $snapshot->totalCount, true, $anchors, $snapshot->frame, $snapshot->rowsBefore,
                );
                Hilos::$sr->setTableViewport(self::VIEWER, $viewport);
                $this->deliverNodes($agent, [$this->node('n1', true, $this->searchedCron($nextRunAt))]);
                $this->browser()->flushToSignalRouter();

                $deltas = [];
                while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                    self::assertSame(self::VIEWER, $signal->data->targetAcceptKey);
                    $payload = $signal->data->data;
                    if ($payload instanceof TableViewportDeltaDTO) {
                        $deltas[] = $payload;
                    } else {
                        self::assertInstanceOf(TableViewportCountDTO::class, $payload);
                        self::assertSame(3, $payload->totalCount);
                    }
                }
                self::assertCount(1, $deltas);
                self::assertSame(TableViewportDeltaDTO::KIND_ROW_MOVED, $deltas[0]->kind);
                self::assertSame('b/job%20beta', $deltas[0]->rowKey);
                self::assertSame($nextRunAt, $deltas[0]->row['slots']['rule']['nextRunAt']);
                self::assertSame('b', $deltas[0]->row['slots']['rule']['agentId']);
                self::assertSame('job beta', $deltas[0]->row['slots']['rule']['name']);
                $expected = $direction === TableConstants::ORDER_ASC
                    ? ($nextRunAt === null ? ['a/job%20alpha', 'b/job%20beta', 'job-worker/rotate']
                        : ['b/job%20beta', 'a/job%20alpha', 'job-worker/rotate'])
                    : ($nextRunAt === null ? ['a/job%20alpha', 'job-worker/rotate', 'b/job%20beta']
                        : ['a/job%20alpha', 'b/job%20beta', 'job-worker/rotate']);
                self::assertSame(array_search('b/job%20beta', $expected, true), $deltas[0]->position);
                self::assertSame($expected, array_map(static fn($row): string|int => $row->getRowKey(), $table->getPage($query)->rows));
                self::assertSame($query->filter, Hilos::$sr->getTableViewport(self::VIEWER, HilosDaemonCronTable::TABLE)->filter);
                self::assertSame($query->sort, Hilos::$sr->getTableViewport(self::VIEWER, HilosDaemonCronTable::TABLE)->sort);
                self::assertTrue($table->containsRow('b/job%20beta', $table->scopeSearch($query)));
                self::assertTrue($table->containsRow('job-worker/rotate', $table->scopeSearch($query)));
                self::assertFalse($table->containsRow('c/ignored', $table->scopeSearch($query)));
            }
        }
    }

    public function testRecoveredAndRequestedWindowsNameTheOrderCronActuallyServes(): void
    {
        Hilos::$table = new DaemonCronWindowTableContext();
        Hilos::$table->configure();
        ClusterDaemonPictureMirror::applyPortion($this->portion($this->searchedCron(200000)));
        $this->subscribe(self::VIEWER, 'n1');
        $page = HilosPageConstants::HILOS_DAEMON_CRON;
        $tableKey = HilosDaemonCronTable::TABLE;
        $filter = [HilosDaemonCronTable::FILTER_NODE => 'n1'];
        $single = TableSortOrderDTO::of(new TableSortDTO(HilosDaemonCronTableRow::name));
        $unoffered = TableSortOrderDTO::of($single->last(), new TableSortDTO(HilosDaemonCronTableRow::nextRunAt));
        $held = new TableViewportSubscription($tableKey, filter: $filter, sort: $unoffered, limit: 1, pageIndex: 1);
        Hilos::$sr->setTableViewport(self::VIEWER, $held);

        Hilos::$sr->withPageAnswerContext(self::VIEWER, function () use ($page): void {
            $payload = $this->browser()->buildSubscribeSnapshot(
                $page, self::VIEWER, new PageRouteParams([HilosPageRouteParams::HILOS_DAEMON_NODE_ID => 'n1']),
            );
            Hilos::$sr->queueSignal(
                signalSource: new SignalSource(SignalSource::WORKER),
                signalType: new SignalType(SignalTypeConstants::WS_USER),
                signalName: new SignalName(SignalTypeConstants::PAGE_RESPONSE),
                signalData: new WebSocketSignalData(data: new PageResponseSignalData($page, $payload), targetAcceptKey: self::VIEWER),
            );
        });
        self::assertSame([], $held->rowIds());
        self::assertNull($held->hasRowsAfterByCount(4, true));

        $response = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(WebSocketSignalData::class, $response);
        self::assertInstanceOf(PageResponseSignalData::class, $response->data);
        $section = $response->data->payload->windows[$tableKey];
        self::assertSame($held, Hilos::$sr->getTableViewport(self::VIEWER, $tableKey));
        self::assertSame($unoffered, $held->sort);
        $record = [$held->rowIds(), $held->lastAnchor(), $held->hasRowsAfterByCount(4, true), $held->hasRowsAfterByCount(2, true)];

        self::assertTrue($this->browser()->sendTableWindow($page, self::VIEWER, $held, 'restored-order'));
        $response = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(WebSocketSignalData::class, $response);
        self::assertInstanceOf(TableWindowSignalData::class, $response->data);
        self::assertSame('restored-order', $response->data->requestId);
        $window = $response->data->toArray();
        foreach ([
            TableWindowSignalData::rows, TableWindowSignalData::sort, TableWindowSignalData::firstAnchor,
            TableWindowSignalData::lastAnchor, TableWindowSignalData::rowsBefore,
            TableWindowSignalData::hasRowsBefore, TableWindowSignalData::hasRowsAfter,
        ] as $field) {
            self::assertSame($section[$field], $window[$field], $field);
        }
        self::assertSame(['b/job%20beta'], array_column($section[TableWindowSignalData::rows], PagePayload::rowKey));
        self::assertSame(['rowKey' => 'b/job%20beta'], $section[TableWindowSignalData::firstAnchor]);
        self::assertSame($section[TableWindowSignalData::firstAnchor], $section[TableWindowSignalData::lastAnchor]);
        self::assertSame(1, $section[TableWindowSignalData::rowsBefore]);
        self::assertTrue($section[TableWindowSignalData::hasRowsBefore]);
        self::assertTrue($section[TableWindowSignalData::hasRowsAfter]);
        self::assertSame([], $section[TableWindowSignalData::sort]);
        self::assertSame([['b/job%20beta'], null, true, false], $record);
        self::assertTrue($held->withRendered([HilosDaemonCronTableRow::name], [])->hasRowsAfterByCount(4, true));

        Hilos::$sr->oweTableWindow(self::VIEWER, $tableKey);
        $this->browser()->classifyMutations = true;
        $liveSort = $unoffered;
        $this->browser()->publishTableMutations($page, self::VIEWER, $tableKey, static function (
            ViewportTable $table, TableQueryDTO $query,
        ) use (&$liveSort): array {
            $liveSort = $query->sort;
            return [];
        });
        self::assertNull($liveSort);
        $this->browser()->flushToSignalRouter();
        $response = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(WebSocketSignalData::class, $response);
        self::assertInstanceOf(TableWindowSignalData::class, $response->data);
        unset($window[TableWindowSignalData::requestId]);
        self::assertSame($window, $response->data->toArray());
        self::assertFalse(Hilos::$sr->isTableWindowOwed(self::VIEWER, $tableKey));

        $ordered = new TableViewportSubscription($tableKey, filter: $filter, sort: $single, limit: 1, pageIndex: 1);
        Hilos::$sr->setTableViewport(self::VIEWER, $ordered);
        self::assertTrue($this->browser()->sendTableWindow($page, self::VIEWER, $ordered));
        $response = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(WebSocketSignalData::class, $response);
        self::assertInstanceOf(TableWindowSignalData::class, $response->data);
        self::assertSame($single->toArray(), $response->data->toArray()[TableWindowSignalData::sort]);
        self::assertSame(['a/job%20alpha'], $ordered->rowIds());
        self::assertSame(['name' => 'job alpha', 'rowKey' => 'a/job%20alpha'], $ordered->lastAnchor()?->values);
        self::assertNull($ordered->hasRowsAfterByCount(4, true));
    }

    /**
     * @param ?int $nextRunAt Next run of the changing rule
     * @return DaemonCronPicture Search matches by name and agent id, beside an excluded changing row
     */
    private function searchedCron(?int $nextRunAt): DaemonCronPicture
    {
        return new DaemonCronPicture(null, [
            new DaemonCronRulePicture('a', 'job alpha', '* * * * *', null, 300000),
            new DaemonCronRulePicture('b', 'job beta', '* * * * *', null, $nextRunAt),
            new DaemonCronRulePicture('c', 'ignored', '* * * * *', $nextRunAt, 400000),
            new DaemonCronRulePicture('job-worker', 'rotate', '* * * * *', null, null),
        ]);
    }

    /**
     * @param DaemonCronWindowTestAgent $agent Page agent receiving the portion
     * @param list<ClusterDaemonNodeView> $nodes Node views in the portion
     * @param bool $snapshot Whether the portion replaces the mirror
     * @throws HilosException When the picture handler fails
     */
    private function deliverNodes(DaemonCronWindowTestAgent $agent, array $nodes, bool $snapshot = true): void
    {
        $portion = new DaemonClusterPicturePortionSignalData($snapshot, $nodes);
        $agent->onSignalAgent(new AgentSignalData($portion), 'collector', HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION);
    }

    /**
     * @param string $nodeId Node id
     * @param bool $online Whether the node is online
     * @param ?DaemonCronPicture $cron Last schedule, or not yet reported
     * @return ClusterDaemonNodeView Reported node
     */
    private function node(string $nodeId, bool $online, ?DaemonCronPicture $cron): ClusterDaemonNodeView
    {
        return new ClusterDaemonNodeView($nodeId, $online, new ClusterDaemonNodeSlot(
            $nodeId, new NodeDaemonPicture($nodeId, NodeRole::Master, 10, cron: $cron), 10,
        ));
    }

    /**
     * @param string $acceptKey Viewer connection
     * @param string $nodeId Node named by the page
     * @param bool $connected Whether its connection row is still live
     */
    private function subscribe(string $acceptKey, string $nodeId, bool $connected = true): void
    {
        Hilos::$sr?->subscribeToPage(HilosPageConstants::HILOS_DAEMON_CRON,
            new WebSocketPageSubscribeSignalDTO($acceptKey, HilosPageConstants::HILOS_DAEMON_CRON,
                [HilosPageRouteParams::HILOS_DAEMON_NODE_ID => $nodeId]));
        if ($connected) {
            Hilos::$rt?->connectionsSource()?->add(DaemonCronWindowConnection::create($acceptKey, null));
        }
    }

    /**
     * @param DaemonCronPicture $cron Cron section in the node frame
     * @param bool $processes Whether an unrelated process section has arrived
     * @return DaemonClusterPicturePortionSignalData Whole node portion
     */
    private function portion(DaemonCronPicture $cron, bool $processes = false): DaemonClusterPicturePortionSignalData
    {
        $picture = new NodeDaemonPicture(
            'n1',
            NodeRole::Master,
            10,
            $processes ? new DaemonProcessRoster([], [], 0) : null,
            $cron,
        );

        return new DaemonClusterPicturePortionSignalData(true, [
            new ClusterDaemonNodeView('n1', true, new ClusterDaemonNodeSlot('n1', $picture, 10)),
        ]);
    }

    /** @return DaemonCronWindowTestBrowser Mounted browser spy */
    private function browser(): DaemonCronWindowTestBrowser
    {
        self::assertInstanceOf(DaemonCronWindowTestBrowser::class, Hilos::$browser);
        return Hilos::$browser;
    }
}

final class DaemonCronWindowTestAgent extends AbstractHilosDaemonAgent
{
}

final class DaemonCronWindowTestBrowser extends IdentityTestBrowser
{
    /** Route picture mutations through the real browser classifier for its focused coverage. */
    public bool $classifyMutations = false;

    /** @var list<array{string, string}> Delivered page and connection pairs */
    public array $mutations = [];

    /** @var list<array{string, string}> Re-answered page and connection pairs */
    public array $pageData = [];

    /** @var list<TableRowMutationDTO> Actual row changes sent for the held viewport */
    public array $rowMutations = [];

    /** @var list<PagePayload> Actual data-only page answers */
    public array $pagePayloads = [];

    public function __construct()
    {
        parent::__construct(userId: 1, admin: true);
        $this->bindHilosFacade(DaemonCronWindowTestHilos::class);
    }

    /** Records data-only publications and asserts the page never re-sends a window in them. */
    public function publishPageData(string $page, string $acceptKey, Closure $build, array $fields): void
    {
        $payload = $build();
        if ($payload->isEmpty()) {
            return;
        }
        TestCase::assertSame(['data'], array_keys($payload->toArray()));
        $this->pageData[] = [$page, $acceptKey];
        $this->pagePayloads[] = $payload;
    }

    /** Records nonempty typed diffs and settles window debt when the simulated publication completes. */
    public function publishTableMutations(string $page, string $acceptKey, string $tableKey, Closure $build): void
    {
        if ($this->classifyMutations) {
            parent::publishTableMutations($page, $acceptKey, $tableKey, $build);

            return;
        }
        $viewport = Hilos::$sr?->getTableViewport($acceptKey, $tableKey);
        if ($viewport === null) {
            return;
        }
        $table = new HilosDaemonCronTable();
        $mutations = $build($table, new TableQueryDTO(filter: $viewport->filter));
        if ($mutations !== []) {
            $this->mutations[] = [$page, $acceptKey];
            array_push($this->rowMutations, ...$mutations);
        }
        Hilos::$sr?->clearTableWindowDebt($acceptKey, $tableKey);
    }

    /**
     * @param string $page Page being published
     * @return ?BrowserPageConfig Cron page publication metadata
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        return $page === HilosPageConstants::HILOS_DAEMON_CRON
            ? BrowserPageConfig::fromArray([BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_DAEMON_CRON])
            : null;
    }
}

/** Mounts the same Cron table for page answers and separate window requests. */
abstract class DaemonCronWindowTestHilos extends Hilos
{
    public const array PAGE_TABLES = [
        HilosPageConstants::HILOS_DAEMON_CRON => [HilosDaemonCronTable::TABLE => []],
    ];
}

final class DaemonCronWindowTableContext extends TableContext
{
    /** Registers the real cron table for browser classification. */
    public function configure(): void
    {
        $this->register(HilosDaemonCronTable::TABLE, new HilosDaemonCronTable());
    }
}

final class DaemonCronWindowConnection extends HilosConnection
{
    /** Initializes no project fields. */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $row Serialized connection, with no project fields */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /** @return array<string, mixed> No project fields */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $diff Project patch, with no project fields */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** @extends HilosConnections<DaemonCronWindowConnection> */
final class DaemonCronWindowConnections extends HilosConnections
{
    public const string STATE_CLASS = DaemonCronWindowConnection::class;
}

final class DaemonCronWindowRtContext extends RtContext
{
    public const string CONNECTIONS = 'daemonCronWindowConnections';

    /** Mounts the test's connection roster for live-viewer checks. */
    public function configure(): void
    {
        $this->_stateCollections[self::CONNECTIONS] = DaemonCronWindowConnections::init();
    }
}
