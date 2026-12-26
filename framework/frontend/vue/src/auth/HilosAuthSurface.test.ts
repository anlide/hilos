// The poorest registry a deployment can declare: ONE method, the password, and no
// channels, providers, passkey or magic link (HIL-409). The chat demo enables
// everything, so nothing else covers the surface assembling for a project that
// wired only a password — and the first live one of those arrives in R3, when the
// React and Angular defaults are written (HIL-424/425).
//
// What is asserted is exactly that: the surface renders, it offers no way in that
// was not declared, and its submit path reaches the wire. The flow machine's own
// behavior is covered by core's authFlow spec and is not re-tested here.
//
// One more registry is mounted below, the magic-link one (HIL-606), for the screen
// that has no equivalent anywhere else: a waiting screen that also takes a code.
// And one with a provider (HIL-926), for where a trip that ended on the park
// lands: the surface's half of that answer lives only here.
import { consentTerms } from '../../../core/test/legal/consentFixture.js'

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
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markRaw } from 'vue'

import HilosAuthSurface from './HilosAuthSurface.vue'
import { hilosAuthGateKey } from './hilosAuthGateKey.js'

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

// The session slot the surface reads the delivery answer from — the default of
// `sessionCodeDelivery` (sessionScope.ts), the same way the ack is read.
const CODE_DELIVERY_SLOT = 'codeDelivery'

// The session slot the unfinished auth step arrives in — the default of
// `sessionPendingAuthStep` (sessionScope.ts), read here the way the ack is.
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

/**
 * What a session that proved its address and owes a password comes back to: the
 * password screen of a registration, which is the screen the way past it lives on
 * (HIL-1008).
 */
const PROVED_REGISTRATION_STEP = {
  identifier: 'newcomer@example.com',
  kind: 'email',
  intent: 'register',
  step: 'set_password',
  channel: null,
  // A deadline is not optional on this step: the hold behind the screen runs
  // out, and a node without one is dropped as half-written (sessionScope).
  expiresAt: Date.now() + 600000,
  code: null,
  message: null,
}

/** The dispatch calls one mounted surface made, in order. */
type Dispatched = Array<{ action: string; payload: Record<string, unknown> }>

/**
 * A context with one password method and nothing else: no channels, no providers.
 * The connection answers every subscription with an unsubscribe and never delivers
 * a signal; the action lifecycle records what was dispatched and resolves it.
 *
 * @param refuseLogin Answer the sign-in with a refusal instead of a success.
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function passwordOnlyContext(refuseLogin = false): {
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
              methods: [PASSWORD_METHOD_KEY],
              registerable: [],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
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
      scopes: scopesWith([{ key: 'password', name: null }]),
      actions,
      channels: [],
    }),
  }
}

/**
 * A context offering the password and the magic link, the pair the letter screen
 * needs: the lookup answers with an account that has both, so the icon shows.
 *
 * @returns The context to mount with, and the dispatch log to assert on.
 */
function magicLinkContext(): {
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
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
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

  return createHilosAuthContext({
    connection,
    scopes: scopesWith([{ key: 'password', name: null }]),
    actions,
    channels: [],
  })
}

/**
 * A context whose lookup answers a free address this deployment WILL register,
 * by both roads it has (HIL-1008). This is the reply that used to put a second
 * way on beside the main button: the envelope stood on the strength of
 * `registerable` naming the magic link, and the password hint stood on the
 * intent alone.
 *
 * @returns The context to mount with.
 */
