import { afterEach, assert, beforeEach, describe, expect, it, vi } from 'vitest'
import { z } from 'zod'
import { ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type ConnectionState,
  type TableWindowDescriptorSource,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import {
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PROTECTED_MODE,
} from '../../src/protocol/constants.js'
import { type ProjectSignalSchemas } from '../../src/protocol/parseSignal.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../src/state/signal.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { bindTableViewport } from '../../src/subscription/bindTableViewport.js'
import { TableViewportController } from '../../src/table/TableViewportController.js'
import { type TablePresentationChange } from '../../src/table/tableViewportGeometry.js'
import { INTEGRATIONS_SERVICE_KEYS_TABLE } from '../../src/table/tableWindowApplication.js'
import { signUploadChunk } from '../../src/uploads/uploadProtocol.js'
import {
  readWireContract,
  type WireContractCase,
} from '../wireContract/wireContract.js'

/**
 * Scripted stand-in for the browser WebSocket. Nothing fires on its own —
 * tests drive open/message/close/error explicitly, mirroring how the real
 * socket calls back asynchronously.
 */
class MockWebSocket implements WebSocketLike {
  static instances: MockWebSocket[] = []

  readonly url: string
  readonly sent: (string | ArrayBuffer | Blob)[] = []
  bufferedAmount = 0
  readyState?: number
  closeCalls = 0

  private readonly listeners = new Map<
    string,
    ((event: { data?: unknown }) => void)[]
  >()

  constructor(url: string) {
    this.url = url
    MockWebSocket.instances.push(this)
  }

  static get last(): MockWebSocket {
    const instance = MockWebSocket.instances.at(-1)
    if (instance === undefined) {
      throw new Error('No MockWebSocket has been constructed')
    }
    return instance
  }

  send(data: string | ArrayBuffer | Blob): void {
    this.sent.push(data)
  }

  close(): void {
    this.closeCalls += 1
  }

  addEventListener(
    type: string,
    listener: (event: { data?: unknown }) => void,
  ): void {
    const list = this.listeners.get(type) ?? []
    list.push(listener)
    this.listeners.set(type, list)
  }

  emit(type: string, event: { data?: unknown } = {}): void {
    for (const listener of this.listeners.get(type) ?? []) {
      listener(event)
    }
  }

  open(): void {
    this.emit('open')
  }

  message(data: string): void {
    this.emit('message', { data })
  }

  drop(): void {
    this.emit('close')
  }

  fail(): void {
    this.emit('error')
  }
}

const WELCOME_A = '{"type":"handshake","data":{"build":"build-a"}}'
const WELCOME_B = '{"type":"handshake","data":{"build":"build-b"}}'
const ANALYTICS_WELCOME =
  '{"type":"handshake","data":{"build":"build-a","analyticsEnabled":true}}'

describe('table presentation dispatch', () => {
  function source(name: string, events: string[]): TableWindowDescriptorSource {
    return {
      descriptor: () => null,
      withPresentationUpdate<T>(
        change: TablePresentationChange,
        update: () => T,
      ): T {
        events.push(`${name}:${change.kind}`)
        try {
          return update()
        } finally {
          events.push(`${name}:finally`)
        }
      },
    }
  }

  it('nests all optional sources around one update and returns its value', () => {
    const { connection } = createConnection()
    const events: string[] = []
    const update = vi.fn(() => {
      events.push('update')
      return 42
    })
    expect(
      connection.withTablePresentationUpdate({ kind: 'window' }, update),
    ).toBe(42)
    events.length = 0
    update.mockClear()
    connection.registerTableWindow('first', source('first', events))
    connection.registerTableWindow('legacy', { descriptor: () => null })
    connection.registerTableWindow('last', source('last', events))

    expect(
      connection.withTablePresentationUpdate({ kind: 'window' }, update),
    ).toBe(42)
    expect(update).toHaveBeenCalledTimes(1)
    expect(events).toEqual([
      'first:window',
      'last:window',
      'update',
      'last:finally',
      'first:finally',
    ])
  })

  it('unwinds every source on throw and uses current registrations on the next call', () => {
    const { connection } = createConnection()
    const events: string[] = []
    connection.registerTableWindow('first', source('old', events))
    connection.registerTableWindow('last', source('last', events))
    expect(() =>
      connection.withTablePresentationUpdate({ kind: 'window' }, () => {
        events.push('throw')
        throw new Error('publication failed')
      }),
    ).toThrow('publication failed')
    expect(events).toEqual([
      'old:window',
      'last:window',
      'throw',
      'last:finally',
      'old:finally',
    ])

    connection.unregisterTableWindow('last')
    connection.registerTableWindow('first', source('remount', events))
    events.length = 0
    connection.withTablePresentationUpdate(
      { kind: 'rows', rowKeys: ['a'] },
      () => events.push('next'),
    )
    expect(events).toEqual(['remount:rows', 'next', 'remount:finally'])
  })

  it('unwinds earlier sources when a later preparation throws before publication', () => {
    const { connection } = createConnection()
    const events: string[] = []
    const update = vi.fn()
    connection.registerTableWindow('first', source('first', events))
    connection.registerTableWindow('throwing', {
      descriptor: () => null,
      withPresentationUpdate() {
        throw new Error('capture failed')
      },
    })
    expect(() =>
      connection.withTablePresentationUpdate({ kind: 'window' }, update),
    ).toThrow('capture failed')
    expect(update).not.toHaveBeenCalled()
    expect(events).toEqual(['first:window', 'first:finally'])
    connection.unregisterTableWindow('throwing')
    connection.withTablePresentationUpdate({ kind: 'window' }, update)
    expect(update).toHaveBeenCalledTimes(1)
  })

  it('holds page_response through every project listener and remembers it before delivery', () => {
    const { connection } = createConnection({
      projectSchemas: { page_response: z.looseObject({ page: z.string() }) },
    })
    const events: string[] = []
    connection.registerTableWindow('table', source('table', events))
    connection.on('projectSignal', () => events.push('early'))
    connection.on('projectSignal', () => events.push('late'))
    connection.on('signal', () => events.push('signal'))
    connection.connect()
    MockWebSocket.last.message(
      '{"type":"page_response","data":{"page":"main","payload":{"windows":{"table":{}}}}}',
    )
    expect(events).toEqual([
      'table:window',
      'early',
      'late',
      'table:finally',
      'signal',
    ])
    const replay = vi.fn()
    connection.on('projectSignal', replay)
    expect(replay).toHaveBeenCalledTimes(1)
    connection.close()
  })

  it('leaves other project signals in their existing dispatch path', () => {
    const { connection } = createConnection({
      projectSchemas: { subscription_page_state: z.looseObject({}) },
    })
    const events: string[] = []
    connection.registerTableWindow('table', source('table', events))
    connection.on('projectSignal', () => events.push('project'))
    connection.connect()
    MockWebSocket.last.message('{"type":"subscription_page_state","data":{}}')
    expect(events).toEqual(['project'])
    connection.close()
  })
})

function createConnection(
  overrides: {
    url?: string
    expectedBuild?: string
    projectSchemas?: ProjectSignalSchemas
  } = {},
) {
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: (url) => new MockWebSocket(url),
    random: () => 1,
    ...overrides,
  })
  const states: ConnectionState[] = []
  connection.on('state', (state) => states.push(state))
  return { connection, states }
}

const intl = Object.getOwnPropertyDescriptor(globalThis, 'Intl')
// Taken before any fake clock: the fake timers stand an Intl of their own in,
// and its formatters still answer from the engine's own prototype.
const engineDateTimeFormat = Intl.DateTimeFormat
const resolved = new engineDateTimeFormat().resolvedOptions()

/**
 * Make the engine report `timeZone` as this browser's zone, whatever zone the
 * machine running the suite is in.
 *
 * @param timeZone The zone the next reads report.
 */
function reportZone(timeZone: unknown): void {
  vi.spyOn(engineDateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({
    ...resolved,
    timeZone: timeZone as string,
  })
}

beforeEach(() => {
  vi.useFakeTimers()
  MockWebSocket.instances = []
  reportZone('Europe/Warsaw')
})

afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
  if (intl !== undefined) {
    Object.defineProperty(globalThis, 'Intl', intl)
  }
})

