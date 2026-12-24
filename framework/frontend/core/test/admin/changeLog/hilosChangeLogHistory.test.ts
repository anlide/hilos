import { describe, expect, it, vi } from 'vitest'

import {
  createHilosChangeLogHistoryTable,
  resolveHilosChangeLogHistoryRow,
} from '../../../src/admin/changeLog/hilosChangeLogHistory.js'
import { type HilosChangeLogContext } from '../../../src/admin/changeLog/hilosChangeLog.js'
import { type HilosConnection } from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import {
  createTableWindowServer,
  type TableWindowServer,
} from '../../../src/testing/index.js'

function rawRow(rowKey: string, slot: Record<string, unknown>): TableRow {
  return { rowKey, slots: { history: slot } }
}

function stubTable(
  record?: readonly (number | string)[],
  pageHeading = false,
): {
  table: ReturnType<typeof createHilosChangeLogHistoryTable>
  sent: TableWindowServer['requests']
  fields: string[]
} {
  // The window server opens the table and answers every window request.
  const windows = createTableWindowServer({
    page: HilosPages.CHANGE_LOG_TABLE_HISTORY,
    tables: { hilosChangeLogHistory: { rows: [], limit: 25 } },
  })
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.CHANGE_LOG_TABLE_HISTORY)
  const fields = ['name']
  const context: HilosChangeLogContext = {
    connection: {
      ...windows.connection,
      sendTableRendered(): boolean {
        return true
      },
    } as unknown as HilosConnection,
    scopes,
  }
  return {
    table: createHilosChangeLogHistoryTable(context, {
      table: 'bot',
      record,
      fields: () => fields,
      pageHeading,
    }),
    sent: windows.requests,
    fields,
  }
}

describe('change-log history row', () => {
  it('resolves field changes, the record key and hidden names', () => {
    const row = resolveHilosChangeLogHistoryRow(
      rawRow('9', {
        rowKey: 99,
        createdAt: '2026-10-09T10:11:12.123Z',
        recordKey: [57, 'en'],
        mutation: 'update',
        changes: [
          {
            field: 'name',
            kind: 'inline',
            oldPresent: true,
            newPresent: true,
            oldValue: 'before',
            newValue: 'after',
            customTriggerName: 'SetBotName',
            bodyOmitted: false,
          },
          {
            field: 'body',
            kind: 'long',
            oldPresent: true,
            newPresent: true,
            oldValue: null,
            newValue: null,
            customTriggerName: null,
            bodyOmitted: true,
          },
        ],
        receiptId: 7,
        actorId: 3,
        actorLabel: { _hidden: true },
        actorDeleted: false,
        subjectId: null,
        subjectLabel: { _hidden: true },
        subjectDeleted: false,
        channel: 'web',
      }),
    )
    expect(row.rowKey).toBe(9)
    expect(row.recordKey).toEqual([57, 'en'])
    expect(row.changes).toHaveLength(2)
    expect(
      row.changes.map(({ customTriggerName }) => customTriggerName),
    ).toEqual(['SetBotName', null])
    expect(row.changes[1]?.bodyOmitted).toBe(true)
    expect(row.actorLabel).toBe(HIDDEN_VALUE)
    expect(row.subjectLabel).toBe(HIDDEN_VALUE)
  })

  it('resolves the archive month when the receipt is absent', () => {
    const row = resolveHilosChangeLogHistoryRow(
      rawRow('9', { receiptId: null, archivedReceiptMonth: '2026-08' }),
    )
    expect(row.receiptId).toBeNull()
    expect(row.archivedReceiptMonth).toBe('2026-08')
  })

  it('returns no changes when the slot list is malformed', () => {
    expect(
      resolveHilosChangeLogHistoryRow(rawRow('3', { changes: 1 })).changes,
    ).toEqual([])
  })
})

