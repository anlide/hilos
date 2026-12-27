// The React peer of vue/src/auth/HilosAuthSurface.test.ts, mounting the same two
// registries: the poorest one a deployment can declare (ONE method, the
// password, and no channels, providers, passkey or magic link) and the
// magic-link one, for the screen that has no equivalent anywhere else — a
// waiting screen that also takes a code (HIL-606).
//
// What is asserted is exactly that: the surface renders, it offers no way in
// that was not declared, and its submit path reaches the wire. The flow
// machine's own behavior is covered by core's authFlow spec and is not
// re-tested here. And one registry with a provider (HIL-926), for where a trip
// that ended on the park lands: the surface's half of that answer lives only
// here.
import { consentTerms } from '../../core/test/legal/consentFixture.js'

import {
  ActionError,
  ActionLifecycle,
  AUTH_ACTION_CANCEL_REGISTRATION,
  AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS,
  AUTH_ACTION_CONFIRM_MAGIC_LINK_CODE,
  AUTH_ACTION_DETECT_IDENTIFIER,
  AUTH_ACTION_DISMISS_SESSION_ACK,
  AUTH_ACTION_LEGAL_CONSENT,
  AUTH_ACTION_LOGIN,
  AUTH_ACTION_OAUTH_START,
  AUTH_ACTION_REGISTER,
  AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
  AUTH_ACTION_REQUEST_MAGIC_LINK,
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
  type AuthGate,
  type AuthMethodEntry,
  type HilosAuthContext,
  type HilosConnection,
  type ProjectSignal,
  type WebSocketLike,
} from '@hilos/core/base'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { HilosAuthSurface } from '../src/auth/HilosAuthSurface.js'
import { HilosAuthGateContext } from '../src/auth/hilosAuthGateContext.js'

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

/** The dispatch calls one mounted surface made, in order. */
type Dispatched = Array<{ action: string; payload: Record<string, unknown> }>

// The session slot the surface reads its ack from — the default of
// `sessionPendingAck`, which is what the surface asks for (sessionScope.ts).
const PENDING_ACK_SLOT = 'pendingAck'

// The session slot the surface reads the delivery answer from — the default of
// `sessionCodeDelivery` (sessionScope.ts).
const CODE_DELIVERY_SLOT = 'codeDelivery'

// The session slot the unfinished auth step arrives in — the default of
// `sessionPendingAuthStep` (sessionScope.ts), read the same way.
const PENDING_AUTH_STEP_SLOT = 'pendingAuthStep'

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

/** The handshake node of a held sign-in: the code step, naming nobody. */
const HELD_STEP = {
  identifier: null,
  kind: null,
  intent: 'login',
  step: 'second_factor',
  channel: null,
  expiresAt: Date.now() + 600000,
  code: null,
  message: null,
  secondFactor: { trustDeviceDays: 30, resetEffectiveAt: null },
}

/**
 * A context whose lookup answers with an account that exists and carries
 * `methods`; every other dispatch is recorded and resolved with nothing.
 *
 * @param methods The methods the answered account signs in with.
 * @param refuseLogin Answer the sign-in with a refusal instead of a success.
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function contextAnswering(
  methods: readonly string[],
  refuseLogin = false,
): {
  context: HilosAuthContext
  dispatched: Dispatched
  emitProjectSignal: (signal: { type: string; data: unknown }) => void
} {
  const dispatched: Dispatched = []
  const projectListeners: Array<
    (signal: { type: string; data: unknown }) => void
  > = []
  const connection = {
    on: vi.fn((event: string, listener: (payload: never) => void) => {
      if (event === 'projectSignal') {
        projectListeners.push(
          listener as unknown as (signal: {
            type: string
            data: unknown
          }) => void,
        )
      }

      return () => {
        const index = projectListeners.indexOf(
          listener as unknown as (signal: {
            type: string
            data: unknown
          }) => void,
        )
        if (index >= 0) {
          projectListeners.splice(index, 1)
        }
      }
    }),
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_LEGAL_CONSENT) {
        return {
          requestId: `consent-${dispatched.length}`,
          loading: createSignal(false),
          done: Promise.resolve({ reply: consentTerms() }),
        } as unknown as ActionHandle
      }
      const identifier = String(payload['identifier'] ?? '')
      // Only the lookup answers with a domain reply, and it is what reveals the
      // password field: an account that exists and has a password on it.
      const reply =
        action === AUTH_ACTION_DETECT_IDENTIFIER
          ? {
              identifier,
              normalized: identifier,
              kind: 'email',
              status: 'active',
              methods,
              registerable: [],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : undefined

      return {
        requestId: `req-${dispatched.length}`,
        loading: createSignal(false),
        done:
          refuseLogin && action === AUTH_ACTION_LOGIN
            ? Promise.reject(
                new ActionError(action, 'fail', 'Incorrect password'),
              )
            : Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    dispatched,
    emitProjectSignal: (signal: { type: string; data: unknown }): void => {
      for (const listener of projectListeners) {
        listener(signal)
      }
    },
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith(
        methods.length > 1
          ? [
              { key: 'password', name: null },
              { key: 'magic_link', name: null },
            ]
          : [{ key: 'password', name: null }],
      ),
      actions,
      channels: [],
    }),
  }
}

/**
 * A context whose magic-link send answers with a code screen that has a LIFE on
 * it — the one thing the expired screen needs to exist (HIL-828). The cooldown is
 * armed in the past, so the button rather than the countdown is what it offers.
 *
 * @param lifetimeMs How long the code the backend answers with is good for.
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function expiringLetterContext(lifetimeMs: number): {
  context: HilosAuthContext
  dispatched: Dispatched
} {
  const dispatched: Dispatched = []
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_LEGAL_CONSENT) {
        return {
          requestId: `consent-${dispatched.length}`,
          loading: createSignal(false),
          done: Promise.resolve({ reply: consentTerms() }),
        } as unknown as ActionHandle
      }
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
          : {
              ok: true,
              resendAt: Date.now() - 1,
              expiresAt: Date.now() + lifetimeMs,
            }

      return {
        requestId: `req-${dispatched.length}`,
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return {
    dispatched,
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
 * A context whose lookup answers `pending` — an address this browser already
 * holds — which carries the surface straight to the registration code screen
 * (HIL-608). The shortest road to the one screen this leaf is about.
 *
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function heldIdentifierContext(): {
  context: HilosAuthContext
  dispatched: Dispatched
} {
  const dispatched: Dispatched = []
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
  } as unknown as HilosConnection
  const actions = {
    dispatch: (action: string, payload: Record<string, unknown>) => {
      dispatched.push({ action, payload })
      if (action === AUTH_ACTION_LEGAL_CONSENT) {
        return {
          requestId: `consent-${dispatched.length}`,
          loading: createSignal(false),
          done: Promise.resolve({ reply: consentTerms() }),
        } as unknown as ActionHandle
      }
      const identifier = String(payload['identifier'] ?? '')
      const reply =
        action === AUTH_ACTION_DETECT_IDENTIFIER
          ? {
              identifier,
              normalized: identifier,
              kind: 'email',
              status: 'pending',
              methods: [],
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
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: 'password', name: null }]),
      actions,
      channels: [],
    }),
  }
}

/**
 * A context whose lookup answers an existing email account on an installation
 * that may not be able to mail (HIL-973): the methods the backend left it and,
 * when none are left, why.
 *
 * @param methods What the account signs in with after the delivery filter.
 * @param signInBlock Why the account is offered no way in, or null.
 * @returns The context to mount with.
 */
function liveAccountContext(
  methods: readonly string[],
  signInBlock: 'no_channel' | null,
): HilosAuthContext {
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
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
              status: 'active',
              methods,
              registerable: [],
              registrationBlock: null,
              signInBlock,
              message:
                signInBlock === 'no_channel'
                  ? 'This account signs in by a mailed link, and this installation has nothing to send it with. Whoever runs it can set that up.'
                  : null,
            }
          : undefined

      return {
        requestId: 'req-live',
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return createHilosAuthContext({
    connection,
    scopes: scopesWith([
      { key: 'password', name: null },
      { key: 'magic_link', name: null },
    ]),
    actions,
    channels: [],
  })
}

/**
 * A context whose lookup answers a FREE address that cannot be registered, and
 * names why (HIL-830). Both reasons produce the same empty `registerable`, which
 * is exactly why the surface is not allowed to guess between them.
 *
 * @param registrationBlock Why registration is not offered on this deployment.
 * @returns The context to mount with.
 */
function freeIdentifierContext(
  registrationBlock: 'closed' | 'no_channel',
): HilosAuthContext {
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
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
              registerable: [],
              registrationBlock,
              signInBlock: null,
              message:
                registrationBlock === 'no_channel'
                  ? 'No account for this, and there is nothing to send a code with.'
                  : 'No account for this, and registration is closed.',
            }
          : undefined

      return {
        requestId: 'req-free',
        loading: createSignal(false),
        done: Promise.resolve({ reply }),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  return createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [],
  })
}

/**
 * A context whose lookup answers a free registrable address the FIRST time and,
 * afterwards, an address this browser already HOLDS a code for or already
 * PROVED. The pair is what draws the resume controls: a hold or a proof is
 * reached by registering, and its control is only ever drawn by a RETURN to the
 * field, which asks the lookup again without moving the step (HIL-651, HIL-825).
 *
 * @param returned What the lookup answers after the first time.
 * @param dispatched Optional array to log dispatches.
 * @returns The context to mount with.
 */
