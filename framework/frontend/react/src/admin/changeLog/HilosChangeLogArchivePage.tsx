import { useEffect, useMemo } from 'react'
import {
  CHANGE_LOG_ARCHIVE_NOTE,
  CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD,
  CHANGE_LOG_BATCH_ENTRIES_FIELD,
  CHANGE_LOG_BATCH_FILE_BYTES_FIELD,
  CHANGE_LOG_BATCH_MONTH_FIELD,
  CHANGE_LOG_BATCH_SENT_BACK,
  CHANGE_LOG_BATCH_STATE_FIELD,
  CHANGE_LOG_BATCH_WAIT,
  HILOS_CHANGE_LOG_BATCH_RETURN_COPY,
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY,
  changeLogBatchState,
  createHilosChangeLogBatchReturn,
  createHilosChangeLogBatchSendBack,
  createHilosChangeLogBatchesTable,
  formatChangeLogBatchEntries,
  formatChangeLogBatchFileSize,
  formatChangeLogBatchMonth,
  formatChangeLogBatchWeight,
  isChangeLogBatchSentBack,
  type HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'
import {
  HILOS_TABLE_ACTIONS_KEY,
  HilosPages,
  hilosReaderDisplay,
} from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosViewportTable } from '../../HilosViewportTable.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import { HilosChangeLogBatchReturnModal } from './HilosChangeLogBatchReturnModal.js'
import { HilosChangeLogBatchSendBackModal } from './HilosChangeLogBatchSendBackModal.js'

/** Props for {@link HilosChangeLogArchivePage}. */
export interface HilosChangeLogArchivePageProps {
  /** The project's connection, page scope, and tracked actions. */
  context: HilosChangeLogReceiptContext
}

/**
 * The archive batch viewport and its Return and Send back confirmations.
 *
 * @param props The project context.
 */
export function HilosChangeLogArchivePage({
  context,
}: HilosChangeLogArchivePageProps) {
  useSignal(hilosReaderDisplay)
  const { batches, batchReturn, sendBack } = useMemo(() => {
    const batches = createHilosChangeLogBatchesTable(context)
    return {
      batches,
      batchReturn: createHilosChangeLogBatchReturn(context, batches),
      sendBack: createHilosChangeLogBatchSendBack(context, batches),
    }
  }, [context])

  useEffect(() => {
    batches.start()
    batchReturn.start()
    sendBack.start()
    return () => {
      batchReturn.dispose()
      sendBack.dispose()
      batches.dispose()
    }
  }, [batches, batchReturn, sendBack])

  return (
    <HilosAdminPage
      page={HilosPages.CHANGE_LOG_ARCHIVE}
      headKind="section"
      tabsLabel="Change Log pages"
    >
      <HilosViewportTable
        controller={batches.controller}
        cells={{
          [CHANGE_LOG_BATCH_MONTH_FIELD]: formatChangeLogBatchMonth,
          [CHANGE_LOG_BATCH_ENTRIES_FIELD]: formatChangeLogBatchEntries,
          [CHANGE_LOG_BATCH_DATABASE_BYTES_FIELD]: formatChangeLogBatchWeight,
          [CHANGE_LOG_BATCH_FILE_BYTES_FIELD]: formatChangeLogBatchFileSize,
          [CHANGE_LOG_BATCH_STATE_FIELD]: (row) => {
            const { tone, icon, label } = changeLogBatchState(row.state)
            return (
              <>
                <span
                  className={`badge border bg-${tone}-subtle text-${tone}-emphasis border-${tone}-subtle`}
                >
                  <i className={`bi me-1 ${icon}`} aria-hidden="true" />
                  {label}
                </span>
                {row.returnRefusal !== null ? (
                  <span
                    className="d-block small text-danger-emphasis text-wrap text-break"
                    data-id={`hilos-change-log-batch-refusal-${row.month}`}
                  >
                    {row.returnRefusal}
                  </span>
                ) : (
                  isChangeLogBatchSentBack(row) && (
                    <span
                      className="d-block small text-body-secondary text-wrap text-break"
                      data-id={`hilos-change-log-batch-sent-back-${row.month}`}
                    >
                      {CHANGE_LOG_BATCH_SENT_BACK}
                    </span>
                  )
                )}
              </>
            )
          },
          [HILOS_TABLE_ACTIONS_KEY]: (row) => {
            if (row.state === 'archived' && row.canReturn) {
              return (
                <LoadingButton
                  className="btn-sm btn-outline-primary text-wrap"
                  aria-haspopup="dialog"
                  opensWindow
                  data-id={`hilos-change-log-batch-return-${row.month}`}
                  data-hilos-focus-return="change-log-open"
                  onClick={() => batchReturn.open(row.month)}
                >
                  {HILOS_CHANGE_LOG_BATCH_RETURN_COPY.open}
                </LoadingButton>
              )
            }
            if (row.state === 'returned' && row.canSendBack) {
              return (
                <LoadingButton
                  className="btn-sm btn-outline-secondary text-wrap"
                  aria-haspopup="dialog"
                  opensWindow
                  data-id={`hilos-change-log-batch-send-back-${row.month}`}
                  data-hilos-focus-return="change-log-open"
                  onClick={() => sendBack.open(row.month)}
                >
                  {HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY.open}
                </LoadingButton>
              )
            }
            if (row.state === 'transferring' || row.state === 'returning') {
              return (
                <span className="small text-body-secondary">
                  {CHANGE_LOG_BATCH_WAIT}
                </span>
              )
            }
            return null
          },
        }}
      />
      <p className="small text-body-secondary mt-2 mb-0">
        {CHANGE_LOG_ARCHIVE_NOTE}
      </p>
      <HilosChangeLogBatchReturnModal confirmation={batchReturn} />
      <HilosChangeLogBatchSendBackModal confirmation={sendBack} />
    </HilosAdminPage>
  )
}
