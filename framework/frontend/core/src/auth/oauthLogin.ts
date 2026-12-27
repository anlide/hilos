// The OAuth login client flow (HIL-281, HIL-633): one TRIP machine that drives the
// whole journey to a provider in a separate browser window, so the page that
// started it is never unloaded. It is the OAuth analog of `authActions`' magic-link
// relay — the surface's "Continue with GitHub" button and the profile's "Link"
// button both start a trip here — and the redirect that starts it and the result
// that ends it arrive as WS_USER signals (`oauthSignals`), never as an action's own
// reply. This is the "client action = loading + signal, never fire-forget" pattern
// applied end to end:
//
//   click → open the window SYNCHRONOUSLY → hilos_oauth_start ── ack = "accepted" ─┐
//        └ hilos_oauth_authorize → the window replaces its location with it        │
//   provider → the window lands on /auth/callback → postMessage home → it closes ──┤
//   THIS window dispatches hilos_oauth_callback over its OWN live connection ──────┤
//        ├ currentUser handshake fan-out (HIL-161) → signed_in                     │
//        └ hilos_oauth_result → linked / reauth_pending / error                    │
//
// The main window keeps its connection, its subscriptions and its screen for the
// whole trip, which is the point: the exchange is answered on the `acceptKey` of
// the connection that sent the callback, and that connection is now one that was
// never torn down.
//
// TWO CHANNELS, TWO MOMENTS. `startOAuthLogin` / `startOAuthLink` reject when the
// trip NEVER BEGAN — the browser refused the window, or the start action was
// refused — because that is the click's own answer and the caller is still standing
// at the button. Everything that happens to a trip that DID begin is reported to
// {@link HilosOAuthLogin.subscribeOAuthOutcome}, because by then the caller may be a
// different screen than the one that clicked.
//
// The window is opened in the click handler, before anything is awaited: a window
// opened after an await is no longer a gesture as far as the browser is concerned,
// and the pop-up blocker eats it. There is no fallback to a full-page redirect when
// it is blocked — that fallback is exactly the page-unload this ticket removes.
//
// The return relay verifies the signed attempt before it contacts the opener.
// Only login can continue on the original session if the opener is gone.
// Session storage still carries the provider for the legacy cold return.
//
// A page change does not end a trip. The link's waiting modal hides on it until
// the trip ends ({@link oauthLinkWait}); the trip goes on, its provider window
// stays open, and its ending reaches whoever subscribed to it.
import { z } from 'zod'
import { browserValue } from '../browser/browserValue.js'
import { ActionError } from '../connection/actionLifecycle.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../protocol/constants.js'
import { type ProjectSignal } from '../protocol/parseSignal.js'
import { hilosPageTurn } from '../routing/pageTurn.js'
import {
  sessionEnabledAuthMethods,
  sessionUserId,
} from '../session/sessionScope.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
} from '../state/signal.js'
import {
  whenPageReady,
  whenSessionReadyOrUnreachable,
} from '../subscription/pageReadyGate.js'
import {
  hasCurrentSessionAnswer,
  isCurrentProjectSignal,
  isProjectSignalFromCurrentSocket,
  isReplayedProjectSignal,
} from '../connection/HilosConnection.js'
import { type HilosAuthContext } from './authContext.js'
import {
  AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH,
  AUTH_ACTION_LINK_OAUTH_START,
  AUTH_ACTION_OAUTH_CALLBACK,
  AUTH_ACTION_OAUTH_RESUME,
  AUTH_ACTION_OAUTH_RETURN_TARGET,
  AUTH_ACTION_OAUTH_START,
} from './authProtocol.js'
import {
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_REASON_ACCOUNT_BLOCKED,
  OAUTH_REASON_CONSENT_REQUIRED,
  OAUTH_REASON_LINK_DUPLICATE,
  OAUTH_REASON_LINK_FAILED,
  OAUTH_REASON_LINK_OK,
  OAUTH_REASON_REAUTH_REQUIRED,
  OAUTH_REASON_SECOND_FACTOR,
  OAUTH_RESULT_SIGNAL,
  oauthAuthorizeSignalSchema,
  type OAuthResultSignalData,
} from './oauthSignals.js'

/** Which half of the product a trip was started from. */
export type OAuthTripIntent = 'login' | 'link'

/**
 * Where a trip is. `authorizing` covers the person's time at the provider and
 * the return delivery. Only the delivery uses the remaining state lifetime.
 * The exchange ends on a fact the server delivers or the connection's verdict
 * that the server cannot be reached (HIL-1044).
 */
export type OAuthTripPhase = 'authorizing' | 'exchanging'

/** The trip this window is currently running, as a waiting surface reads it. */
export interface OAuthTrip {
  /** Which leg of the journey is running. */
  phase: OAuthTripPhase
  /** The provider key the trip is for, e.g. `oauth:github`. */
  provider: string
  /** The provider's short name for the waiting copy, e.g. `GitHub`. */
  providerName: string
  /** Whether the trip signs somebody in or attaches a method to a live session. */
  intent: OAuthTripIntent
}

/**
 * How a trip that began ended. `canceled` covers every quiet ending — the person
 * pressed Cancel, closed the provider window, or declined at the provider — and
 * carries no message, because none of them is a failure to report.
 * `second_factor` is a sign-in the provider proved and the second factor holds
 * (HIL-494): the session moves every tab to the code step itself, so the surface
 * waiting on the trip has nothing to do but let it go. `account_blocked` is the
 * same for a blocked account (HIL-289): the session holds the "Access closed"
 * card instead of a person, and the shell draws it in every tab.
 */
export type OAuthTripOutcome =
  | {
      kind:
        | 'signed_in'
        | 'linked'
        | 'reauth_pending'
        | 'consent_pending'
        | 'second_factor'
        | 'account_blocked'
        | 'canceled'
      message: string
    }
  | {
      kind: 'error'
      message: string
      /** The verified intent when the return page cannot deliver a profile link. */
      intent?: 'link'
    }

/** What the waiting surface says while the person is at the provider. */
const OAUTH_TRIP_CONFIRM_MESSAGE =
  "Confirm in the window that just opened. Don't see it? It may be behind this one."

/**
 * The heading a waiting surface shows for a trip. The provider is named for the
 * whole trip, including the exchange: it is still GitHub's answer being waited on,
 * and a heading that changed under the person would read as a second wait.
 *
 * @param trip The live trip.
 * @returns The heading sentence.
 */
export function oauthTripTitle(trip: OAuthTrip): string {
  return `Waiting for ${trip.providerName}`
}

/**
 * What a waiting surface says under the heading: where to look while the person is
 * at the provider, and what is being done once they are back.
 *
 * Framework copy rather than each view's own, because two surfaces show this — the
 * modal over a profile and the parked sign-in screen — in three view layers, and
 * six copies of one sentence drift.
 *
 * @param trip The live trip.
 * @returns The body sentence.
 */
export function oauthTripMessage(trip: OAuthTrip): string {
  if (trip.phase === 'authorizing') {
    return OAUTH_TRIP_CONFIRM_MESSAGE
  }

  return trip.intent === 'link' ? 'Linking your account…' : 'Signing you in…'
}

/** The `type` discriminator of the courier message a callback window sends home. */
export const OAUTH_RETURN_MESSAGE_TYPE = 'hilos.oauth.return'

const OAUTH_READY_MESSAGE_TYPE = 'hilos.oauth.ready'
const OAUTH_ACCEPT_MESSAGE_TYPE = 'hilos.oauth.accept'

/**
 * The `type` discriminator of the notice this window posts ITSELF when the poll
 * finds the provider window closed — see {@link receiveWindowClosed}. Not exported:
 * nobody but this module posts it or reads it.
 */
const OAUTH_WINDOW_CLOSED_MESSAGE_TYPE = 'hilos.oauth.window-closed'

/**
 * What the callback window posts back to its opener. All three values are always
 * present and an empty string means "absent", so a partial message is a malformed
 * one rather than a shape to guess at. The provider is deliberately NOT here: the
 * main window knows which provider its own trip is for, and taking that from a
 * message would let a message name it.
 */
