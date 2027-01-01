<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Closure;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Core\Daemon\DeferredGroupSocketReplies;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use WeakMap;
use Generator;
use Hilos\API\Router\Exception\GroupSubscriptionNotFoundException;
use Hilos\API\Router\Exception\PageSubscriptionMismatchException;
use Hilos\API\Router\Exception\PageSubscriptionNotFoundException;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Core\Daemon\CommandSignalCancellation;
use Hilos\Core\Daemon\LocalRequestSource;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\Daemon\SignalDispatchObservers;
use Hilos\Core\Daemon\SignalDispatchPrefix;
use Hilos\Core\Daemon\SignalDispatchIntake;
use Hilos\Core\Daemon\SignalDispatchOrigins;
use Hilos\Core\Daemon\SignalDispatchOriginIndex;
use Hilos\Core\Daemon\SignalDispatchState;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\BrokenSignalPayloadDtoException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\Exception\InvalidCommandPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Page\Config\PageAgentIndexRoute;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageResource;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Router\Destination\AgentAddressedDestination;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\AllClientsDestination;
use Hilos\Core\Router\Destination\CommandReplyDestination;
use Hilos\Core\Router\Destination\HttpReplyDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\RemoteClientDestination;
use Hilos\Core\Router\Destination\RemoteHttpReplyDestination;
use Hilos\Core\Router\Destination\RemoteFanoutDestination;
use Hilos\Core\Router\Destination\SessionClientsDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Environment\Exception\EnvException;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\TruthSource\WholeCollectionOwner;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\Database;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Hilos;
use Hilos\Mail\HilosMailer;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpDeclarationException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Moderation\DTO\ModerationVerdictSignalData;
use Hilos\Moderation\ModerationKind;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use WeakReference;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketAcceptKeySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableFacetsSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRenderedSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableRowFocusSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Logger;
use SplQueue;
use Throwable;

/**
 * SignalRouter - Base class for routing signals from sources to agents.
 *
 * Extended by project-level routers (e.g. ChatSignalRouter) to declare service-signal
 * defaults and optional dynamic routing.
 *
 * Routing design principle: route by sender, not by destination.
 * Signal source and type determine which agent receives the signal.
 * Agents do not pull signals — they receive them based on routing rules.
 *
 * Service-signal defaults (daemon system bootstrap, generic daemon cron, WebSocket
 * lifecycle) are resolved from protected hooks in the project router subclass.
 *
 * Group subscription ownership is derived from Hilos::getGroupRoutes() at dispatch time.
 *
 * Page subscription, page actions, page-owned non-action signals, and agent-owned
 * agent signals are derived from the active project Hilos facade at dispatch time.
 *
 * Payload-dependent agent indexes use the declared indexed agent routes. A legacy
 * getDestinations() override opts into USE_DESTINATION_CALLBACK for master dispatch.
 */
class SignalRouter
{
    /** Explicit opt-in to a legacy getDestinations() override as one atomic project callback. */
    protected const bool USE_DESTINATION_CALLBACK = false;

    /** Independent opt-in for a legacy localClientDestinations() override on one-hop receive. */
    protected const bool USE_LOCAL_CLIENT_CALLBACK = false;

    /**
     * @var array<string, list<string>> Signal sources each source-constrained signal type is
     *     accepted from. A type absent from this table is not source-constrained at all.
     *
     * An agent signal is the same signal whichever of our processes queued it: its route is
     * picked by signal name from the declared registry, so the source only tells one of our
     * own processes from another, and the master is ours as much as a worker or an agent is.
     * The master is named here because it does queue agent signals of its own - the alert
     * about a node frozen with nothing happening behind it (HIL-482) is raised on the master,
     * with no database and no agent of its own behind it. Today that particular message would
     * pass without this entry, because the raw-send intake stamps every message it takes with
     * one source of its own ({@see HilosMailer::send()}) whoever called it; the row says what
     * is true of the master rather than leaning on where one caller's stamp comes from. Cron
     * and binary frames keep a single source each, because there the source really does pick
     * the transport the signal may arrive over.
     */
    private const array ALLOWED_SIGNAL_SOURCES = [
        SignalTypeConstants::AGENT_SIGNAL => [SignalSource::AGENT, SignalSource::WORKER, SignalSource::DAEMON],
        SignalTypeConstants::CRON => [SignalSource::DAEMON],
        SignalTypeConstants::FRAME_BINARY => [SignalSource::WEBSOCKET],
    ];

    /**
     * @var list<string> Signal types whose route is taken from a declared registry, so that an
     *     empty destination list means the route is missing rather than idle.
     */
    private const array DESTINATION_EXPECTED_SIGNAL_TYPES = [
        SignalTypeConstants::AGENT_SIGNAL,
        SignalTypeConstants::ACTION,
        SignalTypeConstants::COMMAND_REQUEST,
        SignalTypeConstants::HTTP_REQUEST,
    ];

    /**
     * @var list<string> Signal types delivered to browsers by fan-out rather than by address,
     *     so that on a cluster they have to be carried to every node instead of resolved here.
     *
     * All four are answered from the subscription registry or the connection list of one node
     * ({@see getWebSocketDestinations()}), which is exactly why the cluster cannot resolve them
     * centrally: this node knows only its own. ws_user is absent because it names its target,
     * and a named target is an address the connection index can place. ws_session names something
     * too, but not an address: a session is a set of sockets, and only the node holding them can
     * say which ones - the index maps accept keys, and there is no accept key here to map.
     */
    private const array CLIENT_FANOUT_SIGNAL_TYPES = [
        SignalTypeConstants::WS_ALL,
        SignalTypeConstants::WS_ALL_CONNECTED,
        SignalTypeConstants::WS_GROUP,
        SignalTypeConstants::WS_SESSION,
    ];

    /** @var int Byte length of the random per-process emitter identity */
    private const int EMITTER_RANDOM_BYTES = 8;

    /** @var string Separates the parts of a destination dedupe key; never appears inside a part */
    private const string DESTINATION_KEY_SEPARATOR = '|';

    /** The membership admitted by the immediately preceding local group subscription. */
    private ?GroupJoinSignalData $admittedGroupJoin = null;

    /** @var ?WeakMap<SessionStateSignalData, DeferredGroupSocketReplies> Initiating session replies for an exact handshake */
    private ?WeakMap $deferredGroupSocketReplies = null;

    /** @var SplQueue<SignalDTO|LocalClientSignalBatch> Original FIFO; local batches occupy one finite obligation */
    private SplQueue $queuedSignals;

    /** @internal Physical position of the last enqueue, including local batches and RT. */
    public private(set) int $dispatchTail = 0;

    /** @internal First remaining physical position, or one past the tail of an empty FIFO. */
    public private(set) int $dispatchHead = 1;

    /** @var array<int, int> Successors across holes left by selective terminal removal. */
    private array $dispatchSuccessors = [];

    /**
     * @internal
     * @var ?WeakReference<SignalDispatchIntake> Exact receiving incarnation, independent of its native wake.
     */
    public private(set) ?WeakReference $dispatchIntake = null;

    /** @var WeakMap<SignalDispatchIntake, WeakReference<SignalDispatcher>> Live FIFO intakes in assignment order. */
    private readonly WeakMap $intakeDispatchers;

    /** @var WeakMap<SignalDispatcher, true> Attached readers waiting to take this published FIFO. */
    private readonly WeakMap $intakeWaiters;

    /** Physical ends observed by open boundaries, including separate child windows. */
    private ?SignalDispatchObservers $dispatchPrefixes = null;

    /** @var ?WeakReference<SignalDispatch> Current ordinary cursor on this physical FIFO */
    private ?WeakReference $activeDispatch = null;

    /** Physical successors may outlive the last raw reader of this FIFO. */
    private ?SignalDispatchOriginIndex $dispatchOrigins = null;

    /** @var array<int, SignalDispatchOrigins> Only causal children still in the queue */
    private array $queuedOrigins = [];

    /** @var WeakMap<LocalAgentSignalSend, true> Numbered worker sends with their original IPC return handle. */
    private readonly WeakMap $workerReceipts;

    /** @var WeakMap<SignalDispatchState, true> Readers waiting for another master's captured head. */
    private WeakMap $waitingReaders;

    /** @var array<string, array<int, int>> Caller cancellation windows, indexed by correlation then last position */
    private array $canceledInputs = [];

    /** @var array<int, array<int, CommandSignalCancellation>> Matching windows to release when the head passes their end */
    private array $canceledInputTails = [];

    private ?SignalHoldIndex $cancellationEnds = null;

    /** Private to this process and its sending IPC for the life of the router. */
    private int $agentSendSequence = 0;

    /** Worker roster used to identify the sender of directly queued envelopes at admission. */
    private ?AgentManager $sendingAgents = null;

    /** Original request or live mirror producing the current worker-local answer. */
    private WebSocketPageSubscribeSignalDTO|PageSubscriptionContext|null $pageAnswerAuthority = null;

    /** Original registration during either an admitted subscribe or a whole resend. */
    private ?PageSubscriptionContext $pageAnswerContext = null;

    /** Authority of the source answer whose callback is running. */
    private ?PageSubscriptionContext $pageFanOutAnswerContext = null;

    /** @var ?Closure(): bool Queue guard shared by the frames of that source answer */
    private ?Closure $pageFanOutQueueGuard = null;

    /** @var ?PageHandoffIdentity Certified identity expected by the current handoff */
    private ?PageHandoffIdentity $pageAnswerIdentity = null;

    /** Active worker-local page answer attempt binding companion and main frames to one outcome. */
    private ?PageAnswerAttempt $pageAnswerAttempt = null;

    /** Worker envelope currently passing through the synchronous, overridable queueSignal hook. */
    private ?SignalDTO $incomingWorkerSignal = null;

    /** @var WeakMap<SignalDTO, (Closure(): bool)|DeferredGroupSocketReplies> Authority of locally queued effects */
    private WeakMap $signalGuards;

    /** @var WeakMap<SignalDTO, true> Locally queued effects that take a turn of their own behind the worker's RT writes */
    private WeakMap $rtTurnSignals;

    /** @var WeakMap<SignalDTO, PageAnswerAttempt> Attempt whose consequences wait for this queued main frame to leave */
    private WeakMap $pageAnswerExits;

    /** @var WeakMap<WebSocketPageSubscribeSignalDTO, WeakReference<PageAnswerAttempt>> Answer queued before its mirror is registered */
    private WeakMap $openingAnswers;

    /** @var WeakMap<SignalDTO, PageAnswerAttempt> Attempt whose exit gates this queued companion frame */
    private WeakMap $pageAnswerCompanions;

    /** @var WeakMap<SignalDTO, bool> Standalone full responses and whether they were queued with unclaimed page debt */
    private WeakMap $standalonePageResponses;

    /** @var WeakMap<AgentAddressedDestination, true> Addresses resolved by placement, eligible for a fresh lookup */
    private WeakMap $placementDestinations;

    /** @var ?Closure(): void Local dispatch cue; worker routers leave it unbound */
    private ?Closure $queueWake = null;

    /** @var bool Whether DB sync broadcast is enabled (false for CLI/migrations) */
    public bool $dbSyncBroadcastEnabled = true;

    /** @var SubscriptionRegistry Worker-local page and group subscription store */
    private SubscriptionRegistry $subscriptions;

    /**
     * @var array<string, TableWindowDescriptorDTO> Windows the subscribing tab reported, by table key
     *
     * One subscription's worth and no more: the map is read by the page's own answer, in the
     * tick that read the frame, and it is gone the moment it is taken. A second connection's
     * frame replaces it rather than joining it, because a frame is never half-answered — the
     * answer to one subscribe is built before the next one is read.
     */
    private array $reportedTableWindows = [];

    /** @var ?string Accept key those windows were reported by, or null when none are held */
    private ?string $reportedTableWindowsAcceptKey = null;

    /**
     * @var array<string, ?list<string>> Secret payload keys by action name, null for a name the
     *     topology does not route. Read once per name: the registries do not change in a process.
     */
    private array $actionSecretFields = [];

    /**
     * @var array<class-string<Hilos>, McpOperationCatalog> Validated Site MCP operations by the facade
     *     that declares them. Built on the first operation signal and kept for the life of the router:
     *     the declarations are constants of the facade, so there is nothing for {@see Hilos::$rt} to
     *     synchronize, and an instance field lets each router keep only the facades it serves.
     */
    private array $mcpOperationCatalogs = [];

    /**
     * @var string Identity of this process as the emitter of the DB and RT syncs it sends.
     *
     * The stamp is the whole verdict on every sync frame, DB and RT, a row sync and a DB
     * clear alike: it travels in the payload and is compared on receive, so suppression
     * holds no state and nothing in it can be evicted or spent. Random rather than the worker
     * index because indexes are reused after a worker restart, and an echo from the
     * dead worker would then suppress a legitimate write in its successor.
     */
    private readonly string $emitter;

    /**
     * Initializes the signal queue, worker-local subscription mirror and this process's emitter identity.
     */
    public function __construct()
    {
        $this->queuedSignals = new SplQueue();
        $this->intakeDispatchers = new WeakMap();
        $this->intakeWaiters = new WeakMap();
        $this->workerReceipts = new WeakMap();
        $this->waitingReaders = new WeakMap();
        $this->signalGuards = new WeakMap();
        $this->rtTurnSignals = new WeakMap();
        $this->pageAnswerExits = new WeakMap();
        $this->openingAnswers = new WeakMap();
        $this->pageAnswerCompanions = new WeakMap();
        $this->standalonePageResponses = new WeakMap();
        $this->placementDestinations = new WeakMap();
        $this->subscriptions = new SubscriptionRegistry();
        $this->emitter = RandomHelper::hex(self::EMITTER_RANDOM_BYTES);
    }

    /** @param DeliveryCleanup $cleanup Master-local guarded owner; worker mirrors retain consuming cleanup */
    public function setSubscriptionCleanup(DeliveryCleanup $cleanup): void
    {
        $this->subscriptions->setCleanup($cleanup);
    }

    /**
     * Returns the emitter identity stamped on the DB and RT syncs this process sends.
     *
     * @return string Emitter identity of this process
     */
    public function getEmitter(): string
    {
        return $this->emitter;
    }

    /**
     * Returns the active project facade class for topology registry reads.
     *
     * Project routers override this so framework routing can read project
     * page subscription ownership from the correct Hilos facade.
     *
     * @return class-string<Hilos> Active project facade class
     */
    protected function hilosClass(): string
    {
        return Hilos::class;
    }

    /**
     * @param string $action Action declared by a page or an agent
     * @return ?string Declaring page from this router's project topology
     */
    public function pageOwningAction(string $action): ?string
    {
        return $this->hilosClass()::getPageActionRoutes()[$action] ?? null;
    }

    /**
     * Returns the fallback owner for page subscriptions to unregistered pages.
     *
     * Return null when unknown pages should not route to an agent.
     *
     * @return ?string Fallback agent type
     */
    protected function getDefaultPageSubscriptionAgentType(): ?string
    {
        return null;
    }

    /**
     * Returns the fallback owner for group subscriptions to unregistered groups.
     *
     * Return null when unknown groups should not route to an agent.
     *
     * @return ?string Fallback agent type
     */
    protected function getDefaultGroupSubscriptionAgentType(): ?string
    {
        return null;
    }

    /**
     * Returns agent types started when daemon delivers DAEMON/SYSTEM bootstrap signals.
     *
     * Used for INITIAL_AGENTS_START and other system signals that should wake project
     * agents via WorkerServer::sendSignalToAgent(). Return an empty list when the
     * project starts agents elsewhere.
     *
     * @return list<string> Agent type identifiers
     */
    protected function getDefaultSystemBootstrapAgentTypes(): array
    {
        return [];
    }

    /**
     * Returns the fallback owner for generic DAEMON/CRON signals without page ownership.
     *
     * Named cron signals declared on pages are resolved from topology before this fallback.
     *
     * @return ?string Fallback agent type
     */
    protected function getDefaultDaemonCronAgentType(): ?string
    {
        return null;
    }

    /**
     * Returns the fallback owner for WebSocket lifecycle service signals.
     *
     * Covers CONNECTION_CLOSE, CONNECTION_LIVENESS and WEBSOCKET/CRON, and HANDSHAKE only in a
     * project that registers no sessions library: the handshake is the one of them that resolves
     * a session, so where a library owns sessions it is addressed there instead (HIL-710). The
     * close and the liveness transition stay here because the connection row they write is the
     * project's (HIL-1566).
     *
     * @return ?string Fallback agent type
     */
    protected function getDefaultWebSocketLifecycleAgentType(): ?string
    {
        return null;
    }

    /**
     * Resolves service-signal owner agent types from the project router protected hooks.
     *
     * Covers DAEMON/SYSTEM bootstrap, generic DAEMON/CRON, and WebSocket lifecycle
     * (HANDSHAKE, CONNECTION_CLOSE, CONNECTION_LIVENESS, WEBSOCKET/CRON). Returns an empty
     * list for any signal these hooks do not own.
     *
     * @param string $source Signal source identifier
     * @param string $signalTypeValue Signal type value
     * @return list<string> Owner agent types, empty when no service-signal route exists
     */
    private function resolveServiceSignalAgentTypes(string $source, string $signalTypeValue): array
    {
        if ($source === SignalSource::DAEMON && $signalTypeValue === SignalTypeConstants::SYSTEM) {
            return $this->nonEmptyAgentTypes($this->getDefaultSystemBootstrapAgentTypes());
        }

        if ($source === SignalSource::DAEMON && $signalTypeValue === SignalTypeConstants::CRON) {
            return $this->nonEmptyAgentTypes([$this->getDefaultDaemonCronAgentType()]);
        }

        if ($source === SignalSource::WEBSOCKET && $signalTypeValue === SignalTypeConstants::HANDSHAKE) {
            return $this->nonEmptyAgentTypes([$this->handshakeAgentType()]);
        }

        if ($source === SignalSource::WEBSOCKET && in_array($signalTypeValue, [
            SignalTypeConstants::CONNECTION_CLOSE,
            SignalTypeConstants::CONNECTION_LIVENESS,
            SignalTypeConstants::CRON,
        ], true)) {
            return $this->nonEmptyAgentTypes([$this->getDefaultWebSocketLifecycleAgentType()]);
        }

        return [];
    }

    /**
     * Names the agent a handshake is delivered to.
     *
     * Asked of the registry rather than of a project hook, because registering the sessions
     * library IS the declaration (HIL-710): a project that has one wants its handshakes
     * resolved there, and one that has none - a headless project - keeps the lifecycle owner
     * it always had. A second place to say so could only ever disagree with the first.
     *
     * Addressing the handshake to the library is also what keeps the move free: the session
     * is resolved where it lives, so a page load costs no hop it did not cost before.
     *
     * @return ?string Agent type the handshake is routed to, or null when neither is declared
     */
    private function handshakeAgentType(): ?string
    {
        $agents = $this->hilosClass()::AGENTS;
        if (array_key_exists(HilosAgentType::HILOS_SESSIONS_LIBRARY, $agents)) {
            return HilosAgentType::HILOS_SESSIONS_LIBRARY;
        }

        return $this->getDefaultWebSocketLifecycleAgentType();
    }

    /**
     * Filters raw project-hook agent types down to non-empty string entries.
     *
     * @param list<?string> $agentTypes Raw agent types from project hooks
     * @return list<string> Non-empty agent types
     */
    private function nonEmptyAgentTypes(array $agentTypes): array
    {
        $result = [];
        foreach ($agentTypes as $agentType) {
            if (is_string($agentType) && $agentType !== '') {
                $result[] = $agentType;
            }
        }

        return $result;
    }

    /**
     * Resolves service-signal routes and wraps them as agent destinations.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Agent destinations, empty when no service-signal route exists
     */
    private function routeToAgentDestinations(SignalDTO $signal): array
    {
        return array_map(
            static fn (string $agentType): AgentDestination => new AgentDestination($agentType),
            $this->resolveServiceSignalAgentTypes(
                $signal->signalSource->getSource(),
                $signal->signalType->getType(),
            ),
        );
    }

    /**
     * @internal
     * @param AgentManager $agents Local worker roster for sends without an explicit instance
     */
    public function bindSendingAgents(AgentManager $agents): void
    {
        $this->sendingAgents = $agents;
    }

    /**
     * @param PageAgentInterface $sender Actual sending agent, including the agent serving a page
     * @param string $signalName Name used for routing
     * @param SignalDataInterface $data Agent payload
     * @param ?string $commandAttemptId Exact parking identity explicitly delegated by the sender
     * @return int Number reserved before the ordinary queue hook can dispatch or issue another send
     * @throws InvalidArgumentException When the signal name is empty
     */
    final public function queueAgentSignal(PageAgentInterface $sender, string $signalName, SignalDataInterface $data,
        ?string $commandAttemptId = null): int
    {
        $name = new SignalName($signalName);
        $sendId = $this->nextAgentSendId();
        $this->queueSignal(
            $sender->getAgentSignalSource(), new SignalType(SignalTypeConstants::AGENT_SIGNAL), $name,
            new AgentSignalData($data, localSender: $sender, localSendId: $sendId, commandAttemptId: $commandAttemptId),
        );
        return $sendId;
    }

    /**
     * Queue signal for dispatch
     *
     * Called by servers to queue signals for later dispatch.
     * Signals are accumulated during tick and dispatched at the end of loop iteration.
     * Routing is performed during dispatch, not during queue.
     *
     * @param SignalSourceInterface $signalSource Signal source identifier
     * @param SignalTypeInterface $signalType Signal type (e.g., 'frame', 'handshake', 'close')
     * @param SignalNameInterface $signalName Signal name
     * @param SignalDataInterface $signalData Signal data DTO
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        $admittedJoin = $this->admittedGroupJoin;
        $this->admittedGroupJoin = null;
        if ($signalData instanceof GroupJoinSignalData && $signalData->membershipGeneration === null) {
            if ($admittedJoin === null || $admittedJoin->acceptKey !== $signalData->acceptKey
                || $admittedJoin->group !== $signalData->group || $admittedJoin->params !== $signalData->params) {
                return;
            }
            $signalData = $admittedJoin;
        }
        $incoming = $this->incomingWorkerSignal;
        $received = $incoming !== null && $incoming->data === $signalData && $incoming->signalName === $signalName
            && $incoming->signalSource === $signalSource && $incoming->signalType === $signalType;
        $this->enqueueSignal($signalSource, $signalType, $signalName, $signalData, receivedMeta: $received ? $incoming->meta : null);
    }

    /**
     * @internal
     * @param string $name Project's handshake signal name
     * @param HandshakeResponseSignalData $response Stamped handshake payload
     * @param DeferredGroupSocketReplies $replies Exact family receipt the handshake waits for
     * @throws InvalidArgumentException When the handshake name is empty
     */
    public function queueSessionHandshake(string $name, HandshakeResponseSignalData $response, DeferredGroupSocketReplies $replies): void
    {
        $this->enqueueSignal(
            $replies->source, new SignalType(SignalTypeConstants::WS_USER), new SignalName($name),
            new WebSocketSignalData(data: $response, targetAcceptKey: $replies->acceptKey), groupReplies: $replies,
        );
    }

    /**
     * @internal
     * @param SignalDTO $signal Original worker queue entry
     * @return ?DeferredGroupSocketReplies Family receipt explicitly associated at enqueue
     */
    public function groupReplyReceipt(SignalDTO $signal): ?DeferredGroupSocketReplies
    {
        $guard = $this->signalGuards[$signal] ?? null;
        return $guard instanceof DeferredGroupSocketReplies ? $guard : null;
    }

