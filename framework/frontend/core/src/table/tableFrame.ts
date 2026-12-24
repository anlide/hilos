// What a page DECLARES about the bar above its table and the footer below it —
// its title, whether it searches, which filters it offers, its main and
// auxiliary actions, its columns, its bulk operations, and what it says when it
// is empty. The framework owns the whole bar and the whole footer; the page owns
// the content of a cell and nothing around it (table-subscription.md,
// mockups/components/table section 2). Like hilosTableColumn.ts this file holds
// declaration types only — no window logic, which lives in the controller.

import { type ActionHandle } from '../connection/actionLifecycle.js'
import { type ReadonlySignal } from '../state/signal.js'
import { type HilosTableColumn } from './hilosTableColumn.js'
import { type HilosTableBulkAccepted } from './tableBulk.js'
import { type HilosTableCard } from './tableCard.js'
import { type HilosTableSelectionTarget } from './tableSelection.js'
import { type HilosTableOrderView } from './tableSortOrder.js'
import { type HilosTableRowHeight } from './tableTextHeight.js'
import { type HilosTableView, type HilosTableViews } from './tableView.js'

/**
 * The search box of a table: present means the table searches, absent means it
 * does not. Search is an ordinary filter on the wire (the `search` key of the
 * filter map) and is declared apart from the other filters only because the bar
 * draws it apart from them — a field on the left rather than one of the row of
 * filter controls.
 */
export interface HilosTableSearch {
  /** Placeholder text of the search field. */
  readonly placeholder?: string | (() => string)
}

/** One option of a `select` filter: the value it writes and how it reads. */
export interface HilosTableFilterOption {
  /** Value written into the filter map when this option is picked. */
  readonly value: unknown
  /** Option text. */
  readonly label: string
}

/**
 * One filter a page declares for its table, in one of the three shapes the bar
 * draws: a dropdown, a date range, a toggle. There is no free builder of shapes,
 * for the reason there is none for composite orders — the framework owns the
 * place in the bar and the look, the page owns which filters are there.
 *
 * Every shape names the filter-map key(s) it writes. A server-backed table
 * sends that map to the backend as query conditions; a local adapter over a
 * complete in-memory snapshot may apply the same declaration to that snapshot.
 */
export type HilosTableFilter =
  | {
      readonly kind: 'select'
      /** Filter-map key this dropdown writes. */
      readonly key: string
      /** Control label in the bar. */
      readonly label: string
      /** Text of the "no choice" option; the view defaults it to "Any". */
      readonly anyLabel?: string
      /**
       * The options to offer, read fresh inside a computed signal: a list that
       * arrives in the page scope later — the channels of a delivery log — is
       * picked up on its own rather than frozen at declaration time.
       */
      readonly options: () => readonly HilosTableFilterOption[]
    }
  | {
      readonly kind: 'date_range'
      /** Filter-map key the lower bound is written to. */
      readonly fromKey: string
      /** Filter-map key the upper bound is written to. */
      readonly toKey: string
      /** Control label in the bar. */
      readonly label: string
    }
  | {
      readonly kind: 'toggle'
      /** Filter-map key this toggle writes. */
      readonly key: string
      /** Control label in the bar. */
      readonly label: string
      /** Value written into the filter map while the toggle is on; off clears the key. */
      readonly on: unknown
    }

/**
 * The main action of a table — the one button at the right of the bar, and the
 * same one the empty state offers. It is a declaration of a button and not a
 * mutation: the press opens the page's own modal, and how the work goes is shown
 * by the table's progress bar, neither of which the frame holds.
 */
export interface HilosTableMainAction {
  /** Button text. */
  readonly label: string
  /** What the press does — typically opening the page's modal. */
  readonly press: () => void
}

/** An independent action over the readable list, apart from creation and bulk work. */
export interface HilosTableAuxiliaryAction {
  /** Action id, unique within this declaration. */
  readonly key: string
  /** Button text. */
  readonly label: string
  /** Optional decorative icon class. */
  readonly icon?: string
  /** Run only on user intent, never while rendering the declaration. */
  readonly press: () => void
}

/**
 * One operation offered for the marked rows: its key, its label, whether it reads
 * as destructive, and what it runs. The request and the acceptance it reads back
 * are the framework's (tableBulkRequest.ts); the backend table accepts only the
 * operations it declares in `bulkActions()`.
 */
export interface HilosTableBulkAction {
  /** Operation id, unique within the table. */
  readonly key: string
  /** Menu text. */
  readonly label: string
  /** The heading of the refusal details when a run is refused: what it failed to do, e.g. "Couldn't delete the marked backups". */
  readonly refusalTitle: string
  /** Whether the operation reads as destructive (default false). */
  readonly danger?: boolean
  /**
   * Send the operation over what is marked; the run is watched through the
   * table's bulk bar and report.
   */
  readonly run: (
    target: HilosTableSelectionTarget,
  ) => ActionHandle<HilosTableBulkAccepted>
}