export interface OAuthReturnMessage {
  /** Always {@link OAUTH_RETURN_MESSAGE_TYPE}. */
  type: typeof OAUTH_RETURN_MESSAGE_TYPE
  /** The authorization code the provider returned, or empty. */
  code: string
  /** The signed state the provider returned, or empty. */
  state: string
  /** The provider's error code (e.g. `access_denied`), or empty. */
  error: string
}

/** Each trip needs a fresh provider window with its own opener. */
export const HILOS_OAUTH_WINDOW_NAME = '_blank'

/** The provider window's shape: a real pop-up, big enough for a consent screen. */
export const OAUTH_WINDOW_FEATURES = 'popup=yes,width=600,height=700'

/**
 * How often the provider window is checked for having been closed by hand. There
 * is no event for it, so closing it is only observable by asking.
 */
export const OAUTH_WINDOW_POLL_MS = 500

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
/** Shown when the browser refused to open the provider window. */
export const OAUTH_POPUP_BLOCKED_MESSAGE =
  'Allow pop-ups for this site to continue.'

/**
 * The refusal a start raises when the browser would not open the provider window.
 * A class rather than a plain `Error`, because the sentence is the person's own
 * browser talking and {@link describeOAuthError} has to be able to tell it apart
 * from an internal failure it must keep to itself.
 */
export class OAuthWindowBlockedError extends Error {
  constructor() {
    super(OAUTH_POPUP_BLOCKED_MESSAGE)
    this.name = 'OAuthWindowBlockedError'
  }
}

/**
 * Session-storage key holding the provider a trip was started for, so a callback
 * that finds no opener knows which provider its `code`/`state` belong to. Session
 * storage (not local) so it is scoped to the tab — and a window opened from that
 * tab inherits a copy of it, which is what makes the cold path work at all.
 */
const OAUTH_PROVIDER_STORAGE_KEY = 'hilos.oauth.provider'

/** The key above, declared so /privacy can erase it (`browser/browserValue.ts`). */
export const OAUTH_PROVIDER_BROWSER_VALUE = browserValue({
  store: 'session',
  key: OAUTH_PROVIDER_STORAGE_KEY,
  label: 'The sign-in provider a login in progress was started with',
})

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
/** Local fallback for browser, transport, or malformed-reply failures. */
const OAUTH_FAILED_MESSAGE = 'OAuth login failed. Please try again.'

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
/**
 * Shown when a return cannot reach the server or the connection cannot be
 * brought back while an exchange runs (HIL-1044).
 */
const OAUTH_UNREACHABLE_MESSAGE =
  'Could not reach the server. Please try again.'

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
/** Shown when the provider came back without the code and state to exchange. */
const OAUTH_INCOMPLETE_MESSAGE = 'This sign-in link is invalid or incomplete.'

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
const OAUTH_DELIVERY_FAILED_MESSAGE =
  'Sign-in was not completed. Return to the site where you started and try again.'

// TODO(i18n): Remove this client-side fallback when backend-provided local error copy is available.
const OAUTH_LINK_INCOMPLETE_MESSAGE =
  'Linking was not completed. Return to your original profile and try again.'

const OAUTH_LINK_EXPIRED_ERROR_CODE = 'oauth_link_expired'

/**
 * Byte length of the key a trip is exchanged under (HIL-1044); the key is these
 * bytes in hex, the form the server checks it against.
 */
const OAUTH_TRIP_KEY_BYTES = 16

/** What the server answers a presented trip key with: whether it keeps that trip. */
const oauthResumeReplySchema = z.object({
  known: z.boolean(),
  message: z.string().nullable(),
})

/** Reads the verified target and remaining lifetime for an OAuth return. */
export const oauthReturnTargetReplySchema = z.strictObject({
  mode: z.enum(['login', 'link']),
  provider: z.string(),
  openerOrigin: z.string(),
  sameSession: z.boolean(),
  validForMs: z.int(),
})

/**
 * The OAuth client one context is bound to, as a surface and the boot sequence
 * see it. `describeOAuthError` is not here: it maps an error to a sentence and
 * needs no context, so it stays a plain export.
 */
export interface HilosOAuthLogin {
  /**
   * Begin an OAuth login for a provider (HIL-281).
   *
   * @param provider The provider key to authenticate with, e.g. `oauth:github`.
   * @param signal Aborted when the person cancels the trip.
   */
  startOAuthLogin(provider: string, signal?: AbortSignal): Promise<void>
  /**
   * Begin linking a provider to the signed-in account (HIL-401).
   *
   * @param provider The provider key to link, e.g. `oauth:github`.
   * @param signal Aborted when the person cancels the trip.
   */
  startOAuthLink(provider: string, signal?: AbortSignal): Promise<void>
  /** The trip this window is running, or null when none is; drives the waiting UI. */
  trip: ReadonlySignal<OAuthTrip | null>
  /** End the live trip the way a person ends it: close the window, no error. */
  cancelOAuthTrip(): void
  /**
   * Subscribe to trip endings and to outcomes handled on the return page.
   *
   * @param handler Called with the outcome when a trip ends.
   */
  subscribeOAuthOutcome(
    handler: (outcome: OAuthTripOutcome) => void,
  ): () => void
  /**
   * Finish a provider return in THIS document, for a callback that found no
   * opener to hand it to (the cold path).
   *
   * @param code The authorization code the provider returned, or empty.
   * @param state The signed state the provider returned, or empty.
   * @param error The provider's error code, or empty.
   */
  resumeOAuthReturn(code: string, state: string, error: string): void
  /** Register the trip's three boot-time bindings; call once at boot. */
  bindOAuthTrip(): () => void
  /**
   * Arm the pending account-link a collision callback captured (HIL-282).
   *
   * @param email The colliding account email, to pre-fill the re-auth form.
   * @param linkToken The signed capability token to redeem once re-authenticated.
   */
  armOAuthLink(email: string, linkToken: string): void
  /** Read the armed pending link without consuming it, for the re-auth prompt. */
  peekOAuthLink(): PendingOAuthLink | null
  /** Read the provider proof held for the first sign-in consent step. */
  peekOAuthAccount(): PendingOAuthAccount | null
  /**
   * Register the replay that redeems an armed link when the session upgrades.
   *
   * @param userId The current-user signal whose turn to non-null carries the upgrade.
   */
  bindOAuthLinkReplay(userId: ReadonlySignal<number | null>): () => void
}

/**
 * The trip in flight in THIS window: what it is for, and the window carrying it.
 *
 * Module scope, because the legs of a trip are separate callbacks — a surface
 * clicks, a boot-time binding substitutes the authorize URL, a message brings the
 * return, a watch sees the session upgrade — and a per-closure copy would leave
 * each of them talking to its own memory of a trip only one of them saw.
 */
interface OAuthTripAttempt {
  provider: string
  providerName: string
  intent: OAuthTripIntent
  phase: OAuthTripPhase
  window: Window
  /** The person the initiating tab can show a completed link to. */
  userId: number | null
  /** The return expected once the first authorize URL has arrived. */
  expectedReturn: OAuthExpectedReturn | null
  /** Whether this attempt already ended quietly before its start settled. */
  canceled: boolean
  /** Releases the target check, receiving port and deadline for this delivery. */
  releaseReturnDelivery: (() => void) | null
  /** Removes the cancel listener on the initiating surface's signal. */
  stopAbort: () => void
  /**
   * This document's name for the trip, sent with the start and echoed back on the
   * authorize signal. Not part of {@link OAuthTrip}: nothing a person is shown
   * depends on it, and the only reader is the signal reaction below.
   */
  tripId: string
}

interface OAuthExpectedReturn {
  /** The full state issued with the authorize URL. */
  state: string
  /** The origin of the redirect URI in that URL. */
  origin: string
}

let attempt: OAuthTripAttempt | null = null

/**
 * Numbers the trips this document starts, so a trip can recognize its own answer
 * (HIL-707). A counter rather than a random token for the same reason
 * `actionLifecycle` numbers its requests: this is not a secret and not a key —
 * the frame is already addressed by accept key, and a second tab reads its own
 * frames on its own connection, so the number only has to be unique among the
 * trips of ONE document.
 */
let tripSequence = 0

/** The live trip as the waiting surfaces read it; mirrors {@link attempt}. */
const tripSignal = createSignal<OAuthTrip | null>(null)

