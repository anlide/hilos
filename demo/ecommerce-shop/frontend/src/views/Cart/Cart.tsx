import {
  createSignal,
  registerFocusReturnFallback,
  subscribeSignal,
} from '@hilos/core/base'
import { HilosLink, useSignal } from '@hilos/react/base'
import {
  Component,
  Fragment,
  createRef,
  useLayoutEffect,
  useMemo,
  useRef,
} from 'react'

import { connection } from '../../bootstrap/connection.js'
import { currentUserId, scopes } from '../../bootstrap/session.js'
import { createCartPageSignal } from '../../cart/cartPageSnapshot.js'
import { availabilityText } from '../../catalog/productAvailability.js'
import { formatDeduction, formatMoney } from '../../money/money.js'
import { PAGE_CART } from '../../pages/keys.js'
import {
  cartIdentity,
  type CartLine,
  type CartSnapshot,
  type CartVoucher,
} from '../../types/Cart.js'
import { CartLineRemoveModal } from './CartLineRemoveModal.js'
import { CartQuantityControls } from './CartQuantityControls.js'
import { CartQuantityEditModal } from './CartQuantityEditModal.js'
import { CartRemoveButton } from './CartRemoveButton.js'
import CartSkeleton from './CartSkeleton.js'
import { CartVoucherApplyModal } from './CartVoucherApplyModal.js'
import { CartVoucherRemoveModal } from './CartVoucherRemoveModal.js'
import { type CartOwnerKind } from './cartActions.js'
import { createCartQuantityEdit } from './cartQuantityEdit.js'

const cartPage = createCartPageSignal(
  scopes,
  currentUserId,
  connection,
  PAGE_CART,
)

/** Read the current owner's accepted cart while voucher controls are available. */
function readVoucherCart(): CartSnapshot | null {
  const snapshot = cartPage.get()
  if (
    snapshot === null ||
    snapshot.userId !== currentUserId.get() ||
    snapshot.lines.length === 0
  ) {
    return null
  }

  return snapshot
}

/** A saved selection at the current price and availability. */
function CartItem({
  line,
  ownerKind,
  onEdit,
  onRemove,
}: {
  line: CartLine
  ownerKind: CartOwnerKind
  onEdit: () => void
  onRemove: () => void
}) {
  const unavailable = line.availableQuantity === 0
  const limited = line.availableQuantity < line.quantity
  const atLimit =
    line.kind === 'stock' && line.availableQuantity === line.quantity

  return (
    <li
      className={`list-group-item d-flex flex-wrap align-items-center gap-3 py-3${unavailable ? ' bg-body-tertiary text-body-secondary' : ''}`}
      data-id="shop-cart-line"
      data-line-id={line.lineId}
    >
      <img
        src={line.pictureUrl}
        alt=""
        width={72}
        height={54}
        className="rounded object-fit-cover"
      />
      <div className="flex-grow-1 text-break">
        <HilosLink
          to={`/product/${encodeURIComponent(line.slug)}`}
          className="fw-medium"
          data-id="shop-cart-product-link"
        >
          {line.name}
        </HilosLink>
        <div className="small text-body-secondary">
          {formatMoney(line.price)}
          {line.kind === 'stock' && ' each'}
        </div>
      </div>
      <div className="d-flex flex-wrap align-items-center gap-2 small">
        {line.kind === 'unique' ? (
          <span>1 · one of a kind</span>
        ) : (
          <CartQuantityControls
            line={line}
            ownerKind={ownerKind}
            onEdit={onEdit}
          />
        )}
        {(limited || atLimit) && (
          <span
            className={`badge rounded-pill ${limited && !unavailable ? 'bg-warning-subtle text-warning-emphasis' : 'bg-secondary-subtle text-secondary-emphasis'}`}
          >
            {atLimit
              ? `${line.availableQuantity} in stock`
              : availabilityText(
                  unavailable ? 'out_of_stock' : 'low',
                  line.availableQuantity,
                )}
          </span>
        )}
      </div>
      <span
        className="ms-auto fw-semibold text-nowrap"
        data-id="shop-cart-line-total"
      >
        {formatMoney(line.lineTotal)}
      </span>
      <CartRemoveButton name={line.name} onRemove={onRemove} />
    </li>
  )
}

