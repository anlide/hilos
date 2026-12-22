# Account Standing

Read this before reading or changing an account's standing — a block, a
scheduled deletion, a freeze after a lapsed legal acceptance — before closing a
page or an action to a frozen person or opening one as an exit, or before
drawing the standing in the shell or in the admin (HIL-945).

## The Verdict

Five independent facts go in, and one of them is shown:

| Fact | Where it comes from |
|---|---|
| merged | the person's row in `hilos_user_merge`, the tombstone a merge leaves ([people-table.md](people-table.md), *A Merged Account*; HIL-1292) |
| erasing | the person's live request has begun (`hilos_account_deletion.started_at`, HIL-1939) |
| blocked | `hilos_user.block`, an administrator's decision, stored ([people-table.md](people-table.md); HIL-289) |
| deletion scheduled | the live request in `hilos_account_deletion` and its `effective_at` ([account-deletion.md](account-deletion.md)) |
| frozen | not stored: computed from the person's acceptance records ([legal-documents.md](legal-documents.md)) |

`AccountStanding` names each fact — `blocked`, `frozen`, `deletionEffectiveAt`
(epoch milliseconds or `null`), `lapsed` (one `{document, deadline}` per document
past its deadline), and for a merged account where it went: `mergedInto`, the
live end of its merge chain (`UserMerges::liveSurvivorOf()`; `null` when the
survivor was erased or the rows close a loop), and `mergedIntoName`, that
account's name — and one `shown` (`AccountStandingKind`): the fact that takes
the most away, in this order: `merged` → `erasing` → `blocked` → `frozen` →
`deletion_scheduled` → `none`. None of the five replaces another. Erasure begun
is irreversible; cancellation refuses after its start. A merged
account is shown merged and keeps the block the merge closed its sign-in with
(the flag is read as it is and never touched here); a blocked person with a
scheduled deletion is shown blocked and keeps the deletion; lifting the block of
a person who did not accept the new revision leaves them frozen, with nothing to
restore.

Begun erasure changes `shown` without adding a standing member: its details
travel in the card's separate `accountErasure` block below. A merged account
with a begun request still shows `merged`.

## The Freeze Is Computed

A person is frozen when at least one declared document is `lapsed` for them
(`LegalStandingResolver::standingOf()` over their acceptance records, on the
server date `LegalStandingResolver::today()`) **and**
`legal.refusal_after_deadline` is `freeze`. It is the same computation and the
same setting as the third count of the `/hilos/legal` root, so the count and the
verdicts agree.

- Nothing sweeps: no cron, no backfill. A revision published with a past
  effective date freezes the people it catches as soon as the node runs with the
  new catalog; a deadline that arrives is caught by the change of the server
  date, not by a timer.
- Under `remind` nobody is frozen. `lapsed` still lists the documents whatever
  the setting says; the admin card shows them as "Past deadline — reminders
  only".
- A person with no acceptance of a declared revision (`none`) is neither lapsed
  nor frozen, exactly as the legal tallies leave them out. What becomes of such
  people — a project moving onto Hilos — is proposal P-448.
- A catalog that fails validation (`LegalException`) lapses nobody: what there
  is to accept is unknown, and closing the product to everyone for the author's
  mistake is not the answer. The fault is shown in red on `/hilos/legal`. A
  project without a catalog declares no documents and freezes nobody.
- Only the person's own acceptance lifts a freeze. An administrator has nothing
  to press, and no exemption is stored.

## One Place Of Composition

[`AccountStandingResolver`](../../../framework/backend/Users/AccountStandingResolver.php)
is the only place a standing is composed. Every reader asks it — the session
frame, the page gate, the admin card and the people list:

- `of($userId)` — the verdict; `isFrozen($userId)` — its `frozen`;
- `lapsedUserIds($document)` — the people past one document's deadline under
  any setting, judged per held revision as `LegalTally` judges it (one
  `LegalAcceptances::heldByUser()` query);