function registrableIdentifierContext(): HilosAuthContext {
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
              registerable: [PASSWORD_METHOD_KEY, MAGIC_LINK_METHOD_KEY],
              registrationBlock: null,
              signInBlock: null,
              message: null,
            }
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
            : undefined

      return {
        requestId: 'req-registrable',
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
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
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
          : action === AUTH_ACTION_LEGAL_CONSENT
            ? consentTerms()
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
 * A context that starts at a free registrable address and answers, afterwards on
 * return, an address this browser already holds a code for or already proved
 * (HIL-651, HIL-825).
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
    // mount() makes props deeply reactive; the app supplies this context as a
    // module singleton, preserving the connection's subscription-owner identity.
    context: markRaw(
      createHilosAuthContext({ connection, actions, scopes, channels: [] }),
    ),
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
 * A gate double: the surface only ever asks it to close, and the test asks the
 * double whether that happened.
 *
 * @returns The gate to provide, and the spy standing in for `dismiss`.
 */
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

/**
 * Let every pending microtask and the render that follows it settle.
 *
 * @param wrapper The mounted surface to flush the render of.
 */
async function flush(wrapper: {
  vm: { $nextTick: () => Promise<void> }
}): Promise<void> {
  await Promise.resolve()
  await Promise.resolve()
  await wrapper.vm.$nextTick()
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
 * Mount the magic-link registry and walk it to the code screen of the letter,
 * where the send line lives.
 *
 * @returns The mounted surface, standing on the code screen.
 */
async function openLetterCodeScreen(): Promise<VueWrapper> {
  vi.useFakeTimers()
  const { context } = magicLinkContext()
  const wrapper = mount(HilosAuthSurface, { props: { context } })

  await wrapper
    .find('[data-id="auth-identifier"]')
    .setValue('someone@example.com')
  await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
  await flush(wrapper)
  await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
  await flush(wrapper)

  return wrapper
}

/**
 * How many elements of the code screen's form stand before the code field — the
 * unit test's stand-in for its vertical position, which jsdom does not lay out.
 * Counted inside the form, because the live regions above it are visually
 * hidden and gain a node when they speak.
 *
 * @param root The mounted surface's root element.
 * @returns The number of form elements preceding the code field.
 */
function elementsBeforeCodeField(root: Element): number {
  const all = Array.from(root.querySelectorAll('form *'))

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

/** What the trip says when a sign-in exchange failed (oauthLogin.ts). */
const OAUTH_FAILED_MESSAGE = 'OAuth login failed. Please try again.'

const PROVIDER_EMAIL = 'provider@example.test'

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

/** Finish an OAuth exchange before a sign-in surface has mounted. */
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
  afterEach(() => vi.useRealTimers())

  it('holds the restored panel and loading until one dismiss follows the new subscription', async () => {
    vi.useFakeTimers()
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })
    try {
      await flush(wrapper)
      expect(context.connection.state).toBe('connected')
      const button = wrapper.get('[data-id="auth-continue"]')
      expect(button.text()).toBe('Continue')
      expect(button.attributes('disabled')).toBeUndefined()

      await button.trigger('click')
      await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS)
      await flush(wrapper)
      expect(wrapper.text()).toContain('You are signed in.')
      expect(button.attributes('aria-disabled')).toBe('true')
      expect(button.attributes('aria-busy')).toBe('true')
      expect(button.find('[data-id="loading-button-spinner"]').exists()).toBe(
        true,
      )
      expect(current.sent).toEqual([])
      expect(dismissed).not.toHaveBeenCalled()

      // No page_response arrives: sending the subscription alone releases Continue.
      identify()
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      await flush(wrapper)
      expect(button.attributes('aria-busy')).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await flushPromises()
      await flush(wrapper)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.attributes('aria-disabled')).toBeUndefined()
      expect(button.attributes('aria-busy')).toBeUndefined()
      expect(button.find('[data-id="loading-button-spinner"]').exists()).toBe(
        false,
      )
      expect(current.sent).toHaveLength(2)
    } finally {
      wrapper.unmount()
      context.connection.close()
    }
  })

  it('keeps a replacement done panel open until its own Continue succeeds', async () => {
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })
    try {
      await flush(wrapper)
      await wrapper.get('[data-id="auth-continue"]').trigger('click')
      expect(current.sent).toEqual([])

      context.scopes.session.data.set(
        PENDING_ACK_SLOT,
        SESSION_ACK_PASSWORD_CHANGED,
      )
      await flushPromises()
      await flush(wrapper)
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(wrapper.text()).toContain('Your new password is saved.')
      const button = wrapper.get('[data-id="auth-continue"]')
      expect(button.attributes('disabled')).toBeUndefined()
      expect(button.attributes('aria-busy')).toBeUndefined()

      // The late handshake carries the replacement, not the abandoned ack.
      identify(SESSION_ACK_PASSWORD_CHANGED)
      await flushPromises()
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
      ])
      expect(dismissed).not.toHaveBeenCalled()

      await button.trigger('click')
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      expect(button.attributes('aria-busy')).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await flushPromises()
      await flush(wrapper)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.attributes('aria-busy')).toBeUndefined()
      expect(current.sent).toHaveLength(2)
    } finally {
      wrapper.unmount()
      context.connection.close()
    }
  })

  it('preserves a new pending Continue when cancellation returns to the same done values', async () => {
    const { context, current, identify } = doneBeforeSubscription()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })
    try {
      await flush(wrapper)
      await wrapper.get('[data-id="auth-continue"]').trigger('click')
      expect(current.sent).toEqual([])

      // Let Vue apply each ack without draining the canceled submit's chain.
      context.scopes.session.data.set(
        PENDING_ACK_SLOT,
        SESSION_ACK_PASSWORD_CHANGED,
      )
      await wrapper.vm.$nextTick()
      context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
      await wrapper.vm.$nextTick()
      expect(dismissed).not.toHaveBeenCalled()
      const button = wrapper.get('[data-id="auth-continue"]')
      expect(button.attributes('disabled')).toBeUndefined()
      await button.trigger('click')

      await flushPromises()
      await flush(wrapper)
      expect(dismissed).not.toHaveBeenCalled()
      expect(current.sent).toEqual([])
      expect(wrapper.text()).toContain('You are signed in.')
      expect(button.attributes('aria-disabled')).toBe('true')
      expect(button.attributes('aria-busy')).toBe('true')

      identify()
      expect(current.sent).toEqual([
        { type: 'page_subscribe', page: 'main', params: {} },
        {
          type: 'action',
          action: AUTH_ACTION_DISMISS_SESSION_ACK,
          data: {},
          requestId: expect.any(String),
        },
      ])
      await flush(wrapper)
      expect(dismissed).not.toHaveBeenCalled()
      expect(button.attributes('aria-busy')).toBe('true')

      current.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: current.sent[1]!.requestId,
        outcome: 'success',
      })
      await flushPromises()
      await flush(wrapper)
      expect(dismissed).toHaveBeenCalledTimes(1)
      expect(button.attributes('aria-disabled')).toBeUndefined()
      expect(button.attributes('aria-busy')).toBeUndefined()
      expect(current.sent).toHaveLength(2)
    } finally {
      wrapper.unmount()
      context.connection.close()
    }
  })

  it.each(['close', 'unmount'] as const)(
    'cancels Continue on %s before the new socket subscribes',
    async (departure) => {
      const { context, current, identify } = doneBeforeSubscription()
      const { gate, dismissed } = gateDouble()
      const wrapper = mount(HilosAuthSurface, {
        props: { context },
        global: { provide: { [hilosAuthGateKey as symbol]: gate } },
      })
      try {
        await flush(wrapper)
        const button = wrapper.get('[data-id="auth-continue"]')
        await button.trigger('click')
        await flush(wrapper)
        expect(button.attributes('aria-busy')).toBe('true')
        expect(current.sent).toEqual([])
        expect(dismissed).not.toHaveBeenCalled()

        if (departure === 'close') {
          // The session clears the ack while this surface remains mounted.
          context.scopes.session.data.set(PENDING_ACK_SLOT, null)
          await flush(wrapper)
          expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(false)
        } else {
          wrapper.unmount()
        }
        await flushPromises()
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)

        identify()
        await flushPromises()
        expect(current.sent).toEqual([
          { type: 'page_subscribe', page: 'main', params: {} },
        ])
        expect(dismissed).toHaveBeenCalledTimes(departure === 'close' ? 1 : 0)
      } finally {
        if (wrapper.exists()) wrapper.unmount()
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

  it('assembles from a one-password registry with no icon method offered', () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    expect(wrapper.find('[data-id="auth-surface"]').exists()).toBe(true)
    // The frame showing this surface names itself with that heading, so the id
    // is part of the surface's contract, not decoration (HIL-832).
    expect(wrapper.find('[data-id="auth-heading"]').attributes('id')).toBe(
      AUTH_SURFACE_HEADING_ID,
    )
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    // Identifier-first: the whole sign-in surface is that one field until the
    // lookup answers (HIL-423), so neither the password nor a submit shows yet.
    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)
    // Nothing that was not declared: the icon methods and the code channels are
    // rendered from the registry, so an empty one renders none of them.
    expect(wrapper.find('[data-id="auth-icon-passkey"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-icon-magic-link"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="auth-channel-sms"]').exists()).toBe(false)
  })

  it('keeps the submit path alive: the lookup reveals the password and submit signs in', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    // The lookup is debounced by the machine; let it fire and its reply land.
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
    ])
    const password = wrapper.find('[data-id="auth-password"]')
    expect(password.exists()).toBe(true)

    await password.setValue('correct horse')
    // The submit control appears with the revealed password, and it submits the
    // step's form (`type="submit"`), which is what carries the dispatch.
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(true)
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)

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
    const { context, dispatched } = magicLinkContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(
      wrapper.get('[data-id="auth-icon-magic-link"]').get('i').classes(),
    ).toContain('bi-envelope')
    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)

    // Still the same screen the person asked for, now with a way to answer by
    // hand: the heading, the plaque about the link, the field, and the resend.
    expect(wrapper.text()).toContain('Check your inbox')
    expect(wrapper.find('[data-id="auth-link-sent"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-resend"]').exists()).toBe(true)

    await wrapper.find('[data-id="auth-code"]').setValue('135790')
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)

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
    const { context } = magicLinkContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)

    reportSendProgress(CODE_SEND_STATE_NOT_SENT)
    await flush(wrapper)

    // The whole visible output of this leaf: the line says the letter went
    // nowhere, and it says it calmly - not green, because nothing was sent, and
    // not red, because nothing went wrong (HIL-827). No path is named.
    const line = wrapper.find('[data-id="auth-send-progress"]')
    expect(line.text()).toBe(
      'Not really sent to someone@example.com — letters are written here, not mailed',
    )
    expect(line.classes()).toContain('text-body-secondary')
    expect(line.find('i').classes()).toContain('bi-flask')
  })

  it('holds the send line room with an idle twin before the first frame', async () => {
    const wrapper = await openLetterCodeScreen()

    // The code screen stands and nothing has been said about the letter yet:
    // the slot is there anyway, holding one inert copy of the line.
    const slot = wrapper.find('[data-id="auth-send-progress-slot"]')
    expect(slot.element.children).toHaveLength(1)
    const twin = slot.find('[data-id="auth-send-progress-idle"]')
    expect(twin.exists()).toBe(true)
    expect(twin.attributes('aria-hidden')).toBe('true')
    expect(twin.classes()).toContain('invisible')
    expect(twin.find('button').exists()).toBe(false)
    expect(slot.find('[data-id="auth-send-progress"]').exists()).toBe(false)
  })

  it('swaps the twin for the line without moving the code field', async () => {
    const wrapper = await openLetterCodeScreen()
    const before = elementsBeforeCodeField(wrapper.element)

    reportSendProgress(CODE_SEND_STATE_SENT)
    await flush(wrapper)

    // One visible line, no twin, and the field below stands where it stood:
    // the line took the room the twin was holding instead of adding one.
    const slot = wrapper.find('[data-id="auth-send-progress-slot"]')
    expect(slot.element.children).toHaveLength(1)
    expect(slot.find('[data-id="auth-send-progress"]').exists()).toBe(true)
    expect(slot.find('[data-id="auth-send-progress-idle"]').exists()).toBe(
      false,
    )
    expect(elementsBeforeCodeField(wrapper.element)).toBe(before)
  })

  it('offers the full send line behind a button in every state', async () => {
    const wrapper = await openLetterCodeScreen()

    for (const state of [
      CODE_SEND_STATE_QUEUED,
      CODE_SEND_STATE_SENDING,
      CODE_SEND_STATE_SENT,
      CODE_SEND_STATE_FAILED,
      CODE_SEND_STATE_NOT_SENT,
    ]) {
      reportSendProgress(state)
      await flush(wrapper)

      // The button stands in every state, not only on a refusal, and the
      // panel it opens holds the very text the line is showing.
      const line = wrapper.find('[data-id="auth-send-progress"]')
      const details = line.find('[data-id="auth-send-progress-details"]')
      expect(details.exists()).toBe(true)
      expect(details.attributes('aria-label')).toBe('Show the full message')
      await details.trigger('click')
      await flush(wrapper)
      const full = document.querySelector('[data-id="auth-send-progress-full"]')
      expect(full?.textContent?.trim()).toBe(line.text())
      expect(
        document.querySelector('[data-id="auth-send-progress-close"]'),
      ).not.toBeNull()
    }

    // A line the server takes away closes the panel along with it.
    reportSendProgress(null)
    await flush(wrapper)
    expect(document.querySelector('[data-id="auth-send-progress-full"]')).toBe(
      null,
    )
  })

  it('keeps a long provider sentence to the one line and gives all of it to the panel', async () => {
    const wrapper = await openLetterCodeScreen()
    reportSendProgress(CODE_SEND_STATE_FAILED, 'short')
    await flush(wrapper)
    const line = wrapper.find('[data-id="auth-send-progress"]')
    const shortShape = line.element.querySelectorAll('*').length
    const shortClasses = line.classes()

    const sentence = 'x'.repeat(200)
    reportSendProgress(CODE_SEND_STATE_FAILED, sentence)
    await flush(wrapper)

    // Same nodes, same classes: the length is the text's business, and the
    // text is truncated to the room rather than growing it.
    const long = wrapper.find('[data-id="auth-send-progress"]')
    expect(long.element.querySelectorAll('*').length).toBe(shortShape)
    expect(long.classes()).toEqual(shortClasses)
    expect(long.find('span').classes()).toContain('text-truncate')

    await long.find('[data-id="auth-send-progress-details"]').trigger('click')
    await flush(wrapper)
    expect(
      document.querySelector('[data-id="auth-send-progress-full"]')
        ?.textContent,
    ).toContain(`Could not send: ${sentence}`)
  })

  it('takes the finished panel away when the ack is answered in another tab', async () => {
    const { context } = passwordOnlyContext()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })

    // This tab signed nobody in: the ack is the whole reason it shows a panel.
    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(true)

    // The other tab pressed Continue; the server cleared the row and published
    // the cleared mark back here. That, and nothing local, is what closes it.
    context.scopes.session.data.set(PENDING_ACK_SLOT, null)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(false)
    expect(dismissed).toHaveBeenCalledTimes(1)
  })

  it('takes the finished panel away when a handshake says the session owes nothing', async () => {
    const { context, emitProjectSignal } = passwordOnlyContext()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })

    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(true)

    // The clearing frame never arrived; a later handshake restates that the
    // session owes nothing. The panel comes down from that fact, not from the
    // session slot changing — that slot is still the standing mark.
    emitProjectSignal({
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: { data: { pendingAck: null } },
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(false)
    expect(dismissed).toHaveBeenCalledTimes(1)
  })

  it('leaves a screen that has moved on alone when the ack is answered', async () => {
    const { context } = passwordOnlyContext()
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })

    // A kind this build has no panel for: the mark stands on the session, and
    // the surface goes on showing the identifier field. It stands for every tab
    // that LEFT the panel — somebody else's dismissal may not take that screen.
    context.scopes.session.data.set(PENDING_ACK_SLOT, 'ack-from-a-newer-server')
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)

    context.scopes.session.data.set(PENDING_ACK_SLOT, null)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(dismissed).not.toHaveBeenCalled()
  })

  it('tells a tab that came back by reload the address was taken while away', async () => {
    const { context } = passwordOnlyContext()
    // The handshake was answered before this surface existed — the whole of the
    // reload case — so the node is already on the session at mount.
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    // The step alone would leave the address field standing there filled in and
    // unexplained; what the leaf adds is the sentence beside it.
    const field = wrapper.find('[data-id="auth-identifier"]')
    expect((field.element as HTMLInputElement).value).toBe(
      'someone@example.com',
    )
    expect(wrapper.find('[data-id="auth-notice"]').text()).toBe(
      'That address already has an account — sign in instead.',
    )
  })

  it('a tab that came back by reload after losing the race can sign in', async () => {
    const { context } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(true)
  })

  it('tells a tab whose socket only blinked, with no reload under it', async () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)

    // The socket came back and the handshake put the step on the session. Mount
    // is long over, so nothing but the watch can carry this.
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-notice"]').text()).toBe(
      'That address already has an account — sign in instead.',
    )
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
  })

  it('takes an empty open window to the code of a step with no reason, announcing nothing', async () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    // An ordinary unfinished step, arriving while the field is empty. A window
    // with nothing to lose shows what a reload would (HIL-2563), and the step is
    // no news to announce: the session simply stands there, carrying its resend
    // cooldown onto the code screen.
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-resend-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-resend"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('clears the displacement notice together with the field when the session moves to a new address code', async () => {
    const { context } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, LOST_RACE_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(wrapper.get('[data-id="auth-notice"]').text()).toBe(
      LOST_RACE_STEP.message,
    )
    expect(wrapper.get('[data-id="auth-live-polite"]').text()).toContain(
      LOST_RACE_STEP.message,
    )

    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'fresh@example.com',
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
    expect(wrapper.get('[data-id="auth-live-polite"]').text()).not.toContain(
      LOST_RACE_STEP.message,
    )
    expect(wrapper.find('[data-id="auth-resend-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-resend"]').exists()).toBe(false)
    wrapper.unmount()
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

    const context = markRaw(
      createHilosAuthContext({ connection, actions, scopes, channels: [] }),
    )
    const { gate, dismissed } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })

    try {
      await flush(wrapper)

      expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
      expect(wrapper.get('[data-id="auth-notice"]').text()).toBe(
        LOST_RACE_STEP.message,
      )
      expect(wrapper.get('[data-id="auth-live-polite"]').text()).toContain(
        LOST_RACE_STEP.message,
      )

      scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_PASSWORD_CHANGED)
      await wrapper.vm.$nextTick()

      expect(wrapper.get('[data-id="auth-heading"]').text()).toBe(
        'Password changed',
      )
      expect(wrapper.find('[data-id="auth-continue"]').exists()).toBe(true)
      expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
      expect(wrapper.get('[data-id="auth-live-polite"]').text()).not.toContain(
        LOST_RACE_STEP.message,
      )

      await wrapper.get('[data-id="auth-continue"]').trigger('click')
      await wrapper.vm.$nextTick()

      const dismissFrame = socket.sent.find(
        (frame) =>
          frame['type'] === 'action' &&
          frame['action'] === AUTH_ACTION_DISMISS_SESSION_ACK,
      )
      expect(dismissFrame).toBeDefined()
      expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
      expect(
        wrapper.get('[data-id="auth-continue"]').attributes('aria-busy'),
      ).toBe('true')
      expect(dismissed).not.toHaveBeenCalled()

      socket.message({
        type: 'action_success',
        data: { action: AUTH_ACTION_DISMISS_SESSION_ACK },
        requestId: dismissFrame!['requestId'],
        outcome: 'success',
      })
      await flushPromises()
      await flush(wrapper)

      expect(dismissed).toHaveBeenCalledTimes(1)
    } finally {
      wrapper.unmount()
      connection.close()
    }
  })

  it('carries the session resend cooldown when detection enters a held registration code', async () => {
    vi.useFakeTimers()
    const context = onReturnContext('pending')
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    // First lookup consumes onReturnContext's initial `none` reply while keeping
    // the window on a person-typed address so the session step does not steal it.
    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('other@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'newcomer@example.com',
      expiresAt: Date.now() + 600_000,
      resendAt: Date.now() + 60_000,
    })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)

    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-resend-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-resend"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('takes a window that followed its session to the code back to the field on a converge about the address it never typed', async () => {
    const { context, emitProjectSignal } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    // Nobody typed here: the address on this window is the one the session
    // wrote in when the window followed it to the code (HIL-2563).
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, RESUMED_CODE_STEP)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)

    // A converge about another address is somebody else's news.
    const canceled = {
      identifier: 'other@example.com',
      step: 'identifier',
      intent: 'register',
      code: null,
      message: null,
    }
    emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data: canceled })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)

    // The registration of this address is canceled in another tab, and the
    // window that only followed it goes back to the field like every other.
    emitProjectSignal({
      type: AUTH_CONVERGE_SIGNAL,
      data: { ...canceled, identifier: RESUMED_CODE_STEP.identifier },
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
  })

  it('stands both live regions up empty before anything has been said', () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    // The point of the leaf: the region is there BEFORE its text, so the reader
    // announces the change of content rather than the arrival of a node.
    const urgent = wrapper.find('[data-id="auth-live-assertive"]')
    const calm = wrapper.find('[data-id="auth-live-polite"]')
    expect(urgent.exists()).toBe(true)
    expect(calm.exists()).toBe(true)
    expect(urgent.text()).toBe('')
    expect(calm.text()).toBe('')
  })

  it('speaks a refusal from the urgent region while the visible block stays mute', async () => {
    vi.useFakeTimers()
    const { context } = passwordOnlyContext(true)
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    await wrapper.find('[data-id="auth-password"]').setValue('wrong horse')
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-live-assertive"]').text()).toBe(
      'Incorrect password',
    )
    // The same sentence is on the screen for the eye — and carries no role of
    // its own, or the reader would say it twice.
    const visible = wrapper.find('[data-id="auth-error"]')
    expect(visible.text()).toBe('Incorrect password')
    expect(visible.attributes('role')).toBeUndefined()
    expect(visible.attributes('aria-live')).toBeUndefined()
  })

  it('puts the letter, address and all, into the calm region', async () => {
    vi.useFakeTimers()
    const { context } = magicLinkContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-live-polite"]').text()).toBe(
      "We've sent a sign-in link to someone@example.com. Open it to continue.",
    )
    // News belongs to the region now; the plaque that shows it is a colored
    // line and nothing more.
    expect(
      wrapper.find('[data-id="auth-link-sent"]').attributes('role'),
    ).toBeUndefined()
  })

  it('says nothing extra on an empty field while either kind can be reached', async () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    // Never told: what an installation that predates the key looks like.
    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'Your email address or phone number.',
    )

    // Told that half of it works. The partial case is deliberately silent here -
    // the kind that works is still worth typing, and it is named after it is.
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'Your email address or phone number.',
    )
  })

  it('declines registration on an empty field when neither kind can be reached', async () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: false,
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'Your email address or phone number. New accounts cannot be created here — there is nothing to send a code with.',
    )
    // Sign-in and the providers need no channel, so the field itself stays.
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
  })

  it('re-asks a typed address only when its delivery changes (HIL-1102)', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const dispatch = vi.spyOn(context.actions, 'dispatch')
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    expect(dispatch).toHaveBeenCalledTimes(1)

    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    await flush(wrapper)
    expect(dispatch).toHaveBeenCalledTimes(1)

    let finish!: (value: { reply: unknown }) => void
    dispatch.mockReturnValueOnce({
      requestId: 'delivery-refresh',
      loading: createSignal(false),
      done: new Promise((resolve) => {
        finish = resolve
      }),
    } as unknown as ActionHandle)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: false,
    })
    await flush(wrapper)
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(dispatch.mock.calls[1]?.slice(0, 2)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      { identifier: 'newcomer@example.com' },
    ])
    expect(
      (wrapper.find('[data-id="auth-submit"]').element as HTMLButtonElement)
        .disabled,
    ).toBe(true)
    finish({
      reply: {
        identifier: 'newcomer@example.com',
        normalized: 'newcomer@example.com',
        kind: 'email',
        status: 'none',
        methods: [],
        registerable: [],
        registrationBlock: 'no_channel',
        signInBlock: null,
        message:
          'No account for this, and there is nothing to send a code with.',
      },
    })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)
    wrapper.unmount()
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: true,
    })
    await flush(wrapper)
    expect(dispatch).toHaveBeenCalledTimes(2)
  })

  it('blames the missing channel rather than a decision nobody took', async () => {
    vi.useFakeTimers()
    const context = freeIdentifierContext('no_channel')
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('nobody@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'No account for this, and there is nothing to send a code with.',
    )
  })

  it('keeps its own sentence for a registration somebody closed', async () => {
    vi.useFakeTimers()
    const context = freeIdentifierContext('closed')
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('nobody@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'No account for this, and registration is closed.',
    )
  })

  it('leaves a free address one way on, and no password hint beside it', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    // The main button is the whole road from here: the envelope beside it sent
    // mail to the same address and meant the same thing (HIL-1008).
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-icon-magic-link"]').exists()).toBe(
      false,
    )
    // And no rule about a password on a screen that asks for none: this
    // registration is asked for one after the code (HIL-825).
    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('At least')
    expect(wrapper.find('[data-id="auth-identifier-hint"]').text()).toBe(
      'No account yet — this creates one.',
    )
  })

  it('holds one room under the field for the hint and the reveal alike', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    // Before the first character there is no room to hold: the icon row above
    // still stands, and the hint under the field is the tallest thing here.
    expect(wrapper.find('[data-id="auth-reveal-slot"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-reveal-idle"]').exists()).toBe(false)

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await flush(wrapper)

    // Typed, and the lookup has not answered yet: the room is already taken, so
    // the reply that follows changes what is inside it and not its height.
    expect(wrapper.find('[data-id="auth-reveal-idle"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-identifier-hint"]').exists()).toBe(
      false,
    )

    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-reveal-idle"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-identifier-hint"]').exists()).toBe(true)
  })

  it('gives the reveal the same room the twin was holding', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([PASSWORD_METHOD_KEY], null)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    // The reveal is what the twin was a copy of, so it stands in the same slot
    // and the twin steps aside for it.
    expect(wrapper.find('[data-id="auth-reveal-slot"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-reveal-idle"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-identifier-hint"]').exists()).toBe(
      false,
    )
  })

  it('offers the way past the password where a link can be mailed, and says so', async () => {
    const { context, dispatched } = magicLinkContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-new-password"]').exists()).toBe(true)
    // The sentence is the only place the second road is explained, so it changes
    // with the control rather than standing on its own.
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    const exit = wrapper.find('[data-id="auth-complete-passwordless"]')
    expect(exit.exists()).toBe(true)
    expect(
      wrapper.find('[data-id="auth-complete-passwordless-idle"]').exists(),
    ).toBe(false)
    await exit.trigger('click')
    await flush(wrapper)

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_COMPLETE_REGISTRATION_PASSWORDLESS,
    ])
    // No address on the wire: the one this creates an account for is read off
    // the proved hold of this session on the server.
    expect(dispatched[0]?.payload).toEqual({ themePick: null })
  })

  it('keeps the way past the password off a registry that mounted no link', async () => {
    const { context } = passwordOnlyContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-new-password"]').exists()).toBe(true)
    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(false)
    const idleExit = wrapper.find('[data-id="auth-complete-passwordless-idle"]')
    expect(idleExit.exists()).toBe(true)
    expect(idleExit.element.tagName.toLowerCase()).toBe('span')
    expect(idleExit.attributes('aria-hidden')).toBe('true')
    expect(idleExit.classes()).toContain('invisible')

    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('keeps it off an installation that cannot mail the link it would rely on', async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: true,
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    // The method is mounted and the screen is the right one; what is missing is
    // the half the handshake answers, and without it the account would be made
    // with no way back into it.
    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(false)
    const idleExit = wrapper.find('[data-id="auth-complete-passwordless-idle"]')
    expect(idleExit.exists()).toBe(true)
    expect(idleExit.element.tagName.toLowerCase()).toBe('span')
    expect(idleExit.attributes('aria-hidden')).toBe('true')
    expect(idleExit.classes()).toContain('invisible')

    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('swaps the exit button with its idle twin as sign-in methods change live', async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="auth-complete-passwordless-idle"]').exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
    ])
    await flush(wrapper)

    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(false)
    const idleExit = wrapper.find('[data-id="auth-complete-passwordless-idle"]')
    expect(idleExit.exists()).toBe(true)
    expect(idleExit.element.tagName.toLowerCase()).toBe('span')
    expect(idleExit.attributes('aria-hidden')).toBe('true')
    expect(idleExit.classes()).toContain('invisible')

    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password — your account is created when you save it.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'magic_link', name: null },
    ])
    await flush(wrapper)

    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="auth-complete-passwordless-idle"]').exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
    expect(
      wrapper.find('[data-id="auth-set-password-lead-idle"]').text(),
    ).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
  })

  it('omits the exit and twin during recovery while keeping the recovery lead in both lines', async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(
      wrapper.find('[data-id="auth-complete-passwordless"]').exists(),
    ).toBe(false)
    expect(
      wrapper.find('[data-id="auth-complete-passwordless-idle"]').exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toBe(
      'The code was accepted. Choose a new password.',
    )
    expect(wrapper.find('[data-id="auth-set-password-lead-idle"]').text()).toBe(
      'The code was accepted. Choose a new password.',
    )
  })

  it('refuses an account left with no way in, in the refusal row and not the hint', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([], 'no_channel')
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('linkonly@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-error"]').text()).toBe(
      'This account signs in by a mailed link, and this installation has nothing to send it with. Whoever runs it can set that up.',
    )
    // One fact, one voice: the gray line does not repeat it.
    expect(wrapper.find('[data-id="auth-identifier-hint"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-icon-magic-link"]').exists()).toBe(
      false,
    )
    // The field stays: another address is the one thing left to try.
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
  })

  it('keeps the password but drops the recovery key where nothing can mail', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([PASSWORD_METHOD_KEY], null)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: false,
      phone: false,
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-recovery"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-icon-magic-link"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="auth-error"]').exists()).toBe(false)
  })

  it('offers the recovery key where mail can go out', async () => {
    vi.useFakeTimers()
    const context = liveAccountContext([PASSWORD_METHOD_KEY], null)
    context.scopes.session.data.set(CODE_DELIVERY_SLOT, {
      email: true,
      phone: false,
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-recovery"]').exists()).toBe(true)
  })

  it('ends the registration code screen in a red cancel and clears the address row', async () => {
    vi.useFakeTimers()
    const { context } = heldIdentifierContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('reserved@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)

    // The way out says what it does, in the color that says it is not the safe
    // choice, and it is the LAST thing on the card (HIL-829).
    const cancel = wrapper.find('[data-id="auth-cancel-registration"]')
    expect(cancel.exists()).toBe(true)
    expect(cancel.text()).toBe('Cancel registration')
    expect(cancel.classes()).toContain('text-danger')
    // And the row naming the address is a statement again: no control in it.
    expect(wrapper.find('[data-id="auth-restart"]').exists()).toBe(false)

    // What the press DOES is asserted in the React peer of this file and in the
    // chat e2e, not here. Until HIL-994 a SECOND swap of the step branch threw
    // inside Vue's own patch under this test project (P-293); the swap works now,
    // and the press itself is nobody's port yet.
    expect(cancel.attributes('type')).toBe('button')
  })

  it('ends the same screen in a plain Back when a sign-in opened it', async () => {
    vi.useFakeTimers()
    const { context } = magicLinkContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)

    // Nothing is being given up here, so nothing is said in red: the word is the
    // one the consent step already uses, and so is the mark it carries.
    const back = wrapper.find('[data-id="auth-restart"]')
    expect(back.exists()).toBe(true)
    expect(back.text()).toBe('Back')
    expect(back.classes()).not.toContain('text-danger')
    expect(wrapper.find('[data-id="auth-cancel-registration"]').exists()).toBe(
      false,
    )
  })

  it('the code screen turns itself into the expired one when the countdown runs out', async () => {
    vi.useFakeTimers()
    const { context } = expiringLetterContext(10_000)
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-expires-in"]').exists()).toBe(true)

    await vi.advanceTimersByTimeAsync(10_000)
    await flush(wrapper)

    // Nobody is made to type a code that is known to be dead in order to hear
    // that it is dead: the field and its Confirm go, and one button is left.
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-code-expired"]').text()).toContain(
      'That code has expired.',
    )
    expect(wrapper.find('[data-id="auth-code-renew"]').exists()).toBe(true)
    // The errand has not changed, so neither has the heading (HIL-606).
    expect(wrapper.text()).toContain('Check your inbox')
    // The screen's own news, said calmly - it is not a refusal of anything the
    // person did.
    expect(wrapper.find('[data-id="auth-live-polite"]').text()).toContain(
      'That code has expired.',
    )
    expect(wrapper.find('[data-id="auth-live-assertive"]').text()).toBe('')
  })

  it('the button on the expired screen orders the first send of the flow again', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = expiringLetterContext(10_000)
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.find('[data-id="auth-icon-magic-link"]').trigger('click')
    await flush(wrapper)
    await vi.advanceTimersByTimeAsync(10_000)
    await flush(wrapper)

    await wrapper.find('[data-id="auth-code-renew"]').trigger('click')
    await flush(wrapper)

    // The send that STARTED this flow, dispatched again - and the code screen
    // comes back with a field and a countdown of its own. That is the fourth
    // screen of one mount and the third swap of the step branch: the move this
    // test project could not make until it compiled templates the way the
    // shipped build does (HIL-994, vitest.config.ts).
    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_REQUEST_MAGIC_LINK,
      AUTH_ACTION_REQUEST_MAGIC_LINK,
    ])
    expect(dispatched[2]?.payload).toEqual({ email: 'someone@example.com' })
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-expires-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-code-expired"]').exists()).toBe(false)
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
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    await vi.advanceTimersByTimeAsync(10_000)
    await flush(wrapper)

    // Before refusal: only auth-error-slot stands between alert and actions.
    const expiredAlert = wrapper.find('[data-id="auth-code-expired"]')
    expect(expiredAlert.exists()).toBe(true)
    expect(expiredAlert.text()).toContain('That code has expired.')
    const slot = wrapper.find('[data-id="auth-error-slot"]')
    expect(slot.exists()).toBe(true)
    const actionsBlock = wrapper.find('[data-id="auth-step-actions"]')
    expect(actionsBlock.exists()).toBe(true)
    expect(actionsBlock.classes()).toContain('mt-auto')
    expect(expiredAlert.element.nextElementSibling).toBe(slot.element)
    expect(slot.element.nextElementSibling).toBe(actionsBlock.element)

    const idle = slot.find('[data-id="auth-error-idle"]')
    expect(idle.exists()).toBe(true)
    expect(idle.classes()).toContain('invisible')
    expect(idle.attributes('aria-hidden')).toBe('true')
    expect(slot.find('[data-id="auth-error"]').exists()).toBe(false)
    expect(slot.find('[data-id="auth-error-details"]').exists()).toBe(false)

    const liveAssertive = wrapper.find('[data-id="auth-live-assertive"]')
    const liveAssertiveEl = liveAssertive.element
    expect(liveAssertive.text()).toBe('')
    expect(wrapper.find('[data-id="auth-live-polite"]').text()).toContain(
      'That code has expired.',
    )

    // Renew: first attempt fails with server refusal without next.
    await wrapper.find('[data-id="auth-code-renew"]').trigger('click')
    await flush(wrapper)

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(dispatched[0]?.payload).toEqual({ email: 'someone@example.com' })

    // Stays on code_expired: code field and Confirm do not reappear.
    expect(wrapper.find('[data-id="auth-code-expired"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-code-expired"]').text()).toContain(
      'That code has expired.',
    )
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)

    // Visible error row shown with verbatim server message before actions.
    const errorRow = slot.find('[data-id="auth-error"]')
    expect(errorRow.exists()).toBe(true)
    expect(errorRow.text()).toBe(registrationRefusalMessage)
    expect(slot.find('[data-id="auth-error-idle"]').exists()).toBe(false)
    expect(errorRow.find('.text-truncate').text()).toBe(
      registrationRefusalMessage,
    )
    expect(errorRow.attributes('role')).toBeUndefined()
    expect(errorRow.attributes('aria-live')).toBeUndefined()
    expect(slot.attributes('role')).toBeUndefined()
    expect(slot.attributes('aria-live')).toBeUndefined()

    // No second alert element carries this phrase.
    const alertsWithRefusal = wrapper
      .findAll('.alert')
      .filter((node) => node.text().includes(registrationRefusalMessage))
    expect(alertsWithRefusal).toHaveLength(1)
    expect(alertsWithRefusal[0]?.attributes('data-id')).toBe('auth-error')

    // Live assertive is the same node and carries exactly one copy.
    expect(wrapper.find('[data-id="auth-live-assertive"]').element).toBe(
      liveAssertiveEl,
    )
    expect(liveAssertive.text()).toBe(registrationRefusalMessage)
    expect(wrapper.find('[data-id="auth-live-polite"]').text()).toContain(
      'That code has expired.',
    )

    // Details button and modal.
    const detailsButton = errorRow.find('[data-id="auth-error-details"]')
    expect(detailsButton.exists()).toBe(true)
    expect(detailsButton.attributes('aria-label')).toBe('Show error details')
    await detailsButton.trigger('click')
    await flush(wrapper)
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(
      document
        .querySelector('[data-id="auth-error-full"]')
        ?.textContent?.trim(),
    ).toBe(registrationRefusalMessage)

    // Twin parity: row and idle classes match (modulo invisible), icons and truncated span match.
    const rowClasses = errorRow.classes().slice().sort()
    const idleClasses = idle
      .classes()
      .filter((c) => c !== 'invisible')
      .sort()
    expect(idleClasses).toEqual(rowClasses)
    expect(idle.find('i.bi-exclamation-circle').exists()).toBe(true)
    expect(errorRow.find('i.bi-exclamation-circle').exists()).toBe(true)
    expect(idle.find('span.text-truncate').exists()).toBe(true)
    expect(errorRow.find('span.text-truncate').exists()).toBe(true)
    expect(idle.find('span.btn').classes().sort()).toEqual(
      detailsButton.classes().sort(),
    )
    expect(idle.find('button').exists()).toBe(false)

    // Code height twin keeps its ERROR_ROW_TWIN_CLASS and structure.
    const roomIdle = wrapper.find('[data-id="auth-step-room-idle"]')
    expect(roomIdle.classes()).toContain('invisible')
    expect(roomIdle.attributes('aria-hidden')).toBe('true')
    expect(roomIdle.attributes('inert')).toBeDefined()
    expect(roomIdle.element.children).toHaveLength(4)
    expect(roomIdle.find('[data-id]').exists()).toBe(false)
    expect(
      roomIdle.find('form, input, select, textarea, button').exists(),
    ).toBe(false)
    expect(roomIdle.find('[data-autofocus]').exists()).toBe(false)
    const codeTwin = roomIdle.element.children.item(1) as HTMLElement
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
    await wrapper.find('[data-id="auth-code-renew"]').trigger('click')
    await flush(wrapper)

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REGISTER)
    expect(document.querySelector('[data-id="auth-error-full"]')).toBeNull()
    expect(wrapper.find('[data-id="auth-code-expired"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-expires-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(true)

    wrapper.unmount()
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
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    await vi.advanceTimersByTimeAsync(10_000)
    await flush(wrapper)

    // Before refusal: slot is positioned between code_expired alert and actions.
    const expiredAlert = wrapper.find('[data-id="auth-code-expired"]')
    expect(expiredAlert.exists()).toBe(true)
    const slot = wrapper.find('[data-id="auth-error-slot"]')
    expect(slot.exists()).toBe(true)
    const actionsBlock = wrapper.find('[data-id="auth-step-actions"]')
    expect(actionsBlock.exists()).toBe(true)
    expect(actionsBlock.classes()).toContain('mt-auto')
    expect(expiredAlert.element.nextElementSibling).toBe(slot.element)
    expect(slot.element.nextElementSibling).toBe(actionsBlock.element)

    const idle = slot.find('[data-id="auth-error-idle"]')
    expect(idle.exists()).toBe(true)
    expect(idle.classes()).toContain('invisible')
    expect(idle.attributes('aria-hidden')).toBe('true')
    expect(slot.find('[data-id="auth-error"]').exists()).toBe(false)
    expect(slot.find('[data-id="auth-error-details"]').exists()).toBe(false)

    // Renew: dispatches hilos_request_phone_code, stays on code_expired on refusal.
    await wrapper.find('[data-id="auth-code-renew"]').trigger('click')
    await flush(wrapper)

    expect(dispatched).toHaveLength(1)
    expect(dispatched[0]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(dispatched[0]?.payload).toEqual({
      phone: '+15550100',
      channel: 'sms',
    })

    expect(wrapper.find('[data-id="auth-code-expired"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)

    // Shows server refusal message verbatim.
    const errorRow = slot.find('[data-id="auth-error"]')
    expect(errorRow.exists()).toBe(true)
    expect(errorRow.text()).toBe(phoneRefusalMessage)
    expect(slot.find('[data-id="auth-error-idle"]').exists()).toBe(false)
    expect(errorRow.find('.text-truncate').text()).toBe(phoneRefusalMessage)
    expect(errorRow.attributes('role')).toBeUndefined()
    expect(errorRow.attributes('aria-live')).toBeUndefined()
    expect(slot.attributes('role')).toBeUndefined()
    expect(slot.attributes('aria-live')).toBeUndefined()

    expect(wrapper.find('[data-id="auth-live-assertive"]').text()).toBe(
      phoneRefusalMessage,
    )
    expect(wrapper.find('[data-id="auth-live-polite"]').text()).toContain(
      'That code has expired.',
    )

    // Details button and modal dialog.
    const detailsButton = errorRow.find('[data-id="auth-error-details"]')
    expect(detailsButton.attributes('aria-label')).toBe('Show error details')
    await detailsButton.trigger('click')
    await flush(wrapper)
    expect(document.querySelector('.modal-title')?.textContent?.trim()).toBe(
      'Error details',
    )
    expect(
      document
        .querySelector('[data-id="auth-error-full"]')
        ?.textContent?.trim(),
    ).toBe(phoneRefusalMessage)

    // Subsequent attempt clears refusal and successfully transitions back to code screen.
    await wrapper.find('[data-id="auth-code-renew"]').trigger('click')
    await flush(wrapper)

    expect(dispatched).toHaveLength(2)
    expect(dispatched[1]?.action).toBe(AUTH_ACTION_REQUEST_PHONE_CODE)
    expect(document.querySelector('[data-id="auth-error-full"]')).toBeNull()
    expect(wrapper.find('[data-id="auth-code-expired"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-expires-in"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(true)

    wrapper.unmount()
    document.body.innerHTML = ''
  })

  it('answers a provider trip that failed with a refusal on the form', async () => {
    const world = oauthTripWorld()
    const wrapper = mount(HilosAuthSurface, {
      props: { context: world.context },
    })
    expect(
      wrapper.get('[data-id="auth-icon-oauth-github"]').get('i').classes(),
    ).toContain('bi-github')
    await wrapper.find('[data-id="auth-icon-oauth-github"]').trigger('click')
    await flush(wrapper)
    // Parked on the trip: the waiting screen, not the field.
    expect(wrapper.find('[data-id="auth-cancel"]').exists()).toBe(true)

    world.courier('')
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB_PROVIDER,
      reason: OAUTH_REASON_LOGIN_FAILED,
      message: OAUTH_FAILED_MESSAGE,
      email: null,
      linkToken: null,
    })
    await flush(wrapper)

    // The refusal of this form, on its refusal line — not news in the notice.
    expect(wrapper.find('[data-id="auth-error"]').text()).toBe(
      OAUTH_FAILED_MESSAGE,
    )
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-live-assertive"]').text()).toBe(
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
      const wrapper = mount(HilosAuthSurface, {
        props: { context: world.context },
      })
      await wrapper.find('[data-id="auth-icon-oauth-github"]').trigger('click')
      await flush(wrapper)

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
      await flush(wrapper)

      const plaque = wrapper.get('[data-id="auth-consent-provider"]')
      expect(plaque.attributes('data-provider')).toBe(GITHUB_PROVIDER)
      expect(plaque.text()).toBe(label)
      await wrapper.get('[data-id="auth-restart"]').trigger('click')
      expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
    },
  )

  it('returns quietly when the person ends the trip', async () => {
    const world = oauthTripWorld()
    const wrapper = mount(HilosAuthSurface, {
      props: { context: world.context },
    })
    await wrapper.find('[data-id="auth-icon-oauth-github"]').trigger('click')
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-cancel"]').exists()).toBe(true)

    // Declined at the provider: the courier brings an error and no code.
    world.courier('access_denied')
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
  })

  it('reshapes itself when the installation switches a method off (HIL-427)', async () => {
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
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    expect(wrapper.find('[data-id="auth-icon-passkey"]').exists()).toBe(true)

    // The frame the settings library sends lands in the same session slot.
    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
    ])
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-id="auth-icon-passkey"]').exists()).toBe(false)
    expect(context.actions.dispatch).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

describe('HilosAuthSurface in a browser that refuses cookies', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('draws the card that says why in place of every form, and sends nothing', async () => {
    vi.spyOn(navigator, 'cookieEnabled', 'get').mockReturnValue(false)
    const { context, dispatched } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="cookies-refused"]').exists()).toBe(true)
    // The card's heading takes the surface's id, so a modal around it is named
    // by the refusal rather than by a sign-in heading that is not drawn.
    const heading = wrapper.find('[data-id="cookies-refused-heading"]')
    expect(heading.element.tagName).toBe('H2')
    expect(heading.attributes('id')).toBe(AUTH_SURFACE_HEADING_ID)
    expect(heading.text()).toBe(COOKIES_REFUSED_COPY.title)
    expect(wrapper.find('[data-id="auth-heading"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="cookies-refused-link-kept"]').exists()).toBe(
      false,
    )
    expect(dispatched).toEqual([])
    wrapper.unmount()
  })
})

