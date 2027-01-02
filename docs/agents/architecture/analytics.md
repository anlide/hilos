# Analytics: Phase 1 Raw Source Facts And One Writer

Read this before touching `Hilos::$ac` or anything under
`framework/backend/Core/Analytics/`, before adding an analytics event, and before
writing into an `hilos_analytics_*` table from anywhere or reading these tables
for the admin analytics section. For the rules on counting published visits
by hour and day, see [Visit Cube](#visit-cube).

## The Rule

**For the raw source facts produced by the Phase 1 collection chain below, the
cluster's writer is the sole database writer. No other agent or process writes
those raw tables. Any agent may read them.**
Source processes send batches to the **journal agent of their node**. The
journal agent appends batches to its local journal, and the cluster's writer
loads ready files from the nodes wherever the writer is placed. The writer
commits the facts, losses, file receipt and [visit input marks](#visit-input-marks)
[in one transaction](#loading).
Receiving a batch alone leaves database delivery and coverage unconfirmed.
A receipt confirms one file. How far a node's whole journal is loaded is a
[separate proof](#proven-progress-of-a-journal).
The [journal ceiling and write failures](#the-ceiling-and-the-account-of-losses),
[freeze](#the-freeze) and [accepted crash losses](#settled--do-not-reopen) still apply.

The admin section reads the source tables with raw SQL. The cluster writer
uses raw SQL for the facts, their visit input marks and the proven progress
of each node's journal. The same schema unit contains the ORM collections of
the [calculated result](#visit-storage).
The [visits agent](#visit-writer-handover) claims those collections separately.
After admission it runs the [publisher](#publishing-a-generation) in its own
worker. The [builder](#reading-visit-inputs) calculates one group at a time.
The publisher stages groups and switches the whole generation.

The leaves below built the [current Phase 1 collection chain](#the-chain). See
[Collection and Storage](#collection-and-storage) for what reaches the tables
and [The Admin Section](#the-admin-section) for what the reader sees. Wherever
this document describes planned behavior, [mark each sentence](../rule-authoring.md#a-rule-written-ahead-of-its-code)
with the leaf responsible for it.

| Leaf | What it does |
|---|---|
| HIL-1154 | the journal on every node, the writer loading the files of its own node |
| HIL-1155 | the writer collects the files of every node |
| HIL-1156 | the master sends its connections, pages, actions and requests through its node's journal |
| HIL-1157 | a ceiling on each node's journal and an account of what was lost |
| HIL-2845 | each node proves how far its journal is loaded, and the writer keeps the proof |

## The Chain

```
every process, including master ── Hilos::$ac ──► AnalyticsJournalOutbox
    ──(analytics_journal_append: lines, events, losses)──►
    AnalyticsJournalAgent (one per node) ── AnalyticsJournalDirectory: open file → ready file
        │                                └── losses.json: open loss episodes
        ◄──(analytics_journal_read and _loaded, both with watchKey)──
        ──(analytics_journal_portion with passedOver / _ready / _progress)──►
        AnalyticsWriterAgent (one per cluster) ── AnalyticsJournalLoader
            ── AnalyticsStore ──► hilos_analytics_* tables, including hilos_analytics_loss
                                  and hilos_analytics_journal_progress
            ──(analytics_visits_changed after file confirmation)──►
            AnalyticsVisitsAgent (one per cluster) ── AnalyticsVisitPublisher
```

- **The source** is `AnalyticsCollector` (`Hilos::$ac`) in every process. Its
  worker methods describe sessions, signals, browser-session attachments,
  token changes and changes of stored settings. The master records WebSocket
  connections, their current pages, user actions and completed HTTP requests. For
  that it remembers the open page of each connection - its key, name, whole route
  parameters and last view - and the correlation keys captured during synchronous
  dispatch; it has no analytics database access.
  Records gather in `AnalyticsJournalOutbox`. A batch leaves as one frame to the
  journal agent of the node once a second, at 64 KiB gathered, and at worker shutdown
  (`WorkerManager::cleanup()` sends it with the stop hooks' frames). The master
  queues its batch through its signal router, which `dispatchSignals()` delivers
  to the journal agent of that same node.
  A browser-session rename flushes at once. The four identity boundary events
  (`sign_in`, `sign_out`, `takeover_start`, `takeover_stop`) recorded through
  `AnalyticsCollector::logPersonEvent()` also flush at once when the event
  carries a positive `userId`, while `page_open`, `page_update`, and `action`
  person events stay on the one-second outbox batching. New action and signal bodies and
  arbitrary API request parameters are discarded at the source
  ([../signals/dto-convention.md](../signals/dto-convention.md)): the file on the
  node's disk is storage too. An append frame carries the number of event
  records and the source's loss counts, even when the batch has no lines.
- **The journal agent** (`AnalyticsJournalAgent`, `AgentScope::NODE`, a monopolistic
  worker) is the one owner of the node's journal. It appends the lines of a batch
  to the open file at once, syncs the file to disk once a second when it was
  written to and at rotation, and rotates it at 1 MiB or 10 seconds after it
  opened. It answers the writer's reads with portions of whole lines of a ready
  file and deletes a file the writer confirmed under the key of its last read.
  A rotation, whether caused by size or age, tells the writer that a ready file
  exists. So does a start that finds ready files from a previous life. The same
  notice calls a writer the node [needs and does not hear](#across-nodes), even
  with no ready file. At most once in 10 seconds the agent cuts its journal at
  its own time and [reports that moment](#proven-progress-of-a-journal) when
  everything accepted by then is loaded. It sends nothing on stop. It measures
  the bytes of its open and ready files against a cluster setting, keeps losses by
  reason in episodes, and writes closed episodes even at the ceiling. Each
  rotation ends with a `journal_end` event count. The test-only
  `test:analytics:rotate` brings the rotation by age to now: the journal agent of
  the node that took it rotates the open file and tells the writer, as a rotation
  by age does, and with no open file it does nothing and answers so. The
  production period of 10 seconds does not change.
- **The writer** (`AnalyticsWriterAgent`, `AgentPlacement::POLICY`, a monopolistic
  worker) reads the node register (`hilosClusterNodes`) before start and asks all
  online nodes for ready files. A node waits in its queue after a ready notice or
  a meaningful online register change, until it answers that no ready file exists.
  The writer takes one file per node in ascending id order, wrapping round to the
  first; it reads that file in portions, loads it in one transaction and confirms
  it to the same node. An offline node or one silent for ten seconds keeps its
  files on disk while the writer moves on. A database failure pauses only that
  node for five seconds, doubling up to a minute, then retries its same file
  before any later file of that node. The writer does not poll a quiet node: the
  node itself reports its progress every 10 seconds, and the writer stores the
  report without a frame in answer. The writer carries counts of omitted long
  lines across the portions of one file.
- **The visits agent** (`AnalyticsVisitsAgent`) runs once per cluster in a
  separate monopolistic worker placed by policy. It reads committed changes
  and revisits [connection evidence](#browser-visits) even without a new file.
  The source writer can proceed with its next file during this calculation.

`HilosFeature::ANALYTICS` requires the section reader agent, its base page,
the node journal agent and both cluster writers. The framework starts the
collector in every process of the project. `Hilos::initAnalytics()` refuses
a project without the feature. Startup refuses the feature without
an `analytics_journal` directory ([filesystem.md](filesystem.md)) or the
`AnalyticsSettingsCatalog` fragment in its settings catalog. The current Privacy
revision must declare a deviation from `standard.deletion` before the collector
starts ([legal-documents.md](legal-documents.md)); the project states what it
collects, how long it keeps it, and what remains after account deletion.

The admin analytics section comes with this same case, with no case of its own;
see [The Admin Section](#the-admin-section). The section opens in Vue, React and
Angular.
The demos that declare it are binance-btc-tracker, chat, concert-tickets,
ecommerce-shop, file-gallery-manager, hilos-website, online-testing, pmd,
polls, preferans, roblox-game-server, solar-system-model and tasks.

## The Directory

`analytics_journal` is a reserved `$fs` name and must be declared `NODE`; full
startup refuses a `CLUSTER` declaration.
`AnalyticsJournalDirectory::currentNodePath()` resolves its scope from the
registered directory, `APP_ENV`, and then the cluster's `localNodeId()` or the
literal `node` when cluster mode is off. The off-cluster path remains `node`
even when the effective standalone node ID is configured. The journal agent
owns the resulting subdirectory. The method does not create the directory.
Environments that mount one data directory (chat's do) and nodes on one volume
therefore do not see each other's files. Directories are `0700`, files `0600`.

- the open file: `<number, 12 digits>-<16 hex>.open`;
- a ready file: the same stem with `.jsonl`, pattern `^\d{12}-[0-9a-f]{16}\.jsonl$`.
- the open loss episodes: `losses.json`, replaced through `losses.json.tmp`;
- the marker of a master launch: `ws-run-<32 hex>.lock`, published from a `.tmp`
  name ([The Marker Of A Launch](#the-marker-of-a-launch)).

The number is the order — the largest on disk plus one. The random tail keeps a
name unique when a freeze emptied the directory and the numbers began again,
while the database still remembers the files it loaded under the old ones. A
name that comes over the wire is checked against the pattern; only
`AnalyticsJournalDirectory` turns a name into a path.

At its start the journal agent closes a file a previous life left open as ready.
It separates a partial final line from the appended `journal_end`, so the writer
can count the malformed line, and continues the numbers. The start measures the
open and ready files on that listing. The loss state file and the launch markers
are not journal files and do not enter the byte ceiling or the writer's
ready-file listing.

For an `ANALYTICS` project, the test-only `test:db:reset` command empties the
contents of exactly this scope before dropping the database. The sweep removes
ready `.jsonl` files, an open `.open` file, `losses.json`, and other entries in
the scope while preserving `.gitignore` and `.gitkeep`. It does not touch
neighboring environment or node scopes, or cluster-owned paths. A missing scope
directory is a no-op; the path resolver does not create it. This test-only cleanup
leaves production replay and ordinary node shutdown unchanged.

## Collection and Storage

Without `HilosFeature::ANALYTICS` there is no analytics collection in any of
these examples. The [access log](access-log.md) and [Change Log](change-log.md)
have their own switches.

In [The Chain](#the-chain), the source process timestamps events in Unix
milliseconds. Its node journals them to a file and the cluster's single writer
loads them into the raw `hilos_analytics_*` tables. Use source times for
chronology. Neither arrival order across nodes nor file load time establishes
when the events happened. For `browser_entry`, the receiving server sets `ts`
in Unix milliseconds; the browser supplies no moment.

The writer [loads a file](#loading) and marks its unique `(node_id, file_name)`
in one transaction. After a rollback it can retry the file. If only the
confirmation was lost, it confirms the marked file again without applying it.
**The mark covers one file.** A repeated event in another file passes this
check. Its record type determines whether it adds a row.

Normally the node deletes the file on confirmation. At the
[byte ceiling](#the-ceiling-and-the-account-of-losses) it drops new event
batches and keeps queued files. [The Freeze](#the-freeze) discards the queue
and suspends collection. [Crashes can also lose events](#settled--do-not-reopen).
Raw analytics rows do not expire automatically.

### 1. Following a link from an email

nginx can serve the landing page itself. The app can replace the URL and
reopen its socket independently. `bootHilos` reads how the document was loaded
and sends that arrival through `HilosConnection.sendAnalyticsEntry()`. A caller
can also use the method to send an entry of its own.

- The sender carries an `entryKey`, a candidate external `referrerDomain`, and
  the five UTM labels `utmSource`, `utmMedium`, `utmCampaign`, `utmTerm` and
  `utmContent`.
  The server ties the accepted entry to the WebSocket connection that received
  it and stamps `ts` in Unix milliseconds at receipt.
- The [wire protocol](../frontend/wire-protocol.md#browser-analytics-entry-febe)
  defines normalization of the referrer against the socket's Upgrade Origin
  and of each UTM label. Missing, empty or invalid source fields become `null`
  independently. An entry with every source field `null` is valid.
- The journal receives only the fixed entry fields. It does not receive a full
  URL or its unlisted parameters, extra frame fields, request parameters or an
  action body.
- With analytics disabled, a socket locked out by the current protected-mode
  check, or collection held by a freeze, this frame does not produce an entry.
  The sender returns `true` when it hands the frame to the socket.
  Delivery and journal recording are unconfirmed.
- Each independent arrival gets an `entryKey` made from 16 random bytes.
  Redelivery after reconnect uses that same key, even on another node. The
  next arrival through the same link gets a new key.
- A repeated `entryKey` leaves one row. The row keeps the whole entry and its
  connection from the earliest server receipt time; a repeat at the same time
  leaves the stored row in place. File order, load time and browser click time
  are not comparison inputs. A new arrival with a different key is a separate
  row, even in the same browser session.
- The entry stays linked to its WebSocket connection. The ordinary connection
  attachment and session-rename handling can resolve that link later and keeps
  it through token rotation and a session merge.
- An entry does not confirm a participant, create a `person_event`, sign a
  person in, open a page or start a visit. Personal copies remain based on
  confirmed `person_event` rows; a shared browser session gives no access to an
  earlier guest arrival or another person's activity.
- The first welcome a document receives decides whether its arrival is read.
  When that welcome enables analytics and protected mode is not active, the
  browser reads its own navigation record of the load and `document.referrer`
  once. The record keeps the landing URL after the app has replaced it.
  Otherwise neither is read, and a later welcome does not bring the arrival
  back.
- Only a load of type `navigate` is an arrival. A reload, a return through
  history, a referrer on the document's own host and a load without a usable
  navigation record are not. A link with `utm_medium=email` and no known
  referring domain is an arrival. Resource requests and navigation inside the
  app add none.
- The key and the normalized fields stay in the memory of that document. Each
  later connection whose welcome enables analytics is given the same entry
  once, on another node too. A connection that does not enable analytics is
  given nothing. No timer repeats a failed send, and an arrival that reached no
  connection is lost with its document.

### 2. Four HTTP requests without a session token

Each request handled by the Hilos HTTP router produces one `api_request` at
completion. The first gets a normal response, the second a 404. The other
two wait for an agent. The third records the agent's response status. On the
fourth the client leaves first, so the status is `null` and a late reply adds
nothing.

The four rows keep the request key, method, path, status, duration and source
start and finish times. The collector omits arbitrary parameters and the body.
Replaying a `request_key` in another file adds no row. Two independent but
identical requests have different keys and give two rows.

For a POST routed to an agent, the router starts the analytics description from
the incoming HTTP request before it builds the agent DTO. The parked connection
keeps that description, so it may retain the incoming session token even when
the POST DTO carries `sessionToken: null`. The request is journaled once on its
reply or on connection close before a reply; a close has a null status and a
late reply adds nothing. The POST body, route and query parameters, values of
headers selected only for delivery to the agent, and response body and headers
are not recorded. `User-Agent` and `Accept-Language` follow their existing
analytics handling.

Without a valid token, `browser_session_id` is null and the request row keeps
the client details itself: the available `User-Agent` and `Accept-Language` as
dictionary values and the address in `ipv4` or `ipv6`. Each detail is stored on
its own, and one the request did not bring stays null. The address follows the
[trusted proxy rule](auth-throttle.md#which-address-the-ip-scope-counts) and is
resolved for every request anew, so two requests on one kept connection may
carry two addresses. The details are fixed when the request arrives, so all four
outcomes above carry them. Recording the request creates no visitor, session,
account, bot flag or personal export entry.

With a valid token the browser and languages belong to the browser session, and
these columns of the request row stay null. The collector puts no address into
such a record.

A request the router refuses for its `Host` or `Origin`
([421 or 403](../../new-project/installation-addresses.md#http-and-websocket-response-summary))
is one `api_request` with that status and no token, even when the request brought
one. Its row keeps the client details itself, and loading it opens no browser
session.

A `POST /mcp` that reaches Site and passes the outer `tools/call` checks
gives analytics one [call fact](site-mcp.md#what-analytics-counts) alongside
the HTTP accounting. Site records the tool outcome and uses its own
server-established caller, which is a guest at the public entry even when
the incoming HTTP request carries a browser session cookie.
Lists, negotiation and malformed RPC messages produce no call facts.
The [HTTP entry test](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L218)
checks the received fact with and without a cookie. The fact enters by
[`AnalyticsCollector::logMcpCall()`](../../../framework/backend/Core/Analytics/AnalyticsCollector.php#L235),
which hands it to the receiver passed to the constructor and writes
[no journal record](../../../framework/tests/Unit/Analytics/AnalyticsMcpCallTest.php#L99).
The base facade creates its default collector without a receiver. On an
allowed shop cluster stand, the shop supplies a local receiver when no
collector was passed. The receiver writes fixed markers to the Site agent
log for the [stock check](site-mcp.md#shop-cluster-stock-check).
Collect, store and report these facts (not in the code yet — HIL-2346).

For a test probe, generate a `probeId` from 16 random bytes as lowercase hex
and send one `GET /_hilos-test/analytics/<probeId>` with `User-Agent: HilosTest/1.0`
and `Accept-Language: en-US,en;q=0.8`. Name an address from `HILOS_ORIGINS` in
`Host`: any other gets 421 instead of the 404 below. Omit the token, cookies,
query, body and `X-Real-IP`. The path has no registered route. The router
returns 404 and records the path with its own request key. Use a direct HTTP
connection to the chosen node on the stand network and take the source address
from the local end of that connection.

The analytics agent looks for that exact path in the loaded rows. It expects
lowercase hex SHA-256 of the 32 ASCII bytes of `probeId`, a zero byte and the
address as four IPv4 or sixteen IPv6 network-order bytes.
In the stand's CLI container, set `HILOS_DAEMON_HOST` to the chosen node's
address and run the check with the same identifier and digest:

```text
php backend/Bootstrap/cli.php test:analytics:sessionless-request "$probeId" "$expectedIpSha256"
```

The command sends only `probeId` and the digest; it accepts no raw address,
alternate path, time window or visitor filter. The reply gives `absent` for no
row, `duplicate` for two or more, and `match` when the single row carries the
expected method, status, headers and address with no browser session. Any
other single row gives `mismatch`.

The CLI prints one JSON line, for example `{"result":"match"}`, and exits 0
for each recognized observation. Only `match` satisfies the probe. Missing,
extra or invalid arguments and undeclared options exit 2. A missing or
invalid channel configuration exits 3. A refusal, missing reply or invalid
reply exits 1.
Diagnostics go to stderr and these errors produce no JSON result. The command
and its test-only gate are listed under [Analytics sessionless request
probe](../cli/commands.md#analytics-sessionless-request-probe).

### 3. Saving two settings

The page router records an authenticated action as a `person_event` after the
access checks and before the handler. That attempt can survive a refusal.
With Change Log enabled, triggers journal writes to `hilos_setting` and one
[receipt](change-log.md#the-receipt) can cover several keys. A saved setting has
an analytics event of its own, `setting_change`, apart from both:
`AnalyticsSettingChangeSubscriber` hears the settings collection on the source
bus, as a reaction ([../orm/transactions.md](../orm/transactions.md)).

- After commit, the process that wrote the settings emits one event per
  changed row even with Change Log off, recording only the source time, key
  and operation without old or new values.
- The operation is what happened to the stored row: `create` for the first value
  under a key, `update` for another value, `delete` for a reset to the default
  and for the deletion of an obsolete key.
- The rule covers forms, commands, resets, deletion of obsolete keys and
  presets: the subscriber hears the collection and knows no door.
- If independent writes succeed in part, only committed changes produce events.
- Refusal, cancellation, rollback, an unchanged retry and applying a copy on
  another node each produce zero such events, even with a recorded attempt.
- When one preset changes two keys under one receipt, each changed key has its
  own analytics event. The setting that stores the chosen preset is a key like
  the others and has its event when it changes.
- An update names only its row, so its key is read after the commit. When the
  same transaction also deleted the row, only the deletion has an event. When the
  read fails, the update has no event and the process logs an error; the setting
  stays saved.
- For this two-key save, Change Log gives one receipt; the **Changes** report
  specification counts receipts (HIL-2343), so the save contributes one count.

`test:analytics:setting-changes <settingKey>` counts loaded create, update and delete rows for the exact key. Facts still in a node's journal are excluded.
Start on a fresh stand with no earlier writes to the key, or after independently confirming that all earlier facts for it have loaded. Save a snapshot with `test:settings:snapshot <key>` and take the baseline count.
Use `test:settings:write <key>=<value>` to write a changed value, then repeat that write. Writing the same value again produces no new analytics fact.
Exclude other writes to the key from the baseline through the second observation. Rotate with `test:analytics:rotate` on the settings-library node, then repeat rotation and poll until the count is one above baseline. Run `test:settings:restore <snapshot-json>` after that second observation because restoration can add a fact.

### 4. One browser session on two networks

A browser session opens a WebSocket from `192.0.2.1`, then reconnects from
`2001:db8::1`. Two distinct `accept_key` values give two rows. Ordering by
`opened_ts` shows both addresses in that order even if the second opening
loads first. For each key, the opening supplies the address and source time
and the attachment supplies the browser session. Either can arrive first or
repeat without adding a connection.

At the [WebSocket handshake](auth-throttle.md#which-address-the-ip-scope-counts),
an unavailable TCP peer leaves the address unknown. Use a valid `X-Real-IP`
only from an immediate peer in `HILOS_TRUSTED_PROXIES`. Otherwise use the
known peer's address. `X-Forwarded-For` plays no part. Frames reuse the
handshake address. The loader understands `ws_connection_ip_change`, but the
framework has no live observer checking the address on each frame.

### 5. A guest's page views and a sign-in

A guest opens a page, changes its parameters twice and signs in. The tab comes
back on another socket, asks for the same page again and then changes the
parameters once more. One journal record of a change is delivered twice.

| Frame | Page session and view | Row in `hilos_analytics_page_view` |
|---|---|---|
| Subscribe, `open`, room `a` | first, view 0 | `open`, room `a` |
| Update to room `b` | first, view 1 | `change`, room `b` |
| Update to room `c`, its record delivered twice | first, view 2 | one, `change`, room `c` |
| Subscribe on the new socket, `repeat`, room `c` | second, view 0 | none |
| Update to room `d` | second, view 1 | `change`, room `d` |

These are four views under one `page_opening_key`, each with the moment its
frame was parsed. The guest's three stay with the guest's connection. The current
parameters of the first page session are room `c`, those of the second room `d`.
The rows name no person: whose views they are is not decided here.

### Privacy, personal copies and restore

The separate [account access log](access-log.md#what-is-written) keeps sign-ins
and new addresses of signed-in sessions for 12 months under its own rules.
A Privacy deviation from `standard.access_log` disables that log and one from
`standard.session_data` stops sessions from keeping an address.
Analytics requires the [current Privacy revision](legal-documents.md) to
declare a deviation from `standard.deletion`. Startup checks for it without
interpreting its text. Publish updated notices before expanding collection.

Keep stored IP addresses off the analytics screen
(see [What the screen never shows](#what-the-screen-never-shows)).

- **Account deletion** removes the person's access log. Analytics retains
  the numeric user id, events and addresses. The erasure catalog classifies
  visit snapshots, records, events, anchors, holds, user traces and slices
  as retained traces.
- **[Personal export](data-export.md#building-and-restarting)** with analytics
  enabled selects `person_event` rows by the authenticated actor's `user_id`,
  including accounts merged into the requester even indirectly. A shared
  browser or a match on [the last person to sign in](#whose-browser-session-the-screen-names)
  is insufficient. Browser entries do not create `person_event` rows or enter
  the personal copy. Setting changes name no person and do not enter it either;
  nor do connections, with their node, launch and bounds of presence. Page views
  stay out too, before a sign-in and after it, with their keys and parameter
  values: the page names and parameters in the analytics parts come from the
  selected `person_event` rows, and a view creates none.
  An actor-evidence row confirms an accepted attempt; it does not attribute an
  archive row. Attempts and their actor evidence stay out. A takeover action
  belongs to the authenticated administrator for export. The administrator's
  archive row carries the target separately as `subjectUserId`. Only the actor
  and merge history select the rows, so the takeover adds nothing to the
  target's copy. The copy omits the `actionKey` and `pageKey` fields and their
  values, as well as the action body.
  Guest activity, another person's activity and HTTP requests without a session
  stay out. The export does not read visit storage.
- **[Anonymized restore](backup-anonymization.md)** nulls the addresses of
  connections and HTTP requests, masks User-Agent and language strings, hashes
  session tokens, aliases and connection keys, and removes
  `hilos_analytics_browser_entry`, `hilos_analytics_page_view`,
  `hilos_analytics_user_action_actor` and
  `hilos_analytics_person_event` entirely. It keeps the attempt rows with their
  random `action_key` and captured `page_key`, including null, and the
  page-opening rows with their random `session_key`. Purging actor evidence and
  personal events removes those rows and their copies of the action key.
  `hilos_analytics_setting_change` and `hilos_analytics_ws_run_end` hold nothing
  personal and are kept as they are. So are the node, the launch key and the
  moments of a connection: a restored connection still finds the end of its launch.
  Restore empties `hilos_analytics_journal_progress`, although it names no
  person: the copy has lost input its moments were proven for. Every node is
  unknown until it [proves its journal](#proven-progress-of-a-journal) anew, and
  the shared moment is null until all of them have.
  Restore empties the visit input table, including its guard, and removes all
  snapshots, records, events, anchors, holds, user traces and slices. Whatever
  takes the guard first puts it back: usually the first step of the new writer,
  which stores the [keys of its exchanges](#proven-progress-of-a-journal) under
  it, otherwise a counted loss, a new [input mark](#visit-input-marks) or the
  next publication check.
  Restore keeps the visit head, including the next visit number.
  After `PURGE` a previously ready head has no marker. Both ordinary visits
  and [interval reads](#visit-storage) return `unavailable`, including a
  continuation from before the purge. This supplies no evidence of an empty
  period. The next writer walks the surviving sessions from the beginning
  and allocates from the retained counter. Read the new publication under
  the usual [marker and transfer checks](#reading-a-publication).

When adding fields, [classify them](backup-anonymization.md#adding-a-table-or-a-column)
and provide compatible anonymization in the same schema change.

The collector omits bodies from new actions and signals without rewriting
older rows. Leave missing data unknown in existing rows and pending files
across the upgrade. For example, if a file from the previous build contains
one sessionless request without an IP, loading it and retrying it leaves one
row with the address still unknown.
This example does not imply support for arbitrary older formats.

## The Records

A line is one JSON object and a line break, encoded with
`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`; the keys live in
`AnalyticsJournalRecord`. `ts`, `startedTs` and `openedTs` are unix milliseconds
at the source, never at the writer. A `key`, `pageKey`, `userActionKey` or
`apiRequestKey` is 32 lowercase hex characters, drawn by the process
(`RandomHelper::hex(16)`) and stored as `UNHEX()` in its binary key column.
`actionKey` copies the `key` of a `user_action`.
`pageOpeningKey` has the same form and names one opening of a page: the key the
browser drew for it, or the `key` of the page session itself when the frame gave
no usable one.
`entryKey` is a browser-provided 32-character lowercase hex key. In a
`browser_entry` record, `ts` is the receiving server's millisecond receipt time.
In a `setting_change` record, `key` names that one change, `setting` is the key of
the setting and `operation` is `create`, `update` or `delete`.
`runKey` names one launch of a node's master: 32 lowercase hex characters, drawn
once in the life of that process and written into every opening it records.

```
{"t":"journal","v":2,"node":"<nodeId>","openedTs":…}             first line of a new file, by the journal agent
{"t":"worker_session","key","workerIndex","monopolistic","startedTs"}
{"t":"worker_session_stop","key","ts"}
{"t":"agent_session","key","workerKey","agentType","agentIndex","startedTs"}
{"t":"agent_session_stop","key","ts"}
{"t":"agent_user_action","agentKey","userActionKey","signal","payload","ts"}
{"t":"agent_system_signal","agentKey","signal","payload","ts"}
{"t":"agent_cron_signal","agentKey","cron","payload","ts"}
{"t":"worker_system_signal","workerKey","signal","payload","ts"}
{"t":"api_agent_action","apiRequestKey","agentKey","signal","payload","ts"}
{"t":"ws_connection_open","acceptKey","ip","ts","runKey"}
{"t":"ws_connection_close","acceptKey","ts"}
{"t":"ws_run_end","runKey","ts"}
{"t":"ws_connection_ip_change","acceptKey","ip","ts"}
{"t":"page_session_open","key","acceptKey","page","params","ts","pageOpeningKey","pageViewKind","viewNo"}   the last three together or not at all
{"t":"page_session_update","key","params","ts","pageOpeningKey","pageViewKind","viewNo"}                    the last three together or not at all
{"t":"page_session_close","key","ts"}
{"t":"user_action","key","acceptKey","pageKey","action","payload","ts"}
{"t":"action_actor","actionKey","actorKind","userId","subjectUserId","ts"}
{"t":"api_request","key","sessionToken","method","path","params","userAgent","acceptLanguage","ip","startedTs","status","durationMs","ts"}
{"t":"browser_entry","entryKey","acceptKey","ts","referrerDomain","utmSource","utmMedium","utmCampaign","utmTerm","utmContent"}
{"t":"ws_connection_attach","acceptKey","sessionToken","userAgent","acceptLanguage","ts"}
{"t":"browser_session_rename","oldToken","newToken","ts"}
{"t":"browser_session_identity","sessionToken","identityType","identityValue","ts"}
{"t":"person_event","sessionToken","userId","subjectUserId","sessionId","eventKind","action","page","params","ip","ts","actionKey"}   the last field only for a keyed action
{"t":"setting_change","key","setting","operation","ts"}
{"t":"loss","reason":"<AnalyticsLossReason>","events":n,"fromTs":…,"toTs":…}
{"t":"journal_end","events":n,"closedTs":…}                   last line of a ready file
```

The master's synchronous signal meta carries `userActionKey` or `apiRequestKey`.
When the collector returns a key for a browser action attempt, the accepting
master reads identity from the project's in-memory connection registry. A
settled identity on a current row confirms the context. A session-stage row also needs a
positive session id. A settled guest in a project without a registry is
confirmed as well. The master adds `userActionContextTs` (confirmation time in
Unix milliseconds), `userActionContextUserId` when a person is known, and
`userActionContextSessionId` when a session is known. These fields travel in
the internal action meta alongside `userActionKey`, including across nodes and
while the action waits for delivery. Without an attempt key the master
skips the identity read. An agent response carries the correlation key in its
journal record. The action context travels only with the inbound action.

A parked HTTP request keeps its `api_request` description on the originating
connection, but does not keep synchronous agent-action capture while it waits.
Older journal files may contain a masked object payload or null. Newly collected actions and signals
always write `payload: null`. An old payload that cannot be encoded travels as
null and counts as `payload_dropped`.
The master's `ip`, `pageKey`,
`params`, `sessionToken`, `userAgent`, `acceptLanguage`, `status` and `durationMs`
are nullable where their builders say so. An `api_request` has an `ip` only
without a `sessionToken`; a record that lacks the `ip` key altogether is read as
one with an unknown address.

**An action's page is the page of the frames before it.** In the connection
journal (`page_session_*` and `user_action`), an action belongs to the last page
its connection subscribed to before the action's frame, in frame order, while
that page is still open. The master records a page session's open, update and
close where it parses the connection's frames (`WebSocketClient::onFrame()`),
the same place it records the action. Its signal queue cannot keep that order:
it parks a subscription to a page whose instance is the person until identity
arrives, while actions pass. An update or a leave applies to the page it names
only while that page is open on the connection. A frame naming another page is
skipped, as the subscription registry skips it, so the next action stays on the
page the master routes it to. A subscription the master later refuses still
opens a page session. The owner settled the frame-order rule on 16.10.2026 and
the skip on 17.10.2026.

An action before the first subscription of its connection legitimately has
`pageKey: null`; so does an action after that subscription closes and before
another opens. It inherits no page from another socket, and a later subscription
does not rewrite the earlier action. The SDK ensures that the current socket's
subscription is sent before Continue
([session-token rotation](../frontend/wire-protocol.md#session-token-rotation-hil-582));
it does not repair the journal after the fact. The owner approved this SDK
ordering on 18.10.2026.

**A page session numbers its views.** A subscribing frame may say which opening
of the page it belongs to and why the page is asked for: the pair
`pageOpeningKey` and `pageViewKind`, described under
[Page subscriptions](../frontend/wire-protocol.md#page-subscriptions-01). The
browser sends no number and no moment. The master puts the pair into the record
of the opening as view 0, so view 0 may be `open`, `change` or `repeat`; a frame
without a usable pair is an `open`. Every update the open page accepts is the
next view of the same opening. `ts` is the moment the master parses the frame.

An update's record carries the whole parameters it leaves the page with, not the
frame's own: the master lays the frame's map over the top level of the current
one, as the page subscription does, and an absent or empty map changes nothing.
The update is a `repeat` when the parameters stay as they were and a `change`
otherwise. `AnalyticsCanonicalMap` holds that comparison: the order of map keys
does not count at any level, while the order of a list and the type of a value
do. The writer's JSON dictionaries keep their keys in the same order.

A `repeat` shows nothing new. An opening of that kind still opens its page
session, and a `repeat` of either form still proves the connection present. A
return to earlier parameters is a `change` like any other: A, then B, then A
again are three views, even within one millisecond.

The master writes the three fields in every `page_session_open` and
`page_session_update`. A record with none of them comes from a build that did not
number views, and [the loader](#loading) reads it by the rules of that time.

The receiving worker writes `action_actor` when a page or agent action reaches
its ACTION handler, before the action hooks and access checks. Its six fields
are required, and `ts` is the master's confirmation time from
`userActionContextTs`. A confirmed guest gives `guest` with two null ids
regardless of the presence of a session id. A confirmed person without a
session id gives `account` with their `userId` and a null `subjectUserId`.
When the context names both a person and a session, the worker reads that
session by id. If it still names the confirmed person, a distinct
impersonator gives `takeover` with the administrator as `userId` and the
confirmed person as `subjectUserId`. The same session gives `account` when
its impersonator is absent or matches its user.

A missing attempt key or an absent or malformed context leaves the attempt
without evidence. The same applies when a confirmed person's context names
a session whose row is missing or now names someone else. The worker logs
session read and evidence enqueue exceptions for the agent and continues
the action. The collector accounts for records lost during a freeze by its
usual rules.

A repeat delivery uses the original key and confirmation time. An unchanged
session verdict yields the same evidence. A session that has changed owner
yields no new evidence, and a different valid verdict is handled by the
[loader's conflict rule](#loading).

`person_event` is written only when the source has a proven authenticated actor.
Its `userId` is that actor, not the last user of the browser. During a takeover
it names the administrator and `subjectUserId` names the account they act in.
Kinds are `sign_in`, `sign_out`, `takeover_start`, `takeover_stop`, `page_open`,
`page_update` and `action`. Page events keep route params. Action events keep
the action name and omit the body. For page and agent actions, the router
keeps the original attempt key through the waits for connection identity and
for throttle verdicts. The action event carries it as `actionKey` whenever
the worker received a valid key, even if the attempt has no actor evidence.
Page and session events omit the field.
A rejected page subscription, a rights reassessment or a resend is not another
page open. The session holder announces identity events after commit.
The page router records actions after its access guards and before the handler,
so an admitted action remains an event even if the handler later refuses it.
At that point the router resolves the current authenticated actor and
timestamps the event. The actor and moment can differ from what the master
confirmed at frame acceptance.

`ws_run_end` says that the launch had ended by `ts`. It counts as an event in
[the account of losses](#the-ceiling-and-the-account-of-losses). Neither it nor
an opening names a node: the loader takes the node from the file. An opening
without `runKey` loads with its launch unknown. Both belong to journal version 2.

**A batch stands on its own.** It opens with the description of every session its
records name — the worker first, then the agents — so a batch lost on the way
loses only its own events, and no later event of the same agent is orphaned. A
session just opened is described in the next batch even if nothing happens in it.

**The journal does not write about itself.** The collector skips the agent
sessions of the journal, source writer and visits agent and the signals
delivered to them. Otherwise each batch could produce a record of itself.

## Loading

`AnalyticsJournalLoader` loads one file in one [transaction](../orm/transactions.md)
on the primary database. It applies the records in order, flushes buffered facts
in portions of up to 500, records losses and inserts the receipt in
`hilos_analytics_journal_file`. The pair of effective `node_id` and `file_name`
is unique. The loader writes the [visit input marks](#visit-input-marks) with
that receipt's id before committing.
An older standalone ready file may still have `node: ''` in its
header; the loader reads it without rewriting it and also checks an old empty-ID
receipt before loading it again. A file already marked is only confirmed again: a
lost confirmation or a writer that moved writes nothing twice. If two writers
pass the receipt check, the unique key rejects the second insert. A database
failure rolls back the file's changes, receipt and marks together. The same
writer or its replacement can retry the file. A receipt speaks for its one file
and not for the files before it, whatever its `loaded_ts` and the number in the
name. The [proven progress](#proven-progress-of-a-journal) of the node does that.
`AnalyticsStore` writes the raw facts and stages one `AnalyticsVisitInputBatch`
per file. Section SELECTs live in `AnalyticsSectionReader`, personal-export reads
in `AnalyticsPersonExportReader`, connection evidence in
`AnalyticsWsConnectionReader`, and visit input facts in `AnalyticsVisitFactReader`.

- A session description is an upsert on its key — a repeat costs nothing; a stop
  stamps `stopped_ts` once.
- A connection opening, its browser-session attachment and its close upsert the
  same unique `accept_key`, in any order. The opening supplies the address, its
  moment, the launch key and `node_id`, the node whose file is loading; the
  attachment supplies `browser_session_id`, the close `closed_ts`. If the
  attachment or the close is loaded first, its source time temporarily occupies
  `opened_ts`; a later opening replaces that time and keeps the rest. The
  temporary value is not evidence of when the connection opened: a row without
  `node_id` has no proven opening. A page or user action whose connection is
  still unknown is skipped as `unknown_connection`.
- Once an opening is loaded, its row belongs to that source. An opening of another
  node or launch, and a close or a sign of presence from another node, leave it
  as it is. A repeated opening from the same source adds no row.
- `last_present_ts` is the last moment the connection is proven to have been there.
  The opening sets it; a page opening, a page update, a user action, a browser
  entry and an address change raise it, and it never moves back. A page close, a
  close, an attachment, the records of a worker, actor evidence and personal
  events do not raise it. A late page opening uses the moment in its frame.
  A repeated page opening or user action contributes presence only if its
  connection and moment match the saved fact.
  Filling in an attempt's page reference adds no presence of its own.
- `ws_run_end` keeps one row per `(node_id, run_key)` in
  `hilos_analytics_ws_run_end`, with the earliest moment as `ended_by_ts`. It
  closes no connection: a launch that ended does not say when a browser left.
- Page sessions, user actions, API requests and setting changes upsert by
  process-drawn key; repeating their record in another file adds no row. A
  page-session update does not add a page-session row. A close finds its key. An
  address change compares the stored current address, including a previous change
  loaded in another file.
- `hilos_analytics_page_view` keeps one row for each `open` and `change`: the key
  of the page session in `page_key`, `view_no`, `page_opening_key`,
  `page_view_kind`, a reference to the page-parameter dictionary and the source
  moment in `created_ts`. A `repeat` adds no row. The table is unique on
  `(page_key, view_no)`, and a record delivered again leaves the stored row as it
  is, its moment and parameters included.
- A view reaches its connection only through the page session whose `session_key`
  equals its `page_key`, so a token rotation or a merge of browser sessions
  rewrites no view. There is no foreign key between the two: an update may load
  before the opening of its page, and its view is stored at once and stays
  without a connection until that opening arrives.
- `page_opening_key` can come from a browser and is no evidence of its own. It
  ties the views of one opening across the connections of a tab only within one
  resolved browser session and one page, and only where the `open` view itself is
  stored. It is not unique, does not join two tabs or two browser sessions and
  does not name a person.
- The current parameters of a page session, `page_params_id`, are those of its
  stored view with the largest number; a view without parameters leaves none. The
  writer settles them after storing the views, for the page sessions whose
  numbered opening or change it has just loaded. So a late record adds history
  without bringing older parameters back, and a late opening takes the parameters
  of a later view already stored. A page session without a stored view is left as
  it is.
- An opening or an update without the three view fields adds no view, and such an
  update replaces `page_params_id` of its loaded page session at once. A record
  with only some of the three or an invalid one, an opening numbered other than 0,
  and an update numbered 0 or of kind `open` are skipped as `malformed`; the loader
  goes on with the file. An opening whose connection is unknown is skipped with
  its view.
- A new attempt stores its captured `pageKey` in `page_key`. Its
  `page_session_id` stays empty until a saved opening matches both that key
  and the attempt's connection. Loading or replaying an opening fills only
  empty references that match the saved opening's key and connection. An
  explicit null stays null, and older attempts with a null `page_key` keep any
  reference already stored. Replaying a keyed attempt preserves its captured
  key and original connection and moment.
- `action_actor` stores one row per `action_key` independently of the attempt
  and its connection. An equal repeat keeps the kind and both ids. A disagreement
  in any of the three stores `conflict` with both ids null. Further evidence
  keeps the conflict, which leaves the author unknown. The row keeps the earliest
  confirmation moment in all cases. To read the evidence alongside an attempt,
  left join `hilos_analytics_user_action_actor` to `hilos_analytics_user_action`
  on `action_key`. The two facts may arrive in either order. Evidence alone
  creates neither an attempt nor a personal event.
- A personal action with an `actionKey` keeps the first row written under that
  key. Unkeyed personal events remain separate. A missing or invalid evidence
  field, an invalid combination of kind and ids, or an unexpected evidence
  field is skipped as `malformed`. For personal events, an explicit null or
  invalid `actionKey`, or a key on a kind other than `action`, is likewise
  `malformed`. The loader continues with the remaining records.
- A browser entry upserts by its `entryKey`. If a repeat has an earlier `ts`,
  the store replaces the connection and all source fields together; an equal or
  later `ts` leaves the stored row in place. File order, load time and browser
  click time are not comparison inputs. The row points to the connection named
  by `acceptKey`; its ordinary session attachment and rename handling can
  resolve the session later and preserve the link through token rotation and a
  merge. An unknown connection is skipped as `unknown_connection`.
- `browser_entry` is part of journal version 2. Every field listed in
  [The Records](#the-records) is required, including explicit `null` for
  unknown source fields. The loader requires a nonempty `acceptKey` of up to
  100 characters, an integer `ts` in Unix milliseconds and canonical
  `entryKey` and source values as defined by the
  [wire protocol](../frontend/wire-protocol.md#browser-analytics-entry-febe).
  The Origin comparison has already happened at receipt. The loader checks
  canonical form without consulting Origin again. It skips a record with
  a missing or invalid field as `malformed` and continues reading the file.
  Loading an older v2 file leaves it as written and does not infer a browser
  entry from its other records.
- `setting_change` is part of journal version 2 as well. All five fields are
  required: a `setting` of 1 to 100 characters and one of the three operations.
  A record with a missing or invalid field is skipped as `malformed`.
- Agent facts carry cause keys. Before each multi-row insert, the writer looks
  up known causes in one select per key column of that portion. An unknown cause
  leaves its fact's id column null while the fact stays. Inserting the cause
  later updates those facts by key where their id is null.
- For a record that needs a browser session, the writer looks for a cached
  session or a row under the supplied token. If neither exists, it follows
  up to eight stored aliases. When the chain resolves, the record uses the row
  for the final token, creating it under that token if it is missing.
  A rename A→B records an alias and uses B's resolved destination, with the
  same hop limit. If A has a row, the writer renames it to the resolved token
  when the destination has no row, or merges it into the destination's row
  when the two rows are distinct. The merge moves connections, requests,
  person events and User-Agent and Accept-Language history to the destination.
  It keeps the earliest first-seen time and the latest of both last-seen times
  and the rename time.
  It prefers the destination's identity and current header values where present,
  uses A's where missing, and updates cached entries for the merged rows.
  With no row under A, the rename records the alias without creating a session
  row. With A→B→C already recorded and no row under A or B, a later attachment
  under A reuses the row under C if present and creates it under C otherwise.
  Loading does not calculate [browser visits](#browser-visits).
- `hilos_analytics_person_event` stores the actor id and source time without a
  foreign key to `hilos_user` or `hilos_session`. Its browser session, action,
  page and params references use the existing analytics dictionaries. Account
  deletion leaves the numeric actor, events and network addresses in analytics;
  anonymized restore purges the table whole. There is no automatic raw-analytics
  expiry yet (HIL-1402).
- `last_seen_ts` of a browser session never moves back: the batches of different
  processes arrive out of order.
- What cannot be applied — the half line a machine crash left, an unknown type,
  an unknown session key, an unknown connection or a value too wide for its
  column — is passed over and counted, and the writer says it in one
  warning per file. A file is never refused for its records: one poisoned file
  would stop its node's journal for good.
- A `loss` record becomes a row of `hilos_analytics_loss` with the id of the
  node whose file carried it. `journal_end` is a file summary and is not loaded.
  Loader skips and lines the journal reader omitted as too long each become loss
  rows in that file's transaction. Their period runs from its `journal` opening
  to its `journal_end` closing; without an end it ends at opening, and without a
  valid opening it uses the load moment. The file mark keeps these rows from
  repeating. The current skip reasons are `malformed`, `unknown_type`,
  `unknown_session` and `unknown_connection`; a rename conflict is not a loss.
- The numbers the store learns inside the transaction enter its cache only at the
  commit: a number born in a rolled-back transaction never names a row later.

### Visit input marks

The cluster writer collects distinct changes across all fact portions of a file.
It uses the affected rows of individual writes and checks which connections
advance their presence and which pages change parameters under lock. After the
final flush it resolves outstanding connection, subscription and actor keys
in groups of up to 500. A view can precede its subscription, actor evidence can
precede its attempt, and both can precede attachment. A missing link leaves the
fact stored. The later opening, attempt or attachment supplies its own change.

Each mark in `hilos_analytics_visit_input` carries the receipt id and one reason.
The source keys stay out of the table.

| Kind | References and cause |
|---|---|
| `session` | One browser session id for a change to the session, its identity, personal events, connections, subscriptions, views, attempts or actor evidence. A token rotation in place keeps this id. |
| `merge` | The old id captured before deletion and the id of the surviving session. Successive merges keep each pair. |
| `move` | The previous and new session ids of a connection reassigned between live sessions. |
| `run` | The id of a new or corrected launch end. Loading it reads no list of connections. |

On the first resolved change, `AnalyticsVisitInputBatch::lockGuard()` inserts
or locks the row with id 1 on the primary connection. The transaction holds
that lock before any mark gets an id and through commit or rollback. A second
writer cannot publish a higher id while a lower one is uncommitted. Ids can
have gaps. The guard itself carries no receipt and counts as no work. A
counted loss takes the same guard before it gets its number, so losses commit
in the order of their ids even from a file that leaves no mark.

The batch writes up to 500 marks per insert. Commit and rollback both discard
the batch. After commit, `AnalyticsJournalLoadOutcome::visitInputId` gives the
last id written for this receipt. A file without marks and a replay of an
accepted file both return null for this field. Loading reads no visit history.

The writer queues `analytics_journal_loaded` for the node first. With a new
mark it then sends `analytics_visits_changed` to `hilos_analytics_visits`
without a node or index. `AnalyticsVisitsChangedSignalData` carries one
integer `inputId` greater than 1. A send failure is logged. It causes no
repeat of the file or its confirmation. The notice only wakes the agent.
The [next pass](#publishing-a-generation) captures its own cutoff on PRIMARY
and finds retained work even if a notice was lost.

## Across Nodes

Files of **one** node load in their numbered order. Between nodes there is no
load order: the writer visits waiting, online nodes in a round, one file per node.
The files of different nodes can cover overlapping time spans, each file is one
transaction, and their clocks can differ by milliseconds. Every cross-node pair
works in either order: opening ↔ session attachment, user action ↔ agent answer,
HTTP request ↔ agent action, and token rotation ↔ an event under the old token.
The second cause/answer record to arrive completes their link.

The writer learns nodes and connectivity from the node-local `hilosClusterNodes`
register, not from a file name or its own placement. On start it asks every online
node. A changed online row or an `analytics_journal_ready` notice makes that node
waiting again. The notice has no acknowledgement of its own. The journal agent
sends it at a rotation and at a start that finds ready files. It also calls a
writer it needs and does not hear, which is while it has no key to report under
or a cut still waits for confirmations. The first such call leaves at the first
step after a start that sent no notice, the next ones 15 seconds after the last
read, accepted confirmation or notice. The pause is longer than the 10 seconds
after which the writer gives up a read. With a key and no unfinished cut a quiet
node sends no notice.
If a node falls offline during a read, the incomplete file is discarded and
read from zero after the node returns. A silent node gets one warning until it
answers again. Late portions from another node, file or offset are ignored.

A journal line may be at most 128 KiB. A larger legacy payload is removed at its source
while its event stays; a record still too long without payload is dropped. A
legacy long line is read to its end by the journal agent, then omitted with one
warning for that portion. The limit keeps a portion safely inside the peer link's
8 MiB outgoing buffer even when an older unbounded browser action carried the payload.

### Proven progress of a journal

A node proves one thing, within the limits at the end of this section:
everything its journal had accepted by a moment of the node's own clock is in the
database, or registered there as a loss. The writer keeps the latest such moment
in `hilos_analytics_journal_progress`, one row per node. No other agent writes
that table.

| Column | What it says |
|---|---|
| `watch_key` | the current exchange between the writer and the node |
| `covered_through_ts` | the proven moment, inclusive, on the node's clock |
| `confirmed_ts` | when the writer took that proof, on the writer's clock |
| `quiet` | whether the journal was empty at the proven moment, and at no other |
| `gap_file` | the file that vanished without a receipt and holds the moment back |

The moments and `quiet` are null until the first proof and are written together.

**The key of an exchange.** A key is 16 random bytes in lowercase hex. It tells
one exchange from another and protects nothing. A writer draws a fresh one at its
start for every node of the register and of the table, and later for a node it
meets for the first time and for one that comes back from offline. It stores them
under the [visit input guard](#visit-input-marks). What a node had proven and the
file it misses stay as they were.

Reads carry the key as `watchKey`, and a confirmation repeats the key of the read
its file came by. For the journal agent the key of the last read names the
current exchange. A confirmation under another key deletes nothing. A report
under another key moves nothing, and the writer asks that node again with the
current one. While a key cannot be stored, the writer reads the node without it
and the node reports nothing. The writer tries to store it again after 5 seconds,
doubling up to a minute.

**The cut.** The first step under a key can take a cut at once, and each next
one comes no sooner than 10 seconds after the last. After the sync and rotation
of that step the journal agent notes the moment of the step and the names of the
files that hold something unconfirmed: the ready ones, and the open one under the
name it will have once ready.

- With no such file the journal is empty. The report leaves at once with
  `quiet: true`.
- Otherwise the cut waits until the agent has deleted each of those files on a
  confirmation under the current key. The report then carries the moment of the
  cut, not that of the last confirmation. Lines that reach the open file after
  the cut travel with it, and files opened later are not waited for.
- Before that report the agent lists the files again. If the ready ones hold
  fewer bytes than it counted for them, or the listing fails, it logs that and
  drops the cut without a report. The names alone do not prove the lines: when
  the open file vanishes, the next write begins it anew under the same name, and
  its confirmation says nothing of the lines the first one held.
- There is one unfinished cut at a time, and a newer one does not replace it. So
  steady input delays a report only by the files its cut named.
- No cut is taken while a [loss episode](#the-ceiling-and-the-account-of-losses)
  is open, or while a write, sync, rotation, read, deletion or saving of the loss
  counts has failed and not worked since. A failed listing of the files is tried
  again 10 seconds later. None of these passes for silence. A loss already
  written into a file holds the moment no longer than the file does.
- The key and the cut live in the agent's memory. Another key drops the cut. A
  stop and a freeze drop both.

The report is `analytics_journal_progress` with `nodeId`, `watchKey`, `throughTs`
and `quiet`. It is an
[unconfirmed signal](../signals/dto-convention.md#declaring-a-signal-types-delivery):
a later report covers everything a lost one did. The writer moves the stored
moment only forward, only under the key the database names, and only while
`gap_file` is empty. It passes over a report of a node it has paused at a file,
and any report while progress cannot be stored. It remembers none of them, for
the next report replaces them.

**The shared moment.** `AnalyticsJournalProgress::capture()` reads the register
and the stored rows. Every node in either of them is required, reachable or not.
The shared moment is the least of theirs, and null while one of them has proven
nothing or the register names nobody. An unreachable node lets it go no further
than its own moment until it returns and reports. A node that left the register
keeps its row, and nothing removes that row in ordinary work. It limits the shared
moment the same way for good, and leaves it null if it had proven nothing. What
the visits make of this moment is under [Coverage and lag](#coverage-and-lag).

**A file that vanished.** The writer learns of it only when a read is answered
with `gone`. That read asked for the file by name: for the next portion of a file
the writer is reading, for a file it is paused at or for one it already misses.
Or it asked for the oldest ready file, and the file vanished between the listing
and the read. If the receipt of the file stands, nothing is missing. But when a
loaded file leaves the disk before the agent deletes it on its confirmation, the
agent's count of bytes stays too high: a cut that waits for the file is not
settled, and no new one is taken until the agent restarts.

Without a receipt the writer stores the name in `gap_file`. Until the database
has answered, the node is paused at that file and its later files wait. After
that they are loaded as usual while the proven moment stands. The writer asks for
the missing file again after 5 seconds, doubling up to a minute, and a new writer
begins with it. A file that is on the disk again is loaded like any other. Only
its receipt clears `gap_file`, and the next report moves the moment. A file lost
for good therefore holds the moment of its node for good.

What the proof does not say:

- It speaks of what the journal accepted. An event still in the memory of its
  source or on its way to the journal is outside it, even with a `ts` earlier
  than the proven moment.
- A ready file that vanished before a read of the writer reached it is noticed by
  its node alone. A cut that waits for it is never settled. A new cut is not
  taken, because the disk holds fewer bytes than the agent counted, and the agent
  logs that once. Both end when the agent restarts and counts what the disk holds
  then. From there the file holds nothing back and is registered nowhere.
- The lines of an open file that vanished are missed by its node alone as well.
  The cut that waits for the file is dropped at the confirmation of the one begun
  anew, and new ones are not taken until the agent restarts.
- `gap_file` holds one name. A second missing file of the node is known to the
  memory of the writer alone and takes the place of the first once that one is
  settled. A writer that starts anew does not know of it.
- What a [crash took uncounted](#settled--do-not-reopen) leaves no trace here
  either.
- After a plain restore the moment goes on from the one in the archive. The next
  report carries it past the time between the archive and the freeze, although
  the facts loaded in that time went with the replaced database and no loss
  counts them.

## The Ceiling And The Account Of Losses

`analytics.journal.max_bytes` is one cluster setting measured separately on each
node's open and ready journal files. Its default is 1 GiB; the rule refuses less
than 1 MiB, one rotated file. Each journal agent reads it at start and at most
once every five seconds. A failed or invalid read keeps its last valid value
(the catalog default at start), logs one error until the outcome changes, then
tries again. When bytes have reached the ceiling, the agent drops **new** batch
lines and counts their events; it never discards older files to make room. Those
files are the owner's promise that what reached the journal can still reach the
database. A batch begun below the ceiling writes whole and may cross it by one
batch. The source flushes when gathered bytes reach 64 KiB; the last record may
make that batch larger. Loss lines write past the ceiling.

The unit of account is an **event record**. File headers (`journal`), file ends
(`journal_end`), session descriptions (`worker_session`, `agent_session`) and
loss records are not events; session stops are. A payload removed to fit a line
still leaves its event in the journal. `hilos_analytics_loss` records the node,
reason, event count and first and last loss moments in unix milliseconds.

| Reason | Counter | When it counts |
|---|---|---|
| `journal_full` | node journal agent | a batch arrives when its journal is at the byte ceiling |
| `journal_unwritable` | node journal agent | the directory or append cannot write a batch |
| `restore` | node journal agent | a freeze discards its open and ready files |
| `restore` | source collector | a freeze or database swap drops gathered events, or a record arrives while held |
| `payload_dropped` | source outbox | an event is written without the payload that did not fit or encode |
| `record_dropped` | source outbox | the whole event cannot fit or encode even without its payload |
| `line_too_long` | cluster writer | the node's reader omits a legacy line over 128 KiB |
| `malformed`, `unknown_type`, `unknown_session`, `unknown_connection` | cluster writer | its loader skips a record for that reason |

The node merges losses of each reason into an episode: count, first and last
loss moment, and the moment of its last addition. A minute without another loss
of that reason closes it as one `loss` line; stop closes every episode. A newly
opened `journal_full` episode gets one warning and its closing log names the
event count. Open episodes are atomically replaced in `losses.json` no more
than once a second. A new journal process closes the saved episodes into its
journal and removes the state file; a crash can lose at most the last second of
its in-memory episode count. If the state file cannot be written, the counts
remain in memory and the agent reports the failure when its outcome changes.

Under a restore freeze, the journal agent counts the events of ready files from
their final `journal_end` lines and adds the open file's in-memory count. A file
from before this summary existed is scanned once. It drops the old files and
creates a ready file holding `restore` for their total and its other open
episodes. The summary avoids reading a journal near 1 GiB in the freeze's
roughly 30 second shutdown window. The writer finds the ready count file after
the freeze lifts. Loss lines inside the discarded old files do not travel into
the restored database: their periods preceded the restore.

A machine crash, a journal process crash and a source process crash are not
counted: each counter falls with the events it would have counted. The accepted
window is up to a second of machine writes or an unsent source batch, and frames
already in a fallen journal process's socket. Empty or newline-bearing lines
discarded by the journal agent and an unencodable session description are not
events a source emits and add no loss row.

## The Freeze

The freeze stops the journal agent and both writers through the ordinary
roster. Stop discards the visits agent's pending admission, installed right,
pass and wake state. Its replacement reads the current database after admission.
Before a restore, the master also waits for [physical stop evidence](protected-mode.md#the-freeze-topic-and-the-barrier)
for visit writers that have already lost their worker connection. Otherwise
an archive could bring back a head that still matches a running writer.

The master keeps the last local restore coordinates in the
[version 2 freeze file](protected-mode.md#the-freeze-survives-a-restart-and-a-leader-change).
Closing a verification window without another import preserves the existing
visit check. Another restore replaces it, including a second import of the
same archive. A lift clears the window data and keeps the coordinates.

The journal agent, stopped by the freeze, throws the node's whole journal away and
leaves one ready file with its `restore` count and closed loss episodes; the
writer starts again with empty caches. A step of the journal agent under the
freeze drops its key and its [cut](#proven-progress-of-a-journal), and so does the
stop. The next writer draws fresh keys for the database it finds, so neither a
report from before the freeze nor one under a key the archive remembers moves
anything there. A plain restore brings the proven moments of its archive, an
[anonymized one](#privacy-personal-copies-and-restore) brings none.

The collector is in no roster and answers the freeze itself, in the master as in
workers: while the node's row silences the unstopped writers it records nothing
and counts its gathered batch and each refused event as `restore`. The master
keeps its connection-to-page map and goes on laying the updates over it and
numbering them, so a view recorded after the freeze has the whole parameters and
a number past the lost ones. An agent stopped meanwhile has its stop handed over,
with its own moment, once the freeze lets go
([protected-mode.md](protected-mode.md)). `forgetReplacedDatabase()` counts the
discarded batch as `restore`, drops active captures and forgets the master's
connections and pages; browsers reconnect. Worker-session descriptions travel
with every later batch.

## Stopping A Node

The journal agent is the last to leave. Every other worker hands it its last
batch on the way out — `WorkerManager::cleanup()` records the stops and sends the
batch with the stop hooks' frames — so a node stops in two waves (approved by the
owner 30.09.2026): SIGTERM to every worker but the journal's; once their processes
have exited and their connections are closed, the master records closures of its
remaining pages and connections, then the end of its launch with the same moment,
and sends that batch in `dispatchSignals()` of the same pass. The next pass stops
the journal agent with an ordinary `agent_stop` over its connection, behind
everything sent to it before, and closes its open file as ready and reports itself
stopped; only then its worker gets SIGTERM. That stop sends no report of progress.
The files it leaves wait for the next start, and until the node reports again the
[shared moment](#proven-progress-of-a-journal) goes no further than what it had
proven. The daemon marks the order with
`AnalyticsJournalAgentDaemon::stopsAfterOtherWorkers()`; the mechanism is
`WorkerServer`'s ([worker-lifecycle.md](worker-lifecycle.md)). The master's
shutdown ceiling does not change. The stop of the journal's own worker session is
lost — one line per stop of a node, by consequence.

For an ordinary disconnect, `closed_ts` takes the source time when the WebSocket
server handles `onClose`; that can differ from the physical network break. An
orderly stop writes closures for remaining open connections in the final batch
above. A crash writes neither them nor the end of the launch, and any close record
can be lost on its way, so the absence of a close proves neither departure nor
continued presence. What is proven then is under
[Missing close](#presence-in-one-browser-session).

### The Marker Of A Launch

After boot and before its first connection the master publishes a file naming its
node and launch key in the journal's directory, and holds an exclusive lock on it
for the whole of its service (`AnalyticsWsRunMarker`). The kernel lets the lock go when
the process is gone, whatever ended it. If the marker cannot be published, the
master says so in one warning and serves without it; a crash of that launch then
leaves its end unknown.

A starting journal agent tries the lock of every marker it finds:

- **Free** proves that the launch serves nobody any more. The agent writes a
  `ws_run_end` into a ready file of its own and then deletes the marker. The moment
  is the one of the finding, no earlier than the real end. After an orderly stop
  this repeats an end already recorded, and the earlier moment stays.
- **Held** says that the master of that launch lives, as the current one does at
  every start of the agent.

Nothing else proves an end — not a torn journal file, a silent node or a lost link.

A free marker stays for a later start of the agent when the node is frozen, the
journal is at its byte ceiling, the end could not be recorded, or the agent
started only to close the journal on its way out. That is no loss: the marker
still carries the evidence, and a freeze that discards the journal leaves the
markers.

## Browser Visits

[Collection and Storage](#collection-and-storage) distinguishes following a
link, signing in and opening a connection. Today [the admin section](#the-admin-section)
reads browser sessions. The [personal export](data-export.md#building-and-restarting)
already selects person events by actor, including accounts merged into the
requester. The rules below concern the visit calculation and admin reads only.

### Visit storage

The `analytics` schema unit installs the `hilos_analytics_visit_*` tables
together on the primary database. The migration seeds just one row,
`input.id = 1` with `kind = guard`. The other input columns are nullable
references to journal files, browser sessions and launch ends. These source
references and the account ids in the result have no foreign keys.

With `HilosFeature::ANALYTICS`, `Hilos::$db` mounts a collection for each
Entity in `AnalyticsTables::VISIT_ENTITIES`, read by primary key. Each
bounded read returns fresh rows. A previously returned item retains its
snapshot.

| Collection | Stored data |
|---|---|
| `analyticsVisitHeads` | The row with id 1 holds the owner's identity, last accepted restore, rule, attempt, generations, the accepted input, moment and losses, and the next visit number. Schema installation leaves it absent. |
| `analyticsVisitSnapshots` | A browser session's version and flags, including a version with no visits. A null session id denotes a marker for the whole generation. |
| `analyticsVisitRecords` | Visits by snapshot and visit number, with participant, time bounds, end kind and counts. |
| `analyticsVisitEvents` | Source coordinates and position within a visit, preserving order at equal timestamps. |
| `analyticsVisitAnchors` | One row per visit record and contributing connection, including connections with no event. Each new row stores the connection's first and last proven milliseconds within that visit. |
| `analyticsVisitHolds` | One witness per row for a visit number and its participant in a snapshot. A witness is a connection interval or an action, view or boundary occurrence key. |
| `analyticsVisitUserTraces` | One row per person in an undecided version, with the account number alone. The number outlives the account. |
| `analyticsVisitSlices` | Intervals of validity keyed by session version, local visit sequence and start of validity. Each holds a participant group, time bounds, end kind and incomplete flag. |

The slice migration leaves `cube_slice_count` null on existing versions and
generation markers. A null count means the slices have not been prepared.
On a prepared session version the count gives the number of stored intervals,
including zero for an empty projection. A disputed part can have intervals
even when it has no numbered visit. Ordinary visit reads accept both prepared
and unprepared versions.

A generation marker has no intervals of its own. A valid marker with a null
count still serves ordinary visits and requires preparation even at the same
input cutoff. The publisher sets the new marker's count to zero after checking
the stored interval count of each visible session version, including inherited
versions. An empty generation passes that check. A missing marker leaves no
usable publication. A zero on the marker can coexist with null
`coveredThroughTs`. Preparation alone cannot close a period.

[AnalyticsVisitPublicationReader](../../../framework/backend/Core/Analytics/AnalyticsVisitPublicationReader.php)
provides the internal `readSlices()` method. Set a limit of 1 to 500
states per `AnalyticsVisitSlicePage`. Each page uses one fresh PRIMARY
snapshot for the [publication checks](#reading-a-publication), the expected
attempt and generation, pending transfers, stored counts and ordered rows.
The marker must have count zero. Each visible session must have one version
with a declared count matching all its intervals, even outside the requested
window. A ready page carries the verified attempt, generation, `throughInputId`
and nullable `coveredThroughTs` and `throughLossId`. Only `ready` with no rows
establishes an empty selection. It cannot by itself prove [period coverage](#coverage-and-lag).
A database or validation exception returns `failed`. A pending transfer or
an unprepared version returns `unavailable`. With no usable marker the
ordinary publication states apply.

Use `fromTs = null` for the state at `asOfTs` (`R`). Supply `fromTs` for the
stream over `[fromTs, R]`, including states already in effect at the left
edge. Validity starts inclusively and ends exclusively. `AnalyticsVisitSliceRow`
preserves the original opening and validity start. It returns null for a
`validUntilTs` or `endedByTs` beyond `R`. A null validity end means the state
applies through `R`. It says nothing about when presence ends.

Within this publication, `(snapshotId, visitSeq)` identifies a contribution.
Its states can have gaps. For example, after a [move](#reading-visit-inputs)
a disputed part with start 80 ms can be absent at 95 ms and resume at
100 ms. At 110 ms its start is still 80 ms. The stream over `[95, 110]`
also shows the other session's state in effect at 95 ms. The resumed
state alone proves neither presence of that part at the left edge nor
a change of group across the gap.

Pass `next` back as `after` to resume strictly after `(valid_from_ts, id)`.
The position belongs to one attempt, generation, mode and pair of bounds.
On a mismatch the reader returns `unavailable` without rows or a position.
Discard the earlier pages and start again for the selected publication.
The cube agent must check input coverage separately before using these
pages for its first build (not in the code yet — HIL-2847).

The evidence migration leaves both restore ids and both anchor bounds null
on existing rows. New anchors keep the [clipped interval](#presence-in-one-browser-session)
in signed Unix milliseconds. Zero denotes the epoch. Equal bounds record
a single instant.

`user_trace_count` on a snapshot states how many people its user traces
name. It has a meaning only for an undecided version of a browser session.
Null means the people were never collected. Zero records an empty set from
the completed selection of eligible stored facts. A decided version and
the generation marker keep null and need no rows. The user trace migration
leaves the count null on existing rows and the new table empty.
Its rollback drops that table and then the column. A unique pair of version
and person refuses a second row for the same person. The publisher stores
the actors and their count with each new undecided version. A published
set stays fixed until its version retires. An [incremental pass](#reading-visit-inputs)
can prepare a missing set without new input. The publisher verifies the
replay against the published ordinary history before staging the actor ids.
The previous version keeps its null count.

Deleting a snapshot cascades to its holds, user traces, slices and records
and from each record to its events and anchors. The unique session and
generation pair allows multiple null session ids. The publisher checks for an existing marker while it
holds the head lock. A lookup refuses duplicate markers.

Switching off analytics leaves installed tables in place. With backup enabled,
the PII registry reads the same Entity declarations for unmounted visit tables
on the primary schema without mounting collections or activating the writer.
A mounted class on that schema takes precedence even if it lacks a declaration.
The [coverage checks](backup-anonymization.md) still report that omission.

### Visit writer handover

`AnalyticsVisitStart::prepareClaim()` reads head 1 on PRIMARY outside a
transaction. The pending claim keeps the observed `owner_epoch`, `owner_key`
and last accepted restore, or the fact that the head was absent. Each
request gets a fresh claim id. A retry before confirmation retires the
previous id. The wait holds no lock.

In ordinary handover the [dispatch number](transport.md#the-master-worker-channel)
must increase within one launch of the dispatching master. The head records that launch in
`master_start`, a technical label of 16 lowercase hex digits. An upgraded head
has null there until a transfer. Numbers from different launches are unordered.

For an existing cluster head, `AnalyticsVisitClaim::requireNewPlace()` asks
for a fresh Place if the launch changed, the old label is absent, or the
placement neither matches nor advances the previous order. A standalone
start needs no Place. Adopting a live worker under a new leader issues
no new start.

`AnalyticsVisitAuthority::acquire()` consumes the matching admission once.
The start message alone grants no write. The unindexed `AnalyticsVisitsAgent`
runs in a dedicated worker when registered with cluster scope and policy
placement. Its [startup report](worker-lifecycle.md#agent-management-in-worker)
precedes the request. The worker keeps the observation private and asks the
master to [confirm this dispatch](transport.md#the-master-worker-channel).
A timely `done` on that IPC lets the original agent attempt installation
once. It takes `freshPlace` from the confirmed request.

When a start carries `visitRestore`, the worker compares both coordinates with
`restore_attempt_id` and `restore_freeze_id` in the observed head. The
freeze id matches byte for byte and is null on a standalone node. An
exact match follows the ordinary dispatch and Place rules without asking
Backup, even on another node after the initiating instance has stopped.

For a round the head has yet to accept, the worker sends
`backup_agent_visit_check` with its `claimId` and the captured
`freezeAttemptId` and `freezeId`. It accepts `analytics_visits_restore_checked`
only for those three values and the live wait.
The [initiator's result](protected-mode.md#the-freeze-is-also-the-window-for-repairing-what-the-operation-broke)
determines how it checks the dispatch against the observed head.
Backup matches its own reread verdict by `rehydrateId` before recording a
completed reread. Both visit messages omit that id. A new Backup instance
cannot confirm its predecessor's reread.

- `restored` permits a new ordering history. The worker uses that decision
  for the request and for the one installation on confirmation.
- `untouched` preserves the usual ordering and fresh Place requirements.
- `unknown` keeps the worker waiting. After loss or expiry the next
  observation decides whether a check is still needed. A previous reply
  cannot authorize the new claim.

Both positive results still require a live master confirmation. The worker
checks the same local Backup reply before requesting admission and when
consuming it. The installation transaction records both coordinates with
the new owner. A start without a round retains the accepted pair, including
two nulls before the first acceptance.

- If the head was absent, try one insert with owner epoch 1, phase `waiting`,
  attempt 1, rule version 1, the presence calculator's reconnect window,
  build generation 0 and next visit number 1.
  A losing insert ends the attempt without taking over the winner's row.
- Otherwise read the head again with `SELECT FOR UPDATE` on PRIMARY and
  require the epoch, key and both restore fields observed before either
  request. Advance the epoch by one and replace the instance key and
  dispatch fields. The basis, attempt, publication, build and number
  allocation survive the transfer.
- A deadlock ends the attempt. If the connection drops during commit,
  read the head back on PRIMARY. The proposed key, epoch and both restore
  fields must match. The worker issues no second write.

The worker reports whether installation succeeded in `worker_visit_settled`.
The host keeps the [installation result](transport.md#the-master-worker-channel)
while a new leader confirms placement. Timely success clears this master's
wait in memory once the same execution and order are confirmed. A failed
or expired installation keeps the restore pair for the replacement. The
replacement observes the head again and asks for its own admission.
On restart the master again supplies the saved pair, even when the node
is open. The worker checks PRIMARY as above. The file grants no write
permission and carries no Backup verdict.
The agent retains a successful `AnalyticsVisitAuthority` until stop or a
write refusal. A lost installation needs a new dispatch. The master never
reads the visit head.

Inside the caller's PRIMARY transaction, `lockForNewAttempt()` checks the
instance label and epoch on a fresh locked head. Use that row to decide
what attempt to start. For work already calculated, `lockForBuild()` also
checks the captured attempt and build generation. The lock lasts through
the caller's commit or rollback. The publisher takes this second lock
before writing a group, cleaning up, recording failure or switching the
publication. A refusal ends the pass.

### Reading visit inputs

`AnalyticsVisitFactReader` takes the row id of a browser session after token
resolution. Its `boundaries()`, `actions()` and `views()` each take an independent
`afterId` and a limit clamped to 1–500 rows. Start each stream at 0 and use the
returned `lastId` as its next cursor. An empty portion with a null cursor ends
that stream. Database errors propagate to the caller. The row id orders the
read. Each fact carries its source keys where available and its signed Unix
millisecond moment.

- `boundaries()` reads sign-in, sign-out and takeover boundaries from
  `person_event`, including those before the first connection and in gaps.
  Each carries the actor, any takeover target and the application session id
  when recorded.
- `actions()` reads attempts from the session's connections at their acceptance
  time. It reads actor evidence by attempt key. A proven guest has its own
  participant value with two null ids. Missing or malformed evidence leaves the
  participant unknown. A stored conflict also leaves it unknown and sets a
  conflict flag. An attempt keeps its recorded page key if it has one. The page
  name and match flag come from a subscription with that key on the same
  connection. The match gives order relative to the physical subscription's
  opening. Later changes within the same millisecond need other evidence.
- `views()` reads stored views through their page subscription and connection.
  The subscription supplies the page name once it has loaded. An `open` yields
  `page_open` and a `change` yields `page_update`. View number 0 marks a physical
  subscription's opening in either case. Page, opening and action keys use
  32 lowercase hex digits when present.

Attempt and view facts mark their connection's opening as proven when the
connection row has a node id. Facts on a row with a temporary opening time
remain in the read with that flag clear. The presence calculator derives
presence from the separate connection evidence.

`AnalyticsVisitInput::capture()` fixes the last committed mark
above the guard, or zero. Pass null for a full rebuild including sessions
up to the captured upper id, even those with no marks. An incremental walk
starts after the accepted mark. The walk expands a launch by connection id
and scans session versions visible at the published generation in browser
session order. On an incremental pass, include a version when any of these
conditions holds.

- A change in connection liveness can affect the history.
- Time coverage advanced and the version has a provisional end.

After ordinary candidates, scan the accepted generation separately for
undecided versions with a null `user_trace_count`. This condition requests
actor preparation. Zero means the actor set was collected and was empty.
The generation marker has no browser session and never enters either scan.
Candidates can repeat across pages. A move links both sessions for one
replacement. A merge chain contributes its former ids and one survivor.

`AnalyticsVisitBuild::calculate()` takes a candidate id and the captured input
bounds. In one primary [snapshot](../orm/transactions.md#named-transaction-entry-point)
it reads the latest visible mark, resolves the group and reads the comparison
versions, their witnesses and all pages of connections and facts. Starting
at either end, follow merges through the cutoff, moves since the previous
cutoff and numbers held in common. Repeat from newly reached sessions,
including absorbed ids. Both ends of a hold link must be session versions
visible at the published generation. This keeps the sides of an accepted
move together while they still share a held number.

In that same PRIMARY snapshot, exhaust `AnalyticsVisitFactReader::participantPairs()`
for the group's surviving sessions. Select actors from all currently stored
eligible facts of each session, including facts outside its numbered visits.
Read distinct `(browser_session_id, user_id)` pairs in ascending order, at
most 500 per page. Resume after the last pair, even when the next actor
belongs to the same session.

- Take the actor from every `person_event`, including `page_open` events
  outside the numbered visits.
- Follow each session's connections to `user_action` by `ws_connection_id`
  and then to `user_action_actor` by `action_key`. Take the actor for
  `account` and `takeover`. Guests and conflicts contribute no actor.
- In both sources use `user_id` from 1 through `AnalyticsVisitPerson::MAX_SAFE_USER_ID`.
  A takeover target in `subject_user_id` contributes no evidence of acting.

Keep the lists separate until visit matching finishes after the snapshot
closes. An undecided `AnalyticsVisitHistory` carries its session's sorted
`userIds` even when no visit is definite. The list is empty when there
is no proven actor or the history is decided. The [publisher](#visit-storage)
uses `undecided` to distinguish a collected empty set from a history that
needs no set. The [people reads](#reading-a-publication) use the stored set.
A late page opening or a conflict that removes the sole proof of an actor
changes those answers only when the replacement version is published.

The observed mark can exceed the pass cutoff. Neither proves time coverage.
The publisher checks for later moves and merges under the input guard.

### Presence in one browser session

`AnalyticsPresenceCalculator::calculate()` derives from the connections of one
browser session an ordered `AnalyticsPresenceTimeline` of presence spans. Hand it
the evidence of the whole session at once, every page of the reader below together:
the pages follow connection ids, not time, so a page calculated alone can give a wrong
answer. With it goes the inclusive moment through which every event is settled, or
null when that is unknown. The calculation reads no database, runtime state or clock
and keeps no state between calls.

A presence span knows no participant and keeps the separate parts between its returns.
`AnalyticsVisitCalculator::calculate()` takes the whole presence timeline and the visit
facts of the same resolved browser session in any input order. It refuses a fact from
another session, even when no opening is proven. Its in-memory result contains the
proven visit parts with ordered events and counts, plus the source facts retained
at session level with their reasons. After the snapshot closes, the builder
calculates presence and visits for each surviving session. It keeps the
connection intervals clipped at participant changes, including intervals
without activity. Disputed parts leave the history marked undecided and
receive no number or proposed record.

1. After [token rotations](#loading) have been resolved, calculate presence
   within one logical browser session at a time.
2. Use the source server's Unix milliseconds and start at the first proven
   WebSocket opening attributed to that session, never at attachment or load time.
   A connection without a proven opening gives no span and marks the whole timeline
   incomplete.
3. Combine overlapping or touching connections from all nodes, keeping the
   latest end even when one tab opens and closes inside another's interval.
4. While any tab stays connected, presence continues through idle time and
   midnight.
5. Continue the span if the next opening comes within **60 000 ms inclusive** of
   the **last** server-observed disconnect and start another at that opening if the
   gap is longer. A visit of an unchanged participant follows the same decision.
6. Keep the end provisional while a return can still qualify and, if none does,
   end at the disconnect itself without adding the minute to the duration. Only a
   settled moment that reaches the end of that minute, or a later span, rules the
   return out.

- One session can contain many spans, but independent sessions are calculated
  apart and stay separate even for the same person.
- Neither a network change nor token rotation alone splits a span: the evidence
  carries no address, node or token.
- Apply the fixed gap to source facts without a setting, a per-person timer,
  a cron job or an nginx change.

**Missing close.** A connection can [lack its close record](#stopping-a-node).
`AnalyticsWsConnectionReader::forSession()` reads what is proven about the
connections of one resolved session, in pages of up to 500, and returns no key,
node or address.

| State | What is proven |
|---|---|
| `Closed` | The exact close is recorded, however late it was loaded |
| `Incomplete` | The launch that held the connection has ended, and no close is recorded |
| `Live` | The connection registry holds it now: its row and its node's are current, its socket is not in doubt and the node is reachable; the visitor need not act |
| `Unknown` | None of the above |

- Do not infer that the process ended from silence or temporary loss of
  contact with its node: a stale, missing or doubted row leaves the state
  `Unknown` and proves no departure.
- Bound an unknown end below by the last proven presence (`lastPresentTs`) and
  above by the proven end of the run (`endedByTs`), without treating either bound
  as the departure time or extending presence indefinitely.
- Read `incomplete` before relying on a history. It is false only for a `Live` or
  `Closed` connection whose opening is proven and whose moments agree.
  The reader keeps the recorded close even when later presence contradicts
  it. The calculator then excludes it from the final exact end. A contradicted
  run bound moves from `endedByTs` to `recordedRunEndTs`.
- Read again instead of keeping an answer: a fact loaded later refines it. The
  moment of a reading is never recorded as presence.
- Include any other live tabs before testing the gap and use a result marked
  incomplete if every possible end gives the same answer. The span with the lost
  close and the whole timeline carry `incomplete`.
- In visit intervals, a missing close on an overlapping tab takes effect
  from its first proven overlap with another tab. A tab opened at 00:01 on
  a continuing connection marks the visit incomplete from 00:01. If the
  other tab opens later, the overlap starts on that later opening. A
  contradiction in the source bounds takes effect at the source moment that
  first contradicts the earlier bound. An established overlap loss keeps its
  original date when a later close contradicts the run end. A separate
  return carries its own overlap loss from that date. The leading
  contribution receives the return's loss from the proof that joins them.
  At a participant change, an opening at the same millisecond belongs to the
  arriving participant, including the opening of the tab that proves overlap.
- For a cutoff, use each open tab's applicable bounds. A recorded close
  ends the whole contribution when it covers every other possible end.
  A later proof on any of those tabs can invalidate that result from its
  own source moment. A fact delivered late still has its original date.
- An uncertain end carries the last proven presence. Show an upper bound
  from its own moment. Keep the earlier bounds until the next applicable
  change, including a point on another tab. A point contradicting an end
  proves presence at that instant. An independent connection spanning
  the gap can establish continuous presence there.
- A participant change inside such a gap cannot by itself open a new
  contribution. Keep the earlier end until evidence reaches the change.
  An independently present return can establish the cut at its source
  moment. Close the departing part of that return and start the arriving
  contribution at the cut. For a return, apply the inclusive minute to the
  bounds in force at the opening, including earlier ends that still matter.
  Keep a separate or disputed return visible up to the proof joining it.
  The numbered visits still use all available evidence.
- When replacing a publication, a unique match covering the old anchors
  can supply a dated lower bound that a newer maximum has displaced. Covered
  clips and compatible states on both sides preserve each join date, its
  supported interval and the exclusive edges of its matched returns together.
  An unsupported later interval leaves the earlier joins in force. Beyond the
  supported interval, fresh evidence supplies the end until the next confirmed
  join. The clip of a closed return must reach its exact close. A stored loss
  follows its covered contribution on its original date, including when the
  same return has an earlier proven opening. A separate return keeps its first
  applicable participant proof on the date of the fact. A compatible sign-in
  continues the ordinary visit and can provide that proof. The historical clips
  must prove presence on a single contribution at the sign-in's source moment,
  and that contribution must be a separate or disputed return. The proven
  opening and the last proven millisecond qualify. The group proof preserves
  the dispute over the count. At an unchanged join of a uniquely linked
  numbered visit, require agreement on both sides of the join and a unique
  shared source for the disputed return. A matching opening point of the same
  connection qualifies when the required physical evidence ends at that point.
  With the same applicable intervals and end evidence, the newly proven group
  replaces unknown from its source moment. Competing sources, competing returns
  or incompatible states retain their separate history.
  Compare the attempt's full participant with the context confirmed for that
  return, including inherited context and earlier local proof. An incompatibility
  disputes the return's group from the attempt's moment, even if the common
  contribution was already disputed. The exact source connection and the
  return's clip on the chosen side must both prove presence at that moment, including
  their last proven millisecond. An attempt assigned to the departing side
  must also come from a connection that opened before the cut. The
  leading contribution can use a return's proof once the two have joined
  and the fact applies.
  A matched return with proven open presence can support a published
  interval or fill a later gap. This includes an open undecided return with all
  three end fields null. Its recorded opening is the proven return point.
  Whether it starts a separate visit remains undecided up to the join. Keep a
  competing historical return as a dispute when its clip falls short of its
  proven close. A later source point applies from its own date. Without the
  published history the connection row
  supplies just its last point. When the interval count falls short, a surviving
  dated lower bound can refine the fresh interval of a uniquely matched opening.
  Keep unsupported historical ends as disputes.
- If the choice of end changes the answer, leave the join or split undecided: the
  boundary before the later span is `AnalyticsPresenceBoundary::UNDECIDED`. Weigh
  the same possible end at the following gaps too, even past a later span that
  ended exactly, until a separation is proven.

### Who acted and what counts

The master captures the action context at frame acceptance. The receiving
worker [records the actor evidence](#the-records), and the loader stores it
under the attempt key independently of arrival order. Personal action events
use the same key and reflect the authenticated actor when the action passes
its guards.
The session holder timestamps identity changes at source and announces them
after commit.

- Cut continuous presence at a confirmed participant change. A change in the gap between
  parts updates the context at the next opening and can prevent a join even if a second
  change restores the earlier participant. The preceding visit keeps its proven end.
- During proven presence, sign-in and takeover start belong to the arriving participant.
  Sign-out and takeover stop belong to the departing participant when that visit is
  proven. A standalone account sign-out can establish the guest context even when its departing
  visit is disputed. Keep that exit unassigned and preserve the events already
  attributed before the dispute. A successful sign-in alone leaves the preceding
  participant unknown. A proven guest's sign-in attempt belongs to the guest's visit.
  A failed attempt preserves the participant.
- A takeover visit carries the administrator as participant and the target separately.
  The stop and direct sign-out of the same application session, administrator and target
  go with the takeover when the stop belongs to it. The stop sets the cut. Each event
  keeps its source millisecond, and a later sign-out confirms the applied transition
  when the calculation reaches the sign-out's own group. An intervening identity
  boundary breaks the pairing. An independent transition in the same group as the
  later sign-out establishes its own context.
- Mark both sides of an undecided join. Keep the last proven presence, latest possible
  end and exact disconnect separately. An exact disconnect stays provisional as a visit
  end while its successor might continue the visit. A change in an unproven tail can
  narrow its upper bound. An earlier incomplete tab can coexist with a later exact end.
- Compatible attempts with a proven actor and a proven opening on their own connection
  can establish the participant of a continuous part. At a returning opening, use
  the preceding part's participant as a fallback consistent with the new part's
  evidence. A transition in the gap or one that establishes the next side at the
  exact disconnect still supplies confirmed context. Resolve the first boundary in a
  gap using the completed visit's applicable local actor evidence when it is newer
  than the last confirmation. If that evidence conflicts, the departing side is
  undecided. An unresolved boundary group during presence marks its visit as disputed
  and clears the visit's local evidence along with the carried context. Later boundaries
  in the gap use the context resulting from the preceding boundary, which can be unknown
  after a reset.
- A lone sign-in can continue a compatible account's visit. After the opening, the
  compatible fallback can establish the departing participant when local evidence
  leaves it unknown. At the opening millisecond, an attempt by the signing-in
  account can fit both sides when the preceding participant is unknown. Conflicting
  evidence leaves the affected part uncertain without supplying a time of change.
  At the millisecond of a confirmed transition, compare the action's actor with both
  contexts. Assign the action when one side fits. The physical subscription's opening
  also belongs to the departing side when it precedes an action proven to belong
  there. A view with no proven side stays at session level.

**Actions and views**

- For both page and agent actions, carry the original action key and the
  server-confirmed context from frame acceptance to the worker receiving the
  action, including actions it will refuse.
- The attempt records the key of the page open on the action's connection
  at frame acceptance, or the absence of a page key, even if navigation
  happens before handling. See [The Records](#the-records).
- Show a dash for an absent page in the visit timeline row when the page field
  is visible to the reader (not in the code yet — HIL-2755).
- Actor evidence distinguishes a proven guest, a known person and an
  administrator with a takeover target. Absent evidence leaves the actor unknown.
- Attempts and evidence load independently under the same immutable source
  key. Replay adds no attempt.
- The stored facts match by that key alone.
- Assign a keyed action to the visit proven at acceptance, regardless of when the
  reply arrives. The attempt key identifies one action, including a refusal.
- Keep attempts with a missing key, missing actor evidence or an actor conflict
  among the unassigned facts. A view or action without a proven opening on its own
  connection stays at session level. Indistinguishable unnamed facts retain their
  source multiplicity.
- [Loading](#loading) retains one view for a page opening and one for each genuine
  parameter change, each with its source time and the key of the opening, for
  guests too and excluding technical repeats.
- The calculator identifies a view by physical subscription key and numeric view
  number. Its result carries page names and keys. Keep parameter values out of
  the visit timeline display (not in the code yet — HIL-2755).
- On upgrade, use only what the older records prove and leave overwritten
  parameters unknown (not in the code yet — HIL-2771).
- Count attributed openings and changes together as views. Count attributed
  WebSocket attempts separately, including refusals. Identity boundaries affect
  neither count. A definite visit without activity has zero for both. When a
  participant or a join is disputed, the affected parts keep their proven events
  and have null totals. Incomplete connection history has its own flag.

**Within one source millisecond**

- A confirmed transition orders the facts on its two sides, including the
  departing context's attempts before the boundary and the stop before a direct
  sign-out. A proven keyed guest attempt between a confirmed sign-out and
  sign-in at the same moment belongs to a zero-length guest visit. A matching
  physical subscription opening goes with that attempt when it has no proof
  of an earlier side. The journal stores no attempt key on sign-in. Within a
  physical subscription, view numbers establish order. View 0 precedes actions
  with a proven match to that subscription. A later update and a matched action
  in the same millisecond can remain independent.
- Among independent events whose predecessors have been placed, choose by event
  kind and typed source key. Compare numbers numerically and strings bytewise.
  The zero-based position spans all visits of the browser session at that source
  millisecond. Merge attributed events by source time and position to recover
  the common order.
- Determine membership before assigning positions.
- The visit event read reverses the entire published sequence for the opposite
  direction, including ties across window boundaries.

### Corrections and visit numbers

[Loading](#loading) commits a file, its receipt and its [input marks](#visit-input-marks)
together. Replaying an accepted file supplies no new facts or marks.
The [losses](#settled--do-not-reopen)
still apply.

`AnalyticsVisitNumberMatcher` compares the whole group with both visible
and held numbers, including both sides of a move and former session ids
after a merge. Disputed parts take part in this comparison.
Any of three kinds of evidence can link a calculated part to a published number.

- The stored and newly calculated intervals of the same connection overlap
  for a positive duration. A missing bound leaves the old anchor unusable.
  Neither the whole visit nor the connection's latest raw row can supply
  that bound.
- Both contributions are points on the same connection at the same instant
  with the same proven participant. A confirmed guest qualifies. For a
  takeover both the administrator and the target must match. An unknown
  participant, intervals that merely touch, and a point on a longer interval
  supply no such proof.
- The two visits share an attempt key, a subscription key and view number,
  or an identity boundary tuple with its occurrence. This evidence still
  counts when the old anchors lack bounds.

Several links between the same pair count once. A definite visit keeps its
number only when it matches exactly one old number and no other part matches
that number. A new part that never had a number can join that visit.

While a boundary remains undecided, omit the affected parts, including a
match on the other side of a move that still depends on the decision.
They consume no number and produce no visit record or event. The session
versions carry the old number and its original witnesses in
`analyticsVisitHolds`. Keep the participant from the numbered record,
including an unknown participant, and store each distinct witness once
per session. Event witnesses contain just the complete source key. When
a live interval shrinks to its opening during a dispute, that opening
can delay reuse of the number even if a moved tab still matches it.
The point alone cannot prove a match. Both histories keep their original
witnesses under the same number so they can be compared together after
the move passes the input cutoff and cleanup removes the older versions.

Recheck those witnesses on each comparison, even after cleanup, a change
of owner or a liveness change without a new file. A unique match restores
the number. A proven split or merge retires the replaced numbers, including
held ones. The builder counts the fresh numbers needed across the group.

The ordinary history uses all available evidence. A later compatible action
can identify the participant of the whole visit. Its [published states](#visit-storage)
date that proof to the action's acceptance. The local sequence belongs to
one session version and does not replace the ordinary visit number.

### Publishing a generation

Run `AnalyticsVisitPublisher::start()` with the installed right. It locks
the head on PRIMARY, advances the build generation and sets phase
`building`. A changed rule version or reconnect window also advances the
attempt at that commit, including on a return to a previous rule. The
project zone plays no part. The former generation stays available for
comparison. Its marker no longer qualifies for the new attempt.

For a usable publication, `publishedMarker()` requires the same attempt, a
cutoff and a single visible marker starting at the published generation,
with that cutoff and all flags clear. Without it, start from the beginning.
An accepted input cutoff of `0` permits an incremental walk. The marker's
`cube_slice_count = 0` records that the generation's intervals are prepared.
A legacy marker with a null count can still serve ordinary visit reads.
Capture the input outside the head lock, in one PRIMARY snapshot: the last
visit input, the last loss, and the proof of every required node with the
moment they share ([Coverage and lag](#coverage-and-lag)). Both numbers
only order what was committed and say nothing about time. The analytics
writer stores a node's proof after the files it covers were committed, so
the snapshot shows the data before the boundary over it. No caller supplies
time coverage: a proof later than the published moment advances it and
revisits provisional ends. Otherwise a usable publication keeps its own
moment. A node that joined without a proof, or a register not filled yet,
blocks a new moment and does not move the published one back; it stays
true because the new input cutoff is not lower than the old. Under a valid
marker coverage therefore never regresses and causes no full walk. Without
a usable marker there is nothing to inherit: the pass takes the proof of
its snapshot alone, null when a required node has proven nothing.

Call `step()` again on `More` or `Published`. Start another pass on
`Restart`. Stop on `Finished`. The cursor lives in this writer alone.

1. Before calculating, remove versions newer than the published generation
   before reopening versions closed by an abandoned build. Leave the
   generation and number counters advanced.
2. Calculate one connected group outside the write transaction. In one
   PRIMARY transaction [lock the head](#visit-writer-handover), check the
   building phase, published generation and previous version ids, including
   those of absorbed sessions, and reserve numbers from `next_visit_no`.
   Store each surviving session's version with its calculated interval count,
   even for a history with no visits. An undecided version also records the
   count of distinct proven actors read alongside the visit facts in one
   PRIMARY snapshot. Use the returned version id for its user traces, holds,
   records and intervals. Store events and anchors under their records.
   The batch inserts take up to 500 rows per statement. Insert intervals
   individually. Verify the participant and interval counts independently
   in the same transaction. A mismatch rolls back the group. Close predecessors
   at the build generation only after the group checks pass. An absorbed
   session gets no replacement or redirect. A staged survivor identifies
   a group already processed on an earlier page.
3. Exhaust the ordinary candidate pages, including empty launch pages. A
   newly staged survivor takes precedence over preparation. For a remaining
   uncollected actor set, read the comparison version and the connected
   group's visit facts and [actor pairs](#reading-visit-inputs) in one PRIMARY
   snapshot. Compare the candidate's published flags, records and visit
   numbers, ordered events, connection anchors and held witnesses with the
   replay. Even a matching empty ordinary history can have actors. A
   successfully exhausted actor selection with no pairs for that session
   supplies the checked zero. When the ordinary evidence agrees, stage the
   selected actors and their count with a copy of the candidate's ordinary
   evidence, original numbers and observation. Keep its existing intervals
   when their count agrees.

   For a legacy marker, walk the remaining visible versions in the build
   generation. `AnalyticsVisitBuild::prepare()` derives missing intervals
   from the published records, ordered events, connection anchors and held
   witnesses without rereading raw facts. Copy an undecided version's
   collected actor ids from the same publication and check their count.
   When both counts are missing, the actor selection above still supplies
   only the set for people searches. Use the same published evidence for
   intervals. A final participant on the record cannot date the first proof.
   Keep the group `unknown` until a qualifying event and flag missing
   evidence if a known participant has no such event. When proof comes
   later, the earlier open state keeps its presence evidence and flag.
   A page view can prove presence at an instant but cannot identify the
   participant.
   For each held number, merge touching or overlapping connection witnesses
   and keep one local sequence across the resulting parts. Each part uses
   its own proven opening. Its disputed presence
   runs up to the last proven moment. From that moment the gap carries the lower
   bound and continues up to the next proven opening, or remains open-ended.
   A point within a merged interval adds no state. An isolated point supplies
   a lower bound at its own moment. Both `ended_ts` and `ended_by_ts` remain null
   for these reconstructed states. They establish no distinct contribution.
   A group already replaced by ordinary input keeps its newly calculated
   version. Read its prior interval evidence with the ordinary group in the
   same PRIMARY snapshot. Reconstruct the prior projection from published
   records, events, anchors and holds when its declared count is missing or
   disagrees with the stored rows. For a count mismatch, retain surviving
   dated observations with their bounds. Restore a surviving participant
   group to a uniquely matched ordinary history whose reconstructed
   interval supports the full validity and end bounds of that row. Keep
   a group without that support as a dispute. A reconstructed hold can
   fill gaps in an observation with matching states when the match is
   unique on both sides. Check each surviving row of a count mismatch
   before interpreting it. With a matching count, locate candidates by their
   ordinary openings. For competing candidates, check their opening witnesses
   and tails before selecting a sequence, and check the rows used to join a
   prefix. For a single candidate, determine which prior evidence is needed
   after the fresh calculation. Check the prior states and bounds used to
   carry proof, overlay a fresh interval, decide what can be discarded or
   retain a residual state. When those decisions use the link to the prior
   numbered visit, also check the opening witness that established the link,
   even if its own state is superseded. Independent recalculation can replace
   old states whose evidence and opening link are unused. Require positive
   validity and ordered, non-overlapping rows when using prior evidence. Gaps
   and a finite last interval can survive a loss. An open state has
   no end fields. A closed state requires an exact end and may have
   zero duration. An uncertain state requires a last presence without
   an exact end. An undecided state can carry known bounds or an exact
   end consistent with those bounds. When retaining an observation as a
   dispute, encode its checked exact end as equal lower and upper bounds
   with a null exact end. Preserve the existing bounds if no exact end is
   known. Contradictory evidence used by the calculation stops it before
   staging the group. A positive declared count with no recoverable evidence
   also stops the pass. A damaged count inherited without a replacement
   still fails admission.
   The full projection of a hold locates a candidate in both complete
   and recovered versions. Confirm the link when its witness dates
   select that same disputed history without a competing observation and
   the candidate has one source. A surviving tail can still compete
   after a prefix has been lost.
   Compare the applicable clips of each shared connection and the source
   time of an event shared by key. Each linked part replaces evidence within
   its proven bounds. At a shared opening, an exact revised end can replace
   the former exact end when one anchor supplied it, the new clip proves the
   revision, and all old events fit within it. Keep surviving disputed states
   with their validity and known end bounds in the known session or its final
   merge survivor. Transfer dated participant proof within its applicable
   clip. A surviving exact proof at the original time takes priority.
   Otherwise the former anchors that could supply the proof must all
   lead to one part with applicable overlap. An absent, shortened or
   undated anchor can leave an alternative unresolved. Compare positive
   clips up to their exclusive end. A point needs its own witness.
   A page view can link an ordinary number. When proof has no established
   recipient, keep the dated group as a dispute with its original
   session or final merge survivor. This also applies to dated proof in
   an ordinary sequence discarded for lack of a link. Preserve any already
   disputed states of that sequence in validity order, with their group,
   validity, end fields and incompleteness intact. Earlier closed observations
   can retain their ordinary states.
   Time overlap alone supplies no link. Preserve the fresh part's own group
   and end evidence.
   A residual observation of a predecessor consumed
   by a merge remains undecided.
   Preserve an earlier dispute when the ordinary opening moves. Identical
   unattributed series in one session can share a representation after
   comparing all their state fields. A local sequence or an equal opening
   supplies no source witness. A retained dispute can outlive its ordinary
   hold and number.
4. Check the number of newly staged histories separately. Before publishing
   a new generation, walk its whole visible composition in pages outside
   the final locks. Require each version's interval count to match its
   stored rows and each undecided version's actor count to match its stored
   traces. Both applicable counts must be present. The writer uses that walk
   only for the same attempt, build and previous generation. Under the head lock, recheck the
   selected marker's id, input and preparation state before staging and
   at the switch. Losing that marker requires a new pass. Take
   the [input guard](#visit-input-marks) and check for moves
   and merges beyond the cutoff with a current read. Either requires a
   fresh pass covering both sides. Other new input waits for the next pass.
   With the same current read, a moment the publication does not carry yet
   must still be proven by every node required now, one that joined after
   the capture included; otherwise start a fresh pass over the actual
   nodes. A node already unproven at the capture gave the pass no such
   moment and does not restart it.
5. Commit the new marker, closure of the previous marker, generation,
   attempt, cutoff, coverage, loss boundary and phase `ready` together. The
   three boundaries are those of the capture, never anything committed
   after it. At the same input cutoff, a liveness check can publish a
   changed history, and a moved coverage or loss boundary alone publishes a
   new marker without writing again a recalculated history that did not
   change. A prepared publication stays unchanged when all three boundaries
   stand and all recalculated histories are identical.
   Legacy preparation can switch the whole generation without a change in
   liveness or new input. Compare version flags, visit numbers, record fields, events,
   both bounds of every connection anchor and the complete set of held
   witnesses. For an undecided version compare the declared actor count and
   the complete ordered set of ids. Replacing an actor changes the history
   even at the same count. A request for a fresh number always changes the
   history. Compare the declared slice count as well. Null differs from zero
   in either count where it applies.
   Walk the stored intervals in `visit_seq`, `valid_from_ts` order and
   require an exact match of sequence, visit start, both validity bounds,
   participant group, end kind, all three end times and the incomplete
   flag. A different first proof, a missing tail or an extra row requires
   replacement even when the ordinary visit and counts match.
   After a lost commit reply, check the ready head and marker together in
   a fresh PRIMARY snapshot. Require the expected attempt, build, published
   generation, cutoff, coverage and loss boundary. A switch requires a valid marker with
   count zero on the new generation. An unchanged pass requires the same
   marker with its original count and input. A failed build can leave a prior
   whole publication on the same basis. Retire closed versions in bounded
   steps after the switch, preserving the versions visible at the published
   generation.

On the first pass after the user trace migration, an undecided version
can have the same visits and still need a new version, even when the
actor selection finds zero. The [three reads that need actor sets](#reading-a-publication)
remain unavailable while any such version is visible. An observable
disagreement in ordinary evidence, a read failure or a stored row count
mismatch leaves the previous publication and its coverage in place.
After the cause is resolved, the next pass discards any abandoned
replacements, reopens the previous versions and selects the missing sets
again. Once the marker switches, the three reads can use the selected sets
immediately, even before cleanup. Later ordinary builds leave that answer
available under the usual publication and transfer checks.

For people searches, a prepared actor set covers all eligible facts still
stored in that PRIMARY snapshot. The publisher compares the replay with
the candidate's ordinary history, including visit numbers and counts.
Any observable disagreement stops the switch. If an actor's sole witness
vanishes without a trace and the ordinary history still agrees, the loss
is undetectable. A history check can then say the person has no visits
where the lost fact would have made the answer unknown. Neither the checked
actor set nor the prepared intervals establish [continuous input coverage](#coverage-and-lag).

Both cleanup paths recheck the owner, attempt and build generation under
the head lock for each PRIMARY transaction. Spend at most 500 row changes
per transaction across children and parents. Remove events and anchors
before their record, then holds, user traces and intervals before their snapshot.
Use each row's removal action. A portion can stop partway through the
children of an invisible version. After a failure, select what remains
from storage. Reopen abandoned upper bounds only when no future versions
remain. Retirement selects versions whose exclusive end is at or below
the published generation.

On the first eligible tick after [admission](#visit-writer-handover), the
agent starts a pass with the default rule and reconnect window. Nothing
signals it that the proof of the journals or the losses moved: the first
pass and the pass after each pause read them with the input, so whatever
moved meanwhile reaches the next pass together. Each eligible tick performs either the start or one step
under its own [long operation](../agent-system/monopolistic-agent.md#timing-in-a-dedicated-worker).
The original worker link and instance must still be current and the freeze
must allow writes. A restart uses the same authority on the next tick.

Notices received during calculation or cleanup coalesce into one further
pass. With no pending notice the agent waits five seconds after completion
before checking again. A notice ends this idle wait early. There is no
database read on an idle tick. A failed pass loses its cursor and retries
from PRIMARY after five seconds even if more notices arrive. The agent logs
a changed failure once. A write refusal ends this instance's work permanently.

| Change to published visits | Number after publication |
|---|---|
| Replay, restart, token rotation alone, corrected time or another event in the same visit | Keep its number |
| One visit splits | Give **every** part a fresh number, including the first |
| Two or more visits merge, including after resolving tokens | Give the combined visit a fresh number even if it restores an earlier interval |
| Either split or merge | Retire all replaced numbers forever and leave unrelated visits untouched |

- A ready card lookup for a retired or unknown number returns no visit and
  supplies no successor number.
- Recompute each proven action's link from its own evidence against the
  corrected visits. The browser-session actions table will expose the number
  returned by the reader (not in the code yet — HIL-2758).
- Return 404 for a retired or unknown visit number once ready, without
  redirecting or treating a pending calculation as a missing visit
  (not in the code yet — HIL-2753).

### Reading a publication

`AnalyticsVisitPublicationReader::read()` reads the whole publication or one
browser session by id. Each call opens a fresh PRIMARY
[snapshot](../orm/transactions.md#named-transaction-entry-point). It reads
the head and checks `publishedMarker()` there. A ready read finishes all
pages of the selected versions, records, events and anchors in that snapshot.
For published generation P a session version starts at or before P and has
no end or an exclusive end above P. Its intervals and holds share those
generation bounds. Between the group commit and the marker switch, the new
intervals exist on PRIMARY but remain outside P. The switch makes the
ordinary histories and their states visible together. To read an earlier
instant after the switch, select that instant in the new publication.
[Cleanup](#publishing-a-generation) removes retired versions without changing
the new answer. A position from the previous publication no longer applies.

Unchanged histories can span several publications. For a number with no
visible record, a visible hold makes the card and events unavailable.
Once a replacement leaves the number without a visible record or hold and
no transfer is pending, the card can report an exact visit count of zero.
The lookup uses visibility at P even if a closed version's witnesses are
still in storage.

- Read `state` separately from the writer's `phase`. Without a usable marker,
  a failed build returns `failed`, a head with a published generation returns
  `unavailable`, and the reader otherwise returns `waiting`. A changed attempt
  or a lost marker can make the previous publication unusable.
- With a valid marker ordinary rebuilding and even a failed replacement
  leave the last whole result `ready` on its own rule, gap, attempt and
  generation. Its accepted input id can be zero. A session's observed
  input id can be higher. Time coverage stays null without explicit proof.
  `throughLossId` is the last registered loss the publication accounts for,
  zero without any and null on a head from before the field existed.
- Check [input marks](#visit-input-marks) in the same snapshot with a
  nonlocking read. A move or merge above the accepted cutoff makes the
  connected histories and the whole publication `unavailable` until
  replacement. Follow merges in both directions through former ids.
  An independent session remains readable. Ordinary later marks do not
  block the previous result.
- Only a ready answer supplies rows. Versions and record lists are keyed
  by browser session id. An empty version has an empty list. An absent
  session has no entry. Records follow visit number order. For each
  record id the events follow stored position from 1 and the anchors
  follow connection id. Identity boundary occurrences start at 0.
- Check `incomplete` for gaps in evidence. If any selected version is
  `undecided`, the proven visits remain readable and `visitCount` is null.
  A ready, decided result with no visits has count zero.
- The people window, one person's visits and the history check also require
  complete actor sets. In the same PRIMARY snapshot, page through the ids
  and `user_trace_count` values of all undecided session versions visible
  at P, including versions retained from earlier generations. For each
  batch, read `analyticsVisitUserTraces` in pages ordered by
  `(snapshot_id, user_id)`, resuming after the last pair. Check each
  version's row count before combining its actors with the others.
  Zero with no rows is complete. Decided versions and the marker need no set.
- A null count, a missing row or an extra row in any such version makes
  these three reads `unavailable`. Return no rows, totals or position
  and leave `hasVisits` null even for a person with a proven visit.
  This check leaves the marker, ordinary visit reads and action links
  usable under their existing rules.
- When reading people, an unproven intersection affects only that visit's
  actor. A version that omits disputed visits can affect any period because
  the omitted intervals are unknown. Only actors in that version's
  [published set](#reading-visit-inputs) are affected by those omissions.
  Use the same set for all four periods.
- An all-time window for one actor keeps proven visits and withholds its
  total and position when that actor has a trace in an undecided version.
  An uncertain end alone leaves all-time membership known.
- Hold witnesses stay in storage. They supply no reader rows, links,
  totals or personal export data.

Two internal reads stand beside the rows. Each takes its own PRIMARY snapshot
and applies the same marker check. The cube agent will call both
(not in the code yet — HIL-2847).

- `readProgress()` keeps two sides apart. One is the present: every required
  node with its proof and counted losses, the moment the nodes share, each
  node's lag behind the moment the caller names, and the last committed
  visit input and loss. The other is one whole publication: its attempt,
  generation, `throughInputId`, `coveredThroughTs` and `throughLossId`.
- `hasUnaccountedInput` is true when a later input or loss is committed than
  the publication took in, even while both moments agree. It is null without
  a usable publication, or when only losses could tell and the publication
  names none. A pending transfer withholds the boundaries of the publication
  and counts as such input.
- The register of nodes is runtime state, so only an agent that lists
  `hilosClusterNodes` in its `READS_RT` can call `readProgress()`. The reader
  of the admin section calls neither.
- `readLosses()` takes an expected attempt and generation and returns the
  losses of that publication, up to its `throughLossId`, whose interval
  touches `[fromTs, asOfTs]`. A page holds 1 to 500 of them in id order.
  Pass `nextAfterId` back as `afterId`. A null there means no more.
- A known loss shows even while `coveredThroughTs` is null or a transfer is
  pending. A ready page without losses says that none of the counted ones
  touches the period. It does not say that the period is covered.
- Both return `failed` on a database or validation exception, and the
  ordinary publication states without a usable marker. `readLosses()` is
  `unavailable` for another attempt or generation and for a publication
  without `throughLossId`. None of these answers stands for a zero.

For example, a guest acts at 23:59 and the fact reaches the journal at 00:05,
after 00:04 was proven and published. Both sides of `readProgress()` say 00:04
and the input number differs, so the input is unaccounted. The rows stay as
published. The next pass publishes the action and the new input number at the
same 00:04, and a loss registered meanwhile appears with them.
`testLateFactAndLossShowAroundTheSwitchAtTheSameMoment` in
[AnalyticsVisitPublicationIntegrationTest](../../../framework/tests/Integration/AnalyticsVisitPublicationIntegrationTest.php)
walks this case.

### Reading a visit card

`AnalyticsSectionReader::visit()` uses the publication reader's PRIMARY
snapshot and marker check. It resolves the visit number independently of
any period, using only records in session versions visible at the accepted
generation. The publication state accompanies the card. Pending transfers
withhold a card from the affected group. For a number without a visible
record, the reader checks for pending transfers and then tests whether any
session version visible at the accepted generation carries a hold for that
number. A hold makes the card unavailable while the number is retained,
including after a transfer has been accepted. A subsequent publication
that restores the record makes the same number readable again. With no
pending transfer or visible hold, a retired or unknown number returns a
ready result with an exact visit count of zero. A missing source session
makes the card unavailable and read failures propagate to the caller.

The card carries the current visit and browser-session numbers, the stored
participant kind, actor and takeover target numbers, and the published
boundaries, end kind and incompleteness. Guest and unknown participants
remain distinct. An account number survives deletion of the account. In a
takeover the actor is the administrator and the subject is the target.
The view and action counts come from the visit record and cover the whole
visit. In the same snapshot, the reader takes the session's current
user-agent and derives a short label from recognized browser, version and
system tokens. A missing or unrecognized browser gives a null label.

### Reading visit events

`AnalyticsSectionReader::visitEventSnapshot()` resolves the current number
under the card's availability rules. In the same PRIMARY snapshot it reads
only the matching record version's events, total and window position. An
existing visit with zero events has a card and an exact zero. A held number
produces an unavailable result. A ready miss and an unavailable result both
have an empty event window with no card, total or position. Event rows carry
the published position starting at 1, source moment, kind and any page and
action names.

The timeline starts in ascending source time and position. The reverse turns
both keys, and number order compares positions alone. Time anchors carry
both keys. A window excludes its anchor and returns the nearest rows in the
chosen order. Without an anchor, After reads from the start and Before reads
from the end. Use a fresh edge when changing the order.

Windows default to 25 rows and return at most 50. Counts are exact through
500. Above 500 the total is capped and traversal uses anchors. Numbered
pages and window positions require an exact total. An exact page past the
end returns an empty window at the end. Each request resolves the number
again and, if the number is still current, sees new events once they are
published. During an ordinary build, the request can read the previous usable
publication while its calculation basis remains valid. Each response uses
one version's rows.

### Reading visits

`AnalyticsSectionReader::visitPeriodSnapshot()` reads the accepted generation,
its flags, the window, all four totals and its position in one PRIMARY
snapshot. The window uses the same visit fields as the card and reads the
current browser labels for its sessions in one batch. A missing source
session in the window makes the result unavailable. Before the reader's
calendar arrives, the result has no publication or totals and needs no
database read. A complete context without a selected period means Any time.
The Visits page opens on Today (not in the code yet — HIL-2754).

- This hour, Today and This week use the reader's hour, midnight and Monday
  starts with one common request cutoff. Each visit counts once per period it
  intersects, including guests and visits that only touch either boundary.
  Any time includes every published visit that has started by the cutoff.
- For a closed, provisional or identity end, use the exact published end.
  For a live visit, the last presence can be extended by published time coverage
  through the request cutoff. An uncertain departure uses the last known
  presence and any published upper bound on the departure.
- A possible intersection without proof leaves that period's total unknown.
  Proven intersections still belong to the period. An undecided version can
  omit visits whose periods are unknown, so it leaves all four totals unknown.
  Pending transfers withhold the publication from the whole-list read.
- Count each period independently, exactly through 500 and capped at 500
  with exactness false above that. Unknown totals have no number. The selected
  total comes from the same four counts.
- The initial visit order is descending last proven presence and visit number.
  The reverse turns both keys. Number order compares visit numbers alone.
  Each anchor excludes its own key. A window before an anchor takes the nearest
  rows and returns them in the chosen order. Without an anchor, After reads
  from the start and Before reads from the end. Use a fresh edge when changing
  the filter or order.
- Windows default to 25 rows and return at most 50. Position and numbered pages
  require an exact selected total. At an unknown total or above 500, continue
  from an anchor. An exact page past the end returns an empty window at the end.
  Each request reads the current accepted publication.
- Display overflow as `500+` on the Visits page (not in the code yet — HIL-2754).
- Apply admin section access rules and refuse outsiders (not in the code yet — HIL-2753).
- For an authorized reader, show an empty history for an existing person
  without visits, keep a deleted person with history under their number and
  answer 404 for an unknown person once ready (not in the code yet — HIL-2753).
- Exclude bodies, parameter values, IP addresses, raw headers, tokens, token
  aliases and connection keys from every visit screen, even for administrators
  (not in the code yet — HIL-2753).
- In [admin view mode](admin-view-mode.md), hide personal data **before
  sending** and allow only the numbers, links and counts permitted for that
  table (not in the code yet — HIL-2753).

| Table | Administrator | View mode |
|---|---|---|
| Visits | Visit number, participant, session, browser, boundaries, view and action counts | Table total and only the visit and session numbers with their links from each row (not in the code yet — HIL-2754) |
| Visit events | Timeline by source time | Row presence and table total only (not in the code yet — HIL-2755) |
| People | People with at least one own visit intersecting the selected period, visit count and last activity | Person number with its link and table total only (not in the code yet — HIL-2756) |
| Person's history | That person's visits | Only permitted visit and session numbers with their links and the table total (not in the code yet — HIL-2757) |
| Session actions | Link each action only to its proven visit | Keep that link where proven, hiding time, page and action name (not in the code yet — HIL-2758) |

### Reading people by visit period

`AnalyticsSectionReader::personVisitPeriodSnapshot()` reads people, their
window position and all four people totals in the same PRIMARY snapshot of the
accepted publication. It shares the visit list's cutoff and period membership
rule. Before the calendar context arrives, it returns an empty answer without a
database read. A waiting, unavailable or failed publication returns its state
with no rows, totals or position.

Each person with at least one proven visit in the period contributes one row
under their account number. Takeover visits belong to the administrator. The
row's uncapped visit count and last proven presence come from the person's own
matching visits. Browser-session summaries retain their last sign-in.

If a dispute affects a person, their existing row keeps its last proven
presence and carries an unknown visit count. An affected person without a
proven visit in the period has no row. Only in that case is the period's people
total unknown, since the dispute could add a person. Each of the four totals
makes that decision independently.

The initial order is descending last presence and account number. The reverse
turns both keys, and number order uses the account number alone. Windows default
to 25 rows and return at most 50. The people total is exact through 500 and
capped above it. Anchors remain usable with an unknown or capped total. Numbered
pages and positions require an exact total. The People table will display these
rows with account labels and history links (not in the code yet — HIL-2756).

### Reading one person's visit history

`AnalyticsSectionReader::personVisitSnapshot()` reads proven visits by actor
for all time. It shares the visit list's fields, browser label batch, order,
anchors, window limits and count ceiling. The window uses the visits'
recorded actor numbers, including an administrator acting in a takeover.
Visits recorded under a merged account number stay under that number. The
person table uses this all-time window even when opened from a filtered list
(not in the code yet — HIL-2757).

`AnalyticsSectionReader::personVisitHistory()` answers whether the actor
has a proven visit. It checks [actor set completeness](#reading-a-publication)
before returning true for a proven visit. On a ready publication
with no proven visit, it returns null if the actor has a trace in an
undecided history and false otherwise. A waiting, unavailable or failed
publication also returns null. Both reads check the accepted marker and
pending transfers in the same PRIMARY snapshot as the evidence. Account
visibility and the page's missing-person response are handled by the person
page (not in the code yet — HIL-2753).

### Reading the visits of a session's actions

`AnalyticsSectionReader::actionVisitSnapshot()` reads a browser session's
loaded actions and their bounded count using the same rows and order as
the existing actions reader. The default order is ascending source moment
and row number, and number order uses the row number alone. Windows default
to 25 rows and return at most 50. The total is exact through 500 and capped
above it. Numbered pages and positions require an exact total. Anchored
windows remain available above the ceiling.

The publication reader checks the accepted marker and pending transfers
for this session in the same PRIMARY snapshot as the action window and count.
A pending transfer elsewhere leaves this session's numbers readable.
A waiting, unavailable or failed publication, or an absent session version,
leaves every visit number null. The publication state accompanies the
actions in every case.

A single lookup matches the window's stored attempt keys to action events
in the session version visible at the accepted generation. More than one
visit for the same key is a data error. A recorded refusal can have a proven
visit. An action stays in the window with a null number when its key or
proven placement is absent, including disputed boundaries and missing or
conflicting actor evidence. The last sign-in never supplies that proof.
The raw attempt keys remain internal. The actions table will consume
these numbers (not in the code yet — HIL-2758).

### Links in the examples

The examples use the following shorthand for addresses and proposed admin links.

- **V** and **S** are the current visit and browser-session numbers supplied
  by the card lookup and the internal visit list. The visit page and its
  navigation use these addresses
  (not in the code yet — HIL-2753, HIL-2759).
- **P** identifies the confirmed actor's history, giving **VS** for a guest
  and **VSP** for a person. The visit screens link to that history
  (not in the code yet — HIL-2759, HIL-2760).
- A takeover record supplies the administrator's history number and a separate
  target number. **VSP** links to the administrator and names the target
  separately (not in the code yet — HIL-2759, HIL-2760).
- **S only** means the internal action window keeps the session row with no
  visit number for lack of proof. The actions table will expose that choice
  (not in the code yet — HIL-2758).

| View | Navigation subject to the table permissions above |
|---|---|
| Vue visit detail | Open the surviving session and, for a confirmed person, the actor's history (not in the code yet — HIL-2759) |
| Vue Visits | Open the visit, session or confirmed actor's history (not in the code yet — HIL-2760) |
| Vue person detail | Open the person's visits and their sessions (not in the code yet — HIL-2761) |
| Vue People | Open the selected person's history (not in the code yet — HIL-2762) |
| Vue session action | Follow the action's own visit link when present (not in the code yet — HIL-2763) |
| React | Match the Vue destinations and restrictions (not in the code yet — HIL-2764) |
| Angular | Match the Vue destinations and restrictions (not in the code yet — HIL-2765) |

### Examples

Each case uses one logical browser session. Times omit zero seconds and
milliseconds. Letters apply to each visit in the row unless stated otherwise.
They describe addresses in the published history. Guest examples assume
evidence that establishes the guest participant.

**Two tabs and the last disconnect**

| Guest connections | Presence, visits and links |
|---|---|
| Node A 09:00–09:58, node B 09:55–10:00 | 1 span 09:00–10:00, still present at A's close. It is 1 guest visit **VS** |
| Outer tab 09:00–10:00, inner tab 09:15–09:20, next tab 10:01–10:10 | 1 span 09:00–10:10, measuring from the outer tab's close. It is 1 guest visit **VS** |

In the first case the last tab closes at 10:00:00.000. Each return below
ends at 10:10.

| Return after that close | Presence, visits and links |
|---|---|
| F5 or reconnect after 0, 20 000, 59 999 or 60 000 ms | 1 span 09:00–10:10 in each case. It is 1 guest visit **VS** |
| 60 001 ms | 2 spans, 09:00–10:00 and 10:01:00.001–10:10. They are 2 guest visits **VS** |
| No return | 1 span 09:00–10:00, end provisional until the minute is settled, duration one hour. It is 1 guest visit **VS** |

**Midnight and token rotation.** Ivan keeps a tab connected without actions
from 23:50 to 00:10. Rotation at 00:00 merges two rows of the same browser
session. The [vanished session number](#numbers-order-delay-and-volume)
already gives 404 on a new subscription. Before the transfer, one published
visit by Ivan corresponds to this interval. It matches the sole resulting
visit one-to-one.

- The session has 1 span 23:50–00:10. With Ivan's identity established, it is
  1 visit by Ivan **VSP**.
- The visit keeps its number across this session row merge.
- After the transfer is published, both daily selections include the visit
  once, with the same current number.
- **S** on the Vue visit page opens the surviving session (not in the code yet — HIL-2759).

**A shared browser**

| Events in source order | Visits and links |
|---|---|
| Proven guest from 09:00, failed sign-in, Ivan signs in at 09:05 and out at 09:10, guest action, Maria signs in at 09:11, disconnect at 09:20 | 4 visits — guest 09:00–09:05 **VS**, Ivan 09:05–09:10 **VSP**, guest 09:10–09:11 **VS**, Maria 09:11–09:20 **VSP** |
| Ivan disconnects at 10:00 after opening at 09:00, Maria returns 20 seconds later until 10:10 | 2 visits — Ivan 09:00–10:00 **VSP**, Maria 10:00:20–10:10 **VSP** |
| Admin connected 10:00–10:10, acting in Maria's account 10:05–10:08 | 3 admin visits **VSP** — 10:00–10:05, 10:05–10:08 (target Maria), 10:08–10:10, zero for Maria |
| Same takeover, direct sign-out and disconnect at 10:08 | 2 admin visits **VSP** — 10:00–10:05 and 10:05–10:08 (target Maria), zero for Maria |

- In the first row both attempts to sign in as Ivan belong to the first
  guest visit with evidence of a guest actor, even if the successful attempt and
  result share a millisecond.
- Ivan's history in that row has only 09:05–09:10 and Maria's only
  09:11–09:20.
- In view mode the Visits row for 10:05–10:08 exposes **VS** only, hiding
  both the administrator and Maria (not in the code yet — HIL-2754).

**Actions and views**

| Frames | Calculated visits and counts |
|---|---|
| Ivan's two tabs, both 12:00–12:10, each submit Save at 12:05:00.123 with proven context, one refused for lack of rights | 1 visit by Ivan 12:00–12:10 with 2 attributed attempts including the refusal |
| Same session, one more action without evidence of its actor | Still 1 visit by Ivan 12:00–12:10 with 2 attributed attempts and the added attempt unassigned |
| Proven guest opens a page at 09:00, changes parameters twice, one change repeats, Ivan signs in at 09:05, changes parameters once and disconnects at 09:10 | 2 visits — guest 09:00–09:05 with 3 views, Ivan 09:05–09:10 with 1 view, 4 views in all |

- The refused Save carries the Settings page key captured at acceptance even
  if its tab navigates before handling, and the other Save carries the absence
  of a page key because its frame precedes that connection's first page.
- The other Save shows a dash in its visit timeline row when the page field is
  visible to the reader (not in the code yet — HIL-2755).
- Both Saves link to Ivan's one visit and the unproven action has **S only**
  (not in the code yet — HIL-2758).
- The four views are [stored](#5-a-guests-page-views-and-a-sign-in) under one page
  opening, with no extra view for replaying the parameter change.

**Lost close.** Ivan's first connection opens at 09:00 and is last observed
at 09:59. Its server process has ended by 10:00. No close survives. Ivan
reconnects until 10:10, with no other tab unless specified.

| Return | Presence, visits and links |
|---|---|
| 10:01:00.001 | Every possible close at or before 10:00 leaves a gap over 60,000 ms: 2 spans — 09:00–unknown (incomplete, end between 09:59 and 10:00) and 10:01:00.001–10:10. They are 2 visits by Ivan **VSP**; **VSP** applies to this confirmed result |
| 10:00:30 | With possible ends from 09:59 to 10:00, a close before 09:59:30.000 would separate the return: 09:00 to that close and 10:00:30–10:10. A close at or after 09:59:30.000 would continue the presence, 09:00–10:10. While both outcomes fit the evidence, the boundary between 09:00–unknown and 10:00:30–10:10 is undecided. So is whether Ivan made 1 visit or 2. If later evidence moves the lower bound to 09:59:40, the possible gap is 30–50 seconds. That confirms 1 span 09:00–10:10, marked incomplete because the first connection's exact end is unknown. It is 1 visit by Ivan **VSP** |
| 10:01:00.001 with a second tab live on another node 09:58–10:02 | 1 span 09:00–10:10 despite the incomplete first connection, marked incomplete. It is 1 visit by Ivan **VSP** |

- While the 10:00:30 split is undecided, **S** is the known address. The
  publication supplies no current visit number for either hypothetical branch.
- During the first build the reader waits for publication. Once published,
  this disputed history has no number for either branch and no exact visit
  count. The later proof at 09:59:40 settles the count at one.
- A separate action with no actor proof remains session-only for that reason;
  the uncertain visit boundary does not change that rule
  (not in the code yet — HIL-2758).

**Correction of a published visit.** In this separate example the numbers
are illustrative and imply no sequence.

| Evidence at publication | Visits and links |
|---|---|
| Assume a single visit already published as #41 | 1 visit by Ivan, #41 09:00–10:10 **VSP** |
| A late close at 10:00 proves a 60 001 ms gap before the next opening | 2 visits by Ivan **VSP** — #42 09:00–10:00 and #43 10:01:00.001–10:10 |
| A late tab spans 09:59–10:01, leaving a 1 ms gap | 1 visit by Ivan, #44 09:00–10:10 **VSP** |

- Proven actions at 09:30 and 10:05 both link to #41 initially, then to #42
  and #43 respectively, then both to #44 in the internal action window.
  The browser-session screen will show these links (not in the code yet — HIL-2763).
- Once the split is ready, #41 gives 404, and after the merge #41, #42
  and #43 all give 404 (not in the code yet — HIL-2753).
- With the bridging tab loaded first, a file replay, a crash before
  publication or a change of owner, compare the final interval, actor,
  events, counts, links and incompleteness with a clean calculation.
  Different publication histories can allocate different fresh numbers.

## Visit Cube

Today's [Overview](#the-section-and-its-phase-1-screens) counts browser
sessions using [period starts in the reader's zone](time-zones.md#analytics-calendar-period-starts).
The page holds its first valid snapshot. The rules below apply the
[research design for calculated results](calculated-results.md#scope-and-status)
to visits. They specify no schema or locking mechanism.

[AnalyticsVisitCube](../../../framework/backend/Core/Analytics/AnalyticsVisitCube.php)
calculates the cells of one project hour. Take the answer for an hour or
a day only from
[AnalyticsVisitCubeTotal](../../../framework/backend/Core/Analytics/AnalyticsVisitCubeTotal.php).
Their first production callers are the cube agent
(not in the code yet — HIL-2847) and the summary agent
(not in the code yet — HIL-2850).

### From published visits to summaries

- `AnalyticsVisitsAgent` [publishes visits](#publishing-a-generation) with
  their events, links, counts, states, applied rule and cutoff.
- Run one **cube agent** per cluster in its own process as the sole writer
  of the cube, its progress and readiness (not in the code yet — HIL-2847).
- For the first build, read [intervals](#visit-storage) from one eligible
  visit publication in bounded pages, without reconstructing sessions,
  gaps, actors or visit numbers from raw events (not in the code yet — HIL-2847).
- Give the cube of one hour every state of that publication that applies
  at some moment from `L − 1 ms` through `R`, or from `L` in the first
  hour of a day, in any order and in pages of any size. A state that
  applies throughout that stretch and whose visit certainly ended before
  `L` may be left out.
- Read those states with `readSlices()` at `asOfTs = R` and
  `fromTs = L − 1 ms`, or `fromTs = L` in the first hour of a day
  (not in the code yet — HIL-2847).
- If the publication changes between pages, discard the unfinished selection
  and start again on one eligible publication (not in the code yet — HIL-2847).
- Build history without holding up collection or visit publication and
  exclude the cube agent's own service traffic from analytics
  (not in the code yet — HIL-2847).
- Run one **summary agent** per cluster in a separate process as the sole
  writer of summaries, their progress and readiness (not in the code yet — HIL-2850).
- Build summaries from the ready cube and exclude the summary agent's
  own service traffic from analytics (not in the code yet — HIL-2850).

The [single-writer rule](truth-source.md#core-rule) reserves changes to
each input for its owner. The [research design](calculated-results.md#superseded-work-and-cluster)
limits the raw SQL exception to raw data and cube building.
Write the finished summary tables through the [ORM](../orm/db-collection.md#finding-existing-logic)
(not in the code yet — HIL-2850).

### Project hours and days

[Project Hours And Days](time-zones.md#project-hours-and-days) describes the
calendar that resolves these periods.

- Use the effective [project zone](time-zones.md#server-utc-and-the-project-zone)
  and express each real calendar hour and day as `[L, N)` in UTC epoch
  milliseconds, from its first existing instant to the start of the next
  such period.
- Distinguish repeated local hours by absolute interval and offset. A skipped
  hour is no period.
- Omit a skipped hour from the counts entirely instead of reporting zero.
- Follow actual transitions, including half-hour changes and days lasting
  23 or 25 hours, without assuming a fixed period length.

### Counting a visit once per period

Count each distinct visit intersecting a real project hour once, using
the group proven at that hour's right edge (`guest`, `signed_in` or
`unknown`).
Keep identities, addresses and action contents out of the cells.

For a cutoff before `L` there is no answer for that period.
Otherwise require [continuous coverage](#coverage-and-lag) from `L` through
`R = min(N − 1 ms, confirmed cutoff)` inclusive.
`AnalyticsCubeWindow::within()` applies both rules to the confirmed
interval its caller passes.
Use the states applicable at this hour's `R` even when the first build
runs much later (not in the code yet — HIL-2847).

| Hourly quantity | Distinct visits to count |
|---|---|
| Starts | Visits starting from `L` through `R` inclusive |
| Carried in | Visits starting **before** `L` and still present at `L`, including a close exactly at `L` |
| Hour | Add the two disjoint counts for that hour |

A cell belongs to one group in one hour. It stores that sum, not its two
parts, and the signed change the hour makes to the day count. What has
no exact answer is stored as a count beside each of them, never as null:
a sum that skips a null would pass for an exact one.

- For a confirmed close this gives the [intersection rule](#reading-visits)
  `start ≤ R` and `end ≥ L`.
- A close at 11:00 touches the 11:00 hour, while a start at 11:00 contributes
  nothing to the 10:00 hour.
- For a day require continuous coverage from its start through its own
  `R`, including any partial last hour (not in the code yet — HIL-2850).
- Use `AnalyticsVisitCubeTotal::day()` to add the stored day changes of
  every hour, starting with the first hour of the day and using one ready
  cube publication (not in the code yet — HIL-2850). Count each visit once
  in its group at the day's `R`. Do not add hourly counts.
- In the first hour the day change is the day's count at `R`. In each
  later hour it is the day's count at that hour's `R` minus the day's
  count at `L − 1 ms`.
- Pass the hours of one day in order. `day()` refuses a day without its
  first hour, a break between hours, an hour of another day and a partial
  hour before the last.
- The hours of a day can come from different visit publications. Their
  changes add up exactly when both hours at a seam see the same states
  at `L − 1 ms`. A later visit publication must leave the states at already
  closed moments unchanged, including for open visits whose connection
  is in doubt (not in the code yet — HIL-3047). A group whose changes add
  up to less than zero has no exact count.
- Mark a group's day count incomplete if any of its hours is incomplete
  or undecided, or if the day has no exact count. An hour without an exact
  count is incomplete too.
- The cells answer for project hours and days only. Do not add days into
  a week, a month or another range: a visit across midnight counts in
  both days.
- For both the current hour and the current day say through which instant
  the answer holds (not in the code yet — HIL-2851).

**Evidence at the boundary**

- Count a confirmed open visit through the cutoff and advance its contribution
  with that cutoff, even across midnight without another event
  (not in the code yet — HIL-2849).
- An [unknown end](#presence-in-one-browser-session) alone proves no further
  presence.
- Withhold the exact count for a period and group if possible ends give
  different contributions. The total has no exact count then, and the
  other groups keep theirs.
- If all possible ends agree, keep the count and flag the incomplete
  evidence.
- Judge what is undecided at each period's own `R`. A dispute settled
  later in the same day gives the day its count back and leaves the
  closed hour without one.
- Preserve proven presence in a covered hour on a continuing connection
  even if a dispute affects the count in the hour of opening.
- Require evidence at `L` for a carry and evidence of a transition for a
  change of group, even if a [state resumes](#visit-storage) by `R` after
  a gap at `L`. A visit that started before `L`, has no state at `L` and
  has one at `R` leaves the hour without an exact count for its group at
  `R` and flags it incomplete.
- For the day look for the gap at the seam with the previous hour,
  `L − 1 ms`, and in the first hour of the day at `L`. A visit that started
  before the day, has no state there and has one at `R` leaves every group
  of the day without an exact count through the end of that day: its
  presence at the start of the day is not handed from hour to hour.
- When late proof joins two visits, take the vanished visit out of the
  day's count only if that day counted it. A visit closed before the day
  takes nothing from it. The change belongs to the hour where the join
  takes effect, and earlier hours keep their cells.
- Follow the [actor evidence](#who-acted-and-what-counts) through `R`,
  counting a takeover for the administrator and leaving the target out.
- Once input is settled, keep a proven visit with no participant proof
  in `unknown` for that edge, including it in the total without assigning
  it to guests or signed-in visitors.
- An unassigned action alone cannot establish a visit.

### Coverage and lag

[Loading](#loading) commits a file's facts, recorded losses and receipt
together. Replaying a marked file adds nothing. The receipt identifies
`(node_id, file_name)` and records load time in `loaded_ts`. Files from
[different nodes](#across-nodes) can overlap in event time, so that receipt
alone proves no continuous interval. The [accepted losses](#settled--do-not-reopen)
still apply.

A [ready page](#visit-storage) establishes which published states can be
read. A pass of the visit agent publishes the moment its input snapshot
proves for [every required node](#proven-progress-of-a-journal), and keeps the
published moment while no later proof exists.
The marker, `throughInputId` and the latest event time cannot establish
that all sources have finished. A silent or unreachable node can still
have undelivered facts. Adding `coveredThroughTs` and `throughLossId` does not
make a period ready either: a fact can reach its journal after the moment
was proven, and the [comparison](#reading-a-publication) shows it only once
its file is loaded.

- A newly published moment accounts for every node required at its switch,
  including facts that waited in an open file.
- Before confirming input through `R`, account for **every node required
  for the period**, including facts still in transit to its journal
  (not in the code yet — HIL-2847).
- Wait for all processing that can affect the period, including file
  loads, session and connection links, matching actor evidence to attempts
  and incorporating the results in the visit publication
  (not in the code yet — HIL-2847).
- Advance through quiet time only with positive confirmation from all
  required nodes, even if a timer has expired, the queue is empty or
  one node has already delivered a newer file.
- Keep pending input and an unknown coverage boundary distinct from a
  recorded loss. A registered loss does not hold back the files after it.
- Restrict the first build to continuous coverage confirmed for the
  selected visit publication (not in the code yet — HIL-2847).
- Wait for pending input and mark gaps due to loss as incomplete, even
  when the interval reader returns a ready empty page
  (not in the code yet — HIL-2847).
- With the ready cube, confirm the continuous portion of a specific visit
  publication that the cube has processed, stopping at the first gap even
  if a later portion is ready (not in the code yet — HIL-2847).
- With the ready summaries, confirm the continuous portion of a specific
  cube publication that the summaries have processed, stopping at the first
  gap even if a later portion is ready (not in the code yet — HIL-2850).
- Report each calculation's history bounds, state and lag behind its own
  input, and the cube's lag behind collection as well (not in the code yet — HIL-2852).
- Keep unknown lag distinct from zero and report an unprocessed publication
  even when the cutoffs agree (not in the code yet — HIL-2852).

For example, assume continuous coverage from midnight on 15 January 2026
UTC, with collection and published visits through 14:32, the cube through
14:30 and summaries through 14:00. The cube trails both visits and collection
by 2 minutes and the summaries trail the cube by 30 minutes
(not in the code yet — HIL-2852).

With visits confirmed through 14:32, if the cube's portion starting at 14:10
is still unapplied, the cube's confirmed coverage stops before 14:10 even
after a later portion finishes (not in the code yet — HIL-2847).
The summaries' coverage from that cube publication also stops before 14:10
(not in the code yet — HIL-2850).
If both visits and cube are through 14:32 and a newer visit publication
at 14:32 awaits processing, report it alongside zero time lag
(not in the code yet — HIL-2852).

### Advancing the open period

Under [Related Records](../signals/work-in-portions.md#related-records)
each owner commits related changes in one local transaction. No transaction
spans owners and a rollback produces no announcement.

The [visit publication](#reading-a-publication) carries the states needed
to read an earlier edge. A liveness check can publish a new generation
even at the same input mark and time coverage.

1. **Advancing cutoff.** Advance the open hour through confirmed input,
   closing it once at `N − 1 ms` only after [coverage and processing](#coverage-and-lag)
   reach that edge (not in the code yet — HIL-2848).
   Do not recalculate or rewrite closed hours during ordinary processing,
   including new activity after the edge, replay and restart
   (not in the code yet — HIL-2848).
2. **New publication at the same cutoff.** Check the new publication even
   when its date is unchanged and apply any relevant open work without
   reopening closed hours (not in the code yet — HIL-2848).
   A publication that changes only the set of people can wake the cube
   agent to check the new publication (not in the code yet — HIL-2853).
   When the visit slices, confirmed coverage and accepted input are unchanged,
   skip cube recalculation for that publication (not in the code yet — HIL-2848)
   and skip daily recalculation (not in the code yet — HIL-2850).
   Commit the cube result, its continuous coverage and the identity of the
   input processed together, leaving a concurrent publication pending
   (not in the code yet — HIL-2848).
3. **Summaries.** From one ready cube publication, commit the affected
   hourly and daily summaries, breakdowns, input identity, coverage and
   cutoff together even at an unchanged date (not in the code yet — HIL-2850).
   Advance the open day and close it once its own last millisecond is
   covered and processed, without recalculating or rewriting closed days
   during ordinary processing (not in the code yet — HIL-2850).

A [change of basis](calculated-results.md#which-changes-require-a-reset)
is a separate case under HIL-2337. After an accepted reset, rebuild the
affected history at each period's own edge on the requested basis
(not in the code yet — HIL-2870).

| Handoff | After commit | Automatic recovery even if the notice is lost |
|---|---|---|
| Visits to cube | Use notices only to wake the cube agent after a new visit publication, including one at the same cutoff or a coverage advance without changed visits (not in the code yet — HIL-2853). Duplicate or reordered notices have no second effect (not in the code yet — HIL-2853). | Find unprocessed publications and coverage advances in committed state, even without new actions or changed visit rows (not in the code yet — HIL-2853). Catch up without waiting for another visit, polling every tick or requiring a manual start (not in the code yet — HIL-2853). |
| Cube to summaries | Only wake the summary agent, with no second effect on duplicate or reordered notices (not in the code yet — HIL-2854) | Find new committed cube publications and catch up the summaries without waiting for another visit, polling every tick or requiring a manual start (not in the code yet — HIL-2854) |

### Attempts and publication

See [handover](calculated-results.md#superseded-work-and-cluster) and
[recovery after failure](../signals/work-in-portions.md#after-a-failure).
Under [the storage rules](../framework-first.md), durable facts belong in
the database. Process memory and [runtime state](../runtime/rt-context.md#rtcontext-vs-dbcontext)
are lost on restart.

| Obligation | Cube | Summaries |
|---|---|---|
| Survive restart | Preserve the actual basis, current attempt and completed work (not in the code yet — HIL-2846) | Preserve the basis, completed work and an independent current attempt tied to one specific cube publication (not in the code yet — HIL-2850) |
| Write data, progress or readiness | Allow only the current cluster owner on the current cube attempt, excluding a former owner or superseded attempt even on the same basis (not in the code yet — HIL-2846) | Allow only the current summary owner on the current attempt, excluding earlier work even on an identical basis and cutoff (not in the code yet — HIL-2850) |
| Unfinished whole | Discard all unfinished portions unseen and start again from published visits without a saved cursor (not in the code yet — HIL-2846) | Discard all unfinished portions unseen and start again from the ready cube without a saved cursor (not in the code yet — HIL-2850) |

### What a reader can use

Read the finished summary tables through the ORM and take the count,
breakdown, applied rule, step, zone, UTC calendar boundaries, coverage and
cutoff from **one publication** (not in the code yet — HIL-2851).
Use its confirmed cutoff as the data date, independent of load, publication
and read times (not in the code yet — HIL-2851).
Check both the total and the historical breakdown against the
[published visit states](#visit-storage) for the same absolute period
boundaries and the same visit publication. Include all contributions,
including those outside the ordinary list's window or count limit
(not in the code yet — HIL-2851).
For example, the unnumbered disputed remainder can be visible at `R = 110`
even when absent at `L = 95`, as in the
[interval reading example](#visit-storage). Its presence can leave the
exact count unresolved (not in the code yet — HIL-2851).
Use the [ordinary visit list](#reading-visits) as an additional check only
when the contributions and their boundaries are proven to match
(not in the code yet — HIL-2851). The list can already show a different
participant or [replacement numbers](#corrections-and-visit-numbers).

Apply [Part Or Whole](../signals/work-in-portions.md#part-or-whole) and
the [reset design](calculated-results.md#invalidate-build-publish).

| State of the requested result | Answer |
|---|---|
| Waiting for the first whole result, including pending input or unresolved links | Waiting, with no count or data date (not in the code yet — HIL-2851) |
| Period outside confirmed coverage | Uncovered, with no count (not in the code yet — HIL-2851) |
| Settled input and proven visit with unknown participant | Include the visit in the total and show the unknown group (not in the code yet — HIL-2851) |
| Loss or incomplete presence evidence | Show the incompleteness and withhold any count the evidence leaves undecided (not in the code yet — HIL-2851) |
| Failure with no valid whole result | Failure, with no count or data date (not in the code yet — HIL-2851) |
| Ready, covered and empty | Only this result warrants **0** with its data date (not in the code yet — HIL-2851) |
| Ordinary advance or new publication at the same cutoff on a valid basis, including a failed replacement | Keep the last whole answer with **its own** date and show the new work's state separately (not in the code yet — HIL-2851) |
| Accepted reset of this result | No old count or date, even on failure, a return to the former settings or completion of the cube alone (not in the code yet — HIL-2871) |

- Keep the last valid summary intact until its replacement commits as a
  whole (not in the code yet — HIL-2850).
- A project-zone change on restart affects every current cube and its
  dependent summaries (not in the code yet — HIL-2868).
- Limit a definition change to its dependents and leave shared results
  intact on a personal zone change (not in the code yet — HIL-2868).
- At acceptance of a reset invalidate the affected results, progress and
  readiness together (not in the code yet — HIL-2869).
- Serve an affected summary again only once a whole replacement for the
  current attempt is ready (not in the code yet — HIL-2871).

See [Rebuilding Visit Totals](calculated-results.md#rebuilding-visit-totals)
for the detailed redefinition and rebuild procedure.

### Hour and day examples

Each row in the first table is independent. Assume a UTC project, full coverage
from 15 January 2026 00:00Z through the cutoff on 16 January at 23:59:59.999Z,
and ready results. Visits start on the 15th. Times omit zero seconds and
milliseconds. Hours and days appear in chronological order.
The [participant examples](#examples) explain the last two rows.

| Input | Hourly cube | Day change in those hours | Daily summary |
|---|---|---|---|
| Guest 10:50–11:10 | 10:00 and 11:00 hours — 1, 1 | +1, 0 | 15 January — 1 (not in the code yet — HIL-2850) |
| Guest 10:50–11:10 plus a separate guest visit 11:15–11:20 | 10:00 and 11:00 hours — 1, 2 | +1, +1 | 15 January — 2 (not in the code yet — HIL-2850) |
| Signed in 23:50–00:10 | 23:00 and 00:00 hours — 1, 1 | +1 for 15 January, +1 for 16 January | 15 and 16 January — 1, 1 (not in the code yet — HIL-2850) |
| Guest from 09:00, failed sign-in, success at 09:05, disconnect at 09:10 without return | 09:00 hour — 1 guest and 1 signed in, total 2 | +1 guest, +1 signed in | 1 guest and 1 signed in, total 2 (not in the code yet — HIL-2850) |
| Administrator 10:00–10:10, takeover 10:05–10:08 | 10:00 hour — 3 signed-in visits by the administrator, 0 by the target | +3 signed in | 3 signed-in visits by the administrator, 0 by the target (not in the code yet — HIL-2850) |

In the first row the hours hold 1 and 1 and the day holds 1: the visit is
carried into the 11:00 hour and starts nothing there, so that hour changes
the day by 0. A day is the sum of its changes, never of its hours.

**Still connected at midnight.** Keep the signed-in connection from 23:50
open without further actions. For this variant coverage runs from 15 January
2026 00:00 UTC through each stated cutoff.

| Cutoff | Hourly contribution | Daily calculation | Ready daily answer |
|---|---|---|---|
| 15 January 23:55Z | 1 in the 23:00 hour (not in the code yet — HIL-2849) | One start, a day change of +1 in the 23:00 hour, gives 1 for the 15th (not in the code yet — HIL-2850) | Show the ready count for the 15th as of 23:55Z (not in the code yet — HIL-2851). The 16th has no answer at this cutoff (not in the code yet — HIL-2851). |
| 16 January 00:05Z | 1 in the 00:00 hour without a new start (not in the code yet — HIL-2849) | Zero starts plus one visit carried in, a day change of +1 in the first hour, gives 1 for the 16th (not in the code yet — HIL-2850) | Show the ready count for the 16th as of 00:05Z (not in the code yet — HIL-2851) |

When coverage advances to 00:05Z with the same visit rows, the cube agent
finds the advance in the committed visit publication even if the notice is
lost (not in the code yet — HIL-2853).
Once the cube publishes its new result, the summary agent finds that
publication and catches up (not in the code yet — HIL-2854).

**Repeated hour.** Assume full coverage of 25 October 2026 in
`Europe/Warsaw`, from 24 October 22:00Z through the cutoff on 25 October
at 22:59:59.999Z. One guest visits on 25 October from 00:50Z to 01:10Z,
locally 02:50 +02:00 to 02:10 +01:00.

- The 25-hour day has two 02:00 hours starting at 00:00Z and 01:00Z
  respectively.
- Each hour counts 1 guest visit. The first changes the day by +1 and
  the second by 0.
- The ready summary for 25 October counts 1 guest visit (not in the code yet — HIL-2850).

### Late proof and new activity

In the following three cases assume UTC and one continuous connection.
Yesterday's last millisecond is `R = 23:59:59.999Z`. The point and stream
checks in
[AnalyticsVisitSlicesIntegrationTest](../../../framework/tests/Integration/AnalyticsVisitSlicesIntegrationTest.php)
exercise the published states. They do not establish coverage.

**Attempt at 23:59, proof at 00:05.** The connection opens at 23:58.
In `testLateConfirmationUsesTheAcceptedAttemptDateInEitherDeliveryOrder`,
the first publication still reads `unknown` at `R`, even with separate
guest activity at 00:01. Once the proof at 00:05 matches the 23:59 attempt,
the stream shows `guest` from 23:59 and the point at `R` gives `guest`.
Delivering the proof before the morning activity gives the same states.

- Wait for the outstanding match and its publication before confirming
  yesterday's input (not in the code yet — HIL-2847).
- With all required input processed, close yesterday's last hour with
  one guest visit (not in the code yet — HIL-2848).
- Close yesterday with one guest visit from that covered cube result
  (not in the code yet — HIL-2850).

**Opening at 23:59, new action at 00:01.** There is no outstanding
evening attempt. In `testFirstGuestActivityKeepsThePreviousCalendarEdge`,
the first proof of a guest belongs to the new action. The published state
at `R` stays `unknown` across the switch, after cleanup and on a first
build with both files. The state at 00:01 is `guest`.

- With continuous confirmed input, keep the closed 23:00 hour at one
  `unknown` visit and advance the new hour to one guest carried in
  (not in the code yet — HIL-2848).
- Leave yesterday at one `unknown` visit and count one guest today through
  00:01, carried across midnight without another start
  (not in the code yet — HIL-2850).

**Opening at 10:59, new action at 11:01.** In the hourly variant of the
same test the day stream contains `unknown` followed by `guest` for the
same opening and local sequence. Assume no later change of group.

- Once the input through 10:59:59.999 is confirmed, close the 10:00
  hour with one `unknown` visit and keep it unchanged after 11:01
  (not in the code yet — HIL-2848).
- Through 11:01 the 11:00 hour has one guest carried in and no start.
  The day changes are +1 `unknown` in the 10:00 hour, then +1 guest and
  −1 `unknown` in the 11:00 hour.
- Through 11:01 and at the covered end of the day, one start and no
  midnight carry give one visit, now in the guest group
  (not in the code yet — HIL-2850).

Given the same basis and equivalent confirmed input, a late first build
must match the result at closure because it selects the states at each
period's `R`
(not in the code yet — HIL-2847).
An explicit rebuild with equivalent available evidence must reproduce
that answer too (not in the code yet — HIL-2870).

**Visibility at the same cutoff.** Assume a whole daily summary through
11:01 in the last example and a new cube publication with the same
cutoff and evidence.

| Summary publication | What the reader gets |
|---|---|
| Ordinary replacement fails | Failure alongside the previous whole answer, one guest as of 11:01 (not in the code yet — HIL-2851) |
| Replacement commits | One guest as of 11:01 with all fields from the new publication (not in the code yet — HIL-2851) |
| Same failure on the first build | Failure without a count or data date (not in the code yet — HIL-2851) |
| Same failure after an accepted reset | Failure without a count or data date (not in the code yet — HIL-2871) |
| Separate covered day calculated through 11:01 with no visits | 0 as of 11:01 (not in the code yet — HIL-2851) |

**Lost close.** In a separate case, assume all input is settled from
midnight through 10:15Z on 15 January 2026 UTC, including a known loss.
In the [lost close example](#examples) the first connection
opens at 09:00 and ends somewhere between 09:59 and 10:00 inclusive.
For this variant, assume a return at 10:01:00.001 and a final close at 10:10,
with only those two connections.

- The 09:00 hour counts 1 visit with incomplete evidence and changes the
  day by +1.
- The 10:00 hour could have 1 or 2 visits depending on whether the first
  visit touches 10:00. It has no exact count and changes the day by +1,
  for the return.
- Even the latest possible first end leaves a gap of 60 001 ms before
  the return, so two starts give a daily count of 2 with incomplete
  evidence (not in the code yet — HIL-2850).
- Show the 09:00 hour and day counts, both as of 10:15Z and both with
  incomplete evidence (not in the code yet — HIL-2851).
- Report the 10:00 hour as incomplete without an exact count
  (not in the code yet — HIL-2851).

## The Admin Section

### The section and its Phase-1 screens

Analytics is a framework admin section ([admin-features.md](admin-features.md)).
Its existing page key is `hilos_analytics`, its route is `/hilos/analytics`, and
it inherits `PageAccessLevel::ADMIN` from `AbstractHilosPage`. The framework's
`AbstractHilosAnalyticsAgent` serves it and exposes `AnalyticsSectionReader` to
its pages; chat's subclass only binds that base. The section has no feature case
of its own. `HilosFeature::ANALYTICS` requires the section agent and page, and
activation refuses either artifact without the feature. The dashboard's served
page list controls card availability; the overview card is visible in a view
layer that has built the section, which all three layers have.

The approved research design for calculation bases, invalidation and rebuilding
is [calculated-results.md](calculated-results.md). It is a target, not built
behavior; the first-snapshot reader-zone Overview below remains today's code.

- The overview has a stable server/core contract: an opening of
  `hilos_analytics` returns one `data.analyticsOverview` snapshot with the
  captured reader zone, week/day/hour starts, one common `asOfTs`, and exact
  session counts for those periods. The core projection holds the first complete
  valid answer for the current page scope; a later answer or reconnect does not
  replace it, though reconnect may cause the backend subscription to run again.
  Vue, React and Angular render three aggregate tiles from that captured snapshot,
  under the shared section head. Each layer links a tile to Browser sessions at
  the corresponding `this-week`, `today` or `this-hour` period, including when
  its count is zero, when its router resolves that list path; otherwise the count
  remains text. Links appear only after the overview snapshot is complete. The
  captured snapshot is not carried into the list, which opens with its own period
  context.
- A browser-session page shows its actions in order — when, on which page, and
  the action's name. Its key is `hilos_analytics_browser_session`, its route is
  `/hilos/analytics/browser-session/{browserSessionId}`, and its SDK view is
  `HilosAnalyticsBrowserSessionPage` in Vue, React and Angular. The opening `page_response` carries the
  short browser description and last signed-in person in `data.browserSession`,
  with `data.pageLabel` naming the session. Chat and Binance opt the Vue detail
  page into the shared entity head; Tasks, ecommerce-shop and Solar System Model
  opt the React page in; Polls and OnlineTesting opt the Angular page in. Each
  project uses its complete provider entry. Its circular visual uses the shared
  catalog's `bi-window` icon, its description is the owner lead, and
  `bindPageInstanceName` in Vue and
  Angular, or `usePageInstanceName()` in React, sends the permitted live label to
  the head, final breadcrumb entry and document title. Angular reads the label
  from the current page scope; an undefined label falls back to the catalog, an
  empty string is valid, and the URL number is not reconstructed as a name. Only
  Overview is eligible, so the shared head remains while its tab row is hidden.
  Before identity arrives, the views show a circular head skeleton; the body keeps
  its existing two-line header skeleton. The existing two-line
  browser/last-signed-in header and actions table remain in the body. A
  view-mode viewer gets the generic label `Browser session`; personal header
  values are `Hidden`, without the personal number.
- The People list has key `hilos_analytics_people` and route
  `/hilos/analytics/people`. It is a thin subscription served by the existing
  Analytics agent: its page payload is empty, and one `page_response` carries
  the catalog, shared Analytics head and table. The Vue bindings expose the
  `Overview`, `Browser sessions` and `People` tabs in Chat and Binance, with
  People active on this page. Tasks, ecommerce-shop and Solar System Model mount
  the React Overview, Browser sessions and People pages, with the same three
  tabs; Polls and OnlineTesting mount the Angular Overview and People pages.
  Each project's row contains the pages its kit serves. In Polls and
  OnlineTesting, `PeoplePage` extends `AbstractHilosAnalyticsPeoplePage` and is
  registered in `PAGES`; its existing Analytics agent supplies the subscription
  route. Each project registers `HilosAnalyticsPeopleTable` in its
  `TableContext` and `TABLES`, then binds it to `PeoplePage::PAGE` in
  `PAGE_TABLES`. The page and table are optional; `HilosFeature::ANALYTICS` does
  not require them.
  The accessible table/list name is `Analytics`, supplied by the section's one
  heading.
- People groups rows from `hilos_analytics_browser_session` where
  `user_identity_type` is `user_id` and the identity is a positive safe numeric
  value. It groups by numeric user id and includes sessions whose closed
  `[first_seen_ts, last_seen_ts]` interval touches the selected closed
  `[periodStart, asOfTs]` interval. `Any time` has no lower bound. For each
  person, `sessionCount` and maximum `last_seen_ts` are computed over every
  matching session before anchors and the row limit; `sessionCount` is exact,
  and the maximum is not clamped to `asOfTs`. Historical actor events and
  visits are not a source for this list.
- The shared `Period` filter offers `Any time`, `This hour`, `Today` (the
  opening choice) and `This week`. Its browser time zone and calendar starts
  are captured for the page scope; the context does not follow later zone
  changes or a timer. A missing context gives a cold empty window without SQL;
  partial or invalid context is refused. Windows open with 25 rows and cap at
  50, ordered by `lastSeenTs` descending and numeric user id for ties.
- A People row keeps its numeric user id only in the envelope `rowKey`; the
  inline `person` slot contains `name`, `sessionCount` and `lastSeenTs`. Names
  come from the mounted `Hilos::$db->users` collection for rows in the window;
  an absent account is shown as `Deleted user #<id>`. The Vue, React and Angular
  lists link the public number to the registered Person page. The standard
  total and Period facets remain available as aggregate counts capped at 500,
  with an exactness flag. In admin view mode all three row values are Hidden
  while the public number remains. The table does not declare them
  `notPersonal()`, and it removes a hidden `lastSeenTs` sort. Viewer anchors
  carry only the public `rowKey`, without its hidden moment. People has no
  search, actions or live updates.
- A person's page lists the browser sessions in which they were the last to
  sign in — first and last seen, browser and the number of actions — each
  session number linking to its session page. Its key is
  `hilos_analytics_person`, its route is `/hilos/analytics/person/{userId}`, and
  its SDK view is `HilosAnalyticsPersonPage` in Vue, React and Angular. The entry is the admin user
  card: its `analyticsEnabled` is true while the feature is on and the project
  registers the person page, and the card then links here, on a merged card
  too. The opening `page_response` keeps `data.pageLabel` and adds top-level
  `data.name` and `data.photo`, each `string | null`; `pageLabel` remains
  `Name (#N)` or `Deleted user #<id>`. For an administrator, `name` is the
  current raw `users.name`, or null after deletion, and `photo` is the published
  avatar URL when `HilosFeature::PROFILE_PHOTO` is enabled and a photo is
  published, otherwise null. Both use `WireField::column` for `users.name` and
  `userPhotos.fileId`. A viewer gets Hidden for both fields, even when no photo
  is published. A user or photo source failure remains a page failure; this
  adds no request or live fan-out.
  Chat and Binance opt the Vue page into the entity head; Tasks, ecommerce-shop
  and Solar System Model do the same for React; Polls and OnlineTesting do the
  same for Angular. All three use the permitted `pageLabel` for the owner name
  and breadcrumb, with `name` and `photo` from the same `page_response` snapshot
  for the avatar. The avatar shows initials/name and
  the published photo, falls back to initials when the image fails, and shows
  `bi-person` for a deleted or hidden name; a hidden photo is not used as an
  image source. A live empty name remains distinct from a deleted person and
  may have a published photo. The React page supplies a blank circular picture
  through `headSkeletonVisual` while the answer is pending. Angular uses the
  scoped `hilosAnalyticsPerson` name and photo, binds the permitted `pageLabel`
  with `bindPageInstanceName()`, and passes a blank circular template through
  `HilosAdminPage` to the optional `HilosPageHead.skeletonVisual` input. The
  description is the current catalog lead about browser sessions, not
  visit-based copy; name and photo do not receive live updates. The heading and
  the table remain a snapshot of the subscription, without live updates. It
  remains an all-time page and does not
  inherit the People period. In the shared head it is a child of People; direct
  opens and list links resolve `Hilos › Analytics › People › Name (#N)` with
  the current permitted name, or the deleted-user label. A view-mode viewer
  receives the catalog label `Person` and the session numbers, with Hidden in
  place of every other value.

- The Browser sessions list has key `hilos_analytics_browser_sessions` and route
  `/hilos/analytics/browser-sessions/{period?}`. It is a thin admin subscription
  served by the existing Analytics agent: its own page data is empty, and one
  `page_response` carries the catalog, shared Analytics head and table. The
  route's `period` is `this-hour`, `today`, `this-week` or `any-time`. A bare or
  unknown nonnumeric segment selects Today; explicit `any-time` selects the
  unbounded period, represented by absence of `period` on the table wire. The
  browser calendar and time-zone scope are captured before the first viewport.
  Reset returns to that context-only baseline. Filter changes synchronize the
  URL with `replacePath` without resubscribing; the selected period is recovered
  for same-page navigation, Back and F5. The list does not refresh on a timer or
  receive a snapshot from the overview tiles.
- The list has its own `hilosAnalyticsBrowserSessionList` table and inline
  `browserSession` slot. Its public session number is only the envelope
  `rowKey`. The six personal values are `lastSignedInUserId`,
  `lastSignedInUserName`, `browser`, `firstSeenTs`, `lastSeenTs` and
  `actionCount`. The current account name comes from the mounted users
  collection; a guest has a null id, while a non-null id and null name means the
  account was deleted. Browser is nullable. In admin view mode all six values
  are Hidden, while the public session link, aggregate count and facets remain.
  No private value is a sort anchor, and numbered sorting uses `rowKey` only.
  The default order is `lastSeenTs` descending (or ascending in reverse), with
  numeric id breaking ties. Windows open at 25 and cap at 50. Aggregate totals
  are capped at 500 with a probe row to report whether the ceiling was exceeded;
  facets exclude the current Period facet while retaining the captured context.
- For this list, `AnalyticsSectionReader` reads raw browser session facts
  outside the ORM.
  `AnalyticsSectionReader::browserSessionPeriodSnapshot()` builds one Browser
  sessions table response.
  Its single non-locking SQL statement reads the selected window, bounded total
  and any anchor boundary count used to derive its position together. The
  internal `AnalyticsBrowserSessionListSnapshot` carries
  `sessions`, `totalCount`, `totalExact` and `rowsBefore` for that call only;
  each viewport response uses its own captured `asOfTs`.
  Afterward, action counts are read for the selected window and account labels
  are read from the mounted users collection. This enrichment is outside the
  statement snapshot and does not affect its membership or metadata. Later
  viewport requests, facets and Overview use separate reads and do not share
  this snapshot.
- `AnalyticsSectionReader::browserSessionPeriodWindow()`,
  `browserSessionPeriodCount()` and `browserSessionPeriodCountBefore()` remain
  independent reads; `browserSessionPeriodCount()` supplies the list's Period
  facets. Each facet request shares its captured `asOfTs` across options, but
  those counts are separate from the table statement. The closed interval
  overlap includes guests: `first_seen_ts <= asOfTs`, and, when the selected
  period has a lower bound, `last_seen_ts >= periodStart`. Action counts cover
  only the selected window and do not multiply totals or facets. A cold read
  without context returns an empty result without SQL; partial or invalid
  context is refused.
  The existing FILTER_USER detail table and person-page behavior are unchanged.
- In Chat and Binance, Vue renders the Browser sessions page and its Overview,
  Browser sessions and People tabs. Tasks, ecommerce-shop and Solar System Model
  render the same page and tabs in React; Polls and OnlineTesting do so in
  Angular. Each project's `BrowserSessionsPage` extends
  `AbstractHilosAnalyticsBrowserSessionsPage` and is registered in `PAGES`; its
  existing Analytics agent supplies the subscription route. Each project
  registers `HilosAnalyticsBrowserSessionListTable` in its `TableContext` and
  `TABLES` and binds it to `BrowserSessionsPage::PAGE` in `PAGE_TABLES`. The
  project's view mounts `HilosAnalyticsBrowserSessionsPage` with its
  `HilosAnalyticsContext` — from `@hilos/vue/admin/analytics` in Chat and
  Binance, `@hilos/react/admin/analytics` in Tasks, ecommerce-shop and Solar
  System Model, and `@hilos/angular/admin/analytics` in Polls and OnlineTesting.
  This list adds no
  separate Analytics feature requirement. The session catalog entry remains a
  child of Browser sessions, so that ancestor is present whether the detail is
  opened from the list, from Person, or directly (the list, period and parent
  breadcrumb behavior is HIL-1741). In Chat and Binance, the complete Vue
  provider entries opt the detail into the shared entity head, and the complete
  React entries of Tasks, ecommerce-shop and Solar System Model and Angular
  entries of Polls and OnlineTesting do the same. The framework default and other
  providers retain the legacy head.
  The first existing `page_response` supplies the head identity with
  the page data. No DB/RT field, signal, DTO, route, request, payload key or URL
  was added for this head. The existing two-line session header, actions table
  and missing-session 404 lifecycle are unchanged.

The sessions-based People list above is Phase 1. See
[Browser Visits](#browser-visits) for the separate visit rules and
[Visit Cube](#visit-cube) for hourly counts and daily summaries.
Reports, cubes, retention and live updates are outside Phase 1 (HIL-1402).

### The reader and the facts it reads

`AnalyticsSectionReader` provides bounded, typed reads of raw analytics
facts through SQL. It returns a nullable session
summary by numeric id and key-anchored windows of actions, browser sessions and
people grouped from browser sessions.
Actions open in `(created_ts, id)` ascending order, sessions in
`(last_seen_ts, id)` descending order; each time order also serves its reverse.
A window without an order runs by row number ascending. Each read is capped at
50 rows and takes a typed anchor, a direction and a bounded skip for a numbered
page. Table totals and counts before an anchor stop at the framework ceiling
of 500, probing one extra row to distinguish an exact count from `500+`.
People's per-person `sessionCount` remains exact and is not subject to that
table-total ceiling. Counts for session summaries cover only connections
already attached to the selected sessions. These bounds apply to detail reads
and the People list, not the three overview aggregates.

The internal [people-by-visit read](#reading-people-by-visit-period) groups
published visit records by actor through the mounted analytics collections.
The [person's visit window and history check](#reading-one-persons-visit-history)
use the same records for one actor across all time. The internal
[session action window](#reading-the-visits-of-a-sessions-actions) uses the
existing action rows and adds proven visit numbers through the mounted visit
events collection. Current screens still use the existing browser-session
reads.

`AnalyticsSectionReader::overviewSnapshot()` counts raw browser sessions with
one parameterized `SELECT` from `hilos_analytics_browser_session`. The
[visit collections](#visit-storage) for `AnalyticsTables::VISIT_ENTITIES`,
mounted in `HilosDbContext` under `ANALYTICS`, hold a separate publication of
calculated visits.
Each count includes a session whose closed `[first_seen_ts, last_seen_ts]` interval
intersects the corresponding closed `[periodStart, asOfTs]` interval; touching
either boundary counts. A session contributes once per period, guests and signed
in accounts are included together, and actions or connections do not multiply
the count. There is no join. An empty selection returns zero; a query failure
does not become zero. These three exact nonnegative safe-integer counts have no
500-row ceiling.

Four framework tables expose these reads with 25-row opening windows:
`hilosAnalyticsActions`, filtered by `browserSession`, carries the inline
`action` slot (`createdTs`, `pageName`, `actionName`), and
`hilosAnalyticsBrowserSessions`, filtered by `user`, carries the inline
`browserSession` slot (`firstSeenTs`, `lastSeenTs`, `browser`, `actionCount`),
`hilosAnalyticsPeople`, filtered by the selected `period`, carries the inline
`person` slot (`name`, `sessionCount`, `lastSeenTs`), and
`hilosAnalyticsBrowserSessionList`, filtered by the selected `period`, carries
the inline `browserSession` slot described above.
The numeric identity belongs to the fragment's `rowKey`, never an `id` in the
slot. For the two detail tables, a missing preset gives an empty window without
SQL; a value other than a positive integer refuses the window. For People, a
missing period context gives a cold empty window without SQL, while a partial
or invalid context is refused.
These tables have no search, mutations or live source-change frames. The
frontend core supplies their controllers, column declarations, row readers and
local-time labels. In all three view layers the browser-session page opens the
actions table with its route's session number as the preset, and the person
page opens the browser-sessions table with its route's `userId` as the preset.
The People table and Browser sessions list are rendered in Vue, React and
Angular.

The section agent also answers the read-only `test:analytics:browser-session`
command through the existing non-production command-channel gate. Given a
positive integer `userId`, it returns `browserSessionId` (null until loaded)
and `actionNames`: at most 50 names from that user's latest browser session,
through the same bounded reader. It writes nothing and exposes no browser
endpoint; e2e polls it to observe journal rotation and writer loading before
opening the page. Existing browser-session consumers keep this command
unchanged; published visit proofs use `test:analytics:visit` below. The
browser-session E2E currently lives in PMD,
solar-system-model and preferans; the Angular accessibility proof remains in
polls. Shared checks
live in `framework/frontend/e2e/analytics.ts`
(HIL-1422). The shared `expectAnalyticsBrowserSessionHead(expect, page,
label)` checks one `h1` with the exact label and an id, one current breadcrumb
entry that is not a link and whose own words are that label, the Browser
sessions crumb as a link by name to the list's address, and the real actions
table, named by that `h1` through `aria-labelledby`. It does not read classes or
the order of nodes. PMD's
`demo/pmd/tests/e2e/tests/analytics-browser-session.spec.ts` checks user and
administrator sessions and reloads the current address; its
`demo/pmd/tests/e2e/tests/analytics.spec.ts` checks the viewer's list-to-session
path, generic head and `Hidden` values. The existing
`expectAnalyticsSessionReturn` and `expectAnalyticsSessionHeader` keep their
`locator.or` legacy/shared title lookup and `toHaveCount(1)` assertion; the
legacy title is now met only by the Angular carriers. The mirrored order,
privacy and body/frame assertions remain unchanged. PMD also has a People flow in
`demo/pmd/tests/e2e/tests/analytics.spec.ts`. Solar System Model carries the
React overview, Browser sessions, People-to-Person and Period flows in
`demo/solar-system-model/tests/e2e/tests/analytics.spec.ts`: each count opens
the list on its own period, Period and Reset rewrite the address without a new
subscription, and F5, Back and Forward keep the addressed period; a real
session opens from the list and returns by its crumb, and Signed in opens
Person, whose session link has the same return; a viewer receives Hidden
values with only public session links. It keeps the User-to-Person-to-session
regression in
`demo/solar-system-model/tests/e2e/tests/analytics-browser-session.spec.ts`,
which also checks the session head, F5 and the crumb back to the list. The
Analytics
accessibility group in `demo/tasks/tests/e2e/tests/a11y.spec.ts` checks the
count links' names and Enter, and the keyboard path through the list, People,
Person and session and back to the list.
Preferans carries the Angular People-to-Person and Period/Reset journey, including
one opening Today viewport without an extra Any time request, reuse of the
captured context, the first name/photo reply, direct entry, F5, and Back/Forward
in `demo/preferans/tests/e2e/tests/analytics.spec.ts`; its separate
`analytics-browser-session.spec.ts` keeps the User-to-Person-to-session
regression, including session ownership, action order and viewer privacy. Polls'
Analytics accessibility group in `demo/polls/tests/e2e/tests/a11y.spec.ts` checks
keyboard links, sort direction, current-page state, one heading and table name,
return/focus behavior, and the People/Person table semantics. These People
navigation and accessibility checks are not implied for other demos.
Every action of the registered person's session stands on `main`, checked by
`expectAnalyticsActionsOnPage`.

The cluster proof is `demo/online-testing/tests/e2e/cluster/live/analytics.spec.ts`
(HIL-1423), run through `test:cluster:e2e` on the existing three-master stand.
Each master records a real registration and the next master serves its session
page to a separately registered administrator. Shared checks cover isolation,
source order, reversed sorting and the absence of bodies in DOM and frames.
CDP confirms the actual master of every WebSocket upgrade; the harness's leader
and term stay unchanged. Before and after each pair, fresh node journals prove
one reader on that leader and one journal agent per member, and the single
writer agrees with its started POLICY placement. Replayed stops, worker deaths
and daemon restarts prevent historical starts from counting as live copies.
One pair therefore crosses follower → leader reader → another follower without
assigning a fixed master the leader role. This is a live-only snapshot proof;
failover and live page updates are outside it.

The section agent answers `test:analytics:browser-entry` in `test`, `dev` and
`local` through the same command-channel gate. The
[CLI invocation](../cli/commands.md#analytics-browser-entry-count) supplies a list
of 1–16 entry keys and the six expected domain and UTM fields. The reader counts
loaded rows with a supplied key and exact matches on all six fields, including
nulls. Repeating a key still counts its row once. A successful reply carries
only `count`, including zero. A read failure returns
`Cannot read analytics browser entry` as the error message.

The section agent (`AbstractHilosAnalyticsAgent`, `HilosAgentType::HILOS_ANALYTICS`)
also answers `test:analytics:visit` (`AnalyticsCommandConstants::TEST_VISIT`) in
`test`, `dev` and `local` through the same non-production command-channel gate.
It has no terminal CLI command, declares no command receipt address and exposes
no browser endpoint. `WorkerManager` dispatches it on `HILOS_ANALYTICS` outside
`JournalReceiptScope`, so probing writes nothing and records no change-log
receipt.

- **Request:** an exact JSON object `{ afterGeneration, actions }` hydrated into
  `AnalyticsVisitCommandData` (`AnalyticsVisitExpectedAction` items). Before
  forwarding, `CommandClient` checks raw JSON after `NonProductionGate` and
  refuses a non-array `payload.actions` with
  `Analytics visit probe actions must be a JSON array`. `afterGeneration` is an
  integer in `0..9007199254740991`. `actions` carries 1–16 distinct
  `{ entryKey, actionName, occurrence }` triples: `entryKey` is 32 lowercase
  hexadecimal characters, `actionName` is an exact stored UTF-8 name of 1–100
  characters that is not whitespace-only, and `occurrence` is a 1-based integer
  in `1..500`. Occurrences follow `(created_ts, id)` ascending on the WebSocket
  connection bound to `entryKey` and include rows whose `action_key` is null.
- **Read path:** `AbstractHilosAnalyticsAgent::handleVisitProbe()` calls
  `AnalyticsSectionReader::visitProbe()`, which delegates to
  `AnalyticsVisitPublicationReader::readVisitProbe()`. Each call opens one fresh
  PRIMARY snapshot, reads published visit tables through the mounted `Hilos::$db`
  View collections declared in `AbstractHilosAnalyticsAgent::READS_DB`
  (`analyticsVisitHeads`, `analyticsVisitSnapshots`, `analyticsVisitEvents` and
  `visitNumbers()`), resolves arrival, connection, input and action rows in that
  same snapshot and keeps no state between calls.
- **Freshness and repeats:** pass `afterGeneration: 0` for a fresh example, or
  `publishedGeneration` from a previous `ready` reply to observe a
  recalculation. Proof requires a valid publication marker, a visible version of
  the target browser session with `version.fromGeneration > afterGeneration`, no
  pending move or merge (`AnalyticsVisitInput::hasPendingTransfer()`) for that
  session and no newer `session` or `run` row in `hilos_analytics_visit_input`
  for that session above the marker's `observedInputId`. A publication triggered
  by another session that keeps the target session's earlier version stays
  `waiting`, and reusing an old version cannot satisfy a higher
  `afterGeneration`. All supplied `entryKey` values must resolve to the same
  browser session, every expectation must resolve to a distinct non-null
  `action_key` (one stored `action_key` never satisfies two expectations) and
  every resolved action must carry the same published `visitNo`. Different
  sessions, different visits or unresolved rows return `waiting`. Because a
  repeated `entryKey` on reconnect stays on the earliest server-received
  connection, actions on a later connection need their own standalone arrival
  key.
- **Replies and errors:** when every expectation is proven together in one visit,
  the reply is `{ state: 'ready', browserSessionId, visitNo, publishedGeneration,
  matchedActionCount }`, where `publishedGeneration` is the marker's generation
  (`> afterGeneration`) and `matchedActionCount` equals `count(actions)`. When
  the snapshot is healthy and the proof is incomplete, the reply is
  `{ state: 'waiting', browserSessionId: null, visitNo: null,
  publishedGeneration: null, matchedActionCount: 0 }` with no partial result,
  unless the publication head is in phase `failed`. DTO validation and missing
  parsed-payload checks reject invalid requests with
  `Invalid analytics visit probe` (wrapped in `InvalidCommandPayloadException`
  during worker hydration). A read failure, absent analytics context, storage
  inconsistency or publication phase `failed` without a proven result returns
  `Cannot read analytics visit`. None of these error messages echo probe values,
  entry keys, action names or SQL details.

Two isolated visit test helpers build on this pipeline without inserting visit
rows by hand or leaking state between examples:

- **Server-side PHP fixture** (`framework/tests/Fixtures/Analytics/`:
  `AnalyticsVisitFixture`, `AnalyticsVisitFixtureWriter`,
  `AnalyticsVisitFixturePlan`, `AnalyticsVisitFixtureResult`,
  `AnalyticsVisitFixtureExpectedVisit`, `AnalyticsVisitFixtureExpectedEvent`):
  `create()`, `createTabReconnects()`, and `createAccountTransitions()` build
  deterministic millisecond examples in memory (overlapping tabs across two
  nodes, token rotation, `+20 000` / `+59 999` / `+60 000` / `+60 001` ms gaps,
  and guest/account/takeover transitions) without touching the database, disk,
  RT or static state, and `calculate()` verifies them through
  `AnalyticsPresenceCalculator` and `AnalyticsVisitCalculator`. `load()`,
  `publish()`, and `prepareAndPublish()` create per-fixture users via the
  caller's `users`-owner runner, write and read `.jsonl` files through
  `AnalyticsJournalDirectory::readPortion()` and `AnalyticsJournalLoader`,
  publish under one database `AnalyticsVisitAuthority` via
  `AnalyticsVisitFixtureWriter` (which supplies the configured or explicit
  `coveredThroughTs` over the plan's explicit `baseTs` through an external
  coverage-provider callback such as
  `AnalyticsVisitWriterIntegrationTestCase::proveJournal()`, also configurable
  via `AnalyticsVisitFixture::withCoverageProvider()`, refuses to move
  `coveredThroughTs` backwards under a usable publication, starts
  `AnalyticsVisitPublisher::start()` without a time argument, and verifies a
  non-null `throughLossId`), and bind expected visits to published
  `browserSessionId`, `visitNo`, and `publishedGeneration` via
  `AnalyticsVisitFixtureResult::bindPublishedVisits()`.
  Repeatable idempotent `cleanup()` runs through `FixtureCleanup` (registered
  before the first side effect and invoked on `load()`/`prepareAndPublish()`
  failure and by default on `publish()` failure while keeping the original
  exception): it deletes owned visit versions via ORM
  `actions->delete()` across all six child collections (`analyticsVisitEvents`,
  `analyticsVisitAnchors`, `analyticsVisitRecords`, `analyticsVisitHolds`,
  `analyticsVisitUserTraces`, `analyticsVisitSlices`) before
  `analyticsVisitSnapshots`, deletes owned raw analytics rows and newly created
  unreferenced dictionary rows by parameterized SQL on
  `DatabaseConnectionDefaults::PRIMARY_INDEX` without touching
  `hilos_analytics_visit_head`, the `hilos_analytics_visit_input` guard row,
  `hilos_analytics_journal_progress`, `Hilos::$rt`, pre-existing shared
  dictionaries or neighboring fixtures, deletes the fixture users, and removes
  the temporary journal directory.
- **Browser visit helpers** (`framework/frontend/scripts/analyticsVisitFixtures.mjs`
  for `test:connection:drop`, `impersonate:start`, and `impersonate:stop`, plus
  `framework/frontend/e2e/analyticsVisitFixtures.ts`, re-exported from
  `framework/frontend/e2e/index.ts`, composing `test:connection:liveness` via
  `bringLivenessMomentToNow` and `waitAnalyticsVisit`): create an isolated
  `BrowserContext` with per-session accounts and `TestCleanupScope` teardown
  that registers conditional `impersonate:stop` recovery before
  `impersonate:start`, uses the live session token and verifies restored admin
  identity (failing cleanup if an uncertain start reply cannot be resolved),
  and always closes observers, tabs and context; see
  [testing-strategy.md](../frontend/testing-strategy.md) and PMD's live
  scenario in `demo/pmd/tests/e2e/tests/analytics-browser-session.spec.ts`.

`browser` is a short browser/version and operating-system label, not a raw
User-Agent excerpt of 160 characters. An unrecognized User-Agent falls back to
its first 60 characters; an absent one is null.
Keep raw source SQL in the analytics data layer, `framework/backend/Core/Analytics/`,
never in a page or table ([../orm/db-collection.md](../orm/db-collection.md)).
The master and the collector never read the analytics tables.

| Fact | Source |
|---|---|
| Action and its moment | `hilos_analytics_user_action`, with `created_ts` and its name through `hilos_analytics_action_name` |
| The action's browser session | Its connection in `hilos_analytics_ws_connection`, whose `browser_session_id` names `hilos_analytics_browser_session` |
| Page name | `hilos_analytics_page_session` leads to `hilos_analytics_page.page_name` |
| Browser | The browser session's `current_user_agent_id` leads to `hilos_analytics_user_agent` |
| Account | `user_identity_type` and `user_identity_value` on the browser session itself |

### Whose browser session the screen names

The identity is written on every sign-in and on the handshake that admits the
browser back. Signing out does not clear it. The account on a browser session
therefore means **the last person to sign in**, and the screen must say so.
If two accounts use one browser, the first person's actions appear under the
second person on this Phase-1 screen. `hilos_analytics_person_event` separately
stores events with a proven actor for the personal export; the screen does not
read them. A missing person event does not establish guest activity. See
[Browser Visits](#browser-visits) for the rules on proving who acted. A session
in which nobody signed in names nobody.

The reader checks `hilos_user` afresh and returns `Deleted user #<id>` when the
account row is gone, never a remembered name. The browser-session header renders
that current label under `Last signed in`, or says that nobody has signed in.
The person's page also reads the name afresh on every subscription: its
heading is `Deleted user #<id>` while analytics still names the gone account
as the last to sign in somewhere, and the page answers 404 for a number it
names nowhere. Account erasure leaves the numeric id, analytic events and
addresses; the project's Privacy revision states this.

### What the screen never shows

- **The action body.** Do not display it. New action records no longer store it;
  older chat rows were left in place by the owner's decision. The owner,
  01.10.2026: «Ни в коем случае» —
  "Under no circumstances".
- **Page parameters.** In Phase-1 name the page; do not show its parameters.
- **The network address or its changes.**
- **The browser-session token or its aliases.**
  `hilos_analytics_browser_session.session_token` and the `old_token` /
  `new_token` values in `hilos_analytics_browser_session_alias` are live browser
  secrets, not screen identifiers. They belong neither on screen, in a route,
  nor in an analytics frame
  ([../antipatterns/secret-in-query.md](../antipatterns/secret-in-query.md)).
  Name a session by its row number, `hilos_analytics_browser_session.id`.
- **The connection key (`accept_key`).** It is internal.

### Numbers, order, delay and volume

A session number is not permanent. A token rename that finds rows under both
tokens merges the old session into the new one and deletes the old row
([Loading](#loading)). A page addressed by that vanished number answers as for
a missing resource: a new subscription raises `PageResourceNotFoundException`
(404), without looking for a successor through tokens or aliases.

Order actions by their source moment, `created_ts`, breaking ties by row number.
Never order them by loading: files from different nodes arrive in any order
([Across Nodes](#across-nodes)).

The screen can show only what the writer has loaded. An action reaches the
tables after its node's journal file rotates — at 1 MiB or no later than ten
seconds after the file opened — and the writer loads it. If its connection's
browser-session attachment has not been loaded, the action is not visible on
any browser-session page until that attachment arrives. A file loads in one
transaction: the reader sees the whole file or none of it.

Phase-1 shows what the writer had loaded when each window was requested;
paging, sorting or reloading asks for a new snapshot. Live updates belong to
HIL-1402. Nothing is deleted by age yet — retention is also HIL-1402 — so read a
window of rows, never all the rows of a session or account at once.

### The admin view mode

The overview is the narrow Phase-1 exception: its eight scalar fields are the
reader's captured zone and calendar/as-of context plus the three aggregate
counts. Each is explicitly marked `WireField::notPersonal()` on that overview
payload, so a view-mode viewer may receive them. This does not make
`WireField::notPersonal()` a general exception for values copied from raw
columns. Detail-page fields and table values keep their existing hidden markers
and access outcomes ([admin-view-mode.md](admin-view-mode.md)).

The 04.10.2026 decision to defer general viewer access still governs those raw
details; the 19.10.2026 approval adds only the overview context and aggregates.
Broader viewer access remains Phase-2 work under HIL-1402.

## Settled — Do Not Reopen

**Frames that went into the socket of a journal process that then fell are lost.
There is no delivery with acknowledgement, and there will be none.** The
framework raises the node's replica again at once and holds the frames meant for
it while it starts (`parkUntilAgentUp`, HIL-629, HIL-1040), so the window is what
was already written into the fallen process's socket. The owner, 30.09.2026, asked
whether to accept the loss or build acknowledgement with retries: «Принять
канешна. И запиши в документации, чтобы этот вопрос больше не подымался.» — "Accept
it, of course. And write it down in the documentation, so this question is never
raised again."

The other losses the owner accepted, with the same standing:

- **A machine crash** loses up to a second of the node's events: lines reach the
  operating system at once and the disk once a second.
- **A restore** loses the journal of every node at the moment of the freeze — what
  the writer had not loaded by then, counted as `restore` in the new file.
- **A source process that crashes** loses its unsent batch, up to a second, as it
  lost its insert buffer before.
- **A master after it releases the journal agent** loses events that finish in the
  last milliseconds of node shutdown, including a parked HTTP request abandoned
  after release. A fallen master loses its own unsent batch, up to a second.

The machine, a crashed journal process and a crashed source cannot count their
own loss: their counter falls with the events. Loss records already in a journal
discarded by restore fall with the old database period and are not copied to the
new one.

Old journal records carrying row numbers are not loaded after this change; they
are counted as malformed. No compatibility is owed to them — see
[Whose Data Is Owed Compatibility](../orm/migrations.md#whose-data-is-owed-compatibility).