/** The selected voucher: what it takes off, or a muted line saying it is switched off. */
function CartVoucherRow({
  voucher,
  onRemove,
}: {
  voucher: CartVoucher
  onRemove: () => void
}) {
  return (
    <div
      className={`d-flex justify-content-between gap-2 small mb-1${voucher.active ? '' : ' text-body-secondary'}`}
      data-id="shop-cart-voucher"
    >
      <dt className="fw-normal">
        Voucher <span className="font-monospace">{voucher.code}</span>
        <button
          type="button"
          className="btn btn-link btn-sm p-1 ms-1 text-body-secondary"
          aria-label="Remove voucher"
          data-id="cart-voucher-remove"
          onClick={(event) => {
            event.currentTarget.focus()
            onRemove()
          }}
        >
          <i className="bi bi-x-circle" aria-hidden="true" />
        </button>
        {!voucher.active && ' · Inactive'}
      </dt>
      {voucher.active ? (
        <dd className="mb-0 text-success-emphasis">
          {formatDeduction(voucher.discount)}
        </dd>
      ) : (
        <dd className="mb-0">—</dd>
      )}
    </div>
  )
}

interface CartRowFocus {
  readonly row: Element
  readonly neighbors: readonly Element[]
}

type CartFocus =
  | CartRowFocus
  | { readonly voucherRemove: HTMLButtonElement }
  | { readonly checkout: HTMLAnchorElement }
  | { readonly applyVoucher: HTMLButtonElement }

interface CartContentsProps {
  readonly cart: CartSnapshot
  readonly onEdit: (lineId: number) => void
  readonly onApplyVoucher: () => void
  readonly onRemoveLine: (lineId: number) => void
  readonly onRemoveVoucher: () => void
}

/** Render the accepted snapshot and restore focus when an update removes its target. */
class CartContents extends Component<CartContentsProps> {
  private readonly list = createRef<HTMLUListElement>()
  private readonly empty = createRef<HTMLDivElement>()
  private readonly summary = createRef<HTMLDListElement>()
  private readonly applyVoucher = createRef<HTMLButtonElement>()
  private readonly checkoutActions = createRef<HTMLDivElement>()

  getSnapshotBeforeUpdate(): CartFocus | null {
    const voucherRemove =
      this.summary.current?.querySelector<HTMLButtonElement>(
        '[data-id="cart-voucher-remove"]',
      )
    if (
      voucherRemove &&
      voucherRemove.ownerDocument.activeElement === voucherRemove
    ) {
      return { voucherRemove }
    }

    const checkout =
      this.checkoutActions.current?.querySelector<HTMLAnchorElement>(
        '[data-id="shop-cart-checkout"]',
      )
    if (checkout && checkout.ownerDocument.activeElement === checkout) {
      return { checkout }
    }

    const applyVoucher = this.applyVoucher.current
    if (
      applyVoucher &&
      applyVoucher.ownerDocument.activeElement === applyVoucher
    ) {
      return { applyVoucher }
    }

    const list = this.list.current
    if (!list) return null

    // Read focus while the old DOM still exists, before React removes a row.
    const active = list.ownerDocument.activeElement
    if (!list.contains(active)) return null

    const rows = Array.from(list.children)
    const focusedIndex = rows.findIndex((row) => row.contains(active))
    const row = rows[focusedIndex]
    if (!row) return null

    return {
      row,
      neighbors: [
        ...rows.slice(focusedIndex + 1),
        ...rows.slice(0, focusedIndex).reverse(),
      ],
    }
  }

  componentDidUpdate(
    _previous: Readonly<CartContentsProps>,
    _state: unknown,
    focus: CartFocus | null,
  ) {
    if (!focus) return

    const fallback = this.empty.current?.querySelector<HTMLAnchorElement>(
      '[data-id="shop-cart-go-shopping"]',
    )
    if ('voucherRemove' in focus) {
      const { voucherRemove } = focus
      if (voucherRemove.isConnected) return

      const { activeElement, body } = voucherRemove.ownerDocument
      if (activeElement?.isConnected && activeElement !== body) return

      const target = this.applyVoucher.current ?? fallback
      target?.focus()
      return
    }

    if ('checkout' in focus) {
      const { checkout } = focus
      if (checkout.isConnected) return

      const { activeElement, body } = checkout.ownerDocument
      if (activeElement?.isConnected && activeElement !== body) return

      const target = this.applyVoucher.current ?? fallback
      target?.focus()
      return
    }

    if ('applyVoucher' in focus) {
      const { applyVoucher } = focus
      if (!fallback || applyVoucher.isConnected) return

      const { activeElement, body } = applyVoucher.ownerDocument
      if (activeElement?.isConnected && activeElement !== body) return

      fallback.focus()
      return
    }

    if (focus.row.isConnected) return
    const row = focus.neighbors.find((neighbor) => neighbor.isConnected)
    const remove = (row ?? this.list.current)?.querySelector<HTMLButtonElement>(
      '[data-id="shop-cart-remove-line"]',
    )
    const target = remove ?? fallback
    target?.focus()
  }

