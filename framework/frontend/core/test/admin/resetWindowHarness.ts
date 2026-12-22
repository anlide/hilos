import { describe, expect, it, vi } from 'vitest'
import { type HilosRowDelete } from '../../src/conflict/rowDelete.js'
import { type HilosActionRun } from '../../src/conflict/rowEditSession.js'
import { type ActionHandle } from '../../src/connection/actionLifecycle.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../../src/state/signal.js'
import { type TableViewportController } from '../../src/table/TableViewportController.js'
import { deferred } from '../status/fixtures.js'

export function confirmationHarness(page: string) {
  const scopes = new ScopeManager()
  scopes.openPage(page)
  const handle = {} as ActionHandle
  const send = vi.fn<(...args: string[]) => ActionHandle>(() => handle)
  const replies: Array<(success: boolean) => void> = []
  const run = vi.fn<HilosActionRun>(() => {
    const reply = deferred<boolean>()
    replies.push(reply.resolve)

    return reply.promise
  })

  return { scopes, send, handle, run, replies }
}

export function focusTable<R extends { key: string }>(
  live: ReadonlySignal<R | undefined>,
): TableViewportController<R> {
  const focused = createSignal(false)
  return {
    focusRow(key: string) {
      const row = live.get()
      if (row?.key !== key) return null
      focused.set(true)

      return row
    },
    focusedRow: computedSignal(() => (focused.get() ? live.get() : undefined)),
    releaseFocus: () => focused.set(false),
  } as unknown as TableViewportController<R>
}

interface ResetScenario<R> {
  readonly page: string
  readonly key?: string
  readonly initial: R
  readonly edited: R
  readonly fallback: R
  readonly copy: string
  readonly args: readonly string[]
  create(
    context: ReturnType<typeof confirmationHarness>,
    live: ReadonlySignal<R | undefined>,
  ): Omit<HilosRowDelete<R>, 'submit'> & {
    readonly shown: ReadonlySignal<R | null>
    submit(run: HilosActionRun): Promise<void>
  }
}

export function describeResetWindow<R>(
  name: string,
  scenario: ResetScenario<R>,
) {
  const { page, key, initial, edited, fallback, copy, args, create } = scenario
  function setup() {
    const context = confirmationHarness(page)
    const live = createSignal<R | undefined>(initial)
    const reset = create(context, live)
    reset.start()

    return { ...context, live, reset }
  }

  describe(name, () => {
    it('opens only while the saved value offers a reset', async () => {
      const { live, reset, send, run } = setup()
      live.set(fallback)
      expect(reset.open(key)).toBe(false)
      expect(reset.shown.get()).toBeNull()
      await reset.submit(run)
      expect(send).not.toHaveBeenCalled()
      live.set(initial)
      expect(reset.open(key)).toBe(true)
      expect(reset.shown.get()).toBe(initial)
    })

    it.each([true, false])(
      'holds the last live value through its own reset echo (success: %s)',
      async (success) => {
        const { live, reset, send, handle, run, replies } = setup()
        expect(reset.open(key)).toBe(true)
        live.set(edited)
        expect(reset.shown.get()).toBe(edited)
        expect(reset.canSubmit.get()).toBe(true)

        const submitted = reset.submit(run)
        expect(send).toHaveBeenCalledWith(...args)
        expect(run).toHaveBeenCalledWith(handle)
        live.set(fallback)
        expect(reset.saving.get()).toBe(true)
        expect(reset.shown.get()).toBe(edited)
        expect(reset.notice.get()).toBeNull()
        expect(reset.submitAvailable.get()).toBe(true)
        expect(reset.canSubmit.get()).toBe(false)
        await reset.submit(run)
        reset.close()
        expect(send).toHaveBeenCalledTimes(1)
        expect(reset.shown.get()).toBe(edited)

        replies[0]!(success)
        await submitted
        expect(reset.saving.get()).toBe(false)
        if (success) {
          expect(reset.openState.get()).toBe(false)
          expect(reset.shown.get()).toBeNull()
          return
        }

        expect(reset.openState.get()).toBe(true)
        expect(reset.shown.get()).toBe(fallback)
        expect(reset.notice.get()).toEqual({ kind: 'deleted', text: copy })
        live.set(initial)
        expect(reset.shown.get()).toBe(initial)
        expect(reset.notice.get()).toEqual({ kind: 'deleted', text: copy })
        expect(reset.canSubmit.get()).toBe(false)
        reset.close()
        expect(reset.shown.get()).toBeNull()
        expect(reset.open(key)).toBe(true)
        expect(reset.canSubmit.get()).toBe(true)
      },
    )

    it.each([true, false])(
      'keeps the next submission held when a previous page gets a reply (success: %s)',
      async (success) => {
        const { scopes, live, reset, run, replies } = setup()
        expect(reset.open(key)).toBe(true)
        const previous = reset.submit(run)
        scopes.openPage(page)
        expect(reset.openState.get()).toBe(false)
        expect(reset.shown.get()).toBeNull()

        live.set(edited)
        expect(reset.open(key)).toBe(true)
        const current = reset.submit(run)
        live.set(fallback)
        replies[0]!(success)
        await previous
        expect(reset.openState.get()).toBe(true)
        expect(reset.saving.get()).toBe(true)
        expect(reset.shown.get()).toBe(edited)
        expect(reset.notice.get()).toBeNull()

        replies[1]!(true)
        await current
        expect(reset.openState.get()).toBe(false)
        expect(reset.shown.get()).toBeNull()
      },
    )
  })
}
