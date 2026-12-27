// The Angular peer of react/test/HilosOAuthWaitModal.test.tsx and
// vue/src/auth/HilosOAuthWaitModal.test.ts (HIL-633, HIL-1543): the shell-mounted
// OAuth waiting modal on each leg of a link, and the one leg it can be taken back
// from. The trip is a real one started through @hilos/core with the provider
// window and the connection stubbed, because the modal reads the framework's
// module state and nothing else.
//
// The leg change is driven under one mounted modal: the exchange starts while the
// window is already open, so what is proven is the open window going busy, not a
// fresh one drawn busy.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  AUTH_ACTION_LINK_OAUTH_START,
  AUTH_OAUTH_CALLBACK_PATH,
  cancelOAuthTrip,
  createHilosAuthContext,
  createOAuthLogin,
  createSignal,
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_REASON_LINK_OK,
  OAUTH_RESULT_SIGNAL,
  ScopeManager,
  type ActionHandle,
  type ActionLifecycle,
  type AuthMethodEntry,
  type HilosConnection,
  type HilosOAuthLogin,
  type ProjectSignal,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { turnThePage } from '../../test-support/pageTurnFixtures.js'
import { HilosOAuthWaitModal } from '../src/auth/HilosOAuthWaitModal.js'

/**
 * A scope manager holding the enabled sign-in methods, the way a handshake puts
 * them in the session scope (HIL-427): the surface reads its set there.
 *
 * @param entries The enabled methods, in button order.
 */
function scopesWith(entries: readonly AuthMethodEntry[]): ScopeManager {
  const scopes = new ScopeManager()
  scopes.session.data.set('authMethods', entries)
  scopes.session.data.set('currentUser', { type: 'user', id: '7' })

  return scopes
}

/** The provider every trip here is for. */
const GITHUB = 'oauth:github'

/**
 * Find a rendered element by its `data-id`. The dialog is drawn into the
 * document, so queries are scoped to the document rather than to a fixture.
 *
 * @param id The `data-id` to look for.
 * @returns The element, or null when it is not on screen.
 */
