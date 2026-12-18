import { signal } from '@angular/core'
import {
  createHilosTrackedAction,
  type HilosTrackedAction,
} from '@hilos/angular/base'
import {
  hilosToasts,
  subscribeSignal,
  type ActionHandle,
  type ReadonlySignal,
} from '@hilos/core/base'

/**
 * Keep each opening's inline refusal and success toast in its own lifetime; a
 * refusal that settles after its opening is gone is toasted instead.
 */
export function createContactsDialogAction() {
  const newAction = (): HilosTrackedAction => {
    const runner: HilosTrackedAction = createHilosTrackedAction({
      toast: false,
      isCurrent: () => action() === runner,
    })
    return runner
  }
  const action = signal(newAction())
  const reset = () => action.set(newAction())

  return {
    action: action.asReadonly(),
    bind(opened: ReadonlySignal<boolean>): () => void {
      const stop = subscribeSignal(opened, reset)
      return () => {
        stop()
        reset()
      }
    },
    async run(handle: ActionHandle): Promise<boolean> {
      const attempt = action()
      const success = await attempt.run(handle)
      if (success) {
        const { message } = await handle.done
        if (action() === attempt && message) {
          hilosToasts.push(message, { severity: 'success' })
        }
      }
      return success
    },
  }
}
