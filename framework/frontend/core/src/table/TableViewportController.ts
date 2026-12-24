// The headless SERVER-WINDOWED table controller (table-subscription.md). The
// window comes from the backend: the view's intents (search / sort / paginate)
// change the viewport descriptor and are sent to the server, which replies a
// table_window snapshot the controller displays.
//
// Changes to the SHOWN rows arrive as table_viewport_delta. A value that leaves a
// row in its shown slot lands at once and highlights the row. A move holds the
// shown slot and values until Apply, even when another edit leaves the row in the
// same delivered destination. Removals also wait for Apply, so the table never
// rearranges under the user's hands. The user resolves
// those with apply() — a moved row takes the slot the server named and a removed one
// becomes a placeholder in its slot, carrying why it left (the layout never collapses,
// no row is pulled from the next page). Departed slots remain even when the set is empty.
// Two live signals bypass the pending gate
// because they disrupt nothing: table_viewport_count updates the total/page count
// (navigation metadata), and table_viewport_append adds a row at the tail when the
// window is the last page with room. A third accumulates without waiting on
// apply(): table_viewport_announce is word of a row the window has not shown (a
// created one, or one an edit brought into it), and it is counted per place rather
// than queued — there is no row to apply, and the only way to see it is show(),
// which asks for the window again. An explicit window change discards pending and
// announced alike, since the new window the server returns is authoritative. Work
// in progress (table_progress) neither waits on apply() nor accumulates: a bar goes
// up, is replaced or comes down as the frames say, and a window change leaves it
// standing — it does not belong to the window. A freeze (table_viewport_frozen) neither
// waits on apply() nor accumulates either: it says the window stopped receiving its live
// changes, the rows stay as they are, and only the moment of the first failure is kept. Any
// window and any refusal clear it — and after a freeze the window comes without being asked
// for, laid down the way one is after a broken socket.
// The controller owns no rendering and no DOM.

import {
  type TableAnchor,
  type TableViewportDescriptor,
  type TableWindowContinuation,
  type TableWindowDescriptorSource,
} from '../connection/HilosConnection.js'
import { type ActionHandle } from '../connection/actionLifecycle.js'
import { type TableRow } from '../state/TableRowsStore.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
  type WritableSignal,
} from '../state/signal.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumn,
} from './hilosTableColumn.js'
import {
  type HilosTableBulkAccepted,
  type HilosTableBulkReport,
  type HilosTableBulkStarted,
  type HilosTableBulkState,
} from './tableBulk.js'
import { hilosTableCard } from './tableCard.js'
import {
  HILOS_TABLE_FACET_OPTION_LIMIT,
  type HilosTableBody,
  type HilosTableBulkAction,
  type HilosTableFacetCount,
  type HilosTableFacets,
  type HilosTableFilterView,
  type HilosTableFooter,
  type HilosTableFrame,
  type HilosTableFrameState,
} from './tableFrame.js'
import { hilosTableLive, type HilosTableLive } from './tableLive.js'
import { type TableRemovalReason } from './tablePlaceholder.js'
import {
  type HilosTableProgress,
  type HilosTableProgressFrame,
  type HilosTableProgressState,
} from './tableProgress.js'
import { hilosTableRenderedKeys } from './tableRendered.js'
import {
  type HilosTableSelectionHeader,
  type HilosTableSelectionState,
  type HilosTableSelectionTarget,
} from './tableSelection.js'
import {
  hilosTableColumnOrders,
  hilosTableOfferedOrders,
  hilosTableOrderLabel,
  hilosTableOrderViews,
  type HilosTableOrderView,
  type HilosTableSortOrder,
} from './tableSortOrder.js'
import { hilosTableStaleSources } from './tableStaleness.js'
import { TableTextExpansion } from './tableTextExpansion.js'
import {
  hilosTableRowHeight,
  type HilosTableRowHeight,
} from './tableTextHeight.js'
import { type HilosTableRowMessage } from './tableRowMessage.js'
import {
  hilosTableViews,
  type HilosTableView,
  type HilosTableViews,
} from './tableView.js'
import {
  HOLD_ROW_PROJECTION,
  TableViewportGeometry,
  type TableGeometryRecord,
  type TablePresentationChange,
  type TableViewportGeometryView,
} from './tableViewportGeometry.js'
import {
  applyingTableWindow,
  applyTableWindow,
  correctTableWindow,
  matchesRetainedWindow,
  sameJsonValue,
  sameWindowDescriptor,
  type TableWindowApplication,
} from './tableWindowApplication.js'
/** Sort direction for the active sort field. */
export type SortDirection = 'asc' | 'desc'

/** One component of the active order: which field, which direction. */
export interface TableSort {
  readonly field: string
  readonly direction: SortDirection
}

/**
 * The order a window runs in: its components in the sequence they apply, the
 * first one deciding. An order of one component is a click on a column header;
 * an order of more is one the table declared, picked whole.
 */
export type TableSortOrder = readonly TableSort[]

/**
 * The server's word on the two edges of a window: whether rows of the set stand on that
 * side of it. Every window frame carries both, and the table reads Back and Next from them
 * rather than working an edge out of the place, the count or the size of the window.
 */
export interface TableWindowEdges {
  /** Whether rows of the set stand before the window. */
  readonly hasRowsBefore: boolean
  /** Whether rows of the set stand after the window. */
  readonly hasRowsAfter: boolean
}

/**
 * The order a `table_window` frame says it ran in.
 *
 * A wrapper on purpose. An absent order is a value here: the window ran in none, and the
 * table's own order goes with it. An ingest that names no order at all is a different
 * thing and leaves the table's order alone — with a bare optional order the two would be
 * one `undefined`.
 */
export interface TableWindowOrder {
  /** The order the window ran in, or undefined when it ran in none. */
  readonly sort: TableSortOrder | undefined
}

/**
 * Where a press of Back or Next sends the window: the part of a viewport descriptor that
 * says where the window sits.
 */
type TablePagingAddress = Pick<
  TableViewportDescriptor,
  'anchor' | 'anchorDirection' | 'pageIndex'
>

/**
 * The paging state of a table: for each side, the address a press asks the next window
 * by, or null where there is nowhere to go.
 */
interface TablePaging {
  readonly previous: TablePagingAddress | null
  readonly next: TablePagingAddress | null
}

/** The word of a window that names no edges: no rows of the set on either side of it. */
const NO_ROWS_BEYOND: TableWindowEdges = {
  hasRowsBefore: false,
  hasRowsAfter: false,
}

/** The address of the start of the set: no anchor, read forward, no page asked for. */
const SET_START: TablePagingAddress = {
  anchor: null,
  anchorDirection: 'after',
  pageIndex: null,
}

/** The paging state of a table with nowhere to go on either side. */
const NO_PAGING: TablePaging = { previous: null, next: null }

/** Generic filter-map key the search box writes; matches the backend `FILTER_KEY_SEARCH`. */
const SEARCH_FILTER_KEY = 'search'

/**
 * How long a row stays marked as just changed, in milliseconds.
 *
 * The mark lives here and not in the three view packages because it is one behavior — a
 * value landed, say so briefly — and three copies of a countdown drift into three
 * different tables. The views only paint what this signal says (HIL-803).
 */
const HIGHLIGHT_MS = 2000

/**
 * How long a window change may go unanswered before the body turns into the row
 * skeleton, in milliseconds.
 *
 * Until then the rows of the previous window stay on screen: an answer on a near machine
 * lands in tens of milliseconds, and a skeleton drawn on every press of the pager, of a
 * header, of a filter would be a flash rather than a state. The number was named by the
 * owner (HIL-808); it lives in one place so that it can be tuned in one place.
 */
const WINDOW_SKELETON_MS = 400

/**
 * The empty freshness list every current row and every placeholder shares.
 *
 * One frozen array rather than a fresh `[]` per row: the window is rebuilt on every
 * signal read, and a new empty array each time would make a row look changed to any
 * view comparing by identity.
 */
const NO_STALE_SOURCES: readonly string[] = []

/**
 * Whether two orders are the same state of the table — the same fields in the
 * same directions in the same sequence. An absent order (a table opened without
 * an initial one) is a state of its own, equal only to another absent order.
 *
 * Exported because the "Order" menu decides its active item by the very same
 * question, and a second answer to it would light up an item the sort cycle
 * would then step past (tableSortOrder.ts).
 *
 * @param one The state to compare.
 * @param other The state to compare it with.
 * @returns True when both run by the same components, or both are absent.
 */
export function isSameOrder(
  one: TableSortOrder | undefined,
  other: TableSortOrder | undefined,
): boolean {
  if (one === undefined || other === undefined) {
    return one === other
  }

  return (
    one.length === other.length &&
    one.every(
      (component, index) =>
        component.field === other[index]?.field &&
        component.direction === other[index]?.direction,
    )
  )
}

/**
 * Turn one arriving bar into the bar a view reads, working out the fraction.
 *
 * The division is done here and not in the three views, for the reason the core sums the
 * announced rows: three views dividing the same two numbers each in its own way are three
 * different bars on one screen. A missing or non-positive total leaves no fraction at all —
 * that is the indeterminate bar, not a zero one — and a `current` outside the total is clamped
 * rather than thrown away, a bar with a wrong number still having to say that work is running.
 *
 * @param frame The bar as it arrived, live or with the window.
 * @returns The bar as a view reads it.
 */
function toTableProgress(frame: HilosTableProgressFrame): HilosTableProgress {
  const total = frame.total ?? null

  return {
    progressKey: frame.progressKey,
    current: frame.current,
    total,
    fraction:
      total === null || total <= 0
        ? null
        : Math.min(1, Math.max(0, frame.current / total)),
    detail: frame.detail ?? {},
  }
}

/**
 * One live pending row change scoped to the connection's window, normalized from
 * a `table_viewport_delta` signal (the row already reduced to references):
 *
 * - `row_updated` — a shown row's content changed and its place did not; carries
 *   the new row, and applies at once because nothing moved;
 * - `row_moved` — an edit moves the shown row inside the window; carries the new
 *   row and the slot it lands in, absent when the table could not name one;
 * - `row_removed` — a shown row was deleted, left the set, or moved past an edge
 *   of the window; carries the reason;
 * - `row_stale` — which of a shown row's sources stopped being kept up to date;
 *   carries the new list and nothing else.
 *
 * Count and append changes are live, not pending, and arrive through their own
 * sink methods ({@link TableWindowSink.ingestCount} / `ingestAppend`).
 */
export type TableViewportDelta =
  | {
      readonly kind: 'row_updated'
      readonly rowKey: string
      readonly row: TableRow
      /** The backend tagged this receiver as the change's author: apply it now, resolving any queued pending. */
      readonly own?: boolean
    }
  | {
      readonly kind: 'row_moved'
      readonly rowKey: string
      readonly row: TableRow
      /** Zero-based slot the row lands in, absent when the table could not name one. */
      readonly position?: number
      /** The backend tagged this receiver as the change's author: apply it now, resolving any queued pending. */
      readonly own?: boolean
    }
  | {
      readonly kind: 'row_removed'
      readonly rowKey: string
      readonly reason: TableRemovalReason
      /**
       * The row as it stands now — present only for the receiver holding the row in focus
       * ({@link TableViewportController.focusRow}), and only while the row is alive.
       */
      readonly row?: TableRow
      /** The backend tagged this receiver as the change's author: apply it now, resolving any queued pending. */
      readonly own?: boolean
    }
  | {
      readonly kind: 'row_stale'
      readonly rowKey: string
      /** The row's slot keys that stopped being kept up to date; empty means current again. */
      readonly staleSources: readonly string[]
    }

/**
 * A delta that carries a change to a row rather than to its freshness — the three
 * kinds the own door applies at once, and the two the gate holds.
 */
type LiveViewportDelta = Extract<
  TableViewportDelta,
  { kind: 'row_updated' | 'row_moved' | 'row_removed' }
>

/** The place of an announced row against the window: the two a window cannot show. */
export type TableAnnouncePlacement = 'above' | 'inside'

/**
 * How many rows this window has been told about and has not shown, by place.
 *
 * `total` is summed here rather than by each view because three views adding two
 * numbers is three chances to add them differently, and the strip that reads it is
 * drawn once per framework.
 */
export interface TableViewportAnnounced {
  readonly above: number
  readonly inside: number
  readonly total: number
}

/** A displayed row: its key, the resolved view-model, and whether it is a removed placeholder. */
export interface TableViewportRow<R> {
  readonly rowKey: string
  /** Identity of this appearance, minted by the local geometry owner. */
  readonly occurrence: number
  /** The resolved view-model, or `null` when the row is a removed placeholder. */
  readonly row: R | null
  /** True when an applied removal replaced the row with a placeholder in its slot. */
  readonly placeholder: boolean
  /** The kind of unapplied pending change waiting on this row, or null when none. */
  readonly pending: 'move' | 'remove' | null
  /** Why this row is waiting to leave or stands as a placeholder; null otherwise. */
  readonly removal: TableRemovalReason | null
  /** True for the couple of seconds after the row took a new value or its new slot. */
  readonly highlighted: boolean
  /**
   * True when this row is marked for a bulk action. The view draws the checkbox
   * off the same row it draws the cells off; there is no second source for
   * whether a row is marked, and a placeholder is never one.
   */
  readonly selected: boolean
  /**
   * True when the reader has opened this row's panel of details. Always a boolean
   * rather than an optional field, for the reason `selected` next to it is: the views
   * read it on every row they draw. A placeholder is never expanded — there are no
   * values under it to show.
   */
  readonly expanded: boolean
  /**
   * True when this row has a panel to open — the views draw the control only on such
   * a row. A placeholder never has one, and neither does a row the table's
   * {@link TableViewportControllerOptions.expandable} refused; with no such option every
   * live row has one, as it always did.
   */
  readonly expandable: boolean
  /**
   * True when the row represents a refused or failed record in its domain — for
   * example, a backup that failed its run. This is a domain-level outcome of the
   * record itself, not an error loading the viewport window or an action failure.
   * Always false for a placeholder, and false by default when no
   * {@link TableViewportControllerOptions.refused} predicate was provided.
   */
  readonly refused: boolean
  /**
   * The row slots whose values stopped being kept up to date, empty when the row is
   * current. Always a list rather than an optional field: the views read it on every
   * row they draw, and an optional one would make each of them write `?? []` of its
   * own. A placeholder carries the empty list — it has no values whose freshness
   * could be spoken of.
   */
  readonly staleSources: readonly string[]
  /**
   * The optional row message merging the row's visible tail columns into a single
   * message cell, or null when the row renders ordinary cells. Always null for a
   * removed placeholder or departed row.
   */
  readonly rowMessage: HilosTableRowMessage | null
}

/**
 * The counts beside a table's filter options as a `table_facet_counts` frame
 * carries them: filter by filter, `any` plus one count per option keyed by the
 * option value as text. A frame names only the filters whose counts moved.
 */
export type TableFacetCountsByFilter = Readonly<
  Record<
    string,
    {
      readonly any: HilosTableFacetCount
      readonly options: Readonly<Record<string, HilosTableFacetCount>>
    }
  >
>

/**
 * The sink the subscription wiring feeds a table's window snapshot and live
 * changes into — implemented by {@link TableViewportController} and held untyped
 * by the subscription wiring, since nothing on it depends on the row type `R`.
 * A pending row delta gates on apply(); a count update and a tail append are live.
 * It also answers the one question asked of a table rather than told to it — which
 * window it is holding — because the wiring is what registers the table with the
 * connection that reports its window on the next page subscribe.
 */
export interface TableWindowSink extends TableWindowDescriptorSource {
  [applyTableWindow]?(options: TableWindowApplication, update: () => void): void
  [matchesRetainedWindow]?(
    descriptor: TableViewportDescriptor | null,
    opening?: { sort: TableSortOrder | undefined; limit: number },
  ): boolean
  [correctTableWindow]?(
    opening?: { sort: TableSortOrder | undefined; limit: number },
    requestId?: string,
  ): boolean
  /** Reject stale tracked replies before any normalization or presentation writes. */
  acceptsWindowResponse?(requestId?: string): boolean
  /** End the local request epoch when its socket, scope or mount leaves. */
  resetWindowRequests?(): void
  /** Optional synchronous capture before normalization or presentation writes. */
  withPresentationUpdate?<T>(
    change: TablePresentationChange,
    update: () => T,
  ): T
  ingestWindow(
    rows: readonly TableRow[],
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    limit: number,
    rowsBefore?: number | null,
    requestId?: string,
    edges?: TableWindowEdges,
    order?: TableWindowOrder,
  ): void
  ingestSubscriptionWindow(
    rows: readonly TableRow[],
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    limit: number,
    sort: TableSortOrder | undefined,
    filter: Readonly<Record<string, unknown>>,
    progress: readonly HilosTableProgressFrame[],
    rowsBefore?: number | null,
    edges?: TableWindowEdges,
  ): void
  ingestDelta(delta: TableViewportDelta): void
  ingestProgress(frame: HilosTableProgressFrame): void
  ingestBulkReport(report: HilosTableBulkReport): void
  descriptor(opening?: boolean): TableViewportDescriptor | null
  ingestCount(
    totalCount: number,
    totalExact: boolean,
    hasRowsAfter?: boolean,
  ): void
  ingestFacetCounts(facets: TableFacetCountsByFilter): void
  ingestAppend(
    row: TableRow,
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
  ): void
  ingestOwnCreate(
    row: TableRow,
    position: number,
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    requestId?: string | null,
  ): void
  ingestAnnounce(
    rowKey: string,
    placement: TableAnnouncePlacement,
    totalCount: number,
    totalExact: boolean,
  ): void
  ingestUnannounce(rowKey: string): void
  /**
   * Ingest a refusal of this table's window (`table_window_refused`, or the
   * `refusedWindows` section of a page answer). The view does not branch on the
   * code — one phrase covers every reason.
   *
   * @param errorCode Machine-readable reason the server named.
   * @param requestId Correlation of a tracked request, absent for an unsolicited refusal.
   */
  ingestRefusal(errorCode: string, requestId?: string): void
  /**
   * Ingest word that this table's window stopped receiving its live changes
   * (`table_viewport_frozen`). The rows stay; the next window or refusal clears it.
   *
   * @param since Server milliseconds of the first failure.
   */
  ingestFrozen(since: number): void
}

export interface TableViewportControllerOptions<R> {
  /**
   * Resolve one window row into its view-model. Called inside a computed signal,
   * so reading entity references through a scope selector makes the resolved rows
   * track entity updates reactively (the window rows already hold `EntityRef`s).
   */
  resolve: (row: TableRow) => R
  /**
   * Whether one resolved row has anything to open in its panel of details. Absent
   * means every live row has — the panel is the same declared fields for each.
   *
   * A table says no for a row whose panel would be empty — a name with no locale
   * corrections. Such a row gets no control, refuses to open, and a row that STOPS
   * being expandable while open closes and forgets it was open: when it becomes
   * expandable again it does not open by itself, because nobody opened THIS state of it.
   *
   * Declared as a method rather than a function-typed field on purpose: the options
   * are held by the controller, and a field taking `R` would make a controller of one
   * row type unusable where a `TableViewportController<unknown>` is asked for.
   *
   * @param row The resolved row.
   */
  expandable?(row: R): boolean
  /**
   * Whether one resolved live row represents a refused or failed domain record.
   * Absent means no row is refused (always false).
   *
   * Evaluated inside a computed signal over resolved live rows; placeholder rows
   * are never passed to this predicate. A reactive read made inside this callback
   * automatically tracks updates.
   *
   * Declared as an optional method rather than a function-typed field to preserve
   * controller variance (for the same reason as {@link expandable}).
   *
   * @param row The resolved row.
   */
  refused?(row: R): boolean
  /**
   * Whether one resolved live row displays a row message merging its visible
   * tail columns into a single text cell starting from `fromColumn`. Absent or
   * returning null means the row renders ordinary cells. Placeholder rows are
   * never passed to this callback.
   *
   * Declared as an optional method rather than a function-typed field to preserve
   * controller variance (for the same reason as {@link expandable}).
   *
   * @param row The resolved row.
   */
  rowMessage?(row: R): HilosTableRowMessage | null
  /**
   * Send the current viewport descriptor to the backend — typically
   * `HilosConnection.sendTableViewport` bound to this table's page and key. The
   * server answers with a `table_window` the controller ingests.
   */
  sendViewport: (descriptor: TableViewportDescriptor) => void
  /**
   * Send the options of this table's dropdown filters whose counts it wants —
   * typically `HilosConnection.sendTableFacets` bound to this table's page and
   * key. Called once the first window has landed, when there is anything to
   * count, and again whenever the options change after that; the server then
   * sends the counts by itself.
   */
  sendFacets?: (facets: Readonly<Record<string, readonly unknown[]>>) => void
  /**
   * Send the fields inside this table's row slots its declared columns draw —
   * typically `HilosConnection.sendTableRendered` bound to this table's page and
   * key. Called once, when the first window arrives with the page's own answer
   * and the table did not ask for it: that window was built before the table
   * mounted, and every window the table asks for carries the list itself. Left
   * out, or with no declared columns, the server goes on comparing that window's
   * rows whole.
   */
  sendRendered?: (rendered: readonly string[]) => void
  /**
   * Send the row this tab holds in focus for an open dialog — typically
   * `HilosConnection.sendTableRowFocus` bound to this table's page and key; wired by
   * every table whose rows open an edit or delete dialog. Called with the key when
   * a dialog opens ({@link TableViewportController.focusRow}), with an empty key when
   * it closes ({@link TableViewportController.releaseFocus}), and with the key again
   * on every window that arrives in between, so a reconnect finds the server holding
   * the row. The server follows that row for this tab past the window, and answers a
   * re-sent focus only when the window it holds lacks the row.
   */
  sendFocus?: (rowKey: string) => void
  /**
   * Reset baseline and default opening filter map; empty by default.
   * {@link TableViewportController.initializeFilter} may supply a different opening choice.
   *
   * Every subscription window reports its actual filter. The controller consumes
   * it only when that filter matches its controls; otherwise it asks for its own
   * window at the known size and order. The response never replaces the controls.
   */
  initialFilter?: Record<string, unknown>
  /**
   * Orders of more than one column this table declares, in the sequence the
   * "Order" menu offers them. The backend holds a composite order against the
   * very same list and the mirror of every entry — every direction turned — so
   * an order absent from here, and not the mirror of one, is one no window will
   * be served in. A mirror is never declared: the menu offers it after its
   * original by itself, under the original's key plus
   * `HILOS_TABLE_MIRROR_ORDER_SUFFIX`.
   *
   * Every order carries the key it is picked by — the same slug the backend
   * declares it under, and the one the menu item's `data-id` is built from.
   * Declaring none leaves the menu to the narrow screen, where it offers the
   * sortable columns of the frame; with neither there is no menu at all — one
   * item, "the way it opened", is no choice to offer.
   */
  declaredOrders?: readonly HilosTableSortOrder[]
  /**
   * What this table's page declares about its frame — title, search, filters,
   * main action, columns, bulk actions, empty state. It is the one way a table
   * is built: a view draws every part of the table from it.
   */
  frame: HilosTableFrame
}

