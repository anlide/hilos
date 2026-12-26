import { EventEmitter } from 'node:events'
import type { Expect, Page } from '@playwright/test'
import { describe, expect, it } from 'vitest'
import {
  analyticsPeriodHolds,
  analyticsPersonSeenTs,
  expectAnalyticsBrowserEntrySent,
  waitAnalyticsBrowserEntry,
  waitAnalyticsBrowserSession,
  watchAnalyticsBrowserEntries,
} from '../analytics.js'

const ROTATE = 'test:analytics:rotate'
const PROBE = 'test:analytics:browser-session'
const USER_ID = 7

describe('analyticsPeriodHolds', () => {
  // Asia/Kathmandu boundaries captured in the hour-boundary regression.
  const context = {
    hourStartTs: 1794525300000,
    dayStartTs: 1794507300000,
    weekStartTs: 1794161700000,
  }

  it.each([
    [context.hourStartTs - 1, [true, false, true, true]],
    [context.hourStartTs, [true, true, true, true]],
    [context.dayStartTs - 1, [true, false, false, true]],
    [context.dayStartTs, [true, false, true, true]],
    [context.weekStartTs - 1, [true, false, false, false]],
    [context.weekStartTs, [true, false, false, true]],
    [null, [true, false, false, false]],
  ] as const)('holds the inclusive periods for seenTs=%s', (seenTs, held) => {
    expect(
      (['any', 'this-hour', 'today', 'this-week'] as const).map((period) =>
        analyticsPeriodHolds(period, seenTs, context),
      ),
    ).toEqual(held)
  })
})

describe('analyticsPersonSeenTs', () => {
  it('reads the served moment of its own row', () => {
    const settled = {
      rows: [
        { rowKey: 8, slots: { person: { lastSeenTs: 1794525300001 } } },
        { rowKey: USER_ID, slots: { person: { lastSeenTs: 1794525299999 } } },
      ],
    }
    expect(analyticsPersonSeenTs(settled, USER_ID)).toBe(1794525299999)
  })

  it('refuses a missing subject row', () => {
    expect(() => analyticsPersonSeenTs({ rows: [] }, USER_ID)).toThrow(
      'Analytics person 7 is missing from the window',
    )
  })

  it.each([
    { _hidden: true },
    0,
    -1,
    1.5,
    Number.MAX_SAFE_INTEGER + 1,
    '123',
    undefined,
  ])('refuses an unavailable or invalid served moment: %s', (lastSeenTs) => {
    const settled = {
      rows: [{ rowKey: USER_ID, slots: { person: { lastSeenTs } } }],
    }
    expect(() => analyticsPersonSeenTs(settled, USER_ID)).toThrow(
      'Invalid analytics person 7 lastSeenTs',
    )
  })
})

type Send = (
  command: string,
  payload: Record<string, unknown>,
) => Promise<Record<string, unknown>>

/** The spec's expect, with a poll that repeats its read until it matches. */
function checks(rounds = 10) {
  const poll = (read: () => Promise<unknown>) => ({
    async toBe(wanted: unknown) {
      for (let round = 0; round < rounds; round += 1) {
        if ((await read()) === wanted) return
      }
      throw new Error(`poll did not reach ${String(wanted)}`)
    },
  })
  return Object.assign((value: unknown) => expect(value), {
    poll,
  }) as unknown as Expect
}

/** A node's command channel that writes each request into the shared log. */
function channel(
  name: string,
  log: string[],
  answer: (
    command: string,
  ) => Promise<Record<string, unknown> | undefined> | undefined = () =>
    undefined,
) {
  const requests: { command: string; payload: Record<string, unknown> }[] = []
  const send: Send = async (command, payload) => {
    requests.push({ command, payload })
    log.push(`${name}:${command === ROTATE ? 'rotate' : 'probe'}`)
    return (
      (await answer(command)) ??
      (command === ROTATE
        ? { rotated: true }
        : { browserSessionId: 5, actionNames: ['hilos_login'] })
    )
  }
  return { send, requests }
}

/** A probe that finds no session until `empty` probes have gone by. */
function lateSession(empty: number, actions: readonly string[] = []) {
  let probes = 0
  return async (command: string) => {
    if (command === ROTATE) return { rotated: true }
    probes += 1
    return probes > empty
      ? { browserSessionId: 5, actionNames: [...actions] }
      : { browserSessionId: null, actionNames: [] }
  }
}

