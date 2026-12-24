// The shared table window server, checked against the real controller and the
// real table binding on controlled time: what it sends must leave the table in
// the state a real server leaves it in.
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  type HilosConnection,
  type TableViewportDescriptor,
} from '../../src/connection/HilosConnection.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { type TableRow } from '../../src/state/TableRowsStore.js'
import { bindTableViewport } from '../../src/subscription/bindTableViewport.js'
import { TableViewportController } from '../../src/table/TableViewportController.js'
import {
  createTableWindowServer,
  type TableWindowServer,
  type TableWindowServerFrame,
  type TableWindowSource,
} from '../../src/testing/index.js'

const PAGE = 'people'
const TABLE = 'peopleTable'
const OTHER_TABLE = 'teamsTable'
const PAGE_SIZE = 10
/** The delay after which an unanswered window change turns the rows into loading. */
const SKELETON_MS = 400

const row = (rowKey: string) => ({ rowKey, slots: { name: rowKey } })

const untracked = (
  filter: Record<string, unknown> = {},
): TableViewportDescriptor => ({
  filter,
  sort: null,
  limit: PAGE_SIZE,
  anchor: null,
  anchorDirection: 'after',
  pageIndex: null,
})

/** Bind one real table to the server's connection part, as a page does. */
function bindTable(
  server: TableWindowServer,
  scopes: ScopeManager,
  tableKey: string,
  page = PAGE,
) {
  const connection = server.connection as unknown as HilosConnection
  const controller = new TableViewportController<TableRow>({
    resolve: (tableRow) => tableRow,
    sendViewport: (descriptor) =>
      connection.sendTableViewport(page, tableKey, descriptor),
    frame: { columns: [] },
  })
  const unbind = bindTableViewport(
    connection,
    scopes,
    { page, tableKey },
    controller,
  )

  return { controller, unbind }
}

function mount(tables: Record<string, TableWindowSource> = {}) {
  const server = createTableWindowServer({
    page: PAGE,
    tables: { [TABLE]: { rows: [row('a')], limit: PAGE_SIZE }, ...tables },
  })
  const scopes = new ScopeManager()
  scopes.openPage(PAGE)

  return { server, scopes, ...bindTable(server, scopes, TABLE) }
}

const rowKeys = (controller: TableViewportController<TableRow>) =>
  controller.rows.get().map((tableRow) => tableRow.rowKey)

afterEach(() => {
  vi.useRealTimers()
})

