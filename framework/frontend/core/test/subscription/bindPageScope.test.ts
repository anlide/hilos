import { describe, expect, it, vi } from 'vitest'
import { applyServerTime } from '../../src/session/serverClock.js'
import {
  bindTimeZoneState,
  hilosTimeZone,
} from '../../src/timeZone/timeZoneState.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
  pageSubscriptionFor,
} from '../../src/subscription/bindPageScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { pageTranslations } from '../../src/language/pageTranslations.js'
import {
  SIGNAL_TYPE_PAGE_MOVED,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_PAGE_UNSUBSCRIBE,
  SIGNAL_TYPE_PROTECTED_MODE,
} from '../../src/protocol/constants.js'
import { PAGE_ERROR_NOT_FOUND } from '../../src/protocol/pageError.js'
import { parseSignal } from '../../src/protocol/parseSignal.js'
import {
  pageIdentity,
  type HilosPageCrumb,
} from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import {
  HilosConnection,
  type ConnectionState,
} from '../../src/connection/HilosConnection.js'
import { type ProjectSignal } from '../../src/base/index.js'
import { bindTableViewport } from '../../src/subscription/bindTableViewport.js'
import { normalizeTableRow } from '../../src/state/normalizer.js'
import { subscribeSignal } from '../../src/state/signal.js'
import { type TableRow } from '../../src/state/TableRowsStore.js'
import { TableViewportController } from '../../src/table/TableViewportController.js'
import { type TableGeometryCaptureRequest } from '../../src/table/tableViewportGeometry.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
} from '../wireContract/wireContract.js'

function pageOutcome(sample: WireContractCase, type: string) {
  const parsed = parseSignal(sample.text, PAGE_SIGNAL_SCHEMAS)
  if (!parsed.ok || parsed.signal.kind !== 'project') {
    throw new Error('Expected a page signal')
  }
  expect(parsed.signal.type).toBe(type)
  expect(parsed.signal.data).toEqual(sample.frame['data'])

  return parsed.signal.data
}

/** The real connection over scripted sockets: it is the connection that counts page openings. */
function socketConnection() {
  const sockets: Socket[] = []
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
    random: () => 0,
    webSocketFactory: () => {
      const socket = new Socket()
      sockets.push(socket)

      return socket
    },
  })
  connection.connect()
  sockets[0]!.emit('open')

  return { connection, sockets }
}

/**
 * A connection double recording sent frames and replaying project signals. It
 * is the slice bindPageScope touches — the manager's `state`/`send`/`on('state')`
 * plus `on('projectSignal')` — cast to the full connection type.
 */
function fakeConnection() {
  const projectListeners: Array<(signal: ProjectSignal) => void> = []

  return {
    state: 'connected' as ConnectionState,
    reconnectDragging: false,
    sent: [] as Array<Record<string, unknown>>,
    send(text: string): boolean {
      this.sent.push(JSON.parse(text) as Record<string, unknown>)

      return true
    },
    // The manager drops the held page frames on every page change; this fake
    // buffers nothing, so there is nothing to drop.
    forgetPageFrames(): void {},
    tableWindowDescriptors: () => ({}),
    emitSession(timeZone: string): void {
      for (const listener of projectListeners) {
        listener({
          kind: 'project',
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 7, timeZone } } },
          envelope: {},
        } as ProjectSignal)
      }
    },
    on(event: string, listener: (payload: never) => void): () => void {
      // The manager subscribes `state` in its constructor; this fake never
      // replays transitions, so only `projectSignal` listeners are recorded.
      if (event === 'projectSignal') {
        projectListeners.push(listener as (signal: ProjectSignal) => void)
      }

      return () => {}
    },
    emitPageResponse(page: string, payload: Record<string, unknown>): void {
      const signal = {
        kind: 'project',
        type: SIGNAL_TYPE_PAGE_RESPONSE,
        data: { page, payload },
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of projectListeners) {
        listener(signal)
      }
    },
    emitSubscriptionError(
      page: string,
      httpCode: number,
      errorCode: string,
      message: string,
      pageBreadcrumb?: readonly HilosPageCrumb[],
    ): void {
      const signal = {
        kind: 'project',
        type: SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
        data: {
          page,
          httpCode,
          errorCode,
          title: 'Server title',
          message,
          ...(pageBreadcrumb === undefined ? {} : { pageBreadcrumb }),
        },
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of projectListeners) {
        listener(signal)
      }
    },
    emitPageMoved(data: Record<string, unknown>): void {
      const signal = {
        kind: 'project',
        type: SIGNAL_TYPE_PAGE_MOVED,
        data,
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of projectListeners) {
        listener(signal)
      }
    },
  }
}

