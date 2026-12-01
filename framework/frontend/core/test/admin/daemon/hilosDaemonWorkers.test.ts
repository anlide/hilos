import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import {
  createHilosDaemonWorkersTable,
  daemonWorkerLogPath,
  formatDaemonWorkerAgentCount,
  formatDaemonWorkerBusy,
  formatDaemonWorkerKind,
  formatDaemonWorkerMemory,
  formatDaemonWorkerName,
  formatDaemonWorkerPid,
  resolveHilosDaemonWorkerRow,
  type HilosDaemonWorkerRow,
  type HilosDaemonWorkersContext,
} from '../../../src/admin/daemon/hilosDaemonWorkers.js'
import * as connection from '../../../src/connection/HilosConnection.js'
import {
  type HilosConnection,
  type TableViewportDescriptor,
} from '../../../src/connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../../src/protocol/constants.js'
import type { ProjectSignal } from '../../../src/protocol/parseSignal.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { applyServerTime } from '../../../src/session/serverClock.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../../src/state/signal.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import { bindReader } from '../../format/readerFixture.js'

function row(
  overrides: Partial<HilosDaemonWorkerRow> = {},
): HilosDaemonWorkerRow {
  return {
    rowKey: 'regular:1',
    index: 1,
    kind: 'regular',
    pid: null,
    memoryBytes: null,
    busyUntilMs: null,
    busyAgentId: null,
    busyWhat: null,
    agentCount: 0,
    agentIds: [],
    logStream: 'worker-regular-1.log',
    ...overrides,
  }
}

function rawRow(rowKey: string, slot: Record<string, unknown>): TableRow {
  return { rowKey, slots: { worker: slot } }
}

function stubTable(nodeId = 'n1'): {
  table: ReturnType<typeof createHilosDaemonWorkersTable>
  handshake(): void
  sent: Array<{
    page: string
    tableKey: string
    descriptor: TableViewportDescriptor
  }>
} {
  const sent: Array<{
    page: string
    tableKey: string
    descriptor: TableViewportDescriptor
  }> = []
  const projectListeners = new Set<(signal: ProjectSignal) => void>()
  const context: HilosDaemonWorkersContext = {
    connection: {
      on(event: string, listener: (signal: ProjectSignal) => void) {
        if (event === 'projectSignal') projectListeners.add(listener)
        return () => projectListeners.delete(listener)
      },
      registerTableWindow(): void {},
      unregisterTableWindow(): void {},
      tableWindowDescriptors: () => ({}),
      sendTableViewport(
        page: string,
        tableKey: string,
        descriptor: TableViewportDescriptor,
      ): boolean {
        sent.push({ page, tableKey, descriptor })
        return true
      },
      sendTableRendered(): boolean {
        return true
      },
    } as unknown as HilosConnection,
    scopes: new ScopeManager(),
  }

  return {
    table: createHilosDaemonWorkersTable(context, nodeId),
    sent,
    handshake() {
      for (const listener of projectListeners)
        listener({ type: SIGNAL_HANDSHAKE_RESPONSE, data: {} } as ProjectSignal)
    },
  }
}

describe('daemon workers row', () => {
  it('reads nullable measurements and identity from the fragment', () => {
    expect(
      resolveHilosDaemonWorkerRow(
        rawRow('regular:1', {
          rowKey: 'wrong-slot-key',
          index: 1,
          kind: 'regular',
          pid: null,
          memoryBytes: null,
          busyUntilMs: null,
          busyAgentId: null,
          busyWhat: null,
          agentCount: 2,
          agentIds: ['agent:a', 7, 'agent:b'],
          logStream: 'worker-regular-1.log',
        }),
      ),
    ).toEqual(row({ agentCount: 2, agentIds: ['agent:a', 'agent:b'] }))
    expect(
      resolveHilosDaemonWorkerRow(
        rawRow('monopolistic:3', {
          index: 3,
          kind: 'monopolistic',
          pid: 4321,
          memoryBytes: 4096,
          busyUntilMs: 1_700_000_000_000,
          busyAgentId: 'hilos_backup',
          busyWhat: 'Creating a backup',
          agentCount: 0,
          agentIds: null,
          logStream: 'worker-monopolistic-3.log',
        }),
      ),
    ).toEqual(
      row({
        rowKey: 'monopolistic:3',
        index: 3,
        kind: 'monopolistic',
        pid: 4321,
        memoryBytes: 4096,
        busyUntilMs: 1_700_000_000_000,
        busyAgentId: 'hilos_backup',
        busyWhat: 'Creating a backup',
        logStream: 'worker-monopolistic-3.log',
      }),
    )
  })
})

