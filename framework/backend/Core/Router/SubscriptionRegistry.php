<?php

declare(strict_types=1);

namespace Hilos\Core\Router;

use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Core\Group\GroupNameMatch;

use Closure;
use Generator;
use Hilos\API\Router\Exception\GroupSubscriptionNotFoundException;
use Hilos\API\Router\Exception\PageSubscriptionMismatchException;
use Hilos\API\Router\Exception\PageSubscriptionNotFoundException;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Core\Daemon\RtMetadataMap;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Page\PageResource;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Runtime\State\Item\HilosConnection;
use SplQueue;
use stdClass;
use WeakMap;
use WeakReference;

/**
 * SubscriptionRegistry - Worker-local store of client page and group subscriptions.
 *
 * Owns the subscription state that SignalRouter delegates to. In a worker this is
 * the local mirror used by browser fan-out; in the daemon it is the global routing
 * registry used for broadcasts.
 */
final class SubscriptionRegistry
{
    private const string UNCONFIRMED_GROUP_GENERATION = 'unconfirmed';

    /** @var array<string, PageSubscription> Page subscriptions keyed by accept key */
    private array $pages = [];

    private int $nodePageSequence = 0;

    /** @var array<string, int> Original node-addressed subscription slots by connection */
    private array $nodePageSlots = [];

    /** @var array<int, string> Scalar connection names in those original slots */
    private array $nodePageConnections = [];

    /** @var array<string, string> Requested node parameters, including an offline node served by fallback */
    private array $pageNodes = [];

    /** @var array<string, SignalHoldIndex> Original node-addressed slots by requested node */
    private array $pagesByNode = [];

    private int $servingPageSequence = 0;

    private SignalHoldIndex $servingPageAddressIndex;

    /** @var array<string, int> Effective agent address keys to their current address slots */
    private array $servingPageAddressSlots = [];

    /** @var array<int, AgentId> Effective addresses by the first slot of each continuous interest */
    private array $servingPageAddresses = [];

    /** @var array<int, SignalHoldIndex> Local page slots by address slot */
    private array $pagesByServingAgent = [];

    /** @var array<string, array{int, int}> Address slot and registration slot by connection */
    private array $servingPageSlots = [];

    /** @var array<int, string> Original connections by registration slot */
    private array $servingPageConnections = [];

    /** @var array<string, array<string, GroupSubscription>> Membership incarnations keyed by accept key, then group */
    private array $groups = [];

    /**
     * @var array<string, array{group: string, page: string, openingId: string, subscription: GroupSubscription}>
     *     Page-scoped local group membership bound to a connection's active page opening, keyed by accept key
     *
     * Stored beside the socket's page and group maps rather than in Hilos::$rt: only the socket master holding
     * the connection writes or reads this binding (docs/agents/framework-first.md).
     */
    private array $pageScopedGroups = [];

    /** @var array<string, stdClass> Lifetime token for deferred group effects on the active page, keyed by accept key */
    private array $pageScopedGroupAdmissions = [];

    /** @var array<string, array<string, TableViewportSubscription>> Table viewports keyed by accept key, then table key */
    private array $tableViewports = [];

    /**
     * @var array<string, array<string, array<string, list<int|float|string|bool>>>> Options to count beside each
     *     table's filters, keyed by accept key, then table key, then filter key
     *
     * Beside the viewports and not inside them: a viewport is rebuilt from every window frame, and a
     * list kept on it would be lost the first time the reader turned a page. The view declares the
     * list once, when it mounts, and it has to outlive every window after that.
     */
    private array $tableFacetRequests = [];

    /**
     * @var array<string, array<string, string>> Row each connection holds in focus for an open dialog, keyed by
     *     accept key, then table key
     *
     * Beside the viewport for the facets' reason, and for one of its own: the rows of a window take
     * part in the places of their neighbors and in the edges of the page, and a row that has left the
     * window would skew that count if it were kept among them. The focus outlives every window the
     * dialog stays open through; the window does not outlive the next page turn.
     */
    private array $tableFocus = [];

    /**
     * @var array<string, bool|WeakReference<PageAnswerAttempt>> Page debts by accept key
     *
     * True marks a debt opened at encoding refusal. An attempt reference marks a debt whose
     * opening error shares that answer's exit. False marks other openings.
     *
     * One entry per subscription, not per failure. A broken declaration or a refused read is
     * present on every flush, and the fan-out reaches it once per subscriber per flush; without
     * this the connection would be handed the same error frame ten times a second for as long
     * as the defect lasted. Kept beside the viewports because it is the same kind of state —
     * what this connection has been served — and is dropped at the same three moments.
     *
     * The bit stays while the debt is being paid: a whole page accepted into the queue is not yet
     * a page the connection has, and only its main frame leaving the worker pays the debt.
     */
    private array $pageDeliveryFailures = [];

    /**
     * @var array<string, PageAnswerAttempt> Attempt whose main frame is paying the page debt, keyed by accept key
     *
     * Set only beside a standing bit in $pageDeliveryFailures. Compared by identity: the exit or
     * the loss of a frame from any other attempt — one this attempt replaced — leaves the debt as it
     * is. Worker-local for the same reason as the attempt itself: it lives one queue of one worker.
     */
    private array $pageDeliveryFailurePayers = [];

    /**
     * @var array<string, true> Accept keys whose page failed again while their debt was being paid
     *
     * The page in flight was assembled before this failure, so its exit leaves the debt standing
     * instead of paid. Set only beside a payer, and dropped with it.
     */
    private array $pageDeliveryFailureRemarks = [];

    /**
     * @var array<string, PageResource> DB row an open page is about, keyed by accept key
     *
     * Worker-local, like the page debt beside it. The row is private to this connection's
     * answer and is not read by another worker or node, so it does not belong in runtime
     * state. subscribeToPage() does not drop it: that write runs after the answer has
     * already bound the row.
     */
    private array $pageResources = [];

    /**
     * @var array<string, array<string, true>> Windows owed whole, keyed by accept key, then table key
     *
     * One debt per window, whoever set it: a freeze of the live road (HIL-1139) or a refusal of the
     * window (HIL-1350). Only a window that left for the tab pays; a refusal never pays. The debt
     * lives and dies with the window. The rule is docs/agents/architecture/browser-source-fanout.md,
     * "Coming Back Without A Reload".
     */
    private array $tableWindowDebts = [];

    private DeliveryCleanup $cleanup;

    private int $subscriptionSequence = 0;

    private SignalHoldIndex $pageIndex;

    /** @var array<string, int> Stable page insertion positions by connection */
    private array $pageSlots = [];

    /** @var array<int, string> Live page connections in insertion order */
    private array $pageConnections = [];

    /** @var array<string, int> Latest immutable page incarnation by connection */
    private array $pageGenerations = [];

    private SignalHoldIndex $groupConnectionIndex;

    /** @var array<string, int> Stable outer group-roster positions, independent of individual joins */
    private array $groupConnectionSlots = [];

    /** @var array<int, string> Live group connections in their original outer-map order */
    private array $groupConnections = [];

    /** @var array<string, SignalHoldIndex> Original membership insertion positions for each connection */
    private array $groupNameIndexes = [];

    /** @var array<string, array<string, int>> Membership name to its stable insertion position */
    private array $groupNameSlots = [];

    /** @var array<string, array<int, string>> Scalar names in each connection's membership order */
    private array $groupNames = [];

    /** @var array<string, array<string, int>> Latest immutable membership incarnation */
    private array $groupGenerations = [];

    /** @var array<string, int> Highest membership generation removed for each connection in this mirror */
    private array $groupMembershipCutoffs = [];

    /** @var ?WeakMap<BrowserDeliveryTarget, SplQueue<array{int, Generator<int, void>}>> Physical release owed by an exact socket */
    private ?WeakMap $localGroupRetirements = null;

    /** @var array<string, array{BrowserDeliveryTarget, int}> Highest confirmed generation of an exact local address */
    private array $localGroupGenerations = [];

    /** @var array<string, RtMetadataMap<array{int, PreparedGroupUpdate}>> Original updates and their live slots by operation ID */
    private array $preparedLocalGroupUpdates = [];

    /** @var array<string, RtMetadataMap<string>> Operation IDs by live update slot */
    private array $preparedLocalGroupUpdateIds = [];

    /** @var array<string, SignalHoldIndex> Live update positions in preparation order */
    private array $preparedLocalGroupUpdateIndexes = [];

    /**
     * Unfinished browser joins by address, generation, name and id.
     * @var array<string, array<int, array<string, array<string, true|WorkerClient|PeerNodeSession>>>>
     */
    private array $preparedLocalGroupJoins = [];

    /** @var array<string, int> Latest change to each connection's membership set, including removals */
    private array $groupRevisions = [];

    /** @var array<string, array<int|string, array<string, WeakReference<GroupOperationBasis>>>> Exact-name observations by generation */
    private array $groupOperationNames = [];

    /** @var array<string, array<int|string, array<string, WeakReference<GroupOperationBasis>>>> Absent-prefix observations by generation */
    private array $groupOperationPrefixes = [];

    /** Standalone worker mirrors consume cleanup; a master replaces this owner at binding. */
    public function __construct()
    {
        $this->cleanup = new DeliveryCleanup();
        $this->pageIndex = new SignalHoldIndex();
        $this->servingPageAddressIndex = new SignalHoldIndex();
        $this->groupConnectionIndex = new SignalHoldIndex();
    }

    /** @param DeliveryCleanup $cleanup Existing guarded master owner of retired connection state */
    public function setCleanup(DeliveryCleanup $cleanup): void
    {
        $this->cleanup = $cleanup;
    }

    /**
     * @param string $acceptKey Client accept key
     * @param string $page Page identifier
     * @param array<string, mixed> $params Route params
     * @param ?string $deliveryId Socket authority for an identity-routed subscription
     * @param ?string $socketDeliveryId Socket subscription under which an ordinary page can be rerouted
     */
    public function subscribeToPage(
        string $acceptKey, string $page, array $params, ?string $deliveryId = null, ?string $socketDeliveryId = null,
    ): void {
        if ($acceptKey === '') {
            return;
        }

        $this->forgetNodePage($acceptKey);
        $this->forgetServingPage($acceptKey);
        unset($this->pageScopedGroupAdmissions[$acceptKey]);
        $this->forgetPageScopedGroup($acceptKey);
        ($this->pages[$acceptKey] ?? null)?->markProbeOpeningHeld(false);
        $generation = ++$this->subscriptionSequence;
        if (!isset($this->pages[$acceptKey])) {
            $this->pageSlots[$acceptKey] = $generation;
            $this->pageConnections[$generation] = $acceptKey;
            $this->pageIndex->add($generation);
        }
        $this->pageGenerations[$acceptKey] = $generation;
        $this->pages[$acceptKey] = new PageSubscription($page, $params, deliveryId: $deliveryId, socketDeliveryId: $socketDeliveryId);
        // The viewports are NOT dropped here, and the moment matters: this runs after the
        // subscription has been answered, and the answer is now where a page's windows are
        // opened (HIL-642). Dropping them here would throw away the windows the frame just
        // delivered, leaving the tables with rows on the screen and no address for a live
        // change. A page that is left drops its windows where it is left — unsubscribeFromPage()
        // below and unsubscribeFromAll() — which covers every way one page replaces another;
        // what remains is a connection re-subscribing the page it is already on, where the
        // answer overwrites each of its windows with the one it just built.
        // Window debts are not dropped here. The subscription's answer settles each of its
        // tables — a window in `windows` pays, one in `refusedWindows` sets the debt
        // (BrowserContext::subscribeTableWindow()) — and on the worker this write happens AFTER
        // the answer was assembled and BEFORE its frame leaves the worker and applies what it
        // set (WorkerManager::rememberPageSubscriptionAfterSubscribe(), the PAGE_SUBSCRIBE case
        // and the method in framework/backend/Core/Daemon/WorkerManager.php). The exit does not
        // overwrite what changed after the answer was staged (PageAnswerAttempt::draftTableWindowDebt()),
        // so a reset here would erase the debt the answer set. The page debt follows the same
        // ordering: the worker clears the old debt before dispatch, and this write preserves the
        // debt the answer pays or sets. The page resource follows the page debt. The answer binds
        // it as its frame leaves, after this write, and a frame that does not leave binds nothing,
        // so dropping it here would forget the row of the page the tab still holds.
    }

