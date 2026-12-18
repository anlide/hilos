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
  type Unsubscribe,
} from '../../state/signal.js'
import {
  type HilosChangeLogBatchesRow,
  type HilosChangeLogBatchesTable,
} from './hilosChangeLogBatches.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

interface BatchConfirmationOptions<Target> {
  readonly action: string
  readonly gone: string
  readonly isEligible: (row: HilosChangeLogBatchesRow) => boolean
  readonly projectTarget: (row: HilosChangeLogBatchesRow) => Target
}

/** Hold one Archive batch in focus and wait for this confirmation's tracked reply. */
export function createHilosChangeLogBatchConfirmation<
  Target extends { readonly month: string },
>(
  context: HilosChangeLogReceiptContext,
  batches: HilosChangeLogBatchesTable,
  { action, gone, isEligible, projectTarget }: BatchConfirmationOptions<Target>,
) {
  const source = hilosTableRowEditSource(
    batches.controller,
    (row) => row.rowKey,
  )
  const openState = createSignal(false)
  const target = createSignal<Target | null>(null)
  const saving = createSignal(false)
  const notice = createSignal<{ kind: 'deleted'; text: string } | null>(null)
  let openedScope: Scope | undefined
  let generation = 0
  const teardown: Unsubscribe[] = []

  const rowAvailable = computedSignal(() => {
    const live = source.live.get()
    return (
      live !== undefined &&
      live.month === target.get()?.month &&
      isEligible(live)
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
        text: gone,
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
    open(month: string) {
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
      if (fresh.month !== month || !isEligible(fresh)) {
        source.close()
        return
      }

      openedScope = scope
      target.set(projectTarget(fresh))
      openState.set(true)
    },
    async submit(run: HilosActionRun) {
      const captured = target.get()
      if (captured === null || !canSubmit.get()) return
      const attempt = generation
      saving.set(true)
      try {
        const success = await run(
          context.actions.dispatch(action, {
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
      // A request in flight does not hold the window: a page change closes it,
      // and its reply belongs to this opening only.
      reset()
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
      reset()
    },
  }
}
