import { describe, expect, it, onTestFinished, vi } from 'vitest'

import { createHilosChangeLogBatchesTable } from '../../../src/admin/changeLog/hilosChangeLogBatches.js'
import { createHilosChangeLogFeedTable } from '../../../src/admin/changeLog/hilosChangeLogFeed.js'
import { createHilosChangeLogHistoryTable } from '../../../src/admin/changeLog/hilosChangeLogHistory.js'
import { createHilosChangeLogNoisyColumnsTable } from '../../../src/admin/changeLog/hilosChangeLogNoisyColumns.js'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  changeLogRetentionNotice,
  readHilosChangeLogOverview,
} from '../../../src/admin/changeLog/hilosChangeLogOverview.js'
import {
  CHANGE_LOG_TABLE_ROUTE_PARAM,
  CHANGE_LOG_TABLE_SECTION,
  readHilosChangeLogTable,
  type HilosChangeLogTableDetail,
} from '../../../src/admin/changeLog/hilosChangeLogTable.js'
import { createHilosChangeLogTableColumnsTable } from '../../../src/admin/changeLog/hilosChangeLogTableColumns.js'
import {
  CHANGE_LOG_NOISY_COLUMNS_SECTION,
  readHilosChangeLogNoisyColumns,
} from '../../../src/admin/changeLog/hilosChangeLogTablePolicies.js'
import { createHilosChangeLogTablesTable } from '../../../src/admin/changeLog/hilosChangeLogTables.js'
import { createHilosChangeLogTableTriggersTable } from '../../../src/admin/changeLog/hilosChangeLogTableTriggers.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../src/protocol/constants.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { type ScopeManager } from '../../../src/state/ScopeManager.js'
import { type TableViewportController } from '../../../src/table/TableViewportController.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import { openChangeLogWireSocket } from './changeLogWireSocket.js'

const tableId = 'hilos_user'

type PageContext = ReturnType<typeof openChangeLogWireSocket>['context']

function withPageAnswer(
  { text }: WireContractCase,
  page: string,
  label: string,
  check: (context: PageContext) => void,
  params: Record<string, unknown> = {},
): void {
  const { socket, context, close } = openChangeLogWireSocket(page, params)
  try {
    socket.emit('message', { data: text })

    expect(context.scopes.page()?.key).toBe(page)
    expect(pageIdentity(context.scopes).get()?.label).toBe(label)
    check(context)
  } finally {
    close()
  }
}

function withTablePageAnswer(
  wire: WireContractCase,
  page: string,
  label: string,
  check: (context: PageContext, detail: HilosChangeLogTableDetail) => void,
): void {
  withPageAnswer(
    wire,
    page,
    label,
    (context) => check(context, expectTablePage(context.scopes)),
    { [CHANGE_LOG_TABLE_ROUTE_PARAM]: tableId },
  )
}

function expectTablePage(scopes: ScopeManager): HilosChangeLogTableDetail {
  const identity = pageIdentity(scopes).get()
  expect(identity?.pageHeadOwner?.page).toBe(HilosPages.CHANGE_LOG_TABLE)
  expect(identity?.pageTabs).toEqual([
    { page: HilosPages.CHANGE_LOG_TABLE, label: 'Overview' },
    { page: HilosPages.CHANGE_LOG_TABLE_COLUMNS, label: 'Columns' },
    { page: HilosPages.CHANGE_LOG_TABLE_TRIGGERS, label: 'Triggers' },
    { page: HilosPages.CHANGE_LOG_TABLE_HISTORY, label: 'History' },
  ])

  const detail = readHilosChangeLogTable(
    scopes.pageDataSignal(CHANGE_LOG_TABLE_SECTION).get(),
  )
  expect(detail).toMatchObject({
    name: tableId,
    owner: 'framework',
    journaled: true,
  })
  if (detail === null) throw new Error('Missing live-table metadata')
  return detail
}

function readOverview(scopes: ScopeManager) {
  return readHilosChangeLogOverview(
    scopes.pageDataSignal(CHANGE_LOG_OVERVIEW_SECTION).get(),
  )
}

function withRows<Row>(
  table: {
    controller: TableViewportController<Row>
    start(): void
    dispose(): void
  },
  check: (rows: readonly (Row | null)[]) => void,
): void {
  try {
    table.start()
    check(table.controller.rows.get().map(({ row }) => row))
  } finally {
    table.dispose()
  }
}

