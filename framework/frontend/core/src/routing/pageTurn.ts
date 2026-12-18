// The page turn: one counter per tab that moves whenever the page its windows
// were opened for is no longer the page on screen. Three things turn it — the
// tab leaves the page (another address, the same page under other params,
// Back/Forward), the person behind the session changes (a sign-in, a sign-out,
// a takeover starting or stopping, in this tab or another), and the session of
// the tab is replaced by another (a new key in this tab, and the other tabs of
// the same browser told so). A window remembers the counter it opened on and
// closes once it has moved; the rest of the page is not rebuilt. Not a turn: a
// server move of the same record to another address (page_moved), a reconnect
// in the same session, a page waiting for its answer, a refreshed tab — which
// starts from zero anyway.

import {
  isProjectSignalFromCurrentSocket,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../protocol/constants.js'
import {
  sessionHandshakeHeard,
  sessionUserId,
  type SessionScopeOptions,
} from '../session/sessionScope.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import {
  createSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../state/signal.js'
import { type HilosRouter } from './HilosRouter.js'

/**
 * Why the page turned: the tab left it, the person behind the session changed,
 * or the session was replaced by another.
 */
export type HilosPageTurnReason = 'leave' | 'person' | 'session'

/** The page-turn counter as a window reads it. */
export interface HilosPageTurn {
  /** How many times the page has turned; a window compares it with the count it opened on. */
  readonly count: number
  /** Why the page turned last; null until it first does. */
  readonly reason: HilosPageTurnReason | null
}

/**
 * The channel the tabs of one browser tell each other about a new session on.
 * Its message carries nothing — the ticket of the new key never leaves the tab
 * that received it — and it reaches only the tabs of the same browser, which
 * share the session through its cookie.
 */
export const HILOS_SESSION_TURN_CHANNEL = 'hilos.session-turn'

const turn = createSignal<HilosPageTurn>({ count: 0, reason: null })

/**
 * The page-turn counter of this tab: zero with no reason until the page first
 * turns, then moved by one on every turn {@link bindPageTurn} hears.
 */
export const hilosPageTurn: ReadonlySignal<HilosPageTurn> = turn

// The binding in force: the counter is one per tab, so a second bind replaces it.
let boundRelease: Unsubscribe | null = null

/** @param reason Why the page turns now. */
function turnPage(reason: HilosPageTurnReason): void {
  turn.set({ count: turn.get().count + 1, reason })
}

/**
 * Follow what turns the page of this tab and move {@link hilosPageTurn}.
 *
 * - `'leave'`: every leave the navigator announces (`onLeave`) — a navigation,
 *   Back/Forward, a rewrite onto another page; a rewrite that stays on the same
 *   found page (page_moved) and a reconnect's re-subscribe announce none.
 * - `'person'`: a session answer naming another person than the answer before
 *   it. The first answer the tab hears only settles who it is, and a reconnect
 *   in the same session names the same person again, so neither is a turn.
 * - `'session'`: the session key rotated on this connection, or another tab of
 *   this browser says its key did. The tab that receives the rotation tells the
 *   others over {@link HILOS_SESSION_TURN_CHANNEL}. A sign-in or a sign-out is
 *   both: the server sends the rotation right behind the answer that names the
 *   new person, and that tab turns once, for the person — a second turn would
 *   close the window the same entrance raised. The other tabs of the session
 *   hear a sign-out's person before the word of its rotation and turn once for
 *   it the same way; a sign-in's person reaches them only on the reconnect the
 *   rotation causes, after the word, so a window that answer raises comes after
 *   both turns, and that answer, the same exchange, glues no later word — nor
 *   does the person of an exit any tab hears after its word. A rotation with the
 *   person unchanged — a guest's lapsed session replaced by a new one — turns on
 *   its own.
 *
 * Bind it after `bindSessionScope` — this reads the person that binding
 * ingested from the same answer — and before the navigator starts and the
 * socket opens, so no leave and no answer passes unheard.
 *
 * @param router The navigator whose leaves turn the page.
 * @param scopes The application's scope-partitioned stores.
 * @param connection The application's Hilos connection.
 * @param options Current-user slot override.
 * @returns Unbind: stops following and closes the channel to the other tabs.
 */
export function bindPageTurn(
  router: HilosRouter,
  scopes: ScopeManager,
  connection: HilosConnection,
  options: SessionScopeOptions = {},
): Unsubscribe {
  boundRelease?.()
  const userId = sessionUserId(scopes, options)
  // The person the last answer named; undefined until the first answer.
  let settled = sessionHandshakeHeard(scopes).get() ? userId.get() : undefined
  // Whether the last answer named another person before the rotation of its
  // exchange: that rotation — this tab's own, or another tab's told over the
  // channel — is the same entrance or exit, already turned.
  let personTurned = false
  // Whether a rotation turned since the last answer: the answer that follows
  // is the reconnect it causes, the same exchange, so the person it names
  // leaves no rotation to glue.
  let sessionTurned = false
  /** Turn for a new session, unless it is the person change just turned. */
  const turnForSession = (): void => {
    if (personTurned) {
      personTurned = false

      return
    }
    sessionTurned = true
    turnPage('session')
  }
  const channel =
    typeof BroadcastChannel === 'function'
      ? new BroadcastChannel(HILOS_SESSION_TURN_CHANNEL)
      : null
  channel?.addEventListener('message', turnForSession)
  const stops: Unsubscribe[] = [
    router.onLeave(() => {
      turnPage('leave')
    }),
    connection.on('projectSignal', (signal) => {
      if (
        signal.type !== SIGNAL_HANDSHAKE_RESPONSE ||
        !isProjectSignalFromCurrentSocket(signal)
      ) {
        return
      }
      const person = userId.get()
      const changed = settled !== undefined && person !== settled
      settled = person
      personTurned = changed && !sessionTurned
      sessionTurned = false
      if (changed) {
        turnPage('person')
      }
    }),
    connection.on('sessionRotate', () => {
      channel?.postMessage(null)
      turnForSession()
    }),
  ]
  const release = (): void => {
    for (const stop of stops.splice(0)) {
      stop()
    }
    channel?.removeEventListener('message', turnForSession)
    channel?.close()
    if (boundRelease === release) {
      boundRelease = null
    }
  }
  boundRelease = release

  return release
}
