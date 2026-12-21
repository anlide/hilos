import { useCallback, useRef } from 'react'
import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  useLookOnly,
  useSignal,
  useTrackedAction,
} from '@hilos/react/base'

import {
  WAREHOUSE_STOCK_REASON,
  type WarehouseDelete,
} from './warehouseDelete.js'

const DELETE_STOCK_REASON_ID = 'admin-warehouses-delete-stock-reason'
const DELETE_GONE_ID = 'admin-warehouses-delete-gone'

/**
 * Park focus before this layer's Cancel or Close becomes natively disabled.
 *
 * @param cancel The active layer's Cancel button.
 */
function parkClosingControl(cancel: HTMLButtonElement | null): void {
  if (!cancel) return
  const dialog = cancel.closest<HTMLElement>('[role="dialog"]')
  const focused = cancel.ownerDocument.activeElement
  if (
    dialog &&
    focused?.closest('[role="dialog"]') === dialog &&
    (focused === cancel || focused.matches('[data-id="modal-close"]'))
  ) {
    dialog.focus({ preventScroll: true })
  }
}

/** Reserve the stock explanation's space and announce it in the active modal. */
function WarehouseStockReason({
  id,
  visible,
  announce = visible,
}: {
  id: string
  visible: boolean
  announce?: boolean
}) {
  return (
    <>
      <div className={`mt-2 mb-0${visible ? '' : ' bg-body-tertiary rounded'}`}>
        <p
          id={id}
          className={`mb-0 small text-body-secondary${visible ? '' : ' invisible'}`}
          aria-hidden={!visible}
        >
          {WAREHOUSE_STOCK_REASON}
        </p>
      </div>
      <span className="visually-hidden" role="status" aria-live="polite">
        {announce ? WAREHOUSE_STOCK_REASON : ''}
      </span>
    </>
  )
}

/** Props for {@link WarehouseDeleteModal}. */
export interface WarehouseDeleteModalProps {
  readonly remove: WarehouseDelete
}

/**
 * One opening of Delete warehouse over the focused row of the warehouses table.
 *
 * @param props Modal controller for the current warehouse delete opening.
 */
export function WarehouseDeleteModal({ remove }: WarehouseDeleteModalProps) {
  const target = useSignal(remove.target)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const hasStock = useSignal(remove.hasStock)
  const { locked } = useLookOnly()
  const action = useTrackedAction({
    isCurrent: () => target !== null && remove.target.get() === target,
  })
  const cancelButton = useRef<HTMLButtonElement | null>(null)
  const confirmButton = useRef<HTMLButtonElement>(null)
  const confirmHadFocus = useRef(false)
  const confirmAvailable = submitAvailable && !locked

  // A live change can disable a focused confirmation. Return focus to an
  // available control in the same dialog after the new eligibility commits.
  const cancelRef = useCallback(
    (cancel: HTMLButtonElement | null) => {
      cancelButton.current = cancel
      if (!cancel) return
      if (!confirmAvailable && confirmHadFocus.current) {
        const destination = cancel.matches(':disabled')
          ? cancel.closest<HTMLElement>('[role="dialog"]')
          : cancel
        destination?.focus({ preventScroll: true })
      }
      confirmHadFocus.current = false
      return () => {
        confirmHadFocus.current =
          confirmAvailable &&
          cancel.ownerDocument.activeElement === confirmButton.current
      }
    },
    [confirmAvailable],
  )

  if (target === null) return null

  return (
    <HilosModal
      open
      title="Delete warehouse?"
      busy={saving}
      initialFocus="dialog"
      onClose={remove.close}
      actions={({ requestClose }) => (
        <>
          <button
            ref={cancelRef}
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="admin-warehouses-delete-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            ref={confirmButton}
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            aria-describedby={
              hasStock
                ? DELETE_STOCK_REASON_ID
                : notice !== null
                  ? DELETE_GONE_ID
                  : undefined
            }
            data-id="admin-warehouses-delete-confirm"
            onClick={() => {
              if (!locked && remove.canSubmit.get()) {
                parkClosingControl(cancelButton.current)
                void remove.submit(action.run)
              }
            }}
          >
            Delete warehouse
          </LoadingButton>
        </>
      )}
    >
      <div data-id="admin-warehouses-delete">
        <HilosActionError
          action={action}
          detailsTitle="Couldn't delete the warehouse"
        />
        <p className="mb-0">
          Permanently delete{' '}
          <strong className="text-break">{target.name}</strong>?
        </p>
        <WarehouseStockReason id={DELETE_STOCK_REASON_ID} visible={hasStock} />
        <div id={DELETE_GONE_ID}>
          <HilosEditNotice
            kind={notice?.kind ?? null}
            text={notice?.text ?? ''}
            dataId={DELETE_GONE_ID}
          />
        </div>
      </div>
    </HilosModal>
  )
}
