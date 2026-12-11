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
  type CartLine,
  type CartSnapshot,
} from '../../types/Cart.js'
import { sendCartRemoveLine } from './cartActions.js'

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
  readonly cart: CartSnapshot | null
  readonly owner: string
  readonly initialLine: CartLine
  readonly readCart: () => CartSnapshot | null
  readonly onClose: () => void
}

/**
 * Confirm removing one saved line from the current cart.
 *
 * @param props Live cart snapshot, owner identity, initial line, fresh reader, and close callback.
 */
export function CartLineRemoveModal({
  cart,
  owner,
  initialLine,
  readCart,
  onClose,
}: CartLineRemoveModalProps) {
  // Refusals render inside the confirmation dialog through HilosActionError.
  const action = useTrackedAction({ toast: false })
  const { locked } = useLookOnly()
  const sending = useRef(false)
  const cancelRef = useRef<HTMLButtonElement>(null)
  const confirmRef = useRef<HTMLButtonElement>(null)

  const matchedOwner = cart !== null && cartIdentity(cart) === owner
  const live = matchedOwner
    ? cart.lines.find((line) => line.lineId === initialLine.lineId)
    : undefined
  const gone = matchedOwner && live === undefined && !action.busy
  const ready = matchedOwner && live !== undefined
  const name = live?.name ?? initialLine.name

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
      !fresh.lines.some((line) => line.lineId === initialLine.lineId)
    ) {
      return
    }

    // Dispatch sends synchronously, before the tracked runner accepts a handle.
    sending.current = true
    parkClosingControl(cancelRef.current)
    try {
      const removed = await action.run(
        sendCartRemoveLine(
          initialLine.lineId,
          fresh.userId === null ? 'guest' : 'account',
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
      title="Remove from cart?"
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
            data-id="shop-cart-remove-line-cancel"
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
            aria-describedby={gone ? REMOVE_LINE_GONE_ID : undefined}
            data-id="shop-cart-remove-line-confirm"
            onClick={() => void submit()}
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
          Remove <strong className="text-break">{name}</strong> from your cart?
        </p>
        {gone ? (
          <p
            id={REMOVE_LINE_GONE_ID}
            data-id="shop-cart-remove-line-gone"
            className="mb-0 mt-2 text-body-secondary"
          >
            This item is no longer in your cart.
          </p>
        ) : null}
      </div>
    </HilosModal>
  )
}
