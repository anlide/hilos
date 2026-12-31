<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Context;

use Closure;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\Exception\FeatureRuntimeOverwrittenException;
use Hilos\Core\Feature\FeatureDefinition;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCloneException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\Exception\Rt\StateItemNotFoundException;
use Hilos\Runtime\RtMembershipVersion;
use Hilos\Runtime\State\Collection\HilosClusterNodes as StateHilosClusterNodes;
use Hilos\Runtime\State\Collection\HilosConnections;
use Hilos\Runtime\State\Collection\HilosProbeFleetStatuses as StateHilosProbeFleetStatuses;
use Hilos\Runtime\State\Collection\HilosProbeNotes as StateHilosProbeNotes;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Collection\HilosSessionRotations as StateHilosSessionRotations;
use Hilos\Runtime\State\Collection\HilosSessionToastStacks as StateHilosSessionToastStacks;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\AdminViewModeRuntime as StateAdminViewModeRuntime;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\HilosProbeFleetStatus as StateHilosProbeFleetStatus;
use Hilos\Runtime\State\Item\HilosProbeNote as StateHilosProbeNote;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\State\Item\TableLagRuntime as StateTableLagRuntime;
use Hilos\Runtime\State\Item\TableRefusalRuntime as StateTableRefusalRuntime;
use Hilos\Runtime\View\Actions\Collection\HilosClusterNodesActions;
use Hilos\Runtime\View\Actions\Collection\HilosProbeFleetStatusesActions;
use Hilos\Runtime\View\Actions\Collection\HilosProbeNotesActions;
use Hilos\Runtime\View\Actions\Collection\HilosSessionRotationsActions;
use Hilos\Runtime\View\Actions\Collection\HilosSessionToastStacksActions;
use Hilos\Runtime\View\Actions\Collection\RtActions;
use Hilos\Runtime\View\Actions\Item\AdminViewModeRuntimeActions;
use Hilos\Runtime\View\Actions\Item\BackupRuntimeActions;
use Hilos\Runtime\View\Actions\Item\HilosProbeFleetStatusActions;
use Hilos\Runtime\View\Actions\Item\HilosProbeNoteActions;
use Hilos\Runtime\View\Actions\Item\ProtectedModeRuntimeActions;
use Hilos\Runtime\View\Actions\Item\RestoreRuntimeActions;
use Hilos\Runtime\View\Actions\Item\RtActions as RtItemActions;
use Hilos\Runtime\View\Actions\Item\TableLagRuntimeActions;
use Hilos\Runtime\View\Actions\Item\TableRefusalRuntimeActions;
use Hilos\Runtime\View\Collection\AuthAttempts;
use Hilos\Runtime\View\Collection\BackupHistories;
use Hilos\Runtime\View\Collection\HilosClusterNodes;
use Hilos\Runtime\View\Collection\HilosCodeSendAttempts;
use Hilos\Runtime\View\Collection\HilosOAuthTrips;
use Hilos\Runtime\View\Collection\HilosProbeFleetStatuses;
use Hilos\Runtime\View\Collection\HilosModerationChecks;
use Hilos\Runtime\View\Collection\HilosProfileFlows;
use Hilos\Runtime\View\Collection\HilosProfileNameChanges;
use Hilos\Runtime\View\Collection\HilosProbeNotes;
use Hilos\Runtime\View\Collection\HilosPresenceSource;
use Hilos\Runtime\View\Collection\HilosConnections as ViewHilosConnections;
use Hilos\Runtime\View\Collection\HilosSessionConnections as ViewHilosSessionConnections;
use Hilos\Runtime\View\Collection\HilosSessionRotations;
use Hilos\Runtime\View\Collection\HilosSessionToastStacks;
use Hilos\Runtime\View\Collection\HilosStatusComponents;
use Hilos\Runtime\View\Collection\HilosStatusMaintenance;
use Hilos\Runtime\View\Collection\HilosUploads;
use Hilos\Runtime\View\Collection\HilosUsedStringGroups;
use Hilos\Runtime\View\Collection\RecoveryWaiters;
use Hilos\Runtime\View\Collection\RegistrationWaiters;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Item\BackupRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Runtime\View\Item\TableLagRuntime;
use Hilos\Runtime\View\Item\TableRefusalRuntime;
use Hilos\TruthSource\RtTruthSourceRegistry;

