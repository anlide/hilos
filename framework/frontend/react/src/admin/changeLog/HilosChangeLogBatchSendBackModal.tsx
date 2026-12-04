import {
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_COPY as copy,
  type HilosChangeLogBatchSendBack,
  type HilosChangeLogBatchSendBackTarget,
} from '@hilos/core/admin/change-log'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import type { TrackedAction } from '../../useTrackedAction.js'
import { useChangeLogBatchConfirmation } from './HilosChangeLogBatchReturnModal.js'

/**
 * Explain an interrupted send-back request without assuming its outcome.
 *
 * @param action The tracked request.
 */
function describeFailure(action: TrackedAction): string | null {
  switch (action.failure?.outcome) {
    case 'disconnected':
      return 'The connection dropped before a reply arrived. The result is unknown.'
    case 'timeout':
      return 'The action timed out.'
    default:
      return action.error
  }
}

/**
 * Confirm that the nightly transfer may move a returned month again.
 *
 * @param props The Archive page's send-back controller.
 */
export function HilosChangeLogBatchSendBackModal({
  confirmation,
}: {
  confirmation: HilosChangeLogBatchSendBack
}) {
  const target = useSignal(confirmation.target)
  const open = useSignal(confirmation.openState)
  if (!open || !target) return null

  return (
    <SendBackDialog
      key={target.month}
      confirmation={confirmation}
      target={target}
    />
  )
}

function SendBackDialog({
  confirmation,
  target,
}: {
  confirmation: HilosChangeLogBatchSendBack
  target: HilosChangeLogBatchSendBackTarget
}) {
  const { action, notice, saving, cancelRef, confirmProps } =
    useChangeLogBatchConfirmation(confirmation)

  return (
    <HilosModal
      open
      title={copy.title(target.label)}
      initialFocus="dialog"
      busy={saving}
      onClose={confirmation.close}
      actions={({ requestClose }) => (
        <>
          <button
            ref={cancelRef}
            type="button"
            className="btn btn-outline-secondary"
            disabled={saving}
            data-id="hilos-change-log-batch-send-back-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            {...confirmProps}
            className="btn-primary"
            data-id="hilos-change-log-batch-send-back-confirm"
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="hilos-change-log-batch-send-back">
        <div data-id="hilos-change-log-batch-send-back-error">
          <HilosActionError
            action={{ ...action, error: describeFailure(action) }}
            detailsTitle={copy.refusalTitle}
          />
        </div>
        <p className="mb-2">{copy.body}</p>
        <p className="small text-body-secondary mb-0">{copy.note}</p>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="hilos-change-log-batch-send-back-notice"
        />
      </div>
    </HilosModal>
  )
}
