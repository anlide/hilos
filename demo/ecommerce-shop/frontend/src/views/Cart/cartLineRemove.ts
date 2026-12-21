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

import {
  cartIdentity,
  type CartLine,
  type CartSnapshot,
} from '../../types/Cart.js'
import { sendCartRemoveLine, type CartOwnerKind } from './cartActions.js'

/** The notices Cart line remove shows when its target changes or goes away. */
export const CART_LINE_REMOVE_COPY = {
  deleted: 'This item is no longer in your cart.',
  changed: 'This item changed. Close this window and confirm again.',
} as const

/** The cart line snapshot captured when Remove from cart opens. */
export interface CartLineRemoveTarget {
  readonly lineId: number
  readonly name: string
  readonly owner: string
  readonly ownerKind: CartOwnerKind
}

/** One Remove from cart confirmation over the live cart projection. */
export interface CartLineRemove {
  readonly openState: ReadonlySignal<boolean>
  readonly target: ReadonlySignal<CartLineRemoveTarget | null>
  readonly saving: ReadonlySignal<boolean>
  readonly submitAvailable: ReadonlySignal<boolean>
  readonly canSubmit: ReadonlySignal<boolean>
  readonly notice: ReadonlySignal<HilosRowDeleteNotice | null>
  /** Start watching the cart's content owner, page scope, and page turns; returns the unmount cleanup. */
  start(): () => void
  /**
   * Open the confirmation for a line of the current cart.
   *
   * @param lineId The line's primary key.
   */
  open(lineId: number): boolean
  /**
   * Remove the captured line through the tracked action runner.
   *
   * @param run The view layer's tracked action runner.
   */
  submit(run: HilosActionRun): Promise<void>
  /** Close the confirmation when no removal is in flight. */
  close(): void
}

/**
 * Create the Remove from cart confirmation over the live cart page projection.
 *
 * Closing on page leaves, person changes, and session rotations is owned by
 * {@link createHilosRowDelete} through `hilosPageTurn`; this controller watches
 * only a change in the cart's content owner (`cartIdentity`).
 *
 * @param cartPage The confirmed Cart page projection.
 * @param currentUserId The tab's current account, or null for a guest.
 * @param scopes The application's page scope manager.
 */
export function createCartLineRemove(
  cartPage: ReadonlySignal<CartSnapshot | null>,
  currentUserId: ReadonlySignal<number | null>,
  scopes: Pick<ScopeManager, 'page'>,
): CartLineRemove {
  const heldLineId = createSignal<number | null>(null)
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
  const live = computedSignal<CartLine | undefined>(() => {
    const lineId = heldLineId.get()
    const snapshot = cartPage.get()
    if (
      lineId === null ||
      snapshot === null ||
      snapshot.userId !== currentUserId.get()
    ) {
      return undefined
    }

    return snapshot.lines.find((line) => line.lineId === lineId)
  })
  const source: HilosRowEditSource<CartLine> = {
    open(key) {
      if (key === undefined) return null
      const snapshot = cartPage.get()
      if (snapshot === null || snapshot.userId !== currentUserId.get()) {
        return null
      }

      const line = snapshot.lines.find((row) => String(row.lineId) === key)
      if (line === undefined) return null

      heldLineId.set(line.lineId)
      openedOwner.set(cartIdentity(snapshot))

      return line
    },
    live,
    close() {
      heldLineId.set(null)
      openedOwner.set(null)
    },
  }
  const remove = createHilosRowDelete<CartLine, CartLineRemoveTarget>({
    source,
    capture: (fresh) => {
      const snapshot = cartPage.get()!

      return {
        lineId: fresh.lineId,
        name: fresh.name,
        owner: cartIdentity(snapshot),
        ownerKind: snapshot.userId === null ? 'guest' : 'account',
      }
    },
    sameTarget: (opened, current) => current.lineId === opened.lineId,
    unchanged: (opened, current) => current.name === opened.name,
    ready,
    page,
    words: {
      deleted: CART_LINE_REMOVE_COPY.deleted,
      changed: CART_LINE_REMOVE_COPY.changed,
    },
  })

  return {
    openState: remove.openState,
    target: remove.target,
    saving: remove.saving,
    submitAvailable: remove.submitAvailable,
    canSubmit: remove.canSubmit,
    notice: remove.notice,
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
    open(lineId) {
      return remove.open(String(lineId))
    },
    async submit(run) {
      await remove.submit(
        (opened) => sendCartRemoveLine(opened.lineId, opened.ownerKind),
        run,
      )
    },
    close: () => remove.close(),
  }
}
