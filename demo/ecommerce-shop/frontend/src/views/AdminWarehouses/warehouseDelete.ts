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

import { sendWarehouseDelete } from './adminWarehousesActions.js'
import { type WarehouseRow } from './types/tables/WarehouseRow.js'

/** The explanation why a warehouse with remaining products cannot be deleted. */
export const WAREHOUSE_STOCK_REASON =
  'This warehouse keeps stock and cannot be deleted'

/** The notices Delete warehouse shows when its target changes or goes away. */
export const WAREHOUSE_DELETE_COPY = {
  deleted: 'This warehouse no longer exists.',
  changed: 'This warehouse changed. Close this window and confirm again.',
} as const

/** The warehouse snapshot captured when Delete warehouse opens. */
export interface WarehouseDeleteTarget {
  readonly id: number
  readonly name: string
}

/** One Delete warehouse confirmation over the live warehouses table. */
export interface WarehouseDelete {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<WarehouseDeleteTarget | null>
  readonly saving: ReadonlySignal<boolean>
  readonly submitAvailable: ReadonlySignal<boolean>
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  readonly hasStock: ReadonlySignal<boolean>
  start(): void
  open(rowKey: string): boolean
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

/**
 * Create the Delete warehouse confirmation over the warehouses table.
 *
 * Opening refuses rows that currently keep stock; while the window stays open,
 * arriving stock disables confirmation with the stock explanation instead of
 * marking the warehouse deleted, and clearing it re-enables confirmation while
 * no delete/conflict notice has latched.
 *
 * @param controller The warehouses table whose row the window deletes.
 * @param page The page scope signal whose change closes the window.
 */
export function createWarehouseDelete(
  controller: TableViewportController<WarehouseRow>,
  page: ReadonlySignal<unknown>,
): WarehouseDelete {
  const focus = hilosTableRowEditSource(controller, (row) => String(row.id))
  const source: HilosRowEditSource<WarehouseRow> = {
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
  const remove = createHilosRowDelete<WarehouseRow, WarehouseDeleteTarget>({
    source,
    capture: (fresh) => ({ id: fresh.id, name: fresh.name }),
    sameTarget: (captured, live) => live.id === captured.id,
    unchanged: (captured, live) => live.name === captured.name,
    page,
    words: {
      deleted: WAREHOUSE_DELETE_COPY.deleted,
      changed: WAREHOUSE_DELETE_COPY.changed,
    },
  })
  const hasStock = computedSignal(
    () =>
      remove.openState.get() &&
      !remove.saving.get() &&
      remove.notice.get() === null &&
      (focus.live.get()?.productCount ?? 0) > 0,
  )
  const submitAvailable = computedSignal(
    () =>
      remove.submitAvailable.get() && (remove.saving.get() || !hasStock.get()),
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
    hasStock,
    start: () => remove.start(),
    open: (rowKey) => remove.open(rowKey),
    async submit(run) {
      if (!canSubmit.get()) return
      await remove.submit((opened) => sendWarehouseDelete(opened.id), run)
    },
    close: () => remove.close(),
    dispose: () => remove.dispose(),
  }
}

/**
 * Read a warehouse row's deletion hint. Deletion is disabled while the row is
 * missing or when it keeps stock; the stock explanation is attached only when
 * a live row has a non-zero product count.
 *
 * @param row The live row, or undefined when the warehouse has disappeared.
 */
export function warehouseRowDelete(row: WarehouseRow | undefined): {
  disabled: boolean
  reason: string | null
} {
  const hasStock = row !== undefined && row.productCount !== 0

  return {
    disabled: row === undefined || hasStock,
    reason: hasStock ? WAREHOUSE_STOCK_REASON : null,
  }
}
