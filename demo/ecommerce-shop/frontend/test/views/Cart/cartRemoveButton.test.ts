// @vitest-environment happy-dom

import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_ERROR,
  bindPageTurn,
  hilosToasts,
  ingest,
  parseSignalValue,
  type ConnectionState,
  type HilosConnection,
  type HilosConnectionEventMap,
  type HilosRouter,
  type SignalEnvelope,
  type Unsubscribe,
} from '@hilos/core/base'
import { HilosTakeoverViewOnlyContext } from '@hilos/react/base'
import { act, createElement } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, assert, expect, it, vi } from 'vitest'

import { currentUserId, scopes } from '../../../src/bootstrap/session.js'
import { formatMoney } from '../../../src/money/money.js'
import { PAGE_CART, PAGE_MAIN } from '../../../src/pages/keys.js'
import type { CartLine } from '../../../src/types/Cart.js'
import Cart from '../../../src/views/Cart/Cart.js'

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
  const { ScopeManager, bindSessionScope, sessionUserId } =
    await import('@hilos/core/base')
  const scopes = new ScopeManager()
  bindSessionScope(wire.connection as unknown as HilosConnection, scopes)
  return {
    scopes,
    currentUserId: sessionUserId(scopes),
  }
})

const firstLine: CartLine = {
  lineId: 19,
  productId: 7,
  slug: 'pine-bark',
  name: 'Pine bark',
  kind: 'stock',
  pictureUrl: '/pictures/pine-bark.webp',
  price: 12000,
  quantity: 1,
  availableQuantity: 2,
  lineTotal: '12000',
}
const unavailableLine: CartLine = {
  ...firstLine,
  lineId: 20,
  productId: 8,
  slug: 'moss',
  name: 'Moss',
  availableQuantity: 0,
  lineTotal: '0',
}
const lastLine: CartLine = {
  ...firstLine,
  lineId: 21,
  productId: 9,
  slug: 'garden-pot',
  name: 'Garden pot',
}

const sendAction = vi.mocked(wire.connection.sendAction)
const leaveListeners = new Set<() => void>()
const router = {
  onLeave(listener: () => void): () => void {
    leaveListeners.add(listener)
    return () => leaveListeners.delete(listener)
  },
} as unknown as HilosRouter
let root: Root | undefined
let releasePageTurn: Unsubscribe | undefined

afterEach(async () => {
  await act(async () => {
    root?.unmount()
    releasePageTurn?.()
    releasePageTurn = undefined
    wire.changeState('disconnected')
    scopes.openPage(PAGE_MAIN)
    wire.changeState('connected')
  })
  root = undefined
  document.body.replaceChildren()
  hilosToasts.clear()
  sendAction.mockClear()
  vi.unstubAllGlobals()
})

function leavePage(): void {
  for (const listener of [...leaveListeners]) listener()
}

function handshake(userId: number | null): void {
  const data = {
    data: { accountStanding: null, accessLossReason: null },
    entities: {
      currentUser: userId === null ? null : { id: userId, name: 'Buyer' },
    },
  }
  wire.emit('projectSignal', {
    kind: 'project',
    type: SIGNAL_HANDSHAKE_RESPONSE,
    data,
    envelope: { type: SIGNAL_HANDSHAKE_RESPONSE, data },
  })
}

function answer(
  lines: CartLine[],
  itemsTotal: string,
  options?: { userId?: number | null; guestCartKey?: string | null },
): void {
  const userId = options?.userId ?? currentUserId.get()
  const guestCartKey =
    options?.guestCartKey ?? (userId === null ? 'guest-cart' : null)
  ingest(scopes.page()!, {
    data: {
      cart: {
        userId,
        guestCartKey,
        lines,
        itemsTotal,
        voucher: null,
        total: itemsTotal,
      },
    },
  })
}

async function mountCart(
  userId: number | null,
  lines: CartLine[],
  itemsTotal: string,
  lookOnly = false,
): Promise<void> {
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  releasePageTurn?.()
  releasePageTurn = undefined
  handshake(userId)
  releasePageTurn = bindPageTurn(
    router,
    scopes,
    wire.connection as unknown as HilosConnection,
  )
  scopes.openPage(PAGE_CART)
  answer(lines, itemsTotal)

  const container = document.body.appendChild(document.createElement('div'))
  root = createRoot(container)
  await act(async () =>
    root!.render(
      createElement(
        HilosTakeoverViewOnlyContext.Provider,
        { value: lookOnly },
        createElement(Cart),
      ),
    ),
  )
}

