// @vitest-environment happy-dom
// Covers the OAuth trip machine (HIL-633): the window opened in the click, the
// authorize URL substituted into it, the courier message that brings the provider's
// return home, and the five ways a trip ends. The environment is a DOM one because
// the machine IS browser code — a window, a message listener, a poll — even though
// it lives in the framework-agnostic core; `window.open` is stubbed rather than
// exercised, so what is tested is the machine's reaction to a window, not the
// emulator's idea of one. The trip id deciding whose authorize URL the window
// follows came later (HIL-707), and the closed window that waits for a return it
// posted before closing later still (HIL-926).
import { afterEach, describe, expect, it, vi } from 'vitest'
import { deferred, Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireContractProof,
} from '../wireContract/wireContract.js'
import { type ZodType } from 'zod'
import {
  finishSessionPreparation,
  holdForSessionPreparation,
  type HilosConnection,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { DEFAULT_RECONNECT_OPTIONS } from '../../src/connection/backoff.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
} from '../../src/connection/actionLifecycle.js'
import {
  AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH,
  AUTH_ACTION_LINK_OAUTH_START,
  AUTH_ACTION_OAUTH_CALLBACK,
  AUTH_ACTION_OAUTH_CREATE_ACCOUNT,
  AUTH_ACTION_OAUTH_RESUME,
  AUTH_ACTION_OAUTH_START,
} from '../../src/auth/authProtocol.js'
import { AUTH_OAUTH_CALLBACK_PATH } from '../../src/auth/authRoutes.js'
import { createAuthActions } from '../../src/auth/authActions.js'
import {
  createHilosAuthContext,
  type HilosAuthContext,
} from '../../src/auth/authContext.js'
import {
  type AuthFlowForm,
  type AuthFlowState,
  type AuthFlowSubmitOutcome,
} from '../../src/auth/authFlow.js'
import {
  createOAuthLogin,
  dropOAuthAccount,
  oauthLinkWait,
  OAUTH_POPUP_BLOCKED_MESSAGE,
  OAUTH_RETURN_MESSAGE_TYPE,
  OAUTH_WINDOW_FEATURES,
  OAUTH_WINDOW_POLL_MS,
  oauthReturnTargetReplySchema,
  type HilosOAuthLogin,
  type OAuthReturnMessage,
  type OAuthTripOutcome,
} from '../../src/auth/oauthLogin.js'
import {
  AUTH_ACTION_OAUTH_RETURN_TARGET,
  createHilosProfileAddSignInFlow,
  HILOS_STEP_UP_START_ACTION,
  hilosToasts,
  relayOAuthReturn,
} from '../../src/base/index.js'
import { turnThePage } from '../routing/turnThePage.js'
import {
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_REASON_LINK_DUPLICATE,
  OAUTH_REASON_LINK_FAILED,
  OAUTH_REASON_ACCOUNT_BLOCKED,
  OAUTH_REASON_CONSENT_REQUIRED,
  OAUTH_REASON_LINK_OK,
  OAUTH_REASON_REAUTH_REQUIRED,
  OAUTH_RESULT_SIGNAL,
  oauthResultSignalSchema,
} from '../../src/auth/oauthSignals.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../../src/protocol/constants.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { createSignal } from '../../src/state/signal.js'
import { bindPageReady } from '../../src/subscription/pageReadyGate.js'
import {
  hilosThemePick,
  setHilosThemePick,
} from '../../src/theme/themeState.js'

/** The provider the fixture's trips are for. */
const GITHUB = 'oauth:github'

/** A second provider, so a start over a live trip can name a different one. */
const GOOGLE = 'oauth:google'

const AUTHORIZE_ENDPOINT = 'https://github.test/login/oauth/authorize'
const ISSUED_STATE = 'attempt-one.signature-one'
const NEXT_ISSUED_STATE = 'attempt-two.signature-two'
const READY = { type: 'hilos.oauth.ready' }
const ACCEPT = 'hilos.oauth.accept'
const DELIVERY_ERROR = {
  kind: 'error',
  message:
    'Sign-in was not completed. Return to the site where you started and try again.',
}

/** Where the machine stashes the provider for the cold path to read back. */
const PROVIDER_STORAGE_KEY = 'hilos.oauth.provider'

/** A stand-in for the browser window a trip opens, recording what was done to it. */
interface ProviderWindow {
  closed: boolean
  close(): void
  postMessage: ReturnType<
    typeof vi.fn<
      (message: unknown, origin: string, ports?: MessagePort[]) => void
    >
  >
  location: { replace(url: string): void }
  /** Every URL the machine put into the window, in order. */
  visited: string[]
}

/**
 * Build the window `window.open` is stubbed to hand back.
 *
 * @returns The recording window double.
 */
function providerWindow(): ProviderWindow {
  const win: ProviderWindow = {
    closed: false,
    close: () => {
      win.closed = true
    },
    postMessage: vi.fn(),
    location: {
      replace: (url: string) => {
        win.visited.push(url)
      },
    },
    visited: [],
  }

  return win
}

/** One test's world: the bound client, the wire doubles, and what they saw. */
interface TripWorld {
  oauth: HilosOAuthLogin
  context: HilosAuthContext
  /** The window the next start is handed, or null to play a blocked pop-up. */
  opened: ProviderWindow | null
  /**
   * What the provider stash held at the instant the window was opened — the only
   * thing a window inherits, since it is handed a COPY of session storage taken
   * right then. Null until a start opens one.
   */
  stashedAtOpen: string | null
  /** Actions the machine dispatched, in order. */
  dispatched: Array<{ action: string; payload: Record<string, unknown> }>
  /** Outcomes the machine reported, in order. */
  outcomes: OAuthTripOutcome[]
  /** Refuse the start or callback with this message, or null to accept it. */
  refusal: string | null
  /** Drop the callback with its connection instead of accepting it. */
  dropCallback: boolean
  /** What the server answers a presented trip key with (HIL-1044). */
  resumeReply: unknown
  /** The verified return target answered by the caller's server. */
  returnTarget: Promise<unknown>
  /** Hold the next start's answer back, for the test to refuse when it chooses. */
  holdStart: boolean
  /** Refuse a held start, the way a slow backend refusal lands. */
  refuseHeldStart(message: string): void
  /** Deliver a project signal the way the connection would. */
  emit(type: string, data: Record<string, unknown>): void
  /** Move the connection to a state, the way its `state` event reports it. */
  setState(state: string): void
  /** Report the repair of the connection dragging, the way its event does (HIL-831). */
  setDragging(dragging: boolean): void
  /** Count the connection listeners parked by an operation. */
  readinessListeners(): number
  /** Sign the session in, the way the handshake fan-out does. */
  signIn(userId: number): void
  /** Deliver a courier message from a window at an origin. */
  courier(
    message: Record<string, unknown>,
    from?: { source?: unknown; origin?: string; ports?: MessagePort[] },
  ): void
  /** Drop every registration this world made. */
  unbind(): void
}

let active: TripWorld | null = null
const relayStops: Array<() => void> = []

/**
 * Stand up one trip world: a connection that fans signals out, an action
 * lifecycle that records and answers, a session scope to sign in through, and the
 * three boot bindings the machine needs.
 *
 * @returns The world, already bound.
 */