/**
 * The trip this window is running, or null when none is. The read side of
 * {@link tripSignal}, exported on its own so the application shell — which mounts
 * the waiting modal and holds no auth context — can read it.
 */
export const oauthTrip: ReadonlySignal<OAuthTrip | null> = tripSignal

/** The count of the page-turn counter the live trip began on. */
const tripTurn = createSignal(0)

/**
 * The link trip the waiting modal shows, or null when it shows none: no trip, a
 * sign-in trip — the auth surface's waiting screen says that one — or a page
 * that has turned since the trip began. A turn hides the modal until the trip
 * ends and takes nothing back: the trip goes on, its provider window stays open,
 * and its ending reaches the outcome subscribers as before.
 */
export const oauthLinkWait: ReadonlySignal<OAuthTrip | null> = computedSignal(
  () => {
    const trip = tripSignal.get()

    return trip?.intent === 'link' &&
      hilosPageTurn.get().count === tripTurn.get()
      ? trip
      : null
  },
)

/** Everyone listening for how trips end. */
const outcomeHandlers = new Set<(outcome: OAuthTripOutcome) => void>()

/**
 * Tears down the exchange leg's arms (the result signal, the current-user watch,
 * the unreachable-server verdict, the key presented after a reconnect). Non-null exactly while an
 * exchange is in flight — which is also how the cold path, where there is no
 * {@link attempt} at all, is known to have something to settle.
 */
let releaseExchange: (() => void) | null = null

/** Cancels the return page's current relay and any local exchange it started. */
let stopReturnRelay: (() => void) | null = null

/**
 * Mirror the live attempt into the signal the waiting surfaces read. A trip is
 * published as a new object every time, because change detection is `Object.is`.
 */
function publishTrip(): void {
  tripSignal.set(
    attempt === null
      ? null
      : {
          phase: attempt.phase,
          provider: attempt.provider,
          providerName: attempt.providerName,
          intent: attempt.intent,
        },
  )
}

/**
 * Drop the trip and its registrations. Cancellation and accepted returns handle
 * the provider window before reaching this cleanup.
 */
function clearTrip(): void {
  const release = releaseExchange
  releaseExchange = null
  attempt?.stopAbort()
  attempt?.releaseReturnDelivery?.()
  attempt = null
  release?.()
  sessionStorage.removeItem(OAUTH_PROVIDER_STORAGE_KEY)
  publishTrip()
}

/**
 * End the trip and tell the subscribers how. Every caller either holds a live trip
 * or IS the ending (the cold path, which has no trip to hold), so this reports
 * unconditionally; what keeps a trip from ending twice is that settling takes the
 * exchange's arms down with it.
 *
 * @param outcome How the trip ended.
 */
function finishTrip(outcome: OAuthTripOutcome): void {
  clearTrip()
  reportOAuthOutcome(outcome)
}

function reportOAuthOutcome(outcome: OAuthTripOutcome): void {
  for (const handler of [...outcomeHandlers]) {
    handler(outcome)
  }
}

/**
 * The provider's short name for the waiting copy, as the server named it in the
 * enabled set (HIL-427). The enabled set and not the offered one: this is a
 * label, not an offer, and a provider that became unready mid-trip keeps its
 * name (HIL-1080). An unknown key falls back to itself rather than to an empty
 * string: "Waiting for oauth:github" is ugly and says what is wrong, while
 * "Waiting for " says nothing at all.
 *
 * @param context The project auth context whose session scope holds the set.
 * @param provider The provider key a trip was started for.
 */
function providerNameOf(context: HilosAuthContext, provider: string): string {
  const entry = sessionEnabledAuthMethods(context.scopes)
    .get()
    .find((method) => method.key === provider)

  return entry?.name ?? provider
}

/**
 * Open the provider window and record the trip it carries. A trip that was already
 * live ends first: this function does not only open, it also finishes the one that
 * was standing. Called from the click handler with nothing awaited before it, so
 * the browser still counts the window as a gesture.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key the trip is for.
 * @param intent Whether the trip signs somebody in or links a method.
 * @param signal Aborted when the person cancels the trip (HIL-419).
 * @returns The recorded trip, or null when the browser refused the window.
 */
function beginTrip(
  context: HilosAuthContext,
  provider: string,
  intent: OAuthTripIntent,
  signal?: AbortSignal,
): OAuthTripAttempt | null {
  // Close the previous window and report its cancellation before stashing the
  // next provider. Ending the trip clears the stash.
  stopReturnRelay?.()
  cancelOAuthTrip()
  // Stashed BEFORE the window is opened, and that order is the whole of the cold
  // path: a window opened from this one starts with a COPY of this document's
  // session storage, taken at the moment it is created, so a write landing
  // afterwards is invisible inside it — and that copy is the only place a callback
  // with no opener has to read the provider back from.
  sessionStorage.setItem(OAUTH_PROVIDER_STORAGE_KEY, provider)
  const opened = window.open('', HILOS_OAUTH_WINDOW_NAME, OAUTH_WINDOW_FEATURES)
  if (opened === null) {
    // No window, no trip: a stash left behind would outlive a trip that never
    // began and name the provider of a later, unrelated cold return.
    sessionStorage.removeItem(OAUTH_PROVIDER_STORAGE_KEY)

    return null
  }
  const onAbort = (): void => {
    if (attempt === started) {
      cancelOAuthTrip()
    }
  }
  const started: OAuthTripAttempt = {
    provider,
    providerName: providerNameOf(context, provider),
    intent,
    phase: 'authorizing',
    window: opened,
    userId: sessionUserId(context.scopes).get(),
    expectedReturn: null,
    canceled: false,
    releaseReturnDelivery: null,
    stopAbort: () => signal?.removeEventListener('abort', onAbort),
    // Numbered here rather than at the top of the call: a trip the browser
    // refused a window returned above, never went on the wire, and has no answer
    // coming that anybody would have to match.
    tripId: String(++tripSequence),
  }
  tripTurn.set(hilosPageTurn.get().count)
  attempt = started
  signal?.addEventListener('abort', onAbort, { once: true })
  publishTrip()
  if (signal?.aborted === true) {
    // `addEventListener` never fires on an already-aborted signal, and a trip
    // starting from one is over before it began.
    cancelOAuthTrip()
  }

  return started
}

/** A delivered link belongs to the exchange until its outcome arrives. */
function isLinkExchanging(): boolean {
  return attempt?.intent === 'link' && attempt.phase === 'exchanging'
}

/**
 * End the live trip the way a person ends it: shut the provider window and report
 * a cancellation. The same ending for Cancel, for closing the window by hand, and
 * for declining at the provider — all three are a decision, not a failure.
 *
 * A no-op when nothing is in flight or a link has reached its exchange.
 *
 * Exported on its own as well as through the client, for the same reason
 * {@link describeOAuthError} is: the waiting modal is mounted by the application
 * shell, which holds no auth context to bind a client from — and a trip needs
 * none, being module state.
 */
export function cancelOAuthTrip(): void {
  if (isLinkExchanging() || (attempt === null && releaseExchange === null)) {
    return
  }
  if (attempt !== null) {
    attempt.canceled = true
    attempt.window.close()
  }
  finishTrip({ kind: 'canceled', message: '' })
}

/**
 * Start a trip: open the window first, then ask the daemon for the authorize URL
 * to put in it. The resolved promise is the "accepted" ack — the URL arrives on the
 * authorize signal, and the trip's own ending arrives at the outcome subscribers —
 * so the caller keeps its loading state for the whole trip. A rejection means the
 * trip never began, and the button that was clicked is still the place to say so.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key to authenticate with, e.g. `oauth:github`.
 * @param intent Whether the trip signs somebody in or links a method.
 * @param action The backend action that answers with the authorize signal.
 * @param signal Aborted when the person cancels the trip (HIL-419).
 */
