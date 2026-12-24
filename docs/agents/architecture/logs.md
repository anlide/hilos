# Logs (The Node Owns Its Files)

Read this before touching the log directory of a node from code, adding a link to
the chain that carries a node's log index to a screen, adding or reading a log
setting, changing what happens to an archived batch, or adding to or taking away
from what a container prints to `docker logs`.

The logs feature is the part of the framework that measures, shows, rotates and
carries off the files every Hilos process writes. Its machinery is
`framework/backend/Log/`; the three agents that do the work are `LogStoreAgent`
(`hilos_log_store`, one per node), `LogCarrierAgent` (`hilos_log_carrier`, one
per node, which moves a rotated batch out of the staging directory and into the
archive) and `LogAggregatorAgent` (`hilos_log_aggregator`, one per cluster), and
the page agent a project extends is `AbstractHilosLogsAgent` (`hilos_logs`). The
feature is switched on by `HilosFeature::LOGS`, which requires the overview,
keys, workers, rotations and viewer pages and all four agents together, so an
operator never lands on a dead link inside it.

The document holds what the code does not put in one place: who may open the
directory, how a picture of it travels to a screen without anybody else opening
it, what leaves the archive and on whose word, and where the numbers that govern
all this come from. What each class does is documented on the class.

## Core Rule

A node's log directory has exactly one owner, and that owner runs on that node:
`LogStoreAgent`, declared `AgentScope::NODE` and hosted in a monopolistic worker.
Every read of a file in the directory, every rotation, every deletion and every
marker goes through it, addressed by node id. Nothing else opens the directory —
not the cluster aggregator, not a page, not a table, not a test driver on some
other node. Code that needs a file from another node asks that node's owner by
signal; it never asks for the path.

There is exactly one other process with its hands in the directory, and it is on
the same node: `LogCarrierAgent` moves batches from `staging/` into the archive
(HIL-870, below). It touches nothing else — no live file, no marker, no batch the
owner has not already put there — and answers no question about any of it.

## One Daemon Per Log Directory (HIL-1083)

A log directory belongs to one daemon, and two daemons never share one.
Environments of the same project — local, dev, test, prod — are the usual way a
machine gets a second daemon; they are not the only way. Six nodes of one
clustered environment have six directories. The owner is the pair (environment,
node).

The cost of a shared directory is three facts. The directory holds
`protected-mode.state.json`, which the daemon reads on start before any server
binds, and `placement-mode.state.json`, the node's
[placement mode](daemon-lifecycle.md#r4-operations), which a clustered daemon
reads before its peer port opens. Either can refuse that start: a shared
directory means one environment's freeze or block comes up in another. Live
stream names (`daemon.log`,
`daemon-error.log`, `worker-<type>-<n>.log`, `agent-<id>.log`) do not carry the
environment, so two daemons write the same files. Rotation, staging and the
archive walk the directory as a whole: one environment's carrier takes the
other's batches.

The directory holds one more file of the node's own:
`.hilos-admin-view-mode-latch.json`, the half of the admin view mode latch a
production node writes when it starts with the mode off (HIL-1249). It is not
`*.log`, so no walk, count or rotation sees it. Delete it only on purpose, to
lift the latch: the next start writes it back from the row in the database
unless that row is deleted too ([admin-view-mode.md](admin-view-mode.md),
*The Switch And Its Prod Latch*).

Inside the container the path is always the same
(`DAEMON_LOG_FILE=/var/log/hilos/daemon.log`), so only the compose mount can
separate directories, and a marker in the directory is what guarantees it. The
file is `.hilos-log-root-owner.json`. Deleting it is the only lawful way to hand
the directory to another environment; there is no switch that turns the claim
off. `LogRootOwnershipGuard::claimLogRoot()` publishes the marker and refuses a
foreign or unreadable one, and under docker the container watchdog asks it
**first** — from `DockerApplication::run()`, before the startup rotation, before
it takes its own error address, before the daemon's raw output pair is opened,
and creating the directory if it is not there yet. A foreign or unreadable
marker stops the container with an error: the refusal is one line in
`docker logs` and nowhere else, and the directory is left exactly as it was
found — no batch in `staging/`, no line in `daemon-error.log`, no raw pair. With
`restart: unless-stopped` docker retries on its own, every attempt refuses
before touching the directory, and the node comes up by itself once the marker
is deleted.

The daemon cannot be the first to ask under docker: its stdout/stderr there is
the raw pair inside the very directory it would be turned away from, and by the
time it refused, the watchdog had already rotated that directory and written
into it (HIL-1130). The daemon still claims at its own start, before
`Logger::setLogFile()` — under the watchdog that refreshes the same pair, and
for a daemon run without one it is the only claim, which lands in its terminal
or in `docker logs`.

## The Node Agent Owns The Directory, Not The Lines (HIL-753)

The ownership is of the **directory**. The lines reach their files without the
owner, through `Logger` — `daemon.log` and `daemon-error.log`, written by the
master itself; `worker-regular-<n>.log` and `worker-monopolistic-<n>.log`, each
with an `.error.log` twin for the worker's stderr, written by the **master** out
of the pipes a worker's `Logger` echoes into (`WorkerServer::saveWorkerOutput()`,
once a second and when the worker dies); `agent-<id>.log` and its `.error.log`
twin, cut out of the same pipes by the agent marker (`Logger::AGENT_LOG_MARKER`)
and named by the agent's id, not its type. The level the marker carries as a
field of its own is written into `agent-<id>.log` between the stamp and the
text — `[stamp] [WARNING] text`, the form `Logger` writes when it shows the level
— so a reader tells an agent's warning from its info; the `.error.log` twin
keeps the bare `[stamp] text` of every error stream (HIL-868).
The line reader does not look for a level prefix in an error stream: it classifies
every line as `ERROR`, stamped or unstamped, because only failures are written
there. Which files are error streams is the filename answer from
`LogStoreReader::isErrorStream()`, shared with the recent-failures reader, so
existing live and archived files read correctly without being rewritten
(HIL-1025).
The worker's own PHP error, exception and shutdown handlers write through the
same `Logger::error()` as the master's, so their line is stamped in the worker's
`.error.log`, with an `ERROR:` twin in its ordinary stream (HIL-1149).

A line written through `Logger::logAgent*()` by code that runs IN the master (the
protected-mode watchdog, its alert notifier, the agent manager's stop-hook
rescue) is filed straight into `agent-<id>.log` and its `.error.log` twin by the
same `Logger` call (`AgentLogStream`, HIL-1017), because the master has no reader
over its own output; the marker is for the pipe alone, and it never appears in a
file. One of these ids belongs to no live agent — `protected-mode-watchdog` —
and that is deliberate: the reader classifies a stream by its filename prefix and
asks no registry of agents.
Such a line no longer reaches `daemon.log` or `daemon-error.log`, which is where
an operator would have grepped for it until this leaf.

Where each of these streams lands, and what lands beside them past the `Logger`,
was measured by HIL-872: its records are the table in
[`scripts/log-streams.php`](../../../scripts/log-streams.php), and the streams it
names are the ones this document describes.
A worker's last words after the master's death are in none of these files — the
master is the writer of `worker-*.log`, so nothing survives it — and the question
"did the workers exit by themselves?" is answered by the watchdog's orphan-scan
line on the next start, in the container log (and the line only exists on a container
start: outside docker nothing calls the sweep at all).
Routing a line through the owner is forbidden: it would turn logging in the
whole framework upside down, put an agent on the path of every message of every
process, and buy nothing, because the owner measures files and does not care who
writes them.

