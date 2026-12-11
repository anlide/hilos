// @vitest-environment happy-dom

import {
  SIGNAL_TYPE_ACTION_ERROR,
  createSignal,
  hilosToasts,
  parseSignalValue,
  type ConnectionState,
  type HilosConnection,
  type HilosConnectionEventMap,
  type SignalEnvelope,
} from '@hilos/core/base'
import { HilosTakeoverViewOnlyContext } from '@hilos/react/base'
import { act, createElement, type ReactNode } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, assert, expect, it, vi } from 'vitest'

import { currentUserId, scopes } from '../../../src/bootstrap/session.js'
import { PAGE_CART } from '../../../src/pages/keys.js'
import { type CartSnapshot } from '../../../src/types/Cart.js'
import Cart from '../../../src/views/Cart/Cart.js'
import { CART_REMOVE_VOUCHER } from '../../../src/views/Cart/cartActions.js'

const wire = vi.hoisted(() => {
  const listeners = new Map<
    keyof HilosConnectionEventMap,
    Set<(data: never) => void>
  >()
  let state: ConnectionState = 'connected'
  const connection: Pick<HilosConnection, 'on' | 'sendAction' | 'state'> = {
    get state() {
      return state
    },
    on(event, listener) {
      const handlers = listeners.get(event) ?? new Set<(data: never) => void>()
      listeners.set(event, handlers)
      handlers.add(listener)
      return () => handlers.delete(listener)
    },
    sendAction: vi.fn<HilosConnection['sendAction']>(() => true),
  }
  function emit<K extends keyof HilosConnectionEventMap>(
    event: K,
    data: HilosConnectionEventMap[K],
  ): void {
    listeners.get(event)?.forEach((listener) => listener(data as never))
  }
  return {
    connection,
    emit,
    changeState(next: ConnectionState) {
      state = next
      emit('state', next)
    },
  }
})

vi.mock('../../../src/bootstrap/connection.js', async () => {
  const { ActionLifecycle } = await import('@hilos/core/base')
  return {
    connection: wire.connection,
    actions: new ActionLifecycle(wire.connection),
  }
})

vi.mock('../../../src/bootstrap/session.js', async () => {
  const { ScopeManager, createSignal } = await import('@hilos/core/base')
  return {
    scopes: new ScopeManager(),
    currentUserId: createSignal<number | null>(null),
  }
})

const guest: CartSnapshot = {
  userId: null,
  guestCartKey: 'guest-cart',
  lines: [
    {
      lineId: 19,
      productId: 7,
      slug: 'pine-bark',
      name: 'Pine bark',
      kind: 'stock',
      pictureUrl: '/pictures/pine-bark.webp',
      price: 1000,
      quantity: 1,
      availableQuantity: 4,
      lineTotal: '1000',
    },
  ],
  itemsTotal: '1000',
  voucher: { id: 25, code: 'SAVE25', active: true, discount: '250' },
  total: '750',
}

const sendAction = vi.mocked(wire.connection.sendAction)
const firstProof = 'a'.repeat(64)
const nextProof = 'b'.repeat(64)
let root: Root | undefined

afterEach(async () => {
  await act(async () => {
    root?.unmount()
    wire.changeState('disconnected')
    scopes.dropPage()
    wire.changeState('connected')
  })
  root = undefined
  document.body.replaceChildren()
  hilosToasts.clear()
  sendAction.mockClear()
  vi.unstubAllGlobals()
})

function answer(cart: CartSnapshot, proof: string | null = firstProof): void {
  scopes.page()!.data.set('cart', cart, proof ?? undefined)
}

async function mountCart(
  cart: CartSnapshot,
  lookOnly = false,
  proof: string | null = firstProof,
): Promise<void> {
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  const person = currentUserId as ReturnType<typeof createSignal<number | null>>
  person.set(cart.userId)
  scopes.openPage(PAGE_CART)
  const view: ReactNode = createElement(
    HilosTakeoverViewOnlyContext.Provider,
    { value: lookOnly },
    createElement(Cart),
  )
  root = createRoot(document.body.appendChild(document.createElement('div')))
  await act(async () => {
    answer(cart, proof)
    root!.render(view)
  })
}

