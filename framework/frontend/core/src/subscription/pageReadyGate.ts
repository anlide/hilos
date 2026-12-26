// The page-ready gate (HIL-607) holds page-scoped actions and legacy auth
// returns before they dispatch. An auth return — /auth/magic, /auth/callback — is
// entered by a full browser load, so the app mounts the relay view in the same
// tick `bootHilos` calls `connect()`: the socket is not open yet, `send()` drops
// the frame rather than queueing it (a new socket is a fresh protocol exchange),
// and the dispatch rejects as `disconnected` before the server has heard of the
// click at all.
//
// What is waited on is the PAGE'S first answer, not the handshake. A relay's
// dispatch is an action, and an action is routed by the backend through the
// connection's page subscription — so the readiness that matters is the one the
// subscription itself reports. Gating on the handshake looked equivalent only
// because the page_subscribe happens to leave first (the latch resolves on a
// microtask while `releaseOnSession` runs synchronously); that is an ordering
// coincidence, and this gate does not rest on it.
//
// No timeout lives here. A gate that gave up on its own would turn a slow
// connection into a silent failure at a depth that cannot say what to do next;
// the relay screen that shows the spinner owns the retry, and ends the wait on
// the connection's own verdict that the server cannot be reached
// ({@link whenPageReadyOrUnreachable}, HIL-1044).
//
// An auth return path is the exception to "wait for a page answer". It matches
// no page, so the navigator subscribes nobody and no page answer will arrive.
// The confirms it dispatches are agent actions: they route with no page
// subscription at all ({@link openPageReady}). What they still cannot outrun is
// the session. Boot opens this latch on its known return paths once it prepares
// the session response. A verified OAuth relay waits for the current prepared
// session independently, since its configured return path may be a route miss.
// The welcome and `connected` precede that session.