describe('daemon workers viewport', () => {
  it('requests the route node after the cold page window and no order', () => {
    const { table, sent } = stubTable('standalone')
    expect(table.controller.descriptor()).toBeNull()

    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      undefined,
      {},
      [],
    )

    expect(sent.at(-1)?.page).toBe(HilosPages.DAEMON_WORKERS)
    expect(sent.at(-1)?.tableKey).toBe('hilosDaemonWorkers')
    expect(sent.at(-1)?.descriptor.filter).toEqual({ node: 'standalone' })
    expect(sent.at(-1)?.descriptor.sort).toBeNull()
  })

  it('declares seven unsorted row columns and an agent detail panel', () => {
    const frame = stubTable().table.controller.frame
    expect(frame.declaration?.title).toBeUndefined()
    expect(frame.declaration?.search).toBeUndefined()
    expect(frame.declaration?.filters).toBeUndefined()
    expect(frame.declaration?.empty).toBeUndefined()
    expect(frame.declaration?.mainAction).toBeUndefined()
    expect(frame.declaration?.bulkActions).toBeUndefined()

    const columns = frame.columns.get()
    expect(columns.map((column) => column.key)).toEqual([
      'index',
      'kind',
      'pid',
      'agentCount',
      'memoryBytes',
      'busyUntilMs',
      'actions',
      'agentIds',
    ])
    expect(columns.map((column) => column.label)).toEqual([
      'Worker',
      'Kind',
      'PID',
      'Agents',
      'Memory',
      'Busy',
      '',
      'Agent instances',
    ])
    expect(columns[0]?.card).toBe('title')
    expect(columns[0]?.reads).toEqual(['kind'])
    expect(columns[1]?.card).toBe('badge')
    expect(columns[3]?.headerClass).toBe('text-center')
    expect(columns[5]?.reads).toEqual(['busyAgentId', 'busyWhat'])
    expect(columns[6]?.reads).toEqual(['logStream'])
    expect(columns[7]?.detail).toBe(true)
    expect(columns.every((column) => column.sortable !== true)).toBe(true)
  })
})

describe('daemon workers calendar clock', () => {
  let reader: ReturnType<typeof bindReader>
  let workers: ReturnType<typeof stubTable>

  beforeEach(() => {
    vi.useFakeTimers({ now: Date.UTC(2026, 2, 8, 4, 55) })
    reader = bindReader()
    reader.choose('America/New_York')
    applyServerTime(Date.UTC(2026, 2, 8, 5))
    workers = stubTable()
  })

  afterEach(() => {
    workers.table.dispose()
    reader.choose(null)
    reader.release()
    applyServerTime(Date.now())
    vi.unstubAllGlobals()
    vi.useRealTimers()
  })

  it('wakes at the server-corrected midnight after a 23-hour day with no rows or DOM', () => {
    const { table } = workers
    const start = Date.now()
    const midnight = Date.UTC(2026, 2, 9, 3, 55)
    expect(vi.getTimerCount()).toBe(0)
    table.start()
    vi.advanceTimersByTime(midnight - start - 1)
    expect(table.dayClock.get().browserNowMs).toBe(start)
    vi.advanceTimersByTime(1)
    expect(table.dayClock.get().browserNowMs).toBe(midnight)
    expect(vi.getTimerCount()).toBe(1)
  })

  it('uses the new server offset when a reconnect moves midnight', () => {
    const { table } = workers
    table.start()
    vi.setSystemTime(Date.UTC(2026, 2, 9, 3, 57))
    applyServerTime(Date.UTC(2026, 2, 9, 3, 59, 59))
    workers.handshake()
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())
    vi.advanceTimersByTime(1000)
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())
  })

  it('publishes a corrected Busy day when the handshake and focus share a browser instant', () => {
    const tab = new EventTarget()
    vi.stubGlobal('addEventListener', tab.addEventListener.bind(tab))
    vi.stubGlobal('removeEventListener', tab.removeEventListener.bind(tab))
    const { table } = workers
    table.start()
    const browserNow = Date.UTC(2026, 2, 9, 3, 54)
    vi.setSystemTime(browserNow)
    tab.dispatchEvent(new Event('focus'))
    const busy = row({
      busyUntilMs: Date.UTC(2026, 2, 9, 4, 15),
      busyAgentId: 'room:12',
      busyWhat: 'Saving history',
    })
    expect(
      formatDaemonWorkerBusy(busy, table.dayClock.get().browserNowMs),
    ).toBe('until tomorrow, 00:15 · room:12: Saving history')
    const rendered = vi.fn((nowMs: number) =>
      formatDaemonWorkerBusy(busy, nowMs),
    )
    const stop = subscribeSignal(table.dayClock, ({ browserNowMs }) =>
      rendered(browserNowMs),
    )
    const currentSocket = vi.spyOn(
      connection,
      'isProjectSignalFromCurrentSocket',
    )
    try {
      applyServerTime(Date.UTC(2026, 2, 9, 18))
      currentSocket.mockReturnValueOnce(false)
      workers.handshake()
      expect(rendered).not.toHaveBeenCalled()
      workers.handshake()
      expect(rendered).toHaveBeenCalledExactlyOnceWith(browserNow)
      expect(rendered).toHaveLastReturnedWith(
        'until today, 00:15 · room:12: Saving history',
      )
      workers.handshake()
      expect(rendered).toHaveBeenCalledTimes(1)
    } finally {
      currentSocket.mockRestore()
      stop()
    }
  })

  it('resamples on start, focus and visible return, and releases each mount', () => {
    const tab = new EventTarget()
    const page = Object.assign(new EventTarget(), { visibilityState: 'hidden' })
    vi.stubGlobal('addEventListener', tab.addEventListener.bind(tab))
    vi.stubGlobal('removeEventListener', tab.removeEventListener.bind(tab))
    vi.stubGlobal('document', page)
    const { table } = workers
    vi.setSystemTime(Date.UTC(2026, 2, 10, 10))
    table.start()
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())

    vi.setSystemTime(Date.UTC(2026, 2, 12, 12))
    page.dispatchEvent(new Event('visibilitychange'))
    expect(table.dayClock.get().browserNowMs).toBe(Date.UTC(2026, 2, 10, 10))
    page.visibilityState = 'visible'
    page.dispatchEvent(new Event('visibilitychange'))
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())

    vi.setSystemTime(Date.UTC(2026, 2, 15, 9))
    tab.dispatchEvent(new Event('focus'))
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())
    expect(vi.getTimerCount()).toBe(1)
    table.dispose()
    vi.setSystemTime(Date.UTC(2026, 2, 16, 9))
    tab.dispatchEvent(new Event('focus'))
    page.dispatchEvent(new Event('visibilitychange'))
    reader.choose('UTC')
    workers.handshake()
    expect(table.dayClock.get().browserNowMs).toBe(Date.UTC(2026, 2, 15, 9))
    expect(vi.getTimerCount()).toBe(0)

    table.start()
    expect(table.dayClock.get().browserNowMs).toBe(Date.now())
    expect(vi.getTimerCount()).toBe(1)
    table.dispose()
    expect(vi.getTimerCount()).toBe(0)
  })
})