function startTrip(
  context: HilosAuthContext,
  provider: string,
  intent: OAuthTripIntent,
  action: string,
  signal?: AbortSignal,
): Promise<void> {
  if (isLinkExchanging()) {
    return Promise.reject(new Error(OAUTH_FAILED_MESSAGE))
  }
  const started = beginTrip(context, provider, intent, signal)
  if (started === null) {
    return Promise.reject(new OAuthWindowBlockedError())
  }
  if (started !== attempt) {
    return Promise.resolve()
  }

  const payload = {
    provider,
    tripId: started.tripId,
    openerOrigin: window.location.origin,
  }

  return context.actions.dispatch(action, payload).done.then(
    () => undefined,
    (error: unknown) => {
      if (started.intent === 'link') {
        // An authorized link has its own outcome even if the start ack was lost.
        if (started.canceled || started.expectedReturn !== null) return

        // Before authorize, a closed window has no provider return in the queue.
        if (attempt === started && started.window.closed) {
          cancelOAuthTrip()
          return
        }
      }

      // Refused before the trip could start: shut the window we opened on
      // speculation and let the click's own caller show the reason.
      //
      // Only OUR trip, though. A refusal is answered up to the action timeout,
      // which is long enough for the person to have started another one — and
      // ending that one here would shut a window they are standing in front of.
      // The same guard the abort listener carries, for the same reason.
      if (attempt === started) {
        started.window.close()
        clearTrip()
      }

      throw error
    },
  )
}

/**
 * Begin an OAuth login for a provider (HIL-281): the sign-in half of
 * {@link startTrip}. Success arrives as the current-user handshake fan-out, which
 * the trip machine turns into a `signed_in` outcome.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key to authenticate with, e.g. `oauth:github`.
 * @param signal Aborted when the person cancels the trip (HIL-419).
 */
export function startOAuthLogin(
  context: HilosAuthContext,
  provider: string,
  signal?: AbortSignal,
): Promise<void> {
  dropOAuthAccount()
  return startTrip(context, provider, 'login', AUTH_ACTION_OAUTH_START, signal)
}

/**
 * Begin linking a provider to the signed-in account from the profile (HIL-401):
 * the link half of {@link startTrip}. The session never changes, so success arrives
 * as an explicit result signal, which the trip machine turns into a `linked`
 * outcome.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key to link, e.g. `oauth:github`.
 * @param signal Aborted when the person cancels the trip (HIL-419).
 */
function startOAuthLink(
  context: HilosAuthContext,
  provider: string,
  signal?: AbortSignal,
): Promise<void> {
  return startTrip(
    context,
    provider,
    'link',
    AUTH_ACTION_LINK_OAUTH_START,
    signal,
  )
}

/**
 * Read the expected return from the provider URL issued for this attempt.
 *
 * @param authorizeUrl The absolute URL from the authorize signal.
 * @returns The state and return origin, or null for an unusable URL.
 */
function readExpectedReturn(authorizeUrl: string): OAuthExpectedReturn | null {
  try {
    const url = new URL(authorizeUrl)
    if (url.protocol !== 'https:' && url.protocol !== 'http:') {
      return null
    }

    const states = url.searchParams.getAll('state')
    const redirects = url.searchParams.getAll('redirect_uri')
    if (
      states.length !== 1 ||
      states[0] === '' ||
      redirects.length !== 1 ||
      redirects[0] === ''
    ) {
      return null
    }

    const redirect = new URL(redirects[0])
    if (redirect.protocol !== 'https:' && redirect.protocol !== 'http:') {
      return null
    }

    return { state: states[0], origin: redirect.origin }
  } catch {
    return null
  }
}

/**
 * Register the three bindings a trip needs from the document it runs in: the
 * authorize URL going into the provider window, the courier message coming back,
 * and the poll that notices the window being closed by hand. Register them once at
 * boot (before the socket opens) so the reply to a later start lands. Returns an
 * unsubscribe.
 *
 * @param context The project auth context the wire dispatches over.
 * @returns Unsubscribe for all three registrations.
 */
function bindOAuthTrip(context: HilosAuthContext): () => void {
  const stopAuthorize = context.connection.on(
    'projectSignal',
    (signal: ProjectSignal) => {
      if (signal.type !== OAUTH_AUTHORIZE_SIGNAL) {
        return
      }
      // Validated against the schema at the parse boundary; this is the typed
      // selector for that schema's output. Read BEFORE the decision, not after:
      // a frame that turns out to belong to somebody else is the one the log has
      // to name, and naming it needs the frame.
      const data = signal.data as ReturnType<
        typeof oauthAuthorizeSignalSchema.parse
      >
      if (
        attempt === null ||
        attempt.tripId !== data.tripId ||
        attempt.phase !== 'authorizing' ||
        attempt.provider !== data.provider ||
        attempt.expectedReturn !== null
      ) {
        console.warn(
          `[hilos] dropped an authorize URL for ${data.provider} trip ${data.tripId}: this window is not waiting on it`,
        )

        return
      }
      const expected = readExpectedReturn(data.authorizeUrl)
      if (expected === null) {
        attempt.window.close()
        finishTrip({ kind: 'error', message: OAUTH_FAILED_MESSAGE })

        return
      }
      attempt.expectedReturn = expected
      // `replace`, not `assign`: the blank page the window opened on is not
      // somewhere its Back button should be able to return to.
      attempt.window.location.replace(data.authorizeUrl)
    },
  )
  const onMessage = (event: MessageEvent): void => {
    if (receiveWindowClosed(event)) {
      return
    }
    if (event.data?.type === OAUTH_READY_MESSAGE_TYPE) {
      acceptOAuthCourier(context, event)
    } else {
      receiveOAuthReturn(context, event)
    }
  }
  window.addEventListener('message', onMessage)
  const poll = setInterval(() => {
    if (attempt === null || attempt.phase !== 'authorizing') {
      return
    }
    if (attempt.window.closed) {
      // Seen closed is not yet walked away from: the verdict queues up behind
      // whatever the window posted before it closed (receiveWindowClosed).
      window.postMessage(
        {
          type: OAUTH_WINDOW_CLOSED_MESSAGE_TYPE,
          tripId: attempt.tripId,
        },
        window.location.origin,
      )
    }
  }, OAUTH_WINDOW_POLL_MS)

  return () => {
    stopAuthorize()
    window.removeEventListener('message', onMessage)
    clearInterval(poll)
    if (attempt !== null) clearTrip()
  }
}

/**
 * Take the poll's notice that the provider window was found closed, and end the
 * trip as a cancellation — unless a return overtook the notice (HIL-926).
 *
 * The poll does not cancel on sight. The callback page posts the return and closes
 * its window in ONE task, and a poll that fell due while that task ran — the whole
 * app boots in that window first — is served before the posted message: it finds
 * the window closed while the return still waits in the queue. Cancelling there
 * dropped a code the provider really issued, and the person landed back on the
 * field with nothing said and nobody signed in. So the verdict rides a message this
 * window posts to itself, and the posted-message queue delivers it AFTER anything
 * the courier posted before closing. By the time it arrives, a return has either
 * moved the trip on to its exchange or never existed — a fact, not a grace period.
 *
 * @param event A received message event.
 * @returns Whether the event was the notice, answered here and nobody else's.
 */
function receiveWindowClosed(event: MessageEvent): boolean {
  const notice = event.data as { type?: unknown; tripId?: unknown } | null
  if (
    event.source !== window ||
    event.origin !== window.location.origin ||
    typeof notice !== 'object' ||
    notice === null ||
    notice.type !== OAUTH_WINDOW_CLOSED_MESSAGE_TYPE
  ) {
    return false
  }
  // Only the trip the notice was posted about, and only while it still stands at
  // the provider: a return that got in first has already moved it on.
  if (
    attempt !== null &&
    attempt.tripId === notice.tripId &&
    attempt.phase === 'authorizing'
  ) {
    cancelOAuthTrip()
  }

  return true
}

/**
 * Read a courier message, or refuse it. A message is ours only when it names
 * itself and carries all three fields as strings; anything else is somebody else's
 * traffic on the same window.
 *
 * @param data The `data` of a received message event.
 * @returns The message, or null when it is not one of ours.
 */
function readReturnMessage(data: unknown): OAuthReturnMessage | null {
  if (typeof data !== 'object' || data === null) {
    return null
  }
  const message = data as Partial<OAuthReturnMessage>
  if (
    message.type !== OAUTH_RETURN_MESSAGE_TYPE ||
    typeof message.code !== 'string' ||
    typeof message.state !== 'string' ||
    typeof message.error !== 'string'
  ) {
    return null
  }

  return {
    type: OAUTH_RETURN_MESSAGE_TYPE,
    code: message.code,
    state: message.state,
    error: message.error,
  }
}

