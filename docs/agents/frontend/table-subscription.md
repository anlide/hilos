# Table Subscriptions

> **The rules below are the target, and the code is still catching up (not in
> the code yet — HIL-783).** Until that epic closes, a table in this repository
> may still behave the way this document no longer describes. What is still
> outstanding is on the epic's board and deliberately not listed here: the board
> stays current, a copy in a doc does not.

A table in Hilos does not load pages. It subscribes to the window of rows on
screen, and the data inside it changes on its own. Every rule below follows from
that, and none of them belong to an ordinary table.

A table belongs to exactly one page, and a page may host many tables (1:1 and
1:N; never N:M — see [data-model.md](data-model.md)). Tables are the heavy
durable primitive; the lighter list and append-stream primitives are in
[data-model.md](data-model.md).

Use the approved table mockup supplied with the task for cards on a narrow
screen, Bootstrap highlights, the selection panel and progress bars. This
document covers subscription mechanics, live changes and the wire contract.
For the pager and the exits on an empty page, follow
[Paging in each direction](#paging-in-each-direction) and the body states
in [What the page declares](#what-the-page-declares).

## The rule everything follows from

**A table never moves on its own, and never stays quiet about having drifted
from the truth.**

The first half forbids the list to slide out from under the person reading it: no
row appears, disappears, or changes place while a reader is aiming at it, and
nothing scrolls the window but the reader. The second half forbids the state in
which a reload would show something other than the screen: when the live window
has drifted from the real set, the table says so itself.

Both halves are load-bearing, and each covers the other's failure. Freezing the
window without announcing the drift produces a screen that quietly lies; applying
everything as it arrives produces a list nobody can click. So **F5 is not a way
to learn the truth**: a reload shows exactly what the screen already showed, and
what the reader has not asked for stays announced rather than applied. Waiting
and reloading arrive at the same place.

What a reload keeps is the **content**: which records stand on the screen, with
which values, and the numbers the table shows about the set — the total and the
counts beside filter options. The marks of a change — a placeholder, the *will
move* / *will leave* badges, a highlight — are the trace of what just happened,
not content, and a reload lawfully drops them. A screen with a placeholder
already says what F5 says: the record is not there. Dropping a mark does not
breach the rule; F5 changing content does (HIL-1089 is one such breach).

Everything below — the Apply gate, the announcement bar, the taxonomy — is
derived from this one rule.

## The viewport descriptor

The client declares, per visible table (addressed by its `page` and `tableKey`),
a **viewport descriptor**. It has two forms, and a frame carries exactly one:

```
{ page, tableKey, filter, sort, limit, anchor, anchorDirection }   paging
{ page, tableKey, filter, sort, limit, pageIndex }                 a jump
```

`sort` requests an order as a **list** of `{field, direction}` components in
the sequence they apply. A single column takes one component and a declared
order can take several. An empty list and a missing key both mean no order
in a request. `anchor` is an open map of the sort key's values, including the
primary key. With `anchor: null`, `anchorDirection` selects the start of the
set with `after` or its end with `before`. Neither form takes an `offset`.
The server refuses a descriptor that combines the two addresses.

The window is taken by key — "give me twenty rows after this one" — and not by
offset — "skip two hundred thousand, give me twenty". A key window costs the same
at any depth and does not shift because somebody deleted a row above it. The
price is the page number and the exact total, and the count section below says
what the table shows instead.

**The address asks for rows.** A jump by number (`setPage`) sends a zero-based
`pageIndex`. The server turns that index into a skip, counting from the nearer
end when it knows the size of the set. Back and Next use the addresses in
[Paging in each direction](#paging-in-each-direction).

**The answer reports the window's place.** When supplied, `rowsBefore` counts
the rows before the window. With live rows and a positive total, the footer
range starts at `rowsBefore + 1` and spans the live rows. With no live rows or
a zero total it reads `0–0`, even when retained slots keep the body visible.
For an anchored window with a reported place and a positive limit, the
zero-based page is `floor(rowsBefore / limit)`.
A numbered jump uses the requested index, including while the old range is
still on screen. An empty page has no current number. See
[The count and its ceiling](#the-count-and-its-ceiling) for a missing place.

**The server reports both edges and the applied order on every window.**
`page_response.data.payload.windows[tableKey]` and `table_window.data` require
two booleans, `hasRowsBefore` and `hasRowsAfter`, and the actual `sort` list
(`[]` for no order). The booleans say whether rows of the set stand on each
side. The tab uses them even when the total is inexact.

### The first window reports its applied filter

When a page subscription has no usable reported or held descriptor, the table
declares its cold window with `windowSize()`, `defaultSort()`, and
`defaultFilter(PageRouteParams)`. A reported descriptor takes precedence; a
window already held on the connection is used when no descriptor was reported.
After that choice, `viewportForViewer()` applies the viewer's policy. Every
successful subscription window reports the complete `filter` map of that
resulting viewport in `page_response.data.payload.windows[tableKey]`. This is
the filter actually used for its rows, not a second calculation from the table
declaration. The required value is an object map: `{}` is empty; a missing
`filter` field, array, `null`, or scalar is invalid. Cold, reported, held,
reconnect, and repeated deliveries all carry it. On the worker-to-master JSON
hop, `WorkerDTO::factoryWorkerDTO()` preserves the nested object/list shape of
existing window filters in typed page responses from the original JSON before
hydration. `PagePayload::toArray()` encodes an array-valued filter root as an
object, including `{}`, without changing those nested values.
A refused window stays in `refusedWindows` as `{ errorCode }`, and a data-only
`page_response` carries no invented window.

The protocol parser requires the map, with no default or reconstruction from
`initialFilter`, and `bindTableViewport` passes it to
`TableWindowSink.ingestSubscriptionWindow()` after `sort` and before `progress`.
The controller compares it with its expected filter; it never assigns the
reported value to the controls. A browser-only owner supplies the actual filter
it used to build its rows through the same ingress.

Filter comparison covers the whole JSON-shaped map. Object key order does not
matter; array order and values do. Objects and arrays are different shapes,
primitive types are not coerced, and undefined object members are omitted as
they are in JSON. Meaningful `null`, `''`, `false`, and `0` remain distinct
values, and missing or additional keys differ. If the applied map differs, the
controller silently requests one normal tracked corrective viewport with its
expected controls. It does not draw the mismatched rows or apply their count or
anchors. On the first successful window,
it learns the returned `sort` and `limit` even when the filter differs. Once
controls are known, a mismatch leaves the current filter, order, size, and
address in place. A matching reply normally ingests its rows and progress.

`windowControlsAvailable` is `openingOrderKnown` for every controller. Until the
controller learns the opening size and order, ordinary user
search, filter, order, paging, Show, refresh, reset, `setFilter()`, and
`setFilters()` actions are no-ops. A refusal may end the skeleton and set
`loaded=true`, but supplies no size or order. A standalone `ingestWindow()`
can update the current order without establishing the opening controls.
An opening subscription with `sort: []` tells the controller that the table
opened unsorted and enables controls. Once the opening controls are known,
a later refusal preserves them and allows explicit retry. The views disable
the corresponding search, filter, and order controls while metadata is unknown;
paging is unavailable, and the empty-state copy explains when controls become
available. Initial facet and rendered declarations wait for the accepted-window
or recovery paths described below; a first-known mismatch carries `rendered` on
its corrective viewport.

`initialFilter` remains the reset baseline; by default, the private
`openingFilter` starts as its copy. `initializeFilter(filter)` is the separate
API for choosing a complete opening map before binding and buffered replay.
Until `openingOrderKnown` becomes
true, it replaces both the private `openingFilter` and current `filterSignal`;
repeated calls allow a route change before the first metadata arrives. After the
first successful window, including a mismatched one, or after disposal, it is a
no-op. It does not change the `initialFilter` reset baseline, send a viewport,
facets or rendered declaration, create a request id or pending request, arm a
timer, or rewrite the URL. This initializer is not a user action and does not
trust the server's filter: the exact comparison still applies. After metadata is
known, ordinary search, filter, and reset actions change only the current map.

`descriptor(true)` reports the opening filter and order at the start of the set,
with the known current size; `descriptor()` reports current controls. On a new
mount, `PageSubscription` uses `tableWindowDescriptors(true)`, so a departing
controller does not lend its search or address to the new opening. Reconnects
use `tableWindowDescriptors()` and retain the live current filter, order, and
address. `retainWindow()` and `restoreWindow()` work for every known window in
the existing connection registration. For an access wait,
`forgetPageFrames(true)` retains only the current and opening descriptors; the
new controller restores current controls before buffered replay. Its opening
filter must structurally match the new controller's `openingFilter`, while the
current filter may include a user search or period. Navigation and refusal
discard the continuation. If the mounted controller consumes the answer before
unmount, the connection clears the continuation. No additional store is used.
The Service keys table can also inherit the window. While a request for other
controls is in flight, the new table draws matching inherited rows without
publishing `appliedWindowRevision` and confirms them with one request of its own.
An opening that neither sent controls nor received a window stays cold through
the wait: a repeated refusal is shown as one, and a server `table_window` ends it.

Initial facet and rendered declarations use the existing hooks once when the
opening is accepted, including recovery after a first refusal. A mismatched
opening is corrected by a `table_viewport` that already carries `rendered`, so
it needs no extra `table_rendered`. Reconnects keep their existing declaration
and restoration behavior. This lifecycle is shared by all three view adapters.

**Every declared order ends with the primary key**, so the order is total.
Without that, a column with repeats (a status, a kind) lets two adjacent pages
show one row twice and another not at all — and the server cannot say where an
arriving row falls relative to the window, which is what the classification below
stands on. Which orders a table may declare, what it must refuse when asked for
another, and what it answers instead, is
[table-sort-orders.md](table-sort-orders.md).

For live row comparisons the server keeps each delivered row's **place**
and **digests** of its contents. `firstAnchor()` and `lastAnchor()` read the
places of the first and last rows the server holds now. When the window
empties, `emptiedFrame()` can still supply the frame from the build. The tab
keeps its own [anchors for paging](#paging-in-each-direction).

What of a row is rendered, the client says: a descriptor may carry `rendered`, the
fields inside the row's slots the table draws. The core builds the list from the
currently resolved columns (`hilosTableRenderedKeys`, `tableRendered.ts`) — every
column's key, plus the fields each cell names in `reads` because it draws from more
than its own key. The actions column has no key to count, so its `reads` is required,
and an empty list is how it says it reads nothing. Every table sends the list; the
server compares the whole row while it has no list, as on a cold window before
`table_rendered`. The server keeps a digest of each delivered row whole and a second
one of its drawn part (`TableViewportSubscription`), and the two answer different
questions — see the next section.

The list rides every `table_viewport` frame and the report of a held window at
`page_subscribe`. One window can carry it in neither: the cold entry, which the server
builds from the table's declaration and sends with `page_response` before the table
has mounted. After the first matching window, the controller sends **`table_rendered`**
once when its rendered list is non-empty
(`TableViewportControllerOptions.sendRendered`). The server answers it with nothing:
it reads the held window from the table once more and lays the list over it
(`BrowserContext::declareTableRendered()`, `TableViewportSubscription::withRendered()`).
The rows themselves were never kept, so the drawn part of a row is taken from that
second read, and only for a row whose whole digest is still the one delivered — a row
that changed in between stays compared whole until it is delivered again, a delta too
many rather than one too few. If the first applied-filter map mismatches, the corrective
`table_viewport` already carries `rendered`; no extra `table_rendered` is needed. The
same initial declaration path applies when a first refusal recovers. After a loaded
window changes its resolved columns, the controller sends `table_rendered` again if
their drawn field list changed, including an empty list. Every later `table_viewport`
and held-window report carries the current list.

The server therefore knows each connection's concrete window and notifies it only
about what that connection shows, not about every change to the table.

### The window changes only by explicit user action

The reader requests a window by filtering, sorting, paging, navigating
or pressing Show on the announcement bar. A page header withdrawing
a declared filter or sortable column also clears the now unavailable value
and asks for the updated window. The server may narrow the requested order
to the fields the viewer can see.
Nothing on the live stream moves the window: the catch-up of a window that froze
(HIL-1139) re-sends the same window with its rows read again, not another one.
The same holds for the catch-up of a refused window.

An explicit window change is **authoritative**: the snapshot that arrives already
carries everything that was waiting, so the pending queue is emptied rather than
replayed, the selection is dropped, and no placeholder survives into the new
window. A reconnect is the same event with the same outcome: filter, sort, and
page are restored so the reader does not lose their place, and whatever had
accumulated before the break is gone — the window that arrives outranks it.

### Correlating a requested window

Each tracked browser `table_viewport` request carries an ephemeral, non-empty
`requestId`. The server echoes it in `table_window.data.requestId` or
`table_window_refused.data.requestId` only when that frame answers that request.
The request field is optional for older untracked callers; an absent field is
omitted on the wire, and a present empty string is invalid. The id belongs to
this window request, not to an action acknowledgement or the signal-batch
delivery marker. The WebSocket DTO and the two reply DTOs preserve the scalar
through backend parsing and delivery, but the id is not held in the long-lived
viewport subscription.

`TableViewportController.acceptsWindowResponse(requestId?)` admits a tracked
reply only while its id is the latest outstanding request. The subscription
binding checks it before row normalization or store writes, and the controller
checks again in `ingestWindow()` and
`ingestRefusal(errorCode, requestId?)`; an old or unknown tracked id is ignored.
An accepted matching window or refusal completes that request, and the
read-only `ReadonlySignal<string | null>`
`lastAppliedWindowRequestId` changes only after the controller has applied the
update. A latest refusal is terminal for that ask. When reading fails after the server
installs the requested descriptor, the server still owes that descriptor's
window. Only a matching id acknowledges that ask.

`bindTableViewport` passes both edges and the served order through
`receiveWindow` and `receivePageWindow`. The controller adopts the order of
an accepted subscription window or standalone reply. The header arrows and
the “Order” menu follow it. An empty list clears the current order. While a
tracked request is outstanding, a window without an id can still replace
the rows and both edges, but the reader's choice of order stands until the
matching reply. Replaying a subscription for display alone preserves that
choice too.

The connection's `TableWindowSnapshot` retains both flags and the served order.
The internal `ingestWindow()` arguments `edges` and `order` are optional.
Omitting `edges` closes both directions and omitting `order` preserves the
current choice. Keep the evidence for placing live row changes
(`deliveredSorted`, see [Apply](#apply)) separate from paging.

`HilosConnection.sendTableViewport()` sends the id on the one request. The
descriptor reported by `tableWindowDescriptors()` and the `tableWindows` map in
`page_subscribe` omit it, so reconnect does not replay an old ask. The
controller resets request tracking when its socket, page scope or mount leaves;
`unregisterTableWindow(tableKey, source?)` also prevents an old mount's cleanup
from unregistering its replacement. A data-only `page_response` is not a window
snapshot: it neither completes a window request nor changes the table's window
identity or geometry generation. Those change only on a genuine window
response or an intentional window boundary. See the current implementations in
[`TableViewportController`](../../../framework/frontend/core/src/table/TableViewportController.ts),
[`HilosConnection`](../../../framework/frontend/core/src/connection/HilosConnection.ts),
and [`bindTableViewport`](../../../framework/frontend/core/src/subscription/bindTableViewport.ts).

## What the page declares

> **The shared table declaration feeds all three view kits, with per-kit
> implementation boundaries.** Vue, React, and Angular render its bar and
> footer: the order menu, page numbers, composite-order position on a header,
> live-message room and row tint, waiting marks, row work and project places,
> responsive cards, expandable detail, body states, and stale-source marks. The
> optional `views` API below adds a Tiles renderer and browser preference in Vue,
> React, and Angular. React's built text and parts renderer is described under
> “Declared text height and reading” and remains built.

**The page declares; the view draws.** The framework owns the whole bar above the
table and the whole footer below it, and a page that wants a title, a filter, or
a main action there says so rather than rendering one. Otherwise every page
builds its own bar, and the delivery log stops looking like the user list, which
stops looking like settings — each of them fixing the narrow screen and the empty
states again.

The declaration is one value, `HilosTableFrame`
(`framework/frontend/core/src/table/tableFrame.ts`), handed to the controller as
its `frame` option. This is the only way to build a table: `frame` is required,
so a table cannot be built without its declaration.

| Declared | What it is |
|---|---|
| `title`, `subtitle` | what the table is called |
| `search` | present means the table searches; carries the placeholder |
| `filters` | the filters offered in the bar, each a dropdown, a date range, or a toggle |
| `mainAction` | the primary button at the right of the bar, offered again by the empty state |
| `auxiliaryActions` | independent actions over the current list, separate from main and bulk actions |
| `columns` | the columns, in display order |
| `views` | opt in to the shared `table` and `tiles` views of the same window; see “The table and Tiles views” below |
| `bulkActions` | the operations offered for the marked rows — key, label, danger |
| `empty` | what the table says when it is empty and nothing is filtering it |
| `filteredEmpty: 'page'` | opt in to the page's empty content also under a filter; the default remains the framework's "Nothing found" |

Everything else on the bar and everything in the footer is the framework's:
the count and its precision, the row range, the pager, "Nothing found", the row
skeleton, the announcement and staleness bars. **A page owns the content of a
cell and nothing around it.**

`auxiliaryActions` declares a separate client-side action group. Each action has
a unique key, label, optional decorative icon hidden from assistive technology,
and callback; the callback runs only after the reader presses its button. The
group has role `group` and accessible name `List actions`. Each of the Vue,
React and Angular TableBars renders it in both bar branches when it is nonempty,
including when the window is `empty` or
`empty_filtered`, when no `mainAction` exists, and while the mobile filters are
open. It is not a main action, a bulk operation or a server action.

`columns` and `filters` accept a fixed array or a callback returning the current
array. The callback may call a page `ReadonlySignal.get()`; the controller then
reads it reactively as the page header changes. A search placeholder likewise
accepts fixed text or a callback returning current text. The controller exposes
resolved `columns`, `card`, and `searchPlaceholder` signals in its frame state;
the three view kits draw from these instead of reading the declaration again. Its
offered orders, rendered fields, filter controls, and facet option declarations
follow the same resolved arrays. If a filter disappears or its selected option
vanishes, its value is cleared. If an active column order disappears, the window
returns to its opening order; a loaded table asks the server for the updated window.

A table whose records may represent a failed or refused domain outcome — such
as a failed backup — declares the `refused: (row) => boolean` option on
`TableViewportController`. The controller evaluates it reactively for each live row
and exposes the boolean `refused` on `TableViewportRow` (`false` by default, and
always `false` for placeholders). All three view layers apply a consistent
contextual priority: on a wide row, `table-warning` (pending) > `table-success`
(highlighted) > `table-danger` (refused) > `table-active` (expanded); on a card,
`border-warning` > `border-success` > `border-danger` (expanded cards take no
gray border). A fresh update highlights green for 2 seconds before returning to
red refusal, clearing the refusal removes the danger tint, and pending changes
outrank both.

A table whose rows may replace trailing cells with an informative phrase —
such as an operation falling back to the default stub in the maintenance words
table — declares the `rowMessage: (row: R) => HilosTableRowMessage | null` option
in `TableViewportControllerOptions`. The controller evaluates it reactively for each
live row and exposes the reactive `rowMessage` property on `TableViewportRow`
(`null` by default, and always `null` for placeholders and departed rows). Across
Vue, React, and Angular, the message boundary is `rowColumns`: frame columns without
detail columns, as in the wide row. A card or tile keeps only rendered ordinary
fields in `layout.fields` that precede the message tail, in layout order, then draws
the phrase; the phrase remains even when no ordinary body field survives. The
title, badge, picture, and detail keep their own projections. View layers calculate
row message cells through
`hilosTableRowMessageCells(rowColumns, view.rowMessage)`, which preserves ordinary
cells before `fromColumn` and merges the tail into one cell with `colspan`; card
views render one italic line without misleading `<dt>` labels, carrying
`data-id="hilos-table-row-message"`.

Three things follow from the declaration and are read off the controller's
`frame` getter rather than recomputed per view layer — the card a row projects to
on a narrow screen is a fourth and has its own section below:

- **the declared filters with their values** — one filter as declared, the value
  it holds, and whether it is active. A date range holds both bounds under
  `{ from, to }`, because in the bar it is one control over two filter-map keys;
- **the count of active filters** — the badge in the bar. It counts DECLARED
  filters that hold a value, not the size of the filter map: search rides that
  map and has its own field, and a route preset counts only when a control is
  declared for its key;
- **the state of the body** — `loading`, `empty`, `empty_filtered`, `empty_page`,
  `unavailable`, or `rows`.
  Deciding this in the core is the point: three view layers deciding it apart
  would drift. `loading` holds while a window change has gone unanswered for
  longer than 400 ms (`WINDOW_SKELETON_MS`), or before any window has arrived —
  which a reader practically never sees, the first window riding the page's own
  answer. Until the threshold the previous rows stay, so a quick answer draws no
  skeleton; past it the view draws one as tall as the previous window, or
  `pageSize` rows when that window was empty. The state is read by every table:
  "Nothing found" names the query and the active
  declared filters and resets through `resetFilters()` unless the frame opts into
  `filteredEmpty: 'page'`, while `empty` speaks
  the declared `empty` and `mainAction`, or the page's own words where nothing
  is declared — the `empty` slot in Vue, the `empty` prop in React, the `#empty`
  template in Angular.
  `empty_page` means the window has no slots and the count is positive.
  Keep the footer and show “Nothing on this page” and “These rows moved while
  the page was open.” Use the [same directions as the footer](#paging-in-each-direction).
  Show “Back to the rows” for `hasPreviousPage` and “Forward to the rows” for
  `hasNextPage`, in that order. The buttons call `prevPage()` and `nextPage()`
  respectively. Use `bi-arrow-left-circle` for Back alone,
  `bi-arrow-right-circle` for Forward alone and `bi-arrow-left-right` for
  both or neither. With neither direction available, omit both buttons.
  Retained departed slots keep the body in `rows` after its last live row
  leaves. A zero count alone cannot turn that body into `empty` or
  `empty_filtered`. Those states require a window without retained slots.
  `unavailable` is the sixth: the server refused this table's window — a
  `table_window_refused` frame, or the `refusedWindows` section of the page
  answer. The body draws the "List unavailable" tile; the way out is the next
  window that arrives, whether the reader asked for it, a reconnect brought
  it, or the server sent it on its own as the catch-up of a window owed whole.
  The facts that try its debt are in
  [Coming Back Without A Reload](../architecture/browser-source-fanout.md#coming-back-without-a-reload).
  The tile's words promise no return; they stay true in the two cases that
  still wait. Frames that belong to a window (`table_viewport_delta`,
  count, append, own-create, announce, unannounce) are dropped while the
  refusal stands. A page that refuses altogether is none of these — that is
  `HilosRouter.pageError`, the page's own refusal, not a state of its table.
  On a test stand the state is called up by `test:table:refuse <tableKey>`.
  Removing the lever is not a fact: no window goes out until a change of the
  table's source is built.
  `demo/binance-btc-tracker/tests/e2e/tests/table-refusal.spec.ts` walks the two
  refusal roads and this third road back too.

### The card a row projects to

On a narrow screen a row is drawn as a card, and the framework builds that card
from the very columns the page already declared — a project writes no second
markup for its table, and intervenes only when it wants a layout of its own
(mockups/components/table section 9). The core answers where each declared column
goes; the page keeps drawing the content of every cell, on a card exactly as in a
row. **The card carries the layout of the columns, never their values.**

A card has four places and no fifth: the **title** at the head, the **badge** at
the right of that head, the **fields** in its body, and the **actions** across
its foot. Only fields carry a label — the title and the badge are drawn bare, as
the mockup draws them, and deciding that once in the core is what keeps three
view layers from labelling them three ways.

By default the layout follows the declaration order: the virtual `actions` column
goes to the foot, the first remaining column becomes the title, and the rest
become fields in the order they were declared. **No column becomes the badge by
default** — which column carries a state is known to the page alone, and a badge
guessed wrong would quietly lift a column out of the body of the card.

A page that wants otherwise marks the column itself with `card`, the optional
field of `HilosTableColumn`: `'title'`, `'badge'`, `'field'`, or `'hidden'` for a
column the card leaves out — a table of eight columns is a scroll on a phone, and
which of them are secondary is the page's own knowledge. A mark outranks the
default, wherever the marked column stands in the declaration. Where two columns
carry the same mark, the first by declaration wins and the second becomes a
field; the `actions` key outranks any mark on it, that column having no value
of its own to title a card with. The mark changes nothing on a wide screen: the
header, the column order, and sorting never read it.

The layout is derived from the resolved columns and read off the
`frame.card` signal — when dynamic columns change with the page header, the
card layout follows. Drawing the card is a view's job, all three view kits draw
it, and what follows is what drawing it means.

**Which branch is seen is a matter of Bootstrap's visibility utilities, not of
JavaScript.** The table carries `d-none d-md-block` and the cards `d-md-none`, so
the boundary is the one place `md` is — the same boundary at which a modal
becomes a sheet from the bottom. Nothing reads the width of the window: there is
no `matchMedia` anywhere in the frontend, and a view that read one would have to
guard itself for the server, where `@hilos/prerender` renders it with no window
at all. There is no width at which both branches are seen and none at which
neither is, and crossing the boundary re-renders nothing — both are mounted, and
only the showing of them changes. The "Order" menu's items of one column, and a
menu of nothing else, stand on the same boundary by the same classes, and the
dropdown's keyboard walk steps only over the items on display.

**Both branches stand in the document at once, so a row's `data-id` is in it
twice** — its own (`hilos-table-row-<rowKey>` against
`hilos-table-card-<rowKey>`) and any the page put inside a cell, which is drawn
in both. A test therefore aims at a row THROUGH the container of the branch it
means; the cards have one of their own, `hilos-table-cards`. This is the price of
the line above and it was taken knowingly: one markup deciding the width in JS
would cost every view a window guard.

**A card carries everything the framework says about a row, not a smaller set of
it.** The removed row keeps its place as a card of one line; the marks of the
framework — the snowflake of a quiet source, "will move", "will leave" — stand in
the head of the card BESIDE the page's badge rather than instead of it, the card
being a second projection of the same columns; the bar of work running over the
record stands at the foot of the card across its whole width, `progress` on a
column saying nothing there, a card having no columns in a row; and the loading
and empty words are repeated in the card branch, or the phone would be left
looking at a blank space where the sentence is.

**The cards are a list and the list holds cards only.** A set of alike records
with no role of its own is read out as a run of text, with no way to say "eight
records" — so the cards are a `list` of `listitem`s, named by the very heading
that names the table, there being one table and no reason for a second name for
it. Both names are never live at once: the hidden branch leaves the
accessibility tree with its display. What the table says in words when it has no
rows stands BESIDE that list rather than inside it, a sentence being no item of
a list; the container of the branch holds the two.

**A table hands the page one slot per column, `#cell-<key>`, and writes
the cell around it.** That is what makes a cell addressable by column at all, and
it is what lets the card be built without a second markup: one slot fills the
`<td>` of the row and the line of the card alike. The wide branch draws the cell
of every declared column even where the page filled nothing into it — a row one
cell short is a row narrower than its header — while the card leaves that place
out entirely, a label with nothing under it reading as a value lost rather than
as an empty field. A column may carry `cellClass` for the classes its `<td>`
needs, e.g. `text-end` under a numeric header; the card does not read it, a line
of a description list not being a cell of a table. The actions row is laid out by
the framework in both projections: in the row, buttons of their own width with a
.25rem gap according to the column's `cellClass`; in the card, a full-width
column in the page's own order, with stock Bootstrap classes (owner decision,
HIL-1801 audit review, 08.11.2026).
Therefore, the actions cell content is only the buttons and links themselves,
without a wrapper and without spacing utilities (`me-*`, `ms-*`): a wrapper
becomes one element the full width of the column, and the buttons inside it
keep their own width; an outer margin knocks a button out of the column.

The contract is one across the three view kits — one piece of content per column, keyed
by the column, content only — and only the way a view takes a piece of content
is its own (multiframework-core.md, the slot seam). Vue takes a named slot per
column, `#cell-<key>`. React takes a map of renderers by column key, the prop
`cells`, `{ name: (row, rowKey) => … }`: every place this view hands to the page
is already a function prop. Angular takes one `ng-template` per column marked with
the `hilosTableCell` directive and the column's key,
`<ng-template hilosTableCell="name" let-row let-rowKey="rowKey">`, collected
through `contentChildren` — a template looked up by a static name cannot
carry a key known only at run time. "The page filled nothing" reads in each view
as the absence it is: no slot, no key in the map, no marked template.

**A title is declared only when it tells tables apart.** The one table of a
framework admin page declares none: the page heading above already names it, the
bar draws no heading of its own, and the table takes its accessible name from the
page heading, whose id the admin shell hands down (Vue `hilosPageHeadingIdKey`,
React and Angular their own context and token). A page holding two tables names
both.

**A preset is not a filter of the bar.** A page may provide a route-derived
opening filter through `initializeFilter()` before binding. By default, the
controller's opening filter is a copy of `initialFilter`; an explicit
initialization can choose a different complete map. The server's first window
reports the filter it actually applied, and the controller accepts its rows only
when the whole map matches its expected filter. Otherwise it requests a normal
corrective window for its expected controls.

Several filter-map entries are set in one window change with `setFilters()`, and
`resetFilters()` returns the map to the `initialFilter` baseline, not necessarily
to an explicitly initialized opening filter. For example, an Analytics table can
open on Today from its route while its reset baseline contains only the captured
calendar context; Reset returns to Any time and keeps that context. Search is
cleared along with the filters, being an entry of the same map.

The declaration carries no counts beside its options — those are the table's to
take, and they arrive on a frame of their own ("Facet counts" below) — and no
executor for a bulk action: what an operation does to each row, and how it names
the ones it left alone, is the bulk-action contract below.

### The table and Tiles views

`HilosTableView` in
[`tableView.ts`](../../../framework/frontend/core/src/table/tableView.ts)
names exactly two layouts, `'table'` and `'tiles'`; the
responsive card remains the narrow-screen projection of `'table'`, not a third
view choice. The optional `HilosTableFrame.views` declaration has this shape:

```ts
interface HilosTableViews {
  readonly tableKey: string
  readonly order: readonly ['table', 'tiles'] | readonly ['tiles', 'table']
  readonly imageColumn: string
}
```

`tableKey` is a non-empty, stable identity for this table in the application. It
is not a row key, route/URL, or entity-instance key. `order` lists both views and
its first entry is the opening default. `imageColumn` names an ordinary declared
column that supplies each tile's picture; it cannot name the actions or a detail
column. The validator signature is
`hilosTableViews(value: unknown, columns: readonly HilosTableColumn[]): HilosTableViews | undefined`.
It checks the declaration against the currently resolved columns and throws
`TypeError` for an invalid key, order, or picture column. Dynamic column
results pass the same validation.

`HilosTableFrame` declares the optional `readonly views?: HilosTableViews`.
The controller exposes
`frame.view: ReadonlySignal<HilosTableView>`,
`frame.tileCard: ReadonlySignal<HilosTableCard | null>`, and
`frame.imageColumn: ReadonlySignal<HilosTableColumn | null>`. With no `views`
declaration, the only available view is `'table'`, and `tileCard` and
`imageColumn` are `null`. With `views`, `tileCard` is derived by the same
`hilosTableCard()` helper as `frame.card`, after removing only `imageColumn`;
`frame.columns` and the rendered-column list still contain the picture column.
The table keeps its original columns and renderer payload in either view.

`controller.setView(view: HilosTableView): void` changes this controller's
local presentation signal. It throws `TypeError` for a view the table did not
declare and does nothing when the value is already selected. The initial value
is `views.order[0]`, or `'table'` without a declaration. Switching views does
not call `sendViewport()`, `sendRendered()`, `apply()`, `reset()`, or
`setOrder()`, replace the window, or reset its generation, occurrences, filters,
search, order, page, selection, progress, pending changes, detail expansion, or
expanded-text intent. A refusal, reset, or new window also leaves the selected
view in place.

`hilosTableOrderViews()` in
[`tableSortOrder.ts`](../../../framework/frontend/core/src/table/tableSortOrder.ts)
takes the optional last argument
`hasColumnHeaders = true`. The controller passes `true` for the table view, which
preserves the existing narrow-only treatment for single-column menu entries.
Tiles has no column headers, so it passes `false`: every order-menu item is
available at every width. The menu still offers the same orders in the same
order; `hilosTableOrderMenuNarrowOnly()` keeps its existing behavior, and
changing views does not sort rows in the browser.

The core root and existing `/base` entry re-export `HilosTableView`,
`HilosTableViews`, `TABLE_VIEW_COPY`, and `hilosTableViews` from their one source
module. `TABLE_VIEW_COPY` is the shared copy (`Table`, `Tiles`, `Table view`, and
`No image`); its catalog is marked for i18n. The same entries expose
`TABLE_VIEW_STORAGE_KEY`, `TABLE_VIEW_BROWSER_VALUE`, and
`bindTableViewPreference(controller): () => void` from the preference module;
no package entry point or duplicate implementation is added.

#### The browser preference

The selected view is a browser-only preference registered beside its writer as
`TABLE_VIEW_BROWSER_VALUE` in
[`tableViewPreference.ts`](../../../framework/frontend/core/src/table/tableViewPreference.ts)
and included in `HILOS_BROWSER_VALUES` from
[`browserValues.ts`](../../../framework/frontend/core/src/browser/browserValues.ts),
with the privacy label
“Your table views in this browser.” Its `localStorage` key is
`hilos.table.views`, and its value is one versioned document with an independent
entry for each `tableKey`:

```json
{"version":1,"views":{"orders-table":"tiles"}}
```

It stores only table keys and view names: no rows, images, user identity,
permissions, secrets, URLs, or query parameters. The normal browser-value erase
includes this key; the table feature adds no separate privacy control.
`bindTableViewPreference()` is
browser-only and is called after mount for a controller with `views`. It reads
through the safe `browserStorage()` accessor rather than during module
evaluation, SSR, or render. Missing, corrupt, unsupported, or inaccessible
storage means no restored choice; denied reads and writes leave the selection
usable in memory. A successful restore happens before the signal subscription,
and neither that restore nor the opening default writes storage. Subsequent
explicit choices update this table's entry while preserving other valid table
entries.

The preference registers a callback with `onBrowserValueErased(listener)` from
[`browserValueChanges.ts`](../../../framework/frontend/core/src/browser/browserValueChanges.ts);
the callback compares `key` with `TABLE_VIEW_STORAGE_KEY` and resets the current mount to
`views.order[0]` without writing that reset back. A native `storage` event for
removal of this key or `clear()` has the same effect. A normal view choice in
another tab does not switch an already open mount; the next mount reads the latest
stored choice. Cleanup removes the signal and erase subscriptions and the
storage listener. Bindings belong to a mount; there is no module-level
controller registry. Vue and React bind after mount, clean up on unmount, and
release the old binding when their controller is replaced, so a former
`tableKey` cannot be written by the new table.

#### Vue's Tiles renderer

Vue's [`HilosTableBar`](../../../framework/frontend/vue/src/HilosTableBar.vue)
places the same native `type="button"` group in both bar branches. The group has
`role="group"`, is named by `TABLE_VIEW_COPY.group`, and uses `aria-pressed` for
each choice; its choices follow `views.order`. Choosing `'tiles'` shows the grid
while the table and its
responsive cards are hidden. The grid uses Bootstrap's `row row-cols-2
row-cols-md-3 row-cols-xl-4 g-3`: two, three, then four columns. Choosing
`'table'` restores the existing wide table or responsive card at the usual
Bootstrap breakpoint.

Each tile in
[`HilosViewportTable`](../../../framework/frontend/vue/src/HilosViewportTable.vue)
uses the shared
[`HilosTableRecordCard`](../../../framework/frontend/vue/src/HilosTableRecordCard.vue)
renderer and the ordinary
`#cell-<imageColumn>` content for its image. The picture occupies Bootstrap's
4:3 ratio frame; when the page supplies no renderer, the same frame says “No
image.” Removing the image column from `tileCard` prevents that picture from
also appearing as the tile title or a body field, while the table continues to
draw it in its ordinary column. Tile body fields, actions, selection, details,
expanded text, row work, pending marks, and row messages continue to use the
same controller and slots as the table/card branches. This is one window with a
different local projection, not a second table subscription.

#### React's Tiles renderer

React's internal
[`HilosTableBar`](../../../framework/frontend/react/src/HilosTableBar.tsx)
draws the same native `type="button"` group in both bar branches, with
`role="group"`, the `TABLE_VIEW_COPY.group` name, `aria-pressed` on each choice,
and the `hilos-table-view`, `hilos-table-view-table` and `hilos-table-view-tiles`
identifiers; its choices follow `views.order`. With row selection the group
stands beside the room that stacks the controls and the selection panel, not
inside it, so marking a row never hides it from the page or the accessibility
tree. The buttons are never `disabled`: the choice is local, asks the server for
nothing, and stays available while the window's own controls wait for recovery.

[`HilosViewportTable`](../../../framework/frontend/react/src/HilosViewportTable.tsx)
calls `bindTableViewPreference(controller)` from an effect keyed by the
controller, and only for a controller with `views`. Server rendering runs no
effect and render reads no storage; the effect's cleanup runs when the
controller is replaced, on unmount, and on StrictMode's setup/cleanup replay. A
table that declared no `views` draws no Tiles branch and binds nothing.

A tile is the card of its record under a picture. The narrow card and the tile
are drawn by one record shell and one card body that differ only in their
projection (`card` or `tiles`): the same fields, marks, selection box, controls,
details, expanded text, row work, and pending marks, taken from `frame.card` for
a card and `frame.tileCard` for a tile. The row message follows the shared
`rowColumns` boundary: a tile message may start at the picture's column, even
though that column is not in the tile body. The layout keeps its rendered ordinary
fields that precede the tail as labelled lines, in layout order, and the phrase
still appears when none remain. The picture is the ordinary cell content of
`imageColumn`, in a
Bootstrap `ratio ratio-4x3` frame that has the same size with or without a
picture; the page owns the `img`, its source, alternative text, and load error.
When the page gives that column no
renderer, or the renderer draws nothing (`null`, `undefined`, a boolean, or a
fragment holding only those), the frame says “No image.” The panel a tile
expands into takes its `id` from a base of its own, so the table row, the card,
and the tile never share one. The grid is a list named as the table is, with
Bootstrap's `row row-cols-2 row-cols-md-3 row-cols-xl-4 g-3`; every column is one
list item, a departed record included. It is shown at every width while Tiles is
the view and hides both the table and the responsive cards. Its loading skeleton
keeps the picture frame, so the grid does not change height when rows arrive,
and the worded states draw as in the other branches.

#### Angular's Tiles renderer

Angular's [`HilosTableBar`](../../../framework/frontend/angular/src/HilosTableBar.ts)
draws the same native `type="button"` group from one template of its own and
places it in both bar branches, the one beside the selection panel and the plain
strip, so the two cannot drift. The group has `role="group"`, is named by
`TABLE_VIEW_COPY.group`, and uses `aria-pressed` for each choice; its choices
follow `views.order`, and a click calls `controller.setView()`. The bar mirrors
`frame.view` rather than holding a choice of its own. The group stands outside
the controls the selection panel hides and is not disabled by a selection or by
`controlsAvailable`: which layout the rows take is a local choice that stays
open whatever the window holds. A declaration with `views` counts as content of
the bar, so a table whose only control is the view group still draws its bar and
keeps it at every width. The full order menu in Tiles is the core's
(`hilosTableOrderViews()` with `hasColumnHeaders` false); the bar adds no rule
of its own.

[`HilosViewportTable`](../../../framework/frontend/angular/src/HilosViewportTable.ts)
draws a record once, from one internal `ng-template`. Its context is typed by
the internal `HilosViewportTableRecord` directive, so the template compiler
checks every binding inside it. The template is stamped for a responsive card
with `frame.card` and for a tile with `frame.tileCard`; the page's cell, detail,
and row-work templates receive in a card or a tile the same context they receive
in a table row. Angular applies the same `rowColumns` boundary and layout order:
`recordCells()` keeps rendered ordinary fields from `layout.fields` before the
message tail, then draws the phrase even when no ordinary body field remains. The
title, badge, picture, and detail keep their own projections. The Tiles branch,
`hilos-table-tiles`, is drawn only when the declaration has `views`. Its grid uses
Bootstrap's `row row-cols-2 row-cols-md-3
row-cols-xl-4 g-3` and has `role="list"`, named by the table's own name; each
grid `.col` is a `role="listitem"`, so a departed tile keeps its place in the
list through the column it stands in. The skeleton and the worded states stand
beside the list and never become its items; a skeleton tile keeps the picture's
4:3 frame above its one bar. While `'tiles'` is chosen, Bootstrap display
utilities hide the wide table and the responsive cards at every width; while
`'table'` is chosen the grid is hidden instead. A hidden branch leaves the
keyboard and the accessibility tree with its display. A tile has a `data-id`,
a detail-panel id base, and a text projection of its own, so an id stays unique
in a document that holds all three branches.

The picture is drawn by `HilosTableImage`
([`HilosTableImage.ts`](../../../framework/frontend/angular/src/HilosTableImage.ts)),
which is internal to `HilosViewportTable` and exported from no entry. It stamps
the page's ordinary `ng-template hilosTableCell="<imageColumn>"` with its usual
`{ $implicit, rowKey }` context into the 4:3 ratio frame, `hilos-table-tile-image-<rowKey>`.
When the page marks no template for that column, or the template renders
nothing, the same frame says “No image.” Angular cannot tell from a template
whether it rendered anything, so the verdict is read from the DOM the stamp
produced: an element, or a text node with more than whitespace, is a picture;
comments and blank text are not. A local `MutationObserver` re-reads it when the
page's own `@if` changes the answer without any input changing. The `img`, its
`src` and `alt`, and what happens when the file fails to load stay with the
page's template. Removing the image column from `tileCard` prevents that picture
from also appearing as the tile title or a body field.

The browser preference is bound by `HilosViewportTable` from an
`afterRenderEffect` that depends on the controller alone, and only when the
declaration has `views`: `bindTableViewPreference(controller)` runs once the
table has rendered in a browser, never at construction, during render, or on a
server. Its cleanup releases the binding before a replacing controller is bound
and when the table is destroyed, so a former `tableKey` cannot be written by the
new table. Restoring and remembering the view do not rerun it.

### The panel a row expands into

A field that did not fit a column of its own waits in a panel under the row, and
the reader opens it with the control at the end of that row
(mockups/components/table section 4). It is not a device for the phone: a long
value is shown this way on a wide screen too, instead of stretching the table
around it.

Such a field is marked where the columns are declared — `detail: true` on
`HilosTableColumn` — and not listed a second time somewhere else. A second
register of the fields of one table would be two places to keep in step, and
nothing would catch them drifting apart; the card next door is built from the
declaration for the same reason.

**A marked column leaves the row entirely.** It is not in the header, takes no
width in the row, and offers no sort control — there is no header to click. It is
not in the card's main set on a narrow screen either: the card expands to it,
rather than carrying it in its body. What the column keeps is its label, which
becomes the label of the field in the panel, and its place: the panel holds the
fields in declaration order, and there is no second answer to that question.
The framework draws the cells from the columns left standing in the row, and a
marked one is simply not among them.

**The framework owns the panel, the page owns its values.** The room under the
row, the order of the fields, their labels, the control and its accessibility are
the framework's; every value comes from the page, exactly as the content of a
cell does, and in the same form in each view. Vue takes a named slot per field,
`#detail-<key>`. React takes a map of renderers by column key, the prop
`details`, `{ lastError: (row, rowKey) => … }`. Angular takes one `ng-template`
per field marked with the `hilosTableDetail` directive and the column's key,
`<ng-template hilosTableDetail="lastError" let-row let-rowKey="rowKey">`,
collected through `contentChildren`. Each is handed the row and its key, as a
cell is. "The page drew nothing" reads as the absence it is — no slot, no key in
the map, no marked template — and shows a dash rather than an empty line, which
would read as "there is no value"; a renderer that returned nothing is not that
absence.

**On a narrow screen the panel is inside the card**, opened from a control in the
head of it and drawn between the fields and the controls — it goes on with the
very pairs of label and value the fields above are, while the controls and the
bar of the row's own work stay the bottom block. It is one state, held on the row
by the controller, and one pair of words; what it is NOT is one id — the card
mints an id base of its own, both branches standing in the document at once and a
borrowed id breaking the tie between control and panel on both.

**The state lives in the controller and goes with the window.** `expandRow(rowKey,
expanded)` takes the state the row is going to rather than toggling — the view
already draws it off `expanded` on that row — and a placeholder is refused, there
being no values under it to unfold. Any number of rows may be open at once: a
reader opens two records precisely to compare them. A search, a filter, an order
or a page turn closes every panel, through the very `changeWindow()` that clears
the marks; a key that leaves the window loses its panel and comes back collapsed.
A live update does NOT close a panel — showing the new value is what the open
panel is for — and neither does a pending change, which is about the place of a
row and not about what the reader opened. An APPLIED removal does close it: what
is left in that slot is a placeholder.

**A row with nothing to open gets no control** (HIL-1477). By default every live
row has a panel — the same declared fields for each. A table whose panel would be
empty on some rows says which ones have something, with the controller option
`expandable: (row) => boolean` over the resolved row; each displayed row carries
the answer as `expandable`, and the three view kits draw the control only where it is
true, in the row and in the card alike. `expandRow()` refuses to open such a row.
A row that STOPS being expandable while open — a live update took its last
correction away — closes, and its key leaves the open set at once: when the row
has something to show again it gets its control back but does not open by itself,
because nobody opened that state of it. The predicate lives in the controller and
not in the frame, because the frame knows no row type; the names tables of the
i18n section use it so that a language without a base name or without a locale
of a country shows no chevron.

**A field can take the whole width of the panel.** `detailWide: true` beside
`detail: true` on the column puts the field on a row of the panel's grid of its
own, on every screen — for a value that is a list of its own, such as the locale
corrections of a name — instead of its third of the row. In the card on a narrow
screen it puts its label above its value rather than beside it. The views do it
with Bootstrap classes alone (`col-md-12` is declared after `row-cols-md-3` and
wins over it); without `detail` the flag is not read, and a table declaring
neither flag nor predicate is drawn exactly as before. No `data-id` is new.

## Custom filters and search-as-filter

- **Project filters are extensible.** The framework does not know in advance what
  backups, deliveries, or orders are filtered by. It owns the place in the bar
  and the shapes available — a dropdown, a date range, a toggle — and the page
  declares which filters its table has.
- **A server-backed table applies filters on the server.** They ride to the
  backend as one open map and become query conditions there. Filtering only the
  current window locally would make the count, the pages, and the live
  classification lie at once. The License Dependencies view is a narrow local
  adapter over the complete build-time inventory: it applies the descriptor's
  filters to that full snapshot and synchronously ingests the complete result.
  That view needs no `HilosConnection` or server table frames; this local path
  does not change the server-backed table contract.
- **Search is a filter, not a framework feature.** There is no framework page
  search and no command palette. A keystroke is an explicit window change →
  loading → the backend returns the window, the same path as any sort or
  paginate (debounce is an implementation detail).
- **The table declares which of its fields the search reads**, the way it
  declares its sort vocabulary: `searchableFields()` is a `wire field => column`
  map, and one declaration serves every path — the ORM window, a table's own SQL,
  and the in-memory filter. An empty declaration is a full one and means this
  table has no search: a term arriving at it is refused out loud, because both
  silent answers (the same window back, or an empty one) look like something else
  that already happens.
- **A match stays a substring one and costs a full pass.** The term is compared
  with `%term%` over the declared fields joined by OR, so no index is under it and
  the whole set is read on every window. That is deliberate and named: the
  declaration is what a future index would stand on, and until then the promise is
  the fields, not the speed. Wildcards a reader types stand for themselves.
- **One exception: a star in a field declared as a mask.** An entry of the map
  is the bare column or a `TableSearchField` naming the column and how it is
  matched; `TableSearchField::mask()` makes a term carrying `*` match the whole
  value, the star standing for any run of characters, the empty one too. A term
  without a star is still a substring. Every path reads the entry through
  `TableSearchField::of()` and the term through `TableSearchTerm` — a pattern in
  memory, `LIKE` with `*` → `%` in SQL — so the star means one thing wherever the
  rows come from. Applied to the stream name of the log keys screen (HIL-1099).
- **A facet is a number beside a filter option**, not a filter of its own: it
  says how many rows would remain if that option were chosen, and the server
  computes it in one grouped query rather than by trying the options. On a large
  set a facet obeys the same ceiling as the total.

## What applies at once and what waits

The boundary is one: **a change to a value inside a row applies at once; a change
to the membership or the order of the rows waits for the reader.** A row waiting
to move keeps its displayed fields and slot together until Apply.

| What happened | What the table does | Why |
|---|---|---|
| A value changed in a shown row and the row stays in its displayed slot | applies **at once**, highlighted, raises no badge | The row remains in place. |
| A field changed that no column renders, and the row keeps its place | **nothing at all** | The delta compares the rendered row, not the entity. |
| The edit moves the row under the current order | **waits**, the row is marked *will move* | A move is movement under the reader. |
| Another edit keeps the destination of a pending move | **waits** with the same *will move* mark | The delivered destination is still waiting to be applied to the displayed window. |
| The shown row was deleted or left the filter | **waits**, the row is marked *will leave* | Same: its place in the list changes. |
| **The reader's own** create or edit | applies **at once**, taking the place the sort gives it | They pressed the button and are looking at the result. |
| Somebody else's new row | depends on where it lands — see the next section | It may appear by itself only where it moves nothing. |
| Somebody else's edit brings in a row the window does not hold | announced when it lands inside the window or at the tail of a last page with room; nothing above | The reader has not seen it here; F5 would show it. |

A pending move clears when the delivered facts establish that the row stays on
the same side of each neighbor still in the delivered window and when its
complete projection and freshness match what is shown. A later delivery or
departure can establish that return. An unresolved side of the row keeps its mark. An unresolved pair of
other rows does not prevent the return. The projection includes the values
row actions read.

The rendered-row test decides the **value** outcomes only. Place is judged
separately and wins: a field the table does not render can still be part of the
sort key, and a change to it moves the row. That is a move — it waits like any
other — and staying silent about it because no cell would look different is
exactly how a window drifts away from the set. Leaving the set is judged the same
way, on the whole row.

A field a cell reads and no column names is a field whose change never reaches the
screen, and nothing reports it: the row simply stops refreshing that value. That is
why `reads` names what the dialogs a cell opens read from the row, too.

On the wire, `table_viewport_delta.kind` distinguishes
`row_updated` (a value in the last delivered slot), `row_moved` (a move), and
`row_removed` (gone from the window or set). `row_stale` carries freshness marks.
The server compares each edit with the last order it delivered to the
subscription. If a foreign `row_updated` arrives for a row with a known move
still pending, the controller replaces the queued body. A foreign removal
keeps the displayed fields until Apply, including when it carries a fresh
body for the focus. The scope's entity store and any open row focus keep
receiving the latest fields, and a removal without a body clears the focused
row.

**The reader's own change is the only exception to the gate.** The tab that made
an edit shows the fields from the server's `own` echo immediately. An own
`row_moved` with a position takes its delivered place when accepted neighbors
locate it. An own `row_updated` for a row with a pending positioned move
uses the same placement rule and clears its move. A neighbor whose position
agrees with the display can locate the author's row while its own fields still
wait. When the delivered order leaves the destination ambiguous, the author's
fields land in the displayed slot if it fits the proven sides of the accepted
neighbors. A slot outside those bounds moves only to the nearest proven edge
while the intervening order remains ambiguous. A move without a position
updates its body in its displayed slot. A later ranked delivery can establish
the relative place. In a window with confirmed sorting, a value update establishes
a computed position when the server's recorded index for that row is known.
An unpositioned move keeps that recorded index while leaving the computed position
unresolved. A snapshot establishes the recorded indexes of the rows it carries.
A create whose key the server mints rides `table_viewport_own_create`, which
carries the new occurrence's index and the boundaries of the reselected window.
The reselect may reorder existing rows even when their membership and prior
indexes were known. When the delivered membership is complete and only one
recorded index is unclaimed, it belongs to the remaining key. A sorted value
update can use that index to confirm the key's computed position. A later
positioned move establishes its own recorded index. An extraction with no
recorded index uses the unclaimed slots to decide which surviving indexes shift
and which lose their proof. A tail append establishes the new occurrence's index.
An append reporting an exact total of one restores proof of complete membership
when the accepted window had an exact total of zero and no delivered live keys.
Placeholders and rows waiting for a delivered removal can still occupy displayed
slots. A count alone carries no new key.

**There is no second exception, and no mechanism for one.** A backend used to be
able to declare an ordinary mutation *live* and have it step around the gate; the
only thing that ever did — a row reporting work in progress — is no longer a row
at all (see *Showing work in progress* below), so the flag went with it. It is
gone from the mutation a table builds, from the `table_viewport_delta` frame, and
from the client that read it: a table that wants something shown outside the gate
declares a **bar**, not a row that claims not to be one.

## Where an arriving row lands

A new row somebody else created is judged by **its place in the current order**,
not by the end of the list. Four outcomes:

| Where it falls under the current order | What the reader sees |
|---|---|
| **At the end of the window**, when the server finds room, `reachesEnd()` holds and the server's live `hasRowsAfter()` is false or unknown | it **arrives on its own** (`table_viewport_append`) without moving any row |
| **Inside the window**, between shown rows | it is **announced** — inserting it would shift everything below |
| **Above the window's first row** | it is **announced** — otherwise the window would silently drift from the set |
| **Below the window**, on a later page | the shown rows stay put. While the new count is exact, `table_viewport_count` carries `hasRowsAfter: true`. [Above the ceiling](#above-the-ceiling) the count gives no new edge. |

A window that shows no row is judged against the place right before it, as its
build named it: a row not below that place is *above* the window, and a window
built from the start of the set has nothing above it. A window built empty, or
built by a source that does not report its surroundings, has no such place to
compare with: it takes a row only at its tail, and otherwise only the count
changes.

*Inside* and *above* are judged against the rows **shown**, and neither says
what Show will do with the row: Show asks for the window again at the same
address (*The viewport descriptor*), so the address decides, and each of its
three forms decides differently (HIL-1026):

- **Rows after a key** — the first window taken from the start of the set
  or a window requested after the preceding window's last anchor. A row
  that fell before the key stays outside, and the window's rows stay where
  they are. A row that fell after it — inside the window, or above its first
  shown row but still after the key — comes in: the rows below it move down by
  one, and on a full window the last leaves for the next page.
- **Rows before a key** — for example, Back from the first anchor of the
  current window. A row above the first shown row stays outside,
  and the window's rows stay where they are. A row inside the window comes in:
  the rows above it move up by one, and the first leaves for the previous page.
- **A page number** (`pageIndex`), where the server skips whole pages. Any
  row above the first shown row moves every row of the window down by one: the
  last row of the page before comes in at the top — or the new row itself, when
  it fell right before the first shown row — and on a full window the last
  leaves for the next page. A row inside the window comes in as in the first
  form.

The rule is not "new rows never appear at the top". It is **a new row appears by
itself only where its appearance moves nothing**. For a newest-first list that is
never; for an oldest-first list it is almost always the tail. The edge of the
list is beside the point — what is computed is the place in the current order,
which is why the order has to be total.

A window with a search or a filter is judged the same way, but only after the
row source has said the row is in its set (`containsRow`, the same question the
count asks — see *What moves the count while the window sits there*). Placing a
row that is not in the set against the rows that are would invent a place, so
the set is settled first and the order second; a row outside the set reaches
that window as nothing at all. A window served without an order, one showing a
row whose place is not known, and a filtered window whose table cannot answer
the question, cannot read a place: the row reaches them as the count only.

**A row an edit brought in** is judged by the same place (owner's decision,
25.09.2026, HIL-1140). A row the window does not hold that an edit put inside
the window, or at the tail of a last page with room, is announced by the same
frame as `inside`, with the total unchanged, and never arrives on its own: a row
that left the page earlier may still stand on the screen with its mark, and
would stand twice. Above the window there is no announcement — without its past
the row may have stood there before the edit too. For an unfiltered ordered
window with a known live edge, a row moving below it can change
`hasRowsAfter` from false to true at the same exact total. A row moving
above or inside when the live edge was true triggers a recount at the end
of the batch (HIL-1160). With a filter the source must say the
row is in the set; without one, only the table's own "not in the set" keeps
the window silent.

## Announcing what the window cannot show

What the window cannot admit — a created row, or one an edit brought in — is
announced rather than dropped, and the announcement is a count, not a list of
rows.

- **The core accumulates announced rows as a number**, keyed by placement, and
  sums the two; the framework's view draws one bar with the sum and no word of
  place ("N new rows"), wherever the rows fell, and never the rows themselves. A
  word of place would not tell the reader what Show does — Show always asks for
  the window again at the same address, and a row announced *above* may come
  into it (HIL-1026).
- **Show is an ordinary window change.** It re-asks for the window with the
  current filter, sort, and address. What was waiting is discarded, and the window
  that arrives is identical to a cold load. This is the same authoritative path
  as any explicit change — see *The window changes only by explicit user action*.
- **A dropped connection resolves the same way.** Filter, sort, and page come
  back, everything that accumulated before the break is gone, and the arriving
  window is the truth.
- **Show can change the range without changing the rows.** Suppose a window
  of ten held rows 11–20 of 20 and a row arrived above its anchor. After Show
  the same rows occupy 12–21 of 21. The reported `rowsBefore` of 11 places
  the first row on page two of three. Next is disabled because the server
  says `hasRowsAfter: false`. Back is available because `hasRowsBefore` is
  true and the window has a first anchor (HIL-1093).
- **Where Show changes the rows, they move by one** — down or up, as the form of
  the address says (see *Where an arriving row lands*). That movement happens on
  the reader's press, which is exactly where the waiting rule lets the list move
  (mockup `components/table`, section 3: when the membership or the order of the
  rows changes, the list waits for the person); under a reader who pressed
  nothing it never happens (HIL-1026).

The announcement travels as `table_viewport_announce` with `placement` set to
`above` or `inside`. See [the frame list](#backend-contract-surface-the-gate).

When a row the window does not hold is deleted, the server
sends `table_viewport_unannounce` (page, tableKey, rowKey) and the core takes the
key back from whichever place holds it, so the bar names rows Show will actually
bring. The server keeps no memory of what it announced to whom, so the frame goes
to every window that does not hold the row; a key the core was never told about is
dropped without touching the bar. The frame carries no count: the total of the
delete travels separately on `table_viewport_count` when the total or the
live edge changes. The unannounce goes immediately, even when the count
awaits [a recount](#what-moves-the-count-while-the-window-sits-there).
Each edit that leaves an announced row inside sends
its frame again, and the core counts the key once;
a row a later edit takes elsewhere is not taken back and stays on the bar until
Show — only a delete has a mirror.

## Apply

Apply resolves the waiting moves and removals on the rows already shown.

- **Moves** show their latest delivered bodies. Each named destination is a
  rank among live rows at the time of delivery. Later moves and departures can
  shift that rank before Apply. A move without a named destination updates
  its values in its existing slot among the retained rows. Apply preserves that
  slot on later applies while its placement remains unresolved. A rank
  delivered for another row can establish its position or prove a crossing
  of its shown slot. Apply then orders the participating rows in their live
  slots, leaving departed and unresolved slots in place. Apply places
  positioned rows around the retained slots using their proven sides, keeping
  the shown order of unresolved pairs where it fits those sides. A named rank still
  applies to the server's sequence of delivered keys. The rank and earlier
  deliveries can establish sides outside that sequence, including after a
  neighbor with an unknown position departs. The order evidence lives with the
  accepted window through Apply and requests for a replacement. An accepted
  snapshot replaces that evidence, and a matching refusal clears the rows and
  their evidence. Sort evidence belongs to the server's descriptor and can
  survive the refusal. A subscription snapshot and a standalone answer both
  name the sort of their delivered rows, including any default the table
  supplied or any order it stripped. A standalone answer without a request id
  also describes its own rows. A move can establish the sort evidence where
  an internal ingest did not supply an order. Value updates can confirm a
  computed position once both its sort and that occurrence's recorded index
  are established.
- A **removal** leaves a **data-free placeholder** in the row's slot until the
  replacement window arrives. An Apply consisting only of removals leaves the
  remaining live rows in place. Apply does not move the window, pull a row up
  from the next page, or collapse the list. The placeholder shows the existing
  framework reason: `deleted` says "Removed", `moved_out` says "Moved to another
  page", and `left_set` says "No longer in this list". The departed slot keeps
  its row key, occurrence and reason, plus numeric geometry; it keeps no source
  row or rendered slot payload, detail values, selection state, focus target, or
  progress payload. The placeholder carries no bar itself, but the bar of its key
  lives on in the core until the work ends or the server says the row is deleted
  (P-1090). It is not a live member, a selection/detail/focus target, or
  capacity for the window, and the local entity store is not cleared. A
  placeholder over a set that still has live rows elsewhere stays too.

The retained geometry covers the **complete record footprint** in each mounted
projection. The shared `TableProjection` type is `wide | card | tiles`, and one
`TableViewportController` owns their numeric records and layouts by mount,
window, occurrence, and projection. Vue, React, and Angular register all three
projections. Only `wide` owns `TableColumnTracks`, so Tiles never changes
table-column widths. The wide projection includes the main row, work, detail,
and all gaps; the card projection includes its whole card, border, padding, and
outside gap once, preserving fractional CSS pixels. `TableProjection` is
re-exported by the existing core root and `/base` entries from
[`tableViewportGeometry.ts`](../../../framework/frontend/core/src/table/tableViewportGeometry.ts);
it is a DOM projection type, not a server contract.

The main measurement of a Vue or React tile is its complete card, including the
image frame and body. Work and detail are read inside that card and counted
once in the record extent; the card's outside margin and the surviving
Bootstrap grid column's vertical `g-3` gutter are each included once. On
departure the live image, slot values, work, details, and controls leave with
the row. Only the reason and numeric allocation remain. A hidden or zero-size
tile has no usable measurement and cannot overwrite the last allocation. The
tile's inert generic fallback supplies the body reserve when no live
measurement exists. In all three SDKs, hidden twins and projection probes
remain for chrome measurement and the generic fallback/body reserve when a
projection is first displayed, including one that was hidden. Each adapter
measures the rendered `.hilos-table-record-space > span` and passes its height
with chrome and gap as the allocation floor; the probes do not provide a
preliminary floor for a live row. A tall reason can therefore make its
placeholder taller when the row departs. React's tile probe stands in a
Bootstrap column of the same grid, holds no picture, row value, or control, and
takes no identifier.

Vue, React, and Angular keep their wide/card state rooms and the full used wide
colgroup under fixed layout; inert stale-mark holders in the header and
state/detail room preserve those tracks, while card geometry stays independent.
All three add a separate tile state room. Angular uses the internal
[`createTableViewportGeometry`](../../../framework/frontend/angular/src/tableViewportGeometry.ts)
adapter; [`HilosTableGeometryTarget`](../../../framework/frontend/angular/src/HilosTableGeometryTarget.ts)
binds real nodes to owner-issued occurrences, and
[`HilosViewportTable`](../../../framework/frontend/angular/src/HilosViewportTable.ts)
commits the root, table, and column-track keys after render. Only numeric
allocations and column tracks survive departure, and only the existing reason
is shown inside the placeholder.

Angular's `tiles` projection measures what its Tiles branch draws. A live tile
is the `.card.hilos-table-tile` that is the direct child of its grid `.col`, and
it is bound as the `tiles` main. Its measurement is the complete card, image and
body together; work and detail are read inside the body and counted once. The
card's outside gap and the `.col`'s vertical `g-3` gutter are each included
exactly once, and the image is never added a second time. A departed tile keeps
that card in its column, holding only the reason and its numeric space. The
inert probe in the tiles branch carries a tile-shaped twin (column, card, body
with the reason twins and the fallback) for chrome measurement and the generic
body reserve when the projection is first displayed, including after being
hidden. The rendered reason's measured height, with chrome and gap, remains the
allocation floor; a tall reason can make the placeholder taller when the tile
departs.

A foreign deletion (`deleted`) removes row-progress content immediately. If work
was still visible, pending state keeps only its numeric work reserve; Apply
combines that reserve once with the main row, detail, and gaps without
double-counting the work or its gap. Work that ended before departure is not
restored, and a later work-end does not shrink the placeholder. A row that left
the window or the set (`moved_out`, `left_set`) keeps its bar and gets no work
reserve: the layout measures the placeholder's room together with the bar on
Apply.
Live values and work on surviving rows continue to update; own removals remain
immediate, and permitted own moves or placements may still reorder the window.

`TableViewportController` is the sole numeric geometry owner and exposes a
read-only geometry registration facade. Geometry is identified by mount, window,
occurrence, and projection; a live measurement also carries its layout
generation. Reusing a row key in a new snapshot creates a new appearance. The
synchronous `withPresentationUpdate<T>(change, update)` boundary captures every
affected mounted projection and the wide column tracks before the first
destructive write, including normalization and row-progress removal. The
optional `TableWindowSink` / `TableWindowDescriptorSource` hooks and
`HilosConnection.withTablePresentationUpdate` wrap `rememberPageFrame` and all
`projectSignal` listeners for `page_response`. The guarded direct
`PageSubscription` entry and `bindTableViewport` normalize/store paths use the
same boundary. Direct row/window controller inputs are protected too. Nested
calls share one capture and unwind it in `finally`. `ResizeObserver` refreshes
live measurements after publication. It is not the pre-departure capture, and
stale layout tickets are rejected. The local presentation boundary does not
change listener order, the reactive engine, wire/DTO/routes, or authentication
guards and recovery.

For Q1=A, a usable capture in either projection remains allocated across layout
changes and only grows to fit the currently readable reason plus its shell and
gap. A projection with no usable capture gets the empty absolute `py-4` (`3rem`)
fallback block in the inert projection probe plus shell and gap on its first
visible display, latched in CSS pixels. Later font/rem/width changes do not
recalculate that fallback, and a smaller reason floor never shrinks a grown
allocation. A wide extent is not transferred to a card. Allocations stay until
the replacement window or controller lifecycle releases them; there is no timer,
compaction, or page-size cap.

The mounted Vue
[`useTableViewportGeometry`](../../../framework/frontend/vue/src/useTableViewportGeometry.ts)
and React
[`useTableViewportGeometry`](../../../framework/frontend/react/src/useTableViewportGeometry.ts)
hooks own their native DOM refs and observers and release them with the mount.
The Vue and React hooks observe the tile image/body, work, and detail parts.
Angular uses a per-controller internal adapter; its synchronous capture still
runs through the controller's existing `geometry`/`withPresentationUpdate`
boundary before destructive publication. `HilosViewportTable` commits the rendered
root, table, and column-track keys from `afterRenderEffect`, while `ResizeObserver`
refreshes the live cache after publication. A view switch invalidates only Tiles;
Vue and React schedule that invalidation from the selected view, and Angular does
it in the after-render commit before measuring the committed branch. This leaves
wide tracks, calibration, and the pending wide ticket in place. A wide/card change
keeps the existing handoff: publish without fixed tracks, measure the new auto
layout, then commit its tracks. No projection is invalidated by image load: Vue
and React have no image-load handler, and Angular installs no capture listener.
Image content stays in the 4:3 frame; `ResizeObserver` still notices real box-size
changes. Adapter disposal releases its geometry registration, observers,
listeners, and focus fallback when the controller is replaced or the table is
unmounted.
A hidden or zero-size projection supplies no measurement, does not reveal
departed content, and cannot overwrite a positive allocation. Inert measurement
holders contain no row data, IDs, or
focusable controls. DOM focus return is separate from the server's `focusRow()`
hold. `captureTableFocusReturnTarget()` in
[`tableFocusReturn.ts`](../../../framework/frontend/core/src/dom/tableFocusReturn.ts)
uses an explicit `data-hilos-focus-return` marker and the current row plus its
projection as the logical address. It resolves only one available matching
control in that same projection. If that projection is hidden after a switch to
Tiles, or the target disappears or is ambiguous, the hidden table/card does not
receive focus: focus returns to the visible search or otherwise the table root.
A focus choice made during the update is preserved. The projection identity and
DOM marker are browser-local and add no server signal, route, or DTO contract.
Static fallback geometry in the CSS layer preserves the `3rem` minimum height of
an empty `.hilos-table-record-space`
(`:not([style*='--hilos-table-record-px'])`) in the sanctioned Vue
[`hilos-styles.scss`](../../../framework/frontend/vue/src/hilos-styles.scss) and
React [`hilos-styles.scss`](../../../framework/frontend/react/src/hilos-styles.scss)
files and Angular's
[`hilos-styles.scss`](../../../framework/frontend/angular/src/hilos-styles.scss).
For the inert probe, the CSS layer retains only the measured width and
`border-collapse: collapse` of the wide probe (`.hilos-table-room-wide`), while
the rest of the probe styling is moved to Bootstrap utilities in the templates
of all three SDKs. Validated fractional measurements pass through numeric CSS
custom properties. Each adapter subtracts the measured card-body chrome and
outside gap from the retained extent before publishing the inner record-space
height. The shared Sass rule applies that height without a second subtraction;
Bootstrap keeps the shell and gutter around it. The generic `3rem` fallback
occupies only the inner block. Bootstrap supplies the grid, 4:3 ratio frame, and
spacing; only measured numeric values travel through `--hilos-*` properties.

Each adapter compares two independent signatures: one for wide/card and one for
Tiles. Shared root width, zoom, and typography contribute to both. That shared
part also includes the language of the nearest ancestor that carries a `lang`
attribute and the table's computed direction. The ancestor attribute observer
also watches `lang` and `dir`, so a language change without a reload releases
the table the way a font change does. The wide/card signature tracks its wide
layout environment. The tile's measured width, grid column count, tile-specific
font and zoom, and grid gutters contribute only to Tiles.
The probes read actual boxes rather than inferring columns from breakpoints, and a
hidden grid reads as zero. A signature change invalidates its associated
projection or projection pair. Column-key changes and completion of a relevant
shared-font load retain the existing full invalidation across projections. Resize,
mutation, scheduled measurement, and each framework's committed measurement apply
the same split.
Observer tickets and record readers stay tied to their controller mount,
window/occurrence, and projection; callbacks held by a replaced controller or old
record cannot publish a measurement into the new presentation.

Search, filter, order, page, Show, and refresh invalidate the prior window
appearance. Replacement snapshots, reconnects, refusals, and resets replace its
geometry records; controller replacement or unmount also disposes the old
measurement registration. While a replacement is delayed, the outgoing
data-free presentation may keep its numbers, but never its row payload.

Counts update immediately and independently of Apply. A count of zero does not
discard pending values or retained slots, and it does not request a replacement
window. After the final removal is applied, the body remains `rows` with the
truthful zero count and `0–0` range until that window is replaced; there is no
empty tile or no-op Apply. The Vue, React, and Angular
[`HilosTableFooter`](../../../framework/frontend/angular/src/HilosTableFooter.ts)
components stay visible for `rows` and `empty_page` even when `firstRow` is
zero. An eligible unfiltered tail append may follow
retained slots; those slots are not live members and consume no capacity.
Existing append/own-create deduplication,
fresh occurrence identities, anchors, and own-create edge eviction determine
the live window and range. Search arrivals still follow the table's existing
membership classification. Bots' inherited `containsRow()` returns `null`, so
an arrival under search may update the count only. A
`table_viewport_announce` changes only the count and the live room; Show requests
a new window, and Apply does not Show.

The shared core retention/ingress mechanism and independent wide/card/tiles
geometry owner are built. Vue, React, and Angular render and measure all three
projections. The shared core also declares and validates text-height policies.
Vue and React render the declared text and parts regions. Angular renders
ordinary text and public parts regions in its wide/card/tiles projections using
the shared Sass catalog, exact record readers, and full-footprint geometry.
React's text and parts renderer reads a tile's fields through the same
`HilosTableValue` as its table and card, with `tiles` as the projection.

**Apply never brings a row in.** An announced row arrives through Show, which is
a window change and not an Apply; a row that qualified for the tail was live from
the start and never waited. Whatever Apply resolves was already on screen.

Opening an edit or delete dialog resolves what waits on that row first —
`focusRow`, which also takes the row into focus (next section), or
`applyAndResolve` where nothing follows the row — so a dialog never opens on a
row whose removal has already arrived.

### A row an open dialog holds in focus

A dialog that edits or deletes a row keeps the row in focus. A delete dialog
keeps the text it opened with as a snapshot, while `focusedRow` follows the
live row for the window's checks; that row can change under it as another tab
renames it, moves it under the order, takes it out of the search, or deletes
it. The gate above answers none of that for the dialog — a move or a removal
waits for Apply, and a row that left the window is a row the server stopped
sending. So the dialog takes the row
**into focus**: `focusRow(key)` on open (it resolves what waits on the row
first, exactly as `applyAndResolve` does, and returns the fresh row or `null`
when there is none to open on), `releaseFocus()` on close, and `focusedRow` to
read the row as it stands now. A table whose rows open such a dialog wires
`sendFocus` beside `sendRendered`; opening a dialog over a table that did not is
a programmer's error and throws.

What the focus buys is on the server. The tab tells it which row it holds
(`table_row_focus`), the server keeps that beside the tab's facets — not on its
window, whose rows take part in the places of their neighbors — and follows the
row for this tab wherever it goes:

- while the row is in the window, nothing changes: the window's frames carry it;
- the change that takes it out of the window (`row_removed`, `left_set` or
  `moved_out`) carries the row's body for the tab in focus, and a change to a
  row already outside the window travels the same way — the screen gates the
  frame as before, the dialog reads the body at once;
- a row deleted, or gone from the table's **own** set — the set with nothing of
  this reader's search or filter narrowing it — travels without a body, and the
  server lets the focus go: that set is the boundary of what a tab may read,
  and past it the dialog is told "deleted".

The screen under the dialog is not touched by any of this: the gate holds what
it held, the badge and Apply mean what they meant, and nothing about the window
the server remembers changes. Only the dialog reads the body.

The core re-sends the focus with every window it receives, and the server
answers a focus only when the row is outside the window it holds — with the same
frame as above. That one rule closes both the race (the row left while the focus
frame was in flight) and the reconnect (the row changed while the connection was
down: the page's answer brings a window, the focus follows it, the body comes
back). One row is in focus per table per tab; a second `focusRow` on the same
table replaces the first.

## Declared text height and reading

The existing `HilosTableFrame` has `rowHeight?: HilosTableRowHeight`, and the
existing `HilosTableColumn` has `heightContent?: 'text' | 'parts'`;
`HilosTableColumnOf<TRow>` inherits the same column field. There is one table
declaration. Its policy type is:

```ts
type HilosTableRowHeight =
  | { readonly mode: 'content' }
  | { readonly mode: 'lines'; readonly count: HilosTableLineCount }
  | { readonly mode: 'height'; readonly rem: HilosTableTextRem }
```

The line catalog is 1 through 12; the rem catalog is 2, 3, 4.5, 6, 9, and 12.
The one fallback is an omitted or `undefined` `rowHeight`, which normalizes to
`content`. Unknown modes, extra or incompatible keys, missing `count` or `rem`,
non-finite or non-number values, and values outside the catalog throw `TypeError`;
nothing is rounded or clamped. The controller gives every view branch the
normalized policy through its frame state. The same validation runs when a
dynamic column declaration changes. A limited policy needs at least one
participating main-text column. Detail columns, the actions column, and card
badges cannot declare `heightContent`. A structural change to participating
text/parts columns captures and retires the live layout in both projections;
departed numeric allocations remain unchanged.

`content` leaves text at its natural height and adds no SDK reading control or
reserved control room. `lines` reserves the declared number of line-heights even
for short or empty text. `height` sets a rem-sized reading window for the main
text; the outer row or card still sizes from its contents, and the preset does
not set the outer box height. Controls, badges, labels, detail,
work, and hidden value marks stay outside that window. Calls without either
declaration keep the intrinsic render, `renderedKeys`, and wire behavior already
in use.

Vue, React, and Angular `text` modes accept ordinary inline cell content. Each
checks the rendered DOM descendants and their computed display; unsafe content
stays intrinsic and receives a diagnostic in development. Before the first
positive DOM check, content gets wrapping only, never a cap. `parts` mode uses
the public `HilosTableText` component with `value: Hideable<string>` for the main
text beside unconstrained content. React also exports `HilosTableTextProps`,
whose only prop is `value: Hideable<string>`. The React component and its props
type are re-exported from the existing root and `/base` entries. Angular exports
the standalone `hilos-table-text` selector from its root and `/base` entries;
its only public input is required `value: Hideable<string>`, with the height
policy coming from the frame. A limited parts value has exactly one such text
region. It has no arbitrary child-slot API: the parts context is internal to
the SDK. A page uses the ordinary `HilosViewportTable` cell renderer;
`HilosTableValue` and its context are internal mount machinery, not project
components. In React, for example, the frame declares the participating column
and row-height policy; a controller constructed with that frame is rendered
through the usual cell renderer, which puts the text beside metadata:

```tsx
import type {
  Hideable,
  HilosTableFrame,
  TableViewportController,
} from '@hilos/core/base'
import { HilosTableText, HilosViewportTable } from '@hilos/react/base'

type Row = { readonly name: Hideable<string>; readonly metadata: string }

const frame: HilosTableFrame = {
  rowHeight: { mode: 'lines', count: 2 },
  columns: [{ key: 'name', label: 'Name', heightContent: 'parts' }],
}

function Rows({ controller }: { controller: TableViewportController<Row> }) {
  return (
    <HilosViewportTable
      controller={controller}
      cells={{
        name: (row) => (
          <div className="d-flex gap-2">
            <HilosTableText value={row.name} />
            <span>{row.metadata}</span>
          </div>
        ),
      }}
    />
  )
}
```

In Angular, import `HilosTableCell`, `HilosTableText`, and
`HilosViewportTable` from `@hilos/angular/base`. The project keeps its ordinary
`hilosTableCell` template and places the public text component beside its other
content:

```html
<hilos-viewport-table [controller]="controller">
  <ng-template hilosTableCell="name" let-row>
    <hilos-table-text [value]="row.name" />
    <span>{{ row.metadata }}</span>
  </ng-template>
</hilos-viewport-table>
```

Internally, `HilosTableValue` reads only the controller's existing `frame`,
`expandedText`, and `expandText`, plus the exact-record reader, column key,
field label, `heightContent`, and projection; its context supplies the policy,
record scope, and parts-region registration. An empty declared text region still
reserves its preset. A missing card renderer creates no field. A hidden value
renders only its mark; its text is never stringified or disclosed. Under a
limited policy, the mark stays outside the cap while an inert empty region keeps
the preset's minimum reserve, without a reading control.

Angular's internal `HilosTableValue` stamps the project-declared
[`HilosTableCell` template](../../../framework/frontend/angular/src/HilosTableCell.ts)
with `NgTemplateOutlet` and an explicit child injector whose parent is the
current injector. That is where the internal text context is provided: a
provider around projected content alone would not reach a template declared by
the project. `HilosTableText` requires a valid `parts` context and throws
`TypeError` when it is absent or declares another `heightContent`. After the
projected template finishes rendering, a limited parts cell must have exactly
one registered `HilosTableText` region or it throws `TypeError`. Registration
is idempotent. Each text component unregisters with
its `DestroyRef`; the adapter releases the old DOM binding and rebinds to the
current controller, record, column, and projection after render. The wrapper
destroys its parented injector with its own `DestroyRef`. The internal token
and context are not exported, and the existing `{$implicit, rowKey}` cell
context does not gain fields. See
[`HilosTableValue`](../../../framework/frontend/angular/src/HilosTableValue.ts),
[`HilosTableText`](../../../framework/frontend/angular/src/HilosTableText.ts),
and [`hilosTableTextContext`](../../../framework/frontend/angular/src/hilosTableTextContext.ts).

The core root and existing `/base` entry re-export from one source module and
expose `HilosTableLineCount`, `HilosTableTextRem`, and `HilosTableRowHeight`,
plus exactly two runtime helpers:
`hilosTableRowHeight(value: unknown): HilosTableRowHeight` and
`hilosTableTextClass(height: HilosTableRowHeight): string`. Each helper has one
function identity across those entries, and the types are exported through both.
The public `HilosTableText` export likewise has one component identity from the
existing Vue, React, and Angular root and `/base` entries; no package subpath
was added, and each `/base` closure remains free of admin implementations.

The controller exposes
`expandedText: ReadonlySignal<ReadonlyMap<number, ReadonlySet<string>>>`, a
read-only map from geometry occurrence to open column keys, independent of
row-detail expansion. `expandText` takes a `TableGeometryRecord`, a column key,
and an expanded boolean; it accepts only the geometry owner's exact current
record. Vue and React's existing `useTableViewportGeometry.recordReader` captures
the registration, mount, window, occurrence, and projection identity and returns
`null` when that record is no longer current. Angular's internal
[`createTableViewportGeometry.recordReader`](../../../framework/frontend/angular/src/tableViewportGeometry.ts)
does the same over its existing registration, with
[`HilosViewportTable`](../../../framework/frontend/angular/src/HilosViewportTable.ts)
providing the current `isTextRecordCurrent()` predicate. The reader returns the
owner-issued record identity; it does not reconstruct a record from row fields
or create a per-cell geometry registration. In React, the reader is created
from a committed geometry snapshot, and `HilosViewportTable` supplies the
controller's `isTextRecordCurrent()` predicate; the predicate is a read-only
verdict and creates no identity or second geometry registration. A reader made
before its snapshot or before an Angular binding is usable stays `null`; a
later committed geometry revision provides a newly bound reader for the exact
owner-issued record. Reset, refusal, or departure makes an old reader return
`null` immediately, including while the intent map is empty. A fresh occurrence
never inherits intent from a reused row key, and stale identities cannot change
it.

Intent survives live updates, moves, and a pending foreign removal until Apply.
It is cleared at final departure or eviction, on a replacement window,
reconnect, refusal, reset or disposal, and when a column stops participating.
The browser controller owns this presentation preference: it is not row data,
database or RT state, a wire field, persistent storage, or a global cache. On
Apply, the existing synchronous geometry boundary captures the expanded live
DOM before its destructive write; departed records retain numeric geometry
only. Each mounted projection releases its text controls, observers, and DOM
bindings when the record or controller leaves.

Vue, React, and Angular observe both the actual capped window and its one live,
uncapped content node with `ResizeObserver`; mutation observers and exact scope
guards keep asynchronous reads bound to the current registration and record.
The natural content node is observed because font or spacing changes can alter
its scroll extent while a fixed rem window keeps the same box size. Only a
usable collapsed box is measured. Hidden or zero-size projections do not reset
intent or overwrite the last usable overflow result, and expanded natural
content is never treated as a collapsed overflow measurement. There is no
hidden clone, injected probe, or polling.

React registers its parts region in a layout effect after commit and checks the
committed registration count directly, before the state snapshot is published.
Registration cleanup is idempotent, so StrictMode's setup/cleanup replay leaves
the next setup with a fresh binding and the correct region count. The reading
hook binds DOM refs after commit, uses `useId` for the projection-local
text/control relationship, and keeps DOM handles, focus, and the last usable
overflow measurement with that mount. Each command and asynchronous callback
rechecks the exact controller, record, column, and projection scope. Measurement
runs only after commit and for a usable collapsed box; hidden or zero-size
projections keep both intent and the last usable overflow value, and expanded
natural content never replaces that collapsed measurement. Cleanup cancels its
scheduled frame, disconnects observers, removes listeners, and clears callback
tickets, including the callback waiting on `document.fonts.ready`. Rendering on
the server does not need DOM globals or create a geometry registration.

Angular's [`createTableTextReading`](../../../framework/frontend/angular/src/hilosTableTextContext.ts)
connects the controller's existing expansion intent to the exact
controller/record/column/projection scope. Its
[`tableTextOverflow`](../../../framework/frontend/angular/src/tableTextOverflow.ts)
adapter commits DOM bindings only in `afterRenderEffect`, while construction
is safe without DOM globals. `DestroyRef` cleanup cancels scheduled frames,
disconnects observers, removes subscriptions and listeners, and empties stale
callback tickets, including the `document.fonts.ready` callback. The adapter
observes the clipping box and the single natural content node; it never makes
an extra geometry registration. The text/control ID includes its projection;
focus state, DOM refs, observers, and callback tickets belong to that component
mount.

Across Vue, React, and Angular, the reading control is a native button
(`Show in full` / `Collapse`) with `aria-expanded`, `aria-controls` pointing to
its text region, and an accessible name containing its caption and field label.
Enter and Space do not activate the table row or its other controls. An expanded
value keeps `Collapse` after live shortening. After collapse, focus stays on the
same button, which reads `Show in full` and remains until blur even if the text
no longer overflows.

## The count and its ceiling

Both window replies carry `totalCount` and `totalExact`. The controller
derives the number of pages from an exact total and the page size, with a
minimum of one. A capped total reads “500+” and has no page numbers.

A window with a capped count omits `rowsBefore`. Zero would mean the window
starts the set. Where a build gives no place, the controller falls back to
its local page index for display. It estimates the number of preceding rows
as the index times the page size, bounded for an exact count by the space
left in the set after accounting for the shown rows. This fallback has no
say in whether Back or Next is available.

**The ceiling is 500** and is a framework constant, settable by neither a table
nor a project: one behavior always. It applies only to a **windowed** query. A
query with no limit reads the whole set anyway, so its count is exact and free,
and a set already held in PHP memory is counted as it always was — there is
nothing to save there, and reporting a ceiling over a number already in hand
would be a lie.

The count is taken by counting **to the ceiling plus one**. That one extra row
is what tells "exactly 500" apart from "more than 500"; without it an exact set
of exactly the ceiling would be reported as approximate.

### Paging in each direction

**The server decides whether rows precede or follow the window.**
`BrowserContext::buildTableWindow()` records the build and reads
`windowHasRowsBefore()` and `windowHasRowsAfter()` from that record.
`BrowserTableWindow` carries both answers and the served order to either
serializer. When the router defers a page answer's effects, the build goes
on a copy and the subscription adopts its record when the answer goes out.
Neither edge needs another table query.

The server uses the first applicable rule.

1. A zero total closes both sides.
2. A window built empty over a nonempty set has rows on the side opposite
   the request. Reading after an anchor or requesting a numbered page past
   the first leaves rows before the window. Reading before an anchor leaves
   rows after it. Reading from a null anchor or requesting page index zero
   closes both sides.
3. If the build supplied a frame, each adjacent place in that frame proves
   rows on its side. A missing place closes that side, even on a full window.
4. Without a frame, an exact total and a known place give
   `rowsBefore > 0` and `rowsBefore + builtRowCount < totalCount`.
5. Otherwise use the subscription's `reachesStart()` and `reachesEnd()`
   tests on the address and build size. Each end reached closes its side.

**Give each direction one address or none.** Once controls are available,
`TableViewportController.paging` holds `previous` and `next`. A direction
requires both a true edge flag and a usable address. The tab never infers
an edge from the count, window size, sort, page index or number of presses.
The footer and the empty-page buttons read `hasPreviousPage` and `hasNextPage`
from those addresses. `prevPage()` and `nextPage()` send the corresponding
address, so an enabled button always requests rows.

- **Next** asks for rows after `lastAnchor`. Without it, read the request's
  anchor forward or advance its `pageIndex` by one. An empty window requested
  from the start by null anchor has no forward address.
- **Back** asks for the start of the set when a known `rowsBefore` is less
  than one page. Otherwise ask for rows before `firstAnchor`. Without it,
  reverse the request's anchor direction or use the preceding `pageIndex`
  (at least zero). With neither address available the direction is closed.

Keep the last supplied anchors when their rows leave the screen. They hold
the sort values needed to page. Next can therefore skip a new row between
the last remaining row and the departed anchor. Back from the next window
can show it. The server still judges arrivals and recounts against the rows
it currently holds.

**Keep the footer only for `rows` and `empty_page`, including a zero range.**
Hide it for `empty`, `empty_filtered`, `loading` and `unavailable`, even when
`firstRow` is positive. While `loading` shows the skeleton, keep it hidden;
show it again when the accepted window is `rows` or `empty_page`.

Use `HilosTableFooter.paginated` for the whole navigation group. It requires
available controls and at least one destination — Back, Next or a numbered
jump when the exact count gives more than one page. A single counted page
can still have an available direction. With nowhere to go, omit the group
and its wrapper and keep the count.

On `empty_page`, `HilosTableFooter.page` is `null`. Every visible page number
is clickable and none has `aria-current`. Show all numbers up to seven
pages. For a longer run an empty page has no current page or neighbors to
keep, so show the first and last numbers with a gap between them.

### Between windows

The controller publishes the new range and navigation together. A paging
request or a freeze leaves the edge flags in place. Changing the search,
filter or order resets the address to the start and closes both directions
until the answer. A refusal clears the boundary anchors, place and flags.
A catch-up supplies a whole window again.

- A live `table_viewport_count` replaces `hasRowsAfter` only when it carries
  the key. It leaves `hasRowsBefore` alone. **An exact zero closes both
  sides immediately**, even while a row awaits removal or a departed slot
  stays on screen.
- An announcement, an append and a row's departure leave the flags alone.
  When the reader's own creation evicts a row, the controller sets the flag
  on the side it left. A window taken before a key evicts at the top
  (`hasRowsBefore`). Other windows evict at the bottom (`hasRowsAfter`).
- Append and own-create frames supply both `firstAnchor` and `lastAnchor`
  after the change, including null values. Keep the displayed window's
  `rowsBefore` as rows arrive, even when the count changes. The next
  window reports its place afresh.

### What moves the count while the window sits there

Where a single row decides the total, row-level arithmetic settles the count
without re-querying the set. Where one row cannot decide the total (a row outside
the window under search or filter, a table that cannot answer or refused, a mutation
other than create, update or delete, or when the count is already capped past the
ceiling and something other than create arrives), the set is counted again once
at the end of the flush. The question is `containsRow`, and it is asked of the
row source rather than answered from the filter map: two descriptions of one
condition drift apart silently. The same answer decides more than the number: a
created row in a filtered window is placed, and so appended or announced, only
when the source says it belongs to the set (see *Where an arriving row lands*).
The question is put once per change, whichever of the two needs it first.

- **A created row** — one the set did not hold a moment ago. It adds one if it
  belongs to the set, and moves nothing if it does not or if the window already
  shows it.
- **A change or a removal of a row the window is holding** — the window is part
  of the set, so the row was in it. A removal takes one off; a change takes one
  off only if the row has left the set.
- **A change or removal outside a filtered or searched window** can require
  the row's previous values to decide membership. A source update carries
  the changed columns and a delete need carry no row at all. Recount once at
  the end of the flush. An edit that brings a row inside the window can still
  be announced (see [Where an arriving row lands](#where-an-arriving-row-lands)).
- **A removal outside an ordered window with an edge** needs that recount even
  without a filter (HIL-1153). The delete carries no row, so arithmetic can take
  one off but cannot say whether any rows remain after the window. A create whose
  place cannot be read takes the same road. One placed below the window
  gives `hasRowsAfter: true` without another query while the new total is exact.
- **An edit outside a bounded ordered window without a filter or search**
  uses the server's live `hasRowsAfter()` when the window has an edge and
  that value is known (HIL-1160). A row now below the window can turn false
  to true without a query. A row above or inside triggers a recount when the
  value was true. An unknown placement also triggers a recount. The source
  and the table can name different fields, so do this even when the edit
  names no sort field.
- **A table that does not implement the question** answers "cannot say", and
  marks the window for that same single recount at the end of the flush (at most
  once per window per flush, rather than on every change). That is what the default
  is for: a project table that never heard of this contract must not quietly stop counting.
- **A refused question** is logged as an error with the table, page and row key,
  and marks the window for the end-of-flush recount. A silent "the count did not change"
  is otherwise indistinguishable from a source that failed to answer.

Under active search on a large database set, an unresolvable change means a pass
over the database — at most once per flush per window. That cost is accepted
because the reload rule (*F5 is not a way to learn the truth*, line 38) ranks
above economizing queries (owner decision 24.09.2026, HIL-1089).

For a bounded ordered window, `BrowserContext::viewportFilteredTotal()`
can settle the total and `hasRowsAfter` in **one query**. It asks after the
last row the server holds now, with a limit of the number of held rows
plus one. If the window has emptied and still has its frame, it asks after
the place just before it, or from the start if the frame has no preceding
place. Without a usable edge the recount keeps the original query and
reports only the total and its precision.

Report `hasRowsAfter` from that query only with a positive exact count and
either `rowsBefore` or no rows. Rows returned without a place can mean the
source ignored the address. The flag is true if at least one returned row
lies outside the held set, false otherwise.

For a **bounded window without an order**, including a viewer whose order
was removed, `sendViewportTotal()` uses
`TableViewportSubscription::hasRowsAfterByCount()`. With a positive exact
total and a known place from the build the server tests
`rowsBefore + limit < totalCount`. On the first page of size 20, row 21
opens Next if the tab has an address. The server keeps this place through
`withRendered()`. The count frame carries no place.

Keep the server's optional live `hasRowsAfter()` separate from the two
required window flags. `recordTotal()` keeps the last live answer when a
positive exact count omits it and clears it at zero or an inexact count.
`sendViewportTotal()` sends a frame when the total or its precision changes
or a supplied `hasRowsAfter` differs from the recorded value. An unchanged
total can therefore travel with a changed edge.

An ordered window with an edge needs one recount per batch with an outside
delete, even without a filter. Fifty such deletes cost one table query.
In-memory tables count their already assembled set; database tables count the
indexed set (owner decision 26.09.2026, HIL-1153). Filtered windows already paid
that recount under HIL-1089. A window with no filter also pays one recount per
batch in which a row above it was edited while its word was that some follow
(owner decision 28.09.2026, HIL-1160).

### Above the ceiling

When the count crosses the ceiling, the server sends the ceiling and
`totalExact: false`. An inexact count frame omits both `pageCount` and
`hasRowsAfter`. The tab keeps its edge flags. A full last window whose frame
showed no following row keeps Next disabled. If somebody adds a row beyond
that window while the count stays capped, Next can stay disabled until a
new window arrives.

While `totalExact` is false, a create sends no separate count frame. A
removal or update marks the window for recount at the end of the flush.
If the total returns to the ceiling or below, the exact count travels in
`table_viewport_count` with `pageCount`.

Delivery of rows is not affected by any of this. A tail append and an own-create
still arrive over a set whose count stopped at the ceiling; what they carry is
the ceiling with `totalExact: false` and no `pageCount`.

### Jumping by number without an exact count

While the count is inexact the tab hides page numbers and `setPage()` does
nothing. Use a filter such as a date to jump deep into the set. A numbered
address can still survive a change in precision. For an inexact count
`TableWindowPlan::forQuery()` counts a numbered page **from the start of
the set**. An empty window is a legitimate answer.

## Facet counts

A dropdown filter can show beside each option **how many rows picking it would
leave** — "full 412", "partial 88" — and beside "Any" the size of the set with
the filter lifted. The number is there so that a choice is not made blind. It
filters nothing, and the value, the badge, the reset, the search and the footer
behave as they do without it.

**Only the table can count.** The open filter map becomes a condition inside the
table and nowhere else, so the question goes to the table
(`ViewportTable::facetCounts`), which hands its own count of a set to
`TableFacetTally::forFilters`. The tally decides which sets are counted; the table
counts each of them the way it serves a window. A second description of the
`WHERE` written for the numbers' sake would drift from the first, and the drift
would show as a number the window, once picked, does not agree with. The default
answer is null — "cannot count" — and a table giving it keeps a dropdown with no
numbers.

**An option is counted over the set without its own filter**: every other filter
and the search stand, and the filter itself is set to that option. Counted with
the filter in place, every option but the picked one would answer zero, and "how
many would this leave" would have no answer. "Any" is the same set with the
filter lifted and nothing in its place.

**Each count stops at the ceiling** the window's own count stops at, and says so:
`exact: false` is drawn as "500+". A set held in PHP memory is counted exactly,
as its window is. One grouped query over an input cut at the ceiling was
rejected on purpose — its numbers would be the spread of the first 500 rows
passed off as the spread of the set. The price is one count per option, which is
why a dropdown offering **more than 20 options** (`TableConstants::FACET_OPTION_LIMIT`,
`HILOS_TABLE_FACET_OPTION_LIMIT`) is not counted at all: numbers beside some
options and none beside the rest would read as zeros.

Three forms of a number and no more: the count, "500+", and 0 — written, not
left out, because "this leaves nothing" is exactly what the number is shown for.

### Two frames

- **`table_facets`** (client → server) — `{ page, tableKey, facets }`, the option
  values to count, by filter key. The controller sends it when the table's first window lands, if there is
  anything to count — not at construction, where a socket still connecting would
  drop it — and again whenever the options change after that; an empty map drops
  the list. The server keeps the list beside the connection's window
  (`SubscriptionRegistry`) and not inside it: the viewport is rebuilt from every
  window frame, and the list has to outlive all of them.
- **`table_facet_counts`** (server → client) —
  `{ page, tableKey, facets: { <filterKey>: { any: {count, exact}, options: { <String(value)>: {count, exact} } } } }`.
  A filter the table does not count is absent altogether; there is no empty entry
  that could be drawn as a row of zeros.

The counts travel in a frame of their own rather than inside `table_window`: the
view declares its options when it mounts, and the first window has left with the
page's answer by then. The live count of the set travels the same way.

### When the counts are sent

By the server, without being asked again:

- **when `table_facets` arrives** — every declared filter;
- **after a `table_viewport` window, only for the filters whose set moved.** A
  filter's counts move when the search or any *other* filter changed, so changing
  one filter counts all the others again and not itself. A page turn, a new size
  or a new order changes no filter and sends nothing. The first window a table has
  on the connection sends every count;
- **after the `page_response` of a subscription whose reported window names
  `facets`** — a tab coming back after a broken socket reports its options with
  its window (`TableViewportDescriptor.facets`) and gets its counts back. The
  counts follow the answer: before it the table has no window to hold them;
- **at the end of a flush of live changes that reached the window** — every declared
  filter.

Live changes move the counts by recalculation rather than by incremental adjustment:
each option has its own set, and a delete does not carry the row's previous values.
Each count is capped at the ceiling plus one. The `table_facet_counts` frame is sent
even when numbers match what was previously sent: the server does not store past facet
frames, and the client overlays the frame filter by filter.

### What the client holds

`ingestFacetCounts` lays a frame over the counts held, filter by filter: a frame
naming one filter leaves the others where they were. While a window change is
waiting the previous numbers stay, as the footer's do. `HilosTableFilterView.facets`
is null until the first counts arrive, and for good when the filter is not a
dropdown, the table does not count, or the list is over the limit. A count that
failed is the same null to the reader — and a line in the log with the table,
the page and the connection; the window the counts follow is untouched.

## Showing work in progress

Running work is **not a record of the set**, and it does not get a row. A
synthetic row with an invented key enters the count, catches the selection
checkbox, and leaves a placeholder behind when it ends — none of which it has any
use for — and it needed a hole in the pending gate on top of that. Work shows as
a **bar**, and there are exactly three:

1. **The row bar** — drawn under its own row and stretched beneath the columns
   the project names, usually the content ones rather than the selection or the
   actions. Which ones those are is said by the **column declaration** — the
   optional `progress` flag on `HilosTableColumn`; no column marked stretches the
   bar under the whole row. It is tied to the row key: the end of the work or a
   `row_removed` with the reason `deleted` takes it down. A row that leaves the
   window or the set (`moved_out`, `left_set`), is pushed out by a create, or
   comes back keeps its bar — under a placeholder the bar is not drawn, and it
   stands again with the returning row; frames for the placeholder of a row
   that left are taken in (P-1090). Frames for the placeholder of a deleted
   row, including one deleted after it left, are not. The caption above it
   belongs to the project, and the view hands it over as a **slot**
   (`row-progress` in Vue, the `rowProgress` render prop in React, the
   `#rowProgress` template in Angular) rather than reading a key of `detail`.
2. **The table bar** — for work that has no row of its own. The place above the
   table is the framework's; **the content beside the bar is the project's** and
   is arbitrary: a title, a counter, a link, a cancel button. This is the reserve
   for a product's own business logic. The view hands that place over as **slots**
   too (`table-progress` on the line the track runs under and
   `table-progress-action` beside it in Vue; `tableProgress` and
   `tableProgressAction` render props in React; `#tableProgress` and
   `#tableProgressAction` templates in Angular), each receiving the whole bar,
   `detail` and all. The bar is one of the seven live messages that share the one room
   above the table, and the most junior of them: while a bulk report or bulk work stands,
   changes wait for Apply, rows wait to be shown, the table stopped updating, or a
   source is behind, the line is theirs and the bar stands beside it as an icon in order
   of precedence: `report` → `bulk` → `pending` → `announce` → `frozen` → `stale` →
   `progress`. A frozen table takes `stale` out of the room entirely, line and icon
   alike: the stale sentence ends "The other columns are live", and while the table is
   frozen that is not true; the source's snowflakes in the header and the rows stay
   (`tableLive.ts`, and
   [styling-rules.md](styling-rules.md), "The room a live message takes"). It reads no key out of
   `detail` itself: `detail` is the project's arbitrary payload, so a view
   reading keys from it would invent a naming contract nobody declared and oblige
   every other view layer to repeat it letter for letter.
   Vue also exposes the optional `table-progress-announcement` scoped slot with
   `{ progress: HilosTableProgress }`. It replaces only the generic sentence in
   the existing hidden `role="status"` region when progress is the top message
   and the table has current progress data. Without the slot, the generic sentence
   remains; other top messages are unchanged, and any remaining messages still
   follow the sentence after “Also”. This slot is not provided by React or Angular.
3. **The bulk-action bar** — is a live message of that same room above the table
   (`bulk`), with its own caption from the framework (`label: current of total`, or
   `Working on the marked rows`), drawn with a progress bar along the bottom edge
   of the message row. It belongs to the framework entirely and does not take the
   project's `table-progress` slots. Deleting forty records takes time, and a button
   that says nothing for that long is not acceptable. The table bar must not be borrowed
   for this: it is the project's.

Common to all three: **a progress bar takes no part in the live-change rules, is
not in the count, cannot be selected, and cannot be sorted.** It appears and
disappears on its own, leaving nothing behind, because work that finished is not
a deleted record and has no place to hold. Work that named no total is drawn as
a striped track running end to end and reports no number to assistive tech — an
estimate is a thing work can honestly not have, and a bar without one still says
that something is running.

On the wire this is `table_progress` — page, tableKey, scope, progressKey,
rowKey, current, total, ended, detail — where `scope` is `row`, `table`, or
`bulk`; `rowKey` is present only for `scope: row`; and `detail` is the project's
arbitrary payload for the table bar. The name carries no `viewport` on purpose:
the bar does not belong to the window.

## Selection and bulk actions

While nothing is selected the table shows its ordinary bar; while rows are marked
it shows the **selection panel**, the two stacked in one shared grid cell
(`.hilos-stack`) sized to the taller of the two so that marking rows never shifts
the table below, and actions over one record and over twenty never stand side by
side.

- **Selection lives inside the window.** Paging, changing a filter, or
  re-sorting clears it. An action over rows that are not visible is "all matching
  the filter", and it is called by that name.
- **The header checkbox takes only what is visible.** "All matching the filter"
  is a separate button, and it means a **condition**, not a list of keys: over a
  large set there is no exact row count, and promising "12 480 selected" would be
  a lie.
- **Waiting does not touch a selection.** A selected row that was told it will
  move or will leave stays selected; Apply moves it or replaces it with a
  placeholder, and a row that left drops out of the selection so the counter
  falls by itself.
- **A bulk action is an ordinary `action`** — the page names it, as it names
  every other table action. The framework fixes only the shape: the request
  carries `rowKeys` **or** `filter`, exactly one of the two; the reply answers
  **acceptance** and carries the `progressKey` of the run, and `touched` and
  `untouched: [{ rowKey, reason }]` arrive after it on a `table_bulk_report`
  frame addressed to the connection that asked. The outcome does not ride the
  reply because a run over a condition outlives the client's action timeout, and
  holding the action open would fail work that is going fine
  ([wire-protocol.md](wire-protocol.md), *When the work outlives the reply*).
  The shape of the report is unchanged by the move: only its carrier is.
- **The declaration carries the sender.** One operation declares `run(target)`
  beside its key and its label, and that is what the panel calls: the view owns
  the button and the confirmation, while which action the press becomes is the
  page's, exactly as the main action's `press` is. Opening the confirmation
  captures that operation and the current selection: a copy of the marked keys
  and their row occurrences, or a copy of the filter condition. The filter
  remains a condition, with no exact count. Confirmation sends this snapshot
  while the opening occurrences and selection still pass their checks; it does
  not replace the target with whatever the controller holds at the later click.
- **Every bulk operation is confirmed in a modal**, `danger` or not: `danger`
  changes how the button reads and nothing else. Irreversible work over twenty
  records from a single click is the one outcome the confirmation exists against,
  and two behaviors on one place would be a flag the frame does not carry.
- **The confirmation keeps its opening snapshot.** If at least one opening row
  occurrence remains, a missing or replaced occurrence, or a newly marked row,
  shows `conflict`. If no opening occurrence remains, or the selection goes
  away or changes kind, it shows `deleted`. A full `ingestWindow` issues new
  occurrences even for the same keys, so the snapshot is stale; an ordinary
  delta to the same occurrence does not disable the button. A key already
  waiting for Apply when the window opens can still be sent while its mark and
  occurrence remain. The modal keeps its opening text while the request runs;
  the request's early `row_removed` and `ingestProgress` do not shift the
  window. Acceptance closes it, refusal resumes observation, and the table owns
  the bulk run, its progress and its final report.
- **The panel stands while rows are marked**, and the ordinary controls of the
  bar stand otherwise. The two share the one stacked cell (`.hilos-stack`), the
  inactive one invisible and taking no focus. Rows a run deletes drop out of the
  selection by themselves; when no marks remain, the controls return without
  moving the table.
- **The report is dismissed by the reader** through its close button calling
  `dismissBulkReport(progressKey)`, and that is state of the CORE, not of the
  view: the core holds it until a run replaces it or the reader dismisses it.
  Paging, filtering and re-sorting leave it standing, for the reason they leave
  a bar standing — it is about the work, not about the window. It is drawn as
  the `report` live message above the table; clicking Details opens a modal
  showing untouched row names and reasons.
- **A silent partial success is forbidden.** The server judges each row
  separately, and the report names the untouched rows one by one. "39 of 40
  deleted" without names is a message after which the reader has to go looking.
  The report carries a `rowKey` and a reason, and the human name of that row is
  the page's in the Details dialog: the framework hands the place over as a
  **slot** (`bulk-untouched` in Vue, the `bulkUntouched` render prop in React,
  an `<ng-template #bulkUntouched>` in Angular — each given the `rowKey` and the
  `reason`) and prints the key where the page filled nothing. It cannot do
  better — the row has left the window by then.
- A table may declare **no** bulk actions, and then it has no selection column at
  all. Which edge that column sits on is the project's choice, and within one
  installation it is the same edge everywhere — a choice of the VIEW, which draws
  the column; the core declares no edge, having nowhere to draw one and no reader
  for it. The view takes it as **one injection for the whole application** —
  `app.provide(hilosTableSelectionEdgeKey, 'end')` in Vue,
  `<HilosTableSelectionEdgeContext.Provider value="end">` in React,
  `{ provide: HILOS_TABLE_SELECTION_EDGE, useValue: 'end' }` in Angular —
  defaulting to the left edge in all three where the project provides nothing. A
  prop on each table would hand the product the right to disagree with itself,
  which is the one thing the rule is about.
- **The selection is state of the window controller**, next to the pending changes
  and the placeholders, because every rule above is a rule about the window. It
  reads as one of the two shapes the request carries — the row keys, or the filter
  condition — and as the count and the header checkbox a panel is drawn from; the
  keys are held raw and shown as their intersection with the live rows, which is
  what makes a row that left drop out of the selection on its own.

## Per-source staleness

A table can be assembled from several sources, and one of them can fall behind
while the rest are live. The row carries `staleSources` — the list of
`sourceKey`s whose values have stopped updating — and the bar above the table is
the union of that over the window.

**The list rides inside the row envelope**, in every frame a row travels in:
`page_response`, `table_window`, `table_viewport_delta`, `table_viewport_append`
and `table_viewport_own_create`. It is **absent** on a row that is entirely
current, so the ordinary case pays nothing, and a tab that opened while a source
was already behind learns of it from the first row it is given rather than
waiting for a link to move.

**A change of the list arrives as its own kind of delta**, `row_stale`, carrying
the row key and the new list and no row. Neither of the other two kinds would do:
an ordinary pending delta shows the mark only after Apply is pressed, which is
exactly the interval in which a frozen number goes on looking fresh, and a live
one replaces the row and resolves everything queued for it — a source going quiet
would then apply an edit the reader has not accepted. `row_stale` therefore
**does not pass through the Apply gate**, and it touches neither the row's values
nor anything pending on it: the mark is a statement *about* the data, not a change
to it. The gate holds the position and the composition of rows, and that boundary
is unaffected.

**Who names the frozen sources is who assembled the fragment.** A declaratively
built row is asked per source by the framework; a typed table names its own,
because its fragment can be a summary over many runtime rows and only it knows
which of them went into it. And freshness stays **out of the delivered row's
digest**: it is not content, and counted in it would raise a content delta for
every row of the window the moment a node departed.

**This is not a lost connection.** The transport is up, the server answered, and
the other columns are live and true; refusing the whole page here would be a lie
in the other direction. The rule "either the connection is there or there is no
work" is about transport; this is one *source* lagging inside a live answer.

**A column names the source it is built from**, through the optional `source` on
its declaration — the slot key `staleSources` names. Without it the framework does
not know what the column is made of, so a column that declares none is never
counted stale; the bar still appears over a window with a quiet source, in a
generic wording, because a table whose columns named nothing would otherwise show
yesterday's number in silence.

What is stale is **marked in the three places the framework owns**: a bar above
the table saying in words what froze, why, and that the rest is live; a
snowflake in the header of every column built from a quiet source, carried
inside its sort control alongside a hidden warning (or beside the label when
unsortable); and a snowflake in the narrow row-state cell at the end of every
row whose own values are behind. The framework puts no mark inside the cells of
the lagging column: their content belongs to the page (`#cell-<key>`), and the
framework writes the cell around that content and nothing into it. The mark
stays in the three places it owns completely (`D-051`). Showing yesterday's
number silently beside today's is the worst of the options, because it looks
fresh. A lagging source does not block the rest — rows page, filter, and sort by
live or stale columns alike — and **a column of a stale source still sorts**:
the header button and the Order menu item remain live and carry a snowflake with
a hidden warning saying what the order is worth (`sortWarning`). The other
orders a table refuses, and what it answers, are in
[table-sort-orders.md](table-sort-orders.md).

## Headless table state machine

Table logic — the descriptor, the taxonomy and Apply, the announced counts, the
ingestion of counts and appends — is a **headless state machine** in the agnostic
core, with a thin per-framework view on top
([multiframework-core.md](multiframework-core.md)). The view renders rows, bars,
and badges and emits user intents; it holds no table logic of its own.

### A notification is not a place to command the table

The controller notifies the listeners of its signals synchronously, in the
middle of the command or delivery that changes them. A listener of those
signals, directly or through a derived signal, may read the controller but must
not call an input that changes it — a command, an `ingest*` delivery,
`resetWindowRequests()`, `dispose()`: called inside the notification, the input
throws an `Error` that names it. React by writing state of your own, or call the
input after the notification has ended. The rule is per controller: another
table's inputs are not inside this one's notification, and neither is an input
called from the `sendViewport` call a command ends with.

## Stable selectors (data-id)

The view exposes stable `data-id` selectors for e2e (Playwright's
`testIdAttribute` is `data-id`). **This registry is the single place they are
named**; a view does not invent its own.

The table **root** container is `hilos-viewport-table`. There is **no**
`hilos-table` root selector — the `hilos-table-*` prefix is the table's own
internal naming, and a test that selects `hilos-table` is stale.

Everything inside the root keeps the `hilos-table-*` prefix:

- **frame:** `hilos-table-bar-slot` — the stacked container holding the bar's
  controls and the selection panel (only when the table declared bulk operations),
  `hilos-table-controls` — the strip of controls in the bar (present on every
  table), `hilos-table-title`, `hilos-table-main-action`,
  `hilos-table-actions`, `hilos-table-action-<key>`,
  `hilos-table-search`, `hilos-table-filters`,
  `hilos-table-filter-<filterKey>`, `hilos-table-facet-<filterKey>-<value>` — the
  number beside one option of a dropdown filter, keyed by `String(value)`,
  `hilos-table-facet-<filterKey>-any` — the number beside "Any",
  `hilos-table-filters-open` — the button that opens the filters modal below md,
  `hilos-table-filters-done` — the button that closes it. **The copy of a filter
  control inside that modal carries `-modal` at the end of the control's name**,
  because both copies stand in the document at once: `hilos-table-filter-<filterKey>-modal`,
  its `-modal-from`, `-modal-to`, `-modal-clear`, and
  `hilos-table-facet-<filterKey>-<value>-modal`. `hilos-table-order`,
  `hilos-table-order-<orderKey>`, `hilos-table-order-<orderKey>-mirror` — the
  mirror of a declared order, every direction turned, standing right after its
  original and declared by no table, `hilos-table-order-<columnKey>-asc`,
  `hilos-table-order-<columnKey>-desc` — the order of one column, offered below md
  alone, `hilos-table-sort-<key>`. The "Order" menu's
  first item is the way back to the order the table opened in, and it answers to
  the one key no table declares: `hilos-table-order-opening`; when `views` is
  declared, `hilos-table-view` names the native button group and
  `hilos-table-view-table` / `hilos-table-view-tiles` name its choices in both
  bar branches;
- **rows:** `hilos-table-row-<rowKey>`, `hilos-table-cards` — the container of
  the responsive card branch, `hilos-table-card-<rowKey>`, `hilos-table-tiles` —
  the Tiles branch, `hilos-table-tile-<rowKey>`,
  `hilos-table-tile-image-<rowKey>` — its 4:3 image frame,
  `hilos-table-expand-<rowKey>`, `hilos-table-row-detail-<rowKey>`,
  `hilos-table-placeholder`;

  **A row answers to its selectors once in each mounted projection.** The table
  and responsive card branches stand in the document together; an opted-in Tiles
  table adds a third branch. Only the selected view's responsive projection is
  shown. A page's cell content is also drawn by each branch that uses it.
  Everything inside a card — the placeholder, the waiting badges, the snowflake,
  the control and the panel, the bar of the row's work, the mark checkbox, and
  any `data-id` the page wrote into a cell — carries the identifier it carries in
  the row, on purpose: the two are the same fact about the same record, and a
  second name for it would be a second thing to keep in step. **So a test names
  the branch it means**: through `hilos-table-cards` for a narrow card, through
  `hilos-table-tiles` for Tiles, and through the table row on a wide screen. A
  bare selector can find a hidden copy;
- **the room of live messages:** `hilos-table-live-slot` — the room itself,
  `hilos-table-live-idle` — the invisible twin holding it,
  `hilos-table-live-rest` — the icons of the messages the line yielded,
  `hilos-table-live-status` — the hidden region that speaks them. The line
  carries the handle of the message holding it: `hilos-table-bulk-report`,
  `hilos-table-progress-bulk`, `hilos-table-pending-row`, `hilos-table-announce`,
  `hilos-table-frozen`, `hilos-table-stale` or `hilos-table-progress` — so a
  message that yielded the line has no handle of its own until it gets it back;
- **waiting and announcing:** `hilos-table-pending`,
  `hilos-table-pending-move-<rowKey>`, `hilos-table-pending-remove-<rowKey>`,
  `hilos-table-apply`, `hilos-table-announce`, `hilos-table-announce-show`;
- **selection:** `hilos-table-selection`, `hilos-table-selection-count`,
  `hilos-table-select-page`, `hilos-table-select-<rowKey>`,
  `hilos-table-select-all-filtered`, `hilos-table-selection-clear`,
  `hilos-table-bulk-<actionKey>` — the button of one declared operation,
  `hilos-table-bulk-confirm` — the button that confirms it,
  `hilos-table-bulk-notice` — the explanation that the opening selection changed
  or disappeared,
  `hilos-table-bulk-report` — the report the run ended with,
  `hilos-table-bulk-report-details` — the button that opens the details dialog,
  `hilos-table-bulk-report-list` — the list of untouched rows in the details dialog,
  `hilos-table-bulk-report-close` — the cross that dismisses it;
- **work:** `hilos-table-progress`, `hilos-table-progress-row-<rowKey>`,
  `hilos-table-progress-bulk`;
- **counts and paging:** `hilos-table-count`,
  `hilos-table-page-<pageNumber>` (1-based, and only while the count is exact
  enough to have page numbers at all), `hilos-table-prev`, `hilos-table-next`;
- **states:** `hilos-table-loading` — the skeleton as a whole,
  `hilos-table-skeleton-row` — one row of it (one bar in the cards);
  `hilos-table-empty` with `hilos-table-empty-title`, `hilos-table-empty-hint`
  and `hilos-table-empty-action`; `hilos-table-no-matches` with
  `hilos-table-no-matches-terms` and `hilos-table-no-matches-reset`;
  `hilos-table-empty-page` with `hilos-table-empty-page-back` and
  `hilos-table-empty-page-forward` for the available directions,
  `hilos-table-unavailable` with `hilos-table-unavailable-title` and
  `hilos-table-unavailable-hint`;
- **a source that went quiet:** `hilos-table-stale` — the bar,
  `hilos-table-stale-column-<key>` — the snowflake in a header,
  `hilos-table-stale-row-<rowKey>` — the snowflake in a row-state cell. There is
  no `hilos-table-stale-cell`: the mark inside the cells of the lagging column is
  the page's to draw and the framework's to name for nobody (`D-051`).

## Table stand checks

Use the [geometry rule and examples](testing-strategy.md#geometry--clipping-movement-and-blocked-actions)
to choose the failure and the measurement. Check the real renderer with
controlled windows on the stand. Keep the product page's data, permissions,
saved changes and subscription answers in its own scenarios. Keyboard
operation and focus still need their own assertions.

The shared e2e toolbox exports `TableGeometryProjection` (`wide | card | tiles`)
and accepts it in `watchTableGeometry()` and `watchTableAllocation()`.
`expectTableTilePictures()` checks decoded images and equal 4:3 image/empty
frames; `expectTableTileDeparture()` checks that an exited tile keeps only its
reason and numeric space, including the removal of the image frame and controls.
These helpers are re-exported from
[`framework/frontend/e2e/index.ts`](../../../framework/frontend/e2e/index.ts).
`tableTextToggle()` in
[`table.ts`](../../../framework/frontend/e2e/table.ts) finds a row's reading
control in its table row, its card, or its tile.

React's Tiles are proved on the Solar System Model's synthetic fixture at
`/__table_geometry/index.html`. The ecommerce shop builds it from the same source.
Its opt-in `geometry-tiles` control declares `views` and a picture column. The
“React Tiles” group of
[`table-geometry.spec.ts`](../../../demo/solar-system-model/tests/e2e/tests/table-geometry.spec.ts)
switches the view over one window, restores the remembered choice, and measures
the grid and a departed tile's retained footprint; the “SDK Tiles accessibility”
group of the shop's
[`a11y.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/tests/a11y.spec.ts)
checks the view buttons by keyboard and the named list with its unique targets.

Angular's Tiles view is proven twice over. The package build compiles an AOT
Tiles host over the shipped Sass and checks that `HilosTableImage` is compiled
in the clean base closure and has no public name in any entry
([`packaging.consumer.mjs`](../../../framework/frontend/angular/test/packaging.consumer.mjs),
[`packaging.smoke.mjs`](../../../framework/frontend/angular/test/packaging.smoke.mjs)).
The Angular consumer fixture
([`TableGeometryFixture.ts`](../../../demo/online-testing/frontend/tests/tableGeometry/TableGeometryFixture.ts))
is an AOT application over the installed SDK and Sass. Its `geometry-tiles`
option declares `views` with `tableKey: 'angular-geometry-records'` and a
`picture` column drawn from an ordinary cell template, and it exposes the chosen
view as `data-view`. Scenarios T01–T03 of
[`table-geometry.spec.ts`](../../../demo/online-testing/tests/e2e/tests/table-geometry.spec.ts)
drive it: T01 chooses a view and an order from the keyboard and keeps the
window, selection, pending changes, detail, work, and expanded text across both
views and a remount; a reload restores the chosen view; T02 keeps the place of a
pictured tile through a removal, Apply, and a late completion, and releases only
its own allocation;
T03 opens a modal from a tile and checks the focus trap and the return of focus
to the opener, its replacement, search, or the table root.

Today `sendViewport` records the request in the
[Vue](../../../framework/frontend/stands/vue/table/TableGeometryFixture.vue),
[React](../../../demo/solar-system-model/frontend/tests/tableGeometry/TableGeometryFixture.tsx)
and [Angular](../../../demo/online-testing/frontend/tests/tableGeometry/TableGeometryFixture.ts)
fixtures. The test controls delivery of the response. Open the built page
with [`openTableFixture`](testing-strategy.md#opening-a-product-page-or-a-component-stand).

Follow the [migration map](testing-strategy.md#component-stand-migration-map)
for each table. Keep product cases in the demo accessibility suites.

- Vue's [SDK reading checks](../../../framework/frontend/stands/e2e/tests/vue/table/table-a11y.spec.ts)
  (`SDK reading accessibility, synthetic fixture ingress`) now live on the Vue
  table stand.
- The shop's [SDK reading](../../../demo/ecommerce-shop/tests/e2e/tests/a11y.spec.ts#L40)
  and [Tiles checks](../../../demo/ecommerce-shop/tests/e2e/tests/a11y.spec.ts#L234)
  move with the React table (not in the code yet — HIL-2936).

| SDK | Planned response behavior on the table stand |
|---|---|
| Vue | The stand answers ordinary sort requests locally unless the test takes control before the first request, a choice that survives F5 (not in the code yet — HIL-2932) |
| React | The stand answers ordinary sort requests locally unless the test takes control before the first request, a choice that survives F5 (not in the code yet — HIL-2936) |
| Angular | The stand answers ordinary sort requests locally unless the test takes control before the first request, a choice that survives F5 (not in the code yet — HIL-2940) |

## Backend contract surface (the gate)

Per-connection viewport tracking is a backend surface behind the Contract
approval gate in [agents.md](../../../agents.md). The subscription registry holds
each connection's descriptor plus the rows it delivered and the place of each,
and beside the descriptor the row the tab holds in focus; everything below is
addressed to the one connection it concerns:

| Frame | Direction | Carries |
|---|---|---|
| `page_subscribe` | client → server | `page`, `params`, and an optional `tableWindows`: a map of `tableKey` → the body of a `table_viewport` frame without its address, `rendered` included — the windows this tab is already holding; the optional pair naming the page view is described in [wire-protocol.md](wire-protocol.md#page-subscriptions-01) |
| `page_response` | server → client, complete subscription answer or data-only live publication | Each `payload.windows[tableKey]` carries `rows`, required applied `sort`, required object `filter`, `limit`, `totalCount`, `totalExact`, required booleans `hasRowsBefore` and `hasRowsAfter`, `firstAnchor`, `lastAnchor`, optional `rowsBefore` and optional `progress`. A complete answer may also map refused table keys to `{ errorCode }` in `refusedWindows`. A live data publication carries only changed `payload.data`, with no window section. |
| `table_viewport` | client → server | `page`, `tableKey`, `filter`, `sort` (a **list** of `{field, direction}`, in the sequence they apply), `limit`, an optional non-empty `requestId` (absent for untracked callers), an optional `rendered` (the fields inside the row slots the table draws; absent, rows are compared whole), and then either `anchor` + `anchorDirection` or `pageIndex` — never both |
| `table_rendered` | client → server | `page`, `tableKey`, `rendered` (required, may be empty) — declares the fields inside row slots that the table draws; a mismatched opening carries it on the corrective `table_viewport` instead, so no extra `table_rendered` is needed; nothing is sent back |
| `table_row_focus` | client → server | `page`, `tableKey`, `rowKey` (required; empty releases the focus) — the row a tab holds in focus for an open dialog, sent on open, on close, and again with every window the tab receives; nothing is sent back while the window holds the row, and one `table_viewport_delta` of kind `row_removed` when it does not — with the row's body, or without one when the row is gone |
| `table_window` | server → client, reply or catch-up of a window owed whole (see below) | `page`, `tableKey`, `rows`, `totalCount`, `totalExact`, `limit`, required booleans `hasRowsBefore` and `hasRowsAfter`, required applied `sort`, `firstAnchor`, `lastAnchor` and optional `rowsBefore`. Only a reply to a tracked `table_viewport` carries `requestId`. |
| `table_window_refused` | server → client, reply only | `page`, `tableKey`, `errorCode` (`internal_error` / `table_not_served`), and the optional `requestId` only when refusing a tracked `table_viewport` |
| `table_viewport_frozen` | server → client, live | `page`, `tableKey`, `since` (server ms of the first failure) — sent once per freeze |
| `table_viewport_delta` | server → client, live | `page`, `tableKey`, `kind` (`row_updated` / `row_moved` / `row_removed` / `row_stale`), `rowKey`, `row` (on `row_removed` only for the row the tab holds in focus, and only while it is alive), `position` (`row_moved` only, absent when the table could not name the slot), `own` (set for the connection that authored the change), `reason` (`row_removed` only: `deleted` / `left_set` / `moved_out` — the row was deleted, left the filtered set, or moved past an edge of the window), `staleSources` (`row_stale` only, in place of `row`) |
| `table_viewport_append` | server → client, live | `page`, `tableKey`, `row`, `totalCount`, `totalExact`, `pageCount`, `firstAnchor`, `lastAnchor` — sent **only** when the row's place is the end of the window and the window has room; the anchors name the window after the append |
| `table_viewport_count` | server → client, live | `page`, `tableKey`, `totalCount`, `totalExact`, `pageCount` for an exact count and optional boolean `hasRowsAfter` for a positive exact count when the server can settle the edge, including a bounded unordered window with a known place. The edge alone can change. |
| `table_viewport_own_create` | server → client, live | `page`, `tableKey`, `row`, `position`, `totalCount`, `totalExact`, `pageCount`, `firstAnchor`, `lastAnchor`, `requestId` — the row takes the place the sort gives it, not the tail; the anchors name the re-selected window |
| `table_viewport_announce` | server → client, live | `page`, `tableKey`, `rowKey`, `placement` (`above` / `inside`), `totalCount`, `totalExact`, `pageCount` |
| `table_viewport_unannounce` | server → client, live | `page`, `tableKey`, `rowKey` |
| `table_progress` | server → client, live | `page`, `tableKey`, `scope` (`row` / `table` / `bulk`), `progressKey`, `rowKey` (`scope: row` only), `current`, `total`, `ended`, `detail` — work already running when a tab subscribes arrives instead in the `progress` key of the `windows` section |
| `table_bulk_report` | server → client, addressed to the initiator | `page`, `tableKey`, `progressKey`, `touched` (a count, never names — changed rows have already arrived as live deltas), `untouched` (`[{ rowKey, reason }]`), `untouchedOmitted` (absent when every name fit under the server's ceiling) |

A **full window snapshot travels on the live stream for one reason only**. It
travels on three roads and no other: in reply to a `table_viewport` request, which
is a window the reader changed; in the `windows` section of the page's own
`page_response`, which is the first window of every viewport table the page
declares — a cold load and a reconnect alike; and as the catch-up of a window
owed whole. The third road carries a window that froze on the live road
(HIL-1139), or one that was refused.
A reply to a tracked `table_viewport` echoes that request's id; the page answer
and an unsolicited catch-up omit it. A no-id catch-up still replaces the held
window authoritatively, but it cannot complete a tracked request. A complete
`page_response` remains the page subscription's one first-render answer; a later
data-only `page_response` carries neither a table window nor a window-request
acknowledgement.
A window freezes when a change or a freshness
move cannot be built for it, or anything further down its live road throws: the
connection is told once with `table_viewport_frozen`, its rows stay where they
are, and the first delivery that reaches the window without a throw sends it a
`table_window` of the reply's shape, followed by its facet counts, instead of a
delta. A delta would be judged against rows the connection was never brought up
to date on; the whole window is laid down the way one is after a broken socket —
pending, placeholders, highlights and announcements go, the selection narrows to
the rows that came, the focus is said again — and the frozen line goes with them.
A change the table could not build, but whose row it named without the build
(`ViewportTable::rowKeyForSourceEvent()`), freezes only the windows that hold
that row, among their rows or in focus. Any other window lives on and skips
that change; at the end of the flush its total is recounted when the change
could have moved it — a create, a delete, or a window narrowed by a search or a
filter — and so are the facet counts it declared. A freshness move skipped the
same way moves no number and is recounted for nothing.
Any window pays the debt; a refusal does not — it changes the visible state to
the tile, and the window remains owed whole.
A window that cannot be built sends nothing and leaves the debt standing.
A refusal of a window travels the first
two roads only: `table_window_refused` in reply to a request, and the
`refusedWindows` section of `page_response`. A table stands in one of those,
never both. What the debt is and which facts pay it is in
[Coming Back Without A Reload](../architecture/browser-source-fanout.md#coming-back-without-a-reload).
A bulk action is still an ordinary
`action` in the shape given above, but its OUTCOME has a frame of its own,
`table_bulk_report`: the acceptance travels on the reply and the report cannot,
because the run outlives the timeout the reply is bound by. That frame is a
report and never a window — it carries no rows, only how many were touched and
which were not.

Both window forms require `sort`, the list of `{field, direction}` components
in the order the server applied them (`asc` or `desc`), or `[]` for no order.
Both omit `rowsBefore` when the total is inexact. The page answer also
requires the `filter` object. It reports the complete filter the server
applied after resolving a reported descriptor, a held viewport or the
table's cold declaration and applying viewer policy. `{}` means no filters.
An array, `null`, a scalar or a missing key is invalid. The page payload
serializer preserves the object shape of an empty map across IPC.
`refusedWindows` remains `{ errorCode }` because a
refusal is not a window, and a data-only `page_response` has no `windows` section.

Naming a frame here does not clear the gate. The leaf that implements one still
stops and asks before touching the signal constants, the DTOs, or the routes.

## Where this lives

Addresses, not status — a status list goes stale with every leaf that lands,
an address does not:

| Concern | Where |
|---|---|
| the descriptor and the delivered keys | `framework/backend/Core/Router/TableViewportSubscription.php` |
| the window a tab reports on its subscription | `framework/backend/Core/Table/DTO/TableWindowDescriptorDTO.php` |
| opening each of a page's windows as it is subscribed | `framework/backend/Core/Browser/Context/BrowserContext.php` (`buildSubscribeSnapshot`, `subscribeTableWindow`, `buildTableWindow`) |
| what the first window of a table is | `framework/backend/Core/Table/Definition/TableDefinition.php` (`windowSize`, `defaultSort`, `defaultFilter`) |
| the windows a tab is holding, and the frame that reports them | `framework/frontend/core/src/connection/HilosConnection.ts`, `framework/frontend/core/src/subscription/PageSubscription.ts` |
| judging a mutation against a window, and emitting the live frames | `framework/backend/Core/Browser/Context/BrowserContext.php` (`viewportPlacement`, `tryEmitViewportArrival`, `emitViewportAppend`, `emitViewportAnnounce`, `emitTableProgress`, `viewportTotalAfterMutation`, `rowDeltaForMutation`) |
| placing one row against a window boundary, in the table's own key names | `framework/backend/Core/Table/Definition/ViewportTable.php` (`placeRowAgainst`) |
| naming the row of a change the table could not build | `framework/backend/Core/Table/Definition/ViewportTable.php` (`rowKeyForSourceEvent`) |
| the `ORDER BY` and the window query | `framework/backend/Database/Object/Objects.php` |
| the headless state machine | `framework/frontend/core/src/table/TableViewportController.ts` |
| the frame a page declares | `framework/frontend/core/src/table/tableFrame.ts` |
| the counts beside a filter's options | `framework/backend/Core/Table/TableFacetTally.php`, `framework/backend/Core/Browser/Context/BrowserContext.php` (`sendTableFacetCounts`), `framework/backend/Core/Page/PageSignalRouter.php` (`recountFacets`) |
| the card a row projects to | `framework/frontend/core/src/table/tableCard.ts` |
| the panel a row expands into | `framework/frontend/core/src/table/tableDetail.ts` |
| the card, the cell slots and the two branches as they are drawn | `framework/frontend/{vue,react,angular}/src/HilosViewportTable.*` |
| the mark an Angular page puts on the template of one column's cell | `framework/frontend/angular/src/HilosTableCell.ts` |
| the mark an Angular page puts on the template of one field of the panel | `framework/frontend/angular/src/HilosTableDetail.ts` |
| the words a quiet source is marked with, and the columns it froze | `framework/frontend/core/src/table/tableStaleness.ts` |
| the selection a table holds | `framework/frontend/core/src/table/tableSelection.ts` |
| the progress bars a table reports | `framework/frontend/core/src/table/tableProgress.ts` |
| the bulk run a table holds | `framework/backend/Core/Table/Bulk/TableBulkRun.php` |
| the report a bulk action ends with | `framework/frontend/core/src/table/tableBulk.ts` |
| routing the frames into it | `framework/frontend/core/src/subscription/bindTableViewport.ts` |
| the thin view | `framework/frontend/{vue,react,angular}/src/HilosViewportTable.*` |
| the bar the frame is drawn as | `framework/frontend/{vue,react,angular}/src/HilosTableBar.*` |
| one control of one declared filter | `framework/frontend/{vue,react,angular}/src/HilosTableFilterControl.*` |
| the footer under the table | `framework/frontend/{vue,react,angular}/src/HilosTableFooter.*` |
| the one room a table's live messages share | `framework/frontend/{vue,react,angular}/src/HilosTableLive.*` |
| the two worded states of the body — "nothing here yet" and "Nothing found" | `framework/frontend/{vue,react,angular}/src/HilosTableEmptyState.*` |
| the bar a running job is drawn as | `framework/frontend/{vue,react,angular}/src/HilosTableProgress.*` |
| the selection panel | `framework/frontend/{vue,react,angular}/src/HilosTableSelection.*` |
| the edge the selection column sits on | `framework/frontend/{vue,react,angular}/src/hilosTableSelectionEdge.ts` |