- `compose()` — the fold of the three facts, and the only place the order lives.

Do not read the block, the deletion request or the acceptances beside it to
decide a standing: a second composition is a second verdict that can disagree.

### Memory by epoch

The gate asks on every delivery, so each process remembers the verdict per
person and the lapsed list per document. The memory belongs to one **epoch**:
the server date together with the refusal setting. A new epoch starts empty,
which is how a deadline that has just passed and a setting just changed reach
every verdict without anybody announcing them.

Within an epoch,
[`AccountStandingChangeSubscriber`](../../../framework/backend/Users/AccountStandingChangeSubscriber.php)
(on the source-change bus, subscribed in `Hilos.php`) drops what a write made
stale:

- `users` — only a change that carries `block`, and any insert, delete or clear.
  The row is written on every visit; dropping on each write would empty the
  memory faster than the gate reads it. A change that carries `name` drops
  every verdict instead (HIL-1292): the name is carried by the verdict of every
  account folded into that person, and renames are rare.
- `userMerges` — every verdict, on any change: a merge row moves the live end of
  a chain somebody further down may lead to, and merges are rare.
- `accountDeletions` and `legalAcceptances` — the verdict of the person named by
  `user_id` in the row or in its previous values. A change that does not name the
  person (a deletion request's update carries only the columns that moved), and a
  clear, drop every verdict.

Any drop takes the lapsed lists with it. For those writes to reach every
process where the gate stands, `userMerges`, `accountDeletions` and
`legalAcceptances` are declared in `HilosDbContext::processWideReadCollections()`,
beside `users`.

## The Guard

`PageAccessGate::verdict()` decides in this order: a `PUBLIC` page allows; a
viewer of the admin view mode views; an anonymous session is refused 401; **a
frozen person is refused with `PageAccountFrozenException` (403
`account_frozen`) unless the page declares `OPEN_WHILE_FROZEN`**; an `ADMIN`
page refuses a non-admin 403 `forbidden`; anything else allows
([page-access-control.md](page-access-control.md)).

- After 401: an anonymous visitor is asked to sign in, not told about a freeze.
- Before 403: a frozen administrator hears that they are frozen, not that they
  lack a right — and does not reach the admin.
- The person judged is the one the session acts as: under impersonation, the
  represented person, whose eyes the administrator sees the product through.
- A viewer of the admin view mode never reaches the step: a viewer changes
  nothing, and the page is shown to them without an account.
- Being the gate, it holds on the subscription, its update, every delivery, the
  page's actions (as `ActionAccountFrozenException`, 403 `account_frozen`) and
  the re-decision of an open page.
- A `PUBLIC` page is not refused: a guest sees it too. What a frozen person sees
  there is the shell's freeze screen ([legal-documents.md](legal-documents.md),
  Re-consent).

**Actions.** `PageSignalRouter::assertActionAuthorized()` judges every action of
a signed-in frozen person — page or agent, inside or outside `AUTH_ACTIONS`.
`LookOnlyActions::opens()` passes the owner's `READING_ACTIONS` and the framework
session actions. An owner's `FROZEN_EXIT_ACTIONS` name or an action of a page
open while frozen passes only outside a takeover; everything else is refused
with `ActionAccountFrozenException`, 403 `account_frozen`. The page's access
level is judged first: a public page does not open its writes, and a reading
declaration does not open a page that level refused. A guest still gets 401 for
an `AUTH_ACTIONS` name. The `action_error` frame carries the freeze code whether
the action was tracked or not, and `failAction()` records one INFO verdict with
no trace.

### Exits are declared at their place