function onReturnContext(
  returned: 'pending' | 'proven',
  dispatched?: Dispatched,
): HilosAuthContext {
  let answered = false
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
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

  return createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [],
  })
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

  return {
    context: createHilosAuthContext({
      connection,
      actions,
      scopes,
      channels: [],
    }),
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

function byId(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function gateDouble(): { gate: AuthGate; dismissed: ReturnType<typeof vi.fn> } {
  const dismissed = vi.fn()

  return {
    dismissed,
    gate: {
      modalOpen: createSignal(false),
      requireAuth: vi.fn(),
      dismiss: dismissed,
    },
  }
}

/** Let every pending microtask and the render that follows it settle. */
async function flush(): Promise<void> {
  await act(async () => {
    await Promise.resolve()
    await Promise.resolve()
  })
}

/**
 * Type into a machine-controlled field: the value is the machine's, so the
 * change event is what carries it there.
 *
 * @param id The field's `data-id`.
 * @param value What is typed into it.
 */
function type(id: string, value: string): void {
  fireEvent.change(byId(id) as Element, { target: { value } })
}

/**
 * Put a send-progress frame on the SDK's session-wide line, the way the socket
 * would (HIL-826). The line is a module singleton, so the frame outlives the
 * surface and the next test has to be handed a clean one - which is what the
 * null frame below does, and what the server itself sends to take a line away.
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

/**
 * Mount a registry with a magic link and walk it to the code screen of the
 * letter, where the send line lives.
 */
async function openLetterCodeScreen(): Promise<void> {
  vi.useFakeTimers()
  const { context } = contextAnswering([
    PASSWORD_METHOD_KEY,
    MAGIC_LINK_METHOD_KEY,
  ])
  render(<HilosAuthSurface context={context} />)

  type('auth-identifier', 'someone@example.com')
  await act(async () => {
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
  })
  await flush()
  fireEvent.click(byId('auth-icon-magic-link') as Element)
  await flush()
}

/**
 * Put a frame on the send line and let the surface redraw under it.
 *
 * @param state The `CODE_SEND_STATE_*` the line should report, or null for none.
 * @param detail The provider's own sentence riding the frame, or null for none.
 */
async function sendFrame(
  state: string | null,
  detail: string | null = null,
): Promise<void> {
  await act(async () => {
    reportSendProgress(state, detail)
  })
  await flush()
}

/**
 * How many elements of the code screen's form stand before the code field — the
 * unit test's stand-in for its vertical position, which jsdom does not lay out.
 * Counted inside the form, because the live regions above it are visually
 * hidden and gain a node when they speak.
 *
 * @returns The number of form elements preceding the code field.
 */
function elementsBeforeCodeField(): number {
  const all = Array.from(document.querySelectorAll('form *'))

  return all.findIndex((node) => node.getAttribute('data-id') === 'auth-code')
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

/** One trip case's world: the context to mount with and the doors a trip comes home by. */
interface TripWorld {
  context: HilosAuthContext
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
    on: (event: string, listener: (payload: never) => void) => {
      if (event !== 'projectSignal') {
        return () => undefined
      }
      const typed = listener as unknown as (signal: ProjectSignal) => void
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
 * Finish an OAuth exchange before a sign-in surface has mounted.
 *
 * @param world The trip world to run it in.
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

describe('HilosAuthSurface Continue waits for its subscription (HIL-1557)', () => {
  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  it('holds the restored panel and loading until one dismiss follows the new subscription', async () => {
    vi.useFakeTimers()
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const mounted = render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )
    try {
      await flush()
      expect(context.connection.state).toBe('connected')
      const button = byId('auth-continue') as HTMLButtonElement
      expect(button.textContent).toBe('Continue')
      expect(button.disabled).toBe(false)

      fireEvent.click(button)
      await act(async () => {
        await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS)
      })
      await flush()
      expect(byId('auth-surface')?.textContent).toContain('You are signed in.')
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-disabled')).toBe('true')
      expect(button.getAttribute('aria-busy')).toBe('true')
      expect(
        button.querySelector('[data-id="loading-button-spinner"]'),
      ).not.toBeNull()
      fireEvent.click(button)
      expect(current.sent).toEqual([])
      expect(dismissed).not.toHaveBeenCalled()

      // No page_response arrives: sending the subscription alone releases Continue.
      await act(async () => identify())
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

      await act(async () => {
        current.message({
          type: 'action_success',
          data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
          requestId: current.sent[1]!.requestId,
          outcome: 'success',
        })
      })
      await flush()
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(button.getAttribute('aria-disabled')).toBeNull()
      expect(
        button.querySelector('[data-id="loading-button-spinner"]'),
      ).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      mounted.unmount()
      context.connection.close()
    }
  })

  it('keeps a replacement done panel open until its own Continue succeeds', async () => {
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const mounted = render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )
    try {
      await flush()
      fireEvent.click(byId('auth-continue') as Element)
      expect(current.sent).toEqual([])

      await act(async () => {
        context.scopes.session.data.set(
          PENDING_ACK_SLOT,
          SESSION_ACK_PASSWORD_CHANGED,
        )
      })
      await flush()
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(byId('auth-surface')?.textContent).toContain(
        'Your new password is saved.',
      )
      const button = byId('auth-continue') as HTMLButtonElement
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()

      // The late handshake carries the replacement, not the abandoned ack.
      await act(async () => identify(SESSION_ACK_PASSWORD_CHANGED))
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
      ])
      expect(dismissed).not.toHaveBeenCalled()

      fireEvent.click(button)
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

      await act(async () => {
        current.message({
          type: 'action_success',
          data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
          requestId: current.sent[1]!.requestId,
          outcome: 'success',
        })
      })
      await flush()
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      mounted.unmount()
      context.connection.close()
    }
  })

  it('preserves a new pending Continue when cancellation returns to the same done values', async () => {
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const mounted = render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )
    try {
      await flush()
      fireEvent.click(byId('auth-continue') as Element)
      expect(current.sent).toEqual([])

      // Flush each ack's React effects without draining the canceled submit.
      act(() => {
        context.scopes.session.data.set(
          PENDING_ACK_SLOT,
          SESSION_ACK_PASSWORD_CHANGED,
        )
      })
      act(() => {
        context.scopes.session.data.set(
          PENDING_ACK_SLOT,
          SESSION_ACK_REGISTERED,
        )
      })
      expect(dismissed).not.toHaveBeenCalled()
      const button = byId('auth-continue') as HTMLButtonElement
      expect(button.disabled).toBe(false)
      fireEvent.click(button)

      await flush()
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(byId('auth-surface')?.textContent).toContain('You are signed in.')
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-disabled')).toBe('true')
      expect(button.getAttribute('aria-busy')).toBe('true')
      fireEvent.click(button)

      await act(async () => identify())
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

      await act(async () => {
        current.message({
          type: 'action_success',
          data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
          requestId: current.sent[1]!.requestId,
          outcome: 'success',
        })
      })
      await flush()
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.disabled).toBe(false)
      expect(button.getAttribute('aria-busy')).toBeNull()
      expect(button.getAttribute('aria-disabled')).toBeNull()
      expect(current.sent).toHaveLength(2)
    } finally {
      mounted.unmount()
      context.connection.close()
    }
  })

  it.each(['close', 'unmount'] as const)(
    'cancels Continue on %s before the new socket subscribes',
    async (departure) => {
      const { context, current, identify } = doneBeforeSubscription()
      const { gate, dismissed } = gateDouble()
      const mounted = render(
        <HilosAuthGateContext.Provider value={gate}>
          <HilosAuthSurface context={context} />
        </HilosAuthGateContext.Provider>,
      )
      try {
        await flush()
        const button = byId('auth-continue') as HTMLButtonElement
        fireEvent.click(button)
        await flush()
        expect(button.getAttribute('aria-busy')).toBe('true')
        expect(current.sent).toEqual([])
        expect(dismissed).not.toHaveBeenCalled()

        if (departure === 'close') {
          // The session clears the ack while this surface remains mounted.
          await act(async () => {
            context.scopes.session.data.set(PENDING_ACK_SLOT, null)
          })
          expect(byId('auth-continue')).toBeNull()
        } else {
          mounted.unmount()
        }
        await flush()
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)

        await act(async () => identify())
        await flush()
        expect(current.sent).toEqual([
          { type: 'page_subscribe', page: 'main', params: {} },
        ])
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)
      } finally {
        mounted.unmount()
        context.connection.close()
      }
    },
  )
})

