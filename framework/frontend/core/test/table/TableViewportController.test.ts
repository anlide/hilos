import { afterEach, describe, expect, it, vi } from 'vitest'
import { type ActionHandle } from '../../src/connection/actionLifecycle.js'
import {
  type TableAnchor,
  type TableViewportDescriptor,
} from '../../src/connection/HilosConnection.js'
import { type TableRow } from '../../src/state/TableRowsStore.js'
import { type HilosTableBulkAccepted } from '../../src/table/tableBulk.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumn,
} from '../../src/table/hilosTableColumn.js'
import { type HilosTableBulkAction } from '../../src/table/tableFrame.js'
import { type HilosTableProgressFrame } from '../../src/table/tableProgress.js'
import { createSignal, subscribeSignal } from '../../src/state/signal.js'
import {
  type TableWindowEdges,
  type TableSortOrder,
  TableViewportController,
} from '../../src/table/TableViewportController.js'
import { HILOS_TABLE_OPENING_ORDER_KEY } from '../../src/table/tableSortOrder.js'
import { type TableGeometryCaptureRequest } from '../../src/table/tableViewportGeometry.js'
import {
  applyTableWindow,
  correctTableWindow,
  matchesRetainedWindow,
} from '../../src/table/tableWindowApplication.js'
import { ingest } from '../../src/state/normalizer.js'
import {
  deliveryCases,
  deliveryViewportSeed,
  ingestDeliveryFrames,
  probeDeliveryScope,
} from '../state/fixtures/deliveryCoalescing.js'

function makeController(
  pageSize = 10,
  initialOrder?: TableSortOrder,
  withFocus = false,
) {
  const sent: TableViewportDescriptor[] = []
  const controller = new TableViewportController<TableRow>({
    resolve: (row) => row,
    sendViewport: (descriptor) => sent.push(descriptor),
    ...(withFocus ? { sendFocus: () => {} } : {}),
    frame: { columns: [] },
  })

  // Deliver a window the way the page's own answer does — which is also the only frame that
  // says what size and what order the table was opened at, since HIL-642 moved both onto the
  // backend's declaration. The controller holds no opinion about either until one arrives.
  const open = (
    rows: readonly TableRow[] = [],
    totalCount = 0,
    totalExact = true,
    firstAnchor: TableAnchor | null = null,
    lastAnchor: TableAnchor | null = null,
    progress: readonly HilosTableProgressFrame[] = [],
    edges: TableWindowEdges = { hasRowsBefore: false, hasRowsAfter: false },
  ): void =>
    controller.ingestSubscriptionWindow(
      rows,
      totalCount,
      totalExact,
      firstAnchor,
      lastAnchor,
      pageSize,
      initialOrder,
      {},
      progress,
      null,
      edges,
    )

  return { controller, sent, open }
}

