import { describe, expect, it } from 'vitest'

import { type HilosChangeLogHistoryRow } from '../../../src/admin/changeLog/hilosChangeLogHistory.js'
import {
  CHANGE_LOG_RECORD_ROUTE_PARAM,
  CHANGE_LOG_TABLE_ROUTE_PARAM,
  CHANGE_LOG_TABLE_SECTION,
  changeLogColumnModeCard,
  changeLogTableColumnCounts,
  changeLogTableJournalSince,
  changeLogRecordRouteParam,
  formatChangeLogColumnStorage,
  formatChangeLogHistoryChanges,
  formatChangeLogTrigger,
  readChangeLogRecordRouteParam,
  readHilosChangeLogTable,
  type HilosChangeLogTableColumn,
  type HilosChangeLogTableDetail,
  type HilosChangeLogTableTrigger,
} from '../../../src/admin/changeLog/hilosChangeLogTable.js'
import { formatChangeLogColumnCounts } from '../../../src/admin/changeLog/hilosChangeLogTables.js'
import {
  changeLogHistoryChangeLines,
  changeLogCustomTriggerBadge,
  changeLogIncomingTriggers,
  changeLogTriggerOwnerBadge,
  formatChangeLogTriggerCounts,
  type HilosChangeLogHistoryChangeLine,
  type HilosChangeLogTriggerTarget,
} from '../../../src/admin/changeLog/index.js'
import {
  HilosPages,
  HILOS_ROUTE_DECLARATIONS,
} from '../../../src/routing/hilosPages.js'
import { createPageRouter } from '../../../src/routing/PageRouter.js'

const nameColumn: HilosChangeLogTableColumn = {
  name: 'name',
  sqlType: 'varchar',
  mode: 'value',
  storage: 'inline',
  noiseReason: null,
}

const insertTrigger: HilosChangeLogTableTrigger = {
  name: 'hilos_cl_bot_after_insert',
  owner: 'service',
  timing: 'AFTER',
  event: 'INSERT',
  table: 'bot',
  writesTo: [],
  validFromMigration: 71,
}

const counterUpdate: HilosChangeLogTriggerTarget = {
  table: 'bot',
  statement: 'UPDATE',
  columns: ['message_count'],
}

const customTrigger: HilosChangeLogTableTrigger = {
  name: 'update_counter',
  owner: 'custom',
  timing: 'BEFORE',
  event: 'INSERT',
  table: 'event_message',
  writesTo: [counterUpdate],
  validFromMigration: 2,
}

const journaled: HilosChangeLogTableDetail = {
  name: 'bot',
  owner: 'project',
  journaled: true,
  changesLast24h: 0,
  lastChangeAt: '2026-10-15T09:10:11.123Z',
  columns: [
    {
      name: 'id',
      sqlType: 'int',
      mode: 'record_key',
      storage: null,
      noiseReason: null,
    },
    nameColumn,
    {
      name: 'last_activity',
      sqlType: 'datetime',
      mode: 'noise',
      storage: 'ignored',
      noiseReason: 'Automatic activity stamp',
    },
  ],
  triggers: [insertTrigger],
}

const untracked: HilosChangeLogTableDetail = {
  name: 'hilos_cache',
  owner: 'framework',
  journaled: false,
  changesLast24h: null,
  lastChangeAt: null,
  columns: [
    {
      name: 'payload',
      sqlType: 'longtext',
      mode: null,
      storage: null,
      noiseReason: null,
    },
  ],
  triggers: [],
}

function valueColumn(
  sqlType: string,
  storage: HilosChangeLogTableColumn['storage'] = 'inline',
): HilosChangeLogTableColumn {
  return { name: 'c', sqlType, mode: 'value', storage, noiseReason: null }
}

function historyRow(
  overrides: Partial<HilosChangeLogHistoryRow>,
): HilosChangeLogHistoryRow {
  return {
    rowKey: 1,
    createdAt: '2026-10-15T09:10:11.123Z',
    recordKey: [57],
    mutation: 'update',
    changes: [],
    receiptId: 7,
    archivedReceiptMonth: null,
    actorId: null,
    actorLabel: null,
    actorDeleted: false,
    subjectId: null,
    subjectLabel: null,
    subjectDeleted: false,
    channel: null,
    ...overrides,
  }
}

