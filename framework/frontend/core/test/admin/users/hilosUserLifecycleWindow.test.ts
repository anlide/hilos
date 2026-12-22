import { afterEach, describe, expect, it, vi } from 'vitest'

import { createHilosUserLifecycleWindow } from '../../../src/admin/users/hilosUserLifecycleWindow.js'
import {
  type HilosUserDetailRow,
  type HilosUserLifecycle,
  type HilosUserLifecycleChoice,
} from '../../../src/admin/users/hilosUsers.js'
import { type ActionHandle } from '../../../src/connection/actionLifecycle.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { type HilosAccountStanding } from '../../../src/session/sessionScope.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal, type Unsubscribe } from '../../../src/state/signal.js'

const row: HilosUserDetailRow = {
  id: 5,
  name: 'Maria',
  lastActivity: null,
  timeZone: null,
  presence: 'offline',
  onlineSessionCount: 0,
  openSessionCount: null,
  hasPassword: false,
  hasSecondFactor: false,
  admin: false,
  block: false,
  deletionEffectiveAt: null,
  deletionGraceDays: null,
  unverifiedPasswordAddress: null,
  merged: false,
  mergeAvailability: null,
}

const releases: Unsubscribe[] = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
})

function harness() {
  const scopes = new ScopeManager()
  scopes.openPage('hilos_user')
  const detail = createSignal<HilosUserDetailRow | undefined>(row)
  const standing = createSignal<HilosAccountStanding | null>(null)
  const currentUserId = createSignal<number | null>(99)
  const graceDays = createSignal<number | typeof HIDDEN_VALUE | null>(30)
  const action: ActionHandle = {
    requestId: 'confirmation',
    loading: createSignal(false),
    done: Promise.resolve({}),
  }
  const lifecycle = {
    currentUserId,
    graceDays,
    impersonation: createSignal(null),
    setAdmin: vi.fn(() => action),
    setBlock: vi.fn(() => action),
    setDeletion: vi.fn(() => action),
  } satisfies HilosUserLifecycle
  const window = createHilosUserLifecycleWindow(
    { scopes },
    detail,
    lifecycle,
    standing,
    () => 0,
  )
  window.start()
  releases.push(window.dispose)

  return { window, scopes, detail, standing, lifecycle, action }
}

describe('account lifecycle confirmation', () => {
  const choices: readonly [
    HilosUserLifecycleChoice,
    Partial<HilosUserDetailRow>,
    'setAdmin' | 'setBlock' | 'setDeletion',
    boolean,
  ][] = [
    ['grant', {}, 'setAdmin', true],
    ['revoke', { admin: true }, 'setAdmin', false],
    ['block', {}, 'setBlock', true],
    ['unblock', { block: true }, 'setBlock', false],
    ['delete', {}, 'setDeletion', true],
    ['cancelDeletion', { deletionEffectiveAt: 1 }, 'setDeletion', false],
  ]

  it.each(choices)(
    'confirms %s for the captured account',
    async (choice, fields, method, value) => {
      const { window, detail, lifecycle, action } = harness()
      detail.set({ ...row, ...fields })
      expect(window.open(choice)).toBe(true)
      expect(window.target.get()).toMatchObject({
        userId: row.id,
        choice,
        name: row.name,
        graceDays: 30,
        prompt: { userId: row.id, choice },
      })
      const run = vi.fn(async () => true)
      await window.submit(run)
      expect(lifecycle[method]).toHaveBeenCalledExactlyOnceWith(row.id, value)
      expect(run).toHaveBeenCalledExactlyOnceWith(action)
      expect(window.openState.get()).toBe(false)
    },
  )

  it('keeps the original name and makes a conflict sticky', () => {
    const { window, detail } = harness()
    window.open('block')
    detail.set({ ...row, name: 'Alex' })
    expect(window.target.get()?.prompt.title).toBe('Block account · Maria')
    expect(window.notice.get()).toEqual({
      kind: 'conflict',
      text: 'This account changed. Close this window and confirm again.',
    })
    detail.set(row)
    expect(window.submitAvailable.get()).toBe(false)

    window.close()
    expect(window.open('block')).toBe(true)
    expect(window.notice.get()).toBeNull()
  })

  it('checks the grace period only for a deletion, and requires one to be offered', () => {
    const { window, lifecycle } = harness()
    window.open('block')
    lifecycle.graceDays.set(45)
    expect(window.submitAvailable.get()).toBe(true)
    window.open('delete')
    lifecycle.graceDays.set(30)
    expect(window.target.get()?.prompt.paragraphs[0]).toContain('45 days')
    expect(window.notice.get()?.kind).toBe('conflict')
    lifecycle.graceDays.set(null)
    expect(window.notice.get()?.kind).toBe('deleted')
    expect(window.open('delete')).toBe(false)
  })

  it('keeps the confirmation stale after the row is replaced or disappears', async () => {
    const { window, detail, lifecycle } = harness()
    window.open('block')
    detail.set({ ...row, id: row.id + 1 })
    expect(window.openState.get()).toBe(true)
    expect(window.notice.get()?.text).toBe(
      'This action is no longer available.',
    )
    detail.set(row)
    await window.submit(async () => true)
    expect(lifecycle.setBlock).not.toHaveBeenCalled()

    window.open('block')
    detail.set(undefined)
    expect(window.notice.get()?.kind).toBe('deleted')
    expect(window.open('block')).toBe(false)
  })

  it('checks the current reader before ignoring masked values', () => {
    const { window, detail, lifecycle, scopes } = harness()
    const reader = { type: 'user', id: 99 }
    scopes.session.data.set('currentUser', reader)
    scopes.session.entities.upsert(reader, { admin: true })
    scopes.session.data.set('adminViewMode', true)
    releases.push(bindAdminAccess(scopes))

    window.open('delete')
    scopes.session.entities.upsert(reader, { admin: false })
    detail.set({ ...row, name: HIDDEN_VALUE })
    lifecycle.graceDays.set(HIDDEN_VALUE)
    expect(window.notice.get()).toBeNull()
    expect(window.submitAvailable.get()).toBe(true)

    window.close()
    detail.set(row)
    lifecycle.graceDays.set(30)
    scopes.session.entities.upsert(reader, { admin: true })
    window.open('delete')
    detail.set({ ...row, name: HIDDEN_VALUE })
    expect(window.notice.get()?.kind).toBe('conflict')
  })

  it('judges the live row again after a refusal and closes on a different page', async () => {
    const { window, detail, scopes } = harness()
    window.open('block')
    await window.submit(async () => {
      detail.set({ ...row, block: true })
      expect(window.notice.get()).toBeNull()
      expect(window.submitAvailable.get()).toBe(true)
      return false
    })
    expect(window.openState.get()).toBe(true)
    expect(window.notice.get()?.kind).toBe('deleted')
    window.open('unblock')
    scopes.openPage('hilos_user')
    expect(window.openState.get()).toBe(false)
    expect(window.notice.get()).toBeNull()
  })
})