describe('TableViewportController', () => {
  it('correlates actual sends, guards direct ingress and publishes completion after the accepted update', () => {
    vi.useFakeTimers()
    const { controller, sent, open } = makeController(10, undefined, true)
    open([{ rowKey: 'a', slots: {} }], 1)
    const revision = controller.appliedWindowRevision.get()
    controller.setSearch('first')
    const old = sent.at(-1)?.requestId
    controller.setSearch('latest')
    const latest = sent.at(-1)?.requestId
    expect(old).toEqual(expect.any(String))
    expect(latest).toEqual(expect.any(String))
    expect(latest).not.toBe(old)
    expect(controller.descriptor()).not.toHaveProperty('requestId')
    controller.focusRow('a')
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'first change' } },
      position: 1,
    })
    const occurrence = controller.rows.get()[0]?.occurrence
    const pending = controller.pendingCount.get()
    vi.advanceTimersByTime(400)
    controller.ingestWindow([], 0, true, null, null, 10, null, old)
    controller.ingestRefusal('internal_error', old)
    controller.ingestRefusal('internal_error', 'unknown')
    expect(controller.appliedWindowRevision.get()).toBe(revision)
    expect(controller.rows.get()[0]?.occurrence).toBe(occurrence)
    expect(controller.pendingCount.get()).toBe(pending)
    expect(controller.focusedRow.get()?.rowKey).toBe('a')
    expect(controller.frame.body.get()).toBe('loading')
    expect(controller.frame.refusal.get()).toBeNull()
    const windows: Array<[string | undefined, number]> = []
    const stopRows = subscribeSignal(controller.rows, (rows) =>
      windows.push([rows[0]?.rowKey, controller.pendingCount.get()]),
    )
    controller.ingestWindow(
      [{ rowKey: 'untracked', slots: {} }],
      1,
      true,
      null,
      null,
      10,
    )
    expect(controller.appliedWindowRevision.get()).toBe(revision + 1)
    expect(windows.find(([key]) => key === 'untracked')).toEqual([
      'untracked',
      0,
    ])
    expect(controller.rows.get()[0]?.rowKey).toBe('untracked')
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'untracked',
      row: { rowKey: 'untracked', slots: { name: 'late change' } },
      position: 0,
    })
    windows.length = 0
    expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
    expect(controller.frame.body.get()).toBe('loading')
    const completed: string[] = []
    const stop = subscribeSignal(
      controller.lastAppliedWindowRequestId,
      (id) => {
        if (id !== null) {
          completed.push(id)
          expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
            'accepted',
          ])
          expect(controller.frame.body.get()).toBe('rows')
        }
      },
    )
    controller.ingestWindow(
      [{ rowKey: 'accepted', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      0,
      latest,
    )
    expect(controller.appliedWindowRevision.get()).toBe(revision + 2)
    expect(completed).toEqual([latest])
    expect(windows.find(([key]) => key === 'accepted')).toEqual(['accepted', 0])
    for (const [key, count] of windows) {
      expect(count).toBe(key === 'untracked' ? 1 : 0)
    }
    stopRows()
    controller.ingestWindow([], 0, true, null, null, 10, 0, latest)
    expect(controller.appliedWindowRevision.get()).toBe(revision + 2)
    expect(controller.rows.get()[0]?.rowKey).toBe('accepted')
    stop()
    controller.dispose()
  })

  it('keeps waiting for a viewport requested while the previous window is applied', () => {
    vi.useFakeTimers()
    const { controller, sent, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    const revision = controller.appliedWindowRevision.get()
    controller.refresh()
    // The measuring view hears of the new rows after they are published and before
    // the window's request is completed, outside the table's own notification.
    const { revision: measured } = controller.geometry.register(() => ({
      records: [],
    }))
    let asked = false
    const stop = subscribeSignal(measured, () => {
      if (asked || controller.rows.get()[0]?.rowKey !== 'b') return
      asked = true
      controller.refresh()
    })

    controller.ingestWindow(
      [{ rowKey: 'b', slots: {} }],
      3,
      true,
      null,
      null,
      10,
      0,
      sent[0]!.requestId,
    )
    stop()

    const next = sent[1]!.requestId
    expect(controller.acceptsWindowResponse(next)).toBe(true)
    expect(controller.hasPendingWindowRequest).toBe(true)
    expect(controller.appliedWindowRevision.get()).toBe(revision + 1)
    expect(controller.frame.footer.get().totalCount).toBe(3)
    vi.runOnlyPendingTimers()
    expect(controller.frame.body.get()).toBe('loading')
    controller.ingestWindow([], 0, true, null, null, 10, 0, next)
    expect(controller.hasPendingWindowRequest).toBe(false)
    expect(controller.lastAppliedWindowRequestId.get()).toBe(next)
    controller.dispose()
  })

  describe('inputs called from its own notification', () => {
    type Controller = TableViewportController<TableRow>
    type PublicMethod = {
      [Key in keyof Controller]: Controller[Key] extends (
        ...args: never[]
      ) => unknown
        ? Key
        : never
    }[keyof Controller]
    /** Reads, and the frame around the work of its caller: these carry no check. */
    type UncheckedMethod =
      | 'acceptsWindowResponse'
      | 'descriptor'
      | 'isTextRecordCurrent'
      | 'retainWindow'
      | 'withPresentationUpdate'
      | typeof matchesRetainedWindow

    const REPORT = {
      progressKey: 'finished',
      touched: 1,
      untouched: [],
      untouchedOmitted: 0,
    }
    const row = (rowKey: string, slots = {}): TableRow => ({ rowKey, slots })
    const refusal = (input: string) =>
      `${input} is refused: it was called from inside this table's own notification`

    /** A table on which every input has something to change. */
    function busyTable(opened = true) {
      const sent: TableViewportDescriptor[] = []
      const run = vi.fn((): ActionHandle<HilosTableBulkAccepted> => ({
        requestId: 'remove-request',
        loading: createSignal(false),
        done: Promise.resolve({}),
      }))
      const bulk: HilosTableBulkAction = {
        key: 'remove',
        label: 'Remove',
        refusalTitle: "Couldn't remove",
        run,
      }
      const controller: Controller = new TableViewportController<TableRow>({
        resolve: (raw) => raw,
        sendViewport: (descriptor) => sent.push(descriptor),
        sendFocus: () => {},
        frame: {
          columns: [
            { key: 'picture', label: 'Picture' },
            {
              key: 'name',
              label: 'Name',
              sortable: true,
              heightContent: 'text',
            },
          ],
          rowHeight: { mode: 'lines', count: 3 },
          views: {
            tableKey: 'items',
            order: ['table', 'tiles'],
            imageColumn: 'picture',
          },
          filters: [
            {
              key: 'kind',
              kind: 'select',
              label: 'Kind',
              options: () => [{ value: 'full', label: 'Full' }],
            },
          ],
          bulkActions: [bulk],
        },
      })
      const geometry = controller.geometry.register(() => ({ records: [] }))
      if (opened) {
        controller.ingestSubscriptionWindow(
          [row('a'), row('b')],
          30,
          true,
          { id: 1 },
          { id: 2 },
          2,
          undefined,
          {},
          [],
          null,
          { hasRowsBefore: true, hasRowsAfter: true },
        )
      }

      return {
        controller,
        sent,
        bulk,
        record: () => geometry.measurement('a', 'wide')!.record,
        state: () => ({
          rows: controller.rows.get(),
          view: controller.frame.view.get(),
          footer: controller.frame.footer.get(),
          body: controller.frame.body.get(),
          filters: controller.frame.filters.get(),
          descriptor: controller.descriptor(),
          marked: controller.selection.target.get(),
          expandedText: controller.expandedText.get(),
          focused: controller.focusedRow.get(),
          announced: controller.announced.get(),
          progress: controller.progress.table.get(),
          report: controller.bulk.report.get(),
          frozenSince: controller.frozenSince.get(),
          waiting: controller.hasPendingWindowRequest,
          sent: sent.length,
          ran: run.mock.calls.length,
        }),
      }
    }

    type BusyTable = ReturnType<typeof busyTable>
    interface InputCase {
      readonly call: (table: BusyTable) => unknown
      /** What the table must hold for the input to have something to change. */
      readonly arrange?: (table: BusyTable) => void
      /** The input acts only while no window has taught the table its controls. */
      readonly cold?: true
    }
    const removal = ({ controller }: BusyTable) =>
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'b',
        reason: 'deleted',
      })
    const opening: TableViewportDescriptor = {
      filter: {},
      sort: null,
      limit: 2,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
    }

    // Keyed by the type, so a public method added to the controller does not compile
    // here until it is named an input or a read.
    const inputs: Record<Exclude<PublicMethod, UncheckedMethod>, InputCase> = {
      dispose: { call: ({ controller }) => controller.dispose() },
      setView: { call: ({ controller }) => controller.setView('tiles') },
      [applyTableWindow]: {
        call: ({ controller }) =>
          controller[applyTableWindow]({ isCurrent: () => true }, () =>
            controller.ingestCount(9, true),
          ),
      },
      [correctTableWindow]: {
        call: ({ controller }) => controller[correctTableWindow](),
      },
      resetWindowRequests: {
        arrange: ({ controller }) => controller.refresh(),
        call: ({ controller }) => controller.resetWindowRequests(),
      },
      refresh: { call: ({ controller }) => controller.refresh() },
      show: { call: ({ controller }) => controller.show() },
      setSearch: { call: ({ controller }) => controller.setSearch('camera') },
      setFilter: {
        call: ({ controller }) => controller.setFilter('kind', 'full'),
      },
      initializeFilter: {
        cold: true,
        call: ({ controller }) => controller.initializeFilter({ kind: 'full' }),
      },
      setFilters: {
        call: ({ controller }) => controller.setFilters({ kind: 'full' }),
      },
      resetFilters: { call: ({ controller }) => controller.resetFilters() },
      setSort: { call: ({ controller }) => controller.setSort('name') },
      setOrder: {
        call: ({ controller }) =>
          controller.setOrder([{ field: 'name', direction: 'desc' }]),
      },
      resetOrder: { call: ({ controller }) => controller.resetOrder() },
      setPage: { call: ({ controller }) => controller.setPage(3) },
      nextPage: { call: ({ controller }) => controller.nextPage() },
      prevPage: { call: ({ controller }) => controller.prevPage() },
      ingestRefusal: {
        call: ({ controller }) => controller.ingestRefusal('internal_error'),
      },
      ingestFrozen: { call: ({ controller }) => controller.ingestFrozen(5) },
      ingestWindow: {
        call: ({ controller }) =>
          controller.ingestWindow([row('c')], 1, true, null, null, 2),
      },
      ingestSubscriptionWindow: {
        call: ({ controller }) =>
          controller.ingestSubscriptionWindow(
            [row('c')],
            1,
            true,
            null,
            null,
            2,
            undefined,
            {},
            [],
          ),
      },
      ingestFacetCounts: {
        call: ({ controller }) =>
          controller.ingestFacetCounts({
            kind: {
              any: { count: 30, exact: true },
              options: { full: { count: 4, exact: true } },
            },
          }),
      },
      ingestCount: {
        call: ({ controller }) => controller.ingestCount(9, true),
      },
      ingestAnnounce: {
        call: ({ controller }) =>
          controller.ingestAnnounce('new', 'above', 31, true),
      },
      ingestUnannounce: {
        arrange: ({ controller }) =>
          controller.ingestAnnounce('new', 'above', 31, true),
        call: ({ controller }) => controller.ingestUnannounce('new'),
      },
      ingestProgress: {
        call: ({ controller }) =>
          controller.ingestProgress({
            scope: 'table',
            progressKey: 'import',
            current: 1,
          }),
      },
      ingestBulkReport: {
        call: ({ controller }) =>
          controller.ingestBulkReport({ ...REPORT, touched: 2 }),
      },
      ingestAppend: {
        call: ({ controller }) =>
          controller.ingestAppend(row('c'), 31, true, null, null),
      },
      ingestOwnCreate: {
        call: ({ controller }) =>
          controller.ingestOwnCreate(row('c'), 0, 31, true, null, null),
      },
      ingestDelta: {
        call: ({ controller }) =>
          controller.ingestDelta({
            kind: 'row_updated',
            rowKey: 'a',
            row: row('a', { name: 'renamed' }),
          }),
      },
      apply: {
        arrange: removal,
        call: ({ controller }) => controller.apply(),
      },
      applyAndResolve: {
        arrange: removal,
        call: ({ controller }) => controller.applyAndResolve('a'),
      },
      focusRow: { call: ({ controller }) => controller.focusRow('a') },
      releaseFocus: {
        arrange: ({ controller }) => controller.focusRow('a'),
        call: ({ controller }) => controller.releaseFocus(),
      },
      selectRow: { call: ({ controller }) => controller.selectRow('a', true) },
      expandRow: { call: ({ controller }) => controller.expandRow('a', true) },
      expandText: {
        call: ({ controller, record }) =>
          controller.expandText(record(), 'name', true),
      },
      selectWindow: { call: ({ controller }) => controller.selectWindow(true) },
      selectAllByFilter: {
        call: ({ controller }) => controller.selectAllByFilter(),
      },
      clearSelection: {
        arrange: ({ controller }) => controller.selectRow('a', true),
        call: ({ controller }) => controller.clearSelection(),
      },
      runBulk: {
        call: ({ controller, bulk }) =>
          controller.runBulk(bulk, { kind: 'rows', rowKeys: ['a'] }),
      },
      dismissBulkReport: {
        call: ({ controller }) =>
          controller.dismissBulkReport(REPORT.progressKey),
      },
      restoreWindow: {
        call: ({ controller }) =>
          controller.restoreWindow({
            opening,
            current: { ...opening, pageIndex: 4 },
          }),
      },
    }
    const cases = Reflect.ownKeys(inputs).map(
      (key) =>
        [
          typeof key === 'symbol' ? key.description! : key,
          inputs[key as keyof typeof inputs],
        ] as const,
    )

    it.each(cases)(
      'refuses %s, changes nothing by it, and takes it once the notification is over',
      (input, { call, arrange, cold }) => {
        vi.useFakeTimers()
        const table = busyTable(!cold)
        arrange?.(table)
        const notified: Array<{
          held: unknown
          left: unknown
          answer: unknown
        }> = []
        const stop = subscribeSignal(table.controller.bulk.report, () => {
          const held = table.state()
          let answer: unknown = 'accepted'
          try {
            call(table)
          } catch (error) {
            answer = error instanceof Error ? error.message : error
          }
          notified.push({ held, left: table.state(), answer })
        })
        table.controller.ingestBulkReport(REPORT)
        stop()

        expect(notified).toHaveLength(1)
        expect(notified[0]?.answer).toBe(refusal(input))
        expect(notified[0]?.left).toEqual(notified[0]?.held)

        const before = table.state()
        call(table)
        expect(table.state()).not.toEqual(before)
        table.controller.dispose()
      },
    )

    it.each(['rows', 'body'] as const)(
      'refuses an input from a subscriber of the derived %s and ends the command that wrote them',
      (derived) => {
        const { controller, sent } = busyTable()
        const source =
          derived === 'rows' ? controller.rows : controller.frame.body
        const stop = subscribeSignal<unknown>(source, () =>
          controller.refresh(),
        )

        expect(() =>
          controller.ingestWindow([], 0, true, null, null, 2),
        ).toThrow(refusal('refresh'))
        expect(sent).toHaveLength(0)

        stop()
        controller.refresh()
        expect(sent).toHaveLength(1)
        controller.dispose()
      },
    )

    it('lets a subscriber call the inputs of a neighbor table', () => {
      const { controller } = busyTable()
      const neighbor = busyTable()
      const stop = subscribeSignal(controller.frozenSince, () =>
        neighbor.controller.setSearch('camera'),
      )
      controller.ingestFrozen(5)
      stop()

      expect(neighbor.sent.map(({ filter }) => filter)).toEqual([
        { search: 'camera' },
      ])
      controller.dispose()
      neighbor.controller.dispose()
    })

    it('takes the answer a sender lays down before its own request returns', () => {
      const controller: Controller = new TableViewportController<TableRow>({
        resolve: (raw) => raw,
        sendViewport: ({ filter, requestId }) =>
          controller.ingestWindow(
            [row(String(filter.search))],
            1,
            true,
            null,
            null,
            10,
            null,
            requestId,
          ),
        frame: { columns: [] },
      })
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
      controller.setSearch('camera')

      expect(controller.rows.get().map(({ rowKey }) => rowKey)).toEqual([
        'camera',
      ])
      expect(controller.hasPendingWindowRequest).toBe(false)
      controller.dispose()
    })

    it('lets a sender complete the filter of the request it was handed', () => {
      const sent: Array<Readonly<Record<string, unknown>>> = []
      const controller: Controller = new TableViewportController<TableRow>({
        resolve: (raw) => raw,
        sendViewport: ({ filter }) => {
          if (filter.timeZone === undefined) {
            controller.setFilters({ timeZone: 'UTC' })
            return
          }
          sent.push(filter)
        },
        frame: { columns: [] },
      })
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
      controller.setFilter('from', '2026-12-01')

      expect(sent).toEqual([{ from: '2026-12-01', timeZone: 'UTC' }])
      controller.dispose()
    })

    it('answers reads and frames foreign work while it notifies', () => {
      const { controller, record, sent } = busyTable()
      const shown = record()
      const read: unknown[] = []
      const stop = subscribeSignal(controller.frozenSince, (since) => {
        read.push(
          since,
          controller.rows.get().length,
          controller.descriptor()?.limit,
          controller.retainWindow()?.opening.limit,
          controller.acceptsWindowResponse(),
          controller[matchesRetainedWindow](controller.descriptor()),
          controller.isTextRecordCurrent(shown),
          controller.withPresentationUpdate({ kind: 'window' }, () => 'framed'),
        )
      })
      controller.ingestFrozen(5)
      stop()

      expect(read).toEqual([5, 2, 2, 2, true, true, true, 'framed'])
      expect(sent).toHaveLength(0)
      controller.dispose()
    })

    it('takes the next input after a subscriber failed on its own', () => {
      const { controller, sent } = busyTable()
      const stop = subscribeSignal(controller.frozenSince, () => {
        throw new Error('the view failed')
      })
      expect(() => controller.ingestFrozen(5)).toThrow('the view failed')
      stop()

      controller.refresh()
      expect(sent).toHaveLength(1)
      controller.dispose()
    })

    it('keeps refusing after its own subscriber wrote inside the same notification', () => {
      const controller: Controller = new TableViewportController<TableRow>({
        resolve: (raw) => raw,
        sendViewport: () => {},
        expandable: (raw) => raw.slots.detail !== undefined,
        frame: { columns: [] },
      })
      controller.ingestSubscriptionWindow(
        [row('a', { detail: 'open' }), row('b')],
        2,
        true,
        null,
        null,
        10,
        [{ field: 'name', direction: 'asc' }],
        {},
        [],
      )
      controller.expandRow('a', true)
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: row('a'),
        position: 1,
      })
      // Applying the move takes the detail away: the table closes the row by itself
      // while its rows are still being announced to the subscribers after it.
      const seen: unknown[] = []
      const stop = subscribeSignal(controller.pendingCount, () => {
        seen.push(controller.rows.get().some(({ expanded }) => expanded))
        controller.refresh()
      })

      expect(() => controller.apply()).toThrow(refusal('refresh'))
      expect(seen).toEqual([false])
      stop()
      controller.dispose()
    })

    it('drops its order and asks again by itself when a subscriber takes the column away', () => {
      const columns = createSignal<readonly HilosTableColumn[]>([
        { key: 'name', label: 'Name' },
        { key: 'node', label: 'Node', sortable: true },
      ])
      const sent: TableViewportDescriptor[] = []
      const controller: Controller = new TableViewportController<TableRow>({
        resolve: (raw) => raw,
        sendViewport: (descriptor) => sent.push(descriptor),
        frame: {
          columns: () => columns.get(),
          bulkActions: [busyTable().bulk],
        },
      })
      controller.ingestSubscriptionWindow(
        [row('a')],
        1,
        true,
        null,
        null,
        10,
        undefined,
        {},
        [],
      )
      controller.setOrder([{ field: 'node', direction: 'asc' }])
      controller.selectRow('a', true)
      const stop = subscribeSignal(controller.rows, (rows) => {
        if (rows[0]?.rowKey === 'b') {
          columns.set([{ key: 'name', label: 'Name' }])
        }
      })
      controller.ingestWindow(
        [row('b')],
        1,
        true,
        null,
        null,
        10,
        0,
        sent[0]?.requestId,
      )
      stop()

      expect(sent.map(({ sort }) => sort)).toEqual([
        [{ field: 'node', direction: 'asc' }],
        null,
      ])
      expect(controller.order.get()).toBeUndefined()
      // The window being applied does not answer the ask made while it was applied.
      expect(controller.hasPendingWindowRequest).toBe(true)
      expect(controller.acceptsWindowResponse(sent[1]?.requestId)).toBe(true)
      expect(controller.rows.get()[0]?.rowKey).toBe('b')
      controller.dispose()
    })

    it('refuses an input from a subscriber of the opened text', () => {
      const { controller, record } = busyTable()
      const { occurrence } = record()
      const stop = subscribeSignal(controller.expandedText, () =>
        controller.expandText(record(), 'name', false),
      )

      expect(() => controller.expandText(record(), 'name', true)).toThrow(
        refusal('expandText'),
      )
      expect(controller.expandedText.get()).toEqual(
        new Map([[occurrence, new Set(['name'])]]),
      )

      stop()
      controller.expandText(record(), 'name', false)
      expect(controller.expandedText.get().size).toBe(0)
      controller.dispose()
    })
  })

  it('ends old epochs without replay and keeps request identities unique across resets and mounts', () => {
    vi.useFakeTimers()
    const { controller, sent, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    controller.show()
    const old = sent.at(-1)?.requestId
    vi.advanceTimersByTime(400)
    controller.resetWindowRequests()
    open([{ rowKey: 'restored', slots: {} }], 1)
    expect(controller.frame.body.get()).toBe('rows')
    expect(sent).toHaveLength(1)
    expect(controller.acceptsWindowResponse(old)).toBe(false)
    controller.refresh()
    const current = sent.at(-1)?.requestId
    controller.ingestRefusal('internal_error', old)
    expect(controller.frame.refusal.get()).toBeNull()
    controller.ingestRefusal('internal_error', current)
    expect(controller.lastAppliedWindowRequestId.get()).toBe(current)
    expect(controller.frame.body.get()).toBe('unavailable')
    const other = makeController()
    other.open()
    other.controller.refresh()
    expect(new Set([old, current, other.sent[0]?.requestId]).size).toBe(3)
    controller.dispose()
    controller.ingestWindow([], 0, true, null, null, 10, 0, current)
    expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
    other.controller.dispose()
  })

  it.each(
    deliveryCases.filter(
      (testCase) =>
        testCase.carrier === 'viewport' || testCase.carrier === 'mixed',
    ),
  )(
    'preserves delivery fixture $name through normalizeTableRow and the real controller',
    (testCase) => {
      const run = (frames: typeof testCase.original) => {
        const probe = probeDeliveryScope()
        const { controller, open } = makeController()
        try {
          ingest(probe.scope, testCase.initial ?? {}, {
            entityTypes: testCase.entityTypes,
          })
          open(deliveryViewportSeed(testCase))
          const trace: unknown[] = []
          ingestDeliveryFrames(probe.scope, testCase, frames, (delta) => {
            controller.ingestDelta(delta)
            trace.push({
              kind: delta.kind,
              own: delta.kind === 'row_updated' ? (delta.own ?? false) : false,
              pending: controller.pendingCount.get(),
            })
          })
          return {
            snapshot: {
              ...probe.snapshot(),
              viewport: { rows: controller.rows.get().map((row) => row.row) },
            },
            pending: controller.pendingCount.get(),
            stale: controller.rows.get().map((row) => row.staleSources),
            trace,
          }
        } finally {
          probe.restore()
        }
      }
      const original = run(testCase.original)
      const coalesced = run(testCase.coalesced)
      expect(coalesced.snapshot).toEqual(original.snapshot)
      expect(original.snapshot).toEqual(testCase.expected)
      expect(coalesced.snapshot).toEqual(testCase.expected)
      expect(original.pending).toBe(0)
      expect(coalesced.pending).toBe(0)
      expect(coalesced.stale).toEqual(original.stale)
      if (testCase.name === 'viewport-own-and-stale-boundaries') {
        expect(original.trace).toEqual([
          { kind: 'row_updated', own: false, pending: 0 },
          { kind: 'row_stale', own: false, pending: 0 },
          { kind: 'row_updated', own: true, pending: 0 },
        ])
        expect(coalesced.trace).toEqual(original.trace)
        expect(coalesced.stale).toEqual([['thing']])
      }
    },
  )

  it.each([false, true])(
    'keeps pending and stale semantics for fixture rows (own move: %s)',
    (own) => {
      const testCase = deliveryCases.find(
        (entry) => entry.name === 'viewport-own-and-stale-boundaries',
      )
      if (testCase === undefined) throw new Error('Missing own/stale fixture')
      const probe = probeDeliveryScope()
      const { controller, open } = makeController()
      try {
        open([
          { rowKey: 'other', slots: {} },
          ...deliveryViewportSeed(testCase),
        ])
        ingestDeliveryFrames(
          probe.scope,
          testCase,
          testCase.original.slice(0, 1),
          (delta) => {
            if (delta.kind !== 'row_updated')
              throw new Error('Expected fixture row')
            controller.ingestDelta({
              ...delta,
              kind: 'row_moved',
              position: 0,
              own,
            })
          },
        )
        expect(controller.pendingCount.get()).toBe(own ? 0 : 1)
        expect(controller.rows.get().map((row) => row.rowKey)).toEqual(
          own ? ['r', 'other'] : ['other', 'r'],
        )
        ingestDeliveryFrames(
          probe.scope,
          testCase,
          testCase.original.slice(1, 2),
          (delta) => controller.ingestDelta(delta),
        )
        expect(controller.pendingCount.get()).toBe(own ? 0 : 1)
        expect(
          controller.rows.get().find((row) => row.rowKey === 'r')?.staleSources,
        ).toEqual(['thing'])
        ingestDeliveryFrames(
          probe.scope,
          testCase,
          testCase.original.slice(2),
          (delta) => controller.ingestDelta(delta),
        )
        expect(controller.pendingCount.get()).toBe(0)
        expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
          'r',
          'other',
        ])
      } finally {
        probe.restore()
      }
    },
  )

  it('restores current facets and row focus after a loaded subscription window', () => {
    const facets: Array<Readonly<Record<string, readonly unknown[]>>> = []
    const focus: string[] = []
    const options = createSignal([{ value: 'up', label: 'Up' }])
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      sendFocus: (key) => focus.push(key),
      sendFacets: (declared) => facets.push(declared),
      frame: {
        columns: [{ key: 'name', label: 'Name' }],
        filters: [
          {
            kind: 'select',
            key: 'state',
            label: 'State',
            options: () => options.get(),
          },
        ],
      },
    })
    const answer = (name: string) =>
      controller.ingestSubscriptionWindow(
        [{ rowKey: 'a', slots: { name } }],
        1,
        true,
        null,
        null,
        10,
        undefined,
        {},
        [],
      )
    answer('old')
    expect(facets).toEqual([{ state: ['up'] }])
    controller.focusRow('a')
    options.set([{ value: 'down', label: 'Down' }])
    expect(facets).toEqual([{ state: ['up'] }, { state: ['down'] }])
    const restoredFocus: unknown[] = []
    const stop = subscribeSignal(controller.appliedWindowRevision, () => {
      restoredFocus.push({
        body: controller.focusedRow.get()?.slots,
        sent: [...focus],
      })
    })
    answer('new')
    stop()
    expect(facets).toEqual([
      { state: ['up'] },
      { state: ['down'] },
      { state: ['down'] },
    ])
    expect(focus).toEqual(['a', 'a'])
    expect(controller.focusedRow.get()?.slots).toEqual({ name: 'new' })
    expect(restoredFocus).toEqual([{ body: { name: 'new' }, sent: ['a', 'a'] }])
    expect(controller.descriptor()?.filter).toEqual({})
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('asks for nothing on its own — the first window arrives with the page', () => {
    const { controller, sent, open } = makeController()

    // Nothing is sent until the reader changes the window: the first one is part of the
    // page's own answer, so the round trip that used to fetch it is gone (HIL-642).
    expect(sent).toEqual([])
    expect(controller.descriptor()).toBeNull()

    open()
    expect(sent).toEqual([])
    expect(controller.descriptor()).toEqual({
      filter: {},
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('reports the fields its declared columns draw, with every window', () => {
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      frame: {
        columns: [
          { key: 'name', label: 'Name', sortable: true },
          { key: HILOS_TABLE_ACTIONS_KEY, label: '', reads: ['id'] },
        ],
      },
    })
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

    controller.setSort('name')

    // The same list rides the frame asking for a window and the report of the window held,
    // so a reconnect keeps comparing rows the way the mounted table did (HIL-880).
    expect(sent.at(-1)?.rendered).toEqual(['name', 'id'])
    expect(controller.descriptor()?.rendered).toEqual(['name', 'id'])
  })

  it('tells the server what it draws once, over the window the page brought', () => {
    const sent: TableViewportDescriptor[] = []
    const declared: (readonly string[])[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendRendered: (rendered) => declared.push(rendered),
      frame: {
        columns: [
          { key: 'name', label: 'Name', sortable: true },
          { key: HILOS_TABLE_ACTIONS_KEY, label: '', reads: ['id'] },
        ],
      },
    })
    const answer = () =>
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

    answer()

    // The cold window was built before the table mounted and holds no list; no window frame
    // went out to carry one, so the declaration is a frame of its own (HIL-880).
    expect(declared).toEqual([['name', 'id']])
    expect(sent).toEqual([])

    // A later answer to the same page finds the table loaded: its window already knows.
    answer()
    controller.setSort('name')
    expect(declared).toEqual([['name', 'id']])
  })

  it('a table opening with a preset declares nothing apart from its own window frame', () => {
    const sent: TableViewportDescriptor[] = []
    const declared: (readonly string[])[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendRendered: (rendered) => declared.push(rendered),
      initialFilter: { channel: 'email' },
      frame: { columns: [{ key: 'name', label: 'Name', sortable: true }] },
    })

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

    expect(declared).toEqual([])
    expect(sent.at(-1)?.rendered).toEqual(['name'])
  })

  it('takes the size and the order of its window from the window itself', () => {
    const { controller, open } = makeController(25, [
      { field: 'id', direction: 'desc' },
    ])

    open()

    // Neither is declared on this side any more: the table states both on the backend and
    // every window says which ones it ran at, so there is one declaration and one reader.
    expect(controller.order.get()).toEqual([{ field: 'id', direction: 'desc' }])
    expect(controller.descriptor()?.limit).toBe(25)
  })

  it('initializes the full opening filter without requests or declarations while ordinary setters wait', () => {
    vi.useFakeTimers()
    const sendViewport = vi.fn()
    const sendFacets = vi.fn()
    const sendRendered = vi.fn()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport,
      sendFacets,
      sendRendered,
      initialFilter: { context: 'captured', obsolete: 'baseline' },
      frame: {
        columns: [{ key: 'name', label: 'Name' }],
        filters: [
          {
            kind: 'select',
            key: 'period',
            label: 'Period',
            options: () => [{ value: 'today', label: 'Today' }],
          },
        ],
      },
    })
    try {
      const seed = {
        context: 'captured',
        period: 'today',
        empty: '',
        flag: false,
        value: null,
      }
      controller.initializeFilter(seed)
      seed.period = 'changed outside'
      expect(controller.filter.get()).toEqual({
        context: 'captured',
        period: 'today',
        empty: '',
        flag: false,
        value: null,
      })
      controller.setSearch('ignored')
      controller.setFilter('period', 'this-week')
      controller.setFilters({ context: 'ignored' })
      controller.resetFilters()
      expect(controller.filter.get()).toEqual({
        context: 'captured',
        period: 'today',
        empty: '',
        flag: false,
        value: null,
      })
      expect(controller.descriptor()).toBeNull()
      expect(controller.retainWindow()).toBeNull()
      expect(controller.frame.body.get()).toBe('loading')
      expect(vi.getTimerCount()).toBe(0)
      expect(sendViewport).not.toHaveBeenCalled()
      expect(sendFacets).not.toHaveBeenCalled()
      expect(sendRendered).not.toHaveBeenCalled()
    } finally {
      controller.dispose()
      vi.useRealTimers()
    }
  })

  it('keeps the initialized opening choice when current changes and resets to the original baseline', () => {
    const sendViewport = vi.fn()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport,
      initialFilter: { context: 'captured' },
      frame: { columns: [] },
    })
    try {
      controller.initializeFilter({ context: 'captured', period: 'today' })
      controller.ingestSubscriptionWindow(
        [],
        101,
        true,
        null,
        null,
        37,
        undefined,
        { period: 'today', context: 'captured' },
        [],
      )
      expect(sendViewport).not.toHaveBeenCalled()
      controller.setFilter('period', 'this-week')
      controller.setSearch('reader choice')
      controller.setPage(2)
      expect(controller.descriptor()?.filter).toEqual({
        context: 'captured',
        period: 'this-week',
        search: 'reader choice',
      })
      expect(controller.descriptor(true)).toMatchObject({
        filter: { context: 'captured', period: 'today' },
        anchor: null,
        pageIndex: null,
      })
      controller.resetFilters()
      expect(sendViewport.mock.calls.at(-1)?.[0].filter).toEqual({
        context: 'captured',
      })
      expect(controller.descriptor()?.filter).toEqual({ context: 'captured' })
      expect(controller.descriptor(true)?.filter).toEqual({
        context: 'captured',
        period: 'today',
      })
    } finally {
      controller.dispose()
    }
  })

  it('retains known metadata and changed controls before the first matching rows', () => {
    vi.useFakeTimers()
    const create = () =>
      new TableViewportController<TableRow>({
        resolve: (row) => row,
        initialFilter: { document: 'terms' },
        sendViewport: vi.fn(),
        frame: { columns: [] },
      })
    const source = create()
    const replacement = create()
    try {
      source.ingestSubscriptionWindow(
        [{ rowKey: 'wrong', slots: {} }],
        999,
        false,
        { id: 1 },
        { id: 9 },
        37,
        [{ field: 'id', direction: 'asc' }],
        {},
        [],
        50,
      )
      expect(source.loaded.get()).toBe(false)
      expect(source.windowControlsAvailable.get()).toBe(true)
      expect(source.rowsBefore.get()).toBeNull()
      source.setSearch('desired')
      source.setOrder([{ field: 'id', direction: 'desc' }])
      const continuation = source.retainWindow()
      expect(continuation).toEqual({
        current: {
          filter: { document: 'terms', search: 'desired' },
          sort: [{ field: 'id', direction: 'desc' }],
          limit: 37,
          anchor: null,
          anchorDirection: 'after',
          pageIndex: null,
          rendered: [],
        },
        opening: {
          filter: { document: 'terms' },
          sort: [{ field: 'id', direction: 'asc' }],
          limit: 37,
          anchor: null,
          anchorDirection: 'after',
          pageIndex: null,
          rendered: [],
        },
      })
      replacement.restoreWindow(continuation!)
      expect(replacement.retainWindow()).toEqual(continuation)
      for (const controller of [source, replacement]) {
        expect(controller.loaded.get()).toBe(false)
        expect(controller.rows.get()).toEqual([])
        expect(controller.frame.footer.get().totalCount).toBe(0)
      }
    } finally {
      source.dispose()
      replacement.dispose()
    }
    expect(vi.getTimerCount()).toBe(0)
  })

  it.each([true, false])(
    'restores current controls only when the initialized opening seed matches: %s',
    (matches) => {
      const create = () =>
        new TableViewportController<TableRow>({
          resolve: (row) => row,
          sendViewport: vi.fn(),
          initialFilter: { context: 'captured' },
          frame: { columns: [] },
        })
      const source = create()
      const replacement = create()
      try {
        source.initializeFilter({ context: 'captured', period: 'today' })
        source.ingestSubscriptionWindow(
          [],
          101,
          true,
          null,
          null,
          37,
          [{ field: 'id', direction: 'asc' }],
          { context: 'captured', period: 'today' },
          [],
        )
        source.setFilter('period', 'this-week')
        source.setSearch('current choice')
        source.setSort('name')
        source.setPage(2)
        const continuation = source.retainWindow()!
        replacement.initializeFilter({
          period: matches ? 'today' : 'this-hour',
          context: 'captured',
        })
        replacement.restoreWindow(continuation)
        expect(replacement.windowControlsAvailable.get()).toBe(matches)
        if (matches) {
          expect(replacement.filter.get()).toEqual(continuation.current.filter)
          replacement.ingestSubscriptionWindow(
            [],
            101,
            true,
            null,
            null,
            37,
            [{ field: 'name', direction: 'asc' }],
            continuation.current.filter,
            [],
          )
          expect(replacement.descriptor()).toEqual(continuation.current)
          expect(replacement.descriptor(true)).toEqual(continuation.opening)
          replacement.resetFilters()
          expect(replacement.filter.get()).toEqual({ context: 'captured' })
        } else {
          expect(replacement.filter.get()).toEqual({
            period: 'this-hour',
            context: 'captured',
          })
          expect(replacement.descriptor()).toBeNull()
        }
      } finally {
        source.dispose()
        replacement.dispose()
      }
    },
  )

  it.each(['matching', 'mismatch', 'disposed'] as const)(
    'allows repeated initialization through refusal and standalone recovery, then ignores it after %s',
    (ending) => {
      const sendViewport = vi.fn()
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport,
        frame: { columns: [] },
      })
      try {
        controller.initializeFilter({ obsolete: 'removed', period: 'today' })
        controller.ingestRefusal('internal_error')
        controller.initializeFilter({ period: 'this-week' })
        controller.ingestWindow([], 0, true, null, null, 37)
        controller.initializeFilter({ period: 'this-hour' })
        expect(controller.filter.get()).toEqual({ period: 'this-hour' })
        expect(controller.windowControlsAvailable.get()).toBe(false)
        expect(sendViewport).not.toHaveBeenCalled()
        if (ending === 'disposed') controller.dispose()
        else
          controller.ingestSubscriptionWindow(
            [],
            0,
            true,
            null,
            null,
            37,
            undefined,
            ending === 'matching' ? { period: 'this-hour' } : {},
            [],
          )
        controller.initializeFilter({ period: 'ignored' })
        expect(controller.filter.get()).toEqual({ period: 'this-hour' })
        expect(sendViewport).toHaveBeenCalledTimes(
          ending === 'mismatch' ? 1 : 0,
        )
        if (ending === 'mismatch')
          controller.ingestWindow(
            [],
            0,
            true,
            null,
            null,
            37,
            null,
            sendViewport.mock.calls[0]?.[0].requestId,
          )
        if (ending !== 'disposed')
          expect(controller.descriptor(true)?.filter).toEqual({
            period: 'this-hour',
          })
      } finally {
        controller.dispose()
      }
    },
  )

  it.each([
    {
      expected: { document: 'terms' },
      actual: { document: 'terms' },
      matches: true,
    },
    { expected: { document: 'terms' }, actual: {}, matches: false },
    { expected: {}, actual: { search: '' }, matches: false },
    {
      expected: { document: 'terms' },
      actual: { document: 'terms', revision: 'old' },
      matches: false,
    },
    {
      expected: { nested: { a: 1, b: [null, { x: false, y: 0 }] } },
      actual: { nested: { b: [null, { y: 0, x: false }], a: 1 } },
      matches: true,
    },
    {
      expected: { nested: { a: 1, absent: undefined } },
      actual: { nested: { a: 1 } },
      matches: true,
    },
    {
      expected: { nested: [1, 2] },
      actual: { nested: [2, 1] },
      matches: false,
    },
    { expected: { nested: [1] }, actual: { nested: [1, 2] }, matches: false },
    { expected: { nested: [] }, actual: { nested: {} }, matches: false },
    { expected: { value: null }, actual: { value: '' }, matches: false },
    { expected: { value: false }, actual: { value: 0 }, matches: false },
    { expected: { value: 0 }, actual: { value: '0' }, matches: false },
    { expected: { value: null }, actual: {}, matches: false },
    { expected: { value: '' }, actual: { value: '' }, matches: true },
    { expected: { value: false }, actual: { value: false }, matches: true },
    { expected: { value: 0 }, actual: { value: 0 }, matches: true },
  ])(
    'compares the complete JSON filter: $expected / $actual',
    ({ expected, actual, matches }) => {
      const sendViewport = vi.fn()
      const sendRendered = vi.fn()
      const sendFacets = vi.fn()
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport,
        sendRendered,
        sendFacets,
        initialFilter: expected,
        frame: {
          columns: [{ key: 'name', label: 'Name' }],
          filters: [
            {
              kind: 'select',
              key: 'state',
              label: 'State',
              options: () => [{ value: 'up', label: 'Up' }],
            },
          ],
        },
      })
      try {
        const rows = [{ rowKey: 'answer', slots: {} }]
        controller.ingestSubscriptionWindow(
          rows,
          13,
          true,
          { name: 'a' },
          { name: 'z' },
          37,
          [{ field: 'name', direction: 'asc' }],
          actual,
          [],
        )
        expect(controller.filter.get()).toEqual(expected)
        expect(controller.windowControlsAvailable.get()).toBe(true)
        if (matches) {
          expect(controller.rows.get().map(({ rowKey }) => rowKey)).toEqual([
            'answer',
          ])
          expect(controller.frame.footer.get().totalCount).toBe(13)
          expect(sendViewport).not.toHaveBeenCalled()
          expect(sendRendered).toHaveBeenCalledExactlyOnceWith(['name'])
          expect(sendFacets).toHaveBeenCalledExactlyOnceWith({ state: ['up'] })
        } else {
          expect(controller.rows.get()).toEqual([])
          expect(controller.frame.footer.get().totalCount).toBe(0)
          expect(sendViewport).toHaveBeenCalledExactlyOnceWith({
            filter: expected,
            sort: [{ field: 'name', direction: 'asc' }],
            limit: 37,
            anchor: null,
            anchorDirection: 'after',
            pageIndex: null,
            rendered: ['name'],
            requestId: expect.any(String),
          })
          expect(sendRendered).not.toHaveBeenCalled()
          expect(sendFacets).not.toHaveBeenCalled()
          controller.ingestWindow(
            rows,
            1,
            true,
            null,
            null,
            37,
            0,
            sendViewport.mock.calls[0]?.[0].requestId,
          )
          expect(sendFacets).toHaveBeenCalledExactlyOnceWith({ state: ['up'] })
          expect(sendRendered).not.toHaveBeenCalled()
        }
      } finally {
        controller.dispose()
      }
    },
  )

  it('preserves known controls, rows and address when a later filter disagrees', () => {
    const { controller, sent, open } = makeController(10, [
      { field: 'id', direction: 'asc' },
    ])
    try {
      open([{ rowKey: 'kept', slots: {} }], 101)
      const revision = controller.appliedWindowRevision.get()
      controller.setSearch('desired')
      controller.setSort('name')
      controller.setPage(2)
      const current = controller.descriptor()
      const before = sent.length
      controller.ingestSubscriptionWindow(
        [{ rowKey: 'wrong', slots: {} }],
        999,
        false,
        { id: 3 },
        { id: 9 },
        77,
        [{ field: 'other', direction: 'desc' }],
        { search: 'other' },
        [],
      )
      expect(controller.appliedWindowRevision.get()).toBe(revision)
      expect(controller.descriptor()).toEqual(current)
      expect(controller.rows.get().map(({ rowKey }) => rowKey)).toEqual([
        'kept',
      ])
      expect(controller.frame.footer.get().totalCount).toBe(101)
      expect(sent).toHaveLength(before + 1)
      expect(sent.at(-1)).toEqual({ ...current, requestId: expect.any(String) })
      controller.ingestSubscriptionWindow(
        [{ rowKey: 'accepted', slots: {} }],
        1,
        true,
        null,
        null,
        10,
        [{ field: 'actual', direction: 'asc' }],
        { search: 'desired' },
        [],
      )
      expect(controller.appliedWindowRevision.get()).toBe(revision + 1)
      expect(controller.order.get()).toEqual([
        { field: 'name', direction: 'asc' },
      ])
      expect(controller.rows.get()[0]?.rowKey).toBe('accepted')
    } finally {
      controller.dispose()
    }
  })

  it.each(['cold', 'refused', 'standalone'] as const)(
    'declares facets once after a corrective window following %s',
    (previous) => {
      const sendViewport = vi.fn()
      const sendFacets = vi.fn()
      const sendRendered = vi.fn()
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport,
        sendFacets,
        sendRendered,
        initialFilter: { document: 'terms' },
        frame: {
          columns: [{ key: 'name', label: 'Name' }],
          filters: [
            {
              kind: 'select',
              key: 'state',
              label: 'State',
              options: () => [{ value: 'up', label: 'Up' }],
            },
          ],
        },
      })
      try {
        if (previous === 'refused') controller.ingestRefusal('internal_error')
        if (previous === 'standalone')
          controller.ingestWindow([], 0, true, null, null, 11)
        controller.ingestSubscriptionWindow(
          [],
          99,
          true,
          null,
          null,
          37,
          undefined,
          {},
          [],
        )
        expect(sendFacets).not.toHaveBeenCalled()
        expect(sendRendered).not.toHaveBeenCalled()
        expect(sendViewport.mock.calls[0]?.[0].rendered).toEqual(['name'])
        controller.ingestWindow(
          [],
          0,
          true,
          null,
          null,
          37,
          0,
          sendViewport.mock.calls[0]?.[0].requestId,
        )
        expect(sendFacets).toHaveBeenCalledExactlyOnceWith({ state: ['up'] })
        expect(sendRendered).not.toHaveBeenCalled()
        controller.ingestSubscriptionWindow(
          [],
          0,
          true,
          null,
          null,
          37,
          undefined,
          { document: 'terms' },
          [],
        )
        expect(sendFacets).toHaveBeenCalledTimes(2)
        expect(sendRendered).not.toHaveBeenCalled()
      } finally {
        controller.dispose()
      }
    },
  )

  it.each([
    { openingFilter: { nested: { a: 1, b: 2 } }, matches: true },
    {
      openingFilter: { nested: { b: 2, a: 1 }, absent: undefined },
      matches: true,
    },
    {
      openingFilter: { nested: { a: 1, b: 2 }, extra: 'wrong' },
      matches: false,
    },
    { openingFilter: {}, matches: false },
  ])(
    'restores current controls only for an equal opening filter: $openingFilter',
    ({ openingFilter, matches }) => {
      const initialFilter = { nested: { a: 1, b: 2 } }
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport: vi.fn(),
        initialFilter,
        frame: { columns: [] },
      })
      const opening = {
        filter: openingFilter,
        sort: [{ field: 'id', direction: 'asc' as const }],
        limit: 37,
        anchor: null,
        anchorDirection: 'after' as const,
        pageIndex: null,
      }
      const current = {
        ...opening,
        filter: { search: 'desired' },
        sort: [{ field: 'name', direction: 'desc' as const }],
        anchor: { id: 7 },
        pageIndex: 2,
      }
      try {
        controller.restoreWindow({ opening, current })
        expect(controller.filter.get()).toEqual(
          matches ? { search: 'desired' } : initialFilter,
        )
        expect(controller.windowControlsAvailable.get()).toBe(matches)
        if (matches) {
          controller.ingestSubscriptionWindow(
            [],
            0,
            true,
            null,
            null,
            37,
            current.sort,
            current.filter,
            [],
          )
          expect(controller.descriptor()).toMatchObject(current)
          expect(controller.descriptor(true)).toMatchObject({
            ...opening,
            filter: initialFilter,
          })
          controller.resetOrder()
          expect(controller.order.get()).toEqual(opening.sort)
        } else {
          expect(controller.descriptor()).toBeNull()
        }
      } finally {
        controller.dispose()
      }
    },
  )

  it('consumes a subscription window whose backend already applies the route preset', () => {
    const sent: TableViewportDescriptor[] = []
    const declared: (readonly string[])[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendRendered: (keys) => declared.push(keys),
      initialFilter: { document: 'terms' },

      frame: {
        columns: [{ key: 'publishedOn', label: 'Revision', sortable: true }],
      },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'current', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      [{ field: 'publishedOn', direction: 'desc' }],
      { document: 'terms' },
      [],
    )

    expect(controller.rows.get()[0]?.rowKey).toBe('current')
    expect(controller.frame.body.get()).toBe('rows')
    expect(controller.descriptor()).toMatchObject({
      filter: { document: 'terms' },
      sort: [{ field: 'publishedOn', direction: 'desc' }],
      limit: 10,
    })
    expect(declared).toEqual([['publishedOn']])
    expect(sent).toEqual([])
    controller.setSearch('old')
    expect(sent.at(-1)?.filter).toEqual({ document: 'terms', search: 'old' })
  })

  it('keeps unknown subscription controls unchanged on every explicit request path', () => {
    const sent: TableViewportDescriptor[] = []
    const sendFacets = vi.fn()
    const sendRendered = vi.fn()
    const options = createSignal([{ value: 'up', label: 'Up' }])
    const columns = createSignal<readonly HilosTableColumn[]>([
      { key: 'position', label: 'Position', sortable: true },
    ])
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      sendFacets,
      sendRendered,
      initialFilter: { document: 'terms' },

      frame: {
        columns: () => columns.get(),
        filters: [
          {
            kind: 'select',
            key: 'state',
            label: 'State',
            options: () => options.get(),
          },
        ],
      },
    })
    try {
      controller.ingestRefusal('internal_error')
      controller.setSearch('no matching clause')
      controller.setFilter('state', 'up')
      controller.setFilters({ document: 'privacy', state: 'up' })
      controller.setSort('position')
      controller.setOrder([{ field: 'position', direction: 'desc' }])
      controller.setPage(3)
      controller.nextPage()
      controller.prevPage()
      controller.refresh()
      controller.show()
      options.set([{ value: 'down', label: 'Down' }])
      columns.set([
        { key: 'position', label: 'Position', sortable: true },
        { key: 'statement', label: 'Statement' },
      ])
      expect(controller.filter.get()).toEqual({ document: 'terms' })
      expect(controller.search.get()).toBe('')
      expect(controller.order.get()).toBeUndefined()
      expect(controller.frame.footer.get().page).toBe(0)
      expect(controller.frame.body.get()).toBe('unavailable')
      expect(controller.descriptor()).toBeNull()
      expect(controller.descriptor(true)).toBeNull()
      expect(controller.retainWindow()).toBeNull()
      expect(sent).toEqual([])
      expect(sendFacets).not.toHaveBeenCalled()
      expect(sendRendered).not.toHaveBeenCalled()
      controller.resetFilters()
      controller.resetOrder()
      expect(sent).toEqual([])

      const rows = [{ rowKey: 'clause', slots: { position: 1 } }]
      controller.ingestSubscriptionWindow(
        rows,
        101,
        true,
        null,
        { rowKey: 'clause' },
        37,
        undefined,
        { document: 'terms' },
        [],
        0,
      )
      expect(controller.rows.get().map(({ rowKey }) => rowKey)).toEqual([
        'clause',
      ])
      expect(controller.descriptor()).toMatchObject({
        filter: { document: 'terms' },
        limit: 37,
        sort: null,
        pageIndex: null,
      })
      expect(sent).toEqual([])
      expect(sendFacets).toHaveBeenCalledExactlyOnceWith({ state: ['down'] })
      expect(sendRendered).toHaveBeenCalledExactlyOnceWith([
        'position',
        'statement',
      ])
      controller.setSearch('clause')
      expect(sent.at(-1)).toMatchObject({
        filter: { document: 'terms', search: 'clause' },
        limit: 37,
        sort: null,
        requestId: expect.any(String),
      })
      controller.ingestRefusal('internal_error', sent.at(-1)?.requestId)
      controller.setFilter('state', 'down')
      controller.setSort('position')
      controller.setPage(0)
      controller.refresh()
      expect(sent.at(-1)).toMatchObject({
        filter: { document: 'terms', search: 'clause', state: 'down' },
        limit: 37,
        sort: [{ field: 'position', direction: 'asc' }],
        pageIndex: 0,
      })
    } finally {
      controller.dispose()
    }
  })

  it.each([
    {
      name: 'sorted',
      order: [{ field: 'position', direction: 'asc' }] as TableSortOrder,
    },
    { name: 'unsorted', order: undefined },
  ])(
    'learns the first $name subscription window after a refusal',
    ({ order }) => {
      const sent: TableViewportDescriptor[] = []
      const rendered: (readonly string[])[] = []
      const controller = new TableViewportController<TableRow>({
        resolve: (row) => row,
        sendViewport: (descriptor) => sent.push(descriptor),
        sendRendered: (keys) => rendered.push(keys),
        initialFilter: { document: 'terms' },

        frame: { columns: [{ key: 'position', label: 'Position' }] },
      })
      try {
        controller.ingestRefusal('internal_error')
        expect(controller.loaded.get()).toBe(true)
        expect(controller.frame.body.get()).toBe('unavailable')
        expect(controller.descriptor()).toBeNull()
        expect(controller.descriptor(true)).toBeNull()
        controller.resetWindowRequests()
        controller.ingestRefusal('internal_error')
        expect(controller.descriptor()).toBeNull()
        expect(controller.descriptor(true)).toBeNull()

        const rows = [
          { rowKey: 'first', slots: { position: 1 } },
          { rowKey: 'second', slots: { position: 2 } },
        ]
        controller.ingestSubscriptionWindow(
          rows,
          2,
          true,
          null,
          null,
          37,
          order,
          { document: 'terms' },
          [],
          0,
        )
        expect(controller.frame.body.get()).toBe('rows')
        expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
          'first',
          'second',
        ])
        expect(controller.order.get()).toEqual(order)
        expect(controller.descriptor()).toEqual({
          filter: { document: 'terms' },
          sort: order ?? null,
          limit: 37,
          anchor: null,
          anchorDirection: 'after',
          pageIndex: null,
          rendered: ['position'],
        })
        expect(controller.descriptor(true)).toEqual(controller.descriptor())
        expect(rendered).toEqual([['position']])
        expect(sent).toEqual([])
        controller.ingestSubscriptionWindow(
          rows,
          2,
          true,
          null,
          null,
          37,
          order,
          { document: 'terms' },
          [],
          0,
        )
        expect(rendered).toEqual([['position']])
        controller.setSort('position')
        controller.resetOrder()
        expect(sent.at(-1)?.sort).toEqual(order ?? null)
      } finally {
        controller.dispose()
      }
    },
  )

  it('does not infer an unsorted order from a first recovery snapshot without order metadata', () => {
    const { controller, open } = makeController(37, [
      { field: 'position', direction: 'asc' },
    ])
    try {
      controller.ingestRefusal('internal_error')
      controller.ingestWindow(
        [{ rowKey: 'recovered', slots: {} }],
        1,
        true,
        null,
        null,
        37,
      )
      expect(controller.frame.body.get()).toBe('rows')
      expect(controller.rows.get()[0]?.rowKey).toBe('recovered')
      expect(controller.pageSize.get()).toBe(37)
      expect(controller.descriptor()).toBeNull()
      expect(controller.descriptor(true)).toBeNull()
      open([{ rowKey: 'recovered', slots: {} }], 1)
      expect(controller.descriptor()).toMatchObject({
        limit: 37,
        sort: [{ field: 'position', direction: 'asc' }],
      })
    } finally {
      controller.dispose()
    }
  })

  it('keeps both known opening and held descriptors through a later refusal', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      initialFilter: { document: 'terms' },

      frame: { columns: [] },
    })
    try {
      controller.ingestSubscriptionWindow(
        [{ rowKey: 'first', slots: {} }],
        101,
        true,
        null,
        null,
        37,
        [{ field: 'position', direction: 'asc' }],
        { document: 'terms' },
        [],
        0,
      )
      controller.setSearch('retention')
      controller.setSort('name')
      controller.setPage(2)
      controller.ingestWindow(
        [{ rowKey: 'later', slots: {} }],
        101,
        true,
        null,
        null,
        37,
        74,
      )
      const held = controller.descriptor()
      const opening = controller.descriptor(true)
      expect(held).toMatchObject({
        filter: { document: 'terms', search: 'retention' },
        sort: [{ field: 'name', direction: 'asc' }],
        limit: 37,
        pageIndex: 2,
      })
      expect(opening).toMatchObject({
        filter: { document: 'terms' },
        sort: [{ field: 'position', direction: 'asc' }],
        limit: 37,
        anchor: null,
        pageIndex: null,
      })
      controller.ingestRefusal('internal_error')
      expect(controller.frame.body.get()).toBe('unavailable')
      expect(controller.descriptor()).toEqual(held)
      expect(controller.descriptor(true)).toEqual(opening)
    } finally {
      controller.dispose()
    }
  })

  it('a table opened with a preset asks for its own window rather than showing the page one', () => {
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      frame: { columns: [] },
      initialFilter: { channel: 'mail' },
    })
    const everyChannel: TableRow[] = [
      { rowKey: 'mail.host', slots: {} },
      { rowKey: 'sms.token', slots: {} },
    ]

    // The page's answer was served by the table's declaration alone, which knows nothing of
    // the channel a route names: its rows are every channel's, so none of them is drawn.
    controller.ingestSubscriptionWindow(
      everyChannel,
      2,
      true,
      null,
      null,
      25,
      [{ field: 'field', direction: 'asc' }],
      {},
      [],
    )

    expect(controller.rows.get()).toEqual([])
    expect(controller.frame.body.get()).toBe('loading')
    expect(sent).toEqual([
      {
        requestId: expect.any(String),
        filter: { channel: 'mail' },
        sort: [{ field: 'field', direction: 'asc' }],
        limit: 25,
        anchor: null,
        anchorDirection: 'after',
        pageIndex: null,
        rendered: [],
      },
    ])

    controller.ingestWindow([everyChannel[0]], 1, true, null, null, 25)

    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      'mail.host',
    ])
  })

  it('an empty string preset still rejects a window missing that key', () => {
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      frame: { columns: [] },
      initialFilter: { channel: '' },
    })

    controller.ingestSubscriptionWindow(
      [{ rowKey: 'mail.host', slots: {} }],
      1,
      true,
      null,
      null,
      25,
      undefined,
      {},
      [],
    )

    expect(sent).toHaveLength(1)
    expect(sent[0]?.filter).toEqual({ channel: '' })
    expect(controller.rows.get()).toHaveLength(0)
  })

  it('setSearch sets the search filter, resets to page 0, and resends', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, null, null)
    controller.setPage(2)
    controller.setSearch('theme')

    expect(controller.search.get()).toBe('theme')
    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: { search: 'theme' },
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('an empty search drops the filter', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setSearch('theme')
    controller.setSearch('   ')
    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: {},
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('setFilter sets a domain filter entry, resets to page 0, and resends', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, null, null)
    controller.setPage(2)
    controller.setFilter('status', 'failed')

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: { status: 'failed' },
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('setFilter keeps other filter entries and the search filter', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setSearch('mail')
    controller.setFilter('status', 'failed')
    controller.setFilter('channel', 'sms')

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: { search: 'mail', status: 'failed', channel: 'sms' },
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('setFilter with an empty value drops just that entry', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setFilter('status', 'failed')
    controller.setFilter('channel', 'sms')
    controller.setFilter('status', '')

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: { channel: 'sms' },
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('shows its filter map read-only: the preset, a change, and the reset back to the preset', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: { columns: [] },
      initialFilter: { state: 'due' },
    })

    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      undefined,
      { state: 'due' },
      [],
    )
    expect(controller.filter.get()).toEqual({ state: 'due' })

    controller.setFilter('state', '')
    expect(controller.filter.get()).toEqual({})

    controller.resetFilters()
    expect(controller.filter.get()).toEqual({ state: 'due' })
  })

  it('setSort toggles the direction on the same field', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setSort('key')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'key', direction: 'asc' }],
    })
    controller.setSort('key')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'key', direction: 'desc' }],
    })
  })

  it('setSort cycles ascending, descending, then back to the table initial sort', () => {
    const { controller, sent, open } = makeController(10, [
      { field: 'id', direction: 'asc' },
    ])
    open()
    controller.setSort('name')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'name', direction: 'asc' }],
    })

    controller.setSort('name')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'name', direction: 'desc' }],
    })

    controller.setSort('name')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'id', direction: 'asc' }],
    })
  })

  it('setSort clears the sort when the table has no initial sort', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setSort('name')
    controller.setSort('name')
    controller.setSort('name')

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: {},
      sort: null,
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('setSort never repeats the shown state on the initially sorted column', () => {
    const { controller, sent, open } = makeController(10, [
      { field: 'created', direction: 'desc' },
    ])
    open()
    controller.setSort('created')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'created', direction: 'asc' }],
    })

    controller.setSort('created')
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'created', direction: 'desc' }],
    })

    const sorts = sent.map((descriptor) => JSON.stringify(descriptor.sort))
    expect(
      sorts.filter((sort, index) => index > 0 && sort === sorts[index - 1]),
    ).toEqual([])
  })

  it('resetOrder returns to the initial order and the first page', () => {
    const { controller, sent, open } = makeController(10, [
      { field: 'id', direction: 'asc' },
    ])
    open([], 50, true, null, null) // 5 pages of 10
    controller.setSort('name')
    controller.setPage(2)
    controller.resetOrder()

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: {},
      sort: [{ field: 'id', direction: 'asc' }],
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
  })

  it('setOrder sends a declared order whole and returns to the first page', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, null, null) // 5 pages of 10
    controller.setPage(2)
    controller.setOrder([
      { field: 'channel', direction: 'desc' },
      { field: 'created', direction: 'desc' },
    ])

    expect(sent.at(-1)).toEqual({
      requestId: expect.any(String),
      filter: {},
      sort: [
        { field: 'channel', direction: 'desc' },
        { field: 'created', direction: 'desc' },
      ],
      limit: 10,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
      rendered: [],
    })
    expect(controller.frame.footer.get().page).toBeNull()
  })

  it('a header click leaves a composite order rather than adding to it', () => {
    const { controller, sent, open } = makeController()
    open()
    controller.setOrder([
      { field: 'channel', direction: 'desc' },
      { field: 'created', direction: 'desc' },
    ])
    controller.setSort('channel')

    // The backend serves only orders a table declared, so a click that added a
    // column to the order would ask for one nobody offered.
    expect(sent.at(-1)).toMatchObject({
      sort: [{ field: 'channel', direction: 'asc' }],
    })
  })

  it('reports the orders a menu offers — each declared order followed by its mirror', () => {
    const declaredOrders = [
      {
        key: 'by_channel',
        components: [
          { field: 'channel', direction: 'desc' },
          { field: 'created', direction: 'desc' },
        ],
      },
    ] as const
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: { columns: [] },
      declaredOrders,
    })

    // The table declares one order and the menu offers two: the mirror is the
    // framework's, derived once from the declaration, never declared by a page.
    expect(controller.orders).toEqual([
      declaredOrders[0],
      {
        key: 'by_channel-mirror',
        components: [
          { field: 'channel', direction: 'asc' },
          { field: 'created', direction: 'asc' },
        ],
      },
    ])
  })

  it('a pick of the mirror lights up the mirror item and nothing else', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      declaredOrders: [
        {
          key: 'by_channel',
          components: [
            { field: 'channel', direction: 'desc' },
            { field: 'created', direction: 'desc' },
          ],
        },
      ],
      frame: {
        title: 'Messages',
        columns: [
          { key: 'channel', label: 'Kind', sortable: true },
          { key: 'created', label: 'Date', sortable: true },
        ],
      },
    })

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
    controller.setOrder([
      { field: 'channel', direction: 'asc' },
      { field: 'created', direction: 'asc' },
    ])

    expect(
      controller.frame.orders
        .get()
        .filter(({ active }) => active)
        .map(({ key }) => key),
    ).toEqual(['by_channel-mirror'])
    expect(controller.frame.orderLabel.get()).toBe('Kind ↑, then Date ↑')
  })

  it('the menu follows every way the order changes — a pick, a header click, a way home', () => {
    const declaredOrders = [
      {
        key: 'by_channel',
        components: [
          { field: 'channel', direction: 'desc' },
          { field: 'created', direction: 'desc' },
        ],
      },
    ] as const
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      declaredOrders,
      frame: {
        title: 'Messages',
        columns: [
          { key: 'channel', label: 'Kind', sortable: true },
          { key: 'created', label: 'Date', sortable: true },
        ],
      },
    })
    const activeKeys = (): readonly string[] =>
      controller.frame.orders
        .get()
        .filter(({ active }) => active)
        .map(({ key }) => key)

    // The table opens in the order the first window ran in — and that is where the
    // menu's first item points, from the first frame on.
    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      [{ field: 'created', direction: 'desc' }],
      {},
      [],
    )
    expect(controller.frame.orders.get()[0]?.label).toBe('Date ↓')
    expect(activeKeys()).toEqual([HILOS_TABLE_OPENING_ORDER_KEY])
    expect(controller.frame.orderLabel.get()).toBe('Date ↓')

    controller.setOrder([
      { field: 'channel', direction: 'desc' },
      { field: 'created', direction: 'desc' },
    ])
    expect(activeKeys()).toEqual(['by_channel'])
    expect(controller.frame.orderLabel.get()).toBe('Kind ↓, then Date ↓')

    // A header click leaves an order of one column: the menu offers it below md, so
    // its item is the active one, and the button says what the rows are sorted by.
    controller.setSort('channel')
    expect(activeKeys()).toEqual(['channel-asc'])
    expect(controller.frame.orderLabel.get()).toBe('Kind ↑')

    controller.resetOrder()
    expect(activeKeys()).toEqual([HILOS_TABLE_OPENING_ORDER_KEY])
    expect(controller.frame.orderLabel.get()).toBe('Date ↓')
  })

  it('a table declaring no orders reports an empty list rather than nothing', () => {
    const { controller } = makeController()

    expect(controller.orders).toEqual([])
  })

  it('reports the sortable columns in both directions ahead of the declared orders', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      declaredOrders: [
        {
          key: 'by_channel',
          components: [
            { field: 'channel', direction: 'desc' },
            { field: 'created', direction: 'desc' },
          ],
        },
      ],
      frame: {
        title: 'Messages',
        columns: [
          { key: 'channel', label: 'Kind', sortable: true },
          { key: 'body', label: 'Text' },
          { key: 'created', label: 'Date', sortable: true },
        ],
      },
    })

    expect(controller.orders.map(({ key }) => key)).toEqual([
      'channel-asc',
      'channel-desc',
      'created-asc',
      'created-desc',
      'by_channel',
      'by_channel-mirror',
    ])
  })

  it('a table with sortable columns and no declared order still has a menu, below md alone', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: {
        title: 'Settings',
        columns: [
          { key: 'key', label: 'Key', sortable: true },
          { key: 'value', label: 'Value' },
        ],
      },
    })

    expect(controller.orders).toEqual([
      { key: 'key-asc', components: [{ field: 'key', direction: 'asc' }] },
      { key: 'key-desc', components: [{ field: 'key', direction: 'desc' }] },
    ])
    expect(
      controller.frame.orders.get().map(({ key, narrowOnly }) => ({
        key,
        narrowOnly,
      })),
    ).toEqual([
      { key: HILOS_TABLE_OPENING_ORDER_KEY, narrowOnly: true },
      { key: 'key-asc', narrowOnly: true },
      { key: 'key-desc', narrowOnly: true },
    ])
  })

  it('once the first window names the opening order, the menu drops the item of that order', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: {
        title: 'Settings',
        columns: [{ key: 'key', label: 'Key', sortable: true }],
      },
    })

    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      [{ field: 'key', direction: 'asc' }],
      {},
      [],
    )

    // The way home names the opening order already; a second item would name it twice.
    expect(controller.frame.orders.get().map(({ key }) => key)).toEqual([
      HILOS_TABLE_OPENING_ORDER_KEY,
      'key-desc',
    ])
    expect(controller.frame.orders.get()[0]?.label).toBe('Key ↑')
  })

  it('setPage asks for the page by number, clamped to the page count', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, null, null) // 5 pages of 10
    controller.setPage(3)
    expect(sent.at(-1)).toMatchObject({ pageIndex: 3, anchor: null, limit: 10 })

    controller.setPage(99)
    expect(sent.at(-1)).toMatchObject({ pageIndex: 4 }) // clamped to the last page
  })

  it('nextPage asks for the rows after the window rather than for a page number', () => {
    const { controller, sent, open } = makeController()
    open(
      Array.from({ length: 10 }, (_, index) => ({
        rowKey: `row-${index + 1}`,
        slots: {},
      })),
      50,
      true,
      { id: 1 },
      { id: 10 },
      [],
      { hasRowsBefore: false, hasRowsAfter: true },
    )

    controller.nextPage()

    expect(controller.frame.footer.get().page).toBe(1)
    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 10 },
      anchorDirection: 'after',
      pageIndex: null,
    })
  })

  it('prevPage asks for the rows before the window', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, { id: 1 }, { id: 10 }, [], {
      hasRowsBefore: true,
      hasRowsAfter: true,
    })
    controller.setPage(3)
    open([], 50, true, { id: 31 }, { id: 40 }, [], {
      hasRowsBefore: true,
      hasRowsAfter: true,
    })

    controller.prevPage()

    expect(controller.frame.footer.get().page).toBeNull()
    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 31 },
      anchorDirection: 'before',
      pageIndex: null,
    })
  })

  it('neither neighbour is asked for past the edge of the set', () => {
    const { controller, sent, open } = makeController()
    open([], 10, true, { id: 1 }, { id: 10 }, [], {
      hasRowsBefore: false,
      hasRowsAfter: false,
    })

    controller.prevPage()
    controller.nextPage()

    expect(controller.frame.footer.get().page).toBeNull()
    expect(sent).toEqual([])
  })

  it('an empty window is not paged from, however many pages the count claims', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, null, null)

    controller.nextPage()

    expect(controller.frame.footer.get().page).toBeNull()
    expect(sent).toEqual([])
  })

  it('a new filter sends the window back to the start of the set', () => {
    const { controller, sent, open } = makeController()
    open([], 50, true, { id: 1 }, { id: 10 }, [], {
      hasRowsBefore: false,
      hasRowsAfter: true,
    })
    controller.nextPage()
    controller.setFilter('status', 'failed')

    expect(controller.frame.footer.get().page).toBeNull()
    expect(sent.at(-1)).toMatchObject({
      anchor: null,
      anchorDirection: 'after',
      pageIndex: null,
    })
  })

  it('ingestWindow sets the resolved rows and the total / page counts', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 42, true, null, null)

    expect(controller.rows.get()).toEqual([
      {
        rowKey: 'a',
        occurrence: 1,
        row: { rowKey: 'a', slots: {} },
        placeholder: false,
        pending: null,
        removal: null,
        highlighted: false,
        selected: false,
        expanded: false,
        expandable: true,
        refused: false,
        rowMessage: null,
        staleSources: [],
      },
    ])
    expect(controller.frame.footer.get().totalCount).toBe(42)
    expect(controller.frame.footer.get().pageCount).toBe(5)
  })

  it('marks a shown row stale without touching its values or its pending change', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['presence'],
    })

    // The freshness mark is not a change to the row, so what the reader has not
    // accepted stays unaccepted and what is on screen stays on screen.
    expect(controller.pendingCount.get()).toBe(1)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'old' },
      staleSources: ['presence'],
    })
  })

  it('re-stamps a queued move, so Apply cannot take the mark off frozen values', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    // The move was built and sent before the source went quiet, so it carries
    // the freshness of that earlier moment.
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['presence'],
    })
    controller.apply()

    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
      staleSources: ['presence'],
    })
  })

  it('clears the mark when the sources are current again', () => {
    const { controller, open } = makeController()
    open(
      [{ rowKey: 'a', slots: { name: 'old' }, staleSources: ['presence'] }],
      1,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: [],
    })

    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'old' },
      staleSources: [],
    })
  })

  it("carries the raw row's frozen sources onto the view row", () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {}, staleSources: ['connections'] },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )

    const rows = controller.rows.get()
    expect(rows[0]?.staleSources).toEqual(['connections'])
    // A row nobody said anything about carries the empty list, not undefined: the
    // views read the field on every row they draw.
    expect(rows[1]?.staleSources).toEqual([])
  })

  it('leaves a placeholder with no frozen sources of its own', () => {
    const { controller, open } = makeController()
    open(
      [{ rowKey: 'a', slots: {}, staleSources: ['connections'] }],
      1,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()

    // The record is gone; there are no values left whose freshness could be spoken of.
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.rows.get()[0]?.staleSources).toEqual([])
  })

  it("moves the view row's frozen sources on a mark, leaving its pending change up", () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['connections'],
    })

    expect(controller.rows.get()[0]?.staleSources).toEqual(['connections'])
    expect(controller.rows.get()[0]?.pending).toBe('move')
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: [],
    })

    expect(controller.rows.get()[0]?.staleSources).toEqual([])
    expect(controller.rows.get()[0]?.pending).toBe('move')
  })

  it('ignores a freshness mark for a row it is not showing', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'b',
      staleSources: ['presence'],
    })

    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'old' },
    })
  })

  it('gates every removal, the door a status row used to have being gone', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'stored' } },
        { rowKey: 'b', slots: { name: 'stored' } },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'deleted',
    })

    // Until HIL-820 a backend could declare a removal live and take the row out from
    // under the reader; the one row that needed it is a bar of its own now, so the gate
    // holds every removal and only the author's own echo walks past it.
    expect(controller.pendingCount.get()).toBe(1)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
  })

  it('applies a value that left the row where it stood, raising no badge', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })

    // Nothing moved, so there is nothing to hold: the row takes the value and is
    // marked as just changed, and no badge is raised for an Apply that would do
    // nothing (HIL-793).
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
    })
    expect(controller.rows.get()[0]?.highlighted).toBe(true)
  })

  it('applies edits immediately for the author and keeps the observer move until Apply', () => {
    const author = makeController()
    const observer = makeController()
    const opening = [
      { rowKey: 'a', slots: { name: 'Alpha' } },
      { rowKey: 'b', slots: { name: 'Beta' } },
      { rowKey: 'c', slots: { name: 'Gamma' } },
    ]
    author.open(opening, 3)
    observer.open(opening, 3)
    const names = (controller: TableViewportController<TableRow>) =>
      controller.rows.get().map((view) => view.row?.slots['name'])
    const move = {
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Zulu' } },
      position: 2,
    } as const
    author.controller.ingestDelta({ ...move, own: true })
    observer.controller.ingestDelta(move)
    expect(names(author.controller)).toEqual(['Alpha', 'Gamma', 'Zulu'])
    expect(author.controller.pendingCount.get()).toBe(0)
    expect(names(observer.controller)).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(observer.controller.rows.get()[1]?.pending).toBe('move')
    expect(observer.controller.pendingCount.get()).toBe(1)

    const update = {
      kind: 'row_updated',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Yankee' } },
    } as const
    author.controller.ingestDelta({ ...update, own: true })
    observer.controller.ingestDelta(update)
    expect(names(author.controller)).toEqual(['Alpha', 'Gamma', 'Yankee'])
    expect(author.controller.pendingCount.get()).toBe(0)
    expect(names(observer.controller)).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(observer.controller.rows.get()[1]?.pending).toBe('move')
    expect(observer.controller.pendingCount.get()).toBe(1)

    observer.controller.apply()
    expect(names(observer.controller)).toEqual(['Alpha', 'Gamma', 'Yankee'])
    expect(observer.controller.rows.get()[2]?.pending).toBeNull()
    expect(observer.controller.pendingCount.get()).toBe(0)

    observer.controller.ingestDelta({
      ...update,
      row: { rowKey: 'b', slots: { name: 'Zebra' } },
    })
    expect(names(observer.controller)).toEqual(['Alpha', 'Gamma', 'Zebra'])
    expect(observer.controller.pendingCount.get()).toBe(0)
  })

  it.each([
    {
      scenario: 'an in-place follow-up edit',
      edits: [
        {
          kind: 'row_moved',
          rowKey: 'a',
          row: { rowKey: 'a', slots: { name: 'Zulu' } },
          position: 2,
        },
        {
          kind: 'row_updated',
          rowKey: 'a',
          row: { rowKey: 'a', slots: { name: 'Zebra' } },
        },
        {
          kind: 'row_moved',
          rowKey: 'b',
          row: { rowKey: 'b', slots: { name: 'Yankee' } },
          position: 1,
        },
      ],
      expected: ['Gamma', 'Yankee', 'Zebra'],
    },
    {
      scenario: 'a row moving twice around another move',
      edits: [
        {
          kind: 'row_moved',
          rowKey: 'a',
          row: { rowKey: 'a', slots: { name: 'Zulu' } },
          position: 2,
        },
        {
          kind: 'row_moved',
          rowKey: 'b',
          row: { rowKey: 'b', slots: { name: 'Yankee' } },
          position: 1,
        },
        {
          kind: 'row_moved',
          rowKey: 'a',
          row: { rowKey: 'a', slots: { name: 'Aachen' } },
          position: 0,
        },
      ],
      expected: ['Aachen', 'Gamma', 'Yankee'],
    },
  ] as const)(
    'matches the author after one Apply with $scenario',
    ({ edits, expected }) => {
      const author = makeController()
      const observer = makeController()
      const opening = [
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
        { rowKey: 'c', slots: { name: 'Gamma' } },
      ]
      author.open(opening, 3)
      observer.open(opening, 3)
      for (const edit of edits) {
        author.controller.ingestDelta({ ...edit, own: true })
        observer.controller.ingestDelta(edit)
        expect(observer.controller.rows.get().map((view) => view.row)).toEqual(
          opening,
        )
      }

      expect(
        author.controller.rows.get().map((view) => view.row?.slots['name']),
      ).toEqual(expected)
      expect(author.controller.pendingCount.get()).toBe(0)
      expect(
        observer.controller.rows.get().map((view) => view.pending),
      ).toEqual(['move', 'move', null])
      expect(observer.controller.pendingCount.get()).toBe(2)

      observer.controller.apply()

      expect(observer.controller.rows.get().map((view) => view.row)).toEqual(
        author.controller.rows.get().map((view) => view.row),
      )
      expect(observer.controller.pendingCount.get()).toBe(0)
    },
  )

  it('holds a move until Apply, then puts the row in the slot the server named', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'first' } },
        { rowKey: 'b', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      3,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'last' } },
      position: 2,
    })

    // A move is movement under the reader: nothing changes until they ask for it.
    expect(controller.pendingCount.get()).toBe(1)
    expect(controller.rows.get()[0]?.pending).toBe('move')
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'a',
      'b',
      'c',
    ])

    controller.apply()
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'b',
      'c',
      'a',
    ])
    expect(controller.rows.get()[2]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'last' },
    })
    expect(controller.rows.get()[2]?.highlighted).toBe(true)
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('a move with no slot updates the row where it already stands', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'old' } },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.apply()

    // The table could not name a place, and an index nobody computed would move the
    // row away from the one a reload gives it.
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
    })

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'moved' } },
      position: 1,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'no destination' } },
    })
    controller.apply()

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'no destination' },
    })

    const appended = { rowKey: 'c', slots: {} }
    controller.ingestAppend(appended, 3, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: appended,
      position: 1,
    })
    controller.apply()

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'a',
      'b',
      'c',
    ])
  })

  it.each([false, true])(
    'keeps the fallback order when a departure is applied (own: %s)',
    (own) => {
      const { controller, open } = makeController()
      open(
        ['a', 'b', 'c', 'd'].map((rowKey) => ({ rowKey, slots: {} })),
        4,
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'move' } },
        position: 3,
      })
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'fallback' } },
      })
      controller.apply()
      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'a',
        'b',
        'c',
        'd',
      ])
      expect(controller.rows.get()[0]?.row?.slots['name']).toBe('fallback')

      if (own) {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'b',
          row: { rowKey: 'b', slots: { name: 'waiting' } },
        })
      }
      const published: number[] = []
      const stop = subscribeSignal(controller.rows, (rows) => {
        if (rows[1]?.placeholder) published.push(controller.pendingCount.get())
      })
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'b',
        reason: 'deleted',
        own,
      })
      if (!own) controller.apply()
      stop()
      expect(published[0]).toBe(0)
      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'a',
        'b',
        'c',
        'd',
      ])
      expect(controller.rows.get()[1]).toMatchObject({
        row: null,
        placeholder: true,
      })
      const placeholder = controller.rows.get()[1]
      expect(controller.pendingCount.get()).toBe(0)

      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'd',
        row: { rowKey: 'd', slots: { name: 'positioned' } },
        position: 0,
      })
      controller.apply()
      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'd',
        'b',
        'a',
        'c',
      ])
      expect(controller.rows.get()[1]).toEqual(placeholder)
      expect(controller.rows.get()[0]?.row?.slots['name']).toBe('positioned')
      expect(controller.rows.get()[2]?.row?.slots['name']).toBe('fallback')
      expect(controller.pendingCount.get()).toBe(0)
    },
  )

  it.each(['apply', 'own move'] as const)(
    'places an own move after known neighbors after a fallback settles by %s',
    (settle) => {
      const { controller, open } = makeController()
      const rows = ['a', 'b', 'c', 'd'].map((rowKey) => ({ rowKey, slots: {} }))
      open(rows, 4)
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'first A' } },
        position: 3,
      })
      const fallback = { rowKey: 'a', slots: { name: 'latest A' } }
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: fallback,
        own: settle === 'own move',
      })
      if (settle === 'apply') controller.apply()
      const keys = () => controller.rows.get().map((view) => view.rowKey)
      expect(keys()).toEqual(['a', 'b', 'c', 'd'])
      expect(controller.pendingCount.get()).toBe(0)

      const ownMove = (row: TableRow, position: number) =>
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: row.rowKey,
          row,
          position,
          own: true,
        })
      ownMove(rows[1], 2)

      expect(keys()).toEqual(['a', 'c', 'b', 'd'])
      expect(controller.rows.get()[0]?.row).toEqual(fallback)

      ownMove(fallback, 3)
      expect(keys()).toEqual(['c', 'b', 'd', 'a'])
      ownMove(rows[3], 2)
      expect(keys()).toEqual(['c', 'b', 'd', 'a'])

      controller.ingestDelta({ kind: 'row_moved', rowKey: 'a', row: fallback })
      controller.apply()
      open([fallback, rows[2], rows[1], rows[3]], 4)
      ownMove(rows[2], 0)
      expect(keys()).toEqual(['c', 'a', 'b', 'd'])
    },
  )

  it('applies positioned moves around unpositioned rows and departures', () => {
    const { controller, open } = makeController()
    open(
      ['a', 'b', 'c', 'd', 'e'].map((rowKey) => ({ rowKey, slots: {} })),
      5,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'first A' } },
      position: 4,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'latest A' } },
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'latest B' } },
      position: 2,
    })
    const occurrence = controller.rows.get()[3]?.occurrence
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'd',
      reason: 'deleted',
    })

    const published: Array<{ count: number; marked: string[] }> = []
    const stop = subscribeSignal(controller.rows, (rows) => {
      if (rows.some((row) => row.placeholder)) {
        published.push({
          count: controller.pendingCount.get(),
          marked: rows
            .filter((row) => row.pending !== null)
            .map((row) => row.rowKey),
        })
      }
    })
    controller.apply()
    stop()
    expect(published[0]).toBeDefined()
    for (const { count, marked } of published) {
      expect(count).toBe(marked.length)
      expect(marked).not.toContain('d')
    }

    const rows = controller.rows.get()
    expect(rows.map((row) => row.rowKey)).toEqual(['a', 'c', 'd', 'b', 'e'])
    expect(rows[0]?.row?.slots['name']).toBe('latest A')
    expect(rows[3]?.row?.slots['name']).toBe('latest B')
    expect(rows[2]).toMatchObject({ occurrence, row: null, placeholder: true })
    expect(controller.pendingCount.get()).toBe(0)
  })

  it.each([
    { first: true, position: 1, staleSources: [], pending: null },
    { first: false, position: 1, staleSources: [], pending: 'move' },
    { first: true, position: 0, staleSources: [], pending: 'move' },
    { first: true, position: 1, staleSources: ['presence'], pending: 'move' },
  ])(
    'clears only a full return to the displayed row and order ($first, $position, $staleSources)',
    ({ first, position, staleSources, pending }) => {
      const { controller, open } = makeController()
      open(
        [
          { rowKey: 'a', slots: { name: 'Alpha' } },
          { rowKey: 'b', slots: { name: 'Beta', first: true } },
          { rowKey: 'c', slots: { name: 'Gamma' } },
          { rowKey: 'd', slots: { name: 'Delta' } },
        ],
        4,
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'b',
        row: { rowKey: 'b', slots: { name: 'Zulu', first: false } },
        position: 3,
      })
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'd',
        reason: 'deleted',
      })
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'b',
        row: {
          rowKey: 'b',
          slots: { name: 'Beta', first },
          ...(staleSources.length > 0 ? { staleSources } : {}),
        },
        position,
      })

      expect(controller.rows.get()[1]).toMatchObject({
        row: { slots: { name: 'Beta', first: true } },
        pending,
      })
      expect(controller.rows.get()[3]?.pending).toBe('remove')
      expect(controller.pendingCount.get()).toBe(pending === null ? 1 : 2)
      controller.apply()
      const rows = controller.rows.get()
      expect(rows.map((row) => row.rowKey)).toEqual(
        position === 0 ? ['b', 'a', 'c', 'd'] : ['a', 'b', 'c', 'd'],
      )
      expect(rows[position]?.row?.slots['first']).toBe(first)
      expect(rows[position]?.staleSources).toEqual(staleSources)
      expect(rows[3]?.placeholder).toBe(true)
    },
  )

  it('keeps a returned move pending when the same rank now has different neighbors', () => {
    const { controller, open } = makeController()
    const rows = ['a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: {} }))
    const [, b, c] = rows
    open(rows, 3)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Zulu' } },
      position: 2,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: c,
      position: 0,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: b,
      position: 1,
    })

    expect(controller.rows.get().map((row) => row.pending)).toEqual([
      null,
      'move',
      'move',
    ])
    controller.apply()
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'c',
      'b',
      'a',
    ])
  })

  it.each([
    ['return', 'rows'],
    ['return', 'count'],
    ['remove', 'rows'],
    ['remove', 'count'],
  ] as const)(
    'clears an empty move when another row completes the order by %s (first subscriber: %s)',
    (completion, firstSubscriber) => {
      const { controller, open } = makeController()
      const a = { rowKey: 'a', slots: { name: 'Alpha' } }
      const b = { rowKey: 'b', slots: { name: 'Beta', first: true } }
      const c = { rowKey: 'c', slots: { name: 'Gamma' } }
      open([a, b, c], 3)
      const occurrence = controller.rows.get()[2]?.occurrence
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'b',
        row: { rowKey: 'b', slots: { name: 'Zulu', first: false } },
        position: 2,
      })
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'c',
        row: { rowKey: 'c', slots: { name: 'Aachen' } },
        position: 0,
      })
      controller.ingestDelta({ kind: 'row_updated', rowKey: 'b', row: b })
      const visible = () =>
        controller.rows.get().map((view) => [view.row, view.pending])
      expect(visible()).toEqual([
        [a, null],
        [b, 'move'],
        [c, 'move'],
      ])

      const read = () => {
        const rows = controller.rows.get()
        return {
          pending: rows.flatMap((view) =>
            view.pending === null
              ? []
              : [[view.rowKey, view.pending, view.removal]],
          ),
          departed: rows.find((view) => view.placeholder)?.occurrence ?? null,
          count: controller.pendingCount.get(),
          live: controller.live.get().top,
        }
      }
      const published: ReturnType<typeof read>[] = []
      const record = () => published.push(read())
      const signals =
        firstSubscriber === 'rows'
          ? ([controller.rows, controller.pendingCount] as const)
          : ([controller.pendingCount, controller.rows] as const)
      const unsubscribe = signals.map((signal) =>
        subscribeSignal<unknown>(signal, record),
      )
      if (completion === 'return') {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'c',
          row: c,
          position: 2,
        })
        expect(visible()).toEqual([
          [a, null],
          [b, null],
          [c, null],
        ])
        expect(controller.pendingCount.get()).toBe(0)
        expect(published.length).toBeGreaterThan(0)
        for (const snapshot of published) {
          expect(snapshot).toEqual({
            pending: [],
            departed: null,
            count: 0,
            live: null,
          })
        }
      } else {
        controller.ingestDelta({
          kind: 'row_removed',
          rowKey: 'c',
          reason: 'deleted',
        })
        expect(visible()).toEqual([
          [a, null],
          [b, null],
          [c, 'remove'],
        ])
        expect(controller.pendingCount.get()).toBe(1)
        const leaving = {
          pending: [['c', 'remove', 'deleted']],
          departed: null,
          count: 1,
          live: 'pending',
        }
        expect(published.length).toBeGreaterThan(0)
        for (const snapshot of published) expect(snapshot).toEqual(leaving)
        published.length = 0
        controller.apply()
        const firstDeparted = published.findIndex(
          ({ departed }) => departed !== null,
        )
        expect(firstDeparted).toBeGreaterThanOrEqual(0)
        for (const snapshot of published.slice(0, firstDeparted)) {
          expect(snapshot).toEqual(leaving)
        }
        for (const snapshot of published.slice(firstDeparted)) {
          expect(snapshot).toEqual({
            pending: [],
            departed: occurrence,
            count: 0,
            live: null,
          })
        }
        expect(visible()).toEqual([
          [a, null],
          [b, null],
          [null, null],
        ])
        expect(controller.rows.get()[2]).toMatchObject({
          occurrence,
          placeholder: true,
          removal: 'deleted',
        })
        expect(controller.pendingCount.get()).toBe(0)
      }
      for (const stop of unsubscribe) stop()
    },
  )

  it('applies a row that moved out of the window as a placeholder', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'moved_out',
    })
    expect(controller.rows.get()[0]?.pending).toBe('remove')

    controller.apply()
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.rows.get()).toHaveLength(2)
  })

  it('applies a removal as a placeholder in its slot', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()

    const rows = controller.rows.get()
    expect(rows).toHaveLength(2) // layout not collapsed
    expect(rows[0]).toEqual({
      rowKey: 'a',
      occurrence: 1,
      row: null,
      placeholder: true,
      pending: null,
      removal: 'deleted',
      highlighted: false,
      selected: false,
      expanded: false,
      expandable: false,
      refused: false,
      rowMessage: null,
      staleSources: [],
    })
    expect(rows[1]?.placeholder).toBe(false)
  })

  it('keeps each removal reason on the waiting row and its placeholder', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'deleted', slots: {} },
        { rowKey: 'moved', slots: {} },
        { rowKey: 'left', slots: {} },
      ],
      3,
      true,
      null,
      null,
    )

    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'deleted',
      reason: 'deleted',
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'moved',
      reason: 'moved_out',
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'left',
      reason: 'left_set',
    })

    expect(controller.rows.get().map((row) => row.removal)).toEqual([
      'deleted',
      'moved_out',
      'left_set',
    ])

    controller.apply()

    expect(controller.rows.get().map((row) => row.removal)).toEqual([
      'deleted',
      'moved_out',
      'left_set',
    ])
    expect(controller.rows.get().every((row) => row.placeholder)).toBe(true)
  })

  it('retains a window whose last live row leaves an empty set on Apply', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestCount(0, true)

    controller.apply()

    expect(controller.rows.get()).toEqual([
      {
        rowKey: 'a',
        occurrence: 1,
        row: null,
        placeholder: true,
        pending: null,
        removal: 'deleted',
        highlighted: false,
        selected: false,
        expanded: false,
        expandable: false,
        refused: false,
        rowMessage: null,
        staleSources: [],
      },
    ])
    expect(controller.frame.body.get()).toBe('rows')
  })

  it('retains departed slots when a searched set reaches zero', () => {
    const { controller, open } = makeController()
    controller.setSearch('nightly')
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
    })
    controller.ingestCount(0, true)

    controller.apply()

    expect(controller.rows.get()).toEqual([
      {
        rowKey: 'a',
        occurrence: 1,
        row: null,
        placeholder: true,
        pending: null,
        removal: 'left_set',
        highlighted: false,
        selected: false,
        expanded: false,
        expandable: false,
        refused: false,
        rowMessage: null,
        staleSources: [],
      },
    ])
    expect(controller.frame.body.get()).toBe('rows')
  })

  it('retains departed slots when a zero count arrives after Apply', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()
    expect(controller.rows.get()[0]?.placeholder).toBe(true)

    controller.ingestCount(0, true)

    expect(controller.rows.get()).toEqual([
      {
        rowKey: 'a',
        occurrence: 1,
        row: null,
        placeholder: true,
        pending: null,
        removal: 'deleted',
        highlighted: false,
        selected: false,
        expanded: false,
        expandable: false,
        refused: false,
        rowMessage: null,
        staleSources: [],
      },
    ])
    expect(controller.frame.body.get()).toBe('rows')
  })

  it('keeps a window of placeholders while the set still has rows', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 3, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'moved_out',
    })

    controller.apply()

    expect(controller.rows.get()[0]).toMatchObject({
      occurrence: 1,
      placeholder: true,
      removal: 'moved_out',
    })
    expect(controller.frame.body.get()).toBe('rows')
  })

  it('keeps work, its report and the filter condition while zero clears row marks', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: {
        columns: [],
        bulkActions: [
          {
            key: 'delete',
            label: 'Delete',
            refusalTitle: "Couldn't delete",
            run: () => {
              throw new Error('not called')
            },
          },
        ],
      },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: {} }],
      1,
      true,
      { id: 1 },
      { id: 1 },
      10,
      undefined,
      {},
      [],
      5,
    )
    controller.selectAllByFilter()
    controller.expandRow('a', true)
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 1,
      total: 2,
    })
    controller.ingestBulkReport({
      progressKey: 'delete-1',
      touched: 1,
      untouched: [],
      untouchedOmitted: 0,
    })
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestCount(0, true)

    controller.apply()

    expect(controller.rows.get()).toEqual([
      {
        rowKey: 'a',
        occurrence: 1,
        row: null,
        placeholder: true,
        pending: null,
        removal: 'deleted',
        highlighted: false,
        selected: false,
        expanded: false,
        expandable: false,
        refused: false,
        rowMessage: null,
        staleSources: [],
      },
    ])
    expect(controller.rowsBefore.get()).toBe(0)
    expect(controller.selection.target.get()).toEqual({
      kind: 'filter',
      filter: {},
    })
    expect(controller.selection.count.get()).toBe(0)
    expect(controller.selection.header.get()).toBe('none')
    expect(controller.announced.get().total).toBe(0)
    expect(controller.progress.table.get()?.progressKey).toBe('nightly')
    expect(controller.bulk.report.get()?.progressKey).toBe('delete-1')
  })

  it('keeps an unknown window place unknown when it converges', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestCount(0, true)
    controller.apply()

    expect(controller.rowsBefore.get()).toBeNull()
  })

  it('appends after retained placeholders when the empty set gains a row', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestCount(0, true)
    controller.apply()

    controller.ingestAppend({ rowKey: 'b', slots: {} }, 1, true, null, null)

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.rows.get()[1]?.placeholder).toBe(false)
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 1,
      totalCount: 1,
    })
  })

  it('applies a live count update at once without pending', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestCount(5, true)

    expect(controller.frame.footer.get().totalCount).toBe(5)
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('counts an announced row under its place and takes its counts', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestAnnounce('c', 'inside', 3, true)

    expect(controller.announced.get()).toEqual({
      above: 1,
      inside: 1,
      total: 2,
    })
    expect(controller.frame.footer.get().totalCount).toBe(3)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('counts a row announced twice once, wherever the repeat places it', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestAnnounce('b', 'inside', 2, true)

    expect(controller.announced.get()).toEqual({
      above: 1,
      inside: 0,
      total: 1,
    })
  })

  it('takes back an announced row from either place, leaving the count alone', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestAnnounce('c', 'inside', 3, true)
    controller.ingestCount(1, true)

    controller.ingestUnannounce('b')
    controller.ingestUnannounce('c')

    expect(controller.announced.get()).toEqual({
      above: 0,
      inside: 0,
      total: 0,
    })
    expect(controller.frame.footer.get().totalCount).toBe(1)
  })

  it('moves nothing when the same row is taken back twice', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)
    controller.ingestAnnounce('c', 'above', 3, true)
    controller.ingestUnannounce('b')
    const after = controller.announced.get()

    controller.ingestUnannounce('b')

    expect(controller.announced.get()).toBe(after)
    expect(after).toEqual({ above: 1, inside: 0, total: 1 })
  })

  it('drops a row it was never told about without touching the strip', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)
    const before = controller.announced.get()

    controller.ingestUnannounce('x')

    // The same object, not an equal one: the signal was not rebuilt, so its readers
    // were not woken by a delete that changes nothing on the strip.
    expect(controller.announced.get()).toBe(before)
    expect(before).toEqual({ above: 1, inside: 0, total: 1 })
    expect(controller.frame.footer.get().totalCount).toBe(2)
  })

  it('forgets what was announced when any window arrives', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAnnounce('b', 'above', 2, true)

    // The window nobody asked for: a refresh, or a re-subscribe after a broken socket.
    controller.ingestWindow(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
      10,
    )

    expect(controller.announced.get()).toEqual({
      above: 0,
      inside: 0,
      total: 0,
    })
  })

  it('shows what was announced by asking for the window again at the same address', () => {
    const { controller, sent, open } = makeController()
    // Three pages of ten, so the page the reader is standing on is one it can stand on.
    open([{ rowKey: 'a', slots: {} }], 25, true, null, null)
    controller.setPage(2)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestAnnounce('b', 'above', 26, true)
    const before = sent.length

    controller.show()

    expect(controller.announced.get().total).toBe(0)
    expect(controller.pendingCount.get()).toBe(0)
    expect(sent).toHaveLength(before + 1)
    expect(sent[sent.length - 1]?.pageIndex).toBe(2)
  })

  it('appends a live tail row at once and bumps the total', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestAppend({ rowKey: 'b', slots: {} }, 2, true, null, null)

    const rows = controller.rows.get()
    expect(rows.map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.frame.footer.get().totalCount).toBe(2)
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('inserts the author own new row at the position the server computed', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestOwnCreate(
      { rowKey: 'b', slots: {} },
      1,
      3,
      true,
      null,
      null,
      'req-1',
    )

    const rows = controller.rows.get()
    expect(rows.map((row) => row.rowKey)).toEqual(['a', 'b', 'c'])
    expect(controller.frame.footer.get().totalCount).toBe(3)
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.ownCreateRequestId.get()).toBe('req-1')
  })

  it('keeps the window at its page size, dropping what the insert pushes past the end', () => {
    const { controller, open } = makeController(2)
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestOwnCreate(
      { rowKey: 'b', slots: {} },
      1,
      3,
      true,
      null,
      null,
    )

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.frame.footer.get().totalCount).toBe(3)
  })

  it('an evicted row takes its pending change and its placeholder with it', () => {
    const { controller, open } = makeController(2)
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'edited' } },
    })
    expect(controller.pendingCount.get()).toBe(1)

    controller.ingestOwnCreate(
      { rowKey: 'b', slots: {} },
      1,
      3,
      true,
      null,
      null,
    )

    // 'c' left the window, so the change waiting on it is no longer anyone's to apply.
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
  })

  it('evicts the delivered tail on own create, keeping its other live neighbors', () => {
    const { controller, open } = makeController(3)
    open(
      ['a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: {} })),
      3,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Zulu' } },
      position: 2,
    })
    controller.ingestOwnCreate(
      { rowKey: 'x', slots: {} },
      0,
      4,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Updated C' } },
    })

    const rows = controller.rows.get()
    expect(rows.map((row) => row.rowKey)).toEqual(['x', 'b', 'c'])
    expect(rows[2]?.row?.slots['name']).toBe('Updated C')
    expect(controller.pendingCount.get()).toBe(0)
  })

  it.each([false, true])(
    'evicts the delivered top of a Back window (new request pending: %s)',
    (requestPending) => {
      const { controller, open } = makeController(3)
      const rows = (keys: string[]) =>
        keys.map((rowKey) => ({ rowKey, slots: {} }))
      open(rows(['a', 'b', 'c']), 12)
      controller.setPage(2)
      controller.ingestWindow(
        rows(['g', 'h', 'i']),
        12,
        true,
        { id: 7 },
        { id: 9 },
        3,
        6,
        undefined,
        { hasRowsBefore: true, hasRowsAfter: true },
      )
      controller.prevPage()
      controller.ingestWindow(
        rows(['d', 'e', 'f']),
        12,
        true,
        { id: 4 },
        { id: 6 },
        3,
        3,
        undefined,
        { hasRowsBefore: true, hasRowsAfter: true },
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'e',
        row: { rowKey: 'e', slots: { name: 'Aardvark' } },
        position: 0,
      })
      if (requestPending) controller.nextPage()
      controller.ingestOwnCreate(
        { rowKey: 'x', slots: {} },
        1,
        13,
        true,
        { id: 4 },
        { id: 6 },
      )

      expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
        'd',
        'x',
        'f',
      ])
      expect(controller.pendingCount.get()).toBe(0)
    },
  )

  it('uses the delivered capacity for own create while a departure still waits', () => {
    const { controller, open } = makeController(3)
    open(
      ['a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: {} })),
      3,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'deleted',
    })
    controller.ingestOwnCreate(
      { rowKey: 'x', slots: {} },
      1,
      3,
      true,
      null,
      null,
    )

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'a',
      'b',
      'x',
      'c',
    ])
    expect(controller.rows.get()[1]?.pending).toBe('remove')
    controller.apply()
    expect(controller.rows.get()[1]).toMatchObject({
      row: null,
      placeholder: true,
    })
  })

  it('reads a late delta on its delivered basis until the tracked refusal arrives', () => {
    const { controller, open, sent } = makeController()
    open(
      ['a', 'b', 'c', 'd'].map((rowKey) => ({ rowKey, slots: {} })),
      4,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Zulu' } },
      position: 3,
    })
    controller.setSearch('older')
    const older = sent.at(-1)?.requestId
    controller.setSearch('latest')
    const latest = sent.at(-1)?.requestId
    expect(older).toEqual(expect.any(String))
    expect(latest).toEqual(expect.any(String))
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Yankee' } },
      position: 2,
    })
    controller.ingestRefusal('internal_error', older)
    expect(controller.pendingCount.get()).toBe(1)
    expect(controller.frame.refusal.get()).toBeNull()
    controller.apply()
    const rows = controller.rows.get()
    expect(rows.findIndex((row) => row.rowKey === 'b')).toBeGreaterThan(
      rows.findIndex((row) => row.rowKey === 'd'),
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'd',
      row: { rowKey: 'd', slots: { name: 'Late' } },
    })
    const published: Array<[number, number]> = []
    const stop = subscribeSignal(controller.rows, (rows) =>
      published.push([rows.length, controller.pendingCount.get()]),
    )
    controller.ingestRefusal('internal_error', latest)
    stop()
    expect(published.find(([size]) => size === 0)).toEqual([0, 0])
    expect(controller.frame.refusal.get()).not.toBeNull()
    expect(controller.rows.get()).toEqual([])
  })

  it('an own create clears the tombstone a reused row key left in the window', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'theme', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    // The row is deleted and its removal applied, so a placeholder stands in its slot.
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'theme',
      reason: 'deleted',
      own: true,
    })
    expect(controller.rows.get()[1]?.placeholder).toBe(true)

    // The same key is created again. The server forgot the deleted row, so it sends
    // this as an own create rather than as an update.
    controller.ingestOwnCreate(
      { rowKey: 'theme', slots: { name: 'dark' } },
      1,
      2,
      true,
      null,
      null,
    )

    const rows = controller.rows.get()
    expect(rows.map((row) => row.rowKey)).toEqual(['a', 'theme'])
    expect(rows[1]?.placeholder).toBe(false)
    expect(rows[1]?.row).toEqual({ rowKey: 'theme', slots: { name: 'dark' } })
  })

  it('an own create with no action behind it reports no request id', () => {
    const { controller, open } = makeController()
    open([], 0, true, null, null)
    controller.ingestOwnCreate(
      { rowKey: 'a', slots: {} },
      0,
      1,
      true,
      null,
      null,
      null,
    )

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    expect(controller.ownCreateRequestId.get()).toBeNull()
  })

  it('ignores a delta for a row outside the window', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'z',
      row: { rowKey: 'z', slots: {} },
      position: 0,
    })

    expect(controller.pendingCount.get()).toBe(0)
  })

  it('discards pending when the window changes', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    expect(controller.pendingCount.get()).toBe(1)

    controller.setSearch('x')
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('applies a server-tagged own change at once, with no pre-mark', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    // The backend tags the delta `own` for the author connection; the client keeps
    // no per-row mark and simply trusts it.
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
      own: true,
    })

    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
    })
  })

  it('a server-tagged own change resolves a pending change racing on the same row', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    // A concurrent change for the same row lands first as pending (not own)...
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'other' } },
    })
    expect(controller.pendingCount.get()).toBe(1)
    // ...then the server tags this tab as the winning author, so it applies at once
    // and clears the pending — the race a client-side row-key mark left open is gone.
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'mine' } },
      own: true,
    })

    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'mine' },
    })
  })

  it('takes the queued slot zero when the author updates a pending move', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
      ],
      2,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Able' } },
      position: 0,
    })
    expect(controller.rows.get()[1]?.pending).toBe('move')
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Aaron' } },
      own: true,
    })

    expect(controller.rows.get().map((view) => view.rowKey)).toEqual(['b', 'a'])
    expect(controller.rows.get()[0]?.row?.slots['name']).toBe('Aaron')
    expect(controller.rows.get()[0]?.pending).toBeNull()
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('places an own update at its queued rank using the neighbor that returned', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
        { rowKey: 'c', slots: { name: 'Gamma' } },
        { rowKey: 'd', slots: { name: 'Omega' } },
      ],
      4,
    )
    for (const [rowKey, name, position] of [
      ['b', 'Zulu', 3],
      ['b', 'Bravo', 1],
      ['a', 'Yankee', 3],
      ['c', 'Baker', 0],
    ] as const) {
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey,
        row: { rowKey, slots: { name } },
        position,
      })
    }
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Babel' } },
      own: true,
    })
    expect(
      controller.rows
        .get()
        .map((view) => [view.row?.slots['name'], view.pending]),
    ).toEqual([
      ['Alpha', 'move'],
      ['Babel', null],
      ['Beta', 'move'],
      ['Omega', null],
    ])
    controller.apply()
    expect(
      controller.rows.get().map((view) => view.row?.slots['name']),
    ).toEqual(['Babel', 'Bravo', 'Omega', 'Yankee'])
  })

  it.each(['move', 'create'] as const)(
    'places a late own %s before the conflicting neighbors of an outgoing window',
    (action) => {
      const { controller, open } = makeController(5)
      open(
        [
          { rowKey: 'a', slots: { name: 'Alpha' } },
          { rowKey: 'b', slots: { name: 'Beta' } },
          { rowKey: 'c', slots: { name: 'Gamma' } },
          { rowKey: 'd', slots: { name: 'Omega' } },
        ],
        4,
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'Yankee' } },
        position: 3,
      })
      expect(controller.pendingCount.get()).toBe(1)
      controller.setSearch('another window')
      expect(controller.pendingCount.get()).toBe(0)

      if (action === 'move') {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'c',
          row: { rowKey: 'c', slots: { name: 'Baker' } },
          position: 0,
          own: true,
        })
      } else {
        controller.ingestOwnCreate(
          { rowKey: 'x', slots: { name: 'Baker' } },
          0,
          5,
          true,
          { name: 'Baker' },
          { name: 'Yankee' },
        )
      }

      const rows = controller.rows.get()
      expect(
        rows.map((view) => [view.rowKey, view.row?.slots['name']]),
      ).toEqual([
        [action === 'move' ? 'c' : 'x', 'Baker'],
        ['a', 'Alpha'],
        ['b', 'Beta'],
        ...(action === 'create' ? [['c', 'Gamma']] : []),
        ['d', 'Omega'],
      ])
      expect(controller.pendingCount.get()).toBe(0)
    },
  )

  it('keeps a late own move in place when an unpositioned row can change the side of the block', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'e', slots: { name: 'Aardvark' } },
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
        { rowKey: 'c', slots: { name: 'Gamma' } },
        { rowKey: 'd', slots: { name: 'Omega' } },
        { rowKey: 'g', slots: { name: 'Zebra' } },
      ],
      6,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Yankee' } },
      position: 4,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'g',
      row: { rowKey: 'g', slots: {} },
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'e',
      row: { rowKey: 'e', slots: { name: 'Zulu' } },
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'g',
      reason: 'deleted',
      own: true,
    })
    const placeholder = controller.rows.get().at(-1)
    expect(placeholder).toMatchObject({ rowKey: 'g', placeholder: true })
    expect(controller.pendingCount.get()).toBe(2)
    controller.setSearch('another window')

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Bravo' } },
      position: 1,
      own: true,
    })

    const rows = controller.rows.get()
    expect(rows.at(-1)).toEqual(placeholder)
    expect(rows.map((view) => [view.rowKey, view.row?.slots['name']])).toEqual([
      ['e', 'Aardvark'],
      ['a', 'Alpha'],
      ['b', 'Beta'],
      ['c', 'Bravo'],
      ['d', 'Omega'],
      ['g', undefined],
    ])
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('publishes a late own edit in its current slot when a departed neighbor left the order uncertain', () => {
    const { controller, open, sent } = makeController(10, [
      { field: 'name', direction: 'asc' },
    ])
    open(
      [
        { rowKey: 'e', slots: { name: 'Aardvark' } },
        { rowKey: 's', slots: { name: 'Able' } },
        { rowKey: 'p', slots: { name: 'Acorn' } },
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
        { rowKey: 'c', slots: { name: 'Gamma' } },
        { rowKey: 'd', slots: { name: 'Omega' } },
        { rowKey: 't', slots: { name: 'Zulu' } },
        { rowKey: 'g', slots: { name: 'Zzz' } },
      ],
      9,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Yankee' } },
      position: 6,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'p',
      row: { rowKey: 'p', slots: { name: 'Yonder' } },
      position: 6,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'g',
      row: { rowKey: 'g', slots: {} },
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'e',
      row: { rowKey: 'e', slots: { name: 'Zzzz' } },
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'g',
      reason: 'deleted',
      own: true,
    })
    const placeholder = controller.rows.get().at(-1)
    expect(placeholder).toMatchObject({
      rowKey: 'g',
      row: null,
      placeholder: true,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'p',
      row: { rowKey: 'p', slots: { name: 'Bongo' } },
      position: 2,
    })
    controller.setSearch('another window')
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'e',
      reason: 'deleted',
    })

    const published: Array<{
      rows: ReturnType<typeof controller.rows.get>
      pending: number
    }> = []
    const stop = subscribeSignal(controller.rows, (rows) =>
      published.push({ rows, pending: controller.pendingCount.get() }),
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Birch' } },
      position: 2,
      own: true,
    })
    stop()

    const first = published[0]
    expect(
      first?.rows.map((view) => [
        view.rowKey,
        view.row?.slots['name'],
        view.pending,
      ]),
    ).toEqual([
      ['e', 'Aardvark', 'remove'],
      ['s', 'Able', null],
      ['p', 'Acorn', null],
      ['a', 'Alpha', null],
      ['b', 'Beta', null],
      ['c', 'Birch', null],
      ['d', 'Omega', null],
      ['t', 'Zulu', null],
      ['g', undefined, null],
    ])
    expect(first?.rows.at(-1)).toEqual(placeholder)
    expect(first?.pending).toBe(1)

    const beforeApply = controller.rows.get()
    controller.apply()
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: 'e',
      row: null,
      placeholder: true,
    })
    expect(controller.rows.get().slice(1)).toEqual(beforeApply.slice(1))
    expect(controller.pendingCount.get()).toBe(0)

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'p',
      row: { rowKey: 'p', slots: { name: 'Bikini' } },
      position: 2,
      own: true,
    })
    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      'e',
      's',
      'p',
      'a',
      'b',
      'c',
      'd',
      't',
      'g',
    ])
    expect(controller.rows.get()[2]?.row?.slots['name']).toBe('Bikini')

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Aback' } },
      position: 0,
      own: true,
    })
    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      'e',
      'c',
      's',
      'p',
      'a',
      'b',
      'd',
      't',
      'g',
    ])
    expect(controller.rows.get()[1]?.row?.slots['name']).toBe('Aback')

    const acceptedRows = [
      { rowKey: 'c', slots: { name: 'Aback' } },
      { rowKey: 's', slots: { name: 'Able' } },
      { rowKey: 'b', slots: { name: 'Beta' } },
      { rowKey: 'p', slots: { name: 'Bikini' } },
      { rowKey: 'd', slots: { name: 'Omega' } },
      { rowKey: 'a', slots: { name: 'Yankee' } },
      { rowKey: 't', slots: { name: 'Zulu' } },
    ]
    const requestId = sent.at(-1)?.requestId
    expect(requestId).toEqual(expect.any(String))
    controller.ingestWindow(
      acceptedRows,
      7,
      true,
      null,
      null,
      10,
      null,
      requestId,
    )
    expect(controller.rows.get().map((view) => view.row)).toEqual(acceptedRows)

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Bichon' } },
      position: 2,
      own: true,
    })
    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      's',
      'b',
      'c',
      'p',
      'd',
      'a',
      't',
    ])
  })

  describe('proof of the delivered order', () => {
    const nameOrder: TableSortOrder = [{ field: 'name', direction: 'asc' }]
    const named = (rowKey: string, name: string) => ({
      rowKey,
      slots: { name },
    })
    const moved = (
      rowKey: string,
      name: string,
      position?: number,
      own = false,
    ) => ({
      kind: 'row_moved' as const,
      rowKey,
      row: named(rowKey, name),
      ...(position === undefined ? {} : { position }),
      own,
    })
    const removed = (rowKey: string, own = false) => ({
      kind: 'row_removed' as const,
      rowKey,
      reason: 'deleted' as const,
      own,
    })
    const withoutSortValue = {
      kind: 'row_moved' as const,
      rowKey: 'g',
      row: { rowKey: 'g', slots: {} },
    }

    function firstPublication(
      controller: TableViewportController<TableRow>,
      deliver: () => void,
    ) {
      const read = (rows: ReturnType<typeof controller.rows.get>) => ({
        views: rows.map((view) => [
          view.rowKey,
          view.row?.slots['name'] ?? null,
          view.pending,
        ]),
        pending: controller.pendingCount.get(),
        placeholders: rows.filter((view) => view.placeholder),
      })
      const before = controller.rows.get()
      let first: ReturnType<typeof read> | undefined
      let unchanged: ReturnType<typeof read> | undefined
      const stop = subscribeSignal(controller.rows, (rows) => {
        // Selection and highlighting can notify without changing the window.
        if (
          rows.length !== before.length ||
          rows.some((view, index) => {
            const previous = before[index]
            return (
              view.rowKey !== previous.rowKey ||
              view.row !== previous.row ||
              view.pending !== previous.pending
            )
          })
        ) {
          first ??= read(rows)
        } else {
          unchanged ??= read(rows)
        }
      })
      try {
        deliver()
      } finally {
        stop()
      }

      return first ?? unchanged
    }

    function withUnpositionedNeighbor(pBeforeB = false) {
      const { controller, open } = makeController(10, nameOrder)
      const b = named('b', 'Beta')
      const p = named('p', pBeforeB ? 'P' : 'Daisy')
      const rows = [
        named('e', 'Aardvark'),
        named('s', 'Able'),
        ...(pBeforeB ? [p, b] : [b, p]),
        named('c', 'Gamma'),
        named('t', 'Zulu'),
        named('g', 'Zzz'),
      ]
      open(rows, rows.length)
      controller.ingestDelta(moved('p', 'Yonder', 4))
      controller.ingestDelta(withoutSortValue)
      controller.ingestDelta(moved('e', 'Zzzz'))
      controller.ingestDelta(removed('g', true))

      return controller
    }

    function withOutgoingMoves(search: boolean) {
      const { controller, open } = makeController(10, nameOrder, true)
      const rows = [
        named('e', 'Aardvark'),
        named('s', 'Able'),
        named('p', 'Acorn'),
        named('a', 'Alpha'),
        named('b', 'Beta'),
        named('c', 'Gamma'),
        named('d', 'Omega'),
        named('t', 'Zulu'),
        named('g', 'Zzz'),
      ]
      open(rows, rows.length)
      controller.ingestDelta(moved('a', 'Yankee', 6))
      controller.ingestDelta(moved('p', 'Yonder', 6))
      controller.ingestDelta(withoutSortValue)
      controller.ingestDelta(moved('e', 'Zzzz'))
      controller.ingestDelta(removed('g', true))
      controller.ingestDelta(moved('p', 'Bongo', 2))
      if (search) controller.setSearch('another window')
      controller.ingestDelta(removed('e'))

      return controller
    }

    it.each(['move', 'update'] as const)(
      'preserves the own slot when the first ranked %s leaves its side of Beta uncertain',
      (echo) => {
        const controller = withUnpositionedNeighbor()
        const placeholder = controller.rows.get().at(-1)
        if (echo === 'update') controller.ingestDelta(moved('p', 'Bongo', 2))

        const first = firstPublication(controller, () => {
          controller.ingestDelta(
            echo === 'move'
              ? moved('p', 'Bongo', 2, true)
              : {
                  kind: 'row_updated',
                  rowKey: 'p',
                  row: { rowKey: 'p', slots: { name: 'Bongo', edited: true } },
                  own: true,
                },
          )
        })

        expect(first).toEqual({
          views: [
            ['e', 'Aardvark', 'move'],
            ['s', 'Able', null],
            ['b', 'Beta', null],
            ['p', 'Bongo', null],
            ['c', 'Gamma', null],
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: 1,
          placeholders: [placeholder],
        })
      },
    )

    it('moves Baker only as far as the proven edge of a closed interval', () => {
      const { controller, open } = makeController(10, nameOrder)
      open(
        [
          named('e', 'Aardvark'),
          named('p', 'Abe'),
          named('s', 'Able'),
          named('b', 'Beta'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
          named('g', 'Zzz'),
        ],
        7,
      )
      controller.ingestDelta(moved('p', 'Yonder', 4))
      controller.ingestDelta(withoutSortValue)
      controller.ingestDelta(moved('e', 'Aardwolf'))
      controller.ingestDelta(removed('g', true))
      const placeholder = controller.rows.get().at(-1)

      const first = firstPublication(controller, () => {
        controller.ingestDelta(moved('p', 'Baker', 2, true))
      })
      expect(first).toEqual({
        views: [
          ['e', 'Aardvark', 'move'],
          ['s', 'Able', null],
          ['p', 'Baker', null],
          ['b', 'Beta', null],
          ['c', 'Gamma', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 1,
        placeholders: [placeholder],
      })
    })

    it('keeps the shown side of Beta on an own update after reselecting for an add', () => {
      const controller = withUnpositionedNeighbor()
      controller.ingestDelta(moved('p', 'Bongo', 2))
      controller.ingestDelta(removed('e', true))
      const placeholders = controller.rows
        .get()
        .filter((view) => view.placeholder)

      const created = firstPublication(controller, () => {
        controller.ingestOwnCreate(
          named('x', 'Aaa'),
          0,
          6,
          true,
          { name: 'Aaa' },
          { name: 'Zulu' },
        )
      })
      expect(created).toEqual({
        views: [
          ['e', null, null],
          ['x', 'Aaa', null],
          ['s', 'Able', null],
          ['b', 'Beta', null],
          ['p', 'Daisy', 'move'],
          ['c', 'Gamma', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 1,
        placeholders,
      })

      const updated = firstPublication(controller, () => {
        controller.ingestDelta({
          kind: 'row_updated',
          rowKey: 'p',
          row: named('p', 'Bork'),
          own: true,
        })
      })
      expect(updated).toEqual({
        views: [
          ['e', null, null],
          ['x', 'Aaa', null],
          ['s', 'Able', null],
          ['b', 'Beta', null],
          ['p', 'Bork', null],
          ['c', 'Gamma', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 0,
        placeholders,
      })
    })

    const updated = (rowKey: string, name: string) => ({
      kind: 'row_updated' as const,
      rowKey,
      row: named(rowKey, name),
    })

    it.each([false, true])(
      'recovers the refused sorted window before any Reset reply (Reset in flight: %s)',
      (resetInFlight) => {
        const { controller, open, sent } = makeController()
        const rows = [
          named('e', 'Aardvark'),
          named('s', 'Able'),
          named('b', 'Beta'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
          named('g', 'Zzz'),
        ]
        open(rows, rows.length)
        controller.setOrder(nameOrder)
        const refused = sent.at(-1)?.requestId
        expect(refused).toEqual(expect.any(String))
        controller.ingestRefusal('internal_error', refused)
        expect(controller.rows.get()).toEqual([])
        expect(controller.lastAppliedWindowRequestId.get()).toBe(refused)
        expect(controller.acceptsWindowResponse(refused)).toBe(false)
        if (resetInFlight) controller.resetOrder()
        const reset = resetInFlight ? sent.at(-1)?.requestId : undefined

        controller.ingestWindow(rows, rows.length, true, null, null, 10)
        expect(controller.frame.refusal.get()).toBeNull()
        if (resetInFlight) {
          expect(reset).toEqual(expect.any(String))
          expect(controller.acceptsWindowResponse(reset)).toBe(true)
          controller.ingestRefusal('internal_error', refused)
          controller.ingestWindow([], 0, true, null, null, 10, null, refused)
          expect(controller.rows.get().map((view) => view.rowKey)).toEqual(
            rows.map((row) => row.rowKey),
          )
          expect(controller.frame.refusal.get()).toBeNull()
        }
        expect(controller.lastAppliedWindowRequestId.get()).toBe(refused)
        controller.ingestDelta(withoutSortValue)
        controller.ingestDelta(moved('e', 'Zzzz'))
        controller.ingestDelta(removed('g', true))
        const placeholder = controller.rows.get().at(-1)
        controller.ingestDelta(updated('e', 'Aardwolf'))

        const first = firstPublication(controller, () => {
          controller.ingestDelta(moved('c', 'Aaa', 0, true))
        })
        expect(first).toEqual({
          views: [
            ['c', 'Aaa', null],
            ['e', 'Aardwolf', null],
            ['s', 'Able', null],
            ['b', 'Beta', null],
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: 0,
          placeholders: [placeholder],
        })
        if (resetInFlight) {
          expect(controller.lastAppliedWindowRequestId.get()).toBe(refused)
          controller.ingestWindow(
            rows,
            rows.length,
            true,
            null,
            null,
            10,
            null,
            reset,
          )
          expect(controller.lastAppliedWindowRequestId.get()).toBe(reset)
          expect(controller.acceptsWindowResponse(reset)).toBe(false)
          expect(controller.rows.get().map((view) => view.rowKey)).toEqual(
            rows.map((row) => row.rowKey),
          )
        }
      },
    )

    it.each(['Add', 'move'] as const)(
      'confirms an independent index established by an exact %s after a reselect',
      (source) => {
        const controller = withUnpositionedNeighbor()
        controller.ingestDelta(moved('p', 'Bongo', 2))
        controller.ingestDelta(removed('e', true))
        controller.ingestOwnCreate(named('x', 'Aaa'), 0, 6, true, null, null)
        const key = source === 'Add' ? 'x' : 'p'
        if (source === 'move') {
          controller.ingestDelta(moved('p', 'Aab', 1, true))
          controller.ingestDelta(removed('x', true))
        }
        controller.ingestDelta({
          ...withoutSortValue,
          rowKey: 't',
          row: { rowKey: 't', slots: {} },
        })
        controller.ingestDelta(moved(key, 'Zzz', undefined, true))
        controller.ingestDelta(removed('t', true))
        const placeholders = controller.rows
          .get()
          .filter((view) => view.placeholder)
        controller.ingestDelta(updated(key, 'Aab'))

        expect(
          firstPublication(controller, () => {
            controller.ingestDelta(moved('s', 'Aaa', 0, true))
          }),
        ).toEqual({
          views: [
            ['e', null, null],
            ...(source === 'move' ? [['x', null, null]] : []),
            ['s', 'Aaa', null],
            [key, 'Aab', null],
            ['b', 'Beta', null],
            ...(source === 'Add' ? [['p', 'Daisy', 'move']] : []),
            ['c', 'Gamma', null],
            ['t', null, null],
            ['g', null, null],
          ],
          pending: source === 'Add' ? 1 : 0,
          placeholders,
        })
      },
    )

    it('keeps the own slot when the same Add can conceal either order of the old rows', () => {
      const { controller, open } = makeController(10, [
        { field: 'priority', direction: 'asc' },
      ])
      open(
        [
          named('b', 'Beta'),
          named('p', 'Daisy'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
        ],
        4,
      )
      // Both server lists (X/B/P/C/T and X/P/B/C/T) produce this same stream.
      controller.ingestOwnCreate(
        named('x', 'Aaa'),
        0,
        5,
        true,
        { priority: 10 },
        { priority: 60 },
      )
      expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
        'x',
        'b',
        'p',
        'c',
        't',
      ])
      controller.ingestDelta({
        ...withoutSortValue,
        rowKey: 't',
        row: { rowKey: 't', slots: {} },
      })
      controller.ingestDelta(moved('p', 'Zzz', undefined, true))
      controller.ingestDelta(removed('t', true))
      const placeholder = controller.rows.get().at(-1)
      controller.ingestDelta(updated('p', 'Aab'))

      expect(
        firstPublication(controller, () => {
          controller.ingestDelta(moved('c', 'Aac', 2, true))
        }),
      ).toEqual({
        views: [
          ['x', 'Aaa', null],
          ['b', 'Beta', null],
          ['p', 'Aab', null],
          ['c', 'Aac', null],
          ['t', null, null],
        ],
        pending: 0,
        placeholders: [placeholder],
      })
    })

    it.each([
      { order: 'unsorted', outstanding: false },
      { order: 'sorted', outstanding: false },
      { order: 'unsorted', outstanding: true },
    ] as const)(
      'accepts a no-id refusal and recovery ($order, tracked request pending: $outstanding)',
      ({ order, outstanding }) => {
        const { controller, open, sent } = makeController(10, nameOrder)
        if (outstanding) {
          open([named('before', 'Before the refusal')], 1)
          controller.setSearch('new query')
          expect(sent.at(-1)?.requestId).toEqual(expect.any(String))
        }
        const pending = sent.at(-1)?.requestId
        controller.ingestRefusal('internal_error')
        expect(controller.frame.refusal.get()).not.toBeNull()
        expect(controller.rows.get()).toEqual([])
        controller.ingestWindow([], 0, true, null, null, 10)
        expect(controller.rows.get()).toEqual([])
        expect(controller.frame.refusal.get()).toBeNull()
        expect(controller.lastAppliedWindowRequestId.get()).toBeNull()

        const rows = [
          named('e', 'Aardvark'),
          named('c', 'Gamma'),
          named('g', 'Zzz'),
        ]
        controller.ingestWindow(
          rows,
          rows.length,
          true,
          { name: 'Aardvark' },
          { name: 'Zzz' },
          10,
        )
        if (order === 'sorted') {
          controller.ingestDelta(withoutSortValue)
          controller.ingestDelta(moved('e', 'Zzzz'))
        }
        controller.ingestDelta(removed('g', true))
        const placeholder = controller.rows.get().at(-1)
        const first = firstPublication(controller, () => {
          controller.ingestDelta(updated('e', 'Aardwolf'))
        })
        expect(first).toEqual({
          views: [
            ['e', 'Aardwolf', null],
            ['c', 'Gamma', null],
            ['g', null, null],
          ],
          pending: 0,
          placeholders: [placeholder],
        })
        if (order === 'sorted') {
          expect(
            firstPublication(controller, () => {
              controller.ingestDelta(moved('c', 'Aaa', 0, true))
            })?.views,
          ).toEqual([
            ['c', 'Aaa', null],
            ['e', 'Aardwolf', null],
            ['g', null, null],
          ])
        }
        expect(controller.lastAppliedWindowRequestId.get()).toBeNull()
        if (outstanding)
          expect(controller.acceptsWindowResponse(pending)).toBe(true)
      },
    )

    it.each([
      { exact: false, extraction: 'departure', action: 'Search' },
      { exact: false, extraction: 'move', action: 'Apply' },
      { exact: true, extraction: 'departure', action: 'Search' },
      { exact: true, extraction: 'move', action: 'Apply' },
    ] as const)(
      'keeps a neighbor index only when the old side of a $extraction is known (snapshot: $exact, $action)',
      ({ exact, extraction, action }) => {
        const { controller, open } = makeController(10, nameOrder)
        const rows = [
          named('u', 'Able'),
          named('k', 'Beta'),
          named('v', 'Daisy'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
        ]
        open(rows, rows.length)
        const added = named('x', 'Aaa')
        controller.ingestOwnCreate(added, 0, 6, true, null, null)
        // After the reselect U and V can trade sides of K in the server's
        // stored list. K's move establishes K=2 in either history.
        controller.ingestDelta(moved('k', 'Birch', 2, true))
        if (exact) {
          const [u, , v, c, t] = rows
          open([added, u, named('k', 'Birch'), v, c, t], 6)
        }
        if (extraction === 'departure') {
          controller.ingestDelta(removed('u', true))
        } else {
          controller.ingestDelta(moved('u', 'Zzzz', 5, true))
        }
        controller.ingestDelta({
          ...withoutSortValue,
          rowKey: 't',
          row: { rowKey: 't', slots: {} },
        })
        controller.ingestDelta(moved('k', 'Zzz', undefined, true))
        controller.ingestDelta(removed('t', true))
        if (action === 'Search') controller.setSearch('another window')
        else {
          controller.ingestDelta(removed('v'))
          controller.apply()
        }
        const placeholders = controller.rows
          .get()
          .filter((view) => view.placeholder)
        controller.ingestDelta(updated('k', 'Abacus'))

        const first = firstPublication(controller, () => {
          controller.ingestDelta(moved('c', 'Aback', 1, true))
        })
        expect(
          first?.views.filter(([key]) => key === 'k' || key === 'c'),
        ).toEqual(
          exact
            ? [
                ['c', 'Aback', null],
                ['k', 'Abacus', null],
              ]
            : [
                ['k', 'Abacus', null],
                ['c', 'Aback', null],
              ],
        )
        expect(first?.pending).toBe(0)
        expect(first?.placeholders).toEqual(placeholders)
      },
    )

    it.each([
      {
        source: 'snapshot',
        beforeExact: true,
        appendExact: true,
        appendTotal: 1,
        proven: true,
      },
      {
        source: 'exact zero',
        beforeExact: true,
        appendExact: true,
        appendTotal: 1,
        proven: true,
      },
      {
        source: 'exact zero with a pending departure',
        beforeExact: true,
        appendExact: true,
        appendTotal: 1,
        proven: true,
      },
      {
        source: 'zero count with a delivered key',
        beforeExact: true,
        appendExact: true,
        appendTotal: 1,
        proven: false,
      },
      {
        source: 'inexact zero',
        beforeExact: false,
        appendExact: true,
        appendTotal: 1,
        proven: false,
      },
      {
        source: 'inexact append and exact count',
        beforeExact: true,
        appendExact: false,
        appendTotal: 1,
        proven: false,
      },
      {
        source: 'append with more undelivered keys',
        beforeExact: true,
        appendExact: true,
        appendTotal: 2,
        proven: false,
      },
    ])(
      'confirms the only old index left by Add and a tail departure (source: $source)',
      ({ source, beforeExact, appendExact, appendTotal, proven }) => {
        const { controller, open } = makeController(10, nameOrder)
        const p = named('p', 'Aardvark')
        const pAnchor = { name: 'Aardvark' }
        const lateDeparture = source === 'zero count with a delivered key'
        const pendingDeparture =
          source === 'exact zero with a pending departure' || lateDeparture
        let rPlaceholder:
          ReturnType<typeof controller.rows.get>[number] | undefined
        let sOccurrence: number | undefined
        if (source === 'snapshot') {
          open([p], 1, true, pAnchor, pAnchor)
        } else {
          const rAnchor = { name: 'Aaron' }
          open([named('r', 'Aaron')], 1, true, rAnchor, rAnchor)
          if (pendingDeparture) {
            const sAnchor = { name: 'Able' }
            controller.ingestOwnCreate(
              named('s', 'Able'),
              1,
              2,
              false,
              rAnchor,
              sAnchor,
            )
            sOccurrence = controller.rows.get()[1]?.occurrence
            if (!lateDeparture) controller.ingestDelta(removed('s'))
          }
          const rOccurrence = controller.rows.get()[0]?.occurrence
          controller.ingestCount(0, beforeExact)
          controller.ingestDelta(removed('r', true))
          rPlaceholder = controller.rows.get()[0]
          expect(rPlaceholder).toMatchObject({
            placeholder: true,
            occurrence: rOccurrence,
          })
          controller.ingestAppend(p, appendTotal, appendExact, pAnchor, pAnchor)
          if (lateDeparture) controller.ingestDelta(removed('s'))
          if (!appendExact || appendTotal !== 1) controller.ingestCount(1, true)
        }
        controller.ingestOwnCreate(
          named('x', 'Gamma'),
          1,
          2,
          true,
          { name: 'Aardvark' },
          { name: 'Gamma' },
        )
        controller.ingestAppend(
          named('g', 'Zzz'),
          3,
          true,
          { name: 'Aardvark' },
          { name: 'Zzz' },
        )
        controller.ingestDelta(withoutSortValue)
        controller.ingestDelta(moved('p', 'Zzzz', undefined, true))
        const occurrence = controller.rows.get().at(-1)?.occurrence
        controller.ingestDelta(removed('g', true))
        const gPlaceholder = controller.rows.get().at(-1)
        expect(gPlaceholder).toMatchObject({ placeholder: true, occurrence })
        controller.ingestDelta(updated('p', 'Aardwolf'))

        expect(
          firstPublication(controller, () => {
            controller.ingestDelta(moved('x', 'Aaa', 0, true))
          }),
        ).toEqual({
          views: [
            ...(rPlaceholder ? [['r', null, null]] : []),
            ...(pendingDeparture ? [['s', 'Able', 'remove']] : []),
            ...(proven
              ? [
                  ['x', 'Aaa', null],
                  ['p', 'Aardwolf', null],
                ]
              : [
                  ['p', 'Aardwolf', null],
                  ['x', 'Aaa', null],
                ]),
            ['g', null, null],
          ],
          pending: pendingDeparture ? 1 : 0,
          placeholders: rPlaceholder
            ? [rPlaceholder, gPlaceholder]
            : [gPlaceholder],
        })
        if (pendingDeparture) {
          controller.apply()
          expect(controller.pendingCount.get()).toBe(0)
          expect(controller.rows.get()[1]).toMatchObject({
            rowKey: 's',
            placeholder: true,
            occurrence: sOccurrence,
          })
          expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
            'r',
            's',
            ...(proven ? ['x', 'p'] : ['p', 'x']),
            'g',
          ])
        }
      },
    )

    it.each([false, true])(
      'proves the appended occurrence at the tail after a reselect (reused key: %s)',
      (reuse) => {
        const { controller, open } = makeController(10, nameOrder)
        const rows = [
          named('b', 'Beta'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
        ]
        const append = named('a', 'Zzz')
        open(reuse ? [...rows, append] : rows, reuse ? 4 : 3)
        if (reuse) controller.ingestDelta(removed('a', true))
        const prior = controller.rows.get().find((view) => view.rowKey === 'a')
        controller.ingestOwnCreate(named('x', 'Able'), 0, 4, true, null, null)
        controller.ingestAppend(append, 5, true, null, null)
        const next = controller.rows.get().filter((view) => view.rowKey === 'a')
        expect(next).toHaveLength(1)
        expect(next[0]?.occurrence).not.toBe(prior?.occurrence)
        controller.ingestDelta({
          ...withoutSortValue,
          rowKey: 't',
          row: { rowKey: 't', slots: {} },
        })
        controller.ingestDelta(moved('a', 'Zzzz', undefined, true))
        controller.ingestDelta(removed('t', true))
        const placeholder = controller.rows
          .get()
          .find((view) => view.rowKey === 't')
        controller.ingestDelta(updated('a', 'Zzz'))

        expect(
          firstPublication(controller, () => {
            controller.ingestDelta(moved('c', 'Zzzz', 3, true))
          }),
        ).toEqual({
          views: [
            ['x', 'Able', null],
            ['b', 'Beta', null],
            ['t', null, null],
            ['a', 'Zzz', null],
            ['c', 'Zzzz', null],
          ],
          pending: 0,
          placeholders: [placeholder],
        })
      },
    )

    it.each([
      'steady',
      'search',
      'reset order',
      'catch-up',
      'empty catch-up',
      'subscription reply',
      'reset reply',
      'server adds order',
      'server clears order',
    ] as const)(
      'uses the accepted sort to decide whether a value update confirms the first server slot (%s)',
      (request) => {
        const { controller, open, sent } = makeController()
        const rows = [
          named('e', 'Aardvark'),
          named('s', 'Able'),
          named('b', 'Beta'),
          named('c', 'Gamma'),
          named('t', 'Zulu'),
          named('g', 'Zzz'),
        ]
        open(rows, rows.length)
        controller.setOrder(nameOrder)
        controller.ingestWindow(
          rows,
          rows.length,
          true,
          null,
          null,
          10,
          null,
          sent.at(-1)?.requestId,
        )
        if (
          request === 'server adds order' ||
          request === 'server clears order'
        ) {
          if (request === 'server adds order') controller.resetOrder()
          else controller.setSearch('asked with order')

          const ask = sent.at(-1)
          expect(ask?.sort).toEqual(
            request === 'server adds order' ? null : nameOrder,
          )
          const sort = request === 'server adds order' ? nameOrder : undefined
          controller.ingestWindow(
            rows,
            rows.length,
            true,
            null,
            null,
            10,
            null,
            ask?.requestId,
            undefined,
            { sort },
          )
          expect(controller.lastAppliedWindowRequestId.get()).toBe(
            ask?.requestId,
          )
          expect(controller.order.get()).toEqual(sort)
        }
        if (request === 'empty catch-up') {
          for (const row of rows)
            controller.ingestDelta(removed(row.rowKey, true))
          controller.ingestCount(0, true)
        }
        if (
          request === 'catch-up' ||
          request === 'empty catch-up' ||
          request === 'subscription reply' ||
          request === 'reset reply'
        ) {
          controller.ingestFrozen(1)
          controller.resetOrder()
          const reset = sent.at(-1)?.requestId
          expect(reset).toEqual(expect.any(String))
          expect(controller.order.get()).toBeUndefined()
          controller.ingestWindow(rows, rows.length, true, null, null, 10)
          expect(controller.acceptsWindowResponse(reset)).toBe(true)
          expect(controller.lastAppliedWindowRequestId.get()).not.toBe(reset)
          if (request === 'subscription reply' || request === 'reset reply') {
            controller.ingestSubscriptionWindow(
              rows,
              rows.length,
              true,
              null,
              null,
              10,
              request === 'subscription reply' ? undefined : nameOrder,
              {},
              [],
            )
            expect(controller.acceptsWindowResponse(reset)).toBe(true)
          }
          if (request === 'reset reply') {
            controller.ingestWindow(
              rows,
              rows.length,
              true,
              null,
              null,
              10,
              null,
              reset,
            )
            expect(controller.lastAppliedWindowRequestId.get()).toBe(reset)
            expect(controller.acceptsWindowResponse(reset)).toBe(false)
          }
        }
        controller.ingestDelta(withoutSortValue)
        controller.ingestDelta(moved('e', 'Zzzz'))
        controller.ingestDelta(removed('g', true))
        const placeholder = controller.rows.get().at(-1)
        if (request === 'search') controller.setSearch('another window')
        if (request === 'reset order') {
          controller.resetOrder()
          expect(controller.order.get()).toBeUndefined()
        }
        controller.ingestDelta({
          kind: 'row_updated',
          rowKey: 'e',
          row: named('e', 'Aardwolf'),
        })

        const first = firstPublication(controller, () => {
          controller.ingestDelta(moved('c', 'Aaa', 0, true))
        })
        expect(first).toEqual({
          views: [
            ...(request === 'reset reply' ||
            request === 'subscription reply' ||
            request === 'server clears order'
              ? [
                  ['e', 'Aardwolf', null],
                  ['c', 'Aaa', null],
                ]
              : [
                  ['c', 'Aaa', null],
                  ['e', 'Aardwolf', null],
                ]),
            ['s', 'Able', null],
            ['b', 'Beta', null],
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: 0,
          placeholders: [placeholder],
        })
      },
    )

    it.each(['move', 'update', 'create'] as const)(
      'uses the proven rank of Birch for the next own %s',
      (echo) => {
        const controller = withOutgoingMoves(true)
        const placeholder = controller.rows.get().at(-1)
        controller.ingestDelta(moved('c', 'Birch', 2, true))
        if (echo === 'update') controller.ingestDelta(moved('d', 'Bingo', 2))
        const first = firstPublication(controller, () => {
          if (echo === 'create') {
            controller.ingestOwnCreate(
              named('x', 'Bingo'),
              2,
              8,
              true,
              { name: 'Able' },
              { name: 'Zulu' },
            )
          } else {
            controller.ingestDelta(
              echo === 'move'
                ? moved('d', 'Bingo', 2, true)
                : {
                    kind: 'row_updated',
                    rowKey: 'd',
                    row: {
                      rowKey: 'd',
                      slots: { name: 'Bingo', edited: true },
                    },
                    own: true,
                  },
            )
          }
        })
        expect(first).toEqual({
          views: [
            ['e', 'Aardvark', 'remove'],
            ['s', 'Able', null],
            ['p', 'Acorn', null],
            ['a', 'Alpha', null],
            ['b', 'Beta', null],
            [echo === 'create' ? 'x' : 'd', 'Bingo', null],
            ['c', 'Birch', null],
            ...(echo === 'create' ? [['d', 'Omega', null]] : []),
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: 1,
          placeholders: [placeholder],
        })
      },
    )

    it.each([false, true])(
      'uses the proven side of Omega for the first Yale publication (Search: %s)',
      (search) => {
        const controller = withOutgoingMoves(search)
        const placeholder = controller.rows.get().at(-1)
        const otherMove = search ? null : 'move'
        const first = firstPublication(controller, () => {
          controller.ingestDelta(moved('c', 'Yale', 4, true))
        })
        expect(first).toEqual({
          views: [
            ['e', 'Aardvark', 'remove'],
            ['s', 'Able', null],
            ['p', 'Acorn', otherMove],
            ['a', 'Alpha', otherMove],
            ['b', 'Beta', null],
            ['d', 'Omega', null],
            ['c', 'Yale', null],
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: search ? 1 : 3,
          placeholders: [placeholder],
        })
      },
    )

    it.each(['apply', 'applyAndResolve', 'focusRow'] as const)(
      'applies the latest positioned bodies and a removal without crossing Beta with Birch via %s',
      (apply) => {
        const controller = withOutgoingMoves(false)
        const placeholder = controller.rows.get().at(-1)
        const e = controller.rows.get()[0]?.occurrence
        const latest = named('a', 'York')
        controller.ingestDelta(moved('c', 'Birch', 2, true))
        controller.ingestDelta({
          kind: 'row_updated',
          rowKey: 'a',
          row: latest,
        })
        expect(controller.pendingCount.get()).toBe(3)
        const first = firstPublication(controller, () => {
          if (apply === 'apply') controller.apply()
          else expect(controller[apply]('a')).toEqual(latest)
        })

        expect(first?.views).toEqual([
          ['e', null, null],
          ['s', 'Able', null],
          ['p', 'Bongo', null],
          ['b', 'Beta', null],
          ['c', 'Birch', null],
          ['d', 'Omega', null],
          ['a', 'York', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ])
        expect(first?.placeholders).toEqual([
          expect.objectContaining({ rowKey: 'e', row: null, occurrence: e }),
          placeholder,
        ])
        expect(first?.pending).toBe(0)
      },
    )

    it('applies a zero rank ahead of a previously unpositioned row', () => {
      const { controller, open } = makeController(10, nameOrder)
      open([named('e', 'Aardvark'), named('c', 'Gamma'), named('g', 'Zzz')], 3)
      controller.ingestDelta(withoutSortValue)
      controller.ingestDelta(moved('e', 'Zulu', undefined, true))
      controller.ingestDelta(removed('g', true))
      const placeholder = controller.rows.get().at(-1)
      const waiting = firstPublication(controller, () => {
        controller.ingestDelta(moved('c', 'Beta', 0))
      })
      expect(waiting).toEqual({
        views: [
          ['e', 'Zulu', null],
          ['c', 'Gamma', 'move'],
          ['g', null, null],
        ],
        pending: 1,
        placeholders: [placeholder],
      })

      const applied = firstPublication(controller, () => controller.apply())
      expect(applied).toEqual({
        views: [
          ['c', 'Beta', null],
          ['e', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 0,
        placeholders: [placeholder],
      })
    })

    it.each(['echo', 'apply'] as const)(
      'keeps an unpositioned row in its slot on later Apply after accepting its body by %s',
      (accept) => {
        const { controller, open } = makeController(10, nameOrder)
        open(
          [
            named('s', 'Able'),
            named('e', 'Acorn'),
            named('b', 'Beta'),
            named('c', 'Gamma'),
            named('t', 'Zulu'),
            named('g', 'Zzz'),
          ],
          6,
        )
        controller.ingestDelta(withoutSortValue)
        controller.ingestDelta(moved('e', 'Abe', undefined, accept === 'echo'))
        controller.ingestDelta(removed('g', true))
        if (accept === 'apply') controller.apply()
        const placeholder = controller.rows.get().at(-1)
        controller.ingestDelta(moved('c', 'Abg', 1))
        expect(controller.rows.get()[3]).toMatchObject({
          row: named('c', 'Gamma'),
          pending: 'move',
        })
        const first = firstPublication(controller, () => controller.apply())

        expect(first).toEqual({
          views: [
            ['s', 'Able', null],
            ['e', 'Abe', null],
            ['c', 'Abg', null],
            ['b', 'Beta', null],
            ['t', 'Zulu', null],
            ['g', null, null],
          ],
          pending: 0,
          placeholders: [placeholder],
        })
      },
    )

    it('keeps the proven sides through repeated neighboring moves after Apply clears the queue', () => {
      const { controller, open } = makeController(10, nameOrder)
      const rows = [
        named('e', 'Aardvark'),
        named('s', 'Able'),
        named('b', 'Beta'),
        named('p', 'Daisy'),
        named('c', 'Gamma'),
        named('t', 'Zulu'),
        named('g', 'Zzz'),
      ]
      open(rows, rows.length)
      controller.ingestDelta(withoutSortValue)
      controller.ingestDelta(moved('e', 'Delta', undefined, true))
      controller.ingestDelta(moved('g', 'Zzzz', 6, true))
      controller.ingestDelta(moved('p', 'Azalea', 1))
      controller.apply()
      expect(controller.pendingCount.get()).toBe(0)

      for (const [name, rank] of [
        ['Echo', 3],
        ['Azalea', 1],
      ] as const) {
        controller.ingestDelta(moved('p', name, rank))
        const first = firstPublication(controller, () => controller.apply())
        expect(first).toEqual({
          views: [
            ['e', 'Delta', null],
            ['s', 'Able', null],
            ...(rank === 1
              ? [
                  ['p', 'Azalea', null],
                  ['b', 'Beta', null],
                ]
              : [
                  ['b', 'Beta', null],
                  ['p', 'Echo', null],
                ]),
            ['c', 'Gamma', null],
            ['t', 'Zulu', null],
            ['g', 'Zzzz', null],
          ],
          pending: 0,
          placeholders: [],
        })
      }
    })

    it('keeps an equal-body move when its side of Beta is unresolved', () => {
      const controller = withUnpositionedNeighbor(true)
      const placeholder = controller.rows.get().at(-1)
      const first = firstPublication(controller, () => {
        controller.ingestDelta(moved('p', 'P', 2))
      })

      expect(first).toEqual({
        views: [
          ['e', 'Aardvark', 'move'],
          ['s', 'Able', null],
          ['p', 'P', 'move'],
          ['b', 'Beta', null],
          ['c', 'Gamma', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 2,
        placeholders: [placeholder],
      })
    })

    it('clears a proven tail return while another pair remains unresolved', () => {
      const controller = withUnpositionedNeighbor()
      const placeholder = controller.rows.get().at(-1)
      controller.ingestDelta(moved('p', 'Bongo', 2))
      controller.setSearch('another window')
      controller.ingestDelta(removed('e'))
      controller.ingestDelta(moved('t', 'Abe', 0))
      expect(controller.pendingCount.get()).toBe(2)
      const first = firstPublication(controller, () => {
        controller.ingestDelta(moved('t', 'Zulu', 4))
      })

      expect(first).toEqual({
        views: [
          ['e', 'Aardvark', 'remove'],
          ['s', 'Able', null],
          ['b', 'Beta', null],
          ['p', 'Daisy', null],
          ['c', 'Gamma', null],
          ['t', 'Zulu', null],
          ['g', null, null],
        ],
        pending: 1,
        placeholders: [placeholder],
      })
    })
  })

  it.each(['move', 'create'] as const)(
    'places a late own %s before a conflicting block between two accepted neighbors',
    (action) => {
      const { controller, open } = makeController(7)
      open(
        [
          { rowKey: 's', slots: { name: 'Aardvark' } },
          { rowKey: 'a', slots: { name: 'Alpha' } },
          { rowKey: 'b', slots: { name: 'Beta' } },
          { rowKey: 'c', slots: { name: 'Gamma' } },
          { rowKey: 'd', slots: { name: 'Omega' } },
          { rowKey: 't', slots: { name: 'Zulu' } },
        ],
        6,
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'Yankee' } },
        position: 4,
      })
      expect(controller.pendingCount.get()).toBe(1)
      controller.setSearch('another window')

      if (action === 'move') {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'c',
          row: { rowKey: 'c', slots: { name: 'Baker' } },
          position: 1,
          own: true,
        })
      } else {
        controller.ingestOwnCreate(
          { rowKey: 'x', slots: { name: 'Baker' } },
          1,
          7,
          true,
          { name: 'Aardvark' },
          { name: 'Zulu' },
        )
      }

      expect(
        controller.rows
          .get()
          .map((view) => [view.rowKey, view.row?.slots['name']]),
      ).toEqual([
        ['s', 'Aardvark'],
        [action === 'move' ? 'c' : 'x', 'Baker'],
        ['a', 'Alpha'],
        ['b', 'Beta'],
        ...(action === 'create' ? [['c', 'Gamma']] : []),
        ['d', 'Omega'],
        ['t', 'Zulu'],
      ])
      expect(controller.pendingCount.get()).toBe(0)
    },
  )

  it('places a late own move after the conflicting neighbors of an outgoing window', () => {
    const { controller, open } = makeController()
    open(
      ['a', 'b', 'e', 'c', 'd', 'f'].map((rowKey) => ({ rowKey, slots: {} })),
      6,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Yankee' } },
      position: 4,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'e',
      row: { rowKey: 'e', slots: { name: 'Unknown position' } },
    })
    controller.setSearch('another window')
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Zulu' } },
      position: 4,
      own: true,
    })

    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      'a',
      'b',
      'e',
      'd',
      'c',
      'f',
    ])
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('keeps the fallback for a late own move inside a conflicting block', () => {
    const { controller, open } = makeController()
    open(
      ['a', 'b', 'c', 'd'].map((rowKey) => ({ rowKey, slots: {} })),
      4,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'Yankee' } },
      position: 3,
    })
    controller.setSearch('another window')
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Lima' } },
      position: 1,
      own: true,
    })

    expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
      'a',
      'b',
      'd',
      'c',
    ])
  })

  it.each([false, true])(
    'skips incompatible neighbors in one interval (request cleared the queue: %s)',
    (requested) => {
      const { controller, open } = makeController()
      open(
        [
          { rowKey: 'a', slots: { name: 'Alpha' } },
          { rowKey: 'b', slots: { name: 'Beta' } },
          { rowKey: 'c', slots: { name: 'Gamma' } },
          { rowKey: 'd', slots: { name: 'Lima' } },
          { rowKey: 'e', slots: { name: 'Omega' } },
        ],
        5,
      )
      for (const [rowKey, name, position] of [
        ['b', 'Holly', 2],
        ['c', 'Zulu', 4],
        ['c', 'Baker', 1],
      ] as const) {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey,
          row: { rowKey, slots: { name } },
          position,
        })
      }
      if (requested) controller.setSearch('another window')
      expect(controller.pendingCount.get()).toBe(requested ? 0 : 2)

      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'e',
        row: { rowKey: 'e', slots: { name: 'Able' } },
        position: 1,
        own: true,
      })
      expect(controller.rows.get().map((view) => view.rowKey)).toEqual([
        'a',
        'b',
        'c',
        'e',
        'd',
      ])
      expect(controller.pendingCount.get()).toBe(requested ? 0 : 2)
    },
  )

  it.each([false, true])(
    'places an own move relative to accepted neighbors (unpositioned neighbor: %s)',
    (unpositioned) => {
      const { controller, open } = makeController()
      open(
        [
          { rowKey: 'a', slots: { name: 'Alpha' } },
          { rowKey: 'b', slots: { name: 'Beta' } },
          { rowKey: 'c', slots: { name: 'Gamma' } },
        ],
        3,
      )
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'Zulu' } },
        position: 2,
      })
      if (unpositioned) {
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'a',
          row: { rowKey: 'a', slots: { name: 'Zebra' } },
        })
      }
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'b',
        row: { rowKey: 'b', slots: { name: 'Yankee' } },
        position: 1,
        own: true,
      })

      expect(
        controller.rows.get().map((view) => view.row?.slots['name']),
      ).toEqual(
        unpositioned
          ? ['Alpha', 'Yankee', 'Gamma']
          : ['Alpha', 'Gamma', 'Yankee'],
      )
      expect(controller.rows.get().map((view) => view.pending)).toEqual([
        'move',
        null,
        null,
      ])
      controller.apply()
      expect(
        controller.rows.get().map((view) => view.row?.slots['name']),
      ).toEqual(
        unpositioned
          ? ['Zebra', 'Yankee', 'Gamma']
          : ['Gamma', 'Yankee', 'Zulu'],
      )
    },
  )

  it('takes the current delivered slot after another move shifts a pending row', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'Alpha' } },
        { rowKey: 'b', slots: { name: 'Beta' } },
        { rowKey: 'c', slots: { name: 'Gamma' } },
      ],
      3,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Aardvark' } },
      position: 0,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'Aachen' } },
      position: 0,
    })
    expect(controller.pendingCount.get()).toBe(2)

    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'b',
      row: { rowKey: 'b', slots: { name: 'Aalto' } },
      own: true,
    })

    expect(
      controller.rows.get().map((view) => view.row?.slots['name']),
    ).toEqual(['Aalto', 'Alpha', 'Gamma'])
    expect(controller.rows.get().map((view) => view.pending)).toEqual([
      null,
      null,
      'move',
    ])
    expect(controller.pendingCount.get()).toBe(1)

    controller.apply()

    expect(
      controller.rows.get().map((view) => view.row?.slots['name']),
    ).toEqual(['Aachen', 'Aalto', 'Alpha'])
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('applies a server-tagged own removal at once as a placeholder', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      own: true,
    })

    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]).toEqual({
      rowKey: 'a',
      occurrence: 1,
      row: null,
      placeholder: true,
      pending: null,
      removal: 'left_set',
      highlighted: false,
      selected: false,
      expanded: false,
      expandable: false,
      refused: false,
      rowMessage: null,
      staleSources: [],
    })
  })

  it('applies a server-tagged own edit to a server-minted create key the client never pre-marked', () => {
    const { controller, open } = makeController()
    open([], 0, true, null, null)
    // The server mints the new row's key and appends it live — the old client-side
    // mark could never have named it up front.
    controller.ingestAppend(
      { rowKey: 'srv-1', slots: { name: 'fresh' } },
      1,
      true,
      null,
      null,
    )
    // A follow-up own edit to that minted key still applies at once via the server tag.
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'srv-1',
      row: { rowKey: 'srv-1', slots: { name: 'edited' } },
      own: true,
    })

    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'srv-1',
      slots: { name: 'edited' },
    })
  })

  it('queues an untagged delta as pending — only the server can grant own', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    // No own tag: another connection's move gates as pending, never auto-applies.
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'theirs' } },
    })

    expect(controller.pendingCount.get()).toBe(1)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'old' },
    })
  })

  it('is not loaded until the first window arrives', () => {
    const { controller, open } = makeController()
    expect(controller.loaded.get()).toBe(false)
    open([], 0, true, null, null)
    expect(controller.loaded.get()).toBe(true)
  })

  it('keeps the rows through a quick window change and draws the skeleton only past the threshold', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.setSort('name')

    // An answer on a near machine lands in tens of milliseconds: until the threshold the
    // previous rows are what the body shows, or every press would flash a skeleton.
    vi.advanceTimersByTime(399)
    expect(controller.frame.body.get()).toBe('rows')

    vi.advanceTimersByTime(1)
    expect(controller.frame.body.get()).toBe('loading')
  })

  it('takes the skeleton down and stops its countdown when the window arrives', () => {
    vi.useFakeTimers()
    const { controller, sent, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.setSort('name')
    vi.advanceTimersByTime(400)
    expect(controller.frame.body.get()).toBe('loading')
    controller.ingestWindow(
      [{ rowKey: 'b', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      null,
      sent.at(-1)?.requestId,
    )
    expect(controller.frame.body.get()).toBe('rows')

    // A window that arrives before the threshold leaves no countdown behind to fire into
    // the rows that came.
    controller.setSort('name')
    vi.advanceTimersByTime(100)
    controller.ingestWindow(
      [{ rowKey: 'c', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      null,
      sent.at(-1)?.requestId,
    )
    vi.advanceTimersByTime(1000)
    expect(controller.frame.body.get()).toBe('rows')
  })

  it('restarts the countdown on a second window change rather than keeping the first', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.setSort('name')
    vi.advanceTimersByTime(300)
    controller.setSort('name')
    vi.advanceTimersByTime(300)
    expect(controller.frame.body.get()).toBe('rows')

    vi.advanceTimersByTime(100)
    expect(controller.frame.body.get()).toBe('loading')
  })

  it('says loading before it says nothing was found, and nothing found once the window lands', () => {
    vi.useFakeTimers()
    const { controller, sent, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.setSearch('no such key')
    vi.advanceTimersByTime(400)
    // The search is already active, but the answer to it has not come: the empty set it
    // might name is not known yet.
    expect(controller.frame.body.get()).toBe('loading')

    controller.ingestWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      null,
      sent.at(-1)?.requestId,
    )
    expect(controller.frame.body.get()).toBe('empty_filtered')
  })

  it('stands unavailable on a refusal, with the code on the frame and an empty footer range', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })

    controller.ingestRefusal('internal_error')

    expect(controller.frame.body.get()).toBe('unavailable')
    expect(controller.frame.refusal.get()).toBe('internal_error')
    expect(controller.frame.footer.get().firstRow).toBe(0)
    expect(controller.rows.get()).toEqual([])
    expect(controller.loaded.get()).toBe(true)
  })

  it('takes a window after a refusal as the way out', () => {
    const { controller, open } = makeController()
    controller.ingestRefusal('internal_error')
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })

    expect(controller.frame.body.get()).toBe('rows')
    expect(controller.frame.refusal.get()).toBeNull()
    expect(controller.rows.get()[0]?.rowKey).toBe('a')
  })

  it('drops window frames while refused and still takes a progress bar', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestRefusal('table_not_served')

    controller.ingestCount(9, true)
    controller.ingestAnnounce('b', 'above', 9, true)
    controller.ingestUnannounce('b')
    controller.ingestAppend({ rowKey: 'c', slots: {} }, 2, true, null, null)
    controller.ingestOwnCreate(
      { rowKey: 'd', slots: {} },
      0,
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 3,
      total: 11,
    })

    expect(controller.frame.body.get()).toBe('unavailable')
    expect(controller.rows.get()).toEqual([])
    expect(controller.frame.footer.get().totalCount).toBe(0)
    expect(controller.progress.table.get()?.progressKey).toBe('nightly')
  })

  it('says loading after the skeleton threshold when the window changes under a refusal', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, { id: 1 }, { id: 1 })
    controller.ingestRefusal('internal_error')

    controller.setSort('name')
    vi.advanceTimersByTime(399)
    expect(controller.frame.body.get()).toBe('unavailable')

    vi.advanceTimersByTime(1)
    expect(controller.frame.body.get()).toBe('loading')
  })

  it('gives the window size the last window was served at', () => {
    const { controller, open } = makeController(25)
    expect(controller.pageSize.get()).toBe(1)

    open([], 0, true, null, null)
    expect(controller.pageSize.get()).toBe(25)
  })

  it('exposes the pending kind on the affected rows', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'b', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      3,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: {} },
      position: 2,
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'deleted',
    })

    const rows = controller.rows.get()
    expect(rows[0]?.pending).toBe('move')
    expect(rows[1]?.pending).toBe('remove')
    expect(rows[2]?.pending).toBeNull()
  })

  it('applyAndResolve applies pending and returns the fresh row', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })

    expect(controller.applyAndResolve('a')).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
    })
    expect(controller.pendingCount.get()).toBe(0)
  })

  it('takes the mark off the row when its couple of seconds are up', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    expect(controller.rows.get()[0]?.highlighted).toBe(true)

    vi.advanceTimersByTime(2000)

    // The value stays; only the mark that pointed at it goes.
    expect(controller.rows.get()[0]?.highlighted).toBe(false)
    expect(controller.rows.get()[0]?.row).toEqual({
      rowKey: 'a',
      slots: { name: 'new' },
    })
  })

  it('a window change takes the marks off and stops their countdowns', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })

    controller.setSearch('x')
    expect(controller.rows.get()[0]?.highlighted).toBe(false)

    // The countdown went with the mark: the rows of the window that arrives next are
    // not the rows it was started for, and it must not reach into them.
    open([{ rowKey: 'a', slots: { name: 'new' } }], 1, true, null, null)
    vi.advanceTimersByTime(2000)
    expect(controller.rows.get()[0]?.highlighted).toBe(false)
  })

  it('a window arriving on its own puts the marks out too', () => {
    vi.useFakeTimers()
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    expect(controller.rows.get()[0]?.highlighted).toBe(true)

    // Nobody asked for this one: it is the window a tab gets served back after a broken
    // socket, and the mark it would keep was started for the rows it replaced.
    open([{ rowKey: 'a', slots: { name: 'newer' } }], 1, true, null, null)

    expect(controller.rows.get()[0]?.highlighted).toBe(false)
    vi.advanceTimersByTime(2000)
    expect(controller.rows.get()[0]?.highlighted).toBe(false)
  })

  it('applies the author own move at once, in the slot the sort gives it', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { name: 'mine' } },
        { rowKey: 'b', slots: {} },
        { rowKey: 'c', slots: {} },
      ],
      3,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'renamed' } },
      position: 2,
      own: true,
    })

    // They pressed the button and are looking at the result: the row standing where
    // the sort no longer puts it would be the surprise, not the movement.
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'b',
      'c',
      'a',
    ])
    expect(controller.rows.get()[2]?.highlighted).toBe(true)
  })

  it('applyAndResolve returns null for a row whose removal it applies', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })

    expect(controller.applyAndResolve('a')).toBeNull()
  })

  it('holds the three bars apart, each in its own place', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    controller.ingestProgress({
      scope: 'bulk',
      progressKey: 'delete-40',
      current: 12,
      total: 40,
    })

    expect(controller.progress.rows.get().get('a')?.progressKey).toBe(
      'backup-17',
    )
    expect(controller.progress.table.get()?.progressKey).toBe('nightly')
    expect(controller.progress.bulk.get()?.progressKey).toBe('delete-40')
  })

  it('recomputes the live room whenever any of its sources changes', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    expect(controller.live.get()).toEqual({ top: null, rest: [] })

    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    expect(controller.live.get()).toEqual({ top: 'progress', rest: [] })

    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['presence'],
    })
    expect(controller.live.get()).toEqual({
      top: 'stale',
      rest: ['progress'],
    })

    controller.ingestAnnounce('b', 'above', 2, true)
    expect(controller.live.get()).toEqual({
      top: 'announce',
      rest: ['stale', 'progress'],
    })

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    expect(controller.live.get()).toEqual({
      top: 'pending',
      rest: ['announce', 'stale', 'progress'],
    })

    controller.ingestProgress({
      scope: 'bulk',
      progressKey: 'delete-40',
      current: 12,
      total: 40,
    })
    expect(controller.live.get()).toEqual({
      top: 'bulk',
      rest: ['pending', 'announce', 'stale', 'progress'],
    })

    controller.ingestBulkReport({
      progressKey: 'delete-40',
      touched: 38,
      untouched: [{ rowKey: 'x', reason: 'locked' }],
      untouchedOmitted: 0,
    })
    expect(controller.live.get()).toEqual({
      top: 'report',
      rest: ['bulk', 'pending', 'announce', 'stale', 'progress'],
    })

    controller.dismissBulkReport('delete-40')
    expect(controller.live.get()).toEqual({
      top: 'bulk',
      rest: ['pending', 'announce', 'stale', 'progress'],
    })

    // Taking a source away takes its kind out of the room, and the next one moves up.
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 120,
      total: 120,
      ended: true,
    })
    expect(controller.live.get()).toEqual({
      top: 'bulk',
      rest: ['pending', 'announce', 'stale'],
    })
  })

  it('raises the announce message for rows announced inside the window alone', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.ingestAnnounce('b', 'inside', 2, true)

    expect(controller.live.get()).toEqual({ top: 'announce', rest: [] })
  })

  it('keeps the moment of the first failure when a freeze is said again', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    expect(controller.frozenSince.get()).toBeNull()

    controller.ingestFrozen(1790000000123)
    controller.ingestFrozen(1790000009999)

    expect(controller.frozenSince.get()).toBe(1790000000123)
  })

  it('leaves the rows and the pending changes where they are when the window freezes', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })

    controller.ingestFrozen(1790000000123)

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    expect(controller.pendingCount.get()).toBe(1)
  })

  it('takes any window after a freeze as the way out, and drops the pending changes with it', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    controller.ingestFrozen(1790000000123)

    open([{ rowKey: 'b', slots: { name: 'fresh' } }], 1, true, null, null)

    expect(controller.frozenSince.get()).toBeNull()
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['b'])
    expect(controller.live.get()).toEqual({ top: null, rest: [] })
  })

  it('takes a refusal after a freeze as the way out too', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestFrozen(1790000000123)

    controller.ingestRefusal('internal_error')

    expect(controller.frozenSince.get()).toBeNull()
    expect(controller.frame.body.get()).toBe('unavailable')
  })

  it('takes no freeze while the table stands in a refusal', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestRefusal('internal_error')

    controller.ingestFrozen(1790000000123)

    expect(controller.frozenSince.get()).toBeNull()
    expect(controller.live.get()).toEqual({ top: null, rest: [] })
  })

  it('raises the frozen message, yields the room to pending changes and silences a stale source', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: { name: 'old' } }], 1, true, null, null)
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['presence'],
    })
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 3,
      total: 11,
    })
    expect(controller.live.get()).toEqual({
      top: 'stale',
      rest: ['progress'],
    })

    controller.ingestFrozen(1790000000123)
    expect(controller.live.get()).toEqual({
      top: 'frozen',
      rest: ['progress'],
    })

    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
    })
    expect(controller.live.get()).toEqual({
      top: 'pending',
      rest: ['frozen', 'progress'],
    })
  })

  it('runBulk sets bulk.started on acceptance and ignores refusal without unhandled rejection', async () => {
    const { controller } = makeController()
    expect(controller.bulk.started.get()).toBeNull()

    // 1. Success case
    let resolveSuccess!: (result: { reply: HilosTableBulkAccepted }) => void
    const successHandle: ActionHandle<HilosTableBulkAccepted> = {
      requestId: 'req-1',
      loading: createSignal(false),
      done: new Promise<{ reply: HilosTableBulkAccepted }>((res) => {
        resolveSuccess = res
      }),
    }
    const successAction: HilosTableBulkAction = {
      key: 'delete',
      label: 'Delete rows',
      refusalTitle: "Couldn't delete the rows",
      run: vi.fn(() => successHandle),
    }

    const retHandle = controller.runBulk(successAction, {
      kind: 'rows',
      rowKeys: ['a'],
    })
    expect(retHandle).toBe(successHandle)
    expect(controller.bulk.started.get()).toBeNull()

    resolveSuccess({ reply: { progressKey: 'del-1', total: 1 } })
    await successHandle.done
    await Promise.resolve()

    expect(controller.bulk.started.get()).toEqual({
      progressKey: 'del-1',
      label: 'Delete rows',
    })

    // 2. Refusal case
    let rejectFail!: (err: Error) => void
    const failHandle: ActionHandle<HilosTableBulkAccepted> = {
      requestId: 'req-2',
      loading: createSignal(false),
      done: new Promise<never>((_, rej) => {
        rejectFail = rej
      }),
    }
    const failAction: HilosTableBulkAction = {
      key: 'delete',
      label: 'Delete rows',
      refusalTitle: "Couldn't delete the rows",
      run: vi.fn(() => failHandle),
    }

    controller.runBulk(failAction, {
      kind: 'rows',
      rowKeys: ['b'],
    })
    rejectFail(new Error('Refused'))

    await failHandle.done.catch(() => undefined)
    await Promise.resolve()

    expect(controller.bulk.started.get()).toEqual({
      progressKey: 'del-1',
      label: 'Delete rows',
    })
  })

  it('dismissBulkReport clears report matching progressKey and leaves fresher report untouched', () => {
    const { controller } = makeController()
    controller.ingestBulkReport({
      progressKey: 'run-1',
      touched: 5,
      untouched: [],
      untouchedOmitted: 0,
    })
    expect(controller.bulk.report.get()?.progressKey).toBe('run-1')

    controller.dismissBulkReport('run-2')
    expect(controller.bulk.report.get()?.progressKey).toBe('run-1')

    controller.dismissBulkReport('run-1')
    expect(controller.bulk.report.get()).toBeNull()
  })

  it('computes the fraction, clamps it, and leaves it out where there is no total', () => {
    const { controller, open } = makeController()
    open([], 0, true, null, null)

    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 30,
      total: 120,
    })
    expect(controller.progress.table.get()?.fraction).toBe(0.25)

    // A wrong number still has to say that work is running, so it is clamped rather
    // than thrown away.
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 500,
      total: 120,
    })
    expect(controller.progress.table.get()?.fraction).toBe(1)

    // No total is the indeterminate bar of design debt D-045, not a bar at zero.
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 30,
    })
    expect(controller.progress.table.get()?.fraction).toBeNull()
    expect(controller.progress.table.get()?.total).toBeNull()
    expect(controller.progress.table.get()?.detail).toEqual({})
  })

  it('lets a new run replace the bar, and a late end of the old one leave it alone', () => {
    const { controller, open } = makeController()
    open([], 0, true, null, null)

    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'morning',
      current: 1,
      total: 5,
    })
    expect(controller.progress.table.get()?.progressKey).toBe('morning')

    // The end of the run that is over must not take down the run that has started:
    // that is the same break this channel exists to fix, only mirrored.
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 120,
      total: 120,
      ended: true,
    })
    expect(controller.progress.table.get()?.progressKey).toBe('morning')

    controller.ingestProgress({
      scope: 'table',
      progressKey: 'morning',
      current: 5,
      total: 5,
      ended: true,
    })
    expect(controller.progress.table.get()).toBeNull()
  })

  it('takes a row bar down when its own run ends, and not on another key', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-16',
      rowKey: 'a',
      current: 11,
      total: 11,
      ended: true,
    })
    expect(controller.progress.rows.get().get('a')?.progressKey).toBe(
      'backup-17',
    )

    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 11,
      total: 11,
      ended: true,
    })
    expect(controller.progress.rows.get().has('a')).toBe(false)
  })

  it('leaves every bar standing when the window changes', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    controller.ingestProgress({
      scope: 'bulk',
      progressKey: 'delete-40',
      current: 12,
      total: 40,
    })

    // Unlike the marks, which a window change takes off: the work goes on whichever
    // page is being looked at, and a bulk operation outlives the window that started it.
    controller.setSearch('x')
    expect(controller.progress.rows.get().has('a')).toBe(true)
    expect(controller.progress.table.get()).not.toBeNull()
    expect(controller.progress.bulk.get()).not.toBeNull()
  })

  it('replaces every bar with the snapshot a subscription answer names', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'table',
      progressKey: 'nightly',
      current: 34,
      total: 120,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })

    controller.resetWindowRequests()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null, [
      { scope: 'bulk', progressKey: 'delete-40', current: 12, total: 40 },
    ])

    // The one cure for a bar left standing by a socket that broke mid-run: resubscribing
    // is the moment the server names the whole truth, and what it does not name is over.
    expect(controller.progress.bulk.get()?.progressKey).toBe('delete-40')
    expect(controller.progress.table.get()).toBeNull()
    expect(controller.progress.rows.get().size).toBe(0)

    controller.ingestWindow(
      [{ rowKey: 'a', slots: {} }],
      1,
      true,
      null,
      null,
      10,
    )
    expect(controller.progress.bulk.get()?.progressKey).toBe('delete-40')

    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    expect(controller.progress.bulk.get()).toBeNull()
  })

  it('takes a row bar down with the word that its row is gone', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })

    // At once, without waiting for Apply: the row is gone on the server, and the end of
    // its work may never arrive to take the bar down from under the placeholder.
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    expect(controller.progress.rows.get().has('a')).toBe(false)
    expect(controller.pendingCount.get()).toBe(1)
  })

  it.each(['moved_out', 'left_set'] as const)(
    'keeps the bar of a row that %s, under its placeholder too',
    (reason) => {
      const { controller, open } = makeController()
      open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
      controller.ingestProgress({
        scope: 'row',
        progressKey: 'backup-17',
        rowKey: 'a',
        current: 3,
        total: 11,
      })
      const { registration } = captureGeometry(controller, () => ({
        main: 40,
        work: 12,
        detail: 0,
        gap: 3,
      }))

      // The row only left this reader's window or set: its work goes on, and its moves and
      // its end still arrive, so the bar stays with the key and nothing reserves its room.
      controller.ingestDelta({ kind: 'row_removed', rowKey: 'a', reason })
      expect(controller.progress.rows.get().get('a')?.progressKey).toBe(
        'backup-17',
      )
      expect(registration.record('a', 'wide')?.workReserve).toBeNull()

      controller.apply()
      expect(controller.rows.get()[0]?.placeholder).toBe(true)
      expect(controller.progress.rows.get().get('a')?.progressKey).toBe(
        'backup-17',
      )
      expect(registration.record('a', 'wide')?.workReserve).toBeNull()
      controller.dispose()
    },
  )

  it.each([
    [
      'create',
      (controller: TableViewportController<TableRow>) => {
        controller.ingestOwnCreate(
          { rowKey: 'a', slots: {} },
          0,
          1,
          true,
          null,
          null,
        )
      },
    ],
    [
      'append',
      (controller: TableViewportController<TableRow>) => {
        controller.ingestAppend({ rowKey: 'a', slots: {} }, 1, true, null, null)
      },
    ],
  ] as const)(
    'takes the bar down with an own deletion past the placeholder, and an own %s shows none',
    (_arrival, arrive) => {
      const { controller, open } = makeController()
      open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
      controller.ingestProgress({
        scope: 'row',
        progressKey: 'backup-17',
        rowKey: 'a',
        current: 3,
        total: 11,
      })
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'a',
        reason: 'moved_out',
      })
      controller.apply()

      // The server follows the row past the window: the placeholder is standing, and the
      // word that the row is deleted is the last one its bar will ever get.
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'a',
        reason: 'deleted',
        own: true,
      })
      expect(controller.rows.get()[0]?.placeholder).toBe(true)
      expect(controller.rows.get()[0]?.removal).toBe('moved_out')
      expect(controller.progress.rows.get().has('a')).toBe(false)

      arrive(controller)
      expect(
        controller.rows
          .get()
          .some((row) => row.rowKey === 'a' && !row.placeholder),
      ).toBe(true)
      expect(controller.progress.rows.get().has('a')).toBe(false)
    },
  )

  it('takes the bar down with a foreign deletion past the placeholder and takes no frame after', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'moved_out',
    })
    controller.apply()

    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    expect(controller.progress.rows.get().has('a')).toBe(false)

    // The placeholder still says where the row went; only the bar knows it is gone.
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 5,
      total: 11,
    })
    expect(controller.progress.rows.get().has('a')).toBe(false)
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.rows.get()[0]?.removal).toBe('moved_out')
  })

  it('keeps the bar of a row pushed out by a create and shows it with the returning row', () => {
    const { controller, open } = makeController(1)
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })

    controller.ingestOwnCreate(
      { rowKey: 'b', slots: {} },
      0,
      2,
      true,
      null,
      null,
    )
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['b'])
    expect(controller.progress.rows.get().get('a')?.progressKey).toBe(
      'backup-17',
    )

    controller.ingestAppend({ rowKey: 'a', slots: {} }, 2, true, null, null)
    expect(
      controller.rows.get().find((row) => row.rowKey === 'a')?.placeholder,
    ).toBe(false)
    expect(controller.progress.rows.get().get('a')).toMatchObject({
      progressKey: 'backup-17',
      current: 3,
      total: 11,
    })
  })

  it('takes a bar frame in for the placeholder of a row that left, not of one deleted', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: {} },
        { rowKey: 'b', slots: {} },
      ],
      2,
      true,
      null,
      null,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'moved_out',
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'deleted',
    })
    controller.apply()
    expect(controller.rows.get().every((row) => row.placeholder)).toBe(true)

    // The row that left comes back showing the last move of its work; the deleted one has
    // nobody left to take a bar down from under its placeholder.
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 5,
      total: 11,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-18',
      rowKey: 'b',
      current: 5,
      total: 11,
    })
    expect(controller.progress.rows.get().get('a')?.current).toBe(5)
    expect(controller.progress.rows.get().has('b')).toBe(false)
  })

  it('takes a row bar down with an own deletion of its row', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'a',
      current: 3,
      total: 11,
    })

    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.progress.rows.get().has('a')).toBe(false)
  })

  it('moves neither the count nor the marks when a bar arrives', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1, true, null, null)

    controller.ingestProgress({
      scope: 'row',
      progressKey: 'backup-17',
      rowKey: 'b',
      current: 3,
      total: 11,
    })

    // A bar is not a record of the set: it enters no count, takes no checkbox, and the
    // key it names need not be a row of the window at all.
    expect(controller.frame.footer.get().totalCount).toBe(1)
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a'])
    expect(controller.selection.count.get()).toBe(0)
  })
})