function tripWorld(
  transport?: {
    connection: HilosConnection
    scopes: ScopeManager
    actions?: ActionLifecycle
    receive: (type: string, data: Record<string, unknown>) => void
  },
  ready = true,
): TripWorld {
  const listeners: Array<(signal: ProjectSignal) => void> = []
  const stateListeners: Array<(state: string) => void> = []
  const draggingListeners: Array<(dragging: boolean) => void> = []
  const messageListeners: Array<(event: MessageEvent) => void> = []
  const held: Array<(reason: unknown) => void> = []
  const scopes = transport?.scopes ?? new ScopeManager()
  // The providers' names arrive with the enabled set, the way a handshake puts
  // them in the session scope (HIL-427); the waiting copy reads them there.
  scopes.session.data.set('authMethods', [
    { key: GITHUB, name: 'GitHub' },
    { key: GOOGLE, name: 'Google' },
  ])

  const connection =
    transport?.connection ??
    ({
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'reconnectDragging') {
          const onDragging = listener as unknown as (dragging: boolean) => void
          draggingListeners.push(onDragging)

          return () => {
            const at = draggingListeners.indexOf(onDragging)
            if (at >= 0) {
              draggingListeners.splice(at, 1)
            }
          }
        }
        if (event === 'state') {
          const onState = listener as unknown as (state: string) => void
          stateListeners.push(onState)

          return () => {
            const at = stateListeners.indexOf(onState)
            if (at >= 0) {
              stateListeners.splice(at, 1)
            }
          }
        }
        const typed = listener as unknown as (signal: ProjectSignal) => void
        if (event !== 'projectSignal') {
          return () => undefined
        }
        listeners.push(typed)

        return () => {
          const at = listeners.indexOf(typed)
          if (at >= 0) {
            listeners.splice(at, 1)
          }
        }
      },
    } as unknown as HilosConnection)

  const actions = {
    dispatch: (
      action: string,
      payload: Record<string, unknown>,
      options?: { replySchema?: ZodType },
    ) => {
      world.dispatched.push({ action, payload })
      if (transport?.actions)
        return transport.actions.dispatch(action, payload, options)
      if (
        action === 'hilos_oauth_resume' ||
        action === AUTH_ACTION_OAUTH_RETURN_TARGET
      ) {
        const reply =
          action === AUTH_ACTION_OAUTH_RETURN_TARGET
            ? world.returnTarget
            : Promise.resolve(world.resumeReply)
        return {
          requestId: `req-${world.dispatched.length}`,
          sent: true,
          loading: createSignal(false),
          done: reply.then((value) => {
            const parsed = options?.replySchema?.safeParse(value)
            if (!parsed?.success) {
              throw new ActionError(action, 'invalid-reply', 'Malformed reply')
            }

            return { reply: parsed.data }
          }),
        } as unknown as ActionHandle
      }
      if (action === 'hilos_oauth_callback' && world.dropCallback) {
        return {
          requestId: `req-${world.dispatched.length}`,
          sent: true,
          loading: createSignal(false),
          done: Promise.reject(
            new ActionError(action, 'disconnected', 'Not connected.'),
          ),
        } as unknown as ActionHandle
      }
      const refusal = world.refusal
      const done = world.holdStart
        ? new Promise((_resolve, reject) => {
            held.push(reject)
          })
        : refusal === null
          ? Promise.resolve(
              action === HILOS_STEP_UP_START_ACTION
                ? {
                    reply: { required: false, purpose: 'add a way to sign in' },
                  }
                : {},
            )
          : Promise.reject(new ActionError(action, 'fail', refusal))

      return {
        requestId: `req-${world.dispatched.length}`,
        sent: true,
        loading: createSignal(false),
        done,
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  const context = createHilosAuthContext({
    connection,
    scopes,
    actions,
    channels: [],
  })

  // The message listener the machine registers goes through the real window, so
  // capture it here rather than fighting the emulator's MessageEvent shape.
  const realAdd = window.addEventListener.bind(window)
  const realRemove = window.removeEventListener.bind(window)
  vi.spyOn(window, 'addEventListener').mockImplementation(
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
  vi.spyOn(window, 'removeEventListener').mockImplementation(
    (type: string, listener: unknown, options?: unknown): void => {
      if (type === 'message') {
        const at = messageListeners.indexOf(
          listener as (event: MessageEvent) => void,
        )
        if (at >= 0) {
          messageListeners.splice(at, 1)
        }

        return
      }
      realRemove(
        type as keyof WindowEventMap,
        listener as EventListener,
        options as boolean,
      )
    },
  )
  vi.spyOn(window, 'open').mockImplementation(() => {
    world.stashedAtOpen = sessionStorage.getItem(PROVIDER_STORAGE_KEY)

    return world.opened as unknown as Window | null
  })
  // What the machine posts to ITSELF — the notice of a closed provider window —
  // goes the way a posted message goes: as a task of its own, to the listener
  // caught above, from this very window.
  vi.spyOn(window, 'postMessage').mockImplementation(
    (message: unknown): void => {
      setTimeout(() => {
        world.courier(message as Record<string, unknown>, { source: window })
      }, 0)
    },
  )

  const oauth = createOAuthLogin(context)
  const stopTrip = oauth.bindOAuthTrip()
  const stopReady = bindPageReady(connection)
  const stopOutcomes = oauth.subscribeOAuthOutcome((outcome) => {
    world.outcomes.push(outcome)
  })

  const world: TripWorld = {
    oauth,
    context,
    opened: providerWindow(),
    stashedAtOpen: null,
    dispatched: [],
    outcomes: [],
    refusal: null,
    dropCallback: false,
    resumeReply: { known: true, message: null },
    returnTarget: Promise.resolve(returnTarget(true)),
    holdStart: false,
    refuseHeldStart(message) {
      held.shift()?.(new Error(message))
    },
    emit(type, data) {
      if (transport) {
        transport.receive(type, data)
        return
      }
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
    setState(state) {
      for (const listener of [...stateListeners]) {
        listener(state)
      }
    },
    setDragging(dragging) {
      for (const listener of [...draggingListeners]) {
        listener(dragging)
      }
    },
    readinessListeners() {
      return stateListeners.length + draggingListeners.length + listeners.length
    },
    signIn(userId) {
      scopes.session.data.set('currentUser', {
        type: 'user',
        id: String(userId),
      })
    },
    courier(message, from = {}) {
      const event = {
        data: message,
        origin: from.origin ?? window.location.origin,
        source: from.source ?? world.opened,
        ports: from.ports ?? [],
      } as unknown as MessageEvent
      for (const listener of [...messageListeners]) {
        listener(event)
      }
    },
    unbind() {
      stopOutcomes()
      stopTrip()
      stopReady()
    },
  }

  // Latch the page-ready gate the exchange waits on: the main window answered its
  // page long before anybody clicked a provider.
  if (ready) {
    if (!transport) {
      finishSessionPreparation(connection, {
        type: SIGNAL_HANDSHAKE_RESPONSE,
      } as ProjectSignal)
    }
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
  }
  active = world

  return world
}

/**
 * The trip id the machine last put on the wire.
 *
 * Read back from the dispatch rather than written as a literal: the trip counter
 * is module state of `oauthLogin`, so it keeps counting across the tests of this
 * file and no test can know its own number in advance.
 *
 * @param world The world whose last dispatch to read.
 * @returns The trip id that dispatch carried.
 */
function lastTripId(world: TripWorld): string {
  const last = world.dispatched[world.dispatched.length - 1]

  return String(last.payload.tripId)
}

/**
 * Build the provider URL the server issues for a trip.
 *
 * @param state The full issued state.
 * @param redirectUri The configured callback URL.
 * @returns The provider's absolute authorize URL.
 */
function buildAuthorizeUrl(
  state = ISSUED_STATE,
  redirectUri = new URL(AUTH_OAUTH_CALLBACK_PATH, window.location.origin).href,
): string {
  const url = new URL(AUTHORIZE_ENDPOINT)
  url.searchParams.set('redirect_uri', redirectUri)
  url.searchParams.set('state', state)

  return url.href
}

/**
 * Deliver the authorize response to the most recent start.
 *
 * @param world The world that dispatched the start.
 * @param authorizeUrl The issued provider URL.
 * @param provider The provider named in the response.
 */
function emitAuthorize(
  world: TripWorld,
  authorizeUrl = buildAuthorizeUrl(),
  provider = GITHUB,
): void {
  world.emit(OAUTH_AUTHORIZE_SIGNAL, {
    acceptKey: 'accept-1',
    authorizeUrl,
    tripId: lastTripId(world),
    provider,
  })
}

/**
 * Take a trip to the point where the provider window is showing its consent
 * screen: started, accepted, authorize URL delivered.
 *
 * @param world The world to run the trip in.
 * @param intent Whether to start a sign-in or a profile link.
 */
async function reachProvider(
  world: TripWorld,
  intent: 'login' | 'link' = 'login',
): Promise<void> {
  const started =
    intent === 'login'
      ? world.oauth.startOAuthLogin(GITHUB)
      : world.oauth.startOAuthLink(GITHUB)
  await started
  emitAuthorize(world)
}

/**
 * Take a trip all the way to its exchange leg: the provider returned, the courier
 * delivered, the callback dispatched.
 *
 * @param world The world to run the trip in.
 * @param intent Whether to start a sign-in or a profile link.
 */
async function reachExchange(
  world: TripWorld,
  intent: 'login' | 'link' = 'login',
): Promise<void> {
  await reachProvider(world, intent)
  world.courier({
    type: OAUTH_RETURN_MESSAGE_TYPE,
    code: 'code-1',
    state: ISSUED_STATE,
    error: '',
  })
  await Promise.resolve()
  await Promise.resolve()
}

afterEach(() => {
  for (const stop of relayStops.splice(0)) {
    stop()
  }
  active?.oauth.cancelOAuthTrip()
  active?.unbind()
  active = null
  sessionStorage.clear()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  vi.useRealTimers()
  window.history.replaceState(null, '', '/')
})

function returnedCode(state = ISSUED_STATE): OAuthReturnMessage {
  return { type: OAUTH_RETURN_MESSAGE_TYPE, code: 'code-1', state, error: '' }
}

function relayReturn(world: TripWorld, message = returnedCode()): () => void {
  const stop = relayOAuthReturn(world.context, message)
  relayStops.push(stop)

  return stop
}

function returnTarget(sameSession: boolean, validForMs = 10_000) {
  return {
    mode: 'login',
    provider: GITHUB,
    openerOrigin: window.location.origin,
    sameSession,
    validForMs,
  }
}

/** Queue delivery like a message port while keeping task timing under the test clock. */
function courierChannel() {
  function port() {
    return {
      onmessage: null as ((event: { data: unknown }) => void) | null,
      postMessage: vi.fn<(data: unknown) => void>(),
      close: vi.fn(),
    }
  }
  const port1 = port()
  const port2 = port()
  port2.postMessage.mockImplementation((data) => {
    setTimeout(() => port1.onmessage?.({ data }), 0)
  })

  return {
    port1,
    port2,
    transferred: port2 as unknown as MessagePort,
  }
}

describe('the verified OAuth return relay', () => {
  it('passes a verified profile link on a configured route without a page answer', async () => {
    vi.useFakeTimers()
    const world = tripWorld(undefined, false)
    window.history.replaceState(null, '', '/configured/oauth/return')
    const opener = providerWindow()
    vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
    const closeCallback = vi.spyOn(window, 'close').mockImplementation(() => {})
    world.returnTarget = Promise.resolve({
      ...returnTarget(true),
      mode: 'link',
    })
    const message = returnedCode()
    relayReturn(world, message)
    await vi.advanceTimersByTimeAsync(0)
    expect(world.dispatched).toEqual([])
    finishSessionPreparation(world.context.connection, {
      type: SIGNAL_HANDSHAKE_RESPONSE,
    } as ProjectSignal)
    world.emit(SIGNAL_HANDSHAKE_RESPONSE, {})
    await vi.advanceTimersByTimeAsync(0)

    expect(opener.postMessage).toHaveBeenCalledExactlyOnceWith(
      READY,
      window.location.origin,
    )
    const channel = courierChannel()
    world.courier(
      { type: ACCEPT, state: message.state },
      { source: opener, ports: [channel.transferred] },
    )
    expect(channel.port2.postMessage).toHaveBeenCalledExactlyOnceWith(message)
    expect(channel.port2.close).toHaveBeenCalledOnce()
    expect(closeCallback).not.toHaveBeenCalled()
    expect(world.dispatched).toHaveLength(1)
  })

  it.each([false, true])(
    'uses the new prepared session after reconnect (exchange already sent: %s)',
    async (alreadySent) => {
      vi.useFakeTimers()
      const first = new Socket()
      const second = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: vi
          .fn()
          .mockReturnValueOnce(first)
          .mockReturnValueOnce(second),
      })
      const scopes = new ScopeManager()
      const session = { data: { accessLossReason: null } }
      holdForSessionPreparation(connection)
      bindSessionScope(connection, scopes)
      const stopPreparation = connection.on('projectSignal', (signal) => {
        if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) {
          finishSessionPreparation(connection, signal)
        }
      })
      const dispatch = vi.spyOn(actions, 'dispatch')
      const world = tripWorld(
        {
          connection,
          actions,
          scopes,
          receive: (type, data) => first.push(type, data),
        },
        false,
      )
      window.history.replaceState(null, '', '/configured/oauth/return')
      connection.connect()
      const stop = relayReturn(world)
      try {
        first.emit('open')
        first.push(SIGNAL_TYPE_HANDSHAKE, { build: 'test-build' })
        await vi.advanceTimersByTimeAsync(0)
        expect(world.dispatched).toEqual([])
        first.push(SIGNAL_HANDSHAKE_RESPONSE, session)
        await vi.advanceTimersByTimeAsync(0)
        expect(dispatch).toHaveBeenCalledOnce()
        const request = dispatch.mock.results[0].value!
        expect(request.sent).toBe(true)
        first.emit('message', {
          data: JSON.stringify({
            type: SIGNAL_TYPE_ACTION_SUCCESS,
            requestId: request.requestId,
            outcome: 'success',
            data: {
              action: AUTH_ACTION_OAUTH_RETURN_TARGET,
              requestId: request.requestId,
              reply: returnTarget(true),
            },
          }),
        })
        if (alreadySent) {
          await vi.advanceTimersByTimeAsync(0)
          expect(world.dispatched[1]?.action).toBe(AUTH_ACTION_OAUTH_CALLBACK)
          expect(dispatch.mock.results[1].value?.sent).toBe(true)
        }
        first.emit('close')
        await vi.advanceTimersByTimeAsync(DEFAULT_RECONNECT_OPTIONS.baseDelayMs)
        second.emit('open')
        first.push(SIGNAL_HANDSHAKE_RESPONSE, session)
        await vi.advanceTimersByTimeAsync(0)
        const beforeSession = alreadySent ? 2 : 1
        expect(world.dispatched).toHaveLength(beforeSession)

        second.push(SIGNAL_HANDSHAKE_RESPONSE, session)
        await vi.advanceTimersByTimeAsync(0)
        expect(world.dispatched.slice(beforeSession)).toEqual(
          alreadySent
            ? [
                {
                  action: 'hilos_oauth_resume',
                  payload: { tripKey: world.dispatched[1].payload.tripKey },
                },
              ]
            : [
                {
                  action: AUTH_ACTION_OAUTH_CALLBACK,
                  payload: {
                    provider: GITHUB,
                    code: returnedCode().code,
                    state: ISSUED_STATE,
                    tripKey: expect.any(String),
                  },
                },
              ],
        )
        expect(dispatch.mock.results[beforeSession].value?.sent).toBe(true)
        expect(second.send).toHaveBeenCalledExactlyOnceWith(
          expect.stringContaining(
            alreadySent ? 'hilos_oauth_resume' : AUTH_ACTION_OAUTH_CALLBACK,
          ),
        )
        expect(world.outcomes).toEqual([])
        second.push(SIGNAL_HANDSHAKE_RESPONSE, {
          ...session,
          entities: { currentUser: { id: 42 } },
        })
        expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
      } finally {
        stop()
        stopPreparation()
        connection.close()
      }
    },
  )

  it('cancels both a target lookup and a cold exchange parked on readiness', async () => {
    vi.useFakeTimers()
    const world = tripWorld(undefined, false)
    const listeners = world.readinessListeners()
    const stop = relayReturn(world)
    await vi.advanceTimersByTimeAsync(0)
    expect(world.dispatched).toEqual([])
    expect(world.readinessListeners()).toBeGreaterThan(listeners)
    stop()
    expect(world.readinessListeners()).toBe(listeners)

    sessionStorage.setItem(PROVIDER_STORAGE_KEY, GITHUB)
    world.oauth.resumeOAuthReturn('code-1', ISSUED_STATE, '')
    world.oauth.cancelOAuthTrip()
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    await vi.advanceTimersByTimeAsync(0)

    expect(world.dispatched).toEqual([])
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
  })

  it.each([
    { mode: 'login', sameSession: true },
    { mode: 'login', sameSession: false },
    { mode: 'link', sameSession: true },
    { mode: 'link', sameSession: false },
  ])(
    'sends the $mode code through the assigned port at another origin (same session: $sameSession)',
    async ({ mode, sameSession }) => {
      vi.useFakeTimers()
      const world = tripWorld()
      const opener = providerWindow()
      vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
      const opened = world.opened!
      const openerOrigin = window.location.origin
      const redirect = new URL('/sign-in/return', openerOrigin)
      redirect.port = '4000'
      const target = { ...returnTarget(sameSession), mode }
      const channel = courierChannel()
      const createChannel = vi.fn(function () {
        return channel
      })
      vi.stubGlobal('MessageChannel', createChannel)
      const closeCallback = vi
        .spyOn(window, 'close')
        .mockImplementation(() => {})
      const observedPhases: Array<string | undefined> = []
      if (mode === 'link') {
        world.signIn(7)
        await world.oauth.startOAuthLink(GITHUB)
      } else {
        await world.oauth.startOAuthLogin(GITHUB)
      }
      const authorizeUrl = buildAuthorizeUrl(ISSUED_STATE, redirect.href)
      emitAuthorize(world, authorizeUrl)
      emitAuthorize(world, buildAuthorizeUrl(NEXT_ISSUED_STATE))
      expect(opened.visited).toEqual([authorizeUrl])
      world.returnTarget = Promise.resolve(target)

      const location = vi.spyOn(window, 'location', 'get')
      location.mockReturnValue(redirect as unknown as Location)
      const result = returnedCode()
      const stopRelay = relayReturn(world, result)
      vi.spyOn(opened, 'close').mockImplementation(() => {
        observedPhases.push(world.oauth.trip.get()?.phase)
        opened.closed = true
        stopRelay()
      })
      await vi.advanceTimersByTimeAsync(0)
      expect(world.dispatched.at(-1)).toEqual({
        action: AUTH_ACTION_OAUTH_RETURN_TARGET,
        payload: { state: result.state, callbackOrigin: redirect.origin },
      })
      expect(opener.postMessage).toHaveBeenCalledExactlyOnceWith(
        READY,
        openerOrigin,
      )
      expect(world.oauth.trip.get()?.phase).toBe('authorizing')

      location.mockRestore()
      expect(window.location.origin).not.toBe(redirect.origin)
      world.returnTarget = Promise.resolve({ ...target, sameSession: true })
      world.courier(READY, { origin: redirect.origin })
      world.courier(READY, { origin: redirect.origin })
      await vi.advanceTimersByTimeAsync(0)
      expect(world.dispatched.at(-1)).toEqual({
        action: AUTH_ACTION_OAUTH_RETURN_TARGET,
        payload: { state: ISSUED_STATE, callbackOrigin: redirect.origin },
      })
      expect(createChannel).toHaveBeenCalledOnce()
      expect(opened.postMessage).toHaveBeenCalledExactlyOnceWith(
        { type: ACCEPT, state: result.state },
        redirect.origin,
        [channel.port2],
      )
      const [accept] = opened.postMessage.mock.lastCall!
      const fromOpener = {
        source: opener,
        origin: openerOrigin,
        ports: [channel.transferred],
      }
      world.courier(accept as Record<string, unknown>, fromOpener)
      world.courier(accept as Record<string, unknown>, fromOpener)
      expect(channel.port2.postMessage).toHaveBeenCalledExactlyOnceWith(result)
      expect(channel.port2.close).toHaveBeenCalledOnce()
      expect(opened.closed).toBe(false)
      expect(closeCallback).not.toHaveBeenCalled()
      expect(world.outcomes).toEqual([])
      world.dropCallback = mode === 'link' && !sameSession
      opener.closed = true
      await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)

      expect(observedPhases).toEqual(['exchanging'])
      expect(channel.port1.close).toHaveBeenCalledOnce()
      expect(world.dispatched.map(({ action }) => action)).toEqual([
        mode === 'link'
          ? AUTH_ACTION_LINK_OAUTH_START
          : AUTH_ACTION_OAUTH_START,
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        AUTH_ACTION_OAUTH_CALLBACK,
      ])
      expect(world.dispatched.at(-1)?.payload).toMatchObject({
        provider: GITHUB,
        code: result.code,
        state: result.state,
      })
      expect(world.outcomes).toEqual([])
      if (mode === 'link') {
        if (!sameSession) {
          const tripKey = world.dispatched.at(-1)!.payload.tripKey
          expect(tripKey).toMatch(/^[0-9a-f]{32}$/)
          world.setState('reconnecting')
          world.setDragging(true)
          expect(world.oauth.trip.get()?.phase).toBe('exchanging')
          expect(world.outcomes).toEqual([])
          world.setState('connected')
          expect(world.dispatched).toHaveLength(4)
          world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
          await vi.advanceTimersByTimeAsync(target.validForMs)
          expect(world.dispatched.slice(4)).toEqual([
            { action: AUTH_ACTION_OAUTH_RESUME, payload: { tripKey } },
          ])
          expect(world.outcomes).toEqual([])
        }
        world.emit(OAUTH_RESULT_SIGNAL, {
          acceptKey: 'accept-current',
          provider: GITHUB,
          reason: OAUTH_REASON_LINK_OK,
          message: null,
        })
        expect(world.outcomes).toEqual([{ kind: 'linked', message: '' }])
        expect(world.oauth.trip.get()).toBeNull()
        return
      }
      world.signIn(7)
      expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
    },
  )

  it.each([
    {
      outcome: 'fail',
      reason: 'This sign-in method is turned off',
      message: 'This sign-in method is turned off',
      close: false,
    },
    {
      outcome: 'disconnected',
      reason: 'The connection closed.',
      message: 'Could not reach the server. Please try again.',
      close: false,
    },
    {
      outcome: 'fail',
      reason: 'This sign-in method is turned off',
      message: 'This sign-in method is turned off',
      close: true,
    },
  ] as const)(
    'handles $outcome from the original tab’s target request (return window closed: $close)',
    async ({ outcome, reason, message, close }) => {
      vi.useFakeTimers()
      const world = tripWorld()
      await reachProvider(world)
      const reply = deferred<void>()
      world.returnTarget = reply.promise.then(() => {
        throw new ActionError(AUTH_ACTION_OAUTH_RETURN_TARGET, outcome, reason)
      })
      world.courier(READY)
      await vi.advanceTimersByTimeAsync(0)
      expect(world.dispatched.map(({ action }) => action)).toEqual([
        AUTH_ACTION_OAUTH_START,
        AUTH_ACTION_OAUTH_RETURN_TARGET,
      ])

      if (close) {
        world.opened!.close()
      }
      reply.resolve()
      await vi.advanceTimersByTimeAsync(0)
      expect(world.outcomes).toEqual(close ? [] : [{ kind: 'error', message }])
      expect(world.opened!.postMessage).not.toHaveBeenCalled()
      expect(world.dispatched).toHaveLength(2)
    },
  )

  it('shows the server refusal as a toast when a change of person closed the chooser at the provider', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    world.signIn(7)
    const chooser = createHilosProfileAddSignInFlow(
      world.context,
      createSignal([]),
    )
    const channel = courierChannel()
    vi.stubGlobal('MessageChannel', function () {
      return channel
    })
    try {
      await chooser.open()
      await chooser.chooseProvider(GITHUB)
      emitAuthorize(world)
      expect(oauthLinkWait.get()?.provider).toBe(GITHUB)
      expect(chooser.busy.get()).toBe(true)

      world.signIn(8)
      turnThePage('person')
      chooser.close()
      expect(oauthLinkWait.get()).toBeNull()
      expect(world.opened!.closed).toBe(false)
      world.returnTarget = Promise.resolve({
        ...returnTarget(false),
        mode: 'link',
      })
      world.courier(READY)
      await vi.advanceTimersByTimeAsync(0)
      expect(world.opened!.postMessage).toHaveBeenCalledExactlyOnceWith(
        { type: ACCEPT, state: ISSUED_STATE },
        window.location.origin,
        [channel.port2],
      )

      const message = 'OAuth verification failed'
      world.refusal = message
      channel.port2.postMessage(returnedCode())
      await vi.advanceTimersByTimeAsync(0)
      expect(world.opened!.closed).toBe(true)
      expect(world.dispatched.map(({ action }) => action)).toEqual([
        HILOS_STEP_UP_START_ACTION,
        AUTH_ACTION_LINK_OAUTH_START,
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        AUTH_ACTION_OAUTH_CALLBACK,
      ])
      expect(world.outcomes).toEqual([{ kind: 'error', message }])
      expect(chooser.step.get()).toBe('closed')
      expect(hilosToasts.toasts.get()).toMatchObject([
        { severity: 'error', message, repeats: 1 },
      ])
    } finally {
      chooser.dispose()
      hilosToasts.clear()
    }
  })

  it('reports an unreachable server before the original tab can read the target', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    await reachProvider(world)
    world.courier(READY)
    world.setDragging(true)
    await vi.advanceTimersByTimeAsync(0)

    expect(world.dispatched.map(({ action }) => action)).toEqual([
      AUTH_ACTION_OAUTH_START,
    ])
    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
  })

  it('closes the old port on replacement and only accepts the current refusal', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const abandoned = courierChannel()
    const current = courierChannel()
    let channel = abandoned
    vi.stubGlobal('MessageChannel', function () {
      return channel
    })
    await reachProvider(world)
    world.courier(READY)
    await vi.advanceTimersByTimeAsync(0)
    const late = abandoned.port1.onmessage
    abandoned.port2.postMessage({
      ...returnedCode(),
      code: '',
      error: 'access_denied',
    })

    world.opened = providerWindow()
    await world.oauth.startOAuthLogin(GITHUB)
    emitAuthorize(world, buildAuthorizeUrl(NEXT_ISSUED_STATE))
    channel = current
    world.courier(READY)
    await vi.advanceTimersByTimeAsync(0)
    expect(abandoned.port1.close).toHaveBeenCalledOnce()
    late?.({ data: { ...returnedCode(), code: '', error: 'access_denied' } })
    await vi.advanceTimersByTimeAsync(0)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])

    current.port2.postMessage({
      ...returnedCode(NEXT_ISSUED_STATE),
      code: '',
      error: 'access_denied',
    })
    await vi.advanceTimersByTimeAsync(0)
    expect(current.port1.close).toHaveBeenCalledOnce()
    expect(world.opened.closed).toBe(true)
    expect(world.dispatched.map(({ action }) => action)).toEqual([
      AUTH_ACTION_OAUTH_START,
      AUTH_ACTION_OAUTH_RETURN_TARGET,
      AUTH_ACTION_OAUTH_START,
      AUTH_ACTION_OAUTH_RETURN_TARGET,
    ])
    expect(world.outcomes).toEqual([
      { kind: 'canceled', message: '' },
      { kind: 'canceled', message: '' },
    ])
  })

  it.each([
    ['absent', true],
    ['closed while waiting', true],
    ['closed before port send', true],
    ['closed while waiting', false],
  ] as const)(
    'handles an opener %s from the return page (same session: %s)',
    async (when, sameSession) => {
      vi.useFakeTimers()
      const world = tripWorld()
      const opener = providerWindow()
      vi.spyOn(window, 'opener', 'get').mockReturnValue(
        when === 'absent' ? null : opener,
      )
      world.returnTarget = Promise.resolve(returnTarget(sameSession))
      expect(sessionStorage.getItem(PROVIDER_STORAGE_KEY)).toBeNull()
      relayReturn(world)
      await vi.advanceTimersByTimeAsync(0)
      if (when !== 'absent') {
        expect(opener.postMessage).toHaveBeenCalledExactlyOnceWith(
          READY,
          window.location.origin,
        )
        expect(world.dispatched).toHaveLength(1)
        opener.closed = true
        if (when === 'closed before port send') {
          const channel = courierChannel()
          world.courier(
            { type: ACCEPT, state: ISSUED_STATE },
            {
              source: opener,
              ports: [channel.transferred],
            },
          )
          await vi.advanceTimersByTimeAsync(0)
          expect(channel.port2.postMessage).not.toHaveBeenCalled()
          expect(channel.port2.close).toHaveBeenCalledOnce()
        } else {
          await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)
        }
      }

      if (sameSession) {
        expect(world.dispatched.at(-1)).toEqual({
          action: AUTH_ACTION_OAUTH_CALLBACK,
          payload: {
            provider: GITHUB,
            code: 'code-1',
            state: ISSUED_STATE,
            tripKey: expect.any(String),
          },
        })
        expect(world.dispatched).toHaveLength(2)
        world.signIn(7)
        expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
      } else {
        expect(world.dispatched).toHaveLength(1)
        expect(world.outcomes).toEqual([DELIVERY_ERROR])
      }
    },
  )

  it.each([true, false])(
    'handles an opener closing during history replacement (same session: %s)',
    async (sameSession) => {
      vi.useFakeTimers()
      const world = tripWorld()
      const opener = providerWindow()
      const channel = courierChannel()
      vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
      const message = returnedCode()
      const route = `${AUTH_OAUTH_CALLBACK_PATH}?locale=en&utm_source=campaign#return`
      const historyState = { from: '/profile', source: 'campaign' }
      const url = new URL(route, window.location.origin)
      url.searchParams.set('code', message.code)
      url.searchParams.set('state', message.state)
      window.history.replaceState(historyState, '', url)
      const replaceState = window.history.replaceState.bind(window.history)
      vi.spyOn(window.history, 'replaceState').mockImplementationOnce(
        (...args) => {
          replaceState(...args)
          opener.close()
        },
      )
      world.returnTarget = Promise.resolve(returnTarget(sameSession))
      relayReturn(world, message)
      await vi.advanceTimersByTimeAsync(0)
      expect(opener.postMessage).toHaveBeenCalledExactlyOnceWith(
        READY,
        window.location.origin,
      )
      world.courier(
        { type: ACCEPT, state: message.state },
        { source: opener, ports: [channel.transferred] },
      )
      await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)

      expect(window.location.href).toBe(new URL(route, url).href)
      expect(window.history.state).toEqual(historyState)
      expect(channel.port2.postMessage).not.toHaveBeenCalled()
      expect(channel.port2.close).toHaveBeenCalledOnce()
      expect(world.dispatched.map(({ action }) => action)).toEqual(
        sameSession
          ? [AUTH_ACTION_OAUTH_RETURN_TARGET, AUTH_ACTION_OAUTH_CALLBACK]
          : [AUTH_ACTION_OAUTH_RETURN_TARGET],
      )
      if (sameSession) {
        expect(world.dispatched.at(-1)?.payload).toMatchObject({
          provider: GITHUB,
          code: message.code,
          state: message.state,
        })
        expect(world.outcomes).toEqual([])
        world.signIn(7)
        expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
      } else {
        expect(world.outcomes).toEqual([DELIVERY_ERROR])
      }
    },
  )

  it('pauses only for the lifetime remaining after target lookup', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const opener = providerWindow()
    vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
    const reply = deferred<unknown>()
    world.returnTarget = reply.promise
    relayReturn(world)
    await vi.advanceTimersByTimeAsync(400)
    reply.resolve(returnTarget(true, 1000))
    await vi.advanceTimersByTimeAsync(599)
    expect(opener.postMessage).toHaveBeenCalledOnce()
    expect(world.outcomes).toEqual([])
    await vi.advanceTimersByTimeAsync(1)
    expect(world.outcomes).toEqual([DELIVERY_ERROR])
    opener.closed = true
    await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)
    expect(world.dispatched).toHaveLength(1)
  })

  it('ends both waits when the assigned port arrives at the return page after expiry', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const opener = providerWindow()
    const channel = courierChannel()
    vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
    vi.stubGlobal('MessageChannel', function () {
      return channel
    })
    await reachProvider(world)
    const opened = world.opened!
    const timers = vi.getTimerCount()
    const lifetime = 100
    world.returnTarget = Promise.resolve(returnTarget(true, lifetime))
    relayReturn(world)
    await vi.advanceTimersByTimeAsync(0)
    expect(opener.postMessage).toHaveBeenCalledOnce()
    world.courier(READY)
    await vi.advanceTimersByTimeAsync(0)
    const [accept] = opened.postMessage.mock.lastCall!

    // The reply task runs after the deadline, before the timer task gets a turn.
    const clock = vi
      .spyOn(performance, 'now')
      .mockReturnValue(performance.now() + lifetime)
    world.courier(accept as Record<string, unknown>, {
      source: opener,
      ports: [channel.transferred],
    })
    clock.mockRestore()
    await vi.advanceTimersByTimeAsync(lifetime)

    expect(channel.port2.postMessage).not.toHaveBeenCalled()
    expect(channel.port2.close).toHaveBeenCalledOnce()
    expect(channel.port1.close).toHaveBeenCalledOnce()
    expect(channel.port1.onmessage).toBeNull()
    expect(world.oauth.trip.get()).toBeNull()
    expect(opened.closed).toBe(false)
    expect(world.outcomes).toEqual([DELIVERY_ERROR, DELIVERY_ERROR])
    expect(world.dispatched.map(({ action }) => action)).not.toContain(
      AUTH_ACTION_OAUTH_CALLBACK,
    )
    expect(vi.getTimerCount()).toBe(timers)
  })

  it.each(['opener closes', 'return expires'])(
    'reports uncertain queued delivery when the %s',
    async (ending) => {
      vi.useFakeTimers()
      const world = tripWorld()
      const opener = providerWindow()
      const channel = courierChannel()
      // The write is queued, but the receiver never runs its handler.
      channel.port2.postMessage.mockImplementation(() => {})
      vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
      const message = returnedCode()
      const route = `${AUTH_OAUTH_CALLBACK_PATH}?locale=en#return`
      const routerState = { from: '/profile' }
      const url = new URL(route, window.location.origin)
      url.searchParams.set('code', message.code)
      url.searchParams.set('state', message.state)
      window.history.replaceState(routerState, '', url)
      world.returnTarget = Promise.resolve(
        returnTarget(true, OAUTH_WINDOW_POLL_MS * 2),
      )
      relayReturn(world, message)
      await vi.advanceTimersByTimeAsync(0)
      world.courier(
        { type: ACCEPT, state: message.state },
        {
          source: opener,
          ports: [channel.transferred],
        },
      )
      expect(channel.port2.postMessage).toHaveBeenCalledExactlyOnceWith(message)
      expect(channel.port2.close).toHaveBeenCalledOnce()
      expect(world.outcomes).toEqual([])
      if (ending === 'opener closes') {
        opener.closed = true
      }
      await vi.advanceTimersByTimeAsync(
        ending === 'opener closes'
          ? OAUTH_WINDOW_POLL_MS
          : OAUTH_WINDOW_POLL_MS * 2,
      )

      expect(world.outcomes).toEqual([DELIVERY_ERROR])
      expect(window.location.href).toBe(new URL(route, url).href)
      expect(window.history.state).toEqual(routerState)
      opener.closed = true
      const query = new URLSearchParams(window.location.search)
      relayReturn(world, {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: query.get('code') ?? '',
        state: query.get('state') ?? '',
        error: query.get('error') ?? '',
      })
      await vi.advanceTimersByTimeAsync(0)
      expect(world.dispatched.map(({ action }) => action)).toEqual([
        AUTH_ACTION_OAUTH_RETURN_TARGET,
      ])
    },
  )

  it('reports an unreachable server before sending the target request', async () => {
    vi.useFakeTimers()
    const world = tripWorld(undefined, false)
    relayReturn(world)
    world.setDragging(true)
    await vi.advanceTimersByTimeAsync(0)

    expect(world.dispatched).toEqual([])
    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
  })

  it('reports an unreachable server when the target request disconnects', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const disconnect = deferred<void>()
    world.returnTarget = disconnect.promise.then(() => {
      throw new ActionError(
        AUTH_ACTION_OAUTH_RETURN_TARGET,
        'disconnected',
        'The connection closed.',
      )
    })
    relayReturn(world)
    await vi.advanceTimersByTimeAsync(0)
    expect(world.dispatched.map(({ action }) => action)).toEqual([
      AUTH_ACTION_OAUTH_RETURN_TARGET,
    ])

    disconnect.resolve()
    await vi.advanceTimersByTimeAsync(0)
    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
    expect(world.dispatched).toHaveLength(1)
  })

  it('ignores a verified reply after the callback page leaves', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const opener = providerWindow()
    vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
    const reply = deferred<unknown>()
    world.returnTarget = reply.promise
    const stop = relayReturn(world)
    await vi.advanceTimersByTimeAsync(0)
    expect(world.dispatched).toHaveLength(1)
    stop()
    reply.resolve(returnTarget(true))
    await vi.advanceTimersByTimeAsync(0)
    expect(opener.postMessage).not.toHaveBeenCalled()
    expect(world.dispatched).toHaveLength(1)
    expect(world.outcomes).toEqual([])
  })

  it('releases the accept wait when the return page leaves', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    const opener = providerWindow()
    vi.spyOn(window, 'opener', 'get').mockReturnValue(opener)
    world.returnTarget = Promise.resolve(returnTarget(true))
    const stop = relayReturn(world)
    await vi.advanceTimersByTimeAsync(0)
    expect(opener.postMessage).toHaveBeenCalledOnce()

    stop()
    const channel = courierChannel()
    world.courier(
      { type: ACCEPT, state: ISSUED_STATE },
      { source: opener, ports: [channel.transferred] },
    )
    opener.closed = true
    await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)

    expect(channel.port2.postMessage).not.toHaveBeenCalled()
    expect(world.dispatched).toHaveLength(1)
    expect(world.outcomes).toEqual([])
  })

  it.each([
    { code: '', error: '' },
    { code: 'code-1', error: 'access_denied' },
    { code: 'code-1', error: '', state: '' },
  ])(
    'refuses an incomplete or ambiguous return before any request',
    async (fields) => {
      vi.useFakeTimers()
      const world = tripWorld()
      relayReturn(world, { ...returnedCode(), ...fields })
      await vi.advanceTimersByTimeAsync(0)
      expect(world.dispatched).toEqual([])
      expect(world.outcomes).toEqual([
        {
          kind: 'error',
          message: 'This sign-in link is invalid or incomplete.',
        },
      ])
    },
  )
})

