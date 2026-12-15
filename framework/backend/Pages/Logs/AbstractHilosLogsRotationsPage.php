<?php

declare(strict_types=1);

namespace Hilos\Pages\Logs;

use Hilos\Cluster\NodeName;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Hilos\AbstractHilosLogsAgent;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Settings\Preset\SettingPresetResolver;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\ClusterLogIndex;
use Hilos\Log\ClusterLogIndexMirror;
use Hilos\Log\DTO\LogsTakeoutConfirmSignalData;
use Hilos\Log\DTO\LogsTakeoutUndoSignalData;
use Hilos\Log\LogBatchSummary;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogSettingsPresets;
use Hilos\Log\LogSettingsResolver;
use Hilos\Log\LogStoreAgent;
use Hilos\Pages\Logs\DTO\HilosLogsRotationsSignalData;
use Hilos\Pages\Logs\DTO\LogsTakeoutConfirmActionDTO;
use Hilos\Pages\Logs\DTO\LogsTakeoutUndoActionDTO;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use JsonException;

/**
 * Abstract Hilos admin page: the history of archived log rotation batches.
 *
 * Two things travel to this screen and they travel apart. The header — whether there is a picture,
 * which nodes it holds, and the rules in force — is this page's own signal, sent once on subscribe
 * and again whenever it changes. The batches ride the ordinary windowed table
 * ({@see HilosLogRotationsTable}) over `table_viewport` → `table_window`, so scrolling and sorting
 * cost a window rather than a header.
 *
 * Like the overview ({@see AbstractHilosLogsPage}), every connection that subscribes is also
 * counted as a viewer of the SECTION: without that the aggregator sends nothing, the mirror stays
 * empty, and this screen would be permanently empty rather than merely new.
 *
 * The window is re-sent and not patched. A `table_viewport_delta` is built from a
 * {@see SourceChange}, which is a DB or runtime event; the mirror is neither and
 * raises none, so there is nothing a delta could be made of. Re-sending costs nothing under the
 * hand either — batches change once per rotation, and each connection's own descriptor (its sort,
 * filter and page) is what the window is rebuilt from, so an administrator stays where they stood.
 *
 * Both actions of this screen — an operator's word that a batch has been carried off (HIL-483),
 * and the same word taken back while the batch is still there (HIL-759) — are handed on rather
 * than answered. The directory belongs to one node's {@see LogStoreAgent}, and this page runs
 * wherever the browser happens to be attached, so it checks that the node the request names is
 * still there, sends the request to that node's owner and steps out of its own ack. The row the
 * operator is looking at is repainted by the node's next index reaching the mirror, not by the
 * ack — which is why {@see self::rowsFingerprint()} counts the takeout stamp among the things a
 * window is rebuilt for.
 *
 * Projects register a concrete empty subclass in the page factory (wiring only).
 */
abstract class AbstractHilosLogsRotationsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_LOGS_ROTATIONS;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_ROTATIONS,
    ];

    /**
     * The log mirror supplies the figures; the cluster registry supplies current node names
     * and the frozen-replica mark for a picture whose owner stopped answering.
     */
    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    public const array ACTIONS = [
        HilosSignalConstants::LOGS_TAKEOUT_CONFIRM => LogsTakeoutConfirmActionDTO::class,
        HilosSignalConstants::LOGS_TAKEOUT_UNDO => LogsTakeoutUndoActionDTO::class,
    ];

    /** Seconds between two tick refreshes, so a busy agent does not rebuild the header per loop pass. */
    private const float REFRESH_THROTTLE_SECONDS = 0.1;

    /**
     * Keys the strip shows.
     *
     * {@see LogSettingsCatalog::WRITE_LEVEL} is not shown by this page, and a caveat while the
     * shown values still match would read as an error of the screen.
     *
     * @var list<string>
     */
    private const array STRIP_PRESET_KEYS = [
        LogSettingsCatalog::ROTATION_CRON,
        LogSettingsCatalog::ROTATION_MAX_AGE_SECONDS,
        LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_BYTES,
        LogSettingsCatalog::ARCHIVE_RETENTION_MAX_AGE_SECONDS,
    ];

    /** @var array<string, true> WebSocket accept keys currently subscribed to this page */
    private static array $subscribers = [];

    /** @var ?float Wall clock ({@see microtime()}) of the last tick refresh, null before the first */
    private static ?float $lastRefreshAt = null;

    /**
     * @var string Fingerprint of what the batches were built from when the windows were last sent
     *
     * Of the sources and not of a window: a window is per connection (its own sort, filter and
     * page), while the question "is there anything new to show" is one question for everybody.
     */
    private static string $lastRowsFingerprint = '';

    /** @var string Fingerprint of the header payload last sent, so an unchanged header is not re-sent */
    private static string $lastHeaderFingerprint = '';

    /**
     * @var ?LogSettingsResolver The reader the rules in the header come from, one per process
     *
     * Kept between ticks the way {@see LogStoreAgent} keeps its own: the resolver
     * remembers the last outcome so an unchanged fault stops repeating itself into the journal.
     */
    private static ?LogSettingsResolver $settingsResolver = null;

    /**
     * Removes a connection from the subscriber set and stops counting it as a viewer.
     *
     * Called from {@see AbstractHilosLogsAgent::onSignalConnectionClose()}, which is the path a
     * connection that went without a word arrives by — so the section's viewer count is dropped
     * here too, and not only on the orderly unsubscribe. Left counted, such a viewer would keep the
     * aggregator sending frames for a page nobody has open.
     *
     * @param string $acceptKey Target connection accept key
     */
    public static function removeSubscriber(string $acceptKey): void
    {
        unset(self::$subscribers[$acceptKey]);
        ClusterLogIndexMirror::removeViewer($acceptKey);
    }

    /**
     * Worker tick hook for the Hilos logs agent: throttled change check, then a push on change.
     *
     * A changed picture re-sends every subscriber's window, because the rows come out of it; a
     * changed header goes out in the same pass. A badge that moved counts as a changed picture:
     * since HIL-871 the retention verdict arrives with each node's index, so an edited threshold
     * reaches the screen as a node re-reporting rather than as this page re-judging.
     *
     * @param PageAgentInterface $agent Hilos logs agent, for {@see PageAgentInterface::getAgentSignalSource()}
     * @throws InvalidArgumentException When the header or the table-window signal cannot be named
     * @throws TableRowKeyMissingException When a windowed row is a placeholder and carries no key
     * @throws HilosException When a table's own sources refuse the reads its window rows need
     */
    public static function onAgentTick(PageAgentInterface $agent): void
    {
        if (self::$subscribers === []) {
            return;
        }

        $now = microtime(true);
        if (self::$lastRefreshAt !== null && ($now - self::$lastRefreshAt) < self::REFRESH_THROTTLE_SECONDS) {
            return;
        }
        self::$lastRefreshAt = $now;

        $header = self::buildHeader();
        $headerFingerprint = self::fingerprintOf($header->toArray());
        $rowsFingerprint = self::rowsFingerprint($header);

        if ($rowsFingerprint !== self::$lastRowsFingerprint) {
            self::$lastRowsFingerprint = $rowsFingerprint;
            self::resendWindows();
        }

        if ($headerFingerprint === self::$lastHeaderFingerprint) {
            return;
        }
        self::$lastHeaderFingerprint = $headerFingerprint;
        foreach (array_keys(self::$subscribers) as $acceptKey) {
            self::queueHeaderToUser($agent, $acceptKey, $header);
        }
    }

    /**
     * Routes the two actions of this screen: the word that a batch has been carried off, and its
     * withdrawal.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $action Action name
     * @param ActionPayloadDTO $dto Action payload DTO
     * @return ?ActionReplyDTO Always null: both are acked by the node that owns the directory
     * @throws AgentUnknownActionException When the page does not support the action
     * @throws InvalidActionPayloadException When the payload is not the request its action declares
     * @throws TableActionException When the request names a node this cluster does not have, or one
     *     the master last saw offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::LOGS_TAKEOUT_CONFIRM:
                if (!$dto instanceof LogsTakeoutConfirmActionDTO) {
                    throw new InvalidActionPayloadException($action, LogsTakeoutConfirmActionDTO::class, $dto);
                }

                return $this->forwardTakeoutConfirm($acceptKey, $action, $dto);

            case HilosSignalConstants::LOGS_TAKEOUT_UNDO:
                if (!$dto instanceof LogsTakeoutUndoActionDTO) {
                    throw new InvalidActionPayloadException($action, LogsTakeoutUndoActionDTO::class, $dto);
                }

                return $this->forwardTakeoutUndo($acceptKey, $action, $dto);

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Drops subscriber state when the client leaves this page.
     *
     * @param string $acceptKey WebSocket accept key
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $this->logAgentInfo("hilos_logs_rotations onUnsubscribe acceptKey={$acceptKey}");
        self::removeSubscriber($acceptKey);
    }

    /**
     * Sends the screen header over the WebSocket, ahead of the page_response frame.
     *
     * The header rides a signal of its own and must reach the client before the frame that releases
     * the page, because that frame means the subscription is answered in full.
     *
     * The two fingerprints are deliberately NOT moved here. They say what the last BROADCAST
     * carried, and they are one pair for the whole process: a newcomer marking the current state as
     * already sent would cancel the push the throttled tick still owes everybody who was here
     * before them. The cost of leaving them is one duplicate frame to the newcomer on the next
     * change; the cost of moving them is an admin left looking at a picture that moved.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters (unused for this page)
     * @throws InvalidArgumentException When the header signal cannot be named
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->logAgentInfo("hilos_logs_rotations onSubscribe acceptKey={$acceptKey}");

        $frame = static::frameForViewer($acceptKey, self::buildHeader(), HilosLogsRotationsSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        $this->sendToUser(
            HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_ROTATIONS,
            $acceptKey,
            $frame,
        );
    }

    /**
     * Registers the connection for the live pushes, and counts it as a viewer of the section, once
     * the answer leaves the worker.
     *
     * Both land only with the answer's frame, so a subscription that was refused, or a tab that left
     * before its frame went out, leaves neither a subscriber nor a viewer behind: a viewer counted
     * for a page nobody was given would keep the aggregator sending frames for as long as that socket
     * lived.
     *
     * Waiting for the exit opens a gap: a tick between building this answer and its exit sends a
     * newer header or newer windows to everybody but the newcomer, who is not a subscriber yet. So
     * the record compares what this answer showed - read here, the way the tick reads it - with what
     * was last sent, and forgets each mark that differs: the nearest tick then sends the current
     * header, or re-sends the windows, to every subscriber, the newcomer included.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters (unused for this page)
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $header = self::buildHeader();
        $shownHeader = self::fingerprintOf($header->toArray());
        $shownRows = self::rowsFingerprint($header);
        $this->recordAudience($acceptKey, static function () use ($acceptKey, $shownHeader, $shownRows): void {
            self::$subscribers[$acceptKey] = true;
            ClusterLogIndexMirror::addViewer($acceptKey);
            if ($shownRows !== self::$lastRowsFingerprint) {
                self::$lastRowsFingerprint = '';
            }
            if ($shownHeader !== self::$lastHeaderFingerprint) {
                self::$lastHeaderFingerprint = '';
            }
        });
    }

    /**
     * Builds the header out of the cluster picture, the rules in force and the mode they come from.
     *
     * @return HilosLogsRotationsSignalData Header payload
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function buildHeader(): HilosLogsRotationsSignalData
    {
        $index = ClusterLogIndexMirror::index();
        $resolver = self::settingsResolver();
        // The complaint is not taken: the rotation agent on each node already writes that line,
        // and a second copy from the page worker says nothing new.
        $rotation = $resolver->rotationPolicy();
        $retention = $resolver->retentionPolicy();
        [$preset, $presetEdited] = self::appliedLoggingMode();

        return new HilosLogsRotationsSignalData(
            available: self::availabilityOf($index),
            nodes: self::namedNodesOf($index),
            rotationCron: $rotation->cronExpression,
            rotationMaxAgeSeconds: $rotation->maxAgeSeconds,
            rotationMaxLiveSizeBytes: $rotation->maxLiveSizeBytes,
            retentionKeepBatches: $retention->keepBatches,
            retentionMaxAgeSeconds: $retention->maxAgeSeconds,
            preset: $preset,
            presetEdited: $presetEdited,
        );
    }

    /**
     * The logging mode the strip's rules were taken from, and whether one of them has drifted.
     *
     * Read through {@see SettingPresetResolver} on this call. The resolver holds nothing between
     * calls, so it is not kept on the page the way {@see self::settingsResolver()} is.
     *
     * @return array{0: ?string, 1: bool} Applied mode name, and whether a shown key has drifted
     */
    private static function appliedLoggingMode(): array
    {
        try {
            $resolver = new SettingPresetResolver(LogSettingsPresets::presetGroup());
            $preset = $resolver->selectedName();
            if ($preset === null) {
                return [null, false];
            }

            foreach ($resolver->differences() as $difference) {
                if (in_array($difference->key, self::STRIP_PRESET_KEYS, true)) {
                    return [$preset, true];
                }
            }

            return [$preset, false];
        } catch (SettingException | DatabaseException) {
            // The complaint is not taken, for the same reason the rotation rules give above: a
            // mode that cannot be read is not a second line for the page to write. Both fields
            // stay quiet and the rules still go out.
            return [null, false];
        }
    }

    /**
     * The three answers to "is there anything to draw".
     *
     * A picture that holds no node is the same answer as no picture at all — nobody has told us
     * anything — and reporting it as false would claim every log store in the cluster was read and
     * found unreadable.
     *
     * @param ?ClusterLogIndex $index Cluster picture, or null while none has arrived
     * @return ?bool True when there are batches to list, false when no node can read its store,
     *     null while nobody has reported
     */
    private static function availabilityOf(?ClusterLogIndex $index): ?bool
    {
        $slots = $index?->nodes() ?? [];
        if ($slots === []) {
            return null;
        }

        foreach ($slots as $slot) {
            if ($slot->index->available) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes the filter may offer. Standalone keeps its one-node controls hidden.
     *
     * @param ?ClusterLogIndex $index Cluster picture, or null while none has arrived
     * @return list<array{nodeId: string, nodeName: ?string}> Node choices, in the picture order
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function namedNodesOf(?ClusterLogIndex $index): array
    {
        if (Hilos::$cluster?->isEnabled() !== true) {
            return [];
        }

        $nodes = [];
        foreach ($index?->nodes() ?? [] as $slot) {
            $nodes[] = [
                HilosLogsRotationsSignalData::nodeId => $slot->nodeId,
                HilosLogsRotationsSignalData::nodeName => Hilos::$rt->hilosClusterNodes[$slot->nodeId]?->name,
            ];
        }

        return $nodes;
    }

    /**
     * Re-serves every subscriber's own window of the rotation table.
     *
     * A connection that has not asked for a window yet is skipped rather than served a default
     * one: the descriptor is the client's, and inventing one would send rows nobody is showing.
     *
     * @throws TableRowKeyMissingException When a windowed row is a placeholder and carries no key
     * @throws InvalidArgumentException When the table-window signal cannot be named
     */
    private static function resendWindows(): void
    {
        foreach (array_keys(self::$subscribers) as $acceptKey) {
            $viewport = Hilos::$sr?->getTableViewport($acceptKey, HilosLogRotationsTable::TABLE);
            if ($viewport === null) {
                continue;
            }

            Hilos::$browser?->sendTableWindow(HilosPageConstants::HILOS_LOGS_ROTATIONS, $acceptKey, $viewport);
        }
    }

    /**
     * Fingerprint of everything the batch rows are projected from.
     *
     * The header is folded in beside the picture. The verdict has moved onto the node and the
     * rules no longer decide a badge, so this asks a wider question than the rows strictly need;
     * it is kept because the two frames of this screen are meant to agree, and re-sending a window
     * on an edited threshold costs one message on an action an administrator takes by hand.
     *
     * The batch figures rather than the frame's arrival time: a node re-sends its index whole on
     * its own schedule, so an arrival time would move on every frame and re-send every window for
     * a picture that had not changed at all.
     *
     * The takeout stamp, the node's log root, its undo window and its retention verdict are
     * counted as well, and each would be easy to leave out because none of them is a measurement
     * of the archive. A confirmation — or its withdrawal — moves nothing else about a batch, so
     * without the stamp here the click an operator just made would reach the mirror and stop,
     * leaving them looking at the badge they had before; the log root is where every row's
     * absolute address comes from, and the window is what every row's prune deadline is computed
     * with ({@see HilosLogRotationsTable}). The verdict is now the badge itself (HIL-871): a batch
     * that crossed its age threshold, or a threshold an administrator edited, arrives here with
     * every weight and every marker unchanged, and it is this list alone that says the column has
     * to be drawn again.
     *
     * @param HilosLogsRotationsSignalData $header Header of this pass, for the rules it carries
     * @return string Stable fingerprint of what the rows are built from
     * @throws JsonException From {@see json_encode()} with {@see JSON_THROW_ON_ERROR}
     */
    private static function rowsFingerprint(HilosLogsRotationsSignalData $header): string
    {
        $slots = [];
        foreach (ClusterLogIndexMirror::index()?->nodes() ?? [] as $slot) {
            $slots[] = [
                $slot->nodeId,
                $slot->index->available,
                $slot->index->logDirectory,
                $slot->index->takeoutUndoWindowSeconds,
                $slot->index->dueBatchTimestamps,
                array_map(
                    static fn(LogBatchSummary $batch): array => [
                        $batch->timestamp,
                        $batch->agentFileCount,
                        $batch->agentBytes,
                        $batch->workerFileCount,
                        $batch->workerBytes,
                        $batch->workerMonopolisticFileCount,
                        $batch->workerMonopolisticBytes,
                        $batch->daemonFileCount,
                        $batch->daemonBytes,
                        $batch->takenAt,
                        // Not decoration: when a batch ARRIVES, every number above it stays what it
                        // was and only this flag turns over. Left out, the screen would keep
                        // showing "moving to the archive" for a batch already there (HIL-870).
                        $batch->carrying,
                    ],
                    $slot->index->batches,
                ),
            ];
        }

        return self::fingerprintOf([$slots, $header->toArray()]);
    }

    /**
     * Stable JSON fingerprint of one value, for change detection between ticks.
     *
     * @param mixed $value Value to fingerprint
     * @return string JSON string
     * @throws JsonException From {@see json_encode()} with {@see JSON_THROW_ON_ERROR}
     */
    private static function fingerprintOf(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * Queues a user-targeted WebSocket signal carrying the header.
     *
     * @param PageAgentInterface $agent Logs agent providing {@see PageAgentInterface::getAgentSignalSource()}
     * @param string $acceptKey Connection accept key
     * @param HilosLogsRotationsSignalData $header Payload
     * @throws InvalidArgumentException When the header signal cannot be named
     */
    private static function queueHeaderToUser(
        PageAgentInterface $agent,
        string $acceptKey,
        HilosLogsRotationsSignalData $header,
    ): void {
        $frame = static::frameForViewer($acceptKey, $header, HilosLogsRotationsSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        Hilos::$sr?->queueSignal(
            signalSource: $agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_ROTATIONS),
            signalData: new WebSocketSignalData(
                data: $frame,
                targetAcceptKey: $acceptKey,
            ),
        );
    }

    /**
     * The process-wide settings reader the header's rules come from.
     *
     * @return LogSettingsResolver Reader over the settings, with the environment beneath them
     */
    private static function settingsResolver(): LogSettingsResolver
    {
        return self::$settingsResolver ??= new LogSettingsResolver();
    }

    /**
     * Hands one confirmation to the node that owns the batch directory and lets that node answer it.
     *
     * The id of whoever confirmed is added here and not sent by the browser: the marker records
     * who carried the batch off, and the owner of the directory has no session to ask — the socket
     * is attached to this page worker. A connection carrying no user leaves it null, which is the
     * honest answer for a fact nobody can be named for rather than a reason to refuse.
     *
     * @param string $acceptKey Accept key of the connection waiting for the confirmation
     * @param string $action Action name the reply acknowledges
     * @param LogsTakeoutConfirmActionDTO $dto Validated confirmation request
     * @return ?ActionReplyDTO Always null: the answer is owed by the owner, not by this page
     * @throws TableActionException When the request names a node this cluster does not have, or one
     *     the master last saw offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    private function forwardTakeoutConfirm(
        string $acceptKey,
        string $action,
        LogsTakeoutConfirmActionDTO $dto,
    ): ?ActionReplyDTO {
        $this->requireLiveNode($dto->nodeId);

        // Deferring is the promise that somebody else acks, so it is made only when there is an
        // ack to make: an untracked confirmation has nothing to correlate and the owner refuses to
        // write for it, the same shape the viewer page hands its reads over in.
        $requestId = $this->currentActionRequestId();
        $this->sendToAgent(
            HilosSignalConstants::LOGS_AGENT_TAKEOUT_CONFIRM,
            LogsTakeoutConfirmSignalData::fromAction(
                $dto,
                $acceptKey,
                $action,
                $requestId,
                Hilos::$browser?->resolveActionUserId($acceptKey),
            ),
        );
        if ($requestId !== null) {
            $this->deferActionReply();
        }

        return null;
    }

    /**
     * Hands one withdrawal to the node that owns the batch directory and lets that node answer it.
     *
     * The twin of {@see self::forwardTakeoutConfirm()} minus the one field it fills in: the
     * confirmation records WHO said the batch was carried off, and taking that word back leaves no
     * fact behind to attribute, so there is nobody for this frame to name.
     *
     * @param string $acceptKey Accept key of the connection waiting for the withdrawal
     * @param string $action Action name the reply acknowledges
     * @param LogsTakeoutUndoActionDTO $dto Validated withdrawal request
     * @return ?ActionReplyDTO Always null: the answer is owed by the owner, not by this page
     * @throws TableActionException When the request names a node this cluster does not have, or one
     *     the master last saw offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    private function forwardTakeoutUndo(
        string $acceptKey,
        string $action,
        LogsTakeoutUndoActionDTO $dto,
    ): ?ActionReplyDTO {
        $this->requireLiveNode($dto->nodeId);

        // Deferring is the promise that somebody else acks, so it is made only when there is an
        // ack to make: an untracked withdrawal has nothing to correlate and the owner refuses to
        // act for it, the same shape the confirmation is handed over in.
        $requestId = $this->currentActionRequestId();
        $this->sendToAgent(
            HilosSignalConstants::LOGS_AGENT_TAKEOUT_UNDO,
            LogsTakeoutUndoSignalData::fromAction($dto, $acceptKey, $action, $requestId),
        );
        if ($requestId !== null) {
            $this->deferActionReply();
        }

        return null;
    }

    /**
     * Refuses a node the operator can still do something about, before the frame travels.
     *
     * The twin of {@see AbstractHilosLogsViewPage::requireLiveNode()}, and deliberately its own
     * copy: the two screens hand different requests to the same owners, and the check belongs to
     * the handover rather than to a shared ancestor neither page has.
     *
     * Two refusals and not one, because they mean opposite things to the person reading: an id
     * no node ever answered to is a stale or mistyped choice, while a node the master last saw
     * offline is the machine whose archive is being asked about.
     *
     * A legacy empty id still means this node and bypasses lookup; new requests carry the
     * effective id and are checked against the roster.
     *
     * @param string $nodeId Node id from the request, or legacy empty for this node
     * @throws TableActionException When no such node is known, or the master last saw it offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     */
    private function requireLiveNode(string $nodeId): void
    {
        if ($nodeId === '') {
            return;
        }

        $node = Hilos::$rt->hilosClusterNodes[$nodeId];
        if ($node === null) {
            throw new TableActionException("Unknown cluster node: {$nodeId}");
        }
        if (!$node->online) {
            throw new TableActionException('Cluster node ' . NodeName::label($nodeId, $node->name) . ' is offline');
        }
    }
}
