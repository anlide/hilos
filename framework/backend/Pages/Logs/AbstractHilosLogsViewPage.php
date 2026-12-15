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
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Log\ClusterLogIndexMirror;
use Hilos\Log\DTO\LogsFollowStartSignalData;
use Hilos\Log\DTO\LogsFollowStopSignalData;
use Hilos\Log\DTO\LogsReadLinesSignalData;
use Hilos\Log\LogStoreAgent;
use Hilos\Pages\Logs\DTO\HilosLogsViewCatalogSignalData;
use Hilos\Pages\Logs\DTO\LogsFollowStartActionDTO;
use Hilos\Pages\Logs\DTO\LogsFollowStopActionDTO;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosClusterNode;

/**
 * AbstractHilosLogsViewPage - Abstract base for Hilos logs viewer page.
 *
 * Projects must implement concrete class (e.g. Demo\Chat\Pages\Hilos\Logs\LogsViewPage).
 *
 * The page does not read a log file and never could: the file belongs to one node's
 * {@see LogStoreAgent}, and this page runs wherever the browser happens to be attached. It
 * checks that the node the request names still exists, hands the request to that node's owner
 * and steps out of its own action - the owner answers the browser directly (HIL-757).
 *
 * Following a live file is the same arrangement carried on in time (HIL-389): the start is a read
 * that leaves the owner reading, and from then on the owner sends the file's growth to the socket
 * itself. All the page keeps of it is which node each connection is following, because that is the
 * one thing the owner cannot be asked for later - a viewer that switches nodes, or leaves without
 * a word, must release the reader it left behind. The page also decides whether this connection
 * is a view-mode viewer when forwarding a read or follow. Only the owner can read the file, so it
 * hides text on the page's instruction. A follow keeps that verdict until the page stops it.
 *
 * What the page DOES answer for is the catalog of readable sources (HIL-388): which nodes, batches
 * and streams exist to choose between. It is a projection of {@see ClusterLogIndexMirror}, sent on
 * subscribe and again on the agent's tick whenever it changes, and every connection that subscribes
 * is also counted as a viewer of the SECTION - without that the aggregator sends nothing, the
 * mirror stays empty, and the three selects would be empty forever rather than merely new.
 */
abstract class AbstractHilosLogsViewPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_LOGS_VIEW;

    public const PageReach REACH = PageReach::ROUTE;

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_VIEW,
    ];

    /**
     * The log mirror supplies the figures; the cluster registry supplies current node names
     * and the frozen-replica mark for a picture whose owner stopped answering.
     */
    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    public const array ACTIONS = [
        HilosSignalConstants::LOGS_READ_LINES => LogsReadLinesActionDTO::class,
        HilosSignalConstants::LOGS_FOLLOW_START => LogsFollowStartActionDTO::class,
        HilosSignalConstants::LOGS_FOLLOW_STOP => LogsFollowStopActionDTO::class,
    ];

    /** Reads of the file do not mutate it, so a view-mode viewer may issue them. */
    public const array READING_ACTIONS = [
        HilosSignalConstants::LOGS_READ_LINES,
        HilosSignalConstants::LOGS_FOLLOW_START,
        HilosSignalConstants::LOGS_FOLLOW_STOP,
    ];

    /** Seconds between two tick refreshes, so a busy agent does not rebuild the catalog per loop pass. */
    private const float REFRESH_THROTTLE_SECONDS = 0.1;

    /**
     * @var array<string, string> Accept key → id of the node whose owner is following for it
     *
     * One entry per following connection, and one node per entry: a viewer has one screen, so a
     * change of stream, level or node is a follow REPLACING this one rather than a second beside
     * it. Static for the reason the overview page's subscriber set is
     * ({@see AbstractHilosLogsPage::$logsOverviewSubscribers}): the set belongs to the worker, not
     * to any one dispatch of the page.
     */
    private static array $followNodeByAcceptKey = [];

    /** @var array<string, bool> Accept key → view-mode verdict when its follow started */
    private static array $followHiddenByAcceptKey = [];

    /** @var array<string, true> WebSocket accept keys currently subscribed to this page */
    private static array $subscribers = [];

    /** @var ?float Wall clock ({@see microtime()}) of the last tick refresh, null before the first */
    private static ?float $lastRefreshAt = null;

    /** @var string Fingerprint of the catalog last sent, so an unchanged one is not re-sent */
    private static string $lastCatalogFingerprint = '';

    /**
     * Removes a connection from the subscriber set and stops counting it as a viewer.
     *
     * Called from {@see AbstractHilosLogsAgent::onSignalConnectionClose()}, which is the path a
     * connection that went without a word arrives by - so the section's viewer count is dropped
     * here too, and not only on the orderly unsubscribe. Left counted, such a viewer would keep the
     * aggregator sending frames for a page nobody has open.
     *
     * The follow is NOT released here: that removal is addressed to another node and travels as a
     * frame, which {@see self::onUnsubscribe()} is the place for. This one only forgets.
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
     * The catalog is re-sent whole rather than patched. It is projected from the mirror, which is
     * neither the database nor runtime state and raises no change event, so there is nothing a
     * delta could be built from; and it is small - names, timestamps and flags - where the lines it
     * describes are not.
     *
     * @param PageAgentInterface $agent Hilos logs agent, for {@see PageAgentInterface::getAgentSignalSource()}
     * @throws InvalidArgumentException When the catalog signal cannot be named
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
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

        $catalog = self::buildCatalog();
        // Serialized rather than JSON-encoded: the value is only ever compared with the previous
        // one, and serializing an array of scalars cannot fail - so the tick keeps the exception
        // contract its caller has ({@see AbstractHilosLogsAgent::onTick()}, HilosException only).
        $fingerprint = serialize($catalog->toArray());
        if ($fingerprint === self::$lastCatalogFingerprint) {
            return;
        }

        self::$lastCatalogFingerprint = $fingerprint;
        foreach (array_keys(self::$subscribers) as $acceptKey) {
            self::queueCatalogToUser($agent, $acceptKey, $catalog);
        }
    }

    /**
     * Forwards one read or one follow to the node that owns the file.
     *
     * The two starts hand over and step out; the removal is answered here and now, because it
     * cannot fail in a way the viewer could act on and waiting for the owner to confirm would hold
     * a browser in loading for a fact about somebody else.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $action Action name
     * @param ActionPayloadDTO $dto Action payload DTO
     * @return ?ActionReplyDTO Always null: a read and a follow are owed by the owner, a removal owes nothing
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
            case HilosSignalConstants::LOGS_READ_LINES:
                if (!$dto instanceof LogsReadLinesActionDTO) {
                    throw new InvalidActionPayloadException($action, LogsReadLinesActionDTO::class, $dto);
                }

                return $this->forwardRead($acceptKey, $action, $dto);

            case HilosSignalConstants::LOGS_FOLLOW_START:
                if (!$dto instanceof LogsFollowStartActionDTO) {
                    throw new InvalidActionPayloadException($action, LogsFollowStartActionDTO::class, $dto);
                }

                return $this->startFollow($acceptKey, $action, $dto);

            case HilosSignalConstants::LOGS_FOLLOW_STOP:
                if (!$dto instanceof LogsFollowStopActionDTO) {
                    throw new InvalidActionPayloadException($action, LogsFollowStopActionDTO::class, $dto);
                }

                $this->stopFollow($acceptKey);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Releases the follow of a connection that left the page, lost its socket, or was refused the
     * page, and drops it from the subscriber set.
     *
     * The framework delivers this on an explicit unsubscribe, on the socket closing
     * ({@see WorkerManager::dispatchPageUnsubscribeIfTrackedOnConnectionClose()}), and on a refusal
     * ({@see PageSignalRouter}). A viewer that vanishes without any of those is caught on the
     * owner's own tick, against the connection roster.
     *
     * @param string $acceptKey WebSocket accept key
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $this->stopFollow($acceptKey);
        self::removeSubscriber($acceptKey);
    }

    /**
     * Sends the catalog of readable sources over the WebSocket, ahead of the page_response frame.
     *
     * The catalog rides a signal of its own and must reach the client before the frame that
     * releases the page, because that frame means the subscription is answered in full.
     *
     * The fingerprint is deliberately NOT moved here. It says what the last BROADCAST carried, and
     * it is one value for the whole process: a newcomer marking the current catalog as already sent
     * would cancel the push the throttled tick still owes everybody who was here before them.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters; what to read is named by the action, not by
     *     the address, so the page ignores them
     * @throws InvalidArgumentException When the catalog signal cannot be named
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        // Every subscription delivery, including a permission recheck, passes here. Follow frames
        // bypass this page, so a changed verdict must stop the old owner before the subscription
        // answer lets the browser start a follow with the new verdict on the same channel.
        if (isset(self::$followHiddenByAcceptKey[$acceptKey])
            && self::$followHiddenByAcceptKey[$acceptKey] !== $this->viewerOf($acceptKey)
        ) {
            $this->stopFollow($acceptKey);
        }

        $frame = static::frameForViewer($acceptKey, self::buildCatalog(), HilosLogsViewCatalogSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        $this->sendToUser(
            HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_VIEW,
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
     * newer catalog to everybody but the newcomer, who is not a subscriber yet. So the record
     * compares the catalog this answer showed - read here, the way the tick reads it - with the one
     * last sent, and forgets the mark when they differ: the nearest tick then sends the current
     * catalog to every subscriber, the newcomer included.
     *
     * @param string $acceptKey Target connection accept key
     * @param PageRouteParams $params Route parameters (unused for this page)
     * @throws EnvException When the cluster mode flag cannot be read
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $shown = serialize(self::buildCatalog()->toArray());
        $this->recordAudience($acceptKey, static function () use ($acceptKey, $shown): void {
            self::$subscribers[$acceptKey] = true;
            ClusterLogIndexMirror::addViewer($acceptKey);
            if ($shown !== self::$lastCatalogFingerprint) {
                self::$lastCatalogFingerprint = '';
            }
        });
    }

    /**
     * Builds the catalog out of the cluster picture the mirror holds.
     *
     * @return HilosLogsViewCatalogSignalData Catalog payload
     * @throws RtActionsStateCollectionNullException When the cluster registry is unavailable
     */
    private static function buildCatalog(): HilosLogsViewCatalogSignalData
    {
        return HilosLogsViewCatalogSignalData::fromIndex(
            ClusterLogIndexMirror::index(),
            Hilos::$cluster?->isEnabled() === true,
        );
    }

    /**
     * Queues a user-targeted WebSocket signal carrying the catalog.
     *
     * @param PageAgentInterface $agent Logs agent providing {@see PageAgentInterface::getAgentSignalSource()}
     * @param string $acceptKey Connection accept key
     * @param HilosLogsViewCatalogSignalData $catalog Payload
     * @throws InvalidArgumentException When the catalog signal cannot be named
     */
    private static function queueCatalogToUser(
        PageAgentInterface $agent,
        string $acceptKey,
        HilosLogsViewCatalogSignalData $catalog,
    ): void {
        $frame = static::frameForViewer($acceptKey, $catalog, HilosLogsViewCatalogSignalData::wireFields());
        if ($frame === null) {
            return;
        }

        Hilos::$sr?->queueSignal(
            signalSource: $agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName(HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LOGS_VIEW),
            signalData: new WebSocketSignalData(
                data: $frame,
                targetAcceptKey: $acceptKey,
            ),
        );
    }

    /**
     * Hands one read to the node that owns the file and lets that node answer it.
     *
     * @param string $acceptKey Accept key of the connection waiting for the page of lines
     * @param string $action Action name the reply acknowledges
     * @param LogsReadLinesActionDTO $dto Validated read request
     * @return ?ActionReplyDTO Always null: the answer is owed by the owner, not by this page
     * @throws TableActionException When the request names a node this cluster does not have, or one
     *     the master last saw offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    private function forwardRead(string $acceptKey, string $action, LogsReadLinesActionDTO $dto): ?ActionReplyDTO
    {
        $this->requireLiveNode($dto->nodeId);

        // Deferring is the promise that somebody else acks, so it is made only when there is an
        // ack to make: an untracked read has nothing to correlate and is answered by nobody -
        // the same shape the deliveries page hands its writes over in.
        $requestId = $this->currentActionRequestId();
        $this->sendToAgent(
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
            LogsReadLinesSignalData::fromAction($dto, $acceptKey, $action, $requestId, $this->viewerOf($acceptKey)),
        );
        if ($requestId !== null) {
            $this->deferActionReply();
        }

        return null;
    }

    /**
     * Starts a follow, replacing whatever this connection was following before.
     *
     * The removal goes out FIRST and only when the node changes: the owner keys its readers by
     * accept key, so a second start on the same node replaces the entry by itself, while a start
     * on a different node would leave the previous owner reading a file for a viewer who has
     * stopped listening to it.
     *
     * @param string $acceptKey Accept key of the connection that will receive the appended lines
     * @param string $action Action name the reply acknowledges
     * @param LogsFollowStartActionDTO $dto Validated follow request
     * @return ?ActionReplyDTO Always null: the first page is owed by the owner, not by this page
     * @throws TableActionException When the request names a node this cluster does not have, or one
     *     the master last saw offline
     * @throws RtActionsStateCollectionNullException When the cluster roster is unavailable
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    private function startFollow(string $acceptKey, string $action, LogsFollowStartActionDTO $dto): ?ActionReplyDTO
    {
        $this->requireLiveNode($dto->nodeId);

        $requestId = $this->currentActionRequestId();
        if ($requestId === null) {
            // The follow id IS the request id: every frame the owner sends is stamped with it, and
            // a viewer that did not track its own start has nothing to match those frames against.
            // There is no follow to begin, so none is begun.
            $this->logAgentInfo('Ignoring an untracked log follow: no request id to stamp its frames with');

            return null;
        }

        if ((self::$followNodeByAcceptKey[$acceptKey] ?? $dto->nodeId) !== $dto->nodeId) {
            $this->stopFollow($acceptKey);
        }

        $hidden = $this->viewerOf($acceptKey);
        self::$followNodeByAcceptKey[$acceptKey] = $dto->nodeId;
        self::$followHiddenByAcceptKey[$acceptKey] = $hidden;
        $this->sendToAgent(
            HilosSignalConstants::LOGS_AGENT_FOLLOW_START,
            LogsFollowStartSignalData::fromAction($dto, $acceptKey, $action, $requestId, $hidden),
        );
        $this->deferActionReply();

        return null;
    }

    /**
     * Tells the owner this page recorded to drop the connection's follow, and forgets it.
     *
     * Addressed to the recorded node rather than to any id the browser sent: a switch that has
     * already moved on would send the removal to a node that is not holding the follow, and leave
     * the one that is reading for nobody. A connection that was not following is silently nothing
     * to do - the removal arrives on every unsubscribe of this page, following or not.
     *
     * @param string $acceptKey Accept key of the connection whose follow is being removed
     * @throws InvalidArgumentException When the frame to the owner cannot be named
     */
    private function stopFollow(string $acceptKey): void
    {
        $nodeId = self::$followNodeByAcceptKey[$acceptKey] ?? null;
        if ($nodeId === null) {
            return;
        }

        unset(self::$followNodeByAcceptKey[$acceptKey]);
        unset(self::$followHiddenByAcceptKey[$acceptKey]);
        $this->sendToAgent(
            HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP,
            new LogsFollowStopSignalData($nodeId, $acceptKey),
        );
    }

    /**
     * @param string $acceptKey Connection whose current view-mode verdict is needed
     * @return bool Whether the owner must hide line text for this connection
     */
    private function viewerOf(string $acceptKey): bool
    {
        return Hilos::$browser?->isAdminViewModeViewer(static::ACCESS_LEVEL, $acceptKey) === true;
    }

    /**
     * Refuses a node the operator can still do something about, before the frame travels.
     *
     * Two refusals and not one, because they mean opposite things to the person reading: an id
     * no node ever answered to is a stale or mistyped choice, while a node the master last saw
     * offline is the machine whose failure is the very reason the logs are being opened.
     *
     * A legacy empty id still means this node and bypasses lookup; new requests carry the
     * effective id and are checked against the roster.
     *
     * Checking here is what keeps an undeliverable request from hanging: a frame sent to a node
     * that is not there is answered by nobody, and the browser would sit on the request until
     * its own action timeout expired.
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
