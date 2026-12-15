<?php

declare(strict_types=1);

namespace Hilos\Pages\Logs;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosLogsAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Log\ClusterLogIndexMirror;
use Hilos\Log\ClusterLogTotals;
use Hilos\Log\ClusterLogNodeSlot;
use Hilos\Log\LogKeySummary;
use Hilos\Log\LogRecentEntry;
use Hilos\Log\NodeLogIndex;
use Hilos\Pages\Logs\DTO\HilosLogsOverviewSignalData;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogNodesTableRow;
use JsonException;
use Hilos\Core\Page\PageRouteParams;

/**
 * Abstract Hilos admin page: logs overview (rotation batch metrics under the daemon log archive).
 *
 * Reads the CLUSTER's figures out of {@see ClusterLogIndexMirror} and keeps only what the overview
 * draws from them (HIL-756): the tiles' scalars and the full compatibility list of named nodes.
 * The node table receives its own bounded window of the same row projection. A directory walk would block it
 * on file I/O and could only ever see the node it happens to run on, which is one node's logs shown as
 * though they were the whole installation. The caching around the projection stays — a ~100ms throttle
 * plus a payload fingerprint so an unchanged picture is not rebroadcast. Live updates are pushed while
 * at least one subscriber is connected ({@see self::onAgentTick()}), invoked from
 * {@see AbstractHilosLogsAgent}.
 *
 * Every connection that subscribes is also counted as a viewer of the SECTION, which is what makes the
 * aggregator send anything at all; without that the mirror would stay empty and the page would have
 * nothing to project.
 *
 * Projects register a concrete empty subclass in the page factory (wiring only).
 */