function byId(id: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-id="${id}"]`)
}

/** The header close button of the open dialog. */
function closeButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>('[data-id="modal-close"]')
}

/** One test's wire: the bound client, its window double, and its signal feed. */
interface TripWorld {
  oauth: HilosOAuthLogin
  window: { closed: boolean }
  readonly tripId: string
  emit(type: string, data: Record<string, unknown>): void
  unbind(): void
}

/**
 * Stand up a client whose starts are accepted, whose provider window is a double
 * that records being closed rather than navigating anywhere, and whose project
 * signals the test answers by hand.
 *
 * @returns The world the tests run trips in.
 */
function tripWorld(): TripWorld {
  const listeners: Array<(signal: ProjectSignal) => void> = []
  const opened = {
    closed: false,
    close: (): void => {
      opened.closed = true
    },
    location: { replace: (): void => undefined },
  }

  const connection = {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.push(listener as unknown as (signal: ProjectSignal) => void)
      }

      return () => undefined
    },
  } as unknown as HilosConnection

  let tripId = ''
  const actions = {
    dispatch: (action: string, payload: { tripId: string }) => {
      if (action === AUTH_ACTION_LINK_OAUTH_START) tripId = payload.tripId
      return {
        requestId: 'req-1',
        loading: createSignal(false),
        done: Promise.resolve({}),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  const context = createHilosAuthContext({
    connection,
    scopes: scopesWith([
      { key: 'password', name: null },
      { key: GITHUB, name: 'GitHub' },
    ]),
    actions,
    channels: [],
  })

  vi.spyOn(window, 'open').mockImplementation(() => opened as unknown as Window)

  const oauth = createOAuthLogin(context)

  return {
    oauth,
    window: opened,
    get tripId() {
      return tripId
    },
    unbind: oauth.bindOAuthTrip(),
    emit(type, data) {
      const signal = {
        kind: 'project',
        type,
        data,
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of [...listeners]) {
        listener(signal)
      }
    },
  }
}

/**
 * Drive a trip to its exchange leg, the way a returning courier window does.
 *
 * @param world The world the trip runs in.
 * @param fixture The mounted modal, rendered again once the trip has moved.
 */
function courierReturns(
  world: TripWorld,
  fixture: ComponentFixture<HilosOAuthWaitModal>,
): void {
  const url = new URL('https://github.test/login/oauth/authorize')
  url.searchParams.set(
    'redirect_uri',
    new URL(AUTH_OAUTH_CALLBACK_PATH, window.location.origin).href,
  )
  url.searchParams.set('state', 'state-1')
  world.emit(OAUTH_AUTHORIZE_SIGNAL, {
    acceptKey: 'accept-1',
    tripId: world.tripId,
    provider: GITHUB,
    authorizeUrl: url.href,
  })
  const event = {
    data: {
      type: 'hilos.oauth.return',
      code: 'code-1',
      state: 'state-1',
      error: '',
    },
    origin: window.location.origin,
    source: world.window,
  }

  window.dispatchEvent(Object.assign(new Event('message'), event))
  fixture.detectChanges()
}

/** The mounted modal and the world its trip runs in. */
interface Linked {
  world: TripWorld
  fixture: ComponentFixture<HilosOAuthWaitModal>
}

/**
 * Mount the modal and start a link under it, leaving the trip at the provider.
 *
 * @returns The world the link runs in and the mounted modal.
 */
async function linkWaiting(): Promise<Linked> {
  const world = tripWorld()
  active = world
  const fixture = TestBed.createComponent(HilosOAuthWaitModal)
  fixture.detectChanges()

  await world.oauth.startOAuthLink(GITHUB)
  fixture.detectChanges()

  return { world, fixture }
}

let active: TripWorld | null = null

afterEach(() => {
  cancelOAuthTrip()
  active?.unbind()
  active = null
  vi.restoreAllMocks()
})

/**
 * Press a key on an element the way the browser does.
 *
 * @param target The element that has focus.
 * @param key The key name.
 */
function press(target: Element, key: string): void {
  target.dispatchEvent(
    new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }),
  )
}

const closeGestures: Array<[string, () => void]> = [
  ['the × button', () => closeButton()?.click()],
  ['Escape', () => press(byId('modal') as Element, 'Escape')],
  ['a click on the backdrop', () => (byId('modal') as HTMLElement).click()],
]

describe('HilosOAuthWaitModal', () => {
  it('shows nothing when no trip is running', () => {
    const fixture = TestBed.createComponent(HilosOAuthWaitModal)
    fixture.detectChanges()

    expect(byId('modal')).toBeNull()
  })

  it('stays out of the way of a sign-in, which has a screen of its own', async () => {
    const world = tripWorld()
    active = world
    const fixture = TestBed.createComponent(HilosOAuthWaitModal)
    fixture.detectChanges()

    await world.oauth.startOAuthLogin(GITHUB)
    fixture.detectChanges()

    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
    expect(byId('modal')).toBeNull()
  })

  it.each(closeGestures)(
    'takes the trip back on %s while the provider leg waits',
    async (_name, gesture) => {
      const { world, fixture } = await linkWaiting()

      expect(closeButton()?.disabled).toBe(false)
      expect(byId('auth-oauth-wait-cancel')).not.toBeNull()
      gesture()
      fixture.detectChanges()

      expect(world.window.closed).toBe(true)
      expect(world.oauth.trip.get()).toBeNull()
      expect(byId('modal')).toBeNull()
    },
  )

  it('turns the open window busy when the exchange starts, without remounting it', async () => {
    const { world, fixture } = await linkWaiting()
    const dialog = byId('modal')
    const close = closeButton()
    expect(close?.disabled).toBe(false)

    courierReturns(world, fixture)

    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    expect(byId('modal')).toBe(dialog)
    expect(closeButton()).toBe(close)
    expect(close?.disabled).toBe(true)
    expect(close?.getAttribute('aria-label')).toBe('Close')
    expect(byId('auth-oauth-wait-cancel')).toBeNull()
    expect(dialog?.textContent).toContain('Linking your account…')
  })

  it.each(closeGestures)(
    'keeps the trip and the window on %s while the exchange runs',
    async (_name, gesture) => {
      const { world, fixture } = await linkWaiting()
      courierReturns(world, fixture)

      gesture()
      fixture.detectChanges()

      expect(world.oauth.trip.get()?.phase).toBe('exchanging')
      expect(byId('modal')).not.toBeNull()
      expect(closeButton()?.disabled).toBe(true)
    },
  )

  it('hides on a page turn and leaves the trip and its provider window alone', async () => {
    const { world, fixture } = await linkWaiting()
    expect(byId('modal')).not.toBeNull()

    turnThePage()
    fixture.detectChanges()

    expect(byId('modal')).toBeNull()
    expect(world.window.closed).toBe(false)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it('closes the window when the exchange outcome lands', async () => {
    const { world, fixture } = await linkWaiting()
    courierReturns(world, fixture)

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: '',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_OK,
      message: null,
      email: null,
      linkToken: null,
      accountToken: null,
    })
    fixture.detectChanges()

    expect(world.oauth.trip.get()).toBeNull()
    expect(byId('modal')).toBeNull()
  })
})
