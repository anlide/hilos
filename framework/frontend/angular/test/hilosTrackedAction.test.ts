import {
  ActionError,
  createSignal,
  hilosToasts,
  type ActionHandle,
  type ActionResult,
} from '@hilos/core/base'
import { afterEach, describe, expect, it } from 'vitest'

import { createHilosTrackedAction } from '../src/hilosTrackedAction.js'

/**
 * A handle whose reply the test settles by hand.
 *
 * @param done The reply the handle settles with.
 */
function handle(done: Promise<ActionResult>): ActionHandle {
  return { requestId: '1', loading: createSignal(false), done }
}

/** A reply the test refuses after the opening has moved on. */
function lateRefusal(): {
  readonly done: Promise<ActionResult>
  refuse(): void
} {
  let refuse = (): void => {}
  const done = new Promise<ActionResult>((_resolve, reject) => {
    refuse = () => reject(new ActionError('rule_add', 'fail', 'Refused.'))
  })
  return { done, refuse }
}

describe('createHilosTrackedAction', () => {
  afterEach(() => {
    hilosToasts.clear()
  })

  it('keeps the refusal of the current opening on its plate, without a toast', async () => {
    const action = createHilosTrackedAction({
      toast: false,
      isCurrent: () => true,
    })
    const reply = lateRefusal()
    const run = action.run(handle(reply.done))
    reply.refuse()

    expect(await run).toBe(false)
    expect(action.error()).toBe('Refused.')
    expect(action.failure()?.outcome).toBe('fail')
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('toasts the refusal of an opening that is gone and draws no plate for it (HIL-2657)', async () => {
    let current = true
    const action = createHilosTrackedAction({
      toast: false,
      isCurrent: () => current,
    })
    const reply = lateRefusal()
    const run = action.run(handle(reply.done))
    current = false
    reply.refuse()

    expect(await run).toBe(false)
    expect(action.error()).toBeNull()
    expect(action.failure()).toBeNull()
    expect(action.busy()).toBe(false)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => ({ message, severity })),
    ).toEqual([{ message: 'Refused.', severity: 'error' }])
  })

  it('leaves the success of an opening that is gone to the caller', async () => {
    const action = createHilosTrackedAction({
      toast: false,
      isCurrent: () => false,
    })

    expect(
      await action.run(handle(Promise.resolve({ message: 'Saved.' }))),
    ).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])
  })
})