function removeButton(name: string): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    `button[aria-label="Remove ${name}"]`,
  )
}

function dialog(): HTMLElement | null {
  return document.querySelector<HTMLElement>(
    '[role="dialog"][aria-label="Remove from cart?"]',
  )
}

function confirmButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="shop-cart-remove-line-confirm"]',
  )
}

function cancelButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="shop-cart-remove-line-cancel"]',
  )
}

function reply(frame: SignalEnvelope): void {
  const result = parseSignalValue(frame)
  assert(result.ok)
  const { signal } = result
  assert(signal.kind === 'actionSuccess' || signal.kind === 'actionError')
  wire.emit(signal.kind, signal)
}

function succeed(call: number): void {
  const [action, , requestId] = sendAction.mock.calls[call]
  reply({
    type: 'action_success',
    requestId,
    data: { action },
  })
}

it('opens a confirmation dialog without sending, reserves notice space, and returns focus on Cancel or Escape', async () => {
  await mountCart(null, [firstLine, unavailableLine, lastLine], '24000')
  const unavailable = removeButton(unavailableLine.name)!
  expect(unavailable.type).toBe('button')
  expect(unavailable.querySelector('i')?.getAttribute('aria-hidden')).toBe(
    'true',
  )
  expect(unavailable.closest('li')?.textContent).toContain('Out of stock')

  await act(async () => unavailable.click())
  expect(sendAction).not.toHaveBeenCalled()

  const modal = dialog()
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain(
    `Remove ${unavailableLine.name} from your cart?`,
  )
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone-slot"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone-idle"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()
  expect(document.activeElement).toBe(modal)

  await act(async () => cancelButton()!.click())
  expect(dialog()).toBeNull()
  expect(sendAction).not.toHaveBeenCalled()
  expect(document.activeElement).toBe(unavailable)

  await act(async () => unavailable.click())
  expect(dialog()).not.toBeNull()
  await act(async () => {
    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
  })
  expect(dialog()).toBeNull()
  expect(sendAction).not.toHaveBeenCalled()
  expect(document.activeElement).toBe(unavailable)

  // A second opener click while a cart dialog is open does not open another dialog.
  await act(async () => unavailable.click())
  await act(async () => removeButton(firstLine.name)!.click())
  expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1)
  expect(dialog()?.textContent).toContain(unavailableLine.name)
  await act(async () => cancelButton()!.click())
  expect(dialog()).toBeNull()
})