describe('HilosAuthSurface', () => {
  afterEach(() => {
    cleanup()
    vi.useRealTimers()
    reportSendProgress(null)
    activeTrip?.unbind()
    activeTrip = null
  })

  it('assembles from a one-password registry with no icon method offered', () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    expect(byId('auth-surface')).not.toBeNull()
    // The frame showing this surface names itself with that heading, so the id
    // is part of the surface's contract, not decoration (HIL-832).
    expect(byId('auth-heading')?.getAttribute('id')).toBe(
      AUTH_SURFACE_HEADING_ID,
    )
    expect(byId('auth-identifier')).not.toBeNull()
    // Identifier-first: the whole sign-in surface is that one field until the
    // lookup answers (HIL-423), so neither the password nor a submit shows yet.
    expect(byId('auth-password')).toBeNull()
    expect(byId('auth-submit')).toBeNull()
    // Nothing that was not declared: the icon methods and the code channels are
    // rendered from the registry, so an empty one renders none of them.
    expect(byId('auth-icon-passkey')).toBeNull()
    expect(byId('auth-icon-magic-link')).toBeNull()
    expect(byId('auth-channel-sms')).toBeNull()
  })

  it('takes the finished panel away when a handshake says the session owes nothing', async () => {
    const { context, emitProjectSignal } = contextAnswering([
      PASSWORD_METHOD_KEY,
    ])
    const { gate, dismissed } = gateDouble()
    render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )

    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    await flush()
    expect(byId('auth-continue')).not.toBeNull()

    // The clearing frame never arrived; a later handshake restates that the
    // session owes nothing. The panel comes down from that fact, not from the
    // session slot changing — that slot is still the standing mark.
    emitProjectSignal({
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: { data: { pendingAck: null } },
    })
    await flush()

    expect(byId('auth-continue')).toBeNull()
    expect(dismissed).toHaveBeenCalledTimes(1)
  })

  it('keeps the submit path alive: the lookup reveals the password and submit signs in', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    // The lookup is debounced by the machine; let it fire and its reply land.
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
    ])
    expect(byId('auth-password')).not.toBeNull()

    type('auth-password', 'correct horse')
    // The submit control appears with the revealed password, and it submits the
    // step's form (`type="submit"`), which is what carries the dispatch.
    expect(byId('auth-submit')).not.toBeNull()
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])
    expect(dispatched[1]?.payload).toMatchObject({
      email: 'someone@example.com',
      password: 'correct horse',
    })
  })

  it('the letter screen keeps its heading and grows a code field', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    const { container } = render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(
      byId('auth-icon-magic-link')?.querySelector('i')?.className,
    ).toContain('bi-envelope')
    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()

    // Still the same screen the person asked for, now with a way to answer by
    // hand: the heading, the plaque about the link, the field, and the resend.
    expect(container.textContent).toContain('Check your inbox')
    expect(byId('auth-link-sent')).not.toBeNull()
    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-resend')).not.toBeNull()

    type('auth-code', '135790')
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_REQUEST_MAGIC_LINK,
      AUTH_ACTION_CONFIRM_MAGIC_LINK_CODE,
    ])
    expect(dispatched[2]?.payload).toMatchObject({
      email: 'someone@example.com',
      code: '135790',
    })
  })

  it('says a letter that was only written down was not really sent', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()

    await act(async () => {
      reportSendProgress(CODE_SEND_STATE_NOT_SENT)
    })
    await flush()

    // The whole visible output of this leaf: the line says the letter went
    // nowhere, and it says it calmly - not green, because nothing was sent, and
    // not red, because nothing went wrong (HIL-827). No path is named.
    const line = byId('auth-send-progress')
    expect(line?.textContent).toBe(
      'Not really sent to someone@example.com — letters are written here, not mailed',
    )
    expect(line?.className).toContain('text-body-secondary')
    expect(line?.querySelector('i')?.className).toContain('bi-flask')
  })

  it('holds the send line room with an idle twin before the first frame', async () => {
    await openLetterCodeScreen()

    // The code screen stands and nothing has been said about the letter yet:
    // the slot is there anyway, holding one inert copy of the line.
    const slot = byId('auth-send-progress-slot')
    expect(slot?.children).toHaveLength(1)
    const twin = slot?.querySelector('[data-id="auth-send-progress-idle"]')
    expect(twin).not.toBeNull()
    expect(twin?.getAttribute('aria-hidden')).toBe('true')
    expect(twin?.classList.contains('invisible')).toBe(true)
    expect(twin?.querySelector('button')).toBeNull()
    expect(slot?.querySelector('[data-id="auth-send-progress"]')).toBeNull()
  })

  it('swaps the twin for the line without moving the code field', async () => {
    await openLetterCodeScreen()
    const before = elementsBeforeCodeField()

    await sendFrame(CODE_SEND_STATE_SENT)

    // One visible line, no twin, and the field below stands where it stood:
    // the line took the room the twin was holding instead of adding one.
    const slot = byId('auth-send-progress-slot')
    expect(slot?.children).toHaveLength(1)
    expect(slot?.querySelector('[data-id="auth-send-progress"]')).not.toBeNull()
    expect(
      slot?.querySelector('[data-id="auth-send-progress-idle"]'),
    ).toBeNull()
    expect(elementsBeforeCodeField()).toBe(before)
  })

  it('offers the full send line behind a button in every state', async () => {
    await openLetterCodeScreen()

    for (const state of [
      CODE_SEND_STATE_QUEUED,
      CODE_SEND_STATE_SENDING,
      CODE_SEND_STATE_SENT,
      CODE_SEND_STATE_FAILED,
      CODE_SEND_STATE_NOT_SENT,
    ]) {
      await sendFrame(state)

      // The button stands in every state, not only on a refusal, and the
      // panel it opens holds the very text the line is showing.
      const line = byId('auth-send-progress')
      const details = line?.querySelector(
        '[data-id="auth-send-progress-details"]',
      )
      expect(details).not.toBeNull()
      expect(details?.getAttribute('aria-label')).toBe('Show the full message')
      fireEvent.click(details as Element)
      await flush()
      expect(byId('auth-send-progress-full')?.textContent?.trim()).toBe(
        line?.textContent,
      )
      expect(byId('auth-send-progress-close')).not.toBeNull()
    }

    // A line the server takes away closes the panel along with it.
    await sendFrame(null)
    expect(byId('auth-send-progress-full')).toBeNull()
  })

  it('keeps a long provider sentence to the one line and gives all of it to the panel', async () => {
    await openLetterCodeScreen()
    await sendFrame(CODE_SEND_STATE_FAILED, 'short')
    const short = byId('auth-send-progress')
    const shortShape = short?.querySelectorAll('*').length
    const shortClasses = short?.className

    const sentence = 'x'.repeat(200)
    await sendFrame(CODE_SEND_STATE_FAILED, sentence)

    // Same nodes, same classes: the length is the text's business, and the
    // text is truncated to the room rather than growing it.
    const long = byId('auth-send-progress')
    expect(long?.querySelectorAll('*').length).toBe(shortShape)
    expect(long?.className).toBe(shortClasses)
    expect(
      long?.querySelector('span')?.classList.contains('text-truncate'),
    ).toBe(true)

    fireEvent.click(byId('auth-send-progress-details') as Element)
    await flush()
    expect(byId('auth-send-progress-full')?.textContent).toContain(
      `Could not send: ${sentence}`,
    )
  })

  it('tells a tab that came back by reload the address was taken while away', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    // The handshake was answered before this surface existed — the whole of the
    // reload case — so the node is already on the session at mount.
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    // The step alone would leave the address field standing there filled in and
    // unexplained; what the leaf adds is the sentence beside it.
    expect((byId('auth-identifier') as HTMLInputElement).value).toBe(
      'someone@example.com',
    )
    expect(byId('auth-notice')?.textContent).toBe(
      'That address already has an account — sign in instead.',
    )
  })

  it('a tab that came back by reload after losing the race can sign in', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-password')).not.toBeNull()
    expect(byId('auth-submit')).not.toBeNull()
  })

  it('tells a tab whose socket only blinked, with no reload under it', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)
    await flush()
    expect(byId('auth-notice')).toBeNull()

    // The socket came back and the handshake put the step on the session. Mount
    // is long over, so nothing but the effect watching it can carry this.
    await act(async () => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    })
    await flush()

    expect(byId('auth-notice')?.textContent).toBe(
      'That address already has an account — sign in instead.',
    )
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('takes an empty open window to the code of a step with no reason, announcing nothing', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)
    await flush()

    // An ordinary unfinished step, arriving while the field is empty. A window
    // with nothing to lose shows what a reload would (HIL-2563), and the step is
    // no news to announce: the session simply stands there, carrying its resend
    // cooldown onto the code screen.
    await act(async () => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
        ...RESUMED_CODE_STEP,
        expiresAt: Date.now() + 600_000,
        resendAt: Date.now() + 60_000,
      })
    })
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-identifier')).toBeNull()
    expect(byId('auth-notice')).toBeNull()
    expect(byId('auth-resend-in')).not.toBeNull()
    expect(byId('auth-resend')).toBeNull()
  })

  it('clears the displacement notice together with the field when the session moves to a new address code', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-identifier')).not.toBeNull()
    expect(byId('auth-notice')?.textContent).toBe(LOST_RACE_STEP.message)
    expect(byId('auth-live-polite')?.textContent).toContain(
      LOST_RACE_STEP.message,
    )

    act(() => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
        ...RESUMED_CODE_STEP,
        identifier: 'fresh@example.com',
        expiresAt: Date.now() + 600_000,
        resendAt: Date.now() + 60_000,
      })
    })

    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-identifier')).toBeNull()
    expect(byId('auth-notice')).toBeNull()
    expect(byId('auth-live-polite')?.textContent).not.toContain(
      LOST_RACE_STEP.message,
    )
    expect(byId('auth-resend-in')).not.toBeNull()
    expect(byId('auth-resend')).toBeNull()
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

    const context = createHilosAuthContext({
      connection,
      actions,
      scopes,
      channels: [],
    })
    const { gate, dismissed } = gateDouble()
    render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )

    try {
      await flush()

      expect(byId('auth-identifier')).not.toBeNull()
      expect(byId('auth-notice')?.textContent).toBe(LOST_RACE_STEP.message)
      expect(byId('auth-live-polite')?.textContent).toContain(
        LOST_RACE_STEP.message,
      )

      act(() => {
        scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_PASSWORD_CHANGED)
      })

      expect(byId('auth-heading')?.textContent).toBe('Password changed')
      expect(byId('auth-continue')).not.toBeNull()
      expect(byId('auth-identifier')).toBeNull()
      expect(byId('auth-notice')).toBeNull()
      expect(byId('auth-live-polite')?.textContent).not.toContain(
        LOST_RACE_STEP.message,
      )

      fireEvent.click(byId('auth-continue') as Element)
      await flush()

      const dismissFrame = socket.sent.find(
        (frame) =>
          frame['type'] === 'action' &&
          frame['action'] === AUTH_ACTION_DISMISS_SESSION_ACK,
      )
      expect(dismissFrame).toBeDefined()
      expect(byId('auth-notice')).toBeNull()
      expect(byId('auth-continue')?.getAttribute('aria-busy')).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      await act(async () => {
        socket.message({
          type: 'action_success',
          data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
          requestId: dismissFrame!['requestId'],
          outcome: 'success',
        })
      })
      await flush()

      expect(dismissed).toHaveBeenCalledTimes(1)
    } finally {
      connection.close()
    }
  })

  it('carries the session resend cooldown when detection enters a held registration code', async () => {
    vi.useFakeTimers()
    const context = onReturnContext('pending')
    render(<HilosAuthSurface context={context} />)
    await flush()

    // First lookup consumes onReturnContext's initial `none` reply while keeping
    // the window on a person-typed address so the session step does not steal it.
    type('auth-identifier', 'other@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    await act(async () => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
        ...RESUMED_CODE_STEP,
        identifier: 'newcomer@example.com',
        expiresAt: Date.now() + 600_000,
        resendAt: Date.now() + 60_000,
      })
    })
    await flush()
    expect(byId('auth-identifier')).not.toBeNull()

    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-resend-in')).not.toBeNull()
    expect(byId('auth-resend')).toBeNull()
  })

  it('takes a window that followed its session to the code back to the field on a converge about the address it never typed', async () => {
    const { context, emitProjectSignal } = contextAnswering([
      PASSWORD_METHOD_KEY,
    ])
    render(<HilosAuthSurface context={context} />)
    await flush()

    // Nobody typed here: the address on this window is the one the session
    // wrote in when the window followed it to the code (HIL-2563).
    await act(async () => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, RESUMED_CODE_STEP)
    })
    await flush()
    expect(byId('auth-code')).not.toBeNull()

    // A converge about another address is somebody else's news.
    const canceled = {
      identifier: 'other@example.com',
      step: 'identifier',
      intent: 'register',
      code: null,
      message: null,
    }
    await act(async () => {
      emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data: canceled })
    })
    await flush()
    expect(byId('auth-code')).not.toBeNull()

    // The registration of this address is canceled in another tab, and the
    // window that only followed it goes back to the field like every other.
    await act(async () => {
      emitProjectSignal({
        type: AUTH_CONVERGE_SIGNAL,
        data: { ...canceled, identifier: RESUMED_CODE_STEP.identifier },
      })
    })
    await flush()

    expect(byId('auth-code')).toBeNull()
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('stands both live regions up empty before anything has been said', () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    // The point of the leaf: the region is there BEFORE its text, so the reader
    // announces the change of content rather than the arrival of a node.
    expect(byId('auth-live-assertive')?.textContent).toBe('')
    expect(byId('auth-live-polite')?.textContent).toBe('')
  })

  it('speaks a refusal from the urgent region while the visible block stays mute', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([PASSWORD_METHOD_KEY], true)
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    type('auth-password', 'wrong horse')
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()

    expect(byId('auth-live-assertive')?.textContent).toBe('Incorrect password')
    // The same sentence is on the screen for the eye — and carries no role of
    // its own, or the reader would say it twice.
    const visible = byId('auth-error')
    expect(visible?.textContent).toBe('Incorrect password')
    expect(visible?.getAttribute('role')).toBeNull()
    expect(visible?.getAttribute('aria-live')).toBeNull()
  })

  it('puts the letter, address and all, into the calm region', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()

    expect(byId('auth-live-polite')?.textContent).toBe(
      "We've sent a sign-in link to someone@example.com. Open it to continue.",
    )
    // News belongs to the region now; the plaque that shows it is a colored
    // line and nothing more.
    expect(byId('auth-link-sent')?.getAttribute('role')).toBeNull()
  })

  it('declines registration on an empty field when neither kind can be reached', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    // Never told: what an installation that predates the key looks like. The
    // partial case reads the same on purpose - the kind that works is still
    // worth typing, and it is named after the kind is known.
    expect(byId('auth-identifier-hint')?.textContent).toBe(
      'Your email address or phone number.',
    )

    await act(async () => {
      context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
        email: true,
        phone: false,
      })
    })
    await flush()

    expect(byId('auth-identifier-hint')?.textContent).toBe(
      'Your email address or phone number.',
    )

    await act(async () => {
      context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
        email: false,
        phone: false,
      })
    })
    await flush()

    expect(byId('auth-identifier-hint')?.textContent).toBe(
      'Your email address or phone number. New accounts cannot be created here — there is nothing to send a code with.',
    )
    // Sign-in and the providers need no channel, so the field itself stays.
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('re-asks a typed address only when its delivery changes (HIL-1102)', async () => {
    vi.useFakeTimers()
    const context = freeIdentifierContext('no_channel')
    const dispatch = vi.spyOn(context.actions, 'dispatch')
    const mounted = render(<HilosAuthSurface context={context} />)
    type('auth-identifier', 'nobody@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    expect(dispatch).toHaveBeenCalledTimes(1)
    await act(async () => {
      context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
        email: true,
        phone: false,
      })
    })
    expect(dispatch).toHaveBeenCalledTimes(1)
    await act(async () => {
      context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
        email: false,
        phone: false,
      })
    })
    await flush()
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(dispatch.mock.calls[1]?.slice(0, 2)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      { identifier: 'nobody@example.com' },
    ])
    mounted.unmount()
    await act(async () => {
      context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
        email: true,
        phone: true,
      })
    })
    expect(dispatch).toHaveBeenCalledTimes(2)
  })

  it('blames the missing channel rather than a decision nobody took', async () => {
    vi.useFakeTimers()
    render(<HilosAuthSurface context={freeIdentifierContext('no_channel')} />)

    type('auth-identifier', 'nobody@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-identifier-hint')?.textContent).toBe(
      'No account for this, and there is nothing to send a code with.',
    )
  })

  it('keeps its own sentence for a registration somebody closed', async () => {
    vi.useFakeTimers()
    render(<HilosAuthSurface context={freeIdentifierContext('closed')} />)

    type('auth-identifier', 'nobody@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-identifier-hint')?.textContent).toBe(
      'No account for this, and registration is closed.',
    )
  })

  it('refuses an account left with no way in, in the refusal row and not the hint', async () => {
    vi.useFakeTimers()
    render(<HilosAuthSurface context={liveAccountContext([], 'no_channel')} />)

    type('auth-identifier', 'linkonly@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-error')?.textContent).toBe(
      'This account signs in by a mailed link, and this installation has nothing to send it with. Whoever runs it can set that up.',
    )
    // One fact, one voice: the gray line does not repeat it.
    expect(byId('auth-identifier-hint')).toBeNull()
    expect(byId('auth-password')).toBeNull()
    expect(byId('auth-icon-magic-link')).toBeNull()
    // The field stays: another address is the one thing left to try.
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('keeps the password but drops the recovery key where nothing can mail', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([PASSWORD_METHOD_KEY], null)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: false,
    })
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-password')).not.toBeNull()
    expect(byId('auth-recovery')).toBeNull()
    expect(byId('auth-icon-magic-link')).toBeNull()
    expect(byId('auth-error')).toBeNull()
  })

  it('offers the recovery key where mail can go out', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([PASSWORD_METHOD_KEY], null)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-recovery')).not.toBeNull()
  })

  it('the code screen turns itself into the expired one when the countdown runs out', async () => {
    vi.useFakeTimers()
    const { context } = expiringLetterContext(10_000)
    const { container } = render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()
    expect(byId('auth-code')).not.toBeNull()

    await act(async () => {
      await vi.advanceTimersByTimeAsync(10_000)
    })
    await flush()

    // Nobody is made to type a code that is known to be dead in order to hear
    // that it is dead: the field and its Confirm go, and one button is left.
    expect(byId('auth-code')).toBeNull()
    expect(byId('auth-submit')).toBeNull()
    expect(byId('auth-code-expired')?.textContent).toContain(
      'That code has expired.',
    )
    expect(byId('auth-code-renew')).not.toBeNull()
    // The errand has not changed, so neither has the heading (HIL-606).
    expect(container.textContent).toContain('Check your inbox')
    // The screen's own news, said calmly - it is not a refusal of anything the
    // person did.
    expect(byId('auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )
    expect(byId('auth-live-assertive')?.textContent).toBe('')
  })

  it('the button on the expired screen orders the first send of the flow again', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = expiringLetterContext(10_000)
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(10_000)
    })
    await flush()

    fireEvent.click(byId('auth-code-renew') as Element)
    await flush()

    // The send that STARTED this flow, dispatched again - and the code screen
    // comes back with a field and a countdown of its own.
    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_REQUEST_MAGIC_LINK,
      AUTH_ACTION_REQUEST_MAGIC_LINK,
    ])
    expect(dispatched[2]?.payload).toEqual({ email: 'someone@example.com' })
    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-code-expired')).toBeNull()
  })

  it('shows the server refusal above actions on the code_expired step during registration renewal and clears on retry (HIL-1770)', async () => {
    vi.useFakeTimers()
    const registrationRefusalMessage =
      'Custom registration quota reached for this domain. Please wait 24 hours before requesting another code.'
    let registerAttempts = 0
    const dispatched: Dispatched = []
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
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(10_000)
    })
    await flush()

    // Before refusal: only auth-error-slot stands between alert and actions.
    const expiredAlert = byId('auth-code-expired')
    expect(expiredAlert).not.toBeNull()
    expect(expiredAlert?.textContent).toContain('That code has expired.')
    const slot = byId('auth-error-slot')
    expect(slot).not.toBeNull()
    const actionsBlock = byId('auth-step-actions')
    expect(actionsBlock).not.toBeNull()
    expect(actionsBlock?.classList.contains('mt-auto')).toBe(true)
    expect(expiredAlert?.nextElementSibling).toBe(slot)
    expect(slot?.nextElementSibling).toBe(actionsBlock)

    const idle = byId('auth-error-idle')
    expect(idle).not.toBeNull()
    const idleSnapshot = idle?.cloneNode(true) as HTMLElement
    expect(idle?.classList.contains('invisible')).toBe(true)
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(byId('auth-error')).toBeNull()
    expect(byId('auth-error-details')).toBeNull()

    const liveAssertive = byId('auth-live-assertive')
    expect(liveAssertive?.textContent).toBe('')
    expect(byId('auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Renew: first attempt fails with server refusal without next.
    fireEvent.click(byId('auth-code-renew') as Element)
    await flush()

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(dispatched[0]?.payload).toEqual({ email: 'someone@example.com' })

    // Stays on code_expired: code field and Confirm do not reappear.
    expect(byId('auth-code-expired')).not.toBeNull()
    expect(byId('auth-code-expired')?.textContent).toContain(
      'That code has expired.',
    )
    expect(byId('auth-code')).toBeNull()
    expect(byId('auth-submit')).toBeNull()

    // Visible error row shown with verbatim server message before actions.
    const errorRow = slot?.querySelector(
      '[data-id="auth-error"]',
    ) as HTMLElement | null
    expect(errorRow).not.toBeNull()
    expect(errorRow?.textContent).toBe(registrationRefusalMessage)
    expect(byId('auth-error-idle')).toBeNull()
    expect(errorRow?.querySelector('.text-truncate')?.textContent).toBe(
      registrationRefusalMessage,
    )
    expect(errorRow?.getAttribute('role')).toBeNull()
    expect(errorRow?.getAttribute('aria-live')).toBeNull()
    expect(slot?.getAttribute('role')).toBeNull()
    expect(slot?.getAttribute('aria-live')).toBeNull()

    // No second alert element carries this phrase.
    const alertsWithRefusal = Array.from(
      document.querySelectorAll('.alert'),
    ).filter((node) => node.textContent?.includes(registrationRefusalMessage))
    expect(alertsWithRefusal).toHaveLength(1)
    expect(alertsWithRefusal[0]?.getAttribute('data-id')).toBe('auth-error')

    // Live assertive is the same node and carries exactly one copy.
    expect(byId('auth-live-assertive')).toBe(liveAssertive)
    expect(liveAssertive?.textContent).toBe(registrationRefusalMessage)
    expect(byId('auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Details button and modal.
    const detailsButton = errorRow?.querySelector(
      '[data-id="auth-error-details"]',
    ) as HTMLElement | null
    expect(detailsButton).not.toBeNull()
    expect(detailsButton?.getAttribute('aria-label')).toBe('Show error details')
    fireEvent.click(detailsButton as Element)
    await flush()
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(byId('auth-error-full')?.textContent?.trim()).toBe(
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
    const roomIdle = byId('auth-step-room-idle')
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
    expect(errorTwinInCode?.className).toBe(
      'alert alert-danger small py-1 px-2 my-2 d-flex align-items-center gap-2',
    )
    expect(errorTwinInCode?.querySelector('.btn')?.className).toBe(
      'btn btn-link btn-sm p-0 lh-1 flex-shrink-0 text-decoration-none text-nowrap',
    )

    // Second renew attempt: clears the old refusal, closes details, transitions to code.
    fireEvent.click(byId('auth-code-renew') as Element)
    await flush()

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(byId('auth-error-full')).toBeNull()
    expect(byId('auth-code-expired')).toBeNull()
    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-expires-in')).not.toBeNull()
    expect(byId('auth-submit')).not.toBeNull()

    cleanup()
    document.body.innerHTML = ''
  })

  it('shows the server refusal above actions on the code_expired step during phone sign-in renewal and clears on retry (HIL-1770)', async () => {
    vi.useFakeTimers()
    const phoneRefusalMessage =
      'Custom phone SMS rate limit reached: please wait 24 hours before requesting another verification code.'
    let phoneAttempts = 0
    const dispatched: Dispatched = []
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
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(10_000)
    })
    await flush()

    // Before refusal: slot is positioned between code_expired alert and actions.
    const expiredAlert = byId('auth-code-expired')
    expect(expiredAlert).not.toBeNull()
    const slot = byId('auth-error-slot')
    expect(slot).not.toBeNull()
    const actionsBlock = byId('auth-step-actions')
    expect(actionsBlock).not.toBeNull()
    expect(actionsBlock?.classList.contains('mt-auto')).toBe(true)
    expect(expiredAlert?.nextElementSibling).toBe(slot)
    expect(slot?.nextElementSibling).toBe(actionsBlock)

    const idle = byId('auth-error-idle')
    expect(idle).not.toBeNull()
    expect(idle?.classList.contains('invisible')).toBe(true)
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(byId('auth-error')).toBeNull()
    expect(byId('auth-error-details')).toBeNull()

    // Renew: dispatches hilos_request_phone_code, stays on code_expired on refusal.
    fireEvent.click(byId('auth-code-renew') as Element)
    await flush()

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(dispatched[0]?.payload).toEqual({
      phone: '+15550100',
      channel: 'sms',
    })

    expect(byId('auth-code-expired')).not.toBeNull()
    expect(byId('auth-code')).toBeNull()
    expect(byId('auth-submit')).toBeNull()

    // Shows server refusal message verbatim.
    const errorRow = slot?.querySelector(
      '[data-id="auth-error"]',
    ) as HTMLElement | null
    expect(errorRow).not.toBeNull()
    expect(errorRow?.textContent).toBe(phoneRefusalMessage)
    expect(byId('auth-error-idle')).toBeNull()
    expect(errorRow?.querySelector('.text-truncate')?.textContent).toBe(
      phoneRefusalMessage,
    )
    expect(errorRow?.getAttribute('role')).toBeNull()
    expect(errorRow?.getAttribute('aria-live')).toBeNull()
    expect(slot?.getAttribute('role')).toBeNull()
    expect(slot?.getAttribute('aria-live')).toBeNull()

    expect(byId('auth-live-assertive')?.textContent).toBe(phoneRefusalMessage)
    expect(byId('auth-live-polite')?.textContent).toContain(
      'That code has expired.',
    )

    // Details button and modal dialog.
    const detailsButton = errorRow?.querySelector(
      '[data-id="auth-error-details"]',
    ) as HTMLElement | null
    expect(detailsButton?.getAttribute('aria-label')).toBe('Show error details')
    fireEvent.click(detailsButton as Element)
    await flush()
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(byId('auth-error-full')?.textContent?.trim()).toBe(
      phoneRefusalMessage,
    )

    // Subsequent attempt clears refusal and successfully transitions back to code screen.
    fireEvent.click(byId('auth-code-renew') as Element)
    await flush()

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(byId('auth-error-full')).toBeNull()
    expect(byId('auth-code-expired')).toBeNull()
    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-expires-in')).not.toBeNull()
    expect(byId('auth-submit')).not.toBeNull()

    cleanup()
    document.body.innerHTML = ''
  })

  it('takes the resume control out of reach while its reply is re-asked (HIL-646)', async () => {
    vi.useFakeTimers()
    render(<HilosAuthSurface context={onReturnContext('proven')} />)

    // A free registrable address goes to the terms screen, and the way back from
    // it is the plain return to the field — which asks the lookup again, this
    // time hearing a proof, and stays where it is (HIL-825).
    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()
    fireEvent.click(byId('auth-restart') as Element)
    await flush()

    const resume = byId('auth-resume-password') as HTMLButtonElement | null
    expect(resume).not.toBeNull()
    expect(resume?.disabled).toBe(false)

    // Editing the address holds the reply the control is drawn from (HIL-646),
    // so the control itself must not act on a verdict already being re-asked
    // about — it stays on screen and goes out of reach until the reply lands.
    type('auth-identifier', 'newcomer@example.co')
    await flush()

    expect((byId('auth-resume-password') as HTMLButtonElement).disabled).toBe(
      true,
    )

    // And the composition changes ONCE, when the reply lands: a typed proof
    // carries the person on to the password rather than leaving the control
    // behind (HIL-825), so the held one is never acted on at all.
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(byId('auth-resume-password')).toBeNull()
    expect(byId('auth-new-password')).not.toBeNull()
  })

  it('offers the code a returning browser already holds, and goes back to it sending nothing', async () => {
    vi.useFakeTimers()
    const dispatched: Dispatched = []
    render(
      <HilosAuthSurface context={onReturnContext('pending', dispatched)} />,
    )

    // A free registrable address goes to the terms screen, and the plain return
    // to the field asks the lookup again — which now hears that this browser
    // holds a code for the address, so the field offers that code rather than a
    // second registration (HIL-651).
    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()
    fireEvent.click(byId('auth-restart') as Element)
    await flush()

    expect(byId('auth-heading')?.textContent).toBe('You already have a code')
    expect((byId('auth-identifier') as HTMLInputElement).value).toBe(
      'newcomer@example.com',
    )
    expect(byId('auth-password')).toBeNull()
    const resume = byId('auth-resume-code') as HTMLButtonElement | null
    expect(resume?.textContent).toBe('Enter the code')
    expect(resume?.disabled).toBe(false)

    // The way back is purely local: the code is already on its way, so nothing
    // is sent and no second letter is ordered.
    const sent = dispatched.length
    fireEvent.click(resume as Element)
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-heading')?.textContent).toBe('Confirm your email')
    expect(dispatched).toHaveLength(sent)
  })

  it('ends the registration code screen in a red cancel and clears the address row', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = heldIdentifierContext()
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'reserved@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    expect(byId('auth-code')).not.toBeNull()

    // The way out says what it does, in the color that says it is not the safe
    // choice, and it is the LAST thing on the card (HIL-829).
    const cancel = byId('auth-cancel-registration')
    expect(cancel).not.toBeNull()
    expect(cancel?.textContent).toBe('Cancel registration')
    expect(cancel?.classList.contains('text-danger')).toBe(true)
    // And the row naming the address is a statement again: no control in it.
    expect(byId('auth-restart')).toBeNull()

    fireEvent.click(cancel as Element)
    await flush()

    expect(dispatched.map((call) => call.action)).toContain(
      AUTH_ACTION_CANCEL_REGISTRATION,
    )
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('ends the same screen in a plain Back when a sign-in opened it', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.click(byId('auth-icon-magic-link') as Element)
    await flush()

    // Nothing is being given up here, so nothing is said in red: the word is the
    // one the consent step already uses, and so is the mark it carries.
    const back = byId('auth-restart')
    expect(back).not.toBeNull()
    expect(back?.textContent).toBe('Back')
    expect(back?.classList.contains('text-danger')).toBe(false)
    expect(byId('auth-cancel-registration')).toBeNull()
  })

  it('answers a provider trip that failed with a refusal on the form', async () => {
    const world = oauthTripWorld()
    render(<HilosAuthSurface context={world.context} />)
    expect(
      byId('auth-icon-oauth-github')?.querySelector('i')?.className,
    ).toContain('bi-github')
    fireEvent.click(byId('auth-icon-oauth-github') as Element)
    await flush()
    // Parked on the trip: the waiting screen, not the field.
    expect(byId('auth-cancel')).not.toBeNull()

    act(() => {
      world.courier('')
      world.emit(OAUTH_RESULT_SIGNAL, {
        acceptKey: 'accept-1',
        provider: GITHUB_PROVIDER,
        reason: OAUTH_REASON_LOGIN_FAILED,
        message: OAUTH_FAILED_MESSAGE,
        email: null,
        linkToken: null,
      })
    })
    await flush()

    // The refusal of this form, on its refusal line — not news in the notice.
    expect(byId('auth-error')?.textContent).toBe(OAUTH_FAILED_MESSAGE)
    expect(byId('auth-notice')).toBeNull()
    expect(byId('auth-identifier')).not.toBeNull()
    expect(byId('auth-live-assertive')?.textContent).toBe(OAUTH_FAILED_MESSAGE)
  })

  it.each([
    ['new@example.test', 'new@example.test'],
    [null, 'GitHub'],
  ])(
    'shows provider consent after a first sign-in with email %s',
    async (email, label) => {
      const world = oauthTripWorld()
      render(<HilosAuthSurface context={world.context} />)
      fireEvent.click(byId('auth-icon-oauth-github') as Element)
      await flush()

      act(() => {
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
      })
      await flush()

      const plaque = byId('auth-consent-provider')
      expect(plaque?.getAttribute('data-provider')).toBe(GITHUB_PROVIDER)
      expect(plaque?.textContent).toBe(label)
      fireEvent.click(byId('auth-restart') as Element)
      expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
    },
  )

  it('restores provider consent on a form opened after the exchange and drops it when the form leaves', async () => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const open = vi.mocked(window.open)
    const mounted = render(
      <StrictMode>
        <HilosAuthSurface context={world.context} />
      </StrictMode>,
    )
    await flush()

    expect(byId('auth-consent-provider')?.textContent).toBe(PROVIDER_EMAIL)
    expect(open).toHaveBeenCalledOnce()

    mounted.unmount()
    expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
  })

  it('starts no consent from a form that left in the tick it opened', async () => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const dispatch = vi.spyOn(world.context.actions, 'dispatch')
    try {
      render(<HilosAuthSurface context={world.context} />).unmount()
      await flush()
      expect(dispatch).not.toHaveBeenCalled()

      render(<HilosAuthSurface context={world.context} />)
      await flush()
      expect(dispatch.mock.calls.map(([action]) => action)).toEqual([
        AUTH_ACTION_LEGAL_CONSENT,
      ])
    } finally {
      cleanup()
      dropOAuthAccount()
    }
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
        scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP),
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
    try {
      render(
        <StrictMode>
          <HilosAuthSurface context={world.context} />
        </StrictMode>,
      )
      await flush()

      expect(byId(element)).not.toBeNull()
      expect(byId('auth-consent-provider')).toBeNull()
    } finally {
      cleanup()
      settle?.()
      dropOAuthAccount()
    }
  })

  it('returns quietly when the person ends the trip', async () => {
    const world = oauthTripWorld()
    render(<HilosAuthSurface context={world.context} />)
    fireEvent.click(byId('auth-icon-oauth-github') as Element)
    await flush()
    expect(byId('auth-cancel')).not.toBeNull()

    // Declined at the provider: the courier brings an error and no code.
    act(() => {
      world.courier('access_denied')
    })
    await flush()

    expect(byId('auth-error')).toBeNull()
    expect(byId('auth-notice')).toBeNull()
    expect(byId('auth-identifier')).not.toBeNull()
  })

  it('reshapes itself when the installation switches a method off (HIL-427)', () => {
    const context = createHilosAuthContext({
      connection: {
        on: vi.fn().mockReturnValue(() => undefined),
      } as unknown as HilosConnection,
      scopes: scopesWith([
        { key: 'password', name: null },
        { key: 'passkey', name: null },
      ]),
      actions: { dispatch: vi.fn() } as unknown as ActionLifecycle,
      channels: [],
    })
    render(<HilosAuthSurface context={context} />)
    expect(byId('auth-icon-passkey')).not.toBeNull()

    // The frame the settings library sends lands in the same session slot.
    act(() => {
      context.scopes.session.data.set('authMethods', [
        { key: 'password', name: null },
      ])
    })

    expect(byId('auth-icon-passkey')).toBeNull()
    expect(context.actions.dispatch).not.toHaveBeenCalled()
  })
})