describe('bindPageScope', () => {
  it('binds the real framework preparer after the session answer and captures one opening', () => {
    const connection = fakeConnection()
    const fullConnection = connection as unknown as HilosConnection
    const releaseZone = bindTimeZoneState(fullConnection)
    const now = vi
      .spyOn(Date, 'now')
      .mockReturnValue(Date.parse('2026-10-23T00:15:00Z'))
    try {
      const pages = bindPageScope(fullConnection, new ScopeManager())
      pages.subscribe('hilos_analytics')
      expect(connection.sent).toEqual([])
      connection.emitSession('America/New_York')
      applyServerTime(Date.parse('2026-10-24T01:15:00Z'))
      pages.releaseOnSession()
      const captured = {
        timeZone: 'America/New_York',
        weekStartTs: String(Date.parse('2026-10-19T04:00:00Z')),
        dayStartTs: String(Date.parse('2026-10-23T04:00:00Z')),
        hourStartTs: String(Date.parse('2026-10-24T01:00:00Z')),
      }
      expect(connection.sent).toEqual([
        { type: 'page_subscribe', page: 'hilos_analytics', params: captured },
      ])
      connection.emitSession('Asia/Tokyo')
      expect(hilosTimeZone.get()).toBe('Asia/Tokyo')
      pages.releaseOnSession()
      expect(connection.sent).toHaveLength(1)
      expect(connection.sent[0]?.params).toEqual(captured)
      pages.subscribe('hilos_analytics')
      expect(connection.sent[1]?.params).toEqual({
        timeZone: 'Asia/Tokyo',
        weekStartTs: String(Date.parse('2026-10-18T15:00:00Z')),
        dayStartTs: String(Date.parse('2026-10-23T15:00:00Z')),
        hourStartTs: String(Date.parse('2026-10-24T01:00:00Z')),
      })
      pages.subscribe('hilos_analytics_person', { userId: '7' })
      expect(connection.sent[2]).toEqual({
        type: 'page_subscribe',
        page: 'hilos_analytics_person',
        params: { userId: '7' },
      })
    } finally {
      releaseZone()
      now.mockRestore()
      applyServerTime(Date.now())
    }
  })

  it('looks up exactly the owner returned by the binding', () => {
    const connection = fakeConnection() as unknown as HilosConnection
    const pages = bindPageScope(connection, new ScopeManager())

    expect(pageSubscriptionFor(connection)).toBe(pages)
  })

  it('keeps the owners of two connections independent', () => {
    const first = fakeConnection() as unknown as HilosConnection
    const second = fakeConnection() as unknown as HilosConnection
    const firstPages = bindPageScope(first, new ScopeManager())
    const secondPages = bindPageScope(second, new ScopeManager())
    firstPages.subscribe('first')
    secondPages.subscribe('second')

    expect(pageSubscriptionFor(first)).toBe(firstPages)
    expect(pageSubscriptionFor(second)).toBe(secondPages)
    expect(pageSubscriptionFor(first).pageKey()).toBe('first')
    expect(pageSubscriptionFor(second).pageKey()).toBe('second')
  })

  it('refuses a connection that has no bound owner', () => {
    const connection = fakeConnection() as unknown as HilosConnection

    expect(() => pageSubscriptionFor(connection)).toThrow(
      'No page subscription is bound to this connection',
    )
  })

  it('exposes the page_response schema keyed for projectSchemas', () => {
    expect(PAGE_SIGNAL_SCHEMAS[SIGNAL_TYPE_PAGE_RESPONSE]).toBeDefined()
  })

  it('exposes the subscription_page_error schema keyed for projectSchemas', () => {
    expect(
      PAGE_SIGNAL_SCHEMAS[SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR],
    ).toBeDefined()
  })

  it('routes a subscription_page_error for the current page into the page error', () => {
    const connection = fakeConnection()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      new ScopeManager(),
    )

    pages.subscribe('user', { id: '9' })
    connection.emitSubscriptionError(
      'user',
      404,
      'not_found',
      'Resource #9 not found',
    )

    expect(pages.pageError.get()?.httpCode).toBe(404)
  })

  it('routes a page_moved for the current page into the manager', () => {
    const connection = fakeConnection()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      new ScopeManager(),
    )
    const moved = vi.fn()
    pages.onPageMoved(moved)
    const handled = vi.spyOn(pages, 'handlePageMoved')
    const frame = {
      page: 'product',
      params: { slug: 'morning-meadow' },
      targetPage: 'product',
      targetParams: { slug: 'summer-meadow' },
    }

    pages.subscribe('product', { slug: 'morning-meadow' })
    connection.emitPageMoved(frame)

    expect(handled).toHaveBeenCalledWith(frame, undefined)
    expect(moved).toHaveBeenCalledWith({
      page: 'product',
      params: { slug: 'summer-meadow' },
    })
  })

  it('reads the page moved frame of its wire contract sample', async () => {
    const move = {
      page: 'moved_test_page',
      params: { slug: 'morning-meadow' },
      targetPage: 'moved_test_page',
      targetParams: { slug: 'summer-meadow' },
    }
    await readWireContract('frame/page_moved.json').prove({
      'previous-address': (sample) => {
        expect(pageOutcome(sample, SIGNAL_TYPE_PAGE_MOVED)).toEqual(move)
      },
      'translation-refresh': (sample) => {
        expect(pageOutcome(sample, SIGNAL_TYPE_PAGE_MOVED)).toEqual({
          ...move,
          translationRevision: 2,
          translationOpening: 2,
        })
      },
    })
  })

  it('reads the page subscription error frame of its wire contract sample', async () => {
    const refusal = {
      page: 'hilos_settings',
      httpCode: 401,
      errorCode: 'unauthorized',
      title: 'Unauthorized',
      message: 'Authentication is required.',
    }
    await readWireContract('frame/subscription_page_error.json').prove({
      'authentication-required': (sample) => {
        expect(
          pageOutcome(sample, SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR),
        ).toEqual(refusal)
      },
      'translation-refresh': (sample) => {
        expect(
          pageOutcome(sample, SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR),
        ).toEqual({ ...refusal, translationRevision: 2, translationOpening: 2 })
      },
    })
  })

  it('distinguishes successive openings of the same numbered page outcome', () => {
    for (const [type, data] of [
      [SIGNAL_TYPE_PAGE_RESPONSE, { page: 'product' }],
      [
        SIGNAL_TYPE_PAGE_MOVED,
        { page: 'product', params: {}, targetPage: 'shop', targetParams: {} },
      ],
      [
        SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
        {
          page: 'product',
          httpCode: 401,
          errorCode: 'unauthorized',
          title: 'Unauthorized',
          message: 'Authentication is required.',
        },
      ],
    ] as const) {
      const schema = PAGE_SIGNAL_SCHEMAS[type]
      const answer = { ...data, translationRevision: 2 }
      for (const translationOpening of [1, 2]) {
        const frame = { ...answer, translationOpening }
        expect(schema.parse(frame)).toEqual(frame)
      }
      for (const value of [0, 1.5, Number.MAX_SAFE_INTEGER + 1, null]) {
        for (const key of ['translationOpening', 'translationRevision']) {
          const frame = { ...answer, translationOpening: 1, [key]: value }
          expect(schema.safeParse(frame).success).toBe(false)
        }
      }
    }
  })

  it('delivers and keeps no outcome of an earlier opening of the same page, and takes a later number as its own', () => {
    const { connection, sockets } = socketConnection()
    const socket = sockets[0]!
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const moved = vi.fn()
    pages.onPageMoved(moved)
    const heard: string[] = []
    connection.on('projectSignal', (signal) => heard.push(signal.type))
    const keptForLateListener = (): string[] => {
      const kept: string[] = []
      connection.on('projectSignal', (signal) => kept.push(signal.type))()

      return kept
    }
    const answer = (translationOpening: number, name: string): void =>
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: 'product',
        translationRevision: 1,
        translationOpening,
        payload: {
          data: { name },
          refusedWindows: { offers: { errorCode: 'internal_error' } },
        },
      })
    const outcomes = (translationOpening: number): void => {
      socket.push(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
        page: 'product',
        translationRevision: 1,
        translationOpening,
        httpCode: 404,
        errorCode: PAGE_ERROR_NOT_FOUND,
        title: 'Not found',
        message: 'No such product',
      })
      answer(translationOpening, 'Mug')
      socket.push(SIGNAL_TYPE_PAGE_MOVED, {
        page: 'product',
        translationRevision: 1,
        translationOpening,
        params: {},
        targetPage: 'shop',
        targetParams: {},
      })
    }
    const name = (): unknown => scopes.page()?.data.signal('name').get()

    try {
      pages.releaseOnSession()
      pages.subscribe('product')
      pages.subscribe('product')
      expect(socket.send).toHaveBeenCalledTimes(2)

      outcomes(1)
      expect(heard).toEqual([])
      expect(keptForLateListener()).toEqual([])
      expect(pages.pageLoading.get()).toBe(true)
      expect(pages.pageError.get()).toBeNull()
      expect(moved).not.toHaveBeenCalled()

      outcomes(2)
      expect(heard).toEqual([
        SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
        SIGNAL_TYPE_PAGE_RESPONSE,
        SIGNAL_TYPE_PAGE_MOVED,
      ])
      expect(keptForLateListener()).toEqual([SIGNAL_TYPE_PAGE_RESPONSE])
      expect(pages.pageLoading.get()).toBe(false)
      expect(name()).toBe('Mug')
      expect(moved).toHaveBeenCalledTimes(1)

      // The server counts a subscribe this tab sent past the count as well.
      connection.send(
        JSON.stringify({
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: 'product',
          params: {},
        }),
      )
      answer(3, 'Jug')
      expect(name()).toBe('Jug')
      answer(2, 'Mug')
      expect(name()).toBe('Jug')
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: 'product',
        payload: { data: { name: 'Cup' } },
      })
      expect(name()).toBe('Cup')
    } finally {
      connection.close()
    }
  })

  it('counts openings across a replaced page subscription, skips a subscribe that was not sent, and starts again on a new socket', () => {
    vi.useFakeTimers()
    const { connection, sockets } = socketConnection()
    const scopes = new ScopeManager()
    const answer = (
      socket: Socket,
      translationOpening: number,
      name: string,
    ): void =>
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: 'product',
        translationRevision: 1,
        translationOpening,
        payload: { data: { name } },
      })
    const name = (): unknown => scopes.page()?.data.signal('name').get()

    try {
      const replaced = bindPageScope(connection, scopes)
      replaced.releaseOnSession()
      replaced.subscribe('product')
      const pages = bindPageScope(connection, scopes)
      pages.releaseOnSession()
      pages.subscribe('product')
      const first = sockets[0]!
      expect(first.send).toHaveBeenCalledTimes(2)
      answer(first, 1, 'Mug')
      expect(name()).toBeUndefined()
      answer(first, 2, 'Jug')
      expect(name()).toBe('Jug')

      first.push(SIGNAL_TYPE_PROTECTED_MODE, { active: true })
      pages.subscribe('product')
      expect(first.send).toHaveBeenCalledTimes(2)
      first.push(SIGNAL_TYPE_PROTECTED_MODE, { active: false })
      expect(first.send).toHaveBeenCalledTimes(3)
      answer(first, 2, 'Jug')
      expect(name()).toBeUndefined()
      answer(first, 3, 'Cup')
      expect(name()).toBe('Cup')

      first.emit('close')
      vi.runOnlyPendingTimers()
      const second = sockets[1]!
      second.emit('open')
      pages.releaseOnSession()
      expect(second.send).toHaveBeenCalledTimes(1)
      answer(second, 1, 'Bowl')
      expect(name()).toBe('Bowl')
    } finally {
      connection.close()
      vi.useRealTimers()
    }
  })

  it('keys a page_moved schema that refuses a frame without its target params', () => {
    const schema = PAGE_SIGNAL_SCHEMAS[SIGNAL_TYPE_PAGE_MOVED]
    const frame = {
      page: 'product',
      params: { slug: 'morning-meadow' },
      targetPage: 'product',
    }

    const moved = { ...frame, targetParams: { slug: 'summer-meadow' } }
    const blank = { ...frame, targetParams: { slug: '' } }

    expect(schema.safeParse(moved).success).toBe(true)
    expect(schema.safeParse(frame).success).toBe(false)
    expect(schema.safeParse(blank).success).toBe(false)
  })

  it('returns a manager that subscribes the page over the connection', () => {
    const connection = fakeConnection()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      new ScopeManager(),
    )
    pages.releaseOnSession()

    pages.subscribe('main')

    expect(connection.sent).toEqual([
      { type: 'page_subscribe', page: 'main', params: {} },
    ])
    expect(pages.pageKey()).toBe('main')
  })

  it('ingests a page_response for the current page into the page scope', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
    )

    pages.subscribe('main')
    connection.emitPageResponse('main', { data: { greeting: 'hi' } })

    expect(scopes.page()?.data.signal('greeting').get()).toBe('hi')
  })

  it('lets the windows section past the scope store, unstored', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
    )

    pages.subscribe('main')
    connection.emitPageResponse('main', {
      data: { greeting: 'hi' },
      windows: {
        settings: {
          filter: {},
          rows: [{ rowKey: 'a', slots: {} }],
          sort: [],
          limit: 10,
          totalCount: 1,
          totalExact: true,
          hasRowsBefore: false,
          hasRowsAfter: false,
          firstAnchor: null,
          lastAnchor: null,
        },
      },
    })

    // A window is held by the table's own controller, which normalizes its rows without
    // storing them here: a copy in the scope would be a second holder of one window, and
    // the two would part company on the first delta (HIL-642).
    expect(scopes.page()?.data.signal('greeting').get()).toBe('hi')
    expect(scopes.page()?.data.signal('windows').get()).toBeUndefined()
    expect(scopes.page()?.tables.signal('settings').get()).toEqual([])
  })

  it('drops a page_response for a page other than the current one', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
    )

    pages.subscribe('main')
    connection.emitPageResponse('profile', { data: { greeting: 'hi' } })

    expect(scopes.page()?.data.signal('greeting').get()).toBeUndefined()
  })

  it('applies the binding entity types to every page payload', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
      {
        entityTypes: { author: 'user' },
      },
    )

    pages.subscribe('main')
    connection.emitPageResponse('main', {
      entities: { author: { id: 7, name: 'Ada' } },
    })

    // The slot aliased `author` resolves under the canonical `user` type.
    const ref = scopes.page()?.data.signal('author').get() as
      { type: string; id: number } | undefined
    expect(ref?.type).toBe('user')
    expect(ref?.id).toBe(7)
  })

  it('delivers data, navigation and pageTranslations together on first ready, replaces without merging, and isolates navigation across list, profile and an untranslated neighbor', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)
    const identity = pageIdentity(scopes)
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
    )
    pages.releaseOnSession()

    const firstReady: Array<{
      totalUsers: unknown
      label: string | undefined
      breadcrumb: readonly HilosPageCrumb[] | undefined
      searchPlaceholder: string | undefined
      activeSummary: string | undefined
      sessionsHeading: string | undefined
      sessionsForTwo: string | undefined
    }> = []
    const stopLoading = subscribeSignal(pages.pageLoading, (loading) => {
      if (!loading) {
        const currentIdentity = identity.get()
        firstReady.push({
          totalUsers: scopes.page()?.data.signal('totalUsers').get(),
          label: currentIdentity?.label,
          breadcrumb: currentIdentity?.breadcrumb,
          searchPlaceholder: texts.string('search_placeholder'),
          activeSummary: texts.string('active_summary', { count: '2' }, 2),
          sessionsHeading: texts.nounHeading('session'),
          sessionsForTwo: texts.nounForCount('session', 2),
        })
      }
    })

    try {
      expect(texts.string('search_placeholder')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(identity.get()).toBeUndefined()

      pages.subscribe(HilosPages.USERS)
      expect(pages.pageLoading.get()).toBe(true)
      expect(connection.sent).toEqual([
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.USERS,
          params: {},
        },
      ])

      connection.emitPageResponse(HilosPages.USERS, {
        data: {
          totalUsers: 42,
          pageLabel: 'Пользователи системы',
          pageLead: 'Учётные записи и доступ',
          pageBreadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Панель' },
            { page: HilosPages.USERS, label: 'Люди' },
          ],
          pageTranslations: {
            strings: [
              {
                key: 'search_placeholder',
                tag: 'ru',
                params: [],
                number: null,
                text: 'Поиск по людям',
              },
              {
                key: 'active_summary',
                tag: 'ru',
                params: ['count'],
                number: 'count',
                text: {
                  one: '[[:count]] человек',
                  few: '[[:count]] человека',
                  many: '[[:count]] человек',
                },
              },
            ],
            nouns: [
              {
                key: 'session',
                tag: 'ru',
                title: 'Сессии',
                forms: { one: 'сессия', few: 'сессии', many: 'сессий' },
              },
            ],
          },
        },
      })
      stopLoading()

      expect(pages.pageLoading.get()).toBe(false)
      expect(firstReady).toEqual([
        {
          totalUsers: 42,
          label: 'Пользователи системы',
          breadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Панель' },
            { page: HilosPages.USERS, label: 'Люди' },
          ],
          searchPlaceholder: 'Поиск по людям',
          activeSummary: '2 человека',
          sessionsHeading: 'Сессии',
          sessionsForTwo: 'сессии',
        },
      ])
      expect(scopes.page()?.data.signal('totalUsers').get()).toBe(42)
      expect(identity.get()?.label).toBe('Пользователи системы')
      expect(identity.get()?.breadcrumb).toEqual([
        { page: HilosPages.DASHBOARD, label: 'Панель' },
        { page: HilosPages.USERS, label: 'Люди' },
      ])
      expect(texts.string('search_placeholder')).toBe('Поиск по людям')
      expect(texts.string('active_summary', { count: '2' }, 2)).toBe(
        '2 человека',
      )
      expect(texts.nounHeading('session')).toBe('Сессии')
      expect(texts.nounSingle('session')).toBe('сессия')
      expect(texts.nounForCount('session', 2)).toBe('сессии')

      // Replacing the whole bundle drops prior string and noun keys with no merge.
      connection.emitPageResponse(HilosPages.USERS, {
        data: {
          pageTranslations: {
            strings: [
              {
                key: 'empty_state',
                tag: 'en',
                params: [],
                number: null,
                text: 'No people yet',
              },
            ],
            nouns: [],
          },
        },
      })

      expect(texts.string('empty_state')).toBe('No people yet')
      expect(texts.string('search_placeholder')).toBeUndefined()
      expect(texts.string('active_summary', { count: '2' }, 2)).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(texts.nounSingle('session')).toBeUndefined()
      expect(texts.nounForCount('session', 2)).toBeUndefined()
      expect(scopes.page()?.data.signal('totalUsers').get()).toBe(42)
      expect(identity.get()?.label).toBe('Пользователи системы')

      // Moving to profile drops list texts at once and ignores a late list frame.
      pages.subscribe(HilosPages.PROFILE)
      expect(pages.pageLoading.get()).toBe(true)
      expect(texts.string('empty_state')).toBeUndefined()
      expect(identity.get()).toBeUndefined()

      connection.emitPageResponse(HilosPages.PROFILE, {
        data: {
          profileRole: 'member',
          pageLabel: 'Профиль',
          pageLead: 'Личные настройки',
          pageBreadcrumb: [{ page: HilosPages.PROFILE, label: 'Профиль' }],
          pageTranslations: {
            strings: [
              {
                key: 'profile_notice',
                tag: 'ru',
                params: ['name'],
                number: null,
                text: 'Аккаунт [[:name]]',
              },
            ],
            nouns: [
              {
                key: 'device',
                tag: 'ru',
                title: 'Устройства',
                forms: {
                  one: 'устройство',
                  few: 'устройства',
                  many: 'устройств',
                },
              },
            ],
          },
        },
      })

      expect(pages.pageLoading.get()).toBe(false)
      expect(scopes.page()?.data.signal('profileRole').get()).toBe('member')
      expect(identity.get()?.label).toBe('Профиль')
      expect(identity.get()?.breadcrumb).toEqual([
        { page: HilosPages.PROFILE, label: 'Профиль' },
      ])
      expect(texts.string('profile_notice', { name: 'Ada' })).toBe(
        'Аккаунт Ada',
      )
      expect(texts.nounHeading('device')).toBe('Устройства')
      expect(texts.nounForCount('device', 2)).toBe('устройства')
      expect(texts.string('empty_state')).toBeUndefined()
      expect(texts.string('search_placeholder')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()

      connection.emitPageResponse(HilosPages.USERS, {
        data: {
          profileRole: 'overwritten',
          totalUsers: 99,
          pageLabel: 'Запоздалый список',
          pageTranslations: {
            strings: [
              {
                key: 'search_placeholder',
                tag: 'ru',
                params: [],
                number: null,
                text: 'Старый поиск',
              },
            ],
            nouns: [
              {
                key: 'session',
                tag: 'ru',
                title: 'Сессии',
                forms: { one: 'сессия', few: 'сессии', many: 'сессий' },
              },
            ],
          },
        },
      })

      expect(texts.string('search_placeholder')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(scopes.page()?.data.signal('totalUsers').get()).toBeUndefined()
      expect(scopes.page()?.data.signal('profileRole').get()).toBe('member')
      expect(identity.get()?.label).toBe('Профиль')
      expect(texts.string('profile_notice', { name: 'Ada' })).toBe(
        'Аккаунт Ada',
      )
      expect(texts.nounHeading('device')).toBe('Устройства')

      // Moving to a neighbor without pageTranslations clears prior texts while keeping neighbor data and navigation.
      pages.subscribe(HilosPages.SETTINGS)
      connection.emitPageResponse(HilosPages.SETTINGS, {
        data: {
          maintenanceWindow: 'sunday',
          pageLabel: 'Settings',
          pageLead: 'Installation configuration',
          pageBreadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Admin' },
            { page: HilosPages.SETTINGS, label: 'Settings' },
          ],
        },
      })

      expect(pages.pageLoading.get()).toBe(false)
      expect(scopes.page()?.data.signal('maintenanceWindow').get()).toBe(
        'sunday',
      )
      expect(identity.get()?.label).toBe('Settings')
      expect(identity.get()?.breadcrumb).toEqual([
        { page: HilosPages.DASHBOARD, label: 'Admin' },
        { page: HilosPages.SETTINGS, label: 'Settings' },
      ])
      expect(texts.string('profile_notice', { name: 'Ada' })).toBeUndefined()
      expect(texts.nounHeading('device')).toBeUndefined()
      expect(texts.string('search_placeholder')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()

      expect(connection.sent).toEqual([
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.USERS,
          params: {},
        },
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.PROFILE,
          params: {},
        },
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.SETTINGS,
          params: {},
        },
      ])
    } finally {
      stopLoading()
      pages.unsubscribe()
    }
  })

  it('drops pageTranslations on repeat subscribe to the same key, awaitPageAnswer, subscription refusal with its trail, and unsubscribe, and restores on new answers', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const texts = pageTranslations(scopes)
    const identity = pageIdentity(scopes)
    const pages = bindPageScope(
      connection as unknown as HilosConnection,
      scopes,
    )
    pages.releaseOnSession()

    const bundle = (statusText: string, sessionTitle: string) => ({
      strings: [
        {
          key: 'status_label',
          tag: 'ru',
          params: [],
          number: null,
          text: statusText,
        },
      ],
      nouns: [
        {
          key: 'session',
          tag: 'ru',
          title: sessionTitle,
          forms: { one: 'сессия', few: 'сессии', many: 'сессий' },
        },
      ],
    })

    const refusalTrail: readonly HilosPageCrumb[] = [
      { page: HilosPages.DASHBOARD, label: 'Панель' },
      { page: HilosPages.USERS, label: 'Люди' },
      { page: HilosPages.USER, label: 'Пользователь' },
    ]

    try {
      pages.subscribe(HilosPages.USER, { userId: '7' })
      connection.emitPageResponse(HilosPages.USER, {
        data: {
          userName: 'Ada Lovelace',
          pageLabel: 'Пользователь',
          pageLead: 'Карточка',
          pageBreadcrumb: refusalTrail,
          pageTranslations: bundle('Активен', 'Сессии'),
        },
      })

      expect(texts.string('status_label')).toBe('Активен')
      expect(texts.nounHeading('session')).toBe('Сессии')
      expect(texts.nounSingle('session')).toBe('сессия')
      expect(texts.nounForCount('session', 2)).toBe('сессии')
      expect(identity.get()?.label).toBe('Пользователь')

      // Repeat subscribe to the same key resets translations immediately; the next answer restores them.
      pages.subscribe(HilosPages.USER, { userId: '7' })
      expect(pages.pageLoading.get()).toBe(true)
      expect(texts.string('status_label')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(texts.nounSingle('session')).toBeUndefined()
      expect(texts.nounForCount('session', 2)).toBeUndefined()
      expect(identity.get()).toBeUndefined()

      connection.emitPageResponse(HilosPages.USER, {
        data: {
          userName: 'Ada Lovelace',
          pageLabel: 'Пользователь',
          pageLead: 'Карточка',
          pageBreadcrumb: refusalTrail,
          pageTranslations: bundle('Обновлён', 'Активные сессии'),
        },
      })

      expect(pages.pageLoading.get()).toBe(false)
      expect(texts.string('status_label')).toBe('Обновлён')
      expect(texts.nounHeading('session')).toBe('Активные сессии')
      expect(texts.nounSingle('session')).toBe('сессия')
      expect(texts.nounForCount('session', 2)).toBe('сессии')

      // awaitPageAnswer clears translations without sending a frame; the re-decided answer restores them.
      const sentBeforeAwait = connection.sent.length
      pages.awaitPageAnswer()
      expect(pages.pageLoading.get()).toBe(true)
      expect(pages.pageError.get()).toBeNull()
      expect(connection.sent).toHaveLength(sentBeforeAwait)
      expect(texts.string('status_label')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(texts.nounSingle('session')).toBeUndefined()
      expect(texts.nounForCount('session', 2)).toBeUndefined()
      expect(identity.get()).toBeUndefined()

      connection.emitPageResponse(HilosPages.USER, {
        data: {
          userName: 'Ada Lovelace',
          pageLabel: 'Пользователь',
          pageLead: 'Карточка',
          pageBreadcrumb: refusalTrail,
          pageTranslations: bundle('Подтверждён', 'Сессии'),
        },
      })

      expect(pages.pageLoading.get()).toBe(false)
      expect(texts.string('status_label')).toBe('Подтверждён')
      expect(texts.nounHeading('session')).toBe('Сессии')
      expect(texts.nounForCount('session', 2)).toBe('сессии')

      // A refusal drops pageTranslations and personal data while keeping pageError and its static trail.
      connection.emitSubscriptionError(
        HilosPages.USER,
        404,
        PAGE_ERROR_NOT_FOUND,
        'Resource #7 not found',
        refusalTrail,
      )

      expect(pages.pageLoading.get()).toBe(false)
      expect(texts.string('status_label')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(texts.nounSingle('session')).toBeUndefined()
      expect(texts.nounForCount('session', 2)).toBeUndefined()
      expect(identity.get()).toBeUndefined()
      expect(scopes.page()?.data.signal('userName').get()).toBeUndefined()
      expect(pages.pageError.get()).toEqual({
        page: HilosPages.USER,
        httpCode: 404,
        errorCode: PAGE_ERROR_NOT_FOUND,
        title: 'Server title',
        message: 'Resource #7 not found',
        pageBreadcrumb: refusalTrail,
      })
      expect(
        pages.pageError.get()?.pageBreadcrumb?.map((crumb) => crumb.label),
      ).toEqual(['Панель', 'Люди', 'Пользователь'])

      // Returning through a new subscribe and successful response restores translations and clears the error.
      pages.subscribe(HilosPages.USER, { userId: '7' })
      expect(pages.pageError.get()).toBeNull()
      expect(pages.pageLoading.get()).toBe(true)
      expect(texts.string('status_label')).toBeUndefined()

      connection.emitPageResponse(HilosPages.USER, {
        data: {
          pageLabel: 'Пользователь',
          pageLead: 'Карточка',
          pageBreadcrumb: refusalTrail,
          pageTranslations: bundle('Восстановлен', 'Сессии'),
        },
      })

      expect(pages.pageError.get()).toBeNull()
      expect(pages.pageLoading.get()).toBe(false)
      expect(texts.string('status_label')).toBe('Восстановлен')
      expect(texts.nounHeading('session')).toBe('Сессии')
      expect(texts.nounSingle('session')).toBe('сессия')
      expect(texts.nounForCount('session', 2)).toBe('сессии')

      // Leaving the page clears translations and sends only the standard unsubscribe frame.
      pages.unsubscribe()
      expect(pages.pageKey()).toBeUndefined()
      expect(pages.pageLoading.get()).toBe(false)
      expect(pages.pageError.get()).toBeNull()
      expect(texts.string('status_label')).toBeUndefined()
      expect(texts.nounHeading('session')).toBeUndefined()
      expect(texts.nounSingle('session')).toBeUndefined()
      expect(texts.nounForCount('session', 2)).toBeUndefined()
      expect(identity.get()).toBeUndefined()

      expect(connection.sent).toEqual([
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.USER,
          params: { userId: '7' },
        },
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.USER,
          params: { userId: '7' },
        },
        {
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.USER,
          params: { userId: '7' },
        },
        {
          type: SIGNAL_TYPE_PAGE_UNSUBSCRIBE,
          page: HilosPages.USER,
        },
      ])
    } finally {
      pages.unsubscribe()
    }
  })
})

