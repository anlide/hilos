import { z } from 'zod'

import { type HilosChangeLogHistoryRow } from './hilosChangeLogHistory.js'
import {
  CHANGE_LOG_RECEIPT_COPY,
  changeLogFieldValue,
  type HilosChangeLogValueSide,
} from './hilosChangeLogReceipt.js'
import {
  CHANGE_LOG_COLUMN_MODES,
  CHANGE_LOG_TRIG_MODE_CARD,
  changeLogColumnModeSchema,
} from './hilosChangeLogTablePolicies.js'
import {
  formatChangeLogCounts,
  type HilosChangeLogColumnCounts,
} from './hilosChangeLogTables.js'

/** Page-data section containing one table's declaration and journal triggers. */
export const CHANGE_LOG_TABLE_SECTION = 'changeLogTable'
/** Route parameter carrying the live table name. */
export const CHANGE_LOG_TABLE_ROUTE_PARAM = 'tableId'
/** Optional route parameter narrowing the history to one record. */
export const CHANGE_LOG_RECORD_ROUTE_PARAM = 'record'

const triggerEventSchema = z.enum(['INSERT', 'UPDATE', 'DELETE'])

/** Targets declared by one trigger, in header order by statement kind. */
export const changeLogTriggerTargetsSchema = z.array(
  z.object({
    table: z.string().min(1),
    statement: triggerEventSchema,
    columns: z.array(z.string().min(1)),
  }),
)

/** One live table's journal declaration, columns, and triggers. */
export const changeLogTableSchema = z.object({
  name: z.string().min(1),
  owner: z.enum(['framework', 'project']),
  journaled: z.boolean(),
  changesLast24h: z.number().int().nullable(),
  lastChangeAt: z.string().nullable(),
  columns: z.array(
    z.object({
      name: z.string().min(1),
      sqlType: z.string().min(1),
      mode: changeLogColumnModeSchema.nullable(),
      storage: z.enum(['inline', 'long', 'fact', 'ignored']).nullable(),
      noiseReason: z.string().nullable(),
    }),
  ),
  triggers: z.array(
    z.object({
      name: z.string().min(1),
      owner: z.enum(['service', 'custom']),
      timing: z.enum(['BEFORE', 'AFTER']),
      event: triggerEventSchema,
      table: z.string().min(1),
      writesTo: changeLogTriggerTargetsSchema,
      validFromMigration: z.number().int(),
    }),
  ),
})

/** Validated declaration of one live table. */
export type HilosChangeLogTableDetail = z.infer<typeof changeLogTableSchema>
/** One column of the table in live-schema order. */
export type HilosChangeLogTableColumn =
  HilosChangeLogTableDetail['columns'][number]
/** One service or custom trigger in a table's snapshot. */
export type HilosChangeLogTableTrigger =
  HilosChangeLogTableDetail['triggers'][number]
/** One write destination declared by a custom trigger. */
export type HilosChangeLogTriggerTarget =
  HilosChangeLogTableTrigger['writesTo'][number]

/**
 * Writes to the overview table by a custom trigger on another table, with the
 * sentence that names them in parts.
 */
export interface HilosChangeLogIncomingTrigger {
  readonly name: string
  readonly source: string
  readonly columns: readonly string[]
  readonly parts: readonly ChangeLogTextPart[]
}

/** A piece of a sentence; `code` marks a name drawn as code. */
type ChangeLogTextPart = { readonly text: string; readonly code: boolean }

/** Texts of one trigger's row, without its body. */
export interface HilosChangeLogTriggerText {
  readonly fires: string
  readonly writesTo: string
  readonly validFrom: string
}