describe('HilosAuthSurface on a sign-in held on its second factor (HIL-494)', () => {
  afterEach(() => {
    cleanup()
  })

  it('draws the code step restored by the handshake and sends the code as chosen', async () => {
    const { context, dispatched } = contextAnswering([PASSWORD_METHOD_KEY])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-heading')?.textContent).toBe('Two-step verification')
    expect(
      document.querySelector('label[for="auth-trust-device"]')?.textContent,
    ).toBe("Don't ask again on this device for 30 days")

    fireEvent.click(byId('auth-backup-toggle') as Element)
    await flush()
    type('auth-code', 'abcde-fghjk')
    fireEvent.click(byId('auth-trust-device') as Element)
    await flush()
    fireEvent.submit(byId('auth-code')?.closest('form') as Element)
    await flush()

    expect(dispatched.at(-1)).toEqual({
      action: 'hilos_confirm_second_factor',
      payload: { code: 'abcde-fghjk', backupCode: true, trustDevice: true },
    })
  })

  it('follows the wait another tab reached, and lets it go on Back', async () => {
    const { context, dispatched } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)
    await flush()

    act(() => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    })
    await flush()
    expect(byId('auth-heading')?.textContent).toBe('Two-step verification')

    fireEvent.click(byId('auth-restart') as Element)
    await flush()

    expect(dispatched.map((entry) => entry.action)).toContain(
      'hilos_cancel_second_factor',
    )
    expect(byId('auth-identifier')).not.toBeNull()
  })
})

