<?php

declare(strict_types=1);

namespace Hilos\Core\Agent;

use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\Impersonation\DTO\ImpersonationPolicySignalData;
use Hilos\Auth\Method\EnabledAuthMethods;
use Hilos\Auth\Method\PasskeyAddressPolicy;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Auth\Verification\CodeDeliveryAvailability;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Closure;
use Hilos\Constants\TimeConstants;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Core\Action\ActionHostInterface;
use Hilos\Core\Action\ActionReply;
use Hilos\Core\Action\LookOnlyActions;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronScheduleTestOperation;
use Hilos\Core\Daemon\Cron\Exception\CronException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Daemon\DeferredGroupSocketReplies;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Page\Exception\ActionAccountFrozenException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\TruthSource\Exception\ClaimedRowKeysMissingException;
use Hilos\Core\TruthSource\Exception\ClaimedSetKeyMissingException;
use Hilos\Core\TruthSource\DbWriterPartition;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceOwner;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Database\Context\DbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\DTO\DbReHydrateOutcome;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\DataExport\DataExportGroup;
use Hilos\DaemonSection\DaemonCronRuleReport;
use Hilos\DaemonSection\DTO\DaemonAgentCronSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Files\HilosFiles;
use Hilos\Files\Upload\ProfilePhotoUploadTarget;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LanguageChoice;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\DTO\TabLanguageAddresses;
use Hilos\I18n\DTO\TabLanguageDecision;
use Hilos\I18n\LanguageAddresses;
use Hilos\I18n\TabLanguageChoice;
use Hilos\I18n\TabLanguageLadder;
use Hilos\WiringRefusal;
use LogicException as NativeLogicException;
use Random\RandomException;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use WeakMap;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\View\Actions\Collection\HilosSessionConnectionsActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Theme\DTO\ThemeSettingsSignalData;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Throwable;

/**
 * AbstractAgent - Abstract base class for agents running in worker processes.
 *
 * Provides base implementation for agents. Child classes should define:
 * - AGENT_TYPE constant - agent type identifier
 * - $agentIndex property - for multi-instance agents (set by the indexed constructor)
 * - onTick() - agent work logic run on each worker loop iteration
 * - Signal handling methods (can override onSignal* methods for specific signal types).
 */
abstract class AbstractAgent implements AgentInterface, PageAgentInterface, ActionHostInterface, TruthSourceOwner
{
    /** @var string Agent type identifier. Override in child classes. */
    public const string AGENT_TYPE = '';

    /** @var list<string> Agent signal names owned directly by this agent. */
    public const array AGENT_SIGNALS = [];

    /**
     * @var list<string> RT collection keys this agent reads. Declared on the class and not
     *     registered from onStart(), because the worker has to raise the interest and wait for
     *     the state to arrive BEFORE the instance exists - an agent asked to start without its
     *     data would have to know how to run without it. What the agent WRITES is declared the
     *     same way ({@see TruthSourceOwner::OWNS_RT}), and for the same reason: both are facts
     *     about the class, and what separates them is the right they carry, not how they are
     *     written down.
     *
     *     A collection this agent claims does not belong here: a claim is its own reader interest -
     *     one that may not add is waited for beside this list at the start - and two lists for one
     *     fact would have to be kept in step. What belongs here is what the agent reads out of
     *     somebody else's collection.
     */
    public const array READS_RT = [];

    /**
     * @var list<string> DB collection keys this agent reads. Declared on the class for the reason
     *     {@see self::READS_RT} is, and waited for the same way: the worker raises the interest
     *     and waits for the master's word before the instance exists, so an agent never runs
     *     against a copy nobody is addressing.
     *
     *     A collection this agent claims does not belong here either - a claim is its own reader
     *     interest ({@see TruthSourceOwner::OWNS_DB}). What belongs here is what the agent
     *     reads out of somebody else's collection.
     *
     *     A subclass declaring this REPLACES what its parent declared, so one that has a parent
     *     with a list of its own carries it: `[...parent::READS_DB, …]`. The trap is silent -
     *     nothing complains, and the reads the parent needed are refused at the moment they
     *     happen, in whatever action reached for them.
     */
    public const array READS_DB = [];

    /**
     * @var array<string, list<TruthSourceOperation>> DB collections this agent owns NOT WHOLE but
     *     by rows, each mapped to the operations it may perform on them. The same form
     *     {@see TruthSourceOwner::OWNS_DB} has, {@see TruthSourceOperation::BY_KIND} included, and
     *     another width of the same half: a collection stands in exactly one of the three maps -
     *     whole, by rows, by a set ({@see self::OWNS_DB_SET}) - and one named by two of them
     *     refuses the agent's start ({@see OwnershipDeclaration::claimDbRows()}).
     *
     *     WHICH collection is declared here; WHICH ROWS of it are not, and this map knows nothing
     *     about them: they are named by {@see self::ownedDbRowKeys()} on the live instance, asked
     *     once when the agent starts. That is the whole reason the width is split in two - a row
     *     key that only the instance knows cannot be written on a class.
     *
     *     A collection named here does not belong in {@see self::READS_DB}, exactly as one named
     *     in the whole-collection map does not: the claim is the reader interest already.
     */
    public const array OWNS_DB_ROWS = [];

    /**
     * @var array<string, list<TruthSourceOperation>> DB collections this agent owns neither whole
     *     nor row by row but as ONE SET of rows, each mapped to the operations it may perform on
     *     them. The same form {@see TruthSourceOwner::OWNS_DB} has,
     *     {@see TruthSourceOperation::BY_KIND} included, and the third width of the same half: a
     *     collection stands in exactly one of the three maps, and one named by two of them refuses
     *     the agent's start ({@see OwnershipDeclaration::claimDbSet()}).
     *
     *     WHICH collection is declared here; WHICH SET of it is named by
     *     {@see self::ownedDbSetKey()} on the live instance, asked once when the agent starts. The
     *     cut is not the agent's to choose: the set tree of the collection's Entity decides which
     *     rows a set holds - its `_setVia` column, climbed up the `_foreign` of each floor, or the
     *     row's `_setShortPath` - and the key at the top only says which set.
     *
     *     A claim here without the right to add is borrowed - the rows of the set are brought into
     *     being by somebody else - and the start waits for its state beside the reads.
     *
     *     A collection named here does not belong in {@see self::READS_DB}: the claim is the
     *     reader interest already.
     */
    public const array OWNS_DB_SET = [];

    /** Fixed row proof required in addition to the ordinary DB operation and width grant. */
    public const ?DbWriterPartition DB_WRITER_PARTITION = null;

    /**
     * @var array<string, list<TruthSourceOperation>> Runtime collections this agent owns NOT WHOLE
     *     but by rows, each mapped to the operations it may perform on them. The runtime twin of
     *     {@see self::OWNS_DB_ROWS}, and the narrow width of {@see TruthSourceOwner::OWNS_RT}: a
     *     collection stands in exactly one of the three maps of the half - whole, by rows, by a
     *     set ({@see self::OWNS_RT_SET}) - and one named by two of them refuses the agent's start
     *     ({@see OwnershipDeclaration::claimRtRows()}).
     *
     *     WHICH collection is declared here; WHICH ROWS of it are named by
     *     {@see self::ownedRtRowKeys()} on the live instance, asked once when the agent starts.
     *
     *     This is how one collection converges across a mesh: every node runs agents of the same
     *     type, each owning the rows of its own instance, and no node ever claims another's row.
     *
     *     A collection named here does not belong in {@see self::READS_RT}: the claim is the
     *     reader interest already.
     */
    public const array OWNS_RT_ROWS = [];

    /**
     * @var array<string, list<TruthSourceOperation>> Runtime collections this agent owns neither
     *     whole nor row by row but as ONE SET of rows, each mapped to the operations it may perform
     *     on them. The runtime twin of {@see self::OWNS_DB_SET}, in the form
     *     {@see TruthSourceOwner::OWNS_RT} has, {@see TruthSourceOperation::BY_KIND} included, and
     *     the third width of the runtime half: a collection stands in exactly one of the three
     *     maps, and one named by two of them refuses the agent's start
     *     ({@see OwnershipDeclaration::claimRtSet()}).
     *
     *     WHICH collection is declared here; WHICH SET of it is named by
     *     {@see self::ownedRtSetKey()} on the live instance, asked once when the agent starts. The
     *     cut is not the agent's to choose: the row class of the collection names the field that
     *     cuts it in {@see RtState::SET_VIA}, and there is no tree - the row carries its owner's
     *     key itself.
     *
     *     A claim here without the right to add is borrowed - the rows of the set are brought into
     *     being by somebody else - and the start waits for its state beside the reads.
     *
     *     A collection named here does not belong in {@see self::READS_RT}: the claim is the
     *     reader interest already.
     */
    public const array OWNS_RT_SET = [];

    /** @var list<string> CLI command names owned directly by this agent. */
    public const array AGENT_COMMANDS = [];

    /**
     * @var array<string, list<string>|array<string, list<string>>> HTTP addresses this agent answers.
     *     GET lists exact paths. POST maps each exact path to a list of selected header names,
     *     with an empty list for body-only delivery. The daemon mounts each address on its HTTP
     *     server. A request to it is parked in the master and reaches {@see self::onSignalHttpRequest()},
     *     which answers it through {@see self::replyToHttpRequest()}
     *     (docs/agents/architecture/agent-http-routes.md). The HTTP twin of
     *     {@see self::AGENT_COMMANDS}: one method and path, one agent.
     */
    public const array AGENT_HTTP_ROUTES = [];

    /**
     * @var array<string, list<string>> Subset of this agent's own AGENT_HTTP_ROUTES that serve as
     *     mounted MCP endpoints, keyed by HTTP method with a list of exact paths. Validated at
     *     startup against the agent's own declared HTTP routes.
     */
    public const array MCP_HTTP_ROUTES = [];

    /**
     * @var array<string, class-string<ActionPayloadDTO>> Client-action payload DTOs owned directly by this
     *     agent, keyed by action name. The page-independent counterpart to Page::ACTIONS: an action listed
     *     here is routed straight to {@see self::onAgentAction()} from any subscribed page (or none).
     */
    public const array AGENT_ACTIONS = [];

    /**
     * @var list<string> Action names of this agent that require an authenticated session.
     *     Read by the action dispatcher exactly as a page's AUTH_ACTIONS is: a listed action
     *     invoked from an anonymous session is denied 401 before the handler runs.
     */
    public const array AUTH_ACTIONS = [];

    /**
     * @var list<string> Action names of this agent a frozen person may still run (HIL-945). Read by the
     *     action dispatcher exactly as a page's FROZEN_EXIT_ACTIONS is: a freeze refuses every action
     *     not open through {@see LookOnlyActions} with {@see ActionAccountFrozenException}, except
     *     these exits outside a takeover. An exit is declared by the agent that owns the action.
     */
    public const array FROZEN_EXIT_ACTIONS = [];

    /**
     * @var list<string> Action names of this agent that only read: they write nothing - no database,
     *     no RT, no file - and send nothing to anyone. The dispatcher reads this list exactly as a
     *     page's READING_ACTIONS, opening all three look-only states through {@see LookOnlyActions}.
     *     When in doubt, the action writes. The start refuses a name the agent does not own through
     *     AGENT_ACTIONS.
     */
    public const array READING_ACTIONS = [];

