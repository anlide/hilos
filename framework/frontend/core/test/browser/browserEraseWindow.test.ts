// @vitest-environment node
import { afterEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import {
  ActionError,
  BROWSER_ERASE_ACTION,
  createHilosBrowserEraseWindow,
  createHilosConnection,
  createSignal,
  type ActionHandle,
  type HilosBrowserValue,
} from '../../src/base/index.js'
import { turnThePage } from '../routing/turnThePage.js'
import { deferred } from '../status/fixtures.js'

const first: HilosBrowserValue = {
  store: 'local',
  key: 'first',
  label: 'View choices',
}
const second: HilosBrowserValue = {
  store: 'local',
  key: 'second',
  label: 'Editor settings',
}
const duplicate: HilosBrowserValue = {
  store: 'local',
  key: 'duplicate',
  label: second.label,
}
const refusal = 'The session could not be ended.'

function setup() {
  const { actions } = createHilosConnection({ url: 'ws://test/ws' })
  const values = createSignal([first, second, duplicate])
  const forgetProtectedModePass = vi.fn()
  const dispatch = vi.spyOn(actions, 'dispatch')
  const erase = createHilosBrowserEraseWindow({
    actions,
    connection: {
      sessionCookieName: undefined,
      sessionCookieDomain: undefined,
      forgetProtectedModePass,
    },
    values,
  })
  const removeItem = vi.fn<(key: string) => void>()
  vi.stubGlobal('localStorage', { removeItem })
  erase.start()
  onTestFinished(erase.dispose)

  function nextReply() {
    const reply = deferred<Error | null>()
    dispatch.mockReturnValueOnce({
      requestId: 'erase',
      loading: createSignal(false),
      done: reply.promise.then((error) => {
        if (error !== null) throw error
        return {}
      }),
    })
    return reply.resolve
  }
  const run = vi.fn((handle: ActionHandle) =>
    handle.done.then(
      () => true,
      (error: unknown) => {
        expect(error).toEqual(expect.any(Error))
        return false
      },
    ),
  )
  return {
    erase,
    values,
    dispatch,
    forgetProtectedModePass,
    removeItem,
    nextReply,
    run,
  }
}

afterEach(() => vi.unstubAllGlobals())

describe('browser erase confirmation', () => {
  it('can import the public entry and open on the server', async () => {
    expect(typeof globalThis.window).toBe('undefined')
    expect(typeof globalThis.document).toBe('undefined')
    vi.resetModules()
    const { createHilosBrowserEraseWindow: createWindow } =
      await import('../../src/base/index.js')
    const erase = createWindow({
      actions: { dispatch: vi.fn() },
      connection: {
        sessionCookieName: undefined,
        sessionCookieDomain: undefined,
        forgetProtectedModePass: vi.fn(),
      },
      values: createSignal([first]),
    })
    expect(erase.open()).toBe(true)
    expect(erase.target.get()).toEqual({ labels: [first.label] })
    erase.dispose()
  })

  it('sweeps and forgets the in-memory pass before dispatch, then waits for the reply', async () => {
    const {
      erase,
      values,
      dispatch,
      forgetProtectedModePass,
      removeItem,
      nextReply,
      run,
    } = setup()
    const finish = nextReply()
    expect(erase.open()).toBe(true)
    expect(erase.target.get()?.labels).toEqual([
      first.label,
      second.label,
      duplicate.label,
    ])
    values.set([first])
    const submitted = erase.submit(run)

    expect(removeItem.mock.calls).toEqual([
      [first.key],
      [second.key],
      [duplicate.key],
    ])
    expect(removeItem).toHaveBeenCalledBefore(forgetProtectedModePass)
    expect(forgetProtectedModePass).toHaveBeenCalledBefore(dispatch)
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(BROWSER_ERASE_ACTION, {})
    erase.close()
    expect(erase.open()).toBe(false)
    expect(erase.openState.get()).toBe(true)
    expect(erase.swept.get()).toBeNull()
    expect(erase.saving.get()).toBe(true)
    finish(null)
    await submitted
    expect(erase.openState.get()).toBe(false)
    expect(erase.swept.get()).toEqual([first.label, second.label])
    expect(erase.refusal.get()).toBeNull()
  })

  it('leaves a refusal in the open window and combines a successful retry in declaration order', async () => {
    const { erase, removeItem, nextReply, run } = setup()
    removeItem.mockImplementation((key) => {
      if (key === first.key) throw new Error('Storage unavailable')
    })
    erase.open()
    const refuse = nextReply()
    const submitted = erase.submit(run)
    refuse(new ActionError(BROWSER_ERASE_ACTION, 'fail', refusal))
    await submitted
    expect(erase.openState.get()).toBe(true)
    expect(erase.canSubmit.get()).toBe(true)
    expect(erase.swept.get()).toBeNull()
    expect(erase.refusal.get()).toBeNull()

    removeItem.mockImplementation((key) => {
      if (key !== first.key) throw new Error('Storage unavailable')
    })
    const succeed = nextReply()
    const retried = erase.submit(run)
    expect(erase.swept.get()).toBeNull()
    succeed(null)
    await retried
    expect(erase.openState.get()).toBe(false)
    expect(erase.swept.get()).toEqual([first.label, second.label])
    expect(erase.refusal.get()).toBeNull()
  })

  it('reports the local sweep and server words when canceling a refused attempt', async () => {
    const { erase, dispatch, nextReply, run } = setup()
    erase.open()
    erase.close()
    await erase.submit(run)
    expect(erase.swept.get()).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()

    erase.open()
    const finish = nextReply()
    const submitted = erase.submit(run)
    finish(new ActionError(BROWSER_ERASE_ACTION, 'fail', refusal))
    await submitted
    erase.close()
    expect(erase.openState.get()).toBe(false)
    expect(erase.swept.get()).toEqual([first.label, second.label])
    expect(erase.refusal.get()).toBe(refusal)

    erase.open()
    erase.close()
    expect(erase.swept.get()).toBeNull()
    expect(erase.refusal.get()).toBeNull()
  })

  it.each([
    { error: null, reported: null },
    {
      error: new ActionError(BROWSER_ERASE_ACTION, 'fail', refusal),
      reported: refusal,
    },
    { error: new Error('Unexpected error'), reported: 'The action failed.' },
  ])(
    'publishes the settled result after session rotation with reply $reported',
    async ({ error, reported }) => {
      const { erase, nextReply, run } = setup()
      erase.open()
      const finish = nextReply()
      const submitted = erase.submit(run)
      turnThePage('session')
      erase.close()
      expect(erase.openState.get()).toBe(false)
      expect(erase.swept.get()).toBeNull()
      expect(erase.refusal.get()).toBeNull()

      finish(error)
      await submitted
      expect(erase.swept.get()).toEqual([first.label, second.label])
      expect(erase.refusal.get()).toBe(reported)
    },
  )

  it('keeps the newer report when a request from a closed window refuses late', async () => {
    const { erase, values, nextReply, run } = setup()
    erase.open()
    const refuse = nextReply()
    const older = erase.submit(run)
    turnThePage('session')
    values.set([first])
    erase.open()
    const succeed = nextReply()
    const newer = erase.submit(run)
    succeed(null)
    await newer
    refuse(new ActionError(BROWSER_ERASE_ACTION, 'fail', refusal))
    await older
    expect(erase.swept.get()).toEqual([first.label])
    expect(erase.refusal.get()).toBeNull()
  })
})
