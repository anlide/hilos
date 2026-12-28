# App Topology Registry

Read this before adding or changing project pages, agents, page subscription
routing, page/agent signal routing, registered tables, browser-only tables, or
page-table browser bindings.

## Core Rule

Declare application topology in the project `Hilos` facade registry and
page/agent-owned constants. Do not rebuild local page, agent, route, or table
lists in page factories, browser contexts, signal routers, worker managers, or
table contexts when they can read the project registry.

## Registry

- `Hilos::PAGES` registers page classes keyed by each page class `::PAGE`
  value.
- `Hilos::GROUPS` registers group classes keyed by each group class `::GROUP`
  value.
- `Hilos::AGENTS` registers agent runtime bindings keyed by each worker class
  `::AGENT_TYPE` value. Each entry declares `AgentRegistryKey::WORKER`,
  `AgentRegistryKey::DAEMON`, optionally `AgentRegistryKey::INDEXED` (a sharded
  pool keyed by `agentIndex`), and the two placement axes
  `AgentRegistryKey::SCOPE` (`AgentScope::CLUSTER` | `AgentScope::NODE`, how
  many instances exist) and `AgentRegistryKey::PLACEMENT`
  (`AgentPlacement::LEADER` | `AgentPlacement::POLICY`, who picks the node).
  Both default to today's cluster singleton — `CLUSTER` and `LEADER` — so an
  entry that declares neither keeps its behavior. `NODE` combines with neither
  `INDEXED` (a sharded pool needs an index) nor `PLACEMENT` (a replica runs on
  every node, so no node is picked). `TopologyAgentFactory` creates worker and
  daemon instances from this registry. An agent that owns
  `protected-mode:open`, `test:protected-mode:open`, or `maintenance:disable`
  initiates protected mode and must be one cluster-wide instance: neither
  `NODE` scope nor `INDEXED` is allowed.
- `Hilos::SHARED_DB_OWNERS` selects an exact closed DB writer state: each value
  is a dense, unique, sorted, nonempty list of outstanding implementing HIL
  keys for that collection. The catalog fixes its full creator/changing-class
  vector, widths, operations and required partition proofs; remove the entry
  when no leaf remains. This is not an owner/debt receipt. RT keeps a separate
  shape: `Hilos::SHARED_RT_OWNERS` records classes under
  `SharedOwnersKey::OWNERS` and the RT debt under `SharedOwnersKey::DEBT`.
  See [architecture/truth-source.md](architecture/truth-source.md), *What The
  Start Refuses*.
- Each page class declares its page subscription owner in
  `PageClass::SUBSCRIPTION_AGENT_TYPE`. `Hilos::getPageRoutes()` computes the
  page-to-agent routing map from `Hilos::PAGES` and those page-level constants.
  `SignalRouter` resolves page subscription signals from that computed registry
  through the active project Hilos facade; project routers should not rebuild
  the page-to-agent list in config.
- A page whose surface belongs to ONE entity may additionally declare
  `PageClass::SUBSCRIPTION_AGENT_INDEX`, and is then served by the agent of that
  instance rather than by the agent of a type. The declaration names where the index
  comes from (`PageAgentIndexKey::SOURCE` — a subscription param or the connection's
  user), the param when there is one, and the `FALLBACK_AGENT_TYPE` that takes the
  subscription when no instance can be determined. `Hilos::getPageAgentIndexRoutes()`
  computes the per-instance map; the master resolves the address once, on subscribe, and
  every later signal of that subscription is addressed off the subscription record. An
  empty declaration — the default — means the page routes by type exactly as before when
  its owner does not require an index. An indexed owner that leaves the declaration empty
  is refused at startup. See
  [signals/routing.md](signals/routing.md) for the full behavior and its consequences.
- Each group class declares its group subscription owner in
  `GroupClass::SUBSCRIPTION_AGENT_TYPE`. `Hilos::getGroupRoutes()` computes the
  group-to-agent routing map from `Hilos::GROUPS` and those group-level constants.
  `SignalRouter` resolves group subscription signals from that computed registry
  through the active project Hilos facade; project routers should not rebuild
  the group-to-agent list in config. An indexed owner is refused at startup, because
  a group subscription carries no agent index.
