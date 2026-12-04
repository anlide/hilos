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
  formatChangeLogBatchMonth,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogBatchesTable,
} from './hilosChangeLogBatches.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

/** Tracked Archive page action that sends a returned batch back to the archive. */
export const HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION =
  'hilos_change_log_batch_send_back'

/** Words shared by the send-back confirmation and its opener. */
export const HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY = {
  open: 'Send back',
  title: (month: string) => `Send ${month} back to the archive`,
  body: 'The batch stays in the database at your word. Send it back and the nightly transfer moves it by the retention rule — it then disappears from the feed and table history again.',
  note: 'In the archive it stays whole: you can return it at any time.',
  cancel: 'Keep in the database',
  confirm: 'Send back',
  refusalTitle: "Couldn't send the month back",
  gone: 'This month can no longer be sent back.',
} as const

/** The receipt month and its label when the confirmation opens. */
export interface HilosChangeLogBatchSendBackTarget {
  readonly month: string
  readonly label: string
}

/** A send-back confirmation bound to the Archive page and one focused batch. */
export interface HilosChangeLogBatchSendBack {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosChangeLogBatchSendBackTarget | null>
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

function canSendBackBatch(row: HilosChangeLogBatchesRow): boolean {
  return row.state === 'returned' && row.canSendBack
}

/** Follow a returned batch in focus and wait for the tracked acknowledgment. */
export function createHilosChangeLogBatchSendBack(
  context: HilosChangeLogReceiptContext,
  batches: HilosChangeLogBatchesTable,
): HilosChangeLogBatchSendBack {
  const source = hilosTableRowEditSource(
    batches.controller,
    (row) => row.rowKey,
  )
  const openState = createSignal(false)
  const target = createSignal<HilosChangeLogBatchSendBackTarget | null>(null)
  const saving = createSignal(false)
  const notice =
    createSignal<ReturnType<HilosChangeLogBatchSendBack['notice']['get']>>(null)
  let openedScope: Scope | undefined
  let generation = 0
  const teardown: Unsubscribe[] = []

  const rowAvailable = computedSignal(() => {
    const live = source.live.get()
    return (
      live !== undefined &&
      live.month === target.get()?.month &&
      canSendBackBatch(live)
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
        text: HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY.gone,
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
      if (fresh.month !== month || !canSendBackBatch(fresh)) {
        source.close()
        return
      }

      openedScope = scope
      target.set({
        month: fresh.month,
        label: formatChangeLogBatchMonth(fresh),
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
          context.actions.dispatch(HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION, {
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