The registry entry is three keys, and the third is the whole point:

```php
LogStoreAgent::AGENT_TYPE => [
    AgentRegistryKey::WORKER => LogStoreAgent::class,
    AgentRegistryKey::DAEMON => LogStoreAgentDaemon::class,
    AgentRegistryKey::SCOPE => AgentScope::NODE,
],
```

`AgentScope::NODE` is one replica per node, started by
`WorkerServer::onInitialWorkersReady()` once that node's workers are up (see
[../agent-system/adding-agent.md](../agent-system/adding-agent.md)). The daemon
proxy asks for a monopolistic worker, because a directory walk is blocking file
I/O and a node needs exactly one reader of its own directory
([../agent-system/monopolistic-agent.md](../agent-system/monopolistic-agent.md)).
That worker is taken for the life of the node — HIL-753 found out what that costs
by an e2e run in which every page sat in `loading` because the fifteenth
monopolistic agent had no worker to go to. The pool now grows under an agent that
finds none free (HIL-998), so the project no longer leaves room for it by hand, but
the cost stays: the carrier below is a second such agent on the same node, so the
feature costs **two** monopolistic workers, not one.

What the owner holds is a `NodeLogIndex` in its own memory, rebuilt by walks:

- a **live walk** of the log root every five seconds
  (`LogStoreReader::readLiveFiles()`), laid over the batches as the last full
  walk saw them — it reads the root alone and no batch subtree;
- a **full walk** of root, staging and archive every minute
  (`LogStoreReader::read()`), the only kind that feeds the day windows;
- a full walk **out of turn** when a live key vanished or shrank — rotation has
  just renamed it into a batch whole, and until the two batch subtrees are re-read
  the index would deny the batch exists — or when the last full walk failed, so
  recovery is seconds rather than a minute.

The walk classifies a file by name and only by name: the daemon's own streams by
exact basename taken from `DAEMON_LOG_FILE` and `DAEMON_ERROR_LOG_FILE` (each with
its raw twin, see rotation below), then the `worker-monopolistic-`, `worker-`
and `agent-` prefixes in that order. The daemon names are tested first, and a
catch-all "any other `*.log` is the daemon" is forbidden: it would swallow every
stray file in the directory. Files that are not logs — the protected-mode freeze
file, a takeout marker — are not counted and not weighed anywhere.

How much a key grew over the last day is measured continuously, whether or not
anybody is looking (`LogGrowthWindow`): a monotonic counter fed by the key's total
weight, live file plus every batch of it, so a rotation or a cleaned-away batch
contributes zero rather than a negative number. Before a day has passed the
figure is `null` and the column shows a dash. When the store goes unreadable the
series is broken on purpose: what was written while nobody could read the
directory is not measurable afterwards, and carrying the counter across the gap
would report it as last day's growth.

The index also carries the one fact about a node's store that no other machine
can work out — the absolute log root (`logDirectory`). A page worker holding the
cluster picture knows its own root and nobody else's, so the address an operator
is told to copy from comes from the node that measured it, never from the
settings of whoever draws the screen.

The owner is deliberately quiet. It writes into the very directory it measures,
so only a **change** of availability reaches the log at all — one line per
crossing — and keys and batches coming and going are `DEBUG`, visible under
investigation and nowhere else. A line per walk would be the biggest thing in
the index.

## The Container Log Is A Glance, Not The Record (HIL-872)

`docker logs` of a node carries the **watchdog's voice and the details of a
daemon crash, and nothing else**. The watchdog (`docker.php`, PID 1) configures
only its error-log address and never calls `Logger::setLogFile()`, so its whole
feed is echoed to the container's stdout; the daemon (`daemon.php`, its child)
sets both addresses and echoes nothing, and what PHP prints past the `Logger` —
a fatal, a warning nobody caught — goes to the raw pair beside the daemon's
files, not to the container. The owner decided it this way on 12.09.2026, in
these words: the container log is where you look for a **quick assessment** of
the situation; for a deep one there are the full log files. So how complete
`docker logs` is — "minimal, within reason". Completeness lives in the log
directory of the node, which the Logs section reads.

- Do not add a stream to the container log — not the master's journal, not a
  worker's, not an agent's, not the daemon's raw output. A proposal to make
  `docker logs` complete is a proposal to reopen this decision, and it needs a
  reason the owner did not already weigh.
- Do not silence the watchdog there either: every line it writes through
  `Logger` belongs in the container log, its complaint about a file the start
  rotation could not move included.
- A daemon that died leaves its reason in the container log: on the first failure
  and not only once the run of failures reaches `DAEMON_FAILED_START_THRESHOLD`,
  quoting only what THIS daemon run printed across up to three streams in fixed
  order (`daemon-error.log`, `daemon-raw.log`, `daemon-error-raw.log`) within a
  shared 2000-byte budget divided equally between non-empty chunks. Quoting the
  node error log excerpt at crash time is the single owner-approved exception
  (14.09.2026) to the rule above against adding the master's journal as a stream.
- What the watchdog does about a crash beyond that line — the sweep, the
  restart interval, the escalation and its letter — is
  [daemon-lifecycle.md](daemon-lifecycle.md), "Container watchdog and crash
  recovery".

## The Circulation: Node Index, Cluster Picture, Page Portion (HIL-754, HIL-755, HIL-756)

Three layers, three holders, and each layer is a whole copy handed on, never a
difference:

```
LogStoreAgent (per node)          NodeLogIndex, in memory
    │  logs_node_index_report     the whole index, unasked, on the node's tick
    ▼
LogAggregatorAgent (per cluster)  ClusterLogIndex, in memory: one slot per node
    │  logs_cluster_index_portion  whole slots — a snapshot, then changed slots
    ▼
AbstractHilosLogsAgent (page)     ClusterLogIndexMirror, static in the worker
    │  page signals / table windows
    ▼
the six pages of the section
```

**Node to aggregator.** Every node sends its index whole
(`NodeLogIndexSignalData`), on its own tick, and nobody asks for it. A frame is
due when the walk found something to report and `logs.index.push_interval_ms`
has elapsed since the last one; failing that, one frame a minute goes out with
nothing new to say — not as a sign of life, which cluster membership answers,
but so that an aggregator restarted or moved by policy rebuilds its picture of a
quiet system instead of waiting for the next thing to happen. Nothing is
awaited and nothing is retried: the frame is the whole index, so a lost one
costs nothing the next does not repair, and while the aggregator is unplaced or
moving the signal is dropped, which is the same case seen from the other end.
The "changed since last frame" flag accumulates across walks rather than being
read off the latest one, because the walk that happens to be latest when a
frame is due is usually the one that found nothing.