    /**
     * @var list<string> Action names of this agent the anti-abuse layer rate-limits (HIL-420).
     *     Read by the action dispatcher exactly as a page's THROTTLED_ACTIONS is; the agent
     *     must also declare its THROTTLE_VERDICT_SIGNAL in AGENT_SIGNALS with
     *     {@see ThrottleVerdictSignalData}, because the verdict is addressed back to whoever
     *     parked the action. An indexed agent declares it with
     *     AgentSignalConfigKey::INDEX_FIELD => 'agentIndex' as well, since the verdict names
     *     the parking instance in that payload field. Both are refused at startup by
     *     {@see TopologyValidator} rather than left to go silently unanswered.
     */
    public const array THROTTLED_ACTIONS = [];

    /** Each parking agent owns a distinct verdict signal carrying ThrottleVerdictSignalData. */
    public const string THROTTLE_VERDICT_SIGNAL = HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT;

    /**
     * An account-operation participant owns its distinct signal in AGENT_SIGNALS with
     * {@see AccountOperationAskSignalData}; an indexed owner also declares
     * AgentSignalConfigKey::INDEX_FIELD => 'ownerIndex'. Empty means this agent is not a participant.
     */
    public const string ACCOUNT_OPERATION_SIGNAL = '';

    /** Worker fallback for agents without an explicit longer idle allowance, in seconds. */
    public const float DEFAULT_IDLE_SLEEP_SECONDS = 0.1;

    /** Override beside onTick() to permit longer waits; validated before registration. */
    protected const MAX_IDLE_SLEEP_SECONDS = self::DEFAULT_IDLE_SLEEP_SECONDS;

    private const float MAX_ALLOWED_IDLE_SLEEP_SECONDS = 600.0;

    private const float CRON_REPORT_REANNOUNCE_SECONDS = 60.0;

    private const int FREEZE_ATTEMPT_ID_BYTES = 16;

    /** @var ?string Agent index for multi-instance agents (null for singletons) */
    protected ?string $agentIndex = null;

    /** Exact generation of the synchronous ready hook, including a standalone ready with no generation. */
    private ?ProtectedModeRequestOutcome $protectedModeReady = null;

    /** First send number this registered instance can receive, cleared when its stop hook ends. */
    private ?int $firstSendId = null;

    /** Synchronous command currently executing on this instance. */
    protected private(set) ?CommandRequestDTO $activeCommand = null;

    /** @var array<int, true> Confirmed sends awaiting a terminal outcome for a success listener */
    private array $pendingSentSignals = [];

    /** @var bool Flag indicating agent should stop */
    private bool $shouldStop = false;

    /** @var ?Closure(string, float): void Worker-local writer installed before onStart */
    private ?Closure $declareLongOperation = null;
    private bool $longOperationOpen = false;

    /** Whether this instance resolves onTick() to a non-default implementation. */
    private ?bool $hasOwnTick = null;

    /** Whether this instance resolves shouldStop() to a non-default implementation. */
    private ?bool $hasOwnStopCheck = null;

    /** Whether this instance resolves cronRules() to a non-default implementation. */
    private ?bool $hasCronRulesHook = null;

    /**
     * The node that answers this agent's actions, built on first use.
     *
     * Lazily, because the node takes the agent itself and subclasses own their constructors.
     */
    private ?ActionReply $actionReply = null;

    /** @var ?list<DaemonCronRuleReport> Last non-empty cron report, or null before/after withdrawal */
    private ?array $reportedCronRows = null;

    /** @var list<AgentCronRuleSnapshot> Last valid observation in hook order, rebuilt after process restart */
    private array $observedCronRules = [];

    private float $cronReportedAt = 0.0;

    /** Next cron wake in epoch seconds; zero requests an initial tick, null means no rules. */
    private ?float $cronDeadline = 0.0;

    /** An unsearchable schedule keeps a short wake without repeating the calendar search. */
    private bool $cronDeadlineFallback = true;

    private ?float $cronDeadlineBasis = null;
    private ?EnvAccessor $cronDeadlineEnv = null;
    private ?string $cronDeadlineZone = null;

    /** @var ?WeakMap<ProtectedModeEnableSignalData|ProtectedModeDisableSignalData, ProtectedModeAgentRequest> */
    private ?WeakMap $queuedProtectedModeRequests = null;

    /**
     * Resolves DB read declarations before an instance or its start hook exists.
     *
     * Overrides may add metadata-derived keys without SQL, facade initialization or caching.
     * The default keeps READS_DB replacement semantics for subclasses.
     *
     * @return list<string> DB collection keys this agent reads
     * @throws InvalidMountedCollectionException When a metadata-derived declaration finds an invalid mounted Entity
     */
    public static function readDbCollections(): array
    {
        return static::READS_DB;
    }

    /**
     * @return string Agent type from AGENT_TYPE constant
     */
    public function getType(): string
    {
        return static::AGENT_TYPE;
    }

    /**
     * @return ?string Agent index or null for singleton agents
     */
    public function getIndex(): ?string
    {
        return $this->agentIndex;
    }

    /**
     * Get agent unique identifier (type + index).
     *
     * Default implementation: "type:index" or "type" if index is null.
     *
     * @return string Agent ID
     */
    public function getId(): string
    {
        $index = $this->getIndex();
        if ($index === null) {
            return $this->getType();
        }
        return $this->getType() . AgentConstants::ID_SEPARATOR . $index;
    }

    /**
     * @return SignalSourceInterface Agent signal source
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(
            source: SignalSource::AGENT,
            type: $this->getType(),
            index: $this->getIndex(),
        );
    }

    /**
     * Operations this agent's claims carry unless a claim was made with its own set.
     *
     * The one place a kind of agent says what it may do to the rows it owns, so that
     * changing the answer for a whole kind costs this one line and no walk of the call
     * sites. An ordinary agent owns its rows outright and may do anything with them.
     *
     * Static because {@see self::OWNS_DB} is answered off the class: the resolver expands
     * {@see TruthSourceOperation::BY_KIND} before any instance exists, and the topology validator
     * has no instance to take. Late static binding keeps a subclass's answer winning, which is
     * what the instance call it replaces already did.
     *
     * @return TruthSourceOperations Operations every claim of this agent gets
     */
    public static function defaultTruthSourceOperations(): TruthSourceOperations
    {
        return TruthSourceOperations::all();
    }

    /**
     * Rows of a narrowly declared database collection this instance owns.
     *
     * The half of a narrow claim a class cannot carry: {@see self::OWNS_DB_ROWS} says which
     * collection, this says which of its rows, and only the live instance knows them - a bot id,
     * a fleet index, the row of the entity the agent answers for.
     *
     * Asked once, between the instance being built and its {@see self::onStart()}, by
     * {@see OwnershipDeclaration::claimDbRows()}. Public because that resolver stands outside the
     * class; application code has no reason to call it, and an agent that overrides it is
     * answering the resolver, not offering an accessor.
     *
     * The base answer is the empty list, which is a REFUSAL and not a claim of nothing: a
     * collection declared narrowly whose seam names no row stops the agent's start
     * ({@see ClaimedRowKeysMissingException}), because a width of no rows is already the right to
     * create ({@see TruthSourceRegistry::registerCreate()}).
     *
     * @param string $collection Collection the resolver is asking about, as named in the map
     * @return list<string> Row keys this instance claims in that collection
     */
    public function ownedDbRowKeys(string $collection): array
    {
        return [];
    }

    /**
     * Set of a database collection declared by a set that this instance owns.
     *
     * The half of a set claim a class cannot carry: {@see self::OWNS_DB_SET} says which
     * collection, this says which set of it - the key at the top of the collection's set tree that
     * names the one instance the agent answers for, a person's id, an event's. For a table whose
     * set column points at no set it is that column's value.
     *
     * Asked once, between the instance being built and its {@see self::onStart()}, by
     * {@see OwnershipDeclaration::claimDbSet()}. Public for the reason {@see self::ownedDbRowKeys()}
     * is: the resolver stands outside the class.
     *
     * The base answer is the empty string, which is a REFUSAL and not a claim of nothing: a
     * collection declared by a set whose seam names no set key stops the agent's start
     * ({@see ClaimedSetKeyMissingException}). One key and not a list, on purpose: every row has one
     * top, and a seam answering several sets would bring back the predicate the width was chosen
     * over.
     *
     * @param string $collection Collection the resolver is asking about, as named in the map
     * @return string Set key this instance claims in that collection
     */
    public function ownedDbSetKey(string $collection): string
    {
        return '';
    }

    /**
     * Rows of a narrowly declared runtime collection this instance owns.
     *
     * The runtime twin of {@see self::ownedDbRowKeys()}, asked at the same beat and refusing the
     * same way: {@see self::OWNS_RT_ROWS} names the collection, this names its rows, and an empty
     * answer stops the agent's start.
     *
     * @param string $collection Collection the resolver is asking about, as named in the map
     * @return list<string> Row keys this instance claims in that collection
     */
    public function ownedRtRowKeys(string $collection): array
    {
        return [];
    }

    /**
     * Set of a runtime collection declared by a set that this instance owns.
     *
     * The runtime twin of {@see self::ownedDbSetKey()}, asked at the same beat by
     * {@see OwnershipDeclaration::claimRtSet()}: {@see self::OWNS_RT_SET} names the collection,
     * this names the value of the row field that cuts it - the id of the one instance the agent
     * answers for.
     *
     * The base answer is the empty string, which is a REFUSAL and not a claim of nothing: a
     * collection declared by a set whose seam names no set key stops the agent's start
     * ({@see ClaimedSetKeyMissingException}). One key and not a list: one field cuts the
     * collection, and every row stands in one set.
     *
     * @param string $collection Collection the resolver is asking about, as named in the map
     * @return string Set key this instance claims in that collection
     */
    public function ownedRtSetKey(string $collection): string
    {
        return '';
    }

    /**
     * Log an info message under this agent id.
     *
     * @param string $message Message to log
     */
    protected function logAgentInfo(string $message): void
    {
        Logger::logAgentInfo($this->getId(), $message);
    }

    /**
     * Log an error message under this agent id.
     *
     * @param string $message Error message to log
     */
    protected function logAgentError(string $message): void
    {
        Logger::logAgentError($this->getId(), $message);
    }

    /**
     * Log a warning message under this agent id.
     *
     * @param string $message Warning message to log
     */
    protected function logAgentWarning(string $message): void
    {
        Logger::logAgentWarning($this->getId(), $message);
    }

    /**
     * Log a debug message under this agent id when debug logging is enabled.
     *
     * @param string $message Debug message to log
     */
    protected function logAgentDebug(string $message): void
    {
        Logger::logAgentDebug($this->getId(), $message);
    }

    /**
     * Sets the backend-authored success sentence for the action currently being handled.
     *
     * Call from an owned-action handler to have the success ack carry outcome text the
     * frontend surfaces as a toast; the domain sentence lives on the backend because Hilos
     * i18n does. The message is consumed by the ack that immediately follows the handler and
     * does not carry over to a later action.
     *
     * @param string $message Backend-authored, already-localized success sentence
     */
    protected function setActionSuccessMessage(string $message): void
    {
        $this->actionReply()->setSuccessMessage($message);
    }