describe('HilosAuthSurface in a browser that refuses cookies', () => {
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it('draws the card that says why in place of every form, and sends nothing', async () => {
    vi.spyOn(navigator, 'cookieEnabled', 'get').mockReturnValue(false)
    const { context, dispatched } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('cookies-refused')).not.toBeNull()
    // The card's heading takes the surface's id, so a modal around it is named
    // by the refusal rather than by a sign-in heading that is not drawn.
    const heading = byId('cookies-refused-heading')
    expect(heading?.tagName).toBe('H2')
    expect(heading?.getAttribute('id')).toBe(AUTH_SURFACE_HEADING_ID)
    expect(heading?.textContent).toBe(COOKIES_REFUSED_COPY.title)
    expect(byId('auth-heading')).toBeNull()
    expect(byId('auth-identifier')).toBeNull()
    expect(byId('cookies-refused-link-kept')).toBeNull()
    expect(dispatched).toEqual([])
  })
})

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
 * A context that can reach a number by SMS, with a dispatch that accepts
 * everything and answers nothing: the screen under test is restored from the
 * session slot, and nothing on it is sent.
 *
 * @returns The context to mount with.
 */
function smsContext(): HilosAuthContext {
  const connection = {
    on: vi.fn().mockReturnValue(() => undefined),
  } as unknown as HilosConnection
  const actions = {
    dispatch: () =>
      ({
        requestId: 'req-sms',
        loading: createSignal(false),
        done: Promise.resolve({ reply: undefined }),
      }) as unknown as ActionHandle,
  } as unknown as ActionLifecycle

  return createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [SMS_CODE_CHANNEL],
  })
}