**The aggregator.** One instance for the whole cluster — the default
`AgentScope::CLUSTER` — placed by `AgentPlacement::POLICY` rather than pinned to
the leader, so it survives a re-election instead of dying with the term; not
monopolistic, because it does no blocking work and a monopolistic worker holds a
single agent. It starts with an empty picture and touches nothing else: no
reader, no path, no first walk, and its **only** source of data is the frame
(`applyNodeIndex()`). A node's own index arrives the same way whether that node
is the one hosting the aggregator or not — one behavior, no "is this me"
branch. A frame **replaces** that node's slot; nothing is merged and no
timestamp is compared, because a node's frames travel one link of the mesh that
does not reorder them, while dropping a frame as "older" would stick forever the
first time a node's clock was wound back. Streams are counted per (key, node)
pair and never folded by name: the same `worker-regular-1.log` on two nodes is
two files, rotated and carried off apart.

**Which nodes exist is not the aggregator's to say.** A node is in the picture
because it reported, and the last frame always arrived before the machine fell
over — so liveness cannot be read off the frames. The aggregator keeps no
silence clock; it reads cluster membership out of `HilosClusterNode` (declared
in `READS_RT` on the class, so the worker holds the copy before the first frame
can arrive) at the moment it hands the picture over, and a node the register no
longer sees keeps its slot and its figures with `online` false. Its files are
still on a disk somewhere; saying so is the view's whole job. A second answer
to "which nodes are there" here would be a second truth beside the master's
register.

**Aggregator to section.** The subscription is a claim of interest
(`logs_index_watch`) carrying one number — how many connections are watching any
page of the section — repeated on the page agent's own tick. A non-zero count
opens the subscription and renews its lease. Until the mirror receives its first
full snapshot, the page agent repeats that claim every second, even if an early
portion already supplied a partial picture. A full snapshot, including an empty
one, switches the interval to thirty seconds. The lease expires after ninety
seconds. A change in viewer count bypasses either interval; zero cancels at
once, because a subscriber whose last viewer just closed the tab must stop
costing frames immediately. There is no subscribe/unsubscribe pair to keep in
step and no farewell to lose: a subscriber whose process died is forgotten when
the lease runs out, and an aggregator restarted or moved is repaired by the next
claim. Every positive claim is answered on the spot with the whole picture, even
from an already registered source: a lost first answer must be recoverable by
repeating the claim. A lost claim is recovered the same way. These snapshots
bypass the coalescing window, including the ordinary thirty-second keepalive's
snapshot. Between claims only slots that changed travel, coalesced over half a
second. **Nothing goes up while nobody is watching:** a cluster with no
administrator looking at it costs one frame per node per interval and not a byte
more.

**The mirror.** `ClusterLogIndexMirror` is static in the page worker: the
picture belongs to the process and outlives any one page dispatch, and every
page of the section reads the same copy. A snapshot frame replaces it, a portion
is laid over it slot by slot — which is why the frame carries that flag, since a
portion missing a slot and a snapshot missing one look the same on the wire.
The mirror distinguishes three states the screens must draw differently: no
picture has arrived yet (`known()` false), the aggregator answered and had no
node to report (an empty picture), and a node that reported an unreadable store.
None of them is zero. An early portion is visible but leaves `hasFullSnapshot()`
false: only a frame with `snapshot=true` establishes that every slot was supplied.
Both the picture and this flag outlive the last viewer, so the next one sees the
last known figures at once and the fresh ones a moment later. Both are reset by
`forgetPicture()` when the page agent stops, so a restarted agent does not serve
the picture of its previous life. The page agent writes one warning after thirty
seconds of waiting for a first full snapshot, including when a partial picture is
already visible. A full snapshot or zero viewers resets that warning's clock.