| Exit | Declared on |
|---|---|
| `/profile/data` — the person's data, with its actions | `AbstractHilosProfileDataPage::OPEN_WHILE_FROZEN` |
| `/profile/agreements` | `AbstractHilosProfileAgreementsPage::OPEN_WHILE_FROZEN` |
| `/profile/agreements/history` | `AbstractHilosProfileAgreementsHistoryPage::OPEN_WHILE_FROZEN` |
| `hilos_account_deletion_cancel` — calling off one's own deletion | `AbstractUsersLibraryAgent::FROZEN_EXIT_ACTIONS` |
| `hilos_legal_accept` — accepting the new terms | `AbstractUsersLibraryAgent::FROZEN_EXIT_ACTIONS` |
| `hilos_step_up_start`, `hilos_step_up_confirm` — confirming an operation with `opensWhileFrozen`, currently only `export_data` | `AbstractUsersLibraryAgent::FROZEN_EXIT_ACTIONS` |
| `hilos_second_factor_reset_cancel_link` — stopping a second-factor removal the person did not request | `AbstractUsersLibraryAgent::FROZEN_EXIT_ACTIONS` |
| `hilos_data_export_order` — ordering a copy of one's data | `AbstractDataExportAgent::FROZEN_EXIT_ACTIONS` |

`FrozenExitRegistryTest` pins that composition exactly. The data copy order
needs its exit even though it is outside `AUTH_ACTIONS`: the freeze judges
every action of a signed-in person. Inside a takeover no exit declaration
opens a writing action, including on pages open while frozen; reading and
session actions still pass the common rule.

The step-up actions pass the freeze gate as exits, then `StepUpCommands::start()`
and `confirm()` check `StepUpOperation::$opensWhileFrozen` before asking
`StepUpGate::verdict()`. An operation without the mark is refused with 403
`account_frozen`, even when a live confirmation would otherwise pass. Only
`export_data` has the mark. It is separate from `opensOnBlockedCard`: a person
using the blocked card is not signed in, and that entrance is unchanged
([step-up.md](step-up.md)).

Open without a **freeze-exit** declaration: the owner's reading actions and
the framework session actions in `LookOnlyActions::SESSION_ACTIONS`. They stay
open under a takeover too. Reading the new terms, `hilos_legal_reconsent`, is
declared reading, not an exit; accepting them, `hilos_legal_accept`, is the
declared exit that lifts the freeze ([legal-documents.md](legal-documents.md),
Re-consent). The four public footer pages (About, Terms, Privacy, License) stay
open by their page level.

- Declare an exit on the class that owns the page or the action, next to it:
  `OPEN_WHILE_FROZEN` for a page (its actions go with it outside a takeover),
  the owner's `FROZEN_EXIT_ACTIONS` for one action. Keep no list of exits
  anywhere else.
- A freeze takes away using the product and nothing more. Add an exit only for
  leaving, calling off one's own deletion, one's own data, and reading or
  accepting one's agreements, confirming an operation open to a frozen person,
  or stopping a second-factor removal the person did not request; everything
  else stays closed. Reading and session actions already pass the common rule
  and need no exit.
- A new page for signed-in people or administrators is closed to a frozen
  person with no code of its own. Every action that is not declared reading is
  closed unless it is a framework session action or a declared exit outside a
  takeover; `AUTH_ACTIONS` does not decide that boundary.
- The frontend mirrors the open pages in `HILOS_FROZEN_OPEN_PAGES`: a page that
  becomes an exit changes there too, in the same commit.

## The Wire

One shape everywhere: `{shown, blocked, frozen, deletionEffectiveAt,
deletionGraceDays, lapsed: [{document, deadline}], window: [{document,
deadline}], mergedInto, mergedIntoName}` (`AccountStanding::toArray()`); nobody
sends it back. `deletionGraceDays` is the positive whole-day duration fixed by
the live deletion request, or `null` without one. Readers normalize an older
payload that omits it to `null`, preserving its uncapped days-left display; the
current server sends a positive value for a live request. `window` names the
documents whose deadline is still ahead, whatever the refusal setting says: it
takes nothing away and plays no part in the verdict, but it is what the
re-consent window and its icon in the header are drawn from (HIL-500).
`mergedInto` and `mergedIntoName` are `null` for anybody not merged; to a viewer
of the admin view mode the id is open and the name is hidden, by the verdicts
of the two columns of the people they come from (`AccountStanding::wireFields()`,
HIL-1292).