describe('HilosAuthSurface holds the room a step takes (HIL-1107)', () => {
  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  /**
   * What the actions of every step look like: the block at the bottom of the
   * room holds the main button, and under it the room of the tail — the live
   * tail first, its invisible twin second, and the twin names nothing.
   *
   * @param main The data-id of the step's main button.
   */
  function expectActionsAtTheBottom(main: string): void {
    const actions = byId('auth-step-actions')
    expect(actions?.classList.contains('mt-auto')).toBe(true)
    expect(actions?.querySelector(`[data-id="${main}"]`)).not.toBeNull()

    const tail = actions?.querySelector('[data-id="auth-step-tail"]')
    expect(tail?.classList.contains('hilos-stack')).toBe(true)
    expect(tail?.children).toHaveLength(2)
    const twin = tail?.children.item(1)
    expect(twin?.getAttribute('aria-hidden')).toBe('true')
    expect(twin?.classList.contains('invisible')).toBe(true)
    expect(twin?.querySelector('[data-id], button, input')).toBeNull()
  }

  it('stacks the live step over twins that no locator, focus trap or reader can find', () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    const room = byId('auth-step-room')
    expect(room?.classList.contains('hilos-stack')).toBe(true)
    const idle = byId('auth-step-room-idle')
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
    expect(document.querySelector('form')?.parentElement).toBe(room)
  })

  it('stands the actions of the identifier step at the bottom once there is a main button', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    // An empty field has no main button and therefore no block of actions.
    expect(byId('auth-step-actions')).toBeNull()

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expectActionsAtTheBottom('auth-submit')
  })

  it('stands the actions of the terms step at the bottom', async () => {
    vi.useFakeTimers()
    render(<HilosAuthSurface context={onReturnContext('proven')} />)

    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    // A local move to the terms screen — this dispatches nothing.
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()

    expect(byId('auth-consent-accept')).not.toBeNull()
    expectActionsAtTheBottom('auth-submit')
  })

  it('stands the actions of the code step at the bottom', async () => {
    await openLetterCodeScreen()

    expect(byId('auth-code')).not.toBeNull()
    expectActionsAtTheBottom('auth-submit')
  })

  it('stands the actions of the password step at the bottom', async () => {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-new-password')).not.toBeNull()
    expectActionsAtTheBottom('auth-submit')
  })

  it('stands the one button of the finished panel where a main button stands', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    const { gate } = gateDouble()
    render(
      <HilosAuthGateContext.Provider value={gate}>
        <HilosAuthSurface context={context} />
      </HilosAuthGateContext.Provider>,
    )

    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    await flush()

    expectActionsAtTheBottom('auth-continue')
  })

  it('names the channel of a delivered code by the plaque glyph and a line for the reader only', async () => {
    const context = smsContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, PHONE_CODE_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    // The same words the screen used to print under the plaque, now inside it
    // and for the ear only: the e2e specs read them by this data-id still.
    const channel = byId('auth-delivered-channel')
    expect(channel?.classList.contains('visually-hidden')).toBe(true)
    expect(channel?.textContent).toBe('Sent via SMS.')
    // The plaque draws the channel and not an envelope: this number was not
    // mailed, and the glyph is now where the channel is named for the eye.
    const glyph = channel?.parentElement?.querySelector('i')
    expect(glyph?.className).toContain('bi-chat-dots')
    expect(glyph?.className).not.toContain('bi-envelope')
  })

  it('keeps the envelope on a mailbox and says nothing about its channel', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, RESUMED_CODE_STEP)
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-code')).not.toBeNull()
    expect(byId('auth-delivered-channel')).toBeNull()
    const plaque = document.querySelector('form .bg-body-tertiary')
    expect(plaque?.querySelector('i')?.className).toContain('bi-envelope')
  })

  it('offers the way past the password where a link can be mailed, and says so', async () => {
    const { context, dispatched } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-new-password')).not.toBeNull()
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    const exit = byId('auth-complete-passwordless')
    expect(exit).not.toBeNull()
    expect(byId('auth-complete-passwordless-idle')).toBeNull()
    fireEvent.click(exit!)
    await flush()

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS,
    ])
    expect(dispatched[0]?.payload).toEqual({ themePick: null })
  })

  it('keeps the way past the password off a registry that mounted no link', async () => {
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-new-password')).not.toBeNull()
    expect(byId('auth-complete-passwordless')).toBeNull()
    const idleExit = byId('auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('keeps it off an installation that cannot mail the link it would rely on', async () => {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: true,
    })
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passwordless')).toBeNull()
    const idleExit = byId('auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('swaps the exit button with its idle twin as sign-in methods change live', async () => {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passwordless')).not.toBeNull()
    expect(byId('auth-complete-passwordless-idle')).toBeNull()
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    act(() => {
      context.scopes.session.data.set('authMethods', [
        { key: 'password', name: null },
      ])
    })
    await flush()

    expect(byId('auth-complete-passwordless')).toBeNull()
    const idleExit = byId('auth-complete-passwordless-idle')
    expect(idleExit).not.toBeNull()
    expect(idleExit?.tagName.toLowerCase()).toBe('span')
    expect(idleExit?.getAttribute('aria-hidden')).toBe('true')
    expect(idleExit?.classList.contains('invisible')).toBe(true)

    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    act(() => {
      context.scopes.session.data.set('authMethods', [
        { key: 'password', name: null },
        { key: 'magic_link', name: null },
      ])
    })
    await flush()

    expect(byId('auth-complete-passwordless')).not.toBeNull()
    expect(byId('auth-complete-passwordless-idle')).toBeNull()
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('omits the exit and twin during recovery while keeping the recovery lead in both lines', async () => {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passwordless')).toBeNull()
    expect(byId('auth-complete-passwordless-idle')).toBeNull()
    expect(byId('auth-set-password-lead')?.textContent).toBe(
      'The code was accepted. Choose a new password.',
    )
    expect(byId('auth-set-password-lead-idle')?.textContent).toBe(
      'The code was accepted. Choose a new password.',
    )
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
   * Put the given sign-in methods live on the session, in button order.
   *
   * @param context The context the surface is mounted over.
   * @param keys The method keys the installation offers.
   */
  function offer(context: HilosAuthContext, keys: readonly string[]): void {
    context.scopes.session.data.set(
      'authMethods',
      keys.map((key) => ({ key, name: null })),
    )
  }

  afterEach(() => {
    cleanup()
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('draws the key above the link, says both in the lead, and runs the ending on a click', async () => {
    supportPasskeys()
    const { context, dispatched } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    offer(context, ['password', 'passkey', 'magic_link'])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    const order = [
      ...(byId('auth-step-tail')?.querySelectorAll('[data-id]') ?? []),
    ].map((node) => node.getAttribute('data-id'))
    expect(order).toEqual([
      'auth-complete-passkey',
      'auth-complete-passwordless',
      'auth-cancel-registration',
    ])
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    fireEvent.click(byId('auth-complete-passkey')!)
    await flush()

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
    ])
    expect(dispatched[0]?.payload).toEqual({
      identifier: 'newcomer@example.com',
    })
  })

  it('names only the key when no link can be mailed', async () => {
    supportPasskeys()
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    offer(context, ['password', 'passkey'])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passkey')).not.toBeNull()
    expect(byId('auth-complete-passwordless-idle')).not.toBeNull()
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account with a passkey instead.',
    )
  })

  it("holds the key's room with a twin in a browser that cannot make one", async () => {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    offer(context, ['password', 'passkey', 'magic_link'])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passkey')).toBeNull()
    const idle = byId('auth-complete-passkey-idle')
    expect(idle).not.toBeNull()
    expect(idle?.getAttribute('aria-hidden')).toBe('true')
    expect(idle?.className).toContain('invisible')
    expect(byId('auth-set-password-lead')?.textContent).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
  })

  it('holds it too where passkeys are off, and not at all on a recovery', async () => {
    supportPasskeys()
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    render(<HilosAuthSurface context={context} />)
    await flush()

    expect(byId('auth-complete-passkey')).toBeNull()
    expect(byId('auth-complete-passkey-idle')).not.toBeNull()
    cleanup()

    const recovery = contextAnswering([PASSWORD_METHOD_KEY]).context
    offer(recovery, ['password', 'passkey'])
    recovery.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    render(<HilosAuthSurface context={recovery} />)
    await flush()

    expect(byId('auth-complete-passkey')).toBeNull()
    expect(byId('auth-complete-passkey-idle')).toBeNull()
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
    cleanup()
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('waits for the device probe, enters consent, and leaves Back usable during the ceremony', async () => {
    const probe = supportPlatformKey()
    const { context, dispatched } = contextAnswering([])
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    context.scopes.session.data.set('passkeyAllowsUnproven', true)
    render(<HilosAuthSurface context={context} />)
    expect(byId('auth-create-passkey')).toBeNull()
    await flush()
    expect(byId('auth-create-passkey')?.textContent).toBe(
      'Create an account with a passkey',
    )
    fireEvent.click(byId('auth-create-passkey')!)
    await flush()
    expect(document.body.textContent).toContain('Before you continue')
    expect(dispatched).toEqual([
      { action: AUTH_ACTION_LEGAL_CONSENT, payload: {} },
    ])
    fireEvent.click(byId('auth-consent-accept')!)
    fireEvent.submit(byId('auth-submit')!.closest('form')!)
    await flush()
    expect(dispatched[1]?.payload).toEqual({
      acceptedRevisions: { terms: 'terms-v1', privacy: 'privacy-v1' },
    })
    expect((byId('auth-consent-accept') as HTMLInputElement).disabled).toBe(
      true,
    )
    expect((byId('auth-restart') as HTMLButtonElement).disabled).toBe(false)
    fireEvent.click(byId('auth-restart')!)
    await flush()
    expect(byId('auth-identifier')).not.toBeNull()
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
    const { context } = contextAnswering([])
    context.scopes.session.data.set(
      'authMethods',
      methods.map((key) => ({ key, name: null })),
    )
    context.scopes.session.data.set('passkeyAllowsUnproven', allowed)
    render(<HilosAuthSurface context={context} />)
    await flush()
    expect(byId('auth-create-passkey')).toBeNull()
  })

  it('follows the policy and the field without mounting or probing again', async () => {
    const probe = supportPlatformKey()
    const { context } = contextAnswering([])
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    render(<HilosAuthSurface context={context} />)
    await flush()
    expect(byId('auth-create-passkey')).toBeNull()
    act(() => {
      context.scopes.session.data.set('passkeyAllowsUnproven', true)
    })
    expect(byId('auth-create-passkey')).not.toBeNull()
    type('auth-identifier', 'a')
    expect(byId('auth-create-passkey')).toBeNull()
    type('auth-identifier', '')
    expect(byId('auth-create-passkey')).not.toBeNull()
    act(() => {
      context.scopes.session.data.set('passkeyAllowsUnproven', false)
    })
    expect(byId('auth-create-passkey')).toBeNull()
    expect(probe).toHaveBeenCalledTimes(1)
  })

  it('keeps the entry absent when the browser probe rejects', async () => {
    supportPlatformKey().mockRejectedValue(new Error('unavailable'))
    const { context } = contextAnswering([])
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    context.scopes.session.data.set('passkeyAllowsUnproven', true)
    render(<HilosAuthSurface context={context} />)
    await flush()
    expect(byId('auth-create-passkey')).toBeNull()
  })

  it('announces registration without claiming an address was confirmed', async () => {
    const { context } = contextAnswering([])
    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    render(<HilosAuthSurface context={context} />)
    await flush()
    expect(document.body.textContent).toContain('You are signed in.')
    expect(document.body.textContent).not.toContain(
      'Your address is confirmed and you are signed in.',
    )
  })
})

describe('HilosAuthSurface server refusal copy (HIL-1516)', () => {
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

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
      const { context } = contextAnswering([PASSWORD_METHOD_KEY])
      const original = context.actions.dispatch.bind(context.actions)
      vi.spyOn(context.actions, 'dispatch').mockImplementation(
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
      render(<HilosAuthSurface context={context} />)
      type('auth-identifier', 'someone@example.com')
      await act(async () => {
        await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      })
      type('auth-password', 'wrong password')
      fireEvent.submit(byId('auth-submit')!.closest('form')!)
      await flush()

      expect(byId('auth-live-assertive')!.textContent).toBe(expected)
      if (expected === '') {
        expect(byId('auth-error')).toBeNull()
        expect(byId('auth-error-idle')!.classList.contains('invisible')).toBe(
          true,
        )
      } else {
        const row = byId('auth-error')!
        expect(row.querySelector('.text-truncate')!.textContent).toBe(expected)
        expect(row.querySelector('b')).toBeNull()
        expect(byId('auth-error-details')!.getAttribute('aria-label')).toBe(
          'Show error details',
        )
      }
      expect(byId('auth-notice')).toBeNull()
      expect((byId('auth-submit') as HTMLButtonElement).disabled).toBe(false)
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
      const { context, emitProjectSignal } = contextAnswering([
        PASSWORD_METHOD_KEY,
      ])
      vi.spyOn(context.actions, 'dispatch').mockReturnValue({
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
      const view = render(<HilosAuthSurface context={context} />)
      type('auth-identifier', identifier)
      await act(async () => {
        await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      })
      if (kind === 'email') type('auth-password', 'still typing')
      view.rerender(<HilosAuthSurface context={context} />)
      const data = {
        identifier: 'somebody-else@example.com',
        step: 'code',
        intent: 'register',
        code: 'reservation_expired',
        message: '<b>The server moved this registration.</b>',
      }
      await act(async () => {
        emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data })
      })
      expect(byId('auth-notice')).toBeNull()
      expect(byId('auth-code')).toBeNull()
      expect((byId('auth-identifier') as HTMLInputElement).value).toBe(
        identifier,
      )
      if (kind === 'email')
        expect((byId('auth-password') as HTMLInputElement).value).toBe(
          'still typing',
        )

      await act(async () => {
        emitProjectSignal({
          type: AUTH_CONVERGE_SIGNAL,
          data: { ...data, identifier: normalized },
        })
      })
      const notice = byId('auth-notice')!
      expect(notice.textContent).toBe(data.message)
      expect(notice.querySelector('b')).toBeNull()
      expect(byId('auth-code')).not.toBeNull()

      await act(async () => {
        emitProjectSignal({
          type: AUTH_CONVERGE_SIGNAL,
          data: {
            ...data,
            identifier: normalized,
            step: 'identifier',
            intent: 'login',
            message: null,
          },
        })
      })
      expect(byId('auth-notice')).toBeNull()
      expect(byId('auth-identifier')).not.toBeNull()
    },
  )

  it.each(['mount', 'handshake'])(
    'shows the pending step sentence on %s',
    async (arrival) => {
      const { context } = contextAnswering([PASSWORD_METHOD_KEY])
      const step = {
        ...LOST_RACE_STEP,
        message: '<b>This address was claimed while you were away.</b>',
      }
      if (arrival === 'mount')
        context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      render(<HilosAuthSurface context={context} />)
      await act(async () => {
        if (arrival === 'handshake')
          context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      })

      const notice = byId('auth-notice')!
      expect(notice.textContent).toBe(step.message)
      expect(notice.querySelector('b')).toBeNull()
      expect(byId('auth-live-polite')!.textContent).toContain(step.message)
      expect(byId('auth-identifier')).not.toBeNull()
    },
  )

  it('leaves a window on another address where it stands, password and all, even if the step carries words', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)
    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    type('auth-password', 'still typing')

    await act(async () => {
      context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
        ...RESUMED_CODE_STEP,
        identifier: 'other@example.com',
        message: 'An ordinary resume does not announce this.',
      })
    })
    expect(byId('auth-code')).toBeNull()
    expect(byId('auth-notice')).toBeNull()
    expect((byId('auth-password') as HTMLInputElement).value).toBe(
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
      const { context } = contextAnswering([PASSWORD_METHOD_KEY])
      const message =
        '<b>The server explains why this address cannot continue.</b>'
      vi.spyOn(context.actions, 'dispatch').mockReturnValue({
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
      render(<HilosAuthSurface context={context} />)
      type('auth-identifier', identifier)
      await act(async () => {
        await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      })

      expect(byId(row)!.textContent).toBe(message)
      expect(byId(row)!.querySelector('b')).toBeNull()
      expect(byId('auth-password')).toBeNull()
      expect(byId('auth-submit')).toBeNull()
      if (status === 'active') expect(byId('auth-identifier-hint')).toBeNull()
    },
  )

  it('uses the empty consent reply sentence in the existing unpublished slot', async () => {
    vi.useFakeTimers()
    const context = onReturnContext('proven')
    const original = context.actions.dispatch.bind(context.actions)
    const unpublishedMessage =
      '<b>This project is still preparing its terms.</b>'
    vi.spyOn(context.actions, 'dispatch').mockImplementation(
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
    render(<HilosAuthSurface context={context} />)
    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    fireEvent.submit(byId('auth-submit')!.closest('form')!)
    await flush()

    const unpublished = byId('legal-consent-unpublished')!
    expect(unpublished.textContent).toBe(unpublishedMessage)
    expect(unpublished.querySelector('b')).toBeNull()
    expect(byId('auth-consent-accept')).toBeNull()
    expect(byId('auth-error')).toBeNull()
    expect((byId('auth-submit') as HTMLButtonElement).disabled).toBe(true)
    expect((byId('auth-restart') as HTMLButtonElement).disabled).toBe(false)
  })
})

