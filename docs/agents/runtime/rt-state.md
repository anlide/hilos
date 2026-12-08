# Runtime: RtState

`RtState` is the base class for individual runtime state items (rows in an RT collection).
Its `toArray()` method is a runtime sync row serializer, not a browser payload
contract. Browser-facing runtime state belongs in BrowserContext rows, typed
frontend state payloads, or signal DTOs.

## Structure

A picture the whole cluster shares but one process produces is not a runtime
row — it lives in the memory of its owner and travels by signal; see the rules
wider than logs in [../architecture/logs.md](../architecture/logs.md).

```php
final class MyState extends RtState {
    // Declare field name constants
    public const string userId = 'userId';
    public const string status = 'status';

    // Real typed properties; prefer them over magic-only @property docs.
    private(set) int $userId = 0;
    public string $status = '';

    // Factory methods
    public static function create(int $userId): static { ... }
    public static function fromRow(array $row): static { ... }

    // Required: collection key this state belongs to
    /** @return string Runtime collection key */
    public static function getRtCollectionKey(): string {
        return RtMyContext::myCollection;
    }

    // Required: unique id within collection
    /** @return string Runtime row id */
    public function getId(): string { return (string)$this->userId; }

    // Required: serialize runtime row for sync (not a browser payload)
    public function toArray(): array { ... }

    // Required: apply partial update
    public function applyDiff(array $diff): void { ... }

    // Do not add __get()/__set() for declared row fields.
}
```

## Whose set a row is in

A row class may name the field that cuts its collection into sets:
`public const string SET_VIA = self::userId;`. It is optional — the base is `''`,
a collection cut by no field — and only the class decides it; the agent that
claims a set names just the value (`OWNS_RT_SET`, `ownedRtSetKey()`). There is no
tree: the row carries its owner's key itself, and a null value is nobody's set.
The write doors ask `touchedSetKeys()`, the stored and the edited key of that
field, so a move to another set is refused to a set's owner. See
[../architecture/truth-source.md](../architecture/truth-source.md), *A Claim Over A Set*.

## Inheriting a framework row: stages and the composition template

Some runtime rows are declared by the framework and filled in by the project.
Connections are the one such row today (`Hilos\Runtime\State\Item\HilosConnection`
and the stage above it, `HilosSessionConnection`). Two rules govern them, and a
future inheritable row is expected to follow both.

**A project connects by inheritance, and declines a field by stage.** The
framework finds these collections by type, not by name — `RtContext::presenceSource()`
looks for the presence interface, `connectionsSource()` and
`sessionConnectionsSource()` for the state base — so extending the base *is* the
declaration "these are Hilos connections". PHP gives a subclass no way to drop a
property its parent declares, so "I do not carry that field" cannot be said by
removing it. It is said by standing on a lower stage:

| Stage | Row carries | Seams it unlocks |
|---|---|---|
| `HilosConnection` | `acceptKey`, `?int userId`, `connectedAt`, `bool probablyOffline` | `findAuthenticated()`, `findByUser()`, presence in the users table: `online`, `probably_offline` or `offline` |
| `HilosSessionConnection` | the above plus `?string sessionToken`, `?int sessionId`, `?int languageId`, `?int localeId`, `?string browserLanguages`, `?string connectionCountry`, `?string addressLanguage` | `findAllBySessionToken()`, the sessions library's read of a session's sockets, the session carry-over, the tab's language and region with what its browser asked for, the country of its connection and the language of the address of its page (`setTabLanguage()`) |

A new framework seam names the **minimum** stage it needs, never the fullest. A
project that has not reached that stage then lacks the *method*, so the gap is a
type error at the seam rather than an honest-looking empty result at runtime.
The stages are mirrored on all four layers — State item, State collection, View
item, View collection — so a project stands on one stage everywhere.

**The base half of the row cannot be skipped.** `fromRow()`, `toArray()` and
`applyDiff()` are `final` on the base. Creation and hydration mark the legacy
baseline after all stages finish. The project implements four yielding hooks:

```php
final class Connection extends HilosSessionConnection {
    protected function initOwn(): Generator { yield new RtWork(); }
    protected function hydrateOwn(RtRowReader $row): Generator { ... }
    protected function exportOwn(RtRowWriter $out): Generator { ... }
    protected function applyOwnDiff(RtRowReader $diff): Generator { ... }
}
```

Even an empty hook is a real `Generator` yielding `RtWork`. Initialization,
hydration, segmented export and patch run presence → session → project. Between
framework stages, `initBase`/`hydrateBase`/`exportBase`/`applyBaseDiff` chain through
`parent::`; a project uses its own hooks instead. Name project fields around the
base; never restate one.