    /**
     * Send signal to a specific user (WebSocket connection by acceptKey).
     *
     * @param string $signalName Signal name (e.g. ChatSignalConstants::HANDSHAKE_RESPONSE)
     * @param string $targetAcceptKey Target connection acceptKey
     * @param SignalDataInterface $data Signal payload
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToUser(string $signalName, string $targetAcceptKey, SignalDataInterface $data): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, targetAcceptKey: $targetAcceptKey),
        );
    }

    /**
     * Sends one socket the handshake response describing its session, stamped by the framework.
     *
     * Who the session is comes built by {@see handshakeIdentity()} - the person's name and
     * admin flag, and while impersonating, the administrator behind the takeover - and the
     * project only hands it over, once per frame. This stamps on what the identity does not say: the server clock the browser measures its own
     * offset against, the registration step the session left unfinished, whether this
     * installation can deliver a one-time code at all, the sign-in methods it offers and
     * whether a passkey may start an account on an unconfirmed address, the success ack
     * the socket still owes, the "Access closed" card the session holds, the standing of the
     * person the session acts as, whether this node is in the admin view mode, the language and
     * the region the tab shows, and the person's own language choice they were built from
     * (HIL-486, HIL-422, HIL-830, HIL-427, HIL-1105, HIL-289, HIL-945, HIL-1253, HIL-109, HIL-2299).
     *
     * The language and the region are decided here for each tab on every session-state frame -
     * connecting, signing in, signing out, a re-sent state - and written on the tab's connection
     * row before the response leaves ({@see settleTabLanguage()}). They are decided with the
     * choice of an authenticated person (HIL-2298) or, for a guest, the choice kept on its browser
     * session (HIL-2299), read by the one rule the i18n library's pass over open tabs reads it by
     * ({@see TabLanguageChoice::of()}, HIL-2315), what the tab's browser asked for (HIL-2309),
     * the country of its connection (HIL-2311) and the language of the address of its page (HIL-2313),
     * which the row remembers from the moment the tab connected. A project without the I18N feature has
     * no choice to hand over, a person's or a guest's. Neither deciding them nor a write
     * of them the row cannot take now fails the response: a tab that cannot be told its language
     * is told null.
     *
     * A tab whose language is set by the address of its page is handed the hosts of every language
     * address and the main host (HIL-2314, {@see LanguageAddresses::forTab()}): the door of the
     * language choice leads by them. The address is the one the tab's language was decided with on
     * this frame; a tab told no language is handed no addresses, and a declaration that cannot be read
     * hands none either rather than failing the response.
     *
     * It lives here, and every send path goes through it, so that no project can ship a
     * response without the stamp. That guarantee used to come from a final method on the
     * session-host trait; when sessions became a library of their own the sending stayed
     * with the project (HIL-710), and the guarantee had to move to where the project sends
     * from rather than be lost with the trait.
     *
     * The card's data-export membership is settled here too (HIL-303): a tab showing the card
     * joins the export group of the blocked person, and an anonymous tab that no longer shows
     * it leaves. It joins AFTER the change of person has dropped every group of the connection
     * ({@see GroupMembership::leaveAll()}, HIL-1284) - the project settles the connection row
     * before it sends this response - so the leave cannot erase it; and closing the card changes
     * no person, so the leave of its membership has to be said here rather than by that rule.
     *
     * @param string $signalName Project handshake-response signal name the frontend routes on
     * @param string $acceptKey Accept key of the connection being told
     * @param HandshakeResponseSignalData $identity Who the session is, as handshakeIdentity() builds it
     * @param SessionStateSignalData $state Session state frame the response answers
     * @param ?Closure(bool): void $afterHandshake Continues this socket's work after queuing its handshake, or receives a refusal
     * @throws InvalidArgumentException When the signal name is empty, the card's export membership
     *     cannot be announced, the session row read for the card or a row read for the language choice does not
     *     match its collection, or the queued RT-sync signal of the language write cannot be named
     * @throws DatabaseException When the session behind the card or the language choice, the person behind the choice,
     *     or a sign-in method, impersonation or theme setting cannot be read
     * @throws LogicException When the session or user collection is not configured
     * @throws SettingException When a sign-in method, impersonation or theme setting is invalid
     * @throws RtActionsCollectionNameNullException When the connections collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the connections state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent does not own the connection row it writes the language on
     * @throws HilosException Whatever the project's read of its own connection fields raises
     */
    public function sendHandshakeResponse(
        string $signalName,
        string $acceptKey,
        HandshakeResponseSignalData $identity,
        SessionStateSignalData $state,
        ?Closure $afterHandshake = null,
    ): void {
        $blockedUserId = $state->accountBlocked === null ? null : Hilos::$db->sessions->findByToken($state->sessionToken)?->blockedUserId;
        $leaveExport = $state->accountBlocked === null && $state->userId === null;
        $generation = $blockedUserId !== null || $leaveExport ? GroupMembership::generation($acceptKey) : null;
        $replies = null;
        $source = $this->getAgentSignalSource();
        if ($generation !== null) {
            $replies = new DeferredGroupSocketReplies($acceptKey, $generation, $source);
            Hilos::$sr->rememberSessionGroupReplies($state, $replies);
            $complete = static function (?ConnectionOrderResult $result) use ($replies, $leaveExport, $afterHandshake): void {
                if (!$replies->isPending()) {
                    return;
                }
                $applied = $replies->isCurrent() && ($result === ConnectionOrderResult::Applied
                    || ($leaveExport && $result === ConnectionOrderResult::Absent));
                $replies->settle($applied);
                $afterHandshake?->__invoke($applied);
            };
            if ($blockedUserId !== null) {
                DataExportGroup::join($acceptKey, $blockedUserId, $source, $complete, $replies);
            } else {
                DataExportGroup::leave($acceptKey, $source, $complete, $replies);
            }
        }
        $choice = TabLanguageChoice::of($identity->selfId, $state->sessionToken);
        $decision = $this->settleTabLanguage($acceptKey, $state, $choice);

        $response = $identity
            ->withSessionContext(
                TimeHelper::nowMs(),
                $state->pendingAuthStep,
                new CodeDeliveryAvailability()->toArray(),
                EnabledAuthMethods::toWire(),
                PasskeyAddressPolicy::allowsUnproven(),
            )
            ->withPendingAck($state->pendingAck)
            ->withAccessLossReason($state->accessLossReason)
            ->withAccountBlocked($state->accountBlocked)
            ->withAccountStanding($state->accountStanding)
            ->withAdminViewMode(Hilos::$rt?->hilosAdminViewModeRuntime?->enabled === true)
            ->withImpersonationPolicy(ImpersonationPolicySignalData::current()->toArray())
            ->withThemeSettings(ThemeSettingsSignalData::current()->toArray())
            ->withTabLanguage($decision?->tab->toArray())
            ->withLanguageChoice($choice?->toArray())
            ->withLanguageAddresses($this->tabLanguageAddresses($decision?->byAddress === true)?->toArray());

        if ($replies === null) {
            $this->sendToUser($signalName, $acceptKey, $response);
            $afterHandshake?->__invoke(true);
            return;
        }
        Hilos::$sr->queueSessionHandshake($signalName, $response, $replies);
    }

