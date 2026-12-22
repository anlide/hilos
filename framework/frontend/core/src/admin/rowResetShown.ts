import { type ActionHandle } from '../connection/actionLifecycle.js'
import { type HilosRowDelete } from '../conflict/rowDelete.js'
import { type HilosActionRun } from '../conflict/rowEditSession.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../state/signal.js'

/**
 * Follow the live value until a reset submits, then show what the person confirmed.
 *
 * @param window The reset window's state.
 * @param live The live row while the window holds its target.
 */
export function createHilosRowResetShown<R>(
  window: Pick<HilosRowDelete<R>, 'openState' | 'saving' | 'target'>,
  live: ReadonlySignal<R | undefined>,
) {
  const held = createSignal<R | null>(null)
  let stopWatching: Unsubscribe | undefined
  const shown = computedSignal(() => {
    if (!window.openState.get()) return null

    return window.saving.get()
      ? (held.get() ?? window.target.get())
      : (live.get() ?? window.target.get())
  })

  function release(): void {
    stopWatching?.()
    stopWatching = undefined
    held.set(null)
  }

  function hold(): Unsubscribe {
    stopWatching?.()
    const stop = subscribeSignal(window.openState, (open) => {
      if (!open) release()
    })
    stopWatching = stop
    held.set(live.get() ?? window.target.get())

    // A reply can arrive after navigation and another reset submission.
    return () => {
      if (stopWatching === stop) release()
    }
  }

  return { shown, hold, release }
}

/**
 * Give a reset window its displayed row and bind its action to submit.
 *
 * @param window The confirmation over the reset target.
 * @param live The live row from the confirmation's source.
 * @param send The reset action for the captured target.
 */
export function withHilosRowResetShown<R>(
  window: HilosRowDelete<R>,
  live: ReadonlySignal<R | undefined>,
  send: (target: R) => ActionHandle,
) {
  const { shown, hold } = createHilosRowResetShown(window, live)

  return {
    ...window,
    shown,
    async submit(run: HilosActionRun): Promise<void> {
      if (!window.canSubmit.get()) return
      const release = hold()
      try {
        await window.submit(send, run)
      } finally {
        release()
      }
    },
  }
}
