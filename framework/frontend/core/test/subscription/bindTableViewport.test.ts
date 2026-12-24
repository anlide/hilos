import { describe, expect, it, vi } from 'vitest'
import { bindTableViewport } from '../../src/subscription/bindTableViewport.js'
import {
  type HilosConnection,
  type TableAnchor,
  type TableViewportDescriptor,
  type TableWindowDescriptorSource,
} from '../../src/connection/HilosConnection.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../src/protocol/constants.js'
import { type PageResponseWire } from '../../src/protocol/scopePayload.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { type EntityRef } from '../../src/state/EntityStore.js'
import { type TableRow } from '../../src/state/TableRowsStore.js'
import { normalizeTableRow } from '../../src/state/normalizer.js'
import { subscribeSignal } from '../../src/state/signal.js'
import {
  TableViewportController,
  type TableAnnouncePlacement,
  type TableFacetCountsByFilter,
  type TableSortOrder,
  type TableViewportDelta,
  type TableWindowEdges,
  type TableWindowOrder,
  type TableWindowSink,
} from '../../src/table/TableViewportController.js'
import { type HilosTableBulkReport } from '../../src/table/tableBulk.js'
import { type HilosTableProgressFrame } from '../../src/table/tableProgress.js'
import { type TableGeometryCaptureRequest } from '../../src/table/tableViewportGeometry.js'
import {
  type TableBulkReportSignal,
  type TableFacetCountsSignal,
  type TableProgressSignal,
  type TableViewportAnnounceSignal,
  type TableViewportUnannounceSignal,
  type TableViewportAppendSignal,
  type TableViewportCountSignal,
  type TableViewportOwnCreateSignal,
  type TableViewportDeltaSignal,
  type TableWindowSignal,
  type TableWindowRefusedSignal,
  type TableViewportFrozenSignal,
  type ProjectSignal,
} from '../../src/protocol/parseSignal.js'

/** A connection double emitting the table signals, with real unsubscribe. */
function fakeConnection() {
  const windowListeners = new Set<(signal: TableWindowSignal) => void>()
  const windowRefusedListeners = new Set<
    (signal: TableWindowRefusedSignal) => void
  >()
  const frozenListeners = new Set<(signal: TableViewportFrozenSignal) => void>()
  const deltaListeners = new Set<(signal: TableViewportDeltaSignal) => void>()
  const countListeners = new Set<(signal: TableViewportCountSignal) => void>()
  const appendListeners = new Set<(signal: TableViewportAppendSignal) => void>()
  const ownCreateListeners = new Set<
    (signal: TableViewportOwnCreateSignal) => void
  >()
  const announceListeners = new Set<
    (signal: TableViewportAnnounceSignal) => void
  >()
  const unannounceListeners = new Set<
    (signal: TableViewportUnannounceSignal) => void
  >()
  const progressListeners = new Set<(signal: TableProgressSignal) => void>()
  const bulkReportListeners = new Set<(signal: TableBulkReportSignal) => void>()
  const facetCountListeners = new Set<
    (signal: TableFacetCountsSignal) => void
  >()
  const projectListeners = new Set<(signal: ProjectSignal) => void>()
  const registered = new Map<string, TableWindowDescriptorSource>()

  return {
    registered,
    on(event: string, listener: (signal: never) => void): () => void {
      switch (event) {
        case 'projectSignal': {
          const typed = listener as unknown as (signal: ProjectSignal) => void
          projectListeners.add(typed)

          return () => projectListeners.delete(typed)
        }
        case 'tableWindow': {
          const typed = listener as unknown as (
            signal: TableWindowSignal,
          ) => void
          windowListeners.add(typed)

          return () => windowListeners.delete(typed)
        }
        case 'tableWindowRefused': {
          const typed = listener as unknown as (
            signal: TableWindowRefusedSignal,
          ) => void
          windowRefusedListeners.add(typed)

          return () => windowRefusedListeners.delete(typed)
        }
        case 'tableViewportFrozen': {
          const typed = listener as unknown as (
            signal: TableViewportFrozenSignal,
          ) => void
          frozenListeners.add(typed)

          return () => frozenListeners.delete(typed)
        }
        case 'tableViewportCount': {
          const typed = listener as unknown as (
            signal: TableViewportCountSignal,
          ) => void
          countListeners.add(typed)

          return () => countListeners.delete(typed)
        }
        case 'tableViewportAppend': {
          const typed = listener as unknown as (
            signal: TableViewportAppendSignal,
          ) => void
          appendListeners.add(typed)

          return () => appendListeners.delete(typed)
        }
        case 'tableViewportOwnCreate': {
          const typed = listener as unknown as (
            signal: TableViewportOwnCreateSignal,
          ) => void
          ownCreateListeners.add(typed)

          return () => ownCreateListeners.delete(typed)
        }
        case 'tableViewportAnnounce': {
          const typed = listener as unknown as (
            signal: TableViewportAnnounceSignal,
          ) => void
          announceListeners.add(typed)

          return () => announceListeners.delete(typed)
        }
        case 'tableViewportUnannounce': {
          const typed = listener as unknown as (
            signal: TableViewportUnannounceSignal,
          ) => void
          unannounceListeners.add(typed)

          return () => unannounceListeners.delete(typed)
        }
        case 'tableProgress': {
          const typed = listener as unknown as (
            signal: TableProgressSignal,
          ) => void
          progressListeners.add(typed)

          return () => progressListeners.delete(typed)
        }
        case 'tableBulkReport': {
          const typed = listener as unknown as (
            signal: TableBulkReportSignal,
          ) => void
          bulkReportListeners.add(typed)

          return () => bulkReportListeners.delete(typed)
        }
        case 'tableFacetCounts': {
          const typed = listener as unknown as (
            signal: TableFacetCountsSignal,
          ) => void
          facetCountListeners.add(typed)

          return () => facetCountListeners.delete(typed)
        }
        default: {
          const typed = listener as unknown as (
            signal: TableViewportDeltaSignal,
          ) => void
          deltaListeners.add(typed)

          return () => deltaListeners.delete(typed)
        }
      }
    },
    registerTableWindow(
      tableKey: string,
      source: TableWindowDescriptorSource,
    ): void {
      registered.set(tableKey, source)
    },
    unregisterTableWindow(tableKey: string): void {
      registered.delete(tableKey)
    },
    emitPageResponse(data: PageResponseWire): void {
      for (const listener of projectListeners) {
        listener({
          type: SIGNAL_TYPE_PAGE_RESPONSE,
          data,
        } as unknown as ProjectSignal)
      }
    },
    emitWindow(data: TableWindowSignal['data']): void {
      for (const listener of windowListeners) {
        listener({ data } as unknown as TableWindowSignal)
      }
    },
    emitWindowRefused(data: TableWindowRefusedSignal['data']): void {
      for (const listener of windowRefusedListeners) {
        listener({ data } as unknown as TableWindowRefusedSignal)
      }
    },
    emitFrozen(data: TableViewportFrozenSignal['data']): void {
      for (const listener of frozenListeners) {
        listener({ data } as unknown as TableViewportFrozenSignal)
      }
    },
    emitDelta(data: TableViewportDeltaSignal['data']): void {
      for (const listener of deltaListeners) {
        listener({ data } as unknown as TableViewportDeltaSignal)
      }
    },
    emitCount(data: TableViewportCountSignal['data']): void {
      for (const listener of countListeners) {
        listener({ data } as unknown as TableViewportCountSignal)
      }
    },
    emitAppend(data: TableViewportAppendSignal['data']): void {
      for (const listener of appendListeners) {
        listener({ data } as unknown as TableViewportAppendSignal)
      }
    },
    emitOwnCreate(data: TableViewportOwnCreateSignal['data']): void {
      for (const listener of ownCreateListeners) {
        listener({ data } as unknown as TableViewportOwnCreateSignal)
      }
    },
    emitAnnounce(data: TableViewportAnnounceSignal['data']): void {
      for (const listener of announceListeners) {
        listener({ data } as unknown as TableViewportAnnounceSignal)
      }
    },
    emitUnannounce(data: TableViewportUnannounceSignal['data']): void {
      for (const listener of unannounceListeners) {
        listener({ data } as unknown as TableViewportUnannounceSignal)
      }
    },
    emitProgress(data: TableProgressSignal['data']): void {
      for (const listener of progressListeners) {
        listener({ data } as unknown as TableProgressSignal)
      }
    },
    emitBulkReport(data: TableBulkReportSignal['data']): void {
      for (const listener of bulkReportListeners) {
        listener({ data } as unknown as TableBulkReportSignal)
      }
    },
    emitFacetCounts(data: TableFacetCountsSignal['data']): void {
      for (const listener of facetCountListeners) {
        listener({ data } as unknown as TableFacetCountsSignal)
      }
    },
  }
}

