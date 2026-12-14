import { describe, expect, it, vi } from 'vitest'

import {
  ANALYTICS_BROWSER_SESSION_LIST_TABLE,
  ANALYTICS_BROWSER_SESSION_ROUTE_PARAM,
  ANALYTICS_PEOPLE_TABLE,
  ANALYTICS_PERSON_ROUTE_PARAM,
  createHilosAnalyticsActionsTable,
  createHilosAnalyticsBrowserSessionListTable,
  createHilosAnalyticsBrowserSessionsTable,
  createHilosAnalyticsOverview,
  createHilosAnalyticsPeopleTable,
  hilosAnalyticsBrowserSession,
  hilosAnalyticsPerson,
  type HilosAnalyticsContext,
} from '../../../src/admin/analytics/index.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { createAppPageRouter } from '../../../src/routing/appPageRouter.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { applyServerTime } from '../../../src/session/serverClock.js'
import { SESSION_SIGNAL_SCHEMAS } from '../../../src/session/sessionScope.js'
import { createSignal } from '../../../src/state/signal.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import {
  type TableSort,
  type TableViewportController,
} from '../../../src/table/TableViewportController.js'
import { bindTimeZoneState } from '../../../src/timeZone/timeZoneState.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'

const attendanceAt = Date.parse('2025-01-03T01:15:00Z')
const periodContext = {
  timeZone: 'America/New_York',
  weekStartTs: Date.parse('2024-12-30T05:00:00Z'),
  dayStartTs: Date.parse('2025-01-02T05:00:00Z'),
  hourStartTs: Date.parse('2025-01-03T01:00:00Z'),
}

const analyticsBreadcrumb = [
  { page: HilosPages.DASHBOARD, label: 'Hilos' },
  { page: HilosPages.ANALYTICS, label: 'Analytics' },
]
const lastSeenSort: TableSort = { field: 'lastSeenTs', direction: 'desc' }

function withPageAnswer(
  { text }: WireContractCase,
  page: string,
  params: Record<string, unknown>,
  label: string,
  check: (context: HilosAnalyticsContext, socket: Socket) => void,
  sentParams = params,
): void {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: { ...SESSION_SIGNAL_SCHEMAS, ...PAGE_SIGNAL_SCHEMAS },
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  const releaseZone = bindTimeZoneState(connection)
  const clock = vi.spyOn(Date, 'now').mockReturnValue(attendanceAt)

  try {
    connection.connect()
    socket.emit('open')
    pages.subscribe(page, params)
    socket.emit('message', {
      data: JSON.stringify({
        type: 'handshake_response',
        data: {
          entities: { currentUser: { id: 7, timeZone: 'America/New_York' } },
          data: { accessLossReason: null },
        },
      }),
    })
    applyServerTime(attendanceAt)
    pages.releaseOnSession()

    expect(socket.send).toHaveBeenCalledTimes(1)
    expect(JSON.parse(socket.send.mock.calls[0]![0])).toStrictEqual({
      type: 'page_subscribe',
      page,
      params: sentParams,
    })
    socket.emit('message', { data: text })

    expect(scopes.page()?.key).toBe(page)
    expect(pageIdentity(scopes).get()?.label).toBe(label)
    check({ connection, scopes }, socket)
  } finally {
    pages.unsubscribe()
    connection.close()
    releaseZone()
    clock.mockRestore()
    applyServerTime(Date.now())
  }
}

function expectAnalyticsTabs(scopes: ScopeManager): void {
  const identity = pageIdentity(scopes).get()
  expect(identity?.pageHeadOwner).toMatchObject({
    page: HilosPages.ANALYTICS,
    label: 'Analytics',
    lead: 'What a browser session did, in order, and which sessions a person signed into.',
  })
  expect(identity?.breadcrumb).toStrictEqual(analyticsBreadcrumb)
  expect(identity?.pageTabs).toStrictEqual([
    { page: HilosPages.ANALYTICS, label: 'Overview' },
    { page: HilosPages.ANALYTICS_BROWSER_SESSIONS, label: 'Browser sessions' },
    { page: HilosPages.ANALYTICS_PEOPLE, label: 'People' },
  ])
}

function expectColdWindow<Row>(
  socket: Socket,
  table: {
    controller: TableViewportController<Row>
    start(): void
    dispose(): void
  },
  expected: {
    page: string
    tableKey: string
    sort: TableSort
    filter: Record<string, unknown>
  },
): void {
  try {
    expect(table.controller.descriptor(true)).toBeNull()
    const sentBeforeMount = socket.send.mock.calls.length
    table.start()
    expect(table.controller.descriptor(true)).toMatchObject({
      limit: 25,
      sort: [expected.sort],
    })
    expect(table.controller.rows.get()).toStrictEqual([])
    expect(table.controller.frame.body.get()).toBe('loading')
    const requests = socket.send.mock.calls
      .slice(sentBeforeMount)
      .map(([text]) => JSON.parse(String(text)) as { type: string })
      .filter(({ type }) => type === 'table_viewport')
    expect(requests).toEqual([
      expect.objectContaining({
        type: 'table_viewport',
        page: expected.page,
        tableKey: expected.tableKey,
        filter: expected.filter,
        sort: [expected.sort],
        limit: 25,
      }),
    ])
  } finally {
    table.dispose()
  }
}