This is a known exception to
[work-in-portions.md, Part Or Whole](../signals/work-in-portions.md#part-or-whole).

**The pages.** The page agent (`hilos_logs`) is a surface a project implements
by extending `AbstractHilosLogsAgent` with an empty subclass, and it is a
separate agent from the aggregator on purpose: where the picture **comes from**
must not be the same object as what **shows** it, and nothing above the
aggregator ever talks to a node-local owner. The overview header keeps the full
`nodes[]` list for its summary, forecast and takeout banner. Vue, React and
Angular read the page-scoped **By node** window. It is the fourth ordinary
viewport table, alongside keys, workers and rotations. The first window arrives
in `page_response.windows`, and
later viewport requests use `table_viewport` and `table_window`. When the
overview fingerprint changes, the page agent re-sends each subscriber's
existing node window at its current position. Header rows and table rows are
projections of the same `ClusterLogIndexMirror` picture, so this table adds no
state or owner. Windows are re-sent whole rather than patched: table deltas
require a `SourceChange`, which the mirror does not produce
([browser-source-fanout.md](browser-source-fanout.md)). The table follows the
existing partial first snapshot behavior. Every subscribe to any page of the
section also counts the connection as a viewer of the **section**; without that
the aggregator would send nothing and the screens would be empty forever rather
than merely new. Viewers are reconciled against the connection roster on the
agent's tick: only a connection that this worker's roster carried and then lost
is removed (HIL-1232). Absence alone cannot disqualify a viewer on another node.
Unsubscribe and connection-close signals release those viewers; By node adds no
separate viewer list or update channel.

The six pages are `hilos_logs`, `hilos_logs_keys`, `hilos_logs_workers`,
`hilos_logs_rotations`, `hilos_logs_view` and `hilos_logs_settings`. Their
headless page modules in `@hilos/core` are `admin/logs/hilosLogsOverview.ts`,
`hilosLogKeys.ts`, `hilosLogWorkers.ts`, `hilosLogRotations.ts`,
`hilosLogViewer.ts` and `hilosLogSettings.ts`. The overview module continues
to manage its header and summary; the additional
`admin/logs/hilosLogNodes.ts` factory supplies the ordinary By node table
window. Vue, React and Angular use both modules on this page. Each per-framework
view renders through the headless module or modules it needs and nothing else.
How those modules and views are laid out is not this document's: see
[../frontend/page-module-structure.md](../frontend/page-module-structure.md) and
[../frontend/multiframework-core.md](../frontend/multiframework-core.md).

## Reading And Following One File Through Its Owner (HIL-757, HIL-389)

The browser never names a path. It names a file **structurally** — a source
(`live` or `batch`), a batch stamp, and a stream basename — and the one place
that turns those into a path under the log root is the owner
(`LogStoreAgent::relativePath()`), with `LogLineReader` refusing anything that
resolves outside the root. So the file system is not addressable from the wire,
and the archive layout is known in exactly one process.

A read goes the long way round, and the page steps out of its own action:

```
browser: logs_read_lines(nodeId, source, batchTimestamp, stream, cursor + fileId | anchorAtMs, level, substring)
  → AbstractHilosLogsViewPage::onAction()   checks the node still exists, DEFERS its ack
  → logs_agent_read_lines                   NODE_FIELD = nodeId → forwarded over the peer channel
  → LogStoreAgent::handleReadLines()        reads the page, acks the browser's socket directly
```

`AgentSignalConfigKey::NODE_FIELD` on the owner's `AGENT_SIGNALS` is what makes
a per-node replica addressable ([../signals/routing.md](../signals/routing.md),
node-addressed agent signals): an id naming another node becomes a delivery over
the peer channel; the effective local ID names the local replica, including on a
standalone installation. Old viewer bookmarks containing `-` resolve to that ID
when the standalone catalog arrives. The physical log directory and old batches
keep their existing paths. The owner is the last step of somebody else's action,
so the frame carries the accept key, the action name and the request id, and
the owner answers the browser itself — over a socket that another node may be
holding. The whole read is guarded for that reason: a failure that only reached
the log would leave the browser waiting out its own timeout with the reason
recorded where the person waiting cannot see it. An unreadable file is not such
a failure — a missing file, a batch carried off, a refused path all come back as
a successful page with `readable` false, the way the whole index answers.

An explicit viewer address keeps its node, source and stream when the named
file is absent from the latest catalog. Once that read completes, an unreadable
fully named choice is shown as missing even if the catalog is empty; a partial
address with only a node and source waits for the operator to choose a stream.
The stream and batch selectors retain an explicitly chosen name as unavailable
when it disappears, without claiming that the file still exists. A missing
live choice stays live; the viewer never substitutes an archive, and a follow
the operator turned off stays off.

When a missing live choice has a known archive, the viewer offers a separate
*Open latest batch* link. It uses the newest batch listed for that stream and
that same available node, and clears the live anchor. The link appears only
when that matching batch is known; following it is an explicit navigation, so
the live address remains unchanged until chosen. Returning from a batch to
live on the same node keeps the stream name even when its live file is absent.
Other nodes or batches keep the name only when that destination offers it. A
vanished selected batch remains an unavailable choice rather than silently
changing the address.

An ordinary read runs backwards: the first page and the *Earlier* button are
the same tail query with and without a cursor. The one forward read is a read
opened on an **anchor** (HIL-868) — the unix milliseconds of an entry, which is
what a row of the recent-failures panel puts into the viewer address. The owner
finds the line that entry was written on (`LogLineReader::locate()`, searching
back at most 8 MiB and claiming a place only where an earlier line or an exact
stamp proves it), reads forward from it, and hands back the anchor's own offset
as the cursor, so *Earlier* works on that page unchanged. An anchor it cannot
find — the rotation took the file, the entry is beyond the search, the moment is
newer than the file — answers with the ordinary tail and `anchorFound` false.
The anchor is a time and not a byte offset because an offset stops meaning
anything at the next rotation, and a cursor and an anchor never travel together:
one continues a page, the other starts one.

A cursor into the live file travels with the label of the file it was measured
in (HIL-2566). Every reply — the first page, an anchored page, the start of a
follow — carries `fileId`, `"<dev>:<ino>"` taken by `fstat` from the same
opening the page was read through, and *Earlier* sends it back beside the
cursor; to the browser it is opaque. Rotation moves the file away and a new one
takes its name, so without the label an offset counted in the old file would be
read in the new one and its lines would stand above the feed as older ones. An
owner that finds another file under the name reads nothing and answers with an
empty page marked `rotated`; the viewer puts a note at the top of the feed,
where the older lines would have gone, saying they moved to a batch, and
*Earlier* goes out. A `rotated` follow frame turns *Earlier* out as well, since
the cursor the viewer holds was counted in the file that has just gone. A live
read with a cursor and no label, or a label without a cursor, is refused, so a
viewer that lost the label is told so and never shown another file's lines. A
batch read drops the label: a batch is final, and one carried to another volume
gets a new inode while its offsets stay right. The label is fooled only when
the old file's inode is reused after the file is deleted. With the archive on
the same volume the batch holds that inode until retention removes it. With the
archive on another volume the carrier deletes each staged file as soon as it is
copied, so a tab that reads nothing through a second rotation can already meet
it, or through one if nothing was written under the name until that deletion.
The default schedule rotates daily and every start rotates too, so two restarts
put two rotations minutes apart. Following is a different mechanism:

Each returned line, in a read reply, the first follow page and an appended frame,
has `{time, text, level, isContinuation}`. `time` is the file's local stamp without
brackets, or null for an unstamped line; `text` starts after the stamp and level
prefix, or is the whole unstamped line. `LogLineReader` alone decides those
boundaries. Under the admin view mode the page forwards `hideText` to the owner;
the owner sends the hidden mark in `text` and leaves time, level and continuation
visible. The page removes a viewer's substring before forwarding it, since a
search result would reveal something about hidden text (HIL-1257).

A line counts once it ends with a newline (HIL-2564). The tail of a live file
that has none yet is still being written and is not returned — not by a read,
not by the first follow page, not by the recent-failures panel — and comes
whole once its newline arrives. A batch file is final, so a backward read
returns its tail without a newline as its last line. The fragment a crashed
daemon left in its live raw stream shows only when the next daemon appends a
line with a newline there, as one glued line; the crashed daemon's last words
are quoted by the watchdog's own entry.

Before it renames the live files, the owner takes each file a viewer follows in
hand — an open descriptor — and lets go of the ones the rotation did not move
(HIL-2565). The viewer reads its rotated file to its end through that
descriptor, whatever the batch carrier does with the batch meanwhile: in the
usual portions, with a backlog past 1 MiB jumped over by the same rule as a
live one. Only then comes the `rotated` frame, and the new file is read from
its start. The first read of the rotated file leaves out a tail without a
newline, since a write that caught the rename may still be finishing it; the
reads after it hand that tail out as the file's last line. A rotation that
catches a viewer still reading a rotated file gives it no second one: the file
in between is never shown to that viewer, it is in the batch.

Whole lines, each once, are promised for the files the framework writes and the
log owner rotates. A file changed from outside is noticed only once it is
shorter than the viewer's position: reading then restarts at its start.

- `logs_follow_start` is one action, not two, because "show me the end, now
  follow it" as two calls would lose whatever was written between them. The
  first page itself says where its last whole line ends, and the follow
  continues from there: one opening of the file, so nothing is skipped and
  nothing is sent twice. A file that is not there yet is followed from its
  start.
- Once a second the owner reads what each followed file gained and sends the one
  thing that happened as a `logs_lines_appended` frame — lines appended, the
  file the owner rotated read to its end, then reading restarted at the start
  of the new one, the viewer so far behind that the owner jumped to the start
  of the last line within the last 1 MiB and says exactly how much it skipped,
  or the follow ended on the owner's side. A line longer than 1 MiB that is still being
  written keeps the follow silent until its newline. A file that has not grown
  sends nothing: silence under a level filter is the right answer, not a fault.
  Every frame is stamped with the request id of the start, so a viewer that has
  since switched stream or node drops the frames of the follow it left behind.
- The frame goes **straight to the socket**, not back through the page: the page
  has nothing to add, and the browser may be attached to a different node
  altogether, which the router already knows how to reach.
- A stop (`logs_follow_stop`) is answered synchronously by the page and
  addressed to the node the page recorded at the start, not the one the browser
  names now — a viewer that switched nodes still releases the reader it left
  behind. A follow is also dropped when the page unsubscribes, when the socket
  closes, when the server answered the connection with something other than the
  page (rights taken away, sign-out, a block, a freeze), and — checked before
  the file is touched — when the connection is no longer on the node's roster,
  which is the only thing that catches a viewer who left without a word. A
  changed answer to "is this connection a view-mode viewer?" during subscription
  delivery stops the old follow before the new answer leaves the page. Whenever
  the owner removes a follow it still holds, it sends `stopped` with that
  follow's id; the browser drops frames of a follow
  it has already left (HIL-1257).
- A stack trace cut by a tick boundary keeps the level of its entry: the reader
  carries the running level across the cut (`inheritedLevel`), so an `ERROR`
  filter still shows the trace that belongs to the error. When a read opens
  inside an entry without an inherited level — a backward window whose first
  whole lines are an earlier entry's tail, the first follow tick, or a tick after
  a forward jump — the reader looks back by at most one 64-KiB read step and
  takes the last entry head's level, falling back to `INFO` when none is in
  reach. A backward scan under a window ceiling does not look behind that
  ceiling (HIL-1025).

The viewer has no *Refresh* button, and none is to be added: freshness arrives
as a push, never as a re-request.

## Rotation Runs Under The Owner (HIL-480)

Rotation is a rename and nothing else: `LogRotator::rotate()` creates
`staging/<Y-m-d-H-i-s>/` under the log root and renames each live `*.log` into
it. The batch directory is created only once there is something to put in it,
so a run with nothing to move leaves no empty folder for the carrier to walk.
Why staging and not the archive is the next section. It has two callers, and
they deliberately do not share a factory:

- **The start path.** The container watchdog rotates before the daemon is
  started (`LogRotator::forStartup()`, called from `DockerManager`), when no
  descriptor is open on any of these files, so it takes everything. A watchdog
  restarted within the same second reuses that second's batch, and a file whose
  name the batch already holds is not renamed over it: it stays live and is
  named in the watchdog's "could not move" line, and the next rotation takes it
  (P-375, HIL-1130).
- **The runtime path.** The owner rotates while the node runs
  (`LogRotator::forRuntime()`), first taking in hand the files viewers are
  following now (the rotation paragraph of "Reading And Following One File
  Through Its Owner" above), and it leaves the daemon's raw output pair live
  — `daemon-raw.log` and `daemon-error-raw.log`, named by `DaemonRawStream`.
  `proc_open` gives the daemon files rather than pipes, and a descriptor follows
  the inode it was opened on: rename `daemon.log` away and every fatal, warning
  and trace PHP prints past the Logger lands in the closed batch while the live
  file stays empty. So the raw output has files of its own, derived from the two
  env paths in exactly one place — three callers name them, and three
  computations would part ways on the first edit — which only the node's start
  replaces: a daemon the watchdog restarts keeps appending to the same pair.
  The owner says one line when a raw stream has grown past a fixed size, and
  nothing more while that run of the owner lasts and the stream stays grown.
  A restarted daemon starts a new run, which says the line again if the
  stream is still grown.

The trigger rides the walk and has no clock of its own: the size axis reads a
weight the walk just measured instead of globbing the directory a second time,
and the moment a batch appears becomes known exactly rather than inferred from
a live key that shrank. Three axes, any of which fires: a cron schedule
(`logs.rotation.cron`), an age since the last attempt
(`logs.rotation.max_age_seconds`), a summed size of the live files
(`logs.rotation.max_live_size_bytes`). A numeric axis of zero is off, an empty or
malformed expression is off, all three off is the start-only rotation the
daemon has always done. An installation that configured nothing does not stand
on that rotation: the defaults of the three keys are the Normal mode — nightly at
03:00, 512 MiB, the age axis off (HIL-906). Every **attempt** resets the age baseline, including one
that moved nothing — an empty directory would otherwise stay past its age
forever and call for a rotation on every walk — and the baseline starts at the
agent's start, because the daemon rotated on its way up a moment ago. The size
axis leaves the raw pair out: counted in, a raw file grown past the threshold
would hold it exceeded for good.

The policy is re-read from the settings on every check, so an edited threshold
is obeyed within seconds. The schedule is the one exception: its `CronRule`
remembers when it last ran, so it is rebuilt only when the expression itself
changes — rebuilt every check, the schedule would never fire.

After a rotation the owner writes the line under its own name (`LogRotator`
reports and never logs, because a rotator running inside a worker used to write
the rotation line into that worker's log rather than the journal of whoever
asked), then walks and pushes out of turn, so the batch is on the screen now
rather than a full walk and a push interval later.

Two test-only commands bring these moments to now, so no test waits for an
axis, a walk or the keepalive (HIL-1858); both are answered by the owner of the
node that took them. `test:logs:rotate` makes the very attempt a fired axis
makes — the age baseline, the batch, the cleanup that rides it, the line in the
journal — without asking whether an axis is due and without a cron receipt, then
answers with the number of live files it moved once the index has been walked
and sent; it refuses a store it cannot read, a policy with every axis off, and a
batch that cannot be made, the last with the rotator's own text. `test:logs:walk`
makes the full walk and sends the index at once, changed or not. Neither moves a
production period: the 5-second live walk, the 60-second full walk, the
60-second keepalive and the three rotation axes stay what they are.

## The Archive May Live On Another Device (HIL-870)

Keeping the archive on a large volume or a mounted share, with the live logs on
the fast system disk, is ordinary operational practice. It is also the one layout
a rename cannot serve: across a device boundary a rename is not a rename, and
doing it anyway copies every byte — with the administrator waiting through it,
because rotation happens in the owner's tick.

So rotation lands in `staging/` and the archive is reached in a **second step**,
outside the moment of rotation. Staging is inside the log root, therefore on the
device of the live logs by construction, so step one is a rename whatever the
archive is and the constraint HIL-480 set — the moment of rotation is O(1) for
any destination — holds without a gate in front of it. There is no longer any
check of where the archive sits: the device is not predicted, it is tried.

`LogCarrierAgent` (`hilos_log_carrier`, `AgentScope::NODE`, monopolistic) is the
second step. Once a second it takes the oldest batch in `staging/` and calls
`LogBatchCarrier::carry()`, which:

1. renames `staging/<batch>` to `archive/<batch>` — on the ordinary installation
   this succeeds, one directory moves, nothing is copied, and that is the whole
   carry;
2. on refusal copies the batch file by file into `archive/.incoming-<batch>`,
   removing each source file the moment its copy is there;
3. renames `.incoming-<batch>` to `<batch>` — inside the archive, so on the far
   device, so O(1) again;
4. removes the emptied `staging/<batch>`.

The batch therefore appears in the archive **whole or not at all**. The leading
dot in `.incoming-` is what buys that: `TIMESTAMP_DIR_NAME_PATTERN` does not
recognize such a name as a batch, so a half-arrived copy is invisible to the
index the screen draws and to the cleanup that would otherwise delete it midway.

Resuming an interrupted carry needs no record of how far it got, because the
state IS the content of the directories: what is left in staging is what is left
to do, and a file interrupted mid-copy is written again from the start, its
source having outlived its incomplete copy by exactly one step.

Why an agent rather than a child process, the shape the backup takes: a child
process falls outside the framework — no agent journal, no place in the cluster,
no restart with the node — and everyone who reaches for one writes those three by
hand and differently. Long or blocking work in this framework lives in a
monopolistic agent. That is also what lets the carrier spend a whole tick on a
copy of any size: the worker is its own and nobody waits behind it.

Why not the owner: a follow runs in its tick once a second and page reads are
answered from the same one, so a single write to a hung share would stop both for
as long as it hangs.

When the far volume is full, unreachable or read-only, the node **complains but
keeps rotating**. Batches pile up in staging on the system disk, and rotation
stops at no limit: the alternative — stopping rotation past a threshold — spends
the same disk on live files instead, and the other — a spare archive on the
system disk — would leave the archive in two places for everything that reads it
to join up. The carrier says one ERROR line when carrying stops working, one INFO
line when it starts again, and one WARNING when the weight waiting in staging
crosses a fixed size; nothing while a verdict holds.

The carrier writes no runtime state and sends no signal, not even to the owner.
Both read the same env value and walk the same directories, so there is nothing
to tell, and nothing is hidden by the silence either: the batch is on the screen
throughout, as a carrying row while it is in staging and as an ordinary one after.
All a signal would buy is the instant the badge turns over, and the owner's next
full walk does that.

## Nothing Leaves The Archive Silently (HIL-381, HIL-483, HIL-382)

Three parts, three owners, and the order between them is the rule: a policy
**recommends**, an operator **confirms**, and the pruner **deletes what was
confirmed**. Nothing is deleted on a recommendation, and nothing is deleted
without a line in the journal.

**The policy recommends** (`LogArchiveRetentionPolicy::selectEvictionCandidates()`).
A pure predicate — no I/O, no clock read, the instant is injected — over two
criteria: a batch is a candidate only when it is **both** outside the newest
`logs.archive_retention.keep_batches` **and** older than
`logs.archive_retention.max_age_seconds`. Either at zero disables that
criterion; both at zero means nothing is ever a candidate. A value the
environment cannot answer makes the whole policy inert rather than half
configured, because here a disabled criterion widens eviction instead of
narrowing it, and a typo must never hand the pruner more batches than the
operator asked for. The verdict is judged per node in `HilosLogRotationsTable`,
never across the cluster: `keep_batches` means "the newest N of **this**
archive", and one list across the cluster would spend the whole protection on N
batches in total and send a neighbour's freshest batch to the recommended pile.

**The operator confirms** (`logs_takeout_confirm`, forwarded as
`logs_agent_takeout_confirm` the way a read is). The fact that a batch has been
carried off is a **marker file inside the batch directory**
(`LogBatchTakeoutMarker`, `.hilos-taken.json`, carrying `takenAt` and
`takenBy`) and not a row anywhere: the fact belongs to a directory on one
machine, that machine may be cut off from the cluster at the moment its
administrator confirms, and deleting the directory takes the fact away with it
instead of leaving an orphaned row behind — the same reasoning the backup keep
pin is stored by, files as truth. The basename deliberately does not end in
`.log`, so the marker is counted in no file count and weighed in no batch
weight. It is written the way that pin is: a temp file beside it, then a
rename, so a walk in progress never reads half a marker. The owner re-judges the
batch before it writes, in an order that keeps the promise the screen made: is
the directory still there (a batch cleaned away between the click and the frame
is gone, and saying so is the honest answer); is it already confirmed (then
that **is** the answer, with the stamp on the disk, so a second tab and a second
administrator are told what the first was told rather than an error about a
fact they were right about); only then, is the policy still recommending it,
because a batch that came back under protection while the modal was open must
not be confirmed. The stamp is the node's clock, not the browser's.

The confirmation travels back in the index — `takenAt` on the batch — and it is
the one change that moves nothing else: same batches, same files, same weights,
one marker the walk does not weigh. So it is its own axis of the delta
(`confirmedBatchTimestamps`), and without that line the frame carrying the
operator's own click would be judged empty and never sent. On the screen the
confirmed state overrules the verdict and survives an administrator raising the
retention period afterwards; the row repaints when the node's next index reaches
the mirror, not when the ack does — which is why the ack carries a sentence, so
the person knows their click landed.

Both rotation dialogs keep their batch as the table's focused row while they
are open. If a batch leaves the visible window, the dialog still receives its
current state. The takeout dialog says "This batch is no longer on the node.",
"Already recorded as carried off elsewhere.", or "This batch is protected
again — there is nothing to carry off now." The withdrawal dialog says "This
batch is no longer on the node." or "Already withdrawn elsewhere." In each
case the dialog keeps its original batch details, holds room for the message,
locks its main button, and waits for the operator to close it. A click that
outruns the next index update still goes to the owning node; its refusal reaches
the open dialog and the error toast.

**The pruner deletes** (`LogArchivePruner::prune()`), and it asks two questions
of a batch: does its directory hold a readable takeout marker, and has the undo
window over it run out. The deadline the screen shows is the same addition, so
the two cannot drift. It **never asks the retention rule**. The rule protects
what has not been carried off; once a batch has, there is nothing left to
protect, and a batch brought back under protection by an edited setting is still
a batch that is already saved elsewhere. The marker is read from the disk in the
pass itself, not taken from the walk's snapshot, because a confirmation can be
withdrawn between the walk and the pass and a deletion cannot. The pass rides the
rotation **attempt** (not its success — a node quiet enough to have nothing to
move makes no batch, and a cleanup waiting for one would never run there) and the
agent's start, because the daemon rotated on its way up.

Within a batch the order is files, then the marker, then the directory. An
interrupted pass so leaves a batch that is still confirmed, which the next pass
finishes; removing the marker first would turn the leftovers back into a batch
nobody has carried off and offer it for carrying off a second time. A batch is
emptied file by file and never swept as a subtree: the recursive removal next
door in the backup subsystem is deliberately not the model, because a backup can
be taken again and a log cannot. What the pass put there — the `*.log` files, the
marker, and the marker's own interrupted temp file — it removes; any other stray
file keeps the whole directory alive and earns its ERROR line.

Every outcome of a pass is named in the journal under the owner's name: a batch
removed (`INFO`, with the stamp of its confirmation), a path that would not go
(`ERROR`, worth retrying), a batch left whole because it holds a file that is
not a log (`ERROR`, waiting for a person), a batch whose marker cannot be read
(`WARNING` — it has quietly gone back to being un-carried-off, and it would be
offered for carrying off twice if this were silent). A pass that found nothing
to do says nothing at all, which on a live node is most of them.

## The Three Logging Modes (HIL-762, HIL-391)

The Logs section is the first consumer of setting presets, and the mechanism is
documented on its own in [setting-presets.md](setting-presets.md). What is the
section's is the composition: `LogSettingsPresets` declares the group `logs`
whose selection is stored under `logs.preset`, with three modes drawn as cards
in this order.

| Mode | `logs.write_level` | `logs.rotation.cron` | `logs.rotation.max_live_size_bytes` | `logs.archive_retention.max_age_seconds` |
|---|---|---|---|---|
| `frugal` | `WARNING` | `0 3 * * *` | 256 MiB | 7 days |
| `normal` | `INFO` | `0 3 * * *` | 512 MiB | 30 days |
| `investigation` | `DEBUG` | `0 */6 * * *` | 1 GiB | 90 days |

An LLM provider attempt writes one terminal `INFO` row through the ordinary
logger at every write threshold, including `WARNING` in Frugal. Viewer still
applies its own level and text filters. The logger stamps the row and its
message starts with `LLM call ` followed by one line of JSON. A configuration
refusal before a provider attempt starts produces no call row.

The JSON contains `profile`, `provider`, `model`, `initiator`, `outcome`,
`inputTokens`, and `outputTokens`. The provider is one of `local`, `external`,
`openai`, or `claude`, and the model is the one selected for the outgoing
request after applying call options. The initiator is `user:<id>` for a
confirmed request user, `agent:<id>` for background work, `cli:llm:ping` for a
CLI probe, or `app` when no initiator is supplied. Outcomes are `ok`,
`transport_error`, `http_error`, `timeout`, `invalid_response`, and `canceled`.
Each token count is independently a nonnegative integer or `null` when
unavailable. The call record bounds text values, escapes line breaks, and
replaces matches to the credential already known to the client before handing
the JSON to the logger. It excludes credentials, URLs, headers, prompts,
response and error bodies, and exception text.

Every mode names a fifth key the cards never mention:
`logs.rotation.max_age_seconds`, held at zero throughout. A card names exactly
two rotation axes, a schedule and a size, and an age axis left switched on from
an earlier configuration would rotate against what the card says. A preset has
to be a complete statement about its own subject or it is not a mode at all.

Two keys of the fragment are outside every mode on purpose.
`logs.archive_retention.keep_batches` is a safety net rather than a loudness,
and `logs.index.push_interval_ms` is transport between nodes and has nothing to
do with how much a node writes. A mode that set them would be making a
statement about a subject that is not its own.

The installation starts on `normal`: the catalog default of `logs.preset` is a
literal of the recipe and not an environment value, because the environment
says what a node logs, not which mode an administrator picked. It starts clean,
too: the defaults of the five members — the env catalog's and the fragment's own
fallbacks — are the values of `normal`, so a fresh installation opens the screen
with no difference, and `LogSettingsPresetsTest` holds that (HIL-906). An axis a
node's environment switches off (`LOG_ROTATION_CRON` set and empty,
`LOG_ROTATION_MAX_LIVE_SIZE_BYTES=0`) is that node's configuration, and the
screen honestly shows it as a difference.
`LogPresetNameRule` accepts a declared name or the empty string — "no mode
applied" is a state the screen has a drawing for, unlike the write level, where
no step of the scale means "write nothing" — so a typo made on the general
settings screen is refused at the moment of writing, while a name that stopped
existing *after* it was written is read tolerantly by the page as "none
applied". The page itself (`AbstractHilosLogsSettingsPage`) is declarations
only: page key, reach, group provider, subscription signal. That emptiness is
the proof that the mechanism is general. The composition is the owner's, taken
from the Logs mockup of 27.08.2026; the mechanism decides nothing about it.

## Settings Above The Environment (HIL-760, HIL-761)

Every number that governs the feature is a setting with the environment
**beneath** it, not beside it. `LogSettingsCatalog` is a catalog fragment of
eight keys — `logs.rotation.max_age_seconds`, `logs.rotation.max_live_size_bytes`,
`logs.rotation.cron`, `logs.archive_retention.keep_batches`,
`logs.archive_retention.max_age_seconds`, `logs.index.push_interval_ms`,
`logs.write_level`, `logs.preset` — that a project folds into its own settings
catalog with `array_replace(...)`, the way the chat demo's `SettingsCatalog`
folds it beside the delivery-channel fragment. The keys then appear in the
settings table as ordinary rows.

With no row written, a key reads exactly what the node's environment says
(`LOG_ROTATION_*`, `LOG_ARCHIVE_RETENTION_*`, `LOG_INDEX_PUSH_INTERVAL_MS`,
`LOG_WRITE_LEVEL`): the environment is the catalog default, so an installation
that configured nothing runs on the environment defaults, which are the values
of the Normal mode (see above). Writing a row overrides that
for **every node of the cluster** — the database is shared, the environment is
per node. A project that never folded the fragment in has no such keys, the
settings are not consulted, and nothing is wrong: that is the plain env
installation, and it stays one.

Every key names the rule its values must pass, so a schedule that would never
fire, a negative threshold, a push interval under the floor or a level that is
not one is refused at the point of writing, on the general settings screen and
under a preset alike. The floor on the push interval is its own rule
(`LogIndexPushIntervalRule`, one hundred milliseconds) rather than the
non-negative one the numeric keys share: under that one zero means "this axis
is off", and off here would mean a node sends a frame every time it notices
anything. A catalog default is kept inside its own rule for the same reason —
an administrator must never be shown a value they cannot save back.

`LogSettingsResolver` reads the rotation and retention policies out of the
settings, as well as the index-push interval, and it is asked on every throttled
check, so an edit takes effect within seconds and never waits for a restart. The
environment answers instead when the settings layer is not initialized in this
process, the read throws, or the stored value does not pass its own rule — and
then a line is owed to the journal, because rotation is not something to stop
over. That line is written when the **outcome changes**, not on every check (see
the rule below), and a recovery clears the memory silently so a fault that comes
back is reported again. The resolver is the single reader for every number of
this feature, with the environment beneath the settings here as everywhere else.
The cost is accepted out loud: with no row written, nodes configured only by
their own environment may report at different rates.

**The write level** is the one setting that reaches every process that logs.
`Logger` holds the threshold as a static read on every line — a process logs
hundreds of times a second, and asking the settings that often would cost more
than the lines saved — and `LogWriteLevelApplier` is the one place that writes
it, so the three moments it can change say the same thing the same way:

- `applyFromEnv()` runs first in every process that logs, before the first line
  of its journal: the environment is readable long before the database, and a
  name that is not a level falls back to `INFO` rather than refusing to start.
- `applyFromSettings()` runs once the settings are reachable — in a worker at
  start, in a CLI command that needs the database — and again on every edit that
  arrives afterwards: `LogWriteLevelSubscriber` sits on the source bus, and a
  settings row written anywhere in the cluster travels the sync every process
  already listens to. Create, update and delete are one event there; an update
  carries only the columns that changed and so names no key, in which case the
  level is re-read rather than guessed at.
- The master is forbidden the database
  ([../antipatterns/heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md)),
  so it cannot read the setting: every worker reports its level over the worker
  link it already has (`WorkerLogWriteLevelReporter`), and the master applies
  what it hears, writing a line only when the value differs from what it holds.
  The container watchdog lives by the environment alone; a process that gets no
  frames about changes is better off honest than half-obedient.

The journal line about the level changing is written **past** the threshold,
because it explains the silence that follows it. `LogWriteLevelRule` refuses
the empty string: the top of the scale is `ERROR`, and an installation silent
about its own errors is indistinguishable from a dead one.

## Rules This Feature Proved, Wider Than Logs

Three constraints came out of this feature that hold anywhere in the framework.
They live here, beside the facts they were derived from; the documents that own
each subject route to this section.

**A picture that the whole cluster shares but one process produces lives in
that process's memory, not in runtime state.** The runtime is one truth per
cluster and its collection is shared by every node
([../runtime/rt-context.md](../runtime/rt-context.md)); a node's log index or
the cluster picture put there would spill a full replica onto every node,
duplicate the one agent that owns it, and hand the writes to a second owner.
The By node window is another projection of that same `ClusterLogIndexMirror`
in the reader process, and needs no additional state. Hold the picture in the
owner, hand it on by signal — whole, so a lost frame is repaired by the next —
and keep a copy in the process that reads it (the mirror), never a second
source. Runtime state is for rows that need a truth source and a sync, not for
a derived view somebody already owns.

**Unavailability is a state, not an exception, and never a zero.** A directory
that could not be read produces an index with `available` false and empty
projections; a day window that has not filled produces `null`; a cluster nobody
has reported for is an empty picture, and a mirror nothing has reached is a
third thing again. Each of those is drawn as a blank tile or a dash, and the
count of what is not known is named beside the total (`unavailableNodeCount`,
`keysWithoutGrowthWindow`) rather than folded into it. A zero would claim there
were no rotations and nothing was written, where the truth is that we do not
know. Do not mint a default where a value did not arrive; carry the absence.

**A complaint about a value that cannot be used is written on the change of
outcome, not on every check.** The same unreadable setting asked about every
five seconds would flood the very journal it configures; the same failing level
asked on every incoming settings frame would do the same. Remember the last
outcome per scope, say one line when it differs, clear the memory silently on
recovery so a fault that returns is reported again. This is what an `onTick()`
that reads configuration owes the journal, whatever it is reading.

## Anti-Patterns

```php
// Wrong: a page, a table or the aggregator opening the log directory itself.
$lines = file(dirname(Hilos::$env[EnvConstants::DAEMON_LOG_FILE]->string()) . '/' . $stream);
```

That page runs wherever the browser is attached and could only ever see the
node it happens to run on, shown as though it were the whole installation.
Send `logs_agent_read_lines` to the node's owner, addressed by `NODE_FIELD`, and
let the owner answer the socket.

```php
// Wrong: a path from the wire.
$reader->read($dto->path, $query);
```

The browser names a source, a batch stamp and a stream; the owner turns them
into a path, and nothing else does.

```php
// Wrong: the picture in runtime state.
final class NodeLogIndexState extends RtState { ... }
```

One truth per cluster means a full replica on every node and a second owner of
the rows. The index lives in the owner's memory and travels whole by signal.

```php
// Wrong: routing a log line through the owner.
$this->sendToAgent(HilosSignalConstants::LOGS_WRITE_LINE, new LogLineSignalData($message));
```

The owner owns the directory, not the lines. `Logger` writes the file of the
process that logs.

```php
// Wrong: the pruner asking the policy.
if (in_array($batch, $policy->selectEvictionCandidates($batches, time()), true)) {
    $this->removeBatch($batch);
}
```

A recommendation is not an instruction. Only a readable takeout marker, written
by the owner on an operator's confirmation, lets a batch go — and files, then
marker, then directory, never a recursive sweep.

```php
// Wrong: a mode that names only the keys its card mentions.
new SettingPreset(self::FRUGAL, [
    LogSettingsCatalog::WRITE_LEVEL => LogLevel::Warning->value,
    LogSettingsCatalog::ROTATION_CRON => self::ROTATION_NIGHTLY,
]);
```

An axis left switched on from an earlier configuration would rotate against
what the card says. A preset names every key of its group, the switched-off
axes included.

```php
// Wrong: the aggregator deciding for itself that a node is gone.
if ($now - $slot->receivedAt > self::SILENCE_SECONDS) {
    $index = $index->withoutNode($slot->nodeId);
}
```

Which nodes exist is the master's register, read out of `HilosClusterNode` at
handover. A second answer here is a second truth, and the files on a dead
node's disk still exist.

```php
// Wrong: the same complaint on every tick.
public function onTick(): void
{
    if (!$this->policyReadable()) {
        $this->logAgentError('logs.rotation.cron is unusable');
    }
}
```

Remember the outcome, speak on its change, clear on recovery.

## Validation

- `composer run test:framework:unit` — the whole of `framework/tests/Unit/Log/`:
  the owner's index and walks (`LogStoreAgentIndexTest`, `LogStoreReaderTest`),
  the read and the follow through the owner (`LogStoreAgentReadLinesTest`,
  `LogStoreAgentFollowTest`, `LogLineReaderTest`, `LogLineReaderAppendedTest`),
  rotation under the owner and its trigger (`LogStoreAgentRotationTest`,
  `LogRotatorTest`, `LogRotationTriggerPolicyTest`, `DaemonRawStreamTest`),
  the carry of a batch from staging into the archive (`LogBatchCarrierTest`),
  the recommend/confirm/delete chain (`LogArchiveRetentionPolicyTest`,
  `LogBatchTakeoutMarkerTest`, `LogStoreAgentTakeoutConfirmTest`,
  `LogArchivePrunerTest`), the circulation (`LogIndexPushTest`,
  `LogIndexPushIntegrationTest`, `LogAggregatorAgentTest`,
  `ClusterLogIndexMirrorTest`, `LogIndexFanOutTest`,
  `LogIndexFanOutIntegrationTest`), the settings and their rules
  (`LogSettingsResolverTest`, `LogSettingsPresetsTest`, `LogPresetNameRuleTest`,
  `LogIndexPushIntervalRuleTest`, `LogWriteLevelResolverTest`,
  `LogWriteLevelRuleTest`, `LogWriteLevelSubscriberTest`,
  `WorkerLogWriteLevelMessageTest`) and the pages of the section
  (`HilosLogsPageSubscribeTest`, `HilosLogsRotationsPageSubscribeTest`,
  `LogsViewPageReadLinesTest`, `LogsViewPageFollowTest`,
  `HilosSettingPresetsPageSubscribeTest`). The same suite runs
  `AgentDocGuardTest` over this file's links and `FrameworkAgentRouteMapTest` over
  the log agents' framework route declarations.
- `composer run test:framework:integration` — the write level crossing
  processes without a restart (`LogWriteLevelPropagationTest`).
- `demo/chat` `composer run test:phpunit` — a preset applied through the settings
  doors (`SettingPresetApplyTest`) and the topology snapshot that pins the log
  agents' scope and placement (`ChatTopologyRegistryTest`).
- `composer run test:framework:frontend` — the six headless modules
  (`framework/frontend/core/test/admin/logs/`) and the preset screen's common
  half (`admin/settings/hilosSettingPresets.test.ts`).
- `demo/online-testing` e2e `logs.spec.ts` — every screen of the section rendered
  over the live socket.
- `demo/roblox-game-server` e2e `logs.spec.ts` — the tail driven from a
  browser: a line the daemon writes arrives on its own (HIL-395);
  `logs-rotation.spec.ts` — rotation, takeout, the two dialogs answering a
  change beneath them, and pruning exactly the carried-off batch (HIL-763,
  HIL-1233); PMD's `settings.spec.ts` keeps the click-through-error-card check from
  HIL-1097 on a deterministic refused setting.
- Where every stream lands, proven on a live stand by a run and not by reading
  — `composer run test:log-streams`, the `log-streams` step of the full run:
  `demo/tasks` stood up, each source provoked on purpose, and every line of
  `scripts/log-streams.php` asserted where it landed and where it must not be
  (HIL-1018). It covers rows 1, 2, 3, 5, 6, 8, 9, 10, 11, 13, 14, 15, 17, 19,
  20 and 23 of the HIL-872 map, and it does not cover rows 4, 7, 12, 16, 18, 21
  and 22 — row 18 because its only live lever was the defect HIL-1045 removed,
  a refused `rename()` reaching the watchdog's error handler, and the rest
  because each needs a lever the check does not have yet: a stand whose env
  does not name the log addresses, a real error out of a live agent,
  `daemon:monitor` under the probe, the daemon run without a watchdog. The same
  step also proves the refusal of a container pointed at a log directory another
  environment owns: the container leaves with an error, the refusal is in
  `docker logs`, and the directory is untouched (HIL-1130).