it('sends once, stays busy through an early snapshot, and restores focus in either reply order', async () => {
  await mountCart(null, [firstLine, unavailableLine, lastLine], '24000')
  const unavailable = removeButton(unavailableLine.name)!
  const first = removeButton(firstLine.name)!
  const last = removeButton(lastLine.name)!

  // Order 1: action_success arrives before the updated cart snapshot.
  await act(async () => unavailable.click())
  const confirm = confirmButton()!
  const cancel = cancelButton()!
  await act(async () => {
    confirm.click()
    confirm.click()
  })
  expect(sendAction).toHaveBeenCalledExactlyOnceWith(
    'cart_remove_line',
    { lineId: unavailableLine.lineId, ownerKind: 'guest' },
    expect.any(String),
  )
  expect(confirm.disabled).toBe(false)
  expect(confirm.getAttribute('aria-busy')).toBe('true')
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(cancel.disabled).toBe(true)
  expect(dialog()).not.toBeNull()

  // Escape does not dismiss while busy.
  await act(async () => {
    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
  })
  expect(dialog()).not.toBeNull()

  await act(async () => succeed(0))
  expect(dialog()).toBeNull()
  expect(removeButton(unavailableLine.name)).toBe(unavailable)
  expect(document.activeElement).toBe(unavailable)
  expect(hilosToasts.toasts.get()).toEqual([])

  await act(async () => answer([firstLine, lastLine], '24000'))
  expect(removeButton(unavailableLine.name)).toBeNull()
  const total = document.querySelector('[data-id="shop-cart-total"]')
  expect(total?.textContent).toBe(formatMoney('24000'))
  expect(document.activeElement).toBe(last)

  // Order 2: updated cart snapshot arrives before action_success.
  await act(async () => last.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(2)
  await act(async () => answer([firstLine], '12000'))
  expect(dialog()).not.toBeNull()
  expect(dialog()?.textContent).toContain(
    `Remove ${lastLine.name} from your cart?`,
  )
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()

  await act(async () => succeed(1))
  expect(dialog()).toBeNull()
  expect(document.activeElement).toBe(first)

  // Removing the last line with an early snapshot returns focus to Go shopping.
  await act(async () => first.click())
  await act(async () => confirmButton()!.click())
  await act(async () => answer([], '0'))
  expect(dialog()).not.toBeNull()
  await act(async () => succeed(2))
  expect(dialog()).toBeNull()
  const shopping = document.querySelector('[data-id="shop-cart-go-shopping"]')
  expect(shopping?.textContent).toBe('Go shopping')
  expect(document.activeElement).toBe(shopping)
})

it('shows server refusal inside the dialog without a toast, allows retry, and resumes watching target after refusal', async () => {
  await mountCart(15, [firstLine, lastLine], '24000')
  const first = removeButton(firstLine.name)!
  const reason = 'This cart item cannot be removed right now.'

  await act(async () => first.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledExactlyOnceWith(
    'cart_remove_line',
    { lineId: firstLine.lineId, ownerKind: 'account' },
    expect.any(String),
  )
  const [action, , requestId] = sendAction.mock.calls[0]
  await act(async () =>
    reply({
      type: SIGNAL_TYPE_ACTION_ERROR,
      requestId,
      data: { action, reason },
    }),
  )

  expect(dialog()).not.toBeNull()
  const errorRegion = document.querySelector(
    '[data-id="shop-cart-remove-line-error"]',
  )
  expect(errorRegion?.textContent).toContain(reason)
  expect(hilosToasts.toasts.get()).toEqual([])
  expect(confirmButton()?.disabled).toBe(false)
  expect(confirmButton()?.hasAttribute('aria-disabled')).toBe(false)

  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(2)
  expect(sendAction).toHaveBeenLastCalledWith(
    'cart_remove_line',
    { lineId: firstLine.lineId, ownerKind: 'account' },
    expect.any(String),
  )
  await act(async () => succeed(1))
  expect(dialog()).toBeNull()

  // After a refusal, if the line disappeared during the request, the modal sees it immediately.
  await act(async () => removeButton(lastLine.name)!.click())
  await act(async () => confirmButton()!.click())
  await act(async () => answer([firstLine], '12000'))
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()
  const [secondAction, , secondRequestId] = sendAction.mock.calls[2]
  await act(async () =>
    reply({
      type: SIGNAL_TYPE_ACTION_ERROR,
      requestId: secondRequestId,
      data: { action: secondAction, reason },
    }),
  )
  expect(dialog()).not.toBeNull()
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]')
      ?.textContent,
  ).toBe('This item is no longer in your cart.')
  expect(confirmButton()?.disabled).toBe(true)
  await act(async () => cancelButton()!.click())
  expect(dialog()).toBeNull()
})

it('keeps the dialog open when the line disappears elsewhere, disables confirm natively, keeps deleted sticky, and moves focus to Cancel', async () => {
  await mountCart(null, [firstLine, lastLine], '24000')
  const first = removeButton(firstLine.name)!
  const last = removeButton(lastLine.name)!

  await act(async () => first.click())
  const confirm = confirmButton()!
  const cancel = cancelButton()!
  confirm.focus()
  expect(document.activeElement).toBe(confirm)

  await act(async () => answer([lastLine], '12000'))
  expect(dialog()).not.toBeNull()
  const gone = document.querySelector('[data-id="shop-cart-remove-line-gone"]')
  expect(gone?.textContent).toBe('This item is no longer in your cart.')
  expect(confirm.disabled).toBe(true)
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(confirm.textContent).toBe('Remove')
  expect(confirm.getAttribute('aria-describedby')).toBe(
    'shop-cart-remove-line-gone',
  )
  expect(
    document.getElementById('shop-cart-remove-line-gone')?.textContent,
  ).toContain('This item is no longer in your cart.')
  expect(document.activeElement).toBe(cancel)

  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()

  // Returning the line (even renamed) does not revive the button or downgrade deleted to conflict.
  await act(async () =>
    answer([{ ...firstLine, name: 'Aged pine bark' }, lastLine], '24000'),
  )
  expect(confirm.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]')
      ?.textContent,
  ).toBe('This item is no longer in your cart.')

  await act(async () => answer([lastLine], '12000'))
  await act(async () => cancel.click())
  expect(dialog()).toBeNull()
  expect(document.activeElement).toBe(last)
})

