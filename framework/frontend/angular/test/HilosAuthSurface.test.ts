// The Angular peer of the HIL-955 handshake-lowering case. The file is opened
// for that one case: the rule lives in core, and this proves the surface wires
// it. The nearest neighbour is HilosMagicLinkPage.test.ts; the package's
// vitest.setup.ts already owns TestBed, so this file configures nothing extra.
// A second world rides a provider trip to the park and back (HIL-926), the peer
// of the same two cases in the Vue and React suites: where a trip that ended on
// the park lands is the surface's half of that answer.
// A third world walks the letter to its code screen (HIL-977), for the send
// line's room: the same four cases, under the same names, as in Vue and React.
import { consentTerms } from '../../core/test/legal/consentFixture.js'

import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionError,
  AUTH_ACTION_CANCEL_REGISTRATION,
  AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS,
  AUTH_ACTION_DETECT_IDENTIFIER,
  AUTH_ACTION_DISMISS_SESSION_ACK,
  AUTH_ACTION_LEGAL_CONSENT,
  AUTH_ACTION_LOGIN,
  AUTH_ACTION_OAUTH_START,
  AUTH_ACTION_REGISTER,
  AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
  AUTH_ACTION_REQUEST_PHONE_CODE,
  AUTH_CODE_REASON_CHANNEL_UNAVAILABLE,
  AUTH_CONVERGE_SIGNAL,
  AUTH_OAUTH_CALLBACK_PATH,
  AUTH_SURFACE_HEADING_ID,
  bindCodeSendProgress,
  bindPageReady,
  bindPageScope,
  bindSessionScope,
  cancelOAuthTrip,
  CODE_SEND_STATE_FAILED,
  CODE_SEND_STATE_NOT_SENT,
  CODE_SEND_STATE_QUEUED,
  CODE_SEND_STATE_SENDING,
  CODE_SEND_STATE_SENT,
  COOKIES_REFUSED_COPY,
  createHilosAuthContext,
  createHilosConnection,
  createOAuthLogin,
  createSignal,
  DEFAULT_DETECT_DEBOUNCE_MS,
  DEFAULT_SPINNER_DELAY_MS,
  dropOAuthAccount,
  MAGIC_LINK_METHOD_KEY,
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_RESULT_SIGNAL,
  OAUTH_REASON_CONSENT_REQUIRED,
  OAUTH_RETURN_MESSAGE_TYPE,
  PASSWORD_METHOD_KEY,
  ScopeManager,
  SESSION_ACK_PASSWORD_CHANGED,
  SESSION_ACK_REGISTERED,
  SIGNAL_CODE_SEND_PROGRESS,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SMS_CODE_CHANNEL,
  TELEGRAM_CODE_CHANNEL,
  type ActionHandle,
  type ActionLifecycle,
  type AuthGate,
  type AuthMethodEntry,
  type HilosAuthContext,
  type HilosConnection,
  type ProjectSignal,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { HilosAuthSurface } from '../src/auth/HilosAuthSurface.js'
import { HILOS_AUTH_GATE } from '../src/auth/hilosAuthGateToken.js'

/**
 * A scope manager holding the enabled sign-in methods, the way a handshake puts
 * them in the session scope (HIL-427): the surface reads its set there.
 *
 * @param entries The enabled methods, in button order.
 */
function scopesWith(entries: readonly AuthMethodEntry[]): ScopeManager {
  const scopes = new ScopeManager()
  scopes.session.data.set('authMethods', entries)

  return scopes
}

// The session slot the surface reads its ack from — the default of
// `sessionPendingAck`, which is what the surface asks for (sessionScope.ts).
const PENDING_ACK_SLOT = 'pendingAck'

// The session slot carrying the authentication step this session stands on (sessionScope.ts).
const PENDING_AUTH_STEP_SLOT = 'pendingAuthStep'

// The session slot the surface reads the delivery answer from (sessionScope.ts).
const CODE_DELIVERY_SLOT = 'codeDelivery'

/**
 * A surface's world: the context it draws, a gate that records dismiss, and a
 * connection that can replay a handshake_response into the listener it registered.
 *
 * @returns The mount context plus the handles each assertion reads.
 */
function surfaceWorld(): {
  context: HilosAuthContext
  dismissed: ReturnType<typeof vi.fn>
  emitProjectSignal: (signal: { type: string; data: unknown }) => void
  gate: AuthGate
} {
  const projectListeners: Array<(signal: ProjectSignal) => void> = []
  const dismissed = vi.fn()
  const connection = {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        projectListeners.push(listener as (signal: ProjectSignal) => void)
      }

      return () => undefined
    },
  } as unknown as HilosConnection
  const actions = {
    dispatch: () =>
      ({
        requestId: 'req-1',
        loading: createSignal(false),
        done: Promise.resolve({ reply: undefined }),
      }) as unknown as ActionHandle,
  } as unknown as ActionLifecycle

  return {
    dismissed,
    emitProjectSignal: (signal: { type: string; data: unknown }): void => {
      const frame = {
        kind: 'project',
        type: signal.type,
        data: signal.data,
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of projectListeners) {
        listener(frame)
      }
    },
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: dismissed,
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: 'password', name: null }]),
      actions,
      channels: [],
    }),
  }
}

/**
 * A world offering the password and the magic link, the pair the letter screen
 * needs: the lookup answers with an account that has both, so the icon shows.
 *
 * @returns The context to mount with and a gate that does nothing.
 */
function magicLinkWorld(
  dispatched?: Array<{ action: string; payload: Record<string, unknown> }>,
): { context: HilosAuthContext; gate: AuthGate } {
  const connection = {
    on: (): (() => void) => () => undefined,
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched?.push({ action, payload })
      const identifier = String(payload['identifier'] ?? '')
      const reply =
        action === AUTH_ACTION_DETECT_IDENTIFIER
          ? {
              identifier,
              normalized: identifier,
              kind: 'email',
              status: 'active',
              methods: [PASSWORD_METHOD_KEY, MAGIC_LINK_METHOD_KEY],
              registerable: [],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
            : undefined

      return {
        requestId: 'req-letter',
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: vi.fn(),
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([
        { key: 'password', name: null },
        { key: 'magic_link', name: null },
      ]),
      actions,
      channels: [],
    }),
  }
}

/**
 * A world whose lookup answers a free registrable address on the first request
 * and, on every request after it, an address this browser already holds a code
 * for or already proved — what a return to the field hears once the browser
 * registered it (HIL-651, HIL-825).
 *
 * @param returned What the lookup answers after the first request.
 * @param dispatched Optional array to log dispatches.
 * @returns The context to mount with and a gate that does nothing.
 */
function onReturnWorld(
  returned: 'pending' | 'proven',
  dispatched?: Array<{ action: string; payload: Record<string, unknown> }>,
): { context: HilosAuthContext; gate: AuthGate } {
  let answered = false
  const connection = {
    on: (): (() => void) => () => undefined,
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched?.push({ action, payload })
      const identifier = String(payload['identifier'] ?? '')
      let reply
      if (action === AUTH_ACTION_DETECT_IDENTIFIER) {
        reply = {
          identifier,
          normalized: identifier,
          kind: 'email',
          status: answered ? returned : 'none',
          methods: [],
          registerable: answered ? [] : [PASSWORD_METHOD_KEY],
          registrationBlock: null,
          signInBlock: null,
          message: null,
        }
        answered = true
      } else if (action === AUTH_ACTION_LEGAL_CONSENT) {
        reply = consentTerms()
      } else if (action === AUTH_ACTION_CANCEL_REGISTRATION) {
        answered = false
        reply = {}
      }

      return {
        requestId: 'req-proven',
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: vi.fn(),
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: 'password', name: null }]),
      actions,
      channels: [],
    }),
  }
}

/** A socket whose events drive the real connection and whose sent frames stay in order. */
function authSocket() {
  const listeners = new Map<
    string,
    Array<(event: { data?: unknown }) => void>
  >()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (data) => sent.push(JSON.parse(data as string)),
    close: () => {},
    addEventListener: (type, listener) => {
      const handlers = listeners.get(type) ?? []
      handlers.push(listener)
      listeners.set(type, handlers)
    },
  }

  return {
    socket,
    sent,
    open(): void {
      for (const listener of listeners.get('open') ?? []) listener({})
    },
    message(frame: Record<string, unknown>): void {
      for (const listener of listeners.get('message') ?? []) {
        listener({ data: JSON.stringify(frame) })
      }
    },
  }
}

/** A restored done panel on a new socket still waiting to send its page subscription. */
function doneBeforeSubscription() {
  const sockets: Array<ReturnType<typeof authSocket>> = []
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => {
      const socket = authSocket()
      sockets.push(socket)
      return socket.socket
    },
  })
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const pages = bindPageScope(connection, scopes)
  pages.subscribe('main')
  connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) pages.releaseOnSession()
  })
  const welcome = { type: 'handshake', data: { build: 'test-build' } }
  const session = {
    type: SIGNAL_HANDSHAKE_RESPONSE,
    data: {
      entities: { currentUser: { id: 1, name: 'Ada' } },
      data: {
        authMethods: [{ key: PASSWORD_METHOD_KEY, name: null }],
        pendingAck: SESSION_ACK_REGISTERED,
        accessLossReason: null,
      },
    },
  }
  connection.connect()
  const previous = sockets[0]!
  previous.open()
  previous.message(welcome)
  previous.message(session)
  expect(previous.sent).toEqual([
    { type: 'page_subscribe', page: 'main', params: {} },
  ])
  connection.close()
  connection.connect()
  const current = sockets[1]!
  current.open()
  current.message(welcome)
  const dismissed = vi.fn()

  return {
    context: createHilosAuthContext({
      connection,
      actions,
      scopes,
      channels: [],
    }),
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: dismissed,
    },
    dismissed,
    current,
    identify: (pendingAck: string = SESSION_ACK_REGISTERED) =>
      current.message({
        ...session,
        data: {
          ...session.data,
          data: { ...session.data.data, pendingAck },
        },
      }),
  }
}

/**
 * Put a send-progress frame on the SDK's session-wide line, the way the socket
 * would (HIL-826). The line is a module singleton, so the frame outlives the
 * surface and the next test has to be handed a clean one - which is what the
 * null frame in the teardown does, and what the server itself sends to take a
 * line away.
 *
 * @param state The `CODE_SEND_STATE_*` the line should report, or null for none.
 * @param detail The provider's own sentence riding the frame, or null for none.
 */
function reportSendProgress(
  state: string | null,
  detail: string | null = null,
): void {
  const listeners: ((signal: { type: string; data: unknown }) => void)[] = []
  const connection = {
    on: (_event: string, listener: (signal: never) => void) => {
      listeners.push(
        listener as unknown as (signal: {
          type: string
          data: unknown
        }) => void,
      )

      return () => undefined
    },
  } as unknown as HilosConnection
  const unbind = bindCodeSendProgress(connection)
  for (const listener of listeners) {
    listener({
      type: SIGNAL_CODE_SEND_PROGRESS,
      data: { state, channel: 'email', detail, message: null },
    })
  }
  unbind()
}

/** The provider the trip cases ride to. */
const GITHUB_PROVIDER = 'oauth:github'

/**
 * The reason the daemon ends a sign-in exchange that failed with
 * (`OAuthResultSignalData::REASON_LOGIN_FAILED`): a provider that answered 500,
 * stayed silent, cut its answer or refused the code all arrive as this one.
 */
const OAUTH_REASON_LOGIN_FAILED = 'oauth_login_failed'

/** The address the provider vouches for in the held-consent cases. */
const PROVIDER_EMAIL = 'new@example.test'

/** What the trip says when a sign-in exchange failed (oauthLogin.ts). */
const OAUTH_FAILED_MESSAGE = 'OAuth login failed. Please try again.'

/** One trip case's world: what to mount with and the doors a trip comes home by. */
interface TripWorld {
  context: HilosAuthContext
  gate: AuthGate
  /**
   * Bring the provider's return home the way the courier in the provider window
   * does.
   *
   * @param error The provider's error code, or empty for a return with a code.
   */
  courier(error: string): void
  /**
   * Deliver a project signal the way the connection would.
   *
   * @param type The signal type.
   * @param data The signal payload.
   */
  emit(type: string, data: Record<string, unknown>): void
  /** End any live trip and drop every binding and stub this world made. */
  unbind(): void
}

/** The trip world the running case stood up, for the teardown to take down. */
let activeTrip: TripWorld | null = null

/**
 * A context with the password and one provider, and core's real trip machine
 * bound to it the way boot binds it: `window.open` hands back a window double,
 * the courier's message listener is caught rather than fed a real MessageEvent
 * (whose `source` has to be a real window), and the page-ready gate the exchange
 * waits on is latched. Every action is accepted, so what ends a trip is whatever
 * the case delivers next — the same harness as core's oauthTrip spec, cut down to
 * the two endings the surface tells apart.
 *
 * @returns The world, already bound.
 */
