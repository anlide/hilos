// HilosTableBar — the strip above a table, drawn from what the page DECLARED
// (HilosTableFrame) and never from props of its own: the title and subtitle, the
// search box, the declared filters, the Table/Tiles choice of a table that declares
// views, and the main and list actions pinned right. Under the
// title it holds the bar's controls and the selection panel in one room stacked in
// one cell (.hilos-stack), sized to the taller of the two so that marking rows never
// moves the table below (Design D2). Under the title it shows EITHER those controls
// OR the selection panel, the inactive one invisible (Flow F1); the view choice
// stands beside that room and not in it, so no marked row hides it. It holds
// NO table logic — the controller owns the descriptor, and every control here is a
// call into it (multiframework-core.md). Internal to the React view layer on purpose:
// it is not exported from index.ts, because a bar has no meaning away from the
// table it sits on (mockups/components/table section 7). The React port of the Vue
// reference (vue/src/HilosTableBar.vue), under the same names and words.
import { useState } from 'react'
import {
  HILOS_TABLE_OPENING_ORDER_KEY,
  TABLE_ORDER_COPY,
  TABLE_STALENESS_COPY,
  TABLE_VIEW_COPY,
  hilosTableOrderMenuNarrowOnly,
} from '@hilos/core/base'
import type {
  HilosTableFilterView,
  TableViewportController,
} from '@hilos/core/base'

import { HilosDropdown } from './HilosDropdown.js'
import { HilosModal } from './HilosModal.js'
import { HilosTableFilterControl } from './HilosTableFilterControl.js'
import { HilosTableSelection } from './HilosTableSelection.js'
import type { HilosDropdownOption } from './hilosDropdown.js'
import { useSignal } from './useSignal.js'

/** Props for {@link HilosTableBar}. */
export interface HilosTableBarProps<R> {
  /** The headless server-windowed controller the bar reads and drives. */
  controller: TableViewportController<R>
  /**
   * The id the title carries, so the table below can name itself with
   * aria-labelledby: the accessible name of the table is the very heading a
   * sighted person reads, and the id has to be minted where both of them can
   * see it.
   */
  titleId: string
  /** Whether the declared search field owns focus when its containing modal opens. */
  autofocusSearch?: boolean
}

// A date range is one control over two keys, and it is listed under the lower
// one — the same word the control answers to from outside.
function filterKey(view: HilosTableFilterView): string {
  return view.filter.kind === 'date_range'
    ? view.filter.fromKey
    : view.filter.key
}

/**
 * The declared strip above a table.
 *
 * @param props The controller, the id the title carries, and the name an
 *   untouched row is printed by.
 */
