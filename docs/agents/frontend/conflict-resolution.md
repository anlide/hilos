# Conflict Resolution

Collaborative editing is designed in from day one. All editing happens in a
modal, and the modal owns a three-way merge so a user always knows whether a
conflict exists and whether it is resolvable. This builds on the entity store and
the authoritative-backend rule ([data-model.md](data-model.md), [core-and-connection.md](core-and-connection.md)).

## Ask in a modal

All editing happens in a modal; inline forms are forbidden. So does any
other mutation that takes a parameter — a creation or a run with an
option asks for it in a modal too. Editing and creation in a known place
take the row-edit session and its merge below. Creating a new entity by an
entered key or a server-assigned id, and running with an option, do not.
The modal component itself is agnostic — the parent owns the form — but
every edit session runs through a modal so the merge has one home.

In Vue, React, and Angular the modal also holds the window while its request is
in flight (`busy`; [Vue `HilosModal`](../../../framework/frontend/vue/src/HilosModal.vue),
[React `HilosModal`](../../../framework/frontend/react/src/HilosModal.tsx),
[Angular `HilosModal`](../../../framework/frontend/angular/src/HilosModal.ts)):
user close gestures do not dismiss it, and its body is locked; the parent can
still close it by changing `open`. A page change is no gesture: it closes the
busy modal all the same, through its ordinary close event
([rules-and-violations.md](rules-and-violations.md), section E, "A page change
closes any open window"). The Vue default slot, React `children`, and
Angular's fallback `ng-content` sit in an always-present `fieldset` with no
border or spacing, which `busy` disables, so their fields turn natively disabled
and keep what was typed — the same nodes, never remounted. A custom body replaces
only that fallback inside the same `modal-body`: Vue exposes it as `#body`, React
as `body({ busy })`, and Angular uses
`<ng-template #modalBody let-modalBusy="busy">` with the exported
[`ModalBodyContext`](../../../framework/frontend/angular/src/HilosModal.ts).
It receives the same `busy`, and its owner disables its field groups with it.
When the custom body contains a submitting `LoadingButton`, its owner keeps that
button outside those groups so it retains its own look and focus until its
spinner. The footer is not wrapped: the modal disables its own Copy button,
while the owner disables Cancel and other footer actions with the same `busy`.
A footer `LoadingButton` keeps its own `loading`, which is not an independent
`disabled` ([accessibility.md](accessibility.md), "Busy state").
Nothing turns `inert` or `aria-hidden`, so the text, the draft and the refusal
stay readable, and Tab and the initial focus skip what is disabled
([`focusTrap.ts`](../../../framework/frontend/core/src/dom/focusTrap.ts)). While
the trap is active, it records real focus events in the owner document so it
knows the last focused body field before disabling the fieldset can move focus.
Vue, React and Angular call `FocusTrap.setBusy(root, body, busy, placement)`
after the DOM update and once after trap activation; the core owns this capture
and fallback cycle for all three.
On a `busy: false → true` transition, it captures that exact body `HTMLElement`
only when it matches `:disabled` (including disabled-fieldset inheritance) and
focus is still on it or has fallen to `body`. If focus has already moved
elsewhere, it leaves the choice alone. The capture belongs to this open dialog
and cycle; it is not looked up again by id, label or position. The same capture
rule covers the modal's own body fields without bypassing focus boundaries.

On `busy: true → false`, the captured element receives focus with
`preventScroll` only when it is still in the current body, remains available,
and focus is still on the dialog root. The captured element must remain
connected and available: it must not match `:disabled`, have a hidden or inert
ancestor, carry `aria-disabled="true"`, sit in a blocked interaction region,
or have computed `display: none` / `visibility: hidden` or `collapse`. If it
remains in the body but is unavailable, do not move to another field. With a
surviving capture, focus already on another control, `body`, a confirm dialog
or an upper modal is left alone.

The existing `initialFocus` fallback remains for a cycle with no captured field
(for example, the modal opened busy or focus was already on its root) or when a
step change removed the captured element from the body. It runs only when focus
is on the dialog root, `body` or nowhere, and no confirm is showing; it chooses
the current step's initial target. From the dialog root, Tab enters the first
available target and Shift+Tab the last; with no available target, the trap
consumes Tab and keeps focus on the root. Busy does not reactivate the trap or
change modal layers or the scroll lock. Esc keeps its existing route through
the modal controller: it does not close a busy modal, and an answered request
does not replay the key. On close or unmount, the trap clears the busy capture
and focus listener before ordinary release returns to the opener or fallback.

That is the ordinary modal busy contract. The standard framework own-name flow
is a local exception: its `pending` tracks a session-held operation, including
checking and applying, and must not become the modal's `busy`. Pending blocks
Save and Enter while leaving the name field and close paths available. Keep
step-up busy and the page's independent `interactionBlocked` state separate;
the name operation does not take ownership of either.

### Creation in a known place

Use the core row-edit session when the opening button already addresses the
place to fill and a live carrier row lets the modal follow that place. The
place is known before the user types; its value may not exist yet. For example,
two tabs can open Add for the same missing language name. When one saves, the
other receives that name through its live row and merges it with its draft.

Keep two independent facts: **whether the place is occupied** chooses add or
update; **what the form showed on open** supplies the initial merge baseline,
including an empty field or a catalog prefill. Test record existence explicitly,
independently of the value's truthiness: `''` is a value, not absence. A place
that is empty on open is not a deleted carrier row.

The boundary is a **new entity whose key the user enters or whose id the server
assigns**. That creation has no snapshot to merge against; a key collision
remains a server refusal. Asking for a run's parameter likewise needs no merge.

The existing example is
[`createHilosSettingEdit`](../../../framework/frontend/core/src/admin/settings/hilosSettingEdit.ts):
it follows a catalog key while `overrideValue` starts at `null`, using
`createHilosRowEdit` and the window's field/form projections. It demonstrates
the separation of place and value and the standard session. Its `setting_add`
is idempotent; that property does not extend to other creations.

These windows use, or still need to adopt, creation in a known place; each
implementing leaf removes its own marker in the commit that lands the behavior:

- `createHilosI18nLanguageNameWindow`
- `createHilosI18nCountryNameWindow`
- `createHilosI18nLocaleAdd`

## The modal owns the edit session

The shared entity store always holds the latest **committed** value plus a
version; pages outside the modal always show that committed data. The edit
session — and only the edit session — holds the in-flight state, as three layers:

- **baseline** — initially the values the form actually showed on open,
  including `''` and any reference prefill; the session advances this snapshot
  after automatic acceptance or a user's choice;
- **draft** — an editable clone of the baseline the user changes;
- **incoming** — committed changes that arrive while the modal is open, because
  the edited entity or carrier row stays **live-subscribed** for the modal's
  lifetime. An empty known place is projected as the shown field values, not
  as a missing carrier row.

The place's occupancy is independent of this field snapshot. An empty place
can have a prefilled form; a saved record can have an empty value.

Drafts never smear onto the shared entity ([data-model.md](data-model.md)); other views keep
showing committed data until the user's save commits.

### The per-field three-way merge

For each field without a previously shown unresolved conflict, compare against
the session's current baseline, starting with what the form showed on open:

- `userChanged = draft ≠ baseline`
- `serverChanged = incoming ≠ baseline`

| Changes against the baseline | Outcome |
|---|---|
| Neither side changed | Keep the field as it is. |
| Only the user changed | Keep the draft. |
| Only incoming changed | Take incoming automatically, with an update notice and no choice. |
| Both changed to the same value | Keep the matching value, advance the baseline, and ask for no choice. |
| Both changed the same field to different values | Mark the conflict, explain "Changed elsewhere", and offer **Keep mine / Take theirs**, plus explicit **Merge** when all conflicts can merge safely (below). |
| The user and incoming changed different fields | Merge those fields automatically. |

For those fields, an untouched prefill is unchanged and does not conflict with
incoming. An untouched `''` and a user-entered `''` are the same value: if the
baseline is `''`, new incoming replaces either without a conflict. This also
holds where an empty name is valid; validity and record existence are separate
decisions. After automatic acceptance or a choice, the session moves the
baseline. Later incoming compares against that snapshot, not forever against
the initial empty field or prefill. Ordinary convergence does not add an
updated mark; the first occupation of a known place has its own mark below.

### Surfacing conflicts

When a field conflicts, the user must know it exists and that it needs a choice:
present both values (the draft and incoming) and let the user pick. The merge is
per field, so non-conflicting fields stay merged while the user resolves the one
that conflicts. `threeWayMerge` classifies the current three values using the
table above. `resolveRowEdit` combines that classification with the baseline's
memory of unresolved conflicts to produce the effective field verdict.

A conflict already shown for a field remains until **Keep mine**, **Take theirs**
or a successful **Merge** while incoming differs from that field's accepted
baseline. Editing the draft through either value does not resolve it. If
incoming returns to baseline, clear the conflict without replacing the draft or
advancing baseline. This release adds no updated mark. Each field has its own
memory: releasing one leaves the others unresolved, and fields without a shown
conflict keep the automatic table above.

The effective verdict supplies `state.conflict`, the conflict notice's fields
and the save guards. `dirty` still compares draft with incoming: a draft equal
to incoming may be clean while its shown conflict still blocks Save and Enter.
Splicing text inside a conflicting field requires the explicit Merge choice
below.

### The row-edit session

Every edit modal, including creation in a known place, takes the core's
**row-edit session**,
`framework/frontend/core/src/conflict/rowEditSession.ts`, not a copy of another
modal's edit. The merge under it stays pure data in `rowEdit.ts` —
`openRowEdit`, `resolveRowEdit`, `keepMineRowEdit`, `takeTheirsRowEdit` — and
the session is the one place that drives it: the snapshot taken on open, the
live row, the step applied as it arrives, the choice at a conflict, the one
line of notice, the one verdict "can save", and the one door of the send. A
framework window takes its own factory beside its module —
`createHilosSettingEdit`, `createHilosChannelFieldEdit`,
`createHilosTwoFactorSettingEdit`, `createHilosOauthRedirectEdit`,
`createHilosOauthProviderFieldEdit`, `createHilosImpersonationScopeEdit`,
`createHilosUserRenameEdit`, `createHilosLegalSettingEdit` — holding what is
the window's own and the same in every view layer; a project window takes
`createHilosRowEdit` directly (the chat's bot window). Nobody assembles a
window from the pure merge functions: the linter refuses their value import in
the view layers and the demos (`import type` stays allowed), so the next rule
of an edit window is written once, not once per window.

**What the session holds.**

- **The live row** comes from a source. `hilosTableRowEditSource` is the row of
  a table window: `focusRow` on open (in place of `applyAndResolve`),
  `releaseFocus` on close, `focusedRow` to read, and the key of the row in
  focus checked against the key the window opened on, so another dialog taking
  the focus reads as the row gone. `hilosSignalRowEditSource` is a row a signal
  already carries — a card's own row, the person's own name. A table whose rows
  open an edit, delete, or confirmation dialog wires `sendFocus`; the rotation
  takeout and withdrawal dialogs use the same focus to follow their batch
  (HIL-1233). The server follows the focused row for the tab past the window —
  a search, a page turn, a move under the order — so the modal reads it
  wherever it went, and reads `undefined` only when the row is gone
  ([table-subscription.md](table-subscription.md), "A row an open dialog holds
  in focus"). A known place's carrier stays live even while the place has no
  record; do not report that initial absence as `undefined` from the source.
- **The form and the fields.** The session holds the window's form, and the
  window gives the projection: `fields(row)` from the live row, `form(row)` on
  open, `draft(form, row)` into the edited fields, `take(form, taken, row,
  live)` for a value the other side moved. A form richer than its fields — a
  setting's switch and text folding into one `overrideValue`, a channel's text
  and typed value — stays the window's; when the form is the fields, the
  projections default to the identity. A value hidden from a viewer of the
  admin view mode moves the snapshot and never lands in the form. The window
  says who holds the form: the session, from an `initial` form, or a signal the
  window keeps for more than the edit (`formSignal` — a form shared with a
  creation, a draft a flow hands out as its own).
- **The step** of the merge is applied by the session from `start()` to
  `dispose()`: for a field without a shown conflict, a change only on the other
  side lands in the form without a choice and the snapshot moves. Matching
  draft and incoming also move its accepted values. A remembered conflict does
  neither while incoming differs from its accepted baseline. The snapshot
  starts with the shown values, then holds the latest saved values accepted
  automatically or through **Keep mine** / **Take theirs** / **Merge**, so a
  second change compares against that, not against what the modal opened with.
  **Keep mine** advances each conflicting field's baseline to fresh incoming
  and preserves the current draft, even when it equals the old baseline.
  **Take theirs** accepts fresh incoming into both form and baseline and marks
  it refreshed. Each choice clears the resolved fields' conflict memory;
  saving remains separate. The window supplies projections; the view does not
  assemble its own merge.
  The same baseline holds optional `conflicts`, the unresolved keys already
  shown, unique and in snapshot field order; absent or empty means none.
  `resolveRowEdit` remains pure: it returns a `settle` step even for a change
  only to that memory, with `take: {}` and unchanged accepted values. An
  unchanged snapshot returns `settle: null`, so repeated reads do not loop.
  Computed state does not write memory; the existing `start()` subscription
  applies the step before the next draft publication. A new `open` starts with
  `openRowEdit` and no remembered conflicts.
  The optional `creating(live)` projection, false by default, reports whether
  the known place still has no record independently of those field values.
  On the first occupation, the session marks visible fields whose merged
  values match incoming as updated once, including unchanged prefills. It
  consumes that acceptance before applying the ordinary settle step; later
  changes use the advanced baseline and do not repeat the occupation mark.
- **The notice** is one line by precedence deleted › conflict › updated. The
  window gives the conflict's words (`notice.conflict`) and may give its own
  for deleted and updated; the defaults are `HILOS_ROW_EDIT_COPY`. "Updated
  just now" stays exactly while the form shows the value the other side put
  there — typing over it takes the note away, and closing the modal resets it;
  there is no timer. The modal's messages share **one line of room** under the
  fields, taken before there is anything to say (`HilosEditNotice`, per
  [styling-rules.md](styling-rules.md), "The room a live message takes").
- **Can save** is one verdict: the window is open, the carrier row is still
  there, no deletion or conflict blocks it, no save is in flight, and the input
  passes the window's check (`valid` — a name within its bounds, a required
  field filled). A valid creation in a still-empty known place may save even
  when the draft equals the shown baseline, including a prefill or a permitted
  empty name. Once the place is occupied, the draft must differ from the saved
  value. Permissions and domain restrictions still apply: a locale enabled in
  another tab does not become editable. The Save button and the form's submit
  — Enter — read the same verdict; deletion makes the button read "Deleted".
  The lock of the admin view mode stays in the markup (`ConflictActions`); the
  server refuses a viewer's send on its own. `saveAvailable` includes a valid
  still-empty place through `creating(live)`; `canSave` also excludes a save
  in flight. The window supplies this projection to the existing session.
- **One door of the send.** `save(send)` refuses when the verdict says so,
  closes a draft unchanged from an already saved value without a round-trip,
  and otherwise sends, is saving until the outcome, and closes on success —
  the reply of the tracked action for a window over a table. A valid creation
  in an empty place, as reported by `creating(live)`, is excluded from that
  unchanged-edit shortcut and sends even when the draft equals the baseline.
  `saveLanded(send, refusal)` is the same door for a row-backed operation whose
  project answers over the row and not over the action's reply: saving until
  the live fields read as the draft sent — Take theirs in the meantime rewrites
  the draft, not what is waited for — or until the refusal turns non-null. The
  outcome of a save whose window closed in the meantime moves nothing.
- **The page turn.** From `open()` to the close the session follows
  `hilosPageTurn` (`framework/frontend/core/src/routing/pageTurn.ts`): a page
  change closes the window, its own save in flight included, and that save's
  outcome belongs to the closed opening and moves nothing. The view writes no
  subscription of its own to the router, the person or the session
  ([rules-and-violations.md](rules-and-violations.md), section E).

**What stays with the window.** The markup; the tracked action
(`useTrackedAction`, `createHilosTrackedAction`), which draws the loading, the
refusal and the toasts, and whose runner the view hands to `save`; the words;
the check of the input; what the form forgets on close (a provider's secret).
The view mirrors the session's signals through its bridge (`useSignal`,
`hilosSignal` / `mirrorHilosSignal`), writes its inputs through `setForm` /
`patchForm`, and passes `state.dirty` to the modal's confirm-on-close. In Vue,
React, and Angular the window also passes the modal `busy` from the session's
`saving`, not from the busy of the tracked action, and disables its footer
Cancel with the same flag. The examples are
[`HilosSettingsPage` (Vue)](../../../framework/frontend/vue/src/admin/settings/HilosSettingsPage.vue)
and
[`HilosSettingsPage` (React)](../../../framework/frontend/react/src/admin/settings/HilosSettingsPage.tsx).
Angular's
[`HilosSettingsPage`](../../../framework/frontend/angular/src/admin/settings/HilosSettingsPage.ts)
mirrors `editor.saving` into `editSaving` for the modal and footer Cancel.

### The delete window

A delete confirmation is not an edit session: it has no draft and merges
nothing. It takes a machine of its own, `createHilosRowDelete` in
`framework/frontend/core/src/conflict/rowDelete.ts`, over the same source of
the live row as the row-edit session — `hilosTableRowEditSource`,
`hilosSignalRowEditSource`, or a source the window's module writes to the same
contract, `HilosRowEditSource`. What a deletion asks, what its window does when
the target goes away and who builds the window is
[rules-and-violations.md](rules-and-violations.md), section E; this is what the
machine holds.

- **The snapshot.** `open(key)` takes the fresh row from the source and keeps
  what `capture` makes of it as `target`: what the body names and what the
  action sends. The snapshot does not follow the live row. Nothing opens on a
  target the source does not give or that does not offer deletion (`offered`),
  while the source cannot be read (`ready`), or while the window's own deletion
  is in flight.
- **The watch.** From `start()` to `dispose()` the machine compares the live
  row with the snapshot. The target is gone when the source has no row, when
  another row stands under its key (`sameTarget`), or when it stopped offering
  deletion (`offered`). It changed when what the body named it by no longer
  stands (`unchanged`). Either verdict sets `notice` — the kind `deleted` or
  `conflict`, in the window's own `words` — and turns the red button off until
  the window closes; `deleted` replaces `conflict`, never the other way round.
  Without `unchanged` an edit of the target disables nothing, which is what a
  reset needs. While `ready` is false the machine judges nothing, and the red
  button is off without a notice unless the window's own deletion is in flight.
- **The send.** `submit(send, run)` sends the action for the snapshot, and only
  when `canSubmit` allows it. Until the outcome the window is `saving`: it holds
  its target through the echo of its own deletion, the red button keeps its look
  (`submitAvailable` stays true) and `close()` does nothing. The success closes
  the window; after a refusal it watches the target again. A reply of an earlier
  opening closes and changes nothing.
- **The page.** A turn of `hilosPageTurn`
  (`framework/frontend/core/src/routing/pageTurn.ts`) after the opening closes
  the window, and so does a new value of `page` — its own deletion in flight
  included, either way; the reply of that deletion moves nothing. The page
  scope is such a value, but it stays the same when
  the server moves the page to another address of its own (`page_moved`,
  [`PageSubscription.followMove`](../../../framework/frontend/core/src/subscription/PageSubscription.ts)),
  so the scope alone does not close the window there. The moderation rule delete
  puts the kind beside the scope in `page`; the language card disposes the
  window when its route's language changes — `dispose()` closes it even while
  its deletion is in flight.

**What stays with the window.** Its source, snapshot, checks, words and action;
and the whole markup, built by each view from `HilosModal`, `HilosEditNotice`,
`LoadingButton` and the error surface already used by its controller:
`HilosActionError` for a tracked action, or an existing `HilosFormError` where
the existing form is the error surface, as the Status cancellation form does.
The view takes the look of the red button from `submitAvailable`, and the
modal's `busy` and the footer Cancel from `saving`; on an admin page it checks
the lock of the view mode itself. It gives
each opening a tracked action of its own, so that a late refusal leaves no plate
in the next one, and hands that action `isCurrent`, so that the refusal of an
opening that is gone still reaches the person as a toast
([toasts.md](toasts.md)). The example is `HilosContactDelete`
([Vue](../../../framework/frontend/vue/src/admin/contacts/HilosContactDelete.vue),
[React](../../../framework/frontend/react/src/admin/contacts/HilosContactDelete.tsx),
[Angular](../../../framework/frontend/angular/src/admin/contacts/HilosContactDelete.ts))
over
[`createHilosContactDelete`](../../../framework/frontend/core/src/admin/contacts/hilosContactDelete.ts).

### Explicit Merge before Save

**Merge is opt-in per field.** A window supplies
`readonly merge?: RowEditMergers<T>` in its `HilosRowEditProjection` options.
The map names only fields where combining two edits makes sense; each optional
strategy takes that field's current baseline, draft and incoming and returns a
complete value or a refusal:

```ts
type RowEditMergeResult<V> =
  | { readonly merged: true; readonly value: V }
  | { readonly merged: false }

type RowEditMergers<T> = {
  readonly [K in keyof T]?: (
    baseline: T[K],
    draft: T[K],
    incoming: T[K],
  ) => RowEditMergeResult<T[K]>
}
```

Do not infer a strategy from `typeof value === 'string'` or enable it for every
field at once. Typed values — settings, channel fields, names — keep **Keep
mine / Take theirs**, even when their representation is a string.

The session exposes `readonly mergeable: ReadonlySignal<boolean>` and
`merge(): void`. The options' `merge` is the strategy map; the session's
`merge()` applies a choice. Offer one common Merge action only when **every
current conflicting field** has a strategy that returns a safe result. A missing strategy, an
overlap the strategy refuses, or a mixed conflict with an unmergeable typed
field hides Merge for the whole edit. There is no partial application.
`mergeable` is false while closed, gone, saving, or without a conflict.

Strategies must be pure: reading `mergeable` changes neither the baseline nor
the form. On click, `merge()` recomputes from the fresh baseline, draft and
incoming rather than applying a cached preview. If any current conflict
refuses, it writes nothing, including no change to conflict memory. The current
conflicts include remembered ones even when their draft equals baseline or
incoming. On success, it applies all merged fields in one step through the
ordinary `take` / `draft` projections, advances each resolved field's baseline
to its current **incoming**, clears its `refreshed` mark and removes its
remembered conflict. Other fields keep their ordinary settle behavior. A later
external change compares against this advanced snapshot. Hidden values move
the snapshot and never enter the form.

Merge sends no action and does not close the modal. The resolved conflicts
disappear, and the ordinary `canSave` verdict still governs both Save and
Enter. A separate Save sends the merged draft; its successful reply closes
the window through the existing save path.

For plain text, the core exports
[`mergeTextLines`](../../../framework/frontend/core/src/conflict/textLineMerge.ts)
with signature `mergeTextLines(baseline: string, draft: string, incoming: string):
TextLineMergeResult`, where `TextLineMergeResult = RowEditMergeResult<string>`.
It compares complete lines against their common baseline. Independent changes
to different lines combine; different changes to one original line, competing
insertions at one position, deletion against an edit of the same lines, and
ambiguous overlapping ranges refuse the whole result. Identical changes apply
once. The helper preserves blank lines, LF / CRLF separators and the presence
or absence of a final newline; it performs no global trim.

The working Merge example is the Vue chat's
[`AdminBots.vue`](../../../demo/chat/frontend/src/views/AdminBots/AdminBots.vue)
edit window. Only `description` and `personality` opt into line merging; a
conflict in `name`, `style`, `topics` or `active` leaves only Keep mine / Take
theirs. Its nullable adapter compares `null` as empty text, then applies the
form's existing trim-and-null normalization to the successful result.
`inputOf` and the `sendBotUpdate` payload keep their existing format. The view
mirrors `editor.mergeable` through `useSignal`, passes it to `ConflictActions`
and calls `editor.merge()` on Merge. Add shares the form but creates a new
entity with no baseline, so it offers no conflict Merge. The settings factories
and Vue / React / Angular settings pages above remain examples of typed fields
without Merge.

### Checkpoints and own-save rebase

`checkpoint()` returns detached row-edit data only for an open, cloneable edit:
its baseline (saved values, refreshed-field marks and optional unresolved
`conflicts`), the shown form, and whether a known place still awaits its first
occupation. It copies the conflict keys along with the other baseline data.
It carries no live row, source, pending save or permission to call a later echo
one's own.

`restore(checkpoint, saved?)` is for a caller that has already validated its
serialized shape. Open a new edit on a fresh, present source first; then restore
the checkpoint against that live row. The session also checks that optional
`conflicts` is an array of string keys belonging to its baseline before changing
the active edit. It never opens a window or sends an action, refuses while
closed or not yet opened, and a refusal leaves the current edit unchanged.
Restore retains a shown conflict even if the restored draft equals baseline or
fresh incoming; if fresh incoming has returned to baseline, it clears that
field's memory without changing draft or accepted values. If the caller has
separately confirmed an own save, `saved` can advance the restored baseline
before the first live merge. Take a new checkpoint after a successful restore;
restored or JSON-decoded data does not itself grant own-save rebase permission.

`rebaseAfterSave(saved, checkpoint, publish?)` is a one-use operation for an
own save confirmed by the caller's live correlation. It accepts only a
checkpoint issued by the current opening, advances the baseline to the saved
values without rewinding a later live value already accepted, and preserves the
form as it stands, including a newer draft. Both this path and
`restore(checkpoint, saved)` carry remembered conflicts only for fields whose
live value differs from the resulting accepted baseline. An accepted own echo
does not remain a conflict; a still-unresolved later foreign value does. The
optional `publish` callback synchronously delivers the trusted own echo before
the regular merge can take it as an external change. It belongs to the live
caller; never serialize or restore a callback or the permission to rebase.
Closing, reopening or restoring invalidates prior checkpoint permissions, and
a late outcome cannot move a different opening. Ordinary `save`, `saveLanded`
and conflict handling remain window-bound.

## The standard own-name window is session-held

The framework's standard profile name binding in
[`profileRename.ts`](../../../framework/frontend/core/src/profile/profileRename.ts)
uses the session holder's complete `hilos_profile_name_state`. Unknown state is
not idle; a known `change: null` is. The submitted operation and its checking,
applying or terminal outcome live independently of the dialog. Closing hides
the dialog and writes `open: false`; it does not cancel accepted work. Incoming
state never opens the dialog by itself.

Each tab stores only its own presentation intent in
[`profileRenameMemory.ts`](../../../framework/frontend/core/src/profile/profileRenameMemory.ts),
through `browserStorage` under `hilos.profile.rename.window` and the registered
session `browserValue` labeled `Name change window`: owner id, open flag, step,
draft, edit checkpoint and request id. The strict versioned shape is untrusted
tab data; it does not store a server phase, refusal, permission or step-up
proof. Its strict checkpoint baseline permits optional `conflicts` containing
only `name`, so unresolved name conflicts survive storage without admitting
other fields. Explicit close writes `open: false`, and so does the tab leaving
the page — a `'leave'` turn of `hilosPageTurn`: the window closes for good, and
coming back to the page does not reopen it. A dispose keeps the intent the tab
last wrote, and a refresh turns no page, so F5 restores an open window. This is
one of the two windows that depart from "A page change closes any open window"
([rules-and-violations.md](rules-and-violations.md), section E). After
authoritative handshake and name state, the same tab and person may restore
its open checkpoint without sending again. A new tab has
no checkpoint to open. Sign-out, an identity change and browser value erase
clear the tab data; inaccessible or invalid storage leaves the live window
usable.

The restored edit merges against a fresh live name. A tab may rebase a result
only when its local attempt correlation matches that operation. An already
open dirty tab that merely observes another tab's session attempt keeps the
ordinary `Changed elsewhere` conflict. If the locally submitted name succeeds
while the person has typed a newer draft, success advances the baseline without
discarding that text; it closes the window only if the same submission is still
open and unchanged. Explicitly closed windows stay closed. Manual open shows
the current attempt or refusal, or the current live name when the session is
ready. A refusal of a send the session has not yet accepted also reaches the
person as a toast when it arrives while the window is closed, and the next
opening still restores it with the draft; after the page disposed the flow,
such a refusal is a toast as long as the session has not recorded the attempt.

All three SDKs keep the name field editable during pending work and gate both
Save and Enter with the same operation verdict. They show `Checking your
name…` only in the checking phase, in a stable `role="status"`,
`aria-live="polite"` slot; an invisible twin keeps the space when it is idle,
and the spinner is hidden from assistive technology. Applying remains pending
without being called a moderation check. These rules apply to the standard
own-name flow; other edit windows keep the modal lock and their dispose-bound
save semantics above.

## Save is authoritative-backend, not Apply

A normal modal save is **submit → loading → backend echo**, not the tables'
pending / Apply mechanism (Apply is tables-only — see
[table-subscription.md](table-subscription.md)). The save emits an action;
frontend state changes only when the backend echoes it
([core-and-connection.md](core-and-connection.md)). Validation is backend-only:
field errors return via the action's `::fail`
([rules-and-violations.md](rules-and-violations.md)). On a successful echo the
store updates and the modal closes. The standard own-name flow uses its
session-held state and owner reply instead of `saveLanded`; its narrow lifetime
exception is described above.

### From Add to Save in a known place

Choose add or update from the place's current occupancy. If another tab fills
the place, the primary action changes from **Add** to **Save**; keep the title
the modal opened with, and let the notice explain the event and its merge
outcome. For a field without a shown conflict, if the arriving record matches
the draft, show the first-occupation update notice without a choice, even when
the value also matches the opening prefill; there is nothing to save. A shown
conflict keeps the per-field resolution rules above and blocks saving while
unresolved. Existing permissions and domain prohibitions still hold.

An "already exists" refusal protects the instant race between sending add and
the backend writing the record. Keep the modal live and retain the input; let
incoming arrive through the same source and produce the same merge outcome as
any other concurrent creation. Do not blindly retry the save. Success comes
from the backend's answer, not from seeing the place become occupied. For a
new entity addressed by an entered key or a server-assigned id, the collision
remains a refusal; it does not turn the dialog into an edit of another entity.

## Entity deleted while the modal is open

If the edited entity is deleted while its modal is open, the modal **stays
open**, save is **blocked**, and the primary button reads **"Deleted"**. The
user's draft stays visible and **extractable** so unsaved input can be copied out
— it is never silently discarded.

The deleted verdict takes precedence over remembered conflicts; while the row
is gone, the window offers no conflict resolution.

For a user-requested close, show the standard unsaved-changes confirmation when
any projected draft field is not `Object.is`-equal to its value in the last
accepted snapshot (`baseline.values`). If every field matches, close immediately.

This includes a value removed from a known place while it is being edited, even
if its carrier row survives. Do not turn deletion under an open edit back into
creation. A place that was empty on open is a different case; deletion of its
carrier row still blocks saving.

## Live editing indicators

A live "User X is editing" or "User X changed field A" indicator is supported
(the entity is already live-subscribed for the merge). It is presentational and
optional, not part of the merge decision.

## Backend contract surface (the gate)

The model keeps the backend small, and the change passes the Contract approval
gate in [agents.md](../../../agents.md):

- each entity carries a **version** for optimistic concurrency — there is **no**
  per-field change-metadata on the wire (the three-way merge lives in the modal,
  not on the entity);
- the edited entity stays **live-subscribed** while its modal is open, so
  `incoming` is delivered — for a row of a table window that is the focus the
  modal takes on it, and the server's following of that row past the window
  ([table-subscription.md](table-subscription.md), "A row an open dialog holds
  in focus").
