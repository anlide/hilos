# Time Zones: Moments, Project Clocks And Reader Clocks

Read this before carrying, storing, interpreting or formatting a moment,
selecting a time zone, or writing cron and retention boundaries.

This holds the canonical time-zone rule of HIL-1528 and database storage norm
of HIL-1915. The database, wire and screen migrations are complete. The
[migration history](#wire-and-screen-migration) records the completed work.

## Database Moment Storage

Store an absolute DB moment as a **signed `BIGINT` containing Unix epoch
milliseconds**, without a time zone. The application value is `int`, or `?int`
for a nullable column. Preserve absence as `null`: `0` is the epoch, and a
negative value is not invalid merely because it precedes it.

Keep the field's name, including `_at`, `_ts`, `_until`, `_since`, `_from`,
`last_activity` and `timestamp`; do not bulk-rename moments with an `_ms`
suffix. Calendar dates stay `DATE`. Durations, IDs, foreign keys, counters and
sizes are outside this standard and do not change sign with a moment beside them.

The application writes the current moment with `TimeHelper::nowMs()`. Remove
moment-column `DEFAULT CURRENT_TIMESTAMP` and `ON UPDATE CURRENT_TIMESTAMP`
when migrating the source. Journal database writers and triggers are the writer
exception: they also write milliseconds, with numeric millisecond boundaries
for monthly partitions. Their exact SQL and API belong to the journal migration.

For example, the storage and application writer of a required creation moment are:

```sql
created_at BIGINT NOT NULL
```

```php
$entity->created_at = TimeHelper::nowMs();
```

A nullable moment keeps `null` when absent; do not replace it with zero. This
example declares no new ORM metadata API.

The standard is mandatory for **framework-owned fields**, including every
project's inherited Entity chain. A project cannot override their representation.
It is also mandatory by default for **project-owned moment fields**. Another
representation requires an explicit project choice; that project owns all its
writers, readers, replication, payloads, exports and checks. The framework owes
no adapter for that choice. Existing demos' old storage is migration work, not
an opt-out.

The storage and replication path is numeric throughout:

```text
DB signed BIGINT (epoch ms) -> Entity int -> DB_SYNC number -> Entity int
```

This includes both `row` and `previous` in DB_SYNC. There is no SQL-string
exception for DB_SYNC. Do not multiply an already-millisecond value by 1000 or
round-trip it through SQL text. The general [wire norm](#a-moment-on-the-wire)
still allows epoch-ms numbers or ISO UTC-Z strings; it does not relax this
numeric replication path.
This storage rule does not migrate RT rows, sidecars or snapshots, or change
UTC startup, project/reader zones, cron or retention calendars.

Every historical source has migrated (HIL-1918–1930), and HIL-1931 removed the
shared SQL-time helpers and debt registry; no transition debt remains. The
HIL-1918 bootstrap pre-change boundary is the permanent counterpart of its
immutable `DOWN`; see
[Moment Storage Transitions](../orm/migrations.md#moment-storage-transitions).
The historical census remains in [Moment Storage](moment-storage.md). Its live
sources and schemas are checked by
[Moment Storage Checks](../code-style/automated-checks.md#moment-storage-checks).

The published [moment-storage research](moment-storage.md) remains the decision
basis. Its corrected inventory, dated 2026-11-04,
contains **133 moment columns in 72 physical tables**. Those counts describe
that inventory, not a fixed number of live fields; new schemas follow the norm
immediately.

## A Moment On The Wire

A **moment** is one unambiguous point in time. In inter-process and
server-browser payloads, carry it as either a number of **milliseconds since
the Unix epoch** or an **ISO-8601 UTC string ending in `Z`**.

| Form | Example | Verdict |
|---|---|---|
| Epoch milliseconds | `1767225600000` | A moment on the wire |
| ISO-8601 UTC | `2026-01-01T00:00:00.000Z` | The same moment on the wire |
| Epoch seconds | `1767225600` | Forbidden on the wire |
| SQL or local datetime, `Y-m-d H:i:s` | `2026-01-01 00:00:00` | Forbidden on the wire: no zone |
| ISO-8601 with a nonzero offset | `2026-01-01T01:00:00+01:00` | Forbidden on the wire: use UTC with `Z` |

Do not add a zone offset to an epoch number to make a "local epoch". The number
identifies the moment; a time zone changes its presentation, not its value.
An SQL string inside storage does not become a valid payload just because its
writer runs in UTC. Interpret the storage value in its declared zone and
serialize the moment into one of the two wire forms.

### Backup, Restore And Maintenance Moments

Backup sidecars and backup/restore runtime moments are normalized to canonical
UTC-Z strings by [UtcMoment](../../../framework/backend/Utils/Helpers/UtcMoment.php)
when read and written. New stamps use six fractional digits; explicitly zoned
legacy sidecar values keep the same instant when normalized. An invalid or
zone-less sidecar moment makes the
[scanner](../../../framework/backend/Backup/BackupHistoryScanner.php) report
`BROKEN_SIDECAR` and skip the record; reading does not rewrite the file. The
maintenance page projects the runtime's epoch-millisecond `startedAt` as UTC-Z;
the runtime's `activatedAt` and `progressAt` remain epoch seconds. Durations,
progress and ETA remain separate values.

The Angular [backup page](../../../framework/frontend/angular/src/admin/backup/HilosBackupPage.ts)
and [maintenance page](../../../framework/frontend/angular/src/admin/maintenance/HilosMaintenancePage.ts)
format those absolute moments with `formatMoment()` in the current reader zone.
Each reads `hilosTimeZone` through Angular's `hilosSignal()` bridge, so an open
view redraws its labels when the reader zone changes.

The existing [TimeHelper](../../../framework/backend/Utils/Helpers/TimeHelper.php)
supplies `nowMs()` for epoch milliseconds and `getTimestampWithMs()` for UTC-Z
text with milliseconds. Their presence does not mean every payload has been
migrated or prove that all process and database defaults are explicit UTC.

### Notification And Delivery Moments

[NotificationCreatedSignalData](../../../framework/backend/Notification/DTO/NotificationCreatedSignalData.php)
carries `createdAt` and nullable `readAt` in UTC epoch milliseconds (integers),
while [ObjectNotification](../../../framework/backend/Database/Object/Item/Notification.php)
and [ViewNotification](../../../framework/backend/Database/View/Item/Notification.php)
expose `createdAt` as `int` and nullable `readAt` as `?int` to server-side
consumers, backed by signed `BIGINT` epoch-millisecond columns.

Rows of [HilosNotificationDeliveryTableRow](../../../framework/backend/Tables/Communications/HilosNotificationDeliveryTableRow.php)
carry `createdAt` (int) and nullable `deliveredAt` (?int) in UTC epoch
milliseconds.

Keyset pagination boundaries of
[HilosNotificationDeliveriesTable](../../../framework/backend/Tables/Communications/HilosNotificationDeliveriesTable.php)
(`firstAnchor` and `lastAnchor` of the `hilosNotificationDeliveries` table)
carry numeric epoch milliseconds when the corresponding columns participate in
sorting. The keyset window query compares those numeric anchors directly against
the stored integer moments, in both directions.

On the client, [HilosNotificationBell](../../../framework/frontend/vue/src/HilosNotificationBell.vue)
and the [deliveries journal](../../../framework/frontend/vue/src/admin/communications/HilosCommunicationsDeliveriesPage.vue)
use `formatMoment()` and display moments in the reader's time zone
(`hilosTimeZone`).

The Angular [notification bell](../../../framework/frontend/angular/src/HilosNotificationBell.ts)
formats its timestamp through the same core entry. The Angular [deliveries
journal](../../../framework/frontend/angular/src/admin/communications/HilosCommunicationsDeliveriesPage.ts)
draws the `createdAt` and `deliveredAt` strings already formatted by the
[core delivery reader](../../../framework/frontend/core/src/admin/communications/hilosDeliveries.ts).

## Server UTC And The Project Zone

Set the daemon, workers, CLI and database connections explicitly to UTC,
independently of the container's `TZ`. `EntrypointPrelude::run()` and
`EntrypointPrelude::initEnvironment()` both begin with
`date_default_timezone_set(TimeConstants::UTC_TIME_ZONE)`. `DaemonApplication`,
`WorkerApplication` and `DockerApplication` call `run()`; `CliApplication`
calls `initEnvironment()` only. A fresh database handle runs
`DatabaseSql::SESSION_TIME_ZONE_UTC` (`SET SESSION time_zone = '+00:00'`)
before it is published, and the same statement runs on the two direct
`mysqli_connect` paths in `DbWaitCommand` and `DbTestResetCommand`.

The project's IANA time zone is the env key `HILOS_PROJECT_TIME_ZONE`. An
absent value is the catalog default `UTC`. An explicit empty string stays
empty and does not become that default. Read the zone only through
`Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()`.
`ProjectTimeZoneStartupGuard::assertConfigured()` runs only inside
`EntrypointPrelude::run()`, after `.env` and the test override and before the
persistence callback, and refuses a value that is not an exact IANA name. The
CLI calls `initEnvironment()` and stays available when the project zone is
wrong; its PHP clock is still UTC. The welcome delivers that string as
`data.projectTimeZone`. `HandshakeWelcomeSignalData` requires the field and
has no constructor default; `WebSocketClient` passes the accessor's value.
The process reads the env value at start. A changed value applies on the next
start.

Apply the project zone explicitly to cron and backup retention buckets; do not
switch the process zone to switch the project clock. UTC process state must not
make a calendar boundary depend on which process happened to calculate it.
`CronRule` builds its own `DateTimeZone` from the env value for every
calculation, `BackupPruner` receives one from its caller, and `ProjectCalendar`
keeps the one it was constructed with; none of them calls
`date_default_timezone_set()`.

Every node of a cluster carries the `project-time-zone` marker: the exact string
read from `Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()`. The
existing marker rule refuses a different value at both ends of the peer link;
it also refuses a peer that names no such marker. Scenario 47 proves this on the
binance-btc-tracker cluster stand ([../testing/cluster-stands.md](../testing/cluster-stands.md)).

**On a cluster.** A person's time-zone choice reaches tabs connected to other
masters through the same session-restatement frame used for theme changes; the
live cluster proof is
[`theme.spec.ts`](../../../demo/roblox-game-server/tests/e2e/cluster/live/theme.spec.ts).
Cron rules read the project zone on each master from the environment, so the
leader and a leader elected later calculate schedules in the same zone. The
session library is one per cluster and writes to the shared database, so the
browser zone recorded for a session is available whichever master serves that
browser. To change the project zone on a live cluster, set the new value on
every node and restart every node, including slaves. During a rolling restart,
nodes with different values refuse one another's peer links; leadership stays
with the side whose masters have a quorum, and cron on the masters uses the new
zone once the masters with that value hold a quorum.

## The Reader's Zone In The Browser

Resolve one effective reader zone in this order: **the person's own IANA zone
→ the current browser's zone → the project zone → UTC**. Skip an absent or
invalid browser zone. A guest uses the current browser with the same fallback
to project and UTC, without a manual choice.

[`resolveTimeZone()`](../../../framework/frontend/core/src/timeZone/timeZoneRule.ts)
is that order as one function: the first usable of own, browser and project,
else `UTC`. A name is usable when it is a non-empty string without outer
whitespace, is not a numeric offset (`+02:00`, `-0500`, `−05:00`), and
`Intl.DateTimeFormat` accepts it as `timeZone`; an alias the engine knows passes
under the name it came with, an unusable step is skipped without a word, and an
engine with no `Intl` answers `UTC`.
[`readBrowserTimeZone()`](../../../framework/frontend/core/src/timeZone/timeZoneBrowser.ts)
asks the engine for its resolved zone on every call, remembers nothing, and
returns `null` when the browser cannot say.

Each tab keeps the three inputs as one snapshot in
[timeZoneState.ts](../../../framework/frontend/core/src/timeZone/timeZoneState.ts)
and projects it into three read-only signals, exported from
`@hilos/core/base`: `hilosTimeZone`, the effective zone, always a usable name;
`hilosOwnTimeZone`, the person's own usable choice, where `null` is Automatic, a
guest, or a name this engine cannot use; and `hilosBrowserTimeZone`, what the
browser said at its latest read, or `null`. One input event publishes one new
snapshot, so a reader never sees a zone between two steps of it. The snapshot is
the tab's own memory and not `Hilos::$rt`: the browser's zone belongs to that
browser alone, and the person's choice is already stored on the server.

`bootHilos` binds it with `bindTimeZoneState()` right after the session scope
and before the socket opens, for every SDK. It reads the browser at once and
takes the project zone from the connection, then follows three sources:

- **Every welcome.** The project zone is `data.projectTimeZone`; a welcome
  without the field clears it.
- **Every `handshake_response`.** The person's own zone is
  `entities.currentUser.timeZone` of that frame (the configured current-user
  slot, never `impersonatedBy`). The frame is the source, not the merged session
  entity: a page or a group may overlay the same person, and a merge keeps a
  field the newer response omits. A user without the field, a `null`, an unusable
  name and a guest all read as Automatic; a payload whose container does not
  validate is no sign-out and keeps the last answer.
- **The browser itself.** Its zone is read again on bind, on every welcome and
  session response, on window `focus` and when the document becomes visible. There
  is no polling, so a hidden tab learns a new system zone when it returns.

A disconnect alone keeps the person's own zone: it changes with the next
response. A second bind releases the first; the release returned is idempotent
and leaves the last values readable. A change of the person's own zone reaches
every open tab through the session restate below, each tab applies the response
it receives, and a reset to Automatic returns each tab to its own browser.

The effective reader zone is the one value every SDK and demo uses. Each call
to the core formatter reads `hilosTimeZone`, so it uses the current reader zone.
The profile's Time zone row reads `hilosOwnTimeZone` and `hilosBrowserTimeZone`:
it shows the account's choice when set, or the browser's zone marked as
automatic (`<zone> · automatic`), falling back to the project zone and
ultimately UTC when the browser supplies none. The selection window reads them
as well.

**Automatic** means the person has no choice of their own, so the current
browser supplies the zone; it is not a zone name. The nullable account column
`hilos_user.time_zone` stores an explicit IANA choice; `NULL` means Automatic.
[UserActions::setTimeZone()](../../../framework/backend/Database/Actions/Item/UserActions.php)
accepts `null` or an exact identifier returned by
`DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)`; it does not trim or
normalize names, accept offsets, update `last_activity`, or sync an unchanged
value. The person's own write is handled by
[AbstractUserAgent](../../../framework/backend/Users/Agent/AbstractUserAgent.php),
which receives `hilos_user_time_zone_write`
([UserTimeZoneWriteSignalData](../../../framework/backend/Users/DTO/UserTimeZoneWriteSignalData.php)),
writes its own row, and answers `hilos_user_time_zone_write_done`
([UserTimeZoneWriteDoneSignalData](../../../framework/backend/Users/DTO/UserTimeZoneWriteDoneSignalData.php))
with the same ask; the
[users library](../../../framework/backend/Auth/Library/AbstractUsersLibraryAgent.php)
resumes the original action from that done frame. After any successful write,
including a repeat, it requests the existing `hilos_user_sessions_restate` for
that person's sessions.
[AbstractAgent::handshakeIdentity()](../../../framework/backend/Core/Agent/AbstractAgent.php)
carries the stored value as
`handshake_response.entities.currentUser.timeZone` through
[HandshakeResponseSignalData](../../../framework/backend/Socket/WebSocket/DTO/HandshakeResponseSignalData.php);
a guest has `currentUser: null`, and an older payload without `timeZone` reads
as null. This value is on `currentUser`, not `impersonatedBy` or `data`. The
core applies it as the person's own zone, as described above. The profile's
choice window is described in
[Profile Time Zone Choice And Preview](#profile-time-zone-choice-and-preview).

### Backup History Period

The [backup table](../../../framework/backend/Tables/Backup/HilosBackupHistoryTable.php)
accepts an optional `timeZone` filter-map key for the reader zone of its
`Period` bounds. Without the key, older and cold clients keep UTC calendar days.
`from` and `to` are inclusive, real `YYYY-MM-DD` dates in that exact IANA zone;
an invalid zone or date is refused. The table converts each UTC `createdAt`
before comparing its local day, while row payloads and sort order remain UTC.
The shared browser table handle keeps this filter aligned with
`hilosTimeZone` as the reader zone changes.

The [User Entity](../../../framework/backend/Database/Entity/Item/User.php)
classifies `time_zone` as personal and assigns `NULLIFY` for restore
anonymization ([backup-anonymization.md](backup-anonymization.md)); the journal
records that the column changed without its value
([change-log.md](change-log.md)). Admin-view mode reads the same personal-field
verdict ([admin-view-mode.md](admin-view-mode.md)) on `timeZone` in the
`userDetail` browser-source row. A viewer receives the hidden mark even when the
stored value is null. The Vue Profile card's read-only row is described in
[People: Activity And Account-Zone Reads](#people-activity-and-account-zone-reads).

## What The Browser Reports And The Person Keeps

The browser reports its IANA zone on **every connection and reconnection**,
including a guest's, as the query parameter `browserTimeZone` of the socket
address. [HilosConnection](../../../framework/frontend/core/src/connection/HilosConnection.ts)
builds the address in `socketUrl()` and reads `readBrowserTimeZone()` again
before every new socket, because the system zone may change while the page
lives. The address carries exactly one `browserTimeZone`: a copy in the
configured query is dropped, and a browser that cannot say leaves the parameter
out. It is the browser's own zone, never the person's choice or the project's.
The master adds no work for it; the parameter rides the handshake DTO's
`queryParams` to the sessions library in a worker.

The [sessions library](../../../framework/backend/Auth/Library/AbstractSessionsLibraryAgent.php)
writes it on every handshake, a guest's included, onto the session row
`hilos_session.browser_time_zone` through
[SessionActions::setBrowserTimeZone()](../../../framework/backend/Database/Actions/Item/SessionActions.php).
[BrowserTimeZone](../../../framework/backend/Auth/Session/BrowserTimeZone.php)
decides what is kept: a name is usable only as an exact member of
`DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)`, so `UTC` and
backward aliases are kept as the browser named them and never rewritten to a
canonical name, while an empty or padded string, an unknown name, a numeric
offset and an abbreviation are kept as none. An absent or unusable name never
refuses the connection and does not supply a usable zone to the fallback chain;
it clears only the session's column, and a repeat of the stored value writes
nothing. A guest therefore writes the session and nothing else.

For a signed-in person, also persist the **last usable time zone reported by
that person's browser** on the person, in `hilos_user.last_browser_time_zone`.
This is separate from the session's zone and from the person's own
`time_zone`. The sessions library does not write the row: it sends the usable
zone of the session to the agent of the person at the keyboard as
`hilos_user_last_browser_time_zone_write`
([UserLastBrowserTimeZoneWriteSignalData](../../../framework/backend/Users/DTO/UserLastBrowserTimeZoneWriteSignalData.php),
`userId` and `lastBrowserTimeZone`), from one seam used at two moments: a
signed-in browser connecting, and a browser that signs in or registers without
reconnecting, whose session already holds the zone it named on its handshake. A
guest and a browser that named no usable zone send nothing. The frame is sent
every time, a repeat included, because an earlier one may not have arrived; one
that cannot be queued goes to the library's log, without the zone, and the
connection or the sign-in stands.

[AbstractUserAgent](../../../framework/backend/Users/Agent/AbstractUserAgent.php)
receives it on its indexed route and writes its own row through
[UserActions::setLastBrowserTimeZone()](../../../framework/backend/Database/Actions/Item/UserActions.php).
It is a background write that nobody waits on, so no answer frame comes back,
and a refusal goes to the agent's log, without the zone. A zone equal to the
stored one writes nothing and opens no receipt: the agent compares its own row
before the change-log receipt, so the repeat of every reconnect leaves no
journal row either. A change rides the receipt of the frame it came under, a
sign-in's, and otherwise the agent's own receipt with the action
`browser_time_zone_report`. The write does not touch `last_activity` and does
not restate the person's sessions.

The person's memory keeps the **last usable** zone. A report with no usable
zone writes nothing there, and no action clears the column: only restore
anonymization does. Offline text must not search surviving sessions for it, and
none needs to: the person's row is the one place to read. Session cleanup or
expiry must not lose the person's last browser zone (owner's decision,
2026-10-17, HIL-1582:26745). Deleting or purging sessions touches no person's
row, and a token rotation at sign-in moves the token and the person on the same
session row and leaves `browser_time_zone` as it was.

The zone describes the physical browser, so the person who gets it is the one
at its keyboard. Under an administrator's impersonation that is the
administrator
([Session::userAtKeyboard()](../../../framework/backend/Database/Object/Item/Session.php)
answers the impersonator, otherwise the signed-in person): the administrator's
agent receives the report, and the impersonated account never does and does not
change. Which zone a screen reads while an administrator acts as someone else
is a separate decision that this mechanism does not make.

Neither value reaches a browser. `Session::toArray()` and `User::toArray()` omit
them, the handshake response does not carry them, and the readers of the zone
on the screen use the browser's own `readBrowserTimeZone()`, not a server echo.

Both the session's browser zone and the person's last browser zone are personal
data. The [User Entity](../../../framework/backend/Database/Entity/Item/User.php)
classifies `last_browser_time_zone` as personal with `NULLIFY`, and the
[Session Entity](../../../framework/backend/Database/Entity/Item/Session.php)
is `PURGE` as a whole, so restore anonymization erases both
([backup-anonymization.md](backup-anonymization.md)). The journal of the person
records that `last_browser_time_zone` changed without its value
([change-log.md](change-log.md)). No admin table row shows either value and no
browser payload carries it, so admin view mode has nothing of them to hide
([admin-view-mode.md](admin-view-mode.md)); a visible row would be a separate
later change that reads the same personal-field verdict.

## Server Text And Human-Readable Exports

Configure the server's choice for human-readable text with the exact environment
value `HILOS_SERVER_TEXT_TIME_ZONE_MODE`: **`recipient` (default), `project`, or
`utc`**. `EntrypointPrelude::run()` validates it after loading the environment
and test override, before persistence starts. An absent value uses the default;
an explicitly empty value, different casing, surrounding whitespace, or any
other value is invalid and raises `EnvInvalidValueException`. The environment
accessor can also raise `EnvException`. The CLI's `initEnvironment()` path does
not perform this validation, so it remains available to repair the environment.

Select a zone with
`TimeHelper::serverTextTimeZone(?int $recipientUserId = null, ?string
$browserTimeZone = null): DateTimeZone`. In `recipient` mode, an account
recipient requires its row in `Hilos::$db->users[$recipientUserId]`. The order
is the person's `timeZone`, `lastBrowserTimeZone` on that same person row, the
project zone, then UTC. These fields are read directly from the person, without
searching sessions; session expiry or cleanup does not affect the last browser
zone. This uses the person's last saved browser report, not the current
browser-zone resolver used by a live page. A missing recipient row raises
`ItemNotFoundException` instead of silently falling back, and database or
collection access failures propagate. A supplied `$browserTimeZone` is ignored
when a recipient ID is present. With no account, recipient mode checks the
supplied saved browser zone, then the project zone, then UTC. For example,
`TimeHelper::serverTextTimeZone(browserTimeZone: $savedBrowserTimeZone)`.

`project` mode uses the project zone, then UTC; `utc` returns UTC without
reading the project zone. Both modes ignore personal arguments. The no-account,
`project`, and `utc` paths do not read DB or RT. The helper reads the policy on
each call, does not change the process clock, and does not cache a zone.

Candidates must exactly match
`DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)`. Unusable candidates
are skipped, and accepted IANA aliases keep their original name. The helper
selects and returns a `DateTimeZone`; callers preserve the original moment by
applying it with `DateTimeImmutable::setTimezone()`. Include both the numeric
offset and zone name in human-readable text such as notification bodies: use
`format('Y-m-d H:i P (e)')`, or use `$timeZone->getName()` when naming the zone
separately. The exports below keep their stated format.
Leave the standard SMTP `Date` header unchanged.

The `second-factor:unlock` reply carries `lockedUntil` as a nullable UTC epoch-
millisecond integer. [SecondFactorPersonEdits::unlock()](../../../framework/backend/Auth/SecondFactor/SecondFactorPersonEdits.php)
converts the stored SQL moment once before creating
[UserSecondFactorUnlockDoneSignalData](../../../framework/backend/Users/DTO/UserSecondFactorUnlockDoneSignalData.php);
the users library relays that value and sets `wasLocked` from whether
`lockedUntil` is non-null. [SecondFactorUnlockCommand](../../../framework/backend/Core/CLI/Commands/SecondFactorUnlockCommand.php)
formats the moment as `Y-m-d H:i:s P (e)` with
[`TimeHelper::serverTextTimeZone()`](../../../framework/backend/Utils/Helpers/TimeHelper.php)
and no account recipient, so the server-text policy supplies the display zone.

Use that same mode for the personal data archive, a person's analytics export
and the acceptances CSV. The recipient of the archive is the person it describes
(`TimeHelper::serverTextTimeZone($export->userId)`); the recipient of the CSV is
the administrator who requested it, not the people on its rows. Date the
filename in the same zone as its contents. These are outputs for a person, a
separate boundary from a moment in a protocol payload; an offset in an export
does not permit an offset string on the wire.

One file is written in one zone. The build selects it once when an attempt
starts and passes it to everything that writes a moment: the archive writer
(`DataExportWriter::timeZone()`), the analytics rows and the CSV lines. A change
of the person's zone or of the mode while the file is being built does not
reach it, and a restarted `PREPARING` build starts over and selects again. The
zone's IANA name is stored in `time_zone` of `hilos_data_export` and
`hilos_legal_acceptance_export` by the same conditional update that marks the
file ready, and it stays null while the file is preparing or failed.

[DataExportTime](../../../framework/backend/DataExport/DataExportTime.php)
writes every stored moment as ISO 8601 to the millisecond with its numeric
offset (`Y-m-d\TH:i:s.vP`), `+00:00` in `utc` mode. The absolute moment never
changes, only its notation. The archive's README names the zone. A revision's
calendar dates (`publishedOn`, `effectiveOn`) are not moments and are not
converted. `finishedAt` and `expiresAt` are stored as epoch milliseconds, UTC by
the definition of the epoch; the file's date in its name comes from `dateMs`.

The download names the file by `finishedAt` in the stored zone, not in the
zone the settings or the person have now. A ready file with a null
`time_zone` was written before the zone was stored; its bytes are UTC, and it is
read, and named, as UTC.

## Cron, Retention And Logs

Interpret **every cron expression** in the project zone, including next-run
calculation and daylight saving time (DST). Calculate backup day, week, month
and year retention buckets in the project zone too.

One class carries the cron half for every rule, whoever registered it: the
daemon's own, an agent's, a backup schedule entry, the log rotation schedule.
`CronRule::shouldRun()` and `CronRule::nextRunAfter()` read
`HILOS_PROJECT_TIME_ZONE` once per calculation, build an explicit
`DateTimeZone` from it and read the five fields from the instant placed on that
calendar. The process zone is not switched and nothing keeps the project zone
between calculations. The once-per-minute guard counts absolute minutes, so a
local minute that does not exist is skipped in spring, and in autumn both
absolute occurrences of a repeated local minute fire. `nextRunAfter()` returns
the start of the matching minute as an absolute moment.

`BackupPruner::selectForDeletion()` takes the zone and `now` as parameters and
reads no clock. It first moves `now` into that zone, and only then subtracts the
retention ages (`-N days`, `weeks`, `months`, `years`) of the bands, so an age
is a calendar step in the project zone, DST included, and a `now` that arrives
in UTC gives the same bands. The day, ISO-week, month and year buckets of every
row are formatted in the same zone. `BackupAgent::pruneHistory()` passes the
zone it builds from `HILOS_PROJECT_TIME_ZONE` and the current instant. The
byte-ceiling pass keeps ordering rows in UTC: it asks which row is older, which
no zone answers differently.

The resulting next run is still an absolute moment: on the wire it follows
[A Moment On The Wire](#a-moment-on-the-wire). A calendar used to calculate a
moment does not become a different wire format.

### Project Hours And Days

[`ProjectCalendar`](../../../framework/backend/Core/Calendar/ProjectCalendar.php)
answers which real hour and which day of the project a moment belongs to. Take it
from `ProjectCalendar::fromEnv()` and ask `hourAt($momentMs)` or
`dayAt($momentMs)`. Both return a `CalendarPeriod`: `startMs` and `endMs` in UTC
epoch milliseconds, the end belonging to the next period, and `offsetSeconds`,
the zone's offset at the start.

An **hour** is the longest stretch around the moment in which neither the local
hour nor the offset changes. A **day** runs from the first moment its local date
is reached to the first moment a later date is; an offset change does not split it.

Identify a period by its start, not by its local label, which can repeat:

- a skipped hour (gap) is no period, and its day is shorter;
- a repeated hour is two periods with different offsets, and the day is longer;
- a half-hour change, as on Lord Howe Island, leaves a 30-minute hour;
- a skipped date is no day: the next day starts at the transition;
- a date the clocks went back from stays the current day until a later date.

The calculation reads neither the clock nor the process zone.

### Daemon Cron And Node Heading Moments

The [agent](../../../framework/backend/Core/Agent/AbstractAgent.php) and
[daemon](../../../framework/backend/Core/Daemon/DaemonManager.php) report
producers convert nullable `CronRule.lastFiredAt` seconds to milliseconds once
when they build a
[report row](../../../framework/backend/DaemonSection/DaemonCronRuleReport.php).
[`DaemonNodeAgent`](../../../framework/backend/Core/Agent/Hilos/DaemonNodeAgent.php)
keeps [`CronRule::nextRunAfter()`](../../../framework/backend/Core/Daemon/Cron/CronRule.php)
in seconds and converts each non-null result once when it builds a
[picture row](../../../framework/backend/DaemonSection/DaemonCronRulePicture.php).
Its stale-next check compares the picture's millisecond `nextRunAt` with
`now * MS_PER_SECOND`. The [master](../../../framework/backend/DaemonSection/DTO/DaemonMasterCronSignalData.php)
and [agent](../../../framework/backend/DaemonSection/DTO/DaemonAgentCronSignalData.php)
report DTOs and the [node](../../../framework/backend/DaemonSection/DTO/DaemonNodePictureSignalData.php)
and [cluster](../../../framework/backend/DaemonSection/DTO/DaemonClusterPicturePortionSignalData.php)
picture DTOs serialize and hydrate those values unchanged. The
[Cron table](../../../framework/backend/Tables/Daemon/HilosDaemonCronTable.php)
carries the same milliseconds into initial and live rows without formatting or
conversion. The [browser row](../../../framework/frontend/core/src/admin/daemon/hilosDaemonCron.ts)
passes the nullable millisecond fields to the formatter as-is.

[`DaemonNodeHeading::of()`](../../../framework/backend/DaemonSection/DaemonNodeHeading.php)
projects nullable `slot.receivedAt` seconds to millisecond `silentSince`; a
missing arrival stays `null`. The
[Daemon overview](../../../framework/backend/Pages/Daemon/DTO/HilosDaemonOverviewData.php)
forwards that heading value without another conversion. This projection leaves
other Daemon moments, including `receivedAt`, `sampledAt` and
`measurements.startedAt`, untouched, and preserves the declared `role` in the
shared node heading introduced by HIL-1705.

[`formatDaemonCronMoment()`](../../../framework/frontend/core/src/admin/daemon/hilosDaemonCron.ts)
accepts epoch milliseconds and calls the shared
[`formatMoment()`](../../../framework/frontend/core/src/format/moment.ts)
separately for a calendar label and a time.
[`offsetMs()`](../../../framework/frontend/core/src/session/serverClock.ts)
adjusts only the calendar reference (`nowMs + offsetMs()`); both calls format
the same absolute `atMs`, so the displayed clock time is not shifted: the run
reads `today, 14:03`, and a far date uses the region's date template,
`28.11.2026, 09:00`. If either call returns `null` for an invalid
moment or unavailable `Intl`, the helper returns `—`. It does not guess seconds,
call [`serverClock.toLocal()`](../../../framework/frontend/core/src/session/serverClock.ts),
or format with its own `Intl` code. Row state is resolved first: an idle last
run says `Not on this node`, an idle next run is `—`, and otherwise a null last
or next value says `Not yet` or `Never`.

In Vue, the Cron page reads its project-zone line from the
[connection's `projectTimeZone` getter](../../../framework/frontend/core/src/connection/HilosConnection.ts)
and refreshes it on every welcome; a welcome without a zone clears the line to
`—`. Its `useSignal(hilosReaderDisplay)` bridge reformats open Last/Next cells
and the silent notices and shared node head when the reader zone or the
region's formats change. The same signal is used by the seven current Vue
silent-time readers, including the
[overview root](../../../framework/frontend/vue/src/admin/daemon/HilosDaemonPage.vue)
and [shared node head](../../../framework/frontend/vue/src/admin/daemon/HilosDaemonNodeShell.vue).
The existing table, controller, rows, viewport windows and subscriptions stay
in place; the update adds no timer, request or action. See the
[Cron page](../../../framework/frontend/vue/src/admin/daemon/HilosDaemonCronPage.vue).

Angular's [Cron page](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonCronPage.ts)
reads the project zone from `connection.projectTimeZone` and refreshes it on
each handshake. It shows that zone beside run times from the shared
[cron browser formatter](../../../framework/frontend/core/src/admin/daemon/hilosDaemonCron.ts);
those times use the current reader zone. The page tracks `hilosReaderDisplay`
through `hilosSignal()`, so its open cells and silent label redraw without
replacing the report rows. The same reader signal feeds all seven Angular Daemon silent-time
readers: [overview](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonPage.ts),
[node shell](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonNodeShell.ts),
[agents](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonAgentsPage.ts),
[workers](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonWorkersPage.ts),
[Cron](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonCronPage.ts),
[HTTP server](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonHttpServerPage.ts)
and [node detail](../../../framework/frontend/angular/src/admin/daemon/HilosDaemonNodePage.ts).

On disk, a log line's timestamp is `[YYYY-MM-DDTHH:mm:ss.SSSZ]`.
`TimeHelper::getTimestampWithMs()` writes it in explicit UTC, and
`LogLineReader` parses it in UTC without dropping its milliseconds. A rotation
batch directory is named `YYYY-MM-DD-HH-mm-ssZ`; `LogRotator` writes that name
and `LogStoreReader` parses it in UTC. Neither form nor the physical path is
localized. The Vue log screen renders line timestamps, batch labels and undo
deadlines with `formatMoment` in the reader's zone. Rotation batches do not use
the project zone (owner's decision, 2026-10-17, HIL-1589:26749); the rotation
schedule remains in the project zone.

The Angular [logs overview](../../../framework/frontend/angular/src/admin/logs/HilosLogsPage.ts),
[log view](../../../framework/frontend/angular/src/admin/logs/HilosLogsViewPage.ts)
and [rotation page](../../../framework/frontend/angular/src/admin/logs/HilosLogsRotationsPage.ts)
use the same reader-zone formatting for line moments, batch labels and undo
deadlines. Their `hilosSignal(hilosReaderDisplay)` dependencies redraw the
labels when the reader zone or the region's formats change.

## One Core Formatter

`formatMoment(moment, options?)` is the core formatter for moment display in
every SDK and demo. The same function and `MomentFormatOptions` type are
exported from `@hilos/core/base`. The input is a finite epoch
millisecond value in the `Date` range or a complete ISO UTC timestamp with `T`
and `Z`. It does not accept a `Date`, a calendar date, a local or offset
timestamp, or a numeric string, and it never guesses that a number is in
seconds. The caller declares the unit; even a small number is epoch milliseconds.

Two things decide the text, and the caller passes neither. The reader's zone
decides which hour it is: the formatter reads `hilosTimeZone.get()` on every
call. The formats of the tab's region decide how it is written: the formatter
reads them on every call from `hilosReaderFormats()`, an internal entry outside
the package barrel, which gives the region's formats or, while the tab knows no
region, the built-in ones. Neither is cached, and there is no `locale` and no
`format` option: the client never formats by the browser's locale — the formats
come from the server, which reads the browser's languages, `Accept-Language`,
only on the two ladders. Which region a tab has, the built-in formats, the
words inside a date and how an open screen redraws when either half changes are
in [The Formats A Reader Sees](language-and-region.md#the-formats-a-reader-sees).

`MomentFormatOptions.kind` selects what is written:

- `date` — the region's date template, its `DD`, `MM` and `YYYY` replaced and
  its separators kept as written: `26.11.2026`;
- `time` — the region's time template, `HH:mm:ss` or `hh:mm:ss a`: `14:03:05`;
- `dateTime`, the default — the date, a space and the time:
  `26.11.2026 14:03:05`;
- `calendar` — `today`, `yesterday` or `tomorrow`, otherwise the date;
- `monthYear` — the month's name and the year: `November 2026`;
- `weekday` — the weekday's name: `Monday`.

Three flags shape the time. `seconds` (true by default) drops `:ss` when false;
`milliseconds` (false by default) writes `.SSS` after the seconds and is read
only while the seconds are written; `zoneName` (false by default) follows the
text with the zone's short English name at that moment, as `en-US` names it —
`UTC`, `EDT`, or `GMT+3` for a zone without a name of its own there. The year
is astronomical, so 1 BC is year 0: it is written with four digits at least,
and with a minus before the years before 1 BC. `Intl` supplies only the numeric
local parts of the moment in the zone — Gregorian, Latin digits, a 24-hour
clock, a fixed metadata locale — and the text is assembled from the template by
hand. In a project without the I18N feature a screen that showed
«Nov 26, 2026, 2:03:05 PM» now shows «26.11.2026 14:03:05».

Preserve the absolute server moment when formatting it. Do not pass it through
the device clock correction in
[`serverClock.toLocal()`](../../../framework/frontend/core/src/session/serverClock.ts):
that would change the point in time before giving it a calendar representation.
The server's time is authoritative (owner's decision, 2026-10-17,
HIL-1584:26746).

For `calendar`, `now` is an optional server epoch-millisecond reference. If it
is omitted, the formatter uses `Date.now() + offsetMs()` to align the reference
with server time. It compares the moment and reference by their local Gregorian
year, month, and day in the effective zone, not by elapsed milliseconds. This
keeps the labels correct at local day boundaries and across daylight-saving
changes without treating a day as a fixed 24-hour duration. A difference of
zero or one day in either direction writes the word for it; other dates use the
region's date template. No timer updates a `calendar` result after formatting.

An invalid moment, impossible calendar date, or invalid `now` for `calendar`
returns `null`, and so does an unavailable `Intl.DateTimeFormat`. Callers keep
their own fallback text when the formatter returns `null`.

### Profile Time Zone Choice And Preview

The signed-in profile's ordinary `page_response` carries a cleared
`data.payload.lists.profileTimeZones` snapshot.
[`AbstractHilosProfilePage`](../../../framework/backend/Pages/AbstractHilosProfilePage.php)
adds [`HilosProfileTimeZones`](../../../framework/backend/Pages/Profile/HilosProfileTimeZones.php),
which sorts and deduplicates `DateTimeZone::ALL` plus UTC on demand — with no
static cache on the class — into scalar `itemKey` rows carrying `slots.timeZone`
and `slots.countryCode` (`string | null`). Each row's `countryCode` comes from
`DateTimeZone::getLocation()['country_code']` when
[`IpCountryFile::isCountryCode()`](../../../framework/backend/I18n/Country/IpCountryFile.php)
accepts it as an uppercase ISO 3166-1 alpha-2 code; `UTC` and any zone without a
two-letter ISO code carry `null`. Core reads the normalized list through
`context.scopes.pageListSignal('profileTimeZones')`; it adds no catalog request,
companion signal, separate subscription or DB/RT object. For the full list, it
unions in the confirmed account zone so an alias already saved but absent from
an older catalog remains selectable, without guessing a country for it. The
catalog does not fall back to a generated `Intl` list. The writer continues to
validate exact `ALL_WITH_BC` identifiers as described above.

The profile action [`hilos_time_zone_pick`](../../../framework/backend/Constants/HilosSignalConstants.php)
carries only the required `timeZone` string or `null` in
[`TimeZonePickActionDTO`](../../../framework/backend/Auth/Library/DTO/TimeZonePickActionDTO.php);
`null` means Automatic. The [users library](../../../framework/backend/Auth/Library/AbstractUsersLibraryAgent.php)
admits a live ordinary session only when its user matches the connection and it
is not impersonated, then hands the choice to the existing person-owned writer
and completes it only from the correlated done response. It reports no early
success or new fan-out; the existing session echo supplies the selected mark
across tabs.

Core's [`createHilosTimeZonePicker()`](../../../framework/frontend/core/src/timeZone/timeZonePicker.ts)
and its types, including `HilosTimeZonePickerRegion`, are exported from
[`@hilos/core/base`](../../../framework/frontend/core/src/base/index.ts). Search
normalizes a copy, ignoring case and treating underscores as spaces; saved names
remain exact. Selection follows the confirmed account value. Automatic is a separate
`null` choice, labeled from the browser zone, then the project zone, then UTC;
it remains available when the browser cannot preview a clock. A named zone that
`Intl` cannot format stays listed, displays `—` and `Unavailable in this
browser`, and is disabled. A missing or old catalog does not produce a
substitute list.

The picker's reactive `region` signal
(`ReadonlySignal<HilosTimeZonePickerRegion | null>`) follows
[`resolveProfileLanguage()`](../../../framework/frontend/core/src/profile/profileRoot.ts):
it reads `hilosLanguageChoice`, `hilosTabLanguage` and
`hilosAvailableLanguages.languages`, and resolves the choice in force on this
tab through
[`languageChoiceInForce()`](../../../framework/frontend/core/src/language/languageChoiceState.ts).
It returns `{ countryName, rows }` only while the normalized search is empty,
the person explicitly chose a regional variant (`localeId !== null`) that is in
force on this tab, that locale carries a nonempty `countryCode` and
`countryName`, and at least one server catalog row matches after uppercasing the
lowercase `locale.countryCode` from `hilos_languages_state` to compare against
`slots.countryCode`. It never takes an automatic tab language or region from the
ladders (`Accept-Language` or connection IP), a language-only choice without a
variant, or a stored choice not in force on this tab (such as on another
language's address or while switched off). Only server catalog rows are matched,
so `UTC` (`countryCode: null`) and a saved backward alias outside the server
catalog never enter `region`; catalog zones of that country that `Intl` cannot
format stay in `region.rows` disabled (`Unavailable in this browser` and `—`).

The [Vue profile](../../../framework/frontend/vue/src/profile/HilosProfilePage.vue)
and [search modal](../../../framework/frontend/vue/src/profile/HilosProfileTimeZone.vue),
the [React profile](../../../framework/frontend/react/src/profile/HilosProfilePage.tsx)
and [time-zone modal](../../../framework/frontend/react/src/profile/HilosProfileTimeZone.tsx),
and the Angular [profile page](../../../framework/frontend/angular/src/profile/HilosProfilePage.ts)
and internal [time-zone window](../../../framework/frontend/angular/src/profile/HilosProfileTimeZone.ts)
put Change before Theme, read `picker.region` behind the same open-window gate
as `picker.rows` and `picker.automatic` so a mounted, closed window wakes no
preview work, and render `Your region · <country>` between `Automatic` and
`All time zones` whenever `region` is non-null. The group renders in full inside
the modal body's single scroll container, with no row truncation and no nested
`max-height`. `All time zones` retains the full sorted list, and a confirmed
account zone belonging to that country carries `aria-current="true"` in both
groups. A nonempty normalized search hides `Automatic` and
`Your region · <country>`, leaving `Found` or the empty state; clearing the
search restores the grouped view. Picking from `Your region · <country>`
dispatches the same `hilos_time_zone_pick` `{ timeZone }` action immediately,
and pending `aria-busy` plus the deferred `profile-time-zone-loading` spinner
bind to the pressed button's `data-id` (`profile-time-zone-region-option-<zone>`
versus `profile-time-zone-option-<zone>` and `profile-time-zone-automatic`) so
the spinner never duplicates onto the matching row in `All time zones`. Changing
the language or variant choice — including switching to a language without a
region, from this tab or another device — or switching off the chosen language,
locale or country updates or hides the group reactively without a reload. The
modal locks its search, choices and every close path while an action is pending.
A session echo moves the selected mark without closing the modal or clearing the
query; a successful reply closes only the opening that sent it.

The Angular [profile page](../../../framework/frontend/angular/src/profile/HilosProfilePage.ts)
mounts its internal [time-zone window](../../../framework/frontend/angular/src/profile/HilosProfileTimeZone.ts)
against the same profile context. The window starts and stops the core preview
with its open lifecycle, and the profile disposes the picker when its context
ends. Angular [session](../../../framework/frontend/angular/src/profile/HilosProfileSessions.ts)
and [device](../../../framework/frontend/angular/src/profile/HilosProfileDevices.ts)
moments follow reader-zone changes through `hilosSignal(hilosReaderDisplay)`; the
session row shows its stored `browserTimeZone` beside the device name.

The picker previews every row from one shared `Date.now() + offsetMs()` sample,
refreshed on minute boundaries, focus and when the document becomes visible
while its window is open. Its internal
[`formatTimeZoneChoiceMoment()`](../../../framework/frontend/core/src/format/moment.ts)
uses the same strict parser and engine as the live formatter and writes the
hour and minute in the region's time template without its seconds — `14:03`,
or `02:03 PM` under `hh:mm:ss a` — and returns `null`
for an unusable zone, moment or `Intl` formatter. It is not exported from
`@hilos/core/base`: [`formatMoment()`](../../../framework/frontend/core/src/format/moment.ts)
remains the live reader entry, while `formatSnapshotMoment()` keeps an accepted
snapshot's captured zone. The preview does not add a public time-zone override
or shift the moment with `toLocal()`.

### Analytics Calendar Period Starts

`calendarPeriodStarts(nowMs, timeZone)` returns UTC epoch-millisecond starts for
the Gregorian week, day and hour containing `nowMs`, in the captured reader
zone. Week and day starts use calendar fields, not fixed 168-hour or 24-hour
durations. The week currently starts on Monday; using the reader's locale to
choose the first weekday is a TODO. The helper computes these bounds in the
browser today; moving their authority to a future owner is also a TODO. These
reader-zone bounds do not change the project zone used for cron or retention.
They serve the Overview; the server resolves the
[project's hours and days](#project-hours-and-days).

The helper accounts for real IANA offset intervals. An offset change takes
effect at the transition boundary. If a local hour repeats, the hour start is
the occurrence containing `nowMs`; for a repeated day or week start, it uses
the earliest existing occurrence in that period. If a boundary falls in a local
time gap, it uses the first existing instant after the gap, such as 02:30 on
Lord Howe Island. The explicit UTC path also works when `Intl` is unavailable.

### Formatting A Captured Analytics Snapshot

`formatMoment()` remains the live reader formatter: it has no time-zone override
and reads the current `hilosTimeZone` on every call. Analytics uses the narrow
internal `formatSnapshotMoment(moment, timeZone, options)` entry for labels that
belong to an accepted snapshot. It shares the same strict parser and engine, but
its explicit zone does not extend the public `MomentFormatOptions` contract. The
zone is the snapshot's own, captured with it; the formats are the current ones
of the tab's region, because they say how this tab reads, not what was
captured — the entry never reads the live reader zone. The named entry is not
re-exported from any public core entry. For a
`calendar` label, pass the snapshot's `asOfTs` as `options.now`;
without that reference the helper returns `null` instead of reading the live
clock. Invalid moments or zones return `null`.

The Analytics overview subscription captures its time context through
`prepareHilosPageSubscribeParams()`, bound by `bindPageScope` to the existing
`PageSubscription`. After the session answer, it reads the current
`hilosTimeZone` and calculates starts from `Date.now() + offsetMs()`. Only the
`hilos_analytics` subscription receives `timeZone`, `weekStartTs`, `dayStartTs`
and `hourStartTs`; the starts use the existing decimal-integer string form.
They are subscription params, not URL query or path values, and page routing
does not calculate them again.

`PageSubscription` keeps the prepared context only after `send()` succeeds. A
refused send, including one held by protected mode, can prepare it again on the
next attempt. An opening that was sent successfully reuses its captured params
on reconnect and `pageResubscribe`; a new opening prepares a fresh context. No
zone-change observer refreshes the current snapshot. Today it remains until a
new opening or reload, and leaving the page releases it.

The approved research design for future project-zone calculations, reset and
rebuilding is [calculated-results.md](calculated-results.md). It does not retain
an invalidated result as a served fallback and does not change today's snapshot
behavior. The full consequences of changing the project env value and the
planned warning at its configuration source are in
[Warning At The Configuration Source](calculated-results.md#warning-at-the-configuration-source).

### A Calendar Date Or Duration Is Not A Moment

A calendar date names a day, not a point in time. A legal document revision's
`YYYY-MM-DD` date is written by the internal
[`formatCalendarDay()`](../../../framework/frontend/core/src/format/moment.ts)
in the region's date template, on that very day: no zone is applied, so the day
stays the day that was recorded, and a text that is not a real `YYYY-MM-DD`
gives `null`. The entry is not exported from `@hilos/core/base`. A recorded
acceptance timestamp is an absolute moment and uses the core formatter in the
reader's zone.

In Angular's [legal acceptances table](../../../framework/frontend/angular/src/admin/legal/HilosLegalAcceptancesPage.ts),
the core [legal row resolver](../../../framework/frontend/core/src/admin/legal/hilosLegal.ts)
prepares `acceptedAt` as a `formatMoment()` string or `—`. The page renders that
value directly, without formatting the accepted moment a second time.

A duration, a countdown and an ordinary number are not moments either. Do not
feed them to a moment formatter merely because their representation is numeric.
The existing account-deletion countdown keeps its clock correction inside
`accountDeletionDaysLeft()`; this formatter does not change that behavior.

### Guard The Display Boundary

A moment reaches a reader through `formatMoment()` and never through a printer
of the engine's own: not `toLocale*String`, not `Intl.DateTimeFormat`, not text
assembled from `Date.get*`, in TS/TSX and in Vue and Angular templates. The
frontend guard enforces this over the SDK packages and every demo's frontend.
Checked automatically: `MOMENT-FORMAT`, see
[automated-checks.md](../code-style/automated-checks.md#moment-format-what-it-reads-and-what-it-leaves-to-review)
for the forms it reads, the roots it walks and what stays with review. Every
report line names the file and line, says why, and sends back to this section.

Numeric `toLocaleString` prints a number, not a date: this rule lets it pass
when the receiver is proven a `number` or a `bigint`, and the number rule
`NUMBER-FORMAT` reports it there — a number reaches a reader through
`formatNumber()`
([The Formats A Reader Sees](language-and-region.md#the-formats-a-reader-sees)).
Reading `Intl.DateTimeFormat().resolvedOptions().timeZone` discovers browser
metadata and prints no moment; the chain is allowed wherever it is written.

The guard reads types, not names. A receiver typed `any` or `unknown`, or a type
that did not resolve, proves nothing, and the guard does not guess in the code's
favor: `toLocaleString()` on such a receiver is reported, and so is any method
the standard library gives to `Date` alone. A Vue or Angular template has no
type-checker here, so every name a template reads is unknown. In a template
`toLocaleString()` passes this rule only on a literal, `Number(…)` or
`BigInt(…)`; print a count with `formatNumber()` instead.

Four exceptions are made by address. The engine file is left out whole. Each of
the others names a file, the function in it and the one form allowed there, and
lets exactly one site through, so a second formatter beside it is reported:

- the engine, [`format/moment.ts`](../../../framework/frontend/core/src/format/moment.ts),
  whole: its `Intl` and `getUTC*` calls are `formatMoment()` itself;
- `usableTimeZone()` in
  [`timeZoneRule.ts`](../../../framework/frontend/core/src/timeZone/timeZoneRule.ts),
  which constructs a formatter with a `timeZone` option only to validate the name
  and prints nothing;
- `calendarFormatter()` and `localCoordinate()` in
  [`calendarPeriods.ts`](../../../framework/frontend/core/src/timeZone/calendarPeriods.ts):
  the first constructs a numeric Gregorian formatter without printing with it,
  the second reads its parts as a numeric coordinate (see
  [Analytics Calendar Period Starts](#analytics-calendar-period-starts)).

Text assembled from `Date` getters has no exception of its own, and a
revision's calendar date needs none: `formatHilosLegalDate()` in
[`legalAgreements.ts`](../../../framework/frontend/core/src/legal/legalAgreements.ts)
writes it through the core's `formatCalendarDay()` (see
[A Calendar Date Or Duration Is Not A Moment](#a-calendar-date-or-duration-is-not-a-moment)). A green run does
not prove that no way around the rule is left: a detached method, a moment
carried through helpers, and the template forms the guard does not read are
review work, and the lists are in the document linked above.

## People: Activity And Account-Zone Reads

The SQL `last_activity` column stores signed `BIGINT` Unix epoch milliseconds,
and its Entity/Object value is nullable `?int`. The read-facing
[User View](../../../framework/backend/Database/View/Item/User.php) passes the
value through directly as `lastActivity`. [HilosUserTableRow](../../../framework/backend/Tables/Users/HilosUserTableRow.php)
keeps the same `?int` wire value. The Hilos users list sorts and pages by the
numeric moment, with the user id as the tie-breaker for equal timestamps; detail
and merge-candidate rows carry the same moment, and missing activity remains
null. The migration is complete under
[Database Moment Storage](#database-moment-storage).

Core's typed [User](../../../framework/frontend/core/src/state/entity.ts) has
`lastActivity: number | null` and `timeZone: string | null`. The list, detail
and merge-candidate models in the [people module](../../../framework/frontend/core/src/admin/users/hilosUsers.ts)
call `formatMoment()` in the current `hilosTimeZone`; formatting follows
reader-zone changes while table ordering stays on the numeric moment. The
[public chat user page](../../../demo/chat/frontend/src/views/User/User.vue)
keeps the raw activity number and formats it in a Vue computed value that tracks
`hilosTimeZone`. Epoch zero is a valid moment; absent or invalid values produce
no activity label.

[HilosUserDetailBrowserTable](../../../framework/backend/Tables/Users/HilosUserDetailBrowserTable.php)
projects the existing `time_zone` column through the ordinary `userDetail`
browser-source snapshot and fan-out. Core represents the detail value as
`Hideable<string | null>`: an administrator sees the exact IANA name or null,
and a viewer receives the hidden mark even when the stored value is null. The
Vue [user Profile card](../../../framework/frontend/vue/src/admin/users/HilosUserPage.vue)
places its read-only **Time zone** row after **Display name** and shows the exact
name, **Automatic — follows the browser**, or **Hidden**. The target person's
zone is descriptive; dates on the card still use the reader's `hilosTimeZone`.

The Angular [user page](../../../framework/frontend/angular/src/admin/users/HilosUserPage.ts)
also shows the target's zone in a read-only hideable row: the exact saved name,
`Automatic — follows the browser`, or `Hidden`. Dates on that page continue to
follow the administrator's reader zone.

The optional `--time-zone` on the test-only
[UserTestSeedCommand](../../../framework/backend/Core/CLI/Commands/UserTestSeedCommand.php)
accepts only an exact IANA identifier, validates it before fixture writes, and
stores it through
[`UserActions::setTimeZone()`](../../../framework/backend/Database/Actions/Item/UserActions.php).

## Wire And Screen Migration

The wire norm applies to every payload. The rows below record which leaf
completed each payload or screen migration.

| Surface | Migration owner and status |
|---|---|
| Sessions and devices | `HIL-1586` done: Chat/Polls session lists carry the stored `browserTimeZone` and UTC epoch-ms `createdAt`, `lastSeenAt` and nullable `expiresAt`; Chat device lists carry epoch-ms `createdAt` and nullable `goneAt`; framework passkey credentials carry epoch-ms `createdAt`. RT `connectedAt`, live tabs and self-connection payloads retain milliseconds. Profile dates and passkey subtitles delegate to `formatMoment()`; Vue and React mirror the reader-zone signal to refresh session dates while keeping open controls and show the stored browser zone beside the device. |
| Notifications and deliveries | `HIL-1587` done: numeric wire moments in UTC epoch ms for notification created/snapshot signals and delivery table rows/anchors; Vue uses the reader zone. |
| Logs | `HIL-1589` done: disk UTC `Z`; ISO UTC line strings; numeric wire moments in epoch ms; Vue uses the reader zone. |
| Acceptances | `HIL-1591` done: numeric wire moments in UTC epoch ms for legal acceptances table browser rows; Vue uses the reader zone. The internal stored row is UTC epoch ms as well, migrated under [Database Moment Storage](#database-moment-storage). |
| React | `HIL-1594` done: the Profile Time zone row opens the picker immediately; previews load only while it is open, and the selection indicator follows the authoritative session echo. Session dates follow the reader zone while the stored browser zone remains descriptive and expanded tabs and confirmation dialogs stay open. The user detail shows the read-only account zone (exact, Automatic, or Hidden); activity moments in user detail, lists and merge candidates follow the reader zone. Reader-zone changes refresh notification-bell and Legal Accepted dates, delivery moments, Logs batch labels, undo deadlines and overview moments, Backup and Maintenance moments, and Cron run times. Cron expressions still use the project zone; the shared Daemon node head's Silent since follows its own reader subscription. Device dates in the profile list follow the reader zone (`HIL-1932`). Core-formatted strings are not reparsed, and durations and ETA are unchanged. Component tests and focused profile/Cron/accessibility e2e cover these paths. |
| Angular | `HIL-1595` done: profile, session/device, notification, acceptance, Logs, Backup, Maintenance and Cron readers use shared presentation paths in the reader zone; Cron also shows the project zone and all seven Daemon silent-time readers follow the reader zone. The Logs By node table prints the last rotation in the overview tile's format (`HIL-1932`). No direct date-format bypass was found in the Angular SDK or the Polls and Online-testing Angular apps. |

The leaf that lands a mechanism or migration removes its markers in the same
commit, following [A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).

## Outside This Rule

- Relative time such as "5 minutes ago" or "in N minutes" belongs to a separate
  global component that the owner will implement; it is not a formatter mode
  decided here (owner's decision, HIL-1584:26746).
- The first day of the week comes from the reader's locale; names
  of months and weekdays on a screen are English words of the core until the
  interface is translated (HIL-2280); see
  [The Formats A Reader Sees](language-and-region.md#the-formats-a-reader-sees).
- A locale does not store a time zone; see
  [languages and countries](languages-and-countries.md), and see
  [Profile Time Zone Choice And Preview](#profile-time-zone-choice-and-preview)
  for how the profile picker groups a chosen variant's country time zones from
  the server catalog.
- Exact storage schemas, env keys and APIs belong to their implementation
  leaves. This rule declares no new DB/RT fields, signals, DTOs or routes; those
  changes still pass the contract gate.
