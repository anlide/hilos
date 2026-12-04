import { formatBytes } from '../../format/bytes.js'
import { formatCalendarMonth } from '../../format/moment.js'
import { formatNumber } from '../../format/number.js'
import { HilosPages } from '../../routing/hilosPages.js'
import {
  readBoolean,
  readNumber,
  readNumberOrNull,
  readString,
  readStringOrNull,
} from '../../state/fieldReaders.js'
import { type TableRow } from '../../state/TableRowsStore.js'
import { bindTableViewport } from '../../subscription/bindTableViewport.js'
import { type HilosTableColumnOf } from '../../table/hilosTableColumn.js'
import { type HilosTableEmpty } from '../../table/tableFrame.js'
import { TableViewportController } from '../../table/TableViewportController.js'
import { type HilosChangeLogContext } from './hilosChangeLog.js'

const CHANGE_LOG_BATCHES_TABLE = 'hilosChangeLogBatches'
const CHANGE_LOG_BATCHES_SLOT = 'batch'

/** Row payload key of the receipt month. */
export const CHANGE_LOG_BATCH_MONTH_FIELD = 'month'
/** Row payload key of the transfer state. */
export const CHANGE_LOG_BATCH_STATE_FIELD = 'state'
/** Row payload key of the number of records in the batch. */
export const CHANGE_LOG_BATCH_ENTRIES_FIELD = 'entries'
/** Row payload key of the batch's weight in the database. */
export const CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD = 'databaseBytes'
/** Row payload key of the measured archive file size. */
export const CHANGE_LOG_BATCH_FILE_BYTES_FIELD = 'fileBytes'
/** Row payload key of the flag that keeps the nightly transfer from moving this batch. */
const CHANGE_LOG_BATCH_PROTECTED_FROM_NIGHT_FIELD = 'protectedFromNight'
/** Row payload key of whether this batch can be returned. */
const CHANGE_LOG_BATCH_CAN_RETURN_FIELD = 'canReturn'
/** Row payload key of whether this batch can be sent back to the archive. */
const CHANGE_LOG_BATCH_CAN_SEND_BACK_FIELD = 'canSendBack'
/** Row payload key of the server's words for the last return refusal. */
export const CHANGE_LOG_BATCH_RETURN_REFUSAL_FIELD = 'returnRefusal'

/** Known states of an archive batch. */
export type HilosChangeLogBatchState =
  'transferring' | 'archived' | 'returning' | 'returned'

/** The archive batch record with its viewport row key. */
export interface HilosChangeLogBatchesRow {
  readonly rowKey: string
  readonly month: string
  readonly state: string
  readonly entries: number
  readonly databaseBytes: number
  readonly fileBytes: number | null
  readonly protectedFromNight: boolean
  readonly canReturn: boolean
  readonly canSendBack: boolean
  readonly returnRefusal: string | null
}

/** Resolve the inline batch slot and its envelope key. */
export function resolveHilosChangeLogBatchesRow(
  row: TableRow,
): HilosChangeLogBatchesRow {
  const raw = row.slots[CHANGE_LOG_BATCHES_SLOT]
  const slot =
    typeof raw === 'object' && raw !== null && !Array.isArray(raw)
      ? (raw as Record<string, unknown>)
      : {}
  return {
    rowKey: String(row.rowKey),
    month: readString(slot, CHANGE_LOG_BATCH_MONTH_FIELD),
    state: readString(slot, CHANGE_LOG_BATCH_STATE_FIELD),
    entries: readNumber(slot, CHANGE_LOG_BATCH_ENTRIES_FIELD),
    databaseBytes: readNumber(slot, CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD),
    fileBytes: readNumberOrNull(slot, CHANGE_LOG_BATCH_FILE_BYTES_FIELD),
    protectedFromNight: readBoolean(
      slot,
      CHANGE_LOG_BATCH_PROTECTED_FROM_NIGHT_FIELD,
    ),
    canReturn: readBoolean(slot, CHANGE_LOG_BATCH_CAN_RETURN_FIELD),
    canSendBack: readBoolean(slot, CHANGE_LOG_BATCH_CAN_SEND_BACK_FIELD),
    returnRefusal: readStringOrNull(
      slot,
      CHANGE_LOG_BATCH_RETURN_REFUSAL_FIELD,
    ),
  }
}

interface ChangeLogBatchBadge {
  label: string
  tone: 'info' | 'secondary' | 'success'
  icon: string
}

/** The visible status text, tone and icon for each transfer state. */
export const CHANGE_LOG_BATCH_STATES: Readonly<
  Record<HilosChangeLogBatchState, ChangeLogBatchBadge>
> = {
  transferring: {
    label: 'Moving to the archive',
    tone: 'info',
    icon: 'bi-truck',
  },
  archived: { label: 'In the archive', tone: 'secondary', icon: 'bi-archive' },
  returning: {
    label: 'Returning to the database',
    tone: 'info',
    icon: 'bi-arrow-return-left',
  },
  returned: {
    label: 'Returned to the database',
    tone: 'success',
    icon: 'bi-database-check',
  },
}

/** Present an unknown state with its original label and a neutral badge. */
export function changeLogBatchState(state: string): ChangeLogBatchBadge {
  return Object.hasOwn(CHANGE_LOG_BATCH_STATES, state)
    ? CHANGE_LOG_BATCH_STATES[state as HilosChangeLogBatchState]
    : { label: state, tone: 'secondary', icon: 'bi-question-circle' }
}

