import {
  ActionError,
  bindTimeZoneState,
  createSignal,
  hilosToasts,
  PROFILE_SESSION_END_ACTION,
  PROFILE_SESSIONS_END_OTHERS_ACTION,
  type ActionHandle,
  type HilosConnection,
  type HilosProfileSession,
  type HilosProfileSessionActions,
} from '@hilos/core/base'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'

import { bindReader } from '../../../core/test/format/readerFixture.js'
import { turnThePage } from '../../../test-support/pageTurnFixtures.js'
import { registerProfileSessionEndCases } from '../../../test-support/profileSessionEndCases.js'
import { hilosTakeoverViewOnlyKey } from '../hilosAdminViewMode.js'
import HilosProfileSessions from './HilosProfileSessions.vue'

let releaseTimeZone: (() => void) | undefined

afterEach(() => {
  releaseTimeZone?.()
  releaseTimeZone = undefined
  hilosToasts.clear()
  vi.restoreAllMocks()
  document.body.innerHTML = ''
  document.body.classList.remove('modal-open')
})
enableAutoUnmount(afterEach)

function byId(id: string): HTMLElement {
  const found = document.querySelector<HTMLElement>(`[data-id="${id}"]`)
  if (!found) throw new Error(`Missing ${id}`)
  return found
}

// The fieldset the modal stands its body in; a request in flight disables it.
function bodyLock(): HTMLFieldSetElement | null {
  return document.querySelector('[data-id="modal"] .modal-body > fieldset')
}

/** The window's Cancel: the plain button of its footer. */
function cancelButton(): HTMLButtonElement {
  const found = document.querySelector<HTMLButtonElement>(
    '[data-id="modal"] .modal-footer .btn-secondary',
  )
  if (!found) throw new Error('Missing Cancel')
  return found
}

function makeSession(
  id: number,
  options: { current?: boolean; impersonated?: boolean } = {},
): HilosProfileSession {
  return {
    id,
    deviceName: `Device ${id}`,
    browserTimeZone: null,
    createdAt: 1790762400000,
    lastSeenAt: 1790762400000,
    expiresAt: 1793354400000,
    current: options.current ?? false,
    impersonated: options.impersonated ?? false,
    tabs: [],
  }
}

function makeTab(
  acceptKey: string,
  options: { current?: boolean; connectedAt?: number } = {},
): HilosProfileSession['tabs'][number] {
  return {
    acceptKey,
    connectedAt: options.connectedAt ?? 1790762400000,
    current: options.current ?? false,
  }
}

function makeHandle(promise: Promise<unknown>): ActionHandle {
  return {
    requestId: 'req-1',
    done: promise as Promise<{ message?: string; reply?: unknown }>,
    loading: createSignal(false),
  }
}

function setup(
  initialSessions: readonly HilosProfileSession[] = [
    makeSession(1, { current: true }),
    makeSession(2),
  ],
  endOtherResult: () => Promise<unknown> = () =>
    Promise.resolve({ reply: null }),
  endSessionResult: (id: number) => Promise<unknown> = () =>
    Promise.resolve({ reply: null }),
) {
  const sessions = ref(initialSessions)
  const endOtherSessions = vi.fn(() => makeHandle(endOtherResult()))
  const endSession = vi.fn((id: number) => makeHandle(endSessionResult(id)))
  const actions: HilosProfileSessionActions = {
    endSession,
    endOtherSessions,
  }
  const wrapper = mount(HilosProfileSessions, {
    props: {
      sessions: sessions.value,
      actions,
    },
    attachTo: document.body,
  })
  return { sessions, actions, endOtherSessions, endSession, wrapper }
}