describe('createTableWindowServer', () => {
  it('hands a subscribing table its first window without an id, through the page answer', () => {
    const { server, controller } = mount({
      [TABLE]: {
        rows: [{ rowKey: 7, slots: { person: { id: 7, name: 'Ann' } } }],
        limit: PAGE_SIZE,
        sort: [{ field: 'name', direction: 'asc' }],
        progress: [{ scope: 'table', progressKey: 'import', current: 1 }],
      },
    })

    expect(controller.loaded.get()).toBe(true)
    // The table binding normalized the row: its key is a string, its entity a reference.
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: '7',
      row: { slots: { person: { type: 'person', id: 7 } } },
    })
    expect(controller.descriptor()).toMatchObject({
      limit: PAGE_SIZE,
      sort: [{ field: 'name', direction: 'asc' }],
    })
    expect(controller.progress.table.get()).toMatchObject({
      progressKey: 'import',
    })
    expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
    expect(server.requests).toEqual([])
  })

  it('answers a request in the same call with its id, and the skeleton delay changes nothing', () => {
    vi.useFakeTimers()
    const { server, controller } = mount()
    server.tables[TABLE] = { rows: [row('ann')], limit: PAGE_SIZE }

    controller.setSearch('ann')

    expect(server.requests).toEqual([
      expect.objectContaining({
        page: PAGE,
        tableKey: TABLE,
        requestId: expect.any(String),
        filter: { search: 'ann' },
        sort: null,
        limit: PAGE_SIZE,
        answered: true,
      }),
    ])
    expect(server.lastRequest(TABLE)).toBe(server.requests[0])
    expect(controller.hasPendingWindowRequest).toBe(false)
    expect(controller.lastAppliedWindowRequestId.get()).toBe(
      server.requests[0]?.requestId,
    )
    // The rows are the ones standing when the request arrived.
    expect(rowKeys(controller)).toEqual(['ann'])

    vi.advanceTimersByTime(SKELETON_MS)

    expect(controller.frame.body.get()).toBe('rows')
  })

  it('holds requests until the test answers: loading after the delay, the rows back on the answer', () => {
    vi.useFakeTimers()
    const { server, controller } = mount()
    const resume = server.hold()

    controller.setSearch('first')
    controller.setSearch('latest')

    expect(server.requests.map((request) => request.answered)).toEqual([
      false,
      false,
    ])
    expect(controller.hasPendingWindowRequest).toBe(true)
    vi.advanceTimersByTime(SKELETON_MS)
    expect(controller.frame.body.get()).toBe('loading')

    server.tables[TABLE] = { rows: [row('b')], limit: PAGE_SIZE }
    server.answer()

    // The answer went to the latest request and carried its id.
    expect(server.requests.map((request) => request.answered)).toEqual([
      false,
      true,
    ])
    expect(controller.lastAppliedWindowRequestId.get()).toBe(
      server.requests[1]?.requestId,
    )
    expect(controller.hasPendingWindowRequest).toBe(false)
    expect(controller.frame.body.get()).toBe('rows')
    expect(rowKeys(controller)).toEqual(['b'])

    resume()
    controller.setSearch('again')

    expect(server.requests.at(-1)?.answered).toBe(true)
    expect(controller.hasPendingWindowRequest).toBe(false)
  })

  it('answers the request the test names, which the table drops once a newer one is open', () => {
    const { server, controller } = mount()
    server.hold()
    controller.setSearch('first')
    controller.setSearch('latest')
    const [stale, latest] = server.requests
    server.tables[TABLE] = { rows: [row('b')], limit: PAGE_SIZE }

    server.answer(stale)

    expect(stale?.answered).toBe(true)
    expect(latest?.answered).toBe(false)
    expect(rowKeys(controller)).toEqual(['a'])
    expect(controller.hasPendingWindowRequest).toBe(true)
  })

  it('sends a snapshot without an id, which leaves the open request open', () => {
    vi.useFakeTimers()
    const { server, controller } = mount()
    server.hold()
    controller.setSearch('ann')
    server.tables[TABLE] = { rows: [row('b')], limit: PAGE_SIZE }

    server.snapshot(TABLE)

    expect(rowKeys(controller)).toEqual(['b'])
    expect(server.requests[0]?.answered).toBe(false)
    expect(controller.hasPendingWindowRequest).toBe(true)
    vi.advanceTimersByTime(SKELETON_MS)
    expect(controller.frame.body.get()).toBe('loading')

    server.answer()

    expect(controller.frame.body.get()).toBe('rows')
  })

  it('refuses the latest request with its id, which closes it', () => {
    vi.useFakeTimers()
    const { server, controller } = mount()
    const refusals: unknown[] = []
    server.connection.on('tableWindowRefused', (signal: { data: unknown }) =>
      refusals.push(signal.data),
    )
    server.hold()
    controller.setSearch('ann')

    server.refuse('internal_error')

    expect(refusals).toEqual([
      {
        page: PAGE,
        tableKey: TABLE,
        errorCode: 'internal_error',
        requestId: server.requests[0]?.requestId,
      },
    ])
    expect(server.requests[0]?.answered).toBe(true)
    expect(controller.hasPendingWindowRequest).toBe(false)
    expect(controller.frame.refusal.get()).toBe('internal_error')
    vi.advanceTimersByTime(SKELETON_MS)
    expect(controller.frame.body.get()).not.toBe('loading')
  })

  it('throws when the test answers or refuses a request the page did not send', () => {
    const { server, controller } = mount()
    const none = /latest window request is already answered/

    expect(() => server.answer()).toThrow(none)
    expect(() => server.refuse('internal_error')).toThrow(none)
    expect(() => server.answerFrame()).toThrow(none)
    expect(() => server.refusalFrame('internal_error')).toThrow(none)

    // A request the server answered by itself is not waiting either.
    controller.setSearch('ann')

    expect(() => server.answer()).toThrow(none)
    expect(() => server.refuse('internal_error')).toThrow(none)

    const foreign = { ...server.requests[0]! }

    expect(() => server.answer(foreign)).toThrow(/not one this server took/)
  })

  it('answers a request that carries no id without one', () => {
    const { server } = mount()
    const windows: { data: Record<string, unknown> }[] = []
    server.connection.on(
      'tableWindow',
      (signal: { data: Record<string, unknown> }) => windows.push(signal),
    )

    server.connection.sendTableViewport(PAGE, TABLE, untracked())

    expect(server.requests[0]?.requestId).toBeUndefined()
    expect(windows).toHaveLength(1)
    expect(windows[0]?.data).not.toHaveProperty('requestId')
    expect(windows[0]?.data).toMatchObject({ page: PAGE, tableKey: TABLE })
  })

  it('names the order of the request in its answer and keeps it in a later snapshot', () => {
    const opening = [{ field: 'name', direction: 'asc' }] as const
    const asked = [{ field: 'age', direction: 'desc' }] as const
    const server = createTableWindowServer({
      page: PAGE,
      tables: { [TABLE]: { rows: [], limit: PAGE_SIZE, sort: opening } },
    })

    expect(server.snapshotFrame(TABLE).data.sort).toEqual(opening)
    expect(server.subscriptionWindow(TABLE).sort).toEqual(opening)

    server.hold()
    server.connection.sendTableViewport(PAGE, TABLE, {
      ...untracked(),
      requestId: '1:0:1',
      sort: asked,
    })

    expect(server.answerFrame().data).toMatchObject({
      requestId: '1:0:1',
      sort: asked,
    })
    expect(server.snapshotFrame(TABLE).data.sort).toEqual(asked)
    // The first window of a new mount opens in the table's own order again.
    expect(server.subscriptionWindow(TABLE).sort).toEqual(opening)
  })

  it('builds every window from the state standing at that moment, a function of the request included', () => {
    const everyone = [row('ann'), row('bob')]
    const { server, controller } = mount({
      [TABLE]: (request) => {
        const search = request?.filter.search
        const rows =
          typeof search === 'string'
            ? everyone.filter(({ rowKey }) => rowKey.includes(search))
            : everyone

        return {
          rows,
          limit: PAGE_SIZE,
          totalCount: 40,
          totalExact: false,
          hasRowsAfter: true,
          firstAnchor: { name: rows[0]?.rowKey },
          lastAnchor: { name: rows.at(-1)?.rowKey },
        }
      },
    })

    expect(rowKeys(controller)).toEqual(['ann', 'bob'])
    expect(server.subscriptionWindow(TABLE)).toMatchObject({
      totalCount: 40,
      totalExact: false,
    })

    controller.setSearch('bo')

    expect(rowKeys(controller)).toEqual(['bob'])
    expect(server.answerFrame(server.requests[0]).data).toMatchObject({
      totalCount: 40,
      totalExact: false,
      hasRowsBefore: false,
      hasRowsAfter: true,
      firstAnchor: { name: 'bob' },
      lastAnchor: { name: 'bob' },
    })
    expect(server.snapshotFrame(TABLE).data).not.toHaveProperty('rowsBefore')

    server.tables[TABLE] = { rows: [], limit: PAGE_SIZE, rowsBefore: 20 }

    expect(server.snapshotFrame(TABLE).data.rowsBefore).toBe(20)
    expect(server.subscriptionWindow(TABLE).rowsBefore).toBe(20)
  })

  it('serves several tables, one of them on a page of its own', () => {
    const otherPage = 'teams'
    const server = createTableWindowServer({
      page: PAGE,
      tables: {
        [TABLE]: { rows: [row('a')], limit: PAGE_SIZE },
        [OTHER_TABLE]: { page: otherPage, rows: [row('t')], limit: PAGE_SIZE },
      },
    })
    const scopes = new ScopeManager()
    scopes.openPage(PAGE)
    const people = bindTable(server, scopes, TABLE)

    expect(rowKeys(people.controller)).toEqual(['a'])
    expect(server.snapshotFrame(OTHER_TABLE).data.page).toBe(otherPage)

    scopes.openPage(otherPage)
    const teams = bindTable(server, scopes, OTHER_TABLE, otherPage)

    expect(rowKeys(teams.controller)).toEqual(['t'])

    server.hold()
    teams.controller.setSearch('t')

    expect(server.lastRequest(TABLE)).toBeUndefined()
    expect(server.lastRequest()).toMatchObject({
      page: otherPage,
      tableKey: OTHER_TABLE,
    })
  })

  it('reports the windows the registered tables hold, and forgets a table that left', () => {
    const { server, controller, unbind } = mount()
    controller.setSearch('ann')

    const held = server.connection.tableWindowDescriptors()

    expect(held[TABLE]).toMatchObject({
      filter: { search: 'ann' },
      limit: PAGE_SIZE,
    })
    expect(held[TABLE]).not.toHaveProperty('requestId')
    expect(server.connection.tableWindowDescriptors(true)[TABLE]).toMatchObject(
      { filter: {} },
    )

    // Another holder leaving does not drop this table's registration.
    server.connection.unregisterTableWindow(TABLE, { descriptor: () => null })

    expect(server.connection.tableWindowDescriptors()).toHaveProperty(TABLE)

    unbind()

    expect(server.connection.tableWindowDescriptors()).toEqual({})
  })

  it('gives a table declared after its mount its first window on the first snapshot', () => {
    const server = createTableWindowServer({ page: PAGE })
    const scopes = new ScopeManager()
    scopes.openPage(PAGE)
    const { controller } = bindTable(server, scopes, TABLE)

    expect(controller.loaded.get()).toBe(false)
    expect(controller.descriptor()).toBeNull()

    server.tables[TABLE] = { rows: [row('a')], limit: PAGE_SIZE }
    server.snapshot(TABLE)

    // A plain window would not teach the table its size; the page answer does.
    expect(controller.descriptor()).toMatchObject({ limit: PAGE_SIZE })
    expect(rowKeys(controller)).toEqual(['a'])

    server.tables[TABLE] = { rows: [row('b')], limit: PAGE_SIZE }
    server.snapshot(TABLE)

    expect(rowKeys(controller)).toEqual(['b'])
  })

  it('hands a remounted table its first window again, and leaves the departed binding alone', () => {
    const { server, scopes, controller, unbind } = mount()
    unbind()
    server.tables[TABLE] = { rows: [row('b')], limit: PAGE_SIZE }

    const next = bindTable(server, scopes, TABLE)

    expect(rowKeys(next.controller)).toEqual(['b'])
    expect(rowKeys(controller)).toEqual(['a'])
  })

  it('names the mistake when a window is asked for an undeclared table or past the server', () => {
    const server = createTableWindowServer({ page: PAGE })

    expect(() =>
      server.connection.sendTableViewport(PAGE, TABLE, untracked()),
    ).toThrow(/no table "peopleTable" is declared/)
    expect(() => server.snapshot(TABLE)).toThrow(/no table "peopleTable"/)

    // A registration whose page-answer subscription never reached the server.
    server.tables[TABLE] = { rows: [], limit: PAGE_SIZE }
    server.connection.registerTableWindow(TABLE, { descriptor: () => null })

    expect(() => server.snapshot(TABLE)).toThrow(
      /page-answer subscription never reached the server/,
    )

    // Once the table left, a later page-answer subscription is nobody's.
    server.connection.unregisterTableWindow(TABLE)
    const answers: unknown[] = []
    server.connection.on('projectSignal', (signal: unknown) =>
      answers.push(signal),
    )

    expect(answers).toEqual([])
  })

  it('stops sending to a listener that unsubscribed', () => {
    const { server } = mount()
    const windows: unknown[] = []
    const refusals: unknown[] = []
    const stopWindows = server.connection.on('tableWindow', (signal: unknown) =>
      windows.push(signal),
    )
    const stopRefusals = server.connection.on(
      'tableWindowRefused',
      (signal: unknown) => refusals.push(signal),
    )
    stopWindows()
    stopRefusals()
    server.hold()
    server.connection.sendTableViewport(PAGE, TABLE, untracked())

    server.refuse('internal_error')
    server.snapshot(TABLE)

    expect(windows).toEqual([])
    expect(refusals).toEqual([])
    // An event that is not the server's own subscribes to nothing.
    expect(server.connection.on('tableProgress', () => {})()).toBeUndefined()
  })

  it('takes requests off a fake socket and delivers its frames to it', () => {
    const delivered: TableWindowServerFrame[] = []
    const server = createTableWindowServer({
      page: PAGE,
      tables: {
        [TABLE]: {
          rows: [row('a')],
          limit: PAGE_SIZE,
          filter: { team: 'core' },
          progress: [{ scope: 'table', progressKey: 'import', current: 1 }],
        },
      },
      deliver: (frame) => delivered.push(frame),
    })

    expect(server.receive({ type: 'action', action: 'save' })).toBeUndefined()
    expect(server.receive('table_viewport')).toBeUndefined()
    expect(server.receive(null)).toBeUndefined()

    const tracked = server.receive({
      type: 'table_viewport',
      page: PAGE,
      tableKey: TABLE,
      limit: PAGE_SIZE,
      pageIndex: 2,
      requestId: '1:0:1',
      filter: { search: 'ann' },
      sort: [{ field: 'name', direction: 'desc' }],
      rendered: ['name'],
    })

    expect(tracked).toBe(server.requests[0])
    expect(tracked).toMatchObject({
      page: PAGE,
      tableKey: TABLE,
      requestId: '1:0:1',
      filter: { search: 'ann' },
      limit: PAGE_SIZE,
      answered: true,
      descriptor: {
        anchor: null,
        anchorDirection: 'after',
        pageIndex: 2,
        rendered: ['name'],
      },
    })
    expect(delivered).toEqual([
      {
        type: 'table_window',
        data: {
          page: PAGE,
          tableKey: TABLE,
          requestId: '1:0:1',
          rows: [row('a')],
          totalCount: 1,
          totalExact: true,
          limit: PAGE_SIZE,
          hasRowsBefore: false,
          hasRowsAfter: false,
          sort: [{ field: 'name', direction: 'desc' }],
          firstAnchor: null,
          lastAnchor: null,
        },
      },
    ])

    // The frame left an empty filter, an absent order and its id out.
    server.hold()
    const bare = server.receive({
      type: 'table_viewport',
      page: PAGE,
      tableKey: TABLE,
      limit: PAGE_SIZE,
      anchor: { name: 'a' },
      anchorDirection: 'before',
    })

    expect(bare).toMatchObject({ requestId: undefined, filter: {}, sort: null })
    expect(bare?.descriptor).toEqual({
      filter: {},
      sort: null,
      limit: PAGE_SIZE,
      anchor: { name: 'a' },
      anchorDirection: 'before',
      pageIndex: null,
    })
    expect(delivered).toHaveLength(1)

    // Building a frame sends nothing and answers nothing.
    expect(server.refusalFrame('internal_error')).toEqual({
      type: 'table_window_refused',
      data: { page: PAGE, tableKey: TABLE, errorCode: 'internal_error' },
    })
    expect(server.answerFrame().data).not.toHaveProperty('requestId')
    expect(bare?.answered).toBe(false)
    expect(delivered).toHaveLength(1)

    server.snapshot(TABLE)

    expect(delivered.at(-1)).toEqual(server.snapshotFrame(TABLE))
    expect(delivered.at(-1)?.data).not.toHaveProperty('requestId')
    expect(server.subscriptionWindow(TABLE)).toMatchObject({
      rows: [row('a')],
      filter: { team: 'core' },
      progress: [{ scope: 'table', progressKey: 'import', current: 1 }],
    })
    server.tables[TABLE] = { rows: [], limit: PAGE_SIZE, progress: [] }
    expect(server.subscriptionWindow(TABLE)).not.toHaveProperty('progress')
    expect(server.subscriptionWindow(TABLE).filter).toEqual({})
  })
})