describe('the link wait on a page turn', () => {
  it.each(['leave', 'person', 'session'] as const)(
    'hides on a %s turn until the trip ends and takes nothing back',
    async (reason) => {
      const world = tripWorld()
      await reachProvider(world, 'link')
      const provider = world.opened
      expect(oauthLinkWait.get()?.intent).toBe('link')

      turnThePage(reason)

      expect(oauthLinkWait.get()).toBeNull()
      expect(world.oauth.trip.get()?.phase).toBe('authorizing')
      expect(provider?.closed).toBe(false)
      expect(world.outcomes).toEqual([])

      world.oauth.cancelOAuthTrip()
      world.opened = providerWindow()
      await world.oauth.startOAuthLink(GITHUB)
      expect(oauthLinkWait.get()?.provider).toBe(GITHUB)
    },
  )

  it('shows no wait for a sign-in trip', async () => {
    const world = tripWorld()
    await world.oauth.startOAuthLogin(GITHUB)

    expect(world.oauth.trip.get()?.intent).toBe('login')
    expect(oauthLinkWait.get()).toBeNull()
  })

  it.each(['Cancel', 'closing the provider window'])(
    'returns to the chooser quietly after %s before authorization',
    async (ending) => {
      vi.useFakeTimers()
      const world = tripWorld()
      world.signIn(7)
      const chooser = createHilosProfileAddSignInFlow(
        world.context,
        createSignal([]),
      )
      try {
        await chooser.open()
        world.holdStart = true
        const starting = chooser.chooseProvider(GITHUB)
        const firstWindow = world.opened!
        expect(chooser.busy.get()).toBe(true)
        expect(firstWindow.visited).toEqual([])
        if (ending === 'Cancel') {
          world.oauth.cancelOAuthTrip()
          expect(chooser.busy.get()).toBe(false)
          world.holdStart = false
          world.opened = providerWindow()
          await chooser.chooseProvider(GOOGLE)
        } else {
          firstWindow.closed = true
        }

        world.refuseHeldStart('This sign-in method is turned off')
        await starting
        await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)

        expect(firstWindow.closed).toBe(true)
        expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
        expect(chooser.step.get()).toBe('choose')
        expect(chooser.refusal.get()).toBeNull()
        expect(hilosToasts.toasts.get()).toEqual([])
        if (ending === 'Cancel') {
          expect(chooser.busy.get()).toBe(true)
          expect(world.oauth.trip.get()?.provider).toBe(GOOGLE)
          expect(world.opened?.closed).toBe(false)
        } else {
          expect(chooser.busy.get()).toBe(false)
          expect(world.oauth.trip.get()).toBeNull()
        }
      } finally {
        chooser.dispose()
        hilosToasts.clear()
      }
    },
  )
})

