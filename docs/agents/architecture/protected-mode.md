# Protected Mode (Node Freeze)

Read this before starting a destructive operation, wiring a CLI command that
triggers one, or touching any code that reads the protected-mode runtime row.

Protected mode is the freeze a node enters while a destructive operation runs
against it: ordinary page access is locked out and ordinary agents stop, while
the recorded initiator, the mail pool and public Status publisher remain alive.
The full freeze blocks browser connections; the verification window can admit
the initiating browser, its verifier circle and holders of issued codes. Its
machinery is `framework/backend/ProtectedMode/`:
`StandaloneProtectedMode` handles a single node, and `ClusterProtectedMode`
leads a round across linked peers. Here “follower” describes the peer relation,
not the node's master or slave role.
The same mode also supports an agent's direct request for the verification window:
visitors are held outside while the agents keep running (*Manual Maintenance*).

## Core Rule

The mode is unconditional and its only entry is an agent. Do not add a switch —
not a `HilosFeature` case, not an env variable, not a facade or static method,
not a second entry "for tests".

An administrator closes visitors out through the Maintenance page's
`maintenance_enable` action or the CLI (`maintenance:enable`); both trigger
the index agent, which asks through this same entry. The page of each SDK
offers a confirmation dialog from its open-state banner (HIL-1362, HIL-1365).
There is no second entry:
the core authorizes the recorded agent by type and index; the agent authorizes
the person.

## Unconditional, With One Physical Boundary

Every project that has an RT context carries the freeze row:
`RtContext::mountFeatureRuntime()` mounts `hilosProtectedModeRuntime` first, ahead
of any declared feature, because a node on which a destructive operation can be
started must be able to freeze. That is a data-integrity guarantee, not a
surface a project chooses. `ProtectedModeRuntimeMountTest` pins it.

The single boundary is physical: a project whose `createRuntime()` returns null
has no context to mount into and cannot enter the mode. Such a project must
declare an `RtContext` before it introduces a destructive operation. No separate
prohibition is needed — the facade already refuses a runtime-carrying feature
without a context (`Hilos::refuseRuntimeFeaturesWithoutContext()`), and
`HilosFeature::BACKUP` brings `RestoreRuntime`, so a restore without RT is cut
off at startup rather than mid-restore.

The verifier circle belongs to the mode, not to `HilosFeature::BACKUP`, and its
table is the second unconditional thing after the freeze row: the verification
window admits people by it, so every installation that can freeze carries it. A
project that builds an RT context is refused by its own topology unit test
without the `hilos_verifier_circle` migration — the second invariant of
`Hilos::validateDeferredFeatureRequirements()` that belongs to no feature
([../app-topology.md](../app-topology.md)).

## The Agent Owns The Entry; CLI Is Only The Trigger

Entering goes one way and one way only:

```
Agent::requestProtectedModeEnable(operation, acceptKey, sessionHash, entryMode = 'freeze')
  → PROTECTED_MODE_ENABLE signal → WorkerManager → WorkerProtectedModeEnableDTO
  → WorkerClient → Hilos::$cluster->protectedMode()->requestEnable()
```

The nested enable payload carries `entryMode`: `freeze` keeps the two-phase
restore path, and `verification_window` enters `verifying` directly on a single
node or on the cluster leader and its linked peers of both roles. Old payloads
without the key mean `freeze`.
The worker envelope carries the request ID and deadline. The daemon answers on
the originating connection. The runtime row records `entryMode` while occupied
and clears it on lift. An old version-one state file without it means `freeze`
while occupied. See *Manual Maintenance* for the cluster round.

A CLI command never enters the mode itself. It sends its request down the
command channel to the agent that owns the operation — `backup:restore-request`
reaching `BackupAgent` is the worked example — and that agent asks for the
freeze; a manual-maintenance command (`maintenance:enable`) reaching the index
agent is another. `ProtectedModeSwitch` is out of reach from a CLI process
anyway — not because `Hilos::$cluster` is missing (`Hilos::initEnv()` builds it
everywhere) but because nothing registers a switch into it outside the daemon,
so `ClusterContext::protectedMode()` is null there. No extra guard is written
for it.

## Exactly One Entry, Including For Tests

There is no second entry and none is to be added. The initiator identity
recorded on entry authorizes the later release and is let through the agent-start
gate alongside the preserved mail and Status types, so a synthetic initiator
would test a path production does not have.

An initiator owns the open command (`protected-mode:open` or
`test:protected-mode:open`) as one cluster-wide instance. Startup refuses that
command's agent with `NODE` scope or `INDEXED` set, on a cluster and on a single
node alike. The leader matches later requests and initiator contributions to
the recorded agent type and index. Replicas or multiple indexed instances would
hand that right to more than one actor.

What this obliges a test driver to do (HIL-344): give the driver its own
initiator agent and ask for the mode through it, rather than poking the daemon
past the agent. The precedent is the backup test commands, which ride
`AGENT_COMMANDS` of the live `BackupAgent`.

### The Test Tool That Obligation Produced

The existing index-agent test driver has five test-only commands, and the split
between them is the whole design:

| Command | Answered by | Why there |
|---|---|---|
| `test:protected-mode:enter <operation> [--accept-key=<k>] [--session-token=<t>]` | the initiator agent | it calls `requestProtectedModeEnable()`; the optional cookie names the browser asking for the freeze (HIL-1305) |
| `test:protected-mode:leave` | the initiator agent | the driven operation is over: it calls `requestProtectedModeVerify()` and lands in the verification window, where a real one lands too |
| `test:protected-mode:open` | the initiator agent | the explicit lift, authorized by initiator identity exactly as in production |
| `test:protected-mode:pass` | the initiator agent | mints one code into the driven window and prints it, so a test has something to type into the verifier's field (HIL-616) |
| `test:protected-mode:close` | the initiator agent | the window's other exit, back into the full freeze: without it nothing ever drove the way out an operator takes when the verifiers found something wrong (HIL-704) |

The same test driver is also carried by the singleton `BackupAgent` under its
backup-owned command names. The existing index-agent commands remain available;
these names let a cluster test use the real backup initiator identity without
starting a restore:

| Command | Payload | Effect |
|---|---|---|
| `test:backup:freeze-enter` | `{operation, acceptKey?, sessionToken?}` | Enters through `BackupAgent` and answers from its ready hook; an active backup or restore refuses entry. |
| `test:backup:freeze-leave` | `{}` | Moves the driven freeze to the verification window. |
| `test:backup:freeze-open` | `{}` | Opens the system through the recorded initiator. |

The names are `CliCommands::BACKUP_TEST_FREEZE_ENTER`,
`CliCommands::BACKUP_TEST_FREEZE_LEAVE` and
`CliCommands::BACKUP_TEST_FREEZE_OPEN`.
These commands use the shared agent-only protected-mode driver. The enter path
does not start a restore, child process or SQL operation. Production-like or
empty `APP_ENV` is refused by both the CLI test-only gate and the command-socket
gate; the commands are declared on `BackupAgent`, whose open-command ownership
remains subject to the singleton topology check.

`ProtectedModeTestDriverTrait` carries the agent half of the drive trio — enter,
leave and open; the mint and the close are answered by `ProtectedModeOperatorTrait`
under their second names (see the operator section below). A trait, because putting
the commands on `AbstractAgent` would hand a test-drive of the freeze to every agent
of every project. The carrier is one, `AbstractHilosIndexAgent`, so chat, tasks and
polls get it by inheritance. The framework's cluster probe fleet
(`FleetProbeAgent`) does not carry it: in a full demo the index agent declares the
same commands, and a command declared by two agents refuses the start. On a
multi-node stand the clustered entry path is driven by the index agent of
binance-btc-tracker: scenario 23 enters the freeze, opens the verification
window and lifts it, and reads every node's row at each step. Scenario 25 uses
the BackupAgent on a slave and proves that ready waits for the selected nodes'
ordinary agents to stop; the close answers only after those agents stop again
(HIL-1128). The live carrier checks actual worker stop and resume on both slaves.
A follower's fail-closed refusal is not exercised on a live stand.

Two properties are worth keeping when this code is touched:

- Enter answers from `onProtectedModeReady()`, leave when this node's row reads
  verifying, and close when it reads active again. Open requires the numbered
  outcome accepting that release and the fresh local move to inactive. The
  operator can use the reply as a verdict and act on the next line.
- The drive checks the row and its initiator before sending a release. The
  recipient checks the owner and release conditions again and answers the
  numbered request if the freeze changed. A repeat enable can return ready
  for the same closed freeze observed by the legacy hook's caller. The agent's
  wait window is the innermost of three, so the informative refusal fires first.
- **Three windows, but two chains.** The nesting is agent inside caller inside
  channel, and the middle link is a different program depending on who is driving:
  a PHP CLI process for an operator, the Playwright e2e client for the test path —
  which reaches the command port over TCP, because the runner has no PHP. The two
  share their innermost and their outermost link and differ only in the middle, so
  it is one number with two executors. All three are declared together in
  `Hilos\Constants\CommandChannelWindows`, where the innermost is COMPUTED from
  the middle less a margin for the refusal to travel — the order cannot be got
  wrong by editing one file. The e2e client keeps hand-carried copies of the middle
  number; that class's docblock lists them, and a change has to be carried to each.
  Nothing here scales with the load of the run, unlike Playwright's own ceilings;
  the reasoning, and the route not taken, are in that class's docblock.

There is deliberately **no production-environment refusal on the agent side**,
and since HIL-566 there is no need for one: the socket itself refuses a
test-only command before it parks anything, so every test-only name is gated on
the path e2e actually takes — directly over TCP, since the Playwright runner has no
PHP. What the socket still does not do is authenticate its caller, which is why
`admin:grant` and the other commands not named `test:*` remain reachable to anyone who can
open `COMMAND_PORT`; that is an existing property of the channel, recorded here
so it is not mistaken for something this gate closed.

The `protected-mode:inspect` snapshot never carries `initiatorAcceptKey` or a
pass hash — only the count of outstanding passes. Both are the way through the
lockdown, and the port that would publish them authenticates nobody.

### The Operator Commands Are A Separate Family, On Purpose (HIL-481)

`protected-mode:pass`, `protected-mode:open` and `protected-mode:close` are the
production half: not test-only, because they are the only way back out of a
freeze now that a finished restore no longer lifts one by itself. The agent half
is `ProtectedModeOperatorTrait`, mixed into `BackupAgent` — a restore is the
destructive operation this framework has, so that agent is the initiator the row
records.

`protected-mode:inspect` is the production state question beside them, but it is
answered synchronously by the master rather than routed to an agent. A drive command
whose reply was lost asks it once with its own short deadline. For production
open and manual enable or disable, the snapshot reports the current local phase
without confirming the unanswered command. It keeps answering mid-freeze,
when ordinary agents are stopped apart from the recorded initiator and the
preserved mail and Status types. Its phase is only this node's view: on a
cluster it must not be read as proof that every node has quiesced.

They deliberately do **not** share names with the `test:` family. A command
routes to exactly one agent type per project (`TopologyValidator` refuses a
second owner), a project may hold two initiators — the real one and the test
driver's carrier — and a freeze may only be driven by the agent the row names. A
shared name would hand one initiator's freeze to the other, and the identity
check would then refuse it. Hence the two ladders, same shape, different owners.

A third command family serves manual maintenance in production on the index
agent: `maintenance:enable`, `maintenance:disable` and `maintenance:pass`, with
distinct names for the same one-command-owner reason. A project with backup
carries both production families; see *Manual Maintenance*.

The mint and the close each answer to **two** names — `protected-mode:pass` and
`test:protected-mode:pass`, `protected-mode:close` and `test:protected-mode:close`
— and that is not a hole in the rule above but the rule applied: which of the two
ever reaches a given carrier is decided by that carrier's `AGENT_COMMANDS`, so
each name still has exactly one owner per project. What is shared is the handler,
deliberately: one minting path, one refreeze path, one identity check, one wait
for the row to move. A second implementation of "what a pass is" or of "what
closing back does" is the thing worth avoiding, not a second name.

The open has no second name of that kind and does not need one: the test path's
`test:protected-mode:open` is its own command on `ProtectedModeTestDriverTrait`,
because the drive ladder needs a lift that works from every phase — which is also
why teardown uses it and never the close, which is refused outside the window.

The pass is minted from the secure half of `RandomHelper` and never falls back to
the pseudorandom one: a guessable pass is indistinguishable from a real one to
everything downstream. Only its SHA-256 travels to the daemon and only the hash
is stored, so the clear value exists in the operator's terminal and nowhere else
— it cannot be read back out of a log, a snapshot or a later reply.

### Two Bits Reach The Browser, And They Answer Different Questions (HIL-616)

`acceptsPass` says the verification window is **open**. `passIssued` says at
least one code is **standing**, so the field has something it could take. The
window opens before anything is minted, and between the two moments a code field
would be a box that accepts nothing — so on an administrative surface the stub
carries a sentence saying to wait, and swaps it for the field the instant the
first code lands. The push that does the swapping is the same `PROTECTED_MODE`
frame every phase change sends, fired once at zero-to-one and addressed only to
the connections the freeze still locks out (HIL-1082); later mints announce
nothing, because the bit already says what they would say.

The second bit exists rather than a narrowed first one because `acceptsPass`
carries two more jobs on the client: it decides when the mode is called over
(`createHilosConnection`) and when a presented key is dropped (`HilosConnection`).
Narrowed to "a code exists", it would reload an admitted verifier out of the
window the moment nobody held a code, and throw away his key on the way.