describe('connection machine', () => {
  it('emits typed page recovery on the existing socket without reconnecting or sending actions', () => {
    const { connection } = createConnection()
    const requests: Array<{ page: string; params: Record<string, unknown> }> =
      []
    connection.on('pageResubscribe', (signal) => requests.push(signal.data))
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    socket.message(WELCOME_A)
    socket.message(
      JSON.stringify({
        type: 'page_resubscribe',
        data: { page: 'picture', params: { room: '42' } },
      }),
    )
    socket.message('{"type":"page_resubscribe","data":{"page":"picture"}}')
    expect(requests).toEqual([{ page: 'picture', params: { room: '42' } }])
    expect(MockWebSocket.instances).toEqual([socket])
    expect(socket.closeCalls).toBe(0)
    expect(socket.sent).toEqual([])
    expect(connection.state).toBe('connected')
  })

  it('starts disconnected and walks connecting → connected', () => {
    const { connection, states } = createConnection()
    expect(connection.state).toBe('disconnected')

    connection.connect()
    expect(connection.state).toBe('connecting')
    expect(MockWebSocket.last.url).toBe(
      'ws://test/ws?browserTimeZone=Europe%2FWarsaw',
    )

    MockWebSocket.last.open()
    expect(connection.state).toBe('connected')
    expect(states).toEqual(['connecting', 'connected'])
  })

  it('ignores connect() unless disconnected', () => {
    const { connection } = createConnection()
    connection.connect()
    connection.connect()
    expect(MockWebSocket.instances).toHaveLength(1)
  })

  it('goes to reconnecting on a drop and retries with backoff', () => {
    const { connection, states } = createConnection()
    connection.connect()
    MockWebSocket.last.open()

    MockWebSocket.last.drop()
    expect(connection.state).toBe('reconnecting')

    // random() => 1 makes the first retry exactly baseDelayMs.
    vi.advanceTimersByTime(999)
    expect(MockWebSocket.instances).toHaveLength(1)
    vi.advanceTimersByTime(1)
    expect(MockWebSocket.instances).toHaveLength(2)

    MockWebSocket.last.open()
    expect(connection.state).toBe('connected')
    expect(states).toEqual([
      'connecting',
      'connected',
      'reconnecting',
      'connected',
    ])
  })

  it('keeps retrying with growing delays while attempts fail', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.drop()

    vi.advanceTimersByTime(1000) // attempt 0
    MockWebSocket.last.fail()
    vi.advanceTimersByTime(1999) // attempt 1 takes 2000
    expect(MockWebSocket.instances).toHaveLength(2)
    vi.advanceTimersByTime(1)
    expect(MockWebSocket.instances).toHaveLength(3)
  })

  it('marks the repair as dragging once the pauses reach the ceiling', () => {
    const { connection } = createConnection()
    const dragging: boolean[] = []
    connection.on('reconnectDragging', (value) => dragging.push(value))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.drop()
    expect(connection.reconnectDragging).toBe(false)

    // random() => 1 makes every pause its exact cap: 1000, 2000, 4000, 8000,
    // 16000, and then the ceiling. Five failures still look like a hiccup.
    for (const delay of [1000, 2000, 4000, 8000]) {
      vi.advanceTimersByTime(delay)
      MockWebSocket.last.fail()
      expect(connection.reconnectDragging).toBe(false)
    }

    vi.advanceTimersByTime(16000)
    MockWebSocket.last.fail()
    expect(connection.reconnectDragging).toBe(true)
    expect(dragging).toEqual([true])

    // The retries go on forever; the announcement does not repeat with them.
    vi.advanceTimersByTime(30000)
    MockWebSocket.last.fail()
    expect(dragging).toEqual([true])

    vi.advanceTimersByTime(30000)
    MockWebSocket.last.open()
    expect(connection.reconnectDragging).toBe(false)
    expect(dragging).toEqual([true, false])
  })

  it('resets the backoff after a successful connect', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.drop()

    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open() // success resets attempts
    MockWebSocket.last.drop()

    vi.advanceTimersByTime(1000) // first retry delay is base again
    expect(MockWebSocket.instances).toHaveLength(3)
  })

  it('treats a failed first connect as reconnecting, not disconnected', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.fail()
    expect(connection.state).toBe('reconnecting')
  })

  it('handles the error+close double-fire of one socket as a single drop', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.open()

    const socket = MockWebSocket.last
    socket.fail()
    socket.drop()

    vi.advanceTimersByTime(1000)
    expect(MockWebSocket.instances).toHaveLength(2)
    vi.runOnlyPendingTimers()
    expect(MockWebSocket.instances).toHaveLength(2)
  })

  it('ignores events from a replaced socket', () => {
    const { connection } = createConnection()
    connection.connect()
    const first = MockWebSocket.last
    first.open()
    first.drop()
    vi.advanceTimersByTime(1000)

    first.open() // stale socket coming back must not flip the state
    expect(connection.state).toBe('reconnecting')
  })

  it('close() cancels reconnect and ends in disconnected', () => {
    const { connection, states } = createConnection()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.drop()

    connection.close()
    expect(connection.state).toBe('disconnected')

    vi.runOnlyPendingTimers()
    expect(MockWebSocket.instances).toHaveLength(1)
    expect(states).toEqual([
      'connecting',
      'connected',
      'reconnecting',
      'disconnected',
    ])
  })

  it('close() closes a live socket and connect() starts fresh afterwards', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    connection.close()
    expect(socket.closeCalls).toBe(1)

    connection.connect()
    expect(connection.state).toBe('connecting')
    expect(MockWebSocket.instances).toHaveLength(2)
  })
})

describe('browser time zone on the socket url', () => {
  it('adds the zone after the configured query of an absolute url', () => {
    const { connection } = createConnection({
      url: 'wss://test.example:8443/ws?room=7&debug&note=a%20b',
    })
    connection.connect()

    expect(MockWebSocket.last.url).toBe(
      'wss://test.example:8443/ws?room=7&debug&note=a%20b&browserTimeZone=Europe%2FWarsaw',
    )
  })

  it('adds the zone to a relative url', () => {
    const { connection } = createConnection({ url: '/ws' })
    connection.connect()

    expect(MockWebSocket.last.url).toBe('/ws?browserTimeZone=Europe%2FWarsaw')
  })

  it('replaces every copy of the reserved parameter standing in the configured url', () => {
    const { connection } = createConnection({
      url: '/ws?browserTimeZone=Mars%2FStale&room=7&browser%54imeZone=Asia%2FTokyo',
    })
    connection.connect()

    expect(MockWebSocket.last.url).toBe(
      '/ws?room=7&browserTimeZone=Europe%2FWarsaw',
    )
  })

  it('carries the zone beside a presented pass', () => {
    const { connection } = createConnection({ url: '/ws?room=7' })
    connection.connect()
    MockWebSocket.last.open()

    connection.presentProtectedModePass('the key')

    expect(MockWebSocket.last.url).toBe(
      '/ws?room=7&browserTimeZone=Europe%2FWarsaw&hilosPass=the%20key',
    )
  })

  it('reads the zone again for the socket a reconnect opens', () => {
    const { connection } = createConnection({
      url: '/ws?browserTimeZone=Mars%2FStale',
    })
    connection.connect()
    MockWebSocket.last.open()

    reportZone('Asia/Tokyo')
    MockWebSocket.last.drop()
    vi.advanceTimersByTime(1000)

    expect(MockWebSocket.instances).toHaveLength(2)
    expect(MockWebSocket.last.url).toBe('/ws?browserTimeZone=Asia%2FTokyo')
  })

  it.each([
    ['an unusable name', () => reportZone('+02:00')],
    [
      'a throwing resolver',
      () =>
        vi
          .spyOn(engineDateTimeFormat.prototype, 'resolvedOptions')
          .mockImplementation(() => {
            throw new RangeError('refused')
          }),
    ],
    [
      'no Intl at all',
      () =>
        Object.defineProperty(globalThis, 'Intl', {
          configurable: true,
          value: undefined,
        }),
    ],
  ])(
    'leaves the parameter out and still connects on %s',
    (_label, silenceBrowser) => {
      const { connection, states } = createConnection({
        url: '/ws?room=7&browserTimeZone=Mars%2FStale',
      })
      silenceBrowser()
      connection.connect()
      MockWebSocket.last.open()

      expect(MockWebSocket.last.url).toBe('/ws?room=7')
      expect(states).toEqual(['connecting', 'connected'])
    },
  )

  it("names neither the project's zone nor the person's own when the browser cannot say", () => {
    const { connection } = createConnection({
      projectSchemas: { handshake_response: z.looseObject({}) },
    })
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      JSON.stringify({
        type: 'handshake',
        data: { build: 'build-a', projectTimeZone: 'America/New_York' },
      }),
    )
    MockWebSocket.last.message(
      JSON.stringify({
        type: 'handshake_response',
        data: { entities: { currentUser: { id: 1, timeZone: 'Asia/Tokyo' } } },
      }),
    )
    expect(connection.projectTimeZone).toBe('America/New_York')

    reportZone(undefined)
    MockWebSocket.last.drop()
    vi.advanceTimersByTime(1000)

    expect(MockWebSocket.last.url).toBe('ws://test/ws')
  })
})

