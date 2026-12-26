import { sessionActionProof } from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'
import { afterEach, describe, expect, it, onTestFinished, vi } from 'vitest'

import {
  createHilosProfileSessionActions,
  createHilosProfileSessionEndWindows,
  createSignal,
  endableProfileSessionCount,
  formatProfileDateTime,
  resolveHilosProfileSessions,
  type ActionHandle,
  type ActionLifecycle,
  type HilosActionRun,
  type HilosProfileSession,
  type HilosProfileSessionActions,
} from '../../src/base/index.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import { hilosTimeZone } from '../../src/timeZone/timeZoneState.js'
import { profilePageWireProof } from './profilePageWireProof.js'

afterEach(() => {
  vi.restoreAllMocks()
  applyServerTime(Date.now())
})

describe('profile sessions', () => {
  it('reads the sessions page answers from its wire contract', async () => {
    const page = HilosPages.PROFILE_SESSIONS
    const label = 'Sessions'
    const lead =
      'Where you are signed in. End one sign-in or all others at once.'
    await readWireContract('page/hilos_profile_sessions.json').prove({
      'without-factor': profilePageWireProof(page, label, lead, false),
      'with-factor': profilePageWireProof(page, label, lead, true),
    })
  })

  it('groups live tabs, marks the subscriber, and orders the current session first', () => {
    const sessions = resolveHilosProfileSessions(
      [
        {
          session: {
            id: 4,
            deviceName: 'Other browser',
            browserTimeZone: 'US/Eastern',
            createdAt: 1789898400000,
            lastSeenAt: 1790334000000,
            expiresAt: 1792926000000,
            impersonatorUserId: null,
          },
          connections: [
            { acceptKey: 'ak-current', sessionId: 3, connectedAt: 20 },
            { acceptKey: 'ak-other', sessionId: 4, connectedAt: 30 },
          ],
        },
        {
          session: {
            id: 3,
            deviceName: null,
            createdAt: 1789812000000,
            lastSeenAt: 1790244000000,
            expiresAt: null,
            impersonatorUserId: 9,
          },
          connections: [
            { acceptKey: 'ak-current', sessionId: 3, connectedAt: 20 },
            { acceptKey: 'ak-other', sessionId: 4, connectedAt: 30 },
          ],
        },
      ],
      { acceptKey: 'ak-current', sessionId: 3 },
    )

    expect(sessions.map((session) => session.id)).toEqual([3, 4])
    expect(sessions[0]).toMatchObject({
      current: true,
      impersonated: true,
      browserTimeZone: null,
      expiresAt: null,
      createdAt: 1789812000000,
      lastSeenAt: 1790244000000,
    })
    expect(sessions[1]?.browserTimeZone).toBe('US/Eastern')
    expect(sessions[0]?.tabs).toEqual([
      { acceptKey: 'ak-current', connectedAt: 20, current: true },
    ])
    expect(sessions[1]?.tabs).toEqual([
      { acceptKey: 'ak-other', connectedAt: 30, current: false },
    ])
    expect(endableProfileSessionCount(sessions)).toBe(1)
  })

  it('marks nothing current when the mounting surface has no self connection', () => {
    const sessions = resolveHilosProfileSessions([
      {
        session: {
          id: 7,
          deviceName: 'Browser',
          createdAt: 1789898400000,
          lastSeenAt: 1790334000000,
          expiresAt: null,
          impersonatorUserId: null,
        },
        connections: [{ acceptKey: 'ak-7', sessionId: 7, connectedAt: 40 }],
      },
    ])

    expect(sessions[0]?.current).toBe(false)
    expect(sessions[0]?.tabs[0]?.current).toBe(false)
  })

  it('sorts numeric activity and tab moments descending without guessing units', () => {
    const sessions = resolveHilosProfileSessions(
      [2, 10, 9].map((lastSeenAt) => ({
        session: { id: lastSeenAt, createdAt: 0, lastSeenAt },
        connections: [
          {
            acceptKey: 'older',
            sessionId: lastSeenAt,
            connectedAt: 1710000000123,
          },
          {
            acceptKey: 'newer',
            sessionId: lastSeenAt,
            connectedAt: 1710000000456,
          },
        ],
      })),
    )
    expect(sessions.map((session) => session.id)).toEqual([10, 9, 2])
    expect(sessions[0]?.tabs.map((tab) => tab.connectedAt)).toEqual([
      1710000000456, 1710000000123,
    ])
    expect(
      resolveHilosProfileSessions([
        {
          session: {
            id: 1,
            createdAt: '1710000000000',
            lastSeenAt: '2026-01-01 00:00:00',
          },
          connections: [],
        },
      ])[0],
    ).toMatchObject({ createdAt: 0, lastSeenAt: 0, expiresAt: null })
  })

  it('formats one instant in the reader zone without correcting the clock', () => {
    const instant = 1767227400000
    const zone = vi.spyOn(hilosTimeZone, 'get')
    applyServerTime(Date.now() + 86_400_000)
    zone.mockReturnValue('Europe/Warsaw')
    const warsaw = formatProfileDateTime(instant)
    expect(warsaw).toBe('01.01.2026 01:30:00')
    zone.mockReturnValue('America/New_York')
    const newYork = formatProfileDateTime(instant)
    expect(newYork).toBe('31.12.2025 19:30:00')
    expect(newYork).not.toBe(warsaw)
    expect(formatProfileDateTime('2026-01-01T00:30:00Z')).toBe(newYork)
    expect(formatProfileDateTime(null)).toBe('never')
    for (const value of ['2026-01-01 00:30:00', '1767227400000', 'bad', NaN]) {
      expect(formatProfileDateTime(value)).toBe(String(value))
    }
  })

  it('dispatches the two tracked session actions with their wire payloads', () => {
    const sent: Array<{ action: string; payload: unknown }> = []
    const handle = {} as ActionHandle
    const actions = {
      dispatch(action: string, payload: unknown): ActionHandle {
        sent.push({ action, payload })

        return handle
      },
    } as unknown as ActionLifecycle
    const profileActions = createHilosProfileSessionActions({ actions })

    expect(profileActions.endSession(42)).toBe(handle)
    expect(profileActions.endOtherSessions()).toBe(handle)
    expect(sent).toEqual([
      { action: 'hilos_session_end', payload: { sessionId: 42 } },
      { action: 'hilos_sessions_end_others', payload: {} },
    ])
  })
})