function oauthTripWorld(): TripWorld {
  const projectListeners: Array<(signal: ProjectSignal) => void> = []
  const messageListeners: Array<(event: MessageEvent) => void> = []
  const connection = {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event !== 'projectSignal') {
        return () => undefined
      }
      const typed = listener as (signal: ProjectSignal) => void
      projectListeners.push(typed)

      return () => {
        const index = projectListeners.indexOf(typed)
        if (index >= 0) {
          projectListeners.splice(index, 1)
        }
      }
    },
  } as unknown as HilosConnection
  let dispatches = 0
  let tripId: string | null = null
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatches += 1
      if (
        action === AUTH_ACTION_OAUTH_START &&
        typeof payload.tripId === 'string'
      ) {
        tripId = payload.tripId
      }

      return {
        requestId: `req-${dispatches}`,
        loading: createSignal(false),
        done: Promise.resolve({}),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle
  const context = createHilosAuthContext({
    connection,
    scopes: scopesWith([
      { key: 'password', name: null },
      { key: GITHUB_PROVIDER, name: 'GitHub' },
    ]),
    actions,
    channels: [],
  })

  const providerWindow = {
    closed: false,
    close: (): void => {
      providerWindow.closed = true
    },
    location: { replace: (): void => undefined },
  }
  const opening = vi
    .spyOn(window, 'open')
    .mockReturnValue(providerWindow as unknown as Window)
  const realAdd = window.addEventListener.bind(window)
  const listening = vi
    .spyOn(window, 'addEventListener')
    .mockImplementation(
      (type: string, listener: unknown, options?: unknown): void => {
        if (type === 'message') {
          messageListeners.push(listener as (event: MessageEvent) => void)

          return
        }
        realAdd(
          type as keyof WindowEventMap,
          listener as EventListener,
          options as boolean,
        )
      },
    )
  const stopTrip = createOAuthLogin(context).bindOAuthTrip()
  const stopReady = bindPageReady(connection)

  const world: TripWorld = {
    context,
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: vi.fn(),
    },
    courier(error) {
      if (tripId === null) {
        throw new Error('The OAuth start did not send a trip ID.')
      }
      const state = 'state-1'
      const authorizeUrl = new URL('https://github.test/login/oauth/authorize')
      authorizeUrl.searchParams.set(
        'redirect_uri',
        new URL(AUTH_OAUTH_CALLBACK_PATH, window.location.origin).href,
      )
      authorizeUrl.searchParams.set('state', state)
      world.emit(OAUTH_AUTHORIZE_SIGNAL, {
        acceptKey: 'accept-1',
        authorizeUrl: authorizeUrl.href,
        tripId,
        provider: GITHUB_PROVIDER,
      })

      const event = {
        data: {
          type: OAUTH_RETURN_MESSAGE_TYPE,
          code: error === '' ? 'code-1' : '',
          state,
          error,
        },
        origin: window.location.origin,
        source: providerWindow,
      } as unknown as MessageEvent
      for (const listener of [...messageListeners]) {
        listener(event)
      }
    },
    emit(type, data) {
      const signal = {
        kind: 'project',
        type,
        data,
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of [...projectListeners]) {
        listener(signal)
      }
    },
    unbind() {
      cancelOAuthTrip()
      stopTrip()
      stopReady()
      opening.mockRestore()
      listening.mockRestore()
    },
  }
  // The main window answered its page long before anybody clicked a provider.
  world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
  activeTrip = world

  return world
}

/**
 * Finish a first provider sign-in while no form is open, so its proof waits in
 * the tab for the form that comes next.
 *
 * @param world The trip world to ride.
 */
async function holdProviderConsent(world: TripWorld): Promise<void> {
  const oauth = createOAuthLogin(world.context)
  await oauth.startOAuthLogin(GITHUB_PROVIDER)
  world.courier('')
  world.emit(OAUTH_RESULT_SIGNAL, {
    acceptKey: 'accept-1',
    provider: GITHUB_PROVIDER,
    reason: OAUTH_REASON_CONSENT_REQUIRED,
    message: null,
    email: PROVIDER_EMAIL,
    accountToken: 'signed-account-token',
  })
  expect(oauth.peekOAuthAccount()?.email).toBe(PROVIDER_EMAIL)
}

/**
 * Mount the surface with the gate provided the way an app provides it.
 *
 * @param world The world the screen draws from and dismisses through.
 * @returns The mounted fixture.
 */
function mountSurface(world: {
  context: HilosAuthContext
  gate: AuthGate
}): ComponentFixture<HilosAuthSurface> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_AUTH_GATE, useValue: world.gate }],
  })

  const fixture = TestBed.createComponent(HilosAuthSurface)
  fixture.componentRef.setInput('context', world.context)
  fixture.detectChanges()

  return fixture
}

/**
 * Let every pending microtask and the render that follows it settle.
 *
 * @param fixture The mounted surface to flush the render of.
 */
async function flush(
  fixture: ComponentFixture<HilosAuthSurface>,
): Promise<void> {
  await Promise.resolve()
  await Promise.resolve()
  fixture.detectChanges()
}

/**
 * Find a node of the mounted screen by its stable test id.
 *
 * @param fixture The mounted surface to look inside.
 * @param id The `data-id` the screen renders on the node.
 * @returns The node, or null when this state does not render it.
 */
function byId(
  fixture: ComponentFixture<HilosAuthSurface>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
}

/**
 * Mount the magic-link world and walk it to the code screen of the letter,
 * where the send line lives.
 *
 * @returns The mounted fixture, standing on the code screen.
 */
async function openLetterCodeScreen(): Promise<
  ComponentFixture<HilosAuthSurface>
> {
  vi.useFakeTimers()
  const fixture = mountSurface(magicLinkWorld())

  const field = byId(fixture, 'auth-identifier') as HTMLInputElement
  field.value = 'someone@example.com'
  field.dispatchEvent(new Event('input'))
  await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
  await flush(fixture)
  byId(fixture, 'auth-icon-magic-link')?.click()
  await flush(fixture)

  return fixture
}

/**
 * Put a frame on the send line and let the surface redraw under it.
 *
 * @param fixture The mounted surface.
 * @param state The `CODE_SEND_STATE_*` the line should report, or null for none.
 * @param detail The provider's own sentence riding the frame, or null for none.
 */
async function sendFrame(
  fixture: ComponentFixture<HilosAuthSurface>,
  state: string | null,
  detail: string | null = null,
): Promise<void> {
  reportSendProgress(state, detail)
  await flush(fixture)
}

/**
 * How many elements of the code screen's form stand before the code field — the
 * unit test's stand-in for its vertical position, which jsdom does not lay out.
 * Counted inside the form, because the live regions above it are visually
 * hidden and gain a node when they speak.
 *
 * @param fixture The mounted surface.
 * @returns The number of form elements preceding the code field.
 */
function elementsBeforeCodeField(
  fixture: ComponentFixture<HilosAuthSurface>,
): number {
  const root = fixture.nativeElement as HTMLElement
  const all = Array.from(root.querySelectorAll('form *'))

  return all.findIndex((node) => node.getAttribute('data-id') === 'auth-code')
}

describe('HilosAuthSurface Continue waits for its subscription (HIL-1557)', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  it('holds the restored panel and loading until one dismiss follows the new subscription', async () => {
    vi.useFakeTimers()
    const world = doneBeforeSubscription()
    const { context, current, identify, dismissed } = world
    const fixture = mountSurface(world)
    try {
      await flush(fixture)
      expect(context.connection.state).toBe('connected')
      const button = byId(fixture, 'auth-continue') as HTMLButtonElement
      expect(button.textContent?.trim()).toBe('Continue')
      expect(button.disabled).toBe(false)

      button.click()
      await flush(fixture)
      await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS)
      await flush(fixture)
      expect(byId(fixture, 'auth-surface')?.textContent).toContain(
        'You are signed in.',
      )
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-disabled')).toBe('true')
      expect(button.getAttribute('aria-busy')).toBe('true')
      expect(
        button.querySelector('[data-id="loading-button-spinner"]'),
      ).not.toBeNull()
      button.click()
      expect(current.sent).toEqual([])
      expect(dismissed).not.toHaveBeenCalled()

      // No page_response arrives: sending the subscription alone releases Continue.
      identify()
      await flush(fixture)
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      expect(button.getAttribute('aria-busy')).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await vi.advanceTimersByTimeAsync(0)
      await flush(fixture)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(button.getAttribute('aria-disabled')).toBeNull()
      expect(
        button.querySelector('[data-id="loading-button-spinner"]'),
      ).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      fixture.destroy()
      context.connection.close()
    }
  })

  it('keeps a replacement done panel open until its own Continue succeeds', async () => {
    vi.useFakeTimers()
    const world = doneBeforeSubscription()
    const { context, current, identify, dismissed } = world
    const fixture = mountSurface(world)
    try {
      await flush(fixture)
      byId(fixture, 'auth-continue')!.click()
      await flush(fixture)
      expect(current.sent).toEqual([])

      context.scopes.session.data.set(
        PENDING_ACK_SLOT,
        SESSION_ACK_PASSWORD_CHANGED,
      )
      await flush(fixture)
      await vi.advanceTimersByTimeAsync(0)
      await flush(fixture)
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(byId(fixture, 'auth-surface')?.textContent).toContain(
        'Your new password is saved.',
      )
      const button = byId(fixture, 'auth-continue') as HTMLButtonElement
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()

      // The late handshake carries the replacement, not the abandoned ack.
      identify(SESSION_ACK_PASSWORD_CHANGED)
      await flush(fixture)
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
      ])
      expect(dismissed).not.toHaveBeenCalled()

      button.click()
      await flush(fixture)
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      expect(button.getAttribute('aria-busy')).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await vi.advanceTimersByTimeAsync(0)
      await flush(fixture)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      fixture.destroy()
      context.connection.close()
    }
  })

  it('preserves a new pending Continue when cancellation returns to the same done values', async () => {
    vi.useFakeTimers()
    const world = doneBeforeSubscription()
    const { context, current, identify, dismissed } = world
    const fixture = mountSurface(world)
    try {
      await flush(fixture)
      byId(fixture, 'auth-continue')!.click()
      await flush(fixture)
      expect(current.sent).toEqual([])

      // Run each ack's Angular effects without draining the canceled submit.
      context.scopes.session.data.set(
        PENDING_ACK_SLOT,
        SESSION_ACK_PASSWORD_CHANGED,
      )
      fixture.detectChanges()
      context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
      fixture.detectChanges()
      expect(dismissed).not.toHaveBeenCalled()
      const button = byId(fixture, 'auth-continue') as HTMLButtonElement
      expect(button.disabled).toBe(false)
      button.click()

      await vi.advanceTimersByTimeAsync(0)
      await flush(fixture)
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(byId(fixture, 'auth-surface')?.textContent).toContain(
        'You are signed in.',
      )
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-disabled')).toBe('true')
      expect(button.getAttribute('aria-busy')).toBe('true')
      button.click()

      identify()
      await flush(fixture)
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      expect(dismissed).not.toHaveBeenCalled()
      expect(button.getAttribute('aria-busy')).toBe('true')

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await vi.advanceTimersByTimeAsync(0)
      await flush(fixture)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(button.getAttribute('aria-disabled')).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      fixture.destroy()
      context.connection.close()
    }
  })

  it.each(['close', 'unmount'] as const)(
    'cancels Continue on %s before the new socket subscribes',
    async (departure) => {
      vi.useFakeTimers()
      const world = doneBeforeSubscription()
      const { context, current, identify, dismissed } = world
      const fixture = mountSurface(world)
      try {
        await flush(fixture)
        const button = byId(fixture, 'auth-continue') as HTMLButtonElement
        button.click()
        await flush(fixture)
        expect(button.getAttribute('aria-busy')).toBe('true')
        expect(current.sent).toEqual([])
        expect(dismissed).not.toHaveBeenCalled()

        if (departure === 'close') {
          // The session clears the ack while this surface remains mounted.
          context.scopes.session.data.set(PENDING_ACK_SLOT, null)
          await flush(fixture)
          expect(byId(fixture, 'auth-continue')).toBeNull()
        } else {
          fixture.destroy()
        }
        await vi.advanceTimersByTimeAsync(0)
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)

        identify()
        await vi.advanceTimersByTimeAsync(0)
        if (departure === 'close') await flush(fixture)
        expect(current.sent).toEqual([
          { type: 'page_subscribe', page: 'main', params: {} },
        ])
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)
      } finally {
        fixture.destroy()
        context.connection.close()
      }
    },
  )
})

