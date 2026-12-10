// One-call connection factory: the single WebSocket every Hilos SPA opens, with
// every framework signal schema already merged, the action-error store
// attached, and the stale-build welcome wired to a reload. Lifted from every
// project's connection bootstrap (docs/agents/frontend/bootstrap-structure.md).
import { DATA_EXPORT_SIGNAL_SCHEMAS } from '../profile/dataExport.js'

import { BACKUP_SIGNAL_SCHEMAS } from '../protocol/backupSignals.js'
import {
  LOGS_KEYS_SIGNAL_SCHEMAS,
  LOGS_SETTINGS_SIGNAL_SCHEMAS,
  LOGS_OVERVIEW_SIGNAL_SCHEMAS,
  LOGS_SIGNAL_SCHEMAS,
  LOGS_VIEWER_SIGNAL_SCHEMAS,
  LOGS_WORKERS_SIGNAL_SCHEMAS,
} from '../protocol/logsSignals.js'
import { MAINTENANCE_STATE_SIGNAL_SCHEMAS } from '../protocol/maintenanceSignals.js'
import { STATUS_SIGNAL_SCHEMAS } from '../protocol/statusSignals.js'
import { AUTH_CONVERGE_SIGNAL_SCHEMAS } from '../auth/authConvergeSignals.js'
import { OAUTH_SIGNAL_SCHEMAS } from '../auth/oauthSignals.js'
import { PASSKEY_SIGNAL_SCHEMAS } from '../auth/passkeySignals.js'
import { browserValue } from '../browser/browserValue.js'
import { LANGUAGES_SIGNAL_SCHEMAS } from '../language/availableLanguages.js'
import { NOTIFICATION_SIGNAL_SCHEMAS } from '../notifications/notificationCenter.js'
import { NOTIFICATION_PREFERENCE_SIGNAL_SCHEMAS } from '../notifications/notificationPreferences.js'
import { LEGAL_AGREEMENTS_SIGNAL_SCHEMAS } from '../legal/legalAgreements.js'
import {
  LEGAL_ACCEPTANCES_SIGNAL_SCHEMAS,
  LEGAL_ACCEPTANCES_EXPORT_SIGNAL_SCHEMAS,
} from '../protocol/legalAcceptancesSignals.js'
import { ACCOUNT_STANDING_SIGNAL_SCHEMAS } from '../protocol/accountStandingSignals.js'
import { ACCOUNT_DELETION_SIGNAL_SCHEMAS } from '../profile/accountDeletion.js'
import { SECOND_FACTOR_SIGNAL_SCHEMAS } from '../profile/secondFactor.js'
import { PROFILE_PASSWORD_SIGNAL_SCHEMAS } from '../profile/signInMethods.js'
import { PROFILE_PHOTO_SIGNAL_SCHEMAS } from '../profile/profilePhoto.js'
import { SESSION_ROTATE_COOKIE_SUFFIX } from '../protocol/constants.js'
import { type ProjectSignalSchemas } from '../protocol/parseSignal.js'
import { SESSION_SIGNAL_SCHEMAS } from '../session/sessionScope.js'
import { GROUP_SIGNAL_SCHEMAS } from '../protocol/groupError.js'
import { PAGE_SIGNAL_SCHEMAS } from '../subscription/bindPageScope.js'
import { UPLOAD_SIGNAL_SCHEMAS } from '../uploads/uploadProtocol.js'
import { ActionErrorStore } from './ActionErrorStore.js'
import { ActionLifecycle } from './actionLifecycle.js'
import {
  HilosConnection,
  type SessionRotation,
  type WebSocketLike,
} from './HilosConnection.js'