describe('the OAuth trip machine', () => {
  it('refuses to start when the browser blocked the window', async () => {
    const world = tripWorld()
    world.opened = null

    await expect(world.oauth.startOAuthLogin(GITHUB)).rejects.toThrow(
      OAUTH_POPUP_BLOCKED_MESSAGE,
    )
    await expect(world.oauth.startOAuthLink(GITHUB)).rejects.toThrow(
      OAUTH_POPUP_BLOCKED_MESSAGE,
    )
    expect(world.oauth.trip.get()).toBeNull()
    expect(world.dispatched).toEqual([])
  })

  it('stashes the provider before opening the window, not after', async () => {
    // The window is handed a COPY of session storage made when it opens, so a
    // stash written afterwards would never reach it — and the cold path, which
    // finishes a return whose starting window is gone, has nothing else to read
    // the provider from. Asserted at the instant of the open for that reason:
    // "it is in storage by the end of the start" would pass either way.
    const world = tripWorld()

    await world.oauth.startOAuthLogin(GITHUB)

    expect(world.stashedAtOpen).toBe(GITHUB)
  })

  it('leaves no stash behind when the browser blocked the window', async () => {
    const world = tripWorld()
    world.opened = null

    await expect(world.oauth.startOAuthLogin(GITHUB)).rejects.toThrow(
      OAUTH_POPUP_BLOCKED_MESSAGE,
    )

    // A trip that never began must not name the provider of a later cold return.
    expect(sessionStorage.getItem(PROVIDER_STORAGE_KEY)).toBeNull()
  })

  it('publishes an authorizing trip and puts the authorize URL in the window', async () => {
    const world = tripWorld()

    await reachProvider(world)

    expect(world.oauth.trip.get()).toEqual({
      phase: 'authorizing',
      provider: GITHUB,
      providerName: 'GitHub',
      intent: 'login',
    })
    expect(world.opened?.visited).toEqual([buildAuthorizeUrl()])
  })

  it.each(['login', 'link'] as const)(
    'keeps the first authorize for %s and completes its direct return',
    async (intent) => {
      const world = tripWorld()
      if (intent === 'link') {
        world.signIn(7)
        await world.oauth.startOAuthLink(GITHUB)
      } else {
        await world.oauth.startOAuthLogin(GITHUB)
      }

      emitAuthorize(world, buildAuthorizeUrl('other-provider-state'), GOOGLE)
      expect(world.opened?.visited).toEqual([])

      emitAuthorize(world)
      emitAuthorize(world, buildAuthorizeUrl('later-state'))
      expect(world.opened?.visited).toEqual([buildAuthorizeUrl()])

      world.courier({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: ISSUED_STATE,
        error: '',
      })
      await Promise.resolve()
      await Promise.resolve()
      expect(world.dispatched).toHaveLength(2)
      expect(world.dispatched[1].action).toBe(AUTH_ACTION_OAUTH_CALLBACK)

      if (intent === 'link') {
        world.emit(OAUTH_RESULT_SIGNAL, {
          acceptKey: 'accept-current',
          provider: GITHUB,
          reason: OAUTH_REASON_LINK_OK,
          message: null,
        })
      } else {
        world.signIn(7)
      }
      expect(world.outcomes).toEqual([
        { kind: intent === 'link' ? 'linked' : 'signed_in', message: '' },
      ])
      expect(world.oauth.trip.get()).toBeNull()
    },
  )

  it.each(
    [
      ['relative provider URL', '/login/oauth/authorize'],
      ['non-HTTP provider URL', buildAuthorizeUrl().replace('https:', 'ftp:')],
      ['missing state', AUTHORIZE_ENDPOINT + '?redirect_uri=https://app.test'],
      ['empty state', buildAuthorizeUrl('')],
      ['repeated state', buildAuthorizeUrl() + '&state=' + ISSUED_STATE],
      ['missing redirect URI', AUTHORIZE_ENDPOINT + '?state=' + ISSUED_STATE],
      ['empty redirect URI', buildAuthorizeUrl(ISSUED_STATE, '')],
      [
        'repeated redirect URI',
        buildAuthorizeUrl() + '&redirect_uri=https://app.test',
      ],
      [
        'relative redirect URI',
        buildAuthorizeUrl(ISSUED_STATE, AUTH_OAUTH_CALLBACK_PATH),
      ],
      [
        'non-HTTP redirect URI',
        buildAuthorizeUrl(ISSUED_STATE, 'ftp://app.test/callback'),
      ],
    ].flatMap(([label, authorizeUrl]) =>
      (['login', 'link'] as const).map(
        (intent) => [intent, label, authorizeUrl] as const,
      ),
    ),
  )(
    'ends %s before navigation for a %s',
    async (intent, _label, authorizeUrl) => {
      const world = tripWorld()
      if (intent === 'link') {
        world.signIn(7)
        await world.oauth.startOAuthLink(GITHUB)
      } else {
        await world.oauth.startOAuthLogin(GITHUB)
      }

      emitAuthorize(world, authorizeUrl)

      expect(world.opened?.visited).toEqual([])
      expect(world.opened?.closed).toBe(true)
      expect(world.oauth.trip.get()).toBeNull()
      expect(sessionStorage.getItem(PROVIDER_STORAGE_KEY)).toBeNull()
      expect(world.outcomes).toEqual([
        { kind: 'error', message: 'OAuth login failed. Please try again.' },
      ])
    },
  )

  it('leaves the live trip alone when the frame names an abandoned one', async () => {
    // The race the trip id exists for: GitHub, cancel, Google. The answer to the
    // first start arrives late, and the window it would steer is the one the
    // person is now waiting at. Without the comparison the second window leaves
    // for the first provider's consent screen.
    const world = tripWorld()
    await world.oauth.startOAuthLogin(GITHUB)
    const abandoned = lastTripId(world)

    world.oauth.cancelOAuthTrip()
    world.opened = providerWindow()
    await world.oauth.startOAuthLogin(GITHUB)
    const live = world.opened

    world.emit(OAUTH_AUTHORIZE_SIGNAL, {
      acceptKey: 'accept-1',
      authorizeUrl: buildAuthorizeUrl(),
      tripId: abandoned,
      provider: GITHUB,
    })

    expect(live?.visited).toEqual([])
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it("names the dropped frame's provider in the log", async () => {
    // The window knows the trip it is running; whose tail just arrived is only
    // in the frame, so the frame is where the log has to read it from.
    const world = tripWorld()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined)

    world.emit(OAUTH_AUTHORIZE_SIGNAL, {
      acceptKey: 'accept-1',
      authorizeUrl: buildAuthorizeUrl(),
      tripId: 'trip-nobody-is-running',
      provider: GITHUB,
    })

    expect(warn).toHaveBeenCalledTimes(1)
    expect(String(warn.mock.calls[0][0])).toContain(GITHUB)
  })

  it('gives both halves a trip id, and a different one per trip', async () => {
    const world = tripWorld()

    await world.oauth.startOAuthLogin(GITHUB)
    const login = lastTripId(world)

    world.oauth.cancelOAuthTrip()
    world.opened = providerWindow()
    await world.oauth.startOAuthLink(GITHUB)
    const link = lastTripId(world)

    expect(window.open).toHaveBeenNthCalledWith(
      2,
      '',
      '_blank',
      OAUTH_WINDOW_FEATURES,
    )
    expect(world.dispatched).toEqual([
      {
        action: AUTH_ACTION_OAUTH_START,
        payload: {
          provider: GITHUB,
          tripId: login,
          openerOrigin: 'http://localhost:3000',
        },
      },
      {
        action: AUTH_ACTION_LINK_OAUTH_START,
        payload: {
          provider: GITHUB,
          tripId: link,
          openerOrigin: 'http://localhost:3000',
        },
      },
    ])
    // Not `not.toBe('')`: an absent field reads back as the string 'undefined',
    // which an emptiness check would let through.
    expect(login).toMatch(/^\d+$/)
    expect(link).not.toBe(login)
  })

  it('closes the window and drops the trip when the start is refused', async () => {
    const world = tripWorld()
    world.refusal = 'Unknown provider.'

    await expect(world.oauth.startOAuthLogin(GITHUB)).rejects.toThrow(
      'Unknown provider.',
    )
    expect(world.opened?.closed).toBe(true)
    expect(world.oauth.trip.get()).toBeNull()
    // A trip that never began reports nothing: the click is still there to answer.
    expect(world.outcomes).toEqual([])
  })

  it('leaves a newer trip alone when an older start is refused late', async () => {
    const world = tripWorld()
    world.holdStart = true
    const abandoned = world.oauth.startOAuthLogin(GITHUB)
    const first = world.opened

    // The person gives up waiting and starts again; the new start closed the
    // previous window and ended that trip, so the second is the one they are now
    // standing in front of.
    world.holdStart = false
    world.opened = providerWindow()
    await world.oauth.startOAuthLogin(GITHUB)
    const second = world.opened

    // Only now does the first start's refusal come back.
    world.refuseHeldStart('Unknown provider.')
    await expect(abandoned).rejects.toThrow('Unknown provider.')

    expect(second?.closed).toBe(false)
    expect(first?.closed).toBe(true)
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it('ends the live trip instead of taking its window', async () => {
    const world = tripWorld()
    await reachProvider(world)
    const first = world.opened

    world.opened = providerWindow()
    const started = world.oauth.startOAuthLogin(GOOGLE)

    expect(window.open).toHaveBeenNthCalledWith(
      1,
      '',
      '_blank',
      OAUTH_WINDOW_FEATURES,
    )
    expect(window.open).toHaveBeenNthCalledWith(
      2,
      '',
      '_blank',
      OAUTH_WINDOW_FEATURES,
    )
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
    expect(first?.closed).toBe(true)
    expect(world.oauth.trip.get()).toEqual({
      phase: 'authorizing',
      provider: GOOGLE,
      providerName: 'Google',
      intent: 'login',
    })
    expect(world.stashedAtOpen).toBe(GOOGLE)
    await started
  })

  it('cancels the trip and closes the window when the person cancels', async () => {
    const world = tripWorld()
    await reachProvider(world)

    world.oauth.cancelOAuthTrip()

    expect(world.opened?.closed).toBe(true)
    expect(world.oauth.trip.get()).toBeNull()
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
  })

  it('cancels the trip when the person closes the window by hand', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    await reachProvider(world)

    const opened = world.opened
    if (opened !== null) {
      opened.closed = true
    }
    await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS)
    // The poll saw the window closed; the verdict is the notice it posted itself,
    // which comes as the next task (HIL-926).
    await vi.advanceTimersToNextTimerAsync()

    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
  })

  it('keeps a return the window posted just before it closed itself (HIL-926)', async () => {
    // The callback page posts the return and closes its window in one task, and a
    // poll that fell due meanwhile is served first: it finds the window closed while
    // the return still waits in the queue. Played here with timers — the poll is the
    // older timer, so it runs first, and the return is queued right behind it.
    vi.useFakeTimers()
    const world = tripWorld()
    await reachProvider(world)

    await vi.advanceTimersByTimeAsync(OAUTH_WINDOW_POLL_MS - 1)
    setTimeout(() => {
      world.courier({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: ISSUED_STATE,
        error: '',
      })
    }, 1)
    const opened = world.opened
    if (opened !== null) {
      opened.closed = true
    }
    await vi.advanceTimersByTimeAsync(1)
    // And the poll's own notice, queued behind the return, finds the trip moved on.
    await vi.advanceTimersToNextTimerAsync()

    expect(world.outcomes).toEqual([])
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
  })

  it('cancels quietly when the provider returns an error', async () => {
    const world = tripWorld()
    await reachProvider(world)

    world.courier({
      type: OAUTH_RETURN_MESSAGE_TYPE,
      code: '',
      state: ISSUED_STATE,
      error: 'access_denied',
    })

    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
    expect(world.dispatched).toHaveLength(1)
  })

  it('leaves direct delivery waiting when the callback has a different origin from the opener', async () => {
    const world = tripWorld()
    await world.oauth.startOAuthLogin(GITHUB)
    const redirect = new URL(AUTH_OAUTH_CALLBACK_PATH, window.location.origin)
    redirect.port = '4000'
    emitAuthorize(world, buildAuthorizeUrl(ISSUED_STATE, redirect.href))

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: ISSUED_STATE,
        error: '',
      },
      { origin: redirect.origin },
    )
    await Promise.resolve()

    expect(world.dispatched).toHaveLength(1)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it.each([
    ['port', 'http://localhost:4000'],
    ['scheme', 'https://localhost:3000'],
  ])(
    'ignores a direct return on the opener origin when the redirect uses another %s',
    async (_label, redirectOrigin) => {
      const world = tripWorld()
      await world.oauth.startOAuthLogin(GITHUB)
      emitAuthorize(
        world,
        buildAuthorizeUrl(
          ISSUED_STATE,
          new URL(AUTH_OAUTH_CALLBACK_PATH, redirectOrigin).href,
        ),
      )

      world.courier({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: '',
        state: ISSUED_STATE,
        error: 'access_denied',
      })

      expect(world.outcomes).toEqual([])
      expect(world.oauth.trip.get()?.phase).toBe('authorizing')
    },
  )

  it('ignores a return from a window that is not the trip window', async () => {
    const world = tripWorld()
    await reachProvider(world)

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: ISSUED_STATE,
        error: '',
      },
      { source: providerWindow() },
    )
    await Promise.resolve()

    expect(world.dispatched).toHaveLength(1)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it('ignores a return from the window the previous trip stood in', async () => {
    const world = tripWorld()
    await reachProvider(world)
    const first = world.opened

    world.opened = providerWindow()
    await world.oauth.startOAuthLogin(GOOGLE)
    emitAuthorize(world, buildAuthorizeUrl(NEXT_ISSUED_STATE), GOOGLE)
    expect(world.opened.visited).toEqual([buildAuthorizeUrl(NEXT_ISSUED_STATE)])

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: ISSUED_STATE,
        error: '',
      },
      { source: first },
    )
    await Promise.resolve()

    expect(world.dispatched).toHaveLength(2)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
  })

  it.each(['login', 'link'] as const)(
    'ignores a late decline after canceling a %s and accepts the current one',
    async (intent) => {
      const world = tripWorld()
      await reachProvider(world, intent)
      const first = world.opened
      if (intent === 'link') world.oauth.cancelOAuthTrip()

      world.opened = providerWindow()
      if (intent === 'link') await world.oauth.startOAuthLink(GITHUB)
      else await world.oauth.startOAuthLogin(GITHUB)
      const currentState = NEXT_ISSUED_STATE
      emitAuthorize(world, buildAuthorizeUrl(currentState))

      world.courier(
        {
          type: OAUTH_RETURN_MESSAGE_TYPE,
          code: '',
          state: ISSUED_STATE,
          error: 'access_denied',
        },
        { source: first },
      )
      expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
      expect(world.opened.closed).toBe(false)

      // The old callback URL is opened in the current window as well. It carries
      // the provider's original refusal and the state issued to the first attempt.
      world.courier({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: '',
        state: ISSUED_STATE,
        error: 'access_denied',
      })
      expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
      expect(world.opened.closed).toBe(false)

      world.courier({
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: '',
        state: currentState,
        error: 'access_denied',
      })
      expect(world.outcomes).toEqual([
        { kind: 'canceled', message: '' },
        { kind: 'canceled', message: '' },
      ])
      expect(world.oauth.trip.get()).toBeNull()
      expect(world.dispatched).toHaveLength(2)
    },
  )

  it('exchanges the return over this window and moves to the exchanging phase', async () => {
    const world = tripWorld()

    await reachExchange(world)

    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    expect(world.dispatched[1]).toEqual({
      action: 'hilos_oauth_callback',
      payload: {
        provider: GITHUB,
        code: 'code-1',
        state: ISSUED_STATE,
        tripKey: expect.stringMatching(/^[0-9a-f]{32}$/),
      },
    })
  })

  it('sends every exchange under a key of its own', async () => {
    const world = tripWorld()
    await reachExchange(world)
    world.oauth.cancelOAuthTrip()

    sessionStorage.setItem(PROVIDER_STORAGE_KEY, GITHUB)
    world.oauth.resumeOAuthReturn('code-2', 'state-2', '')
    await Promise.resolve()
    await Promise.resolve()

    const keys = world.dispatched
      .filter((sent) => sent.action === 'hilos_oauth_callback')
      .map((sent) => sent.payload.tripKey)
    expect(keys).toHaveLength(2)
    expect(keys[0]).not.toBe(keys[1])
  })

  it('presents the key on a new connection once its page has answered (HIL-1044)', async () => {
    const world = tripWorld()
    await reachExchange(world)
    const tripKey = world.dispatched[1].payload.tripKey

    world.setState('reconnecting')
    world.setState('connected')
    expect(world.dispatched).toHaveLength(2)

    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })

    expect(world.dispatched[2]).toEqual({
      action: 'hilos_oauth_resume',
      payload: { tripKey },
    })
    // A known key changes nothing here: the outcome arrives the way it always does.
    await Promise.resolve()
    await Promise.resolve()
    expect(world.outcomes).toEqual([])
    world.signIn(7)
    expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
  })

  it.each([false, true])(
    'waits for a live page answer after reconnect (socket lost during refusal: %s)',
    async (loseRefusal) => {
      function socketDriver() {
        const listeners = new Map<string, (event: { data?: string }) => void>()
        const socket: WebSocketLike = {
          send: () => {},
          close: () => {},
          addEventListener: (name, listener) => listeners.set(name, listener),
        }
        return {
          socket,
          open: () => listeners.get('open')?.({}),
          drop: () => listeners.get('close')?.({}),
          receive: (type: string, data: Record<string, unknown>) =>
            listeners.get('message')?.({
              data: JSON.stringify({ type, data }),
            }),
        }
      }
      vi.useFakeTimers()
      const first = socketDriver()
      const second = socketDriver()
      const third = socketDriver()
      const { connection } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: vi
          .fn()
          .mockReturnValueOnce(first.socket)
          .mockReturnValueOnce(second.socket)
          .mockReturnValueOnce(third.socket),
      })
      const stopEarly = connection.on('projectSignal', (signal) => {
        if (loseRefusal && signal.type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR)
          second.drop()
      })
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes, {
        pageResponseMatchers: new Map([['main', () => true]]),
      })
      pages.subscribe('main')
      connection.connect()
      first.open()
      pages.releaseOnSession()
      const world = tripWorld({ connection, scopes, receive: first.receive })
      const answer = {
        page: 'main',
        payload: {
          windows: {
            products: {
              rows: [],
              sort: [],
              filter: {},
              limit: 20,
              totalCount: 0,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
            },
          },
        },
      }

      try {
        first.receive(SIGNAL_TYPE_PAGE_RESPONSE, answer)
        await reachExchange(world)
        const tripKey = world.dispatched[1].payload.tripKey
        first.drop()
        expect(connection.state).toBe('reconnecting')
        await vi.advanceTimersByTimeAsync(DEFAULT_RECONNECT_OPTIONS.baseDelayMs)
        second.open()
        expect(connection.state).toBe('connected')
        // The same opening keeps its display replay through reconnect. It cannot
        // start a command that needs the replacement socket's own answer.
        const display = vi.fn()
        connection.on('projectSignal', display)()
        expect(display).toHaveBeenCalledOnce()
        expect(world.dispatched).toHaveLength(2)
        first.receive(SIGNAL_TYPE_PAGE_RESPONSE, answer)
        expect(world.dispatched).toHaveLength(2)

        pages.releaseOnSession()
        if (loseRefusal) {
          second.receive(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
            page: 'main',
            httpCode: 404,
            errorCode: 'not_found',
            title: 'Page Not Found',
            message: 'Missing',
          })
          expect(connection.state).toBe('reconnecting')
          expect(world.dispatched).toHaveLength(2)
          await vi.advanceTimersByTimeAsync(
            DEFAULT_RECONNECT_OPTIONS.baseDelayMs,
          )
          third.open()
          pages.releaseOnSession()
          expect(world.dispatched).toHaveLength(2)
        }
        const current = loseRefusal ? third : second
        current.receive(SIGNAL_TYPE_PAGE_RESPONSE, answer)
        current.receive(SIGNAL_TYPE_PAGE_RESPONSE, answer)
        expect(world.dispatched.slice(2)).toEqual([
          { action: 'hilos_oauth_resume', payload: { tripKey } },
        ])
      } finally {
        stopEarly()
        connection.close()
      }
    },
  )

  it('ends the trip when the server does not know the presented key', async () => {
    const world = tripWorld()
    world.resumeReply = {
      known: false,
      message: 'OAuth login failed. Please try again.',
    }
    await reachExchange(world)

    world.setState('reconnecting')
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    await Promise.resolve()
    await Promise.resolve()

    expect(world.outcomes).toEqual([
      { kind: 'error', message: 'OAuth login failed. Please try again.' },
    ])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it('uses the unknown-resume sentence verbatim', async () => {
    const world = tripWorld()
    const message = ' Server resume words.\nKeep whitespace. '
    world.resumeReply = { known: false, message }
    await reachExchange(world)

    world.setState('reconnecting')
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    await Promise.resolve()
    await Promise.resolve()
    await Promise.resolve()

    expect(world.outcomes).toEqual([{ kind: 'error', message }])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it.each([
    undefined,
    { known: false },
    { known: false, message: 42 },
    { known: false, message: false },
    { known: false, message: [] },
    { known: true },
  ])('rejects a malformed resume reply: %j', async (reply) => {
    const world = tripWorld()
    world.resumeReply = reply
    await reachExchange(world)

    world.setState('reconnecting')
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    await Promise.resolve()
    await Promise.resolve()
    await Promise.resolve()

    expect(world.outcomes).toEqual([
      { kind: 'error', message: 'OAuth login failed. Please try again.' },
    ])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it('ignores an unknown-resume reply after the trip has ended', async () => {
    const world = tripWorld()
    world.resumeReply = { known: false, message: 'Late refusal' }
    await reachExchange(world)

    world.setState('reconnecting')
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    world.signIn(7)
    await Promise.resolve()
    await Promise.resolve()
    await Promise.resolve()

    expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
  })

  it('keeps the trip when the callback went down with its connection', async () => {
    const world = tripWorld()
    world.dropCallback = true

    await reachExchange(world)
    await Promise.resolve()

    // Whether the server took it before the drop is what the key finds out.
    expect(world.outcomes).toEqual([])
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
  })

  it('does not present the key on the first connect of a freshly loaded document', async () => {
    const world = tripWorld()
    sessionStorage.setItem(PROVIDER_STORAGE_KEY, GITHUB)
    world.oauth.resumeOAuthReturn('code-cold', 'state-cold', '')

    // The cold path: this connect is the one the callback is about to leave on,
    // not a replacement of it - a key presented now would be answered "unknown".
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })

    expect(
      world.dispatched.filter((sent) => sent.action === 'hilos_oauth_resume'),
    ).toEqual([])
  })

  it('presents nothing once the trip is over', async () => {
    const world = tripWorld()
    await reachExchange(world)
    world.signIn(7)

    world.setState('reconnecting')
    world.setState('connected')
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })

    expect(
      world.dispatched.filter((sent) => sent.action === 'hilos_oauth_resume'),
    ).toEqual([])
  })

  it('has no deadline while the person is at the provider', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    await reachProvider(world)

    await vi.advanceTimersByTimeAsync(60_000)

    expect(world.outcomes).toEqual([])
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it('keeps waiting on an exchange however long the server takes (HIL-1044)', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    await reachExchange(world)

    // A queue behind the pool ceiling is drained by facts, not by a clock.
    await vi.advanceTimersByTimeAsync(60_000)

    expect(world.outcomes).toEqual([])
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
  })

  it('ends the exchange when the connection cannot be brought back', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.setDragging(true)

    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it('ends a link waiting to send its callback when reconnecting drags', async () => {
    const world = tripWorld(undefined, false)
    world.signIn(7)
    await reachProvider(world, 'link')
    world.courier({ ...returnedCode() })
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')

    world.setDragging(true)
    world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
    await Promise.resolve()

    expect(world.dispatched.map(({ action }) => action)).toEqual([
      AUTH_ACTION_LINK_OAUTH_START,
    ])
    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it.each(['connection gives up', 'resume refused'])(
    'ends a sent link after a long reconnect when %s',
    async (ending) => {
      const world = tripWorld()
      world.signIn(7)
      await reachExchange(world, 'link')
      world.setState('reconnecting')
      world.setDragging(true)
      expect(world.outcomes).toEqual([])

      const refusal = 'This sign-in could not be resumed. Please try again.'
      if (ending === 'resume refused') {
        world.resumeReply = { known: false, message: refusal }
        world.setState('connected')
        world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
        await Promise.resolve()
        await Promise.resolve()
      } else {
        world.setState('disconnected')
      }

      expect(world.outcomes).toEqual([
        {
          kind: 'error',
          message:
            ending === 'resume refused'
              ? refusal
              : 'Could not reach the server. Please try again.',
        },
      ])
      expect(world.oauth.trip.get()).toBeNull()
    },
  )

  it('ends the exchange when the connection gave up', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.setState('disconnected')

    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'Could not reach the server. Please try again.',
      },
    ])
  })

  it('ends a sign-in when the session becomes somebody', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.signIn(7)

    expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it('keeps an accepted link through cancellation and a second start until link_ok', async () => {
    const world = tripWorld()
    world.signIn(7)
    const controller = new AbortController()
    await world.oauth.startOAuthLink(GITHUB, controller.signal)
    emitAuthorize(world)
    world.courier({ ...returnedCode() })
    controller.abort()
    world.oauth.cancelOAuthTrip()
    await expect(world.oauth.startOAuthLink(GOOGLE)).rejects.toThrow()
    expect(window.open).toHaveBeenCalledOnce()
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    expect(world.outcomes).toEqual([])
    expect(world.dispatched.map(({ action }) => action)).toEqual([
      AUTH_ACTION_LINK_OAUTH_START,
      AUTH_ACTION_OAUTH_CALLBACK,
    ])

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_OK,
      message: null,
      email: null,
      linkToken: null,
    })

    expect(world.outcomes).toEqual([{ kind: 'linked', message: '' }])
  })

  it('keeps the link exchange when a start acknowledgment is lost after authorization', async () => {
    const world = tripWorld()
    world.signIn(7)
    world.holdStart = true
    const starting = world.oauth.startOAuthLink(GITHUB)
    world.holdStart = false
    emitAuthorize(world)
    world.courier({ ...returnedCode() })
    world.refuseHeldStart('Not connected.')
    await starting
    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    expect(world.dispatched.at(-1)?.action).toBe(AUTH_ACTION_OAUTH_CALLBACK)
    expect(world.outcomes).toEqual([])
  })

  it.each([
    { reason: OAUTH_REASON_REAUTH_REQUIRED, linkToken: 'link-token-1' },
    { reason: OAUTH_REASON_CONSENT_REQUIRED, accountToken: 'account-token-1' },
  ])(
    'keeps a late $reason out of a subsequent link to the same provider',
    async (step) => {
      const world = tripWorld()
      await reachExchange(world)
      world.oauth.cancelOAuthTrip()
      world.signIn(7)
      world.opened = providerWindow()
      await reachExchange(world, 'link')
      world.emit(OAUTH_RESULT_SIGNAL, {
        acceptKey: 'accept-1',
        provider: GITHUB,
        email: 'someone@example.test',
        message: null,
        ...step,
      })
      expect(world.oauth.peekOAuthLink()).toBeNull()
      expect(world.oauth.peekOAuthAccount()).toBeNull()
      expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
      expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    },
  )

  it('preserves a link refusal when the person changes during exchange', async () => {
    const world = tripWorld()
    world.signIn(7)
    await reachExchange(world, 'link')
    world.signIn(8)
    expect(world.outcomes).toEqual([])
    const message = 'Could not link the account. Please try again.'
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_FAILED,
      message,
    })
    expect(world.outcomes).toEqual([{ kind: 'error', message }])
    expect(world.oauth.trip.get()).toBeNull()
  })

  it('does not report a completed link to the person who arrived before its result', async () => {
    const world = tripWorld()
    world.signIn(7)
    await reachExchange(world, 'link')
    world.signIn(8)
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_OK,
      message: null,
    })
    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message:
          'Linking was not completed. Return to your original profile and try again.',
      },
    ])
    expect(world.oauth.trip.get()).toBeNull()
    expect(world.oauth.peekOAuthAccount()).toBeNull()
    expect(world.oauth.peekOAuthLink()).toBeNull()
  })

  it('lets a sign-in into a blocked account go quietly (HIL-289)', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_ACCOUNT_BLOCKED,
      message: null,
      email: null,
      linkToken: null,
    })

    expect(world.outcomes).toEqual([{ kind: 'account_blocked', message: '' }])
  })

  it('names the duplicate a link collides with', async () => {
    const world = tripWorld()
    await reachExchange(world, 'link')

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_DUPLICATE,
      message: 'That account is already linked to another user.',
      email: null,
      linkToken: null,
    })

    expect(world.outcomes).toEqual([
      {
        kind: 'error',
        message: 'That account is already linked to another user.',
      },
    ])
  })

  it.each(['oauth_login_failed', 'oauth_link_duplicate', 'oauth_link_failed'])(
    'passes arbitrary server words on %s, including a reconnect replay',
    async (reason) => {
      const world = tripWorld()
      const message = ` Server words for ${reason}.\nKeep whitespace. `
      await reachExchange(
        world,
        reason === 'oauth_login_failed' ? 'login' : 'link',
      )

      world.setState('reconnecting')
      world.setState('connected')
      world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
      await Promise.resolve()
      await Promise.resolve()
      expect(world.outcomes).toEqual([])
      world.emit(OAUTH_RESULT_SIGNAL, {
        acceptKey: 'accept-new',
        provider: GITHUB,
        reason,
        message,
      })

      expect(world.outcomes).toEqual([{ kind: 'error', message }])
      expect(world.oauth.trip.get()).toBeNull()
    },
  )

  it('lets a second-factor transition go quietly', async () => {
    const world = tripWorld()
    await reachExchange(world)
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: 'second_factor',
      message: null,
    })

    expect(world.outcomes).toEqual([{ kind: 'second_factor', message: '' }])
  })

  it.each([{}, { message: 42 }, { message: false }, { message: [] }])(
    'refuses a missing or mistyped result message at the parse boundary: %j',
    (field) => {
      const payload = {
        acceptKey: 'accept-1',
        provider: GITHUB,
        reason: 'oauth_login_failed',
        ...field,
      }
      expect(oauthResultSignalSchema.safeParse(payload).success).toBe(false)
    },
  )

  it('arms the pending link when the provider email needs a re-auth', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_REAUTH_REQUIRED,
      message: null,
      email: 'someone@example.test',
      linkToken: 'link-token-1',
    })

    expect(world.outcomes).toEqual([{ kind: 'reauth_pending', message: '' }])
    expect(world.oauth.peekOAuthLink()).toEqual({
      email: 'someone@example.test',
      linkToken: 'link-token-1',
    })
  })

  it('holds a first sign-in proof for consent and drops it on another trip', async () => {
    const world = tripWorld()
    await reachExchange(world)

    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_CONSENT_REQUIRED,
      message: null,
      email: 'new@example.test',
      linkToken: null,
      accountToken: 'account-token-1',
    })

    expect(world.outcomes).toEqual([{ kind: 'consent_pending', message: '' }])
    expect(world.oauth.peekOAuthAccount()).toEqual({
      provider: GITHUB,
      providerName: 'GitHub',
      email: 'new@example.test',
      accountToken: 'account-token-1',
    })

    await world.oauth.startOAuthLogin(GITHUB)
    expect(world.oauth.peekOAuthAccount()).toBeNull()
  })

  it('drops the pending first sign-in proof when the session signs in', async () => {
    const world = tripWorld()
    await reachExchange(world)
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_CONSENT_REQUIRED,
      message: null,
      email: null,
      linkToken: null,
      accountToken: 'account-token-2',
    })
    const userId = createSignal<number | null>(null)
    const stop = world.oauth.bindOAuthLinkReplay(userId)

    expect(world.oauth.peekOAuthAccount()?.email).toBeNull()
    userId.set(7)
    expect(world.oauth.peekOAuthAccount()).toBeNull()
    stop()
  })

  it('says nothing twice when a late arm fires after the trip ended', async () => {
    vi.useFakeTimers()
    const world = tripWorld()
    await reachExchange(world)

    world.signIn(7)
    world.emit(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-1',
      provider: GITHUB,
      reason: OAUTH_REASON_LINK_OK,
      message: null,
      email: null,
      linkToken: null,
    })
    world.setDragging(true)
    await vi.advanceTimersByTimeAsync(60_000)

    expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
  })

  it('finishes a return in its own document when there is no opener', async () => {
    const world = tripWorld()
    // The cold path reads the provider back from the storage its window inherited.
    sessionStorage.setItem(PROVIDER_STORAGE_KEY, GITHUB)

    world.oauth.resumeOAuthReturn('code-cold', 'state-cold', '')
    await Promise.resolve()
    await Promise.resolve()

    expect(world.oauth.trip.get()).toBeNull()
    expect(world.dispatched[0]).toEqual({
      action: 'hilos_oauth_callback',
      payload: {
        provider: GITHUB,
        code: 'code-cold',
        state: 'state-cold',
        tripKey: expect.stringMatching(/^[0-9a-f]{32}$/),
      },
    })

    world.signIn(9)
    expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
  })

  it('refuses a cold return that carries no provider', async () => {
    const world = tripWorld()

    world.oauth.resumeOAuthReturn('code-cold', 'state-cold', '')

    expect(world.dispatched).toEqual([])
    expect(world.outcomes).toEqual([
      { kind: 'error', message: 'This sign-in link is invalid or incomplete.' },
    ])
  })
})

