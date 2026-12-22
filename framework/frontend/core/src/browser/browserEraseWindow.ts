import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../conflict/rowDelete.js'
import {
  hilosSignalRowEditSource,
  type HilosActionRun,
} from '../conflict/rowEditSession.js'
import {
  ActionError,
  type ActionLifecycle,
} from '../connection/actionLifecycle.js'
import { type HilosConnection } from '../connection/HilosConnection.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'
import { type HilosBrowserValue } from './browserValue.js'
import { BROWSER_ERASE_ACTION, eraseBrowserValues } from './browserValues.js'

/** Words used by the browser erase confirmation. */
export const HILOS_BROWSER_ERASE_COPY = {
  refusalTitle: "Couldn't erase this browser's session",
} as const

/** The browser values named by the confirmation on open. */
export interface HilosBrowserEraseTarget {
  readonly labels: readonly string[]
}

/** The inputs to erasing the values and ending this browser's session. */
export interface HilosBrowserEraseWindowOptions {
  readonly actions: Pick<ActionLifecycle, 'dispatch'>
  readonly connection: Pick<
    HilosConnection,
    'sessionCookieName' | 'sessionCookieDomain' | 'forgetProtectedModePass'
  >
  readonly values: ReadonlySignal<readonly HilosBrowserValue[]>
}

/** The confirmation and the result shown on the Privacy page. */
export interface HilosBrowserEraseWindow extends Omit<
  HilosRowDelete<HilosBrowserEraseTarget>,
  'open' | 'submit'
> {
  readonly swept: ReadonlySignal<readonly string[] | null>
  readonly refusal: ReadonlySignal<string | null>
  open(): boolean
  submit(run: HilosActionRun): Promise<void>
}

interface EraseAttempt {
  readonly target: HilosBrowserEraseTarget
  swept: readonly string[]
  refusal: string | null
}

/**
 * Confirm a local sweep followed by the tracked action that ends the session.
 *
 * @param options The values to sweep and the context of this browser's session.
 */
export function createHilosBrowserEraseWindow({
  actions,
  connection,
  values,
}: HilosBrowserEraseWindowOptions): HilosBrowserEraseWindow {
  let declarations: readonly HilosBrowserValue[] = []
  let latestAttempt: EraseAttempt | null = null
  const report = createSignal<EraseAttempt | null>(null)
  const remove = createHilosRowDelete({
    source: hilosSignalRowEditSource({ get: () => true }),
    capture: () => ({ labels: declarations.map(({ label }) => label) }),
    words: { deleted: HILOS_BROWSER_ERASE_COPY.refusalTitle },
  })

  return {
    ...remove,
    swept: computedSignal(() => report.get()?.swept ?? null),
    refusal: computedSignal(() => report.get()?.refusal ?? null),
    open() {
      if (remove.saving.get()) return false
      declarations = [...values.get()]
      report.set(null)
      return remove.open()
    },
    async submit(run) {
      const target = remove.target.get()
      if (target === null) return
      const attempt: EraseAttempt = { target, swept: [], refusal: null }
      await remove.submit(
        () => {
          const previous =
            latestAttempt?.target === target ? latestAttempt.swept : []
          const labels = new Set(previous)
          for (const label of eraseBrowserValues(declarations, connection)) {
            labels.add(label)
          }
          connection.forgetProtectedModePass()
          attempt.swept = [...new Set(target.labels)].filter((label) =>
            labels.has(label),
          )
          latestAttempt = attempt
          report.set(null)
          return actions.dispatch(BROWSER_ERASE_ACTION, {})
        },
        async (handle) => {
          // The tracked action belongs to the opening. The page report follows
          // the handle even if session rotation closes that opening mid-flight.
          const refusal = handle.done.then(
            () => null,
            (error: unknown) =>
              error instanceof ActionError
                ? error.message
                : 'The action failed.',
          )
          await run(handle)
          attempt.refusal = await refusal
          return attempt.refusal === null
        },
      )
      if (
        latestAttempt === attempt &&
        (attempt.refusal === null || remove.target.get() !== target)
      ) {
        report.set(attempt)
      }
    },
    close() {
      const target = remove.target.get()
      if (target === null || remove.saving.get()) return
      if (latestAttempt?.target === target) report.set(latestAttempt)
      remove.close()
    },
  }
}
