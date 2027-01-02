# Worker Lifecycle

Workers are forked by `WorkerServer` on demand. Two types exist: **regular** and **monopolistic**.
A warm-up of each is started ahead of time (`WORKER_MIN_REGULAR`, `WORKER_MIN_MONOPOLISTIC`, one
worker a second); past it, regular workers scale up to `WORKER_MAX_REGULAR` and monopolistic ones
are raised one per agent that finds none free.

## Startup

1. `worker.php` (Bootstrap) runs in a forked process and loads its environment.
2. Before constructing a manager or registering with the daemon,
   `WorkerApplication::createManager()` calls
   `Hilos::$env->prepareNodeMemoryCeilings()`. The worker validates and retains its
   own effective ceilings. Catalog type and bounds checks and the applicable startup
   ratios run here; a worker launched later reads its effective environment again.
3. `WorkerManager::__construct()` → `Hilos::initSignalRouter()`, creates `AgentManager`.
4. Worker connects back to daemon via `WorkerDaemonClient` (TCP).
5. Worker sends `WORKERS_READY` signal when initialized.
6. Main loop starts: reads messages from daemon socket, ticks agents.

If the startup check refuses a value, the existing bootstrap handler logs the key and
reason and exits with an error before registration. The master notices the exit and
uses the normal `WorkerServer` pool path to start a needed worker. Other workers and
the master continue running; a persistent bad environment can produce repeated
refusals. After the environment is corrected, the next needed worker start checks it
again and can register normally.

Initial process-wide source snapshots arrive before agent starts (HIL-1232).
The worker holds starts and their addressed frames behind its registration-time
source wait; snapshot and readiness frames pass through to release it. This keeps
a late initial snapshot from replacing an index an owner's `onStart()` already
rebuilt, including the backup index after placement moves to another node.

## Message types from daemon