describe('keepalive', () => {
  it('pings every interval while connected and stops on drop', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    vi.advanceTimersByTime(40000)
    expect(socket.sent).toEqual(['ping'])
    vi.advanceTimersByTime(40000)
    expect(socket.sent).toEqual(['ping', 'ping'])

    socket.drop()
    vi.advanceTimersByTime(120000)
    expect(socket.sent).toEqual(['ping', 'ping'])
  })

  it('sends the keepalive text of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/ping.json').prove({
      keepalive: (contractCase) => {
        vi.advanceTimersByTime(40000)
        contractCase.expectSent(socket.sent[0] as string)
      },
    })
  })

  it('stops pinging after close()', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    connection.close()
    vi.advanceTimersByTime(120000)
    expect(socket.sent).toEqual([])
  })
})

describe('analytics entry send', () => {
  const unknownSource = {
    entryKey: 'fedcba9876543210fedcba9876543210',
    referrerDomain: null,
    utmSource: null,
    utmMedium: null,
    utmCampaign: null,
    utmTerm: null,
    utmContent: null,
  }

  it('sends both wire samples through the open socket', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    socket.message(ANALYTICS_WELCOME)
    expect(socket.sent).toEqual([])

    await readWireContract('frame/analytics_entry.json').prove({
      'all-fields': (contractCase: WireContractCase) => {
        const entry = {
          entryKey: '0123456789abcdef0123456789abcdef',
          referrerDomain: 'News.Example.',
          utmSource: ' Newsletter ',
          utmMedium: 'Email',
          utmCampaign: 'Spring Preview',
          utmTerm: 'Été',
          utmContent: 'Feature',
          page: '/preview',
        }
        expect(connection.sendAnalyticsEntry(entry)).toBe(true)
        const sent = socket.sent.at(-1)
        assert(typeof sent === 'string')
        contractCase.expectSent(sent)
      },
      unknown: (contractCase: WireContractCase) => {
        expect(connection.sendAnalyticsEntry(unknownSource)).toBe(true)
        const sent = socket.sent.at(-1)
        assert(typeof sent === 'string')
        contractCase.expectSent(sent)
      },
    })
    expect(socket.sent).toHaveLength(2)
  })

  it('drops each unusable source and declines malformed arrival keys', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    socket.message(ANALYTICS_WELCOME)

    for (const entryKey of [
      'draft',
      unknownSource.entryKey.toUpperCase(),
      unknownSource.entryKey + '\n',
    ]) {
      expect(
        connection.sendAnalyticsEntry({ ...unknownSource, entryKey }),
      ).toBe(false)
    }
    expect(socket.sent).toEqual([])

    const label = '🪻'.repeat(255)
    const entry = {
      ...unknownSource,
      referrerDomain: '192.0.2.1',
      utmSource: 'See https://news.example',
      utmMedium: 3 as unknown as string,
      utmCampaign: label + 's',
      utmTerm: ' ' + label + ' ',
      utmContent: 'Spring%2FCatalog',
    }
    expect(connection.sendAnalyticsEntry(entry)).toBe(true)
    expect(socket.sent).toEqual([
      JSON.stringify({
        type: 'analytics_entry',
        ...unknownSource,
        utmTerm: label,
      }),
    ])
  })

  it('allows a welcome listener to send and resets the permission across sockets', () => {
    const { connection } = createConnection()
    connection.connect()
    const first = MockWebSocket.last
    first.open()
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    const stop = connection.on('handshake', () => {
      expect(connection.sendAnalyticsEntry(unknownSource)).toBe(true)
    })
    first.message(ANALYTICS_WELCOME)
    stop()
    expect(first.sent).toHaveLength(1)

    first.drop()
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    vi.advanceTimersByTime(1000)
    const second = MockWebSocket.last
    second.open()
    first.message(ANALYTICS_WELCOME)
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    second.message(WELCOME_A)
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    second.message(
      JSON.stringify({
        type: SIGNAL_TYPE_HANDSHAKE,
        data: { build: 'build-a', analyticsEnabled: false },
      }),
    )
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    expect(second.sent).toEqual([])
  })

  it('uses the normal protected-mode and socket readiness checks', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    socket.message(ANALYTICS_WELCOME)
    socket.message(
      JSON.stringify({
        type: SIGNAL_TYPE_PROTECTED_MODE,
        data: { active: true, acceptsPass: true },
      }),
    )
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    socket.message(
      JSON.stringify({
        type: SIGNAL_TYPE_PROTECTED_MODE,
        data: { active: false, acceptsPass: true },
      }),
    )
    socket.readyState = WebSocket.CLOSING
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(false)
    expect(socket.sent).toEqual([])
    socket.readyState = WebSocket.OPEN
    expect(connection.sendAnalyticsEntry(unknownSource)).toBe(true)
  })
})

describe('action send', () => {
  it('frames an action as {type:action, action, data} while connected', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.readyState = WebSocket.OPEN
    socket.open()

    expect(connection.sendAction('message', { content: 'hi' })).toBe(true)
    expect(socket.sent).toEqual([
      '{"type":"action","action":"message","data":{"content":"hi"}}',
    ])
  })

  it('sends the action frames of its wire contract sample', async () => {
    const send = (
      contractCase: WireContractCase,
      data: { label: string },
      requestId?: string,
      pageSubscriptionProof?: string,
    ): void => {
      const { connection } = createConnection()
      connection.connect()
      const socket = MockWebSocket.last
      socket.readyState = WebSocket.OPEN
      socket.open()

      expect(
        connection.sendAction(
          'probe_action',
          data,
          requestId,
          pageSubscriptionProof,
        ),
      ).toBe(true)
      expect(socket.sent).toHaveLength(1)
      const [frame] = socket.sent
      if (typeof frame !== 'string') {
        throw new Error(
          `The ${contractCase.name} action did not send a text frame`,
        )
      }
      contractCase.expectSent(frame)
    }

    await readWireContract('frame/action.json').prove({
      tracked: (contractCase) =>
        send(contractCase, { label: 'Draft' }, 'req-1'),
      untracked: (contractCase) => send(contractCase, { label: 'Preview' }),
      'page-proof': (contractCase) =>
        send(contractCase, { label: 'Review' }, 'req-2', 'a'.repeat(64)),
    })
  })

  it('sends and settles the tracked contact visibility wire contract', async () => {
    const action = 'hilos_contacts_contact_visibility_set'
    const data = { id: 1, visible: false }

    function connect() {
      const { connection } = createConnection()
      connection.connect()
      const socket = MockWebSocket.last
      socket.readyState = WebSocket.OPEN
      socket.open()

      return { connection, socket }
    }

    function receive(contractCase: WireContractCase) {
      const { connection, socket } = connect()
      const handle = new ActionLifecycle(connection).dispatch(action, data)
      socket.message(contractCase.text)
      return handle.done
    }

    await readWireContract(
      'action/hilos_contacts_contact_visibility_set.json',
    ).prove({
      request: (contractCase) => {
        const { connection, socket } = connect()
        expect(connection.sendAction(action, data, '1')).toBe(true)
        expect(socket.sent).toHaveLength(1)
        const [frame] = socket.sent
        if (typeof frame !== 'string') {
          throw new Error('The visibility action did not send a text frame')
        }
        contractCase.expectSent(frame)
      },
      reply: async (contractCase) => {
        await expect(receive(contractCase)).resolves.toEqual({
          message: undefined,
          reply: undefined,
        })
      },
      refused: async (contractCase) => {
        await expect(receive(contractCase)).rejects.toMatchObject({
          action,
          outcome: 'fail',
          message: 'This contact no longer exists.',
        })
      },
    })
  })

  it('carries a tracked page proof beside the action data and request id', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.readyState = WebSocket.OPEN
    socket.open()
    const pageSubscriptionProof = 'a'.repeat(64)
    const data = { expectedVoucherId: 17, ownerKind: 'guest' }

    expect(
      connection.sendAction(
        'cart_remove_voucher',
        data,
        'req-1',
        pageSubscriptionProof,
      ),
    ).toBe(true)
    expect(socket.sent).toEqual([
      JSON.stringify({
        type: 'action',
        action: 'cart_remove_voucher',
        data,
        requestId: 'req-1',
        pageSubscriptionProof,
      }),
    ])
  })

  it('refuses an action while the socket is closing before the close event', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.readyState = WebSocket.OPEN
    socket.open()
    socket.readyState = WebSocket.CLOSING

    expect(connection.state).toBe('connected')
    expect(connection.sendAction('message', { content: 'hi' }, 'req-1')).toBe(
      false,
    )
    expect(socket.sent).toEqual([])
  })

  it('sends nothing unless connected', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last

    expect(connection.sendAction('message', { content: 'hi' })).toBe(false)
    expect(socket.sent).toEqual([])
  })
})

