import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import {
  bindNotificationsScope,
  createHilosNotificationStore,
  NOTIFICATION_GROUP,
  NOTIFICATION_SIGNAL_CREATED,
  NOTIFICATION_SIGNAL_SCHEMAS,
  type HilosNotification,
} from '../../src/notifications/notificationCenter.js'
import { GROUP_SIGNAL_SCHEMAS } from '../../src/protocol/groupError.js'
import { SESSION_SIGNAL_SCHEMAS } from '../../src/session/sessionScope.js'
import { createSignal } from '../../src/state/signal.js'
import { readWireContract } from '../wireContract/wireContract.js'

/** Scripted stand-in for the browser WebSocket; tests drive callbacks explicitly. */
class MockWebSocket implements WebSocketLike {
  static instances: MockWebSocket[] = []

  readonly sent: string[] = []
  private readonly listeners = new Map<
    string,
    ((event: { data?: unknown }) => void)[]
  >()

  constructor(readonly url: string) {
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
    this.sent.push(String(data))
  }

  close(): void {}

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
}

function row(overrides: Partial<HilosNotification> = {}): HilosNotification {
  return {
    id: 1,
    userId: 42,
    type: 'info',
    severity: 'info',
    title: 'Hello',
    body: null,
    data: null,
    readAt: null,
    createdAt: 1785196800000,
    ...overrides,
  }
}

function frame(type: string, data: unknown): string {
  return JSON.stringify({ type, data })
}

const FREEZE = frame('protected_mode', {
  active: true,
  operation: 'restore',
  title: 'Restoring a backup',
  message: 'Back shortly.',
})

/** The frame letting this browser into the verification window. */
const ADMISSION = frame('protected_mode', { active: false, acceptsPass: true })

/** A welcome frame carrying the freeze block the socket opened into. */
function welcome(protectedMode: Record<string, unknown>): string {
  return frame('handshake', { build: 'build-a', protectedMode })
}

describe('notification schema', () => {
  it('accepts numeric epoch milliseconds and refuses string moments', () => {
    const schema = NOTIFICATION_SIGNAL_SCHEMAS[NOTIFICATION_SIGNAL_CREATED]
    const valid = schema.safeParse({
      id: 1,
      userId: 42,
      type: 'info',
      severity: 'info',
      title: 'Hello',
      body: null,
      data: null,
      readAt: null,
      createdAt: 1785196800000,
    })
    expect(valid.success).toBe(true)

    const withReadMs = schema.safeParse({
      id: 1,
      userId: 42,
      type: 'info',
      severity: 'info',
      title: 'Hello',
      readAt: 1785200400000,
      createdAt: 1785196800000,
    })
    expect(withReadMs.success).toBe(true)

    const withZero = schema.safeParse({
      id: 1,
      userId: 42,
      type: 'info',
      severity: 'info',
      title: 'Hello',
      readAt: 0,
      createdAt: 0,
    })
    expect(withZero.success).toBe(true)

    const legacyCreatedString = schema.safeParse({
      id: 1,
      userId: 42,
      type: 'info',
      severity: 'info',
      title: 'Hello',
      createdAt: '2026-07-28T00:00:00Z',
    })
    expect(legacyCreatedString.success).toBe(false)

    const legacyReadString = schema.safeParse({
      id: 1,
      userId: 42,
      type: 'info',
      severity: 'info',
      title: 'Hello',
      createdAt: 1785196800000,
      readAt: '2026-07-28T00:00:00Z',
    })
    expect(legacyReadString.success).toBe(false)
  })
})