/**
 * Where the window sits in its set, and everything the reader reads out of that (HIL-1093).
 *
 * The scenario these are cut from is the one the ticket was opened on: a reader standing on
 * the second page of twenty rows, a row created above the window by somebody else, Show
 * pressed. The window that comes back holds the same rows it held — that is what Show is for
 * — but they are now rows 12 through 21 of twenty-one, and a client counting presses of Next
 * still calls that "page 2 of 3", offers a Next that leads nowhere, and leaves no way back.
 */
describe('TableViewportController window place', () => {
  /** Page size every window below is served at, which is what makes 21 rows three pages. */
  const PAGE_SIZE = 10

  const rowsFrom = (first: number, length: number): readonly TableRow[] =>
    Array.from({ length }, (_, index) => ({
      rowKey: `row-${index + first}`,
      slots: {},
    }))

  /** Rows of the tail window after Show: rows 12 through 21 of the set. */
  const tail = (): readonly TableRow[] => rowsFrom(12, PAGE_SIZE)

  function makePlaced(
    order: TableSortOrder = [{ field: 'id', direction: 'asc' }],
  ) {
    const sent: TableViewportDescriptor[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: (descriptor) => sent.push(descriptor),
      frame: { columns: [] },
    })
    const open = (
      rows: readonly TableRow[],
      totalCount: number,
      rowsBefore: number | null,
      firstAnchor: TableAnchor | null = null,
      lastAnchor: TableAnchor | null = null,
      edges: TableWindowEdges = {
        hasRowsBefore: false,
        hasRowsAfter: false,
      },
    ): void =>
      controller.ingestSubscriptionWindow(
        rows,
        totalCount,
        true,
        firstAnchor,
        lastAnchor,
        PAGE_SIZE,
        order,
        {},
        [],
        rowsBefore,
        edges,
      )

    return { controller, sent, open }
  }

  it('reads the page number and the shown range out of the place, not out of presses', () => {
    const { controller, open } = makePlaced()

    open(tail(), 21, 11, { id: 12 }, { id: 21 })

    const footer = controller.frame.footer.get()
    expect(footer.page).toBe(1)
    expect(footer.firstRow).toBe(12)
    expect(footer.lastRow).toBe(21)
    expect(footer.totalCount).toBe(21)
  })

  it('turns Next off on a window that ends the set, however it got there', () => {
    const { controller, open } = makePlaced()

    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    // Eleven before it and ten in it is the whole set: there is nothing behind this window,
    // even though its place is not the last page number the count allows.
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
  })

  it('publishes one fallback footer for an untracked tail while two searches are in flight', () => {
    const { controller, open, sent } = makePlaced()
    const firstPage = rowsFrom(1, PAGE_SIZE)
    const lastPage = rowsFrom(11, 6)
    open(
      firstPage,
      16,
      0,
      { id: 1 },
      { id: 10 },
      {
        hasRowsBefore: false,
        hasRowsAfter: true,
      },
    )
    controller.nextPage()
    const next = sent.at(-1)?.requestId
    expect(next).toEqual(expect.any(String))
    controller.ingestWindow(
      lastPage,
      16,
      true,
      { id: 11 },
      { id: 16 },
      10,
      10,
      next,
      { hasRowsBefore: true, hasRowsAfter: false },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(false)

    controller.ingestFrozen(1)
    controller.setSearch('first')
    const old = sent.at(-1)?.requestId
    controller.setSearch('latest')
    const latest = sent.at(-1)?.requestId
    expect(old).toEqual(expect.any(String))
    expect(latest).toEqual(expect.any(String))
    expect(latest).not.toBe(old)
    const footers: Array<ReturnType<typeof controller.frame.footer.get>> = []
    const stop = subscribeSignal(controller.frame.footer, (footer) => {
      footers.push(footer)
    })
    // An ASC catch-up and an unsorted untracked reply can deliver this same
    // frame. The latest Search still owns its request id in both cases.
    controller.ingestWindow(
      lastPage,
      13,
      true,
      { id: 11 },
      { id: 16 },
      10,
      7,
      undefined,
      { hasRowsBefore: true, hasRowsAfter: true },
    )
    stop()
    expect(controller.frozenSince.get()).toBeNull()
    expect(controller.lastAppliedWindowRequestId.get()).toBe(next)
    expect(controller.acceptsWindowResponse(latest)).toBe(true)
    expect(footers).toHaveLength(1)
    expect(footers[0]).toMatchObject({
      firstRow: 8,
      lastRow: 13,
      totalCount: 13,
      totalExact: true,
      hasPreviousPage: true,
      hasNextPage: true,
    })
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(
      lastPage.map((row) => row.rowKey),
    )
    controller.ingestWindow([], 0, true, null, null, 10, 0, old)
    controller.ingestRefusal('internal_error', old)
    expect(controller.frame.footer.get()).toEqual(footers[0])
    controller.ingestWindow(
      firstPage,
      16,
      true,
      { id: 1 },
      { id: 10 },
      10,
      0,
      latest,
      { hasRowsBefore: false, hasRowsAfter: true },
    )
    expect(controller.lastAppliedWindowRequestId.get()).toBe(latest)
    expect(controller.acceptsWindowResponse(latest)).toBe(false)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it.each(['freeze', 'matching refusal'] as const)(
    'uses the same untracked tail fallback after a %s with one outstanding Search',
    (recovery) => {
      const { controller, open, sent } = makePlaced()
      const lastPage = rowsFrom(11, 6)
      open(
        lastPage,
        16,
        10,
        { id: 11 },
        { id: 16 },
        {
          hasRowsBefore: true,
          hasRowsAfter: false,
        },
      )
      if (recovery === 'freeze') {
        controller.ingestFrozen(1)
      } else {
        controller.setSearch('refused')
        const refused = sent.at(-1)?.requestId
        expect(refused).toEqual(expect.any(String))
        controller.ingestRefusal('internal_error', refused)
        expect(controller.lastAppliedWindowRequestId.get()).toBe(refused)
      }
      controller.setSearch('latest')
      const latest = sent.at(-1)?.requestId
      expect(latest).toEqual(expect.any(String))

      controller.ingestWindow(
        lastPage,
        13,
        true,
        { id: 11 },
        { id: 16 },
        10,
        7,
        undefined,
        { hasRowsBefore: true, hasRowsAfter: true },
      )

      expect(controller.frame.footer.get()).toMatchObject({
        firstRow: 8,
        lastRow: 13,
        totalCount: 13,
        totalExact: true,
        hasPreviousPage: true,
        hasNextPage: true,
      })
      expect(controller.acceptsWindowResponse(latest)).toBe(true)
    },
  )

  it('keeps the chosen order across an untracked subscription window until its reply names one', () => {
    const { controller, sent, open } = makePlaced()
    const initialOrder = [{ field: 'id', direction: 'asc' }] as const
    const chosenOrder = [{ field: 'id', direction: 'desc' }] as const
    open(
      rowsFrom(1, PAGE_SIZE),
      20,
      0,
      { id: 1 },
      { id: 10 },
      {
        hasRowsBefore: false,
        hasRowsAfter: true,
      },
    )

    controller.setOrder(chosenOrder)
    const requestId = sent.at(-1)?.requestId
    expect(requestId).toEqual(expect.any(String))
    expect(sent.at(-1)?.sort).toEqual(chosenOrder)

    controller.ingestSubscriptionWindow(
      rowsFrom(11, PAGE_SIZE),
      20,
      true,
      { id: 11 },
      { id: 20 },
      PAGE_SIZE,
      initialOrder,
      controller.filter.get(),
      [],
      10,
      { hasRowsBefore: true, hasRowsAfter: false },
    )
    expect(controller.order.get()).toEqual(chosenOrder)
    expect(controller.hasPendingWindowRequest).toBe(true)

    controller.ingestWindow(
      rowsFrom(1, PAGE_SIZE),
      20,
      true,
      { id: 1 },
      { id: 10 },
      PAGE_SIZE,
      0,
      requestId,
      { hasRowsBefore: false, hasRowsAfter: true },
      { sort: undefined },
    )

    expect(controller.order.get()).toBeUndefined()
    expect(controller.hasPendingWindowRequest).toBe(false)
  })

  it('confirms the exact tail edge from a declared sort and from live counts', () => {
    const { controller, open, sent } = makePlaced()
    const lastPage = rowsFrom(11, 6)
    open(
      rowsFrom(1, 10),
      16,
      0,
      { id: 1 },
      { id: 10 },
      {
        hasRowsBefore: false,
        hasRowsAfter: true,
      },
    )
    controller.ingestFrozen(1)
    controller.setSearch('first')
    controller.setSearch('latest')
    const latest = sent.at(-1)?.requestId
    expect(latest).toEqual(expect.any(String))
    const footers: Array<ReturnType<typeof controller.frame.footer.get>> = []
    const stop = subscribeSignal(controller.frame.footer, (footer) => {
      footers.push(footer)
    })

    controller.ingestSubscriptionWindow(
      lastPage,
      13,
      true,
      { id: 11 },
      { id: 16 },
      PAGE_SIZE,
      [{ field: 'id', direction: 'asc' }],
      controller.filter.get(),
      [],
      7,
      { hasRowsBefore: true, hasRowsAfter: false },
    )

    stop()
    expect(footers).toHaveLength(1)
    expect(footers[0]).toMatchObject({
      firstRow: 8,
      lastRow: 13,
      totalCount: 13,
      totalExact: true,
      hasPreviousPage: true,
      hasNextPage: false,
    })
    expect(controller.acceptsWindowResponse(latest)).toBe(true)

    controller.ingestCount(13, true, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    controller.ingestCount(13, true, false)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    controller.ingestCount(13, true, true)
    controller.ingestCount(13, false)
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 8,
      lastRow: 13,
      totalCount: 13,
      totalExact: false,
      hasNextPage: true,
    })
  })

  it('confirms the Next word for an explicitly sorted short Back window', () => {
    const { controller, open, sent } = makePlaced()
    open(
      rowsFrom(11, 6),
      16,
      10,
      { id: 11 },
      { id: 16 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )
    controller.prevPage()
    const back = sent.at(-1)?.requestId
    expect(back).toEqual(expect.any(String))
    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 11 },
      anchorDirection: 'before',
    })
    controller.ingestWindow(
      rowsFrom(1, 10),
      16,
      true,
      { id: 1 },
      { id: 10 },
      10,
      0,
      back,
      { hasRowsBefore: false, hasRowsAfter: true },
    )
    open(
      rowsFrom(5, 6),
      9,
      0,
      { id: 5 },
      { id: 10 },
      {
        hasRowsBefore: false,
        hasRowsAfter: true,
      },
    )

    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 6,
      totalCount: 9,
      pageCount: 1,
      hasNextPage: true,
    })
  })

  it.each([
    {
      snapshot: 'empty',
      shown: 0,
      total: 13,
      exact: true,
      limit: 10,
      before: 7,
      hasRowsAfter: true,
      next: false,
    },
    {
      snapshot: 'unbounded',
      shown: 13,
      total: 13,
      exact: true,
      limit: 0,
      before: 0,
      hasRowsAfter: true,
      next: true,
    },
    {
      snapshot: 'inexact',
      shown: 6,
      total: 13,
      exact: false,
      limit: 10,
      before: 0,
      hasRowsAfter: false,
      next: false,
    },
    {
      snapshot: 'without a place',
      shown: 6,
      total: 13,
      exact: true,
      limit: 10,
      before: null,
      hasRowsAfter: true,
      next: true,
    },
  ])(
    'reads the server word and the address for a recovered $snapshot snapshot',
    ({ shown, total, exact, limit, before, hasRowsAfter, next }) => {
      const { controller, open } = makePlaced()
      open(
        rowsFrom(1, 10),
        16,
        0,
        { id: 1 },
        { id: 10 },
        {
          hasRowsBefore: false,
          hasRowsAfter: true,
        },
      )
      controller.ingestFrozen(1)
      controller.setSearch('first')
      controller.setSearch('latest')

      controller.ingestWindow(
        rowsFrom(1, shown),
        total,
        exact,
        shown === 0 ? null : { id: 1 },
        shown === 0 ? null : { id: shown },
        limit,
        before,
        undefined,
        { hasRowsBefore: false, hasRowsAfter },
      )

      expect(controller.frame.footer.get().hasNextPage).toBe(next)
    },
  )

  it.each(['unsorted', 'requested', 'superseded unsorted'] as const)(
    'uses the fallback for a catch-up whose order is %s',
    (order) => {
      const { controller, open, sent } = makePlaced(
        order === 'superseded unsorted'
          ? [{ field: 'id', direction: 'asc' }]
          : [],
      )
      open(
        rowsFrom(11, 6),
        16,
        10,
        { id: 11 },
        { id: 16 },
        {
          hasRowsBefore: true,
          hasRowsAfter: false,
        },
      )
      if (order === 'requested') {
        controller.setOrder([{ field: 'id', direction: 'asc' }])
        controller.ingestRefusal('internal_error')
      } else {
        controller.ingestFrozen(1)
      }
      if (order === 'superseded unsorted') controller.setOrder([])
      controller.setSearch('first')
      controller.setSearch('latest')
      const requestId = sent.at(-1)?.requestId
      expect(requestId).toEqual(expect.any(String))

      controller.ingestWindow(
        rowsFrom(11, 6),
        13,
        true,
        { id: 11 },
        { id: 16 },
        10,
        7,
        undefined,
        { hasRowsBefore: true, hasRowsAfter: true },
      )

      expect(controller.frame.footer.get()).toMatchObject({
        firstRow: 8,
        lastRow: 13,
        hasNextPage: true,
      })
      expect(controller.acceptsWindowResponse(requestId)).toBe(true)
    },
  )

  it('keeps Next off when rows are announced above or inside a tail window', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    controller.ingestAnnounce('new-above', 'above', 22, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    controller.ingestAnnounce('new-inside', 'inside', 23, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.frame.footer.get().totalCount).toBe(23)
    expect(controller.rowsBefore.get()).toBe(11)
  })

  it('keeps Next available after deletes above it when the server still finds rows after it', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      23,
      10,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.ingestCount(20, true, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    controller.ingestCount(19, true, false)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
  })

  it('turns Next on and off when a count keeps the total and only the edge changes', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(false)

    // The total is the one the window already holds. Next follows the word in the frame.
    controller.ingestCount(21, true, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    expect(controller.frame.footer.get().totalCount).toBe(21)

    controller.ingestCount(21, true, false)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.frame.footer.get().totalCount).toBe(21)
  })

  it('does not change the edge for an in-window removal, before or after Apply', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      10,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )

    controller.ingestCount(20, true)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'row-12',
      reason: 'deleted',
    })
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    controller.apply()
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it('opens Next when an own create pushes a row beyond the window', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(false)

    controller.ingestOwnCreate(
      { rowKey: 'new', slots: {} },
      0,
      22,
      true,
      { id: 12 },
      { id: 20 },
    )

    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it('keeps a tail append in the window without inventing rows after it', () => {
    const { controller, open } = makePlaced()
    open(
      tail().slice(0, 5),
      16,
      11,
      { id: 12 },
      { id: 16 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    controller.ingestAppend({ rowKey: 'new', slots: {} }, 17, true, null, null)

    expect(controller.frame.footer.get().hasNextPage).toBe(false)
  })

  it('pages after the last appended row when more rows arrive', () => {
    const { controller, sent, open } = makePlaced()
    open(
      tail().slice(0, 5),
      16,
      11,
      { id: 12 },
      { id: 16 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    controller.ingestAppend(
      { rowKey: 'row-17', slots: {} },
      17,
      true,
      { id: 12 },
      { id: 17 },
    )
    controller.ingestCount(18, true, true)
    controller.nextPage()

    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 17 },
      anchorDirection: 'after',
    })
  })

  it('pages from the new last row after an own create pushes the old last row down', () => {
    const { controller, sent, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    controller.ingestOwnCreate(
      { rowKey: 'new', slots: {} },
      0,
      22,
      true,
      { id: 11 },
      { id: 20 },
    )
    controller.nextPage()

    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 20 },
      anchorDirection: 'after',
    })
  })

  it('pages back from the new first row after an own create at an after-anchor window', () => {
    const { controller, sent, open } = makePlaced()
    open(
      tail(),
      31,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    controller.nextPage()
    const next = sent.at(-1)?.requestId
    const nextRows = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 22}`,
      slots: {},
    }))
    controller.ingestWindow(
      nextRows,
      31,
      true,
      { id: 22 },
      { id: 31 },
      PAGE_SIZE,
      21,
      next,
      { hasRowsBefore: true, hasRowsAfter: false },
    )

    controller.ingestOwnCreate(
      { rowKey: 'new', slots: {} },
      0,
      32,
      true,
      { id: 21 },
      { id: 30 },
    )
    controller.prevPage()

    expect(sent.at(-1)).toMatchObject({
      anchor: { id: 21 },
      anchorDirection: 'before',
    })
  })

  it('pushes the top row out of a full Back window and makes Back find it', () => {
    const { controller, sent, open } = makePlaced()
    const secondPage = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 11}`,
      slots: {},
    }))
    open(
      secondPage,
      20,
      10,
      { id: 11 },
      { id: 20 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )
    controller.prevPage()
    const previous = sent.at(-1)?.requestId
    const firstPage = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 1}`,
      slots: {},
    }))
    controller.ingestWindow(
      firstPage,
      20,
      true,
      { id: 1 },
      { id: 10 },
      PAGE_SIZE,
      0,
      previous,
      { hasRowsBefore: false, hasRowsAfter: true },
    )
    expect(controller.frame.footer.get().hasPreviousPage).toBe(false)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.ingestOwnCreate(
      { rowKey: 'new', slots: {} },
      4,
      21,
      true,
      { id: 2 },
      { id: 10 },
    )

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'row-2',
      'row-3',
      'row-4',
      'row-5',
      'new',
      'row-6',
      'row-7',
      'row-8',
      'row-9',
      'row-10',
    ])
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    expect(controller.frame.footer.get().hasPreviousPage).toBe(true)
    expect(controller.rowsBefore.get()).toBe(0)
    controller.prevPage()
    expect(sent.at(-1)).toMatchObject({
      anchor: null,
      anchorDirection: 'after',
    })
  })

  it('does not evict a row from a short Back window', () => {
    const { controller, open, sent } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    controller.prevPage()
    const previous = sent.at(-1)?.requestId
    controller.ingestWindow(
      tail().slice(0, 5),
      16,
      true,
      { id: 7 },
      { id: 11 },
      PAGE_SIZE,
      6,
      previous,
      { hasRowsBefore: true, hasRowsAfter: true },
    )

    controller.ingestOwnCreate(
      { rowKey: 'new', slots: {} },
      2,
      17,
      true,
      { id: 7 },
      { id: 11 },
    )

    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'row-12',
      'row-13',
      'new',
      'row-14',
      'row-15',
      'row-16',
    ])
    expect(controller.rowsBefore.get()).toBe(6)
  })

  it('clears a top eviction when a new window arrives, the table refuses, or the address resets', () => {
    const firstPage = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 1}`,
      slots: {},
    }))
    const secondPage = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 11}`,
      slots: {},
    }))
    const createPushed = () => {
      const { controller, open, sent } = makePlaced()
      open(
        secondPage,
        20,
        10,
        { id: 11 },
        { id: 20 },
        {
          hasRowsBefore: true,
          hasRowsAfter: false,
        },
      )
      controller.prevPage()
      const previous = sent.at(-1)?.requestId
      controller.ingestWindow(
        firstPage,
        20,
        true,
        { id: 1 },
        { id: 10 },
        PAGE_SIZE,
        0,
        previous,
        { hasRowsBefore: false, hasRowsAfter: true },
      )
      controller.ingestOwnCreate(
        { rowKey: 'new', slots: {} },
        1,
        21,
        true,
        { id: 2 },
        { id: 10 },
      )
      expect(controller.frame.footer.get().hasPreviousPage).toBe(true)
      return controller
    }

    const afterWindow = createPushed()
    afterWindow.ingestWindow(
      firstPage,
      20,
      true,
      { id: 1 },
      { id: 10 },
      PAGE_SIZE,
      0,
      undefined,
      { hasRowsBefore: false, hasRowsAfter: true },
    )
    expect(afterWindow.frame.footer.get().hasPreviousPage).toBe(false)

    const afterRefusal = createPushed()
    afterRefusal.ingestRefusal('table_not_served')
    expect(afterRefusal.frame.footer.get().hasPreviousPage).toBe(false)

    const afterReset = createPushed()
    afterReset.setSort('id')
    expect(afterReset.frame.footer.get().hasPreviousPage).toBe(false)
  })

  it('keeps the last edge word when an inexact count arrives without one', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.ingestCount(500, false)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    controller.ingestCount(500, false)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it('keeps the edge word when append and own-create carry an inexact count', () => {
    const { controller, open } = makePlaced()
    open(
      tail().slice(0, 9),
      20,
      11,
      { id: 12 },
      { id: 20 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    controller.ingestAppend(
      { rowKey: 'new', slots: {} },
      500,
      false,
      { id: 12 },
      { id: 21 },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    open(
      tail().slice(0, 5),
      30,
      11,
      { id: 12 },
      { id: 16 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    controller.ingestOwnCreate(
      { rowKey: 'own', slots: {} },
      0,
      500,
      false,
      { id: 12 },
      { id: 16 },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it('clears Next when an unordered window says no rows stand after it', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.ingestWindow(
      tail(),
      21,
      true,
      { id: 12 },
      { id: 21 },
      PAGE_SIZE,
      11,
      undefined,
      { hasRowsBefore: true, hasRowsAfter: false },
      { sort: undefined },
    )

    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.order.get()).toBeUndefined()
  })

  it('forgets the edge with the address when the order changes', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.setOrder([{ field: 'id', direction: 'desc' }])
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
  })

  it('keeps Back on wherever anything stands to the left', () => {
    const { controller, open } = makePlaced()

    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    expect(controller.frame.footer.get().hasPreviousPage).toBe(true)
  })

  it('pages back from the window standing between two pages by its own first row', () => {
    const { controller, sent, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )

    controller.prevPage()

    expect(sent.at(-1)?.anchor).toEqual({ id: 12 })
    expect(sent.at(-1)?.anchorDirection).toBe('before')
  })

  it('asks for the start of the set when less than a page stands to the left', () => {
    const { controller, sent, open } = makePlaced()
    // The window one press back from the tail: rows 2 through 11, one row to its left.
    open(
      tail(),
      21,
      1,
      { id: 2 },
      { id: 11 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )

    controller.prevPage()

    // Not "the rows before row 2", which would be a first page of one row while the row the
    // reader came back for sits at the top of the set.
    expect(sent.at(-1)?.anchor).toBeNull()
    expect(sent.at(-1)?.anchorDirection).toBe('after')
    expect(sent.at(-1)?.pageIndex).toBeNull()
  })

  it('pages back from an empty numbered page by number, that address having no anchor', () => {
    const { controller, sent, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )
    controller.setPage(2)
    // The rows the third page held went away while it was being asked for, so what comes
    // back is empty and sits where that page would have begun.
    open([], 21, 20, null, null, {
      hasRowsBefore: true,
      hasRowsAfter: false,
    })

    controller.prevPage()

    expect(sent.at(-1)?.pageIndex).toBe(1)
    expect(sent.at(-1)?.anchor).toBeNull()
  })

  it('pages back from an empty anchored window by reading its address the other way', () => {
    const { controller, sent, open } = makePlaced()
    const first = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 1}`,
      slots: {},
    }))
    open(
      first,
      21,
      0,
      { id: 1 },
      { id: 10 },
      {
        hasRowsBefore: false,
        hasRowsAfter: true,
      },
    )
    controller.nextPage()
    // Asked for the rows after row 10 and given none: an address past the end of the set
    // stands behind the whole of it.
    open([], 21, 21, null, null, {
      hasRowsBefore: true,
      hasRowsAfter: false,
    })

    controller.prevPage()

    expect(sent.at(-1)?.anchor).toEqual({ id: 10 })
    expect(sent.at(-1)?.anchorDirection).toBe('before')
  })

  it('offers a way on from an empty window that was asked for backwards', () => {
    const { controller, sent, open } = makePlaced()
    const second = Array.from({ length: PAGE_SIZE }, (_, index) => ({
      rowKey: `row-${index + 11}`,
      slots: {},
    }))
    open(
      second,
      21,
      10,
      { id: 11 },
      { id: 20 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )
    controller.prevPage()
    // Asked for the rows before row 11 and given none — somebody deleted the first page
    // while it was being asked for. Nothing stands to the left of an address like that.
    open([], 11, 0, null, null, {
      hasRowsBefore: false,
      hasRowsAfter: true,
    })

    expect(controller.frame.footer.get().hasPreviousPage).toBe(false)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)

    controller.nextPage()

    expect(sent.at(-1)?.anchor).toEqual({ id: 11 })
    expect(sent.at(-1)?.anchorDirection).toBe('after')
  })

  it('leaves the place where the window put it when a row is announced above it', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      11,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: false,
      },
    )

    controller.ingestAnnounce('row-1', 'above', 22, true)

    // The footer would otherwise travel under a reader who pressed nothing. The next window
    // is what makes the place true again.
    expect(controller.rowsBefore.get()).toBe(11)
    expect(controller.frame.footer.get().firstRow).toBe(12)
  })

  it('keeps both sides closed when their server words have no address', () => {
    const { controller, sent, open } = makePlaced()
    open([], 21, null, null, null, {
      hasRowsBefore: true,
      hasRowsAfter: true,
    })
    const asked = sent.length

    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    expect(controller.frame.footer.get().hasPreviousPage).toBe(false)

    controller.nextPage()

    expect(sent.length).toBe(asked)
  })

  it('counts presses where the window reports no place at all', () => {
    const { controller, open } = makePlaced()
    open(
      tail(),
      21,
      null,
      { id: 12 },
      { id: 21 },
      {
        hasRowsBefore: true,
        hasRowsAfter: true,
      },
    )

    expect(controller.rowsBefore.get()).toBeNull()
    expect(controller.frame.footer.get().page).toBe(0)
    expect(controller.frame.footer.get().firstRow).toBe(1)
  })

  it.each([
    { direction: 'Next', edge: 'last', side: 'after' },
    { direction: 'Back', edge: 'first', side: 'before' },
  ] as const)(
    'keeps the $edge address after its row leaves for $direction',
    ({ direction, side }) => {
      const { controller, sent, open } = makeController(1, [
        { field: 'id', direction: 'asc' },
      ])
      open([{ rowKey: 'only', slots: {} }], 8, true, { id: 8 }, { id: 8 }, [], {
        hasRowsBefore: true,
        hasRowsAfter: true,
      })
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'only',
        reason: 'deleted',
      })
      controller.apply()

      if (direction === 'Next') controller.nextPage()
      else controller.prevPage()

      expect(sent.at(-1)).toMatchObject({
        anchor: { id: 8 },
        anchorDirection: side,
      })
    },
  )

  it('clears both edge words at exact zero and keeps them clear through a pending removal and one append', () => {
    const { controller, open } = makePlaced()
    open(
      [{ rowKey: 'only', slots: { name: 'still here until Apply' } }],
      2,
      0,
      {
        id: 1,
      },
      { id: 1 },
      { hasRowsBefore: false, hasRowsAfter: true },
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'only',
      reason: 'deleted',
    })
    expect(controller.pendingCount.get()).toBe(1)

    controller.ingestCount(0, true)
    expect(controller.rows.get()[0]?.row?.slots).toEqual({
      name: 'still here until Apply',
    })
    expect(controller.frame.footer.get()).toMatchObject({
      totalCount: 0,
      hasPreviousPage: false,
      hasNextPage: false,
    })
    expect(controller.pendingCount.get()).toBe(1)

    controller.ingestAppend(
      { rowKey: 'replacement', slots: {} },
      1,
      true,
      { id: 2 },
      { id: 2 },
    )
    expect(controller.frame.footer.get()).toMatchObject({
      totalCount: 1,
      hasPreviousPage: false,
      hasNextPage: false,
    })
    expect(controller.pendingCount.get()).toBe(1)

    controller.apply()

    expect(
      controller.rows.get().map((row) => [row.rowKey, row.placeholder]),
    ).toEqual([
      ['only', true],
      ['replacement', false],
    ])
    expect(controller.frame.footer.get()).toMatchObject({
      totalCount: 1,
      hasPreviousPage: false,
      hasNextPage: false,
    })
    expect(controller.pendingCount.get()).toBe(0)
  })
})