it('tracks starting an OAuth link and reads acceptance or expired confirmation', async () => {
  const refusal =
    'Your confirmation has expired. Close this window and start again.'

  function linkStartProof(
    expected?: 'accepted' | 'refused',
  ): WireContractProof {
    return async (sample) => {
      const socket = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const dispatch = vi.spyOn(actions, 'dispatch')
      const world = tripWorld({
        connection,
        actions,
        scopes: new ScopeManager(),
        receive: (type, data) => socket.push(type, data),
      })
      connection.connect()
      socket.emit('open')
      try {
        const started = world.oauth.startOAuthLink(GITHUB)
        const settled = vi.fn()
        void started.then(settled, settled)
        expect(window.open).toHaveBeenCalledOnce()
        expect(socket.send).toHaveBeenCalledOnce()
        if (expected === undefined) {
          expect(lastTripId(world)).toMatch(/^\d+$/)
          sample.expectSent(String(socket.send.mock.lastCall?.[0]))
          return
        }

        const handle = dispatch.mock.results.at(-1)?.value
        expect(handle?.sent).toBe(true)
        await Promise.resolve()
        expect(settled).not.toHaveBeenCalled()
        socket.emit('message', { data: sample.text })
        await Promise.resolve()
        await Promise.resolve()
        expect(settled).toHaveBeenCalledOnce()
        if (expected === 'accepted') {
          await expect(handle?.done).resolves.toEqual({
            message: undefined,
            reply: undefined,
          })
          await expect(started).resolves.toBeUndefined()
          expect(world.opened?.closed).toBe(false)
          expect(world.oauth.trip.get()?.intent).toBe('link')
        } else {
          await expect(started).rejects.toBeInstanceOf(ActionError)
          await expect(started).rejects.toMatchObject({
            action: AUTH_ACTION_LINK_OAUTH_START,
            outcome: 'fail',
            message: refusal,
          })
          expect(world.opened?.closed).toBe(true)
          expect(world.oauth.trip.get()).toBeNull()
          expect(world.outcomes).toEqual([])
        }
      } finally {
        world.oauth.cancelOAuthTrip()
        world.unbind()
        connection.close()
        vi.restoreAllMocks()
        active = null
      }
    }
  }

  await readWireContract('action/hilos_link_oauth_start.json').prove({
    request: linkStartProof(),
    accepted: linkStartProof('accepted'),
    'confirmation-expired': linkStartProof('refused'),
  })
})