/** Validate local text participation on every consumption of dynamic columns. */
function validateTextColumns(
  columns: readonly HilosTableColumn[],
  height: HilosTableRowHeight,
): void {
  let participating = false
  for (const column of columns) {
    if (column.heightContent === undefined) {
      continue
    }
    if (
      (column.heightContent !== 'text' && column.heightContent !== 'parts') ||
      column.detail === true ||
      column.key === HILOS_TABLE_ACTIONS_KEY ||
      column.card === 'badge'
    ) {
      throw new TypeError(`Invalid table heightContent for ${column.key}`)
    }
    participating = true
  }
  if (height.mode !== 'content' && !participating) {
    throw new TypeError('Limited table rowHeight requires main text content')
  }
}

/** Snapshot structural text declarations rather than retaining mutable columns. */
function textColumnLayout(columns: readonly HilosTableColumn[]): string {
  return JSON.stringify(
    columns
      .filter((column) => column.heightContent !== undefined)
      .map((column) => [column.key, column.heightContent, column.card ?? null]),
  )
}

/** Normalized slots with a reference can change even while their row body stays put. */
function isEntityRef(value: unknown): boolean {
  return (
    typeof value === 'object' &&
    value !== null &&
    'type' in value &&
    typeof value.type === 'string' &&
    'id' in value &&
    value.id != null
  )
}

interface HeldRowProjection<R> {
  readonly occurrence: number
  readonly value: R
}

type WindowPending<R> = {
  readonly projection?: HeldRowProjection<R>
} & (
  | { readonly kind: 'move' }
  | { readonly kind: 'remove'; readonly reason: TableRemovalReason }
)

/** A requested sort may be stripped by the viewer's field scope. */
type DeliveredSort = boolean | 'requested' | null

type DeliveredSide = 'before' | 'after' | 'unknown'

type DeliveredRank = { readonly first: number; readonly last: number }

/** A departed slot has no raw row, resolved value or reference to its slots. */
type WindowEntry =
  | {
      readonly kind: 'live'
      readonly rowKey: string
      readonly occurrence: number
      readonly row: TableRow
    }
  | {
      readonly kind: 'departed'
      readonly rowKey: string
      readonly occurrence: number
      readonly reason: TableRemovalReason
      /**
       * The server said the row is deleted — when it went, or after it had left the window or
       * the set; the reason the placeholder shows stays the one it left with.
       */
      readonly deleted: boolean
    }

export class TableViewportController<R> implements TableWindowSink {
  /**
   * Writes to this table's own signals that are running their subscribers right now.
   *
   * Above zero is the notification itself: subscribers run synchronously inside the
   * write, while the command that wrote still has the rest of its work to do.
   */
  private notificationDepth = 0

  private readonly geometryOwner = new TableViewportGeometry()
  private readonly textExpansionOwner = new TableTextExpansion((initial) =>
    this.createOwnSignal(initial),
  )
  /** A reset may leave outgoing rows visible until the next snapshot. */
  private textWindowActive = true
  private readonly subscriptions: Unsubscribe[] = []

  /** Scoped numeric registrations; only this controller writes identities. */
  readonly geometry: TableViewportGeometryView = this.geometryOwner.view

  /**
   * Open text columns by geometry occurrence, shared by wide/card projections.
   * An absent pair is collapsed. Independent of the row's detail panel.
   */
  readonly expandedText: ReadonlySignal<
    ReadonlyMap<number, ReadonlySet<string>>
  > = this.textExpansionOwner.expanded

  private readonly filterSignal: WritableSignal<Record<string, unknown>>

  /** The mount's validated declaration and its local layout choice. */
  private readonly views: HilosTableViews | undefined
  private readonly viewSignal: WritableSignal<HilosTableView>

  /** Counts beside the options of the dropdown filters, by filter key, laid over one frame at a time. */
  private readonly facetCountsSignal = this.createOwnSignal<
    Readonly<Record<string, HilosTableFacets>>
  >({})

  /** Option values of the dropdown filters short enough to count, by filter key: what is declared to the server. */
  private readonly facetOptions: ReadonlySignal<
    Readonly<Record<string, readonly unknown[]>>
  >

  /** Fields of a row the declared columns draw, empty when no declared column draws a field of the row. */
  private readonly renderedKeys: ReadonlySignal<readonly string[]>

  private readonly orderSignal: WritableSignal<TableSortOrder | undefined>

  /**
   * Presses of Next and Back, and the page number only where the window reports no place.
   *
   * A counter drifts by construction: a row created above a standing window moves that
   * window through the set without the reader touching anything, and no number of presses
   * knows of it. So wherever the window says where it sits ({@link rowsBeforeSignal}), the
   * number is read out of that instead, and this is left to the one case with no place to
   * read — a total that stopped at its ceiling, where there are no page numbers anyway.
   */
  private readonly pageSignal = this.createOwnSignal(0)

  /**
   * Rows of the set standing before the window, or null when the window reported no place.
   *
   * It arrives with the window and stays as delivered: a live frame about a row created
   * above the window does not move it, or the footer would travel under a reader who
   * pressed nothing. The next window is what makes it true again.
   */
  private readonly rowsBeforeSignal = this.createOwnSignal<number | null>(null)

  /**
   * Whether rows of the set stand before this window: the server's word, as the last
   * window said it.
   *
   * No frame between two windows carries it, so it stands as delivered until the next
   * window. What moves it in between is what the table sees for itself: an own create
   * that pushes the top row of a Back window out writes it true — the delivered place
   * stays, but Back must find that row — and an exact total of zero, a refusal and a new
   * address write it false.
   */
  private readonly hasRowsBeforeSignal = this.createOwnSignal(false)

  /**
   * Whether rows of the set stand after this window: the server's word.
   *
   * Every window names it, and between windows a live count replaces it only when it
   * carries the word: a count alone does not locate a changed row, so a frame without it
   * leaves the word standing, under an inexact total as much as under an exact one. An own
   * create that pushes the last row out writes it true; an exact total of zero, a refusal
   * and a new address write it false. The table never works it out of the place, the count
   * or the size of the window.
   */
  private readonly hasRowsAfterSignal = this.createOwnSignal(false)

  /** Keep the displayed footer while a snapshot replaces its rows and paging metadata. */
  private readonly heldFooterSignal =
    this.createOwnSignal<HilosTableFooter | null>(null)

  /**
   * The address the window is asked by: the anchor and the side of it the window is taken
   * from — a null anchor being the edge that side points away from — or the page a jump
   * asks for, null while the window is paged by anchor.
   *
   * A signal, and written whole: {@link paging} is derived from it, and over plain fields
   * that state would stand at the address before the last press.
   */
  private readonly addressSignal =
    this.createOwnSignal<TablePagingAddress>(SET_START)

  /** Whether the accepted window reads back from its anchor and evicts at the top. */
  private windowEvictsTop = false

  /**
   * Place the first row of the window sits at, as the server last named it, or null for a
   * window that came empty.
   *
   * It is a place and not a row: it stays when the row it was read from leaves the screen,
   * so Back still has somewhere to be asked from.
   */
  private readonly firstAnchorSignal = this.createOwnSignal<TableAnchor | null>(
    null,
  )

  /** Place the last row of the window sits at, kept the way {@link firstAnchorSignal} is. */
  private readonly lastAnchorSignal = this.createOwnSignal<TableAnchor | null>(
    null,
  )

  /** Membership and the queue shown on those occurrences share one publication. */
  private readonly presentationSignal = this.createOwnSignal<{
    readonly rows: readonly WindowEntry[]
    readonly pending: ReadonlyMap<string, WindowPending<R>>
  }>({ rows: [], pending: new Map() })

  private readonly windowSignal = computedSignal(
    () => this.presentationSignal.get().rows,
  )

  private readonly totalCountSignal = this.createOwnSignal(0)

  /** Whether the total is the size of the set rather than the ceiling the count stopped at. */
  private readonly totalExactSignal = this.createOwnSignal(true)

  /** False until the first window arrives — lets the view tell "loading" from "empty". */
  private readonly loadedSignal = this.createOwnSignal(false)

  private readonly appliedWindowRevisionSignal = this.createOwnSignal(0)
  private readonly tableWindowApplying = this.createOwnSignal(false)
  private windowApplication?: TableWindowApplication & { applied: boolean }
  private appliedWindowOwner?: () => boolean

  /** Browser-mount identity; no server or other controller reads this local epoch. */
  private readonly windowRequestMount = Array.from(
    globalThis.crypto.getRandomValues(new Uint32Array(4)),
    (value) => value.toString(16),
  ).join('-')

  private windowRequestEpoch = 0

  private windowRequestSequence = 0

  private latestWindowRequest: {
    id: string
    sort: TableSortOrder | undefined
    received: boolean
  } | null = null

  private windowRequestPending = false

  private readonly lastAppliedWindowRequestIdSignal = this.createOwnSignal<
    string | null
  >(null)

  private disposed = false

  /** The refusal code the table is standing in, or null while a window holds. */
  private readonly refusalSignal = this.createOwnSignal<string | null>(null)

  /** Server milliseconds the window froze at, or null while its live changes arrive. */
  private readonly frozenSinceSignal = this.createOwnSignal<number | null>(null)

  /**
   * The row keys the reader marked, held RAW — keys that left the window are not
   * swept out of it, and nothing here is ever shown directly.
   *
   * What is shown as marked is this set intersected with the live rows of the
   * window, which is what makes every "a row that left drops out of the marks"
   * case fall out of one rule instead of five: a live removal, an applied pending
   * removal, an own echo and a row pushed past the edge by an own insert all end
   * the same way, and the counter falls by itself because it counts that same
   * intersection.
   */
  private readonly selectedKeysSignal = this.createOwnSignal<
    ReadonlySet<string>
  >(new Set())

  /**
   * The row keys whose panel of details the reader opened, held the same way the
   * marks next door are and narrowed at the same three places.
   *
   * It lives here rather than in the view because the view has no event for a window
   * changing — it only ever sees a new list of rows — and three views each guessing
   * when to close the panels would be three different rules. Here there is one:
   * whatever changes the window closes them, and nothing else does.
   *
   * There is no ceiling on how many rows are open at once: a reader opens two records
   * precisely to read them side by side.
   */
  private readonly expandedKeysSignal = this.createOwnSignal<
    ReadonlySet<string>
  >(new Set())

  /**
   * Whether the choice is the filter CONDITION rather than a list of keys — the
   * second kind of selection, entered by its own button and never by paging.
   */
  private readonly allByFilterSignal = this.createOwnSignal(false)

  /** Counts of the rows announced to this window, by place; rebuilt from the two sets below. */
  private readonly announcedSignal =
    this.createOwnSignal<TableViewportAnnounced>({
      above: 0,
      inside: 0,
      total: 0,
    })

  /** The bar of work running on the table as a whole, or null when none is. */
  private readonly tableProgressSignal =
    this.createOwnSignal<HilosTableProgress | null>(null)

  /** The bar of a bulk action running over the marked rows, or null when none is. */
  private readonly bulkProgressSignal =
    this.createOwnSignal<HilosTableProgress | null>(null)

  /** The bars of work running over single rows, by row key. */
  private readonly rowProgressSignal = this.createOwnSignal<
    ReadonlyMap<string, HilosTableProgress>
  >(new Map())

  /** How the last bulk run on this table ended, or null while none has. */
  private readonly bulkReportSignal =
    this.createOwnSignal<HilosTableBulkReport | null>(null)

  /** The run the reader started from this table, or null while none is running. */
  private readonly bulkStartedSignal =
    this.createOwnSignal<HilosTableBulkStarted | null>(null)

  /** Request id of the last own-create ingested, or null when it was not tracked. */
  private readonly ownCreateRequestIdSignal = this.createOwnSignal<
    string | null
  >(null)

  private readonly searchSignal: ReadonlySignal<string>

  /**
   * Window size, as the last window that arrived said it was.
   *
   * The size is declared by the table on the backend and travels on every window, so the
   * controller reads it rather than holding an opinion of its own: two declarations of one
   * quantity is how a footer comes to count rows a window never had. It is a signal because
   * the page count and the footer are computed from it.
   */
  private readonly pageSizeSignal = this.createOwnSignal(1)

  /**
   * The order the table opened in, as the first window that arrived said it was.
   *
   * "Home" for the sort cycle and for a reset — which used to be a client-side option and is
   * now whatever the backend declared. Read off the first window rather than off every one:
   * later windows carry the order the reader chose, and coming home to that would leave no
   * way home at all.
   */
  private openingOrder: TableSortOrder | undefined = undefined

  /** Whether {@link openingOrder} has been read off a window yet. */
  private readonly openingOrderKnown = this.createOwnSignal(false)

  /** Opening identity; initialization may differ from the reset baseline. */
  private openingFilter: Readonly<Record<string, unknown>>

  /** The projection held for the current entry while the binder normalizes a delta. */
  private readonly preparedProjectionSignal = this.createOwnSignal<
    | {
        readonly entry: WindowEntry
        readonly projection: HeldRowProjection<R>
      }
    | undefined
  >(undefined)

  /**
   * Pending moves by row key — the latest delivered body and the projection
   * still shown in the old slot.
   *
   * A named position contributes to {@link deliveredOrder} as it arrives. A move
   * without a position updates the body without assigning a slot.
   */
  private readonly pendingMoves = new Map<
    string,
    {
      readonly row: TableRow
      readonly positioned: boolean
      readonly projection?: HeldRowProjection<R>
    }
  >()

  /** Pending departures keep any already held projection until Apply. */
  private readonly pendingRemoved = new Map<
    string,
    {
      readonly reason: TableRemovalReason
      readonly projection?: HeldRowProjection<R>
    }
  >()

  /** Live keys in the working sequence used to place deliveries. */
  private deliveredOrder: readonly string[] | null = null

  /** Sort evidence for the descriptor that supplied the accepted rows. */
  private deliveredSorted: DeliveredSort = null

  /** Sort evidence for the descriptor owed whole. Undefined follows the accepted rows. */
  private catchUpSorted: DeliveredSort | undefined

  /** Proven server indexes of current occurrences, independent of their computed ranks. */
  private readonly recordedPositions = new Map<string, number>()

  /** Whether the delivered keys enumerate the recorded window after any reselect. */
  private recordedMembershipKnown = false

  /** Rows whose last move supplied no usable position in this window. */
  private readonly unpositionedRows = new Set<string>()

  /** Sides the wire sequence alone cannot describe, indexed in both directions. */
  private readonly deliveredSides = new Map<
    string,
    Map<string, DeliveredSide>
  >()

  /** Rank bounds retained once the wire sequence and proven order can differ. */
  private deliveredRanks = new Map<string, DeliveredRank>()

  /** Positioned moves whose bodies a request discarded while retaining the shown slots. */
  private readonly discardedMoves = new Set<string>()

  /**
   * The key of the row an open dialog holds in focus, or null while none does.
   *
   * A plain field, not a signal: nothing renders off the key. What renders is the body
   * under it, {@link focusBodySignal}, which the views read through {@link focusedRow}.
   */
  private focusKey: string | null = null

  /**
   * The row in focus as the server last sent it, or null while no row is in focus or the
   * row is gone. Written from every frame that names the key, and BEFORE the gate: the gate
   * holds the screen still under the reader's hands, and the dialog over the row is not the
   * screen — it has to hear the change the moment it lands.
   */
  private readonly focusBodySignal = this.createOwnSignal<TableRow | null>(null)

  /**
   * Keys of the rows announced above this window, and of those announced inside it.
   *
   * Keys rather than a running number, because the same row can be announced twice — the
   * frame is sent per foreign write, again on every edit that leaves a row inside, and
   * nothing recalls one — and a person told twice about one row would be told wrong. A key
   * lands in one set only: the place it was first announced at is the place it keeps until
   * a window arrives and settles everything.
   */
  private readonly announcedAbove = new Set<string>()

  private readonly announcedInside = new Set<string>()

  /** Row keys marked as just changed; the views paint them and the timers below clear them. */
  private readonly highlightedKeysSignal = this.createOwnSignal<
    ReadonlySet<string>
  >(new Set())

  /** The running countdown of each highlighted row, so a re-highlight restarts one timer, not two. */
  private readonly highlightTimers = new Map<
    string,
    ReturnType<typeof setTimeout>
  >()

  /**
   * Whether a window change has gone unanswered for longer than {@link WINDOW_SKELETON_MS} —
   * what turns the body into the skeleton after the first window has arrived.
   *
   * {@link loadedSignal} cannot say it: it goes true once and never back, and the first
   * window arrives with the page itself (HIL-642), so "no window yet" is a state a reader
   * practically never sees. The skeleton is for a window CHANGE, and this is its sign.
   */
  private readonly windowPendingSignal = this.createOwnSignal(false)

  /** The countdown to {@link windowPendingSignal}, or null while no window change is unanswered. */
  private windowSkeletonTimer: ReturnType<typeof setTimeout> | null = null

  /** The displayed rows resolved to view-models — what the view renders. */
  readonly rows: ReadonlySignal<readonly TableViewportRow<R>[]>

  /**
   * The row an open dialog holds in focus, resolved to its view-model, or undefined while
   * no row is in focus or the row is gone — deleted, or out of the table's own set.
   *
   * This is the live row an edit or delete dialog over a table reads, in place of the row
   * in the window: the window gates a move and a removal until Apply and stops carrying a
   * row that left it, while this follows the row wherever it goes.
   */
  readonly focusedRow: ReadonlySignal<R | undefined>

  /** Number of pages under the window size; at least 1, and null while the total is not exact. */
  private readonly pageCount: ReadonlySignal<number | null>

  /**
   * Rows of the set standing before the window, or null while the window reports no place.
   *
   * This is where the window sits, and the page number and the footer range are read out
   * of it. It comes from the server with the window and only under an exact total, for the
   * same reason page numbers exist only there: past the ceiling there is no size of the set
   * for a place to be read against.
   */
  readonly rowsBefore: ReadonlySignal<number | null>

  /**
   * Zero-based page the window sits on.
   *
   * Read out of {@link rowsBefore} where the window reports one, and off the presses of
   * Next and Back where it does not. The first reading survives a row created above the
   * window; the second one cannot, which is why it is kept for the one case that has no
   * place to read — a total that stopped at its ceiling.
   */
  private readonly pageNumber: ReadonlySignal<number>

  /**
   * The paging state: for each side, the address a press asks the next window by, or null
   * where there is nowhere to go.
   *
   * The one reading of where the table can go. Whether the pager group is shown, whether
   * the arrows of the footer and the buttons of the empty page are enabled, and the
   * address {@link nextPage} and {@link prevPage} send are all read from it, so a control
   * cannot be live over an address that is not there, nor an address be sent from a
   * control that was off.
   *
   * A side is open when the server said rows stand on it and the table has an address to
   * ask for them by ({@link previousAddress}, {@link nextAddress}); the word "none" closes
   * the side whatever address is in hand. The words stand until the next window or count
   * says otherwise, and a press of the pager does not put them out, so the arrows do not
   * blink while a page is being turned. Both sides are closed until the first window
   * teaches the table its size and order.
   */
  private readonly paging: ReadonlySignal<TablePaging>

  /** Whether there is a page after this one to go to: the next side of {@link paging}. */
  private readonly hasNextPage: ReadonlySignal<boolean>

  /** Whether there is a page before this one to go to: the previous side of {@link paging}. */
  private readonly hasPreviousPage: ReadonlySignal<boolean>

  /**
   * Whether the pager has anywhere to lead: a side of {@link paging} is open, or the exact
   * count holds more than one page, so there is a number to jump to.
   *
   * With neither there is a lone number between two disabled arrows, which is the
   * appearance of navigation rather than navigation. An inexact count has no page numbers
   * to offer, so there the sides alone decide.
   */
  private readonly paginated: ReadonlySignal<boolean>

  /** Count of accumulated pending changes (the badge); 0 when there is nothing to apply. */
  readonly pendingCount: ReadonlySignal<number>

  /**
   * Counts of the rows this window has been told about and has not shown.
   *
   * The two places are kept apart because they are two different facts — a row above the
   * window fell before its first shown row, a row inside it between two shown rows — and a
   * view may say them apart. The framework's own strip does not: it names no place and
   * reads `total` (HIL-1026), because a word of place does not tell the reader what Show
   * will do. Show asks for the window again at the same address, and a row that fell above
   * the first shown row still comes into the window on the first page or after Next.
   */
  readonly announced: ReadonlySignal<TableViewportAnnounced>