function removeButton(): HTMLButtonElement | null {
  return document.querySelector('button[aria-label="Remove voucher"]')
}

function dialog(): HTMLElement | null {
  return document.querySelector<HTMLElement>(
    '[role="dialog"][aria-label="Remove voucher?"]',
  )
}

function confirmButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="cart-voucher-remove-confirm"]',
  )
}

function cancelButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="cart-voucher-remove-cancel"]',
  )
}

function reply(frame: SignalEnvelope): void {
  const result = parseSignalValue(frame)
  assert(result.ok)
  const { signal } = result
  assert(signal.kind === 'actionSuccess' || signal.kind === 'actionError')
  wire.emit(signal.kind, signal)
}

function succeed(requestId: string | undefined): void {
  reply({
    type: 'action_success',
    requestId,
    data: { action: CART_REMOVE_VOUCHER },
  })
}

it('opens a confirmation dialog without sending and returns focus on Cancel or Escape', async () => {
  await mountCart(guest)
  const remove = removeButton()!
  expect(remove.type).toBe('button')
  expect(remove.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')

  await act(async () => remove.click())
  expect(sendAction).not.toHaveBeenCalled()

  const modal = dialog()
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Remove voucher SAVE25 from your cart?')
  expect(document.activeElement).toBe(modal)

  await act(async () => cancelButton()!.click())
  expect(dialog()).toBeNull()
  expect(sendAction).not.toHaveBeenCalled()
  expect(document.activeElement).toBe(remove)

  await act(async () => remove.click())
  expect(dialog()).not.toBeNull()
  await act(async () => {
    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
  })
  expect(dialog()).toBeNull()
  expect(sendAction).not.toHaveBeenCalled()
  expect(document.activeElement).toBe(remove)

  // Clicking another opener while a cart dialog is open does not open a second dialog.
  await act(async () => remove.click())
  await act(async () =>
    document
      .querySelector<HTMLButtonElement>('[data-id="cart-voucher-apply-open"]')!
      .click(),
  )
  expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1)
  await act(async () => cancelButton()!.click())
  expect(dialog()).toBeNull()
})

