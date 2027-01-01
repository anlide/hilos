<?php

declare(strict_types=1);

namespace Hilos\Core\Page;

use Closure;
use Hilos\AdminViewMode\WireField;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Action\ActionFailureReason;
use Hilos\Core\Action\ActionHostInterface;
use Hilos\Core\Action\ActionReply;
use Hilos\Core\Action\LookOnlyActions;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\BrowserSourceOwner;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\Exception\ActionRateLimitedException;
use Hilos\Core\Page\Exception\InvalidPageRouteParamException;
use Hilos\Core\Page\Exception\MissingPageRouteParamException;
use Hilos\Core\Page\Exception\PageAccountFrozenException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageMovedException;
use Hilos\Core\Page\Exception\PageSubscriptionException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableBulkAcceptedReplyDTO;
use Hilos\Core\Table\DTO\TableBulkActionDTO;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\Table\Exception\TableBulkActionNotOfferedException;
use Hilos\Core\Table\Exception\TableBulkRunBusyException;
use Hilos\Core\Topology\TopologyValidator;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\PageTranslations;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Translation\TranslationReader;
use LogicException;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/**
 * Base class for page handlers.
 *
 * Concrete pages own subscription, action, and routed signal hooks. Shared
 * framework state is resolved through the active Hilos facade.
 */
abstract class AbstractPage implements ActionHostInterface
{
    /** Page name or identifier, overridden by concrete pages. */
    public const string PAGE = '';

    /** Agent type that owns subscription signals for this page. */
    public const string SUBSCRIPTION_AGENT_TYPE = '';

    /**
     * Per-instance route: which entity instance's agent serves this page (HIL-627).
     *
     * Empty - the default - means the page is not per-instance and is routed by
     * SUBSCRIPTION_AGENT_TYPE alone, exactly as before. A page that fills it declares
     * where the instance index comes from and who takes the subscription when no index
     * can be determined; the keys and their accepted values are
     * {@see PageAgentIndexKey}.
     *
     * The master resolves the address once, on subscribe, and remembers it on the
     * subscription record: an unsubscribe carries no params at all, so an address
     * recomputed per signal would have nothing to recompute from.
     */
    public const array SUBSCRIPTION_AGENT_INDEX = [];

    /** WebSocket actions owned by this page, keyed by action name with payload DTO class values. */
    public const array ACTIONS = [];

    /**
     * Action names on this page that require an authenticated session.
     *
     * The action dispatcher denies a listed action invoked from an anonymous
     * session with an ActionUnauthorizedException (401) before onAction runs, for
     * the anonymous-read + authenticated-write model. A project that gates a write
     * action declares it here; the connection→user resolution stays project-owned
     * ({@see BrowserContext::resolveActionUserId}).
     */
    public const array AUTH_ACTIONS = [];

    /**
     * @var list<string> Names of this page's actions a frozen person may still run (HIL-945). A freeze
     *     closes every action not open through {@see LookOnlyActions}, except the exits outside a
     *     takeover: an action is one when its owner lists it here. A page open while frozen
     *     ({@see self::OPEN_WHILE_FROZEN}) needs no list - all its actions are exits with it.
     */
    public const array FROZEN_EXIT_ACTIONS = [];

    /**
     * @var list<string> Names of this page's actions that only read: they write nothing - no database,
     *     no RT, no file - and send nothing to anyone. They are open in all three look-only states
     *     ({@see LookOnlyActions}), on a page of any access level. When in doubt, the action writes.
     *     The start refuses a name the page does not own through ACTIONS ({@see TopologyValidator}). See
     *     docs/agents/architecture/admin-view-mode.md, "Reading Actions".
     */
    public const array READING_ACTIONS = [];

    /**
     * Access level every subscription and action on this page must clear.
     *
     * Enforced by {@see PageAccessGate} before onSubscribe, on every browser
     * fan-out, and before onAction. The project-page default stays PUBLIC, so
     * no existing project page changes behavior; the framework admin surface
     * inverts the default — {@see AbstractHilosPage} overrides this to ADMIN,
     * closing every hilos page unless it explicitly declares otherwise.
     */
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::PUBLIC;

    /**
     * Whether a frozen person may still open this page and run its actions (HIL-945).
     *
     * A freeze takes away using the product and nothing else. {@see PageAccessGate} refuses a
     * frozen person every page for signed-in people or administrators with
     * {@see PageAccountFrozenException}, except the exits: the pages that declare themselves open
     * here - the person's data, their agreements and the history of those agreements. A PUBLIC page
     * is open to a frozen person anyway, the same as to a guest.
     */
    public const bool OPEN_WHILE_FROZEN = false;

    /**
     * Whether this page supplies its own dates (a content page).
     *
     * Each complete answer carries the copyright object when dates and a holder are available.
     * Otherwise it carries null to clear an earlier mark in the same scope. A page that does
     * not declare it carries no copyright key and must not supply dates.
     */
    public const bool SUPPLIES_DATES = false;

    /**
     * Action names on this page that the anti-abuse layer rate-limits (HIL-420).
     *
     * The action dispatcher counts attempts per (scope, identity, action) on a
     * listed action and, once the caller trips the window ladder or sits under a
     * durable block, denies it with an {@see ActionRateLimitedException} before
     * onAction runs — the framework never sleeps a single-threaded worker. A page
     * declares its expensive auth/detection actions here; the throttle is
     * framework-owned and activatable, so an empty list opts the page out.
     *
     * The list obliges the agent, not the page: a listed action is parked in the
     * worker of the {@see self::SUBSCRIPTION_AGENT_TYPE} agent, and the verdict is
     * addressed back there by signal name. That agent must therefore declare
     * its own THROTTLE_VERDICT_SIGNAL in AGENT_SIGNALS with
     * {@see ThrottleVerdictSignalData} - and, when it is registered indexed, with
     * AgentSignalConfigKey::INDEX_FIELD => 'agentIndex', which names the parking
     * instance. A start whose page lists actions its agent cannot be answered
     * about is refused by {@see TopologyValidator}.
     */
    public const array THROTTLED_ACTIONS = [];

    /**
     * Non-action signal routes owned by this page, keyed by signal type.
     *
     * Type-wide routes use an empty list (`SignalTypeConstants::FRAME_BINARY => []`).
     * Named routes use either a list of signal name strings or
     * `signalName => SignalDataInterface` class map entries.
     */
    public const array SIGNALS = [];

    /** Browser data config declared by data-bearing pages. */
    public const array BROWSER = [];

