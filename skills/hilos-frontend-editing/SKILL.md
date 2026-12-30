---
name: hilos-frontend-editing
description: Implement or change a frontend edit form, a modal for a mutation with a parameter, or a delete button and its confirmation modal. Use when adding, porting, or reviewing edit/rename/update forms, known-place creation observed through a live carrier row, new-entity creation, or run-with-an-option dialogs in Vue/React/Angular, deciding inline vs modal, or wiring the draft, merge, and save lifecycle. Use it too when a window, dialog or menu sends an action and may be closed or reopened before the reply, when building any window, even one that only shows something, or deciding what closes it as the page under it changes — a leave, a sign-in, a sign-out, a replaced session — or when adding or reviewing a delete or remove button — where it stands and the confirmation modal it opens.
---

# Hilos Frontend Data Editing

Use this skill whenever you implement, change, port, or review a frontend surface
that edits and saves entity data, or asks for the parameter of any other
mutation — a creation, a run with an option. Start with `agents.md`, then read
the canonical rules below. Every edit surface is a modal — never an inline form
— and so is any mutation that takes a parameter. A deletion is not an edit
surface: it is a button on the row or the overview — a trash unless the
surface's approved mockup draws another face — with a confirmation modal of
its own (section E).

## Read First

- What an edit does to a live table — a value applies at once, only a move or a
  removal waits behind Apply, plus own-change correlation:
  `docs/agents/frontend/table-subscription.md`
- Mutations and modals — which opening a late reply belongs to, and deletion:
  where the delete button stands and the confirmation modal it opens (rule
  catalog, section E): `docs/agents/frontend/rules-and-violations.md`
- The modal edit session and three-way merge (canonical), starting with
  "Creation in a known place": `docs/agents/frontend/conflict-resolution.md`
- The row-edit session for edits and creation in a known place, and the window
  factories beside the framework modules: `framework/frontend/core/src/conflict/rowEditSession.ts`
  (`conflict-resolution.md`, "The row-edit session"); the merge under it,
  `rowEdit.ts`, is never assembled by a view
- The delete window's machine, over the same source of the live row:
  `framework/frontend/core/src/conflict/rowDelete.ts`
  (`conflict-resolution.md`, "The delete window")
