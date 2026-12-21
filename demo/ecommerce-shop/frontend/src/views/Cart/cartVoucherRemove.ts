import {
  computedSignal,
  createHilosRowDelete,
  createSignal,
  subscribeSignal,
  type HilosActionRun,
  type HilosRowDeleteNotice,
  type HilosRowEditSource,
  type ReadonlySignal,
  type ScopeManager,
} from '@hilos/core/base'

import { cartIdentity, type CartSnapshot } from '../../types/Cart.js'
import { sendCartRemoveVoucher, type CartOwnerKind } from './cartActions.js'

/** The notices Cart voucher remove shows when its target changes or goes away. */
export const CART_VOUCHER_REMOVE_COPY = {
  deleted: 'This voucher is no longer applied to your cart.',
  emptyCart: 'Your cart is now empty.',
  changed: 'This voucher changed. Close this window and confirm again.',
} as const

/** The voucher snapshot captured when Remove voucher opens. */
export interface CartVoucherRemoveTarget {
  readonly id: number
  readonly code: string
  readonly owner: string
  readonly ownerKind: CartOwnerKind
}

/** One Remove voucher confirmation over the live cart projection. */
export interface CartVoucherRemove {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<CartVoucherRemoveTarget | null>
  readonly saving: ReadonlySignal<boolean>
  readonly submitAvailable: ReadonlySignal<boolean>
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  /** Start watching the cart's content owner, page scope, and page turns; returns the unmount cleanup. */
  start(): () => void
  /** Open the confirmation for the current cart's applied voucher. */
  open(): boolean
  /**
   * Remove the captured voucher through the tracked action runner.
   *
   * @param run The view layer's tracked action runner.
   */
  submit(run: HilosActionRun): Promise<void>
  /** Close the confirmation when no removal is in flight. */
  close(): void
}

/**
 * Create the Remove voucher confirmation over the live cart page projection.
 *
 * Closing on page leaves, person changes, and session rotations is owned by
 * {@link createHilosRowDelete} through `hilosPageTurn`; this controller watches
 * only a change in the cart's content owner (`cartIdentity`).
 *
 * The machine's `ready` gate intentionally omits `pageSubscriptionProof` so the
 * window can open while the proof is missing and stay disabled without a false
 * notice until a fresh proof arrives.
 *
 * @param cartPage The confirmed Cart page projection.
 * @param currentUserId The tab's current account, or null for a guest.
 * @param scopes The application's page scope manager.
 */
export function createCartVoucherRemove(
  cartPage: ReadonlySignal<CartSnapshot | null>,
  currentUserId: ReadonlySignal<number | null>,
  scopes: Pick<ScopeManager, 'page'>,
): CartVoucherRemove {
  const held = createSignal(false)
  const openedOwner = createSignal<string | null>(null)
  const ownerEpoch = createSignal(0)
  const ready = computedSignal(() => {
    const snapshot = cartPage.get()
    const owner = openedOwner.get()

    return (
      snapshot !== null &&
      snapshot.userId === currentUserId.get() &&
      (owner === null || cartIdentity(snapshot) === owner)
    )
  })
  const page = computedSignal(() => ({
    scope: scopes.page(),
    epoch: ownerEpoch.get(),
  }))
  const live = computedSignal<CartSnapshot | undefined>(() => {
    const snapshot = cartPage.get()
    if (
      !held.get() ||
      snapshot === null ||
      snapshot.userId !== currentUserId.get()
    ) {
      return undefined
    }

    return snapshot
  })
  const source: HilosRowEditSource<CartSnapshot> = {
    open() {
      const snapshot = cartPage.get()
      if (
        snapshot === null ||
        snapshot.userId !== currentUserId.get() ||
        snapshot.lines.length === 0 ||
        snapshot.voucher === null
      ) {
        return null
      }

      held.set(true)
      openedOwner.set(cartIdentity(snapshot))

      return snapshot
    },
    live,
    close() {
      held.set(false)
      openedOwner.set(null)
    },
  }
  const remove = createHilosRowDelete<CartSnapshot, CartVoucherRemoveTarget>({
    source,
    capture: (snapshot) => {
      const voucher = snapshot.voucher!

      return {
        id: voucher.id,
        code: voucher.code,
        owner: cartIdentity(snapshot),
        ownerKind: snapshot.userId === null ? 'guest' : 'account',
      }
    },
    offered: (current) => current.lines.length > 0 && current.voucher !== null,
    sameTarget: (opened, current) =>
      current.voucher !== null && current.voucher.id === opened.id,
    unchanged: (opened, current) =>
      current.voucher !== null && current.voucher.code === opened.code,
    ready,
    page,
    words: {
      deleted: CART_VOUCHER_REMOVE_COPY.deleted,
      changed: CART_VOUCHER_REMOVE_COPY.changed,
    },
  })
  const notice = computedSignal<HilosRowDeleteNotice | null>(() => {
    const current = remove.notice.get()
    if (current?.kind === 'deleted' && cartPage.get()?.lines.length === 0) {
      return { kind: 'deleted', text: CART_VOUCHER_REMOVE_COPY.emptyCart }
    }

    return current
  })
  const hasProof = computedSignal(
    () => cartPage.get()?.pageSubscriptionProof !== undefined,
  )
  const submitAvailable = computedSignal(
    () =>
      remove.submitAvailable.get() && (remove.saving.get() || hasProof.get()),
  )
  const canSubmit = computedSignal(
    () => submitAvailable.get() && !remove.saving.get(),
  )

  return {
    openState: remove.openState,
    target: remove.target,
    saving: remove.saving,
    submitAvailable,
    canSubmit,
    notice,
    start() {
      const bump = () => ownerEpoch.set(ownerEpoch.get() + 1)
      remove.start()
      const stopCart = subscribeSignal(cartPage, (snapshot) => {
        if (
          snapshot !== null &&
          remove.openState.get() &&
          cartIdentity(snapshot) !== openedOwner.get()
        ) {
          bump()
        }
      })

      return () => {
        stopCart()
        remove.dispose()
      }
    },
    open() {
      return remove.open()
    },
    async submit(run) {
      const proof = cartPage.get()?.pageSubscriptionProof
      if (!canSubmit.get() || proof === undefined) return

      await remove.submit(
        (opened) => sendCartRemoveVoucher(opened.id, opened.ownerKind, proof),
        run,
      )
    },
    close: () => remove.close(),
  }
}