/** Words of the Tracked table page. */
export const CHANGE_LOG_TABLE_COPY = {
  journaled: 'Journaled',
  untracked:
    "The entity has no journal label — this table's history is not written.",
  untrackedTriggers: "The project's triggers on it are shown all the same.",
  columns: 'Columns',
  column: 'Column',
  storedAs: 'Stored as',
  inJournal: 'In the journal',
  noisyNote: 'An update touching only noisy columns is not journaled.',
  triggersLead:
    "Service triggers are built by the generator from the entity's journal label, three per table; they only write the journal and never change the table's data. Custom triggers are the project's own logic and are not part of the journal: the journal only knows of them to reread the rows they touch and to show their interface here.",
  trigger: 'Trigger',
  owner: 'Owner',
  service: 'Service',
  custom: 'Custom',
  fires: 'Fires',
  writesTo: 'Writes to',
  validFrom: 'In effect',
  triggersFootnote:
    'A trigger is shown by its interface, without its body. Each trigger, service or custom, has its own file with the latest version; the generator lays out the service ones. After the migrations a node recreates every trigger from its file, so a database copy carries none. A trigger in the database without a file stops the node from starting.',
  customWritersTitle: 'A custom project trigger writes into this table',
  customWritersRule:
    'So the table must stay under the journal, a column a custom trigger writes cannot be excluded from it, and the code only reads it.',
  customWritersDelivery:
    "After each write the application makes to the trigger's table, the framework finds the rows it touched here by that write's receipt and hands them to this table's owner, which rereads them so every screen learns of the change.",
  onlyRecord: 'Only record',
  showAllRecords: 'Show all records',
  historyNote:
    'A record number narrows the history to that record. A receipt shows the whole action, including what it changed in other tables.',
  incomingOn: 'on',
  incomingWrites: 'writes',
  incomingInserts: 'inserts rows',
  incomingDeletes: 'deletes rows',
  receipt: 'Receipt',
  noReceipt: 'no receipt',
  pastApplication: 'change past the application',
} as const

/**
 * Validate the page-data section without changing declared names or modes.
 *
 * @param raw Untrusted page-data section.
 */
export function readHilosChangeLogTable(
  raw: unknown,
): HilosChangeLogTableDetail | null {
  const parsed = changeLogTableSchema.safeParse(raw)
  return parsed.success ? parsed.data : null
}

/**
 * Find the earliest migration among the table's service triggers.
 *
 * @param detail Validated table declaration.
 */
export function changeLogTableJournalSince(
  detail: HilosChangeLogTableDetail,
): number | null {
  let since: number | null = null
  for (const trigger of detail.triggers) {
    if (
      trigger.owner === 'service' &&
      (since === null || trigger.validFromMigration < since)
    ) {
      since = trigger.validFromMigration
    }
  }
  return since
}

/**
 * Count declared journal modes, excluding record keys and untracked columns.
 *
 * @param detail Validated table declaration.
 */
export function changeLogTableColumnCounts(
  detail: HilosChangeLogTableDetail,
): HilosChangeLogColumnCounts {
  const counts = {
    value: 0,
    personal: 0,
    binary: 0,
    secret: 0,
    noise: 0,
    trig: 0,
  }
  for (const { mode } of detail.columns) {
    if (mode !== null && mode !== 'record_key') counts[mode]++
  }
  return counts
}

/**
 * Put a record key into its route segment; the router encodes it once more.
 *
 * @param key Unmasked record key parts in primary-key order.
 */
export function changeLogRecordRouteParam(
  key: readonly (number | string)[],
): string {
  return key.map((part) => encodeURIComponent(String(part))).join(',')
}

/**
 * Split the record segment back into key parts; a part that cannot be decoded
 * travels as it is, and the server judges it.
 *
 * @param raw Route parameter as the router decoded it, if present.
 */
export function readChangeLogRecordRouteParam(
  raw: string | undefined,
): string[] | null {
  if (raw === undefined || raw === '') return null
  return raw.split(',').map((part) => {
    try {
      return decodeURIComponent(part)
    } catch {
      return part
    }
  })
}

/**
 * Name a column's storage from its storage and SQL type.
 *
 * @param column Column of the table section.
 */
export function formatChangeLogColumnStorage(
  column: HilosChangeLogTableColumn,
): string {
  if (
    (column.mode !== 'value' && column.mode !== 'trig') ||
    column.storage === 'fact'
  ) {
    return '—'
  }
  if (column.storage === 'long') return 'Long text'
  switch (column.sqlType) {
    // The framework and the demos declare TINYINT only as TINYINT(1) flags,
    // and the reader hands the type over without its length.
    case 'tinyint':
      return 'Yes / no'
    case 'smallint':
    case 'mediumint':
    case 'int':
    case 'bigint':
    case 'decimal':
    case 'float':
    case 'double':
      return 'Number'
    case 'char':
    case 'varchar':
      return 'String'
    case 'date':
      return 'Date'
    case 'datetime':
    case 'timestamp':
      return 'Date and time'
    case 'time':
      return 'Time'
    case 'year':
      return 'Year'
    case 'enum':
    case 'set':
      return 'Choice'
    default:
      return column.sqlType
  }
}