describe('change-log table section', () => {
  it('names its section and route params', () => {
    expect(CHANGE_LOG_TABLE_SECTION).toBe('changeLogTable')
    expect(CHANGE_LOG_TABLE_ROUTE_PARAM).toBe('tableId')
    expect(CHANGE_LOG_RECORD_ROUTE_PARAM).toBe('record')
  })

  it('reads a journaled and an untracked table as sent', () => {
    const target = {
      ...journaled,
      columns: [
        ...journaled.columns,
        { ...nameColumn, name: 'message_count', sqlType: 'int', mode: 'trig' },
      ],
      triggers: [insertTrigger, customTrigger],
    }
    const source = {
      ...untracked,
      name: customTrigger.table,
      triggers: [customTrigger],
    }
    expect(readHilosChangeLogTable(target)).toEqual(target)
    expect(readHilosChangeLogTable(source)).toEqual(source)
  })

  it('reads a damaged section as null', () => {
    expect(readHilosChangeLogTable(null)).toBeNull()
    expect(readHilosChangeLogTable([])).toBeNull()
    expect(readHilosChangeLogTable({ ...journaled, name: '' })).toBeNull()
    expect(
      readHilosChangeLogTable({ ...journaled, owner: 'vendor' }),
    ).toBeNull()
    expect(
      readHilosChangeLogTable({ ...journaled, changesLast24h: 1.5 }),
    ).toBeNull()
    expect(
      readHilosChangeLogTable({
        ...journaled,
        columns: [{ ...nameColumn, mode: 'trigger' }],
      }),
    ).toBeNull()
    expect(
      readHilosChangeLogTable({
        ...journaled,
        columns: [{ ...nameColumn, storage: 'blob' }],
      }),
    ).toBeNull()
    expect(
      readHilosChangeLogTable({
        ...journaled,
        triggers: [{ ...insertTrigger, event: 'REPLACE' }],
      }),
    ).toBeNull()
    expect(
      readHilosChangeLogTable({ ...journaled, triggers: undefined }),
    ).toBeNull()
  })

  it('finds the earliest service migration independently of declaration order', () => {
    const detail = {
      ...journaled,
      triggers: [
        { ...insertTrigger, validFromMigration: 82 },
        { ...insertTrigger, event: 'UPDATE' as const, validFromMigration: 9 },
        { ...insertTrigger, event: 'DELETE' as const, validFromMigration: 71 },
        customTrigger,
      ],
    }
    expect(changeLogTableJournalSince(detail)).toBe(9)
    expect(
      detail.triggers.map(({ validFromMigration }) => validFromMigration),
    ).toEqual([82, 9, 71, 2])
    expect(changeLogTableJournalSince(journaled)).toBe(71)
    expect(
      changeLogTableJournalSince({ ...journaled, triggers: [] }),
    ).toBeNull()
    expect(changeLogTableJournalSince(untracked)).toBeNull()
    expect(
      changeLogTableJournalSince({ ...untracked, triggers: [customTrigger] }),
    ).toBeNull()
  })

  it('counts each mode and combines values with triggers and facts with binaries', () => {
    const modes: HilosChangeLogTableColumn['mode'][] = [
      'record_key',
      'value',
      'value',
      'personal',
      'binary',
      'binary',
      'noise',
      'secret',
      'trig',
      null,
    ]
    const detail = {
      ...journaled,
      columns: modes.map((mode, index) => ({
        ...nameColumn,
        name: `c${index}`,
        mode,
      })),
    }
    const before = structuredClone(detail)
    const counts = changeLogTableColumnCounts(detail)
    expect(counts).toEqual({
      value: 2,
      personal: 1,
      binary: 2,
      secret: 1,
      noise: 1,
      trig: 1,
    })
    expect(formatChangeLogColumnCounts(counts)).toBe(
      'with value 3 · as fact 3 · noisy 1 · secret 1',
    )
    expect(detail.columns).toHaveLength(10)
    expect(detail).toEqual(before)
  })

  it('returns zero counts for empty, untracked and record-key-only declarations', () => {
    for (const detail of [
      { ...journaled, columns: [] },
      untracked,
      { ...journaled, columns: [journaled.columns[0]!] },
    ]) {
      expect(changeLogTableColumnCounts(detail)).toEqual({
        value: 0,
        personal: 0,
        binary: 0,
        secret: 0,
        noise: 0,
        trig: 0,
      })
      expect(
        formatChangeLogColumnCounts(changeLogTableColumnCounts(detail)),
      ).toBe('—')
    }
  })
})