  /**
   * The live messages over the table and which of them holds the room above the rows.
   *
   * Nothing new is counted here: the seven facts are the bulk report, the bulk progress,
   * the pending count, the rows announced to the window, wherever they fell, the window
   * that stopped receiving its live changes, a frozen source anywhere in the window, and
   * the table bar — each already read by the view on its own. What is added is the precedence, so the one room of live messages never
   * changes height and never shows two messages side by side.
   */
  readonly live: ReadonlySignal<HilosTableLive>

  /** False until the first window has been ingested — the view shows "loading" rather than "empty". */
  readonly loaded: ReadonlySignal<boolean>

  /**
   * Whether window controls may change the request. Every table waits until a
   * successful subscription window supplies its size and order, including no order.
   */
  readonly windowControlsAvailable: ReadonlySignal<boolean> = computedSignal(
    () => this.openingOrderKnown.get(),
  )

  /** The readable frame state, built once from the declaration and the window signals. */
  private readonly frameState: HilosTableFrameState

  /** The readable selection state, built once over the window signals the same way. */
  private readonly selectionState: HilosTableSelectionState

  /** The readable progress state: the three signals above, under the names a view reads. */
  private readonly progressState: HilosTableProgressState

  /** The readable bulk state: the report signal above, under the name a view reads. */
  private readonly bulkState: HilosTableBulkState

  /**
   * The orders the menu offers after the way home — resolved from current
   * columns and declared composites whenever the frame changes.
   */
  private readonly offeredOrders: ReadonlySignal<readonly HilosTableSortOrder[]>

  /** Capture affected mounts and a waiting row's visible fields before publication. */
  withPresentationUpdate<T>(
    change: TablePresentationChange,
    update: () => T,
  ): T {
    if (
      !(HOLD_ROW_PROJECTION in change) ||
      typeof change[HOLD_ROW_PROJECTION] !== 'string'
    ) {
      return this.geometryOwner.withPresentationUpdate(change, update)
    }
    const rowKey = change[HOLD_ROW_PROJECTION]

    return this.geometryOwner.withPresentationUpdate(change, () => {
      const entry = this.liveWindowEntry(rowKey)
      if (
        entry === undefined ||
        this.heldRowProjection(entry) !== undefined ||
        !Object.values(entry.row.slots).flat().some(isEntityRef)
      ) {
        return update()
      }
      const previous = this.preparedProjectionSignal.get()
      this.preparedProjectionSignal.set({
        entry,
        projection: {
          occurrence: entry.occurrence,
          value: this.options.resolve(entry.row),
        },
      })
      try {
        return update()
      } finally {
        this.preparedProjectionSignal.set(previous)
      }
    })
  }

  /**
   * Refuse an input that arrived from a subscriber of this very table while the table
   * is notifying it.
   *
   * RULE: every public input that changes the controller begins with this call, before
   * any early return, so the refusal never depends on the state the table is in. An
   * override that returns before it reaches the base input makes the same call first.
   * Reads carry no check, and neither does {@link withPresentationUpdate}, which only
   * frames the work of its caller.
   *
   * The command that wrote the signal has not finished: an input let in here would
   * change the state under it, and the command would go on with what it read before.
   * Once the notification is over the same input passes. The controller's own
   * subscribers run inside the same writes, so they use private bodies and never a
   * public input.
   *
   * @param input The public name of the input, for the message.
   * @throws Error While a write to one of this table's own signals runs its subscribers.
   */
  protected refuseInsideNotification(input: string): void {
    if (this.notificationDepth > 0) {
      throw new Error(
        `${input} is refused: it was called from inside this table's own notification`,
      )
    }
  }

  /**
   * Create a signal this table owns: every write to it raises {@link notificationDepth}
   * for as long as its subscribers run, whatever one of them throws.
   *
   * Every signal the controller writes is made here; a bare `createSignal` would notify
   * past {@link refuseInsideNotification}.
   *
   * @param initial The starting value.
   */
  private createOwnSignal<T>(initial: T): WritableSignal<T> {
    const signal = createSignal(initial)

    return {
      get: () => signal.get(),
      set: (next) => {
        this.notificationDepth += 1
        try {
          signal.set(next)
        } finally {
          this.notificationDepth -= 1
        }
      },
    }
  }

  /** Release local numeric registrations and row payloads on controller replacement. */
  dispose(): void {
    this.refuseInsideNotification('dispose')
    this.disposed = true
    this.resetWindowRequests()
    for (const unsubscribe of this.subscriptions.splice(0)) {
      unsubscribe()
    }
    this.clearWindowPending()
    this.clearHighlights()
    this.geometryOwner.dispose()
    this.clearPending()
    this.publishWindow([])
    this.releaseFocus()
    this.rowProgressSignal.set(new Map())
  }

  constructor(private readonly options: TableViewportControllerOptions<R>) {
    this.openingFilter = { ...(options.initialFilter ?? {}) }
    this.filterSignal = this.createOwnSignal<Record<string, unknown>>({
      ...this.openingFilter,
    })
    this.orderSignal = this.createOwnSignal<TableSortOrder | undefined>(
      undefined,
    )
    this.searchSignal = computedSignal(() => {
      const value = this.filterSignal.get()[SEARCH_FILTER_KEY]

      return typeof value === 'string' ? value : ''
    })
    this.rows = computedSignal(() => {
      const { rows, pending } = this.presentationSignal.get()
      const highlighted = this.highlightedKeysSignal.get()
      const selectedKeys = this.selectedKeysSignal.get()
      const expandedKeys = this.expandedKeysSignal.get()
      const allByFilter = this.allByFilterSignal.get()

      return rows.map((raw) => {
        const placeholder = raw.kind === 'departed'
        const change = pending.get(raw.rowKey)
        const row = placeholder ? null : this.resolveVisibleRow(raw)
        const expandable = row !== null && (options.expandable?.(row) ?? true)
        const refused = row !== null && (options.refused?.(row) ?? false)
        const rowMessage =
          !placeholder && row !== null && options.rowMessage !== undefined
            ? (options.rowMessage(row) ?? null)
            : null

        return {
          rowKey: raw.rowKey,
          occurrence: raw.occurrence,
          row,
          placeholder,
          pending: change?.kind ?? null,
          removal: placeholder
            ? raw.reason
            : change?.kind === 'remove'
              ? change.reason
              : null,
          highlighted: !placeholder && highlighted.has(raw.rowKey),
          selected:
            !placeholder && (allByFilter || selectedKeys.has(raw.rowKey)),
          expanded: expandable && expandedKeys.has(raw.rowKey),
          expandable,
          refused,
          rowMessage,
          staleSources: placeholder
            ? NO_STALE_SOURCES
            : (raw.row.staleSources ?? NO_STALE_SOURCES),
        }
      })
    })
    this.focusedRow = computedSignal(() => {
      const body = this.focusBodySignal.get()

      return body === null ? undefined : options.resolve(body)
    })
    this.pageCount = computedSignal(() =>
      this.totalExactSignal.get()
        ? Math.max(
            1,
            Math.ceil(this.totalCountSignal.get() / this.pageSizeSignal.get()),
          )
        : null,
    )
    this.rowsBefore = this.rowsBeforeSignal
    this.pageNumber = computedSignal(() => {
      // A numbered address is already the page the reader asked for. Until its
      // answer supplies a new range, the old window's rowsBefore still belongs
      // to the old page and must not pull the pager back to it.
      if (this.addressSignal.get().pageIndex !== null) {
        return this.pageSignal.get()
      }
      const rowsBefore = this.rowsBeforeSignal.get()

      return rowsBefore === null
        ? this.pageSignal.get()
        : Math.floor(rowsBefore / this.pageSizeSignal.get())
    })
    this.paging = computedSignal<TablePaging>(() => {
      if (!this.windowControlsAvailable.get()) return NO_PAGING

      return {
        previous: this.hasRowsBeforeSignal.get()
          ? this.previousAddress()
          : null,
        next: this.hasRowsAfterSignal.get() ? this.nextAddress() : null,
      }
    })
    this.hasNextPage = computedSignal(() => this.paging.get().next !== null)
    this.hasPreviousPage = computedSignal(
      () => this.paging.get().previous !== null,
    )
    this.paginated = computedSignal(() => {
      if (!this.windowControlsAvailable.get()) return false
      if (this.hasPreviousPage.get() || this.hasNextPage.get()) return true
      const pageCount = this.pageCount.get()

      return pageCount !== null && pageCount > 1
    })
    this.pendingCount = computedSignal(
      () => this.presentationSignal.get().pending.size,
    )
    this.announced = this.announcedSignal
    this.loaded = this.loadedSignal
    const declaration = options.frame
    const rowHeight = hilosTableRowHeight(declaration.rowHeight)
    const resolvedFrame = computedSignal(() => {
      const columns =
        typeof declaration.columns === 'function'
          ? declaration.columns()
          : declaration.columns
      validateTextColumns(columns, rowHeight)

      return {
        views: hilosTableViews(declaration.views, columns),
        columns,
        filters:
          typeof declaration.filters === 'function'
            ? declaration.filters()
            : (declaration.filters ?? []),
      }
    })
    const columns = computedSignal(() => resolvedFrame.get().columns)
    const filters = computedSignal(() => resolvedFrame.get().filters)
    // Consume once before registering effects, so invalid declarations leave no
    // subscriptions behind. Later dynamic columns pass the same validation.
    let previousTextColumns = textColumnLayout(columns.get())
    this.views = resolvedFrame.get().views
    this.viewSignal = this.createOwnSignal(this.views?.order[0] ?? 'table')
    this.renderedKeys = computedSignal(() =>
      hilosTableRenderedKeys(columns.get()),
    )
    this.offeredOrders = computedSignal(() => [
      ...hilosTableColumnOrders(columns.get()),
      ...hilosTableOfferedOrders(options.declaredOrders ?? []),
    ])
    const filterViews = computedSignal<readonly HilosTableFilterView[]>(() => {
      const filter = this.filterSignal.get()
      const counts = this.facetCountsSignal.get()

      return filters.get().map((declared) => {
        if (declared.kind === 'date_range') {
          const from = filter[declared.fromKey]
          const to = filter[declared.toKey]

          return {
            filter: declared,
            value: { from, to },
            active: from !== undefined || to !== undefined,
            facets: null,
          }
        }

        return {
          filter: declared,
          value: filter[declared.key],
          active: filter[declared.key] !== undefined,
          facets:
            declared.kind === 'select' ? (counts[declared.key] ?? null) : null,
        }
      })
    })
    const activeFilterCount = computedSignal(
      () => filterViews.get().filter((view) => view.active).length,
    )
    this.facetOptions = computedSignal(() => {
      const declared: Record<string, readonly unknown[]> = {}
      for (const filter of filters.get()) {
        if (filter.kind !== 'select') {
          continue
        }
        const offered = filter.options()
        if (offered.length <= HILOS_TABLE_FACET_OPTION_LIMIT) {
          declared[filter.key] = offered.map((option) => option.value)
        }
      }

      return declared
    })
    const sendFacets = options.sendFacets
    const windowReady = computedSignal(
      () =>
        this.loadedSignal.get() &&
        this.openingOrderKnown.get() &&
        this.refusalSignal.get() === null,
    )
    if (sendFacets !== undefined) {
      // A refusal ends loading but supplies no metadata. Declare on a successful
      // known window, including a corrective answer or recovery after a refusal.
      this.subscriptions.push(
        subscribeSignal(windowReady, (ready) => {
          const declared = this.facetOptions.get()
          if (ready && Object.keys(declared).length > 0) {
            sendFacets(declared)
          }
        }),
      )
      // After that every change of the options is declared, the empty declaration
      // included, which is how the server drops a list. A change before the first window
      // needs no frame of its own: the options are read fresh when that window lands.
      this.subscriptions.push(
        subscribeSignal(this.facetOptions, (declared) => {
          if (windowReady.get()) {
            sendFacets(declared)
          }
        }),
      )
    }
    if (options.expandable !== undefined) {
      // A row that lost what made it expandable closes for good: its key leaves the open
      // set the moment the window or the delta that took it away lands. Read off the
      // resolved rows rather than kept beside them, because only the resolved row can be
      // asked — and a key merely hidden would spring open again by itself the day the row
      // has something to show once more.
      const lostExpansion = computedSignal(() => {
        const expandedKeys = this.expandedKeysSignal.get()

        return this.rows
          .get()
          .filter(
            (view) =>
              view.row !== null &&
              !view.expandable &&
              expandedKeys.has(view.rowKey),
          )
          .map((view) => view.rowKey)
      })
      this.subscriptions.push(
        subscribeSignal(lostExpansion, (lost) => {
          if (lost.length === 0) {
            return
          }
          const keys = new Set(this.expandedKeysSignal.get())
          for (const rowKey of lost) {
            keys.delete(rowKey)
          }
          this.expandedKeysSignal.set(keys)
        }),
      )
    }
    let previousColumns = columns.get()
    let previousFilters = filters.get()
    let previousRendered = this.renderedKeys.get()
    this.subscriptions.push(
      subscribeSignal(
        resolvedFrame,
        ({ columns: nextColumns, filters: nextFilters }) => {
          const nextTextColumns = textColumnLayout(nextColumns)
          if (nextTextColumns !== previousTextColumns) {
            previousTextColumns = nextTextColumns
            this.withPresentationUpdate(
              { kind: 'rows', rowKeys: this.liveRowKeys() },
              () =>
                this.textExpansionOwner.retainColumns(
                  new Set(
                    nextColumns
                      .filter((column) => column.heightContent !== undefined)
                      .map((column) => column.key),
                  ),
                ),
            )
          }
          const availableKeys = new Set(nextColumns.map(({ key }) => key))
          const nextFilterKeys = new Set<string>()
          const nextFilter = { ...this.filterSignal.get() }
          for (const filter of nextFilters) {
            if (filter.kind === 'date_range') {
              nextFilterKeys.add(filter.fromKey)
              nextFilterKeys.add(filter.toKey)
            } else {
              nextFilterKeys.add(filter.key)
              if (
                filter.kind === 'select' &&
                nextFilter[filter.key] !== undefined &&
                !filter
                  .options()
                  .some(({ value }) => value === nextFilter[filter.key])
              ) {
                delete nextFilter[filter.key]
              }
            }
          }
          for (const filter of previousFilters) {
            const keys =
              filter.kind === 'date_range'
                ? [filter.fromKey, filter.toKey]
                : [filter.key]
            for (const key of keys) {
              if (!nextFilterKeys.has(key)) {
                delete nextFilter[key]
              }
            }
          }
          const filterChanged =
            Object.keys(nextFilter).length !==
            Object.keys(this.filterSignal.get()).length
          const currentOrder = this.orderSignal.get()
          const orderChanged =
            currentOrder !== undefined &&
            currentOrder.some(
              ({ field }) =>
                previousColumns.some(({ key }) => key === field) &&
                !availableKeys.has(field),
            )
          previousColumns = nextColumns
          previousFilters = nextFilters
          const nextRendered = this.renderedKeys.get()
          const renderedChanged =
            nextRendered.length !== previousRendered.length ||
            nextRendered.some((key, index) => key !== previousRendered[index])
          previousRendered = nextRendered
          if (
            (filterChanged || orderChanged) &&
            this.windowControlsAvailable.get()
          ) {
            if (filterChanged) {
              this.filterSignal.set(nextFilter)
            }
            if (orderChanged) {
              this.orderSignal.set(this.openingOrder)
            }
            this.resetAddress()
            if (this.loadedSignal.get()) {
              this.changeWindow()
            }
          }
          if (
            renderedChanged &&
            this.loadedSignal.get() &&
            this.windowControlsAvailable.get()
          ) {
            options.sendRendered?.(nextRendered)
          }
        },
      ),
    )
    // An empty window over a set that is not empty. Read by the body and by the footer, so
    // the two cannot disagree about whether the page is the thing with nothing on it.
    const emptyPage = computedSignal(
      () =>
        this.windowSignal.get().length === 0 && this.totalCountSignal.get() > 0,
    )
    this.frameState = {
      declaration,
      columns,
      rowHeight,
      card: computedSignal(() => hilosTableCard(columns.get())),
      view: this.viewSignal,
      tileCard: computedSignal(() =>
        this.views === undefined
          ? null
          : hilosTableCard(
              columns
                .get()
                .filter(({ key }) => key !== this.views?.imageColumn),
            ),
      ),
      imageColumn: computedSignal(() =>
        this.views === undefined
          ? null
          : (columns.get().find(({ key }) => key === this.views?.imageColumn) ??
            null),
      ),
      searchPlaceholder: computedSignal(() => {
        const placeholder = declaration.search?.placeholder
        return typeof placeholder === 'function' ? placeholder() : placeholder
      }),
      filters: filterViews,
      activeFilterCount,
      orders: computedSignal<readonly HilosTableOrderView[]>(() =>
        hilosTableOrderViews(
          this.orders,
          this.openingOrder,
          this.orderSignal.get(),
          columns.get(),
          hilosTableStaleSources(this.rows.get()),
          this.viewSignal.get() === 'table',
        ),
      ),
      orderLabel: computedSignal(() =>
        hilosTableOrderLabel(this.orderSignal.get(), columns.get()),
      ),
      footer: computedSignal<HilosTableFooter>(() => {
        const heldFooter = this.heldFooterSignal.get()
        if (heldFooter !== null) return heldFooter

        const shown =
          this.totalCountSignal.get() === 0 ? 0 : this.liveRowKeys().length
        const page = this.pageNumber.get()
        // Where the window reports no place, the range is still counted off the page, which
        // is what it was counted off everywhere before a window could say where it sits.
        // A live exact count bounds that fallback, including an append after zero at an
        // old numbered address. A server-reported place is kept as delivered.
        const fallbackBefore = page * this.pageSizeSignal.get()
        const rowsBefore =
          this.rowsBeforeSignal.get() ??
          (this.totalExactSignal.get()
            ? Math.min(
                fallbackBefore,
                Math.max(0, this.totalCountSignal.get() - shown),
              )
            : fallbackBefore)
        const firstRow = shown === 0 ? 0 : rowsBefore + 1

        return {
          firstRow,
          lastRow: shown === 0 ? 0 : firstRow + shown - 1,
          totalCount: this.totalCountSignal.get(),
          totalExact: this.totalExactSignal.get(),
          // An empty page stands on none of the set's pages: no number is the current one.
          page: emptyPage.get() ? null : page,
          pageCount: this.pageCount.get(),
          hasPreviousPage: this.hasPreviousPage.get(),
          hasNextPage: this.hasNextPage.get(),
          paginated: this.paginated.get(),
        }
      }),
      body: computedSignal<HilosTableBody>(() => {
        if (this.windowPendingSignal.get() || !this.loadedSignal.get()) {
          return 'loading'
        }
        if (this.refusalSignal.get() !== null) {
          return 'unavailable'
        }
        if (this.windowSignal.get().length > 0) {
          return 'rows'
        }
        // An empty window over a set that is not empty: the page is what has nothing on it,
        // not the table. Saying "nothing here yet" beside a footer counting 21 rows tells
        // the reader the set is gone when it is only this window that missed it.
        if (emptyPage.get()) {
          return 'empty_page'
        }

        return this.searchSignal.get() !== '' || activeFilterCount.get() > 0
          ? 'empty_filtered'
          : 'empty'
      }),
      refusal: this.refusalSignal,
    }
    // A table has marks exactly when its page declared bulk operations: one sign,
    // the one that already exists. A second one ("this table is selectable") would
    // drift from it and give a table with no operations a column leading nowhere.
    const selectionEnabled = (declaration.bulkActions?.length ?? 0) > 0
    const selectedRows = computedSignal(() =>
      this.rows.get().filter((row) => row.selected),
    )
    this.selectionState = {
      enabled: selectionEnabled,
      target: computedSignal<HilosTableSelectionTarget | null>(() => {
        if (!selectionEnabled) {
          return null
        }
        if (this.allByFilterSignal.get()) {
          return { kind: 'filter', filter: { ...this.filterSignal.get() } }
        }
        const rowKeys = selectedRows.get().map((row) => row.rowKey)

        return rowKeys.length === 0 ? null : { kind: 'rows', rowKeys }
      }),
      count: computedSignal(() => selectedRows.get().length),
      header: computedSignal<HilosTableSelectionHeader>(() => {
        const live = this.rows.get().filter((row) => !row.placeholder).length
        const marked = selectedRows.get().length
        if (live === 0 || marked === 0) {
          return 'none'
        }

        return marked === live ? 'all' : 'some'
      }),
    }
    // Handed over as they are, with no computed in between: unlike the frame and the
    // selection, a bar is not derived from the window — it IS what arrived, and the
    // arithmetic on it was done when it was taken in.
    this.progressState = {
      table: this.tableProgressSignal,
      bulk: this.bulkProgressSignal,
      rows: this.rowProgressSignal,
    }
    this.bulkState = {
      report: this.bulkReportSignal,
      started: this.bulkStartedSignal,
    }
    this.live = computedSignal(() =>
      hilosTableLive({
        report: this.bulkReportSignal.get() !== null,
        bulk: this.bulkProgressSignal.get() !== null,
        pending: this.pendingCount.get() > 0,
        announce: this.announced.get().total > 0,
        frozen: this.frozenSinceSignal.get() !== null,
        stale: hilosTableStaleSources(this.rows.get()).size > 0,
        progress: this.progress.table.get() !== null,
      }),
    )
  }

  /** The current search query (empty string when unset). */
  get search(): ReadonlySignal<string> {
    return this.searchSignal
  }

  /**
   * The current filter map, read-only.
   *
   * A view showing a filter reads it here rather than keeping its own copy:
   * {@link resetFilters} returns the map to `initialFilter`, so a copy would go
   * on showing the choice the table has already dropped.
   */
  get filter(): ReadonlySignal<Readonly<Record<string, unknown>>> {
    return this.filterSignal
  }