/**
 * Find the reference card of a column's journal mode.
 *
 * @param mode Declared mode, or null for an untracked table.
 */
export function changeLogColumnModeCard(
  mode: HilosChangeLogTableColumn['mode'],
): (typeof CHANGE_LOG_COLUMN_MODES)[number] | null {
  if (mode === null) return null
  return CHANGE_LOG_COLUMN_MODES.find(({ key }) => key === mode) ?? null
}

/**
 * Describe a service or custom trigger by its interface.
 *
 * @param trigger Trigger of the table section.
 */
export function formatChangeLogTrigger(
  trigger: HilosChangeLogTableTrigger,
): HilosChangeLogTriggerText {
  const writesTo =
    trigger.owner === 'service'
      ? 'Journal'
      : trigger.writesTo
          .flatMap(({ table, statement, columns }) => {
            switch (statement) {
              case 'UPDATE':
                return columns.map((column) => `${table}.${column}`)
              case 'INSERT':
                return [`INSERT into ${table}`]
              case 'DELETE':
                return [`DELETE from ${table}`]
            }
          })
          .join(', ')

  const timing = trigger.owner === 'service' ? 'AFTER' : trigger.timing
  return {
    fires: `${timing} ${trigger.event} on ${trigger.table}`,
    writesTo,
    validFrom: `from migration ${String(trigger.validFromMigration).padStart(3, '0')}`,
  }
}

/**
 * Summarize the owners with triggers in the table snapshot.
 *
 * @param detail Validated table declaration.
 */
export function formatChangeLogTriggerCounts(
  detail: HilosChangeLogTableDetail,
): string {
  const counts = { service: 0, custom: 0 }
  for (const { owner } of detail.triggers) counts[owner]++
  return formatChangeLogCounts([
    [CHANGE_LOG_TABLE_COPY.service, counts.service],
    [CHANGE_LOG_TABLE_COPY.custom, counts.custom],
  ])
}

/**
 * Append a part, joining plain text to the plain text before it.
 *
 * @param parts Sentence built so far.
 * @param part Next part.
 */
function pushChangeLogTextPart(
  parts: ChangeLogTextPart[],
  part: ChangeLogTextPart,
): void {
  const last = parts.at(-1)
  if (last === undefined || last.code || part.code) {
    parts.push(part)
  } else {
    parts[parts.length - 1] = { text: last.text + part.text, code: false }
  }
}

/**
 * List custom triggers on other tables that write to this table in snapshot
 * order, preserving the declared order of the updated columns.
 *
 * @param detail Validated table declaration.
 */
export function changeLogIncomingTriggers(
  detail: HilosChangeLogTableDetail,
): readonly HilosChangeLogIncomingTrigger[] {
  const incoming: HilosChangeLogIncomingTrigger[] = []
  for (const trigger of detail.triggers) {
    if (trigger.owner !== 'custom' || trigger.table === detail.name) continue

    const targets = trigger.writesTo.filter(
      ({ table }) => table === detail.name,
    )
    if (targets.length === 0) continue

    const columns = targets.flatMap(({ statement, columns }) =>
      statement === 'UPDATE' ? columns : [],
    )
    const clauses: ChangeLogTextPart[][] = []
    if (columns.length > 0) {
      clauses.push([
        { text: `${CHANGE_LOG_TABLE_COPY.incomingWrites} `, code: false },
        ...columns.flatMap((column, index) => [
          ...(index === 0 ? [] : [{ text: ', ', code: false }]),
          { text: column, code: true },
        ]),
      ])
    }
    if (targets.some(({ statement }) => statement === 'INSERT')) {
      clauses.push([
        { text: CHANGE_LOG_TABLE_COPY.incomingInserts, code: false },
      ])
    }
    if (targets.some(({ statement }) => statement === 'DELETE')) {
      clauses.push([
        { text: CHANGE_LOG_TABLE_COPY.incomingDeletes, code: false },
      ])
    }

    const parts: ChangeLogTextPart[] = [
      { text: trigger.name, code: true },
      { text: ` ${CHANGE_LOG_TABLE_COPY.incomingOn} `, code: false },
      { text: trigger.table, code: true },
    ]
    clauses.forEach((clause, index) => {
      pushChangeLogTextPart(parts, {
        text: index === 0 ? ' ' : '; ',
        code: false,
      })
      for (const part of clause) pushChangeLogTextPart(parts, part)
    })
    incoming.push({ name: trigger.name, source: trigger.table, columns, parts })
  }
  return incoming
}