/** Write the receipt month as a calendar label. */
export function formatChangeLogBatchMonth(
  row: HilosChangeLogBatchesRow,
): string {
  return formatCalendarMonth(row.month) ?? row.month
}

/** Write the record count in the reader's compact number format. */
export function formatChangeLogBatchEntries(
  row: HilosChangeLogBatchesRow,
): string {
  return formatNumber(row.entries, { compact: true })
}

/** Write the database weight in readable byte units. */
export function formatChangeLogBatchWeight(
  row: HilosChangeLogBatchesRow,
): string {
  return formatBytes(row.databaseBytes)
}

/** Write the measured file size when it is available. */
export function formatChangeLogBatchFileSize(
  row: HilosChangeLogBatchesRow,
): string {
  return row.fileBytes === null ? '—' : formatBytes(row.fileBytes)
}

/** Explain what happens to batches returned to the database. */
export const CHANGE_LOG_ARCHIVE_NOTE =
  'A returned batch stays in the database until you send it back: the nightly transfer leaves it alone.'
/** Action cell copy while the batch is moving. */
export const CHANGE_LOG_BATCH_WAIT = 'Wait until the transfer finishes'
/** Status detail for a returned batch released to the nightly transfer. */
export const CHANGE_LOG_BATCH_SENT_BACK =
  'Sent back — the nightly transfer moves it by the retention rule'

/** Whether the returned batch has been released to the nightly transfer. */
export function isChangeLogBatchSentBack(
  row: HilosChangeLogBatchesRow,
): boolean {
  return row.state === 'returned' && !row.protectedFromNight
}

/** Copy shown when the archive has no batches. */
export const CHANGE_LOG_ARCHIVE_EMPTY: HilosTableEmpty = {
  title: 'Archive is empty',
  hint: 'A month moved out of the database appears here as one batch.',
}
/** Viewport filter key for returned batches. */
export const CHANGE_LOG_ARCHIVE_RETURNED_FILTER = 'returned'

/** Browser controller and mount lifecycle of the archive batch list. */
export interface HilosChangeLogBatchesTable {
  readonly controller: TableViewportController<HilosChangeLogBatchesRow>
  start(): void
  dispose(): void
}

/** Build the viewport over the Archive page's server window. */
export function createHilosChangeLogBatchesTable(
  context: HilosChangeLogContext,
): HilosChangeLogBatchesTable {
  const columns: HilosTableColumnOf<HilosChangeLogBatchesRow>[] = [
    {
      key: CHANGE_LOG_BATCH_MONTH_FIELD,
      label: 'Month',
      sortable: true,
      card: 'title',
    },
    {
      key: CHANGE_LOG_BATCH_ENTRIES_FIELD,
      label: 'Records',
      sortable: true,
      headerClass: 'text-end',
      cellClass: 'text-end',
      card: 'field',
    },
    {
      key: CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD,
      label: 'Weight',
      sortable: true,
      headerClass: 'text-end',
      cellClass: 'text-end',
      card: 'field',
    },
    {
      key: CHANGE_LOG_BATCH_FILE_BYTES_FIELD,
      label: 'File size',
      sortable: true,
      headerClass: 'text-end',
      cellClass: 'text-end',
      card: 'field',
    },
    {
      key: CHANGE_LOG_BATCH_STATE_FIELD,
      label: 'Where',
      card: 'badge',
      reads: [
        CHANGE_LOG_BATCH_RETURN_REFUSAL_FIELD,
        CHANGE_LOG_BATCH_PROTECTED_FROM_NIGHT_FIELD,
      ],
    },
    {
      key: 'actions',
      label: '',
      reads: [
        CHANGE_LOG_BATCH_MONTH_FIELD,
        CHANGE_LOG_BATCH_STATE_FIELD,
        CHANGE_LOG_BATCH_CAN_RETURN_FIELD,
        CHANGE_LOG_BATCH_CAN_SEND_BACK_FIELD,
      ],
    },
  ]
  const address = {
    page: HilosPages.CHANGE_LOG_ARCHIVE,
    tableKey: CHANGE_LOG_BATCHES_TABLE,
  }
  const controller = new TableViewportController<HilosChangeLogBatchesRow>({
    resolve: resolveHilosChangeLogBatchesRow,
    sendViewport: (descriptor) =>
      context.connection.sendTableViewport(
        address.page,
        address.tableKey,
        descriptor,
      ),
    sendRendered: (rendered) =>
      context.connection.sendTableRendered(
        address.page,
        address.tableKey,
        rendered,
      ),
    sendFocus: (rowKey) =>
      context.connection.sendTableRowFocus(
        address.page,
        address.tableKey,
        rowKey,
      ),
    frame: {
      columns,
      search: { placeholder: 'Month, e.g. 2025-09' },
      filters: [
        {
          kind: 'toggle',
          key: CHANGE_LOG_ARCHIVE_RETURNED_FILTER,
          label: 'Only returned',
          on: true,
        },
      ],
      empty: CHANGE_LOG_ARCHIVE_EMPTY,
    },
  })
  const teardown: Array<() => void> = []
  return {
    controller,
    start() {
      teardown.push(
        bindTableViewport(
          context.connection,
          context.scopes,
          address,
          controller,
        ),
      )
    },
    dispose() {
      for (const off of teardown.splice(0)) off()
    },
  }
}