it('proves the OAuth resume wire contract on the replacement socket', async () => {
  const refusal = 'OAuth login failed. Please try again.'
  const noSession =
    'The session behind this tab could not be found; reload the page and try again'

  function resumeProof(known?: boolean | 'no-session'): WireContractProof {
    return async (wireCase) => {
      vi.useFakeTimers()
      const first = new Socket()
      const returning = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: vi
          .fn()
          .mockReturnValueOnce(first)
          .mockReturnValueOnce(returning),
      })
      const dispatch = vi.spyOn(actions, 'dispatch')
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes, {
        pageResponseMatchers: new Map([['main', () => true]]),
      })
      const world = tripWorld({
        connection,
        actions,
        scopes,
        receive: (type, data) => first.push(type, data),
      })
      const page = { page: 'main', payload: {} }

      function acknowledgeSetup(action: string): void {
        expect(dispatch.mock.lastCall?.[0]).toBe(action)
        const requestId = dispatch.mock.results.at(-1)?.value.requestId
        first.emit('message', {
          data: JSON.stringify({
            type: SIGNAL_TYPE_ACTION_SUCCESS,
            data: { action, requestId },
            outcome: 'success',
            requestId,
          }),
        })
      }

      try {
        pages.subscribe('main')
        connection.connect()
        first.emit('open')
        pages.releaseOnSession()
        first.push(SIGNAL_TYPE_PAGE_RESPONSE, page)
        const started = world.oauth.startOAuthLogin(GITHUB)
        await vi.advanceTimersByTimeAsync(0)
        acknowledgeSetup(AUTH_ACTION_OAUTH_START)
        await started
        first.push(OAUTH_AUTHORIZE_SIGNAL, {
          acceptKey: 'accept-1',
          authorizeUrl: buildAuthorizeUrl(),
          tripId: lastTripId(world),
          provider: GITHUB,
        })
        world.courier({
          type: OAUTH_RETURN_MESSAGE_TYPE,
          code: 'code-1',
          state: ISSUED_STATE,
          error: '',
        })
        await vi.advanceTimersByTimeAsync(0)
        acknowledgeSetup(AUTH_ACTION_OAUTH_CALLBACK)
        const tripKey = world.dispatched.at(-1)?.payload.tripKey
        expect(tripKey).toMatch(/^[0-9a-f]{32}$/)

        first.emit('close')
        await vi.advanceTimersByTimeAsync(DEFAULT_RECONNECT_OPTIONS.baseDelayMs)
        returning.emit('open')
        pages.releaseOnSession()
        returning.send.mockClear()
        returning.push(SIGNAL_TYPE_PAGE_RESPONSE, page)

        expect(returning.send).toHaveBeenCalledOnce()
        const sent = String(returning.send.mock.lastCall?.[0])
        expect(JSON.parse(sent).data).toEqual({ tripKey })
        if (known === undefined) {
          wireCase.expectSent(sent)
          return
        }

        const handle = dispatch.mock.results.at(-1)?.value
        expect(handle?.sent).toBe(true)
        const resolved = vi.fn()
        const rejected = vi.fn()
        void handle?.done.then(resolved, rejected)
        await Promise.resolve()
        expect(resolved).not.toHaveBeenCalled()
        expect(rejected).not.toHaveBeenCalled()

        returning.emit('message', { data: wireCase.text })
        await vi.advanceTimersByTimeAsync(0)
        if (known === 'no-session') {
          expect(resolved).not.toHaveBeenCalled()
          expect(rejected).toHaveBeenCalledOnce()
          const error: unknown = rejected.mock.lastCall?.[0]
          expect(error).toBeInstanceOf(ActionError)
          expect(error).toMatchObject({
            action: 'hilos_oauth_resume',
            outcome: 'fail',
            message: noSession,
            errorCode: undefined,
          })
          expect(world.outcomes).toEqual([
            { kind: 'error', message: noSession },
          ])
          expect(world.oauth.trip.get()).toBeNull()
        } else {
          expect(rejected).not.toHaveBeenCalled()
          expect(resolved).toHaveBeenCalledExactlyOnceWith({
            message: undefined,
            reply: { known, message: known ? null : refusal },
          })
          expect(world.outcomes).toEqual(
            known ? [] : [{ kind: 'error', message: refusal }],
          )
          expect(world.oauth.trip.get()?.phase).toBe(
            known ? 'exchanging' : undefined,
          )
        }
      } finally {
        world.oauth.cancelOAuthTrip()
        world.unbind()
        active = null
        connection.close()
        vi.restoreAllMocks()
        vi.useRealTimers()
      }
    }
  }

  await readWireContract('action/hilos_oauth_resume.json').prove({
    request: resumeProof(),
    'unavailable-trip': resumeProof(false),
    'known-trip': resumeProof(true),
    'no-session': resumeProof('no-session'),
  })
})