- Each page class declares WebSocket actions it owns in `PageClass::ACTIONS` as
  `action name => ActionPayloadDTO class`. `Hilos::getPageActionRoutes()`
  computes `action -> page`, `Hilos::getActionDtoRoutes()` computes
  `action -> payload DTO class`, and `Hilos::getActionAgentRoutes()` derives
  `action -> agent` through the owning page's `SUBSCRIPTION_AGENT_TYPE`.
  Signal routers, worker page routers, and WebSocket client action allowlists
  should read these computed registries instead of owning duplicate action lists.
  `HilosPageFactory` resolves page instances and parses action payloads from the
  same registry; projects should not add a local page factory when
  `HilosPageFactory` can read the project facade.
- Each page class declares non-action page-dispatched signals in
  `PageClass::SIGNALS`. `Hilos::getPageSignalRoutes()` computes
  `signal type/name -> page` routes for `PageSignalRouter`.
  Named routes may use a list of signal name strings (routing only) or a map
  of `signal name => SignalDataInterface` class (routing plus inner payload
  DTO). `Hilos::getPageSignalDtoRoutes()` computes
  `signal type/name -> inner payload DTO class` for map-style entries.
  `SignalRouter` derives the matching `signal type/name -> agent` routes
  through `Hilos::getPageSignalAgentRoutes()` and `SUBSCRIPTION_AGENT_TYPE`.
- Each agent class declares directly handled agent-to-agent signal names in
  `AgentClass::AGENT_SIGNALS`. `Hilos::getAgentSignalRoutes()` computes
  `agent signal name -> agent` routes. Named entries may be list-style strings
  (routing only), map-style `signal name => SignalDataInterface` class (routing
  plus inner payload DTO), or indexed config arrays with
  `AgentSignalConfigKey::INDEX_FIELD` and optional `AgentSignalConfigKey::DTO`.
  `Hilos::getAgentSignalDtoRoutes()` computes
  `agent signal name -> inner payload DTO class` for map-style and indexed
  entries. `SignalRouter::createAgentSignalPayloadDTO()` parses agent-owned
  signals before dispatch; `PageSignalRouter` uses
  `HilosPageFactory::createPageSignalPayloadDTO()` for page-routed agent
  signals.