/**
 * Describe the badge naming the custom trigger that wrote a field.
 *
 * @param name Custom trigger name.
 */
export function changeLogCustomTriggerBadge(name: string): {
  readonly label: string
  readonly icon: string
  readonly tone: string
} {
  return {
    label: `${CHANGE_LOG_RECEIPT_COPY.customTrigger} ${name}`,
    icon: CHANGE_LOG_TRIG_MODE_CARD.icon,
    tone: CHANGE_LOG_TRIG_MODE_CARD.tone,
  }
}

/**
 * Describe the badge naming who owns a trigger.
 *
 * @param owner Trigger owner.
 */
export function changeLogTriggerOwnerBadge(
  owner: HilosChangeLogTableTrigger['owner'],
): { readonly label: string; readonly tone: string } {
  return owner === 'custom'
    ? {
        label: CHANGE_LOG_TABLE_COPY.custom,
        tone: CHANGE_LOG_TRIG_MODE_CARD.tone,
      }
    : {
        label: CHANGE_LOG_TABLE_COPY.service,
        tone: 'bg-body-secondary text-body border',
      }
}

/**
 * Draw the changes cell of a history row; a side without a value to show is
 * named once.
 *
 * @param row Resolved history row.
 */
export function formatChangeLogHistoryChanges(
  row: HilosChangeLogHistoryRow,
): string[] {
  switch (row.mutation) {
    case 'create':
      return ['Created as a fact']
    case 'delete':
      return [
        row.receiptId === null
          ? 'Row snapshot'
          : 'Row snapshot — in the receipt',
      ]
    case 'update':
      return row.changes.map((change) => {
        const before = changeLogFieldValue(change, 'old')
        const after = changeLogFieldValue(change, 'new')
        return before.kind === after.kind &&
          (before.kind === 'fact' || before.kind === 'omitted')
          ? `${change.field}: ${before.text}`
          : `${change.field}: ${before.text} → ${after.text}`
      })
  }
}

/** One history line; only inline fields carry value sides. */
export type HilosChangeLogHistoryChangeLine =
  | { readonly kind: 'message'; readonly text: string }
  | {
      readonly kind: 'inline'
      readonly field: string
      readonly oldValue: HilosChangeLogValueSide
      readonly newValue: HilosChangeLogValueSide
      readonly customTriggerName: string | null
    }
  | {
      readonly kind: 'fact'
      readonly field: string
      readonly text: string
      readonly customTriggerName: string | null
    }
  | {
      readonly kind: 'long'
      readonly field: string
      readonly text: string
      readonly customTriggerName: string | null
    }

/**
 * Project history changes in field order, keeping personal values and long
 * bodies out of the history cell.
 *
 * @param row Resolved history row.
 */
export function changeLogHistoryChangeLines(
  row: HilosChangeLogHistoryRow,
): readonly HilosChangeLogHistoryChangeLine[] {
  if (row.mutation !== 'update') {
    return formatChangeLogHistoryChanges(row).map((text) => ({
      kind: 'message',
      text,
    }))
  }
  return row.changes.map((change) => {
    switch (change.kind) {
      case 'inline':
        return {
          kind: 'inline',
          field: change.field,
          oldValue: changeLogFieldValue(change, 'old'),
          newValue: changeLogFieldValue(change, 'new'),
          customTriggerName: change.customTriggerName,
        }
      case 'fact':
        return {
          kind: 'fact',
          field: change.field,
          text: CHANGE_LOG_RECEIPT_COPY.personal,
          customTriggerName: change.customTriggerName,
        }
      case 'long':
        return {
          kind: 'long',
          field: change.field,
          text: CHANGE_LOG_RECEIPT_COPY.longChanged,
          customTriggerName: change.customTriggerName,
        }
    }
  })
}