  render() {
    const { cart, onEdit, onApplyVoucher, onRemoveLine, onRemoveVoucher } =
      this.props
    const ownerKind = cart.userId === null ? 'guest' : 'account'
    const owner = cartIdentity(cart)
    const nothingToBuy = cart.lines.every(
      (line) => line.availableQuantity === 0,
    )

    return (
      <>
        <h1 className="h4 mb-3">Cart</h1>
        {cart.lines.length === 0 ? (
          <div
            ref={this.empty}
            className="text-center py-5"
            data-id="shop-cart-empty"
          >
            <i
              className="bi bi-cart fs-2 text-body-secondary mb-2 d-block"
              aria-hidden="true"
            />
            <h2 className="h6 mb-1">Your cart is empty</h2>
            <p className="small text-body-secondary mb-3">
              Add something from the shop. It stays here
              {cart.userId === null && ' for this browser session'}.
            </p>
            <HilosLink
              to="/"
              className="btn btn-sm btn-primary"
              data-id="shop-cart-go-shopping"
            >
              Go shopping
            </HilosLink>
          </div>
        ) : (
          <div className="row g-4">
            <div className="col-lg-8">
              <ul
                ref={this.list}
                className="list-group list-group-flush"
                role="list"
              >
                {cart.lines.map((line) => (
                  <CartItem
                    key={`${owner}:${line.lineId}`}
                    line={line}
                    ownerKind={ownerKind}
                    onEdit={() => onEdit(line.lineId)}
                    onRemove={() => onRemoveLine(line.lineId)}
                  />
                ))}
              </ul>
            </div>
            <div className="col-lg-4">
              <div className="card">
                <div className="card-body">
                  <dl ref={this.summary} className="mb-3">
                    <div className="d-flex justify-content-between gap-2 small mb-1">
                      <dt className="fw-normal">Items</dt>
                      <dd className="mb-0">{formatMoney(cart.itemsTotal)}</dd>
                    </div>
                    {cart.voucher !== null && (
                      <CartVoucherRow
                        key={owner}
                        voucher={cart.voucher}
                        onRemove={onRemoveVoucher}
                      />
                    )}
                    <div className="d-flex justify-content-between gap-2 small mb-1">
                      <dt className="fw-normal">Delivery</dt>
                      <dd className="mb-0">to a parcel locker, free</dd>
                    </div>
                    <div className="d-flex justify-content-between gap-2 fw-semibold">
                      <dt>Total</dt>
                      <dd className="mb-0" data-id="shop-cart-total">
                        {formatMoney(cart.total)}
                      </dd>
                    </div>
                  </dl>
                  <div ref={this.checkoutActions} className="d-grid gap-2">
                    {nothingToBuy ? (
                      <p
                        className="small text-body-secondary text-center mb-0"
                        data-id="shop-cart-unavailable"
                      >
                        Nothing in your cart can be bought right now
                      </p>
                    ) : (
                      <HilosLink
                        to="/checkout"
                        className="btn btn-primary"
                        data-id="shop-cart-checkout"
                      >
                        Checkout
                      </HilosLink>
                    )}
                    <button
                      ref={this.applyVoucher}
                      key={owner}
                      type="button"
                      className="btn btn-sm btn-outline-secondary"
                      data-id="cart-voucher-apply-open"
                      onClick={(event) => {
                        event.currentTarget.focus()
                        onApplyVoucher()
                      }}
                    >
                      {cart.voucher === null
                        ? 'Apply voucher'
                        : 'Apply another voucher'}
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>
        )}
      </>
    )
  }
}

interface CartVoucherOpening {
  readonly id: number
  readonly owner: string
}

interface CartLineRemoveOpening {
  readonly id: number
  readonly owner: string
  readonly line: CartLine
}

interface CartVoucherRemoveOpening {
  readonly id: number
  readonly owner: string
  readonly voucher: CartVoucher
}