    /**
     * The language addresses one tab is handed (HIL-2314): only a tab whose language is set by the address
     * of its page gets them ({@see LanguageAddresses::forTab()}).
     *
     * The handshake never fails over them: a declaration that cannot be read - which the daemon start has
     * refused already - is logged under this agent, and the tab is handed none.
     *
     * @param bool $byAddress Whether the tab's language was set by the address of its page
     * @return ?TabLanguageAddresses Language hosts and the main host; null when the tab's language is not set by its
     *     address or the declaration cannot be read
     */
    private function tabLanguageAddresses(bool $byAddress): ?TabLanguageAddresses
    {
        try {
            return LanguageAddresses::forTab($byAddress);
        } catch (EnvException $exception) {
            $this->logAgentError('The language addresses of the tab could not be read: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Builds who a session is, for the handshake response: the identity half, unstamped.
     *
     * The framework answers it from its own tables - the session row the frame names, and the
     * `hilos_user` row of the person behind it - so a project that holds the sockets hands the
     * frame over and sends what comes back through {@see sendHandshakeResponse()}, once per
     * frame and to every socket of it. A frame with nobody in it, a session that is gone or
     * holds no user, and a person whose row is gone all answer the anonymous response, which
     * clears the frontend's current user. An impersonated session also names the administrator
     * behind the takeover when that row is there; a session nobody took over carries no marker,
     * so its impersonator slots stay null.
     *
     * The clock, the unfinished registration step, the ack and the "Access closed" card are
     * NOT filled here: the framework stamps them on the way out, from the same frame.
     *
     * @param SessionStateSignalData $state Session state frame the response answers
     * @return HandshakeResponseSignalData Identity of the session, unstamped
     * @throws DatabaseException When the session or a person cannot be read
     * @throws LogicException When the session or user collection is not configured
     * @throws InvalidArgumentException When a loaded session or user object does not match its collection
     */
    protected function handshakeIdentity(SessionStateSignalData $state): HandshakeResponseSignalData
    {
        if ($state->userId === null) {
            return new HandshakeResponseSignalData();
        }

        $session = Hilos::$db->sessions->findByToken($state->sessionToken);
        $userId = $session?->userId;
        if ($session === null || $userId === null) {
            return new HandshakeResponseSignalData();
        }

        $user = Hilos::$db->users[$userId] ?? null;
        if ($user === null) {
            return new HandshakeResponseSignalData();
        }

        $impersonatorId = $session->impersonatorUserId;
        $impersonator = $impersonatorId !== null ? (Hilos::$db->users[$impersonatorId] ?? null) : null;
        $photo = Hilos::hasFeature(HilosFeature::PROFILE_PHOTO) ? (Hilos::$db->userPhotos[$userId] ?? null) : null;

        return new HandshakeResponseSignalData(
            selfId: (int)$user->id,
            selfName: $user->name,
            selfAdmin: $user->admin,
            selfPhoto: $photo === null ? null : HilosFiles::downloadPath($photo->fileId, ProfilePhotoUploadTarget::VARIANT),
            selfThemePick: $user->themePick,
            selfThemePickInitialized: $user->themePickInitialized,
            selfTimeZone: $user->timeZone,
            impersonatorId: $impersonator !== null ? (int)$impersonator->id : null,
            impersonatorName: $impersonator?->name,
        );
    }

    /**
     * Send signal to every connection of one browser session.
     *
     * The address {@see sendToUser()} cannot express: a session is a set of sockets, and a browser
     * that reloaded is watching from one the sender never saw. Reach for it when what is being
     * answered belongs to the person rather than to the tab - the progress of an operation they
     * started, and which outlives the socket they started it from.
     *
     * It is also the only address that survives a protected-mode freeze: the registry a named
     * accept key would come from is written by an agent the freeze has stopped, so a tab opened
     * during the operation is known to nobody but the master that accepted it. The master matches
     * the hash against its own connections, so no lookup is needed of a registry standing still.
     *
     * @param string $signalName Signal name
     * @param string $targetSessionTokenHash Hash of the session token whose connections receive the signal
     * @param SignalDataInterface $data Signal payload
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToSession(string $signalName, string $targetSessionTokenHash, SignalDataInterface $data): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_SESSION),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, targetSessionTokenHash: $targetSessionTokenHash),
        );
    }

    /**
     * @internal
     * @param ?CommandRequestDTO $command Synchronous request entering this instance, or its previous frame on return
     * @return ?CommandRequestDTO Previously executing request
     */
    final public function exchangeActiveCommand(?CommandRequestDTO $command): ?CommandRequestDTO
    {
        $previous = $this->activeCommand;
        $this->activeCommand = $command;
        return $previous;
    }

    /**
     * Reply to a CLI command routed to this agent.
     *
     * Queues a COMMAND_REPLY signal carrying the reply; the daemon writes it back
     * to the held CLI connection addressed by the reply's correlation id.
     *
     * Says so in this agent's journal, on the same line shape the request arrived under: the two
     * together are what tells a reader whether an agent that looked mute had nothing to say or
     * said it too late for anyone to still be listening (HIL-1000).
     *
     * @param CommandReplyDTO $reply Command reply (use CommandReplyDTO::ok() / error())
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function replyToCommand(CommandReplyDTO $reply): void
    {
        if ($reply->commandAttemptId === null && $this->activeCommand?->correlationId === $reply->correlationId) {
            $reply = $reply->forAttempt($this->activeCommand->commandAttemptId);
        }
        $this->logAgentInfo("Command channel: answered #{$reply->correlationId}");
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::COMMAND_REPLY),
            signalName: new SignalName($reply->correlationId),
            signalData: $reply,
        );
    }

    /**
     * Reply to an HTTP request routed to this agent.
     *
     * Queues an HTTP_REPLY signal carrying the reply; the master holding the connection writes
     * it out as the response, whichever node that is. Said in this agent's journal beside the
     * line the request arrived under, so a request that looked mute from the browser reads as
     * late or as never answered.
     *
     * @param HttpReplyDTO $reply HTTP reply (use HttpReplyDTO::response() / refusal())
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function replyToHttpRequest(HttpReplyDTO $reply): void
    {
        $this->logAgentInfo("HTTP: answered #{$reply->correlationId} {$reply->status}");
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::HTTP_REPLY),
            signalName: new SignalName($reply->correlationId),
            signalData: $reply,
        );
    }

    /**
     * Send signal to all users (broadcast). Optionally exclude one connection.
     *
     * @param string $signalName Signal name
     * @param SignalDataInterface $data Signal payload
     * @param ?string $excludeAcceptKey Optional acceptKey to exclude from delivery
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToAllUsers(string $signalName, SignalDataInterface $data, ?string $excludeAcceptKey = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_ALL),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, excludeAcceptKey: $excludeAcceptKey),
        );
    }

    /**
     * Broadcast signal to every connected WebSocket client, including connections
     * not subscribed to any page. Use sendToAllUsers() for the usual page-subscriber
     * broadcast; reserve this for the rare all-connections case.
     *
     * @param string $signalName Signal name
     * @param SignalDataInterface $data Signal payload
     * @param ?string $excludeAcceptKey Optional acceptKey to exclude from delivery
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToAllConnected(string $signalName, SignalDataInterface $data, ?string $excludeAcceptKey = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, excludeAcceptKey: $excludeAcceptKey),
        );
    }

    /**
     * Send signal to all users subscribed to a group.
     *
     * @param string $signalName Signal name
     * @param string $targetGroup Group name
     * @param SignalDataInterface $data Signal payload
     * @param ?string $excludeAcceptKey Optional acceptKey to exclude from delivery
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToGroup(string $signalName, string $targetGroup, SignalDataInterface $data, ?string $excludeAcceptKey = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_GROUP),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, targetGroup: $targetGroup, excludeAcceptKey: $excludeAcceptKey),
        );
    }

    /**
     * Send signal to another agent (agent-to-agent).
     *
     * Target agent is determined by the application router. Static direct agent
     * routes should be declared in AGENT_SIGNALS and imported by the router.
     *
     * @param string $signalName Signal name (used for routing)
     * @param SignalDataInterface $data Signal payload
     * @param ?string $commandAttemptId Exact command waiting for this continuation
     * @return int Worker-local send number carried by the delivery outcome
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function sendToAgent(string $signalName, SignalDataInterface $data, ?string $commandAttemptId = null): int
    {
        return Hilos::$sr->queueAgentSignal($this, $signalName, $data, $commandAttemptId);
    }

    /**
     * @internal
     * @param ?int $firstSendId First available worker number at registration, or null on removal
     */
    final public function resetSentSignals(?int $firstSendId): void
    {
        $this->firstSendId = $firstSendId;
        $this->pendingSentSignals = [];
    }

    /**
     * @internal
     * @param int $sendId Confirmed signal about to enter the worker queue
     * @return bool Whether this instance subscribes to successful delivery
     */
    final public function watchSentSignal(int $sendId): bool
    {
        if (!$this instanceof SentSignalDoneListener) {
            return false;
        }
        if ($this->firstSendId !== null) {
            $this->pendingSentSignals[$sendId] = true;
        }
        return true;
    }

    /**
     * @internal
     * @param SentSignalOutcome $outcome Terminal outcome on this instance's sending worker
     * @return bool Whether the outcome belonged to this instance
     */
    final public function handleSentSignalOutcome(SentSignalOutcome $outcome): bool
    {
        if ($this->firstSendId === null || $outcome->sendId < $this->firstSendId) {
            return false;
        }
        if ($this instanceof SentSignalDoneListener) {
            if (!isset($this->pendingSentSignals[$outcome->sendId])) {
                return false;
            }
            unset($this->pendingSentSignals[$outcome->sendId]);
            if ($outcome->outcome === DeliveryOutcome::Done) {
                $this->onSentSignalDone($outcome);
                return true;
            }
        }
        if ($outcome->outcome !== DeliveryOutcome::Done) {
            $this->onSentSignalFailed($outcome);
        }
        return true;
    }

    /** @param SentSignalOutcome $outcome Failed delivery of a confirmed signal sent by this instance */
    protected function onSentSignalFailed(SentSignalOutcome $outcome): void
    {
        Logger::logAgentWarning($this->getId(), $outcome->describe());
    }

    /**
     * Reads the session token of the connection that asked and returns the hash the freeze stores.
     *
     * The token is resolved from the runtime connection roster rather than taken from the request:
     * the request carries the socket, and the socket is exactly what a reload replaces. Failing to
     * resolve it is a degradation and not a refusal - the operation goes ahead recognized by its
     * accept key alone, the way it behaved before this existed - so it is written down rather than
     * thrown, or nobody would ever learn why the reload stopped working.
     *
     * @param ?string $acceptKey Accept key of the connection that asked, or null when nothing with a socket did
     * @return ?string Hash of that connection's session token, or null when there is none to read
     */
    protected function resolveInitiatorSessionTokenHash(?string $acceptKey): ?string
    {
        if ($acceptKey === null || $acceptKey === '') {
            return null;
        }

        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->sessionToken;
        if ($sessionToken === null) {
            $this->logAgentWarning(
                "Protected mode could not read the session of the connection that asked ({$acceptKey}); "
                . 'the freeze will recognize that one socket only'
            );

            return null;
        }

        return ProtectedModeRuntime::hashSessionToken($sessionToken);
    }

    /**
     * Reads the person at the keyboard of a connection, or null when nobody is at it.
     *
     * The twin of {@see resolveInitiatorSessionTokenHash()}: both start from an accept key and
     * both read the same runtime connection row, because "which browser asked" and "who was at
     * it" are one question asked twice. A sender takes the answer at the press, a library asks
     * it again at the moment of showing, and neither writes the formula out for itself.
     *
     * Null is an ordinary answer and not a failure: an accept key with no connection behind it,
     * a connection carrying no session token, a session row that has gone, and a session with
     * no person in it all mean the same thing - nobody is named. A caller that compares two
     * such answers therefore finds them equal, which is what lets a guest's own action still be
     * answered.
     *
     * @param ?string $acceptKey Accept key of the connection to read, or null when there is none
     * @return ?int User id of whoever is at that keyboard, or null when nobody is
     * @throws DatabaseException When the session lookup fails
     * @throws LogicException When the sessions collection class constants are not configured
     * @throws InvalidArgumentException When a loaded object type does not match its collection
     */
    protected function resolveUserAtKeyboard(?string $acceptKey): ?int
    {
        if ($acceptKey === null || $acceptKey === '') {
            return null;
        }

        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->sessionToken;
        if ($sessionToken === null) {
            return null;
        }

        return Hilos::$db->sessions->findByToken($sessionToken)?->userAtKeyboard();
    }

    /**
     * Request the cluster to enter protected mode for a destructive operation.
     *
     * The initiator agent (a backup restore agent today, other destructive operations later) runs in
     * a worker and cannot reach the leader directly, so it asks its own master daemon to start the
     * two-phase freeze. This queues a worker-drained {@see SignalTypeConstants::PROTECTED_MODE_ENABLE}
     * signal that {@see WorkerManager} turns into a worker-to-daemon frame; the daemon hands the
     * payload to {@see ProtectedModeSwitch::requestEnable()}.
     * The initiator identity carried here (this agent's type and index, and this node's id when
     * there are nodes to name) is what the freeze leaves running through the lockdown and later
     * authorizes {@see requestProtectedModeDisable()} against. The connection identity beside it is
     * carried twice over - the socket that asked and the browser session behind it - because the
     * socket dies on a reload and the browser is what the operator keeps watching from (HIL-655).
     *
     * The agent asks the same way whether or not the installation clusters: which machinery answers
     * is a topology decision that lives in the daemon. A single node names no node id - it has none,
     * and asking for one off-cluster throws.
     * The attempt ID correlates the enable with the freeze it starts. A legacy full repeat also
     * carries the standing generation seen by this call, before the signal can wait in the queue.
     *
     * This is the only entry into the mode, and no second one is to be added: there is no facade
     * method, no static switch and no env lever, in production or in a test. A CLI command never
     * enters the mode itself either - it asks the agent that owns the destructive operation over the
     * command channel, the way `backup:restore-request` reaches BackupAgent. The initiator identity
     * recorded here is why: it authorizes the later release and is what the agent-start gate lets
     * through, so a synthetic caller would exercise a path production does not have. The whole
     * contract is in docs/agents/architecture/protected-mode.md.
     *
     * @param string $operation Operation name the freeze protects (for example a restore)
     * @param string $initiatorAcceptKey Accept key of the connection driving the operation
     * @param ?string $initiatorSessionTokenHash Hash of the session token behind that connection, or null when
     *                                           the operation was asked for by something with no browser at all
     * @param string $entryMode Freeze or direct verification-window entry
     * @param ?string $freezeAttemptId Attempt registered by the caller, or null to mint an ID here
     * @param ?Closure(ProtectedModeRequestOutcome): void $onOutcome Explicit recipient instead of the legacy hooks
     * @param ?int $deadlineAtMs Earlier absolute recipient deadline, in UTC milliseconds
     * @throws EnvException When a cluster environment value cannot be read
     * @throws ClusterConfigurationException When cluster mode is on but the local node config is missing or invalid
     * @throws InvalidArgumentException When the entry mode, attempt ID or queued signal is malformed
     */
    protected function requestProtectedModeEnable(
        string $operation,
        string $initiatorAcceptKey,
        ?string $initiatorSessionTokenHash,
        string $entryMode = ProtectedModeRuntime::ENTRY_MODE_FREEZE,
        ?string $freezeAttemptId = null,
        ?Closure $onOutcome = null,
        ?int $deadlineAtMs = null,
    ): void {
        if (!in_array($entryMode, [
            ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        ], true)) {
            throw new InvalidArgumentException("Unknown protected-mode entry mode '{$entryMode}'");
        }
        if ($freezeAttemptId === '') {
            throw new InvalidArgumentException('A protected-mode attempt ID cannot be empty');
        }

        $cluster = Hilos::$cluster;
        $clustered = $cluster !== null && $cluster->isEnabled();

        $index = $this->getIndex();
        $data = new ProtectedModeEnableSignalData(
            operation: $operation,
            initiatorAcceptKey: $initiatorAcceptKey,
            initiatorSessionTokenHash: $initiatorSessionTokenHash,
            initiatorAgentType: $this->getType(),
            initiatorAgentIndex: $index === null ? null : (int)$index,
            initiatorNodeId: $clustered ? $cluster->identity()->nodeId : null,
            entryMode: $entryMode,
            freezeAttemptId: $freezeAttemptId ?? RandomHelper::hex(self::FREEZE_ATTEMPT_ID_BYTES),
        );
        if ($onOutcome === null && $entryMode === ProtectedModeRuntime::ENTRY_MODE_FREEZE) {
            $view = Hilos::$rt?->hilosProtectedModeRuntime;
            if ($view?->phase === ProtectedModeRuntime::PHASE_ACTIVE && $view->entryMode === $entryMode
                && $view->initiatorAgentType === $data->initiatorAgentType && $view->initiatorAgentIndex === $data->initiatorAgentIndex
                && $view->freezeAttemptId !== $data->freezeAttemptId && $view->freezeId !== null && trim($view->freezeId) !== '') {
                $data = $data->withExpectedFreezeId($view->freezeId);
            }
        }
        $this->queueProtectedModeRequest($data, $onOutcome, $deadlineAtMs);
    }

    /**
     * Requests release of this agent's freeze.
     *
     * @param ?string $expectedFreezeAttemptId Exact attempt for a conditional release
     * @param ?string $expectedFreezeId Observed generation, if already fixed by the caller
     * @param string $releaseMode Operator release or automatic attempt cleanup
     * @param ?Closure(ProtectedModeRequestOutcome): void $onOutcome Recipient of this release's outcome
     * @param ?int $deadlineAtMs Earlier absolute recipient deadline, in UTC milliseconds
     * @throws InvalidArgumentException When the queued signal is malformed
     */
    protected function requestProtectedModeDisable(
        ?string $expectedFreezeAttemptId = null,
        ?string $expectedFreezeId = null,
        string $releaseMode = ProtectedModeDisableSignalData::RELEASE_OPERATOR,
        ?Closure $onOutcome = null,
        ?int $deadlineAtMs = null,
    ): void {
        $this->queueProtectedModeRequest(
            $this->protectedModeDisableData($expectedFreezeAttemptId, $expectedFreezeId, $releaseMode),
            $onOutcome,
            $deadlineAtMs,
        );
    }

    /**
     * @param ?string $expectedFreezeAttemptId Attempt named by the caller, when applicable
     * @param ?string $expectedFreezeId Generation already fixed by the caller, when applicable
     * @param string $releaseMode Operator release or automatic attempt cleanup
     * @return ProtectedModeDisableSignalData Release condition fixed before a caller can park it
     */
    protected function protectedModeDisableData(
        ?string $expectedFreezeAttemptId = null,
        ?string $expectedFreezeId = null,
        string $releaseMode = ProtectedModeDisableSignalData::RELEASE_OPERATOR,
    ): ProtectedModeDisableSignalData {
        $index = $this->getIndex();
        if ($releaseMode === ProtectedModeDisableSignalData::RELEASE_OPERATOR && $expectedFreezeId === null) {
            $expectedFreezeId = Hilos::$rt?->hilosProtectedModeRuntime?->freezeId;
        }
        return new ProtectedModeDisableSignalData(
            $this->getType(),
            $index === null ? null : (int)$index,
            $expectedFreezeAttemptId,
            $expectedFreezeId,
            $releaseMode,
        );
    }

    /**
     * Records the original release's transport result while an operator observes the row independently.
     *
     * @param ProtectedModeRequestOutcome $outcome Terminal outcome of this release
     */
    protected function observeProtectedModeRelease(ProtectedModeRequestOutcome $outcome): void
    {
        if ($outcome->outcome !== DeliveryOutcome::Done) {
            $this->logAgentWarning(ProtectedModeRefusalCopy::forOutcome($outcome));
        }
    }

    /**
     * @param ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data Request for this agent
     * @param ?Closure(ProtectedModeRequestOutcome): void $onOutcome Explicit terminal recipient
     * @param ?int $deadlineAtMs Earlier absolute recipient deadline in UTC milliseconds
     * @throws InvalidArgumentException When the queued signal is malformed
     */
    protected function queueProtectedModeRequest(
        ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data,
        ?Closure $onOutcome = null,
        ?int $deadlineAtMs = null,
    ): void {
        $type = $data instanceof ProtectedModeEnableSignalData
            ? SignalTypeConstants::PROTECTED_MODE_ENABLE : SignalTypeConstants::PROTECTED_MODE_DISABLE;
        $deadline = TimeHelper::nowMs() + ProtectedModeAgentRequest::DEFAULT_DEADLINE_MS;
        $this->queuedProtectedModeRequests ??= new WeakMap();
        $this->queuedProtectedModeRequests[$data] = new ProtectedModeAgentRequest(
            min($deadline, $deadlineAtMs ?? $deadline),
            $onOutcome,
            $data instanceof ProtectedModeEnableSignalData ? $data->entryMode : null,
            $data instanceof ProtectedModeEnableSignalData ? $data->freezeAttemptId : null,
        );
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType($type),
            signalName: new SignalName($type),
            signalData: $data,
        );
    }

    /**
     * @internal Worker-only transfer from the agent's signal queue to the originating IPC connection.
     * @param ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data Exact queued payload
     * @return ?ProtectedModeAgentRequest Its continuation, if this instance queued it
     */
    final public function takeProtectedModeRequest(
        ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $data,
    ): ?ProtectedModeAgentRequest {
        $request = $this->queuedProtectedModeRequests[$data] ?? null;
        if ($request !== null) {
            unset($this->queuedProtectedModeRequests[$data]);
        }
        return $request;
    }

    /** @return list<ProtectedModeAgentRequest> Requests left in this instance's signal queue at IPC loss */
    final public function takeQueuedProtectedModeRequests(): array
    {
        $requests = $this->queuedProtectedModeRequests;
        $this->queuedProtectedModeRequests = null;
        return $requests === null ? [] : iterator_to_array($requests, preserve_keys: false);
    }

    /**
     * @internal Worker-only dispatch of the exact request after the verifier photograph is queued.
     * @param ProtectedModeAgentRequest $request Original continuation
     * @param ProtectedModeRequestOutcome $outcome Terminal outcome of this request
     * @throws HilosException Whatever the concrete agent's callback or hook raises
     * @throws InvalidArgumentException Whatever the concrete agent's callback or hook raises from SPL
     */
    final public function deliverProtectedModeOutcome(ProtectedModeAgentRequest $request, ProtectedModeRequestOutcome $outcome): void
    {
        $previous = $this->protectedModeReady;
        if ($request->entryMode !== null && $outcome->outcome === DeliveryOutcome::Done) {
            $this->protectedModeReady = $outcome;
        }
        try {
            if ($request->onOutcome !== null) {
                ($request->onOutcome)($outcome);
            } elseif ($request->entryMode !== null) {
                if ($outcome->outcome === DeliveryOutcome::Done) {
                    $this->onProtectedModeReady();
                } else {
                    $this->onProtectedModeRefused(ProtectedModeRefusalCopy::forOutcome($outcome, enable: true));
                }
            }
        } finally {
            $this->protectedModeReady = $previous;
        }
    }

    /**
     * Request the verification window once the destructive operation is done.
     *
     * What an initiator asks for instead of {@see requestProtectedModeDisable()} the moment its
     * operation ends: the system stays closed to everyone and a hand-picked circle is let in by
     * pass to confirm it really came back. Opening to all is a separate, explicit operator
     * command, so nothing opens without a human.
     *
     * Same path and same authorization as the disable it replaces - queued as a worker-drained
     * {@see SignalTypeConstants::PROTECTED_MODE_VERIFY} signal that reaches this node's daemon and
     * {@see ProtectedModeSwitch::requestVerify()}.
     *
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function requestProtectedModeVerify(): void
    {
        $this->queueProtectedModeVerify(null);
    }

    /**
     * @internal Queues verification with an already armed command deadline, when supplied.
     * @param ?int $deadlineAtMs Absolute command deadline in epoch milliseconds, or null for the transport allowance
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function queueProtectedModeVerify(?int $deadlineAtMs): void
    {
        $index = $this->getIndex();
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::PROTECTED_MODE_VERIFY),
            signalName: new SignalName(SignalTypeConstants::PROTECTED_MODE_VERIFY),
            signalData: new ProtectedModeVerifySignalData(
                initiatorAgentType: $this->getType(),
                initiatorAgentIndex: $index === null ? null : (int)$index,
                freezeId: $this->protectedModeFreezeId(),
                deadlineAtMs: $deadlineAtMs,
            ),
        );
    }

    /**
     * Report that the operation this agent froze the node for has moved.
     *
     * The proof of life a stuck-freeze watchdog reads, and the obligation belongs to whoever
     * froze the node: what has to be shown is that the WORK advanced, which no framework-written
     * "the agent still ticks" mark could ever assert - an initiator that spawns a child and waits
     * for it goes on ticking whether or not that child is doing anything at all. Call it from the
     * places where something of the operation's own genuinely happened: a new phase, a line of
     * output from the child, a batch that landed.
     *
     * Marking is cheap and skipping it is not: too many marks cost one row write each, while an
     * operation that never marks raises a false alarm on an honest long run. The alarm is only a
     * message, so that is the direction the error is allowed to lean.
     *
     * Same path and same authorization as the requests around it - a worker-drained
     * {@see SignalTypeConstants::PROTECTED_MODE_PROGRESS} signal reaching this node's daemon and
     * {@see ProtectedModeSwitch::requestProgress()} - and it moves no phase: an agent that reports
     * progress under no freeze at all is simply telling nobody.
     *
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function reportProtectedModeProgress(): void
    {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $freezeId = $this->protectedModeReady === null ? $view?->freezeId : $this->protectedModeReady->freezeId;
        $index = $this->getIndex();
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::PROTECTED_MODE_PROGRESS),
            signalName: new SignalName(SignalTypeConstants::PROTECTED_MODE_PROGRESS),
            signalData: new ProtectedModeProgressSignalData(
                initiatorAgentType: $this->getType(),
                initiatorAgentIndex: $index === null ? null : (int)$index,
                freezeId: $freezeId,
                progressEpoch: $view?->freezeId === $freezeId ? $view?->progressEpoch : null,
            ),
        );
    }

    /**
     * Record one more pass for the verification window in flight.
     *
     * Only the hash of the minted key travels: the caller keeps the clear value and hands it to
     * the operator, so nothing that opens the system is ever written to the row or to a log.
     *
     * @param string $passHash SHA-256 of the pass the caller minted
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function requestProtectedModePass(string $passHash): void
    {
        $this->queueProtectedModePass($passHash, null);
    }

    /**
     * @internal Queues the pass with an already armed operator deadline, when supplied.
     * @param string $passHash SHA-256 of the pass the caller minted
     * @param ?int $deadlineAtMs Absolute operator deadline in epoch milliseconds, or null for the transport allowance
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function queueProtectedModePass(string $passHash, ?int $deadlineAtMs): void
    {
        $index = $this->getIndex();
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::PROTECTED_MODE_PASS),
            signalName: new SignalName(SignalTypeConstants::PROTECTED_MODE_PASS),
            signalData: new ProtectedModePassSignalData(
                initiatorAgentType: $this->getType(),
                initiatorAgentIndex: $index === null ? null : (int)$index,
                passHash: $passHash,
                freezeId: $this->protectedModeFreezeId(),
                deadlineAtMs: $deadlineAtMs,
            ),
        );
    }

    /**
     * Close the system again from the verification window, voiding every pass.
     *
     * The exit an operator takes when the verifiers found something wrong: the freeze returns to
     * active, this node's agents are stopped once more, and another destructive operation may run.
     *
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function requestProtectedModeRefreeze(): void
    {
        $this->queueProtectedModeRefreeze(null);
    }

    /**
     * @internal Queues the refreeze with an already armed operator deadline, when supplied.
     * @param ?int $deadlineAtMs Absolute operator deadline in epoch milliseconds, or null for the transport allowance
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function queueProtectedModeRefreeze(?int $deadlineAtMs): void
    {
        $index = $this->getIndex();
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::PROTECTED_MODE_REFREEZE),
            signalName: new SignalName(SignalTypeConstants::PROTECTED_MODE_REFREEZE),
            signalData: new ProtectedModeRefreezeSignalData(
                initiatorAgentType: $this->getType(),
                initiatorAgentIndex: $index === null ? null : (int)$index,
                freezeId: $this->protectedModeFreezeId(),
                deadlineAtMs: $deadlineAtMs,
            ),
        );
    }

    /** @return ?string Generation at the time the agent queues a window contribution */
    private function protectedModeFreezeId(): ?string
    {
        return $this->protectedModeReady === null
            ? Hilos::$rt?->hilosProtectedModeRuntime?->freezeId
            : $this->protectedModeReady->freezeId;
    }

    /**
     * Announce that the database under this node was replaced (HIL-479).
     *
     * The counterpart of the protected-mode pair for the swap itself: an agent that has just
     * put a different database under the running node tells every process holding DB-backed
     * collections to drop what it cached and re-read. This process re-hydrates on the spot,
     * because the caller is normally about to read the new database in the same method, and
     * the queued {@see SignalTypeConstants::DB_REHYDRATE} signal reaches the daemon and the
     * other workers over the worker link ({@see WorkerManager}), where each applies it through
     * {@see DbSyncApplicator::applyReHydrate()}.
     *
     * Without it the node still recovers, but only lazily: {@see DbContext::reHydrateIfDbChanged()}
     * notices the swap at the first id collision, which is one collision too late for a reader
     * that trusts what it reads in between.
     *
     * The announcement names this agent, because it is also a question (HIL-436): the daemon
     * collects one answer per process it fanned the frame out to and reports back through
     * {@see onDbReHydrateComplete()}. This entry also re-hydrates synchronously for callers
     * that are about to read the new database in the same method.
     *
     * @throws LogicException When a represented collection entity class is not configured (eager reload)
     * @throws DatabaseException If reloading an eager collection from the fresh database fails
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     * @throws HilosException When a collection refuses to be re-read from the replaced database
     */
    protected function requestDbReHydrate(): void
    {
        DbSyncApplicator::applyReHydrate();
        $this->announceDbReHydrate();
    }

    /**
     * Announces the replacement so every worker, including this agent's worker, can answer the round.
     *
     * @param ?string $rehydrateId Backup's local announcement id, echoed with the verdict
     * @throws InvalidArgumentException When the signal name or the queued signal is malformed
     */
    protected function announceDbReHydrate(?string $rehydrateId = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::DB_REHYDRATE),
            signalName: new SignalName(SignalTypeConstants::DB_REHYDRATE),
            signalData: new DbReHydrateSignalData($this->getId(), rehydrateId: $rehydrateId),
        );
    }

