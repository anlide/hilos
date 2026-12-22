import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../conflict/rowDelete.js'
import { type HilosActionRun } from '../conflict/rowEditSession.js'
import { computedSignal, createSignal } from '../state/signal.js'
import { type TableViewportController } from './TableViewportController.js'
import { type HilosTableBulkAction } from './tableFrame.js'
import { type HilosTableSelectionTarget } from './tableSelection.js'

/** The words shown when the selection changed or is gone. */
export const HILOS_TABLE_SELECTION_CONFIRM_COPY = {
  deleted: 'The marked rows are no longer available.',
  changed: 'The marked rows changed. Close this window and confirm again.',
} as const

interface MarkedRow {
  readonly occurrence: number
  readonly pendingRemove: boolean
}

/** The operation and selection held for one opening of the confirmation. */
export interface HilosTableSelectionConfirmTarget {
  readonly action: HilosTableBulkAction
  readonly target: HilosTableSelectionTarget
  /** The marked occurrences at opening, or null for a filter selection. */
  readonly rows: ReadonlyMap<string, MarkedRow> | null
}

/** A confirmation over the table's bulk action and the selection it opened on. */
export interface HilosTableSelectionConfirm extends Omit<
  HilosRowDelete<HilosTableSelectionConfirmTarget>,
  'open' | 'submit'
> {
  open(action: HilosTableBulkAction): boolean
  submit(run: HilosActionRun): Promise<void>
}

function remainingRows(
  opened: ReadonlyMap<string, MarkedRow>,
  live: ReadonlyMap<string, MarkedRow>,
): number {
  let count = 0
  for (const [key, row] of opened) {
    const current = live.get(key)
    // Apply still holds pending removals in the viewport. Only a removal
    // that arrived after this opening takes a mark out of its confirmation.
    if (
      current?.occurrence === row.occurrence &&
      (row.pendingRemove || !current.pendingRemove)
    ) {
      count++
    }
  }
  return count
}

/**
 * Confirm a declared bulk action over the marks or filter captured on open.
 *
 * @param controller The live table that owns the selection and runs the action.
 */
export function createHilosTableSelectionConfirm<R>(
  controller: TableViewportController<R>,
): HilosTableSelectionConfirm {
  const action = createSignal<HilosTableBulkAction | undefined>(undefined)
  const live = computedSignal<HilosTableSelectionConfirmTarget | undefined>(
    () => {
      const operation = action.get()
      if (operation === undefined) return undefined
      const target = controller.selection.target.get()
      if (target === null) return undefined
      if (target.kind === 'filter')
        return { action: operation, target, rows: null }

      const marked = new Set(target.rowKeys)
      const rows = new Map<string, MarkedRow>()
      for (const row of controller.rows.get()) {
        if (marked.has(row.rowKey)) {
          rows.set(row.rowKey, {
            // A full window snapshot reissues occurrences even for retained keys.
            occurrence: row.occurrence,
            pendingRemove: row.pending === 'remove',
          })
        }
      }
      return { action: operation, target, rows }
    },
  )

  const confirmation = createHilosRowDelete({
    source: {
      live,
      open(key) {
        const declared = controller.frame.declaration.bulkActions?.find(
          (operation) => operation.key === key,
        )
        if (
          declared === undefined ||
          controller.selection.target.get() === null
        )
          return null
        action.set(declared)
        return live.get() ?? null
      },
      close: () => action.set(undefined),
    },
    capture: ({ action, target, rows }): HilosTableSelectionConfirmTarget => ({
      action,
      target:
        target.kind === 'rows'
          ? { kind: 'rows', rowKeys: [...target.rowKeys] }
          : { kind: 'filter', filter: structuredClone(target.filter) },
      rows,
    }),
    sameTarget: (opened, live) =>
      opened.rows === null
        ? live.rows === null
        : live.rows !== null && remainingRows(opened.rows, live.rows) > 0,
    unchanged: (opened, live) =>
      opened.rows === null ||
      (live.rows !== null &&
        live.rows.size === opened.rows.size &&
        remainingRows(opened.rows, live.rows) === opened.rows.size),
    words: HILOS_TABLE_SELECTION_CONFIRM_COPY,
  })

  return {
    ...confirmation,
    open: (action) => confirmation.open(action.key),
    // The reply acknowledges acceptance. The table owns the run and its report.
    submit: (run) =>
      confirmation.submit(
        ({ action, target }) => controller.runBulk(action, target),
        run,
      ),
  }
}