/** Options for {@link createHilosConnection}. */
export interface CreateHilosConnectionOptions {
  /**
   * WebSocket endpoint. Defaults to the same-origin `/ws` route, which nginx
   * proxies in test and production, and the dev server proxies in local dev.
   * `url` allows overriding this for environments where the WebSocket lives on
   * a separate hostname (e.g. preview stacks).
   */
  url?: string
  /**
   * Extra project signal schemas, merged after the framework's own. Every signal
   * schema the framework declares is merged here; a project adds only the signal
   * types it declares itself, and most pass nothing. A framework schema left to
   * the project is a silent hang the day one project forgets it — the frame
   * arrives as an unknown signal and the surface waiting on it waits forever
   * (HIL-1150).
   */
  projectSchemas?: ProjectSignalSchemas
  /**
   * Handler for a welcome carrying a different build than the latched one — this
   * bundle is stale. Defaults to a full-page reload (wire-protocol.md
   * forced-refresh check).
   */
  onBuildMismatch?: () => void
  /**
   * Handler for protected mode lifting. Defaults to a full-page reload, and that
   * is not cosmetic: a full snapshot is sent once, on page_subscribe, and after
   * it the client only receives deltas — so a page that merely sat through the
   * freeze would keep pre-restore rows forever. The session, the runtime baseline
   * and even the build can all differ on the other side of a restore; reloading
   * is the only outcome that is honest about all of them at once.
   */
  onProtectedModeLift?: () => void
  /**
   * Handler for a session-token rotation (HIL-582). Defaults to writing the ticket into
   * the auxiliary cookie the master trades it back for on the reconnect that follows —
   * the connection starts that reconnect itself, so a handler that does not write the
   * cookie costs the session. Overridden only by tests, which have no document.
   */
  onSessionRotate?: (rotation: SessionRotation) => void
  /** Socket constructor seam; tests inject a mock. Default `new WebSocket(url)`. */
  webSocketFactory?: (url: string) => WebSocketLike
}

/** The connection plus the action-error store and the action lifecycle bound to it. */
export interface HilosConnectionBundle {
  connection: HilosConnection
  actionErrors: ActionErrorStore
  /** The requestId-correlated reply lifecycle: `actions.dispatch(...)` for tracked actions. */
  actions: ActionLifecycle
}

/** Seconds the auxiliary cookie lives: the ticket's own lifetime (PHP `SessionRotationTicket`). */
const ROTATE_COOKIE_MAX_AGE_SECONDS = 30

/**
 * Write the rotation ticket where the master reads it on the next handshake.
 *
 * Plain (not HttpOnly) because this is the one cookie the client itself has to write, and
 * short-lived because a ticket outliving the reconnect it was minted for protects nothing.
 * `SameSite=Strict` holds here — the page and socket stay on the same site even when they
 * run on separate hosts under a shared session cookie domain — and `Secure` follows the
 * page, so an https document never hands the ticket to a plain-http request.
 *
 * @param rotation Ticket to hand back, the cookie name to hand it back in, and the optional shared domain.
 */
function writeRotationCookie(rotation: SessionRotation): void {
  const domain =
    rotation.cookieDomain === undefined
      ? ''
      : `; Domain=${rotation.cookieDomain}`
  const secure = location.protocol === 'https:' ? '; Secure' : ''
  document.cookie =
    `${rotation.cookieName}=${rotation.ticket}` +
    `; Path=/; SameSite=Strict; Max-Age=${ROTATE_COOKIE_MAX_AGE_SECONDS}${domain}${secure}`
}

/**
 * The cookie above, declared so /privacy can erase it (`browser/browserValue.ts`).
 *
 * Its name is not a constant on either side: it derives from the session cookie
 * name this deployment chose, which the welcome frame announces — hence a key
 * built from the context rather than written out. A browser that has not been
 * welcomed yet names no cookie and the entry is skipped.
 *
 * Declared even though the ticket lives thirty seconds and the master clears it on
 * the handshake that spends it: an entry excused for being short-lived would be a
 * hole in the guard, which judges write sites and knows nothing of lifetimes.
 */
export const SESSION_ROTATE_BROWSER_VALUE = browserValue({
  store: 'cookie',
  key: (context) =>
    context.sessionCookieName === undefined
      ? undefined
      : `${context.sessionCookieName}${SESSION_ROTATE_COOKIE_SUFFIX}`,
  label: 'A one-time ticket for renewing the sign-in cookie',
})

/**
 * The same-origin `/ws` endpoint: `wss` under https, `ws` otherwise.
 *
 * Answers the empty string where there is no document to take an origin from.
 * This factory is called at module scope by a project's connection singleton, and
 * that singleton is imported — through the public pages that hand it to the
 * framework — by the server renderer that prerenders them at build time, where
 * `location` does not exist at all. Nothing there ever opens the connection, so
 * the empty string is unreachable in any run that would use it; a bare read of
 * `location`, on the other hand, takes the whole build down (HIL-839).
 *
 * @returns The same-origin endpoint, or the empty string with no document.
 */