import {
  hasCurrentSessionAnswer,
  isCurrentProjectSignal,
  isProjectSignalFromCurrentSocket,
  isReplayedProjectSignal,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../protocol/constants.js'

/**
 * Whether the connection can carry a relay dispatch. A page answer latches it
 * ({@link bindPageReady}); an auth return path, which subscribes nobody, is
 * latched by {@link openPageReady} when the session answers. Read by
 * {@link whenPageReady}.
 *
 * Module scope, because the two ends are two different callers — the boot
 * sequence latches, a relay view mounted later waits — and a per-closure copy
 * would leave each of them holding its own memory of an arrival only one saw.
 */
let pageReady = false

/** Resolvers parked by {@link whenPageReady} before the first answer landed. */
const pageReadyWaiters = new Set<() => void>()

/** Open the latch and release everyone parked on it. A second call changes nothing. */
function openLatch(): void {
  if (pageReady) {
    return
  }
  pageReady = true
  for (const ready of pageReadyWaiters) {
    ready()
  }
}

/**
 * Latch the page-ready state from the page subscription's first answer, so a
 * cold-loaded relay route can hold its dispatch until the connection can carry
 * one. Register once at boot, before the socket opens, so the first answer is
 * never missed; the latch stays set across a later reconnect, whose re-subscribe
 * is a refresh of a page already answered rather than a fresh wait. A no-op for
 * every other signal. Returns an unsubscribe.
 *
 * A subscription ERROR latches too, and deliberately: it says the round trip
 * completed and the backend judged the page, which is exactly what a dispatch
 * needs to know. Waiting on a clean answer instead would hang a relay forever on
 * a page the visitor is not allowed to see — a worse outcome than dispatching
 * and being told no.
 *
 * The two signal names are the framework's own page-protocol constants, the same
 * ones {@link bindPageScope} routes into the page scope: this is that arrival
 * read for a second purpose, not a second name that happens to match.
 *
 * @param connection The application's Hilos connection.
 * @returns Unsubscribe for the registered signal handler.
 */
export function bindPageReady(connection: HilosConnection): () => void {
  return connection.on('projectSignal', (signal) => {
    if (
      signal.type !== SIGNAL_TYPE_PAGE_RESPONSE &&
      signal.type !== SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR
    ) {
      return
    }
    if (
      isCurrentProjectSignal(signal) &&
      isProjectSignalFromCurrentSocket(signal)
    ) {
      openLatch()
    }
  })
}

/**
 * Open the latch when no page answer is coming.
 *
 * An auth return path subscribes nobody, so {@link bindPageReady} never fires.
 * Boot calls this once the session response has landed on such a path: the
 * confirm, the cancel link and the provider callback are agent actions and
 * route without a page, and the session response is when that frame can leave.
 * A page that will answer must not use this — its own response is the latch.
 */
export function openPageReady(): void {
  openLatch()
}

/**
 * Resolve once this connection can carry a relay dispatch. Resolves immediately
 * when it already can; otherwise parks until {@link bindPageReady} or
 * {@link openPageReady} opens the latch. A connection that never answers leaves
 * this pending — the relay screen's own timeout is what keeps its spinner from
 * wedging.
 *
 * @param signal An optional cancellation of the caller's wait.
 * @returns A promise that settles when the page is first answered or the wait is canceled.
 */
export function whenPageReady(signal?: AbortSignal): Promise<void> {
  if (pageReady || signal?.aborted) {
    return Promise.resolve()
  }

  return new Promise<void>((resolve) => {
    const settle = (): void => {
      pageReadyWaiters.delete(settle)
      signal?.removeEventListener('abort', settle)
      resolve()
    }
    pageReadyWaiters.add(settle)
    signal?.addEventListener('abort', settle, { once: true })
  })
}

/**
 * Resolve `true` once a page subscription on this connection has answered, or
 * `false` once the connection says the server cannot be reached (HIL-1044) - its
 * own verdict that the repair is dragging (HIL-831), or a connection that gave up.
 *
 * The relay screens' way to wait without a clock of their own: {@link whenPageReady}
 * parks for as long as it takes by design, and what ends a wait nobody will answer
 * is the network being out of reach, which the connection already judges for the
 * whole framework.
 *
 * @param connection The application's Hilos connection.
 * @param signal An optional cancellation of the caller's wait.
 * @returns Whether the connection can carry a dispatch.
 */
export function whenPageReadyOrUnreachable(
  connection: HilosConnection,
  signal?: AbortSignal,
): Promise<boolean> {
  return waitForReadiness(connection, whenPageReady, signal)
}

/**
 * Wait for the prepared session on the current socket for an action with no
 * page subscription, including one mounted on a configured return path.
 *
 * @param connection The connection carrying the action.
 * @param signal Cancels the wait when the caller leaves.
 * @returns Whether the session answered before cancellation or network failure.
 */
export function whenSessionReadyOrUnreachable(
  connection: HilosConnection,
  signal: AbortSignal,
): Promise<boolean> {
  return waitForReadiness(
    connection,
    (waiting) => {
      if (hasCurrentSessionAnswer(connection)) {
        return Promise.resolve()
      }

      return new Promise<void>((resolve) => {
        const settle = (): void => {
          stopAnswer()
          waiting.removeEventListener('abort', settle)
          resolve()
        }
        const stopAnswer = connection.on('projectSignal', (answer) => {
          if (
            answer.type === SIGNAL_HANDSHAKE_RESPONSE &&
            !isReplayedProjectSignal(answer)
          ) {
            // Boot applies the session on the same signal.
            queueMicrotask(() => {
              if (!waiting.aborted && hasCurrentSessionAnswer(connection)) {
                settle()
              }
            })
          }
        })
        waiting.addEventListener('abort', settle, { once: true })
      })
    },
    signal,
  )
}

function waitForReadiness(
  connection: HilosConnection,
  whenReady: (signal: AbortSignal) => Promise<void>,
  signal?: AbortSignal,
): Promise<boolean> {
  if (
    signal?.aborted ||
    connection.reconnectDragging ||
    connection.state === 'disconnected'
  ) {
    return Promise.resolve(false)
  }

  return new Promise<boolean>((resolve) => {
    const readiness = new AbortController()
    let settled = false
    const settle = (canCarry: boolean): void => {
      if (settled) {
        return
      }
      settled = true
      stopDragging()
      stopState()
      signal?.removeEventListener('abort', cancel)
      readiness.abort()
      resolve(canCarry)
    }
    const cancel = (): void => settle(false)
    const stopDragging = connection.on('reconnectDragging', (dragging) => {
      if (dragging) {
        settle(false)
      }
    })
    const stopState = connection.on('state', (state) => {
      if (state === 'disconnected') {
        settle(false)
      }
    })
    signal?.addEventListener('abort', cancel, { once: true })
    void whenReady(readiness.signal).then(() => {
      settle(true)
    })
  })
}