describe('Change Log page wire contracts', () => {
  it('applies the Overview summary', async () => {
    await readWireContract('page/hilos_change_log.json').prove({
      'journal-overview': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.CHANGE_LOG,
          'Change Log',
          ({ scopes }) => {
            const overview = readOverview(scopes)
            expect(overview).toMatchObject({
              journalEntries: 1,
              archive: {
                batchCount: 2,
                databaseBytes: 828375040,
                fileBytes: 120586240,
                oldestMonth: '2025-08',
              },
              retentionMonths: 0,
            })
            expect(overview?.retentionPreview).toStrictEqual(
              [3, 6, 12, 24, 60].map((months) => ({
                months,
                batches: 1,
                newestMonth: '2020-01',
              })),
            )
            expect(
              changeLogRetentionNotice(
                12,
                overview?.retentionMonths,
                overview?.retentionPreview,
              ),
            ).toEqual({
              kind: 'transfer',
              text: 'Tonight 1 batch will leave for the archive: January 2020. It will not be in the feed or table history until you bring it back.',
            })
          },
        ),
    })
  })

  it('applies the Archive batch window', async () => {
    await readWireContract('page/hilos_change_log_archive.json').prove({
      'archive-batches': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.CHANGE_LOG_ARCHIVE,
          'Archive',
          (context) => {
            expect(
              pageIdentity(context.scopes).get()?.pageHeadOwner?.page,
            ).toBe(HilosPages.CHANGE_LOG)
            withRows(createHilosChangeLogBatchesTable(context), (rows) => {
              expect(rows).toMatchObject([
                {
                  month: '2025-09',
                  state: 'transferring',
                  databaseBytes: 429916160,
                  fileBytes: null,
                },
                {
                  month: '2025-08',
                  state: 'archived',
                  databaseBytes: 398458880,
                  fileBytes: 120586240,
                },
              ])
            })
          },
        ),
    })
  })

  it('applies the Feed summary and receipt window', async () => {
    await readWireContract('page/hilos_change_log_feed.json').prove({
      'journal-receipt': (wire) =>
        withPageAnswer(wire, HilosPages.CHANGE_LOG_FEED, 'Feed', (context) => {
          const overview = readOverview(context.scopes)
          expect(overview).toMatchObject({
            journalEntries: 1,
            journaledTables: ['hilos_setting', tableId],
          })
          withRows(
            createHilosChangeLogFeedTable(context, {
              tables: () => overview?.journaledTables ?? [],
            }),
            (rows) => {
              expect(rows).toMatchObject([
                {
                  receiptId: 1,
                  actorLabel: 'Section actor',
                  subjectLabel: 'Section subject',
                  action: 'user.update',
                },
              ])
            },
          )
        }),
    })
  })

  it('applies the Noisy columns policy and window', async () => {
    await readWireContract('page/hilos_change_log_noisy.json').prove({
      'noisy-columns': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.CHANGE_LOG_NOISY,
          'Noisy columns',
          (context) => {
            const policy = readHilosChangeLogNoisyColumns(
              context.scopes
                .pageDataSignal(CHANGE_LOG_NOISY_COLUMNS_SECTION)
                .get(),
            )
            expect(policy).toEqual([
              {
                table: tableId,
                column: 'last_activity',
                reason: 'Changes on every user request',
              },
            ])
            withRows(createHilosChangeLogNoisyColumnsTable(context), (rows) => {
              expect(rows).toMatchObject([
                {
                  table: tableId,
                  column: 'last_activity',
                  reason: policy?.[0]?.reason,
                },
              ])
            })
          },
        ),
    })
  })

  it('applies the Tracked tables catalog and window', async () => {
    await readWireContract('page/hilos_change_log_tables.json').prove({
      'live-tables': (wire) =>
        withPageAnswer(
          wire,
          HilosPages.CHANGE_LOG_TABLES,
          'Tracked tables',
          (context) => {
            withRows(createHilosChangeLogTablesTable(context), (rows) => {
              expect(rows).toContainEqual(
                expect.objectContaining({
                  name: tableId,
                  owner: 'framework',
                  journaled: true,
                }),
              )
            })
          },
        ),
    })
  })

  it('applies the live table overview', async () => {
    await readWireContract('page/hilos_change_log_table.json').prove({
      'live-table': (wire) =>
        withTablePageAnswer(
          wire,
          HilosPages.CHANGE_LOG_TABLE,
          'Tracked table',
          (_context, detail) => {
            expect(detail.columns).toContainEqual(
              expect.objectContaining({
                name: 'id',
                mode: 'record_key',
                storage: null,
              }),
            )
            expect(detail.triggers.map(({ event }) => event)).toStrictEqual([
              'INSERT',
              'UPDATE',
              'DELETE',
            ])
          },
        ),
    })
  })

  it('applies the live table Columns window', async () => {
    await readWireContract('page/hilos_change_log_table_columns.json').prove({
      'table-columns': (wire) =>
        withTablePageAnswer(
          wire,
          HilosPages.CHANGE_LOG_TABLE_COLUMNS,
          'Columns',
          (context, detail) => {
            withRows(
              createHilosChangeLogTableColumnsTable(context, {
                table: tableId,
              }),
              (rows) => {
                expect(rows).toStrictEqual(
                  detail.columns.map((column) => ({
                    rowKey: column.name,
                    ...column,
                  })),
                )
              },
            )
          },
        ),
    })
  })

  it('reports and restores the live table History window', async () => {
    vi.useFakeTimers()
    onTestFinished(() => {
      vi.useRealTimers()
    })
    await readWireContract('page/hilos_change_log_table_history.json').prove({
      'table-history': ({ text }) => {
        const page = HilosPages.CHANGE_LOG_TABLE_HISTORY
        const params = { [CHANGE_LOG_TABLE_ROUTE_PARAM]: tableId }
        const { socket, pages, context, reconnect, close } =
          openChangeLogWireSocket(page, params)
        const table = createHilosChangeLogHistoryTable(context, {
          table: tableId,
          fields: () => [],
        })
        try {
          table.start()
          expect(JSON.parse(socket.send.mock.calls[0]![0])).toStrictEqual({
            type: 'page_subscribe',
            page,
            params,
          })
          socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
            page,
            payload: {
              windows: {
                hilosChangeLogHistory: {
                  rows: [],
                  totalCount: 0,
                  totalExact: true,
                  hasRowsBefore: false,
                  hasRowsAfter: false,
                  firstAnchor: null,
                  lastAnchor: null,
                  limit: 25,
                  sort: [{ field: 'createdAt', direction: 'desc' }],
                  filter: { table: tableId },
                  rowsBefore: 0,
                },
              },
            },
          })
          expect(pages.pageLoading.get()).toBe(false)
          expect(table.controller.rows.get()).toStrictEqual([])
          const openedScope = context.scopes.page()
          // A numbered address survives a reconnect. A fresh opening starts by anchor.
          table.controller.setPage(0)

          const resumed = reconnect()
          expect(resumed.send).toHaveBeenCalledTimes(1)
          expect(JSON.parse(resumed.send.mock.calls[0]![0])).toStrictEqual({
            type: 'page_subscribe',
            page,
            params,
            tableWindows: {
              hilosChangeLogHistory: {
                filter: { table: tableId },
                sort: [{ field: 'createdAt', direction: 'desc' }],
                limit: 25,
                pageIndex: 0,
                rendered: [
                  'createdAt',
                  'recordKey',
                  'mutation',
                  'changes',
                  'actorLabel',
                  'actorId',
                  'actorDeleted',
                  'subjectId',
                  'subjectLabel',
                  'subjectDeleted',
                  'channel',
                  'receiptId',
                ],
              },
            },
          })

          resumed.emit('message', { data: text })
          expect(context.scopes.page()).toBe(openedScope)
          expect(context.scopes.page()?.key).toBe(page)
          expect(pageIdentity(context.scopes).get()?.label).toBe('History')
          expectTablePage(context.scopes)
          expect(table.controller.frame.body.get()).toBe('rows')
          expect(
            table.controller.rows.get().map(({ row }) => row),
          ).toMatchObject([
            {
              rowKey: 1,
              recordKey: [8],
              mutation: 'update',
              actorLabel: 'Section actor',
              receiptId: 1,
            },
          ])
        } finally {
          table.dispose()
          close()
        }
      },
    })
  })

  it('applies the live table Triggers window', async () => {
    await readWireContract('page/hilos_change_log_table_triggers.json').prove({
      'table-triggers': (wire) =>
        withTablePageAnswer(
          wire,
          HilosPages.CHANGE_LOG_TABLE_TRIGGERS,
          'Triggers',
          (context, detail) => {
            withRows(
              createHilosChangeLogTableTriggersTable(context, {
                table: tableId,
              }),
              (rows) => {
                expect(rows).toStrictEqual(
                  detail.triggers.map((trigger) => ({
                    rowKey: trigger.name,
                    ...trigger,
                  })),
                )
              },
            )
          },
        ),
    })
  })
})