Declare project field types in `OWN_FIELD_TYPES`. Read the shared fixed backing
through `rowValues()` and write one field through `setRowValue($key, $value)`;
`replaceRowValues($values)` installs a complete codec-prepared fixed descriptor.
Variable strings and lists hold `RtRowValues` leases, with native materialization
only in typed property getters and explicit legacy adapters. `readFields()`
validates and copies one stage through the row reader; `exportFields()` writes
its stored values with fixed property defaults. A project with extra fields also
overrides `rowFieldDefaults(): array`, returning the parent defaults followed by
its own fixed defaults in export order. This metadata describes existing typed
properties; it does not supply defaults for missing required incoming fields.
The legacy `toArray()` reads the declared properties in base then project order;
it preserves native keys and values without becoming a resumable-path fallback.

`rowCodec()` binds the concrete project class. Its restore prepares a row without
marking a baseline, and its patch validates an invisible clone before replacing
the target's fixed descriptor. Neither operation announces a source change.
The legacy `applyDiff()` keeps sequential field mutation and its existing
refusal behavior. Other `RtState` subclasses may keep their legacy APIs;
`rowCodec()` explicitly refuses a subclass that has not supplied a codec.

`create()` is the single exception to `final`: the session stage widens its
signature with the token and session id, and a `final` method cannot be overridden. It is
`final` on the last stage, so a project never overrides the factory.

**A project that serves pages must stand on the base.** Non-empty `PAGES` means
browsers subscribe, which means there are connections; the deferred activation
check refuses a runtime context that answers `connectionsSource()` with null.
A headless project (`PAGES = []`) is asked for none.

**`probablyOffline` is a base field with one writer (HIL-1566).** It says the
browser socket stayed silent past its liveness window and is doubted though still
open. The row stays registered and counted either way; the flag only qualifies it.
A new row starts `false`. A full row reads it with `requireBool`, so a row that
lost the key or carries another type is refused like any broken base field, and a
diff reads it with `patchBool`, so a diff about another field leaves it as it was.