/**
 * What the table says when the set it shows is empty and nothing is filtering
 * it — the one empty state that belongs to the project. "Nothing found", the row
 * skeleton, and a page that refuses altogether are the framework's own and are
 * not declared here.
 */
export interface HilosTableEmpty {
  /** Headline, e.g. "Nothing here yet". */
  readonly title: string
  /** Line under it, e.g. "Your first backup will show up here". */
  readonly hint?: string
}

/**
 * Everything a page declares about its table's frame. A page declares; the view
 * draws. Growing this declaration is how the whole product gets one bar rather
 * than one bar per page.
 */
export interface HilosTableFrame {
  /**
   * Table title above the bar, and the table's accessible name. Absent when the
   * heading of the page already names the table — the one table on a framework
   * admin page — and then the table takes its name from that heading, no heading
   * of its own is drawn, and neither is the line under it. A page holding two
   * tables names both, since those names are what tell them apart.
   */
  readonly title?: string
  /** Line under the title. */
  readonly subtitle?: string
  /** The search box; absent means this table does not search. */
  readonly search?: HilosTableSearch
  /** The filters offered in the bar, in the order they are drawn. */
  readonly filters?:
    readonly HilosTableFilter[] | (() => readonly HilosTableFilter[])
  /** The one button at the right of the bar, offered again by the empty state. */
  readonly mainAction?: HilosTableMainAction
  /** Independent list actions, available even when the current window is empty. */
  readonly auxiliaryActions?: readonly HilosTableAuxiliaryAction[]
  /** The columns of the table, in display order. */
  readonly columns:
    readonly HilosTableColumn[] | (() => readonly HilosTableColumn[])
  /** Opt into table and tile layouts of the same window. */
  readonly views?: HilosTableViews
  /** Height of participating main text regions; omitted means intrinsic content. */
  readonly rowHeight?: HilosTableRowHeight
  /** The operations offered for the marked rows. */
  readonly bulkActions?: readonly HilosTableBulkAction[]
  /** What the table says when it is empty and nothing is filtering it. */
  readonly empty?: HilosTableEmpty
  /** Use the page's empty content when a filter leaves no rows. */
  readonly filteredEmpty?: 'page'
}

/**
 * Options a dropdown filter may offer and still have each of them counted — the
 * backend's `TableConstants::FACET_OPTION_LIMIT`. A longer list is not declared
 * for counting at all: numbers beside some options and none beside the rest
 * would read as zeros.
 */
export const HILOS_TABLE_FACET_OPTION_LIMIT = 20

/**
 * How many rows picking one option would leave. `exact` false means "at least
 * this many": the count stopped at its ceiling and is drawn as "500+".
 */
export interface HilosTableFacetCount {
  readonly count: number
  readonly exact: boolean
}

/**
 * The counts beside one dropdown filter: `any` for the set with the filter
 * lifted, and one count per option, keyed by `String(option.value)`.
 */
export interface HilosTableFacets {
  readonly any: HilosTableFacetCount
  readonly options: ReadonlyMap<string, HilosTableFacetCount>
}

/**
 * One declared filter together with the value it currently holds — what a
 * control in the bar renders itself from.
 */
export interface HilosTableFilterView {
  /** The filter as the page declared it. */
  readonly filter: HilosTableFilter
  /**
   * The value in the filter map, or undefined when the filter holds none. A
   * `date_range` always reads as `{ from, to }`, each bound being the value of
   * its own key or undefined — the control is one, and it is drawn whole.
   */
  readonly value: unknown
  /** Whether the filter holds a value — what the "2 filters" badge counts. */
  readonly active: boolean
  /**
   * The counts beside this filter's options, or null while there are none: a
   * filter that is not a dropdown, a table that does not count, a list too long
   * to count, or no counts arrived yet. The dropdown is drawn as always then.
   */
  readonly facets: HilosTableFacets | null
}

/**
 * What the footer of a table says: which rows of the set are on screen, how many
 * there are, and where the pager can go. The framework owns all of it — there is
 * nothing here for a page to declare — and the core hands over the numbers,
 * never the sentence built from them, which belongs to the view and its
 * language.
 */
export interface HilosTableFooter {
  /** 1-based number of the first row on screen; 0 while the window is empty. */
  readonly firstRow: number
  /** 1-based number of the last row on screen; 0 while the window is empty. */
  readonly lastRow: number
  /** Rows matching the filter, or the ceiling the count stopped at. */
  readonly totalCount: number
  /** Whether that total is the size of the set rather than the ceiling it stopped at. */
  readonly totalExact: boolean
  /**
   * Zero-based index of the page the window stands on, or null on an empty page: a window
   * that came back with no rows over a set that still has them stands on none of its pages,
   * so no page number is the current one and every one of them can be pressed.
   */
  readonly page: number | null
  /** Number of pages, or null while the total is not exact and there is no last page. */
  readonly pageCount: number | null
  /**
   * Whether there is a page before this one to go back to. Read off the table's one paging
   * state, as the two fields below are: the server said rows stand on that side and the
   * table has an address to ask for them by. The empty page reads the same two fields.
   */
  readonly hasPreviousPage: boolean
  /** Whether there is a page after this one to go to. */
  readonly hasNextPage: boolean
  /**
   * Whether the pager has anywhere to lead: back, on, or to a page by its number. False
   * when there is neither a side to go to nor a second page to jump to.
   */
  readonly paginated: boolean
}