    /**
     * Associates the library's ticket and action reply with the initiating handshake when it has a family change.
     *
     * @internal
     * @param SessionStateSignalData $state Original session state still owned by the producer
     * @param DeferredGroupSocketReplies $replies Exact family receipt and generation
     */
    public function rememberSessionGroupReplies(SessionStateSignalData $state, DeferredGroupSocketReplies $replies): void
    {
        if ($state->initiatorAcceptKey() === $replies->acceptKey && ($state->rotationTicket !== null || $state->requestId !== null)) {
            $this->deferredGroupSocketReplies ??= new WeakMap();
            $this->deferredGroupSocketReplies[$state] = $replies;
        }
    }

    /**
     * @param SignalDTO $signal A newly produced browser signal
     * @return ?DeferredGroupSocketReplies Original handshake whose session effect is being queued
     */
    private function sessionGroupRepliesFor(SignalDTO $signal): ?DeferredGroupSocketReplies
    {
        if ($this->deferredGroupSocketReplies === null || $signal->signalType->getType() !== SignalTypeConstants::WS_USER
            || !$signal->data instanceof WebSocketSignalData) {
            return null;
        }
        $data = $signal->data->data;
        if (!$data instanceof SessionRotateSignalData && !$data instanceof PageActionSuccessSignalData) {
            return null;
        }
        $match = null;
        foreach ($this->deferredGroupSocketReplies as $state => $replies) {
            if ($replies->acceptKey === $signal->data->targetAcceptKey && $replies->source == $signal->signalSource
                && ($data instanceof SessionRotateSignalData
                    ? $data->ticket === $state->rotationTicket
                    : $data->action === $state->action && $data->requestId === $state->requestId)) {
                $match = $replies;
            }
        }

        return $match;
    }