/**
 * RtContext - runtime context (transient application data).
 *
 * Manages state collections and their runtime view wrappers.
 * Runtime data is transient - it lives only in memory for the process lifetime.
 *
 * @property-read BackupHistories $hilosBackupHistories Stored-backup index, mounted for a project that declares HilosFeature::BACKUP
 * @property-read HilosClusterNodes $hilosClusterNodes Cluster as this node's master sees it, mounted for every project
 * @property-read HilosProbeFleetStatuses $hilosProbeFleetStatuses Cluster probe fleet statuses, one row per member, mounted for every project
 * @property-read HilosProbeNotes $hilosProbeNotes Notes of the cluster set probe, cut into sets by node, mounted for every project
 * @property-read HilosSessionRotations $hilosSessionRotations Pending login token rotations, mounted for every project
 * @property-read HilosSessionToastStacks $hilosSessionToastStacks Toasts a browser session is being shown, mounted for every project
 * @property-read RegistrationWaiters $hilosRegistrationWaiters Browser sessions parked on a pending registration, mounted for every project
 * @property-read RecoveryWaiters $hilosRecoveryWaiters Browser sessions parked on a pending password recovery, mounted for every project
 * @property-read HilosCodeSendAttempts $hilosCodeSendAttempts Per-session code send attempts, mounted for a project that declares HilosFeature::AUTH
 * @property-read HilosOAuthTrips $hilosOAuthTrips Provider sign-ins tabs are waiting on, mounted for a project that declares HilosFeature::AUTH
 * @property-read HilosProfileFlows $hilosProfileFlows Profile windows half-way through, mounted for a project that declares HilosFeature::AUTH
 * @property-read HilosProfileNameChanges $hilosProfileNameChanges Session name-change attempts,
 *     mounted for a project that declares HilosFeature::AUTH
 * @property-read AuthAttempts $hilosAuthAttempts Sign-in attempt counters, mounted for a project that declares HilosFeature::AUTH_THROTTLE
 * @property-read HilosUploads $hilosUploads Files connections are sending or have sent, mounted for a project that declares HilosFeature::UPLOADS
 * @property-read HilosModerationChecks $hilosModerationChecks Checks connections are waiting on, mounted for MODERATION
 * @property-read HilosStatusComponents $hilosStatusComponents Current component counts, mounted only for STATUS
 * @property-read HilosStatusMaintenance $hilosStatusMaintenance Current maintenance facts, mounted only for STATUS
 * @property-read HilosUsedStringGroups $hilosUsedStringGroups Translation groups used since startup, mounted only for I18N
 * @property-read ?BackupRuntime $hilosBackupRuntime Backup subsystem runtime singleton, or null when unmounted
 * @property-read ?RestoreRuntime $hilosRestoreRuntime Restore run runtime singleton, or null when unmounted
 * @property-read ?ProtectedModeRuntime $hilosProtectedModeRuntime Protected mode runtime singleton, or null when unmounted
 * @property-read ?TableLagRuntime $hilosTableLagRuntime Test-only table lag singleton, or null when unmounted
 * @property-read ?TableRefusalRuntime $hilosTableRefusalRuntime Test-only table refusal singleton, or null when unmounted
 * @property-read ?AdminViewModeRuntime $hilosAdminViewModeRuntime Admin view mode of this node, or null when unmounted
 */
abstract class RtContext
{
    /** @var array<string, RtStates> Map of collection name to state collection */
    protected array $_stateCollections = [];

    /** @var array<string, RtCollection> Map of collection name to runtime view collection */
    protected array $_rtCollections = [];

    /**
     * Context item aliases registered by child contexts before setRepresentItem().
     *
     * Resolvers return a backing state row for the current execution context, or
     * null when the alias has no item available. They must not return view items
     * or raw arrays.
     *
     * @var array<string, RtState|Closure(): ?RtState>
     */
    protected array $_stateItems = [];

    /**
     * Context item view representations registered by setRepresentItem().
     *
     * The parent runtime collection is inferred from the resolved state row when
     * it belongs to a represented state collection. This keeps single-item
     * aliases usable for collection-backed rows and for future standalone items.
     *
     * @var array<string, array{
     *     itemClass: class-string<RtItem>,
     *     itemActionsClass: ?class-string<RtItemActions>
     * }>
     */
    protected array $_rtItems = [];

    /**
     * Framework-owned state collections, keyed by name, with the feature that mounted each.
     *
     * @var array<string, array{feature: ?HilosFeature, state: RtStates}>
     */
    private array $_featureCollections = [];

    /**
     * Framework-owned state rows, keyed by alias, with the feature that mounted each.
     *
     * @var array<string, array{feature: ?HilosFeature, state: RtState}>
     */
    private array $_featureItems = [];

    /** @var ?HilosFeature Feature whose mount() is running, null while the framework mounts its own */
    private ?HilosFeature $_mountingFeature = null;

    /** Process-local registry incarnation; a same-object remount must still invalidate a retained read. */
    private int $snapshotMountRevision = 0;

    /** @var ?Closure(): void One process-local master cue; never applies a domain effect inline */
    private ?Closure $protectedModeWake = null;

    /**
     * Creates runtime context.
     *
     * Called from facade createRuntime().
     */
    public function __construct()
    {
        $this->representFrameworkItems();
    }