describe('waitAnalyticsBrowserSession', () => {
  it('rotates every named journal in parallel before each probe', async () => {
    const log: string[] = []
    let release!: () => void
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    const probe = channel('probe', log, lateSession(2))
    let firstRotation = true
    const slow = channel('slow', log, async (command) => {
      if (command === ROTATE && firstRotation) {
        firstRotation = false
        await held
      }
      return undefined
    })
    const other = channel('other', log)

    const waiting = waitAnalyticsBrowserSession(
      checks(),
      probe.send,
      USER_ID,
      undefined,
      [slow.send, other.send, probe.send],
    )
    await new Promise((resolve) => setTimeout(resolve, 0))
    // The slow node's rotation is still open, yet the others were sent already.
    expect(log).toEqual(['slow:rotate', 'other:rotate', 'probe:rotate'])
    release()
    await waiting

    const round = ['slow:rotate', 'other:rotate', 'probe:rotate', 'probe:probe']
    expect(log).toEqual([...round, ...round, ...round, 'probe:probe'])
    expect(slow.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
    ])
  })

  it('rotates the probe channel when no journals are named', async () => {
    const log: string[] = []
    const probe = channel('probe', log, lateSession(1))

    const session = await waitAnalyticsBrowserSession(
      checks(),
      probe.send,
      USER_ID,
    )

    expect(session).toEqual({ browserSessionId: 5, actionNames: [] })
    expect(probe.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: PROBE, payload: { userId: USER_ID } },
      { command: ROTATE, payload: {} },
      { command: PROBE, payload: { userId: USER_ID } },
      { command: PROBE, payload: { userId: USER_ID } },
    ])
  })

  it('keeps rotating until the expected action has arrived', async () => {
    const log: string[] = []
    let probes = 0
    const probe = channel('probe', log, async (command) => {
      if (command === ROTATE) return { rotated: true }
      probes += 1
      return {
        browserSessionId: 5,
        actionNames: probes > 2 ? ['hilos_login'] : [],
      }
    })

    const session = await waitAnalyticsBrowserSession(
      checks(),
      probe.send,
      USER_ID,
      'hilos_login',
    )

    expect(session.actionNames).toEqual(['hilos_login'])
    expect(log.filter((line) => line === 'probe:rotate')).toHaveLength(3)
  })

  it('fails the wait with the server text when a rotation answers an error', async () => {
    const log: string[] = []
    const probe = channel('probe', log)
    const broken = channel('broken', log, async () => {
      throw new Error('Analytics journal is not writable on this node')
    })

    await expect(
      waitAnalyticsBrowserSession(checks(), probe.send, USER_ID, undefined, [
        broken.send,
        probe.send,
      ]),
    ).rejects.toThrow('Analytics journal is not writable on this node')

    expect(log).not.toContain('probe:probe')
  })
})

const ENTRY_PROBE = 'test:analytics:browser-entry'
const ENTRY_KEY = '0123456789abcdef0123456789abcdef'
const OTHER_KEY = 'fedcba9876543210fedcba9876543210'
const source = {
  referrerDomain: null,
  utmSource: 'Letter',
  utmMedium: 'email',
  utmCampaign: 'Spring Preview',
  utmTerm: null,
  utmContent: 'Feature',
}
const arrival = { type: 'analytics_entry', entryKey: ENTRY_KEY, ...source }

/** A tab under observation, whose sockets the test welcomes and sends on. */
function opening() {
  const page = new EventEmitter()
  const log = watchAnalyticsBrowserEntries(page as unknown as Page)
  const connect = () => {
    const socket = new EventEmitter()
    page.emit('websocket', socket)
    const send = (frame: unknown) => {
      socket.emit('framesent', { payload: JSON.stringify(frame) })
    }
    const welcome = (data: Record<string, unknown> = {}) => {
      socket.emit('framereceived', {
        payload: JSON.stringify({
          type: 'signal_batch',
          data: {
            frames: [
              { type: 'page_response', data: { page: 'main', payload: {} } },
              {
                type: 'handshake',
                data: { build: 'test', analyticsEnabled: true, ...data },
              },
            ],
          },
        }),
      })
    }
    return { socket, send, welcome }
  }
  /** A socket that was welcomed and sent the arrival, as each one should. */
  const arrive = (frame: unknown = arrival) => {
    const connection = connect()
    connection.welcome()
    connection.send(frame)
    return connection
  }
  return { page, log, connect, arrive }
}

describe('watchAnalyticsBrowserEntries', () => {
  it('keeps the arrivals of each socket and its first welcome, and nothing else', () => {
    const { page, log, connect } = opening()
    const first = connect()
    expect(log.sockets).toEqual([{ admitted: undefined, sent: [] }])
    first.welcome()
    first.send(arrival)
    first.socket.emit('framesent', { payload: 'ping' })
    first.socket.emit('framesent', { payload: Buffer.from('analytics_entry') })
    first.send({
      type: 'action',
      action: 'hilos_login',
      data: { email: 'analytics_entry@example.test', password: 'typed' },
    })
    // Neither a later welcome nor another socket changes the first verdict.
    first.welcome({ analyticsEnabled: false })
    connect().welcome({ analyticsEnabled: false })
    connect().welcome({ analyticsEnabled: undefined })
    connect().welcome({ protectedMode: { active: true } })
    const last = connect()
    last.welcome({ protectedMode: { active: false } })
    last.send(arrival)

    const seen = [
      { admitted: true, sent: [{ admitted: true, frame: arrival }] },
      { admitted: false, sent: [] },
      { admitted: false, sent: [] },
      { admitted: false, sent: [] },
      { admitted: true, sent: [{ admitted: true, frame: arrival }] },
    ]
    expect(log.sockets).toEqual(seen)

    log.stop()
    last.send(arrival)
    connect().welcome()
    expect(log.sockets).toEqual(seen)
    expect(page.listenerCount('websocket')).toBe(0)
    for (const { socket } of [first, last]) {
      expect(socket.listenerCount('framereceived')).toBe(0)
      expect(socket.listenerCount('framesent')).toBe(0)
    }
  })
})