it('sends once with proof, closes only on action_success, and restores focus in either reply order', async () => {
  await mountCart(guest)
  const remove = removeButton()!
  const apply = document.querySelector('[data-id="cart-voucher-apply-open"]')
  const total = document.querySelector('[data-id="shop-cart-total"]')

  // Order 1: action_success arrives before the updated cart snapshot.
  await act(async () => remove.click())
  const confirm = confirmButton()!
  const cancel = cancelButton()!
  await act(async () => {
    confirm.click()
    confirm.click()
  })
  expect(sendAction).toHaveBeenCalledExactlyOnceWith(
    CART_REMOVE_VOUCHER,
    { expectedVoucherId: 25, ownerKind: 'guest' },
    expect.any(String),
    firstProof,
  )
  expect(confirm.getAttribute('aria-busy')).toBe('true')
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(cancel.disabled).toBe(true)

  await act(async () => succeed('unrelated-request'))
  expect(dialog()).not.toBeNull()
  expect(confirm.getAttribute('aria-busy')).toBe('true')

  await act(async () => succeed(sendAction.mock.calls[0][2]))
  expect(dialog()).toBeNull()
  expect(removeButton()).toBe(remove)
  expect(total?.textContent).toBe('₴7.50')
  expect(apply?.textContent).toBe('Apply another voucher')
  expect(document.activeElement).toBe(remove)

  await act(async () => answer({ ...guest, voucher: null, total: '1000' }))
  expect(removeButton()).toBeNull()
  expect(total?.textContent).toBe('₴10')
  expect(apply?.textContent).toBe('Apply voucher')
  expect(document.activeElement).toBe(apply)

  // Order 2: updated cart snapshot removes voucher before action_success.
  await act(async () => answer(guest, nextProof))
  await act(async () => removeButton()!.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenLastCalledWith(
    CART_REMOVE_VOUCHER,
    { expectedVoucherId: 25, ownerKind: 'guest' },
    expect.any(String),
    nextProof,
  )
  await act(async () =>
    answer({ ...guest, voucher: null, total: '1000' }, nextProof),
  )
  expect(dialog()).not.toBeNull()
  expect(
    document.querySelector('[data-id="cart-voucher-remove-gone"]'),
  ).toBeNull()

  await act(async () => succeed(sendAction.mock.calls[1][2]))
  expect(dialog()).toBeNull()
  expect(document.activeElement).toBe(
    document.querySelector('[data-id="cart-voucher-apply-open"]'),
  )

  // Order 2 with an empty cart: returns focus to Go shopping.
  await act(async () => answer(guest, firstProof))
  await act(async () => removeButton()!.click())
  await act(async () => confirmButton()!.click())
  await act(async () =>
    answer({ ...guest, lines: [], voucher: null, itemsTotal: '0', total: '0' }),
  )
  expect(dialog()).not.toBeNull()
  await act(async () => succeed(sendAction.mock.calls[2][2]))
  expect(dialog()).toBeNull()
  const shopping = document.querySelector('[data-id="shop-cart-go-shopping"]')
  expect(shopping?.textContent).toBe('Go shopping')
  expect(document.activeElement).toBe(shopping)
  expect(hilosToasts.toasts.get()).toEqual([])
})

it('shows server refusal inside the dialog without a toast and allows retry', async () => {
  const account: CartSnapshot = {
    ...guest,
    userId: 17,
    guestCartKey: null,
    voucher: { id: 26, code: 'OLD26', active: false, discount: '0' },
    total: '1000',
  }
  await mountCart(account)

  await act(async () => removeButton()!.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledExactlyOnceWith(
    CART_REMOVE_VOUCHER,
    { expectedVoucherId: 26, ownerKind: 'account' },
    expect.any(String),
    firstProof,
  )
  const [, , requestId] = sendAction.mock.calls[0]
  const reason = 'Could not remove the voucher right now.'
  await act(async () =>
    reply({
      type: SIGNAL_TYPE_ACTION_ERROR,
      requestId,
      data: { action: CART_REMOVE_VOUCHER, reason },
    }),
  )

  expect(dialog()).not.toBeNull()
  const errorRegion = document.querySelector(
    '[data-id="cart-voucher-remove-error"]',
  )
  expect(errorRegion?.textContent).toContain(reason)
  expect(hilosToasts.toasts.get()).toEqual([])
  expect(confirmButton()?.hasAttribute('aria-disabled')).toBe(false)

  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(2)
  expect(sendAction).toHaveBeenLastCalledWith(
    CART_REMOVE_VOUCHER,
    { expectedVoucherId: 26, ownerKind: 'account' },
    expect.any(String),
    firstProof,
  )
  await act(async () => succeed(sendAction.mock.calls[1][2]))
  expect(dialog()).toBeNull()
})

it('keeps the dialog open when the voucher is removed, replaced, or the cart empties elsewhere', async () => {
  await mountCart(guest)

  // Removed in another tab.
  await act(async () => removeButton()!.click())
  let confirm = confirmButton()!
  let cancel = cancelButton()!
  confirm.focus()
  expect(document.activeElement).toBe(confirm)

  await act(async () => answer({ ...guest, voucher: null, total: '1000' }))
  expect(dialog()).not.toBeNull()
  let gone = document.querySelector('[data-id="cart-voucher-remove-gone"]')
  expect(gone?.textContent).toBe(
    'This voucher is no longer applied to your cart.',
  )
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(confirm.tabIndex).toBe(-1)
  expect(confirm.getAttribute('aria-describedby')).toBe(gone?.id)
  expect(document.activeElement).toBe(cancel)

  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()
  await act(async () => cancel.click())
  expect(dialog()).toBeNull()
  expect(document.activeElement).toBe(
    document.querySelector('[data-id="cart-voucher-apply-open"]'),
  )

  // Replaced by a different voucher id in another tab.
  await act(async () => answer(guest))
  await act(async () => removeButton()!.click())
  confirm = confirmButton()!
  cancel = cancelButton()!
  confirm.focus()
  await act(async () =>
    answer({
      ...guest,
      voucher: { id: 99, code: 'OTHER99', active: true, discount: '100' },
      total: '900',
    }),
  )
  expect(dialog()).not.toBeNull()
  gone = document.querySelector('[data-id="cart-voucher-remove-gone"]')
  expect(gone?.textContent).toBe(
    'This voucher is no longer applied to your cart.',
  )
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(confirm.tabIndex).toBe(-1)
  expect(document.activeElement).toBe(cancel)
  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()
  await act(async () => cancel.click())
  expect(dialog()).toBeNull()

  // Cart becomes empty while dialog is open.
  await act(async () => answer(guest))
  await act(async () => removeButton()!.click())
  confirm = confirmButton()!
  cancel = cancelButton()!
  confirm.focus()
  await act(async () =>
    answer({ ...guest, lines: [], voucher: null, itemsTotal: '0', total: '0' }),
  )
  expect(dialog()).not.toBeNull()
  gone = document.querySelector('[data-id="cart-voucher-remove-gone"]')
  expect(gone?.textContent).toBe('Your cart is now empty.')
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(confirm.tabIndex).toBe(-1)
  expect(confirm.getAttribute('aria-describedby')).toBe(gone?.id)
  expect(document.activeElement).toBe(cancel)
  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()
  await act(async () => cancel.click())
  expect(dialog()).toBeNull()
  expect(document.activeElement).toBe(
    document.querySelector('[data-id="shop-cart-go-shopping"]'),
  )
})

it('updates the code, requires a fresh proof, closes on owner or session change, and respects look-only', async () => {
  await mountCart(guest, false, null)
  await act(async () => removeButton()!.click())
  expect(dialog()?.textContent).toContain(
    'Remove voucher SAVE25 from your cart?',
  )

  // Missing pageSubscriptionProof blocks confirmation without a false gone message.
  expect(
    document.querySelector('[data-id="cart-voucher-remove-gone"]'),
  ).toBeNull()
  expect(confirmButton()?.getAttribute('aria-disabled')).toBe('true')
  await act(async () => confirmButton()!.click())
  expect(sendAction).not.toHaveBeenCalled()

  // Reconnect drops cartPage to null without a false gone message, then delivers
  // a renamed code for the same voucher with a fresh proof.
  await act(async () => wire.changeState('reconnecting'))
  expect(dialog()).not.toBeNull()
  expect(
    document.querySelector('[data-id="cart-voucher-remove-gone"]'),
  ).toBeNull()
  await act(async () => {
    wire.changeState('connected')
    answer(
      {
        ...guest,
        voucher: { ...guest.voucher!, code: 'SPRING25' },
      },
      nextProof,
    )
  })
  expect(dialog()?.textContent).toContain(
    'Remove voucher SPRING25 from your cart?',
  )
  expect(confirmButton()?.hasAttribute('aria-disabled')).toBe(false)

  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledExactlyOnceWith(
    CART_REMOVE_VOUCHER,
    { expectedVoucherId: 25, ownerKind: 'guest' },
    expect.any(String),
    nextProof,
  )
  await act(async () => succeed(sendAction.mock.calls[0][2]))
  expect(dialog()).toBeNull()

  // Session rotation closes the dialog; reconnect resumes accepting snapshots.
  await act(async () => removeButton()!.click())
  expect(dialog()).not.toBeNull()
  await act(async () =>
    wire.emit('sessionRotate', { ticket: 'ticket', cookieName: 'cookie' }),
  )
  expect(dialog()).toBeNull()
  await act(async () => {
    wire.changeState('reconnecting')
    wire.changeState('connected')
    answer(guest, firstProof)
  })

  // Owner identity change closes the dialog.
  await act(async () => removeButton()!.click())
  expect(dialog()).not.toBeNull()
  await act(async () =>
    answer({ ...guest, guestCartKey: 'another-guest-cart' }, firstProof),
  )
  expect(dialog()).toBeNull()

  // Look-only mode blocks confirmation.
  await act(async () => root?.unmount())
  root = undefined
  document.body.replaceChildren()
  await mountCart(guest, true, firstProof)
  await act(async () => removeButton()!.click())
  expect(dialog()).not.toBeNull()
  expect(confirmButton()?.disabled).toBe(true)
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(1)
})