describe('notification store', () => {
  it('ingests a snapshot as the recent list and unread count', () => {
    const store = createHilosNotificationStore()
    store.ingestSnapshot({
      recent: [row({ id: 2 }), row({ id: 1, readAt: 1785200400000 })],
      unreadCount: 1,
    })

    expect(store.notifications.get().map((n) => n.id)).toEqual([2, 1])
    expect(store.unreadCount.get()).toBe(1)
  })

  it('prepends a created notification and bumps the unread count only when unread', () => {
    const store = createHilosNotificationStore()
    store.ingestSnapshot({ recent: [row({ id: 1 })], unreadCount: 1 })

    // Unread (readAt == null): increments unreadCount
    store.onCreated(row({ id: 5, readAt: null }))
    expect(store.notifications.get().map((n) => n.id)).toEqual([5, 1])
    expect(store.unreadCount.get()).toBe(2)

    // Read with epoch 0: readAt is 0, which is NOT null, so treated as read (no increment)
    store.onCreated(row({ id: 6, readAt: 0 }))
    expect(store.notifications.get().map((n) => n.id)).toEqual([6, 5, 1])
    expect(store.unreadCount.get()).toBe(2)
  })

  it('does not double-count a re-delivered created notification', () => {
    const store = createHilosNotificationStore()
    store.onCreated(row({ id: 5 }))
    store.onCreated(row({ id: 5 }))

    expect(store.notifications.get()).toHaveLength(1)
  })

  it('marks one row read with synthetic numeric readAt and decrements the count once', () => {
    const beforeMark = Date.now()
    const store = createHilosNotificationStore()
    store.ingestSnapshot({
      recent: [row({ id: 1 }), row({ id: 2 })],
      unreadCount: 2,
    })

    store.onRead(1)
    const readRow = store.notifications.get()[0]
    expect(typeof readRow?.readAt).toBe('number')
    expect(readRow?.readAt).toBeGreaterThanOrEqual(beforeMark)
    expect(store.unreadCount.get()).toBe(1)

    // A re-delivered read for an already-read row does not decrement again.
    store.onRead(1)
    expect(store.unreadCount.get()).toBe(1)
  })

  it('marks all rows read and zeroes the count', () => {
    const store = createHilosNotificationStore()
    store.ingestSnapshot({
      recent: [row({ id: 1 }), row({ id: 2 })],
      unreadCount: 2,
    })

    store.onRead('all')

    expect(
      store.notifications.get().every((n) => typeof n.readAt === 'number'),
    ).toBe(true)
    expect(store.unreadCount.get()).toBe(0)
  })
})