    /**
     * Returns a connection's page subscription, or null when it holds none.
     *
     * @param string $acceptKey Client accept key
     * @return ?PageSubscription Stored subscription, or null when the connection holds none
     */
    public function pageSubscription(string $acceptKey): ?PageSubscription
    {
        return $this->pages[$acceptKey] ?? null;
    }

    /**
     * @param string $acceptKey Existing page subscription
     * @param ?string $nodeId Requested node parameter, absent for a page without a usable node address
     */
    public function indexNodePage(string $acceptKey, ?string $nodeId): void
    {
        if (!isset($this->pages[$acceptKey]) || ($this->pageNodes[$acceptKey] ?? null) === $nodeId) {
            return;
        }
        $this->forgetNodePage($acceptKey);
        if ($nodeId !== null) {
            $slot = ++$this->nodePageSequence;
            $this->nodePageSlots[$acceptKey] = $slot;
            $this->nodePageConnections[$slot] = $acceptKey;
            $this->pageNodes[$acceptKey] = $nodeId;
            ($this->pagesByNode[$nodeId] ??= new SignalHoldIndex())->add($slot);
        }
    }

    /**
     * @param string $nodeId Node whose membership changed
     * @return Generator<int, int> Finite original node slots, without a subscription roster snapshot
     */
    public function nodePageCandidates(string $nodeId): Generator
    {
        return ($this->pagesByNode[$nodeId] ?? new SignalHoldIndex())->candidates();
    }

    /**
     * @param int $slot Original node-addressed subscription slot
     * @param string $nodeId Original requested node
     * @return ?string Original connection, absent after leave, replacement or address change
     */
    public function nodePageAcceptKey(int $slot, string $nodeId): ?string
    {
        $acceptKey = $this->nodePageConnections[$slot] ?? null;
        return $acceptKey !== null && ($this->pageNodes[$acceptKey] ?? null) === $nodeId ? $acceptKey : null;
    }

    /**
     * Keeps a slot for as long as this opening continuously holds the same effective agent address.
     *
     * @param string $acceptKey Existing page subscription
     * @param string $agentType Effective owner
     * @param ?string $agentIndex Effective instance index, or null for a singleton
     */
    public function indexServingPage(string $acceptKey, string $agentType, ?string $agentIndex): void
    {
        if (!isset($this->pages[$acceptKey])) {
            return;
        }
        $key = serialize([$agentType, $agentIndex]);
        $addressSlot = $this->servingPageAddressSlots[$key] ?? null;
        if ($addressSlot !== null && ($this->servingPageSlots[$acceptKey][0] ?? null) === $addressSlot) {
            return;
        }
        $this->forgetServingPage($acceptKey);
        $slot = ++$this->servingPageSequence;
        if ($addressSlot === null) {
            $addressSlot = $slot;
            $this->servingPageAddressSlots[$key] = $addressSlot;
            $this->servingPageAddresses[$addressSlot] = new AgentId($agentType, $agentIndex);
            $this->servingPageAddressIndex->add($addressSlot);
            $this->pagesByServingAgent[$addressSlot] = new SignalHoldIndex();
        }
        $this->pagesByServingAgent[$addressSlot]->add($slot);
        $this->servingPageSlots[$acceptKey] = [$addressSlot, $slot];
        $this->servingPageConnections[$slot] = $acceptKey;
    }

    /**
     * @param AgentId $address Effective owner
     * @return ?AgentId Identity of this continuous local address interest
     */
    public function servingPageAddress(AgentId $address): ?AgentId
    {
        $slot = $this->servingPageAddressSlots[serialize([$address->type, $address->index])] ?? null;
        return $slot === null ? null : $this->servingPageAddresses[$slot];
    }

    /** @return int Last admitted slot, the inclusive cutoff for one event */
    public function servingPageWatermark(): int
    {
        return $this->servingPageSequence;
    }

    /**
     * @param int $through Cutoff captured when the event arrived
     * @return Generator<int, AgentId> Still-held interests from that event, keyed by address slot
     */
    public function servingPageAddresses(int $through): Generator
    {
        foreach ($this->servingPageAddressIndex->candidates($through) as $slot) {
            yield $slot => $this->servingPageAddresses[$slot];
        }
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
        $addressSlot = $this->servingPageAddressSlots[serialize([$agentType, $agentIndex])] ?? null;
        return $addressSlot === null ? null : $this->pagesByServingAgent[$addressSlot]->candidateAfter($after, $through, PHP_INT_MAX);
    }

    /**
     * @param int $slot Original registration slot
     * @param string $agentType Original effective owner
     * @param ?string $agentIndex Original instance index, or null for a singleton
     * @return ?string Original connection while it still holds that opening at that address
     */
    public function servingPageAcceptKey(int $slot, string $agentType, ?string $agentIndex): ?string
    {
        $acceptKey = $this->servingPageConnections[$slot] ?? null;
        return $acceptKey !== null
            && $this->servingPageSlots[$acceptKey][0] === ($this->servingPageAddressSlots[serialize([$agentType, $agentIndex])] ?? null)
            ? $acceptKey : null;
    }

    /**
     * Records which agent serves a connection's page subscription.
     *
     * Written by the master once the address is resolved, and read by routing for every
     * later signal of the same subscription: an unsubscribe carries no params, so nothing
     * downstream could resolve the instance a second time (HIL-627).
     *
     * The page is named and has to match the stored one, the way it does for an update and
     * for an unsubscribe: an address is resolved from the signal that carried it, and a
     * signal about a page this connection has already left must not re-address the page it
     * is on now.
     *
     * @param string $acceptKey Client accept key
     * @param string $page Page identifier that must match the stored page
     * @param string $agentType Agent type serving the subscription
     * @param ?string $agentIndex Instance index, or null to serve the subscription unindexed
     */
    public function bindPageAgent(string $acceptKey, string $page, string $agentType, ?string $agentIndex, ?string $agentNode = null): void
    {
        if (!isset($this->pages[$acceptKey])) {
            return;
        }

        $subscription = $this->pages[$acceptKey];
        if ($subscription->page !== $page) {
            return;
        }

        $this->pages[$acceptKey] = $subscription->withPageAgent($agentType, $agentIndex, $agentNode);
        $this->pageGenerations[$acceptKey] = ++$this->subscriptionSequence;
        $this->indexServingPage($acceptKey, $agentType, $agentIndex);
    }

    /**
     * Merges new params into an existing page subscription.
     *
     * @param string $acceptKey Client accept key
     * @param string $page Page identifier being updated
     * @param array<string, mixed> $params Params to merge on top of the current ones
     * @throws PageSubscriptionNotFoundException If no subscription exists for the accept key
     * @throws PageSubscriptionMismatchException If the stored page differs from the page being updated
     */
    public function updatePageSubscription(string $acceptKey, string $page, array $params): void
    {
        if ($acceptKey === '') {
            return;
        }
        if (!isset($this->pages[$acceptKey])) {
            throw new PageSubscriptionNotFoundException($acceptKey);
        }

        $subscription = $this->pages[$acceptKey];
        if ($subscription->page !== $page) {
            throw new PageSubscriptionMismatchException($subscription->page, $page);
        }

        $this->pages[$acceptKey] = $subscription->withMergedParams($params);
        $this->pageGenerations[$acceptKey] = ++$this->subscriptionSequence;
    }

    /**
     * Removes a page subscription when the stored page matches.
     *
     * @param string $acceptKey Client accept key
     * @param string $page Page identifier that must match the stored page
     */
    public function unsubscribeFromPage(string $acceptKey, string $page): void
    {
        if ($acceptKey === '') {
            return;
        }
        if (!isset($this->pages[$acceptKey])) {
            return;
        }
        if ($this->pages[$acceptKey]->page !== $page) {
            return;
        }

        $this->forgetNodePage($acceptKey);
        $this->forgetPageState($acceptKey);
    }