describe('TableViewportController focus', () => {
  // A table whose rows open a dialog: it wires sendFocus, and its window holds two rows.
  function makeFocusedController() {
    const focus: string[] = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: () => {},
      frame: { columns: [] },
      sendFocus: (rowKey) => focus.push(rowKey),
    })
    const rowA: TableRow = { rowKey: 'a', slots: { v: 1 } }
    const rowB: TableRow = { rowKey: 'b', slots: { v: 2 } }
    controller.ingestSubscriptionWindow(
      [rowA, rowB],
      2,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    return { controller, focus, rowA, rowB }
  }

  it('takes a fresh row into focus and tells the server', () => {
    const { controller, focus, rowA } = makeFocusedController()

    expect(controller.focusedRow.get()).toBeUndefined()
    expect(controller.focusRow('a')).toEqual(rowA)
    expect(focus).toEqual(['a'])
    expect(controller.focusedRow.get()).toEqual(rowA)
  })

  it('resolves what waits on the row first, as applyAndResolve does', () => {
    const { controller } = makeFocusedController()
    const moved: TableRow = { rowKey: 'a', slots: { v: 9 } }
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: moved,
      position: 1,
    })
    expect(controller.rows.get()[0]?.pending).toBe('move')

    expect(controller.focusRow('a')).toEqual(moved)
    expect(controller.rows.get().map((row) => row.pending)).toEqual([
      null,
      null,
    ])
    expect(controller.rows.get()[1]?.row).toEqual(moved)
  })

  it('declines a placeholder and a key off the window, holding nothing', () => {
    const { controller, focus } = makeFocusedController()
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()

    expect(controller.focusRow('a')).toBeNull()
    expect(controller.focusRow('nowhere')).toBeNull()
    expect(focus).toEqual([])
    expect(controller.focusedRow.get()).toBeUndefined()
  })

  it('refuses a table that wired no sendFocus', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)

    // The old silent hole — a dialog reading a row nobody follows — is not a state to fall
    // back into: a table whose rows open a dialog wires the sender, or the dialog throws.
    expect(() => controller.focusRow('a')).toThrow(/sendFocus/)
  })

  it('takes the body off every frame about the row, before the gate', () => {
    const { controller } = makeFocusedController()
    controller.focusRow('a')

    const updated: TableRow = { rowKey: 'a', slots: { v: 3 } }
    controller.ingestDelta({ kind: 'row_updated', rowKey: 'a', row: updated })
    expect(controller.focusedRow.get()).toEqual(updated)

    // A move waits for Apply on the screen; the dialog reads the moved row at once.
    const moved: TableRow = { rowKey: 'a', slots: { v: 4 } }
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: moved,
      position: 1,
    })
    expect(controller.focusedRow.get()).toEqual(moved)
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: 'a',
      row: updated,
      pending: 'move',
    })

    // So does a removal that carries the body: the row left the window, not the world.
    const left: TableRow = { rowKey: 'a', slots: { v: 5 } }
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      row: left,
    })
    expect(controller.focusedRow.get()).toEqual(left)
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: 'a',
      row: updated,
      pending: 'remove',
    })
  })

  it('reads undefined off a removal without a body: the row is gone', () => {
    const { controller } = makeFocusedController()
    controller.focusRow('a')

    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })

    expect(controller.focusedRow.get()).toBeUndefined()
  })

  it('gives a second departure of a row whose placeholder stands no wait', () => {
    const { controller } = makeFocusedController()
    controller.focusRow('a')
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'moved_out',
      row: { rowKey: 'a', slots: { v: 6 } },
    })
    controller.apply()
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: 'a',
      occurrence: 1,
      placeholder: true,
    })

    // The server follows the row past the window and says it left again; the placeholder is
    // all the screen has under that key, and a badge whose Apply changes nothing is a defect.
    const again: TableRow = { rowKey: 'a', slots: { v: 7 } }
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      row: again,
    })

    expect(controller.focusedRow.get()).toEqual(again)
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]).toMatchObject({
      rowKey: 'a',
      occurrence: 1,
      placeholder: true,
      pending: null,
    })
  })

  it('says the focus again with every window, taking the body from it when the row came', () => {
    const { controller, focus } = makeFocusedController()
    controller.focusRow('b')

    const fresh: TableRow = { rowKey: 'b', slots: { v: 22 } }
    controller.ingestWindow([fresh], 1, true, null, null, 10)
    expect(focus).toEqual(['b', 'b'])
    expect(controller.focusedRow.get()).toEqual(fresh)

    // A window without the row keeps the body as it was: the server answers the re-sent focus
    // with the row's current body, or with nothing when the row is gone.
    controller.ingestWindow(
      [{ rowKey: 'c', slots: {} }],
      1,
      true,
      null,
      null,
      10,
    )
    expect(focus).toEqual(['b', 'b', 'b'])
    expect(controller.focusedRow.get()).toEqual(fresh)
  })

  it('takes an appended row as the body when it is the one in focus', () => {
    const { controller } = makeFocusedController()
    controller.focusRow('b')
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'moved_out',
      row: { rowKey: 'b', slots: { v: 2 } },
    })
    controller.apply()

    const back: TableRow = { rowKey: 'b', slots: { v: 23 } }
    controller.ingestAppend(back, 2, true, null, null)

    expect(controller.focusedRow.get()).toEqual(back)
  })

  it('releases the focus with an empty key, once, and reads nothing after', () => {
    const { controller, focus } = makeFocusedController()
    controller.focusRow('a')

    controller.releaseFocus()
    expect(focus).toEqual(['a', ''])
    expect(controller.focusedRow.get()).toBeUndefined()

    // Nothing to let go of twice, and a frame about the row moves nothing any more.
    controller.releaseFocus()
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { v: 8 } },
    })
    expect(focus).toEqual(['a', ''])
    expect(controller.focusedRow.get()).toBeUndefined()
  })

  it('a second focus on the table replaces the first', () => {
    const { controller, focus, rowB } = makeFocusedController()
    controller.focusRow('a')

    expect(controller.focusRow('b')).toEqual(rowB)
    expect(focus).toEqual(['a', 'b'])
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { v: 8 } },
    })
    expect(controller.focusedRow.get()).toEqual(rowB)
  })
})