    /**
     * Request agent to stop itself.
     *
     * Sets internal flag that will cause onStop() to be called at the start
     * of the next tick. Agent will be removed from worker after onStop() is called.
     *
     * Child classes can call this method to request their own termination.
     */
    protected function selfStop(): void
    {
        $this->shouldStop = true;
    }

    /**
     * @return bool True if agent has requested stop
     */
    public function shouldStop(): bool
    {
        return $this->shouldStop;
    }

    /**
     * @internal Worker hook detection; never executes the hook.
     * @return bool True when shouldStop() differs from the base implementation
     */
    final public function hasOwnStopCheck(): bool
    {
        return $this->hasOwnStopCheck ??= ($this->shouldStop(...) != self::shouldStop(...));
    }

    /**
     * @internal Worker hook detection; inherited overrides count as own implementations.
     * @return bool True when onTick() differs from the base implementation
     */
    final public function hasOwnTick(): bool
    {
        return $this->hasOwnTick ??= ($this->onTick(...) != self::onTick(...));
    }

    /**
     * @internal Worker hook detection; never reads the current schedule.
     * @return bool True when cronRules() differs from the base implementation
     */
    final public function hasCronRulesHook(): bool
    {
        return $this->hasCronRulesHook ??= ($this->cronRules(...) != self::cronRules(...));
    }