- **The owner writes it, the master reads it.** The owner of the connections
  collection writes the flag through the item action `setProbablyOffline()` of
  `HilosConnectionActions`, when the master's `connection_liveness` signal reaches
  it ([../signals/routing.md](../signals/routing.md)). The handler runs as the
  addressed agent, so the row's own write check holds that agent to its claim: the
  agent that answers the lifecycle signals must be the one that owns the
  collection. Writing the value the row already holds is no change and sends no
  sync. The master never writes the flag: it reads the row from its process copy
  to find a transition the owner missed and tell it again
  ([../architecture/event-loop.md](../architecture/event-loop.md#browser-socket-liveness)).
- **A project writes nothing for it.** The signal handler, the action and the
  presence reading are the framework's, so a project only keeps its own fields
  named around the base ones.
- **Presence has three states.** `HilosConnections::summaryForUser()` answers
  `offline` when no connection is counted, `probably_offline` when every counted
  connection is doubted, and `online` otherwise: one socket still answering is a
  person who is still here. A doubted connection stays in `onlineSessionCount`
  until it closes. The doubt is not the freshness of a replica (`stale`): a copy
  can be fresh and doubted, or frozen and trusted.

## Local row bindings and frozen descriptors

Migrated framework and demo rows use the common process-local `RtRowBinding`.
A stable state handle replaces immutable `RtRowDescriptor` values; its incarnation
is independent of its textual id. `draftRow(): static` clones the binding while
retaining immutable pages and baseline. Codec patching remains the validation
owner, including the immutable rows whose patch is deliberately a no-op.

`freezeRow(): RtFrozenRow` captures values and baseline without serialization,
property materialization or `getId()`. Its `export()` and `exportBaseline()` write
the captured descriptors through `RtRowWriter`; `prepare(RtPreparedIdentity)`
prepares a record for the isolated version store. `changes(RtRowArena)` builds
segmented `RtRowChanges::diff` and `previous`. All three preparation operations
are generators driven with `RtWorkBudget`; cancellation releases page references
through the arena's retirement lane, including abandoned nested comparisons.
Frozen holds are charged as Snapshot; baseline history is charged as Ordinary.
Only the fixed codec schema is copied when a descriptor acquires its root leases.

`markRtSyncBaseline()` retains immutable backing for migrated rows. `sync()` of a
migrated row compares its values with that baseline on the segmented pages
(`frozenValues()->changes()`) and hands the changed fields and their previous
values to the signal as they are: neither the row nor the baseline is
materialized. `touchedSetKeys()` stays an explicit synchronous compatibility
boundary: a short-lived view reads the captured baseline through the same typed
properties, without retaining a native baseline graph. Legacy-only subclasses
keep their existing synchronous behavior, `sync()` included, and explicitly
refuse the binding/frozen doors. Implement the codec and fixed backing/default
metadata before using those doors.

Each `RtStates` keeps a committed selector of its rows: membership in insertion
order and the immutable values each row was last committed with. Every
membership change and every `sync()`/`markRtSyncBaseline()` of a row standing in
the collection commits there (`RtStates::noteCommittedRow()`); the row is
carried by reference to its own pages (`RtState::carriedRow()`,
`RtRowDescriptor::carry()`), one entry per field, and only once a holder is
found. Under an open transaction the change is prepared on the level whose
rollback undoes the live write - the innermost level that has not failed - and
installs at its commit; a rollback forgets it. `versionCut()` freezes the
selector at one point, and `RtSnapshot::capture()` reads that cut. A snapshot
generation is staged beside the live rows (`openStaging()`) and installed on the
collection's resolution root (`installStaged()`); from then on a row handle
resolves its values through that root. A new row with the same id receives a
different incarnation; frozen readers never resolve a replacement by textual id.

Pages are retired, not freed at once. A synchronous write door retires what it
released itself before it returns; everything else waits in the process arena's
shared queue for the RT pass - the master's dispatch rounds and a worker's RT
pass - which advances it by the retirement share of each round. A process without
an RT pass, a command or a test, has its outermost door retire that queue too.

The share alone does not keep up with a burst - agents stopping and starting by
the dozen release far more between two rounds than it retires - so the shared
queue has a bound. Beyond `RtRowArena::SHARED_BACKLOG_RELEASES` releases, or
beyond `SHARED_BACKLOG_BYTES` logical bytes awaiting retirement (released roots
not begun and the graphs being retired), the excess is retired by
`RtRowArena::retireExcess()` before the share: the master calls it once at the start
of every dispatch pass, before its rounds, and a worker at the start of every RT pass,
outside any door. The count
catches a burst of small values,
whose cost is the releases and pages themselves; the volume catches a few large
values, which stay far under the count while the share takes them 8 KiB a round.
The excess grows with the burst and a round must not, so one call spends at most
`EXCESS_RETIREMENT_STEPS` steps and `EXCESS_RETIREMENT_BYTES` bytes; what it
leaves keeps the queue pending, and the pending queue keeps the next pass cued -
the master's dispatch through `DaemonManager::wakeRetirementRemainder()`, a
worker's loop through `WorkerManager::rtPassOwes()`: a pass that ran out of time
with the queue pending keeps the loop off its socket wait, and the next pass comes
after the loop's short active sleep (`ACTIVE_PASS_MICROSECONDS`), whether a frame
came or not - so the passes bring the queue back to its bounds without waiting for
traffic. The bound and the limit are the same in both
processes: a worker back from a freeze takes its agents' releases by the hundred
thousand.

What a worker's agents release after its pass - on the ticks behind it - is no
debt of that pass: it caps the socket wait at 100 ms, as the other maintenance
guards do, and the next iteration's pass retires it. Taken for a debt, an agent
that released rows on every tick held its worker on the short sleep for good, and
every agent of that worker ticked ten times as often (HIL-2056).

## Writing to state

State fields must be real typed properties so PhpStorm and static analysis can
resolve code like `$this->stateCollection[$id]->status`. Prefer plain public
typed properties for mutable RT fields. Use PHP 8.4 asymmetric visibility for
immutable ids:

```php
private(set) int $userId = 0;
public string $moderationMessage = '';
public int $moderationUpdatedAt = 0;
```

Use PHP 8.4 property hooks only when a field needs normalization or invariant
logic:

```php
private string $moderationMessageValue = '';

public string $moderationMessage {
    get => $this->moderationMessageValue;
    set => $this->moderationMessageValue = (string)$value;
}
```

Do not mirror declared RT fields through `@property`, `__get()`, or `__set()`.
Those hide the actual row shape from the IDE and make action code depend on
runtime magic. Keep magic access only as a framework fallback for unknown
dynamic access.

Inside `Runtime/` item actions, a write hands its values to the door that admits
them before the row changes, `applyDiffWithSync()`, keyed by the row's field
constants:

```php
$this->ensureCanWrite();
$this->applyDiffWithSync([StateFoo::status => $newStatus]);
// right, draft, admission, one-swap publish, RT_SYNC_UPDATED - at the commit under an open transaction
```

Or use an item **Actions** class when the caller has the collection key:

```php
Hilos::$rt->connections[$acceptKey]?->actions->setUserId($newUserId);
```

The door judges the right - for the set the edited row stands in as well - takes
the whole diff on a draft of the row, so a refused field publishes no field,
prepares the update as one immutable operation and admits it on the source's
ordinary FIFO; only then is the draft published in one swap and synced. A full
FIFO refuses with `RtWriteBackpressureException` while nothing has changed, and a
diff that changes nothing reserves, publishes and sends nothing. A write that
grows a list hands a segmented diff (`RtState::appendedListDiff()`): the list the
row holds is neither materialized nor spread. Collection actions write a known
row the same way through `applyDiffToState()`.

Synced, the operation travels to its readers on the link's ordinary RT stream, in
parts. What the link carries after it is read on the other end behind the whole
write only when the reader acts on it trusting the write is applied - see
[What waits behind the writes](#what-waits-behind-the-writes).

Assigning typed fields and calling `sync()` afterwards is not a write an action
makes: such a write has no values to admit before the row changes, and the late
`sync()` never refuses for want of room. Do not expose arbitrary `applyDiff*()`
methods as public actions either - the doors are protected, and an action names
the fields it writes. A state's own `applyDiff()` is for inbound RT
synchronization after another worker already made the write, and for the
doors' drafts.

A terminal transition - the values an ended run, a lifted freeze or a stopped
owner leaves a row with - goes through `applyDiffAsCleanup()` instead, and the
rows a stopping owner leaves behind through `removeAllStatesAsCleanup()` (one
row: `removeAsCleanup()`). They take the bounded service reserve of the source's
FIFO and are never refused for want of room: one the reserve cannot take now is
owed by the row's identity and retried through the same door as the FIFO frees,
the last one owed for a row wins, and a later ordinary write of the row
supersedes it. A caller never handles a backpressure refusal there, so a full
FIFO does not leave a run "going" for ever; an owner stopping while one is owed
reports its stop only behind the write that pays it.

Collection actions may create rows or operate on the whole collection. Do not
add a collection action that accepts a runtime row id to update or delete that
one row. Load the item by key and put the write on that item's actions.

Collection actions expose `$this->stateCollection` as a typed magic property for
create, ensure, clear, and bulk logic that legitimately owns the collection.
Repeat the concrete `@property-read` annotation on every collection actions
class; the base generic documents the contract, but PhpStorm often needs the
local annotation:

```php
/**
 * @extends RtActions<ViewChatUserState, UserStates, StateUserStates>
 * @property-read StateUserStates $stateCollection
 */
final class UserStatesActions extends RtActions {}

$this->ensureCanWrite();
$this->applyDiffToState($this->stateCollection[$userId], [StateChatUserState::lastOutboundSubmittedAt => 0.0]);
```

Concrete `RtStates` subclasses should also narrow `get()` and `offsetGet()`:
`get()` returns `?StateFoo` and accepts nullable IDs for optional lookups, while
`offsetGet()` returns `StateFoo` and throws when the row is missing. This keeps
`$collection[$id]` usable for required rows and lets PhpStorm resolve declared
state properties without falling back to `?RtState`. Never cast a nullable
state key to string before deciding whether it is absent; `null` must not
address the empty-string state key.

An abstract generic base such as `HilosConnections` names no state class of its
own; the project collection that sets `STATE_CLASS` is the one that narrows.
Checked automatically: `COLLECTION-ITEM-NARROWING`, see
[automated-checks.md](../code-style/automated-checks.md).

Which rows a collection holds changes only through the base `RtActions` methods
— `addStateToCollection()`, `removeStateFromCollection()`, `clearAllStates()`,
and the item's `remove()`. The backing collection's `add()` and `remove()`
announce membership changes through `SourceChangeBus`: `ViewCacheSubscriber`
repairs the local view cache, and `OutboundRtSyncSubscriber` queues
`RT_SYNC_CREATED` / `RT_SYNC_DELETED` for a `LocalWrite`. `offsetSet()` and
`offsetUnset()` call those same methods. `clear()` announces nothing;
`clearAllStates()` queues a deletion for each row and clears the view cache.

A caller that reaches past the base actions —
`getStateCollection()->remove($id)`, `unset($stateCollection[$id])`,
`$stateCollection[$id] = $state` — still announces the change, but skips the
truth-source check for the operation and the row's set. The actions are where
that permission is checked; bypassing them lets a second writer mutate the
store. A direct `clear()` also loses the per-row deletions and cache clear.

Four files change a **mounted collection's** membership directly, and the list
is closed: `Runtime/View/Actions/Collection/RtActions.php` and
`Runtime/View/Actions/Item/RtActions.php` are the base methods themselves, while
`Runtime/RtSyncApplicator.php` and `Runtime/RtSnapshot.php` apply a change this
process did not decide — an incoming sync or a snapshot. Their point mutations
run inside `SourceChangeBus::whileApplyingRemote()`: announcements repair local
views, but the outbound subscriber does not send them back to the network. The
snapshot's whole-collection `clear()` stays silent and its caller clears the
view cache explicitly. `RtStates` owns the ordered row backing. A concrete
collection narrows a lookup with `filterStates()`. Changes to membership go
through `add()`, `remove()` and `clear()`. A snapshot import builds a backing
in portions and installs it together with its selector and marks.

Unmounted stores are outside that list. `HilosConnections::forUser()` builds a
detached copy with `$stateCollection::init()` and fills it row by row: it holds
the same row objects and is a read surface, not another write path into them.
`AbstractOAuthAgent` also keeps an unmounted `OAuthPendingLogins` pool for its
own pending exchanges. Neither store has a collection name, so its `add()` and
`remove()` publish no announcement.

The restriction on direct membership writes is checked automatically:
`RT-STATE-MUTATE`, see
[automated-checks.md](../code-style/automated-checks.md).

### What waits behind the writes

A frame written on a link after an RT write goes in its turn behind that write
when the receiver, acting on the frame, relies on the write being applied there.
The sender holds the frame until the write's last part or skip is staged for
the physical writer (`RtSyncStreamChannel::writeInTurn()`). The receiver
applies the write before it hands the frame on: a master holds such a frame of a worker while its stream
reads (`WorkerClient::waitsForRtSyncStream()`), a worker holds such a frame of its
master the same way (`WorkerManager::nextDaemonMessage()`), and a node queues such
a frame of another node in its master's effect queue behind the read of the write
(`DaemonManager::deliverSignalToAgent()`). A worker and a node name the set once:
`WorkerManager::readsBehindRtWrites()` and `PeerLink::readsBehindRtWrites()`. A
master writing to a worker has no such list: each caller that writes a frame of the
set puts it through the link's one door, `WorkerClient::sendInTurn()` -
`WorkerServer::sendSignalToAgent()`, `DaemonManager::walkWorkerFrame()`, and the
link's own `WorkerClient::sendAgentStart()`, `sendRtStaleness()` and
`sendNamingAgent()`.

For node-to-node frames, the nine types marked `after: yes` in the
[transport table](../architecture/transport.md#delivery-class-of-every-message)
keep this sender-side wait today. The `after` wire field and the receiver's
hold are still future work.

| What the receiver relies on | Worker → master | Master → worker | Node → node |
|---|---|---|---|
| (a) A signal to an agent | an agent's signal | a signal to an agent (`DaemonAgentMessageDTO`) | `PeerSignalDTO`, but the budgeted portion of an upload |
| (b) Work or a role is over, and another may start writing the same rows | the release of what a stopped agent owned in RT, the report of its stop | an agent's start (`AgentStartDTO`) | the status of an agent of the node (`PeerAgentStatusDTO`), the report of what the node hosts (`PeerPlacementReportDTO`), the claims of its agents (the `rt_claims` topic), an order to place an agent (`PeerPlaceAgentDTO`) |
| (c) An answer confirming the work is done | an agent's command reply, the outcome of a cron rule a console asked to fire, the response to a browser's handshake and what goes to the same socket behind it | - | a forwarded command reply (`PeerCommandReplyDTO`), the answer to a node's announcement of what it reads (`PeerSourceInterestAnsweredDTO`), behind the snapshots it owed |
| (d) A decision that reads RT | an access re-decision of pages - by user, by connection, by session | the relays of those re-decisions | an access re-decision of pages (`PeerPageAccessReassessDTO`) |
| (e) The freshness the write gave back | - | the thaw of a row (`WorkerRtStalenessMessageDTO` without a moment) | - |
| Only behind a waiting frame of the same agent | the report of its start or stop | its stop, the answer to its protected-mode entry, the verdict on its re-hydrate announcement | a placement verdict (`PeerRequestOutcomeDTO` carrying `PeerPlacementVerdictDTO`) |
| Only behind a waiting placement frame | - | - | a placement query (`PeerPlacementQueryDTO`) behind a waiting place, stop or query |

At the node, stop and restart also wait behind a frame of the same agent or a
placement frame already waiting on that connection (place, stop or query).
Membership topic frames enter control immediately, without waiting behind an
RT write. A receiver-side hold for the `placement` group is described in the
transport specification and is still ahead. Everything else goes at once with
respect to the write-behind rules,
and may reach the other end first:
transport control - ping and pong, heartbeat and votes, the clock, membership and a
node's leave; the stream's own frames - an RT snapshot is an
operation of the stream, cut when the stream takes it, and so already in its turn;
the requests and queries for a snapshot (`PeerRtSnapshotRequestDTO`,
`PeerRtSnapshotQueryDTO`) and the announcement of what a node reads; snapshots with
a cut of their own - replica offers, the placement view, the browser connections a
node holds; DB sync and re-hydrate; uploads; HTTP replies and the
answers to browsers, which read no RT - all but the response to a browser's handshake,
which waits in row (c): the browser acts on it with frames judged against RT, joining
its groups on a worker that reads who the socket is from its copy of the connection row
the agent wrote right before the response; the other lifecycle reports,
placement queries with no earlier placement frame waiting on that connection,
cron
and system signals; a row's freeze; and protected mode, which cuts by its own quiesce
and sync. A reader that must see a write before it acts is told by a signal to its
agent.

A replacement of the link moves nothing: the RT stream and the frames waiting behind
its writes are the node session's (`PeerNodeSession::writeInTurn()`), and the
session's new writer carries them on from the same place
(`PeerNodeSession::attachTo()`). What went out and is not answered is kept as bytes - the last part of every operation
waiting for its closing answer, a skip waiting for its own, the part waiting for its
`next` - each with the session position already admitted to the old writer when it
was written. On the new writer the kept parts and the session's numbered frames go
out again in the order the old link carried them (`PeerSession::attach()`), and the
stream goes on where it stood: a write or a snapshot already begun is not begun
again, and no snapshot is canceled or sent in its stead. A frame waiting behind a
write not yet staged waits in the session's stream, with a writer or without one, and
only the end of the session surrenders it (`PeerServer::onSessionEnded()`). The waits
for the stream's answers end the same way: neither a replacement nor the close of the
replaced link ends one. Upload positions and unacknowledged frames also belong to the
session; the physical writer releases its byte charge when it removes or drops its
staged bytes.

The receiving side needs no fence of its own. The replaced connection parses nothing
more (`PeerLink::markReplaced()`): what it had read and not parsed, and whatever it
reads after, is dropped. What it carried and the node had not taken comes again on the
new connection - the session's numbered frames from the position the handshake names,
the RT stream's parts not answered yet by the stream's own repeat - in the order the
old one carried it and ahead of anything new, and the receiver answers a repeat of what
it already took instead of applying it twice. So what the old connection carried
applies before what the new one carries, once, and a frame that waited behind a write
is handled after it: what the old connection parsed already stands in the master's
effect queue ahead of whatever the new one parses - the same queue that keeps the order
on one connection. As on one connection, a signal is not promised ahead of the next
write: a pump already queued in that queue takes a write that came after the signal.
An unnumbered frame the old connection had not parsed is lost, as its class allows.

What names an agent keeps its order too. A master writing to a worker puts what it
writes for an agent a waiting frame names - its stop, the answer to its protected-mode
entry, the verdict on its re-hydrate announcement - behind that frame
(`WorkerClient::sendInTurn()`), so the worker never stops an agent ahead of a signal
sent to it before, or ahead of its start; the worker holds such a frame on receipt the
same way. An agent's start waits on its own: the worker applies a streamed write to a
row whoever holds it, so a write of the old instance read after the start would hide
from the new one what the old one wrote, and land over what the new one writes. A node
writing to another puts a stop or a restart of an agent behind a frame naming the
same agent - a signal to it, its status, an order to place it - that still waits
(`PeerLink::sendFrame()`), and an order to place an agent always waits: the new
instance reads and writes the rows the old one wrote when it ran on the sending node.
The receiving master acts on a stop, a restart or a placement as it reads it; a signal
it read before and still holds in its effect queue behind the read of a write is not
ordered against them. A report of an agent's start or stop goes, on both ends, behind
a waiting report of the same agent, so an agent restarted on one worker is never read
as started ahead of its old stop. What names a socket keeps its order the same way: an
answer a worker writes to a socket whose handshake response waits - the rotation ticket,
the answer to its sign-in - goes behind that response on the worker and on the master
(`WorkerManager::orderKeyOf()`, `WorkerClient::orderKeyOf()`), so the browser never reads
it ahead of who it is. A worker writes the release of what a stopped agent owned in RT, followed by
the report that it stopped, once the writes of its `onStop()` are handed to the
stream (`WorkerManager::notifyAgentStopped()`) and once a cleanup its FIFO still
owes (`applyDiffAsCleanup()`, above) is paid or no longer owed - the agent keeps its
RT claim until then, and a worker leaving lets such a release and report go with
the debt unpaid. A worker that dies sends neither: the master lets go of what its
agents owned, and the placement hears they stopped, behind the writes the link has
already handed the dispatch (`WorkerClient::onClose()`); what the stream took and
had not read through by the close is refused, not handed on. The master reads the
report behind the old instance's writes, so never reads a write of that instance
after it. On a report it awaits - it stopped
the agent itself - it starts the agent on another worker only once its dispatch has
handed the writes it read before the report to the workers' streams
(`WorkerServer::noteWorkerStopReport()`): the start then goes on that worker's link
behind the old instance's last write, and a start asked for meanwhile waits for them
too. A link that closes lets the starts it held go the same way, behind the writes
read from it, whether its worker reported the stop or left without the report
(`WorkerServer::removeClient()`). A link that leaves holds the start of every agent
lost with it the same way, behind the writes read from it
(`WorkerServer::holdStartsOfLostAgents()`): the node starts some of them at once,
with no one asking - its per-node agents, the leader's singletons. A stop the master
did not ask for - the agent stopped itself or went idle - holds its start the same
way. The master drops the agent's claim, and the cluster's placement hears of the
stop - and may start the agent on another node - behind the same writes: only once
the master's dispatch has handed the writes it read before them to the peers
(`AgentManagerDaemon::handleRtSourceReleased()`, `handleAgentStopped()`) - a write
is announced to the peers only while an agent of its node owns the collection, so a
claim dropped ahead of the agent's last writes would keep them from the other
nodes. A claim the agent reports anew meanwhile stands. A node's word that an agent
stopped - its status to the leader, the leader's own note of an agent it hosted, the
report of a node that fenced itself - leaves only once every live node session
has answered the RT operations the node handed it before
(`PlacementMesh::afterRtWritesAnswered()`, `RtSyncStreamChannel::afterAnswered()`) - a
snapshot the node handed a session's stream before counts among them: it is answered
once the peer published or refused it, and an operation dropped before its first part
counts at once. The wait counts the operations taken before it; a later write does
not extend it. A cut or a replacement of the session's link ends no wait: the stream
goes on on the next link, and its answers come there. The end of the session ends
it, as does an answer to its last awaited operation; no timer does. On the leader's order
the answer first waits for the worker's report of the stop
(`PlacementExecutor::revokePlacement()`).

A row's freshness travels with the writes it depends on. The master lifts its own
mark at once, and writes the thaw to the workers that read the row only once the write
that lifted it is handed to their streams - a row delta, a hand-over, a holder offer,
a worker's own write, or the snapshot that gives a held row a base again, whose apply
may still wait in the effect queue (`DaemonManager::thawOnWorkers()`) - so the thaw
goes behind it, and the worker holds the thaw until the write is applied. A freeze
goes at once, and takes its rows out of a thaw still waiting on the link
(`WorkerClient::sendRtStaleness()`); written after the freeze, that thaw would undo it.
On the master-to-worker link the sender also includes the freeze's effective moments
in the existing `staleRows` of every snapshot of that collection whose first part has
not left, including one whose encoder has already begun; its row cut stays unchanged.
A freeze that comes before the thaw is written keeps its rows out of it as well: the
thaw names only the rows not frozen here again by the time it goes.
A worker holds a freeze behind a thaw of the same collection it still holds.

### Replacing a row

`add()` over an id the collection already holds replaces the row in **this
process**, and the local views follow. The announcement goes out as a creation.
A copy in another worker, on the master or on another node that already holds
the id ignores that creation (`RtSyncApplicator::applyCreated()`), keeps the old
row, and applies every later diff to it.

**Replace a row through `removeStateFromCollection()`, then
`addStateToCollection()`.** The removal and the creation are two events every
copy applies; `HilosCodeSendAttemptsActions::start()` is the example. Writes
applied from a sync or a snapshot are the copy itself and are outside this
replacement rule. A replacement is a compound write, so it runs under one
transaction (below).

### A compound write runs under one transaction

Each door reserves its own operations on the source's FIFO before its row
changes. An action that writes through more than one door - a replacement, a
removal and a patch, several creations - is a compound, and outside a
transaction its first door's write stands while a later door may still be
refused: every copy then holds half of it. **Run a compound under one
transaction**: inside the caller's when it holds one, otherwise under one of its
own - `Database::transactionStart()`, the doors, `Database::transactionCommit()`,
and `Database::transactionRollbackSilent()` on any failure before rethrowing. A
refusal then takes the rows and their reservations back together, and the
announcements leave only at the commit. A transaction that touches only the
runtime sends no SQL. `HilosCodeSendAttemptsActions::start()` and
`HilosProfileNameChangesActions::open()` have this shape; `clearAllStates()`
reserves its whole compound at once and needs none. The framework joins a
caller's transaction and never nests one ([../orm/transactions.md](../orm/transactions.md)).

## Reading a row: required, optional, and a patch

A runtime row was written by `toArray()` on another node, so reading it back asks
one question per key, and there are exactly three answers a field can have. Never
a fourth: a default minted in place of a value that did not arrive hands every
reader below it a value nobody sent. `RtState` carries all three families as
`final protected static` readers, so the state declares which contract a field
has by which reader it calls.

| Family | Key absent | Key holds `null` | Key holds another type | What the field is |
|---|---|---|---|---|
| `require*` | refuses the row | refuses the row | refuses the row | the state cannot be built without it |
| `optional*` | reads `null` | reads `null` | refuses the row | it is legitimately empty |
| `patch*` | leaves the field as it was | reads its own `require*` / `optional*` | refuses the diff | a partial update did or did not carry it |

Full-row readers are `requireString`, `requireInt`, `requireFloat`,
`requireBool`, `requireArray`, `requireStringList`, `optionalString`,
`optionalInt`, `optionalFloat`, `optionalBool` and `optionalStringList`; each has a `patch*` twin
(`patchOptionalString` for `optionalString`, and so on). A number is the one
widening: `requireFloat` and `optionalFloat` take an integer, because
`json_encode(0.0)` writes `0` and a whole float comes back from the wire an
integer. A number written as text stays refused.

**Do not mint `''`, `0` or `false` for a key that did not arrive.** A field that
is allowed to be empty is declared nullable and read with `optional*`; a field
that is not allowed to be empty is read with `require*` and refuses the row. The
empty string is a value the sender chose, and a state that mints one turns a
frame that broke into a phase somebody selected.

```php
public static function fromRow(array $row): static
{
    $instance = new static();
    $instance->id = self::requireString($row, self::id);
    $instance->jobsDone = self::requireInt($row, self::jobsDone);
    $instance->note = self::optionalString($row, self::note);
    $instance->markRtSyncBaseline();

    return $instance;
}
```

**Inside `applyDiff()` read every field with `patch*`.** A diff carries the
fields that changed, so a key it does not carry means the field did not change —
which is not the same as the field being empty, and `optional*` cannot tell the
two apart. Reading a nullable field of a diff with `optionalString()` answers
`null` to every diff about some other field, and the state clears a field nobody
touched. The patch reader returns the value instead of writing through a
reference, so the field being patched is visible in the calling line:

```php
public function applyDiff(array $diff): void
{
    $this->jobsDone = self::patchInt($diff, self::jobsDone, $this->jobsDone);
    $this->note = self::patchOptionalString($diff, self::note, $this->note);
}
```

A refusal is an `InvalidFormatException`, and it has four doors to come out of:
`RtSyncApplicator::applyCreated()` and `applyUpdated()` for a row that arrived
over sync, `RtSnapshot::replace()` and `replaceScope()` for one handed over at
startup. All four trap it around the single row: the row is dropped, the
collection keeps what it had, and the collection key, the row id and the reason
are named in a warning by `RtSyncApplicator::logRefusedRow()`. One broken row of
one collection therefore costs that row, not the worker.

Checked automatically: `PAYLOAD-SENTINEL`, see
[automated-checks.md](../code-style/automated-checks.md).

## Reading from state

Application code normally reads through the view item or collection:

```php
if (
    isset(Hilos::$rt->userStates[$userId])
    && Hilos::$rt->userStates[$userId]->lastOutboundSubmittedAt > 0.0
) {
    // ...
}
```

Direct backing-state reads — `getStateCollection()`, `getStateItem()`,
`RtContext::getStateCollection()`, `RtContext::getStateItem()`, and direct
`$this->stateCollection` access — are allowed only in files under `Database/` or
`Runtime/`. Any other path is a violation regardless of the caller's role: an
agent, page, table, signal handler, or test that reaches a backing state object
is the same leak whether it goes through `getStateCollection()` or
`getStateItem()`. Those callers must use caller-facing collection/item APIs.
Checked automatically: `RT-STATE-REACH`, see
[automated-checks.md](../code-style/automated-checks.md).

Cure a leak by adding a delegate that returns plain values (ids, scalars,
DTOs) on the owning `Runtime/View/Collection` or `Runtime/View/Item` class and
calling that delegate — not by handing a state object back to the caller. A
delegate that returns backing state objects outward is the same violation one
floor up. During transparent data-shape refactors, prefer explicit field access
unless the new method was approved by name.

Concrete `Runtime/View/Item/*` classes must rely on their
`@extends RtItem<StateFoo>` template when reading declared state fields. Read
state fields directly through `$this->_state->fieldName`; do not introduce a
local `/** @var StateFoo $state */ $state = $this->_state;` alias only to
recover the type.

## Lifecycle

- Created: collection actions such as `create(...)`, `register(...)`, or `ensure(...)`
- Updated: item actions through `applyDiffWithSync()` when the item key is known; collection actions
  through `applyDiffToState()` for create/ensure and bulk logic
- Deleted: item actions when one item key is known; collection actions only for clear/bulk cleanup
- Each of the three asks the truth-source guard for its own operation, so a source
  granted only some of them is refused on the others by name
- On worker sync: `applyDiff()` called with changed fields only
- Inside a transaction: a write is rolled back with it — an added, removed or wiped
  state goes back where it was, and an edit goes back through `applyDiff()`, the same
  door a foreign edit comes in by, so a state that does not override it is not rolled
  back. The frame leaves at the commit
  ([../orm/transactions.md](../orm/transactions.md#what-a-rollback-restores))
- On another node: the same `fromRow()` / `applyDiff()` / `remove()`, reached from
  the daemon rather than from a worker — a row travels the mesh as the row the
  writer's process produced

The node dimension changes nothing about how a row is written and one thing about
where: a collection is shared by the whole cluster, the right to write it is
claimed cluster-wide, and every other node holds a read-only replica (see
[rt-context.md](rt-context.md)). A claim covers a set of rows and a set of
operations, so two nodes may each hold a piece of it - one owning the rows it
writes and leaving its neighbour's alone (HIL-589), or one adding and removing
while another edits (HIL-688) - and neither is the two-owner split the node map
refuses. So `fromRow()` has to hold on a payload that
arrived from another machine, not just another process, and a row it refuses is
dropped and logged rather than hydrated as zeros — the same trap, one hop wider.

A node that joins is handed what each owner holds and **replaces** its copy with
it, row by row through `fromRow()`. Nothing is merged: the owner's copy is the
truth about what it sent. An owner of the whole collection sends the collection;
an owner of named rows sends those rows under a scope, and only they are replaced.
A node short of an OPERATION hands over nothing at all - even about the rows it
writes, its copy may be missing what its co-owner wrote.

## markRtSyncBaseline()

Call at end of `create()`/`fromRow()` to snapshot current state.
`sync()` diffs against this baseline to detect what changed. A rollback puts the
baseline back with the fields, so the next `sync()` sends the rolled-back diff again.
