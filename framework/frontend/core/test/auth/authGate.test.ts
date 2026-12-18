import { describe, expect, it } from 'vitest'
import {
  authGateClosesOnPageTurn,
  createAuthGate,
} from '../../src/auth/authGate.js'
import { createModalController } from '../../src/primitives/modal.js'
import { createSignal, type WritableSignal } from '../../src/state/signal.js'
import { type PageSubscriptionError } from '../../src/protocol/pageError.js'
import {
  type PageError,
  ROUTE_NOT_FOUND_ERROR,
} from '../../src/routing/pageError.js'
import {
  SESSION_ACK_PASSWORD_CHANGED,
  SESSION_ACK_REGISTERED,
  SESSION_ACK_SIGNED_IN,
} from '../../src/session/sessionScope.js'
import { turnThePage } from '../routing/turnThePage.js'

/** A router double: a writable page-error signal plus a clear() that records. */
function fakeRouter(pageError: PageError | null = null) {
  const signal = createSignal<PageError | null>(pageError)
  let cleared = 0

  return {
    pageError: signal,
    clearPageError: (): void => {
      cleared += 1
      signal.set(null)
    },
    clearedCount: (): number => cleared,
    setError: (error: PageError | null): void => signal.set(error),
  }
}

/** An action-error source: emit() drives the gate like a connection would. */
function fakeActionErrors() {
  const listeners: Array<(signal: { errorCode?: string | undefined }) => void> =
    []

  return {
    on(
      _event: 'actionError',
      listener: (signal: { errorCode?: string | undefined }) => void,
    ): () => void {
      listeners.push(listener)

      return () => {}
    },
    emit(errorCode?: string): void {
      for (const listener of listeners) {
        listener({ errorCode })
      }
    },
  }
}

const UNAUTHORIZED: PageSubscriptionError = {
  page: 'profile',
  httpCode: 401,
  errorCode: 'unauthorized',
  title: 'Unauthorized',
  message: 'Authentication required',
}

const FORBIDDEN: PageSubscriptionError = {
  page: 'admin',
  httpCode: 403,
  errorCode: 'forbidden',
  title: 'Forbidden',
  message: 'Access forbidden',
}

function setup(pageError: PageError | null = null) {
  const router = fakeRouter(pageError)
  const currentUserId: WritableSignal<number | null> = createSignal<
    number | null
  >(null)
  const actionErrors = fakeActionErrors()
  const gate = createAuthGate({ router, currentUserId, actionErrors })

  return { router, currentUserId, actionErrors, gate }
}

describe('createAuthGate', () => {
  it('starts with the modal closed', () => {
    const { gate } = setup()
    expect(gate.modalOpen.get()).toBe(false)
  })

  it('opens the modal on requireAuth and closes it on dismiss', () => {
    const { gate } = setup()

    gate.requireAuth()
    expect(gate.modalOpen.get()).toBe(true)

    gate.dismiss()
    expect(gate.modalOpen.get()).toBe(false)
  })

  it('opens the modal on an unauthorized action error (the safety net)', () => {
    const { gate, actionErrors } = setup()

    actionErrors.emit('unauthorized')

    expect(gate.modalOpen.get()).toBe(true)
  })

  it('ignores an action error with any other code', () => {
    const { gate, actionErrors } = setup()

    actionErrors.emit('rate_limited')
    actionErrors.emit(undefined)

    expect(gate.modalOpen.get()).toBe(false)
  })

  it('clears a 401 page error when the session authenticates (resume in place)', () => {
    const { gate, router, currentUserId } = setup(UNAUTHORIZED)

    currentUserId.set(42)

    expect(router.clearedCount()).toBe(1)
    expect(router.pageError.get()).toBeNull()
    expect(gate.modalOpen.get()).toBe(false)
  })

  it('closes the modal when the session authenticates', () => {
    const { gate, currentUserId } = setup()
    gate.requireAuth()

    currentUserId.set(7)

    expect(gate.modalOpen.get()).toBe(false)
  })

  it('leaves a non-401 page error untouched on authentication', () => {
    const { router, currentUserId } = setup(FORBIDDEN)

    currentUserId.set(1)

    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(403)
  })

  it('leaves a local route miss in place when the session authenticates', () => {
    const { gate, router, currentUserId } = setup(ROUTE_NOT_FOUND_ERROR)

    currentUserId.set(42)

    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()).toBe(ROUTE_NOT_FOUND_ERROR)
    expect(gate.modalOpen.get()).toBe(false)
  })

  it('does not resume while the session stays anonymous', () => {
    const { router, currentUserId } = setup(UNAUTHORIZED)

    // A redundant null write must not trip the clear.
    currentUserId.set(null)

    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(401)
  })

  it('works without an action source (page-case only)', () => {
    const router = fakeRouter(UNAUTHORIZED)
    const currentUserId = createSignal<number | null>(null)
    const gate = createAuthGate({ router, currentUserId })

    gate.requireAuth()
    expect(gate.modalOpen.get()).toBe(true)

    currentUserId.set(9)
    expect(router.pageError.get()).toBeNull()
    expect(gate.modalOpen.get()).toBe(false)
  })
})