    /**
     * @var list<string> DB collection keys this page reads BEYOND the ones its tables are built
     *     from. The browser config above already names what the page shows, and it is read off
     *     the topology; this list is for what its ACTIONS read - a lookup behind a submit, a
     *     neighbouring row a verdict is decided against - which no table names and which would
     *     otherwise be refused at the moment the user pressed the button (HIL-750).
     *
     *     The two lists add up. A collection already named by a table does not need repeating
     *     here, and repeating it is harmless: interest is held per collection, not per mention.
     *
     *     A subclass declaring this REPLACES what its parent declared, so one extending a page
     *     that has a list of its own carries it: `[...parent::READS_DB, …]`. Nothing complains
     *     if it does not; the parent's reads are refused where they happen.
     *
     *     What this list CANNOT cover is a page nobody subscribes to. It is taken up when a
     *     connection subscribes to the page and let go when it unsubscribes, so a page that hosts
     *     actions without a subscription of its own - a bell, a banner, anything addressed while
     *     the person is looking at something else - is never the subject of a take-up, and a list
     *     here would sit unread. Those reads belong to
     *     {@see DbContext::processWideReadCollections()}, which a project overrides for its own
     *     such pages (HIL-750). The framework itself no longer has one to point at: the
     *     notification center was the example, and HIL-860 turned it into a group.
     */
    public const array READS_DB = [];

    /**
     * @var list<string> RT collection keys this page reads BEYOND the ones its tables are built
     *     from. The browser config above already names what the page draws its rows out of, and
     *     it is read off the topology; this list is for a collection the page depends on without
     *     showing a single row of it.
     *
     *     What asks first is not an action but the frozen-replica mark: it is addressed to a page
     *     by the RT collections that page is interested in
     *     ({@see WorkerManager::notifyStalenessToPages()}), so a page drawing its picture out of
     *     something a collection stands behind - a mirror, a cache, a file index - is told the
     *     source went quiet only if it names that collection here. That is the difference from
     *     READS_DB above, whose first reader is a page's own actions: a read behind a submit that
     *     no table names would otherwise be refused at the moment the user pressed the button.
     *
     *     The two lists add up. A collection already named by a table does not need repeating
     *     here, and repeating it is harmless: interest is held per collection, not per mention.
     *
     *     A subclass declaring this REPLACES what its parent declared, so one extending a page
     *     that has a list of its own carries it: `[...parent::READS_RT, …]`. Nothing complains
     *     if it does not.
     *
     *     What this list CANNOT cover is a page nobody subscribes to, for the same reason
     *     READS_DB cannot: it is taken up when a connection subscribes to the page and let go
     *     when it unsubscribes, so on a page that only hosts actions it would sit unread. The
     *     PAGE-REACH guard reports that shape.
     */
    public const array READS_RT = [];

    /**
     * @var list<class-string> Framework browser lists this page reads. A project
     *     registering the page must register each class in BROWSER_LISTS under its
     *     LIST key and bind it to the page in PAGE_LISTS. validateTopology checks
     *     both declarations. A subclass replaces this list; extend a parent's
     *     requirements with `[...parent::REQUIRED_LISTS, ...]` when needed.
     */
    public const array REQUIRED_LISTS = [];

    /**
     * Whether the browser navigates to this page, or it only hosts actions.
     *
     * PageReach::ROUTE says a person can be on this page, so a subscription takes up
     * what it reads; PageReach::ACTION_HOST says nobody navigates here and its actions
     * arrive while the person is looking at something else, which is exactly when
     * READS_DB and READS_RT above are never taken up. UNDECLARED is the value of this root alone —
     * an answer here would declare every page in the repository at once.
     *
     * Nothing reads this at runtime: it is a declaration the PAGE-REACH guard judges,
     * not a switch. Like {@see PageAccessLevel} it is inherited, so a base answers for
     * its whole branch and a thin subclass writes nothing.
     */
    public const PageReach REACH = PageReach::UNDECLARED;

    /** Agent instance that owns this page handler. */
    protected PageAgentInterface $agent;

    /**
     * The node that answers this page's actions, built on first use.
     *
     * Lazily, because a page is constructed for every routed frame and most of them are
     * not actions at all - and because the node takes the page itself, which does not
     * exist yet while the page's own constructor runs.
     */
    private ?ActionReply $actionReply = null;

    /**
     * The router that serves this page, handed over the first time it resolves this page.
     *
     * A page reaches back into it for one thing only: a mass operation lives in the router's
     * pool, so starting one and declaring the verdict on a row are calls into that pool, and
     * the second of them happens long after the action that started the run has returned.
     */
    private ?PageSignalRouter $signalRouter = null;

    /**
     * Creates a page bound to its owning agent.
     *
     * @param PageAgentInterface $agent Agent instance
     */
    public function __construct(PageAgentInterface $agent)
    {
        $this->agent = $agent;
    }

    /**
     * Answers instance applicability without constructing a page or checking subscription access.
     * Overrides read only the owner's route params, not params specific to a neighboring tab.
     *
     * @param PageRouteParams $ownerParams Current subscription params containing the owner's coordinates
     * @return bool Whether this page belongs in this owner's tab row
     * @throws HilosException When an override cannot read the owner metadata
     */
    public static function isTabApplicable(PageRouteParams $ownerParams): bool
    {
        return true;
    }

    /**
     * Returns the static page identifier.
     *
     * @return string Page identifier from the PAGE constant
     */
    public function getPageName(): string
    {
        return static::PAGE;
    }

    /**
     * Returns the page agent instance.
     *
     * @return PageAgentInterface Agent instance
     */
    public function getAgent(): PageAgentInterface
    {
        return $this->agent;
    }

    /**
     * @return string Page name, under which the action dispatcher logs this host
     */
    public function actionHostName(): string
    {
        return static::PAGE;
    }

    /**
     * @return list<string> Action names of this page the anti-abuse layer judges before they run
     */
    public function throttledActions(): array
    {
        return static::THROTTLED_ACTIONS;
    }

    /**
     * @return list<string> Action names of this page that require an authenticated session
     */
    public function authActions(): array
    {
        return static::AUTH_ACTIONS;
    }

    /**
     * @return list<string> Action names of this page a frozen person may still run
     */
    public function frozenExitActions(): array
    {
        return static::FROZEN_EXIT_ACTIONS;
    }

    /**
     * @return list<string> Action names of this page that only read: open in every look-only state
     */
    public function readingActions(): array
    {
        return static::READING_ACTIONS;
    }

    /**
     * Returns the signal source of the agent this page belongs to.
     *
     * A page has no signal source of its own: everything it sends leaves the worker under
     * its agent's identity, which is what routes the frame back to the connection.
     *
     * @return SignalSourceInterface Signal source of the owning agent
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return $this->agent->getAgentSignalSource();
    }

    /**
     * Logs an info message under this page's owning agent id.
     *
     * @param string $message Message to log
     */
    protected function logAgentInfo(string $message): void
    {
        Logger::logAgentInfo($this->agent->getId(), $message);
    }