describe('change-log record route param', () => {
  const router = createPageRouter(HILOS_ROUTE_DECLARATIONS)

  function roundTrip(key: readonly (number | string)[]): {
    path: string | undefined
    record: string[] | null
  } {
    const path = router.path(HilosPages.CHANGE_LOG_TABLE_HISTORY, {
      tableId: 'bot',
      record: changeLogRecordRouteParam(key),
    })
    const match = router.match(path ?? '')
    expect(match.page).toBe(HilosPages.CHANGE_LOG_TABLE_HISTORY)
    expect(match.params.tableId).toBe('bot')
    return {
      path,
      record: readChangeLogRecordRouteParam(match.params.record),
    }
  }

  it('addresses a numeric record in the example form', () => {
    expect(roundTrip([57])).toEqual({
      path: '/hilos/change-log/table/bot/history/57',
      record: ['57'],
    })
  })

  it('carries a string with a comma and a percent sign back whole', () => {
    expect(changeLogRecordRouteParam(['a,b%c'])).toBe('a%2Cb%25c')
    expect(roundTrip(['a,b%c']).record).toEqual(['a,b%c'])
  })

  it('joins the parts of a composite key with a comma', () => {
    expect(changeLogRecordRouteParam([57, 'en'])).toBe('57,en')
    expect(roundTrip([57, 'en,US']).record).toEqual(['57', 'en,US'])
  })

  it('opens the table without a record when the tail is absent', () => {
    const match = router.match('/hilos/change-log/table/bot')
    expect(match).toEqual({
      page: HilosPages.CHANGE_LOG_TABLE,
      params: { tableId: 'bot' },
      admin: true,
    })
    expect(readChangeLogRecordRouteParam(match.params.record)).toBeNull()
    expect(readChangeLogRecordRouteParam('')).toBeNull()
  })

  it('keeps a part that cannot be decoded as it came', () => {
    expect(readChangeLogRecordRouteParam('%E0%A4%A,57')).toEqual([
      '%E0%A4%A',
      '57',
    ])
  })
})

describe('change-log column formatting', () => {
  it('names value columns by their SQL type', () => {
    const expected: ReadonlyArray<readonly [string, string]> = [
      ['tinyint', 'Yes / no'],
      ['smallint', 'Number'],
      ['mediumint', 'Number'],
      ['int', 'Number'],
      ['bigint', 'Number'],
      ['decimal', 'Number'],
      ['float', 'Number'],
      ['double', 'Number'],
      ['char', 'String'],
      ['varchar', 'String'],
      ['date', 'Date'],
      ['datetime', 'Date and time'],
      ['timestamp', 'Date and time'],
      ['time', 'Time'],
      ['year', 'Year'],
      ['enum', 'Choice'],
      ['set', 'Choice'],
      ['bit', 'bit'],
    ]
    for (const [sqlType, label] of expected) {
      expect(formatChangeLogColumnStorage(valueColumn(sqlType))).toBe(label)
    }
  })

  it('names long storage before the type and dashes non-value columns', () => {
    expect(formatChangeLogColumnStorage(valueColumn('text', 'long'))).toBe(
      'Long text',
    )
    expect(formatChangeLogColumnStorage(valueColumn('varchar', 'long'))).toBe(
      'Long text',
    )
    const trigInlineColumn = {
      ...valueColumn('varchar'),
      mode: 'trig',
    } as const
    expect(formatChangeLogColumnStorage(trigInlineColumn)).toBe('String')
    expect(
      formatChangeLogColumnStorage({ ...trigInlineColumn, storage: 'long' }),
    ).toBe('Long text')
    expect(
      formatChangeLogColumnStorage({ ...trigInlineColumn, storage: 'fact' }),
    ).toBe('—')
    for (const column of [...journaled.columns, ...untracked.columns]) {
      if (column.mode !== 'value') {
        expect(formatChangeLogColumnStorage(column)).toBe('—')
      }
    }
    expect(
      formatChangeLogColumnStorage({
        ...valueColumn('varchar'),
        mode: 'personal',
        storage: 'fact',
      }),
    ).toBe('—')
  })

  it('finds the mode card by key, and none for an untracked table', () => {
    expect(changeLogColumnModeCard('personal')?.label).toBe(
      'Personal — only a fact',
    )
    expect(changeLogColumnModeCard('trig')?.label).toBe(
      'Written by a custom trigger',
    )
    expect(changeLogColumnModeCard('record_key')?.icon).toBe('bi-key')
    expect(changeLogColumnModeCard(null)).toBeNull()
  })
})