describe('HilosProfileSessions (Vue)', () => {
  registerProfileSessionEndCases(
    { it, expect, vi },
    {
      current: makeSession(1, { current: true }),
      impersonated: makeSession(2, { impersonated: true }),
      other: makeSession(3),
      another: makeSession(4),
    },
    (sessions, actions) => {
      const wrapper = mount(HilosProfileSessions, {
        props: { sessions, actions },
        attachTo: document.body,
      })
      return {
        async change(change) {
          change()
          await flushPromises()
        },
        async setSessions(sessions) {
          await wrapper.setProps({ sessions })
        },
      }
    },
  )

  it.each([
    ['Chrome on macOS', 'Europe/Kyiv', 'Chrome on macOS · Europe/Kyiv'],
    [null, 'US/Eastern', 'Unknown device · US/Eastern'],
    ['Firefox on Linux', null, 'Firefox on Linux'],
    [null, null, 'Unknown device'],
  ])(
    'shows device %s with its stored browser zone %s',
    (deviceName, browserTimeZone, caption) => {
      const { wrapper } = setup([
        { ...makeSession(1), deviceName, browserTimeZone },
      ])
      const device = wrapper.get('[data-id="profile-session-device"]')
      expect(device.text()).toBe(caption)
      expect(device.find('span.text-body-secondary').exists()).toBe(
        browserTimeZone !== null,
      )
    },
  )

  it.each([
    ['profile-session-revoke', 'profile-session-end-confirm'],
    ['profile-sessions-end-others', 'profile-sessions-end-others-confirm'],
  ])(
    'reformats numeric moments while keeping tabs and %s pending',
    async (open, confirm) => {
      let browserZone = 'Asia/Tokyo'
      const resolved = new Intl.DateTimeFormat().resolvedOptions()
      vi.spyOn(
        Intl.DateTimeFormat.prototype,
        'resolvedOptions',
      ).mockImplementation(() => ({ ...resolved, timeZone: browserZone }))
      releaseTimeZone = bindTimeZoneState({
        on: () => () => {},
      } as unknown as HilosConnection)
      let resolveAction!: () => void
      const pending = new Promise<{ reply: null }>((resolve) => {
        resolveAction = () => resolve({ reply: null })
      })
      const sessions = [
        {
          ...makeSession(1, { current: true }),
          browserTimeZone: 'US/Eastern',
          createdAt: 1767227400000,
          expiresAt: 1767313800000,
          tabs: [
            {
              acceptKey: 'tab-current',
              connectedAt: 1767227520000,
              current: true,
            },
          ],
        },
        { ...makeSession(2), lastSeenAt: 1767227460000, expiresAt: null },
      ]
      const { wrapper, endSession, endOtherSessions } = setup(
        sessions,
        () => pending,
        () => pending,
      )
      const originalSessions = wrapper.props('sessions')
      const rows = wrapper.findAll('[data-id="profile-session-row"]')
      expect(rows[0]!.text()).toContain('created 01.01.2026 09:30:00')
      expect(rows[0]!.text()).toContain('last seen now')
      expect(rows[0]!.text()).toContain('expires 02.01.2026 09:30:00')
      expect(rows[1]!.text()).toContain('last seen 01.01.2026 09:31:00')
      expect(rows[1]!.text()).toContain('expires never')
      await rows[0]!.get('[data-id="profile-session-tabs"]').trigger('click')
      const tab = byId('profile-session-tab')
      expect(tab.textContent).toContain('opened 01.01.2026 09:32:00')
      byId(open).click()
      await nextTick()
      const modal = byId('modal')
      byId(confirm).click()
      await nextTick()
      expect(bodyLock()?.disabled).toBe(true)

      browserZone = 'America/New_York'
      window.dispatchEvent(new Event('focus'))
      await nextTick()

      expect(wrapper.props('sessions')).toBe(originalSessions)
      expect(rows[0]!.text()).toContain('created 31.12.2025 19:30:00')
      expect(rows[0]!.text()).toContain('expires 01.01.2026 19:30:00')
      expect(rows[1]!.text()).toContain('last seen 31.12.2025 19:31:00')
      expect(byId('profile-session-tab')).toBe(tab)
      expect(tab.textContent).toContain('opened 31.12.2025 19:32:00')
      expect(
        rows[0]!
          .get('[data-id="profile-session-tabs"]')
          .attributes('aria-expanded'),
      ).toBe('true')
      expect(rows[0]!.get('[data-id="profile-session-device"]').text()).toBe(
        'Device 1 · US/Eastern',
      )
      expect(byId('modal')).toBe(modal)
      expect(bodyLock()?.disabled).toBe(true)
      expect(endSession).toHaveBeenCalledTimes(
        open === 'profile-session-revoke' ? 1 : 0,
      )
      expect(endOtherSessions).toHaveBeenCalledTimes(
        open === 'profile-sessions-end-others' ? 1 : 0,
      )
      resolveAction()
      await flushPromises()
      expect(document.querySelector('[data-id="modal"]')).toBeNull()
    },
  )

  it('redraws session moments in the formats of a new region without remounting', async () => {
    const reader = bindReader()
    releaseTimeZone = () => {
      reader.region(null)
      reader.release()
    }
    reader.choose('UTC')
    const { wrapper } = setup([
      {
        ...makeSession(1, { current: true }),
        createdAt: 1767227400000,
        expiresAt: 1767313800000,
        tabs: [
          makeTab('tab-current', { connectedAt: 1767227520000, current: true }),
        ],
      },
      { ...makeSession(2), lastSeenAt: 1767227460000 },
    ])
    const rows = wrapper.findAll('[data-id="profile-session-row"]')
    expect(rows[0]!.text()).toContain('created 01.01.2026 00:30:00')
    expect(rows[0]!.text()).toContain('expires 02.01.2026 00:30:00')
    expect(rows[1]!.text()).toContain('last seen 01.01.2026 00:31:00')
    await rows[0]!.get('[data-id="profile-session-tabs"]').trigger('click')
    const tab = byId('profile-session-tab')
    expect(tab.textContent).toContain('opened 01.01.2026 00:32:00')
    await rows[1]!.get('[data-id="profile-session-revoke"]').trigger('click')
    const modal = byId('modal')

    reader.region({ date: 'MM/DD/YYYY', time: 'hh:mm:ss a' })
    await nextTick()

    const redrawn = wrapper.findAll('[data-id="profile-session-row"]')
    expect(redrawn[0]!.element).toBe(rows[0]!.element)
    expect(redrawn[1]!.element).toBe(rows[1]!.element)
    expect(rows[0]!.text()).toContain('created 01/01/2026 12:30:00 AM')
    expect(rows[0]!.text()).toContain('expires 01/02/2026 12:30:00 AM')
    expect(rows[1]!.text()).toContain('last seen 01/01/2026 12:31:00 AM')
    expect(byId('profile-session-tab')).toBe(tab)
    expect(tab.textContent).toContain('opened 01/01/2026 12:32:00 AM')
    expect(
      rows[0]!
        .get('[data-id="profile-session-tabs"]')
        .attributes('aria-expanded'),
    ).toBe('true')
    expect(byId('modal')).toBe(modal)
  })

  it('opens confirmation modal without calling endOtherSessions on button click', async () => {
    const { endOtherSessions } = setup()
    expect(
      document.querySelector('[data-id="profile-sessions-end-others-confirm"]'),
    ).toBeNull()

    byId('profile-sessions-end-others').click()
    await nextTick()

    expect(
      document.querySelector('[data-id="profile-sessions-end-others-confirm"]'),
    ).not.toBeNull()
    expect(endOtherSessions).not.toHaveBeenCalled()
  })

  it('announces sign-out refusals and closes the same dialog on a successful retry', async () => {
    let rejectAction = true
    let resolvePending!: () => void
    let rejectPending!: (reason: unknown) => void
    const { endOtherSessions } = setup(
      [makeSession(1, { current: true }), makeSession(2)],
      () =>
        rejectAction
          ? Promise.reject(
              new ActionError(
                PROFILE_SESSIONS_END_OTHERS_ACTION,
                'fail',
                'Denied by policy',
              ),
            )
          : new Promise<{ reply: null }>((resolve, reject) => {
              resolvePending = () => resolve({ reply: null })
              rejectPending = reject
            }),
    )
    byId('profile-sessions-end-others').click()
    await nextTick()

    const slot = byId('profile-sessions-end-others-error-slot')
    expect(slot.getAttribute('role')).toBe('alert')
    expect(slot.getAttribute('aria-live')).toBe('assertive')
    expect(slot.closest('[role="dialog"][aria-modal="true"]')).not.toBeNull()
    expect(
      document.querySelector('[data-id="profile-sessions-end-others-error"]'),
    ).toBeNull()
    const idle = byId('profile-sessions-end-others-error-idle')
    expect(idle.getAttribute('aria-hidden')).toBe('true')
    expect(
      slot.querySelector('[data-id="profile-sessions-end-others-error"]'),
    ).toBeNull()
    expect(slot.textContent?.trim()).toBe('')

    byId('profile-sessions-end-others-confirm').click()
    await flushPromises()
    await nextTick()

    expect(endOtherSessions).toHaveBeenCalledTimes(1)
    expect(
      document.querySelector('[data-id="profile-sessions-end-others-confirm"]'),
    ).not.toBeNull()
    const visibleError = byId('profile-sessions-end-others-error')
    expect(visibleError.textContent).toContain('Denied by policy')
    expect(visibleError.hasAttribute('role')).toBe(false)
    expect(visibleError.hasAttribute('aria-live')).toBe(false)
    expect(slot.textContent).toContain('Denied by policy')
    expect(byId('profile-sessions-end-others-error-slot')).toBe(slot)

    rejectAction = false
    byId('profile-sessions-end-others-confirm').click()
    await nextTick()

    expect(
      document.querySelector('[data-id="profile-sessions-end-others-error"]'),
    ).toBeNull()
    const idleAfter = byId('profile-sessions-end-others-error-idle')
    expect(idleAfter.getAttribute('aria-hidden')).toBe('true')
    expect(
      slot.querySelector('[data-id="profile-sessions-end-others-error"]'),
    ).toBeNull()
    expect(slot.textContent?.trim()).toBe('')
    expect(byId('profile-sessions-end-others-error-slot')).toBe(slot)

    rejectPending(
      new ActionError(
        PROFILE_SESSIONS_END_OTHERS_ACTION,
        'fail',
        'Try again later',
      ),
    )
    await flushPromises()
    await nextTick()

    const nextError = byId('profile-sessions-end-others-error')
    expect(nextError.textContent).toContain('Try again later')
    expect(nextError.hasAttribute('role')).toBe(false)
    expect(nextError.hasAttribute('aria-live')).toBe(false)
    expect(slot.textContent).toContain('Try again later')
    expect(slot.textContent).not.toContain('Denied by policy')
    expect(byId('profile-sessions-end-others-error-slot')).toBe(slot)

    byId('profile-sessions-end-others-confirm').click()
    await nextTick()

    expect(endOtherSessions).toHaveBeenCalledTimes(3)
    expect(byId('profile-sessions-end-others-error-slot')).toBe(slot)
    resolvePending()
    await flushPromises()
    await nextTick()

    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })

  it('announces End session refusals and closes the same dialog on a successful retry', async () => {
    let rejectAction = true
    let resolvePending!: () => void
    let rejectPending!: (reason: unknown) => void
    const { endSession } = setup(
      [makeSession(1, { current: true }), makeSession(2)],
      () => Promise.resolve({ reply: null }),
      () =>
        rejectAction
          ? Promise.reject(
              new ActionError(
                PROFILE_SESSION_END_ACTION,
                'fail',
                'Failed to end session',
              ),
            )
          : new Promise<{ reply: null }>((resolve, reject) => {
              resolvePending = () => resolve({ reply: null })
              rejectPending = reject
            }),
    )
    byId('profile-session-revoke').click()
    await nextTick()

    const slot = byId('profile-session-end-error-slot')
    expect(slot.getAttribute('role')).toBe('alert')
    expect(slot.getAttribute('aria-live')).toBe('assertive')
    expect(slot.closest('[role="dialog"][aria-modal="true"]')).not.toBeNull()
    expect(
      document.querySelector('[data-id="profile-session-end-error"]'),
    ).toBeNull()
    const idle = byId('profile-session-end-error-idle')
    expect(idle.getAttribute('aria-hidden')).toBe('true')
    expect(
      slot.querySelector('[data-id="profile-session-end-error"]'),
    ).toBeNull()
    expect(slot.textContent?.trim()).toBe('')

    byId('profile-session-end-confirm').click()
    await flushPromises()
    await nextTick()

    expect(endSession).toHaveBeenCalledWith(2)
    expect(
      document.querySelector('[data-id="profile-session-end-confirm"]'),
    ).not.toBeNull()
    const visibleError = byId('profile-session-end-error')
    expect(visibleError.textContent).toContain('Failed to end session')
    expect(visibleError.hasAttribute('role')).toBe(false)
    expect(visibleError.hasAttribute('aria-live')).toBe(false)
    expect(slot.textContent).toContain('Failed to end session')
    expect(byId('profile-session-end-error-slot')).toBe(slot)

    rejectAction = false
    byId('profile-session-end-confirm').click()
    await nextTick()

    expect(
      document.querySelector('[data-id="profile-session-end-error"]'),
    ).toBeNull()
    const idleAfter = byId('profile-session-end-error-idle')
    expect(idleAfter.getAttribute('aria-hidden')).toBe('true')
    expect(
      slot.querySelector('[data-id="profile-session-end-error"]'),
    ).toBeNull()
    expect(slot.textContent?.trim()).toBe('')
    expect(byId('profile-session-end-error-slot')).toBe(slot)

    rejectPending(
      new ActionError(
        PROFILE_SESSION_END_ACTION,
        'fail',
        'Session is still busy',
      ),
    )
    await flushPromises()
    await nextTick()

    const nextError = byId('profile-session-end-error')
    expect(nextError.textContent).toContain('Session is still busy')
    expect(nextError.hasAttribute('role')).toBe(false)
    expect(nextError.hasAttribute('aria-live')).toBe(false)
    expect(slot.textContent).toContain('Session is still busy')
    expect(slot.textContent).not.toContain('Failed to end session')
    expect(byId('profile-session-end-error-slot')).toBe(slot)

    byId('profile-session-end-confirm').click()
    await nextTick()

    expect(endSession.mock.calls).toEqual([[2], [2], [2]])
    expect(byId('profile-session-end-error-slot')).toBe(slot)
    resolvePending()
    await flushPromises()
    await nextTick()

    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })

  it('closes modal on Cancel without calling endOtherSessions', async () => {
    const { endOtherSessions } = setup()
    byId('profile-sessions-end-others').click()
    await nextTick()

    const cancel = document.querySelector<HTMLButtonElement>(
      '.modal.show .modal-footer .btn-secondary',
    )
    expect(cancel).not.toBeNull()
    cancel?.click()
    await nextTick()

    expect(
      document.querySelector('[data-id="profile-sessions-end-others-confirm"]'),
    ).toBeNull()
    expect(endOtherSessions).not.toHaveBeenCalled()
  })

  it('disables page button when there are no other sessions to end', async () => {
    setup([makeSession(1, { current: true })])
    expect(byId('profile-sessions-end-others').hasAttribute('disabled')).toBe(
      true,
    )
  })

  it('keeps the intro and drops the cluster lag note', () => {
    const { wrapper } = setup([])
    const intro = wrapper.get('p')
    expect(intro.classes()).toEqual(['small', 'text-body-secondary'])
    expect(intro.text()).toBe(
      'A session is a browser that signed in. Its open tabs are listed inside it. Ending a session takes effect at once.',
    )
    expect(wrapper.text()).toContain('No sessions.')
    expect(wrapper.find('[data-id="profile-session-row"]').exists()).toBe(false)
    expect(wrapper.find('.alert').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('can lag behind')
    expect(wrapper.get('section').attributes('aria-label')).toBe('Sessions')
    expect(wrapper.find('h1').exists()).toBe(false)
    const endOthers = wrapper.get('[data-id="profile-sessions-end-others"]')
    expect(endOthers.classes()).toEqual([
      'btn',
      'btn-outline-danger',
      'btn-sm',
      'mt-3',
    ])
    expect(endOthers.attributes('disabled')).toBeDefined()
  })

  it('paints ordinary, current, and impersonated rows from their flags', () => {
    const { wrapper } = setup([
      makeSession(1),
      makeSession(2, { current: true }),
      makeSession(3, { impersonated: true }),
      makeSession(4, { current: true, impersonated: true }),
    ])
    expect(wrapper.find('.alert-info').exists()).toBe(false)
    expect(wrapper.find('.card').exists()).toBe(false)
    expect(wrapper.find('.card-body').exists()).toBe(false)
    const rows = wrapper.findAll('[data-id="profile-session-row"]')
    expect(rows).toHaveLength(4)

    const ordinary = rows[0]!
    expect(ordinary.classes()).toEqual(['border-bottom'])
    expect(ordinary.attributes('style')).toBeUndefined()
    expect(ordinary.get('.d-flex').classes()).toEqual([
      'd-flex',
      'flex-wrap',
      'align-items-center',
      'gap-2',
      'py-3',
    ])
    expect(ordinary.get('i.bi').classes()).toEqual([
      'bi',
      'bi-window',
      'fs-5',
      'text-body-secondary',
    ])
    expect(ordinary.get('i.bi').attributes('aria-hidden')).toBe('true')
    expect(ordinary.get('.flex-grow-1').classes()).toEqual([
      'flex-grow-1',
      'text-break',
    ])
    expect(ordinary.get('h3').text()).toBe('Session #1')
    expect(ordinary.find('[data-id="profile-session-this"]').exists()).toBe(
      false,
    )
    expect(
      ordinary.find('[data-id="profile-session-impersonated"]').exists(),
    ).toBe(false)
    expect(
      [...ordinary.element.querySelectorAll('button')].map((button) =>
        button.getAttribute('data-id'),
      ),
    ).toEqual(['profile-session-tabs', 'profile-session-revoke'])

    const current = rows[1]!
    expect(current.get('i.bi').classes()).toContain('bi-window')
    const thisBadge = current.get('h3').get('[data-id="profile-session-this"]')
    expect(thisBadge.text()).toBe('this one')
    expect(thisBadge.classes()).toEqual(['badge', 'text-bg-success', 'ms-1'])
    expect(
      current.find('[data-id="profile-session-impersonated"]').exists(),
    ).toBe(false)
    expect(current.find('[data-id="profile-session-revoke"]').exists()).toBe(
      false,
    )

    const impersonated = rows[2]!
    expect(impersonated.get('i.bi').classes()).toEqual([
      'bi',
      'bi-people-fill',
      'fs-5',
      'text-warning-emphasis',
    ])
    expect(impersonated.get('i.bi').attributes('aria-hidden')).toBe('true')
    const adminBadge = impersonated
      .get('h3')
      .get('[data-id="profile-session-impersonated"]')
    expect(adminBadge.text()).toBe('an administrator is working as you')
    expect(adminBadge.classes()).toEqual([
      'badge',
      'bg-warning-subtle',
      'text-warning-emphasis',
      'ms-1',
    ])
    expect(impersonated.find('[data-id="profile-session-this"]').exists()).toBe(
      false,
    )
    expect(
      impersonated.find('[data-id="profile-session-revoke"]').exists(),
    ).toBe(false)

    const both = rows[3]!
    expect(both.get('i.bi').classes()).toContain('bi-people-fill')
    expect(
      both.get('h3').find('[data-id="profile-session-this"]').exists(),
    ).toBe(true)
    expect(
      both.get('h3').find('[data-id="profile-session-impersonated"]').exists(),
    ).toBe(true)
    expect(both.find('[data-id="profile-session-revoke"]').exists()).toBe(false)
  })

  it('toggles one row and keeps the other open when the tab list changes', async () => {
    const first = {
      ...makeSession(1),
      tabs: [makeTab('tab-a')],
    }
    const second = {
      ...makeSession(2),
      tabs: [makeTab('tab-b'), makeTab('tab-c')],
    }
    const { wrapper } = setup([first, second])
    const button = (index: number) =>
      wrapper
        .findAll('[data-id="profile-session-row"]')
        [index]!.get('[data-id="profile-session-tabs"]')

    expect(button(0).attributes('aria-expanded')).toBe('false')
    expect(button(0).get('i').classes()).toEqual(['bi', 'bi-caret-right-fill'])
    expect(button(0).get('i').attributes('aria-hidden')).toBe('true')
    expect(button(0).text()).toBe('tabs: 1')
    expect(button(0).classes()).toEqual([
      'btn',
      'btn-link',
      'btn-sm',
      'p-0',
      'text-decoration-none',
    ])

    await button(0).trigger('click')
    expect(button(0).attributes('aria-expanded')).toBe('true')
    expect(button(0).get('i').classes()).toEqual(['bi', 'bi-caret-down-fill'])
    expect(button(1).attributes('aria-expanded')).toBe('false')
    expect(button(1).get('i').classes()).toContain('bi-caret-right-fill')

    await button(1).trigger('click')
    expect(button(0).attributes('aria-expanded')).toBe('true')
    expect(button(1).attributes('aria-expanded')).toBe('true')
    expect(button(1).text()).toBe('tabs: 2')

    await button(0).trigger('click')
    expect(button(0).attributes('aria-expanded')).toBe('false')
    expect(button(0).get('i').classes()).toContain('bi-caret-right-fill')
    expect(button(1).attributes('aria-expanded')).toBe('true')
    expect(button(1).get('i').classes()).toContain('bi-caret-down-fill')

    await wrapper.setProps({
      sessions: [{ ...first, tabs: [...first.tabs, makeTab('tab-d')] }, second],
    })
    expect(button(0).attributes('aria-expanded')).toBe('false')
    expect(button(1).attributes('aria-expanded')).toBe('true')
    expect(button(0).text()).toBe('tabs: 2')
    expect(button(1).text()).toBe('tabs: 2')
    const openTabs = wrapper.findAll('[data-id="profile-session-tab"]')
    expect(openTabs).toHaveLength(2)
    expect(openTabs[0]!.get('code').text()).toBe('tab-b')
    expect(openTabs[1]!.get('code').text()).toBe('tab-c')
  })

  it('keeps a row open by its session id when an update puts a new session before it', async () => {
    const { wrapper } = setup([
      makeSession(1, { current: true }),
      makeSession(2),
    ])
    await wrapper
      .findAll('[data-id="profile-session-tabs"]')[1]!
      .trigger('click')

    await wrapper.setProps({
      sessions: [
        makeSession(1, { current: true }),
        makeSession(3),
        makeSession(2),
      ],
    })
    const rows = wrapper.findAll('[data-id="profile-session-row"]')
    expect(rows.map((row) => row.get('h3').text().split(' ')[1])).toEqual([
      '#1',
      '#3',
      '#2',
    ])
    expect(
      rows.map((row) =>
        row.get('[data-id="profile-session-tabs"]').attributes('aria-expanded'),
      ),
    ).toEqual(['false', 'false', 'true'])
  })

  it('explains an expanded session that has no open tabs', async () => {
    const { wrapper } = setup([makeSession(4)])
    await wrapper.get('[data-id="profile-session-tabs"]').trigger('click')
    const panel = wrapper.get('.bg-body-tertiary')
    expect(panel.classes()).toEqual([
      'bg-body-tertiary',
      'rounded-2',
      'mb-2',
      'px-2',
      'py-1',
    ])
    expect(panel.get('p').text()).toBe(
      'No open tabs: the sign-in stays valid, but the browser is closed right now.',
    )
    expect(panel.find('[data-id="profile-session-tab"]').exists()).toBe(false)
    expect(panel.find('ul').exists()).toBe(false)
  })

  it('shortens a long tab key for display and keeps each full key', async () => {
    const resolved = new Intl.DateTimeFormat().resolvedOptions()
    vi.spyOn(
      Intl.DateTimeFormat.prototype,
      'resolvedOptions',
    ).mockImplementation(() => ({ ...resolved, timeZone: 'Asia/Tokyo' }))
    releaseTimeZone = bindTimeZoneState({
      on: () => () => {},
    } as unknown as HilosConnection)
    const longKey = 'x3Jb123456789f2a'
    const sameEdges = 'x3Jb0000000009f2a'
    const four = 'ab12'
    const eight = 'abcd1234'
    const { wrapper } = setup([
      {
        ...makeSession(1, { current: true }),
        tabs: [
          makeTab(longKey, { current: true, connectedAt: 1767227520000 }),
          makeTab(sameEdges, { connectedAt: 1767227580000 }),
          makeTab(four, { connectedAt: 1767227640000 }),
          makeTab(eight, { connectedAt: 1767227700000 }),
        ],
      },
    ])
    await wrapper.get('[data-id="profile-session-tabs"]').trigger('click')
    const tabs = wrapper.findAll('[data-id="profile-session-tab"]')
    expect(tabs).toHaveLength(4)
    expect(tabs[0]!.get('code').text()).toBe('x3Jb…9f2a')
    expect(tabs[1]!.get('code').text()).toBe('x3Jb…9f2a')
    expect(tabs[2]!.get('code').text()).toBe(four)
    expect(tabs[3]!.get('code').text()).toBe(eight)
    expect(tabs[0]!.get('code').text()).not.toContain('2026')
    expect(tabs[0]!.findAll('span.small.text-body-secondary')[0]!.text()).toBe(
      'opened 01.01.2026 09:32:00',
    )
    expect(tabs[1]!.findAll('span.small.text-body-secondary')[0]!.text()).toBe(
      'opened 01.01.2026 09:33:00',
    )

    const plug = tabs[0]!.get('i')
    expect(plug.classes()).toEqual(['bi', 'bi-plug', 'text-body-secondary'])
    expect(plug.attributes('aria-hidden')).toBe('true')
    expect(tabs[0]!.classes()).toEqual([
      'd-flex',
      'flex-wrap',
      'align-items-center',
      'gap-2',
      'py-1',
    ])
    expect(tabs[0]!.classes()).not.toContain('list-group-item')
    const list = wrapper.get('ul')
    expect(list.classes()).toEqual(['list-unstyled', 'mb-0'])
    expect(list.element.parentElement).toBe(
      wrapper.get('.bg-body-tertiary').element,
    )

    const thisTab = tabs[0]!.get('[data-id="profile-session-tab-this"]')
    expect(thisTab.text()).toBe('this tab')
    expect(tabs[0]!.element.textContent?.replace(/\s+/g, ' ').trim()).toContain(
      'opened 01.01.2026 09:32:00 this tab',
    )
    expect(thisTab.classes()).toEqual(['small', 'text-body-secondary'])
    expect(thisTab.classes()).not.toContain('badge')
    expect(tabs[1]!.find('[data-id="profile-session-tab-this"]').exists()).toBe(
      false,
    )
    expect(tabs[2]!.find('[data-id="profile-session-tab-this"]').exists()).toBe(
      false,
    )
    expect(tabs[3]!.find('[data-id="profile-session-tab-this"]').exists()).toBe(
      false,
    )
  })

  it('opens Revoke without ending the session and leaves it on Cancel', async () => {
    const { endSession } = setup()
    const opener = byId('profile-session-revoke')
    opener.focus()
    opener.click()
    await nextTick()
    expect(
      document.querySelector('[data-id="profile-session-end-confirm"]'),
    ).not.toBeNull()
    expect(endSession).not.toHaveBeenCalled()

    cancelButton().click()
    await nextTick()
    expect(
      document.querySelector('[data-id="profile-session-end-confirm"]'),
    ).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(endSession).not.toHaveBeenCalled()
  })

  describe.each([
    {
      opener: 'profile-session-revoke',
      prefix: 'profile-session-end',
      action: PROFILE_SESSION_END_ACTION,
    },
    {
      opener: 'profile-sessions-end-others',
      prefix: 'profile-sessions-end-others',
      action: PROFILE_SESSIONS_END_OTHERS_ACTION,
    },
  ])('$prefix confirmation', ({ opener, prefix, action }) => {
    it('blocks a press before a new view-only verdict reaches the button', async () => {
      const readOnly = ref(false)
      const endSession = vi.fn(() => makeHandle(Promise.resolve({})))
      const endOtherSessions = vi.fn(() => makeHandle(Promise.resolve({})))
      mount(HilosProfileSessions, {
        props: {
          sessions: [makeSession(1, { current: true }), makeSession(2)],
          actions: { endSession, endOtherSessions },
        },
        global: { provide: { [hilosTakeoverViewOnlyKey as symbol]: readOnly } },
        attachTo: document.body,
      })
      byId(opener).click()
      await nextTick()
      const confirm = byId(`${prefix}-confirm`) as HTMLButtonElement
      expect(confirm.disabled).toBe(false)

      readOnly.value = true
      confirm.click()
      await nextTick()

      expect(confirm.disabled).toBe(true)
      expect(endSession).not.toHaveBeenCalled()
      expect(endOtherSessions).not.toHaveBeenCalled()
      expect(cancelButton().disabled).toBe(false)
    })

    it.each(['success', 'refusal'] as const)(
      'leaves a new opening alone after a late %s',
      async (outcome) => {
        const replies: Array<{
          resolve(result: unknown): void
          reject(error: ActionError): void
        }> = []
        const hold = () =>
          new Promise<unknown>((resolve, reject) => {
            replies.push({ resolve, reject })
          })
        setup(undefined, hold, hold)
        const confirmId = `${prefix}-confirm`
        byId(opener).click()
        await nextTick()
        byId(confirmId).click()
        await nextTick()
        expect(replies).toHaveLength(1)

        turnThePage()
        await nextTick()
        expect(document.querySelector('[role="dialog"]')).toBeNull()
        byId(opener).click()
        await nextTick()
        expect(byId(confirmId).getAttribute('aria-busy')).toBeNull()

        const refusal = 'Try again later'
        if (outcome === 'success') replies[0]!.resolve({})
        else replies[0]!.reject(new ActionError(action, 'fail', refusal))
        await flushPromises()
        expect(byId(confirmId).hasAttribute('disabled')).toBe(false)
        expect(byId(`${prefix}-error-slot`).textContent?.trim()).toBe('')
        if (outcome === 'refusal') {
          expect(hilosToasts.toasts.get()).toContainEqual(
            expect.objectContaining({ severity: 'error', message: refusal }),
          )
        }

        byId(confirmId).click()
        await nextTick()
        expect(replies).toHaveLength(2)
        replies[1]!.resolve({})
        await flushPromises()
        expect(document.querySelector('[role="dialog"]')).toBeNull()
      },
    )
  })
})