    /**
     * @param string $acceptKey Client accept key
     * @param string $group Group identifier
     * @param array<string, mixed> $params Route params
     * @param int $membershipGeneration Generation admitted by the worker
     * @param ?BrowserDeliveryTarget $target Exact local address when recording a locally owned membership
     * @param ?string $groupOperationId Exact order that admitted the membership
     */
    public function subscribeToGroup(
        string $acceptKey,
        string $group,
        array $params,
        int $membershipGeneration = HilosConnection::INITIAL_MEMBERSHIP_GENERATION,
        ?BrowserDeliveryTarget $target = null,
        ?string $groupOperationId = null,
    ): void {
        if ($acceptKey === ''
            || ($target !== null && ($target->acceptKey !== $acceptKey || $target->getClient() === null
                || ($this->localGroupGenerations[$acceptKey] ?? null) !== [$target, $membershipGeneration]))
            || (isset($this->groupMembershipCutoffs[$acceptKey]) && $membershipGeneration <= $this->groupMembershipCutoffs[$acceptKey])
            || (isset($this->groups[$acceptKey][$group]) && $membershipGeneration < $this->groups[$acceptKey][$group]->membershipGeneration)) {
            return;
        }
        $this->invalidateGroupOperationBases($acceptKey, $group);
        $generation = ++$this->subscriptionSequence;
        if (!isset($this->groups[$acceptKey])) {
            $this->groups[$acceptKey] = [];
            $this->groupConnectionSlots[$acceptKey] = $generation;
            $this->groupConnections[$generation] = $acceptKey;
            $this->groupConnectionIndex->add($generation);
            $this->groupNameIndexes[$acceptKey] = new SignalHoldIndex();
        }
        if (!isset($this->groups[$acceptKey][$group])) {
            $this->groupNameSlots[$acceptKey][$group] = $generation;
            $this->groupNames[$acceptKey][$generation] = $group;
            $this->groupNameIndexes[$acceptKey]->add($generation);
        }
        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound !== null && $bound['group'] === $group) {
            unset($this->pageScopedGroups[$acceptKey]);
        }
        if (isset($this->groups[$acceptKey][$group]->translations)) {
            $this->groups[$acceptKey][$group]->target->getClient()?->wakeTranslationWriter();
        }
        $this->groupGenerations[$acceptKey][$group] = $generation;
        $translations = $target !== null && $groupOperationId !== null && TranslatedGroupRefreshSignalData::isTranslatedGroup($group)
            ? new GroupTranslationDelivery() : null;
        $this->groups[$acceptKey][$group] = new GroupSubscription(
            $params, $membershipGeneration, $target, $groupOperationId, translations: $translations,
        );
        $this->groupRevisions[$acceptKey] = $generation;
    }

    /**
     * Remembers a confirmed row without letting an older copy reopen its generation.
     *
     * @param BrowserDeliveryTarget $target Exact local address the row describes
     * @param int $generation Confirmed connection generation read from RT
     * @return ?int Highest confirmed generation, absent when the address has ended
     */
    public function observeLocalGroupGeneration(BrowserDeliveryTarget $target, int $generation): ?int
    {
        if ($target->getClient() === null) {
            return null;
        }
        $key = $target->acceptKey;
        [$observedTarget, $observed] = $this->localGroupGenerations[$key] ?? [null, null];
        if ($observedTarget === $target && $observed >= $generation) {
            return $observed;
        }
        if ($observedTarget !== null && $observedTarget !== $target) {
            $this->releaseLocalGroups($observedTarget);
        }
        $this->localGroupGenerations[$key] = [$target, $generation];
        if ($generation > HilosConnection::INITIAL_MEMBERSHIP_GENERATION) {
            $this->beginLocalGroupRetirement($target, $generation - 1);
        }

        return $generation;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket whose older authority is ending
     * @param int $through Highest generation retired by this observation or leave
     */
    public function beginLocalGroupRetirement(BrowserDeliveryTarget $target, int $through): void
    {
        $key = $target->acceptKey;
        if ($target->getClient() === null || $through <= ($this->groupMembershipCutoffs[$key] ?? -1)) {
            return;
        }
        $this->groupMembershipCutoffs[$key] = $through;
        $target->getClient()?->wakeTranslationWriter();
        if (isset($this->groupRevisions[$key])) {
            $this->groupRevisions[$key] = ++$this->subscriptionSequence;
        }
        $this->localGroupRetirements ??= new WeakMap();
        $queue = $this->localGroupRetirements[$target] ??= new SplQueue();
        $unknownNames = $this->groupOperationNames[$key][self::UNCONFIRMED_GROUP_GENERATION] ?? [];
        $unknownPrefixes = $this->groupOperationPrefixes[$key][self::UNCONFIRMED_GROUP_GENERATION] ?? [];
        unset($this->groupOperationNames[$key][self::UNCONFIRMED_GROUP_GENERATION],
            $this->groupOperationPrefixes[$key][self::UNCONFIRMED_GROUP_GENERATION]);
        $queue->enqueue([
            $through, $this->releaseLocalGroupGenerations($target, $through, $unknownNames, $unknownPrefixes, $this->subscriptionSequence),
        ]);
        $this->cleanup->schedule($this->finishLocalGroupRetirement($target, $through));
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket whose pending cleanup an order must await
     * @param ?int $through Last cutoff to advance, or the current end of this socket's queue
     * @return Generator<int, void> Visits shared with the registry's scheduled cleanup
     */
    public function finishLocalGroupRetirement(BrowserDeliveryTarget $target, ?int $through = null): Generator
    {
        $queue = $this->localGroupRetirements[$target] ?? null;
        if ($queue === null || $queue->isEmpty()) {
            return;
        }
        $through ??= $queue->top()[0];
        while (!$queue->isEmpty() && $queue->bottom()[0] <= $through) {
            yield;
            if ($queue->isEmpty() || $queue->bottom()[0] > $through) {
                return;
            }
            [, $cleanup] = $queue->bottom();
            if ($cleanup->valid()) {
                $cleanup->next();
            } else {
                $queue->dequeue();
            }
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket owning the old records
     * @param int $through Last retired generation
     * @param array<string, WeakReference<GroupOperationBasis>> $unknownNames Detached observations without a generation
     * @param array<string, WeakReference<GroupOperationBasis>> $unknownPrefixes Detached prefix observations without a generation
     * @param int $updateTail Last preparation slot before this cutoff
     * @return Generator<int, void> One visit or physical release per step
     */
    private function releaseLocalGroupGenerations(
        BrowserDeliveryTarget $target, int $through, array $unknownNames, array $unknownPrefixes, int $updateTail,
    ): Generator {
        $key = $target->acceptKey;
        $current = fn (): bool => $target->getClient() !== null
            && (($this->localGroupGenerations[$key][0] ?? $target) === $target)
            && ($this->groupMembershipCutoffs[$key] ?? -1) >= $through;
        yield;
        foreach (($this->groupNameIndexes[$key] ?? null)?->candidates() ?? [] as $slot) {
            if (!$current()) {
                break;
            }
            $name = $this->groupNames[$key][$slot] ?? null;
            $membership = $name === null ? null : ($this->groups[$key][$name] ?? null);
            if ($membership !== null && ($membership->target === $target || $membership->target === null)
                && $membership->membershipGeneration <= $through) {
                $this->removeGroupMembership($key, $name, logicalChange: false);
            }
            yield;
        }
        yield from $this->releaseLocalGroupGenerationsFrom($this->groupOperationNames, $key, $through, $current);
        yield from $this->releaseLocalGroupGenerationsFrom($this->groupOperationPrefixes, $key, $through, $current);
        yield from $this->releaseLocalGroupGenerationsFrom($this->preparedLocalGroupJoins, $key, $through, $current);
        foreach ($this->localGroupUpdateCandidates($key, $updateTail) as $id => $update) {
            if (!$current()) {
                break;
            }
            if ($update->target === $target && $update->generation <= $through) {
                $this->revokeLocalGroupUpdate($target, $id);
            }
            yield;
        }
        $names = DeliveryCleanup::release($unknownNames);
        $unknownNames = [];
        $prefixes = DeliveryCleanup::release($unknownPrefixes);
        $unknownPrefixes = [];
        yield from $names;
        yield from $prefixes;
    }

    /**
     * @param array<string, array<int|string, array<string, mixed>>> $index Live generations of observations or joins
     * @param string $key Original connection
     * @param int $through Last retired generation
     * @param Closure(): bool $current Whether the original cutoff still belongs to the socket
     * @return Generator<int, void> Generation visits and detached slots
     */
    private function releaseLocalGroupGenerationsFrom(array &$index, string $key, int $through, Closure $current): Generator
    {
        if (!isset($index[$key])) {
            return;
        }
        foreach ($index[$key] as $generation => &$entry) {
            unset($entry);
            yield;
            if (!$current()) {
                return;
            }
            if (is_int($generation) && $generation <= $through && isset($index[$key][$generation])) {
                $released = DeliveryCleanup::release($index[$key][$generation]);
                unset($index[$key][$generation]);
                yield from $released;
            }
        }
        if (($index[$key] ?? null) === []) {
            unset($index[$key]);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact local address being resolved
     * @return ?int Highest confirmed generation held for this address
     */
    public function observedLocalGroupGeneration(BrowserDeliveryTarget $target): ?int
    {
        [$observedTarget, $generation] = $this->localGroupGenerations[$target->acceptKey] ?? [null, null];
        return $observedTarget === $target ? $generation : null;
    }

    /** @param BrowserDeliveryTarget $target Retired index entry that cannot accept new group operations */
    public function releaseLocalGroups(BrowserDeliveryTarget $target): void
    {
        $key = $target->acceptKey;
        $observedTarget = $this->localGroupGenerations[$key][0] ?? null;
        if ($observedTarget === null || $observedTarget === $target) {
            $this->unsubscribeFromAllGroups($key);
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact address applying the order
     * @param int $generation Identity generation named by the order
     * @return bool Whether the address still admits an operation at this generation
     */
    public function admitsLocalGroupGeneration(BrowserDeliveryTarget $target, int $generation): bool
    {
        return $target->getClient() !== null && ($this->localGroupGenerations[$target->acceptKey] ?? null) === [$target, $generation]
            && (!isset($this->groupMembershipCutoffs[$target->acceptKey]) || $generation > $this->groupMembershipCutoffs[$target->acceptKey]);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact address whose family is being read
     * @param string $family Declared group family
     * @param int $generation Current identity generation
     * @return list<string> Full names in this family on the exact address and generation
     */
    public function localGroupFamilyNames(BrowserDeliveryTarget $target, string $family, int $generation): array
    {
        $names = [];
        foreach ($this->groups[$target->acceptKey] ?? [] as $group => $subscription) {
            if ($subscription->target === $target && $subscription->membershipGeneration === $generation
                && GroupNameMatch::belongsToFamily((string)$group, $family)) {
                $names[] = (string)$group;
            }
        }
        return $names;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact address changing the family
     * @param string $family Declared family to clear
     * @param int $generation Current identity generation
     * @return ConnectionOrderResult Whether an existing family membership was removed
     */
    public function leaveLocalGroupFamily(BrowserDeliveryTarget $target, string $family, int $generation): ConnectionOrderResult
    {
        $names = $this->localGroupFamilyNames($target, $family, $generation);
        foreach ($names as $group) {
            $this->unsubscribeFromGroup($target->acceptKey, $group);
        }
        return $names === [] ? ConnectionOrderResult::Absent : ConnectionOrderResult::Applied;
    }

    /**
     * Ties a deferred membership effect to the active opening's current admission.
     *
     * @param string $acceptKey Connection holding the opening
     * @param string $page Active page identifier
     * @param string $openingId Exact opening token of the active page subscription
     * @param Closure(): void $effect Membership effect awaiting confirmation
     * @return ?Closure(): void Effect that runs while the registry still holds its admission
     */
    public function guardPageScopedGroupEffect(string $acceptKey, string $page, string $openingId, Closure $effect): ?Closure
    {
        $current = $this->pages[$acceptKey] ?? null;
        if ($current?->page !== $page || $current->openingToken() !== $openingId) {
            return null;
        }

        $admission = WeakReference::create($this->pageScopedGroupAdmissions[$acceptKey] ??= new stdClass());
        return static function () use ($admission, $effect): void {
            if ($admission->get() !== null) {
                $effect();
            }
        };
    }

    /**
     * Binds one local group membership to the connection's exact active page opening.
     *
     * A duplicate full answer for the same opening, group, socket and generation keeps the
     * existing live membership intact instead of replacing it.
     *
     * @param BrowserDeliveryTarget $target Exact local socket address
     * @param string $group Full group name to bind
     * @param int $membershipGeneration Confirmed identity generation of the socket
     * @param string $page Active page identifier
     * @param string $openingId Exact opening token of the active page subscription
     */
    public function subscribePageScopedLocalGroup(
        BrowserDeliveryTarget $target,
        string $group,
        int $membershipGeneration,
        string $page,
        string $openingId,
    ): void {
        $acceptKey = $target->acceptKey;
        if ($acceptKey === '' || $group === '' || $page === '' || $openingId === ''
            || !$this->admitsLocalGroupGeneration($target, $membershipGeneration)) {
            return;
        }
        $currentPage = $this->pages[$acceptKey] ?? null;
        if ($currentPage?->page !== $page || $currentPage->openingToken() !== $openingId) {
            return;
        }

        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound !== null
            && $bound['group'] === $group
            && $bound['page'] === $page
            && $bound['openingId'] === $openingId
            && $bound['subscription']->target === $target
            && $bound['subscription']->membershipGeneration === $membershipGeneration
            && $this->isCurrentGroupSubscription($acceptKey, $group, $bound['subscription'])) {
            return;
        }

        if ($bound !== null) {
            $this->forgetPageScopedGroup($acceptKey);
        }

        $existing = $this->groups[$acceptKey][$group] ?? null;
        if ($existing !== null && $membershipGeneration < $existing->membershipGeneration) {
            return;
        }

        $this->invalidateGroupOperationBases($acceptKey, $group);
        $generation = ++$this->subscriptionSequence;
        if (!isset($this->groups[$acceptKey])) {
            $this->groups[$acceptKey] = [];
            $this->groupConnectionSlots[$acceptKey] = $generation;
            $this->groupConnections[$generation] = $acceptKey;
            $this->groupConnectionIndex->add($generation);
            $this->groupNameIndexes[$acceptKey] = new SignalHoldIndex();
        }
        if (!isset($this->groups[$acceptKey][$group])) {
            $this->groupNameSlots[$acceptKey][$group] = $generation;
            $this->groupNames[$acceptKey][$generation] = $group;
            $this->groupNameIndexes[$acceptKey]->add($generation);
        }
        $subscription = new GroupSubscription(
            [],
            $membershipGeneration,
            $target,
            pageScope: $page,
            pageOpeningId: $openingId,
        );
        $this->groupGenerations[$acceptKey][$group] = $generation;
        $this->groups[$acceptKey][$group] = $subscription;
        $this->groupRevisions[$acceptKey] = $generation;
        $this->pageScopedGroups[$acceptKey] = [
            'group' => $group,
            'page' => $page,
            'openingId' => $openingId,
            'subscription' => $subscription,
        ];
    }

    /**
     * Ends the membership and its deferred effects for one exact page opening.
     *
     * A later full answer for the opening can capture a fresh admission.
     *
     * @param string $acceptKey Connection whose page opening failed or was refused
     * @param string $page Page identifier of the failed opening
     * @param string $openingId Exact opening token of the failed opening
     */
    public function leavePageScopedGroupForOpening(string $acceptKey, string $page, string $openingId): void
    {
        if ($acceptKey === '' || $page === '' || $openingId === '') {
            return;
        }
        $current = $this->pages[$acceptKey] ?? null;
        if ($current?->page === $page && $current->openingToken() === $openingId) {
            unset($this->pageScopedGroupAdmissions[$acceptKey]);
        }
        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound === null || $bound['page'] !== $page || $bound['openingId'] !== $openingId) {
            return;
        }

        $this->forgetPageScopedGroup($acceptKey);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket that received the browser request
     * @param int $generation Confirmed identity of the original request
     * @param string $requested Name sent by the browser
     * @param string $attemptId Socket master's identity for this one browser request
     */
    public function rememberLocalGroupJoin(BrowserDeliveryTarget $target, int $generation, string $requested, string $attemptId): void
    {
        $this->preparedLocalGroupJoins[$target->acceptKey][$generation][$requested][$attemptId] = true;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket that received the browser request
     * @param int $generation Confirmed identity of the original request
     * @param string $requested Name sent by the browser
     * @param string $attemptId Socket master's identity for the pending request
     * @return bool Whether the original request still awaits admission
     */
    public function hasLocalGroupJoin(BrowserDeliveryTarget $target, int $generation, string $requested, string $attemptId): bool
    {
        return $this->admitsLocalGroupGeneration($target, $generation)
            && isset($this->preparedLocalGroupJoins[$target->acceptKey][$generation][$requested][$attemptId]);
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket that received the browser request
     * @param int $generation Confirmed identity of the original request
     * @param string $group Full name chosen by the admitting owner, or the requested name for a refusal
     * @param string $attemptId Socket master's identity for this one browser request
     * @return ?string Consumed original requested name, absent when the attempt has ended
     */
    public function consumeLocalGroupJoin(BrowserDeliveryTarget $target, int $generation, string $group, string $attemptId): ?string
    {
        $requested = $group;
        if (!$this->hasLocalGroupJoin($target, $generation, $requested, $attemptId)) {
            $requested = GroupNameMatch::parameterizedBase($group);
            if ($requested === null || !$this->hasLocalGroupJoin($target, $generation, $requested, $attemptId)) {
                return null;
            }
        }
        $key = $target->acceptKey;
        unset($this->preparedLocalGroupJoins[$key][$generation][$requested][$attemptId]);
        if ($this->preparedLocalGroupJoins[$key][$generation][$requested] === []) {
            $this->dropLocalGroupJoins($key, $generation, $requested);
        }

        return $requested;
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket that received the browser unsubscribe
     * @param int $generation Confirmed identity of the unsubscribe
     * @param string $requested Original name the browser no longer wants
     * @return array<string, true|WorkerClient|PeerNodeSession> Removed IDs and their original handoff addresses
     */
    public function cancelLocalGroupJoins(BrowserDeliveryTarget $target, int $generation, string $requested): array
    {
        if (!$this->admitsLocalGroupGeneration($target, $generation)) {
            return [];
        }
        $key = $target->acceptKey;
        $canceled = $this->preparedLocalGroupJoins[$key][$generation][$requested] ?? [];
        $this->dropLocalGroupJoins($key, $generation, $requested);
        $membership = $this->groups[$key][$requested] ?? null;
        if ($membership?->target === $target && $membership->membershipGeneration === $generation) {
            $base = GroupNameMatch::parameterizedBase($requested);
            if ($base !== null) {
                $canceled += $this->preparedLocalGroupJoins[$key][$generation][$base] ?? [];
                $this->dropLocalGroupJoins($key, $generation, $base);
            }
        }
        return $canceled;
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
        if ($this->hasLocalGroupJoin($target, $generation, $requested, $attemptId)) {
            $key = $target->acceptKey;
            if ($this->preparedLocalGroupJoins[$key][$generation][$requested][$attemptId] === true) {
                $this->preparedLocalGroupJoins[$key][$generation][$requested][$attemptId] = $origin;
            }
        }
    }

    /**
     * @param string $key Exact connection's key after checking its authority
     * @param int $generation Generation owning the pending requests
     * @param string $requested Request bucket to retire
     */
    private function dropLocalGroupJoins(string $key, int $generation, string $requested): void
    {
        if (!isset($this->preparedLocalGroupJoins[$key][$generation][$requested])) {
            return;
        }
        $this->cleanup->retire($this->preparedLocalGroupJoins[$key][$generation][$requested]);
        unset($this->preparedLocalGroupJoins[$key][$generation][$requested]);
        if ($this->preparedLocalGroupJoins[$key][$generation] === []) {
            unset($this->preparedLocalGroupJoins[$key][$generation]);
        }
        if ($this->preparedLocalGroupJoins[$key] === []) {
            unset($this->preparedLocalGroupJoins[$key]);
        }
    }

    /**
     * @param string $operationId Server-issued id of the pending update
     * @param PreparedGroupUpdate $update Original address, name and admission basis
     * @return ?string Operation id ready for dispatch, absent when the original membership has ended
     */
    public function rememberLocalGroupUpdate(string $operationId, PreparedGroupUpdate $update): ?string
    {
        $key = $update->target->acceptKey;
        $subscription = $this->groups[$key][$update->group] ?? null;
        if ($subscription?->target !== $update->target || $subscription->membershipGeneration !== $update->generation
            || !$update->authority->isCurrent()) {
            return null;
        }
        $updates = $this->preparedLocalGroupUpdates[$key] ??= new RtMetadataMap();
        $slot = $updates->get($operationId)[0] ?? ++$this->subscriptionSequence;
        $updates->put($operationId, [$slot, $update]);
        ($this->preparedLocalGroupUpdateIds[$key] ??= new RtMetadataMap())->put((string)$slot, $operationId);
        ($this->preparedLocalGroupUpdateIndexes[$key] ??= new SignalHoldIndex())->add($slot);
        return $operationId;
    }

    /**
     * @param BrowserDeliveryTarget $target Original socket address
     * @param string $operationId Server-issued id whose verdict can no longer be delivered
     */
    public function revokeLocalGroupUpdate(BrowserDeliveryTarget $target, string $operationId): void
    {
        $key = $target->acceptKey;
        $updates = $this->preparedLocalGroupUpdates[$key] ?? null;
        [$slot, $update] = $updates?->get($operationId) ?? [null, null];
        if ($update?->target !== $target) {
            return;
        }
        $updates->forget($operationId);
        $this->preparedLocalGroupUpdateIds[$key]->forget((string)$slot);
        $this->preparedLocalGroupUpdateIndexes[$key]->remove($slot);
        if ($updates->isEmpty()) {
            unset($this->preparedLocalGroupUpdates[$key], $this->preparedLocalGroupUpdateIds[$key], $this->preparedLocalGroupUpdateIndexes[$key]);
        }
    }

    /**
     * @param string $key Exact connection whose update slots are visited
     * @param ?int $tail Last preparation included, absent for the current cohort
     * @return Generator<string, PreparedGroupUpdate> One live update per visit, including across settled slots
     */
    private function localGroupUpdateCandidates(string $key, ?int $tail = null): Generator
    {
        $index = $this->preparedLocalGroupUpdateIndexes[$key] ?? null;
        foreach ($index?->candidates($tail) ?? [] as $slot) {
            if (($this->preparedLocalGroupUpdateIndexes[$key] ?? null) !== $index) {
                return;
            }
            $id = $this->preparedLocalGroupUpdateIds[$key]->get((string)$slot);
            yield $id => $this->preparedLocalGroupUpdates[$key]->get($id)[1];
        }
    }

    /**
     * @param BrowserDeliveryTarget $target Exact socket accepting the owner's update verdict
     * @param int $generation Currently confirmed generation
     * @param string $group Full name sent to the owner
     * @param string $operationId Original pending update
     * @param array<string, string> $params Parameters admitted by the owner
     * @return ConnectionOrderResult Exact disposition after testing and consuming the original basis
     */
    public function applyPreparedLocalGroupUpdate(
        BrowserDeliveryTarget $target, int $generation, string $group, string $operationId, array $params,
    ): ConnectionOrderResult {
        $key = $target->acceptKey;
        $update = ($this->preparedLocalGroupUpdates[$key] ?? null)?->get($operationId)[1] ?? null;
        if ($update?->target !== $target || $update->generation !== $generation || $update->group !== $group) {
            return ConnectionOrderResult::Stale;
        }
        $this->revokeLocalGroupUpdate($target, $operationId);
        if (!$update->authority->isCurrent()) {
            return ConnectionOrderResult::Stale;
        }
        $subscription = $this->groups[$key][$group] ?? null;
        if ($subscription === null) {
            return ConnectionOrderResult::Absent;
        }
        $this->mergeGroupParams($key, $group, $subscription, $params);
        return ConnectionOrderResult::Applied;
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $group Admitted group name
     * @return ?int Generation stored with the admitted membership
     */
    public function groupMembershipGeneration(string $acceptKey, string $group): ?int
    {
        $subscription = $this->groups[$acceptKey][$group] ?? null;
        return $subscription !== null && $this->isCurrentGroupSubscription($acceptKey, $group, $subscription)
            ? $subscription->membershipGeneration : null;
    }

    /**
     * Merges new params into an existing group subscription.
     *
     * @param string $acceptKey Client accept key
     * @param string $group Group identifier
     * @param array<string, mixed> $params Params to merge on top of the current ones
     * @throws GroupSubscriptionNotFoundException If the group is not currently subscribed
     */
    public function updateGroupSubscription(string $acceptKey, string $group, array $params): void
    {
        if ($acceptKey === '') {
            return;
        }
        $subscription = $this->groups[$acceptKey][$group] ?? null;
        if ($subscription === null) {
            throw new GroupSubscriptionNotFoundException($acceptKey, $group);
        }

        $this->mergeGroupParams($acceptKey, $group, $subscription, $params);
    }

    /**
     * @param string $acceptKey Client accept key
     * @param string $group Existing full group name
     * @param GroupSubscription $subscription Exact current record
     * @param array<string, mixed> $params Params to merge on top of the current ones
     */
    private function mergeGroupParams(string $acceptKey, string $group, GroupSubscription $subscription, array $params): void
    {
        $revision = ++$this->subscriptionSequence;
        $updated = $subscription->withMergedParams($params, $revision);
        $this->groups[$acceptKey][$group] = $updated;
        $this->groupRevisions[$acceptKey] = $revision;
        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound !== null && $bound['group'] === $group && $bound['subscription'] === $subscription) {
            $this->pageScopedGroups[$acceptKey]['subscription'] = $updated;
        }
    }

    /**
     * An absent name lookup may keep its ordinary refusal only while this set is unchanged.
     * A later join never inherits the authority of a lookup that found no original membership.
     *
     * @param string $acceptKey Original connection
     * @return ?int Group lookup revision, absent for an empty set
     */
    public function groupSubscriptionRevision(string $acceptKey): ?int
    {
        return $this->groupRevisions[$acceptKey] ?? null;
    }

    /**
     * @param string $acceptKey Original connection
     * @param string $group Exact name or absent lookup prefix
     * @param bool $prefix Whether descendant names also invalidate the observation
     * @param ?int $membershipGeneration Generation established for the operation
     * @return GroupOperationBasis Shared observation for the current name and identity lifetime
     */
    public function groupOperationBasis(string $acceptKey, string $group, bool $prefix, ?int $membershipGeneration): GroupOperationBasis
    {
        $observations = &$this->groupOperationNames;
        if ($prefix) {
            $observations = &$this->groupOperationPrefixes;
        }
        $generation = $membershipGeneration ?? self::UNCONFIRMED_GROUP_GENERATION;
        $basis = ($observations[$acceptKey][$generation][$group] ?? null)?->get();
        if ($basis === null) {
            $basis = new GroupOperationBasis(WeakReference::create($this), $acceptKey, $group, $prefix, $membershipGeneration);
            $observations[$acceptKey][$generation][$group] = WeakReference::create($basis);
        }
        return $basis;
    }

    /**
     * @param GroupOperationBasis $basis Captured local observation
     * @return bool Whether this exact observation still occupies its name slot
     */
    public function isCurrentGroupOperationBasis(GroupOperationBasis $basis): bool
    {
        $cutoff = $this->groupMembershipCutoffs[$basis->acceptKey] ?? null;
        if ($cutoff !== null && $basis->membershipGeneration !== null && $basis->membershipGeneration <= $cutoff) {
            return false;
        }
        $generation = $basis->membershipGeneration ?? self::UNCONFIRMED_GROUP_GENERATION;
        return ($basis->prefix ? ($this->groupOperationPrefixes[$basis->acceptKey][$generation][$basis->group] ?? null)
            : ($this->groupOperationNames[$basis->acceptKey][$generation][$basis->group] ?? null))?->get() === $basis;
    }

    /** @param GroupOperationBasis $basis Last observer retiring; a newer observation keeps its own slot */
    public function releaseGroupOperationBasis(GroupOperationBasis $basis): void
    {
        $observations = &$this->groupOperationNames;
        if ($basis->prefix) {
            $observations = &$this->groupOperationPrefixes;
        }
        $generation = $basis->membershipGeneration ?? self::UNCONFIRMED_GROUP_GENERATION;
        if (($observations[$basis->acceptKey][$generation][$basis->group] ?? null)?->get() === $basis) {
            unset($observations[$basis->acceptKey][$generation][$basis->group]);
            if ($observations[$basis->acceptKey][$generation] === []) {
                unset($observations[$basis->acceptKey][$generation]);
            }
            if ($observations[$basis->acceptKey] === []) {
                unset($observations[$basis->acceptKey]);
            }
        }
    }

    /**
     * Resolves which group this connection holds under a name the client wrote.
     *
     * The client names a group of "my" entity WITHOUT the entity - the server built the full
     * name at the join out of the identity behind the socket ({@see GroupAddressSource}) - so a
     * later frame about that membership arrives naming its head. Matching it back is a read of
     * what this connection actually holds rather than a second build of the name: rebuilding
     * would ask the identity seam again, and an identity that changed in between would name a
     * membership this connection never had.
     *
     * @param string $acceptKey Client accept key
     * @param string $group Group name as the client wrote it
     * @return ?string Full group name this connection holds, or null when it holds none
     */
    public function groupSubscriptionName(string $acceptKey, string $group): ?string
    {
        $walk = $this->groupNameCandidates($acceptKey, $group);
        foreach ($walk as $_) {
        }

        return $walk->getReturn();
    }

    /**
     * @param string $acceptKey Connection whose own memberships are being searched
     * @param string $group Name written by the browser
     * @return Generator<int, void, void, ?string> Bounded original-membership visits returning the first live full name
     */
    public function groupNameCandidates(string $acceptKey, string $group): Generator
    {
        return $this->walkGroupNames(
            ($this->groupNameIndexes[$acceptKey] ?? new SignalHoldIndex())->candidates(),
            $acceptKey,
            $group,
            $this->subscriptionSequence,
            $this->groupNameSlots[$acceptKey][$group] ?? null,
        );
    }

    /**
     * Removes a group subscription, dropping the client entry when it becomes empty.
     *
     * @param string $acceptKey Client accept key
     * @param string $group Group identifier
     */
    public function unsubscribeFromGroup(string $acceptKey, string $group): void
    {
        if ($acceptKey === '') {
            return;
        }
        if (!isset($this->groups[$acceptKey][$group])) {
            return;
        }

        $this->invalidateGroupOperationBases($acceptKey, $group);
        $this->removeGroupMembership($acceptKey, $group);
    }

    /**
     * @param string $acceptKey Connection that holds this membership
     * @param string $group Name of an existing membership
     * @param bool $logicalChange Whether this removal still changes the eligible group set
     */
    private function removeGroupMembership(string $acceptKey, string $group, bool $logicalChange = true): void
    {
        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound !== null && $bound['group'] === $group && $bound['subscription'] === $this->groups[$acceptKey][$group]) {
            unset($this->pageScopedGroups[$acceptKey]);
        }
        if (isset($this->groups[$acceptKey][$group]->translations)) {
            $this->groups[$acceptKey][$group]->target->getClient()?->wakeTranslationWriter();
        }
        $slot = $this->groupNameSlots[$acceptKey][$group];
        $this->groupNameIndexes[$acceptKey]->remove($slot);
        unset($this->groupNameSlots[$acceptKey][$group], $this->groupNames[$acceptKey][$slot],
            $this->groupGenerations[$acceptKey][$group], $this->groups[$acceptKey][$group]);
        if ($logicalChange) {
            $this->groupRevisions[$acceptKey] = ++$this->subscriptionSequence;
        }
        if ($this->groups[$acceptKey] === []) {
            $this->retireGroupMemberships($acceptKey, keepRevision: !$logicalChange);
        }
    }

    /**
     * Removes every group subscription of a client and nothing else.
     *
     * The person behind a connection changing ends every group membership it held
     * (HIL-1284); the page subscription, table windows, facet requests, focus and
     * delivery marks belong to the page and stay, so this is not {@see unsubscribeFromAll()}.
     * Generation-scoped leave ends all observations of the retired identities, including absent names.
     *
     * @param string $acceptKey Client accept key
     * @param ?int $throughMembershipGeneration Largest generation to remove, or null for connection cleanup
     */
    public function unsubscribeFromAllGroups(string $acceptKey, ?int $throughMembershipGeneration = null): void
    {
        if ($acceptKey === '') {
            return;
        }
        if ($throughMembershipGeneration !== null) {
            if (isset($this->groupMembershipCutoffs[$acceptKey])
                && $throughMembershipGeneration <= $this->groupMembershipCutoffs[$acceptKey]) {
                return;
            }
            $this->groupMembershipCutoffs[$acceptKey] = $throughMembershipGeneration;
            foreach ($this->groups[$acceptKey] ?? [] as $group => $subscription) {
                if ($subscription->membershipGeneration <= $throughMembershipGeneration) {
                    $this->removeGroupMembership($acceptKey, $group);
                }
            }
            $this->retireGroupOperationGenerations($this->groupOperationNames, $acceptKey, $throughMembershipGeneration);
            $this->retireGroupOperationGenerations($this->groupOperationPrefixes, $acceptKey, $throughMembershipGeneration);
            $this->retireLocalGroupJoinsThrough($acceptKey, $throughMembershipGeneration);
            foreach ($this->localGroupUpdateCandidates($acceptKey) as $id => $update) {
                if ($update->generation <= $throughMembershipGeneration) {
                    $this->revokeLocalGroupUpdate($update->target, $id);
                }
            }
            return;
        }

        if (isset($this->preparedLocalGroupUpdateIndexes[$acceptKey])) {
            RtNativeRetirement::retireIndex($this->preparedLocalGroupUpdateIndexes[$acceptKey]);
            unset($this->preparedLocalGroupUpdateIndexes[$acceptKey], $this->preparedLocalGroupUpdates[$acceptKey],
                $this->preparedLocalGroupUpdateIds[$acceptKey]);
        }
        unset($this->groupMembershipCutoffs[$acceptKey], $this->localGroupGenerations[$acceptKey]);
        if (isset($this->preparedLocalGroupJoins[$acceptKey])) {
            $this->cleanup->retire($this->preparedLocalGroupJoins[$acceptKey]);
            unset($this->preparedLocalGroupJoins[$acceptKey]);
        }
        if (isset($this->groupOperationNames[$acceptKey])) {
            $this->cleanup->retire($this->groupOperationNames[$acceptKey]);
        }
        if (isset($this->groupOperationPrefixes[$acceptKey])) {
            $this->cleanup->retire($this->groupOperationPrefixes[$acceptKey]);
        }
        unset($this->groupOperationNames[$acceptKey], $this->groupOperationPrefixes[$acceptKey]);
        $this->retireGroupMemberships($acceptKey);
        unset($this->groupRevisions[$acceptKey]);
    }

    /**
     * @param string $acceptKey Exact original connection key
     * @param int $throughGeneration Largest generation covered by the retirement
     */
    public function retireLocalGroupJoinsThrough(string $acceptKey, int $throughGeneration): void
    {
        foreach ($this->preparedLocalGroupJoins[$acceptKey] ?? [] as $generation => $joins) {
            if ($generation <= $throughGeneration) {
                $this->cleanup->retire($joins);
                unset($this->preparedLocalGroupJoins[$acceptKey][$generation]);
            }
        }
        if (($this->preparedLocalGroupJoins[$acceptKey] ?? null) === []) {
            unset($this->preparedLocalGroupJoins[$acceptKey]);
        }
    }

    /**
     * Removes all page and group subscriptions for a client.
     *
     * @param string $acceptKey Client accept key
     */
    public function unsubscribeFromAll(string $acceptKey): void
    {
        $this->forgetNodePage($acceptKey);
        $this->forgetPageState($acceptKey);
        // A live local address ends at the physical close. The terminal signal still retires legacy mirrors.
        if (($this->localGroupGenerations[$acceptKey][0] ?? null)?->getClient() === null) {
            $this->unsubscribeFromAllGroups($acceptKey);
        }
    }

    /**
     * Records that a connection's page could not be delivered, and answers whether to say so.
     *
     * A test-and-set rather than a setter with a reader beside it: the answer has to be the
     * state BEFORE this call, and two calls would leave room for the second flush of the same
     * tick to read the flag this one had not written yet. While a paying answer is in flight, the
     * first failure marks the flight once and answers true so an error frame can be queued behind
     * the paying frame; further failures during the same flight answer false, and the paying
     * frame's exit leaves the debt standing because that page was assembled before the failure.
     *
     * @param string $acceptKey Client accept key
     * @param ?PageAnswerAttempt $openingAttempt Answer whose companion error would announce a new debt
     * @return bool Whether this connection is owed the error frame for this failure
     */
    public function markPageDeliveryFailure(string $acceptKey, ?PageAnswerAttempt $openingAttempt = null): bool
    {
        if (isset($this->pageDeliveryFailurePayers[$acceptKey])) {
            if (isset($this->pageDeliveryFailureRemarks[$acceptKey])) {
                return false;
            }

            $this->pageDeliveryFailureRemarks[$acceptKey] = true;

            return true;
        }
        if ($acceptKey === '' || isset($this->pageDeliveryFailures[$acceptKey])) {
            return false;
        }

        $this->pageDeliveryFailures[$acceptKey] = $openingAttempt === null ? false : WeakReference::create($openingAttempt);

        return true;
    }

    /**
     * Opens a debt at IPC exit or takes over the first notification dropped with this answer.
     *
     * @param string $acceptKey Client accept key of the admitted registration
     * @param ?PageAnswerAttempt $attempt Answer whose encoding failed, absent for a standalone response
     * @return bool Whether to report this encoding refusal to the connection
     */
    public function markPageEncodingFailure(string $acceptKey, ?PageAnswerAttempt $attempt): bool
    {
        $debt = $this->pageDeliveryFailures[$acceptKey] ?? null;
        if ($acceptKey === '' || ($debt !== null && !($attempt !== null && $debt instanceof WeakReference && $debt->get() === $attempt))) {
            return false;
        }

        $this->pageDeliveryFailures[$acceptKey] = true;

        return true;
    }

    /**
     * Reads whether the subscription is owed a whole page, without reserving or paying it.
     *
     * A debt being paid still reads as owed: until the paying main frame leaves the worker, the
     * connection does not have its page.
     *
     * @param string $acceptKey Client accept key
     * @return bool Whether the page is owed whole, standing or being paid
     */
    public function hasPageDeliveryFailure(string $acceptKey): bool
    {
        return isset($this->pageDeliveryFailures[$acceptKey]);
    }

    /**
     * Drops the page debt at once, standing or being paid, and answers whether there was one.
     *
     * Not a payment but the end of the debt itself — the connection starts its page over. A later
     * exit or loss of the attempt that was paying it changes nothing.
     *
     * @param string $acceptKey Client accept key
     * @return bool Whether the page was owed whole, standing or being paid
     */
    public function clearPageDeliveryFailure(string $acceptKey): bool
    {
        if (!isset($this->pageDeliveryFailures[$acceptKey])) {
            return false;
        }

        unset($this->pageDeliveryFailures[$acceptKey], $this->pageDeliveryFailurePayers[$acceptKey],
            $this->pageDeliveryFailureRemarks[$acceptKey]);

        return true;
    }

    /**
     * Hands the connection's page debt to the attempt whose whole page or move was accepted into the queue.
     *
     * A connection that owes nothing gets no debt from it. A debt another attempt was paying passes
     * to this one, with any failure seen meanwhile: this page is assembled after it.
     *
     * @param PageAnswerAttempt $attempt Attempt whose main frame was accepted
     */
    public function payPageDeliveryFailure(PageAnswerAttempt $attempt): void
    {
        $acceptKey = $attempt->acceptKey;
        if (!isset($this->pageDeliveryFailures[$acceptKey])
            || ($this->pageDeliveryFailurePayers[$acceptKey] ?? null) === $attempt) {
            return;
        }

        $this->pageDeliveryFailurePayers[$acceptKey] = $attempt;
        unset($this->pageDeliveryFailureRemarks[$acceptKey]);
    }

    /**
     * Lets an already queued whole page pay a debt that an earlier frame opened at exit.
     *
     * @param PageAnswerAttempt $attempt Admitted whole page about to leave
     */
    public function payUnclaimedExitFailure(PageAnswerAttempt $attempt): void
    {
        $acceptKey = $attempt->acceptKey;
        if (($this->pageDeliveryFailures[$acceptKey] ?? null) === true && !isset($this->pageDeliveryFailurePayers[$acceptKey])) {
            $this->payPageDeliveryFailure($attempt);
        }
    }

    /**
     * Settles a debt this standalone response could cover once its frame leaves.
     *
     * @param string $acceptKey Connection that received the whole page
     * @param bool $unclaimedWhenQueued Whether the response was queued with debt outside a paying attempt
     */
    public function settleStandalonePageDelivery(string $acceptKey, bool $unclaimedWhenQueued): void
    {
        if (!isset($this->pageDeliveryFailurePayers[$acceptKey])
            && ($unclaimedWhenQueued || ($this->pageDeliveryFailures[$acceptKey] ?? null) === true)) {
            $this->clearPageDeliveryFailure($acceptKey);
        }
    }

    /**
     * Pays the debt once the attempt's main frame has left the worker.
     *
     * The debt ends, unless the page failed again while this frame waited — then it stands. A frame
     * of an attempt that no longer pays the debt changes nothing.
     *
     * @param PageAnswerAttempt $attempt Attempt whose main frame left the worker
     */
    public function settlePageDeliveryFailure(PageAnswerAttempt $attempt): void
    {
        $acceptKey = $attempt->acceptKey;
        if (($this->pageDeliveryFailurePayers[$acceptKey] ?? null) !== $attempt) {
            return;
        }

        unset($this->pageDeliveryFailurePayers[$acceptKey]);
        if (isset($this->pageDeliveryFailureRemarks[$acceptKey])) {
            unset($this->pageDeliveryFailureRemarks[$acceptKey]);
            $this->pageDeliveryFailures[$acceptKey] = false;

            return;
        }
        unset($this->pageDeliveryFailures[$acceptKey]);
    }

    /**
     * Leaves the debt standing again when the attempt's main frame did not leave the worker.
     *
     * A frame of an attempt that no longer pays the debt changes nothing.
     *
     * @param PageAnswerAttempt $attempt Attempt whose main frame did not leave
     */
    public function restorePageDeliveryFailure(PageAnswerAttempt $attempt): void
    {
        $acceptKey = $attempt->acceptKey;
        if (($this->pageDeliveryFailurePayers[$acceptKey] ?? null) !== $attempt) {
            return;
        }

        unset($this->pageDeliveryFailurePayers[$acceptKey], $this->pageDeliveryFailureRemarks[$acceptKey]);
    }

    /**
     * @param string $acceptKey Client accept key
     * @return ?PageAnswerAttempt Attempt whose main frame is paying the page debt, or null when none is in flight
     */
    public function pageDeliveryFailurePayer(string $acceptKey): ?PageAnswerAttempt
    {
        return $this->pageDeliveryFailurePayers[$acceptKey] ?? null;
    }

    /**
     * Binds the DB row an open page is about, or clears it when the page names none.
     *
     * An empty accept key is ignored, the way a page subscription for one is.
     *
     * @param string $acceptKey Client accept key
     * @param ?PageResource $resource Row the answer named, or null when the page names none
     */
    public function bindPageResource(string $acceptKey, ?PageResource $resource): void
    {
        if ($acceptKey === '') {
            return;
        }
        if ($resource === null) {
            unset($this->pageResources[$acceptKey]);

            return;
        }

        $this->pageResources[$acceptKey] = $resource;
    }

    /**
     * Returns the DB row an open page is about, or null when the page names none.
     *
     * @param string $acceptKey Client accept key
     * @return ?PageResource Bound row, or null when this connection's page names none
     */
    public function pageResource(string $acceptKey): ?PageResource
    {
        return $this->pageResources[$acceptKey] ?? null;
    }

    /**
     * Drops the DB row bound to a connection's open page.
     *
     * @param string $acceptKey Client accept key
     */
    public function clearPageResource(string $acceptKey): void
    {
        unset($this->pageResources[$acceptKey]);
    }

    /**
     * Records that one window is owed whole, and answers whether this call set the debt.
     *
     * A test-and-set: true when this call set the debt, false when it already stood or the accept
     * key is empty. The freeze reads the answer to decide whether to say the window froze and
     * whether to write the line — nothing else.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key of the window
     * @return bool Whether this call set the debt
     */
    public function oweTableWindow(string $acceptKey, string $tableKey): bool
    {
        if ($acceptKey === '' || isset($this->tableWindowDebts[$acceptKey][$tableKey])) {
            return false;
        }

        $this->tableWindowDebts[$acceptKey][$tableKey] = true;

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
        return isset($this->tableWindowDebts[$acceptKey][$tableKey]);
    }

    /**
     * Clears one window's debt once a built window is on its way to the tab, or the window is gone.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key of the window
     * @return bool Whether the debt was standing
     */
    public function clearTableWindowDebt(string $acceptKey, string $tableKey): bool
    {
        if (!isset($this->tableWindowDebts[$acceptKey][$tableKey])) {
            return false;
        }

        unset($this->tableWindowDebts[$acceptKey][$tableKey]);
        if ($this->tableWindowDebts[$acceptKey] === []) {
            unset($this->tableWindowDebts[$acceptKey]);
        }

        return true;
    }

    /**
     * Stores or replaces a connection's viewport for one table.
     *
     * @param string $acceptKey Client accept key
     * @param TableViewportSubscription $viewport Table viewport descriptor
     */
    public function setTableViewport(string $acceptKey, TableViewportSubscription $viewport): void
    {
        if ($acceptKey === '') {
            return;
        }

        $this->tableViewports[$acceptKey][$viewport->tableKey] = $viewport;
    }

    /**
     * Returns a connection's viewport for one table, or null when not set.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return ?TableViewportSubscription Stored viewport or null
     */
    public function getTableViewport(string $acceptKey, string $tableKey): ?TableViewportSubscription
    {
        return $this->tableViewports[$acceptKey][$tableKey] ?? null;
    }

    /**
     * Returns all table viewports held by a connection, keyed by table key.
     *
     * @param string $acceptKey Client accept key
     * @return array<string, TableViewportSubscription> Viewports keyed by table key
     */
    public function getTableViewports(string $acceptKey): array
    {
        return $this->tableViewports[$acceptKey] ?? [];
    }

    /**
     * Removes a connection's viewport for one table.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     */
    public function forgetTableViewport(string $acceptKey, string $tableKey): void
    {
        unset($this->tableViewports[$acceptKey][$tableKey]);
        if (($this->tableViewports[$acceptKey] ?? null) === []) {
            unset($this->tableViewports[$acceptKey]);
        }
        $this->forgetTableFacets($acceptKey, $tableKey);
        $this->clearTableFocus($acceptKey, $tableKey);
        $this->clearTableWindowDebt($acceptKey, $tableKey);
    }

    /**
     * Stores or replaces the options a connection asked counts beside, for one table's filters.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key the options are for
     * @param array<string, list<int|float|string|bool>> $facets Options to count, by filter key
     */
    public function setTableFacets(string $acceptKey, string $tableKey, array $facets): void
    {
        if ($acceptKey === '') {
            return;
        }

        $this->tableFacetRequests[$acceptKey][$tableKey] = $facets;
    }

    /**
     * Returns the options a connection asked counts beside for one table, empty when it asked for none.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return array<string, list<int|float|string|bool>> Options to count, by filter key
     */
    public function getTableFacets(string $acceptKey, string $tableKey): array
    {
        return $this->tableFacetRequests[$acceptKey][$tableKey] ?? [];
    }

    /**
     * Removes the options a connection asked counts beside for one table.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     */
    public function forgetTableFacets(string $acceptKey, string $tableKey): void
    {
        unset($this->tableFacetRequests[$acceptKey][$tableKey]);
        if (($this->tableFacetRequests[$acceptKey] ?? null) === []) {
            unset($this->tableFacetRequests[$acceptKey]);
        }
    }

    /**
     * Stores or replaces the row a connection holds in focus for one table, for an open dialog.
     *
     * One row per table per connection: a dialog opens over one row, and a second focus on the same
     * table is a second dialog, which replaces the first.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key the row belongs to
     * @param string $rowKey Row the connection holds in focus
     */
    public function setTableFocus(string $acceptKey, string $tableKey, string $rowKey): void
    {
        if ($acceptKey === '') {
            return;
        }

        $this->tableFocus[$acceptKey][$tableKey] = $rowKey;
    }

    /**
     * Returns the row a connection holds in focus for one table, or null when it holds none.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     * @return ?string Row the connection holds in focus, or null when it holds none for this table
     */
    public function getTableFocus(string $acceptKey, string $tableKey): ?string
    {
        return $this->tableFocus[$acceptKey][$tableKey] ?? null;
    }

    /**
     * Releases the row a connection held in focus for one table.
     *
     * @param string $acceptKey Client accept key
     * @param string $tableKey Table key
     */
    public function clearTableFocus(string $acceptKey, string $tableKey): void
    {
        unset($this->tableFocus[$acceptKey][$tableKey]);
        if (($this->tableFocus[$acceptKey] ?? null) === []) {
            unset($this->tableFocus[$acceptKey]);
        }
    }

    /**
     * Accept keys currently subscribed to a page, optionally filtered by one route param.
     *
     * @param string $page Page identifier to match subscriptions against
     * @param ?string $paramKey Route param key to filter on, or null for no filter
     * @param ?string $paramValue Expected route param value (compared as string), or null for no filter
     * @return list<string> Accept keys subscribed to the page
     */
    public function getAcceptKeysForPage(string $page, ?string $paramKey = null, ?string $paramValue = null): array
    {
        $keys = [];
        foreach ($this->pages as $acceptKey => $subscription) {
            if ($subscription->page !== $page) {
                continue;
            }
            if ($paramKey === null || $paramValue === null) {
                $keys[] = $acceptKey;
                continue;
            }
            if ($subscription->paramEquals($paramKey, $paramValue)) {
                $keys[] = $acceptKey;
            }
        }

        return $keys;
    }

    /**
     * Page subscriptions mirrored here, in browser-config shape.
     *
     * @return array<string, array{page: string, params: array<string, string>}> Subscriptions keyed by accept key
     */
    public function getPageSubscriptions(): array
    {
        $subscriptions = [];
        foreach ($this->pages as $acceptKey => $subscription) {
            if ($acceptKey === '' || $subscription->page === '') {
                continue;
            }

            $subscriptions[$acceptKey] = [
                SignalPayloadConstants::SUBSCRIPTION_PAGE_KEY => $subscription->page,
                SignalPayloadConstants::SUBSCRIPTION_PARAMS_KEY => $subscription->stringParams(),
            ];
        }

        return $subscriptions;
    }

    /**
     * A copy-on-write snapshot of immutable records for a source master's bounded recovery walk.
     * The registry remains the only live owner; callers must recheck each record before use.
     *
     * @return array<string, PageSubscription> Subscription records keyed by accept key
     */
    public function pageSubscriptionRecords(): array
    {
        return $this->pages;
    }

    /** @return int Last admitted page registration incarnation */
    public function pageSubscriptionWatermark(): int
    {
        return $this->subscriptionSequence;
    }

    /**
     * @param string $acceptKey Connection of one original pending request
     * @param int $through Last admission visible when the stop was reported
     * @return ?PageSubscription Original registration if it has not changed since that report
     */
    public function pageSubscriptionThrough(string $acceptKey, int $through): ?PageSubscription
    {
        $generation = $this->pageGenerations[$acceptKey] ?? null;

        return $generation !== null && $generation <= $through ? $this->pages[$acceptKey] : null;
    }

    /**
     * @param string $agentType Serving agent type
     * @param ?string $agentIndex Serving agent index, or null for an unindexed agent
     * @return list<string> Accept keys whose page is bound to that agent
     */
    public function acceptKeysServedBy(string $agentType, ?string $agentIndex): array
    {
        $acceptKeys = [];
        foreach ($this->pages as $acceptKey => $subscription) {
            if ($subscription->agentType === $agentType && $subscription->agentIndex === $agentIndex) {
                $acceptKeys[] = $acceptKey;
            }
        }

        return $acceptKeys;
    }

    /**
     * @return list<string> Unique accept keys from page and group subscriptions
     */
    public function getSubscribedAcceptKeys(): array
    {
        return array_values(array_unique(array_merge(
            array_keys($this->pages),
            array_keys($this->groups),
        )));
    }

    /**
     * @return list<string> Accept keys holding any page subscription
     */
    public function pageAcceptKeys(): array
    {
        return array_keys($this->pages);
    }

    /**
     * @param string $group Group identifier
     * @return list<string> Accept keys subscribed to the group
     */
    public function acceptKeysForGroup(string $group): array
    {
        $keys = [];
        foreach ($this->groups as $acceptKey => $groups) {
            $subscription = $groups[$group] ?? null;
            if ($subscription !== null && $this->isCurrentGroupSubscription((string)$acceptKey, $group, $subscription)) {
                $keys[] = $acceptKey;
            }
        }

        return $keys;
    }

    /**
     * Captures the scalar connection tail and incarnation cutoff before first advancement.
     * New joins never extend the cohort, and equal params never revive an old membership.
     *
     * @param string $group Group to match
     * @return Generator<string, ?GroupSubscription> Original key and still-current membership, or null
     */
    public function groupSubscriptionCandidates(string $group): Generator
    {
        return $this->walkGroupSubscriptions($this->groupConnectionIndex->candidates(), $group, $this->subscriptionSequence);
    }

    /**
     * Capture both bounds before the first step. A repeat join can reuse a slot but gets a fresh creation sequence.
     *
     * @param BrowserDeliveryTarget $target Original socket
     * @param int $generation Confirmed connection generation
     * @return Generator<int|string, ?GroupSubscription> Full name and original join, or a skipped position
     */
    public function translatedGroupCandidates(BrowserDeliveryTarget $target, int $generation): Generator
    {
        return $this->walkTranslatedGroups(
            ($this->groupNameIndexes[$target->acceptKey] ?? new SignalHoldIndex())->candidates(),
            $this->subscriptionSequence, $target, $generation,
        );
    }

    /**
     * @param BrowserDeliveryTarget $target Exact recipient of the answer
     * @param string $group Full group name admitted by the original join
     * @param int $generation Identity of the connection at admission
     * @param string $groupOperationId Exact join order that paid the wait
     * @return ?GroupSubscription Captured authority of the answer, absent once the original record is gone
     */
    public function confirmedGroupSubscription(
        BrowserDeliveryTarget $target, string $group, int $generation, string $groupOperationId,
    ): ?GroupSubscription {
        $subscription = $this->groups[$target->acceptKey][$group] ?? null;
        return $subscription?->target === $target && $subscription->membershipGeneration === $generation
            && $subscription->groupOperationId === $groupOperationId && $this->isCurrentGroupSubscription($target->acceptKey, $group, $subscription)
            ? $subscription : null;
    }

    /**
     * @param string $acceptKey Original subscribed connection
     * @param string $group Original full group name
     * @param GroupSubscription $subscription Captured immutable membership
     * @return bool Whether this exact membership still authorizes delivery
     */
    public function isCurrentGroupSubscription(string $acceptKey, string $group, GroupSubscription $subscription): bool
    {
        $cutoff = $this->groupMembershipCutoffs[$acceptKey] ?? null;
        if (($this->groups[$acceptKey][$group] ?? null) !== $subscription
            || ($cutoff !== null && $subscription->membershipGeneration <= $cutoff)
            || ($subscription->target !== null && $subscription->target->getClient() === null)) {
            return false;
        }
        if ($subscription->pageScope !== null) {
            $page = $this->pages[$acceptKey] ?? null;
            return $page?->page === $subscription->pageScope && $page->openingToken() === $subscription->pageOpeningId;
        }

        return true;
    }

    /**
     * Captures scalar page positions and their incarnation cutoff before first advancement.
     * Changed subscriptions yield no recipient; departed slots can be skipped without payloads.
     *
     * @return Generator<string, ?PageSubscription> Original key and still-current page, or null
     */
    public function pageSubscriptionCandidates(): Generator
    {
        return $this->walkPageSubscriptions($this->pageIndex->candidates(), $this->subscriptionSequence);
    }

    /**
     * Retires membership storage without revoking independent operations already prepared on this connection.
     *
     * @param string $acceptKey Connection whose membership indices are no longer needed
     * @param bool $keepRevision Whether this release follows a published logical cutoff
     */
    private function retireGroupMemberships(string $acceptKey, bool $keepRevision = false): void
    {
        $slot = $this->groupConnectionSlots[$acceptKey] ?? null;
        if ($slot === null) {
            return;
        }
        $index = $this->groupNameIndexes[$acceptKey];
        $memberships = [
            $this->groups[$acceptKey],
            $this->groupNameSlots[$acceptKey],
            $this->groupNames[$acceptKey],
            $this->groupGenerations[$acceptKey],
        ];
        $this->groupConnectionIndex->remove($slot);
        unset($this->groups[$acceptKey], $this->groupConnectionSlots[$acceptKey], $this->groupConnections[$slot],
            $this->groupNameIndexes[$acceptKey], $this->groupNameSlots[$acceptKey], $this->groupNames[$acceptKey],
            $this->groupGenerations[$acceptKey], $this->pageScopedGroups[$acceptKey]);
        if (!$keepRevision) {
            unset($this->groupRevisions[$acceptKey]);
        }
        $this->cleanup->retire($memberships);
        $this->cleanup->schedule(self::releaseGroupNameIndex($index));
    }

    /**
     * @param string $acceptKey Connection whose membership changed
     * @param string $group Changed full name
     */
    private function invalidateGroupOperationBases(string $acceptKey, string $group): void
    {
        foreach ($this->localGroupUpdateCandidates($acceptKey) as $id => $update) {
            if ($update->group === $group) {
                $this->revokeLocalGroupUpdate($update->target, $id);
            }
        }
        foreach (array_keys($this->groupOperationNames[$acceptKey] ?? []) as $generation) {
            unset($this->groupOperationNames[$acceptKey][$generation][$group]);
            if ($this->groupOperationNames[$acceptKey][$generation] === []) {
                unset($this->groupOperationNames[$acceptKey][$generation]);
            }
        }
        if (($this->groupOperationNames[$acceptKey] ?? null) === []) {
            unset($this->groupOperationNames[$acceptKey]);
        }
        foreach (array_keys($this->groupOperationPrefixes[$acceptKey] ?? []) as $generation) {
            $prefix = $group;
            while (true) {
                unset($this->groupOperationPrefixes[$acceptKey][$generation][$prefix]);
                $separator = strrpos($prefix, ':');
                if ($separator === false) {
                    break;
                }
                $prefix = substr($prefix, 0, $separator);
            }
            if ($this->groupOperationPrefixes[$acceptKey][$generation] === []) {
                unset($this->groupOperationPrefixes[$acceptKey][$generation]);
            }
        }
        if (($this->groupOperationPrefixes[$acceptKey] ?? null) === []) {
            unset($this->groupOperationPrefixes[$acceptKey]);
        }
    }

    /**
     * @param array<string, array<int|string, array<string, WeakReference<GroupOperationBasis>>>> $observations Exact or prefix index
     * @param string $acceptKey Connection whose identity changed
     * @param int $through Highest generation retired by the change
     */
    private function retireGroupOperationGenerations(array &$observations, string $acceptKey, int $through): void
    {
        foreach ($observations[$acceptKey] ?? [] as $generation => $names) {
            if ($generation === self::UNCONFIRMED_GROUP_GENERATION || $generation <= $through) {
                unset($observations[$acceptKey][$generation]);
                $this->cleanup->retire($names);
            }
        }
        if (($observations[$acceptKey] ?? null) === []) {
            unset($observations[$acceptKey]);
        }
    }

    /** @param string $acceptKey Exact connection whose page state ends before any physical release */
    private function forgetPageState(string $acceptKey): void
    {
        $this->forgetServingPage($acceptKey);
        unset($this->pageScopedGroupAdmissions[$acceptKey]);
        $this->forgetPageScopedGroup($acceptKey);
        $slot = $this->pageSlots[$acceptKey] ?? null;
        if ($slot !== null) {
            $this->pageIndex->remove($slot);
            unset($this->pageSlots[$acceptKey], $this->pageConnections[$slot], $this->pageGenerations[$acceptKey]);
        }
        ($this->pages[$acceptKey] ?? null)?->markProbeOpeningHeld(false);
        $retired = [
            $this->pages[$acceptKey] ?? null,
            $this->tableViewports[$acceptKey] ?? [],
            $this->tableFacetRequests[$acceptKey] ?? [],
            $this->tableFocus[$acceptKey] ?? [],
            $this->pageResources[$acceptKey] ?? null,
            $this->tableWindowDebts[$acceptKey] ?? [],
        ];
        unset($this->pages[$acceptKey], $this->tableViewports[$acceptKey], $this->tableFacetRequests[$acceptKey],
            $this->tableFocus[$acceptKey], $this->pageDeliveryFailures[$acceptKey], $this->pageDeliveryFailurePayers[$acceptKey],
            $this->pageDeliveryFailureRemarks[$acceptKey], $this->pageResources[$acceptKey], $this->tableWindowDebts[$acceptKey]);
        $this->cleanup->retire($retired);
    }

    /**
     * Releases the page-scoped group membership held for a connection if its exact incarnation is still live.
     *
     * @param string $acceptKey Connection whose page-scoped membership is ending
     */
    private function forgetPageScopedGroup(string $acceptKey): void
    {
        $bound = $this->pageScopedGroups[$acceptKey] ?? null;
        if ($bound === null) {
            return;
        }
        unset($this->pageScopedGroups[$acceptKey]);
        if (($this->groups[$acceptKey][$bound['group']] ?? null) === $bound['subscription']) {
            $this->unsubscribeFromGroup($acceptKey, $bound['group']);
        }
    }

    /** @param string $acceptKey Subscription whose node-addressed incarnation ended */
    private function forgetNodePage(string $acceptKey): void
    {
        $nodeId = $this->pageNodes[$acceptKey] ?? null;
        if ($nodeId === null) {
            return;
        }
        $slot = $this->nodePageSlots[$acceptKey];
        $this->pagesByNode[$nodeId]->remove($slot);
        if ($this->pagesByNode[$nodeId]->isEmpty()) {
            unset($this->pagesByNode[$nodeId]);
        }
        unset($this->nodePageConnections[$slot], $this->nodePageSlots[$acceptKey], $this->pageNodes[$acceptKey]);
    }

    /** @param string $acceptKey Subscription whose membership in an effective address ended */
    private function forgetServingPage(string $acceptKey): void
    {
        if (!isset($this->servingPageSlots[$acceptKey])) {
            return;
        }
        [$addressSlot, $slot] = $this->servingPageSlots[$acceptKey];
        unset($this->servingPageSlots[$acceptKey], $this->servingPageConnections[$slot]);
        $this->pagesByServingAgent[$addressSlot]->remove($slot);
        if ($this->pagesByServingAgent[$addressSlot]->isEmpty()) {
            $address = $this->servingPageAddresses[$addressSlot];
            $this->servingPageAddressIndex->remove($addressSlot);
            unset($this->pagesByServingAgent[$addressSlot], $this->servingPageAddresses[$addressSlot],
                $this->servingPageAddressSlots[serialize([$address->type, $address->index])]);
        }
    }

    /**
     * @param Generator<int, int> $slots Original finite outer-roster positions
     * @param string $group Group to match
     * @param int $cutoff Last allowed immutable membership incarnation
     * @return Generator<string, ?GroupSubscription> Still-present original connections in insertion order
     */
    private function walkGroupSubscriptions(Generator $slots, string $group, int $cutoff): Generator
    {
        foreach ($slots as $slot) {
            $acceptKey = $this->groupConnections[$slot];
            $subscription = $this->groups[$acceptKey][$group] ?? null;
            $revision = $subscription?->paramsRevision ?? $this->groupGenerations[$acceptKey][$group] ?? null;
            yield $acceptKey => $revision !== null && $revision <= $cutoff && $subscription !== null
                && $this->isCurrentGroupSubscription($acceptKey, $group, $subscription) ? $subscription : null;
        }
    }

    /**
     * @param Generator<int, int> $slots Original positions of this socket alone
     * @param int $through Last eligible join, independent of later parameter edits
     * @param BrowserDeliveryTarget $target Exact local socket
     * @param int $generation Confirmed identity generation
     * @return Generator<int|string, ?GroupSubscription> One step per visited position, including skips
     */
    private function walkTranslatedGroups(Generator $slots, int $through, BrowserDeliveryTarget $target, int $generation): Generator
    {
        $key = $target->acceptKey;
        foreach ($slots as $slot) {
            $name = $this->groupNames[$key][$slot] ?? null;
            $entry = $name === null ? null : ($this->groups[$key][$name] ?? null);
            if ($entry?->translations !== null && $this->groupGenerations[$key][$name] <= $through
                && $this->confirmedGroupSubscription($target, $name, $generation, $entry->groupOperationId) === $entry) {
                yield $name => $entry;
            } else {
                yield;
            }
        }
    }

    /**
     * @param Generator<int, int> $slots Original scalar membership insertion positions
     * @param string $acceptKey Original connection
     * @param string $group Name written by the browser
     * @param int $cutoff Last allowed membership or parameter revision
     * @param ?int $exactSlot Original exact name position, absent when it was not joined
     * @return Generator<int, void, void, ?string> First still-current matching full name, or null
     */
    private function walkGroupNames(Generator $slots, string $acceptKey, string $group, int $cutoff, ?int $exactSlot): Generator
    {
        yield;
        $exact = $this->groups[$acceptKey][$group] ?? null;
        if ($exact !== null && $exactSlot !== null && ($this->groupNameSlots[$acceptKey][$group] ?? null) === $exactSlot
            && ($exact->paramsRevision ?? $this->groupGenerations[$acceptKey][$group]) <= $cutoff
            && $this->isCurrentGroupSubscription($acceptKey, $group, $exact)) {
            return $group;
        }
        $prefix = $group . ':';
        foreach ($slots as $slot) {
            $name = $this->groupNames[$acceptKey][$slot] ?? null;
            if ($name !== null && str_starts_with($name, $prefix)) {
                $subscription = $this->groups[$acceptKey][$name];
                if (($subscription->paramsRevision ?? $this->groupGenerations[$acceptKey][$name]) <= $cutoff
                    && $this->isCurrentGroupSubscription($acceptKey, $name, $subscription)) {
                    return $name;
                }
            }
            yield;
        }
        return null;
    }

    /**
     * @param Generator<int, int> $slots Original scalar page insertion positions
     * @param int $cutoff Last allowed immutable page incarnation
     * @return Generator<string, ?PageSubscription> Still-present original connections in insertion order
     */
    private function walkPageSubscriptions(Generator $slots, int $cutoff): Generator
    {
        foreach ($slots as $slot) {
            $acceptKey = $this->pageConnections[$slot];
            yield $acceptKey => $this->pageGenerations[$acceptKey] <= $cutoff ? $this->pages[$acceptKey] : null;
        }
    }

    /**
     * @param SignalHoldIndex $index Detached scalar membership positions, no longer authorizing joins
     * @return Generator<int, void> Effect-free admission followed by one logarithmic node removal per step
     */
    private static function releaseGroupNameIndex(SignalHoldIndex $index): Generator
    {
        yield;
        foreach ($index->candidates() as $slot) {
            $index->remove($slot);
            yield;
        }
    }
}