describe('profile session end confirmations', () => {
  function setup() {
    const other: HilosProfileSession = {
      id: 2,
      deviceName: 'Laptop',
      browserTimeZone: null,
      createdAt: 0,
      lastSeenAt: 0,
      expiresAt: null,
      current: false,
      impersonated: false,
      tabs: [],
    }
    const current = { ...other, id: 1, current: true }
    const impersonated = { ...other, id: 3, impersonated: true }
    const sessions = createSignal([current, other, impersonated])
    const ready = createSignal(true)
    const page = createSignal('profile')
    const handle = {} as ActionHandle
    const actions = {
      endSession: vi
        .fn<HilosProfileSessionActions['endSession']>()
        .mockReturnValue(handle),
      endOtherSessions: vi
        .fn<HilosProfileSessionActions['endOtherSessions']>()
        .mockReturnValue(handle),
    }
    const windows = createHilosProfileSessionEndWindows(actions, {
      sessions,
      ready,
      page,
    })
    for (const window of [windows.endSession, windows.endOtherSessions]) {
      window.start()
      onTestFinished(window.dispose)
    }

    return {
      current,
      other,
      impersonated,
      sessions,
      ready,
      page,
      actions,
      handle,
      ...windows,
    }
  }

  it('opens only for an available target and blocks an open session once it becomes current', async () => {
    const {
      current,
      other,
      impersonated,
      sessions,
      endSession,
      endOtherSessions,
      actions,
    } = setup()

    expect(endSession.open(current.id)).toBe(false)
    expect(endSession.open(impersonated.id)).toBe(false)
    sessions.set([current, impersonated])
    expect(endSession.open(other.id)).toBe(false)
    expect(endOtherSessions.open()).toBe(false)

    sessions.set([current, other, impersonated])
    expect(endSession.open(other.id)).toBe(true)
    expect(endSession.canSubmit.get()).toBe(true)
    sessions.set([{ ...other, current: true }, impersonated])
    expect(endSession.notice.get()?.kind).toBe('deleted')
    await endSession.submit(vi.fn())
    expect(actions.endSession).not.toHaveBeenCalled()
  })

  it('holds a single session by id across list changes and latches its disappearance', async () => {
    const { current, other, sessions, endSession, actions, handle } = setup()
    expect(endSession.open(other.id)).toBe(true)

    const newer = { ...other, id: 4, lastSeenAt: 20 }
    sessions.set([
      current,
      newer,
      {
        ...other,
        lastSeenAt: 10,
        tabs: [{ acceptKey: 'other-tab', connectedAt: 10, current: false }],
      },
    ])
    expect(endSession.target.get()).toBe(other.id)
    expect(endSession.canSubmit.get()).toBe(true)
    expect(endSession.notice.get()).toBeNull()

    sessions.set([current, newer])
    expect(endSession.openState.get()).toBe(true)
    expect(endSession.notice.get()).toEqual({
      kind: 'deleted',
      text: 'This session has already ended',
    })
    sessions.set([current, newer, other])
    expect(endSession.submitAvailable.get()).toBe(false)
    await endSession.submit(vi.fn())
    expect(actions.endSession).not.toHaveBeenCalled()

    endSession.close()
    expect(endSession.open(other.id)).toBe(true)
    const run = vi.fn<HilosActionRun>().mockResolvedValue(true)
    await endSession.submit(run)
    expect(actions.endSession.mock.calls).toEqual([[other.id]])
    expect(run.mock.calls).toEqual([[handle]])
    expect(endSession.openState.get()).toBe(false)
  })

  it('follows changes to the other sessions count and latches a confirmed zero', async () => {
    const {
      current,
      other,
      impersonated,
      sessions,
      endOtherSessions,
      endableCount,
      actions,
      handle,
    } = setup()
    expect(endableCount.get()).toBe(1)
    expect(endOtherSessions.open()).toBe(true)
    const second = { ...other, id: 4 }
    const third = { ...other, id: 5 }
    sessions.set([current, impersonated, second, third])
    expect(endableCount.get()).toBe(2)
    expect(endOtherSessions.canSubmit.get()).toBe(true)
    expect(endOtherSessions.notice.get()).toBeNull()

    sessions.set([current, impersonated])
    expect(endableCount.get()).toBe(0)
    expect(endOtherSessions.openState.get()).toBe(true)
    expect(endOtherSessions.notice.get()).toEqual({
      kind: 'deleted',
      text: 'Your other sessions have already ended',
    })
    sessions.set([current, impersonated, third])
    expect(endableCount.get()).toBe(1)
    expect(endOtherSessions.submitAvailable.get()).toBe(false)
    await endOtherSessions.submit(vi.fn())
    expect(actions.endOtherSessions).not.toHaveBeenCalled()

    endOtherSessions.close()
    expect(endOtherSessions.open()).toBe(true)
    const run = vi.fn<HilosActionRun>().mockResolvedValue(true)
    await endOtherSessions.submit(run)
    expect(actions.endOtherSessions.mock.calls).toEqual([[]])
    expect(run.mock.calls).toEqual([[handle]])
    expect(endOtherSessions.openState.get()).toBe(false)
  })

  it('waits for the session list and closes the confirmations on a page change', () => {
    const { other, sessions, ready, page, endSession, endOtherSessions } =
      setup()
    const available = sessions.get()

    ready.set(false)
    expect(endSession.open(other.id)).toBe(false)
    expect(endOtherSessions.open()).toBe(false)
    ready.set(true)
    expect(endSession.open(other.id)).toBe(true)
    expect(endOtherSessions.open()).toBe(true)

    ready.set(false)
    sessions.set([])
    for (const window of [endSession, endOtherSessions]) {
      expect(window.notice.get()).toBeNull()
      expect(window.submitAvailable.get()).toBe(false)
    }
    sessions.set(available)
    ready.set(true)
    expect(endSession.canSubmit.get()).toBe(true)
    expect(endOtherSessions.canSubmit.get()).toBe(true)

    page.set('another profile')
    expect(endSession.openState.get()).toBe(false)
    expect(endOtherSessions.openState.get()).toBe(false)
  })
})

