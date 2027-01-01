# Daemon Lifecycle

**Entry point:** `Bootstrap/daemon.php` → creates `DaemonManager` subclass, registers servers, calls `run()`.

## Startup sequence

Before the numbered checks, the shared prelude sets the process clock and
judges the project zone. `DaemonApplication`, `WorkerApplication` and
`DockerApplication` call `EntrypointPrelude::run()`. Its first action is
`date_default_timezone_set(TimeConstants::UTC_TIME_ZONE)`. After `.env` and
the test override, and before the persistence callback,
`ProjectTimeZoneStartupGuard::assertConfigured()` reads
`Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()` and refuses a
value that is not an exact IANA name, raising `EnvInvalidValueException`.
That check stands earlier than the required-name check in step 1.

The CLI repair path is `EntrypointPrelude::initEnvironment()`, which
`CliApplication` calls without the guard. A wrong project zone still lets the
CLI start, and its PHP clock is still UTC. `MissingRequiredEnvironmentException`
is the daemon's own check of required names, in step 1, after the prelude.

1. `DaemonApplication::run()` checks the process environment against the project's env
   catalog and refuses to start when a required value has no answer, naming **every**
   missing name in one `MissingRequiredEnvironmentException` — including required
   cluster-wide keys such as [`HILOS_ORIGINS`](../../../framework/backend/Constants/EnvConstants.php#L351)
   in [`EnvCatalogStub`](../../../framework/backend/Environment/EnvCatalogStub.php#L282). Reading a value only when
   the code touches it names one variable per launch and stays silent until the code gets
   there, so an operator setting up a node learns the set one restart at a time. The check
   runs ahead of `Logger::setLogFile()` — `DAEMON_LOG_FILE` is itself required and may be
   one of the missing ones, and a `Logger` with no file writes to stdout/stderr, which is
   where `docker logs` reads when the two log addresses themselves are the missing ones:
   the watchdog then hands the child its own descriptors. With the addresses set and
   another name missing, the list lands in the daemon's raw output pair, and the container
   log shows it once the watchdog quotes the daemon's last words on the first failure.
   Only the daemon checks the project's full required-name set: in a container
   `docker.php` is the watchdog and runs `daemon.php` as its child, so the containerized
   start passes through here anyway, and the worker comes up under a daemon that already
   passed this check. Workers still check their own memory ceilings in step 2.
2. `DaemonApplication::run()` calls `Hilos::$env->prepareNodeMemoryCeilings()`,
   which validates and retains the result of `NodeMemoryCeilingsStartupGuard::read()`
   right after `NodeName::fromEnv()` and **ahead of**
   `LogRootOwnershipGuard::claimLogRoot()` and `Logger::setLogFile()`. Each worker
   runs the same check for its own environment after loading it and before creating
   its manager or registering with the daemon
   ([worker startup](worker-lifecycle.md#startup)). Every running process keeps its
   checked numbers until its next start, so later connections in that process use
   the same ceilings. A worker launched later checks its effective environment again.
   The catalog checks the type and bounds of every ceiling the guard reads. It
   always reads the three non-cluster keys (`SOCKET_JSON_FRAME_MAX_BYTES`,
   `WEBSOCKET_WRITE_BUFFER_MAX_BYTES`, `AGENT_SIGNAL_HOLD_MAX_PER_AGENT`); their
   catalog bounds (`>= 1`, integer) fail at process startup rather than on the
   first connection, and it requires
   `SOCKET_JSON_FRAME_MAX_BYTES >= SocketConstants::MAX_AGENT_SIGNAL_BYTES`
   (4 MiB). On a standalone node (`CLUSTER_ENABLED=false`) the three cluster
   ceiling keys are neither read nor checked. In cluster mode
   (`CLUSTER_ENABLED=true`) it also reads `CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES`,
   `CLUSTER_SESSION_RESEND_WINDOW_BYTES`, and
   `CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES` and checks four cluster ratios:
   `CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES >= SocketConstants::MAX_AGENT_SIGNAL_BYTES`,
   `CLUSTER_SESSION_RESEND_WINDOW_BYTES >= 16 * SocketConstants::MAX_AGENT_SIGNAL_BYTES`
   (64 MiB),
   `SOCKET_JSON_FRAME_MAX_BYTES >= CLUSTER_SESSION_RESEND_WINDOW_BYTES + CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES`,
   and
   `CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES >= CLUSTER_SESSION_RESEND_WINDOW_BYTES`.
   Every violated ratio is collected into one `EnvInvalidValueException` naming
   the participating keys and read values. The guard checks only this process's own
   values. Peer handshakes check both directions before link registration: the sender's
   session resend window plus write buffer must fit within the receiver's JSON frame
   maximum; equality is allowed. Because the master's check stands before
   `Logger::setLogFile()`, its refusal lands on stdout/stderr (`docker logs` or the
   daemon's raw output pair quoted by the watchdog). A worker refusal uses the
   existing bootstrap error path, which logs the key and reason and exits before
   registration. The master handles that exit through the normal `WorkerServer`
   pool path; a persistent bad environment can cause repeated refusals. The CLI
   does not run this guard, so an operator can still use it to repair the environment.

   Right after `SessionCookieDomain::assertConfigured()` and **ahead of**
   `LogRootOwnershipGuard::claimLogRoot()` and `Logger::setLogFile()`,
   [`DaemonApplication::run()`](../../../framework/backend/Core/Daemon/DaemonApplication.php#L110)
   calls [`InstallationOrigins::assertConfigured()`](../../../framework/backend/Environment/InstallationOrigins.php#L139)
   to parse and validate `HILOS_ORIGINS` (`scheme://host[:port]`, rejecting `http`
   under `APP_ENV` `prod` or `staging`), throwing `EnvInvalidValueException` to
   stdout/stderr before any log-directory claim, log file, or network entrance opens;
   neither `CliApplication` nor `WorkerApplication` runs this gate
   ([`InstallationOriginsDaemonStartupTest`](../../../framework/tests/Unit/Environment/InstallationOriginsDaemonStartupTest.php)).
   Next, a facade with `I18N` compares its language addresses with that list
   (`LanguageAddresses::assertListedFor()`), and right before creating the manager every daemon
   logs which hosts of the list the session cookie domain covers (`SessionCookieDomain::coverage()`).
3. `LogRootOwnershipGuard::claimLogRoot()` claims this daemon as the owner of the log
   directory, or refuses the start when a marker already names another environment or
   node, or cannot be read. It runs after the required-environment check — `APP_ENV` and
   `DAEMON_LOG_FILE` are present — and **ahead of** `Logger::setLogFile()`. A refusal
   that the directory belongs to another daemon cannot be written into that daemon's
   journal. Under docker the directory is claimed first by the watchdog, from
   `DockerApplication::run()` before its startup rotation, and the watchdog leaves on a
   refusal (below, "The watchdog claims the log directory before it touches it"); here a
   daemon under the watchdog only refreshes the same pair. The refusal by ownership stays
   with the daemon run without a watchdog: its stdout/stderr there is a terminal or
   `docker logs`, and `Logger` without a file writes to stdout/stderr, so that is where
   this refusal has to land. Under the watchdog it could not — the daemon's stdout/stderr
   is the raw pair inside the very directory. That is the opposite of
   `AnonymizationStartupGuard` below, which stands **after** `setLogFile()` on purpose:
   its reader is the author of a migration, and the refusal belongs in the daemon log
   where that author will look for it. Here the reader is the operator of the stand.
   The worker inherits the decision, and the CLI is where a stand is repaired.
4. `FrameworkExtensionGuard::assertMountedExtensionsWhole()` refuses the start of a node
   whose chain of subclasses under a framework key is not whole, did not keep the base's
   declaration, carries a column with two verdicts or a new one with none — in any project,
   backup or not — or whose table is mounted by two chains; a framework key written over past the
   substitution point is refused the same way. It reads class constants and the mounted
   map only, and stands first of the guards: the three below read the MOUNTED Entity, and
   over a half-extended chain they would judge the framework's class in the project's
   place and say nothing. Only the daemon carries it; the worker inherits the decision and
   the CLI is where a chain is repaired ([../orm/inheritance.md](../orm/inheritance.md)).
5. `SetOwnershipGuard::assertMountedSetsDeclared()` refuses the start of a node whose
   mounted tables do not declare whose set their rows belong to. It reads class constants
   only and stands right after the framework-extension guard and before the three others,
   so the cheap wiring questions are answered first. Right after it,
   `AccountErasureCoverageGuard::assertMountedCollectionsCovered()` refuses the start of a
   node with accounts whose mounted collection no account erasure participant covers and
   no exemption names, or whose project directory names a collection it does not mount;
   it reads constants and the mounted map only
   ([account-operations.md](account-operations.md#erasure)).
6. `SessionStageStartupGuard::assertRosterCarriesSessions()` refuses the start of a node
   whose browser connections roster stands on the presence stage instead of carrying
   session tokens. It reads only the in-memory map of mounted runtime collections and
   stands between the constant-only set-ownership guard and the live-schema query.
7. `DatabaseGuaranteeStartupGuard::assertDeclared()` refuses the start of a node whose
   project facade does not state both `DatabaseGuarantee` cases in `DATABASE_GUARANTEES`
   (HIL-1206), naming every missing one with what it obliges. It reads the facade's
   constant only — no query — and stands ahead of the first guard that asks the live
   schema ([../app-topology.md](../app-topology.md), *Database Guarantees*).
8. `AnonymizationStartupGuard::assertLiveSchemaClassified()` refuses the start of a node
   whose live schema is not classified for anonymization. Only a project declaring
   `HilosFeature::BACKUP` is asked at all — such a node keeps copies of a database it
   promises to be able to anonymize, and the promise is only as good as the verdict on the
   newest column. It reads the schema of every configured connection, the same set a
   backup dumps, and names every unclassified table and column in one refusal, because the
   reader is the author of the migration and one edit answers all of them. It stands here,
   before the manager exists, so a node that is not going to come up binds no port and is
   seen by no peer; and after `Logger::setLogFile()`, so the refusal lands in the daemon
   log where that author will look for it. In a container it therefore speaks on the very
   start whose migrations opened the gap — `docker.php` applies them before this runs.
9. `DaemonManager::__construct()` → `Hilos::initSignalRouter()`, creates `AgentManagerDaemon`
10. `daemon.php` registers servers: `HttpServer`, `WorkerServer`, `WebSocketServer` (optionally `FrontendHtmlServer`);
   in cluster mode `PeerModule` checks TLS and reads the node's
   [placement mode](#r4-operations). On a master it prepares the
   [local voter file](voter-set-change.md#the-record-and-the-file) before reading
   the peer compatibility markers and registering the peer server. An intact file
   is restored and published again before any server binds. A read or save failure
   refuses startup. Proven absence gives a master a new in-memory file number and
   no vote. Slaves skip voter file preparation.
11. The end of `DaemonManager::boot()` decides the admin view mode of the node
   (`AdminViewModeStartup`, HIL-1249) and writes it into the node-local runtime row
   `hilosAdminViewModeRuntime` — before the first socket is bound and the first worker
   started, so the snapshot every worker is handed when it comes up already carries the
   answer ([../runtime/rt-context.md](../runtime/rt-context.md)). On production it
   reads and writes the two halves of the latch, the file in the log root and the row in
   the database: a one-time bootstrap read, which the master is allowed before its loop.
   It never refuses the start: a latch it cannot read keeps the mode off with an ERROR
   ([admin-view-mode.md](admin-view-mode.md), *The Switch And Its Prod Latch*).
12. `daemon->run()` → creates `EventLoop`, sets up error/signal handlers, enters main loop
13. WebSocket opens on every cluster master and never on a slave; the leader waits for required startup agents, while follower masters wait for the leader's open-WebSocket heartbeat (see below)

## Container watchdog and crash recovery (HIL-450)

In Docker the daemon is not PID 1 — `Bootstrap/docker.php` is. It runs migrations under the
schema rollout claim ([../orm/migrations.md](../orm/migrations.md)) and then supervises `daemon.php` through `DockerManager`, restarting it whenever it dies.
Two rules make that supervision survive a *crash* rather than only a clean exit:

- **Sweep before every start.** Workers are spawned with `proc_open` and inherit the
  daemon's listening sockets (no `FD_CLOEXEC`). A daemon that dies without stopping them
  leaves them holding its ports, and — because a hung worker cannot decide to exit on its
  own — the next daemon can never bind: the node restarts every
  `DAEMON_MIN_RESTART_INTERVAL` seconds forever. So `startDaemon()` first calls
  `OrphanReaper::reap()`: SIGTERM to every live child of this process, polled at 100ms,
  SIGKILL to whatever survives 5s. On a healthy restart it finds nothing and says so, one
  line at info level naming the count, because an absent record is otherwise
  indistinguishable from a sweep that never ran — `WorkerServer::prepareShutdown()` already
  stopped the workers — so anything it *does* find is by definition leftover and still gets
  its own warning per orphan. The invariant it buys is **"a daemon starts alone"**,
  which is why no bind-retry or error-text parsing is needed anywhere.
  - The reaper scans `/proc` for processes whose PPID is this process, rather than calling
    `kill(-1)`. Re-parenting is flat: orphaned workers *and* their own grandchildren
    (mysqldump, an LLM call) all land directly on PID 1, so the PPID scan sees the whole
    tree. Where the watchdog is *not* PID 1 the scan simply finds nothing, whereas
    `kill(-1)` would take out processes that were never ours.
  - The first step of every sweep collects every child that has already exited
    (`pcntl_waitpid(-1, ..., WNOHANG)`). Workers of a crashed daemon exit on their own
    within a second (HIL-520) and wait as zombies on PID 1 until then; whatever the
    sweep has to SIGKILL is collected by the next start. The scan then skips zombies,
    and the grace loop collects again what SIGTERM killed: a child killed by SIGTERM
    stays in `/proc` as a zombie until its parent waits for it, and that parent is the
    watchdog itself — without the skip, every restart would wait out the full 5s grace
    and then SIGKILL a corpse. Collection runs only before a start. The old daemon is
    already collected and the watchdog has no other children, so `waitpid(-1)` takes
    nothing that is someone else's. `SIGCHLD` `SIG_IGN` would make the kernel reap the
    daemon too and the crash line would lose its exit code and signal; collecting on
    every tick could take the daemon's own status if it died between ticks.
- **Shout, but keep trying.** A start that dies before reaching
  `DAEMON_MIN_RESTART_INTERVAL` counts as failed; reaching it resets the count. Every
  unexpected stop is logged immediately with the process's terminating signal (preferred
  over an exit code), exit code or unknown status, the uptime, and what the daemon printed
  since this start across up to three streams in fixed order (`daemon-error.log`,
  `daemon-raw.log`, `daemon-error-raw.log`) within a shared 2000-byte budget. Because
  descriptors are kept open across daemon restarts and files may survive, stream sizes are
  marked at daemon start, and the quote only includes output appended after that mark.
  Once the run reaches `DAEMON_FAILED_START_THRESHOLD` (default 3), the watchdog adds a
  line about the series and sends its alert email; the series line does not repeat the tail
  that the individual failure already logged. It does **not** give up or exit: the cause
  may be external and temporary (a database still coming up, memory pressure), and the
  compose restart policy is deliberately left alone. The reason comes from the files and
  not from `Process::getStdErr()` — the daemon's stdout and stderr are redirected to files,
  so the process has no pipe to read. Under the PHP defaults of the image (`display_errors=1`,
  `log_errors=0`) a fatal is printed to stdout, master failures land in stderr, and deaths
  from unhandled warnings are caught by the node error log.
- **A silent master is recovered by its container watchdog (HIL-1833).** The watchdog
  launches `daemon.php` with an opt-in argument and a separate descriptor-3 pipe; a direct
  daemon launch without that argument opens no heartbeat writer. The master emits a one-byte
  mark only after a successful guarded pass, using its initially-due one-shot timer and then
  its own 10-second monotonic interval. The watchdog arms a child-local 60-second silence
  deadline at the first mark. If no later mark arrives, it captures the daemon's current
  output quote before writing its ERROR line and sends one SIGTERM. Five seconds later it
  sends SIGKILL if the same child still runs. It records the stop and its real exit status
  only when `Process` observes that exit; the next start receives fresh heartbeat state and
  follows the ordinary error-restart backoff. Pipe EOF alone is not an exit. A requested
  shutdown suspends hang detection, and a normal new start does not inherit the previous
  child's deadlines. The watchdog's event loop and timer details are in
  [event-loop.md](event-loop.md#timing).
- **A stand can request an in-place daemon restart (HIL-2367).** The harness
  sends SIGWINCH to the verified watchdog at PID 1. In its ordinary loop, the
  watchdog checks `NonProductionGate` and uses the current child's observed
  status to request one SIGKILL. Shutdown and SIGHUP retain priority. After
  observing the old child's exit, the watchdog sweeps orphans and starts the
  replacement immediately. The restart log records the monotonic cleanup
  duration and how many orphans required SIGKILL.
- **Say one thing when you die, and nothing else (HIL-617).** The watchdog is simple, and
  there is no watchdog for the watchdog. Its own failure is *not* damped by a per-iteration
  `try/catch`, not retried, and not handed to project code through a hook: it mails one
  letter and leaves. It is deliberately denied what the worker got in HIL-574
  (`containFailure` + `onTickFailure`), and the asymmetry is the whole point — a worker has
  someone to bring it back, `WorkerServer::ensureMinWorkers()`, and the watchdog has nobody.
  Making it survive its own failures by its own means *is* the watchdog for the watchdog.
  Who restarts a watchdog is a question outside Hilos: a compose restart policy, systemd,
  zabbix. The framework does not answer it, and the next author should not make it try.

**The watchdog does not refuse over an address it does not own (HIL-843).** With
`DAEMON_LOG_FILE` or `DAEMON_ERROR_LOG_FILE` unset it names the gap once at warning level,
skips the rotation it has no directory for, and hands the child its own descriptor
(`Process::DESCRIPTOR_REDIRECT`) in place of the file the address would have named, so the
daemon's own list of *every* missing name is what reaches `docker logs`. A descriptor and
not a path: `/dev/stdout` inside a container resolves to an anonymous pipe, which `open()`
answers with `ENOENT`, so no path leads to the container log.

**The watchdog claims the log directory before it touches it (HIL-1130).** Its startup
rotation and the daemon's raw output pair are the first hands in the directory, so
`DockerApplication::run()` calls `LogRootOwnershipGuard::claimLogRoot()` right after the
prelude — before `Logger::setErrorLogFile()`, before `runDockerWatchdog()` — and the claim
creates the directory when it is not there yet. It asks only when the environment names
both the directory (`DAEMON_LOG_FILE`) and this process (`APP_ENV`): with no address the
watchdog touches no directory, and refusing over an unset `APP_ENV` alone would take from
the daemon the whole missing list above. A foreign or unreadable marker ends the watchdog
with `ExitCode::ERROR` and one line in `docker logs` — the refusal's own text, no trace —
and the directory is left as it was found. It leaves rather than living on and waiting:
`Up` in `docker ps` over a daemon that never starts is untrue; under
`restart: unless-stopped` docker already retries with a growing pause, every attempt
refuses before touching the directory, and the node comes up by itself once the marker is
deleted — the wait costs nothing and needs no mechanism in the watchdog; under
`restart: "no"` the container stays `Exited`, which is the loud failure a stand should
show. The daemon's own claim then refreshes the same pair.

**Two occasions get mail, and no others (HIL-617).** `WatchdogAlertMailer` writes when the
failed-start run hits the threshold above, and when the watchdog is exiting after a failure
of its own — the first from `recordFailedStart()` at the exact moment the count reaches the
threshold (one letter per run of failures, not one per failure), the second from the run
loop's catch or, for a PHP fatal, from `onShutdown()`. There is no "the daemon is back"
letter and no timed reminder.

- **The mail is the watchdog's own** (`WATCHDOG_ALERT_*`), because it has to be able to
  report itself on a box where the product mail is not configured at all. Those variables
  belong to the watchdog: the master and every other process are barred from reusing a
  setting with `WATCHDOG` in its name. Unlike `MAIL_*` there is no transport auto-select —
  an empty host, From or To address means "not configured", which is one line in the log.
- **The send goes straight out, synchronously, around `HilosMailer::send()`**, which only
  queues a signal for an agent living inside a worker. The watchdog writes precisely when
  there may be no daemon at all, so it pumps the transport itself, bounded by
  `WATCHDOG_ALERT_TIMEOUT_MS` from the first pump on. Every failure of the send is a log
  line and nothing more.
- **Where the honesty ends, in plain words.** A letter arrives for a failure carrying an
  exception or a PHP fatal. On `kill -9`, on the OOM killer, or when the container itself
  goes down, there is no letter, and this is not a gap to be closed from the inside —
  those are watched for from outside (zabbix, the restart policy).
  There is also no letter for a failure *before* the loop: the log-directory claim, the
  path check, the missing functions and the log rotation all run before
  `WatchdogAlertMailer::fromEnv()` is built,
  so a full log volume kills the watchdog silently. And `WATCHDOG_ALERT_TIMEOUT_MS` does
  not cover the name lookup inside the connect, so a box whose DNS is gone can hold the
  dying watchdog for as long as its resolver takes. Both are the price of a watchdog with
  no watchdog, not gaps to be closed from the inside — the deep handlers that would close
  them (a resolver of our own, the mailer built before the file work, a `try` around the
  whole run) are exactly what this must not grow, and there is nobody to catch them when
  they misfire. What an operator can do is give `WATCHDOG_ALERT_SMTP_HOST` an IP address:
  then there is no lookup at all.

**The daemon owns its log files.** `startDaemon()` hands its stdout and stderr to the raw
twins of `DAEMON_LOG_FILE` and `DAEMON_ERROR_LOG_FILE` — `daemon-raw.log` and
`daemon-error-raw.log`, named by `DaemonRawStream` (HIL-480) — as file descriptors, so the
daemon's output is written by the kernel and never passes through the watchdog: there is
nothing for `tickDaemon()` to tee into the watchdog's own log, and it does not try. The
single exception is the failed-start escalation above, which reads the tail of the raw
error stream — a deliberate read of a file, not of a stream.

**The watchdog's own errors land in the same error file.** `DockerApplication::run()` calls
`Logger::setErrorLogFile(DAEMON_ERROR_LOG_FILE)` at startup and deliberately does *not* call
`setLogFile()`: with no main log file the logger keeps echoing its whole feed to stdout, so
`docker logs` — the first place a dead node is read — stays complete, while errors are
additionally appended to the file. So both halves of an incident (the daemon's crash trail
and the watchdog's stop/restart trail) end up in one file, the one the Hilos logs admin page
already reads. The daemon does the same for its own process next to `setLogFile()`.

What the container log is *for* — the watchdog's voice and the details of a daemon crash,
and nothing else — is the owner's rule in [logs.md](logs.md), "The Container Log Is A
Glance, Not The Record"; read it before adding a line to `docker logs` or taking one away.

The cluster harness guards this end to end: `cluster start <node>` reuses the
existing container instead of recreating it, and scenario 9 of the shared
harness, run on the ecommerce-shop stand, freezes one worker of the node with
SIGSTOP before it SIGKILLs the daemon, and requires the sweep's log to name
exactly that one orphan as found, terminated and killed after ignoring
SIGTERM — then the node rebinds, rejoins and accepts placements in the same
container. Without the frozen worker the workers leave by themselves and the
sweep would not be exercised at all.

## WebSocket readiness gate

The leader's WebSocket opens only after the agents a project declares in
`DaemonManager::getRequiredReadinessAgents()` have finished `onStart` (reported
`agent_started`). Default is empty — it opens as soon as `WORKERS_READY`.
On a cluster, each follower master waits for its own workers and the current
leader's heartbeat with `webSocketOpen=true`; it does not wait for the leader's
agents on its own node. A slave never opens a WebSocket. A `$readinessTimeout`
(seconds, `null` = wait forever) opens a master's socket degraded if its gate
does not clear. While pending, the daemon logs once per minute. Losing
leadership does not close an open WebSocket; a drain of the node does, as
[Draining a master](#r4-operations) describes.

`webSocketOpen=true` in a leader's heartbeat says that the leader has passed
this gate, not that its port listens. A master whose entrance a drain withdrew
before the gate passes the gate with the port closed, so a withdrawn leader
still lets its followers open theirs.

A master of a cluster names the state of its browser entrance to the other
nodes in its [membership picture](transport.md#four-delivery-classes):
`starting` from the registration of its WebSocket server, `open` once the port
listens. A port that fails to come up at the gate stays `starting`. A slave and
a standalone daemon name no state.

## Main loop (each iteration)

[`DaemonManager::run()`](../../../framework/backend/Core/Daemon/DaemonManager.php)
drives guarded iterations without a fixed sleep. The order within
`runGuardedIteration()` is:

1. Prepare a requested shutdown once and arm its fixed monotonic ceiling.
2. Reconcile the current wait sources. `processEventLoop()` starts eligible
   servers, reconciles again because startup can create owners, and checks for
   early exit before waiting. It makes **one** poll: `EventLoop::tick()` if work
   is runnable, otherwise `EventLoop::runOnce()`.
3. Run server duties, then one hook for the current node role. Bound clients
   have already run through ready portions; `AbstractServer::onTick()` does
   not walk them. Readiness is cued by its own ready handle and timer.
4. On the leader (or standalone node), dispatch singleton start and policy/probe
   declarations. Dispatch the due calendar cron check at its existing phase;
   eligibility still requires leadership and ready workers.
5. Dispatch protected-mode and leader-page recovery work, then process roster,
   command deadlines, cron/standing/HTTP reports, measurements and the completed
   whole node report. Run the pending cluster node list publication after the
   report. See [Publishing the cluster node list](#publishing-the-cluster-node-list).
6. Publish connection changes, name a withdrawn browser entrance `closed` once
   its last socket is gone, offer changed RT ownership, announce complete
   reader interest, then ask for missing collections, in that order. Spend the
   signal-delivery budget after these announcements. Release browsers only
   after workers and this final dispatch barrier.
7. Dispatch rehydrate verdicts, reconcile sources after effects, flush due
   analytics and client-read summaries, apply coalesced process-control facts,
   and reconcile again before the next iteration.

Native callbacks record cues; business effects stay in these guarded phases.
The connection and entropy guards still surround client work, and an iteration
failure reaches the manager's contained-failure hook. There is no second poll,
blanket client scan or `pcntl_signal_dispatch()` phase on the master.

`DaemonManager` lazily composes its signal owner through the protected
`createSignalDispatcher()` factory. The default returns an inert
[`SignalDispatcher`](../../../framework/backend/Core/Daemon/SignalDispatcher.php):
construction does not bind sources or run work. The manager implements the typed
[`SignalDispatchHost`](../../../framework/backend/Core/Daemon/SignalDispatchHost.php)
port for preparation, receipt/page guards, completion and physical delivery.
General lifecycle, RT/DB application, page recovery and transports stay with the
master; the dispatcher owns retained scheduling state, effect FIFO, admission,
prefixes and cohorts, traversal, exact native/source bindings, hold and identity
discovery, timers, payload ledgers, scalar indexes and delivery cleanup.

`dispatchSignalsWithinBudget()` remains the master's guarded phase after the
source announcements. It calls `SignalDispatcher::dispatch()` through
`dispatchSignals()`, with the existing 64-step portions, eight-step scheduling
slots and four delivery services. The 2 ms monotonic budget is checked between
portions. Every repetition begins a fresh `RtWorkScheduler` pass and spends its
retirement share afterward; the separate retirement remainder still wakes the
loop without making signal-only readiness true.

### Deciding whether to wait

`hasRunnableMasterWork()` composes the existing owners' non-consuming predicates
after reconciliation. It includes the native ready FIFO and possible native
remainder, pending process controls, initial shutdown preparation, finite
signal/effect/delivery portions, peer consensus/placement/protected-sync work,
and durable due flags for commands, cron, analytics, readiness, rehydrate and
recovery. `shouldExit` after preparation does not by itself keep drain spinning.

Source identities, scalar revisions and durable completion flags keep late
synchronous facts visible even after a native ticket was consumed. Examples
are a completed reader union from the final source-FIFO step, workers becoming
ready after singleton dispatch, and a closed connection key during shutdown.
Reconciliation calls no role hook and does not build a report or snapshot.

| Owner | What wakes or sustains its guarded work |
|---|---|
| Process roster | Worker/agent/restart/placement revisions and source identities; retained coalesce, repair and retry deadlines; whole-build completion barrier |
| Report frames and measurements | Changed source basis, due coalesce/sample/repair timers and unfinished portions; measurement sampling remains independent of report delivery |
| RT ownership | Current source-map revision, runtime mount or source replacement; offers precede interest announcements |
| Reader interest | A complete changed pair or its retained missing-query cue; a partial union is not publishable |
| Connection changes | Exact socket/key revisions and finite diff portions, including final closed keys while draining |
| Browser entrance | A withdrawn entrance still named `leaving` whose browser server holds no socket, an unfinished handshake included |
| Singletons and declarations | Current role, term, workers-ready/capacity and placement settlement; finite owed addresses, not every tracked record |

`AgentDeclarationDuty` owns policy/probe declaration portions; placement and
worker links remain the truth about an address. A tracked record suppresses
another declaration regardless of its state. The probe duty has its own
five-second monotonic retry only after an exception before any record exists.
Applicable source facts may retry earlier. Waiting on a possible former host,
a worker, or evidence of an old stop leaves that address dormant. Those waits
have their own wakeups, separate from the declaration retry.

Pending replies, partial input, held or blocked deliveries, future deadlines,
ineligible roles and waits on freeze or placement evidence are not runnable
just because they occupy a queue. Their owners retain the actual I/O watches
and original deadlines. There is no global maximum idle wait or periodic polling
backstop.
The [event loop](event-loop.md#ready-work-timers-and-fairness) bounds native
notifications and owner portions; it does not bound every input's packing,
snapshot bytes or destruction cost.

A refused agent start is not fatal to the loop (HIL-999). An agent of this node that does
not come up in `dispatchSignals()` — no free worker, or any other failure the worker server
declares for the reach — is written down, handed to the project as an `AGENT_START` card, and
answered: a waiting page gets `subscription_page_error` with `errorCode: agent_unavailable`,
an operator gets a command reply, a push gets nothing. `ensureSingletonsStarted()` contains a
failing `onBecameSingletonHost()` the same way and still marks the start done.

## Node lifecycle & role-based onTick

The link two nodes share — the session every peer frame rides, when it ends, and
what a leader may conclude about a node — is specified in
[transport.md](transport.md#the-node-session).

The daemon does not call a single `onTick()`. Each actual guarded pass resolves
the local node's **lifecycle phase** and calls its hook once
(`dispatchRoleTick()` → `runPhaseTick()`), regardless of what woke the pass:

| Phase (`NodeLifecycleState`) | When | Hook |
|---|---|---|
| `Standalone` | cluster mode off | `onTickStandalone()` |
| `MasterLeader` | clustered master holding leadership | `onTickLeaderMaster()` |
| `MasterFollowerOrCandidate` | clustered master with quorum, not leader | `onTickNotLeaderMaster()` |
| `MasterNoQuorum` | clustered master without quorum | `onTickNotLeaderMaster()` |
| `Slave` | clustered data-plane node | `onTickSlave()` |

Rules:

- **App daemon logic goes in `onTickStandalone()`**, not a generic `onTick()`.
  This is the single-node hook and the verbatim successor of the old `onTick()`.
- The phase comes from `Hilos::$cluster->lifecycleState()`; when cluster mode is
  off it is always `Standalone`, so a non-clustered project only ever sees
  `onTickStandalone()`.
- On a clustered master the leadership seam (`Leadership`: `amLeader()` /
  `leaderId()` / `hasQuorum()`) is backed by the consensus coordinator (HIL-339,
  see [Consensus coordinator](#consensus-coordinator-hil-339)), so a master moves
  between `MasterNoQuorum`, `MasterFollowerOrCandidate`, and `MasterLeader` as it
  gains quorum and wins or loses elections. A slave always runs `onTickSlave()`.
- All four `onTick*` hooks must obey the **< 0.1s** rule — they run on the master
  loop. A failure reading the phase is contained: it logs and falls back to
  `Standalone` rather than tearing down the loop.

### Scheduling a role hook

The project-facing scheduling API is:

```php
protected function armRoleTickAt(?float $monotonicAt): void
```

Pass an absolute `hrtime(true)` deadline in seconds, or `null` to cancel. A
non-finite deadline, detached owner or native arm failure raises
`EventLoopException`. Before startup the deadline is retained for binding.
When it becomes due it is consumed **before** the hook, so the hook explicitly
arms any next deadline. Unrelated I/O still calls the hook once but leaves an
unchanged future deadline armed; do not replace it with `now + interval` on
every incidental wake.

A lifecycle phase, cluster context or leadership-source replacement cancels
the old role's deadline and generation and immediately makes the new role
runnable. A change inside a hook owes the next pass; it does not invoke a
second hook in the same pass. This also applies between the two non-leader
phases even though they share one method.

An external project migrating an override must explicitly schedule its real
next work. There is no 100 Hz compatibility wake or Reflection-based inference
of overridden methods. For example, this fragment in a standalone project
subclass schedules one project portion, using `Hilos\Constants\TimeConstants`
and `Hilos\Core\EventLoop\Exception\EventLoopException` imports:

```php
private ?float $nextOwnWorkAt = null;

/**
 * @param float $monotonicAt Project work's absolute monotonic deadline in seconds
 * @throws EventLoopException When the role deadline cannot be armed
 */
protected function scheduleOwnWorkAt(float $monotonicAt): void
{
    $this->armRoleTickAt($monotonicAt);
    $this->nextOwnWorkAt = $monotonicAt;
}

/** Runs the scheduled project portion only when due. */
protected function onTickStandalone(): void
{
    if ($this->nextOwnWorkAt === null) {
        return;
    }
    $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    if ($now < $this->nextOwnWorkAt) {
        return;
    }
    $this->nextOwnWorkAt = null;
    // Run one bounded project portion; scheduleOwnWorkAt() its real next deadline, if any.
}
```

`scheduleOwnWorkAt()` and its field belong to this example's project, not the
framework API. Call it when the project learns that work is due. Process-local
handles, generations and monotonic deadlines have no reader in another worker
or node; they stay local rather than creating `Hilos::$rt` rows. Persisted
epoch moments, wire formats and calendar cron keep the
[time-zone contracts](time-zones.md).

### POSIX controls

The master claims TERM, INT and HUP on its existing `EventBase` through
`EventLoop::registerSignal()`. Setup temporarily blocks those three signals,
installs the watches and restores the original mask in `finally`, before any
worker spawn. Partial installation or mask-restoration failure removes the
master's watches. Do not add a concurrent PCNTL or asynchronous receiver.

The callbacks only coalesce pending controls. The end of the guarded iteration
applies `handleShutdown()` for TERM/INT or `handleRestart()` for HUP. Lifecycle
hooks never run inside native polling. `WorkerServer` remains the sole SIGCHLD
owner and retains it through worker drain; terminal master-control detach
removes only TERM/INT/HUP. WorkerManager and the container watchdog have their
own signal and wait mechanisms; the master API does not change their cadence.

### Membership hooks

`DaemonManager` registers itself as the cluster `MembershipObserver` at startup.
The peer transport reports accepted membership events through `ClusterContext`.
The registry stores the records and the observer runs on the master loop.

- `onNodeJoined(ClusterNode $node): void` runs when a node joins, comes back online,
  or changes its membership record through its own session while online here.
  The default notifies placement so the leader can cancel failover on return and
  retry unplaced work when the node is capable. It also notifies the cluster clock
  and reroutes pages addressed to the node.
- `onNodeLeft(ClusterNode $node): void` runs when a node goes offline. The default
  notifies pending agent restarts and lets placement arm failover or self-fencing
  where applicable. It forgets the node's browser connections, command reply
  origins and RT claims, reroutes pages addressed to it, and recovers pending
  page deliveries.
- `onNodeRecordChanged(ClusterNode $node): void` reports each accepted new or changed
  offline record once, provided it is still current after synchronous membership
  work. `ClusterContext::notifyNodeRecordChanged(ClusterNode $node): void` forwards
  the immutable `ClusterNode` from the local registry. If a subsequent membership
  step throws an ordinary exception, the current offline record is still reported
  before the failure propagates. The same hook reports a change of a node's
  [placement mode](#r4-operations) or of its confirmation that comes with no join
  or departure, for an online node and this one included. The default only
  requests a list publication pass. Join and departure duties belong to the first
  two hooks, and the records they receive always say `open` at revision 0: read a
  node's mode from the registry.

Direct implementations of `MembershipObserver` must implement `onNodeRecordChanged()`.
`DaemonManager` subclasses inherit the public implementation. Keep overrides
non-blocking and call the parent first to retain the framework duties.

Only this node's own handshake puts a peer online (HIL-1059). The end of that
peer's session or its own membership `leaving` announcement puts it offline.
After a cut link the session waits for the peer to resume. See
[The Node Session](transport.md#the-node-session).

The membership topic carries node entries with id, name, role, capabilities and
address. A node first heard of from a neighbour enters the registry offline and
stays offline until its own handshake confirms direct contact. Its initial
`lastSeen` is the local receipt time. Membership updates to a known record keep
its previous `lastSeen` and `online` values. Identical entries leave the record
untouched.

A neighbor's membership picture can carry the `(nodeId, start)` of a process
that neighbor authenticated directly. The receiving node keeps the pair in
the copy of the neighbor's picture and records first-hand starts from its
own authenticated sessions. A `leaveGroups` order for a remote socket master
uses the process start authenticated by the node issuing the order. A request
to a known socket master without a directly observed start waits for the
first suitable direct session to bind the order. See
[Group Operations On The Socket Master](transport.md#group-operations-on-the-socket-master).
A start belongs to one daemon process and is exchanged in the authenticated
hello/welcome described in [The start number](transport.md#the-node-session).
See [Startup sequence](#startup-sequence) for process startup. Online status
tracks liveness. The node's RT copy has its own readiness check, described in
[RT Snapshot Confirmation](transport.md#rt-snapshot-confirmation).

If a node announced its leave while its old link was still open, the handshake on the
replacement link brings it back online. A resumed session keeps its membership copy.

#### Publishing the cluster node list

In cluster mode, each node's master with an RT context publishes its local registry
to `hilosClusterNodes`. The rows carry `nodeId`, `name`, `role`, `capabilities`,
`address`, `online`, `lastSeen`, `placementMode` and `placementConfirmed`: the last
[placement mode](#r4-operations) this master knows of the node, and whether the node
confirms it, always true in the master's own row. Outside cluster mode the single
row says `open`, confirmed. After their other duties, the base `onNodeJoined()`
and `onNodeLeft()` hooks attempt to publish the applied registry before returning.
On success, a project override sees the applied changes immediately after calling
the parent hook. If publication is already running, a nested request stays pending.

The master applies snapshot entries in the order received. Each accepted offline
record that is still current gets its own project notification. The master groups
consecutive offline changes into the next publication pass. If a snapshot supplies
an offline record, an updated live peer record that invokes `onNodeJoined()`, and
then another offline record, a successful join publication includes the first
offline record and the updated peer. The later offline record is applied after
the hook and stays pending for the next guarded iteration. Pending work makes the
master's next wait non-blocking.

Each attempt checks the current registry version and reads a fresh snapshot when
the version needs publishing. `HilosClusterNodesActions::publish()` adds missing rows
and applies the usual field diff to existing rows. Departed nodes retain their
offline rows. The master advances the published version only after the entire pass
succeeds. A new request or registry change during publication keeps another pass
pending.

A publication failure is logged and leaves one retry deadline per master, 60 seconds
after the failure on the monotonic clock. A new membership event can prompt an
earlier pass. If that pass fails before the deadline, the original deadline holds.
Success cancels the timer and invalidates its callback while preserving new
publication requests. At the deadline the callback clears the timer and requests
a guarded pass. If that pass fails, it sets a fresh 60-second deadline. A healthy
list with no membership events needs no periodic wakeup.

A failure during initial mounting retains its deadline until startup binds the event
loop. Wait-source reconciliation arms any newly retained deadline. Terminal master
cleanup clears pending work, cancels the timer and invalidates its callback.

### Leadership hooks

The daemon also registers itself as the cluster `LeadershipObserver` at start. The
consensus coordinator (below) fires four transitions the daemon exposes as
overridable hooks:

- `onBecameLeader(int $term)` — this node won leadership for `$term`
- `onLostLeadership(int $term)` — this node stepped down (newer term or lost quorum)
- `onQuorumGained()` — the online master set reached a quorum
- `onQuorumLost()` — the online master set fell below a quorum

`onBecameLeader` and `onQuorumGained` default to no-ops; the other two carry the
HIL-341 reaction defaults below. A fifth hook, `onClusterWorkStop()`, is fired by
the framework (not the coordinator) on quorum loss and on a planned graceful-leave.
All run on the master loop, so overrides must stay non-blocking, and a project that
overrides `onLostLeadership` / `onQuorumLost` should call `parent::` first to keep the
framework default.

### Handing work out of the master (HIL-618)

Every hook above runs on the master loop and must stay non-blocking, which leaves a
project that discovers real work with nowhere to put it. `MasterSignalSender`, which
`DaemonManager` implements, is that place — two doors a project daemon reaches through
`$this`:

- `sendToAgent(string $agentType, ?string $agentIndex, string $signalName, SignalDataInterface $data)`
  — one named agent, wherever in the cluster it runs. Placement decides the route:
  local worker link, or the peer channel when the agent is placed on another node.
  It arrives as an ordinary `AGENT_SIGNAL` / `AgentSignalData` and is taken by the
  agent's own `onSignalAgent()`.
- `sendToWorkers(string $signalName, SignalDataInterface $data)` — every worker of
  this node, monopolistic ones included, and strictly this node: "all workers of a
  node" is addressed by naming the node. It lands on `WorkerManager::onDaemonSignal()`,
  an empty `protected` hook the project overrides. Agents inside those workers are not
  handed it — that is what `sendToAgent()` is for. The hook runs on the worker's tick,
  so it must not block either: see
  [worker-lifecycle.md](worker-lifecycle.md#message-types-from-daemon).

Both doors put a frame in a socket write buffer and return. Three things to know
before using them:

- **Delivery to an agent STARTS a stopped agent.** The local path is the one the
  router uses, and it starts an agent that is not running rather than dropping the
  signal. There is no "do not start" flag; the protected-mode and cluster-leadership
  gates on start apply as they always do. This is also the one place the call is more
  than a buffered write: starting runs the project's agent-daemon factory synchronously
  on the master loop, so that factory is master-loop code and is bound by the rule in
  [heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md) like everything
  else there.
- **Neither door reports delivery.** Both return `void` and swallow every failure,
  because an exception escaping here would end `run()` and take the node down. A
  refusal is written as `Master signal '<name>' to <addressee> dropped: <reason>` —
  as an error normally, as info while the node is leaving.
- **Order against the router's queue is not guaranteed.** These write to the socket
  at once; `SignalRouter::queueSignal()` drains at the end of the loop iteration.

**Use them only when the addressee is known by name and there is no route to declare.**
The ordinary way to move a signal is still `queueSignal()`, which routes by sender —
the signal's source and type decide where it goes, and a destination that changes with
the topology stays a routing rule instead of becoming a call site. This facade is the
imperative exception for the case routing cannot express.

**The framework's own worker broadcasts do not go through this door** — the access
re-decision announcement (HIL-644) carries its own frame and its own branch in the
dispatch pass. `sendToWorkers()` lands on `onDaemonSignal()`, which its own docblock
declares to be the project's hook and one the framework sends nothing through: a project
overriding it without calling `parent::` would silently kill a framework mechanism it
never knew it was standing on. A framework fan-out gets a named frame instead, which no
override can intercept.

### Answering a contained failure (HIL-619)

The master swallows what belongs to one connection so the node keeps serving the rest.
`onContainedFailure(ContainedFailure $failure)` on `DaemonManager` is where the project
hears about it — one empty `protected` hook for every guard, because the master is
one process and a project should not have to override one place per guard to count one thing.

The card is `Hilos\Core\Daemon\ContainedFailure`: the unit, the address, the failure.
It is the same card the worker's `onTickFailure()` takes (HIL-574); only the enumeration
of units differs, and the two are held together by `FailureUnit`. The master's units are
`MasterFailureUnit`:

| Unit | What failed | Address |
|---|---|---|
| `CONNECTION` | one live connection, read by its server's tick or by the loop's read callback | server name, plus ` acceptKey=<key>` once a WebSocket connection is past its handshake |
| `CONNECTION_ACCEPT` | an incoming connection the server could not accept | server name |
| `LOOP_ITERATION` | one iteration of the main loop, after which the node leaves | `daemon loop` |
| `AGENT_START` | one agent that did not come up, after which the node keeps running | the agent id, or `cluster singletons` for the project's singleton hook |

A further case, `FAILURE_HOOK`, names the hook itself as a guarded unit, but no card ever
carries it to the hook: the only reader of a card is the hook, and handing it its own
failure is the loop the guard exists to prevent. That one is written and stops there.

Four things the contract fixes:

- **The line first, then the hook.** The journal record is not the project's to replace;
  an overridable record is how a guard becomes the silent place it was built to prevent.
  Neither the wording, the level nor the limiter on repeats changed for this.
- **Called on every contained failure**, not in step with that limiter. The limiter keeps
  a storm out of the log; a project counting failures needs the storm counted honestly,
  because the storm is the thing worth reacting to. In one, the hook is called hundreds
  of times a minute.
- **A hook that throws does not take the node with it.** Its failure is written as
  `Failure in the contained-failure hook: ...` and the hook is not called again with it.
- **The loop iteration is reported before the exit flag is set.** That order is load
  bearing: it is the project's last chance to say anything outwards while the node is
  still serving, and the departure is held to `shutdownTimeout`, so a frame handed over
  there still makes it into the socket.

It runs on the master loop, so the hook does nothing costlier than a line or a counter —
no database, no file, no network, no waiting. Anything above that leaves through
`MasterSignalSender` (see above); the rule itself is
[heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md).

Not to be confused with `onException()`: that one answers a failure PHP could not place
anywhere and asks the process to leave, while this one is a report in the other
direction — the failure was caught and life goes on.

Servers are handed the seam (`ContainedFailureSink`) at registration, through
`ServerInterface` rather than by type: a server left without it would contain its
failures in silence, and silence is indistinguishable from a node that has none.

## Peer channel trust (HIL-1034)

Every link between two nodes is **mutual TLS** on the framework's own transport, and
there is no plain mode: the peer port is internal to the cluster, and a network that
encrypts the wire (a docker bridge, Tailscale) still cannot tell a node from any other
process on it — one behavior instead of a flag, as the incoming half already decided
(`AbstractTlsServer`, "There is no plain mode").

**What it defends against.** A *stranger*: a process on the same network without a
certificate of the cluster's authority. Before this, any process that reached the peer
port could introduce itself as any node — a master of `CLUSTER_MASTER_SET` included —
vote, and receive every RT and DB sync frame; the hello/welcome frames carry only
self-declared fields, including the readable node name, and no secret. A holder of a
valid node certificate is a member:
a vote can name a voter and a membership picture can describe other nodes. The session
identifies the topic owner. Only a node's own entry on its current session can replace
its first-hand record, including the identity supplied on a replacement handshake.
Third-party entries can introduce offline nodes and stop at the receiving registry.

**Node name.** `CLUSTER_NODE_NAME` is required on every daemon, including standalone.
A missing or empty value stops startup and names the key. `NodeName` trims it and accepts
one line of at most 64 Unicode characters with no control characters. It is a plain,
untranslated display label, not a secret or personal-data field; duplicate names are
allowed, and the per-node environment value is not compared across nodes for mismatch.
In cluster mode, `NodeIdentity` reads the value. Hello/welcome and membership entries
carry it as `name`. The master publishes the name through the `hilosClusterNodes`
runtime collection to page data. The readable name was introduced in peer protocol 25.
See [Publishing the cluster node list](#publishing-the-cluster-node-list).

To rename a clustered node, edit its environment and run `cluster:reload`. A rejected
value leaves the current identity in place; the existing node revision carries a valid
rename to the Daemon section, and other pages pick it up on their next update or opening.
A standalone rename takes effect on restart.
`CLUSTER_NODE_ROLE` takes effect at startup. If the configured role changes, the daemon
rejects the entire reload before updating its identity or announcing a membership change.

Each daemon or worker reload reads the active `.env` and `.env.example` once into a
candidate. Before publishing either file cache or the HTTP request-head timeout, it
validates the timeout and the process's startup ceilings against that candidate.
`cluster:reload` also runs the existing cluster identity checks. If any applicable
check refuses the candidate, the active env and example caches, HTTP timeout, startup
ceilings, identity and registry remain in place. On success, the HTTP timeout keeps its
existing hot-reload behavior; the running process continues to use its startup ceilings
until it restarts.

`SIGHUP` follows `Hilos::reloadEnv()` → `EnvAccessor::reload()`. A refused reload logs
the reason and returns before the manager requests its ordinary restart; a successful
reload keeps the existing restart path. A successful `cluster:reload` keeps its normal
response and, when effective ceilings differ from the master's startup set, appends a
line such as `Takes effect after restart: WEBSOCKET_WRITE_BUFFER_MAX_BYTES`. It compares
with that startup set on every call,
so repeating the same candidate shows the same keys and returning a key to its startup
value removes it from the line. Other node registration and announcement changes keep
their existing behavior.

**Trust.** One authority per cluster, one certificate per node, and the certificate's
common name (CN) is the node id. A neighbour is accepted only when its certificate is
signed by an authority of the trust file **and** names exactly the node id its hello
(accepting side) or welcome (dialing side) introduces. The name is checked by
`PeerLink` (`requireCertifiedAs()`), not by OpenSSL (`verify_peer_name` is off): a seed
is dialed by address, before anyone knows the name behind it, and one place of the check
serves both sides. The check stands before the link remembers the peer or tells the
server about it; a mismatch drops the link through the same branch as an incompatible
protocol version (`Peer link dropped: …`), and the registry is not touched. Addresses are
not a basis for trust (they churn, HIL-343), and neither are pinned fingerprints (the
membership is not known in advance, HIL-1244). The node declares its role in the
handshake. A master's vote depends on the exact pair of its certified node id and
its advertised file id in the saved voter set. `CLUSTER_MASTER_SET` supplies the
names for first assembly.

**Two environment values**, both required when `CLUSTER_ENABLED` is true:

| Value | Holds |
|---|---|
| `CLUSTER_TLS_CERT_FILE` | this node's certificate followed by its private key, one PEM |
| `CLUSTER_TLS_CA_FILE` | the certificates of the authorities the node trusts; several one after another while the authority is replaced |

**The start refuses.** `ClusterTlsConfig::fromEnv()` runs in `PeerModule` before the
peer port opens, and the first check that fails stops the start with its reason
(`ClusterConfigurationException`): a value is empty; a file does not read as PEM; the node
file has no private key that fits its certificate; the CN is not `CLUSTER_NODE_ID`; the
certificate has expired; no authority of the trust file signed it for **both** server and
client use (a node accepts and dials). Expiry is checked before the chain on purpose — the
chain of an expired certificate fails too and would name the wrong reason. Under 30 days
to the end the node starts and warns: `Cluster TLS certificate of node '<id>' expires on
<date>; issue a new one with cluster:tls:issue`. A node that started and quietly stayed out
of the cluster would be worse than one that did not start and said why.

**Who names a refused handshake, and why both ends.** A transport given a trust file names
every refusal as `SocketTlsHandshakeException` —
`Socket TLS handshake failed: <ip:port>: <OpenSSL's reason>` — which leaves the client's
read and takes the ordinary road of a failing connection: the rate-limited WARNING of
`ClientReadFailureLog`, the contained-failure card to the project, the link dropped. The
dialing side retries on its usual five seconds. In TLS 1.3 a refusal of the **dialer's**
certificate is known only to the accepting side: the dialer finishes its own handshake and
then finds the connection closed. So the accepting node always names it, and the dialer
names it when the reason is its own (it does not trust the acceptor). A dialer whose link
the peer closed after TLS and before any welcome writes one line per series to that target
— `Peer <host>:<port> closed before welcome; check the peer log` — and the next only after
a handshake with that target has been taken to its end. Such a close is not always a
refusal: the peer may have refused the certificate or lost the transport, so the line sends
the reader to the peer's log rather than naming a refusal. A duplicate link is not among
them: the peer welcomes it with its verdict before it closes it. A link the dialer dropped
itself before the welcome — a silence timeout, a frame it refused, the welcome included —
says so in its own line and is not blamed on the peer. A refusal on the peer port means a
misconfigured node or a stranger; the operator must see either. A public port (a TLS server
with no trust file, such as the stand gateway) asks no client for a certificate and closes
a refused handshake without a word, as before.

**Issuing — three framework commands**, all printing PEM to stdout and nothing else,
database-free and run in the CLI process (`cli-read`): they touch nothing the installation
owns, and where a file goes is the operator's decision.

```
cluster:tls:ca                       > cluster-ca.pem   authority: certificate + key, stays with the operator
cluster:tls:trust cluster-ca.pem     > ca.pem           the certificate alone - on every node
cluster:tls:issue m1 cluster-ca.pem  > m1.pem           node m1's certificate + key - on node m1 only
```

Keys are EC prime256v1, signatures sha256, serials from the secure random source. The
authority lives ten years; a node certificate lives ten years or what is left of the
authority, whichever is shorter. Every authority carries the same name, `Hilos cluster CA`,
so a certificate names its signer by key identifier (`subjectKeyIdentifier` on both,
`authorityKeyIdentifier` on a node): without it OpenSSL takes the first authority of that
name in a trust file as the signer, and a file holding two would refuse every node of the
second.

**Replacing.** A node certificate: issue a new one and restart that node. The authority: the
trust file carries the old and the new authority one after the other (in either order),
nodes restart one at a time; their certificates are reissued by the new authority, again one restart at a time; then
the old authority leaves the trust file. There is **no revocation list**: a leaked node file
is closed by replacing the authority. There is no hot reload of the files either, and no
session resumption — links are few (N−1 per node) and long-lived, and a restart re-reads
everything, as it does for the role and the seeds.

**Rolling out** is one step: a node of the old code and a node of the new simply do not link.
`PeerProtocol::VERSION` did not move — no frame changed. The stand of
binance-btc-tracker carries its own fixtures ([its README](../../../demo/binance-btc-tracker/README.md),
section "TLS fixtures") and a node of a foreign authority, `x1`, which scenario 17
shows refused on both ends and listed by nobody.

## The database both ends read (HIL-1206)

Every node of a cluster reads and writes one logical database — the project promises it
(`DatabaseGuarantee::ONE_LOGICAL_DATABASE`, [../app-topology.md](../app-topology.md),
*Database Guarantees*) — and the peer handshake checks it. A node pointed at another
database is not a member: the rows its neighbours read back after a sync (HIL-670) and
the entities read by processes other than their owner (HIL-631) would be other rows.

**The marker.** One row of the framework table `hilos_database_marker` (`id` = 1) names
the database: 32 hex characters, the node that wrote it and when. `Migration::initialize()`
creates the table beside `migration` ([../orm/migrations.md](../orm/migrations.md)).
Neither the server's `@@server_uuid` nor its host would do: on an honest multi-primary
setup each server has its own while the database is logically one, and such a check would
raise the alarm on exactly the right configuration.

**First write.** `PeerModule` reads the marker once, after the TLS files are checked and
before the peer server is built — a one-time bootstrap read of the master, allowed before
its loop like the anonymization gate's and the admin view mode latch's
([../antipatterns/heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md),
*Exceptions*). `DatabaseMarker::ensure()` reads the row; there is none — it inserts one.
The insert is the only arbiter, as with the schema rollout claim: a duplicate key on one
server, a certification conflict on Galera. A loser reads again; on Galera the winner's
row may not be readable there yet, so it waits a second and reads again, with no deadline,
writing `Waiting for the database marker another node is writing to become readable here`
on the first poll and every 30th after it. Then one INFO line:
`Database marker <marker> written by <node> at <time>, read from database '<name>' on <host>:<port>`.
The marker lives in the master's memory from here on; the handshake touches no database.

**On the handshake.** A hello and a welcome carry the field `markers` — the sender's
markers by kind: `database`, `directory:<name>` for every cluster directory of `$fs`,
`admin-view-mode`, and `default-language` and `project-time-zone` (*Cluster directories*,
*The admin view mode*, *The default language* and *The project time zone* below). The
field is required, and `PeerProtocol::VERSION` was raised to `9` for these markers, to
`10` when HIL-1297 added initiator identity, to `11` when HIL-1304 added WebSocket
readiness to the leader heartbeat, to `12` when HIL-1305 spread operator identity and
code admission, to `13` when HIL-1306 added sibling drops and page re-decision
announcements, to `14` when HIL-1232 added the cross-node command reply
([command-server.md](command-server.md)), and to `15` when HIL-1178 added the RT row
deletion sweep. A node of the previous protocol and a node of this one do not link,
with the line about the version. The accepting side on a hello and the dialing side on
a welcome check, in order: the protocol version, the certificate name, the markers.
The rule (`PeerMarkers::refusalFor()`): a kind named by either side is named by the
other with the same value. A breach drops the link through the existing branch —
`Peer link dropped: …` at WARNING — before the link remembers the peer or tells the
server; the accepting side sends no welcome, and the dialing side writes its own line
about a link closed before the welcome. The refusals, literally:

- `Peer handshake from node '<id>' names database marker '<theirs>', but this node reads '<ours>' from <place>: the two nodes do not read one database`
- `Peer handshake from node '<id>' names no database marker, but this node reads '<ours>' from <place>`
- `Peer handshake from node '<id>' names <kind> marker '<value>', which this node does not carry`

Both ends judge, not a leader alone: a leader judging by itself would find the stranger
already linked to every other node and exchanging syncs with them, and before the first
election there is no leader at all. In a full mesh every node dials every other, so every
node is the accepting side of some link and the refusal is named in the log of both.

**The refused node** is alive and alone. It dials its neighbours every 5 s and is refused
every time; the repeated lines are not thinned, as with a refused version or certificate.
It stays outside the other nodes' live roster. A master on its own cannot lead
unless its saved voter record and assembly state give it a quorum with its own pair
alone. A slave has no direct leader to serve. With the right database a restart can
pass the handshake and take part in the cluster according to its saved state.

**What does not carry a marker.** A single-node installation writes and checks none: there
is nobody to compare with. A restore does not bring one — the target keeps its marker, and
a target without one stays without one, so a production archive restored on staging does not
hand staging the production name. Only the primary connection carries a marker; the others
wait for the per-connection ownership mode (decision of 06.09.2026, R3).

**Cluster directories (HIL-1242).** A `$fs` directory declared `DirectoryScope::CLUSTER` —
tmp too, when declared so — is one more thing every node must share, and it carries a marker
of its own: the file `.hilos-cluster-directory.json` at its root,
`{"version":1,"marker":<32 hex>,"writtenBy":<CLUSTER_NODE_ID>,"writtenAt":<Y-m-d H:i:s>}`
(`ClusterDirectoryMarker`, `framework/backend/Fs/ClusterDirectoryMarker.php`). `PeerModule`
reads it right after the database marker, one directory after another in the order of
`FsContext::clusterDirectories()` — tmp first, then the registration order — and names each
as the kind `directory:<name>` (`PeerMarkers::directoryKind()`); the database comes first, so
a node on another database is named by its database. The first write is decided by the
filesystem: `FsPath::createExclusive()` opens the file with O_EXCL, and of nodes starting at
once on an empty directory one creates it and all read its marker back — not a temp file and
a rename, which would overwrite. A file that is there but empty or not yet JSON is one
another node is still writing; the node waits a second and reads again, with no deadline,
writing `Waiting for the marker of cluster directory <name> another node is writing: <file> is empty or incomplete; if no node is starting, it was left broken - remove it`
on the first poll and every 30th after it. A file that is JSON but not this build's shape
refuses the start: `Cluster directory <name> carries <file>, which is not a marker this build writes: remove it while no node of the cluster runs`.
Then one INFO line per directory:
`Cluster directory <name> marker <marker> written by <node> at <time>, read from <file>`.
On the handshake the kind is judged by the same rule and refused in the same words, the place
being `cluster directory <name> at <path>`:
`Peer handshake from node '<id>' names directory:data_export marker '<theirs>', but this node reads '<ours>' from cluster directory data_export at /app/data/data_export: the two nodes do not read one directory:data_export`.
The directory marker did not itself raise `PeerProtocol::VERSION`: the frame kept its
shape. At the time of the directory marker change, a node of the previous build that
named no directory kind was refused by the marker rule. What the marker means for the
files beside it, and who may remove it — [filesystem.md](filesystem.md), "The Guard".

**The admin view mode (HIL-1274).** After the database and directory markers,
`PeerModule` names the value of `HILOS_ADMIN_VIEW_MODE_ENABLED` as `on` or `off` under
the kind `admin-view-mode`. An unreadable value is `off`; `AdminViewModeStartup` writes
its own ERROR about it. The start writes `Admin view mode marker on, read from the
variable HILOS_ADMIN_VIEW_MODE_ENABLED` at INFO (or `off`). Both ends use the existing
marker rule, so the WARNING reads:
`Peer link dropped: Peer handshake from node '<id>' names admin-view-mode marker '<theirs>', but this node reads '<ours>' from the variable HILOS_ADMIN_VIEW_MODE_ENABLED: the two nodes do not read one admin-view-mode`.
A node from the previous build, carrying no such kind, is refused as
`Peer handshake from node '<id>' names no admin-view-mode marker, but this node reads '<ours>' from the variable HILOS_ADMIN_VIEW_MODE_ENABLED`.
Adding this marker kind kept the existing handshake frame shape and peer protocol version.

The marker compares the variable, not the mode decided at startup. In production the
shared database latch closes each node when it next starts; comparing the effective
mode would split a cluster whenever nodes restart one by one after closure. A node
started before the closure may still serve the old mode until its restart. Set the
variable to the same value on every node and restart them. During a rolling restart,
cluster work requires a connected group with matching markers and a live quorum.
A master counts its own eligible pair and the live exact `(nodeId, fileId)` pairs
on its direct links toward a majority of its full saved voter set. See
[voter-set-change.md](voter-set-change.md#r1-a-master-lives-by-its-last-saved-record).
With three saved voters the threshold is two. If two masters are up in the group
and one has a new file number, the group supplies one eligible vote.

The `test:admin-view-mode` lever refuses a clustered node, since it would switch that
node without changing its startup marker. The node-local runtime mode and the latch
are described in [admin-view-mode.md](admin-view-mode.md).

**The default language (HIL-1505).** With `HilosFeature::I18N`, `PeerModule`
adds the kind `default-language` after admin view mode. Its value is the exact
lowercase built-in code from `HILOS_DEFAULT_LANGUAGE`, resolved by
`DefaultLanguage::code()`. The marker is read once during bootstrap, before
constructing `PeerServer` and before `DaemonManager::run()`, and kept in memory
for the handshake. An absent or unknown code refuses startup. The INFO line is
`Default language marker <code>, read from the variable HILOS_DEFAULT_LANGUAGE`.
Both `hello` and `welcome` use the existing `PeerMarkers::refusalFor()` rule,
after certificate checks and before remembering or admitting the peer. A
mismatch is logged as:
`Peer link dropped: Peer handshake from node '<id>' names default-language marker '<theirs>', but this node reads '<ours>' from the variable HILOS_DEFAULT_LANGUAGE: the two nodes do not read one default-language`.
A peer from an older build without this kind is refused by that same rule:
`Peer handshake from node '<id>' names no default-language marker, but this node reads '<ours>' from the variable HILOS_DEFAULT_LANGUAGE`.
Without I18N, the node neither reads that env value nor carries this kind; a
peer naming it receives the common extra-kind refusal:
`Peer handshake from node '<id>' names default-language marker '<theirs>', which this node does not carry`.
The handshake DTO shape and `PeerProtocol::VERSION` did not change for this
marker kind. Scenario 42 proves the exact `ru`/`en` refusal on both ends,
exclusion from the mesh and absence of a provisioned `ru` row
([../testing/cluster-stands.md](../testing/cluster-stands.md)).

**The project time zone (HIL-1597).** Every project carries the kind
`project-time-zone`, whose value is the exact string from
`Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()`. At startup,
`PeerModule` writes the INFO line
`Project time zone marker <zone>, read from the variable HILOS_PROJECT_TIME_ZONE`.
Both `hello` and `welcome` use `PeerMarkers::refusalFor()`: a different value
is refused as
`Peer handshake from node '<id>' names project-time-zone marker '<theirs>', but this node reads '<ours>' from the variable HILOS_PROJECT_TIME_ZONE: the two nodes do not read one project-time-zone`;
a peer without this kind is refused as
`Peer handshake from node '<id>' names no project-time-zone marker, but this node reads '<ours>' from the variable HILOS_PROJECT_TIME_ZONE`.
The refusal is made at both ends before the peer is remembered. The handshake
DTO shape and `PeerProtocol::VERSION` did not change for this marker kind.
Scenario 47 proves refusal on both ends
([../testing/cluster-stands.md](../testing/cluster-stands.md)).

**Proof on the stand.** The cluster matrix starts five nodes at once on an empty database
(HIL-1228), and the first convergence passes only if all five read one marker — the race of
the first write, proven for free. Scenario 22 points a living node at another marker and
shows it refused on both ends and listed by nobody, while the rest converge
([../testing/cluster-stands.md](../testing/cluster-stands.md)).

## Consensus coordinator (HIL-339)

A clustered **master** runs a self-written, raft-like coordinator
(`Cluster/Consensus/ClusterCoordinator`) that decides leadership behind the
`Leadership` seam. It takes raft's leader-election and anti-split-brain only — no
replicated log or state machine.

- **Transport.** Hello, welcome and the membership topic carry the `voting` fact
  on the existing mesh. The election frames are
  `PeerRequestVoteDTO`, `PeerVoteReplyDTO` and `PeerHeartbeatDTO`, and a leader
  asks a master to save its record with `PeerVoterRecordDTO`. See
  [Transport](transport.md#four-delivery-classes) for session and writer eligibility.
  Slaves have no consensus coordinator. They follow the current leader through
  membership.
- **Quorum.** The threshold is `floor(n/2)+1` for the full latest locally saved
  voter set. A ready master counts its own matching pair and at most one exact
  saved pair per usable direct master. A link cut can drop a vote from that count
  while the logical session and its registry entry are still online. A master
  below the threshold stops leading. See
  [The Record And The File](voter-set-change.md#the-record-and-the-file).
- **Election.** A ready master with its exact pair and a live majority can stand
  when its randomized election timeout expires. The bounds are
  `CLUSTER_ELECTION_TIMEOUT_MIN_MS` and `CLUSTER_ELECTION_TIMEOUT_MAX_MS`.
  It first polls the voters of its record, which raises no term and saves
  nothing, and campaigns only after a majority of them has agreed. A master that
  leads with a live majority, or has heard its leader within the shortest
  timeout, refuses both the poll and the vote and keeps its term.
  The candidate saves the new term and its own vote before sending
  requests. A voter decides by the candidate's record and saves its grant for
  the candidate's exact pair before replying. A repeat for the same pair can use
  the saved vote. Losing quorum or a role clears collected replies and keeps the
  local vote for that term. The full conditions are in [R5](voter-set-change.md#r5-votes).
  Every winner saves and publishes its record in the term it has won before
  assuming authority, and then has a majority confirm it, as in
  [R4](voter-set-change.md#r4-a-new-leader-confirms-its-record-first).
- **Terms and timers.** A higher term is saved before use. It can come from a
  handshake, a heartbeat, a newer voter record, a vote request the master
  grants, an answer to a request of its own, or the leadership claim of a direct
  master. The claim is how a former leader learns of its successor from a
  neighbor they share. The coordinator
  restores the local term and vote on restart. The current election term
  can exceed the author term of the saved record, whose version compares
  author term first and record number second. During first assembly
  `knownTerm` from accepted handshakes, including a slave that outlived every
  master, can raise the in-memory floor before the first durable vote or
  positive record. This lets the next winner lead above the term of the
  slave's saved placements and adopt them (HIL-2368). The leader sends a
  one-way heartbeat every
  `CLUSTER_HEARTBEAT_INTERVAL_MS`. The end of the leader's logical session
  expires the follower's election timer. A link cut alone leaves the timer
  running, and when it runs out the follower polls. At `PHP_INT_MAX` the master
  logs an ERROR and cannot campaign.
  It can still follow a leader and grant a vote in that term.
- **Driver and diagnostics.** The peer server installs the master's
  coordinator through `ClusterContext::registerLeadership()` and dispatches
  ready consensus work after peer input. Changed assembly waits, including
  missing links or missing saves, and ordinary election and quorum transitions
  are INFO. A voter set conflict is an ERROR naming the disagreeing masters
  or record version. Peer link drops and handshake refusals have their own
  WARNING diagnostics. See [Graceful shutdown](#graceful-shutdown) for the
  failed-publication exit.

## Role-based singleton duties (HIL-340)

Singleton duties run on **exactly one node cluster-wide** — the leader, or the sole
node when cluster mode is off. Each main-loop iteration the daemon gates singleton
agent start and cron behind `amLeader()` (`Hilos::$cluster->amLeader()`, which is true
for a `StandaloneLeadership` daemon). WebSocket admission follows the separate
readiness rule above:

- **Cluster-singleton agents.** `ensureSingletonsStarted()` is an ensure-once for the
  "leader AND local workers ready" start condition (the two arrive in any order). The
  first tick both hold, it fires `WorkerServer::onBecameSingletonHost()` and sets an
  internal `singletonsStarted` flag; real `startAgent` calls happen once per
  leadership term and once more after each worker that dies hosting agents (the
  loss re-arms the flag, HIL-502) — never per tick, and never while the node is
  leaving. The base `onBecameSingletonHost()` queues
  `INITIAL_AGENTS_START` (launching the bootstrap agent list via routing); a project
  override calls the parent first, then can start its own cluster-singletons (e.g.
  one agent per active bot).
  When `CHANGE_LOG` is enabled, the framework also requests its registered
  `CLUSTER` + `LEADER` journal agent directly through `startAgent()`; the agent's
  daemon places it in a monopolistic worker. This is a feature-specific lifecycle
  start, not another entry in the project bootstrap list. A thrown start failure
  is logged and contained as `AGENT_START`. The same direct request runs after a
  protected-mode lift, including when freeze refused the first start before it
  could enter the remembered roster.
  When Status is enabled, the base hook then requests each cataloged `CLUSTER` +
  `LEADER` component type through the ordinary `startAgent()` path, containing
  failures per type. `NODE` and `CLUSTER` + `POLICY` components stay on their
  per-node and placement paths. The hook's Status behavior and freeze-resume path
  are described in [Status component startup](status-page.md#startup-paths).
  With `NOTIFICATION_DELIVERY`, the framework requests the owners of every
  registered channel after Status: index `null` for a singleton, or string
  indexes `1..poolSize()` for a pooled descriptor. The requests do not depend on
  each channel's enabled setting; the same pass runs after a protected-mode lift.
  The owner set is derived from the registered descriptor and route on each pass,
  not kept as a second roster. The descriptor's `poolSize()` reads constants or
  environment values on the master, without recipient, transport, DB or RT state.
  `CLUSTER` + `POLICY` owners use `requirePlacement()` when cluster placement
  exists; placement performs the ordinary start with deduplication and freeze
  gates. Other owners use `startAgent()` directly.
  `WorkerServer::onInitialWorkersReady()` is now a per-node "local workers up" hook
  only and no longer starts singletons.
- **WebSocket.** Every master accepts browsers (HIL-1304); a slave never does.
  HIL-340's leader-only gate was lifted after cross-node routing arrived in
  HIL-180 and HIL-668. In production, put only masters in the load balancer's
  upstream and list that shared proxy in `HILOS_TRUSTED_PROXIES` on each master.
  A drained master closes its browser port, so the balancer must pass a refused
  connection on to the next master of the upstream. nginx does that by default
  (`proxy_next_upstream`).
  A person's tabs behave across masters as they do on one: sibling drops after
  session rotation and open-page re-decisions travel over the peer mesh (HIL-1306).
- **Cron.** `checkCronJobs()` runs only inside the gate.

**The placement gate.** Where an agent may run is declared once, in its `Hilos::AGENTS`
entry, on two axes: `AgentRegistryKey::SCOPE` (`AgentScope::CLUSTER` | `AgentScope::NODE`)
and `AgentRegistryKey::PLACEMENT` (`AgentPlacement::LEADER` | `AgentPlacement::POLICY`).
`WorkerServer::startAgent()` reads them and refuses accordingly, covering **both** the
bootstrap-list path and direct project starts: a `NODE` replica starts anywhere, a
`CLUSTER`+`LEADER` singleton only where leadership sits, and a `CLUSTER`+`POLICY`
singleton only where placement put it. Both defaults are fail-safe — an undeclared axis
under-runs an agent (safe) rather than double-running a truth source (a correctness bug).
On a follower whose placement view names this node, the gate refuses the start, not the
frame: a `CLUSTER`+`POLICY` frame arriving before the leader's order waits at the master
signal door, as described in [agent-lifecycle.md](agent-lifecycle.md).

**Placing the policy agents.** `DaemonManager::ensurePolicyAgentsPlaced()` runs inside
the leader gate, next to `ensureSingletonsStarted()`, and places every `CLUSTER`+`POLICY`
agent the registry declares without an index. It declares only missing records: `Failed`
and `Unplaced` remain tracked, and their retries belong to `ClusterPlacement`. Addressing
any `CLUSTER`+`POLICY` agent, singleton or indexed, also asks that same placement door;
`NODE` replicas and `LEADER` agents do not. A final negative verdict releases the held
frame immediately (HIL-1041); the background queue does not retain it. Indexed pools
keep their size with their caller — the probe supervisor declares only its own 0..9,
while delivery pools take their size from the descriptor's `poolSize()`.
With cluster mode off the same pass hosts the agent locally, waits for `workersReady`
and keeps `POLICY_PLACEMENT_RETRY_SEC`: a single node is its own leader and data plane.

On lost leadership only the `CLUSTER`+`LEADER` agents are stopped
(`WorkerServer::onLostSingletonHost()`). A replica was never tied to the term, and a
policy-placed singleton lives on the node the policy picked — its failover belongs to
placement (HIL-183), not to the leader's list.

Placement state is **not** persisted (MySQL is kept out of coordination).
A new leader starts from its local hosting facts, the fresh copies of
`hosted_agents` on the exact peer sessions and the best confirmed placement
registry it already has. Cluster singletons are launched fresh (see HIL-341
below). A node's [placement mode](#r4-operations) is no part of that state: the
node keeps its own in a file, and no other node writes it down.

Policy, probe fleet, project pools and addressed placement all wait per agent.
A live session with an unresolved possible former host keeps that address
held. A departure still carries its self-fence and failover grace for affected
addresses. A later source fact, recovered record or deadline wakes the affected
work. Before resuming it the leader checks demand, authority and the order
again. Other addresses can proceed once their possible old placements are
ruled out. See [Addressed Placement And Stop](transport.md#addressed-placement-and-stop).

## Who may carry placed work (HIL-445)

Recorded because on 26.07.2026 a master's work was expected to be picked up by a
neighbor when that master went down, and no log could say there had never been any:
"this master carries nothing" was an empty configuration string, not a decision. Five
statements; the mechanism they govern is built by HIL-447 and HIL-448.

1. **Role is not a placement gate, and is not going to become one.** Candidacy is
   decided by what a node *declares*, never by whether it is a master or a slave.
   Selection works this way: `ClusterPlacement::pickBestNode()` builds a candidate from
   every online node, and `PlacementCandidate::accepts()` — a confirmed `open`
   [placement mode](#r4-operations), required tags, a declared capacity, free room for the
   agent's cost and its mandatory slot — is the whole hard gate, the one implementation
   both the policy and a placement by node name go through, and the one the node that
   receives the place frame passes again before it starts anything (HIL-447). The word
   "master" appears nowhere in it.
2. **A master may carry placed work, and carries node replicas today.** A
   `NODE`-scope replica starts on any node (the placement gate in
   `WorkerServer::startAgent()` lets it through), and scenario 11 —
   `scenario_11_cross_node_db_fact` writes on m1 and reads on m2 — runs the
   `db_probe` replica on two masters that carry placed work as well, on the
   online-testing stand. A replica is not
   placed by the policy, needs no declared capacity and takes no slot: `slots` caps the
   placed agents of a node, not its `NODE` replicas or the `LEADER` singletons it hosts
   as leader. The masters of
   binance-btc-tracker and ecommerce-shop take no placed work, and by rule 4:
   they declare no capacity.
3. **The leader carries work by construction, and is a legal placement target — last
   among equals.** A `CLUSTER`+`LEADER` singleton runs where leadership sits (see *The
   placement gate* above). For policy placement, among otherwise equal candidates the
   node-selection policy picks the leader last, and when no other eligible candidate
   exists the work goes to it rather than staying unplaced: a three-master cluster with
   no slaves must still place its work. It is a ranking rule in the
   tiebreak chain of `BestFitPlacementPolicy::selectNode()`, not a gate. It sits right
   after the load after placement and before the head count: behind the head count the
   leader would take every N-th agent as soon as the other nodes caught up. Every placed
   agent loads a node by at least its slot (HIL-447), so the loads part as soon as the
   nodes hold different shares, and a leader whose load after placement is lower gets the
   work — last among equals, never barred. On a stand of equal masters that carry work
   the leader therefore takes its share too, the last in each round of equal shares, and a
   master carrying work that wins a term keeps it; what follows when a leader carrying work
   is cut off is in *Quorum-loss reaction* below (HIL-1217).
4. **Acceptance of placed work must be declared.** A node that declares no capacity is
   not a candidate; the declaration is the capacity model (see *Consumable capacity and
   agent cost* below), and the refusal that names its absence is the machine-readable
   `no_declared_capacity` (see *Why placed work does not run* below). This inverted the
   earlier default, where an agent that declares no required tags ran anywhere and "this
   master carries nothing" was produced by an empty configuration string rather than by a
   decision. The rule is in the code: a node
   with no `key=value` in `CLUSTER_NODE_CAPABILITIES` is no candidate for the policy, a
   placement naming it is refused (`PlacementCapabilityException::noDeclaredCapacity()`),
   and every clustered node logs at start which capacity it declares or that it declares
   none — so the stand's masters with `""` accept no placed work by rule.
5. **There is no master-specific ceiling, and none will be added.** How much work a node
   accepts is one model for every node: consumable capacity and an agent's declared cost,
   and the cap — the `slots` a node declares, one taken by every placed agent (HIL-447) —
   with the honest refusal: `insufficient_capacity`, naming each resource the node is
   short of, the slot among them, with the agent's cost and the node's free amount (see
   *Why placed work does not run* below). A busy master is a scheduling question, not a
   role question — agent work runs in a worker *process*, not on the master loop
   ([agent-lifecycle.md](agent-lifecycle.md)), so the risk is host CPU/IO contention,
   not a blocked event loop.

## Consumable capacity and agent cost (HIL-448)

Placement is resource accounting, not a pick by labels and head count.

- **Capacity.** A node declares it in `CLUSTER_NODE_CAPABILITIES`, parsed by
  `NodeCapacities::fromTags()`: a bare token (`worker`, `gpu`) is a boolean capability, a
  `key=value` token with a number (`ram=10`, `slots=4`) is a consumable stock of the
  resource `key`. Resource names are free — the resource worth guarding is the project's
  (model slots, GPU memory), and the framework cannot list it. One name is the framework's:
  `slots`, the stock the mandatory slot is taken from (below). A node declares capacity when
  it has at least one numeric tag, zero included; a resource it does not name is 0.
- **Cost.** An agent declares it through `placementProfile()` on its daemon proxy:
  `ResourceProfile::costs(['ram' => 2.0])`, zeros dropped, a negative value a
  `LogicException`, and so is any value for `slots`, which is reserved: the agent declares
  its project cost only. The default `ResourceProfile::none()` declares no project cost —
  which is not the same as costing nothing, see the slot below. The leader reads the
  cost on its master loop each time it chooses a node, so it comes from the agent type, index
  and constants — no database, file or network I/O
  ([heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md)). An agent that does
  not know its appetite in advance (an LLM worker under different models) declares a
  reservation; nothing measures live consumption.
- **The mandatory slot (HIL-447).** What placement charges is
  `ResourceProfile::forPlacement()`: the project cost plus `slots=1`, the same profile back
  when it carries the slot already, so normalizing twice never charges two. Every read of a
  cost in `ClusterPlacement` goes through `placementCost()`, and `PlacementCandidate`
  normalizes once more inside `shortfalls()` and `loadAfter()`, so a policy that hands it
  `none()` directly still meets the slot. An agent with no project cost is therefore no
  longer free: a node that declares `slots=N` runs at most N placed agents, and a node that
  declares other capacities but no `slots` runs none — refused for want of a free slot,
  which is a shortfall, not for want of a declaration, which only a node with no
  `key=value` at all gets. The stands' receiving nodes declare `slots=64` beside their
  `worker` and `ram`; that is stand configuration, not a hidden default — a node that does
  not declare it takes no placed agent. Nothing counts slots on its own: there is no slot
  counter and no stored cost.
- **Held capacity is derived, not counted.** For a node, it is the sum of the effective
  costs — slot included — of the leader's registry records on it in state Placing or
  Started; Unplaced, Refused, Failed and Stopped hold nothing. The record of the agent being
  placed is left out, so its old reservation never blocks its own re-placement. The cost is
  read from the executor at the moment of choice — `PlacementRecord` does not store it.
- **Gate** — `PlacementCandidate::accepts()`: a confirmed `open`
  [placement mode](#r4-operations), every required tag, a declared capacity, and
  free (declared minus held) at least the cost for every resource the agent costs.
  Oversubscription is refused outright; to oversubscribe, declare more than the hardware has.
  `ClusterPlacement::placeAgentOnNode()` checks the same gate against the same occupancy, so
  a placement by name cannot overfill a node past the accounting.
- **The node's own gate (HIL-447).** A node that receives a place frame passes the same gate
  in `ClusterPlacement::onPlaceAgent()` before it starts or defers anything, judged by what
  it knows first-hand: the placement mode it is in, the tags it advertises now, and held =
  the agents it hosts plus the starts it accepted while a worker is raised for them, each
  agent once, the agent being placed left out, at the same effective costs. It does not
  read its own placement registry, which on a node that does not lead is a copy and not the
  whole picture. A waiting start holds its slot until it is seated and gives it back when
  the start fails or the agent is stopped. A refused frame is answered with the ordinary
  failed status carrying the gate's text and its refusal (see *Why placed work does not run*
  below); the leader records it Failed with both, which holds nothing.
- **Ranking** — `BestFitPlacementPolicy`, in order: the lower load after placement (the
  highest, over the costed resources, of held-plus-cost over declared; equal within `1e-9`),
  which fills the nodes to equal shares — proportional to capacity — and sends a heavy agent
  where it is the smaller share; a node that is not the leader ahead of the leader (HIL-445
  rule 3, placed before the head count so it keeps biting); fewer live placements; the
  greater total declared capacity; the smaller id. No placed agent scores 0 any more: one
  with no project cost is ranked by its share of each node's slots, so a fleet of them
  fills the nodes in proportion to the `slots` they declare, and the head count only
  breaks a tie between equal shares. At unequal shares the leader can win the work.
- **Release and a new leader need no code.** An idle stop forgets the record, explicit
  cancellation leaves a `Stopped` tombstone, a move rewrites the record,
  a node loss either moves it or degrades it to Unplaced — each frees the reservation by
  moving the record. A dead node is not online, so while its failover grace runs it is no
  candidate and its reservation stands in nobody's way. A fresh leader derives held capacity
  from the registry as it reconciles fresh hosting facts and inherits prior records.
- **What spends no capacity.** `NODE`-scope replicas and `CLUSTER`+`LEADER` singletons are
  not in the placement registry — no node is chosen for them, and they take no slot. The
  operator declares a node's capacity net of what the node carries by itself.
- **Waiting and retry (HIL-446).** New work that fits nowhere gets one `Unplaced` record
  with `nodeId=null`, reason and refusals; an error before choosing a host gets `Failed`
  with `nodeId=null`. Repeated requests upsert the same agent id. The active leader
  retries at most one eligible waiting agent per tick in round-robin order.
  Periodic attempts are at least five seconds apart per agent. A node joining, a node
  becoming confirmed `open` or a live reservation being released makes `Unplaced`
  eligible sooner, without placing inside the event callback; `Failed` always keeps its
  five seconds. Diagnostic revisions release no capacity and cannot wake the queue. The
  periodic pass also covers missed events.
  On-demand asks share this interval across asking nodes and get the last negative verdict
  immediately while it holds. For an address, `PlacementAsks` holds either one live
  `PlacementAsk` or a monotonic retry deadline; only pauses enter its deadline queue. The ask
  captures the leader and term. With no leader or term, no peer request is sent and the
  address pauses for five seconds. Repeated addressing sends no duplicate while that same ask
  is open, and its outcome callback applies only while that exact ask still owns the address.
  Replacing the ask makes its late outcome inert. The peer transport separately matches
  `requestId` in the inventory for the exact `PeerNodeSession` that carried the request.
  A transport outcome without a valid placement reply closes the request without a placement
  verdict and starts the five-second pause from that outcome. A placement fact wakes held
  demand separately: it clears a pause for an immediate attempt, reuses an open ask to the
  same leader and term, or replaces an ask when the authority changed. A leader asking for
  its own placement takes the local path without a peer request. `Placing` waits for its
  outcome; `Started` is reused; `Refused` is terminal. Started, refused and explicitly
  stopped work leaves the local retry schedule, and leadership loss drops that schedule.
  Waiting/retry/resumed log lines describe transitions and actual attempts; an identical
  failed retry does not repeat the waiting entry or `onPlacementDegraded()`.
- **Explicit cancellation and idle stops.** `stopAgentOnNode()` cancels the old intent,
  removes its local retry schedule, last refusal, placement asks and held demand, and answers
  its waiters once through the existing verdict sink with `Failed`, `placement canceled` and
  no refusals. An outcome arriving later for the canceled `PlacementAsk` is discarded by its
  identity check. Null is a legitimate addressee for `Failed`/`Unplaced` work that runs nowhere:
  no stop frame is sent. The registry keeps a `Stopped` tombstone, with no diagnosis,
  address, reservation or retry. With a real node it still awaits stop-ack; acknowledgement
  replaces that node with null and preserves cancellation. New explicit placement or request
  waits for this confirmation, then starts fresh intent; old waiters already answered by
  cancellation are separate from the new demand. The exact Stop outcome or a
  causal hosted fact confirms that stop. A late live entry for the canceled
  placement can prompt a Stop for that instance. A stale result cannot clear
  a fresh assignment. A `Refused` truth-source verdict remains terminal.
  Automatic POLICY/bootstrap and fleet passes declare only absent records
  and do not lift tombstones. These records are hidden from `inspect`'s working
  `placements` rows. `Placement canceled: '<agentId>'` logs the explicit
  transition. A cluster stand asks for this cancellation with the test-only
  `test:cluster:agent:cancel`, on the leader alone: any other node refuses.
  An ordinary idle removal forgets the record so the next
  addressed frame can start the instance again.
- **Complete peer snapshots (HIL-446).** The leader publishes each changed
  registry revision in the [placement view](transport.md#placement-view),
  including changes to diagnoses, cancellations, deletion and a confirmed
  empty registry. The complete snapshot includes `Placing`, `Started`,
  `Failed`, `Unplaced`, `Refused` and explicit `Stopped` tombstones, with
  nullable host and diagnosis. Only addressable `Placing` and `Started`
  work goes in the accompanying map, grouped by host. Waiting work and
  tombstones pay no capacity and gain no routing address from the copy.
  Each node retains its last confirmed complete registry during leadership
  changes. On a new session or authority change the saved copy can travel as
  the recovery basis in [hosted agents](transport.md#hosted-agents).
  Inheritance orders donors by term and revision within one leader and
  term. A donor can relay a copy stamped by another node. Future terms and
  conflicting sources in one term cannot advance the accepted copy.
  A newer empty registry or deletion supersedes older waiting and canceled
  intent. Late donors recover only unresolved history and respect newer
  orders and live facts.
  Inherited `Placing` and `Started` records without fresh host proof hold the
  address while placement remains possible. Once covered by evidence, an
  absent instance can be queued again. Fresh hosted instances can be adopted
  without a second start. A `Stopped` tombstone suppresses stale work and
  holds newer explicit demand until the exact Stop settles. `Refused` is
  re-evaluated through new-term declaration and never enters automatic retry.
  Recovered `Failed` work waits five seconds and `Unplaced` becomes eligible
  when its address is clear. Recovered waits restore `placementRefusals`.
  A restarted leader learning its own older snapshot in the same term
  publishes above that revision, including an empty result or deletion.
  A new term has its own revision sequence.
  `inspect.placementSnapshot` reads the complete original or retained copy
  on any node, including without a leader, in the peer snapshot shape.
  `placements` shows the leader's working rows with nullable `nodeId` and
  excludes tombstones. `placementRefusals` shows last-attempt diagnoses.
  These in-memory copies can recover a revision delivered to a surviving
  node. A leader dying before its last edit is delivered can lose that edit,
  and losing all copies loses the live accounting. Live scenario 43 on
  ecommerce-shop proves retry after a slave returns. Scenario 44 on
  binance-btc-tracker checks complete replicas before leader death,
  inheritance through re-election and quorum loss, and automatic start
  when slots return. Both restore the original full stand.
- **When capacity returns.** See [Live cluster maintenance](#live-cluster-maintenance)
  for the distinction between retrying waiting work and draining a node.

## Why placed work does not run (HIL-447)

A placement that lands nowhere says why, as data rather than as a message to parse. The gate,
`PlacementCandidate::refusal()`, answers with a `PlacementRefusal`: the first gate the node
failed, checked in this order, with that gate's details and no others.

| `reasonCode` | The node | Details |
|---|---|---|
| `placement_blocked` | is confirmed [blocked](#r4-operations) for new placements | none |
| `placement_mode_unknown` | has no [placement mode](#r4-operations) confirmed to the node that judges it | none |
| `missing_capabilities` | does not advertise every tag the agent requires | `missingCapabilities`: the tags it lacks |
| `no_declared_capacity` | declares no `key=value` at all, so it takes no placed work | none |
| `insufficient_capacity` | has less free than the agent's effective cost of some resource, the slot included | `shortfalls`: per resource, the agent's `cost` and the node's `free` |
| `no_online_nodes` | — there is no online node to judge at all | none, and `nodeId` is null |

Every code but the last names its node, and the last is never used to mask a shortage of
room. `no_declared_capacity` and a missing slot are two answers: the first is a node that
by its declaration takes no placed work — the stands' masters with `""` — and the second a
node that does take it and has no slot free, or declares other capacities and no `slots`:
`insufficient_capacity` with `{"slots": {"cost": 1, "free": 0}}`. A `NODE` replica or a
`LEADER` singleton is never refused for a slot; `slots` caps placed agents only.

```json
{"nodeId": "s1", "reasonCode": "insufficient_capacity", "missingCapabilities": [],
 "shortfalls": {"slots": {"cost": 1, "free": 0}}}
```

- **One structure, never read back out of a text.** The gate builds the refusal, and
  `PlacementCapabilityException` carries it as `refusal` beside its unchanged text, built
  by the same factory from the same data. A host that refuses a Place answers
  its `peer_request_outcome` with a nested `peer_agent_status` of `failed`.
  `error` holds the text and `refusals` holds the gate's refusal. A failure from
  outside the gate carries `refusals: []`. The leader answers a node that asked
  for an agent with `peer_request_outcome`: `done` carries a nested
  `peer_placement_verdict`, placed
  with `refusals: []` or not placed with the text in `reason` and the refusals
  behind it — every online node's when none fit, the gate's when the node it tried
  refused. A node that does not lead in the requested term returns `refused` with
  `not_leader` and no placement reply. On the wire
  `shortfalls` is an object even when empty and
  `missingCapabilities` a list. An unknown code, a missing or mistyped field, details that
  do not fit their code, or refusals on a success is a `PeerTransportException`, which
  drops the link. Peer protocol 20. What the asking node's verdict sink is told stays the
  text.
- **When no node fits.** The attempt judges every online node at the same cost the policy
  saw and keeps one refusal per node, ordered by node id. When some node does clear the
  gate and the project's `PlacementPolicy` declined it by a rule of its own, the list is
  empty and the reason says the policy declined: no capacity refusal is made up for it.
- **The record says why.** A `PlacementRecord` in `Failed` or `Unplaced` carries the
  attempt's `reason` and `refusals`; a `Placing`, `Started` or `Refused` (HIL-696) record
  carries neither. A failover that finds no node degrades the agent to `Unplaced` with every
  node's refusal, and a real retry that still places it nowhere rewrites them as of
  that retry. A move the gate
  refuses leaves the agent's running record as it was. Two failures of one agent that say
  different things are two revisions of its record, compared by value.
- **The last refusal is the leader's diagnosis, not a queue.** The leader keeps the last
  failed attempt of each agent, `PlacementRefusalSnapshot` — type, index, id, reason,
  refusals — replaced by the next failure. New work no node takes also has one `Unplaced`
  record with no host, from which the shared leader retry is derived (HIL-446). Only a real
  attempt writes the diagnosis — choosing a node without placing (`bestNodeFor()`) writes nothing —
  and it is dropped by an accepted attempt, by the agent's start or re-adoption from a
  fresh hosted copy, by an explicit stop, and with leadership, won or lost. A node that
  does not lead shows none. A new leader restores waiting diagnoses as it inherits the
  complete records. Other last-attempt history remains local to its term.
- **Where to read it.** `test:cluster:inspect` on the leader. Each row of `placements`
  carries `reason` and `refusals` — `null` and `[]` unless its record failed or is
  unplaced — beside the order's `placementId` and `workerStarted`, whether the worker
  confirmed that exact order. `placementRefusals` lists the last refusal of each agent:

  ```json
  "placementRefusals": [
    {"agentType": "hilos_probe_ballast", "agentIndex": "7", "agentId": "hilos_probe_ballast:7",
     "reason": "no capable and online node fits the agent",
     "refusals": [
       {"nodeId": "m1", "reasonCode": "no_declared_capacity", "missingCapabilities": [], "shortfalls": []},
       {"nodeId": "s1", "reasonCode": "insufficient_capacity", "missingCapabilities": [],
        "shortfalls": {"ram": {"cost": 2, "free": 0}}},
       {"nodeId": "s2", "reasonCode": "insufficient_capacity", "missingCapabilities": [],
        "shortfalls": {"ram": {"cost": 2, "free": 0}}}]}]
  ```

  The empty `shortfalls` of `m1` print as `[]` here although the daemon and the peer wire
  write `{}`: the CLI decodes the daemon's reply into PHP arrays before it prints it, and an
  empty one prints as a list. A reader of this output takes an empty list there for the
  empty map it is. Nothing of it is written to RT or shown in the Daemon section. On the
  ecommerce-shop stand, scenario 18 reads this refusal of the ballast its full slaves cannot
  take, and scenario 37 recreates the slaves with 20 slots and asks a slave for fleet
  members until one is refused for want of a slot on each.

## Live cluster maintenance

### What the cluster can prove today

**Identity and authority.** A node introduced by a neighbour enters the
registry offline. Its own [handshake](transport.md#the-node-session) puts it
online and identifies the process by `(nodeId, start)`. Display names may
repeat. For voting, the relevant identity is `(nodeId, fileId)` in the
master's saved record. A ready master without that pair can follow the leader
and save records. Its local file confers no vote or candidacy. Admission,
placement mode and drain are independent of voting. Use the same initial
list on all masters of the first assembly and compare saved pairs for the
running cluster. Fewer visible pairs leave the threshold unchanged.
Reloading node configuration neither changes the startup role nor grants
a vote. Check [browser readiness](#websocket-readiness-gate) separately.
A master can open its WebSocket in degraded mode and a slave has no browser
entrance.

**Placement and retry.** A master can carry `POLICY` work. Best fit ranks
eligible online nodes by load after placement, with head count only a
tie-breaker. Even a named target must be confirmed `open` — the source a
planned move returns its agent to excepted — and have the
required tags, declared capacity and enough free resources for the cost
including one slot. The leader subtracts other `Placing` and `Started`
reservations. The receiving node checks again against its own mode and its
hosted and pending starts, counting each agent once and excluding the order's
own.

- For `Unplaced`, check [why no node took the work](#why-placed-work-does-not-run-hil-447).
  There may be no online candidate, a blocked or unknown placement mode,
  missing tags, no declared capacity or too little free capacity. A project
  policy can also decline a node that fits.
- `Failed` records an error during selection or a failed attempt on a host,
  including a refusal at the receiving node's own check.
- The leader retries both waiting states periodically at five-second
  intervals or longer. A join, a return, a node becoming confirmed `open` or
  a released reservation can advance an `Unplaced` retry. It leaves `Failed`
  on its timer and `Started` where it runs, even with a 9/1 split.
- A conflicting RT ownership claim can produce `Refused`, which excludes
  the agent from automatic retry for that term.

**Whether an agent may be moved.** The leader answers for one agent at a time
whether a planned move may take it off its node, and names one obstacle at
most:

| Obstacle | What it says | Can pass by itself |
|---|---|---|
| `node_duty` | a `NODE` agent has a copy on every node, so there is nowhere to move it | no |
| `leader_duty` | the agent runs where leadership sits and moves only with it | no |
| `pinned` | the registry entry [forbids planned moves](entity-libraries.md#placement-is-two-axes-not-one-flag) | no |
| `state_unknown` | this node cannot confirm one running copy: it does not lead, the host has not reported the copy as started by its worker, or a move, restart, stop, failover or unapplied report still concerns the address | yes |
| `busy` | the agent's worker has a [long operation](../agent-system/monopolistic-agent.md#timing-in-a-dedicated-worker) declared | yes |
| `no_destination` | no node other than the host can take the agent now. Only the start of a move looks for one, so asking whether the agent may be moved never names it | yes |

The first three come from the declaration, and any node names them. The answer
also marks an agent whose class writes a DB or RT collection. That mark is no
obstacle.

Only the host knows that a worker is busy. The leader looks at its own worker
before it starts the move. A remote host is asked by the planned stop itself,
and a busy one [refuses it](transport.md#the-outcome-a-sender-is-owed). The
leader then calls the move off: the agent keeps running where it was, and
nothing was started on the target. Any open declaration is enough, even one past
its `until`. A stop the host has accepted is not taken back, and an operation
declared after that only delays it.

An operator's restart, a cancellation, a refused RT claim and the cleanup of a
stray copy never ask. They stop the agent of a busy worker once the operation
returns, and they do so even when a planned stop of the same agent is still out.

An explicit drain starts planned moves. The move picks its target
itself, by the rules of best fit among the nodes other than the host, before it
stops the agent. Once it has started, its caller hears exactly one end. An order
with an unclear outcome starts no second copy, and a start proven to have failed
sends the agent back to its source once. So does a move left without a node
after the stop: nobody accepted it, or none fits. A move held before its order
is out leaves the agent waiting in the registry, where a new leader finds and
places it.

**Evidence for one move.** On a [single-agent restart](daemon-section.md#restarting-one-agent)
the leader checks best fit for a running `POLICY` agent before stopping it.
If no node fits, the agent keeps running. The policy can select the current
host for an in-place restart. A pinned agent skips the check and restarts
on its host. For a move, trace the separate
[Stop and Place requests](transport.md#addressed-placement-and-stop).

1. Match the agent, host and `placementId` (issuing leader, term and sequence).
   Check current authority separately, since a successor can adopt an older
   order. A peer reply belongs to the request on its exact node session.
2. On the old host wait for the stop report on the instance's worker
   connection or the loss of that connection. Local dispatch settles the RT
   writes already received before releasing the stop. The Stop reply and the
   removal of the instance from `hosted_agents` also wait for live peer
   sessions to answer through that point. A refusal or
   session end can settle a wait without the peer accepting a write.
3. For a remote stop the leader needs the matching `stopped` reply
   (`stopId` and `placementId`) or evidence from `hosted_agents` that the
   exact instance is gone. A removal must match the instance last seen
   on the current session and leave its address absent. On rejoin, a fresh
   snapshot can prove absence if the new session covers the earlier Place
   and Stop requests and the host took the snapshot after settling the old
   stops and writes. An unrelated version increase proves nothing about
   this instance. The leader can replay an outstanding Stop on the new
   session with the same two ids in a new request.
4. Before a replacement order is accepted, the restart can try best fit
   again. For Place, `not_delivered`, `expired` and pre-admission `not_leader`
   mean the order was never admitted. The leader restores any prior
   reservation. A handler failure counts against the target. An `unknown`
   outcome leaves the pending order `Placing`. Withhold a second launch
   until fresh hosting evidence resolves that order or session-loss
   recovery permits replacement.
5. A target address and even a preliminary `Started` can precede the worker
   report. Count a start only for the current target and exact order with
   `Started` **and** `workerStarted` true. A caller's wait can expire while
   the restart continues. A late reply cannot replace a newer assignment.

**Leadership and isolation.** When leadership changes with a majority
intact, the former leader stops its `LEADER` agents. The successor can
adopt surviving `POLICY` instances after reconciling fresh hosting facts
with the recovered placement view. An inherited reservation alone cannot
prove a live worker. On quorum loss the minority loses authority and its
masters immediately call `onClusterWorkStop()` to tell the project to halt
business work. The hook does not attest that workers have stopped.

The [timers](transport.md#timer-ladder) have different starting points.
None proves a stop or sets a drain deadline. These are the defaults.

- A cut peer link can be replaced within the same session. Silence across
  all eligible links of the same start ends the session **5 s** after the
  last input.
- A host with placed work arms a **6 s** self-fence on losing its placing
  leader's session or receiving that leader's release. A master also arms
  it on quorum loss. Unless authority is re-established in time, expiry
  initiates stops.
- The majority's leader waits **8 s** from observing the host's departure,
  then rechecks the loss and assignment before failover. A return can cancel
  that wait. Lost work with no suitable survivor becomes `Unplaced`.

Before [graceful shutdown](#graceful-shutdown), check outstanding duties,
continued browser access and whether the remaining online voters can
sustain a majority.

### R4 operations

The following tables describe the R4 design. Each marker identifies the
implementation responsible for that rule.

| Operation | Requester → decision maker and conditions | Completion, refusal and safe retry |
|---|---|---|
| **Block new placements** | `php cli.php cluster:cordon <nodeId>` uses the closed command port. The current leader decides with quorum and requires the target's own mode statement on its current session | Success reports the confirmed block and its revision. If the outcome is unknown and the block is still needed, repeat the same command manually. A confirmed block returns its existing revision |
| **Drain** | The internal `NodeDrainControl::request()` is an explicit request to the current leader with a majority. The leader uses the placement mode control and waits for the source to confirm the drain. Operator command (not in the code yet — HIL-2790). Administrator confirmation (not in the code yet — HIL-2798) | Read the original record with `status()`, passing the source start and block revision together. Repeating a request for an existing drain under the same block returns its recorded progress or outcome when known. A successor reconciles outstanding orders before continuing |
| **Lift the block** | `php cli.php cluster:uncordon <nodeId> [--cancel-drain]` uses the closed command port. The leader checks quorum and the node's own mode statement. It reads a blocked node's drain before ordering it open | An unfinished or unread drain requires explicit consent. Success reports the confirmed open mode, revision, drain and both readiness readings. Repeat manually to check an unknown outcome or an unavailable browser entrance |
| **Admit a node** | `php cli.php cluster:join <nodeId>` on the closed command port of any node reaches the current leader. Acceptance requires quorum and a completed handshake with a working link for a remote target | Compare the node id and accepted start with the target's current run. Correct a refused prerequisite before retrying. Repeat manually after `pending` or `unknown` |
| **Change one vote** | The internal `VoterSetControl` on the current leader with a majority at each step, adding one ready candidate or removing one voter. `php cli.php cluster:vote:grant <nodeId>` on the closed command port of any node asks the leader to add one, and `php cli.php cluster:vote:revoke <nodeId>` asks it to remove one | Competing changes are refused. Before starting another change, verify the confirmed outcome of this same transition and the corresponding voter set and majority threshold with the current leader holding quorum. A refusal leaves the previously accepted voter set in force |

**Drain admission.** A drain for a node whose uncordon is in progress returns
`busy`. After checking authority, quorum and the node's own mode statement,
uncordon returns the existing revision without an order if the node is
already confirmed `open`. This can occur while drain admission waits for
confirmation of its first block. If uncordon reaches the competing-operation
check during drain admission, it returns `busy`.
While the leader has a majority, drain requests received
during the same admission share one result. The leader checks that the
source's confirmed mode and start match its direct route, or its local
process when draining itself. It calls
`NodePlacementModeControl::change()` to apply `blocked` and rechecks authority,
majority, start, mode and revision at admission of the mode order. After an
`Applied` result it also needs a confirmed block at the expected revision on
the same process. With a pre-existing block it reads the source first and
sends `begin` only if no record exists. A confirmed block can stand alone.
The leader needs a source acknowledgement of `begin` or readback of its
record to establish that a drain began. Each call gets one report, possibly
inline, without waiting for all the transfers.

A proven refusal to begin returns `refused` with `not_leader`, `no_quorum`,
`unknown_node`, `mode_unconfirmed`, `busy`, `node_refused` or
`no_browser_entrance`. This includes a mode or begin order proved undelivered
or expired before handling. Loss of the sender's wait after possible delivery
leaves the result uncertain.
The leader reads the same source after an uncertain result if it can confirm
the key. That read can find an existing drain or confirm its absence (`none`,
version 0). Without proof it returns `unknown`. The placement block can stay
in force in either case. A report of `unknown` or `refused` keeps the requested
`nodeId`, the current `start` if known, and `mode` and `revision` if confirmed.
An unconfirmed mode gives null `mode` and `revision` and false `confirmed`.
An unknown start gives null `start`. The drain version, counts, lists,
`browserEntrance` and `browsers` are null for both outcomes. Only `refused`
carries a top-level reason.

The last [browser entrance](transport.md#four-delivery-classes) is not drained
away. The leader refuses with `no_browser_entrance` when the source names its
own entrance `starting` or `open` and no other master replaces it. A
replacement is an online master that itself names its entrance `open`, whose
drain this leader is neither admitting nor running, and with which the leader
has a working link on the start its registry holds. The leader itself needs no
link. The link is required of every other master, blocked or not: a node whose
link is cut stays online until its session ends, and its later word about a
block or a closed entrance does not arrive meanwhile. A blocked master whose
record is queued for a check is no replacement either: after an uncertain
`begin` its drain may have begun. Nor is any blocked master until a new leader
has finished its walk over the known nodes: the previous leader may have begun
a drain there. Such a refusal can be temporary, so the request can be repeated.
The rule does not apply to a source with a null entrance state, such as a worker
node, or to one whose entrance is already `leaving` or `closed`.

The leader checks the rule before the block of a node that is not blocked yet
and again at the admission of that order, so a refusal there sends the source
nothing. It checks once more before `begin` and at its admission. An entrance
lost after the block refuses the `begin` and leaves the block in force: the
same report carries the reason with `mode`, `revision` and `confirmed`. For a
node already blocked the leader reads the record first. A repeated request for
a drain that has begun is answered from that record, and the rule is not checked.

A report with any other status carries the leader's view of the source's
entrance: `browserEntrance` is the state the source names, null for a node
without an entrance and while its word is missing. `browsers` counts the
browser connections the source still holds, as it announced them to the other
nodes, and is null whenever `browserEntrance` is null.

`status()` only reads. Use it with both coordinates to recover an earlier
result. If that key no longer matches, the reply is `unknown` and can still
show the current mode. A new `request()` expresses intent for the current
process and can begin a drain if there is no record under its confirmed block.

**Placement block.** A node's placement mode is `open` or `blocked`, with a
revision that orders its changes, 0 until the first one. The node owns the
mode and keeps both in `placement-mode.state.json` beside `DAEMON_LOG_FILE`,
published through a temp file and never removed, not even once the block is
lifted. A clustered daemon reads the file once at startup, before the peer port
opens: no file means `open` at revision 0, a file it cannot understand refuses
the startup, and a node that comes up `blocked` logs a warning. A block thus
stays through restarts and leadership changes until it is explicitly lifted.
The block alone leaves leadership, running agents, existing browser connections
and the node's vote intact. A blocked node is excluded both when the leader
chooses a host and when the node itself accepts new work, including named
targets, queued requests, ordinary retries and failover. An order that reaches
the node after the block is refused there, while a start it admitted earlier
carries on. A node whose mode is unknown gets no new work either. Both still take
the [return](transport.md#addressed-placement-and-stop) of an agent they stopped
for a planned move. Once unblocked, a node that passes the placement checks can
take new and waiting work without pulling running agents back, even at 9/1.

A master's registry reads a node as `open`, `blocked` or `unknown`
(`ClusterRegistry::placementReading()`). Only the node's own word counts: it
travels in that node's [membership picture](transport.md#four-delivery-classes),
and no neighbor retells it. The node is `unknown` while the master holds no
statement of its mode on the current session — before the first one, after a missed
membership version or an announced leave, and once the session ends — or while
the stated revision is below one this master has already seen from that node.
The last mode and revision stay known; only the confirmation goes. A cut link
inside a live session takes nothing away. A master needs no session for its own
node, which is always confirmed.

Only a leader that sees a quorum changes a mode, in either direction, through
`NodePlacementModeControl::change()`; the one order it gives without a command
brings back a mode the node has lost, as described below. The command orders the
node with the revision after
the highest one it has seen from it, and the node's answer is the confirmation.
The node takes an order of its current leader with a revision above its own: it
writes the file, changes the mode, announces it to its peers and answers with
its state. A failed write refuses the order and keeps the mode. An order no
later than the node's revision changes nothing and is answered with the present
state, so a repeated or late order has no effect. The command is refused as
`not_leader`, `no_quorum`, `unknown_node`, `mode_unconfirmed` (no statement of
the node on the current session), `busy` (an order to that node, of a command
or of a restoring, has not ended) or `node_refused`. For a node that already confirms the requested mode
it succeeds with no order and no new revision. An order that ends `unknown`,
`not_delivered` or `expired` leaves the result unknown and the leader does not
repeat it: the caller reads the mode back and repeats the command. The leader
changes its own node by the same steps with no frame.

A new leader needs nothing handed over: it takes each mode from that node's own
statement on its session with it, and a node refuses an order of a former
leader. A restarted node comes back in the mode its file says. A node that has
lost the file states `open` at revision 0. A master that has seen a later
revision reads it as `unknown` until the node states one at least that high.

A leader that sees a quorum and remembers that later revision orders it back by
itself (`NodePlacementModeControl::restoreLostModes()`, on the master's ordinary
turn): when such a statement reaches it, and when it wins a term with such a
node in its registry. It orders the remembered mode and revision once per
session of the node; a link dialed again inside the session is no new session.
The one attempt is spent when an order was handed to the session, whatever the
answer; a leader without a quorum, or with another order on its way to the
node, waits and spends nothing. A master is ordered only after a heartbeat that
followed the moment the leader noticed it, because a master takes orders from
the leader it has heard a heartbeat of. An order that does not bring the node
into the mode logs a warning and leaves the node `unknown`, and the leader does
not repeat it on that session.

The leader never opens by restoring a node that states `blocked` (owner decision
of 2026-12-24): with `open` remembered and `blocked` stated it sends no order,
logs a warning once per session, and the node stays `unknown` until a command
decides. To a node that states `open` a remembered `open` goes in two orders,
the first at the revision after the stated one: the statement may be behind the
node, and a node that an earlier leader has blocked meanwhile is already at that
revision or past it, so it answers with its block untouched. Only a node that
took the first order gets the remembered revision. When the remembered revision
is the one right after the stated one, the first order already carries it and is
the only one. A remembered `blocked` is ordered as it is, and that errs to the
safe side: a leader that remembers a later `blocked` orders it back also to a
node that a leader which did not remember that revision has opened since, and
the next command opens it. A command to a node that states less than the leader
remembers is allowed and orders the revision after the remembered one.

A master that remembers no later revision, such as a leader restarted since the
block, reads a node that lost its file as `open` and restores nothing: masters
do not exchange the revisions they remember.

Lifting the block on a drained master retires the drain record and calls the
browser entrance's restore step. `browsers=open` in the reply is the node's
announcement that its port is listening again. The configured load balancer
can then select this master for new browser connections through the shared
entrance. Checking which master actually serves a new connection through the
shared entrance belongs to the live scenarios HIL-2802 and HIL-2803.

**Draining a master.** A drain that would take the last open entrance is
refused with `no_browser_entrance`, as described above. A drain that begins
closes the browser port of the source at once
(`BrowserEntrance::withdraw()`, implemented by `DaemonManager`): the listening
socket leaves the event loop and is closed, and the connected browsers stay.
New connections are refused there, and the balancer passes them on to another
master. The closing does not wait for the agents to move and does not depend
on how the pass ends.

The master asks each of its browsers that has finished its handshake to
reconnect through the shared entrance, with one
[`connection_move`](../frontend/wire-protocol.md#moving-a-tab-to-another-master)
carrying `waitMs` 10000. The next socket is an ordinary reconnect under the
same session, and [page access](page-access-control.md) is checked afresh on
subscription. A handshake that completes after the request is not asked.

Fifteen seconds after the request the master closes whoever is still
connected, 64 sockets in a loop portion: a tab asleep, a client that does not
know the frame, an unfinished handshake. The 15 seconds stay above what a move
alone takes: a random delay of up to one second by default, then `waitMs`. A
session rotation that arrives during the move brings its own wait of up to 10
seconds, so such a tab can still be connected then, and the master closes it
like the others. An unfinished handshake is closed at once. Any other socket
stops being read and closes once what it was sent is written; one that takes
nothing more ends at the silence timeout of its socket
(`WEBSOCKET_CLOSE_TIMEOUT_MS`). A closed tab reconnects the ordinary way.

The source names its entrance `leaving` inside the withdrawal while any socket
is connected, and `closed` when none is. `closed` follows the last socket of
the browser server, an unfinished handshake included, and is named in the main
loop beside the connection changes. A drain is decided by these sockets: it
does not read the gap threshold of
[Browser Visits](analytics.md#browser-visits), and a reconnection under an
unchanged account is not marked as one continuous visit.

Retiring the drain record gives the entrance back
(`BrowserEntrance::restore()`). The deadline and the closings still owed are
dropped at once: the master tells no more browsers to close, and one already
told still closes. A tab already asked to move reconnects all the same: no
frame recalls the request. A master past its readiness gate opens the port and
then names the entrance `open`. A port that cannot be taken is logged and tried
again every 5 seconds, until it opens, a new drain or shutdown. Until then the
entrance is not named `open`: it keeps the state it had, except that `leaving`
still becomes `closed` with the last socket. The busy port does not stop the
process. A master that has not passed the gate yet names `starting` again and
opens the port at the gate.

A drain that begins before the gate keeps the port closed when the gate is
passed, as [WebSocket readiness gate](#websocket-readiness-gate) describes.
Neither method of the port throws: a failed step is logged. The node stops when
the native event loop refuses to arm the leave deadline or the next attempt at
the port, and on an entropy refusal met while naming the state. Shutdown
releases the deadline and the retry and closes the same one port, then says its
own goodbye to the browsers. A drain reaching a node already on its way out asks
nobody and arms no deadline.

The HTTP server of a drained master keeps answering data export downloads,
[agent HTTP routes](agent-http-routes.md) and [Site MCP](site-mcp.md) calls.

**Draining work.** The source process owns one versioned record for its
node id, process start and block revision, including the final result.
Opening the node, replacing the revision or restarting the process retires
that record. Reconnecting the same process preserves it. The leader owns
execution of the pass and keeps a copy it can check against the source.
Different sources can advance independently. `test:cluster:inspect` shows
the record as `drain` on the source and the leader's progress as `drainPasses`
on the leader ([keys](#r4-operator-and-administrator-actions)).

The source includes local admissions and the hosting facts it retains
through a stop. The leader reads that record in pages and adds reservations
and hosted addresses in portions. These inventory walks have an insertion
cutoff and read live records at their positions. An addressed update still
reports a later admission or a retained fact while a walk is open. Removing
an address from the inventory does not settle its outstanding work.
When a walk is dropped, the peer cleanup owner releases its chain of removed
positions in portions.
A start admitted before the block can
still finish. The drain is `in_progress` during collection. Count each
`POLICY` address (type and index) once, including pinned agents. The begin
acknowledgement confirms the block, process start, version and status.
Counts and entry lists are null in the first acknowledgement and in an
empty `in_progress` read. The counts for a reported inventory balance as
`total = moved + count(remaining) + count(withdrawn)`. The `remaining` list
contains `pending`, `moving` and `remaining` entries. Reasons for `remaining`
are `pinned`, `busy`, `state_unknown`, `no_destination`, `returned`, `waiting`,
`interrupted` and `refused`. Each entry identifies the address, state,
known placement order and confirmed holder when available.
A confirmed cancellation appears in `withdrawn` with state `withdrawn`, reason
`canceled` and a null holder. The report lists the declared `NODE` agent types
in `nodeDuties` and the declared leader-hosted types in `leaderDuties` only
when the source is the current leader.
A declaration of writes to collections leaves an agent eligible for a move.

The leader records one `moving` address per source with its exact placement
order. It waits for the source to confirm that write. The
[move](#what-the-cluster-can-prove-today) then ranks destinations. It rechecks
authority, majority, the source key, the record version and the worker before
issuing the planned stop. The built-in policy keeps each read contribution
with its host's advertisement, mode and reservation facts. A changed
contribution rebuilds that host's input and starts the ordered fold at the
first affected position. A change to the set of online candidates can require
a new sort. Reservations of excluded nodes have no weight in this decision.
The leader still checks their hosting evidence when it may owe an old copy
of the same address.

A remote stop carries the planned mark, the exact placement
order and the start, block revision and record version confirmed by that
write. The source matches them to its current moving entry and live worker
before admitting the stop. A later return of another agent can advance the
record version while the same worker is still moving. If the source refuses
the stop as `drain_mismatch` and there is no earlier uncertain admission, the
leader releases the target reservation, rereads the same live source and
block, confirms moving again and chooses a destination for a new stop.
For a local source using the built-in policy, the executor boundary checks
that the source version and cleanup evidence still permit the Stop.
The replacement order follows settlement of the old work and its writes.
The accepted move owns the first assignment, fallback and narrow return.
The built-in policy checks possible former holders and earlier cleanup Stops
in the guarded drain portion. A ready address that owes this cleanup keeps
its publication ticket while the ordinary hosted queue advances. If the
drain loses the address, the ordinary queue takes its current evidence.
A sleeping assignment keeps its addressed dependencies and lets go of the
holder change journal. On wake it checks the blocking holder again. A change
to the whole holder picture while it slept calls for a fresh portioned walk.
The wake can use an applicable fit for the same phase. The leader checks
that the evidence still applies before starting
a local Place or numbering a remote Place. Changed evidence leaves unfinished
checks queued in the same portion. A return still names the stopped order
and may go back to the blocked source after any failed copy is settled.
When the leader learns of an opening or a newer record version it stops
issuing from the old basis. Transport retries keep the same exact stop and
drain coordinates. After an uncertain admission and a fresh session of
the same source process, the leader checks the existing target's live fit
at replay. The first Stop needs the fresh decision from the full selection.
Changed target facts send the replay through a portioned check of that
target. A target that cannot take the work leaves the debt outstanding.
Under the issuing authority, an accepted stop still
settles with its writes and goes through ordinary placement, including the
return or the handoff to ordinary retry. An exact repeat can receive that
result after the source has opened. An unknown stop outcome keeps the
address and the source's queue waiting for proof.
The leader counts `moved` once the destination worker confirms
the exact replacement order on another node and the source records the
result. The source must confirm the update before the leader advances to the
next address. A busy worker, a pinned agent or a confirmed handoff to
ordinary placement retry can release the next address. Ordinary placement
then owns the waiting order. While cleanup of a failed destination remains
uncertain, the address stays `moving` and holds its source. A late removal of
that exact order or a worker confirmation from ordinary placement can settle
it in the same pass.

Losing leadership or quorum retires the leader's pass, including its
outstanding callbacks. The source keeps its record even when it was the
leader. On election or quorum return the leader checks blocked nodes in
portions, including itself. A direct connection or a placement statement
prompts a check of that node. The leader needs a confirmed block and a
working route to the same process. After an uncertain update it reads
the record again. A new process needs a new explicit request.

Recovery reads one version through the last page before acting. For an
outstanding `moving` entry the source remembers the planned stop of the
exact order once its final writes have settled. The leader checks live
hosting evidence for the original order and the worker's confirmation of
its replacement. A missing registry entry, an elapsed deadline, a stale
reply or a different start alone gives no proof of a move. A confirmed
cancellation or handoff to ordinary retry can also release the next address
once recorded at the source. A placement in `Refused` settles as
`remaining/refused` when the exact predecessor's stop is complete and no
copy or unfinished operation remains. If the original worker still runs and
placement has no unresolved operation there, the source must confirm that
exact order again before a new stop. An interrupted move is reconciled with current
placement facts, respecting cancellations and placements in `Refused`.

`returned` records a worker-confirmed return to the source. One additional
move in a later pass, after the other addresses, requires live evidence that
both destination orders went unaccepted and that the worker confirmed its
return. Both orders may have gone to the same node. Exclude every tried
destination from the extra move's selection and fallback. Without another
eligible node the worker stays on the source. A failed start after admission
does not supply a decline. A recovered `returned` entry carries no history of
declined targets, so there is no extra attempt based on that entry alone.
A return from the extra move does not schedule another round. Repeating
the request, releasing the move's own reservation, a timer or an election
alone does not reopen it. The next independent offer can use any eligible
node after a confirmed extra return. The currency of the offer and the
capacity it describes are separate facts. The leader checks the node's
current advertisement, confirmed open mode and reservations before acting
on the offer or using a positive preliminary fit. A version change before Stop admission
leaves the extra move and its exclusions due when the same leader reads the
same moving entry for the exact order under the same source start and block.
The leader must get a fresh moving confirmation before issuing the Stop.

An explicitly begun drain can resume under the same confirmed block when
a join, return, opening or released reservation offers a suitable destination
or fresh hosting facts resolve an obstacle. A write to a `partial` record puts
it back in `in_progress`. A confirmed return read from the source waits for
an offer newer than the obstacle. When writing a worker-confirmed return,
the leader can queue an independent offer that arrives before the exact
write receipt. It waits for that receipt before considering another move.
An available host's reannouncement with the same parsed capability flags and
resource amounts does not make a new offer.
The leader reads an offered node by id, walks the reservations once and
shares that capacity check across the waiting addresses. The retry precheck
keeps a cursor bounded by the known membership at its start and reads each
node's current advertisement when it reaches that id. Skipped nodes spend
their membership step too. New offers can prompt another check for a waiting
address. Each visited reservation record, held cost, node and fit check
takes a step. For best-fit placement, one eligible candidate answers the
precheck, with its open mode read again at the fit decision. After the
`moving` confirmation, the built-in policy uses the same ranking as ordinary
placement and pays for preparing the order as well as evaluating each
candidate. A change to membership or live reservations makes the walk
recheck its inputs. Before the stop and before the replacement is offered,
the leader can check the chosen node's advertisement, mode and reservations
by address. A stale named destination gets a portioned fit check after
the predecessor and its writes have settled.
After a proven declined assignment, the restart owns the second selection.
Its walk prepares the ordinary refusal details if no node fits and can
carry the source candidate into the narrow return. Opening the source
ends new moves and an accepted stop still belongs to that restart under
the same issuing authority. Project policies receive the entire online
candidate map in a single call under the existing policy contract.
The guarded placement pass advances the drain after ordinary placement
work. Local collection, source passes, Stop replay rechecks and accepted
restart selections share up to 32 steps and retain unfinished work for later turns. A drain
waiting only on pinned agents sleeps. `busy` and `no_destination` use a
separate drain timer at five-second intervals or longer. The holder checks
busy work again, even when the reported `busyUntilMs` has passed. Manual
`tick` and the native loop process that same wait. Rebinding preserves the
deadline and unfinished scans and invalidates the old callback. Loss of authority cancels the
leader's waits, which can be rebuilt from the source record.

The birth of the record closes the browser entrance of the source, and a
repeated `begin` leaves the entrance alone. Opening the node or replacing the
revision retires a begun record and opens the entrance again. The pass does not
end while the source names its entrance `leaving`: the leader holds the finish
back until that state changes, and the source refuses a finish that reaches it
while its own entrance is `leaving`. A finish refused so is sent again once the
source names its entrance `closed`.

A running drain can outlive the last open entrance: another master closes its
own or leaves. On such a change the leader writes one error line when no online
master names its entrance `open` and some node still names one `leaving` or
`closed`. The line names those nodes and not the cause: a lifted drain can leave
an entrance `closed` while its port is busy. A leader writes one line per loss:
its next one follows only after an entrance was open again or none was left
`leaving` or `closed`. Another leader elected during the loss writes its own, at
the next change of an entrance that does not end the loss. The leader changes no
entrance in answer.

The source confirms the end of collection and settlement on the version
being finished. Pending or moving entries keep the pass `in_progress`.
A settled pass with a reason for every remaining address reports `partial`,
even with zero moves. Only a proven empty remainder with no orders in flight gives
`complete`, including zero moves out of zero. Even a complete drain
leaves the block, server and vote in place and cannot authorize shutdown.

**Admission and votes.** A prepared node comes in by its own startup and peer
handshake, with no restart of its peers. Run [`php cli.php cluster:join <nodeId>`](command-server.md#join-at-the-command-port)
on any node, including the target. The receiving master chooses the leader
and term once. It executes locally if it leads, otherwise it forwards once
even if its own registry has no entry for the target. A working cluster keeps
its voter set, majority threshold and running placements. New work follows
the usual placement rules.

The leader calls `NodeAdmissionControl::admit()` once. With quorum it
reads its own local record for itself. For another node it requires its own
working link and the current start it learned at the handshake. Admission
leaves connections, placement blocks and voting rights unchanged.

- An acceptance names the node's id, readable name, role and accepted start. It
  is `admitted` for a new node, `rejoined` for another run of a node this leader
  has seen before, and `already_admitted` for a run it has accepted before or for
  the first run of a node its startup configuration knows.
- Whether the node can take placed work is told beside the acceptance and is no
  condition of it. The answer says nothing of a master's
  [browser readiness](#websocket-readiness-gate).
- `pending` means that the handshake is still going on. It is the final answer
  to that call, and the caller asks again.
- A refusal is `not_leader`, `no_quorum`, `handshake_refused`, `node_offline` or
  `unknown_node`. The leader knows the reason only of a handshake it refused
  itself. When the new node refused, the leader answers `unknown_node` or
  `node_offline`, and the reason is in the log of the new node.
- The accepted runs are remembered by the leader's process. After a leadership
  change the same run can be named accepted for the first time. A repeat is still
  safe when the caller compares the id together with the start.
- A missing confirmation or direct evidence of a different current start
  at the entry node gives `unknown`. Without a direct link to the target,
  the entry can still report what the leader confirmed at decision time.

First assembly requires direct observations from every master on the initial
voter list. It accepts empty stores and can resume with matching untouched
initial records. A restart restores and durably rewrites the local record,
including a record still awaiting acceptance. A returning master with a new
file can save a positive record from a peer, with no vote while its pair is
absent from that record. See
[Empty Disk And First Assembly](voter-set-change.md#empty-disk-and-first-assembly).
A leader refuses to remove its own vote. Another master has to win the lead
first, for example as the successor a leaving leader names, and removes that
vote once a majority has confirmed its own record. Restarting the daemon of the
leader gives the lead to another master only while the other voters have a
majority of the voter set without it. When they do not, a restart stops the work
of the cluster. If a voter is gone, bring it back or remove its vote first. If no
more than two voters are left, first give a vote to another master.
Removing a vote neither drains work nor removes the node.
The transition protocol, including correlation, the effective point and
intermediate thresholds, is in [Changing The Voter Set](voter-set-change.md).

### R4 examples and safe retries

| Observation | Next step and evidence |
|---|---|
| An explicitly begun drain finds no work | The source confirms collection is complete and no orders are in flight. The result is `complete` with zero moves out of zero |
| 17 of 20 `POLICY` agents moved | The `partial` report lists all three remaining addresses, for example `A` with `pinned`, `B` with `busy` and `C` with `no_destination` |
| A suitable slot opens for `C` while the block still holds | The same drain resumes under the same start and revision with just the original request. The first confirmed update changes `partial` to `in_progress`. The count reaches 18 after the target worker confirms `C` and the source records the move. The next `partial` still lists `A` and `B` |
| A slot opens with only a block | The drain status is `none`. At 9/1 the nine running agents and the one on the other node keep their placements. Ordinary retries can use eligible hosts |
| The stop is called off because the worker is busy | Leave the address on its holder with `busy`. Check with that holder again when new evidence or the drain timer prompts a retry |
| Source instance stopped, target reports failure | Verify the failure covers the exact order and rules out a live copy before ordering just that agent back to its source, leaving it in ordinary retry with a reason if the return is impossible. A blocked source takes it back too: only its placement mode is waived, and only for the copy that node itself stopped by a planned stop |
| Start reply lost | Launch no second copy anywhere, including the source, while awaiting a matching worker confirmation, proof of failure or ordinary recovery after session loss |
| Leader changes with a majority | Read the same drain's progress from the successor and reconcile confirmed moves and any outstanding order before continuing, ignoring superseded replies |
| Majority lost between moves | Issue no further move. When the majority returns, even in the same term, read the source record and reconcile the actual hosts before continuing |
| Direct connection returns to the same process | Read the same keyed record over the working route and reconcile outstanding work before resuming |
| Source opens or restarts | A read with the old start and revision returns `unknown`. A restart preserves the on-disk mode, and a drain for the new process requires a fresh explicit request |
| Uncordon reports `drain_active` or `drain_unconfirmed` | Check the mode, revision and drain status when present. `drain_unconfirmed` can report just the reason and the consent hint. Repeat with `--cancel-drain` to consent to retiring the unfinished or unread drain record |
| Uncordon has an unknown outcome or the browser entrance is unavailable | Repeat manually with the same node id. An already open node returns its existing revision and the current readiness readings |
| Admission retried, first answer arrives late | Compare the accepted id and start with the node's current ones and ignore an answer about an earlier run (`NodeAdmissionOutcome::matchesAccepted()`). A retry or a return keeps the node's one registry entry and does not lift its block |
| Vote change retried, first answer arrives late | While the outcome of this transition is unknown, start no other change and send the same command again with the same identifier: the leader reports on the change, carries it out, or refuses it when the voter set number has moved on, as in [R8](voter-set-change.md#r8-recognizing-a-repeated-command). The leader applies the retried change at most once and discards a late reply from an earlier transition even if the voter or threshold matches. `cluster:vote:grant` and `cluster:vote:revoke` print that identifier with the number the change starts from, and their `--change=<number>-<identifier>` sends the same command again. Repeating the grant by name alone is safe too, because the voter set holds at most one pair for a name. Repeating the removal by name alone removes the vote the master has now, even one given again since. The repeat with `--change` leaves such a vote alone |

### R4 operator and administrator actions

On a test stand, [`test:cluster:inspect`](../../../framework/backend/Core/CLI/Commands/ClusterTestInspectCommand.php)
reports the queried node's local view of membership, leadership and quorum,
lifecycle phase and placement. The test-only gate refuses on production-like
or unset `APP_ENV`. Each node row carries `browserEntrance`, the reported state
of its browser entrance. Only `open` takes new browser connections through
the shared entrance. Null stands for a node without an entrance or without a
current report on the queried node.

- Inspect the placement mode, the course of an order, drain progress and
  remaining work with reasons:
  - `nodes[].start` and `nodes[].placementMode` (`mode`, `revision`, `confirmed`)
    tell what this node knows of each node.
  - `hostedAgents` lists the placed agents the queried node itself holds, with
    `placementId`, `workerStarted` and `stopping`. While the leader keeps that
    order, its row in `placements` has the same `placementId`.
  - `moves` lists the leader's unfinished moves with `stage`: `stopping`,
    `choosing`, `starting` or `returning`.
  - `drain` is the queried node's own drain record. Ask the source for it: the
    leader does not fetch it, and a node cut off from the others still answers.
    `none` means that this process has begun no drain under its current mode
    revision: a restart or a new revision starts without a record. `unknown` means
    that the node has not confirmed its own start and mode yet. `browserEntrance`
    and `browsers` are the source's own entrance state and the browser connections
    it has announced; both are null on a node without an entrance and while the
    status is `unknown`. `leaving` with 0 browsers is possible: an unfinished
    handshake keeps the entrance `leaving` and is not counted.
  - `drainPasses` is the leader's current work on drains: `term`, `scanning` and
    `passes`, the passes it holds now. A row gives the source's `nodeId`, `start` and
    `revision`, the record `version` the leader knows (0 until this pass has read
    it; a reread starts from 0), the `stage` (`reading`, `recovering`, `choosing`,
    `moving`, `recording`, `checking` or `waiting`), the `agentId` it is busy with,
    and `held`, the addresses with an unproven outcome. A pass whose finish waits
    for the browsers of the source is `waiting`, and the source's row in `nodes`
    says `leaving`. An address that changes meanwhile is taken up once that state
    changes. For each `no_destination` address, `noDestination` reports current
    placement refusals for online candidates after excluding the source and nodes
    already tried for that address in this pass. If no candidate remains, the
    reason is `no_online_nodes`. An empty `refusals` list means at least one
    remaining candidate passes the placement checks at inspection time. The reason
    for an earlier placement decision requires evidence from that attempt.
    `refusals` is null when the refusals could not be computed.
    A `partial` drain normally keeps its row. A `complete` one loses it, and an
    unfinished one can lose it too,
    for example when the leader loses the source or its confirmed block, or fails to
    read, check or update the record. A missing row therefore never proves completion,
    even when `scanning` is false: only the source's own `drain` does.
    While `scanning` is true some nodes are still to be checked: after an election
    the new leader checks them in portions.

  When `hostedAgents`, `moves`, `drain` or `drainPasses` itself is null, or `mode` and
  `revision` in `placementMode` are, the queried node does not know. Empty lists in
  `hostedAgents` and `moves` mean known absence, and `placementMode.revision` of 0
  means the mode has never changed. `moves` is null on a node that does not lead,
  and `drainPasses` also on a leader without quorum. An empty `drainPasses.passes`
  list means the leader currently holds no passes, including while it is still
  scanning. Deeper inside, null can be an exact answer: `agentId` of a pass that
  is busy with no address, `reason` of a move that is not returning, `agentIndex`
  of a singleton agent, `browserEntrance` and `browsers` in the `drain` of a node
  without an entrance.
- Inspect the accepted voter set and its required majority threshold.
  In cluster mode the voting fields are `voterSet`, `quorumSize`, `hasVote`
  and `votingState`. A master reports its last local record and its threshold,
  including a saved initial record before the barrier. With no record, both
  values are null. `hasVote` is the master's effective eligibility.
  `votingState` is `empty` without a record, `initial` at saved current
  term 0, and `active` at a positive current term. A local `conflict` takes
  precedence. Without a local coordinator the state is null. A slave reports
  the usable record and threshold of its current direct leader in the highest
  observed term, or null when that source is lost. Its `hasVote` and
  `hasQuorum` are false.

The command reads the daemon through its local command socket and returns
`{"enabled":false}` outside a cluster.

**Operator commands**

- `php cli.php cluster:cordon <nodeId>` blocks new placements through the
  [closed command port](command-server.md#cordon-at-the-command-port), including
  in production. Access comes from the port, and the current leader decides
  with quorum. Use the exact node id, including its case. A confirmed block
  prints `Node s1: placement blocked (revision 7)` on stdout and exits 0.
  A refusal, unknown outcome or applied block with an unconfirmed mode is
  reported on stderr with exit code 1. The CLI waits up to 15 seconds.
  Disconnecting leaves accepted work running. If the outcome is unknown and
  the block is still needed, repeat the command manually with the same id.
  The current leader checks the mode again and returns an already confirmed
  block at its existing revision.
- `php cli.php cluster:uncordon <nodeId> [--cancel-drain]` lifts the block on
  the same [closed command port](command-server.md#uncordon-at-the-command-port).
  An unfinished or unread drain requires `--cancel-drain`. Read the mode and
  the browser entrance independently. A confirmed open mode with `browsers=open`
  or `browsers=none` exits 0. If the entrance is still `starting`, `leaving`
  or `closed`, the open mode stands and the CLI exits 1. Repeat the command
  manually to read the current state.
- Drain a node (not in the code yet — HIL-2790).
- [`php cli.php cluster:join <nodeId>`](../cli/commands.md#system-commands)
  asks the leader to admit a prepared node. Only acceptance with `work=ready`
  exits 0. Other readiness values leave the acceptance in force and report
  the accepted start and readiness on stderr with exit 1.
  After `pending` or `unknown`, repeat with the same node id and check the
  accepted start against the current run. A repeat reads work readiness again.
  After a refusal, correct the reported prerequisite first. Check the target
  node's log when the leader has no handshake reason.
- [`php cli.php cluster:vote:grant <nodeId>`](../cli/commands.md#system-commands)
  asks the leader to give one master a vote. The node has to run as a master,
  to have saved the current voter set, and to be linked to every voter and to
  every live master the leader is linked to. While any voter is offline, no
  vote can be given to a new master. A granted vote and a vote the master has
  already exit 0 with the voter set and its majority on stdout. A refusal and
  an unknown outcome are reported on stderr with exit 1. After a refusal,
  correct the reported reason first. After an unknown outcome, run the line the
  command has printed: its `--change` reports on the same change or finishes it.
- [`php cli.php cluster:vote:revoke <nodeId>`](../cli/commands.md#system-commands)
  asks the leader to remove the vote of one master, which can be down. The node
  stays in the cluster without a vote: its work and its files stay where they
  are, and moving the work off is the separate drain listed above. A removed vote
  exits 0 with the voter set and its majority on stdout. So does a name the voter
  set does not hold, a misspelled one included: the line then says
  `has no vote, nothing was removed`, so compare the name with the voters in it.
  A refusal and an unknown outcome are reported on stderr with exit 1. After an
  unknown outcome, run the printed line with `--change`, as for the grant. Without
  a majority of the voters there is no leader, and no vote can be removed.
  "Admission and votes" above says what to do about the vote of the leader.

**Administration.** Show status and progress in Vue (not in the code yet — HIL-2797).
Offer only the same drain operation and require the administrator's
confirmation before requesting it (not in the code yet — HIL-2798).
Provide the same behaviour in React (not in the code yet — HIL-2799).
Provide it in Angular (not in the code yet — HIL-2800).

## Quorum-loss reaction and graceful-leave (HIL-341)

HIL-339 *detects* quorum loss and flips the flags (`hasQuorum()` → false, `amLeader()`
→ false); this slice *reacts* to those transitions. The trigger for stopping work is
**quorum loss, not every leader change** — a leader change with a live majority lets the
survivors keep working under the new leader.

- **`onClusterWorkStop()` (broad, cause-agnostic).** Fired on **every** node of a
  minority partition on quorum loss (default of `onQuorumLost()`), and locally on a
  planned graceful-leave (from `initiateShutdown()`, cluster mode only). It is the
  project's directive to halt — and, if it wishes, persist — its in-flight business
  work. Distinct from `onLostLeadership`: a follower loses no leadership yet must still
  stop. The framework only delivers it; persisting and resurrecting the work is project
  code. It may fire more than once (quorum lost, then shutdown), so it must be
  **idempotent**.
- **`onLostLeadership()` (narrow, ex-leader only).** The framework default stops this
  node's cluster-singleton agents (`WorkerServer::onLostSingletonHost()`, the mirror of
  `onBecameSingletonHost()`) and clears `singletonsStarted`, so a truth source never
  outlives its term and a later promotion re-runs the start.
- **Placed work in a minority (HIL-1217).** Before the project hook runs, `onQuorumLost()`
  arms the self-fence of a master hosting placed work (`ClusterPlacement::noteQuorumLost()`),
  whatever leader it answered to — a minority has no leader to take the work over. The
  former placer is forgotten. Recognizing a leader in authority to take over the work,
  or winning a term locally, can call off the fence. Otherwise the work stops after
  `CLUSTER_SLAVE_WORK_GRACE_MS` (`Self-fence armed: quorum lost, …` then `Self-fence:
  quorum lost, stopping N placed agent(s)`). The majority's leader waits out the grace
  for affected addresses. A fence that fires publishes the local removals in
  `hosted_agents` after the stops, the RT writes and the answers of the live node
  sessions to them, so a leader that adopted work from a
  returning node can reconcile it again.
  Before this, a leader cut off with placed work kept it running, and the majority ran a
  second copy — the one double-run the slave self-fence below did not cover, because a
  leader answers to nobody. Scenario 24 on the online-testing stand proves both halves on
  the logs. A slave knows nothing of a quorum; it is told by its leader (*Released by its
  leader* below).
- **Released by its leader (HIL-1287).** After placement has handled a loss of leadership,
  the master publishes its term and `leads=false` to every recipient session. A node
  that answered to it forgets it and, hosting placed work, arms the self-fence
  (`Self-fence armed: placing leader '<L>' stopped leading, …` then `Self-fence: placing
  leader '<L>' stopped leading, stopping N placed agent(s)`); a leader that takes the
  placements over, or the node winning a term, calls it off, and that leader's return does
  not. A release from a node it does not answer to changes nothing. A first snapshot on a fresh session with `leads=false`
  applies the same fence. The end of the leader's session arms the isolation fence. Scenario 36
  on the binance-btc-tracker stand cuts the leader off together with a slave carrying fleet
  members (the harness levers `cut`/`mend`) and proves on the logs that the slave stops them
  before the majority starts any.
- **Resume.** No new hook — the project resurrects through the existing
  `onQuorumGained()` / `onBecameSingletonHost()` (leader) and the slave work-grant.
- **Graceful-leave.** A planned stop publishes a membership `leaving` change. Peers
  mark its owner offline immediately. A departing leader names an online voter as
  `successor`: the most recently heard one among those that confirmed its record, or
  among all of them when none has. That master campaigns on receipt, without a poll
  (`ClusterCoordinator::triggerDesignatedElection()`), and a voter that still hears
  the departing leader does not refuse it for that. The ordinary election remains
  the fallback. Other departing nodes name no successor. A snapshot can carry an earlier
  departure without triggering an election or taking its owner offline. Within the
  existing shutdown deadline the sender waits for the change's RT turn, its numbered
  position to reach each live writer, and pending socket output to drain.
- **Slave grace.** On a leader change a slave keeps working (if it was) until a bounded
  grace deadline (`CLUSTER_SLAVE_WORK_GRACE_MS`) while it awaits current authority,
  including when its old leader releases it (HIL-1287). A slave learns the leader
  from membership even when it hosts nothing. Recognizing the leader in its
  current term makes the slave answer to that leader for hosted work and calls
  off a fence armed against the old placer. The slave supplies its local hosting
  facts over `hosted_agents`.

## Node health and failover (HIL-183)

What a leader may conclude about a silent node, and the timers whose order keeps an
old copy of an agent stopped before a new one starts, are specified in
[transport.md](transport.md#a-node-and-its-leader) and its
[timer ladder](transport.md#timer-ladder).

Detection and failover for a node that goes down — including a hung-but-connected node the
ordinary socket close never catches — built on the registry (HIL-177), peer transport
(HIL-178), placement primitive (HIL-179), and quorum-loss reaction (HIL-341). Re-placement
picks the best-fit surviving node through the node-selection policy (HIL-182), which ranks by
load after placement over the consumable capacity (HIL-448) and breaks ties toward the node
already running the fewest agents. Every placed agent costs at least its slot (HIL-447), so
agents with no project cost are spread by their share of the nodes' slots and a fleet of
equal agents does not pile onto one node.

- **Health detection — per-link keepalive.** Each `PeerLink` runs a keepalive in its
  `onTick`: any inbound frame refreshes "last heard"; after
  `CLUSTER_LINK_KEEPALIVE_INTERVAL_MS` of silence it sends a `peer_ping` (answered by a
  `peer_pong`), and after `CLUSTER_LINK_TIMEOUT_MS` of silence it closes the link. That
  close ends the node's session when no other link of the node's start number was heard
  within the timeout either, and the departure comes from that end
  (`onSessionEnded → markOffline → onNodeLeft → noteNodeOffline`) — no new registry scan.
  Otherwise the close is a cut. It is symmetric (slave, master↔master, master↔slave), a
  busy link never pings, and the same timeout bounds a stalled half-open handshake.
- **Clock check (leader).** The clustered master registers `hilos_cluster_clock_check`
  for 04:00 in the project time zone. When due, the leader starts measurements in the
  master itself; it does not send a `DAEMON/CRON` signal to its node agent. Becoming
  leader starts checks for every linked node, while a node joining or returning online
  starts one for that node. Each check is five sequential `peer_clock_probe` /
  `peer_clock_reply` exchanges, with the next probe sent only after the prior reply;
  the leader keeps the offset from the shortest round trip. The series has no separate
  timer. If its link closes, the unfinished series is discarded and the previous
  reading remains; keepalive and `CLUSTER_LINK_TIMEOUT_MS` still own link liveness.
- **Failover re-placement (leader).** `onNodeLeft` arms a failover for each placed agent the
  lost node hosted; after `CLUSTER_FAILOVER_GRACE_MS` (flap tolerance) the leader re-runs the
  `ClusterPlacement::placeAgentOnNode()` primitive onto another online node that passes the
  [placement gate](#why-placed-work-does-not-run-hil-447). A node back before its grace
  cancels its own failover: only the leader's own handshake can put a node back online,
  the registry reports that return every time, and `noteNodeOnline()` calls the failover
  off and logs `Failover of <n> agent(s) on '<node>' called off` (HIL-1059).
  The deadline carries the node whose loss armed it, and
  firing it re-places only an agent the registry still puts there: inside one grace period the
  fleet's own supervisor may restart the agent on a neighbour, and a deadline outliving that
  move would start a second copy on the node it names — which that re-check against the
  registry is what stops (HIL-719). The HIL-696 guard does not: since HIL-913 a claim whose
  agent id matches the holder reads as the agent having MOVED, the older incarnation is
  evicted from the leader's map. Only a fresh hosted copy on a live session supplies
  routing facts for its author. Placement reconciles an extra hosted instance against
  the current registry and sends an exact `peer_stop_agent` when the work belongs to
  another host (HIL-976). That reconciliation is for placed agents only. An agent
  declared `AgentScope::NODE` is never placed, so it never moves. The leader keeps
  the entry of every node holding it, and a second whole owner of what it owns is
  still refused for good.
  A placement the leader sends over the mesh calls the agent's failover off at once, and logs
  `Failover of '<agent>' armed by the loss of '<node>' called off: placed afresh on '<node>'`
  (HIL-447). The re-check against the registry cannot see the case this covers: a recreated
  node stops its agents on the way out, their records go with the stops, so its return calls
  nothing off, and an agent asked for again lands back on it. A deadline left standing would
  fire at that fresh record, find no other node with room, mark the running agent unplaced,
  and the leader would count that node's slots short of what it holds.
- **Placement request outcomes (leader).** A `peer_place_agent` request returns the first
  `started` or `failed` status for its exact order. A `not_delivered`, `expired`, or pre-admission
  `not_leader` outcome means that order was not admitted: the leader restores its previous
  reservation and notifies the address without freeing capacity the order never took. A handler
  failure is recorded against that host. `unknown` leaves the exact order `Placing`, because the
  host may have carried it out. A result is applied only while the registry still names that
  order and no worker-started proof or newer fact superseded it; a late start from an old host is
  stopped instead of replacing the current fact. Causal hosted facts can settle
  ambiguity for the covered order. Session loss follows the ordinary failover
  grace above. After the initial request outcome, worker startup, self-stop
  and worker failure reach the leader through `hosted_agents`. A failure
  carries the original reason for the exact placement.
- **Exact stop obligations.** An ordinary `peer_stop_agent` is a numbered request with a
  deadline. If it expires, the leader sends a new request with the same `stopId`.
  `not_delivered` and `unknown` keep the obligation for rejoin or failover.
  A repeated `stopId` on the host waits on the existing `localStops`, and each
  live reply belongs to the session that asked. The host returns `stopped`, and
  withdraws the instance from `hosted_agents`, after its worker and RT writes finish
  and the live node sessions answered them. On a fresh session the leader resends only
  the current debt, with the same `stopId` and `placementId` in a new request.
  The outcome or a causal hosted observation settles that debt once. See
  [Addressed Placement And Stop](transport.md#addressed-placement-and-stop).
- **Self-fence (no double-run).** A node that does not lead — a slave, or a master carrying
  placed work — arms the fence when its session ends with the leader it answers to
  or that leader releases it (*Released by its leader* above). On expiry of
  `CLUSTER_SLAVE_WORK_GRACE_MS` it stops those agents and reconnects via the
  existing peer dial. A master that loses its quorum fences the same way whatever
  leader it answered to (*Placed work in a minority* above). The self-fence grace
  is held **at or below** the failover grace, so the old copy of a truth source
  is stopped before the leader starts a new one.
  A rejoining master's handshake leaves the slave's isolation deadline running.
  A fresh claim on that master's exact session that it still leads in the term
  holding the work cancels the fence if it arrives before the deadline. A release
  keeps the original deadline and cause. A new leader can take over when the
  slave recognizes its current authority through membership, or the master
  recognizes it through consensus on an authenticated heartbeat. An accepted
  placement order is also scoped to that recognized leader and term. Until
  takeover, release, session loss or fencing, a higher term observed from
  another master leaves the accepted start and its outstanding outcome with
  the master that holds the work.
  On rejoin, the hosted snapshot includes the entire current local picture,
  including empty entries, with the old local stop barrier. The leader checks
  named instances against current authority and placement IDs, stopping any
  superseded instance. A covered absence allows it to retire the old placement
  and run best-fit again once the address is clear. A newer Place may still
  be in flight, so absence must cover its issuance boundary to judge that
  order, and completion requires the corresponding worker proof.
  A node that leads answers to nobody and never fences. Winning with a fence
  armed calls it off (`Self-fence called off: this node leads now`). Local stops
  and failures continue to update the node's topic across authority changes.
- **Degrade gracefully.** When re-placement finds no capable+online node, the agent is
  marked `PlacementState::Unplaced`, logged, and the project `onPlacementDegraded()` hook
  fires. A node joining (`onNodeJoined`) or becoming confirmed `open` only wakes `Unplaced`;
  the leader's tick makes the bounded attempt, and the same queue also retries periodically
  and after a live reservation is released. Failed starts keep their five-second minimum
  through those events. The record says why — the reason and every online node's refusal,
  or the gate's when the node picked refused (HIL-447, *Why placed work does not run* above).
- **Wiring.** `PlacementState::Unplaced` and the `peer_ping` / `peer_pong` frames raise the
  peer protocol version to `4`. The framework `onNodeLeft` / `onNodeJoined` defaults now
  drive failover, so a project override must call the parent. `PeerServer::onTick()` calls
  the coordinator's and placement's `dispatchReady()` phases; their native callbacks only cue
  work on the same base. `ClusterPlacement::tick(float $now)` remains the explicit-time entry
  for unbound callers.

## Graceful shutdown

- Guarded TERM/INT processing requests `shouldExit = true`; HUP takes the
  existing restart path. The next iteration records an epoch observation in
  `shutdownStartTime` and one paired monotonic deadline, then calls
  `initiateShutdown()` once. Preparation failures do not replay it: independent
  steps and every server get their own attempt.
- `initiateShutdown()` detaches readiness, the leave deadline and port retry of
  a withdrawn browser entrance, and cron, fires `onClusterWorkStop()`
  in cluster mode, closes the browser entrance, then calls `prepareShutdown()`
  on all servers (the `PeerServer` broadcasts the `NodeLeaving` frame).
- The master closes the browser entrance before preparing the servers: it removes the
  listening socket from the event loop and closes it. Existing browsers remain
  connected but are no longer read.
- `WorkerServer::stop()` sends SIGTERM to every worker but the ones hosting an agent whose
  daemon stops after the other workers (`stopsAfterOtherWorkers()`, the analytics journal
  agent, HIL-1154); those go in a second wave once the others are gone and their last frames
  were dispatched — `agent_stop` over the connection first, SIGTERM once the worker reports
  the agent stopped ([worker-lifecycle.md](worker-lifecycle.md), "Graceful shutdown")
- Once the worker server is ready — no process and no linked worker connection — the
  master asks each browser to close after what it was sent has been written. A browser
  action pressed during this window is not read; the frontend fails its pending action
  when the connection drops, with no refusal frame
  (`framework/frontend/core/src/connection/actionLifecycle.ts`).
- With a healthy base, the loop continues until all servers report
  `isReadyToShutdown()` or `shutdownTimeout` (20s) expires. One cancelable native
  timer wakes that original monotonic ceiling. I/O and wall-clock jumps do not
  move it. The peer server becomes ready when its links have written everything;
  the timeout line names servers that were not ready. Early readiness, no-server
  and self-exit outcomes are checked before another blocking poll.
- `run()` returns a `DaemonDeparture` saying why the node left, and `DaemonApplication`
  turns it into the process code: `0` for an ordinary stop, `ExitCode::ERROR` when there
  was a failure on the node's way out — a failed loop iteration (HIL-569), the entropy
  stop (HIL-568), a failed voter file publication, a refused native timer of
  the browser entrance, or one of the three PHP handler hooks. SIGTERM, SIGINT
  and SIGHUP write nothing and leave the ordinary default in place. The expiry
  of `shutdownTimeout` leaves the departure reason as it was.

A voter file publication failure closes voting, quorum and leader authority at
the point of failure, including queued sends that still require that authority.
The manager records failed departure and requests ordinary cleanup before logging
the ERROR to process output. Shutdown and its exit code survive a diagnostic
write failure. A new process runs the startup checks again. The synchronous save
is the named voter-file exception in
[Heavy Work In The Master](../antipatterns/heavy-work-in-master.md#exceptions).
Built-in database backup and restore, including the journal archive in a Full
copy, leave the node's local voter file in place across a service restart. See
[Backup And Restore](change-log.md#backup-and-restore) for the built-in scope.

### Failed owners and a failed base

A throwing ready callback retires its own `ReadyWork`, including a self-queued
continuation, before the failure reaches the manager guard. Manager duty
phases detach their exact failed owner; peer consensus and placement similarly
retire their failing duty while leaving healthy links available. Other owners
can still drain on a healthy base. Retaining another ticket does not license
replaying the failed generation.

`EventLoopPollException extends EventLoopException` distinguishes a native
poll returning false or throwing from an owner callback failure. A failed
native base, or failure to arm the finite shutdown wait, is terminal: the
contained-failure hook runs before the exit request, preparation still runs
once, and the node leaves as `Failed` without another poll or fallback wait.
There is no promise of responsive drain through a broken base.

### Terminal native retirement

`run()` uses one idempotent terminal path after graceful completion, the
ceiling or terminal failure, including startup failure after loop allocation.
`shouldExit` alone does not retire live owners. Retirement cancels the exact
control watches, timers, ready portions and source bindings before descriptor
disposal. Worker and peer owners detach before their listeners close; the
master unregisters each listener before closing it.

`public function closeListener(): void` on `AbstractServer` releases only the
entrance and resets its running state. `PeerServer` also cancels pending raw
dial watches before closing their sockets. This API does not replace
`WorkerServer::stop()`, which still starts graceful worker stop waves, and it
does not dispose clients. It is not added to `ServerInterface`.

Nonbrowser clients leave through `dropClient()` before the remaining browsers,
also at the ceiling. Detach must succeed before the file descriptor may close;
a refusal never authorizes force-closing underneath a live watch. A throwing
close still removes the client and does not replay `onClose()`. Independent
owners get safe cleanup attempts before the first disposal failure escapes.
After **all** client closes, final close-created effects and delivery debt are
discarded, then `EventLoop::cleanup()` releases remaining handles. Cleanup
neither closes sockets nor force-frees the base and leaves the loop reusable;
TLS aliases retain the [native lifetime contract](event-loop.md#native-tls-buffers-and-lifetime).

## Key properties

| Property | Default | Meaning |
|---|---|---|
| `$servers` | [] | Registered servers (HTTP, Worker, WS, Frontend) |
| `$shutdownTimeout` | 20.0s | Max wait for graceful shutdown |
| `$cronRules` | [] | Named cron rules added via `addCronRule()` |

## Cron

Register rules in the daemon manager constructor:
`$this->addCronRule('name', '*/5 * * * *')`.

A name belongs to the project or to the framework. The reserved prefix is the
constant `CronRule::FRAMEWORK_NAME_PREFIX` (`hilos_`). A project name must not
start with it, and a framework name must. `CronRule` takes an origin, and the
default is `CronRuleOrigin::PROJECT`. The origin is checked and then dropped:
it is not stored on the rule. The constructor throws `CronRuleNameException`
when the name and the origin disagree. That is the runtime refusal. Registration
refuses the same way: `DaemonManager::addCronRule()` builds the rule as a
project rule, so the call above cannot register a reserved name or take a name
the framework already holds.

`CronRuleOrigin::FRAMEWORK` is written only under `framework/backend`. A demo
backend and a script omit the origin or pass `CronRuleOrigin::PROJECT`. The
backup catalog is the project boundary. `BackupScheduleEntry::fromArray()` does
not read an origin out of a raw row; the entry it builds leaves the origin
omitted, which is project. The framework's own default schedule entry is built
with `FRAMEWORK`. The two bridges that turn schedule entries into rules,
`DaemonManager::registerBackupCronRules()` and
`BackupAgent::buildAgentCronRules()`, pass `$entry->origin` through. A catalog
row has already been parsed as project, and the default entry already carries
framework.

Checked automatically: `CRON-NAMESPACE`, see
[automated-checks.md](../code-style/automated-checks.md). The guard reads
declarations in the source, not a running call. It tokenizes `new CronRule`
and, outside the framework backend, `new BackupScheduleEntry`, resolving
imports, aliases, fully qualified names and named arguments. It does not follow
a call into another function, does not read the caller's class by Reflection,
and does not decide the origin from the name's prefix. A string, a comment, and
a different class that shares the short name are not declarations. `self`,
`static` and `parent` are not resolved to a class, and a grouped `use` is not
followed. A root other than `framework/backend`, `demo/*/backend` and `scripts`
is handed an empty report.

When a rule is due, `DaemonManager::onCron()` queues a `DAEMON/CRON` signal.
Handle the cron name in the target agent's `onSignalCron()` (or on a page cron
handler declared in topology). Override `onCron()` only for daemon-local work
that must not go through the signal router.

Cron fires only after `WORKERS_READY` and at most once per minute.

An expression is executed in the project time zone
(`HILOS_PROJECT_TIME_ZONE`), not in the process zone, which stays UTC:
`CronRule::shouldRun()` matches the current minute against the five fields as
the project's clock reads it, and `CronRule::nextRunAfter()` finds the next run
on the same calendar. The zone is read per calculation and the process never
switches to it. See [time-zones.md](time-zones.md#cron-retention-and-logs) for
the DST behaviour.

Cron runs on the leader (or standalone) node only, and last-run state is not
persisted — a new leader schedules "from now". Because `shouldRun()` fires at most
once for a matching minute, no catch-up burst is possible on a leadership change.
**Cron jobs must therefore be idempotent:** a job may be skipped or repeated across a
leadership handover, and that must be acceptable.