The existing carriers keep this field nested in `accountStanding`:
`handshake_response.data.accountStanding`, `hilos_session_state.accountStanding`,
the initial `page_response.data.accountStanding` of `/hilos/user/{userId}`, and
`hilos_account_standing_state.accountStanding`. The strip uses
`deletionEffectiveAt` with this cap. On the user card, the effective moment and
cap come as a pair from the authoritative standing; until it arrives, both come
from the single `userDetail.accountDeletions` browser slot. The
profile's separate `accountDeletion` state still carries only `requestedAt` and
`effectiveAt`, from which its shared helper derives the cap. No additional
request, heartbeat, minute server frame, or epoch invalidation is introduced.

- **Session.** `accountStanding` on every `hilos_session_state` frame
  (`SessionStateSignalData`) and in the `data` section of the handshake response
  (`HandshakeResponseSignalData`), `null` for an anonymous session. It is stamped
  at the one door each of them leaves through — the sessions library's
  `publishSessionState()` and `AbstractAgent::sendHandshakeResponse()` — the way
  the "Access closed" card is, so no builder of a frame passes it.
- **Card.** The page answer of `/hilos/user/{userId}` carries `accountStanding`
  (`AbstractHilosUserPage::ACCOUNT_STANDING`) and `accountErasure`
  (`ACCOUNT_ERASURE`) of the person on the card; after that,
  `hilos_account_standing_state` (WS_USER,
  `{userId, accountStanding, accountErasure, accountMerge?, accountMergeAvailability?}`,
  `AccountStandingStateSignalData`) brings each change to those blocks
  (HIL-1954, HIL-2003). The trailing `accountMerge` block is optional at the
  DTO boundary; a missing value reads as `null`. `accountErasure` is `null`
  without a begun, open erasure, otherwise
  `{startedAt, parts: [{participant, owner, userId, done}], waits: [{participant, userId}], refusals: [{userId, table}]}`.
  `startedAt` is the operation request's `started_at` in epoch milliseconds;
  parts name expected owners and waits name participants without one.
  `refusals` is the safe reason of the finals the database refused (HIL-1942):
  one entry for each account of the circle that has a reason kept on the
  operation and no result of its final yet, in circle order, `[]` when there is
  none (`AccountErasureFinal::refusalsOf()`, read by
  `AccountErasureProgressResolver::read()`). `userId` is the number of the
  account and `table` the name of the table that still references it, or `null`
  when the refusal named no table the schema knows; the engine's text never
  travels. The admin view mode uses `AccountErasureProgress::wireFields()` on
  both carriers and on the people list's bar below: the `userId` of `parts`,
  `waits` and `refusals` follows the
  `users.id` column verdict; `startedAt`, `participant`, `owner`, `done` and
  `table` are not personal. Null stays null. No names are carried. The
  frontend core reads the block as `HilosAccountErasure`
  (`readHilosAccountErasure()`), `refusals` as `HilosAccountErasureRefusal[]`.
  `done` is true when the assignment has a persisted result. The coordinator
  records a safe reason when it answers a final refusal (HIL-1950); the live
  erasure state began with HIL-1952.

  `AccountMergeProgressResolver::of($userId)` selects the highest-id open merge
  naming either side, or, when none is open, the latest durable merge naming
  either side, including a closed one. `forOperation($id)` reads only that
  operation, and `forgetAll()` clears cached answers, absence and shape failures
  for both lookup paths. A legacy merge tombstone is not a new operation. This
  read model grants no merge mutation or account-discovery rights.
  `AccountMergeProgress` is its allowlisted contract. Browser states are
  `preparing`, `wait`, `refusal` and `end`. Saved stages are `preparing`, `go`
  and `cancelling`; outcome is `completed`, `not_started` or `null`. Refusal has
  display priority and may remain visible while release assignments are pending.
  Only `end` with outcome `completed` is success; completed parts alone do not
  finish the operation.

  The resolver validates canonical duties and project expectations against
  their operation, stage, key, owner, account and payload. A part is done only
  when its exact assignment has a result bound to that assignment and owner and
  accepted by the result contract. A carried preparing expectation keeps its
  original assignment id and stage; an expected participant without an
  assignment is a wait. The server formats refusal reasons from existing
  templates and labels; the frontend reader preserves the reason verbatim. The
  private handover copy, raw result payloads, admission details, owner indexes
  and secrets never enter the projection.

  `AccountMergeProgress::wireFields()` is the source map for both carriers.
  Administrators receive the full allowlist; viewers have private column
  origins and refusal reason hidden while common progress remains readable.
  The TypeScript reader maps hidden private values to `null` without erasing
  common progress, and neither hidden nor null means success.

  The initial page response carries `data.accountMerge`; the existing frame
  carries the same block. No additional request, frame, route, group or grant
  is introduced. Per-process subscription memory keeps the last full card
  blocks. Each tick compares standing, erasure, merge and merge availability
  once per card and sends at most one replacement frame when any changes;
  equal blocks are quiet. The current page and view gate is checked for every
  live frame, and a deleted person gets
  no card frame that could revive the page.

  The resolver's process cache holds only derived projections, absence and
  malformed-shape failures, not RT truth. Its sources are the mounted
  `Hilos::$db` collections `accountOperations`, `accountOperationAssignments`,
  `accountOperationResults`, `users` and `userMerges`.
  Accepted source changes and rollback reversals invalidate it; user updates
  invalidate only when the name changes, so activity-only updates are quiet.
  Local source mirroring and accepted remote `DB_SYNC` ingress use the same
  predicate, and index-agent start and stop clear the cache. Audience memory is
  separately limited to its process-local subscriptions.

  An initial read failure refuses the page with `PageInternalErrorException`
  and no engine text. A live read failure produces a null merge block and one
  safe log entry for that failure episode; a repaired source clears the episode and
  progress can resume. Standing and erasure blocks continue to be delivered.
  The shared signal schema keeps `accountMerge` optional and unknown without
  importing the admin reader. `readHilosAccountMerge()` and its types are lazy
  exports from `@hilos/core/admin/users`. It drops malformed parts or waits
  alone, keeps the first readable duplicate, and strips unknown fields. The core card
  reader takes the page snapshot and then frames for the current user row;
  restart or re-subscribe reads the fresh page scope, and dispose clears its
  values. The same page and frame also carry the nullable
  `accountMergeAvailability` block (HIL-2004). Inline list/candidate slots,
  reservation semantics, row-bar priority and the lazy availability,
  `selectableIds` and `merges` APIs are described in
  [Merge observation data](account-operations.md#merge-observation-data).
- **Refusal.** `account_frozen` with status 403, as `errorCode` of
  `subscription_page_error` and of `action_error`. It is not a 401 and opens no
  sign-in.
- **People list.** The filter `lapsed` (`AbstractHilosUsersTable::FILTER_LAPSED`,
  `terms` or `privacy`) keeps the people `lapsedUserIds()` names; the address is
  `/hilos/users/{lapsed?}`, and the third count of the `/hilos/legal` root links
  there when it is above zero.
- **People list, erasure.** Under the row of every account a begun erasure
  covers — its root and each account merged into it — the list carries a bar of
  work (HIL-1955): a `table_progress` frame (`TableProgressSignalData`) and an
  entry of the first window's `progress[]`, each
  `{scope: 'row', progressKey: 'hilos-account-erasure', rowKey: '<userId>', current, total, detail}`
  (`AbstractHilosUsersTable::PROGRESS_KEY_ERASURE`, `erasureBar()`). `current`
  is the number of parts with `done`, `total` the number of parts and absent
  while there is none, `detail` the card's `accountErasure` block whole. The
  frontend core reads that block from a row's bar as `HilosAccountErasure`
  (`readHilosUsersErasureBar()`, null for a bar of another key), the key as
  `HILOS_USERS_ERASURE_PROGRESS_KEY`, both from `@hilos/core/admin/users`.
  The bar comes down with `{scope: 'row', progressKey: 'hilos-account-erasure', rowKey,
  current: 0, ended: true}`, with no total and no detail (`erasureBarEnded()`).
  A viewer of the admin view mode gets the detail through the same
  `AccountErasureProgress::wireFields()` (`progressDetailFields()`); `current`,
  `total` and `ended` are always open. The person's row is unchanged in every
  field and slot, and the list's rows, order and count are those it has
  without the erasure: no row is added for it.

## Who Keeps Open Surfaces In Step

Nobody announces a standing: a block, a deletion request and an acceptance are
written by whoever writes them, and a deadline passes on its own. Every such
change drops the resolver's memory (above), so the holders compare, on their own
tick, what they sent with what the resolver answers now; an unchanged standing
costs an array comparison.

- **The sessions library** — `republishChangedStanding()` on its tick, over the
  people with a live connection on the node, `STANDING_CHECKS_PER_TICK` of them
  a tick. A changed standing sends a state frame to every session of the person,
  including the ones where an administrator represents them — the impersonation
  strip turns with it. A freeze that set in or lifted also calls
  `PageAccessReassessment::forUser()`, so the person's open pages are re-decided
  without a reload. A person seen for the first time is recorded, not told: the
  frame that brought their tab carried the standing.
- **`AccountStandingAudience`**, ticked by the index agent
  (`AbstractHilosIndexAgent::onTick()`), for the admin surfaces that show other
  people. It remembers and compares both standing and erasure progress per
  subscriber. A card whose standing or erasure block moved gets one
  `hilos_account_standing_state` with both, including `null` when the operation closes,
  through `AbstractHilosUserPage::standingFrame()`, which asks the gate for that
  connection again and passes the view mode's bridge. A people window narrowed by
  `lapsed` is sent again (`sendTableWindow`) when the people past that document's
  deadline change. It is process-local, like the subscriptions it follows, and
  forgets a subscriber on unsubscribe and on connection close. It sends no frame
  for a person whose `users` row is gone: the open card ends in the live 404
  instead (HIL-1957; [page-head.md](page-head.md), Deleted While Open).
- **The list's erasure bars** are held by the same audience as one picture for
  every open list: the bars last sent (`erasureBars()`, read through
  `AccountErasureProgressResolver::begun()`, which drops with the rest of the
  resolver's memory). A window is opened with that picture
  (`AbstractHilosUsersTable::progressSnapshot()`); with no picture held, the
  window reads one now and it counts as sent. On the tick the audience compares
  the picture with the resolver's answer and sends each open people window only
  the difference, one subscriber at a time (`BrowserContext::publishTableProgress()`):
  a bar that appeared or changed goes whole, the bar of an account whose erasure
  closed or whose row is gone goes ended, and an unchanged picture sends
  nothing. A change of progress replaces the bar of the same key and moves no
  row; a final row deleted goes as the usual `row_removed`, and its bar ends on
  the next tick. With no list subscriber left the picture is forgotten.

## Who Draws What

The core binds the session's standing once, in `bootHilos`
(`session/accountStanding.ts`); each SDK's shell only reads it.

React's people list draws the merge caption above the existing progress bar;
its card draws the merge section from the same standing, including unfinished
parts and waits after the account has merged (HIL-2010). View merge opens the
observation window without proof or candidate requests. The window reads the
recorded pair, choices, status and refusal; an accepted start moves the draft
into observation, and cancellation follows the live outcome. Close releases
only the local window. The action flag gates starting and cancelling, while
the section and observation remain available to a viewer.

`erasing` is drawn by Vue's card (HIL-1957) and Vue's list (HIL-1956), by
React's card and list (HIL-1961), and by Angular's card and list (HIL-1962).
Vue's list puts "Being deleted" beside the name of an account whose row bar is
the erasure's — instead of Blocked and You; a merged account stays "Merged" —
and a caption above the bar of every account of the circle: the summary, then
the parts not done, the owners awaited and the refusals, at most three entries
a line and "+N more" past them (`hilosUsersErasureCaption`, read through
`HilosUsersTable.erasures`). React's list puts "Being deleted" beside the name
(Blocked and You are not on React's list) and the same caption above the bar;
React's card draws the "Being deleted" badge, the "This account is being deleted."
notice and the progress section, and closes its other idle modals when erasure
begins. An already-open lifecycle confirmation keeps its opening text, shows
why the action is unavailable and has a disabled confirm button (HIL-1961).
Angular's card (without
the shared header yet) puts the erasure row in place of the merged row, draws
the "Being deleted" badge and the progress section, and closes its other idle
modals; an already-open lifecycle confirmation keeps its opening text, shows
why the action is unavailable and has a disabled confirm button. Angular's list
puts "Being deleted"
beside the name and the same caption above the bar (`hilosUsersErasureCaption`).

Merge progress in the users list is drawn by Vue's list (HIL-2005) through
`HilosUsersTable.mergeCaptions`: a caption above the merge bar
(`hilos-account-merge`) with state summary (`Preparing merge`,
`Merge in progress`, `Cancelling merge preparation`, `Merge refused`),
a parts counter `{done} of {total} parts done`, unfinished expected parts,
awaited owners, and the server refusal reason, limiting items to 3 per line
and "+N more" past them. The "Merged" badge remains a fact of absorption and
does not mean the ongoing operation has ended. Angular's card (without the
shared header yet) places the merge section below the merged/erasing row with
"View merge" below it; Angular's list captions the merge bar; erasure takes
precedence (HIL-2011).

- **Deletion strip** (`hilosDeletionStrip`) — the standing the session acts as
  is `deletion_scheduled` with a known `deletionEffectiveAt`. It is shown during
  a takeover too, for the represented person. "Your account will be deleted on
  {date} — {days} left" remains visible, but "Keep my account"
  (`keepMyAccount()`, the tracked `hilos_account_deletion_cancel`) is absent;
  the server also refuses that personal action during a takeover. `HilosLayout`
  draws the strip right after the impersonation strip and before the project's
  banner slot; the days are counted again once a minute from the moment the
  strip appears.
- **Impersonation strip** — `alert-{tone}` by the represented person's shown
  standing (`hilosStandingTone()`): blocked or erasing → `danger`, frozen →
  `info`, otherwise `warning`.
- **Avatar mark** (`hilosSessionAvatarMark`) — under a takeover, the people icon
  in the same tone; for one's own scheduled deletion, the trash in `warning`;
  otherwise none. Each demo passes it to the `HilosAvatar` of its header.
- **Admin card** — one badge beside the presence for the shown standing
  (`hilosStandingBadge()`: "Merged", "Being deleted", "Blocked", "Frozen",
  "Deletion scheduled"),
  and the frozen row between the block and the deletion rows, with no button
  (`hilosUserFrozenRow()`). A merged account (HIL-1292) gets the gray badge, a
  notice under the header — "This account was merged into {name} (#id)" with
  the way to the survivor's card, or "...into another one." when the chain
  leads nowhere (`hilosUserMergedNotice()`, `HILOS_USER_MERGED_COPY`) — and no
  action at all: no Edit, no rights or access section, no merge zone, no
  takeover; the core answers those sections empty for it, and a window open
  when the merge lands closes unless its action is in flight. The people list
  wears the same badge beside the name, read off the row's inline `merge` slot
  (`AbstractHilosUsersTable::SLOT_MERGE`), not off a standing. An account whose
  erasure has begun (HIL-1957) gets the "Being deleted" badge (`danger`,
  `bi-trash`), the line "This account is being deleted." under the header
  (`hilosUserErasingNotice()`) and, like a merged one, no action at all
  (`hilosUserOffersActions()`); its card draws the Account erasure section
  instead — the start, each participant's part as expected or done, the owners
  awaited and the refused finals (`hilosUserErasureSection()`,
  `HILOS_USER_ERASURE_COPY`), an account merged into it named by its number.
  When the erasure ends, the card ends in the live 404
  ([page-head.md](page-head.md), Deleted While Open).
  Vue's card draws the Account merge section first in the body of
  `hilos-user-detail`, after the standing notice in the shell. The `merge`
  signal in `HilosUserPage.vue` computes `hilosUserMergeSection()` from
  `userStanding.merge` and the id of the open card; the component is
  `HilosUserMergeSection.vue` and the copy is `HILOS_USER_MERGE_COPY`. The
  states are "Preparing merge", "Merge in progress", "Releasing merge
  reservations" when a preparation is canceled, "Merge refused", "Merge
  completed" only when the operation has ended and completed, "Merge not
  started", and "Merge finished" with no mark of success. Unfinished duties
  and waits are two lists. A refusal is the server's reason, word for word.
  An empty progress leaves the section's empty frame. The section has no
  start, no cancel, no choice of a fate and no proof. The merged notice and
  the link to the live end of the chain remain `hilosUserMergedNotice()` from
  the standing, not from the operation's pair. The erasure section is drawn
  beside it, from its own fields.
- The shell draws nothing for a merged account — no strip, no mark: its
  sessions are closed by the merge and a takeover of it is refused. Its tone,
  `secondary`, exists for the badges alone.
- A block and a freeze get no strip and no mark. A block puts the "Access
  closed" card in place of the shell (HIL-289). A freeze puts the "the terms have
  changed" screen in place of the content on every page but those
  `HILOS_FROZEN_OPEN_PAGES` names, after the card and before the content; it
  reads the standing from the session and offers the acceptance
  ([legal-documents.md](legal-documents.md), Re-consent). A page refused under
  `ACCOUNT_FROZEN_ERROR_CODE` is therefore never on screen: the freeze screen
  stands in its place.

## Validation

- The composition, the memory and the epoch:
  `framework/tests/Unit/Users/AccountStandingResolverTest.php`.
- The exits: `framework/tests/Unit/FrozenExitRegistryTest.php`.
- The reading actions: `framework/tests/Unit/ReadingActionsRegistryTest.php`.
- The gate, the actions, the exits and the frozen cases over the real router,
  the wire and the holder's tick:
  `framework/tests/Integration/AccountStandingIntegrationTest.php`.
- The card and the lapsed list, and the live merged frame on the open card:
  `demo/chat/tests/Integration/AccountStandingCardTest.php`; the merged standing
  after a real merge, the chain and the survivor's rename:
  `demo/chat/tests/Integration/AccountMergeTest.php`; the chain itself:
  `framework/tests/Integration/UserMergesActionsIntegrationTest.php`.
- Polls's 2026-10-01 terms revision is substantial and in force the day it was
  published, so a person the `test:legal:hold` command puts on the first is
  frozen at once: polls's `legal-reconsent.spec.ts` covers the freeze screen and the
  window with its icon under `remind`. Polls's `legal-admin.spec.ts` covers the
  lapsed count without a link; PMD's e2e covers the deletion strip and the mark
  (`account-deletion.spec.ts`); the card's badge and the takeover tone are covered by
  PMD's `users.spec.ts`. The count of days left has no browser
  case — there is no shared clock to move — and is held by the SDK unit tests and
  `LegalReconsentIntegrationTest`.