describe('Analytics page wire contracts', () => {
  it('applies the Analytics attendance overview', async () => {
    await readWireContract('page/hilos_analytics.json').prove({
      attendance: (wire) =>
        withPageAnswer(
          wire,
          HilosPages.ANALYTICS,
          {},
          'Analytics',
          ({ scopes }) => {
            expectAnalyticsTabs(scopes)
            const overview = createHilosAnalyticsOverview(scopes)
            try {
              overview.start()
              expect(overview.snapshot.get()).toStrictEqual({
                ...periodContext,
                asOfTs: attendanceAt,
                visitorsThisWeek: 3,
                visitorsToday: 2,
                visitorsThisHour: 1,
              })
            } finally {
              overview.dispose()
            }
          },
          {
            timeZone: periodContext.timeZone,
            weekStartTs: String(periodContext.weekStartTs),
            dayStartTs: String(periodContext.dayStartTs),
            hourStartTs: String(periodContext.hourStartTs),
          },
        ),
    })
  })

  it('applies the browser-session header and cold actions window', async () => {
    await readWireContract('page/hilos_analytics_browser_session.json').prove({
      'signed-in-browser': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.ANALYTICS_BROWSER_SESSION,
          { [ANALYTICS_BROWSER_SESSION_ROUTE_PARAM]: '41' },
          'Browser session #41',
          (context, socket) => {
            const identity = pageIdentity(context.scopes).get()
            expect(identity?.pageHeadOwner).toMatchObject({
              page: HilosPages.ANALYTICS_BROWSER_SESSION,
              label: 'Browser session',
              lead: 'Actions recorded in one browser session, in source-time order.',
            })
            expect(identity?.breadcrumb).toStrictEqual([
              ...analyticsBreadcrumb,
              {
                page: HilosPages.ANALYTICS_BROWSER_SESSIONS,
                label: 'Browser sessions',
              },
              {
                page: HilosPages.ANALYTICS_BROWSER_SESSION,
                label: 'Browser session',
              },
            ])
            expect(
              hilosAnalyticsBrowserSession(context.scopes).get(),
            ).toStrictEqual({
              id: 41,
              browser: 'Chrome 128 · Windows',
              lastSignedInUserId: 8,
              lastSignedInUserLabel: 'Olena Kovalenko',
            })
            expectColdWindow(
              socket,
              createHilosAnalyticsActionsTable(context, {
                page: HilosPages.ANALYTICS_BROWSER_SESSION,
                browserSessionId: 41,
              }),
              {
                page: HilosPages.ANALYTICS_BROWSER_SESSION,
                tableKey: 'hilosAnalyticsActions',
                filter: { browserSession: 41 },
                sort: { field: 'createdTs', direction: 'asc' },
              },
            )
          },
        ),
    })
  })

  it('applies the person header and cold sessions window', async () => {
    await readWireContract('page/hilos_analytics_person.json').prove({
      'person-with-sessions': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.ANALYTICS_PERSON,
          { [ANALYTICS_PERSON_ROUTE_PARAM]: '8' },
          'Olena Kovalenko (#8)',
          (context, socket) => {
            const identity = pageIdentity(context.scopes).get()
            expect(identity?.pageHeadOwner).toMatchObject({
              page: HilosPages.ANALYTICS_PERSON,
              label: 'Person',
              lead: 'Browser sessions where this person signed in last. Other people may have performed actions in the same browser.',
            })
            expect(identity?.breadcrumb).toStrictEqual([
              ...analyticsBreadcrumb,
              { page: HilosPages.ANALYTICS_PEOPLE, label: 'People' },
              { page: HilosPages.ANALYTICS_PERSON, label: 'Person' },
            ])
            expect(hilosAnalyticsPerson(context.scopes).get()).toStrictEqual({
              name: 'Olena Kovalenko',
              photo: null,
            })
            expectColdWindow(
              socket,
              createHilosAnalyticsBrowserSessionsTable(context, {
                page: HilosPages.ANALYTICS_PERSON,
                userId: 8,
              }),
              {
                page: HilosPages.ANALYTICS_PERSON,
                tableKey: 'hilosAnalyticsBrowserSessions',
                filter: { user: 8 },
                sort: lastSeenSort,
              },
            )
          },
        ),
    })
  })

  it('applies the browser sessions catalog and cold list window', async () => {
    await readWireContract('page/hilos_analytics_browser_sessions.json').prove({
      'cold-browser-sessions': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.ANALYTICS_BROWSER_SESSIONS,
          {},
          'Browser sessions',
          (context, socket) => {
            expectAnalyticsTabs(context.scopes)
            const router = createAppPageRouter({})
            expectColdWindow(
              socket,
              createHilosAnalyticsBrowserSessionListTable(context, {
                currentRoute: createSignal(
                  router.match('/hilos/analytics/browser-sessions'),
                ),
                replacePath: vi.fn(),
              }),
              {
                page: HilosPages.ANALYTICS_BROWSER_SESSIONS,
                tableKey: ANALYTICS_BROWSER_SESSION_LIST_TABLE,
                filter: { ...periodContext, period: 'today' },
                sort: lastSeenSort,
              },
            )
          },
        ),
    })
  })

  it('applies the People catalog and cold list window', async () => {
    await readWireContract('page/hilos_analytics_people.json').prove({
      'cold-people': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.ANALYTICS_PEOPLE,
          {},
          'People',
          (context, socket) => {
            expectAnalyticsTabs(context.scopes)
            expectColdWindow(
              socket,
              createHilosAnalyticsPeopleTable(context, {
                page: HilosPages.ANALYTICS_PEOPLE,
              }),
              {
                page: HilosPages.ANALYTICS_PEOPLE,
                tableKey: ANALYTICS_PEOPLE_TABLE,
                filter: { ...periodContext, period: 'today' },
                sort: lastSeenSort,
              },
            )
          },
        ),
    })
  })
})