export function HilosTableBar<R>({
  controller,
  titleId,
  autofocusSearch = false,
}: HilosTableBarProps<R>) {
  // The declaration does not change over the life of a table, so its parts are
  // read once rather than wrapped in signals (tableFrame.ts, HilosTableFrameState).
  const declaration = controller.frame.declaration
  const title = declaration.title
  const subtitle = declaration.subtitle
  const searchBox = declaration.search
  const mainAction = declaration.mainAction
  const auxiliaryActions = declaration.auxiliaryActions ?? []
  const views = declaration.views
  const tableView = useSignal(controller.frame.view)

  // The search placeholder doubles as the field's accessible name: the field
  // carries no visible label, and two different strings would name it twice.
  const searchPlaceholder =
    useSignal(controller.frame.searchPlaceholder) ?? 'Search…'

  const controlsAvailable = useSignal(controller.windowControlsAvailable)
  const search = useSignal(controller.search)
  const filters = useSignal(controller.frame.filters)
  const activeFilterCount = useSignal(controller.frame.activeFilterCount)
  const orders = useSignal(controller.frame.orders)
  const orderLabel = useSignal(controller.frame.orderLabel)

  // A table has marks exactly when its page declared bulk operations, and that never
  // changes over its life — so the stack slot and panel are MOUNTED on that sign.
  // The panel shows itself whenever anything is marked.
  const selectionEnabled = controller.selection.enabled

  const selectionTarget = useSignal(controller.selection.target)

  // The selection panel stands while rows are marked; the ordinary controls stand otherwise.
  const selectionPanel = selectionTarget !== null

  // Narrow screens put the filters in a modal rather than an offcanvas of the
  // SDK's own: the SDK ships Bootstrap's CSS and not its JS, so an offcanvas would
  // be a second way of showing a surface over the screen — one every other view
  // layer would then have to repeat.
  const [filtersOpen, setFiltersOpen] = useState(false)

  // The badge counts the declared filters holding a value; the search box is not
  // one of them and has its own field (tableFrame.ts, activeFilterCount).
  const filterCountLabel =
    activeFilterCount === 1 ? '1 filter' : `${activeFilterCount} filters`

  const orderOptions: HilosDropdownOption<string>[] = orders.map(
    ({ key, label }) => ({ value: key, label }),
  )

  const staleOrderKeys = new Set(
    orders.filter((view) => view.stale).map((view) => view.key),
  )

  // The items offered below md alone, where no header can be clicked; above md each
  // of them hides by its own class (tableSortOrder.ts, narrowOnly).
  const narrowOrderKeys = new Set(
    orders.filter((view) => view.narrowOnly).map((view) => view.key),
  )

  // A table with sortable columns and no composite order has its menu below md
  // alone, and a bar holding nothing else hides above md with it rather than stand
  // there as an empty row (Design D5).
  const orderMenuNarrowOnly = hilosTableOrderMenuNarrowOnly(orders)
  const controlsNarrowOnly =
    searchBox === undefined &&
    filters.length === 0 &&
    mainAction === undefined &&
    auxiliaryActions.length === 0 &&
    views === undefined &&
    orderMenuNarrowOnly

  // Below md an order a header click gave is offered, and its item is the active
  // one; above md that item is hidden, so the part of the menu on display carries
  // no mark — lighting up the nearest item would not be the truth about how the
  // rows lie (tableFrame.ts, orderLabel). Null only for an order the menu does not
  // offer.
  const activeOrderKey = orders.find((view) => view.active)?.key ?? null

  function onOrder(key: string): void {
    if (key === activeOrderKey) {
      // The window already runs in it, and asking for it again would cost a frame
      // from the server for a pick that changes nothing.
      return
    }
    if (key === HILOS_TABLE_OPENING_ORDER_KEY) {
      controller.resetOrder()

      return
    }
    const offered = controller.orders.find((order) => order.key === key)
    if (offered) {
      controller.setOrder(offered.components)
    }
  }

  const hasControls =
    searchBox !== undefined ||
    filters.length > 0 ||
    mainAction !== undefined ||
    auxiliaryActions.length > 0 ||
    orders.length > 0

  // The choice of layout is local to the screen: pressing it asks the server for
  // nothing, so it stays enabled while the window's own controls wait for recovery
  // (tableView.ts, TableViewportController.setView). The core ignores a press on the
  // layout already shown, so nothing here guards it.
  const renderViewButtons = (standalone: boolean) =>
    views ? (
      <div
        className={`btn-group btn-group-sm flex-shrink-0${standalone ? ' ms-auto' : ''}`}
        role="group"
        aria-label={TABLE_VIEW_COPY.group}
        data-id="hilos-table-view"
      >
        {views.order.map((choice) => (
          <button
            key={choice}
            type="button"
            className={`btn btn-outline-secondary${tableView === choice ? ' active' : ''}`}
            aria-pressed={tableView === choice}
            data-id={`hilos-table-view-${choice}`}
            onClick={() => controller.setView(choice)}
          >
            <i
              className={`bi me-1 ${choice === 'table' ? 'bi-list-ul' : 'bi-grid-3x2-gap'}`}
              aria-hidden="true"
            />
            {TABLE_VIEW_COPY[choice]}
          </button>
        ))}
      </div>
    ) : null

  const renderMainAction = (standalone: boolean) =>
    mainAction ? (
      <button
        type="button"
        className={`btn btn-sm btn-primary ${standalone ? 'ms-auto' : 'mw-100'}`}
        data-id="hilos-table-main-action"
        onClick={() => mainAction.press()}
      >
        {mainAction.label}
      </button>
    ) : null

  const renderControls = (inStack: boolean) => (
    <div
      className={`d-flex flex-wrap align-items-center gap-2${inStack ? (selectionPanel ? ' invisible' : '') : ' mb-3'}${controlsNarrowOnly ? ' d-md-none' : ''}`}
      aria-hidden={inStack && selectionPanel ? true : undefined}
      data-id="hilos-table-controls"
    >
      {searchBox ? (
        <div className="input-group input-group-sm w-auto flex-grow-1 flex-md-grow-0">
          <span className="input-group-text">
            <i className="bi bi-search" aria-hidden="true" />
          </span>
          <input
            type="search"
            disabled={!controlsAvailable}
            className="form-control"
            placeholder={searchPlaceholder}
            aria-label={searchPlaceholder}
            value={search}
            data-autofocus={autofocusSearch ? '' : undefined}
            data-id="hilos-table-search"
            onChange={(event) => controller.setSearch(event.target.value)}
          />
          {search !== '' ? (
            <button
              type="button"
              className="btn btn-outline-secondary"
              aria-label="Clear search"
              data-id="hilos-table-search-clear"
              disabled={!controlsAvailable}
              onClick={() => controller.setSearch('')}
            >
              <i className="bi bi-x-lg" aria-hidden="true" />
            </button>
          ) : null}
        </div>
      ) : null}

      {/* Below md the controls leave the bar for the modal below, and the
          button that opens it takes their place. The search does not go with
          them: it is the main way to narrow a set, and hiding it behind a
          button would hide exactly what the table was opened for. */}
      {filters.length > 0 ? (
        <div className="d-none d-md-flex flex-wrap align-items-center gap-2">
          {filters.map((view) => (
            <HilosTableFilterControl
              key={filterKey(view)}
              view={view}
              disabled={!controlsAvailable}
              controller={controller}
              placement="bar"
            />
          ))}
        </div>
      ) : null}

      {activeFilterCount > 0 ? (
        <span
          className="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
          data-id="hilos-table-filter-badge"
        >
          {filterCountLabel}
          <button
            type="button"
            className="btn-close ms-1"
            aria-label="Reset filters"
            data-id="hilos-table-filter-reset"
            disabled={!controlsAvailable}
            onClick={() => controller.resetFilters()}
          />
        </span>
      ) : null}

      {/* Outside the row that leaves the bar below md: the menu is the only
          way to change the order on a narrow screen, where the header of a
          column is out of reach, so hiding it behind the Filters button would
          remove it. Below md it carries every sortable column in both
          directions as well; above md those items hide, and a menu of nothing
          else hides with them. */}
      {orders.length > 0 ? (
        <div
          className={`w-auto${orderMenuNarrowOnly ? ' d-md-none' : ''}`}
          data-id="hilos-table-order"
        >
          <HilosDropdown
            value={activeOrderKey}
            disabled={!controlsAvailable}
            options={orderOptions}
            menuAriaLabel={TABLE_ORDER_COPY.menu}
            onChange={onOrder}
            toggle={() => (
              <span className="text-truncate">
                {TABLE_ORDER_COPY.menu}: {orderLabel}
              </span>
            )}
            option={({ option, selected, select }) => (
              <button
                type="button"
                className={`dropdown-item d-flex align-items-center justify-content-between gap-2${
                  selected ? ' active' : ''
                }${narrowOrderKeys.has(option.value) ? ' d-md-none' : ''}`}
                role="option"
                aria-selected={selected}
                data-id={`hilos-table-order-${option.value}`}
                onClick={select}
              >
                <span className="text-truncate">{option.label}</span>
                {staleOrderKeys.has(option.value) ? (
                  <>
                    <i
                      className="bi bi-snow"
                      data-id={`hilos-table-order-stale-${option.value}`}
                      aria-hidden="true"
                    />
                    <span className="visually-hidden">
                      {TABLE_STALENESS_COPY.sortWarning}
                    </span>
                  </>
                ) : null}
                {selected ? (
                  <i
                    className="bi bi-check2 flex-shrink-0"
                    aria-hidden="true"
                  />
                ) : null}
              </button>
            )}
          />
        </div>
      ) : null}

      {/* The button says only its word: the number of filters holding a
          value is said once, on the badge above, which stays on a narrow
          screen because the reset lives nowhere else. */}
      {filters.length > 0 ? (
        <button
          type="button"
          className="btn btn-sm btn-outline-secondary d-md-none"
          data-id="hilos-table-filters-open"
          disabled={!controlsAvailable}
          onClick={() => setFiltersOpen(true)}
        >
          Filters
        </button>
      ) : null}

      {auxiliaryActions.length > 0 ? (
        <div
          className={`d-flex flex-wrap gap-2${inStack || views === undefined ? ' ms-auto' : ' mw-100 toast-body p-0'}`}
          role="group"
          aria-label="List actions"
          data-id="hilos-table-actions"
        >
          {auxiliaryActions.map((action) => (
            <button
              key={action.key}
              type="button"
              className={`btn btn-sm btn-outline-secondary${!inStack && views !== undefined ? ' mw-100' : ''}`}
              data-id={`hilos-table-action-${action.key}`}
              onClick={() => action.press()}
            >
              {action.icon ? (
                <i className={`bi me-1 ${action.icon}`} aria-hidden="true" />
              ) : null}
              {action.label}
            </button>
          ))}
        </div>
      ) : null}

      {/* Keep the view choice outside the stack so it stays reachable when
          the selection panel hides the ordinary controls.
          Bootstrap's toast body provides word wrapping in both directions. */}
      {!inStack && views !== undefined ? (
        <div className="d-flex flex-wrap align-items-center justify-content-end gap-2 ms-auto mw-100 toast-body p-0">
          {renderViewButtons(false)}
          {renderMainAction(false)}
        </div>
      ) : (
        renderMainAction(true)
      )}
    </div>
  )

  return (
    <div>
      {/* No declared title, no heading: the page heading above names the table
          then, and an empty h2 would be a heading with nothing to say. */}
      {title ? (
        <div className="mb-2">
          <h2 id={titleId} className="h6 mb-0" data-id="hilos-table-title">
            {title}
          </h2>
          {subtitle ? (
            <p
              className="small text-body-secondary mb-0"
              data-id="hilos-table-subtitle"
            >
              {subtitle}
            </p>
          ) : null}
        </div>
      ) : null}

      {selectionEnabled ? (
        <div className="d-flex flex-wrap align-items-center gap-2 mb-3">
          <div
            className="hilos-stack align-items-center flex-grow-1 text-break"
            data-id="hilos-table-bar-slot"
          >
            {hasControls ? renderControls(true) : null}

            <HilosTableSelection
              controller={controller}
              shown={selectionPanel}
            />
          </div>

          {renderViewButtons(true)}
        </div>
      ) : hasControls || views !== undefined ? (
        renderControls(false)
      ) : null}

      {/* Under the same condition as the button that opens it: a table with no
          filters has nothing to show here, and a dialog no button can reach is
          markup for nobody. */}
      {filters.length > 0 ? (
        <HilosModal
          open={filtersOpen}
          title="Filters"
          initialFocus="inner"
          onClose={() => setFiltersOpen(false)}
          actions={({ requestClose }) => (
            <button
              type="button"
              className="btn btn-primary"
              data-id="hilos-table-filters-done"
              onClick={() => requestClose()}
            >
              Done
            </button>
          )}
        >
          <div className="d-flex flex-column gap-3">
            {filters.map((view) => (
              <HilosTableFilterControl
                key={filterKey(view)}
                view={view}
                disabled={!controlsAvailable}
                controller={controller}
                placement="modal"
              />
            ))}
          </div>
        </HilosModal>
      ) : null}
    </div>
  )
}