function isCompleteReturn(message: OAuthReturnMessage): boolean {
  return (
    message.state !== '' && (message.code === '') !== (message.error === '')
  )
}

/** Issue the live provider window a channel for this attempt's return. */
function acceptOAuthCourier(
  context: HilosAuthContext,
  event: MessageEvent,
): void {
  const current = attempt
  const expected = current?.expectedReturn
  if (
    current === null ||
    current.phase !== 'authorizing' ||
    !expected ||
    current.releaseReturnDelivery !== null ||
    event.source !== current.window ||
    event.origin !== expected.origin ||
    current.window.closed
  ) {
    return
  }

  const readiness = new AbortController()
  let releasePort: (() => void) | undefined
  const release = (): void => {
    current.releaseReturnDelivery = null
    readiness.abort()
    releasePort?.()
  }
  current.releaseReturnDelivery = release
  const isLive = (): boolean =>
    attempt === current &&
    current.phase === 'authorizing' &&
    current.releaseReturnDelivery === release
  const failDelivery = (): void => {
    if (isLive()) {
      finishTrip({
        kind: 'error',
        message:
          current.intent === 'link'
            ? OAUTH_LINK_INCOMPLETE_MESSAGE
            : OAUTH_DELIVERY_FAILED_MESSAGE,
      })
    }
  }
  // Ready carries no lifetime. Read the issued attempt's remaining time so the
  // receiving end can expire even if the transfer of the other port is delayed.
  void dispatchOnPreparedSession(context, readiness.signal, () =>
    readOAuthReturnTarget(context, expected.state, expected.origin),
  )
    .then((target) => {
      if (!isLive() || current.window.closed) {
        return
      }
      if (target === undefined) {
        finishTrip({ kind: 'error', message: OAUTH_UNREACHABLE_MESSAGE })

        return
      }
      if (
        target.reply?.mode !== current.intent ||
        target.reply.provider !== current.provider ||
        target.reply.openerOrigin !== window.location.origin ||
        performance.now() >= target.deadline
      ) {
        failDelivery()

        return
      }
      const { deadline } = target
      const { port1, port2 } = new MessageChannel()
      const expiration = setTimeout(failDelivery, deadline - performance.now())
      releasePort = () => {
        clearTimeout(expiration)
        port1.onmessage = null
        port1.close()
      }
      port1.onmessage = (delivery): void => {
        if (!isLive()) {
          return
        }
        if (performance.now() >= deadline) {
          failDelivery()

          return
        }
        const message = readReturnMessage(delivery.data)
        if (
          message !== null &&
          message.state === expected.state &&
          isCompleteReturn(message)
        ) {
          completeOAuthReturn(context, current, message, true)
        }
      }
      try {
        current.window.postMessage(
          { type: OAUTH_ACCEPT_MESSAGE_TYPE, state: expected.state },
          expected.origin,
          [port2],
        )
      } catch {
        port2.close()
        failDelivery()
      }
    })
    .catch((error: unknown) => {
      if (isLive() && !current.window.closed) {
        finishTrip({ kind: 'error', message: describeReturnTargetError(error) })
      }
    })
}

/**
 * Take the provider's return from the courier window and move the trip onto its
 * exchange leg.
 *
 * A direct return comes from the trip's own window at the opener's origin.
 * It must also match the origin and full state issued for that
 * attempt, whether the provider granted or declined access.
 *
 * @param context The project auth context the wire dispatches over.
 * @param event The received message event.
 */
function receiveOAuthReturn(
  context: HilosAuthContext,
  event: MessageEvent,
): void {
  if (
    attempt === null ||
    attempt.phase !== 'authorizing' ||
    attempt.expectedReturn === null ||
    attempt.releaseReturnDelivery !== null ||
    event.origin !== window.location.origin ||
    event.origin !== attempt.expectedReturn.origin ||
    event.source !== attempt.window
  ) {
    return
  }
  const message = readReturnMessage(event.data)
  if (message === null || message.state !== attempt.expectedReturn.state) {
    return
  }
  completeOAuthReturn(context, attempt, message, false)
}

function completeOAuthReturn(
  context: HilosAuthContext,
  current: OAuthTripAttempt,
  message: OAuthReturnMessage,
  closeWindow: boolean,
): void {
  if (!isCompleteReturn(message)) {
    finishTrip({ kind: 'error', message: OAUTH_INCOMPLETE_MESSAGE })

    return
  }
  if (message.error !== '') {
    // The person declined at the provider (`access_denied`) or the provider
    // refused: a quiet ending, not a red one.
    cancelOAuthTrip()

    return
  }
  current.phase = 'exchanging'
  if (current.intent === 'link') current.stopAbort()
  current.releaseReturnDelivery?.()
  publishTrip()
  if (attempt !== current) {
    return
  }
  if (closeWindow) {
    current.window.close()
  }
  runExchange(context, current.provider, message.code, message.state)
}

/**
 * Run the exchange leg: arm the ways it can end, then hand the callback to the
 * daemon over THIS window's connection.
 *
 * The arms go up BEFORE the dispatch, so an early current-user update or result
 * signal cannot slip past. They come down together the moment one of them wins, so
 * a late one cannot fire into a trip that is over.
 *
 * The exchange is sent with a key minted for it (HIL-1044). The outcome is owed to
 * the connection that sent the callback, and a reconnect replaces that connection;
 * the key is what the tab presents on the new one to have the outcome moved there —
 * a sign-in included, which the server hands to the tab that started it and to
 * nobody else with the same cookie. So a callback that went down with its
 * connection does not end the trip: whether it reached the server is exactly what
 * the presentation finds out.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key the callback belongs to.
 * @param code The authorization code the provider returned.
 * @param state The signed state the provider returned.
 * @param onRelease An optional cleanup for the return page that owns this exchange.
 * @returns Silent cancellation limited to this exchange.
 */
function runExchange(
  context: HilosAuthContext,
  provider: string,
  code: string,
  state: string,
  onRelease?: () => void,
): () => void {
  const local = attempt === null
  const isLink = attempt?.intent === 'link'
  const readiness = new AbortController()
  const stopResult = context.connection.on(
    'projectSignal',
    (signal: ProjectSignal) => {
      if (
        signal.type !== OAUTH_RESULT_SIGNAL ||
        !isLive() ||
        !isProjectSignalFromCurrentSocket(signal)
      ) {
        return
      }
      const data = signal.data as OAuthResultSignalData
      if (data.provider === provider) applyResult(context, data)
    },
  )
  // Only a login can succeed through a change of identity (HIL-161).
  const stopUser = isLink
    ? undefined
    : subscribeSignal(sessionUserId(context.scopes), (id) => {
        if (id !== null && isLive()) {
          finishTrip({ kind: 'signed_in', message: '' })
        }
      })
  const isLive = (): boolean => releaseExchange === release
  const tripKey = mintTripKey()
  let stopResume: (() => void) | undefined
  const stopUnreachable = armUnreachableServer(
    context,
    isLive,
    () => isLink && stopResume !== undefined,
  )
  const release = (): void => {
    readiness.abort()
    stopResult()
    stopUser?.()
    stopUnreachable()
    stopResume?.()
    onRelease?.()
  }
  const previous = releaseExchange
  releaseExchange = release
  previous?.()

  dispatchOAuthCallback(
    context,
    provider,
    code,
    state,
    tripKey,
    { signal: readiness.signal, returnPage: onRelease !== undefined },
    () => {
      stopResume = armTripKeyPresentation(context, tripKey, isLive, local)
    },
  ).catch((error: unknown) => {
    // A rejection landing after the trip already ended belongs to a trip that is
    // over; unlike the other arms, a promise cannot be unsubscribed from.
    if (!isLive()) {
      return
    }
    if (error instanceof ActionError && error.outcome === 'disconnected') {
      // Only a callback that left this document has a key to present again.
      if (stopResume === undefined) {
        finishTrip({ kind: 'error', message: OAUTH_UNREACHABLE_MESSAGE })
      }
      return
    }
    finishTrip({ kind: 'error', message: describeOAuthError(error) })
  })

  return () => {
    if (isLive()) {
      clearTrip()
    }
  }
}