describe('change-log history viewport', () => {
  it('lets an adopted page heading name the table while keeping history content', () => {
    const { declaration } = stubTable(undefined, true).table.controller.frame
    expect(declaration.title).toBeUndefined()
    expect(declaration.subtitle).toBe('All records of this table')
    expect(declaration.search?.placeholder).toBe('Who…')
    expect(
      stubTable([57], true).table.controller.frame.declaration.empty?.title,
    ).toBe('No changes recorded for this record yet')
  })

  it('declares sortable time, history filters and the empty state', () => {
    const { table, fields } = stubTable()
    const frame = table.controller.frame
    expect(frame.declaration?.title).toBe('History')
    expect(frame.declaration?.subtitle).toBe('All records of this table')
    expect(frame.declaration?.search?.placeholder).toBe('Who…')
    expect(frame.declaration?.empty?.title).toBe(
      'No changes recorded for this table yet',
    )
    const columns = frame.columns.get()
    expect(columns.map(({ key }) => key)).toEqual([
      'createdAt',
      'recordKey',
      'mutation',
      'changes',
      'actorLabel',
      'actions',
    ])
    expect(columns[0]?.sortable).toBe(true)
    expect(columns[0]?.card).toBe('title')
    expect(columns.slice(1).every(({ sortable }) => sortable !== true)).toBe(
      true,
    )
    expect(columns[4]?.reads).toEqual([
      'actorId',
      'actorDeleted',
      'subjectId',
      'subjectLabel',
      'subjectDeleted',
      'channel',
      'receiptId',
    ])
    expect(columns[5]?.reads).toEqual(['receiptId'])

    const filters = frame.declaration?.filters
    const resolved = typeof filters === 'function' ? filters() : filters
    expect(
      resolved?.map((filter) => ('key' in filter ? filter.key : '')),
    ).toEqual(['field', 'period'])
    const fieldFilter = resolved?.[0]
    if (fieldFilter?.kind === 'select') {
      expect(fieldFilter.options()).toEqual([{ value: 'name', label: 'name' }])
      fields.push('type')
      expect(fieldFilter.options()).toEqual([
        { value: 'name', label: 'name' },
        { value: 'type', label: 'type' },
      ])
    }
    const period = resolved?.[1]
    if (period?.kind === 'select') {
      expect(period.anyLabel).toBe('All time')
      expect(period.options().map(({ value }) => value)).toEqual([
        'day',
        'week',
        'month',
      ])
    }
  })

  it('drops the subtitle and speaks of the record when narrowed to one', () => {
    const declaration = stubTable([57]).table.controller.frame.declaration
    expect(declaration?.title).toBe('History')
    expect(declaration?.subtitle).toBeUndefined()
    expect(declaration?.empty?.title).toBe(
      'No changes recorded for this record yet',
    )
  })

  it('routes first windows, viewport requests and rendered fields through History', () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.CHANGE_LOG_TABLE_HISTORY)
    const listeners = new Map<string, Set<(signal: unknown) => void>>()
    const windows = createTableWindowServer({
      page: HilosPages.CHANGE_LOG_TABLE_HISTORY,
      deliver: (frame) => {
        for (const listener of listeners.get('tableWindow') ?? [])
          listener({ data: frame.data })
      },
    })
    // The preset's request waits for the reply that carries its page and id.
    const answerAgain = windows.hold()
    const connection = {
      registerTableWindow: vi.fn(),
      unregisterTableWindow: vi.fn(),
      tableWindowDescriptors: () => ({}),
      sendTableViewport: vi.fn(windows.connection.sendTableViewport),
      sendTableRendered: vi.fn(() => true),
      on(event: string, listener: (signal: unknown) => void) {
        const set = listeners.get(event) ?? new Set<(signal: unknown) => void>()
        listeners.set(event, set)
        set.add(listener)
        return () => set.delete(listener)
      },
    }
    const table = createHilosChangeLogHistoryTable(
      { connection: connection as unknown as HilosConnection, scopes },
      { table: 'bot', fields: () => ['name'] },
    )
    table.start()
    /** The history as a page declares it: the same one row, under any address. */
    const declare = (page: string) => {
      windows.tables.hilosChangeLogHistory = {
        page,
        rows: [
          rawRow('9', {
            createdAt: '2026-10-09T10:11:12.123Z',
            recordKey: [57],
            mutation: 'update',
            changes: [],
          }),
        ],
        limit: 25,
      }
    }
    const firstWindow = (page: string) => {
      declare(page)

      return {
        type: 'page_response',
        data: {
          page,
          payload: {
            windows: {
              hilosChangeLogHistory: windows.subscriptionWindow(
                'hilosChangeLogHistory',
              ),
            },
          },
        },
      }
    }
    for (const listener of listeners.get('projectSignal') ?? [])
      listener(firstWindow(HilosPages.CHANGE_LOG_TABLE))
    expect(table.controller.rows.get()).toHaveLength(0)
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
    for (const listener of listeners.get('projectSignal') ?? [])
      listener(firstWindow(HilosPages.CHANGE_LOG_TABLE_HISTORY))
    expect(connection.sendTableViewport).toHaveBeenCalledWith(
      HilosPages.CHANGE_LOG_TABLE_HISTORY,
      'hilosChangeLogHistory',
      expect.objectContaining({
        rendered: expect.arrayContaining(['recordKey', 'actorId', 'receiptId']),
      }),
    )
    declare(HilosPages.CHANGE_LOG_TABLE)
    windows.snapshot('hilosChangeLogHistory')
    expect(table.controller.rows.get()).toHaveLength(0)
    declare(HilosPages.CHANGE_LOG_TABLE_HISTORY)
    windows.answer()
    answerAgain()
    expect(table.controller.rows.get()).toHaveLength(1)
    table.controller.setFilter('period', 'week')
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      HilosPages.CHANGE_LOG_TABLE_HISTORY,
      'hilosChangeLogHistory',
      expect.objectContaining({ filter: { table: 'bot', period: 'week' } }),
    )
    table.dispose()
    expect(connection.unregisterTableWindow).toHaveBeenCalledWith(
      'hilosChangeLogHistory',
      expect.anything(),
    )
    expect([...listeners.values()].every((set) => set.size === 0)).toBe(true)
  })

  it('keeps the table and record preset in the initial viewport and on reset', () => {
    const { table, sent } = stubTable([57])
    table.start()
    expect(sent.at(-1)?.page).toBe(HilosPages.CHANGE_LOG_TABLE_HISTORY)
    expect(sent.at(-1)?.tableKey).toBe('hilosChangeLogHistory')
    expect(sent.at(-1)?.descriptor.filter).toEqual({
      table: 'bot',
      record: [57],
    })
    table.controller.setFilter('period', 'week')
    table.controller.resetFilters()
    expect(sent.at(-1)?.descriptor.filter).toEqual({
      table: 'bot',
      record: [57],
    })
    const withoutRecord = stubTable()
    withoutRecord.table.start()
    expect(withoutRecord.sent.at(-1)?.descriptor.filter).toEqual({
      table: 'bot',
    })
    table.dispose()
    withoutRecord.table.dispose()
  })
})
