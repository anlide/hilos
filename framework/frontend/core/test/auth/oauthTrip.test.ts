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
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireContractProof,
} from '../wireContract/wireContract.js'
import { type ZodType } from 'zod'
import {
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
  AUTH_ACTION_OAUTH_START,
} from '../../src/auth/authProtocol.js'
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
  OAUTH_WINDOW_POLL_MS,
  type HilosOAuthLogin,
  type OAuthTripOutcome,
} from '../../src/auth/oauthLogin.js'
import { turnThePage } from '../routing/turnThePage.js'
import {
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_REASON_LINK_DUPLICATE,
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

/** The absolute URL the daemon answers a start with. */
const AUTHORIZE_URL = 'https://github.test/login/oauth/authorize?state=abc'

/** Where the machine stashes the provider for the cold path to read back. */
const PROVIDER_STORAGE_KEY = 'hilos.oauth.provider'

/** A stand-in for the browser window a trip opens, recording what was done to it. */
interface ProviderWindow {
  closed: boolean
  close(): void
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
  /** Refuse the next start action with this message, or null to accept it. */
  refuseStart: string | null
  /** Drop the callback with its connection instead of accepting it. */
  dropCallback: boolean
  /** What the server answers a presented trip key with (HIL-1044). */
  resumeReply: unknown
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
  /** Sign the session in, the way the handshake fan-out does. */
  signIn(userId: number): void
  /** Deliver a courier message from a window at an origin. */
  courier(
    message: Record<string, unknown>,
    from?: { source?: unknown; origin?: string },
  ): void
  /** Drop every registration this world made. */
  unbind(): void
}

let active: TripWorld | null = null

/**
 * Stand up one trip world: a connection that fans signals out, an action
 * lifecycle that records and answers, a session scope to sign in through, and the
 * three boot bindings the machine needs.
 *
 * @returns The world, already bound.
 */
function tripWorld(transport?: {
  connection: HilosConnection
  scopes: ScopeManager
  actions?: ActionLifecycle
  receive: (type: string, data: Record<string, unknown>) => void
}): TripWorld {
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
      if (action === 'hilos_oauth_resume') {
        return {
          requestId: `req-${world.dispatched.length}`,
          loading: createSignal(false),
          done: Promise.resolve().then(() => {
            const parsed = options?.replySchema?.safeParse(world.resumeReply)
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
          loading: createSignal(false),
          done: Promise.reject(
            new ActionError(action, 'disconnected', 'Not connected.'),
          ),
        } as unknown as ActionHandle
      }
      const refusal = world.refuseStart
      const done = world.holdStart
        ? new Promise((_resolve, reject) => {
            held.push(reject)
          })
        : refusal === null
          ? Promise.resolve({})
          : Promise.reject(new Error(refusal))

      return {
        requestId: `req-${world.dispatched.length}`,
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
    opened: providerWindow(),
    stashedAtOpen: null,
    dispatched: [],
    outcomes: [],
    refuseStart: null,
    dropCallback: false,
    resumeReply: { known: true, message: null },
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
  world.emit(SIGNAL_TYPE_PAGE_RESPONSE, { page: 'main', payload: {} })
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
  world.emit(OAUTH_AUTHORIZE_SIGNAL, {
    acceptKey: 'accept-1',
    authorizeUrl: AUTHORIZE_URL,
    tripId: lastTripId(world),
    provider: GITHUB,
  })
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
    state: 'state-1',
    error: '',
  })
  await Promise.resolve()
  await Promise.resolve()
}

afterEach(() => {
  active?.oauth.cancelOAuthTrip()
  active?.unbind()
  active = null
  sessionStorage.clear()
  vi.restoreAllMocks()
  vi.useRealTimers()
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
})

describe('the OAuth trip machine', () => {
  it('refuses to start when the browser blocked the window', async () => {
    const world = tripWorld()
    world.opened = null

    await expect(world.oauth.startOAuthLogin(GITHUB)).rejects.toThrow(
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
    expect(world.opened?.visited).toEqual([AUTHORIZE_URL])
  })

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
      authorizeUrl: AUTHORIZE_URL,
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
      authorizeUrl: AUTHORIZE_URL,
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

    expect(world.dispatched).toEqual([
      {
        action: AUTH_ACTION_OAUTH_START,
        payload: { provider: GITHUB, tripId: login },
      },
      {
        action: AUTH_ACTION_LINK_OAUTH_START,
        payload: { provider: GITHUB, tripId: link },
      },
    ])
    // Not `not.toBe('')`: an absent field reads back as the string 'undefined',
    // which an emptiness check would let through.
    expect(login).toMatch(/^\d+$/)
    expect(link).not.toBe(login)
  })

  it('closes the window and drops the trip when the start is refused', async () => {
    const world = tripWorld()
    world.refuseStart = 'Unknown provider.'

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
    await world.oauth.startOAuthLogin(GOOGLE)

    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
    expect(first?.closed).toBe(true)
    expect(world.oauth.trip.get()).toEqual({
      phase: 'authorizing',
      provider: GOOGLE,
      providerName: 'Google',
      intent: 'login',
    })
    expect(world.stashedAtOpen).toBe(GOOGLE)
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
        state: 'state-1',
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
      state: '',
      error: 'access_denied',
    })

    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
    expect(world.dispatched).toHaveLength(1)
  })

  it('ignores a return from another origin', async () => {
    const world = tripWorld()
    await reachProvider(world)

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'stolen',
        state: 'stolen',
        error: '',
      },
      { origin: 'https://evil.test' },
    )
    await Promise.resolve()

    expect(world.dispatched).toHaveLength(1)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
  })

  it('ignores a return from a window that is not the trip window', async () => {
    const world = tripWorld()
    await reachProvider(world)

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'stolen',
        state: 'stolen',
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

    world.courier(
      {
        type: OAUTH_RETURN_MESSAGE_TYPE,
        code: 'code-1',
        state: 'state-1',
        error: '',
      },
      { source: first },
    )
    await Promise.resolve()

    expect(world.dispatched).toHaveLength(2)
    expect(world.oauth.trip.get()?.phase).toBe('authorizing')
    expect(world.outcomes).toEqual([{ kind: 'canceled', message: '' }])
  })

  it('exchanges the return over this window and moves to the exchanging phase', async () => {
    const world = tripWorld()

    await reachExchange(world)

    expect(world.oauth.trip.get()?.phase).toBe('exchanging')
    expect(world.dispatched[1]).toEqual({
      action: 'hilos_oauth_callback',
      payload: {
        provider: GITHUB,
        code: 'code-1',
        state: 'state-1',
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

  it('ends a link on the link_ok result', async () => {
    const world = tripWorld()
    await reachExchange(world, 'link')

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
          authorizeUrl: AUTHORIZE_URL,
          tripId: lastTripId(world),
          provider: GITHUB,
        })
        world.courier({
          type: OAUTH_RETURN_MESSAGE_TYPE,
          code: 'code-1',
          state: 'state-1',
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
