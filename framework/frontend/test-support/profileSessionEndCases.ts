import {
  ActionError,
  createSignal,
  PROFILE_SESSION_END_ACTION,
  PROFILE_SESSIONS_END_OTHERS_ACTION,
  type ActionResult,
  type HilosProfileSession,
  type HilosProfileSessionActions,
} from '@hilos/core/base'
import type * as Vitest from 'vitest'

interface ProfileSessionEndView {
  change(change: () => void): Promise<void>
  setSessions(sessions: readonly HilosProfileSession[]): Promise<void>
}

interface ProfileSessionEndFixtures {
  readonly current: HilosProfileSession
  readonly impersonated: HilosProfileSession
  readonly other: HilosProfileSession
  readonly another: HilosProfileSession
}

function dialog(): HTMLElement | null {
  return document.querySelector('[role="dialog"]')
}

function byId<T extends HTMLElement = HTMLElement>(id: string): T {
  const found = document.querySelector<T>(`[data-id="${id}"]`)
  if (found === null) throw new Error(`Missing ${id}`)
  return found
}

function cancelButton(): HTMLButtonElement {
  const cancel = Array.from(dialog()?.querySelectorAll('button') ?? []).find(
    (button) => button.textContent?.trim() === 'Cancel',
  )
  if (cancel === undefined) throw new Error('Missing Cancel')
  return cancel
}

/**
 * Register the session-loss and early-echo cases against a real profile view.
 *
 * @param runner The Vitest instance that owns the component test.
 * @param fixtures The current, impersonated, and two ordinary other sessions.
 * @param mount Mount the profile with the supplied list and tracked commands.
 *   The adapter flushes after a change or replacement and owns view cleanup.
 */