describe('HilosAuthSurface', () => {
  afterEach(() => {
    vi.useRealTimers()
    reportSendProgress(null)
    activeTrip?.unbind()
    activeTrip = null
  })

  it('reshapes itself when the installation switches a method off (HIL-427)', async () => {
    const world = magicLinkWorld()
    const context = createHilosAuthContext({
      ...world.context,
      scopes: scopesWith([
        { key: 'password', name: null },
        { key: 'passkey', name: null },
      ]),
    })
    const fixture = mountSurface({ context, gate: world.gate })
    expect(byId(fixture, 'auth-icon-passkey')).not.toBeNull()
    expect(
      byId(fixture, 'auth-icon-passkey')?.querySelector('i')?.className,
    ).toContain('bi-fingerprint')

    // The frame the settings library sends lands in the same session slot.
    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
    ])
    await flush(fixture)

    expect(byId(fixture, 'auth-icon-passkey')).toBeNull()
  })

  it('holds the send line room with an idle twin before the first frame', async () => {
    const fixture = await openLetterCodeScreen()

    // The code screen stands and nothing has been said about the letter yet:
    // the slot is there anyway, holding one inert copy of the line.
    const slot = byId(fixture, 'auth-send-progress-slot')
    expect(slot?.children).toHaveLength(1)
    const twin = slot?.querySelector('[data-id="auth-send-progress-idle"]')
    expect(twin).not.toBeNull()
    expect(twin?.getAttribute('aria-hidden')).toBe('true')
    expect(twin?.classList.contains('invisible')).toBe(true)
    expect(twin?.querySelector('button')).toBeNull()
    expect(slot?.querySelector('[data-id="auth-send-progress"]')).toBeNull()
  })

  it('swaps the twin for the line without moving the code field', async () => {
    const fixture = await openLetterCodeScreen()
    const before = elementsBeforeCodeField(fixture)

    await sendFrame(fixture, CODE_SEND_STATE_SENT)

    // One visible line, no twin, and the field below stands where it stood:
    // the line took the room the twin was holding instead of adding one.
    const slot = byId(fixture, 'auth-send-progress-slot')
    expect(slot?.children).toHaveLength(1)
    expect(slot?.querySelector('[data-id="auth-send-progress"]')).not.toBeNull()
    expect(
      slot?.querySelector('[data-id="auth-send-progress-idle"]'),
    ).toBeNull()
    expect(elementsBeforeCodeField(fixture)).toBe(before)
  })

  it('offers the full send line behind a button in every state', async () => {
    const fixture = await openLetterCodeScreen()

    for (const state of [
      CODE_SEND_STATE_QUEUED,
      CODE_SEND_STATE_SENDING,
      CODE_SEND_STATE_SENT,
      CODE_SEND_STATE_FAILED,
      CODE_SEND_STATE_NOT_SENT,
    ]) {
      await sendFrame(fixture, state)

      // The button stands in every state, not only on a refusal, and the
      // panel it opens holds the very text the line is showing.
      const line = byId(fixture, 'auth-send-progress')
      const details = byId(fixture, 'auth-send-progress-details')
      expect(details).not.toBeNull()
      expect(details?.getAttribute('aria-label')).toBe('Show the full message')
      details?.click()
      await flush(fixture)
      expect(
        byId(fixture, 'auth-send-progress-full')?.textContent?.trim(),
      ).toBe(line?.textContent?.trim())
      expect(byId(fixture, 'auth-send-progress-close')).not.toBeNull()
    }

    // A line the server takes away closes the panel along with it.
    await sendFrame(fixture, null)
    expect(byId(fixture, 'auth-send-progress-full')).toBeNull()
  })

  it('keeps a long provider sentence to the one line and gives all of it to the panel', async () => {
    const fixture = await openLetterCodeScreen()
    await sendFrame(fixture, CODE_SEND_STATE_FAILED, 'short')
    const short = byId(fixture, 'auth-send-progress')
    const shortShape = short?.querySelectorAll('*').length
    const shortClasses = short?.className

    const sentence = 'x'.repeat(200)
    await sendFrame(fixture, CODE_SEND_STATE_FAILED, sentence)

    // Same nodes, same classes: the length is the text's business, and the
    // text is truncated to the room rather than growing it.
    const long = byId(fixture, 'auth-send-progress')
    expect(long?.querySelectorAll('*').length).toBe(shortShape)
    expect(long?.className).toBe(shortClasses)
    expect(
      long?.querySelector('span')?.classList.contains('text-truncate'),
    ).toBe(true)

    byId(fixture, 'auth-send-progress-details')?.click()
    await flush(fixture)
    expect(byId(fixture, 'auth-send-progress-full')?.textContent).toContain(
      `Could not send: ${sentence}`,
    )
  })

  it('takes the finished panel away when a handshake says the session owes nothing', async () => {
    const world = surfaceWorld()
    const fixture = mountSurface(world)

    world.context.scopes.session.data.set(
      PENDING_ACK_SLOT,
      SESSION_ACK_REGISTERED,
    )
    await flush(fixture)
    expect(byId(fixture, 'auth-continue')).not.toBeNull()

    // The clearing frame never arrived; a later handshake restates that the
    // session owes nothing. The panel comes down from that fact, not from the
    // session slot changing — that slot is still the standing mark.
    world.emitProjectSignal({
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: { data: { pendingAck: null } },
    })
    await flush(fixture)

    expect(byId(fixture, 'auth-continue')).toBeNull()
    expect(world.dismissed).toHaveBeenCalledTimes(1)
  })

  it('answers a provider trip that failed with a refusal on the form', async () => {
    const world = oauthTripWorld()
    const fixture = mountSurface(world)
    expect(
      byId(fixture, 'auth-icon-oauth-github')?.querySelector('i')?.className,
    ).toContain('bi-github')
    byId(fixture, 'auth-icon-oauth-github')?.click()
    await flush(fixture)
    // Parked on the trip: the waiting screen, not the field.
    expect(byId(fixture, 'auth-cancel')).not.toBeNull()

    world.courier('')
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB_PROVIDER,
      reason: OAUTH_REASON_LOGIN_FAILED,
      message: OAUTH_FAILED_MESSAGE,
      email: null,
      linkToken: null,
    })
    await flush(fixture)

    // The refusal of this form, on its refusal line — not news in the notice.
    expect(byId(fixture, 'auth-error')?.textContent?.trim()).toBe(
      OAUTH_FAILED_MESSAGE,
    )
    expect(byId(fixture, 'auth-notice')).toBeNull()
    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    expect(byId(fixture, 'auth-live-assertive')?.textContent?.trim()).toBe(
      OAUTH_FAILED_MESSAGE,
    )
  })

  it.each([
    ['new@example.test', 'new@example.test'],
    [null, 'GitHub'],
  ])(
    'shows provider consent after a first sign-in with email %s',
    async (email, label) => {
      const world = oauthTripWorld()
      const fixture = mountSurface(world)
      byId(fixture, 'auth-icon-oauth-github')?.click()
      await flush(fixture)

      world.courier('')
      world.emit(OAUTH_RESULT_SIGNAL, {
        acceptKey: 'accept-1',
        provider: GITHUB_PROVIDER,
        reason: OAUTH_REASON_CONSENT_REQUIRED,
        message: null,
        email,
        linkToken: null,
        accountToken: 'signed-account-token',
      })
      await flush(fixture)

      const plaque = byId(fixture, 'auth-consent-provider')
      expect(plaque?.getAttribute('data-provider')).toBe(GITHUB_PROVIDER)
      expect(plaque?.textContent?.trim()).toBe(label)
      byId(fixture, 'auth-restart')?.click()
      await flush(fixture)
      expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
    },
  )

  it('restores provider consent on a form opened after the exchange and drops it when the form leaves', async () => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-consent-provider')?.textContent?.trim()).toBe(
      PROVIDER_EMAIL,
    )
    expect(window.open).toHaveBeenCalledOnce()

    fixture.destroy()
    expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
  })

  it.each<
    [
      kind: string,
      element: string,
      arrange: (context: HilosAuthContext) => (() => void) | void,
    ]
  >([
    [
      'a second factor being waited for',
      'auth-code',
      ({ scopes }) =>
        scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
          identifier: null,
          kind: null,
          intent: 'login',
          step: 'second_factor',
          channel: null,
          expiresAt: Date.now() + 600000,
          code: null,
          message: null,
          secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
        }),
    ],
    [
      'a session acknowledgement',
      'auth-continue',
      ({ scopes }) =>
        scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED),
    ],
    [
      'a closed account',
      'auth-identifier',
      ({ scopes }) =>
        scopes.session.data.set('accountBlocked', {
          identifier: PROVIDER_EMAIL,
        }),
    ],
    [
      'a signed-in person',
      'auth-identifier',
      ({ scopes }) =>
        scopes.session.data.set('currentUser', { entityType: 'user', id: 7 }),
    ],
    [
      'a link started by email',
      'auth-link-prompt',
      (context) => {
        const oauth = createOAuthLogin(context)
        const userId = createSignal<number | null>(null)
        const stopReplay = oauth.bindOAuthLinkReplay(userId)
        oauth.armOAuthLink('existing@example.test', 'link-proof')

        return () => {
          // A sign-in is what consumes the armed link.
          userId.set(7)
          stopReplay()
        }
      },
    ],
  ])('puts %s before provider consent', async (_kind, element, arrange) => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const settle = arrange(world.context)
    const dispatch = vi.spyOn(world.context.actions, 'dispatch')
    const fixture = mountSurface(world)
    try {
      await flush(fixture)

      expect(byId(fixture, element)).not.toBeNull()
      expect(byId(fixture, 'auth-consent-provider')).toBeNull()
      // Nor was the step entered and left again before the screen settled.
      expect(dispatch.mock.calls.map(([action]) => action)).not.toContain(
        AUTH_ACTION_LEGAL_CONSENT,
      )
    } finally {
      fixture.destroy()
      settle?.()
      dropOAuthAccount()
    }
  })

  it('returns quietly when the person ends the trip', async () => {
    const world = oauthTripWorld()
    const fixture = mountSurface(world)
    byId(fixture, 'auth-icon-oauth-github')?.click()
    await flush(fixture)
    expect(byId(fixture, 'auth-cancel')).not.toBeNull()

    // Declined at the provider: the courier brings an error and no code.
    world.courier('access_denied')
    await flush(fixture)

    expect(byId(fixture, 'auth-error')).toBeNull()
    expect(byId(fixture, 'auth-notice')).toBeNull()
    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
  })

  it('a tab that came back by reload after losing the race can sign in', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      identifier: 'someone@example.com',
      kind: 'email',
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: 'identifier_taken',
      message: 'That address already has an account — sign in instead.',
    })
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-password')).not.toBeNull()
    expect(byId(fixture, 'auth-submit')).not.toBeNull()
  })
})

describe('HilosAuthSurface on a sign-in held on its second factor (HIL-494)', () => {
  it('draws the code step restored by the handshake, and follows its release', async () => {
    const world = surfaceWorld()
    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'second_factor',
      channel: null,
      expiresAt: Date.now() + 600000,
      code: null,
      message: null,
      secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
    })
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-heading')?.textContent?.trim()).toBe(
      'Two-step verification',
    )
    expect(
      (fixture.nativeElement as HTMLElement)
        .querySelector('label[for="auth-trust-device"]')
        ?.textContent?.trim(),
    ).toBe("Don't ask again on this device for 30 days")
    ;(byId(fixture, 'auth-backup-toggle') as HTMLButtonElement).click()
    await flush(fixture)
    expect(
      (fixture.nativeElement as HTMLElement)
        .querySelector('label[for="auth-code"]')
        ?.textContent?.trim(),
    ).toBe('Backup code')

    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: null,
      message: null,
    })
    await flush(fixture)

    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
  })
})

describe('HilosAuthSurface in a browser that refuses cookies', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('draws the card that says why in place of every form, and sends nothing', async () => {
    vi.spyOn(navigator, 'cookieEnabled', 'get').mockReturnValue(false)
    const world = surfaceWorld()
    const dispatch = vi.fn()
    const context = createHilosAuthContext({
      ...world.context,
      actions: { dispatch } as unknown as ActionLifecycle,
    })
    const fixture = mountSurface({ context, gate: world.gate })
    await flush(fixture)

    expect(byId(fixture, 'cookies-refused')).not.toBeNull()
    // The card's heading takes the surface's id, so a modal around it is named
    // by the refusal rather than by a sign-in heading that is not drawn.
    const heading = byId(fixture, 'cookies-refused-heading')
    expect(heading?.tagName).toBe('H2')
    expect(heading?.getAttribute('id')).toBe(AUTH_SURFACE_HEADING_ID)
    expect(heading?.textContent?.trim()).toBe(COOKIES_REFUSED_COPY.title)
    expect(byId(fixture, 'auth-heading')).toBeNull()
    expect(byId(fixture, 'auth-identifier')).toBeNull()
    expect(byId(fixture, 'cookies-refused-link-kept')).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()
  })
})

/**
 * What a session that LOST the race for an address comes back to (HIL-833): the
 * step it was MOVED to, under the intent that is now the only way in, carrying
 * the reason. No moment, because there is no code of its own left in play.
 */
const LOST_RACE_STEP = {
  identifier: 'someone@example.com',
  kind: 'email',
  intent: 'login',
  step: 'identifier',
  channel: null,
  expiresAt: null,
  code: 'identifier_taken',
  message: 'That address already has an account — sign in instead.',
}

/**
 * What a session that is simply unfinished comes back to: the code screen it was
 * standing on all along, with no reason on it, because nobody moved it.
 */
const RESUMED_CODE_STEP = {
  identifier: 'someone@example.com',
  kind: 'email',
  intent: 'register',
  step: 'code',
  channel: null,
  expiresAt: Date.now() + 600000,
  resendAt: Date.now() + 60000,
  code: null,
  message: null,
}

/**
 * What a session that proved its address and owes a password comes back to: the
 * password screen of a registration (HIL-1008).
 */
const PROVED_REGISTRATION_STEP = {
  identifier: 'newcomer@example.com',
  kind: 'email',
  intent: 'register',
  step: 'set_password',
  channel: null,
  expiresAt: Date.now() + 600000,
  code: null,
  message: null,
}

/**
 * The pending step of a sign-in by phone whose code went out by SMS: the code
 * screen, with the channel on it — the one place the surface names a channel.
 */
const PHONE_CODE_STEP = {
  identifier: '+15550100',
  kind: 'phone',
  intent: 'login',
  step: 'code',
  channel: 'sms',
  expiresAt: Date.now() + 600000,
  code: null,
  message: null,
}

/**
 * A world whose lookup answers a free address this deployment will register: the
 * reply that turns the one screen into a registration, whose submit is the local
 * move to the terms.
 *
 * @returns The context to mount with and a gate that does nothing.
 */
