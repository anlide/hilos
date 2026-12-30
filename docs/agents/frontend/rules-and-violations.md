# Rules and Violations

The cross-cutting rules every Hilos frontend obeys, plus the catalog of "gross
Hilos violation" patterns. An AI agent building or reviewing frontend code
applies these across every surface; each rule points to the topic document that
elaborates its mechanism.

A **gross Hilos violation** is a pattern the framework treats as categorically
wrong — it breaks an architectural guarantee and must be fixed, not justified.
Such patterns are marked below. The reason for investing in this many rules is
in [ai-first-premise.md](ai-first-premise.md).

Topic documents are referenced by filename; several are still being authored.

## A. Foundational model

- **Authoritative backend — no optimistic updates.** Every user action emits
  (1) an immediate loading or blocked UI state and (2) a signal to the backend;
  frontend state mutates *only* on a backend signal — never optimistically, not
  even for the user's own edits. The backend is the single source of truth for
  every state transition. See [core-and-connection.md](core-and-connection.md).
- **Three orthogonal state machines.** Connection (transport), authentication
  (identity per session), and authorization (permission per resource) are
  separate and fail independently. An authorization denial is localized ("no
  access" on that page or action), never a disconnect or a logout. See
  [core-and-connection.md](core-and-connection.md).
- **All validation is backend-only.** The form submits, the backend judges,
  field errors return via the action's `::fail`. Deciding valid/invalid or
  gating submission with frontend logic is a **gross violation** — it duplicates
  backend logic and diverges. Non-deciding hints (required markers, format
  examples, counters, helper text) are allowed. See [core-and-connection.md](core-and-connection.md).
- **Hiding ≠ securing.** Hiding a control client-side is UX only, never
  protection. Every action and page is authorized server-side, and a declared
  authorizer is *mandatory*: the framework refuses to dispatch an action or
  honor a subscribe with no authorizer attached, and "public" must be declared
  explicitly — never a silent default. See [core-and-connection.md](core-and-connection.md) and
  [wire-protocol.md](wire-protocol.md).
- **No role-gated rendering before identity resolves.** Do not paint
  role-dependent chrome until the role (guest / user / admin / …) is known; then
  render immediately. Public pages render immediately regardless. See
  [core-and-connection.md](core-and-connection.md).

## B. Wire protocol and connection

- **Cookie = auth credential only.** The session credential rides an
  `httpOnly + Secure + SameSite` cookie set by the server; app code cannot read
  it and must never try. Any *non-auth* use of a cookie is a **gross
  violation**. Secrets never go in localStorage (it cannot be made httpOnly);
  non-secret UI state may. The source of truth is a server-side session in
  Hilos's own store, not PHP `$_SESSION`. See [wire-protocol.md](wire-protocol.md).
- **A value left in this browser is declared where it is written.** Anything the
  frontend puts in session storage, local storage or a cookie carries a
  `browserValue({ store, key, label })` declaration in the same module, beside the
  key it names. The core collects the framework's declarations and a project hands
  in its own; the erase on `/privacy` sweeps that list, which is only better than a
  hand-written one if a declaration cannot be left out. Writing without declaring
  is a **violation**. Checked automatically: `BROWSER-VALUE-DECLARED`, see
  [automated-checks.md](../code-style/automated-checks.md). See
  [core-and-connection.md](core-and-connection.md).
- **Connection identity is a server-assigned connId.** The per-connection id is
  minted server-side at accept time and held in a `connId ↔ socket` map; the
  client never sends a connection id. An incoming frame's connection is
  determined by the socket it arrived on. `Sec-WebSocket-Accept` is a transport
  artifact only — never an app-level routing or identity token, never placed in
  a client-readable payload, never trusted back from the client. See
  [wire-protocol.md](wire-protocol.md).
- **All signal parsing goes through a discriminated union.** One canonical,
  runtime-validated parse boundary; narrow by the `type` / `dataType` tag with
  compile-time exhaustiveness. Ad-hoc shape-sniffing (`typeof`, `'x' in msg`) to
  identify a message is a **gross violation**. Narrowing is layered: envelope →
  category → concrete typed signal. See [wire-protocol.md](wire-protocol.md).
- **Action lifecycle: deferred loading → personal reply → timeout.** Show
  loading deferred ~0.3s (fast operations never flash a spinner); wait for that
  action's own `::success` / `::fail`, correlated by a client-minted `requestId`
  the backend echoes; treat a ~30s timeout as the third outcome. A timeout
  releases the UI but keeps the orphan recorded so a late reply can reconcile —
  never silently dropped (a late reply surfaces as a toast). See
  [wire-protocol.md](wire-protocol.md).
- **Subscription model.** Changing the current page's params uses
  `page_update_subscription`; tearing down and re-subscribing to change them is
  a **violation**. Cross-page navigation is a single atomic re-subscribe that
  replaces the current page sub (page is 0..1) — not a separate unsubscribe plus
  subscribe. Every page signal carries its page key so the normalizer drops
  signals for a page the client has left. Group subscriptions are 0..N and
  survive navigation. See [wire-protocol.md](wire-protocol.md).
- **One subscription answers everything the page renders.** The reply to a page
  subscription is a single `page_response` frame carrying everything that page
  needs for its first render. A second client→server action sent to fetch
  missing data, a companion signal the client additionally waits for, or a
  standalone catalog request used to draw the page is a **violation**; the data
  is assembled on the backend in that page's `buildPagePayload()` /
  `onSubscribeBeforeResponse()`. Lazily opened modals, a scrolled-to table window, and
  downloaded files are outside the rule; a table's *first* window is not. See
  [signals/subscriptions.md](../signals/subscriptions.md).
- **Auth seam: framework machinery, project credential.** The framework owns
  cookie mechanics, the session store, revocation, GC, the handshake protocol,
  and a default username/password login. The project plugs in a credential
  verifier (`HilosAuthProvider::verify`) and may override the login flow. See
  [wire-protocol.md](wire-protocol.md).
- **Client build-version check forces refresh.** A build timestamp in `.env`
  rides the handshake; the SPA compares it on every connect/reconnect and forces
  a refresh on mismatch. With a modal open, prefer a "Refresh & keep my draft"
  path (persist the modal descriptor and draft to localStorage, refresh,
  rehydrate) over yanking the refresh out from under an active edit. See
  [wire-protocol.md](wire-protocol.md).
- **File upload only via the WS `frame_binary` channel.** Uploading files
  through any other channel (HTTP multipart, etc.) is a **gross violation**. See
  [wire-protocol.md](wire-protocol.md).

## C. Data model and stores

- **Never dilute the browser payload.** One normalizer boundary is the only code
  allowed to touch the raw backend payload; everything downstream reads typed
  selectors. Reshaping, flattening, or spreading the raw payload into ad-hoc
  local state is a **gross violation**. See [data-model.md](data-model.md).
- **Non-entity stores hold entity references, never copies; one entity per
  `(entityType, id)` per scope.** This invariant is what makes more than one
  table per page safe — an update fans out to all references consistently. See
  [data-model.md](data-model.md).
- **Three keys, never conflated.** `rowKey` (a row's identity within a table,
  not a DB id), `sourceKey` (a fragment-slot alias composing a row), and
  `entityType` (an entity's canonical type) are distinct. A table row is a
  composition of source slots, not one DB row. The entity key is
  `(entityType, id)`. See [data-model.md](data-model.md).
- **No fake tables.** Wrapping non-table data (page scalars, an option set, a
  single value) into a one-row / one-column "table" because `tables` is a
  convenient channel is a **gross violation**. Table data goes to tables, page
  data to the page-data block, an ordered collection to the list primitive. See
  [data-model.md](data-model.md).
- **Cataloged tables are catalog-bound — no free add.** A table whose key set is
  fixed by a PHP catalog (an array of constants, e.g. the settings catalog) offers
  only add-by-key (set an override on an existing cataloged key, from its row),
  edit-by-key, and edit/delete of an orphan — not a free "create a new record"
  control that mints an arbitrary key (which could only become an orphan). The add
  action rejects a non-cataloged key server-side; it does not merely hide the
  control. Exception: a project that explicitly asks for free creation. See
  [data-model.md](data-model.md).
- **Entity-store upsert is a field-merge; absence ≠ null.** A field present in a
  payload overwrites; a field absent is left untouched; an explicit clear is an
  explicit `null`. Safe because each data chunk has one authoritative source.
  Avoid designing subscriptions that deliver divergent field-sets for the same
  `(entityType, id)` (a recommendation, not a hard rule). See [data-model.md](data-model.md).
- **A list is a first-class primitive, distinct from a table.** A list is a
  light ordered collection (entity refs or simple items) with no pending/Apply —
  for catalogs, option sets, menus. An append-stream (chat log: last-N, live
  tail, load-older-upward) is its live variant. Tables stay the heavy primitive.
  A list is delivered incrementally — create appends, update replaces in place,
  delete drops — and its entity-bearing slots are references, so an entity
  update is never re-streamed per list. See [data-model.md](data-model.md) and
  [table-subscription.md](table-subscription.md).
- **Keep the frontend slot→type map in sync with the backend source.** The
  `sourceKey → entityType` override that types entity slots (in entity sections
  and in list items alike) is frontend config, not emitted on the wire. When you
  add or change it, **read the matching backend browser source** and confirm the
  same slot keys and entity types — a stale map silently mis-types a slot and the
  normalizer cannot catch it (the wire slot is opaque). A backend source-shape
  change is a trigger to re-verify every frontend map that reads it. See
  [data-model.md](data-model.md).
- **Ephemeral signals are their own class.** Presence and "typing…" live only in
  a TTL-based, read-only ephemeral slice — never the entity store, never
  pending/Apply. They auto-expire on heartbeat and are dropped and re-derived on
  reconnect (no stale banner). See [data-model.md](data-model.md).

## D. Tables

- **Table↔page is 1:1; a page may host many tables; N:M is not provided.** Reuse
  "the same" table on another page by making a second table from a shared config
  template — not a binding that spans pages. See [table-subscription.md](table-subscription.md).
- **The viewport changes only by explicit user action.** Filter, sort,
  paginate, or navigate change the viewport; applying pending changes never moves
  it (no auto-jump, no backfill). Conversely, any explicit viewport change is
  authoritative — the snapshot it brings already carries what was waiting, so the
  pending queue is emptied rather than replayed. Anchor the window by its **sort
  key**, not a raw offset: a key says where the window is, an offset only how far
  in. A change to a value inside a shown row applies at once; only a move and a
  removal wait behind Apply. See
  [table-subscription.md](table-subscription.md).
- **Search is a table filter, not a framework feature.** There is no
  framework-level page search or command palette; the only framework search is a
  filter inside a table, taking the same path as any other viewport change. See
  [table-subscription.md](table-subscription.md).
- **A sort order is declared, not composed.** A table lists the composite orders
  it supports, and under every one of them lies an index; a reader picks from
  the list and cannot assemble an arbitrary pair of columns. See
  [table-sort-orders.md](table-sort-orders.md).

## E. Mutations and modals

- **Ask in a modal, never on the page.** Any mutation that takes a
  parameter asks for it in a modal: an edit of an entity, and equally a
  creation or a run that carries an option. Inline forms are forbidden.
  A mutation that takes no parameter and takes nothing away — a per-row
  toggle — needs no dialog of its own; a deletion does need one (the next
  rule). See [conflict-resolution.md](conflict-resolution.md).
- **A deletion asks first, from its row or its overview.** A deletion is a
  press after which something the person saved, or something saved for them,
  is gone: a row, a cart line, a binding such as an applied voucher, a file, a
  photo, an account. The line is drawn by what the press takes away, not by
  the word on the button: taking a person off the maintenance circle,
  resetting a service key to its environment value and unbinding a device are
  deletions too — a saved binding or a saved value is gone. Switching
  something off with a toggle, closing, signing out — of this tab, of another
  session or of every other one — and clearing a filter are not deletions; a
  press that is not one may still ask, and that stays its feature's decision.
  Whatever its face, the delete button stands on the row of the table, or on
  the entity's overview — not inside the entity's edit modal — and it opens a
  confirmation modal, a `HilosModal`: the title names the action, the body
  names what will be gone, and the footer carries Cancel (`btn-secondary`,
  through `requestClose`) and a red confirm button (`LoadingButton`,
  `btn-danger`) that stays busy while the server answers. The modal closes on
  the server's success only, never optimistically; a refusal is shown in its
  body in the server's words — by `HilosActionError`, or by the
  `HilosFormError` it is built on — and the modal stays open
  ([wire-protocol.md](wire-protocol.md)). A deleted
  row leaves its table by the ordinary removal model and Apply
  ([table-subscription.md](table-subscription.md)), not by the modal's hand.
  The button's face is a trash. Another face — the arrow that resets a service
  key, the word Remove that unbinds a device — comes only with the approved
  mockup of that surface handed in with the task; the implementer does not
  choose it. A deletion without the modal is the owner's decision, not the
  implementer's. Its trace stands in the code beside the button — one comment
  line with the ticket key and the date of the decision — and as a sentence
  in the doc or README of that surface, worded as the docs already word such
  a trace: `the owner's decision of <date>`. The worked example is the
  moderation rule delete: the trash on a row of
  `HilosModerationKindRulesPage` opens `HilosModerationRuleDelete`, in all
  three frameworks, with its words in `@hilos/core`
  (`HILOS_MODERATION_RULE_DELETE_COPY`); on an overview, the trash on the
  language card (`HilosI18nLanguagePage`, in all three frameworks). How
  the modal keeps its row while it is open:
  [A row an open dialog holds in focus](table-subscription.md#a-row-an-open-dialog-holds-in-focus).
- **A deletion's target goes away while its confirmation is open.** The shared
  implementation is `createHilosRowDelete` (`@hilos/core/base`).
  It covers Status subscriber removal and work cancellation, maintenance-circle
  removal, user lifecycle confirmations, single-backup deletion, and chat/shop
  bot, category, warehouse, cart-line and voucher confirmations. It also covers
  profile and privacy confirmations for account deletion, sign-in method and
  device removal, two-step verification actions, clearing this browser and
  profile photo removal.
  Settings uses it for orphan deletion and value resets, OAuth for provider
  field resets,
  Communications for channel field and email frame resets, and Integrations
  for service key resets. The six confirmation actions tracked separately
  in P-1885 are covered here: `HilosStatusIncidentModal` Do not publish and
  Publish the outage now; `HilosUserSessionsPage` End session and End all
  sessions; `HilosProfileSessions` End session and Sign out everywhere else.
  When another tab deletes the target, or another row now stands under its key,
  the modal stays open: the red button is disabled, a calm notice says that the
  target is gone, Cancel stays live, no deletion is sent for the row that
  replaced it, and the modal does not close by itself — the click the person
  was about to make would fall through to the page under it.
  When the target is edited in place and what the body named it by on open —
  its name, its text — has changed, the button is disabled the same way, and
  the notice says that the target changed and asks to close the window and
  confirm again: the person was confirming the thing the body named.
  That case alone has an exception, a reset — the arrow that drops a saved
  value: it confirms where the field returns to, not what it erases, so its
  body follows the live value and an edit does not disable its button.
  "Gone" outranks "changed" when both happened. Once a
  `deleted` or `conflict` notice is set, its button stays disabled until the
  modal is closed and opened again, even when the target comes back. A
  temporarily unreadable source (`ready` is false) or a separate, temporary
  availability check can turn the button off without setting that notice; the
  button can become available again when that condition clears. A target that
  stops satisfying the machine's `offered` check is instead `deleted`.
  While the modal's own deletion is in flight, it holds the target it opened
  with: the echo of that deletion arrives before the action's `::success`, and
  the modal neither reports it as a deletion made elsewhere nor closes on it;
  only the success closes the modal, and after a refusal it watches the target
  again.
  The notice is `HilosEditNotice`, of the kind `deleted` when the target is
  gone and `conflict` when it changed, in room held from the opening as in an
  edit modal; its words are the window's own, because what is gone differs — a
  contact no longer exists, a person is off the circle, a key is already reset
  — and the refusal plate of the previous rule carries only the server's words.
  The rule is about the window: it asks for no new check on the server, and an
  action that already sends the value it expects — an `expected…` field such as
  `expectedRule`, `expectedName` or `expectedAfterSource` — keeps sending it.
  A new delete window uses the machine and writes no watch over its target by
  hand: a framework window goes through a factory of its own beside its module,
  a project window takes the machine directly.
  The machine is shared, the look is not: there is no common
  component of a delete window. What the machine takes and what stays with the
  view:
  [The delete window](conflict-resolution.md#the-delete-window). The worked
  example of this rule is the contact delete: `HilosContactDelete` in all three
  frameworks, over `createHilosContactDelete` in `@hilos/core`, with its words
  in `HILOS_CONTACT_DELETE_COPY` (`deleted`, `changed`).
- **The modal owns a baseline / draft / incoming 3-way merge.** On open, freeze
  a snapshot of the shown values and clone it into an editable draft. This
  applies to edits and to creation in a place already addressed by the opening
  button and observed through a live carrier row. Keep that source subscribed;
  the core row-edit session merges per field, advances the baseline and surfaces
  conflicts. Occupancy chooses add or update independently of the shown values.
  A new entity addressed by an entered key or server-assigned id has no such
  merge; a key collision remains a server refusal. Pages outside the modal
  always show committed data; uncommitted drafts never smear onto the shared
  entity. Deviating from this modal-owned merge is a **gross violation**. See
  [Creation in a known place](conflict-resolution.md#creation-in-a-known-place).
- **Entity deleted while its edit modal is open.** The modal stays open, save is
  blocked, the primary button reads "Deleted", and the user's draft stays
  visible and extractable — never silently discarded. Removing the value under
  an open edit does not return it to creation; an initially empty known place
  is not a deletion. See
  [conflict-resolution.md](conflict-resolution.md).
- **Save is unavailable while there is nothing to save.** This holds for any
  button that saves what a form holds — an edit modal, a settings form, an add
  dialog. Nothing to save is an edit whose draft equals what is saved (for a
  modal over a live row, the helper's `dirty` — see
  [conflict-resolution.md](conflict-resolution.md)), an add whose required
  field is still empty, and a save that is already in flight. A valid creation
  in a still-empty known place may save its shown initial value, including a
  prefill or an allowed empty name. Once occupied, an equal saved value leaves
  nothing to save; unresolved conflicts, permissions and domain prohibitions
  still block saving. Save and Enter use the same verdict. When that verdict
  blocks saving, Enter sends nothing either: an untouched edit closes without
  a round trip to the backend, and a write with nothing to save is never the
  way a dialog gets closed.
- **A page change closes any open window.** A window is opened for the page under
  it and does not outlive that page. This holds for every modal — an edit, a
  creation, a confirmation, a deletion, a window that only shows something — in
  a page and in the shell alike. Menus and drop-down lists are not windows, and
  the rule does not reach them. The page changes in four cases:
  - the tab leaves it: another address, the same page under other params, Back
    or Forward;
  - another person stands behind the session: a sign-in, a sign-out, a takeover
    starting or stopping, in this tab or in another tab of the session;
  - the session is replaced by another, a guest's lapsed session by a new
    guest's included, in every tab of the session;
  - what the page shows passes to another owner, as a guest's cart does to the
    person who signed in.

  Nothing else is a page change: the window's target going away or being edited
  (the deletion and edit rules of this section answer for that), the page's own
  resource deleted while the page still holds it, the server moving the same
  record to another address (`page_moved`), a reconnect in the same session, a
  refresh. The window closes at once and without "Discard changes?"; the draft
  goes with it, because the page it was written for is gone. The window's own
  action in flight does not hold it, and the reply follows the next rule. So a
  close handler does not refuse on a busy flag, unless its state closes on the
  counter below by itself: `HilosModal` already stops every gesture while it is
  `busy`, and the close such a guard stops is this one. A window the change
  itself raises, as a sign-in raises the repeated consent to the documents, is a
  new opening and stays.

  One place holds the first three cases. The core counts page changes in
  `hilosPageTurn` (`framework/frontend/core/src/routing/pageTurn.ts`);
  `HilosModal` closes through its ordinary close event when the counter moves
  after the opening, and `createHilosRowEdit` and `createHilosRowDelete` close
  on the same counter. A window writes no subscription of its own to the router,
  the person or the session for these cases; state that lives outside the modal
  follows the same counter, as `bindLanguageWindowSession()` does. The fourth
  case belongs to the page, because only the page knows the owner of what it
  shows: it closes its windows itself. The worked example is the shop cart,
  `demo/ecommerce-shop/frontend/src/views/Cart/Cart.tsx`: each opening keeps its
  owner, and the subscription to `cartPage` closes the window when a snapshot of
  another owner arrives. Take that comparison from it, not the subscriptions to
  the person and to `sessionRotate` beside it: those cases are the counter's.

  Two windows depart from the rule, by the owner's decision of 2026-12-17. The
  sign-in window closes when the tab leaves the page, while a sign-in, a
  sign-out and a new session are left to its own rules
  (`authGateClosesOnPageTurn`,
  [core-and-connection.md](core-and-connection.md)). The own-name window closes
  for good when the tab leaves the page, so coming back does not reopen it, and
  a refresh restores it
  ([conflict-resolution.md](conflict-resolution.md#the-standard-own-name-window-is-session-held)).
  `closeOnPageTurn` on `HilosModal` is how a window refuses a reason; do not
  take it to keep a draft or to wait for a reply. The wait for an OAuth link
  takes it only because its own close cancels the link: it hides on the same
  counter instead (`oauthLinkWait`), the link goes on, and its refusal reaches
  the person as a toast.
- **A reply belongs to the opening that sent it.** The modal's lock does not keep
  a window open until its reply: a sign-in, another tab, maintenance or an
  unmounted component closes it while the action is still in flight, and the
  person may open it again before the answer. So a window or a menu that sends an
  action remembers which opening sent it, and a reply of an earlier opening —
  success and refusal alike — does not close the current one, does not navigate,
  and leaves no error plate and no busy mark in it. Ask whether the opening is
  still current when the reply is **shown**, not only when it arrives. The refusal
  itself is not swallowed: it still reaches the person who acted as a toast
  ([toasts.md](toasts.md)), and turning it into an empty success is a
  **violation**. The row-edit session already holds this for an edit, and
  `createHilosRowDelete` for a deletion
  ([conflict-resolution.md](conflict-resolution.md)); for any other window the
  worked example is `chooseInLanguageWindow()` in
  `framework/frontend/core/src/language/languageWindow.ts`. A view whose tracked
  action draws its refusal beside the fields hands that action `isCurrent`, so
  a refusal of an opening that is gone still comes as a toast
  ([toasts.md](toasts.md)). One refusal is not news: the late one of an
  attempt the person called off themselves, where calling it off ends the
  attempt. That is a decision, not a failure: the window returns to where the
  person was, and the refusal raises no plate and no toast. An OAuth link
  still at its provider ends this way on the Cancel of its wait or when the
  person closes the provider window (`cancelOAuthTrip()` in
  `framework/frontend/core/src/auth/oauthLogin.ts`), and so does a sign-in
  ceremony canceled on the sign-in surface (`applyLateOutcome()` in
  `framework/frontend/core/src/auth/authFlow.ts`). These neighbors are not
  this case, and their refusal is still shown: a link that has reached its
  exchange can no longer be called off; a device key prompt that outlives the
  dialog or step it came from reports even the person's own cancel as a toast,
  whether it adds a key
  (`framework/frontend/core/src/profile/addSignInMethodFlow.ts`) or confirms
  an operation (`framework/frontend/core/src/auth/stepUp.ts`); a window
  that only closed while its action went on called nothing off. Prove it with two
  late replies, a success and a refusal, each delivered after the window was
  closed and opened again; where the person can call the attempt off, add a
  refusal delivered after the Cancel and assert that it is shown nowhere.
- **A modal that edits nothing closes with one Close button.** A legend, a
  refusal reason, the output of a command — a surface that only shows something
  carries a single secondary `Close` in the footer, going through
  `requestClose`, plus the header's own X. `HilosModal` has no default footer:
  the footer element exists exactly when the parent declared its buttons or
  handed the modal a `copyText` — which is a declared button too, drawn by the
  modal — so a dialog that does neither renders no footer at all. Do not offer a
  confirm-and-dismiss pair where there is nothing to confirm. See
  [conflict-resolution.md](conflict-resolution.md).
- **A long technical text is drawn by `HilosLongText`, never by hand.** There
  are two kinds and the one who opens the modal names which, because the kind is
  known to the source and not to the component: a reason in words is `prose`, an
  ordinary paragraph wrapping between words; what a process printed is `output`,
  monospaced with its indentation kept but wrapping (`pre-wrap`, not `pre`). A
  plain `<pre>` wraps nothing at all when the text carries no newline, and a
  wrapping class on it changes nothing — writing either by hand is how the rule
  is lost. **A modal never scrolls sideways**: the end of the sentence is where
  the real reason lives, and a horizontal scrollbar puts it furthest away and
  covers the text besides. The height and the vertical scroll belong to the body
  of the modal — every `HilosModal` dialog is `modal-dialog-scrollable`, whatever
  it holds — and never to the text, which carries no border, no backing and no
  height of its own. Both kinds are copied from the modal's own `copyText`
  button, so no surface writes a Copy button, a copied state or a clipboard call
  of its own. The block takes focus so the arrow keys reach the scroll it sits
  in, and takes no name: the dialog is named already. See
  [accessibility.md](accessibility.md).

## F. View layer, SDK, and components

- **One page, one module — never a shared page map.** A page's identity,
  content, and render logic live in its own `views/<Page>/` module; collecting
  many pages' titles, leads, parents, or render logic into one file (a "page
  map", an "admin map") wired to a single shared component is a **gross
  violation**. A flat catalog of page *identity* (the route table, the footer
  set, the admin tree) is a registry, not a violation; and a *page-agnostic*
  shared component (a breadcrumb, an admin-page shell) parametrized by a page key
  is the sanctioned reuse. A framework set of **default admin views** for its own
  un-implemented pages — one real, per-file page per catalog key (under
  `@hilos/vue/src/admin/`, each rendering the page-agnostic shell), collected into
  a key → component map (`hilosAdminViews`) — is likewise sanctioned: a project
  spreads it and overrides a key only when it implements that page itself, also naming it in `bootHilos` `projectViews` if it is in `HILOS_UNBUILT_PAGES`. The
  bright line holds — every page is its own file, no page content/metadata map in
  the project, and only `HilosView` reads the navigator. See
  [page-module-structure.md](page-module-structure.md).
- **All non-visual logic lives in the agnostic core; views are thin and
  per-framework.** See [multiframework-core.md](multiframework-core.md).
- **Data view-models are declared in `types/`, never in a selector or action
  file.** A file that builds selectors, signals, or actions *imports* its
  view-model types; it does not declare them. Data shapes are `interface` /
  `type` (so are the framework's own `Entity` and `User`) — `class` is reserved
  for behavior-bearing objects (the stores, the connection, the routers), never
  a data shape. `types/` is organized by the kind of data each shape projects:
  entities at the root, `lists/` for list-item view-models, `tables/` for
  table-row view-models, `views/<page>/` for page-specific data that is none of
  those. A list-item view-model is an `…Item`, never a `…Row` — `Row` names a
  *table* row, so it implies a table where a list has none. See
  [data-model.md](data-model.md).
- **The agnostic core never imports Vue (the framework).** It uses only a
  neutral signal primitive and plain TypeScript. Agnosticism is proven by minimal
  React and Angular conformance demos kept green in CI — not by full parity. See
  [multiframework-core.md](multiframework-core.md).
- **The SDK is two tiers.** Universal components (modal, loading-button, toast,
  inputs, table shell) offer maximum extension, authored slot-first with scoped
  slots and composables. Page-chunk components (feature pages) are more
  opinionated, with fewer extension points. The mechanism across both is slots +
  scoped slots + shared composables — no mixins; "empty inheritance" is a
  one-line re-export when nothing is customized. See [sdk-packaging.md](sdk-packaging.md).
- **Error boundaries are required.** A standard guard wraps each page or major
  block so one component's runtime error degrades locally instead of blanking the
  long-lived SPA. Ships as a tier-1 `HilosErrorBoundary`. See [sdk-packaging.md](sdk-packaging.md).
- **Standard data-block state components.** Tier-1 skeleton (loading), empty
  ("nothing here"), and error ("failed to load") components are the concrete form
  of "a placeholder for everything"; pages do not reinvent them. See
  [sdk-packaging.md](sdk-packaging.md).
- **Explicit lazy page bindings.** `PageView<T>` accepts eager components or
  stable `lazyPage(() => import(...).then(...))` descriptors. Admin performance
  consumers defer implementations through public section subpaths; a section
  can share chunks across pages. The outlet composes code and the first server
  answer, with the existing delayed skeleton and refusal surface. The separate
  build-version refresh is not a same-URL chunk-retry guarantee. See
  [build-and-docker.md](build-and-docker.md#lazy-page-code-in-the-client-build).

## G. Styling and accessibility

- **Bootstrap classes only.** Express all styling with Bootstrap classes. Inline
  `style`, SFC-trailing `<style>` blocks, global stylesheets, and any
  hand-authored `.css` are a **gross violation**. Custom style declarations live
  only in the Bootstrap Sass layer (variables, maps, custom-utilities), each with
  a comment stating why Bootstrap utilities cannot achieve it. See
  [styling-rules.md](styling-rules.md).
- **Paint with classes that follow the theme.** A class pinned to one mode —
  `bg-light`, `text-bg-light`, `text-dark`, `btn-outline-dark`, any color class
  whose color word is `light`, `dark`, `white` or `black`, the full list in
  [styling-rules.md](styling-rules.md) — and a color written by hand on a surface
  are a **violation**; a QR code and the pixels of a drawn picture are the named
  exception. `data-bs-theme` is written by the framework alone, on `<html>`.
  Checked automatically: `STYLE-THEME-PINNED`. The Vue, React and Angular SDKs
  and the demos carry no pinned classes. See
  [styling-rules.md](styling-rules.md) and [theme.md](../architecture/theme.md).
- **A live message never moves what sits under it.** A surface that has live
  messages — a refusal, a strip about work running, a bar about rows that
  arrived — takes their room before there is anything to say, and that room
  keeps one height whatever arrives and however much of it: the message
  truncates behind a button, counts instead of listing, or scrolls inside the
  room. The room is an invisible twin of the same markup, never a height of
  our own, and drawing the message over the content instead is a way around
  the rule, not an alternative to it. See [styling-rules.md](styling-rules.md).
- **Showing a form's refusal never changes the form's height** — the rule
  above, at a form's refusal. The room under a form is taken before there is
  anything to say and is exactly one line tall:
  the text is truncated, and the whole of it lives behind a button that stands
  at every refusal. It is drawn by the SDK component `HilosFormError` (Vue,
  React, Angular) — do not hand-write another copy. The refusal of a tracked
  action is drawn by `HilosActionError`, which is built on the same row; do not
  start a third copy of the refusal row either. The row carries no role of its
  own; the surface announces from its own permanent live region. See
  [accessibility.md](accessibility.md).
- **A step change never moves the main button.** A surface that walks somebody
  through steps in one frame holds the room of its tallest ordinary step with
  invisible twins of the steps stacked under the live one, and stands every
  step's actions at the bottom of that room — the section "The room a step
  takes" in [styling-rules.md](styling-rules.md).
- **A disabled control explains itself with visible content, never with a
  title.** A disabled element gets no mouse events, so its title never shows,
  and no phone or screen reader reaches it. The reason stands in the row as a
  word and behind a live "why" button beside the dark action; a title on a
  control that can be disabled repeats its `aria-label` or is not there. Checked
  automatically: `DISABLED-TITLE`, see [accessibility.md](accessibility.md).
- **Full accessibility (WCAG 2.1 AA) in v1.** Focus-trap and focus-return in
  modals, full keyboard operability, ARIA roles and names, one heading per page,
  text alternatives for status color, and visible focus with adequate contrast
  ship from day one. The normative checklist is
  [accessibility.md](accessibility.md).

## H. Feedback and freshness

- **A toast only for an outcome the screen does not show.** Feedback follows
  an action whose result is not visible by itself; a refusal of the user's own
  action is answered in the modal it came from as well as in the corner;
  distinct from the stale-data banner. See [toasts.md](toasts.md).
- **Stale data is a single global banner, not per-element marks.** When
  on-screen data may be stale, surface it with one global banner; do not mark
  each stale datum. `stale` remains a real per-datum state internally. Projects
  may add extra connection-status indicators. See [core-and-connection.md](core-and-connection.md).
- **No staleness timestamps in the UI.** Never show "synced 3 min ago" or "last
  updated …" — with a connection the data is current, so a timestamp only
  deceives. Not-current is surfaced only by the global banner. See
  [core-and-connection.md](core-and-connection.md).
- **Auth-gated routing is a content-swap, not a redirect.** A guest on a
  non-guest page renders the auth form in place; a logged-in user lacking rights
  renders an explicit "no access" in place. The URL is the source of truth for
  the page sub on cold load. See [core-and-connection.md](core-and-connection.md).

## I. Testing

- **e2e interacts via stable element ids only.** Every interactive element
  carries an id; never text- or position-based selectors. See
  [testing-strategy.md](testing-strategy.md).
- **Backend test state.** Follow
  [Backend state — clean runs and test-owned preconditions](testing-strategy.md#backend-state--clean-runs-and-test-owned-preconditions).
  Do not wrap a live-daemon test in a rollback transaction: the daemon runs in
  a separate process and cannot see another connection's uncommitted writes.

## J. Explicit non-goals

- **XSS / CSP is intentionally not a framework rule.** A framework rule cannot
  protect a consumer project from a careless implementer, so this is left to
  per-project agent review. The SDK's own components still render
  user-generated content safely by default — plain good code, not a
  project-facing rule.
- **No converters or PHP→TS codegen in v1.** The AI agent keeps the PHP and TS
  contracts consistent from this specification; codegen is a recorded post-v1
  optimization. See [ai-first-premise.md](ai-first-premise.md).