describe('createAuthGate with a pending ack', () => {
  function setupWithAck(pageError: PageError | null = null) {
    const router = fakeRouter(pageError)
    const currentUserId = createSignal<number | null>(null)
    const pendingAck = createSignal<string | null>(null)
    const gate = createAuthGate({ router, currentUserId, pendingAck })

    return { router, currentUserId, pendingAck, gate }
  }

  it('holds the resume while the session owes an ack', () => {
    const { gate, router, currentUserId, pendingAck } =
      setupWithAck(UNAUTHORIZED)
    gate.requireAuth()

    pendingAck.set(SESSION_ACK_REGISTERED)
    currentUserId.set(42)

    expect(gate.modalOpen.get()).toBe(true)
    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(401)
  })

  it('does not close the surface itself when the ack clears', () => {
    const { gate, router, currentUserId, pendingAck } =
      setupWithAck(UNAUTHORIZED)
    pendingAck.set(SESSION_ACK_PASSWORD_CHANGED)
    currentUserId.set(42)

    pendingAck.set(null)

    // The mark going empty is answered by the view, the only place that knows
    // whether the panel is still what the screen shows (HIL-865). The gate goes
    // through `dismiss` and nowhere else.
    expect(gate.modalOpen.get()).toBe(true)
    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(401)
  })

  it('releases the surface closed on a session that was already raised', () => {
    const { gate, router, currentUserId, pendingAck } = setupWithAck()

    // The neighbouring tab: signed in long before, so no upgrade ever landed
    // here behind a standing ack. Then a page it opens is refused, and the ack
    // the other tab earned arrives and raises the panel over it.
    currentUserId.set(42)
    router.setError(UNAUTHORIZED)
    pendingAck.set(SESSION_ACK_REGISTERED)

    gate.dismiss()

    expect(gate.modalOpen.get()).toBe(false)
    expect(router.clearedCount()).toBe(1)
    expect(router.pageError.get()).toBeNull()
  })

  it('opens the surface on an ack that arrives on its own', () => {
    const { gate, pendingAck } = setupWithAck()

    pendingAck.set(SESSION_ACK_SIGNED_IN)

    expect(gate.modalOpen.get()).toBe(true)
  })

  it('resumes immediately when the session rises owing nothing', () => {
    const { gate, router, currentUserId } = setupWithAck(UNAUTHORIZED)
    gate.requireAuth()

    currentUserId.set(42)

    expect(gate.modalOpen.get()).toBe(false)
    expect(router.clearedCount()).toBe(1)
  })

  it('does not resume on an ack that clears without an upgrade behind it', () => {
    const { router, pendingAck } = setupWithAck(UNAUTHORIZED)

    pendingAck.set(SESSION_ACK_REGISTERED)
    pendingAck.set(null)

    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(401)
  })

  it('settles a held resume when the surface is dismissed by hand', () => {
    const { gate, router, currentUserId, pendingAck } =
      setupWithAck(UNAUTHORIZED)
    pendingAck.set(SESSION_ACK_REGISTERED)
    currentUserId.set(42)

    gate.dismiss()

    expect(gate.modalOpen.get()).toBe(false)
    expect(router.clearedCount()).toBe(1)
    expect(router.pageError.get()).toBeNull()
  })

  it('voids a held resume when the session goes anonymous again', () => {
    const { router, currentUserId, pendingAck } = setupWithAck(UNAUTHORIZED)
    pendingAck.set(SESSION_ACK_REGISTERED)
    currentUserId.set(42)

    // A force-logout from another device leaves the ack standing.
    currentUserId.set(null)
    pendingAck.set(null)

    expect(router.clearedCount()).toBe(0)
    expect(router.pageError.get()?.httpCode).toBe(401)
  })
})