describe('HilosAuthSurface on a sign-in held on its second factor (HIL-494)', () => {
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

  it('restores provider consent on mount and drops the proof when the form leaves', async () => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const open = vi.mocked(window.open)
    const wrapper = mount(HilosAuthSurface, {
      props: { context: world.context },
    })
    try {
      await flush(wrapper)
      expect(wrapper.get('[data-id="auth-consent-provider"]').text()).toBe(
        PROVIDER_EMAIL,
      )
      expect(open).toHaveBeenCalledOnce()
    } finally {
      wrapper.unmount()
      world.unbind()
      activeTrip = null
    }
    expect(createOAuthLogin(world.context).peekOAuthAccount()).toBeNull()
  })

  it.each([
    ['second factor', PENDING_AUTH_STEP_SLOT, HELD_STEP, 'auth-code'],
    [
      'session acknowledgement',
      PENDING_ACK_SLOT,
      SESSION_ACK_REGISTERED,
      'auth-continue',
    ],
    [
      'account block',
      'accountBlocked',
      { identifier: PROVIDER_EMAIL },
      'auth-identifier',
    ],
    [
      'signed-in session',
      'currentUser',
      { entityType: 'user', id: 7 },
      'auth-identifier',
    ],
  ] as const)(
    'preserves the %s when provider consent is pending on mount',
    async (_kind, slot, value, element) => {
      const world = oauthTripWorld()
      await holdProviderConsent(world)
      world.context.scopes.session.data.set(slot, value)
      const wrapper = mount(HilosAuthSurface, {
        props: { context: world.context },
      })
      try {
        await flush(wrapper)
        expect(wrapper.find(`[data-id="${element}"]`).exists()).toBe(true)
        expect(wrapper.find('[data-id="auth-consent-provider"]').exists()).toBe(
          false,
        )
      } finally {
        wrapper.unmount()
        dropOAuthAccount()
        world.unbind()
        activeTrip = null
      }
    },
  )

  it('keeps the existing-account sign-in prompt when consent is also pending', async () => {
    const world = oauthTripWorld()
    await holdProviderConsent(world)
    const oauth = createOAuthLogin(world.context)
    const userId = createSignal<number | null>(null)
    const stopReplay = oauth.bindOAuthLinkReplay(userId)
    oauth.armOAuthLink('existing@example.test', 'link-proof')
    const wrapper = mount(HilosAuthSurface, {
      props: { context: world.context },
    })
    try {
      await flush(wrapper)
      expect(wrapper.find('[data-id="auth-link-prompt"]').exists()).toBe(true)
      expect(wrapper.find('[data-id="auth-consent-provider"]').exists()).toBe(
        false,
      )
    } finally {
      wrapper.unmount()
      userId.set(7)
      stopReplay()
      world.unbind()
      activeTrip = null
    }
  })

  it('draws the code step restored by the handshake, with the trust the step offers', async () => {
    const { context } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-heading"]').text()).toBe(
      'Two-step verification',
    )
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('label[for="auth-trust-device"]').text()).toBe(
      "Don't ask again on this device for 30 days",
    )
    expect(wrapper.find('[data-id="auth-reset-start"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('offers no trust when the step names none, and the removal date when one is asked', async () => {
    const { context } = passwordOnlyContext()
    const effectiveAt = new Date(2026, 9, 2, 12).getTime()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...HELD_STEP,
      secondFactor: { trustDeviceDays: null, resetEffectiveAt: effectiveAt },
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-trust-device"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-reset-start"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-reset-pending"]').text()).toContain(
      '2026',
    )
    wrapper.unmount()
  })

  it('sends the code with the kind the person chose and the trust they asked for', async () => {
    const { context, dispatched } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    await wrapper.find('[data-id="auth-backup-toggle"]').trigger('click')
    expect(wrapper.find('label[for="auth-code"]').text()).toBe('Backup code')
    await wrapper.find('[data-id="auth-code"]').setValue('abcde-fghjk')
    await wrapper.find('[data-id="auth-trust-device"]').setValue(true)
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)

    expect(dispatched.at(-1)).toEqual({
      action: 'hilos_confirm_second_factor',
      payload: { code: 'abcde-fghjk', backupCode: true, trustDevice: true },
    })
    wrapper.unmount()
  })

  it('opens the removal screen locally and comes back from it', async () => {
    const { context, dispatched } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    const before = dispatched.length

    await wrapper.find('[data-id="auth-reset-start"]').trigger('click')
    expect(wrapper.find('[data-id="auth-heading"]').text()).toBe(
      'Remove two-step verification',
    )
    expect(wrapper.find('[data-id="auth-submit"]').text()).toBe(
      'Request removal',
    )
    await wrapper.find('[data-id="auth-reset-back"]').trigger('click')

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(dispatched.length).toBe(before)
    wrapper.unmount()
  })

  it('lets the held sign-in go on Back', async () => {
    const { context, dispatched } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    await wrapper.find('[data-id="auth-restart"]').trigger('click')
    await flush(wrapper)

    expect(dispatched.map((entry) => entry.action)).toContain(
      'hilos_cancel_second_factor',
    )
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('follows the wait another tab of the browser reached, and its release', async () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, HELD_STEP)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-heading"]').text()).toBe(
      'Two-step verification',
    )

    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      identifier: null,
      kind: null,
      intent: 'login',
      step: 'identifier',
      channel: null,
      expiresAt: null,
      code: 'second_factor_attempts',
      message: 'Too many wrong codes. Sign in again.',
    })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-notice"]').text()).toBe(
      'Too many wrong codes. Sign in again.',
    )
    wrapper.unmount()
  })

  it('asks for the secret of the enrolment it stands on, and draws its code and key', async () => {
    const { context, dispatched } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...HELD_STEP,
      step: 'second_factor_setup',
    })
    const lifecycle = context.actions as unknown as {
      dispatch: (action: string, payload: Record<string, unknown>) => unknown
    }
    const dispatch = lifecycle.dispatch
    lifecycle.dispatch = (action, payload) =>
      action === 'hilos_second_factor_setup_start'
        ? (dispatched.push({ action, payload }),
          {
            requestId: 'req-setup',
            loading: createSignal(false),
            done: Promise.resolve({
              reply: {
                ok: true,
                secondFactor: {
                  trustDeviceDays: 30,
                  resetEffectiveAt: null,
                  setup: {
                    secret: 'JBSWY3DPEHPK3PXP',
                    otpauthUri:
                      'otpauth://totp/Hilos:ada%40b.com?secret=JBSWY3DPEHPK3PXP&issuer=Hilos',
                  },
                },
              },
            }),
          })
        : dispatch(action, payload)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    await flush(wrapper)

    expect(dispatched.map((entry) => entry.action)).toContain(
      'hilos_second_factor_setup_start',
    )
    expect(wrapper.find('[data-id="auth-setup-lead"]').text()).toContain(
      'Your administrator requires two-step verification',
    )
    expect(wrapper.find('[data-id="qr-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-setup-secret"]').text()).toBe(
      'JBSWY3DPEHPK3PXP',
    )
    wrapper.unmount()
  })
})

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
    vi.useRealTimers()
  })

  /**
   * What the actions of every step look like: the block at the bottom of the
   * room holds the main button, and under it the room of the tail — the live
   * tail first, its invisible twin second, and the twin names nothing.
   *
   * @param wrapper The mounted surface, standing on the step.
   * @param main The data-id of the step's main button.
   */
  function expectActionsAtTheBottom(wrapper: VueWrapper, main: string): void {
    const actions = wrapper.find('[data-id="auth-step-actions"]')
    expect(actions.classes()).toContain('mt-auto')
    expect(actions.find(`[data-id="${main}"]`).exists()).toBe(true)

    const tail = actions.find('[data-id="auth-step-tail"]')
    expect(tail.classes()).toContain('hilos-stack')
    expect(tail.element.children).toHaveLength(2)
    const twin = tail.element.children.item(1)
    expect(twin?.getAttribute('aria-hidden')).toBe('true')
    expect(twin?.classList.contains('invisible')).toBe(true)
    expect(twin?.querySelector('[data-id], button, input')).toBeNull()
  }

  it('stacks the live step over twins that no locator, focus trap or reader can find', () => {
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    const room = wrapper.find('[data-id="auth-step-room"]')
    expect(room.classes()).toContain('hilos-stack')
    const idle = room.find('[data-id="auth-step-room-idle"]')
    expect(idle.classes()).toContain('hilos-stack')
    expect(idle.classes()).toContain('invisible')
    expect(idle.attributes('aria-hidden')).toBe('true')
    expect(idle.attributes('inert')).toBeDefined()
    // Four steps can turn out tallest: the identifier, the code, the password
    // and the second factor. The rest of the ordinary path is shorter than one
    // of them on every width, and the steps that grow the card have no twin.
    expect(idle.element.children).toHaveLength(4)
    // The rule of a twin: nothing inside that a strict locator, a count() > 0
    // wait, the focus trap or a form would find.
    expect(idle.find('[data-id]').exists()).toBe(false)
    expect(idle.find('form, input, select, textarea, button').exists()).toBe(
      false,
    )
    expect(idle.find('[data-autofocus]').exists()).toBe(false)
    // The live step stands beside the twins in the same cell, not inside them.
    expect(room.element.children).toHaveLength(2)
    expect(wrapper.find('form').element.parentElement).toBe(room.element)
  })

  it('stands the actions of the identifier step at the bottom once there is a main button', async () => {
    vi.useFakeTimers()
    const { context } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    // An empty field has no main button and therefore no block of actions.
    expect(wrapper.find('[data-id="auth-step-actions"]').exists()).toBe(false)

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expectActionsAtTheBottom(wrapper, 'auth-submit')
  })

  it('stands the actions of the terms step at the bottom', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    // A local move to the terms screen — this dispatches nothing.
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-consent-accept"]').exists()).toBe(true)
    expectActionsAtTheBottom(wrapper, 'auth-submit')
  })

  it('stands the actions of the code step at the bottom', async () => {
    const wrapper = await openLetterCodeScreen()

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expectActionsAtTheBottom(wrapper, 'auth-submit')
  })

  it('stands the actions of the password step at the bottom', async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-new-password"]').exists()).toBe(true)
    expectActionsAtTheBottom(wrapper, 'auth-submit')
  })

  it('stands the one button of the finished panel where a main button stands', async () => {
    const { context } = passwordOnlyContext()
    const { gate } = gateDouble()
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      global: { provide: { [hilosAuthGateKey as symbol]: gate } },
    })

    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    await flush(wrapper)

    expectActionsAtTheBottom(wrapper, 'auth-continue')
  })

  it('names the channel of a delivered code by the plaque glyph and a line for the reader only', async () => {
    const context = smsContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, PHONE_CODE_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    // The same words the screen used to print under the plaque, now inside it
    // and for the ear only: the e2e specs read them by this data-id still.
    const channel = wrapper.find('[data-id="auth-delivered-channel"]')
    expect(channel.classes()).toContain('visually-hidden')
    expect(channel.text()).toBe('Sent via SMS.')
    // The plaque draws the channel and not an envelope: this number was not
    // mailed, and the glyph is now where the channel is named for the eye.
    const glyph = channel.element.parentElement?.querySelector('i')
    expect(glyph?.className).toContain('bi-chat-dots')
    expect(glyph?.className).not.toContain('bi-envelope')
  })

  it('keeps the envelope on a mailbox and says nothing about its channel', async () => {
    const { context } = passwordOnlyContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, RESUMED_CODE_STEP)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-delivered-channel"]').exists()).toBe(
      false,
    )
    const plaque = wrapper.find('form .bg-body-tertiary')
    expect(plaque.find('i').classes()).toContain('bi-envelope')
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

  afterEach(() => {
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('draws the key above the link, says both in the lead, and runs the ending on a click', async () => {
    supportPasskeys()
    const { context, dispatched } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'passkey', name: null },
      { key: 'magic_link', name: null },
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    const tail = wrapper.find('[data-id="auth-step-tail"]')
    const order = tail
      .findAll('[data-id]')
      .map((node) => node.attributes('data-id'))
    expect(order).toEqual([
      'auth-complete-passkey',
      'auth-complete-passwordless',
      'auth-cancel-registration',
    ])
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    await wrapper.find('[data-id="auth-complete-passkey"]').trigger('click')
    await flush(wrapper)

    expect(dispatched.map((call) => call.action)).toEqual([
      AUTH_ACTION_REGISTRATION_PASSKEY_OPTIONS,
    ])
    expect(dispatched[0]?.payload).toEqual({
      identifier: 'newcomer@example.com',
    })
  })

  it('names only the key when no link can be mailed', async () => {
    supportPasskeys()
    const { context } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'passkey', name: null },
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-complete-passkey"]').exists()).toBe(
      true,
    )
    expect(
      wrapper.find('[data-id="auth-complete-passwordless-idle"]').exists(),
    ).toBe(true)
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account with a passkey instead.',
    )
  })

  it("holds the key's room with a twin in a browser that cannot make one", async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'password', name: null },
      { key: 'passkey', name: null },
      { key: 'magic_link', name: null },
    ])
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-complete-passkey"]').exists()).toBe(
      false,
    )
    const idle = wrapper.find('[data-id="auth-complete-passkey-idle"]')
    expect(idle.exists()).toBe(true)
    expect(idle.attributes('aria-hidden')).toBe('true')
    expect(idle.classes()).toContain('invisible')
    expect(wrapper.find('[data-id="auth-set-password-lead"]').text()).toContain(
      'Choose a password, or create the account without one and sign in by a mailed link instead.',
    )
  })

  it('holds it too where passkeys are off, and not at all on a recovery', async () => {
    supportPasskeys()
    const { context } = magicLinkContext()
    context.scopes.session.data.set(
      PENDING_AUTH_STEP_SLOT,
      PROVED_REGISTRATION_STEP,
    )
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-complete-passkey"]').exists()).toBe(
      false,
    )
    expect(
      wrapper.find('[data-id="auth-complete-passkey-idle"]').exists(),
    ).toBe(true)

    const recovery = magicLinkContext().context
    recovery.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const recovering = mount(HilosAuthSurface, {
      props: { context: recovery },
    })
    await flush(recovering)

    expect(
      recovering.find('[data-id="auth-complete-passkey-idle"]').exists(),
    ).toBe(false)
    expect(recovering.find('[data-id="auth-complete-passkey"]').exists()).toBe(
      false,
    )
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
    delete (globalThis as { PublicKeyCredential?: unknown }).PublicKeyCredential
    delete (navigator as { credentials?: unknown }).credentials
  })

  it('waits for the device probe, enters consent, and leaves Back usable during the ceremony', async () => {
    const probe = supportPlatformKey()
    const { context, dispatched } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    context.scopes.session.data.set('passkeyAllowsUnproven', true)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').text()).toBe(
      'Create an account with a passkey',
    )
    await wrapper.find('[data-id="auth-create-passkey"]').trigger('click')
    await flush(wrapper)
    expect(wrapper.text()).toContain('Before you continue')
    expect(dispatched).toEqual([
      { action: AUTH_ACTION_LEGAL_CONSENT, payload: {} },
    ])
    await wrapper.find('[data-id="auth-consent-accept"]').setValue(true)
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)
    expect(dispatched[1]?.payload).toEqual({
      acceptedRevisions: { terms: 'terms-v1', privacy: 'privacy-v1' },
    })
    expect(
      wrapper.find('[data-id="auth-consent-accept"]').attributes('disabled'),
    ).toBeDefined()
    expect(
      wrapper.find('[data-id="auth-restart"]').attributes('disabled'),
    ).toBeUndefined()
    await wrapper.find('[data-id="auth-restart"]').trigger('click')
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(probe).toHaveBeenCalledTimes(1)
    wrapper.unmount()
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
    const { context } = magicLinkContext()
    context.scopes.session.data.set(
      'authMethods',
      methods.map((key) => ({ key, name: null })),
    )
    context.scopes.session.data.set('passkeyAllowsUnproven', allowed)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('follows the policy and the field without mounting or probing again', async () => {
    const probe = supportPlatformKey()
    const { context } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    context.scopes.session.data.set('passkeyAllowsUnproven', true)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(true)
    await wrapper.find('[data-id="auth-identifier"]').setValue('a')
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    await wrapper.find('[data-id="auth-identifier"]').setValue('')
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(true)
    context.scopes.session.data.set('passkeyAllowsUnproven', false)
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    expect(probe).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('keeps the entry absent when the browser probe rejects', async () => {
    supportPlatformKey().mockRejectedValue(new Error('unavailable'))
    const { context } = magicLinkContext()
    context.scopes.session.data.set('authMethods', [
      { key: 'passkey', name: null },
    ])
    context.scopes.session.data.set('passkeyAllowsUnproven', true)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-create-passkey"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('announces registration without claiming an address was confirmed', async () => {
    const { context } = magicLinkContext()
    context.scopes.session.data.set(PENDING_ACK_SLOT, SESSION_ACK_REGISTERED)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)
    expect(wrapper.text()).toContain('You are signed in.')
    expect(wrapper.text()).not.toContain(
      'Your address is confirmed and you are signed in.',
    )
    wrapper.unmount()
  })
})