    /**
     * Declares the view representation of the framework-owned runtime singletons.
     *
     * The framework owns both rows and every caller that reads them, so it declares how
     * they are seen; the project decides only whether the backing row is mounted at all.
     * That is why the representation is written straight into {@see self::$_rtItems}
     * instead of going through {@see self::setRepresentItem()}: that method demands an
     * already-mounted state row, while here the alias must exist even when nothing is
     * mounted — a registered alias with no row resolves to null, which is exactly what
     * {@see self::getStateItem()} used to return, whereas an unregistered one would throw
     * {@see RtCollectionNotFoundException} at every reader of an optional subsystem.
     */
    private function representFrameworkItems(): void
    {
        $this->_rtItems[StateBackupRuntime::RT_ITEM] = [
            'itemClass' => BackupRuntime::class,
            'itemActionsClass' => BackupRuntimeActions::class,
        ];
        $this->_rtItems[StateRestoreRuntime::RT_ITEM] = [
            'itemClass' => RestoreRuntime::class,
            'itemActionsClass' => RestoreRuntimeActions::class,
        ];
        $this->_rtItems[StateProtectedModeRuntime::RT_ITEM] = [
            'itemClass' => ProtectedModeRuntime::class,
            'itemActionsClass' => ProtectedModeRuntimeActions::class,
        ];
        $this->_rtItems[StateTableLagRuntime::RT_ITEM] = [
            'itemClass' => TableLagRuntime::class,
            'itemActionsClass' => TableLagRuntimeActions::class,
        ];
        $this->_rtItems[StateTableRefusalRuntime::RT_ITEM] = [
            'itemClass' => TableRefusalRuntime::class,
            'itemActionsClass' => TableRefusalRuntimeActions::class,
        ];
        $this->_rtItems[StateAdminViewModeRuntime::RT_ITEM] = [
            'itemClass' => AdminViewModeRuntime::class,
            'itemActionsClass' => AdminViewModeRuntimeActions::class,
        ];
    }

    /**
     * Prevents cloning (runtime context holds references).
     *
     * @throws RtCloneException Always, cloning not allowed
     */
    public function __clone(): void
    {
        throw new RtCloneException('Runtime context cannot be cloned');
    }

    /**
     * Configure state collections and runtime view representations.
     *
     * Called from facade init() after createRuntime().
     *
     * @throws HilosException Whatever the project's wiring of its collections raises
     */
    abstract public function configure(): void;

    /**
     * Mounts the runtime state the framework owns: the always-on rows and the declared features.
     *
     * Called from facade init() right BEFORE {@see self::configure()}, so the project builds its
     * own state on top of a context that already carries what it declared. Mounting first and
     * checking afterwards ({@see self::assertFeatureRuntimeIntact()}) is what makes the
     * declaration the only switch: a project cannot forget a row of a feature it declared, and
     * cannot quietly replace one either - the check names the key and the line to delete.
     *
     * Nine of these are mounted unconditionally and before any feature, because none is an
     * opt-in surface. The protected mode singleton is there because a node freezing itself for
     * a destructive operation is a data-integrity guarantee: every project that can run such an
     * operation must be able to freeze. The session rotations are there because the login token
     * rotation (HIL-582) is a security guarantee of the session seam, and sessions are not a
     * declared feature at all - a project carries them by standing its connections on the
     * session stage, which is only known after {@see self::configure()} has run, too late to
     * mount from. In a project without sessions the collection is inert: nothing registers a
     * truth source for it, so nothing can write it, and the handshake finds no row and serves
     * the ordinary cookie rule. The session toast stacks (HIL-768) are there for the same reason
     * as the rotations and are inert in the same way: what a browser is being shown is decided by
     * the session in RT, and a session is not something a project declares.
     * The cluster nodes (HIL-337) are there because clustering is a
     * mode a node is started in and not a feature a project declares: anyone addressing work at
     * the node that owns something needs the roster, and on a standalone install the master
     * publishes itself into it, so the reader never grows a branch for the single-node case.
     * The table lag (HIL-1020) is there because it is a test lever over the framework's own
     * browser tables, which any project may draw, and it is inert on production: only the master
     * writes it, in answer to a `test:` command the command socket refuses there.
     * The table refusal (HIL-1131) is there for the same reason and is inert in the same way: it
     * is the test lever that makes the windows of one of those tables fail to build.
     * The admin view mode (HIL-1249) is there because it is a mark of the node, not a feature a
     * project declares: only the master writes it - at its start and by the stand's lever - and
     * the workers read it. It is inert (false) while the mode is off.
     * The probe fleet statuses and the probe notes (HIL-1211) are there for the reason the table
     * lag is: they are the test levers of the framework's cluster probe agents, which any project
     * may list for its cluster stand, and they are silent until a probe writes - and a probe
     * starts only on a clustered node of a non-production environment. Unlike the rest they are
     * mounted without the framework's reader interest ({@see self::mountClaimedCollection()}):
     * nothing but a probe reads them.
     *
     * A project whose createRuntime() returns null has no context to mount into; declaring a
     * feature that brings runtime state there is refused by the facade instead, since there is
     * nothing here to refuse it with.
     *
     * @param list<FeatureDefinition> $definitions Definitions of the features the project declared
     * @throws StateCollectionNotFoundException When a definition represents a collection it did not mount
     */
    final public function mountFeatureRuntime(array $definitions): void
    {
        $this->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());
        $this->mountFeatureItem(StateTableLagRuntime::RT_ITEM, StateTableLagRuntime::create());
        $this->mountFeatureItem(StateTableRefusalRuntime::RT_ITEM, StateTableRefusalRuntime::create());
        $this->mountFeatureItem(StateAdminViewModeRuntime::RT_ITEM, StateAdminViewModeRuntime::create());
        $this->mountFeatureCollection(StateHilosSessionRotation::RT_COLLECTION, StateHilosSessionRotations::init());
        $this->setRepresent(
            StateHilosSessionRotation::RT_COLLECTION,
            HilosSessionRotations::class,
            HilosSessionRotationsActions::class,
        );
        $this->mountFeatureCollection(
            StateHilosSessionToastStack::RT_COLLECTION,
            StateHilosSessionToastStacks::init(),
        );
        $this->setRepresent(
            StateHilosSessionToastStack::RT_COLLECTION,
            HilosSessionToastStacks::class,
            HilosSessionToastStacksActions::class,
        );
        $this->mountFeatureCollection(StateHilosClusterNode::RT_COLLECTION, StateHilosClusterNodes::init());
        $this->setRepresent(
            StateHilosClusterNode::RT_COLLECTION,
            HilosClusterNodes::class,
            HilosClusterNodesActions::class,
        );
        $this->mountClaimedCollection(StateHilosProbeFleetStatus::RT_COLLECTION, StateHilosProbeFleetStatuses::init());
        $this->setRepresent(
            StateHilosProbeFleetStatus::RT_COLLECTION,
            HilosProbeFleetStatuses::class,
            HilosProbeFleetStatusesActions::class,
            HilosProbeFleetStatusActions::class,
        );
        $this->mountClaimedCollection(StateHilosProbeNote::RT_COLLECTION, StateHilosProbeNotes::init());
        $this->setRepresent(
            StateHilosProbeNote::RT_COLLECTION,
            HilosProbeNotes::class,
            HilosProbeNotesActions::class,
            HilosProbeNoteActions::class,
        );