function registrableWorld(): { context: HilosAuthContext; gate: AuthGate } {
  const connection = {
    on: (): (() => void) => () => undefined,
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      const identifier = String(payload['identifier'] ?? '')
      const reply =
        action === AUTH_ACTION_DETECT_IDENTIFIER
          ? {
              identifier,
              normalized: identifier,
              kind: 'email',
              status: 'none',
              methods: [],
              registerable: [PASSWORD_METHOD_KEY],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
            : undefined

      return {
        requestId: 'req-free',
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: vi.fn(),
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: 'password', name: null }]),
      actions,
      channels: [],
    }),
  }
}

/**
 * A world that can reach a number by SMS, with a dispatch that accepts everything
 * and answers nothing: the screen under test is restored from the session slot,
 * and nothing on it is sent.
 *
 * @returns The context to mount with and a gate that does nothing.
 */
function smsWorld(): { context: HilosAuthContext; gate: AuthGate } {
  const world = surfaceWorld()

  return {
    gate: world.gate,
    context: createHilosAuthContext({
      ...world.context,
      channels: [SMS_CODE_CHANNEL],
    }),
  }
}

describe('HilosAuthSurface holds the room a step takes (HIL-1107)', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  /**
   * What the actions of every step look like: the block at the bottom of the
   * room holds the main button, and under it the room of the tail — the live
   * tail first, its invisible twin second, and the twin names nothing.
   *
   * @param fixture The mounted surface, standing on the step.
   * @param main The data-id of the step's main button.
   */
  function expectActionsAtTheBottom(
    fixture: ComponentFixture<HilosAuthSurface>,
    main: string,
  ): void {
    const actions = byId(fixture, 'auth-step-actions')
    expect(actions?.classList.contains('mt-auto')).toBe(true)
    expect(actions?.querySelector(`[data-id="${main}"]`)).not.toBeNull()

    const tail = actions?.querySelector('[data-id="auth-step-tail"]')
    expect(tail?.classList.contains('hilos-stack')).toBe(true)
    // Angular leaves a comment node for the outlet; the elements are what count.
    expect(tail?.children).toHaveLength(2)
    const twin = tail?.children.item(1)
    expect(twin?.getAttribute('aria-hidden')).toBe('true')
    expect(twin?.classList.contains('invisible')).toBe(true)
    expect(twin?.querySelector('[data-id], button, input')).toBeNull()
  }

  /**
   * Type into the identifier field the way a person does, and let the lookup
   * answer.
   *
   * @param fixture The mounted surface.
   * @param value The address to type.
   */
  async function typeIdentifier(
    fixture: ComponentFixture<HilosAuthSurface>,
    value: string,
  ): Promise<void> {
    const field = byId(fixture, 'auth-identifier') as HTMLInputElement
    field.value = value
    field.dispatchEvent(new Event('input'))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
  }

  it('stacks the live step over twins that no locator, focus trap or reader can find', () => {
    const fixture = mountSurface(surfaceWorld())

    const room = byId(fixture, 'auth-step-room')
    expect(room?.classList.contains('hilos-stack')).toBe(true)
    const idle = byId(fixture, 'auth-step-room-idle')
    expect(idle?.classList.contains('hilos-stack')).toBe(true)
    expect(idle?.classList.contains('invisible')).toBe(true)
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(idle?.hasAttribute('inert')).toBe(true)
    // Four steps can turn out tallest: the identifier, the code, the password
    // and the second factor. The rest of the ordinary path is shorter than one
    // of them on every width, and the steps that grow the card have no twin.
    expect(idle?.children).toHaveLength(4)
    // The rule of a twin: nothing inside that a strict locator, a count() > 0
    // wait, the focus trap or a form would find.
    expect(idle?.querySelector('[data-id]')).toBeNull()
    expect(
      idle?.querySelector('form, input, select, textarea, button'),
    ).toBeNull()
    expect(idle?.querySelector('[data-autofocus]')).toBeNull()
    // The live step stands beside the twins in the same cell, not inside them.
    expect(room?.children).toHaveLength(2)
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('form')
        ?.parentElement,
    ).toBe(room)
  })

  it('stands the actions of the identifier step at the bottom once there is a main button', async () => {
    vi.useFakeTimers()
    const fixture = mountSurface(magicLinkWorld())

    // An empty field has no main button and therefore no block of actions.
    expect(byId(fixture, 'auth-step-actions')).toBeNull()

    await typeIdentifier(fixture, 'someone@example.com')

    expectActionsAtTheBottom(fixture, 'auth-submit')
  })

  it('stands the actions of the terms step at the bottom', async () => {
    vi.useFakeTimers()
    const fixture = mountSurface(registrableWorld())

    await typeIdentifier(fixture, 'newcomer@example.com')
    // A local move to the terms screen — this dispatches nothing.
    ;(fixture.nativeElement as HTMLElement)
      .querySelector('form')
      ?.dispatchEvent(new Event('submit'))
    await flush(fixture)

    expect(byId(fixture, 'auth-consent-accept')).not.toBeNull()
    expectActionsAtTheBottom(fixture, 'auth-submit')
  })

  it('stands the actions of the code step at the bottom', async () => {
    const fixture = await openLetterCodeScreen()

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expectActionsAtTheBottom(fixture, 'auth-submit')
  })

  it('stands the actions of the password step at the bottom', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-new-password')).not.toBeNull()
    expectActionsAtTheBottom(fixture, 'auth-submit')
  })

  it('stands the one button of the finished panel where a main button stands', async () => {
    const world = surfaceWorld()
    const fixture = mountSurface(world)

    world.context.scopes.session.data.set(
      PENDING_ACK_SLOT,
      SESSION_ACK_REGISTERED,
    )
    await flush(fixture)

    expectActionsAtTheBottom(fixture, 'auth-continue')
  })

  it('names the channel of a delivered code by the plaque glyph and a line for the reader only', async () => {
    const world = smsWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PHONE_CODE_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    // The same words the screen used to print under the plaque, now inside it
    // and for the ear only: the e2e specs read them by this data-id still.
    const channel = byId(fixture, 'auth-delivered-channel')
    expect(channel?.classList.contains('visually-hidden')).toBe(true)
    expect(channel?.textContent?.trim()).toBe('Sent via SMS.')
    // The plaque draws the channel and not an envelope: this number was not
    // mailed, and the glyph is now where the channel is named for the eye.
    const glyph = channel?.parentElement?.querySelector('i')
    expect(glyph?.className).toContain('bi-chat-dots')
    expect(glyph?.className).not.toContain('bi-envelope')
  })

  it('keeps the envelope on a mailbox and says nothing about its channel', async () => {
    const world = surfaceWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      RESUMED_CODE_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-delivered-channel')).toBeNull()
    const plaque = (fixture.nativeElement as HTMLElement).querySelector(
      'form .bg-body-tertiary',
    )
    expect(plaque?.querySelector('i')?.className).toContain('bi-envelope')
  })

  it('offers the way past the password where a link can be mailed, and says so', async () => {
    const dispatched: Array<{
      action: string
      payload: Record<string, unknown>
    }> = []
    const world = magicLinkWorld(dispatched)
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-new-password')).not.toBeNull()
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    const exit = byId(fixture, 'auth-complete-passwordless')
    expect(exit).not.toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless-idle')).toBeNull()
    exit?.click()
    await flush(fixture)

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS,
    ])
    expect(dispatched[0]?.payload).toEqual({ themePick: null })
  })

  it('keeps the way past the password off a registry that mounted no link', async () => {
    const world = surfaceWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-new-password')).not.toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless')).toBeNull()
    const idleExit = byId(fixture, 'auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain('Choose a password — your account is created when you save it.')
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('keeps it off an installation that cannot mail the link it would rely on', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    world.context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: true,
    })
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passwordless')).toBeNull()
    const idleExit = byId(fixture, 'auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain('Choose a password — your account is created when you save it.')
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('swaps the exit button with its idle twin as sign-in methods change live', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passwordless')).not.toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless-idle')).toBeNull()
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    world.context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
    ])
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passwordless')).toBeNull()
    const idleExit = byId(fixture, 'auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain('Choose a password — your account is created when you save it.')
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    world.context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'magic_link', name: null },
    ])
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passwordless')).not.toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless-idle')).toBeNull()
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('omits the exit and twin during recovery while keeping the recovery lead in both lines', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passwordless')).toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless-idle')).toBeNull()
    expect(byId(fixture, 'auth-set-password-lead')?.textContent?.trim()).toBe(
      'The code was accepted. Choose a new password.',
    )
    expect(
      byId(fixture, 'auth-set-password-lead-idle')?.textContent?.trim(),
    ).toBe('The code was accepted. Choose a new password.')
  })
})

describe('HilosAuthSurface offers the passkey ending of a registration (HIL-1104)', () => {
  /** Make this browser one that can run WebAuthn, the half of the gate the view asks. */
  function supportPasskeys(): void {
    ;(globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential =
      class {}
    Object.defineProperty(navigator, 'credentials', {
      configurable: true,
      value: { create: vi.fn(), get: vi.fn() },
    })
  }

  /**
   * A proved registration on the password screen, over the given methods.
   *
   * @param methods The live sign-in methods, in button order.
   * @param dispatched Where the world records what the surface sent.
   * @returns The mounted surface.
   */
  function passwordScreen(
    methods: readonly string[],
    dispatched: Array<{
      action: string
      payload: Record<string, unknown>
    }> = [],
  ): ComponentFixture<HilosAuthSurface> {
    const world = magicLinkWorld(dispatched)
    world.context.scopes.session.data.set(
      'authMethods',
      methods.map((key) => ({ key, name: null })),
    )
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )

    return mountSurface(world)
  }

  afterEach(() => {
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('draws the key above the link, says both in the lead, and runs the ending on a click', async () => {
    supportPasskeys()
    const dispatched: Array<{
      action: string
      payload: Record<string, unknown>
    }> = []
    const fixture = passwordScreen(
      ['password', 'passkey', 'magic_link'],
      dispatched,
    )
    await flush(fixture)

    const order = [
      ...(byId(fixture, 'auth-step-tail')?.querySelectorAll('[data-id]') ?? []),
    ].map((node) => node.getAttribute('data-id'))
    expect(order).toEqual([
      'auth-complete-passkey',
      'auth-complete-passwordless',
      'auth-cancel-registration',
    ])
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    byId(fixture, 'auth-complete-passkey')?.click()
    await flush(fixture)

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
    ])
    expect(dispatched[0]?.payload).toEqual({
      identifier: 'newcomer@example.com',
    })
  })

  it('names only the key when no link can be mailed', async () => {
    supportPasskeys()
    const fixture = passwordScreen(['password', 'passkey'])
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passkey')).not.toBeNull()
    expect(byId(fixture, 'auth-complete-passwordless-idle')).not.toBeNull()
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account with a passkey instead.',
    )
  })

  it("holds the key's room with a twin in a browser that cannot make one", async () => {
    const fixture = passwordScreen(['password', 'passkey', 'magic_link'])
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passkey')).toBeNull()
    const idle = byId(fixture, 'auth-complete-passkey-idle')
    expect(idle).not.toBeNull()
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(idle?.className).toContain('invisible')
    expect(
      byId(fixture, 'auth-set-password-lead')?.textContent?.trim(),
    ).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
  })

  it('holds it too where passkeys are off', async () => {
    supportPasskeys()
    const fixture = passwordScreen(['password', 'magic_link'])
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passkey')).toBeNull()
    expect(byId(fixture, 'auth-complete-passkey-idle')).not.toBeNull()
  })

  it('offers no key and holds no room for it on a recovery', async () => {
    supportPasskeys()
    const world = magicLinkWorld([])
    world.context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'passkey', name: null },
    ])
    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-complete-passkey')).toBeNull()
    expect(byId(fixture, 'auth-complete-passkey-idle')).toBeNull()
  })
})