describe('page subscription proof delivery', () => {
  it('keeps the proof with data admitted by the current page and socket', () => {
    const scopes = new ScopeManager()
    const { connection } = createConnection({
      projectSchemas: {
        ...PAGE_SIGNAL_SCHEMAS,
        cart_state: z.looseObject({ cart: z.unknown() }),
      },
    })
    const pages = bindPageScope(connection, scopes)
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    pages.subscribe('cart')
    pages.releaseOnSession()
    const firstProof = 'a'.repeat(64)
    const nextProof = 'b'.repeat(64)
    const firstCart = { voucher: 17 }
    const nextCart = { voucher: 18 }
    const answer = (
      page: string,
      data: Record<string, unknown>,
      pageSubscriptionProof?: string,
    ) =>
      JSON.stringify({
        type: 'page_response',
        data: { page, payload: { data }, pageSubscriptionProof },
      })
    const cart = () => scopes.page()?.data.entrySignal('cart').get()

    socket.message(answer('cart', { cart: firstCart }, firstProof))
    expect(cart()).toEqual({
      value: firstCart,
      pageSubscriptionProof: firstProof,
    })
    socket.message(answer('catalog', { cart: nextCart }, nextProof))
    socket.message(answer('cart', { title: 'Cart' }, nextProof))
    socket.message(
      JSON.stringify({
        type: 'cart_state',
        data: { cart: nextCart, pageSubscriptionProof: nextProof },
      }),
    )
    expect(cart()).toEqual({
      value: firstCart,
      pageSubscriptionProof: firstProof,
    })
    socket.message(answer('cart', { cart: nextCart }, nextProof))
    expect(cart()).toEqual({
      value: nextCart,
      pageSubscriptionProof: nextProof,
    })
    socket.message(answer('cart', { cart: nextCart }))
    expect(cart()).toEqual({ value: nextCart })
    socket.message(answer('cart', { cart: firstCart }, 'invalid'))
    expect(cart()).toEqual({ value: firstCart })

    connection.close()
    connection.connect()
    const replacement = MockWebSocket.last
    replacement.open()
    pages.releaseOnSession()
    replacement.message(answer('cart', { cart: nextCart }, nextProof))
    socket.message(answer('cart', { cart: firstCart }, firstProof))
    expect(cart()).toEqual({
      value: nextCart,
      pageSubscriptionProof: nextProof,
    })
    connection.close()
  })
})

describe('page subscription send', () => {
  it('sends the page unsubscribe frame of its wire contract sample', async () => {
    const { connection } = createConnection()
    const pages = bindPageScope(connection, new ScopeManager())
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    pages.releaseOnSession()

    await readWireContract('frame/page_unsubscribe.json').prove({
      'leave-page': (contractCase) => {
        pages.subscribe('main')
        expect(socket.sent).toHaveLength(1)
        expect(JSON.parse(socket.sent[0] as string)).toEqual({
          type: 'page_subscribe',
          page: 'main',
          params: {},
        })

        pages.unsubscribe()
        expect(socket.sent).toHaveLength(2)
        contractCase.expectSent(socket.sent[1] as string)
      },
    })
    connection.close()
  })
})

describe('group subscription send', () => {
  it('sends the group subscribe frame of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/group_subscribe.json').prove({
      'join-group': (contractCase) => {
        expect(connection.subscribeToGroup('hilos_languages')).toBe(true)
        contractCase.expectSent(socket.sent.at(-1) as string)
      },
    })
  })

  it('sends the group unsubscribe frame of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    expect(connection.subscribeToGroup('hilos_languages')).toBe(true)

    await readWireContract('frame/group_unsubscribe.json').prove({
      'leave-group': (contractCase) => {
        expect(connection.unsubscribeFromGroup('hilos_languages')).toBe(true)
        contractCase.expectSent(socket.sent.at(-1) as string)
      },
    })
  })
})