        foreach ($definitions as $definition) {
            $this->_mountingFeature = $definition->feature();
            $definition->mount($this);
        }

        $this->_mountingFeature = null;
    }

    /**
     * Fails when the project replaced runtime state the framework mounted for it.
     *
     * Called from facade init() right after {@see self::configure()}. Identity is what is
     * compared, not presence: a project that re-mounts a feature's key gets a second, empty
     * collection under the same name, and every reader that already holds the first one - the
     * agent that fills it, the page that syncs it - keeps writing into state nobody reads.
     * That failure is invisible at runtime, so it is turned into a refusal to start.
     *
     * @throws FeatureRuntimeOverwrittenException When a framework-owned runtime key was replaced or dropped
     */
    final public function assertFeatureRuntimeIntact(): void
    {
        $errors = [];
        foreach ($this->_featureCollections as $name => $mounted) {
            if (($this->_stateCollections[$name] ?? null) !== $mounted['state']) {
                $errors[] = "state collection {$name} is " . $this->ownerLabel($mounted['feature']);
            }
        }

        foreach ($this->_featureItems as $alias => $mounted) {
            if (($this->_stateItems[$alias] ?? null) !== $mounted['state']) {
                $errors[] = "state item {$alias} is " . $this->ownerLabel($mounted['feature']);
            }
        }

        if ($errors !== []) {
            throw FeatureRuntimeOverwrittenException::forErrors(static::class, $errors);
        }
    }

    /**
     * Mounts a framework-owned state collection for a declared feature.
     *
     * The only caller is {@see FeatureDefinition::mount()}: a feature owns its rows, and the
     * context owns the maps they live in, so the definition hands the collection over instead
     * of reaching into the context. A project never calls this - it registers its own state in
     * {@see self::configure()}, and a key that belongs to a feature is refused there.
     *
     * The mount is also the framework's declaration that it reads the collection here. It is the
     * one collection kind whose readers are the same in every process - the handshake, the
     * throttle, the waiters all live wherever the framework does - so there is no later moment
     * at which the interest could be raised more precisely, and a feature row that only some
     * processes held would be a row the framework cannot rely on.
     *
     * @param string $name Collection name owned by the feature
     * @param RtStates $collection State collection instance to mount
     */
    final public function mountFeatureCollection(string $name, RtStates $collection): void
    {
        $this->snapshotMountRevision++;
        RtMembershipVersion::advance($this);
        $this->_stateCollections[$name] = $collection;
        $this->_featureCollections[$name] = ['feature' => $this->_mountingFeature, 'state' => $collection];
        SourceInterestRegistry::register(
            SourceChange::KIND_RT,
            $name,
            SourceConsumer::feature($this->_mountingFeature?->value ?? $name),
        );
    }

    /**
     * Mounts a framework-owned state collection whose only readers are the agents that claim it.
     *
     * The framework mounts it so no project has to, and guards it as it guards the rest
     * ({@see self::assertFeatureRuntimeIntact()}), but it is not the framework's to read: unlike
     * {@see self::mountFeatureCollection()}, the mount declares no reader interest. The cluster
     * probe collections are the case (HIL-1211) - nothing but a probe reads them, and a probe's
     * claim is its own reader interest (HIL-750). A mount that read them would put every process
     * of every node on the address list of every fleet write: a hop per write, forever, on
     * nodes that run no probe at all, which the cluster stand's replication scenario asserts
     * against (HIL-717).
     *
     * @param string $name Collection name owned by the framework
     * @param RtStates $collection State collection instance to mount
     */
    private function mountClaimedCollection(string $name, RtStates $collection): void
    {
        $this->snapshotMountRevision++;
        RtMembershipVersion::advance($this);
        $this->_stateCollections[$name] = $collection;
        $this->_featureCollections[$name] = ['feature' => null, 'state' => $collection];
    }

    /**
     * Declares what this process holds because it mounted it, rather than because somebody asked.
     *
     * Called once per process right after {@see self::configure()}, and the counterpart of the
     * declaration {@see self::mountFeatureCollection()} makes at its own mount. Two things are
     * held that way, and both would otherwise be addressed to nobody (HIL-717).
     *
     * A mounted runtime ITEM is a singleton, and a singleton is held wherever it is mounted:
     * there is no reader map for it to be narrowed by, and the freeze switch, the backup runtime
     * and the project's own context row are read by whatever happens to be running. Declared
     * here rather than in {@see self::mountFeatureItem()} because a project mounts its aliases
     * straight into the map, and this is the one place that sees the framework's and the
     * project's together. A resolver closure is not a mount of a row and is skipped - what it
     * returns belongs to a collection, which answers for itself.
     *
     * The connections COLLECTION is held everywhere for a different reason: its key belongs to
     * the project while its readers are the framework's own, and they run everywhere - the
     * session host resolves a token by accept key, a library command finds the connection that
     * is acting, an agent asks which session a frame arrived on. None of that is named by a
     * page's topology or by an agent's {@see AbstractAgent::READS_RT}, so without this a
     * monopolistic worker held no connections at all and answered every one of those questions
     * with "not found".
     */
    final public function declareProcessWideReads(): void
    {
        foreach ($this->_stateItems as $alias => $item) {
            if ($item instanceof RtState) {
                $this->declareHeldHere((string)$alias);
            }
        }

        foreach ($this->_stateCollections as $name => $collection) {
            if ($collection instanceof HilosConnections) {
                $this->declareHeldHere((string)$name);
            }
        }
    }

    /**
     * Registers the process itself as a reader of one runtime key, for the life of the process.
     *
     * The interest is never given back, and that is what it is for: a collection loses its copy
     * when its last reader lets go, and these are the ones that must survive every agent and
     * every page that comes and goes here (HIL-664).
     *
     * @param string $name Runtime collection key or item alias mounted here
     */
    private function declareHeldHere(string $name): void
    {
        SourceInterestRegistry::register(SourceChange::KIND_RT, $name, SourceConsumer::feature($name));
    }

    /**
     * Mounts a framework-owned singleton state row for a declared feature.
     *
     * The view representation of framework singletons is declared once in
     * {@see self::representFrameworkItems()} and does not depend on the mount, so a feature
     * only supplies the backing row; an unmounted row still resolves to null for its readers.
     *
     * @param string $name Item alias owned by the feature
     * @param RtState $item State row instance to mount
     */
    final public function mountFeatureItem(string $name, RtState $item): void
    {
        $this->snapshotMountRevision++;
        RtMembershipVersion::advance($this);
        $this->_stateItems[$name] = $item;
        $this->_featureItems[$name] = ['feature' => $this->_mountingFeature, 'state' => $item];
        if ($name === StateProtectedModeRuntime::RT_ITEM) {
            Hilos::$ac?->invalidateProtectedMode();
            $this->noteProtectedModeChanged();
        }
    }

    /** @param Closure(): void $wake Master's readiness cue, without inline publication */
    final public function setProtectedModeWake(Closure $wake): void
    {
        $this->protectedModeWake = $wake;
    }

    /** @param Closure(): void $wake Exact departing binding; a replacement survives */
    final public function removeProtectedModeWake(Closure $wake): void
    {
        if ($this->protectedModeWake === $wake) {
            $this->protectedModeWake = null;
        }
    }

    /** Cues the local master before a potentially partial or refused source write. */
    final public function noteProtectedModeChanged(): void
    {
        $this->protectedModeWake?->__invoke();
    }

    /**
     * Names who owns a framework-mounted runtime key, and what to do about it.
     *
     * @param ?HilosFeature $feature Feature that mounted the key, or null when the framework did
     * @return string Owner sentence for the overwrite error
     */
    private function ownerLabel(?HilosFeature $feature): string
    {
        $owner = $feature === null
            ? 'mounted by the framework for every project'
            : 'mounted by the framework for HilosFeature::' . $feature->name . ' declared in ' . Hilos::appClass() . '::FEATURES';

        return $owner . '; remove the line that mounts it from ' . static::class . '::configure()';
    }

    /**
     * Returns the mounted runtime collection that reports user presence, when there is one.
     *
     * At runtime the framework never asks this: the users table is bound to its presence source
     * by name, and the project's table says which name. The question with no name in it belongs
     * to the activation check - HilosFeature::HILOS_USERS requires a presence source, and the
     * only way to ask whether the project has one at all is to ask the context, since the key it
     * lives under is the project's own choice.
     *
     * @return ?HilosPresenceSource First represented collection reporting presence, or null when none does
     */
    final public function presenceSource(): ?HilosPresenceSource
    {
        foreach ($this->_rtCollections as $collection) {
            if ($collection instanceof HilosPresenceSource) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Returns the mounted state collection of WebSocket connections, when there is one.
     *
     * The mirror of {@see presenceSource()} one layer down: a framework seam that needs the
     * connection rows themselves, not a presence summary, runs inside the framework where the
     * project's collection key is unknown. A project whose connections do not extend the
     * framework base - or which keeps no connections at all - answers null.
     *
     * @return ?HilosConnections First mounted collection of framework-based connections, or null when none is
     */
    final public function connectionsSource(): ?HilosConnections
    {
        foreach ($this->_stateCollections as $collection) {
            if ($collection instanceof HilosConnections) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Returns the represented collection of WebSocket connections, when there is one.
     *
     * The write-side twin of {@see connectionsSource()}, and the presence-stage counterpart of
     * {@see sessionConnectionsRegistry()}: a framework seam that has to CHANGE a connection row
     * takes this, because a write outside the represented collection's actions lands in a single
     * worker and is never synced. Standing on the presence stage is enough for it - striking out
     * a row whose socket is gone (HIL-664) needs no session token, so a project that carries no
     * browser sessions reconciles exactly like one that does.
     *
     * A project that mounted no connections, or mounted them without representing them, answers
     * null - and the seam then has no row to strike, the same nothing-to-do the empty node has.
     *
     * @return ?ViewHilosConnections First represented collection of framework-based connections, or null
     */
    final public function connectionsRegistry(): ?ViewHilosConnections
    {
        foreach ($this->_rtCollections as $collection) {
            if ($collection instanceof ViewHilosConnections) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Returns the mounted state collection of session-carrying connections, when there is one.
     *
     * The same question one stage up (HIL-509): a seam that reads the session token asks for the
     * stage that has one, so a project standing on the presence stage answers null here while
     * still answering {@see connectionsSource()}. That is how the session carry-over (HIL-479)
     * finds the tokens it photographs, and why a project without sessions has nothing to carry
     * rather than an activation error to report.
     *
     * @return ?HilosSessionConnections First mounted collection of session-stage connections, or null when none is
     */
    final public function sessionConnectionsSource(): ?HilosSessionConnections
    {
        foreach ($this->_stateCollections as $collection) {
            if ($collection instanceof HilosSessionConnections) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Returns the represented collection of session-carrying connections, when there is one.
     *
     * The write-side twin of {@see sessionConnectionsSource()} (HIL-582). A framework seam
     * that only reads the rows takes the state collection; one that has to CHANGE a row takes
     * this, because a write outside the represented collection's actions lands in a single
     * worker and is never synced. The login rotation is such a seam: it re-points the
     * initiating connection onto the token its session was renamed to.
     *
     * A project standing on the presence stage, or one that mounted its connections without
     * representing them, answers null - and the seam then has no row to move, which is the
     * same nothing-to-do a project without sessions has.
     *
     * @return ?ViewHilosSessionConnections First represented collection of session-stage connections, or null
     */
    final public function sessionConnectionsRegistry(): ?ViewHilosSessionConnections
    {
        foreach ($this->_rtCollections as $collection) {
            if ($collection instanceof ViewHilosSessionConnections) {
                return $collection;
            }
        }

        return null;
    }

    /**
     * Set representation for state collection.
     *
     * @param string $name Collection name
     * @param class-string<RtCollection> $rtCollectionClass RtCollection class name
     * @param ?class-string<RtActions> $actionsClass RtActions class name (optional)
     * @param ?class-string<RtItemActions> $itemActionsClass Per-item RtActions class (optional)
     * @throws StateCollectionNotFoundException When state collection not found
     */
    public function setRepresent(
        string $name,
        string $rtCollectionClass,
        ?string $actionsClass = null,
        ?string $itemActionsClass = null,
    ): void {
        $stateCollection = $this->_stateCollections[$name]
            ?? throw new StateCollectionNotFoundException(
                "State collection [{$name}] not found in _stateCollections. Create it before calling setRepresent()."
            );

        if (is_subclass_of($rtCollectionClass, RtCollection::class)) {
            $rtCollection = $rtCollectionClass::init();
            $rtCollection->setStateCollection($stateCollection);
            $rtCollection->setCollectionName($name);
            if ($actionsClass !== null) {
                $rtCollection->setActionsClass($actionsClass);
            }
            if ($itemActionsClass !== null) {
                $rtCollection->setItemActionsClass($itemActionsClass);
            }
            $this->_rtCollections[$name] = $rtCollection;
        }
    }

    /**
     * Set representation for one registered state item alias.
     *
     * If the resolved state row belongs to a represented runtime collection,
     * the created item is attached to that collection so item actions can use
     * the normal truth-source, sync, remove, and cache contracts.
     *
     * @param string $name Context item alias exposed via magic getter
     * @param class-string<RtItem> $rtItemClass RtItem class name
     * @param ?class-string<RtItemActions> $itemActionsClass Per-item RtActions class
     * @throws StateItemNotFoundException When state item alias is not registered
     */
    public function setRepresentItem(
        string $name,
        string $rtItemClass,
        ?string $itemActionsClass = null,
    ): void {
        if (!array_key_exists($name, $this->_stateItems)) {
            throw new StateItemNotFoundException(
                "State item [{$name}] not found in _stateItems. Create it before calling setRepresentItem()."
            );
        }

        $this->_rtItems[$name] = [
            'itemClass' => $rtItemClass,
            'itemActionsClass' => $itemActionsClass,
        ];
    }

    /**
     * Get state collection by name.
     *
     * @param string $name Collection name
     * @return ?RtStates State collection or null if not found
     */
    public function getStateCollection(string $name): ?RtStates
    {
        return $this->_stateCollections[$name] ?? null;
    }

    /**
     * Get runtime view collection by name.
     *
     * The registry of views has no way in from outside otherwise: {@see self::__get()} raises on
     * a name it does not know, which is right for application code reading a source it believes
     * in and wrong for a subscriber asking whether a view exists at all.
     *
     * @param string $name Collection name
     * @return ?RtCollection Runtime view collection, or null when no view is mounted under that name
     */
    public function getRtCollection(string $name): ?RtCollection
    {
        return $this->_rtCollections[$name] ?? null;
    }

    /**
     * Tells every mounted state collection the name it is mounted under.
     *
     * Called from facade init() after {@see self::configure()}, because there is no single point
     * of registration to hang it on: the framework mounts its own through
     * {@see self::mountFeatureCollection()}, while a project writes into
     * {@see self::$_stateCollections} directly. A walk over the finished registry catches both.
     *
     * The name is what lets a store announce its own membership changes; a store that never
     * learns it stays silent, which is what an unmounted collection should be.
     */
    final public function bindStateCollectionNames(): void
    {
        $this->snapshotMountRevision++;
        RtMembershipVersion::advance($this);
        foreach ($this->_stateCollections as $name => $stateCollection) {
            $stateCollection->setCollectionName($name);
        }
    }

    /** @return int Registry incarnation for finite reads, independent of ordinary row membership and values */
    final public function snapshotMountRevision(): int
    {
        return $this->snapshotMountRevision;
    }

    /**
     * Names every runtime collection this context mounts, replicas of other nodes' included.
     *
     * For a caller that has to walk what is mounted rather than ask about a key it already
     * knows - the cluster inspect command is the one, and most of what it reports is collections
     * this node does not own, so no ownership list could stand in for this. Names only: what the
     * rows are is a question for the state itself, and answering it here would hand a backing
     * store outward, which is the very thing the RT-STATE-REACH guard refuses.
     *
     * Item aliases are left out. A standalone item is runtime state under a key of its own, but
     * it is one row rather than a collection, and reporting it beside collections would describe
     * a shape no caller here can act on.
     *
     * @return list<string> Keys of the mounted runtime collections, in mount order
     */
    final public function collectionKeys(): array
    {
        return array_map(strval(...), array_keys($this->_stateCollections));
    }

    /**
     * Reports whether a name is a runtime source this context mounts - a represented collection
     * or a declared item alias, the two things {@see self::__get()} can answer with.
     *
     * Its own predicate rather than one of the two that nearly fit: {@see self::__isset()}
     * answers false for an item alias that merely does not resolve outside a subscription, which
     * would read as a missing mount, and {@see self::getStateCollection()} does not see aliases
     * at all. What is asked here is what the project mounted, not what the current execution
     * context can reach.
     *
     * @param string $name Collection or item alias name
     * @return bool True when the name is a represented collection or a declared item alias
     */
    public function hasSource(string $name): bool
    {
        return isset($this->_rtCollections[$name]) || array_key_exists($name, $this->_rtItems);
    }

    /**
     * Names the class of the rows a mounted state collection holds.
     *
     * Asked by the topology check of a claim over a set ({@see TopologyValidator}), which has to
     * know which field the rows are cut by ({@see RtState::SET_VIA}) and stands outside the
     * runtime layer: it gets the class name and not the store, which {@see self::getStateCollection()}
     * would hand outward.
     *
     * @param string $name Collection name
     * @return ?string Row class the collection declares, empty for a collection that names none, or null when no
     *     state collection is mounted under the name - a single item alias included
     */
    final public function stateClassOf(string $name): ?string
    {
        $stateCollection = $this->_stateCollections[$name] ?? null;

        return $stateCollection === null ? null : $stateCollection::STATE_CLASS;
    }

    /**
     * Get runtime collection or item alias by name.
     *
     * @param string $name Collection or item alias name
     * @return RtCollection|RtItem|null Runtime collection, item alias result, or null for a missing item alias
     * @throws RtCollectionNotFoundException When name is neither a collection nor an item alias
     * @throws RtCollectionNotReadableException When nothing here reads the collection, or its state is still on its way
     */
    public function __get(string $name): RtCollection|RtItem|null
    {
        if (isset($this->_rtCollections[$name])) {
            self::assertReadable($name, opening: true);

            return $this->_rtCollections[$name];
        }
        if (isset($this->_rtItems[$name])) {
            return $this->getRtItem($name);
        }

        throw new RtCollectionNotFoundException("Runtime collection or item [{$name}] does not exist");
    }

    /**
     * Refuses a collection this process does not hold, rather than answering out of an empty one.
     *
     * The reading half of the write guard, and refused for the same reason: a collection nobody
     * here reads is not kept up to date by anybody, so what is in it is not old data but data
     * that was never data. Answering it would be worse than raising, because the caller has no
     * way of telling the two apart - an empty collection is a perfectly ordinary state.
     *
     * Only mounted collections reach here, so the refusal is always about wiring: either no
     * consumer declared this collection ({@see AbstractAgent::READS_RT}, a page's browser
     * sources, a feature's mount) or one did and the master's snapshot has not landed yet. The
     * two are separate defects and the messages say which.
     *
     * A narrow owner may open a view and address its own rows while the snapshot arrives.
     * Each read checks the current frame, including reads from an already opened view.
     *
     * @internal Shared with the runtime views; synchronization uses the mounted stores directly.
     * @param string $name Mounted collection name being read
     * @param ?string $key Exact key, or null for a whole-collection read
     * @param ?RtState $state State found at that key, if any
     * @param bool $opening Whether the caller is obtaining a view without reading its contents
     * @throws RtCollectionNotReadableException When nothing here reads it, or its state is still on its way
     */
    public static function assertReadable(string $name, ?string $key = null, ?RtState $state = null, bool $opening = false): void
    {
        if (SourceInterestRegistry::isReady(SourceChange::KIND_RT, $name)) {
            return;
        }

        $agentId = ExecutionContext::currentAgentId();
        if ($agentId !== null && ($opening || $key !== null)
            && RtTruthSourceRegistry::canReadLocalClaim($name, $agentId, $key, $state)
        ) {
            return;
        }

        throw new RtCollectionNotReadableException(
            SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $name)
                ? "runtime collection '{$name}' was declared but its state has not arrived yet"
                : "no reader interest is registered for runtime collection '{$name}'",
        );
    }

    /**
     * Check whether a runtime collection exists or an item alias currently resolves.
     *
     * @param string $name Collection or item alias name
     * @return bool Whether the collection is mounted or the alias resolves
     * @throws RtCollectionNotReadableException When a resolved alias belongs to an unreadable collection
     */
    public function __isset(string $name): bool
    {
        if (isset($this->_rtCollections[$name])) {
            return true;
        }
        if (isset($this->_rtItems[$name])) {
            $state = $this->getStateItem($name);
            if ($state !== null) {
                $this->getRtCollectionForStateItem($state);

                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a registered state item alias for the current execution context.
     *
     * @param string $name Context item alias name
     * @return ?RtState Backing state row or null when unavailable
     */
    public function getStateItem(string $name): ?RtState
    {
        $stateItem = $this->_stateItems[$name] ?? null;

        return $stateItem instanceof Closure ? $stateItem() : $stateItem;
    }

    /**
     * Build the view item for a resolved state item alias.
     *
     * @param string $name Context item alias name
     * @return ?RtItem Runtime view item or null when the state alias resolves to null
     * @throws RtCollectionNotReadableException When the alias's collection is not ready for this row
     */
    private function getRtItem(string $name): ?RtItem
    {
        $stateItem = $this->getStateItem($name);
        if ($stateItem === null) {
            return null;
        }

        $rtCollection = $this->getRtCollectionForStateItem($stateItem);
        $itemConfig = $this->_rtItems[$name];
        $class = $itemConfig['itemClass'];
        $item = new $class($stateItem);
        if ($rtCollection !== null) {
            $item->setCollection($rtCollection);
        }
        $item->setItemActionsClass($itemConfig['itemActionsClass']);

        return $item;
    }

    /**
     * Find a represented runtime collection that owns the given state row.
     *
     * @param RtState $stateItem Backing state row
     * @return ?RtCollection Parent runtime collection or null for standalone state items
     * @throws RtCollectionNotReadableException When the alias's collection is not ready for this row
     */
    private function getRtCollectionForStateItem(RtState $stateItem): ?RtCollection
    {
        $stateId = $stateItem->getId();
        foreach ($this->_stateCollections as $name => $stateCollection) {
            if (isset($this->_rtCollections[$name]) && $stateCollection->get($stateId) === $stateItem) {
                self::assertReadable($name, $stateId, $stateItem);

                return $this->_rtCollections[$name];
            }
        }

        return null;
    }

    /**
     * Convert all collections to array.
     *
     * @return array<string, array<string|int, array<string, mixed>>> Collection name => items array
     * @throws RtCollectionNotReadableException When this process cannot read a complete represented collection
     * @throws RtActionsStateCollectionNullException When a represented runtime collection has no backing state collection
     */
    public function toArray(): array
    {
        return array_map(
            fn(RtCollection $collection) => $collection->toArray(),
            $this->_rtCollections
        );
    }

    /**
     * Debug info for var_dump (returns all collections as array).
     *
     * @return array<string, array<string|int, array<string, mixed>>> Collection name => items array
     * @throws RtCollectionNotReadableException When this process cannot read a complete represented collection
     * @throws RtActionsStateCollectionNullException When a represented runtime collection has no backing state collection
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }
}