it('ignores non-named edits, keeps snapshot on rename with sticky conflict, and lets deleted outrank conflict', async () => {
  await mountCart(null, [firstLine, lastLine], '24000')
  await act(async () => removeButton(firstLine.name)!.click())
  const confirm = confirmButton()!
  const cancel = cancelButton()!
  expect(dialog()?.textContent).toContain('Remove Pine bark from your cart?')

  // Changing quantity, price, or availability does not disable confirm.
  await act(async () =>
    answer(
      [
        {
          ...firstLine,
          quantity: 2,
          price: 15000,
          availableQuantity: 5,
          lineTotal: '30000',
        },
        lastLine,
      ],
      '42000',
    ),
  )
  expect(confirm.disabled).toBe(false)
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()

  // Renaming keeps the opening snapshot, disables confirm, shows conflict, and moves focus to Cancel.
  confirm.focus()
  expect(document.activeElement).toBe(confirm)
  await act(async () =>
    answer([{ ...firstLine, name: 'Aged pine bark' }, lastLine], '24000'),
  )
  expect(dialog()?.textContent).toContain('Remove Pine bark from your cart?')
  expect(dialog()?.textContent).not.toContain('Aged pine bark')
  expect(confirm.disabled).toBe(true)
  expect(confirm.getAttribute('aria-disabled')).toBe('true')
  expect(confirm.textContent).toBe('Remove')
  expect(confirm.getAttribute('aria-describedby')).toBe(
    'shop-cart-remove-line-gone',
  )
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]')
      ?.textContent,
  ).toBe('This item changed. Close this window and confirm again.')
  expect(document.activeElement).toBe(cancel)

  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()

  // Restoring the original name does not revive the button in this opening.
  await act(async () => answer([firstLine, lastLine], '24000'))
  expect(confirm.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]')
      ?.textContent,
  ).toBe('This item changed. Close this window and confirm again.')

  // Deletion outranks conflict.
  await act(async () => answer([lastLine], '12000'))
  expect(confirm.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]')
      ?.textContent,
  ).toBe('This item is no longer in your cart.')

  await act(async () => cancel.click())
  expect(dialog()).toBeNull()
})

it('handles reconnect, closes on guestCartKey, owner, or session change including in flight, and respects look-only', async () => {
  await mountCart(null, [firstLine, lastLine], '24000')
  await act(async () => removeButton(firstLine.name)!.click())
  const confirm = confirmButton()!
  const cancel = cancelButton()!
  confirm.focus()
  expect(document.activeElement).toBe(confirm)

  // Reconnect drops cartPage to null without a false notice and disables confirm.
  await act(async () => wire.changeState('reconnecting'))
  expect(dialog()).not.toBeNull()
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()
  expect(confirm.disabled).toBe(true)
  expect(document.activeElement).toBe(cancel)
  await act(async () => confirm.click())
  expect(sendAction).not.toHaveBeenCalled()

  // Returning with the same owner and unchanged name re-enables confirm.
  await act(async () => {
    wire.changeState('connected')
    answer([firstLine, lastLine], '24000')
  })
  expect(confirm.disabled).toBe(false)
  expect(confirm.hasAttribute('aria-disabled')).toBe(false)
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-gone"]'),
  ).toBeNull()

  // Changing guestCartKey closes the dialog while idle.
  await act(async () =>
    answer([firstLine, lastLine], '24000', { guestCartKey: 'guest-cart-2' }),
  )
  expect(dialog()).toBeNull()

  // Changing guestCartKey also closes the dialog while removal is in flight.
  await act(async () => removeButton(firstLine.name)!.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(1)
  expect(confirmButton()?.getAttribute('aria-busy')).toBe('true')
  await act(async () =>
    answer([firstLine, lastLine], '24000', { guestCartKey: 'guest-cart-3' }),
  )
  expect(dialog()).toBeNull()
  await act(async () => succeed(0))
  expect(dialog()).toBeNull()

  // Session rotation closes the dialog via hilosPageTurn; reconnect resumes accepting snapshots.
  await act(async () => removeButton(firstLine.name)!.click())
  expect(dialog()).not.toBeNull()
  await act(async () =>
    wire.emit('sessionRotate', { ticket: 'ticket', cookieName: 'cookie' }),
  )
  expect(dialog()).toBeNull()
  await act(async () => {
    wire.changeState('reconnecting')
    wire.changeState('connected')
    handshake(null)
    answer([firstLine, lastLine], '24000', { guestCartKey: 'guest-cart-3' })
  })

  // Changing the person behind the session closes the dialog via hilosPageTurn,
  // including while removal is in flight.
  await act(async () => removeButton(firstLine.name)!.click())
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(2)
  expect(dialog()).not.toBeNull()
  await act(async () => handshake(42))
  expect(dialog()).toBeNull()
  await act(async () => succeed(1))
  expect(dialog()).toBeNull()

  // Look-only mode blocks confirmation.
  await act(async () => root?.unmount())
  root = undefined
  document.body.replaceChildren()
  await mountCart(15, [firstLine], '12000', true)
  await act(async () => removeButton(firstLine.name)!.click())
  expect(dialog()).not.toBeNull()
  expect(confirmButton()?.disabled).toBe(true)
  await act(async () => confirmButton()!.click())
  expect(sendAction).toHaveBeenCalledTimes(2)
})