    /**
     * Logs an error message under this page's owning agent id.
     *
     * @param string $message Error message to log
     */
    protected function logAgentError(string $message): void
    {
        Logger::logAgentError($this->agent->getId(), $message);
    }

    /**
     * Logs an info message when a static page workflow only has an agent id.
     *
     * @param string $agentId Agent id to use as the log source
     * @param string $message Message to log
     */
    protected static function logAgentInfoForId(string $agentId, string $message): void
    {
        Logger::logAgentInfo($agentId, $message);
    }

    /**
     * Handles page subscription.
     *
     * Final: the frame below is the contract, and an override that forgot to
     * call the parent used to drop it silently. A concrete page extends the
     * subscription through onSubscribeBeforeResponse() and
     * onSubscribeAfterResponse() instead, and picks between them by the frame:
     * whatever must hold before the client is released - a route-param check
     * that refuses the subscription, a snapshot of the page's own that has to
     * be on the wire first - goes before it, and whatever may only run once the
     * subscription is answered goes after it. For tracked subscriptions the framework holds
     * preliminary frames with the response, facet counts and after-response output until the
     * router queues completion of the entire handler.
     *
     * Route params are available through the typed accessors on
     * PageRouteParams; family-level abstract pages typically convert
     * them into an AbstractPageSubscribeParamsDTO subclass before
     * dispatching to a page-specific hook.
     *
     * The page_response frame closes every ACCEPTED subscription, carrying an
     * empty payload when the page contributes none. It is the answer the client
     * waits on before it shows the page, so a page that has nothing to say must
     * still say that — otherwise the client has no event to wait for and can
     * only show the page optimistically, ahead of a denial that may still be in
     * flight. The frame is ONE and carries everything the page renders (HIL-1236):
     * the page's own part, its identity below, and the browser part - the lists,
     * tables, data and first windows of its browser sources, built by
     * {@see BrowserContext::buildSubscribeSnapshot()} without being sent. The client
     * releases the page on the first page_response it receives, so a second frame
     * was a page drawn half and finished a moment later. The page's own part is
     * built first, so a refusal there leaves no window registered behind it, and
     * it is laid over the browser part only once it is hidden from a viewer of the
     * admin view mode: the browser part comes hidden already, column by column,
     * and hiding it again as a page section would take a viewer's tables away
     * whole. The counts beside the filters of the windows follow the frame, as a
     * frame of their own. A subscription that throws sends no answer at all — the
     * PageSubscriptionException becomes a subscription_page_error, which the client
     * waits on the same way, and its PageMovedException child becomes a page_moved
     * frame with the new address.
     *
     * The frame also carries the page's own identity - its heading, its lead and its breadcrumb -
     * whenever the page catalog holds an entry for it, so one subscription answers with
     * everything the page needs to draw itself. It is laid UNDER what the page built: a page that
     * wrote an identity key of its own keeps it, which is how a detail page will one day put the
     * name of its entity where the catalog holds a static caption.
     * A page that declares SUPPLIES_DATES always answers for its copyright. It carries the object
     * when it has dates and a configured holder, or null to clear an earlier mark in the same scope.
     * This full answer pays any page debt once its frame leaves the worker, including when an update
     * calls this method; a frame that does not leave leaves the debt standing.
     *
     * The row the page is about, when it has one, is resolved before that work and bound only
     * once this one frame leaves the worker, together with the answer's windows and the page's own
     * bookkeeping ({@see PageResourceAnswer::$onQueued}); the facet counts and the after-response
     * hook still run right after the frame is queued. Null is a page that names no row. A refusal
     * before the frame is queued, and a frame that does not leave, bind nothing. A row that
     * declares the route param its address is read from ({@see PageResource::addressedBy()}) must
     * find that param in the subscription: the live move could not name the new address without it.
     *
     * @param string $acceptKey WebSocket accept key
     * @param PageRouteParams $params Route params from page subscription
     * @throws PageInternalErrorException When the row's address param is absent or empty, or the page supplies undeclared dates
     * @throws PageSubscriptionException When the resource hook, the before-response hook or the browser snapshot refuses
     * @throws InvalidArgumentException When the page-response or the facet-counts signal cannot be named
     * @throws HilosException Whatever else the resource hook, the before-response hook, the payload build or the browser part raises
     */
    final public function onSubscribe(string $acceptKey, PageRouteParams $params): void
    {
        $router = Hilos::$sr;
        if ($router === null) {
            $this->answerPageSubscription($acceptKey, $params);
            return;
        }

        $router->withPageAnswerContext($acceptKey, fn () => $this->answerPageSubscription($acceptKey, $params));
    }