export function registerProfileSessionEndCases(
  runner: Pick<typeof Vitest, 'it' | 'expect' | 'vi'>,
  { current, impersonated, other, another }: ProfileSessionEndFixtures,
  mount: (
    sessions: readonly HilosProfileSession[],
    actions: HilosProfileSessionActions,
  ) => ProfileSessionEndView | Promise<ProfileSessionEndView>,
): void {
  const { it, expect, vi } = runner
  const remaining = [current, impersonated]
  const initial = [...remaining, other]
  const refusal = 'Try again later'
  const countId = 'profile-sessions-end-others-count'

  const windows = [
    {
      title: `End session #${other.id}`,
      opener: 'profile-session-revoke',
      prefix: 'profile-session-end',
      label: 'End',
      notice: 'This session has already ended',
      action: PROFILE_SESSION_END_ACTION,
      args: [other.id],
    },
    {
      title: 'Sign out everywhere else',
      opener: 'profile-sessions-end-others',
      prefix: 'profile-sessions-end-others',
      label: 'Sign out',
      notice: 'Your other sessions have already ended',
      action: PROFILE_SESSIONS_END_OTHERS_ACTION,
      args: [],
    },
  ]

  function mountWithReplies() {
    const replies: Array<{
      resolve(result: ActionResult): void
      reject(error: ActionError): void
    }> = []
    function hold() {
      const done = new Promise<ActionResult>((resolve, reject) => {
        replies.push({ resolve, reject })
      })
      return {
        requestId: `end-session-${replies.length}`,
        loading: createSignal(false),
        done,
      }
    }

    const endSession = vi.fn<HilosProfileSessionActions['endSession']>(hold)
    const endOtherSessions = vi.fn(hold)
    return {
      view: mount(initial, { endSession, endOtherSessions }),
      replies,
      endSession,
      endOtherSessions,
    }
  }

  it.each(windows)(
    'keeps $title blocked after the target disappears and returns',
    async ({ opener, prefix, title, label, notice, action }) => {
      const { view: mounted, replies } = mountWithReplies()
      const view = await mounted
      const confirm = () => byId<HTMLButtonElement>(`${prefix}-confirm`)
      const bulk = action === PROFILE_SESSIONS_END_OTHERS_ACTION
      await view.change(() => byId(opener).click())

      const openDialog = dialog()
      expect(openDialog?.getAttribute('aria-modal')).toBe('true')
      expect(openDialog?.getAttribute('aria-label')).toBe(title)
      const slot = byId(`${prefix}-notice-slot`)
      expect(slot.closest('[role="dialog"]')).toBe(openDialog)
      expect(slot.getAttribute('role')).toBe('status')
      expect(slot.getAttribute('aria-live')).toBe('polite')
      expect(byId(`${prefix}-notice-idle`).getAttribute('aria-hidden')).toBe(
        'true',
      )
      expect(slot.textContent?.trim()).toBe('')
      expect(confirm().disabled).toBe(false)
      if (bulk) {
        expect(byId(countId).textContent?.trim()).toBe('1')
        await view.setSessions([...remaining, other, another])
        expect(byId(countId).textContent?.trim()).toBe('2')
        await view.setSessions([...remaining, another])
        expect(byId(countId).textContent?.trim()).toBe('1')
        expect(confirm().disabled).toBe(false)
      }

      await view.setSessions(remaining)
      if (bulk) expect(byId(countId).textContent?.trim()).toBe('0')
      expect(dialog()).toBe(openDialog)
      expect(dialog()?.getAttribute('aria-label')).toBe(title)
      expect(byId(`${prefix}-notice-slot`)).toBe(slot)
      expect(byId(`${prefix}-notice`).closest('[role="status"]')).toBe(slot)
      expect(slot.textContent).toContain(notice)
      expect(
        openDialog?.querySelector('[role="alert"]')?.textContent?.trim(),
      ).toBe('')
      expect(confirm().textContent?.trim()).toBe(label)
      expect(confirm().disabled).toBe(true)
      expect(cancelButton().disabled).toBe(false)
      await view.change(() => confirm().click())
      expect(replies).toHaveLength(0)

      await view.setSessions(bulk ? [...remaining, another] : initial)
      if (bulk) expect(byId(countId).textContent?.trim()).toBe('1')
      expect(slot.textContent).toContain(notice)
      expect(confirm().disabled).toBe(true)
      await view.change(() => confirm().click())
      expect(replies).toHaveLength(0)

      await view.change(() => cancelButton().click())
      expect(dialog()).toBeNull()
      await view.change(() => byId(opener).click())
      expect(byId(`${prefix}-notice-slot`).textContent?.trim()).toBe('')
      expect(confirm().disabled).toBe(false)
    },
  )

  it.each(windows)(
    'holds $title through its own early list update until the reply',
    async ({ opener, prefix, title, notice, action, args }) => {
      const {
        view: mounted,
        replies,
        endSession,
        endOtherSessions,
      } = mountWithReplies()
      const view = await mounted
      const confirm = () => byId<HTMLButtonElement>(`${prefix}-confirm`)
      const bulk = action === PROFILE_SESSIONS_END_OTHERS_ACTION
      const sent = bulk ? endOtherSessions : endSession
      await view.change(() => byId(opener).click())
      const openDialog = dialog()!
      const slot = byId(`${prefix}-notice-slot`)
      const errorSlot = byId(`${prefix}-error-slot`)
      const body = errorSlot.closest('fieldset')
      const close = byId<HTMLButtonElement>('modal-close')
      expect(body?.disabled).toBe(false)

      await view.change(() => {
        confirm().click()
        confirm().click()
      })
      expect(sent.mock.calls).toEqual([args])
      expect(replies).toHaveLength(1)
      await view.setSessions(remaining)

      expect(dialog()).toBe(openDialog)
      expect(dialog()?.getAttribute('aria-label')).toBe(title)
      if (bulk) expect(byId(countId).textContent?.trim()).toBe('0')
      expect(slot.textContent?.trim()).toBe('')
      expect(confirm().getAttribute('aria-busy')).toBe('true')
      expect(body?.disabled).toBe(true)
      expect(cancelButton().disabled).toBe(true)
      expect(close.disabled).toBe(true)
      await view.change(() => {
        close.click()
        cancelButton().click()
        openDialog.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        )
        openDialog.click()
      })
      expect(dialog()).toBe(openDialog)
      expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1)
      expect(replies).toHaveLength(1)

      await view.change(() =>
        replies[0]!.reject(new ActionError(action, 'fail', refusal)),
      )
      expect(dialog()).toBe(openDialog)
      expect(byId(`${prefix}-error-slot`)).toBe(errorSlot)
      expect(errorSlot.closest('fieldset')).toBe(body)
      expect(body?.disabled).toBe(false)
      expect(close.disabled).toBe(false)
      expect(cancelButton().disabled).toBe(false)
      expect(confirm().disabled).toBe(true)
      expect(openDialog.querySelectorAll('[role="alert"]')).toHaveLength(1)
      expect(errorSlot.getAttribute('role')).toBe('alert')
      const error = byId(`${prefix}-error`)
      expect(error.closest('[role="alert"]')).toBe(errorSlot)
      expect(error.textContent).toContain(refusal)
      expect(slot.textContent).toContain(notice)

      await view.change(() => cancelButton().click())
      await view.setSessions(initial)
      await view.change(() => byId(opener).click())
      await view.change(() => confirm().click())
      expect(sent.mock.calls).toEqual([args, args])
      await view.setSessions(remaining)
      expect(byId(`${prefix}-notice-slot`).textContent?.trim()).toBe('')
      await view.change(() => replies[1]!.resolve({}))
      expect(dialog()).toBeNull()
    },
  )
}