- What closes an open window when the page under it changes, and the windows that
  depart from it (rule catalog, section E, "A page change closes any open
  window"): `docs/agents/frontend/rules-and-violations.md`; the code that holds
  it is the counter `hilosPageTurn`
  (`framework/frontend/core/src/routing/pageTurn.ts`) and `HilosModal`, whose
  `closeOnPageTurn` refuses a reason
- The `HilosModal` primitive and per-framework view adapters: `docs/agents/frontend/multiframework-core.md` (component: `framework/frontend/{vue,react,angular}/src/HilosModal.*`)
- Where the edit view and its files live: `docs/agents/frontend/page-module-structure.md`
- Row-payload key ownership — the constant a field is read and rendered by:
  `docs/agents/code-style/wire-key-ownership.md`
- An edit dialog on an admin page in the admin view mode — Cancel stays, Save
  gives way to the view-mode mark: `docs/agents/architecture/admin-view-mode.md`
- How the edit view itself must look: `$hilos-code-style-typescript` (and its
  `-vue` / `-react` / `-angular` wrapper)

## Workflow

1. Put every edit session in a modal: mount `HilosModal` (the agnostic SDK
   primitive) or a project descendant; the parent view owns the form fields
   inside it. Never reveal an inline `<form>` in the page. The parameter of a
   creation or of a run with an option is asked in the same kind of dialog —
   the page keeps no strip of its own for it.
2. Classify the dialog using "Creation in a known place" in
   `docs/agents/frontend/conflict-resolution.md`. An edit or creation in a
   place addressed on open and observed through a live carrier row takes the
   core row-edit session — the window's factory in `@hilos/core` for a framework
   window, `createHilosRowEdit` for a project window. Never assemble one from
   `openRowEdit` / `resolveRowEdit` in a view (the linter refuses the import).
   A new entity by an entered key or server-assigned id, or a run with an option,
   stays a modal without this merge; a key collision stays a server refusal.
3. For edits and creation in a known place, use the session's per-field merge
   and baseline advancement from `start()` to `dispose()`. The initial snapshot
   is what the form showed, including empty fields and prefills; occupancy
   independently chooses add or update. Follow the canonical outcomes, with
   Keep mine / Take theirs through `ConflictActions` for different changes to
   the same field. Keep the opening title when Add becomes Save; the notice
   explains the event. An "already exists" race keeps the draft and live source
   for the same merge, without a blind retry.
4. Save is `submit → loading → backend echo`, not the tables' Apply. The view
   uses one verdict for the button and Enter. For a row-edit session, bind
   `canSave` and hand both to `save(run)` with the kit's tracked runner; the
   session closes on success. A valid creation in an empty known place can
   save unchanged shown values; after occupation, ordinary saved-value
   difference, conflict, permission and domain checks apply. Validation is
   backend-only; field errors return on the action's `::fail`.
5. If the edited object or its carrier row disappears, keep the modal open,
   block save, set the primary button to "Deleted", and keep the draft
   extractable. Removing a value under an open edit does not return it to
   creation; an initially empty known place is not a deleted row.
6. Keep deletion out of the edit modal. Put the delete button on the row of the
   table or on the entity's overview, and have it open a confirmation modal.
   Deleting without that modal is the owner's decision with its trace beside
   the button, not yours to make (section E). Build the window on
   `createHilosRowDelete` from `@hilos/core/base`: a framework window through
   its own factory beside its module, a project window on it directly. Give it
   the source of the live row, the snapshot of what the body names, the checks
   and the words; leave `unchanged` out for a reset, whose body follows the live
   value. The machine keeps the window open with the button disabled and a
   notice when the target is deleted or replaced, or edited in what the body
   named, and holds the target through the echo of the window's own deletion —
   do not write that watch by hand. There is no common component: each view
   builds the markup from `HilosModal`, `HilosEditNotice`, `LoadingButton` and
   `HilosActionError` (`conflict-resolution.md`, "The delete window"; worked
   example `HilosContactDelete` over `createHilosContactDelete`).
7. When porting the edit view — or the dialog of any mutation with a
   parameter, or a deletion's confirmation — to another framework, re-check it
   against section E and `conflict-resolution.md`; do not copy an inline form
   forward.

## Hard Rules

- An edit's echo is gated behind Apply for every tab but the one that made it. Do
  not work around the gate: mark the edited row before dispatching
  (`expectOwnChange`) so the initiator applies its own change, and leave everyone
  else gated.

- Edit only in a modal, and ask for the parameter of any other mutation in one
  too — a creation, a run with an option; inline forms are forbidden. Use
  `HilosModal` or a descendant — the parent owns the form. A mutation that
  takes no parameter and takes nothing away — a per-row toggle — needs no
  dialog of its own; a deletion does need one.
- A deletion is a button on the row or on the entity's overview, not a button
  inside the edit modal, and it opens a confirmation modal before anything is
  deleted. Its face is a trash; another face comes only with the surface's
  approved mockup handed in with the task, never by your choice. Deleting
  without that modal is the owner's decision, not the implementer's
  (`docs/agents/frontend/rules-and-violations.md`, section E).
- A deletion's target deleted, replaced, or edited elsewhere in what its body
  named while its confirmation is open: keep the modal open, the confirm button
  disabled until the modal is reopened, and a notice saying why; delete nothing
  in its place. An edit does not disable a reset. The echo of the modal's own
  deletion is none of these: hold the target and close on the server's success
  only. Take all of it from `createHilosRowDelete`, never from a watch of the
  window's own (`docs/agents/frontend/rules-and-violations.md`, section E).
- Edits and creation in a known live place take the core row-edit session for
  the modal's baseline / draft / incoming merge; a view that assembles the
  merge itself is a gross violation, and the linter refuses the import. New
  entities by entered key or server-assigned id, and runs with a parameter,
  have no such merge.
- Record existence is independent of value truthiness. The shown values start
  the baseline, which the session advances; follow the canonical outcomes for
  empty values, prefills and concurrent creation.
- Save commits only on the backend echo — never optimistic, never the tables'
  Apply path.
- A page change closes any open window — the tab leaves the page, another person
  or another session stands behind it, what the page shows passes to another
  owner — without "Discard changes?" and with its own action in flight.
  `HilosModal` and the two core sessions hold it through `hilosPageTurn`: write
  no subscription of your own to the router, the person or the session; only a
  change of the content's owner is the page's to watch
  (`docs/agents/frontend/rules-and-violations.md`, section E).
- A reply belongs to the opening that sent it: a late success or refusal of an
  earlier opening closes nothing, navigates nowhere and leaves no plate or busy
  mark in the current one, while the refusal still reaches the person as a toast
  — except the refusal of an attempt the person's own Cancel has already
  ended, which is shown nowhere
  (`docs/agents/frontend/rules-and-violations.md`, section E).
- Save and Enter share the verdict. An unchanged valid creation in an empty
  known place may save; an equal already saved value may not. Conflicts, required
  inputs, permissions, domain restrictions and a save in flight still gate it
  (`docs/agents/frontend/rules-and-violations.md`, section E).
- Entity or value deleted mid-edit: keep the modal open and the draft
  extractable, with saving blocked; do not return it to creation.

## Contract Gate

Keeping the edited entity live-subscribed while its modal is open, and the
entity's `version` field for optimistic concurrency, are backend contract
surfaces. Pass the Contract approval gate in `agents.md` before changing them.