  /** The active order, or `undefined` when unsorted. */
  get order(): ReadonlySignal<TableSortOrder | undefined> {
    return this.orderSignal
  }

  /**
   * The orders the menu offers after the way home — every sortable column in both
   * directions, then each declared order followed by its mirror — each with the key
   * it is picked by. What the menu DRAWS is {@link frameState}'s `orders`; this is
   * the list behind it, which a view reads to answer a pick with the components
   * behind the key.
   */
  get orders(): readonly HilosTableSortOrder[] {
    return this.offeredOrders.get()
  }

  /**
   * The frame state a view renders the bar and the footer from: what the page
   * declared, and the parts that follow from the window. Every view reads it for
   * the bar and the footer, and reads its `card` for the card a row projects to
   * on a narrow screen.
   */
  get frame(): HilosTableFrameState {
    return this.frameState
  }

  /**
   * Change only the local layout, preserving the window and its reading state.
   *
   * @param view One of the table's declared views.
   * @throws TypeError If the requested view is not declared.
   */
  setView(view: HilosTableView): void {
    this.refuseInsideNotification('setView')
    if (
      this.views === undefined
        ? view !== 'table'
        : !this.views.order.includes(view)
    ) {
      throw new TypeError('Undeclared table view')
    }
    if (this.disposed || this.viewSignal.get() === view) {
      return
    }
    this.viewSignal.set(view)
  }

  /**
   * The marks a view draws its selection panel and its checkboxes from, and a
   * bulk action reads to learn what it runs over. A table whose page declared no
   * bulk operations still has this to read — `enabled` is then false, the four
   * inputs stay silent, and the state reads empty.
   *
   * The selection panel, its checkbox column and the send over what is marked read
   * it in all three kits.
   */
  get selection(): HilosTableSelectionState {
    return this.selectionState
  }

  /**
   * The work running on this table, in the three places it can be drawn.
   *
   * A bar DOES NOT BELONG TO THE WINDOW: paging, filtering and re-sorting leave every one of
   * these standing, unlike the marks, because the work goes on whichever page is being looked
   * at. A row bar whose key is not in the current window is simply not drawn, and it comes
   * back with its row without the server having to say anything again. The one thing that
   * replaces the lot is the snapshot a subscription answer carries, which is the server naming
   * the whole truth at once.
   *
   * Read by the bars themselves in all three kits; the backup's run goes on this
   * channel.
   */
  get progress(): HilosTableProgressState {
    return this.progressState
  }

  /**
   * How the last bulk run on this table ended: how many rows it changed, and every
   * row it did not, by name.
   *
   * It is NOT the reply to the action. The reply said the run was accepted — a run
   * over a condition outlives the client's action timeout — and this is what arrived
   * when the work was actually over.
   *
   * Like a bar, it does not belong to the window: paging, filtering and re-sorting
   * leave it standing, because it is about the work and not about what is on screen.
   * It stands until the next run on this table begins, which is the one thing that
   * clears it, or the reader dismisses it through {@link dismissBulkReport}.
   *
   * The room of live messages reads it in all three kits.
   */
  get bulk(): HilosTableBulkState {
    return this.bulkState
  }

  /**
   * The window size, as the last window that arrived said it was.
   *
   * What a view counts the skeleton rows by when the previous window was empty — a reader
   * who reset the filters out of "Nothing found" is waiting for a full window, and a
   * skeleton of zero rows would say nothing is coming.
   */
  get pageSize(): ReadonlySignal<number> {
    return this.pageSizeSignal
  }

  /**
   * The action behind the last of this receiver's own creates to land in the
   * window, or null when none has or the write was not tracked. A surface reads it
   * to recognize the result of a press it is still showing as in flight.
   */
  get ownCreateRequestId(): ReadonlySignal<string | null> {
    return this.ownCreateRequestIdSignal
  }

  /** Last tracked window or refusal applied, published after the controller update. */
  get lastAppliedWindowRequestId(): ReadonlySignal<string | null> {
    return this.lastAppliedWindowRequestIdSignal
  }

  /**
   * Advances after each usable window snapshot, including an empty one.
   * Any held row focus has been renewed before this revision is published.
   */
  get appliedWindowRevision(): ReadonlySignal<number> {
    return this.appliedWindowRevisionSignal
  }

  get [applyingTableWindow](): ReadonlySignal<boolean> {
    return this.tableWindowApplying
  }

  /** Publish the revision after the entire result, including its status and controls. */
  [applyTableWindow](
    options: TableWindowApplication,
    update: () => void,
  ): void {
    this.refuseInsideNotification('applyTableWindow')
    const previous = this.windowApplication
    const application = { ...options, applied: false }
    this.windowApplication = application
    this.appliedWindowOwner = undefined
    try {
      this.tableWindowApplying.set(true)
      if (options.isCurrent()) update()
      if (application.applied && options.isCurrent()) {
        this.appliedWindowOwner = options.isCurrent
      }
    } finally {
      this.windowApplication = previous
      if (!previous) {
        const ownsResult = this.appliedWindowOwner
        this.appliedWindowOwner = undefined
        this.tableWindowApplying.set(false)
        if (ownsResult?.()) this.publishAppliedWindow()
      }
    }
  }

  /** A cold sink may learn the section's opening size and order on its first window. */
  [matchesRetainedWindow](
    descriptor: TableViewportDescriptor | null,
    opening?: { sort: TableSortOrder | undefined; limit: number },
  ): boolean {
    const orderKnown = this.openingOrderKnown.get()
    if (!descriptor) {
      return !orderKnown && sameJsonValue(this.filterSignal.get(), {})
    }
    if (!orderKnown && !opening) return false

    const current = this.currentDescriptor()
    return sameWindowDescriptor(
      orderKnown || !opening
        ? current
        : { ...current, sort: opening.sort ?? null, limit: opening.limit },
      descriptor,
    )
  }

  /**
   * Request this controller's controls after a result it cannot apply.
   *
   * @return False only when a cold controller has no opening order and size to ask with.
   */
  [correctTableWindow](
    opening?: { sort: TableSortOrder | undefined; limit: number },
    requestId?: string,
  ): boolean {
    this.refuseInsideNotification('correctTableWindow')
    if (requestId !== undefined) this.completeWindowRequest(requestId, false)
    if (this.windowRequestPending || this.disposed) return true
    if (!this.openingOrderKnown.get()) {
      if (!opening) return false
      this.learnOpeningControls(opening.sort, opening.limit)
      this.openingOrderKnown.set(true)
    }
    if (this.windowApplication?.isCurrent() !== false) this.send()
    return true
  }

  /** Whether the current viewport request still awaits its matching outcome. */
  get hasPendingWindowRequest(): boolean {
    return this.windowRequestPending
  }

  /** A no-id snapshot remains authoritative; only the latest outstanding tracked id answers an ask. */
  acceptsWindowResponse(requestId?: string): boolean {
    return (
      !this.disposed &&
      (requestId === undefined ||
        (this.windowRequestPending &&
          requestId === this.latestWindowRequest?.id))
    )
  }

  /** Cancel waiting without replaying an ask; the subscription delivers the desired window. */
  resetWindowRequests(): void {
    this.refuseInsideNotification('resetWindowRequests')
    this.windowRequestEpoch += 1
    this.catchUpSorted = null
    this.latestWindowRequest = null
    this.windowRequestPending = false
    this.lastAppliedWindowRequestIdSignal.set(null)
    this.clearWindowPending()
    const resetText = (): void => {
      this.textWindowActive = false
      this.textExpansionOwner.clear()
    }
    if (this.disposed) {
      resetText()
    } else {
      this.withPresentationUpdate({ kind: 'reset' }, resetText)
    }
  }

  /**
   * Server milliseconds of the first failure since this table's window stopped receiving
   * its live changes, or null while they arrive. The view turns it into the reader's own
   * clock (`hilosTableFrozenLabel`, tableFrozen.ts).
   */
  get frozenSince(): ReadonlySignal<number | null> {
    return this.frozenSinceSignal
  }

