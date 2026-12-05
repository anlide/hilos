import { type HilosActionRun } from '../../conflict/rowEditSession.js'
import { type ReadonlySignal } from '../../state/signal.js'
import { createHilosChangeLogBatchConfirmation } from './hilosChangeLogBatchConfirmation.js'
import {
  formatChangeLogBatchEntries,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogBatchesTable,
} from './hilosChangeLogBatches.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

/** Tracked Archive page action that starts a batch return. */
export const HILOS_CHANGE_LOG_BATCH_RETURN_ACTION =
  'hilos_change_log_batch_return'

/** Words shared by the batch return window and its opener. */
export const HILOS_CHANGE_LOG_BATCH_RETURN_COPY = {
  open: 'Return to the database',
  title: (month: string) => `Return ${month} to the database`,
  body: (records: string, weight: string) =>
    `The batch goes back to the journal database — ${records} records, ${weight} — and appears again in the feed and in table history.`,
  alert:
    'The nightly transfer leaves it alone until you send it back yourself: otherwise the retention rule would move it out the same night.',
  note: 'The return runs in the background. While it runs, the batch row says “Returning to the database” and has no buttons.',
  cancel: 'Cancel',
  confirm: 'Return to the database',
  refusalTitle: "Couldn't return the month",
  gone: 'This month is no longer in the archive.',
} as const

/** The month and formatted figures shown when the confirmation opens. */
export interface HilosChangeLogBatchReturnTarget {
  readonly month: string
  readonly label: string
  readonly records: string
  readonly weight: string
}

/** A return confirmation bound to the Archive page and one focused batch. */
export interface HilosChangeLogBatchReturn {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosChangeLogBatchReturnTarget | null>
  readonly saving: ReadonlySignal<boolean>
  /** Whether the batch is eligible, independent of a request in flight. */
  readonly submitAvailable: ReadonlySignal<boolean>
  /** Whether the confirmation can send now. */
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<{ kind: 'deleted'; text: string } | null>
  start(): void
  open(month: string): void
  submit(run: HilosActionRun): Promise<void>
  close(): void
  dispose(): void
}

function canReturnBatch(row: HilosChangeLogBatchesRow): boolean {
  return row.state === 'archived' && row.canReturn
}

/** Follow a batch in focus and wait for the archived month's tracked acknowledgement. */
export function createHilosChangeLogBatchReturn(
  context: HilosChangeLogReceiptContext,
  batches: HilosChangeLogBatchesTable,
): HilosChangeLogBatchReturn {
  return createHilosChangeLogBatchConfirmation(context, batches, {
    action: HILOS_CHANGE_LOG_BATCH_RETURN_ACTION,
    gone: HILOS_CHANGE_LOG_BATCH_RETURN_COPY.gone,
    isEligible: canReturnBatch,
    projectTarget: (row) => ({
      month: row.month,
      label: formatChangeLogBatchMonth(row),
      records: formatChangeLogBatchEntries(row),
      weight: formatChangeLogBatchWeight(row),
    }),
  })
}