interface OAuthWireTrip {
  socket: Socket
  world: TripWorld
  context: HilosAuthContext
  sentAction(): ActionHandle
}

/**
 * Drive the OAuth SDK over a new socket and provider window for every case.
 *
 * @param prove Scenario driving one contract case.
 */
function oauthWireProof(
  prove: (sample: WireContractCase, fixture: OAuthWireTrip) => Promise<void>,
): WireContractProof {
  return async (sample) => {
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    const scopes = new ScopeManager()
    bindSessionScope(connection, scopes)
    const context = createHilosAuthContext({
      connection,
      actions,
      scopes,
      channels: [],
    })
    const dispatch = vi.spyOn(actions, 'dispatch')
    connection.connect()
    socket.emit('open')
    const world = tripWorld({
      connection,
      actions,
      scopes,
      receive: (type, data) => socket.push(type, data),
    })
    try {
      await prove(sample, {
        socket,
        world,
        context,
        sentAction() {
          const handle = dispatch.mock.results.at(-1)?.value
          if (handle === undefined || !handle.sent) {
            throw new Error('The OAuth action did not reach the socket')
          }
          return handle
        },
      })
    } finally {
      world.oauth.cancelOAuthTrip()
      world.unbind()
      connection.close()
      vi.restoreAllMocks()
      active = null
    }
  }
}

/**
 * Feed the server's text to the open socket and require it to settle this action.
 *
 * @param sample Server reply in the shared fixture.
 * @param fixture Socket and pending action under test.
 * @param action Name of the action sent by the SDK.
 * @param outcome Transport outcome expected for this answer.
 */
