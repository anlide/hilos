import { EventEmitter } from 'node:events'
import type { Expect, Page } from '@playwright/test'
import { describe, expect, it } from 'vitest'
import {
  analyticsPeriodHolds,
  analyticsPersonSeenTs,
  analyticsVisitEntryKey,
  expectAnalyticsBrowserEntrySent,
  waitAnalyticsBrowserEntry,
  waitAnalyticsBrowserSession,
  waitAnalyticsVisit,
  waitClusterAnalyticsDelivery,
  watchAnalyticsBrowserEntries,
  type AnalyticsBrowserEntryLog,
  type AnalyticsVisitProbe,
} from '../analytics.js'
import { clusterSettingsReplicaCount } from '../cluster.js'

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
  const poll = (
    read: () => Promise<unknown>,
    options?: { message?: string },
  ) => ({
    async toBe(wanted: unknown) {
      let last: unknown
      for (let round = 0; round < rounds; round += 1) {
        last = await read()
        if (last === wanted) return
      }
      const prefix = options?.message ? `${options.message}: ` : ''
      throw new Error(
        `${prefix}poll did not reach ${String(wanted)} (received ${String(last)})`,
      )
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
  it('requires an exact rotation reply before the first cluster arrival count', async () => {
    const tab = opening()
    tab.arrive()
    for (const [rotation, commands] of [
      [{}, [ROTATE]],
      [{ rotated: false }, [ROTATE, ENTRY_PROBE]],
    ] as const) {
      const { send, requests } = channel('first master', [], async (command) =>
        command === ROTATE ? rotation : { count: 1 },
      )
      const result = waitAnalyticsBrowserEntry(
        checks(),
        send,
        tab.log,
        source,
        1,
        {
          requireRotationReply: true,
        },
      )
      if (commands.length === 1) {
        await expect(result).rejects.toThrow(
          'Invalid analytics journal rotation reply',
        )
      } else {
        await result
      }
      expect(requests.map(({ command }) => command)).toEqual(commands)
    }
  })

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
    const legacy = wait(tab, [one], () => ({}))
    await legacy.result
    expect(legacy.requests).toEqual([rotate, probe])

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

const REQUEST_PROBE = 'test:analytics:sessionless-request'
const SETTINGS_PROBE = 'test:analytics:setting-changes'
const SETTING_KEY = 'example.analytics-delivery'
const SETTING_BEFORE = 4
const JOURNAL_NODES = ['a', 'b', 'c'] as const
const ORIGINAL_REQUEST = 'original'
const CONTROL_REQUESTS = JOURNAL_NODES.map((node) => `control-${node}`)

function requestProof(probeId: string) {
  return { probeId, expectedIpSha256: '0'.repeat(64) }
}

/** Drive the delivery check with individually scripted journal and reader replies. */
function clusterAnalytics({
  answer,
  rotate,
  replica,
  alreadyLoaded,
  controls = CONTROL_REQUESTS,
}: {
  answer?: (fact: string, round: number) => Record<string, unknown> | undefined
  rotate?: (node: string, round: number) => Promise<Record<string, unknown>>
  replica?: (index: number, round: number) => number
  alreadyLoaded?: boolean
  controls?: readonly string[]
} = {}) {
  const tab = opening()
  tab.arrive()
  tab.arrive()
  const events: string[] = []
  let round = 0
  const journals = JOURNAL_NODES.map(
    (node, index): Send =>
      async (command, payload) => {
        expect({ command, payload }).toEqual({ command: ROTATE, payload: {} })
        if (index === 0) round += 1
        events.push(`rotate-${node}`)
        return rotate?.(node, round) ?? { rotated: false }
      },
  )
  const reader: Send = async (command, payload) => {
    switch (command) {
      case ENTRY_PROBE:
        events.push('entry')
        expect(payload).toEqual({
          entryKeys: [ENTRY_KEY, ENTRY_KEY],
          ...source,
        })
        return answer?.('entry', round) ?? { count: 1 }
      case REQUEST_PROBE: {
        const probeId = String(payload.probeId)
        expect(payload).toEqual(requestProof(probeId))
        events.push(probeId)
        return answer?.(probeId, round) ?? { result: 'match' }
      }
      case SETTINGS_PROBE:
        events.push('changes')
        expect(payload).toEqual({ settingKey: SETTING_KEY })
        return answer?.('changes', round) ?? { count: SETTING_BEFORE + 1 }
      default:
        throw new Error('Unexpected analytics test command')
    }
  }
  const replicas = [2, 7].map((before, index) => ({
    before,
    async read() {
      events.push(`replica-${index}`)
      return replica?.(index, round) ?? before + 1
    },
  }))
  const wait = () =>
    waitClusterAnalyticsDelivery(checks(), {
      journals,
      reader,
      browserEntry: { log: tab.log, source, sockets: 2, alreadyLoaded },
      request: requestProof(ORIGINAL_REQUEST),
      setting: { key: SETTING_KEY, before: SETTING_BEFORE, replicas },
      async sendControlRequests() {
        events.push('repeat-write', ...controls.map((probe) => `send-${probe}`))
        return controls.map(requestProof)
      },
    })
  return { tab, events, wait }
}

describe('waitClusterAnalyticsDelivery', () => {
  it('rotates all journals, waits for both copies and every control, then reads the originals again', async () => {
    let release!: () => void
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    let rotating!: () => void
    const started = new Promise<void>((resolve) => {
      rotating = resolve
    })
    const { events, wait } = clusterAnalytics({
      async rotate(node, round) {
        if (node === 'a' && round === 1) {
          rotating()
          await held
        }
        return { rotated: node === 'b' }
      },
      answer(fact, round) {
        if (round === 1 && fact === 'entry') return { count: 0 }
        if (round === 1 && fact === ORIGINAL_REQUEST)
          return { result: 'absent' }
        if (round === 1 && fact === 'changes') return { count: SETTING_BEFORE }
        if (round === 4 && fact === 'control-c') return { result: 'absent' }
      },
      replica(index, round) {
        if (index === 0) return 3
        return round < 3 ? 7 : 8
      },
    })

    const result = wait()
    await started
    try {
      expect(events).toEqual(['rotate-a', 'rotate-b', 'rotate-c'])
    } finally {
      release()
    }
    await result

    const rotations = ['rotate-a', 'rotate-b', 'rotate-c']
    const originals = [
      'entry',
      ORIGINAL_REQUEST,
      'changes',
      'replica-0',
      'replica-1',
    ]
    expect(events).toEqual([
      ...rotations,
      ...originals,
      ...rotations,
      'entry',
      ORIGINAL_REQUEST,
      'changes',
      'replica-1',
      ...rotations,
      'replica-1',
      'repeat-write',
      'send-control-a',
      'send-control-b',
      'send-control-c',
      ...rotations,
      ...CONTROL_REQUESTS,
      ...rotations,
      'control-c',
      ...rotations,
      ...originals,
    ])
  })

  it('fails in the offending round on an invalid reply, extra change or lost observation', async () => {
    const cases: {
      options: Parameters<typeof clusterAnalytics>[0]
      error: string
      rounds: number
    }[] = [
      {
        options: { rotate: async () => ({ rotated: true, extra: null }) },
        error: 'Invalid analytics journal rotation reply',
        rounds: 1,
      },
      {
        options: { rotate: async () => ({ rotated: 'yes' }) },
        error: 'Invalid analytics journal rotation reply',
        rounds: 1,
      },
      {
        options: {
          rotate: async () => {
            throw new Error('server details')
          },
        },
        error: `Analytics command failed: ${ROTATE}`,
        rounds: 1,
      },
      {
        options: {
          answer(fact) {
            if (fact === 'entry') throw new Error('server details')
          },
        },
        error: `Analytics command failed: ${ENTRY_PROBE}`,
        rounds: 1,
      },
      {
        options: {
          answer: (fact) =>
            fact === ORIGINAL_REQUEST ? { result: 'duplicate' } : undefined,
        },
        error: 'Analytics sessionless-request probe: duplicate',
        rounds: 1,
      },
      {
        options: {
          answer: (fact) =>
            fact === 'changes' ? { count: SETTING_BEFORE + 2 } : undefined,
        },
        error: 'Unexpected analytics setting-changes count',
        rounds: 1,
      },
      {
        options: {
          alreadyLoaded: true,
          answer: (fact) => (fact === 'entry' ? { count: 0 } : undefined),
        },
        error: 'A loaded analytics browser entry disappeared',
        rounds: 1,
      },
      {
        options: {
          answer(fact, round) {
            if (fact === 'entry' && round === 3) return { count: 0 }
          },
        },
        error: 'A loaded analytics browser entry disappeared',
        rounds: 3,
      },
      {
        options: {
          answer(fact, round) {
            if (fact === ORIGINAL_REQUEST && round === 3)
              return { result: 'absent' }
          },
        },
        error: 'A loaded analytics sessionless request disappeared',
        rounds: 3,
      },
      {
        options: {
          answer(fact, round) {
            if (fact === ORIGINAL_REQUEST && round === 3)
              return { result: 'duplicate' }
          },
        },
        error: 'Analytics sessionless-request probe: duplicate',
        rounds: 3,
      },
      {
        options: {
          answer(fact, round) {
            if (fact === 'changes' && round === 3)
              return { count: SETTING_BEFORE }
          },
        },
        error: 'Unexpected analytics setting-changes count',
        rounds: 3,
      },
      {
        options: {
          replica(index, round) {
            if (index === 1) return 8
            return round === 3 ? 2 : 3
          },
        },
        error: 'A cluster settings replica count decreased',
        rounds: 3,
      },
      {
        options: {
          answer(fact, round) {
            if (fact === 'control-c' && round === 2)
              return { result: 'duplicate' }
          },
        },
        error: 'Analytics sessionless-request probe: duplicate',
        rounds: 2,
      },
      {
        options: {
          answer: (fact, round) =>
            fact === 'changes' && round === 3
              ? { count: SETTING_BEFORE + 2 }
              : undefined,
        },
        error: 'Unexpected analytics setting-changes count',
        rounds: 3,
      },
      {
        options: { controls: CONTROL_REQUESTS.slice(1) },
        error: 'Expected one fresh analytics control request per journal node',
        rounds: 1,
      },
      {
        options: { controls: [ORIGINAL_REQUEST, ...CONTROL_REQUESTS.slice(1)] },
        error: 'Expected one fresh analytics control request per journal node',
        rounds: 1,
      },
    ]
    for (const { options, error, rounds } of cases) {
      const { events, wait } = clusterAnalytics(options)
      await expect(wait()).rejects.toThrow(
        expect.objectContaining({ message: error }),
      )
      expect(events.filter((event) => event === 'rotate-a')).toHaveLength(
        rounds,
      )
    }

    const spoiled = clusterAnalytics({
      answer(fact, round) {
        if (fact === 'entry' && round === 3) {
          spoiled.tab.arrive({ ...arrival, entryKey: OTHER_KEY })
        }
      },
    })
    await expect(spoiled.wait()).rejects.toThrow('sent the key of another')
  })
})

describe('clusterSettingsReplicaCount', () => {
  it('reads the receiving master’s settings count and distinguishes an empty map from an invalid reply', () => {
    expect(clusterSettingsReplicaCount({ dbReplicasByCollection: [] })).toBe(0)
    expect(clusterSettingsReplicaCount({ dbReplicasByCollection: {} })).toBe(0)
    expect(
      clusterSettingsReplicaCount({ dbReplicasByCollection: { other: 12 } }),
    ).toBe(0)
    expect(
      clusterSettingsReplicaCount({
        dbReplicasByCollection: { settings: 9, other: 12 },
      }),
    ).toBe(9)
    expect(() => clusterSettingsReplicaCount({})).toThrow(
      'Invalid cluster DB replica counts by collection',
    )
    for (const invalid of [null, 12, 'settings', [1]]) {
      expect(() =>
        clusterSettingsReplicaCount({ dbReplicasByCollection: invalid }),
      ).toThrow('Invalid cluster DB replica counts by collection')
    }
    for (const settings of [
      -1,
      1.5,
      '2',
      undefined,
      Number.MAX_SAFE_INTEGER + 1,
    ]) {
      expect(() =>
        clusterSettingsReplicaCount({ dbReplicasByCollection: { settings } }),
      ).toThrow('Invalid cluster settings replica count')
    }
  })
})

const VISIT_PROBE = 'test:analytics:visit'
const VISIT_WAITING = {
  state: 'waiting',
  browserSessionId: null,
  visitNo: null,
  publishedGeneration: null,
  matchedActionCount: 0,
}
const VISIT_READY = {
  state: 'ready',
  browserSessionId: 19,
  visitNo: 4,
  publishedGeneration: 12,
  matchedActionCount: 2,
}
const VISIT_REQUEST: AnalyticsVisitProbe = {
  afterGeneration: 7,
  actions: [
    { entryKey: ENTRY_KEY, actionName: 'Save_Item', occurrence: 1 },
    { entryKey: OTHER_KEY, actionName: 'Confirm_Item', occurrence: 2 },
  ],
}

describe('analyticsVisitEntryKey', () => {
  it('selects the single standalone opening key and rejects missing, reconnected or invalid arrivals', () => {
    const clean = opening()
    clean.arrive()
    expect(analyticsVisitEntryKey(clean.log, source)).toBe(ENTRY_KEY)

    // An unadmitted silent socket beside the one admitted arrival stays valid.
    clean.connect().welcome({ analyticsEnabled: false })
    expect(analyticsVisitEntryKey(clean.log, source)).toBe(ENTRY_KEY)

    const anotherTab = opening()
    anotherTab.arrive({ ...arrival, entryKey: OTHER_KEY })
    expect(analyticsVisitEntryKey(anotherTab.log, source)).toBe(OTHER_KEY)

    const forbidden = [
      ENTRY_KEY,
      OTHER_KEY,
      'Letter',
      'Spring Preview',
      'Feature',
      'OtherSource',
    ]
    const expectFailure = (
      log: AnalyticsBrowserEntryLog,
      expectedMessage: string,
    ) => {
      let error: unknown
      try {
        analyticsVisitEntryKey(log, source)
      } catch (caught) {
        error = caught
      }
      expect(error).toBeInstanceOf(Error)
      const message = (error as Error).message
      expect(message).toBe(expectedMessage)
      for (const snippet of forbidden) {
        expect(message).not.toContain(snippet)
      }
    }

    const empty = opening()
    expectFailure(
      empty.log,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const disabled = opening()
    disabled.connect().welcome({ analyticsEnabled: false })
    expectFailure(
      disabled.log,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const silent = opening()
    silent.connect().welcome()
    expectFailure(
      silent.log,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const reconnected = opening()
    reconnected.arrive()
    reconnected.arrive()
    expectFailure(
      reconnected.log,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const extraAdmitted = opening()
    extraAdmitted.arrive()
    extraAdmitted.connect().welcome()
    expectFailure(
      extraAdmitted.log,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const mismatchedSocket: AnalyticsBrowserEntryLog = {
      sockets: [
        { admitted: true, sent: [] },
        { admitted: false, sent: [{ admitted: true, frame: arrival }] },
      ],
      stop() {},
    }
    expectFailure(
      mismatchedSocket,
      'Analytics visit probe requires one admitted socket with one arrival',
    )

    const repeated = opening()
    const first = repeated.arrive()
    first.send(arrival)
    expectFailure(repeated.log, 'Socket 1 sent 2 analytics arrivals')

    const uninvited = opening()
    const pending = uninvited.connect()
    pending.send(arrival)
    pending.welcome()
    expectFailure(
      uninvited.log,
      'Socket 1 sent an analytics arrival without admission',
    )

    const wrongSource = opening()
    wrongSource.arrive({ ...arrival, utmSource: 'OtherSource' })
    expectFailure(
      wrongSource.log,
      'Socket 1 sent an analytics arrival with wrong utmSource',
    )

    const malformedKey = opening()
    malformedKey.arrive({ ...arrival, entryKey: ENTRY_KEY.slice(1) })
    expectFailure(
      malformedKey.log,
      'Socket 1 sent an analytics arrival without a key',
    )
  })
})

describe('waitAnalyticsVisit', () => {
  it('rotates every named journal in parallel before each read and returns ready without an extra probe', async () => {
    const log: string[] = []
    let release!: () => void
    const held = new Promise<void>((resolve) => {
      release = resolve
    })
    let slowStarted!: () => void
    const started = new Promise<void>((resolve) => {
      slowStarted = resolve
    })
    let firstRotation = true
    const slow = channel('slow', log, async (command) => {
      if (command === ROTATE && firstRotation) {
        firstRotation = false
        slowStarted()
        await held
      }
      return { rotated: true }
    })
    const idle = channel('idle', log, async () => ({ rotated: false }))
    let probes = 0
    const reader = channel('reader', log, async (command) => {
      if (command === ROTATE) return { rotated: true }
      probes += 1
      return probes < 3 ? VISIT_WAITING : VISIT_READY
    })

    const waiting = waitAnalyticsVisit(checks(), reader.send, VISIT_REQUEST, [
      slow.send,
      idle.send,
      reader.send,
    ])
    await started
    try {
      expect(log).toEqual(['slow:rotate', 'idle:rotate', 'reader:rotate'])
    } finally {
      release()
    }
    const ready = await waiting

    expect(ready).toEqual(VISIT_READY)
    const round = [
      'slow:rotate',
      'idle:rotate',
      'reader:rotate',
      'reader:probe',
    ]
    expect(log).toEqual([...round, ...round, ...round])
    expect(slow.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
    ])
    expect(idle.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
      { command: ROTATE, payload: {} },
    ])
    expect(reader.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
    ])

    const singleProbe: AnalyticsVisitProbe = {
      afterGeneration: 0,
      actions: [
        { entryKey: ENTRY_KEY, actionName: 'Save_Item', occurrence: 1 },
      ],
    }
    const singleReady = {
      state: 'ready',
      browserSessionId: 5,
      visitNo: 1,
      publishedGeneration: 1,
      matchedActionCount: 1,
    }
    let singleProbes = 0
    const single = channel('single', [], async (command) => {
      if (command === ROTATE) return { rotated: singleProbes > 0 }
      singleProbes += 1
      return singleProbes === 1 ? VISIT_WAITING : singleReady
    })
    await expect(
      waitAnalyticsVisit(checks(), single.send, singleProbe),
    ).resolves.toEqual(singleReady)
    expect(single.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: singleProbe },
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: singleProbe },
    ])
  })

  it('fails immediately on empty journals, rotation or read errors, and leaks nothing on failure or timeout', async () => {
    const forbidden = [
      ENTRY_KEY,
      OTHER_KEY,
      'Save_Item',
      'Confirm_Item',
      'node-secret',
      'read-secret',
      '19',
      'browserSessionId',
      'visitNo',
      'publishedGeneration',
      'matchedActionCount',
      'waiting',
    ]
    const expectRejected = async (
      action: Promise<unknown>,
      expected: string,
      exact = true,
    ) => {
      let error: unknown
      try {
        await action
      } catch (caught) {
        error = caught
      }
      expect(error).toBeInstanceOf(Error)
      const message = (error as Error).message
      if (exact) {
        expect(message).toBe(expected)
      } else {
        expect(message).toContain(expected)
      }
      for (const snippet of forbidden) {
        expect(message).not.toContain(snippet)
      }
    }

    const unused = channel('unused', [])
    await expectRejected(
      waitAnalyticsVisit(checks(), unused.send, VISIT_REQUEST, []),
      'Analytics visit wait requires at least one journal node',
    )
    expect(unused.requests).toEqual([])

    const failedRotateLog: string[] = []
    const readerForRotateError = channel('reader', failedRotateLog)
    const brokenRotate = channel('broken', failedRotateLog, async () => {
      throw new Error(`node-secret ${ENTRY_KEY} Save_Item`)
    })
    await expectRejected(
      waitAnalyticsVisit(checks(), readerForRotateError.send, VISIT_REQUEST, [
        brokenRotate.send,
        readerForRotateError.send,
      ]),
      'Analytics command failed: test:analytics:rotate',
    )
    expect(failedRotateLog).toEqual(['broken:rotate', 'reader:rotate'])

    const badRotateLog: string[] = []
    const readerForBadRotate = channel('reader', badRotateLog)
    const badRotate = channel('bad', badRotateLog, async () => ({
      rotated: 'yes',
      extra: ENTRY_KEY,
    }))
    await expectRejected(
      waitAnalyticsVisit(checks(), readerForBadRotate.send, VISIT_REQUEST, [
        badRotate.send,
      ]),
      'Invalid analytics journal rotation reply',
    )
    expect(badRotateLog).toEqual(['bad:rotate'])

    const invalidProbeNode = channel('probe', [], async (command) =>
      command === ROTATE ? { rotated: true } : VISIT_READY,
    )
    await expectRejected(
      waitAnalyticsVisit(checks(), invalidProbeNode.send, {
        afterGeneration: 7,
        actions: [{ entryKey: ENTRY_KEY, actionName: '   ', occurrence: 1 }],
      }),
      'Invalid analytics visit probe',
    )
    expect(invalidProbeNode.requests).toEqual([
      { command: ROTATE, payload: {} },
    ])

    const failedRead = channel('probe', [], async (command) => {
      if (command === ROTATE) return { rotated: true }
      throw new Error(`read-secret ${ENTRY_KEY} Save_Item 19`)
    })
    await expectRejected(
      waitAnalyticsVisit(checks(), failedRead.send, VISIT_REQUEST),
      'Analytics command failed: test:analytics:visit',
    )
    expect(failedRead.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
    ])

    const staleReply = channel('probe', [], async (command) =>
      command === ROTATE
        ? { rotated: true }
        : { ...VISIT_READY, publishedGeneration: 7 },
    )
    await expectRejected(
      waitAnalyticsVisit(checks(), staleReply.send, VISIT_REQUEST),
      'Invalid analytics visit probe reply',
    )
    expect(staleReply.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
    ])

    const alwaysWaiting = channel('probe', [], async (command) =>
      command === ROTATE ? { rotated: false } : VISIT_WAITING,
    )
    await expectRejected(
      waitAnalyticsVisit(checks(2), alwaysWaiting.send, VISIT_REQUEST),
      'Analytics visit probe did not become ready',
      false,
    )
    expect(alwaysWaiting.requests).toEqual([
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
      { command: ROTATE, payload: {} },
      { command: VISIT_PROBE, payload: VISIT_REQUEST },
    ])

    const skippedPoll = {
      poll: () => ({
        async toBe() {},
      }),
    } as unknown as Expect
    await expectRejected(
      waitAnalyticsVisit(skippedPoll, unused.send, VISIT_REQUEST),
      'Analytics visit probe did not return a ready result',
    )
  })
})
