# Calculated Results: Basis, Invalidation And Rebuilding

Read this before designing a calculated result whose meaning depends on
configuration, declaring its calculation basis, or changing how that result is
invalidated, rebuilt and presented to an open reader.

## Scope And Status

The **HIL-1793 research of 2026-11-03** records the approved
[decisions and cost](#owner-decisions-and-cost), including the rejection of
serving two versions. Its general design and
[inputs to the future cut](#inputs-to-the-future-cut) preserve that history.
The current plan is in [Rebuilding Visit Totals](#rebuilding-visit-totals).
Each
[implementation marker](../rule-authoring.md#a-rule-written-ahead-of-its-code)
there names the leaf responsible for the behavior.

As in [Account Operations](account-operations.md#scope-and-status), the design
distinguishes planned behavior from running code. Results, attempts and states
here describe outcomes only. This page defines no DB or RT schema, lock,
API, permission, signal, DTO or route. The existing contract approval gate
applies to implementation changes.

Today's [Overview](analytics.md#the-section-and-its-phase-1-screens)
(HIL-1734) counts browser sessions in one query using week, day and hour
starts in the reader's zone and a common `asOfTs`. It keeps the first
complete valid snapshot for the page scope, even across reconnects.
The rules for [time zones](time-zones.md) and
[work in portions](../signals/work-in-portions.md) still apply. Physical
storage of moments, wire moment formats, the shared formatter and
human-readable exports are outside this design.

## Owner Decisions And Cost

The HIL-1793 interview on 2026-11-03 settled these choices. The italic words
below render the owner's Russian answers in English; they are not quotations
originally given in English. The concurrency requirements later in this page
are conditions for making the chosen reset correct, not further owner quotes.

- **Calculation uses the project zone.** Changing the environment value and
  restarting resets all current project OLAP cubes and the validity of their
  dependent current results. Rendered: *Changing the time zone simply deletes
  something.* The cause invalidates; the ordinary pipeline builds again.
- **A personal zone does not reset shared cubes.** It may change how an
  absolute moment is displayed, not which project day, week or hour a result
  belongs to. The owner confirmed that distinction.
- **Visitors and MCP thresholds are independent.** Visitors concerns visitor
  events; MCP concerns calls. Each threshold resets its affected cube and
  dependent results, not all analytics. A changed definition likewise
  invalidates what depends on that definition. The feature owner determines
  that scope; an arbitrary setting change does not reset arbitrary cubes.
- **Only one version is served.** Rendered: *There is no need to serve two
  versions.* After an accepted reset, the affected result is unavailable until
  the ordinary pipeline has built it. A failed build has its ordinary failure
  state, without an old served fallback. The same choice applies to both
  thresholds, not only to the project zone.
- **An answer names its actual basis.** Rendered: *The answers must explicitly
  say which time zone and which details they use.* Numbers and their labels
  remain explainable together; current settings cannot relabel old numbers.
  This does not authorize serving a result after it has been invalidated.
- **Loss without source data is accepted, with a warning.** Rendered: *We
  accept it — write above about the warning that will have to be made.* The
  owner accepted the configuration-source warning and its visibility limits.

Selective reset has a cost too: its affected result is absent until rebuilt,
and available raw data and the archive model determine how much history can be
rebuilt. History whose source data has been deleted cannot be recovered by
recalculation. Archived raw data is not automatically available again. Do not
promise recovery, require that all history be recoverable before allowing a
change, or add a confirmation gate to undo this accepted cost.

## Current Implementation

These are code facts checked against the working tree, with research base
`2cf51c642` as the reference. They are the starting points for implementation,
not evidence that the target lifecycle exists.

| Source | What exists today |
|---|---|
| [EnvCatalogStub](../../../framework/backend/Environment/EnvCatalogStub.php), `HILOS_PROJECT_TIME_ZONE`; [EnvAccessor](../../../framework/backend/Environment/EnvAccessor.php), `resolve()` | The project zone is an environment value with default `UTC`; explicit empty does not become that default. Resolution checks process env, the project's env file and its example before the catalog fallback. It is not a live settings key. |
| [PeerModule](../../../framework/backend/Core/Daemon/Module/PeerModule.php), `PROJECT_TIME_ZONE`; [Server UTC And The Project Zone](time-zones.md#server-utc-and-the-project-zone) | HIL-1597 carries the exact project-zone string as a peer marker. Missing or different markers refuse the peer link. Changing a cluster's zone requires configuring and restarting every node; the side with a quorum holds leadership. |
| [AnalyticsOverviewSnapshot](../../../framework/backend/Core/Analytics/AnalyticsOverviewSnapshot.php); [hilosAnalyticsOverview.ts](../../../framework/frontend/core/src/admin/analytics/hilosAnalyticsOverview.ts), `createHilosAnalyticsOverview()` | One answer contains the captured reader zone, UTC-ms week/day/hour bounds, a common `asOfTs` and exact counts. The core holds the first complete valid snapshot for the current page scope; later answers and reconnect do not replace it. The browser currently calculates calendar starts, with Monday as the first weekday. |
| [SourceChangeBus](../../../framework/backend/Core/Source/SourceChangeBus.php); [SettingPresetChangeSubscriber](../../../framework/backend/Database/Settings/Preset/SettingPresetChangeSubscriber.php) | Collection changes are announced locally and on applied sync; reactions wait for commit. The settings subscriber marks preset pages stale. These are change facts and an existing reaction, not an OLAP invalidation or rebuild system. |
| [Page subscriptions](../frontend/wire-protocol.md#page-subscriptions-01); [PageSignalRouter](../../../framework/backend/Core/Page/PageSignalRouter.php), `dispatchPageUpdateSubscription()` | `page_update_subscription` already changes params on the current page, with guards and accepted params mirrored. This is an existing transport path, not the calculated-result client lifecycle described below. |

OLAP cubes and a calculated-result reset API are not built. Nothing here
changes Phase-1 collection, node journals, the single analytics writer, or the
HIL-1734 snapshot. Their existing descriptions stay factual.

## Calculation Basis Travels With The Result

Treat numbers and the basis actually used to calculate them as one coherent
answer. Its logical contents are:

- the calculation's time zone;
- the applied threshold or definition, when it affects this result;
- the period and step, its calendar boundaries as UTC epoch milliseconds, and
  the data cutoff;
- other grounds that actually affect this particular result, as they appear.

The answer is not a snapshot of every project setting. The displayed zone and
relevant details come from the answer itself, not a separate read of today's
configuration. Absolute moments may be formatted in the reader's zone under
[time-zones.md](time-zones.md); that presentation does not change the calendar
meaning of a project bucket. A project day cannot become a reader day by
changing its label. This list chooses no future DTO shape or public field name.

The list grows through the declaration of the result's definition or its basis
provider. Capture actual values together with the decision to calculate. A new
consumer's owner declares which grounds affect it and which result they
invalidate. Do not grow a central switch over every setting, or introduce a
global reverse-dependency registry merely to reset all cubes.

HIL-1402 owns the cube schemas and aggregation boundaries, including which MCP
metrics are affected and which could remain intact. A locale has its first
weekday, see
[languages and countries](languages-and-countries.md#the-five-tables);
the analytics week start stays HIL-1402's. Neither a new setting nor an
existing first-weekday API is implied here; Monday in today's Overview remains
a code fact.

## Invalidate, Build, Publish

Keep one current requested basis and attempt for a result. The logical path is
from that request to **not built / building**, then **ready**, or to the ordinary
**failure / unavailable** state. These words are not enum values or wire keys.
The cause only invalidates. The normal pipeline agents calculate and publish
availability, without a separate time-zone lifecycle or a second served copy.

A project-zone change invalidates all current OLAP cubes. A Visitors or MCP
threshold change invalidates its corresponding area; a definition change
invalidates its dependents. The feature owner decides the exact useful metrics
and rebuildable history within that area. This page does not infer them from a
placeholder view.

The reset also invalidates dependent current summaries, answers, readiness and
progress. Otherwise an adjacent layer can bring old numbers back after the
cube was reset. Available raw data and independent export files are not
automatically deleted. There is no global deletion of archives. Returning an
old derived archive, or receiving a late answer, cannot make an old basis
current again.

**Not built or unavailable is not zero.** Before the first whole result, show
no purported complete answer. For ordinary rebuilding under still-valid
grounds, [Part Or Whole](../signals/work-in-portions.md#part-or-whole) keeps
the last whole until replacement. The accepted reset here makes those grounds
invalid and therefore does not keep the old version serving while it builds.

After failure, use the ordinary pipeline failure state. A new attempt follows
[After A Failure](../signals/work-in-portions.md#after-a-failure): select from
facts of completed work, not an opaque saved cursor. A whole result is rebuilt
from the start; an unfinished one is discarded unseen. Do not promise
exactly-once execution, retry an ambiguous after-commit effect automatically,
or invent a universal retry timer or CLI command for this research.

## Superseded Work And Cluster

These are correctness conditions of the chosen reset:

- There is one current attempt identity. After reset, superseded work cannot
  write current result rows, progress or readiness, even if an old worker is
  still finishing a portion.
- Once a reader has received the new current attempt, it cannot accept an old
  page answer. The reader drops the invalid result and follows the ordinary
  unavailable/building/ready outcome. Use the surface's declared source and
  normal answer path under [screen-invalidation.md](../signals/screen-invalidation.md);
  a notification that leaves the screen waiting without an answer is not enough.
- A→B→C and A→B→A both distinguish attempts. Comparing basis values alone would
  let the first A masquerade as the later A. Attempt or generation identity
  prevents that; it does not imply storing two versions of the content.
- A restart or owner change preserves the recorded basis and current attempt.
  Starting again with the same basis does not reset the result on every start.

One lawful cluster owner of the affected set records one invalidation boundary.
A node merely seeing a new env value has no right to reset the shared database.
Under HIL-1597, nodes with old and new project zones refuse peer links and
leadership stays with the quorum side. A new isolated node without ownership
does not reset anything shared. When the lawful owner works with the new basis,
it establishes the boundary once.

**Peer refusal alone does not fence an old database write.** Publication must
exclude the superseded owner or attempt after that boundary, including during
rolling restart or owner handover. The precise atomic operations, schemas and
builder placement are inputs to HIL-1402 and the implementation cut of
HIL-1792. This research specifies the guarantee without declaring new ownership
claims or a database protocol.

Apply [framework-first.md](../framework-first.md) by lifetime and owner. The
recorded basis and current attempt must survive restart, so they belong to the
durable layer. `Hilos::$rt` may carry a shared live projection or progress,
written by its declared [truth source](truth-source.md); it is not the durable
authority. A tab's captured snapshot stays local to that tab. A static value
on one node cannot be the cluster's truth. The existing
[monopolistic-agent rules](../agent-system/monopolistic-agent.md) govern blocking
work; this page does not choose a new process shape for builders.

Research `Hilos::$db` before adding queries. HIL-1402 already allows raw SQL for
raw data and building, with ORM for the final readable tables. This document
does not enlarge that exception or authorize arbitrary SQL from readers.

## Rebuilding Visit Totals

[Browser Visits](analytics.md#browser-visits) defines the published input and
visit numbers. Its [interval reader](analytics.md#visit-storage) selects
states by source time. Page readiness alone proves no continuous coverage.
[Visit Cube](analytics.md#visit-cube) describes the calculations, built
and planned.
[What a reader can use](analytics.md#what-a-reader-can-use) covers the ORM
read path and availability during ordinary replacement. The reset rules
below belong to HIL-2337.

### Which changes require a reset

When deciding to calculate, capture only the conditions that affect this
result, including the effective project zone, applied definition and relevant
parameters (not in the code yet — HIL-2867).
Bind those conditions to the publication along with its period, step, actual
boundaries in UTC epoch milliseconds, coverage and confirmed data cutoff
(not in the code yet — HIL-2867).
Track the input publication and its advancing cutoff separately from the
calculation conditions, distinguishing publications even at the same cutoff
(not in the code yet — HIL-2867).
Start a weekly period on Monday in the project zone regardless of locale,
and keep hours and days independent of the week start (not in the code yet — HIL-2867).
This plan adds no weekly summary.

The [research decision](#owner-decisions-and-cost) treated the Visitors
event threshold and the MCP call threshold independently.
Declare dependencies in each calculation without a central
registry of settings (not in the code yet — HIL-2868).

| Cause | What loses validity | What remains valid |
|---|---|---|
| Project zone changes on restart | All current project cubes and their dependent results | The published visits themselves (not in the code yet — HIL-2868) |
| Visit cube definition changes | That cube and its hourly and daily summaries | Published visits and independent cubes and results (not in the code yet — HIL-2868) |
| Only the daily summary rule changes | Daily summaries and their dependents | The cube and hourly summaries (not in the code yet — HIL-2868) |
| Only the hourly summary rule changes | Hourly summaries and their dependents | The cube and independent daily summaries (not in the code yet — HIL-2868) |
| Restart or handover with unchanged conditions | Nothing | The recorded basis and current attempt (not in the code yet — HIL-2868) |
| Personal zone, locale or journal byte limit changes | Nothing | The project calendar and shared results (not in the code yet — HIL-2868) |
| New facts for an open period or an advancing cutoff | No basis reset | The recorded basis and closed periods (not in the code yet — HIL-2868) |
| New input publication at the same cutoff | No basis reset | The recorded basis and closed periods (not in the code yet — HIL-2868) |

Which visits belong to a day is part of the visit cube definition, because
the cube stores each hour's change of the day count
([Counting a visit once per period](analytics.md#counting-a-visit-once-per-period)).
Raise `AnalyticsVisitCube::RULE_VERSION` when the same states would fill
a cell differently. Such a change invalidates the hours together with
the days (not in the code yet — HIL-2868) in one reset
(not in the code yet — HIL-2869).
The daily summary rule is only how the summary adds and publishes those
stored changes. Changing it leaves `RULE_VERSION` alone. Its own version
comes with the daily summaries (not in the code yet — HIL-2850).

For [ordinary processing](analytics.md#advancing-the-open-period), use
the new publication's identity to find pending work even when its date
matches the previous one (not in the code yet — HIL-2848).
A change limited to the set of people can wake the cube agent for this
check (not in the code yet — HIL-2853). If the visit slices, confirmed
coverage and accepted input are unchanged, that publication triggers
neither cube recalculation (not in the code yet — HIL-2848) nor daily
recalculation (not in the code yet — HIL-2850).
Advance only open hours and close each once at its own right edge
(not in the code yet — HIL-2848).
Apply the same rule to days, keeping the whole summary tied to one ready
cube publication (not in the code yet — HIL-2850).

### When a reset takes effect

- For a project-zone or visit cube definition change, the current visit
  cube owner commits one reset covering that cube and its dependent summaries
  (not in the code yet — HIL-2869).
- If only a summary rule changes, the current summary owner commits the
  reset for just the affected results (not in the code yet — HIL-2869).
- **At that commit**, invalidate all affected cells, summaries, answers,
  readiness and progress together, even if the summary agent is stopped
  (not in the code yet — HIL-2869).
- Leave availability unchanged when a node merely observes a new value,
  an isolated node lacks authority, the reset rolls back or the same reset
  request arrives again (not in the code yet — HIL-2869).
- Each agent writes only its own data, with no transaction spanning
  [owners](../signals/work-in-portions.md#related-records)
  (not in the code yet — HIL-2869).

Keep the basis and current attempt in the database across ordinary restarts
and handovers, using runtime state only as a projection
(not in the code yet — HIL-2869).
Identify each attempt independently of its conditions in both A→B→C and A→B→A
(not in the code yet — HIL-2869).
After a handover, change of majority or reset, reject writes to the shared
database from a former owner or superseded attempt, whether for a portion,
progress or readiness, even when the nodes have lost their peer link
(not in the code yet — HIL-2869).
Neither late confirmation nor restoring an old derived result can revive
superseded work (not in the code yet — HIL-2869).

### From reset to a whole summary

1. At startup and on taking responsibility for work, compare the recorded
   basis with the effective conditions (not in the code yet — HIL-2872).
   After commit, find pending work from durable state and automatically
   carry it through summary publication even without another visit
   (not in the code yet — HIL-2872).
   Use post-commit notices only to wake the agents sooner, so loss,
   duplication or reordering makes no difference to the result
   (not in the code yet — HIL-2872).
   Recover without a manual start, separate cron job, polling on every
   tick or repeating an external effect whose outcome is unknown
   (not in the code yet — HIL-2872).
2. Reuse the cube if still valid (not in the code yet — HIL-2870).
   Otherwise the cube agent rebuilds it in bounded portions from eligible
   [published states](analytics.md#visit-storage) at each period's right
   edge on the requested basis, without reconstructing visits from raw
   events or changing their numbers (not in the code yet — HIL-2870).
   Limit the rebuild to available [confirmed input](analytics.md#coverage-and-lag)
   and preserve any gaps due to loss (not in the code yet — HIL-2870).
   The summary agent rebuilds affected totals in portions from one ready
   cube publication (not in the code yet — HIL-2870).
   Keep collection, backfill and ordinary publication running throughout
   (not in the code yet — HIL-2870).
3. On another reset, discard superseded work (not in the code yet — HIL-2870).
   [After failure](../signals/work-in-portions.md#after-a-failure), use
   committed records of completed work to find what remains, discard any
   unfinished whole unseen and rebuild it from the start without a saved
   cursor (not in the code yet — HIL-2870).
   Match a clean calculation on the same basis with equivalent source
   evidence through each period's own edge, regardless of the rebuild
   time (not in the code yet — HIL-2870).

Leave raw data, published visits, archives and independent exports intact
on reset (not in the code yet — HIL-2870).
Archives do not return automatically, and history without accessible
sources may be lost (not in the code yet — HIL-2870).

### Reading the result

See [What a reader can use](analytics.md#what-a-reader-can-use) for the first
publication, reading data and its date from one publication, comparison with
the visit list, and ordinary whole replacement including failure.

- After an accepted reset, withhold both count and data date for the affected
  result until the whole summary for the current attempt is ready, even if
  the rebuild fails or the cube alone is ready (not in the code yet — HIL-2871).
- Include the basis actually applied by that summary in the new whole answer
  (not in the code yet — HIL-2871). Keep the count labeled with its published
  basis even when current settings differ (not in the code yet — HIL-2871).
- Use the Visit Cube availability table for shared states after a reset,
  keeping waiting distinct from work in progress and a ready zero distinct
  from a positive total (not in the code yet — HIL-2871).
- Report the current attempt and its progress separately from the answer,
  excluding superseded attempts from lag and keeping unknown lag distinct
  from zero (not in the code yet — HIL-2871).

### Examples

**One visit, two calendars.** Assume one published visit on 18 January 2026
from 23:30 to 23:35Z and full coverage of both days.

| Project zone | Local visit | Full project day in UTC | Ready count |
|---|---|---|---|
| UTC | Sunday 18 January, 23:30–23:35 | `[18 Jan 00:00Z, 19 Jan 00:00Z)` | 1 (not in the code yet — HIL-2867) |
| Europe/Warsaw | Monday 19 January, 00:30–00:35 (+01:00) | `[18 Jan 23:00Z, 19 Jan 23:00Z)` | 1 (not in the code yet — HIL-2867) |

Changing the reader's zone changes how the instants appear, leaving the
visit in the same project day (not in the code yet — HIL-2868).
Changing the project zone regroups that same visit without altering it
(not in the code yet — HIL-2868).
Between reset and publication of the rebuilt daily summary there is no
daily count or data date (not in the code yet — HIL-2871).

**Ordinary progress across midnight.** Compare the two independent
[visit histories](analytics.md#late-proof-and-new-activity) in UTC.
Yesterday ends at `R = 23:59:59.999Z`.

- **23:59 attempt, 00:05 proof.** Matching the proof dates the guest
  evidence to the accepted attempt at 23:59. Wait for every required
  node, the match and its incorporation in published visits before
  confirming input through `R` (not in the code yet — HIL-2847).
  Close the last hour with one guest (not in the code yet — HIL-2848).
  Count that visit once as a guest yesterday (not in the code yet — HIL-2850).
- **23:59 opening, 00:01 first action.** The new action establishes a
  guest only from 00:01. With proven presence and no outstanding input,
  keep the closed hour at one `unknown` visit (not in the code yet — HIL-2848).
  Keep yesterday's group unchanged and count one guest carried into
  today through 00:01 (not in the code yet — HIL-2850).

A late first build selects each period's own states through `R`, so it
must give the same answer on equivalent confirmed input and the same
basis (not in the code yet — HIL-2847).
An explicit rebuild under those conditions must agree even if the
ordinary list now shows a guest for the entire visit
(not in the code yet — HIL-2870).

**Same cutoff, new publication.** Until ordinary replacement commits,
even if it fails, keep the last valid answer with its own date and show
the new work's state separately (not in the code yet — HIL-2851).
On success read the count, breakdown and date together from the new
publication (not in the code yet — HIL-2851).

**Selective reset.** Assume two separate guest visits on 15 January 2026
UTC, 10:02–10:04 and 10:08–10:10, with full coverage from midnight and
whole hourly and daily summaries through 10:15Z. Changing only the daily
summary rule leaves the cube and the 10:00 hour valid at **2 as of 10:15Z**
(not in the code yet — HIL-2868).
A change in which visits belong to the day is a cube definition change
and invalidates the 10:00 hour too (not in the code yet — HIL-2868).
After the reset commits, withhold the daily count and date until the new
whole daily summary is ready (not in the code yet — HIL-2871).

**Return to UTC.** In UTC₁ → Europe/Warsaw₂ → UTC₃, a late completion
from attempt 1 can neither write a portion nor declare readiness for
attempt 3 (not in the code yet — HIL-2869).
Even if the rebuild fails or only the cube is ready, return no count
or data date (not in the code yet — HIL-2871).

**Missing history.** If the source for part of a day is unavailable,
rebuild the fully covered intervals without claiming a complete day
(not in the code yet — HIL-2870).

**Empty hour.** If the rebuilt summary confirms full coverage of the
09:00 hour with no visits and a cutoff of 09:59:59.999Z, return
**0 as of 09:59:59.999Z** (not in the code yet — HIL-2871).

## Warning At The Configuration Source

The accepted warning belongs in each project's `.env.example`, immediately
before the **commented** `HILOS_PROJECT_TIME_ZONE` assignment. Loss of history
comes first, and plain env text uses CAPS, `!!!` and separation for visibility.
This is ready wording for a future implementation leaf, not a change to env
files in this research:

```dotenv
# !!! WARNING: CHANGING THE PROJECT TIME ZONE CAN LOSE ANALYTICS HISTORY !!!
# PLANNED OLAP RESET: rebuilding history requires evidence for the new periods.
# All current OLAP cubes and dependent results will be unavailable until rebuilt.
# Visit totals require published visit states and confirmed input coverage at the new edges.
# Results that require raw data can rebuild only where that data is available.
# Calendar boundaries, cron, backup retention selection and server text can change.
# Set the same zone on EVERY cluster node and RESTART ALL nodes.
# Full consequences: docs/agents/architecture/time-zones.md
# HILOS_PROJECT_TIME_ZONE=UTC
```

The OLAP behavior stays explicitly **PLANNED** while its code is absent. The
implementation leaf changes that status together with the behavior, not before.
[time-zones.md](time-zones.md#formatting-a-captured-analytics-snapshot) points
directly to this section for the full consequences:

1. All current OLAP cubes and dependent current results are reset and unavailable
   until rebuilt. Readiness and progress from the previous attempt do not count.
2. After an accepted reset under HIL-2337, visit totals follow
   [Rebuilding Visit Totals](#rebuilding-visit-totals). Rebuild only where
   published visit evidence and confirmed input coverage support the required
   new period edges. This can include history with no retained raw archive.
   Preserve gaps due to loss (not in the code yet — HIL-2870).
   Other results that require raw input can rebuild only where that input is
   available through the normal archive model. Reset leaves archives and
   independent export files intact (not in the code yet — HIL-2870).
3. Project calendar boundaries change, so a day, week or hour can group the same
   absolute moments differently.
4. Cron uses the new project zone after restart, with its existing DST rules.
5. Backup retention's calendar buckets can change the normal selection of which
   backups to keep or delete. Changing the zone does not itself delete all
   backups; the normal retention policy still governs selection.
6. Server text using project mode, or reaching the project-zone fallback, uses
   the new zone. Existing exports keep their captured zone and bytes under
   [Server Text And Human-Readable Exports](time-zones.md#server-text-and-human-readable-exports).
7. Every node of the cluster must use the same zone and be restarted, including
   slaves; rolling restart has the peer/quorum boundary described above.

The root example is not inherited by projects. New-project instructions must
carry this block into the project's own example. Existing separate declarations,
such as [the cluster common env](../../../demo/binance-btc-tracker/docker/cluster/common.env),
need a short pointer in the future implementation too. No actual example,
common env, Compose file or project README is changed by this research.

The accepted visibility limit is explicit: `cp -n` does not replace an existing
`.env`, and process env or Compose may bypass the example. The warning is not
guaranteed to be seen on every change. No new UI, confirmation or startup stop
is introduced to compensate for that limit.

## Inputs To The Future Cut

This table preserves the original HIL-1793 research inputs to HIL-1792.
For visit totals follow [Rebuilding Visit Totals](#rebuilding-visit-totals).
The table records which behavioral checks belong with each implementation
and makes no API commitments.

| Subject | Accepted behavior, dependency and boundary | Coverage that belongs with the implementation |
|---|---|---|
| A real consumer's current attempt, reset and building | Use the actual cube and aggregation boundaries of HIL-1402. Put threshold and definition invalidation with their feature owner. Preserve one current attempt durably and fence superseded work; do not build an abstract kernel or global registry without a consumer. | Late work cannot publish rows/progress/readiness; A→B→C and A→B→A; a normal restart with unchanged basis does not reset; personal-zone changes do not reset shared cubes; Visitors and MCP thresholds remain independent; failure and missing/archived source data have the accepted availability and loss outcomes; rolling restart and owner handover preserve the boundary. |
| Actual basis in answers and readers in Vue, React and Angular | Use the real consumer's result and availability from the preceding item. Carry only its influencing grounds with the numbers through contracts approved at that leaf's interview. Use ordinary page delivery and unavailable states, without an old served fallback. | Labels and numbers remain one calculation; unavailable data is distinct from a true zero; no partial total is presented as whole; a late old answer is rejected after the new attempt is known; failure never restores invalid numbers; changing a personal zone preserves the project calendar meaning. |
| Project-env warning and instructions | Install the warning at the actual configuration sources and in new-project instructions. Its OLAP status depends on the reset behavior landing; keep PLANNED until then. This work does not introduce a configuration UI or approval gate. | The example keeps the assignment commented, names history loss first and links to the full consequences; project examples and separate declarations have the intended route; existing `.env` files are not represented as automatically updated. |
| Transition of the temporary Overview | Move the HIL-1734 reader-zone calculation to the real project calculation when its HIL-1402 result and the answer/reader lifecycle exist. The first weekday of a locale is not the analytics week start; do not invent that API here. | Project calendar bounds, cutoff, numbers and labels agree; personal-zone changes leave shared calculations intact; current-attempt replacement and reconnect do not revive an invalid snapshot; unavailable and zero remain distinct in every supported reader. |

This research adds no tests, CLI commands, timers or stand changes. Its existing
documentation guard is `composer run test:framework:unit -- --filter AgentDocGuardTest`.
The behavioral scenarios above are obligations of the code that will implement
them, not e2e coverage claimed by a documentation change.