describe('table viewport send', () => {
  it.each(
    ['immediate', 'delayed', 'none'].flatMap((unmount) =>
      [true, false].map((matching) => ({ unmount, matching })),
    ),
  )(
    'retains controls through an adapter access wait (unmount: $unmount, first filter matches: $matching)',
    ({ unmount, matching }) => {
      const { connection } = createConnection({
        projectSchemas: PAGE_SIGNAL_SCHEMAS,
      })
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes)
      connection.connect()
      const socket = MockWebSocket.last
      socket.open()
      pages.subscribe('p')
      pages.releaseOnSession()
      const create = () =>
        new TableViewportController({
          resolve: (row) => row,
          sendViewport: (descriptor) =>
            connection.sendTableViewport('p', 't', descriptor),
          initialFilter: { document: 'terms' },

          frame: { columns: [] },
        })
      const controller = create()
      const unbind = bindTableViewport(
        connection,
        scopes,
        { page: 'p', tableKey: 't' },
        controller,
      )
      const answer = (
        filter = { document: 'terms' } as Record<string, unknown>,
        mismatched = false,
      ) =>
        socket.message(
          JSON.stringify({
            type: 'page_response',
            data: {
              page: 'p',
              payload: {
                windows: {
                  t: {
                    filter,
                    rows: mismatched ? [{ rowKey: 'wrong', slots: {} }] : [],
                    totalCount: mismatched ? 999 : 0,
                    totalExact: true,
                    hasRowsBefore: mismatched,
                    hasRowsAfter: mismatched,
                    limit: 37,
                    sort: [{ field: 'id', direction: 'asc' }],
                    firstAnchor: mismatched ? { id: 1 } : null,
                    lastAnchor: mismatched ? { id: 9 } : null,
                    rowsBefore: mismatched ? 50 : 0,
                  },
                },
              },
            },
          }),
        )
      answer(matching ? undefined : {}, !matching)
      expect(controller.windowControlsAvailable.get()).toBe(true)
      expect(controller.rows.get()).toEqual([])
      expect(controller.frame.footer.get().totalCount).toBe(0)
      expect(controller.loaded.get()).toBe(matching)
      controller.setSearch('desired')
      const retained = controller.retainWindow()
      expect(retained).toMatchObject({
        current: {
          filter: { document: 'terms', search: 'desired' },
          sort: [{ field: 'id', direction: 'asc' }],
          limit: 37,
          anchor: null,
          pageIndex: null,
        },
        opening: { filter: { document: 'terms' } },
      })
      const stopLoading = subscribeSignal(pages.pageLoading, (loading) => {
        if (loading && unmount === 'immediate') {
          unbind()
          controller.dispose()
        }
      })
      const before = socket.sent.length
      pages.awaitPageAnswer()
      expect(socket.sent).toHaveLength(before)
      if (unmount === 'delayed') {
        // A late response for another page is rejected by both scope and table
        // binders. It must not consume this live subscription's access wait.
        socket.message(
          JSON.stringify({
            type: 'page_response',
            data: {
              page: 'left',
              payload: {
                windows: {
                  t: {
                    filter: {},
                    rows: [],
                    totalCount: 0,
                    totalExact: true,
                    hasRowsBefore: false,
                    hasRowsAfter: false,
                    limit: 10,
                    sort: [],
                    firstAnchor: null,
                    lastAnchor: null,
                    rowsBefore: 0,
                  },
                },
              },
            },
          }),
        )
        unbind()
        controller.dispose()
      }
      answer({ document: 'terms', search: 'desired' })
      if (unmount !== 'none') {
        const replacement = create()
        const ingest = replacement.ingestSubscriptionWindow.bind(replacement)
        vi.spyOn(replacement, 'ingestSubscriptionWindow').mockImplementation(
          (...args) => {
            expect(replacement.retainWindow()).toEqual(retained)
            expect(replacement.loaded.get()).toBe(false)
            ingest(...args)
          },
        )
        const release = bindTableViewport(
          connection,
          scopes,
          { page: 'p', tableKey: 't' },
          replacement,
        )
        expect(replacement.search.get()).toBe('desired')
        expect(replacement.frame.body.get()).toBe('empty_filtered')
        expect(socket.sent).toHaveLength(before)
        release()
        replacement.dispose()
      } else {
        expect(controller.search.get()).toBe('desired')
        unbind()
        controller.dispose()
      }
      // A surviving mount consumes the wait too; an ordinary later unmount
      // must leave no controls for an unrelated replacement to revive.
      expect(connection.tableWindowDescriptors()).toEqual({})
      stopLoading()
      pages.unsubscribe()
      connection.close()
    },
  )

  it('retains controls only from registrations that survive their callback', () => {
    const { connection } = createConnection()
    const pages = bindPageScope(connection, new ScopeManager())
    pages.subscribe('p')
    const window = {
      limit: 20,
      filter: {},
      sort: null,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
    } as const
    const continuation = { current: window, opening: window }
    const replacement = {
      descriptor: () => null,
      retainWindow: vi.fn(() => continuation),
    }
    const departing = {
      descriptor: () => null,
      retainWindow: vi.fn(() => continuation),
    }
    const staying = {
      descriptor: () => null,
      retainWindow: vi.fn(() => continuation),
    }
    const captured = {
      descriptor: () => null,
      retainWindow: vi.fn(() => continuation),
    }
    const remounted = { descriptor: () => null, restoreWindow: vi.fn() }
    const source = {
      descriptor: () => null,
      retainWindow: vi.fn(() => {
        connection.registerTableWindow('captured', remounted)
        connection.unregisterTableWindow('departing', departing)
        connection.registerTableWindow('inventory', replacement)
        return continuation
      }),
    }
    connection.registerTableWindow('captured', captured)
    connection.registerTableWindow('inventory', source)
    connection.registerTableWindow('departing', departing)
    connection.registerTableWindow('staying', staying)

    pages.awaitPageAnswer()

    expect(captured.retainWindow).toHaveBeenCalledOnce()
    expect(remounted.restoreWindow).not.toHaveBeenCalled()
    connection.unregisterTableWindow('captured', remounted)
    expect(source.retainWindow).toHaveBeenCalledTimes(1)
    expect(departing.retainWindow).not.toHaveBeenCalled()
    expect(staying.retainWindow).toHaveBeenCalledTimes(1)
    expect(replacement.retainWindow).not.toHaveBeenCalled()
    connection.unregisterTableWindow('staying', staying)
    expect(connection.tableWindowDescriptors()).toEqual({ staying: window })

    pages.awaitPageAnswer()
    connection.unregisterTableWindow('inventory', replacement)
    expect(replacement.retainWindow).toHaveBeenCalledTimes(1)
    expect(connection.tableWindowDescriptors()).toEqual({
      inventory: window,
      staying: window,
    })
  })

  it('retains known controls without a route preset and clears them on navigation', () => {
    const { connection } = createConnection()
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    pages.subscribe('p')
    const controller = new TableViewportController({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: { columns: [] },
    })
    const release = bindTableViewport(
      connection,
      scopes,
      { page: 'p', tableKey: 't' },
      controller,
    )
    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )
    controller.setSearch('desired')
    expect(connection.tableWindowDescriptors().t?.filter).toEqual({
      search: 'desired',
    })
    pages.awaitPageAnswer()
    release()
    controller.dispose()
    expect(connection.tableWindowDescriptors().t?.filter).toEqual({
      search: 'desired',
    })
    pages.subscribe('other')
    expect(connection.tableWindowDescriptors()).toEqual({})
    pages.unsubscribe()
    connection.close()
  })

  it('applies only its tracked response in an ordered batch and recovers the desired window on a new socket', () => {
    const { connection } = createConnection({
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    pages.subscribe('p')
    pages.releaseOnSession()
    const controller = new TableViewportController({
      resolve: (row) => row,
      sendViewport: (descriptor) =>
        connection.sendTableViewport('p', 't', descriptor),
      frame: { columns: [] },
    })
    const unbind = bindTableViewport(
      connection,
      scopes,
      { page: 'p', tableKey: 't' },
      controller,
    )
    const window = {
      filter: {},
      rows: [{ rowKey: 'initial', slots: {} }],
      totalCount: 1,
      totalExact: true,
      hasRowsBefore: false,
      hasRowsAfter: false,
      limit: 10,
      sort: [],
      firstAnchor: null,
      lastAnchor: null,
    }
    socket.message(
      JSON.stringify({
        type: 'page_response',
        data: { page: 'p', payload: { windows: { t: window } } },
      }),
    )
    expect(socket.sent).toHaveLength(1) // The page's first answer asks for no viewport.
    controller.setSearch('first')
    const old = (
      JSON.parse(socket.sent.at(-1) as string) as { requestId: string }
    ).requestId
    controller.setSearch('second')
    const current = (
      JSON.parse(socket.sent.at(-1) as string) as { requestId: string }
    ).requestId
    const completed: string[] = []
    const stop = subscribeSignal(
      controller.lastAppliedWindowRequestId,
      (id) => {
        if (id !== null) {
          completed.push(id)
          expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
            'accepted',
          ])
        }
      },
    )
    socket.message(
      JSON.stringify({
        type: 'signal_batch',
        data: {
          frames: [
            {
              type: 'table_window_refused',
              data: {
                page: 'p',
                tableKey: 't',
                errorCode: 'internal_error',
                requestId: old,
              },
            },
            {
              type: 'page_response',
              data: { page: 'p', payload: { data: { label: 'live' } } },
            },
            {
              type: 'table_window',
              data: {
                ...window,
                page: 'p',
                tableKey: 't',
                rows: [{ rowKey: 'accepted', slots: {} }],
                requestId: current,
              },
            },
            {
              type: 'table_window',
              data: { ...window, page: 'p', tableKey: 't', requestId: old },
            },
          ],
        },
      }),
    )
    expect(completed).toEqual([current])
    controller.setSearch('desired')
    const beforeDrop = (
      JSON.parse(socket.sent.at(-1) as string) as { requestId: string }
    ).requestId
    socket.drop()
    expect(controller.acceptsWindowResponse(beforeDrop)).toBe(false)
    vi.advanceTimersByTime(1000)
    const reconnected = MockWebSocket.last
    reconnected.open()
    pages.releaseOnSession()
    expect(reconnected.sent).toHaveLength(1)
    const report = JSON.parse(reconnected.sent[0] as string) as {
      tableWindows: { t: Record<string, unknown> }
    }
    expect(report.tableWindows.t.filter).toEqual({ search: 'desired' })
    expect(report.tableWindows.t).not.toHaveProperty('requestId')
    reconnected.message(
      JSON.stringify({
        type: 'page_response',
        data: {
          page: 'p',
          payload: {
            windows: { t: { ...window, filter: { search: 'desired' } } },
          },
        },
      }),
    )
    expect(controller.frame.body.get()).toBe('rows')
    expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
    expect(reconnected.sent).toHaveLength(1)
    controller.refresh()
    const refused = (
      JSON.parse(reconnected.sent.at(-1) as string) as { requestId: string }
    ).requestId
    pages.denyCurrentPage()
    expect(controller.acceptsWindowResponse(refused)).toBe(false)
    expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
    stop()
    unbind()
    controller.dispose()
    connection.close()
  })

  /**
   * One opening of page `p` as three subscribes: it opens, its id changes, and a
   * new socket brings it back with the table it was showing.
   *
   * @param welcome The welcome both sockets begin with.
   */
  function playOpening(welcome: string) {
    const { connection } = createConnection({
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    socket.message(welcome)
    pages.releaseOnSession()
    pages.subscribe('p', { id: '42' })
    pages.subscribe('p', { id: '43' })
    const [opened, changed] = socket.sent as string[]

    const controller = new TableViewportController({
      resolve: (row) => row,
      sendViewport: (descriptor) =>
        connection.sendTableViewport('p', 'numbered', descriptor),
      frame: { columns: [] },
    })
    const unbind = bindTableViewport(
      connection,
      scopes,
      { page: 'p', tableKey: 'numbered' },
      controller,
    )
    const window = {
      filter: {},
      rows: [{ rowKey: 'first', slots: {} }],
      totalCount: 3,
      totalExact: true,
      hasRowsBefore: false,
      hasRowsAfter: true,
      limit: 1,
      sort: [{ field: 'id', direction: 'asc' }],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 1 },
    }
    socket.message(
      JSON.stringify({
        type: 'page_response',
        data: { page: 'p', payload: { windows: { numbered: window } } },
      }),
    )
    controller.setPage(2)

    socket.drop()
    vi.advanceTimersByTime(1000)
    const reconnected = MockWebSocket.last
    reconnected.open()
    reconnected.message(welcome)
    pages.releaseOnSession()
    expect(reconnected.sent).toHaveLength(1)
    const [restored] = reconnected.sent as string[]

    unbind()
    controller.dispose()
    pages.unsubscribe()
    connection.close()

    return { opened, changed, restored }
  }

  it('reports numbered and anchored windows in the reconnect subscription, and names the page view where analytics runs', async () => {
    const { connection } = createConnection({
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    pages.subscribe('p', { id: '42' })
    pages.releaseOnSession()

    const bindWindow = (tableKey: string) => {
      const controller = new TableViewportController({
        resolve: (row) => row,
        sendViewport: (descriptor) =>
          connection.sendTableViewport('p', tableKey, descriptor),
        frame: { columns: [] },
      })
      const unbind = bindTableViewport(
        connection,
        scopes,
        { page: 'p', tableKey },
        controller,
      )
      return { controller, unbind }
    }
    const numbered = bindWindow('numbered')
    const anchored = bindWindow('anchored')
    const window = {
      filter: {},
      rows: [{ rowKey: 'first', slots: {} }],
      totalCount: 3,
      totalExact: true,
      hasRowsBefore: false,
      hasRowsAfter: true,
      limit: 1,
      sort: [{ field: 'id', direction: 'asc' }],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 1 },
    }
    socket.message(
      JSON.stringify({
        type: 'page_response',
        data: {
          page: 'p',
          payload: { windows: { numbered: window, anchored: window } },
        },
      }),
    )
    numbered.controller.setPage(2)
    anchored.controller.nextPage()

    socket.drop()
    vi.advanceTimersByTime(1000)
    const reconnected = MockWebSocket.last
    expect(reconnected).not.toBe(socket)
    reconnected.open()
    pages.releaseOnSession()

    expect(reconnected.sent).toHaveLength(1)
    const viewed = playOpening(ANALYTICS_WELCOME)
    await readWireContract('frame/page_subscribe.json').prove({
      'numbered-and-anchored': (contractCase) => {
        contractCase.expectSent(reconnected.sent[0] as string)
      },
      'view-open': (contractCase) => contractCase.expectSent(viewed.opened),
      'view-change': (contractCase) => contractCase.expectSent(viewed.changed),
      'view-repeat': (contractCase) => contractCase.expectSent(viewed.restored),
    })

    for (const { controller, unbind } of [numbered, anchored]) {
      unbind()
      controller.dispose()
    }
    pages.unsubscribe()
    connection.close()
  })

  it('keeps one random key through an opening and mints another for the next one', () => {
    const openings = [
      playOpening(ANALYTICS_WELCOME),
      playOpening(ANALYTICS_WELCOME),
    ].map(({ opened, changed, restored }) =>
      [opened, changed, restored].map(
        (text) =>
          (JSON.parse(text) as { pageOpeningKey: string }).pageOpeningKey,
      ),
    )
    for (const keys of openings) {
      expect(keys[0]).toMatch(/^[0-9a-f]{32}$/)
      expect(keys).toEqual([keys[0], keys[0], keys[0]])
    }
    expect(openings[0]![0]).not.toBe(openings[1]![0])
  })

  it.each([
    ['the welcome does not enable analytics', WELCOME_A, false],
    ['the platform gives no random bytes', ANALYTICS_WELCOME, true],
  ])(
    'leaves every page subscribe as it was when %s',
    (_name, welcome, broken) => {
      const random = vi.spyOn(crypto, 'getRandomValues')
      if (broken)
        random.mockImplementation((array) => {
          // Only the opening key is drawn as bytes here; a table draws words for its mount.
          if (array instanceof Uint8Array) throw new Error('No random source')
          return array
        })
      const { opened, changed, restored } = playOpening(welcome)
      random.mockRestore()

      expect(opened).toBe(
        '{"type":"page_subscribe","page":"p","params":{"id":"42"}}',
      )
      expect(changed).toBe(
        '{"type":"page_subscribe","page":"p","params":{"id":"43"}}',
      )
      expect(restored).toBe(
        '{"type":"page_subscribe","page":"p","params":{"id":"43"},"tableWindows":' +
          '{"numbered":{"filter":{},"sort":[{"field":"id","direction":"asc"}],"limit":1,"pageIndex":2,"rendered":[]}}}',
      )
    },
  )

  it('sends correlation at the top level and strips it from held reports across replacement and disconnect', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()
    const held = {
      filter: {},
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after' as const,
      pageIndex: null,
    }
    const descriptor = { ...held, requestId: 'mount:1' }
    const reset = vi.fn()
    const first = { descriptor: () => descriptor, resetWindowRequests: reset }
    connection.registerTableWindow('t', first)
    connection.sendTableViewport('p', 't', descriptor)
    expect(JSON.parse(socket.sent.at(-1) as string)).toEqual({
      type: 'table_viewport',
      page: 'p',
      tableKey: 't',
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      requestId: 'mount:1',
    })
    expect(connection.tableWindowDescriptors()).toEqual({ t: held })
    socket.drop()
    expect(reset).toHaveBeenCalledTimes(1)
    const nextReset = vi.fn()
    const replacement = {
      descriptor: () => held,
      resetWindowRequests: nextReset,
    }
    connection.registerTableWindow('t', replacement)
    expect(reset).toHaveBeenCalledTimes(2)
    connection.unregisterTableWindow('t', first)
    expect(connection.tableWindowDescriptors()).toEqual({ t: held })
    connection.unregisterTableWindow('t', replacement)
    expect(nextReset).toHaveBeenCalledTimes(1)
    expect(connection.tableWindowDescriptors()).toEqual({})
  })

  it('sends the table viewport frames of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/table_viewport.json').prove({
      'by-page': (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableViewport('hilos_deliveries', 'deliveries', {
            filter: {},
            sort: null,
            limit: 10,
            anchor: { id: 7 },
            anchorDirection: 'after',
            pageIndex: 3,
          }),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
      'by-anchor': (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableViewport('hilos_deliveries', 'deliveries', {
            filter: { channel: 'email' },
            sort: [
              { field: 'channel', direction: 'desc' },
              { field: 'createdAt', direction: 'asc' },
            ],
            limit: 10,
            anchor: { id: 7 },
            anchorDirection: 'before',
            pageIndex: null,
            rendered: ['channel', 'createdAt'],
            requestId: 'deliveries-window-1',
          }),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
      'at-edge': (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableViewport('hilos_deliveries', 'deliveries', {
            filter: {},
            sort: [],
            limit: 10,
            anchor: null,
            anchorDirection: 'after',
            pageIndex: null,
            rendered: [],
          }),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
    })
  })

  it('sends the table facets frames of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/table_facets.json').prove({
      options: (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableFacets(
            HilosPages.INTEGRATIONS_SECRETS,
            INTEGRATIONS_SERVICE_KEYS_TABLE,
            { source: ['here', 'env', 'none'] },
          ),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
      clear: (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableFacets(
            HilosPages.INTEGRATIONS_SECRETS,
            INTEGRATIONS_SERVICE_KEYS_TABLE,
            {},
          ),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
    })
  })

  it('sends the table rendered frames of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/table_rendered.json').prove({
      fields: (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableRendered(HilosPages.USERS, 'hilosUsers', [
            'name',
            'presence',
          ]),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
      clear: (contractCase) => {
        const sentBefore = socket.sent.length
        expect(
          connection.sendTableRendered(HilosPages.USERS, 'hilosUsers', []),
        ).toBe(true)
        expect(socket.sent).toHaveLength(sentBefore + 1)
        contractCase.expectSent(socket.sent[sentBefore] as string)
      },
    })
  })

  it('sends the row focus frames of its wire contract sample', async () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    await readWireContract('frame/table_row_focus.json').prove({
      hold: (contractCase) => {
        expect(
          connection.sendTableRowFocus(
            'hilos_settings',
            'settings',
            'site.title',
          ),
        ).toBe(true)
        contractCase.expectSent(socket.sent.at(-1) as string)
      },
      release: (contractCase) => {
        expect(
          connection.sendTableRowFocus('hilos_settings', 'settings', ''),
        ).toBe(true)
        contractCase.expectSent(socket.sent.at(-1) as string)
      },
    })
  })

  it('sends nothing unless connected', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last

    expect(
      connection.sendTableViewport('p', 't', {
        filter: {},
        sort: null,
        limit: 10,
        anchor: null,
        anchorDirection: 'after',
        pageIndex: null,
      }),
    ).toBe(false)
    expect(socket.sent).toEqual([])
  })
})