    /**
     * Default implementation - the agent claims no work of its own.
     *
     * Override in an agent that runs long work nobody addresses it about, and only there: an
     * agent kept busy by frames or watched by a subscriber is already held alive without this.
     * Missing the override costs one restart, not the work — the stop goes through the ordinary
     * path, so onStop() runs and the truth sources are handed back.
     *
     * @return bool True while the agent must not be stopped for idleness
     */
    public function hasWorkInFlight(): bool
    {
        return false;
    }

    /**
     * Default implementation - no action on start.
     *
     * Child classes can override this method.
     *
     * @throws HilosException Whatever the concrete agent's start raises
     * @throws NativeLogicException When an agent factory rejects an unsupported superfan id
     * @throws RandomException When a concrete agent cannot draw required secure entropy on start
     */
    public function onStart(): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no action on tick.
     *
     * Child classes can override this method.
     *
     * @throws HilosException Whatever the concrete agent's tick raises
     * @throws NativeLogicException When a project item factory rejects a returned row
     */
    public function onTick(): void
    {
        // Default: do nothing
    }

    /**
     * @internal Bound by the worker before onStart().
     * @param Closure(string, float): void $declare Sends the declaration on this worker's connection
     */
    final public function bindLongOperation(Closure $declare): void
    {
        $this->declareLongOperation = $declare;
    }

    /**
     * @template T
     * @param string $what What the worker is doing, shown as written (1..120 characters)
     * @param float $seconds How long the work may keep the worker silent, including its margin
     * @param Closure(): T $work The long work itself
     * @return T What the work returned
     * @throws AgentException When the declaration is invalid, nested or cannot reach the daemon
     */
    final protected function longOperation(string $what, float $seconds, Closure $work): mixed
    {
        if (!WorkerLongOperationDTO::acceptsOperation($what, $seconds)) {
            throw new AgentException('A long operation needs a label of 1..120 characters and a finite positive duration');
        }
        if ($this->longOperationOpen) {
            throw new AgentException('nested long operation');
        }

        $this->longOperationOpen = true;
        try {
            $this->declareLongOperation?->__invoke($what, $seconds);
            $started = $this->longOperationTime();
            try {
                return $work();
            } finally {
                try {
                    $elapsed = $this->longOperationTime() - $started;
                    if ($elapsed > $seconds) {
                        $label = strtr($what, ["\r" => '\r', "\n" => '\n']);
                        $this->logAgentWarning("long operation '{$label}' declared {$seconds}s, took {$elapsed}s");
                    }
                } catch (Throwable) {
                    // A diagnostic failure must preserve the work's return value or exception.
                }
            }
        } finally {
            $this->longOperationOpen = false;
        }
    }

    /** @return float Monotonic seconds for measuring the work itself */
    protected function longOperationTime(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }

    /**
     * @internal Read by the worker; validation also runs before the instance is registered.
     * @return float Explicit maximum idle wait in seconds
     * @throws AgentException When the declaration is invalid or a directory watcher permits a longer wait
     */
    final public function getMaxIdleSleepSeconds(): float
    {
        $seconds = static::MAX_IDLE_SLEEP_SECONDS;
        if ((!is_int($seconds) && !is_float($seconds)) || !is_finite($seconds)
            || $seconds < self::DEFAULT_IDLE_SLEEP_SECONDS || $seconds > self::MAX_ALLOWED_IDLE_SLEEP_SECONDS) {
            throw new AgentException(static::class . ': MAX_IDLE_SLEEP_SECONDS must be a finite int or float from 0.1 to 600 seconds');
        }
        if ($seconds > self::DEFAULT_IDLE_SLEEP_SECONDS && $this->usesDirectoryWatch()) {
            throw new AgentException(static::class . ': directory watching requires MAX_IDLE_SLEEP_SECONDS of 0.1 seconds');
        }

        return $seconds;
    }

    /** @return bool Whether this agent requires the directory watch polling cadence */
    public function usesDirectoryWatch(): bool
    {
        return false;
    }

    /**
     * Observes the schedule once after the tick for both wake planning and whole-frame reports.
     * An empty set withdraws a previously reported schedule once, then stays silent.
     *
     * @internal Called by WorkerManager after onTick(), never by application code.
     * @param float $tickStartedAt Wall clock immediately before onTick(), preserving a minute crossed by the hook
     * @param float $now Wall clock of the completed tick
     * @throws InvalidArgumentException When the report cannot be routed
     * @throws InvalidFormatException When two current rules have the same name
     * @throws EnvException When the project time zone cannot be read
     */
    final public function completeCronTick(float $tickStartedAt, float $now): void
    {
        $rules = $this->cronRules();
        $changed = count($rules) !== count($this->observedCronRules);
        if (!$changed) {
            foreach ($rules as $index => $rule) {
                $snapshot = $this->observedCronRules[$index];
                if ($rule !== $snapshot->rule || $rule->name !== $snapshot->name ||
                    $rule->expression !== $snapshot->expression || $rule->lastFiredAt !== $snapshot->lastFiredAt) {
                    $changed = true;
                    break;
                }
            }
        }
        $this->prepareCronDeadline($rules, $changed, $tickStartedAt, $now);
        if (!$changed && ($rules === [] || $now - $this->cronReportedAt < self::CRON_REPORT_REANNOUNCE_SECONDS)) {
            return;
        }

        $rows = [];
        $snapshots = [];
        foreach ($rules as $rule) {
            $snapshots[] = new AgentCronRuleSnapshot($rule);
            $rows[] = new DaemonCronRuleReport(
                $rule->name,
                $rule->expression,
                $rule->lastFiredAt === null ? null : $rule->lastFiredAt * TimeConstants::MS_PER_SECOND,
            );
        }
        if ($rows === [] && $this->reportedCronRows === null) {
            $this->observedCronRules = $snapshots;
            return;
        }
        if (!Hilos::hasFeature(HilosFeature::DAEMON)) {
            $this->observedCronRules = $snapshots;
            return;
        }

        usort(
            $rows,
            static fn (DaemonCronRuleReport $left, DaemonCronRuleReport $right): int => strcmp($left->name, $right->name),
        );
        if ($rows != $this->reportedCronRows ||
            ($rows !== [] && $now - $this->cronReportedAt >= self::CRON_REPORT_REANNOUNCE_SECONDS)) {
            $this->sendToAgent(HilosSignalConstants::DAEMON_AGENT_CRON, new DaemonAgentCronSignalData($this->getId(), $rows));
            $this->reportedCronRows = $rows === [] ? null : $rows;
            $this->cronReportedAt = $now;
        }
        $this->observedCronRules = $snapshots;
    }

    /**
     * @internal Reads prepared state without calling cronRules() or searching the calendar.
     * @return float|null Epoch-second wake, including a short fallback, or null when the last observation had no rules
     */
    final public function getCronDeadline(): ?float
    {
        return $this->hasCronRulesHook() ? $this->cronDeadline : null;
    }

    /**
     * @internal Uses the existing publication clock; a withdrawal needs no periodic repair.
     * @return float|null Epoch-second repair deadline for a published non-empty report with Daemon enabled, else null
     */
    final public function getCronReportDeadline(): ?float
    {
        return $this->reportedCronRows !== null && Hilos::hasFeature(HilosFeature::DAEMON)
            ? $this->cronReportedAt + self::CRON_REPORT_REANNOUNCE_SECONDS
            : null;
    }

    /**
     * Arms the current rule of this name to fire at its next check, through {@see CronRule::fireOnNextCheck()}.
     * The rule is looked up in {@see cronRules()}, the set the Cron page shows, so a rule left out
     * of it is not armed.
     *
     * @internal Called by WorkerManager on the test:cron:fire path, never by application code.
     * @param string $ruleName Name of the rule to arm
     * @return CronRule|null The armed rule, or null when this agent holds no rule of that name
     */
    final public function armCronRuleForTest(string $ruleName): ?CronRule
    {
        foreach ($this->cronRules() as $rule) {
            if ($rule->name === $ruleName) {
                $rule->fireOnNextCheck();
                return $rule;
            }
        }

        return null;
    }