describe('change-log trigger formatting', () => {
  it('describes a service trigger by its interface', () => {
    expect(formatChangeLogTrigger(insertTrigger)).toEqual({
      fires: 'AFTER INSERT on bot',
      writesTo: 'Journal',
      validFrom: 'from migration 071',
    })
    expect(
      formatChangeLogTrigger({
        ...insertTrigger,
        name: 'hilos_cl_bot_after_delete',
        event: 'DELETE',
        validFromMigration: 1204,
      }),
    ).toEqual({
      fires: 'AFTER DELETE on bot',
      writesTo: 'Journal',
      validFrom: 'from migration 1204',
    })
  })

  it('describes a custom BEFORE trigger by its interface', () => {
    expect(formatChangeLogTrigger(customTrigger)).toEqual({
      fires: 'BEFORE INSERT on event_message',
      writesTo: 'bot.message_count',
      validFrom: 'from migration 002',
    })
  })

  it('describes a custom AFTER trigger with its targets in header order', () => {
    expect(
      formatChangeLogTrigger({
        ...customTrigger,
        timing: 'AFTER',
        event: 'DELETE',
        writesTo: [
          { ...counterUpdate, columns: ['message_count', 'last_activity'] },
          { table: 'audit_record', statement: 'INSERT', columns: [] },
          { table: 'delivery', statement: 'DELETE', columns: [] },
        ],
        validFromMigration: 183,
      }),
    ).toEqual({
      fires: 'AFTER DELETE on event_message',
      writesTo:
        'bot.message_count, bot.last_activity, INSERT into audit_record, DELETE from delivery',
      validFrom: 'from migration 183',
    })
  })

  it('summarizes the trigger owners with nonzero counts', () => {
    const serviceTriggers = [
      insertTrigger,
      {
        ...insertTrigger,
        name: 'hilos_cl_bot_after_update',
        event: 'UPDATE' as const,
      },
      {
        ...insertTrigger,
        name: 'hilos_cl_bot_after_delete',
        event: 'DELETE' as const,
      },
    ]
    expect(
      formatChangeLogTriggerCounts({
        ...journaled,
        triggers: [...serviceTriggers, customTrigger],
      }),
    ).toBe('Service 3 · Custom 1')
    expect(
      formatChangeLogTriggerCounts({ ...journaled, triggers: serviceTriggers }),
    ).toBe('Service 3')
    expect(
      formatChangeLogTriggerCounts({ ...untracked, triggers: [customTrigger] }),
    ).toBe('Custom 1')
    expect(formatChangeLogTriggerCounts(untracked)).toBe('—')
  })
})

describe('incoming change-log triggers', () => {
  it('lists only custom triggers from other tables that write into the overview table', () => {
    const auditUpdate: HilosChangeLogTriggerTarget = {
      table: 'audit_record',
      statement: 'UPDATE',
      columns: ['logged_at'],
    }

    expect(
      changeLogIncomingTriggers({
        ...journaled,
        triggers: [
          insertTrigger,
          { ...customTrigger, name: 'update_own_counter', table: 'bot' },
          {
            ...customTrigger,
            name: 'write_audit_record',
            writesTo: [auditUpdate],
          },
          {
            ...customTrigger,
            writesTo: [
              auditUpdate,
              { ...counterUpdate, columns: ['message_count', 'last_activity'] },
              { table: 'bot', statement: 'INSERT', columns: [] },
              { table: 'audit_record', statement: 'DELETE', columns: [] },
            ],
          },
          {
            ...customTrigger,
            name: 'delete_bot',
            table: 'queue',
            writesTo: [{ table: 'bot', statement: 'DELETE', columns: [] }],
          },
        ],
      }),
    ).toEqual([
      {
        name: 'update_counter',
        source: 'event_message',
        columns: ['message_count', 'last_activity'],
        parts: [
          { text: 'update_counter', code: true },
          { text: ' on ', code: false },
          { text: 'event_message', code: true },
          { text: ' writes ', code: false },
          { text: 'message_count', code: true },
          { text: ', ', code: false },
          { text: 'last_activity', code: true },
          { text: '; inserts rows', code: false },
        ],
      },
      {
        name: 'delete_bot',
        source: 'queue',
        columns: [],
        parts: [
          { text: 'delete_bot', code: true },
          { text: ' on ', code: false },
          { text: 'queue', code: true },
          { text: ' deletes rows', code: false },
        ],
      },
    ])
  })
})