describe('binary send', () => {
  it('reports the active socket send buffer', () => {
    const { connection } = createConnection()

    expect(connection.bufferedAmount).toBe(0)

    connection.connect()
    MockWebSocket.last.bufferedAmount = 321

    expect(connection.bufferedAmount).toBe(321)
  })

  it('sends a raw binary frame while connected', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last
    socket.open()

    const chunk = new Uint8Array([1, 2, 3]).buffer
    expect(connection.sendBinary(chunk)).toBe(true)
    expect(socket.sent).toEqual([chunk])
  })

  it('sends the sample upload chunk as binary', async () => {
    await readWireContract('frame/frame_binary.json').prove({
      'file-chunk': (sample) => {
        const { connection } = createConnection()
        connection.connect()
        const socket = MockWebSocket.last
        socket.open()

        const fileBytes = new Uint8Array([0, 255])
        expect(
          connection.sendBinary(signUploadChunk('u1', fileBytes.buffer)),
        ).toBe(true)
        expect(socket.sent).toHaveLength(1)
        const [sent] = socket.sent
        assert(sent instanceof ArrayBuffer)
        sample.expectSent(new Uint8Array(sent))
      },
    })
  })

  it('sends nothing unless connected', () => {
    const { connection } = createConnection()
    connection.connect()
    const socket = MockWebSocket.last

    expect(connection.sendBinary(new ArrayBuffer(8))).toBe(false)
    expect(socket.sent).toEqual([])
  })
})