- A throttled action's verdict route is declared by the agent whose worker
  parks it. That is the action host for an agent action, or the page's
  `SUBSCRIPTION_AGENT_TYPE` for a page action. Its worker class sets
  `THROTTLE_VERDICT_SIGNAL` and declares that exact name in `AGENT_SIGNALS`
  with `ThrottleVerdictSignalData`; an indexed parking agent also declares
  `AgentSignalConfigKey::INDEX_FIELD => 'agentIndex'`. Each name still maps to
  one agent. `AbstractAgent` defaults to `HILOS_AUTH_THROTTLE_VERDICT`, which
  remains on the ordinary auth library; `StatusAgent` uses its own
  `STATUS_THROTTLE_VERDICT` and does not duplicate the auth route. Startup
  validates the reverse declaration. See
  [signals/routing.md](signals/routing.md#throttle-verdict-routes) and
  [auth-throttle.md](architecture/auth-throttle.md#each-parking-agent-owns-its-verdict-signal).
- `Hilos::TABLES` registers server table definition classes keyed by table
  name.
- `Hilos::BROWSER_TABLES` registers browser-only table config classes keyed by
  each table class `::TABLE` value.
- A page may declare **no** browser subscription at all, and most do not: leave
  `BROWSER[BrowserConfigKey::SIGNAL]` unnamed and the page simply has no browser
  data (`AbstractPage::BROWSER` defaults to none — the About, Terms, Privacy and
  License pages are all in this state). That is a state with a name of its own:
  the resolved config carries `signalName === null`. Naming something that is
  not a signal is the other thing entirely, and is refused as a broken
  declaration rather than read as "no subscription"; see
  [page-access-control.md](architecture/page-access-control.md).
- `Hilos::PAGE_TABLES` declares which registered table or browser-only table is
  used by each page, including browser table params. Page classes must not put
  table bindings in `BROWSER[BrowserConfigKey::TABLES]`.
- A framework page may name framework browser lists it reads in
  `AbstractPage::REQUIRED_LISTS`; a project registering such a page registers each
  list in `Hilos::BROWSER_LISTS` under its `::LIST` and binds it in
  `Hilos::PAGE_LISTS` (the list carries its binding as `::BINDING`). Every
  framework profile page inherits `HilosProfileIdentitiesBrowserList` from
  `AbstractHilosProfileSectionPage::REQUIRED_LISTS`: it selects the subscribing
  connection by accept key from the `connections` source, then joins that
  person's identity and passkey credential rows by user id.
- `Hilos::UPLOAD_TARGETS` names the upload targets of a project that declares
  `HilosFeature::UPLOADS` ([architecture/uploads.md](architecture/uploads.md)).
- `Hilos::DATABASE_GUARANTEES` states what the project's database promises every
  node — both `DatabaseGuarantee` cases, on every project; a daemon refuses to
  start without them. See *Database Guarantees* below.

`Hilos::validateTopology()` runs before layer initialization and checks the
registry for missing classes, mismatched keys, duplicate signal ownership,
unknown page/table references, missing page subscription owners, and page-local
table bindings that should live in `Hilos::PAGE_TABLES`, and a framework page
whose `REQUIRED_LISTS` are left unregistered or unbound.

Each project pins this check with its own unit test,
`testProjectTopologyPassesStartupValidation` in its `*TopologyRegistryTest`,
because the framework's `TopologyValidatorTest` only judges invented fixture
facades.

### Profile Page Registrations

The framework profile has nine page types. Every profile page registered in chat,
pmd, concert-tickets, polls and roblox-game-server is served by the person's own
agent: 35 of the 61 subscriptions below. Each of these pages names
`PERSON_SUBSCRIPTION_AGENT_TYPE` and `PERSON_SUBSCRIPTION_AGENT_INDEX` of
`AbstractHilosProfileSectionPage` as its own `SUBSCRIPTION_AGENT_TYPE` and
`SUBSCRIPTION_AGENT_INDEX`. The index follows the current connection's person
(`SESSION_USER`), with the users library as the fallback; the library refuses a
guest with 401 because there is no person instance to address. The profile pages
of the remaining eight demos use their demo's shared agent type and have no
per-person `SUBSCRIPTION_AGENT_INDEX`. That address is the whole switch; what
follows from it is in [What a subscription reads](architecture/instance-owners.md#what-a-subscription-reads).
Each demo registers its personal `UserAgent` separately; the counts below cover
only registered profile page subscriptions. The table counts only profile-page
`SelfConnectionBrowserData` bindings, even where a demo uses that data on other
pages. These 13 demo registrations total 61 profile page subscriptions.

| Demo | Registered profile pages | Count | `SelfConnectionBrowserData` pages | Planned move to the person's agent |
|---|---|---:|---|---|
| chat | Overview; Ways to sign in; Notifications; Sessions; Devices; Security; Agreements; Revision history; Your data | 9 | Overview; Sessions | Overview (built, HIL-2701)<br>Ways to sign in (built, HIL-2702)<br>Security (built, HIL-2703)<br>Sessions (built, HIL-2704)<br>Notifications (built, HIL-2705)<br>Devices (built, HIL-2706)<br>Agreements (built, HIL-2707)<br>Revision history (built, HIL-2708)<br>Your data (built, HIL-2709) |
| pmd | Overview; Ways to sign in; Notifications; Sessions; Devices; Security; Agreements; Your data | 8 | Overview; Sessions | Each listed page subscription (built, HIL-2713) |
| concert-tickets | Overview; Ways to sign in; Notifications; Sessions; Security; Agreements; Your data | 7 | Overview; Sessions | Each listed page subscription (built, HIL-2713) |
| polls | Overview; Ways to sign in; Sessions; Security; Agreements; Revision history; Your data | 7 | Overview; Sessions | Each listed page subscription (built, HIL-2713) |
| roblox-game-server | Overview; Notifications; Sessions; Your data | 4 | Overview; Sessions | Each listed page subscription (built, HIL-2713) |
| binance-btc-tracker | Overview; Notifications; Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| ecommerce-shop | Overview; Notifications; Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| file-gallery-manager | Overview; Notifications; Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| online-testing | Overview; Notifications; Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| preferans | Overview; Notifications; Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| hilos-website | Overview; Ways to sign in (no project sign-in providers); Your data | 3 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| solar-system-model | Overview; Ways to sign in; Security; Your data | 4 | — | Move each listed page subscription (not in the code yet — HIL-2714) |
| tasks | Overview; Ways to sign in; Security; Your data | 4 | — | Move each listed page subscription (not in the code yet — HIL-2714) |

All 61 current profile subscriptions have the required list registered in
`BROWSER_LISTS` and bound in `PAGE_LISTS`. In chat, pmd and roblox-game-server,
`SelfConnectionBrowserData` also carries `User::name`; concert-tickets and polls
bind only its RT connection data. The full move of all 61 profile subscriptions
lands with HIL-2714 (not in the code yet — HIL-2714). The read, update and
release rule and the per-page actions remain in
[instance-owner memory](architecture/instance-owners.md#memory).

## Page Catalog And Head

The backend `PageCatalogProviderInterface` declares display identity and
`PageCatalogResolver` reads it; `AbstractPage::withPageIdentity()` includes it
in the page's answer. This display catalog is distinct from `Hilos::PAGES`
(registered page classes) and subscription-agent routing. Before declaring
head identity or redrawing an owner, read
[page-head.md](architecture/page-head.md): it owns the catalog/breadcrumb/tab
rule, adoption sequence and implementation status, without changing that
routing boundary.

## Feature Declaration

Framework features are switched on in one place:

```php
protected const array FEATURES = [
    HilosFeature::SETTINGS,
    HilosFeature::HILOS_USERS,
    HilosFeature::NOTIFICATIONS,
];
```

A feature is on because it is listed there and off because it is not. Nothing
else is an on-switch: registering the page, mounting the runtime row, or adding
the migration does not activate anything by itself, and the framework never
infers activation from an artifact it happens to find. Ask with
`Hilos::hasFeature(HilosFeature::BACKUP)`, never by testing whether some
registry entry or runtime row exists.

A page of an inactive feature answers 404 and has no card. Card filtering asks whether the project serves the page, not whether a feature is on,
so pages outside the feature catalog follow the same rule without weakening the single activation switch above.

`FEATURES` is not a deployment switch. It says the feature is built into this
project; whether it runs at an installation stays with env and settings.

What each declared feature obliges the project to register lives with the
feature, in `Core/Feature/Definition/*Feature.php`, and is checked rather than
remembered:

- `Hilos::validateFeatureActivation()` runs in `init()` beside
  `validateTopology()` and reads constants and the static declarations they name.
  It refuses to start when a declared feature is missing its page, agent pair,
  table, page-table binding, catalog constant or a feature it depends on — and
  equally when such an artifact is registered while the feature is *not*
  declared, which is the same half-flipped switch seen from the other side.
  Settings keys count as such an artifact: a feature names the framework
  catalog fragments it owns (`requiredCatalogFragments`), and their keys must be
  among the keys of the catalog `SETTINGS_CATALOG` points at. Folding a fragment
  in stays a line the project writes by hand — `array_replace(...)` in its own
  catalog — and forgetting it used to be invisible, the keys simply never
  reaching the settings screen.
- `Hilos::validateDeferredFeatureRequirements($migrationsPath,
  $cliManagerClass, $rtContextClass)` covers what startup deliberately cannot
  see: the SQL tables the feature reads (migrations are applied as a separate
  step, so booting must not depend on them), the CLI commands it is driven by,
  and the presence source behind the users list. Each project calls it from its
  own topology unit test, passing the three layout facts the facade does not own.
  Two invariants there belong to no feature: a non-empty `PAGES` must keep its
  connections on the framework base (HIL-509), and a project that builds an RT
  context — and so can freeze — must migrate `hilos_verifier_circle` (HIL-1118).

Runtime state that belongs to a feature is mounted by the framework from the
declaration; a project must not mount it in `configure()`. See
[runtime/rt-context.md](runtime/rt-context.md).

## Database Guarantees (HIL-1206)

Two mechanisms stand on how the nodes of a project share data: a node that
announces a fact leaves its neighbours to read the row back from the shared
database instead of carrying a copy over the wire (HIL-670), and an Entity is
read by processes other than its owner (HIL-631). Both are correct only if every
node and process resolves each logical database name to the same logical
database, and a read through that name returns writes committed to it. Different
logical names may resolve to databases on different physical servers. Hilos
leaves that per-name topology to the project, which states that it keeps both:

```php
protected const array DATABASE_GUARANTEES = [
    DatabaseGuarantee::ONE_LOGICAL_DATABASE,
    DatabaseGuarantee::READ_AFTER_WRITE,
];
```

| Promise | Obligation |
|---|---|
| `ONE_LOGICAL_DATABASE` | every node and process resolves each logical database name to the same logical database |
| `READ_AFTER_WRITE` | a read through a logical database name sees every write committed to it before the read, whichever node committed it |

Both are owed by **every** project, for every logical database name, cluster or
not. The facade describes the project, not one installation of it, and the
second promise is needed on a single node too: the processes of one node read
back what the others wrote. The base facade declares none, and
`DatabaseGuaranteeStartupGuard` in
`DaemonApplication::run()` refuses to start a daemon whose facade leaves either
out, naming every missing promise with its obligation. The check reads the
constant alone — no query — so it stands among the constant-only startup guards.

What Hilos checks and what it believes:

- **`ONE_LOGICAL_DATABASE` is checked for primary in a cluster.** The first node
  to start writes a random name for the primary database into
  `hilos_database_marker`; every node reads it at daemon start and names it to
  its peers on the handshake, and a node reading another marker is admitted by
  nobody. This existing marker checks primary only; it does not distribute or
  check the topology of registered secondary names. The mechanism is in
  [architecture/daemon-lifecycle.md](architecture/daemon-lifecycle.md), *The
  database both ends read*. A single-node installation writes no marker — there
  is nobody to compare it with.
- **`READ_AFTER_WRITE` is only declared, for each name.** A lagging replica
  cannot be caught by a probe: one that caught up by the time of the probe
  passes it. A check of the server's own setting would refuse a correct
  configuration — Galera behind a proxy that sends everything to one server
  keeps the promise with the setting off.
  The cluster stands check both the setting and an actual read through the
  application's own connections with a test-only diagnostic
  in scenario 49; production still only declares.

What keeps each promise for each logical database name on each topology:

| Topology | `ONE_LOGICAL_DATABASE` | `READ_AFTER_WRITE` |
|---|---|---|
| one server | kept | kept; the binance-btc-tracker, ecommerce-shop and online-testing cluster stands run this row (HIL-1453) |
| primary + replica behind one address that always leads to the primary | kept | kept; the file-gallery-manager cluster stand runs this row |
| multi-primary, nodes on different servers | kept | only with the READ bit (1) of `wsrep_sync_wait` set in every application session, reconnects included, and `wsrep_dirty_reads` off (Galera) — the variable is a bitmask, and 2 or 4 pass a ≥ 1 comparison without causal reads; or `group_replication_consistency` `BEFORE` or stronger (MySQL); the concert-tickets cluster stand runs this row; so does roblox-game-server's, with two data nodes and an arbitrator |
| a proxy that hands reads to replicas, or reads from an asynchronous replica | kept | **not kept — not supported** |

Two operator moves split a cluster through the marker, and both are the
operator's to avoid:

- **A hand-made copy of the database carries the marker.** Nodes pointed at the
  copy name the same database as the nodes still on the original. Move all nodes
  at once, or delete the copy's marker row before its first node starts — that
  node then writes a new one.
- **Deleting the marker row by hand** lets the next node to start write a new
  one, and every node that read the old one refuses it: the cluster splits over
  the restarts that follow.

A restore does not bring the marker: the target keeps its own, and a target
without one stays without one ([orm/migrations.md](orm/migrations.md)).

## Workflow

1. For a new page, add the page class to `Hilos::PAGES` using
   `SomePage::PAGE => SomePage::class`.
2. Declare the page subscription owner in the page class:
   `public const string SUBSCRIPTION_AGENT_TYPE = AgentType::CHAT;`.
3. When the page is the surface of one entity instance, declare
   `public const array SUBSCRIPTION_AGENT_INDEX = [...]` naming the index source, its
   param, and the fallback agent type. Leave it as the inherited empty array otherwise.
4. For a new WebSocket group, add the group class to `Hilos::GROUPS` using
   `SomeGroup::GROUP => SomeGroup::class` and declare
   `public const string SUBSCRIPTION_AGENT_TYPE = AgentType::CHAT;` on the group
   class.
5. Declare inbound WebSocket actions owned by that page in
   `public const array ACTIONS = [ActionConstants::NAME => SomeActionDTO::class]`.
   Leave it as the inherited empty array when the page has no actions.
6. Declare page-dispatched non-action signals in
   `public const array SIGNALS = [...]` when the page handles them. For named
   agent-signal routes, prefer `signal name => SignalDataInterface` class over
   routing-only strings when the page handler needs a typed inner payload.
7. For a new agent, add worker and daemon classes to `Hilos::AGENTS` using
   `SomeAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SomeAgent::class, AgentRegistryKey::DAEMON => SomeAgentDaemon::class]`.
   Set `AgentRegistryKey::INDEXED => true` when creation requires `agentIndex`.
   Declare `AgentRegistryKey::SCOPE => AgentScope::NODE` for a replica on every
   node (started via `WorkerServer::onInitialWorkersReady()`, e.g. the log
   rotation agent), or `AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY`
   for a single cluster-wide instance on the node the placement policy picks
   (the leader places it; unindexed ones the framework places itself). Leave
   both out for today's leader-hosted cluster singleton. `NODE` combines with
   neither `INDEXED` nor `PLACEMENT`. An agent owning either protected-mode open
   command must remain a cluster singleton, without `NODE` or `INDEXED`.
8. Declare directly handled agent-to-agent signal names in
   `public const array AGENT_SIGNALS = [...]` when the agent owns them. Prefer
   `signal name => SignalDataInterface` class for singleton typed signals. For
   indexed multi-instance agents, use
   `AgentSignalConfigKey::INDEX_FIELD` and optional `AgentSignalConfigKey::DTO`
   in the config array.
9. For a server table definition, add the table class to `Hilos::TABLES`.
10. For a browser-only table config, add the config class to
   `Hilos::BROWSER_TABLES`.
11. For page-shaped browser state, bind the page to its tables in
   `Hilos::PAGE_TABLES`, including any browser params.
12. Make table contexts, browser contexts, signal routers, worker page routers,
    and WebSocket clients read the project registry through their established
    hooks or factory methods instead of adding another local topology list.
    Use `HilosPageFactory` with the project facade class for page routing.
13. **Update the topology snapshot that owns the declaration.** For project
    topology, update the hand-written expectations in the project's
    `*TopologyRegistryTest` and run `composer run test:unit` from that project.
    Keep the complete ordered list of `Hilos::AGENTS` keys there, including
    registered framework agents. Page routes, including actions and signals
    derived from `PAGES`, also belong to the project snapshot.

    For routes derived from `AGENTS` (agent signals, actions, commands, and
    HTTP), follow each entry to its declaring class, including inherited
    entries. Keep the project's own route entries as a hand-written literal
    in its `*TopologyRegistryTest`. When a framework agent's declaration
    changes, update the matching entry once in `FrameworkAgentRouteMapTest`
    and run `composer run test:framework:unit` from the repository root.
    A project worker can inherit framework routes and declare project routes
    in the same map. Keep each entry with its declaring side.

    Attribute red project snapshots per entry and fix the lines your change
    owns. See [Attributing a red snapshot guard](testing/phpunit-gates.md#attributing-a-red-snapshot-guard).

## Preferred Shape

```php
final class SessionGroup extends AbstractGroup
{
    public const string GROUP = GroupConstants::SESSION;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::CHAT;
}

final class MainPage extends AbstractPage
{
    public const string PAGE = PageConstants::MAIN;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::CHAT;

    public const array ACTIONS = [
        ChatSignalConstants::MESSAGE => MessageActionDTO::class,
    ];

}

public const array PAGES = [
    MainPage::PAGE => MainPage::class,
];

public const array GROUPS = [
    SessionGroup::GROUP => SessionGroup::class,
];

final class ChatAgent extends AbstractAgent
{
    public const array AGENT_SIGNALS = [
        ChatSignalConstants::BOT_MESSAGE => BotMessageSignalData::class,
        ChatSignalConstants::ATTACHMENTS_PUBLISHED => FilesPublishedSignalData::class,
    ];
}

final class BotAgent extends AbstractAgent
{
    public const array AGENT_SIGNALS = [
        ChatSignalConstants::BOT_AGENT_START => [
            AgentSignalConfigKey::INDEX_FIELD => 'botId',
            AgentSignalConfigKey::DTO => BotAgentSignalData::class,
        ],
    ];
}

public const array AGENTS = [
    ChatAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => ChatAgent::class,
        AgentRegistryKey::DAEMON => ChatAgentDaemon::class,
    ],
    BotAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => BotAgent::class,
        AgentRegistryKey::DAEMON => BotAgentDaemon::class,
        AgentRegistryKey::INDEXED => true,
    ],
];

public const array TABLES = [
    ChatTableContext::users => UsersTable::class,
];

public const array BROWSER_TABLES = [
    MainUsersBrowserTable::TABLE => MainUsersBrowserTable::class,
];

public const array PAGE_TABLES = [
    MainPage::PAGE => [
        MainUsersBrowserTable::TABLE => [],
    ],
];
```

## Anti-Patterns

- Do not duplicate project page lists in a project `BrowserContext`; resolve
  page metadata from `Hilos::PAGES` and table bindings from
  `Hilos::PAGE_TABLES`.
- Do not duplicate project browser-only table lists in a project
  `BrowserContext`; resolve table config from `Hilos::BROWSER_TABLES`.
- Do not put page-table bindings in page `BROWSER` constants; use
  `Hilos::PAGE_TABLES`.
- Do not keep page subscription routing in project `SignalRouter` config when
  the project can compute it through `Hilos::getPageRoutes()`. Override the
  router's project facade hook and keep page ownership on page classes.
- Do not keep group subscription routing in project `SignalRouter` config when
  the project can compute it through `Hilos::getGroupRoutes()`. Override the
  router's project facade hook and keep group ownership on group classes.
- Do not keep WebSocket action routing only in `SignalRouter`, `WorkerManager`,
  or WebSocket client config when the project can compute it through
  `Hilos::getPageActionRoutes()` and `Hilos::getActionAgentRoutes()`.
  Framework `SignalRouter` reads action ownership at dispatch time.
- Do not keep page-dispatched signal routes in project `SignalRouter` config
  when the project can compute them through `Hilos::getPageSignalRoutes()` and
  `Hilos::getPageSignalAgentRoutes()`.
  Framework `SignalRouter` reads page signal ownership at dispatch time.
- Do not keep direct agent-to-agent signal routes in project `SignalRouter`
  config when the project can compute them through `Hilos::AGENTS` and
  `Hilos::getAgentSignalRoutes()`.
  Framework `SignalRouter` reads agent signal ownership at dispatch time.
- Do not add a project page factory that only mirrors `Hilos::PAGES` lookup or
  action, page-signal, or agent-signal DTO parsing. Use `HilosPageFactory`
  with the project facade class and `SignalRouter::createAgentSignalPayloadDTO()`
  for agent-owned signals.
- Do not add project worker/daemon factories that only mirror `Hilos::AGENTS`.
  Use `TopologyAgentFactory` with the project facade class.
- Do not duplicate `getPageSignalDtoRoutes()`, `getAgentSignalDtoRoutes()`, or
  local signal-name-to-DTO maps in project routers, worker managers, or page
  factories when the project Hilos facade already computes them from page and
  agent constants.
- Do not register a page, table, or browser table under a key that differs from
  the class constant that owns that key.

## Out Of Scope

Topology-driven inner payload DTO declarations apply to inbound signals whose
payload shape is owned by a page or agent constant. Do not extend this pattern
to:

- Type-wide page signal routes such as `SignalTypeConstants::FRAME_BINARY => []`
  — the framework envelope DTO is enough; page handlers receive the typed frame
  DTO directly.
- Framework WebSocket lifecycle signals (subscribe, handshake, close).
- DB/RT sync signals — broadcast to all workers; not page- or agent-owned
  topology routes.
- Outbound server→client WebSocket signals — constructed explicitly in code, not
  parsed from raw inbound JSON.

## Contract Gate

The root `AGENTS.md` contract approval gate still applies before
implementation. Stop and ask for explicit confirmation before changing
page `SUBSCRIPTION_AGENT_TYPE` values, page `SUBSCRIPTION_AGENT_INDEX`
declarations, page `SIGNALS`, page-owned `ACTIONS`,
agent `AGENT_SIGNALS`, `Hilos::AGENTS`, `SignalRouter`, `PageSignalRouter`, or
page/worker route config. The confirmation must list the exact pages, agents,
actions, agent routes, signal DTOs, and route declarations that would change.

## Validation

Use `$hilos-testing-cli` to choose the narrowest composer script. For framework
topology validation changes, run `composer run test:framework:unit`. For a
project registry change, run that project's unit tests covering topology.