    /**
     * Mutates only the current registered instance; an old pause never follows a replacement rule.
     *
     * @internal Called by WorkerManager after its test-only environment gate.
     * @param string $ruleName Current rule to change
     * @param CronScheduleTestOperation $operation Pause mutation
     * @param string $pauseId Exact pause key
     * @throws CronException When the rule or the exact pause is absent
     */
    final public function changeCronScheduleForTest(string $ruleName, CronScheduleTestOperation $operation, string $pauseId): void
    {
        foreach ($this->cronRules() as $rule) {
            if ($rule->name !== $ruleName) {
                continue;
            }
            if ($operation === CronScheduleTestOperation::Pause) {
                $rule->pauseSchedule($pauseId);
            } else {
                try {
                    $rule->resumeSchedule($pauseId);
                } catch (CronException) {
                    throw new CronException("No pause {$pauseId}");
                }
            }
            Logger::info("Cron schedule {$operation->value} {$this->getId()}/{$ruleName}: pause {$pauseId}");
            return;
        }

        throw new CronException("Agent {$this->getId()} holds no cron rule {$ruleName}.");
    }

    /**
     * An agent checking its own CronRule in onTick() returns every rule it currently holds here.
     * A rule left out still runs, but cannot enter the node's Daemon picture. Rebuild or null the
     * property as usual; this hook reads the current set instead of manually registering changes.
     *
     * @return list<CronRule> Currently active rules
     */
    protected function cronRules(): array
    {
        return [];
    }

    /**
     * Called when agent is stopped.
     *
     * Must be implemented in child classes to handle cleanup.
     *
     * @throws HilosException Whatever the concrete agent's stop raises
     * @throws InvalidArgumentException Whatever the concrete agent's stop raises from SPL
     * @throws NativeLogicException When concrete agent cleanup rejects its item type
     */
    abstract public function onStop(): void;