/** Fake numeric captures exercise the owner boundary without claiming DOM measurements. */
function captureGeometry(
  controller: TableViewportController<TableRow>,
  extent: () => { main: number; work: number; detail: number; gap: number },
) {
  const capture = vi.fn((request: TableGeometryCaptureRequest) => {
    const parts = extent()

    return {
      records: request.records.map((measurement) => ({
        measurement,
        extent: {
          ...parts,
          total: parts.main + parts.work + parts.detail + parts.gap,
        },
        workGap: parts.work > 0 ? 2 : 0,
      })),
      tracks: {
        layout: request.layout,
        tracks: { columnKeys: ['name'], widths: [123.5], tableWidth: 123.5 },
      },
    }
  })
  const registration = controller.geometry.register(capture)

  return { registration, capture }
}

describe('TableViewportController retained presentation', () => {
  it('invalidates text/parts live measurements while retaining occurrences, detail and departed allocations', () => {
    const columns = createSignal<readonly HilosTableColumn[]>([
      { key: 'name', label: 'Name', heightContent: 'text' },
      { key: 'detail', label: 'Detail', detail: true },
    ])
    const sent = vi.fn()
    const rendered = vi.fn()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: sent,
      sendRendered: rendered,
      frame: {
        rowHeight: { mode: 'lines', count: 3 },
        columns: () => columns.get(),
      },
    })
    controller.ingestSubscriptionWindow(
      ['a', 'b'].map((rowKey) => ({ rowKey, slots: {} })),
      2,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )
    controller.expandRow('a', true)
    const { registration } = captureGeometry(controller, () => ({
      main: 40.25,
      work: 10,
      detail: 20,
      gap: 2.25,
    }))
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'deleted',
      own: true,
    })
    const oldTickets = (['wide', 'card'] as const).map((projection) => {
      const measurement = registration.measurement('a', projection)!
      registration.measure({
        measurement,
        extent: { main: 40, work: 0, detail: 20, gap: 2, total: 62 },
        workGap: 0,
      })
      return measurement
    })
    const occurrences = controller.rows
      .get()
      .map(({ occurrence }) => occurrence)
    const departed = (['wide', 'card'] as const).map((projection) =>
      registration.record('b', projection),
    )
    const descriptor = controller.descriptor()
    rendered.mockClear()

    // A label-only replacement keeps the measured text layout usable.
    columns.set(
      columns.get().map((column) => ({ ...column, label: `${column.label}!` })),
    )
    expect(registration.measurement('a', 'wide')).toBe(oldTickets[0])
    columns.set(
      columns
        .get()
        .map((column) =>
          column.key === 'name'
            ? { ...column, heightContent: 'parts' }
            : column,
        ),
    )

    for (const [index, projection] of (['wide', 'card'] as const).entries()) {
      expect(registration.measurement('a', projection)).not.toBe(
        oldTickets[index],
      )
      expect(registration.record('a', projection)?.live).toBeNull()
      expect(registration.record('b', projection)).toEqual(departed[index])
      expect(registration.record('b', projection)?.retained).toBe(72.5)
      registration.measure({
        measurement: oldTickets[index]!,
        extent: { main: 1, work: 0, detail: 0, gap: 0, total: 1 },
        workGap: 0,
      })
      expect(registration.record('a', projection)?.live).toBeNull()
    }
    expect(controller.rows.get().map(({ occurrence }) => occurrence)).toEqual(
      occurrences,
    )
    expect(controller.rows.get()[0]?.expanded).toBe(true)
    expect(controller.frame.rowHeight).toEqual({ mode: 'lines', count: 3 })
    expect(controller.descriptor()?.rendered).toEqual(['name', 'detail'])
    expect(controller.descriptor()).toEqual(descriptor)
    expect(sent).not.toHaveBeenCalled()
    expect(rendered).not.toHaveBeenCalled()
    controller.dispose()
  })

  it.each(['before-removal', 'before-apply', 'after-apply'] as const)(
    'G06 retains slots and converges live metadata with count %s',
    (timing) => {
      const { controller, open, sent } = makeController(2)
      open(
        [{ rowKey: 'a', slots: { secret: 'live until Apply' } }],
        1,
        true,
        { id: 1 },
        { id: 1 },
      )
      const descriptor = controller.descriptor()
      const { registration } = captureGeometry(controller, () => ({
        main: 70.25,
        work: 0,
        detail: 30.5,
        gap: 2.25,
      }))
      if (timing === 'before-removal') controller.ingestCount(0, true)
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'a',
        reason: 'deleted',
      })
      if (timing === 'before-apply') controller.ingestCount(0, true)
      expect(controller.rows.get()[0]?.row?.slots).toEqual({
        secret: 'live until Apply',
      })
      expect(controller.pendingCount.get()).toBe(1)
      controller.apply()
      if (timing === 'after-apply') controller.ingestCount(0, true)
      expect(controller.rows.get()).toHaveLength(1)
      expect(controller.rows.get()[0]).toMatchObject({
        rowKey: 'a',
        occurrence: 1,
        row: null,
        placeholder: true,
        pending: null,
        removal: 'deleted',
        selected: false,
        expanded: false,
      })
      expect(controller.frame.body.get()).toBe('rows')
      expect(controller.frame.footer.get()).toMatchObject({
        firstRow: 0,
        lastRow: 0,
        totalCount: 0,
        hasNextPage: false,
      })
      expect(controller.pendingCount.get()).toBe(0)
      expect(controller.applyAndResolve('a')).toBeNull()
      expect(registration.record('a', 'wide')?.retained).toBe(103)
      expect(controller.descriptor()).toEqual(descriptor)
      expect(sent).toEqual([])
    },
  )

  it('G07 counts live membership in a mixed window and appends strictly after its slots', () => {
    const { controller, open } = makeController(3)
    open(
      ['a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: {} })),
      3,
    )
    const { registration } = captureGeometry(controller, () => ({
      main: 41.5,
      work: 0,
      detail: 0,
      gap: 2,
    }))
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'left_set',
    })
    controller.apply()
    controller.ingestCount(2, true)
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 2,
      totalCount: 2,
    })
    controller.ingestAppend(
      { rowKey: 'd', slots: {} },
      3,
      true,
      { id: 1 },
      { id: 4 },
    )
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'a',
      'b',
      'c',
      'd',
    ])
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 3,
      totalCount: 3,
    })
    expect(registration.record('b', 'wide')?.retained).toBe(43.5)
    expect(registration.tracks()).toEqual({
      columnKeys: ['name'],
      widths: [123.5],
      tableWidth: 123.5,
    })
  })

  it('G07 uses live capacity after many departures, keeping history through own-create and eviction', () => {
    const { controller, open } = makeController(2)
    open()
    for (let index = 0; index < 25; index++) {
      const rowKey = `gone-${index}`
      controller.ingestAppend({ rowKey, slots: {} }, 1, true, null, null)
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey,
        reason: 'deleted',
        own: true,
      })
      controller.ingestCount(0, true)
    }
    controller.ingestAppend(
      { rowKey: 'a', slots: {} },
      1,
      false,
      { id: 1 },
      { id: 1 },
    )
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    controller.ingestOwnCreate(
      { rowKey: 'c', slots: {} },
      1,
      2,
      false,
      { id: 1 },
      { id: 2 },
    )
    expect(controller.rows.get()).toHaveLength(27)
    expect(
      controller.rows
        .get()
        .slice(-2)
        .map((row) => row.rowKey),
    ).toEqual(['a', 'c'])
    expect(controller.frame.footer.get().hasNextPage).toBe(false)
    controller.ingestOwnCreate(
      { rowKey: 'b', slots: {} },
      1,
      3,
      true,
      { id: 1 },
      { id: 2 },
    )
    expect(controller.rows.get()).toHaveLength(27)
    expect(
      controller.rows
        .get()
        .slice(-2)
        .map((row) => row.rowKey),
    ).toEqual(['a', 'b'])
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
    expect(controller.rows.get().filter((row) => row.placeholder)).toHaveLength(
      25,
    )
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 2,
      totalCount: 3,
    })
  })

  it('preserves the before-edge eviction direction with retained slots', () => {
    const { controller, open } = makeController(2, [
      { field: 'id', direction: 'asc' },
    ])
    open(
      ['a', 'b'].map((rowKey) => ({ rowKey, slots: {} })),
      8,
      true,
      { id: 3 },
      { id: 4 },
      [],
      { hasRowsBefore: true, hasRowsAfter: true },
    )
    controller.setPage(2)
    controller.ingestWindow(
      ['e', 'f'].map((rowKey) => ({ rowKey, slots: {} })),
      8,
      true,
      { id: 5 },
      { id: 6 },
      2,
      4,
      undefined,
      { hasRowsBefore: true, hasRowsAfter: true },
    )
    controller.prevPage()
    controller.ingestWindow(
      ['c', 'd'].map((rowKey) => ({ rowKey, slots: {} })),
      8,
      true,
      { id: 3 },
      { id: 4 },
      2,
      2,
      undefined,
      { hasRowsBefore: true, hasRowsAfter: true },
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'c',
      reason: 'deleted',
      own: true,
    })
    controller.ingestAppend(
      { rowKey: 'f', slots: {} },
      8,
      true,
      { id: 4 },
      { id: 6 },
    )
    const { registration, capture } = captureGeometry(controller, () => ({
      main: 40,
      work: 0,
      detail: 0,
      gap: 2,
    }))
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'd',
      row: { rowKey: 'd', slots: { changed: true } },
    })
    controller.expandRow('d', true)
    const old = registration.measurement('d', 'wide')
    capture.mockClear()
    controller.ingestOwnCreate(
      { rowKey: 'e', slots: {} },
      0,
      9,
      true,
      { id: 5 },
      { id: 6 },
    )
    expect(capture).toHaveBeenCalledTimes(1)
    expect(
      capture.mock.calls[0]?.[0].records.map((ticket) => ticket.record.rowKey),
    ).toEqual(['d', 'd', 'd', 'f', 'f', 'f'])
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'c',
      'e',
      'f',
    ])
    expect(controller.pendingCount.get()).toBe(0)
    expect(registration.record('d', 'wide')).toBeNull()
    if (old === null) throw new Error('missing departing ticket')
    registration.measure({
      measurement: old,
      extent: { main: 999, work: 0, detail: 0, gap: 0, total: 999 },
      workGap: 0,
    })
    expect(registration.record('d', 'wide')).toBeNull()
  })

  it('prepares every removal and mount before publishing the first placeholder', () => {
    const { controller, open } = makeController()
    open(
      ['a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: { secret: rowKey } })),
      3,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'b',
      reason: 'left_set',
    })
    const first = captureGeometry(controller, () => {
      expect(controller.rows.get().every((row) => !row.placeholder)).toBe(true)
      return { main: 50.25, work: 0, detail: 80.5, gap: 3.25 }
    })
    const second = captureGeometry(controller, () => {
      expect(first.registration.record('a', 'wide')?.retained).toBeNull()
      return { main: 90.25, work: 0, detail: 0, gap: 2.5 }
    })
    const publications: string[][] = []
    const stop = subscribeSignal(controller.rows, (rows) => {
      if (!rows.some((row) => row.placeholder)) return
      expect(first.registration.record('a', 'wide')?.retained).toBe(134)
      expect(first.registration.record('b', 'wide')?.retained).toBe(134)
      expect(second.registration.record('b', 'card')?.retained).toBe(92.75)
      publications.push(
        rows.filter((row) => row.placeholder).map((row) => row.rowKey),
      )
    })
    controller.apply()
    stop()
    expect(publications.length).toBeGreaterThan(0)
    expect(publications.every((keys) => keys.join() === 'a,b')).toBe(true)
    expect(first.capture).toHaveBeenCalledTimes(1)
    expect(second.capture).toHaveBeenCalledTimes(1)
    expect(
      first.capture.mock.calls[0]?.[0].records.map(
        (ticket) => ticket.record.rowKey,
      ),
    ).toEqual(['a', 'a', 'a', 'b', 'b', 'b'])
  })

  it('captures early work before dropping its payload and merges fresh remaining parts once', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'work',
      current: 1,
      detail: { secret: 'discard' },
    })
    let main = 50.25
    const { registration } = captureGeometry(controller, () => ({
      main,
      work: controller.progress.rows.get().has('a') ? 12.5 : 0,
      detail: 30,
      gap: controller.progress.rows.get().has('a') ? 6 : 4,
    }))
    const stop = subscribeSignal(controller.progress.rows, (rows) => {
      if (!rows.has('a'))
        expect(registration.record('a', 'wide')?.workReserve?.total).toBe(14.5)
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    stop()
    expect(controller.progress.rows.get().size).toBe(0)
    expect(controller.rows.get()[0]?.placeholder).toBe(false)
    main = 60.5
    controller.apply()
    expect(registration.record('a', 'wide')?.retained).toBe(109)
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'work',
      current: 2,
      ended: true,
    })
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'late',
      current: 1,
      detail: { secret: 'late' },
    })
    expect(registration.record('a', 'wide')?.retained).toBe(109)
    expect(controller.progress.rows.get().size).toBe(0)
  })

  it('does not reserve work that ended normally before departure', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'work',
      current: 1,
    })
    const { registration } = captureGeometry(controller, () => ({
      main: 40,
      work: controller.progress.rows.get().has('a') ? 12 : 0,
      detail: 0,
      gap: 3,
    }))
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'work',
      current: 2,
      ended: true,
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    expect(registration.record('a', 'wide')?.retained).toBe(43)
    expect(registration.record('a', 'wide')?.workReserve).toBeNull()
  })

  it('retires raw slots and ignores late value, move, own and stale updates to a departed occurrence', () => {
    const resolve = vi.fn((row: TableRow) => row)
    const controller = new TableViewportController<TableRow>({
      resolve,
      sendViewport: () => {},
      sendFocus: () => {},
      frame: { columns: [] },
    })
    controller.ingestWindow(
      [{ rowKey: 'a', slots: { secret: { entityType: 'private', id: 123 } } }],
      1,
      true,
      null,
      null,
      2,
    )
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { secret: 'pending' } },
      position: 0,
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()
    // Inspect the storage boundary: row:null in the view alone cannot prove raw-slot retirement.
    const stored = controller as unknown as {
      windowSignal: { get(): readonly unknown[] }
      pendingMoves: ReadonlyMap<string, unknown>
    }
    expect(stored.windowSignal.get()).toEqual([
      {
        kind: 'departed',
        rowKey: 'a',
        occurrence: 1,
        reason: 'deleted',
        deleted: true,
      },
    ])
    expect([...stored.pendingMoves]).toEqual([])
    resolve.mockClear()
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { secret: 'late' } },
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { secret: 'late' } },
      position: 0,
      own: true,
    })
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['secret'],
    })
    expect(controller.applyAndResolve('a')).toBeNull()
    expect(controller.focusRow('a')).toBeNull()
    expect(controller.focusedRow.get()).toBeUndefined()
    expect(controller.pendingCount.get()).toBe(0)
    expect(controller.rows.get()[0]?.staleSources).toEqual([])
    expect(resolve).not.toHaveBeenCalled()
    expect(stored.windowSignal.get()).toEqual([
      {
        kind: 'departed',
        rowKey: 'a',
        occurrence: 1,
        reason: 'deleted',
        deleted: true,
      },
    ])
  })

  describe.each([
    { timing: 'foreign Apply', own: false },
    { timing: 'immediate own move', own: true },
  ])('G10 $timing uses live destinations', ({ own }) => {
    it.each([
      {
        layout: 'preceding departure',
        keys: ['p', 'a', 'b', 'c'],
        removed: ['p'],
        expected: ['p', 'a', 'c', 'b'],
      },
      {
        layout: 'preceding and interleaved departures',
        keys: ['p', 'a', 'q', 'b', 'c', 'r'],
        removed: ['p', 'q', 'r'],
        expected: ['p', 'a', 'q', 'c', 'b', 'r'],
      },
    ])(
      'places a single move at rank one with $layout',
      ({ keys, removed, expected }) => {
        const { controller, open } = makeController()
        open(
          keys.map((rowKey) => ({ rowKey, slots: {} })),
          keys.length,
        )
        const { registration } = captureGeometry(controller, () => ({
          main: 50.5,
          work: 0,
          detail: 20,
          gap: 2,
        }))
        for (const rowKey of removed) {
          controller.ingestDelta({
            kind: 'row_removed',
            rowKey,
            reason: 'deleted',
          })
        }
        controller.apply()
        const departed = controller.rows.get().filter((row) => row.placeholder)
        const allocations = removed.map((rowKey) =>
          registration.record(rowKey, 'wide'),
        )
        const occurrence = controller.rows
          .get()
          .find((row) => row.rowKey === 'c')?.occurrence
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'c',
          row: { rowKey: 'c', slots: { name: 'moved' } },
          position: 1,
          own,
        })
        if (!own) {
          expect(controller.rows.get().map((row) => row.rowKey)).toEqual(keys)
          expect(controller.pendingCount.get()).toBe(1)
          controller.apply()
        }
        expect(controller.rows.get().map((row) => row.rowKey)).toEqual(expected)
        expect(
          controller.rows
            .get()
            .filter((row) => row.row !== null)
            .map((row) => row.rowKey),
        ).toEqual(['a', 'c', 'b'])
        expect(
          controller.rows.get().find((row) => row.rowKey === 'c'),
        ).toMatchObject({
          occurrence,
          row: { slots: { name: 'moved' } },
        })
        expect(controller.rows.get().filter((row) => row.placeholder)).toEqual(
          departed,
        )
        expect(
          removed.map((rowKey) => registration.record(rowKey, 'wide')),
        ).toEqual(allocations)
        expect(
          allocations.every((allocation) => allocation?.retained === 72.5),
        ).toBe(true)
        expect(controller.pendingCount.get()).toBe(0)
      },
    )

    it.each([
      { position: -3.9, expected: ['p', 'c', 'a', 'q', 'b', 'r'] },
      { position: 1.9, expected: ['p', 'a', 'q', 'c', 'b', 'r'] },
      { position: 99, expected: ['p', 'a', 'q', 'b', 'r', 'c'] },
      // A null wire position is normalized to an absent controller position.
      { position: undefined, expected: ['p', 'a', 'q', 'b', 'c', 'r'] },
    ])(
      'preserves clamping or absent position $position',
      ({ position, expected }) => {
        const { controller, open } = makeController()
        open(
          ['p', 'a', 'q', 'b', 'c', 'r'].map((rowKey) => ({
            rowKey,
            slots: {},
          })),
          6,
        )
        for (const rowKey of ['p', 'q', 'r']) {
          controller.ingestDelta({
            kind: 'row_removed',
            rowKey,
            reason: 'deleted',
            own: true,
          })
        }
        controller.ingestDelta({
          kind: 'row_moved',
          rowKey: 'c',
          row: { rowKey: 'c', slots: { name: 'latest' } },
          position,
          own,
        })
        if (!own) controller.apply()
        expect(controller.rows.get().map((row) => row.rowKey)).toEqual(expected)
        expect(
          controller.rows.get().find((row) => row.rowKey === 'c')?.row?.slots,
        ).toEqual({ name: 'latest' })
      },
    )
  })

  it('G10 applies sorted destinations and immediate own values without losing departed geometry', () => {
    const { controller, open } = makeController()
    open(
      ['p', 'a', 'b', 'c'].map((rowKey) => ({ rowKey, slots: {} })),
      4,
    )
    const { registration } = captureGeometry(controller, () => ({
      main: 50,
      work: 0,
      detail: 0,
      gap: 2,
    }))
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'p',
      reason: 'deleted',
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'b',
      row: { rowKey: 'b', slots: {} },
      position: 2,
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'c',
      row: { rowKey: 'c', slots: {} },
      position: 1,
    })
    controller.apply()
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'p',
      'a',
      'c',
      'b',
    ])
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'new' } },
      position: 1,
      own: true,
    })
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'c',
      row: { rowKey: 'c', slots: { name: 'latest' } },
      own: true,
    })
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual([
      'p',
      'c',
      'a',
      'b',
    ])
    expect(controller.rows.get()[2]).toMatchObject({
      occurrence: 2,
      row: { slots: { name: 'new' } },
    })
    expect(registration.record('p', 'wide')?.retained).toBe(52)
  })

  it.each(['search', 'filter', 'order', 'page', 'Show', 'refresh'] as const)(
    'G08 retires old callbacks on %s without redisplaying departed slots',
    (action) => {
      const { controller, open } = makeController(2)
      open(
        ['a', 'b'].map((rowKey) => ({ rowKey, slots: { secret: rowKey } })),
        8,
      )
      const { registration } = captureGeometry(controller, () => ({
        main: 60,
        work: 0,
        detail: 0,
        gap: 3,
      }))
      controller.ingestDelta({
        kind: 'row_removed',
        rowKey: 'a',
        reason: 'deleted',
        own: true,
      })
      const old = registration.measurement('a', 'wide')
      if (old === null) throw new Error('missing outgoing ticket')
      if (action === 'search') controller.setSearch('new')
      if (action === 'filter') controller.setFilter('state', 'new')
      if (action === 'order')
        controller.setOrder([{ field: 'name', direction: 'asc' }])
      if (action === 'page') controller.setPage(1)
      if (action === 'Show') controller.show()
      if (action === 'refresh') controller.refresh()
      const current = registration.measurement('a', 'wide')
      expect(current?.record.windowGeneration).not.toBe(
        old.record.windowGeneration,
      )
      registration.allocate(old, 900, 999)
      expect(controller.rows.get()[0]).toMatchObject({
        rowKey: 'a',
        row: null,
        placeholder: true,
      })
      expect(registration.record('a', 'wide')?.retained).toBe(63)
      controller.ingestWindow(
        [{ rowKey: 'a', slots: { secret: 'new' } }],
        1,
        true,
        null,
        null,
        2,
      )
      expect(controller.rows.get()[0]?.occurrence).not.toBe(
        old.record.occurrence,
      )
      expect(registration.record('a', 'wide')?.retained).toBeNull()
      expect(registration.tracks()).toBeNull()
      controller.dispose()
    },
  )

  it("issues a new occurrence and clears row state when an own create reuses a key, but keeps the key's bar", () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    const { registration } = captureGeometry(controller, () => ({
      main: 80,
      work: 0,
      detail: 30,
      gap: 3,
    }))
    controller.expandRow('a', true)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: {} },
    })
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'old',
      current: 1,
    })
    const old = registration.measurement('a', 'wide')
    controller.ingestOwnCreate(
      { rowKey: 'a', slots: { name: 'fresh' } },
      0,
      1,
      true,
      null,
      null,
    )
    expect(controller.rows.get()).toHaveLength(1)
    expect(controller.rows.get()[0]).toMatchObject({
      occurrence: 2,
      expanded: false,
      selected: false,
      highlighted: false,
      pending: null,
    })
    expect(controller.progress.rows.get().get('a')?.progressKey).toBe('old')
    expect(registration.record('a', 'wide')).toMatchObject({
      retained: null,
      live: null,
      workReserve: null,
    })
    if (old === null) throw new Error('missing old ticket')
    registration.measure({
      measurement: old,
      extent: { main: 999, work: 0, detail: 0, gap: 0, total: 999 },
      workGap: 0,
    })
    expect(registration.record('a', 'wide')?.live).toBeNull()
  })

  it('G08 replaces same-key reconnect occurrences and releases refusal/disposal registrations', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    const { registration, capture } = captureGeometry(controller, () => ({
      main: 30,
      work: 0,
      detail: 0,
      gap: 2,
    }))
    const old = registration.measurement('a', 'wide')
    open([{ rowKey: 'a', slots: {} }], 1)
    expect(controller.rows.get()[0]?.occurrence).toBe(2)
    controller.ingestRefusal('denied')
    expect(registration.record('a', 'wide')).toBeNull()
    expect(controller.rows.get()).toEqual([])
    open([{ rowKey: 'a', slots: {} }], 1)
    expect(controller.rows.get()[0]?.occurrence).toBe(3)
    controller.dispose()
    capture.mockClear()
    if (old === null) throw new Error('missing old ticket')
    registration.measure({
      measurement: old,
      extent: { main: 999, work: 0, detail: 0, gap: 0, total: 999 },
      workGap: 0,
    })
    controller.withPresentationUpdate({ kind: 'window' }, () => undefined)
    expect(capture).not.toHaveBeenCalled()
    expect(registration.record('a', 'wide')).toBeNull()
    expect(registration.tracks()).toBeNull()
    expect(() =>
      controller.geometry.register(() => ({ records: [] })),
    ).toThrow()
  })

  it('reuses preparation from an outer ingress boundary before direct controller mutations', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    let main = 60
    const { registration, capture } = captureGeometry(controller, () => ({
      main,
      work: 0,
      detail: 0,
      gap: 3,
    }))
    const result = controller.withPresentationUpdate(
      { kind: 'rows', rowKeys: ['a'] },
      () => {
        main = 1
        controller.ingestDelta({
          kind: 'row_removed',
          rowKey: 'a',
          reason: 'deleted',
          own: true,
        })
        return 42
      },
    )
    expect(result).toBe(42)
    expect(capture).toHaveBeenCalledTimes(1)
    expect(registration.record('a', 'wide')?.retained).toBe(63)
  })
})

