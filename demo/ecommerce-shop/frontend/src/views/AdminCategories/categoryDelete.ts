import {
  computedSignal,
  createHilosRowDelete,
  hilosTableRowEditSource,
  type HilosActionRun,
  type HilosRowDeleteNotice,
  type HilosRowEditSource,
  type ReadonlySignal,
  type TableViewportController,
} from '@hilos/core/base'

import { sendCategoryDelete } from './adminCategoriesActions.js'
import { type CategoryRow } from './types/tables/CategoryRow.js'

/** The explanation why a category with remaining products cannot be deleted. */
export const CATEGORY_PRODUCTS_REASON =
  'This category has products and cannot be deleted'

/** The notices Delete category shows when its target changes or goes away. */
export const CATEGORY_DELETE_COPY = {
  deleted: 'This category no longer exists.',
  changed: 'This category changed. Close this window and confirm again.',
} as const

/** The category snapshot captured when Delete category opens. */
export interface CategoryDeleteTarget {
  readonly id: number
  readonly name: string
}

/** One Delete category confirmation over the live categories table. */
export interface CategoryDelete {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<CategoryDeleteTarget | null>
  readonly saving: ReadonlySignal<boolean>
  readonly submitAvailable: ReadonlySignal<boolean>
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  readonly hasProducts: ReadonlySignal<boolean>
  start(): void
  open(rowKey: string): boolean
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Create the Delete category confirmation over the categories table.
 *
 * Opening refuses rows that currently hold products; while the window stays
 * open, arriving products disable confirmation with the products explanation
 * instead of marking the category deleted, and clearing them re-enables
 * confirmation while no delete/conflict notice has latched.
 *
 * @param controller The categories table whose row the window deletes.
 * @param page The page scope signal whose change closes the window.
 */
export function createCategoryDelete(
  controller: TableViewportController<CategoryRow>,
  page: ReadonlySignal<unknown>,
): CategoryDelete {
  const focus = hilosTableRowEditSource(controller, (row) => String(row.id))
  const source: HilosRowEditSource<CategoryRow> = {
    open(key) {
      const fresh = focus.open(key)
      if (fresh !== null && fresh.productCount !== 0) {
        focus.close()
        return null
      }

      return fresh
    },
    live: focus.live,
    close: () => focus.close(),
  }
  const remove = createHilosRowDelete<CategoryRow, CategoryDeleteTarget>({
    source,
    capture: (fresh) => ({ id: fresh.id, name: fresh.name }),
    sameTarget: (captured, live) => live.id === captured.id,
    unchanged: (captured, live) => live.name === captured.name,
    page,
    words: {
      deleted: CATEGORY_DELETE_COPY.deleted,
      changed: CATEGORY_DELETE_COPY.changed,
    },
  })
  const hasProducts = computedSignal(
    () =>
      remove.openState.get() &&
      !remove.saving.get() &&
      remove.notice.get() === null &&
      (focus.live.get()?.productCount ?? 0) > 0,
  )
  const submitAvailable = computedSignal(
    () =>
      remove.submitAvailable.get() &&
      (remove.saving.get() || !hasProducts.get()),
  )
  const canSubmit = computedSignal(
    () => submitAvailable.get() && !remove.saving.get(),
  )

  return {
    openState: remove.openState,
    target: remove.target,
    saving: remove.saving,
    submitAvailable,
    canSubmit,
    notice: remove.notice,
    hasProducts,
    start: () => remove.start(),
    open: (rowKey) => remove.open(rowKey),
    async submit(run) {
      if (!canSubmit.get()) return
      await remove.submit((opened) => sendCategoryDelete(opened.id), run)
    },
    close: () => remove.close(),
    dispose: () => remove.dispose(),
  }
}

/**
 * Read a category row's deletion hint. Deletion is disabled while the row is
 * missing or when it holds products; the products explanation is attached only
 * when a live row has a non-zero product count.
 *
 * @param row The live row, or undefined when the category has disappeared.
 */
export function categoryRowDelete(row: CategoryRow | undefined): {
  disabled: boolean
  reason: string | null
} {
  const hasProducts = row !== undefined && row.productCount !== 0

  return {
    disabled: row === undefined || hasProducts,
    reason: hasProducts ? CATEGORY_PRODUCTS_REASON : null,
  }
}
