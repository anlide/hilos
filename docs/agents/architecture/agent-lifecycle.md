# Agent Lifecycle

Agents are the units of business logic. Each runs inside a worker process.

## Identity

```php
class MyAgent extends AbstractAgent {
    public const string AGENT_TYPE = 'my_agent'; // must match AgentType constant
    protected ?string $agentIndex = null;         // null = singleton, 'string' = multi-instance
}
```

Agent ID: `"type"` or `"type:index"` for multi-instance agents.

## Lifecycle methods

| Method | When called | Notes |
|---|---|---|
| `onStart()` | After agent created in worker, and after its claims are laid | Seed runtime state; the claims are declared on the class, not registered here. After the hook, whether it returned or threw, in a project with the AUTH feature the worker resumes the ready duties of open erasures addressed to an agent with a non-empty `ACCOUNT_OPERATION_SIGNAL` ([Recovery](account-operations.md#recovery)) |
| `onTick()` | Every worker loop iteration | **Must complete in < 0.1s**; idle wait is separate |
| `onStop()` | Before removal | Cleanup while truth-source rights are still active |

After `onStop()` returns or throws, `WorkerManager` unregisters the agent from
both DB and RT truth-source registries in a `finally` block.

An explicit longer worker idle wait never raises the `onTick()` time budget.
Declare one only after the audit in the canonical
[onTick rule](../agent-system/ontick-rule.md).

## Signal handler methods

Signal handlers have default no-op implementations. Override only what you need.
Outcome hooks are listed too: failures default to a warning, and success requires
implementing `SentSignalDoneListener`.

```
onSignalHandshake()         ← new WS connection
onSignalConnectionClose()   ← WS connection closed
onSignalPageSubscribe()     ← client subscribed to a page
onSignalPageUnsubscribe()   ← client left a page
onSignalAction()            ← client sent an action
onSignalFrameBinary()       ← binary WS frame (file upload)
onSignalAgent()             ← agent-to-agent signal
onSignalDbSyncCreated/Updated/Deleted()  ← DB change broadcast
onSignalRtSyncCreated/Updated/Deleted()  ← RT change broadcast
onSignalCron()              ← cron tick
onSignalSystem()            ← system signal
onSentSignalFailed()        ← failed confirmed signal; protected default logs WARNING
onSentSignalDone()          ← successful confirmed signal; SentSignalDoneListener
```

Named signal handlers such as `onSignalAgent()` and `onSignalCron()` route by
`switch ($name)` with explicit cases; see
`docs/agents/code-style/signal-handlers.md`. Do not add an empty `default`
branch just to return from ignored shared-broadcast names; document the ignore
contract and let the method fall through.

## Sending signals from agent

```php
$this->sendToUser($signalName, $acceptKey, $data);        // to one WS connection
$this->sendToAllUsers($signalName, $data, $exclude?);     // broadcast
$this->sendToGroup($signalName, $group, $data, $exclude?); // to group
$this->sendToAgent($signalName, $data);                   // agent-to-agent; returns a worker-local send number
$this->emitChangeDb($eventKey, $data);                    // DB change → mapper → WS
$this->emitChangeRt($eventKey, $data);                    // RT change → mapper → WS
```

`sendToAgent()` returns the worker-local number used to correlate a confirmed
delivery outcome. See [What An Agent's Code Sees](transport.md#what-an-agents-code-sees)
for the outcome hooks and the unconfirmed delivery contract.

## Self-stop

Agent can request its own removal: `$this->selfStop()`.
`onStop()` will be called at the start of the next tick.

An instance agent also stops when its own instance disappears. It hears the
sync frame of its own row. The chat bot stops when its bot row is deleted or
switched off, and a person's agent requests a stop when their own person row is
deleted. A new merge row restores the loser's finishing context. [Source
cleanup](#idle-stop-an-agent-that-lives-as-long-as-it-is-spoken-to) requests the
stop after the cleanup result commits or a saved result is returned. A frame the
worker reads after that stop is lost, with the log line `handleAgentMessage - agent not found`
(`WorkerManager.php`). That window is one tick and belongs to every stop.

## Idle stop: an agent that lives as long as it is spoken to

An instance agent — one per user, per document, per room — must not live
forever, or a model with an agent per instance leaks processes. Declaring an
idle window is what asks for that shorter life, and there is no second
"on-demand" flag beside it:

```php
public const array AGENTS = [
    DocumentAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => DocumentAgent::class,
        AgentRegistryKey::DAEMON => DocumentAgentDaemon::class,
        AgentRegistryKey::INDEXED => true,
        AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        AgentRegistryKey::IDLE_TIMEOUT => AgentRegistry::DEFAULT_IDLE_TIMEOUT_SEC,
    ],
];
```

No key means today's behaviour: the agent lives until the worker does. The key
may carry the framework's own number or a project's own, and topology validation
refuses it on an agent that is not `INDEXED` (a node replica or a set-wide
library comes up from the bootstrap, and nothing would address it back into
existence) and on a value that is not a positive whole number of seconds.

**Starting is what addressing does.** The first frame to the agent starts it —
the master's delivery door calls `WorkerServer::ensureAgentUp()` for an agent
that has not reported `agent_started` — so a declaring agent needs no start-up
pass of its own. On a cluster the address is answered before the agent exists
anywhere, so the node that met the empty address asks for a placement first
(`ClusterPlacement::requirePlacement()`): the leader places it itself without a
peer request, and any other node asks the leader with one `peer_placement_request`.
The leader's placement answer is a `peer_placement_verdict` nested in the
`peer_request_outcome` for that request.

Placement on that first frame applies to every indexed policy agent, including
delivery pools with no idle window (HIL-1232). The window decides when an agent
stops, not whether addressing it can start it. Unindexed agents still belong to
the bootstrap placement pass, and leader-hosted agents to their leader.

**The frame that starts an agent waits for it in the master** (HIL-629). It is
not written behind the start, where a start that failed inside the worker would
take it along: the master holds it until the worker reports `agent_started`, then
hands it to that agent ahead of anything sent after it. A frame that met an empty
address is held the same way, until the agent is up here or the placement view
names the node that runs it. A frame for a `CLUSTER`+`POLICY` agent can also reach
a follower while its placement view names this node, before the leader's start
order; it waits for that order (HIL-2121). Once a start is under way here, the
frame joins the ordinary start-report wait and is delivered on `agent_started`;
if the agent is already up, it goes straight to the agent. The hold has no timer.
If the view names another node, a local frame returns through the delivery door
to that node. An ordinary local-only hold for a confirmed peer signal answers
`not_delivered`. A placement recovery hold can relay the signal once to a
worker confirmed at the new placement and return that worker's outcome. A
forwarded frame whose view is unknown waits for the placement verdict; if the
view becomes empty while a frame is waiting for the order, it returns through
the delivery door. A start the worker refuses before it holds the agent
— the state the agent reads did not arrive, the factory failed, a claim was
refused — comes back as `agent_start_failed`: the master forgets the record it
wrote, answers the held frames as a start refused on this node, and the next
frame starts the agent again. An agent whose `onStart()` throws is not such a
start: the worker keeps it, writes the throw down loudly, finishes the rest of
the start and reports `agent_started` — so the agent takes messages and the
frames held for it arrive. What a throwing `onStart()` ought to mean for the
framework at large is a question nobody has answered yet; what it must not mean
is an agent that is alive and unreachable.

**The hold for a start under way ends on a fact, not on a clock** (HIL-1040).
However long the start takes — waiting on the state it reads, waiting on a
worker raised for it or a regular one still connecting — the frame waits with it, because every way
that start can end reaches the master: `agent_started` delivers the frame,
`agent_start_failed` answers it as a start refused here, the death of the worker
hosting the agent answers it as a host that went down — never redelivers it,
because a start that killed one worker would kill the next — a stop of that
agent while its start is still running lets the frame go so it asks the address
again (HIL-1041), and the departure of whoever asked drops it unanswered, whether
that is a browser closing its socket or an operator's command giving up on its
own window. A frame that met an empty address waits on a placement verdict: the
leader names a node or answers that it could not place the agent in the typed
reply nested in `peer_request_outcome` — a page gets its subscription error, an
operator gets a refusal, and a push gets a log line. An outcome without a valid
placement reply supplies no placement verdict; the follower retries after a
five-second pause measured from that outcome, or sooner when a placement fact
wakes the held demand. With no leader or term, it sends no peer request and
uses the same five-second pause. The open demand is tied to its captured `PlacementAsk`;
an outcome for an ask that has been replaced is ignored. The wait becomes a
start-under-way wait the moment the agent does turn up starting here. The hold
lives in the master's memory and dies with it. An address has room for 1,000
frames across start and placement holds, the recovery FIFO, and confirmed IPC
admissions before their first byte. The capacity adds no waiting timer. A
new frame that finds the address full is refused with `hold_full`, as
[The Master-Worker Channel](transport.md#the-master-worker-channel) specifies.
A connection close held for protected-mode resume (HIL-1208) stays outside
that capacity through release and IPC delivery to its first byte.
When the session to the node holding a confirmed signal ends, the sender's
master reports the outcome according to the writer handoff recorded in
[The Outcome A Sender Is Owed](transport.md#the-outcome-a-sender-is-owed).

Having answered the held frames, the master reports the original loss cohort
and reason on each declared gone channel. `hilos_agents_gone` is declared by the
sessions holder, which ends open sign-ins and reports lost agents to its trust
restriction sweep. `hilos_oauth_agents_gone` is declared by the OAuth singleton,
which ends pending identity links whose personal owner is gone. Each channel is
looked up and sent independently. If its own recipient is in the loss cohort,
the master skips that channel only and still considers the other; it does not
send a failure report to an agent that cannot answer it. Neither frame is sent
when its name has no declared route.

The price of ending on a fact is that a start which ends without one strands its
frames: a worker wedged in `onStart()` forever. A page and a command are taken
off the hold when whoever asked goes away; a push has nobody to leave and simply
accumulates. A stop of the agent whose start is under way is not such a gap: the
frames held for it are let go and go through the ordinary door again — the agent
running elsewhere is forwarded to, the agent here is started again, no address
asks for a placement and waits on its verdict. The freeze, a placement revoke
and a lost singleton host all stop through that same door.

**Three things must agree before an agent is stopped**, and the count is on the
worker side, where the agent lives:

1. *nothing addressed it* for longer than the window. Addressing is a frame
   meant for this agent — an action, a page subscribe, a handshake, an
   agent-to-agent signal, a cron tick. The `db_sync` / `rt_sync` broadcasts go
   to everybody and are not addressing;
2. *it holds no live subscription*. An open tab keeps its agent alive, because
   the owner of an instance is the only one who can carry somebody else's write
   to that screen — stopping it under a live subscriber would silently cancel
   the push guarantee. The clock restarts when the LAST subscription is dropped,
   not when the agent last spoke;
3. *the agent itself says it is free*. `hasWorkInFlight()` defaults to false;
   override it in an agent that runs a long job with nobody talking to it:

```php
public function hasWorkInFlight(): bool
{
    return $this->importInProgress;
}
```

`AbstractUserAgent` uses this hook for the live
[merge source finishing](account-operations.md#the-prepared-loser-cleanup-and-finishing).
Its `onStart()` restores the source context from immutable DB proofs before
ordinary trust materialization. Pending cleanup or an unresolved lookup pins
the instance locally; `hasWorkInFlight()` reads that pin without querying DB.
Committed cleanup or exact saved replay clears the pin and requests the ordinary
stop. A cleaned source skips ordinary startup trust work and has no idle pin.
Source stop is independent of operation end: the
[prepared holder end](account-operations.md#the-prepared-merge-end) waits for the
other owners' committed results and current copy absence. Completed replay
preserves the terminal timestamps, and saved project results skip further work
on the original expectation.
The merge coordinator and its administrator and CLI entrances are live from
HIL-1999; source cleanup owns the loser's stop.

The stop is the ordinary one — `onStop()`, truth sources handed back, the
daemon told — and never a path of its own. Under protected mode nothing is
stopped for idleness: the freeze has already refused starts, and stopping under
it would kill what the freeze undertook to preserve. On a cluster the node that
hosted the agent tells the leader it stopped, so the placement map stops naming
a host the agent has left; the next frame to that agent places and starts it
again.

**What being stopped costs the agent.** Its truth-source grants are gone while
it is down, and it re-reads its own state in `onStart()` when it comes back —
the same thing any instance agent does today.

## Starting After A Stop

The master removes a stopped agent from its roster before the old worker has
necessarily sent `agent_stopped`. When a new start meets that outstanding stop,
`WorkerServer` holds the start until the stop report arrives or the old worker
link closes. The replacement cannot enter the roster while the old instance is
still stopping. A local restart prefers the former worker when it can still take
the agent; a placement start waiting for the report counts as an accepted start
until it can be seated.

`WorkerManager` keeps a `PageSignalRouter` for each agent instance and removes
that router when the instance stops, including an idle stop. On the new start it
rebuilds the idle tracker's subscriber count from the worker's page subscription
mirror (`Hilos::$sr->acceptKeysServedBy()`), before `onStart()`. A tab whose
subscription survived the stop therefore still keeps the new instance from
being stopped for idleness without sending another subscribe frame.

An in-place POLICY restart can retain an admitted identity handoff mirror and
its source interests on the original worker. The exact mirror holds the user
and session proved at admission, so a copy that loses freshness before or
after the first KEEP still has the same identity to confirm. A start that
names the live socket gives the retained mirror an idle subscriber slot.

Page delivery needs both the serving instance and a fresh matching connection
identity from RT. Losing confirmation leaves the exact subscription owed a
whole. A matching start, published snapshot or row fact that ends the wait
lets the next browser flush try that whole for the same mirror. A confirmed
different identity, deletion, socket close, exact release, new placement
order, revocation, failed start or seating on another worker ends retention.
Pending handoff proofs end with the stopping instance.

## When a worker dies

A worker that dies takes its agents with it, and none of them gets to report a
stop. The master forgets them at once
(`AgentManagerDaemon::forgetAgentsOfWorker()`), answers the frames held for them
without redelivering one, announces the cohort independently on the declared
`hilos_agents_gone` and `hilos_oauth_agents_gone` channels, and then tells the
project (`DaemonManager::onAgentsLostWithWorker()`). A channel is skipped only
when its own recipient is among the lost agents. What brings a lost agent back
depends on how it was started, and each kind has one way:

- **An addressed agent** comes back with the next frame meant for it — an
  action, a page subscribe, an agent-to-agent signal, a daemon cron tick —
  because starting is what addressing does.
- **A node replica** (`AgentScope::NODE`) comes back at once: the worker server
  re-runs its per-node start when a registered worker's link goes. A Status
  component registered as `NODE` uses this same path.
- **A policy-placed singleton** (`AgentPlacement::POLICY`, not indexed) comes
  back through the leader's placement pass, which retries every few seconds. A
  Status component registered as `CLUSTER` + `POLICY` uses this same path.
- **An agent the leader's bootstrap started** — the bootstrap list, delivery
  owners requested by the framework's `WorkerServer::onBecameSingletonHost()`
  base hook, and whatever a project override starts, such as one agent per
  active bot, plus enabled Status components registered as `CLUSTER` + `LEADER` —
  comes back when the loss re-arms the once-per-term start and
  `onBecameSingletonHost()` runs again (HIL-502). It already had to be
  idempotent, because a promotion runs it again too. This is an ensure-once
  re-fire, not a per-tick liveness scan.
- **The framework Change Log agent** is requested again by the same
  singleton-host hook when its worker is lost and `CHANGE_LOG` is enabled.

Protected-mode resume is another explicit path: after replaying the remembered
roster, the default `onProtectedModeLifted()` starts `NODE` agents, requests the
enabled leader-hosted Change Log agent, and checks the enabled Status catalog on
the leader. Either leader-specific start can include an agent whose earlier
request was refused under freeze and so is absent from the remembered roster;
the ordinary start gates still apply. See [Status component
startup](status-page.md#startup-paths).

Nothing is brought back while the node is leaving. A freeze decides through its
own start gate: what it holds stays down until the lift brings it back.

What comes back is the agent, not its work. Whatever it held only in memory died
with the process, and it re-reads its own state in `onStart()` like any agent
that was stopped.

**There is no guard against a loop.** An agent whose start takes its process
down is started again after every death, by whichever of the four ways it has,
until the code is fixed. On a monopolistic worker it takes down only itself; on
a shared one its neighbours go with it every round. A guard was weighed and
refused (HIL-502): the only fact it could stand on — the worker died while this
agent's start was under way — cannot tell the culprit from a neighbour that
happened to be starting on the same worker, and a wrong guard keeps an innocent
agent down in exactly the silence this section exists to end. Every death is
loud instead: the journal line `Worker #N died hosting ...` names the agents
each time.

## Registration

1. Add constant to `AgentType` class
2. Create `AgentDaemon` subclass (for daemon-side routing)
3. Register worker and daemon classes in `Hilos::AGENTS` via `AgentRegistryKey`
4. Delegate `AgentManager` / `AgentManagerDaemon` creation to `TopologyAgentFactory`
6. Add direct agent-to-agent signal names to `AGENT_SIGNALS`, or keep dynamic
   payload-dependent routes in `SignalRouter`