describe('TableViewportController live metadata boundaries', () => {
  it('releases early work when a later live value cancels pending removal', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    controller.ingestProgress({
      scope: 'row',
      rowKey: 'a',
      progressKey: 'old',
      current: 1,
    })
    const { registration } = captureGeometry(controller, () => ({
      main: 40,
      work: controller.progress.rows.get().has('a') ? 12 : 0,
      detail: 0,
      gap: 3,
    }))
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    expect(registration.record('a', 'wide')?.workReserve?.total).toBe(14)
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'back' } },
    })
    expect(registration.record('a', 'wide')?.workReserve).toBeNull()
    expect(controller.pendingCount.get()).toBe(0)
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    expect(registration.record('a', 'wide')?.retained).toBe(43)
  })

  it('keeps an explicit server edge verdict after every visible member departed', () => {
    const { controller, open } = makeController(1, [
      { field: 'id', direction: 'asc' },
    ])
    open([{ rowKey: 'a', slots: {} }], 8)
    controller.ingestWindow(
      [{ rowKey: 'a', slots: {} }],
      8,
      true,
      { id: 8 },
      { id: 8 },
      1,
      7,
      undefined,
      { hasRowsBefore: false, hasRowsAfter: false },
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    controller.ingestCount(9, true, false)
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 0,
      lastRow: 0,
      totalCount: 9,
      hasNextPage: false,
    })
    expect(controller.rowsBefore.get()).toBe(7)
    controller.ingestCount(9, true, true)
    expect(controller.frame.footer.get().hasNextPage).toBe(true)
  })

  it('captures before search publication and reuses preparation through nested reset calls', () => {
    const { controller, open } = makeController()
    open([{ rowKey: 'a', slots: {} }], 1)
    const events: string[] = []
    const registration = controller.geometry.register(() => {
      events.push('capture')
      expect(controller.search.get()).toBe('')
      return { records: [] }
    })
    const stop = subscribeSignal(controller.search, () => events.push('search'))
    controller.setSearch('new')
    stop()
    expect(events).toEqual(['capture', 'search'])
    registration.dispose()
    controller.dispose()
  })
})