/**
 * Which of its states the body of a table is in — decided in the core so that
 * three view layers cannot decide it three ways:
 *
 * - `loading` — a window change has gone unanswered for longer than the
 *   controller's skeleton threshold (400 ms), or no window has arrived yet; the
 *   view draws the row skeleton. Until the threshold the rows of the previous
 *   window stay, so a quick answer draws no skeleton at all;
 * - `empty` — the set is empty and nothing is filtering it, so the page's own
 *   empty text and its main action are what to offer;
 * - `empty_filtered` — the set is empty under a search or a filter, so what to
 *   offer is "Nothing found" and a way to reset;
 * - `empty_page` — the window is empty over a set that is not, so what to offer
 *   is a way back to the rows;
 * - `unavailable` — the server refused this table's window (a `table_window_refused`
 *   frame or a `refusedWindows` section); the view draws the tile. The next window
 *   that arrives is the way out;
 * - `rows` — there are rows to draw.
 *
 * `empty_page` is about the PAGE, where the other two empties are about the set,
 * and keeping them apart is the whole of it: a window can miss the rows while the
 * set still has them — the rows moved out from under it, or the address landed
 * past the end — and saying "nothing here yet" then tells the reader the set is
 * gone beside a footer counting it. What the reader needs there is not the page's
 * main action but the way back, so it is a state of its own rather than a wording
 * of `empty`.
 *
 * A page that refuses altogether is not one of these: that is the page's own
 * refusal (HilosRouter.pageError), not a state of its table.
 */
export type HilosTableBody =
  'loading' | 'empty' | 'empty_filtered' | 'empty_page' | 'unavailable' | 'rows'

/**
 * The readable frame state a {@link HilosTableFrame} declaration turns into —
 * what a view renders the bar and the footer from.
 *
 * Static parts stay on `declaration`; late-bound columns, card, and search
 * placeholder are resolved as signals so each view follows page state.
 */
export interface HilosTableFrameState {
  /** What the page declared. */
  readonly declaration: HilosTableFrame
  /** The card a row projects to on a narrow screen, derived from resolved columns. */
  readonly card: ReadonlySignal<HilosTableCard>
  /** Selected layout, local to this controller's mount. */
  readonly view: ReadonlySignal<HilosTableView>
  /** The tile card without its image column; null when views were not declared. */
  readonly tileCard: ReadonlySignal<HilosTableCard | null>
  /** The picture's ordinary column; null when views were not declared. */
  readonly imageColumn: ReadonlySignal<HilosTableColumn | null>
  /** The columns currently offered by the page. */
  readonly columns: ReadonlySignal<readonly HilosTableColumn[]>
  /** Validated text policy local to this controller's mount lifetime. */
  readonly rowHeight: HilosTableRowHeight
  /** The current search placeholder, or undefined when none was declared. */
  readonly searchPlaceholder: ReadonlySignal<string | undefined>
  /** The declared filters with their current values, in declaration order. */
  readonly filters: ReadonlySignal<readonly HilosTableFilterView[]>
  /**
   * How many declared filters hold a value — the badge in the bar. Search is not
   * one of them: it has its own field, and it is counted by neither the badge
   * nor this.
   */
  readonly activeFilterCount: ReadonlySignal<number>
  /**
   * The items of the "Order" menu: the way home first, then every sortable column
   * in both directions — marked `narrowOnly`, offered below md alone — then the
   * orders the table declared. Empty exactly when it has neither a sortable column
   * nor a composite order — and then there is no menu in the bar at all, a single
   * item being no choice to offer.
   */
  readonly orders: ReadonlySignal<readonly HilosTableOrderView[]>
  /**
   * The words of the order the window runs in, for the face of the menu button —
   * whoever set that order, a menu pick or a click on a header.
   *
   * Not the words of the active item: after a header click above md the item of
   * that order is hidden, and the face still has to say the order the rows lie in.
   */
  readonly orderLabel: ReadonlySignal<string>
  /** What the footer says: the range on screen, the total, and where the pager can go. */
  readonly footer: ReadonlySignal<HilosTableFooter>
  /** Which state the body of the table is in. */
  readonly body: ReadonlySignal<HilosTableBody>
  /**
   * The refusal code the table is standing in, or null while it is not refused.
   * The view does not draw it — one phrase covers every code.
   */
  readonly refusal: ReadonlySignal<string | null>
}