**A count never leaves the master.** The wire carries a boolean: how many people
the operator invited is his business and tells a visitor nothing he needs. The
count stays where it already was, in the production snapshot
(`protected-mode:inspect`), which also never carries a hash.

## The Freeze Is Also The Window For Repairing What The Operation Broke

Leaving the mode is not a formality: `enterInactive()` sends every client a
`reload` frame, and the browser that reloads asks its questions against the new
world immediately. Anything that has to be true for those questions must be true
*before* the disable request, not after it.

The worked example is the session carry-over (HIL-479). A restore replaces the
database, so every session created after the archive was taken is gone from it —
including the one belonging to the operator watching the restore. During its
60-second launch wait, `BackupAgent` starts the import only when its typed
enable outcome confirms readiness and the local active freeze matches the
attempt and generation. It photographs live authenticated sessions before
starting the import, while the old database is still mounted, and re-creates
them once the restore is over. `SessionCarrier` matches sessions by
`hilos_identity` pairs because the same user ID in another archive may belong
to another person.

An unknown enable outcome or an elapsed launch wait ends the unstarted
restore. The terminal row reports that the import did not start, and the
addressed browser receives it once the RT cleanup applies. If a new run
supersedes the cleanup, its row and address belong to the new run. The CLI
reports the original failure and, when the result was uncertain, directs the
operator to check the current maintenance state.

The first fresh local fact of the matching freeze permits one conditional
release for the attempt. The expected attempt ID is required in both
topologies. The cluster also requires the observed freeze generation. A
stale copy, a different round or an inactive row leaves the observation
pending. The release outcome is reported separately from the restore's result.

**The order is a contract, and since HIL-436 it is enforced by a barrier.** The
run does not end where its SQL ends: `finishRestore()` announces the swap, enters
`RestorePhase::REHYDRATING`, and stops. Every process told to re-read answers —
the daemon and each worker over the worker link, and in a cluster each node over
the mesh, aggregating its own processes into one answer. A worker confirms only
after it re-reads its collections and verifies the replacement's installed
trigger catalog against the source files. It discards the old trigger snapshot
as soon as the round reaches it and publishes a new one before acknowledging.
The master discards its snapshot in memory and leaves catalog verification to
the workers.

