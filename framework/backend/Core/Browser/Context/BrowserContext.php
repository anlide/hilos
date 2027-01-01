<?php

declare(strict_types=1);

namespace Hilos\Core\Browser\Context;

use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Impersonation\Takeover;
use Hilos\Auth\Session\SessionCarrier;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Browser\Config\BrowserFieldKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserGuardKey;
use Hilos\Core\Browser\Config\BrowserGuardType;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Config\BrowserPageBinding;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserParamKey;
use Hilos\Core\Browser\Config\BrowserParamType;
use Hilos\Core\Browser\Config\BrowserRefKey;
use Hilos\Core\Browser\Config\BrowserRefType;
use Hilos\Core\Browser\Config\BrowserRuntimeParam;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceKind;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\DTO\BrowserTableWindow;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Table\DTO\TableFacetCountsSignalData;
use Hilos\Core\Table\DTO\TableFacetsDTO;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Core\Browser\Config\BrowserSubscriptionError;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Daemon\PageSubscriptionContext;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Daemon\Worker\WorkerTickUnit;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\InvalidPageRouteParamException;
use Hilos\Core\Page\Exception\MissingPageRouteParamException;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Execution\Exception\FramePopOrderException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\Exception\PageServiceUnavailableException;
use Hilos\Core\Page\Exception\PageSubscriptionException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageDeliveryReleaser;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageResource;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Pages\AbstractHilosI18nPage;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogDashboardPage;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;
use Hilos\Pages\Contacts\HilosAdminContactsBrowserList;
use Hilos\Pages\Contacts\HilosPublicContactsBrowserList;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Security\AbstractHilosSecurityPage;
use Hilos\Pages\Status\AbstractHilosStatusPage;
use Hilos\Pages\Status\AbstractHilosStatusSubscribersPage;
use Hilos\Pages\Status\AbstractHilosStatusWorksPage;
use Hilos\Pages\Status\AbstractHilosStatusHistoryPage;
use Hilos\Status\DTO\StatusSubscriberCountsData;
use Hilos\Status\DTO\StatusWorksData;
use Hilos\Status\DTO\StatusHistoryData;
use Hilos\Runtime\State\Item\HilosStatusComponent;
use Hilos\Runtime\State\Item\HilosStatusMaintenance;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeSet;
use Hilos\Core\Router\PageAnswerAttempt;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SubscriptionRegistry;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Definition\MultiRowViewportTable;
use Hilos\Core\Table\Definition\ViewportTable;
use Hilos\Core\Table\Definition\WindowScopedViewportTable;
use Hilos\Core\Table\DTO\TableProgressDTO;
use Hilos\Core\Table\DTO\TableProgressSignalData;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableViewportAnnounceDTO;
use Hilos\Core\Table\DTO\TableViewportAppendDTO;
use Hilos\Core\Table\DTO\TableViewportCountDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableViewportFrozenSignalData;
use Hilos\Core\Table\DTO\TableViewportOwnCreateDTO;
use Hilos\Core\Table\DTO\TableViewportUnannounceDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowRefusedSignalData;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Exception\TableWindowTestRefusalException;
use Hilos\Core\Table\TableWindowRefusalCode;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableRowPlacement;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Exception\View\Item\PropertyNotFoundException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\Object\Item\SecondFactor as ObjectSecondFactor;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Hilos;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\Integrations\ServiceKey\ModelProviderServiceKeys;
use Hilos\Runtime\Exception\Item\RtItemPropertyNotFoundException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\View\Collection\HilosPresenceSource;
use Hilos\Runtime\View\DTO\HilosUserPresenceSummary;
use Hilos\Tables\Users\HilosMergeCandidatesTable;
use Hilos\Tables\Users\HilosUserDetailBrowserTable;
use Hilos\Tables\Users\HilosUserTableRow;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Throwable;
use WeakMap;
use ArrayAccess;
use OutOfBoundsException;
use Closure;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\AdminViewMode\ViewerFields;
use Hilos\AdminViewMode\WireField;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use LogicException as NativeLogicException;

/**
 * Base browser-facing context.
 *
 * Project subclasses provide topology and computed-field hooks when needed.
 */
abstract class BrowserContext
{
    /**
     * Machine-readable code the delivery-failure frame carries.
     *
     * The same code the subscribe path answers an unexpected failure with, because the client
     * is looking at the same thing: a page it cannot have, for a reason that is not about it.
     */
    private const string DELIVERY_FAILURE_CODE = 'internal_error';

    protected SourceChangeSet $changes;

    /**
     * Rows whose source freshness moved this tick, by RT collection and state id.
     *
     * A set and not a list: the same row can be named by a node departing and by the snapshot
     * that follows it inside one tick, and a reader is owed one answer either way.
     *
     * @var array<string, array<string, true>>
     */
    private array $staleness = [];

    /**
     * Viewport windows whose total count could not be settled by one-row mutation arithmetic this tick,
     * by accept key and browser table key, holding the original address and viewport.
     *
     * A window marked here is recounted once at the end of the flush, via viewportFilteredTotal().
     *
     * @var array<string, array<string, array{PageSubscriptionContext, TableViewportSubscription}>>
     */
    private array $totalRecounts = [];

    /**
     * Viewport windows whose declared filter facet counts must be recounted this tick,
     * by accept key and browser table key, holding the original address and viewport.
     *
     * A window marked here recalculates its declared facets once at the end of the flush,
     * via sendTableFacetCounts().
     *
     * @var array<string, array<string, array{PageSubscriptionContext, TableViewportSubscription}>>
     */
    private array $facetRecounts = [];

    /**
     * Windows set aside until the end of this flush, by accept key and browser table key.
     *
     * A window frozen in this flush, or one whose catch-up in this flush could not be built —
     * frozen or refused, it is the same. The registry's debt outlives the flush and is what the
     * next delivery reads to catch the window up; this set is the flush's own, and says the window
     * is not to be touched again before the flush ends — not by a later change, and not by the
     * catch-up: a delivery built in the same flush as the failure is no proof the road is back.
     * A window the catch-up sent whole in this flush is here too: it holds the flush's changes
     * already ({@see self::catchUpOwedWindow()}). Picture publication defers an owed window's
     * build to the flush, so that window also holds every portion of the tick.
     *
     * @var array<string, array<string, array{PageSubscriptionContext, TableViewportSubscription}>>
     */
    private array $setAsideThisFlush = [];

    /**
     * Owed windows touched by publication, built once after the tick's picture portions and source facts.
     *
     * Each mark holds the original address and viewport, by accept key and table key.
     * Private to this worker's flush: no other process reads it, and the registry keeps the debt
     * when a mark cannot be tried. The flush's finally drops the marks with its other work.
     *
     * @var array<string, array<string, array{PageSubscriptionContext, TableViewportSubscription}>>
     */
    private array $catchUpAtFlush = [];

    /**
     * Confirmed page identities that can try their outstanding whole against the final state of the tick.
     *
     * @var array<string, PageSubscriptionContext>
     */
    private array $pageDeliveryRecoveries = [];

    /**
     * Unbuilt changes some window skipped in this flush, by browser table key and source address.
     *
     * A change the table could not build, but whose row it could name, freezes only the windows
     * holding that row; every other window skips it and lives on ({@see self::skipUnbuiltChange()}).
     * The defect is the table's and not the window's, so the journal is told once per change and
     * flush, however many windows skipped it. A freshness move is keyed apart: it is a second question
     * about the same row, with a line of its own.
     *
     * @var array<string, true>
     */
    private array $skippedThisFlush = [];

    /**
     * Accept keys whose open page was about a row deleted in this flush, or moved to a new address
     * by an update of it, until the flush ends.
     *
     * Not {@see self::$setAsideThisFlush} (one window of one table) and not
     * {@see self::$skippedThisFlush} (one unbuilt change, journaled once). This set is the
     * flush's own memory on this worker: no browser delta, window, mutation, facet, staleness
     * move or debt probe is sent to these connections on top of the refusal or the move. Nothing else
     * reads it, so it stays on the context rather than in a runtime collection, and the
     * finally of {@see self::flushToSignalRouter()} drops it with the buffer.
     *
     * @var array<string, true>
     */
    private array $skippedForPageResource = [];

    /** @var array<string, PageSubscriptionContext> Subscriptions tried whole or failed by a publisher until the flush ends */
    private array $publishedWholeThisFlush = [];

    /** @var array<string, true> Ordinary keys whose access was judged while their original record changed */
    private array $deferredPageFanOut = [];

    /** Original address of the source effect currently being built synchronously on this worker. */
    private ?PageSubscriptionContext $activePageFanOut = null;

    /** Fact 2, the database came back, is recorded and waits for the flush; cleared the moment it is tried. */
    private bool $databaseBack = false;

    /**
     * Facet counts the test-only table lag is holding back, in the order they were asked for (HIL-1020).
     *
     * @var list<HeldFacetCounts>
     */
    private array $heldFacetCounts = [];

    /** @var class-string<Hilos> Active project facade class for topology registry reads. */
    private string $hilosClass = Hilos::class;

    /** Who answers a page again, whole, after its delivery failed; null until the worker hands itself over. */
    private ?PageResender $pageResender = null;

    /** Who finds the agent serving a live subscription; null until the worker hands itself over. */
    private ?BrowserSourceOwnerLocator $sourceOwnerLocator = null;

    /** Owner of source rows the page handed over for the snapshot being built; null outside that call. */
    private ?BrowserSourceOwner $snapshotSourceOwner = null;

    /**
     * What the locator answered in a live delivery, nobody included: one search for a delivery, not one for a row.
     *
     * Keyed by the delivery's own address object and not by the subscription, which outlives many
     * deliveries while the agent serving it may stop between two of them. The answer goes when the
     * address does.
     *
     * @var WeakMap<PageSubscriptionContext, array{?BrowserSourceOwner}>
     */
    private WeakMap $locatedSourceOwners;

    /**
     * Personal-data verdicts a viewer's columns are judged by, collected on the first question (HIL-1250).
     *
     * Null before that question, and for good when the collection failed.
     */
    private ?PiiRegistry $viewerPiiRegistry = null;

    /** Whether the verdicts were asked for once already, collected or not. */
    private bool $viewerPiiRegistryAsked = false;

    /** @var array<string, array<string, bool>> Whether a viewer is shown a column, by collection and field, once judged */
    private array $viewerColumnVerdicts = [];

    /**
     * Starts with an empty worker-local browser source-change buffer.
     */
    public function __construct()
    {
        $this->changes = new SourceChangeSet();
        $this->locatedSourceOwners = new WeakMap();
    }

    /**
     * Binds this browser context to the active project facade.
     *
     * @param class-string<Hilos> $hilosClass Active project facade class
     */
    final public function bindHilosFacade(string $hilosClass): void
    {
        $this->hilosClass = $hilosClass;
    }

    /**
     * Binds the process that re-sends a whole page after its delivery failed (HIL-1236).
     *
     * The worker hands itself over at its start: the page owed lives on the agent serving the
     * subscription, which this context can neither name nor reach ({@see self::resendWholePage()}).
     *
     * @param PageResender $resender Process where the agents and their pages live
     */
    final public function bindPageResender(PageResender $resender): void
    {
        $this->pageResender = $resender;
    }

    /**
     * Binds the process that finds the agent serving a subscription, asked for its own source rows (HIL-2699).
     *
     * @param BrowserSourceOwnerLocator $locator Process where the agents live
     */
    final public function bindSourceOwnerLocator(BrowserSourceOwnerLocator $locator): void
    {
        $this->sourceOwnerLocator = $locator;
    }

    /**
     * Records a DB/RT sync fact in the worker-local browser buffer.
     *
     * @param SourceChange $change Source change to dispatch on the next browser flush
     */
    public function record(SourceChange $change): void
    {
        $this->changes->add($change);
    }

    /**
     * Records that the database came back to this worker: fact 2 of the HIL-1151 rule.
     *
     * The next flush tries every debt of this worker - each window and each page owed whole - once.
     * The fact is not announced to other processes: each has its own connection and its own debts.
     *
     * The two cases that still wait (owner's decision, 2026-10-04):
     * 1. A worker on which nothing happens after the database comes back learns of it only with its
     *    first query. No timer probes the database: that would be a clock, not a fact.
     * 2. A query that timed out on a live, overloaded database is not a lost connection and brings no
     *    fact; such a table waits for a change of its source or for the reader. A timeout caused by
     *    a lock is paid by the lock holder's commit: that commit is a source change, fact 1.
     *
     * The norm: docs/agents/architecture/browser-source-fanout.md, "Coming Back Without A Reload".
     */
    public function recordDatabaseBack(): void
    {
        $this->databaseBack = true;
    }

    /**
     * Queues recovery for the admitted delivery across parameter merges until the flush can capture its current record.
     *
     * @param PageSubscriptionContext $context Worker delivery with a confirmed identity and a serving agent
     */
    final public function recordPageDeliveryRecovery(PageSubscriptionContext $context): void
    {
        $this->pageDeliveryRecoveries[$context->acceptKey] = $context;
    }

    /**
     * Records that the freshness of some rows of one RT collection has moved.
     *
     * Kept beside {@see self::record()} rather than travelling as a source change, because it
     * is not one: no field of those rows changed, and the trigger lists a table declares are
     * about fields — a change carrying an empty row would be swallowed by them without a word
     * (HIL-800). It is buffered the same way and flushed by the same
     * {@see self::flushToSignalRouter()}, so a freeze and the writes around it reach a window
     * in one tick and in the order they happened.
     *
     * Both directions ride this: the list a row ends up with is read off the store when the
     * flush builds the answer, so a thaw is the same call with the same rows.
     *
     * @param string $collectionKey RT collection whose rows froze or thawed
     * @param list<string> $stateIds Rows of that collection whose freshness moved
     */
    public function recordSourceStaleness(string $collectionKey, array $stateIds): void
    {
        foreach ($stateIds as $stateId) {
            $this->staleness[$collectionKey][$stateId] = true;
        }
    }

    /**
     * Reports whether any browser source changes are buffered.
     *
     * @return bool Whether the browser context has source changes waiting for flush
     */
    public function hasChanges(): bool
    {
        return !$this->changes->isEmpty();
    }

    /**
     * Judges one page subscription request before the page builds anything.
     *
     * The subscription path's entry into the guard core, called by
     * {@see PageSignalRouter::dispatchPageSubscribe} ahead of onSubscribe so a session
     * the guards refuse costs no payload build and no page side effect. The freeze is
     * read first, then the params and the guards the page declared.
     *
     * A page with no browser config declares neither, and passes on the freeze alone —
     * which is the point of judging here rather than inside the snapshot: the snapshot
     * has nothing to send for such a page and used to leave it unjudged entirely.
     *
     * The state the page draws rows from is judged before its own guards and not after,
     * because the guards read those rows too: a guard reaching a collection this process
     * does not hold yet would be refused by the read guard and answer the subscription an
     * internal error, where the truth is that the page is a moment early.
     *
     * @param string $page Page name from the subscription request
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param PageRouteParams $params Route params for this page subscription
     * @throws PageServiceUnavailableException When the freeze locks this connection out, or a collection the page reads is not here yet
     * @throws PageSubscriptionException When a param or a guard rejects the subscription, or a declaration is malformed
     */
    public function assertSubscriptionAccess(string $page, string $acceptKey, PageRouteParams $params): void
    {
        if ($this->protectedModeLocksOut($acceptKey)) {
            throw new PageServiceUnavailableException();
        }

        $this->assertPageSourcesReady($page);

        $pageConfig = $this->pageConfig($page);
        if ($pageConfig === null) {
            return;
        }

        $this->validateParams($pageConfig->paramConfigs(), $params);
        $this->assertGuardConfigs($pageConfig, $acceptKey, $params->toArray());
    }

    /**
     * Refuses a subscription this process cannot yet answer out of its own copy.
     *
     * The worker takes up what the page reads and waits for it before the frame is judged
     * ({@see WorkerManager::takeUpPageSources}), so reaching this refusal means the state did not arrive inside
     * that wait. The answer is the transient one the freeze already uses: nothing about the
     * request is wrong, the process is simply a moment early, and the client is told to try
     * the page again rather than shown a page built out of rows nobody has.
     *
     * Which collection is missing stays in the log. The message crosses the wire, and the
     * wire protocol keeps engine detail off it.
     *
     * @param string $page Page name from the subscription request
     * @throws PageServiceUnavailableException When a collection the page reads has not arrived here yet
     */
    private function assertPageSourcesReady(string $page): void
    {
        foreach ($this->rtSourceKeysOfPage($page) as $collectionKey) {
            if (SourceInterestRegistry::isReady(SourceChange::KIND_RT, $collectionKey)) {
                continue;
            }

            Logger::error(
                'Page subscription is ahead of its state: '
                    . "page={$page}, collection={$collectionKey}, "
                    . 'declared=' . (SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, $collectionKey) ? 'yes' : 'no'),
            );

            throw new PageServiceUnavailableException();
        }
    }

    /**
     * Whether a page's verdict can turn on who is behind the connection (HIL-621).
     *
     * Asked by {@see PageSignalRouter::dispatchPageAccessReassess} to skip the pages a
     * rights change cannot possibly move. The declared ACCESS_LEVEL is the caller's half
     * of the question; this is the other half - the page's own browser guards, which are
     * where a PUBLIC page can still refuse a particular person.
     *
     * A page with no browser config declares no guards and answers false, which is the
     * whole point: without this the sweep would push a full page answer into every open
     * chat tab of the person on every grant.
     *
     * @param string $page Page name from the subscription mirror
     * @return bool Whether the page declares at least one browser guard
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    public function pageAccessDependsOnIdentity(string $page): bool
    {
        $pageConfig = $this->pageConfig($page);

        return $pageConfig !== null && $pageConfig->guardConfigs() !== [];
    }

    /**
     * Builds the browser part of the answer to one page subscription, and sends nothing.
     *
     * The part uses the same page/table browser config as incremental source-change delivery,
     * read for the subscribing accept key: the lists, tables and data of the page's browser
     * sources, and the first window of each of its viewport tables - registered here, so the
     * live road knows them from now on - or the refusal of the one that could not be built.
     * It judges nothing: the params and the guards are settled before the page is asked for
     * anything, by {@see self::assertSubscriptionAccess}.
     *
     * Nothing goes on the wire from here (HIL-1236). The page lays its own part over this one
     * and answers the subscription with one frame ({@see AbstractPage::onSubscribe()}); the
     * counts beside the filters of the windows follow that frame
     * ({@see self::sendSnapshotFacetCounts()}). Sent from here, the part was a second
     * page_response, and the client released the page on whichever of the two came first.
     *
     * The page names the owner of source rows itself: on a first answer the subscription mirror
     * does not hold the serving agent yet, so nobody could be found by it. The owner is held for
     * this call alone.
     *
     * @param string $page Page name from the subscription request
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param PageRouteParams $params Route params for this page subscription
     * @param ?BrowserSourceOwner $owner Agent serving the page, when it answers for source rows of its own
     * @return PagePayload Browser part of the page's answer, empty when the page has none
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws InvalidArgumentException When a joined database source names a column its entity does not have
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    public function buildSubscribeSnapshot(
        string $page,
        string $acceptKey,
        PageRouteParams $params,
        ?BrowserSourceOwner $owner = null,
    ): PagePayload {
        $previous = $this->snapshotSourceOwner;
        $this->snapshotSourceOwner = $owner;
        try {
            return $this->withinPageDelivery(
                $page,
                fn (): PagePayload => $this->buildBrowserSnapshot($page, $acceptKey, $params),
            );
        } finally {
            $this->snapshotSourceOwner = $previous;
        }
    }

    /**
     * @param string $page Page name from the subscription request
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param PageRouteParams $params Route params for this page subscription
     * @return PagePayload Browser fragment of the answer
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws InvalidArgumentException When a joined database source names a column its entity does not have
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function buildBrowserSnapshot(string $page, string $acceptKey, PageRouteParams $params): PagePayload
    {
        if (Hilos::$sr === null) {
            return new PagePayload();
        }

        $pageConfig = $this->pageConfig($page);
        if ($pageConfig === null) {
            return new PagePayload();
        }

        if ($pageConfig->signalName === null) {
            return new PagePayload();
        }

        $router = Hilos::$sr;
        $pageParams = $params->toArray();
        $reportedWindows = $router->takeReportedTableWindows($acceptKey);

        $tables = [];
        $windows = [];
        $refusedWindows = [];
        $viewer = $this->isPageViewer($page, $acceptKey);
        foreach ($this->pageBindings($page) as $pageBinding) {
            if (!$router->isPageAnswerCurrent($acceptKey)) {
                return new PagePayload();
            }
            $browserKey = $pageBinding->browserKey;

            $viewportTable = $this->viewportTable($browserKey);
            if ($viewportTable !== null) {
                // A viewport table answers with a window rather than with the whole set, and
                // that window now travels in this same frame: the second round trip it used to
                // cost was the one known exception to "one subscription answers everything the
                // page renders", and this leaf is the debt that rule named (HIL-641, HIL-642).
                $window = $this->subscribeTableWindow(
                    page: $page,
                    acceptKey: $acceptKey,
                    tableKey: $browserKey,
                    table: $viewportTable,
                    reported: $reportedWindows[$browserKey] ?? null,
                    params: $params,
                );
                if ($window !== null) {
                    $windows[$browserKey] = $window;
                } else {
                    $refusedWindows[$browserKey] = [
                        TableWindowRefusedSignalData::errorCode => TableWindowRefusalCode::INTERNAL_ERROR,
                    ];
                }

                continue;
            }

            $browserConfig = $this->browserConfig($browserKey);
            if ($browserConfig === null || $browserConfig->isEmpty()) {
                continue;
            }

            $browserParams = $this->browserParams($pageBinding, $acceptKey, $pageParams);
            $tables[$browserKey] = [
                BrowserPageSignalData::rows => $this->buildBrowserSnapshotRows(
                    browserKey: $browserKey,
                    browserConfig: $browserConfig,
                    acceptKey: $acceptKey,
                    pageParams: $pageParams,
                    browserParams: $browserParams,
                    viewer: $viewer,
                ),
            ];
        }

        return $this->pagePayloadFromBrowser($tables, $windows, $refusedWindows);
    }

    /**
     * Sends the counts beside the filters of every window a subscription answer opened.
     *
     * The counts beside a table's filter options follow the answer rather than ride in it: they
     * are a frame of their own, and the client has somewhere to put them only once the answer
     * has opened the table's window. The page calls this right after its page_response is queued
     * ({@see AbstractPage::onSubscribe()}), handing back the browser part that answer carried.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param PagePayload $snapshot Browser part the answer carried, as {@see self::buildSubscribeSnapshot()} built it
     * @throws InvalidArgumentException When the facet-counts signal cannot be named
     */
    public function sendSnapshotFacetCounts(string $page, string $acceptKey, PagePayload $snapshot): void
    {
        $viewports = $this->activePageFanOut($acceptKey)?->router->getTableViewports($acceptKey);
        foreach (array_keys($snapshot->windows) as $tableKey) {
            if (!$this->isFanOutCurrent($acceptKey)) {
                return;
            }
            $viewport = $viewports === null
                ? Hilos::$sr?->getTableViewport($acceptKey, (string) $tableKey)
                : ($viewports[$tableKey] ?? null);
            if ($viewport !== null) {
                $this->sendTableFacetCounts($page, $acceptKey, $viewport);
            }
        }
    }

    /**
     * Builds and sends one table's window snapshot to a subscribing connection.
     *
     * Runs the table's windowed query for the viewport descriptor, serializes the
     * window rows, replies a table_window signal addressed to the accept key, and
     * records the delivered row-id keys on the viewport so live deltas can be
     * scoped to them. Any viewport table is served here — a self-snapshot table
     * (settings) or a source-fanned one (the Hilos users table) alike.
     *
     * The answer is the verdict on one delivery, not a success flag: a window that does
     * not arrive is a normal outcome here — a guard-failed subscription is kept alive
     * and served nothing until the guard passes. When the table is not served or the
     * window cannot be built, the connection is told so with a table_window_refused
     * frame rather than with silence. It is answered rather than swallowed because the
     * caller is owed something to log ({@see PageSignalRouter::dispatchTableViewport}):
     * refusing a client's own viewport frame in silence left no trace anywhere on the
     * server, which is why this door's share of the identity race was found by accident
     * twice and never by its own log line. The update door settled the same question the
     * other way ({@see PageSignalRouter::dispatchPageUpdateSubscription}): it answers no
     * bool at all any more, and writes a log line of its own for each outcome the single
     * bit used to blur together.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param TableViewportSubscription $viewport Window descriptor; its delivered rows are updated
     * @param ?string $requestId Correlation of this request only, never held on the viewport
     * @return bool Whether the window was delivered to the connection
     * @throws InvalidArgumentException When the table-window or refusal signal cannot be named
     * @throws InvalidFormatException When the request id is empty
     */
    public function sendTableWindow(
        string $page,
        string $acceptKey,
        TableViewportSubscription $viewport,
        ?string $requestId = null,
    ): bool {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null) {
            return false;
        }

        // Re-check the page guards before serving the window: a guard-failed
        // subscription (kept alive for live-promotion) gets no table data while the
        // guard fails, and resumes the instant it passes.
        // Reading the declaration is inside the trap, not before it: this path is
        // dispatched bare (PageSignalRouter::dispatchTableViewport, and the
        // TABLE_VIEWPORT case in WorkerManager), so a broken declaration would reach
        // the worker's exit and crash-loop it the same way the reactive fan-out would
        // — see the catch in emitBrowserSignals() for why that costs every other
        // subscriber too.
        //
        // Any failure and not only a broken declaration, for the same reason the fan-out
        // gives: the blast radius is what is being contained, and it does not depend on
        // which exception the guards happened to reach. A refused read reaches them now.
        try {
            $pageConfig = $this->pageConfig($page);
            if ($pageConfig !== null) {
                $pageParams = Hilos::$sr->getPageSubscriptions()[$acceptKey][SignalPayloadConstants::SUBSCRIPTION_PARAMS_KEY] ?? [];
                if (!$this->pageGuardsAllow($page, $pageConfig, $acceptKey, $pageParams)) {
                    return false;
                }
            }
        } catch (Throwable $e) {
            if (!Hilos::$sr->hasPageDeliveryFailure($acceptKey)) {
                Logger::error("Browser window skipped a broken declaration: page={$page}, error={$e->getMessage()}");
            }
            $this->tellPageDeliveryFailed($context);

            return false;
        }

        $table = $this->pageViewportTable($page, $viewport->tableKey);
        if ($table === null) {
            if (Hilos::$sr->hasPageDeliveryFailure($acceptKey)) {
                return false;
            }

            $this->sendTableWindowRefusal(
                $context,
                $viewport->tableKey,
                TableWindowRefusalCode::NOT_SERVED,
                $requestId,
            );

            return false;
        }
        if (!$this->pageAcceptsTableViewport($page, $acceptKey, $viewport)) {
            return false;
        }

        // Passing the guards permits a probe, not a partial answer. Keep the debt while the
        // page is built so a refused or failed probe stays silent and cannot release a window.
        // One page answer at a time: one already on its way to this connection, or the one try
        // this flush already spent, starts no second. The debt reads as owed until that answer's
        // frame leaves the worker, so the window asks the answer, not the debt: it is built only
        // behind an accepted whole page, and leaves only if that page left.
        $paying = null;
        $replacedInFlight = false;
        if (Hilos::$sr->hasPageDeliveryFailure($acceptKey)) {
            $paying = Hilos::$sr->pageDeliveryFailurePayer($acceptKey);
            $replacedInFlight = $paying !== null;
            if ($paying === null && !$this->triedWhole($context)) {
                // Written here rather than handed back: this path answers a bool and has no list for
                // the worker's tick to write, so a re-send that failed would otherwise leave the
                // journal with nothing at all - the very silence the frame above exists to end.
                foreach ($this->resendWholePage($context, fromFanOut: false) as $contained) {
                    Logger::error(
                        "Browser window could not re-send the page it owed: page={$page}, "
                        . "acceptKey={$acceptKey}, error={$contained->failure->getMessage()}",
                    );
                }
                $paying = Hilos::$sr->pageDeliveryFailurePayer($acceptKey);
            }
            if ($paying?->hasAcceptedResponse() !== true) {
                return false;
            }
        }

        $window = $this->buildTableWindow($table, $viewport, $page, $acceptKey);
        if (!$context->isCurrent()) {
            return false;
        }
        if ($window === null) {
            $this->sendTableWindowRefusal(
                $context,
                $viewport->tableKey,
                TableWindowRefusalCode::INTERNAL_ERROR,
                $requestId,
            );

            return false;
        }

        $this->queueTableWindow($page, $acceptKey, $viewport->tableKey, $window, $requestId, context: $context, behind: $paying);
        // Only a window that left for the tab pays. A refusal sets the debt and does not pay it
        // (sendTableWindowRefusal()).
        Hilos::$sr->clearTableWindowDebt($acceptKey, $viewport->tableKey);
        if ($replacedInFlight) {
            $this->sendTableFacetCounts($page, $acceptKey, $viewport, behind: $paying);
        }

        return true;
    }

    /**
     * Queues one built window as a table_window frame for one connection.
     *
     * The frame has two senders and one shape: the reply to a window request
     * ({@see self::sendTableWindow()}) and the catch-up of a window owed whole
     * ({@see self::catchUpOwedWindow()}). The client lays both down the same way, so the
     * two may not drift apart in a single key.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Connection the window is for
     * @param string $tableKey Table key of the window
     * @param BrowserTableWindow $window Built window
     * @param ?string $requestId Request this window answers, absent on catch-up
     * @param ?TableViewportSubscription $viewport Original window during source catch-up
     * @param ?PageSubscriptionContext $context Original registration of a direct reply
     * @param ?PageAnswerAttempt $behind Page answer whose main frame must leave before this window may
     * @throws InvalidArgumentException When the table-window signal cannot be named
     * @throws InvalidFormatException When the request id is empty
     */
    private function queueTableWindow(
        string $page,
        string $acceptKey,
        string $tableKey,
        BrowserTableWindow $window,
        ?string $requestId = null,
        ?TableViewportSubscription $viewport = null,
        ?PageSubscriptionContext $context = null,
        ?PageAnswerAttempt $behind = null,
    ): void {
        $snapshot = $window->snapshot;

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_WINDOW,
            new TableWindowSignalData(
                page: $page,
                tableKey: $tableKey,
                rows: $window->rows,
                totalCount: $snapshot->totalCount,
                totalExact: $snapshot->totalExact,
                limit: $snapshot->limit,
                hasRowsBefore: $window->hasRowsBefore,
                hasRowsAfter: $window->hasRowsAfter,
                sort: $window->sort,
                firstAnchor: $snapshot->firstAnchor,
                lastAnchor: $snapshot->lastAnchor,
                rowsBefore: $snapshot->rowsBefore,
                requestId: $requestId,
            ),
            $acceptKey,
            context: $context,
            window: $viewport,
            behind: $behind,
        );
    }

    /**
     * Sends the counts beside the options of one table's filters to the connection that asked for them.
     *
     * The options are the ones this connection declared for the table, and the set they are counted
     * over is the one its window describes, so every number agrees with the window the reader is
     * looking at. `$only` narrows the counts to the filters whose numbers moved: changing one filter
     * moves the counts of every other filter and leaves its own where they were.
     *
     * The counts are sent on three occasions:
     * - when a window request asks for them alongside a new window ({@see self::recountFacets()});
     * - when a table_facets signal declares or changes the options for an existing window;
     * - at the end of a flush of live changes that reached the window, for all declared filters ({@see self::recountMarkedWindows()}).
     *
     * The page guards are re-checked first, as a window re-checks them: the counts are data from the
     * table, and a subscription the guards refuse is served none of it.
     *
     * Nothing here fails the caller. A table that cannot count answers null and no frame goes out,
     * which the dropdown reads as "no numbers". A count that fails does the same and leaves a line in
     * the log: the window these numbers follow is already on its way and whole, and a number beside
     * an option is not worth it.
     *
     * Under the test-only table lag (HIL-1020) the count is not made here at all: the request is
     * held and counted later by {@see self::releaseHeldFacetCounts()}, over the window the connection
     * holds by then. Being the one door every count passes through, this is the one place that can
     * hold them all - the answer to table_facets, the recount after a new window and the counts that
     * follow a page response alike. A request made outside any agent is counted at once, because no
     * agent tick would ever come round to release it; counts guarded behind an in-flight paying page
     * answer are likewise counted immediately so they stay bound to that answer's exit.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Connection the counts are for
     * @param TableViewportSubscription $viewport Window whose search and filters describe the set
     * @param ?list<string> $only Filters to count again, or null for every filter the connection declared
     * @param ?PageAnswerAttempt $behind Paying page answer whose exit must precede these counts, or null outside in-flight replacement
     * @throws InvalidArgumentException When the facet-counts signal cannot be named
     */
    public function sendTableFacetCounts(
        string $page,
        string $acceptKey,
        TableViewportSubscription $viewport,
        ?array $only = null,
        ?PageAnswerAttempt $behind = null,
    ): void {
        $agentId = ExecutionContext::currentAgentId();
        if ($behind === null && $agentId !== null && (Hilos::$rt?->hilosTableLagRuntime?->facetsMs ?? 0) > 0) {
            $this->heldFacetCounts[] = new HeldFacetCounts(
                agentId: $agentId,
                page: $page,
                acceptKey: $acceptKey,
                tableKey: $viewport->tableKey,
                only: $only,
                heldAt: microtime(true),
            );

            return;
        }

        $this->countAndSendTableFacets($page, $acceptKey, $viewport, $only, $behind);
    }

    /**
     * Counts the options of one table's filters over a connection's window and sends the counts.
     *
     * The body {@see self::sendTableFacetCounts()} runs when nothing holds it back, and the one
     * {@see self::releaseHeldFacetCounts()} runs once the test-only lag lets a held count go.
     * When `$behind` names the in-flight paying page answer whose window the tab replaced, the counts
     * are allowed under the page debt and queued with that answer's exit guard.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Connection the counts are for
     * @param TableViewportSubscription $viewport Window whose search and filters describe the set
     * @param ?list<string> $only Filters to count again, or null for every filter the connection declared
     * @param ?PageAnswerAttempt $behind Paying page answer whose exit must precede these counts, or null outside in-flight replacement
     * @throws InvalidArgumentException When the facet-counts signal cannot be named
     */
    private function countAndSendTableFacets(
        string $page,
        string $acceptKey,
        TableViewportSubscription $viewport,
        ?array $only = null,
        ?PageAnswerAttempt $behind = null,
    ): void {
        $router = Hilos::$sr;
        $payingAllowed = $router !== null && ($router->isPageDebtPaidByActiveAnswer($acceptKey)
            || ($behind !== null && $behind->hasAcceptedResponse() && $router->pageDeliveryFailurePayer($acceptKey) === $behind));
        // The answer paying the page debt counts beside its own windows, and a window that replaced
        // the tab's window in flight counts behind that same answer; nobody else counts for an owed page.
        if ($router === null
            || ($router->hasPageDeliveryFailure($acceptKey) && !$payingAllowed)
            || !$this->isFanOutCurrent($acceptKey, $viewport)
        ) {
            return;
        }
        $address = $behind === null ? null : $this->publicationAddress($page, $acceptKey);
        if ($behind !== null && $address === null) {
            return;
        }
        $context = $this->activePageFanOut($acceptKey);
        $table = Hilos::$table?->get($viewport->tableKey);
        if (!$table instanceof ViewportTable) {
            return;
        }

        $wanted = Hilos::$sr->getTableFacets($acceptKey, $viewport->tableKey);
        if ($only !== null) {
            $wanted = array_intersect_key($wanted, array_flip($only));
        }
        if ($wanted === []) {
            return;
        }

        try {
            $pageConfig = $this->pageConfig($page);
            if ($pageConfig !== null) {
                $pageParams = $context?->subscription?->stringParams()
                    ?? $router->getPageSubscriptions()[$acceptKey][SignalPayloadConstants::SUBSCRIPTION_PARAMS_KEY] ?? [];
                $judge = fn (): bool => $this->pageGuardsAllow($page, $pageConfig, $acceptKey, $pageParams);
                if (!($context === null ? $judge() : $this->evaluatePageFanOutAccess($context, $judge))) {
                    return;
                }
            }
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return;
            }

            $facets = $table->facetCounts($table->scopeSearch($this->viewportQuery($viewport)), $wanted);
        } catch (Throwable $e) {
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return;
            }
            // Without this line a dropdown with no numbers because the count failed would look
            // exactly like one whose table never counted - the same silence the live count's row
            // question was given a line for.
            Logger::error(
                "Facet counts were not sent after the count failed: table={$viewport->tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );

            return;
        }

        if ($facets === null || $facets === []) {
            return;
        }

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_FACET_COUNTS,
            new TableFacetCountsSignalData($page, $viewport->tableKey, new TableFacetsDTO($facets)),
            $acceptKey,
            context: $address,
            window: $viewport,
            behind: $behind,
        );
    }

    /**
     * @param string $agentId Agent whose pending counts to check
     * @return bool True when this context holds at least one count for the agent
     */
    public function hasHeldFacetCounts(string $agentId): bool
    {
        foreach ($this->heldFacetCounts as $held) {
            if ($held->agentId === $agentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts and sends every facet count one agent asked for whose test-only lag is over (HIL-1020).
     *
     * Called on the worker tick under that agent, so a held count leaves from the agent it was
     * asked from and no other agent's tick releases it. The lag is read from the node's runtime row
     * on every call rather than taken from the moment the count was held, so a test that takes the
     * lag off gets every held count at the next tick.
     *
     * Each count is made over the window the connection holds NOW, not the one it held when the
     * count was asked for: numbers counted then would arrive next to a newer window as the numbers
     * of an older filter. A connection that no longer holds a window for the table - it closed, or
     * the table was dropped - has nothing to count beside, and its count is thrown away without a
     * frame. Held counts go out one by one in the order they were asked for, never merged: a second
     * frame carrying the same numbers costs nothing, and merging would have to decide which `$only`
     * wins.
     *
     * @param string $agentId Agent whose held counts to release
     * @throws FramePopOrderException When the execution frame is unwound out of order
     * @throws InvalidArgumentException When the facet-counts signal cannot be named
     */
    public function releaseHeldFacetCounts(string $agentId): void
    {
        if ($this->heldFacetCounts === []) {
            return;
        }

        $lagSeconds = (Hilos::$rt?->hilosTableLagRuntime?->facetsMs ?? 0) / TimeConstants::MS_PER_SECOND;
        $now = microtime(true);
        $due = [];
        $still = [];
        foreach ($this->heldFacetCounts as $held) {
            if ($held->agentId === $agentId && $now >= $held->heldAt + $lagSeconds) {
                $due[] = $held;
            } else {
                $still[] = $held;
            }
        }

        // Off the list BEFORE they are counted, so a count that throws below is not handed out a
        // second time on the next tick.
        $this->heldFacetCounts = $still;
        foreach ($due as $held) {
            if (Hilos::$sr?->pageSubscription($held->acceptKey)?->page !== $held->page) {
                continue;
            }
            $viewport = Hilos::$sr->getTableViewport($held->acceptKey, $held->tableKey);
            if ($viewport === null) {
                continue;
            }

            ExecutionContext::withOrigin($held->acceptKey, null, function () use ($held, $viewport): void {
                $this->countAndSendTableFacets($held->page, $held->acceptKey, $viewport, $held->only);
            });
        }
    }

    /**
     * Throws away every facet count a closed connection was waiting for (HIL-1020).
     *
     * Nobody is left to read the numbers. Without this the held counts would be released onto a
     * connection that holds no window any more and be thrown away then - the same end, one lag
     * later, with the records sitting in memory until it came.
     *
     * @param string $acceptKey Accept key of the closed connection
     */
    public function dropHeldFacetCounts(string $acceptKey): void
    {
        $this->heldFacetCounts = array_values(array_filter(
            $this->heldFacetCounts,
            static fn(HeldFacetCounts $held): bool => $held->acceptKey !== $acceptKey,
        ));
    }

    /**
     * Lays the fields a connection's columns draw over the window it already holds for one table.
     *
     * The cold entry is the one window built without the list: the server builds it from the
     * table's declaration before the table is mounted, and the tab says what it draws only once
     * that window has arrived (HIL-880). The connection's window keeps digests of the rows it was
     * given and not the rows, so the same window is read from the table once more and sent
     * nowhere, and the drawn part of each row still as it was delivered is taken from that read
     * ({@see TableViewportSubscription::withRendered()}).
     *
     * The page guards are re-checked first, as a window re-checks them: a subscription they refuse
     * gets nothing read on its behalf.
     *
     * Nothing here fails the caller. A window that cannot be read again stays as it was and leaves
     * a line in the log: its rows go on being compared whole, which raises a delta too many and
     * never one too few.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Connection holding the window
     * @param TableViewportSubscription $viewport Window the connection holds for the table
     * @param list<string> $rendered Fields inside the row slots the tab draws
     */
    public function declareTableRendered(string $page, string $acceptKey, TableViewportSubscription $viewport, array $rendered): void
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null || $context->router->getTableViewport($acceptKey, $viewport->tableKey) !== $viewport) {
            return;
        }
        $router = $context->router;

        $table = Hilos::$table?->get($viewport->tableKey);
        if (!$table instanceof ViewportTable) {
            return;
        }

        $wireRows = [];
        try {
            $pageConfig = $this->pageConfig($page);
            $pageParams = $router->getPageSubscriptions()[$acceptKey][SignalPayloadConstants::SUBSCRIPTION_PARAMS_KEY] ?? [];
            if ($pageConfig !== null && !$this->pageGuardsAllow($page, $pageConfig, $acceptKey, $pageParams)) {
                return;
            }

            // The drawn digests are of the rows as this connection was given them, hidden ones included.
            $viewerTable = $this->viewerTableOf($page, $acceptKey, $table);
            foreach ($table->getPage($this->viewportQuery($viewport))->rows as $row) {
                if (!$row instanceof AbstractTableRow) {
                    continue;
                }
                $browserRow = $table->browserRow($row);
                $wireRows[(string) $browserRow[BrowserPageSignalData::rowKey]] = $this->browserRowToWire($browserRow, $viewerTable);
            }
        } catch (Throwable $e) {
            // Without this line a table whose badge still rises over fields nobody draws would look
            // exactly like one whose tab never declared them.
            Logger::error(
                "Drawn fields were not laid over a window its table failed to read again: table={$viewport->tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}",
            );

            return;
        }

        if ($context->isCurrent() && $router->getTableViewport($acceptKey, $viewport->tableKey) === $viewport) {
            $router->setTableViewport($acceptKey, $viewport->withRendered($rendered, $wireRows));
        }
    }

    /**
     * Answers a tab's focus on a row of one table with the row's body, when the tab's window does not hold it.
     *
     * The focus itself is recorded before this is called ({@see SubscriptionRegistry::setTableFocus()});
     * this is the one answer it gets, and only when it needs one. A row the window holds is carried
     * by the window's own frames, and nothing is sent. A row outside the window - it left while the
     * focus frame was in flight, or while the connection was down and the tab re-sent the focus with
     * the window it just received - travels as the `row_removed` frame that took it out, with its
     * body, or without one when the table's own set no longer holds it
     * ({@see self::focusedRowDelta()}). The reason on that frame is read off the window's set, as it
     * is for a change: `left_set` when the set has let the row go, `moved_out` otherwise or when the
     * table cannot say.
     *
     * The page guards are re-checked first, as a window re-checks them: a subscription they refuse is
     * handed no row.
     *
     * Nothing here fails the caller. A refused guard question and a refused membership question are
     * logged; the first sends nothing, the second lets the reason default.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Connection holding the focus
     * @param string $tableKey Table key the row belongs to
     * @param string $rowKey Row the connection holds in focus
     * @throws InvalidArgumentException When the viewport delta signal cannot be named
     */
    public function answerTableRowFocus(string $page, string $acceptKey, string $tableKey, string $rowKey): void
    {
        if (Hilos::$sr === null || Hilos::$sr->hasPageDeliveryFailure($acceptKey) || Hilos::$sr->isTableWindowOwed($acceptKey, $tableKey)) {
            return;
        }

        $viewport = Hilos::$sr->getTableViewport($acceptKey, $tableKey);
        if ($viewport === null || $viewport->hasRow($rowKey)) {
            return;
        }

        $context = $this->publicationAddress($page, $acceptKey);
        $table = $this->pageViewportTable($page, $tableKey);
        if ($table === null || !$this->pageAcceptsTableViewport($page, $acceptKey, $viewport)) {
            return;
        }

        try {
            $pageConfig = $this->pageConfig($page);
            $pageParams = Hilos::$sr->getPageSubscriptions()[$acceptKey][SignalPayloadConstants::SUBSCRIPTION_PARAMS_KEY] ?? [];
            if ($pageConfig !== null && !$this->pageGuardsAllow($page, $pageConfig, $acceptKey, $pageParams)) {
                return;
            }
        } catch (Throwable $e) {
            Logger::error(
                "A row a tab holds in focus was not answered, the page guards could not be asked: table={$tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, rowKey={$rowKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}",
            );

            return;
        }

        try {
            $inSet = $table->containsRow($rowKey, $table->scopeSearch($this->viewportQuery($viewport)));
        } catch (Throwable $e) {
            Logger::error(
                "A row a tab holds in focus was answered without its set being asked: table={$tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, rowKey={$rowKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}",
            );
            $inSet = null;
        }

        $delta = $this->focusedRowDelta($table, $viewport, $rowKey, $page, $acceptKey, $tableKey, false, $inSet);
        if ($delta !== null) {
            $this->queueAddressedTableSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $delta, $acceptKey, $context, $viewport);
        }
    }

    /**
     * Replies that one table's window will not arrive.
     *
     * The client asked for this window; a missing answer used to leave it in the state it
     * reads as "the rows are still coming". The refusal is the answer, addressed to the
     * same connection that asked, and carries a code rather than a sentence: the server's
     * own error text does not go on the wire. A refusal sets the window's debt and does not
     * pay it (HIL-1151).
     *
     * @param PageSubscriptionContext $context Original registration that asked for the window
     * @param string $tableKey Table whose window is refused
     * @param string $errorCode Machine-readable reason ({@see TableWindowRefusalCode})
     * @param ?string $requestId Request this refusal answers, absent on untracked delivery
     * @throws InvalidArgumentException When the refusal signal cannot be named
     * @throws InvalidFormatException When the request id is empty
     */
    private function sendTableWindowRefusal(
        PageSubscriptionContext $context,
        string $tableKey,
        string $errorCode,
        ?string $requestId = null,
    ): void {
        if (!$context->isCurrent()) {
            return;
        }
        $context->router->oweTableWindow($context->acceptKey, $tableKey);
        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_WINDOW_REFUSED,
            new TableWindowRefusedSignalData(
                page: $context->subscription->page,
                tableKey: $tableKey,
                errorCode: $errorCode,
                requestId: $requestId,
            ),
            $context->acceptKey,
            $context,
        );
    }

    /**
     * Runs one window and records what it delivered to the connection that asked for it.
     *
     * Both frames that carry a window end here — the page subscription's `windows` section and
     * the table_window reply — because the work is the same on either road: ask the table for
     * the window the descriptor names, put each row into its wire shape, and tell the viewport
     * what this connection was given so a later delta can be judged against it. Two copies of
     * this would drift apart at the first change to the row shape.
     *
     * The words on the edges of the window - whether rows of the set stand before it and after it -
     * are read here too, off the window as this build leaves it, and handed to both frames with the
     * rows ({@see TableViewportSubscription::windowHasRowsBefore()},
     * {@see TableViewportSubscription::windowHasRowsAfter()}). A page answer writes nothing into the
     * window until its main frame leaves the worker, so there the build is recorded on a copy, the
     * words are read off the copy, and the window takes the copy's record over when the answer is
     * on its way.
     *
     * A table that cannot build its window answers null rather than throwing: a window that
     * does not arrive is a normal outcome on both roads — the page ships the table in
     * `refusedWindows`, and the viewport reply is a table_window_refused frame — and the
     * line in the log is where the failure is said at all. The test lever `test:table:refuse`
     * drops the build here, inside the trap, so a window it refuses takes the same road as a
     * real failure. A catch-up of a window owed whole builds silently: the line was written
     * when the debt was set.
     *
     * @param ViewportTable $table Table the window is taken from
     * @param TableViewportSubscription $viewport Window descriptor; its delivered rows are updated
     * @param string $page Page the table belongs to, named in the failure line
     * @param string $acceptKey Connection the window is built for, whose rows a viewer is shown hidden
     * @param bool $logFailure Whether a failed build writes its line
     * @param bool $forPageAnswer Whether the window's effects belong to a page response
     * @return ?BrowserTableWindow The built window, or null when the table could not build it
     */
    private function buildTableWindow(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        string $page,
        string $acceptKey,
        bool $logFailure = true,
        bool $forPageAnswer = false,
    ): ?BrowserTableWindow {
        $router = Hilos::$sr;
        try {
            $this->refuseUnderTestLever($viewport->tableKey);
            $query = $this->viewportQuery($viewport, useRequestedSort: true);
            $snapshot = $table->getPage($query);
            $query = $snapshot->appliedQuery ?? $query;
            $viewerTable = $this->viewerTableOf($page, $acceptKey, $table);

            $rows = [];
            $wireRows = [];
            $rowAnchors = [];
            foreach ($snapshot->rows as $row) {
                if (!$row instanceof AbstractTableRow) {
                    continue;
                }
                $browserRow = $table->browserRow($row);
                $wireRow = $this->browserRowToWire($browserRow, $viewerTable);
                $rowKey = (string) $browserRow[BrowserPageSignalData::rowKey];
                $rows[] = $wireRow;
                $wireRows[$rowKey] = $wireRow;
                $rowAnchors[$rowKey] = $table->anchorForRow($row, $query);
            }

            // A same-page replacement may keep this very viewport. Its rows, count and
            // anchors belong to the answer that is still current after the table has run.
            if ($router?->isPageAnswerCurrent($acceptKey) === false
                || !$this->isFanOutCurrent($acceptKey, $forPageAnswer ? null : $viewport)
            ) {
                return null;
            }

            $deferred = $forPageAnswer && $router !== null;
            $built = $deferred ? clone $viewport : $viewport;
            $built->recordWindow(
                $wireRows,
                $snapshot->totalCount,
                $snapshot->totalExact,
                $rowAnchors,
                $snapshot->frame,
                $snapshot->rowsBefore,
                $query,
            );
            if ($deferred) {
                $router->stagePageAnswerEffect($acceptKey, static fn () => $viewport->adoptRecord($built));
            }

            return new BrowserTableWindow(
                $rows,
                $snapshot,
                $built->windowHasRowsBefore(),
                $built->windowHasRowsAfter(),
                $built->appliedSort(),
            );
        } catch (Throwable $e) {
            // The window simply does not arrive, and without this line nothing
            // anywhere says so: a row that refuses its own payload would trade
            // one invisibility for another. A catch-up that already owes the window
            // stays silent: the line was written when the debt was set.
            if ($logFailure) {
                Logger::error(
                    "Browser window skipped a table that failed to build: table={$viewport->tableKey}, "
                    . "page={$page}, error={$e->getMessage()}",
                );
            }

            return null;
        }
    }

    /**
     * Refuses the window of the table the test lever `test:table:refuse` names (HIL-1131).
     *
     * The lever is read on every build rather than once, so taking it off lets the very next
     * window through. A node without runtime state and a lever that names no table refuse
     * nothing, which is the path every production window takes.
     *
     * @param string $tableKey Wire key of the table whose window is being built
     * @throws TableWindowTestRefusalException When the lever names this table
     */
    private function refuseUnderTestLever(string $tableKey): void
    {
        $refused = Hilos::$rt?->hilosTableRefusalRuntime?->tableKey;
        if ($refused !== '' && $refused === $tableKey) {
            throw new TableWindowTestRefusalException($tableKey);
        }
    }

    /**
     * Opens one viewport table's window as part of answering a page subscription.
     *
     * The subscription is where a window is born now: a live change arriving between the
     * subscription and the first render used to have nowhere to be addressed, because the
     * viewport only existed once the client had asked for it. The window is recorded on the
     * registry BEFORE the answer goes out, so that gap is closed rather than narrowed.
     *
     * Which window it is, is settled in three steps and the first one that answers wins: the
     * descriptor this tab reported for the table, then the window this connection is already
     * holding, then what the table declares for itself. The first is a tab coming back after a
     * broken socket — it is the only side that still remembers what was on the screen. The
     * second is a page re-sent to a connection that never went anywhere, where resetting the
     * reader to the first page would be a window nobody asked for. The third is the cold entry.
     *
     * Nothing is thrown out of here: the page answers with the sections it could build, and a
     * table that could not build its window goes into `refusedWindows` rather than `windows`,
     * which is the state the tab reads as "this list is unavailable" (HIL-781, HIL-943). A table
     * in `refusedWindows` stays owed; one in `windows` pays.
     *
     * The work this table has running rides out with the window, under the section's `progress`
     * key, so a tab opening in the middle of a run sees the bars at once instead of at the next
     * stir of a source. The key is written only when there are bars: an empty list would reach
     * the wire as a JSON array, and a table with no window has no entry to carry it in either.
     * A table that cannot name its work loses its bars and keeps its rows — a narrower
     * containment than the window's, because by then there is a window worth showing.
     *
     * @param string $page Page the table belongs to
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param string $tableKey Table key the window is for
     * @param ViewportTable $table Table the window is taken from
     * @param ?TableWindowDescriptorDTO $reported Window this tab reported holding, or null when it reported none
     * @param PageRouteParams $params Route params of this subscription
     * @return ?array<string, mixed> The `windows` section entry for this table, or null when it has none
     */
    private function subscribeTableWindow(
        string $page,
        string $acceptKey,
        string $tableKey,
        ViewportTable $table,
        ?TableWindowDescriptorDTO $reported,
        PageRouteParams $params,
    ): ?array {
        $router = Hilos::$sr;
        if ($reported === null && $router?->getTableViewport($acceptKey, $tableKey) === null) {
            $reported = $router?->pageFanOutAnswer($acceptKey)?->subscription?->openingWindow($acceptKey, $tableKey);
        }
        try {
            $viewport = $this->viewportForViewer(
                $page,
                $acceptKey,
                $this->subscriptionViewport($acceptKey, $tableKey, $table, $reported, $params),
            );
        } catch (Throwable $e) {
            Logger::error(
                "Browser window skipped a table that failed to declare its window: table={$tableKey}, "
                . "page={$page}, error={$e->getMessage()}",
            );
            if ($router !== null && $router->isPageAnswerCurrent($acceptKey)) {
                $router->stagePageAnswerEffect($acceptKey, static fn () => $router->oweTableWindow($acceptKey, $tableKey));
            }

            return null;
        }
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return null;
        }

        $window = $this->buildTableWindow($table, $viewport, $page, $acceptKey, forPageAnswer: true);
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return null;
        }
        // Inside the answer's attempt these writes go into its window draft: the counts that follow
        // the answer read the window being built, and the registry holds it once the answer leaves.
        if ($router !== null) {
            if ($reported !== null) {
                // A reconnecting tab is the only side that still knows which counts it requested.
                $router->setTableFacets($acceptKey, $tableKey, $reported->facets);
            }
            $router->setTableViewport($acceptKey, $viewport);
            if ($window === null) {
                $router->oweTableWindow($acceptKey, $tableKey);
            } else {
                $router->clearTableWindowDebt($acceptKey, $tableKey);
            }
        }
        if ($window === null) {
            return null;
        }

        $section = [
            TableWindowSignalData::rows => $window->rows,
            TableWindowDescriptorDTO::SORT => $window->sort?->toArray() ?? [],
            TableWindowDescriptorDTO::FILTER => (object) $viewport->filter,
            TableWindowSignalData::limit => $window->snapshot->limit,
            TableWindowSignalData::totalCount => $window->snapshot->totalCount,
            TableWindowSignalData::totalExact => $window->snapshot->totalExact,
            TableWindowSignalData::hasRowsBefore => $window->hasRowsBefore,
            TableWindowSignalData::hasRowsAfter => $window->hasRowsAfter,
            TableWindowSignalData::firstAnchor => $window->snapshot->firstAnchor?->toArray(),
            TableWindowSignalData::lastAnchor => $window->snapshot->lastAnchor?->toArray(),
        ];
        if ($window->snapshot->rowsBefore !== null) {
            // Omitted rather than sent as null, the same way the frame omits it: a count that
            // stopped at its ceiling has no set size for a place to be read against, and zero
            // would read as "the window starts the set".
            $section[TableWindowSignalData::rowsBefore] = $window->snapshot->rowsBefore;
        }

        try {
            $progress = $table->progressSnapshot();
            if ($this->isPageViewer($page, $acceptKey)) {
                $progress = array_map(fn(TableProgressDTO $bar): TableProgressDTO => $this->progressForViewer($bar, $table), $progress);
            }
        } catch (Throwable $e) {
            // Contained apart from the window and narrower than it: the rows are already built
            // and the table is worth showing without its bars, which the tab reads as nothing
            // running. Uncontained this would cost the subscriber the whole page for a bar.
            Logger::error(
                "Browser window skipped the work a table could not name: table={$tableKey}, "
                . "page={$page}, error={$e->getMessage()}",
            );

            return $section;
        }

        if ($progress !== []) {
            $section[TableProgressSignalData::progress] = array_map(
                static fn (TableProgressDTO $bar): array => $bar->toArray(),
                $progress,
            );
        }

        return $section;
    }

    /**
     * Settles which window a subscribing connection gets for one table.
     *
     * @param string $acceptKey Subscribing WebSocket accept key
     * @param string $tableKey Table key the window is for
     * @param ViewportTable $table Table whose own declaration answers for a cold entry
     * @param ?TableWindowDescriptorDTO $reported Window this tab reported holding, or null when it reported none
     * @param PageRouteParams $params Route params of this subscription
     * @return TableViewportSubscription Viewport the window is built from
     * @throws Throwable When the table cannot declare its cold window
     */
    private function subscriptionViewport(
        string $acceptKey,
        string $tableKey,
        ViewportTable $table,
        ?TableWindowDescriptorDTO $reported,
        PageRouteParams $params,
    ): TableViewportSubscription {
        if ($reported !== null) {
            return new TableViewportSubscription(
                tableKey: $tableKey,
                filter: $reported->filter,
                sort: $reported->sort,
                limit: $reported->limit,
                anchor: $reported->anchor,
                anchorDirection: $reported->anchorDirection,
                pageIndex: $reported->pageIndex,
                rendered: $reported->rendered,
            );
        }

        $held = Hilos::$sr?->getTableViewport($acceptKey, $tableKey);
        if ($held !== null) {
            return $held;
        }

        // A cold window starts at the edge of the route-scoped set, without an anchor. The
        // drawn fields are not named, and for another reason: they are declared by the
        // tab's columns, and the server has none. The table declares them once this window has
        // reached it (declareTableRendered()); until then its rows are compared whole (HIL-880).
        return new TableViewportSubscription(
            tableKey: $tableKey,
            filter: $table->defaultFilter($params),
            sort: $table->defaultSort(),
            limit: $table->windowSize(),
        );
    }

    /**
     * Builds the table query for a viewport descriptor.
     *
     * Generic filter resolution: the `search` filter-map key is lifted into the
     * query search term, and the whole open filter map is carried through so a
     * table with custom filters (the delivery-logs channel/status/period filters,
     * HIL-201) resolves them into its own WHERE inside {@see TableDefinition::getPage()}.
     *
     * @param TableViewportSubscription $viewport Window descriptor and delivered record
     * @param bool $useRequestedSort Whether a new window is being built from the descriptor
     * @return TableQueryDTO Table query for the build or the delivered rows
     */
    private function viewportQuery(TableViewportSubscription $viewport, bool $useRequestedSort = false): TableQueryDTO
    {
        $search = $viewport->filter[TableConstants::FILTER_KEY_SEARCH] ?? null;

        return new TableQueryDTO(
            search: is_string($search) ? $search : null,
            sort: $useRequestedSort ? $viewport->sort : $viewport->appliedSort(),
            limit: $viewport->limit,
            filter: $viewport->filter,
            anchor: $viewport->anchor,
            anchorDirection: $viewport->anchorDirection,
            pageIndex: $viewport->pageIndex,
            shownFields: $viewport->shownFields,
        );
    }

    /**
     * Converts an internal browser row to its wire form.
     *
     * The internal envelope keys the source fragments under `sources`; the wire
     * row the frontend normalizer ingests keys them under `slots`. Every frame a
     * table row rides — page_response, table_window, table_viewport_delta,
     * table_viewport_append, table_viewport_own_create — goes through here, so a
     * field added to the row is on the wire in all of them or in none.
     *
     * The freshness list travels only when something in the row is frozen. A fresh
     * row is the overwhelmingly common one, and it pays nothing: no key, no bytes,
     * and no digest change to raise a content delta out of (HIL-800).
     *
     * For a viewer of the admin view mode the slots are hidden here, by the table's
     * declaration of its fields, and nowhere else (HIL-1250). Being the one point every
     * frame of a row and every digest of a delivered row is taken from, it is also what
     * keeps a change to a hidden field from raising a delta: the viewer's digest is of the
     * hidden form, and the hidden form did not change.
     *
     * @param array{rowKey: int|string, sources: array<string, mixed>, staleSources?: list<string>} $browserRow Internal browser row
     * @param ?ViewportTable $viewerTable Table whose declaration hides the row from a viewer, or null for a
     *     connection that is not one
     * @return array{rowKey: int|string, slots: array<string, mixed>, staleSources?: list<string>} Wire row
     */
    private function browserRowToWire(array $browserRow, ?ViewportTable $viewerTable = null): array
    {
        $slots = $browserRow[BrowserPageSignalData::sources];
        $wireRow = [
            PagePayload::rowKey => $browserRow[BrowserPageSignalData::rowKey],
            PagePayload::slots => $viewerTable === null
                ? $slots
                : $this->slotsForViewer($slots, $viewerTable, $browserRow[BrowserPageSignalData::rowKey]),
        ];

        $staleSources = $this->staleSourcesOfRow($browserRow);
        if ($staleSources !== []) {
            $wireRow[PagePayload::staleSources] = $staleSources;
        }

        return $wireRow;
    }

    /**
     * Hides the slots of one typed row from a viewer of the admin view mode.
     *
     * A slot is a fragment of the row keyed by the row's field names: one object, a list of them, or a
     * lone value standing under the slot's own name. Each is hidden by the table's declaration of its
     * fields ({@see ViewportTable::wireFields()}). The row's key field travels as it is wherever it holds
     * the row's own key: that is the address of the row, the same value the frame carries as the row key
     * anyway, and the frontend files an entity fragment under it. The same field name holding another
     * value - the id of a related entity in a list slot - is judged like any other field.
     *
     * @param array<string, mixed> $slots Row slots as they would travel to an admin
     * @param ViewportTable $table Table whose declaration hides them
     * @param int|string $rowKey Key of the row
     * @return array<string, mixed> Slots with every field the declaration does not open marked hidden
     */
    private function slotsForViewer(array $slots, ViewportTable $table, int|string $rowKey): array
    {
        $fields = $table->wireFields();
        $keyField = $table instanceof TableDefinition ? $table->getRowClass()::keyField() : null;
        $hidden = [];
        foreach ($slots as $slotKey => $slot) {
            if (!is_array($slot)) {
                $keyedSlot = [$slotKey => $slot];
                if ($keyField !== null && $slotKey !== $keyField) {
                    $keyedSlot[$keyField] = $rowKey;
                }
                $hidden[$slotKey] = $slotKey === $keyField && self::isRowKey($slot, $rowKey)
                    ? $slot
                    : $this->hideForViewer($keyedSlot, $fields)[$slotKey];
            } elseif ($slot !== [] && array_is_list($slot)) {
                $hidden[$slotKey] = array_map(
                    fn(mixed $element): array => is_array($element)
                        ? $this->rowFragmentForViewer($element, $fields, $keyField, $rowKey)
                        : HiddenValue::mark(),
                    $slot,
                );
            } else {
                $hidden[$slotKey] = $this->rowFragmentForViewer($slot, $fields, $keyField, $rowKey);
            }
        }

        return $hidden;
    }

    /**
     * Hides one object of a row slot from a viewer, keeping the row's key field where it holds the row's key.
     *
     * @param array<array-key, mixed> $fragment Object of the slot as it would travel to an admin
     * @param array<string, WireField> $fields Table's declaration of its row fields
     * @param ?string $keyField Row's key field, or null when the table names none
     * @param int|string $rowKey Key of the row
     * @return array<array-key, mixed> The object with every field the declaration does not open marked hidden
     */
    private function rowFragmentForViewer(array $fragment, array $fields, ?string $keyField, int|string $rowKey): array
    {
        $hasKey = $keyField !== null && array_key_exists($keyField, $fragment);
        $classified = !$hasKey && $keyField !== null ? [$keyField => $rowKey, ...$fragment] : $fragment;
        $hidden = $this->hideForViewer($classified, $fields);
        if (!$hasKey && $keyField !== null) {
            unset($hidden[$keyField]);
        }
        if ($keyField !== null && array_key_exists($keyField, $fragment) && self::isRowKey($fragment[$keyField], $rowKey)) {
            $hidden[$keyField] = $fragment[$keyField];
        }

        return $hidden;
    }

    /**
     * Whether a value in a row fragment is the row's own key, which travels to a viewer as the row key anyway.
     *
     * @param mixed $value Value under the row's key field
     * @param int|string $rowKey Key of the row
     * @return bool Whether the value is that key, compared as the frontend compares keys
     */
    private static function isRowKey(mixed $value, int|string $rowKey): bool
    {
        return (is_int($value) || is_string($value)) && (string)$value === (string)$rowKey;
    }

    /**
     * Whether a connection looks at one page as a viewer of the admin view mode.
     *
     * The page key resolves to its class the way the page guards resolve it
     * ({@see self::assertPageGuards()}); a key that names no page class has no level to be judged by
     * and no viewer.
     *
     * @param string $page Page key the frame belongs to
     * @param string $acceptKey Connection the frame goes to
     * @return bool Whether the frame has to pass the bridge before it leaves
     */
    private function isPageViewer(string $page, string $acceptKey): bool
    {
        $pageClass = $this->hilosClass::PAGES[$page] ?? null;
        if (!is_string($pageClass)) {
            return false;
        }

        $context = $this->activePageFanOut($acceptKey);
        if ($context === null) {
            return $this->isAdminViewModeViewer($pageClass::ACCESS_LEVEL, $acceptKey);
        }

        return $this->isFanOutCurrent($acceptKey) && $this->evaluatePageFanOutAccess(
            $context,
            fn (): bool => $this->isAdminViewModeViewer($pageClass::ACCESS_LEVEL, $acceptKey),
        );
    }

    /**
     * Names the table whose declaration hides a row from this connection, or null when nothing is hidden.
     *
     * Asked once per frame being built, not once per row: the rows of one frame go to one connection.
     *
     * @param string $page Page key the frame belongs to
     * @param string $acceptKey Connection the frame goes to
     * @param ViewportTable $table Table the rows are taken from
     * @return ?ViewportTable The table when the connection is a viewer, null otherwise
     */
    private function viewerTableOf(string $page, string $acceptKey, ViewportTable $table): ?ViewportTable
    {
        return $this->isPageViewer($page, $acceptKey) ? $table : null;
    }

    /**
     * Returns one progress bar as a viewer of the admin view mode receives it.
     *
     * The count of the work stays; the detail - the project's payload, which the framework never
     * reads - is hidden by the table's declaration of it ({@see ViewportTable::progressDetailFields()}).
     *
     * @param TableProgressDTO $bar Bar as it would travel to an admin
     * @param ViewportTable $table Table the bar belongs to
     * @return TableProgressDTO The same bar with its detail hidden
     * @throws InvalidArgumentException Never for a bar that was built: its place and row are carried over unchanged
     */
    private function progressForViewer(TableProgressDTO $bar, ViewportTable $table): TableProgressDTO
    {
        return new TableProgressDTO(
            scope: $bar->scope,
            progressKey: $bar->progressKey,
            rowKey: $bar->rowKey,
            current: $bar->current,
            total: $bar->total,
            ended: $bar->ended,
            detail: $this->hideForViewer($bar->detail, $table->progressDetailFields()),
        );
    }

    /**
     * Reads the frozen source keys off an already-built browser row.
     *
     * Both row builders write the same key on the same envelope — the declarative one in
     * {@see self::buildBrowserRow()}, the typed one in the table's own
     * {@see ViewportTable::browserRow()} — and both are read back here, so the two roads a
     * row can travel cannot come to disagree about what counts as frozen. A table that
     * declares nothing writes nothing, and answers an empty list.
     *
     * @param array<string, mixed> $browserRow Internal browser row
     * @return list<string> Frozen source keys of the row, empty when all of it is current
     */
    private function staleSourcesOfRow(array $browserRow): array
    {
        $staleSources = $browserRow[BrowserPageSignalData::staleSources] ?? [];
        if (!is_array($staleSources)) {
            return [];
        }

        return array_values(array_filter($staleSources, is_string(...)));
    }

    /**
     * Drains browser source changes at the end of the worker tick.
     *
     * A subscription whose fan-out failed is handed back rather than written here. The
     * worker's tick owns what a contained failure looks like in the journal and is the
     * one that offers it to the project; a record kept in two places under two sets of
     * rules is what let the master's two readers disagree about the same line.
     *
     * The database coming back ({@see self::recordDatabaseBack()}) runs the flush on its own,
     * with no change and no freshness move beside it: the fact is what tries the debts.
     *
     * Before grouping, a raw DB delete or clear of a row an open page is about refuses that
     * page ({@see self::refuseDeletedPageResources()}). Grouping can fold a delete into a
     * later create of the same id and hide it; the refusal has to see the delete first. It
     * is another look at this buffer, not a second fan-out.
     *
     * After the refusal and still before grouping, a raw DB update that changes the column an
     * open page's address is read from moves that page to its new address
     * ({@see self::moveRenamedPageResources()}). A page refused in the same flush does not move.
     *
     * @return list<ContainedFailure> Subscriptions whose fan-out failed, in the order they failed
     * @throws InvalidArgumentException When a fanned-out signal cannot be named
     */
    public function flushToSignalRouter(): array
    {
        if ($this->changes->isEmpty() && $this->staleness === [] && !$this->databaseBack
            && $this->totalRecounts === [] && $this->facetRecounts === []
            && $this->setAsideThisFlush === [] && $this->publishedWholeThisFlush === []
            && $this->catchUpAtFlush === [] && $this->pageDeliveryRecoveries === [] && $this->deferredPageFanOut === []
        ) {
            return [];
        }

        try {
            $contained = $this->refuseDeletedPageResources();
            $contained = [...$contained, ...$this->moveRenamedPageResources()];
            $this->publishLocalPageFacts($this->databaseBack);
            $this->groupSourceChanges();

            return [...$contained, ...$this->emitBrowserSignals()];
        } finally {
            // Dropped however the flush ended. A set held back because something threw is
            // the same frame again on the next tick, and on every tick after that one.
            $this->changes = new SourceChangeSet();
            $this->staleness = [];
            $this->totalRecounts = [];
            $this->facetRecounts = [];
            $this->setAsideThisFlush = [];
            $this->catchUpAtFlush = [];
            $this->pageDeliveryRecoveries = [];
            $this->skippedThisFlush = [];
            $this->skippedForPageResource = [];
            $this->publishedWholeThisFlush = [];
            $this->deferredPageFanOut = [];
        }
    }

    /**
     * Publishes project page facts after resource transitions and before regular source fan-out.
     *
     * @param bool $databaseBack Whether this flush carries a successful query after connection loss
     */
    protected function publishLocalPageFacts(bool $databaseBack): void
    {
    }

    /**
     * Selects a grouped source change that needs a new complete answer from the page's own agent.
     * A matching subscription uses the whole-page delivery ledger, including recovery after failure.
     *
     * @param string $page Page name from the subscription mirror
     * @param string $acceptKey Current subscriber
     * @param SourceChange $change Grouped DB or RT fact
     * @return bool Whether this fact invalidates the page's own payload
     * @throws Throwable When an observer cannot determine whether the change affects the subscription
     */
    protected function observesOwnPageChange(string $page, string $acceptKey, SourceChange $change): bool
    {
        return false;
    }

    /**
     * @param string $acceptKey Physical connection holding this page
     * @param PageSubscription $subscription Current worker mirror
     * @param SourceChange $change Grouped source fact, local or applied from another worker
     * @return bool Whether the final accepted decision needs a new full answer on this opening
     */
    private function observesTranslationChange(string $acceptKey, PageSubscription $subscription, SourceChange $change): bool
    {
        if ($change->kind !== SourceChange::KIND_RT || $change->sourceId !== $acceptKey
            || $change->sourceKey !== Hilos::$rt?->sessionConnectionsRegistry()?->getCollectionName()) {
            return false;
        }
        $revision = TabTranslationDecision::capture($acceptKey)?->revision;

        return $revision !== null && $subscription->needsTranslation($revision);
    }

    /**
     * Selects the open profile section whose person a committed fact concerns.
     *
     * Only a registered section served by the agent of the person behind the connection is considered, and only
     * while its subscription still stands at the agent of the person the connection names now. A clear, and a fact
     * whose owner stays unknown, answer true: the section is rebuilt rather than left stale. Asked beside
     * {@see self::observesOwnPageChange()}, so a project that overrides that hook without its parent loses nothing here.
     *
     * @param string $page Page name from the subscription mirror
     * @param string $acceptKey Subscriber connection whose session and serving agent must agree
     * @param SourceChange $change Grouped DB or RT fact
     * @return bool Whether this person's subscription needs a new full answer
     * @throws DatabaseException When resolving the owner of an address update fails in storage
     * @throws InvalidArgumentException When a loaded address row does not match its collection
     * @throws LogicException When an address collection lacks its configured class links
     * @throws RtActionsStateCollectionNullException When runtime connection state is unavailable
     * @throws RtCollectionNotReadableException When the runtime connections collection is unreadable
     */
    private function observesPersonPageChange(string $page, string $acceptKey, SourceChange $change): bool
    {
        $pageClass = $this->hilosClass::PAGES[$page] ?? null;
        if (!is_string($pageClass) || !is_subclass_of($pageClass, AbstractHilosProfileSectionPage::class)
            || !$pageClass::servedByPerson() || !$pageClass::observesPersonChange($change)
        ) {
            return false;
        }

        $subscription = Hilos::$sr?->pageSubscription($acceptKey);
        if ($subscription?->page !== $page) {
            return false;
        }

        $connection = Hilos::$rt?->sessionConnectionsRegistry()[$acceptKey] ?? null;
        if ($connection === null || $connection->staleSince() !== null || $connection->userId === null) {
            return false;
        }

        $userId = $connection->userId;
        if ($subscription->agentType !== HilosAgentType::HILOS_USER || $subscription->agentIndex !== (string)$userId) {
            return false;
        }

        if ($change->mutationType === TableMutationType::Clear) {
            return true;
        }

        $people = UserProfileMemory::peopleNamed($change->row, $change->previous);
        if ($people !== []) {
            return in_array($userId, $people, true);
        }

        $addressOwner = $change->mutationType === TableMutationType::Update ? self::notificationAddressOwner($change) : null;

        return $addressOwner === null || $addressOwner === $userId;
    }

    /**
     * Resolves the owner omitted by an address update that carries no ownership edit.
     * The keyed lookup reuses the loaded ORM row and can load a cold key for routing.
     *
     * @param SourceChange $change Significant update with no named owner
     * @return ?int Current owner of the identity or push subscription, or null when the fact must be handled conservatively
     * @throws DatabaseException When the keyed lookup fails in storage
     * @throws InvalidArgumentException When a loaded address row does not match its collection
     * @throws LogicException When an address collection lacks its configured class links
     */
    private static function notificationAddressOwner(SourceChange $change): ?int
    {
        $id = (int)$change->sourceId;
        $fields = $change->row + $change->previous;
        if ($id <= 0 || (string)$id !== $change->sourceId
            || array_key_exists(UserProfileMemory::PERSON_COLUMN, $fields)
            || array_key_exists(ObjectIdentity::userId, $fields)
        ) {
            return null;
        }

        try {
            return match ($change->sourceKey) {
                HilosDbContext::identities => (Hilos::$db?->identities[$id] ?? null)?->userId,
                HilosDbContext::pushSubscriptions => (Hilos::$db?->pushSubscriptions[$id] ?? null)?->userId,
                default => null,
            };
        } catch (CollectionNotFoundException|DbCollectionNotReadableException) {
            return null;
        }
    }

    /**
     * Refuses open pages whose row a raw change of this flush deleted, before grouping hides it.
     *
     * Walks the subscription mirror and each connection's page resource, not every account.
     * A DB delete matches on collection and primary id; a DB clear matches the collection.
     * An RT fact matches nothing. No binding means nothing: the page never answered, the
     * row was already refused, or the connection left. One subscription is moved once.
     *
     * The connection that authored the delete — its accept key is the change's origin and
     * the action request id is set — is not sent a live 404, and the acknowledgement already
     * queued for that action is left alone. Its resource link is dropped so a later fact
     * about the old row does not find the page still bound to it. Another connection of the
     * same account is not that author.
     *
     * A page that already owes a whole delivery drops its old link before one full attempt.
     * That attempt may report the current domain refusal without the deletion sentence; only
     * Answered pays the debt. The author takes no such attempt, even with debt. Every touched
     * connection is skipped for the rest of the flush, including an unserved one.
     *
     * @return list<ContainedFailure> Subscriptions whose refusal failed, in the order they failed
     */
    private function refuseDeletedPageResources(): array
    {
        $router = Hilos::$sr;
        if ($router === null) {
            return [];
        }

        $deletions = $this->rawResourceDeletions();
        if ($deletions === []) {
            return [];
        }

        $contained = [];
        foreach ($router->pageSubscriptionRecords() as $acceptKey => $subscription) {
            $subscriber = (string) $acceptKey;
            $context = new PageSubscriptionContext($router, $subscriber, $subscription);
            if (!$context->isCurrent() || $this->isPageFanOutDeferred($subscriber)) {
                continue;
            }
            $resource = $router->pageResource($subscriber);
            if ($resource === null) {
                continue;
            }

            $matched = $this->deletionsOfResource($deletions, $resource);
            if ($matched === []) {
                continue;
            }

            $this->skippedForPageResource[$subscriber] = true;
            if ($this->deletionAuthoredBy($matched, $subscriber)) {
                $router->clearPageResource($subscriber);

                continue;
            }
            if ($router->hasPageDeliveryFailure($subscriber)) {
                $router->clearPageResource($subscriber);
                $contained = [...$contained, ...$this->resendWholePage($context, reportRefusal: true)];

                continue;
            }

            $contained = [...$contained, ...$this->refuseOneDeletedPage($context)];
        }

        return $contained;
    }

    /**
     * Raw DB deletes and clears in the buffer, before grouping folds a lifecycle away.
     *
     * @return list<SourceChange> DB deletes and clears, in buffer order
     */
    private function rawResourceDeletions(): array
    {
        $deletions = [];
        foreach ($this->changes->all() as $change) {
            if ($change->kind !== SourceChange::KIND_DB) {
                continue;
            }
            if ($change->mutationType !== TableMutationType::Delete && $change->mutationType !== TableMutationType::Clear) {
                continue;
            }

            $deletions[] = $change;
        }

        return $deletions;
    }

    /**
     * Changes in one raw deletion list that remove the row a page is about.
     *
     * @param list<SourceChange> $deletions Raw DB deletes and clears of this flush
     * @param PageResource $resource Row the page's last answer named
     * @return list<SourceChange> Changes that remove that row, in buffer order
     */
    private function deletionsOfResource(array $deletions, PageResource $resource): array
    {
        $matched = [];
        foreach ($deletions as $change) {
            if ($change->sourceKey !== $resource->collectionKey) {
                continue;
            }
            if (
                $change->mutationType === TableMutationType::Clear
                || $change->sourceId === $resource->idString
            ) {
                $matched[] = $change;
            }
        }

        return $matched;
    }

    /**
     * Whether one of the matching changes is this connection's own successful action.
     *
     * Origin is the accept key, not the user id. A change with no origin, or with no
     * action request id, is not that action: every matching viewer is then refused.
     *
     * @param list<SourceChange> $matched Changes that remove the page's row
     * @param string $acceptKey Connection being judged
     * @return bool True when this connection authored one of those changes
     */
    private function deletionAuthoredBy(array $matched, string $acceptKey): bool
    {
        foreach ($matched as $change) {
            if ($change->origin === $acceptKey && $change->originRequestId !== null && $change->originRequestId !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks the bound port to refuse one subscription, and contains a miss per subscription.
     *
     * Refused means the port formed the frame and cleared the link. Unserved, and a throw,
     * are the delivery-failure path: the subscriber is told the page could not be delivered,
     * the worker is handed one contained failure, and this pass does not invent a 404 of its own.
     *
     * @param PageSubscriptionContext $context Original subscription with the deleted resource
     * @return list<ContainedFailure> One failure when the port could not refuse, else empty
     */
    private function refuseOneDeletedPage(PageSubscriptionContext $context): array
    {
        $page = $context->subscription->page;
        $acceptKey = $context->acceptKey;
        $previous = $this->activePageFanOut;
        $failure = null;
        try {
            $context = $context->forFanOutAnswer();
            $this->activePageFanOut = $context;
            $outcome = $this->pageResender?->refuseDeletedResource($page, $acceptKey) ?? PageResendOutcome::Unserved;
        } catch (Throwable $failure) {
            $outcome = PageResendOutcome::Failed;
        } finally {
            $this->activePageFanOut = $previous;
        }

        if (!$context->isCurrent() || $outcome === PageResendOutcome::Refused) {
            return [];
        }

        $contained = $this->containedRefusalFailure(
            $page,
            $acceptKey,
            $failure ?? new LogicException("Browser could not refuse a deleted page nobody serves here: page={$page}, acceptKey={$acceptKey}"),
        );
        $this->tellPageDeliveryFailed($context);

        return $contained;
    }

    /**
     * Moves open pages whose row an update of this flush gave a new address, before grouping.
     *
     * Walks the subscription mirror and each connection's page resource. Only a resource that
     * declares its address ({@see PageResource::addressedBy()}) can move. A raw DB update of that
     * collection and primary id that carries the address column is read in buffer order, and the
     * last value wins: a value back to the one the subscription holds moves nothing. An RT fact,
     * another row, or an update without the column matches nothing. A page refused in this flush
     * is not moved.
     *
     * The new address is the params the subscription holds, as strings, with the address param
     * replaced; a param that does not read as a non-empty string is left out of it. An empty or
     * non-scalar new value cannot name an address, and the page stays where it is. The author
     * of the update is moved too: nobody else would tell it its address changed. A page can opt
     * into a guarded debt probe at the old address. A direct move sets the connection aside
     * for the rest of the flush, and a guarded probe uses the whole-answer ledger.
     *
     * @return list<ContainedFailure> Subscriptions whose move failed, in the order they failed
     */
    private function moveRenamedPageResources(): array
    {
        if (Hilos::$sr === null) {
            return [];
        }

        $updates = $this->rawResourceUpdates();
        if ($updates === []) {
            return [];
        }

        $router = Hilos::$sr;
        $contained = [];
        foreach ($router->pageSubscriptionRecords() as $acceptKey => $subscription) {
            $subscriber = (string) $acceptKey;
            if ($this->isPageFanOutDeferred($subscriber)) {
                continue;
            }
            $resource = Hilos::$sr->pageResource($subscriber);
            if ($resource === null) {
                continue;
            }

            $targetParams = $this->renamedAddress($updates, $resource, $subscription->params);
            if ($targetParams === null) {
                continue;
            }

            if ($router->hasPageDeliveryFailure($subscriber) && $this->reportsMoveOnPageRecovery($subscription->page)) {
                $context = new PageSubscriptionContext($router, $subscriber, $subscription);
                $contained = [...$contained, ...$this->resendWholePage($context, reportMove: true)];
                continue;
            }

            $this->skippedForPageResource[$subscriber] = true;
            $contained = [...$contained, ...$this->moveOneRenamedPage($subscription->page, $subscriber, $targetParams)];
        }

        return $contained;
    }

    /**
     * Lets a guarded debt probe finish an obsolete address when a rename or database recovery reaches the page.
     *
     * @param string $page Page with an outstanding whole answer
     * @return bool Whether the probe may report a verified move
     */
    protected function reportsMoveOnPageRecovery(string $page): bool
    {
        return false;
    }

    /**
     * Raw DB updates in the buffer, before grouping folds them together.
     *
     * @return list<SourceChange> DB updates, in buffer order
     */
    private function rawResourceUpdates(): array
    {
        $updates = [];
        foreach ($this->changes->all() as $change) {
            if ($change->kind === SourceChange::KIND_DB && $change->mutationType === TableMutationType::Update) {
                $updates[] = $change;
            }
        }

        return $updates;
    }

    /**
     * The address a page moves to after this flush's updates of its row, or null when it stays.
     *
     * @param list<SourceChange> $updates Raw DB updates of this flush
     * @param PageResource $resource Row the page's last answer named
     * @param array<string, mixed> $params Params the subscription holds
     * @return ?array<string, string> Every param of the new address, or null when the page does not move
     */
    private function renamedAddress(array $updates, PageResource $resource, array $params): ?array
    {
        if ($resource->addressParam === null || $resource->addressColumn === null) {
            return null;
        }

        $newValue = null;
        foreach ($updates as $change) {
            if (
                $change->sourceKey === $resource->collectionKey
                && $change->sourceId === $resource->idString
                && array_key_exists($resource->addressColumn, $change->row)
            ) {
                $newValue = $change->row[$resource->addressColumn];
            }
        }
        if (!is_scalar($newValue) || (string) $newValue === '') {
            return null;
        }
        $heldAddress = $params[$resource->addressParam] ?? null;
        if (is_scalar($heldAddress) && (string) $heldAddress === (string) $newValue) {
            return null;
        }

        // A param that does not read as a non-empty string names no part of an address: route
        // params read an empty one as absent, and an array is no address at all. It is left
        // out of the target instead of keeping the window at an address that is gone.
        $targetParams = [];
        foreach ($params as $name => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $targetParams[$name] = (string) $value;
            }
        }
        $targetParams[$resource->addressParam] = (string) $newValue;

        return $targetParams;
    }

    /**
     * Asks the bound port to move one subscription, and contains a miss per subscription.
     *
     * Refused means the port formed the page_moved frame and released the page. Unserved, and a
     * throw, are the delivery-failure path of the live 404: the subscriber is told the page could
     * not be delivered and the worker is handed one contained failure.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the move is addressed to
     * @param array<string, string> $targetParams Every route param of the new address
     * @return list<ContainedFailure> One failure when the port could not move the page, else empty
     */
    private function moveOneRenamedPage(string $page, string $acceptKey, array $targetParams): array
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null) {
            return [];
        }

        try {
            $outcome = $this->pageResender?->moveRenamedResource($page, $acceptKey, $targetParams) ?? PageResendOutcome::Unserved;
        } catch (Throwable $failure) {
            if (!$context->isCurrent()) {
                return [];
            }
            $contained = $this->containedRefusalFailure($page, $acceptKey, $failure);
            $this->tellPageDeliveryFailed($context);

            return $contained;
        }

        if (!$context->isCurrent() || $outcome === PageResendOutcome::Refused) {
            return [];
        }

        $contained = $this->containedRefusalFailure(
            $page,
            $acceptKey,
            new LogicException("Browser could not move a renamed page nobody serves here: page={$page}, acceptKey={$acceptKey}"),
        );
        $this->tellPageDeliveryFailed($context);

        return $contained;
    }

    /**
     * One contained failure for a refusal or a move this worker could not finish, unless the page was already told.
     *
     * @param string $page Page the subscription stands on
     * @param string $acceptKey Connection the refusal was addressed to
     * @param Throwable $failure Why the refusal did not finish
     * @return list<ContainedFailure> The failure to hand the worker, or empty when the page was already told
     */
    private function containedRefusalFailure(string $page, string $acceptKey, Throwable $failure): array
    {
        if (Hilos::$sr?->hasPageDeliveryFailure($acceptKey) === true) {
            return [];
        }

        return [new ContainedFailure(
            WorkerTickUnit::BROWSER_SUBSCRIPTION,
            "page={$page} acceptKey={$acceptKey}",
            $failure,
        )];
    }

    /**
     * Whether a resource transition or access evaluation set this key aside for the flush.
     *
     * @param string $acceptKey Connection to check
     * @return bool Whether later source work must skip the connection
     */
    final protected function isPageFanOutDeferred(string $acceptKey): bool
    {
        return isset($this->skippedForPageResource[$acceptKey]) || isset($this->deferredPageFanOut[$acceptKey]);
    }

    /**
     * @param string $acceptKey Address being served
     * @return ?PageSubscriptionContext Original address during synchronous source delivery
     */
    final public function activePageFanOut(string $acceptKey): ?PageSubscriptionContext
    {
        return $this->activePageFanOut?->acceptKey === $acceptKey ? $this->activePageFanOut : null;
    }

    /**
     * @param string $page Page being delivered
     * @return ?Closure(Closure(): mixed): mixed Scope that runs one delivery in place, null for direct execution
     */
    protected function pageDeliveryScope(string $page): ?Closure
    {
        return null;
    }

    /**
     * @template T
     * @param string $page Page being delivered
     * @param Closure(): T $deliver Synchronous work whose result and exceptions reach its existing caller
     * @return T Result of the delivery
     */
    private function withinPageDelivery(string $page, Closure $deliver): mixed
    {
        $scope = $this->pageDeliveryScope($page);

        return $scope === null ? $deliver() : $scope($deliver);
    }

    /**
     * @template T
     * @param PageSubscriptionContext $context Address whose access is being read
     * @param Closure(): T $judge Synchronous access or viewer evaluation
     * @return T Result of the evaluation
     */
    final public function evaluatePageFanOutAccess(PageSubscriptionContext $context, Closure $judge): mixed
    {
        try {
            $page = $context->subscription?->page;

            return $page === null ? $judge() : $this->withinPageDelivery($page, $judge);
        } finally {
            if ($context->subscription?->deliveryId === null && !$context->isCurrent()) {
                $this->deferredPageFanOut[$context->acceptKey] = true;
            }
        }
    }

    /**
     * @param string $acceptKey Address of the next source effect
     * @param ?TableViewportSubscription $viewport Exact held window when the effect belongs to one
     * @return bool Whether the original fan-out can still apply this effect
     */
    private function isFanOutCurrent(string $acceptKey, ?TableViewportSubscription $viewport = null): bool
    {
        $context = $this->activePageFanOut($acceptKey);
        if ($context === null) {
            return true;
        }

        return $viewport === null
            ? $context->isCurrent() && !isset($this->deferredPageFanOut[$acceptKey])
            : $this->windowMarkIsCurrent($context, $viewport);
    }

    /**
     * @param PageSubscriptionContext $context Address about to receive whole or partial work
     * @return bool Whether that registration already consumed its whole attempt
     */
    private function triedWhole(PageSubscriptionContext $context): bool
    {
        $attempt = $this->publishedWholeThisFlush[$context->acceptKey] ?? null;

        return $attempt?->router === $context->router && $context->subscription !== null
            && $attempt->subscription?->isSameRegistration($context->subscription) === true;
    }

    /**
     * @param string $page Expected page of the original subscription
     * @param string $acceptKey Connection receiving the effect
     * @return ?PageSubscriptionContext Current address on that page, when present
     */
    private function publicationAddress(string $page, string $acceptKey): ?PageSubscriptionContext
    {
        $router = Hilos::$sr;
        $subscription = $router?->pageSubscription($acceptKey);

        return $subscription?->page === $page ? new PageSubscriptionContext($router, $acceptKey, $subscription) : null;
    }

    /**
     * Groups source changes before browser signal work by modifying $this->changes.
     *
     * Multiple changes for the same DB/RT source item collapse into one change
     * with later row fields taking precedence.
     */
    protected function groupSourceChanges(): void
    {
        if ($this->changes->isEmpty()) {
            return;
        }

        /** @var array<string, SourceChange> $groupedChanges */
        $groupedChanges = [];
        /** @var list<string> $groupedChangeKeys */
        $groupedChangeKeys = [];

        foreach ($this->changes->all() as $change) {
            $groupKey = $change->kind . "\0" . $change->sourceKey . "\0" . $change->sourceId;
            if (!isset($groupedChanges[$groupKey])) {
                $groupedChanges[$groupKey] = $change;
                $groupedChangeKeys[] = $groupKey;
                continue;
            }

            $groupedChanges[$groupKey] = $this->mergeSourceChange($groupedChanges[$groupKey], $change);
        }

        $this->changes = new SourceChangeSet();
        foreach ($groupedChangeKeys as $groupKey) {
            $this->changes->add($groupedChanges[$groupKey]);
        }
    }

    /**
     * Merges two source changes from the same source item.
     *
     * The later writer's origin wins, consistent with the row array_replace
     * last-wins: the connection whose value survives the merge is the one that
     * gets "own", so the loser's edit gates as pending against the winning value.
     * The action behind that write travels with it: an origin merged away from
     * one press and a request id left behind from another would name a result
     * the surviving value is not.
     *
     * @param SourceChange $current Earlier grouped source change
     * @param SourceChange $next Later source change to fold in
     * @return SourceChange Collapsed source change
     */
    private function mergeSourceChange(SourceChange $current, SourceChange $next): SourceChange
    {
        $row = $next->mutationType === TableMutationType::Create
            && $current->mutationType !== TableMutationType::Create
            ? $next->row
            : array_replace($current->row, $next->row);

        $mutationType = $this->mergeMutationType($current->mutationType, $next->mutationType);

        return new SourceChange(
            kind: $current->kind,
            sourceKey: $current->sourceKey,
            sourceId: $current->sourceId,
            mutationType: $mutationType,
            row: $row,
            previous: $mutationType === TableMutationType::Update
                ? array_replace($next->previous, $current->previous)
                : [],
            origin: $next->origin,
            originRequestId: $next->originRequestId,
        );
    }

    /**
     * Collapses tick-local source lifecycle into one browser-visible mutation.
     *
     * @param TableMutationType $current Earlier grouped mutation type
     * @param TableMutationType $next Later mutation type to fold in
     * @return TableMutationType Browser-visible mutation type
     */
    private function mergeMutationType(TableMutationType $current, TableMutationType $next): TableMutationType
    {
        if ($next === TableMutationType::Clear || $current === TableMutationType::Clear) {
            return TableMutationType::Clear;
        }

        if ($next === TableMutationType::Delete) {
            return TableMutationType::Delete;
        }

        if ($current === TableMutationType::Create) {
            return TableMutationType::Create;
        }

        return TableMutationType::Update;
    }

    /**
     * Emits browser signals produced from grouped DB/RT source changes in $this->changes.
     *
     * A row that refuses to be built no longer leaves this method: the guard below
     * contains it per subscription. What is still raised comes from the last loop,
     * where the collected payloads are queued.
     *
     * The freshness moves buffered beside the changes are fanned out in a loop of their own,
     * over the same subscriptions and into the same accumulator, so a row that both changed
     * and froze in one tick reaches its reader in one page answer (HIL-800).
     *
     * Any viewport windows marked for recount this flush (total counts where mutation arithmetic
     * could not settle the number, and declared facet counts for any window that received live
     * mutations) are recalculated after the freshness loop and before page response payloads are
     * emitted ({@see self::recountMarkedWindows()}).
     *
     * The database coming back tries every debt after the changes and the freshness moves, not
     * before them ({@see self::tryEveryDebt()}): a window the try builds already holds every change
     * recorded for this flush, and a delta of those same changes sent over it would move its count
     * twice. What a change already tried in this flush is not tried a second time.
     *
     * @return list<ContainedFailure> Subscriptions whose fan-out failed, in the order they failed
     * @throws InvalidArgumentException When a fanned-out signal cannot be named
     */
    protected function emitBrowserSignals(): array
    {
        if (Hilos::$sr === null) {
            return [];
        }

        /** @var list<ContainedFailure> $contained */
        $contained = [];

        /** @var array<string, array<string, array<string, array<string, mixed>>>> $signalTables */
        $signalTables = [];
        /** @var array<string, PageSubscriptionContext> $signalSubscriptions Original addresses that contributed pending rows */
        $signalSubscriptions = [];
        /** @var WeakMap<PageSubscription, array{SignalRouter, bool}> $guardAllows Guard verdicts for the records judged in this flush */
        $guardAllows = new WeakMap();
        foreach ($this->pageDeliveryRecoveries as $context) {
            $original = $context->subscription;
            if ($context->router !== Hilos::$sr || $original?->deliveryId === null || $original->admittedIdentity === null) {
                continue;
            }
            $subscription = $context->router->pageSubscription($context->acceptKey);
            if ($subscription?->deliveryId === $original->deliveryId && $subscription->admittedIdentity === $original->admittedIdentity
                && $context->router->hasPageDeliveryFailure($context->acceptKey)) {
                $this->resendPageWhole($subscription->page, $context->acceptKey);
            }
        }
        $skippedSubscriptions = [];
        foreach ($this->changes->all() as $change) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $subscriber = (string) $acceptKey;
                $context = new PageSubscriptionContext($router, $subscriber, $subscription);
                if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions, observeRetainedOwnChange: true)) {
                    continue;
                }

                if (($signalSubscriptions[$acceptKey] ?? null)?->isCurrent() !== true) {
                    unset($signalTables[$acceptKey]);
                    $signalSubscriptions[$acceptKey] = $context;
                }
                $previous = $this->activePageFanOut;
                $this->activePageFanOut = $context;
                try {
                    $this->withinPageDelivery(
                        $subscription->page,
                        function () use (&$signalTables, $guardAllows, $change, $subscriber, $subscription): void {
                            $this->addBrowserChange($signalTables, $guardAllows, $change, $subscriber, $subscription);
                        },
                    );
                } catch (Throwable $failure) {
                    $this->recordPageFanOutFailure($context, $failure, $skippedSubscriptions, $contained);
                } finally {
                    $this->activePageFanOut = $previous;
                }
            }
        }

        foreach ($this->staleness as $collectionKey => $stateIds) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $subscriber = (string) $acceptKey;
                $context = new PageSubscriptionContext($router, $subscriber, $subscription);
                if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                    continue;
                }

                if (($signalSubscriptions[$acceptKey] ?? null)?->isCurrent() !== true) {
                    unset($signalTables[$acceptKey]);
                    $signalSubscriptions[$acceptKey] = $context;
                }
                $previous = $this->activePageFanOut;
                $this->activePageFanOut = $context;
                try {
                    $this->withinPageDelivery(
                        $subscription->page,
                        function () use (&$signalTables, $guardAllows, $collectionKey, $stateIds, $subscriber, $subscription): void {
                            $this->addBrowserStaleness(
                                $signalTables,
                                $guardAllows,
                                (string) $collectionKey,
                                array_map(strval(...), array_keys($stateIds)),
                                $subscriber,
                                $subscription,
                            );
                        },
                    );
                } catch (Throwable $failure) {
                    $this->recordPageFanOutFailure($context, $failure, $skippedSubscriptions, $contained);
                } finally {
                    $this->activePageFanOut = $previous;
                }
            }
        }

        $databaseBack = $this->databaseBack;
        if ($databaseBack) {
            $this->databaseBack = false;
            $this->tryEveryDebt($signalTables, $guardAllows, $skippedSubscriptions, $contained);
            // A successful overview can carry unavailable counts without owing a whole page.
            // The database recovery fact brings those counts back through its usual full answer.
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $context = new PageSubscriptionContext($router, (string) $acceptKey, $subscription);
                $page = $subscription->page;
                if ($page !== HilosPageConstants::HILOS_STATUS
                    || $this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                    continue;
                }
                $contained = [...$contained, ...$this->resendWholePage($context)];
                unset($signalTables[$acceptKey]);
            }
        }

        $this->catchUpMarkedWindows($skippedSubscriptions, $contained);

        // Counts are page data: publishing them must not rebuild a held table window and
        // apply another reader's pending membership changes. One projection per flush.
        $subscriberCountsChanged = array_any($this->changes->all(),
            AbstractHilosStatusSubscribersPage::observesOverviewChange(...))
            || isset($this->staleness[ProtectedModeRuntime::RT_ITEM]) || $databaseBack;
        if ($subscriberCountsChanged) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $context = new PageSubscriptionContext($router, (string) $acceptKey, $subscription);
                $page = $subscription->page;
                if ($page !== HilosPageConstants::HILOS_STATUS_SUBSCRIBERS
                    || $this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                    continue;
                }
                $this->publishPageData($page, (string) $acceptKey,
                    static fn (): PagePayload => new PagePayload(data: [
                        StatusSubscriberCountsData::DATA => StatusSubscriberCountsData::read()?->toArray(),
                    ]),
                    [StatusSubscriberCountsData::DATA => WireField::each(StatusSubscriberCountsData::wireFields())]);
            }
        }

        $worksChanged = array_any($this->changes->all(), AbstractHilosStatusWorksPage::observesOverviewChange(...))
            || isset($this->staleness[ProtectedModeRuntime::RT_ITEM]) || $databaseBack;
        if ($worksChanged) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $context = new PageSubscriptionContext($router, (string) $acceptKey, $subscription);
                $page = $subscription->page;
                if ($page !== HilosPageConstants::HILOS_STATUS_WORKS
                    || $this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                    continue;
                }
                $this->publishPageData($page, (string) $acceptKey,
                    static fn (): PagePayload => new PagePayload(data: [StatusWorksData::DATA => StatusWorksData::read()?->toArray()]),
                    [StatusWorksData::DATA => WireField::each(StatusWorksData::wireFields())]);
            }
        }

        $historyChanged = array_any($this->changes->all(), AbstractHilosStatusHistoryPage::observesOverviewChange(...))
            || isset($this->staleness[ProtectedModeRuntime::RT_ITEM]) || $databaseBack;
        if ($historyChanged) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $context = new PageSubscriptionContext($router, (string) $acceptKey, $subscription);
                $page = $subscription->page;
                if ($page !== HilosPageConstants::HILOS_STATUS_HISTORY
                    || $this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                    continue;
                }
                $this->publishPageData($page, (string) $acceptKey,
                    static fn (): PagePayload => new PagePayload(data: [StatusHistoryData::DATA => StatusHistoryData::read()?->toArray()]),
                    [StatusHistoryData::DATA => WireField::each(StatusHistoryData::wireFields())]);
            }
        }

        $introLineChanged = array_any($this->changes->all(), AbstractHilosPublicContactsPage::observesIntroLineChange(...))
            || $databaseBack;
        if ($introLineChanged) {
            $router = Hilos::$sr;
            foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
                $context = new PageSubscriptionContext($router, (string) $acceptKey, $subscription);
                $page = $subscription->page;
                if (($page !== HilosPageConstants::HILOS_PUBLIC_CONTACTS && $page !== HilosPageConstants::HILOS_CONTACTS)
                    || $this->shouldSkipPageFanOut($context, $skippedSubscriptions)
                ) {
                    continue;
                }
                if ($page === HilosPageConstants::HILOS_CONTACTS) {
                    $this->publishPageData(
                        HilosPageConstants::HILOS_CONTACTS,
                        (string) $acceptKey,
                        static fn (): PagePayload => new PagePayload(data: [
                            AbstractHilosContactsPage::DATA_INTRO_LINE => AbstractHilosPublicContactsPage::readIntroLine(),
                        ]),
                        AbstractHilosContactsPage::introLineWireFields(),
                    );

                    continue;
                }
                $this->publishPageData(
                    HilosPageConstants::HILOS_PUBLIC_CONTACTS,
                    (string) $acceptKey,
                    static fn (): PagePayload => new PagePayload(data: [
                        AbstractHilosPublicContactsPage::DATA_INTRO_LINE => AbstractHilosPublicContactsPage::readIntroLine(),
                    ]),
                    [],
                );
            }
        }

        $this->recountMarkedWindows($skippedSubscriptions);

        foreach ($this->buildBrowserPayloads($signalTables) as $acceptKey => $pages) {
            $context = $signalSubscriptions[$acceptKey];
            if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions)) {
                continue;
            }

            foreach ($pages as $page => $tables) {
                $payload = $this->pagePayloadFromBrowser($tables);
                if ($payload->isEmpty() || !$context->isCurrent()) {
                    continue;
                }

                if ($context->router->hasPageDeliveryFailure($context->acceptKey)) {
                    $contained = [...$contained, ...$this->resendWholePage($context)];

                    continue;
                }

                $this->queueAddressedTableSignal(
                    SignalTypeConstants::PAGE_RESPONSE,
                    new PageResponseSignalData((string) $page, $payload),
                    $context->acceptKey,
                    $context,
                );
            }
        }

        return $contained;
    }

    /**
     * @param PageSubscriptionContext $context Original address of this effect
     * @param array<string, PageSubscriptionContext> $skippedSubscriptions Addresses whose effects failed this flush
     * @param bool $observeRetainedOwnChange Whether this pass may record a missed own-page fact during restart
     * @return bool Whether the record is obsolete or a prior verdict takes priority
     */
    private function shouldSkipPageFanOut(
        PageSubscriptionContext $context,
        array $skippedSubscriptions,
        bool $observeRetainedOwnChange = false,
    ): bool {
        $subscription = $context->subscription;
        $acceptKey = $context->acceptKey;
        if ($subscription === null || $subscription->page === '' || !$context->isCurrent()
            || ($skippedSubscriptions[$acceptKey] ?? null)?->isCurrent() === true || $this->triedWhole($context)
            || $this->isPageFanOutDeferred($acceptKey)
        ) {
            return true;
        }
        if ($observeRetainedOwnChange && $subscription->retainedForRestart) {
            return $subscription->awaitingIdentityConfirmation || $context->router->hasPageDeliveryFailure($acceptKey);
        }

        return !$subscription->admitsPageAnswer($acceptKey);
    }

    /**
     * @param WeakMap<PageSubscription, array{SignalRouter, bool}> $guardAllows Memoized verdict for each judged record
     * @param BrowserPageConfig $pageConfig Browser page config
     * @param string $acceptKey Subscriber connection
     * @param PageSubscription $subscription Record being judged
     * @param array<string, string> $pageParams Current page params
     * @return bool Whether the original address passed the browser guards
     * @throws PageInternalErrorException When a guard or a source declaration is malformed
     * @throws DbCollectionNotReadableException When a guard's database collection is not read here
     * @throws RtCollectionNotReadableException When a guard's runtime collection is not read here
     */
    private function judgePageFanOut(
        WeakMap $guardAllows,
        BrowserPageConfig $pageConfig,
        string $acceptKey,
        PageSubscription $subscription,
        array $pageParams,
    ): bool {
        $context = $this->activePageFanOut($acceptKey);
        $previous = $guardAllows[$subscription] ?? null;
        if ($previous !== null && $previous[0] === $context->router) {
            return $previous[1];
        }

        $allowed = $this->evaluatePageFanOutAccess(
            $context,
            fn (): bool => $this->pageGuardsAllow($subscription->page, $pageConfig, $acceptKey, $pageParams),
        );
        $guardAllows[$subscription] = [$context->router, $allowed];

        return $allowed;
    }

    /**
     * An exception in one subscription's fan-out leaves the rest of the worker's flush running.
     *
     * @param PageSubscriptionContext $context Original address whose fan-out threw
     * @param Throwable $failure Failure to contain for that record
     * @param array<string, PageSubscriptionContext> $skippedSubscriptions Addresses whose effects failed this flush
     * @param list<ContainedFailure> $contained First failures to hand to the worker's tick
     */
    private function recordPageFanOutFailure(
        PageSubscriptionContext $context,
        Throwable $failure,
        array &$skippedSubscriptions,
        array &$contained,
    ): void {
        if (!$context->isCurrent()) {
            return;
        }

        $subscription = $context->subscription;
        $acceptKey = $context->acceptKey;
        $page = $subscription->page;
        if (!Hilos::$sr->hasPageDeliveryFailure($acceptKey)) {
            $contained[] = new ContainedFailure(
                WorkerTickUnit::BROWSER_SUBSCRIPTION,
                "page={$page} acceptKey={$acceptKey}",
                $failure,
            );
        }
        if ($subscription->retainedForRestart) {
            $context->router->markPageDeliveryFailure($acceptKey);
        } else {
            $this->tellPageDeliveryFailed($context);
        }
        $skippedSubscriptions[$acceptKey] = $context;
    }

    /**
     * Publishes only a page's changed data through the normal guards and viewer bridge.
     * A page owed whole is tried once this flush instead; a partial never pays that debt.
     * The callback runs synchronously and is never retained by the context.
     *
     * @param string $page Subscribed page
     * @param string $acceptKey Connection receiving the change
     * @param Closure(): PagePayload $build Current data, or an empty payload when unchanged
     * @param array<string, WireField> $fields Existing page-data field declarations
     */
    public function publishPageData(string $page, string $acceptKey, Closure $build, array $fields): void
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null) {
            return;
        }

        $previous = $this->activePageFanOut;
        $this->activePageFanOut = $context;
        try {
            if ($this->publicationSubscription($context) === null) {
                return;
            }
            $payload = $build();
            if ($payload->entities !== [] || $payload->lists !== [] || $payload->tables !== []
                || $payload->windows !== [] || $payload->refusedWindows !== []
            ) {
                throw new LogicException('Page-data publication must carry only data');
            }
            if (!$this->isFanOutCurrent($acceptKey)) {
                return;
            }
            if ($payload->data !== []) {
                $data = $this->isPageViewer($page, $acceptKey) ? $this->hideForViewer($payload->data, $fields) : $payload->data;
                $this->queueAddressedTableSignal(
                    SignalTypeConstants::PAGE_RESPONSE,
                    new PageResponseSignalData($page, new PagePayload(data: $data)),
                    $acceptKey,
                );
            }
        } catch (Throwable $failure) {
            $this->failAddressedPublication($context, $failure);
        } finally {
            $this->activePageFanOut = $previous;
        }
    }

    /**
     * Publishes one subject projection through the same live classifier as DB/RT changes.
     * Recounts finish once at the worker's flush even when there are no DB/RT source facts.
     * These are final-set facts: a mirror's first picture after restart may name rows already held,
     * so create arithmetic cannot establish the total. DB/RT callers keep mutation arithmetic.
     * The callback runs synchronously; no picture or row-body cache is retained.
     * An owed window is marked for one catch-up at the flush: a mirror changes in portions within
     * a tick, and the whole window must hold them all. Later portions still run the callback until
     * the window is set aside, so a later projection failure can prevent that flush's catch-up.
     *
     * @param string $page Subscribed page
     * @param string $acceptKey Connection receiving the changes
     * @param string $tableKey Page-bound viewport table
     * @param Closure(ViewportTable, TableQueryDTO): list<TableRowMutationDTO> $build Changes for this viewer and subject
     */
    public function publishTableMutations(string $page, string $acceptKey, string $tableKey, Closure $build): void
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null) {
            return;
        }

        $previous = $this->activePageFanOut;
        $this->activePageFanOut = $context;
        $viewport = $context->router->getTableViewport($acceptKey, $tableKey);
        try {
            try {
                if ($this->publicationSubscription($context, $viewport, $tableKey) === null
                    || $viewport === null || !$this->isFanOutCurrent($acceptKey, $viewport)
                    || $this->windowSetAside($acceptKey, $viewport)
                ) {
                    return;
                }
                $bound = false;
                foreach ($this->pageBindings($page) as $binding) {
                    $bound = $bound || $binding->browserKey === $tableKey;
                }
                $table = $bound ? $this->viewportTable($tableKey) : null;
                if ($table === null) {
                    return;
                }
            } catch (Throwable $failure) {
                if ($context->router->getTableViewport($acceptKey, $tableKey) === $viewport) {
                    $this->failAddressedPublication($context, $failure);
                }

                return;
            }

            try {
                $current = $this->viewportForViewer($page, $acceptKey, $viewport);
                if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                    return;
                }
                $mutations = $build($table, $table->scopeSearch($this->viewportQuery($current)));
                if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                    return;
                }
                if ($current !== $viewport) {
                    $context->router->setTableViewport($acceptKey, $current);
                    $viewport = $current;
                }
                if ($context->router->isTableWindowOwed($acceptKey, $tableKey)) {
                    $this->catchUpAtFlush[$acceptKey][$tableKey] = [$context, $current];

                    return;
                }
                $this->emitViewportMutations(
                    $table, $current, $mutations, $acceptKey, $page, $tableKey, recountTotal: true,
                );
            } catch (Throwable $failure) {
                $this->freezeViewport(
                    $page,
                    $acceptKey,
                    $viewport,
                    "Viewport publication froze a window: table={$tableKey}, page={$page}, acceptKey={$acceptKey}, "
                        . 'exception=' . $failure::class . ", message={$failure->getMessage()}, "
                        . 'at=' . basename($failure->getFile()) . ':' . $failure->getLine(),
                );
            }
        } finally {
            $this->activePageFanOut = $previous;
        }
    }

    /**
     * Sends one subscriber a bar of work that the holder of its picture keeps, not a source change (HIL-1955).
     *
     * The bar is not part of the window: no total, no delivered row and no window debt is touched,
     * and a window set aside this flush still gets it, since the catch-up it waits for carries rows
     * and not bars. A tab that is not drawing the table - another page, a table the page does not
     * bind, no open window - gets nothing. A viewer of the admin view mode gets the count and the
     * detail its table declares ({@see ViewportTable::progressDetailFields()}). A failure costs the
     * tab this bar and nothing else: it is logged, and the page is not failed for it.
     *
     * @param string $page Subscribed page
     * @param string $acceptKey Connection receiving the bar
     * @param string $tableKey Page-bound viewport table the bar stands on
     * @param TableProgressDTO $bar Bar as it would travel to an admin
     */
    public function publishTableProgress(string $page, string $acceptKey, string $tableKey, TableProgressDTO $bar): void
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context === null) {
            return;
        }

        $previous = $this->activePageFanOut;
        $this->activePageFanOut = $context;
        $viewport = $context->router->getTableViewport($acceptKey, $tableKey);
        try {
            if ($this->publicationSubscription($context, $viewport, $tableKey) === null
                || $viewport === null || !$this->isFanOutCurrent($acceptKey, $viewport)
            ) {
                return;
            }
            $bound = false;
            foreach ($this->pageBindings($page) as $binding) {
                $bound = $bound || $binding->browserKey === $tableKey;
            }
            $table = $bound ? $this->viewportTable($tableKey) : null;
            if ($table === null) {
                return;
            }
            if ($this->isPageViewer($page, $acceptKey)) {
                $bar = $this->progressForViewer($bar, $table);
            }
            if ($this->isFanOutCurrent($acceptKey, $viewport)) {
                $this->queueAddressedTableSignal(
                    SignalTypeConstants::TABLE_PROGRESS,
                    TableProgressSignalData::fromProgress($page, $tableKey, $bar),
                    $acceptKey,
                    window: $viewport,
                );
            }
        } catch (Throwable $failure) {
            if ($this->isFanOutCurrent($acceptKey, $viewport)) {
                Logger::error(
                    "Browser skipped a bar it could not send: table={$tableKey}, page={$page}, "
                    . "acceptKey={$acceptKey}, error={$failure->getMessage()}",
                );
            }
        } finally {
            $this->activePageFanOut = $previous;
        }
    }

    /**
     * Re-sends the whole page one agent owns after its node-local source changes.
     * A resource transition that already moved or refused the page takes priority.
     * A contained failure is logged; the private delivery path already tells the
     * subscriber and records the failure for recovery.
     *
     * @param string $page Page to answer again
     * @param string $acceptKey Subscriber connection
     */
    public function resendPageWhole(string $page, string $acceptKey): void
    {
        $context = $this->activePageFanOut($acceptKey) ?? $this->publicationAddress($page, $acceptKey);
        if ($context?->subscription?->page === $page) {
            $this->resendAddressedPageWhole($context);
        }
    }

    /**
     * @param PageSubscriptionContext $context Subscription selected by the source publisher
     * @param bool $reportMove Whether the source fact may end an obsolete address with a verified move
     */
    final protected function resendAddressedPageWhole(PageSubscriptionContext $context, bool $reportMove = false): void
    {
        if ($this->isPageFanOutDeferred($context->acceptKey)) {
            return;
        }
        foreach ($this->resendWholePage($context, reportMove: $reportMove) as $contained) {
            Logger::error(
                "Browser could not re-send page {$context->subscription->page} to {$context->acceptKey}: {$contained->failure->getMessage()}",
            );
        }
    }

    /**
     * @param PageSubscriptionContext $context Original subscriber, selected before checking access
     * @param ?TableViewportSubscription $viewport Original target window for a table effect
     * @param ?string $tableKey Table addressed by a publisher even when it had no window
     * @return ?PageSubscription Admitted current identity, null when absent, refused or tried whole
     * @throws Throwable When the page declaration or a source read fails unexpectedly
     */
    private function publicationSubscription(
        PageSubscriptionContext $context,
        ?TableViewportSubscription $viewport = null,
        ?string $tableKey = null,
    ): ?PageSubscription {
        $subscription = $context->subscription;
        $acceptKey = $context->acceptKey;
        if ($subscription === null || !$this->isFanOutCurrent($acceptKey, $viewport) || $this->isPageFanOutDeferred($acceptKey)
            || $this->triedWhole($context) || !$subscription->admitsPageAnswer($acceptKey)
        ) {
            return null;
        }
        // A registered mirror may still be waiting for its initial answer. Debt can only send a whole page.
        if ($subscription->awaitingFirstAnswer && !$context->router->hasPageDeliveryFailure($acceptKey)) {
            return null;
        }

        $page = $subscription->page;
        $config = $this->pageConfig($page) ?? BrowserPageConfig::fromArray([]);
        try {
            $allowed = $this->evaluatePageFanOutAccess($context, function () use ($page, $config, $acceptKey, $subscription): bool {
                if ($this->protectedModeLocksOut($acceptKey)) {
                    return false;
                }
                $this->assertPageSourcesReady($page);
                $this->validateParams($config->paramConfigs(), new PageRouteParams($subscription->stringParams()));

                return $this->pageGuardsAllow($page, $config, $acceptKey, $subscription->stringParams());
            });
        } catch (PageInternalErrorException $failure) {
            throw $failure;
        } catch (PageSubscriptionException) {
            return null;
        }
        if (!$allowed || !$this->isFanOutCurrent($acceptKey, $viewport)
            || ($tableKey !== null && $context->router->getTableViewport($acceptKey, $tableKey) !== $viewport)
        ) {
            return null;
        }
        if ($context->router->hasPageDeliveryFailure($acceptKey)) {
            $this->resendAddressedPageWhole($context);

            return null;
        }

        return $subscription;
    }

    /**
     * Records an addressed failure once, respecting any resource transition or earlier attempt in this flush.
     *
     * @param string $page Failed page
     * @param string $acceptKey Failed subscription
     * @param Throwable $failure Contained publisher failure; diagnostics stay in the journal
     */
    final protected function failPublication(string $page, string $acceptKey, Throwable $failure): void
    {
        $context = $this->publicationAddress($page, $acceptKey);
        if ($context !== null) {
            $this->failAddressedPublication($context, $failure);
        }
    }

    /**
     * @param PageSubscriptionContext $context Original address of the failed publication
     * @param Throwable $failure Contained publisher failure; diagnostics stay in the journal
     */
    final protected function failAddressedPublication(PageSubscriptionContext $context, Throwable $failure): void
    {
        $subscription = $context->subscription;
        $acceptKey = $context->acceptKey;
        if ($subscription === null || !$context->isCurrent() || $this->isPageFanOutDeferred($acceptKey)
            || $this->triedWhole($context)
        ) {
            return;
        }
        if (!$context->router->hasPageDeliveryFailure($acceptKey)) {
            Logger::error(
                "Browser publication failed: page={$subscription->page}, acceptKey={$acceptKey}, "
                    . 'exception=' . $failure::class . ", message={$failure->getMessage()}",
            );
        }
        $this->tellPageDeliveryFailed($context);
        $this->publishedWholeThisFlush[$acceptKey] = $context;
    }

    /**
     * Serves a whole page to a connection whose last word about it was that it had failed.
     *
     * A delta would land on nothing. Told its page failed, the client wipes the page scope and
     * the frames it was holding, so that a stale `admin: true` cannot outlive the error - and
     * the fan-out sends only the rows that changed. Handing it those rows would replace the
     * error with a page that has three fields on it and no way to say what is missing.
     *
     * The page is re-sent by the frame a subscribe is answered with, run on the agent serving
     * the subscription (HIL-1236): the verdict, then the page's hooks and its one answer with its
     * own part, its identity and the browser part. The browser part alone was half a page - the
     * page's own sections were out of reach from here - and the frames the page sends ahead of
     * its answer, wiped with the rest, never came back. The worker does that part
     * ({@see PageResender}). A whole answer pays the debt and a move ends it at the previous
     * address. Ordinary probes repeat neither the first error nor its log line; a deletion attempt
     * may report the current domain refusal. An unserved page or a thrown failure without an
     * existing debt is reported once and starts that debt.
     *
     * Contained the same way the row build above is, and for the same reason: this runs in the
     * second loop, where nothing stands between a throw and the worker's exit.
     *
     * @param PageSubscriptionContext $context Original address of the owed page
     * @param bool $reportRefusal Whether this deletion attempt may report its current domain refusal
     * @param bool $fromFanOut Whether this is source delivery during the browser flush
     * @param bool $reportMove Whether the source fact may end the old address with a verified move
     * @return list<ContainedFailure> A first thrown failure to log; empty for answers and debt probes
     */
    private function resendWholePage(
        PageSubscriptionContext $context,
        bool $reportRefusal = false,
        bool $fromFanOut = true,
        bool $reportMove = false,
    ): array {
        $router = $context->router;
        $acceptKey = $context->acceptKey;
        $subscription = $context->subscription;
        if ($subscription === null || !$context->isCurrent() || !$subscription->admitsPageAnswer($acceptKey)
            || ($fromFanOut && (isset($this->deferredPageFanOut[$acceptKey]) || $this->triedWhole($context)))
        ) {
            return [];
        }

        $this->publishedWholeThisFlush[$acceptKey] = $context;
        $page = $subscription->page;
        $owed = $router->hasPageDeliveryFailure($acceptKey);
        $failure = null;
        $previous = $this->activePageFanOut;
        try {
            $context = $fromFanOut ? $context->forFanOutAnswer($reportMove) : $context;
            $this->activePageFanOut = $fromFanOut ? $context : null;
            $outcome = $this->withinPageDelivery(
                $page,
                fn (): PageResendOutcome => $this->pageResender?->resendPage($page, $acceptKey, $subscription->stringParams(), $reportRefusal)
                    ?? PageResendOutcome::Unserved,
            );
        } catch (Throwable $failure) {
            $outcome = PageResendOutcome::Failed;
        } finally {
            $this->activePageFanOut = $previous;
        }

        $current = $context->currentAnswerRegistration();
        if ($current === null || ($outcome === PageResendOutcome::Unserved && $current !== $subscription)
            || ($fromFanOut && isset($this->deferredPageFanOut[$acceptKey]))
        ) {
            return [];
        }
        $resolved = $current === $subscription ? $context : new PageSubscriptionContext($router, $acceptKey, $current);
        $this->publishedWholeThisFlush[$acceptKey] = $resolved;

        if ($failure !== null) {
            if ($owed) {
                $router->markPageDeliveryFailure($acceptKey);

                return [];
            }
            $this->tellPageDeliveryFailed($resolved);

            return [new ContainedFailure(
                WorkerTickUnit::BROWSER_SUBSCRIPTION,
                "page={$page} acceptKey={$acceptKey}",
                $failure,
            )];
        }

        if ($outcome === PageResendOutcome::Answered || $outcome === PageResendOutcome::Moved) {
            // The answer's main frame pays the debt as it leaves the worker (SignalRouter::getNextQueuedSignal()).
            return [];
        }
        if ($owed || $outcome === PageResendOutcome::Failed) {
            // The debt survives every unsuccessful probe, including a refused verdict.
            $router->markPageDeliveryFailure($acceptKey);
        } elseif ($outcome === PageResendOutcome::Unserved) {
            Logger::error("Browser could not re-send a page nobody serves here: page={$page}, acceptKey={$acceptKey}");
            $this->tellPageDeliveryFailed($resolved);
        }

        return [];
    }

    /**
     * Tells one connection that its page could not be delivered, at most once per failure cycle.
     *
     * Until this frame existed the delivery paths failed in silence: the page a subscriber was
     * looking at simply stopped moving, with nothing on the wire to say so and no way for the
     * person in front of it to tell a broken node from a quiet one. It reuses the subscription
     * error frame rather than inventing a name, because the client already knows how to show
     * one. Its public wording comes from the status catalog; diagnostic text stays in the journal.
     *
     * Once per failure cycle and not once per failure. The defect is in a declaration or in the
     * wiring, so it is present on every flush; a frame per flush would be ten a second for as
     * long as it lasted. When a paying page answer is already in flight, the first failure during
     * that flight stages the page release onto that answer and queues one subscription_page_error
     * behind it: if the answer leaves, the release and error follow it (keeping the debt standing);
     * if the answer is canceled, both are dropped with it.
     *
     * @param PageSubscriptionContext $context Original address receiving the error
     */
    private function tellPageDeliveryFailed(PageSubscriptionContext $context): void
    {
        if (!$context->isCurrent()) {
            return;
        }
        $payer = $context->router->pageDeliveryFailurePayer($context->acceptKey);
        if (!$context->router->markPageDeliveryFailure($context->acceptKey)) {
            return;
        }

        $page = $context->subscription->page;
        $acceptKey = $context->acceptKey;
        $release = function () use ($context, $page, $acceptKey): void {
            if (!$context->isCurrent()) {
                return;
            }
            try {
                if ($this->pageResender instanceof PageDeliveryReleaser) {
                    $this->pageResender->releaseFailedPageDelivery($page, $acceptKey);
                }
            } catch (Throwable $failure) {
                Logger::error("Browser release after delivery failure failed: page={$page}, acceptKey={$acceptKey}, {$failure->getMessage()}");
            }
        };
        if ($payer !== null) {
            $payer->stage($release);
        } else {
            $release();
            if (!$context->isCurrent()) {
                return;
            }
        }

        try {
            $this->queueAddressedTableSignal(
                SignalConstants::SUBSCRIPTION_PAGE_ERROR,
                PageSubscriptionErrorSignalData::forStatus(
                    page: $page,
                    httpCode: HttpConstants::HTTP_INTERNAL_ERROR,
                    errorCode: self::DELIVERY_FAILURE_CODE,
                    translationRevision: TabTranslationDecision::capture($acceptKey)?->revision,
                ),
                $acceptKey,
                $context,
                behind: $payer,
            );
        } catch (InvalidArgumentException $e) {
            // The frame that says the page failed could not be named, which is a mistake in the
            // constant above rather than anything about this subscription. Raising it here would
            // replace a page that does not update with a worker that does not run.
            Logger::error("Browser delivery error frame could not be sent: page={$page}, error={$e->getMessage()}");
        }
    }

    /**
     * Delivers one subscription's own page answer or collects its browser rows for one source change.
     *
     * Split out of {@see self::emitBrowserSignals()} so the fan-out can catch a broken
     * declaration around exactly one subscription: the loop body is the unit that has
     * to survive on its own, and a `try` wrapped around the whole flush would drop every
     * other subscriber's data along with the offender's.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Collected
     *     rows, keyed by accept key, page and browser key
     * @param WeakMap<PageSubscription, array{SignalRouter, bool}> $guardAllows Memoized verdict for each judged record
     * @param SourceChange $change Grouped DB/RT source change
     * @param string $acceptKey Subscriber accept key
     * @param PageSubscription $subscription Page subscription record captured before fan-out
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DbCollectionNotReadableException When a database anchor is not readable here
     * @throws RtCollectionNotReadableException When a runtime anchor is not readable here
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws Throwable When an own-page observer cannot match a fact
     */
    private function addBrowserChange(
        array &$signalTables,
        WeakMap $guardAllows,
        SourceChange $change,
        string $acceptKey,
        PageSubscription $subscription,
    ): void {
        if ($subscription->retainedForRestart && ($subscription->admittedIdentity === null
            || $subscription->admittedIdentity != PageHandoffIdentity::current($acceptKey))
        ) {
            return;
        }
        $page = $subscription->page;
        $pageParams = $subscription->stringParams();
        $pageConfig = $this->pageConfig($page);
        $allowed = $pageConfig === null || $this->judgePageFanOut($guardAllows, $pageConfig, $acceptKey, $subscription, $pageParams);
        if (!$this->isFanOutCurrent($acceptKey)) {
            return;
        }
        if (!$allowed) {
            // The first refusal never left. Ask the subscribe path to judge it again, including this guard.
            if ($subscription->owesOpeningRefusal($acceptKey) && $this->observesTranslationChange($acceptKey, $subscription, $change)) {
                unset($signalTables[$acceptKey]);
                $this->resendPageWhole($page, $acceptKey);
            }
            return;
        }

        $observed = $this->observesOwnPageChange($page, $acceptKey, $change)
            || $this->observesPersonPageChange($page, $acceptKey, $change)
            || $this->observesTranslationChange($acceptKey, $subscription, $change);
        if (!$this->isFanOutCurrent($acceptKey)) {
            return;
        }
        if ($observed) {
            unset($signalTables[$acceptKey]);
            if ($subscription->retainedForRestart) {
                Hilos::$sr->markPageDeliveryFailure($acceptKey);
            } else {
                $this->resendPageWhole($page, $acceptKey);
            }

            return;
        }

        if ($subscription->retainedForRestart || $pageConfig?->signalName === null) {
            return;
        }

        if (($page === HilosPageConstants::HILOS_STATUS && AbstractHilosStatusPage::observesOverviewChange($change))
            || ($page === HilosPageConstants::HILOS_I18N && AbstractHilosI18nPage::observesOverviewChange($change))
            || ($page === HilosPageConstants::HILOS_SECURITY && AbstractHilosSecurityPage::observesOverviewChange($change))
            || ($page === HilosPageConstants::HILOS_INTEGRATIONS && AbstractHilosIntegrationsPage::observesOverviewChange($change))
            || ($page === HilosPageConstants::HILOS_CHANGE_LOG && AbstractHilosChangeLogDashboardPage::observesOverviewChange($change))
        ) {
            unset($signalTables[$acceptKey]);
            $this->resendPageWhole($page, $acceptKey);

            return;
        }

        if (Hilos::$sr?->hasPageDeliveryFailure($acceptKey) === true) {
            if ((($page === HilosPageConstants::HILOS_PUBLIC_CONTACTS || $page === HilosPageConstants::HILOS_CONTACTS)
                    && AbstractHilosPublicContactsPage::observesIntroLineChange($change))
                || ($page === HilosPageConstants::HILOS_INTEGRATIONS_SECRETS && ModelProviderServiceKeys::codeForChange($change) !== null)
            ) {
                $this->resendPageWhole($page, $acceptKey);
                unset($signalTables[$acceptKey]);

                return;
            }

            foreach ($this->pageBindings($page) as $pageBinding) {
                $browserConfig = $this->browserConfig($pageBinding->browserKey);
                if ($browserConfig === null || !$this->browserObservesChange($browserConfig, $change)) {
                    continue;
                }

                // A page can owe its first answer before any viewport exists. Try the full
                // answer on its own source fact, before a window or progress frame can leave.
                // The answer includes every change already recorded for this flush.
                $this->resendPageWhole($page, $acceptKey);
                unset($signalTables[$acceptKey]);

                break;
            }

            return;
        }

        $viewer = $this->isPageViewer($page, $acceptKey);
        foreach ($this->pageBindings($page) as $pageBinding) {
            if (!$this->isFanOutCurrent($acceptKey)) {
                return;
            }
            $browserKey = $pageBinding->browserKey;

            $viewportTable = $this->viewportTable($browserKey);
            if ($viewportTable !== null) {
                $viewport = Hilos::$sr?->getTableViewport($acceptKey, $browserKey);
                if ($viewport !== null) {
                    // Contained per window rather than per subscription: whatever this table's live
                    // road throws freezes this one window and says so, and the page, its lists and
                    // the neighboring tables go on living. A window frozen earlier in this flush is
                    // left alone until the flush ends, catch-up included. The bar is not part of the
                    // window and goes out either way.
                    if (!$this->windowSetAside($acceptKey, $viewport)) {
                        try {
                            $this->emitViewportDelta($viewportTable, $viewport, $change, $acceptKey, $page, $browserKey);
                        } catch (Throwable $e) {
                            $this->freezeViewport(
                                $page,
                                $acceptKey,
                                $viewport,
                                "Viewport fan-out froze a window whose live road failed: table={$browserKey}, "
                                    . "page={$page}, acceptKey={$acceptKey}, "
                                    . "source={$change->kind}:{$change->sourceKey}#{$change->sourceId}, "
                                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
                            );
                        }
                    }
                    $this->emitTableProgress($viewportTable, $viewport, $change, $acceptKey, $page, $browserKey);
                }
                // A viewport table is delivered only through its window and deltas; with or
                // without an active viewport it never uses the page_response table fan-out.
                // Lists and data are not viewport tables and fall through to the declarative
                // path below. Their throws are not contained here: they reach the subscription's
                // own trap in emitBrowserSignals() and fail the page, as they always did.
                continue;
            }

            $browserConfig = $this->browserConfig($browserKey);
            if ($browserConfig === null || !$this->browserObservesChange($browserConfig, $change)) {
                continue;
            }

            if ($change->mutationType === TableMutationType::Clear) {
                $this->addBrowserClear($signalTables, $acceptKey, $page, $browserKey);
                continue;
            }

            $browserParams = $this->browserParams($pageBinding, $acceptKey, $pageParams);
            $rowKeys = $this->rowKeysForChange($browserConfig, $change, $acceptKey, $pageParams, $browserParams, $viewer);
            $anchorRowKey = $this->selfAnchoredListRowKey(
                $browserConfig,
                $acceptKey,
                $pageParams,
                $browserParams,
            );
            if ($anchorRowKey !== null) {
                $rowKeys = in_array($anchorRowKey, $rowKeys, true) ? [$anchorRowKey] : [];
            }
            if ($rowKeys === []) {
                continue;
            }

            foreach ($rowKeys as $rowKey) {
                if (
                    in_array($this->browserKind($browserKey), [BrowserSourceKind::DATA, BrowserSourceKind::LIST], true)
                    && !$this->browserRowKeyMatchesScope(
                        $browserKey, $browserConfig, $change, $rowKey, $acceptKey, $pageParams, $browserParams,
                    )
                ) {
                    continue;
                }

                $row = $this->buildBrowserRow(
                    browserKey: $browserKey,
                    browserConfig: $browserConfig,
                    rowKey: $rowKey,
                    acceptKey: $acceptKey,
                    pageParams: $pageParams,
                    browserParams: $browserParams,
                    joinedItems: [],
                    viewer: $viewer,
                );

                if ($row === null) {
                    $this->addBrowserDelete($signalTables, $acceptKey, $page, $browserKey, $rowKey);
                    continue;
                }

                $this->addBrowserRow($signalTables, $acceptKey, $page, $browserKey, $rowKey, $row);
            }
        }
    }

    /**
     * Collects one subscription's answer to a freshness move in one RT collection.
     *
     * The shape of {@see self::addBrowserChange()} and deliberately not that method: the two
     * questions differ in what reaches the reader. A table serving a window is told which of
     * its shown rows changed freshness and nothing else — the values did not move, and a
     * content delta would either wait behind the Apply gate (leaving a frozen number looking
     * fresh until it is pressed) or, sent live, resolve everything the reader has not accepted
     * yet. A table without a window has no gate at all, so its row simply goes out whole with
     * the list inside it (HIL-800).
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Collected
     *     rows, keyed by accept key, page and browser key
     * @param WeakMap<PageSubscription, array{SignalRouter, bool}> $guardAllows Memoized verdict for each judged record
     * @param string $collectionKey RT collection whose rows froze or thawed
     * @param list<string> $stateIds Rows of that collection whose freshness moved
     * @param string $acceptKey Subscriber accept key
     * @param PageSubscription $subscription Page subscription record captured before fan-out
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function addBrowserStaleness(
        array &$signalTables,
        WeakMap $guardAllows,
        string $collectionKey,
        array $stateIds,
        string $acceptKey,
        PageSubscription $subscription,
    ): void {
        $page = $subscription->page;
        $pageConfig = $this->pageConfig($page);
        if ($pageConfig?->signalName === null) {
            return;
        }

        $pageParams = $subscription->stringParams();
        if (!$this->judgePageFanOut($guardAllows, $pageConfig, $acceptKey, $subscription, $pageParams)
            || !$this->isFanOutCurrent($acceptKey)
        ) {
            return;
        }

        if ($page === HilosPageConstants::HILOS_STATUS
            && in_array($collectionKey, [
                HilosStatusComponent::RT_COLLECTION, ProtectedModeRuntime::RT_ITEM, HilosStatusMaintenance::RT_COLLECTION,
            ], true)) {
            unset($signalTables[$acceptKey]);
            $this->resendPageWhole($page, $acceptKey);

            return;
        }

        if (Hilos::$sr?->hasPageDeliveryFailure($acceptKey) === true) {
            if (in_array($collectionKey, $this->rtSourceKeysOfPage($page), true)) {
                $this->resendPageWhole($page, $acceptKey);
                unset($signalTables[$acceptKey]);
            }

            return;
        }

        $viewer = $this->isPageViewer($page, $acceptKey);
        foreach ($this->pageBindings($page) as $pageBinding) {
            if (!$this->isFanOutCurrent($acceptKey)) {
                return;
            }
            $browserKey = $pageBinding->browserKey;

            $viewportTable = $this->viewportTable($browserKey);
            if ($viewportTable !== null) {
                // A viewport table is delivered only through its window, exactly as it is for a
                // content change: with no window open there is nowhere for this to land, and it
                // never falls through to the page_response fan-out below.
                $viewport = Hilos::$sr?->getTableViewport($acceptKey, $browserKey);
                if ($viewport === null) {
                    continue;
                }

                // Contained per window for the reason a content change is (addBrowserChange()).
                foreach ($stateIds as $stateId) {
                    if ($this->windowSetAside($acceptKey, $viewport)) {
                        break;
                    }

                    try {
                        $this->emitViewportStaleness(
                            $viewportTable,
                            $viewport,
                            SourceChange::rtUpdated($collectionKey, $stateId, []),
                            $acceptKey,
                            $page,
                            $browserKey,
                        );
                    } catch (Throwable $e) {
                        $this->freezeViewport(
                            $page,
                            $acceptKey,
                            $viewport,
                            "Viewport fan-out froze a window whose live road failed: table={$browserKey}, "
                                . "page={$page}, acceptKey={$acceptKey}, source={$collectionKey}#{$stateId}, "
                                . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                                . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
                        );
                    }
                }

                continue;
            }

            $browserConfig = $this->browserConfig($browserKey);
            if ($browserConfig === null) {
                continue;
            }

            $browserParams = $this->browserParams($pageBinding, $acceptKey, $pageParams);
            foreach ($stateIds as $stateId) {
                $rowKey = $this->staleRowKey($browserConfig, $collectionKey, $stateId, $browserParams);
                if ($rowKey === null) {
                    continue;
                }

                $row = $this->buildBrowserRow(
                    browserKey: $browserKey,
                    browserConfig: $browserConfig,
                    rowKey: $rowKey,
                    acceptKey: $acceptKey,
                    pageParams: $pageParams,
                    browserParams: $browserParams,
                    joinedItems: [],
                    viewer: $viewer,
                );
                if ($row !== null) {
                    $this->addBrowserRow($signalTables, $acceptKey, $page, $browserKey, $rowKey, $row);
                }
            }
        }
    }

    /**
     * Tells one window that a row it shows changed which of its sources are current.
     *
     * The row is rebuilt through the table's own mutation builder — the same door a content
     * delta comes through — so the table names its own frozen slots; a typed table assembles
     * its fragments itself, and one of them can be a summary over many runtime rows. The row
     * is then thrown away: what goes out is the list alone, and the values the reader is
     * looking at are left exactly as they are (Flow F3).
     *
     * The delivered digest is not touched, and does not need to be: freshness is kept out of
     * it on purpose ({@see TableViewportSubscription::digest()}), so this row is still the
     * row the connection was given.
     *
     * A table that refuses to build the row freezes this window and says so — a line in the log
     * and one table_viewport_frozen frame to the connection ({@see self::freezeViewport()}) —
     * rather than telling the subscriber its page failed. Freshness is the least of what a page
     * carries, and taking the page down over it would be the wrong trade
     * ({@see self::emitViewportDelta()} contains its build for the same reason). Only the window
     * holding the row freezes when the table names that row without building it
     * ({@see self::rowKeyOfUnbuiltChange()}): a window that holds it neither among its rows nor in
     * focus lives on and skips the move, with no recount, since freshness moves no number, and the
     * journal is told once per flush ({@see self::$skippedThisFlush}). A window owed
     * whole — frozen earlier or refused — that this build reaches without a throw is caught up
     * instead of marked: the rows under the marks are the ones the tab holds, and the whole window
     * replaces them ({@see self::catchUpOwedWindow()}).
     *
     * A {@see WindowScopedViewportTable} may rebuild several rows of this window from one address;
     * each row the window holds is told its own list.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param SourceChange $address Address of the runtime row whose freshness moved
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @throws InvalidArgumentException When a catch-up frame cannot be named
     */
    private function emitViewportStaleness(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        SourceChange $address,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        $staleRows = [];
        try {
            $mutations = $this->viewportMutations($table, $viewport, $address);
            $owesCatchUp = $mutations !== [] && Hilos::$sr?->isTableWindowOwed($acceptKey, $browserKey) === true;
            if (!$owesCatchUp) {
                foreach ($mutations as $mutation) {
                    if ($mutation->row !== null && $viewport->hasRow((string) $mutation->rowKey)) {
                        $staleRows[] = [$mutation->rowKey, $this->staleSourcesOfRow($table->browserRow($mutation->row))];
                    }
                }
            }
        } catch (Throwable $e) {
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return;
            }
            $rowKey = $this->rowKeyOfUnbuiltChange($table, $address);
            if ($rowKey !== null && !$this->windowHoldsRow($viewport, $acceptKey, $browserKey, $rowKey)) {
                // Freshness moves no number, so a window without the row is owed nothing at all.
                $skipKey = "stale\0{$browserKey}\0{$address->kind}\0{$address->sourceKey}\0{$address->sourceId}";
                if (!isset($this->skippedThisFlush[$skipKey])) {
                    $this->skippedThisFlush[$skipKey] = true;
                    Logger::error(
                        'Viewport staleness skipped a row the table failed to build in windows that do not hold it: '
                            . "table={$browserKey}, row={$rowKey}, source={$address->sourceKey}#{$address->sourceId}, "
                            . 'exception=' . $e::class . ", message={$e->getMessage()}",
                    );
                }

                return;
            }

            $this->freezeViewport(
                $page,
                $acceptKey,
                $viewport,
                "Viewport staleness skipped a row the table failed to build: table={$browserKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, "
                    . "source={$address->sourceKey}#{$address->sourceId}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}",
            );

            return;
        }

        if ($owesCatchUp) {
            $this->catchUpOwedWindow($table, $viewport, $page, $acceptKey, $browserKey);

            return;
        }

        foreach ($staleRows as [$rowKey, $staleSources]) {
            $this->queueAddressedTableSignal(
                SignalTypeConstants::TABLE_VIEWPORT_DELTA,
                TableViewportDeltaDTO::rowStale($page, $browserKey, $rowKey, $staleSources),
                $acceptKey,
                window: $viewport,
            );
        }
    }

    /**
     * Resolves the browser row one RT row of a frozen collection belongs to.
     *
     * The trigger fields a row source may declare are deliberately not consulted: they name
     * the fields of the source whose change should rebuild the row, and freshness is not one
     * of them — asked, they would answer no every time and the mark would never leave here
     * ({@see self::rowConfigTriggersOnChange()}). The address handed to the row-key reader is
     * an address and nothing more: it names the collection and the row, carries no fields, and
     * never leaves this method.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config of the bound table
     * @param string $collectionKey RT collection whose row froze or thawed
     * @param string $stateId Row of that collection
     * @param array<string, mixed> $browserParams Resolved table params
     * @return int|string|null Browser row key, or null when this table draws no row from it
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When the source collection cannot be loaded
     * @throws LogicException When a database collection is not configured with its class constants
     */
    private function staleRowKey(
        BrowserSourceConfig $browserConfig,
        string $collectionKey,
        string $stateId,
        array $browserParams,
    ): int|string|null {
        $address = SourceChange::rtUpdated($collectionKey, $stateId, []);
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
            if (!is_array($source)
                || $this->sourceType($source) !== SourceChange::KIND_RT
                || $this->sourceKey($source) !== $collectionKey
            ) {
                continue;
            }

            $rowKey = $this->rowKeyValue($rowConfig, $address, $browserParams, $address->row);
            if ($rowKey !== null) {
                return $rowKey;
            }
        }

        return null;
    }

    /**
     * Computes a declared browser field for a logical table row.
     *
     * The framework computes the fields of its own browser tables - the scheduled deletion's
     * date, a person's presence and session count, whether a password is set and its address
     * while unconfirmed ({@see HilosUserDetailBrowserTable}) - and a project's browser context
     * overrides this for the computed names of its own tables, handing every other name back
     * here. The branches go by the field's name alone, not by the table, so a project row that
     * names one of these fields over the same sources is served by the same branch. Unknown
     * computed fields resolve to null.
     *
     * @param string $browserKey Browser table key
     * @param string $field Computed field name
     * @param int|string $rowKey Logical browser table row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params for this page subscription
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return mixed Computed browser field value, or null when the field is unknown
     * @throws PageInternalErrorException When a computed field cannot be resolved
     * @throws RtActionsStateCollectionNullException When a project's runtime field source is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    protected function computeBrowserField(
        string $browserKey,
        string $field,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $sources,
    ): mixed {
        if (
            $field === HilosUserPresenceSummary::presence
            || $field === HilosUserPresenceSummary::onlineSessionCount
            || $field === HilosUserPresenceSummary::openSessionCount
        ) {
            return $this->computeUserPresenceField($field, $rowKey);
        }

        if ($field === HilosMergeCandidatesTable::FIELD_HAS_PASSWORD) {
            try {
                return Hilos::$db->identities->findPasswordByUser((int) $rowKey) !== null;
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Password presence could not be resolved', $exception);
            }
        }

        if ($field === HilosMergeCandidatesTable::FIELD_HAS_SECOND_FACTOR) {
            try {
                return Hilos::$db->secondFactors->confirmedOf((int)$rowKey) !== [];
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Second-factor presence could not be resolved', $exception);
            }
        }

        if ($field === HilosMergeCandidatesTable::FIELD_UNVERIFIED_PASSWORD_ADDRESS) {
            try {
                return HilosMergeCandidatesTable::unverifiedPasswordAddress(
                    Hilos::$db->identities->findPasswordByUser((int) $rowKey),
                );
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Unverified password address could not be resolved', $exception);
            }
        }

        if ($field === HilosUserTableRow::FIELD_DELETION_EFFECTIVE_AT || $field === HilosUserTableRow::FIELD_DELETION_GRACE_DAYS) {
            try {
                $deletion = Hilos::$db->accountDeletions->liveOf((int) $rowKey);

                return $field === HilosUserTableRow::FIELD_DELETION_GRACE_DAYS
                    ? $deletion?->deletionGraceDays
                    : ($deletion === null ? null : $deletion->effectiveAt);
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Account deletion date could not be resolved', $exception);
            }
        }

        if ($field === HilosUserTableRow::FIELD_MERGED_INTO) {
            try {
                return Hilos::$db->userMerges->liveSurvivorOf((int) $rowKey);
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Merge target could not be resolved', $exception);
            }
        }

        // Computed beside the id rather than joined by it: a joined row is held to the row key of
        // the person shown, and the survivor is somebody else. Read when the row is built, so a
        // rename of the survivor reaches an open page of the merged account on its next build.
        if ($field === HilosUserTableRow::FIELD_MERGED_INTO_NAME) {
            try {
                $survivorId = Hilos::$db->userMerges->liveSurvivorOf((int) $rowKey);
                if ($survivorId === null || !isset(Hilos::$db->users[$survivorId])) {
                    return null;
                }

                return Hilos::$db->users[$survivorId]->name;
            } catch (DatabaseException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Merge target name could not be resolved', $exception);
            }
        }

        if ($browserKey === LanguageCardBrowserData::DATA && $field === LanguageCardBrowserData::FIELD_SUMMARY) {
            try {
                return Hilos::$db->languages->cardSummary((int)$rowKey)->toArray();
            } catch (HilosException $exception) {
                throw new PageInternalErrorException('Language card summary could not be resolved', $exception);
            }
        }

        if ($browserKey === CountryCardBrowserData::DATA && $field === CountryCardBrowserData::FIELD_SUMMARY) {
            try {
                return Hilos::$db->countries->cardSummary((int)$rowKey, TabTranslations::forConnection($acceptKey))->toArray();
            } catch (HilosException $exception) {
                throw new PageInternalErrorException('Country card summary could not be resolved', $exception);
            }
        }

        if ($browserKey === HilosPublicContactsBrowserList::LIST
            && ($field === HilosPublicContactsBrowserList::FIELD_ICON || $field === HilosPublicContactsBrowserList::FIELD_HREF)
        ) {
            try {
                $contact = Hilos::$db->contacts[(int) $rowKey];

                return $field === HilosPublicContactsBrowserList::FIELD_ICON ? $contact->icon() : $contact->href();
            } catch (DatabaseException|ValidationException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Contact link field could not be resolved', $exception);
            }
        }

        if ($browserKey === HilosAdminContactsBrowserList::LIST
            && ($field === HilosAdminContactsBrowserList::FIELD_ICON
                || $field === HilosAdminContactsBrowserList::FIELD_HREF
                || $field === HilosAdminContactsBrowserList::FIELD_TYPE_LABEL)
        ) {
            try {
                $contact = Hilos::$db->contacts[(int) $rowKey];

                return match ($field) {
                    HilosAdminContactsBrowserList::FIELD_ICON => $contact->icon(),
                    HilosAdminContactsBrowserList::FIELD_HREF => $contact->href(),
                    HilosAdminContactsBrowserList::FIELD_TYPE_LABEL => $contact->contactType()->label(),
                };
            } catch (DatabaseException|ValidationException|InvalidArgumentException|LogicException $exception) {
                throw new PageInternalErrorException('Contact link field could not be resolved', $exception);
            }
        }

        return null;
    }

    /**
     * Computes a person's presence, connection count or distinct session count from the mounted source.
     *
     * The connections are read under the key the framework holds for them
     * ({@see HilosUserDetailBrowserTable::CONNECTIONS}), the way the people list reads its own
     * presence source. A project that mounts nothing there, or mounts a collection that does not
     * report presence, gets null rather than a refusal: the card then draws the person as
     * offline, as a project without a connections collection always has.
     *
     * @param string $field Presence summary field name
     * @param int|string $rowKey User id row key
     * @return mixed Summary field value, or null when no presence source is mounted under the key
     * @throws PageInternalErrorException When the connections cannot read their runtime state
     */
    private function computeUserPresenceField(string $field, int|string $rowKey): mixed
    {
        $userId = (int) $rowKey;
        if ($userId <= 0 || (string) $userId !== (string) $rowKey) {
            return null;
        }

        try {
            $source = Hilos::$rt?->{HilosUserDetailBrowserTable::CONNECTIONS};
        } catch (RtCollectionNotFoundException|OutOfBoundsException) {
            return null;
        }
        if (!$source instanceof HilosPresenceSource) {
            return null;
        }

        try {
            $summary = $source->summaryForUser($userId);
        } catch (HilosException $exception) {
            throw new PageInternalErrorException('Presence could not be resolved', $exception);
        }

        return match ($field) {
            HilosUserPresenceSummary::presence => $summary->presence,
            HilosUserPresenceSummary::onlineSessionCount => $summary->onlineSessionCount,
            HilosUserPresenceSummary::openSessionCount => $summary->openSessionCount,
            default => null,
        };
    }

    /**
     * Resolves browser metadata for one page.
     *
     * Reads page metadata from the active project topology registry.
     * Page-table bindings are resolved separately.
     *
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Browser page metadata, or null when absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        $hilosClass = $this->hilosClass;
        $pageClass = $hilosClass::PAGES[$page] ?? null;
        if (!is_string($pageClass)) {
            return null;
        }

        /** @var array<string, mixed> $config */
        $config = $pageClass::BROWSER;

        return BrowserPageConfig::fromArray($config);
    }

    /**
     * Resolves one of a page's tables by the key a request named, or refuses the name.
     *
     * Both halves are topology: the key has to stand among the page's table bindings in
     * {@see Hilos::PAGE_TABLES}, and the table is the one registered under it. A key bound to
     * another page, or a table that serves no windows, answers null - the caller refuses it.
     *
     * @param string $page Page the request was sent to
     * @param string $tableKey Table key the request named
     * @return ?ViewportTable The page's table under that key, or null when the page has none
     */
    final public function pageViewportTable(string $page, string $tableKey): ?ViewportTable
    {
        $hilosClass = $this->hilosClass;
        $tables = $hilosClass::PAGE_TABLES[$page] ?? [];
        if (!is_array($tables) || !array_key_exists($tableKey, $tables)) {
            return null;
        }

        $table = Hilos::$table?->get($tableKey);

        return $table instanceof ViewportTable ? $table : null;
    }

    /**
     * Checks the active page address and its rule for the proposed window subject.
     * Callers resolve the table binding with {@see self::pageViewportTable()}.
     *
     * @param string $page Page the window is addressed to
     * @param string $acceptKey Connection requesting or holding the window
     * @param TableViewportSubscription $viewport Window whose subject is checked
     * @return bool Whether the active address admits the viewport subject
     */
    final public function pageAcceptsTableViewport(string $page, string $acceptKey, TableViewportSubscription $viewport): bool
    {
        if (Hilos::$sr?->pageSubscription($acceptKey)?->page !== $page) {
            return false;
        }

        $pageClass = $this->hilosClass::PAGES[$page] ?? AbstractPage::class;
        try {
            return $pageClass::acceptsTableViewport($acceptKey, $viewport);
        } catch (InvalidPageRouteParamException | MissingPageRouteParamException) {
            return false;
        } catch (Throwable $failure) {
            Logger::error(
                "Table viewport subject could not be checked: page={$page}, table={$viewport->tableKey}, error={$failure->getMessage()}",
            );

            return false;
        }
    }

    /**
     * Resolves page table bindings from project topology.
     *
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        $hilosClass = $this->hilosClass;
        $lists = $hilosClass::PAGE_LISTS[$page] ?? [];
        $tables = $hilosClass::PAGE_TABLES[$page] ?? [];
        $data = $hilosClass::PAGE_DATA[$page] ?? [];
        $bindings = (is_array($lists) ? $lists : [])
            + (is_array($tables) ? $tables : [])
            + (is_array($data) ? $data : []);

        return BrowserPageBindings::fromArray($bindings);
    }

    /**
     * Names the RT collections one page reads, from topology alone.
     *
     * Asked before the page runs and by a caller that must not run it: a worker has to hold a
     * collection before a subscription can be answered out of it, and finding out what a page
     * reads by letting it read is the one order that cannot work. Topology carries the answer
     * already - every source a page's rows draw from is declared - so this walks the same
     * declarations {@see TopologyValidator} judges rather than any live state.
     *
     * What the page's TABLES draw from, which is not everything it reads: a collection the page
     * depends on without showing a row of it is named by {@see AbstractPage::READS_RT}, and the
     * two lists add up.
     *
     * @param string $page Page name from the subscription mirror
     * @return list<string> RT collection keys the page reads, each named once
     */
    final public function rtSourceKeysOfPage(string $page): array
    {
        return $this->sourceKeysOfPage($page, BrowserSourceType::RT);
    }

    /**
     * Names the DB collections one page reads, from topology alone.
     *
     * The database twin of the method above, and asked in the same breath and the same order
     * (HIL-750). What a worker owes a DB collection is not a copy - the rows are in the shared
     * database - but the master's word that frames about it are addressed here, and until that
     * word arrives a read is refused exactly as a runtime one is.
     *
     * What the page's TABLES read, which is not everything it reads: an action reaching past its
     * own tables is named by {@see AbstractPage::READS_DB}, and the two lists add up.
     *
     * @param string $page Page name from the subscription mirror
     * @return list<string> DB collection keys the page reads, each named once
     */
    final public function dbSourceKeysOfPage(string $page): array
    {
        return $this->sourceKeysOfPage($page, BrowserSourceType::DB);
    }

    /**
     * Walks the topology of one page and names the collections of one source kind it draws from.
     *
     * One walk for both kinds rather than a walk each, because the two answers are read off the
     * same declarations at the same moment: a copy of it per kind would be two places to keep
     * in step with a topology shape that neither of them owns.
     *
     * @param string $page Page name from the subscription mirror
     * @param string $sourceType Source kind to name the collections of, a constant of {@see BrowserSourceType}
     * @return list<string> Collection keys of that kind the page reads, each named once
     */
    private function sourceKeysOfPage(string $page, string $sourceType): array
    {
        $collectionKeys = [];
        foreach ($this->resolveBrowserPageBindings($page) as $binding) {
            $sourceConfig = $this->topologySourceConfig($binding->browserKey);
            if ($sourceConfig === null) {
                continue;
            }

            foreach ($sourceConfig->rowConfigs() as $rowConfig) {
                $source = $rowConfig[BrowserFieldKey::SOURCE] ?? null;
                if (!is_array($source) || $this->sourceType($source) !== $sourceType) {
                    continue;
                }

                $collectionKey = $this->sourceKey($source);
                if ($collectionKey !== null && !in_array($collectionKey, $collectionKeys, true)) {
                    $collectionKeys[] = $collectionKey;
                }
            }
        }

        return $collectionKeys;
    }

    /**
     * Resolves the browser config one page binding names, from topology alone.
     *
     * A browser-only source and a table registered in TABLES alike: a page showing a registered
     * table draws its rows from that table's sources exactly as it would from a browser-only one,
     * and walking past it left the page subscribed without interest in them - a collection nobody
     * else on the worker read was then refused and the table never drew (HIL-376). Unlike
     * {@see self::browserConfig()} it asks the facade's constants and not the live table context,
     * because the walk promises an answer out of declarations rather than out of live state.
     *
     * @param string $browserKey Browser source or registered table key
     * @return ?BrowserSourceConfig Browser config of the bound source, or null when topology names none
     */
    private function topologySourceConfig(string $browserKey): ?BrowserSourceConfig
    {
        $browserConfig = $this->resolveBrowserOnlyConfig($browserKey);
        if ($browserConfig !== null) {
            return $browserConfig;
        }

        $tableClass = $this->hilosClass::TABLES[$browserKey] ?? null;
        if (!is_string($tableClass)) {
            return null;
        }

        /** @var array<string, mixed> $tableBrowserConfig */
        $tableBrowserConfig = $tableClass::BROWSER;

        return BrowserSourceConfig::fromArray($tableBrowserConfig);
    }

    /**
     * Resolves a browser-only table config.
     *
     * Returning null lets the generic table context fallback resolve ordinary
     * registered table metadata without requiring it for browser-only topology.
     *
     * @param string $browserKey Browser table key
     * @return ?BrowserSourceConfig Browser-only table config, or null when absent
     */
    protected function resolveBrowserOnlyConfig(string $browserKey): ?BrowserSourceConfig
    {
        $hilosClass = $this->hilosClass;
        $tableClass = $hilosClass::BROWSER_LISTS[$browserKey]
            ?? $hilosClass::BROWSER_TABLES[$browserKey]
            ?? $hilosClass::BROWSER_DATA[$browserKey]
            ?? null;
        if (!is_string($tableClass)) {
            return null;
        }

        /** @var array<string, mixed> $config */
        $config = $tableClass::BROWSER;

        return BrowserSourceConfig::fromArray($config);
    }

    /**
     * Returns browser metadata for one page.
     *
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Browser page metadata
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    private function pageConfig(string $page): ?BrowserPageConfig
    {
        return $this->resolveBrowserPageConfig($page);
    }

    /**
     * Returns page table bindings from project topology.
     *
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    private function pageBindings(string $page): BrowserPageBindings
    {
        return $this->resolveBrowserPageBindings($page);
    }

    /**
     * Returns a browser table config from browser-only or registered table metadata.
     *
     * @param string $browserKey Browser or table context key
     * @return ?BrowserSourceConfig Browser source config
     */
    private function browserConfig(string $browserKey): ?BrowserSourceConfig
    {
        $browserConfig = $this->resolveBrowserOnlyConfig($browserKey);
        if ($browserConfig !== null) {
            return $browserConfig;
        }

        if (Hilos::$table === null) {
            return null;
        }

        $table = Hilos::$table->get($browserKey);
        if ($table === null) {
            return null;
        }

        /** @var array<string, mixed> $tableBrowserConfig */
        $tableBrowserConfig = $table::BROWSER;

        return BrowserSourceConfig::fromArray($tableBrowserConfig);
    }

    /**
     * Resolves the kind of a page-bound source, deciding its payload section.
     *
     * A source with no resolvable class — a project hook that returns an inline
     * config — is a table.
     *
     * @param string $browserKey Browser source key
     * @return string One of the BrowserSourceKind constants
     */
    private function browserKind(string $browserKey): string
    {
        $class = $this->resolveSourceClass($browserKey);

        return $class !== null ? $this->sourceKind($class) : BrowserSourceKind::TABLE;
    }

    /**
     * Resolves the declaring class of a page-bound source, when registered.
     *
     * @param string $browserKey Browser source key
     * @return ?string Source class name, or null when resolved without a class
     */
    private function resolveSourceClass(string $browserKey): ?string
    {
        $tableClass = $this->hilosClass::BROWSER_LISTS[$browserKey]
            ?? $this->hilosClass::BROWSER_TABLES[$browserKey]
            ?? $this->hilosClass::BROWSER_DATA[$browserKey]
            ?? null;
        if (is_string($tableClass)) {
            return $tableClass;
        }

        $table = Hilos::$table?->get($browserKey);

        return $table !== null ? $table::class : null;
    }

    /**
     * Reads the source kind a source class declares through its key constant.
     *
     * The constant name carries the kind: a `LIST` source feeds the lists
     * section, a `DATA` source the data section, and any other source is a
     * table.
     *
     * @param string $class Browser source class name
     * @return string One of the BrowserSourceKind constants
     */
    private function sourceKind(string $class): string
    {
        foreach ([BrowserSourceKind::LIST, BrowserSourceKind::DATA] as $kind) {
            if (defined("{$class}::" . strtoupper($kind))) {
                return $kind;
            }
        }

        return BrowserSourceKind::TABLE;
    }

    /**
     * Resolves table params for one page subscription.
     *
     * @param BrowserPageBinding $pageBinding Page table binding
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @return array<string, mixed> Resolved table params
     */
    private function browserParams(BrowserPageBinding $pageBinding, string $acceptKey, array $pageParams): array
    {
        $params = [];
        foreach ($pageBinding->paramRefs() as $paramKey => $ref) {
            if (!is_string($paramKey)) {
                continue;
            }
            $params[$paramKey] = $this->resolveReference($ref, $acceptKey, $pageParams, []);
        }

        return $params;
    }

    /**
     * Checks whether any row source in the table observes the source change.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param SourceChange $change Grouped DB/RT source change
     * @return bool True when this table has a row source for the change
     */
    private function browserObservesChange(BrowserSourceConfig $browserConfig, SourceChange $change): bool
    {
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            if ($this->rowConfigMatchesChange($rowConfig, $change)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns row source configs for one browser table.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @return list<array<string, mixed>> Row source configs
     */
    private function rowConfigs(BrowserSourceConfig $browserConfig): array
    {
        return $browserConfig->rowConfigs();
    }

    /**
     * Checks whether a row source config matches the source change.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param SourceChange $change Grouped DB/RT source change
     * @return bool True when the row source observes this change
     */
    private function rowConfigMatchesChange(array $rowConfig, SourceChange $change): bool
    {
        $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];

        return is_array($source)
            && $this->sourceType($source) === $change->kind
            && $this->sourceKey($source) === $change->sourceKey
            && $this->rowConfigTriggersOnChange($rowConfig, $change);
    }

    /**
     * Checks whether a row source should react to the changed fields.
     *
     * Create and delete changes always invalidate the row. Update changes may
     * opt into a narrow trigger field list to avoid emitting browser rows for
     * backend-only source fields.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param SourceChange $change Grouped DB/RT source change
     * @return bool True when this row source should be rebuilt for the change
     */
    private function rowConfigTriggersOnChange(array $rowConfig, SourceChange $change): bool
    {
        if ($change->mutationType !== TableMutationType::Update) {
            return true;
        }

        $triggers = $rowConfig[BrowserFieldKey::TRIGGERS] ?? [];
        if (!is_array($triggers) || $triggers === []) {
            return true;
        }

        foreach ($triggers as $field) {
            if (is_string($field) && $this->changeValueKey($rowConfig, $change, $change->carriedRow(), $field) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the only row key a live self-anchored list may send to one subscriber.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @return int|string|null Anchor row key, or null when this is not a live self-anchored list
     * @throws PageInternalErrorException When the anchor source declaration is malformed
     * @throws DbCollectionNotReadableException When the database anchor is not readable here
     * @throws RtCollectionNotReadableException When the runtime anchor is not readable here
     * @throws DatabaseException When the anchor collection or item cannot be read
     */
    private function selfAnchoredListRowKey(
        BrowserSourceConfig $browserConfig,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): int|string|null {
        $anchorConfig = $this->rowConfigs($browserConfig)[0] ?? null;
        if (!is_array($anchorConfig) || ($anchorConfig[BrowserFieldKey::MANY] ?? false) === true) {
            return null;
        }

        $where = $anchorConfig[BrowserFieldKey::WHERE] ?? [];
        if (!is_array($where)) {
            return null;
        }

        $isScopedToSubscriber = false;
        foreach ($where as $field => $expected) {
            if (
                $field === BrowserRuntimeParam::ACCEPT_KEY
                && is_array($expected)
                && ($expected[BrowserRefKey::TYPE] ?? null) === BrowserRefType::TABLE_PARAM
                && ($expected[BrowserRefKey::KEY] ?? null) === BrowserRuntimeParam::ACCEPT_KEY
            ) {
                $isScopedToSubscriber = true;
                break;
            }
        }
        if (!$isScopedToSubscriber) {
            return null;
        }

        $source = $anchorConfig[BrowserFieldKey::SOURCE] ?? [];
        if (!is_array($source)) {
            return null;
        }

        $sourceItem = $this->sourceItemById($source, $acceptKey);
        if (
            $sourceItem === null
            || !$this->sourceItemMatchesWhere($anchorConfig, $sourceItem, $acceptKey, $pageParams, $browserParams)
        ) {
            return null;
        }

        return $this->rowKeyForSourceItem($anchorConfig, $sourceItem, $acceptKey, $pageParams, $browserParams);
    }

    /**
     * Resolves the logical browser row keys affected by a source change.
     *
     * A row joined by a field of its anchor has no key of its own, so its change is addressed through
     * the subscriber's anchor items that point at the changed row ({@see self::anchorRowKeysPointingAt()}).
     * A viewer the anchor field is hidden from is addressed no item at all: that viewer is never sent
     * the row ({@see self::anchorFieldHiddenFromViewer()}), and a frame for the items pointing at the
     * changed row would name them. Every other row derives the key from the change, current and
     * previous values both.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param SourceChange $change Grouped DB/RT source change
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @param bool $viewer Whether the subscriber is a viewer of the admin view mode
     * @return list<int|string> Distinct current and previous browser row keys
     * @throws PageInternalErrorException When a row source configuration is malformed
     * @throws DbCollectionNotReadableException When the database anchor is not readable here
     * @throws RtCollectionNotReadableException When a runtime source is not readable here
     * @throws DatabaseException When the anchor collection cannot be queried
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws InvalidArgumentException When the anchor field names no column of the anchor's entity
     * @throws ObjectGetIdStringNotImplementedException When a matched anchor's Object cannot name its id
     * @throws CollectionNotManualException When the collection built for the anchor query refuses its own items
     */
    private function rowKeysForChange(
        BrowserSourceConfig $browserConfig,
        SourceChange $change,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        bool $viewer,
    ): array {
        $rowKeys = [];
        $anchorSeen = false;
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            $isAnchor = !$anchorSeen && ($rowConfig[BrowserFieldKey::MANY] ?? false) !== true;
            $anchorSeen = $anchorSeen || $isAnchor;
            if (!$this->rowConfigMatchesChange($rowConfig, $change)) {
                continue;
            }

            $anchorFieldJoin = $isAnchor ? null : BrowserSourceConfig::anchorFieldJoin($rowConfig);
            if ($anchorFieldJoin !== null) {
                if ($viewer && $this->anchorFieldHiddenFromViewer($browserConfig, $anchorFieldJoin[1])) {
                    continue;
                }
                $candidates = $this->anchorRowKeysPointingAt(
                    browserConfig: $browserConfig,
                    anchorField: $anchorFieldJoin[1],
                    change: $change,
                    acceptKey: $acceptKey,
                    pageParams: $pageParams,
                    browserParams: $browserParams,
                );
            } else {
                $candidates = [$this->rowKeyValue($rowConfig, $change, $browserParams, $change->carriedRow())];
                if (!self::changedValuesEmpty($change->carriedPrevious())) {
                    $candidates[] = $this->rowKeyValue($rowConfig, $change, $browserParams, $change->carriedPrevious());
                }
            }

            foreach ($candidates as $rowKey) {
                if ($rowKey !== null && !in_array($rowKey, $rowKeys, true)) {
                    $rowKeys[] = $rowKey;
                }
            }
        }

        return $rowKeys;
    }

    /**
     * Resolves the subscriber's anchor items that point at the changed row of a row joined by an anchor field (HIL-1662).
     *
     * Such a row is read by the key its anchor fragment holds, and its change travels the same join back:
     * the anchor's table is asked for the items whose field holds the changed row's key - the call
     * {@see self::dbSourceItemsForRow()} reads a join by, on the column the topology validator holds to a
     * key or an index. Taking the changed row's id for an item key instead would rebuild whichever item
     * merely shares that number. Each candidate passes the anchor's WHERE with this subscription's params
     * before any row is built, as {@see self::browserRowKeyMatchesScope()} holds DATA and LIST to their anchor, so the
     * subscriber of somebody else's items is sent neither rows nor deletions. One query per change and
     * subscription: nothing is cached between subscriptions.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param string $anchorField Wire field of the anchor fragment the row is joined by
     * @param SourceChange $change Change of the joined database source; its id is the changed row's key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @return list<int|string|null> Row keys of the subscriber's anchor items pointing at the changed row
     * @throws PageInternalErrorException When the anchor is not a database source projecting the anchor field
     * @throws DbCollectionNotReadableException When the database anchor is not readable here
     * @throws DatabaseException When the anchor collection cannot be queried
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws InvalidArgumentException When the anchor field names no column of the anchor's entity
     * @throws ObjectGetIdStringNotImplementedException When a matched anchor's Object cannot name its id
     * @throws CollectionNotManualException When the collection built for the anchor query refuses its own items
     */
    private function anchorRowKeysPointingAt(
        BrowserSourceConfig $browserConfig,
        string $anchorField,
        SourceChange $change,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): array {
        $anchorConfig = $this->anchorRowConfigs($browserConfig)[0] ?? [];
        $anchorSource = $anchorConfig[BrowserFieldKey::SOURCE] ?? null;
        $anchorColumn = BrowserSourceConfig::projectedSourceField($anchorConfig, $anchorField);
        if (!is_array($anchorSource) || $this->sourceType($anchorSource) !== BrowserSourceType::DB || $anchorColumn === null) {
            throw new PageInternalErrorException(
                "Browser join by anchor field {$anchorField} needs a database anchor projecting that field"
            );
        }

        $anchors = $this->sourceCollection($anchorSource);
        if (!$anchors instanceof DbCollection) {
            return [];
        }

        $rowKeys = [];
        foreach ($anchors->whereColumnIs($anchorColumn, $change->sourceId) as $anchorItem) {
            if ($this->sourceItemMatchesWhere($anchorConfig, $anchorItem, $acceptKey, $pageParams, $browserParams)) {
                $rowKeys[] = $this->rowKeyForSourceItem($anchorConfig, $anchorItem, $acceptKey, $pageParams, $browserParams);
            }
        }

        return $rowKeys;
    }

    /**
     * A joined logical key is only a rebuild candidate; the DATA or LIST anchor owns its subscription scope.
     * A removed or moved anchor is also matched against its previous WHERE values.
     *
     * @param string $browserKey Browser DATA or LIST key for the declared source resolver
     * @param BrowserSourceConfig $browserConfig Browser source declaration
     * @param SourceChange $change Current source fact, including previous values
     * @param int|string $rowKey Candidate logical browser row key, distinct from source storage id
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved source params
     * @return bool Whether this subscription owns the current or previous anchor row
     * @throws PageInternalErrorException When the anchor source declaration is malformed
     * @throws DbCollectionNotReadableException When the database anchor is not readable here
     * @throws RtCollectionNotReadableException When the runtime anchor is not readable here
     * @throws DatabaseException When the anchor collection or item cannot be read
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function browserRowKeyMatchesScope(
        string $browserKey,
        BrowserSourceConfig $browserConfig,
        SourceChange $change,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): bool {
        $anchorConfig = $this->anchorRowConfigs($browserConfig)[0] ?? null;
        $where = $anchorConfig[BrowserFieldKey::WHERE] ?? [];
        if (!is_array($anchorConfig) || !is_array($where) || $where === []) {
            return true;
        }

        $source = $anchorConfig[BrowserFieldKey::SOURCE] ?? [];
        if (!is_array($source)) {
            return false;
        }

        if ($this->sourceItemsForRow(
            rowConfig: $anchorConfig,
            rowKey: $rowKey,
            acceptKey: $acceptKey,
            pageParams: $pageParams,
            browserParams: $browserParams,
            sources: [],
            browserKey: $browserKey,
            joinedItems: [],
        ) !== []) {
            return true;
        }

        if (!$this->rowConfigMatchesChange($anchorConfig, $change)) {
            return false;
        }
        $current = $change->carriedRow();
        $previous = $change->carriedPrevious();
        $rowKeyValue = is_array($current) && is_array($previous)
            ? $this->rowKeyValue($anchorConfig, $change, $browserParams, array_replace($current, $previous))
            : $this->rowKeyValue($anchorConfig, $change, $browserParams, $previous, $current);
        if (!$this->sameValue($rowKeyValue, $rowKey)) {
            return false;
        }

        $previousAnchor = [];
        $changedAnchor = $this->sourceItemById($source, $change->sourceId);
        foreach ($where as $field => $expected) {
            if (!is_string($field)) {
                continue;
            }
            $previousKey = $this->changeValueKey($anchorConfig, $change, $previous, $field);
            $currentKey = $this->changeValueKey($anchorConfig, $change, $current, $field);
            $previousAnchor[$field] = $previousKey !== null
                ? self::changedValue($previous, $previousKey)
                : ($currentKey !== null
                    ? self::changedValue($current, $currentKey)
                    : ($changedAnchor === null ? null : $this->fieldValue($changedAnchor, $field)));
        }

        return $this->sourceItemMatchesWhere($anchorConfig, $previousAnchor, $acceptKey, $pageParams, $browserParams);
    }

    /**
     * Resolves a row key value from the source change, current source row, or table params.
     *
     * Wire dictionaries come in two vocabularies: database create and update mutations carry
     * entity column names (Object_::sync(), DbSyncApplicator), while database deletes carry
     * Object::toArray() keys, and runtime mutations carry state property names. List and table
     * declarations use object field names (e.g. Session::userId).
     *
     * A runtime change carries its values segmented or as the wire decoded them; only the key
     * field is read out of them. Several value sets are searched in the order given, the first
     * carrying the field winning - the previous values over the current ones, as a merge would.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param SourceChange $change Grouped DB/RT source change
     * @param array<string, mixed> $browserParams Resolved table params
     * @param array<string, mixed>|RtRowValues ...$sourceValues Current or previous changed field values, by priority
     * @return int|string|null Browser row key
     * @throws PageInternalErrorException When the row source configuration is malformed
     * @throws InvalidFormatException When segmented values are not a field map
     * @throws NativeLogicException When a segmented lease already closed
     */
    private function rowKeyValue(
        array $rowConfig,
        SourceChange $change,
        array $browserParams,
        array|RtRowValues ...$sourceValues,
    ): int|string|null
    {
        $rowKey = $rowConfig[BrowserListFieldKey::ITEM_KEY] ?? $rowConfig[BrowserTableFieldKey::ROW_KEY] ?? null;
        if (is_array($rowKey)) {
            return $this->normalizeKey($this->resolveReference($rowKey, '', [], $browserParams));
        }

        if (!is_string($rowKey) || $rowKey === '') {
            return $this->normalizeKey($change->sourceId);
        }

        foreach ($sourceValues as $values) {
            $key = $this->changeValueKey($rowConfig, $change, $values, $rowKey);
            if ($key !== null) {
                return $this->normalizeKey(self::changedValue($values, $key));
            }
        }

        $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
        if (is_array($source)) {
            $sourceItem = $this->sourceItemById($source, $change->sourceId);
            if ($sourceItem !== null) {
                return $this->normalizeKey($this->fieldValue($sourceItem, $rowKey));
            }
        }

        return $this->normalizeKey($change->sourceId);
    }

    /**
     * Resolves the key under which a declared field is present in the changed values set.
     *
     * Wire dictionaries come in two vocabularies: database create and update mutations carry
     * entity column names (Object_::sync(), DbSyncApplicator), while database deletes carry
     * Object::toArray() keys, and runtime mutations carry state property names. List and table
     * declarations use object field names (e.g. Session::userId).
     *
     * The direct declared name is checked first; for database changes, the entity column the
     * field resolves to ({@see DbCollection::columnForField()}) is checked next.
     *
     * A runtime change is read field by field through its segmented carrier and never
     * materialized; it has one vocabulary only, so the column fallback below is database-only.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param SourceChange $change Grouped DB/RT source change
     * @param array<string, mixed>|RtRowValues $values Current or previous changed field values
     * @param string $field Declared field name
     * @return ?string Key under which the value resides in $values, or null when absent
     * @throws PageInternalErrorException When the row source configuration is malformed
     * @throws InvalidFormatException When segmented values are not a field map
     * @throws NativeLogicException When a segmented lease already closed
     */
    private function changeValueKey(
        array $rowConfig,
        SourceChange $change,
        array|RtRowValues $values,
        string $field,
    ): ?string {
        if (is_array($values) ? array_key_exists($field, $values) : $values->field($field) !== null) {
            return $field;
        }

        if ($change->kind !== SourceChange::KIND_DB || !is_array($values)) {
            return null;
        }

        $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
        if (!is_array($source) || $this->sourceKey($source) === null) {
            return null;
        }

        $collection = $this->sourceCollection($source);
        if (!$collection instanceof DbCollection) {
            return null;
        }

        $column = $collection->columnForField($field);
        if ($column !== null && array_key_exists($column, $values)) {
            return $column;
        }

        return null;
    }

    /**
     * Builds the page-shaped browser row for one logical row key.
     *
     * @param string $browserKey Browser table key
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param int|string $rowKey Logical row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @param array<string, array<string, array<string, list<mixed>>>> $joinedItems Joined db items
     *     already read for the whole snapshot, by source key, join column and join value; empty
     *     when the row is built alone
     * @param bool $viewer Whether the row goes to a viewer of the admin view mode, who is sent it hidden
     * @return ?array{rowKey: int|string, sources: array<string, mixed>} Browser row payload, or null when row is absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function buildBrowserRow(
        string $browserKey,
        BrowserSourceConfig $browserConfig,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $joinedItems,
        bool $viewer,
    ): ?array {
        $sources = [];
        $joinSources = [];
        $staleSources = [];
        $anchorChecked = false;
        $anchorFound = false;
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
            if (!is_array($source)) {
                continue;
            }

            $sourceKey = $this->sourceKey($source);
            if ($sourceKey === null) {
                throw new PageInternalErrorException('Invalid browser source config: source names no key');
            }

            $isMany = ($rowConfig[BrowserFieldKey::MANY] ?? false) === true;
            $isAnchor = !$anchorChecked && !$isMany;
            if ($isAnchor) {
                $anchorChecked = true;
            }

            $items = $this->sourceItemsForRow(
                rowConfig: $rowConfig,
                rowKey: $rowKey,
                acceptKey: $acceptKey,
                pageParams: $pageParams,
                browserParams: $browserParams,
                sources: $joinSources,
                browserKey: $browserKey,
                joinedItems: $joinedItems,
            );
            if ($isMany) {
                $sourcePayloads = [];
                $joinPayloads = [];
                foreach ($items as $item) {
                    [$sourcePayloads[], $joinPayloads[]] = $this->projectSourceItem(
                        browserKey: $browserKey,
                        rowConfig: $rowConfig,
                        item: $item,
                        rowKey: $rowKey,
                        acceptKey: $acceptKey,
                        pageParams: $pageParams,
                        browserParams: $browserParams,
                        sources: $sources,
                    );
                }
                $sources[$sourceKey] = $sourcePayloads;
                $joinSources[$sourceKey] = $joinPayloads;
                if ($this->itemsAreFrozen($items)) {
                    $staleSources[] = $sourceKey;
                }
                continue;
            }

            if ($items === []) {
                if ($isAnchor) {
                    return null;
                }
                if ($browserKey !== HilosUserDetailBrowserTable::TABLE) {
                    continue;
                }
                if ($sourceKey === HilosUserDetailBrowserTable::CONNECTIONS) {
                    // An empty connections set still has a typed summary, including a known session-stage zero.
                    $items = [[HilosConnection::userId => (int)$rowKey]];
                } elseif ($sourceKey === HilosDbContext::secondFactors) {
                    // The card answers whether this person has an app even when the set is empty.
                    // Keep the same fragment fields so a viewer's mask does not reveal that absence.
                    $items = [[ObjectSecondFactor::userId => (int)$rowKey]];
                } else {
                    continue;
                }
            }

            if ($isAnchor) {
                $anchorFound = true;
            }

            [$sources[$sourceKey], $joinSources[$sourceKey]] = $this->projectSourceItem(
                browserKey: $browserKey,
                rowConfig: $rowConfig,
                item: $items[0],
                rowKey: $rowKey,
                acceptKey: $acceptKey,
                pageParams: $pageParams,
                browserParams: $browserParams,
                sources: $sources,
            );
            if ($this->itemsAreFrozen([$items[0]])) {
                $staleSources[] = $sourceKey;
            }
        }

        if ($sources === [] || ($anchorChecked && !$anchorFound)) {
            return null;
        }

        $browserRow = [
            BrowserPageSignalData::rowKey => $rowKey,
            BrowserPageSignalData::sources => $viewer ? $this->sourcesForViewer($browserConfig, $sources) : $sources,
        ];
        if ($staleSources !== []) {
            $browserRow[BrowserPageSignalData::staleSources] = $staleSources;
        }

        return $browserRow;
    }

    /**
     * Hides the fragments of one assembled declarative row from a viewer of the admin view mode (HIL-1250).
     *
     * Run on the row once it is whole and never on the way: a VIA join reads the values of the fragments
     * already projected, and a join over a field a viewer does not see must still find its row. Each
     * fragment - one object, or a list of them for a MANY source - is hidden by the map its own config
     * gives ({@see self::declarativeWireFields()}). The one exception is a row joined by a field of its
     * anchor whose field the viewer is not shown ({@see self::anchorFieldHiddenFromViewer()}): that
     * fragment is left out of the row whole.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config the row was built from
     * @param array<string, mixed> $sources Row fragments by source key, as an admin receives them
     * @return array<string, mixed> The fragments with every field nothing opened marked hidden
     */
    private function sourcesForViewer(BrowserSourceConfig $browserConfig, array $sources): array
    {
        $fieldsBySource = [];
        $withheld = [];
        $anchorSeen = false;
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            $isAnchor = !$anchorSeen && ($rowConfig[BrowserFieldKey::MANY] ?? false) !== true;
            $anchorSeen = $anchorSeen || $isAnchor;
            $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
            $sourceKey = is_array($source) ? $this->sourceKey($source) : null;
            if ($sourceKey === null) {
                continue;
            }

            $fieldsBySource[$sourceKey] = $this->declarativeWireFields($rowConfig, $source);
            $anchorFieldJoin = $isAnchor ? null : BrowserSourceConfig::anchorFieldJoin($rowConfig);
            if ($anchorFieldJoin !== null && $this->anchorFieldHiddenFromViewer($browserConfig, $anchorFieldJoin[1])) {
                $withheld[$sourceKey] = true;
            }
        }

        $hidden = [];
        foreach ($sources as $sourceKey => $fragment) {
            if (isset($withheld[$sourceKey])) {
                continue;
            }

            $fields = $fieldsBySource[$sourceKey] ?? [];
            if (!is_array($fragment)) {
                $hidden[$sourceKey] = HiddenValue::mark();
            } elseif ($fragment !== [] && array_is_list($fragment)) {
                $hidden[$sourceKey] = array_map(
                    fn(mixed $item): array => is_array($item) ? $this->hideForViewer($item, $fields) : HiddenValue::mark(),
                    $fragment,
                );
            } else {
                $hidden[$sourceKey] = $this->hideForViewer($fragment, $fields);
            }
        }

        return $hidden;
    }

    /**
     * Whether a viewer of the admin view mode is kept from a row joined by a field of its anchor (HIL-1662).
     *
     * Such a row is read by the key the anchor field holds, so its own columns cannot hide what it
     * says: its key is the field's value, and its presence tells a set field from an empty one - the
     * sessions list would show a viewer the administrator acting in a session, and that one acts at
     * all, through a field it hides. The row follows the field's verdict instead: hidden from the
     * viewer, it is sent at no anchor item, in the first answer and in every frame after it, and a
     * change of its source owes the viewer no frame ({@see self::rowKeysForChange()}). A field the
     * viewer is shown leaves the row to its own columns, like any other.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param string $anchorField Wire field of the anchor fragment the row is joined by
     * @return bool Whether the anchor field is hidden from a viewer, the row with it
     */
    private function anchorFieldHiddenFromViewer(BrowserSourceConfig $browserConfig, string $anchorField): bool
    {
        $anchorConfig = $this->anchorRowConfigs($browserConfig)[0] ?? [];
        $anchorSource = $anchorConfig[BrowserFieldKey::SOURCE] ?? null;
        if (!is_array($anchorSource)) {
            return true;
        }

        $shown = ViewerFields::shownNames(
            $this->declarativeWireFields($anchorConfig, $anchorSource),
            $this->viewerColumnShown(...),
        );

        return !in_array($anchorField, $shown, true);
    }

    /**
     * Says where each field of one declarative fragment comes from, as its config declares it.
     *
     * A field a database source projects is the column it was read from: the source's collection and the
     * Object field named in FIELDS, so its own verdict decides. A field of a runtime source, and a computed
     * one, has no column to ask, and is shown only when the config names it in NOT_PERSONAL. So is a field
     * of a database item that is not a column - an overlay, a property its object computes (P-443) - which
     * the declaration opens only when the mounted collection says it has no column of that name: a column
     * named there stays with its verdict even when the check at the start was not run, and so does a field
     * of a collection that is not mounted, which nobody can ask.
     *
     * @param array<string, mixed> $rowConfig One row config of the declarative table
     * @param array<string, mixed> $source Its source declaration
     * @return array<string, WireField> Wire field name to where it comes from
     */
    private function declarativeWireFields(array $rowConfig, array $source): array
    {
        $wireFields = [];
        $sourceFields = [];
        $sourceKey = $this->sourceKey($source);
        $fields = $rowConfig[BrowserFieldKey::FIELDS] ?? [];
        if ($this->sourceType($source) === BrowserSourceType::DB && $sourceKey !== null && is_array($fields)) {
            foreach ($fields as $sourceField => $targetField) {
                if (is_int($sourceField)) {
                    $sourceField = $targetField;
                }
                if (is_string($sourceField) && is_string($targetField)) {
                    $wireFields[$targetField] = WireField::column($sourceKey, $sourceField);
                    $sourceFields[$targetField] = $sourceField;
                }
            }
        }

        $notPersonal = $rowConfig[BrowserFieldKey::NOT_PERSONAL] ?? [];
        foreach (is_array($notPersonal) ? $notPersonal : [] as $field) {
            if (!is_string($field)) {
                continue;
            }
            if ($sourceKey !== null && isset($sourceFields[$field]) && !$this->hasNoColumnFor($sourceKey, $sourceFields[$field])) {
                continue;
            }

            $wireFields[$field] = WireField::notPersonal();
        }

        return $wireFields;
    }

    /**
     * Whether a field a database source projects is not a column of the mounted collection (P-443).
     *
     * Asked of the collection as it is mounted, without a query: the entity's column list answers. A
     * collection that is not mounted answers false - nothing can say the field is not a column there.
     *
     * @param string $sourceKey Collection name the field is read from
     * @param string $sourceField Object field named in FIELDS
     * @return bool True when the collection is mounted and has no column for the field
     */
    private function hasNoColumnFor(string $sourceKey, string $sourceField): bool
    {
        $collection = Hilos::$db?->mountedObjectCollection($sourceKey);

        return $collection !== null && $collection->columnForField($sourceField) === null;
    }

    /**
     * Whether any of the items a slot was built from is a copy that stopped being updated.
     *
     * Freshness is checked per RT item ({@see RtItem::staleSince()}). A collection can hold
     * local rows and replicas from several nodes, and only some copies may be stale after an
     * origin's session ends or an RT write is refused. The cluster shares one database, so a
     * database row has no other copy to fall behind (HIL-800).
     *
     * One frozen item is enough for the whole slot. A slot built out of many rows shows one value
     * assembled from all of them, and a value assembled partly out of frozen rows is a frozen
     * value — there is no part of the cell to mark separately.
     *
     * @param list<mixed> $items Source items the slot was built from
     * @return bool Whether the slot draws on a copy that is no longer kept up to date
     */
    private function itemsAreFrozen(array $items): bool
    {
        foreach ($items as $item) {
            if ($item instanceof RtItem && $item->staleSince() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds all current browser rows for one page-bound table.
     *
     * @param string $browserKey Browser table key
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params for this page subscription
     * @param bool $viewer Whether the rows go to a viewer of the admin view mode, who is sent them hidden
     * @return list<array{rowKey: int|string, sources: array<string, mixed>}> Current browser rows
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function buildBrowserSnapshotRows(
        string $browserKey,
        BrowserSourceConfig $browserConfig,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        bool $viewer,
    ): array {
        $rows = [];
        $rowKeys = $this->snapshotRowKeys($browserConfig, $acceptKey, $pageParams, $browserParams);
        $joinedItems = $this->joinedItemsForSnapshot($browserConfig, $rowKeys);
        foreach ($rowKeys as $rowKey) {
            $row = $this->buildBrowserRow(
                browserKey: $browserKey,
                browserConfig: $browserConfig,
                rowKey: $rowKey,
                acceptKey: $acceptKey,
                pageParams: $pageParams,
                browserParams: $browserParams,
                joinedItems: $joinedItems,
                viewer: $viewer,
            );
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Resolves a page-bound table as a viewport table, when it is one.
     *
     * @param string $browserKey Browser table key
     * @return ?ViewportTable Viewport table, or null when absent or not windowed
     */
    private function viewportTable(string $browserKey): ?ViewportTable
    {
        $table = Hilos::$table?->get($browserKey);

        return $table instanceof ViewportTable ? $table : null;
    }

    /**
     * Emits live viewport signals for a source change scoped to a connection's window.
     *
     * A change yields one or two addressed signals. A create whose row belongs at the tail of
     * this window is appended live (table_viewport_append, counts included) and nothing else is
     * sent; a create whose row belongs above the window or inside it is announced live
     * (table_viewport_announce, the same counts) and nothing else is sent either. Otherwise a
     * live table_viewport_count carries any total shift (navigation metadata the frontend applies
     * at once), and a pending table_viewport_delta carries an in-window row edit or removal. An
     * edit of a row the window does not hold, which leaves the row inside the window or at the
     * tail of a last page with room, is announced by the same frame once the count is taken
     * ({@see self::announceViewportEntry()}).
     *
     * The originator is distinguished here: the delta is tagged `own` when the
     * grouped change's origin equals this receiver's accept key, so its own edit
     * applies at once in that tab while other connections keep the pending gate.
     * The server owns the decision (the client stays dumb); this closes the race a
     * client-side row-key mark left open — a concurrent change to the SAME row folds
     * into one grouped change whose origin is the later writer's, so exactly one
     * author gets `own` and the loser gates against the winning value.
     *
     * The author of a CREATE takes its own road first: the row placed where the live sort puts
     * it. Failing that, it falls through to the same arrival road as everyone else, and both
     * dangers that once kept it out are gone — a succeeded placed insert ends the judging with
     * its own return, so the row cannot be sent twice, and a row outside the author's filter is
     * turned back by the classifier itself, which reads the place in a window with a filter map
     * only after the source has said the row is in that window's set. What reaches the author
     * that way is word of a row in its set that landed on another page, or nothing at all when
     * the row falls outside the set it is looking at.
     *
     * Whether the row is in the window's set is asked of the table once per change and only when
     * someone reads it: the classifier of an arriving row, the count, and the classifier of an
     * edit share one answer. A created row's place is shared too: a row below the window tells
     * its count frame that rows remain after it; an unreadable place is settled by the recount.
     * An edited row's place is shared the same way: the count reads it for the word on rows after
     * the window, and the announcement reads it for the strip.
     *
     * Any mutation the table builds marks the window for a facet count recalculation when the
     * connection has declared filters for it: whether a changed or removed row affected a particular
     * option cannot be known without the row's previous record, so all declared facets are recalculated
     * at the end of the flush.
     *
     * A table that fails to build the change freezes this window ({@see self::freezeViewport()}), and
     * when the table names the row of the change without building it
     * ({@see self::rowKeyOfUnbuiltChange()}), only a window holding that row freezes — among its
     * rows or in focus. A window without the row lives on: it skips this change, and is recounted
     * at the end of the flush when the change could have moved its numbers
     * ({@see self::skipUnbuiltChange()}). The journal is told once per change and flush
     * ({@see self::$skippedThisFlush}). A window owed whole — frozen earlier or refused — is sent
     * none of the above: a successful build of its own source change, including an empty mutation
     * list, tries the whole window instead ({@see self::catchUpOwedWindow()}).
     *
     * A {@see WindowScopedViewportTable} builds the change for this window alone and may answer with
     * several mutations. Each of them takes the road above in turn ({@see self::emitViewportMutation()});
     * the freeze, the catch-up and the facet mark belong to the window and happen once.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows and total are updated in place
     * @param SourceChange $change Grouped DB/RT source change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @throws PageInternalErrorException When the table's browser source declaration is malformed
     * @throws TableRowKeyMissingException When a mutated row is a placeholder and carries no key
     * @throws InvalidArgumentException When a table signal cannot be named
     */
    private function emitViewportDelta(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        SourceChange $change,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        try {
            $mutations = $this->viewportMutations($table, $viewport, $change);
        } catch (Throwable $e) {
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return;
            }
            $rowKey = $this->rowKeyOfUnbuiltChange($table, $change);
            if ($rowKey !== null && !$this->windowHoldsRow($viewport, $acceptKey, $browserKey, $rowKey)) {
                $this->skipUnbuiltChange($viewport, $change, $rowKey, $e, $acceptKey, $page, $browserKey);

                return;
            }

            // This window is owed whole while every neighboring window stays live. The line and
            // the frozen frame go out only when this call is what set the debt: a window already
            // owed, refused or frozen, is told nothing.
            $this->freezeViewport(
                $page,
                $acceptKey,
                $viewport,
                "Viewport delta skipped a change the table failed to build: table={$viewport->tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, "
                    . "source={$change->kind}:{$change->sourceKey}#{$change->sourceId}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );

            return;
        }

        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        if ($mutations === []) {
            if (!Hilos::$sr->isTableWindowOwed($acceptKey, $browserKey)) {
                return;
            }
            $browserConfig = $this->browserConfig($browserKey);
            if ($browserConfig === null || !$this->browserObservesChange($browserConfig, $change)) {
                return;
            }
        }

        $this->emitViewportMutations(
            $table, $viewport, $mutations, $acceptKey, $page, $browserKey, $change->origin, $change->originRequestId,
        );
    }

    /**
     * @param ViewportTable $table Table whose complete mutations were built
     * @param TableViewportSubscription $viewport Current held window
     * @param list<TableRowMutationDTO> $mutations Changes for this subject and viewer
     * @param string $acceptKey Target connection
     * @param string $page Subscribed page
     * @param string $browserKey Table key
     * @param ?string $origin Author of a DB/RT change, null for unsolicited pictures
     * @param ?string $originRequestId Author's action request, null for unsolicited pictures
     * @param bool $recountTotal Whether final-set publication settles the count once after all mutations
     * @throws TableRowKeyMissingException When a mutated row carries no key
     * @throws InvalidArgumentException When a table frame cannot be named
     */
    private function emitViewportMutations(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        array $mutations,
        string $acceptKey,
        string $page,
        string $browserKey,
        ?string $origin = null,
        ?string $originRequestId = null,
        bool $recountTotal = false,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        if (Hilos::$sr->isTableWindowOwed($acceptKey, $browserKey)) {
            // A window owed whole is not sent a delta judged against rows it was never brought up
            // to date on; a successful source build tries it whole even when no row changed.
            $this->catchUpOwedWindow($table, $viewport, $page, $acceptKey, $browserKey);

            return;
        }

        if ($mutations === []) {
            return;
        }

        if (Hilos::$sr->getTableFacets($acceptKey, $browserKey) !== []) {
            $this->markFacetRecount($acceptKey, $viewport);
        }

        if ($recountTotal) {
            $this->markTotalRecount($acceptKey, $viewport);
        }
        foreach ($mutations as $mutation) {
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return;
            }
            $this->emitViewportMutation(
                $table, $viewport, $mutation, $acceptKey, $page, $browserKey, $origin, $originRequestId, $recountTotal,
            );
        }
    }

    /**
     * Builds the row mutations one source change makes in one connection's window.
     *
     * An ordinary viewport table builds one mutation per change and knows nothing of the window,
     * so its answer is that mutation or nothing. A MultiRowViewportTable answers with several rows,
     * identical in every window. A WindowScopedViewportTable draws its rows from the subject the
     * window is opened on, and is asked by the query that window was served by.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param SourceChange $change Grouped DB/RT source change
     * @return list<TableRowMutationDTO> Row mutations for this window, empty when the table is unaffected
     * @throws Throwable Whatever the concrete table's row build raises
     */
    private function viewportMutations(ViewportTable $table, TableViewportSubscription $viewport, SourceChange $change): array
    {
        if ($table instanceof WindowScopedViewportTable) {
            return $table->buildMutationsForWindow($change, $this->viewportQuery($viewport));
        }

        if ($table instanceof MultiRowViewportTable) {
            return $table->buildMutationsForSourceEvent($change);
        }

        $mutation = $table->buildMutationForSourceEvent($change);

        return $mutation === null ? [] : [$mutation];
    }

    /**
     * Carries one row mutation of a source change to one connection's window.
     *
     * The body of {@see self::emitViewportDelta()} for a single mutation: the author's own create,
     * the arrival of a row the window does not hold, the count, the announcement, the delta and the
     * dialog that follows a focused row. A change that makes several mutations in one window — a
     * {@see WindowScopedViewportTable} can — runs each through here in turn, so every row of it
     * travels exactly the road a single-row change takes.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows and total are updated in place
     * @param TableRowMutationDTO $mutation Row mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param ?string $origin Author connection, null for unsolicited pictures
     * @param ?string $originRequestId Author action request, null for unsolicited pictures
     * @param bool $recountTotal Whether the batch will settle its final count instead of mutation arithmetic
     * @throws TableRowKeyMissingException When a mutated row is a placeholder and carries no key
     * @throws InvalidArgumentException When a table signal cannot be named
     */
    private function emitViewportMutation(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        ?string $origin,
        ?string $originRequestId,
        bool $recountTotal,
    ): void {
        $own = $origin !== null && $origin === $acceptKey;
        $rowKey = (string) $mutation->rowKey;
        $focused = Hilos::$sr->getTableFocus($acceptKey, $browserKey) === $rowKey;
        // A focused row the window does not hold is followed from here: nothing below reaches a row
        // outside the window, and the dialog open over it still has to hear every change to it.
        $followed = $focused && !$viewport->hasRow($rowKey);

        if ($own && $mutation->type === TableMutationType::Create) {
            if ($this->tryEmitViewportOwnCreate(
                $table,
                $viewport,
                $mutation,
                $acceptKey,
                $page,
                $browserKey,
                $originRequestId,
            )) {
                return;
            }
        }

        // The count and the classifier ask the table the same question about the same row. It is
        // asked once, and only when one of them needs it; the flag is load-bearing, because a
        // refusal answers null and without it the second reader would put the failed question again.
        $asked = false;
        $inSet = null;
        $membership = function () use (&$asked, &$inSet, $table, $viewport, $mutation, $page, $acceptKey): ?bool {
            if (!$asked) {
                $asked = true;
                $inSet = $this->viewportRowInSet($table, $viewport, $mutation, $this->viewportQuery($viewport), $page, $acceptKey);
            }

            return $inSet;
        };

        $placementAsked = false;
        $place = null;
        $placement = function () use (&$placementAsked, &$place, $table, $viewport, $mutation, $membership): ?TableRowPlacement {
            if (!$placementAsked) {
                $placementAsked = true;
                if (
                    ($mutation->type === TableMutationType::Create || $mutation->type === TableMutationType::Update)
                    && $mutation->row !== null
                    && !$viewport->hasRow((string) $mutation->rowKey)
                ) {
                    $place = $this->viewportPlacement($table, $viewport, $mutation, $this->viewportQuery($viewport), $membership);
                }
            }

            return $place;
        };

        if ($this->tryEmitViewportArrival($table, $viewport, $mutation, $acceptKey, $page, $browserKey, $placement)) {
            if ($followed) {
                $this->followFocusedRow($table, $viewport, $mutation, $acceptKey, $page, $browserKey, $own, $membership);
            }

            return;
        }

        if ($mutation->type === TableMutationType::Delete && !$viewport->hasRow($rowKey)) {
            $this->emitViewportUnannounce($viewport, $mutation, $acceptKey, $page, $browserKey);
        }

        if (!$recountTotal) {
            $this->emitViewportCount($table, $viewport, $mutation, $acceptKey, $page, $browserKey, $membership, $placement);
        }

        // Ahead of the delta, which forgets a row it takes out of the window: a row the window held
        // when this change came is the delta's to judge, and announcing it as well would be a second answer.
        $this->announceViewportEntry(
            $viewport,
            $mutation,
            $acceptKey,
            $page,
            $browserKey,
            $membership,
            $placement,
        );

        $delta = $this->rowDeltaForMutation(
            $viewport, $table, $mutation, $page, $acceptKey, $browserKey, $own, $focused, $membership,
        );
        if ($delta !== null) {
            $this->queueAddressedTableSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $delta, $acceptKey, window: $viewport);
        }

        if ($followed) {
            $this->followFocusedRow($table, $viewport, $mutation, $acceptKey, $page, $browserKey, $own, $membership);
        }
        if ($focused && $mutation->type === TableMutationType::Delete && $this->isFanOutCurrent($acceptKey, $viewport)) {
            // Nothing is left to follow: the frame above said so, with or without the window.
            Hilos::$sr->clearTableFocus($acceptKey, $browserKey);
        }
    }

    /**
     * Sets one window aside for the rest of this flush, and says it froze only when this call owes it.
     *
     * The debt is one per window, whoever set it ({@see SubscriptionRegistry::oweTableWindow()}).
     * A window already owed — frozen earlier, or refused — is told nothing: no line and no
     * table_viewport_frozen frame, so a refused window is not told it froze. The window is set
     * aside either way, so nothing later in this flush — not a change, not a recount, not a
     * catch-up — touches it again.
     *
     * The frame is caught if it cannot be named, the way the page's own failure frame is
     * ({@see self::tellPageDeliveryFailed()}): a frame that could not name itself is a mistake in a
     * constant, and raising it here would replace one owed table with a worker that does not run.
     *
     * @param string $page Subscribed page key
     * @param string $acceptKey Connection whose window is set aside
     * @param TableViewportSubscription $viewport Original window being frozen
     * @param string $line Journal line, written only when this call set the debt
     */
    private function freezeViewport(string $page, string $acceptKey, TableViewportSubscription $viewport, string $line): void
    {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        $this->setWindowAside($acceptKey, $viewport);
        $browserKey = $viewport->tableKey;
        if (Hilos::$sr === null || !Hilos::$sr->oweTableWindow($acceptKey, $browserKey)) {
            return;
        }

        Logger::error($line);

        try {
            $this->queueAddressedTableSignal(
                SignalTypeConstants::TABLE_VIEWPORT_FROZEN,
                new TableViewportFrozenSignalData($page, $browserKey, TimeHelper::nowMs()),
                $acceptKey,
                window: $viewport,
            );
        } catch (InvalidArgumentException $e) {
            Logger::error("Table frozen frame could not be sent: table={$browserKey}, page={$page}, error={$e->getMessage()}");
        }
    }

    /**
     * Names the row of a change the table failed to build, when the table can say it without the build.
     *
     * A table whose change touches several rows, or whose rows depend on the window, is not asked:
     * one name does not describe it ({@see ViewportTable::rowKeyForSourceEvent()}). A throw reads as
     * "cannot say", and so does an empty name; either way every reader's window freezes, as it did
     * before the question existed.
     *
     * @param ViewportTable $table Viewport table whose build threw
     * @param SourceChange $change Source change the build threw for
     * @return ?string Key of the row the change touches, or null when the table cannot say
     */
    private function rowKeyOfUnbuiltChange(ViewportTable $table, SourceChange $change): ?string
    {
        if ($table instanceof MultiRowViewportTable || $table instanceof WindowScopedViewportTable) {
            return null;
        }

        try {
            $rowKey = $table->rowKeyForSourceEvent($change);
        } catch (Throwable) {
            return null;
        }

        return $rowKey === null || $rowKey === '' ? null : (string) $rowKey;
    }

    /**
     * Whether a window holds a row: among the rows it was given, or in focus under an open dialog.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param string $acceptKey Connection the window belongs to
     * @param string $browserKey Browser table key of the window
     * @param string $rowKey Row to look for
     * @return bool True when the window shows the row or holds it in focus
     */
    private function windowHoldsRow(TableViewportSubscription $viewport, string $acceptKey, string $browserKey, string $rowKey): bool
    {
        return $viewport->hasRow($rowKey) || Hilos::$sr?->getTableFocus($acceptKey, $browserKey) === $rowKey;
    }

    /**
     * Lets a window that does not hold the row of a change the table failed to build skip the change.
     *
     * The change cannot reach a row the window does not hold, so the rows the window shows are still
     * the table's. What it can move are the window's numbers: a create or a delete may move its total,
     * and so may an edit in a window that narrows its set by a search or a filter, since whether the
     * row was in that set before is not known. Such a window is recounted at the end of the flush; an
     * edit in a window that narrows nothing moves no total and costs no query. The counts beside the
     * filters are recounted whenever the connection declared them, as for any change the table builds
     * ({@see self::emitViewportDelta()}).
     *
     * The window is not set aside and owes nothing, so a later change of the same flush reaches it as
     * usual. A window owed already keeps its debt: the recount passes it by, and its numbers arrive
     * with its catch-up ({@see self::recountMarkedWindows()}).
     *
     * The journal is told once per change and flush, whichever window skipped it first
     * ({@see self::$skippedThisFlush}).
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param SourceChange $change Source change the build threw for
     * @param string $rowKey Row the table named for the change
     * @param Throwable $e What the build threw
     * @param string $acceptKey Connection whose window skips the change
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key of the window
     */
    private function skipUnbuiltChange(
        TableViewportSubscription $viewport,
        SourceChange $change,
        string $rowKey,
        Throwable $e,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        $skipKey = "{$browserKey}\0{$change->kind}\0{$change->sourceKey}\0{$change->sourceId}";
        if (!isset($this->skippedThisFlush[$skipKey])) {
            $this->skippedThisFlush[$skipKey] = true;
            Logger::error(
                'Viewport delta skipped a change the table failed to build in windows that do not hold its row: '
                    . "table={$browserKey}, row={$rowKey}, "
                    . "source={$change->kind}:{$change->sourceKey}#{$change->sourceId}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );
        }

        $unfiltered = $this->viewportQuery($viewport)->search === null && $viewport->filter === [];
        if ($change->mutationType !== TableMutationType::Update || !$unfiltered) {
            $this->markTotalRecount($acceptKey, $viewport);
        }

        if (Hilos::$sr->getTableFacets($acceptKey, $browserKey) !== []) {
            $this->markFacetRecount($acceptKey, $viewport);
        }
    }

    /**
     * Replaces a window owed whole — frozen on the live road or refused — with the whole of it,
     * on the first delivery that reached it without a throw or when the database came back (fact 2).
     *
     * The client lays this frame down the way it lays down a window after a broken socket: rows,
     * counts and anchors are replaced, the changes it was holding for Apply are dropped, and the
     * frozen line goes away. A delta would not do: it is judged against the rows the connection
     * was given, and those stopped matching the table the moment the window was owed. The counts
     * beside the table's filters follow the window, as they follow a page answer.
     *
     * A window that cannot be built sends nothing, not even a refusal, and writes no line: the
     * line was written when the debt was set, and the debt stays. The window is set aside for the
     * rest of the flush, as a freeze sets it aside: the table that refused it once refuses it for
     * every later change of the same flush, and each would cost a full query. The next flush that
     * reaches it tries again. The debt is cleared only after the window is on its way.
     *
     * A window the catch-up sent is set aside for the rest of the flush too (P-588). It was built
     * from the table as it is now, so it already holds every change of this flush, the later ones
     * included, and the delta of a later change on top of it would move its count of rows a second
     * time. That holds whatever caught the window up — a change, a staleness, or the database fact,
     * where it costs nothing because that try comes after the flush's changes. Picture publication
     * also comes here at the flush, after the mirror has applied every portion of the tick. The
     * rule is the page's own: a page re-sent whole is not sent this flush's changes on top of it
     * ({@see self::addBrowserChange()}). Nothing is lost by it: a progress bar is not part of the
     * window and still goes out, the counts beside the filters went with the window, and a dialog
     * open over a row is given its fresh body when the tab names its focus again with the window
     * it was sent.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows are replaced
     * @param string $page Subscribed page key
     * @param string $acceptKey Connection whose window is caught up
     * @param string $browserKey Browser table key of the window
     * @throws InvalidArgumentException When the table-window or facet-counts signal cannot be named
     */
    private function catchUpOwedWindow(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        string $page,
        string $acceptKey,
        string $browserKey,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        $window = $this->buildTableWindow($table, $viewport, $page, $acceptKey, logFailure: false);
        $this->setWindowAside($acceptKey, $viewport);
        if ($window === null || !$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }

        $this->queueTableWindow($page, $acceptKey, $browserKey, $window, viewport: $viewport);
        if ($this->isFanOutCurrent($acceptKey, $viewport)) {
            Hilos::$sr?->clearTableWindowDebt($acceptKey, $browserKey);
            $this->sendTableFacetCounts($page, $acceptKey, $viewport);
        }
    }

    /**
     * Builds publication debts from the final table state, after source changes and database recovery.
     * Only the marked subscription and viewport may receive the window, through the publication guards.
     * A window that froze or was already tried in this flush waits for the next fact.
     *
     * @param array<string, PageSubscriptionContext> $skippedSubscriptions Addresses whose effects failed this flush
     * @param list<ContainedFailure> $contained Failures to hand to the worker's tick, in the order they failed
     */
    private function catchUpMarkedWindows(array &$skippedSubscriptions, array &$contained): void
    {
        foreach ($this->catchUpAtFlush as $tables) {
            foreach ($tables as [$context, $marked]) {
                $subscriber = $context->acceptKey;
                $browserKey = $marked->tableKey;
                $viewport = $this->currentMarkedWindow($context, $marked);
                if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions)
                    || $viewport === null
                    || !$context->router->isTableWindowOwed($subscriber, $browserKey)
                    || $this->windowSetAside($subscriber, $viewport)
                ) {
                    continue;
                }

                $previous = $this->activePageFanOut;
                $this->activePageFanOut = $context;
                try {
                    if ($this->publicationSubscription($context, $viewport) === null) {
                        continue;
                    }
                    $table = $this->viewportTable($browserKey);
                    if ($table === null) {
                        continue;
                    }

                    try {
                        $this->catchUpOwedWindow($table, $viewport, $context->subscription->page, $subscriber, $browserKey);
                    } catch (Throwable) {
                        $this->setWindowAside($subscriber, $viewport);
                    }
                } catch (Throwable $failure) {
                    if ($this->isFanOutCurrent($subscriber, $viewport)) {
                        $this->recordPageFanOutFailure($context, $failure, $skippedSubscriptions, $contained);
                    }
                } finally {
                    $this->activePageFanOut = $previous;
                }
            }
        }
    }

    /**
     * Tries every debt of this worker once, because the database came back: fact 2 of the HIL-1151 rule.
     *
     * A try that succeeds sends the whole of what is owed and pays the debt: a window is caught up
     * the way a change catches it up ({@see self::catchUpOwedWindow()}), a page is re-sent whole on
     * its serving agent ({@see self::resendWholePage()}). A try that fails sends nothing and writes
     * no line — not a refusal, not a frozen frame, not a page error: the line was written when the
     * debt was set, and the debt waits for the next fact.
     *
     * A subscription is tried once its page guards allow it, by the rule a change follows; a page
     * this context draws no browser part for has no guards here and goes straight to its agent,
     * whose verdict decides. A page owed whole is re-sent and its windows are not tried on their
     * own: its answer settles each of their debts. What this flush already set aside is left alone
     * — a subscription that failed or whose guard refused, a page a change already tried, a window
     * that froze or whose catch-up could not be built. A window of a table this worker does not
     * serve waits for the fact that its holder came up.
     *
     * A window that throws is set aside alone. A throw outside a window is caught per subscription
     * by the trap the changes are caught with in {@see self::emitBrowserSignals()}.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Collected
     *     rows, keyed by accept key, page and browser key; a page re-sent whole drops its own
     * @param WeakMap<PageSubscription, array{SignalRouter, bool}> $guardAllows Memoized verdict for each judged record
     * @param array<string, PageSubscriptionContext> $skippedSubscriptions Addresses whose effects failed this flush
     * @param list<ContainedFailure> $contained Failures to hand to the worker's tick, in the order they failed
     */
    private function tryEveryDebt(
        array &$signalTables,
        WeakMap $guardAllows,
        array &$skippedSubscriptions,
        array &$contained,
    ): void {
        $router = Hilos::$sr;
        foreach ($router?->pageSubscriptionRecords() ?? [] as $acceptKey => $subscription) {
            $subscriber = (string) $acceptKey;
            $context = new PageSubscriptionContext($router, $subscriber, $subscription);
            if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions)
                || ($guardAllows[$subscription] ?? null) === [$router, false]
            ) {
                continue;
            }

            $page = $subscription->page;
            $previous = $this->activePageFanOut;
            $this->activePageFanOut = $context;
            try {
                $pageConfig = $this->pageConfig($page);
                if ($pageConfig !== null
                    && !$this->judgePageFanOut($guardAllows, $pageConfig, $subscriber, $subscription, $subscription->stringParams())
                ) {
                    continue;
                }
                if (!$this->isFanOutCurrent($subscriber)) {
                    continue;
                }

                if (Hilos::$sr->hasPageDeliveryFailure($subscriber)) {
                    unset($signalTables[$acceptKey]);
                    $contained = [...$contained, ...$this->resendWholePage($context, reportMove: $this->reportsMoveOnPageRecovery($page))];

                    continue;
                }

                foreach (Hilos::$sr->getTableViewports($subscriber) as $tableKey => $viewport) {
                    $browserKey = (string) $tableKey;
                    if (!$this->isFanOutCurrent($subscriber, $viewport) || !$router->isTableWindowOwed($subscriber, $browserKey)
                        || $this->windowSetAside($subscriber, $viewport)
                    ) {
                        continue;
                    }

                    $table = $this->viewportTable($browserKey);
                    if ($table === null) {
                        continue;
                    }

                    try {
                        $this->catchUpOwedWindow($table, $viewport, $page, $subscriber, $browserKey);
                    } catch (Throwable) {
                        $this->setWindowAside($subscriber, $viewport);
                    }
                }
            } catch (Throwable $failure) {
                $this->recordPageFanOutFailure($context, $failure, $skippedSubscriptions, $contained);
            } finally {
                $this->activePageFanOut = $previous;
            }
        }
    }

    /**
     * Sends one tab the row it holds in focus, after a change reached that row outside the tab's window.
     *
     * The window's own road ends at its rows: a change to a row it does not hold moves a count and
     * nothing else. A dialog open over that row has to hear the change all the same, so the row is
     * followed here, for this tab alone, and travels as the frame that took it out of the window -
     * `row_removed` - now carrying its body. A deleted row travels without one, as it does from
     * inside the window. A row the arrival just put back into the window is not followed: its body
     * came with the window's frame.
     *
     * Where the body comes from is decided by the window's set. A row that set still holds is a row
     * the table's own set holds too, and the mutation already carries it as the table built it: it
     * travels as `moved_out`. A row the set let go of, or a set that cannot say, is read again from
     * the table's own set ({@see self::focusedRowDelta()}), which is the boundary of what the tab
     * may be handed.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param bool $own Whether this receiver authored the change
     * @param Closure(): ?bool $membership Whether the row is in the window's set now, asked at most once per change
     * @throws InvalidArgumentException When the viewport delta signal cannot be named
     * @throws TableRowKeyMissingException When the mutated row is a placeholder and carries no key
     */
    private function followFocusedRow(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        bool $own,
        Closure $membership,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport) || $viewport->hasRow((string) $mutation->rowKey)) {
            return;
        }

        if ($mutation->type === TableMutationType::Delete) {
            $delta = TableViewportDeltaDTO::rowRemoved($page, $browserKey, $mutation->rowKey, TableViewportDeltaDTO::REASON_DELETED, $own);
        } elseif ($membership() === true && $mutation->row !== null) {
            $delta = TableViewportDeltaDTO::rowRemoved(
                $page,
                $browserKey,
                $mutation->rowKey,
                TableViewportDeltaDTO::REASON_MOVED_OUT,
                $own,
                $this->browserRowToWire($table->browserRow($mutation->row), $this->viewerTableOf($page, $acceptKey, $table)),
            );
        } else {
            $delta = $this->focusedRowDelta($table, $viewport, $mutation->rowKey, $page, $acceptKey, $browserKey, $own, $membership());
        }
        if ($delta !== null) {
            $this->queueAddressedTableSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, $delta, $acceptKey, window: $viewport);
        }
    }

    /**
     * Builds the frame that hands a tab the row it holds in focus from outside its window, or nothing.
     *
     * The table reads the current row in its own set, using the window's subject when its rows
     * depend on one ({@see WindowScopedViewportTable::findRowInWindow()}). A row in that subject is
     * readable outside the searched or paginated window. Its body travels as `left_set` when the
     * window's set has let it go, `moved_out` otherwise. A row the set does not hold travels without one and
     * releases the focus: past that set the tab may read nothing, and the dialog is told "deleted".
     * A table that refuses the read sends nothing and KEEPS the focus: the refusal says nothing
     * about the row, the next change puts the question again, and a focus let go of here would leave
     * the dialog on a body nobody refreshes for good. The log line is what says it happened.
     *
     * @param ViewportTable $table Viewport table the row belongs to
     * @param TableViewportSubscription $viewport Connection's current window
     * @param int|string $rowKey Key of the row in focus
     * @param string $page Subscribed page key
     * @param string $acceptKey Target accept key
     * @param string $browserKey Browser table key
     * @param bool $own Whether this receiver authored the change
     * @param ?bool $inSet Whether the window's set holds the row now, or null when the table would not say
     * @return ?TableViewportDeltaDTO Frame for the tab, or null when the table refused the read and the focus stays
     */
    private function focusedRowDelta(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        int|string $rowKey,
        string $page,
        string $acceptKey,
        string $browserKey,
        bool $own,
        ?bool $inSet,
    ): ?TableViewportDeltaDTO {
        try {
            $row = $table instanceof WindowScopedViewportTable
                ? $table->findRowInWindow($rowKey, $this->viewportQuery($viewport))
                : $table->findRow($rowKey);
            $wireRow = $row === null
                ? null
                : $this->browserRowToWire($table->browserRow($row), $this->viewerTableOf($page, $acceptKey, $table));
        } catch (Throwable $e) {
            Logger::error(
                "A row a tab holds in focus could not be read from its table: table={$browserKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, rowKey={$rowKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}",
            );

            return null;
        }

        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return null;
        }
        if ($wireRow === null) {
            Hilos::$sr?->clearTableFocus($acceptKey, $browserKey);

            return TableViewportDeltaDTO::rowRemoved($page, $browserKey, $rowKey, TableViewportDeltaDTO::REASON_LEFT_SET, $own);
        }

        return TableViewportDeltaDTO::rowRemoved(
            $page,
            $browserKey,
            $rowKey,
            $inSet === false ? TableViewportDeltaDTO::REASON_LEFT_SET : TableViewportDeltaDTO::REASON_MOVED_OUT,
            $own,
            $wireRow,
        );
    }

    /**
     * Sends one window the work a source change reports on its table, if it reports any.
     *
     * This runs beside the delta and not inside it, because a bar is not a row: the change that
     * moves a bar need move no row at all, and the one that moves a row usually moves no bar.
     * What the two share is the road, and they share it for the reason there is only one - work
     * is reported from inside a monopolistic agent, which holds no subscription registry, so a
     * bar reaches a tab by the agent writing runtime state and this worker fanning the change
     * out. Broadcasting from the agent would reach every socket on the node, subscribed to this
     * page or not.
     *
     * Nothing of the window's bookkeeping is touched here - no total, no delivered row, no
     * count. That absence is the whole of "a bar is not in the count and cannot be selected":
     * it holds by there being no code that puts it there, rather than by a rule somewhere
     * checking that nobody did.
     *
     * The addressees are the windows this page's guard already let through, and the open window
     * is the whole of the rest of the test: a tab without one is not drawing this table.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Original window that receives the progress
     * @param SourceChange $change Source change that may report work on this table
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     */
    private function emitTableProgress(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        SourceChange $change,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        try {
            $progress = $table->buildProgressForSourceEvent($change);
            if ($progress !== null && $this->isPageViewer($page, $acceptKey)) {
                $progress = $this->progressForViewer($progress, $table);
            }
        } catch (Throwable $e) {
            // Contained for the reason the snapshot road contains it ({@see tableWindowSection()}):
            // a table that cannot name its work costs the tab that bar, not the change - the rows
            // of this very fan-out have already gone out beside it.
            Logger::error(
                "Browser fan-out skipped the work a table could not name: table={$browserKey}, "
                . "page={$page}, error={$e->getMessage()}",
            );

            return;
        }

        if ($progress === null) {
            return;
        }

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_PROGRESS,
            TableProgressSignalData::fromProgress($page, $browserKey, $progress),
            $acceptKey,
            window: $viewport,
        );
    }

    /**
     * Sends the author its own new row already placed in its window, or returns false.
     *
     * The author is the one person who is looking at the result of a press, so its row
     * goes in at once and at the index a reload would give it. That index is not guessed:
     * the window is re-selected with the live filter, search, sort and page
     * ({@see self::viewportQuery()} builds the very query the window was built from), and
     * the row is looked up among the keys that come back. Missing from them means the row
     * belongs to another page or falls outside the filter, and then the author goes on to the
     * road every other window takes ({@see self::tryEmitViewportArrival()}), which announces the
     * row to it or leaves it with a count.
     *
     * The whole-window re-select is the expensive road, taken because the event is one
     * person's single press rather than a stream of foreign writes, and it stays: the
     * classifier that judges a foreign create ({@see self::viewportPlacement()}) answers about
     * the boundaries of the window, and the author needs the index its row goes in at. That
     * index costs nothing only to something holding both the set and the readers' windows,
     * which is the table's own agent (HIL-914) and not this path.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows and total are updated in place
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key, which is also the author of the create
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param ?string $requestId Request id of the action that created the row, or null when it was not tracked
     * @return bool Whether the row was sent placed (and no further signal is needed)
     * @throws TableRowKeyMissingException When the mutated row is a placeholder and carries no key
     */
    private function tryEmitViewportOwnCreate(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        ?string $requestId,
    ): bool {
        if ($mutation->row === null || $viewport->hasRow((string) $mutation->rowKey)) {
            return false;
        }

        $query = $this->viewportQuery($viewport);
        try {
            $snapshot = $table->getPage($query);
        } catch (Throwable $e) {
            // False here means "not placed", and the author then gets the count path -
            // the same answer a row on another page gets. Without this line the two are
            // indistinguishable, and a table that refuses its own query looks like a
            // table whose author simply scrolled away.
            Logger::error(
                "Viewport own-create fell back to the count after its re-query failed: "
                    . "table={$viewport->tableKey}, page={$page}, acceptKey={$acceptKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );

            return false;
        }

        $query = $snapshot->appliedQuery ?? $query;
        $rowKey = (string) $mutation->rowKey;
        $wireRows = [];
        $rowAnchors = [];
        $position = null;
        $wireRow = null;
        $viewerTable = $this->viewerTableOf($page, $acceptKey, $table);
        foreach ($snapshot->rows as $row) {
            if (!$row instanceof AbstractTableRow) {
                continue;
            }
            $browserRow = $table->browserRow($row);
            $windowRowKey = (string) $browserRow[BrowserPageSignalData::rowKey];
            $windowWireRow = $this->browserRowToWire($browserRow, $viewerTable);
            if ($windowRowKey === $rowKey) {
                $position = count($wireRows);
                $wireRow = $windowWireRow;
            }
            $wireRows[$windowRowKey] = $windowWireRow;
            $rowAnchors[$windowRowKey] = $table->anchorForRow($row, $query);
        }

        if ($position === null || $wireRow === null || !$this->isFanOutCurrent($acceptKey, $viewport)) {
            return false;
        }

        $viewport->recordWindow(
            $wireRows,
            $snapshot->totalCount,
            $snapshot->totalExact,
            $rowAnchors,
            $snapshot->frame,
            $snapshot->rowsBefore,
            $query,
        );

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_VIEWPORT_OWN_CREATE,
            new TableViewportOwnCreateDTO(
                $page,
                $browserKey,
                $wireRow,
                $position,
                $snapshot->totalCount,
                $snapshot->totalExact,
                $this->pageCount($snapshot->totalCount, $viewport->limit, $snapshot->totalExact),
                $snapshot->firstAnchor,
                $snapshot->lastAnchor,
                $requestId,
            ),
            $acceptKey,
            window: $viewport,
        );

        return true;
    }

    /**
     * Sends a created row to one window, as the row itself or as word of it, or returns false.
     *
     * This is the one place a foreign create is judged against one window, and it asks the
     * classifier ({@see self::viewportPlacement()}) exactly once. Five answers come back and each
     * has its road:
     *
     * - the tail of a window that reaches the end of the set and has a free slot: the row arrives
     *   on its own ({@see self::emitViewportAppend()}), because its arrival shifts nothing shown;
     * - above the window, or between two rows it is showing: the row is announced and not sent
     *   ({@see self::emitViewportAnnounce()}) - putting it in would shift everything below it,
     *   and saying nothing would let the window drift away from the set unnoticed;
     * - below the window, and a window whose place cannot be read at all: nothing here, and the
     *   count path takes it as it always did. What such a window is missing is a number, not a
     *   row: a row on a later page was never shown and never will be until the page is turned.
     *
     * Both roads carry the new total and page count themselves, so no separate count signal
     * follows either of them.
     *
     * An edit that brings a row into the window is not judged here: its count is taken first, and
     * {@see self::announceViewportEntry()} reads its place after that.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows and total are updated in place
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param Closure(): ?TableRowPlacement $placement Created row's place, read at most once per change
     * @return bool Whether the row was sent or announced (and no further signal is needed)
     * @throws TableRowKeyMissingException When the mutated row is a placeholder and carries no key
     */
    private function tryEmitViewportArrival(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        Closure $placement,
    ): bool {
        if ($mutation->type !== TableMutationType::Create || $mutation->row === null) {
            return false;
        }
        if ($viewport->hasRow((string) $mutation->rowKey)) {
            return false;
        }
        $query = $this->viewportQuery($viewport);
        $place = $placement();
        if ($place === TableRowPlacement::Tail) {
            $this->emitViewportAppend($table, $viewport, $mutation, $query, $acceptKey, $page, $browserKey);

            return true;
        }
        if ($place === TableRowPlacement::Above || $place === TableRowPlacement::Inside) {
            $this->emitViewportAnnounce(
                $viewport,
                $mutation,
                $place,
                $this->countedTotal($viewport, $viewport->totalCount() + 1),
                $acceptKey,
                $page,
                $browserKey,
            );

            return true;
        }

        return false;
    }

    /**
     * Announces a row an edit brought into one window, which that window does not hold.
     *
     * A window holds an unbroken stretch of its set, so a row that now stands strictly between its
     * first and last row - or after the last row of a window that reaches the end of the set with
     * room to spare - and is not one the window holds was not in it before: the entry is seen
     * without knowing where the row stood. Above the window it is not, a row there may have stood
     * above it before the edit too, and nothing is sent (owner's frame, 25.09.2026). Below the
     * window it is a count and nothing more, as it is for a created row.
     *
     * The tail is announced too, and not appended. A row that left this page earlier still stands
     * on the reader's screen with a mark or as a placeholder while the server has already forgotten
     * it, and an appended row does not clear its key there - the row would stand twice. The wire
     * knows no announced tail, so the tail travels as `inside`: on this page, which is all the strip
     * says.
     *
     * The place is the shared answer the count already reads ({@see self::viewportPlacement()}).
     * For a window with a filter map that answer has already required the source's yes. A window
     * without one asks the same question after the place, and only a no from the table's own
     * narrowing keeps it silent; a table that cannot say is announced to, as the delta treats the
     * rows it holds.
     *
     * The frame carries the total the window already has: an edit adds no row to the set. What the
     * edit does to the number is the count's business, taken before this runs, and under a filter
     * settled by the recount at the end of the flush. The server keeps no memory of what it
     * announced, so every edit that leaves such a row inside sends the frame again, and the client
     * counts the key once.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change, null when the table would not say
     * @param Closure(): ?TableRowPlacement $placement Edited row's place, read at most once per change
     */
    private function announceViewportEntry(
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        Closure $membership,
        Closure $placement,
    ): void {
        if ($mutation->type !== TableMutationType::Update || $mutation->row === null) {
            return;
        }
        if ($viewport->hasRow((string) $mutation->rowKey)) {
            return;
        }
        $place = $placement();
        if ($place !== TableRowPlacement::Inside && $place !== TableRowPlacement::Tail) {
            return;
        }
        if ($viewport->filter === [] && $membership() === false) {
            return;
        }

        $this->emitViewportAnnounce(
            $viewport,
            $mutation,
            TableRowPlacement::Inside,
            [
                TableConstants::RESULT_KEY_TOTAL_COUNT => $viewport->totalCount(),
                TableConstants::RESULT_KEY_TOTAL_EXACT => $viewport->totalExact(),
            ],
            $acceptKey,
            $page,
            $browserKey,
        );
    }

    /**
     * Appends a created row to the tail of the window it belongs at.
     *
     * The frozen-viewport rule: a new row arrives on its own only where its arrival shifts
     * nothing already shown, which is the tail of a window that reaches the end of the set and
     * has a free slot. That the window is such a one is settled before this is called; the query
     * comes in as an argument for the same reason, the caller having built it to ask.
     *
     * The row is delivered whatever the count says. A window whose total has stopped at its
     * ceiling still gets its new row; what it does not get is a page count, and its total
     * travels as the ceiling with the word that it is not exact.
     *
     * The row is recorded before the frame is built, and a row the window did not hold goes last
     * in its display order, so the two edges the frame names are the place of the first shown row
     * and the place of the row just appended.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows and total are updated in place
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableQueryDTO $query Query this window was served by
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @throws TableRowKeyMissingException When the mutated row is a placeholder and carries no key
     */
    private function emitViewportAppend(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableQueryDTO $query,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        $counted = $this->countedTotal($viewport, $viewport->totalCount() + 1);
        $totalCount = $counted[TableConstants::RESULT_KEY_TOTAL_COUNT];
        $totalExact = $counted[TableConstants::RESULT_KEY_TOTAL_EXACT];
        $wireRow = $this->browserRowToWire($table->browserRow($mutation->row), $this->viewerTableOf($page, $acceptKey, $table));
        $anchor = $table->anchorForRow($mutation->row, $query);
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        $viewport->recordTotal($totalCount, $totalExact);
        $viewport->recordRow((string) $mutation->rowKey, $wireRow, $anchor);

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_VIEWPORT_APPEND,
            new TableViewportAppendDTO(
                $page,
                $browserKey,
                $wireRow,
                $totalCount,
                $totalExact,
                $this->pageCount($totalCount, $viewport->limit, $totalExact),
                $viewport->firstAnchor(),
                $viewport->lastAnchor(),
            ),
            $acceptKey,
            window: $viewport,
        );
    }

    /**
     * Announces a row the window has not shown - a created one, or one an edit brought into it - without sending it.
     *
     * The window is told that the set moved under it and where the row fell - above it or
     * between the rows it holds - and that is all: the key travels so the same row announced
     * twice counts once, the row body does not travel at all. Nothing is written into the
     * window's memory either, an announced row not being part of it; the next edit that leaves
     * that row inside the window therefore announces it again, and the client counts the key once.
     *
     * The table is not asked anything here - no row for the wire, no anchor. This runs on every
     * foreign create in every window of every connection, and it makes no request of the source.
     *
     * The total arrives as the caller settled it. A create brings one more: the append's
     * arithmetic, legitimate for the append's reason - a window with a filter map reaches that road
     * only once the source has said the row is in its set, and a window with none holds every row.
     * An edit brings the total the window already has, a row that moved within the set adding none
     * to it. A window whose count stopped at its ceiling is announced to all the same - the early
     * return the count path takes on an inexact total is no model here, that one being about a
     * number where this is about a row.
     *
     * @param TableViewportSubscription $viewport Connection's window; its total is updated in place
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableRowPlacement $placement Where the row falls against the window, above it or inside it
     * @param array{totalCount: int, totalExact: bool} $total Total the frame carries, with the word on it
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     */
    private function emitViewportAnnounce(
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableRowPlacement $placement,
        array $total,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        $totalCount = $total[TableConstants::RESULT_KEY_TOTAL_COUNT];
        $totalExact = $total[TableConstants::RESULT_KEY_TOTAL_EXACT];
        $viewport->recordTotal($totalCount, $totalExact);

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_VIEWPORT_ANNOUNCE,
            new TableViewportAnnounceDTO(
                $page,
                $browserKey,
                (string) $mutation->rowKey,
                $placement,
                $totalCount,
                $totalExact,
                $this->pageCount($totalCount, $viewport->limit, $totalExact),
            ),
            $acceptKey,
            window: $viewport,
        );
    }

    /**
     * Takes back the word of a row the window may have been announced, now that it is deleted.
     *
     * The server keeps no memory of what it announced to whom ({@see self::emitViewportAnnounce()}
     * writes nothing into the window), so the word goes to every window that does not hold the
     * row, and the client drops a key it was never told about. A row the window holds is not
     * this road's: the row delta takes it away.
     *
     * Only the key travels. The total of the delete goes out on its own frame
     * ({@see self::emitViewportCount()}), and a second carrier of the same numbers would give one
     * event two sources of one truth. Nothing is counted here and the window is not touched.
     *
     * @param TableViewportSubscription $viewport Window where the row was announced
     * @param TableRowMutationDTO $mutation Delete mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     */
    private function emitViewportUnannounce(
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_VIEWPORT_UNANNOUNCE,
            new TableViewportUnannounceDTO($page, $browserKey, (string) $mutation->rowKey),
            $acceptKey,
            window: $viewport,
        );
    }

    /**
     * Reads where a row the window does not hold falls against one connection's window.
     *
     * The answer is the same for a created row and for one an edit moved: either way the row
     * stands where it stands now, and the window is judged by its boundaries, not by the row's past.
     *
     * The place is read off the rows the window shows now, against the first and the last of them
     * in the order that window asked for ({@see TableViewportSubscription::rowAnchors()}). The
     * edges of the build would not do: a window loses, gains and moves rows after it was served,
     * and a row would then be placed against rows no longer on the screen (HIL-2881). The table
     * does the comparing because the places are written in its own names
     * ({@see ViewportTable::placeRowAgainst()}). Nothing here asks the row source where the row
     * goes: this runs once per window per foreign write, and every window of every connection
     * watching the table runs it.
     *
     * A window that shows no row is read against the place standing right before it, as its build
     * named it ({@see TableViewportSubscription::emptiedFrame()}). A row not below that place
     * belongs to the pages before this one and is above the window; a row below it, and any row of
     * a window built from the start of the set, is at the tail or below the window.
     *
     * A window with a filter map — a search, or a table's own filters — is first a question of
     * whether the row is in its SET, and that question belongs to the source rather than to the
     * order. It is read from the answer the count shares, and only for such a window: one with
     * no filter holds every row and asks nothing. Once the source says yes, the shown rows are
     * of the same set and the comparison is as sound as anywhere; until then a row that is not
     * in the set would be placed against rows that are.
     *
     * A refusal means "the place cannot be read", not "the row is elsewhere". A window that asked
     * for no order is held in the row source's own sequence, and no comparison of field values
     * reproduces that; it is refused before the source is asked. A window with a filter map whose
     * table cannot say, or whose table was refused the question, has no set to place the row in. A
     * window showing a row whose place is not known - any of its rows, not only an outermost one -
     * does not know its own order, so neither edge of it is proven. A window that shows no row and
     * was given no frame has nothing to compare with, and unless it holds the end of the set with
     * room to spare it is refused. A table that cannot compare the row with a place refuses it as
     * well. A no - the row is outside the set - returns null too, for another reason: there is no
     * place to read, and the count path then leaves the window as it is.
     *
     * A zero from the comparison reads as inside the window. The order is total, the row key
     * settling it (HIL-786), so a new row does not sit exactly where a shown one does.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableQueryDTO $query Query this window was served by
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change, null when the table would not say
     * @return ?TableRowPlacement Where the row lands, or null when the window cannot say
     */
    private function viewportPlacement(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableQueryDTO $query,
        Closure $membership,
    ): ?TableRowPlacement {
        $row = $mutation->row;
        if ($row === null || $query->sort === null) {
            return null;
        }
        if ($viewport->filter !== [] && $membership() !== true) {
            return null;
        }

        $shownRowKeys = $viewport->rowIds();
        if ($shownRowKeys === []) {
            $frame = $viewport->emptiedFrame();
            if ($frame === null) {
                // The window was built empty, or its source reports no frame. It shifts nothing by
                // definition, but not every such window holds the end of the set: one that arrived at
                // emptiness backwards - the client asked for the rows before its anchor and they had
                // all been deleted by then - is holding a hole in the middle, and
                // {@see TableViewportSubscription::reachesEnd()} says so by refusing any anchor
                // direction but After. Its new row can lie anywhere in the set, so this window cannot
                // say where, and a place it cannot read is not a place at its tail.
                return $this->viewportIsLastPageWithRoom($viewport) ? TableRowPlacement::Tail : null;
            }
            if ($frame->before !== null) {
                $againstBefore = $table->placeRowAgainst($row, $frame->before, $query);
                if ($againstBefore === null) {
                    return null;
                }
                if ($againstBefore <= 0) {
                    return TableRowPlacement::Above;
                }
            }

            return $this->viewportIsLastPageWithRoom($viewport) ? TableRowPlacement::Tail : TableRowPlacement::Below;
        }

        $rowAnchors = $viewport->rowAnchors();
        $shownAnchors = [];
        foreach ($shownRowKeys as $shownRowKey) {
            $shownAnchor = $rowAnchors[$shownRowKey] ?? null;
            if ($shownAnchor === null) {
                return null;
            }
            $shownAnchors[] = $shownAnchor;
        }

        $againstFirst = $table->placeRowAgainst($row, $shownAnchors[0], $query);
        if ($againstFirst === null) {
            return null;
        }
        if ($againstFirst < 0) {
            return TableRowPlacement::Above;
        }

        $againstLast = $table->placeRowAgainst($row, $shownAnchors[count($shownAnchors) - 1], $query);
        if ($againstLast === null) {
            return null;
        }
        if ($againstLast <= 0) {
            return TableRowPlacement::Inside;
        }

        return $this->viewportIsLastPageWithRoom($viewport) ? TableRowPlacement::Tail : TableRowPlacement::Below;
    }

    /**
     * Reads where an edit leaves a row the window is already showing.
     *
     * The question is not the one {@see self::viewportPlacement()} answers about an arriving
     * row: that one decides whether a row nobody sees may appear on its own, this one decides
     * whether a row somebody is looking at stays where it is. Both hand back a place rather than
     * a verdict, so the caller is the only one that turns a place into a frame.
     *
     * The boundaries are the places of the row's NEIGHBOURS — the first and the last delivered
     * row other than the edited one ({@see TableViewportSubscription::rowAnchors()}) — and never
     * the row's own former place, the rule {@see self::viewportRowIndex()} keeps for the slot.
     * Judged against itself, an edge row loses every comparison: its own old place is the
     * boundary, and any step outward reads as leaving a window that has nothing beyond it. The
     * delivered places are what the window is, and not the anchors of the snapshot: a window
     * collects rows after it was served — an appended tail row, a row re-sent by an earlier
     * delta — and the snapshot's boundaries stop describing it.
     *
     * A row past a boundary only claims to leave the window, and the claim is settled by what
     * lies past that edge ({@see self::viewportRowStaysWithinFrame()}): a window holding the start
     * of the set ({@see TableViewportSubscription::reachesStart()}) has nowhere above it for the
     * row to go, and a window framed from above by the place of the row standing right before it
     * keeps a row that stays strictly below that place. Either way the row stays inside and takes
     * the top slot, and the same holds below. The frame and the edge of the set only PROVE that
     * the row stayed: a window whose source reported no frame, or whose table could not compare
     * the row with it, does not know what lies past its edges and answers the removal, so it
     * never goes on showing a row this page no longer has (owner's decision, HIL-987, which stays
     * exactly where there is no proof).
     *
     * "Cannot say" is answered wherever a place would be a guess: a window with no order, a
     * window whose rows were recorded without their places, a boundary the table could not name,
     * a comparison the table refused, and a window of one row that cannot prove on both sides that
     * the row stayed. The caller sends the row as moved without a position then, which is honest in both
     * directions — the row is not claimed to have stayed, and it is not put at an index computed
     * from nothing.
     *
     * @param ViewportTable $table Table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableQueryDTO $query Query this window was served by
     * @return ?TableRowPlacement Where the edited row lands, or null when the window cannot say
     */
    private function viewportRowPlacementAfterUpdate(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableQueryDTO $query,
    ): ?TableRowPlacement {
        $row = $mutation->row;
        if ($row === null || $query->sort === null) {
            return null;
        }

        $anchors = $viewport->rowAnchors();
        if ($anchors === []) {
            return null;
        }

        unset($anchors[(string) $mutation->rowKey]);
        if ($anchors === []) {
            return $this->viewportRowStaysWithinFrame($table, $viewport, $row, $query, TableAnchorDirection::Before)
                && $this->viewportRowStaysWithinFrame($table, $viewport, $row, $query, TableAnchorDirection::After)
                ? TableRowPlacement::Inside
                : null;
        }

        $firstAnchor = reset($anchors);
        $lastAnchor = end($anchors);
        if ($firstAnchor === null || $lastAnchor === null) {
            return null;
        }

        $againstFirst = $table->placeRowAgainst($row, $firstAnchor, $query);
        if ($againstFirst === null) {
            return null;
        }
        if ($againstFirst < 0) {
            return $this->viewportRowStaysWithinFrame($table, $viewport, $row, $query, TableAnchorDirection::Before)
                ? TableRowPlacement::Inside
                : TableRowPlacement::Above;
        }

        $againstLast = $table->placeRowAgainst($row, $lastAnchor, $query);
        if ($againstLast === null) {
            return null;
        }
        if ($againstLast > 0) {
            return $this->viewportRowStaysWithinFrame($table, $viewport, $row, $query, TableAnchorDirection::After)
                ? TableRowPlacement::Inside
                : TableRowPlacement::Below;
        }

        return TableRowPlacement::Inside;
    }

    /**
     * Whether a shown row that moved past its outermost neighbour on one side PROVABLY stayed on the page.
     *
     * Two things prove it. A window holding the edge of the set on that side has nowhere past it
     * for the row to go. Otherwise the place framing the window on that side is where the next
     * page begins, and a row standing strictly inside it is still on this one.
     *
     * The frame only proves, it never disproves: a window whose source reported no frame, and a
     * table that cannot compare the row with the frame's place - which is written in the keys of
     * the row source, and a table whose row fields are named otherwise does not carry them - have
     * no proof, and the row is answered as leaving, as it was before the frame existed (HIL-987).
     *
     * A row standing exactly at the framing place is outside: a window taken from an anchor holds
     * the rows strictly after (or before) it, so asking for the window again would not return the
     * row here either.
     *
     * @param ViewportTable $table Table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param AbstractTableRow $row Row as the edit left it
     * @param TableQueryDTO $query Query this window was served by
     * @param TableAnchorDirection $side Side of the window the row moved out towards: Before above it, After below
     * @return bool Whether the row is proven to stay on the page on that side
     */
    private function viewportRowStaysWithinFrame(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        AbstractTableRow $row,
        TableQueryDTO $query,
        TableAnchorDirection $side,
    ): bool {
        if ($side === TableAnchorDirection::Before ? $viewport->reachesStart() : $viewport->reachesEnd()) {
            return true;
        }

        $frame = $viewport->frame();
        if ($frame === null) {
            return false;
        }

        $place = $side === TableAnchorDirection::Before ? $frame->before : $frame->after;
        if ($place === null) {
            return false;
        }

        $against = $table->placeRowAgainst($row, $place, $query);

        return $against !== null && ($side === TableAnchorDirection::Before ? $against > 0 : $against < 0);
    }

    /**
     * Counts which slot of the window an edited row lands in.
     *
     * The row is placed against the places of its NEIGHBOURS and never against its own former
     * one, because the two questions have different answers: a size going from 1,1 GB to 1,4 GB
     * between neighbours of 2 GB and 0,5 GB stands at a new place and in the same slot, and a
     * window comparing the row with its past would mark it "will move" and then move it nowhere.
     *
     * The answer is the number of shown rows that stand above the edited one, which is that
     * row's index once it is put back among them. It is asked only of a row that stays inside
     * the window, so a count over the shown rows is the whole answer.
     *
     * @param ViewportTable $table Table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableQueryDTO $query Query this window was served by
     * @return ?int Zero-based slot the row lands in, or null when a neighbour could not be placed against
     */
    private function viewportRowIndex(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableQueryDTO $query,
    ): ?int {
        $row = $mutation->row;
        if ($row === null) {
            return null;
        }

        $rowKey = (string) $mutation->rowKey;
        $index = 0;
        foreach ($viewport->rowAnchors() as $key => $anchor) {
            if ((string) $key === $rowKey) {
                continue;
            }
            if ($anchor === null) {
                return null;
            }
            $against = $table->placeRowAgainst($row, $anchor, $query);
            if ($against === null) {
                return null;
            }
            if ($against > 0) {
                $index++;
            }
        }

        return $index;
    }

    /**
     * Whether the window still holds the dataset end and has a free slot for one row.
     *
     * A non-paginated window (no limit) always has room; otherwise the window must
     * hold fewer than its limit and reach the end of the set, so a new tail row neither
     * pushes a row out nor belongs to a later page.
     *
     * The end is the build's answer ({@see TableViewportSubscription::reachesEnd()}), and it is over
     * once the server told this window that unheld rows follow it
     * ({@see TableViewportSubscription::hasRowsAfter()}): a row that went past a full last page stays
     * past it when a shown row is deleted, and a new row put at the tail would stand in its place.
     * A recount that finds nothing after the window gives the end back. A window told nothing about
     * the rows after it is judged by its build alone.
     *
     * The word is asked here and not in {@see TableViewportSubscription::reachesEnd()}, which also
     * proves that an edited bottom row stayed on the page
     * ({@see self::viewportRowStaysWithinFrame()}): a window built at the end of the set has no
     * place framing it from below, so without that answer every edit of its bottom row would read
     * as the row leaving.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @return bool Whether a tail row fits without shifting the window
     */
    private function viewportIsLastPageWithRoom(TableViewportSubscription $viewport): bool
    {
        $hasRoom = $viewport->limit === TableConstants::NO_LIMIT || count($viewport->rowIds()) < $viewport->limit;

        return $hasRoom && $viewport->hasRowsAfter() !== true && $viewport->reachesEnd();
    }

    /**
     * Whether the window has an edge: a place after which a recount asks for the rows that follow it.
     *
     * That is the place of the last shown row. A window that shows no row asks after the place right
     * before it, or from the start of the set when it was built from there; its frame says which
     * ({@see TableViewportSubscription::emptiedFrame()}), and without a frame it has no edge.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @return bool Whether the window is bounded, ordered and knows the place to recount after
     */
    private function viewportHasEdge(TableViewportSubscription $viewport): bool
    {
        return $viewport->appliedSort() !== null
            && $viewport->limit !== TableConstants::NO_LIMIT
            && ($viewport->lastAnchor() !== null || $viewport->emptiedFrame() !== null);
    }

    /**
     * Settles the word on rows after an ordered window when an edit moves a row it does not hold.
     *
     * An edit carries the source's fields and the window orders by the table row's fields, and
     * nothing in general ties the two — a user's presence is read from sessions — so the crossing
     * is read from the row's place and from the word last given to this window (owner decision,
     * 28.09.2026, HIL-1160). Below a window told that none follow, the word becomes that some do,
     * without a query, unless the table says the row is not in the set. Above or inside a window
     * told that some follow, the recount at the end of the flush settles it; such a window has no
     * tail to land at ({@see self::viewportIsLastPageWithRoom()}). A place that cannot be read
     * takes that recount too.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $browserKey Browser table key
     * @param string $page Subscribed page key
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change
     * @param Closure(): ?TableRowPlacement $placement Edited row's place, read at most once per change
     * @return ?array{totalCount: int, totalExact: bool, hasRowsAfter?: bool} New total with the word on it, or null when unchanged or marked
     */
    private function viewportEdgeAfterEdit(
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $browserKey,
        string $page,
        Closure $membership,
        Closure $placement,
    ): ?array {
        if ($viewport->hasRow((string) $mutation->rowKey)
            || !$this->viewportHasEdge($viewport)
            || $viewport->hasRowsAfter() === null
        ) {
            return null;
        }

        $place = $placement();
        if ($place === null) {
            return $this->markTotalRecount($acceptKey, $viewport);
        }
        if ($place === TableRowPlacement::Below) {
            if ($viewport->hasRowsAfter() === true) {
                return null;
            }

            return $membership() === false
                ? null
                : $this->countedTotal($viewport, $viewport->totalCount(), hasRowsAfter: true);
        }
        if ($viewport->hasRowsAfter() === true) {
            return $this->markTotalRecount($acceptKey, $viewport);
        }

        return null;
    }

    /**
     * Emits a viewport count shift if mutation arithmetic can settle it, or marks the window for recount.
     *
     * In an exact window with no filter active, the type of the change settles the count by
     * row-level type (create +1, delete -1, update none), unless the window's edge needs a recount
     * or an edit of a row the window does not hold moves the word on rows after it. The type is
     * row-level faithful because each table builds it that way. With a filter active, the row is placed
     * against the set by asking the table about that one row; if that one row settles the count,
     * the count is updated and emitted immediately.
     *
     * Where one row cannot decide the total (row outside the window under search/filter, a table that
     * cannot say or refused, mutations other than create/update/delete, or when the count is already
     * capped past the ceiling and something other than create arrives), the window is marked for a
     * single whole-set recount at the end of the flush ({@see self::recountMarkedWindows()}). This
     * honours the F5 rule (table-subscription.md:38-41) while keeping the recount down to at most one
     * per window per flush.
     *
     * A window whose count already stopped at its ceiling sends nothing on create ("at least 500"
     * plus one is still "at least 500"). On update or delete, the window is marked for recount at the
     * end of the flush so it returns to exact if the set dropped below the ceiling.
     *
     * The one signal that does cross that line upward is the crossing itself: an exact total that grows
     * past the ceiling is sent once, as the ceiling with the word that it is not exact, and after that
     * the window is silent until it drops below or is re-queried.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window; its total is updated in place
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change, null when the table would not say
     * @param Closure(): ?TableRowPlacement $placement Created or edited row's place, read at most once per change
     * @throws InvalidArgumentException When the viewport count signal cannot be named
     */
    private function emitViewportCount(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $acceptKey,
        string $page,
        string $browserKey,
        Closure $membership,
        Closure $placement,
    ): void {
        if (!$viewport->totalExact()) {
            if ($mutation->type !== TableMutationType::Create) {
                $this->markTotalRecount($acceptKey, $viewport);
            }

            return;
        }

        $total = $this->viewportTotalAfterMutation(
            $table,
            $viewport,
            $mutation,
            $page,
            $acceptKey,
            $browserKey,
            $membership,
            $placement,
        );
        if ($total === null) {
            return;
        }

        $this->sendViewportTotal($viewport, $total, $acceptKey, $page, $browserKey);
    }

    /**
     * Recalculates total count and declared facet counts for windows marked during this flush.
     *
     * @param array<string, PageSubscriptionContext> $skippedSubscriptions Addresses whose effects failed this flush
     * @throws InvalidArgumentException When an emitted signal cannot be named
     */
    private function recountMarkedWindows(array $skippedSubscriptions): void
    {
        foreach (array_keys($this->totalRecounts + $this->facetRecounts) as $acceptKey) {
            $totals = $this->totalRecounts[$acceptKey] ?? [];
            $facets = $this->facetRecounts[$acceptKey] ?? [];
            foreach (array_keys($totals + $facets) as $tableKey) {
                $totalMark = $totals[$tableKey] ?? null;
                $facetMark = $facets[$tableKey] ?? null;
                $totalWindow = $totalMark === null ? null : $this->currentMarkedWindow(...$totalMark);
                $facetWindow = $facetMark === null ? null : $this->currentMarkedWindow(...$facetMark);
                $viewport = $totalWindow ?? $facetWindow;
                if ($viewport === null) {
                    continue;
                }

                [$context] = $totalWindow !== null ? $totalMark : $facetMark;
                $subscriber = $context->acceptKey;
                $page = $context->subscription->page;
                if ($this->shouldSkipPageFanOut($context, $skippedSubscriptions)
                    || $context->router->hasPageDeliveryFailure($subscriber)
                    || $this->windowSetAside($subscriber, $viewport)
                    || $context->router->isTableWindowOwed($subscriber, $tableKey)
                ) {
                    continue;
                }

                $previous = $this->activePageFanOut;
                $this->activePageFanOut = $context;
                try {
                    if ($totalWindow !== null) {
                        $table = $this->viewportTable($tableKey);
                        if ($table !== null) {
                            $total = $this->viewportFilteredTotal($table, $viewport, $page, $subscriber);
                            $current = $this->currentMarkedWindow($context, $viewport);
                            if ($total !== null && $current !== null) {
                                $this->sendViewportTotal($current, $total, $subscriber, $page, $tableKey);
                            }
                        }
                    }

                    if ($facetWindow !== null) {
                        $current = $this->currentMarkedWindow($context, $facetWindow);
                        if ($current !== null) {
                            $this->sendTableFacetCounts($page, $subscriber, $current);
                        }
                    }
                } finally {
                    $this->activePageFanOut = $previous;
                }
            }
        }
    }

    /**
     * Records a new total on the viewport and emits table_viewport_count when the total or the word moved.
     *
     * A frame whose total and exactness match what the window holds still goes out when it carries
     * a word different from the one last given to this window. An exact total above zero that says
     * nothing about that word leaves the word as it stands.
     *
     * A total that arrives without the word takes one here when the window asked for no order: such
     * a window has no edge a table could be asked about, so the word is read off the count
     * ({@see TableViewportSubscription::hasRowsAfterByCount()}). It is recorded and compared the
     * same way as the word of an edge, so the count of such a window is not sent again while neither
     * its number nor its word moved.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param array{totalCount: int, totalExact: bool, hasRowsAfter?: bool} $total Resolved total count and exactness
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @throws InvalidArgumentException When the viewport count signal cannot be named
     */
    private function sendViewportTotal(
        TableViewportSubscription $viewport,
        array $total,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return;
        }
        $totalCount = $total[TableConstants::RESULT_KEY_TOTAL_COUNT];
        $totalExact = $total[TableConstants::RESULT_KEY_TOTAL_EXACT];
        $hasRowsAfter = $total[TableConstants::RESULT_KEY_HAS_ROWS_AFTER]
            ?? $viewport->hasRowsAfterByCount($totalCount, $totalExact);
        if ($totalCount === $viewport->totalCount()
            && $totalExact === $viewport->totalExact()
            && ($hasRowsAfter === null || $hasRowsAfter === $viewport->hasRowsAfter())
        ) {
            return;
        }

        $viewport->recordTotal($totalCount, $totalExact, $hasRowsAfter);

        $this->queueAddressedTableSignal(
            SignalTypeConstants::TABLE_VIEWPORT_COUNT,
            new TableViewportCountDTO(
                $page,
                $browserKey,
                $totalCount,
                $totalExact,
                $this->pageCount($totalCount, $viewport->limit, $totalExact),
                hasRowsAfter: $hasRowsAfter,
            ),
            $acceptKey,
            window: $viewport,
        );
    }

    /**
     * Places a total under the ceiling a windowed count stops at.
     *
     * A window whose total grew past the ceiling reports the ceiling and says the number is not
     * exact; a window with no limit reads its whole set anyway, so nothing is capped there.
     *
     * @param TableViewportSubscription $viewport Connection's window
     * @param int $totalCount Total the mutation arithmetic arrived at
     * @param ?bool $hasRowsAfter Whether unheld rows follow the window, or null when not established
     * @return array{totalCount: int, totalExact: bool, hasRowsAfter?: bool} Total as it travels, with the word on it
     */
    private function countedTotal(TableViewportSubscription $viewport, int $totalCount, ?bool $hasRowsAfter = null): array
    {
        $overCeiling = $viewport->limit !== TableConstants::NO_LIMIT && $totalCount > TableConstants::COUNT_CEILING;

        $total = [
            TableConstants::RESULT_KEY_TOTAL_COUNT => $overCeiling ? TableConstants::COUNT_CEILING : $totalCount,
            TableConstants::RESULT_KEY_TOTAL_EXACT => !$overCeiling,
        ];
        if (!$overCeiling && $hasRowsAfter !== null) {
            $total[TableConstants::RESULT_KEY_HAS_ROWS_AFTER] = $hasRowsAfter;
        }

        return $total;
    }

    /**
     * Resolves the filtered total after a mutation when one row decides it, or null/marks for recount.
     *
     * A create of a row the window holds moves nothing and asks for no recount, whatever the
     * filter: the build, the append or the own create that put the row into the window brought a
     * total with the row already in it.
     *
     * With no filter of any kind the mutation type settles the rest: every row is in the set, so a
     * create is one more and a delete is one fewer. A delete outside a window with an edge
     * still needs a recount: the deletion carries no row, so its former place is unknown.
     * Arithmetic settles the total but cannot settle whether rows remain after this window
     * (owner decision, HIL-1153). An unreadable create takes the same road.
     *
     * An edit of a row outside an ordered window is no longer nothing. The edit carries the
     * source's fields and the window orders by the table row's fields, and nothing in general
     * ties the two — a user's presence is read from sessions — so the crossing is read from the
     * row's place and from the word on rows after the window (owner decision, 28.09.2026, HIL-1160).
     *
     * With a filter active the set is not every row, and what the count needs is one bit — is
     * this row in the set now? That is asked of the table, and the answer decides:
     * - a created row moves the count by one when it belongs to the set and not at all when it does not;
     * - a row the window is holding was in the set by construction, so a delete takes one off and an
     *   update takes one off if the row has left the set, while staying in the set moves nothing;
     * - a row outside the window cannot be settled: whether it was in the set before this change is a
     *   question about its previous state, which is not kept anywhere. The window is marked for a recount
     *   at the end of the flush.
     *
     * A table that cannot answer or refuses the question also has its window marked for recount at the
     * end of the flush, rather than re-querying the whole set on every change.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $page Subscribed page key
     * @param string $acceptKey Target accept key
     * @param string $browserKey Browser table key
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change, null when the table would not say
     * @param Closure(): ?TableRowPlacement $placement Created or edited row's place, read at most once per change
     * @return ?array{totalCount: int, totalExact: bool, hasRowsAfter?: bool} New total with the word on it, or null when unchanged/marked
     */
    private function viewportTotalAfterMutation(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        string $page,
        string $acceptKey,
        string $browserKey,
        Closure $membership,
        Closure $placement,
    ): ?array {
        $query = $this->viewportQuery($viewport);
        $unfiltered = $query->search === null && $viewport->filter === [];
        if ($mutation->type === TableMutationType::Create) {
            if ($viewport->hasRow((string) $mutation->rowKey)) {
                return null;
            }

            $contains = $unfiltered ? true : $membership();
            if ($contains === null) {
                return $this->markTotalRecount($acceptKey, $viewport);
            }
            if (!$contains) {
                return null;
            }
            $place = $placement();
            if ($place === null && $this->viewportHasEdge($viewport)) {
                return $this->markTotalRecount($acceptKey, $viewport);
            }

            return $this->countedTotal(
                $viewport,
                $viewport->totalCount() + 1,
                hasRowsAfter: $place === TableRowPlacement::Below ? true : null,
            );
        }

        if ($unfiltered) {
            return match ($mutation->type) {
                TableMutationType::Delete => !$viewport->hasRow((string) $mutation->rowKey) && $this->viewportHasEdge($viewport)
                    ? $this->markTotalRecount($acceptKey, $viewport)
                    : $this->countedTotal($viewport, max(0, $viewport->totalCount() - 1)),
                TableMutationType::Update => $this->viewportEdgeAfterEdit(
                    $viewport,
                    $mutation,
                    $acceptKey,
                    $browserKey,
                    $page,
                    $membership,
                    $placement,
                ),
                default => $this->markTotalRecount($acceptKey, $viewport),
            };
        }

        $contains = $membership();
        if ($contains === null) {
            return $this->markTotalRecount($acceptKey, $viewport);
        }

        $inWindow = $viewport->hasRow((string) $mutation->rowKey);
        $oneFewer = $this->countedTotal($viewport, max(0, $viewport->totalCount() - 1));

        return match ($mutation->type) {
            TableMutationType::Delete => $inWindow ? $oneFewer : $this->markTotalRecount($acceptKey, $viewport),
            TableMutationType::Update => $inWindow
                ? ($contains ? null : $oneFewer)
                : $this->markTotalRecount($acceptKey, $viewport),
            default => $this->markTotalRecount($acceptKey, $viewport),
        };
    }

    /**
     * @param string $acceptKey Target accept key
     * @param TableViewportSubscription $viewport Window that the next total would describe
     * @return null No immediate count arithmetic frame
     */
    private function markTotalRecount(string $acceptKey, TableViewportSubscription $viewport): null
    {
        $context = $this->activePageFanOut($acceptKey);
        if ($context !== null && $this->windowMarkIsCurrent($context, $viewport)) {
            $this->totalRecounts[$acceptKey][$viewport->tableKey] = [$context, $viewport];
        }

        return null;
    }

    /**
     * @param string $acceptKey Target accept key
     * @param TableViewportSubscription $viewport Window that the facet marks describe
     */
    private function markFacetRecount(string $acceptKey, TableViewportSubscription $viewport): void
    {
        $context = $this->activePageFanOut($acceptKey);
        if ($context !== null && $this->windowMarkIsCurrent($context, $viewport)) {
            $this->facetRecounts[$acceptKey][$viewport->tableKey] = [$context, $viewport];
        }
    }

    /**
     * @param string $acceptKey Target accept key
     * @param TableViewportSubscription $viewport Window frozen or tried during this flush
     */
    private function setWindowAside(string $acceptKey, TableViewportSubscription $viewport): void
    {
        $context = $this->activePageFanOut($acceptKey);
        if ($context !== null && $this->windowMarkIsCurrent($context, $viewport)) {
            $this->setAsideThisFlush[$acceptKey][$viewport->tableKey] = [$context, $viewport];
        }
    }

    /**
     * @param string $acceptKey Target accept key
     * @param TableViewportSubscription $viewport Window about to be tried
     * @return bool Whether this subscription already set this window aside
     */
    private function windowSetAside(string $acceptKey, TableViewportSubscription $viewport): bool
    {
        $mark = $this->setAsideThisFlush[$acceptKey][$viewport->tableKey] ?? null;

        return $mark !== null && $this->currentMarkedWindow(...$mark) === $viewport;
    }

    /**
     * @param PageSubscriptionContext $context Original address of deferred work
     * @param TableViewportSubscription $viewport Window the work was accepted for
     * @return ?TableViewportSubscription Current copy of the held window, including a rendered-field refinement
     */
    private function currentMarkedWindow(PageSubscriptionContext $context, TableViewportSubscription $viewport): ?TableViewportSubscription
    {
        if (!$context->isCurrent() || isset($this->deferredPageFanOut[$context->acceptKey])) {
            return null;
        }

        $current = $context->router->getTableViewport($context->acceptKey, $viewport->tableKey);

        return $current !== null && $viewport->isSameWindow($current) ? $current : null;
    }

    /**
     * @param PageSubscriptionContext $context Original address of a marked window
     * @param TableViewportSubscription $viewport Window at that address when the mark was made
     * @return bool Whether both parts of the mark still address this window
     */
    private function windowMarkIsCurrent(PageSubscriptionContext $context, TableViewportSubscription $viewport): bool
    {
        return $context->isCurrent() && !isset($this->deferredPageFanOut[$context->acceptKey])
            && $context->router->getTableViewport($context->acceptKey, $viewport->tableKey) === $viewport;
    }

    /**
     * Asks the table whether a changed row is in the window's set now.
     *
     * The one place the question is put: the count and the classifier both read its answer
     * through the once-only closure of {@see self::emitViewportDelta()}. A refusal is read as
     * "cannot say", which is what a table that does not answer says too, and the log line is what
     * tells the two apart from outside.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param TableQueryDTO $query Query this window was served by
     * @param string $page Subscribed page key
     * @param string $acceptKey Target accept key
     * @return ?bool Whether the row is in the set, or null when the table cannot say or refused
     */
    private function viewportRowInSet(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        TableRowMutationDTO $mutation,
        TableQueryDTO $query,
        string $page,
        string $acceptKey,
    ): ?bool {
        try {
            return $table->containsRow($mutation->rowKey, $table->scopeSearch($query));
        } catch (Throwable $e) {
            Logger::error(
                "Viewport asked whether a row is still in its set and was refused: table={$viewport->tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, rowKey={$mutation->rowKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );

            return null;
        }
    }

    /**
     * Recounts the set and, for a window with an edge, whether unheld rows follow it.
     *
     * The query starts after the place of the last row the window shows now, and only a row the
     * window does not hold proves there is another page. A shown row can lie after that place as
     * well - one edited while its slot could not be told stays where it was on the screen - so the
     * query asks for one more row than the window holds: whatever shown rows come back, an unheld
     * one is among them if any follows. For a window that shows no row the query starts after the
     * place right before it, or at the start of the set when the window was built from there, and
     * any row that comes back follows it. One query answers both the total and the edge. Rows without
     * rowsBefore may be the first of the set, the address ignored, and leave the edge unanswered; an
     * empty snapshot answers it, since an ignored address would have brought those rows.
     *
     * An exact total of zero carries no word. The window holds none at zero either
     * ({@see TableViewportSubscription::recordTotal()}), so a word sent with it would differ from the
     * held one and send the same count again at every recount of the empty set.
     *
     * @param ViewportTable $table Viewport table the window is on
     * @param TableViewportSubscription $viewport Connection's window
     * @param string $page Subscribed page key
     * @param string $acceptKey Target accept key
     * @return ?array{totalCount: int, totalExact: bool, hasRowsAfter?: bool} Filtered total with the word on it, or null when the query fails
     */
    private function viewportFilteredTotal(
        ViewportTable $table,
        TableViewportSubscription $viewport,
        string $page,
        string $acceptKey,
    ): ?array {
        try {
            $query = $this->viewportQuery($viewport);
            $hasEdge = $this->viewportHasEdge($viewport);
            if ($hasEdge) {
                $query = new TableQueryDTO(
                    search: $query->search,
                    sort: $query->sort,
                    limit: count($viewport->rowIds()) + 1,
                    filter: $query->filter,
                    anchor: $viewport->lastAnchor() ?? $viewport->emptiedFrame()?->before,
                    anchorDirection: TableAnchorDirection::After,
                    pageIndex: null,
                    shownFields: $query->shownFields,
                );
            }
            $snapshot = $table->getPage($query);
            $total = [
                TableConstants::RESULT_KEY_TOTAL_COUNT => $snapshot->totalCount,
                TableConstants::RESULT_KEY_TOTAL_EXACT => $snapshot->totalExact,
            ];
            $addressHonored = $snapshot->rowsBefore !== null || $snapshot->rows === [];
            if ($hasEdge && $snapshot->totalExact && $snapshot->totalCount > 0 && $addressHonored) {
                $total[TableConstants::RESULT_KEY_HAS_ROWS_AFTER] = false;
                foreach ($snapshot->rows as $row) {
                    if (!$viewport->hasRow((string) $row->requireRowKey())) {
                        $total[TableConstants::RESULT_KEY_HAS_ROWS_AFTER] = true;
                        break;
                    }
                }
            }

            return $total;
        } catch (Throwable $e) {
            // Null here means "the count did not change", so a refused re-query is
            // indistinguishable from a steady total: this window's paginator freezes
            // on its old number and nothing anywhere says why.
            Logger::error(
                "Viewport count kept a stale total after its re-query failed: table={$viewport->tableKey}, "
                    . "page={$page}, acceptKey={$acceptKey}, "
                    . 'exception=' . $e::class . ", message={$e->getMessage()}, "
                    . 'at=' . basename($e->getFile()) . ':' . $e->getLine(),
            );

            return null;
        }
    }

    /**
     * Maps an in-window mutation to its pending row delta, or null otherwise.
     *
     * Out-of-window changes carry no row here — their effect is the live count (and,
     * for an inbound last-page row, a later append); a row outside the window that an edit
     * brought into it is announced by {@see self::announceViewportEntry()}. An in-window delete
     * drops the row from the delivered set and removes it; an in-window update re-sends it.
     *
     * An update whose row comes out identical to the one this connection was already
     * given sends nothing at all: what reaches the screen is the rendered row, not the
     * record behind it, so a change to a field the row does not carry would otherwise
     * raise a gate badge whose "apply" leaves the screen exactly as it was. Membership of a
     * narrowed set is asked BEFORE that exit, because it is not a question about values: a
     * row can leave a filtered set over a field the delivered row never carried, and then the
     * payload is the same while the count, settled just before, has already taken it off.
     * Past the exit the question is asked once more for a set that looks unnarrowed, which a
     * table's own standing narrowing makes necessary; the answer itself is computed only once.
     *
     * A window whose tab declared the fields it draws is compared a second time, on that part of
     * the row alone (HIL-880). The second comparison takes back only the plain update below: a row
     * that stayed in its slot and changed nothing any cell reads is recorded and sent nowhere. The
     * removals and the move are left to the whole row, since leaving a set and moving in the order
     * happen over fields nobody draws as readily as over the drawn ones.
     *
     * An update that does change the rendered row is then classified by what it does to the
     * WINDOW, because that is what the gate holds — position and membership, not the fields of
     * a record (HIL-793). A row that left the filtered set and a row that moved past an edge of
     * the window are removals, told apart by their reason because only the first of them moves
     * the count; a row that changed its slot inside the window is a move carrying that slot; and
     * a row that stayed in its slot is the plain update, which the reader's screen applies at
     * once. The window that cannot say — no order, no remembered places, a table that refused a
     * comparison — sends the move without a slot rather than promising either answer.
     *
     * @param TableViewportSubscription $viewport Connection's window; its delivered rows are updated in place
     * @param ViewportTable $table Viewport table the window is on
     * @param TableRowMutationDTO $mutation Mutation the table built for the change
     * @param string $page Subscribed page key
     * @param string $acceptKey Connection the delta is for, whose rows a viewer is shown hidden
     * @param string $browserKey Browser table key
     * @param bool $own Whether this receiver authored the change (applies at once, never gated)
     * @param bool $focused Whether this receiver holds the row in focus for an open dialog, so a removal carries the row
     * @param Closure(): ?bool $membership Whether the row is in the set now, asked at most once per change, null when the table would not say
     * @return ?TableViewportDeltaDTO Pending row delta, or null when no row in the window changed
     * @throws TableRowKeyMissingException When the mutated row is a placeholder and carries no key
     */
    private function rowDeltaForMutation(
        TableViewportSubscription $viewport,
        ViewportTable $table,
        TableRowMutationDTO $mutation,
        string $page,
        string $acceptKey,
        string $browserKey,
        bool $own,
        bool $focused,
        Closure $membership,
    ): ?TableViewportDeltaDTO {
        $rowKey = (string) $mutation->rowKey;
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return null;
        }
        if (!$viewport->hasRow($rowKey)) {
            return null;
        }

        if ($mutation->type === TableMutationType::Delete) {
            $viewport->forgetRow($rowKey);

            return TableViewportDeltaDTO::rowRemoved(
                $page,
                $browserKey,
                $mutation->rowKey,
                TableViewportDeltaDTO::REASON_DELETED,
                $own,
            );
        }

        if ($mutation->row === null) {
            return null;
        }

        $query = $this->viewportQuery($viewport);
        $viewerTable = $this->viewerTableOf($page, $acceptKey, $table);
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return null;
        }
        $narrowed = $query->search !== null || $viewport->filter !== [];
        if ($narrowed && $membership() === false) {
            // Asked before the digest: a row can leave a narrowed set over a field the rendered
            // row does not carry, and then the payload is the same while the count has already
            // taken the row off. Silenced here, the screen would keep a row the counter no longer has.
            $body = $focused ? $this->browserRowToWire($table->browserRow($mutation->row), $viewerTable) : null;
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return null;
            }
            $viewport->forgetRow($rowKey);

            return TableViewportDeltaDTO::rowRemoved($page, $browserKey, $mutation->rowKey, TableViewportDeltaDTO::REASON_LEFT_SET, $own, $body);
        }

        $wireRow = $this->browserRowToWire($table->browserRow($mutation->row), $viewerTable);
        if ($viewport->matchesRow($rowKey, $wireRow)) {
            return null;
        }

        // The row did change, but perhaps only in fields no cell draws (HIL-880). That silences
        // one answer and no other: "the row changed where it stands". Leaving the set and moving
        // in the order are still judged on the whole row below, because a row does both over a
        // field nobody draws, and a screen kept quiet about it would disagree with its own set.
        $drawnAsBefore = $viewport->matchesRenderedRow($rowKey, $wireRow);

        if (!$narrowed && $membership() === false) {
            // Still asked of a set that looks unnarrowed from outside: a table can carry a
            // standing narrowing in its own SQL, and without the question its fallen-out rows
            // would stay in the window for good.
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return null;
            }
            $viewport->forgetRow($rowKey);

            return TableViewportDeltaDTO::rowRemoved(
                $page,
                $browserKey,
                $mutation->rowKey,
                TableViewportDeltaDTO::REASON_LEFT_SET,
                $own,
                $focused ? $wireRow : null,
            );
        }

        if ($query->sort === null) {
            // A window in the source's own sequence has no place for a row to have moved from,
            // so the edit is a value and nothing else. This is the leaf's own case (HIL-793):
            // most of the framework's own pages declare no order at all, and holding their
            // edits behind the gate raised a badge whose Apply changed nothing on the screen.
            $anchor = $table->anchorForRow($mutation->row, $query);
            if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
                return null;
            }
            $viewport->recordRow($rowKey, $wireRow, $anchor);

            return $drawnAsBefore ? null : TableViewportDeltaDTO::rowUpdated(
                $page,
                $browserKey,
                $mutation->rowKey,
                $wireRow,
                $own,
            );
        }

        $placement = $this->viewportRowPlacementAfterUpdate($table, $viewport, $mutation, $query);
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return null;
        }
        if ($placement === TableRowPlacement::Above || $placement === TableRowPlacement::Below) {
            $viewport->forgetRow($rowKey);

            return TableViewportDeltaDTO::rowRemoved(
                $page,
                $browserKey,
                $mutation->rowKey,
                TableViewportDeltaDTO::REASON_MOVED_OUT,
                $own,
                $focused ? $wireRow : null,
            );
        }

        $slot = $placement === TableRowPlacement::Inside
            ? $this->viewportRowIndex($table, $viewport, $mutation, $query)
            : null;
        $shownAt = array_search($rowKey, $viewport->rowIds(), true);
        $staysInSlot = $slot !== null && $slot === $shownAt;
        $anchor = $table->anchorForRow($mutation->row, $query);
        if (!$this->isFanOutCurrent($acceptKey, $viewport)) {
            return null;
        }
        $viewport->recordRow(
            $rowKey,
            $wireRow,
            $anchor,
            position: $staysInSlot ? null : $slot,
        );

        if ($staysInSlot) {
            return $drawnAsBefore ? null : TableViewportDeltaDTO::rowUpdated(
                $page,
                $browserKey,
                $mutation->rowKey,
                $wireRow,
                $own,
            );
        }

        return TableViewportDeltaDTO::rowMoved(
            $page,
            $browserKey,
            $mutation->rowKey,
            $wireRow,
            $slot,
            $own,
        );
    }

    /**
     * Queues an addressed worker-to-client table signal for one accept key.
     *
     * @param string $signalName Signal type name
     * @param SignalDataInterface $data Signal payload
     * @param string $acceptKey Target accept key
     * @param ?PageSubscriptionContext $context Original address when the effect was built outside its scope
     * @param ?TableViewportSubscription $window Original held window for this frame
     * @param ?PageAnswerAttempt $behind Page answer of an addressed reply whose main frame must leave before this frame may
     * @throws InvalidArgumentException When the signal cannot be named
     */
    private function queueAddressedTableSignal(
        string $signalName,
        SignalDataInterface $data,
        string $acceptKey,
        ?PageSubscriptionContext $context = null,
        ?TableViewportSubscription $window = null,
        ?PageAnswerAttempt $behind = null,
    ): void {
        $context ??= $this->activePageFanOut($acceptKey);
        $router = $context?->router ?? Hilos::$sr;
        if ($router === null || ($context !== null
            && (!$context->isCurrent() || ($window !== null && !$this->windowMarkIsCurrent($context, $window))))
        ) {
            return;
        }

        $source = new SignalSource(SignalSource::WORKER);
        $type = new SignalType(SignalTypeConstants::WS_USER);
        $name = new SignalName($signalName);
        $addressed = new WebSocketSignalData(data: $data, targetAcceptKey: $acceptKey);
        if ($context === null) {
            $router->queueSignal($source, $type, $name, $addressed);
        } else {
            // A whole answer supplies its own page admission to the queue, including for its facets.
            $admitted = $router->pageFanOutAnswer($acceptKey) === $context ? null : $context->admitsQueuedSignal(...);
            $router->queueGuardedSignal(
                $source,
                $type,
                $name,
                $addressed,
                static fn (): bool => ($admitted === null || $admitted())
                    && (!($data instanceof PageResponseSignalData) || !$router->hasPageDeliveryFailure($acceptKey))
                    && ($behind === null || $behind->hasLeft())
                    && ($window === null || ($current = $router->getTableViewport($acceptKey, $window->tableKey)) !== null
                        && $window->isSameWindow($current)),
                tableRegistration: $context->subscription,
            );
        }
    }

    /**
     * Page count under a window size; at least one, one when unpaginated, and none when unknown.
     *
     * A total that stopped at its ceiling supports no page count at all: the number would be the
     * pages of the ceiling and not of the set. Null is what the frames turn into an absent key,
     * because zero would read as a table with no pages.
     *
     * @param int $totalCount Total rows matching the filter
     * @param int $limit Window size (TableConstants::NO_LIMIT = all rows)
     * @param bool $totalExact Whether that total is the size of the set rather than the ceiling it stopped at
     * @return ?int Page count, or null when the total is not exact
     */
    private function pageCount(int $totalCount, int $limit, bool $totalExact): ?int
    {
        if (!$totalExact) {
            return null;
        }
        if ($limit <= TableConstants::NO_LIMIT) {
            return 1;
        }

        return max(1, (int) ceil($totalCount / $limit));
    }

    /**
     * Collects logical row keys visible in a full browser table snapshot.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params for this page subscription
     * @return list<int|string> Logical row keys for current source items
     */
    private function snapshotRowKeys(
        BrowserSourceConfig $browserConfig,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): array {
        $rowKeys = [];
        $seen = [];
        foreach ($this->anchorRowConfigs($browserConfig) as $rowConfig) {
            if (($rowConfig[BrowserFieldKey::MANY] ?? false) === true) {
                continue;
            }

            $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
            if (!is_array($source)) {
                continue;
            }

            $sourceItems = $this->sourceItemsForSnapshot($source);
            if ($sourceItems === []) {
                continue;
            }

            foreach ($sourceItems as $sourceItem) {
                if (!$this->sourceItemMatchesWhere($rowConfig, $sourceItem, $acceptKey, $pageParams, $browserParams)) {
                    continue;
                }

                $rowKey = $this->rowKeyForSourceItem($rowConfig, $sourceItem, $acceptKey, $pageParams, $browserParams);
                if ($rowKey === null || isset($seen[(string) $rowKey])) {
                    continue;
                }

                $seen[(string) $rowKey] = true;
                $rowKeys[] = $rowKey;
            }
        }

        return $rowKeys;
    }

    /**
     * Returns the row configs that own full-snapshot row keys.
     *
     * Only the first non-many source is the row anchor. Joined sources enrich
     * that row and must not add their own keys to the full browser snapshot.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @return list<array<string, mixed>> Anchor row config or an empty list
     */
    private function anchorRowConfigs(BrowserSourceConfig $browserConfig): array
    {
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            if (($rowConfig[BrowserFieldKey::MANY] ?? false) === true) {
                continue;
            }

            return [$rowConfig];
        }

        return [];
    }

    /**
     * Loads source items used for a full browser snapshot.
     *
     * DB-backed anchors must use a fresh full query so lazy key-only
     * collections do not shrink list pages to already-cached rows.
     *
     * A query that fails is not an empty page. The refusal travels to the caller, which is the
     * only place that can tell the subscriber its page did not arrive; swallowed here it would
     * arrive looking complete and empty.
     *
     * @param array<string, mixed> $source Browser source declaration
     * @return list<mixed> Snapshot source items
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DbCollectionNotReadableException When the database collection is mounted but not read here
     * @throws RtCollectionNotReadableException When the runtime collection is mounted but not read here
     * @throws DatabaseException When the source collection cannot be loaded or queried
     */
    private function sourceItemsForSnapshot(array $source): array
    {
        $collection = $this->sourceCollection($source);
        if ($collection instanceof DbCollection && $this->sourceType($source) === BrowserSourceType::DB) {
            $result = $collection->queryPageItems(new TableQueryDTO());
            $rows = $result[TableConstants::RESULT_KEY_ROWS] ?? [];

            return is_array($rows) ? array_values($rows) : [];
        }

        if (!is_iterable($collection)) {
            return [];
        }

        return is_array($collection) ? array_values($collection) : iterator_to_array($collection, false);
    }

    /**
     * Finds current source items that contribute to a logical browser row.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param int|string $rowKey Logical row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @param string $browserKey Browser table key, named when a declaration is refused
     * @param array<string, array<string, array<string, list<mixed>>>> $joinedItems Joined db items
     *     already read for the whole snapshot, by source key, join column and join value; empty
     *     on the reactive path
     * @return list<mixed> Current source items matching this row source
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When reading a joined database source fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function sourceItemsForRow(
        array $rowConfig,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $sources,
        string $browserKey,
        array $joinedItems,
    ): array {
        $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
        if (!is_array($source)) {
            return [];
        }

        $collection = $this->sourceCollection($source);
        if ($collection instanceof DbCollection && $this->sourceType($source) === BrowserSourceType::DB) {
            $collection = $this->dbSourceItemsForRow($rowConfig, $source, $collection, $rowKey, $sources, $browserKey, $joinedItems);
        }
        if (!is_iterable($collection)) {
            return [];
        }

        $items = [];
        foreach ($collection as $sourceItem) {
            if (!$this->sourceItemMatchesRowKey($rowConfig, $sourceItem, $rowKey, $acceptKey, $pageParams, $browserParams)) {
                continue;
            }
            if (!$this->sourceItemMatchesWhere($rowConfig, $sourceItem, $acceptKey, $pageParams, $browserParams)) {
                continue;
            }
            if (!$this->sourceItemMatchesVia($rowConfig, $sourceItem, $sources)) {
                continue;
            }

            $items[] = $sourceItem;
        }

        return $items;
    }

    /**
     * Narrows a database source to the rows that can belong to one browser row.
     *
     * Walking the collection instead would answer with whatever this process already holds: a
     * key-lazy collection loads by key and nothing else, so a set owned by somebody else's key
     * is invisible to a walk and the row arrives silently short. Three declarations, three
     * readings — the join column is the child's own key and is read by key; it is a foreign key
     * and the table is asked for it; it is neither, and the declaration is refused out loud
     * rather than answered with a plausible empty list.
     *
     * Ahead of the first two the agent serving the subscription is asked whether the rows are its
     * own: rows it answers for come from it, and the collection is not read ({@see BrowserSourceOwner}).
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param array<string, mixed> $source Browser source declaration
     * @param DbCollection $collection Database collection the source names
     * @param int|string $rowKey Logical row key
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @param string $browserKey Browser table key, named when the declaration is refused
     * @param array<string, array<string, array<string, list<mixed>>>> $joinedItems Joined db items
     *     already read for the whole snapshot, by source key, join column and join value
     * @return iterable<mixed> Rows that can belong to this browser row
     * @throws PageInternalErrorException When the declaration names no column to join by
     * @throws DatabaseException When the lookup query fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     * @throws HilosException When the owner of source rows cannot answer for them
     */
    private function dbSourceItemsForRow(
        array $rowConfig,
        array $source,
        DbCollection $collection,
        int|string $rowKey,
        array $sources,
        string $browserKey,
        array $joinedItems,
    ): iterable {
        $sourceKey = $this->sourceKey($source);
        if ($sourceKey === null) {
            throw new PageInternalErrorException('Invalid browser source config: source names no key');
        }

        [$joinColumn, $joinValue] = $this->rowConfigJoin($rowConfig, $rowKey, $sources);
        if ($joinColumn === null) {
            throw new PageInternalErrorException(
                "Browser join cannot be read by key: table={$browserKey}, source={$sourceKey} names no join column"
            );
        }
        if ($joinValue === null) {
            return [];
        }

        $ownedItems = $this->servingSourceOwner()?->ownedSourceItems($sourceKey, $joinColumn, $joinValue);
        if ($ownedItems !== null) {
            return $ownedItems;
        }

        if ($collection->isKeyColumn($joinColumn)) {
            $item = $this->sourceItemById($source, (string) $joinValue);

            return $item === null ? [] : [$item];
        }

        if (isset($joinedItems[$sourceKey][$joinColumn])) {
            return $joinedItems[$sourceKey][$joinColumn][(string) $joinValue] ?? [];
        }

        return $collection->whereColumnIs($joinColumn, $joinValue);
    }

    /**
     * Names the agent serving the subscription whose row is being built, when it owns source rows.
     *
     * The page names it for its own snapshot; a live delivery finds it by the subscription it is
     * addressed to. With neither at hand nobody is asked, and the row is read from the collections.
     *
     * @return ?BrowserSourceOwner Serving agent that answers for rows of its own, or null when there is none
     */
    private function servingSourceOwner(): ?BrowserSourceOwner
    {
        if ($this->snapshotSourceOwner !== null) {
            return $this->snapshotSourceOwner;
        }

        $delivery = $this->activePageFanOut;
        if ($this->sourceOwnerLocator === null || $delivery?->subscription === null) {
            return null;
        }

        $this->locatedSourceOwners[$delivery] ??= [$this->sourceOwnerLocator->sourceOwnerServing($delivery->subscription)];

        return $this->locatedSourceOwners[$delivery][0];
    }

    /**
     * Reads the column a row config joins its source by, and the value that column must hold.
     *
     * Which column that is, is {@see BrowserSourceConfig::joinBy()}'s answer, shared with the
     * topology validator so the join a declaration is judged on is the join it is read by. What
     * belongs here is only the value: a VIA join takes it from the anchor fragment of this row,
     * and a row-key join is the row key.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param int|string $rowKey Logical row key
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return array{0: ?string, 1: int|string|null} Join column and the value it must hold
     */
    private function rowConfigJoin(array $rowConfig, int|string $rowKey, array $sources): array
    {
        [$joinColumn, $anchorField] = BrowserSourceConfig::joinBy($rowConfig);
        if ($joinColumn === null) {
            return [null, null];
        }
        if ($anchorField === null) {
            return [$joinColumn, $rowKey];
        }

        return [$joinColumn, $this->normalizeKey($this->sourceFragmentValue($sources, $anchorField))];
    }

    /**
     * Reads every joined database source of a snapshot once, in one query each.
     *
     * {@see self::buildBrowserRow()} runs per row, so a join read there is a query per row —
     * on the chat main list, one per conversation. The keys of a snapshot are known before its
     * rows are built, so a join that reads by the row key is asked for all of them at once and
     * handed out from memory. A join whose value comes from VIA is not here: that value is a
     * field of the anchor fragment, which does not exist until the row is built.
     *
     * @param BrowserSourceConfig $browserConfig Browser source config
     * @param list<int|string> $rowKeys Logical row keys of the snapshot
     * @return array<string, array<string, array<string, list<mixed>>>> Joined items by source key,
     *     join column and join value - by column as well as by source, because one source can be
     *     joined twice by different columns and one basket cannot answer both
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DatabaseException When a lookup query fails
     * @throws LogicException When a database collection is not configured with its class constants
     * @throws CollectionNotManualException When the collection built for a join refuses its own items
     */
    private function joinedItemsForSnapshot(BrowserSourceConfig $browserConfig, array $rowKeys): array
    {
        if ($rowKeys === []) {
            return [];
        }

        $joinedItems = [];
        foreach ($this->rowConfigs($browserConfig) as $rowConfig) {
            $source = $rowConfig[BrowserFieldKey::SOURCE] ?? [];
            $sourceKey = is_array($source) ? $this->sourceKey($source) : null;
            if ($sourceKey === null || $this->sourceType($source) !== BrowserSourceType::DB) {
                continue;
            }

            [$joinColumn, $anchorField] = BrowserSourceConfig::joinBy($rowConfig);
            if ($joinColumn === null || $anchorField !== null) {
                continue;
            }

            $collection = $this->sourceCollection($source);
            if (!$collection instanceof DbCollection || $collection->isKeyColumn($joinColumn)) {
                continue;
            }

            $byJoinValue = [];
            foreach ($collection->whereColumnIn($joinColumn, ...$rowKeys) as $item) {
                $byJoinValue[(string) $this->fieldValue($item, $joinColumn)][] = $item;
            }
            $joinedItems[$sourceKey][$joinColumn] = $byJoinValue;
        }

        return $joinedItems;
    }

    /**
     * Resolves a logical row key from a current source item.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param mixed $sourceItem Current source item
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params for this page subscription
     * @return int|string|null Browser row key
     */
    private function rowKeyForSourceItem(
        array $rowConfig,
        mixed $sourceItem,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): int|string|null {
        $rowKey = $rowConfig[BrowserListFieldKey::ITEM_KEY] ?? $rowConfig[BrowserTableFieldKey::ROW_KEY] ?? null;
        if (is_array($rowKey)) {
            return $this->normalizeKey($this->resolveReference($rowKey, $acceptKey, $pageParams, $browserParams));
        }

        if (is_string($rowKey) && $rowKey !== '') {
            return $this->normalizeKey($this->fieldValue($sourceItem, $rowKey));
        }

        return $this->normalizeKey($this->fieldValue($sourceItem, 'id'));
    }

    /**
     * Checks a current source item against the row-key declaration.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param mixed $sourceItem Current source item
     * @param int|string $rowKey Logical row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @return bool True when the item belongs to the logical row
     */
    private function sourceItemMatchesRowKey(
        array $rowConfig,
        mixed $sourceItem,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): bool {
        $declaredRowKey = $rowConfig[BrowserListFieldKey::ITEM_KEY] ?? $rowConfig[BrowserTableFieldKey::ROW_KEY] ?? null;
        if (is_array($declaredRowKey)) {
            return $this->sameValue($this->resolveReference($declaredRowKey, $acceptKey, $pageParams, $browserParams), $rowKey);
        }

        if (!is_string($declaredRowKey) || $declaredRowKey === '') {
            return true;
        }

        return $this->sameValue($this->fieldValue($sourceItem, $declaredRowKey), $rowKey);
    }

    /**
     * Checks WHERE predicates for a current source item.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param mixed $sourceItem Current source item
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @return bool True when all predicates match
     */
    private function sourceItemMatchesWhere(
        array $rowConfig,
        mixed $sourceItem,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
    ): bool {
        $where = $rowConfig[BrowserFieldKey::WHERE] ?? [];
        if (!is_array($where)) {
            return true;
        }

        foreach ($where as $field => $expected) {
            if (!is_string($field)) {
                continue;
            }
            if (!$this->sameValue(
                $this->fieldValue($sourceItem, $field),
                $this->resolveReference($expected, $acceptKey, $pageParams, $browserParams),
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks VIA predicates against source fragments already built for the row.
     *
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param mixed $sourceItem Current source item
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return bool True when every VIA predicate matches an earlier source value
     */
    private function sourceItemMatchesVia(array $rowConfig, mixed $sourceItem, array $sources): bool
    {
        $via = $rowConfig[BrowserFieldKey::VIA] ?? [];
        if (!is_array($via)) {
            return true;
        }

        foreach ($via as $sourceField => $rowField) {
            if (!is_string($sourceField) || !is_string($rowField)) {
                continue;
            }
            if (!$this->sameValue($this->fieldValue($sourceItem, $sourceField), $this->sourceFragmentValue($sources, $rowField))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Projects configured source and computed fields from one current item.
     *
     * Join fragments keep source values under the same target keys.
     * Computed fields still read the earlier serialized fragments and are evaluated once.
     *
     * @param string $browserKey Browser table key
     * @param array<string, mixed> $rowConfig Browser row source config
     * @param mixed $item Current source item
     * @param int|string $rowKey Logical row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return array{array<string, mixed>, array<string, mixed>} Browser fragment and join fragment
     * @throws PageInternalErrorException When a declaration is malformed
     */
    private function projectSourceItem(
        string $browserKey,
        array $rowConfig,
        mixed $item,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $sources,
    ): array {
        $payload = [];
        $joinPayload = [];
        $fields = $rowConfig[BrowserFieldKey::FIELDS] ?? [];
        if (is_array($fields)) {
            foreach ($fields as $sourceField => $targetField) {
                if (is_int($sourceField)) {
                    $sourceField = $targetField;
                }
                if (!is_string($sourceField) || !is_string($targetField)) {
                    continue;
                }
                $fieldValue = $this->fieldValue($item, $sourceField);
                $joinPayload[$targetField] = $fieldValue;
                $payload[$targetField] = $fieldValue;
            }
        }

        $computed = $rowConfig[BrowserFieldKey::COMPUTED] ?? [];
        if (is_array($computed)) {
            foreach ($computed as $field) {
                if (!is_string($field)) {
                    continue;
                }
                $payload[$field] = $this->computeBrowserField(
                    browserKey: $browserKey,
                    field: $field,
                    rowKey: $rowKey,
                    acceptKey: $acceptKey,
                    pageParams: $pageParams,
                    browserParams: $browserParams,
                    sources: $sources,
                );
                $joinPayload[$field] = $payload[$field];
            }
        }

        return [$payload, $joinPayload];
    }

    /**
     * Reads a source collection from Hilos::$db or Hilos::$rt.
     *
     * Null means one thing only: no collection of that name is mounted. A collection that IS
     * mounted and refused the read raises instead, because the two are not the same answer —
     * "the project mounts it later" is a state the page passes through on its way to working,
     * while a refused read is a defect that would deliver an empty page as though the page
     * itself were empty, and go on doing it for as long as the wiring stays wrong.
     *
     * @param array<string, mixed> $source Browser source declaration
     * @return ?iterable Current source collection, or null when no such collection is mounted
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DbCollectionNotReadableException When the database collection is mounted but not read here
     * @throws RtCollectionNotReadableException When the runtime collection is mounted but not read here
     * @throws DatabaseException When loading the mounted database collection fails
     */
    private function sourceCollection(array $source): ?iterable
    {
        $sourceKey = $this->sourceKey($source);
        $sourceType = $this->sourceType($source);
        if ($sourceKey === null || ($sourceType !== BrowserSourceType::DB && $sourceType !== BrowserSourceType::RT)) {
            throw new PageInternalErrorException('Invalid browser source config: source names no known collection');
        }

        try {
            return $sourceType === BrowserSourceType::DB
                ? Hilos::$db?->{$sourceKey}
                : Hilos::$rt?->{$sourceKey};
        } catch (CollectionNotFoundException|RtCollectionNotFoundException) {
            // An unknown collection under a well-formed declaration: the project may mount
            // it later, and the caller reads that as "nothing to deliver yet".
            return null;
        }
    }

    /**
     * Loads one source item by its source id.
     *
     * Null means the collection holds no such id. A lookup that failed travels instead: the two
     * were one answer before, and a row that refused to be read left the page looking like a
     * page whose row had been deleted.
     *
     * @param array<string, mixed> $source Browser source declaration
     * @param string $sourceId Source id from the DB/RT sync fact
     * @return mixed Source item, or null when the collection holds no such id
     * @throws PageInternalErrorException When a page or source declaration is malformed
     * @throws DbCollectionNotReadableException When the database collection is mounted but not read here
     * @throws RtCollectionNotReadableException When the runtime collection is mounted but not read here
     * @throws DatabaseException When the source collection cannot be loaded or the item cannot be read
     */
    private function sourceItemById(array $source, string $sourceId): mixed
    {
        $collection = $this->sourceCollection($source);
        if (!$collection instanceof ArrayAccess) {
            return null;
        }

        $item = $collection[$sourceId] ?? null;
        if ($item !== null || !ctype_digit($sourceId)) {
            return $item;
        }

        return $collection[(int) $sourceId] ?? null;
    }

    /**
     * Reads one field from an array or magic item.
     *
     * The fallback below answers one question — "this item carries no such field" — so only that
     * question is caught here. A field whose read failed for any other reason is not a field the
     * item does not have, and answering it out of `toArray()` or with null would file a broken
     * read under a missing name.
     *
     * Three species say that one thing, because three kinds of item can arrive: a database view
     * item, a runtime view item, and the object layer underneath the first. They sit in three
     * exception families and are named here one by one; there is no common base to narrow to
     * that would not also catch a failed read.
     *
     * @param mixed $item Source item or row
     * @param string $field Field name
     * @return mixed Field value, or null when the item carries no such field
     */
    private function fieldValue(mixed $item, string $field): mixed
    {
        if (is_array($item)) {
            return $item[$field] ?? null;
        }

        try {
            return $item->{$field};
        } catch (PropertyNotFoundException|PropertyNotAccessibleException|RtItemPropertyNotFoundException) {
            if (is_object($item) && method_exists($item, 'toArray')) {
                $payload = $item->toArray();
                if (is_array($payload) && array_key_exists($field, $payload)) {
                    return $payload[$field];
                }
            }
        }

        return null;
    }

    /**
     * Resolves a browser config reference or returns a literal value.
     *
     * @param mixed $value Literal value or reference declaration
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @return mixed Resolved value
     */
    private function resolveReference(mixed $value, string $acceptKey, array $pageParams, array $browserParams): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $type = $value[BrowserRefKey::TYPE] ?? null;
        $key = $value[BrowserRefKey::KEY] ?? null;

        return match ($type) {
            BrowserRefType::ACCEPT_KEY => $acceptKey,
            BrowserRefType::PAGE_PARAM => is_string($key) ? ($pageParams[$key] ?? null) : null,
            BrowserRefType::TABLE_PARAM => is_string($key) ? ($browserParams[$key] ?? null) : null,
            default => null,
        };
    }

    /**
     * Returns one field value from already built source fragments.
     *
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @param string $field Field name to find
     * @return mixed Field value or null
     */
    private function sourceFragmentValue(array $sources, string $field): mixed
    {
        foreach ($sources as $sourcePayload) {
            if (is_array($sourcePayload) && array_key_exists($field, $sourcePayload)) {
                return $sourcePayload[$field];
            }
        }

        return null;
    }

    /**
     * Reads a source declaration type.
     *
     * @param array<string, mixed> $source Browser source declaration
     * @return ?string Source type, or null when the declaration names none
     */
    private function sourceType(array $source): ?string
    {
        $type = $source[BrowserSourceKey::TYPE] ?? null;

        return is_string($type) ? $type : null;
    }

    /**
     * Reads a source declaration key.
     *
     * @param array<string, mixed> $source Browser source declaration
     * @return ?string Source collection key, or null when the declaration names none
     */
    private function sourceKey(array $source): ?string
    {
        $key = $source[BrowserSourceKey::KEY] ?? null;

        return is_string($key) ? $key : null;
    }

    /**
     * Normalizes a row key to the browser-supported scalar contract.
     *
     * @param mixed $value Raw key value
     * @return int|string|null Normalized key
     */
    private function normalizeKey(mixed $value): int|string|null
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        return null;
    }

    /**
     * Reads one changed value that the caller already found present, materializing that field alone.
     *
     * @param array<string, mixed>|RtRowValues $values Current or previous changed field values
     * @param string $key Key the value resides under
     * @return mixed Native field value
     * @throws InvalidFormatException When segmented values are not a field map
     * @throws NativeLogicException When a segmented lease already closed
     */
    private static function changedValue(array|RtRowValues $values, string $key): mixed
    {
        return is_array($values) ? $values[$key] : $values->field($key)?->toNative();
    }

    /**
     * @param array<string, mixed>|RtRowValues $values Changed field values in either carried form
     * @return bool Whether no field is carried at all
     * @throws NativeLogicException When a segmented lease already closed
     */
    private static function changedValuesEmpty(array|RtRowValues $values): bool
    {
        return is_array($values) ? $values === [] : $values->isEmptyMap();
    }

    /**
     * Compares config and source values with numeric-string tolerance.
     */
    private function sameValue(mixed $left, mixed $right): bool
    {
        if ((is_int($left) || is_string($left)) && (is_int($right) || is_string($right))) {
            return (string) $left === (string) $right;
        }

        return $left === $right;
    }

    /**
     * Validates route params declared by a browser page config.
     *
     * @param mixed $paramConfigs Browser param declarations
     * @param PageRouteParams $params Route params from the subscription request
     * @throws PageSubscriptionException When a required param is missing or malformed
     */
    private function validateParams(mixed $paramConfigs, PageRouteParams $params): void
    {
        if (!is_array($paramConfigs)) {
            return;
        }

        foreach ($paramConfigs as $paramKey => $paramConfig) {
            if (!is_string($paramKey) || !is_array($paramConfig)) {
                continue;
            }

            $isRequired = ($paramConfig[BrowserParamKey::REQUIRED] ?? false) === true;
            if (($paramConfig[BrowserParamKey::TYPE] ?? BrowserParamType::STRING) === BrowserParamType::POSITIVE_INT) {
                if ($isRequired) {
                    $params->requirePositiveInt($paramKey);
                } else {
                    $params->getPositiveInt($paramKey);
                }
                continue;
            }

            if ($isRequired) {
                $params->requireString($paramKey);
            } else {
                $params->getString($paramKey);
            }
        }
    }

    /**
     * Enforces page-level access checks in a fixed order: lockdown, level, guards.
     *
     * The protected-mode route lockdown is checked first, as defense-in-depth behind
     * the master welcome choke: while the freeze is up every connection is refused all
     * page data with one domain sentence, the initiator's included, regardless of the
     * page's own guards (the lockdown is total, no per-page whitelist), and the
     * verification window is the one phase that reads a connection back in. The
     * page's declared ACCESS_LEVEL comes second ({@see PageAccessGate}): checking it
     * here — not only at subscribe time — is what starves a kept-alive denied
     * subscription of fan-out and table-window data, because most framework admin
     * pages declare no browser guards at all. The level lets a viewer of the admin view
     * mode through, and what leaves for them is hidden by the bridge, not refused here.
     * The page's own browser guards run last.
     *
     * @param string $page Page name the config belongs to
     * @param BrowserPageConfig $pageConfig Browser page config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @throws PageServiceUnavailableException When the protected-mode freeze locks this connection out
     * @throws PageSubscriptionException When the access level or a guard rejects the subscription, or a guard declares an unsupported type
     */
    private function assertPageGuards(string $page, BrowserPageConfig $pageConfig, string $acceptKey, array $pageParams): void
    {
        if ($this->protectedModeLocksOut($acceptKey)) {
            throw new PageServiceUnavailableException();
        }

        $hilosClass = $this->hilosClass;
        $pageClass = $hilosClass::PAGES[$page] ?? null;
        if (is_string($pageClass)) {
            PageAccessGate::assert($pageClass, $acceptKey);
        }

        $this->assertGuardConfigs($pageConfig, $acceptKey, $pageParams);
    }

    /**
     * Whether every page guard passes for this connection — the non-throwing twin
     * of {@see self::assertPageGuards}.
     *
     * Browser delivery paths (the reactive fan-out and the table window) re-check
     * this on EVERY fan-out instead of relying on the subscription being absent: a
     * subscription is intentionally kept alive after a guard failure (the
     * live-promotion model, see PageSignalRouter::dispatchPageSubscribe), so a
     * guard-failed subscription must receive nothing WHILE the guard fails yet
     * resume the instant it passes (the missing resource appears / access granted).
     *
     * A malformed declaration is not a refusal and does not answer false: it leaves by the
     * rethrow below. PageInternalErrorException is a child of PageSubscriptionException, so
     * until that rethrow the two reached the same answer, and no caller could tell a connection
     * that is denied from a page that is broken. Each delivery path holds a trap for the broken
     * page — the traps sit outside this call and were unreachable for as long as it was
     * swallowed here.
     *
     * @param string $page Page name the config belongs to
     * @param BrowserPageConfig $pageConfig Browser page config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @return bool Whether this connection may receive the page's browser data now
     * @throws PageInternalErrorException When a guard or a source declaration is malformed
     * @throws DbCollectionNotReadableException When a guard's database collection is not read here
     * @throws RtCollectionNotReadableException When a guard's runtime collection is not read here
     */
    private function pageGuardsAllow(string $page, BrowserPageConfig $pageConfig, string $acceptKey, array $pageParams): bool
    {
        try {
            $this->assertPageGuards($page, $pageConfig, $acceptKey, $pageParams);
        } catch (PageInternalErrorException $e) {
            throw $e;
        } catch (PageSubscriptionException) {
            return false;
        }

        return true;
    }

    /**
     * Runs the browser guards a page declared, in declaration order.
     *
     * The one loop both entries share: the subscription request
     * ({@see self::assertSubscriptionAccess}) and the delivery paths
     * ({@see self::assertPageGuards}) judge a page's guards by the same code, so the
     * two cannot drift into judging it differently.
     *
     * @param BrowserPageConfig $pageConfig Browser page config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @throws PageSubscriptionException When a guard rejects the subscription
     * @throws PageInternalErrorException When a guard declares an unsupported type
     */
    private function assertGuardConfigs(BrowserPageConfig $pageConfig, string $acceptKey, array $pageParams): void
    {
        foreach ($pageConfig->guardConfigs() as $guard) {
            match ($guard[BrowserGuardKey::TYPE] ?? null) {
                BrowserGuardType::DB_EXISTS => $this->assertDbExistsGuard($guard, $acceptKey, $pageParams),
                BrowserGuardType::ACCESS => $this->assertAccessGuard($guard, $acceptKey),
                BrowserGuardType::AUTHENTICATED => $this->assertAuthenticatedGuard($acceptKey),
                default => throw new PageInternalErrorException('Unsupported browser guard type'),
            };
        }
    }

    /**
     * Whether the protected-mode freeze locks this connection out of all page data.
     *
     * Reads the daemon-owned runtime singleton synced into this worker; false (open)
     * when this process holds no runtime state, which is not a project declining the
     * mode - the row is mounted for every project that has an RT context. Same
     * lightweight in-memory read the master welcome path uses.
     *
     * The session behind the connection is offered beside its accept key, so this gate answers the
     * same way the master's welcome path does for the browser that started the operation (HIL-655).
     * The token comes from the session stage of the runtime connection roster - the framework's own
     * seam, the one {@see SessionCarrier} reads - and a connection the roster does not carry hashes
     * to null, which is the accept-key-only verdict this gate gave before.
     *
     * Neither name is a way past the freeze itself: while the node is frozen the row refuses every
     * connection, the initiator's included, and only the verification window reads the two names
     * as an admission (HIL-718).
     *
     * @param string $acceptKey Subscriber accept key
     * @return bool Whether this connection is frozen out right now
     */
    private function protectedModeLocksOut(string $acceptKey): bool
    {
        $freeze = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($freeze === null) {
            return false;
        }

        $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey)?->sessionToken;

        return $freeze->locksOut(
            $acceptKey,
            $sessionToken === null ? null : ProtectedModeRuntime::hashSessionToken($sessionToken),
        );
    }

    /**
     * Enforces a DB-exists browser guard.
     *
     * @param array<string, mixed> $guard Browser guard config
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @throws PageSubscriptionException When the guarded DB item is absent
     */
    private function assertDbExistsGuard(array $guard, string $acceptKey, array $pageParams): void
    {
        $source = $guard[BrowserGuardKey::SOURCE] ?? [];
        if (!is_array($source)) {
            return;
        }

        $key = $this->normalizeKey(
            $this->resolveReference($guard[BrowserGuardKey::KEY] ?? null, $acceptKey, $pageParams, []),
        );
        if ($key === null || $this->sourceItemById($source, (string) $key) !== null) {
            return;
        }

        if (($guard[BrowserGuardKey::ERROR] ?? null) === BrowserSubscriptionError::FORBIDDEN) {
            throw new PageForbiddenException('Access forbidden');
        }

        throw new PageResourceNotFoundException("Resource #{$key} not found");
    }

    /**
     * Enforces an access browser guard: the connection's current user must exist
     * in the guard source and hold a truthy value in the named flag field (e.g.
     * `admin`). A guest (no resolvable authenticated user) is denied with a 401 —
     * the session is anonymous and must authenticate — while an authenticated user
     * missing the flag is denied with a 403, the same forbidden code an
     * access-denied DB_EXISTS guard uses.
     *
     * @param array<string, mixed> $guard Browser guard config
     * @param string $acceptKey Subscriber accept key
     * @throws PageUnauthorizedException When the subscriber is an anonymous session
     * @throws PageForbiddenException When the authenticated user lacks the flag
     * @throws PageInternalErrorException When the guard config is malformed
     */
    private function assertAccessGuard(array $guard, string $acceptKey): void
    {
        $userId = $this->resolveCurrentUserId($acceptKey);
        if ($userId === null) {
            throw new PageUnauthorizedException('Authentication required');
        }

        $source = $guard[BrowserGuardKey::SOURCE] ?? [];
        $field = $guard[BrowserGuardKey::FIELD] ?? null;
        if (!is_array($source) || !is_string($field) || $field === '') {
            throw new PageInternalErrorException('Invalid access guard config');
        }

        $user = $this->sourceItemById($source, (string) $userId);
        if ($user === null || $this->fieldValue($user, $field) !== true) {
            throw new PageForbiddenException('Access forbidden');
        }
    }

    /**
     * Enforces an authenticated browser guard: the connection must resolve to any
     * user. Unlike the ACCESS guard it carries no flag or source — a guest (no
     * resolvable user) is denied with a 401, and any authenticated user passes.
     * The page-level counterpart of the AUTH_ACTIONS action guard, for a page that
     * is readable only once signed in (e.g. the profile page).
     *
     * @param string $acceptKey Subscriber accept key
     * @throws PageUnauthorizedException When the subscriber is an anonymous session
     */
    private function assertAuthenticatedGuard(string $acceptKey): void
    {
        if ($this->resolveCurrentUserId($acceptKey) === null) {
            throw new PageUnauthorizedException('Authentication required');
        }
    }

    /**
     * Resolves the durable user id behind a connection's accept key, or null when
     * the connection has no user (a guest, or before any project identity).
     *
     * Reads the project seam ({@see self::resolveConnectionIdentity}) and flattens
     * its three states back to the two the guards judge by, answering null both for
     * a guest and for an identity still on its way. Flattening is safe on both paths
     * that reach a guard, for two different reasons: a client's own frame is judged
     * only after the dispatcher has held it ({@see PageSignalRouter::releasePendingFrames}),
     * so "not yet known" there means the deadline passed and today's verdict applies;
     * the reactive fan-out re-checks the same guards on every delivery and never went
     * through a frame at all, and a delivery it skips resumes on the next fan-out the
     * moment the guard passes — the live-promotion model.
     *
     * Sealed on purpose: a project answers the three-state seam instead, so there is
     * one connection→user source and not two that can disagree. `final` and not
     * `private` because the failure modes differ — an override attempt has to fail at
     * class load, where it is read as the instruction it is, rather than compile into
     * a second method this class never calls.
     *
     * @param string $acceptKey Subscriber accept key
     * @return ?int Durable user id, or null when none is resolvable
     */
    final protected function resolveCurrentUserId(string $acceptKey): ?int
    {
        return $this->resolveConnectionIdentity($acceptKey)->userId;
    }

    /**
     * Resolves who is behind a connection, or says the answer has not arrived yet.
     *
     * The framework has no acceptKey -> user mapping — that identity is
     * project-owned (the project's runtime connection registry), written by the
     * agent that owns the WebSocket lifecycle in ITS worker and read here in
     * whatever worker serves the page. A project that uses the ACCESS guard or any
     * non-PUBLIC page level overrides this to read its own mapping: no row for this
     * accept key means the handshake write has not crossed the RT sync yet, so the
     * answer is {@see ConnectionIdentity::pending()}; a row means
     * {@see ConnectionIdentity::resolved()} with whatever user it names, including
     * null for a guest.
     *
     * The framework default is a settled "nobody", so a project that has not wired
     * identity behaves exactly as before and never parks a frame: guarded pages
     * close to everyone rather than leaking, and nothing waits for an answer that
     * would never come.
     *
     * @param string $acceptKey Subscriber accept key
     * @return ConnectionIdentity Who is behind the connection, or the pending state
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(null);
    }

    /**
     * Resolves the authenticated user behind an accept key for the auth gates.
     *
     * Public seam over {@see self::resolveCurrentUserId} so the action dispatcher
     * ({@see PageSignalRouter::dispatchAction}) can gate a page's AUTH_ACTIONS and
     * the page access gate ({@see PageAccessGate}) can serve AUTHENTICATED/ADMIN
     * page levels, without either owning the connection→user mapping. Returns null
     * for an anonymous session, which the callers deny with a 401.
     *
     * @param string $acceptKey Acting connection accept key
     * @return ?int Authenticated user id, or null when the session is anonymous
     */
    public function resolveActionUserId(string $acceptKey): ?int
    {
        return $this->resolveCurrentUserId($acceptKey);
    }

    /**
     * Public seam over {@see self::resolveConnectionIdentity} for the frame dispatcher.
     *
     * Symmetric to the {@see self::resolveActionUserId} / {@see self::resolveCurrentUserId}
     * pair: the guards ask the flattened question, and
     * {@see PageSignalRouter::dispatchPageSubscribe} and its siblings ask this one —
     * whether there is an answer at all — to decide between judging a frame and parking it.
     *
     * @param string $acceptKey Acting connection accept key
     * @return ConnectionIdentity Who is behind the connection, or the pending state
     */
    public function connectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return $this->resolveConnectionIdentity($acceptKey);
    }

    /**
     * Whether the authenticated user holds the admin privilege.
     *
     * The identity seam the page access gate ({@see PageAccessGate}) asks for
     * ADMIN-level pages. The framework answers it from its own person table: the
     * admin flag of the user's `hilos_user` row, the same flag admin:grant writes.
     * A missing row denies, and so does a process with no database layer at all:
     * nobody is an administrator there. A read that failed is not a denial — it
     * passes through (HIL-575). The block is not looked at: a blocked account holds
     * no session to ask with (HIL-289). A project overrides this only when it
     * decides otherwise; when a central authorization hook lands (HIL-309), only
     * this method's body changes — no page declaration moves.
     *
     * Site MCP asks it too, for a caller who is a person, when an operation requires
     * more than guest access; an `admin` operation needs a yes.
     *
     * The read of the person table is named in
     * {@see HilosDbContext::processWideReadCollections()}, and nowhere else (HIL-750).
     * The gate answers for every gated page, in whatever worker serves it,
     * including pages that declare nothing of their own — so no page's topology
     * and no {@see AbstractPage::READS_DB} ever covers this read. An override
     * reading anything else from the DATABASE names it there too: left undeclared
     * it is refused, and the refusal reaches a person as their own admin surface
     * being forbidden to them.
     *
     * @param int $userId Authenticated durable user id
     * @return bool Whether this user may access ADMIN-level pages and actions
     * @throws DatabaseException When reading the user collection fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public function isAdmin(int $userId): bool
    {
        return (Hilos::$db?->users[$userId] ?? null)?->admin === true;
    }

    /**
     * Whether a connection acts as an administrator, its person's own rights or ones carried into a takeover (HIL-1170).
     *
     * Its person is an administrator, or an administrator works inside their account and carries
     * their own rights in. The one question the admin surface is gated by - the page gate and the admin view mode both ask
     * it - so the administrator's rights carried into a takeover open the same pages a grant would.
     * By default they are not carried: the administrator sees the product through the person's eyes,
     * without their own privileges. What is carried is the surface and nothing more: the actions on
     * people (rights, block, deletion, merge, another takeover) re-check the active administrator at
     * the owner, and refuse a session inside a takeover whatever this answers.
     *
     * @param string $acceptKey Connection asked about
     * @param int $userId Person the session acts as
     * @return bool Whether the connection may access ADMIN-level pages and actions
     * @throws DatabaseException When reading the user collection, the session row or the setting fails
     * @throws InvalidArgumentException When a loaded user or session object does not match its collection
     * @throws LogicException When the user or session collection is not configured
     * @throws SettingException When the impersonation setting catalog or value is invalid
     */
    public function actsAsAdmin(string $acceptKey, int $userId): bool
    {
        if ($this->isAdmin($userId)) {
            return true;
        }
        if (!ImpersonationSettings::carriesAdmin()) {
            return false;
        }

        $administratorId = Takeover::administratorBehind($acceptKey);

        return $administratorId !== null && $this->isAdmin($administratorId);
    }

    /**
     * Whether a connection looks at an admin page in the admin view mode - the one place the question is asked.
     *
     * Three facts together: the level is `ADMIN` - a page's `ACCESS_LEVEL` or an upload target's `accessLevel()` -
     * the mode of this node is on, and the connection does not act as an admin ({@see self::actsAsAdmin()}).
     * A session without an account is a viewer too. The cheap fact goes first: with the mode off the answer is no and nothing else is read -
     * not the level, not the database - so a node without the mode sends every frame exactly as before. The mode
     * is the node's runtime row `hilosAdminViewModeRuntime`, not the variable: the environment of a living
     * process cannot change, the row can, and a page never reads the variable itself.
     *
     * Asked on every delivery and never remembered on the subscription: a grant, a revoke or the lever
     * pulled on a living node is what the very next frame goes by. A failed admin lookup answers yes -
     * the bridge closes rather than opens - and says so in the journal.
     *
     * Not final: a test double answers yes to see the viewer's frames without a project's identity.
     * Who is an admin is a project's to decide through isAdmin(), not here.
     *
     * @param PageAccessLevel $level Access level of the page the frame belongs to, or of the upload target a file is declared for
     * @param string $acceptKey Connection the frame goes to
     * @return bool Whether the frame has to pass the bridge before it leaves
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        if (Hilos::$rt?->hilosAdminViewModeRuntime?->enabled !== true) {
            return false;
        }
        if ($level !== PageAccessLevel::ADMIN) {
            return false;
        }

        $userId = $this->resolveActionUserId($acceptKey);
        if ($userId === null) {
            return true;
        }

        try {
            return !$this->actsAsAdmin($acceptKey, $userId);
        } catch (HilosException $e) {
            Logger::error(
                "Admin view mode: whether the user of {$acceptKey} is an admin could not be read ({$e->getMessage()}), "
                . 'so the connection is treated as a viewer.',
            );

            return true;
        }
    }

    /**
     * Hides the fields of a fragment a viewer may not see.
     *
     * The caller has asked {@see self::isAdminViewModeViewer()} already; this only walks the declaration
     * ({@see ViewerFields::hide()}) with the column verdicts of this installation.
     *
     * @param array<array-key, mixed> $payload Fragment as it would travel to an admin
     * @param array<string, WireField> $fields Declaration of the fragment's fields
     * @return array<array-key, mixed> Fragment with every value nothing opened replaced by the hidden mark
     */
    public function hideForViewer(array $payload, array $fields): array
    {
        return ViewerFields::hide(
            $payload,
            $fields,
            $this->viewerColumnShown(...),
            static fn(string $key): bool => Hilos::$setting?->visibleInAdminViewMode($key) === true,
        );
    }

    /**
     * Narrows a window a connection is about to hold to what it may be served as a viewer of the admin view mode.
     *
     * Asked wherever a window is remembered for a connection - a window frame from the tab, a page
     * subscribing it cold or as the tab reported it, a page sent again - so the window that is held is
     * the window that is served. A viewer is not sorted or searched by a field hidden from them: the
     * places a window reports carry the values of the fields it is sorted by, and a search over a
     * hidden field says, row by row, whether the hidden value holds the term. So the order loses what
     * runs over a hidden field ({@see TableSortOrderDTO::within()}), and the window remembers the
     * fields it may be searched by - the ones the table's declaration shows, and its key.
     *
     * A connection that is not a viewer holds the window it asked for; one that stopped being a viewer
     * since its window was remembered holds it without the viewer's limit.
     * An unchanged viewer scope keeps the delivered rows, digests and totals for live classification.
     *
     * @param string $page Page key the window belongs to
     * @param string $acceptKey Connection the window is for
     * @param TableViewportSubscription $viewport Window as the connection asked for it
     * @return TableViewportSubscription The same window, or its copy narrowed for a viewer
     */
    public function viewportForViewer(string $page, string $acceptKey, TableViewportSubscription $viewport): TableViewportSubscription
    {
        if (!$this->isPageViewer($page, $acceptKey)) {
            return $viewport->shownFields === null ? $viewport : $viewport->withViewerScope($viewport->sort, null);
        }

        $table = $this->viewportTable($viewport->tableKey);
        $shown = $table === null ? [] : ViewerFields::shownNames($table->wireFields(), $this->viewerColumnShown(...));
        if ($table instanceof TableDefinition) {
            $shown[] = $table->getRowClass()::keyField();
        }
        $shown = array_values(array_unique($shown));

        $sort = $viewport->sort?->within($shown);
        return $viewport->shownFields === $shown && $viewport->sort === $sort
            ? $viewport
            : $viewport->withViewerScope($sort, $shown);
    }

    /**
     * Returns the personal-data verdicts a viewer's columns are judged by.
     *
     * Collected lazily, once per context, on the first column a viewer is shown or refused - so a node
     * with the mode off never collects them. A verdict that cannot be collected (a malformed one in a
     * project without backup, where no start guard catches it) hides every column for good, with one
     * ERROR line in the journal. Test doubles override this with a registry of their own; nothing else
     * does.
     *
     * @return ?PiiRegistry Verdicts of this installation, or null when they could not be collected
     * @throws InvalidMountedCollectionException When a mounted collection has no valid class chain or table
     * @throws NamedDatabaseException When a mounted database name or configured binding cannot be resolved
     */
    protected function viewerPiiRegistry(): ?PiiRegistry
    {
        if ($this->viewerPiiRegistryAsked) {
            return $this->viewerPiiRegistry;
        }

        $this->viewerPiiRegistryAsked = true;
        try {
            $this->viewerPiiRegistry = PiiRegistry::collect();
        } catch (AnonymizationConfigException $e) {
            Logger::error(
                "Admin view mode: the personal-data verdicts could not be collected ({$e->getMessage()}), "
                . 'so every column is hidden from a viewer.',
            );
        }

        return $this->viewerPiiRegistry;
    }

    /**
     * Whether a column of a collection is shown to a viewer.
     *
     * The mounted collection resolves the field to its column and identifies the schema and table
     * whose verdict must declare the column not personal. Personal and unclassified columns, purged
     * tables, and fields without a mounted collection, column or resolved schema are hidden.
     *
     * @param string $collection Collection name as mounted on the database context
     * @param string $field Object field or column name
     * @return bool Whether the column's verdict says it holds nothing personal
     */
    private function viewerColumnShown(string $collection, string $field): bool
    {
        return $this->viewerColumnVerdicts[$collection][$field] ??= $this->judgeViewerColumn($collection, $field);
    }

    /**
     * Judges one column for {@see self::viewerColumnShown()}, which keeps the answer: neither the verdicts
     * nor the columns of a collection change while the process lives.
     *
     * @param string $collection Collection name as mounted on the database context
     * @param string $field Object field or column name
     * @return bool Whether the column's verdict says it holds nothing personal
     */
    private function judgeViewerColumn(string $collection, string $field): bool
    {
        $objects = Hilos::$db?->mountedObjectCollection($collection);
        $column = $objects?->columnForField($field);
        if ($objects === null || $column === null) {
            return false;
        }

        try {
            $schemaIndex = $objects->getDatabase()?->schemaIndex;
        } catch (DatabaseException) {
            return false;
        }
        if ($schemaIndex === null) {
            return false;
        }

        $notPersonal = $this->viewerPiiRegistry()?->notPersonalColumns($schemaIndex, $objects->getTableName());

        return in_array($column, $notPersonal ?? [], true);
    }

    /**
     * Adds or replaces one browser row in the tick-local signal accumulator.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Tick-local table accumulator
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param int|string $rowKey Logical row key
     * @param array{rowKey: int|string, sources: array<string, mixed>} $row Browser row payload
     */
    private function addBrowserRow(
        array &$signalTables,
        string $acceptKey,
        string $page,
        string $browserKey,
        int|string $rowKey,
        array $row,
    ): void {
        unset($signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::deleted][(string) $rowKey]);
        $signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::rows][(string) $rowKey] = $row;
    }

    /**
     * Adds one browser row delete to the tick-local signal accumulator.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Tick-local table accumulator
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     * @param int|string $rowKey Logical row key
     */
    private function addBrowserDelete(
        array &$signalTables,
        string $acceptKey,
        string $page,
        string $browserKey,
        int|string $rowKey,
    ): void {
        unset($signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::rows][(string) $rowKey]);
        $signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::deleted][(string) $rowKey] = $rowKey;
    }

    /**
     * Marks one page-bound table as fully cleared in the tick-local accumulator.
     *
     * Drops any rows/deletes already accumulated for the table this tick: a
     * truncate supersedes them. Rows created later in the same tick (for example
     * a follow-up marker event) are added after the clear and ride alongside it,
     * so the frontend truncates first and then applies them.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Tick-local table accumulator
     * @param string $acceptKey Target accept key
     * @param string $page Subscribed page key
     * @param string $browserKey Browser table key
     */
    private function addBrowserClear(
        array &$signalTables,
        string $acceptKey,
        string $page,
        string $browserKey,
    ): void {
        unset(
            $signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::rows],
            $signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::deleted],
        );
        $signalTables[$acceptKey][$page][$browserKey][BrowserPageSignalData::cleared] = true;
    }

    /**
     * Compacts the tick-local accumulator to per-table row/delete payloads.
     *
     * @param array<string, array<string, array<string, array<string, mixed>>>> $signalTables Tick-local table accumulator
     * @return array<string, array<string, array<string, array<string, mixed>>>> Tables grouped by accept key and page key
     */
    private function buildBrowserPayloads(array $signalTables): array
    {
        $payloads = [];
        foreach ($signalTables as $acceptKey => $pages) {
            foreach ($pages as $page => $tables) {
                foreach ($tables as $browserKey => $changes) {
                    $rows = $changes[BrowserPageSignalData::rows] ?? [];
                    $deleted = $changes[BrowserPageSignalData::deleted] ?? [];
                    $cleared = ($changes[BrowserPageSignalData::cleared] ?? false) === true;
                    $payload = [];
                    if ($cleared) {
                        $payload[BrowserPageSignalData::cleared] = true;
                    }
                    if ($rows !== []) {
                        $payload[BrowserPageSignalData::rows] = array_values($rows);
                    }
                    if ($deleted !== []) {
                        $payload[BrowserPageSignalData::deleted] = array_values($deleted);
                    }
                    if ($payload !== []) {
                        $payloads[$acceptKey][$page][$browserKey] = $payload;
                    }
                }
            }
        }

        return $payloads;
    }

    /**
     * Routes per-table rows into a kind-classified page payload.
     *
     * Each source's kind decides its section: a list source becomes an ordered
     * item collection, a data source collapses to a single page-data blob, and a
     * table source keeps the row-collection shape. The row field bag is renamed
     * from `sources` to `slots` on the wire.
     *
     * @param array<string, array<string, mixed>> $browserByKey Per-table rows and deletes keyed by table key
     * @param array<string, array<string, mixed>> $windows First window per viewport-table key, already in wire shape
     * @param array<string, array<string, mixed>> $refusedWindows Refusal of each viewport table whose first window could not be built
     * @return PagePayload Page payload split by section
     */
    private function pagePayloadFromBrowser(array $browserByKey, array $windows = [], array $refusedWindows = []): PagePayload
    {
        $lists = [];
        $tables = [];
        $data = [];
        foreach ($browserByKey as $browserKey => $table) {
            $rows = $table[BrowserPageSignalData::rows] ?? [];
            $rows = is_array($rows) ? $rows : [];
            $deleted = $table[BrowserPageSignalData::deleted] ?? [];
            $deleted = is_array($deleted) ? $deleted : [];
            $cleared = ($table[BrowserPageSignalData::cleared] ?? false) === true;

            switch ($this->browserKind($browserKey)) {
                case BrowserSourceKind::LIST:
                    $section = [];
                    if ($cleared) {
                        $section[PagePayload::cleared] = true;
                    }
                    if ($rows !== []) {
                        $section[PagePayload::items] = $this->listItemsToWire($rows);
                    }
                    if ($deleted !== []) {
                        $section[PagePayload::deleted] = array_values($deleted);
                    }
                    $lists[$browserKey] = $section;

                    break;

                case BrowserSourceKind::DATA:
                    $fragments = $rows === []
                        ? []
                        : array_values(array_filter(
                            $rows[array_key_first($rows)][BrowserPageSignalData::sources] ?? [],
                            static fn(mixed $fragment): bool => is_array($fragment) && !array_is_list($fragment),
                        ));
                    $data[$browserKey] = $fragments === [] ? [] : array_merge(...$fragments);

                    break;

                default:
                    $section = [];
                    if ($cleared) {
                        $section[PagePayload::cleared] = true;
                    }
                    if ($rows !== []) {
                        $section[PagePayload::rows] = array_values(array_map($this->browserRowToWire(...), $rows));
                    }
                    if ($deleted !== []) {
                        $section[PagePayload::deleted] = array_values($deleted);
                    }
                    $tables[$browserKey] = $section;
            }
        }

        return new PagePayload(
            data: $data,
            lists: $lists,
            tables: $tables,
            windows: $windows,
            refusedWindows: $refusedWindows,
        );
    }

    /**
     * Renames each browser list item's `sources` bag to `slots` under the item key.
     *
     * A table row of the same page answer is shaped by {@see self::browserRowToWire()} instead,
     * which is where the row's own optional fields live: a list item is addressed by its place
     * in an order and carries none of them.
     *
     * @param list<array{rowKey: int|string, sources: array<string, mixed>}> $rows Browser rows
     * @return list<array<string, mixed>> Items reshaped for the page_response list section
     */
    private function listItemsToWire(array $rows): array
    {
        return array_values(array_map(
            static fn(array $row): array => [
                PagePayload::itemKey => $row[BrowserPageSignalData::rowKey],
                PagePayload::slots => $row[BrowserPageSignalData::sources],
            ],
            $rows,
        ));
    }
}