describe('the sign-in modal on a page turn', () => {
  /**
   * The gate behind a modal wired the way the three views wire it: the gate's
   * predicate decides which turns close it, and its close path is dismiss.
   *
   * @param pageError The page's error when the gate is made.
   */
  function setupModal(pageError: PageError | null = null) {
    const router = fakeRouter(pageError)
    const currentUserId = createSignal<number | null>(null)
    const pendingAck = createSignal<string | null>(null)
    const gate = createAuthGate({ router, currentUserId, pendingAck })
    const modal = createModalController({
      closeOnPageTurn: authGateClosesOnPageTurn,
      onClose: () => gate.dismiss(),
    })
    /** Open the surface the way a view does: the gate opens, then the modal follows. */
    const open = (raise: () => void): void => {
      raise()
      modal.reset()
    }

    return { router, currentUserId, pendingAck, gate, modal, open }
  }

  it('closes on leaving the page as a dismiss', () => {
    const { gate, modal, open } = setupModal()
    open(() => gate.requireAuth())

    turnThePage('leave')

    expect(gate.modalOpen.get()).toBe(false)
    modal.release()
  })

  it('plays a held resume out when the page is left over an ack', () => {
    const { gate, modal, open, router, currentUserId, pendingAck } =
      setupModal(UNAUTHORIZED)
    open(() => gate.requireAuth())
    pendingAck.set(SESSION_ACK_SIGNED_IN)
    currentUserId.set(42)

    turnThePage('leave')

    expect(gate.modalOpen.get()).toBe(false)
    expect(router.clearedCount()).toBe(1)
    modal.release()
  })

  it('keeps the ack panel through the sign-in that owes it', () => {
    const { gate, modal, open, currentUserId, pendingAck } = setupModal()
    open(() => gate.requireAuth())

    pendingAck.set(SESSION_ACK_REGISTERED)
    currentUserId.set(42)
    turnThePage('person')

    expect(gate.modalOpen.get()).toBe(true)
    modal.release()
  })

  it('stays open through a sign-out and a new session key', () => {
    const { gate, modal, open, currentUserId } = setupModal()
    open(() => gate.requireAuth())

    turnThePage('session')
    currentUserId.set(null)
    turnThePage('person')

    expect(gate.modalOpen.get()).toBe(true)
    modal.release()
  })

  it('keeps the ack panel another tab of the session raised through its turns', () => {
    const { gate, modal, open, currentUserId, pendingAck } = setupModal()
    open(() => pendingAck.set(SESSION_ACK_SIGNED_IN))
    expect(gate.modalOpen.get()).toBe(true)

    turnThePage('session')
    currentUserId.set(42)
    turnThePage('person')

    expect(gate.modalOpen.get()).toBe(true)
    modal.release()
  })
})