describe('HilosAuthSurface offers a passkey account on an empty field (HIL-1106)', () => {
  /** Install the browser half of the gate; each mount asks it once.
   * @param available Whether the device offers a platform key.
   */
  function supportPlatformKey(available = true) {
    const probe = vi.fn().mockResolvedValue(available)
    ;(globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential = {
      isUserVerifyingPlatformAuthenticatorAvailable: probe,
    }
    Object.defineProperty(navigator, 'credentials', {
      configurable: true,
      value: { create: vi.fn(), get: vi.fn() },
    })
    return probe
  }

  afterEach(() => {
    TestBed.resetTestingModule()
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('waits for the device probe, enters consent, and leaves Back usable during the ceremony', async () => {
    const probe = supportPlatformKey()
    const dispatched: Array<{
      action: string
      payload: Record<string, unknown>
    }> = []
    const world = magicLinkWorld(dispatched)
    world.context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    world.context.scopes.session.data.set('passkeyAllowsUnproven', true)
    const fixture = mountSurface(world)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')?.textContent?.trim()).toBe(
      'Create an account with a passkey',
    )
    byId(fixture, 'auth-create-passkey')!.click()
    await flush(fixture)
    expect((fixture.nativeElement as HTMLElement).textContent).toContain(
      'Before you continue',
    )
    expect(dispatched).toEqual([
      { action: AUTH_ACTION_LEGAL_CONSENT, payload: {} },
    ])
    const consent = byId(fixture, 'auth-consent-accept') as HTMLInputElement
    consent.checked = true
    consent.dispatchEvent(new Event('change', { bubbles: true }))
    await flush(fixture)
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    expect(dispatched[1]?.payload).toEqual({
      acceptedRevisions: { terms: 'terms-v1', privacy: 'privacy-v1' },
    })
    expect(consent.disabled).toBe(true)
    expect((byId(fixture, 'auth-restart') as HTMLButtonElement).disabled).toBe(
      false,
    )
    byId(fixture, 'auth-restart')!.click()
    await flush(fixture)
    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    expect(probe).toHaveBeenCalledTimes(1)
  })

  it.each([
    {
      reason: 'method absent',
      methods: ['password'],
      allowed: true,
      platform: true,
    },
    {
      reason: 'policy off',
      methods: ['passkey'],
      allowed: false,
      platform: true,
    },
    {
      reason: 'no platform key',
      methods: ['passkey'],
      allowed: true,
      platform: false,
    },
  ])('hides the entry when $reason', async ({ methods, allowed, platform }) => {
    supportPlatformKey(platform)
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(
      'authMethods',
      methods.map((key) => ({ key, name: null })),
    )
    world.context.scopes.session.data.set('passkeyAllowsUnproven', allowed)
    const fixture = mountSurface(world)
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
  })

  it('follows the policy and the field without mounting or probing again', async () => {
    const probe = supportPlatformKey()
    const world = magicLinkWorld()
    world.context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    const fixture = mountSurface(world)
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
    world.context.scopes.session.data.set('passkeyAllowsUnproven', true)
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).not.toBeNull()
    const field = byId(fixture, 'auth-identifier') as HTMLInputElement
    field.value = 'a'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
    field.value = ''
    field.dispatchEvent(new Event('input', { bubbles: true }))
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).not.toBeNull()
    world.context.scopes.session.data.set('passkeyAllowsUnproven', false)
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
    expect(probe).toHaveBeenCalledTimes(1)
  })

  it('keeps the entry absent when the browser probe rejects', async () => {
    supportPlatformKey().mockRejectedValue(new Error('unavailable'))
    const world = magicLinkWorld()
    world.context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    world.context.scopes.session.data.set('passkeyAllowsUnproven', true)
    const fixture = mountSurface(world)
    await flush(fixture)
    expect(byId(fixture, 'auth-create-passkey')).toBeNull()
  })

  it('announces registration without claiming an address was confirmed', async () => {
    const world = magicLinkWorld()
    world.context.scopes.session.data.set(
      PENDING_ACK_SLOT,
      SESSION_ACK_REGISTERED,
    )
    const fixture = mountSurface(world)
    await flush(fixture)
    expect((fixture.nativeElement as HTMLElement).textContent).toContain(
      'You are signed in.',
    )
    expect((fixture.nativeElement as HTMLElement).textContent).not.toContain(
      'Your address is confirmed and you are signed in.',
    )
  })
})

describe('HilosAuthSurface follows delivery changes (HIL-1102)', () => {
  it('re-asks a typed address only when its delivery changes', async () => {
    vi.useFakeTimers()
    const world = magicLinkWorld()
    const dispatch = vi.spyOn(world.context.actions, 'dispatch')
    const fixture = mountSurface(world)
    const field = byId(fixture, 'auth-identifier') as HTMLInputElement
    field.value = 'someone@example.com'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    expect(dispatch).toHaveBeenCalledTimes(1)
    world.context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    await flush(fixture)
    expect(dispatch).toHaveBeenCalledTimes(1)
    world.context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: false,
    })
    await flush(fixture)
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(dispatch.mock.calls[1]?.slice(0, 2)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      { identifier: 'someone@example.com' },
    ])
    fixture.destroy()
    world.context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: true,
    })
    await Promise.resolve()
    expect(dispatch).toHaveBeenCalledTimes(2)
  })
})

it('waits for consent content before exposing the checkbox and retries an unanswered read', async () => {
  vi.useFakeTimers()
  const world = registrableWorld()
  const original = world.context.actions.dispatch.bind(world.context.actions)
  let rejectRead!: (reason: Error) => void
  let requested = 0
  world.context.actions.dispatch = ((
    action: string,
    payload: Record<string, unknown>,
    options: unknown,
  ) => {
    if (action !== AUTH_ACTION_LEGAL_CONSENT)
      return original(action, payload, options as never)
    requested += 1
    return {
      done:
        requested === 1
          ? new Promise((_resolve, reject) => {
              rejectRead = reject
            })
          : Promise.resolve({ reply: consentTerms('terms-v1', 'line') }),
    }
  }) as typeof world.context.actions.dispatch
  const fixture = mountSurface(world)
  try {
    const input = byId(fixture, 'auth-identifier') as HTMLInputElement
    input.value = 'newcomer@example.com'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    expect(byId(fixture, 'legal-consent-loading')).not.toBeNull()
    expect(byId(fixture, 'auth-consent-accept')).toBeNull()
    expect((byId(fixture, 'auth-submit') as HTMLButtonElement).disabled).toBe(
      true,
    )
    rejectRead(new Error('No reply'))
    await flush(fixture)
    await flush(fixture)
    expect(byId(fixture, 'auth-submit')!.textContent).toContain('Try again')
    expect((byId(fixture, 'auth-restart') as HTMLButtonElement).disabled).toBe(
      false,
    )
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    await flush(fixture)
    expect(byId(fixture, 'auth-consent-line')!.textContent).toContain(
      'By creating an account you accept the',
    )
    expect((byId(fixture, 'auth-submit') as HTMLButtonElement).disabled).toBe(
      false,
    )
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

describe('HilosAuthSurface server refusal copy (HIL-1516)', () => {
  afterEach(() => {
    TestBed.resetTestingModule()
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  /** Fill a real input and let the surface handle its input event. */
  function type(
    fixture: ComponentFixture<HilosAuthSurface>,
    id: string,
    value: string,
  ): void {
    const field = byId(fixture, id) as HTMLInputElement
    field.value = value
    field.dispatchEvent(new Event('input', { bubbles: true }))
  }

  /** Let the debounced identifier lookup and its rendered reveal settle. */
  async function detect(fixture: ComponentFixture<HilosAuthSurface>) {
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
  }

  /** Submit the current form through its existing primary control. */
  async function submit(fixture: ComponentFixture<HilosAuthSurface>) {
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    await flush(fixture)
  }

  it.each([
    {
      source: 'action',
      code: 'rate_limited',
      message: 'Wait for this server to allow another attempt.',
      expected: 'Wait for this server to allow another attempt.',
    },
    {
      source: 'reply',
      code: 'reservation_expired',
      message: ' <b>This reservation ended on the server.</b> ',
      expected: ' <b>This reservation ended on the server.</b> ',
    },
    { source: 'action', code: 'rate_limited', message: '', expected: '' },
    { source: 'reply', code: 'identifier_taken', message: '', expected: '' },
    {
      source: 'reply',
      code: 'rate_limited',
      message: undefined,
      expected: 'That did not work. Please try again.',
    },
    {
      source: 'transport',
      code: undefined,
      message: undefined,
      expected: 'Could not reach the server. Please try again.',
    },
    { source: 'silent', code: undefined, message: undefined, expected: '' },
  ])(
    'shows $source copy for $code: $message',
    async ({ source, code, message, expected }) => {
      vi.useFakeTimers()
      const world = magicLinkWorld()
      const original = world.context.actions.dispatch.bind(
        world.context.actions,
      )
      vi.spyOn(world.context.actions, 'dispatch').mockImplementation(
        (action, payload, options) => {
          if (action !== AUTH_ACTION_LOGIN)
            return original(action, payload, options)

          return {
            requestId: 'refused-login',
            loading: createSignal(false),
            done:
              source === 'reply' || source === 'silent'
                ? Promise.resolve({
                    reply: {
                      ok: source === 'silent',
                      code,
                      message,
                      next: { step: 'identifier', intent: 'login' },
                    },
                  })
                : Promise.reject(
                    new ActionError(
                      action,
                      source === 'transport' ? 'timeout' : 'fail',
                      message ?? 'No reply',
                      undefined,
                      undefined,
                      code,
                    ),
                  ),
          } as ActionHandle
        },
      )
      const fixture = mountSurface(world)
      type(fixture, 'auth-identifier', 'someone@example.com')
      await detect(fixture)
      type(fixture, 'auth-password', 'wrong password')
      await submit(fixture)

      expect(byId(fixture, 'auth-live-assertive')!.textContent).toBe(
        ` ${expected} `,
      )
      if (expected === '') {
        expect(byId(fixture, 'auth-error')).toBeNull()
        expect(
          byId(fixture, 'auth-error-idle')!.classList.contains('invisible'),
        ).toBe(true)
      } else {
        const row = byId(fixture, 'auth-error')!
        expect(row.querySelector('.text-truncate')!.textContent).toBe(expected)
        expect(row.querySelector('b')).toBeNull()
        expect(
          byId(fixture, 'auth-error-details')!.getAttribute('aria-label'),
        ).toBe('Show error details')
      }
      expect(byId(fixture, 'auth-notice')).toBeNull()
      expect((byId(fixture, 'auth-submit') as HTMLButtonElement).disabled).toBe(
        false,
      )
    },
  )

  it.each([
    {
      identifier: ' SomeOne@EXAMPLE.com ',
      normalized: 'someone@example.com',
      kind: 'email',
    },
    {
      identifier: '+1 (202) 555-0123',
      normalized: '+12025550123',
      kind: 'phone',
    },
  ])(
    'applies only the current normalized $kind converge and clears a silent notice',
    async ({ identifier, normalized, kind }) => {
      vi.useFakeTimers()
      const world = surfaceWorld()
      vi.spyOn(world.context.actions, 'dispatch').mockReturnValue({
        requestId: 'normalized-detection',
        loading: createSignal(false),
        done: Promise.resolve({
          reply: {
            identifier,
            normalized,
            kind,
            status: 'active',
            methods: [PASSWORD_METHOD_KEY],
            registerable: [],
            registrationBlock: null,
            signInBlock: null,
            message: null,
          },
        }),
      } as ActionHandle)
      const fixture = mountSurface(world)
      type(fixture, 'auth-identifier', identifier)
      await detect(fixture)
      if (kind === 'email') type(fixture, 'auth-password', 'still typing')
      await flush(fixture)
      const data = {
        identifier: 'somebody-else@example.com',
        step: 'code',
        intent: 'register',
        code: 'reservation_expired',
        message: '<b>The server moved this registration.</b>',
      }
      world.emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data })
      await flush(fixture)
      expect(byId(fixture, 'auth-notice')).toBeNull()
      expect(byId(fixture, 'auth-code')).toBeNull()
      expect((byId(fixture, 'auth-identifier') as HTMLInputElement).value).toBe(
        identifier,
      )
      if (kind === 'email')
        expect((byId(fixture, 'auth-password') as HTMLInputElement).value).toBe(
          'still typing',
        )

      world.emitProjectSignal({
        type: AUTH_CONVERGE_SIGNAL,
        data: { ...data, identifier: normalized },
      })
      await flush(fixture)
      const notice = byId(fixture, 'auth-notice')!
      expect(notice.textContent).toBe(` ${data.message} `)
      expect(notice.querySelector('b')).toBeNull()
      expect(byId(fixture, 'auth-code')).not.toBeNull()

      world.emitProjectSignal({
        type: AUTH_CONVERGE_SIGNAL,
        data: {
          ...data,
          identifier: normalized,
          step: 'identifier',
          intent: 'login',
          message: null,
        },
      })
      await flush(fixture)
      expect(byId(fixture, 'auth-notice')).toBeNull()
      expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    },
  )

  it.each(['mount', 'handshake'])(
    'shows the pending step sentence on %s',
    async (arrival) => {
      const world = magicLinkWorld()
      const step = {
        identifier: 'someone@example.com',
        kind: 'email',
        intent: 'login',
        step: 'identifier',
        channel: null,
        expiresAt: null,
        code: 'identifier_taken',
        message: '<b>This address was claimed while you were away.</b>',
      }
      if (arrival === 'mount')
        world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      const fixture = mountSurface(world)
      if (arrival === 'handshake')
        world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      await flush(fixture)

      const notice = byId(fixture, 'auth-notice')!
      expect(notice.textContent).toBe(` ${step.message} `)
      expect(notice.querySelector('b')).toBeNull()
      expect(byId(fixture, 'auth-live-polite')!.textContent).toContain(
        step.message,
      )
      expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    },
  )

  it('takes an empty open window to the code of a step with no reason, announcing nothing', async () => {
    const world = surfaceWorld()
    const fixture = mountSurface(world)
    await flush(fixture)

    // An ordinary unfinished step, arriving while the field is empty. A window
    // with nothing to lose shows what a reload would (HIL-2563), and the step is
    // no news to announce: the session simply stands there, carrying its resend
    // cooldown onto the code screen.
    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-identifier')).toBeNull()
    expect(byId(fixture, 'auth-notice')).toBeNull()
    expect(byId(fixture, 'auth-resend-in')).not.toBeNull()
    expect(byId(fixture, 'auth-resend')).toBeNull()
  })

  it('clears the displacement notice together with the field when the session moves to a new address code', async () => {
    const world = surfaceWorld()
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      LOST_RACE_STEP,
    )
    const fixture = mountSurface(world)
    await flush(fixture)

    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    expect(byId(fixture, 'auth-notice')?.textContent?.trim()).toBe(
      LOST_RACE_STEP.message,
    )
    expect(byId(fixture, 'auth-live-polite')?.textContent).toContain(
      LOST_RACE_STEP.message,
    )

    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'fresh@example.com',
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    fixture.detectChanges()

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-identifier')).toBeNull()
    expect(byId(fixture, 'auth-notice')).toBeNull()
    expect(byId(fixture, 'auth-live-polite')?.textContent).not.toContain(
      LOST_RACE_STEP.message,
    )
    expect(byId(fixture, 'auth-resend-in')).not.toBeNull()
    expect(byId(fixture, 'auth-resend')).toBeNull()
  })

  it('clears the displacement notice on the first frame of Password changed before Continue closes it', async () => {
    const socket = authSocket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket.socket,
    })
    const scopes = new ScopeManager()
    bindSessionScope(connection, scopes)
    const pages = bindPageScope(connection, scopes)
    pages.subscribe('main')
    connection.connect()
    socket.open()
    socket.message({ type: 'handshake', data: { build: 'test-build' } })
    socket.message({
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: {
        entities: { currentUser: null },
        data: {
          authMethods: [{ key: PASSWORD_METHOD_KEY, name: null }],
          pendingAuthStep: LOST_RACE_STEP,
          pendingAck: null,
          accessLossReason: null,
        },
      },
    })
    pages.releaseOnSession()

    const dismissed = vi.fn()
    const world = {
      context: createHilosAuthContext({
        connection,
        actions,
        scopes,
        channels: [],
      }),
      gate: {
        modalOpen: createSignal(false),
        requireAuth: vi.fn(),
        dismiss: dismissed,
      },
    }
    const fixture = mountSurface(world)

    try {
      await flush(fixture)

      expect(byId(fixture, 'auth-identifier')).not.toBeNull()
      expect(byId(fixture, 'auth-notice')?.textContent?.trim()).toBe(
        LOST_RACE_STEP.message,
      )
      expect(byId(fixture, 'auth-live-polite')?.textContent).toContain(
        LOST_RACE_STEP.message,
      )

      scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_PASSWORD_CHANGED)
      fixture.detectChanges()

      expect(byId(fixture, 'auth-heading')?.textContent?.trim()).toBe(
        'Password changed',
      )
      expect(byId(fixture, 'auth-continue')).not.toBeNull()
      expect(byId(fixture, 'auth-identifier')).toBeNull()
      expect(byId(fixture, 'auth-notice')).toBeNull()
      expect(byId(fixture, 'auth-live-polite')?.textContent).not.toContain(
        LOST_RACE_STEP.message,
      )

      byId(fixture, 'auth-continue')!.click()
      await flush(fixture)

      const dismissFrame = socket.sent.find(
        (frame) =>
          frame['type'] === 'action' &&
          frame['action'] === AUTH_ACTION_DISMISS_SESSION_ACK,
      )
      expect(dismissFrame).toBeDefined()
      expect(byId(fixture, 'auth-notice')).toBeNull()
      expect(byId(fixture, 'auth-continue')?.getAttribute('aria-busy')).toBe(
        'true',
      )
      expect(dismissed).not.toHaveBeenCalled()

      socket.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: dismissFrame!['requestId'],
        outcome: 'success',
      })
      await flush(fixture)
      await flush(fixture)

      expect(dismissed).toHaveBeenCalledTimes(1)
    } finally {
      fixture.destroy()
      connection.close()
    }
  })

  it('carries the session resend cooldown when detection enters a held registration code', async () => {
    vi.useFakeTimers()
    const world = onReturnWorld('pending')
    const fixture = mountSurface(world)
    await flush(fixture)

    // First lookup consumes onReturnWorld's initial `none` reply while keeping
    // the window on a person-typed address so the session step does not steal it.
    type(fixture, 'auth-identifier', 'other@example.com')
    await detect(fixture)

    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'newcomer@example.com',
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    await flush(fixture)
    expect(byId(fixture, 'auth-identifier')).not.toBeNull()

    type(fixture, 'auth-identifier', 'newcomer@example.com')
    await detect(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-resend-in')).not.toBeNull()
    expect(byId(fixture, 'auth-resend')).toBeNull()
  })

  it('takes a window that followed its session to the code back to the field on a converge about the address it never typed', async () => {
    const world = surfaceWorld()
    const fixture = mountSurface(world)
    await flush(fixture)

    // Nobody typed here: the address on this window is the one the session
    // wrote in when the window followed it to the code (HIL-2563).
    world.context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      RESUMED_CODE_STEP,
    )
    await flush(fixture)
    expect(byId(fixture, 'auth-code')).not.toBeNull()

    // A converge about another address is somebody else's news.
    const canceled = {
      identifier: 'other@example.com',
      step: 'identifier',
      intent: 'register',
      code: null,
      message: null,
    }
    world.emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data: canceled })
    await flush(fixture)
    expect(byId(fixture, 'auth-code')).not.toBeNull()

    // The registration of this address is canceled in another tab, and the
    // window that only followed it goes back to the field like every other.
    world.emitProjectSignal({
      type: AUTH_CONVERGE_SIGNAL,
      data: { ...canceled, identifier: RESUMED_CODE_STEP.identifier },
    })
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).toBeNull()
    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
  })

  it('leaves a window on another address where it stands, password and all, even if the step carries words', async () => {
    vi.useFakeTimers()
    const world = magicLinkWorld()
    const fixture = mountSurface(world)
    type(fixture, 'auth-identifier', 'someone@example.com')
    await detect(fixture)
    type(fixture, 'auth-password', 'still typing')

    world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'other@example.com',
      message: 'An ordinary resume does not announce this.',
    })
    await flush(fixture)
    expect(byId(fixture, 'auth-code')).toBeNull()
    expect(byId(fixture, 'auth-notice')).toBeNull()
    expect((byId(fixture, 'auth-password') as HTMLInputElement).value).toBe(
      'still typing',
    )
  })

  it.each([
    {
      kind: 'email',
      identifier: 'someone@example.com',
      status: 'active',
      signInBlock: 'no_channel',
      registrationBlock: null,
      row: 'auth-error',
    },
    {
      kind: 'phone',
      identifier: '+12025550123',
      status: 'active',
      signInBlock: 'no_channel',
      registrationBlock: null,
      row: 'auth-error',
    },
    {
      kind: 'email',
      identifier: 'someone@example.com',
      status: 'none',
      signInBlock: null,
      registrationBlock: 'closed',
      row: 'auth-identifier-hint',
    },
    {
      kind: 'email',
      identifier: 'someone@example.com',
      status: 'none',
      signInBlock: null,
      registrationBlock: 'no_channel',
      row: 'auth-identifier-hint',
    },
  ])(
    'shows detection words for $status/$kind/$registrationBlock',
    async ({
      kind,
      identifier,
      status,
      signInBlock,
      registrationBlock,
      row,
    }) => {
      vi.useFakeTimers()
      const world = surfaceWorld()
      const message =
        '<b>The server explains why this address cannot continue.</b>'
      vi.spyOn(world.context.actions, 'dispatch').mockReturnValue({
        requestId: 'refused-detection',
        loading: createSignal(false),
        done: Promise.resolve({
          reply: {
            identifier,
            normalized: identifier,
            kind,
            status,
            methods: [],
            registerable: [],
            registrationBlock,
            signInBlock,
            message,
          },
        }),
      } as ActionHandle)
      const fixture = mountSurface(world)
      type(fixture, 'auth-identifier', identifier)
      await detect(fixture)

      const shown = byId(fixture, row)!
      if (row === 'auth-error') {
        expect(shown.querySelector('.text-truncate')!.textContent).toBe(message)
      } else {
        expect(shown.textContent).toBe(` ${message} `)
      }
      expect(shown.querySelector('b')).toBeNull()
      expect(byId(fixture, 'auth-password')).toBeNull()
      expect(byId(fixture, 'auth-submit')).toBeNull()
      if (status === 'active')
        expect(byId(fixture, 'auth-identifier-hint')).toBeNull()
    },
  )

  it('uses the empty consent reply sentence in the existing unpublished slot', async () => {
    vi.useFakeTimers()
    const world = registrableWorld()
    const original = world.context.actions.dispatch.bind(world.context.actions)
    const unpublishedMessage =
      '<b>This project is still preparing its terms.</b>'
    vi.spyOn(world.context.actions, 'dispatch').mockImplementation(
      (action, payload, options) =>
        action === AUTH_ACTION_LEGAL_CONSENT
          ? ({
              requestId: 'unpublished-consent',
              loading: createSignal(false),
              done: Promise.resolve({
                reply: { ...consentTerms(), documents: [], unpublishedMessage },
              }),
            } as ActionHandle)
          : original(action, payload, options),
    )
    const fixture = mountSurface(world)
    type(fixture, 'auth-identifier', 'newcomer@example.com')
    await detect(fixture)
    await submit(fixture)

    const unpublished = byId(fixture, 'legal-consent-unpublished')!
    expect(unpublished.textContent).toBe(` ${unpublishedMessage} `)
    expect(unpublished.querySelector('b')).toBeNull()
    expect(byId(fixture, 'auth-consent-accept')).toBeNull()
    expect(byId(fixture, 'auth-error')).toBeNull()
    expect((byId(fixture, 'auth-submit') as HTMLButtonElement).disabled).toBe(
      true,
    )
    expect((byId(fixture, 'auth-restart') as HTMLButtonElement).disabled).toBe(
      false,
    )
  })
})

