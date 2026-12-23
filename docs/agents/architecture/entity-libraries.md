# Entity Libraries

Read this before answering a question about a *set* of an entity rather than
about one instance of it: a list, a search, a create with nothing to address
yet, a delete, a command that names no instance. Read it too when declaring a
new agent, because the same page decides where that agent runs.

An **entity library** is the agent that holds one entity's set and answers for
it. The agent instance holding a set is its **holder**. Both words are fixed
here so the next leaf does not coin its own: say *library* for the unit and
*holder* for the running instance, not "registry", "catalog", "index" or
"manager".

The counterpart is the **instance owner** — the agent that owns one row and its
contents ([instance-owners.md](instance-owners.md)). The third figure
is the **table agent** — the agent that answers for the surface a page draws over
the set or over one instance, holding its viewers' windows and running the bulk
action, and reading from the library or the owner without owning a row
([table-agents.md](table-agents.md)). A library exists
because a read must not raise owners: an admin list of ten thousand users cannot
start ten thousand agents to draw a table.

**This document is an approach, not a description of code.** Almost nothing in it
is implemented - the exception is the refusal to walk an incomplete set, which
HIL-781 landed and which its own section describes as landed; the names below are
given so that everything built against it is built against the same words. What each named leaf owns is in *Open
Preconditions* and *What This Approach Does Not Decide*.

## Core Rule

One entity, one library. A caller that does not own an instance reads the set
from that entity's library or from the database, and never by iterating a
collection in local memory. A write with no instance to address goes to the
library for creation; every later change or deletion of an owned row goes to
its single changing writer. Finding rows across a set does not grant the
finder `Update` or `Remove` on them.

## The Unit: One Entity, One Library

The unit is per entity, not per project and not per subsystem. The library of an
entity answers the *set* operations — list, search, create and commands that
arrive without an instance to address. With an instance owner beside it, the
library creates an entity of any fullness, with children, and does not go on
to change or delete existing rows. A bulk request or a sweep may find the rows
here; their owners perform the later writes. Initial secret population right
after insert completes creation; replacing an old enrollment or code set,
extending a trust and upserting a known endpoint do not.

This division does not forbid a library that is itself the only changing
writer of its collection, with no instance owner: `settings` below is such a
library. Executors also keep their own working rows. The creator, the personal
owner and the executor are chosen by responsibility, not by a class name.