it('isolates a late action_error and action_success from an earlier opening after close and reopen', async () => {
  await mountCart(null, [firstLine, lastLine], '24000')

  // Opening 1 sends a removal, closes on a page turn while in flight, and
  // opening 2 opens on the same line before opening 1's refusal arrives.
  await act(async () => removeButton(firstLine.name)!.click())
  await act(async () => confirmButton()!.click())
  const [firstAction, , firstRequestId] = sendAction.mock.calls[0]
  await act(async () => leavePage())
  expect(dialog()).toBeNull()

  await act(async () => removeButton(firstLine.name)!.click())
  expect(dialog()?.textContent).toContain('Remove Pine bark from your cart?')
  expect(confirmButton()?.disabled).toBe(false)
  expect(confirmButton()?.getAttribute('aria-busy')).toBeNull()

  const staleReason = 'Stale line removal refusal from previous opening.'
  await act(async () =>
    reply({
      type: SIGNAL_TYPE_ACTION_ERROR,
      requestId: firstRequestId,
      data: { action: firstAction, reason: staleReason },
    }),
  )
  expect(dialog()).not.toBeNull()
  expect(dialog()?.textContent).toContain('Remove Pine bark from your cart?')
  expect(
    document.querySelector('[data-id="shop-cart-remove-line-error"]')
      ?.textContent,
  ).not.toContain(staleReason)
  expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()
  expect(confirmButton()?.disabled).toBe(false)
  expect(confirmButton()?.getAttribute('aria-busy')).toBeNull()
  expect(
    hilosToasts.toasts
      .get()
      .map(({ message, severity }) => ({ message, severity })),
  ).toEqual([{ message: staleReason, severity: 'error' }])
  hilosToasts.clear()

  // Opening 2 sends a removal, closes on a content-owner change while in
  // flight, and opening 3 opens before opening 2's late success arrives.
  await act(async () => confirmButton()!.click())
  await act(async () =>
    answer([firstLine, lastLine], '24000', { guestCartKey: 'guest-cart-next' }),
  )
  expect(dialog()).toBeNull()

  await act(async () => removeButton(lastLine.name)!.click())
  expect(dialog()?.textContent).toContain('Remove Garden pot from your cart?')
  await act(async () => succeed(1))
  expect(dialog()).not.toBeNull()
  expect(dialog()?.textContent).toContain('Remove Garden pot from your cart?')
  expect(confirmButton()?.disabled).toBe(false)
  expect(confirmButton()?.getAttribute('aria-busy')).toBeNull()
  expect(hilosToasts.toasts.get()).toEqual([])

  // A late success from an earlier opening also leaves an in-flight new
  // opening busy until its own reply settles.
  await act(async () => confirmButton()!.click())
  await act(async () => leavePage())
  expect(dialog()).toBeNull()
  await act(async () => removeButton(lastLine.name)!.click())
  await act(async () => confirmButton()!.click())
  expect(confirmButton()?.getAttribute('aria-busy')).toBe('true')
  await act(async () => succeed(2))
  expect(dialog()).not.toBeNull()
  expect(confirmButton()?.getAttribute('aria-busy')).toBe('true')
  await act(async () => succeed(3))
  expect(dialog()).toBeNull()
})
