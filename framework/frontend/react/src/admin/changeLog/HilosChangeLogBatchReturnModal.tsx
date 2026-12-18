import { useCallback, useId, useLayoutEffect, useRef } from 'react'
import {
  HILOS_CHANGE_LOG_BATCH_RETURN_COPY as copy,
  type HilosChangeLogBatchReturn,
  type HilosChangeLogBatchReturnTarget,
} from '@hilos/core/admin/change-log'
import { hilosToasts } from '@hilos/core/base'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'

/**
 * Follow the live batch and keep the tracked attempt local to this opening.
 *
 * @param confirmation The Return or Send back controller.
 */
export function useChangeLogBatchConfirmation(
  confirmation: Pick<
    HilosChangeLogBatchReturn,
    | 'openState'
    | 'saving'
    | 'submitAvailable'
    | 'notice'
    | 'canSubmit'
    | 'submit'
  >,
) {
  const saving = useSignal(confirmation.saving)
  const submitAvailable = useSignal(confirmation.submitAvailable)
  const notice = useSignal(confirmation.notice)
  const { locked } = useLookOnly()
  const available = submitAvailable && !locked
  const mounted = useRef(false)
  useLayoutEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])
  // Refusals belong beside the confirmation; a closed opening's refusal is
  // toasted instead.
  const action = useTrackedAction({
    toast: false,
    isCurrent: () => mounted.current && confirmation.openState.get(),
  })
  const confirmId = useId()
  const confirmHadFocus = useRef(false)

  // On eligibility changes React releases the old ref before disabling the
  // footer controls. Restore focus once the available controls have committed.
  const cancelRef = useCallback(
    (cancel: HTMLButtonElement | null) => {
      if (!cancel) return
      if (!available && confirmHadFocus.current) {
        const destination = cancel.matches(':disabled')
          ? cancel.closest<HTMLElement>('[role="dialog"]')
          : cancel
        destination?.focus({ preventScroll: true })
      }
      confirmHadFocus.current = false
      return () => {
        confirmHadFocus.current =
          available && cancel.ownerDocument.activeElement?.id === confirmId
      }
    },
    [available, confirmId],
  )

  async function submit(): Promise<void> {
    if (locked || !confirmation.canSubmit.get()) return
    await confirmation.submit(async (handle) => {
      const success = await action.run(handle)
      if (success) {
        const { message } = await handle.done
        if (message !== undefined) {
          hilosToasts.push(message, { severity: 'success' })
        }
      }
      return success
    })
  }

  return {
    action,
    notice,
    saving,
    cancelRef,
    confirmProps: {
      id: confirmId,
      loading: saving,
      disabled: !submitAvailable,
      onClick: () => void submit(),
    },
  }
}

/**
 * Confirm the return of a month using its database figures at opening.
 *
 * @param props The Archive page's batch-return controller.
 */
export function HilosChangeLogBatchReturnModal({
  confirmation,
}: {
  confirmation: HilosChangeLogBatchReturn
}) {
  const target = useSignal(confirmation.target)
  const open = useSignal(confirmation.openState)
  if (!open || !target) return null

  return (
    <ReturnDialog
      key={target.month}
      confirmation={confirmation}
      target={target}
    />
  )
}

function ReturnDialog({
  confirmation,
  target,
}: {
  confirmation: HilosChangeLogBatchReturn
  target: HilosChangeLogBatchReturnTarget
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
            data-id="hilos-change-log-batch-return-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            {...confirmProps}
            className="btn-primary"
            data-id="hilos-change-log-batch-return-confirm"
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="hilos-change-log-batch-return">
        <div data-id="hilos-change-log-batch-return-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p className="mb-2">{copy.body(target.records, target.weight)}</p>
        <p className="alert alert-secondary small py-2 mb-2">{copy.alert}</p>
        <p className="small text-body-secondary mb-0">{copy.note}</p>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="hilos-change-log-batch-return-notice"
        />
      </div>
    </HilosModal>
  )
}