it('waits for consent content before exposing the checkbox and retries an unanswered read', async () => {
  vi.useFakeTimers()
  const context = onReturnContext('proven')
  const original = context.actions.dispatch.bind(context.actions)
  let rejectRead!: (reason: Error) => void
  let requested = 0
  context.actions.dispatch = ((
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
  }) as typeof context.actions.dispatch
  try {
    render(<HilosAuthSurface context={context} />)
    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    fireEvent.submit(byId('auth-submit')!.closest('form')!)
    await flush()
    expect(byId('legal-consent-loading')).not.toBeNull()
    expect(byId('auth-consent-accept')).toBeNull()
    expect((byId('auth-submit') as HTMLButtonElement).disabled).toBe(true)
    await act(async () => {
      rejectRead(new Error('No reply'))
    })
    await flush()
    expect(byId('auth-submit')!.textContent).toContain('Try again')
    expect((byId('auth-restart') as HTMLButtonElement).disabled).toBe(false)
    fireEvent.submit(byId('auth-submit')!.closest('form')!)
    await flush()
    expect(byId('auth-consent-line')!.textContent).toContain(
      'By creating an account you accept the',
    )
    expect((byId('auth-submit') as HTMLButtonElement).disabled).toBe(false)
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

it('renders red cancel button on proven_identifier and cancelling dispatches hilos_cancel_registration and returns to address', async () => {
  vi.useFakeTimers()
  const dispatched: Dispatched = []
  try {
    render(<HilosAuthSurface context={onReturnContext('proven', dispatched)} />)

    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()
    fireEvent.click(byId('auth-restart') as Element)
    await flush()

    const resume = byId('auth-resume-password') as HTMLButtonElement | null
    expect(resume).not.toBeNull()
    expect(resume?.disabled).toBe(false)

    const cancel = byId('auth-cancel-registration') as HTMLButtonElement | null
    expect(cancel).not.toBeNull()
    expect(cancel?.type).toBe('button')
    expect(cancel?.textContent).toBe('Cancel registration')
    expect(cancel?.classList.contains('text-danger')).toBe(true)
    expect(cancel?.disabled).toBe(false)

    fireEvent.click(cancel as Element)
    await flush()
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    expect(
      dispatched.filter((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION),
    ).toHaveLength(1)
    expect(
      dispatched.find((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION)
        ?.payload,
    ).toEqual({})

    expect(byId('auth-identifier')).not.toBeNull()
    expect(byId('auth-cancel-registration')).toBeNull()
    expect(document.body.textContent).toContain('Create your account')
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

it('disables cancel button on proven_identifier when detection is outdated', async () => {
  vi.useFakeTimers()
  try {
    render(<HilosAuthSurface context={onReturnContext('proven')} />)

    type('auth-identifier', 'newcomer@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()
    fireEvent.click(byId('auth-restart') as Element)
    await flush()

    const cancel = byId('auth-cancel-registration') as HTMLButtonElement | null
    expect(cancel).not.toBeNull()
    expect(cancel?.disabled).toBe(false)

    type('auth-identifier', 'newcomer@example.co')
    await flush()
    expect(cancel?.disabled).toBe(true)
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

it('toggles password visibility for sign-in, registration, and recovery without form submit or dispatch', async () => {
  vi.useFakeTimers()
  try {
    const { context, dispatched } = contextAnswering([PASSWORD_METHOD_KEY])
    render(<HilosAuthSurface context={context} />)

    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()

    const pwInput = byId('auth-password') as HTMLInputElement
    expect(pwInput).not.toBeNull()
    expect(pwInput.type).toBe('password')
    expect(pwInput.getAttribute('autocomplete')).toBe('current-password')

    const pwToggle = byId('auth-password-toggle') as HTMLButtonElement
    expect(pwToggle).not.toBeNull()
    expect(pwToggle.type).toBe('button')
    expect(pwToggle.getAttribute('aria-label')).toBe('Show password')
    expect(pwToggle.getAttribute('title')).toBe('Show password')
    expect(pwToggle.getAttribute('aria-controls')).toBe('auth-password')
    expect(pwToggle.getAttribute('aria-pressed')).toBeNull()
    expect(pwToggle.querySelector('.bi-eye')).not.toBeNull()

    type('auth-password', 'secret-pass-1')
    await flush()

    const dispatchCountBeforeToggle = dispatched.length

    fireEvent.click(pwToggle)
    await flush()

    expect(pwInput.type).toBe('text')
    expect(pwInput.value).toBe('secret-pass-1')
    expect(pwInput.getAttribute('autocomplete')).toBe('current-password')
    expect(pwToggle.getAttribute('aria-label')).toBe('Hide password')
    expect(pwToggle.getAttribute('title')).toBe('Hide password')
    expect(pwToggle.querySelector('.bi-eye-slash')).not.toBeNull()
    expect(dispatched.length).toBe(dispatchCountBeforeToggle)

    type('auth-password', 'secret-pass-2')
    await flush()
    expect(pwInput.type).toBe('text')
    expect(pwInput.value).toBe('secret-pass-2')

    fireEvent.click(pwToggle)
    await flush()
    expect(pwInput.type).toBe('password')
    expect(pwToggle.getAttribute('aria-label')).toBe('Show password')
    expect(pwToggle.querySelector('.bi-eye')).not.toBeNull()
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

it('resets password visibility across context changes (address, step, intent)', async () => {
  vi.useFakeTimers()
  try {
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'register',
    })
    render(<HilosAuthSurface context={context} />)
    await flush()

    const newPwInput = byId('auth-new-password') as HTMLInputElement
    const newPwToggle = byId('auth-new-password-toggle') as HTMLButtonElement
    expect(newPwInput).not.toBeNull()
    expect(newPwToggle).not.toBeNull()
    expect(newPwInput.type).toBe('password')
    expect(newPwInput.getAttribute('autocomplete')).toBe('new-password')

    fireEvent.click(newPwToggle)
    await flush()
    expect(newPwInput.type).toBe('text')

    cleanup()

    const recoveryContext = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ]).context
    recoveryContext.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    render(<HilosAuthSurface context={recoveryContext} />)
    await flush()

    const recPwInput = byId('auth-new-password') as HTMLInputElement
    const recPwToggle = byId('auth-new-password-toggle') as HTMLButtonElement
    expect(recPwInput).not.toBeNull()
    expect(recPwToggle).not.toBeNull()
    expect(recPwInput.type).toBe('password')
    expect(recPwToggle.getAttribute('aria-label')).toBe('Show password')

    fireEvent.click(recPwToggle)
    await flush()
    expect(recPwInput.type).toBe('text')
    expect(recPwToggle.getAttribute('aria-label')).toBe('Hide password')
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

it('omits toggle buttons when password fields are absent from DOM', async () => {
  vi.useFakeTimers()
  try {
    const { context } = heldIdentifierContext()
    render(<HilosAuthSurface context={context} />)

    expect(byId('auth-password')).toBeNull()
    expect(byId('auth-password-toggle')).toBeNull()
    expect(byId('auth-new-password')).toBeNull()
    expect(byId('auth-new-password-toggle')).toBeNull()
    expect(byId('auth-cancel-registration')).toBeNull()
  } finally {
    cleanup()
    vi.useRealTimers()
  }
})

/**
 * A context that reaches a number by SMS first and by Telegram beside it, whose
 * lookup answers a number with an account. An order for a code is answered with
 * its ticket, and the send line of that ticket closes it the way the server does
 * when Telegram cannot reach the number (HIL-492).
 *
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function unreachableTelegramContext(): {
  context: HilosAuthContext
  dispatched: Dispatched
} {
  const dispatched: Dispatched = []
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
    context: createHilosAuthContext({
      connection,
      scopes: scopesWith([{ key: SMS_CODE_CHANNEL.key, name: null }]),
      actions,
      channels: [SMS_CODE_CHANNEL, TELEGRAM_CODE_CHANNEL],
    }),
  }
}

// A pressed icon method or channel leaves the field for the step it opens in the
// same turn, so the field's group is seen in flight through its own submit: Sign
// in is the pressed button, and the icons beside it are the others.
describe('HilosAuthSurface locks a pressed button at once and the others by its flight (HIL-1767)', () => {
  afterEach(() => {
    cleanup()
    vi.useRealTimers()
  })

  it('keeps a pressed Sign in live-looking until its spinner while the link icon beside it goes off at once', async () => {
    vi.useFakeTimers()
    const { context } = contextAnswering([
      PASSWORD_METHOD_KEY,
      MAGIC_LINK_METHOD_KEY,
    ])
    const dispatch = vi.spyOn(context.actions, 'dispatch')
    const sentActions = (): string[] =>
      dispatch.mock.calls.map(([action]) => action)
    render(<HilosAuthSurface context={context} />)
    type('auth-identifier', 'someone@example.com')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    type('auth-password', 'correct horse')

    let refuse!: (error: ActionError) => void
    dispatch.mockReturnValueOnce({
      requestId: 'login',
      loading: createSignal(false),
      done: new Promise((_resolve, reject) => {
        refuse = reject
      }),
    } as unknown as ActionHandle)
    const submit = byId('auth-submit') as HTMLButtonElement
    const link = byId('auth-icon-magic-link') as HTMLButtonElement
    const spinner = (): Element | null =>
      submit.querySelector('[data-id="loading-button-spinner"]')
    expect(link.disabled).toBe(false)

    fireEvent.click(submit)
    await flush()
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

    fireEvent.click(submit)
    fireEvent.submit(document.querySelector('form') as Element)
    link.click()
    await flush()
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    })
    expect(spinner()).toBeNull()
    expect(submit.classList.contains('disabled')).toBe(false)
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1)
    })
    expect(spinner()).not.toBeNull()
    expect(submit.classList.contains('disabled')).toBe(true)
    expect(submit.disabled).toBe(false)

    fireEvent.click(submit)
    fireEvent.submit(document.querySelector('form') as Element)
    await flush()
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    await act(async () => {
      refuse(new ActionError(AUTH_ACTION_LOGIN, 'fail', 'Incorrect password'))
    })
    await flush()
    expect(document.body.textContent).toContain('Incorrect password')
    expect(submit.hasAttribute('aria-busy')).toBe(false)
    expect(submit.hasAttribute('aria-disabled')).toBe(false)
    expect(spinner()).toBeNull()
    expect(link.disabled).toBe(false)
  })

  it('keeps a channel that cannot reach the number off while the send beside it stays live', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = unreachableTelegramContext()
    const phoneCodeOrders = (): Dispatched =>
      dispatched.filter(
        (call) => call.action === AUTH_ACTION_REQUEST_PHONE_CODE,
      )
    render(<HilosAuthSurface context={context} />)
    type('auth-identifier', '+15551234567')
    await act(async () => {
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    })
    await flush()
    expect((byId('auth-channel-telegram') as HTMLButtonElement).disabled).toBe(
      false,
    )

    fireEvent.click(byId('auth-channel-telegram') as Element)
    await flush()
    await flush()
    expect(phoneCodeOrders()).toHaveLength(1)
    expect(phoneCodeOrders()[0]?.payload).toMatchObject({ channel: 'telegram' })

    // Back on the number with nothing in flight: the channel it was sent over
    // stays off for the reason the server gave, the main send stays live.
    const telegram = byId('auth-channel-telegram') as HTMLButtonElement
    const sms = byId('auth-channel-sms') as HTMLButtonElement
    expect(document.body.textContent).toContain(
      'Telegram cannot reach this number',
    )
    expect(telegram.disabled).toBe(true)
    expect(telegram.hasAttribute('aria-busy')).toBe(false)
    expect(sms.disabled).toBe(false)
    expect(sms.hasAttribute('aria-disabled')).toBe(false)

    telegram.click()
    await flush()
    expect(phoneCodeOrders()).toHaveLength(1)
  })
})
