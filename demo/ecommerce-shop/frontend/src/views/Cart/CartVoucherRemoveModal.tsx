import { useLayoutEffect, useRef } from 'react'
import {
  HilosActionError,
  HilosModal,
  LoadingButton,
  useLookOnly,
  useTrackedAction,
} from '@hilos/react/base'

import {
  cartIdentity,
  type CartSnapshot,
  type CartVoucher,
} from '../../types/Cart.js'
import { sendCartRemoveVoucher } from './cartActions.js'

const REMOVE_VOUCHER_GONE_ID = 'cart-voucher-remove-gone'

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

/** Props for {@link CartVoucherRemoveModal}. */
export interface CartVoucherRemoveModalProps {
  readonly cart: CartSnapshot | null
  readonly owner: string
  readonly initialVoucher: CartVoucher
  readonly readCart: () => CartSnapshot | null
  readonly onClose: () => void
}

/**
 * Confirm removing the applied voucher from the current cart.
 *
 * @param props Live cart snapshot, owner identity, initial voucher, fresh reader, and close callback.
 */
export function CartVoucherRemoveModal({
  cart,
  owner,
  initialVoucher,
  readCart,
  onClose,
}: CartVoucherRemoveModalProps) {
  // Refusals render inside the confirmation dialog through HilosActionError.
  const action = useTrackedAction({ toast: false })
  const { locked } = useLookOnly()
  const sending = useRef(false)
  const cancelRef = useRef<HTMLButtonElement>(null)
  const confirmRef = useRef<HTMLButtonElement>(null)

  const matchedOwner = cart !== null && cartIdentity(cart) === owner
  const emptyCart = matchedOwner && cart.lines.length === 0
  const live =
    matchedOwner && !emptyCart && cart.voucher?.id === initialVoucher.id
      ? cart.voucher
      : undefined
  const gone = matchedOwner && live === undefined && !action.busy
  const goneText = emptyCart
    ? 'Your cart is now empty.'
    : 'This voucher is no longer applied to your cart.'
  const ready =
    matchedOwner &&
    live !== undefined &&
    cart.pageSubscriptionProof !== undefined
  const code = live?.code ?? initialVoucher.code

  // ARIA-disable the submit button while unavailable so focus moves cleanly to
  // Cancel instead of leaving the active dialog.
  useLayoutEffect(() => {
    const cancel = cancelRef.current
    if (
      !ready &&
      !action.busy &&
      cancel &&
      cancel.ownerDocument.activeElement === confirmRef.current
    ) {
      cancel.focus({ preventScroll: true })
    }
  }, [ready, action.busy])

  async function submit(): Promise<void> {
    if (locked || sending.current || action.busy) return

    const fresh = readCart()
    if (
      fresh === null ||
      cartIdentity(fresh) !== owner ||
      fresh.lines.length === 0 ||
      fresh.voucher?.id !== initialVoucher.id ||
      fresh.pageSubscriptionProof === undefined
    ) {
      return
    }

    // Dispatch sends synchronously, before the tracked runner accepts a handle.
    sending.current = true
    parkClosingControl(cancelRef.current)
    try {
      const removed = await action.run(
        sendCartRemoveVoucher(
          initialVoucher.id,
          fresh.userId === null ? 'guest' : 'account',
          fresh.pageSubscriptionProof,
        ),
      )
      if (removed) {
        onClose()
      }
    } finally {
      sending.current = false
    }
  }

  return (
    <HilosModal
      open
      title="Remove voucher?"
      busy={action.busy}
      initialFocus="dialog"
      onClose={() => {
        if (!sending.current && !action.busy) onClose()
      }}
      actions={({ requestClose }) => (
        <>
          <button
            ref={cancelRef}
            type="button"
            className="btn btn-secondary"
            disabled={action.busy}
            data-id="cart-voucher-remove-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            ref={confirmRef}
            className={`btn-danger${!ready && !action.busy ? ' opacity-50' : ''}`}
            loading={action.busy}
            aria-disabled={!ready || undefined}
            tabIndex={ready ? undefined : -1}
            aria-describedby={gone ? REMOVE_VOUCHER_GONE_ID : undefined}
            data-id="cart-voucher-remove-confirm"
            onClick={() => void submit()}
          >
            Remove
          </LoadingButton>
        </>
      )}
    >
      <div data-id="cart-voucher-remove-modal">
        <div data-id="cart-voucher-remove-error">
          <HilosActionError
            action={action}
            detailsTitle="Couldn't remove the voucher"
          />
        </div>
        <p className="mb-0">
          Remove voucher{' '}
          <strong className="font-monospace text-break">{code}</strong> from
          your cart?
        </p>
        {gone ? (
          <p
            id={REMOVE_VOUCHER_GONE_ID}
            data-id="cart-voucher-remove-gone"
            className="mb-0 mt-2 text-body-secondary"
          >
            {goneText}
          </p>
        ) : null}
      </div>
    </HilosModal>
  )
}
