import { type HilosActionRun } from '../../conflict/rowEditSession.js'
import { type ReadonlySignal } from '../../state/signal.js'
import { createHilosChangeLogBatchConfirmation } from './hilosChangeLogBatchConfirmation.js'
import {
  formatChangeLogBatchMonth,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogBatchesTable,
} from './hilosChangeLogBatches.js'
import { type HilosChangeLogReceiptContext } from './hilosChangeLogReceipt.js'

/** Tracked Archive page action that sends a returned batch back to the archive. */
export const HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION =
  'hilos_change_log_batch_send_back'

/** Words shared by the send-back confirmation and its opener. */
export const HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY = {
  open: 'Send back',
  title: (month: string) => `Send ${month} back to the archive`,
  body: 'The batch stays in the database at your word. Send it back and the nightly transfer moves it by the retention rule — it then disappears from the feed and table history again.',
  note: 'In the archive it stays whole: you can return it at any time.',
  cancel: 'Keep in the database',
  confirm: 'Send back',
  refusalTitle: "Couldn't send the month back",
  gone: 'This month can no longer be sent back.',
} as const

/** The receipt month and its label when the confirmation opens. */
export interface HilosChangeLogBatchSendBackTarget {
  readonly month: string
  readonly label: string
}

/** A send-back confirmation bound to the Archive page and one focused batch. */
export interface HilosChangeLogBatchSendBack {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<HilosChangeLogBatchSendBackTarget | null>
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

function canSendBackBatch(row: HilosChangeLogBatchesRow): boolean {
  return row.state === 'returned' && row.canSendBack
}

/** Follow a returned batch in focus and wait for the tracked acknowledgment. */
export function createHilosChangeLogBatchSendBack(
  context: HilosChangeLogReceiptContext,
  batches: HilosChangeLogBatchesTable,
): HilosChangeLogBatchSendBack {
  return createHilosChangeLogBatchConfirmation(context, batches, {
    action: HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION,
    gone: HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY.gone,
    isEligible: canSendBackBatch,
    projectTarget: (row) => ({
      month: row.month,
      label: formatChangeLogBatchMonth(row),
    }),
  })
}