/** A controller double recording the windows, deltas, counts, appends, own creates, announcements, their withdrawals, bars and bulk reports fed to it. */
function fakeSink(): TableWindowSink & {
  windows: Array<{
    rows: readonly TableRow[]
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
    limit: number
    sort: TableSortOrder | undefined
    edges: TableWindowEdges | undefined
    order: TableWindowOrder | undefined
  }>
  filters: Readonly<Record<string, unknown>>[]
  deltas: TableViewportDelta[]
  counts: Array<{
    totalCount: number
    totalExact: boolean
    hasRowsAfter?: boolean
  }>
  appends: Array<{
    row: TableRow
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
  }>
  ownCreates: Array<{
    row: TableRow
    position: number
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
    requestId?: string | null
  }>
  announcements: Array<{
    rowKey: string
    placement: TableAnnouncePlacement
    totalCount: number
    totalExact: boolean
  }>
  unannouncements: string[]
  progress: HilosTableProgressFrame[]
  snapshots: Array<readonly HilosTableProgressFrame[]>
  bulkReports: HilosTableBulkReport[]
  facetCounts: TableFacetCountsByFilter[]
  refusals: string[]
  freezes: number[]
} {
  const windows: Array<{
    rows: readonly TableRow[]
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
    limit: number
    sort: TableSortOrder | undefined
    edges: TableWindowEdges | undefined
    order: TableWindowOrder | undefined
  }> = []
  const deltas: TableViewportDelta[] = []
  const counts: Array<{
    totalCount: number
    totalExact: boolean
    hasRowsAfter?: boolean
  }> = []
  const appends: Array<{
    row: TableRow
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
  }> = []
  const ownCreates: Array<{
    row: TableRow
    position: number
    totalCount: number
    totalExact: boolean
    firstAnchor: TableAnchor | null
    lastAnchor: TableAnchor | null
    requestId?: string | null
  }> = []
  const announcements: Array<{
    rowKey: string
    placement: TableAnnouncePlacement
    totalCount: number
    totalExact: boolean
  }> = []
  const unannouncements: string[] = []
  const filters: Readonly<Record<string, unknown>>[] = []
  const progress: HilosTableProgressFrame[] = []
  const snapshots: Array<readonly HilosTableProgressFrame[]> = []
  const bulkReports: HilosTableBulkReport[] = []
  const facetCounts: TableFacetCountsByFilter[] = []
  const refusals: string[] = []
  const freezes: number[] = []

  return {
    windows,
    filters,
    deltas,
    counts,
    appends,
    ownCreates,
    announcements,
    unannouncements,
    progress,
    snapshots,
    bulkReports,
    facetCounts,
    refusals,
    freezes,
    ingestFacetCounts(facets) {
      facetCounts.push(facets)
    },
    ingestWindow(
      rows,
      totalCount,
      totalExact,
      firstAnchor,
      lastAnchor,
      limit,
      _rowsBefore,
      _requestId,
      edges,
      order,
    ): void {
      windows.push({
        rows,
        totalCount,
        totalExact,
        firstAnchor,
        lastAnchor,
        limit,
        sort: order?.sort,
        edges,
        order,
      })
    },
    ingestSubscriptionWindow(
      rows,
      totalCount,
      totalExact,
      firstAnchor,
      lastAnchor,
      limit,
      sort,
      filter,
      bars,
      _rowsBefore,
      edges,
    ): void {
      filters.push(filter)
      snapshots.push(bars)
      windows.push({
        rows,
        totalCount,
        totalExact,
        firstAnchor,
        lastAnchor,
        limit,
        sort,
        edges,
        order: undefined,
      })
    },
    descriptor: () => null,
    ingestDelta(delta): void {
      deltas.push(delta)
    },
    ingestCount(totalCount, totalExact, hasRowsAfter): void {
      counts.push({ totalCount, totalExact, hasRowsAfter })
    },
    ingestAppend(row, totalCount, totalExact, firstAnchor, lastAnchor): void {
      appends.push({ row, totalCount, totalExact, firstAnchor, lastAnchor })
    },
    ingestOwnCreate(
      row,
      position,
      totalCount,
      totalExact,
      firstAnchor,
      lastAnchor,
      requestId,
    ): void {
      ownCreates.push({
        row,
        position,
        totalCount,
        totalExact,
        firstAnchor,
        lastAnchor,
        requestId,
      })
    },
    ingestAnnounce(rowKey, placement, totalCount, totalExact): void {
      announcements.push({ rowKey, placement, totalCount, totalExact })
    },
    ingestUnannounce(rowKey): void {
      unannouncements.push(rowKey)
    },
    ingestProgress(frame): void {
      progress.push(frame)
    },
    ingestBulkReport(report): void {
      bulkReports.push(report)
    },
    ingestRefusal(errorCode): void {
      refusals.push(errorCode)
    },
    ingestFrozen(since): void {
      freezes.push(since)
    },
  }
}