    /**
     * @param string $acceptKey Connection this whole answers
     * @param PageRouteParams $params Route params from page subscription
     * @throws PageInternalErrorException When the row's address param is absent or the page supplies undeclared dates
     * @throws PageSubscriptionException When assembling the answer refuses the subscription
     * @throws InvalidArgumentException When the page-response or facet-counts signal cannot be named
     * @throws HilosException When the page or browser cannot assemble the answer
     */
    private function answerPageSubscription(string $acceptKey, PageRouteParams $params): void
    {
        $router = Hilos::$sr;
        $decision = TabTranslationDecision::capture($acceptKey);
        $answer = $this->prepareResourceAnswer($acceptKey, $params);
        $pageResource = $answer?->resource ?? $this->resolvePageResource($acceptKey, $params);
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return;
        }
        $addressParam = $pageResource?->addressParam;
        if ($addressParam !== null && !$params->has($addressParam)) {
            throw new PageInternalErrorException(
                "Page resource address param {$addressParam} is not a route param of page " . static::PAGE,
            );
        }
        $this->onSubscribeBeforeResponse($acceptKey, $params);
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return;
        }
        $own = $this->withPageIdentity($answer?->payload ?? $this->buildPagePayload($acceptKey, $params), $acceptKey, $params);
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return;
        }
        $snapshot = Hilos::$browser?->buildSubscribeSnapshot(
            static::PAGE,
            $acceptKey,
            $params,
            $this->agent instanceof BrowserSourceOwner ? $this->agent : null,
        ) ?? new PagePayload();
        if ($router?->isPageAnswerCurrent($acceptKey) === false || $decision?->isCurrent($acceptKey) === false) {
            return;
        }
        $response = new PageResponseSignalData(static::PAGE, $own->over($snapshot), $own->pageSubscriptionProof, $decision?->revision);
        if ($router === null) {
            $this->sendToUser(SignalTypeConstants::PAGE_RESPONSE, $acceptKey, $response);
        } else {
            $router->queueFullPageResponse($this->agent->getAgentSignalSource(), $acceptKey, $response);
        }
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return;
        }
        $subscription = $router?->pageSubscription($acceptKey);
        $answered = $subscription?->page === static::PAGE ? $subscription : null;
        $onQueued = $answer?->onQueued;
        $page = static::PAGE;
        $leave = static function () use ($router, $acceptKey, $answered, $pageResource, $onQueued, $page): void {
            if ($answered !== null) {
                $answered->awaitingFirstAnswer = false;
            }
            $router?->bindPageResource($acceptKey, $pageResource);
            if ($onQueued === null) {
                return;
            }
            try {
                $onQueued();
            } catch (Throwable $e) {
                // The frame is leaving already; the project's bookkeeping cannot call it back.
                Logger::error("Page bookkeeping failed as its answer left: page={$page}, acceptKey={$acceptKey}, error={$e->getMessage()}");
            }
        };
        if ($router === null) {
            $leave();
        } else {
            $router->stagePageAnswerEffect($acceptKey, $leave);
        }
        if ($router?->isPageAnswerCurrent($acceptKey) === false) {
            return;
        }
        Hilos::$browser?->sendSnapshotFacetCounts(static::PAGE, $acceptKey, $snapshot);
        if ($router?->isPageAnswerCurrent($acceptKey) !== false) {
            $this->onSubscribeAfterResponse($acceptKey, $params);
        }
    }

    /**
     * Prepares a resource and its payload together when both need the same reading.
     *
     * Returning an answer supplies both values in place of the separate resource and
     * payload hooks. The default leaves those hooks in their usual order around the
     * before-response hook. The answer and its callback live only in this call.
     *
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param PageRouteParams $params Route params from page subscription
     * @return ?PageResourceAnswer Prepared values, or null to use the separate hooks
     * @throws PageSubscriptionException When preparing the answer refuses the subscription
     * @throws HilosException Whatever else preparing the answer raises
     */
    protected function prepareResourceAnswer(string $acceptKey, PageRouteParams $params): ?PageResourceAnswer
    {
        return null;
    }

    /**
     * Builds the page scope payload sent to a subscribing client.
     *
     * Default returns null: the page contributes no entities or page-data and
     * its answer carries the browser part alone. Override in concrete pages to send
     * an entity/data payload, returning null when there is nothing to send.
     * An override that reads domain state should raise a
     * PageSubscriptionException on failure so the framework reports a
     * subscription error to the client.
     *
     * The accept key comes first because the page_response frame this payload
     * rides is addressed personally: onSubscribe() sends it to the one
     * connection that asked, so what the payload says is allowed to differ
     * between two subscribers of the same page. A page that answers everyone
     * the same way ignores the argument; a page whose content depends on WHO
     * subscribed resolves that subscriber through it - the connection behind an
     * accept key, and the session behind that connection.
     *
     * @param string $acceptKey WebSocket accept key of the subscribing connection
     * @param PageRouteParams $params Route params from page subscription
     * @return ?PagePayload Page scope payload, or null when the page carries none
     * @throws PageSubscriptionException When the override refuses the subscription on its own terms
     * @throws HilosException Whatever else the override's read of domain state raises
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        return null;
    }

    /**
     * Declares where each key of this page's own `data` section comes from, for a viewer of the admin view mode.
     *
     * The keys are those {@see buildPagePayload()} writes into `data`; each value says what the key is, the
     * way a table declares its row ({@see TableDefinition::wireFields()}): {@see WireField::column()} for a
     * value copied out of a column, whose own verdict decides, {@see WireField::notPersonal()} for a
     * computed value or one from RT, {@see WireField::each()} for a nested object or list. A key it does not
     * name reaches a viewer as the hidden mark. The other sections a page may build - entities, lists,
     * tables - are hidden from a viewer whole. The shell the framework lays over the page - its label, lead,
     * breadcrumb and children from the page catalog, copyright data from the page dates and project
     * settings, and page translations from the translation catalog - is not personal and needs no declaration
     * here (HIL-1250).
     *
     * @return array<string, WireField> Data key to where it comes from; empty by default, which hides the whole section
     */
    protected function dataFields(): array
    {
        return [];
    }

    /**
     * Names the one DB row this open page is about, or null when the page names none.
     *
     * Called before the payload and the before-response work, so a refusal there never
     * binds a row the answer did not ship. The default names nothing.
     *
     * A page whose address is read from a column of the row declares it with
     * {@see PageResource::addressedBy()}; when an update changes that column while the page is
     * open, the browser fan-out moves the window to the new address. An address that is no
     * longer the row's - a previous one the page still recognises - is answered here, or in a
     * later check of the address, by throwing {@see PageMovedException} with the new one.
     *
     * @param string $acceptKey WebSocket accept key
     * @param PageRouteParams $params Route params from page subscription
     * @return ?PageResource The row this page is about, or null when it names none
     * @throws PageSubscriptionException When the override refuses the subscription on its own terms
     * @throws HilosException Whatever else the override's own work raises
     */
    protected function resolvePageResource(string $acceptKey, PageRouteParams $params): ?PageResource
    {
        return null;
    }

    /**
     * Runs page-specific work before the page_response frame goes out.
     *
     * Default intentionally does nothing. Override to refuse the subscription on
     * the page's own terms before any answer is sent, or to put a snapshot of the
     * page's own ahead of the frame that releases the page.
     *
     * @param string $acceptKey WebSocket accept key
     * @param PageRouteParams $params Route params from page subscription
     * @throws PageSubscriptionException When the override refuses the subscription on its own terms
     * @throws HilosException Whatever else the override's own work raises
     */
    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
    }

    /**
     * Runs page-specific work after the page_response frame has gone out.
     *
     * Default intentionally does nothing. Override for a side effect a refused
     * subscription must not leave behind. An audience the page keeps in step - the
     * connection on a live push list, for one - is recorded through
     * {@see self::recordAudience()}, so it lands only once the answer leaves the
     * worker. An exception raised here travels up as it is, even though the client
     * has already been answered.
     *
     * @param string $acceptKey WebSocket accept key
     * @param PageRouteParams $params Route params from page subscription
     * @throws HilosException Whatever the override's own work raises
     */
    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
    }

    /**
     * Records the connection in an audience this page keeps in step, once its answer leaves the worker.
     *
     * Inside the attempt answering this connection the record waits for the answer's main frame
     * to leave the worker and runs behind the page's own consequences; a frame that does not leave -
     * a canceled answer, a connection that left the page or closed in between - throws the record
     * away, so a tab that never got the page is never held as its viewer. Outside such an attempt -
     * no router, an answer to another connection, a hook called directly - it runs at once.
     *
     * Whatever the record compares or keeps is read in the hook, with its own exceptions; the record
     * only assigns the values already read to this worker's memory and never throws: on the frame's
     * exit a failing consequence stops the ones staged after it.
     *
     * @param string $acceptKey Connection the answer is addressed to
     * @param Closure(): void $record Assignment to the audience held in this worker's memory
     */
    final protected function recordAudience(string $acceptKey, Closure $record): void
    {
        $router = Hilos::$sr;
        if ($router === null) {
            $record();
        } else {
            $router->stagePageAnswerEffect($acceptKey, $record);
        }
    }

    /**
     * Handles page subscription update.
     *
     * Called when a client updates params of an existing page subscription.
     * Default is a no-op; override in child classes when partial-state refresh
     * is needed. Route params arrive as the merged snapshot the subscription
     * would carry — the params it already held with the update payload applied
     * over them — and the access level, the freeze and the page's browser guards
     * have already passed on exactly that set.
     *
     * @param string $acceptKey WebSocket accept key
     * @param PageRouteParams $params Merged route params for the subscription
     * @throws HilosException Whatever the concrete page's refresh raises
     */
    public function onUpdateSubscription(string $acceptKey, PageRouteParams $params): void
    {
    }

    /**
     * Lets a page with route-scoped windows discard a request for an address it has left.
     * The router checks this before storing a viewport. Addressed deliveries check it again against
     * the active subscription as well as running the page's access guards.
     *
     * @param string $acceptKey Connection requesting the window
     * @param TableViewportSubscription $viewport Requested viewport
     * @return bool Whether the viewport belongs to the current page address
     * @throws InvalidPageRouteParamException When the current address is malformed
     * @throws MissingPageRouteParamException When the current address is missing a required param
     */
    public static function acceptsTableViewport(string $acceptKey, TableViewportSubscription $viewport): bool
    {
        return true;
    }

    /**
     * Stops serving one connection.
     *
     * The connection left the page, closed its socket, or the server answered it with something
     * other than the page. Everything the page opened for that connection
     * outside the page answer (its subscriber set, a viewer count, a channel at another agent) is
     * released here. A call for a connection the page was not serving must be a no-op.
     *
     * @param string $acceptKey WebSocket accept key
     * @throws HilosException Whatever the concrete page's cleanup raises
     */
    public function onUnsubscribe(string $acceptKey): void
    {
    }

    /**
     * Releases live bookkeeping when a temporary delivery failure leaves this subscription owed whole.
     *
     * Pages that keep recovery descriptors can release only their live work here. The full
     * unsubscribe still runs when the subscription leaves or receives a domain refusal.
     *
     * @param string $acceptKey WebSocket accept key
     * @throws HilosException Whatever the concrete page's cleanup raises
     */
    public function onDeliveryFailure(string $acceptKey): void
    {
        $this->onUnsubscribe($acceptKey);
    }

    /**
     * Handles a page action signal.
     *
     * Called when a client sends an action signal on this page.
     * Override in child classes when action handling is needed.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $action Action name
     * @param ActionPayloadDTO $dto Action payload DTO
     * @return ?ActionReplyDTO Domain reply for a tracked action, or null when the action answers with nothing
     * @throws AgentUnknownActionException When the page does not support the action
     * @throws HilosException Whatever the concrete page's action handler raises
     * @throws LogicException When a project runtime item factory rejects a row
     * @throws RandomException When a concrete page's handler cannot draw from the CSPRNG
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        throw new AgentUnknownActionException("Unknown action: {$action}");
    }

    /**
     * Runs this page's handler for one action the dispatcher routed here.
     *
     * The action-host spelling of {@see self::onAction()}: the dispatcher serves pages and
     * agents through one contract, and each names its own handler.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $action Action name
     * @param ActionPayloadDTO $dto Action payload DTO
     * @return ?ActionReplyDTO Domain reply for a tracked action, or null when the action answers with nothing
     * @throws AgentUnknownActionException When the page does not support the action
     * @throws HilosException Whatever the concrete page's action handler raises
     * @throws LogicException When a project runtime item factory rejects a row
     * @throws RandomException When a concrete page's handler cannot draw from the CSPRNG
     */
    public function runAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        return $this->onAction($acceptKey, $action, $dto);
    }

    /**
     * Sets the backend-authored success sentence for the action currently being
     * handled.
     *
     * Call from onAction() to have the framework success reply carry outcome text
     * the frontend surfaces as a success toast; the domain sentence lives on the
     * backend because Hilos i18n does. The message is consumed by the tracked
     * success reply that immediately follows onAction() and does not carry over to
     * a later action. Leave unset where the screen answers for itself: with no
     * sentence the frontend shows no success toast at all.
     *
     * @param string $message Backend-authored, already-localized success sentence
     */
    protected function setActionSuccessMessage(string $message): void
    {
        $this->actionReply()->setSuccessMessage($message);
    }

    /**
     * Resets the per-action slots at the start of an action dispatch.
     *
     * Called by PageSignalRouter before onAction() runs. The success message slot
     * is otherwise cleared only in sendActionSuccess()/sendActionFail(), neither of
     * which fires on the untracked path — so a message set by an untracked action
     * would survive and surface on the next action's ack. Clearing it up front
     * scopes the message to the action that set it.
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
     * dispatcher must NOT ack, because an ack is on its way from another process and a second
     * one would tell the browser the command finished before it did. The mirror of what an
     * agent has had since HIL-622, needed on a page since HIL-771 gave the admin submits their
     * two-step shape - the page checks who is asking and forwards the write to the agent that
     * owns the table, so the page is no longer the last step of its own action.
     */
    protected function deferActionReply(): void
    {
        $this->actionReply()->defer();
    }

    /**
     * Whether the handler that just ran handed the answer to another process.
     *
     * @return bool True when this page owes no ack for the running action
     */
    public function actionReplyDeferred(): bool
    {
        return $this->actionReply()->isDeferred();
    }

    /**
     * Sends the default page action error signal.
     *
     * Optional hook called by PageSignalRouter when the action fails: its handler
     * threw, or a guard refused it before the handler ran. The hook reports the
     * failure and never records state. Override only when the page has a more
     * specific user-facing error contract.
     *
     * @param string $acceptKey WebSocket accept key
     * @param string $action Action name
     * @param ActionPayloadDTO $dto Action payload DTO
     * @param Throwable $e Action failure exposed to the client
     * @throws InvalidArgumentException When the action-error signal cannot be named
     */
    public function onActionException(string $acceptKey, string $action, ActionPayloadDTO $dto, Throwable $e): void
    {
        $this->actionReply()->sendException($acceptKey, $action, $e);
    }

    /**
     * Sends the framework action-success reply for a tracked action.
     *
     * Called by PageSignalRouter after onAction() returns without throwing, only
     * when the action carried a client-minted requestId. It releases the action's
     * loading state and resolves its request on the client, correlated by the
     * echoed requestId, and consumes any success sentence the handler set via
     * {@see AbstractPage::setActionSuccessMessage()} so the frontend can toast it.
     * The optional $reply the handler returned rides the same ack as domain data.
     *
     * @param string $acceptKey WebSocket accept key of the initiating client
     * @param string $action Action name that committed
     * @param string $requestId Client-minted request id to echo back for correlation
     * @param ?ActionReplyDTO $reply Domain reply the handler returned, or null when the action answered with nothing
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
     * Sends the framework action-failure reply for a tracked action.
     *
     * Called by PageSignalRouter when onAction() throws, only when the action
     * carried a client-minted requestId; it supersedes onActionException() on
     * the tracked path so the failure correlates by the echoed requestId.
     *
     * @param string $acceptKey WebSocket accept key of the initiating client
     * @param string $action Action name that failed
     * @param string $requestId Client-minted request id to echo back for correlation
     * @param string $reason Human-readable error message exposed to the client
     * @param ?string $errorCode Machine-readable error code (e.g. 'unauthorized'), or null when unclassified
     * @param ?int $retryAfter Seconds the caller should wait before retrying (rate_limited failures), or null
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
     * The tracked path the dispatcher takes when onAction() throws: unlike
     * {@see AbstractPage::sendActionFail()}, whose reason a handler wrote itself, everything
     * here is read off the exception behind the one gate on what a client may see.
     *
     * @param string $acceptKey WebSocket accept key of the initiating client
     * @param string $action Action name that failed
     * @param string $requestId Client-minted request id to echo back for correlation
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
     * Returns the text of a failure for a frame the page builds itself.
     *
     * A page that answers a failure with a frame of its own - not through the dispatcher's
     * action_error - puts this into the frame, never getMessage(): the exception's own text goes
     * only to a connection that proves an admin on this page now ({@see PageAccessGate::provesAdmin()}),
     * everyone else gets what {@see ActionFailureReason::forClient()} lets through.
     *
     * @param string $acceptKey Connection the frame goes to
     * @param Throwable $e Failure the frame reports
     * @return string Text of the failure this connection may read
     */
    protected function failureText(string $acceptKey, Throwable $e): string
    {
        return PageAccessGate::provesAdmin(static::class, $acceptKey) ? $e->getMessage() : ActionFailureReason::forClient($e);
    }

    /**
     * Handles a routed binary frame signal.
     *
     * Default intentionally ignores the signal. Override when the page owns
     * binary frame handling for its agent.
     *
     * @param WebSocketFrameBinarySignalDTO $data Binary frame payload
     * @param string $source Signal source
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete page's binary-frame handler raises
     */
    public function onSignalFrameBinary(WebSocketFrameBinarySignalDTO $data, string $source, string $name): void
    {
    }

    /**
     * Handles a routed agent-to-agent signal.
     *
     * Default intentionally ignores the signal. Override when the page owns a
     * specific agent signal workflow while the agent remains the process boundary.
     *
     * Alone among the onSignal*() handles, the third argument here names the SENDER and not
     * the kind of source it is: two agents of one type are told apart by it, so it can be
     * kept as a key of per-sender state. The nine neighbours still receive the kind.
     *
     * @param AgentSignalData $data Wrapped signal payload
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it
     * @param string $name Signal name
     * @throws HilosException Whatever the concrete page's agent-signal workflow raises
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
    }

    /**
     * Handles a routed cron signal.
     *
     * Default intentionally ignores the signal. Override when a page owns the
     * scheduled workflow.
     *
     * @param SignalDataInterface $data Cron payload
     * @param string $source Signal source
     * @param string $name Cron job name
     * @throws HilosException Whatever the concrete page's scheduled workflow raises
     */
    public function onSignalCron(SignalDataInterface $data, string $source, string $name): void
    {
    }

    /**
     * Queues a signal to a specific WebSocket connection by accept key.
     *
     * Uses the owning agent signal source for routing context without depending
     * on the agent's concrete class.
     *
     * @param string $signalName Signal name
     * @param string $acceptKey Target connection acceptKey
     * @param SignalDataInterface $data Signal payload
     * @throws InvalidArgumentException When the signal name is empty
     */
    protected function sendToUser(string $signalName, string $acceptKey, SignalDataInterface $data): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_USER),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, targetAcceptKey: $acceptKey),
        );
    }

    /**
     * Queues a signal to the agent the application router sends this signal name to.
     *
     * The twin of {@see sendToUser()} for the case where a page is NOT the last step of its own
     * action: it checks what only it can check, hands the work to the agent that owns the thing,
     * and defers its ack ({@see deferActionReply()}). The owner may be on another node, which is
     * how the log viewer answers about a file this machine does not have (HIL-757).
     *
     * It lives on the page rather than being reached for on the agent because
     * {@see PageAgentInterface} is deliberately a small subset of the agent - a page that could
     * call anything on its agent is a page that could restart it.
     *
     * @param string $signalName Signal name the router picks the target agent by
     * @param SignalDataInterface $data Signal payload
     * @return int Worker-local send number carried by the delivery outcome
     * @throws InvalidArgumentException When the signal name is empty
     */
    protected function sendToAgent(string $signalName, SignalDataInterface $data): int
    {
        return Hilos::$sr->queueAgentSignal($this->agent, $signalName, $data);
    }

    /**
     * Hands this page the router of the agent that serves it.
     *
     * Called by {@see PageSignalRouter} every time it resolves a page, before anything is
     * dispatched into it. It exists for the mass-operation pool and nothing else: that pool
     * lives on the router, and a page both opens a run in it and answers about single rows
     * long after the opening action returned.
     *
     * @param PageSignalRouter $router Router of this page's agent
     */
    public function bindSignalRouter(PageSignalRouter $router): void
    {
        $this->signalRouter = $router;
    }

    /**
     * Accepts a mass operation over one of this page's tables, and answers that it was taken.
     *
     * Call from onAction() and return what it gives back as the action's reply. The answer says
     * the run was ACCEPTED - it is not the outcome and never becomes one: a run over a condition
     * outlives the client's action timeout, so the outcome arrives later as its own frame
     * (docs/agents/frontend/wire-protocol.md, "When the work outlives the reply").
     *
     * The table is resolved by the framework, not by the page: the key the request names has to
     * be one of this page's tables in the project's topology, and the table is then taken from
     * the registry the windows are served from. A page handed nothing to pick the table with has
     * nothing it could pick wrongly - a key from the wire cannot be answered with some other
     * table's object. Which operations the table takes is its own declaration, held by the router.
     *
     * @param string $acceptKey Connection that asked
     * @param TableBulkActionDTO $dto Request naming the table and the target
     * @return TableBulkAcceptedReplyDTO Acceptance carrying the run's key and its honest total
     * @throws TableBulkActionNotOfferedException When the key is not a table of this page, or the table does not offer the action
     * @throws TableBulkRunBusyException When this connection already has a run on this table
     * @throws HilosException When the page was never handed its router
     */
    protected function startBulkAction(string $acceptKey, TableBulkActionDTO $dto): TableBulkAcceptedReplyDTO
    {
        $table = Hilos::$browser?->pageViewportTable(static::PAGE, $dto->tableKey);
        if ($table === null) {
            throw new TableBulkActionNotOfferedException($dto->tableKey, $dto->getAction());
        }

        return $this->requireSignalRouter()->startBulkRun($this, $acceptKey, $dto, $table);
    }

    /**
     * Judges one row of a running mass operation.
     *
     * The framework touches no row itself: it walks the target, asks the table whether the row
     * still belongs to it, and hands the row here. What happens to it is the page's to decide,
     * because the write belongs to the owner of the entity, and for most rows that owner is
     * another agent this page only asks.
     *
     * The verdict is ANNOUNCED and not returned: {@see self::bulkRowTouched()} in this very
     * call when the page owns the row, {@see self::bulkRowUntouched()} with a reason, or either
     * of them later from the signal the owner answers with. A hook that returned a value could
     * not serve the second case at all, and two shapes for one decision would be one behavior
     * with a flag.
     *
     * @param string $action Action the run was started under
     * @param string $progressKey Run the row belongs to, which the verdict carries back
     * @param string $rowKey Row to judge
     * @throws TableActionException Always, until the page that declared the action overrides this
     * @throws HilosException When an override cannot declare its verdict; the row is then reported untouched
     * @throws InvalidArgumentException When an override cannot name the ask it hands the row on with
     */
    public function onBulkRow(string $action, string $progressKey, string $rowKey): void
    {
        throw new TableActionException(
            'This page declared a bulk action and does not judge its rows: ' . static::PAGE . '/' . $action,
        );
    }

    /**
     * Declares that the page changed one row it was handed.
     *
     * @param string $progressKey Run the row belongs to
     * @param string $rowKey Row that was changed
     * @throws HilosException When the page was never handed its router
     * @throws InvalidArgumentException When a frame of the run cannot be named
     */
    protected function bulkRowTouched(string $progressKey, string $rowKey): void
    {
        $this->requireSignalRouter()->declareBulkVerdict($progressKey, $rowKey, null);
    }

    /**
     * Declares that the page left one row alone, and why.
     *
     * The reason is shown to the person who started the run, so it is written for them: this is
     * the sentence that turns "39 of 40 deleted" into a report they can act on.
     *
     * @param string $progressKey Run the row belongs to
     * @param string $rowKey Row that was left alone
     * @param string $reason Why it was left, in words meant for the person who asked
     * @throws HilosException When the page was never handed its router
     * @throws InvalidArgumentException When a frame of the run cannot be named
     */
    protected function bulkRowUntouched(string $progressKey, string $rowKey, string $reason): void
    {
        $this->requireSignalRouter()->declareBulkVerdict($progressKey, $rowKey, $reason);
    }

    /**
     * Answers with the router serving this page, or refuses to guess.
     *
     * A page that was dispatched into has one, because the dispatcher binds it on the way in.
     * A page built by hand outside the dispatcher has none, and a mass operation started on it
     * would be held in a pool no tick ever visits - a run that accepts and then never reports.
     *
     * @return PageSignalRouter Router of this page's agent
     * @throws HilosException When the page was never handed its router
     */
    private function requireSignalRouter(): PageSignalRouter
    {
        if ($this->signalRouter === null) {
            throw new HilosException('Page ' . static::PAGE . ' has no signal router to run a bulk action in');
        }

        return $this->signalRouter;
    }

    /**
     * Queues a broadcast signal to all WebSocket connections.
     *
     * Uses the owning agent signal source for routing context without depending
     * on the agent's concrete class.
     *
     * @param string $signalName Signal name
     * @param SignalDataInterface $data Signal payload
     * @param ?string $excludeAcceptKey Optional acceptKey to exclude from delivery
     * @throws InvalidArgumentException When the signal name is empty
     */
    protected function sendToAllUsers(string $signalName, SignalDataInterface $data, ?string $excludeAcceptKey = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_ALL),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, excludeAcceptKey: $excludeAcceptKey),
        );
    }

    /**
     * Queues a broadcast signal to every connected WebSocket client, including
     * connections not subscribed to any page.
     *
     * Uses the owning agent signal source for routing context without depending
     * on the agent's concrete class. Use sendToAllUsers() for the usual
     * page-subscriber broadcast; reserve this for the rare all-connections case.
     *
     * @param string $signalName Signal name
     * @param SignalDataInterface $data Signal payload
     * @param ?string $excludeAcceptKey Optional acceptKey to exclude from delivery
     * @throws InvalidArgumentException When the signal name is empty
     */
    protected function sendToAllConnected(string $signalName, SignalDataInterface $data, ?string $excludeAcceptKey = null): void
    {
        Hilos::$sr->queueSignal(
            signalSource: $this->agent->getAgentSignalSource(),
            signalType: new SignalType(SignalTypeConstants::WS_ALL_CONNECTED),
            signalName: new SignalName($signalName),
            signalData: new WebSocketSignalData(data: $data, excludeAcceptKey: $excludeAcceptKey),
        );
    }

    /**
     * Returns the frame one connection of this page's own subscriber set is sent, or null when it is sent nothing.
     *
     * A page that keeps a subscriber set of its own sends its frames past the page answer and past the
     * delivery guards, so this is the gate and the bridge on that road at once: it asks the page gate
     * ({@see PageAccessGate::verdict()}) what the connection may do, as every other delivery does. A
     * connection the gate refuses is sent nothing, and stays in the set - it is promoted live the moment the
     * gate lets it through, as a subscription is; a viewer of the admin view mode gets the frame with every
     * field its declaration does not open replaced by the hidden mark (HIL-1250); an admin gets it as it is.
     * Asked for every connection on every send, never remembered, so a grant or a revoke is what the next
     * frame goes by - with the mode off too, so an admin whose rights were taken stops getting the frames.
     *
     * The viewer's frame is untyped. A typed frame is carried to the master, which holds the socket, and
     * rebuilt there by its own fromArray(), and a typed reader takes the mark for a malformed value - it
     * turns it into null or refuses the frame. An untyped one travels as the array it is, under the same
     * signal name.
     *
     * @param string $acceptKey Connection the frame goes to
     * @param SignalDataInterface $frame Frame as an admin receives it
     * @param array<string, WireField> $fields Where each field of the frame comes from
     * @return ?SignalDataInterface The frame itself, its untyped copy hidden for a viewer, or null when the
     *     gate refuses this connection now and the caller sends nothing
     */
    protected static function frameForViewer(string $acceptKey, SignalDataInterface $frame, array $fields): ?SignalDataInterface
    {
        $fanOut = Hilos::$sr?->pageFanOutAnswer($acceptKey);
        try {
            $verdict = $fanOut !== null && Hilos::$browser !== null
                ? Hilos::$browser->evaluatePageFanOutAccess($fanOut, static fn () => PageAccessGate::verdict(static::class, $acceptKey))
                : PageAccessGate::verdict(static::class, $acceptKey);
        } catch (PageSubscriptionException) {
            return null;
        } catch (HilosException $e) {
            Logger::error(
                "Admin view mode: whether {$acceptKey} may receive a frame of " . static::class
                . " could not be decided ({$e->getMessage()}), so the frame is not sent.",
            );

            return null;
        }

        if ($fanOut?->isCurrent() === false) {
            return null;
        }
        if ($verdict === PageAccessVerdict::ALLOW) {
            return $frame;
        }

        $hidden = Hilos::$browser?->hideForViewer($frame->toArray(), $fields);

        return $hidden === null || $fanOut?->isCurrent() === false ? null : new SignalData($hidden);
    }

    /**
     * Keeps catalog cards whose page keys the active project serves.
     *
     * @param list<array<string, mixed>> $cards Catalog cards in display order
     * @param string $pageKey Field carrying each card's page key
     * @return list<array<string, mixed>> Cards whose pages are registered by the project
     */
    protected static function servedPageCards(array $cards, string $pageKey): array
    {
        return array_values(array_filter(
            $cards,
            static fn (array $card): bool => Hilos::$sr->servesPage($card[$pageKey]),
        ));
    }

    /**
     * Translates the catalog cards already selected by the page for a full response.
     *
     * @param array<string, mixed> $data The page's own data before viewer masking
     * @param TranslationReader $reader Texts for this response
     * @return array<string, mixed> Page data carrying any translated cards
     * @throws HilosException When the page cannot translate its cards
     */
    protected function translatedPageCards(array $data, TranslationReader $reader): array
    {
        return $data;
    }

    /**
     * Adds the catalog identity, copyright data and page translations to the payload the page built.
     *
     * Union rather than merge, so a key the page already wrote wins over the catalog: the
     * framework fills what the page left unsaid. Copyright data and page translations can also
     * accompany a page outside the page catalog, such as a public footer page.
     * A page that declares SUPPLIES_DATES always answers for its copyright. It carries the object
     * when it has dates and a configured holder, or null to clear an earlier mark in the same scope.
     * A page that declares strings or words in the translation catalog always answers for its
     * translations, carrying the resolved lists or null when the translation context is unavailable.
     *
     * A viewer of the admin view mode is sent the page's own sections hidden (HIL-1250): `data` by the
     * page's declaration ({@see self::dataFields()}), everything else whole. The union is turned around
     * for them - the catalog wins - so the shell stays recognizable, and a key of the page's own that
     * shares a name with the shell never reaches a viewer.
     *
     * An adopted owner's head replaces the legacy breadcrumb and children in that shell; its
     * catalog identity and tabs are added after the page's personal data has been hidden.
     *
     * @param ?PagePayload $payload Payload the page built, or null when it built none
     * @param string $acceptKey Connection the payload goes to
     * @param PageRouteParams $params Current subscription params for tab applicability
     * @return PagePayload Payload carrying the available identity, copyright and translation data
     * @throws PageInternalErrorException When the page supplies dates without declaring SUPPLIES_DATES
     * @throws HilosException When translations, tab applicability or a copyright setting cannot be read
     */
    private function withPageIdentity(?PagePayload $payload, string $acceptKey, PageRouteParams $params): PagePayload
    {
        $dates = $payload?->dates;
        $copyright = PageCopyright::wire($dates);
        if ($dates !== null && !static::SUPPLIES_DATES) {
            throw new PageInternalErrorException('Page ' . static::PAGE . ' supplies dates without declaring SUPPLIES_DATES');
        }
        $payload ??= new PagePayload();
        $tab = TabTranslations::forConnection($acceptKey);
        $reader = $tab?->reader;
        $data = $reader === null ? $payload->data : $this->translatedPageCards($payload->data, $reader);
        $viewer = Hilos::$browser?->isAdminViewModeViewer(static::ACCESS_LEVEL, $acceptKey) === true;
        if ($viewer) {
            $payload = new PagePayload(
                entities: Hilos::$browser->hideForViewer($payload->entities, []),
                data: Hilos::$browser->hideForViewer($data, $this->dataFields()),
                lists: Hilos::$browser->hideForViewer($payload->lists, []),
                tables: Hilos::$browser->hideForViewer($payload->tables, []),
            );
            $data = $payload->data;
        }

        $identity = PageCatalogResolver::identity(static::PAGE, $reader);
        $shell = [];
        if ($identity !== null) {
            $shell = [
                PageCatalogConstants::WIRE_PAGE_LABEL => $identity[PageCatalogConstants::CATALOG_ENTRY_LABEL],
                PageCatalogConstants::WIRE_PAGE_LEAD => $identity[PageCatalogConstants::CATALOG_ENTRY_LEAD],
                PageCatalogConstants::WIRE_PAGE_BREADCRUMB => PageCatalogResolver::breadcrumb(static::PAGE, $reader),
                PageCatalogConstants::WIRE_PAGE_CHILDREN => static::servedPageCards(
                    PageCatalogResolver::children(static::PAGE, $reader),
                    PageCatalogConstants::WIRE_CHILD_PAGE,
                ),
            ];
            $shell = array_replace($shell, PageCatalogResolver::head(static::PAGE, $params, $reader)?->toArray() ?? []);
        }
        $data = $viewer ? $shell + $data : $data + $shell;
        if (static::SUPPLIES_DATES) {
            $data[PageCopyright::WIRE_KEY] = $copyright;
        }
        $translationPage = ($tab?->catalog ?? Hilos::translationCatalog())?->page(static::PAGE);
        if ($translationPage !== null && (!$translationPage->strings->isEmpty() || $translationPage->nounKeys !== [])) {
            $data[PageTranslations::WIRE_KEY] = $reader === null
                ? null
                : PageTranslations::fromPage($translationPage, $reader)->toArray();
        }

        return new PagePayload(
            entities: $payload->entities,
            data: $data,
            lists: $payload->lists,
            tables: $payload->tables,
            windows: $payload->windows,
            refusedWindows: $payload->refusedWindows,
            pageSubscriptionProof: $payload->pageSubscriptionProof,
        );
    }

    /**
     * Returns this page's reply node, building it on first use.
     *
     * @return ActionReply Node that answers this page's actions
     */
    private function actionReply(): ActionReply
    {
        return $this->actionReply ??= new ActionReply($this);
    }
}