describe('expectAnalyticsBrowserEntrySent', () => {
  it('tells one arrival per admitted socket from a missing, repeated, foreign or changed one', async () => {
    const sent = (tab: ReturnType<typeof opening>, sockets: number) =>
      expectAnalyticsBrowserEntrySent(checks(), tab.log, source, sockets)

    const tab = opening()
    await expect(sent(tab, 1)).rejects.toThrow('poll did not reach 0')
    tab.arrive()
    tab.connect().welcome({ analyticsEnabled: false })
    await sent(tab, 1)
    await expect(sent(tab, 2)).rejects.toThrow('poll did not reach 0')
    const second = tab.connect()
    second.welcome()
    // Admitted and silent, although the first socket has sent its own.
    await expect(sent(tab, 1)).rejects.toThrow('poll did not reach 0')
    second.send(arrival)
    await sent(tab, 2)
    // A reconnect the scenario did not plan repeats the arrival too.
    tab.arrive()
    await sent(tab, 2)
    second.send(arrival)
    await expect(sent(tab, 2)).rejects.toThrow(
      'Socket 3 sent 2 analytics arrivals',
    )

    for (const [frame, refusal] of [
      [{ ...arrival, entryKey: OTHER_KEY }, 'sent the key of another'],
      [{ ...arrival, entryKey: ENTRY_KEY.slice(1) }, 'without a key'],
      [{ ...arrival, utmTerm: 'Summer' }, 'with wrong utmTerm'],
      [{ ...arrival, utmMedium: null }, 'with wrong utmMedium'],
      [{ ...arrival, issue: '42' }, 'with wrong issue'],
      // The wire drops an undefined field, so this frame lacks it.
      [{ ...arrival, utmContent: undefined }, 'with wrong utmContent'],
    ] as const) {
      const wrong = opening()
      wrong.arrive()
      wrong.arrive(frame)
      await expect(sent(wrong, 2)).rejects.toThrow(refusal)
    }

    for (const welcome of [undefined, { analyticsEnabled: false }]) {
      const uninvited = opening()
      const connection = uninvited.connect()
      if (welcome !== undefined) connection.welcome(welcome)
      connection.send(arrival)
      connection.welcome()
      await expect(sent(uninvited, 1)).rejects.toThrow('without admission')
    }
  })
})

describe('waitAnalyticsBrowserEntry', () => {
  it('rotates before each probe, repeats only a zero and fails on anything else at once', async () => {
    const wait = (
      tab: ReturnType<typeof opening>,
      answers: readonly (() => Record<string, unknown>)[],
      rotated: () => Record<string, unknown> = () => ({ rotated: true }),
    ) => {
      let probes = 0
      const { send, requests } = channel('probe', [], async (command) =>
        command === ROTATE ? rotated() : answers[probes++]?.(),
      )
      return {
        requests,
        result: waitAnalyticsBrowserEntry(checks(), send, tab.log, source, 1),
      }
    }
    const tab = opening()
    tab.arrive()
    tab.arrive()
    const rotate = { command: ROTATE, payload: {} }
    const probe = {
      command: ENTRY_PROBE,
      payload: { entryKeys: [ENTRY_KEY, ENTRY_KEY], ...source },
    }
    const none = () => ({ count: 0 })
    const one = () => ({ count: 1 })

    const late = wait(tab, [none, none, one])
    await late.result
    expect(late.requests).toEqual([rotate, probe, rotate, probe, rotate, probe])

    const unrotated = wait(tab, [one], () => {
      throw new Error('Analytics journal is not writable on this node')
    })
    await expect(unrotated.result).rejects.toThrow(
      'Analytics journal is not writable on this node',
    )
    expect(unrotated.requests).toEqual([rotate])

    const refused = wait(tab, [
      () => {
        throw new Error('Cannot read analytics browser entry')
      },
      one,
    ])
    await expect(refused.result).rejects.toThrow(
      'Cannot read analytics browser entry',
    )
    expect(refused.requests).toEqual([rotate, probe])

    const impossible = wait(tab, [() => ({ count: 2 }), one])
    await expect(impossible.result).rejects.toThrow(
      'Invalid analytics browser-entry probe reply',
    )
    expect(impossible.requests).toEqual([rotate, probe])

    // A wrong arrival seen while waiting, and one seen as the entry was found.
    for (const [count, asked] of [
      [0, [rotate, probe, rotate]],
      [1, [rotate, probe]],
    ] as const) {
      const spoiled = opening()
      spoiled.arrive()
      spoiled.arrive()
      const { result, requests } = wait(spoiled, [
        () => {
          spoiled.arrive({ ...arrival, entryKey: OTHER_KEY })
          return { count }
        },
        one,
      ])
      await expect(result).rejects.toThrow('sent the key of another')
      expect(requests).toEqual(asked)
    }
  })
})