const ADDRESS = { page: 'main', tableKey: 'settings' }

function bind(
  connection: ReturnType<typeof fakeConnection>,
  scopes: ScopeManager,
  sink: TableWindowSink,
): () => void {
  return bindTableViewport(
    connection as unknown as HilosConnection,
    scopes,
    ADDRESS,
    sink,
  )
}

describe('bindTableViewport', () => {
  it('routes a window addressed to the table, normalizing rows into the page scope', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitWindow({
      page: 'main',
      tableKey: 'settings',
      rows: [{ rowKey: 'a', slots: { user: { id: 7, name: 'Ada' } } }],
      totalCount: 12,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: true,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 10 },
    })

    expect(sink.windows).toHaveLength(1)
    expect(sink.windows[0]?.totalCount).toBe(12)
    expect(sink.windows[0]?.edges).toEqual({
      hasRowsBefore: false,
      hasRowsAfter: true,
    })
    expect(sink.windows[0]?.order).toEqual({ sort: undefined })
    expect(sink.windows[0]?.rows[0]).toEqual({
      rowKey: 'a',
      slots: { user: { type: 'user', id: 7 } },
    })
    const ref = sink.windows[0]?.rows[0]?.slots['user'] as EntityRef
    expect(scopes.entitySignal(ref).get()?.fields['name']).toBe('Ada')
  })

  it('adopts the served order of a matching response and keeps the chosen order during the wait', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage(ADDRESS.page)
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendFocus: () => {},
      frame: { columns: [] },
    })
    const unbind = bind(connection, scopes, controller)
    const newest: TableWindowSignal['data']['sort'] = [
      { field: 'name', direction: 'desc' },
    ]
    const oldest = [{ field: 'name', direction: 'asc' }] as const
    const window = {
      rows: [{ rowKey: 'b', slots: {} }],
      totalCount: 2,
      totalExact: true,
      limit: 1,
      firstAnchor: { key: 'b' },
      lastAnchor: { key: 'b' },
      hasRowsBefore: false,
      hasRowsAfter: true,
    }
    connection.emitPageResponse({
      page: ADDRESS.page,
      payload: {
        windows: { [ADDRESS.tableKey]: { ...window, sort: [], filter: {} } },
      },
    })
    expect(controller.order.get()).toBeUndefined()
    controller.setSearch('renamed')
    expect(sent.at(-1)?.sort).toBeNull()
    connection.emitWindow({
      ...ADDRESS,
      ...window,
      sort: newest,
      requestId: sent.at(-1)?.requestId,
    })
    expect(controller.order.get()).toEqual(newest)

    controller.setOrder(oldest)
    const requestId = sent.at(-1)?.requestId
    const intermediate = {
      ...ADDRESS,
      ...window,
      rows: [{ rowKey: 'a', slots: {} }],
      firstAnchor: { key: 'a' },
      lastAnchor: { key: 'a' },
      hasRowsBefore: true,
      hasRowsAfter: false,
      sort: newest,
    }
    connection.emitWindow(intermediate)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    expect(controller.frame.footer.get()).toMatchObject({
      hasPreviousPage: true,
      hasNextPage: false,
    })
    expect(controller.order.get()).toEqual(oldest)
    connection.emitWindow({ ...intermediate, requestId, sort: [] })
    expect(controller.lastAppliedWindowRequestId.get()).toBe(requestId)
    expect(controller.order.get()).toBeUndefined()
    unbind()
    controller.dispose()
  })

  it.each([
    { delivery: 'the first window', needsCorrection: false },
    { delivery: 'the response to a filter correction', needsCorrection: true },
  ])('applies $delivery during registration', ({ needsCorrection }) => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage(ADDRESS.page)
    const window: TableWindowSignal['data'] = {
      ...ADDRESS,
      rows: [{ rowKey: 'a', slots: {} }],
      totalCount: 1,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 1 },
    }
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: ({ requestId }) =>
        connection.emitWindow({ ...window, requestId }),
      sendFocus: () => {},
      frame: { columns: [] },
      initialFilter: needsCorrection ? { state: 'up' } : {},
    })
    const registerTableWindow = connection.registerTableWindow
    vi.spyOn(connection, 'registerTableWindow').mockImplementation(
      (key, source) => {
        registerTableWindow(key, source)
        if (needsCorrection) {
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
        } else {
          connection.emitWindow(window)
        }
      },
    )

    const unbind = bind(connection, scopes, controller)

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    unbind()
  })

  it('routes the window that arrives inside the page answer, order and all', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          settings: {
            filter: { state: 'up', nested: { value: false } },
            rows: [{ rowKey: 'a', slots: { user: { id: 7, name: 'Ada' } } }],
            sort: [{ field: 'key', direction: 'asc' }],
            limit: 25,
            totalCount: 12,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: true,
            firstAnchor: { key: 'a' },
            lastAnchor: { key: 'a' },
          },
        },
      },
    })

    // The cold entry: no request was made and the window is here anyway, carrying the size
    // and the order the table declares on the backend (HIL-642).
    expect(sink.filters).toEqual([{ state: 'up', nested: { value: false } }])
    expect(sink.windows).toHaveLength(1)
    expect(sink.windows[0]?.limit).toBe(25)
    expect(sink.windows[0]?.sort).toEqual([{ field: 'key', direction: 'asc' }])
    expect(sink.windows[0]?.edges).toEqual({
      hasRowsBefore: false,
      hasRowsAfter: true,
    })
    const ref = sink.windows[0]?.rows[0]?.slots['user'] as EntityRef
    expect(scopes.entitySignal(ref).get()?.fields['name']).toBe('Ada')
  })

  it('routes a refusal frame to this table and leaves a neighbour on the same page alone', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const settings = fakeSink()
    const backups = fakeSink()
    bind(connection, scopes, settings)
    bindTableViewport(
      connection as unknown as HilosConnection,
      scopes,
      { page: 'main', tableKey: 'backups' },
      backups,
    )

    connection.emitWindowRefused({
      page: 'main',
      tableKey: 'settings',
      errorCode: 'internal_error',
    })

    expect(settings.refusals).toEqual(['internal_error'])
    expect(backups.refusals).toEqual([])
    expect(backups.windows).toHaveLength(0)
  })

  it('routes a page answer that refused one table and opened another', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const settings = fakeSink()
    const backups = fakeSink()
    bind(connection, scopes, settings)
    bindTableViewport(
      connection as unknown as HilosConnection,
      scopes,
      { page: 'main', tableKey: 'backups' },
      backups,
    )

    connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          backups: {
            filter: {},
            rows: [{ rowKey: 'b1', slots: {} }],
            sort: [],
            limit: 10,
            totalCount: 1,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: { id: 1 },
            lastAnchor: { id: 1 },
          },
        },
        refusedWindows: {
          settings: { errorCode: 'internal_error' },
        },
      },
    })

    expect(settings.refusals).toEqual(['internal_error'])
    expect(settings.windows).toHaveLength(0)
    expect(backups.windows).toHaveLength(1)
    expect(backups.windows[0]?.rows[0]?.rowKey).toBe('b1')
    expect(backups.refusals).toEqual([])
  })

  it('routes a freeze to this table alone and leaves a neighbour on the same page live', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const settings = fakeSink()
    const backups = fakeSink()
    bind(connection, scopes, settings)
    bindTableViewport(
      connection as unknown as HilosConnection,
      scopes,
      { page: 'main', tableKey: 'backups' },
      backups,
    )

    connection.emitFrozen({
      page: 'main',
      tableKey: 'settings',
      since: 1790000000123,
    })

    expect(settings.freezes).toEqual([1790000000123])
    expect(backups.freezes).toEqual([])
  })

  it('drops a freeze addressed to another page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitFrozen({ page: 'other', tableKey: 'settings', since: 1 })

    expect(sink.freezes).toHaveLength(0)
  })

  it('drops a freeze once the page scope is no longer the table page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)
    scopes.openPage('profile')

    connection.emitFrozen({ page: 'main', tableKey: 'settings', since: 1 })

    expect(sink.freezes).toHaveLength(0)
  })

  it('drops a refusal addressed to another page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitWindowRefused({
      page: 'other',
      tableKey: 'settings',
      errorCode: 'table_not_served',
    })

    expect(sink.refusals).toHaveLength(0)
  })

  it('drops a refusal once the page scope is no longer the table page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)
    scopes.openPage('profile')

    connection.emitWindowRefused({
      page: 'main',
      tableKey: 'settings',
      errorCode: 'internal_error',
    })

    expect(sink.refusals).toHaveLength(0)
  })

  it('drops a page answer that carries no window for this table', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitPageResponse({ page: 'main', payload: { data: {} } })
    connection.emitPageResponse({
      page: 'other',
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
    })

    expect(sink.windows).toEqual([])
  })

  it('registers this table with the connection and drops it on unbind', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()

    const unbind = bind(connection, scopes, sink)

    // What the next page subscribe reports: the tab is the only side that still remembers
    // its windows once the socket has died under it.
    expect(connection.registered.get('settings')).toBe(sink)

    unbind()
    expect(connection.registered.has('settings')).toBe(false)
  })

  it('routes a row_updated delta to the sink', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
    })

    // A delta without the backend's `own` marker keeps the pending gate.
    expect(sink.deltas[0]).toEqual({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      own: false,
    })
  })

  it('routes a row_moved delta with the slot the server named', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      position: 3,
    })

    expect(sink.deltas[0]).toEqual({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      position: 3,
      own: false,
    })
  })

  it('reads a row_moved delta with no slot as a move with none', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
    })

    // The table could not name a place, and the absence travels as absence: a zero
    // here would move the row to the top of the window on Apply.
    expect(sink.deltas[0]).toEqual({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      position: undefined,
      own: false,
    })
  })

  it('carries the backend own marker through to the sink', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      own: true,
    })

    expect(sink.deltas[0]).toEqual({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { value: 'x' } },
      own: true,
    })
  })

  it('drops a live marker a stale backend still sends', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      live: true,
    })

    // The door a `live` delta used to open is gone with the row it was cut for (HIL-820),
    // and the key travels no further than the parse: a removal is gated like any other.
    expect(sink.deltas[0]).toEqual({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: false,
    })
  })

  it('narrows removal reasons and keeps the legacy fallback', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    for (const [rowKey, reason] of [
      ['moved', 'moved_out'],
      ['left', 'left_set'],
      ['missing', undefined],
      ['future', 'future_reason'],
    ] as const) {
      connection.emitDelta({
        page: 'main',
        tableKey: 'settings',
        kind: 'row_removed',
        rowKey,
        reason,
      })
    }

    expect(sink.deltas).toMatchObject([
      { reason: 'moved_out' },
      { reason: 'left_set' },
      { reason: 'deleted' },
      { reason: 'deleted' },
    ])
  })

  it('carries the body a removal brings the tab holding the row in focus', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      row: { rowKey: 'a', slots: { value: 'x' } },
    })

    // The row rides a removal for one receiver only — the tab holding it in focus for an open
    // dialog — and is normalized the way a row of any other kind is (HIL-1050).
    expect(sink.deltas[0]).toEqual({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      row: { rowKey: 'a', slots: { value: 'x' } },
      own: false,
    })
  })

  it('reduces a freshness delta to its row key and list', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['connections'],
    })

    expect(sink.deltas[0]).toEqual({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['connections'],
    })
  })

  it('reads a freshness delta with no list as the empty one', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitDelta({
      page: 'main',
      tableKey: 'settings',
      kind: 'row_stale',
      rowKey: 'a',
    })

    expect(sink.deltas[0]).toEqual({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: [],
    })
  })

  it('drops a window addressed to another table', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitWindow({
      page: 'main',
      tableKey: 'other',
      rows: [],
      totalCount: 0,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 10 },
    })

    expect(sink.windows).toHaveLength(0)
  })

  it('drops a window addressed to another page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitWindow({
      page: 'other',
      tableKey: 'settings',
      rows: [],
      totalCount: 0,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 10 },
    })

    expect(sink.windows).toHaveLength(0)
  })

  it('drops a window once the page scope is no longer the table page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)
    // Navigate away: the current page scope is now 'profile'.
    scopes.openPage('profile')

    connection.emitWindow({
      page: 'main',
      tableKey: 'settings',
      rows: [],
      totalCount: 0,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 10 },
    })

    expect(sink.windows).toHaveLength(0)
  })

  it('stops routing after unbind', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    const unbind = bind(connection, scopes, sink)

    unbind()
    connection.emitWindow({
      page: 'main',
      tableKey: 'settings',
      rows: [],
      totalCount: 0,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { id: 1 },
      lastAnchor: { id: 10 },
    })
    connection.emitWindowRefused({
      page: 'main',
      tableKey: 'settings',
      errorCode: 'internal_error',
    })
    connection.emitFrozen({ page: 'main', tableKey: 'settings', since: 1 })
    connection.emitCount({
      page: 'main',
      tableKey: 'settings',
      totalCount: 5,
      totalExact: true,
      pageCount: 1,
    })
    connection.emitAppend({
      page: 'main',
      tableKey: 'settings',
      row: { rowKey: 'a', slots: {} },
      totalCount: 1,
      totalExact: true,
      pageCount: 1,
      firstAnchor: null,
      lastAnchor: null,
    })

    expect(sink.windows).toHaveLength(0)
    expect(sink.deltas).toHaveLength(0)
    expect(sink.counts).toHaveLength(0)
    expect(sink.appends).toHaveLength(0)
    expect(sink.refusals).toHaveLength(0)
    expect(sink.freezes).toHaveLength(0)
  })

  it('routes a count addressed to the table', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitCount({
      page: 'main',
      tableKey: 'settings',
      totalCount: 9,
      totalExact: true,
      pageCount: 1,
    })

    expect(sink.counts).toEqual([{ totalCount: 9, totalExact: true }])
  })

  it.each([true, false])(
    'routes the server edge answer %s with the count',
    (hasRowsAfter) => {
      const connection = fakeConnection()
      const scopes = new ScopeManager()
      scopes.openPage('main')
      const sink = fakeSink()
      bind(connection, scopes, sink)

      connection.emitCount({
        page: 'main',
        tableKey: 'settings',
        totalCount: 20,
        totalExact: true,
        pageCount: 2,
        hasRowsAfter,
      })

      expect(sink.counts).toEqual([
        { totalCount: 20, totalExact: true, hasRowsAfter },
      ])
    },
  )

  it('routes the counts beside the filter options addressed to the table, dropping other tables', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)
    const facets = {
      channel: {
        any: { count: 500, exact: false },
        options: { email: { count: 412, exact: true } },
      },
    }

    connection.emitFacetCounts({ page: 'main', tableKey: 'other', facets })
    connection.emitFacetCounts({
      page: 'elsewhere',
      tableKey: 'settings',
      facets,
    })
    connection.emitFacetCounts({ page: 'main', tableKey: 'settings', facets })

    expect(sink.facetCounts).toEqual([facets])
  })

  it('routes an announcement addressed to the table, dropping other tables', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitAnnounce({
      page: 'main',
      tableKey: 'other',
      rowKey: 'x',
      placement: 'above',
      totalCount: 9,
      totalExact: true,
      pageCount: 1,
    })
    connection.emitAnnounce({
      page: 'main',
      tableKey: 'settings',
      rowKey: 'x',
      placement: 'above',
      totalCount: 9,
      totalExact: true,
      pageCount: 1,
    })

    expect(sink.announcements).toEqual([
      { rowKey: 'x', placement: 'above', totalCount: 9, totalExact: true },
    ])
  })

  it('routes a bar addressed to the table, dropping the ones that are not', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitProgress({
      page: 'main',
      tableKey: 'other',
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    connection.emitProgress({
      page: 'other',
      tableKey: 'settings',
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    connection.emitProgress({
      page: 'main',
      tableKey: 'settings',
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
      detail: { title: 'Nightly' },
    })

    expect(sink.progress).toEqual([
      {
        scope: 'table',
        progressKey: 'nightly',
        current: 34,
        total: 120,
        ended: undefined,
        detail: { title: 'Nightly' },
      },
    ])
  })

  it('routes a bulk report addressed to the table, dropping the ones that are not', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitBulkReport({
      page: 'main',
      tableKey: 'other',
      progressKey: 'bulk-1',
      touched: 3,
      untouched: [],
    })
    connection.emitBulkReport({
      page: 'other',
      tableKey: 'settings',
      progressKey: 'bulk-1',
      touched: 3,
      untouched: [],
    })
    connection.emitBulkReport({
      page: 'main',
      tableKey: 'settings',
      progressKey: 'bulk-1',
      touched: 39,
      untouched: [{ rowKey: 'r7', reason: 'It was already gone' }],
      untouchedOmitted: 4,
    })

    expect(sink.bulkReports).toEqual([
      {
        progressKey: 'bulk-1',
        touched: 39,
        untouched: [{ rowKey: 'r7', reason: 'It was already gone' }],
        untouchedOmitted: 4,
      },
    ])
  })

  it('reads a bulk report with no count of omitted names as none omitted', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitBulkReport({
      page: 'main',
      tableKey: 'settings',
      progressKey: 'bulk-2',
      touched: 40,
      untouched: [],
    })

    expect(sink.bulkReports[0]?.untouchedOmitted).toBe(0)
  })

  it('drops a row bar that names no row, and ignores a row key on the other two', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    // A row bar with no row lies about what it is tied to and has nowhere to be drawn; a
    // row key beside a table bar is simply not read. The wire schema catches neither: every
    // schema of the protocol is loose, so a key it does not name is legal there.
    connection.emitProgress({
      page: 'main',
      tableKey: 'settings',
      scope: 'row',
      progressKey: 'backup-17',
      current: 3,
      total: 11,
    })
    connection.emitProgress({
      page: 'main',
      tableKey: 'settings',
      scope: 'bulk',
      progressKey: 'delete-40',
      rowKey: 'a',
      current: 12,
      total: 40,
    })

    expect(sink.progress).toEqual([
      {
        scope: 'bulk',
        progressKey: 'delete-40',
        current: 12,
        total: 40,
        ended: undefined,
        detail: undefined,
      },
    ])
  })

  it('carries the work running on the table in with the page answer', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          settings: {
            filter: {},
            rows: [],
            sort: [],
            limit: 25,
            totalCount: 0,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: null,
            lastAnchor: null,
            progress: [
              {
                scope: 'row',
                progressKey: 'backup-17',
                rowKey: 'a',
                current: 3,
                total: 11,
              },
              { scope: 'row', progressKey: 'orphan', current: 1 },
            ],
          },
        },
      },
    })

    // The snapshot road and the live road are read by one rule: the row bar with no row is
    // dropped here too, rather than reaching the controller in a shape it cannot place.
    expect(sink.snapshots).toEqual([
      [
        {
          scope: 'row',
          progressKey: 'backup-17',
          rowKey: 'a',
          current: 3,
          total: 11,
          ended: undefined,
          detail: undefined,
        },
      ],
    ])
  })

  it('reads a page answer with no work on the table as an empty snapshot', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          settings: {
            filter: {},
            rows: [],
            sort: [],
            limit: 25,
            totalCount: 0,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: null,
            lastAnchor: null,
          },
        },
      },
    })

    // An absent key is the server saying nothing is running, which is what takes down a bar
    // left standing by a socket that broke mid-run.
    expect(sink.snapshots).toEqual([[]])
  })

  it('drops an announcement addressed to another page', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitAnnounce({
      page: 'other',
      tableKey: 'settings',
      rowKey: 'x',
      placement: 'inside',
      totalCount: 9,
      totalExact: true,
      pageCount: 1,
    })

    expect(sink.announcements).toEqual([])
  })

  it('stops routing announcements after unbind', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    const unbind = bind(connection, scopes, sink)

    unbind()
    connection.emitAnnounce({
      page: 'main',
      tableKey: 'settings',
      rowKey: 'x',
      placement: 'above',
      totalCount: 9,
      totalExact: true,
      pageCount: 1,
    })

    expect(sink.announcements).toEqual([])
  })

  it('routes a withdrawal addressed to the table, dropping other tables and pages', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitUnannounce({ page: 'main', tableKey: 'other', rowKey: 'x' })
    connection.emitUnannounce({
      page: 'other',
      tableKey: 'settings',
      rowKey: 'y',
    })
    connection.emitUnannounce({
      page: 'main',
      tableKey: 'settings',
      rowKey: 'z',
    })

    expect(sink.unannouncements).toEqual(['z'])
  })

  it('stops routing withdrawals after unbind', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    const unbind = bind(connection, scopes, sink)

    unbind()
    connection.emitUnannounce({
      page: 'main',
      tableKey: 'settings',
      rowKey: 'x',
    })

    expect(sink.unannouncements).toEqual([])
  })

  it('routes an own create addressed to the table, normalizing the row', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitOwnCreate({
      page: 'main',
      tableKey: 'settings',
      row: { rowKey: 'a', slots: { user: { id: 7, name: 'Ada' } } },
      position: 2,
      totalCount: 13,
      totalExact: true,
      pageCount: 2,
      firstAnchor: { key: 'alpha' },
      lastAnchor: { key: 'gamma' },
      requestId: 'req-1',
    })

    expect(sink.ownCreates).toHaveLength(1)
    expect(sink.ownCreates[0]?.position).toBe(2)
    expect(sink.ownCreates[0]?.totalCount).toBe(13)
    expect(sink.ownCreates[0]?.requestId).toBe('req-1')
    expect(sink.ownCreates[0]?.firstAnchor).toEqual({ key: 'alpha' })
    expect(sink.ownCreates[0]?.lastAnchor).toEqual({ key: 'gamma' })
    expect(sink.ownCreates[0]?.row).toEqual({
      rowKey: 'a',
      slots: { user: { type: 'user', id: 7 } },
    })
  })

  it('drops an own create addressed to another table', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitOwnCreate({
      page: 'main',
      tableKey: 'other',
      row: { rowKey: 'a', slots: {} },
      position: 0,
      totalCount: 1,
      totalExact: true,
      pageCount: 1,
      firstAnchor: null,
      lastAnchor: null,
      requestId: null,
    })

    expect(sink.ownCreates).toHaveLength(0)
  })

  it('routes an append addressed to the table, normalizing the row', () => {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    scopes.openPage('main')
    const sink = fakeSink()
    bind(connection, scopes, sink)

    connection.emitAppend({
      page: 'main',
      tableKey: 'settings',
      row: { rowKey: 'a', slots: { user: { id: 7, name: 'Ada' } } },
      totalCount: 13,
      totalExact: true,
      pageCount: 2,
      firstAnchor: { key: 'alpha' },
      lastAnchor: { key: 'beta' },
    })

    expect(sink.appends).toHaveLength(1)
    expect(sink.appends[0]?.totalCount).toBe(13)
    expect(sink.appends[0]?.firstAnchor).toEqual({ key: 'alpha' })
    expect(sink.appends[0]?.lastAnchor).toEqual({ key: 'beta' })
    expect(sink.appends[0]?.row).toEqual({
      rowKey: 'a',
      slots: { user: { type: 'user', id: 7 } },
    })
  })
})