/**
 * End the trip when the connection cannot be brought back (HIL-1044).
 *
 * Nothing on the server can end a wait the tab cannot hear, and the exchange has
 * no clock any more: every ending the server reaches is delivered or kept for the
 * key. While the connection keeps retrying (HIL-831), a sent profile link
 * keeps its recovery key. A connection that gives up ends every exchange.
 *
 * @param context The project auth context whose connection is watched.
 * @param isLive Whether the exchange this arm belongs to is still running.
 * @param isRecoveringLink Whether a sent profile link can present its key again.
 * @returns Teardown for the arm.
 */
function armUnreachableServer(
  context: HilosAuthContext,
  isLive: () => boolean,
  isRecoveringLink: () => boolean,
): () => void {
  const unreachable = (): void => {
    if (isLive()) {
      finishTrip({ kind: 'error', message: OAUTH_UNREACHABLE_MESSAGE })
    }
  }
  if (
    context.connection.reconnectDragging ||
    context.connection.state === 'disconnected'
  ) {
    queueMicrotask(unreachable)

    return () => undefined
  }
  const stopDragging = context.connection.on(
    'reconnectDragging',
    (dragging) => {
      if (dragging && !isRecoveringLink()) {
        unreachable()
      }
    },
  )
  const stopState = context.connection.on('state', (connectionState) => {
    if (connectionState === 'disconnected') {
      unreachable()
    }
  })

  return () => {
    stopDragging()
    stopState()
  }
}

/**
 * Mint the key one exchange is sent and presented under (HIL-1044). A secret, not
 * a counter: presenting it is what hands a sign-in to a connection, so it is drawn
 * from the platform's secure source.
 *
 * @returns The key, {@link OAUTH_TRIP_KEY_BYTES} random bytes in lowercase hex.
 */
function mintTripKey(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(OAUTH_TRIP_KEY_BYTES))

  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
    '',
  )
}

/**
 * Present the trip's key after every reconnect while the exchange is running, so
 * the outcome owed to the old connection reaches the new one (HIL-1044).
 *
 * A subscribed tab waits for the replacement socket's page answer. The local
 * return page has no subscription and waits for that socket's prepared session.
 *
 * @param context The project auth context the wire dispatches over.
 * @param tripKey The key the exchange was sent under.
 * @param isLive Whether the exchange this presentation belongs to is still running.
 * @param local Whether the exchange is running on the unsubscribed return page.
 * @returns Teardown for the arm.
 */
function armTripKeyPresentation(
  context: HilosAuthContext,
  tripKey: string,
  isLive: () => boolean,
  local: boolean,
): () => void {
  let stopAnswer: (() => void) | null = null
  let dropped = false
  const stopState = context.connection.on('state', (connectionState) => {
    if (!isLive()) {
      return
    }
    if (
      connectionState === 'reconnecting' ||
      connectionState === 'disconnected'
    ) {
      dropped = true
      stopAnswer?.()
      stopAnswer = null

      return
    }
    if (connectionState !== 'connected' || !dropped) {
      return
    }
    dropped = false
    stopAnswer = context.connection.on('projectSignal', (signal) => {
      const expected = local
        ? signal.type === SIGNAL_HANDSHAKE_RESPONSE
        : signal.type === SIGNAL_TYPE_PAGE_RESPONSE ||
          signal.type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR
      if (!expected || isReplayedProjectSignal(signal)) {
        return
      }
      const present = (): void => {
        if (
          !isLive() ||
          stopAnswer === null ||
          !isProjectSignalFromCurrentSocket(signal) ||
          !isCurrentProjectSignal(signal) ||
          (local && !hasCurrentSessionAnswer(context.connection))
        ) {
          return
        }
        stopAnswer()
        stopAnswer = null
        presentTripKey(context, tripKey, isLive)
      }
      if (local) {
        // Let boot apply the session before presenting anything on this socket.
        queueMicrotask(present)
      } else {
        present()
      }
    })
  })

  return () => {
    stopState()
    stopAnswer?.()
  }
}

/**
 * Present the trip's key on this connection and settle what the answer says. A
 * known key changes nothing here: the outcome arrives the way it always does, as
 * the result signal or the identity coming up. An unknown one means nothing is
 * coming at all, and the trip ends rather than wait for it.
 *
 * @param context The project auth context the wire dispatches over.
 * @param tripKey The key the exchange was sent under.
 * @param isLive Whether the exchange this presentation belongs to is still running.
 */
function presentTripKey(
  context: HilosAuthContext,
  tripKey: string,
  isLive: () => boolean,
): void {
  context.actions
    .dispatch(
      AUTH_ACTION_OAUTH_RESUME,
      { tripKey },
      { replySchema: oauthResumeReplySchema },
    )
    .done.then(({ reply }) => {
      if (!isLive()) {
        return
      }
      if (reply === undefined) {
        finishTrip({ kind: 'error', message: OAUTH_FAILED_MESSAGE })
      } else if (!reply.known) {
        finishTrip({ kind: 'error', message: reply.message ?? '' })
      }
    })
    .catch((error: unknown) => {
      if (!isLive()) {
        return
      }
      if (error instanceof ActionError && error.outcome === 'disconnected') {
        // The next connection presents it again.
        return
      }
      finishTrip({ kind: 'error', message: describeOAuthError(error) })
    })
}

/**
 * Turn an OAuth result signal into the trip's ending.
 *
 * @param context The project auth context carrying the provider names.
 * @param data The result payload the daemon sent.
 */
function applyResult(
  context: HilosAuthContext,
  data: OAuthResultSignalData,
): void {
  if (attempt?.intent === 'link') {
    // A late sign-in transition cannot end the link or arm its next screen.
    if (
      data.reason === OAUTH_REASON_REAUTH_REQUIRED ||
      data.reason === OAUTH_REASON_CONSENT_REQUIRED ||
      data.reason === OAUTH_REASON_SECOND_FACTOR ||
      data.reason === OAUTH_REASON_ACCOUNT_BLOCKED
    )
      return
    if (
      data.reason === OAUTH_REASON_LINK_OK &&
      attempt.userId !== null &&
      attempt.userId === sessionUserId(context.scopes).get()
    ) {
      finishTrip({ kind: 'linked', message: '' })
    } else {
      finishTrip({
        kind: 'error',
        message: data.message ?? OAUTH_LINK_INCOMPLETE_MESSAGE,
      })
    }

    return
  }
  if (
    attempt?.intent === 'login' &&
    (data.reason === OAUTH_REASON_LINK_OK ||
      data.reason === OAUTH_REASON_LINK_DUPLICATE ||
      data.reason === OAUTH_REASON_LINK_FAILED)
  )
    return
  if (
    data.reason === OAUTH_REASON_REAUTH_REQUIRED &&
    data.email !== null &&
    data.linkToken !== null
  ) {
    // The provider email collided with an existing verified account (HIL-282):
    // not a failure — arm the pending link (module state, so it outlives the
    // surface the gate later closes) and let the sign-in surface ask for the
    // password. The token is redeemed by the replay once that re-auth lands.
    armOAuthLink(data.email, data.linkToken)
    finishTrip({ kind: 'reauth_pending', message: '' })

    return
  }
  if (
    data.reason === OAUTH_REASON_CONSENT_REQUIRED &&
    data.accountToken !== null
  ) {
    pendingAccount = {
      provider: data.provider,
      providerName:
        attempt?.providerName ?? providerNameOf(context, data.provider),
      email: data.email,
      accountToken: data.accountToken,
    }
    finishTrip({ kind: 'consent_pending', message: '' })

    return
  }
  if (data.reason === OAUTH_REASON_LINK_OK) {
    finishTrip({ kind: 'linked', message: '' })

    return
  }
  if (data.reason === OAUTH_REASON_SECOND_FACTOR) {
    finishTrip({ kind: 'second_factor', message: '' })

    return
  }
  if (data.reason === OAUTH_REASON_ACCOUNT_BLOCKED) {
    finishTrip({ kind: 'account_blocked', message: '' })

    return
  }
  finishTrip({ kind: 'error', message: data.message ?? '' })
}

async function dispatchOnPreparedSession<T>(
  context: HilosAuthContext,
  signal: AbortSignal,
  send: () => Promise<T>,
): Promise<T | undefined> {
  const { connection } = context
  while (
    (await whenSessionReadyOrUnreachable(connection, signal)) &&
    !signal.aborted
  ) {
    // The prepared answer can be superseded before this continuation runs.
    if (hasCurrentSessionAnswer(connection)) {
      return send()
    }
  }

  return undefined
}