describe('signal routing', () => {
  it('emits handshake and signal for the welcome', () => {
    const { connection } = createConnection()
    const handshakes: string[] = []
    const signals: string[] = []
    connection.on('handshake', (signal) => handshakes.push(signal.build))
    connection.on('signal', (signal) => signals.push(signal.kind))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)

    expect(handshakes).toEqual(['build-a'])
    expect(signals).toEqual(['handshake'])
  })

  it('keeps the project time zone from the last welcome and clears it when a later one omits the field', () => {
    const { connection } = createConnection()
    expect(connection.projectTimeZone).toBeUndefined()

    const seenInHandler: Array<string | undefined> = []
    connection.on('handshake', () => {
      seenInHandler.push(connection.projectTimeZone)
    })

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"handshake","data":{"build":"build-a","projectTimeZone":"Europe/Kyiv"}}',
    )
    expect(seenInHandler).toEqual(['Europe/Kyiv'])
    expect(connection.projectTimeZone).toBe('Europe/Kyiv')

    MockWebSocket.last.message(
      '{"type":"handshake","data":{"build":"build-a","projectTimeZone":"Europe/Warsaw"}}',
    )
    expect(connection.projectTimeZone).toBe('Europe/Warsaw')

    MockWebSocket.last.drop()
    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)

    expect(connection.projectTimeZone).toBeUndefined()
    expect(seenInHandler).toEqual(['Europe/Kyiv', 'Europe/Warsaw', undefined])
  })

  it('emits projectSignal for a schema-validated project type', () => {
    const { connection } = createConnection({
      projectSchemas: { greet: z.looseObject({ who: z.string() }) },
    })
    const received: { type: string; data: unknown }[] = []
    connection.on('projectSignal', (signal) =>
      received.push({ type: signal.type, data: signal.data }),
    )

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message('{"type":"greet","data":{"who":"hilos"}}')

    expect(received).toEqual([{ type: 'greet', data: { who: 'hilos' } }])
  })

  it('emits actionError for a framework action_error frame', () => {
    const { connection } = createConnection()
    const errors: { action: string; reason: string }[] = []
    connection.on('actionError', (signal) =>
      errors.push({ action: signal.action, reason: signal.reason }),
    )

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"action_error","data":{"action":"message","reason":"Message rate limit is active"},"outcome":"fail"}',
    )

    expect(errors).toEqual([
      { action: 'message', reason: 'Message rate limit is active' },
    ])
    expect(connection.state).toBe('connected')
  })

  it('emits tableWindowRefused for a table_window_refused frame', () => {
    const { connection } = createConnection()
    const received: { page: string; tableKey: string; errorCode: string }[] = []
    connection.on('tableWindowRefused', (signal) => received.push(signal.data))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"table_window_refused","data":{"page":"hilos_settings","tableKey":"settings","errorCode":"internal_error"}}',
    )

    expect(received).toEqual([
      {
        page: 'hilos_settings',
        tableKey: 'settings',
        errorCode: 'internal_error',
      },
    ])
    expect(connection.state).toBe('connected')
  })

  it('emits tableViewportFrozen for a table_viewport_frozen frame', () => {
    const { connection } = createConnection()
    const received: { page: string; tableKey: string; since: number }[] = []
    connection.on('tableViewportFrozen', (signal) => received.push(signal.data))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"table_viewport_frozen","data":{"page":"hilos_settings","tableKey":"settings","since":1790000000123}}',
    )

    expect(received).toEqual([
      { page: 'hilos_settings', tableKey: 'settings', since: 1790000000123 },
    ])
    expect(connection.state).toBe('connected')
  })

  it('emits parseFailure for a table_viewport_frozen frame whose since is not an integer', () => {
    const { connection } = createConnection()
    const received: unknown[] = []
    const invalid: string[] = []
    connection.on('tableViewportFrozen', (signal) => received.push(signal.data))
    connection.on('parseFailure', (failure) => invalid.push(failure.kind))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"table_viewport_frozen","data":{"page":"hilos_settings","tableKey":"settings","since":1.5}}',
    )

    expect(received).toEqual([])
    expect(invalid).toEqual(['invalid-signal-data'])
    expect(connection.state).toBe('connected')
  })

  it('emits unknownSignal for unknown types and stays connected', () => {
    const { connection } = createConnection()
    const unknown: string[] = []
    connection.on('unknownSignal', (signal) => unknown.push(signal.type))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      '{"type":"handshake_response","data":{"selfId":1}}',
    )

    expect(unknown).toEqual(['handshake_response'])
    expect(connection.state).toBe('connected')
  })

  it('reports parse failures without dropping the connection', () => {
    const { connection } = createConnection()
    const failures: string[] = []
    connection.on('parseFailure', (failure) => failures.push(failure.kind))

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message('{broken')

    expect(failures).toEqual(['malformed-json'])
    expect(connection.state).toBe('connected')
  })
})