/** Read the current owner's accepted cart snapshot. */
function readAcceptedCart(): CartSnapshot | null {
  const snapshot = cartPage.get()
  if (snapshot === null || snapshot.userId !== currentUserId.get()) {
    return null
  }

  return snapshot
}

/** The current owner's public storefront cart. */
export default function Cart() {
  const cart = useSignal(cartPage)
  const edit = useMemo(
    () => createCartQuantityEdit(cartPage, currentUserId, connection),
    [],
  )
  const opened = useSignal(edit.opened)
  const voucherOpening = useMemo(
    () => createSignal<CartVoucherOpening | null>(null),
    [],
  )
  const voucher = useSignal(voucherOpening)
  const nextVoucherId = useRef(0)
  const lineRemoveOpening = useMemo(
    () => createSignal<CartLineRemoveOpening | null>(null),
    [],
  )
  const lineRemove = useSignal(lineRemoveOpening)
  const nextLineRemoveId = useRef(0)
  const voucherRemoveOpening = useMemo(
    () => createSignal<CartVoucherRemoveOpening | null>(null),
    [],
  )
  const voucherRemove = useSignal(voucherRemoveOpening)
  const nextVoucherRemoveId = useRef(0)
  const surface = useRef<HTMLElement>(null)

  useLayoutEffect(edit.start, [edit])
  useLayoutEffect(() => {
    const closeVoucher = () => voucherOpening.set(null)
    const closeLineRemove = () => lineRemoveOpening.set(null)
    const closeVoucherRemove = () => voucherRemoveOpening.set(null)
    const closeAll = () => {
      closeVoucher()
      closeLineRemove()
      closeVoucherRemove()
    }
    const stopCart = subscribeSignal(cartPage, (snapshot) => {
      if (snapshot === null) return
      const currentOwner = cartIdentity(snapshot)

      const opening = voucherOpening.get()
      if (
        opening !== null &&
        (snapshot.lines.length === 0 || currentOwner !== opening.owner)
      ) {
        closeVoucher()
      }

      const lineOpening = lineRemoveOpening.get()
      if (lineOpening !== null && currentOwner !== lineOpening.owner) {
        closeLineRemove()
      }

      const voucherRemoval = voucherRemoveOpening.get()
      if (voucherRemoval !== null && currentOwner !== voucherRemoval.owner) {
        closeVoucherRemove()
      }
    })
    const stopOwner = subscribeSignal(currentUserId, closeAll)
    const stopRotation = connection.on('sessionRotate', closeAll)

    return () => {
      stopCart()
      stopOwner()
      stopRotation()
    }
  }, [voucherOpening, lineRemoveOpening, voucherRemoveOpening])
  useLayoutEffect(() => {
    const root = surface.current
    if (!root) return

    const quantityButton = '[data-id="shop-cart-quantity"]'
    const removeLineButton = '[data-id="shop-cart-remove-line"]'
    const removeVoucherButton = '[data-id="cart-voucher-remove"]'
    return registerFocusReturnFallback(
      root,
      () => root,
      (opener) => {
        if (opener.matches(quantityButton)) {
          const snapshot = cartPage.get()
          const lineId =
            opener.closest<HTMLElement>('[data-line-id]')?.dataset.lineId
          if (snapshot === null || lineId === undefined) return null
          const owner = cartIdentity(snapshot)

          return () => {
            const current = cartPage.get()
            if (current === null || cartIdentity(current) !== owner) return null

            return root.querySelector<HTMLButtonElement>(
              `[data-line-id="${lineId}"] ${quantityButton}`,
            )
          }
        }

        if (opener.matches(removeLineButton)) {
          const snapshot = cartPage.get()
          const row = opener.closest<HTMLElement>('[data-line-id]')
          if (snapshot === null || row === null) return null
          const owner = cartIdentity(snapshot)
          const rows = Array.from(
            root.querySelectorAll<HTMLElement>('[data-line-id]'),
          )
          const focusedIndex = rows.indexOf(row)
          const neighborIds =
            focusedIndex === -1
              ? []
              : [
                  ...rows.slice(focusedIndex + 1),
                  ...rows.slice(0, focusedIndex).reverse(),
                ]
                  .map((item) => item.dataset.lineId)
                  .filter((id): id is string => id !== undefined)

          return () => {
            const current = cartPage.get()
            if (current === null || cartIdentity(current) !== owner) return null

            for (const neighborId of neighborIds) {
              const target = root.querySelector<HTMLButtonElement>(
                `[data-line-id="${neighborId}"] ${removeLineButton}`,
              )
              if (target !== null) return target
            }

            return (
              root.querySelector<HTMLButtonElement>(removeLineButton) ??
              root.querySelector<HTMLAnchorElement>(
                '[data-id="shop-cart-go-shopping"]',
              )
            )
          }
        }

        if (opener.matches(removeVoucherButton)) {
          const snapshot = cartPage.get()
          if (snapshot === null) return null
          const owner = cartIdentity(snapshot)

          return () => {
            const current = cartPage.get()
            if (current === null || cartIdentity(current) !== owner) return null

            return (
              root.querySelector<HTMLButtonElement>(
                '[data-id="cart-voucher-apply-open"]',
              ) ??
              root.querySelector<HTMLAnchorElement>(
                '[data-id="shop-cart-go-shopping"]',
              )
            )
          }
        }

        return null
      },
    )
  }, [])

  function hasOpenModal(): boolean {
    return (
      edit.opened.get() ||
      voucherOpening.get() !== null ||
      lineRemoveOpening.get() !== null ||
      voucherRemoveOpening.get() !== null
    )
  }

  function openEdit(lineId: number): void {
    if (hasOpenModal()) return

    edit.open(lineId)
  }

  function openVoucher(): void {
    const snapshot = readVoucherCart()
    if (hasOpenModal() || snapshot === null) return

    voucherOpening.set({
      id: ++nextVoucherId.current,
      owner: cartIdentity(snapshot),
    })
  }

  function openRemoveLine(lineId: number): void {
    const snapshot = readAcceptedCart()
    if (hasOpenModal() || snapshot === null) return

    const line = snapshot.lines.find((row) => row.lineId === lineId)
    if (line === undefined) return

    lineRemoveOpening.set({
      id: ++nextLineRemoveId.current,
      owner: cartIdentity(snapshot),
      line,
    })
  }

  function openRemoveVoucher(): void {
    const snapshot = readAcceptedCart()
    if (
      hasOpenModal() ||
      snapshot === null ||
      snapshot.lines.length === 0 ||
      snapshot.voucher === null
    ) {
      return
    }

    voucherRemoveOpening.set({
      id: ++nextVoucherRemoveId.current,
      owner: cartIdentity(snapshot),
      voucher: snapshot.voucher,
    })
  }

  function voucherOwnerKind(opening: CartVoucherOpening): CartOwnerKind | null {
    const snapshot = readVoucherCart()
    if (
      voucherOpening.get() !== opening ||
      snapshot === null ||
      cartIdentity(snapshot) !== opening.owner
    ) {
      return null
    }

    return snapshot.userId === null ? 'guest' : 'account'
  }

  return (
    <>
      <section ref={surface} aria-label="Cart" tabIndex={-1}>
        {cart === null ? (
          <>
            <span className="visually-hidden" role="status">
              Loading cart…
            </span>
            <CartSkeleton />
          </>
        ) : (
          <CartContents
            cart={cart}
            onEdit={openEdit}
            onApplyVoucher={openVoucher}
            onRemoveLine={openRemoveLine}
            onRemoveVoucher={openRemoveVoucher}
          />
        )}
      </section>
      {opened && <CartQuantityEditModal edit={edit} />}
      {/* Release modal focus after the cart has removed an obsolete opener. */}
      <Fragment>
        {voucher !== null && (
          <CartVoucherApplyModal
            key={voucher.id}
            readOwnerKind={() => voucherOwnerKind(voucher)}
            onClose={() => {
              if (voucherOpening.get() === voucher) voucherOpening.set(null)
            }}
          />
        )}
        {lineRemove !== null && (
          <CartLineRemoveModal
            key={lineRemove.id}
            cart={cart}
            owner={lineRemove.owner}
            initialLine={lineRemove.line}
            readCart={readAcceptedCart}
            onClose={() => {
              if (lineRemoveOpening.get() === lineRemove) {
                lineRemoveOpening.set(null)
              }
            }}
          />
        )}
        {voucherRemove !== null && (
          <CartVoucherRemoveModal
            key={voucherRemove.id}
            cart={cart}
            owner={voucherRemove.owner}
            initialVoucher={voucherRemove.voucher}
            readCart={readAcceptedCart}
            onClose={() => {
              if (voucherRemoveOpening.get() === voucherRemove) {
                voucherRemoveOpening.set(null)
              }
            }}
          />
        )}
      </Fragment>
    </>
  )
}