describe('TableViewportController disposal', () => {
  it('unsubscribes live declarations so controller replacement cannot send old intents', () => {
    const visible = createSignal(true)
    const choices = createSignal([{ value: 'up', label: 'Up' }])
    const sendViewport = vi.fn()
    const sendFacets = vi.fn()
    const sendRendered = vi.fn()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport,
      sendFacets,
      sendRendered,
      frame: {
        columns: () =>
          visible.get() ? [{ key: 'name', label: 'Name', sortable: true }] : [],
        filters: [
          {
            key: 'state',
            kind: 'select',
            label: 'State',
            options: () => choices.get(),
          },
        ],
      },
    })
    controller.ingestWindow(
      [{ rowKey: 'a', slots: {} }],
      1,
      true,
      null,
      null,
      2,
    )
    controller.setOrder([{ field: 'name', direction: 'asc' }])
    controller.dispose()
    sendViewport.mockClear()
    sendFacets.mockClear()
    sendRendered.mockClear()
    visible.set(false)
    choices.set([{ value: 'down', label: 'Down' }])
    expect(sendViewport).not.toHaveBeenCalled()
    expect(sendFacets).not.toHaveBeenCalled()
    expect(sendRendered).not.toHaveBeenCalled()
    expect(controller.rows.get()).toEqual([])
  })
})