async function readOAuthReturnTarget(
  context: HilosAuthContext,
  state: string,
  callbackOrigin: string,
) {
  const requestedAt = performance.now()
  const { reply } = await context.actions.dispatch(
    AUTH_ACTION_OAUTH_RETURN_TARGET,
    { state, callbackOrigin },
    { replySchema: oauthReturnTargetReplySchema },
  ).done

  return { reply, deadline: requestedAt + (reply?.validForMs ?? 0) }
}

function describeReturnTargetError(error: unknown): string {
  if (error instanceof ActionError) {
    if (error.outcome === 'fail') {
      return error.message
    }
    if (error.outcome === 'disconnected') {
      return OAUTH_UNREACHABLE_MESSAGE
    }
  }

  return OAUTH_DELIVERY_FAILED_MESSAGE
}

/**
 * Hand a provider return to the window that started it, or continue an
 * undelivered login locally on the original session. Subscribe to OAuth
 * outcomes before calling, then release the relay when the return page leaves.
 * A delivered return closes with the opener's acceptance and reports its
 * sign-in outcome there.
 *
 * @param context The return page's auth context.
 * @param payload The provider's code or refusal and the full returned state.
 * @returns Silent cancellation for this relay and its local exchange.
 */
export function relayOAuthReturn(
  context: HilosAuthContext,
  payload: OAuthReturnMessage,
): () => void {
  stopReturnRelay?.()
  const readiness = new AbortController()
  let stopDelivery: (() => void) | undefined
  let stopExchange: (() => void) | undefined
  const isLive = (): boolean => stopReturnRelay === stop
  const stop = (): void => {
    if (!isLive()) {
      return
    }
    stopReturnRelay = null
    readiness.abort()
    stopDelivery?.()
    stopExchange?.()
  }
  stopReturnRelay = stop

  const finish = (outcome: OAuthTripOutcome): void => {
    stop()
    reportOAuthOutcome(outcome)
  }
  const failUnreachable = (): void => {
    finish({ kind: 'error', message: OAUTH_UNREACHABLE_MESSAGE })
  }
  const message = readReturnMessage(payload)
  if (message === null || !isCompleteReturn(message)) {
    finish({ kind: 'error', message: OAUTH_INCOMPLETE_MESSAGE })

    return stop
  }

  const locateOpener = async (): Promise<void> => {
    const callbackOrigin = window.location.origin
    const target = await dispatchOnPreparedSession(
      context,
      readiness.signal,
      () => readOAuthReturnTarget(context, message.state, callbackOrigin),
    )
    if (!isLive()) {
      return
    }
    if (!target) {
      failUnreachable()

      return
    }
    const { reply, deadline } = target
    const failDelivery = (): void =>
      finish(
        reply?.mode === 'link'
          ? {
              kind: 'error',
              intent: 'link',
              message: OAUTH_LINK_INCOMPLETE_MESSAGE,
            }
          : { kind: 'error', message: OAUTH_DELIVERY_FAILED_MESSAGE },
      )
    if (reply === undefined || performance.now() >= deadline) {
      failDelivery()

      return
    }

    const opener = (window.opener ?? null) as Window | null
    const continueLocally = (): void => {
      stopDelivery?.()
      stopDelivery = undefined
      if (
        reply.mode !== 'login' ||
        !reply.sameSession ||
        performance.now() >= deadline
      ) {
        failDelivery()
      } else if (message.error !== '') {
        finish({ kind: 'canceled', message: '' })
      } else {
        stopExchange = runExchange(
          context,
          reply.provider,
          message.code,
          message.state,
          stop,
        )
      }
    }
    if (opener === null || opener.closed) {
      continueLocally()

      return
    }
    const origin = reply.openerOrigin
    stopDelivery = deliverOAuthReturn(opener, origin, message, deadline, {
      isLive,
      continueLocally,
      failDelivery,
    })
  }

  void locateOpener().catch((error: unknown) => {
    if (isLive()) {
      if (
        error instanceof ActionError &&
        error.outcome === 'fail' &&
        error.errorCode === OAUTH_LINK_EXPIRED_ERROR_CODE
      ) {
        finish({ kind: 'error', intent: 'link', message: error.message })
      } else {
        finish({ kind: 'error', message: describeReturnTargetError(error) })
      }
    }
  })

  return stop
}

/** Send once on the assigned channel and watch for loss until the window closes. */
function deliverOAuthReturn(
  opener: Window,
  origin: string,
  message: OAuthReturnMessage,
  deadline: number,
  relay: {
    isLive: () => boolean
    continueLocally: () => void
    failDelivery: () => void
  },
): (() => void) | undefined {
  let queued = false
  const openerGone = (): boolean => window.opener == null || opener.closed
  const onAccept = (event: MessageEvent): void => {
    if (
      !relay.isLive() ||
      event.source !== opener ||
      event.origin !== origin ||
      event.data?.type !== OAUTH_ACCEPT_MESSAGE_TYPE
    ) {
      return
    }
    try {
      if (event.data.state !== message.state || event.ports.length !== 1) {
        return
      }
      if (performance.now() >= deadline) {
        relay.failDelivery()
      } else if (openerGone()) {
        relay.continueLocally()
      } else if (window.opener === opener) {
        try {
          // Retire the URL before queuing the return, so remount or reload
          // cannot revive it if the receiving window disappears.
          const url = new URL(window.location.href)
          url.searchParams.delete('code')
          url.searchParams.delete('state')
          url.searchParams.delete('error')
          if (url.href !== window.location.href) {
            window.history.replaceState(window.history.state, '', url)
          }
          window.removeEventListener('message', onAccept)
          if (openerGone()) {
            relay.continueLocally()

            return
          }
          queued = true
          event.ports[0].postMessage(message)
        } catch {
          relay.failDelivery()
        }
      }
    } finally {
      for (const port of event.ports) {
        port.close()
      }
    }
  }
  window.addEventListener('message', onAccept)
  const poll = setInterval(() => {
    if (relay.isLive() && openerGone()) {
      if (queued) {
        relay.failDelivery()
      } else {
        relay.continueLocally()
      }
    }
  }, OAUTH_WINDOW_POLL_MS)
  const expiration = setTimeout(
    () => {
      if (relay.isLive()) {
        relay.failDelivery()
      }
    },
    Math.max(0, deadline - performance.now()),
  )
  const release = (): void => {
    window.removeEventListener('message', onAccept)
    clearInterval(poll)
    clearTimeout(expiration)
  }
  try {
    opener.postMessage({ type: OAUTH_READY_MESSAGE_TYPE }, origin)
  } catch {
    release()
    if (openerGone()) {
      relay.continueLocally()
    } else {
      relay.failDelivery()
    }

    return undefined
  }

  return release
}

/**
 * Finish a legacy provider return in the document that received it. This path
 * reads the provider from inherited storage when its starting window is gone.
 *
 * No trip is published: the callback page IS the surface here, showing its own
 * progress and doing its own navigating, and a waiting modal over it would be a
 * second opinion about the same wait.
 *
 * @param context The project auth context the wire dispatches over.
 * @param code The authorization code the provider returned, or empty.
 * @param state The signed state the provider returned, or empty.
 * @param error The provider's error code, or empty.
 */
function resumeOAuthReturn(
  context: HilosAuthContext,
  code: string,
  state: string,
  error: string,
): void {
  const provider = takeOAuthProvider()
  if (error !== '') {
    finishTrip({ kind: 'canceled', message: '' })

    return
  }
  if (provider === '' || code === '' || state === '') {
    finishTrip({ kind: 'error', message: OAUTH_INCOMPLETE_MESSAGE })

    return
  }
  runExchange(context, provider, code, state)
}

/**
 * The provider a trip was started for, read back on the cold path and cleared so a
 * stale value cannot leak into a later trip. Empty when the document never started
 * one — a direct navigation to the callback URL, which cannot succeed.
 *
 * @returns The stashed provider key, or an empty string when absent.
 */
function takeOAuthProvider(): string {
  const provider = sessionStorage.getItem(OAUTH_PROVIDER_STORAGE_KEY) ?? ''
  sessionStorage.removeItem(OAUTH_PROVIDER_STORAGE_KEY)

  return provider
}