abstract class AbstractHilosLogsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_LOGS;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS,
    ];

    /**
     * The log mirror supplies the figures; the cluster registry supplies current node names
     * and the frozen-replica mark for a picture whose owner stopped answering.
     */
    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    /**
     * @var int How far back the recent-failures panel looks, on both of its tabs. The window is
     *     applied HERE and not on the nodes (HIL-867): nodes report what they hold with their own
     *     stamps, and three clocks cutting three windows would show a different panel depending
     *     on whose frame arrived last.
     */
    private const int RECENT_WINDOW_SECONDS = 3600;

    /** @var int Rows each tab of the panel carries; past it that tab's counter reads "10+" */
    private const int RECENT_LIMIT = 10;

    /** @var string Hour of a moment, 24-hour clock without a leading zero */
    private const string HOUR_FORMAT = 'G';

    /** @var string Minute of a moment */
    private const string MINUTE_FORMAT = 'i';

    /** @var string Second of a moment */
    private const string SECOND_FORMAT = 's';

    /** @var string Key the merge sorts a failure by, dropped before the row goes on the wire */
    private const string SORTED_BY = 'atMs';

    /** @var string Key the merge carries the wire row under while it sorts */
    private const string SORTED_ROW = 'row';

    /** @var array<string, true> WebSocket accept keys currently subscribed to this page */
    private static array $logsOverviewSubscribers = [];

    /**
     * Last wall time ({@see microtime()}) when a refresh ran; used for ~100ms throttle in
     * {@see self::onAgentTick()}.
     */
    private static ?float $lastIncrementalScanAt = null;

    /**
     * JSON fingerprint of the last overview payload; when unchanged after a tick rescan, broadcast is skipped.
     */
    private static string $lastOverviewFingerprint = '';

    /**
     * @var ?bool Whether the cluster's log stores could be read, null while no merged picture has arrived
     *
     * The third state is the transport's own and not a fault: an aggregator that is unplaced, moving
     * between nodes or simply not answering yet leaves the figures UNKNOWN, where false would report
     * every log store in the cluster as unreadable.
     */
    private static ?bool $logsOverviewAvailable = null;

    /** @var ?int Total rotation batch folders; null when metrics are unavailable. */
    private static ?int $logsOverviewTotalRotationsAllTime = null;

    /** @var ?string Latest rotation time (ISO 8601); null if none or unavailable. */
    private static ?string $logsOverviewLastRotationAt = null;

    /** @var ?int Distinct daemon stream basenames, the raw pair included (archive + live); null when unavailable */
    private static ?int $logKeysPerDaemon = null;

    /** @var ?int Sum of daemon log file sizes in bytes; null when unavailable */
    private static ?int $totalWeightDaemonKeysBytes = null;

    /** @var ?int Distinct agent-*.log basenames (archive + live); null when unavailable */
    private static ?int $logKeysPerAgent = null;

    /** @var ?int Sum of agent log file sizes in bytes; null when unavailable */
    private static ?int $totalWeightAgentKeysBytes = null;

    /** @var ?int Distinct worker + worker-monopolistic basenames; null when unavailable */
    private static ?int $logKeysPerWorker = null;

    /** @var ?int Sum of worker log file sizes in bytes; null when unavailable */
    private static ?int $totalWeightWorkerKeysBytes = null;

    /**
     * @var ?int Bytes written across the cluster over the last day; null while no stream's day
     *     window has filled, which is not the same answer as nothing having been written
     */
    private static ?int $logsOverviewGrowthBytesPerDay = null;

    /** @var ?int Streams whose day window is not a day old yet; null when unavailable */
    private static ?int $logsOverviewKeysWithoutGrowthWindow = null;

    /** @var ?int Rotation batches past their retention across the whole cluster; null when unavailable */
    private static ?int $logsOverviewBatchesDueForTakeout = null;

    /**
     * @var ?int Free bytes on the log filesystem of a single-node installation (HIL-869); null in
     *     a cluster, where every node answers for its own disk in its own row, and null when the
     *     filesystem did not answer
     */
    private static ?int $logsOverviewFilesystemFreeBytes = null;

    /** @var ?int Whole size of that same filesystem; null in a cluster or when not known */
    private static ?int $logsOverviewFilesystemTotalBytes = null;

    /** @var ?int Share of the volume that installation keeps free, in percent; null in a cluster */
    private static ?int $logsOverviewFreeSpaceThresholdPercent = null;

    /**
     * @var list<array{nodeId: string, nodeName: ?string, available: bool, lastRotationAt: ?string, liveBytes: ?int,
     *     archiveBytes: ?int, growthBytesPerDay: ?int, batchesDueForTakeout: ?int,
     *     filesystemFreeBytes: ?int, filesystemTotalBytes: ?int, freeSpaceThresholdPercent: ?int}>
     *     Full compatibility node list, independent of the table window; empty on standalone
     */
    private static array $logsOverviewNodes = [];

    /**
     * @var list<array{nodeId: string, nodeName: ?string, stream: string, at: string, message: string, traceFrames: ?int}>
     *     Rows of the errors tab of the recent-failures panel, newest first, already cut to the window and the limit
     */
    private static array $logsOverviewRecentErrors = [];

    /** @var bool Whether the list above was cut at the limit, so the errors tab's counter says "10+" */
    private static bool $logsOverviewRecentErrorsCapped = false;

    /**
     * @var list<array{nodeId: string, nodeName: ?string, stream: string, at: string, message: string, traceFrames: ?int}>
     *     Rows of the warnings tab, newest first, already cut to the window and the limit (HIL-868)
     */
    private static array $logsOverviewRecentWarnings = [];

    /** @var bool Whether the list above was cut at the limit, so the warnings tab's counter says "10+" */
    private static bool $logsOverviewRecentWarningsCapped = false;

    /**
     * Remove a connection from the subscriber set after {@see self::onUnsubscribe()} or when the connection
     * is already torn down (safety net; idempotent with {@see self::onUnsubscribe()}).
     *
     * Called from {@see AbstractHilosLogsAgent::onSignalConnectionClose()}, which is the path a
     * connection that went without a word arrives by - so the section's viewer count is dropped
     * here too, and not only on the orderly unsubscribe. Left counted, such a viewer would keep the
     * aggregator sending frames to a page nobody has open.
     *
     * @param string $acceptKey Target connection accept key
     */
    public static function removeSubscriber(string $acceptKey): void
    {
        unset(self::$logsOverviewSubscribers[$acceptKey]);
        ClusterLogIndexMirror::removeViewer($acceptKey);
    }

    /**
     * Worker tick hook for the Hilos logs agent: throttled incremental rescan (~100ms) and broadcast on change.
     *
     * @param PageAgentInterface $agent Hilos logs agent (for {@see PageAgentInterface::getAgentSignalSource()} when broadcasting)
     * @throws InvalidArgumentException When the overview signal cannot be named
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws LogicException When the overview cannot be fingerprinted
     * @throws InvalidFormatException When a table-window request id is malformed
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public static function onAgentTick(PageAgentInterface $agent): void
    {
        if (self::$logsOverviewSubscribers === []) {
            return;
        }

        $now = microtime(true);
        if (self::$lastIncrementalScanAt !== null && ($now - self::$lastIncrementalScanAt) < 0.1) {
            return;
        }
        self::$lastIncrementalScanAt = $now;

        self::refreshOverview();

        $fp = self::overviewFingerprint();
        if ($fp === self::$lastOverviewFingerprint) {
            return;
        }

        self::$lastOverviewFingerprint = $fp;
        self::broadcastOverviewToSubscribers($agent);
        self::resendWindows();
    }

    /**
     * Drop subscriber state when the client leaves this page (explicit unsubscribe or synthetic unsubscribe on navigate).
     *
     * @param string $acceptKey WebSocket accept key
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $this->logAgentInfo("hilos_logs onUnsubscribe acceptKey={$acceptKey}");
        self::removeSubscriber($acceptKey);
    }

    /**
     * Send the current overview snapshot over the WebSocket, ahead of the page_response frame.
     *
     * The overview rides a signal of its own and must reach the client before the frame that
     * releases the page, because that frame means the subscription is answered in full.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters (unused for this page)
     * @throws InvalidArgumentException When the overview signal cannot be named
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws LogicException When the overview cannot be fingerprinted
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->logAgentInfo("hilos_logs onSubscribe acceptKey={$acceptKey}");
        self::refreshOverview();
        // A newcomer must not mark a change as broadcast to viewers who still hold the old picture.
        if (self::$logsOverviewSubscribers === []) {
            self::$lastOverviewFingerprint = self::overviewFingerprint();
        }

        $frame = static::frameForViewer($acceptKey, self::buildLogsOverviewSignalData(), HilosLogsOverviewSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        $this->sendToUser(
            HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS,
            $acceptKey,
            $frame,
        );
    }

    /**
     * Register the connection for the live pushes of {@see self::onAgentTick()}, and count it as a
     * viewer of the section, once the answer leaves the worker.
     *
     * Both land only with the answer's frame, so a subscription that was refused, or a tab that left
     * before its frame went out, leaves neither a subscriber nor a viewer behind:
     * {@see self::removeSubscriber()} only ever hears about a connection that closed, and a viewer
     * counted for a page nobody was given would keep the aggregator sending frames for as long as
     * that socket lived.
     *
     * Waiting for the exit opens a gap: a tick between building this answer and its exit broadcasts
     * a newer picture to everybody but the newcomer, who is not a subscriber yet. So the record
     * compares the picture this answer showed - read here, from the same state the overview frame
     * was built from - with the one last broadcast, and forgets the mark when they differ: the
     * nearest tick then sends the current picture to every subscriber, the newcomer included.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters (unused for this page)
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws LogicException When the overview cannot be fingerprinted
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $shown = self::overviewFingerprint();
        $this->recordAudience($acceptKey, static function () use ($acceptKey, $shown): void {
            self::$logsOverviewSubscribers[$acceptKey] = true;
            ClusterLogIndexMirror::addViewer($acceptKey);
            if ($shown !== self::$lastOverviewFingerprint) {
                self::$lastOverviewFingerprint = '';
            }
        });
    }

    /**
     * Refresh the overview scalars from the cluster picture the mirror holds.
     *
     * Nothing is read from a disk and nothing is walked: the figures are the cluster's own
     * projection ({@see ClusterLogTotals}) of what every node reported, so this is a copy out of
     * memory, and the throttle in {@see self::onAgentTick()} now guards a fingerprint comparison
     * rather than an I/O cost.
     *
     * Two states are not figures at all and collapse to {@see self::setUnknownState()}: no picture
     * has arrived, and a picture in which no node has reported yet. The second is the same answer as
     * the first - nobody has told us anything - and reporting it as zeros would put a measurement on
     * the screen that no node ever took.
     *
     * The takeout figure is the one not taken out of {@see ClusterLogTotals}, because it is not a
     * total over the picture but a per-node verdict added up: each node judges its own archive and
     * reports the answer with its index (HIL-871), so this counter adds up those lists, less the
     * batches an operator already confirmed taking out, using the shared node projection, and moves
     * when a node re-reports, not when this page next looks at a clock.
     *
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function refreshOverview(): void
    {
        // TODO: This payload uses the first portion of the cluster picture before the full snapshot;
        // a node missing from that portion reads as absent. Known exception to
        // docs/agents/signals/work-in-portions.md, "Part Or Whole".
        // The owner chose (17.10.2026, HIL-1529) to see it live before deciding between waiting
        // for the full snapshot, as the Daemon overview does in
        // framework/backend/Pages/Daemon/DTO/HilosDaemonOverviewData.php::fromPicture(),
        // and marking the portion as "still gathering".
        $index = ClusterLogIndexMirror::index();
        $totals = $index?->totals();
        if ($index === null || $totals === null || $totals->nodeCount === 0) {
            self::setUnknownState();

            return;
        }
        if ($totals->unavailableNodeCount === $totals->nodeCount) {
            self::setUnavailableState();

            return;
        }

        self::$logsOverviewAvailable = true;
        self::$logsOverviewTotalRotationsAllTime = $totals->batchCount;
        self::$logsOverviewLastRotationAt = self::rotationAt($totals->lastRotationAt);
        self::$logKeysPerDaemon = self::countOf($totals, LogKeySummary::CLASS_DAEMON);
        self::$totalWeightDaemonKeysBytes = self::bytesOf($totals, LogKeySummary::CLASS_DAEMON);
        self::$logKeysPerAgent = self::countOf($totals, LogKeySummary::CLASS_AGENT);
        self::$totalWeightAgentKeysBytes = self::bytesOf($totals, LogKeySummary::CLASS_AGENT);
        self::$logKeysPerWorker = self::countOf($totals, LogKeySummary::CLASS_WORKER);
        self::$totalWeightWorkerKeysBytes = self::bytesOf($totals, LogKeySummary::CLASS_WORKER);
        self::$logsOverviewGrowthBytesPerDay = $totals->growthBytesPerDay;
        self::$logsOverviewKeysWithoutGrowthWindow = $totals->keysWithoutGrowthWindow;

        $batchesDueForTakeout = 0;
        $nodes = [];
        // A standalone installation keeps its single node's disk figures in the header.
        self::$logsOverviewFilesystemFreeBytes = null;
        self::$logsOverviewFilesystemTotalBytes = null;
        self::$logsOverviewFreeSpaceThresholdPercent = null;
        $clusterEnabled = Hilos::$cluster?->isEnabled() === true;
        foreach ($index->nodes() as $slot) {
            $row = HilosLogNodesTableRow::fromNode($slot);
            // Summed over every slot: a single-node installation draws no table, and the banner
            // above it still has to say the batches are waiting.
            $batchesDueForTakeout += $row->batchesDueForTakeout ?? 0;
            if (!$clusterEnabled) {
                self::fillFreeSpaceHeader($slot->index);

                continue;
            }
            $nodes[] = self::nodeRow($slot, $row);
        }
        self::$logsOverviewBatchesDueForTakeout = $batchesDueForTakeout;
        self::$logsOverviewNodes = $nodes;
        self::fillRecent($index->nodes(), time());
    }

    /**
     * Copies the standalone node's disk figures into the header (HIL-869).
     *
     * The mirror image of {@see self::nodeRow()}, and the reason there are two places at all: a
     * single-node installation draws no table, so a figure only its row could carry would never
     * reach the screen. Exactly one half is ever filled, the way the node list itself is empty in
     * precisely that installation.
     *
     * A node that could not be read leaves all three null, including the threshold it would have
     * resolved: a reading nobody took has no threshold to be judged against.
     *
     * @param NodeLogIndex $index Index of the standalone node, as it last reported it
     */
    private static function fillFreeSpaceHeader(NodeLogIndex $index): void
    {
        if (!$index->available) {
            return;
        }

        self::$logsOverviewFilesystemFreeBytes = $index->filesystemFreeBytes;
        self::$logsOverviewFilesystemTotalBytes = $index->filesystemTotalBytes;
        self::$logsOverviewFreeSpaceThresholdPercent = $index->freeSpaceThresholdPercent;
    }

    /**
     * Adapts the shared node projection to the full compatibility header, including its disk figures.
     *
     * @param ClusterLogNodeSlot $slot Node whose disk figures accompany the projection
     * @param HilosLogNodesTableRow $row Shared measurements with an epoch-millisecond rotation
     * @return array{nodeId: string, nodeName: ?string, available: bool, lastRotationAt: ?string, liveBytes: ?int,
     *     archiveBytes: ?int, growthBytesPerDay: ?int, batchesDueForTakeout: ?int,
     *     filesystemFreeBytes: ?int, filesystemTotalBytes: ?int, freeSpaceThresholdPercent: ?int}
     *     Full header entry with the existing ISO rotation format
     */
    private static function nodeRow(ClusterLogNodeSlot $slot, HilosLogNodesTableRow $row): array
    {
        return [
            HilosLogsOverviewSignalData::nodeId => $row->nodeId,
            HilosLogsOverviewSignalData::nodeName => $row->nodeName,
            HilosLogsOverviewSignalData::available => $row->available,
            HilosLogsOverviewSignalData::lastRotationAt => self::rotationAt(
                $row->lastRotationAt === null ? null : intdiv($row->lastRotationAt, TimeConstants::MS_PER_SECOND),
            ),
            HilosLogsOverviewSignalData::liveBytes => $row->liveBytes,
            HilosLogsOverviewSignalData::archiveBytes => $row->archiveBytes,
            HilosLogsOverviewSignalData::growthBytesPerDay => $row->growthBytesPerDay,
            HilosLogsOverviewSignalData::batchesDueForTakeout => $row->batchesDueForTakeout,
            HilosLogsOverviewSignalData::filesystemFreeBytes => $row->available ? $slot->index->filesystemFreeBytes : null,
            HilosLogsOverviewSignalData::filesystemTotalBytes => $row->available ? $slot->index->filesystemTotalBytes : null,
            HilosLogsOverviewSignalData::freeSpaceThresholdPercent => $row->available ? $slot->index->freeSpaceThresholdPercent : null,
        ];
    }

    /**
     * Merge every node's feeds into the two lists the panel draws, errors and warnings (HIL-867, HIL-868).
     *
     * Each list is cut to the limit on its own and says so on its own: a tab counts what it shows,
     * and warnings past the limit say nothing about how many errors there were.
     *
     * @param list<ClusterLogNodeSlot> $slots Every slot of the cluster picture
     * @param int $now Unix timestamp the window is measured back from
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function fillRecent(array $slots, int $now): void
    {
        $failures = self::recentRows($slots, $now, static fn (NodeLogIndex $index): array => $index->recentErrors);
        self::$logsOverviewRecentErrorsCapped = count($failures) > self::RECENT_LIMIT;
        self::$logsOverviewRecentErrors = array_slice($failures, 0, self::RECENT_LIMIT);

        $warnings = self::recentRows($slots, $now, static fn (NodeLogIndex $index): array => $index->recentWarnings);
        self::$logsOverviewRecentWarningsCapped = count($warnings) > self::RECENT_LIMIT;
        self::$logsOverviewRecentWarnings = array_slice($warnings, 0, self::RECENT_LIMIT);
    }

    /**
     * Merge one feed of every node into one list, newest first and cut to the window (HIL-867).
     *
     * The nodes report what they hold, stamped; the window is cut here, by the page's own clock,
     * so the panel says the same thing whichever node's frame arrived last. Newest first, and a
     * shared millisecond is broken by node and then by stream — without a second key two entries
     * of the same instant swap places from frame to frame and the list jitters on a quiet screen.
     *
     * The standalone slot is included even though its node table is hidden; a recent entry still
     * has to name the node and file to open.
     *
     * Both feeds go through this one method (HIL-868): the window, the order and the shape of a row
     * are the same question for errors and for warnings, and a second copy would part ways on the
     * first edit.
     *
     * @param list<ClusterLogNodeSlot> $slots Every slot of the cluster picture
     * @param int $now Unix timestamp the window is measured back from
     * @param Closure(NodeLogIndex): list<LogRecentEntry> $entriesOf Which feed of a node's index to read
     * @return list<array{nodeId: string, nodeName: ?string, stream: string, at: string, message: string, traceFrames: ?int}> Every row
     *     inside the window, newest first, not yet cut to the limit
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function recentRows(array $slots, int $now, Closure $entriesOf): array
    {
        $oldestShown = ($now - self::RECENT_WINDOW_SECONDS) * TimeConstants::MS_PER_SECOND;

        $rows = [];
        foreach ($slots as $slot) {
            $nodeId = $slot->nodeId;
            foreach ($entriesOf($slot->index) as $entry) {
                if ($entry->atMs < $oldestShown) {
                    continue;
                }

                $rows[] = [
                    self::SORTED_BY => $entry->atMs,
                    self::SORTED_ROW => [
                        HilosLogsOverviewSignalData::nodeId => $nodeId,
                        HilosLogsOverviewSignalData::nodeName => Hilos::$rt->hilosClusterNodes[$nodeId]?->name,
                        HilosLogsOverviewSignalData::stream => $entry->stream,
                        HilosLogsOverviewSignalData::at => self::failureAt($entry->atMs),
                        HilosLogsOverviewSignalData::message => $entry->message,
                        HilosLogsOverviewSignalData::traceFrames => $entry->traceFrames,
                    ],
                ];
            }
        }

        usort($rows, static fn (array $first, array $second): int => self::compareFailures($first, $second));

        return array_column($rows, self::SORTED_ROW);
    }

    /**
     * Orders two failures of the merged list: newest first, then by node, then by stream.
     *
     * @param array{atMs: int, row: array<string, mixed>} $first Failure to place
     * @param array{atMs: int, row: array<string, mixed>} $second Failure to place it against
     * @return int Negative when the first comes higher up the panel, positive when it comes lower
     */
    private static function compareFailures(array $first, array $second): int
    {
        if ($first[self::SORTED_BY] !== $second[self::SORTED_BY]) {
            return $second[self::SORTED_BY] <=> $first[self::SORTED_BY];
        }

        $firstRow = $first[self::SORTED_ROW];
        $secondRow = $second[self::SORTED_ROW];
        if ($firstRow[HilosLogsOverviewSignalData::nodeId] !== $secondRow[HilosLogsOverviewSignalData::nodeId]) {
            return strcmp(
                (string)$firstRow[HilosLogsOverviewSignalData::nodeId],
                (string)$secondRow[HilosLogsOverviewSignalData::nodeId],
            );
        }

        return strcmp(
            (string)$firstRow[HilosLogsOverviewSignalData::stream],
            (string)$secondRow[HilosLogsOverviewSignalData::stream],
        );
    }

    /**
     * The instant a failure was written, in the form the screen reads it in.
     *
     * Milliseconds are kept where {@see self::rotationAt()} has none to keep: two failures of one
     * second are ordered by them, and the panel prints seconds.
     *
     * @param int $atMs Unix milliseconds, as the node that wrote the line read them
     * @return string UTC ISO datetime with milliseconds and Z
     */
    private static function failureAt(int $atMs): string
    {
        $moment = new DateTimeImmutable('now', new DateTimeZone(TimeConstants::UTC_TIME_ZONE))
            ->setTimestamp(intdiv($atMs, TimeConstants::MS_PER_SECOND));

        return $moment
            ->setTime(
                (int)$moment->format(self::HOUR_FORMAT),
                (int)$moment->format(self::MINUTE_FORMAT),
                (int)$moment->format(self::SECOND_FORMAT),
                ($atMs % TimeConstants::MS_PER_SECOND) * TimeConstants::US_PER_MILLISECOND,
            )
            ->format(TimeConstants::ISO_UTC_MILLISECONDS_FORMAT);
    }

    /**
     * A rotation instant in the form the screen reads it in.
     *
     * @param ?int $timestamp Unix timestamp of the rotation, null when there was none
     * @return ?string UTC ISO datetime with .000Z, null when there was no rotation
     */
    private static function rotationAt(?int $timestamp): ?string
    {
        return $timestamp === null
            ? null
            : new DateTimeImmutable('now', new DateTimeZone(TimeConstants::UTC_TIME_ZONE))
                ->setTimestamp($timestamp)
                ->format(TimeConstants::ISO_UTC_MILLISECONDS_FORMAT);
    }

    /**
     * How many streams of one class the cluster holds.
     *
     * A class no node reported is absent from the map rather than present as a zero, and here it IS
     * zero: the picture has been taken, and it found none.
     *
     * @param ClusterLogTotals $totals Cluster summary to read
     * @param string $class Stream class, one of the {@see LogKeySummary} class values
     * @return int Streams of that class across the cluster
     */
    private static function countOf(ClusterLogTotals $totals, string $class): int
    {
        return $totals->streamCountByClass[$class] ?? 0;
    }

    /**
     * What the streams of one class weigh across the cluster.
     *
     * @param ClusterLogTotals $totals Cluster summary to read
     * @param string $class Stream class, one of the {@see LogKeySummary} class values
     * @return int Summed size in bytes of that class
     */
    private static function bytesOf(ClusterLogTotals $totals, string $class): int
    {
        return $totals->bytesByClass[$class] ?? 0;
    }

    /**
     * Reset overview scalars to the state that says no merged picture has arrived.
     *
     * Distinct from {@see self::setUnavailableState()} in exactly one field, and that field is the
     * whole difference between "we have not heard" and "we heard, and nothing can be read".
     */
    private static function setUnknownState(): void
    {
        self::setUnavailableState();
        self::$logsOverviewAvailable = null;
    }

    /**
     * Reset overview scalars when the log store cannot be read or env is missing.
     *
     * The compatibility header keeps its existing empty node list in this state. The windowed
     * table still projects every reported node, including unreadable stores.
     */
    private static function setUnavailableState(): void
    {
        self::$logsOverviewAvailable = false;
        self::$logsOverviewTotalRotationsAllTime = null;
        self::$logsOverviewLastRotationAt = null;
        self::$logKeysPerDaemon = null;
        self::$totalWeightDaemonKeysBytes = null;
        self::$logKeysPerAgent = null;
        self::$totalWeightAgentKeysBytes = null;
        self::$logKeysPerWorker = null;
        self::$totalWeightWorkerKeysBytes = null;
        self::$logsOverviewGrowthBytesPerDay = null;
        self::$logsOverviewKeysWithoutGrowthWindow = null;
        self::$logsOverviewBatchesDueForTakeout = null;
        self::$logsOverviewNodes = [];
        self::$logsOverviewFilesystemFreeBytes = null;
        self::$logsOverviewFilesystemTotalBytes = null;
        self::$logsOverviewFreeSpaceThresholdPercent = null;
        self::$logsOverviewRecentErrors = [];
        self::$logsOverviewRecentErrorsCapped = false;
        self::$logsOverviewRecentWarnings = [];
        self::$logsOverviewRecentWarningsCapped = false;
    }

    /**
     * Stable JSON fingerprint of the overview payload for change detection after a tick rescan.
     *
     * It covers EVERY field the payload carries, the per-node rows included, and that is the whole
     * point of it: a field left out of here is a field whose change never wakes a broadcast, so
     * the picture moves while the screen holds the old one and goes on looking alive. Nothing
     * fails in that case - which is why the fingerprint is built from the payload itself.
     * Node identities are included separately: when every store is unreadable, the compatibility
     * header clears its node list but the table still has rows whose membership can change.
     *
     * @return string JSON fingerprint of the header and the node set
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws LogicException When the overview contains a value JSON cannot encode
     */
    private static function overviewFingerprint(): string
    {
        try {
            return json_encode([
                self::buildLogsOverviewSignalData()->toArray(),
                Hilos::$cluster?->isEnabled() === true
                    ? array_map(static fn(ClusterLogNodeSlot $slot): string => $slot->nodeId, ClusterLogIndexMirror::index()?->nodes() ?? [])
                    : [],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException('Cannot fingerprint the logs overview picture', previous: $exception);
        }
    }

    /**
     * Build the WebSocket payload from cached static overview fields.
     */
    private static function buildLogsOverviewSignalData(): HilosLogsOverviewSignalData
    {
        return new HilosLogsOverviewSignalData(
            available: self::$logsOverviewAvailable,
            totalRotationsAllTime: self::$logsOverviewTotalRotationsAllTime,
            lastRotationAt: self::$logsOverviewLastRotationAt,
            logKeysPerDaemon: self::$logKeysPerDaemon,
            totalWeightDaemonKeysBytes: self::$totalWeightDaemonKeysBytes,
            logKeysPerAgent: self::$logKeysPerAgent,
            totalWeightAgentKeysBytes: self::$totalWeightAgentKeysBytes,
            logKeysPerWorker: self::$logKeysPerWorker,
            totalWeightWorkerKeysBytes: self::$totalWeightWorkerKeysBytes,
            growthBytesPerDay: self::$logsOverviewGrowthBytesPerDay,
            keysWithoutGrowthWindow: self::$logsOverviewKeysWithoutGrowthWindow,
            batchesDueForTakeout: self::$logsOverviewBatchesDueForTakeout,
            nodes: self::$logsOverviewNodes,
            recentErrors: self::$logsOverviewRecentErrors,
            recentErrorsCapped: self::$logsOverviewRecentErrorsCapped,
            recentWarnings: self::$logsOverviewRecentWarnings,
            recentWarningsCapped: self::$logsOverviewRecentWarningsCapped,
            filesystemFreeBytes: self::$logsOverviewFilesystemFreeBytes,
            filesystemTotalBytes: self::$logsOverviewFilesystemTotalBytes,
            freeSpaceThresholdPercent: self::$logsOverviewFreeSpaceThresholdPercent,
        );
    }

    /**
     * Push the current overview DTO to every tracked subscriber (after a fingerprint change on tick).
     *
     * @param PageAgentInterface $agent Hilos logs agent used for signal routing
     */
    private static function broadcastOverviewToSubscribers(PageAgentInterface $agent): void
    {
        $dto = self::buildLogsOverviewSignalData();
        foreach (array_keys(self::$logsOverviewSubscribers) as $acceptKey) {
            self::queueOverviewToUser($agent, $acceptKey, $dto);
        }
    }

    /**
     * Re-serves each subscriber's held node window; no viewport means nothing is requested.
     *
     * @throws InvalidArgumentException When the table-window signal cannot be named
     * @throws InvalidFormatException When a table-window request id is malformed
     */
    private static function resendWindows(): void
    {
        foreach (array_keys(self::$logsOverviewSubscribers) as $acceptKey) {
            $viewport = Hilos::$sr?->getTableViewport($acceptKey, HilosLogNodesTable::TABLE);
            if ($viewport === null) {
                continue;
            }

            Hilos::$browser?->sendTableWindow(HilosPageConstants::HILOS_LOGS, $acceptKey, $viewport);
        }
    }

    /**
     * Queue a user-targeted WebSocket signal with the logs overview DTO.
     *
     * @param PageAgentInterface $agent Logs agent providing {@see PageAgentInterface::getAgentSignalSource()}
     * @param string $acceptKey Connection accept key
     * @param HilosLogsOverviewSignalData $data Payload
     */
    private static function queueOverviewToUser(
        PageAgentInterface $agent,
        string $acceptKey,
        HilosLogsOverviewSignalData $data,
    ): void {
        $frame = static::frameForViewer($acceptKey, $data, HilosLogsOverviewSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        Hilos::$sr->queueSignal(
            signalSource: $agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS),
            signalData: new WebSocketSignalData(
                data: $frame,
                targetAcceptKey: $acceptKey,
            ),
        );
    }
}