    /**
     * Default implementation - no action when the cluster is ready for a protected operation.
     *
     * The initiator agent overrides this to run its destructive operation once the cluster has
     * frozen. Reaches this node over the daemon->worker ready relay driven by
     * {@see requestProtectedModeEnable()}; a no-op for agents that never request protected mode.
     *
     * @throws HilosException Whatever the concrete agent's protected operation raises
     * @throws InvalidArgumentException Whatever the concrete agent's protected operation raises from SPL
     */
    public function onProtectedModeReady(): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no action when a protected operation request is refused.
     *
     * The initiator agent overrides this to handle refusal of its protected operation.
     *
     * @param string $reason Human-readable operator-facing refusal message
     * @throws HilosException Whatever the concrete agent's refusal handling raises
     * @throws InvalidArgumentException Whatever the concrete agent's refusal handling raises from SPL
     */
    public function onProtectedModeRefused(string $reason): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no action when the node has finished re-reading a replaced database.
     *
     * The announcing agent overrides this to finish whatever it was doing around the swap: the
     * outcome says whether every other process confirmed, and names those that did not. Reaches
     * this node over the daemon->worker verdict relay driven by {@see requestDbReHydrate()}; a
     * no-op for agents that never replace a database.
     *
     * @param DbReHydrateOutcome $outcome Whether the barrier closed, and who is missing from it
     * @throws HilosException Whatever the concrete agent finishes the swap with
     * @throws InvalidArgumentException Whatever the concrete agent finishes the swap with from SPL
     */
    public function onDbReHydrateComplete(DbReHydrateOutcome $outcome): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no system signal handling
     *
     * Child classes can override this method.
     *
     * @param SignalDataInterface $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's system-signal handler raises
     */
    public function onSignalSystem(SignalDataInterface $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no handshake signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketHandshakeSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's handshake handler raises, a payload that fails validation among them
     */
    public function onSignalHandshake(WebSocketHandshakeSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no connection close signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketCloseSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's connection-close handler raises
     */
    public function onSignalConnectionClose(WebSocketCloseSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no page subscribe signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketPageSubscribeSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's page-subscribe handler raises
     */
    public function onSignalPageSubscribe(WebSocketPageSubscribeSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no page unsubscribe signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketPageUnsubscribeSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's page-unsubscribe handler raises
     */
    public function onSignalPageUnsubscribe(WebSocketPageUnsubscribeSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no page update subscription signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketPageUpdateSubscriptionSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's page-update-subscription handler raises
     */
    public function onSignalPageUpdateSubscription(WebSocketPageUpdateSubscriptionSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no group subscribe signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketGroupSubscribeSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's group-subscribe handler raises
     */
    public function onSignalGroupSubscribe(WebSocketGroupSubscribeSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no group unsubscribe signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketGroupUnsubscribeSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's group-unsubscribe handler raises
     */
    public function onSignalGroupUnsubscribe(WebSocketGroupUnsubscribeSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no group update subscription signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketGroupUpdateSubscriptionSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's group-update-subscription handler raises
     */
    public function onSignalGroupUpdateSubscription(WebSocketGroupUpdateSubscriptionSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no action signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketActionSignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's action handler raises
     */
    public function onSignalAction(WebSocketActionSignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Handle a client action this agent owns through AGENT_ACTIONS.
     *
     * The page-independent action seam: the dispatcher parses the declared payload DTO
     * and comes here instead of to a page, so a shell-level control (e.g. logout)
     * reaches the agent from any subscribed page or none. Default no-op; agents that
     * declare AGENT_ACTIONS override this and route by action name.
     *
     * A returned reply rides the action's success ack, the same way a page's does, and
     * so needs the client to have minted a request id; an untracked action that returns
     * one has nothing to correlate it to and the dispatcher drops it with a warning.
     *
     * @param string $acceptKey Acting connection accept key
     * @param string $action Owned action name from AGENT_ACTIONS
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Domain reply for a tracked action, or null when the action answers with nothing
     * @throws AgentUnknownActionException When the agent does not support the action
     * @throws HilosException Whatever the concrete agent's owned-action handler raises
     * @throws RandomException When a concrete agent's handler cannot draw from the CSPRNG
     */
    public function onAgentAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        // Default: do nothing
        return null;
    }

    /**
     * Runs this agent's handler for one action the dispatcher routed here.
     *
     * The action-host spelling of {@see self::onAgentAction()}: the dispatcher serves pages
     * and agents through one contract, and each names its own handler.
     *
     * @param string $acceptKey Acting connection accept key
     * @param string $action Owned action name from AGENT_ACTIONS
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Domain reply for a tracked action, or null when the action answers with nothing
     * @throws AgentUnknownActionException When the agent does not support the action
     * @throws HilosException Whatever the concrete agent's owned-action handler raises
     * @throws RandomException When a concrete agent's handler cannot draw from the CSPRNG
     */
    public function runAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        return $this->onAgentAction($acceptKey, $action, $dto);
    }

    /**
     * @return string Agent id, under which the action dispatcher logs this host
     */
    public function actionHostName(): string
    {
        return $this->getId();
    }

    /**
     * @return list<string> Action names of this agent the anti-abuse layer judges before they run
     */
    public function throttledActions(): array
    {
        return static::THROTTLED_ACTIONS;
    }

    /**
     * @return list<string> Action names of this agent that require an authenticated session
     */
    public function authActions(): array
    {
        return static::AUTH_ACTIONS;
    }

    /**
     * @return list<string> Action names of this agent a frozen person may still run
     */
    public function frozenExitActions(): array
    {
        return static::FROZEN_EXIT_ACTIONS;
    }

    /**
     * @return list<string> Action names of this agent that only read: open in every look-only state
     */
    public function readingActions(): array
    {
        return static::READING_ACTIONS;
    }

    /**
     * Empties the per-action slots before a handler of this agent runs.
     *
     * @param ?string $requestId Client-minted request id of this dispatch, or null when untracked
     */
    public function beginActionDispatch(?string $requestId = null): void
    {
        $this->actionReply()->beginDispatch($requestId);
    }

    /**
     * Ends the dispatch of one action, leaving no per-dispatch state readable behind it.
     *
     * Called by the dispatcher whichever way the action went - answered, deferred or thrown -
     * so that a frame built between dispatches cannot quote an answered request id.
     */
    public function endActionDispatch(): void
    {
        $this->actionReply()->endDispatch();
    }

    /**
     * Returns the request id of the action dispatch running right now.
     *
     * @return ?string Request id of the running dispatch, or null when the caller did not track it
     */
    public function currentActionRequestId(): ?string
    {
        return $this->actionReply()->requestId();
    }

    /**
     * Hands the answer to this action to whoever the handler passed the ending to.
     *
     * The one thing a handler may say about its own reply, and it is a negative: the
     * dispatcher must NOT ack, because an ack is on its way from another process and a
     * second one would tell the browser the command finished before it did. Narrow on
     * purpose - the reply node itself stays private, so a handler cannot compose an answer
     * of its own behind the dispatcher's back (HIL-622).
     */
    protected function deferActionReply(): void
    {
        $this->actionReply()->defer();
    }

    /**
     * Whether the handler that just ran handed the answer to another process.
     *
     * @return bool True when this agent owes no ack for the running action
     */
    public function actionReplyDeferred(): bool
    {
        return $this->actionReply()->isDeferred();
    }

    /**
     * Sends the framework action-success reply for a tracked action of this agent.
     *
     * @param string $acceptKey Accept key of the initiating connection
     * @param string $action Action name that committed
     * @param string $requestId Client-minted request id echoed back for correlation
     * @param ?ActionReplyDTO $reply Domain reply the handler returned, or null when it answered with nothing
     * @throws InvalidArgumentException When the action-success signal cannot be named
     */
    public function sendActionSuccess(
        string $acceptKey,
        string $action,
        string $requestId,
        ?ActionReplyDTO $reply = null,
    ): void {
        $this->actionReply()->sendSuccess($acceptKey, $action, $requestId, $reply);
    }

    /**
     * Sends the framework action-failure reply for a tracked action of this agent.
     *
     * @param string $acceptKey Accept key of the initiating connection
     * @param string $action Action name that failed
     * @param string $requestId Client-minted request id echoed back for correlation
     * @param string $reason Human-readable error message exposed to the client
     * @param ?string $errorCode Machine-readable error code, or null when unclassified
     * @param ?int $retryAfter Seconds the caller should wait before retrying, or null
     * @param ?string $errorType Class name of the failure the reason stands for, or null for anyone but an admin
     * @param ?string $errorDetail Original message of that failure, or null for anyone but an admin
     * @throws InvalidArgumentException When the action-error signal cannot be named
     */
    public function sendActionFail(
        string $acceptKey,
        string $action,
        string $requestId,
        string $reason,
        ?string $errorCode = null,
        ?int $retryAfter = null,
        ?string $errorType = null,
        ?string $errorDetail = null,
    ): void {
        $this->actionReply()->sendFail($acceptKey, $action, $requestId, $reason, $errorCode, $retryAfter, $errorType, $errorDetail);
    }

    /**
     * Sends the framework action-failure reply a raised exception is turned into.
     *
     * Unlike {@see AbstractAgent::sendActionFail()}, whose reason a handler wrote itself,
     * everything here is read off the exception behind the one gate on what a client may
     * see. An agent never proves the caller is an administrator, so it passes false.
     *
     * @param string $acceptKey Accept key of the initiating connection
     * @param string $action Action name that failed
     * @param string $requestId Client-minted request id echoed back for correlation
     * @param Throwable $e Failure the reply is built from
     * @param bool $detailAllowed Whether the caller is proven to be an administrator
     * @throws InvalidArgumentException When the action-error signal cannot be named
     */
    public function sendActionFailure(
        string $acceptKey,
        string $action,
        string $requestId,
        Throwable $e,
        bool $detailAllowed,
    ): void {
        $this->actionReply()->sendFailure($acceptKey, $action, $requestId, $e, $detailAllowed);
    }

    /**
     * Reports an untracked action's failure to the connection that sent it.
     *
     * Override only when the agent has a more specific user-facing error contract; a
     * tracked action never reaches here, its failure goes out as the correlated fail ack.
     *
     * @param string $acceptKey Acting connection accept key
     * @param string $action Action name that failed
     * @param ActionPayloadDTO $dto Parsed action payload (unused by the default contract)
     * @param Throwable $e Action failure exposed to the client
     * @throws InvalidArgumentException When the action-error signal cannot be named
     */
    public function onActionException(string $acceptKey, string $action, ActionPayloadDTO $dto, Throwable $e): void
    {
        $this->actionReply()->sendException($acceptKey, $action, $e);
    }

    /**
     * Default implementation - no binary frame signal handling
     *
     * Child classes can override this method.
     *
     * @param WebSocketFrameBinarySignalDTO $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's binary-frame handler raises
     */
    public function onSignalFrameBinary(WebSocketFrameBinarySignalDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no cron signal handling
     *
     * Child classes can override this method.
     *
     * @param SignalDataInterface $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's cron handler raises
     * @throws InvalidArgumentException Whatever the concrete agent's cron handler raises from SPL
     */
    public function onSignalCron(SignalDataInterface $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no agent-to-agent signal handling
     *
     * Child classes can override this method.
     * Use $data->data to access the inner payload (e.g. ModerationRequestSignalData).
     *
     * Alone among the onSignal*() handles, the third argument here names the SENDER and not
     * the kind of source it is: two agents of one type are told apart by it, so it can be
     * kept as a key of per-sender state. The nine neighbours still receive the kind.
     *
     * @param AgentSignalData $data Signal data (container with inner payload)
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When the handler is reached by a signal it does not know
     * @throws HilosException Whatever the concrete agent's agent-signal handler raises
     * @throws InvalidArgumentException When the handler cannot name the signal it answers with
     * @throws NativeLogicException When a project runtime item factory rejects a state row
     * @throws RandomException When a concrete agent's handler cannot draw from the CSPRNG
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no CLI command handling.
     *
     * Child classes override this to handle a command routed to the agent and
     * answer with replyToCommand().
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's command handler raises
     * @throws InvalidArgumentException When the handler cannot name its reply to the command
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Answers an HTTP request to an address this agent declares in {@see self::AGENT_HTTP_ROUTES}.
     *
     * The default refuses with 500 and says why in the journal: an address the agent declared
     * and does not answer would otherwise hold the browser until its own timeout. An agent that
     * declares an address overrides this and answers every request with
     * {@see self::replyToHttpRequest()}, on every path.
     *
     * @param HttpRequestDTO $data Request the master parked
     * @param string $source Signal source
     * @param string $name Signal name, the method and the path
     * @throws HilosException Whatever the concrete agent's HTTP handler raises
     * @throws InvalidArgumentException When the handler cannot name its reply to the request
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
        $this->logAgentError("Agent declares HTTP route {$name} and does not answer it");
        $this->replyToHttpRequest(HttpReplyDTO::refusal($data, HttpConstants::HTTP_INTERNAL_ERROR));
    }

    /**
     * Default implementation - no DB sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param DbSyncCreatedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's DB-create handler raises
     */
    public function onSignalDbSyncCreated(DbSyncCreatedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no DB sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param DbSyncUpdatedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's DB-update handler raises
     */
    public function onSignalDbSyncUpdated(DbSyncUpdatedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no DB sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param DbSyncDeletedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's DB-delete handler raises
     */
    public function onSignalDbSyncDeleted(DbSyncDeletedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no RT sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param RtSyncCreatedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's RT-create handler raises
     */
    public function onSignalRtSyncCreated(RtSyncCreatedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no RT sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param RtSyncUpdatedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's RT-update handler raises
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Default implementation - no RT sync signal handling
     *
     * Child classes can override these methods.
     *
     * @param RtSyncDeletedSignalData $data Signal data
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete agent's RT-delete handler raises
     */
    public function onSignalRtSyncDeleted(RtSyncDeletedSignalData $data, string $source, string $name): void
    {
        // Default: do nothing
    }

    /**
     * Decides the language and the region one tab shows and writes them on its connection row (HIL-109).
     *
     * The choice comes from {@see TabLanguageChoice::of()}: a guest's from the session row, a signed-in
     * person's from the account. The ladder decides from that choice, the reference, the tab's address, browser and
     * its country. A project without the I18N feature has no language to decide and writes nothing. The
     * row is written before the response leaves, and the master holds the response behind that write
     * ({@see WorkerManager::readsBehindRtWrites()}), so a reader of the row learns the language no later
     * than the browser does; a frame that restates the request, the country, the address and the
     * language the row holds leaves the row alone.
     *
     * What the browser asks for (HIL-2309) comes with the handshake frame, raw, for the one socket that
     * connected: that socket's ladder reads the header, and the list it names is written on its row
     * beside the language, in the same write. Every other socket the frame reaches - the handshake of a
     * new tab goes to every tab of the session ({@see HilosSessionConnections::acceptKeysForSessionFrame()})
     * - and every frame without a header read the list their own row remembers. A tab with no row
     * decides from the frame's list, or from none, and nothing is written.
     *
     * The country of the connection (HIL-2311) travels the same way: the handshake frame carries its
     * code for the one socket that connected, that socket's ladders take it and its row keeps it in the
     * same write, and every other socket and every frame without a country read the one their own row
     * remembers. A tab with no row decides with the frame's country, or with none.
     *
     * The address of the page (HIL-2313) travels the same way too: the handshake frame carries the raw
     * Origin of the one socket that connected, that socket's ladder takes the language declared for its
     * host ({@see LanguageAddresses::languageOfOrigin()}) and its row keeps that language in the same
     * write, and every other socket and every frame without an Origin read the one their own row
     * remembers. The row keeps the declared language, not the outcome: the ladder checks on every frame
     * whether it is available. A tab with no row decides with the frame's address, or with none.
     *
     * The handshake never fails over the language. Whatever Hilos exception the ladder raises is logged
     * under this agent and the tab is told null - the answer it also gets while the default language has
     * no row, which is a tab that came before the i18n library's start; a refused read of the reference
     * is named a refusal in the log, beside the line the refusal writes itself. A language write the
     * source's ordinary RT FIFO has no room for is logged too, and the row keeps what it held; the tab is
     * then told null rather than the decided language, which its browser would otherwise learn before a
     * reader of the row. Either way the next frame decides again. A read of the tab's row that fails is
     * handled as a failed ladder, and the row, whose request, country and address are then unknown, is not
     * written. A write this agent has no right to is the project's wiring error, not a language one, and
     * travels.
     *
     * @param string $acceptKey Accept key of the tab's connection
     * @param SessionStateSignalData $state Session state frame the response answers; its headers and its country belong to its
     *     initiator
     * @param ?LanguageChoice $choice The account or guest choice, or null when none was stored
     * @return ?TabLanguageDecision The tab's language, region and whether its address decided the language;
     *     null without the I18N feature, while the default
     *     language has no row, when the ladder or the read of the tab's row failed, or when the row could not take the write
     * @throws RtActionsCollectionNameNullException When the connections collection name is unavailable
     * @throws RtActionsStateCollectionNullException When the connections state collection is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When this agent does not own the connection row
     * @throws InvalidArgumentException When the queued RT-sync signal of the language write cannot be named
     * @throws HilosException Whatever the project's read of its own connection fields raises
     */
    private function settleTabLanguage(string $acceptKey, SessionStateSignalData $state, ?LanguageChoice $choice): ?TabLanguageDecision
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            return null;
        }

        $connections = Hilos::$rt?->sessionConnectionsRegistry();
        $row = null;
        $inputs = null;
        try {
            $row = $connections[$acceptKey] ?? null;
            // A complete input means every read of the row and of the declaration succeeded.
            $inputs = TabLadderInputs::fromRow($row)->overlaidBy($state, $acceptKey);
            $decision = TabLanguageLadder::resolve($choice, $inputs);
        } catch (WiringRefusal) {
            $this->logAgentError('The tab language could not be decided: a read of the language reference or of the tab\'s row was refused');
            $decision = null;
        } catch (HilosException $exception) {
            $this->logAgentError('The tab language could not be decided: ' . $exception->getMessage());
            $decision = null;
        }

        $actions = $connections?->actions;
        if ($row === null || $inputs === null || !$actions instanceof HilosSessionConnectionsActions) {
            return $decision;
        }
        try {
            $actions->setTabLanguage($acceptKey, $inputs, $decision?->tab->languageId, $decision?->tab->localeId);
        } catch (RtWriteBackpressureException $refusal) {
            $this->logAgentError('The tab language could not be written on its connection row: ' . $refusal->getMessage());

            return null;
        }

        return $decision;
    }

    /**
     * Keep an elapsed deadline when the tick crossed it: the following tick must check that minute.
     * Once a tick starts at or after it, its own check precedes a search strictly forward from that start.
     *
     * @param list<CronRule> $rules The one post-tick schedule observation
     * @param bool $changed Whether rule identity or observed values changed
     * @param float $tickStartedAt Epoch seconds immediately before the agent tick
     * @param float $now Epoch seconds after the agent tick
     * @throws EnvException When the project time zone cannot be read
     */
    private function prepareCronDeadline(array $rules, bool $changed, float $tickStartedAt, float $now): void
    {
        if ($rules === []) {
            $this->cronDeadline = null;
            $this->cronDeadlineFallback = false;
            $this->cronDeadlineBasis = null;
            $this->cronDeadlineEnv = null;
            $this->cronDeadlineZone = null;
            return;
        }

        $cachedDeadline = $this->cronDeadline;
        $this->cronDeadline = $now + self::DEFAULT_IDLE_SLEEP_SECONDS;
        $zone = Hilos::$env === null ? null : Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string();
        if ($changed || $this->cronDeadlineBasis === null || $this->cronDeadlineEnv !== Hilos::$env
            || $this->cronDeadlineZone !== $zone || $tickStartedAt < $this->cronDeadlineBasis
            || (!$this->cronDeadlineFallback && $cachedDeadline <= $tickStartedAt)) {
            $cachedDeadline = null;
            $fallback = $zone === null;
            foreach ($rules as $rule) {
                if ($fallback) {
                    break;
                }
                $nextRunAt = $rule::nextRunAfter($rule->expression, (int)floor($tickStartedAt));
                if ($nextRunAt === null) {
                    $fallback = true;
                    break;
                }
                $cachedDeadline = $cachedDeadline === null ? (float)$nextRunAt : min($cachedDeadline, $nextRunAt);
            }
            $this->cronDeadlineFallback = $fallback;
            $this->cronDeadlineBasis = $tickStartedAt;
            $this->cronDeadlineEnv = Hilos::$env;
            $this->cronDeadlineZone = $zone;
        }
        if (!$this->cronDeadlineFallback) {
            $this->cronDeadline = $cachedDeadline;
        }
    }

    /**
     * Returns this agent's reply node, building it on first use.
     *
     * @return ActionReply Node that answers this agent's actions
     */
    private function actionReply(): ActionReply
    {
        return $this->actionReply ??= new ActionReply($this);
    }
}