it('proves the session-end wire contract', async () => {
  const end: Parameters<typeof sessionActionProof>[0] = ({ actions }) =>
    createHilosProfileSessionActions({ actions }).endSession(2)

  await readWireContract('action/hilos_session_end.json').prove({
    request: sessionActionProof(end),
    ended: sessionActionProof(end, { message: 'Session #2 ended' }),
    'already-ended': sessionActionProof(end, {
      action: 'hilos_session_end',
      reason: 'This session has already ended',
      errorCode: undefined,
    }),
  })
})

it('proves the end-other-sessions wire contract', async () => {
  const endOthers: Parameters<typeof sessionActionProof>[0] = ({ actions }) =>
    createHilosProfileSessionActions({ actions }).endOtherSessions()

  await readWireContract('action/hilos_sessions_end_others.json').prove({
    request: sessionActionProof(endOthers),
    'none-ended': sessionActionProof(endOthers, {
      message: 'No other sessions were signed in',
    }),
    'one-ended': sessionActionProof(endOthers, {
      message: 'Signed out of 1 session',
    }),
    'several-ended': sessionActionProof(endOthers, {
      message: 'Signed out of 2 sessions',
    }),
    'current-session-ended': sessionActionProof(endOthers, {
      action: 'hilos_sessions_end_others',
      reason: 'This session has already ended',
      errorCode: undefined,
    }),
  })
})
