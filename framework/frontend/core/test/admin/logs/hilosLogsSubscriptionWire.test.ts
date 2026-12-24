import { describe, expect, it, vi } from 'vitest'

import {
  createHilosLogKeysHeader,
  createHilosLogKeysTable,
  createHilosLogNodesTable,
  createHilosLogRotationsHeader,
  createHilosLogRotationsTable,
  createHilosLogViewer,
  createHilosLogWorkersHeader,
  createHilosLogWorkersTable,
  createHilosLogsOverview,
  LOG_SETTINGS_SIGNAL,
} from '../../../src/admin/logs/index.js'
import { createHilosSettingPresets } from '../../../src/admin/settings/hilosSettingPresets.js'
import type { TableAnchor } from '../../../src/connection/HilosConnection.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import type { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import type {
  TableSort,
  TableViewportController,
} from '../../../src/table/TableViewportController.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { openWirePage } from '../../wireContract/wireSocket.js'

/** A reader whose listeners live as long as the test page. */
interface LogsReader {
  start(): void
  dispose(): void
}

type LogsPage = ReturnType<typeof openWirePage>

function prove(
  file: string,
  page: string,
  read: (context: LogsPage, deliver: (reader?: LogsReader) => void) => void,
) {
  return readWireContract(file).prove({
    admin: (sample) => {
      expect(sample.from).toBe('server')
      const context = openWirePage(page)
      const readers: LogsReader[] = []
      try {
        read(context, (reader) => {
          if (reader) {
            readers.push(reader)
            reader.start()
          }
          context.deliver(sample.text)
        })
      } finally {
        for (const reader of readers) reader.dispose()
        context.close()
      }
    },
  })
}

const overview = {
  page: HilosPages.LOGS,
  label: 'Logs',
  lead: 'Rotation stats, log keys, workers, and the viewer.',
}
const keys = {
  page: HilosPages.LOGS_KEYS,
  label: 'By key',
  lead: 'Log volume grouped by log key.',
}
const workers = {
  page: HilosPages.LOGS_WORKERS,
  label: 'By worker',
  lead: 'Log volume grouped by worker.',
}
const rotations = {
  page: HilosPages.LOGS_ROTATIONS,
  label: 'Rotations',
  lead: 'Log rotation history and retention.',
}
const settings = {
  page: HilosPages.LOGS_SETTINGS,
  label: 'Settings',
  lead: 'Logging modes and what differs from the chosen one.',
}
const viewer = {
  page: HilosPages.LOGS_VIEW,
  label: 'Viewer',
  lead: 'Stream and filter log lines.',
}
const children = [keys, workers, rotations, settings, viewer]
const namedNode = { nodeId: 'node-1', nodeName: 'Archive' }
const rotationTime = 1_700_000_000_000

function expectIdentity(
  scopes: ScopeManager,
  section: { page: string; label: string; lead: string },
) {
  const trail = section === overview ? [overview] : [overview, section]
  expect(pageIdentity(scopes).get()).toEqual({
    label: section.label,
    lead: section.lead,
    breadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      ...trail.map(({ page, label }) => ({ page, label })),
    ],
    children:
      section === overview
        ? children.map((child) => ({ ...child, icon: null }))
        : [],
  })
}

function checkWindow<R>(
  table: LogsReader & { controller: TableViewportController<R> },
  deliver: (reader: LogsReader) => void,
  sort: TableSort,
  anchor: TableAnchor,
) {
  const receive = vi.spyOn(table.controller, 'ingestSubscriptionWindow')
  deliver(table)
  expect(receive).toHaveBeenCalledWith(
    expect.any(Array),
    1,
    true,
    anchor,
    anchor,
    25,
    [sort],
    {},
    [],
    0,
    { hasRowsBefore: false, hasRowsAfter: false },
  )
}

