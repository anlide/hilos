import {
  hilosTableRowEditSource,
  type HilosActionRun,
} from '../../conflict/rowEditSession.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type Scope } from '../../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../../state/signal.js'
import {
  formatChangeLogBatchEntries,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogBatchesTable,
} from './hilosChangeLogBatches.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

/** Tracked Archive page action that starts a batch return. */
export const HILOS_CHANGE_LOG_BATCH_RETURN_ACTION =
  'hilos_change_log_batch_return'

/** Words shared by the batch return window and its opener. */
export const HILOS_CHANGE_LOG_BATCH_RETURN_COPY = {
  open: 'Return to the database',
  title: (month: string) => `Return ${month} to the database`,
  body: (records: string, weight: string) =>
    `The batch goes back to the journal database — ${records} records, ${weight} — and appears again in the feed and in table history.`,
  alert:
    'The nightly transfer leaves it alone until you send it back yourself: otherwise the retention rule would move it out the same night.',
  note: 'The return runs in the background. While it runs, the batch row says “Returning to the database” and has no buttons.',
  cancel: 'Cancel',
  confirm: 'Return to the database',
  refusalTitle: "Couldn't return the month",
  gone: 'This month is no longer in the archive.',
} as const

/** The month and formatted figures shown when the confirmation opens. */
export interface HilosChangeLogBatchReturnTarget {
  readonly month: string
  readonly label: string
  readonly records: string
  readonly weight: string
}

/** A return confirmation bound to the Archive page and one focused batch. */
export interface HilosChangeLogBatchReturn {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosChangeLogBatchReturnTarget | null>
  readonly saving: ReadonlySignal<boolean>
  /** Whether the batch is eligible, independent of a request in flight. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Whether the confirmation can send now. */
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<{ kind: 'deleted'; text: string } | null>
  start(): void
  open(month: string): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

function canReturnBatch(row: HilosChangeLogBatchesRow): boolean {
  return row.state === 'archived' && row.canReturn
}

/** Follow a batch in focus and wait for the archived month's tracked acknowledgement. */
export function createHilosChangeLogBatchReturn(
  context: HilosChangeLogReceiptContext,
  batches: HilosChangeLogBatchesTable,
): HilosChangeLogBatchReturn {
  const source = hilosTableRowEditSource(
    batches.controller,
    (row) => row.rowKey,
  )
  const openState = createSignal(false)
  const target = createSignal<HilosChangeLogBatchReturnTarget | null>(null)
  const saving = createSignal(false)
  const notice =
    createSignal<ReturnType<HilosChangeLogBatchReturn['notice']['get']>>(null)
  let openedScope: Scope | undefined
  let generation = 0
  const teardown: Unsubscribe[] = []

  const rowAvailable = computedSignal(() => {
    const live = source.live.get()
    return (
      live !== undefined &&
      live.month === target.get()?.month &&
      canReturnBatch(live)
    )
  })
  const submitAvailable = computedSignal(
    () =>
      openState.get() &&
      openedScope === context.scopes.page() &&
      rowAvailable.get() &&
      notice.get() === null,
  )
  const canSubmit = computedSignal(() => submitAvailable.get() && !saving.get())

  function reset(): void {
    generation++
    openedScope = undefined
    const held = openState.get()
    openState.set(false)
    target.set(null)
    saving.set(false)
    notice.set(null)
    if (held) source.close()
  }

  function observe(): void {
    if (openState.get() && !rowAvailable.get() && notice.get() === null) {
      notice.set({
        kind: 'deleted',
        text: HILOS_CHANGE_LOG_BATCH_RETURN_COPY.gone,
      })
    }
  }

  return {
    openState,
    target,
    saving,
    submitAvailable,
    canSubmit,
    notice,
    start() {
      if (teardown.length > 0) return
      if (openState.get() && openedScope !== context.scopes.page()) reset()
      observe()
      teardown.push(
        subscribeSignal({ get: () => context.scopes.page() }, reset),
        subscribeSignal(rowAvailable, observe),
      )
    },
    open(month) {
      if (saving.get()) return
      reset()
      const scope = context.scopes.page()
      if (scope?.key !== HilosPages.CHANGE_LOG_ARCHIVE || month === '') return

      const entry = batches.controller.rows
        .get()
        .find(({ row }) => row?.month === month)
      if (entry === undefined) return
      const fresh = source.open(entry.rowKey)
      if (fresh === null) return
      if (fresh.month !== month || !canReturnBatch(fresh)) {
        source.close()
        return
      }

      openedScope = scope
      target.set({
        month: fresh.month,
        label: formatChangeLogBatchMonth(fresh),
        records: formatChangeLogBatchEntries(fresh),
        weight: formatChangeLogBatchWeight(fresh),
      })
      openState.set(true)
    },
    async submit(run) {
      const captured = target.get()
      if (captured === null || !canSubmit.get()) return
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(
          context.actions.dispatch(HILOS_CHANGE_LOG_BATCH_RETURN_ACTION, {
            month: captured.month,
          }),
        )
        if (
          generation === attempt &&
          openedScope === context.scopes.page() &&
          success
        )
          reset()
      } finally {
        if (generation === attempt) saving.set(false)
      }
    },
    close() {
      if (!saving.get()) reset()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      reset()
    },
  }
}