describe('page frame buffer', () => {
  const PAGE_SCHEMAS: ProjectSignalSchemas = {
    subscription_page_hilos_logs: z.looseObject({ node: z.string() }),
    subscription_page_hilos_log_presets: z.looseObject({ preset: z.string() }),
    subscription_page_error: z.looseObject({ page: z.string() }),
    page_response: z.looseObject({ page: z.string() }),
    logs_lines_appended: z.looseObject({ line: z.string() }),
  }

  // The answer to a subscription, the one page_response that opens a page's table windows.
  const WINDOW_ANSWER =
    '{"type":"page_response","data":{"page":"hilos_settings","payload":{"windows":' +
    '{"settings":{"filter":{},"rows":[],"sort":[],"limit":10,"totalCount":0,"totalExact":true,' +
    '"hasRowsBefore":false,"hasRowsAfter":false,"firstAnchor":null,"lastAnchor":null}}}}}'

  function connected(): HilosConnection {
    const { connection } = createConnection({ projectSchemas: PAGE_SCHEMAS })
    connection.connect()
    MockWebSocket.last.open()
    return connection
  }

  it('dispatches every inner frame synchronously and preserves late-listener replay', () => {
    const connection = connected()
    const seen: string[] = []
    const replies: unknown[] = []
    connection.on('signal', (signal) => seen.push(signal.envelope.type))
    connection.on('parseFailure', (failure) => seen.push(failure.kind))
    connection.on('actionSuccess', (signal) => replies.push(signal))
    const ack = {
      type: 'action_success',
      data: { action: 'save' },
      requestId: 'req',
      outcome: 'success',
      time: 123,
    }
    const frames = [
      { type: 'subscription_page_hilos_logs', data: { node: 'early' } },
      { type: 'handshake', data: {} },
      ack,
      { type: 'signal_batch', data: { frames: [ack] } },
      {
        type: 'table_viewport_delta',
        data: { page: 'p', tableKey: 't', kind: 'row_updated' },
      },
      JSON.parse(WINDOW_ANSWER),
      { type: 'future', data: null },
    ]
    MockWebSocket.last.message(
      JSON.stringify({ type: 'signal_batch', data: { frames } }),
    )

    expect(seen).toEqual([
      'subscription_page_hilos_logs',
      'invalid-signal-data',
      'action_success',
      'invalid-signal-data',
      'table_viewport_delta',
      'page_response',
      'future',
    ])
    expect(replies).toMatchObject([{ requestId: 'req', envelope: ack }])
    const late: string[] = []
    connection.on('projectSignal', (signal) => late.push(signal.type))
    expect(late).toEqual(['subscription_page_hilos_logs', 'page_response'])
    const tail: string[] = []
    connection.on('projectSignal', (signal) => {
      if (signal.type === 'page_response') {
        connection.on('unknownSignal', (inner) => tail.push(inner.type))
      }
    })
    MockWebSocket.last.message(
      JSON.stringify({
        type: 'signal_batch',
        data: {
          frames: [JSON.parse(WINDOW_ANSWER), { type: 'after_page', data: {} }],
        },
      }),
    )
    // Both the replayed page response and its new delivery register a listener.
    expect(tail).toEqual(['after_page', 'after_page'])
  })

  it('reports a malformed outer once and dispatches none of its inner frames', () => {
    const connection = connected()
    const seen: string[] = []
    connection.on('signal', () => seen.push('signal'))
    connection.on('parseFailure', () => seen.push('failure'))
    MockWebSocket.last.message(
      JSON.stringify({
        type: 'signal_batch',
        outcome: 'bad',
        data: { frames: [JSON.parse(WINDOW_ANSWER)] },
      }),
    )
    expect(seen).toEqual(['failure'])
  })

  it('stops an old delivery when a listener closes and opens a new generation', () => {
    const connection = connected()
    const before = MockWebSocket.last
    const seen: string[] = []
    connection.on('unknownSignal', (signal) => {
      seen.push(signal.type)
      connection.close()
      connection.connect()
    })
    before.message(
      JSON.stringify({
        type: 'signal_batch',
        data: {
          frames: [
            { type: 'first', data: {} },
            { type: 'old_tail', data: {} },
          ],
        },
      }),
    )
    expect(seen).toEqual(['first'])
    expect(MockWebSocket.instances).toHaveLength(2)
    expect(connection.state).toBe('connecting')
    before.message('{"type":"obsolete","data":{}}')
    expect(seen).toEqual(['first'])
  })

  it('replays a page frame that arrived before the listener registered', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )

    const received: { type: string; data: unknown }[] = []
    connection.on('projectSignal', (signal) =>
      received.push({ type: signal.type, data: signal.data }),
    )

    expect(received).toEqual([
      { type: 'subscription_page_hilos_logs', data: { node: 'one' } },
    ])
  })

  it('replays the page_response a table binder registered too late for', () => {
    const connection = connected()
    MockWebSocket.last.message(WINDOW_ANSWER)

    const received: { type: string; data: unknown }[] = []
    connection.on('projectSignal', (signal) =>
      received.push({ type: signal.type, data: signal.data }),
    )

    // The first window of every table rides in this frame since HIL-642, and a table's
    // binder registers when its view mounts — which is after the frame has arrived. Without
    // the replay the window is delivered to nobody and the table never draws a row.
    expect(received).toHaveLength(1)
    expect(received[0]?.type).toBe('page_response')
  })

  it('replays a page_response that only refused table windows', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"page_response","data":{"page":"hilos_settings","payload":{"refusedWindows":{"settings":{"errorCode":"internal_error"}}}}}',
    )

    const received: { type: string; data: unknown }[] = []
    connection.on('projectSignal', (signal) =>
      received.push({ type: signal.type, data: signal.data }),
    )

    expect(received).toHaveLength(1)
    expect(received[0]?.type).toBe('page_response')
    expect(received[0]?.data).toEqual({
      page: 'hilos_settings',
      payload: {
        refusedWindows: { settings: { errorCode: 'internal_error' } },
      },
    })
  })

  it('buffers no page_response that carries no window', () => {
    const connection = connected()
    MockWebSocket.last.message(WINDOW_ANSWER)
    MockWebSocket.last.message(
      '{"type":"page_response","data":{"page":"hilos_settings","payload":{"tables":{"settings":{"rows":[{"rowKey":"a","slots":{}}]}}}}}',
    )

    const received: unknown[] = []
    connection.on('projectSignal', (signal) => received.push(signal.data))

    // That name carries two frames: the answer to a subscription and a live flush of
    // changed rows. Buffering by type alone, the flush would take the answer's place — and
    // a replayed delta doubles what was already delivered, which is what this buffer is
    // built to avoid.
    expect(received).toEqual([
      {
        page: 'hilos_settings',
        payload: {
          windows: {
            settings: {
              filter: {},
              rows: [],
              sort: [],
              limit: 10,
              totalCount: 0,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
            },
          },
        },
      },
    ])
  })

  it('replays every buffered type once, in arrival order', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_log_presets","data":{"preset":"frugal"}}',
    )

    const received: string[] = []
    connection.on('projectSignal', (signal) => received.push(signal.type))

    expect(received).toEqual([
      'subscription_page_hilos_logs',
      'subscription_page_hilos_log_presets',
    ])
  })

  it('keeps only the last frame of a type', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"two"}}',
    )

    const received: unknown[] = []
    connection.on('projectSignal', (signal) => received.push(signal.data))

    expect(received).toEqual([{ node: 'two' }])
  })

  it('buffers neither a delta frame nor a subscription refusal', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"logs_lines_appended","data":{"line":"first"}}',
    )
    MockWebSocket.last.message(
      '{"type":"subscription_page_error","data":{"page":"hilos_logs","httpCode":404,"errorCode":"not_found","title":"Page Not Found","message":"The page you are looking for does not exist."}}',
    )

    const received: string[] = []
    connection.on('projectSignal', (signal) => received.push(signal.type))

    expect(received).toEqual([])
  })

  it('delivers live frames to a listener that already replayed', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )

    const received: unknown[] = []
    connection.on('projectSignal', (signal) => received.push(signal.data))
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"two"}}',
    )

    expect(received).toEqual([{ node: 'one' }, { node: 'two' }])
  })

  it('replays nothing after forgetPageFrames()', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )
    connection.forgetPageFrames()

    const received: string[] = []
    connection.on('projectSignal', (signal) => received.push(signal.type))

    expect(received).toEqual([])
  })

  it('replays nothing to a listener of another event', () => {
    const connection = connected()
    MockWebSocket.last.message(
      '{"type":"subscription_page_hilos_logs","data":{"node":"one"}}',
    )

    const kinds: string[] = []
    connection.on('signal', (signal) => kinds.push(signal.kind))

    expect(kinds).toEqual([])
  })
})

describe('build-version check', () => {
  it('latches the first welcome build and flags a different one on reconnect', () => {
    const { connection } = createConnection()
    expect(connection.build).toBeUndefined()
    const mismatches: { expected: string; received: string }[] = []
    const seenInHandshake: Array<string | undefined> = []
    const seenInMismatch: Array<string | undefined> = []
    connection.on('handshake', () => seenInHandshake.push(connection.build))
    connection.on('buildMismatch', (mismatch) => {
      mismatches.push(mismatch)
      seenInMismatch.push(connection.build)
    })

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)
    expect(mismatches).toEqual([])
    expect(connection.build).toBe('build-a')
    expect(seenInHandshake).toEqual(['build-a'])

    MockWebSocket.last.drop()
    expect(connection.build).toBe('build-a')
    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_B)

    expect(mismatches).toEqual([{ expected: 'build-a', received: 'build-b' }])
    expect(connection.build).toBe('build-b')
    expect(seenInMismatch).toEqual(['build-b'])
    expect(seenInHandshake).toEqual(['build-a', 'build-b'])
    MockWebSocket.last.message(WELCOME_B)
    expect(mismatches).toEqual([
      { expected: 'build-a', received: 'build-b' },
      { expected: 'build-a', received: 'build-b' },
    ])
  })

  it('exposes the reconnect welcome status during the build notification', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)

    const notifications: string[] = []
    connection.on('buildMismatch', () => {
      expect(connection.build).toBe('build-b')
      expect(connection.protectedMode).toMatchObject({
        active: true,
        acceptsPass: true,
      })
      notifications.push('buildMismatch')
    })
    connection.on('protectedMode', () => notifications.push('protectedMode'))
    connection.on('handshake', () => notifications.push('handshake'))

    MockWebSocket.last.drop()
    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      JSON.stringify({
        type: SIGNAL_TYPE_HANDSHAKE,
        data: {
          build: 'build-b',
          analyticsEnabled: true,
          protectedMode: { active: true, acceptsPass: true },
        },
      }),
    )

    expect(notifications).toEqual([
      'buildMismatch',
      'protectedMode',
      'handshake',
    ])
  })

  it('keeps the last welcome available to a late reader after an explicit close', () => {
    const { connection } = createConnection()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)

    const lateReader = () => connection.build
    expect(lateReader()).toBe('build-a')
    connection.close()
    expect(lateReader()).toBe('build-a')
    expect(createConnection().connection.build).toBeUndefined()
  })

  it('compares against expectedBuild when configured', () => {
    const { connection } = createConnection({ expectedBuild: 'build-x' })
    expect(connection.build).toBeUndefined()
    const mismatches: { expected: string; received: string }[] = []
    connection.on('buildMismatch', (mismatch) => {
      mismatches.push(mismatch)
      expect(connection.build).toBe('build-a')
    })

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)

    expect(mismatches).toEqual([{ expected: 'build-x', received: 'build-a' }])
    expect(connection.build).toBe('build-a')
  })

  it('unsubscribe stops a listener', () => {
    const { connection } = createConnection()
    const builds: string[] = []
    const off = connection.on('handshake', (signal) =>
      builds.push(signal.build),
    )

    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(WELCOME_A)
    off()
    MockWebSocket.last.message(WELCOME_A)

    expect(builds).toEqual(['build-a'])
  })
})

describe('a browser that refuses its storage', () => {
  /**
   * Make one of the browser's stores throw on the global read itself, the way
   * Chrome with every cookie blocked does — before any getItem is reached.
   */
  function refuseStorage(name: 'localStorage' | 'sessionStorage'): void {
    Object.defineProperty(globalThis, name, {
      configurable: true,
      get() {
        throw new DOMException('denied', 'SecurityError')
      },
    })
  }

  afterEach(() => {
    delete (globalThis as { localStorage?: Storage }).localStorage
    delete (globalThis as { sessionStorage?: Storage }).sessionStorage
  })

  it('still creates and opens the connection', () => {
    refuseStorage('localStorage')
    refuseStorage('sessionStorage')

    const { connection, states } = createConnection()
    connection.connect()
    MockWebSocket.last.open()

    expect(states).toEqual(['connecting', 'connected'])
  })
})