describe('Logs subscription page responses', () => {
  it('opens the overview with its node window', () =>
    prove('page/hilos_logs.json', overview.page, (context, deliver) => {
      const table = createHilosLogNodesTable(context)
      checkWindow(
        table,
        deliver,
        { field: 'nodeName', direction: 'asc' },
        { nodeId: 'node-1' },
      )
      expectIdentity(context.scopes, overview)
      expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
        {
          ...namedNode,
          available: true,
          lastRotationAt: rotationTime,
          liveBytes: 384,
          archiveBytes: 128,
          growthBytesPerDay: 64,
          batchesDueForTakeout: 0,
        },
      ])
    }))

  it('opens By key with the weight and growth of the worker log', () =>
    prove('page/hilos_logs_keys.json', keys.page, (context, deliver) => {
      const table = createHilosLogKeysTable(context, createSignal(null))
      checkWindow(
        table,
        deliver,
        { field: 'bytes', direction: 'desc' },
        { bytes: 512, rowKey: 'node-1:worker-0.log' },
      )
      expectIdentity(context.scopes, keys)
      expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
        {
          rowKey: 'node-1:worker-0.log',
          node: 'node-1',
          nodeName: 'Archive',
          key: 'worker-0.log',
          class: 'worker',
          live: true,
          batchCount: 1,
          lastBatchAt: rotationTime,
          bytes: 512,
          growthPerDay: 64,
        },
      ])
    }))

  it('opens Rotations with the archived batch', () =>
    prove(
      'page/hilos_logs_rotations.json',
      rotations.page,
      (context, deliver) => {
        const table = createHilosLogRotationsTable(context, createSignal(null))
        checkWindow(
          table,
          deliver,
          { field: 'batchAt', direction: 'desc' },
          { batchAt: rotationTime, rowKey: 'node-1:1700000000' },
        )
        expectIdentity(context.scopes, rotations)
        expect(table.controller.rows.get().map(({ row }) => row)).toMatchObject(
          [
            {
              rowKey: 'node-1:1700000000',
              batchAt: rotationTime,
              node: 'node-1',
              nodeName: 'Archive',
              workerFileCount: 1,
              bytes: 128,
              retentionState: 'kept',
            },
          ],
        )
      },
    ))

  it('opens Settings at its place in the Logs section', () =>
    prove(
      'page/hilos_logs_settings.json',
      settings.page,
      (context, deliver) => {
        deliver()
        expectIdentity(context.scopes, settings)
      },
    ))

  it('opens Viewer at its place in the Logs section', () =>
    prove('page/hilos_logs_view.json', viewer.page, (context, deliver) => {
      deliver()
      expectIdentity(context.scopes, viewer)
    }))

  it('opens By worker with its regular stream', () =>
    prove('page/hilos_logs_workers.json', workers.page, (context, deliver) => {
      const table = createHilosLogWorkersTable(context, createSignal(null))
      checkWindow(
        table,
        deliver,
        { field: 'bytes', direction: 'desc' },
        { bytes: 512, rowKey: 'node-1:worker-0.log' },
      )
      expectIdentity(context.scopes, workers)
      expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
        {
          rowKey: 'node-1:worker-0.log',
          node: 'node-1',
          nodeName: 'Archive',
          key: 'worker-0.log',
          type: 'regular',
          live: true,
          batchCount: 1,
          lastBatchAt: rotationTime,
          bytes: 512,
        },
      ])
    }))
})

describe('Logs subscription signals', () => {
  it('delivers the overview totals and the named node', () =>
    prove(
      'frame/subscription_page_hilos_logs.json',
      overview.page,
      (context, deliver) => {
        const model = createHilosLogsOverview(context)
        deliver(model)
        expect(model.overview.get()).toMatchObject({
          available: true,
          totalRotationsAllTime: 1,
          totalWeightWorkerKeysBytes: 512,
          growthBytesPerDay: 64,
          lastRotationAt: '2023-11-14T22:13:20.000Z',
          nodes: [{ ...namedNode, liveBytes: 384, archiveBytes: 128 }],
        })
      },
    ))

  it('delivers the node choices to By key', () =>
    prove(
      'frame/subscription_page_hilos_logs_keys.json',
      keys.page,
      (context, deliver) => {
        const model = createHilosLogKeysHeader(context)
        deliver(model)
        expect(model.header.get()).toEqual({
          available: true,
          nodes: [namedNode],
        })
      },
    ))

  it('delivers the effective rotation and retention policy', () =>
    prove(
      'frame/subscription_page_hilos_logs_rotations.json',
      rotations.page,
      (context, deliver) => {
        const model = createHilosLogRotationsHeader(context)
        deliver(model)
        expect(model.header.get()).toEqual({
          available: true,
          nodes: [namedNode],
          rotationCron: '0 3 * * *',
          rotationMaxAgeSeconds: 0,
          rotationMaxLiveSizeBytes: 512 * 1024 ** 2,
          retentionKeepBatches: 3,
          retentionMaxAgeSeconds: 30 * 86400,
          preset: 'normal',
          presetEdited: false,
        })
      },
    ))

  it('delivers the applied preset and the edited write level', () =>
    prove(
      'frame/subscription_page_hilos_logs_settings.json',
      settings.page,
      (context, deliver) => {
        const model = createHilosSettingPresets(context, LOG_SETTINGS_SIGNAL)
        deliver(model)
        expect(model.state.get()).toMatchObject({
          group: 'logs',
          selected: 'normal',
          presets: [
            { name: 'frugal', values: { 'logs.write_level': 'WARNING' } },
            { name: 'normal', values: { 'logs.write_level': 'INFO' } },
            { name: 'investigation', values: { 'logs.write_level': 'DEBUG' } },
          ],
          differences: [
            {
              key: 'logs.write_level',
              presetValue: 'INFO',
              currentValue: 'DEBUG',
            },
          ],
        })
      },
    ))

  it('delivers the live and archived worker stream to Viewer', () =>
    prove(
      'frame/subscription_page_hilos_logs_view.json',
      viewer.page,
      (context, deliver) => {
        const model = createHilosLogViewer(context, {
          currentRoute: createSignal({
            page: viewer.page,
            params: {},
            admin: true,
          }),
          replacePath: vi.fn(),
        })
        deliver(model)
        expect(model.catalog.get()).toEqual({
          available: true,
          clusterEnabled: true,
          nodes: [
            {
              ...namedNode,
              available: true,
              batches: [rotationTime],
              streams: [
                {
                  key: 'worker-0.log',
                  class: 'worker',
                  live: true,
                  batchTimestamps: [rotationTime],
                },
              ],
            },
          ],
        })
      },
    ))

  it('delivers the node choices to By worker', () =>
    prove(
      'frame/subscription_page_hilos_logs_workers.json',
      workers.page,
      (context, deliver) => {
        const model = createHilosLogWorkersHeader(context)
        deliver(model)
        expect(model.header.get()).toEqual({
          available: true,
          nodes: [namedNode],
        })
      },
    ))
})