// Drive the real connection parser and emitter: page-scope registration precedes table binding.
describe('page and table presentation ingress', () => {
  function fixture() {
    const listeners = new Map<string, (event: { data?: unknown }) => void>()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
      webSocketFactory: () => ({
        send: () => {},
        close: () => {},
        addEventListener: (type, listener) => {
          listeners.set(type, listener)
        },
      }),
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    pages.subscribe('main')
    const scope = scopes.page()!
    const initial = normalizeTableRow(scope, {
      rowKey: 'a',
      slots: { user: { id: 7, name: 'old' } },
    })
    const events: string[] = []
    let extent = 107.25
    const table = (tableKey: string) => {
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport: () => {},
        frame: { columns: [] },
      })
      controller.ingestSubscriptionWindow(
        [initial],
        1,
        true,
        null,
        null,
        10,
        undefined,
        {},
        [],
      )
      const capture = vi.fn((request: TableGeometryCaptureRequest) => {
        events.push(`${tableKey}:capture`)
        return {
          records: request.records.map((measurement) => ({
            measurement,
            extent: { main: extent, work: 0, detail: 0, gap: 0, total: extent },
            workGap: 0,
          })),
        }
      })
      const registration = controller.geometry.register(capture)
      return {
        controller,
        registration,
        capture,
        bind: () =>
          bindTableViewport(
            connection,
            scopes,
            { page: 'main', tableKey },
            controller,
          ),
      }
    }
    connection.connect()
    const send = (page: string, payload: Record<string, unknown>) =>
      listeners.get('message')?.({
        data: JSON.stringify({
          type: SIGNAL_TYPE_PAGE_RESPONSE,
          data: { page, payload },
        }),
      })
    const window = {
      filter: {},
      rows: [{ rowKey: 'a', slots: { user: { id: 7, name: 'new' } } }],
      sort: [],
      limit: 10,
      totalCount: 1,
      totalExact: true,
      hasRowsBefore: false,
      hasRowsAfter: false,
      firstAnchor: null,
      lastAnchor: null,
    }
    return {
      connection,
      scopes,
      pages,
      scope,
      table,
      send,
      window,
      events,
      destroy: () => {
        extent = 0
      },
    }
  }

  it('captures every registered controller once before the early scope listener writes', () => {
    const f = fixture()
    const first = f.table('first')
    const second = f.table('second')
    const unbindFirst = first.bind()
    const unbindSecond = second.bind()
    let writes = 0
    const stop = subscribeSignal(
      f.scope.entities.signal({ type: 'user', id: 7 }),
      () => {
        if (writes++ === 0) {
          expect(f.events).toEqual(['first:capture', 'second:capture'])
          expect(first.registration.record('a', 'wide')?.live?.total).toBe(
            107.25,
          )
          expect(second.registration.record('a', 'wide')?.live?.total).toBe(
            107.25,
          )
        }
        f.events.push('store')
        f.destroy()
      },
    )
    f.connection.on('projectSignal', () => f.events.push('last-listener'))
    f.send('main', {
      entities: { user: { id: 7, name: 'page slot' } },
      windows: { first: f.window, second: f.window },
    })
    expect(writes).toBe(3)
    expect(first.capture).toHaveBeenCalledTimes(1)
    expect(second.capture).toHaveBeenCalledTimes(1)
    expect(f.events).toEqual([
      'first:capture',
      'second:capture',
      'store',
      'store',
      'store',
      'last-listener',
    ])
    expect(f.pages.pageLoading.get()).toBe(false)
    expect(
      f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
    ).toBe('new')
    stop()
    unbindFirst()
    unbindSecond()
    f.pages.unsubscribe()
    first.controller.dispose()
    second.controller.dispose()
    f.connection.close()
  })

  it('prepares a late table binder replay before its first normalization', () => {
    const f = fixture()
    f.send('main', { windows: { first: f.window } })
    const first = f.table('first')
    const stop = subscribeSignal(
      f.scope.entities.signal({ type: 'user', id: 7 }),
      () => {
        expect(first.registration.record('a', 'wide')?.live?.total).toBe(107.25)
        f.destroy()
      },
    )
    const unbind = first.bind()
    expect(first.capture).toHaveBeenCalledTimes(1)
    expect(
      f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
    ).toBe('new')
    expect(first.controller.rows.get()[0]?.rowKey).toBe('a')
    stop()
    unbind()
    f.pages.unsubscribe()
    first.controller.dispose()
    f.connection.close()
  })

  it('only prepares on foreign page frames and does not change row or window identities', () => {
    const f = fixture()
    const first = f.table('first')
    const unbind = first.bind()
    const ticket = first.registration.measurement('a', 'wide')
    f.send('other', {
      entities: { user: { id: 7, name: 'foreign' } },
      windows: { first: f.window },
    })
    expect(first.capture).toHaveBeenCalledTimes(1)
    expect(first.registration.measurement('a', 'wide')).toEqual(ticket)
    expect(first.controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { user: { type: 'user', id: 7 } },
    })
    expect(
      f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
    ).toBe('old')
    expect(f.pages.pageLoading.get()).toBe(true)
    unbind()
    first.capture.mockClear()
    f.send('main', { data: { afterUnmount: true } })
    expect(first.capture).not.toHaveBeenCalled()
    f.pages.unsubscribe()
    first.controller.dispose()
    f.connection.close()
  })

  it('releases preparation after a throwing early listener and accepts the next frame', () => {
    const f = fixture()
    const first = f.table('first')
    const stopThrowing = f.connection.on('projectSignal', () => {
      throw new Error('listener failed')
    })
    const unbind = first.bind()
    expect(() => f.send('main', { data: { first: true } })).toThrow(
      'listener failed',
    )
    stopThrowing()
    f.send('main', { windows: { first: f.window } })
    expect(first.capture).toHaveBeenCalledTimes(2)
    expect(first.controller.rows.get()[0]?.rowKey).toBe('a')
    unbind()
    f.pages.unsubscribe()
    first.controller.dispose()
    f.connection.close()
  })

  it('retires a refused window through the controller without normalizing table rows', () => {
    const f = fixture()
    const first = f.table('first')
    const unbind = first.bind()
    f.send('main', {
      refusedWindows: { first: { errorCode: 'internal_error' } },
    })
    expect(first.capture).toHaveBeenCalledTimes(1)
    expect(first.registration.measurement('a', 'wide')).toBeNull()
    expect(first.controller.rows.get()).toEqual([])
    expect(
      f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
    ).toBe('old')
    expect(f.pages.pageLoading.get()).toBe(false)
    unbind()
    f.pages.unsubscribe()
    first.controller.dispose()
    f.connection.close()
  })
})