function sameOriginWebSocketUrl(): string {
  if (typeof location === 'undefined') {
    return ''
  }

  const scheme = location.protocol === 'https:' ? 'wss' : 'ws'

  return `${scheme}://${location.host}/ws`
}

/**
 * Create the application's single Hilos connection with every framework signal
 * schema merged, an {@link ActionErrorStore} attached, and both forced-refresh checks
 * wired — the stale build and the lifting of protected mode. The connection is returned unopened — {@link bootHilos} (or the caller)
 * opens it once the subscriptions are bound.
 *
 * @param options Endpoint, extra schemas, reload handlers, socket seam.
 */
export function createHilosConnection(
  options: CreateHilosConnectionOptions = {},
): HilosConnectionBundle {
  const connection = new HilosConnection({
    url: options.url ?? sameOriginWebSocketUrl(),
    projectSchemas: {
      ...SESSION_SIGNAL_SCHEMAS,
      ...PAGE_SIGNAL_SCHEMAS,
      ...GROUP_SIGNAL_SCHEMAS,
      ...BACKUP_SIGNAL_SCHEMAS,
      ...STATUS_SIGNAL_SCHEMAS,
      ...LOGS_SIGNAL_SCHEMAS,
      ...LOGS_KEYS_SIGNAL_SCHEMAS,
      ...LOGS_OVERVIEW_SIGNAL_SCHEMAS,
      ...MAINTENANCE_STATE_SIGNAL_SCHEMAS,
      ...LOGS_SETTINGS_SIGNAL_SCHEMAS,
      ...LOGS_VIEWER_SIGNAL_SCHEMAS,
      ...LOGS_WORKERS_SIGNAL_SCHEMAS,
      ...NOTIFICATION_SIGNAL_SCHEMAS,
      ...LANGUAGES_SIGNAL_SCHEMAS,
      ...NOTIFICATION_PREFERENCE_SIGNAL_SCHEMAS,
      ...SECOND_FACTOR_SIGNAL_SCHEMAS,
      ...ACCOUNT_DELETION_SIGNAL_SCHEMAS,
      ...LEGAL_AGREEMENTS_SIGNAL_SCHEMAS,
      ...LEGAL_ACCEPTANCES_SIGNAL_SCHEMAS,
      ...LEGAL_ACCEPTANCES_EXPORT_SIGNAL_SCHEMAS,
      ...ACCOUNT_STANDING_SIGNAL_SCHEMAS,
      ...DATA_EXPORT_SIGNAL_SCHEMAS,
      ...PROFILE_PASSWORD_SIGNAL_SCHEMAS,
      ...PROFILE_PHOTO_SIGNAL_SCHEMAS,
      ...UPLOAD_SIGNAL_SCHEMAS,
      ...AUTH_CONVERGE_SIGNAL_SCHEMAS,
      ...OAUTH_SIGNAL_SCHEMAS,
      ...PASSKEY_SIGNAL_SCHEMAS,
      ...options.projectSchemas,
    },
    webSocketFactory: options.webSocketFactory,
  })
  const actionErrors = new ActionErrorStore(connection)
  const actions = new ActionLifecycle(connection)
  connection.on(
    'buildMismatch',
    options.onBuildMismatch ??
      (() => {
        location.reload()
      }),
  )
  const onLift =
    options.onProtectedModeLift ??
    (() => {
      location.reload()
    })
  connection.on('sessionRotate', options.onSessionRotate ?? writeRotationCookie)
  connection.on('protectedMode', (status) => {
    // The mode is over when it locks nobody out AND has no window left open. Both
    // halves are needed, because an admitted verifier is told "not locked out" in the
    // same words a lift uses — `acceptsPass` is the row's own bit and is what keeps
    // that verifier from being reloaded out of the window it was let into. Once the
    // mode really is over there is no catch-up snapshot, so the document has to come
    // back from the server; a pushed frame brings that news, and for a tab that was
    // disconnected at the time, the welcome of the socket that comes back does.
    if (!status.active && !status.acceptsPass) {
      onLift()
    }
  })

  return { connection, actionErrors, actions }
}