  /**
   * Ask the backend for this table's window again, unchanged.
   *
   * Not how a table opens — the first window arrives with the page's own answer since
   * HIL-642 — but how a page refreshes one that nothing else would refresh: an action whose
   * result the table cannot learn about live, such as a retry on the delivery journal, which
   * has no deltas of its own. A table on a live source never needs this.
   */
  refresh(): void {
    this.refuseInsideNotification('refresh')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.geometryOwner.invalidateWindow()
      this.textWindowActive = false
      this.textExpansionOwner.clear()
      this.send()
    })
  }

  /**
   * Show what the window has been told about but cannot show: ask for the window again.
   *
   * The press behind the announcement strip, and deliberately nothing of its own — this is
   * the same window change a filter, an order or a page turn makes, at the same address. So
   * the reader keeps the place it was standing at, and what comes back is exactly what a
   * reload would have given: pending, placeholders, highlights, marks and the announcements
   * themselves all go, and the server's answer is the whole truth again.
   */
  show(): void {
    this.refuseInsideNotification('show')
    if (!this.windowControlsAvailable.get()) return
    this.changeWindow()
  }

  /**
   * Set the search filter and return to the first page, discard pending (the new
   * window is authoritative), then request the new window. An empty query drops
   * the search filter entirely.
   *
   * @param query The raw search text.
   */
  setSearch(query: string): void {
    this.refuseInsideNotification('setSearch')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      const filter = { ...this.filterSignal.get() }
      if (query.trim() === '') {
        delete filter[SEARCH_FILTER_KEY]
      } else {
        filter[SEARCH_FILTER_KEY] = query
      }
      this.filterSignal.set(filter)
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Set one domain filter-map entry and return to the first page, discard pending
   * (the new window is authoritative), then request the new window. A null /
   * undefined / empty-string value clears the entry, so a "no filter" option maps
   * to dropping the key rather than sending an empty value the backend must
   * special-case. The free-text search box has its own {@link setSearch}; this
   * drives the domain filters a page renders as its own controls (channel, status,
   * period, …), which ride the same open filter map to the backend query. It is
   * the one-entry case of {@link setFilters}, so the clearing rule lives in one
   * place.
   *
   * @param key The filter-map key (matches the backend TableQueryDTO filter key).
   * @param value The new value, or null/undefined/'' to clear the key.
   */
  setFilter(key: string, value: unknown): void {
    this.refuseInsideNotification('setFilter')
    this.setFilters({ [key]: value })
  }

  /**
   * Replace the complete opening and current filter before size and order are known.
   * Repeated initialization follows a route that changes before the first metadata.
   * It sends nothing and leaves request tracking and the reset baseline unchanged.
   * Once metadata is known, including a mismatched window, or after disposal, it does nothing.
   *
   * @param filter The full expected filter map; undefined object members are absent on the wire.
   */
  initializeFilter(filter: Readonly<Record<string, unknown>>): void {
    this.refuseInsideNotification('initializeFilter')
    if (this.disposed || this.openingOrderKnown.get()) return
    this.openingFilter = { ...filter }
    this.filterSignal.set({ ...filter })
  }

  /**
   * Set SEVERAL domain filter-map entries in one window change, then behave
   * exactly as {@link setFilter} does — the clearing rule is the same and lives
   * here, and the entries not named are left as they are.
   *
   * One control over two keys is what needs this: a date range writes both of
   * its bounds, and setting them one at a time would send two windows and show a
   * window filtered by a start with no end in between.
   *
   * @param values The filter-map entries to write; a null/undefined/'' value clears its key.
   */
  setFilters(values: Record<string, unknown>): void {
    this.refuseInsideNotification('setFilters')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      const filter = { ...this.filterSignal.get() }
      for (const [key, value] of Object.entries(values)) {
        if (value === null || value === undefined || value === '') {
          delete filter[key]
        } else {
          filter[key] = value
        }
      }
      this.filterSignal.set(filter)
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Return the filters to the reset baseline and request that
   * window — what the "Reset filters" control of the "Nothing found" state does.
   *
   * The baseline is `initialFilter`, and that is what a reset comes back
   * to rather than an empty map: a route preset arrives that way, so resetting
   * to empty would turn the log of one channel into the log of all of them. The
   * search box is cleared along with the filters, being an entry of the very
   * same map — and "Nothing found" names the query and the filters together.
   */
  resetFilters(): void {
    this.refuseInsideNotification('resetFilters')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.filterSignal.set({ ...(this.options.initialFilter ?? {}) })
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Sort by a field — a cycle of three states on the clicked field: ascending,
   * descending, then the order the table opened with (no initial order means the
   * backend's own order). Which state comes next is read from the state on
   * display, not from a click count: a state already on display is skipped, so
   * the column the table opened sorted by has no dead click, and clicking any
   * other column starts its cycle at ascending. Return to the first page, then
   * request the new window.
   *
   * A click always leaves an order of one column, so it is also how a composite
   * order is left: the mockup gives the header that job, and a click that added
   * a column to the order would be the free builder the backend refuses to serve.
   *
   * @param field The field key to sort by.
   */
  setSort(field: string): void {
    this.refuseInsideNotification('setSort')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      const current = this.orderSignal.get()
      const cycle: readonly (TableSortOrder | undefined)[] = [
        [{ field, direction: 'asc' }],
        [{ field, direction: 'desc' }],
        this.openingOrder,
      ]
      const shown = cycle.findIndex((state) => isSameOrder(state, current))
      const next = cycle.findIndex(
        (state, position) => position > shown && !isSameOrder(state, current),
      )
      const state = next < 0 ? cycle[0] : cycle[next]
      if (isSameOrder(state, this.openingOrder)) {
        // The cycle came home, and coming home is one operation however it was
        // asked for — through the last click of the cycle here, or through the
        // reset a page offers on its own.
        this.resetOrder()

        return
      }
      this.orderSignal.set(state)
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Run the window in one of the orders the menu offers. The order is taken
   * whole — the reader picks it from the list rather than assembling it — and the
   * backend holds it against the orders it declares before any of it reaches a
   * query; an order of one column it takes by any column it declares sortable.
   * Return to the first page, then request the new window.
   *
   * Called by the "Order" menu — its composite items and, below md, its items of
   * one column.
   *
   * @param order The order to run the window in.
   */
  setOrder(order: TableSortOrder): void {
    this.refuseInsideNotification('setOrder')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.orderSignal.set(order)
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Return to the order the table opened with — for a table without an initial
   * one that is no order at all, the backend's own — return to the first page,
   * then request the new window. The last click of a column's cycle arrives
   * here; a page is free to call it from a reset control of its own.
   */
  resetOrder(): void {
    this.refuseInsideNotification('resetOrder')
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.orderSignal.set(this.openingOrder)
      this.resetAddress()
      this.changeWindow()
    })
  }

  /**
   * Jump to a zero-based page, clamped into `[0, pageCount - 1]`, then request that
   * page's window. This is the one address an anchor cannot express: page seven has no
   * anchor until somebody has shown it, so the server is asked for it by number and
   * counts to it from whichever end of the set is nearer.
   *
   * Use {@link nextPage} and {@link prevPage} for the neighbours — their boundary is
   * already in hand, and asking for them by number would count rows for nothing.
   *
   * Does nothing while the total is not exact: a page number is a place counted from an
   * end of the set, and without the size of the set there is no such place to jump to.
   *
   * @param page The requested zero-based page index.
   */
  setPage(page: number): void {
    this.refuseInsideNotification('setPage')
    if (!this.windowControlsAvailable.get()) return
    const pageCount = this.pageCount.get()
    if (pageCount === null) {
      return
    }
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      const target = Math.min(Math.max(0, page), Math.max(0, pageCount - 1))
      this.pageSignal.set(target)
      this.addressSignal.set({
        anchor: null,
        anchorDirection: 'after',
        pageIndex: target,
      })
      this.changeWindow()
    })
  }

  /**
   * Go to the next page, then request it. Does nothing where the next side of
   * {@link paging} is closed, which is also what the view disables the control by — one
   * state, read in one place.
   *
   * The address sent is exactly the one that state holds ({@link nextAddress}), so the
   * press cannot ask for anything the control did not offer.
   */
  nextPage(): void {
    this.refuseInsideNotification('nextPage')
    const address = this.paging.get().next
    if (address === null) {
      return
    }
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.addressSignal.set(address)
      this.pageSignal.set(this.pageSignal.get() + 1)
      this.changeWindow()
    })
  }

  /**
   * Go to the previous page, then request it. Does nothing where the previous side of
   * {@link paging} is closed.
   *
   * The address sent is exactly the one that state holds ({@link previousAddress}).
   */
  prevPage(): void {
    this.refuseInsideNotification('prevPage')
    const address = this.paging.get().previous
    if (address === null) {
      return
    }
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.addressSignal.set(address)
      this.pageSignal.set(Math.max(0, this.pageSignal.get() - 1))
      this.changeWindow()
    })
  }

  /**
   * The address Next asks by: the rows after the last place the server named for the
   * window. The place outlives its row, so a window whose last row left the screen is
   * still paged from where that row stood.
   *
   * An empty window was named no place and is paged from the address it was asked by: the
   * anchor of that address read forward, or the page after the number it was jumped to. An
   * empty window at the start of the set has neither, and so no address: asking for the
   * same window again is not paging.
   *
   * @return The address, or null where the window has nothing to be paged on from.
   */
  private nextAddress(): TablePagingAddress | null {
    const last = this.lastAnchorSignal.get()
    if (last !== null) {
      return { anchor: last, anchorDirection: 'after', pageIndex: null }
    }
    const { anchor, pageIndex } = this.addressSignal.get()
    if (anchor !== null) {
      return { anchor, anchorDirection: 'after', pageIndex: null }
    }

    return pageIndex === null
      ? null
      : { anchor: null, anchorDirection: 'after', pageIndex: pageIndex + 1 }
  }

  /**
   * The address Back asks by: the rows before the first place the server named for the
   * window, which outlives its row the way the last place does.
   *
   * Two cases are not simply "the rows before the first one". With less than a page to the
   * left, the START of the set is asked for instead: a window standing at rows 12–21 of a
   * page of ten would otherwise step back to 2–11, and then hand back a first page of one
   * row — while the row the reader came back for is the one at the top. And an empty
   * window was named no place, so the way back is read off the address it was asked by:
   * the anchor of that address read the other way round, or the page before the number it
   * was jumped to.
   *
   * @return The address, or null where the window has nothing to be paged back from.
   */
  private previousAddress(): TablePagingAddress | null {
    const rowsBefore = this.rowsBeforeSignal.get()
    if (rowsBefore !== null && rowsBefore < this.pageSizeSignal.get()) {
      return SET_START
    }
    const first = this.firstAnchorSignal.get()
    if (first !== null) {
      return { anchor: first, anchorDirection: 'before', pageIndex: null }
    }
    const { anchor, anchorDirection, pageIndex } = this.addressSignal.get()
    if (anchor !== null) {
      return {
        anchor,
        anchorDirection: anchorDirection === 'after' ? 'before' : 'after',
        pageIndex: null,
      }
    }

    return pageIndex === null
      ? null
      : {
          anchor: null,
          anchorDirection: 'after',
          pageIndex: Math.max(0, pageIndex - 1),
        }
  }

  /**
   * Ingest a refusal of this table's window (`table_window_refused`, or the
   * `refusedWindows` section of a page answer).
   *
   * The table stands empty and loaded: there is no window to draw, and waiting
   * for one would be the skeleton that never ends. Filter, search, order, page
   * and the bars of work stay — changing the window is how the reader asks again.
   * Any window that arrives next is the way out.
   *
   * @param errorCode Machine-readable reason the server named. The view does not
   *   branch on it — one phrase covers every code.
   * @param requestId Request this refusal answers, absent for an untracked delivery.
   */
  ingestRefusal(errorCode: string, requestId?: string): void {
    this.refuseInsideNotification('ingestRefusal')
    if (!this.acceptsWindowResponse(requestId)) {
      return
    }
    // A tracked read refusal is for the descriptor the server installed.
    const sorted = this.receiveRequestSort(requestId)
    this.withPresentationUpdate({ kind: 'refusal' }, () => {
      this.catchUpSorted = sorted
      this.deliveredSorted = null
      this.geometryOwner.replaceWindow([])
      this.textWindowActive = false
      this.textExpansionOwner.clear()
      this.refusalSignal.set(errorCode)
      this.frozenSinceSignal.set(null)
      this.clearPending()
      this.publishWindow([])
      this.totalCountSignal.set(0)
      this.totalExactSignal.set(true)
      this.firstAnchorSignal.set(null)
      this.lastAnchorSignal.set(null)
      this.rowsBeforeSignal.set(null)
      this.hasRowsBeforeSignal.set(false)
      this.hasRowsAfterSignal.set(false)
      this.loadedSignal.set(true)
      this.clearHighlights()
      this.clearAnnounced()
      this.selectedKeysSignal.set(new Set())
      this.expandedKeysSignal.set(new Set())
    })
    this.completeWindowRequest(requestId)
  }

  /**
   * Ingest word that this table's window stopped receiving its live changes
   * (`table_viewport_frozen`).
   *
   * Nothing on the table moves: the rows, the pending changes and the marks stay as they
   * are, and the live line says since when they may be out of date. The first moment is
   * kept — the server says it once per freeze, and a second word would still be about the
   * same failure. The next window, the one the server sends on its own when the road is
   * back or one the reader asks for, clears it, and so does a refusal. A table standing in
   * a refusal takes no freeze, like every other live frame: there are no rows on it to be
   * out of date, and the window that ends the freeze ends the refusal too.
   *
   * @param since Server milliseconds of the first failure.
   */
  ingestFrozen(since: number): void {
    this.refuseInsideNotification('ingestFrozen')
    if (
      this.refusalSignal.get() !== null ||
      this.frozenSinceSignal.get() !== null
    ) {
      return
    }
    this.frozenSinceSignal.set(since)
  }

  /**
   * Ingest a window snapshot from the backend (`table_window`): replace the
   * displayed rows and the total count, and drop any leftover pending, placeholders
   * and marks — the fresh window is authoritative. Called by the subscription
   * wiring; the rows are already normalized to references.
   *
   * The marks are put out here and not only where a window is asked for, because a
   * window also arrives where nobody asked: a tab coming back after a broken socket
   * gets its windows served back to it. A countdown started before that break would
   * be pointing at a row of the window that replaced the one it was started for.
   *
   * A window is also the only thing that makes an inexact total exact again: it is the one
   * moment the set is read, so a window that stopped at the ceiling last time may well come
   * back with a number this time, and the other way round.
   *
   * The window names its own edges, and they replace the ones held: whether there is a
   * page on either side is the server's word, never something worked out here.
   *
   * It also names the order it ran in, and the table takes that order as its own — the
   * header arrow and the "Order" menu show what the server gave, so a viewer whose sort
   * the server took off is shown none. One window leaves the order alone: an unsolicited
   * one arriving while a tracked ask is still unanswered. That ask carries the order the
   * reader has just chosen, and the next ask must carry it too; the answer to it is what
   * names the order that ran.
   *
   * @param rows The window's rows, in display order.
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   * @param firstAnchor Place the first row sits at, or null when the window is empty.
   * @param lastAnchor Place the last row sits at, or null when the window is empty.
   * @param limit How many rows the window carries — the size the backend served it at.
   * @param rowsBefore Rows of the set standing before the window, or null when it reports none.
   * @param requestId Request this window answers, absent for an unsolicited snapshot.
   * @param edges The server's word on the two edges; left out, no rows stand on either side.
   * @param order The order the frame says the window ran in; left out, the table's order stays.
   * @param subscriptionSorted Whether a page subscription snapshot ran a sort.
   */
  ingestWindow(
    rows: readonly TableRow[],
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    limit: number,
    rowsBefore: number | null = null,
    requestId?: string,
    edges: TableWindowEdges = NO_ROWS_BEYOND,
    order?: TableWindowOrder,
    subscriptionSorted?: boolean,
  ): void {
    this.refuseInsideNotification('ingestWindow')
    if (!this.acceptsWindowResponse(requestId)) {
      return
    }
    const application = this.windowApplication
    const isCurrent = () => application?.isCurrent() !== false
    const requestSort = this.receiveRequestSort(requestId)
    let sorted = subscriptionSorted ?? requestSort
    if (order !== undefined) {
      sorted = (order.sort?.length ?? 0) > 0
    } else if (
      subscriptionSorted === undefined &&
      requestId === undefined &&
      (this.frozenSinceSignal.get() !== null ||
        this.refusalSignal.get() !== null)
    ) {
      sorted =
        this.catchUpSorted === undefined
          ? this.deliveredSorted
          : this.catchUpSorted
    }
    // The reader's latest choice of order rides the ask still outstanding.
    const namedOrder =
      requestId !== undefined || !this.windowRequestPending ? order : undefined
    this.withPresentationUpdate({ kind: 'window' }, () => {
      this.deliveredSorted = sorted
      this.catchUpSorted = undefined
      this.refusalSignal.set(null)
      this.frozenSinceSignal.set(application?.frozenSince ?? null)
      this.clearHighlights()
      this.clearPending()
      this.recordedMembershipKnown = true
      const asked = this.addressSignal.get()
      this.windowEvictsTop =
        asked.pageIndex === null && asked.anchorDirection === 'before'
      for (const [index, row] of rows.entries()) {
        this.recordedPositions.set(row.rowKey, index)
      }
      this.geometryOwner.replaceWindow(rows.map((row) => row.rowKey))
      this.textExpansionOwner.clear()
      this.textWindowActive = true
      const heldFooter = this.heldFooterSignal.get()
      if (heldFooter === null)
        this.heldFooterSignal.set(this.frame.footer.get())
      try {
        if (!isCurrent()) return
        if (
          namedOrder !== undefined &&
          !isSameOrder(namedOrder.sort, this.orderSignal.get())
        ) {
          this.orderSignal.set(namedOrder.sort)
        }
        this.publishWindow(rows.map((row) => this.liveEntry(row)))
        if (!isCurrent()) return
        this.totalCountSignal.set(Math.max(0, totalCount))
        this.totalExactSignal.set(totalExact)
        this.firstAnchorSignal.set(firstAnchor)
        this.lastAnchorSignal.set(lastAnchor)
        this.rowsBeforeSignal.set(
          rowsBefore === null ? null : Math.max(0, rowsBefore),
        )
        this.hasRowsBeforeSignal.set(edges.hasRowsBefore)
        this.hasRowsAfterSignal.set(edges.hasRowsAfter)
        this.pageSizeSignal.set(Math.max(1, Math.trunc(limit)))
      } finally {
        if (heldFooter === null) this.heldFooterSignal.set(null)
      }
      this.loadedSignal.set(true)
      this.clearAnnounced()
      if (isCurrent() && this.focusKey !== null) {
        // The dialog over the row in focus stays open across windows: a page turn, a search and
        // a reconnect all bring one, with the row in it or not. The body is taken from the window
        // when the row is there; either way the focus is said again, and the server answers with
        // the body only when the window it now holds lacks the row — the one rule that closes
        // both the race (the row left while the focus was in flight) and the reconnect.
        const held = rows.find((row) => row.rowKey === this.focusKey)
        if (held !== undefined) {
          this.focusBodySignal.set(held)
        }
        if (isCurrent() && application?.mode !== 'display') {
          this.sendFocus(this.focusKey)
        }
      }
      // A window also arrives where nobody changed one — a refresh a page asked for,
      // a re-subscribe after a broken socket — and there the marks stay: the raw keys
      // are narrowed to the rows that came, and the condition is untouched, being about
      // the filter, which did not move. A window CHANGE has already cleared both.
      const arrived = new Set(rows.map((row) => row.rowKey))
      this.selectedKeysSignal.set(
        new Set(
          [...this.selectedKeysSignal.get()].filter((key) => arrived.has(key)),
        ),
      )
      this.expandedKeysSignal.set(
        new Set(
          [...this.expandedKeysSignal.get()].filter((key) => arrived.has(key)),
        ),
      )
    })
    if (!isCurrent() || application?.mode === 'display') return
    this.completeWindowRequest(requestId)
    if (application) {
      application.applied = application.frozenSince === undefined
    } else {
      this.publishAppliedWindow()
    }
  }

  private publishAppliedWindow(): void {
    this.appliedWindowRevisionSignal.set(
      this.appliedWindowRevisionSignal.get() + 1,
    )
  }

  /**
   * Ingest the window that arrived with the page's own subscription answer (HIL-642).
   *
   * The same window as any other, naming the order it ran in as a standalone reply does: a
   * viewer's field scope may have narrowed the requested sort before it was stored, and
   * either frame says what was left of it. What only this one settles is where a reset of
   * the order goes home to, which the first subscription window teaches.
   *
   * The first such window of a table that held none is also where the table says what its
   * columns draw ({@link TableViewportControllerOptions.sendRendered}): the server built that
   * window without knowing.
   *
   * It also carries the work running on the table, and that list REPLACES what has been
   * collected, an empty one clearing it. This is the only cure for a bar left standing by a
   * socket that broke mid-run: while there was no connection the end could not arrive, and
   * resubscribing is the moment the server names the truth in full. A window that merely
   * changes ({@link ingestWindow}) leaves the bars alone — a window has nothing to say about
   * them.
   *
   * @param rows The window's rows, in display order.
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   * @param firstAnchor Place the first row sits at, or null when the window is empty.
   * @param lastAnchor Place the last row sits at, or null when the window is empty.
   * @param limit How many rows the window carries — the size the backend served it at.
   * @param sort The order the window ran in, or undefined when it ran in none.
   * @param filter The complete actual filter used to build this window.
   * @param progress The work running on the table, as the answer names it in full.
   * @param rowsBefore Rows of the set standing before the window, or null when it reports none.
   * @param edges The server's word on the two edges; left out, no rows stand on either side.
   */
  ingestSubscriptionWindow(
    rows: readonly TableRow[],
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    limit: number,
    sort: TableSortOrder | undefined,
    filter: Readonly<Record<string, unknown>>,
    progress: readonly HilosTableProgressFrame[],
    rowsBefore: number | null = null,
    edges: TableWindowEdges = NO_ROWS_BEYOND,
  ): void {
    this.refuseInsideNotification('ingestSubscriptionWindow')
    if (!this.acceptsWindowResponse()) {
      return
    }
    const application = this.windowApplication
    this.withPresentationUpdate({ kind: 'window' }, () => {
      // The descriptor is explicit even if these rows do not match the current filter.
      const sorted = (sort?.length ?? 0) > 0
      if (application?.mode === 'display') {
        if (sameJsonValue(filter, this.filterSignal.get())) {
          this.ingestWindow(
            rows,
            totalCount,
            totalExact,
            firstAnchor,
            lastAnchor,
            limit,
            rowsBefore,
            undefined,
            edges,
            undefined,
            sorted,
          )
        }
        return
      }
      this.catchUpSorted = sorted
      this.replaceProgress(progress)
      // A refusal ends the skeleton without teaching the window's size or order.
      // Its first successful subscription answer still needs the rendered declaration.
      const firstSubscriptionWindow = !this.openingOrderKnown.get()
      const declareRendered =
        firstSubscriptionWindow ||
        (!this.loadedSignal.get() && !this.windowRequestPending)
      const wasReady =
        this.loadedSignal.get() &&
        !firstSubscriptionWindow &&
        this.refusalSignal.get() === null
      if (firstSubscriptionWindow) {
        // Where the sort cycle and a reset come home to: the order the table opened in, which
        // is the backend's declaration and never a later choice of the reader's.
        //
        // Taken BEFORE the order itself is published: this is a plain field, not a signal, so
        // nothing recomputes when it lands, and the menu built off the order would otherwise
        // word its way home from the moment before the table knew where home was.
        this.learnOpeningControls(sort, limit, !this.windowRequestPending)
      }
      if (application?.mode === 'controls') {
        this.openingOrderKnown.set(true)
        return
      }
      if (
        !sameJsonValue(filter, this.filterSignal.get()) ||
        application?.mode === 'correct'
      ) {
        // Learn only unknown metadata. A reconnect with a different filter must
        // preserve the reader's current order, size and address as well as its filter.
        // A standalone snapshot may have ended loading without an order. Wait
        // for the matching window before its first facet declaration can run.
        if (firstSubscriptionWindow) this.loadedSignal.set(false)
        this.openingOrderKnown.set(true)
        if (application?.mode === 'correct') this[correctTableWindow]()
        else if (application?.isCurrent() !== false) this.send()
        return
      }
      // An unsolicited subscription window may land while the reader's newer, tracked
      // order is still in flight. Its sort describes that snapshot, not the request now
      // on screen; only the matching answer may replace the reader's choice.
      if (!this.windowRequestPending) this.orderSignal.set(sort)
      this.ingestWindow(
        rows,
        totalCount,
        totalExact,
        firstAnchor,
        lastAnchor,
        limit,
        rowsBefore,
        undefined,
        edges,
        undefined,
        sorted,
      )
      if (application?.isCurrent() === false) return
      this.openingOrderKnown.set(true)
      if (wasReady) {
        // A new owner holds the window again but has never heard this loaded controller's
        // options. First knowledge and refusal recovery declare through windowReady.
        const facets = this.facetOptions.get()
        if (Object.keys(facets).length > 0) {
          this.options.sendFacets?.(facets)
        }
      }
      if (
        declareRendered &&
        this.renderedKeys.get().length > 0 &&
        this.options.sendRendered !== undefined
      ) {
        // The first window of a table that had none was served before the table mounted, so the
        // server holds it without the fields the columns draw. A table coming back after a broken
        // socket already reported them with its window, and a later answer to the same page finds
        // this table loaded: only this one window ever needs telling (HIL-880).
        this.options.sendRendered(this.renderedKeys.get())
      }
    })
  }

  private learnOpeningControls(
    sort: TableSortOrder | undefined,
    limit: number,
    setCurrentOrder = true,
  ): void {
    this.openingOrder = sort
    if (setCurrentOrder) this.orderSignal.set(sort)
    this.pageSizeSignal.set(Math.max(1, Math.trunc(limit)))
  }

  /**
   * Ingest the counts beside the options of this table's dropdown filters
   * (`table_facet_counts`), laid over the ones held filter by filter: a frame names
   * only the filters whose counts moved, and changing one filter moves the counts of
   * every other filter while its own stay where they were. Like the total, counts
   * describe the set rather than a row, so they are never gated as pending.
   *
   * @param facets The counts the frame carried, by filter key.
   */
  ingestFacetCounts(facets: TableFacetCountsByFilter): void {
    this.refuseInsideNotification('ingestFacetCounts')
    const held = { ...this.facetCountsSignal.get() }
    for (const [filterKey, facet] of Object.entries(facets)) {
      held[filterKey] = {
        any: { count: facet.any.count, exact: facet.any.exact },
        options: new Map(
          Object.entries(facet.options).map(([option, count]) => [
            option,
            { count: count.count, exact: count.exact },
          ]),
        ),
      }
    }
    this.facetCountsSignal.set(held)
  }

  /**
   * Ingest a live count update (`table_viewport_count`): set the total — and thus
   * the page count — at once. The count is navigation metadata, not row content,
   * so it is never gated as pending; the pager reflects the real total at once,
   * even while a removed row still shows as a placeholder.
   *
   * The word on the rows after the window is replaced only by a frame that carries it: a
   * frame without it leaves the word standing, whether the total is exact or not. One
   * count needs no word. An exact zero is a set with no rows on either side of anything,
   * so both edges go out at once — also while a row whose removal waits for Apply is still
   * on the screen, or Next would lead off a set that is gone.
   *
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   * @param hasRowsAfter Whether unheld rows follow the window, omitted when the server did not say.
   */
  ingestCount(
    totalCount: number,
    totalExact: boolean,
    hasRowsAfter?: boolean,
  ): void {
    this.refuseInsideNotification('ingestCount')
    if (this.refusalSignal.get() !== null) {
      return
    }
    this.totalCountSignal.set(Math.max(0, totalCount))
    this.totalExactSignal.set(totalExact)
    if (totalExact && totalCount <= 0) {
      this.hasRowsBeforeSignal.set(false)
      this.hasRowsAfterSignal.set(false)
    } else if (hasRowsAfter !== undefined) {
      this.hasRowsAfterSignal.set(hasRowsAfter)
    }
    this.settleEmptyWindow()
  }

  /**
   * Ingest word of a row this window has not shown — created, or brought into it by an
   * edit (`table_viewport_announce`): count it under its place and take the counts.
   *
   * The counts are taken the way {@link ingestCount} takes them, because that is what
   * they are — the announcement carries the same total shift the count would have, and
   * from an edit no shift at all. What is new is the key: a row already announced under
   * either place is counted once, so a repeat of the frame moves nothing.
   *
   * Nothing is shown by this. The row has no body here and never enters the window; the
   * only way to see it is {@link show}, which asks the server for the window again.
   *
   * @param rowKey Key of the row the window has not shown.
   * @param placement Where the row falls against the window — above it or inside it.
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   */
  ingestAnnounce(
    rowKey: string,
    placement: TableAnnouncePlacement,
    totalCount: number,
    totalExact: boolean,
  ): void {
    this.refuseInsideNotification('ingestAnnounce')
    if (this.refusalSignal.get() !== null) {
      return
    }
    this.ingestCount(totalCount, totalExact)
    if (this.announcedAbove.has(rowKey) || this.announcedInside.has(rowKey)) {
      return
    }
    if (placement === 'above') {
      this.announcedAbove.add(rowKey)
    } else {
      this.announcedInside.add(rowKey)
    }
    this.refreshAnnouncedSignal()
  }

  /**
   * Ingest word that a row this window does not hold was deleted
   * (`table_viewport_unannounce`): take its key back from whichever place holds it.
   *
   * The server does not remember what it announced, so this arrives for every deleted row
   * outside the window; a key this window was never told about, or one a window already
   * cleared, is dropped without touching the announced signal, so a delete that changes
   * nothing on the strip wakes none of its readers. The count is not touched either — the
   * total of the delete arrives on its own frame.
   *
   * @param rowKey Key of the deleted row.
   */
  ingestUnannounce(rowKey: string): void {
    this.refuseInsideNotification('ingestUnannounce')
    if (this.refusalSignal.get() !== null) {
      return
    }
    const above = this.announcedAbove.delete(rowKey)
    const inside = this.announcedInside.delete(rowKey)
    if (!above && !inside) {
      return
    }
    this.refreshAnnouncedSignal()
  }

  /**
   * Ingest one bar of work (`table_progress`): put it up, move it, or take it down.
   *
   * A place holds one bar, and the place is the pair (scope, row key). A frame naming a
   * different `progressKey` REPLACES what stands there — another run has started — while one
   * that says `ended` takes the bar down only when the key matches the bar standing. That
   * asymmetry is the whole of it: without it a late end of the previous run would clear the
   * bar of the run that has just begun, and a bar would vanish over live work — the same break
   * this channel exists to fix, only mirrored.
   *
   * An `ended` for a place that holds nothing does nothing. There is no bar to take down, and
   * minting an empty one to clear would put a flicker on the screen for a run that is over.
   *
   * A row bar belongs to its row key, not to the row's place in the window. Only the end of the
   * work or the server's word that the row is deleted takes it down. A row that left the window
   * or the set keeps its bar, and a frame for its placeholder is taken in, so that the row
   * shows the last move when it comes back; a frame for the placeholder of a deleted row —
   * deleted when it went or after it left — is dropped, because nothing will ever take that
   * bar down again.
   *
   * @param frame The bar as it arrived.
   */
  ingestProgress(frame: HilosTableProgressFrame): void {
    this.refuseInsideNotification('ingestProgress')
    this.withPresentationUpdate(
      {
        kind: 'rows',
        rowKeys: frame.rowKey === undefined ? [] : [frame.rowKey],
      },
      () => {
        if (frame.scope === 'row') {
          const { rowKey } = frame
          if (rowKey === undefined) {
            // Not a second rule: a row bar without its row is already dropped where frames are
            // taken in (bindTableViewport.ts). This is what tells the type system so.
            return
          }
          if (frame.ended === true) {
            if (
              this.rowProgressSignal.get().get(rowKey)?.progressKey ===
              frame.progressKey
            ) {
              this.dropRowProgress(rowKey)
            }

            return
          }
          if (
            this.windowSignal
              .get()
              .some(
                (entry) =>
                  entry.rowKey === rowKey &&
                  entry.kind === 'departed' &&
                  entry.deleted,
              )
          ) {
            return
          }
          this.rowProgressSignal.set(
            new Map(this.rowProgressSignal.get()).set(
              rowKey,
              toTableProgress(frame),
            ),
          )

          return
        }

        const place: WritableSignal<HilosTableProgress | null> =
          frame.scope === 'table'
            ? this.tableProgressSignal
            : this.bulkProgressSignal
        if (frame.ended === true) {
          if (place.get()?.progressKey === frame.progressKey) {
            place.set(null)
          }

          return
        }
        if (
          frame.scope === 'bulk' &&
          this.bulkReportSignal.get()?.progressKey !== frame.progressKey
        ) {
          // A new run is what clears the report of the last one, and nothing else does.
          // Clearing it when the bar of the SAME run moves would erase a report that
          // arrived first, which is the order the server sends the two in.
          this.bulkReportSignal.set(null)
        }
        place.set(toTableProgress(frame))
      },
    )
  }

  /**
   * Ingest the report a bulk run ended with (`table_bulk_report`).
   *
   * It replaces whatever report was standing, because one table shows the outcome of
   * the run that just ended and not a history of them. It is NOT matched against the
   * bar: the report arrives BEFORE the bar comes down, deliberately, so that the room
   * is never left with neither, and a report checked against a bar that is still up
   * would be the same ordering read backwards.
   *
   * @param report The outcome as it arrived.
   */
  ingestBulkReport(report: HilosTableBulkReport): void {
    this.refuseInsideNotification('ingestBulkReport')
    this.bulkReportSignal.set(report)
  }

  /**
   * Ingest a live tail append (`table_viewport_append`): add the new row at the
   * END of the window and set the total. Sent only when this window is the last
   * page with room, so the row fits without pushing any shown row out — there is
   * nothing to gate and it applies at once. The row is already normalized to refs.
   * A row that fits pushes nothing past either edge, so the words on the edges stay.
   *
   * @param row The new row to append, in reference form.
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   * @param firstAnchor Place the first row held by the window sits at after the append.
   * @param lastAnchor Place the last row held by the window sits at after the append.
   */
  ingestAppend(
    row: TableRow,
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
  ): void {
    this.refuseInsideNotification('ingestAppend')
    this.withPresentationUpdate({ kind: 'rows', rowKeys: [row.rowKey] }, () => {
      if (this.refusalSignal.get() !== null) {
        return
      }
      if (this.isLiveRow(row.rowKey)) {
        return
      }
      const previous = this.windowSignal
        .get()
        .filter((entry) => entry.rowKey !== row.rowKey)
      const deliveredCount =
        this.deliveredOrder?.length ?? this.liveRowKeys().length
      this.forgetRowState(row.rowKey)
      this.geometryOwner.addRecord(row.rowKey)
      if (this.deliveredOrder === null) {
        this.recordedPositions.set(row.rowKey, deliveredCount)
      } else {
        this.recordDeliveredPosition(row.rowKey, deliveredCount)
      }
      // The sole append after an exact empty set supplies its entire membership.
      if (
        deliveredCount === 0 &&
        this.loadedSignal.get() &&
        this.totalExactSignal.get() &&
        this.totalCountSignal.get() === 0 &&
        totalExact &&
        totalCount === 1
      ) {
        this.recordedMembershipKnown = true
      }
      this.publishWindow(
        this.releaseReturnedMoves([...previous, this.liveEntry(row)]),
      )
      this.totalCountSignal.set(Math.max(0, totalCount))
      this.totalExactSignal.set(totalExact)
      this.firstAnchorSignal.set(firstAnchor)
      this.lastAnchorSignal.set(lastAnchor)
      this.takeFocusBody(row)
    })
  }

  /**
   * Ingest the receiver's own new row (`table_viewport_own_create`): insert it at
   * the index the server computed and set the total. Sent only to the connection
   * that created the row, and only when the row lands inside this window, so it
   * applies at once — the author is looking at the result of its own press and has
   * nothing to gate against.
   *
   * The window keeps its size: an insert pushes a row past the edge its address
   * reads from, exactly as a reload would, and that row leaves with whatever was queued against it -
   * a pending change nobody can apply any more, or a placeholder standing where a
   * row used to be. The row is already normalized to refs. The pushed row now stands
   * beyond that edge, so the word of that edge is written true: the table saw it go there.
   *
   * The arriving key is cleared of whatever the window still holds under it, the
   * same way {@link applyOwnDelta} clears an own update. A create may reuse the key
   * of a row deleted in this very window: the server has forgotten that row and
   * sends the create, while here its tombstone is still standing — placeholders
   * live until the next window — and without this the key would sit in the window
   * twice, the fresh row rendering as the removed one.
   *
   * `requestId` names the action behind the row and is kept on
   * {@link ownCreateRequestId}, so a surface can tell which of its own presses this
   * row answers — an ack only ever said "accepted", and for a backup the record
   * arrives minutes later. The window itself does not read it.
   *
   * @param row The new row to insert, in reference form.
   * @param position Zero-based index the row takes in the window.
   * @param totalCount Total rows matching the filter.
   * @param totalExact Whether that total is the size of the set rather than the ceiling it stopped at.
   * @param firstAnchor Place the first row held by the re-selected window sits at.
   * @param lastAnchor Place the last row held by the re-selected window sits at.
   * @param requestId Request id of the action that created the row, when it was tracked.
   */
  ingestOwnCreate(
    row: TableRow,
    position: number,
    totalCount: number,
    totalExact: boolean,
    firstAnchor: TableAnchor | null,
    lastAnchor: TableAnchor | null,
    requestId?: string | null,
  ): void {
    this.refuseInsideNotification('ingestOwnCreate')
    this.withPresentationUpdate({ kind: 'window' }, () => {
      if (this.refusalSignal.get() !== null) {
        return
      }
      const fromTop = this.windowEvictsTop
      const delivered = (this.deliveredOrder ?? this.liveRowKeys()).filter(
        (key) => key !== row.rowKey,
      )
      const leaving = Math.max(
        0,
        delivered.length + 1 - this.pageSizeSignal.get(),
      )
      const evicted = new Set(
        fromTop
          ? delivered.splice(0, leaving)
          : delivered.splice(delivered.length - leaving, leaving),
      )
      const previous = this.windowSignal.get()
      const rows = previous.filter(
        (shown) => shown.rowKey !== row.rowKey && !evicted.has(shown.rowKey),
      )
      // The reselect supplies a recorded index only for the new occurrence.
      // The other keys still enumerate the reselect when Add extended the whole set.
      this.recordedMembershipKnown =
        this.recordedMembershipKnown &&
        leaving === 0 &&
        this.totalExactSignal.get() &&
        this.totalCountSignal.get() === delivered.length &&
        totalExact &&
        totalCount === delivered.length + 1
      this.recordedPositions.clear()
      this.recordDeliveredPosition(row.rowKey)
      this.forgetRowState(row.rowKey)
      this.geometryOwner.addRecord(row.rowKey)
      for (const key of evicted) {
        this.recordDeliveredPosition(key)
        this.geometryOwner.retireRecord(key)
      }
      this.recordDeliveredPosition(row.rowKey, position)
      rows.splice(
        this.deliveredPositionIndex(rows, row.rowKey),
        0,
        this.liveEntry(row),
      )
      for (const key of evicted) {
        this.forgetRowState(
          key,
          previous.find((entry) => entry.rowKey === key)?.occurrence,
        )
      }
      this.publishWindow(this.releaseReturnedMoves(rows))
      this.ownCreateRequestIdSignal.set(requestId ?? null)
      this.totalCountSignal.set(Math.max(0, totalCount))
      this.totalExactSignal.set(totalExact)
      this.firstAnchorSignal.set(firstAnchor)
      this.lastAnchorSignal.set(lastAnchor)
      if (evicted.size > 0) {
        if (fromTop) {
          this.hasRowsBeforeSignal.set(true)
        } else {
          this.hasRowsAfterSignal.set(true)
        }
      }
      this.takeFocusBody(row)
    })
  }

  /**
   * Take one live row delta: apply it now, or accumulate it as pending.
   *
   * A `row_updated` leaves the row in its last delivered slot. If a move to a
   * known slot is still pending, the update replaces the queued body. Otherwise
   * the values land at once and raise no badge. A `row_moved` or `row_removed`
   * waits for Apply while the delivered order advances as positions arrive.
   *
   * A delta is kept only when its row is in the current window (anchored by row-id).
   * A backend-tagged own-change is the ONE exception to the gate: the server marks the
   * delta `own` for the connection that authored it, and it applies immediately via
   * {@link applyOwnDelta}. There used to be a second — a backend could declare an
   * ordinary mutation live to step around the gate, for the sake of a row reporting work
   * in progress. That row is a bar of its own now, and the door went with it (HIL-820).
   *
   * A freshness delta is taken before any of those doors and passes through none of
   * them: it changes no value, so there is nothing for the gate to hold, and nothing
   * queued for the row may be resolved by it.
   *
   * @param delta The normalized viewport delta.
   */
  ingestDelta(delta: TableViewportDelta): void {
    this.refuseInsideNotification('ingestDelta')
    this.withPresentationUpdate(
      { kind: 'rows', rowKeys: [delta.rowKey] },
      () => {
        if (this.refusalSignal.get() !== null) {
          return
        }
        if (delta.kind === 'row_stale') {
          this.applyRowStaleness(delta.rowKey, delta.staleSources)

          return
        }
        if (this.focusKey !== null && delta.rowKey === this.focusKey) {
          // Before the gate, and whatever it decides: the dialog over the row is not the screen the
          // gate holds still. A removal without a body is the server saying the row is gone.
          this.focusBodySignal.set(
            delta.kind === 'row_removed' ? (delta.row ?? null) : delta.row,
          )
        }
        // Only a sorted descriptor emits moves, even when no rank is available.
        if (
          delta.kind === 'row_moved' &&
          (this.deliveredSorted === null ||
            this.deliveredSorted === 'requested') &&
          this.isLiveRow(delta.rowKey)
        ) {
          this.deliveredSorted = true
        }
        if (delta.own === true) {
          this.applyOwnDelta(delta)

          return
        }
        switch (delta.kind) {
          case 'row_updated': {
            const entry = this.liveWindowEntry(delta.rowKey)
            const confirmed =
              entry !== undefined && this.confirmDeliveredPosition(delta.rowKey)
            if (
              entry !== undefined &&
              this.pendingMoves.get(delta.rowKey)?.positioned
            ) {
              this.holdMove(entry, delta.row, true)
              this.publishWindow(
                this.releaseReturnedMoves(
                  this.windowSignal.get(),
                  confirmed ? undefined : delta.rowKey,
                ),
              )
            } else {
              this.applyRowValues(delta.rowKey, delta.row, confirmed)
            }

            return
          }
          case 'row_moved': {
            const entry = this.liveWindowEntry(delta.rowKey)
            if (entry !== undefined) {
              if (delta.position === undefined) {
                this.recordUnpositionedMove(delta.rowKey)
              } else {
                this.recordDeliveredPosition(delta.rowKey, delta.position)
              }
              this.geometryOwner.releaseWork(delta.rowKey)
              this.holdMove(entry, delta.row, delta.position !== undefined)
              this.publishWindow(this.releaseReturnedMoves())
            }

            return
          }
          case 'row_removed': {
            // A deleted row's bar goes at once, whatever the gate decides about the row: the
            // server said the row is no more, so nobody will cover it with a bar again, and the
            // end of its work may never arrive at all. A row that only left the window or the
            // set keeps its bar: its moves and its end still arrive, because the senders send a
            // bar to every tab with the table's window open, not to the rows of that window.
            if (delta.reason === 'deleted') {
              if (this.rowProgressSignal.get().has(delta.rowKey)) {
                this.geometryOwner.reserveWork(delta.rowKey)
              }
              this.dropRowProgress(delta.rowKey)
              this.markPlaceholderDeleted(delta.rowKey)
            }
            // A LIVE row of the window, not any key in it: a row in focus leaves a second time
            // after its placeholder is standing (the server follows it past the window), and a
            // wait on a placeholder is a badge whose Apply changes nothing on the screen.
            const entry = this.liveWindowEntry(delta.rowKey)
            if (entry !== undefined) {
              const projection = this.heldRowProjection(entry)
              this.recordDeliveredPosition(delta.rowKey)
              this.pendingMoves.delete(delta.rowKey)
              this.pendingRemoved.set(delta.rowKey, {
                reason: delta.reason,
                projection,
              })
              this.publishWindow(this.releaseReturnedMoves())
            }
          }
        }
      },
    )
  }

  /** Queue the latest body with the projection still shown in the old slot. */
  private holdMove(
    entry: Extract<WindowEntry, { kind: 'live' }>,
    row: TableRow,
    positioned: boolean,
  ): void {
    const projection = this.heldRowProjection(entry)
    this.pendingRemoved.delete(entry.rowKey)
    this.pendingMoves.set(entry.rowKey, { row, positioned, projection })
  }

  /** Reconcile complete returns against the window about to be published. */
  private releaseReturnedMoves(
    rows = this.windowSignal.get(),
    onlyRowKey?: string,
  ): readonly WindowEntry[] {
    if (this.pendingMoves.size === 0) return rows

    return rows.map((entry) => {
      if (
        entry.kind === 'departed' ||
        (onlyRowKey !== undefined && entry.rowKey !== onlyRowKey)
      ) {
        return entry
      }

      const move = this.pendingMoves.get(entry.rowKey)
      if (
        !move?.positioned ||
        !this.deliveredSlotMatchesDisplay(entry.rowKey, rows) ||
        !sameJsonValue(
          entry.row.staleSources ?? NO_STALE_SOURCES,
          move.row.staleSources ?? NO_STALE_SOURCES,
        ) ||
        !sameJsonValue(
          this.resolveVisibleRow(entry),
          this.options.resolve(move.row),
        )
      ) {
        return entry
      }

      this.pendingMoves.delete(entry.rowKey)
      this.discardedMoves.delete(entry.rowKey)
      this.geometryOwner.releaseWork(entry.rowKey)

      return { ...entry, row: move.row }
    })
  }

  /**
   * Put one shown row's new values in its slot and clear its queued change.
   *
   * @param rowKey The shown row whose values landed.
   * @param row The row as the server rebuilt it.
   * @param confirmed Whether the update established new positional evidence.
   */
  private applyRowValues(
    rowKey: string,
    row: TableRow,
    confirmed: boolean,
  ): void {
    if (!this.isLiveRow(rowKey)) {
      return
    }
    this.pendingMoves.delete(rowKey)
    this.pendingRemoved.delete(rowKey)
    const rows = this.windowSignal
      .get()
      .map((shown) =>
        shown.kind === 'live' && shown.rowKey === rowKey
          ? { ...shown, row }
          : shown,
      )
    this.publishWindow(confirmed ? this.releaseReturnedMoves(rows) : rows)
    this.geometryOwner.releaseWork(rowKey)
    this.highlight(rowKey)
  }

  /**
   * Replace one shown row's list of sources that are no longer being kept up to date.
   *
   * The row's VALUES are left exactly as they are, and nothing queued for the row is
   * resolved or dropped: this says nothing about content, and a reader who has not pressed
   * Apply has not accepted anything by learning that a source went quiet. Holding the mark
   * behind that gate was the alternative, and it is the outcome the ticket exists to
   * prevent — until the press, a frozen number would go on looking fresh.
   *
   * A queued update for the same row is re-stamped with the new list for exactly that
   * reason. The mark belongs to the row and not to one copy of it, and the queued copy was
   * built when the server sent it — pressing Apply would otherwise put a row carrying the
   * freshness of that earlier moment on screen, silently taking the mark off values that
   * are still frozen.
   *
   * A row outside the window is ignored, the way a content delta for one is.
   *
   * @param rowKey The shown row whose freshness moved.
   * @param staleSources The row's slot keys that are no longer current; empty clears the mark.
   */
  private applyRowStaleness(
    rowKey: string,
    staleSources: readonly string[],
  ): void {
    if (!this.isLiveRow(rowKey)) {
      return
    }
    const queued = this.pendingMoves.get(rowKey)
    if (queued) {
      this.pendingMoves.set(rowKey, {
        ...queued,
        row: { ...queued.row, staleSources },
      })
    }
    this.publishWindow(
      this.windowSignal
        .get()
        .map((entry) =>
          entry.kind === 'live' && entry.rowKey === rowKey
            ? { ...entry, row: { ...entry.row, staleSources } }
            : entry,
        ),
    )
  }

  /**
   * Apply a backend-tagged own-change at once, resolving everything accumulated
   * for that row. A plain value takes the destination already delivered for a
   * pending move, if any. A removal replaces the row with a placeholder.
   *
   * The author's own move takes its new slot as it lands when the delivered
   * neighbors locate it. If their order leaves its destination open, the new
   * values can land in the current slot.
   *
   * @param delta The own-change echo (row_updated, row_moved or row_removed).
   */
  private applyOwnDelta(delta: LiveViewportDelta): void {
    if (!this.isLiveRow(delta.rowKey)) {
      // The word that the row is deleted takes its bar down even past its placeholder: an own
      // create or append of the same key would show that bar again otherwise.
      if (delta.kind === 'row_removed' && delta.reason === 'deleted') {
        this.dropRowProgress(delta.rowKey)
        this.markPlaceholderDeleted(delta.rowKey)
      }

      return
    }
    if (delta.kind === 'row_removed') {
      if (this.deliveredOrder === null) {
        this.extractRecordedPosition(delta.rowKey, this.liveRowKeys().length)
      } else {
        this.recordDeliveredPosition(delta.rowKey)
      }
      const rows = this.departRows(
        new Map([[delta.rowKey, { reason: delta.reason }]]),
      )
      this.publishWindow(this.releaseReturnedMoves(rows))
    } else {
      const positioned =
        delta.kind === 'row_moved'
          ? delta.position !== undefined
          : this.pendingMoves.get(delta.rowKey)?.positioned === true
      const confirmed =
        delta.kind === 'row_updated' &&
        this.confirmDeliveredPosition(delta.rowKey)
      if (delta.kind === 'row_moved') {
        if (delta.position === undefined) {
          this.recordUnpositionedMove(delta.rowKey)
        } else {
          this.recordDeliveredPosition(delta.rowKey, delta.position)
        }
      }
      if (positioned) this.discardedMoves.delete(delta.rowKey)
      this.pendingMoves.delete(delta.rowKey)
      this.pendingRemoved.delete(delta.rowKey)
      this.geometryOwner.releaseWork(delta.rowKey)
      const rows = this.placedWindow(delta.rowKey, delta.row, positioned)
      this.publishWindow(
        positioned || confirmed || delta.kind === 'row_moved'
          ? this.releaseReturnedMoves(rows)
          : rows,
      )
      this.highlight(delta.rowKey)
    }
    this.settleEmptyWindow()
  }

  /**
   * Apply accumulated pending changes to the displayed rows in place: updates
   * replace their row and removals become placeholders in their slot (the layout
   * is not collapsed and no row is pulled from another page). The window itself
   * does not move; the count is already live and not part of pending. Departed
   * slots remain even when no live members remain.
   */
  apply(): void {
    this.refuseInsideNotification('apply')
    if (this.pendingCount.get() === 0) {
      return
    }
    this.withPresentationUpdate(
      {
        kind: 'rows',
        rowKeys: [...this.pendingRemoved.keys(), ...this.pendingMoves.keys()],
      },
      () => {
        const rows =
          this.pendingRemoved.size > 0
            ? this.departRows(this.pendingRemoved)
            : this.windowSignal.get()
        const applied = this.appliedWindow(rows)
        const moved = [...this.pendingMoves.keys()]
        this.pendingMoves.clear()
        for (const rowKey of moved) this.discardedMoves.delete(rowKey)
        this.publishWindow(applied)
        for (const rowKey of moved) {
          this.highlight(rowKey)
        }

        this.settleEmptyWindow()
      },
    )
  }

  /**
   * Apply all pending changes, then resolve the row's current view-model — used
   * when opening an edit / delete dialog so it reflects the latest committed
   * state. Returns null when the row is now a placeholder (its removal was
   * applied) or has left the window, so the dialog can decline to open.
   *
   * @param rowKey The row whose fresh view-model the dialog needs.
   */
  applyAndResolve(rowKey: string): R | null {
    this.refuseInsideNotification('applyAndResolve')
    const raw = this.freshRow(rowKey)

    return raw === null ? null : this.options.resolve(raw)
  }

  /**
   * Take a row into focus for a dialog opening over it: apply what waits, resolve the row
   * as {@link applyAndResolve} does, and — when there is a row to open on — hold it as the
   * row in focus and tell the server so. From here the server follows the row for this tab
   * past the window, and {@link focusedRow} carries it as it stands now, whatever the gate
   * holds on the screen. Returns null, holding nothing, when the row is a placeholder or has
   * left the window: the dialog declines to open, exactly as before.
   *
   * One row is in focus per table: a second call replaces the first, as a second dialog
   * replaces the first.
   *
   * Throws on a table that wired no {@link TableViewportControllerOptions.sendFocus}: a
   * dialog over such a table would read a row nobody follows, which is the old silent hole
   * and not a state to fall back into.
   *
   * @param rowKey The row the dialog opens over.
   */
  focusRow(rowKey: string): R | null {
    this.refuseInsideNotification('focusRow')
    if (this.options.sendFocus === undefined) {
      throw new Error(
        `Row ${rowKey} cannot be taken into focus: this table wires no sendFocus`,
      )
    }
    const raw = this.freshRow(rowKey)
    if (raw === null) {
      return null
    }
    this.focusKey = rowKey
    this.focusBodySignal.set(raw)
    this.sendFocus(rowKey)

    return this.options.resolve(raw)
  }

  /**
   * Let the row in focus go — the dialog closed. Tells the server with an empty key, and
   * {@link focusedRow} reads undefined from here. Nothing to do while no row is in focus.
   */
  releaseFocus(): void {
    this.refuseInsideNotification('releaseFocus')
    if (this.focusKey === null) {
      return
    }
    this.focusKey = null
    this.focusBodySignal.set(null)
    this.sendFocus('')
  }

  /**
   * Apply what waits, then the row as the window now holds it — null for a placeholder and
   * for a key the window does not hold.
   *
   * @param rowKey The row a dialog is about to open over.
   */
  private freshRow(rowKey: string): TableRow | null {
    this.apply()
    const entry = this.windowSignal.get().find((row) => row.rowKey === rowKey)

    return entry?.kind === 'live' ? entry.row : null
  }

  /**
   * Take a row that just arrived as the body in focus, when it is the row in focus.
   *
   * @param row The row a frame just delivered.
   */
  private takeFocusBody(row: TableRow): void {
    if (this.focusKey !== null && row.rowKey === this.focusKey) {
      this.focusBodySignal.set(row)
    }
  }

  /**
   * Tell the server which row this tab holds in focus, an empty key for none.
   *
   * The sender is there by the time this runs: {@link focusRow} refuses a table without one
   * before any focus is held, and nothing else here speaks of a focus that was never taken.
   *
   * @param rowKey The row in focus, or '' to let it go.
   */
  private sendFocus(rowKey: string): void {
    this.options.sendFocus?.(rowKey)
  }

  /**
   * Mark one row or take the mark off it — the one input behind a row checkbox,
   * called with the state the box is in rather than with "toggle": the view holds
   * a real checkbox and knows that state, while two inputs would disagree on a
   * click that lands on the row and on the keyboard.
   *
   * A key that is not a LIVE row of the window is refused: a placeholder is the
   * trace of a row that left, and there is nothing in it to mark.
   *
   * Taking a box off while the choice is the CONDITION leaves the condition: what
   * remains is the window named row by row, minus this one. It is not "everything
   * matching the filter except this row", because a condition carries no
   * exceptions and the request has no way to say one; and it is not "clear
   * everything", which would be a dead click after which the reader starts over.
   * The counter says the number of the page at once, so the state itself tells the
   * reader what it has become.
   *
   * Silent on a table that declared no bulk operations, the way {@link setPage}
   * is silent while the total is a ceiling — an input with no meaning does
   * nothing rather than throwing.
   *
   * @param rowKey The row the checkbox belongs to.
   * @param selected The state the checkbox is now in.
   */
  selectRow(rowKey: string, selected: boolean): void {
    this.refuseInsideNotification('selectRow')
    if (!this.selectionState.enabled || !this.isLiveRow(rowKey)) {
      return
    }
    if (this.allByFilterSignal.get()) {
      if (selected) {
        // The row is in the choice already: the condition covers everything.
        return
      }
      this.allByFilterSignal.set(false)
      this.selectedKeysSignal.set(
        new Set(this.liveRowKeys().filter((key) => key !== rowKey)),
      )

      return
    }
    const keys = new Set(this.selectedKeysSignal.get())
    if (selected) {
      keys.add(rowKey)
    } else {
      keys.delete(rowKey)
    }
    this.selectedKeysSignal.set(keys)
  }

  /**
   * Open or close the panel of details under one row — the control at the end of it,
   * one input for both directions.
   *
   * It takes the state the row is going TO rather than toggling: the view already
   * knows the state the row is in, it draws it off `expanded` on that very row, and a
   * toggle here would be a second source for the same truth.
   *
   * A key that is not a LIVE row of the window is refused, the way a mark is: a
   * placeholder is the trace of a row that left, and there are no values under it to
   * unfold. Unlike a mark it is guarded by nothing else: which fields a panel holds
   * follows from the declared columns, which live in the view, and a table that
   * declared none simply never draws a control to press. Opening is refused, too, for
   * a row the table's {@link TableViewportControllerOptions.expandable} says has
   * nothing to open; closing never is.
   *
   * @param rowKey The row the control belongs to.
   * @param expanded Whether the panel is now open.
   */
  expandRow(rowKey: string, expanded: boolean): void {
    this.refuseInsideNotification('expandRow')
    this.withPresentationUpdate({ kind: 'rows', rowKeys: [rowKey] }, () => {
      if (
        !this.isLiveRow(rowKey) ||
        (expanded &&
          !this.rows
            .get()
            .some((view) => view.rowKey === rowKey && view.expandable))
      ) {
        return
      }
      const keys = new Set(this.expandedKeysSignal.get())
      if (expanded) {
        keys.add(rowKey)
      } else {
        keys.delete(rowKey)
      }
      this.expandedKeysSignal.set(keys)
    })
  }

  /** Read the existing text lifetime without issuing a command or a new identity. */
  isTextRecordCurrent(record: TableGeometryRecord): boolean {
    return (
      !this.disposed &&
      this.textWindowActive &&
      this.geometryOwner.record(record.rowKey) === record &&
      this.windowSignal
        .get()
        .some(
          (entry) =>
            entry.kind === 'live' &&
            entry.rowKey === record.rowKey &&
            entry.occurrence === record.occurrence,
        )
    )
  }

  /**
   * Expand/collapse one text value using its captured geometry identity.
   * Stale commands, outgoing windows, and nonparticipating columns are inert.
   * The adapter decides overflow; capture precedes any intent publication.
   *
   * @param record The geometry owner's current record identity, never rebuilt from a key.
   * @param columnKey The participating text/parts column.
   * @param expanded Whether the text should be shown in full.
   */
  expandText(
    record: TableGeometryRecord,
    columnKey: string,
    expanded: boolean,
  ): void {
    this.refuseInsideNotification('expandText')
    const current = (): boolean =>
      this.isTextRecordCurrent(record) &&
      this.frame.columns
        .get()
        .some(
          (column) =>
            column.key === columnKey && column.heightContent !== undefined,
        )
    if (
      !current() ||
      (this.expandedText.get().get(record.occurrence)?.has(columnKey) ??
        false) === expanded
    ) {
      return
    }
    this.withPresentationUpdate(
      { kind: 'rows', rowKeys: [record.rowKey] },
      () => {
        if (current()) {
          this.textExpansionOwner.setExpanded(
            record.occurrence,
            columnKey,
            expanded,
          )
        }
      },
    )
  }

  /**
   * Mark every live row of the window, or take the marks off them — the header
   * checkbox, one input for both directions. It takes the rows of the current
   * window and nothing else: an action over rows that are not on screen is "all
   * matching the filter", and that has a button of its own.
   *
   * Silent on a table that declared no bulk operations.
   *
   * @param selected Whether the window's rows are being marked or unmarked.
   */
  selectWindow(selected: boolean): void {
    this.refuseInsideNotification('selectWindow')
    if (!this.selectionState.enabled) {
      return
    }
    this.allByFilterSignal.set(false)
    this.selectedKeysSignal.set(
      selected ? new Set(this.liveRowKeys()) : new Set(),
    )
  }

  /**
   * Choose everything the filter matches — the second kind of selection, entered
   * by its own button. It is a CONDITION and not a list of keys: over a large set
   * there is no exact row count, so a list would have to promise a number nobody
   * counted, and the request carries one or the other and never both.
   *
   * The keys marked one by one are forgotten as it is entered: the choice is now
   * a different thing, and keeping a list underneath it would be two answers to
   * one question. Every live row of the window shows as marked, because "all"
   * includes the visible ones and three views should not each decide that.
   *
   * Silent on a table that declared no bulk operations.
   */
  selectAllByFilter(): void {
    this.refuseInsideNotification('selectAllByFilter')
    if (!this.selectionState.enabled) {
      return
    }
    this.allByFilterSignal.set(true)
    this.selectedKeysSignal.set(new Set())
  }

  /**
   * Take off every mark, of either kind — the "Clear" button of the selection
   * panel, which is one button on the mockup and answers for both the list of
   * keys and the condition.
   *
   * The one input of the four that does not ask whether the table declared bulk
   * operations: with none there is nothing marked, and clearing it changes nothing.
   */
  clearSelection(): void {
    this.refuseInsideNotification('clearSelection')
    this.dropSelection()
  }

  /**
   * The body of {@link clearSelection}, for {@link changeWindow}: the controller's own
   * subscriber to the declared frame reaches it inside a notification.
   */
  private dropSelection(): void {
    this.allByFilterSignal.set(false)
    this.selectedKeysSignal.set(new Set())
  }

  /**
   * Run a bulk action over the selected rows or matching filter condition.
   *
   * Starts the action and, on acceptance, remembers the started run under its
   * progressKey so the live message can display the declared operation's label.
   * A refusal is caught in its own promise branch and left to the view's tracked
   * action to handle.
   *
   * @param action The declared bulk operation to run.
   * @param target The selected keys or filter condition to pass to it.
   */
  runBulk(
    action: HilosTableBulkAction,
    target: HilosTableSelectionTarget,
  ): ActionHandle<HilosTableBulkAccepted> {
    this.refuseInsideNotification('runBulk')
    const handle = action.run(target)
    handle.done.then(
      (result) => {
        if (result?.reply !== undefined) {
          this.bulkStartedSignal.set({
            progressKey: result.reply.progressKey,
            label: action.label,
          })
        }
      },
      () => undefined,
    )

    return handle
  }

  /**
   * Dismiss the report of a finished bulk run.
   *
   * Clears the standing report if its progressKey matches, leaving a fresher
   * report untouched if another run finished in the meantime.
   *
   * @param progressKey The key of the run whose report is being dismissed.
   */
  dismissBulkReport(progressKey: string): void {
    this.refuseInsideNotification('dismissBulkReport')
    if (this.bulkReportSignal.get()?.progressKey === progressKey) {
      this.bulkReportSignal.set(null)
    }
  }

  /**
   * Close every open panel — one line of {@link changeWindow} and called from
   * nowhere else. The reader opened those panels over the rows that were on the
   * screen; a search, a filter, an order or a page turn puts other rows there, and
   * an expansion that outlived its window would be an opinion about records the
   * reader never opened.
   */
  private clearExpanded(): void {
    this.expandedKeysSignal.set(new Set())
  }

  /** Whether the key is a member of the live set, rather than a retained slot. */
  private isLiveRow(rowKey: string): boolean {
    return this.liveWindowEntry(rowKey) !== undefined
  }

  private liveWindowEntry(
    rowKey: string,
  ): Extract<WindowEntry, { kind: 'live' }> | undefined {
    return this.windowSignal
      .get()
      .find(
        (entry): entry is Extract<WindowEntry, { kind: 'live' }> =>
          entry.kind === 'live' && entry.rowKey === rowKey,
      )
  }

  /** Keep a captured projection with the displayed occurrence until the change applies. */
  private heldRowProjection(
    entry: Extract<WindowEntry, { kind: 'live' }>,
  ): HeldRowProjection<R> | undefined {
    const pending = this.presentationSignal
      .get()
      .pending.get(entry.rowKey)?.projection
    if (pending?.occurrence === entry.occurrence) return pending

    const prepared = this.preparedProjectionSignal.get()

    return prepared?.entry === entry ? prepared.projection : undefined
  }

  private resolveVisibleRow(entry: Extract<WindowEntry, { kind: 'live' }>): R {
    const projection = this.heldRowProjection(entry)

    return projection !== undefined
      ? projection.value
      : this.options.resolve(entry.row)
  }

  /** The keys of the window's live rows, in window order. */
  private liveRowKeys(rows = this.windowSignal.get()): readonly string[] {
    return rows
      .filter((entry) => entry.kind === 'live')
      .map((entry) => entry.rowKey)
  }

  /** Build a live entry using the geometry owner's already issued identity. */
  private liveEntry(row: TableRow): WindowEntry {
    const identity = this.geometryOwner.record(row.rowKey)
    if (identity === null) {
      throw new Error(`Missing table occurrence: ${row.rowKey}`)
    }

    return {
      kind: 'live',
      rowKey: row.rowKey,
      occurrence: identity.occurrence,
      row,
    }
  }

  /** Retire all values after the surrounding presentation boundary captured them. */
  private departRows(
    removals: ReadonlyMap<string, { readonly reason: TableRemovalReason }>,
  ): readonly WindowEntry[] {
    const departed: Array<{ rowKey: string; reason: TableRemovalReason }> = []
    const rows = this.windowSignal.get().map((entry): WindowEntry => {
      const reason = removals.get(entry.rowKey)?.reason
      if (entry.kind === 'departed' || reason === undefined) {
        return entry
      }
      this.geometryOwner.depart(entry.rowKey, reason)
      departed.push({ rowKey: entry.rowKey, reason })

      return {
        kind: 'departed',
        rowKey: entry.rowKey,
        occurrence: entry.occurrence,
        reason,
        deleted: reason === 'deleted',
      }
    })
    for (const { rowKey, reason } of departed) {
      this.forgetRowState(rowKey)
      if (reason === 'deleted') {
        this.dropRowProgress(rowKey)
      }
    }

    return rows
  }

  /**
   * Mark the placeholder of a row the server has now deleted, so no bar frame for it is taken
   * in again; the reason it shows stays the one it left with.
   *
   * @param rowKey Key of the deleted row.
   */
  private markPlaceholderDeleted(rowKey: string): void {
    const window = this.windowSignal.get()
    if (
      !window.some(
        (entry) =>
          entry.rowKey === rowKey &&
          entry.kind === 'departed' &&
          !entry.deleted,
      )
    ) {
      return
    }
    this.publishWindow(
      window.map((entry) =>
        entry.rowKey === rowKey && entry.kind === 'departed'
          ? { ...entry, deleted: true }
          : entry,
      ),
    )
  }

  /**
   * Drop row-bound state when an occurrence leaves or a key is reused — all of it except its
   * bar: the bar belongs to the key until the server ends it or says the row is deleted.
   *
   * @param rowKey Key of the row whose state goes.
   * @param occurrence Identity of its slot, including one already removed from the window.
   */
  private forgetRowState(
    rowKey: string,
    occurrence = this.windowSignal.get().find((row) => row.rowKey === rowKey)
      ?.occurrence,
  ): void {
    if (occurrence !== undefined) {
      this.textExpansionOwner.forgetOccurrence(occurrence)
    }
    this.pendingMoves.delete(rowKey)
    this.pendingRemoved.delete(rowKey)
    this.unpositionedRows.delete(rowKey)
    this.forgetDeliveredSides(rowKey)
    this.deliveredRanks.delete(rowKey)
    this.discardedMoves.delete(rowKey)
    const selected = new Set(this.selectedKeysSignal.get())
    const expanded = new Set(this.expandedKeysSignal.get())
    const highlighted = new Set(this.highlightedKeysSignal.get())
    selected.delete(rowKey)
    expanded.delete(rowKey)
    highlighted.delete(rowKey)
    this.selectedKeysSignal.set(selected)
    this.expandedKeysSignal.set(expanded)
    this.highlightedKeysSignal.set(highlighted)
    const timer = this.highlightTimers.get(rowKey)
    if (timer !== undefined) {
      clearTimeout(timer)
      this.highlightTimers.delete(rowKey)
    }
  }

  /** Apply the server's index edit and refine the working placement evidence. */
  private recordDeliveredPosition(rowKey: string, position?: number): void {
    const previous = this.deliveredOrder ?? this.liveRowKeys()
    const wasMember = previous.includes(rowKey)
    if (wasMember) this.extractRecordedPosition(rowKey, previous.length)

    let index: number | undefined
    if (position !== undefined) {
      const size = previous.length - (wasMember ? 1 : 0)
      index = Number.isNaN(position)
        ? size
        : Math.min(size, Math.max(0, Math.trunc(position)))
      if (position !== index) {
        this.recordedPositions.clear()
        this.recordedMembershipKnown = false
      } else {
        this.insertRecordedPosition(rowKey, index)
      }
    }
    this.recordRankPosition(previous, rowKey, index)
  }

  /** Shift known indexes past the insertion and record the incoming occurrence. */
  private insertRecordedPosition(rowKey: string, index: number): void {
    for (const [key, old] of this.recordedPositions) {
      if (old >= index) this.recordedPositions.set(key, old + 1)
    }
    this.recordedPositions.set(rowKey, index)
  }

  /**
   * Shift known indexes past an extraction. An unknown key could occupy any
   * unclaimed index, so an index between those extremes loses its proof.
   *
   * @param rowKey Key extracted from the recorded window.
   * @param size Number of live members before extraction.
   */
  private extractRecordedPosition(rowKey: string, size: number): void {
    if (this.recordedPositions.size === 0) return

    const { first, last } = this.recordedPositionBounds(rowKey, size)
    this.recordedPositions.delete(rowKey)
    for (const [key, index] of this.recordedPositions) {
      if (index > last) this.recordedPositions.set(key, index - 1)
      else if (index > first) this.recordedPositions.delete(key)
    }
  }

  /** Find the extremes of the recorded slots still possible for a member. */
  private recordedPositionBounds(
    rowKey: string,
    size: number,
  ): { first: number; last: number } {
    const position = this.recordedPositions.get(rowKey)
    if (position !== undefined) return { first: position, last: position }

    const occupied = new Set(this.recordedPositions.values())
    let first = 0
    let last = size - 1
    while (occupied.has(first)) first++
    while (occupied.has(last)) last--

    return { first, last }
  }

  /**
   * Refine the working sequence and computed ranks. A confirmation uses this
   * alone because the server keeps its recorded indexes on a value update.
   *
   * @param previous Working sequence before the delivery.
   * @param rowKey Key whose computed position is refined.
   * @param position New index in the working sequence, absent for a departure.
   */
  private recordRankPosition(
    previous: readonly string[],
    rowKey: string,
    position?: number,
  ): void {
    const order = previous.filter((key) => key !== rowKey)
    const ranks =
      this.deliveredRanks.size > 0
        ? this.deliveredRanksWithout(previous, rowKey)
        : null
    this.unpositionedRows.delete(rowKey)
    this.forgetDeliveredSides(rowKey)
    this.deliveredOrder = order
    if (ranks !== null) this.deliveredRanks = ranks
    if (position === undefined) return

    order.splice(position, 0, rowKey)
    if (ranks !== null) this.recordUncertainOrder(order, rowKey, position)
  }

  /** An unpositioned move loses the key's sides, but preserves the order of its peers. */
  private recordUnpositionedMove(rowKey: string): void {
    const order = this.deliveredOrder ?? this.liveRowKeys()
    if (!order.includes(rowKey)) return

    const ranks = this.deliveredRanksWithout(order, rowKey)
    this.forgetDeliveredSides(rowKey)
    this.unpositionedRows.add(rowKey)
    this.deliveredOrder = order
    this.deliveredRanks = ranks
    for (const [key, { first, last }] of ranks) {
      ranks.set(key, { first, last: last + 1 })
    }
    ranks.set(rowKey, { first: 0, last: order.length - 1 })
  }

  /**
   * In a sorted window the server emits a value update only when its computed
   * rank equals its recorded index. The client can confirm that rank while
   * its own recorded index still matches the server's.
   */
  private confirmDeliveredPosition(rowKey: string): boolean {
    const order = this.deliveredOrder
    if (this.deliveredSorted !== true || order === null) return false

    let position = this.recordedPositions.get(rowKey)
    if (
      position === undefined &&
      this.recordedMembershipKnown &&
      this.recordedPositions.size === order.length - 1 &&
      order.includes(rowKey)
    ) {
      position = this.recordedPositionBounds(rowKey, order.length).first
    }
    if (position === undefined) return false

    const rank = this.deliveredRanks.get(rowKey)
    if (
      this.unpositionedRows.has(rowKey) ||
      (rank !== undefined &&
        (rank.first !== position || rank.last !== position))
    ) {
      this.recordRankPosition(order, rowKey, position)
      return true
    }

    return false
  }

  /** Bound each remaining rank by its proven sides and the earlier delivered ranks. */
  private deliveredRanksWithout(
    order: readonly string[],
    rowKey: string,
  ): Map<string, DeliveredRank> {
    const removed = order.indexOf(rowKey)
    const size = order.length - (removed >= 0 ? 1 : 0)
    const ranks = new Map<string, DeliveredRank>()
    const indexes = new Map(order.map((key, index) => [key, index]))
    const positioned =
      size -
      this.unpositionedRows.size +
      (this.unpositionedRows.has(rowKey) ? 1 : 0)
    let positionedBefore = 0

    for (const [index, key] of order.entries()) {
      if (key === rowKey) continue
      const old = this.deliveredRanks.get(key) ?? { first: index, last: index }
      const side =
        removed >= 0 ? this.deliveredSide(rowKey, removed, key, index) : 'after'
      const isPositioned = !this.unpositionedRows.has(key)
      let preceding = isPositioned ? positionedBefore : 0
      if (isPositioned) positionedBefore++
      let following = isPositioned ? positioned - positionedBefore : 0
      // Index order accounts for the ordinary pairs. Adjust those counts only
      // where a delivered relation supplies different evidence.
      for (const [peer, peerSide] of this.deliveredSides.get(key) ?? []) {
        if (peer === rowKey) continue
        const peerIndex = indexes.get(peer)
        if (peerIndex === undefined) continue
        if (isPositioned && !this.unpositionedRows.has(peer)) {
          if (peerIndex < index) preceding--
          else following--
        }
        if (peerSide === 'after') preceding++
        if (peerSide === 'before') following++
      }
      ranks.set(key, {
        first: Math.max(preceding, old.first - (side !== 'after' ? 1 : 0)),
        last: Math.min(
          size - 1 - following,
          old.last - (side === 'before' ? 1 : 0),
        ),
      })
    }

    return ranks
  }

  /** A named index constrains the next splice even when some pairs remain unresolved. */
  private recordUncertainOrder(
    order: readonly string[],
    rowKey: string,
    position: number,
  ): void {
    for (const [index, key] of order.entries()) {
      const rank = this.deliveredRanks.get(key)
      if (rank === undefined) continue
      const side: DeliveredSide =
        rank.last < position
          ? 'before'
          : rank.first >= position
            ? 'after'
            : 'unknown'
      if (side !== this.deliveredSide(key, index, rowKey, position)) {
        const peers =
          this.deliveredSides.get(key) ?? new Map<string, DeliveredSide>()
        peers.set(rowKey, side)
        this.deliveredSides.set(key, peers)
        const others =
          this.deliveredSides.get(rowKey) ?? new Map<string, DeliveredSide>()
        others.set(
          key,
          side === 'before' ? 'after' : side === 'after' ? 'before' : 'unknown',
        )
        this.deliveredSides.set(rowKey, others)
      }
      this.deliveredRanks.set(key, {
        first: rank.first + (rank.first >= position ? 1 : 0),
        last: rank.last + (rank.last >= position ? 1 : 0),
      })
    }
    this.deliveredRanks.set(rowKey, { first: position, last: position })
  }

  /** Return the proven side of a row relative to a peer in the wire sequence. */
  private deliveredSide(
    rowKey: string,
    index: number,
    peer: string,
    peerIndex: number,
  ): DeliveredSide {
    const side = this.deliveredSides.get(rowKey)?.get(peer)
    if (side !== undefined) return side
    if (this.unpositionedRows.has(rowKey) || this.unpositionedRows.has(peer)) {
      return 'unknown'
    }

    return index < peerIndex ? 'before' : 'after'
  }

  /** A delivery for the same key recomputes only its relations with surviving rows. */
  private forgetDeliveredSides(rowKey: string): void {
    const peers = this.deliveredSides.get(rowKey)
    if (peers === undefined) return

    for (const key of peers.keys()) {
      const relations = this.deliveredSides.get(key)
      relations?.delete(rowKey)
      if (relations?.size === 0) this.deliveredSides.delete(key)
    }
    this.deliveredSides.delete(rowKey)
  }

  /** Whether the delivered move proves the same sides of this row as its displayed slot. */
  private deliveredSlotMatchesDisplay(
    rowKey: string,
    rows: readonly WindowEntry[],
  ): boolean {
    const order = this.deliveredOrder
    if (order === null) return false
    const rank = order.indexOf(rowKey)
    if (rank < 0) return false
    const shown = this.liveRowKeys(rows)
    const index = shown.indexOf(rowKey)
    const ranks = new Map(order.map((key, position) => [key, position]))

    return shown.every((key, slot) => {
      const peerRank = ranks.get(key)
      return (
        peerRank === undefined ||
        key === rowKey ||
        this.deliveredSide(key, peerRank, rowKey, rank) ===
          (slot < index ? 'before' : 'after')
      )
    })
  }

  /** Install queued bodies and fit positioned moves around the retained slots. */
  private appliedWindow(
    window: readonly WindowEntry[],
  ): readonly WindowEntry[] {
    if (this.pendingMoves.size === 0) return window

    const rows = window.map((entry) => {
      const move = this.pendingMoves.get(entry.rowKey)

      return entry.kind === 'live' && move !== undefined
        ? { ...entry, row: move.row }
        : entry
    })
    if (
      this.deliveredOrder === null ||
      ![...this.pendingMoves.values()].some((move) => move.positioned)
    ) {
      return rows
    }

    const shown = new Map(
      rows.flatMap((entry, index) =>
        entry.kind === 'live' ? [[entry.rowKey, index]] : [],
      ),
    )
    const live = new Map(
      rows.flatMap((entry, index) =>
        entry.kind === 'live' &&
        (!this.unpositionedRows.has(entry.rowKey) ||
          this.hasProvenApplyPosition(entry.rowKey, index, shown))
          ? [[entry.rowKey, entry]]
          : [],
      ),
    )
    const ordered =
      this.deliveredSides.size === 0
        ? this.deliveredOrder.flatMap((key) => {
            const entry = live.get(key)
            return entry === undefined ? [] : [entry]
          })
        : this.orderProvenRows(live, this.deliveredOrder)
    const orderedKeys = new Set(ordered.map((entry) => entry.rowKey))
    let next = 0
    if (ordered.some((entry) => this.unpositionedRows.has(entry.rowKey))) {
      // A recovered position orders the participating rows in their live slots.
      // A departed or still unresolved slot stays where it was.
      return rows.map((entry) =>
        orderedKeys.has(entry.rowKey) ? ordered[next++] : entry,
      )
    }
    const placed: WindowEntry[] = []
    // Retained slots consume no place in the ordered sequence. Only an aligned live
    // slot can draw a settled neighbor, with its preceding positioned moves.
    for (const entry of rows) {
      if (!orderedKeys.has(entry.rowKey)) {
        placed.push(entry)
      } else if (this.pendingMoves.get(entry.rowKey)?.positioned !== true) {
        while (next < ordered.length) {
          const row = ordered[next++]
          placed.push(row)
          if (this.pendingMoves.get(row.rowKey)?.positioned !== true) break
        }
      }
    }

    return placed.concat(ordered.slice(next))
  }

  /** An exact rank or a proven crossing can bring a retained row into Apply. */
  private hasProvenApplyPosition(
    rowKey: string,
    index: number,
    shown: ReadonlyMap<string, number>,
  ): boolean {
    const rank = this.deliveredRanks.get(rowKey)
    if (rank !== undefined && rank.first === rank.last) return true

    for (const [peer, side] of this.deliveredSides.get(rowKey) ?? []) {
      const peerIndex = shown.get(peer)
      if (peerIndex === undefined || !this.pendingMoves.get(peer)?.positioned) {
        continue
      }
      if (
        (side === 'before' && index > peerIndex) ||
        (side === 'after' && index < peerIndex)
      ) {
        return true
      }
    }

    return false
  }

  /**
   * Fit the positioned rows to their proven sides, preferring displayed order
   * when more than one row can occupy the next slot.
   */
  private orderProvenRows(
    live: ReadonlyMap<string, WindowEntry>,
    order: readonly string[],
  ): WindowEntry[] {
    const ranks = new Map(order.map((key, rank) => [key, rank]))
    const remaining = [...live.values()].flatMap((entry) => {
      const rank = ranks.get(entry.rowKey)
      return rank === undefined ? [] : [{ entry, rank, preceding: 0 }]
    })
    for (const row of remaining) {
      for (const other of remaining) {
        if (
          row !== other &&
          this.deliveredSide(
            other.entry.rowKey,
            other.rank,
            row.entry.rowKey,
            row.rank,
          ) === 'before'
        )
          row.preceding++
      }
    }

    const placed: WindowEntry[] = []
    while (remaining.length > 0) {
      const next = remaining.findIndex((row) => row.preceding === 0)
      if (next < 0) return placed.concat(remaining.map(({ entry }) => entry))
      const [row] = remaining.splice(next, 1)
      placed.push(row.entry)
      for (const other of remaining) {
        if (
          this.deliveredSide(
            row.entry.rowKey,
            row.rank,
            other.entry.rowKey,
            other.rank,
          ) === 'before'
        )
          other.preceding--
      }
    }

    return placed
  }

  /**
   * Find the visible slot for a delivered key among accepted neighbors.
   *
   * A pending body can still anchor the change if its position agrees with
   * the other neighbors. Keep the author's slot when it fits between anchors.
   *
   * @param rows Displayed rows without the arriving or moving row.
   * @param rowKey Key whose delivered neighbors locate it.
   * @param current Insertion index that would keep an existing row in its slot.
   */
  private deliveredPositionIndex(
    rows: readonly WindowEntry[],
    rowKey: string,
    current?: number,
  ): number {
    const order = this.deliveredOrder ?? []
    const rank = order.indexOf(rowKey)
    if (rank < 0) return current ?? rows.length

    const ranks = new Map(order.map((key, index) => [key, index]))
    const neighbors = rows.flatMap((entry, index) => {
      const peerRank = ranks.get(entry.rowKey)
      if (
        entry.kind === 'departed' ||
        peerRank === undefined ||
        this.unpositionedRows.has(entry.rowKey) ||
        this.pendingRemoved.has(entry.rowKey)
      ) {
        return []
      }

      return [
        {
          rowKey: entry.rowKey,
          index,
          rank: peerRank,
          side: this.deliveredSide(entry.rowKey, peerRank, rowKey, rank),
        },
      ]
    })
    const agreesWith = (
      neighbor: (typeof neighbors)[number],
      others: typeof neighbors,
    ) =>
      others.every((other) => {
        if (other === neighbor) return true
        const side = this.deliveredSide(
          other.rowKey,
          other.rank,
          neighbor.rowKey,
          neighbor.rank,
        )
        return (
          side === 'unknown' ||
          (side === 'before') === other.index < neighbor.index
        )
      })
    const waiting = (key: string) =>
      this.pendingMoves.has(key) ||
      (this.deliveredRanks.size > 0 && this.discardedMoves.has(key))

    // With partial order, a discarded move must not disqualify an independent
    // anchor. With complete order the existing crossed blocks supply the bounds.
    const settled = neighbors.filter(({ rowKey }) => !waiting(rowKey))
    const accepted = settled.filter((neighbor) => agreesWith(neighbor, settled))
    const positioned = neighbors.filter(
      (neighbor) =>
        !this.pendingMoves.has(neighbor.rowKey) ||
        agreesWith(neighbor, accepted),
    )
    const candidates = positioned.filter(
      (neighbor) => waiting(neighbor.rowKey) && agreesWith(neighbor, accepted),
    )
    const anchors = accepted.concat(
      candidates.filter((neighbor) => agreesWith(neighbor, candidates)),
    )
    let after = 0
    let before = rows.length
    for (const neighbor of anchors) {
      if (neighbor.side === 'before')
        after = Math.max(after, neighbor.index + 1)
      if (neighbor.side === 'after') before = Math.min(before, neighbor.index)
    }

    const hasOpenEdge = after === 0 || before === rows.length
    // Merge adjacent blocks whose delivered ranks cross in display order.
    const blocks: Array<{
      firstIndex: number
      lastIndex: number
      lowestRank: number
      highestRank: number
      hasAlignedPair: boolean
      side: DeliveredSide
    }> = []
    for (const neighbor of positioned) {
      const block = {
        firstIndex: neighbor.index,
        lastIndex: neighbor.index,
        lowestRank: neighbor.rank,
        highestRank: neighbor.rank,
        hasAlignedPair: false,
        side: neighbor.side,
      }
      while (blocks.length > 0) {
        const previous = blocks[blocks.length - 1]
        if (previous.highestRank < block.lowestRank) break
        blocks.pop()
        block.firstIndex = previous.firstIndex
        if (block.side !== previous.side) block.side = 'unknown'
        block.hasAlignedPair =
          block.hasAlignedPair ||
          previous.hasAlignedPair ||
          previous.lowestRank < block.highestRank
        block.lowestRank = Math.min(block.lowestRank, previous.lowestRank)
        block.highestRank = Math.max(block.highestRank, previous.highestRank)
      }
      blocks.push(block)
    }
    // Bound a crossed block only when its entire proven order is on one side.
    for (const block of blocks) {
      if (!hasOpenEdge && !block.hasAlignedPair) continue
      if (block.side === 'before') after = Math.max(after, block.lastIndex + 1)
      if (block.side === 'after') before = Math.min(before, block.firstIndex)
    }

    const hasUncertainSide = neighbors.some(
      (neighbor) => neighbor.side === 'unknown',
    )
    if (
      current !== undefined &&
      (this.pendingMoves.size + this.pendingRemoved.size > 0 ||
        this.unpositionedRows.size > 0 ||
        hasUncertainSide) &&
      after <= before
    ) {
      if (current >= after && current <= before) return current
      if (hasUncertainSide && current < after) return after
    }

    return before
  }

  /** Rewrite an own row, moving it only when it has a delivered destination. */
  private placedWindow(
    rowKey: string,
    row: TableRow,
    positioned: boolean,
  ): readonly WindowEntry[] {
    const rows = this.windowSignal.get().slice()
    const index = rows.findIndex(
      (entry) => entry.kind === 'live' && entry.rowKey === rowKey,
    )
    const entry = rows[index]
    if (entry?.kind !== 'live') return rows

    rows.splice(index, 1)
    const destination = positioned
      ? this.deliveredPositionIndex(rows, rowKey, index)
      : index
    rows.splice(destination, 0, { ...entry, row })

    return rows
  }

  /**
   * Mark one row as just changed, and start the countdown that unmarks it.
   *
   * A row marked again restarts its own countdown instead of collecting a second one:
   * two timers on one row would take the mark off while the newer change is still fresh.
   *
   * @param rowKey The row that just took a value or a slot.
   */
  private highlight(rowKey: string): void {
    const running = this.highlightTimers.get(rowKey)
    if (running !== undefined) {
      clearTimeout(running)
    }
    const highlighted = new Set(this.highlightedKeysSignal.get())
    highlighted.add(rowKey)
    this.highlightedKeysSignal.set(highlighted)
    this.highlightTimers.set(
      rowKey,
      setTimeout(() => {
        this.highlightTimers.delete(rowKey)
        const left = new Set(this.highlightedKeysSignal.get())
        if (left.delete(rowKey)) {
          this.highlightedKeysSignal.set(left)
        }
      }, HIGHLIGHT_MS),
    )
  }

  /** Take every mark off and stop its countdown — what a new window makes meaningless. */
  private clearHighlights(): void {
    for (const timer of this.highlightTimers.values()) {
      clearTimeout(timer)
    }
    this.highlightTimers.clear()
    if (this.highlightedKeysSignal.get().size > 0) {
      this.highlightedKeysSignal.set(new Set())
    }
  }

  /** Stop waiting for a window: stop the countdown to the skeleton and take the skeleton down. */
  private clearWindowPending(): void {
    if (this.windowSkeletonTimer !== null) {
      clearTimeout(this.windowSkeletonTimer)
      this.windowSkeletonTimer = null
    }
    this.windowPendingSignal.set(false)
  }

  /**
   * Discard pending, marks, selection and open panels, then request a new window.
   * Outgoing departed slots keep only their numbers until the answer replaces them.
   *
   * The one place a selection or an expansion is cleared, and every input that
   * changes a window goes through here — search, filters, their reset, sort, a
   * declared order, its reset, a page jump and the two neighbours — so the rule
   * cannot be forgotten by whoever adds the next one.
   *
   * The bars of running work are deliberately NOT in that list, and their absence is a
   * decision rather than an oversight: work goes on whichever page is being looked at, so
   * turning a page is no reason to stop showing it. A row bar off the new window is not
   * drawn and comes back with its row.
   */
  private changeWindow(): void {
    if (!this.windowControlsAvailable.get()) return
    this.withPresentationUpdate({ kind: 'reset' }, () => {
      this.geometryOwner.invalidateWindow()
      this.textWindowActive = false
      this.textExpansionOwner.clear()
      this.clearHighlights()
      this.clearPending(true)
      this.publishWindow()
      this.clearAnnounced()
      this.dropSelection()
      this.clearExpanded()
      this.send()
    })
  }

  /**
   * Forget everything announced: a window has arrived, and it holds the truth.
   *
   * Called from both places a window comes from, because the two are not the same event.
   * A window CHANGE is a press, and the announcements go with the press; a window that
   * simply ARRIVES — a refresh the page asked for, a re-subscribe after a broken socket —
   * was announced to nobody, and leaving its counts standing would leave a strip on the
   * screen naming rows the reader is already looking at.
   */
  private clearAnnounced(): void {
    this.announcedAbove.clear()
    this.announcedInside.clear()
    this.refreshAnnouncedSignal()
  }

  /**
   * Put up exactly the bars a subscription answer named, and take down every other.
   *
   * @param frames The work the server says is running on this table, in full.
   */
  private replaceProgress(frames: readonly HilosTableProgressFrame[]): void {
    const rows = new Map<string, HilosTableProgress>()
    let table: HilosTableProgress | null = null
    let bulk: HilosTableProgress | null = null
    for (const frame of frames) {
      if (frame.scope === 'row') {
        if (frame.rowKey !== undefined) {
          rows.set(frame.rowKey, toTableProgress(frame))
        }
        continue
      }
      if (frame.scope === 'table') {
        table = toTableProgress(frame)
        continue
      }
      bulk = toTableProgress(frame)
    }
    this.rowProgressSignal.set(rows)
    this.tableProgressSignal.set(table)
    this.bulkProgressSignal.set(bulk)
  }

  /**
   * Take down the bar of one row, if it had one.
   *
   * @param rowKey Key of the row whose bar goes.
   */
  private dropRowProgress(rowKey: string): void {
    if (!this.rowProgressSignal.get().has(rowKey)) {
      return
    }
    const rows = new Map(this.rowProgressSignal.get())
    rows.delete(rowKey)
    this.rowProgressSignal.set(rows)
  }

  private refreshAnnouncedSignal(): void {
    this.announcedSignal.set({
      above: this.announcedAbove.size,
      inside: this.announcedInside.size,
      total: this.announcedAbove.size + this.announcedInside.size,
    })
  }

  /** A request discards the queue, while deltas can still address the outgoing window. */
  private clearPending(keepDeliveredOrder = false): void {
    if (keepDeliveredOrder) {
      for (const [key, move] of this.pendingMoves) {
        if (move.positioned) this.discardedMoves.add(key)
      }
    } else {
      this.deliveredOrder = null
      this.recordedPositions.clear()
      this.recordedMembershipKnown = false
      this.unpositionedRows.clear()
      this.deliveredSides.clear()
      this.deliveredRanks.clear()
      this.discardedMoves.clear()
    }
    this.pendingMoves.clear()
    this.pendingRemoved.clear()
  }

  /**
   * Retire obsolete live metadata at zero without deleting display history.
   * The requested address/filter/order and set work/report keep their lifetimes.
   */
  private settleEmptyWindow(): void {
    if (
      this.windowSignal.get().length === 0 ||
      this.liveRowKeys().length > 0 ||
      this.totalCountSignal.get() > 0
    ) {
      return
    }

    this.firstAnchorSignal.set(null)
    this.lastAnchorSignal.set(null)
    if (this.rowsBeforeSignal.get() !== null) {
      this.rowsBeforeSignal.set(0)
    }
    this.hasRowsBeforeSignal.set(false)
    this.hasRowsAfterSignal.set(false)
    this.clearHighlights()
    this.clearPending()
    this.clearAnnounced()
    this.selectedKeysSignal.set(new Set())
    this.clearExpanded()
  }

  private publishWindow(rows = this.windowSignal.get()): void {
    const pending = new Map<string, WindowPending<R>>()
    for (const entry of rows) {
      if (entry.kind === 'departed') continue

      const removal = this.pendingRemoved.get(entry.rowKey)
      const move = this.pendingMoves.get(entry.rowKey)
      if (removal !== undefined) {
        pending.set(entry.rowKey, { kind: 'remove', ...removal })
      } else if (move !== undefined) {
        pending.set(entry.rowKey, { kind: 'move', projection: move.projection })
      }
    }

    const delivered = this.deliveredOrder
    if (
      pending.size === 0 &&
      delivered !== null &&
      this.deliveredRanks.size === 0
    ) {
      // An unpositioned move can leave the two orders apart after Apply.
      const shown = this.liveRowKeys(rows)
      if (
        shown.length === delivered.length &&
        shown.every((key, index) => key === delivered[index])
      ) {
        this.deliveredOrder = null
      }
    }
    this.presentationSignal.set({ rows, pending })
  }

  /**
   * Known window controls, or null while size or order is still unknown.
   *
   * Asked when a page subscribes: a tab coming back after a broken socket is the only side
   * that still remembers what was on the screen, so it reports its windows in that frame and
   * the backend serves them back. The first successful subscription window teaches size and
   * order even when its rows belong to a mismatched filter. Controls can then be reported
   * while the correct rows are still awaited. Before that knowledge, the cold entry uses
   * the table's own declaration.
   *
   * A table that declares its options for counting reports them with the window, so the
   * counts come back with it; the window frames it sends while mounted carry none.
   *
   * A table reports its opening preset for a new mount: that controller has no
   * memory of this one's search or address. The server must discard a report outside the new route scope.
   *
   * @param opening Whether the subscription will mount a new controller.
   * @return The requested subscription descriptor, or null while its size or order is unknown.
   */
  descriptor(opening = false): TableViewportDescriptor | null {
    // Refusals and standalone snapshots do not teach an unknown order; a mismatched
    // subscription window does, without making its rows acceptable or loaded.
    if (!this.openingOrderKnown.get()) {
      return null
    }
    if (opening) {
      return {
        filter: { ...this.openingFilter },
        sort: this.openingOrder ?? null,
        limit: this.pageSizeSignal.get(),
        anchor: null,
        anchorDirection: 'after',
        pageIndex: null,
        rendered: this.renderedKeys.get(),
      }
    }
    const facets = this.facetOptions.get()

    return this.options.sendFacets !== undefined &&
      Object.keys(facets).length > 0
      ? { ...this.currentDescriptor(), facets }
      : this.currentDescriptor()
  }

  /** Carry known controls, without row data, across an access wait. */
  retainWindow(): TableWindowContinuation | null {
    const current = this.descriptor()
    const opening = this.descriptor(true)
    return current && opening ? { current, opening } : null
  }

  /** Restore controls for the same route before consuming its retained window. */
  restoreWindow({ current, opening }: TableWindowContinuation): void {
    this.refuseInsideNotification('restoreWindow')
    if (this.disposed || !sameJsonValue(opening.filter, this.openingFilter))
      return
    this.filterSignal.set({ ...current.filter })
    this.openingOrder = opening.sort ?? undefined
    this.orderSignal.set(current.sort ?? undefined)
    this.pageSizeSignal.set(current.limit)
    this.addressSignal.set({
      anchor: current.anchor,
      anchorDirection: current.anchorDirection,
      pageIndex: current.pageIndex,
    })
    this.pageSignal.set(current.pageIndex ?? 0)
    this.openingOrderKnown.set(true)
  }

  /** The viewport descriptor for the current filter, order, size and address. */
  private currentDescriptor(): TableViewportDescriptor {
    const order = this.orderSignal.get()

    return {
      filter: { ...this.filterSignal.get() },
      sort:
        order === undefined
          ? null
          : order.map((component) => ({
              field: component.field,
              direction: component.direction,
            })),
      limit: this.pageSizeSignal.get(),
      ...this.addressSignal.get(),
      rendered: this.renderedKeys.get(),
    }
  }

  /**
   * Send the window back to the start of the set, which is what a new filter or sort asks
   * for: the anchors in hand belong to an ordering that no longer exists.
   */
  private resetAddress(): void {
    this.addressSignal.set(SET_START)
    this.pageSignal.set(0)
    // The place goes with the address, not with the rows: what was asked for is the start of
    // the set, and the footer says so at once rather than naming the place of a window that
    // belongs to a set nobody is looking at any more. The answer replaces it a moment later.
    // The words on the edges go the same way: they were said of that other set, so until
    // the answer names its own the table has no side to go to.
    this.rowsBeforeSignal.set(0)
    this.hasRowsBeforeSignal.set(false)
    this.hasRowsAfterSignal.set(false)
  }

  private send(): void {
    if (this.disposed || !this.windowControlsAvailable.get()) {
      return
    }
    const requestId = `${this.windowRequestMount}:${this.windowRequestEpoch}:${++this.windowRequestSequence}`
    const descriptor = this.currentDescriptor()
    const catchUpSorted =
      this.catchUpSorted === undefined
        ? this.deliveredSorted
        : this.catchUpSorted
    if (
      this.windowRequestPending &&
      this.latestWindowRequest?.received === false
    ) {
      // A superseded ask may already have installed a different descriptor.
      if (
        (this.latestWindowRequest.sort?.length ?? 0) > 0 ||
        catchUpSorted !== false
      ) {
        this.catchUpSorted = null
      }
    }
    this.latestWindowRequest = {
      id: requestId,
      sort: descriptor.sort ?? undefined,
      received: false,
    }
    this.windowRequestPending = true
    if (this.windowSkeletonTimer !== null) {
      clearTimeout(this.windowSkeletonTimer)
    }
    this.windowSkeletonTimer = setTimeout(() => {
      this.windowSkeletonTimer = null
      this.windowPendingSignal.set(true)
    }, WINDOW_SKELETON_MS)
    this.options.sendViewport({ ...descriptor, requestId })
  }

  /** Name the installed descriptor before presentation can synchronously send another ask. */
  private receiveRequestSort(requestId?: string): DeliveredSort {
    const request = this.latestWindowRequest
    if (requestId === undefined || request?.id !== requestId) return null

    request.received = true
    return (request.sort?.length ?? 0) > 0 ? 'requested' : false
  }

  /** Complete only the ask still current after synchronous controller subscribers ran. */
  private completeWindowRequest(requestId?: string, applied = true): void {
    if (requestId === undefined) {
      if (!this.windowRequestPending) {
        this.clearWindowPending()
      }
      return
    }
    if (
      this.windowRequestPending &&
      requestId === this.latestWindowRequest?.id
    ) {
      this.windowRequestPending = false
      this.clearWindowPending()
      if (applied) this.lastAppliedWindowRequestIdSignal.set(requestId)
    }
  }
}