describe('change-log trigger badges', () => {
  it('names the custom trigger with the look of a trigger-written column', () => {
    const trig = changeLogColumnModeCard('trig')
    expect(changeLogCustomTriggerBadge('update_counter')).toEqual({
      label: 'Custom trigger update_counter',
      icon: trig?.icon,
      tone: trig?.tone,
    })
  })

  it('names the trigger owner, the custom one in the trigger look', () => {
    const custom = changeLogTriggerOwnerBadge('custom')
    const service = changeLogTriggerOwnerBadge('service')
    expect(custom.label).toBe('Custom')
    expect(custom.tone).toBe(changeLogColumnModeCard('trig')?.tone)
    expect(service.label).toBe('Service')
    expect(service.tone).not.toBe(custom.tone)
  })
})

describe('change-log history changes cell', () => {
  it('draws one line per updated field', () => {
    const row = historyRow({
      changes: [
        {
          field: 'name',
          kind: 'inline',
          oldPresent: true,
          newPresent: true,
          oldValue: 'before',
          newValue: 'after',
          customTriggerName: null,
          bodyOmitted: false,
        },
        {
          field: 'note',
          kind: 'inline',
          oldPresent: true,
          newPresent: true,
          oldValue: null,
          newValue: '',
          customTriggerName: null,
          bodyOmitted: false,
        },
        {
          field: 'email',
          kind: 'fact',
          oldPresent: false,
          newPresent: false,
          oldValue: null,
          newValue: null,
          customTriggerName: null,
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
    })
    expect(formatChangeLogHistoryChanges(row)).toEqual([
      'name: before → after',
      'note: NULL → Empty string',
      'email: Personal — no value',
      'body: Value omitted',
    ])
  })

  it('names a creation as a fact', () => {
    expect(
      formatChangeLogHistoryChanges(historyRow({ mutation: 'create' })),
    ).toEqual(['Created as a fact'])
  })

  it('sends a deletion to its receipt, if there is one', () => {
    expect(
      formatChangeLogHistoryChanges(historyRow({ mutation: 'delete' })),
    ).toEqual(['Row snapshot — in the receipt'])
    expect(
      formatChangeLogHistoryChanges(
        historyRow({ mutation: 'delete', receiptId: null }),
      ),
    ).toEqual(['Row snapshot'])
  })
})

describe('typed change-log history lines', () => {
  it('keeps field order, inline sides, and recorded trigger names', () => {
    const before = 'Before\n<em>plain text</em>'
    const after = 'A long inline value '.repeat(100)
    const row = historyRow({
      changes: [
        {
          field: 'body',
          kind: 'long',
          oldPresent: true,
          newPresent: true,
          oldValue: 'a',
          newValue: 'b',
          customTriggerName: 'SetBotPrompt',
          bodyOmitted: false,
        },
        {
          field: 'name',
          kind: 'inline',
          oldPresent: true,
          newPresent: true,
          oldValue: before,
          newValue: after,
          customTriggerName: 'SetBotName',
          bodyOmitted: false,
        },
        {
          field: 'email',
          kind: 'fact',
          oldPresent: true,
          newPresent: true,
          oldValue: 'old@example.test',
          newValue: 'new@example.test',
          customTriggerName: 'SetBotEmail',
          bodyOmitted: false,
        },
      ],
    })
    const lines: readonly HilosChangeLogHistoryChangeLine[] =
      changeLogHistoryChangeLines(row)
    expect(lines).toEqual([
      {
        kind: 'long',
        field: 'body',
        text: 'long text changed',
        customTriggerName: 'SetBotPrompt',
      },
      {
        kind: 'inline',
        field: 'name',
        oldValue: { kind: 'value', text: before },
        newValue: { kind: 'value', text: after },
        customTriggerName: 'SetBotName',
      },
      {
        kind: 'fact',
        field: 'email',
        text: 'Personal — no value',
        customTriggerName: 'SetBotEmail',
      },
    ])
  })

  it.each([false, true])(
    'omits raw fact values when bodyOmitted is %s',
    (bodyOmitted) => {
      expect(
        changeLogHistoryChangeLines(
          historyRow({
            changes: [
              {
                field: 'email',
                kind: 'fact',
                oldPresent: true,
                newPresent: true,
                oldValue: 'private old value',
                newValue: 'private new value',
                customTriggerName: null,
                bodyOmitted,
              },
            ],
          }),
        ),
      ).toEqual([
        {
          kind: 'fact',
          field: 'email',
          text: 'Personal — no value',
          customTriggerName: null,
        },
      ])
    },
  )

  it.each([false, true])(
    'omits long bodies when bodyOmitted is %s',
    (bodyOmitted) => {
      expect(
        changeLogHistoryChangeLines(
          historyRow({
            changes: [
              {
                field: 'prompt',
                kind: 'long',
                oldPresent: true,
                newPresent: true,
                oldValue: 'Full old body\n<em>literal markup</em>',
                newValue: 'Full new body\nwith indentation',
                customTriggerName: null,
                bodyOmitted,
              },
            ],
          }),
        ),
      ).toEqual([
        {
          kind: 'long',
          field: 'prompt',
          text: 'long text changed',
          customTriggerName: null,
        },
      ])
    },
  )

  it.each([
    { present: false, value: 'ignored', kind: 'absent', text: 'Absent' },
    { present: true, value: null, kind: 'null', text: 'NULL' },
    { present: true, value: '', kind: 'empty', text: 'Empty string' },
    {
      present: true,
      value: 'not shown',
      bodyOmitted: true,
      kind: 'omitted',
      text: 'Value omitted',
    },
    {
      present: false,
      value: null,
      bodyOmitted: true,
      kind: 'absent',
      text: 'Absent',
    },
  ])(
    'distinguishes inline sides: $kind, present=$present, bodyOmitted=$bodyOmitted',
    ({ present, value, bodyOmitted = false, kind, text }) => {
      expect(
        changeLogHistoryChangeLines(
          historyRow({
            changes: [
              {
                field: 'note',
                kind: 'inline',
                oldPresent: present,
                newPresent: present,
                oldValue: value,
                newValue: value,
                customTriggerName: null,
                bodyOmitted,
              },
            ],
          }),
        ),
      ).toEqual([
        {
          kind: 'inline',
          field: 'note',
          oldValue: { kind, text },
          newValue: { kind, text },
          customTriggerName: null,
        },
      ])
    },
  )

  it.each([
    { mutation: 'create', receiptId: 7, text: 'Created as a fact' },
    { mutation: 'create', receiptId: null, text: 'Created as a fact' },
    { mutation: 'delete', receiptId: 7, text: 'Row snapshot — in the receipt' },
    { mutation: 'delete', receiptId: null, text: 'Row snapshot' },
  ] as const)(
    'summarizes $mutation with receipt $receiptId as a message',
    ({ mutation, receiptId, text }) => {
      expect(
        changeLogHistoryChangeLines(
          historyRow({
            mutation,
            receiptId,
            changes: [
              {
                field: 'name',
                kind: 'inline',
                oldPresent: true,
                newPresent: true,
                oldValue: 'snapshot stays in the receipt',
                newValue: 'creation values stay in the record',
                customTriggerName: null,
                bodyOmitted: false,
              },
            ],
          }),
        ),
      ).toEqual([{ kind: 'message', text }])
    },
  )

  it('has no lines for an update without changed fields', () => {
    expect(changeLogHistoryChangeLines(historyRow({}))).toEqual([])
  })
})