async function receiveOAuthReply(
  sample: WireContractCase,
  fixture: OAuthWireTrip,
  action: string,
  outcome: 'success' | 'fail',
): Promise<void> {
  const handle = fixture.sentAction()
  const resolved = vi.fn()
  const rejected = vi.fn()
  void handle.done.then(resolved, rejected)
  await Promise.resolve()
  expect(resolved).not.toHaveBeenCalled()
  expect(rejected).not.toHaveBeenCalled()

  const { connection } = fixture.context
  const received = vi.fn()
  const stopSuccess = connection.on('actionSuccess', received)
  const stopError = connection.on('actionError', received)
  try {
    fixture.socket.emit('message', { data: sample.text })
    await Promise.resolve()
    expect(received).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({
        kind: outcome === 'success' ? 'actionSuccess' : 'actionError',
        action,
        requestId: handle.requestId,
        envelope: expect.objectContaining({
          type:
            outcome === 'success'
              ? SIGNAL_TYPE_ACTION_SUCCESS
              : SIGNAL_TYPE_ACTION_ERROR,
          requestId: handle.requestId,
          outcome,
          data: expect.objectContaining({
            action,
            requestId: handle.requestId,
          }),
        }),
      }),
    )
    expect(resolved).toHaveBeenCalledTimes(outcome === 'success' ? 1 : 0)
    expect(rejected).toHaveBeenCalledTimes(outcome === 'fail' ? 1 : 0)
  } finally {
    stopSuccess()
    stopError()
  }
}

it('starts an OAuth login over the socket and handles the correlated acknowledgment', async () => {
  function startProof(refusal?: string | null): WireContractProof {
    return oauthWireProof(async (sample, fixture) => {
      const { context, world, socket } = fixture
      // Start from a freshly loaded document so the trip counter starts at one.
      vi.resetModules()
      const oauth = (
        await import('../../src/auth/oauthLogin.js')
      ).createOAuthLogin(context)
      const outcomes = vi.fn()
      const stop = oauth.subscribeOAuthOutcome(outcomes)
      try {
        const started = oauth.startOAuthLogin(GITHUB)
        void started.catch(() => undefined)
        expect(socket.send).toHaveBeenCalledOnce()
        if (refusal === undefined) {
          sample.expectSent(String(socket.send.mock.lastCall?.[0]))
          return
        }

        await receiveOAuthReply(
          sample,
          fixture,
          AUTH_ACTION_OAUTH_START,
          refusal === null ? 'success' : 'fail',
        )
        if (refusal === null) {
          await expect(started).resolves.toBeUndefined()
          expect(oauth.trip.get()?.phase).toBe('authorizing')
          expect(world.opened?.closed).toBe(false)
          expect(outcomes).not.toHaveBeenCalled()
        } else {
          await expect(started).rejects.toMatchObject({
            action: AUTH_ACTION_OAUTH_START,
            outcome: 'fail',
            message: refusal,
          })
          expect(oauth.trip.get()).toBeNull()
          expect(world.opened?.closed).toBe(true)
        }
      } finally {
        stop()
        oauth.cancelOAuthTrip()
      }
    })
  }

  await readWireContract('action/hilos_oauth_start.json').prove({
    request: startProof(),
    accepted: startProof(null),
    'provider-unavailable': startProof('Unknown authentication provider'),
  })
})

/**
 * @param world The OAuth client receiving the provider's return in its own tab.
 * @param provider The provider that started the sign-in.
 */
async function returnFromOAuthProvider(
  world: TripWorld,
  provider = GITHUB,
): Promise<void> {
  sessionStorage.setItem(PROVIDER_STORAGE_KEY, provider)
  world.oauth.resumeOAuthReturn('code-1', 'state-1', '')
  await Promise.resolve()
}

it('sends the provider return and keeps waiting after the correlated callback acceptance', async () => {
  function callbackProof(refusal?: string | null): WireContractProof {
    return oauthWireProof(async (sample, fixture) => {
      const { world, socket } = fixture
      await returnFromOAuthProvider(world)
      expect(socket.send).toHaveBeenCalledOnce()
      expect(world.dispatched.at(-1)?.payload.tripKey).toMatch(/^[0-9a-f]{32}$/)
      if (refusal === undefined) {
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      const handle = fixture.sentAction()
      await receiveOAuthReply(
        sample,
        fixture,
        AUTH_ACTION_OAUTH_CALLBACK,
        refusal === null ? 'success' : 'fail',
      )
      if (refusal === null) {
        await expect(handle.done).resolves.toEqual({
          message: undefined,
          reply: undefined,
        })
        expect(world.outcomes).toEqual([])
        socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
          entities: { currentUser: { id: 42 } },
          data: { accessLossReason: null },
        })
        expect(world.outcomes).toEqual([{ kind: 'signed_in', message: '' }])
      } else {
        await expect(handle.done).rejects.toMatchObject({
          action: AUTH_ACTION_OAUTH_CALLBACK,
          outcome: 'fail',
          message: refusal,
        })
        expect(world.outcomes).toEqual([{ kind: 'error', message: refusal }])
      }
    })
  }

  await readWireContract('action/hilos_oauth_callback.json').prove({
    request: callbackProof(),
    accepted: callbackProof(null),
    'unverified-return': callbackProof('OAuth verification failed'),
  })
})

it('reads the verified OAuth return target through the correlated action reply', async () => {
  const action = AUTH_ACTION_OAUTH_RETURN_TARGET
  const data = {
    state: 'state-1',
    callbackOrigin: 'https://online-testing.example.test',
  }
  type ReturnTarget = ReturnType<typeof oauthReturnTargetReplySchema.parse>

  function targetProof(
    expected?: ReturnTarget | ActionError,
  ): WireContractProof {
    return oauthWireProof(async (sample, fixture) => {
      const { context, socket, world } = fixture
      const handle = context.actions.dispatch(action, data, {
        replySchema: oauthReturnTargetReplySchema,
      })
      if (expected === undefined) {
        void handle.done.catch(() => undefined)
        expect(socket.send).toHaveBeenCalledOnce()
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      await receiveOAuthReply(
        sample,
        fixture,
        action,
        expected instanceof ActionError ? 'fail' : 'success',
      )
      if (expected instanceof ActionError) {
        await expect(handle.done).rejects.toMatchObject({
          action,
          outcome: 'fail',
          message: expected.message,
          errorCode: expected.errorCode,
        })
      } else {
        await expect(handle.done).resolves.toEqual({
          message: undefined,
          reply: expected,
        })
      }
      expect(socket.send).toHaveBeenCalledOnce()
      expect(world.outcomes).toEqual([])
    })
  }

  const login = {
    mode: 'login',
    provider: GITHUB,
    openerOrigin: 'http://localhost:3000',
  } as const
  await readWireContract('action/hilos_oauth_return_target.json').prove({
    request: targetProof(),
    'same-session': targetProof({
      ...login,
      sameSession: true,
      validForMs: 600_000,
    }),
    'other-session': targetProof({
      ...login,
      sameSession: false,
      validForMs: 580_000,
    }),
    link: targetProof({
      mode: 'link',
      provider: GITHUB,
      openerOrigin: 'http://localhost:3000',
      sameSession: true,
      validForMs: 590_000,
    }),
    refused: targetProof(
      new ActionError(action, 'fail', 'OAuth verification failed'),
    ),
    'expired-link': targetProof(
      new ActionError(
        action,
        'fail',
        'Linking was not completed. Return to your original profile and try again.',
        undefined,
        undefined,
        'oauth_link_expired',
      ),
    ),
  })
})

it.each([undefined, null])(
  'rejects a link target with openerOrigin %s',
  async (openerOrigin) => {
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    connection.connect()
    socket.emit('open')
    try {
      const action = AUTH_ACTION_OAUTH_RETURN_TARGET
      const handle = actions.dispatch(
        action,
        {
          state: 'state-1',
          callbackOrigin: 'https://online-testing.example.test',
        },
        { replySchema: oauthReturnTargetReplySchema },
      )
      expect(handle.sent).toBe(true)
      socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          outcome: 'success',
          requestId: handle.requestId,
          data: {
            action,
            requestId: handle.requestId,
            reply: {
              mode: 'link',
              provider: GITHUB,
              openerOrigin,
              sameSession: true,
              validForMs: 590_000,
            },
          },
        }),
      })
      await expect(handle.done).rejects.toMatchObject({
        action,
        outcome: 'invalid-reply',
      })
    } finally {
      connection.close()
    }
  },
)

it('redeems a pending link on re-authentication and correlates the result of that redemption', async () => {
  function linkProof(refusal?: string | null): WireContractProof {
    return oauthWireProof(async (sample, fixture) => {
      const { world, socket } = fixture
      const userId = createSignal<number | null>(null)
      const stopReplay = world.oauth.bindOAuthLinkReplay(userId)
      try {
        world.oauth.armOAuthLink('ada@example.test', 'fixture-link-token')
        userId.set(42)
        expect(socket.send).toHaveBeenCalledOnce()
        expect(world.oauth.peekOAuthLink()).toBeNull()
        if (refusal === undefined) {
          sample.expectSent(String(socket.send.mock.lastCall?.[0]))
          return
        }

        const handle = fixture.sentAction()
        await receiveOAuthReply(
          sample,
          fixture,
          AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH,
          refusal === null ? 'success' : 'fail',
        )
        if (refusal === null) {
          await expect(handle.done).resolves.toEqual({
            message: undefined,
            reply: undefined,
          })
        } else {
          await expect(handle.done).rejects.toMatchObject({
            action: AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH,
            outcome: 'fail',
            message: refusal,
          })
        }
        expect(userId.get()).toBe(42)
        expect(world.outcomes).toEqual([])
      } finally {
        stopReplay()
      }
    })
  }

  await readWireContract('action/hilos_link_oauth_after_reauth.json').prove({
    request: linkProof(),
    linked: linkProof(null),
    'invalid-link': linkProof('This account link is invalid or has expired'),
  })
})

it('submits consent for a provider account and reads the correlated auth flow outcome', async () => {
  const flow: AuthFlowState = {
    step: 'consent',
    intent: 'register',
    methodKey: GITHUB,
    identifierKind: 'unknown',
    channelKey: null,
    sendProgress: null,
  }
  const form: AuthFlowForm = {
    identifier: '',
    password: '',
    code: '',
    newPassword: '',
    consentAccepted: true,
    acceptedRevisions: { terms: 'current-terms' },
    usingBackupCode: false,
    trustDevice: false,
    secondFactorLabel: '',
    backupCodesSaved: false,
  }

  function createAccountProof(
    accepted: boolean,
    outcome?: AuthFlowSubmitOutcome,
    provider = GITHUB,
  ): WireContractProof {
    return oauthWireProof(async (sample, fixture) => {
      const { world, socket, context } = fixture
      const previousTheme = hilosThemePick.get()
      try {
        await returnFromOAuthProvider(world, provider)
        const callback = fixture.sentAction()
        socket.emit('message', {
          data: JSON.stringify({
            type: SIGNAL_TYPE_ACTION_SUCCESS,
            data: {
              action: AUTH_ACTION_OAUTH_CALLBACK,
              requestId: callback.requestId,
            },
            outcome: 'success',
            requestId: callback.requestId,
          }),
        })
        await callback.done
        socket.push(OAUTH_RESULT_SIGNAL, {
          acceptKey: 'auth-tab',
          provider,
          reason: OAUTH_REASON_CONSENT_REQUIRED,
          message: null,
          email: null,
          accountToken: 'fixture-account-token',
        })
        expect(world.outcomes).toEqual([
          { kind: 'consent_pending', message: '' },
        ])
        expect(world.oauth.peekOAuthAccount()?.provider).toBe(provider)
        socket.send.mockClear()
        setHilosThemePick(accepted ? 'dark' : null)
        const submitted = createAuthActions(context).onSubmit(
          'submit',
          { ...flow, methodKey: provider },
          accepted
            ? form
            : {
                ...form,
                consentAccepted: false,
                acceptedRevisions: null,
              },
        )
        expect(socket.send).toHaveBeenCalledOnce()
        if (outcome === undefined) {
          sample.expectSent(String(socket.send.mock.lastCall?.[0]))
          return
        }

        await receiveOAuthReply(
          sample,
          fixture,
          AUTH_ACTION_OAUTH_CREATE_ACCOUNT,
          'success',
        )
        await expect(submitted).resolves.toEqual(outcome)
        if (outcome.code === 'oauth_sign_in_expired') {
          expect(world.oauth.peekOAuthAccount()).toBeNull()
        }
      } finally {
        dropOAuthAccount()
        setHilosThemePick(previousTheme)
      }
    })
  }

  await readWireContract('action/hilos_oauth_create_account.json').prove({
    request: createAccountProof(true),
    'request-without-consent': createAccountProof(false),
    'sign-in-expired': createAccountProof(
      true,
      {
        ok: false,
        next: { step: 'identifier', intent: 'login' },
        code: 'oauth_sign_in_expired',
        message: 'Your sign-in has expired. Continue with your provider again.',
      },
      'oauth:retired',
    ),
    'sign-in-expired-github': createAccountProof(true, {
      ok: false,
      next: { step: 'identifier', intent: 'login' },
      code: 'oauth_sign_in_expired',
      message:
        'Your sign-in with GitHub has expired. Continue with GitHub again.',
    }),
    'consent-required': createAccountProof(false, {
      ok: false,
      next: { step: 'consent', intent: 'register' },
      code: 'consent_required',
    }),
    created: createAccountProof(true, {
      ok: true,
      next: { step: 'done', intent: 'register' },
    }),
  })
})