Account erasure and merge use durable operations and owner-local transactions;
each participant commits its own work and result. HIL-1952 connected erasure
and HIL-1999 connected merge to their live entrances. The
[three phases](account-operations.md#three-phases) separate ordinary moves
from those terminal cutovers. The read path and placement axes below stay
unchanged.

`demo/chat/backend/Agents/LibraryAgent.php` is the live one-entity, one-library
shape: it registers only `ChatDbContext::bots` in `onStart()`. Its page
`demo/chat/backend/Pages/AdminBotsPage.php`, pointing
`SUBSCRIPTION_AGENT_TYPE` at `AgentType::LIBRARY`, is otherwise the read path
this approach keeps.

The rejected shape is hleb's `Library` task: one monopolistic class of 4224 lines
with 41 per-entity traits, plus 2841 lines in its master half. Two faults follow
from it, and both are answered here rather than later: it cannot be read
comfortably (answered by one entity, one library), and it cannot be spread across
cluster nodes (answered by the placement axes below). A per-project library
carrying "all the admin entities" is the same monolith at an earlier size.

## Placement Is Two Axes, Not One Flag

Each question is declared once, in the project's `Hilos::AGENTS` entry, on its
own axis (HIL-667):

| Key | Enum | Values | Question it answers |
|---|---|---|---|
| `AgentRegistryKey::SCOPE = 'scope'` | `Hilos\Core\Agent\Config\AgentScope` | `CLUSTER`, `NODE` | how many instances exist |
| `AgentRegistryKey::PLACEMENT = 'placement'` | `Hilos\Core\Agent\Config\AgentPlacement` | `LEADER`, `POLICY` | who picks the node |

Defaults are `SCOPE = CLUSTER` and `PLACEMENT = LEADER`, which is exactly the
behavior that came before, so an agent that declares neither is untouched.
`TopologyValidator` refuses the two combinations that mean nothing: `NODE` with
`INDEXED` (a sharded pool needs an index, a replica has none), and `NODE` with
any `PLACEMENT` (a replica runs everywhere, so no node is picked).

`AgentRegistryKey::PINNED = 'pinned'` stands beside the axes and is not a third
one: it answers neither how many nor who picks, but forbids a planned move to
take the agent off the node it already runs on. It is a boolean, false by
default, so a `POLICY` agent may be moved until its entry pins it. The mark
chooses no node — the first placement is the policy's as ever — and it holds
against a planned move only: when the node is lost, failover re-places a pinned
agent like any other, and an operator's restart brings it up on the same node.
`TopologyValidator` refuses a value that is not a boolean, and a true one on
anything but `CLUSTER` with `POLICY`: a replica and a leader-hosted agent have
nothing to move.

It was worth splitting because one question used to be answered twice, in two
files that had to agree by convention. `AgentDaemonInterface::requiresClusterLeadership()`
was the **gate** on the daemon; `AgentRegistryKey::PER_NODE` in the registry was
the every-node start **pass**. The pass did not open the gate: an agent flagged
`PER_NODE` whose daemon still returned true was started on every node and then
refused on every follower, silently. The per-node rotation agent of the day
kept the two in step by hand. Both are gone now — the method is deleted from the
interface, the base and all seven overrides, `PER_NODE` is removed with no alias,
and the gate in `WorkerServer::startAgent()` reads the axes instead.

**A library declares `SCOPE = CLUSTER` and `PLACEMENT = POLICY`.** One holder
cluster-wide, on the node the placement policy picks — the owner's decision of
2026-08-23. The other silhouettes stay reachable as other cells of the same
matrix rather than as options bolted onto the chosen one:

| Scope | Placement | What it is |
|---|---|---|
| `CLUSTER` | `LEADER` | the leader-hosted cluster singleton; every agent that declares nothing |
| `CLUSTER` | `POLICY` | an entity library; also the delivery pools, the auth throttle and the cluster stands' probe fleet |
| `NODE` | — | a replica on every node; log rotation, the code pool |

The machinery a `POLICY` library needs is in place on both sides.
`ClusterPlacement::placeAgentOnBestNode()` ranks the online nodes by fit and
places on the winner, and `WorkerServer::executePlacement()` hosts it there by
reusing the ordinary local start — the one entry that carries the placement
sanction, so a `POLICY` agent comes up on a follower through it and no other way.
`DaemonManager::ensurePolicyAgentsPlaced()` is what asks: a per-tick
reconciliation on the leader over every unindexed `POLICY` agent in the registry.
Indexed pools stay with the project, which alone knows their members.

## Reading Without The Owner

Two ways are allowed, and a third is forbidden:

- **Ask the holder.** The set arrives over a page subscription routed to the
  library — the page's `SUBSCRIPTION_AGENT_TYPE` names the library's agent type,
  which is how `AdminBotsPage` already reaches `LibraryAgent`. A table's first
  window travels in the same subscription reply, in the `windows` section of its
  payload ([../signals/subscriptions.md](../signals/subscriptions.md), "The
  first table window rides in the answer").
- **Read the database.** By key, or by a query. A single row a caller needs is
  fetched from the database and does not wake the holder.
- **Never iterate a local collection as if it were the set.** The rows in this
  process's memory are the rows this process happened to touch.

The second way rests on the nodes of a cluster sharing one database — the premise
the re-hydrate path already writes down
(`framework/backend/Cluster/Peer/DTO/PeerDbReHydrateDTO.php`: a restore run on
any node leaves the others holding caches of a database that no longer exists).

**Explicit SQL reads the database; a local read reflects the last applied sync.**
`Objects::offsetGet()` can answer from the Object already held by this process,
and a full collection's column lookup reads its held rows too. DB sync crosses
nodes over `peer_db_sync` and reaches each node's workers through the
`WorkerDbSync*MessageDTO` frames; `DbSyncApplicator` applies those facts to their
local copies. A new node session calls `reReadOnNewSession()` to reread the
database-backed collections: full copies are reread, lazy ones forget and fetch
on the next read. An isolated process can therefore keep an older copy until
delivery or recovery; a local lookup does not promise an immediate cross-node
read barrier. A caller whose operation requires an explicit database read uses
the collection's query API with that requirement documented.

A reader that keeps rows between reads compares `DbCollection::holdingEpoch()`
on each use. It moves when the held map is dropped or swapped as a whole: a
re-hydrate, `loadAllFromDB()`, an in-memory clear, a test reset, or a rollback
restoring the whole map. One row changing, or a load that only adds missing
rows, does not move it.

Who holds the set *in memory* remains the library's question. Receiving DB sync
does not make a partial lazy cache a complete set: rows this process never
loaded are not evidence that the database contains no such rows. The
[shared column reads](../orm/object.md#choosing-memory-or-sql) choose full
memory or partial SQL without treating that cache as the whole table.

Note what is **not** evidence for this: every node of a cluster stand names the
one schema of its demo (HIL-712), so a stand does hold a shared database — but
its scenarios drive probe agents, not a shared entity, so the stands say nothing
either way about who holds the set of an entity in memory.

The rule is already the practice in the places that met the problem, and this
document defends it rather than introducing it:

- `BrowserContext::sourceItemsForSnapshot()` runs a fresh
  `DbCollection::queryPageItems()` for a DB-backed anchor precisely so a lazy
  key-only collection does not shrink a list page to the rows already cached.
  Cited for that and only that: its `catch (Throwable) { return []; }` turns a
  failed query into an empty list, which is the shape the *Refusals* section
  below forbids. That is the call site's own debt, for the leaf that reaches it —
  cited here as the query shape, not blessed as error handling.
- `ObjectIdentities::listByUser()` answers with a query
  (`EntityIdentity::get([...])`) and merges the result into the object
  collection, rather than filtering the collection it holds.

The shape being replaced is equally visible: a view collection that wants the
whole set calls `Objects::loadAllFromDB()` on the spot — `listAll()` in
`framework/backend/Database/View/Collection/Users.php`, which the three demos
share since the person table became the framework's. That loads the entire
table into whichever process asked. A library is the answer to that: one holder keeps the set, and
everybody else asks it or queries the database.

## Declaring The Set Complete, And Refusing When It Is Not

A holder declares completeness in `onStart()` by calling `Objects::preloadAll()`
(`framework/backend/Database/Object/Objects.php`); it is the owner of the
collection it preloads, in the form [truth-source.md](truth-source.md) gives.
Every other process stays lazy. `Objects::isAllLoaded()` is the bit that records the
declaration.

**Iterating a collection that has not declared completeness refuses** (HIL-781).
Before it did, the caller could not tell the two answers apart: a walk over a
`LAZY_STRATEGY_KEY` collection ended where the loaded rows ended, which is the
same ending that means "no more rows". HIL-410 (an OAuth-linked identity missing
from a profile list) was one visible outcome of that general mechanism, not a
defect of its own; HIL-781 was another, on the same list.

The named refusal is
`Hilos\Database\Exception\CollectionNotFullyLoadedException extends HilosException`,
beside `framework/backend/Database/Exception/CollectionNotManualException.php`,
and its message names the collection. Naming the collection is the point: the
caller sees which set was incomplete, not that something somewhere was lazy. It
is raised by `Objects::keys()`, which is where every walk begins, and by
`Objects::filter()`, which is a walk with a predicate.

Precedent for the shape existed in the same class: `Objects::filter()` already
refused on this condition — but with a `LogicException` reading "Filtering for
lazy-loaded collections not yet implemented", which read as a TODO rather than as
a contract, and only on its no-truth-source branch, while the truth-source
branches above it filtered memory unguarded. That is now the named exception, it
covers iteration as well as filtering, and the branch that skipped it does not.

**"Complete" is one answer per lazy strategy, not one bit**, and an implementing
leaf that reads `isAllLoaded()` alone will refuse collections that are perfectly
sound. There are four strategies, and `initDB()` refuses any other at the mount
with `UnknownLazyStrategyException`; nothing past the mount switches over them
(HIL-1144):

| Strategy | How it becomes complete | What a refusal must do |
|---|---|---|
| `LAZY_STRATEGY_NONE` | its own first read — by key, a count, a walk, `first()`/`last()` — fills in the whole table, whichever entrance handed the collection out, and rows already held stay; `preloadAll()` is a **no-op** here, being gated on `_allowLazyLoading`, which `initDB()` sets to false for this strategy | never refuse: the collection is not lazy at all |
| `LAZY_STRATEGY_BATCH` | `current()` self-loads the whole set on first iteration — and this is `initDB()`'s default | never refuse an iteration: it is the load |
| `LAZY_STRATEGY_KEY` | only `preloadAll()`, which is what a holder calls | refuse when `isAllLoaded()` is false |
| `LAZY_STRATEGY_FULL_ON_ACCESS` | `offsetGet()` loads the whole set on the first read by key — but iteration loads nothing, because `current()` self-loads for `BATCH` only | refuse when `isAllLoaded()` is false, exactly as for `LAZY_STRATEGY_KEY` |

So the condition is the narrow one — a lazy collection that does not load itself
on iteration being walked as a set — and not "this collection has not loaded
everything". `Objects::filter()` already excuses the eager case; the `BATCH` row
is the one a naive gate gets wrong, and it is `initDB()`'s default, so getting it
wrong refuses most of the collections in the repository. No collection in the
repository is built with `FULL_ON_ACCESS` today, which is precisely why its row
has to be written down rather than discovered by the leaf that first uses it.

This refusal is what makes the read rule enforced by machinery rather than by
prose, and it surfaces existing iterations. That is the intended effect; the leaf
that reaches such a call site fixes it there. The one call site the repository
had was the browser join (`BrowserContext::sourceItemsForRow()`), and it now asks
the table for the rows of a foreign key instead of walking for them —
`DbCollection::whereColumnIs()` / `whereColumnIn()`, over
`Objects::loadByColumn()`. These reads use SQL for a partial lazy collection and
memory for a full one; a promised whole table loads on its first nonempty read.
They do not treat the rows in a partial cache as the whole answer.

## Writing Without The Owner

The set and the row have different owners, and the existing truth-source registry
already expresses both. A claim answers two questions, not one: which rows are
yours, and what you may do with them ([truth-source.md](truth-source.md), *The
Operation Axis*).

| Owner | Right | In the claim |
|---|---|---|
| library | create rows in the collection | a claim of zero width — no rows — with the single operation `TruthSourceOperation::Add` |
| instance owner | write its own row's keys | a claim naming those keys |
| DB changing owner | every later update or removal of its rows | the claim's list of `TruthSourceOperation`; a partial list permits no second changing writer |

Creating is not a mechanism of its own (HIL-688): `registerCreate()` is a
registration that covers no row and allows `TruthSourceOperation::Add`, and the
guard that refuses a write names the operation it refused along with the ones the
source does hold.

**Every runtime collection has exactly ONE full truth source, and an add/remove
co-owner is allowed as long as it is declared** (owner's decision, 2026-08-25).
Two claims on one collection are not a smell to be argued each time: the holder
of the entity holds it whole, and a library beside it holds adding and removing
so it can park what it just created. What the co-owner may NOT do is edit - a
row that is already there is the full owner's, and the library says what changed
in a frame instead. HIL-685 was the first pair
(`hilos_auth_registration_wait_moved` and `hilos_auth_recovery_wait_moved`);
since HIL-1044 the users library no longer co-owns those waits at all - the
session holder writes every wait a browser is on, and the two frames ask it for
the whole park, row and session column alike. Two machines check this now and
neither reads the `register()` calls with the eye: the runtime guard refuses the
second full claim as it is laid down (HIL-696), and topology validation refuses
the start of a process whose declarations say it already (HIL-899). A pair the
project knows about is written down in `Hilos::SHARED_DB_OWNERS` or
`Hilos::SHARED_RT_OWNERS` together with the leaf that will part it — a receipt,
not a permission: the start refuses a pair no row covers, and refuses a row
whose owners no longer collide.

The claim an agent makes for itself answers the second row of the table above
and not the first: it names the rows the agent owns, and there is no create-side
seam on the agent today — adding one is the implementing leaf's business, not a
decision this approach makes. What the claim does carry is the operation set: it
takes it from `AbstractAgent::defaultTruthSourceOperations()`, which
`AbstractUsersLibraryAgent` currently overrides with adding and removing
([truth-source.md](truth-source.md)). That default describes today's grants;
it does not enforce the DB creator/owner boundary. A library beside an
instance owner creates and then hands all changes and removals to that owner.
A creator's `Add` alone is compatible with it; a borrowed or incomplete claim
is no permission for another DB changing writer.

The [ordinary transition table](account-operations.md#ordinary-transitions)
addresses each remaining path. The channel or shard owns retention and leaves
pending rows untouched. Delivery retry is the channel's too: the library passes
the request to the owner of the row, which resets it and answers the page
(HIL-1910). A known push
device is renewed by its personal owner (HIL-1905). A foreign endpoint is
released by its former owner (HIL-1906): the library asks that owner
(`hilos_user_push_release`), the owner deletes its own row and answers
(`hilos_user_push_release_done`), and the library resumes the same press and
creates a new row for the subscriber, possibly under a new id. The library keeps
`Add` alone; an owner's refusal refuses the press and nothing is written.
The push delivery channel's dead-endpoint report is handed to the personal owner
with an `(id, revision)` snapshot and verified against the fresh persisted
Entity `(id, revision)` rather than `last_seen_at`. An enrollment of the
second factor is started the same way (HIL-1903): the users library asks the
person's owner to drop their unfinished enrollments
(`hilos_user_second_factor_enroll_drop`), the owner deletes them and answers
(`hilos_user_second_factor_enroll_drop_done`), and the library resumes the same
press and creates the new enrollment; the library keeps `Add` alone there. A
set of backup codes is issued the same way (HIL-1904): the library asks the
person's owner to drop the old set (`hilos_user_second_factor_codes_drop`), the
owner deletes it and answers (`hilos_user_second_factor_codes_drop_done`), and
the library resumes the same press and creates the new set; the library keeps
`Add` alone there too.
Trust renewal, policy, rename links, first-admin creation and the legal test
path have their own addresses in that same table. Their current doors and
claims stay until each real move; no generic sweep exception is retained.

**A library may hold the write and no reading at all** (HIL-946). Where the
collection stands in `DbContext::processWideReadCollections()`, the whole copy is
already in every process, so reading a row is a local read wherever it happens —
in a subscriber, in a table, in a page. Such a library preloads nothing and serves
no list: `SettingsLibraryAgent` owns every write to `settings` and answers no read,
because a holder that also answered reads would turn every setting lookup in the
installation into a trip to another worker, and settings are read everywhere. This
is a real case and not an exemption: the rest of this page reads as though the
holder of the set were also the supplier of it, and for a process-wide read
collection it is not.

**Sign-in is the case that proves a library writes** (owner's decision,
2026-08-21). It has no instance owner to address, and the reason is structural
rather than historical: the person is not named until the command succeeds, the
account a registration creates does not exist before it, and the identifier
lookup in front of the form is a search across the whole set. So the users
library owns the sign-in commands. The door itself was built by HIL-622, onto the
unit named here: the handlers live in `framework/backend/Auth/Library/` now, and a
project reaches them by declaring `HilosFeature::AUTH` rather than by writing a
page of its own.

When an instance owner writes its own row, it tells the holder with an explicit
agent signal:

| Name | Value | Payload |
|---|---|---|
| `SignalConstants::LIBRARY_ROW_CHANGED` | `'library_row_changed'` | `collection` (collection key), `id` (row key, as a string), `mutation` (`Hilos\Core\Table\Mutation\TableMutationType`) |

An explicit signal, and it stays explicit: the announcement to the holder is a
statement about one library's set, not a database fact, and it is addressed to the
one agent that owns that set. The signal is chosen because an agent signal already
has a cross-node path: `SignalRouter::applyPlacement()` rewrites a destination that
resolves to another node into a remote one, and `PeerServer::sendSignalToNode()`
carries it. A numbered library announcement can wait across a link cut in the
original node session. The sender's master receives the handler's outcome.
If the session ends before the answer, the master reports `not_delivered` for
a request that never reached a writer and `unknown` after handoff.
See [The Outcome A Sender Is Owed](transport.md#the-outcome-a-sender-is-owed).

**Cross-node database sync exists as of HIL-670**, and it is a different mechanism
answering a different question: the four DB sync facts a worker raises after a write
travel the mesh (`peer_db_sync`). Only sessions passing the source-interest
filter receive a keyed fact. Those sessions can carry it across a cut.
Each node re-reads its copies when a new session starts. Sync carries no library semantics and replaces nothing above — a holder learns
that its SET changed from the signal, and learns that a ROW it holds changed from the
sync. The mechanism is precondition 3 below. It stands on what the project declares its
database keeps — one logical database that reads back what was written
([../app-topology.md](../app-topology.md), *Database Guarantees*, HIL-1206): the sync
carries the fact that a row changed, and every node reads the row itself.

**Both paths run from anywhere, not only from the leader.** `applyPlacement()` asks
`ClusterPlacement::locate()`, which answers from the placement view the leader
publishes to every node (HIL-668) and from the agent's own declared axes (HIL-667).
Where the answer is not known it says so rather than falling back to local delivery
(HIL-670) — an owner on a follower announcing to nobody was exactly the silent case
that made the fallback wrong.

### The Lock Does Not Travel With The Name (HIL-771)

The client sends the action name itself, so an action is closed by whoever holds
the name and by nothing else. Move an admin page's action to the agent that owns
the row, and the page — with the `ADMIN` level that closed the action — is no
longer part of the check at all. Before an action writes an entity the page does
not own, ask what closes it today:

| Closed today by | Can the owner reproduce it | What happens to the name |
|---|---|---|
| the page's AUTHENTICATED level | yes — that is what `AbstractAgent::AUTH_ACTIONS` is | the name moves to the owner whole |
| the page's ADMIN level (`AbstractHilosPage::ACCESS_LEVEL`, `framework/backend/Core/Page/AbstractHilosPage.php:24`) | no | the name STAYS; the body sends the owner a signal |
| a project `isAdmin()`, or a right over one object | no | the name STAYS; the body sends the owner a signal |

**An action closed by anything stronger than AUTHENTICATED does not travel to the
owner** (owner's decision, 2026-08-30). There is no "unless the owner can
reproduce the check": a conditional sentence is a loophole — an agent that finds
the move convenient will persuade itself that the owner checks somehow, and the
miss is silent, because an open admin action neither fails nor turns a test red.
The roles series (HIL-93..99; HIL-97 is rights over actions checked at dispatch)
will have to rewrite this sentence, and that is the wanted outcome: the roles
leaf meets the line and lifts it explicitly instead of slipping past it by
interpretation.

The action then has two halves, and the words are fixed here so the next leaf
does not coin its own. The **gatekeeper** is the page and its agent: it checks
the right, accepts the client's frame, and is the only one that answers the
client. The **writer** is the entity's owner: it performs the write and reports
the outcome back. The form is three statements:

1. **The gatekeeper answers the client itself, and only after the writer
   confirms.** Answering at send time is a lie — the owner may still refuse.
2. **The wait is non-blocking, and the mechanism exists.**
   `AbstractPage::deferActionReply()`
   (`framework/backend/Core/Page/AbstractPage.php:492`) and
   `AbstractAgent::deferActionReply()`
   (`framework/backend/Core/Agent/AbstractAgent.php:1136`) tell the dispatcher
   that the ack is on its way from another process. Not a deadline in
   `onTick()`.
3. **The writer's refusal reaches the client as a frame carrying a reason as
   text, not as a throw.** A bare failure leaves the gatekeeper with nothing to
   say to the person. `PageSignalRouter::dispatchAgentSignalActionException()`
   (`framework/backend/Core/Page/PageSignalRouter.php:1344`) is page-only and
   does not work outside a page.

An agent action has no ADMIN level, and we are not adding one (owner's decision,
2026-08-28).

*On server deadlines.* The client always times out on its own —
`framework/frontend/core/src/connection/actionLifecycle.ts:30`,
`DEFAULT_TIMEOUT_MS = 30000`, refusal `The action timed out.` — so a silent
writer never hangs the person; it gives them a generic sentence instead of a
clear one. A server-side deadline (the shape is
`BackupAgent::RESTORE_FREEZE_WAIT_SECONDS`) is therefore not part of the form: it
is written for the case where the owner may be silent for long, and its job is to
tell the person "the owner did not answer" rather than "it expired". Where the
owner does always answer, a second deadline is worse than none: the re-hydrate
wait carried one on top of the daemon's until HIL-694, and the two together let a
verdict of a finished restore close the wait of the next one.

*On several gatekeepers to one writer* (HIL-946). Nothing says the pair is one to
one, and settings are the case where it is not: three admin screens write the same
collection — the general settings screen, a communications channel, a presets
section. A fourth asker — console commands (`settings:set`, `settings:reset`,
HIL-1514) — is answered by the library itself, which puts its own reply name
(`HILOS_SETTING_COMMAND_DONE`) into the ask. Then **the name to answer under
travels in the ask** rather than being pinned to the name of the ask:
`SettingWriteSignalData::$replySignal` and its three siblings carry it, beside the
accept key and the request id that are already the caller's own. A fixed pair of
names would make the writer know every screen by name, and the next screen that
writes the collection would edit the writer's body to be let in.

Two things follow, and both are the reason the shape is written down here rather
than re-derived. The reply name must be **unique per gatekeeper**, because the map
of page-owned signals holds one entry per name
(`SignalRouteConfig::getPageForSignal()`,
`framework/backend/Core/Page/SignalRouteConfig.php:33`): two pages declaring one
name overwrite each other without a word, and the topology validator catches a
duplicate between agents and between page-owned and agent-owned, but not between
two pages. And the asks are cut **by kind of write, not by button**: eight calls
across the three screens came down to four asks, because two buttons that end in
the same idempotent write are one ask with two callers.

**Worked example** —
`framework/backend/Pages/Communications/AbstractHilosCommunicationsDeliveriesPage.php`.
`handleRetry()` sends `HilosSignalConstants::HILOS_DELIVERY_RETRY` with a
`DeliveryRetrySignalData` carrying the delivery id beside the handover fields
(reply name, accept key, request id, action, success sentence) through
`HandoverGatekeeperTrait::forward()`, which calls `deferActionReply()` only when
`currentActionRequestId()` is not null — an untracked submit owes no ack. The
library does not write the row. It reads the identity the row was saved with,
finds its owner through `DeliveryOwnerResolver::forRetry()` and passes the
request on to the channel or shard as a `NotificationDeliveryRetrySignalData`,
with the page's handover fields unchanged. Only a request it could not pass on
is answered by the library, with `HandoverAnswerSignalData::to($ask, $refusal)`.
Otherwise the owner of the row judges it where it writes it — the freeze, the
saved coordinates, the shard, and the status in the reset itself — resets it in
a transaction of its own and sends the one answer straight to the page under
the reply name it was given: one answer per request, from whichever side ends
it. `HandoverGatekeeperTrait::answerHandover()` turns the answer into the ack in
three branches: `sendActionSuccess()`, `sendActionFail($done->error)` with the
failure's class and text beside it on an ADMIN page, and for an untracked submit
the overridable `answerUntracked()`, whose default is
`sendToUser(SignalConstants::ACTION_ERROR, acceptKey, new
PageActionErrorSignalData(...))`. The reason is a string,
`HandoverAnswerSignalData::$error`, which is what statement 3 asks for; whoever
answers builds it with `Hilos\Core\Action\ActionRefusal` — `said()` for a
sentence of its own, `fromThrowable()` for a failure, which passes the same door
a page action's failure does.

The writer may accept an ask with a domain reply through
`HandoverAnswerSignalData::accepted()`; the gatekeeper relays its wire form
unchanged through `RelayedActionReplyDTO`.

*On who the write belongs to* (HIL-1001). **Whoever asked travels with the ask,
and the receipt of the ask stamps the write with them.** A write the gatekeeper
performed itself carried the person who pressed the button as its origin for
free, because the page runs in the worker serving that connection; the writer
runs where no connection is served, and without the origin the person's own
change reaches their table as a stranger's — no own-row highlight, and a removal
held behind Apply instead of collapsing at once. So an ask implements
`Hilos\Core\Action\HandoverAskInterface`, which obliges it to carry the accept
key and the request id beside the reply name, and the worker's agent-signal
dispatch (`WorkerManager::handleAgentMessage()`) runs the writer's handler inside
`ExecutionContext::withOrigin()` for every frame implementing it. **A library
never calls `ExecutionContext::withOrigin()` itself**: the stamp belongs to the
receipt, so the next library gets it by declaring its ask, not by remembering a
call. The interface is also what opts a frame in — an agent signal that does not
implement it is dispatched exactly as it was.

### When A Name May Live On The Library (HIL-824)

The neighbour above answers when a name may NOT travel to the owner. The positive
half is this: **a name may be declared on a library when its right is no stronger
than "you have a session" AND no page could own the action.** Both halves, not
either.

`HilosSignalConstants::HILOS_IMPERSONATE_STOP` is the worked example, because it
is the one that has to argue the second half. While a takeover is on, the
effective user is the non-admin target, so no admin page is guaranteed to be
under the control — it lives in the SDK shell's impersonation strip
(`framework/frontend/*/src/HilosLayout.*`, HIL-1064). Its right passes the first
half too: the administrator to go back to is read off the session's own marker,
so ending a takeover is allowed to whoever is inside it, exactly as signing out
is. Its answer rides the session state frame, as the sign-out's does: the request
id travels through the rebind, so the ack leaves behind the restored identity.
`HilosSignalConstants::HILOS_LOGOUT` is the plainest form of the same, and the
three session-toast controls are the same again.

**The accepting page answers even when only the project can perform part of the
write.** Account merge follows a two-step browser outcome: the framework
single-user ADMIN page owns `HILOS_USER_MERGE`, forwards `HILOS_ACCOUNT_MERGE` with
`HandoverGatekeeperTrait`, and completes the tracked action when the sessions
holder accepts the durable operation. The page then observes that operation;
its final outcome is separate from acceptance. Registered project owners move
their own rows through the existing account-operation assignment route. The
project does not mint a second action or ack name merely because it contributes
rows to the write; the gatekeeper still owns the browser outcome. The card's
admin-rights, block, deletion and takeover actions use the same handover: the
sessions library writes rights, blocks and the takeover, and the users library
schedules or cancels deletion; the ADMIN page answers each press.

For the live [split merge](account-operations.md#merge-cutover-and-observation),
the tracked action's success reply means acceptance and carries `{operationId}`.
The operation's saved observation, waits and safe refusal arrive in the first
`page_response` and live standing updates (HIL-2003; see
[the card carriers](account-standing.md#the-wire)). The outcome is read from
that operation's live carrier: success requires `state=end` and
`outcome=completed`. A lost action reply does not establish an outcome. This
card read path stays read-only while the live production callers use the
operation path connected by HIL-1999.

**An operation with two entrances: the gatekeeper's lock closes the browser one
only.** The writer keeps its own check for the entrance that has no page. The
impersonation is the case: `AbstractSessionsLibraryAgent::assertImpersonationAllowed()`
— the framework's check over `hilos_user` since HIL-1197, and over the impersonation
settings since HIL-1170 — stayed where it was after
the page took the name, because `CliCommands::IMPERSONATE_START` reaches the same core
from a command socket, where there is no level to check and the check is the only
judge. A check that duplicates a page level for the browser is not a redundancy to
clean up — it is the other entrance's whole lock.

**The deviation this leaf repaired, so the next session operation copies the rule
and not the exception.** `hilos_impersonate_start` sat in the sessions library's
`AGENT_ACTIONS` from HIL-729 until HIL-824, closed by an administrator check the
library asked the project for. It failed the first half of the criterion above —
only an administrator may take a person over, which is more than "you have a
session" — and it had been read as a precedent, because it was the first session
operation with two entrances and the shape it wore was the one the next operation
would copy. HIL-824 moved it onto the people list, `AbstractHilosUsersPage`; since
HIL-1170 it stands on the person's card, `AbstractHilosUserPage::ACTIONS`, with the
ADMIN level that closes it, and the library performs the write on
`HILOS_IMPERSONATE_REQUEST`, answering `HILOS_IMPERSONATE_DONE`. The wire name did
not change: `PageSignalRouter::resolveActionHost()` asks the agent's own actions
first and the static action-to-page map second, so the browser sends the same
string either way.

The absolute sentence of the neighbour subsection — no "unless the owner can
reproduce the check" — is not softened, not scoped and not rewritten by any of the
above. A discriminator in front of it ("does the operation rewrite the asker's own
session or somebody else's data") was proposed while this leaf was designed and
refused by the owner: a general rule is not bent for one feature, the feature is
brought to the rule.

## Refusals

| Situation | What happens |
|---|---|
| iteration without a declared complete set | `CollectionNotFullyLoadedException`, naming the collection |
| no holder — quorum lost, or the library is between nodes | the list answers `SignalConstants::SUBSCRIPTION_PAGE_ERROR`; reads by key keep working, because they never needed the holder |
| the holder's node dies | the existing failover re-places it (HIL-183); the new instance calls `preloadAll()` again |
| rebalance | nothing moves a library to even out load. It is the single writer of its set, and `ClusterPlacement::moveVerdict()` allows its planned move (not in the code yet — HIL-2779) only from a confirmed state. See [Live cluster maintenance](daemon-lifecycle.md#live-cluster-maintenance) for placement and recovery. |

**An empty list where the holder is missing is forbidden.** `[]` is a statement
about the data — "there are no rows" — and a caller cannot tell it from "nobody
could answer". This is the same rule the incomplete-set refusal states, at the
subscription boundary instead of the collection boundary.

On quorum loss the library stops (HIL-176). Rebuilding client subscriptions after
a holder moves is part of the return-path precondition below, not a separate
mechanism.

## On A Single Node

The whole silhouette works on a single node today and needs nothing from the
cluster: `locate()` answers "here" for every agent, so `applyPlacement()` leaves
every destination local, delivery never touches the peer channel, no DB fact is
announced to anyone, there is no second node to hold a stale cache, and every
cluster precondition below is invisible. A single-node project therefore gets one
entity, one library, the read rule and the refusals immediately; what it does not
get is a holder on a node other than its own, which it has no use for.

This is also the honest warning attached to it: an approach validated only on one
node has not exercised a single one of its four preconditions.

## Open Preconditions, And Who Owns Them

Four things this approach depends on were missing, and none was built by the leaf
that wrote this page. All four were found by reading the code, and all four are
invisible until a second node exists. Three are now closed; the third is not.

1. **A cluster-singleton could not be placed anywhere but the leader — closed by
   HIL-667.** `WorkerServer::executePlacement()` still reuses the ordinary local
   start, but that start now reads the two axes rather than the daemon's
   leadership flag, and carries a bit no caller outside the class can set: a
   `SCOPE = CLUSTER`, `PLACEMENT = POLICY` agent comes up on a follower when — and
   only when — the start arrived down the placement path.

   **What the split did not lose along with the gate.** That gate was not only a
   placement rule; it was the only thing enforcing *one holder cluster-wide*.
   `WorkerServer::sendSignalToAgent()` starts an agent that is not running so it
   can deliver to it, and on a follower the gate is what refuses that start. An
   axis that let a `POLICY` agent start off the leader, applied naively, would let
   an inbound signal raise a second holder — a second truth source for the same
   collection. The replacement is named and in place: the placement path, not
   leadership, is what may host the agent, and every other start on a follower is
   refused rather than served. What such a refused signal should do instead is
   **HIL-629**'s question, not this one's.
2. **A signal crossed nodes only when the leader routed it — closed by
   HIL-668.** `nodeFor()` read the leader-side `PlacementRegistry`, so on a
   follower it returned null and the destination stayed local: the
   owner-to-holder announcement worked from the leader and silently did not from
   anywhere else. Of the two ways out the page named — followers learn
   placements, or the frame is relayed through the leader — the first was taken.
   The leader publishes its whole placement view (`placement_view`) whenever
   it changes and to every node that links, and the lookup answers from the registry
   it owns or, off the leader, from that published copy. A node that has not been
   handed one yet knows of no placement — which HIL-670 then made a distinct answer
   from "the agent is here", because the two had been the same null and the second
   reading delivered the signal into a node running no such agent.
3. **A row cached on one node was never invalidated by a write on another —
   closed by HIL-670.** DB sync used to reach this daemon's own workers and stop
   there, so a row this node had read by key stayed as it first read it, for the
   life of the process; a rename made elsewhere was invisible and nothing anywhere
   said so. The same four facts now travel the mesh as `peer_db_sync`, are applied
   by the receiving master and handed to its own workers, and go no further — one
   hop, as every other replica frame. No ownership is checked on arrival, which is
   the difference from the RT twin: the write already happened in the database both
   nodes read, so refusing the news of it would only leave this node disagreeing
   with the disk.

   **The border of the apply.** A change or a removal reaches a row the process is
   already holding, or it reaches nothing — which is what the intra-node applicator
   always did. A creation is the one fact with a choice in it, and a row created on
   another node enters only a collection that claims to hold the whole set
   (`Objects::isAllLoaded()`): that copy is what a list is drawn from, and a list
   missing a row that exists is a list that lies, while a lazy copy is entitled not
   to hold a row nobody asked for. Nothing is lost either way — the row is in the
   database, and a read fetches it. Which is exactly why a library's set, declared
   full by `preloadAll()`, is the copy that must take it.

   **A missed frame.** A live session retains a broadcast DB fact that passes
   the filter. An unscoped fact can wait across a cut. A collection-specific fact
   skips a peer whose departure cleared its interest. When a node session starts,
   each node re-reads its own copies of database rows —
   the master its own, the workers through `db_re_read`. A lazy collection forgets
   and fetches on next access; an eager one, and one declared full, reloads at
   once. Each new session costs a burst of queries, including a needless one for
   a brand new node that missed nothing.

   - Inside one [node session](transport.md#the-node-session), a link dialed
     after a cut carries the unacknowledged facts, including those admitted
     while the session had no writer.
   - Reconnecting or replacing a link in the same live session costs no re-read queries.
4. **An agent could not answer a client attached to another node — closed by
   HIL-668.** The one peer frame that carried a signal was addressed to an agent
   (`PeerServer::sendSignalToNode()`), while the reply to a browser was local, and
   `SignalRouter::applyPlacement()` said so in as many words. It no longer does.
   Every master announces the accept keys it holds, so a `WebSocketDestination`
   whose key belongs elsewhere is rewritten to a `RemoteClientDestination` and
   forwarded (`peer_client_signal`) to the node holding the socket, which writes
   it down the path it writes its own. A fan-out (`ws_all`, `ws_group`,
   `ws_all_connected`) has no address to rewrite — who receives one is answered by
   a node-local subscription registry — so it is carried to every node instead
   (`peer_client_fanout`) and each expands it against its own. The public API is
   untouched: application code still names an accept key and nothing else.

   **When a delivery fails.** A browser push that cannot be carried is dropped
   and logged. For a pending subscription that could not reach its serving node,
   the client's node raises `subscription_page_error` so the tab stops spinning.
   A confirmed signal to an agent returns one outcome to the originating master.
   After its session ends, sending again is the sender's decision.
   See [The Outcome A Sender Is Owed](transport.md#the-outcome-a-sender-is-owed).

All four are landed: HIL-667 for the first, HIL-668 for the second and the fourth,
HIL-670 for the third. The third surfaced while this page was being written and had
no leaf at the time.

## What This Approach Does Not Decide

The leaf that wrote this page delivers the approach and no executable code. Where
each piece lands:

| Leaf | Its piece |
|---|---|
| HIL-622 | the sign-in commands, placed onto the users library |
| HIL-627 | routing a subscription to an *instance* agent; a library needs none of it, being reachable by the existing `SUBSCRIPTION_AGENT_TYPE` |
| HIL-628 | raising an instance owner on demand and stopping it when idle |
| HIL-629 | delivering a signal to an agent that is not up yet — a library needs it for the same reason an owner does |
| HIL-630 | the person's own agent as a figure: raised on demand, asleep when idle, holding its row and set |
| HIL-1405 | the edits of one person's sign-in methods and passkeys, sign-in included, moved to that person's agent (built) |
| HIL-1406 | the edits of one person's second factor, a removal whose delay elapsed included, moved to that person's agent (built) |
| HIL-1407 | one person's step-up confirmations and the trust taken from their browsers, moved to that person's agent (built) |
| HIL-1408 | one person's notification marks, channel preferences and push unsubscribe, moved to that person's agent (built) |
| HIL-1409 | calling off one person's deletion request and their profile photo, moved to that person's agent (built) |
| HIL-632 | the instance-owner rule: [instance-owners.md](instance-owners.md) |
| HIL-946 | the settings library: one writer for a collection three admin screens write, and the first library that holds a write without holding a read |

Also outside it: the library base class and any framework code; the splitting of
the leadership flag (HIL-667, landed); the cross-node return path to a client (HIL-668);
edits to `BrowserContext` or any other existing reader; the mechanics of a
table's first window, which are the `windows` section of the subscription reply
([../signals/subscriptions.md](../signals/subscriptions.md)).

## Session Ownership

A session is standalone, and its writer is the sessions library — the holder
of authorization (owner's decision, 2026-10-11, HIL-1403). The question put to
the owner was whether a session needs an instance owner of its own; both of
the shapes offered are acceptable to the owner, and the one built today is the
first. Three questions are answered apart here, because a yes to one of them
is routinely mistaken for a yes to the others:

- **Whose set the session is in — nobody's.** `hilos_session` declares
  `Entity::SET_STANDALONE` with `_setRoot = false`
  (`framework/backend/Database/Entity/Item/Session.php`), and the decision
  keeps that declaration. A row is born on the handshake of an unknown token
  before anybody signs in, stays after the sign-out that reverts it to
  anonymous, and its `user_id` is nullable — a row that can fall out of a set
  was never in it
  ([Whose set the table is part of](../orm/entity.md#whose-set-the-table-is-part-of)).
  Do not move the session into the person's set to give it an owner. The trust
  a browser earns to skip the second factor is keyed by the pair of the session
  row and the person and sits in the PERSON's set
  (`framework/backend/Database/Entity/Item/SecondFactorTrust.php`), precisely
  because one browser serves different people over its life.
- **Who writes the session row — the sessions library, as it does today.**
  The holder of authorization creates the anonymous row on the first handshake
  and touches it on every one after; binds it to a person at sign-in by
  rotating the token in place, so `session.id` survives the rotation
  (`SessionActions::rotateTokenAndBindUser()`); reverts it to anonymous at
  sign-out; signs out every session of a person the erasure or a merge takes;
  and removes the rows nobody can present any more in its sweep
  (`hilos_sessions_expire`, every 15 minutes). An account erasure signs the
  person's sessions out and leaves the rows to that sweep; it does not delete
  them ([account-deletion.md](account-deletion.md)). This is the writer the
  `OWNS_DB` claim of `AbstractSessionsLibraryAgent` already names.
- **Whether the session has an agent per instance — not today, and
  acceptable later.** The second question of
  [Does A New Entity Need One](instance-owners.md#does-a-new-entity-need-one)
  answers no at present: the row carries the state of its authorization and
  the holder's memory about the browser — the pending step of a sign-in, the
  wait on a second factor, the closed-access card, the takeover marker, the
  device and address it was last seen from — all of it written by the holder,
  and no content edited by anybody but the holder was found. An agent per
  session keyed by the stable `session.id`, standing apart from the token that
  rotates and the person who comes and goes, is an acceptable future design
  and not a ruled-out one. It is a possibility and not a debt: no leaf is
  owed, and nothing here promises the work. Do not write it into the code as a
  TODO or a debt; the comments beside the Entity declaration and beside the
  `OWNS_DB` claim point here and say no more.

**The price of each shape, written down rather than hidden.** Keeping one
writer keeps every handshake, sign-in and sign-out of the installation in one
holder, and the load that holder can carry has not been measured; that is the
cost paid today. What an agent per session could bring is the spreading of
whatever work is moved onto it, and nothing more is claimed for it: the find
by token on every handshake and the creation of a row that has no instance
yet are set operations and stay with a library, so splitting the writer does
not remove the library, and a gain is proved by a measurement, not by the
split. What it would cost is named so that the leaf proposing it starts from
the bill: an address and an answer path for every operation handed to the
agent, the lifetime of an agent raised by a handshake and asleep between
them, and the meeting of per-session agents with the operations over many
sessions — the erasure and the merge in one transaction, the sweep, a block
ending every session of a person — and with the failures of each. That shape
needs an owner's decision and an interview of its own before any leaf is cut.

## Anti-Patterns

```php
// Wrong: one holder for several entities - the monolith at an earlier size.
public const array OWNS_DB = [
    ChatDbContext::bots => TruthSourceOperation::BY_KIND,
    ChatDbContext::users => TruthSourceOperation::BY_KIND,
];
```

One library per entity. Two entities in one holder cannot be placed
independently, which is one of the two faults this approach exists to answer.

```php
// Wrong: reading a set by iterating whatever this process has cached.
foreach (Hilos::$db->identities as $identity) {
    // a lazy key-only collection holds the rows this process happened to touch
}
```

Ask the holder, or query the database — `ObjectIdentities::listByUser()` is the
shape.

```php
// Wrong: loading the whole table into whichever process asked for a list.
if (!$objectCollection->isAllLoaded()) {
    $objectCollection->loadAllFromDB();
}
```

That is the holder's job, once, in `onStart()`. Everyone else asks it or queries.

```php
// Wrong: an empty list when nobody could answer.
return [];
```

Answer `SUBSCRIPTION_PAGE_ERROR`. An empty list is a claim about the data.

## Related

- [instance-owners.md](instance-owners.md) — whether an entity needs an owner per
  instance, the content edits it writes, and the operations its library keeps.
- [table-agents.md](table-agents.md) — the third figure: the agent that answers
  for a table's surface beside a library or an instance owner; its holder keeps
  the viewers' windows and reads without owning.
- [agent-lifecycle.md](agent-lifecycle.md) — `onStart()` / `onStop()`, agent
  identity, registration.
- [browser-source-fanout.md](browser-source-fanout.md) — how a source change
  reaches a browser once a holder answers for the set.
- [../signals/subscriptions.md](../signals/subscriptions.md) — one page
  subscription answers with everything the page renders.
- [account-operations.md](account-operations.md) — the approved research design
  of the split erasure and merge; the library creates, the owners write.
- `framework/backend/Auth/Library/AbstractUsersLibraryAgent.php` — the first
  entity library in code (HIL-622): the users library, its command groups, and
  the frames it hands a finished sign-in to the sessions library with.
- `framework/backend/Auth/Library/AbstractSessionsLibraryAgent.php` — the second
  (HIL-710): the sessions library, which owns the session set and the handshake
  that opens it. It is the worked example of *one entity, one library* against a
  neighbour — sessions left the users library rather than joining it, because they
  are hot where users are cold and the two have to be placed apart. What it does
  NOT own is the connection rows, so it speaks to the project holding them in two
  frames: `hilos_session_state` out, `hilos_session_rebind` back.
  A session row is born on the handshake of an unknown token and deleted only by
  this library's sweep (`hilos_sessions_expire`, every 15 minutes): a row whose
  expiry passed - the cookie slides with the row on every handshake and dies with
  it - and an anonymous row that never came back, seven days after its only
  handshake. A row with a live connection is never deleted. The deleted tokens
  and row ids go to the project in `hilos_sessions_swept`, sent only where an
  agent declares it, so a project can drop what it keeps per browser. Whose set
  the session is in, who writes it and whether it gets an agent of its own are
  decided in [Session Ownership](#session-ownership).
- `framework/backend/Notification/Library/AbstractNotificationsLibraryAgent.php` —
  the third (HIL-771): the notifications library, which creates notification
  and delivery rows and holds only `Add` on the deliveries — an admin retry is
  passed to the channel or shard that owns the row (HIL-1910) — brings a push
  endpoint into being or marks it gone, and only reads the channel preferences
  (HIL-1408).
  Marking a letter read, choosing a channel and dropping a device are the
  person's agent's. It is the worked example of a library founded on an entity
  that had *no owner at all* — the emit seam wrote from whatever worker called
  it, which held only while that worker happened to host an owner of something
  else — and of co-ownership by operation: a delivery channel agent updates
  and removes its own journal rows, including terminal rows selected by
  bounded-page retention. The library does not remove delivery rows.
- [languages-and-countries.md](languages-and-countries.md) — the i18n library: one
  library over the five tables of the language and country reference, because none
  of their rows is written without reading the others; it holds the whole claim,
  there being no instance owner beside it.
- [../antipatterns/action-outside-its-lock.md](../antipatterns/action-outside-its-lock.md) —
  what it looks like when an action's name follows the write to the owner and
  leaves its lock behind; the rule is *The Lock Does Not Travel With The Name*
  above.