describe('notification binder', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    MockWebSocket.instances = []
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  function boot() {
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: (url) => new MockWebSocket(url),
      random: () => 1,
      projectSchemas: {
        ...GROUP_SIGNAL_SCHEMAS,
        ...NOTIFICATION_SIGNAL_SCHEMAS,
        ...SESSION_SIGNAL_SCHEMAS,
      },
    })
    const store = createHilosNotificationStore()
    const userId = createSignal<number | null>(null)
    bindNotificationsScope(connection, store, userId)

    return { connection, store, userId }
  }

  /**
   * Deliver the socket's handshake response — the backend saying it knows this
   * connection, which is what the join waits for.
   */
  function answerSession(): void {
    MockWebSocket.last.message(
      frame('handshake_response', {
        entities: {},
        data: { accessLossReason: null },
      }),
    )
  }

  function sentFrames(): { type: string; group?: string; action?: string }[] {
    return MockWebSocket.last.sent
      .filter((raw) => raw !== 'ping')
      .map(
        (raw) =>
          JSON.parse(raw) as { type: string; group?: string; action?: string },
      )
  }

  it('joins the notification group once the user id lands, naming no recipient', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()

    // Connected but no user yet: nothing sent.
    expect(sentFrames()).toEqual([])

    userId.set(42)

    // One frame and no follow-up: the join answers with the snapshot, and the name
    // carries no recipient - the server builds the full one from this connection.
    expect(sentFrames()).toEqual([
      { type: 'group_subscribe', group: NOTIFICATION_GROUP },
    ])
  })

  it('takes the snapshot out of the join answer', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:42`,
        payload: { recent: [row({ id: 1 })], unreadCount: 3 },
      }),
    )

    expect(store.notifications.get().map((n) => n.id)).toEqual([1])
    expect(store.unreadCount.get()).toBe(3)
  })

  it('ignores a join answer belonging to another group', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(
      frame('group_response', {
        group: 'something_else',
        payload: { recent: [row({ id: 9 })], unreadCount: 7 },
      }),
    )

    expect(store.notifications.get()).toEqual([])
    expect(store.unreadCount.get()).toBe(0)
  })

  it('leaves the store alone when the join is refused', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:42`,
        payload: { recent: [row({ id: 1 })], unreadCount: 1 },
      }),
    )
    MockWebSocket.last.message(
      frame('subscription_group_error', {
        group: NOTIFICATION_GROUP,
        httpCode: 401,
        errorCode: 'group_unauthenticated',
        message: 'nobody is behind this connection',
      }),
    )

    // The bell lives in the shell and has no error surface: a refusal is written
    // to the log and changes nothing on screen.
    expect(store.notifications.get().map((n) => n.id)).toEqual([1])
    expect(store.unreadCount.get()).toBe(1)
  })

  it('joins again on the next cue after a refusal', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(
      frame('subscription_group_error', {
        group: NOTIFICATION_GROUP,
        httpCode: 401,
        errorCode: 'group_unauthenticated',
        message: 'the worker has not learned this connection yet',
      }),
    )
    // The same cue that was ignored while the join stood: without clearing the mark
    // this connection would carry no notifications until its socket dropped.
    answerSession()

    expect(
      sentFrames().filter((f) => f.type === 'group_subscribe'),
    ).toHaveLength(2)
  })

  it('routes live signals into the store', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:42`,
        payload: { recent: [row({ id: 1 })], unreadCount: 1 },
      }),
    )
    expect(store.unreadCount.get()).toBe(1)

    MockWebSocket.last.message(frame('notification_created', row({ id: 2 })))
    expect(store.notifications.get().map((n) => n.id)).toEqual([2, 1])
    expect(store.unreadCount.get()).toBe(2)

    MockWebSocket.last.message(frame('notification_read', { id: 2 }))
    expect(store.unreadCount.get()).toBe(1)
  })

  it('ingests the created notification from its wire contract', async () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(1)
    const previous = row({ id: 1, userId: 1 })
    store.ingestSnapshot({ recent: [previous], unreadCount: 1 })

    try {
      await readWireContract('frame/notification_created.json').prove({
        'created-unread': ({ text }) => {
          MockWebSocket.last.message(text)
          expect(store.notifications.get()).toStrictEqual([
            {
              id: 2,
              userId: 1,
              type: 'test.notice',
              severity: 'info',
              title: 'Price alert',
              body: 'The price crossed your limit.',
              data: { symbol: 'BTC' },
              readAt: null,
              createdAt: 1735689600000,
            },
            previous,
          ])
          expect(store.unreadCount.get()).toBe(2)
        },
      })
    } finally {
      connection.close()
    }
  })

  it('marks one and then all notifications from their wire contract', async () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    const first = row({ id: 1 })
    const other = row({ id: 2 })
    store.ingestSnapshot({ recent: [other, first], unreadCount: 2 })

    try {
      await readWireContract('frame/notification_read.json').prove({
        one: ({ text }) => {
          MockWebSocket.last.message(text)
          expect(store.notifications.get()).toStrictEqual([
            other,
            { ...first, readAt: expect.any(Number) },
          ])
          expect(store.unreadCount.get()).toBe(1)
        },
        all: ({ text }) => {
          MockWebSocket.last.message(text)
          expect(store.notifications.get()).toStrictEqual([
            { ...other, readAt: expect.any(Number) },
            { ...first, readAt: expect.any(Number) },
          ])
          expect(store.unreadCount.get()).toBe(0)
        },
      })
    } finally {
      connection.close()
    }
  })

  it('re-joins the group once the reconnected socket answers', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    MockWebSocket.last.drop()

    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open()

    // The user id never changed, so only the new socket's own answer can say the
    // backend knows this connection; joining before it is refused as anonymous.
    expect(sentFrames()).toEqual([])

    answerSession()

    expect(sentFrames()).toContainEqual({
      type: 'group_subscribe',
      group: NOTIFICATION_GROUP,
    })
  })

  function joins(): { type: string; group?: string }[] {
    return sentFrames().filter((f) => f.type === 'group_subscribe')
  }

  /** Answer the bell's join for one person with a snapshot of one unread row. */
  function answerJoin(userId: number, id: number): void {
    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:${userId}`,
        payload: { recent: [row({ id, userId })], unreadCount: 1 },
      }),
    )
  }

  // HIL-1284: the server drops every group of a connection whose person changed,
  // so the bell starts from nothing for the next person in the same tab.

  it('empties the bell and joins nothing when the person signs out', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    answerJoin(42, 1)

    userId.set(null)

    expect(store.notifications.get()).toEqual([])
    expect(store.unreadCount.get()).toBe(0)
    expect(joins()).toHaveLength(1)
  })

  it('joins again when the same person signs back in on the same socket', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    answerJoin(42, 1)

    userId.set(null)
    userId.set(42)

    expect(joins()).toHaveLength(2)
    answerJoin(42, 3)
    expect(store.notifications.get().map((n) => n.id)).toEqual([3])
  })

  it("joins the next person's bell and drops a late answer for the previous one", () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    answerJoin(42, 1)

    userId.set(43)

    expect(store.notifications.get()).toEqual([])
    expect(joins()).toHaveLength(2)

    // An answer to the previous person's join, arriving late, is not the bell's.
    answerJoin(42, 9)
    expect(store.notifications.get()).toEqual([])

    answerJoin(43, 5)
    expect(store.notifications.get().map((n) => n.id)).toEqual([5])
  })

  it('keeps the rows of the same person across a reconnect', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    answerJoin(42, 1)

    MockWebSocket.last.drop()
    vi.advanceTimersByTime(1000)
    MockWebSocket.last.open()
    answerSession()

    expect(store.notifications.get().map((n) => n.id)).toEqual([1])
    expect(joins()).toEqual([
      { type: 'group_subscribe', group: NOTIFICATION_GROUP },
    ])
  })

  it('joins when the verification window lets in a tab loaded under the freeze', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      welcome({
        active: true,
        operation: 'restore',
        title: 'Restoring a backup',
        message: 'Back shortly.',
      }),
    )
    answerSession()
    userId.set(42)

    // The connection refuses the join while the mode holds it.
    expect(joins()).toEqual([])

    MockWebSocket.last.message(ADMISSION)

    expect(joins()).toEqual([
      { type: 'group_subscribe', group: NOTIFICATION_GROUP },
    ])
  })

  it('joins again on admission when the join landed before the freeze, and takes the new snapshot', () => {
    const { connection, store, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)
    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:42`,
        payload: { recent: [row({ id: 1 })], unreadCount: 1 },
      }),
    )
    expect(joins()).toHaveLength(1)

    MockWebSocket.last.message(FREEZE)
    MockWebSocket.last.message(ADMISSION)

    // The first snapshot was read from the database the operation may have
    // replaced, and nothing on the server answers the group again on its own.
    expect(joins()).toHaveLength(2)

    MockWebSocket.last.message(
      frame('group_response', {
        group: `${NOTIFICATION_GROUP}:42`,
        payload: { recent: [row({ id: 7 })], unreadCount: 0 },
      }),
    )

    expect(store.notifications.get().map((n) => n.id)).toEqual([7])
    expect(store.unreadCount.get()).toBe(0)
  })

  it('sends nothing on a frame that moves no hold', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    answerSession()
    userId.set(42)

    MockWebSocket.last.message(ADMISSION)

    expect(joins()).toHaveLength(1)
  })

  it('joins once however many admission frames arrive', () => {
    const { connection, userId } = boot()
    connection.connect()
    MockWebSocket.last.open()
    MockWebSocket.last.message(
      welcome({
        active: true,
        operation: 'restore',
        title: 'Restoring a backup',
        message: 'Back shortly.',
      }),
    )
    answerSession()
    userId.set(42)

    // A pass crossing and then the circle frame: two admissions for one browser.
    MockWebSocket.last.message(ADMISSION)
    MockWebSocket.last.message(ADMISSION)

    expect(joins()).toHaveLength(1)
  })
})