describe('TableViewportController first occurrence publication', () => {
  it.each(['own-create', 'snapshot'] as const)(
    'does not publish inherited pending state on a fresh %s occurrence',
    (replacement) => {
      const { controller, open } = makeController()
      open([{ rowKey: 'a', slots: { name: 'old' } }], 1)
      controller.ingestDelta({
        kind: 'row_moved',
        rowKey: 'a',
        row: { rowKey: 'a', slots: { name: 'pending' } },
        position: 0,
      })
      const seen: number[] = []
      const stop = subscribeSignal(controller.rows, (rows) => {
        const row = rows[0]
        if (row?.occurrence !== 2) return
        expect(row).toMatchObject({
          pending: null,
          highlighted: false,
          row: { slots: { name: 'fresh' } },
        })
        seen.push(row.occurrence)
      })
      if (replacement === 'own-create')
        controller.ingestOwnCreate(
          { rowKey: 'a', slots: { name: 'fresh' } },
          0,
          1,
          true,
          null,
          null,
        )
      else
        controller.ingestWindow(
          [{ rowKey: 'a', slots: { name: 'fresh' } }],
          1,
          true,
          null,
          null,
          10,
        )
      stop()
      expect(seen.length).toBeGreaterThan(0)
    },
  )
})

describe('TableViewportController append range after zero', () => {
  it('bounds the fallback live range without changing the numbered address', () => {
    const { controller, open } = makeController(2)
    open([{ rowKey: 'a', slots: {} }], 8)
    controller.setPage(3)
    controller.ingestWindow(
      [{ rowKey: 'a', slots: {} }],
      8,
      true,
      { id: 8 },
      { id: 8 },
      2,
    )
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    controller.ingestCount(0, true)
    const address = controller.descriptor()
    controller.ingestAppend(
      { rowKey: 'b', slots: {} },
      1,
      true,
      { id: 9 },
      { id: 9 },
    )
    expect(controller.frame.footer.get()).toMatchObject({
      firstRow: 1,
      lastRow: 1,
      totalCount: 1,
    })
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['a', 'b'])
    expect(controller.rowsBefore.get()).toBeNull()
    expect(controller.descriptor()).toEqual(address)
  })
})

describe('TableViewportController text expansion', () => {
  function setupText() {
    const columns = createSignal<readonly HilosTableColumn[]>([
      { key: 'name', label: 'Name', heightContent: 'text' },
      { key: 'description', label: 'Description', heightContent: 'parts' },
      { key: 'state', label: 'State' },
      { key: 'detail', label: 'Detail', detail: true },
    ])
    const send = vi.fn()
    const rendered = vi.fn()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      sendViewport: send,
      sendRendered: rendered,
      frame: {
        rowHeight: { mode: 'lines', count: 3 },
        columns: () => columns.get(),
      },
    })
    const rows = ['a', 'b'].map((rowKey) => ({
      rowKey,
      slots: { name: rowKey, secret: 'not retained by text intent' },
    }))
    const open = () => controller.ingestWindow(rows, 5, true, null, null, 2)
    controller.ingestSubscriptionWindow(
      rows,
      5,
      true,
      null,
      null,
      2,
      undefined,
      {},
      [],
    )
    rendered.mockClear()
    const registration = controller.geometry.register(() => ({ records: [] }))
    const record = (rowKey = 'a') => {
      const identity = registration.measurement(rowKey, 'wide')?.record
      if (identity === undefined) throw new Error(`Missing record: ${rowKey}`)
      return identity
    }
    const expanded = (rowKey = 'a', columnKey = 'name') =>
      controller.expandedText
        .get()
        .get(record(rowKey).occurrence)
        ?.has(columnKey) ?? false
    return {
      controller,
      columns,
      rows,
      open,
      record,
      expanded,
      registration,
      send,
      rendered,
    }
  }

  it('publishes reset lifetime even with no text intent to clear', () => {
    const { controller, registration, record, open } = setupText()
    const old = record()
    const revision = registration.revision.get()
    expect(controller.isTextRecordCurrent(old)).toBe(true)
    controller.resetWindowRequests()
    expect(registration.revision.get()).toBeGreaterThan(revision)
    expect(controller.isTextRecordCurrent(old)).toBe(false)
    expect(controller.isTextRecordCurrent(record())).toBe(false)
    open()
    expect(controller.isTextRecordCurrent(record())).toBe(true)
    expect(controller.isTextRecordCurrent(old)).toBe(false)
    controller.dispose()
  })

  it('isolates text pairs, controllers and detail without changing the wire declaration', () => {
    const { controller, record, expanded, send, rendered } = setupText()
    const other = setupText()
    const descriptor = controller.descriptor()
    controller.expandText(record(), 'name', true)
    controller.expandText(record(), 'description', true)
    controller.expandText(record('b'), 'name', true)
    expect(controller.expandedText.get()).toEqual(
      new Map([
        [record().occurrence, new Set(['name', 'description'])],
        [record('b').occurrence, new Set(['name'])],
      ]),
    )
    expect(controller.rows.get().every((row) => !row.expanded)).toBe(true)
    controller.expandRow('a', true)
    controller.expandText(record(), 'name', false)
    expect(controller.rows.get()[0]?.expanded).toBe(true)
    expect(expanded()).toBe(false)
    expect(expanded('a', 'description')).toBe(true)
    controller.expandRow('a', false)
    expect(expanded('a', 'description')).toBe(true)
    expect(expanded('b')).toBe(true)
    expect(other.controller.expandedText.get().size).toBe(0)
    controller.expandText(other.record(), 'name', true)
    expect(expanded()).toBe(false)
    expect(controller.descriptor()).toEqual(descriptor)
    expect(send).not.toHaveBeenCalled()
    expect(rendered).not.toHaveBeenCalled()
    controller.dispose()
    other.controller.dispose()
  })

  it('keeps intent on live values, staleness and moves, including pending foreign removal before Apply', () => {
    vi.useFakeTimers()
    const { controller, record, expanded } = setupText()
    const identity = record()
    controller.expandText(identity, 'name', true)
    const state = controller.expandedText.get()
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'updated' } },
    })
    controller.ingestDelta({
      kind: 'row_stale',
      rowKey: 'a',
      staleSources: ['user'],
    })
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { name: 'moved' } },
      position: 1,
    })
    controller.apply()
    expect(controller.rows.get().map((row) => row.rowKey)).toEqual(['b', 'a'])
    expect(record()).toBe(identity)
    expect(controller.expandedText.get()).toBe(state)
    controller.ingestDelta({
      kind: 'row_moved',
      rowKey: 'a',
      own: true,
      row: { rowKey: 'a', slots: { name: 'own move' } },
      position: 0,
    })
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    expect(controller.rows.get()[0]?.placeholder).toBe(false)
    expect(expanded()).toBe(true)
    controller.expandText(identity, 'name', false)
    controller.expandText(identity, 'name', true)
    controller.ingestCount(0, true)
    expect(expanded()).toBe(true)
    controller.apply()
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.expandedText.get().size).toBe(0)
    controller.expandText(identity, 'name', true)
    expect(controller.expandedText.get().size).toBe(0)
    controller.dispose()
  })

  it.each(['own-create', 'append', 'eviction'] as const)(
    'releases every pair on %s and refuses reused-key commands',
    (replacement) => {
      const { controller, rows, record, expanded } = setupText()
      const old = record()
      controller.expandText(old, 'name', true)
      controller.expandText(old, 'description', true)
      controller.expandText(record('b'), 'name', true)
      if (replacement === 'eviction') {
        controller.ingestOwnCreate(
          { rowKey: 'c', slots: {} },
          1,
          6,
          true,
          null,
          null,
        )
        // Inserting in the middle evicts the last live member, b.
        expect(controller.expandedText.get().has(record('a').occurrence)).toBe(
          true,
        )
        expect(controller.expandedText.get().size).toBe(1)
        controller.ingestOwnCreate(rows[0]!, 1, 6, true, null, null)
      } else if (replacement === 'own-create') {
        controller.ingestOwnCreate(rows[0]!, 0, 5, true, null, null)
      } else {
        controller.ingestDelta({
          kind: 'row_removed',
          rowKey: 'a',
          reason: 'deleted',
          own: true,
        })
        expect(controller.expandedText.get().has(old.occurrence)).toBe(false)
        controller.ingestAppend(rows[0]!, 5, true, null, null)
      }
      expect(record().occurrence).not.toBe(old.occurrence)
      expect(expanded()).toBe(false)
      expect(controller.expandedText.get().has(old.occurrence)).toBe(false)
      controller.expandText(old, 'name', true)
      expect(expanded()).toBe(false)
      controller.expandText(record(), 'name', true)
      controller.expandText(old, 'name', false)
      expect(expanded()).toBe(true)
      controller.dispose()
    },
  )

  it.each([
    'search',
    'filter',
    'order',
    'page',
    'Show',
    'refresh',
    'reset',
    'reconnect',
    'refusal',
    'dispose',
  ] as const)(
    'clears text intent and rejects old and outgoing identities on %s',
    (action) => {
      vi.useFakeTimers()
      const { controller, record, expanded, open } = setupText()
      const old = record()
      controller.expandText(old, 'name', true)
      controller.expandText(record('b'), 'description', true)
      if (action === 'search') controller.setSearch('new')
      if (action === 'filter') controller.setFilter('status', 'new')
      if (action === 'order')
        controller.setOrder([{ field: 'name', direction: 'asc' }])
      if (action === 'page') controller.setPage(1)
      if (action === 'Show') controller.show()
      if (action === 'refresh') controller.refresh()
      if (action === 'reset') controller.resetWindowRequests()
      if (action === 'reconnect') open()
      if (action === 'refusal') controller.ingestRefusal('denied')
      if (action === 'dispose') controller.dispose()
      expect(controller.expandedText.get().size).toBe(0)
      controller.expandText(old, 'name', true)
      expect(controller.expandedText.get().size).toBe(0)
      if (!['reconnect', 'refusal', 'dispose'].includes(action)) {
        expect(controller.rows.get()[0]?.rowKey).toBe('a')
        // Geometry reissues identities while the outgoing rows are still visible.
        controller.expandText(record(), 'name', true)
        expect(expanded()).toBe(false)
      }
      if (action !== 'dispose') {
        open()
        controller.expandText(record(), 'name', true)
        controller.expandText(old, 'name', false)
        expect(expanded()).toBe(true)
        controller.dispose()
      }
    },
  )

  it('ignores a stale window/refusal and keeps current text intent', () => {
    const { controller, record, expanded, send, open } = setupText()
    controller.show()
    const oldId = send.mock.calls.at(-1)?.[0].requestId as string
    controller.show()
    open()
    controller.expandText(record(), 'name', true)
    const current = controller.expandedText.get()
    controller.ingestWindow([], 0, true, null, null, 2, null, oldId)
    controller.ingestRefusal('denied', oldId)
    expect(controller.expandedText.get()).toBe(current)
    expect(expanded()).toBe(true)
    controller.dispose()
  })

  it('prunes removed and nonparticipating columns while preserving declaration updates and layout switches', () => {
    const { controller, columns, record, expanded, registration } = setupText()
    controller.expandText(record(), 'name', true)
    controller.expandText(record(), 'description', true)
    const initial = controller.expandedText.get()
    controller.expandText(record(), 'state', true)
    controller.expandText(record(), 'detail', true)
    controller.expandText(record(), 'absent', true)
    controller.expandText({ ...record(), occurrence: 999 }, 'name', true)
    expect(controller.expandedText.get()).toBe(initial)
    registration.invalidateLayout('wide')
    registration.invalidateLayout('card')
    columns.set(
      columns.get().map((column) => ({ ...column, label: `${column.label}!` })),
    )
    expect(controller.expandedText.get()).toBe(initial)
    columns.set(
      columns
        .get()
        .map((column) =>
          column.key === 'name'
            ? { ...column, heightContent: 'parts' }
            : column,
        ),
    )
    expect(expanded()).toBe(true)
    columns.set(columns.get().filter((column) => column.key !== 'name'))
    expect(expanded()).toBe(false)
    columns.set([
      { key: 'name', label: 'Name', heightContent: 'text' },
      ...columns.get(),
    ])
    expect(expanded()).toBe(false)
    columns.set(
      columns
        .get()
        .map((column) =>
          column.key === 'description'
            ? { key: column.key, label: column.label }
            : column,
        ),
    )
    expect(controller.expandedText.get().size).toBe(0)
    controller.expandText(record(), 'description', true)
    expect(controller.expandedText.get().size).toBe(0)
    controller.dispose()
  })

  it('captures the complete expanded footprint before departure cleans text, detail and row data', () => {
    const { controller, record, registration } = setupText()
    const identity = record()
    const events: string[] = []
    const { registration: geometry } = captureGeometry(controller, () => {
      events.push(`capture:${controller.expandedText.get().size}`)
      return {
        main: controller.expandedText.get().size > 0 ? 120.25 : 40.25,
        work: 0,
        detail: controller.rows.get()[0]?.expanded ? 20.5 : 0,
        gap: 2.25,
      }
    })
    const stop = subscribeSignal(controller.expandedText, () =>
      events.push('intent'),
    )
    controller.expandText(identity, 'name', true)
    expect(events).toEqual(['capture:0', 'intent'])
    controller.expandRow('a', true)
    events.length = 0
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
      own: true,
    })
    expect(events).toEqual(['capture:1', 'intent'])
    expect(geometry.record('a', 'wide')?.retained).toBe(143)
    expect(geometry.record('a', 'card')?.retained).toBe(143)
    expect(geometry.record('a', 'wide')?.live).toBeNull()
    expect(controller.rows.get()[0]).toMatchObject({
      row: null,
      expanded: false,
      placeholder: true,
    })
    expect(controller.expandedText.get().size).toBe(0)
    controller.expandText(identity, 'name', true)
    expect(geometry.record('a', 'wide')?.retained).toBe(143)
    registration.dispose()
    stop()
    controller.dispose()
  })

  it('captures deliberate collapse and departure retains the latest collapsed footprint', () => {
    const { controller, record } = setupText()
    controller.expandText(record(), 'name', true)
    const { registration, capture } = captureGeometry(controller, () => ({
      main: controller.expandedText.get().size > 0 ? 120 : 40,
      work: 0,
      detail: 0,
      gap: 2,
    }))
    controller.expandText(record(), 'name', false)
    expect(capture).toHaveBeenCalledTimes(1)
    expect(registration.record('a', 'wide')?.live).toBeNull()
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'left_set',
      own: true,
    })
    expect(registration.record('a', 'wide')?.retained).toBe(42)
    controller.dispose()
  })
})

describe('TableViewportController refused predicate', () => {
  it('defaults to false on every row when the option is omitted', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { status: 'failed' } },
        { rowKey: 'b', slots: { status: 'ok' } },
      ],
      2,
      true,
      null,
      null,
    )

    const rows = controller.rows.get()
    expect(rows).toHaveLength(2)
    expect(rows[0]?.refused).toBe(false)
    expect(rows[1]?.refused).toBe(false)
  })

  it('evaluates true or false according to the predicate for live rows', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      refused: (row) => row.slots.status === 'failed',
      sendViewport: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [
        { rowKey: 'a', slots: { status: 'failed' } },
        { rowKey: 'b', slots: { status: 'ok' } },
      ],
      2,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    const rows = controller.rows.get()
    expect(rows[0]?.refused).toBe(true)
    expect(rows[1]?.refused).toBe(false)
  })

  it('re-evaluates refused on domain data changes and reactive dependency changes without a new window', () => {
    const activeRefusalSignal = createSignal<string | null>(null)
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      refused: (row) =>
        row.slots.status === 'failed' ||
        row.rowKey === activeRefusalSignal.get(),
      sendViewport: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [
        { rowKey: 'a', slots: { status: 'ok' } },
        { rowKey: 'b', slots: { status: 'ok' } },
      ],
      2,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(controller.rows.get()[0]?.refused).toBe(false)
    expect(controller.rows.get()[1]?.refused).toBe(false)

    // Domain data update via delta
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { status: 'failed' } },
    })
    expect(controller.rows.get()[0]?.refused).toBe(true)
    expect(controller.rows.get()[1]?.refused).toBe(false)

    // Domain data cleared via delta
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { status: 'ok' } },
    })
    expect(controller.rows.get()[0]?.refused).toBe(false)

    // Reactive dependency update
    activeRefusalSignal.set('b')
    expect(controller.rows.get()[0]?.refused).toBe(false)
    expect(controller.rows.get()[1]?.refused).toBe(true)

    activeRefusalSignal.set(null)
    expect(controller.rows.get()[1]?.refused).toBe(false)
  })

  it('yields false on placeholders and never passes a placeholder to the predicate', () => {
    const inspectedRows: Array<TableRow | null> = []
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      refused: (row) => {
        inspectedRows.push(row)
        return row.slots.status === 'failed'
      },
      sendViewport: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: { status: 'failed' } }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(controller.rows.get()[0]?.refused).toBe(true)
    expect(inspectedRows).toHaveLength(1)
    inspectedRows.length = 0

    // Depart row 'a' into a placeholder
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()

    const row = controller.rows.get()[0]
    expect(row?.placeholder).toBe(true)
    expect(row?.refused).toBe(false)
    expect(inspectedRows).toHaveLength(0)
  })

  it('re-evaluates refused when a placeholder is restored to a live record', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      refused: (row) => row.slots.status === 'failed',
      sendViewport: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: { status: 'failed' } }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )
    expect(controller.rows.get()[0]?.refused).toBe(true)

    // Depart into placeholder
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(controller.rows.get()[0]?.refused).toBe(false)

    // Restore live row
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: { status: 'failed' } }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )
    expect(controller.rows.get()[0]?.placeholder).toBe(false)
    expect(controller.rows.get()[0]?.refused).toBe(true)

    // Update with non-failed status
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { status: 'ok' } },
    })
    expect(controller.rows.get()[0]?.refused).toBe(false)
  })

  it('does not disturb pending, highlight, or expanded state', () => {
    vi.useFakeTimers()
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      refused: (row) => row.slots.status === 'failed',
      sendViewport: () => {},
      frame: { columns: [] },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: { status: 'failed' } }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    let row = controller.rows.get()[0]
    expect(row?.refused).toBe(true)
    expect(row?.pending).toBeNull()
    expect(row?.highlighted).toBe(false)
    expect(row?.expanded).toBe(false)

    // Highlight on update
    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'a',
      row: { rowKey: 'a', slots: { status: 'failed', note: 'new' } },
    })
    row = controller.rows.get()[0]
    expect(row?.refused).toBe(true)
    expect(row?.highlighted).toBe(true)

    // Expand
    controller.expandRow('a', true)
    row = controller.rows.get()[0]
    expect(row?.refused).toBe(true)
    expect(row?.expanded).toBe(true)
    expect(row?.highlighted).toBe(true)

    // Pending removal before Apply
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    row = controller.rows.get()[0]
    expect(row?.refused).toBe(true)
    expect(row?.pending).toBe('remove')
    expect(row?.expanded).toBe(true)
    expect(row?.highlighted).toBe(true)

    vi.advanceTimersByTime(2000)
    row = controller.rows.get()[0]
    expect(row?.highlighted).toBe(false)
    expect(row?.refused).toBe(true)
    expect(row?.pending).toBe('remove')
  })
})

describe('TableViewportController rowMessage option', () => {
  it('defaults to null on every row when the option is omitted', () => {
    const { controller, open } = makeController()
    open(
      [
        { rowKey: 'a', slots: { status: 'failed' } },
        { rowKey: 'b', slots: { status: 'ok' } },
      ],
      2,
      true,
      null,
      null,
    )

    const rows = controller.rows.get()
    expect(rows).toHaveLength(2)
    expect(rows[0]?.rowMessage).toBeNull()
    expect(rows[1]?.rowMessage).toBeNull()
  })

  it('evaluates rowMessage according to the option callback for live rows', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      rowMessage: (row) =>
        row.slots.usesDefault
          ? { fromColumn: 'title', text: 'No own entry — uses default' }
          : null,
      sendViewport: () => {},
      frame: {
        columns: [
          { key: 'operation', label: 'Operation' },
          { key: 'title', label: 'Title' },
          { key: 'phrase', label: 'Phrase' },
          { key: 'bar', label: 'Bar' },
        ],
      },
    })
    controller.ingestSubscriptionWindow(
      [
        {
          rowKey: 'restore',
          slots: { operation: 'restore', usesDefault: true },
        },
        {
          rowKey: 'manual_maintenance',
          slots: { operation: 'manual_maintenance', usesDefault: false },
        },
      ],
      2,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    const rows = controller.rows.get()
    expect(rows[0]?.rowMessage).toEqual({
      fromColumn: 'title',
      text: 'No own entry — uses default',
    })
    expect(rows[1]?.rowMessage).toBeNull()
  })

  it('always yields null for placeholder / departed rows even when rowMessage option is configured', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      rowMessage: () => ({
        fromColumn: 'title',
        text: 'Should never appear on placeholder',
      }),
      sendViewport: () => {},
      frame: { columns: [{ key: 'operation', label: 'Operation' }] },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'restore', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )
    expect(controller.rows.get()[0]?.rowMessage).toEqual({
      fromColumn: 'title',
      text: 'Should never appear on placeholder',
    })

    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'restore',
      reason: 'deleted',
    })
    controller.apply()

    const placeholderRow = controller.rows.get()[0]
    expect(placeholderRow?.placeholder).toBe(true)
    expect(placeholderRow?.rowMessage).toBeNull()
  })

  it('re-evaluates rowMessage reactively on state changes without a new window', () => {
    const override = createSignal(false)
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      rowMessage: (row) =>
        override.get() || row.slots.usesDefault
          ? { fromColumn: 'title', text: 'Uses default' }
          : null,
      sendViewport: () => {},
      frame: { columns: [{ key: 'title', label: 'Title' }] },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: { usesDefault: false } }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(controller.rows.get()[0]?.rowMessage).toBeNull()
    override.set(true)
    expect(controller.rows.get()[0]?.rowMessage).toEqual({
      fromColumn: 'title',
      text: 'Uses default',
    })
    override.set(false)
    expect(controller.rows.get()[0]?.rowMessage).toBeNull()
  })

  it('preserves geometry footprint without retaining message copy or retired row payload', () => {
    const controller = new TableViewportController<TableRow>({
      resolve: (row) => row,
      rowMessage: () => ({
        fromColumn: 'title',
        text: 'Temporary message copy',
      }),
      sendViewport: () => {},
      frame: {
        columns: [
          { key: 'operation', label: 'Operation' },
          { key: 'title', label: 'Title' },
        ],
      },
    })
    controller.ingestSubscriptionWindow(
      [{ rowKey: 'a', slots: {} }],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    // TableViewportGeometry remains the sole owner of numeric layout; neither
    // geometry record nor controller cache retains rowMessage string.
    const geometry = controller.geometry
    expect(geometry).toBeDefined()
    expect(JSON.stringify(geometry)).not.toContain('Temporary message copy')

    // On departure, geometry records departure reason; no retired payload or copy is held.
    controller.ingestDelta({
      kind: 'row_removed',
      rowKey: 'a',
      reason: 'deleted',
    })
    controller.apply()
    expect(controller.rows.get()[0]?.placeholder).toBe(true)
    expect(JSON.stringify(geometry)).not.toContain('Temporary message copy')
  })
})
