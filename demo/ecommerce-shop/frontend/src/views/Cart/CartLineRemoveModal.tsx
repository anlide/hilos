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

import { type CartLineRemove } from './cartLineRemove.js'

const REMOVE_LINE_GONE_ID = 'shop-cart-remove-line-gone'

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

/** Props for {@link CartLineRemoveModal}. */
export interface CartLineRemoveModalProps {
  readonly remove: CartLineRemove
}

/**
 * Confirm removing one saved line from the current cart.
 *
 * @param props Modal controller for the current cart line removal opening.
 */
export function CartLineRemoveModal({ remove }: CartLineRemoveModalProps) {
  const target = useSignal(remove.target)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const { locked } = useLookOnly()
  // Refusals render inside the confirmation dialog through HilosActionError;
  // a late refusal after this opening closes still surfaces as a toast.
  const action = useTrackedAction({
    toast: false,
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
      title="Remove from cart?"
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
            data-id="shop-cart-remove-line-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            ref={confirmButton}
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            aria-describedby={notice !== null ? REMOVE_LINE_GONE_ID : undefined}
            data-id="shop-cart-remove-line-confirm"
            onClick={() => {
              if (!locked && remove.canSubmit.get()) {
                parkClosingControl(cancelButton.current)
                void remove.submit(action.run)
              }
            }}
          >
            Remove
          </LoadingButton>
        </>
      )}
    >
      <div data-id="shop-cart-remove-line-modal">
        <div data-id="shop-cart-remove-line-error">
          <HilosActionError
            action={action}
            detailsTitle="Couldn't remove from cart"
          />
        </div>
        <p className="mb-0">
          Remove <strong className="text-break">{target.name}</strong> from your
          cart?
        </p>
        <div id={REMOVE_LINE_GONE_ID}>
          <HilosEditNotice
            kind={notice?.kind ?? null}
            text={notice?.text ?? ''}
            dataId={REMOVE_LINE_GONE_ID}
          />
        </div>
      </div>
    </HilosModal>
  )
}