// Synthetic extents model a synchronous destructive renderer; no browser geometry is claimed.
describe('bindTableViewport presentation ingress', () => {
  function fixture() {
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    const scope = scopes.openPage('main')
    const ref = { type: 'user', id: 7 }
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendFocus: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [
        normalizeTableRow(scope, {
          rowKey: 'a',
          slots: { user: { id: 7, name: 'old' } },
        }),
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
      2,
      undefined,
      {},
      [],
    )
    let oldExtent = 88.25
    const capture = vi.fn((request: TableGeometryCaptureRequest) => ({
      records: request.records.map((measurement) => ({
        measurement,
        extent:
          measurement.layout.projection === 'wide'
            ? { main: oldExtent, work: 0, detail: 0, gap: 0, total: oldExtent }
            : null,
        workGap: 0,
      })),
      tracks: {
        layout: request.layout,
        tracks: { columnKeys: ['name'], widths: [123.5], tableWidth: 123.5 },
      },
    }))
    const registration = controller.geometry.register(capture)
    const unbind = bind(connection, scopes, controller)
    const writes: string[] = []
    const stop = subscribeSignal(scope.entities.signal(ref), () => {
      expect(capture).toHaveBeenCalledTimes(1)
      expect(registration.tracks()?.tableWidth).toBe(123.5)
      writes.push('store')
      oldExtent = 0
    })
    return {
      connection,
      scopes,
      scope,
      controller,
      registration,
      capture,
      unbind,
      stop,
      writes,
      sent,
    }
  }

  it('drops old and unknown replies before destructive entity subscribers, capture or controller writes', () => {
    const f = fixture()
    f.controller.setSearch('old')
    const old = f.sent.at(-1)?.requestId
    f.controller.setSearch('current')
    const current = f.sent.at(-1)?.requestId
    f.controller.focusRow('a')
    f.controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: {} },
      position: 1,
    })
    f.capture.mockClear()
    const occurrence = f.controller.rows.get()[0]?.occurrence
    const pending = f.controller.pendingCount.get()
    const frame = {
      ...ADDRESS,
      rows: [{ rowKey: 'a', slots: { user: { id: 7, name: 'new' } } }],
      totalCount: 1,
      totalExact: true,
      limit: 2,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: null,
      lastAnchor: null,
    }
    for (const requestId of [old, 'unknown']) {
      f.connection.emitWindow({ ...frame, requestId })
      f.connection.emitWindowRefused({
        ...ADDRESS,
        errorCode: 'internal_error',
        requestId,
      })
    }
    expect(f.writes).toEqual([])
    expect(f.capture).not.toHaveBeenCalled()
    expect(
      f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
    ).toBe('old')
    expect(f.controller.rows.get()[0]?.occurrence).toBe(occurrence)
    expect(f.controller.pendingCount.get()).toBe(pending)
    expect(f.controller.focusedRow.get()?.rowKey).toBe('a')
    f.connection.emitPageResponse({
      page: 'main',
      payload: { data: { label: 'live' } },
    })
    expect(f.controller.acceptsWindowResponse(current)).toBe(true)
    expect(f.controller.rows.get()[0]?.occurrence).toBe(occurrence)
    f.connection.emitWindow({ ...frame, requestId: current })
    expect(f.writes).toEqual(['store'])
    expect(f.capture).toHaveBeenCalledTimes(1)
    expect(f.controller.lastAppliedWindowRequestId.get()).toBe(current)
    f.stop()
    f.unbind()
    f.controller.dispose()
  })

  it('cancels a tracked ask on scope replacement and accepts a fresh untracked subscription without an extra ask', () => {
    const f = fixture()
    f.controller.refresh()
    const old = f.sent.at(-1)?.requestId
    f.scopes.openPage('main')
    expect(f.controller.acceptsWindowResponse(old)).toBe(false)
    f.connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          settings: {
            filter: {},
            rows: [{ rowKey: 'restored', slots: {} }],
            totalCount: 1,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            limit: 2,
            sort: [],
            firstAnchor: null,
            lastAnchor: null,
          },
        },
      },
    })
    expect(f.controller.rows.get().map((row) => row.rowKey)).toEqual([
      'restored',
    ])
    expect(f.controller.frame.body.get()).toBe('rows')
    expect(f.controller.lastAppliedWindowRequestId.get()).toBeNull()
    expect(f.sent).toHaveLength(1)
    f.connection.emitWindowRefused({
      ...ADDRESS,
      errorCode: 'internal_error',
      requestId: old,
    })
    expect(f.controller.frame.refusal.get()).toBeNull()
    f.stop()
    f.unbind()
    f.controller.dispose()
  })

  it.each([
    'window',
    'page',
    'row_updated',
    'row_moved',
    'row_removed',
    'append',
    'own-create',
  ] as const)(
    'captures old numbers before normalization and sink publication for %s',
    (kind) => {
      const f = fixture()
      const row = {
        rowKey: kind === 'own-create' || kind === 'append' ? 'c' : 'a',
        slots: { user: { id: 7, name: 'new' } },
      }
      const counts = {
        totalCount: 3,
        totalExact: true,
        firstAnchor: null,
        lastAnchor: null,
      }
      const stopRows = subscribeSignal(f.controller.rows, (rows) => {
        if (kind === 'row_removed' && rows[0]?.placeholder) {
          expect(f.registration.record('a', 'wide')?.retained).toBe(88.25)
        }
      })
      switch (kind) {
        case 'window':
          f.connection.emitWindow({
            ...ADDRESS,
            ...counts,
            rows: [row],
            limit: 2,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: [],
          })
          break
        case 'page':
          f.connection.emitPageResponse({
            page: 'main',
            payload: {
              windows: {
                settings: {
                  ...counts,
                  rows: [row],
                  limit: 2,
                  hasRowsBefore: false,
                  hasRowsAfter: true,
                  sort: [],
                  filter: {},
                },
              },
            },
          })
          break
        case 'append':
          f.connection.emitAppend({ ...ADDRESS, ...counts, row })
          break
        case 'own-create':
          f.connection.emitOwnCreate({
            ...ADDRESS,
            ...counts,
            row,
            position: 0,
          })
          break
        default:
          f.connection.emitDelta({
            ...ADDRESS,
            kind,
            rowKey: 'a',
            row,
            position: 1,
            own: true,
            reason: 'deleted',
          })
      }
      expect(f.writes).toEqual(['store'])
      expect(
        f.scope.entities.signal({ type: 'user', id: 7 }).get()?.fields['name'],
      ).toBe('new')
      expect(f.capture).toHaveBeenCalledTimes(1)
      const expectedKeys =
        kind === 'window' || kind === 'page' || kind === 'own-create'
          ? ['a', 'a', 'a', 'b', 'b', 'b']
          : kind === 'append'
            ? []
            : ['a', 'a', 'a']
      expect(
        f.capture.mock.calls[0]?.[0].records.map(
          (ticket) => ticket.record.rowKey,
        ),
      ).toEqual(expectedKeys)
      if (kind === 'own-create') {
        expect(f.controller.rows.get().map((entry) => entry.rowKey)).toEqual([
          'c',
          'a',
        ])
      }
      stopRows()
      f.stop()
      f.unbind()
      f.registration.dispose()
      f.controller.dispose()
    },
  )

  it('does not prepare or write rejected addresses, stale/missing scopes or malformed deltas', () => {
    const f = fixture()
    const row = { rowKey: 'a', slots: { user: { id: 7, name: 'rejected' } } }
    const frame = { ...ADDRESS, kind: 'row_updated', rowKey: 'a', row }
    const ticket = f.registration.measurement('a', 'wide')
    f.connection.emitDelta({ ...frame, page: 'elsewhere' })
    f.connection.emitDelta({ ...frame, tableKey: 'other' })
    f.connection.emitDelta({ ...frame, row: undefined })
    f.connection.emitDelta({ ...frame, rowKey: undefined })
    f.connection.emitDelta({ ...frame, kind: 'unknown' })
    f.connection.emitPageResponse({ page: 'main', payload: {} })
    f.connection.emitPageResponse({
      page: 'other',
      payload: {
        refusedWindows: { settings: { errorCode: 'internal_error' } },
      },
    })
    expect(f.capture).not.toHaveBeenCalled()
    f.scopes.openPage('other')
    // S6 publishes a reset even without expanded intent, invalidating mounted
    // text callbacks. That lifecycle boundary captures the still-connected DOM.
    expect(f.capture).toHaveBeenCalledTimes(1)
    f.connection.emitDelta(frame)
    f.connection.emitPageResponse({
      page: 'main',
      payload: {
        windows: {
          settings: {
            filter: {},
            rows: [row],
            sort: [],
            limit: 2,
            totalCount: 1,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: null,
            lastAnchor: null,
          },
        },
      },
    })
    expect(f.capture).toHaveBeenCalledTimes(1)
    f.scopes.dropPage()
    expect(f.capture).toHaveBeenCalledTimes(2)
    f.connection.emitDelta(frame)
    expect(f.capture).toHaveBeenCalledTimes(2)
    expect(
      f.capture.mock.calls.map(([request]) =>
        request.records.map(({ record, layout }) => [
          record.rowKey,
          layout.projection,
        ]),
      ),
    ).toEqual([
      [
        ['a', 'wide'],
        ['a', 'card'],
        ['a', 'tiles'],
        ['b', 'wide'],
        ['b', 'card'],
        ['b', 'tiles'],
      ],
      [
        ['a', 'wide'],
        ['a', 'card'],
        ['a', 'tiles'],
        ['b', 'wide'],
        ['b', 'card'],
        ['b', 'tiles'],
      ],
    ])
    expect(f.writes).toEqual([])
    expect(f.registration.measurement('a', 'wide')).toEqual(ticket)
    f.stop()
    f.unbind()
    f.controller.dispose()
  })

  it('unregisters on unbind and captures only the remounted sink', () => {
    const f = fixture()
    f.unbind()
    expect(f.connection.registered.size).toBe(0)
    expect(f.capture).toHaveBeenCalledTimes(1)
    expect(
      f.capture.mock.calls[0]![0].records.map(({ record, layout }) => [
        record.rowKey,
        layout.projection,
      ]),
    ).toEqual([
      ['a', 'wide'],
      ['a', 'card'],
      ['a', 'tiles'],
      ['b', 'wide'],
      ['b', 'card'],
      ['b', 'tiles'],
    ])
    f.capture.mockClear()
    const frame = {
      ...ADDRESS,
      kind: 'row_removed',
      rowKey: 'a',
      own: true,
      reason: 'deleted',
    }
    f.connection.emitDelta(frame)
    expect(f.capture).not.toHaveBeenCalled()
    const unbind = bind(f.connection, f.scopes, f.controller)
    expect(f.connection.registered.get('settings')).toBe(f.controller)
    f.connection.emitDelta(frame)
    expect(f.capture).toHaveBeenCalledTimes(1)
    expect(f.registration.record('a', 'wide')?.retained).toBe(88.25)
    f.stop()
    unbind()
    f.controller.dispose()
  })
})