describe('HilosAuthSurface server refusal copy (HIL-1516)', () => {
  let wrapper: VueWrapper | undefined

  afterEach(() => {
    wrapper?.unmount()
    wrapper = undefined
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
  ])(
    'shows $source copy for $code: $message',
    async ({ source, code, message, expected }) => {
      vi.useFakeTimers()
      const { context } = passwordOnlyContext()
      const original = context.actions.dispatch.bind(context.actions)
      vi.spyOn(context.actions, 'dispatch').mockImplementation(
        (action, payload, options) => {
          if (action !== AUTH_ACTION_LOGIN)
            return original(action, payload, options)

          return {
            requestId: 'refused-login',
            loading: createSignal(false),
            done:
              source === 'reply'
                ? Promise.resolve({
                    reply: {
                      ok: false,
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
      wrapper = mount(HilosAuthSurface, { props: { context } })
      await wrapper
        .get('[data-id="auth-identifier"]')
        .setValue('someone@example.com')
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      await wrapper.get('[data-id="auth-password"]').setValue('wrong password')
      await wrapper.get('form').trigger('submit')
      await flushPromises()

      expect(
        wrapper.get('[data-id="auth-live-assertive"]').element.textContent,
      ).toBe(expected)
      if (expected === '') {
        expect(wrapper.find('[data-id="auth-error"]').exists()).toBe(false)
        expect(wrapper.get('[data-id="auth-error-idle"]').classes()).toContain(
          'invisible',
        )
      } else {
        const row = wrapper.get('[data-id="auth-error"]')
        expect(row.get('.text-truncate').element.textContent).toBe(expected)
        expect(row.find('b').exists()).toBe(false)
        expect(
          row.get('[data-id="auth-error-details"]').attributes('aria-label'),
        ).toBe('Show error details')
      }
      expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
      expect(
        wrapper.get('[data-id="auth-submit"]').attributes('disabled'),
      ).toBeUndefined()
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
      const { context, emitProjectSignal } = passwordOnlyContext()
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
      wrapper = mount(HilosAuthSurface, { props: { context } })
      await wrapper.get('[data-id="auth-identifier"]').setValue(identifier)
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      if (kind === 'email') {
        await wrapper.get('[data-id="auth-password"]').setValue('still typing')
      }
      const data = {
        identifier: 'somebody-else@example.com',
        step: 'code',
        intent: 'register',
        code: 'reservation_expired',
        message: '<b>The server moved this registration.</b>',
      }
      emitProjectSignal({ type: AUTH_CONVERGE_SIGNAL, data })
      await flush(wrapper)
      expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
      expect(
        (wrapper.get('[data-id="auth-identifier"]').element as HTMLInputElement)
          .value,
      ).toBe(identifier)
      if (kind === 'email') {
        expect(
          (wrapper.get('[data-id="auth-password"]').element as HTMLInputElement)
            .value,
        ).toBe('still typing')
      }

      emitProjectSignal({
        type: AUTH_CONVERGE_SIGNAL,
        data: { ...data, identifier: normalized },
      })
      await flush(wrapper)
      const notice = wrapper.get('[data-id="auth-notice"]')
      expect(notice.text()).toBe(data.message)
      expect(notice.find('b').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)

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
      await flush(wrapper)
      expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    },
  )

  it.each(['mount', 'handshake'])(
    'shows the pending step sentence on $0',
    async (arrival) => {
      const { context } = passwordOnlyContext()
      const step = {
        ...LOST_RACE_STEP,
        message: '<b>This address was claimed while you were away.</b>',
      }
      if (arrival === 'mount')
        context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      wrapper = mount(HilosAuthSurface, { props: { context } })
      if (arrival === 'handshake')
        context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, step)
      await flushPromises()

      const notice = wrapper.get('[data-id="auth-notice"]')
      expect(notice.text()).toBe(step.message)
      expect(notice.find('b').exists()).toBe(false)
      expect(wrapper.get('[data-id="auth-live-polite"]').text()).toContain(
        step.message,
      )
      expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    },
  )

  it('leaves a window on another address where it stands, password and all, even if the step carries words', async () => {
    vi.useFakeTimers()
    const { context } = passwordOnlyContext()
    wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await wrapper.get('[data-id="auth-password"]').setValue('still typing')

    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...RESUMED_CODE_STEP,
      identifier: 'other@example.com',
      message: 'An ordinary resume does not announce this.',
    })
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-notice"]').exists()).toBe(false)
    expect(
      (wrapper.get('[data-id="auth-password"]').element as HTMLInputElement)
        .value,
    ).toBe('still typing')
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
      const { context } = passwordOnlyContext()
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
      wrapper = mount(HilosAuthSurface, { props: { context } })
      await wrapper.get('[data-id="auth-identifier"]').setValue(identifier)
      await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
      await flush(wrapper)

      expect(wrapper.get(`[data-id="${row}"]`).text()).toBe(message)
      expect(wrapper.get(`[data-id="${row}"]`).find('b').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
      expect(wrapper.find('[data-id="auth-submit"]').exists()).toBe(false)
      if (status === 'active')
        expect(wrapper.find('[data-id="auth-identifier-hint"]').exists()).toBe(
          false,
        )
    },
  )

  it('uses the empty consent reply sentence in the existing unpublished slot', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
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
    wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const unpublished = wrapper.get('[data-id="legal-consent-unpublished"]')
    expect(unpublished.text()).toBe(unpublishedMessage)
    expect(unpublished.find('b').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-consent-accept"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-error"]').exists()).toBe(false)
    expect(
      wrapper.get('[data-id="auth-submit"]').attributes('disabled'),
    ).toBeDefined()
    expect(
      wrapper.get('[data-id="auth-restart"]').attributes('disabled'),
    ).toBeUndefined()
  })
})

describe('HilosAuthSurface loads real consent (HIL-499)', () => {
  afterEach(() => vi.useRealTimers())

  it('keeps the checkbox absent until its text arrives and retries a failed read', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const original = context.actions.dispatch.bind(context.actions)
    let rejectRead!: (reason: Error) => void
    let resolveRead!: (value: {
      reply: ReturnType<typeof consentTerms>
    }) => void
    const read = vi
      .fn()
      .mockReturnValueOnce({
        done: new Promise((_resolve, reject) => {
          rejectRead = reject
        }),
      })
      .mockImplementationOnce(() => ({
        done: new Promise((resolve) => {
          resolveRead = resolve
        }),
      }))
    context.actions.dispatch = ((
      action: string,
      payload: Record<string, unknown>,
      options: unknown,
    ) =>
      action === AUTH_ACTION_LEGAL_CONSENT
        ? read()
        : original(
            action,
            payload,
            options as never,
          )) as typeof context.actions.dispatch
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await wrapper.get('form').trigger('submit')
    await flush(wrapper)
    expect(wrapper.get('[data-id="auth-consent-identifier"]').text()).toBe(
      'newcomer@example.com',
    )
    expect(wrapper.find('[data-id="legal-consent-loading"]').exists()).toBe(
      true,
    )
    expect(wrapper.find('[data-id="auth-consent-accept"]').exists()).toBe(false)
    expect(
      wrapper.get('[data-id="auth-submit"]').attributes('disabled'),
    ).toBeDefined()
    rejectRead(new Error('Read failed'))
    await flush(wrapper)
    expect(wrapper.get('[data-id="auth-error"]').text()).toContain(
      'The terms could not be loaded.',
    )
    expect(wrapper.get('[data-id="auth-submit"]').text()).toContain('Try again')
    expect(
      wrapper.get('[data-id="auth-restart"]').attributes('disabled'),
    ).toBeUndefined()
    await wrapper.get('form').trigger('submit')
    resolveRead({ reply: consentTerms() })
    await flush(wrapper)
    expect(wrapper.find('[data-id="legal-consent-loading"]').exists()).toBe(
      false,
    )
    const input = wrapper.get('[data-id="auth-consent-accept"]')
    expect((input.element as HTMLInputElement).checked).toBe(false)
    await input.setValue(true)
    expect(
      wrapper.get('[data-id="auth-submit"]').attributes('disabled'),
    ).toBeUndefined()
    wrapper.unmount()
  })

  it('renders the project-selected line below the button without a checkbox', async () => {
    vi.useFakeTimers()
    const context = registrableIdentifierContext()
    const original = context.actions.dispatch.bind(context.actions)
    context.actions.dispatch = ((
      action: string,
      payload: Record<string, unknown>,
      options: unknown,
    ) =>
      action === AUTH_ACTION_LEGAL_CONSENT
        ? { done: Promise.resolve({ reply: consentTerms('terms-v1', 'line') }) }
        : original(
            action,
            payload,
            options as never,
          )) as typeof context.actions.dispatch
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper
      .get('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await wrapper.get('form').trigger('submit')
    await flush(wrapper)
    expect(wrapper.find('[data-id="auth-consent-accept"]').exists()).toBe(false)
    expect(wrapper.get('[data-id="auth-consent-line"]').text()).toContain(
      'By creating an account you accept the',
    )
    expect(
      wrapper.get('[data-id="auth-submit"]').attributes('disabled'),
    ).toBeUndefined()
    wrapper.unmount()
  })

  it('renders red cancel button on proven_identifier and cancelling dispatches hilos_cancel_registration and returns to address', async () => {
    vi.useFakeTimers()
    const dispatched: Dispatched = []
    const wrapper = mount(HilosAuthSurface, {
      props: { context: onReturnContext('proven', dispatched) },
    })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.get('form').trigger('submit')
    await flush(wrapper)
    await wrapper.get('[data-id="auth-restart"]').trigger('click')
    await flush(wrapper)

    const resume = wrapper.find('[data-id="auth-resume-password"]')
    expect(resume.exists()).toBe(true)
    expect(resume.attributes('disabled')).toBeUndefined()

    const cancel = wrapper.find('[data-id="auth-cancel-registration"]')
    expect(cancel.exists()).toBe(true)
    expect(cancel.attributes('type')).toBe('button')
    expect(cancel.text()).toBe('Cancel registration')
    expect(cancel.classes()).toContain('text-danger')
    expect(cancel.attributes('disabled')).toBeUndefined()

    await cancel.trigger('click')
    await flush(wrapper)
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    expect(
      dispatched.filter((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION),
    ).toHaveLength(1)
    expect(
      dispatched.find((c) => c.action === AUTH_ACTION_CANCEL_REGISTRATION)
        ?.payload,
    ).toEqual({})

    expect(wrapper.find('[data-id="auth-identifier"]').exists()).toBe(true)
    expect(wrapper.find('[data-id="auth-cancel-registration"]').exists()).toBe(
      false,
    )
    expect(wrapper.text()).toContain('Create your account')
    wrapper.unmount()
  })

  it('disables cancel button on proven_identifier when detection is outdated', async () => {
    vi.useFakeTimers()
    const wrapper = mount(HilosAuthSurface, {
      props: { context: onReturnContext('proven') },
    })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.get('form').trigger('submit')
    await flush(wrapper)
    await wrapper.get('[data-id="auth-restart"]').trigger('click')
    await flush(wrapper)

    const cancel = wrapper.find('[data-id="auth-cancel-registration"]')
    expect(cancel.exists()).toBe(true)
    expect(cancel.attributes('disabled')).toBeUndefined()

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.co')
    await flush(wrapper)
    expect(cancel.attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('offers the code a returning browser already holds, and goes back to it sending nothing', async () => {
    vi.useFakeTimers()
    const dispatched: Dispatched = []
    const wrapper = mount(HilosAuthSurface, {
      props: { context: onReturnContext('pending', dispatched) },
    })

    // A free registrable address goes to the terms screen, and the plain return
    // to the field asks the lookup again — which now hears that this browser
    // holds a code for the address, so the field offers that code rather than a
    // second registration (HIL-651).
    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('newcomer@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.get('form').trigger('submit')
    await flush(wrapper)
    await wrapper.get('[data-id="auth-restart"]').trigger('click')
    await flush(wrapper)

    expect(wrapper.get('[data-id="auth-heading"]').text()).toBe(
      'You already have a code',
    )
    expect(
      (wrapper.get('[data-id="auth-identifier"]').element as HTMLInputElement)
        .value,
    ).toBe('newcomer@example.com')
    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
    const resume = wrapper.get('[data-id="auth-resume-code"]')
    expect(resume.text()).toBe('Enter the code')
    expect(resume.attributes('disabled')).toBeUndefined()

    // The way back is purely local: the code is already on its way, so nothing
    // is sent and no second letter is ordered.
    const sent = dispatched.length
    await resume.trigger('click')
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-code"]').exists()).toBe(true)
    expect(wrapper.get('[data-id="auth-heading"]').text()).toBe(
      'Confirm your email',
    )
    expect(dispatched).toHaveLength(sent)
    wrapper.unmount()
  })

  it('toggles password visibility for sign-in, registration, and recovery without form submit or dispatch', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = passwordOnlyContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })

    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)

    const pwInput = wrapper.find('[data-id="auth-password"]')
    expect(pwInput.exists()).toBe(true)
    expect(pwInput.attributes('type')).toBe('password')
    expect(pwInput.attributes('autocomplete')).toBe('current-password')

    const pwToggle = wrapper.find('[data-id="auth-password-toggle"]')
    expect(pwToggle.exists()).toBe(true)
    expect(pwToggle.attributes('type')).toBe('button')
    expect(pwToggle.attributes('aria-label')).toBe('Show password')
    expect(pwToggle.attributes('title')).toBe('Show password')
    expect(pwToggle.attributes('aria-controls')).toBe('auth-password')
    expect(pwToggle.attributes('aria-pressed')).toBeUndefined()
    expect(pwToggle.find('.bi-eye').exists()).toBe(true)

    await pwInput.setValue('secret-pass-1')
    await flush(wrapper)

    const dispatchCountBeforeToggle = dispatched.length

    await pwToggle.trigger('click')
    await flush(wrapper)

    expect(pwInput.attributes('type')).toBe('text')
    expect((pwInput.element as HTMLInputElement).value).toBe('secret-pass-1')
    expect(pwInput.attributes('autocomplete')).toBe('current-password')
    expect(pwToggle.attributes('aria-label')).toBe('Hide password')
    expect(pwToggle.attributes('title')).toBe('Hide password')
    expect(pwToggle.find('.bi-eye-slash').exists()).toBe(true)
    expect(dispatched.length).toBe(dispatchCountBeforeToggle)

    await pwInput.setValue('secret-pass-2')
    await flush(wrapper)
    expect(pwInput.attributes('type')).toBe('text')
    expect((pwInput.element as HTMLInputElement).value).toBe('secret-pass-2')

    await pwToggle.trigger('click')
    await flush(wrapper)
    expect(pwInput.attributes('type')).toBe('password')
    expect(pwToggle.attributes('aria-label')).toBe('Show password')
    expect(pwToggle.find('.bi-eye').exists()).toBe(true)
    wrapper.unmount()
  })

  it('resets password visibility across context changes (address, step, intent)', async () => {
    vi.useFakeTimers()
    const { context } = magicLinkContext()
    context.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'register',
    })
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    const newPwInput = wrapper.find('[data-id="auth-new-password"]')
    const newPwToggle = wrapper.find('[data-id="auth-new-password-toggle"]')
    expect(newPwInput.exists()).toBe(true)
    expect(newPwToggle.exists()).toBe(true)
    expect(newPwInput.attributes('type')).toBe('password')
    expect(newPwInput.attributes('autocomplete')).toBe('new-password')

    await newPwToggle.trigger('click')
    await flush(wrapper)
    expect(newPwInput.attributes('type')).toBe('text')

    wrapper.unmount()

    const recoveryContext = magicLinkContext().context
    recoveryContext.scopes.session.data.set(PENDING_AUTH_STEP_SLOT, {
      ...PROVED_REGISTRATION_STEP,
      intent: 'recovery',
    })
    const recWrapper = mount(HilosAuthSurface, {
      props: { context: recoveryContext },
    })
    await flush(recWrapper)

    const recPwInput = recWrapper.find('[data-id="auth-new-password"]')
    const recPwToggle = recWrapper.find('[data-id="auth-new-password-toggle"]')
    expect(recPwInput.exists()).toBe(true)
    expect(recPwToggle.exists()).toBe(true)
    expect(recPwInput.attributes('type')).toBe('password')
    expect(recPwToggle.attributes('aria-label')).toBe('Show password')

    await recPwToggle.trigger('click')
    await flush(recWrapper)
    expect(recPwInput.attributes('type')).toBe('text')
    expect(recPwToggle.attributes('aria-label')).toBe('Hide password')
    recWrapper.unmount()
  })

  it('omits toggle buttons when password fields are absent from DOM', async () => {
    vi.useFakeTimers()
    const { context } = heldIdentifierContext()
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await flush(wrapper)

    expect(wrapper.find('[data-id="auth-password"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-password-toggle"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="auth-new-password"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="auth-new-password-toggle"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="auth-cancel-registration"]').exists()).toBe(
      false,
    )
    wrapper.unmount()
  })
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
describe('HilosAuthSurface locks a pressed button at once and the others by its flight (HIL-1766)', () => {
  afterEach(() => vi.useRealTimers())

  it('keeps a pressed Sign in live-looking until its spinner while the link icon beside it goes off at once', async () => {
    vi.useFakeTimers()
    const { context } = magicLinkContext()
    const dispatch = vi.spyOn(context.actions, 'dispatch')
    const sentActions = (): string[] =>
      dispatch.mock.calls.map(([action]) => action)
    // Attached, so a click on the submit button submits its form, as in a page.
    const wrapper = mount(HilosAuthSurface, {
      props: { context },
      attachTo: document.body,
    })
    await wrapper
      .find('[data-id="auth-identifier"]')
      .setValue('someone@example.com')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    await wrapper.find('[data-id="auth-password"]').setValue('correct horse')

    let refuse!: (error: ActionError) => void
    dispatch.mockReturnValueOnce({
      requestId: 'login',
      loading: createSignal(false),
      done: new Promise((_resolve, reject) => {
        refuse = reject
      }),
    } as unknown as ActionHandle)
    const submit = wrapper.get('[data-id="auth-submit"]')
    const link = wrapper.get('[data-id="auth-icon-magic-link"]')
    const spinner = (): boolean =>
      submit.find('[data-id="loading-button-spinner"]').exists()
    expect(link.attributes('disabled')).toBeUndefined()

    await submit.trigger('click')
    await flush(wrapper)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])
    // The pressed button is locked at once and keeps its look; the icon beside
    // it is off natively from the same moment, by a flight that is not its own.
    expect(submit.attributes('aria-busy')).toBe('true')
    expect(submit.attributes('aria-disabled')).toBe('true')
    expect(submit.attributes('disabled')).toBeUndefined()
    expect(submit.classes()).not.toContain('disabled')
    expect(link.attributes('disabled')).toBeDefined()
    expect(link.attributes('aria-busy')).toBeUndefined()

    await submit.trigger('click')
    await wrapper.find('form').trigger('submit')
    ;(link.element as HTMLButtonElement).click()
    await flush(wrapper)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    await flush(wrapper)
    expect(spinner()).toBe(false)
    expect(submit.classes()).not.toContain('disabled')
    await vi.advanceTimersByTimeAsync(1)
    await flush(wrapper)
    expect(spinner()).toBe(true)
    expect(submit.classes()).toContain('disabled')
    expect(submit.attributes('disabled')).toBeUndefined()

    await submit.trigger('click')
    await wrapper.find('form').trigger('submit')
    await flush(wrapper)
    expect(sentActions()).toEqual([
      AUTH_ACTION_DETECT_IDENTIFIER,
      AUTH_ACTION_LOGIN,
    ])

    refuse(new ActionError(AUTH_ACTION_LOGIN, 'fail', 'Incorrect password'))
    await flushPromises()
    await flush(wrapper)
    expect(wrapper.text()).toContain('Incorrect password')
    expect(submit.attributes('aria-busy')).toBeUndefined()
    expect(submit.attributes('aria-disabled')).toBeUndefined()
    expect(spinner()).toBe(false)
    expect(link.attributes('disabled')).toBeUndefined()
    wrapper.unmount()
  })

  it('keeps a channel that cannot reach the number off while the send beside it stays live', async () => {
    vi.useFakeTimers()
    const { context, dispatched } = unreachableTelegramContext()
    const sentActions = (): string[] => dispatched.map((call) => call.action)
    const wrapper = mount(HilosAuthSurface, { props: { context } })
    await wrapper.find('[data-id="auth-identifier"]').setValue('+15551234567')
    await vi.advanceTimersByTimeAsync(DEFAULT_DETECT_DEBOUNCE_MS + 1)
    await flush(wrapper)
    expect(
      wrapper.get('[data-id="auth-channel-telegram"]').attributes('disabled'),
    ).toBeUndefined()

    await wrapper.get('[data-id="auth-channel-telegram"]').trigger('click')
    await flushPromises()
    await flush(wrapper)
    expect(
      sentActions().filter(
        (action) => action === AUTH_ACTION_REQUEST_PHONE_CODE,
      ),
    ).toHaveLength(1)
    expect(
      dispatched.find((call) => call.action === AUTH_ACTION_REQUEST_PHONE_CODE)
        ?.payload,
    ).toMatchObject({ channel: 'telegram' })

    // Back on the number with nothing in flight: the channel it was sent over
    // stays off for the reason the server gave, the main send stays live.
    const telegram = wrapper.get('[data-id="auth-channel-telegram"]')
    const sms = wrapper.get('[data-id="auth-channel-sms"]')
    expect(wrapper.text()).toContain('Telegram cannot reach this number')
    expect(telegram.attributes('disabled')).toBeDefined()
    expect(telegram.attributes('aria-busy')).toBeUndefined()
    expect(sms.attributes('disabled')).toBeUndefined()
    expect(sms.attributes('aria-disabled')).toBeUndefined()

    ;(telegram.element as HTMLButtonElement).click()
    await flushPromises()
    await flush(wrapper)
    expect(
      sentActions().filter(
        (action) => action === AUTH_ACTION_REQUEST_PHONE_CODE,
      ),
    ).toHaveLength(1)
    wrapper.unmount()
  })
})