Every message below has its delivery class in
[transport.md](transport.md#delivery-class-of-every-message), and what the channel
owes a sender when a worker dies is in
[The Master-Worker Channel](transport.md#the-master-worker-channel).

| Message | Handler |
|---|---|
| `DaemonAgentMessageDTO` | Route signal to target agent |
| `DaemonWorkerSignalDTO` | Hand a project signal to `onDaemonSignal()` (HIL-618) |
| `AgentStartDTO` | Create & start agent |
| `AgentStopDTO` | Stop & remove agent |
| `WorkerDbSyncCreated/Updated/Deleted/ClearedMessageDTO` | Apply DB sync to local context |
| `WorkerRtSyncStreamDTO` | One part of the ordinary RT stream, or the answer to one, both ways: parts of at most 16 KiB, a non-final part credited by `next`, an operation answered `applied` only after it was applied and its further delivery queued; an update applies in portions (`RtSyncStreamChannel`) |
| `WorkerPageAccessReassessMessageDTO` | Sweep this worker's page subscriptions for the named user (HIL-644) |
| `SystemSignalDTO` | System signals |
| `CronSignalDTO` | Route cron to agent |

`onDaemonSignal(string $signalName, SignalDataInterface $data)` is the receiving half
of the master's `sendToWorkers()` door (see
[daemon-lifecycle.md](daemon-lifecycle.md#handing-work-out-of-the-master-hil-618)):
every worker of the node gets the call, and the payload arrives as the class the
master sent when this process knows it. It is empty by default and carries no guard of
its own — the call lands inside the tick's guard, so a reaction that raises is
contained as a `DAEMON_MESSAGE` failure and reaches `onTickFailure()`.

The card `onTickFailure()` takes, `ContainedFailure`, is shared with the master since
HIL-619: the same three facts describe a failure wherever it was caught, and only the
enumeration of units is per process (`WorkerTickUnit` here, `MasterFailureUnit` there,
both `FailureUnit`). The master's side of it is
[daemon-lifecycle.md](daemon-lifecycle.md#answering-a-contained-failure-hil-619).

The hook runs on the worker's tick and follows the same time limit as
`onTick()` and other signal handlers. Drain a queue one item per tick, or hand a blocking
step to an agent that declares it with its own `longOperation()`. The worker
manager’s database rereads run under the ordinary 60-second silence limit. See
[blocking-in-ontick.md](../antipatterns/blocking-in-ontick.md).

## Agent management in worker

- `WorkerManager` waits for sources, creates the agent through
  `AgentManager::createAndAddAgent()` and registers its claims. For a new
  `PlacementAware` instance it then calls `bindPlacement()` before `onStart()`.
  A binding failure follows the claim refusal path, including removal of
  the instance and `agent_start_failed`. A repeat start leaves the live
  instance's original binding intact.
- `WorkerManager` delivers a database reread verdict to the instance currently
  hosted under the announcing agent's name. Backup checks the
  [announcement id](transport.md#the-master-worker-channel) before finishing
  the restore. Completion, announcement failure, run cleanup and stop clear
  that wait. A new instance starts without it.
- For `AnalyticsVisitsAgent`, `onStart()` schedules the first attempt.
  The worker attaches the original IPC after queuing `agent_started`.
  The agent waits for at most one [visit claim](transport.md#the-master-worker-channel)
  at a time. A [restore check](analytics.md#visit-writer-handover) precedes
  that request if the dispatch carries a round absent from the head on
  PRIMARY. A lost check expires after five seconds. The next eligible tick
  replaces the observation and claim id.
  The original instance consumes a timely master confirmation in
  its own execution context. Stop clears both waits and any installed right.
- The master keeps a pending [restore round](protected-mode.md#the-freeze-topic-and-the-barrier)
  across a lift, replay and worker replacement. It checks the current
  placement and original link again at settlement. When placement is
  uncertain, the link keeps the result until the order is confirmed or
  superseded. Once the same order is confirmed, a timely `installed=true`
  for that dispatch clears its matched restore wait in memory. Failure or
  expiry on a confirmed execution starts one
  replacement through the ordinary stop and start path. A new master
  loads the [saved check](protected-mode.md#the-freeze-survives-a-restart-and-a-leader-change)
  before its first dispatch. An unidentified restore blocks visit replay.
  An ordinary lift preserves dispatch order.
- Agent stop messages call `onStop()`, unregister DB/RT truth sources in
  `finally`, then remove the agent from the map
- Each tick: iterate agents → call `agent->onTick()`
- If `agent->shouldStop()` → same stop flow as an agent stop message

## Regular vs Monopolistic

- **Regular**: handles WebSocket/page signals, multiple instances possible
- **Monopolistic**: single instance per cluster, handles shared state (DB truth source, context)

A monopolistic worker holds exactly one agent. `WORKER_MIN_MONOPOLISTIC` is a warm-up, not a
ceiling: an agent that finds no free monopolistic worker has one raised for it at once (HIL-998).
A monopolistic agent may not be per-instance — a start with an index is refused rather than grown
for, so the pool follows agent types, never entities. The pool does not shrink: a worker lives
until the node stops, and a freed one goes to the next agent that needs one.

An agent that finds no free worker of its type waits in the master's register until one connects,
with the frames addressed to it held meanwhile. One queue serves both types (HIL-998, HIL-1671).
A monopolistic agent waits for a worker; free ones are owed to the queue first: a direct start
takes a free monopolistic worker only while more are free than wait, otherwise it orders its own
and joins the tail. A regular agent waits only when this master has already launched a regular
process that has not registered yet. No process is launched
for the wait: the minimum, the maximum and the replacement of the dead stay with
`ensureMinWorkers()`, and with no such process the start is refused as before. The wait ends
seated on a worker of the agent's type, or refused after `WorkerServer::WORKER_CONNECT_WAIT_SECONDS`
(10 s) like any start refused on the node. A regular worker takes every regular agent waiting,
spread by the usual balance; a monopolistic worker takes one. A process that dies before it
registers is not ordered again for the queue. The leader's answer about the placement is deferred
until the seat.

The 10 s is one phase of a start. The next is the data the agent reads, with a budget of its own:
`AgentConstants::START_DEADLINE_SECONDS` (5 s) is the time the worker gives its data sources, and
it no longer bounds the connection of a worker.

Set via `$isMonopolistic` property in `WorkerManager` subclass.

## Pulse and a silent worker

After 10 seconds without a frame from a registered worker, the master sends
`worker_ping` and keeps one question outstanding. Any complete incoming frame
resets the silence count on its first read, including a frame held for RT.
Replaying that frame later does not reset the count again.

A [declared long operation](../agent-system/monopolistic-agent.md#timing-in-a-dedicated-worker)
marks the whole worker busy. The master offers it no new agent until the first
fresh frame clears the declaration or the connection closes. When a connected
worker loop iteration finishes without exiting while a declaration is still
open, with no outgoing bytes written or buffered since it and no pending write
turns, `WorkerManager` emits and writes `worker_pong` itself so the master
clears `busy` right away. Without a
declaration, the worker gets 60 seconds from its last frame. With one, it gets
60 seconds from the declared deadline. If the master observes its timer more
than 5 seconds late, it restarts the silence count. Once it sends SIGTERM, the
grace period is fixed. After 5 seconds it sends SIGKILL if the worker is still
running. The worker's loss and replacement follow the ordinary worker-death path.

A registered worker whose connection closed while its process is still running
is stopped the same way, whoever closed the connection: SIGTERM at once, then
SIGKILL 5 seconds later if it is still running. Its slot is released on its exit
or on the SIGKILL, the replacement follows the ordinary path, and a per-node
agent left waiting for a worker is seated on it. Every ordinary exit passes
through here: a SIGTERM that finds the process after its `cleanup()` does no
harm. Two cases stay outside: while the node is stopping, the stop waves own the
processes, and a worker whose output pipe failed is retired at once. The master
logs one ERROR line for a worker that outlived its connection, and only at the
SIGKILL.

The worker's own re-read of the database (db_rehydrate, db_re_read) is not declared: past the strict allowance the worker is replaced, the re-hydrate barrier drops it like any worker that left mid-round, and its replacement opens the database already in place.
The worker reloads only collections it had previously read in full. If it
leaves while still pending, the barrier drops it without an error. If the
barrier expires first (by default after 30 seconds), it records a timeout for
that participant. Replacement does not clear that outcome. The master's
silence report names the last database re-read order sent since the worker's
last fresh frame. Replaying a frame held for RT preserves that record.

## Graceful shutdown

A worker leaves through one door, `WorkerManager::cleanup()`, whatever made it leave: SIGTERM from
the master stopping the node, an error or an exception that ends the loop, a lost daemon connection,
or an orphaned worker. On the way out it runs the ordinary stop flow for every agent — `onStop()`,
truth sources taken back, the release of its RT sources reported — then records its own analytics
session stopped and hands the last analytics batch over (HIL-1154), then sends the master what the
stop hooks queued together with that batch, writes its buffer out until it is empty, and only then
disconnects (HIL-1136).
On SIGTERM or SIGINT, after the stop hooks' frames, the worker reports each stopped agent with
`agent_stopped`; the master removes them as stopped before the connection closes. A "Worker #N died
hosting ..." line and its loss chain mean the worker did not report them: it died, was killed at
the shutdown timeout, became an orphan, lost the master first, exited on its own error, was
replaced for silence, or outlived its closed connection.

A node stops its workers in two waves when one of its agents asks for it
(`AgentDaemonInterface::stopsAfterOtherWorkers()`, today the analytics journal agent of the node —
[analytics.md](analytics.md)). The first wave is SIGTERM to every other worker. Once their processes
have exited and their connections are closed — the master reads a connection a buffer at a time, so
an exited worker's last batch may still sit in its socket — the pass that saw it dispatches their
last frames and the master's batch closing remembered pages and connections; the next pass stops the held
agent with an ordinary `agent_stop` over its connection — behind every frame sent to it before —
and its worker gets SIGTERM once it has reported that agent stopped — a worker reads its connection
a buffer at a time, and a SIGTERM sent on a count of passes cut off the batches still unread behind
the stop (HIL-1314). The master's shutdown ceiling covers both waves.
A node with no such agent stops in one wave, as before.

Sending those frames is an attempt, not a guarantee:

- A signal to an agent that waits behind a streamed RT write the master has not read to its end — a
  signal of a stop hook, the last analytics batch — is released into the buffer before the buffer is
  written out, in the order it was written (HIL-2056); the `agent_stopped` report and the other frames
  that are no signal to an agent never wait. The parts of that write which are not out yet are lost,
  as they were before: no RT pass and no answer of the master runs on this path.
- A master that has already gone takes them with it: the write fails, and whatever was not written
  is lost. An orphaned worker — its master gone without the connection closing — does not write at
  all.
- The worker keeps no clock of its own for the write. When the master stops the node, it kills a
  worker still writing once its shutdown timeout runs out.
- A stopping node closes its browser entrance at once, stops reading the browsers already connected,
  and keeps writing to them. They close only once the workers are gone — processes exited and
  connections closed — and what was sent to them is written, so a frame a stop hook addresses to a
  browser connected here reaches it (HIL-1207). DB/RT sync and what the master passes on to its peers
  travel on; the node leaves only once its peer links have written it.
  A frame a stop hook addresses to another agent leaving in the same wave finds it gone and is
  dropped ("Signal skipped during shutdown"): a holder the others report to on their way out
  settles what it holds on its own stop instead - the sessions library ends the sign-ins still
  going (HIL-1207).

A worker that leaves while its master keeps serving — an error or an exception — is read like any
running worker, and its frames reach their addressees. It sends no `agent_stopped` reports on this
path, so the master treats agents still on its roster as lost with the worker.

Stopping one agent — a stop message, `shouldStop()`, the idle window — is not a departure of the
worker: the frames its `onStop()` queued go out in the same tick.