it('renders red cancel button on proven_identifier and cancelling dispatches hilos_cancel_registration and returns to address', async () => {
  vi.useFakeTimers()
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const world = onReturnWorld('proven', dispatched)
  const fixture = mountSurface(world)
  try {
    const input = byId(fixture, 'auth-identifier') as HTMLInputElement
    input.value = 'newcomer@example.com'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    byId(fixture, 'auth-restart')!.click()
    await flush(fixture)

    const resume = byId(
      fixture,
      'auth-resume-password',
    ) as HTMLButtonElement | null
    expect(resume).not.toBeNull()
    expect(resume?.disabled).toBe(false)

    const cancel = byId(
      fixture,
      'auth-cancel-registration',
    ) as HTMLButtonElement | null
    expect(cancel).not.toBeNull()
    expect(cancel?.type).toBe('button')
    expect(cancel?.textContent?.trim()).toBe('Cancel registration')
    expect(cancel?.classList.contains('text-danger')).toBe(true)
    expect(cancel?.disabled).toBe(false)

    cancel?.click()
    await flush(fixture)
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)

    expect(
      dispatched.filter((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION),
    ).toHaveLength(1)
    expect(
      dispatched.find((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION)
        ?.payload,
    ).toEqual({})

    expect(byId(fixture, 'auth-identifier')).not.toBeNull()
    expect(byId(fixture, 'auth-cancel-registration')).toBeNull()
    expect((fixture.nativeElement as HTMLElement).textContent).toContain(
      'Create your account',
    )
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

it('disables cancel button on proven_identifier when detection is outdated', async () => {
  vi.useFakeTimers()
  const world = onReturnWorld('proven')
  const fixture = mountSurface(world)
  try {
    const input = byId(fixture, 'auth-identifier') as HTMLInputElement
    input.value = 'newcomer@example.com'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    byId(fixture, 'auth-restart')!.click()
    await flush(fixture)

    const cancel = byId(
      fixture,
      'auth-cancel-registration',
    ) as HTMLButtonElement | null
    expect(cancel).not.toBeNull()
    expect(cancel?.disabled).toBe(false)

    const retypedInput = byId(fixture, 'auth-identifier') as HTMLInputElement
    retypedInput.value = 'newcomer@example.co'
    retypedInput.dispatchEvent(new Event('input', { bubbles: true }))
    await flush(fixture)
    expect(
      (byId(fixture, 'auth-cancel-registration') as HTMLButtonElement | null)
        ?.disabled,
    ).toBe(true)
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

it('offers the code a returning browser already holds, and goes back to it sending nothing', async () => {
  vi.useFakeTimers()
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const world = onReturnWorld('pending', dispatched)
  const fixture = mountSurface(world)
  try {
    // A free registrable address goes to the terms screen, and the plain return
    // to the field asks the lookup again — which now hears that this browser
    // holds a code for the address, so the field offers that code rather than a
    // second registration (HIL-651).
    const input = byId(fixture, 'auth-identifier') as HTMLInputElement
    input.value = 'newcomer@example.com'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    byId(fixture, 'auth-submit')!
      .closest('form')!
      .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await flush(fixture)
    byId(fixture, 'auth-restart')!.click()
    await flush(fixture)

    expect(byId(fixture, 'auth-heading')?.textContent?.trim()).toBe(
      'You already have a code',
    )
    expect((byId(fixture, 'auth-identifier') as HTMLInputElement).value).toBe(
      'newcomer@example.com',
    )
    expect(byId(fixture, 'auth-password')).toBeNull()
    const resume = byId(fixture, 'auth-resume-code') as HTMLButtonElement | null
    expect(resume?.textContent?.trim()).toBe('Enter the code')
    expect(resume?.disabled).toBe(false)

    // The way back is purely local: the code is already on its way, so nothing
    // is sent and no second letter is ordered.
    const sent = dispatched.length
    resume?.click()
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-heading')?.textContent?.trim()).toBe(
      'Confirm your email',
    )
    expect(dispatched).toHaveLength(sent)
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

it('toggles password visibility for sign-in, registration, and recovery without form submit or dispatch', async () => {
  vi.useFakeTimers()
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const world = magicLinkWorld(dispatched)
  const fixture = mountSurface(world)
  try {
    const idInput = byId(fixture, 'auth-identifier') as HTMLInputElement
    idInput.value = 'someone@example.com'
    idInput.dispatchEvent(new Event('input', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)

    const pwInput = byId(fixture, 'auth-password') as HTMLInputElement
    expect(pwInput).not.toBeNull()
    expect(pwInput.type).toBe('password')
    expect(pwInput.getAttribute('autocomplete')).toBe('current-password')

    const pwToggle = byId(fixture, 'auth-password-toggle') as HTMLButtonElement
    expect(pwToggle).not.toBeNull()
    expect(pwToggle.type).toBe('button')
    expect(pwToggle.getAttribute('aria-label')).toBe('Show password')
    expect(pwToggle.getAttribute('title')).toBe('Show password')
    expect(pwToggle.getAttribute('aria-controls')).toBe('auth-password')
    expect(pwToggle.getAttribute('aria-pressed')).toBeNull()
    expect(pwToggle.querySelector('.bi-eye')).not.toBeNull()

    pwInput.value = 'secret-pass-1'
    pwInput.dispatchEvent(new Event('input', { bubbles: true }))
    await flush(fixture)

    const dispatchCountBeforeToggle = dispatched.length

    pwToggle.click()
    await flush(fixture)

    expect(pwInput.type).toBe('text')
    expect(pwInput.value).toBe('secret-pass-1')
    expect(pwInput.getAttribute('autocomplete')).toBe('current-password')
    expect(pwToggle.getAttribute('aria-label')).toBe('Hide password')
    expect(pwToggle.getAttribute('title')).toBe('Hide password')
    expect(pwToggle.querySelector('.bi-eye-slash')).not.toBeNull()
    expect(dispatched.length).toBe(dispatchCountBeforeToggle)

    pwInput.value = 'secret-pass-2'
    pwInput.dispatchEvent(new Event('input', { bubbles: true }))
    await flush(fixture)
    expect(pwInput.type).toBe('text')
    expect(pwInput.value).toBe('secret-pass-2')

    pwToggle.click()
    await flush(fixture)
    expect(pwInput.type).toBe('password')
    expect(pwToggle.getAttribute('aria-label')).toBe('Show password')
    expect(pwToggle.querySelector('.bi-eye')).not.toBeNull()
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

it('resets password visibility across context changes (address, step, intent)', async () => {
  vi.useFakeTimers()
  const world = magicLinkWorld()
  world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
    ...PROVED_REGISTRATION_STEP,
    intent: 'register',
  })
  const fixture = mountSurface(world)
  try {
    await flush(fixture)

    const newPwInput = byId(fixture, 'auth-new-password') as HTMLInputElement
    const newPwToggle = byId(
      fixture,
      'auth-new-password-toggle',
    ) as HTMLButtonElement
    expect(newPwInput).not.toBeNull()
    expect(newPwToggle).not.toBeNull()
    expect(newPwInput.type).toBe('password')
    expect(newPwInput.getAttribute('autocomplete')).toBe('new-password')

    newPwToggle.click()
    await flush(fixture)
    expect(newPwInput.type).toBe('text')

    fixture.destroy()
    TestBed.resetTestingModule()

    const recoveryWorld = magicLinkWorld()
    recoveryWorld.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const recFixture = mountSurface(recoveryWorld)
    try {
      await flush(recFixture)

      const recPwInput = byId(
        recFixture,
        'auth-new-password',
      ) as HTMLInputElement
      const recPwToggle = byId(
        recFixture,
        'auth-new-password-toggle',
      ) as HTMLButtonElement
      expect(recPwInput).not.toBeNull()
      expect(recPwToggle).not.toBeNull()
      expect(recPwInput.type).toBe('password')
      expect(recPwToggle.getAttribute('aria-label')).toBe('Show password')

      recPwToggle.click()
      await flush(recFixture)
      expect(recPwInput.type).toBe('text')
      expect(recPwToggle.getAttribute('aria-label')).toBe('Hide password')
    } finally {
      recFixture.destroy()
      TestBed.resetTestingModule()
    }
  } finally {
    vi.useRealTimers()
  }
})

it('omits toggle buttons when password fields are absent from DOM', async () => {
  vi.useFakeTimers()
  const world = surfaceWorld()
  world.context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
    identifier: null,
    kind: null,
    intent: 'login',
    step: 'second_factor',
    channel: null,
    expiresAt: Date.now() + 600000,
    code: null,
    message: null,
    secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
  })
  const fixture = mountSurface(world)
  try {
    await flush(fixture)

    expect(byId(fixture, 'auth-password')).toBeNull()
    expect(byId(fixture, 'auth-password-toggle')).toBeNull()
    expect(byId(fixture, 'auth-new-password')).toBeNull()
    expect(byId(fixture, 'auth-new-password-toggle')).toBeNull()
    expect(byId(fixture, 'auth-cancel-registration')).toBeNull()
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
  }
})

it('shows the server refusal above actions on the code_expired step during registration renewal and clears on retry (HIL-1770)', async () => {
  vi.useFakeTimers()
  const registrationRefusalMessage =
    'Custom registration quota reached for this domain. Please wait 24 hours before requesting another code.'
  let registerAttempts = 0
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_REGISTER) {
        registerAttempts += 1
        if (registerAttempts === 1) {
          return {
            requestId: `register-${registerAttempts}`,
            loading: createSignal(false),
            done: Promise.resolve({
              reply: {
                ok: false,
                code: 'send_cap_reached',
                message: registrationRefusalMessage,
              },
            }),
          } as unknown as ActionHandle
        }

        return {
          requestId: `register-${registerAttempts}`,
          loading: createSignal(false),
          done: Promise.resolve({
            reply: {
              ok: true,
              resendAt: Date.now() - 1,
              expiresAt: Date.now() + 60_000,
            },
          }),
        } as unknown as ActionHandle
      }

      return {
        requestId: `req-${dispatched.length}`,
        loading: createSignal(false),
        done: Promise.resolve({ reply: undefined }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  const context = createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [],
  })
  context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
    identifier: 'someone@example.com',
    kind: 'email',
    intent: 'register',
    step: 'code',
    channel: null,
    expiresAt: Date.now() + 10_000,
    resendAt: Date.now() + 5_000,
    code: null,
    message: null,
  })
  const gate: AuthGate = {
    modalOpen: createSignal(false),
    requireAuth: vi.fn(),
    dismiss: vi.fn(),
  }
  const fixture = mountSurface({ context, gate })
  try {
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    await vi.advanceTimersByTimeAsync(10_000)
    await flush(fixture)

    // Before refusal: only auth-error-slot stands between alert and actions.
    const expiredAlert = byId(fixture, 'auth-code-expired')
    expect(expiredAlert).not.toBeNull()
    expect(expiredAlert?.textContent).toContain('That code has expired.')
    const slot = byId(fixture, 'auth-error-slot')
    expect(slot).not.toBeNull()
    const actionsBlock = byId(fixture, 'auth-step-actions')
    expect(actionsBlock).not.toBeNull()
    expect(actionsBlock?.classList.contains('mt-auto')).toBe(true)
    const errorHost = slot?.parentElement as HTMLElement | null
    expect(errorHost?.tagName.toLowerCase()).toBe('hilos-form-error')
    expect(expiredAlert?.nextElementSibling).toBe(errorHost)
    expect(errorHost?.nextElementSibling).toBe(actionsBlock)

    const idle = byId(fixture, 'auth-error-idle')
    expect(idle).not.toBeNull()
    const idleSnapshot = idle?.cloneNode(true) as HTMLElement
    expect(idle?.classList.contains('invisible')).toBe(true)
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(byId(fixture, 'auth-error')).toBeNull()
    expect(byId(fixture, 'auth-error-details')).toBeNull()

    const liveAssertive = byId(fixture, 'auth-live-assertive')
    expect(liveAssertive?.textContent?.trim()).toBe('')
    expect(byId(fixture, 'auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Renew: first attempt fails with server refusal without next.
    byId(fixture, 'auth-code-renew')?.click()
    await flush(fixture)

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(dispatched[0]?.payload).toEqual({ email: 'someone@example.com' })

    // Stays on code_expired: code field and Confirm do not reappear.
    expect(byId(fixture, 'auth-code-expired')).not.toBeNull()
    expect(byId(fixture, 'auth-code-expired')?.textContent).toContain(
      'That code has expired.',
    )
    expect(byId(fixture, 'auth-code')).toBeNull()
    expect(byId(fixture, 'auth-submit')).toBeNull()

    // Visible error row shown with verbatim server message before actions.
    const errorRow = slot?.querySelector(
      '[data-id="auth-error"]',
    ) as HTMLElement | null
    expect(errorRow).not.toBeNull()
    expect(errorRow?.textContent?.trim()).toBe(registrationRefusalMessage)
    expect(byId(fixture, 'auth-error-idle')).toBeNull()
    expect(errorRow?.querySelector('.text-truncate')?.textContent?.trim()).toBe(
      registrationRefusalMessage,
    )
    expect(errorRow?.getAttribute('role')).toBeNull()
    expect(errorRow?.getAttribute('aria-live')).toBeNull()
    expect(slot?.getAttribute('role')).toBeNull()
    expect(slot?.getAttribute('aria-live')).toBeNull()

    // No second alert element carries this phrase.
    const alertsWithRefusal = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll('.alert'),
    ).filter((node) => node.textContent?.includes(registrationRefusalMessage))
    expect(alertsWithRefusal).toHaveLength(1)
    expect(alertsWithRefusal[0]?.getAttribute('data-id')).toBe('auth-error')

    // Live assertive is the same node and carries exactly one copy.
    expect(byId(fixture, 'auth-live-assertive')).toBe(liveAssertive)
    expect(liveAssertive?.textContent?.trim()).toBe(registrationRefusalMessage)
    expect(byId(fixture, 'auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Details button and modal.
    const detailsButton = errorRow?.querySelector(
      '[data-id="auth-error-details"]',
    ) as HTMLElement | null
    expect(detailsButton).not.toBeNull()
    expect(detailsButton?.getAttribute('aria-label')).toBe('Show error details')
    detailsButton?.click()
    await flush(fixture)
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(byId(fixture, 'auth-error-full')?.textContent?.trim()).toBe(
      registrationRefusalMessage,
    )

    // Twin parity: row and idle classes match (modulo invisible), icons and truncated span match.
    const rowClasses = Array.from(errorRow?.classList ?? []).sort()
    const idleClasses = Array.from(idleSnapshot.classList)
      .filter((c) => c !== 'invisible')
      .sort()
    expect(idleClasses).toEqual(rowClasses)
    expect(idleSnapshot.querySelector('i.bi-exclamation-circle')).not.toBeNull()
    expect(errorRow?.querySelector('i.bi-exclamation-circle')).not.toBeNull()
    expect(idleSnapshot.querySelector('span.text-truncate')).not.toBeNull()
    expect(errorRow?.querySelector('span.text-truncate')).not.toBeNull()
    expect(
      Array.from(
        idleSnapshot.querySelector('span.btn')?.classList ?? [],
      ).sort(),
    ).toEqual(Array.from(detailsButton?.classList ?? []).sort())
    expect(idleSnapshot.querySelector('button')).toBeNull()

    // Code height twin keeps its ERROR_ROW_TWIN_CLASS and structure.
    const roomIdle = byId(fixture, 'auth-step-room-idle')
    expect(roomIdle?.classList.contains('invisible')).toBe(true)
    expect(roomIdle?.getAttribute('aria-hidden')).toBe('true')
    expect(roomIdle?.hasAttribute('inert')).toBe(true)
    expect(roomIdle?.children).toHaveLength(4)
    expect(roomIdle?.querySelector('[data-id]')).toBeNull()
    expect(
      roomIdle?.querySelector('form, input, select, textarea, button'),
    ).toBeNull()
    expect(roomIdle?.querySelector('[data-autofocus]')).toBeNull()
    const codeTwin = roomIdle?.children.item(1) as HTMLElement
    expect(codeTwin).not.toBeNull()
    const errorTwinInCode = codeTwin.querySelector('.alert.alert-danger')
    expect(errorTwinInCode).not.toBeNull()
    expect(
      Array.from(
        errorTwinInCode?.querySelector('.btn')?.classList ?? [],
      ).sort(),
    ).toEqual(Array.from(detailsButton?.classList ?? []).sort())

    // Second renew attempt: clears the old refusal, closes details, transitions to code.
    byId(fixture, 'auth-code-renew')?.click()
    for (let i = 0; i < 5; i++) {
      await Promise.resolve()
    }
    await flush(fixture)

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(document.querySelector('[data-id="auth-error-full"]')).toBeNull()
    expect(byId(fixture, 'auth-code-expired')).toBeNull()
    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-expires-in')).not.toBeNull()
    expect(byId(fixture, 'auth-submit')).not.toBeNull()
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
    document.body.innerHTML = ''
  }
})

it('shows the server refusal above actions on the code_expired step during phone sign-in renewal and clears on retry (HIL-1770)', async () => {
  vi.useFakeTimers()
  const phoneRefusalMessage =
    'Custom phone SMS rate limit reached: please wait 24 hours before requesting another verification code.'
  let phoneAttempts = 0
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const projectListeners: Array<(signal: ProjectSignal) => void> = []
  const connection = {
    on: (event: string, listener: (payload: never) => void) => {
      if (event === 'projectSignal') {
        projectListeners.push(
          listener as unknown as (signal: ProjectSignal) => void,
        )
        return () => {
          const idx = projectListeners.indexOf(
            listener as unknown as (signal: ProjectSignal) => void,
          )
          if (idx >= 0) {
            projectListeners.splice(idx, 1)
          }
        }
      }
      return () => undefined
    },
  } as unknown as HilosConnection

  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_REQUEST_PHONE_CODE) {
        phoneAttempts += 1
        const ticket = `phone-send-${phoneAttempts}`
        if (phoneAttempts === 1) {
          for (const listener of [...projectListeners]) {
            listener({
              type: SIGNAL_CODE_SEND_PROGRESS,
              data: {
                ticket,
                reason: 'code_cap_reached',
                state: CODE_SEND_STATE_FAILED,
                message: phoneRefusalMessage,
                channel: 'sms',
                detail: null,
                resendAt: null,
                expiresAt: null,
              },
            } as unknown as ProjectSignal)
          }
          return {
            requestId: `req-phone-${phoneAttempts}`,
            loading: createSignal(false),
            done: Promise.resolve({ reply: { ticket } }),
          } as unknown as ActionHandle
        }

        for (const listener of [...projectListeners]) {
          listener({
            type: SIGNAL_CODE_SEND_PROGRESS,
            data: {
              ticket,
              reason: 'code_sent',
              state: CODE_SEND_STATE_SENT,
              message: null,
              channel: 'sms',
              detail: null,
              resendAt: Date.now() - 1,
              expiresAt: Date.now() + 60_000,
            },
          } as unknown as ProjectSignal)
        }
        return {
          requestId: `req-phone-${phoneAttempts}`,
          loading: createSignal(false),
          done: Promise.resolve({ reply: { ticket } }),
        } as unknown as ActionHandle
      }

      return {
        requestId: `req-${dispatched.length}`,
        loading: createSignal(false),
        done: Promise.resolve({ reply: undefined }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  const context = createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [SMS_CODE_CHANNEL],
  })
  context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
    identifier: '+15550100',
    kind: 'phone',
    intent: 'login',
    step: 'code',
    channel: 'sms',
    expiresAt: Date.now() + 10_000,
    code: null,
    message: null,
  })
  const gate: AuthGate = {
    modalOpen: createSignal(false),
    requireAuth: vi.fn(),
    dismiss: vi.fn(),
  }
  const fixture = mountSurface({ context, gate })
  try {
    await flush(fixture)

    expect(byId(fixture, 'auth-code')).not.toBeNull()
    await vi.advanceTimersByTimeAsync(10_000)
    await flush(fixture)

    // Before refusal: slot is positioned between code_expired alert and actions.
    const expiredAlert = byId(fixture, 'auth-code-expired')
    expect(expiredAlert).not.toBeNull()
    const slot = byId(fixture, 'auth-error-slot')
    expect(slot).not.toBeNull()
    const actionsBlock = byId(fixture, 'auth-step-actions')
    expect(actionsBlock).not.toBeNull()
    expect(actionsBlock?.classList.contains('mt-auto')).toBe(true)
    const errorHost = slot?.parentElement as HTMLElement | null
    expect(errorHost?.tagName.toLowerCase()).toBe('hilos-form-error')
    expect(expiredAlert?.nextElementSibling).toBe(errorHost)
    expect(errorHost?.nextElementSibling).toBe(actionsBlock)

    const idle = byId(fixture, 'auth-error-idle')
    expect(idle).not.toBeNull()
    expect(idle?.classList.contains('invisible')).toBe(true)
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(byId(fixture, 'auth-error')).toBeNull()
    expect(byId(fixture, 'auth-error-details')).toBeNull()

    // Renew: dispatches hilos_request_phone_code, stays on code_expired on refusal.
    byId(fixture, 'auth-code-renew')?.click()
    for (let i = 0; i < 5; i++) {
      await Promise.resolve()
    }
    await flush(fixture)

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(dispatched[0]?.payload).toEqual({
      phone: '+15550100',
      channel: 'sms',
    })

    expect(byId(fixture, 'auth-code-expired')).not.toBeNull()
    expect(byId(fixture, 'auth-code')).toBeNull()
    expect(byId(fixture, 'auth-submit')).toBeNull()

    // Shows server refusal message verbatim.
    const errorRow = slot?.querySelector(
      '[data-id="auth-error"]',
    ) as HTMLElement | null
    expect(errorRow).not.toBeNull()
    expect(errorRow?.textContent?.trim()).toBe(phoneRefusalMessage)
    expect(byId(fixture, 'auth-error-idle')).toBeNull()
    expect(errorRow?.querySelector('.text-truncate')?.textContent?.trim()).toBe(
      phoneRefusalMessage,
    )
    expect(errorRow?.getAttribute('role')).toBeNull()
    expect(errorRow?.getAttribute('aria-live')).toBeNull()
    expect(slot?.getAttribute('role')).toBeNull()
    expect(slot?.getAttribute('aria-live')).toBeNull()

    expect(byId(fixture, 'auth-live-assertive')?.textContent?.trim()).toBe(
      phoneRefusalMessage,
    )
    expect(byId(fixture, 'auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Details button and modal dialog.
    const detailsButton = errorRow?.querySelector(
      '[data-id="auth-error-details"]',
    ) as HTMLElement | null
    expect(detailsButton?.getAttribute('aria-label')).toBe('Show error details')
    detailsButton?.click()
    await flush(fixture)
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(byId(fixture, 'auth-error-full')?.textContent?.trim()).toBe(
      phoneRefusalMessage,
    )

    // Subsequent attempt clears refusal and successfully transitions back to code screen.
    byId(fixture, 'auth-code-renew')?.click()
    for (let i = 0; i < 5; i++) {
      await Promise.resolve()
    }
    await flush(fixture)

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(document.querySelector('[data-id="auth-error-full"]')).toBeNull()
    expect(byId(fixture, 'auth-code-expired')).toBeNull()
    expect(byId(fixture, 'auth-code')).not.toBeNull()
    expect(byId(fixture, 'auth-expires-in')).not.toBeNull()
    expect(byId(fixture, 'auth-submit')).not.toBeNull()
  } finally {
    fixture.destroy()
    TestBed.resetTestingModule()
    vi.useRealTimers()
    document.body.innerHTML = ''
  }
})

/**
 * A context that reaches a number by SMS first and by Telegram beside it, whose
 * lookup answers a number with an account. An order for a code is answered with
 * its ticket, and the send line of that ticket closes it the way the server does
 * when Telegram cannot reach the number (HIL-492).
 *
 * @returns The context and gate to mount with, and the dispatch log.
 */
function unreachableTelegramWorld(): {
  context: HilosAuthContext
  gate: AuthGate
  dispatched: Array<{ action: string; payload: Record<string, unknown> }>
} {
  const dispatched: Array<{
    action: string
    payload: Record<string, unknown>
  }> = []
  const listeners: Array<(signal: ProjectSignal) => void> = []
  const connection = {
    on: (event: string, listener: (payload: never) => void) => {
      if (event !== 'projectSignal') {
        return () => undefined
      }
      const typed = listener as unknown as (signal: ProjectSignal) => void
      listeners.push(typed)

      return () => {
        const index = listeners.indexOf(typed)
        if (index >= 0) {
          listeners.splice(index, 1)
        }
      }
    },
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_REQUEST_PHONE_CODE) {
        const ticket = `phone-send-${dispatched.length}`
        for (const listener of [...listeners]) {
          listener({
            type: SIGNAL_CODE_SEND_PROGRESS,
            data: {
              ticket,
              reason: AUTH_CODE_REASON_CHANNEL_UNAVAILABLE,
              state: CODE_SEND_STATE_FAILED,
              message: 'Telegram cannot reach this number.',
              channel: payload['channel'],
              detail: null,
              resendAt: null,
              expiresAt: null,
            },
          } as unknown as ProjectSignal)
        }

        return {
          requestId: `req-${dispatched.length}`,
          loading: createSignal(false),
          done: Promise.resolve({ reply: { ticket } }),
        } as unknown as ActionHandle
      }
      const identifier = String(payload['identifier'] ?? '')
      const reply =
        action === AUTH_ACTION_DETECT_IDENTIFIER
          ? {
              identifier,
              normalized: identifier,
              kind: 'phone',
              status: 'active',
              methods: [SMS_CODE_CHANNEL.key],
              registerable: [],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : undefined

      return {
        requestId: `req-${dispatched.length}`,
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    dispatched,
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: vi.fn(),
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: SMS_CODE_CHANNEL.key, name: null }]),
      actions,
      channels: [SMS_CODE_CHANNEL, TELEGRAM_CODE_CHANNEL],
    }),
  }
}

/**
 * Type into a field of the mounted screen the way a person does.
 *
 * @param fixture The mounted surface.
 * @param id The `data-id` of the field.
 * @param value What the person types.
 */
function typeInto(
  fixture: ComponentFixture<HilosAuthSurface>,
  id: string,
  value: string,
): void {
  const field = byId(fixture, id) as HTMLInputElement
  field.value = value
  field.dispatchEvent(new Event('input'))
  fixture.detectChanges()
}

// A pressed icon method or channel leaves the field for the step it opens in the
// same turn, so the field's group is seen in flight through its own submit: Sign
// in is the pressed button, and the icons beside it are the others (HIL-1768).
describe('HilosAuthSurface locks a pressed button at once and the others by its flight (HIL-1768)', () => {
  afterEach(() => {
    TestBed.resetTestingModule()
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  it('keeps a pressed Sign in live-looking until its spinner while the link icon beside it goes off at once', async () => {
    vi.useFakeTimers()
    const world = magicLinkWorld()
    const dispatch = vi.spyOn(world.context.actions, 'dispatch')
    const sentActions = (): string[] =>
      dispatch.mock.calls.map(([action]) => action)
    const fixture = mountSurface(world)
    typeInto(fixture, 'auth-identifier', 'someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    typeInto(fixture, 'auth-password', 'correct horse')

    let refuse!: (error: ActionError) => void
    dispatch.mockReturnValueOnce({
      requestId: 'login',
      loading: createSignal(false),
      done: new Promise((_resolve, reject) => {
        refuse = reject
      }),
    } as unknown as ActionHandle)
    const submit = byId(fixture, 'auth-submit') as HTMLButtonElement
    const link = byId(fixture, 'auth-icon-magic-link') as HTMLButtonElement
    const form = submit.closest('form') as HTMLFormElement
    const spinner = (): Element | null =>
      submit.querySelector('[data-id="loading-button-spinner"]')
    const resubmit = (): void => {
      form.dispatchEvent(new Event('submit', { cancelable: true }))
    }
    expect(link.disabled).toBe(false)

    submit.click()
    await flush(fixture)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])
    // The pressed button is locked at once and keeps its look; the icon beside
    // it is off natively from the same moment, by a flight that is not its own.
    expect(submit.getAttribute('aria-busy')).toBe('true')
    expect(submit.getAttribute('aria-disabled')).toBe('true')
    expect(submit.disabled).toBe(false)
    expect(submit.classList.contains('disabled')).toBe(false)
    expect(link.disabled).toBe(true)
    expect(link.hasAttribute('aria-busy')).toBe(false)

    submit.click()
    resubmit()
    link.click()
    await flush(fixture)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    fixture.detectChanges()
    expect(spinner()).toBeNull()
    expect(submit.classList.contains('disabled')).toBe(false)
    await vi.advanceTimersByTimeAsync(1)
    fixture.detectChanges()
    expect(spinner()).not.toBeNull()
    expect(submit.classList.contains('disabled')).toBe(true)
    expect(submit.disabled).toBe(false)

    submit.click()
    resubmit()
    await flush(fixture)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    refuse(new ActionError(AUTH_ACTION_LOGIN, 'fail', 'Incorrect password'))
    await vi.advanceTimersByTimeAsync(0)
    await flush(fixture)
    expect(fixture.nativeElement.textContent).toContain('Incorrect password')
    expect(submit.hasAttribute('aria-busy')).toBe(false)
    expect(submit.hasAttribute('aria-disabled')).toBe(false)
    expect(spinner()).toBeNull()
    expect(link.disabled).toBe(false)
    fixture.destroy()
  })

  it('keeps a channel that cannot reach the number off while the send beside it stays live', async () => {
    vi.useFakeTimers()
    const world = unreachableTelegramWorld()
    const phoneCodeOrders = () =>
      world.dispatched.filter(
        (call) => call.action === AUTH_ACTION_REQUEST_PHONE_CODE,
      )
    const fixture = mountSurface(world)
    typeInto(fixture, 'auth-identifier', '+15551234567')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(fixture)
    expect(
      (byId(fixture, 'auth-channel-telegram') as HTMLButtonElement).disabled,
    ).toBe(false)

    byId(fixture, 'auth-channel-telegram')?.click()
    await flush(fixture)
    await flush(fixture)
    expect(phoneCodeOrders()).toHaveLength(1)
    expect(phoneCodeOrders()[0]?.payload).toMatchObject({ channel: 'telegram' })

    // Back on the number with nothing in flight: the channel it was sent over
    // stays off for the reason the server gave, the main send stays live.
    const telegram = byId(fixture, 'auth-channel-telegram') as HTMLButtonElement
    const sms = byId(fixture, 'auth-channel-sms') as HTMLButtonElement
    expect(fixture.nativeElement.textContent).toContain(
      'Telegram cannot reach this number',
    )
    expect(telegram.disabled).toBe(true)
    expect(telegram.hasAttribute('aria-busy')).toBe(false)
    expect(sms.disabled).toBe(false)
    expect(sms.hasAttribute('aria-disabled')).toBe(false)

    telegram.click()
    await flush(fixture)
    expect(phoneCodeOrders()).toHaveLength(1)
    fixture.destroy()
  })
})