Backup draws a fresh [`rehydrateId`](transport.md#the-master-worker-channel)
for each announcement, including after a failed import. It accepts the first
verdict carrying the id it still awaits. A late success or refusal from a
previous instance leaves the current restore waiting, even when both runs
used the same archive. The freeze attempt and generation still identify
the restore for visit handover.

An unclosed barrier keeps the node in the full freeze. A worker reports the
catalog failure through the same negative acknowledgement as a collection
failure, and the restore result names the process and its reason. A manual
`protected-mode:open` leaves the worker's catalog unconfirmed. When every
participant confirms, `completeRestore()` carries sessions over after a
successful child and asks for `requestProtectedModeVerify()` even if the child
failed elsewhere.

For [visit writer handover](analytics.md#visit-writer-handover), the initiating
Backup instance retains the result of its last accepted attempt through run
cleanup. The next accepted restore replaces it, even for the same archive.
`restored` requires the matching active full freeze, a successful child that
touched the database and a completed reread under that same freeze. A child
that stopped before writing can establish `untouched` after the reread.
An import that never started can establish it when the initiator identifies
the exact freeze. Missing evidence, a failed import that may have written,
an incomplete reread or loss of the initiating instance gives `unknown`.
Neither the verification window nor the archive's status identifies this
outcome. Backup leaves the visit head to the admitted writer. The writer
records the attempt and generation on PRIMARY when it installs the owner
after `restored` or `untouched`. A later start carrying that exact pair
can follow ordinary handover without the initiator. Another attempt on
the same archive needs its own result.

Four properties generalize to whatever destructive operation comes next:

- **Read nothing from the new database before announcing the swap.**
  Backup calls `AbstractAgent::announceDbReHydrate()` and lets the round
  re-hydrate all participants, including the calling agent's worker.
  `requestDbReHydrate()` additionally re-hydrates the calling process
  synchronously for callers that need to read in the same handler.
- **Announce the swap on the failure branch too.** A failed import may have left
  the database half-rewritten, and re-reading one that was never touched is
  harmless — so re-hydration is unconditional, while work that *writes* (the
  session carry-over) stays on the success branch.
- **Wait for the announcement, do not shout it.** `ReHydrateRound` is the barrier:
  it closes when every participant confirms, writes off whoever is silent at its
  deadline (`HILOS_DB_REHYDRATE_TIMEOUT`), and takes a departed worker or a
  replaced peer process off the count. A worker launched before the round may
  register after its socket snapshot was taken. It receives the saved round
  and can accept agent starts after its own positive answer. A negative answer
  leaves its channel available for diagnostics and the next round.
- **One barrier, one number, one clock.** Every round carries a number the
  participants echo back, because the roster is spelled with labels — `daemon`,
  `worker #2`, a node id — that name the same processes in every round, so a
  straggler from the previous one would otherwise close this one. That number is
  also what let the announcing agent drop its own deadline (HIL-694): the round
  always answers — on a verdict, on its deadline, or on being superseded by a
  newer announcement — and every step of the delivery that used to return in
  silence now names the agent it could not reach.
- **The announcing node waits across roles.** `DaemonManager::reHydrateDelivery()`
  includes its local daemon and registered workers, then adds each linked,
  authenticated peer when the announcement starts here. The peer set includes
  masters and slaves. Each peer aggregates its own daemon and workers and
  returns the verdict on the requester's session. A link cut preserves the
  wait. The application answer must belong to the selected session and round.
  A send refusal remains visible if the wait expires. A session ending without
  a confirmed process replacement prevents the barrier from closing successfully.
- **Repair work never holds the freeze.** A snapshot that could not be taken or a
  session that could not be written is logged and the run proceeds. The people
  affected see a login screen; the alternative is a node left frozen over a
  detail of the recovery.

**A writer the roster walk does not stop owes the freeze two things (HIL-910).**
The freeze stops agents; anything that writes the database from outside every
roster — a per-process singleton, a pool half that lives on its own — goes on
writing through the operation unless it answers the freeze itself. It owes
silence while this node's freeze row answers `silencesUnstoppedWriters()` —
`activating` or `active`, because `active` is where the initiator may replace the
database on the leader or a single node, and a follower reaches `active` only on
its leader's word that every node has stopped (HIL-1128), so on a follower
`activating` is a phase in which the database may change — and at the swap it
owes forgetting any memory tied to the replaced database before its process answers
the re-hydrate round. A cached id that the restored database lacks fails on a
foreign key, which is the lucky case; one that the restored database gives to
another value files facts under the wrong name with no error at all. The analytics
collector is the worked example. In every process it is still outside every
roster, so it answers the freeze itself: while the row silences it, it records
nothing and counts the batch it discards and each refused event as `restore`.
An agent that stops meanwhile is remembered and its stop handed over with its moment,
once the row lets go. `forgetReplacedDatabase()` is called first in
`WorkerManager::handleDbReHydrateMessage()` and
`DaemonManager::applyReHydrateContained()` — on the failed re-read too — and the
collector then counts and discards its batch and captures, and forgets the
master's remembered connections and pages. It keeps no database row numbers in
any process. Nothing is opened again at resume: a worker names its sessions by
keys, and their descriptions travel with every batch, so the writer inserts them
into the restored database from the first batch that names them. The two
agents of the journal are in the roster and the freeze stops them like any other:
the node's journal agent, stopped under the freeze, throws the node's journal
away and places one ready file with the number of discarded events and its other
closed loss episodes. The writer starts again with empty caches and loads that
file after the lift ([analytics.md](analytics.md)).
The re-read on a new peer session does not forget: the database there is the
same one.
The durable half of the mail pool is the second example, and the forgetting in its
strongest form: it keeps nothing across the freeze at all.
`AbstractDeliveryChannelAgent` drops every delivery it holds on its first tick
under the silence and refuses new ones until the row lets go; the rows stay
`pending` (HIL-1060). The pool picks them up itself on its first tick the freeze
no longer silences, as every new instance does on start (HIL-1135). A restore
leaves nothing to pick up: the restore engine settles every pending row of the
restored journal as failed, since whether it went out is not known, and a person
decides with retry (`BackupRestorer`, `RestoredDeliveries`).

Status's continuing file publisher keeps the same DB silence and forgetting:
only a detached sanitized public snapshot and the freeze fact remain available
for its files and heartbeat. The Status owner abandons its observation baseline
and partial DB-derived build on entry. No DB read/write, Status setting read,
DB action or durable delivery runs while `silencesUnstoppedWriters()` holds;
after lift it reacquires permitted DB data and a fresh Daemon picture. See
[status-page.md](status-page.md#freeze-and-disconnection).

## Entry Is Fail-Closed In Both Branches

A node that cannot freeze refuses loudly; it never stands inert while reporting
success. The initiator waits for ready before it destroys anything, so a refusal
— which reaches it with its reason since HIL-909 — ends that wait with nothing
destroyed, whereas a silent no-op that still produced ready would run the
operation over live nodes.

- `StandaloneProtectedMode::requestEnable()` refuses before it records the freeze.
- `ClusterProtectedMode::onEnable()` checks the runtime row before recording
  the freeze or publishing an intent. A follower with no mounted row keeps
  its applied fact empty. The leader waits for the selected participant and
  the watchdog reports a stalled barrier.

The ordinary roster stops in portions of up to 64 agents per master pass.
`ProtectedModeSwitch::onRosterStopped()` records a completed stop when the
whole local walk returns. The leader includes its own stop among the effects
it waits for. The lift and the full verification window bring the roster back
in portions. The browser notifications owed after resume follow
`ProtectedModeExecutor::finishVerifying()` or `finishLift()`.

A refreeze inherits both the unfinished replay queue and requested replays still
waiting for the old instance's stop report or the settlement of its last writes.
The request snapshots those waiting replays before preparation or external hooks,
so a report before the first preparation portion cannot lose one. It leaves the
exact old-link wait in place and sends no further stop for it. The next lift
replays the saved placement through the same start path: before the old report
or link departure and write settlement there is no new start; afterwards there
is one. An ordinary deferred start carries no such inheritance. The stop's
existing closing log line adds `, kept K waiting replay(s) for the lift`, even
for zero: K counts distinct waiting replays at that request, while the stop and
pass counts still describe the actual stop walk.

### The Freeze Topic And The Barrier

The leader selects the authenticated working peers when it starts a generation.
A full freeze selects the leader as well. While a full barrier is open, a slave
joining for the first time in that generation joins the published selection.
A direct window keeps its original selection. A selected node stays on the
roster after losing its connection. Its current session must supply the
generation's fact to qualify for closure. A replacement writer preserves
that fact while the logical session survives. A physical stop belongs to
the generation, independent of the term in the node's membership claim.

A full barrier starts on `activating`. Each node reports `barrierReady` after
its ordinary agents have stopped. The recorded initiator, `HILOS_MAIL` and
`HILOS_STATUS` remain available under the ordinary stop policy. The leader
closes the barrier on `active` once the selected effects have completed.
A direct window uses `verifying` even while its barrier is open. It waits for
the leader's own installed direct window and each selected peer's installed
direct window.

For a full restore with analytics, the master records the attempt and
generation for `WorkerServer` when the descriptor takes effect, before
walking the roster. A standalone generation is null. A follower that
installs a new descriptor over a completed stop updates the check then too.
Starting a new stop walk retires any [visit installation result](transport.md#the-master-worker-channel)
held for placement confirmation, even if the lift overtakes the walk.
The restore check survives the loss of that result.
The walk waits for each outstanding visit execution, including a
worker detached before the walk. Its stop report must arrive on the original
link and the master must hand on the preceding streamed writes. Observed
exit of that exact process also ends the wait. Sending a stop, losing IPC
or releasing a worker slot leaves the wait in place. The last completion
wakes the ordinary roster work to notify the switch once.

An initiator on a follower sends enable only while it has a working route to
the leader and a current term. It records the exact leader session and term.
The leader can refuse before publishing a target. One sent enable reserves the
reply on that session until the follower reads its answer or the session ends.
A second initiator on that node gets a local refusal while this reply is
outstanding. A term change can retire the local waiter while the numbered
reply still belongs to the session. Receiving that reply frees the session for
a retry. Only a request live under the current authority can relay the answer.
When the serving leader cancels an enable before assigning its reply a
position, it refuses the request on the original session. Disable, opening
verification, refreeze and a change of initiator host can cancel that promise.
The outcome stays in the session's tail and a successful outcome carries the
closed generation in its nested ready. A request that may have taken effect
can end as `unknown`, including when the outcome is lost with its session.

A clustered legacy full-freeze enable that observes its own closed freeze
carries that generation as `expectedFreezeId` on both request hops. The
leader can only confirm the matching generation in its current closed full
round under the recorded owner. A released, replaced or no longer closed
round returns `freeze_mismatch`. The standing attempt and circle photograph
stay in force on success. If the leader holds the accepted photograph, the
conditional repeat uses the position of the photograph on its own session,
including an accepted empty photograph. The leader addresses the stored
photograph there if the session has no common broadcast obligation or prior
offer for that generation. The requesting master applies the photograph
before relaying ready to the worker. Ordinary catch-up retains its phase
and code admission behavior.

The leader publishes the closed target before sending ready. A remote initiator's
session must have assigned the target's final `peer_freeze_part` position; the full
part and replay contract is [documented with the transport declaration](transport.md#freeze-part-publications). Ready takes its dependent position on that exact
session only after the target's last part. The local initiator relay checks the current
leader, exact session, term and live request. The local slot stays occupied while a
received ready waits for its own applied fact to match the fully accepted closed target
behind the local barrier. If a later decision revokes that phase or generation, the
node releases the local slot. The worker's circle photograph follows the relay,
including an empty photograph. A full refreeze closes a barrier without owing another
ready.

### Applying A Freeze Decision

Both masters and slaves follow the latest fully accepted logical version of the
current authority's intent for their term. A peer copy is fresh only after its complete
snapshot or change passes structural and invariant checks; the part and replay rules
are [defined by the transport contract](transport.md#freeze-part-publications). A fresh
version establishes the target, not its local application. Each node keeps the latest
decision while a local stop, database catch-up or roster resume runs. The local DB
barrier returns to its own attempt. Continuing an attempt checks the exact session,
term, target and instance of work before it can move the phase or publish the version
as applied. The physical roster walk reports against its existing epoch.

A full freeze reaches `active` after a local stop. A late node with a different
generation warns before applying a closed full target. A stop made during
catch-up establishes the current fact. The prior interval remains unverified.
Full verification and release run the required local database catch-up and
resume the ordinary agents. Direct window entry and release have no roster
walk of their own. If a direct target replaces a live stopped full roster,
the node installs the direct phase after database catch-up and finishes
returning that roster before reporting the direct window applied. Tab
notifications still follow the accepted circle photograph.

Each node accumulates window facts for its installed `freezeId` in the freeze
topic's `windowInput`, even while it has no route to a leader. The initiator's
node retains its verify and refreeze requests, code hashes, circle photograph
and latest progress position. A node that admits a browser retains the pair of
code hash and session hash. The leader reads initiator facts from the current
placement of the recorded agent, using its local input or the fresh copy on
the exact authenticated peer session. It reads admission pairs from its own
input and fresh copies on the exact source sessions. An admission waits for
the matching code hash to be proved for the window. A later pass over the
inputs can accept the pair once the code arrives.

The leader publishes the accepted `window` in the target. On a fresh snapshot
or on replay, a master or slave applies the same target under the same local
checks.

An accepted-window reassessment distinguishes freshness from local effect. If the same
authority and round has published a fresh target in the peer copy, but this node has
not applied it or its local barrier is still open, the decision is `wait`. Keep the same
exact tab key, socket generation, session and remaining sends; wake on application or
revocation rather than polling. After the target's local effect and barrier complete,
`release` only when a bounded number of lookups, independent of list size, in the
prepared accepted-window index and local state confirms the initiator, code admission
and current circle rules. Ordinary progress with the same basis does not restart
preparation of that right.

Before the first IPC byte or a `browser_connections` order publication, recheck the right against RT. A
change of round, tab closure or replacement, or loss of the right revokes an unreleased
reassessment. Loss of the exact authority also revokes it unless a local 101 independently
remains valid for that same tab, socket session and installed window. The personal
browser frame is the one original frame and is never reissued. Emit one send for each
still-needed peer or worker IPC leg, at most once. Once the peer order is published,
the topic retains the ordinary reassessment debt until the recipient applies it.

A closed target can carry a photograph with zero named verifiers and no session hashes.
That photograph proves completion. `null` means the target has no photograph.
A cold runtime row supplies no photograph evidence.

Full verification waits for the local database barrier and the return of the
ordinary roster before the opening notification. Direct verification requires
an installed window and the accepted photograph from the closed target before
that notification. Each node announces the opening once for the generation.
Installed circle membership and newly earned session admissions drive the
addressed tab notifications and subscription reassessments. A second proof
for a session already admitted leaves its original notification in place.

A repeat of the same installed phase preserves its local accept key and avoids
another roster walk or window announcement. The descriptor and locally earned
phase still use the existing RT item action and freeze file. Codes in clear, session
tokens in clear and local accept keys stay outside the topic.

Refreeze from a full verification window begins a new full generation and
revokes the previous generation's codes, admissions, photograph and progress
authority. The new barrier waits for the local stops. A direct window refuses
refreeze. A local operator close of the current restore window keeps the
original visit check pending or settled as it was. A new import supplies
its own attempt.

A follower can reuse a completed stop across several released generations
of the same operation and initiator. A follower that opened the earlier
window must stop again. In either case, keeping the visit check on a close
without an attempt requires the very next ordinal from the same issuer.
The publication carrying that close must explicitly release the installed
generation in the term in which this master observed it. A gap can hide
another import.

The observation belongs to the mounted row, generation and attempt.
After a restart the file supplies the check but carries no observation.
When the current leader sends the same open window, the follower confirms
it after the required local reread and records the observation as it
reports the applied phase. This needs no descriptor or file write.
Receiving a close first leaves the link to the earlier import unknown.
When the link is unknown, both file writers record an explicit null
`visitRestore`. The check still holds the visit writer after lift and
restart. Other agents resume normally.

An occupied generation lifts only on explicit release evidence. New cluster
IDs are `f1:<issuer>:<ordinal>`, with one random issuer and increasing
positive ordinals per daemon. A release advances the issuer's released
ordinal or records an exact opaque legacy ID. A later snapshot can release an
older full or direct generation covered by that evidence, including earlier
refreezes by that issuer. A successor that starts another full round from an
inherited window publishes the evidence for the preceding generation in the
same intent as the new target. If a later successor cannot prove the occupied
target, it retains that evidence until it can publish it with a proven target
or an explicit disable. The same recorded initiator can explicitly disable
both the locally held predecessor and its accepted successor when that
decision already carries release evidence for the predecessor. This leaves
the barrier unproven. Each node reports the effect it completes for its own
generation. The evidence stays in the live freeze topic without expiry and
uses the ordinary protocol limits. A node without release evidence
stays closed and logs the generation. When a single intent retires
the old generation and installs a new one, the node stays under protected
mode through the transition. A restored full row still needs local database
catch-up before it can give way to a direct window. After the terminal RT write
takes effect, a lift clears the occupied descriptor on disk and then requests
any full roster resume. A deferred write checks the same authority and target again. The
announcement and `inactive` fact follow the write and any required roster
completion, and the fact carries the ID that was removed.

The leader's accepted-window and node-side work uses the shared [freeze dispatch
budget](transport.md#freeze-dispatch-budget). Discovery of working routes and inherited
participants, preparation of an expanded roster, the leader's own barrier check, peer
and generation visits, local effects and admission indexes, report packing and
diagnostic cleanup all spend that same allowance. Canceling an open roster expansion
revokes its authority immediately. Cleanup releases both the partial result and, after
its last reader is gone, the original roster through cursors. A local node report holds
the same immutable roster for its projection; packing advances through participants
under the shared budget. A replacement proof holds the release evidence accepted at
its original admission boundary. When completion or revocation drops the last
reference, the historical version retires through the same diagnostic work budget.
A surviving copy or publication keeps its retirement registration. Replacing the
coordinator withdraws its registration and hands its accepted retirement work to the
peer freeze topic. An ordinary loop detach keeps the owner and its queue for rebind.
A graceful shutdown closes intake for new freeze effects and replacement proofs.
Revoking leadership during drain wakes the same diagnostic queue, including when it
was empty. An active portion or queued continuation keeps its place. The drain runs
until the accepted retirement finishes or the shutdown deadline expires. A failed event
loop uses terminal disposal.

An authenticated slave joining an open full barrier is recorded by node ID
when its session becomes ready. It remains selected if
the session ends before the roster publication. A direct or closed barrier
keeps its selection. The leader uses a complete pass through its current
decision to accept its outstanding set and decide whether the barrier can
close. An unfinished pass queues its continuation at the tail of the native
ready FIFO. Incoming facts and timers update the continuation's inputs while
its ticket waits in place.

A new target can create an obligation for a selected peer or one whose exact
session was assigned a position for that generation. The leader records that
evidence at assignment, so a later version, release or session end cannot
erase it before the pass. A position only establishes possible application.
An observer absent for the newer target can still owe the release of an older
generation. Several generations on the same peer can await release together.
Each pending generation keeps its first monotonic deadline and its warning
status across a change of phase or session. One timer wakes the pass at the
nearest deadline among requests still due a warning.

A fresh inactive fact settles its own release on acceptance, even when a
later version clears that fact before the pass reaches the peer. When the
leader accepts a fresh occupied fact confirming its current target, it retains
the release evidence and the peer's admission boundary at that moment. Paid
visits use that evidence for the original predecessor obligations. Releasing
the successor or ending its session after acceptance leaves that proof
available. Ending leadership immediately retires its diagnostic book.
Barriers continue to read the latest fresh copy of the exact session.

A warning records the node and generation, using the last authenticated role
known when it is issued. A slave's name comes from its membership record,
including a retained offline record. A slave also uses the existing
`protected-mode.slave-alert` message and raw-mail recipients, advancing one
configured recipient at a time. The reasons are `missed-barrier` and
`sync-overdue`. An alert does not grant release or retry the protected operation.

## A Freeze That Stops Moving Is Reported, Never Lifted (HIL-482)

`ProtectedModeWatchdog` watches the freeze and tells a person about it. **It
never lifts one**, in any phase and under any name. A watchdog cannot tell "the
initiator hung" from "the initiator is in the middle of the import", and opening
a node onto a half-written database is the single failure this whole subsystem
exists to prevent — so a timeout that thawed would reintroduce by the back door
what the operator ladder (HIL-481) removed on purpose. Not even the safe-looking
case is excepted: a leader stuck in `activating` handed out no ready and
destroyed nothing, and it is still only reported. One rule, no phase-by-phase
branching, because the person reading the alert at 3am has to be able to predict
what the system did without them.

It runs **on the master**, ticked from the main loop under the same leader gate
the cron check uses, and there is no choice about that: during a freeze every
agent but the initiator is stopped, so a watchdog agent would either be stopped
with them or be the process it is watching. The master's own constraints hold
unweakened: the watchdog judge reads memory, writes nothing, and makes no
blocking call. The existing master tick bridge separately publishes the
returned presentation snapshot through the runtime row's item action, only when
at least one of its seven fields changes. That sync does not make the watchdog
a writer of freeze state or database data.

| Verdict | What it means |
|---|---|
| `INITIATOR_LOST` | the initiator agent stopped; sticky, because the agent-start gate lets its type start again and a fresh instance would read as alive |
| `RESTORED_FROM_DISK` | the freeze came back with the daemon, so nothing is running behind it; reported on the first tick — under a manual window only when `protected_mode.manual_maintenance.restart_is_normal` is off. Workers tell the master this key via `worker_protected_mode_settings`; until one reports it, the returned manual window gets neither a verdict nor a routine-restart line. The default is one warning line for the freeze, without mail |
| `QUIESCE_OVERDUE` | phase `activating` past `HILOS_PROTECTED_MODE_QUIESCE_TIMEOUT`, or a direct `verification_window` on `verifying` past that threshold with follower nodes still pending in the leader's roster; the alert names the nodes that never confirmed |
| `SILENT` | any other non-inactive phase with no progress mark newer than `HILOS_PROTECTED_MODE_SILENCE_TIMEOUT` — except in a manual-maintenance window (operation `manual_maintenance` entered as `verification_window`), where no operation is behind the door to mark progress |

The initiator calls `AbstractAgent::reportProtectedModeProgress()` when the
operation advances, for example on a new restore phase or output from its
child. On a single node the master stamps `progressAt` on the freeze row.
On a cluster the source keeps its latest progress sequence for the generation.
The leader publishes the highest proved sequence for each source node and
process start in `progressSeen`. These positions survive catch-up and allow a
successor to recognize facts it already has proof of.

The watchdog's clock is local to the node judging the freeze. The leader
assigns a `progressEpoch` to the exact working path for its term, generation
and current initiator placement. The source worker reads that epoch from RT
and sends it with the progress report. The RT field is transient and the freeze
file omits it. A change of authority, placement, session or writer, or loss of
the working path, revokes the epoch. Replay and snapshot catch-up can establish
positions without extending the silence deadline. A new fact under the current
epoch on the still-working path stamps the leader's local `progressAt` once.
The Maintenance subscription uses that time for display. A successor keeps
the proven window rights and positions, assigns its own epoch, and has the
ordinary silence allowance from when its watchdog first observes the freeze.

**The alarm is a condition, not an event.** First mail on detection, a reminder
every `HILOS_PROTECTED_MODE_ALERT_INTERVAL` while the phase is not inactive, and
an all-clear when it reaches inactive — but only if an alarm was raised. Mail
goes to `HILOS_PROTECTED_MODE_ALERT_EMAILS`, an env address list rather than
`AdminAudience`, and rides the raw-send path (`Hilos::$mail->send()`) rather than
a notification: the alarm fires precisely when the database may be unreadable,
and a `NotificationDraft` is persisted before it is delivered. The consequence is
load-bearing and narrow: the `hilos_mail` pool is exempt from the freeze on both
sides (`protectedModeRefusesStart()` lets it start, `stopAgentsForProtectedMode()`
leaves it running) — its raw half, that is: the durable deliveries it holds are
dropped when the freeze silences unstopped writers and refused until it lets go
(HIL-1060) — because otherwise the only channel out of a stuck node is
dead exactly when it is needed. **The log line comes first and always** — it is
the one report that cannot fail, and a delivery failure never changes the
watchdog's own state.

`HILOS_STATUS` is preserved with `HILOS_MAIL` by the worker start gate and stop
walk, and by the list of agents awaiting a worker. In the worker server these
are `protectedModeRefusesStart()` and `stopAgentsForProtectedMode()`; the same
preserved list feeds the published daemon picture. This permits public file
publication only, never ordinary ORM writes or durable mail. The Status owner
still obeys DB silence in every occupied freeze phase. Each `StatusAgent` reads
its local protected-mode phase through
[`StatusSnapshot`](../../../framework/backend/Status/StatusSnapshot.php); the peer
window uses that same source and adds no Status source or DTO. The exact boundary
is [Status under freeze](status-page.md#freeze-and-disconnection).

### The Current Watchdog Projection On Maintenance

The current judge and the mail notifier have separate state. On every tick with
a runtime row, `ProtectedModeWatchdog::tick()` returns the internal
`ProtectedModeWatchdogSnapshot` with the current verdict and effective
configuration, whether or not a reminder is due. It is a value object, not a
signal payload. With no runtime context or row the method returns `null`; an
inactive row returns a clear snapshot with a null verdict and an empty
pending-node list. Progress can clear `SILENT` from the current screen, but
does not send an all-clear email. The email remains tied to the existing
transition to `inactive`, and is sent only if an alarm was raised. Verdict
priority and the rule that the watchdog never opens the system are unchanged.
Sticky initiator-lost and restored-from-disk facts, reminder timers, and mail
notification history remain private watchdog state.

The presentation lives on the existing node-local singleton
`Hilos::$rt->hilosProtectedModeRuntime`:

| Field | Current presentation value |
|---|---|
| `watchdogVerdict` | `null`, or `initiator-lost`, `restored-from-disk`, `quiesce-overdue`, or `silent` |
| `watchdogPendingNodeIds` | Names for the current `quiesce-overdue` verdict; otherwise `[]` |
| `watchdogQuiesceTimeoutSeconds`, `watchdogSilenceTimeoutSeconds`, `watchdogAlertIntervalSeconds` | Effective thresholds in seconds |
| `watchdogAlertEmails` | Effective recipient list; `null` before publication and `[]` when configured empty |
| `watchdogManualRestartIsNormal` | Latest worker-reported setting, or `null` before a report |

Before first publication the verdict and effective values are `null`, and the
pending-node list is `[]`. Thresholds and recipients become known after the
master reads its process environment; the restart policy remains unknown until
a worker reports it. The snapshot carries resolved integer thresholds and a
recipient list; the RT fields retain their declared null/default-`[]` values
until publication. The shared
`ProtectedModeAlertNotifier::recipients()` reader serves both mail and the
snapshot with the same trimming and fallback behavior. These seven fields are
the presentation addition to the existing singleton; no additional runtime
collection, alias, writer, or owner is added. They do not add history. The
restart-policy value reflects the existing setting; the projection introduces
no new setting or business state.

The version-2 freeze descriptor excludes these seven presentation fields.
Saving strips them, and `restoreFromDisk()` clears all seven even if a descriptor
contains them. Starting a new freeze or returning to `inactive` clears the
current verdict and pending-node list, while the effective configuration stays
on the live row. After a process restart it remains unpublished until the
master publishes a fresh snapshot.

The master remains the registered writer of this runtime singleton.
`ProtectedModeWatchdog` returns the snapshot without writing RT; the existing
`DaemonManager` tick compares all seven values and calls
`updateWatchdog()` through the item action only when one differs, producing one
RT sync for that change. The publisher adds no database query, settings read,
or filesystem read to the master loop. On each node, the row remains local and
is not replicated to peers. The Maintenance page stays on its existing
leader-hosted `HILOS_INDEX` holder, so a browser connected through a follower
receives the state from that same page holder; the follower does not invent its
own watchdog verdict for the page.

The existing `subscription_page_hilos_maintenance` carries these fields in the
pre-response state frame and with stale-state updates. It still uses the existing
admission check, per-viewer copy, `frameForViewer()` privacy pass, and broadcast
fingerprint. There is no additional request, action, companion frame, or route.
The recipient list is hidden as one `HiddenValue` for a viewer, including when
it is `null`, empty, or populated; it is not included in the alert summary or
details, and the hidden list's size is not shown. The restart policy is marked
as a setting field; its current catalog entry has
`admin_view_visible => true`, while the frontend keeps a hideable type for a
future catalog verdict: `Hideable<boolean | null>`. The other five watchdog
diagnostic fields are non-personal technical values, not a raw environment
dump.

The Vue, React and Angular Maintenance Overviews draw this UI. It reserves one
compact, polite status row above the state card: initiator-lost and restored-from-disk
use danger tone; quiesce-overdue and silent use warning tone. The row truncates
its plain-text summary and keeps “Show details” beside it. While clear, an
inert, `aria-hidden` twin holds the same room. Details open in the ordinary
modal with the full plain-text facts and pending node names; they follow live
verdict updates, and a cleared verdict closes the modal. While the alert remains
present, Close or Escape returns focus to its trigger. Dismissing details
changes no freeze state and sends no action. Moment facts use `formatMoment` in
the reader's time zone; a missing moment shows `—`, never epoch zero or now.

The read-only “Watchdog thresholds” section follows the state and operator
actions in the open, manual, and operation views. It shows quiesce timeout,
silence timeout, reminder interval, alert recipients, and manual-restart policy.
Durations retain their published seconds and units; unknown values show `—`.
The standard `HilosHideable` renders hidden values, while a visible empty
recipient list reads “No recipients configured.” Its footer identifies the
environment sources and the Settings page where the restart policy is changed.
All three Overviews draw the same row and section; in every SDK the alarm row is
the internal `HilosMaintenanceWatchdogAlert`, which the SDK does not export.
Circle, Words and Nodes do not show these thresholds in any SDK.

### The Freeze Survives A Restart And A Leader Change

Both belong to the same sentence as the rule above: with nothing lifting a freeze
automatically, the human path out has to actually work.

- **Restart.** The row lives in RT, which is memory only, so a daemon restarted
  mid-restore would come back open. Each node's master therefore writes its own
  row to `protected-mode.state.json` beside `DAEMON_LOG_FILE` on every phase
  change (`ProtectedModeFreezeStore`, published through a temp file so a crash
  cannot leave a torn one). A lift deletes the file when there is no visit check.
  `DaemonManager::boot()` reads it after registering the truth source and before
  any server binds, so the first handshake after the restart is already locked
  out under a standing full freeze. **An unreadable file, version or base row refuses startup**
  with the reason named — reading a damaged freeze as "no freeze" opens the node
  on the strength of a parse failure. A missing file is the ordinary startup.
  Every accept key is dropped: it was minted on a 101 that died with the daemon.
  `restoreFromDisk()` keeps the restore initiator's session hash so the initiating
  browser can use the Maintenance restore controls after restart.
  `AbstractHilosMaintenancePage::assertRestoreAdmission()` compares the
  server-resolved session hash with the row through
  `StateProtectedModeRuntime::belongsToInitiator()`, which refuses null.
  `BackupAgent::assertMaintenanceRestoreControl()` separately checks
  `isProtectedModeOperatorInitiator()` to confirm that the recorded initiating
  agent handles the ask. Without the session hash, the browser loses its
  Maintenance control path after restart; the operator command path remains
  available. Passes, admitted sessions
  and the circle are cleared by choice: a code lasts minutes, and a verifier asks
  for a new one. The restored window admits only the initiating browser. A restored row is still frozen even
  before this node learns the current authority. The local row stays in force
  until that authority supplies an applicable intent. Manual
  maintenance alone clears that hash too, by operation rather than phase,
  returning an empty window; restore keeps its behavior. The separate
  `enteredFromBrowser` flag persists in the version 2 freeze file and survives
  `restoreFromDisk()` even when the manual window loses its session hash, so
  Maintenance still labels the entry as browser or console after a restart.
  Its restart mail follows
  `protected_mode.manual_maintenance.restart_is_normal`; see *Manual Maintenance*.
  On a single node
  `StandaloneProtectedMode::adoptStandingFreeze()`, called from
  `DaemonManager::run()` right after the switch is built, takes the restored row
  over as the freeze it holds, as *Leader change* below does on a cluster: the
  recorded initiator drives it with the ordinary ladder and any other agent is
  refused. Nobody is owed a ready, the operation behind the row having died with
  the daemon; a direct window comes back with its one circle photograph spent,
  so a repeat enable is answered ready without a new circle. A row naming no
  operation or initiator is not adopted.
- **Visit check.** With analytics enabled, the version 2 file keeps the
  latest restore's `visitRestore` beside `version` and `row`. Its
  `freezeAttemptId` and `freezeId` are the coordinates for
  [visit handover](analytics.md#visit-writer-handover). Both file writers
  carry them through later phases and ordinary freezes. Prepared bytes
  depend on the original RT row and the original visit check. A successful
  installation clears the master's pending check in memory. The file keeps the
  coordinates for the next master, and the head on PRIMARY records acceptance.
  At lift the file keeps just the version, the check and an `inactive` row
  with empty pass, admission and circle lists, zero named verifiers and
  `enteredFromBrowser` false. The next boot leaves the node open.
  Bootstrap restores the check before agent startup, even when adoption
  involves no stop walk. Without the extra key an occupied restore supplies
  its own coordinates. A malformed check or disagreement with a recorded
  attempt holds the visit writer alone. The file retains an explicit null
  check when the coordinates cannot be established.
- **Leader change.** A promotion can read the operation and initiator from
  the local row and authorize their explicit disable. A target that this
  process already accepted under the former leader can supply evidence for
  recovery. The successor checks the local effect before publishing the
  target in its own term. When a close was accepted before the election
  and still awaits local application, the new term authorizes the effect.
  The visit check uses the term and release evidence of the original
  publication selected for recovery. A release found only in the combined
  history cannot establish that the close continued the same import.
  A completed full barrier provides its own proof
  of closure. For an open direct window, the fixed selection comes from
  the accepted target and the successor waits for its own installed window
  and matching applied facts from the exact sessions of the selected nodes.
  The process that selected an open full roster can recover it from its
  own live memory. Another process can have an earlier copy even when
  all the nodes listed there have reported a stop. The previous session
  may have ended before it delivered a roster change that added a slave.
  The successor keeps the barrier unfinished, leaves the local freeze
  in place and logs the lack of roster evidence.

  Losing authority invalidates pending ready and unfinished local attempts.
  A stop or window already installed remains a local fact. A stored
  generation and an unreturned callback supply no such fact. A recovered
  closure owes ready only for a live, authorized enable request. The
  successor republishes the proven target under the new term, including its
  rights and progress positions and the explicit releases accepted earlier.
  An occupied node stays closed when that evidence is missing, including
  after a complete loss of the topic's live memory.
- **Barrier generation.** The descriptor carries the same string as the RT row
  and existing version-2 freeze file. Both cluster entry modes use one
  process issuer and sequence, including refreezes. Moving to verification
  keeps the generation. Older opaque strings and a file with an absent ID
  still load. The leader may assign a local correlation ID to a legacy row
  through its runtime action and persist it, without replaying a physical
  effect. A missing ID on another node cannot be matched to that local ID.

- **Initiator moves.** The leader checks the recorded agent type and index for
  disable. It uses that identity and current placement to find the source of
  initiator contributions. It locates the agent for `ready` through the same
  placement lookup used by signal routing, with local delivery, a peer frame
  to the current node, or a warning when placement is unknown. There is no
  retry or fallback to the entry node. A refused enable still answers the
  requesting node. An agent that moves
  during the verification window may enable again and begin a new quiesce round.
  The row keeps the original node as history, never as the authorization or
  delivery address.

What the watchdog never does: lift, move a phase, touch `passHashes` or the node
list, restart the initiator. Everything past the alert is a person's to decide.

## The "Not In Production" Gate Lives In The Command

The mode itself knows nothing about `APP_ENV`, and must not learn: knowing would
make it useless for the disaster recovery it exists for.

- A test driver command extends `TestOnlyCommand`, which refuses on a
  production-like or empty `APP_ENV` (the same mechanism `test:cluster:inspect`
  and the backup test commands use).
- A real restore does not forbid production at all; it obeys the restore ENV
  matrix instead.

## Who The Freeze Lets Through (HIL-655, re-decided by HIL-718)

`ProtectedModeRuntime::locksOut()` is the whole admission rule, and it shuts a
connection out when four things hold at once: the phase is not
`PHASE_INACTIVE`, **and** the connection is not the initiator's with the
verification window open (`admitsInitiator()`), **and** the browser session
behind it holds no admitted pass (`admittedSessionTokenHashes`, matched by
`admits()`), **and** that session is not in the photographed verifier circle
(`circleSessionTokenHashes`, matched by `admitsCircle()` — HIL-643). Any one of
the last three failing serves that connection the real application, and there is
no fourth way in.

The browser's own master decides its 101 welcome, and the node holding its page
agent decides the subscription. Both check their locally applied row. The
operator session hash travels with the freeze descriptor in the leader's
intent. The accept key stays on the node of its socket. When the 101 node
matches a code on its verifying row, it retains the admission for that
generation and admits the local session. The leader can incorporate that
pair once the code hash is in the accepted window. Other nodes apply the
result through the same freeze target on either node role. See
[Applying A Freeze Decision](#applying-a-freeze-decision).

**The third door opens on a photograph rather than on a presentation
(HIL-643).** The other two are earned at the door — the initiator by having
asked for the freeze, a verifier by producing a code. The circle is decided
before the door exists: an operator names people to the circle and takes them
out in the Maintenance section of the admin surface (`hilos_maintenance`) — the
backup page only points there — and at the
moment the node freezes
`VerifierCircleSnapshot::capture()` reads that list against the live connections
and writes the session hashes of the members who were online onto the row.
Nothing is presented afterwards; the tab that was already open walks in.

**The section's signed-in mark is live, and it is not the photograph (HIL-1119).**
Beside each named address the section says whether that person holds a live
connection right now: `HilosVerifierCircleTable` hears the project's collection
of live session connections, and a named person's tab opening or closing
re-draws that person's row without a reload. The mark only helps an operator
see, before an operation, who would be let in; what decides is still the
photograph above. Two limits come from how live tables work: a person named by
two addresses has only one of the two rows re-drawn live (one source change
gives a table one row mutation — the other catches up on the next draw), and
a tab passing directly from one person to another — an administrator starting
or stopping impersonation — re-draws only the new person's row, for the same
reason. Signing out on an open tab names who left through the binding it
replaced, and that person's mark goes off (HIL-1141).
The section refuses a second address of a person already standing in the
circle (HIL-1120), so two new rows of one person can now come from two admin
tabs naming one person by two addresses in the same second, both past the
read the refusal is decided by. Rows named through the backup page block before
it left (HIL-1122) may also remain — for all of these rows the first limit holds.
No index closes the race: the circle stores no user id, because after a
restore that id would name somebody else.

The order matters and is not an implementation detail. The photograph is taken
under the freeze, because for any freeze that is the first moment the answer is
final: the node is quiesced, so the set of live connections has stopped
changing, and only somebody signed in at that moment is admitted. A restore
adds a reason of its own, and it is why the photograph is taken
**before the database is replaced**: that is also the last moment the question
has an answer — the circle table lives in the database a restore rewrites, and
afterwards the archive's own circle applies — and resolving a person to a
session later would mean reading a session table the restore has replaced.
Direct entry is the exception: the node is not quiesced, and the photograph at
closing is chosen by rule rather than forced by a swap; see *Manual Maintenance*.

The read and the write sit on opposite sides of a process boundary and neither
may cross it. The circle is three database queries, which the master is forbidden
(`antipatterns/heavy-work-in-master.md`), while the freeze row is the master's to
write. The worker hosting the initiator photographs it after the successful
enable outcome and the corresponding local RT write. It sends the result
under the initiator's name on the `PROTECTED_MODE_CIRCLE`
frame, with the hashes, count and cluster generation together. The worker
queues the first full photograph before the hook, including an empty one.
A repeat for the same generation reuses the photograph already queued or
accepted. The master's live RT row records acceptance together with the
count and hashes. The version 2 freeze file carries no live acceptance bit.

The initiator's node retains the photograph in its freeze topic's window input.
The current leader checks the full closed target, placement and exact source
session. The accepted photograph travels with the target in its multipart
freeze version. A follower applies it after accepting the complete publication
for its current authority and matching the local generation. A fresh snapshot
carries the same accepted evidence, including a photograph with no names or
sessions. The source retains its contribution during a link cut.

`WorkerManager::handleProtectedModeOutcome()` consumes the successful request
on the original live initiator. For a newly ready attempt it queues the
photograph before calling the typed recipient or the legacy
`onProtectedModeReady()` hook, so an answer the recipient queues leaves
after the circle. A conditional full-freeze repeat uses that generation's
standing photograph. If its first ready was revoked before the worker got
it, the first successful repeat queues the missing photograph before the hook.
The worker remembers the generation it queued on its IPC connection until
the master's RT write can be observed. The master's `circlePhotographed`
field distinguishes an accepted empty photograph from an untouched full
freeze. It stays with the generation when local catch-up installs that same
freeze under a new authority.

An empty photograph is sent too: in a direct window the master must
receive it before it can finish opening, and a failed read is logged and sent
as an empty photograph. Until HIL-1118 two carriers each took it in their own hook, the backup
agent and the test drive, each under a declaration of its own; declared by one
agent, the read was refused in every other worker, the initiator's included
(HIL-1096). Now it is read by one rule — a process-wide read of the framework,
*Readers Past The Agent* in [truth-source.md](truth-source.md) — and no
initiator declares it. A photograph that could not be taken is a line in the
initiator's error log and nothing to the operator, a refused read named apart
from any other failure. The empty photograph still completes a direct entry,
so the row then carries `circleNamedCount = 0`.

Without `HilosFeature::BACKUP` the circle loses nothing: the freeze alone admits
its member, and the Maintenance section shows it the same way. Somebody is named
and taken out there too, and empty means nobody was named.

**Both presented doors are gated on `PHASE_VERIFYING`, and for one reason: that is the
first phase with anything behind them.** Under `PHASE_ACTIVATING` and
`PHASE_ACTIVE` the executor has stopped ordinary agents apart from the recorded
initiator and the preserved mail and Status types, so no page subscription is
answered — admitting a browser there would
hand it a dead application rather than the maintenance surface, where the restore
panel is the one screen still being fed. So the freeze holds every browser, the
initiator's own included, and the window is where they come back. The phase is
what enforces this rather than an assumption about the row: the accept key and
the session hash are recorded on the way in and outlive the freeze until the
lift, the way `admits()` is enforced by the phase rather than by the emptiness of
its list.

The public `/status` file reader is the sole page exception: nginx serves it
without a page subscription, including on a cold load in full freeze. The built
Vue, React and Angular shells keep its read-only page available through the
first-frame hold, disconnect, stale heartbeat and page-level access reactions.
It stays outside the maintenance stub, which links to it as **Service status**.
This opens no application subscription or mutation and does not enable shell
requests, actions or modal controls; see [status-page.md](status-page.md).
In React the exception is carried by `HilosLayout.tsx`, `HilosView.tsx` and
`HilosMaintenance.tsx` under `framework/frontend/react/src/`. Angular carries
the same page exception with a separate page interaction state while retaining
the caller's shell interaction policy.

**Both halves of the rule are keyed by the browser, and for the same reason
(HIL-666).** The verifier reads a code out once and then behaves like a person:
reloads, opens a second tab, follows a link. Each of those arrives with a
brand-new accept key and the same cookie, so an admission written against the
socket admitted exactly one tab and left the rest of that browser on the stub
holding a code the node had already accepted. What is stored is the hash of the
session token, through the same one door the initiator half uses
(`hashSessionToken()`), and it is compared with `hash_equals()` in a loop rather
than `in_array()`, because both sides are derived from a secret. The list is a
list because several people may verify at once, and the code stays reusable. The
circle's list is keyed the same way and compared the same way, for the same
reason — it is the same kind of value on the same row, differing only in how it
got there.

**The code did not go away when the circle arrived (HIL-643), and will not.** The
circle admits only somebody who was signed in when the freeze started, so
everybody else has nothing else: a colleague reached by phone, an operator on a
machine they had not logged in on, anyone at all after a restore whose archive
does not know them. The code is the emergency entrance, and an emergency entrance
that answers to a list is not one.

`admitSession()` keeps one entry per session hash however many of its tabs
present the code. The local admission path checks the row before writing so
the addressed notification follows the crossing into the window. In a cluster
the reconciliation also checks whether the initiator or circle already let
that session in.

**The initiator is recognized by two halves because one of them does not survive
a reload.** The accept key names the socket that asked for the freeze and dies
with it. An F5 inside one's own restore, or a second tab, arrives with a
brand-new accept key and the same session cookie — so with the accept key alone
the operator would come back from a reload as a stranger once the window opened,
which is what the session half closes. Inside the freeze the two halves say the
same thing as every other browser, and that is the point of the pair: two tabs of
one person must never disagree about which screen they are on (HIL-718).

**Two nulls deliberately do not meet.** A freeze entered with no browser behind
it — a CLI trigger, a scheduled run — leaves `initiatorSessionTokenHash` null,
and a connection carrying no session cookie hashes to null as well. Let those
two match and such a freeze would open the node to every cookieless visitor on
it, so `belongsToInitiator()` refuses both nulls before comparing anything, and
compares with `hash_equals()` because the stored side is derived from a secret.

`ProtectedModeRuntime::hashSessionToken()` is the one door to that algorithm.
The three places that need it — the agent recording the initiator, the master
gating a handshake, and the row comparing them — go through it rather than
spelling the hash out separately, so they cannot drift apart.

**The gate stands in two places, and both hand the row the same pair.**
`WebSocketClient::protectedModeLocksOut()` answers the 101 and shapes the
welcome frame; `BrowserContext::protectedModeLocksOut()` answers a
`page_subscribe`, taking the session token from the runtime connection roster
and hashing to null for a connection the roster does not carry.

**Both ways in therefore need the session stage of that roster**, and since
HIL-666 the verifier's way in needs it as much as the initiator's: a project that
mounts connections at the presence stage answers null from
`sessionConnectionsSource()`, so the worker asks the row about a null hash and
refuses the subscription with `PageServiceUnavailableException` — while the
welcome, which derives the hash on the master and needs no roster at all, has
already told that browser it is inside. `SessionStageStartupGuard` refuses that
configuration before the daemon composes or binds a server. Its daemon error
names the mounted roster, the runtime context that mounted it, the presence base
it extends, and the session-stage base it must extend instead, so the project
author fixes the mount rather than meeting a half-working verification window.

**The welcome is personalized; the broadcast is addressed by browser.** Every
connection is answered with a welcome computed for itself, which is why a reload
and a new tab need no further state to be told where they stand. The push that
announces the mode goes through
`ProtectedModeClientNotifier::notifyProtectedModeState()`, which is told two
exclusions and not one: `excludeAcceptKey` keeps the socket that asked out of the
broadcast, and `excludeSessionTokenHash` keeps every other tab of that same
browser out with it (HIL-666, absorbing HIL-748). They stay two arguments rather
than one because an initiator with no browser behind it — a CLI trigger, a
scheduled run — leaves the hash null. The exclusion is applied to this master's
local connection list before one `WS_USER` is queued per matching accept key.
Every address of this port stays on its master; no frame crosses to another
master, so a tab receives the phase once (HIL-1305).
The port has a third address beside those two,
`notifyProtectedModeLockedOutState()`, which names no exclusion at all: the
master walks this node's connections once and asks the row about each one with
the same `locksOut()` the welcome is composed with, then queues one frame by
accept key for every connection the row still holds (HIL-1082).

**Whom to spare is the caller's, and it changes by phase (HIL-718).** Entering
the freeze (`enterActivating()`) spares nobody, and closing back into it is the
same entry since HIL-1128: there is no application to keep the operator in, so
its tabs go to the same stub as everyone's. The verification window is the one caller that
excludes, and it excludes in order to say the opposite: `enterVerifying()`
broadcasts the stub to everyone still outside, and `finishVerifying()` then
addresses the initiator's session on its own (see below). Direct entry writes
`verifying` and sends ready without a roster walk. Once the direct window and
its photograph are installed, `finishVerifying()` first sends the window frame
to connections the row still locks out, then the personal frames follow. A
repeat ready can queue another photograph, and the installed generation keeps
its original opening notification. `announcePassIssued()`
spares nobody by argument, because its frame is the one whose verdict is meant
for the held alone: it goes to every connection the row still locks out, and to
nobody else. An exclusion would have to list everybody the window has let in —
the operator by both halves of their identity, every session of the circle, every
pass holder — and the circle, which the old exclusion missed, was put back on the
stub by the first code with its page taken down under it (HIL-1082); a repair
frame after it would still take the page down and put it back. On a cluster each
node announces for the browsers attached to it, judged by its own row, and the
announcement no longer crosses nodes.

**A verifier is pushed to as well, and by session (HIL-666).** Nothing tears a
connection down when the mode turns on (`ConnectionDropper` is called only by a
session rotation and by `test:connection:drop`), so a tab that was standing on
the stub when its owner typed the code in another tab would stand there for the
rest of the window. On the crossing each master sends its own connections of the
admitted session one addressed `WS_USER` frame each: `active: false` with
`acceptsPass: true`. The second bit is load-bearing — the client calls the mode
over only when both are false, and a frame without it would reload the tab out
of the window instead of into it. The same crossing has the session's open
pages answered again (see below, HIL-912).

After the full roster returns or the direct window's photograph is installed,
`finishVerifying()` addresses the initiator's session. Circle members receive
their addressed frames when the node installs the accepted photograph and can
serve that window. These personal frames carry `active: false` and
`acceptsPass: true`, and read `passIssued` from the row because a code can be
minted while the roster comes back. The personal frames follow the general
window frame and use session hashes, so an operator in their own circle is
told once. Each session is tried independently.

**Leaving the stub is not the whole way back, so the pages are answered again
(HIL-911, HIL-912).** Those tabs come out onto the pages they already had,
answered while the phase was still inactive. The Backups verification notice
depends on that answer, so a fresh answer is needed for the page to show the
notice when the verification window opens. Every browser the window lets in
therefore has its personal frame followed by
`ProtectedModeClientNotifier::reassessPagesOfSession()`, which re-decides every open page
of that session: the operator and the circle from `finishVerifying()`, a pass holder on
the crossing in `admitProtectedModeSession()`. It is the ordinary re-decision of an open
page, by its session criterion ([page-access-control.md](page-access-control.md)),
answered with a whole `page_response` the client ingests in place. It runs after the
agents are resumed, because a page is answered by the agent serving it, and it is skipped
exactly when the session frame is — no session, nothing to answer.

The re-decision reaches only a page the worker holds a subscription for, and a tab
loaded UNDER the freeze holds none: the client refuses every outbound frame while the
mode holds it, the page subscribe included. That half is the client's — the tab sends
the subscribe it could not send when the personal frame says the mode no longer holds
it, and the page is answered like any subscribe
([core-and-connection.md](../frontend/core-and-connection.md)). A page the server
already holds is left to the server, so no tab is answered twice.

The notification bell is the second sender a freeze refuses, and its half differs in one
point. A group has no server-side re-answer — only a join answers it
(`AbstractGroup::onSubscribe()`) — while its membership outlives the freeze, so a tab
that joined before the freeze would carry the snapshot of the database the restore
replaced, with the restore's own outcome notice written into the new one. So the
notification binder joins again whenever the mode stops holding the connection, whether
its earlier join was refused or answered; the server records the membership by name and
answers again, so a tab is never a member twice (HIL-1079,
[core-and-connection.md](../frontend/core-and-connection.md)).

**A tab that closes while the freeze holds its agent is told to that agent when the
lift brings it back (HIL-1208).** The browser sends nothing under the freeze, so the
one frame a stopped agent is still owed is a connection's close: its worker keeps the
subscription mirror, the page's reader interest, the page router with its pages and
the agent's own subscriber sets through the stop, and the lift puts the agent back
into that same worker. The master holds the close at the delivery door
(`DaemonManager::sendSignalToAgentDestination()`) for an agent the freeze stopped on
this node and the lift has not asked back yet
(`WorkerServer::awaitsProtectedModeResume()`), without starting it, and lets it go on
the agent's start report like any held frame; the worker's ordinary close does the
rest. The hold sits on the agent's node, where the close is refused. A walk that
passes the agent without bringing it back here drops the close with a warning. Every
other frame for a stopped agent is still dropped.

**On the way out the frame goes to everybody, the initiator included.**
`DaemonProtectedModeExecutor::enterInactive()` passes no exclusion at all, and
the frame means reload: after a restore the initiator's data is as stale as
anyone's. What the browser does with that frame, and why the reload is a full
one rather than a re-subscribe, is the client half in
[../frontend/core-and-connection.md](../frontend/core-and-connection.md).

## Manual Maintenance: The Window Without An Operation (HIL-1291)

The section has an Overview page, `hilos_maintenance` at
`/hilos/maintenance`, a child Circle page, `hilos_maintenance_circle` at
`/hilos/maintenance/circle`, and a child Words page, `hilos_maintenance_words` at
`/hilos/maintenance/words`. `AbstractHilosMaintenancePage` still owns the
Overview state frame, subscriber tracking, and the manual enable, disable and
pass handovers described below. `AbstractHilosMaintenanceCirclePage` is a
separate page served by the same index agent; it owns the circle add/remove
actions, their DTOs, validation, refusals and acknowledgements, and the
`HilosVerifierCircleTable` row actions and viewport. Its row copy, `Hideable`
identifier, member id, focus, dialog and online-presence behavior stay the same,
without a card wrapper. It has no manual-state hook, subscriber or timer.
`AbstractHilosMaintenanceWordsPage` is also served by the index agent and
displays the project's protected-mode stub registry as a read-only table via
`HilosMaintenanceWordsTable`, indicating default stub fallback via rowMessage for
operations with no own entry. The shared catalog head identifies the owner as
Hilos › Maintenance and provides Overview/Circle/Words tabs in the existing page
response, without child cards or new wire fields or signals.

All six demo backends register the Circle and Words pages and their table bindings.
Vue, React and Angular build the Circle and Words views, each from its SDK's
`admin/maintenance` entry: Vue mounted by chat and binance-btc-tracker, React by
tasks and ecommerce-shop, Angular by polls and online-testing. No Overview draws
the circle table, and every backend binds the circle table to the Circle page
only. Circle add/remove actions are owned by the Circle page, and dispatch does
not require a subscription to it.

An agent requesting `verification_window` takes the row from `inactive` straight
to `verifying`, skipping `activating` and `active`: no agents stop or restart and
no unstopped writer is silenced. The window already permits agent starts
(`WorkerServer::protectedModeRefusesStart()`); writer silence already applies only
in `activating` / `active` (`ProtectedModeRuntime::silencesUnstoppedWriters()`).
Why skip the full freeze: the writer rule in *The Freeze Is Also The Window For
Repairing What The Operation Broke* explains the discarded node analytics journal
(counted as restore loss) and dropped durable mail deliveries until silence ends.
Stopping and restarting agents would also put the initiating browser on the stub.
The owner's rule is "the door is closed, the house keeps working": a direct
window cannot become a full freeze through repeat enable or refreeze.

The index agent owns entry, disable of its manual window and code minting, with
stated refusals; its test open already requires one instance per cluster. Its
third CLI family has those three commands (`maintenance:enable`,
`maintenance:disable`, `maintenance:pass`), with names distinct from backup's
`protected-mode:*` and the test-only `test:*`, since a command routes to one
agent type. Enable prints no code; a lost reply is checked through
`protected-mode:inspect`.

The index agent accepts manual entry only from `inactive` and asks for
`manual_maintenance` with `entryMode='verification_window'`. A browser request
carries both its accept key and session hash; a CLI request carries an empty key
and no session hash. Disable and mint require this exact verifying window and
the index agent's recorded type and index. One request may await confirmation at
a time across manual, test, and operator paths. Enable answers when its own
numbered IPC outcome confirms readiness of the direct window. Disable captures
the occupied window's known IDs before queueing and waits for both acceptance
of that release and the fresh local `inactive` row. Either may arrive first.
An observed replacement generation breaks the association between that
release and a later inactive snapshot. The final fact settles the original
wait in the handler that receives it. An ordered thaw or a repaired snapshot
can be that fact if it makes the locally installed inactive row fresh again.
Mint observes its own hash on the row.

The numbered outcomes belong to their original worker connection and agent
instance. The manual path registers an explicit recipient for each request.
The operator's 13-second wait is independent of the transport deadline.
When the operator wait elapses, the result is unconfirmed because the
request can still change the row. A late mint can leave a hash whose clear
pass has been discarded. Closing and reopening the window voids that hash.

The test family cannot drive a manual window. `test:protected-mode:enter` refuses
the reserved `manual_maintenance` operation even from `inactive`, so it cannot
create a full freeze under that name. `test:protected-mode:open` and
`test:protected-mode:pass` refuse a manual window, and
`test:protected-mode:close` refuses any direct verification window before the
core would drop its refreeze request. Ordinary test freezes and restore's
operator commands retain their own paths.

Visitors get the stub; inside are the initiating browser (when one exists),
the circle photographed at closing, and code holders. The master waits for the
worker's photograph, including an empty one, before it sends the locked-out
frame and personal admission frames. In a cluster the photograph carries
the exact successful enable's `freezeId`; a superseded generation cannot
supply the current circle. The `passIssued` bit is read from the row,
so a code minted before the photograph is not hidden by the opening frame.
The browser uses the same accept-key and session halves; two nulls never meet,
so CLI entry has no initiating browser. With the node running and no database
swap, the photograph's moment is chosen by rule: a circle member arriving later
or named during the window enters by code.

The initiator agent may disable its direct window. The row becomes `inactive`,
the state file is removed, and the lift frame goes to every connection at once.
There is no stopped roster to resume and no lifted-roster hook to wait for.

Any admitted admin may open the system from Maintenance: the page and agent
check admin rights, session admission and that the window is manual. The page's
`maintenance_disable` action accepts an empty `MaintenanceDisableActionDTO`;
identity is resolved on the server. It stays behind the ADMIN gate, outside
`AGENT_ACTIONS` and `READING_ACTIONS`. The page refuses a missing session or
runtime row, a non-verifying or non-manual window, and a locked-out session
before forwarding. `maintenance_agent_disable` carries
`ManualMaintenanceDisableSignalData` through the existing handover to the
index agent, which repeats `PageAccessGate::assertAction()` and admission before
calling `disableManualMaintenance()`. The existing agent-type/index and
single-request checks remain. The CLI may also disable through `maintenance:disable`; the exit
is the same `inactive` and reload for everyone. For restore, only its
initiating browser may use the browser controls to open the system. React
Backups links that operator to Maintenance. Minting
there is only for this window and shows the code once. The CLI mints too via
`maintenance:pass`, only in the manual window. The code uses secure randomness; only its hash
stands on the row, its clear value in the reply. One code admits several
browser sessions while the window lasts. Closing the result does not revoke
it; disabling maintenance or restarting the daemon invalidates every code.

The watchdog exempts the manual window on the row (operation `manual_maintenance`
with `entryMode` `verification_window`; a full freeze carrying that name is still
judged) from `SILENT`: no work owes progress behind that door. This is an operation
exception, not phase branching; other verdicts stand, and the watchdog never lifts.

On restart, phase, operation and initiator agent identity survive; codes,
admitted sessions and the circle are cleared by the ordinary restart rule.
Manual maintenance also clears the initiating browser's hash, returning an empty
window, by operation, not phase; restore keeps its hash. Agents start in `verifying`. Enter with a new
CLI code (`maintenance:pass`) or disable from the CLI (`maintenance:disable`). A
settings-catalog key, `protected_mode.manual_maintenance.restart_is_normal`,
defaults to on: one warning line per restored freeze, without mail. Off gives
`RESTORED_FROM_DISK` mail and reminders as for restore. Projects without this
key in their catalog or without settings use the default. Registration starts a
worker's first report; a cataloged key waits for the settings source's readiness
before that read. After each settings-row change, workers re-read the key and
report a changed value to the master via `worker_protected_mode_settings`; the
master does not read the database. Until the first worker reports after restart,
the manual window gets neither a routine-restart line nor a restored-from-disk
verdict.

`Hilos::PROTECTED_MODE_STUB` maps operations plus a default to copy, is
overridden wholesale by a project, and refuses startup without both the default
and `manual_maintenance` entries or with missing or extra copy fields. The manual
entry says "closed for maintenance", with no promise of a brief wait or automatic
return. Its admitted banner names manual maintenance
and says the system is closed to visitors, naming the Maintenance section in
words, with no disable button. Projects may replace the registry, but must
provide their own `manual_maintenance` entry too.

Restore under the manual window is refused as a foreign freeze; disable manual
maintenance first, accepting the visitor gap before restore freezes the node
(owner decision, 2026-10-04); manual entry under another freeze is refused too.

The Overview page shows open / manually closed (since when, button or CLI, not
who) / operation running, the last without manual controls. It sends a
`subscription_page_hilos_maintenance` state frame before `page_response` and
pushes changed frames after protected-mode RT sync through the index agent's tick;
locked-out subscribers receive none. The frame counts passes and the captured
circle without sending personal fields. The enable action is on the `ADMIN`
page, not in `AGENT_ACTIONS` or its reading-action list: a viewer cannot send it.
The empty `MaintenanceEnableActionDTO` lets the browser choose no identity,
operation, entry mode or visitor message. The page resolves the accept key and
session hash on the server and refuses a missing session before forwarding.

`HandoverGatekeeperTrait` sends `maintenance_agent_enable` with
`ManualMaintenanceEnableSignalData` to the index agent and defers the tracked
ack. The agent calls its existing `enableManualMaintenance()` and answers under
`maintenance_enable_done` with `HandoverAnswerSignalData`. Both routes come
from their owners' declarations. The correlation travels with the ask and
answer, so the page may be recreated and re-answered on admission before the
action completes; no pending request is held on the page instance.

Only `ManualMaintenanceOutcome::SUCCEEDED`, after a successful enable outcome, produces
success and the sentence "Maintenance is on — the system is closed to visitors".
A state push showing manual maintenance is not the action's answer. `REFUSED`
carries the agent's reason. `UNCONFIRMED` carries "The result of turning on
maintenance is unconfirmed. Check the state in Maintenance before trying again."
followed by the original reason: it does not claim the system stayed open. The
13-second agent wait remains within the client's 30-second action timeout.
A late enable outcome produces no second action answer. The
session hash stays inside the request and is absent from the outcome and ack.

The open-state banner carries a yellow **Turn on maintenance** button,
below its text on a narrow screen. Unknown, manual and operation states carry
no enable button. Its confirmation explains the visitor screen, the initiating
tab, the captured circle and later code holders staying inside, and the agents
continuing to work. There is no visitor-message field; the footer names admitted
administrators as those who may turn it off.

The core owns `MAINTENANCE_ENABLE_ACTION`, `sendMaintenanceEnable()` and
`HILOS_MAINTENANCE_ENABLE_COPY`; the action dispatches exactly `{}`. Each SDK
binds its tracked-action driver (`useTrackedAction` in Vue and React,
`createHilosTrackedAction` in Angular), `LoadingButton` and `HilosActionError`.
Before submission, Cancel, the cross, Esc and backdrop close without sending.
While waiting, the person can neither close the dialog nor submit again; a page
change still closes it, and its opener stays shut until the answer. The dialog
is mounted outside the open-state banner: a manual push replaces the banner
without unmounting the pending submit.
A changed position blocks an unsent confirmation; an already sent action waits
for its own answer. Success closes and the ordinary tracked lifecycle shows the
server's one success sentence. A refusal stays readable in the reserved error
plate, with Cancel available again. Client timeout, disconnect or unreadable reply
show the unconfirmed instruction above, with no automatic retry or claim that
the system stayed open.

Disable answers through `maintenance_disable_done` and the existing
`HandoverAnswerSignalData`, preserving correlation after page recreation and
keeping the session hash off the answer. The success message follows only
after the agent has joined the accepted outcome to local application. Both
manual actions distinguish a refusal, a request that did not arrive and an
expired recipient deadline. When the transport outcome is unknown, the
browser and CLI tell the operator that maintenance may have changed and to
check its current state. The browser wraps an unconfirmed result with the
action-specific instruction to check Maintenance. The same 13-second server
wait and 30-second client timeout apply. A late outcome or inactive update
leaves the completed wait alone.

The manual card alone offers the yellow **Turn off maintenance** button.
Its confirmation explains opening to everyone, every page reloading itself,
issued codes losing admission and a new enable being needed to close again.
The core owns `MAINTENANCE_DISABLE_ACTION`, `sendMaintenanceDisable()` and
`HILOS_MAINTENANCE_DISABLE_COPY`; dispatch sends `{}`. The modal uses the same
tracked action, reserved error plate and busy-close rules as enable, and stands
outside the manual card. A changed state blocks unsent confirmation without
unmounting a pending request. Client timeout, disconnect or unreadable reply
show the unconfirmed instruction. The existing lift clears the freeze and
admission, removes its file and sends `protected_mode_state {active:false}` to
every connection. The common connection handler reloads each document, including
the actor's, without waiting for the ack. The component never reloads locally;
if the ack arrives first, the ordinary tracked lifecycle may show the one server
sentence "Maintenance is off — pages are reloading".

The manual card also offers **Issue code**. Its confirmation sends the
tracked `maintenance_pass` action with an empty `MaintenancePassActionDTO`;
untracked requests are refused before minting. The page resolves the session
and checks the verifying manual window and admission. Its ADMIN gate keeps
this write outside `READING_ACTIONS` and `AGENT_ACTIONS`. Any admitted admin
may ask, whether admitted as initiator, circle member or code holder, and
whether the window was opened in a browser or from the CLI.

`maintenance_agent_pass` carries `ManualMaintenancePassSignalData` through the
existing handover. The index agent repeats `PageAccessGate::assertAction()`,
compares the current server session hash to the ask and checks admission, then
calls the existing `mintManualMaintenancePass()`. The existing single-request,
window and initiator-agent checks apply. Only observing the new hash in
`passHashes` succeeds. `maintenance_pass_done` carries a local typed wrapper,
`ManualMaintenancePassDoneSignalData`, with the unchanged handover answer and
a nonempty `pass` only on success. A refusal carries no code. Before disclosure
the page repeats the current access, session and admission checks; loss of
access answers the tracked submit with a failure. Success returns
`MaintenancePassReplyDTO` only in that submit's `::success.reply`, with the
sentence "Code issued". No code enters the page state, count push, broadcast,
error, toast, log, URL or browser storage.

The core owns `MAINTENANCE_PASS_ACTION`, `maintenancePassReplySchema`,
`HilosMaintenancePassReply`, `sendMaintenancePass()` and
`HILOS_MAINTENANCE_PASS_COPY`. A missing or empty reply code is `invalid-reply`.
Each SDK uses its existing tracked runner, loading button and reserved refusal
plate. Pending blocks the person's every close and repeat submit, while a page
change still closes the modal; a changed state blocks an unsent confirmation,
and the modal stands outside the conditional card.
A confirmed reply replaces the confirmation with **Verification code**, focuses
the code, and offers the modal's standard Copy/Copied alongside Close. The raw
value is text and remains selectable when clipboard access is unavailable.
Closing by any route or leaving the page forgets it; reopening starts a fresh
confirmation. A late promise after unmount cannot restore the result.

Refusals retain their reason. Unconfirmed server outcomes append the original
reason to: "The result of issuing a code is unconfirmed. A code may have been
issued, but it cannot be recovered. Issue a new code if needed; turn maintenance
off and on to invalidate all issued codes." Client timeout, disconnect and
invalid reply show the same instruction. There is no automatic retry or secret
recovery. The existing 13-second owner wait and 30-second client timeout remain;
a late hash produces no second answer. The ordinary state push updates only
the pass count for every admitted subscriber.

Enable, disable and code issuance are disabled for a view-mode viewer,
including their confirmation openers, in each of the three SDKs. There is no
extra project wiring: the index agent already serves this page and owns manual entry.

In a cluster the maintenance commands work from masters and slaves. The
initiator sends its request to the current leader. The leader installs its
direct window and publishes a `verifying` target with the selected peers. It
closes the published barrier after the selected peers and the leader have
installed their windows. The agent-start gate stays open. While a selected
peer is pending, the watchdog can report `QUIESCE_OVERDUE` even though the row
already says `verifying`.

The ready relay queues the circle photograph, including when nobody is named.
A node reports its installed direct window to the barrier as soon as the
window is in place. It finishes opening for tabs and reassesses their pages
once the closed target supplies the accepted photograph. Fresh snapshots and
replay can restore that target and its accepted codes and admissions on
masters and slaves alike.

A retry of the same direct enable attempt can use its closed barrier in the
current term or one recovered from the original fixed selection. A new attempt
cannot confirm the earlier direct window. Disable publishes explicit release
evidence. A direct window clears its rights and file on lift and has no
ordinary roster to resume.

A late master or slave catches up from its leader's fresh freeze topic.
An old freeze file stays in force until the node can match its generation to
explicit release evidence or reconcile it with a current target from the same
round. The restart rules above still apply to the stored row.

## The Restore Ladder On Maintenance (HIL-1679)

Under operation `restore`, phase `verifying`, and not a manual window, the
initiating browser on Overview (`/hilos/maintenance`) sees three empty tracked
actions: `maintenance_restore_pass`, `maintenance_restore_open` and
`maintenance_restore_close`. Another admitted administrator sees the section's
state and one line, and those three actions stay off. The right is
`ProtectedModeRuntime::belongsToInitiator()` on the session hash. The same
user id is not that right.

The page sends `maintenance_agent_restore_control` to `HILOS_BACKUP`, the agent
that also answers `protected-mode:pass`, `protected-mode:open` and
`protected-mode:close`. The reply is `maintenance_restore_control_done`.
Browser and CLI share one slot on `ProtectedModeOperatorTrait`. The browser
ask is that agent's `protectedModeOperatorAsk` for the span of the control.
It is not a field of the runtime row.

A pass is disclosed once, after its own hash stands on the row, and only after
the page repeats the admission check. Open goes through
`BackupAgent::requestProtectedModeRelease()` and `RestoreReleaseGate`. While
restored logins are pending, the agent holds the original release conditions,
deadline and outcome recipient. The operator gets success after that release
is accepted and applied on this worker. Close returns the node to a full freeze
and withdraws a release the gate is still holding. A reopen asked while that
close is in flight is refused. When the operator wait runs out, the release
continues according to its own outcome.

A full freeze still stops the page agent. The preserved list and the delivery
silence were not given an exception so the modal could stay up. Close sends
the node back into that freeze, and the lockout frame already owed to every
connection takes the Maintenance page and the modal on it together. Open's
lift can reload the browser before the action ack, as a manual disable already
does.

Vue, React and Angular draw the ladder and send restore control from
Maintenance. The React and Angular Overviews give the initiating browser the
three actions, each confirmed in its own window, and show every other admitted
administrator the one status line instead. Each SDK's Backups page links to the
Maintenance verification window (`/hilos/maintenance`) and the Maintenance
Circle (`/hilos/maintenance/circle`); none offers a local Reopen action.
`data.backupReopen.offered` and `createHilosBackupsReopenGate()` still decide
whether the pointer panel appears. The former `backup_reopen` browser action
and `backup_agent_reopen` signal, their DTOs, `sendBackupReopen()` and the old
compatibility exports have been removed.

## This Node's Live Hold (HIL-1679)

The node-local row `hilosProtectedModeRuntime` carries four live fields:
`diagnosticsNodeId`, `stoppedAgentCount`, `preservedAgentTypes` and
`agentStartGateClosed`. They are this node's hold. They are not a sum across
the cluster and not a history of agents that were stopped earlier.

`stoppedAgentCount` is the distinct agents in the stopped set and in the
resume queue the walk has not asked to start yet. A start already asked for
has left that count. A refreeze inherits a requested replay still awaiting its
old stop report or last writes into the stopped set, so it counts again even
if the wait ends before preparation. The next replay request reduces the count
in the same way as before; a request is not proof of a new start and never
releases the old stop barrier early. Agents still only in the stop queue are
running, so they are not in it.

`preservedAgentTypes` is the one list both the start gate and the stop walk
already pass. Today it contains `HILOS_MAIL` and `HILOS_STATUS`. The initiator is
spared because the row names it, and the list does not contain it.

`agentStartGateClosed` is the same phase verdict the inspect snapshot reports
once the row is mounted: closed unless the phase is `inactive` or `verifying`.
In the verification window the gate is open. Until the master has published,
the four fields stay null. That null is not a count of zero and not a gate
reading false.

The master writes the tuple from `publishProtectedModeAgentDiagnostics()` on
the pass immediately after `advanceProtectedModeRoster()`, and only when the
tuple changed, through the item action `updateAgentDiagnostics()`. The freeze
file does not hold these fields as truth: `restoreFromDisk()` sets all four
to null.

The Maintenance frame carries the same four fields, the initiator, `activatedAt`
and `progressAt` as ISO-8601 UTC, and `isInitiator` filled in on each delivery
from `belongsToInitiator()`. The frame carries no session hash and no code.
The reader that asks the row for this hold is named in the table below.

## The Nodes Read Side

The framework-owned [Nodes page](../../../framework/backend/Pages/Maintenance/AbstractHilosMaintenanceNodesPage.php),
`hilos_maintenance_nodes` at `/hilos/maintenance/nodes`, shares Maintenance's
head and tabs. Its applicability follows the installed cluster mode: without
`Hilos::$cluster->isEnabled()`, a direct page subscription is refused as not
found. A table query on a standalone installation follows the ordinary
`table_window_refused` path; it is not a page 404 response. All six demo
backends register the page and table. The Vue mounts are in chat and
binance-btc-tracker, the React mounts in tasks and ecommerce-shop and the Angular
mounts in polls and online-testing. The [core table reader](../../../framework/frontend/core/src/admin/maintenance/hilosMaintenanceNodes.ts)
owns the presentation and copy; the [Vue page](../../../framework/frontend/vue/src/admin/maintenance/HilosMaintenanceNodesPage.vue)
and [Angular page](../../../framework/frontend/angular/src/admin/maintenance/HilosMaintenanceNodesPage.ts)
draw it with the standard viewport and cards, and the [React page](../../../framework/frontend/react/src/admin/maintenance/HilosMaintenanceNodesPage.tsx)
draws the same facts through the standard viewport table. Nodes adds no payload to the
Maintenance Overview.

One read-only [HilosMaintenanceNodesTable](../../../framework/backend/Tables/ProtectedMode/HilosMaintenanceNodesTable.php)
uses table key `hilosMaintenanceNodes`, slot `node`, and row key `nodeId`. Its
window is 25 rows, initially ordered by `nodeId` ascending; `nodeId` is its only
sortable field. The table has no actions, search, filters, or separate list.
Each row carries six `notPersonal` fields: `nodeId`, `phase` (nullable),
`quiesced` (nullable), `isLeader`, `isInitiator`, and `reportState` (`current`,
`missing`, or `silent`).

### Peer Reports And Projection

The read source runs in [PeerServer](../../../framework/backend/Cluster/Peer/PeerServer.php),
after that server's link and consensus pass, independently of protected-mode
agents and page subscribers. Each node, including a slave, reports its own
actual RT phase; absent local RT state is `null`. The full diagnostic snapshot
goes to every working master when it changes, when the working link set changes,
and every five seconds. The native writer resumes the same unnumbered JSON line
across dispatches. It shares the prepared roster when only the pending set changes
and reuses the whole encoded report for heartbeats. The
`peer_protected_mode_node_report` frame's
[PeerProtectedModeNodeReportDTO](../../../framework/backend/Cluster/Peer/DTO/PeerProtectedModeNodeReportDTO.php)
has required nullable `phase`, `term`, `quiesceNodeIds`, `pendingNodeIds`, and
`initiatorNodeId` keys. The node id comes from the authenticated peer link, not
from the frame.

Only an authenticated active [PeerLink](../../../framework/backend/Cluster/Peer/PeerLink.php)
supplies a report; candidate and replaced links do not. The inbox is private to
its `PeerServer` instance. A new working link starts without a cached report,
and closing the replaced link does not remove the report associated
with its successor. These snapshots use no database or file access, blocking
I/O, new agent, or second membership register. The
[PeerProtocol](../../../framework/backend/Cluster/Peer/PeerProtocol.php)
channel requires a matching version at handshake. The existing cluster
registry supplies membership, including offline and slave nodes; a rejected
foreign handshake does not add a row.

The [ProtectedModeNodesCollector](../../../framework/backend/ProtectedMode/ProtectedModeNodesCollector.php)
projects the registry membership together with participants from the recognized
leader's complete report for the inspected current term, then sorts by the
applied runtime name (falling back to node id) and breaks ties by id.
A lost link leaves the node `silent`; a linked node with no report or no phase
is `missing`; a reported phase is `current`. `isLeader` follows the recognized
leader and term. `isInitiator` comes from the authoritative leader report, not
from the browser's node. `quiesced` is `true` for a participant absent from the
leader's pending set, `false` for a pending participant, and `null` when the
current report cannot establish either fact. A direct verification window
leaves the leader out of the round it opened, so the leader's own row is `true`
once its own phase is `verifying` or `active`, as it would be as a participant
of a full freeze. A leader or term change clears the
cached round authority; replacing a node's working link clears that node's
cached report. The consensus transition revokes the round even when the same
leader and term return before the diagnostic tick. The last reported phase
survives that transition.

On a quiet tick the server checks the local roster identity and published
pending revision, the working routes and inbox revisions, the recognized
authority, the registry version, and the committed RT name source. The
applied projection also records weak identities for the exact runtime row
and the immutable root of the projected field. An unrelated RT write can
replace its lease while preserving that root. A reset, replacement, or
failed write leaves a projection to publish on the next pass. Periodic
wire reports reuse the local facts with the full roster.

The [cluster protected-mode coordinator](../../../framework/backend/ProtectedMode/ClusterProtectedMode.php)
keeps `quiesceNodeIds()` as the full selected roster separately from pending
nodes, through its
[ProtectedModeQuiesceRoster](../../../framework/backend/ProtectedMode/ProtectedModeQuiesceRoster.php)
interface; reset returns it to `null`. A full freeze selects self and the
leader's linked follower peers of both roles. A slave that connects while a
full-freeze barrier is still open is added to the actual roster and pending
set; a slave catching up after closure does not join that selection. A
direct verification window selects its linked peers without the leader itself.
Adopting an established freeze does not begin another collection, so its roster
is empty. The projection
uses the leader's actual round roster to interpret the pending set. A participant
that disconnects stays in the selection for that generation.

### Local Runtime And Browser Delivery

The local [ProtectedModeRuntime state](../../../framework/backend/Runtime/State/Item/ProtectedModeRuntime.php)
has `maintenanceNodes: ?list<Row>`, initially `null`. Only the local master
writes it through
[`updateMaintenanceNodes()`](../../../framework/backend/Runtime/View/Actions/Item/ProtectedModeRuntimeActions.php),
and only a changed projection syncs to that master's workers. `null` means
unpublished or unavailable; `[]` means a known empty set. Neither value invents
an inactive phase. The [freeze store](../../../framework/backend/ProtectedMode/ProtectedModeFreezeStore.php)
neither saves nor restores this projection; `restoreFromDisk()` resets it to
`null`. The neighboring four agent-diagnostic fields and seven watchdog fields
keep their existing meanings. The projection stays local to this node: it is
not copied across nodes with the freeze row or routed through the Daemon
node-agent chain, which a full freeze stops.

The `MultiRowViewportTable` declares the runtime item in `BROWSER.SOURCES` and
its row fields in `BROWSER.ROWS`. Its
[source-change builder](../../../framework/backend/Tables/ProtectedMode/HilosMaintenanceNodesTable.php)
compares `SourceChange.previous[maintenanceNodes]` with the current projection
and emits create, update, or delete mutations by node id. Changes to unrelated
singleton fields do not produce row deltas. There is no Nodes page publisher or
second publication cache: the initial `page_response`, standard table windows,
and table mutations carry the data.

A query before the first projection is published follows the existing refused
window and owed-window path. Once the source is available, the table can return
the complete window without a reload. For a successful empty mutation list from
this declared source, the existing owed-window catch-up runs before the empty
result returns; unrelated no-ops stay silent, a refused query keeps its debt,
and the existing flush set-aside limits that window to one full-answer attempt
per flush. The general source-change and owed-window behavior remains in
[Browser Source Fan-out](browser-source-fanout.md#coming-back-without-a-reload).

Each subscription and delivery still goes through the existing
[`BrowserContext`](../../../framework/backend/Core/Browser/Context/BrowserContext.php)
checks for ADMIN, view mode, and `locksOut`. The full
`activating`/`active` freeze still closes the application with its shared
placeholder and stops the page agent. The existing verification-window
admission, circle, and code rules remain in force. Nodes grants no access,
control, or change to ready, stop, start, or membership behavior.

## Reading The Runtime Row, And What Null Means

These places read the row without asking whether the mode is "active for this
project" — activation is not declarative, so there is nothing to ask:

| Reader | Question it asks |
|---|---|
| `DaemonManager::registerProtectedModeTruthSource()` | should this master own the row? |
| `WebSocketClient::protectedModeLocksOut()` | is this handshake frozen out? |
| `BrowserContext::protectedModeLocksOut()` | is this page subscription frozen out? |
| `DaemonProtectedModeExecutor::runtimeView()` | where do I write the phase? |
| `WorkerServer::protectedModeRefusesStart()` | may this agent start during a freeze? |
| `AbstractDeliveryChannelAgent::freezeSilencesDeliveries()` | must the durable deliveries go quiet? |
| `AnalyticsCollector::isHeld()` | must the collector record nothing and throw its batch away? |
| `AnalyticsJournalAgent::onStop()` | is this stop the freeze's, so the node's journal goes with its lost events counted? |
| `AnalyticsJournalAgent::step()` | must the journal stop [proving itself loaded](analytics.md#proven-progress-of-a-journal), since the database may be replaced? |
| `AbstractHilosMaintenancePage` / `AbstractHilosIndexAgent` | what state should the Maintenance section show and push after RT sync? |
| `HilosMaintenanceNodesTable` | what node reports and current round facts belong in this table window? |
| `WorkerServer::getProtectedModeAgentDiagnostics()` | what is this node holding stopped, which types stay running, and is the start gate closed? |

The two entries read the same row as their guard (`StandaloneProtectedMode` and
`ClusterProtectedMode`, each with its own `runtimeView()`).

**Null means "this process holds no runtime state", never "this project declined
the mode".** Write that meaning into any new reader's PHPDoc; the older wording
about projects opting out described a contract that no longer exists. The
executor keeps its null branch and its log line as defense in depth even though
the guards now refuse before reaching it.

## Anti-Patterns

```php
// Wrong: the mode is not a feature a project switches on.
enum HilosFeature: string
{
    case PROTECTED_MODE = 'protected_mode';
}
```

That case is banned in the `HilosFeature` docblock, and the reason is a real
defect (HIL-513): making the freeze declarative means a project can ship a
destructive operation with no freeze behind it.

```php
// Wrong: a CLI command reaching for the switch directly.
Hilos::$cluster->protectedMode()->requestEnable($data);
```

Send a command to the owning agent instead, and let it call
`requestProtectedModeEnable()`.

```php
// Wrong: an entry that stands inert when the row is missing.
if ($this->runtimeView() === null) {
    return; // silently, after ready was already promised
}
```

Refuse loudly and before any trace of entry, as above.

## Validation

- Binance cluster scenario 34 reads the first WebSocket welcome through the
  shared entry with `entry-welcome <master> [<token>] [<pass>]`. It verifies that
  the operator and a code holder are inside on every master while a stranger
  sees the stub on each, after the normal enter → leave → open drive (HIL-1305).

- `composer run test:framework:unit` — covers the entry guards
  (`ClusterProtectedModeTest`, `StandaloneProtectedModeTest`), initiator placement
  and peer-frame identity (`ProtectedModePeerFrameTest`), singleton initiator
  topology (`TopologyValidatorTest`), the unconditional
  mount (`ProtectedModeRuntimeMountTest`), the master-side snapshot
  (`ProtectedModeSnapshotTest`), the agent driver
  (`ProtectedModeTestDriverTest`), the four verdicts and the alarm's repetition
  (`ProtectedModeWatchdogTest`, `ProtectedModeAlertMailTest`), the slave-sync
  state machine, legacy adoption, stop/resume and database catch-up ordering,
  moving targets and deadlines (`ClusterProtectedModeTest`), sync
  frame validation and current connection guards (`ProtectedModePeerFrameTest`),
  the projection of the selected slave roster (`ProtectedModeNodesCollectorTest`) and
  the freeze left on disk (`ProtectedModeFreezeStoreTest`), the analytics collector told to
  forget by the round answer and not by the re-read on a new peer session
  (`WorkerManagerDbReHydrateAckTest`, `DaemonManagerDbReHydrateBarrierTest`),
  silent under the freeze with its stops handed over after it
  (`AnalyticsJournalOutboxTest`), the journal agent throwing the node's journal
  away when the freeze stops it (`AnalyticsJournalAgentTest`),
  the phases that silence the unstopped writers (`ProtectedModeContractTest`), and
  the mail pool dropping and refusing its durable deliveries while its raw half
  keeps sending (`MailDeliveryChannelAgentTest`).
- The Maintenance watchdog presentation is covered by the Vue, React and Angular
  `HilosMaintenanceWatchdogAlert` and `HilosMaintenancePage` unit tests
  (`framework/frontend/vue/src/admin/maintenance/`,
  `framework/frontend/react/test/`, `framework/frontend/angular/test/`); Overview
  e2e checks in `demo/binance-btc-tracker/tests/e2e/tests/`
  (`protected-mode.spec.ts`, `a11y.spec.ts`), in
  `demo/roblox-game-server/tests/e2e/tests/maintenance-restore.spec.ts`, in
  `demo/ecommerce-shop/tests/e2e/tests/protected-mode.spec.ts` and in
  `demo/online-testing/tests/e2e/tests/maintenance.spec.ts` use
  `expectMaintenanceWatchdogThresholds()` from `framework/frontend/e2e/maintenance.ts`;
  the cluster browser check is in
  `demo/roblox-game-server/tests/e2e/cluster/live/protected-mode.spec.ts`.
- `composer run test:framework:integration` — covers the carry-over across a real
  database swap (`SessionCarrierIntegrationTest`, `SessionsActionsCarryOverTest`)
  and the analytics collector held by the freeze, forgetting the swapped schema,
  and its worker's sessions coming back by their descriptions
  (`AnalyticsDatabaseSwapIntegrationTest`, under `activating` and `active`).
- `demo/chat` integration `MailPoolFreezeIntegrationTest` — a mail delivery in
  flight when the freeze begins is cut and its row written no more.
- `demo/binance-btc-tracker` e2e `protected-mode.spec.ts` — drives the mode from a
  browser: enter, the live window showing the stub with the operation the caller
  named, leave, the window working again, and the verifier circle walking in on
  the tab it had open. It freezes the whole node, so its teardown lifts
  unconditionally; the runner is serialized (`CI=1`). It also covers Maintenance
  Overview and Circle navigation by direct address, reload, Back and Forward; the
  shared Hilos › Maintenance head, one h1 and the current tab; the table on Circle
  and no circle/table-controller traffic on Overview; and the live window,
  admission, view mode and cleanup. `demo/roblox-game-server`'s `backup.spec.ts`
  keeps its pointer on Overview and then selects the Circle tab. The Circle view
  is built in all three SDKs.
  The manual window runs as one scenario in each kit's `protected-mode.spec.ts`
  (binance-btc-tracker Vue, ecommerce-shop React, online-testing Angular), with
  checks in `framework/frontend/e2e/maintenance.ts`; those helpers use Overview.
  Only binance-btc-tracker runs the console entry, one code for two browsers and
  every page reloading itself. The teardown turns a manual window off too: the
  test open refuses one.
- `demo/online-testing` e2e `maintenance.spec.ts` — walks the Angular section as an
  administrator: Overview shows the watchdog thresholds against the frame that
  carried them; the keyboard-pressed Circle tab, Back, Forward, F5 and a direct
  address reach Circle and Words through the ordinary page subscription, each
  with the shared head and only the rendered tab current; Words draws the
  registry rows the page's own `page_response` carried; and a verifier taken out
  in a second tab leaves the table and locks the removal dialog open over its
  row. Nodes is out of it: this stand is a single node. The same demo's
  `protected-mode.spec.ts` empties the circle on Circle and runs the manual window
  from Overview, and `admin-view-mode.spec.ts` walks Circle and Words under the
  viewer strip.
- `demo/binance-btc-tracker` cluster scenarios 23 and 25 use `ALL_NODES` for the
  live freeze rounds. Scenario 23 checks the single verifier circle on every
  node. Scenario 25 places the `BackupAgent` initiator on a slave, checks ready
  after all selected nodes stop ordinary agents, resumes them for the window,
  and verifies the production `protected-mode:close` stops them again before
  lift. It observes actual worker stop and resume across both slaves while
  preserving the initiator, mail pool and Status publisher. It is a freeze-driver
  scenario, not a restore. This is the live cluster carrier for the all-role
  cycle; it does not establish the same live proof on ecommerce-shop or
  online-testing.
- `demo/binance-btc-tracker` cluster scenario 38 uses `ALL_NODES` for direct
  maintenance: it enables from a follower master, mints a pass from a slave and
  disables from another follower master. It verifies `verifying` with no
  stopped agents and an open start gate, one pass on every node, then `inactive`
  with no passes. The test places Status on a slave, advances publication with
  `test:status:heartbeat:now`, and reads `/status-data/status.json` through the
  shared HTTP entry (`entry_json()` in `framework/docker/cluster/control.py`):
  component states become `maintenance` under the window and return to their
  baseline after lift (Operational on the healthy carrier).
  Legacy adoption, missed-barrier detection, slave reconnect catch-up, timeout
  and deduplication behavior have profile unit coverage. This slice adds no
  real restore on a cluster stand and no new live scenario for leader failure
  or peer link loss.
- `demo/roblox-game-server` cluster/live `protected-mode.spec.ts` — keeps its
  existing assertions and parked F-016 cases; circle setup and cleanup use the
  Circle address and return to Overview before manual or document marks. Scenario
  38 is the active manual cluster check; F-016 remains parked and unverified.
- `demo/roblox-game-server` e2e `maintenance-restore.spec.ts` — drives a real
  backup confirmed by its typed id. The freeze is the backup agent's, not
  `e2e-freeze`. Teardown lifts with `protected-mode:open` and repeats while the
  close still holds the operator slot. The test driver's open does not lift a
  freeze that agent started.
- `demo/roblox-game-server` e2e `maintenance-words.spec.ts` — displays the project's
  protected-mode stub registry on the Words tab. Its shared check reads the first
  Words `page_response` after a delivery-log bookmark, compares its rows with the
  table, and verifies the table has no search, filters, actions, selection or row
  controls. The spec verifies `manual_maintenance` copy and `rowMessage` fallback for
  the default stub, direct address entry, reload, and tab returns to Circle and
  Overview.
- `demo/ecommerce-shop` e2e `maintenance.spec.ts` and `demo/tasks` e2e `a11y.spec.ts` —
  walk the React Overview, Circle and Words by link, keyboard, history, reload and typed
  address, checking the page on screen with `expectMaintenancePageCurrent()`; the shop
  spec also reads Words with `expectMaintenanceWords()`. The shop's
  `protected-mode.spec.ts` runs the manual window and reads the thresholds on Overview.