describe('daemon workers cell text and log address', () => {
  it('names both worker kinds by their actual index', () => {
    expect(formatDaemonWorkerName(1, 'regular')).toBe('w1')
    expect(formatDaemonWorkerName(3, 'monopolistic')).toBe('m3')
    expect(formatDaemonWorkerName(4, 'future')).toBe('future:4')
    expect(formatDaemonWorkerKind(row())).toBe('Ordinary')
    expect(formatDaemonWorkerKind(row({ kind: 'monopolistic' }))).toBe(
      'Monopolistic',
    )
    expect(formatDaemonWorkerKind(row({ kind: 'future' }))).toBe('future')
  })

  it('keeps unknown measurements distinct from zero and formats counts', () => {
    expect(formatDaemonWorkerPid(row())).toBe('—')
    expect(formatDaemonWorkerPid(row({ pid: 4321 }))).toBe('4321')
    expect(formatDaemonWorkerMemory(row())).toBe('—')
    expect(formatDaemonWorkerMemory(row({ memoryBytes: 0 }))).toBe('0 B')
    expect(formatDaemonWorkerMemory(row({ memoryBytes: 2048 }))).toBe('2.0 KB')
    expect(formatDaemonWorkerAgentCount(row())).toBe('·')
    expect(formatDaemonWorkerAgentCount(row({ agentCount: 2 }))).toBe('2')
  })

  it('shows a dot for an idle worker or an incomplete operation', () => {
    const now = Date.UTC(2026, 0, 5, 17)
    const busy = row({
      busyUntilMs: now,
      busyAgentId: 'hilos_backup',
      busyWhat: 'Creating a backup',
    })
    expect(formatDaemonWorkerBusy(row(), now)).toBe('·')
    expect(formatDaemonWorkerBusy({ ...busy, busyUntilMs: null }, now)).toBe(
      '·',
    )
    expect(formatDaemonWorkerBusy({ ...busy, busyAgentId: null }, now)).toBe(
      '·',
    )
    expect(formatDaemonWorkerBusy({ ...busy, busyWhat: null }, now)).toBe('·')
  })

  it('formats the busy deadline in the reader zone and region', () => {
    const reader = bindReader()
    try {
      reader.choose('America/New_York')
      reader.region({ time: 'hh:mm:ss a' })
      const busy = row({
        busyUntilMs: Date.UTC(2026, 0, 5, 18, 15),
        busyAgentId: 'hilos_backup',
        busyWhat: 'Creating a backup',
      })
      expect(formatDaemonWorkerBusy(busy, Date.UTC(2026, 0, 5, 18))).toBe(
        'until today, 01:15 PM · hilos_backup: Creating a backup',
      )
      expect(formatDaemonWorkerBusy(busy, Date.UTC(2026, 0, 10, 18))).toBe(
        'until 05.01.2026, 01:15 PM · hilos_backup: Creating a backup',
      )
    } finally {
      reader.region(null)
      reader.choose(null)
      reader.release()
    }
  })

  it('opens the live worker file on the route node', () => {
    expect(daemonWorkerLogPath('n1', row())).toBe(
      '/hilos/logs/view/n1/live/worker-regular-1.log',
    )
    expect(daemonWorkerLogPath('standalone', row())).toBe(
      '/hilos/logs/view/standalone/live/worker-regular-1.log',
    )
  })
})