    /**
     * @param SignalSourceInterface $source Agent serving the group subscription
     * @param string $acceptKey Original client connection
     * @param GroupResponseSignalData|GroupSubscriptionErrorSignalData $response Group content or refusal
     * @param int $generation Confirmed connection generation at admission
     * @param ?string $groupOperationId Exact join order, or the pending update ended by a refusal
     * @param ?string $groupJoinAttemptId Unfinished browser join ended by a refusal
     * @param ?string $acceptedGroup Full name of the accepted join whose content failed
     * @throws InvalidArgumentException When the response cannot be named
     */
    public function queueGroupSubscriptionAnswer(
        SignalSourceInterface $source,
        string $acceptKey,
        GroupResponseSignalData|GroupSubscriptionErrorSignalData $response,
        int $generation,
        ?string $groupOperationId = null,
        ?string $groupJoinAttemptId = null,
        ?string $acceptedGroup = null,
    ): void {
        $success = $response instanceof GroupResponseSignalData;
        $meta = [SignalDTO::GROUP_MEMBERSHIP_GENERATION => $generation];
        if ($groupOperationId !== null) {
            $meta[SignalDTO::GROUP_OPERATION_ID] = $groupOperationId;
        }
        if ($success || $acceptedGroup !== null) {
            $meta[SignalDTO::RESOLVED_GROUP] = $success ? $response->group : $acceptedGroup;
        } elseif ($groupJoinAttemptId !== null) {
            $meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID] = $groupJoinAttemptId;
        }
        $this->enqueueSignal(
            $source, new SignalType(SignalTypeConstants::WS_USER),
            new SignalName($success ? SignalTypeConstants::GROUP_RESPONSE : SignalConstants::SUBSCRIPTION_GROUP_ERROR),
            new WebSocketSignalData($response, targetAcceptKey: $acceptKey), receivedMeta: $meta,
        );
    }

    /**
     * Queues a whole response from the code that assembled it.
     *
     * @internal
     * @param SignalSourceInterface $source Source of the full response
     * @param string $acceptKey Connection addressed by the response
     * @param PageResponseSignalData $response Full page payload
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueFullPageResponse(SignalSourceInterface $source, string $acceptKey, PageResponseSignalData $response): void
    {
        $type = new SignalType(SignalTypeConstants::WS_USER);
        $name = new SignalName(SignalTypeConstants::PAGE_RESPONSE);
        $data = new WebSocketSignalData($response, targetAcceptKey: $acceptKey);
        $attempt = $this->pageAnswerAttempt;
        if ($attempt?->acceptKey === $acceptKey && $attempt->matchesPage($response->pageKey)) {
            $this->queueSignal($source, $type, $name, $data);
            return;
        }

        $subscription = $this->pageSubscription($acceptKey);
        if ($subscription?->page !== $response->pageKey) {
            return;
        }

        $address = new PageSubscriptionContext($this, $acceptKey, $subscription);
        $this->enqueueSignal($source, $type, $name, $data, $address->admitsQueuedAnswer(...), standalonePageResponse: $address);
    }

    /**
     * @param SignalDataInterface $data Payload being queued at its source
     * @param array<string, mixed> $meta Producer's existing metadata
     * @return array<string, mixed> Metadata with the producer's delivery declaration
     */
    private static function declareDelivery(SignalDataInterface $data, array $meta): array
    {
        if (($data instanceof AgentSignalData || $data instanceof WebSocketSignalData) && $data->data instanceof UnconfirmedSignalData) {
            $meta[SignalDelivery::META_KEY] = SignalDelivery::Unconfirmed->value;
        }
        return $meta;
    }

    /**
     * @param SignalSourceInterface $signalSource Source of the signal
     * @param SignalTypeInterface $signalType Signal transport
     * @param SignalNameInterface $signalName Signal to deliver
     * @param SignalDataInterface $signalData Signal payload
     * @param ?Closure(): bool $current Local authority that follows the original envelope
     * @param ?LocalAgentSignalSend $localSend IPC correlation supplied at ingress
     * @param ?array<string, mixed> $receivedMeta Metadata already declared on the worker, absent for a fresh send
     * @param ?PageSubscription $tableRegistration Original page registration of an addressed table frame
     * @param ?PageSubscriptionContext $standalonePageResponse Address of a full response outside an attempt
     * @param ?DeferredGroupSocketReplies $groupReplies Exact family receipt of the handshake being queued
     * @param bool $inRtTurn Whether the frame takes a turn of its own behind the RT writes streamed before it
     * @throws InvalidArgumentException When the signal name is empty
     */
    private function enqueueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
        ?Closure $current = null,
        ?LocalAgentSignalSend $localSend = null,
        ?array $receivedMeta = null,
        ?PageSubscription $tableRegistration = null,
        ?PageSubscriptionContext $standalonePageResponse = null,
        ?DeferredGroupSocketReplies $groupReplies = null,
        bool $inRtTurn = false,
    ): void {
        $commandAttemptId = match ($signalType->getType()) {
            SignalTypeConstants::COMMAND_REQUEST => $signalData instanceof CommandRequestDTO ? $signalData->commandAttemptId : null,
            SignalTypeConstants::COMMAND_REPLY => $signalData instanceof CommandReplyDTO ? $signalData->commandAttemptId : null,
            SignalTypeConstants::AGENT_SIGNAL => $signalData instanceof AgentSignalData ? $signalData->commandAttemptId : null,
            default => null,
        };
        $localSender = null;
        $localSendId = null;
        if ($receivedMeta === null && $signalType->getType() === SignalTypeConstants::AGENT_SIGNAL && $signalData instanceof AgentSignalData) {
            $localSender = $signalData->localSender;
            $localSendId = $signalData->localSendId;
            $receiptId = $signalData->data instanceof ReceiptFreeSignalData
                ? null : (JournalReceiptScope::stampHandover() ?? $signalData->receiptId);
            if ($localSender !== null || $receiptId !== $signalData->receiptId) {
                $signalData = new AgentSignalData($signalData->data, $receiptId);
            }
        }

        $meta = Hilos::$ac?->captureSignalMeta() ?? [];
        if ($receivedMeta === null) {
            $meta = self::declareDelivery($signalData, $meta);
            if ($commandAttemptId !== null) {
                $meta[SignalDTO::COMMAND_ATTEMPT_ID] = $commandAttemptId;
            }
        } else {
            $meta = $receivedMeta + $meta;
        }
        $attempt = null;
        $attemptOutcome = null;
        $companionAttempt = null;
        if ($signalType->getType() === SignalTypeConstants::WS_USER && $signalData instanceof WebSocketSignalData
            && $signalData->targetAcceptKey !== null) {
            $isDeliveryComplete = $signalData->data instanceof DeliveryCompleteSignalData;
            $fanOut = $isDeliveryComplete ? null : $this->pageFanOutAnswer($signalData->targetAcceptKey);
            if ($fanOut !== null) {
                if (!$this->isPageAnswerCurrent($signalData->targetAcceptKey)) {
                    return;
                }
                $answerCurrent = $this->pageFanOutQueueGuard;
                $current = $current === null ? $answerCurrent : static fn (): bool => $answerCurrent() && $current();
            }
            $answerPage = match (true) {
                $signalData->data instanceof PageResponseSignalData => $signalData->data->pageKey,
                $signalData->data instanceof PageSubscriptionErrorSignalData,
                $signalData->data instanceof PageMovedSignalData => $signalData->data->page,
                default => null,
            };
            if ($answerPage !== null && !$this->isPageAnswerCurrent($signalData->targetAcceptKey)) {
                return;
            }
            $activeAttempt = $this->pageAnswerAttempt;
            if ($receivedMeta === null && $this->incomingWorkerSignal === null) {
                $authority = $this->pageAnswerAuthority?->acceptKey === $signalData->targetAcceptKey
                    ? $this->pageAnswerAuthority : null;
                $subscription = $this->pageAnswerSubscription($signalData->targetAcceptKey);
                // Resume and resend keep the authority of the ordinary socket registration they captured.
                $deliveryId = $subscription?->deliveryId
                    ?? ($authority instanceof PageSubscriptionContext ? $authority->subscription?->socketDeliveryId : null)
                    ?? ($answerPage !== null && $tableRegistration?->page === $answerPage
                        ? $tableRegistration->socketDeliveryId : null)
                    ?? ($answerPage !== null && $standalonePageResponse?->subscription?->page === $answerPage
                        ? $standalonePageResponse->subscription->socketDeliveryId : null);
                if ($answerPage !== null && $deliveryId !== null && ($subscription?->page === $answerPage
                    || ($subscription instanceof WebSocketPageSubscribeSignalDTO && $subscription->page === null
                        && $signalData->data instanceof PageResponseSignalData && $activeAttempt?->acceptKey === $signalData->targetAcceptKey
                        && $activeAttempt->isClaimed() && $activeAttempt->matchesPage($answerPage)))) {
                    $meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] = $deliveryId;
                    $meta[WebSocketPageSubscribeSignalDTO::PAGE] = $answerPage;
                    if ($authority !== null && $this->pageAnswerIdentity !== null) {
                        $meta += $this->pageAnswerIdentity->toMeta();
                    }
                } elseif ($answerPage === null && $tableRegistration !== null) {
                    $deliveryId = $tableRegistration->deliveryId ?? $tableRegistration->socketDeliveryId;
                    if ($deliveryId !== null) {
                        $meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] = $deliveryId;
                        $meta[WebSocketPageSubscribeSignalDTO::PAGE] = $tableRegistration->page;
                    }
                } elseif ($answerPage === null && $authority instanceof WebSocketPageSubscribeSignalDTO
                    && $authority->page !== null && $deliveryId !== null && $activeAttempt?->acceptKey === $signalData->targetAcceptKey
                    && $activeAttempt->isClaimed() && $activeAttempt->translation?->revision !== null) {
                    // The initial state follows the numbered answer's opening through socket packing.
                    $meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] = $deliveryId;
                    $meta[WebSocketPageSubscribeSignalDTO::PAGE] = $authority->page;
                }
            }
            if (!$isDeliveryComplete && $activeAttempt !== null && $activeAttempt->acceptKey === $signalData->targetAcceptKey) {
                if ($answerPage !== null) {
                    if ($activeAttempt->matchesPage($answerPage)) {
                        $attempt = $activeAttempt;
                        $attemptOutcome = match (true) {
                            $signalData->data instanceof PageResponseSignalData => PageAnswerOutcome::Response,
                            $signalData->data instanceof PageMovedSignalData => PageAnswerOutcome::Moved,
                            default => PageAnswerOutcome::Error,
                        };
                        $attemptGuard = $activeAttempt->mainFrameGuard($attemptOutcome);
                        $current = $current === null ? $attemptGuard : static fn (): bool => $attemptGuard() && $current();
                    }
                } else {
                    if (!$this->isPageAnswerCurrent($signalData->targetAcceptKey)) {
                        return;
                    }
                    $companionAttempt = $activeAttempt;
                    $attemptGuard = $activeAttempt->companionFrameGuard();
                    $current = $current === null ? $attemptGuard : static fn (): bool => $attemptGuard() && $current();
                }
            }
        }
        $signal = new SignalDTO(
            $signalSource,
            $signalType,
            $signalName,
            $signalData,
            $meta,
        );
        if ($signalType->getType() === SignalTypeConstants::WS_USER && $signalData instanceof WebSocketSignalData
            && $signalData->data instanceof PageResponseSignalData && $signalData->targetAcceptKey !== null
            && !$this->isPageAnswerCurrent($signalData->targetAcceptKey)) {
            return;
        }
        if ($current === null && $receivedMeta === null) {
            $groupReplies ??= $this->sessionGroupRepliesFor($signal);
        }
        if ($localSender !== null) {
            $localSend = $this->numberAgentSend($signal, $localSender, $localSendId);
        }
        $queued = $this->enqueueEnvelope($signal, $localSend, $current ?? $groupReplies);
        if ($inRtTurn) {
            $this->rtTurnSignals[$queued] = true;
        }
        if ($attempt !== null && $attemptOutcome !== null) {
            $this->acceptPageAnswerFrame($attempt, $attemptOutcome, $queued);
        } elseif ($companionAttempt !== null) {
            $this->pageAnswerCompanions[$queued] = $companionAttempt;
        } elseif ($standalonePageResponse !== null) {
            $acceptKey = $standalonePageResponse->acceptKey;
            $this->standalonePageResponses[$queued] = $this->subscriptions->hasPageDeliveryFailure($acceptKey)
                && $this->subscriptions->pageDeliveryFailurePayer($acceptKey) === null;
        }
    }

    /**
     * Records the main frame an attempt put into the FIFO, and hands it a page debt to pay.
     *
     * A whole page or a move starts paying the connection's page debt here, and the attempt
     * finishes paying it only when this frame leaves the worker ({@see self::decidePageAnswerExit()}).
     * The settlement is staged now, so the consequences the answer stages after its frame — the
     * page's resource and its own bookkeeping — run after the debt is paid, as before. A diagnostic
     * error queued after an accepted whole page follows that attempt as a companion frame.
     *
     * @param PageAnswerAttempt $attempt Attempt that queued the frame
     * @param PageAnswerOutcome $outcome Kind of the frame
     * @param SignalDTO $queued Frame as the FIFO holds it
     */
    private function acceptPageAnswerFrame(PageAnswerAttempt $attempt, PageAnswerOutcome $outcome, SignalDTO $queued): void
    {
        $attempt->acceptMainFrame($outcome);
        $refusal = $outcome === PageAnswerOutcome::Error;
        if ($refusal && $attempt->hasAcceptedResponse()) {
            $this->pageAnswerCompanions[$queued] = $attempt;
            return;
        }
        if (!$attempt->holdsMainFrame($outcome)) {
            return;
        }
        if ($refusal && ($attempt->translation?->revision === null || !isset($queued->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])
            || !$queued->data->data instanceof PageSubscriptionErrorSignalData
            || !in_array($queued->data->data->httpCode, [HttpConstants::HTTP_NOT_FOUND, HttpConstants::HTTP_FORBIDDEN], true))) {
            return;
        }

        if ($outcome !== PageAnswerOutcome::Moved && $attempt->translation?->revision !== null) {
            $authority = $this->pageAnswerSubscription($attempt->acceptKey);
            if ($authority instanceof WebSocketPageSubscribeSignalDTO) {
                $this->openingAnswers[$authority] = WeakReference::create($attempt);
            } elseif ($authority !== null && (!$refusal || $authority->awaitingFirstAnswer || $authority->owesOpeningRefusal($attempt->acceptKey))) {
                $authority->expectTranslation($attempt);
            } elseif ($refusal) {
                return;
            }
        }

        $this->pageAnswerExits[$queued] = $attempt;
        if ($refusal) {
            return;
        }
        if ($outcome === PageAnswerOutcome::Response) {
            $attempt->rememberQueuedResponse($queued);
        }
        $this->subscriptions->payPageDeliveryFailure($attempt);
        $attempt->stage(fn () => $this->subscriptions->settlePageDeliveryFailure($attempt));
    }

    /**
     * @param SignalDTO $signal Worker envelope with its original delivery declaration
     * @param ?LocalAgentSignalSend $localSend Local return address of a numbered send
     * @param ?Closure(): bool $current Master-local authority retained until the first byte
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueWorkerSignal(SignalDTO $signal, ?LocalAgentSignalSend $localSend, ?Closure $current = null): void
    {
        if (isset($signal->meta[PageHandoffIdentity::META_PROOF]) || isset($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])) {
            $this->enqueueEnvelope($signal, $localSend, $current);
            return;
        }
        $delivery = SignalDelivery::of($signal);
        if ($localSend === null && $current === null && $delivery === SignalDelivery::Confirmed) {
            $previous = $this->incomingWorkerSignal;
            $this->incomingWorkerSignal = $signal;
            try {
                $this->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
            } finally {
                $this->incomingWorkerSignal = $previous;
            }
            return;
        }
        $this->enqueueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, $current, $localSend, $signal->meta);
    }

    /** @return int First number a newly registered instance may receive, without consuming it */
    public function firstAvailableAgentSendId(): int
    {
        return $this->agentSendSequence + 1;
    }

    /**
     * @internal
     * @param SignalDTO $signal Outgoing signal with its delivery declaration
     * @param AgentInterface|PageAgentInterface|null $sender Instance that queued the signal or requested the replay
     * @param ?int $sendId Number already reserved by the agent or page
     * @return LocalAgentSignalSend Correlation fixed before dispatch
     */
    public function numberAgentSend(SignalDTO $signal, AgentInterface|PageAgentInterface|null $sender, ?int $sendId = null): LocalAgentSignalSend
    {
        $sendId ??= $this->nextAgentSendId();
        $reportDone = $sender instanceof AbstractAgent && SignalDelivery::confirms($signal) && $sender->watchSentSignal($sendId);
        return new LocalAgentSignalSend($sendId, $reportDone);
    }

    /** @return int Next number for an agent send on this worker, including a test replay */
    public function nextAgentSendId(): int
    {
        return ++$this->agentSendSequence;
    }

    /**
     * Queues an internal producer's envelope with its metadata and delivery declaration.
     *
     * @param SignalDTO $signal Constructed or decoded framework signal
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueSignalEnvelope(SignalDTO $signal): void
    {
        $meta = self::declareDelivery($signal->data, $signal->meta);
        if ($meta !== $signal->meta) {
            $signal = new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, $meta);
        }
        $this->enqueueEnvelope($signal, null, null);
    }

    /**
     * @param SignalDTO $signal Original application envelope
     * @param ?LocalAgentSignalSend $receivedSend Original worker correlation on the master
     * @param Closure|DeferredGroupSocketReplies|null $current Local authority of this queue entry
     * @return SignalDTO Envelope as the FIFO holds it
     * @throws InvalidArgumentException When the signal name is empty
     */
    private function enqueueEnvelope(
        SignalDTO $signal, ?LocalAgentSignalSend $receivedSend, Closure|DeferredGroupSocketReplies|null $current,
    ): SignalDTO {
        if ($signal->isAgentSend()) {
            if ($receivedSend === null) {
                $source = $signal->signalSource;
                $id = $this->sendingAgents?->buildAgentId($source->getType(), $source->getIndex());
                $receivedSend = $this->numberAgentSend($signal, $id === null ? null : $this->sendingAgents->getAgent($id));
            }
            $signal = new SignalDTO($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data, $signal->meta, $receivedSend);
        }
        if ($current !== null) {
            $this->signalGuards[$signal] = $current;
        }
        $this->enqueueDispatchEntry($signal);

        return $signal;
    }

    /**
     * @param string $acceptKey Socket addressed by the answer
     * @param string $page Page being assembled
     * @return ?string Internal delivery ID of the confirmed answer, including a first answer before mirror registration
     */
    final public function confirmedPageAnswerDeliveryId(string $acceptKey, string $page): ?string
    {
        $subscription = $this->pageAnswerSubscription($acceptKey);
        $identity = $subscription instanceof PageSubscription ? $subscription->admittedIdentity : $this->pageAnswerIdentity;
        if ($subscription?->page !== $page || $identity === null || !$this->isPageAnswerCurrent($acceptKey)) {
            return null;
        }

        return $subscription->deliveryId;
    }

    /**
     * @param string $acceptKey Socket addressed by the answer
     * @return WebSocketPageSubscribeSignalDTO|PageSubscription|null Delivery authority bound to this assembly
     */
    private function pageAnswerSubscription(string $acceptKey): WebSocketPageSubscribeSignalDTO|PageSubscription|null
    {
        $authority = $this->pageAnswerAuthority?->acceptKey === $acceptKey ? $this->pageAnswerAuthority : null;

        return match (true) {
            $authority instanceof PageSubscriptionContext => $authority->subscription,
            $authority instanceof WebSocketPageSubscribeSignalDTO => $authority,
            default => $this->pageSubscription($acceptKey),
        };
    }

    /**
     * @template T
     * @param WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority Original request or live mirror answering whole
     * @param Closure(): T $answer Synchronous page dispatch
     * @param ?PageHandoffIdentity $identity Certified identity when answering an owner handoff
     * @return T Result of the page dispatch
     */
    public function withPageAnswerAuthority(
        WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority,
        Closure $answer,
        ?PageHandoffIdentity $identity = null,
    ): mixed {
        $previous = $this->pageAnswerAuthority;
        $previousIdentity = $this->pageAnswerIdentity;
        $previousContext = $this->pageAnswerContext;
        $previousAttempt = $this->pageAnswerAttempt;
        $this->pageAnswerAuthority = $authority;
        $this->pageAnswerIdentity = $identity;
        $this->pageAnswerContext = $authority instanceof PageSubscriptionContext
            ? $authority : new PageSubscriptionContext($this, $authority->acceptKey, $this->pageSubscription($authority->acceptKey));
        $authorityPage = $authority instanceof WebSocketPageSubscribeSignalDTO
            ? $authority->page
            : $authority->subscription?->page;
        $this->pageAnswerAttempt = new PageAnswerAttempt(
            $authority->acceptKey,
            $authorityPage,
            $this->buildAttemptAddressGuard($authority, $identity),
        );
        try {
            $result = $answer();
            if (!$this->isPageAnswerCurrent($authority->acceptKey)) {
                $this->pageAnswerAttempt->cancel();
            }

            return $result;
        } catch (Throwable $e) {
            if (!$this->isPageAnswerCurrent($authority->acceptKey)) {
                $this->pageAnswerAttempt->cancel();
            }
            throw $e;
        } finally {
            $this->pageAnswerAuthority = $previous;
            $this->pageAnswerIdentity = $previousIdentity;
            $this->pageAnswerContext = $previousContext;
            $this->pageAnswerAttempt = $previousAttempt;
        }
    }

    /**
     * @param PageSubscriptionContext $authority Source answer selected before rechecking access
     * @param Closure(): PageResendOutcome $answer Synchronous page dispatch
     * @param ?PageHandoffIdentity $identity Certified identity when answering an owner handoff
     * @return PageResendOutcome Outcome of the page dispatch under the exact assembly authority
     */
    final public function withPageFanOutAnswer(
        PageSubscriptionContext $authority,
        Closure $answer,
        ?PageHandoffIdentity $identity,
    ): PageResendOutcome {
        return $this->withPageAnswerAuthority($authority, function () use ($authority, $answer): PageResendOutcome {
            $previous = $this->pageFanOutAnswerContext;
            $previousGuard = $this->pageFanOutQueueGuard;
            $this->pageFanOutAnswerContext = $authority;
            $accepted = false;
            $this->pageFanOutQueueGuard = static function () use ($authority, &$accepted): bool {
                return $accepted ? $authority->admitsQueuedAnswer() : $authority->admitsOriginalAnswer();
            };
            try {
                $outcome = $answer();
                if (!$this->isPageAnswerCurrent($authority->acceptKey) || $outcome === PageResendOutcome::Unserved) {
                    $this->pageAnswerAttempt?->cancel();

                    return PageResendOutcome::Unserved;
                }
                $accepted = true;

                return $outcome;
            } catch (Throwable $e) {
                $this->pageAnswerAttempt?->cancel();
                throw $e;
            } finally {
                $this->pageFanOutAnswerContext = $previous;
                $this->pageFanOutQueueGuard = $previousGuard;
            }
        }, $identity);
    }

    /**
     * Runs one page answer handler inside the active unclaimed attempt for the same target,
     * or starts a new attempt bound to this call, router, page, and connection.
     *
     * @template T
     * @param string $acceptKey Connection addressed by this page attempt
     * @param string $page Page key being assembled
     * @param Closure(): T $answer Synchronous page handler
     * @param ?WebSocketPageSubscribeSignalDTO $request Original subscribe frame when no mirror authority is active
     * @return T Result of the page handler
     */
    public function withPageAnswerFrame(
        string $acceptKey,
        string $page,
        Closure $answer,
        ?WebSocketPageSubscribeSignalDTO $request = null,
    ): mixed {
        $active = $this->pageAnswerAttempt;
        if ($active !== null && !$active->isClaimed() && $active->acceptKey === $acceptKey && $active->matchesPage($page)) {
            $result = $this->runPageAnswer($page, $answer);
            $authority = $this->pageAnswerSubscription($acceptKey);
            if ($authority instanceof PageSubscription && $authority->awaitingFirstAnswer && $request?->deliveryId !== null) {
                // A parked opening already has its mirror when the first verdict is reached.
                $authority->rememberOpening($this->pageAnswerAttempt, $request);
            }
            return $result;
        }

        $subscription = $this->pageSubscription($acceptKey);
        $authority = $subscription !== null && $subscription->page === $page && $request?->deliveryId === null
            ? new PageSubscriptionContext($this, $acceptKey, $subscription)
            : ($request ?? new PageSubscriptionContext($this, $acceptKey, $subscription));

        return $this->withPageAnswerAuthority($authority, fn () => $this->runPageAnswer($page, $answer));
    }

    /**
     * Rebuild once if the same recipient changed languages during assembly. Start with a fresh
     * window draft under the original authority. Further changes have their own source facts.
     *
     * @template T
     * @param string $page Page being judged
     * @param Closure(): T $answer Handler including the access verdict, without the delivery completion
     * @return T Result for the final attempt
     */
    private function runPageAnswer(string $page, Closure $answer): mixed
    {
        $attempt = $this->pageAnswerAttempt;
        $acceptKey = $attempt->acceptKey;
        $attempt->claim($page);
        $result = $answer();
        if ($attempt->translation?->hasNewerDecision($acceptKey) && $this->pageAnswerContext->isCurrent()) {
            $attempt->cancel();
            $this->pageAnswerAttempt = new PageAnswerAttempt(
                $acceptKey, $page, $this->buildAttemptAddressGuard($this->pageAnswerAuthority, $this->pageAnswerIdentity),
            );
            $this->pageAnswerAttempt->claim($page);
            if ($this->isPageAnswerCurrent($acceptKey)) {
                $result = $answer();
            }
        }
        if ($result === PageResendOutcome::Unserved || !$this->isPageAnswerCurrent($acceptKey)) {
            $this->pageAnswerAttempt->cancel();
        }

        return $result;
    }

    /**
     * @param string $acceptKey Connection addressed by the active page attempt
     * @param string $page Page key being assembled
     * @return bool Whether this attempt already had a full page_response accepted into FIFO
     */
    public function hasAcceptedPageResponse(string $acceptKey, string $page): bool
    {
        $attempt = $this->pageAnswerAttempt;

        return $attempt !== null
            && $attempt->acceptKey === $acceptKey
            && $attempt->matchesPage($page)
            && $attempt->hasAcceptedResponse();
    }

    /**
     * @param WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority Original request or live mirror
     * @param ?PageHandoffIdentity $identity Certified identity when answering an owner handoff
     * @return Closure(): bool Queue-time address check bound to the original routing incarnation
     */
    private function buildAttemptAddressGuard(
        WebSocketPageSubscribeSignalDTO|PageSubscriptionContext $authority,
        ?PageHandoffIdentity $identity,
    ): Closure {
        $router = WeakReference::create($this);
        $acceptKey = $authority->acceptKey;
        $original = $authority instanceof PageSubscriptionContext ? $authority->subscription : null;
        $opening = $authority instanceof WebSocketPageSubscribeSignalDTO && Hilos::hasFeature(HilosFeature::I18N)
            ? $authority->deliveryId : null;

        return static function () use ($router, $acceptKey, $original, $identity, $opening): bool {
            $owner = $router->get();
            if ($owner === null || Hilos::$sr !== $owner) {
                return false;
            }
            $current = $owner->pageSubscription($acceptKey);
            if ($opening !== null && $current?->openingToken() !== $opening) {
                return false;
            }
            if ($original === null) {
                if ($current !== null && !$current->admitsPageAnswer($acceptKey)) {
                    return false;
                }
            } elseif (
                $current === null
                || (!$original->isSameRegistration($current)
                    && !$original->isSameServingRegistration($current)
                    && !$original->isSamePageReturnRegistration($current))
                || !$current->admitsPageAnswer($acceptKey)
            ) {
                return false;
            }

            return $identity === null || $identity == PageHandoffIdentity::current($acceptKey);
        };
    }

    /**
     * @param string $acceptKey Connection addressed by a page answer
     * @return ?PageSubscriptionContext Original address when answering a browser source fact
     */
    public function pageFanOutAnswer(string $acceptKey): ?PageSubscriptionContext
    {
        return $this->pageAnswerContext === $this->pageFanOutAnswerContext && $this->pageAnswerContext?->acceptKey === $acceptKey
            ? $this->pageAnswerContext
            : null;
    }

    /**
     * @param string $acceptKey Connection the whole is being assembled for
     * @param Closure(): void $answer Synchronous assembly and publication
     */
    public function withPageAnswerContext(string $acceptKey, Closure $answer): void
    {
        if ($this->pageAnswerContext?->acceptKey === $acceptKey) {
            $answer();
            return;
        }

        $this->withPageAnswerAuthority(new PageSubscriptionContext($this, $acceptKey, $this->pageSubscription($acceptKey)), $answer);
    }

    /**
     * Holds a consequence of the answer being assembled for a connection until its main frame leaves the worker.
     *
     * Inside the attempt answering this connection the consequence joins that attempt, after
     * everything it staged before, and runs once its page_response or page_moved leaves the
     * worker ({@see self::decidePageAnswerExit()}); a main frame that does not leave throws it
     * away. A consequence staged after the main frame was accepted joins the same attempt and
     * waits for the same exit. Outside such an attempt it runs at once.
     *
     * @param string $acceptKey Connection whose answer the consequence belongs to
     * @param Closure(): void $effect Registry, viewport or page bookkeeping write
     */
    public function stagePageAnswerEffect(string $acceptKey, Closure $effect): void
    {
        $attempt = $this->pageAnswerAttempt;
        if ($attempt?->acceptKey === $acceptKey) {
            $attempt->stage($effect);
        } else {
            $effect();
        }
    }

    /**
     * Answers whether the connection's page debt is being paid by the answer now assembled for it.
     *
     * True only inside that answer's attempt, once its whole page_response was accepted into the
     * FIFO: the work that follows the answer — the counts beside its windows — goes with it.
     * Everybody else still reads the debt as owed until the frame leaves the worker.
     *
     * @param string $acceptKey Connection addressed by the answer
     * @return bool Whether the active attempt accepted a whole page that pays this connection's debt
     */
    public function isPageDebtPaidByActiveAnswer(string $acceptKey): bool
    {
        $attempt = $this->pageAnswerAttempt;

        return $attempt !== null && $attempt->acceptKey === $acceptKey && $attempt->hasAcceptedResponse()
            && $this->subscriptions->pageDeliveryFailurePayer($acceptKey) === $attempt;
    }

    /**
     * @param string $acceptKey Client accept key
     * @return ?PageAnswerAttempt Attempt whose accepted main frame is paying the page debt, or null when none is in flight
     */
    public function pageDeliveryFailurePayer(string $acceptKey): ?PageAnswerAttempt
    {
        return $this->subscriptions->pageDeliveryFailurePayer($acceptKey);
    }

    /**
     * @param string $acceptKey Connection whose window is written or read
     * @return ?PageAnswerAttempt Undecided attempt assembling this connection's answer, holding its window draft
     */
    private function windowDraft(string $acceptKey): ?PageAnswerAttempt
    {
        $attempt = $this->pageAnswerAttempt;

        return $attempt !== null && $attempt->acceptKey === $acceptKey && !$attempt->isDecided() ? $attempt : null;
    }

    /**
     * @param string $acceptKey Connection addressed by a page effect
     * @return bool Whether this answer still owns the mirror and identity it started with
     */
    public function isPageAnswerCurrent(string $acceptKey): bool
    {
        $context = $this->pageAnswerContext;
        if ($context?->acceptKey !== $acceptKey) {
            return $this->pageSubscription($acceptKey)?->admitsPageAnswer($acceptKey) !== false;
        }

        return $context->isCurrent()
            && $this->pageAnswerAttempt?->translation?->isCurrent($acceptKey) !== false
            && ($context === $this->pageFanOutAnswerContext
                ? $context->admitsOriginalAnswer()
                : $context->subscription?->admitsPageAnswer($acceptKey) !== false)
            && ($this->pageAnswerIdentity === null || $this->pageAnswerIdentity == PageHandoffIdentity::current($acceptKey))
            && $context->isCurrent();
    }

    /**
     * @param SignalSourceInterface $source Source of the local effect
     * @param SignalTypeInterface $type Signal transport
     * @param SignalNameInterface $name Signal to deliver
     * @param SignalDataInterface $data Signal payload
     * @param Closure(): bool $current Whether the effect is still authorized at delivery
     * @param ?PageSubscription $tableRegistration Original page registration of an addressed table frame
     * @param bool $inRtTurn Whether an answer to one socket leaves the worker behind the RT writes streamed before it,
     *        and behind the frames waiting for those writes, also when nothing holds the socket itself
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueGuardedSignal(
        SignalSourceInterface $source,
        SignalTypeInterface $type,
        SignalNameInterface $name,
        SignalDataInterface $data,
        Closure $current,
        ?PageSubscription $tableRegistration = null,
        bool $inRtTurn = false,
    ): void {
        $this->enqueueSignal($source, $type, $name, $data, $current, tableRegistration: $tableRegistration, inRtTurn: $inRtTurn);
    }

    /**
     * @param SignalDTO $signal Original signal taken from this queue
     * @return bool Whether its producer asked for a turn behind the RT writes streamed before it
     */
    public function leavesInRtTurn(SignalDTO $signal): bool
    {
        return isset($this->rtTurnSignals[$signal]);
    }

    /**
     * @param SignalDTO $signal Original signal still queued or held here
     * @return bool Whether it can still take effect
     */
    public function isSignalApplicable(SignalDTO $signal): bool
    {
        $current = $this->signalGuards[$signal] ?? null;

        return $current instanceof DeferredGroupSocketReplies ? $current->permitsReply() : ($current === null || $current());
    }

    /**
     * @internal Keep the original application guard on each proposed master-local handoff.
     * @param SignalDTO $signal Original or released envelope
     * @param ?string $address Selected agent, absent when the ordinary cursor takes the FIFO head
     * @return SignalDTO Envelope for the next owner
     */
    public function offerAgentSend(SignalDTO $signal, ?string $address): SignalDTO
    {
        if ($signal->localSend === null || !SignalDelivery::confirms($signal)) {
            return $signal;
        }
        return $this->inheritSignalGuard($signal, $signal->withLocalSend($signal->localSend->offer($address)));
    }

    /**
     * @internal Give the router's action verdict a lifetime independent of its destination walk.
     * @param SignalDTO $signal Action from the local socket before resolving its route
     * @return SignalDTO Envelope with local refusal state when the action has a reply correlation
     * @throws InvalidArgumentException When the original envelope is malformed
     */
    public function prepareActionRoute(SignalDTO $signal): SignalDTO
    {
        if ($signal->signalSource instanceof ActionRequestSource || ActionRequestSource::trackedAction($signal) === null) {
            return $signal;
        }
        return $this->inheritSignalGuard($signal, new SignalDTO(
            new ActionRequestSource($signal->signalSource), $signal->signalType,
            $signal->signalName, $signal->data, $signal->meta, $signal->localSend,
        ));
    }

    /**
     * @param SignalDTO $signal Guarded source envelope
     * @param SignalDTO $next Prepared local envelope for the same delivery
     * @return SignalDTO Prepared envelope with the same application guard
     */
    private function inheritSignalGuard(SignalDTO $signal, SignalDTO $next): SignalDTO
    {
        if (isset($this->signalGuards[$signal])) {
            $this->signalGuards[$next] = $this->signalGuards[$signal];
        }
        return $next;
    }

    /**
     * @param AgentAddressedDestination $destination Originally resolved address
     * @return bool Whether it was resolved by the placement lookup
     */
    public function isPlacementDestination(AgentAddressedDestination $destination): bool
    {
        return isset($this->placementDestinations[$destination]);
    }

    /**
     * Queue DB sync signal (from Object_::sync/delete).
     * Skips if broadcast disabled.
     *
     * Stamps the payload with this process's emitter identity, the way
     * {@see self::queueDbSyncClearedSignal()} does: the stamp is what the receiving side
     * recognizes its own echo by ({@see self::shouldSkipDbSyncApply()}), and it tells
     * that echo from another writer's change to the same row.
     *
     * Under an open transaction the frame waits for the outermost commit. A rollback drops it.
     * A witnessed history write keeps its original frame until a lost commit reply is resolved.
     *
     * @param string $signalName Signal name (e.g. SignalConstants::DB_SYNC_CREATED)
     * @param DbSyncSignalDataInterface $signalData Signal data with collectionKey and idString
     * @param ?int $connectionIndex Connection index, or null for the legacy transaction scope
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueDbSyncSignal(
        string $signalName,
        DbSyncSignalDataInterface $signalData,
        ?int $connectionIndex = null,
    ): void
    {
        if (!$this->dbSyncBroadcastEnabled) {
            return;
        }

        $announce = function () use ($signalName, $signalData): void {
            $this->queueSignal(
                signalSource: new SignalSource(SignalSource::DB),
                signalType: new SignalType($signalName),
                signalName: new SignalName($signalName),
                signalData: $signalData->withEmitter($this->emitter),
            );
        };
        Database::catalogCapture($signalData->collectionKey, $connectionIndex)?->claim($signalData)?->retain($announce);
        Database::afterCommit($announce, $connectionIndex);
    }

    /**
     * Check if a DB sync apply should be skipped because this process emitted the frame.
     *
     * One rule for every DB frame - created, updated, deleted and cleared: the frame is
     * this process's own echo exactly when it carries this process's emitter stamp.
     *
     * An unstamped frame counts as someone else's. For a clear that is the safe side:
     * skipping a foreign truncate is more dangerous than applying an extra one, because
     * rows left standing after a remote delete collide with freshly minted ids.
     *
     * The verdict holds no state, so nothing in it is spent or evicted: no own echo of a
     * row is applied, however many frames of this process for that row are in flight.
     *
     * @param ?string $emitter Emitter identity from the sync payload, null when unstamped
     * @return bool True if this was our broadcast, skip apply
     */
    public function shouldSkipDbSyncApply(?string $emitter): bool
    {
        return $emitter !== null && $emitter === $this->emitter;
    }

    /**
     * Queue a DB sync cleared signal (collection-scoped truncate).
     * Skips if broadcast disabled. Stamps the payload with this process's emitter identity.
     * Under an open transaction the frame is queued when the outermost level commits, and
     * a rollback drops it.
     *
     * @param DbSyncClearedSignalData $signalData Cleared signal data with collectionKey
     * @param ?int $connectionIndex Connection index, or null for the legacy transaction scope
     * @throws InvalidArgumentException When the cleared signal cannot be named
     */
    public function queueDbSyncClearedSignal(
        DbSyncClearedSignalData $signalData,
        ?int $connectionIndex = null,
    ): void
    {
        if (!$this->dbSyncBroadcastEnabled || $signalData->collectionKey === '') {
            return;
        }

        Database::afterCommit(function () use ($signalData): void {
            $this->queueSignal(
                signalSource: new SignalSource(SignalSource::DB),
                signalType: new SignalType(SignalTypeConstants::DB_SYNC_CLEARED),
                signalName: new SignalName(SignalTypeConstants::DB_SYNC_CLEARED),
                signalData: $signalData->withEmitter($this->emitter),
            );
        }, $connectionIndex);
    }

    /**
     * Queue RT sync signal (from RtActions write operations).
     *
     * Stamps the payload with this process's emitter identity, the way
     * {@see self::queueDbSyncSignal()} does: the receiving side tells this process's own
     * echo by it ({@see self::shouldSkipRtSyncApply()}).
     *
     * Under an open transaction the frame is queued when the outermost level commits,
     * and a rollback drops it, exactly as a DB-sync frame: one transaction covers the
     * database and the runtime (HIL-1165).
     *
     * @param string $signalName Signal name (e.g. SignalConstants::RT_SYNC_CREATED)
     * @param RtSyncSignalDataInterface $signalData Signal data with collectionKey and stateId
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        Database::afterCommit(function () use ($signalName, $signalData): void {
            $this->queueSignal(
                signalSource: new SignalSource(SignalSource::RT),
                signalType: new SignalType($signalName),
                signalName: new SignalName($signalName),
                signalData: $signalData->withEmitter($this->emitter),
            );
        });
    }

    /**
     * Check if an RT sync apply should be skipped because this process emitted the frame.
     *
     * One rule for every RT frame - created, updated and deleted: the frame is this
     * process's own echo exactly when it carries this process's emitter stamp. An
     * unstamped frame counts as someone else's.
     *
     * The verdict holds no state, so no own echo of a row is applied, however many
     * frames of this process for that row are in flight, and a foreign frame spends
     * nothing.
     *
     * @param ?string $emitter Emitter identity from the sync payload, null when unstamped
     * @return bool True if this was our broadcast, skip apply
     */
    public function shouldSkipRtSyncApply(?string $emitter): bool
    {
        return $emitter !== null && $emitter === $this->emitter;
    }

    /** @return bool Whether a later dispatch must deliver queued signals, without consuming them */
    public function hasQueuedSignals(): bool
    {
        return !$this->queuedSignals->isEmpty();
    }

    /**
     * Cues only local work, after enqueue. Binding also announces an existing queue without consuming it.
     *
     * @param ?Closure(): void $wake Local readiness sink, null to detach this router's binding
     */
    public function setQueueWake(?Closure $wake): void
    {
        $this->queueWake = $wake;
        if ($this->hasQueuedSignals()) {
            $this->queueWake?->__invoke();
        }
    }

    /** @param LocalClientSignalBatch $batch Finite local browser notifications at this exact FIFO position */
    public function queueLocalClientSignals(LocalClientSignalBatch $batch): void
    {
        $this->enqueueDispatchEntry($batch);
    }

    /** @param SignalDTO|LocalClientSignalBatch $entry One accepted physical position */
    private function enqueueDispatchEntry(SignalDTO|LocalClientSignalBatch $entry): void
    {
        $this->dispatchTail++;
        $this->queuedSignals->enqueue($entry);
        SignalDispatcher::$enqueueOrigin?->recordChild($this);
        $this->queueWake?->__invoke();
    }

    /** @internal Receipt owned by the child just enqueued, until admission or selective removal. */
    public function queuedChildOrigins(): SignalDispatchOrigins
    {
        return $this->queuedOrigins[$this->dispatchTail] ??= new SignalDispatchOrigins($this, $this->dispatchTail);
    }

    /**
     * @internal
     * @param SignalDispatchIntake $intake Incarnation that just took this FIFO
     * @param WeakReference<SignalDispatcher> $dispatcher Master serving this incarnation
     */
    public function assignIntake(SignalDispatchIntake $intake, WeakReference $dispatcher): void
    {
        $previous = $this->dispatchIntake?->get();
        if ($previous !== null) {
            $previous->retire();
            $this->intakeDispatchers[$previous]->get()?->markReady();
        }
        $this->dispatchIntake = WeakReference::create($intake);
        $this->intakeDispatchers[$intake] = $dispatcher;
    }

    /** @internal First position outside the retained ranges of earlier assignments. */
    public function firstUnassignedPosition(): int
    {
        $previous = $this->dispatchIntake?->get();
        if ($previous !== null) {
            return $previous->getWatermark() + 1;
        }
        $first = $this->dispatchHead;
        foreach ($this->intakeDispatchers as $intake => $dispatcher) {
            if ($dispatcher->get() !== null) {
                $first = max($first, $intake->getWatermark() + 1);
            }
        }
        return $first;
    }

    /** @internal Whether the exact last assignment still belongs to a live dispatcher. */
    public function hasAssignedIntake(): bool
    {
        $intake = $this->dispatchIntake?->get();
        return $intake !== null && $this->intakeDispatchers[$intake]->get() !== null;
    }

    /** @internal @param SignalDispatcher $reader Attached master waiting for this FIFO's current assignment to end */
    public function awaitIntakeRelease(SignalDispatcher $reader): void
    {
        $this->intakeWaiters[$reader] = true;
    }

    /** @internal @param SignalDispatcher $reader Master leaving this FIFO's wait or detaching its loop */
    public function removeIntakeWaiter(SignalDispatcher $reader): void
    {
        unset($this->intakeWaiters[$reader]);
    }

    /**
     * @internal
     * @param SignalDispatchIntake $intake Exact incarnation whose capture has ended
     */
    public function releaseIntake(SignalDispatchIntake $intake): void
    {
        unset($this->intakeDispatchers[$intake]);
        if ($this->dispatchIntake?->get() === $intake) {
            $this->dispatchIntake = null;
            if ($this === Hilos::$sr) {
                foreach ($this->intakeWaiters as $reader => $_) {
                    $reader->markReady();
                }
            }
        }
        $this->wakeDispatchReaders();
    }

    /**
     * @internal
     * @param LocalAgentSignalSend $send Exact numbered receipt about to enter this FIFO
     */
    public function recordWorkerReceipt(LocalAgentSignalSend $send): void
    {
        $this->workerReceipts[$send] = true;
    }

    /** @internal @return SignalDispatchOriginIndex Physical obligations of this exact FIFO */
    final public function dispatchOrigins(): SignalDispatchOriginIndex
    {
        return $this->dispatchOrigins ??= new SignalDispatchOriginIndex();
    }

    /**
     * @internal
     * @param SignalDispatchPrefix $prefix Observer of an ordinary range or generated child
     * @param int $tail Last ordinary input, zero for a separate child window
     */
    public function observeDispatchPrefix(SignalDispatchPrefix $prefix, int $tail): void
    {
        ($this->dispatchPrefixes ??= new SignalDispatchObservers())->register($prefix, $tail);
        if ($tail === 0) {
            return;
        }
        $active = $this->activeDispatch?->get();
        if ($active !== null && $active->inputPosition <= $tail) {
            $prefix->captureActive($active);
        }
    }

    /**
     * @internal
     * @param SignalDispatchPrefix $prefix Terminal boundary releasing its physical claim
     * @return ?WeakMap<SignalDispatchState, true> Waiting readers for the master's bounded wake
     */
    public function releaseDispatchPrefix(SignalDispatchPrefix $prefix): ?WeakMap
    {
        $this->dispatchPrefixes?->remove($prefix);
        return $this->takeWaitingReaders();
    }

    /** @internal Wakes the next ordinary reader when this physical cursor actually settles. */
    public function settleDispatch(SignalDispatch $dispatch): void
    {
        if ($this->activeDispatch?->get() === $dispatch) {
            $this->activeDispatch = null;
            $this->wakeDispatchReaders();
        }
    }

    /** @internal Original head for guarded admission, before publishing any head advance. */
    public function dispatchEntry(): SignalDTO|LocalClientSignalBatch
    {
        return $this->queuedSignals->bottom();
    }

    /**
     * @internal
     * @param SignalDispatchState $reader Master about to admit the nonempty FIFO head
     * @param bool $withWorkers Whether this reader can admit ordinary DTOs
     * @return bool Whether this reader may accept the head with its original receipt
     */
    public function canAdmitDispatchHead(SignalDispatchState $reader, bool $withWorkers = true): bool
    {
        $entry = $this->dispatchEntry();
        if ($this->activeDispatch?->get() === null && ($withWorkers || $entry instanceof LocalClientSignalBatch)
            && $this->mayTakeDispatchPosition($reader, $this->dispatchHead, $entry)) {
            return true;
        }
        $this->waitingReaders[$reader] = true;
        return false;
    }

    /**
     * @internal
     * @param CommandSignalCancellation $cancellation Caller whose close captured the pending range
     * @param SignalDispatchIntake $intake Exact assignment whose pending range accepted the cancellation
     */
    public function cancelDispatchInputs(CommandSignalCancellation $cancellation, SignalDispatchIntake $intake): void
    {
        $first = max($this->dispatchHead, $intake->assignedFrom);
        $last = $intake->getWatermark();
        if ($first > $last) {
            return;
        }
        $correlationId = $cancellation->parkingKey;
        $this->canceledInputs[$correlationId][$last] = min($this->canceledInputs[$correlationId][$last] ?? $first, $first);
        $id = spl_object_id($cancellation);
        if (!isset($this->canceledInputTails[$last][$id])) {
            $this->canceledInputTails[$last][$id] = $cancellation;
            $cancellation->pendingEnds++;
        }
        ($this->cancellationEnds ??= new SignalHoldIndex())->add($last);
    }

    /** @internal Whether the queued head belongs to a closed caller's accepted physical range. */
    public function isDispatchHeadCanceled(): bool
    {
        $entry = $this->queuedSignals->bottom();
        $key = $entry instanceof SignalDTO ? $entry->parkingKey() : null;
        if ($key !== null) {
            if ($entry->signalSource instanceof LocalRequestSource && $entry->signalSource->canceledAt($this, $this->dispatchHead)) {
                return true;
            }
            foreach ($this->canceledInputs[$key] ?? [] as $last => $first) {
                if ($first <= $this->dispatchHead && $this->dispatchHead <= $last) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Retires only crossed ends, including holes left by selective removal of worker sends. */
    private function retireCanceledInputs(): void
    {
        while (($last = $this->cancellationEnds?->successor(null)) !== null && $last < $this->dispatchHead) {
            foreach ($this->canceledInputTails[$last] as $cancellation) {
                $correlationId = $cancellation->parkingKey;
                unset($this->canceledInputs[$correlationId][$last]);
                if (empty($this->canceledInputs[$correlationId])) {
                    unset($this->canceledInputs[$correlationId]);
                }
                $cancellation->passEnd();
            }
            unset($this->canceledInputTails[$last]);
            $this->cancellationEnds->remove($last);
        }
    }

    /** @internal Recheck the FIFO after its head advances or an intake releases its capture. */
    public function wakeDispatchReaders(): void
    {
        foreach ($this->takeWaitingReaders() ?? [] as $reader => $_) {
            $reader->wake();
        }
    }

    /** @return ?WeakMap<SignalDispatchState, true> Waiters of this head, detached before any reader can register again */
    private function takeWaitingReaders(): ?WeakMap
    {
        if (count($this->waitingReaders) === 0) {
            return null;
        }
        $waiting = $this->waitingReaders;
        $this->waitingReaders = new WeakMap();
        return $waiting;
    }

    /**
     * @internal Detach worker sends through the original physical end before reporting them.
     * @param array<int, int> $tails Physical ends in intake order, keyed by incarnation
     * @param SignalDispatchState $owner Departing master
     * @return array<int, list<SignalDTO>> Numbered worker sends in FIFO order for each incarnation
     */
    public function takeQueuedAgentSends(array $tails, SignalDispatchState $owner): array
    {
        $keep = [];
        $sends = [];
        $previous = null;
        $position = $this->dispatchHead;
        foreach ($tails as $intakeId => $tail) {
            while ($position <= $tail && count($this->workerReceipts) > 0 && !$this->queuedSignals->isEmpty()) {
                $entry = $this->queuedSignals->dequeue();
                $next = $this->dispatchSuccessors[$position] ?? $position + 1;
                if ($this->hasWorkerReceipt($entry) && $this->mayTakeDispatchPosition($owner, $position, $entry)) {
                    unset($this->workerReceipts[$entry->localSend], $this->dispatchSuccessors[$position], $this->queuedOrigins[$position]);
                    if ($previous === null) {
                        $this->dispatchHead = $next;
                    } else {
                        $this->dispatchSuccessors[$previous] = $next;
                    }
                    $sends[$intakeId][] = $entry;
                } else {
                    $keep[] = $entry;
                    $previous = $position;
                }
                $position = $next;
            }
        }
        while ($keep !== []) {
            $this->queuedSignals->unshift(array_pop($keep));
        }
        $this->advanceDispatchHead();
        return $sends;
    }

    /**
     * @param SignalDTO|LocalClientSignalBatch $entry Original FIFO entry
     * @return bool Whether a confirmed IPC receipt entered at this position
     */
    private function hasWorkerReceipt(SignalDTO|LocalClientSignalBatch $entry): bool
    {
        return $entry instanceof SignalDTO && $entry->localSend !== null && isset($this->workerReceipts[$entry->localSend]);
    }

    /**
     * The earliest live capture serves a numbered send on its original IPC. Other input
     * stays with a capturing stop or browser prefix so its cursor settles on that master.
     *
     * @param SignalDispatchState $reader Dispatcher accepting or retiring the envelope
     * @param int $position Original physical position
     * @param SignalDTO|LocalClientSignalBatch $entry Original envelope or finite local browser cohort
     * @return bool Whether this reader may take the physical position
     */
    private function mayTakeDispatchPosition(SignalDispatchState $reader, int $position, SignalDTO|LocalClientSignalBatch $entry): bool
    {
        $workerSend = $this->hasWorkerReceipt($entry);
        foreach ($this->intakeDispatchers as $intake => $dispatcher) {
            if ($position > $intake->getWatermark()) {
                continue;
            }
            $owner = $dispatcher->get()?->retainedState();
            if ($owner === null) {
                continue;
            }
            if ($workerSend || (($owner->workerInput || $entry instanceof LocalClientSignalBatch) && $owner->guardsInput($intake, $position))) {
                return $owner === $reader;
            }
        }
        return !$workerSend;
    }

    /**
     * @param ?SignalDispatch $dispatch Guarded lifetime accepting the head, absent for synchronous consumption
     * @return SignalDTO|LocalClientSignalBatch|null One original FIFO entry without expanding a local cohort
     */
    public function consumeDispatchEntry(?SignalDispatch $dispatch = null): SignalDTO|LocalClientSignalBatch|null
    {
        if ($this->queuedSignals->isEmpty()) {
            return null;
        }
        $head = $this->dispatchHead;
        if ($dispatch !== null) {
            $this->activeDispatch = WeakReference::create($dispatch);
            $dispatch->inputRouter = $this;
            $origins = $this->queuedOrigins[$head] ?? new SignalDispatchOrigins($dispatch);
            $origins->admit($dispatch);
            $origins->record($this->dispatchOrigins(), $head);
            foreach ($this->dispatchPrefixes?->members() ?? [] as $prefix => $tail) {
                if ($head <= $tail || $prefix->includesChild($this, $head)) {
                    $prefix->captureActive($dispatch);
                }
            }
        }
        $this->dispatchHead = $this->dispatchSuccessors[$head] ?? $head + 1;
        unset($this->dispatchSuccessors[$head], $this->queuedOrigins[$head]);
        $entry = $this->queuedSignals->dequeue();
        if ($entry instanceof SignalDTO && $entry->localSend !== null) {
            unset($this->workerReceipts[$entry->localSend]);
        }
        $this->advanceDispatchHead();
        return $entry;
    }

    /** Releases crossed observation windows after the accepting cursor has taken their debt. */
    private function advanceDispatchHead(): void
    {
        $this->retireCanceledInputs();
        foreach ($this->dispatchPrefixes?->members() ?? [] as $prefix => $tail) {
            $prefix->advanceInput($this);
            if ($tail < $this->dispatchHead && !$prefix->hasChildInput($this)) {
                $this->dispatchPrefixes?->remove($prefix);
            }
        }
        $this->wakeDispatchReaders();
    }

    /** @param Closure(): void $wake Exact binding being detached, leaving a replacement owner intact */
    public function removeQueueWake(Closure $wake): void
    {
        if ($this->queueWake === $wake) {
            $this->queueWake = null;
        }
    }

    /**
     * @return int Current queued prefix length, excluding any already consumed signal
     */
    public function getQueuedSignalCount(): int
    {
        return $this->queuedSignals->count();
    }

    /**
     * Takes the next queued signal without deciding the exit of a page answer.
     *
     * Returns one signal from the queue and removes it, or null when the queue is empty.
     * Callers that defer a main frame until its outgoing turn decide or reject the exit later
     * ({@see self::decidePageAnswerExit()}, {@see self::rejectPageAnswerExit()}).
     *
     * @return ?SignalDTO Queued signal DTO or null
     * @throws InvalidArgumentException When a local notification carries an empty signal name
     * @throws Throwable When a local notification's candidate source or admission callback fails
     */
    public function takeNextQueuedSignal(): ?SignalDTO
    {
        while (!$this->queuedSignals->isEmpty()) {
            $entry = $this->queuedSignals->bottom();
            if ($entry instanceof SignalDTO) {
                $this->consumeDispatchEntry();
                return $entry;
            }
            $signal = $entry->consumeSignal();
            if ($entry->isComplete()) {
                $this->consumeDispatchEntry();
            }
            if ($signal !== null) {
                return $signal;
            }
        }
        return null;
    }

    /**
     * Get next queued signal, deciding the exit of a page answer on its main frame.
     *
     * Returns one signal from queue and removes it.
     * Returns null if queue is empty.
     * Synchronous consuming compatibility. The master uses consumeDispatchEntry() so a local
     * browser cohort remains one finite obligation and advances only inside guarded portions.
     *
     * The main frame of a page answer — its page_response or page_moved — is where that answer
     * leaves the worker, and the decision is taken here, once, with the admission the worker
     * applies to every frame ({@see self::isSignalApplicable()}) and, for a page_response, the
     * currency of its address. Admitted, the attempt applies the consequences it staged and its
     * window draft and pays the page debt before the frame is returned; refused, the attempt
     * throws them away and the debt stands as before the answer. The verdict stays with the
     * frame, so whoever asks isSignalApplicable() about it afterwards hears the same answer, and
     * a consequence that writes more frames queues them behind this one. Whoever drains the queue
     * this way sees the exits the worker would see.
     *
     * @return ?SignalDTO Queued signal DTO or null
     * @throws InvalidArgumentException When a local notification carries an empty signal name
     * @throws Throwable When a local notification's candidate source or admission callback, or a consequence of a page answer, fails
     */
    public function getNextQueuedSignal(): ?SignalDTO
    {
        $signal = $this->takeNextQueuedSignal();
        if ($signal !== null) {
            $this->decidePageAnswerExit($signal);
        }
        return $signal;
    }

    /**
     * @param SignalDTO $signal Queued or taken signal envelope
     * @return ?PageAnswerAttempt Attempt whose consequences wait for this main frame to leave, or null
     */
    public function pageAnswerExitAttempt(SignalDTO $signal): ?PageAnswerAttempt
    {
        return $this->pageAnswerExits[$signal] ?? null;
    }

    /**
     * @param SignalDTO $signal Queued or held signal envelope
     * @return bool Whether the source supplied a whole page at this queue entry
     */
    public function isFullPageResponse(SignalDTO $signal): bool
    {
        return isset($this->standalonePageResponses[$signal])
            || (isset($this->pageAnswerExits[$signal]) && $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof PageResponseSignalData);
    }

    /**
     * @param SignalDTO $signal Full response from the worker FIFO
     * @return bool Whether its original delivery token, when present, still addresses the current mirror
     */
    public function matchesPageResponseDelivery(SignalDTO $signal): bool
    {
        if (Hilos::$sr !== $this) {
            return false;
        }
        if (!isset($signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID])) {
            return true;
        }

        $data = $signal->data;
        return $data instanceof WebSocketSignalData && $data->targetAcceptKey !== null && $data->data instanceof PageResponseSignalData
            && $this->currentPageResponseRegistration($signal, $data->targetAcceptKey, $data->data->pageKey) !== null;
    }

    /**
     * @param SignalDTO $signal Queued or taken signal envelope
     * @return ?PageAnswerAttempt Attempt whose exit gates this companion frame, or null
     */
    public function pageAnswerCompanionAttempt(SignalDTO $signal): ?PageAnswerAttempt
    {
        return $this->pageAnswerCompanions[$signal] ?? null;
    }

    /**
     * Decides once whether a page answer's main frame leaves the worker.
     *
     * A frame that is no main frame of an attempt, and no page_response, keeps its admission as
     * it was queued. The worker drains only the router it holds as Hilos::$sr, so the router
     * deciding an exit installs itself as the current one for the decision and its consequences.
     *
     * @param SignalDTO $signal Signal taken off the queue whose exit is being decided
     * @throws Throwable When the frame's admission callback or a consequence of the page answer fails
     */
    public function decidePageAnswerExit(SignalDTO $signal): void
    {
        $data = $signal->data;
        $attempt = $this->pageAnswerExits[$signal] ?? null;
        $answered = $signal->signalType->getType() === SignalTypeConstants::WS_USER
            && $signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE
            && $data instanceof WebSocketSignalData ? $data->targetAcceptKey : null;
        if ($attempt === null && $answered === null) {
            return;
        }

        $current = Hilos::$sr;
        Hilos::$sr = $this;
        try {
            $admitted = $this->isSignalApplicable($signal) && ($answered === null || $this->isPageAnswerCurrent($answered));
            $this->signalGuards[$signal] = static fn (): bool => $admitted;
            if ($attempt === null) {
                if ($admitted && $answered !== null && isset($this->standalonePageResponses[$signal])) {
                    $this->subscriptions->settleStandalonePageDelivery(
                        $answered, $this->standalonePageResponses[$signal],
                    );
                }
                unset($this->standalonePageResponses[$signal]);
                return;
            }

            unset($this->pageAnswerExits[$signal]);
            if ($data->data instanceof PageSubscriptionErrorSignalData) {
                // A refusal reports the verdict without committing a window draft or paying the page debt.
                if ($admitted) {
                    $this->currentPageResponseRegistration($signal, $attempt->acceptKey, $data->data->page)?->finishOpening();
                }
                $attempt->stayBehind();
                return;
            }
            if ($admitted) {
                if ($data->data instanceof PageMovedSignalData && $attempt->translation?->revision !== null) {
                    $this->currentPageResponseRegistration($signal, $attempt->acceptKey, $data->data->page)?->finishOpening();
                }
                if ($answered !== null && $data->data instanceof PageResponseSignalData) {
                    $registration = $this->currentPageResponseRegistration($signal, $answered, $data->data->pageKey);
                    if ($registration !== null) {
                        if ($data->data->translationRevision !== null) {
                            $registration->confirmTranslation($data->data->translationRevision);
                        }
                        $this->subscriptions->payUnclaimedExitFailure($attempt);
                    }
                }
                $attempt->leave();
            } else {
                $attempt->stayBehind();
                $this->subscriptions->restorePageDeliveryFailure($attempt);
            }
        } finally {
            Hilos::$sr = $current;
        }
    }

    /**
     * Refuses a page answer's main frame that will never leave the worker without evaluating its guard.
     *
     * Marks the frame inapplicable, discards the attempt's staged consequences and window draft,
     * and restores the connection's page debt as before the answer.
     *
     * @param SignalDTO $signal Queued or held signal that will not leave the worker
     */
    public function rejectPageAnswerExit(SignalDTO $signal): void
    {
        $this->signalGuards[$signal] = static fn (): bool => false;
        unset($this->standalonePageResponses[$signal]);
        $attempt = $this->pageAnswerExits[$signal] ?? null;
        if ($attempt === null) {
            return;
        }

        unset($this->pageAnswerExits[$signal]);
        $attempt->stayBehind();
        $this->subscriptions->restorePageDeliveryFailure($attempt);
    }

    /**
     * Cancels an unencodable full answer and returns the first refusal of its registration's debt cycle.
     * The caller writes that independent frame in the original frame's turn.
     *
     * @param SignalDTO $signal Original answer and its delivery metadata
     * @param string $reason Encoder diagnostic, without payload values
     * @return ?SignalDTO Refusal for an open registration that is now owed a page
     * @throws InvalidArgumentException When the subscription error signal cannot be named
     * @throws Throwable When the original signal's admission callback fails
     */
    public function refusePageAnswerEncoding(SignalDTO $signal, string $reason): ?SignalDTO
    {
        $data = $signal->data;
        $acceptKey = $data instanceof WebSocketSignalData ? $data->targetAcceptKey : null;
        $page = $data instanceof WebSocketSignalData && $data->data instanceof PageResponseSignalData ? $data->data->pageKey : null;
        $registration = $acceptKey !== null && $page !== null ? $this->currentPageResponseRegistration($signal, $acceptKey, $page) : null;
        $admitted = $registration !== null && $this->isSignalApplicable($signal)
            && $this->isPageAnswerCurrent($acceptKey)
            && Hilos::$sr === $this && $this->pageSubscription($acceptKey) === $registration;
        $attempt = $this->pageAnswerExitAttempt($signal);

        $this->rejectPageAnswerExit($signal);
        if (!$admitted || !$this->subscriptions->markPageEncodingFailure($acceptKey, $attempt)) {
            return null;
        }

        Logger::error("Page response encoding failed: page={$page}, acceptKey={$acceptKey}, reason={$reason}");

        return new SignalDTO(
            $signal->signalSource,
            $signal->signalType,
            new SignalName(SignalConstants::SUBSCRIPTION_PAGE_ERROR),
            new WebSocketSignalData(
                PageSubscriptionErrorSignalData::forStatus(
                    $page, HttpConstants::HTTP_INTERNAL_ERROR, 'internal_error', translationRevision: $data->data->translationRevision,
                ),
                targetAcceptKey: $acceptKey,
            ),
            $signal->meta,
        );
    }

    /**
     * @param SignalDTO $signal Answer carrying its original delivery token, if it had one
     * @param string $acceptKey Connection addressed by the answer
     * @param string $page Page being answered
     * @return ?PageSubscription Current mirror matching the original delivery address
     */
    private function currentPageResponseRegistration(SignalDTO $signal, string $acceptKey, string $page): ?PageSubscription
    {
        $current = $this->pageSubscription($acceptKey);
        if (Hilos::$sr !== $this || $current?->page !== $page) {
            return null;
        }
        $deliveryId = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null;
        if ($deliveryId !== null && $deliveryId !== $current->deliveryId && $deliveryId !== $current->socketDeliveryId) {
            return null;
        }

        return $current;
    }

    /**
     * Subscribe user to page.
     *
     * @param string $page Page identifier
     * @param WebSocketPageSubscribeSignalDTO $data Subscribe signal (acceptKey, params)
     */
    public function subscribeToPage(string $page, WebSocketPageSubscribeSignalDTO $data): void
    {
        $deliveryId = $this->pageAgentIndexRoute($page)?->source?->followsConnectionIdentity() === true ? $data->deliveryId : null;
        $this->subscriptions->subscribeToPage($data->acceptKey, $page, $data->params, $deliveryId, $data->deliveryId);
        $pending = ($this->openingAnswers[$data] ?? null)?->get();
        if ($pending !== null) {
            $subscription = $this->pageSubscription($data->acceptKey);
            $subscription?->expectTranslation($pending);
            $subscription?->rememberOpening($pending, $data);
            unset($this->openingAnswers[$data]);
        }
        $this->indexNodePage($data->acceptKey);
        $agentType = $this->unboundPageServingAgentType($page);
        if ($agentType !== null) {
            $this->subscriptions->indexServingPage($data->acceptKey, $agentType, null);
        }
    }

    /**
     * Holds the windows a subscribing tab reported, until the answer to that subscription is built.
     *
     * The browser context takes this assembly's report once. A pending opening keeps its
     * original descriptors separately from both this handoff and the committed windows.
     *
     * @param string $acceptKey Accept key of the subscribing connection
     * @param array<string, TableWindowDescriptorDTO> $tableWindows Windows the tab reported, by table key
     */
    public function reportTableWindows(string $acceptKey, array $tableWindows): void
    {
        $this->reportedTableWindows = $acceptKey === '' ? [] : $tableWindows;
        $this->reportedTableWindowsAcceptKey = $acceptKey === '' ? null : $acceptKey;
    }

    /**
     * Takes the windows a tab reported on the subscription now being answered.
     *
     * Answers an empty map to anyone else — a page re-sent to a connection that did not just
     * subscribe, a subscription that reported nothing — which is the cold entry, and the honest
     * answer for it: the table's own declaration says what its first window is. Asking on behalf
     * of another connection takes nothing and clears nothing: the one map held belongs to the
     * connection that reported it, and only its own answer may spend it.
     *
     * @param string $acceptKey Accept key the answer is being built for
     * @return array<string, TableWindowDescriptorDTO> Windows that tab reported, by table key
     */
    public function takeReportedTableWindows(string $acceptKey): array
    {
        if ($this->reportedTableWindowsAcceptKey !== $acceptKey) {
            return [];
        }

        $reported = $this->reportedTableWindows;
        $this->reportedTableWindows = [];
        $this->reportedTableWindowsAcceptKey = null;

        return $reported;
    }

    /**
     * Update user page subscription.
     *
     * Updates parameters of existing page subscription.
     * Throws exception if current page doesn't match the page being updated.
     *
     * @param string $page Page identifier
     * @param WebSocketPageUpdateSubscriptionSignalDTO $data Update signal (acceptKey, params)
     * @throws PageSubscriptionMismatchException If current page doesn't match the page being updated
     * @throws PageSubscriptionNotFoundException If no subscription found
     */
    public function updatePageSubscription(string $page, WebSocketPageUpdateSubscriptionSignalDTO $data): void
    {
        $this->subscriptions->updatePageSubscription($data->acceptKey, $page, $data->params);
        $this->indexNodePage($data->acceptKey);
    }

    /**
     * Records an admitted group at the generation of its connection row.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupSubscribeSignalDTO $data Subscribe signal (acceptKey, params)
     * @param ?int $membershipGeneration Generation already captured at a worker, or null on local admission
     */
    public function subscribeToGroup(
        string $group, WebSocketGroupSubscribeSignalDTO $data, ?int $membershipGeneration = null,
    ): void {
        if ($membershipGeneration !== null) {
            $this->subscriptions->subscribeToGroup($data->acceptKey, $group, $data->params, $membershipGeneration);
            return;
        }

        $this->admittedGroupJoin = null;
        try {
            $connection = Hilos::$rt?->connectionsRegistry()[$data->acceptKey] ?? null;
        } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException $failure) {
            Logger::warning('Group membership admission could not read the connection registry: ' . $failure->getMessage());
            return;
        }
        if ($connection === null) {
            return;
        }
        $generation = $connection->membershipGeneration;
        $this->subscriptions->subscribeToGroup($data->acceptKey, $group, $data->params, $generation);
        if ($this->subscriptions->groupMembershipGeneration($data->acceptKey, $group) === $generation) {
            $this->admittedGroupJoin = new GroupJoinSignalData($group, $data->acceptKey, $data->params, $generation);
        }
    }

    /**
     * Update user group subscription.
     *
     * Updates parameters of existing group subscription.
     * Throws exception if group is not currently subscribed.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupUpdateSubscriptionSignalDTO $data Update signal (acceptKey, params)
     * @throws GroupSubscriptionNotFoundException If group is not currently subscribed
     */
    public function updateGroupSubscription(string $group, WebSocketGroupUpdateSubscriptionSignalDTO $data): void
    {
        $this->subscriptions->updateGroupSubscription($data->acceptKey, $group, $data->params);
    }

    /**
     * Resolves which group a connection holds under a name the client wrote.
     *
     * The client names a group of "my" entity without the entity, so an update or a leave
     * arrives naming the head of the membership the server recorded. The socket master that
     * holds the connection answers it from its registry; a worker keeps no copy of the
     * membership to answer from.
     *
     * @param string $acceptKey Client accept key
     * @param string $group Group name as the client wrote it
     * @return ?string Full group name this connection holds, or null when it holds none
     */
    public function groupSubscriptionName(string $acceptKey, string $group): ?string
    {
        return $this->subscriptions->groupSubscriptionName($acceptKey, $group);
    }

    /**
     * @param string $acceptKey Original subscribed connection
     * @param string $group Group name written by the browser
     * @return Generator<int, void, void, ?string> Bounded membership lookup returning its first live full name
     */
    public function groupSubscriptionNameCandidates(string $acceptKey, string $group): Generator
    {
        return $this->subscriptions->groupNameCandidates($acceptKey, $group);
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $group Resolved full group name
     * @return ?int Generation of the membership currently held under that name
     */
    public function groupMembershipGeneration(string $acceptKey, string $group): ?int
    {
        return $this->subscriptions->groupMembershipGeneration($acceptKey, $group);
    }

    /**
     * @param string $acceptKey Original connection
     * @return ?int Local membership-set revision for validating an absent bounded lookup
     */
    public function groupSubscriptionRevision(string $acceptKey): ?int
    {
        return $this->subscriptions->groupSubscriptionRevision($acceptKey);
    }

    /**
     * Capture after the operation's own local mutation, before another dispatch yield.
     * An exact replacement or a new exact alias can change a worker's original target.
     * An originally absent lookup observes every name its unchanged request could resolve.
     *
     * @param string $acceptKey Original connection
     * @param string $requested Name written by the client
     * @param ?string $resolved Original full name, absent for the ordinary worker refusal
     * @param ?int $membershipGeneration Identity generation of the original operation when known
     * @param ?Closure(): bool $addressCurrent Fresh authority of the original locally indexed address when known
     * @return GroupOperationAuthority Qualification for this operation's remaining physical sends
     */
    public function groupOperationAuthority(
        string $acceptKey, string $requested, ?string $resolved, ?int $membershipGeneration = null, ?Closure $addressCurrent = null,
    ): GroupOperationAuthority {
        $bases = [$this->subscriptions->groupOperationBasis($acceptKey, $resolved ?? $requested, $resolved === null, $membershipGeneration)];
        if ($resolved !== null && $resolved !== $requested) {
            $bases[] = $this->subscriptions->groupOperationBasis($acceptKey, $requested, false, $membershipGeneration);
        }
        return new GroupOperationAuthority(WeakReference::create($this), $bases, $addressCurrent);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact local address the confirmed row describes
     * @param int $generation Generation read from the connection's current RT copy
     * @return ?int Highest confirmed generation of this address, absent after it ends
     */
    public function observeLocalGroupGeneration(BrowserDeliveryTarget $target, int $generation): ?int
    {
        return $this->subscriptions->observeLocalGroupGeneration($target, $generation);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact local address
     * @return ?int Highest confirmed generation ever observed at this address
     */
    public function observedLocalGroupGeneration(BrowserDeliveryTarget $target): ?int
    {
        return $this->subscriptions->observedLocalGroupGeneration($target);
    }

    /**
     * @param BrowserDeliveryTarget $target Original local socket address
     * @param int $generation Confirmed connection generation named by the operation
     * @return bool Whether the registry admits the generation at that address
     */
    public function admitsLocalGroupGeneration(BrowserDeliveryTarget $target, int $generation): bool
    {
        return $this->subscriptions->admitsLocalGroupGeneration($target, $generation);
    }

    /**
     * @param BrowserDeliveryTarget $target Original local socket address
     * @param int $generation Confirmed identity of the browser request
     * @param string $requested Name sent by the browser
     * @param string $attemptId Socket master's identity for the pending request
     * @param Closure(): bool $addressCurrent Fresh authority of the original local address
     * @return GroupOperationAuthority Dispatch guard for the original request
     */
    public function prepareLocalGroupJoin(
        BrowserDeliveryTarget $target, int $generation, string $requested, string $attemptId, Closure $addressCurrent,
    ): GroupOperationAuthority {
        $this->subscriptions->rememberLocalGroupJoin($target, $generation, $requested, $attemptId);
        $subscriptions = WeakReference::create($this->subscriptions);

        return new GroupOperationAuthority(
            WeakReference::create($this), [],
            static fn (): bool => $addressCurrent()
                && $subscriptions->get()?->hasLocalGroupJoin($target, $generation, $requested, $attemptId) === true,
        );
    }

    /**
     * @param BrowserDeliveryTarget $target Original local socket address
     * @param int $generation Confirmed identity of the browser request
     * @param string $group Full name chosen by the owner, or requested name for a refusal
     * @param string $attemptId Socket master's identity for the pending request
     * @return ?string Consumed requested name, absent when the attempt has ended
     */
    public function consumeLocalGroupJoin(BrowserDeliveryTarget $target, int $generation, string $group, string $attemptId): ?string
    {
        return $this->subscriptions->consumeLocalGroupJoin($target, $generation, $group, $attemptId);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact original socket
     * @param int $generation Generation of the pending admission
     * @param string $group Name selected by the admitting owner
     * @param string $attemptId Original prepared admission
     * @return bool Whether that exact request can still apply, independently of RT readiness
     */
    public function hasLocalGroupJoin(BrowserDeliveryTarget $target, int $generation, string $group, string $attemptId): bool
    {
        $base = GroupNameMatch::parameterizedBase($group);
        return $this->subscriptions->hasLocalGroupJoin($target, $generation, $group, $attemptId)
            || ($base !== null && $this->subscriptions->hasLocalGroupJoin($target, $generation, $base, $attemptId));
    }

    /**
     * @param BrowserDeliveryTarget $target Original local socket address
     * @param int $generation Confirmed identity of the browser unsubscribe
     * @param string $requested Name the browser has stopped waiting for
     * @return array<string, true|WorkerClient|PeerNodeSession> Removed IDs and their original handoff addresses
     */
    public function cancelLocalGroupJoins(BrowserDeliveryTarget $target, int $generation, string $requested): array
    {
        return $this->subscriptions->cancelLocalGroupJoins($target, $generation, $requested);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact original socket
     * @param int $generation Generation admitted before handoff
     * @param string $requested Original requested name
     * @param string $attemptId Exact prepared admission being handed off
     * @param WorkerClient|PeerNodeSession $origin Original IPC or remote agent-master process
     */
    public function noteLocalGroupJoinHandoff(
        BrowserDeliveryTarget $target, int $generation, string $requested, string $attemptId, WorkerClient|PeerNodeSession $origin,
    ): void {
        $this->subscriptions->noteLocalGroupJoinHandoff($target, $generation, $requested, $attemptId, $origin);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket whose membership generation ended
     * @param int $through Highest generation retired by the order
     */
    public function beginLocalGroupRetirement(BrowserDeliveryTarget $target, int $through): void
    {
        $this->subscriptions->beginLocalGroupRetirement($target, $through);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket whose retirement a local order must await
     * @return Generator<int, void> Bounded visits and releases of the retired generation
     */
    public function finishLocalGroupRetirement(BrowserDeliveryTarget $target): Generator
    {
        return $this->subscriptions->finishLocalGroupRetirement($target);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact live socket whose RT row has been swept
     * @param int $throughGeneration Largest retired membership generation
     */
    public function retireLocalGroupJoinsThrough(BrowserDeliveryTarget $target, int $throughGeneration): void
    {
        if ($target->getClient() !== null) {
            $this->subscriptions->retireLocalGroupJoinsThrough($target->acceptKey, $throughGeneration);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Original local address with a confirmed generation
     * @param GroupJoinSignalData $join Admitted membership for that address and generation
     * @param ?string $family Family whose selection changes atomically with the join
     * @param ?string $groupOperationId Exact order that admitted the membership
     */
    public function subscribeLocalGroup(
        BrowserDeliveryTarget $target, GroupJoinSignalData $join, ?string $family = null, ?string $groupOperationId = null,
    ): void {
        $generation = $join->membershipGeneration;
        if ($target->acceptKey !== $join->acceptKey || $generation === null || !$this->admitsLocalGroupGeneration($target, $generation)) {
            return;
        }
        if ($family !== null) {
            $this->subscriptions->leaveLocalGroupFamily($target, $family, $generation);
        }
        $this->subscriptions->subscribeToGroup($join->acceptKey, $join->group, $join->params, $generation, $target, $groupOperationId);
    }

    /**
     * Binds one local group membership to the connection's exact active page opening.
     *
     * @param BrowserDeliveryTarget $target Exact local socket address
     * @param string $group Full group name to bind
     * @param int $generation Confirmed identity generation of the socket
     * @param string $page Active page identifier
     * @param string $openingId Exact opening token of the active page subscription
     */
    public function subscribePageScopedLocalGroup(
        BrowserDeliveryTarget $target,
        string $group,
        int $generation,
        string $page,
        string $openingId,
    ): void {
        $this->subscriptions->subscribePageScopedLocalGroup($target, $group, $generation, $page, $openingId);
    }

    /**
     * @param string $acceptKey Connection holding the opening
     * @param string $page Active page identifier
     * @param string $openingId Exact opening token of the active page subscription
     * @param Closure(): void $effect Membership effect awaiting confirmation
     * @return ?Closure(): void Effect guarded by this opening's current admission
     */
    public function guardPageScopedGroupEffect(string $acceptKey, string $page, string $openingId, Closure $effect): ?Closure
    {
        return $this->subscriptions->guardPageScopedGroupEffect($acceptKey, $page, $openingId, $effect);
    }

    /**
     * Ends the membership and its deferred effects for one exact page opening.
     *
     * @param string $acceptKey Connection whose page opening failed or was refused
     * @param string $page Page identifier of the failed opening
     * @param string $openingId Exact opening token of the failed opening
     */
    public function leavePageScopedLocalGroup(string $acceptKey, string $page, string $openingId): void
    {
        $this->subscriptions->leavePageScopedGroupForOpening($acceptKey, $page, $openingId);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact original socket address
     * @param string $family Declared family to clear
     * @param int $generation Current identity generation
     * @return ConnectionOrderResult Whether a family membership was removed
     */
    public function leaveLocalGroupFamily(BrowserDeliveryTarget $target, string $family, int $generation): ConnectionOrderResult
    {
        return $this->subscriptions->leaveLocalGroupFamily($target, $family, $generation);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact original socket address
     * @param string $family Declared family to read
     * @param ?string $group Desired full name, absent for an empty target selection
     * @param int $generation Current identity generation
     * @return ConnectionOrderResult Current selection relative to the desired one
     */
    public function compareLocalGroupFamily(
        BrowserDeliveryTarget $target, string $family, ?string $group, int $generation,
    ): ConnectionOrderResult {
        $names = $this->subscriptions->localGroupFamilyNames($target, $family, $generation);
        return match (true) {
            $names === [] => ConnectionOrderResult::Empty,
            $names === [$group] => ConnectionOrderResult::Same,
            default => ConnectionOrderResult::Different,
        };
    }

    /**
     * @param string $operationId Server-issued id of the pending update
     * @param PreparedGroupUpdate $update Original address, name and admission basis
     * @return ?string Operation id ready for dispatch, absent when the original membership has ended
     */
    public function rememberLocalGroupUpdate(string $operationId, PreparedGroupUpdate $update): ?string
    {
        return $this->subscriptions->rememberLocalGroupUpdate($operationId, $update);
    }

    /**
     * @param BrowserDeliveryTarget $target Original socket address
     * @param string $operationId Server-issued update whose verdict is no longer owed
     */
    public function revokeLocalGroupUpdate(BrowserDeliveryTarget $target, string $operationId): void
    {
        $this->subscriptions->revokeLocalGroupUpdate($target, $operationId);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket accepting the owner's update verdict
     * @param int $generation Current identity generation
     * @param string $group Full membership name sent to the owner
     * @param string $operationId Original pending update
     * @param array<string, string> $params Parameters admitted by the owner
     * @return ConnectionOrderResult Whether the original prepared operation could be applied
     */
    public function applyPreparedLocalGroupUpdate(
        BrowserDeliveryTarget $target, int $generation, string $group, string $operationId, array $params,
    ): ConnectionOrderResult {
        return $this->subscriptions->applyPreparedLocalGroupUpdate($target, $generation, $group, $operationId, $params);
    }

    /** @param BrowserDeliveryTarget $target Indexed address that just ended */
    public function releaseLocalGroups(BrowserDeliveryTarget $target): void
    {
        $this->subscriptions->releaseLocalGroups($target);
    }

    /**
     * Unsubscribe user from page.
     *
     * @param string $page Page identifier
     * @param WebSocketPageUnsubscribeSignalDTO $data Unsubscribe signal (acceptKey)
     */
    public function unsubscribeFromPage(string $page, WebSocketPageUnsubscribeSignalDTO $data): void
    {
        $this->subscriptions->unsubscribeFromPage($data->acceptKey, $page);
    }

    /**
     * Unsubscribe user from group.
     *
     * @param string $group Group identifier
     * @param WebSocketGroupUnsubscribeSignalDTO $data Unsubscribe signal (acceptKey)
     */
    public function unsubscribeFromGroup(string $group, WebSocketGroupUnsubscribeSignalDTO $data): void
    {
        $this->subscriptions->unsubscribeFromGroup($data->acceptKey, $group);
    }

    /**
     * Drops every group membership of a connection, leaving its page subscription alone.
     *
     * The person behind the connection changed (HIL-1284): {@see GroupMembership::leaveAll()}
     * clears this process's mirror through here, and every master and worker does the same on
     * the `group_leave_all` frame.
     *
     * @param string $acceptKey Client accept key
     * @param ?int $throughMembershipGeneration Largest generation to remove, or null for connection cleanup
     */
    public function unsubscribeFromAllGroups(string $acceptKey, ?int $throughMembershipGeneration = null): void
    {
        $this->subscriptions->unsubscribeFromAllGroups($acceptKey, $throughMembershipGeneration);
    }

    /**
     * Reads the per-instance route a page declared, from project topology.
     *
     * The single reader of the per-instance registry: the router asks it to decide whether a
     * signal is addressed off the subscription record, and the master asks it to resolve the
     * address in the first place ({@see DaemonManager}).
     *
     * @param string $page Page name
     * @return ?PageAgentIndexRoute Declared route, or null when the page is not per-instance
     */
    public function pageAgentIndexRoute(string $page): ?PageAgentIndexRoute
    {
        return $this->hilosClass()::getPageAgentIndexRoutes()[$page] ?? null;
    }

    /**
     * Returns a connection's page subscription, or null when it holds none.
     *
     * @param string $acceptKey Accept key identifier
     * @return ?PageSubscription Stored subscription, or null when the connection holds none
     */
    public function pageSubscription(string $acceptKey): ?PageSubscription
    {
        return $this->subscriptions->pageSubscription($acceptKey);
    }

    /**
     * Records which agent serves a connection's page subscription.
     *
     * @param string $acceptKey Accept key identifier
     * @param string $page Page identifier that must match the stored page
     * @param string $agentType Agent type serving the subscription
     * @param ?string $agentIndex Instance index, or null to serve the subscription unindexed
     */
    public function bindPageAgent(string $acceptKey, string $page, string $agentType, ?string $agentIndex, ?string $agentNode = null): void
    {
        $this->subscriptions->bindPageAgent($acceptKey, $page, $agentType, $agentIndex, $agentNode);
    }

    /**
     * Binds the DB row an open page is about, or clears it when the page names none.
     *
     * @param string $acceptKey Accept key identifier
     * @param ?PageResource $resource Row the answer named, or null when the page names none
     */
    public function bindPageResource(string $acceptKey, ?PageResource $resource): void
    {
        $this->subscriptions->bindPageResource($acceptKey, $resource);
    }

    /**
     * Returns the DB row an open page is about, or null when the page names none.
     *
     * @param string $acceptKey Accept key identifier
     * @return ?PageResource Bound row, or null when this connection's page names none
     */
    public function pageResource(string $acceptKey): ?PageResource
    {
        return $this->subscriptions->pageResource($acceptKey);
    }

    /**
     * Drops the DB row bound to a connection's open page.
     *
     * @param string $acceptKey Accept key identifier
     */
    public function clearPageResource(string $acceptKey): void
    {
        $this->subscriptions->clearPageResource($acceptKey);
    }

    /**
     * Unsubscribe user from all subscriptions
     *
     * @param string $acceptKey Accept key identifier
     */
    public function unsubscribeFromAll(string $acceptKey): void
    {
        $this->subscriptions->unsubscribeFromAll($acceptKey);
    }

    /**
     * Stores or replaces a connection's viewport for one table.
     *
     * Inside the attempt answering this connection the write goes into that attempt's window
     * draft and reaches the registry only when the answer leaves the worker ({@see self::stagePageAnswerEffect()}).
     *
     * @param string $acceptKey Client accept key
     * @param TableViewportSubscription $viewport Table viewport descriptor
     */
    public function setTableViewport(string $acceptKey, TableViewportSubscription $viewport): void
    {
        $draft = $this->windowDraft($acceptKey);
        if ($draft === null) {
            $this->subscriptions->setTableViewport($acceptKey, $viewport);
        } else {
            $draft->draftTableViewport($this->subscriptions, $viewport);
        }
    }

    /**
     * Returns a connection's viewport for one table, or null when not set.
     *
     * Inside the attempt answering this connection the attempt's window draft is read over the registry.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return ?TableViewportSubscription Stored viewport or null
     */
    public function getTableViewport(string $acceptKey, string $tableKey): ?TableViewportSubscription
    {
        return $this->windowDraft($acceptKey)?->draftedTableViewport($tableKey)
            ?? $this->subscriptions->getTableViewport($acceptKey, $tableKey);
    }

    /**
     * Returns all table viewports held by a connection, keyed by table key.
     *
     * Inside the attempt answering this connection the attempt's window draft is read over the registry.
     *
     * @param string $acceptKey Client accept key
     * @return array<string, TableViewportSubscription> Viewports keyed by table key
     */
    public function getTableViewports(string $acceptKey): array
    {
        $held = $this->subscriptions->getTableViewports($acceptKey);
        $draft = $this->windowDraft($acceptKey);

        return $draft === null ? $held : array_replace($held, $draft->draftedTableViewports());
    }

    /**
     * Releases one viewport and the table state held alongside it.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     */
    public function forgetTableViewport(string $acceptKey, string $tableKey): void
    {
        $this->subscriptions->forgetTableViewport($acceptKey, $tableKey);
    }

    /**
     * Stores or replaces the options a connection asked counts beside, for one table's filters.
     *
     * Inside the attempt answering this connection the write goes into that attempt's window
     * draft and reaches the registry only when the answer leaves the worker ({@see self::stagePageAnswerEffect()}).
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key the options are for
     * @param array<string, list<int|float|string|bool>> $facets Options to count, by filter key
     */
    public function setTableFacets(string $acceptKey, string $tableKey, array $facets): void
    {
        $draft = $this->windowDraft($acceptKey);
        if ($draft === null) {
            $this->subscriptions->setTableFacets($acceptKey, $tableKey, $facets);
        } else {
            $draft->draftTableFacets($this->subscriptions, $tableKey, $facets);
        }
    }

    /**
     * Returns the options a connection asked counts beside for one table, empty when it asked for none.
     *
     * Inside the attempt answering this connection the attempt's window draft is read over the registry.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return array<string, list<int|float|string|bool>> Options to count, by filter key
     */
    public function getTableFacets(string $acceptKey, string $tableKey): array
    {
        return $this->windowDraft($acceptKey)?->draftedTableFacets($tableKey)
            ?? $this->subscriptions->getTableFacets($acceptKey, $tableKey);
    }

    /**
     * Stores or replaces the row a connection holds in focus for one table, for an open dialog.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key the row belongs to
     * @param string $rowKey Row the connection holds in focus
     */
    public function setTableFocus(string $acceptKey, string $tableKey, string $rowKey): void
    {
        $this->subscriptions->setTableFocus($acceptKey, $tableKey, $rowKey);
    }

    /**
     * Returns the row a connection holds in focus for one table, or null when it holds none.
     *
     * Inside the attempt answering this connection the attempt's window draft is read over the registry.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return ?string Row the connection holds in focus, or null when it holds none for this table
     */
    public function getTableFocus(string $acceptKey, string $tableKey): ?string
    {
        return $this->windowDraft($acceptKey)?->releasesTableFocus($tableKey) === true
            ? null
            : $this->subscriptions->getTableFocus($acceptKey, $tableKey);
    }

    /**
     * Releases the row a connection held in focus for one table.
     *
     * Inside the attempt answering this connection the write goes into that attempt's window
     * draft and reaches the registry only when the answer leaves the worker ({@see self::stagePageAnswerEffect()}).
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     */
    public function clearTableFocus(string $acceptKey, string $tableKey): void
    {
        $draft = $this->windowDraft($acceptKey);
        if ($draft === null) {
            $this->subscriptions->clearTableFocus($acceptKey, $tableKey);
        } else {
            $draft->draftTableFocusRelease($this->subscriptions, $tableKey);
        }
    }

    /**
     * Records that a connection's page could not be delivered, and answers whether to say so.
     *
     * @param string $acceptKey Client accept key
     * @param ?string $companionPage Page of a just-queued handler refusal, if it may share an active answer's exit
     * @return bool Whether this connection is owed the error frame for this failure
     */
    public function markPageDeliveryFailure(string $acceptKey, ?string $companionPage = null): bool
    {
        $openingAttempt = $companionPage !== null && $this->hasAcceptedPageResponse($acceptKey, $companionPage)
            ? $this->pageAnswerAttempt : null;

        return $this->subscriptions->markPageDeliveryFailure($acceptKey, $openingAttempt);
    }

    /**
     * Reads whether the subscription is owed a whole page, without reserving or paying it.
     *
     * @param string $acceptKey Client accept key
     * @return bool Whether the page is owed whole, standing or being paid
     */
    public function hasPageDeliveryFailure(string $acceptKey): bool
    {
        return $this->subscriptions->hasPageDeliveryFailure($acceptKey);
    }

    /**
     * Drops the page debt at once, standing or being paid, and answers whether there was one.
     *
     * @param string $acceptKey Client accept key
     * @return bool Whether the page was owed whole, standing or being paid
     */
    public function clearPageDeliveryFailure(string $acceptKey): bool
    {
        return $this->subscriptions->clearPageDeliveryFailure($acceptKey);
    }

    /**
     * Records that one window is owed whole, and answers whether this call set the debt.
     *
     * A test-and-set: true when this call set the debt, false when it already stood or the accept
     * key is empty. The freeze reads the answer to decide whether to say the window froze and
     * whether to write the line — nothing else. Inside the attempt answering this connection the
     * debt goes into the attempt's window draft, like every window write of that answer.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key of the window
     * @return bool Whether this call set the debt
     */
    public function oweTableWindow(string $acceptKey, string $tableKey): bool
    {
        $draft = $this->windowDraft($acceptKey);
        if ($draft === null || $acceptKey === '') {
            return $this->subscriptions->oweTableWindow($acceptKey, $tableKey);
        }
        if ($this->isTableWindowOwed($acceptKey, $tableKey)) {
            return false;
        }

        $draft->draftTableWindowDebt($this->subscriptions, $tableKey, true);

        return true;
    }

    /**
     * Answers whether one window is owed whole, without clearing the debt.
     *
     * A read rather than a test-and-clear: the catch-up that reads it may fail to build the window,
     * and a debt cleared before the window left would let the next delivery send a delta onto rows
     * the connection never got back.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key of the window
     * @return bool Whether the window is owed whole
     */
    public function isTableWindowOwed(string $acceptKey, string $tableKey): bool
    {
        return $this->windowDraft($acceptKey)?->draftedTableWindowDebt($tableKey)
            ?? $this->subscriptions->isTableWindowOwed($acceptKey, $tableKey);
    }

    /**
     * Clears one window's debt once a built window is on its way to the tab, or the window is gone.
     *
     * Inside the attempt answering this connection the write goes into that attempt's window
     * draft and reaches the registry only when the answer leaves the worker ({@see self::stagePageAnswerEffect()}).
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key of the window
     * @return bool Whether the debt was standing
     */
    public function clearTableWindowDebt(string $acceptKey, string $tableKey): bool
    {
        $draft = $this->windowDraft($acceptKey);
        if ($draft === null) {
            return $this->subscriptions->clearTableWindowDebt($acceptKey, $tableKey);
        }

        $owed = $this->isTableWindowOwed($acceptKey, $tableKey);
        $draft->draftTableWindowDebt($this->subscriptions, $tableKey, false);

        return $owed;
    }

    /**
     * Accept keys currently subscribed to a page, optionally filtered by a single route param.
     *
     * @param string $page Page identifier to match subscriptions against
     * @param ?string $paramKey Route param key to filter on, or null for no filter
     * @param ?string $paramValue Expected route param value (compared as string), or null for no filter
     * @return list<string> Accept keys subscribed to the page
     */
    public function getAcceptKeysForPage(string $page, ?string $paramKey = null, ?string $paramValue = null): array
    {
        return $this->subscriptions->getAcceptKeysForPage($page, $paramKey, $paramValue);
    }

    /**
     * Page subscriptions currently mirrored in this router.
     *
     * Browser context uses this worker-local mirror to send page-shaped
     * signals only to connections that are subscribed in the current worker.
     *
     * @return array<string, array{page: string, params: array<string, string>}> Subscriptions keyed by accept key
     */
    public function getPageSubscriptions(): array
    {
        return $this->subscriptions->getPageSubscriptions();
    }

    /**
     * @return array<string, PageSubscription> Immutable records for a bounded source-master walk
     */
    public function pageSubscriptionRecords(): array
    {
        return $this->subscriptions->pageSubscriptionRecords();
    }

    /** @return int Last admitted page registration incarnation */
    public function pageSubscriptionWatermark(): int
    {
        return $this->subscriptions->pageSubscriptionWatermark();
    }

    /**
     * @param string $acceptKey Connection of one original pending request
     * @param int $through Last registration incarnation visible to the original report
     * @return ?PageSubscription Original registration while unchanged
     */
    public function pageSubscriptionThrough(string $acceptKey, int $through): ?PageSubscription
    {
        return $this->subscriptions->pageSubscriptionThrough($acceptKey, $through);
    }

    /**
     * @param string $nodeId Requested node whose membership changed
     * @return Generator<int, int> Original indexed subscription slots, excluding later navigation
     */
    public function nodePageCandidates(string $nodeId): Generator
    {
        return $this->subscriptions->nodePageCandidates($nodeId);
    }

    /**
     * @param int $slot Original indexed subscription
     * @param string $nodeId Original requested node
     * @return ?string Original connection, absent after replacement or leave
     */
    public function nodePageAcceptKey(int $slot, string $nodeId): ?string
    {
        return $this->subscriptions->nodePageAcceptKey($slot, $nodeId);
    }

    /**
     * @param AgentId $address Effective owner
     * @return ?AgentId Identity of this continuous local address interest
     */
    public function servingPageAddress(AgentId $address): ?AgentId
    {
        return $this->subscriptions->servingPageAddress($address);
    }

    /** @return int Last admitted slot, the inclusive cutoff for one event */
    public function servingPageWatermark(): int
    {
        return $this->subscriptions->servingPageWatermark();
    }

    /**
     * @param int $through Cutoff captured when the event arrived
     * @return Generator<int, AgentId> Still-held interests from that event, keyed by address slot
     */
    public function servingPageAddresses(int $through): Generator
    {
        return $this->subscriptions->servingPageAddresses($through);
    }

    /**
     * @param string $agentType Effective owner
     * @param ?string $agentIndex Effective instance index, or null for a singleton
     * @param ?int $after Last visited slot, absent before the first visit
     * @param int $through Cutoff captured when the event arrived
     * @return ?int Next live registration slot for that address within the cutoff
     */
    public function servingPageSlotAfter(string $agentType, ?string $agentIndex, ?int $after, int $through): ?int
    {
        return $this->subscriptions->servingPageSlotAfter($agentType, $agentIndex, $after, $through);
    }

    /**
     * @param int $slot Original registration slot
     * @param string $agentType Original effective owner
     * @param ?string $agentIndex Original instance index, or null for a singleton
     * @return ?string Original connection while it still holds that opening at that address
     */
    public function servingPageAcceptKey(int $slot, string $agentType, ?string $agentIndex): ?string
    {
        return $this->subscriptions->servingPageAcceptKey($slot, $agentType, $agentIndex);
    }

    /**
     * @param string $agentType Serving agent type
     * @param ?string $agentIndex Serving agent index, or null for an unindexed agent
     * @return list<string> Accept keys whose page is bound to that agent
     */
    public function acceptKeysServedBy(string $agentType, ?string $agentIndex): array
    {
        return $this->subscriptions->acceptKeysServedBy($agentType, $agentIndex);
    }

    /**
     * Accept keys known to this router's subscription registry.
     *
     * In a worker this is the worker-local mirror used by browser
     * fan-out; in the daemon this is the global routing registry used for
     * broadcasts.
     *
     * @return list<string> Unique accept keys from page and group subscriptions
     */
    public function getSubscribedAcceptKeys(): array
    {
        return $this->subscriptions->getSubscribedAcceptKeys();
    }

    /**
     * Get destinations for signal
     *
     * Resolves signal destinations from project topology and service-signal hooks.
     *
     * Composition is ADDITIVE: a single signal may fan out to any combination of
     * destination kinds (WebSocket clients and/or agents). Each contributor below
     * inspects the signal independently and returns zero or more destinations; the
     * results are merged and de-duplicated. This is intentionally not an exclusive
     * switch — nothing caps a signal at a single destination category. Contributors
     * self-gate on signal type/source, so adding one never leaks routes to types it
     * does not own.
     *
     * Projects add their own contributors by overriding additionalDestinations();
     * override this method only for routing the topology registry cannot express.
     *
     * Design principle: route by sender (signal source + type), not by destination.
     * The signal source and type determine where the signal goes; the destination agent
     * does not pull signals — it receives them based on routing rules.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> Resolved delivery targets (agent and/or WebSocket), de-duplicated
     * @throws EnvException When the placement post-pass reads cluster configuration and it is invalid
     * @throws ClusterConfigurationException When a node-addressed agent signal reads the local node
     *     id and cluster mode is on with a missing or invalid node config
     * @throws InvalidArgumentException When a moderation verdict is routed and the project's kind directory is malformed
     */
    public function getDestinations(SignalDTO $signal): array
    {
        $send = $signal->localSend;
        if ($send !== null) {
            $send->placing = null;
        }
        $destinations = array_merge($this->getWebSocketDestinations($signal), ...$this->destinationContributors($signal));
        if ($send !== null) {
            $send->placing = null;
        }
        $destinations = $this->applyPlacement($this->dedupeDestinations($destinations), $send);
        if ($send !== null && static::USE_DESTINATION_CALLBACK) {
            // The project can still fail after parent::getDestinations() returns.
            $send->placing = self::firstAgentDestination($destinations);
        }
        return $this->applyClientLocation($destinations);
    }

    /**
     * Master-only lazy counterpart of getDestinations(); the worker's consuming API is unchanged.
     * A null candidate still spends a visit, including a route check, filtered subscription or duplicate.
     * A project selecting USE_DESTINATION_CALLBACK retains its existing getDestinations()
     * callback and exact output. That project's atomic callback must itself remain bounded.
     *
     * @param SignalDTO $signal Original envelope
     * @return Generator<int, ?Destination> Ordered candidates, with one visit per original subscription
     * @throws EnvException When destination placement reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot read its local node
     * @throws InvalidArgumentException When a moderation kind directory is malformed
     */
    public function destinationCandidates(SignalDTO $signal): Generator
    {
        $send = $signal->localSend;
        if ($send !== null) {
            $send->placing = null;
        }
        $source = $signal->signalSource;
        $actionSource = $source instanceof ActionRequestSource && !$source instanceof PeerActionRequestSource ? $source : null;
        if (static::USE_DESTINATION_CALLBACK) {
            $destinations = $this->getDestinations($signal);
            // A successful override owns the whole result, including a replacement browser-only route.
            if ($send !== null) {
                $send->placing = self::firstAgentDestination($destinations);
            }
            if ($actionSource !== null
                && ($destinations === [] || (count($destinations) === 1 && $destinations[0] instanceof AgentAddressedDestination))) {
                $actionSource->allowRefusal();
            }
            return $this->walkDestinationArray($destinations);
        }

        $clients = $this->webSocketCandidates($signal);
        $contributors = $this->destinationContributors($signal);
        return $this->walkDestinationContributors($clients, $contributors, $send, $actionSource);
    }

    /**
     * ACTION has no browser subscriptions to walk. Its fixed contributors contain the complete route.
     *
     * @param list<list<Destination>> $contributors Fixed action candidates in contributor order
     * @param ActionRequestSource $source Original action's refusal authority
     * @return Generator<int, null> One visit per checked candidate before granting refusal authority
     */
    private function walkActionRefusalCheck(array $contributors, ActionRequestSource $source): Generator
    {
        $first = null;
        foreach ($contributors as $destinations) {
            foreach ($destinations as $destination) {
                yield null;
                if (!$destination instanceof AgentAddressedDestination) {
                    return;
                }
                $key = $this->destinationKey($destination);
                $first ??= $key;
                if ($key !== $first) {
                    return;
                }
            }
        }
        $source->allowRefusal();
    }

    /**
     * @param list<Destination> $destinations Bounded result of the array callback
     * @return ?AgentAddressedDestination First agent whose address is known before the ordered walk
     */
    private static function firstAgentDestination(array $destinations): ?AgentAddressedDestination
    {
        foreach ($destinations as $destination) {
            if ($destination instanceof AgentAddressedDestination) {
                return $destination;
            }
        }
        return null;
    }

    /**
     * @param SignalDTO $signal Original envelope
     * @return list<list<Destination>> Ordered contributors following the browser subscriptions
     * @throws EnvException When a named-node route reads invalid cluster configuration
     * @throws ClusterConfigurationException When a named-node route cannot resolve its local node
     * @throws InvalidArgumentException When a moderation kind directory is malformed
     */
    private function destinationContributors(SignalDTO $signal): array
    {
        $contributors = [
            $this->getClientFanoutDestinations($signal),
            $this->getPageSubscriptionDestinations($signal),
            $this->getGroupSubscriptionDestinations($signal),
            $this->getActionDestinations($signal),
            $this->getCommandDestinations($signal),
            $this->getHttpDestinations($signal),
        ];
        $agents = $this->getAgentDestinations($signal);
        $contributors[] = $agents;
        $send = $signal->localSend;
        if ($send !== null) {
            $send->placing = $agents[0] ?? null;
        }
        $contributors[] = $this->getPageOwnedSignalDestinations($signal);
        if ($send !== null) {
            foreach ($contributors as $contribution) {
                if (($first = self::firstAgentDestination($contribution)) !== null) {
                    $send->placing = $first;
                    break;
                }
            }
        }
        $additional = $this->additionalDestinations($signal);
        if ($send !== null) {
            $send->placing ??= self::firstAgentDestination($additional);
        }
        $contributors[] = $additional;
        return $contributors;
    }

    /**
     * Captures only this node's client subscriptions, preserving the one-hop peer boundary.
     *
     * USE_LOCAL_CLIENT_CALLBACK selects the project's localClientDestinations() callback.
     *
     * @param SignalDTO $signal Forwarded fan-out
     * @return Generator<int, ?Destination> Local candidates, including nonmatching membership visits
     */
    public function localClientCandidates(SignalDTO $signal): Generator
    {
        if (static::USE_LOCAL_CLIENT_CALLBACK) {
            return $this->walkDestinationArray($this->localClientDestinations($signal));
        }

        return $this->webSocketCandidates($signal);
    }

    /**
     * @param BrowserDeliveryTarget $target Original local socket
     * @param int $generation Confirmed identity generation
     * @return Generator<int|string, ?GroupSubscription> Original accepted joins of translated groups, one step per visited group
     */
    public function translatedGroupCandidates(BrowserDeliveryTarget $target, int $generation): Generator
    {
        return $this->subscriptions->translatedGroupCandidates($target, $generation);
    }

    /**
     * @param BrowserDeliveryTarget $target Original socket reached by an addressed response
     * @param string $group Admitted full group name
     * @param int $generation Identity of the connection at admission
     * @param string $groupOperationId Order that created the original membership
     * @return ?WebSocketDestination Exact subscription for the scoped write
     */
    public function confirmedGroupDestination(
        BrowserDeliveryTarget $target, string $group, int $generation, string $groupOperationId,
    ): ?WebSocketDestination {
        $membership = $this->subscriptions->confirmedGroupSubscription($target, $group, $generation, $groupOperationId);
        return $membership === null ? null : new WebSocketDestination($target->acceptKey, $membership, $group);
    }

    /**
     * Rechecked at the physical send after any lookup portions; equal params are insufficient.
     * An explicitly addressed destination without a captured subscription keeps its old contract.
     *
     * @param WebSocketDestination $destination Original local browser candidate
     * @return bool Whether its original subscription is still present
     */
    public function isCurrentClientDestination(WebSocketDestination $destination): bool
    {
        if ($destination->subscription instanceof PageSubscription) {
            return $this->subscriptions->pageSubscription($destination->acceptKey) === $destination->subscription;
        }
        if ($destination->subscription instanceof GroupSubscription && $destination->group !== null) {
            return $this->subscriptions->isCurrentGroupSubscription(
                $destination->acceptKey, $destination->group, $destination->subscription,
            );
        }

        return true;
    }

    /**
     * Tells whether this signal was supposed to reach somebody.
     *
     * True only for the types whose route comes from a declared registry — an agent signal,
     * a page action, a command request. For those an empty destination list has a single
     * meaning: no route was ever declared under that name, and the signal is being dropped.
     * Every other type is routed by live state — who is subscribed, who is connected — where
     * an empty list is the ordinary case and says nothing about the topology.
     *
     * Public because the daemon asks it at the one point where the empty list is known —
     * after every contributor has had its say — and because that keeps the answer testable
     * on its own, without driving a daemon to reach it.
     *
     * @param SignalDTO $signal Signal DTO
     * @return bool True when an empty destination list means a missing route
     */
    public function expectsDestination(SignalDTO $signal): bool
    {
        return in_array($signal->signalType->getType(), self::DESTINATION_EXPECTED_SIGNAL_TYPES, true);
    }

    /**
     * Resolves the browsers of THIS node a signal is meant for, and nothing beyond them.
     *
     * The entry point for the receiving end of a cross-node fan-out: the frame arrives already
     * decided, and all that is left is asking this node's own subscription registry who it goes
     * to. Deliberately not {@see getDestinations()} — that one contributes agents, actions and
     * command replies the sending node has already dealt with, and it would append the fan-out
     * marker again, turning one broadcast into a mesh-wide storm. Skipping it is the one-hop
     * rule expressed as a call, not as a hop counter.
     *
     * The cross-node post-passes are skipped for the same reason: every accept key this
     * registry holds is a socket of this node, so there is nothing here to place elsewhere.
     *
     * @param SignalDTO $signal Signal to resolve against this node's subscriptions
     * @return list<Destination> WebSocket client destinations, or a single all-clients broadcast marker
     */
    public function localClientDestinations(SignalDTO $signal): array
    {
        return $this->getWebSocketDestinations($signal);
    }

    /**
     * Answers where one named agent runs, as the destination that reaches it there.
     *
     * The placement post-pass made available to a caller that has an agent and no list. The
     * ordinary route resolves destinations and places them in one pass, but two deliveries in
     * the master do not come from a route at all — the connection-close fan-out and the
     * unsubscribe of a replaced subscription build their destination from a subscription record
     * (HIL-745). Before this, both delivered it locally, which on a follower reaches workers
     * running no such agent and on a leader starts a second instance of the entity's owner.
     *
     * Same three answers as the walk, decided by the same lookup: the agent stays an
     * {@see AgentDestination} when it runs here, becomes a {@see RemoteAgentDestination} when
     * another node hosts it, and a {@see UnknownAgentDestination} when no node is known to. Off
     * a cluster the lookup does not exist and the destination is returned as it came, so a
     * single node behaves exactly as it did.
     *
     * @param AgentAddressedDestination $destination Agent to locate; a named node is already placed
     * @return AgentAddressedDestination Destination reaching that agent where it actually runs
     * @throws EnvException When the placement lookup reads cluster configuration and it is invalid
     */
    public function placeAgentDestination(AgentAddressedDestination $destination): AgentAddressedDestination
    {
        if (!$destination instanceof AgentDestination) {
            return $destination;
        }
        // The post-pass rewrites in place, so a list of one comes back as a list of one, and
        // every rewrite it can make to an agent destination is itself an addressed agent - as is
        // the untouched input when there is no cluster. Nothing here narrows that back down: the
        // declared return type is the guard, and it is one this branch cannot trip.
        return $this->applyPlacement([$destination])[0];
    }

    /**
     * Rewrites agent destinations by where the placement lookup says the agent runs.
     *
     * Cross-node routing preserves the declarative route-by-sender model: destinations are
     * resolved exactly as before, then this post-pass asks the placement lookup where each
     * agent lives, and the three answers become three destinations. An agent on another node
     * becomes a {@see RemoteAgentDestination} the daemon forwards over the peer channel; an
     * agent of unknown whereabouts becomes an {@see UnknownAgentDestination} the daemon drops
     * with a log; a local agent stays an {@see AgentDestination} and is delivered here.
     *
     * The unknown case is the one worth naming (HIL-670): it used to be the local case, because
     * the lookup answered null for both, so a node with no placement picture delivered the
     * signal into its own workers — which run no such agent, and say nothing about it.
     * Off-cluster, or on a node with no registered lookup, there is no lookup and the list is
     * returned untouched, so single-node behavior is unchanged.
     *
     * Only {@see AgentDestination} is eligible: a browser is placed by its own post-pass
     * ({@see applyClientLocation()}) and a command reply goes back to the node holding the
     * connection through the delivery path's command-origin memory.
     *
     * @param ?LocalAgentSignalSend $send Worker send whose initial route is being resolved
     * @param list<Destination> $destinations Resolved destinations before placement
     * @return list<Destination> Destinations with cross-node and unaddressable agents rewritten
     * @throws EnvException When the placement lookup reads cluster configuration and it is invalid
     */
    private function applyPlacement(array $destinations, ?LocalAgentSignalSend $send = null): array
    {
        $placement = Hilos::$cluster?->workerPlacement();
        if ($placement === null) {
            return $destinations;
        }

        foreach ($destinations as $index => $destination) {
            if (!$destination instanceof AgentDestination) {
                continue;
            }

            if ($send !== null) {
                $send->placing = $destination;
            }
            $location = $placement->locate($destination->agentType, $destination->agentIndex);
            if ($send !== null) {
                $send->placing = null;
            }
            if ($location->kind !== AgentLocationKind::Here) {
                $destinations[$index] = $location->nodeId !== null
                    ? new RemoteAgentDestination($location->nodeId, $destination->agentType, $destination->agentIndex)
                    : new UnknownAgentDestination($destination->agentType, $destination->agentIndex);
            }
            if ($placement instanceof ClusterPlacement) {
                $this->placementDestinations[$destinations[$index]] = true;
            }
        }

        return $destinations;
    }

    /**
     * Rewrites client destinations that resolve to another node into remote destinations.
     *
     * The browser-side twin of {@see applyPlacement()}, and it runs after it for a reason worth
     * naming: the two post-passes are about different halves of the same signal, and neither
     * can turn the other's destinations into its own — a {@see WebSocketDestination} is never
     * an agent and an {@see AgentDestination} is never a socket. Running them in sequence is
     * therefore order-independent, and this order is only the one the list reads in.
     *
     * A connection held by another node becomes a {@see RemoteClientDestination} the daemon
     * forwards over the peer channel; a connection attached here (or any key the lookup reports
     * null for) stays a {@see WebSocketDestination} and is written to locally. Off-cluster, or
     * on a node with no registered lookup, the list is returned untouched, so single-node
     * behavior is unchanged.
     *
     * Only {@see WebSocketDestination} is eligible. {@see AllClientsDestination} and
     * {@see SessionClientsDestination} are deliberately left alone: neither is an address but an
     * instruction to fan out, and the node that holds the connections is the only one that can
     * carry it out — their cross-node half is a separate frame, not a rewritten destination.
     *
     * @param list<Destination> $destinations Resolved destinations before the connection lookup
     * @return list<Destination> Destinations with cross-node clients rewritten to remote
     */
    private function applyClientLocation(array $destinations): array
    {
        $location = Hilos::$cluster?->clientLocation();
        if ($location === null) {
            return $destinations;
        }

        foreach ($destinations as $index => $destination) {
            if (!$destination instanceof WebSocketDestination
                || ($destination->subscription instanceof GroupSubscription && $destination->subscription->target !== null)) {
                continue;
            }

            $nodeId = $location->nodeFor($destination->acceptKey);
            if ($nodeId !== null) {
                $destinations[$index] = new RemoteClientDestination($nodeId, $destination->acceptKey,
                    $destination->subscription === null ? null : $destination);
            }
        }

        return $destinations;
    }

    /**
     * Adds the marker that carries a browser fan-out to the other nodes of the cluster.
     *
     * Added ALONGSIDE the local destinations rather than in place of them, which is what makes
     * it unlike the two post-passes above: they rewrite a target that turned out to live
     * elsewhere, while a fan-out has no single target at all. This node still fans out to its
     * own browsers exactly as before; the marker is the other nodes' half of the same job, and
     * {@see DaemonManager} turns it into one broadcast frame.
     *
     * The frame goes out whether or not an agent, a peer, or anyone else is remote, because
     * the alternative is a flag nobody can compute honestly: a node cannot tell from a signal
     * whether some other node holds a subscriber. It is also what fixes today's silent hole,
     * where a ws_all raised on one node reached only the browsers attached to that node.
     *
     * Contributed only where a connection lookup is registered — that is, on a clustered
     * daemon, which is the one place both client-side cluster seams are installed together.
     * Off-cluster, and in every worker, the list stays empty and delivery is local as before.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> The single fan-out marker, or empty when it is not one / not clustered
     */
    private function getClientFanoutDestinations(SignalDTO $signal): array
    {
        if (!in_array($signal->signalType->getType(), self::CLIENT_FANOUT_SIGNAL_TYPES, true)) {
            return [];
        }

        return Hilos::$cluster?->clientLocation() !== null
            ? [new RemoteFanoutDestination()]
            : [];
    }

    /**
     * Project hook for additional destination contributors.
     *
     * Override to fan a signal out to extra agent or WebSocket destinations that the
     * topology registry cannot express. Returned destinations are merged with the
     * framework contributors and de-duplicated.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> Extra delivery targets merged with the framework contributors
     */
    protected function additionalDestinations(SignalDTO $signal): array
    {
        return [];
    }

    /**
     * Resolve agent destination for page-owned non-action signals, falling back to
     * service-signal defaults when no page owns the signal.
     *
     * A binary frame of a project that declares HilosFeature::UPLOADS is not page-owned: it is a
     * signed chunk of an upload, and uploads live on the connection, so it goes to the uploads
     * agent whatever page is open (HIL-135). The activation validator refuses a page that would
     * claim the frame beside the feature.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Agent destinations for the page-owned signal, or the service-signal fallback
     */
    private function getPageOwnedSignalDestinations(SignalDTO $signal): array
    {
        if ($signal->signalType->getType() === SignalTypeConstants::FRAME_BINARY
            && $this->acceptsSource($signal)
            && in_array(HilosFeature::UPLOADS, Hilos::featuresOf($this->hilosClass()), true)) {
            return [new AgentDestination(HilosAgentType::HILOS_UPLOADS)];
        }

        $pageSignalDestinations = $this->getPageSignalDestinations($signal);

        return $pageSignalDestinations !== []
            ? $pageSignalDestinations
            : $this->routeToAgentDestinations($signal);
    }

    /**
     * Removes duplicate destinations produced by overlapping contributors.
     *
     * Two contributors can legitimately resolve the same page-owned signal to the
     * same agent; a signal must never be delivered to one destination twice.
     * Destination types the framework does not know are keyed by object identity,
     * so a project's custom destinations are never collapsed.
     *
     * @param list<Destination> $destinations Destinations from all contributors
     * @return list<Destination> Unique destinations
     */
    private function dedupeDestinations(array $destinations): array
    {
        if (count($destinations) < 2) {
            return $destinations;
        }

        $seen = [];
        $unique = [];
        foreach ($destinations as $destination) {
            $key = $this->destinationKey($destination);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $destination;
        }

        return $unique;
    }

    /**
     * @param Destination $destination One contributor's target
     * @return string Existing deduplication identity, before placement
     */
    private function destinationKey(Destination $destination): string
    {
        $parts = match (true) {
            $destination instanceof AgentDestination =>
                [AgentDestination::class, $destination->agentType, $destination->agentIndex],
            $destination instanceof RemoteAgentDestination =>
                [RemoteAgentDestination::class, $destination->nodeId, $destination->agentType, $destination->agentIndex],
            $destination instanceof WebSocketDestination => [WebSocketDestination::class, $destination->acceptKey],
            $destination instanceof AllClientsDestination =>
                [AllClientsDestination::class, $destination->excludeAcceptKey, $destination->excludeSessionTokenHash],
            $destination instanceof SessionClientsDestination => [SessionClientsDestination::class, $destination->sessionTokenHash],
            default => [(string) spl_object_id($destination)],
        };

        return implode(self::DESTINATION_KEY_SEPARATOR, array_filter(
            $parts,
            static fn(string|int|null $part): bool => $part !== null,
        ));
    }

    /**
     * @param SignalDTO $signal Browser-addressed envelope
     * @return Generator<int, ?Destination> Captured subscriptions or a fixed-size addressing marker
     */
    private function webSocketCandidates(SignalDTO $signal): Generator
    {
        $targeting = $signal->data instanceof WebSocketSignalData ? $signal->data : null;
        if ($signal->signalType->getType() === SignalTypeConstants::WS_ALL) {
            return $this->walkSubscribedClients($this->subscriptions->pageSubscriptionCandidates(), $targeting?->excludeAcceptKey);
        }
        if ($signal->signalType->getType() === SignalTypeConstants::WS_GROUP && $targeting?->targetGroup !== null) {
            return $this->walkSubscribedClients(
                $this->subscriptions->groupSubscriptionCandidates($targeting->targetGroup),
                $targeting->excludeAcceptKey,
                $targeting->targetGroup,
            );
        }

        return $this->walkDestinationArray($this->getWebSocketDestinations($signal));
    }

    /**
     * @param Generator<string, PageSubscription|GroupSubscription|null> $subscriptions Original connection roster
     * @param ?string $excludeAcceptKey Excluded connection
     * @param ?string $group Full group name, or null for page subscriptions
     * @return Generator<int, ?Destination> One visit for every original connection
     */
    private function walkSubscribedClients(Generator $subscriptions, ?string $excludeAcceptKey, ?string $group = null): Generator
    {
        foreach ($subscriptions as $acceptKey => $subscription) {
            yield $subscription !== null && $acceptKey !== $excludeAcceptKey
                ? new WebSocketDestination($acceptKey, $subscription, $group)
                : null;
        }
    }

    /**
     * @param list<Destination> $destinations Existing callback's exact result
     * @return Generator<int, Destination> Targets in their original order
     */
    private function walkDestinationArray(array $destinations): Generator
    {
        yield from $destinations;
    }

    /**
     * @param Generator<int, ?Destination> $clients Lazy browser contributor
     * @param list<list<Destination>> $contributors Fixed framework contributors and the existing project callback result
     * @param ?LocalAgentSignalSend $send Original worker send during initial placement
     * @param ?ActionRequestSource $actionSource Original action's refusal authority, if this node decides it
     * @return Generator<int, ?Destination> Ordered, deduplicated and placed candidates
     * @throws EnvException When placement configuration is invalid
     */
    private function walkDestinationContributors(
        Generator $clients, array $contributors, ?LocalAgentSignalSend $send, ?ActionRequestSource $actionSource,
    ): Generator {
        if ($actionSource !== null) {
            foreach ($this->walkActionRefusalCheck($contributors, $actionSource) as $visit) {
                yield $visit;
            }
        }

        $seen = [];
        foreach ($this->walkUnplacedContributors($clients, $contributors) as $destination) {
            if ($destination === null) {
                yield null;
                continue;
            }
            $key = $this->destinationKey($destination);
            if (isset($seen[$key])) {
                yield null;
                continue;
            }
            $seen[$key] = true;
            yield $this->applyClientLocation($this->applyPlacement([$destination], $send))[0];
        }
    }

    /**
     * @param Generator<int, ?Destination> $clients Browser snapshot
     * @param list<list<Destination>> $contributors Other contributor snapshots
     * @return Generator<int, ?Destination> One candidate at a time, without concatenating a growing list
     */
    private function walkUnplacedContributors(Generator $clients, array $contributors): Generator
    {
        yield from $clients;
        foreach ($contributors as $destinations) {
            yield from $destinations;
        }
    }

    /**
     * Get agent destinations for user actions.
     *
     * Uses page ACTIONS ownership through the active project topology, then falls
     * back to agent-owned AGENT_ACTIONS ownership for page-independent actions.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Single agent destination, or empty when no action route exists
     */
    private function getActionDestinations(SignalDTO $signal): array
    {
        if ($signal->signalType->getType() !== SignalTypeConstants::ACTION) {
            return [];
        }

        if ($signal->signalSource->getSource() !== SignalSource::WEBSOCKET) {
            return [];
        }

        $actionName = $signal->signalName->getName();

        // An action on a per-instance page goes to the very instance the caller is
        // subscribed to, and to nothing else: with no live subscription there is no
        // instance to name, and acting on a page one is not subscribed to has never
        // meant anything anyway (HIL-627).
        $ownerPage = $this->pageOwningAction($actionName);
        if ($ownerPage !== null && $this->pageAgentIndexRoute($ownerPage) !== null) {
            $boundDestination = $this->boundPageAgentDestination($signal, $ownerPage);
            if ($boundDestination === null) {
                Logger::error(
                    "Action {$actionName} on per-instance page {$ownerPage} has no destination"
                    . ' - the connection holds no bound subscription to that page',
                );

                return [];
            }

            return [$boundDestination];
        }

        $agentType = $this->hilosClass()::getActionAgentRoutes()[$actionName]
            ?? $this->hilosClass()::getAgentActionRoutes()[$actionName]
            ?? null;
        if (!is_string($agentType) || $agentType === '') {
            return [];
        }

        return [new AgentDestination($agentType)];
    }

    /**
     * Get destinations for CLI command signals.
     *
     * COMMAND_REQUEST routes to the agent that owns the command name through the
     * project getCommandAgentRoutes() map. COMMAND_REPLY routes back to the held
     * CLI connection, addressed by the reply's correlation id.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> Command destinations, or empty when unrouted
     */
    private function getCommandDestinations(SignalDTO $signal): array
    {
        $signalType = $signal->signalType->getType();
        $signalData = $signal->data;

        if ($signalType === SignalTypeConstants::COMMAND_REQUEST && $signalData instanceof CommandRequestDTO) {
            $agentType = $this->hilosClass()::getCommandAgentRoutes()[$signalData->command] ?? null;
            if (!is_string($agentType) || $agentType === '') {
                return [];
            }

            return [new AgentDestination($agentType)];
        }

        if ($signalType === SignalTypeConstants::COMMAND_REPLY && $signalData instanceof CommandReplyDTO) {
            if ($signalData->correlationId === '') {
                return [];
            }

            return [new CommandReplyDestination($signalData->correlationId)];
        }

        return [];
    }

    /**
     * Get destinations for the signals of an agent-answered HTTP address.
     *
     * HTTP_REQUEST routes to the agent that declares the method and path, through the project
     * getHttpAgentRoutes() map; placement moves it to the node the agent runs on. HTTP_REPLY
     * routes back to the parked connection: here when the request came from this node or from
     * a node outside any cluster, over the peer channel to the node named by its origin
     * otherwise - that node holds the connection, and nobody else can write to it.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> HTTP destinations, or empty when unrouted
     * @throws EnvException When a reply reads whether the cluster is on and the flag is invalid
     * @throws ClusterConfigurationException When a reply reads this node's id and its config is invalid
     */
    private function getHttpDestinations(SignalDTO $signal): array
    {
        $signalType = $signal->signalType->getType();
        $signalData = $signal->data;

        if ($signalType === SignalTypeConstants::HTTP_REQUEST && $signalData instanceof HttpRequestDTO) {
            $agentType = $this->hilosClass()::getHttpAgentRoutes()[$signalData->method][$signalData->path] ?? null;
            if ($agentType === null) {
                return [];
            }

            return [new AgentDestination($agentType)];
        }

        if ($signalType === SignalTypeConstants::HTTP_REPLY && $signalData instanceof HttpReplyDTO) {
            if ($signalData->correlationId === '') {
                return [];
            }

            if ($signalData->originNodeId === null || $this->isLocalNode($signalData->originNodeId)) {
                return [new HttpReplyDestination($signalData->correlationId)];
            }

            return [new RemoteHttpReplyDestination($signalData->originNodeId, $signalData->correlationId)];
        }

        return [];
    }

    /**
     * Get agent destinations for page subscription signals (subscribe/unsubscribe/update)
     *
     * Uses the active project topology to resolve per-page agent type.
     * Falls back to getDefaultPageSubscriptionAgentType() for unregistered pages.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Single agent destination, or empty when no page route exists
     */
    private function getPageSubscriptionDestinations(SignalDTO $signal): array
    {
        $signalType = $signal->signalType->getType();
        $data = $signal->data;

        $page = match ($signalType) {
            SignalTypeConstants::PAGE_SUBSCRIBE => $data instanceof WebSocketPageSubscribeSignalDTO ? $data->page : null,
            // A re-decision goes exactly where the subscribe it re-judges went: same page,
            // same owning agent, same resolution. It carries the subscribe payload for that
            // reason and not out of convenience ({@see PageAccessReassessment}).
            SignalTypeConstants::PAGE_ACCESS_REASSESS => $data instanceof WebSocketPageSubscribeSignalDTO ? $data->page : null,
            SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION => $data instanceof WebSocketPageUpdateSubscriptionSignalDTO ? $data->page : null,
            SignalTypeConstants::TABLE_VIEWPORT => $data instanceof WebSocketTableViewportSignalDTO ? $data->page : null,
            SignalTypeConstants::TABLE_FACETS => $data instanceof WebSocketTableFacetsSignalDTO ? $data->page : null,
            SignalTypeConstants::TABLE_RENDERED => $data instanceof WebSocketTableRenderedSignalDTO ? $data->page : null,
            SignalTypeConstants::TABLE_ROW_FOCUS => $data instanceof WebSocketTableRowFocusSignalDTO ? $data->page : null,
            // Unsubscribe carries the page in the signal name, which SignalDTO
            // guarantees is non-empty.
            SignalTypeConstants::PAGE_UNSUBSCRIBE => $signal->signalName->getName(),
            default => null,
        };

        if ($page === null) {
            return [];
        }

        // A per-instance page is addressed off its subscription record, which the master
        // resolved once and bound there (HIL-627). Reading it here and computing it there
        // keeps routing a pure function of the registry: resolution, re-resolution, and the
        // check that an update did not move the instance all live where the mutation lives.
        $boundDestination = $this->boundPageAgentDestination($signal, $page);
        if ($boundDestination !== null) {
            return [$boundDestination];
        }

        // A per-instance page has no type-level addressee to fall back to: the agent type it
        // is served by is an indexed one, and naming it without an index would address an
        // instance nobody asked for and nobody can serve. No record means no addressee and a
        // line in the log, exactly as an action without one (HIL-627).
        if ($this->pageAgentIndexRoute($page) !== null) {
            Logger::error(
                "Signal {$signalType} on per-instance page {$page} has no destination"
                . ' - the connection holds no bound subscription to that page',
            );

            return [];
        }

        $agentType = $this->getPageSubscriptionAgentType($page);
        if ($agentType === null) {
            return [];
        }

        return [new AgentDestination($agentType)];
    }

    /**
     * Reads the agent bound to this connection's subscription, for a per-instance page only.
     *
     * Null for a page that declares no per-instance route: it is served by its agent type,
     * through the very code path it always was. Null too when the page declares one but the
     * connection holds no matching bound record - and there the caller has no type to fall
     * back to, so it drops the signal with a line in the log rather than address an instance
     * nobody asked for.
     *
     * @param SignalDTO $signal Signal being routed
     * @param string $page Page the signal names
     * @return ?AgentAddressedDestination Bound destination, or null when the page is not per-instance
     */
    private function boundPageAgentDestination(SignalDTO $signal, string $page): ?AgentAddressedDestination
    {
        if ($this->pageAgentIndexRoute($page) === null) {
            return null;
        }

        $data = $signal->data;
        if (!$data instanceof WebSocketAcceptKeySignalDTO) {
            return null;
        }

        $acceptKey = $data->getAcceptKey();
        if ($acceptKey === null || $acceptKey === '') {
            return null;
        }

        $subscription = $this->subscriptions->pageSubscription($acceptKey);
        if ($subscription === null || $subscription->page !== $page || $subscription->agentType === null) {
            return null;
        }

        return $this->pageServingAgent($subscription);
    }

    /**
     * Resolves page subscription owner from project topology.
     *
     * Public because the master resolves the same question when it addresses a per-instance
     * subscription ({@see DaemonManager}): the project facade is named in one place, here,
     * and a second reader of the registry would be a second thing to keep in step.
     *
     * @param string $page Page name from the subscription signal
     * @return ?string Agent type or null when no route exists
     */
    public function getPageSubscriptionAgentType(string $page): ?string
    {
        $hilosClass = $this->hilosClass();
        $agentType = $hilosClass::getPageRoutes()[$page] ?? null;
        if (is_string($agentType) && $agentType !== '') {
            return $agentType;
        }

        $fallbackAgentType = $this->getDefaultPageSubscriptionAgentType();

        return is_string($fallbackAgentType) && $fallbackAgentType !== ''
            ? $fallbackAgentType
            : null;
    }

    /**
     * Names the agent serving a connection's page by the same rule as getPageSubscriptionDestinations().
     * The master uses this for connection-close fan-out and replacement: a bound instance, otherwise
     * the page's agent type including the project fallback; an unbound per-instance page has no owner.
     *
     * @param PageSubscription $subscription Page record whose serving agent is needed
     * @return ?AgentAddressedDestination Serving agent, or null when the record has no addressee
     */
    public function pageServingAgent(PageSubscription $subscription): ?AgentAddressedDestination
    {
        if ($subscription->agentType !== null) {
            if ($subscription->agentNode !== null && !$this->isLocalNode($subscription->agentNode)) {
                return new RemoteAgentDestination($subscription->agentNode, $subscription->agentType, $subscription->agentIndex);
            }
            return new AgentDestination($subscription->agentType, $subscription->agentIndex);
        }

        $agentType = $this->unboundPageServingAgentType($subscription->page);

        return $agentType === null ? null : new AgentDestination($agentType);
    }

    /**
     * Names the agent of this node that serves a per-instance page to a connection held by another node.
     *
     * The subscription record lives on the master holding the socket, so a re-decision a worker here
     * built from its mirror finds none, and {@see DaemonManager} resolves the address by the rule that
     * addressed the subscribe. Null means nobody here can answer, and that is not an error: this node
     * holds the connection and its tab has left the page, the address leads to another node or to the
     * page's fallback agent, or the person behind the connection is not known here yet.
     *
     * @param string $acceptKey Connection whose page is re-judged
     * @param string $page Per-instance page being re-judged
     * @param ?PageAgentAddress $address Address the page's rule resolves to for that connection
     * @return ?AgentDestination Agent running on this node, or null when the re-decision has no addressee here
     * @throws EnvException When the placement lookup reads cluster configuration and it is invalid
     */
    public function pageAgentForRemoteConnection(string $acceptKey, string $page, ?PageAgentAddress $address): ?AgentDestination
    {
        // The fallback agent and a person not known yet are both named without an instance.
        if ($address === null || ($address->agentIndex === null && $address->agentNode === null)
            || Hilos::$cluster?->clientLocation()?->nodeFor($acceptKey) === null) {
            return null;
        }

        $agent = $this->pageServingAgent(
            new PageSubscription($page, [], $address->agentType, $address->agentIndex, $address->agentNode),
        );
        $destination = $agent === null ? null : $this->placeAgentDestination($agent);

        return $destination instanceof AgentDestination ? $destination : null;
    }

    /**
     * Reports whether the project registered a page class that serves this key.
     *
     * Dashboard and child cards ask the same question as subscription routing. The
     * fallback agent is deliberately excluded: it receives an unregistered key only
     * to refuse it, not to serve a page the project did not register.
     *
     * @param string $page Page key from the catalog or subscription
     * @return bool Whether the project serves the page
     */
    public function servesPage(string $page): bool
    {
        return isset($this->hilosClass()::getPageRoutes()[$page]);
    }

    /**
     * Reports whether a registered page key is a profile section served by the agent of the person behind the connection.
     *
     * The socket master binds the second-factor group of such a page to its opening; a profile section left
     * at a shared agent keeps the join its worker issues on subscribe.
     *
     * @param string $page Page key from a subscription answer, refusal or move
     * @return bool Whether the registered page is a profile section addressed to its person
     */
    public function isPersonProfilePage(string $page): bool
    {
        $pageClass = $this->hilosClass()::PAGES[$page] ?? null;

        return is_string($pageClass) && is_subclass_of($pageClass, AbstractHilosProfileSectionPage::class) && $pageClass::servedByPerson();
    }

    /**
     * Get agent destinations for group subscription signals (subscribe/unsubscribe/update).
     *
     * Uses the active project topology to resolve per-group agent type.
     * Falls back to getDefaultGroupSubscriptionAgentType() for unregistered groups.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Single agent destination, or empty when no group route exists
     */
    private function getGroupSubscriptionDestinations(SignalDTO $signal): array
    {
        $signalType = $signal->signalType->getType();
        $data = $signal->data;

        $group = match ($signalType) {
            SignalTypeConstants::GROUP_SUBSCRIBE => $data instanceof WebSocketGroupSubscribeSignalDTO ? $data->group : null,
            SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION => $data instanceof WebSocketGroupUpdateSubscriptionSignalDTO ? $data->group : null,
            // Falling back to the name is safe: SignalDTO guarantees it is non-empty.
            SignalTypeConstants::GROUP_UNSUBSCRIBE => $data instanceof WebSocketGroupUnsubscribeSignalDTO
                ? $data->group
                : $signal->signalName->getName(),
            default => null,
        };

        if ($group === null) {
            return [];
        }

        $agentType = $this->getGroupSubscriptionAgentType($group);
        if ($agentType === null) {
            return [];
        }

        return [new AgentDestination($agentType)];
    }

    /**
     * Resolves group subscription owner from project topology.
     *
     * The name arrives as the client wrote it, so it is matched the way the worker matches it
     * ({@see GroupNameMatch::resolve()}): exactly, then by its head. A name with a param has to
     * reach its owner even when the param is wrong for that group - the refusal is a frame the
     * group layer sends, and a frame nobody routes is the silence this leaf exists to remove.
     *
     * @param string $group Group name from the subscription signal
     * @return ?string Agent type or null when no route exists
     */
    private function getGroupSubscriptionAgentType(string $group): ?string
    {
        $match = $this->resolveGroupName($group);
        $agentType = $match === null
            ? null
            : $this->hilosClass()::getGroupRoutes()[$match->groupClass::GROUP] ?? null;
        if (is_string($agentType) && $agentType !== '') {
            return $agentType;
        }

        $fallbackAgentType = $this->getDefaultGroupSubscriptionAgentType();

        return is_string($fallbackAgentType) && $fallbackAgentType !== ''
            ? $fallbackAgentType
            : null;
    }

    /**
     * Resolves a group name off the wire to the registered class that answers it.
     *
     * Public, and the ONLY way to ask this question, for the reason
     * {@see self::getPageSubscriptionAgentType()} is public: the project facade is named in one
     * place - {@see self::hilosClass()}, which every project router overrides - and a second
     * reader of the registry is a second thing to keep in step. Reading it through the base
     * facade instead looks identical and answers nothing, because late static binding resolves
     * `static::GROUPS` to {@see Hilos} itself, whose registry is empty by construction.
     *
     * @param string $group Group name as the client wrote it
     * @return ?GroupNameMatch Registered class and the param the name carried, or null when none answers it
     */
    public function resolveGroupName(string $group): ?GroupNameMatch
    {
        return GroupNameMatch::resolve($group, $this->hilosClass()::getGroupClasses());
    }

    /**
     * Get agent destinations for page-owned non-action signals.
     *
     * Uses page SIGNALS declarations and page SUBSCRIPTION_AGENT_TYPE owners
     * through the active project topology.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentDestination> Single agent destination, or empty when no page-owned signal route exists
     */
    private function getPageSignalDestinations(SignalDTO $signal): array
    {
        $agentType = $this->getPageSignalAgentType($signal);
        if ($agentType === null) {
            return [];
        }

        return [new AgentDestination($agentType)];
    }

    /**
     * Resolve page-owned signal owner from project topology.
     *
     * @param SignalDTO $signal Signal DTO
     * @return ?string Agent type or null when no page-owned route exists
     */
    private function getPageSignalAgentType(SignalDTO $signal): ?string
    {
        if (!$this->acceptsSource($signal)) {
            return null;
        }

        $signalType = $signal->signalType->getType();
        $hilosClass = $this->hilosClass();
        $route = $hilosClass::getPageSignalAgentRoutes()[$signalType] ?? null;
        if (is_string($route) && $route !== '') {
            return $route;
        }

        if (!is_array($route)) {
            return null;
        }

        $agentType = $route[$signal->signalName->getName()] ?? null;

        return is_string($agentType) && $agentType !== ''
            ? $agentType
            : null;
    }

    /**
     * Tells whether this signal type is routed from the source the signal carries.
     *
     * Both agent-signal branches ask this one table — the page-owned one
     * ({@see getPageSignalAgentType()}) and the agent-owned one
     * ({@see getAgentDestinations()}) — so the two cannot drift apart into a rule that
     * accepts a signal down one path and silently drops it down the other.
     *
     * @param SignalDTO $signal Signal DTO
     * @return bool True when the type is source-constrained and this source is one of its own
     */
    private function acceptsSource(SignalDTO $signal): bool
    {
        $allowedSources = self::ALLOWED_SIGNAL_SOURCES[$signal->signalType->getType()] ?? null;

        return $allowedSources !== null
            && in_array($signal->signalSource->getSource(), $allowedSources, true);
    }

    /**
     * Get WebSocket destinations for signal
     *
     * Returns array of WebSocket client destinations based on signal type and subscriptions.
     * For ws_user: returns single client with targetAcceptKey
     * For ws_session: returns a single session fan-out marker carrying targetSessionTokenHash
     * For ws_all: returns all page-subscribed clients, excluding excludeAcceptKey
     * For ws_all_connected: returns a single all-clients broadcast marker, excluding excludeAcceptKey
     * and every connection of excludeSessionTokenHash
     * For ws_group: returns clients subscribed to targetGroup, excluding excludeAcceptKey
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<Destination> WebSocket client destinations, or a single all-clients broadcast marker
     */
    private function getWebSocketDestinations(SignalDTO $signal): array
    {
        $signalType = $signal->signalType->getType();
        $signalData = $signal->data;

        // Extract targeting info from WebSocketSignalData
        $targetAcceptKey = null;
        $targetSessionTokenHash = null;
        $targetGroup = null;
        $excludeAcceptKey = null;
        $excludeSessionTokenHash = null;

        if ($signalData instanceof WebSocketSignalData) {
            $targetAcceptKey = $signalData->targetAcceptKey;
            $targetSessionTokenHash = $signalData->targetSessionTokenHash;
            $targetGroup = $signalData->targetGroup;
            $excludeAcceptKey = $signalData->excludeAcceptKey;
            $excludeSessionTokenHash = $signalData->excludeSessionTokenHash;
        }

        $destinations = [];

        switch ($signalType) {
            case SignalTypeConstants::WS_USER:
                // Return single client destination
                if ($targetAcceptKey !== null) {
                    $destinations[] = new WebSocketDestination($targetAcceptKey);
                }
                break;

            case SignalTypeConstants::WS_ALL:
                // Return all subscribed clients, excluding excludeAcceptKey
                foreach ($this->subscriptions->pageAcceptKeys() as $acceptKey) {
                    if ($excludeAcceptKey !== null && $acceptKey === $excludeAcceptKey) {
                        continue;
                    }
                    $destinations[] = new WebSocketDestination($acceptKey);
                }
                break;

            case SignalTypeConstants::WS_SESSION:
                // Single fan-out marker; the daemon picks its own clients by session token hash
                if ($targetSessionTokenHash !== null) {
                    $destinations[] = new SessionClientsDestination($targetSessionTokenHash);
                }
                break;

            case SignalTypeConstants::WS_ALL_CONNECTED:
                // Single broadcast marker; daemon fans out to all connected clients
                $destinations[] = new AllClientsDestination($excludeAcceptKey, $excludeSessionTokenHash);
                break;

            case SignalTypeConstants::WS_GROUP:
                // Return clients subscribed to targetGroup, excluding excludeAcceptKey
                if ($targetGroup !== null) {
                    foreach ($this->subscriptions->groupSubscriptionCandidates($targetGroup) as $acceptKey => $membership) {
                        if ($membership === null || $acceptKey === $excludeAcceptKey) {
                            continue;
                        }
                        $destinations[] = $membership->target === null
                            ? new WebSocketDestination($acceptKey) : new WebSocketDestination($acceptKey, $membership, $targetGroup);
                    }
                }
                break;
        }

        return $destinations;
    }

    /**
     * Get agent destinations for agent-to-agent signal.
     *
     * Uses page-owned signal topology first, then agent AGENT_SIGNALS ownership
     * through the active project topology. Three framework signals between the two are
     * declared by no agent, because what they carry names the recipient: the moderation
     * verdict by its kind ({@see getModerationVerdictDestinations()}), the custom trigger
     * rows by their collection ({@see getCustomTriggerRowsDestinations()}) and the MCP
     * operation by its name ({@see getMcpOperationDestinations()}).
     *
     * For indexed multi-instance agents, reads the index field declared in
     * AGENT_SIGNALS config via getAgentSignalIndexFields() and extracts the
     * value from the inner payload's toArray(). Positive int and non-empty
     * string values are both accepted as agent index. Absent or invalid values
     * produce no destination and a warning is logged.
     *
     * A node-local agent can also be addressed on a NAMED node: a signal declaring
     * AgentSignalConfigKey::NODE_FIELD carries the id of the node hosting the
     * addressee, and a non-empty id naming another node becomes a
     * {@see RemoteAgentDestination} — the one case where the placement lookup is not
     * asked, because the sender already knows the answer and the lookup does not
     * (it reports every node-scoped agent as running here). An empty id is the
     * local node and not an error, which is where the key parts ways with
     * INDEX_FIELD: off a cluster the single node publishes itself under an empty
     * id, so a reader written against it must not grow a branch for standalone.
     *
     * @param SignalDTO $signal Signal DTO
     * @return list<AgentAddressedDestination> Single agent destination — local, or on the node the
     *     payload names — or empty when unrouted
     * @throws EnvException When reading the local node id reads cluster configuration and it is invalid
     * @throws ClusterConfigurationException When cluster mode is on but the local node config is missing or invalid
     * @throws InvalidArgumentException When a moderation verdict is routed and the project's kind directory is malformed
     */
    private function getAgentDestinations(SignalDTO $signal): array
    {
        if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
            return [];
        }

        $pageSignalDestinations = $this->getPageSignalDestinations($signal);
        if ($pageSignalDestinations !== []) {
            return $pageSignalDestinations;
        }

        if (!$this->acceptsSource($signal)) {
            return [];
        }

        $signalName = $signal->signalName->getName();
        if ($signalName === HilosSignalConstants::HILOS_MODERATION_VERDICT) {
            return $this->getModerationVerdictDestinations($signal);
        }
        if ($signalName === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS) {
            return $this->getCustomTriggerRowsDestinations($signal);
        }
        if ($signalName === HilosSignalConstants::HILOS_MCP_OPERATION) {
            return $this->getMcpOperationDestinations($signal);
        }

        $hilosClass = $this->hilosClass();
        $agentType = $hilosClass::getAgentSignalRoutes()[$signalName] ?? null;
        if (!is_string($agentType) || $agentType === '') {
            return [];
        }

        $payloadFields = $signal->data instanceof AgentSignalData ? $signal->data->data?->toArray() : null;

        $agentIndex = null;
        $indexField = $hilosClass::getAgentSignalIndexFields()[$signalName] ?? null;
        if (is_string($indexField) && $indexField !== '') {
            $value = $payloadFields[$indexField] ?? null;
            if (is_int($value) && $value > 0) {
                $agentIndex = (string) $value;
            } elseif (is_string($value) && $value !== '') {
                $agentIndex = $value;
            } else {
                Logger::error("Indexed agent signal {$signalName} payload missing or invalid field '{$indexField}'");
                return [];
            }
        }

        $address = new AgentDestination($agentType, $agentIndex);
        $send = $signal->localSend;
        if ($send !== null) {
            $send->placing = $address;
        }
        $nodeField = $hilosClass::getAgentSignalNodeFields()[$signalName] ?? null;
        $nodeId = is_string($nodeField) && $nodeField !== '' ? $payloadFields[$nodeField] ?? null : null;
        // A missing or empty node id addresses the agent here, including on a standalone node.
        $local = !is_string($nodeId) || $nodeId === '' || $this->isLocalNode($nodeId);
        if ($send !== null) {
            $send->placing = null;
        }
        return $local ? [$address] : [new RemoteAgentDestination($nodeId, $agentType, $agentIndex)];
    }

    /**
     * Resolves the agent a moderation verdict goes to from the kind it carries (HIL-1625).
     *
     * No agent declares the verdict in AGENT_SIGNALS, because no one agent receives it: each kind
     * names the agent its verdicts go to ({@see ModerationKind::$verdictTo}), and two kinds may name
     * two agents. The payload is read as the verdict DTO, the way the receiving worker reads it, and
     * the kind is looked up among the kinds the project publishes, which come from constants alone:
     * nothing here touches the database, the runtime or a file, as routing in the master must not.
     * The recipient is a plain agent destination, placed by the same post-pass as a declared one.
     *
     * A payload that is not a verdict and a kind the project does not publish are not routed, and
     * the log says which: the master's own line for an empty list only says no route was found.
     *
     * @param SignalDTO $signal Moderation verdict from an accepted source
     * @return list<AgentDestination> The kind's verdict recipient, or empty when the verdict cannot be routed
     * @throws InvalidArgumentException When the project's moderation kind directory is malformed
     */
    private function getModerationVerdictDestinations(SignalDTO $signal): array
    {
        $signalName = $signal->signalName->getName();
        if (!$signal->data instanceof AgentSignalData) {
            Logger::error("Agent signal {$signalName} carries " . get_debug_type($signal->data) . ' instead of agent signal data');
            return [];
        }

        $payload = $signal->data->data;
        try {
            $verdict = $payload instanceof ModerationVerdictSignalData
                ? $payload
                : ModerationVerdictSignalData::fromArray($payload->toArray());
        } catch (InvalidFormatException $e) {
            Logger::error("Agent signal {$signalName} carries no moderation verdict: {$e->getMessage()}");
            return [];
        }

        $kind = $this->hilosClass()::moderationKinds()[$verdict->kind] ?? null;
        if ($kind === null) {
            Logger::error("Moderation verdict names the kind {$verdict->kind}, which this project does not publish");
            return [];
        }

        return [new AgentDestination($kind->verdictTo)];
    }

    /**
     * Routes by the registered whole-table claim using topology alone.
     *
     * @param SignalDTO $signal Custom trigger rows from an accepted source
     * @return list<AgentDestination> The collection's owner, or empty when unresolved
     */
    private function getCustomTriggerRowsDestinations(SignalDTO $signal): array
    {
        if (!$signal->data instanceof AgentSignalData) {
            Logger::error('Custom trigger rows signal carries no agent signal data');
            return [];
        }

        $payload = $signal->data->data;
        try {
            $rows = $payload instanceof CustomTriggerRowsSignalData ? $payload : CustomTriggerRowsSignalData::fromArray($payload->toArray());
        } catch (InvalidFormatException $e) {
            Logger::error("Custom trigger rows signal carries an invalid payload: {$e->getMessage()}");
            return [];
        }

        $owner = WholeCollectionOwner::typeOf($rows->collectionKey);
        if ($owner === null) {
            Logger::error("Custom trigger rows for {$rows->collectionKey}: no single whole owner, nothing delivered");
            return [];
        }

        return [new AgentDestination($owner)];
    }

    /**
     * Resolves the one agent that executes an MCP operation from the project's declarations (HIL-2728).
     *
     * Only the mounted Site MCP server hands operations out, and only those of the site address: a
     * service operation is offered at both addresses and is never handed to an executor. The arguments
     * are not looked at, so they can pick neither an owner nor a node. The route reads constants alone,
     * and the recipient is placed by the same post-pass as a declared one.
     *
     * @param SignalDTO $signal MCP operation from an accepted source
     * @return list<AgentDestination> The operation's executor, or empty when the operation cannot be routed
     */
    private function getMcpOperationDestinations(SignalDTO $signal): array
    {
        $hilosClass = $this->hilosClass();
        $sender = SignalSource::describe($signal->signalSource);
        if ($sender !== SignalSource::describe(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP))
            || !array_key_exists(HilosAgentType::HILOS_SITE_MCP, $hilosClass::AGENTS)) {
            Logger::error("MCP operation signal from {$sender}: only the mounted Site MCP server sends it");
            return [];
        }
        if (!$signal->data instanceof AgentSignalData) {
            Logger::error('MCP operation signal carries no agent signal data');
            return [];
        }

        $payload = $signal->data->data;
        try {
            $call = $payload instanceof McpOperationRequestSignalData
                ? $payload
                : McpOperationRequestSignalData::fromArray($payload->toArray());
            $operation = ($this->mcpOperationCatalogs[$hilosClass] ??= Hilos::mcpOperationsOf($hilosClass))->find($call->operation);
        } catch (InvalidFormatException $e) {
            Logger::error("MCP operation signal carries an invalid payload: {$e->getMessage()}");
            return [];
        } catch (McpDeclarationException $e) {
            Logger::error("MCP operation signal is not routed, the declarations are invalid: {$e->getMessage()}");
            return [];
        }

        if ($operation?->address !== McpAddress::SITE) {
            Logger::error('MCP operation signal names no operation of the site address');
            return [];
        }

        return [new AgentDestination($operation->agentType)];
    }

    /**
     * Tells whether a node id names the node this router runs on.
     *
     * The standalone id is local too; unknown named ids still remain remote.
     *
     * @param string $nodeId Non-empty node id read from a signal payload
     * @return bool True when the id is this node's own
     * @throws EnvException When the cluster-enabled flag or the node config cannot be read
     * @throws ClusterConfigurationException When cluster mode is on but the local node config is missing or invalid
     */
    private function isLocalNode(string $nodeId): bool
    {
        $cluster = Hilos::$cluster;

        return ($cluster?->localNodeId() ?? HilosClusterNode::STANDALONE_NODE_ID) === $nodeId;
    }

    /**
     * Creates agent-owned signal inner payload DTO from project topology.
     *
     * The moderation verdict, the custom trigger rows and the MCP operation, which no agent declares,
     * are parsed into the framework's own DTOs: whichever agent they are routed to receives them typed.
     *
     * @param string $signalName Signal name
     * @param AgentSignalData $signalData Wrapped agent signal payload
     * @return AgentSignalData Validated or passthrough wrapper
     * @throws BrokenSignalPayloadDtoException When topology declares a class that cannot be hydrated at all
     * @throws InvalidAgentSignalPayloadException When the payload does not match its topology or framework DTO
     */
    public function createAgentSignalPayloadDTO(string $signalName, AgentSignalData $signalData): AgentSignalData
    {
        // Registry values are class-strings; anything else means the signal declares no DTO.
        $dtoClass = match ($signalName) {
            HilosSignalConstants::HILOS_MODERATION_VERDICT => ModerationVerdictSignalData::class,
            HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS => CustomTriggerRowsSignalData::class,
            HilosSignalConstants::HILOS_MCP_OPERATION => McpOperationRequestSignalData::class,
            default => $this->hilosClass()::getAgentSignalDtoRoutes()[$signalName] ?? null,
        };
        if (!is_string($dtoClass)) {
            return $signalData;
        }

        $payload = $signalData->data;
        if ($payload instanceof $dtoClass) {
            return $signalData;
        }

        try {
            $parsed = SignalPayloadHydrator::hydrate($payload->toArray(), $dtoClass, $signalName);
        } catch (BrokenSignalPayloadDtoException $e) {
            // A broken registry entry is not a payload problem; it must not be reported as one.
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidAgentSignalPayloadException($signalName, $dtoClass, $payload, $e);
        }

        return new AgentSignalData($parsed, $signalData->receiptId, commandAttemptId: $signalData->commandAttemptId);
    }

    /**
     * Creates the topology-hydrated command request from project topology.
     *
     * When the command declares an inner payload DTO through getCommandDtoRoutes(),
     * hydrates it from the raw payload and returns a new CommandRequestDTO carrying
     * the parsed DTO in its transient parsedPayload slot. When no DTO is declared,
     * returns the request unchanged.
     *
     * @param string $command Command name
     * @param CommandRequestDTO $data Incoming command request
     * @return CommandRequestDTO Hydrated or passthrough command request
     * @throws BrokenSignalPayloadDtoException When topology declares a class that cannot be hydrated at all
     * @throws InvalidCommandPayloadException When topology declares a DTO and the payload does not match
     */
    public function createCommandPayloadDTO(string $command, CommandRequestDTO $data): CommandRequestDTO
    {
        // Registry values are class-strings; anything else means the command declares no DTO.
        $dtoClass = $this->hilosClass()::getCommandDtoRoutes()[$command] ?? null;
        if (!is_string($dtoClass)) {
            return $data;
        }

        try {
            $parsed = SignalPayloadHydrator::hydrate($data->payload, $dtoClass, $command);
        } catch (BrokenSignalPayloadDtoException $e) {
            // A broken registry entry is not a payload problem; it must not be reported as one.
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidCommandPayloadException($command, $dtoClass, $data->payload, $e);
        }

        return new CommandRequestDTO($data->correlationId, $data->command, $data->payload, $data->originNodeId, $parsed, $data->commandAttemptId);
    }

    /**
     * Resolves receipt address field values from the command payload according to topology.
     *
     * @param string $command Command name
     * @param CommandRequestDTO $data Incoming command request
     * @return list<string> Resolved non-empty string and integer field values
     */
    public function commandReceiptAddress(string $command, CommandRequestDTO $data): array
    {
        $fields = $this->hilosClass()::getCommandAddressRoutes()[$command] ?? null;
        if (!is_array($fields) || $fields === []) {
            return [];
        }

        $address = [];
        foreach ($fields as $field) {
            $value = $data->payload[$field] ?? null;
            if (is_int($value)) {
                $address[] = (string) $value;
            } elseif (is_string($value) && $value !== '') {
                $address[] = $value;
            }
        }

        return $address;
    }

    /**
     * Creates the typed payload DTO for a client action owned by the given agent.
     *
     * Returns null when the action is not owned by that agent through AGENT_ACTIONS,
     * so the worker keeps a page-owned action on the page-router dispatch path.
     *
     * @param string $action Action name from the WebSocket frame
     * @param array<string, mixed> $data Raw action payload
     * @param string $agentType Agent type the action was routed to
     * @return ?ActionPayloadDTO Parsed payload, or null when the action is not agent-owned by this agent
     */
    public function createAgentActionPayloadDTO(string $action, array $data, string $agentType): ?ActionPayloadDTO
    {
        if (($this->hilosClass()::getAgentActionRoutes()[$action] ?? null) !== $agentType) {
            return null;
        }

        $dtoClass = $this->hilosClass()::getAgentActionDtoRoutes()[$action] ?? null;
        if (!is_string($dtoClass) || !is_subclass_of($dtoClass, ActionPayloadDTO::class)) {
            return null;
        }

        return $dtoClass::fromArray($data);
    }

    /**
     * Returns the payload keys the action's DTO declares secret, for analytics to write masked.
     *
     * The DTO is found the way the action is routed: an agent's AGENT_ACTIONS first, then a
     * page's ACTIONS. The answer is kept per name for the life of the process, null included.
     *
     * @param string $action Action name from the frame
     * @return ?list<string> Declared secret keys, [] when there are none; null when the topology knows no such action
     */
    public function actionSecretFields(string $action): ?array
    {
        if (array_key_exists($action, $this->actionSecretFields)) {
            return $this->actionSecretFields[$action];
        }

        $dtoClass = $this->hilosClass()::getAgentActionDtoRoutes()[$action]
            ?? $this->hilosClass()::getActionDtoRoutes()[$action]
            ?? null;
        $constant = "{$dtoClass}::" . ActionPayloadDTO::META_SECRET_FIELDS;
        $fields = is_string($dtoClass) && defined($constant) ? constant($constant) : null;
        $this->actionSecretFields[$action] = is_array($fields) ? $fields : null;

        return $this->actionSecretFields[$action];
    }

    /**
     * @param string $page Page whose effective owner is needed before a bind
     * @return ?string Topology owner or fallback, absent for an unresolved instance route
     */
    private function unboundPageServingAgentType(string $page): ?string
    {
        return $this->pageAgentIndexRoute($page) === null ? $this->getPageSubscriptionAgentType($page) : null;
    }

    /** @param string $acceptKey Page whose merged parameters now select its requested node */
    private function indexNodePage(string $acceptKey): void
    {
        $subscription = $this->subscriptions->pageSubscription($acceptKey);
        if ($subscription === null) {
            return;
        }
        $route = $this->pageAgentIndexRoute($subscription->page);
        $value = $route?->source === PageAgentIndexSource::NODE_PARAM && $route->param !== null
            ? ($subscription->params[$route->param] ?? null) : null;
        $nodeId = match (true) {
            is_string($value) && $value !== '' => $value,
            is_int($value) && $value > 0 => (string) $value,
            default => null,
        };
        $this->subscriptions->indexNodePage($acceptKey, $nodeId);
    }
}