/**
 * Dispatch the provider callback and resolve the synchronous outcome. A resolved
 * `done` means only "accepted, working" — the login completes asynchronously, and
 * the trip's arms resolve it. A rejection is the synchronous CSRF/state gate (a
 * bad, expired, or foreign state).
 *
 * A subscribed opener retains its page-ready barrier (HIL-607). The verified
 * return page can dispatch its agent action once boot prepares the session on
 * the current socket. The welcome precedes the session used to bind the exchange.
 *
 * @param context The project auth context the wire dispatches over.
 * @param provider The provider key the callback belongs to.
 * @param code The authorization code the provider returned.
 * @param state The signed state the provider returned.
 * @param tripKey The key the exchange is sent under.
 * @param readiness How the caller waits, and the signal that cancels the wait.
 * @param onSent Arms reconnect recovery once the callback has left.
 */
async function dispatchOAuthCallback(
  context: HilosAuthContext,
  provider: string,
  code: string,
  state: string,
  tripKey: string,
  readiness: { signal: AbortSignal; returnPage: boolean },
  onSent: () => void,
): Promise<void> {
  const { signal, returnPage } = readiness
  const send = () => {
    const callback = context.actions.dispatch(AUTH_ACTION_OAUTH_CALLBACK, {
      provider,
      code,
      state,
      tripKey,
    })
    if (callback.sent && !signal.aborted) {
      onSent()
    }

    return callback.done
  }

  if (returnPage) {
    await dispatchOnPreparedSession(context, signal, send)
  } else {
    await whenPageReady(signal)
    if (!signal.aborted) {
      await send()
    }
  }
}

/**
 * Subscribe to how trips end. The machine, not the surface, decides what an ending
 * is — which is why a surface no longer subscribes to the raw result signal.
 *
 * @param handler Called with the outcome when a trip ends.
 * @returns Unsubscribe for the registered handler.
 */
function subscribeOAuthOutcome(
  handler: (outcome: OAuthTripOutcome) => void,
): () => void {
  outcomeHandlers.add(handler)

  return () => {
    outcomeHandlers.delete(handler)
  }
}

/**
 * Map a failed OAuth action or the failure signal to an inline message. Post-start
 * OAuth failures are deliberately generic (no provider/network detail on the wire);
 * a synchronous rejection carrying a real backend reason surfaces that reason, and
 * so does the refused pop-up, which is the person's own browser talking.
 *
 * @param error The caught failure, or undefined for the generic failure arm.
 */
export function describeOAuthError(error?: unknown): string {
  if (error instanceof ActionError && error.outcome === 'fail') {
    return error.message
  }
  if (error instanceof OAuthWindowBlockedError) {
    return error.message
  }

  return OAUTH_FAILED_MESSAGE
}

/**
 * A pending OAuth account-link awaiting the collision re-auth (HIL-282): the
 * colliding account's email (to pre-fill the sign-in form) and the signed
 * capability token to redeem once the session upgrades. Held at module scope, not
 * in a component, because the auth surface that drives the re-auth is unmounted by
 * the gate the instant the session upgrades — the replay ({@link bindOAuthLinkReplay})
 * must outlive it. Only ever one at a time; a new collision overwrites an old one.
 */
export interface PendingOAuthLink {
  email: string
  linkToken: string
}

/** Provider facts held in this tab until its first sign-in consent is submitted (HIL-1235). */
export interface PendingOAuthAccount {
  provider: string
  providerName: string
  email: string | null
  accountToken: string
}

let pendingAccount: PendingOAuthAccount | null = null

/** @returns The first sign-in proof still held by this tab, or null. */
export function pendingOAuthAccount(): PendingOAuthAccount | null {
  return pendingAccount
}

/** Drop the first sign-in proof when its consent step is left. */
export function dropOAuthAccount(): void {
  pendingAccount = null
}

/** @returns The first sign-in proof still held by this tab, or null. */
function peekOAuthAccount(): PendingOAuthAccount | null {
  return pendingAccount
}

let pendingLink: PendingOAuthLink | null = null

/**
 * Arm the pending link the collision callback captured, so the sign-in surface can
 * pre-fill the email and the replay watcher can redeem the token after re-auth.
 *
 * @param email The colliding account email, to pre-fill the re-auth form.
 * @param linkToken The signed capability token to redeem once re-authenticated.
 */
function armOAuthLink(email: string, linkToken: string): void {
  pendingLink = { email, linkToken }
}

/**
 * Read the armed pending link without consuming it, for the sign-in surface to
 * pre-fill the email and show its "finish linking" prompt.
 *
 * @returns The armed pending link, or null when none is pending.
 */
function peekOAuthLink(): PendingOAuthLink | null {
  return pendingLink
}

/**
 * Dispatch the link redemption after re-auth: hand the signed token back so the
 * backend can bind the OAuth identity to the now-authenticated account. The
 * resolved `done` is the `::success` ack; a rejection is the generic backend
 * refusal (expired, foreign, or already-linked token).
 *
 * @param context The project auth context the wire dispatches over.
 * @param token The signed link token captured by the collision callback.
 */
function dispatchLinkOAuthAfterReauth(
  context: HilosAuthContext,
  token: string,
): Promise<void> {
  return context.actions
    .dispatch(AUTH_ACTION_LINK_OAUTH_AFTER_REAUTH, { token })
    .done.then(() => undefined)
}

/**
 * Register the global replay of a pending OAuth link (HIL-282): when the session
 * upgrades (`userId` turns non-null) with a link armed, consume it and redeem the
 * token to bind the OAuth identity. Bound once at boot, outside any component, so
 * it survives the sign-in surface unmounting when the auth gate closes on the
 * upgrade. A no-op for a normal login (nothing armed). Returns an unsubscribe.
 *
 * @param context The project auth context the wire dispatches over.
 * @param userId The current-user signal whose turn to non-null carries the upgrade.
 * @returns Unsubscribe for the registered signal subscription.
 */
function bindOAuthLinkReplay(
  context: HilosAuthContext,
  userId: ReadonlySignal<number | null>,
): () => void {
  return subscribeSignal(userId, (id) => {
    if (id !== null) {
      dropOAuthAccount()
    }
    if (id === null || pendingLink === null) {
      return
    }
    const token = pendingLink.linkToken
    pendingLink = null
    // The user is already signed in as the matched account, so a rejected token
    // (expired, foreign, or already linked) leaves that session intact; the failure
    // is swallowed rather than surfaced, there being no re-auth surface left to show it.
    dispatchLinkOAuthAfterReauth(context, token).catch(ignoreLinkFailure)
  })
}

/**
 * Swallow a link-replay rejection: the re-auth already succeeded and the user is
 * signed in, so a bad or already-redeemed token must not disturb that session.
 */
function ignoreLinkFailure(): void {
  // Intentionally empty — see the doc comment.
}

/**
 * The OAuth half of one sign-in surface: the two starts, the trip machine, the
 * boot-time bindings, and the account-link handoff (HIL-281/282/401/419/633).
 *
 * What a trip is made of stays at MODULE scope and not in this closure on purpose:
 * the legs of a trip are separate callers (a surface clicks, a boot-time binding
 * substitutes the URL, a courier message returns, a replay redeems), and a
 * per-closure copy would leave each of them talking to its own memory of a trip
 * only one of them saw.
 *
 * @param context The project auth context the wire dispatches over.
 * @returns The bound OAuth client the surfaces and the boot sequence call.
 */
export function createOAuthLogin(context: HilosAuthContext): HilosOAuthLogin {
  return {
    startOAuthLogin: (provider, signal) =>
      startOAuthLogin(context, provider, signal),
    startOAuthLink: (provider, signal) =>
      startOAuthLink(context, provider, signal),
    trip: tripSignal,
    cancelOAuthTrip,
    subscribeOAuthOutcome,
    resumeOAuthReturn: (code, state, error) => {
      resumeOAuthReturn(context, code, state, error)
    },
    bindOAuthTrip: () => bindOAuthTrip(context),
    armOAuthLink,
    peekOAuthLink,
    peekOAuthAccount,
    bindOAuthLinkReplay: (userId) => bindOAuthLinkReplay(context, userId),
  }
}
