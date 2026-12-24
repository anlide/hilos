# Signal Routing

Signals flow: **source → SignalRouter → daemon → worker → agent**.

## Routing principle

Route by **sender**, not by destination. The router is declarative — it maps source + type → agent type.

For project page subscription routing, keep the page-to-agent ownership in
each page class `SUBSCRIPTION_AGENT_TYPE`. `SignalRouter` reads the computed
`Hilos::getPageRoutes()` registry through the project facade hook; project
routers should not maintain a duplicate page routing list in config. See
[app-topology.md](../app-topology.md).

For WebSocket actions, keep action ownership in each page class `ACTIONS`.
`SignalRouter` reads `Hilos::getActionAgentRoutes()` through the project
facade hook at dispatch time. Worker page routers should import
`Hilos::getPageActionRoutes()` for `action -> page` dispatch and use
`HilosPageFactory` with the project facade class to parse action payloads from
`Hilos::getActionDtoRoutes()`. WebSocket client allowlists should read the same
page-action registry.

For page-dispatched non-action signals, keep ownership in each page class
`SIGNALS`. `SignalRouter` resolves the owning agent through
`Hilos::getPageSignalAgentRoutes()` and its project facade hook, while worker
page routers import `Hilos::getPageSignalRoutes()` for page dispatch.
Named agent-signal routes may declare inner payload DTO classes; worker dispatch
parses them through `HilosPageFactory::createPageSignalPayloadDTO()` inside
`PageSignalRouter::dispatchAgentSignal()` before `onSignalAgent()`.

For direct agent-to-agent signals, keep ownership in each agent class
`AGENT_SIGNALS` and register the agent class in `Hilos::AGENTS`. `SignalRouter`
reads `Hilos::getAgentSignalRoutes()` at dispatch time. When topology declares
an inner payload DTO, `WorkerManager` calls
`SignalRouter::createAgentSignalPayloadDTO()` before the agent handler runs.

For WebSocket group subscriptions, keep per-group ownership in each group class
`SUBSCRIPTION_AGENT_TYPE` and register the group in `Hilos::GROUPS`.
`SignalRouter` reads `Hilos::getGroupRoutes()` through the project facade hook;
project routers should not maintain a duplicate group routing list in config. See
[app-topology.md](../app-topology.md).

## Service-signal defaults (in SignalRouter subclass)

Project routers declare daemon/WebSocket service-signal ownership through
protected default hooks. Override `hilosClass()` so framework routing can read
project topology.

```php
protected function hilosClass(): string
{
    return Hilos::class;
}

protected function getDefaultPageSubscriptionAgentType(): ?string
{
    return AgentType::CHAT;
}

protected function getDefaultWebSocketLifecycleAgentType(): ?string
{
    return AgentType::CHAT;
}

protected function getDefaultDaemonCronAgentType(): ?string
{
    return AgentType::CHAT;
}

protected function getDefaultSystemBootstrapAgentTypes(): array
{
    return [
        AgentType::CHAT,
        AgentType::LIBRARY,
        // ...agents started on INITIAL_AGENTS_START
    ];
}
```

`getDefaultSystemBootstrapAgentTypes()` defines which agents are started when
daemon delivers `DAEMON/SYSTEM` bootstrap signals such as `INITIAL_AGENTS_START`.
It is not a blanket "all agents listen to all system signals" rule. Indexed agents
such as bots should be started by project worker-server hooks, not included here
unless the project explicitly wants that.

Do not duplicate page subscription ownership, group subscription ownership,
page actions, page-owned signals, or agent-owned agent signals in project router
code. Those routes come from page, group, and agent classes through the active
project Hilos facade.

## Signal flow

1. Agent calls `Hilos::$sr->queueSignal(...)` — signal queued in router
2. After source announcements in the guarded master phase,
   `DaemonManager::dispatchSignals()` delegates bounded portions to `SignalDispatcher`
3. Router resolves destinations (agent type + optional index)
4. Daemon sends `DaemonAgentMessageDTO` to appropriate worker via `WorkerServer`
5. Worker parses topology-declared inner payload DTOs when present, then
   delivers the signal to the agent or page router and calls the correct
   `onSignal*()` method

Topology parsing happens on the worker before handlers:

- `ACTION` → `HilosPageFactory::createActionPayloadDTO()` → `onAction()`
- page-routed `AGENT_SIGNAL` → `HilosPageFactory::createPageSignalPayloadDTO()`
  → page `onSignalAgent()` only; the serving agent's handler is not called for
  a name declared by the page.
- agent-owned `AGENT_SIGNAL` → `SignalRouter::createAgentSignalPayloadDTO()`
  → agent `onSignalAgent()`

Routing-only entries skip parsing and pass the incoming payload through.

On the master, `SignalDispatcher` owns admission, effect FIFO, prefixes/cohorts,
retained traversal and cleanup. `DaemonManager` supplies the typed
`SignalDispatchHost` operations for preparation, receipt/page checks, completion
and physical delivery. Its protected `createSignalDispatcher()` factory returns
an inert owner; native/source bindings are attached separately. The guarded
[master phase](../architecture/daemon-lifecycle.md#main-loop-each-iteration)
retains the existing scheduling order and budget.

Internal delivery and source/stream continuations carry their original
`SignalDispatch` explicitly (C); a nullable origin of `null` opens an independent
root. `dispatchSourceWork()` and effect factories receive the created C and call
the internal execution body with it, rather than reentering a public root.
Nested effects join the FIFO with their original prefix and causal cohort;
there is no ambient current dispatch to borrow after a yield. A staged snapshot
retains its own C and receipt. A later external `readAll()` opens a new root,
and destructor settlement uses `null`. Synchronous placement/start/stop/revoke
callbacks receive a per-call lifecycle sink bound to C; deferred reports use
their independent registered sink, and deferred streamed-write callbacks receive
`null`. Waiting records do not retain the per-call sink or startup C.

The third argument of `onSignalAgent()` names the SENDER in full, in the form
`source[/type][#index]` - unlike the other `onSignal*()` handles, which receive
the kind of source. That is what lets a handler keep state per sender.

## WebSocket → agent

WS frame arrives → server parses → queues signal in `Hilos::$sr` with source `WS` → dispatched to agent.
For `ACTION` frames, the framework router reads the page-owned action registry
at dispatch time. Projects should not keep a generic `WEBSOCKET/ACTION =>
AgentType::*` fallback when action ownership can be derived from pages.

For page-owned non-action frames such as `FRAME_BINARY`, the framework router
reads the page signal registry at dispatch time before service-signal default hooks.
A project that declares `HilosFeature::UPLOADS` is the exception: its
`FRAME_BINARY` goes to the uploads agent whatever page is open, and a page
routing it beside the feature is refused at start
([architecture/uploads.md](../architecture/uploads.md)).

The master tells the agent serving a page when its connection leaves. On
`connection_close`, alongside the ordinary lifecycle delivery, it sends the close to
the bound instance of a per-instance page, or to the page's agent type otherwise
(`SignalRouter::pageServingAgent()`), before dropping the subscription record. It skips
the extra delivery when the ordinary route already addressed that same type and index.
For a remote opening with a recorded address, the socket master publishes one
`releasePage` order on explicit unsubscribe or before a fresh `page_subscribe`
replaces its token. The same page and parameters can be opened with a fresh
token. The order stays in the socket master's topic until the matching
applied record arrives or the publisher process ends. Its effect follows the
original worker connection as described under
[Exact page release](../architecture/transport.md#the-node-session).
For a local opening, a move to another agent releases the previous agent
before routing the new subscribe. A move between pages of the same local
agent is handled inside that agent's worker.

`connection_liveness` (HIL-1566) goes the way `connection_close` does: a `WEBSOCKET`
service signal routed by type alone to `getDefaultWebSocketLifecycleAgentType()`, whose
agent must own the connections collection because it writes the connection's
`probablyOffline` flag with `setProbablyOffline()` and is refused by the row's own write
check otherwise. The master raises it when a socket goes silent past its probably-offline
span, when it is heard from again, and to repeat a transition the owner missed
([event-loop.md](../architecture/event-loop.md#browser-socket-liveness)). A browser cannot
send it: neither the connection nor its state is the browser's to choose, so a frame
naming that type is an unknown frame and is refused like any other. A connection already
gone is nothing to do; a late transition never brings a row back.

## Agent → agent

```php
$this->sendToAgent('moderate_bot_request', $data);
// → AGENT_SIGNAL type → topology registry → target agent
```

## Throttle verdict routes

A throttled action's verdict returns to the agent whose worker parked it. For
an agent action that is the action host itself; for a page action it is the
page's `SUBSCRIPTION_AGENT_TYPE`. The parking agent class declares its own
`THROTTLE_VERDICT_SIGNAL` and owns that name in `AGENT_SIGNALS` with the exact
`ThrottleVerdictSignalData` DTO. If it is registered `INDEXED`, the signal
declaration names `agentIndex` with `AgentSignalConfigKey::INDEX_FIELD` so the
answer reaches the same parking instance. A signal name still belongs to one
agent only.

`AbstractAgent::THROTTLE_VERDICT_SIGNAL` defaults to
`HILOS_AUTH_THROTTLE_VERDICT`, which remains the route of the ordinary auth
library. Status overrides its signal name with `STATUS_THROTTLE_VERDICT`; it
does not also declare the auth verdict signal. `PageSignalRouter` receives the
parking agent's declared name, and `ThrottleVerdictRoute` resolves the check's
`agentType` through the active project facade. `TopologyValidator` checks the
per-agent name, exact DTO, route owner and indexed field. An unknown or invalid
route is diagnosed; it does not fall back to the users library or fabricate an
allowed verdict. This is a specific throttle reverse route, not a new generic
signal-routing mechanism. See
[Auth Throttle](../architecture/auth-throttle.md#each-parking-agent-owns-its-verdict-signal)
for the dispatch and outage-grace behavior.

## Account operation steps

Each erasure participant owns its own agent signal. The framework participants
declare `HILOS_USER_ACCOUNT_OPERATION_STEP`,
`HILOS_USERS_LIBRARY_ACCOUNT_OPERATION_STEP`,
`HILOS_DATA_EXPORT_ACCOUNT_OPERATION_STEP`,
`HILOS_LEGAL_ACCOUNT_OPERATION_STEP`, `HILOS_MAIL_ACCOUNT_OPERATION_STEP`,
`HILOS_SMS_ACCOUNT_OPERATION_STEP` and `HILOS_PUSH_ACCOUNT_OPERATION_STEP`;
Chat declares `CHAT_ACCOUNT_OPERATION_STEP`. A participant names its signal in
`AGENT_SIGNALS` with the exact `AccountOperationAskSignalData` DTO.
`AbstractAgent::ACCOUNT_OPERATION_SIGNAL` defaults to the empty string, which
means the agent is not an account-operation participant.

The ask carries `{operationId, stage, assignmentId, ownerIndex}`. The
`ownerIndex` is the assignment's `AccountOperationOwnerAddress::$ownerIndex`;
it is null for an unindexed owner. An indexed participant declares
`AgentSignalConfigKey::INDEX_FIELD => 'ownerIndex'`, so the step reaches the
owner named by that assignment.

Every participant answers on `HILOS_ACCOUNT_OPERATION_ANSWER`, which the
sessions holder owns in `AGENT_SIGNALS` with
`AccountOperationAnswerSignalData`. Its payload carries
`{operationId, stage, assignmentId, answer, refusedUserId, refusedTable}`;
`answer` is `done`, `uncaptured`, `waits`, `final_refused`, `refused` or
`failed`. Only `final_refused` carries the safe refusal fields. The answer is a
correlated notice; the participant's durable result remains the evidence of
completion.

A prepared merge uses the same step and answer DTOs. The holder checks the
original operation, assignment, immutable stage, canonical transport sender and
exact saved owner-bound proof. The sender is `SignalSource::describe()` of the
agent source (`agent/type#index`, or the unindexed form); the result owner uses
`AccountOperationOwnerAddress::agentId()` (`type:index`), a different encoding of
the same identity. Inline holder work passes that same sender judgment.
Only an original preparing project expectation may answer during current go,
through HIL-1998's `AccountMergeProjectStep::isCarriedAssignment()` gate. Delivery
keeps its original assignment id, stage, owner and payload and starts only after
the saved give. Old personal prepare/release frames gain no stage exception;
foreign, unproved or closed-operation answers advance nothing.

The private source-to-survivor copy has its own inherited personal-agent route:
`HILOS_USER_ACCOUNT_MERGE_HANDOVER`, declared by `AbstractUserAgent` with exact
`AccountMergeHandoverSignalData` and
`AgentSignalConfigKey::INDEX_FIELD => 'ownerIndex'`. It carries exactly
`{operationId, stage, assignmentId, ownerIndex, handover}`, where `handover` is
`{copy, admission}`. The outer assignment is the survivor's receive; the typed
copy names the distinct source give and the admission retains its original birth
revisions. After give commits or replays, only its canonical source sends the
saved copy directly to the canonical survivor. The recipient checks that sender
and the immutable give/receive coordinates before entering saved-first receipt.
The holder neither reads nor stores hand-over secrets; generic ask/answer and
declarative router logic are unchanged. Saved receipt replay after cleanup or
end does not hydrate old memory. Receipt proves the survivor's Receiving step,
not delivery of a frame or completion of the operation.

The protected holder merge entries drive this live exchange; HIL-1999 connected
the administrator and `account:merge` callers to it. A missing owner or step
signal leaves its durable duty open. The queue lasts one handler; explicit
drive of the same id can recover ready work after a lost frame, with at most
one saved give replay before receipt. Answers do not start a resend loop. The
shared first/hourly holder pass and owner-start resume continue open duties
from DB. [Binance scenario 61](../architecture/account-operations.md#recovery)
exercises lost asks, ordinary sender startup after worker death, hot FULL
import and one old hand-over after restore. PHP integration exercises two
separate deliveries through the survivor handler after completion and saved
give replay on the scheduled pass of an already-running holder. See
[The Prepared Merge Coordinator](../architecture/account-operations.md#the-prepared-merge-coordinator)
and [The Prepared Source-To-Survivor Handover](../architecture/account-operations.md#the-prepared-source-to-survivor-handover).

An erasure participant's start runs the ready assignments addressed to it through
the same handler, in the worker, with the frame the coordinator would have sent and
without a frame to itself; the answer goes to the holder as for any ask
([The erasure recovery](../architecture/account-operations.md#current-implementation)).

`TopologyValidator` checks that each non-empty participant signal is declared
by that agent type alone, uses the exact ask DTO and, for indexed agents,
indexes by `ownerIndex`. It also rejects a registered
`AccountErasureProjectOwner` with no step signal: otherwise the census could
owe work that the coordinator cannot address.

## Indexed agent signals

Multi-instance agents (one process per entity, keyed by `agentIndex`) can be
targeted declaratively without overriding `getDestinations()`.

Declare `AgentSignalConfigKey::INDEX_FIELD` on the receiving agent class:

```php
use Hilos\Core\Agent\Config\AgentSignalConfigKey;

final class BotAgent extends AbstractAgent
{
    public const array AGENT_SIGNALS = [
        ChatSignalConstants::BOT_MESSAGE,               // singleton route, routing-only
        ChatSignalConstants::BOT_AGENT_START => [       // indexed route with DTO
            AgentSignalConfigKey::INDEX_FIELD => 'botId',
            AgentSignalConfigKey::DTO => BotAgentSignalData::class,
        ],
    ];
}
```

At dispatch time `SignalRouter::getAgentDestinations()` reads the field name
from `Hilos::getAgentSignalIndexFields()` and extracts the value from the inner
payload's `toArray()`. Accepted types: positive `int` (converted to string) or
non-empty `string`. Any other value — absent field, `0`, empty string, `null` —
produces no destination and logs a warning.

The inner DTO's `toArray()` must expose the declared field name. See
[dto-convention.md](dto-convention.md) for the requirement.

Do **not** override `SignalRouter::getDestinations()` for indexed routing when
`INDEX_FIELD` covers the case. Reserve overrides for routing patterns that the
topology registry cannot express at all.

## Node-addressed agent signals

A node-scoped agent (`AgentScope::NODE`) runs a replica on every node, and the
placement lookup answers "here" for all of them — so a sender that wants one
particular node has nothing to address. Declare
`AgentSignalConfigKey::NODE_FIELD` on the receiving agent class to let the
signal carry the id of the node hosting the addressee:

```php
use Hilos\Core\Agent\Config\AgentSignalConfigKey;

final class MyNodeLocalAgent extends AbstractAgent
{
    public const array AGENT_SIGNALS = [
        MySignalConstants::NODE_LOCAL_SIGNAL => [
            AgentSignalConfigKey::NODE_FIELD => 'nodeId',
            AgentSignalConfigKey::DTO => MyNodeLocalSignalData::class,
        ],
    ];
}
```

`SignalRouter::getAgentDestinations()` reads the named field from the inner
payload's `toArray()`. A non-empty id naming another node becomes a
`RemoteAgentDestination` the daemon forwards over the peer channel; an id equal
to this node's own, an empty id, and an absent field all stay the
`AgentDestination` they are without the declaration. The placement lookup is not
consulted for a named node — it is the one case where the sender knows the
answer and the lookup does not.

Off a cluster the single node publishes itself under the `standalone` id
(`HilosClusterNode::STANDALONE_NODE_ID`). This is where the key parts ways with
`INDEX_FIELD`, which logs and drops the signal on an empty value: an absent
index is a sender that forgot, an absent node id is a sender that means "here".

The declarations compose — a signal may name both a node and an agent index,
and the index travels with it to the node that hosts the instance.

## Per-instance page subscriptions

A page is normally served by the agent of a TYPE. A page that is the surface of ONE
entity — a chat room, a person's profile — can declare that its subscription belongs to
the agent of that one instance instead:

```php
use Hilos\Core\Page\Config\PageAgentIndexKey;
use Hilos\Core\Page\Config\PageAgentIndexSource;

final class ChatRoomPage extends AbstractPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::CHAT_ROOM;

    public const array SUBSCRIPTION_AGENT_INDEX = [
        PageAgentIndexKey::SOURCE => PageAgentIndexSource::PARAM,
        PageAgentIndexKey::PARAM => 'chatId',
        PageAgentIndexKey::FALLBACK_AGENT_TYPE => AgentType::CHAT,
    ];
}
```

For an indexed agent, `PARAM` — the address of the page names it, and the index
travels as a subscription param. `SESSION_USER` serves the person behind the
connection and sends a guest to the unindexed fallback for an access refusal.
`SESSION_USER_OR_GUEST` serves a public page with the same account address, and
the unindexed fallback serves the guest. Both sources use the identity seam
shared with the access guards (`BrowserContext::connectionIdentity()`). The
master reads the connection's runtime row.

`NODE_PARAM` names a node instead of an indexed instance. The page's
`SUBSCRIPTION_AGENT_TYPE` must be a `NODE`-scoped agent, with a registered
non-`NODE` fallback. The master reads the parameter from the subscription and
uses its in-memory membership registry: its own id addresses its local replica;
an online peer id addresses that peer's replica directly, bypassing placement;
an absent, unknown or offline id goes to the fallback agent. Off-cluster only
the standalone node id names a replica.

**The address is resolved on `page_subscribe` and remembered on the subscription
record.** For `NODE_PARAM`, the socket master re-resolves the serving address
when the named node leaves or returns. If the address changes, it rebinds the
record and asks the current tab to subscribe again. Later
`page_update_subscription`, `table_viewport` and `action` frames use the stored
route. A parameter update keeps the opening token. The remote release address
records the node, process start and full agent id at peer numbering. A granted
identity relay updates the release address first and updates the serving
address when the socket master admits the worker's independent grant, as
described under [Relaying an identity handoff](../architecture/transport.md#the-node-session).
The release identifies the original accept key, page and opening token.

The value form matches an indexed agent signal's: positive `int` or non-empty `string`.
Anything else — no such param, an empty value, a guest on a "my" page — is not an error:
the subscription goes to the `FALLBACK_AGENT_TYPE` the page declared, and that agent
answers the client the ordinary way, 401 included. **The master never answers a client
itself and forms no application errors.** Whether the row behind an index exists is not
checked either — the ordinary `DB_EXISTS` guards ask that inside the agent.

Consequences worth knowing before declaring one:

- **Replacement.** Navigation is a single `page_subscribe` that atomically replaces the
  previous subscription. The departure delivery described under
  [WebSocket → agent](#websocket--agent) applies to the bound instance too.
- **Update.** `page_update_subscription` is a param change INSIDE the same page. An
  update that would change the index value is refused with a log line and leaves the
  subscription untouched: another instance is another page, and a page change arrives as
  a subscribe.
- **Action.** An action on a per-instance page is addressed by the caller's live
  subscription to the page that owns it. No subscription, no destination — acting on a
  page one is not subscribed to never meant anything.
- **Disconnect.** The same [departure delivery](#websocket--agent) reaches the bound
  instance before the connection's subscription records are dropped.
- **Rename.** An instance whose address is read from a changeable column of its row
  (a product's slug) may be renamed while a tab is open on it, or a tab may open the
  address it had before. The agent of the previous address answers the subscription
  with `page_moved` and releases the connection. It sends the frame through its own
  signal source, and the viewer count is gathered again by the agent of the new
  address: the browser's next `page_subscribe` carries the new index value, so the
  master routes it to that agent as to any other subscribe. Example: the product
  "Morning meadow" becomes "Summer meadow"; the tab on `/product/morning-meadow`
  is sent to `/product/summer-meadow`, and the agent of "Summer meadow" serves it.
  The frame is described in
  [wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01).
- **Move on sign-in and sign-out.** For both session sources, the master detects
  the identity change on the confirmed connection row and releases the
  previous owner. The new owner receives `page_access_reassess` and can send a
  full answer before it has a local subscription mirror. The browser stays on
  the same page. On sign-out the unindexed fallback takes over, returning 401
  for `SESSION_USER` or serving the guest page for `SESSION_USER_OR_GUEST`.
- **Waiting for an identity.** For either session source, a tracked delivery
  waits up to 500 ms at the master for a confirmed connection row. If the row
  is still missing or unconfirmed at the deadline, the master ends the attempt
  with a delivery refusal.
- **Node membership.** When the named node leaves or returns and the serving
  address changes, the socket master releases the previous owner, binds the new
  address, and sends `page_resubscribe` to that exact socket with the page and
  the full accepted params from the registration, including the node parameter
  and any accepted filters. The tab sends an ordinary `page_subscribe` with its
  current table windows. The selected owner answers with one complete
  `page_response`. Once the new opening takes over, server-side delivery drops
  late ordinary responses tagged with the previous attempt's `deliveryId`.
  See [NODE serving address changes](../architecture/browser-source-fanout.md#a-changed-node-serving-address).

`TopologyValidator` requires a param for `PARAM` and `NODE_PARAM` and a
registered `FALLBACK_AGENT_TYPE` for every indexed route. Both session sources
require a registered, indexed non-`NODE` `SUBSCRIPTION_AGENT_TYPE` and an
unindexed non-`NODE` fallback. `SESSION_USER` requires an access level other
than `PUBLIC`. `SESSION_USER_OR_GUEST` requires `PUBLIC`.
For `NODE_PARAM`, it also requires a registered `NODE`-scoped owner and a
registered fallback with a different scope.
`PARAM` and `SESSION_USER` cannot address a `NODE`-scoped
`SUBSCRIPTION_AGENT_TYPE` — an instance index would create an additional
local replica rather than select a node; a node replica is addressed with
`NODE_PARAM`:
`PAGES[{page}] class {pageClass} SUBSCRIPTION_AGENT_INDEX with source param cannot address NODE-scoped SUBSCRIPTION_AGENT_TYPE {agentType}; use source node_param`,
and `PAGES[{page}] class {pageClass} SUBSCRIPTION_AGENT_INDEX with source session_user cannot address NODE-scoped SUBSCRIPTION_AGENT_TYPE {agentType}; use source node_param`.
An indexed `SUBSCRIPTION_AGENT_TYPE` that leaves `SUBSCRIPTION_AGENT_INDEX` empty is refused:
`PAGES[{page}] class {pageClass} SUBSCRIPTION_AGENT_INDEX is required for indexed SUBSCRIPTION_AGENT_TYPE {agentType}`.
A group whose `SUBSCRIPTION_AGENT_TYPE` is an indexed agent is refused:
`GROUPS[{group}] class {groupClass} SUBSCRIPTION_AGENT_TYPE {agentType} cannot use an indexed agent: group subscriptions carry no agentIndex`.

Groups (`GROUPS`) stay on the agent type: there is no per-instance group surface yet.
An indexed owner is refused because a group subscription carries no agent index.

## Out of scope for topology DTO routing

Do not add topology inner-payload DTO declarations for:

- Type-wide page signal routes such as `FRAME_BINARY => []`
- Framework WebSocket lifecycle signals
- DB/RT sync broadcasts
- Outbound server→client WebSocket signals

See [app-topology.md](../app-topology.md) for the full out-of-scope list.

## Sync signals (DB/RT)

DB/RT changes are broadcast to ALL workers simultaneously (not routed to a specific agent).
Each worker's `onSignalDbSync*` / `onSignalRtSync*` is called for all listening agents.
