// The Connection state machine of core-and-connection.md: transport liveness
// only (`connecting → connected → reconnecting → disconnected`), with
// exponential-backoff-plus-jitter reconnect and the text-ping keepalive.
// Authentication and authorization are separate machines and do not live here.
import {
  FIELD_ACTION,
  FIELD_DATA,
  FIELD_ENTRY_KEY,
  FIELD_FACETS,
  FIELD_FILTER,
  FIELD_GROUP,
  FIELD_LIMIT,
  FIELD_PAGE,
  FIELD_REFERRER_DOMAIN,
  FIELD_RENDERED,
  FIELD_ROW_KEY,
  FIELD_REQUEST_ID,
  FIELD_SORT,
  FIELD_TABLE_KEY,
  FIELD_TYPE,
  FIELD_UTM_CAMPAIGN,
  FIELD_UTM_CONTENT,
  FIELD_UTM_MEDIUM,
  FIELD_UTM_SOURCE,
  FIELD_UTM_TERM,
  KEEPALIVE_TEXT_PING,
  PROTECTED_MODE_PASS_PARAM,
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ANALYTICS_ENTRY,
  SIGNAL_TYPE_GROUP_SUBSCRIBE,
  SIGNAL_TYPE_GROUP_UNSUBSCRIBE,
  SIGNAL_TYPE_PAGE_MOVED,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_TABLE_FACETS,
  SIGNAL_TYPE_TABLE_RENDERED,
  SIGNAL_TYPE_TABLE_ROW_FOCUS,
  SIGNAL_TYPE_TABLE_VIEWPORT,
  SESSION_ROTATE_COOKIE_SUFFIX,
  SIGNAL_HANDSHAKE_RESPONSE,
} from '../protocol/constants.js'
import { assertNever } from '../protocol/assertNever.js'
import {
  parseSignalValue,
  type ActionErrorSignal,
  type ActionSuccessSignal,
  type ConnectionMoveSignal,
  type HandshakeSignal,
  type PageResubscribeSignal,
  type ParsedSignal,
  type ParseFailure,
  type ProjectSignal,
  type ProjectSignalSchemas,
  type ProtectedModeSignal,
  type SessionRotateSignal,
  type TableProgressSignal,
  type TableBulkReportSignal,
  type TableViewportAnnounceSignal,
  type TableViewportUnannounceSignal,
  type TableViewportAppendSignal,
  type TableViewportOwnCreateSignal,
  type TableFacetCountsSignal,
  type TableViewportCountSignal,
  type TableViewportDeltaSignal,
  type TableWindowSignal,
  type TableWindowRefusedSignal,
  type TableViewportFrozenSignal,
  type UnknownSignal,
} from '../protocol/parseSignal.js'
import { unpackSignalFrames } from '../protocol/delivery.js'
import { type PageMoved } from '../protocol/pageMoved.js'
import { type PageSubscriptionError } from '../protocol/pageError.js'
import { type PageResponseWire } from '../protocol/scopePayload.js'
import { HilosPages } from '../routing/hilosPages.js'
import {
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  sameWindowDescriptor,
  snapshotWindowDescriptor,
  type TableWindowApplication,
} from '../table/tableWindowApplication.js'
import { tableWindowWireAddress } from '../table/tableWindowWireAddress.js'
import {
  isSameProtectedModeStatus,
  PROTECTED_MODE_INACTIVE,
  type ProtectedModeStatus,
} from '../protocol/protectedMode.js'
import {
  RT_STALENESS_FRESH,
  type RtStalenessStatus,
} from '../protocol/rtStaleness.js'
import {
  normalizeCampaignLabel,
  normalizeReferrerDomain,
} from './analyticsEntry.js'
import {
  computeBackoffDelay,
  DEFAULT_RECONNECT_OPTIONS,
  type ReconnectOptions,
} from './backoff.js'
import {
  readProtectedModeHint,
  writeProtectedModeHint,
} from './maintenanceHint.js'
import {
  readStoredProtectedModePass,
  writeStoredProtectedModePass,
} from './protectedModePass.js'
import { isReconnectDragging } from './reconnectDragging.js'
import { Emitter } from './events.js'
import { subscribeSignal, type ReadonlySignal } from '../state/signal.js'
import { type TablePresentationChange } from '../table/tableViewportGeometry.js'
import { readBrowserTimeZone } from '../timeZone/timeZoneBrowser.js'

export type ConnectionState =
  'connecting' | 'connected' | 'reconnecting' | 'disconnected'

/**
 * The place in a table's own order a window is taken from: the value it carries in every
 * column that order is settled by. It names a position rather than a row, so the row it
 * was read from may be gone by the next window and the window still continues from the
 * same place. Its shape belongs to the server; a client only ever echoes one back.
 */
export type TableAnchor = Readonly<Record<string, unknown>>

/** Which side of the anchor a window is taken from, and which edge a null anchor means. */
export type TableAnchorDirection = 'after' | 'before'

/**
 * The window a connection requests for one table: an open filter map the table
 * resolves, an optional order, the window size, and where the window sits. Sent over
 * {@link HilosConnection.sendTableViewport}.
 *
 * The order is the list of its components in the sequence they apply — one of them for
 * a click on a column header, more for an order the table declared.
 *
 * The window is addressed one of two ways and the frame carries one of them. Paging
 * names an anchor and the side to run to, and costs the same at any depth. A jump to a
 * numbered page names the page, because a page nobody has shown has no anchor yet.
 */
export interface TableViewportDescriptor {
  /** Correlation for an outbound window request only; never a held descriptor. */
  readonly requestId?: string
  readonly filter: Record<string, unknown>
  readonly sort:
    | readonly {
        readonly field: string
        readonly direction: 'asc' | 'desc'
      }[]
    | null
  readonly limit: number
  readonly anchor: TableAnchor | null
  readonly anchorDirection: TableAnchorDirection
  readonly pageIndex: number | null
  /**
   * The options of the table's filters whose counts it asked for, by filter key —
   * carried when a page subscribe reports the window, so a tab coming back after a
   * broken socket gets its counts again. Absent when it asked for none.
   */
  readonly facets?: Readonly<Record<string, readonly unknown[]>>
  /**
   * The fields inside the row slots the table draws, so the server compares a changed
   * row by those alone and sends nothing when none of them moved (tableRendered.ts).
   * Absent when the table declares no columns, and then the server compares the whole
   * row.
   */
  readonly rendered?: readonly string[]
}

/** Data-free controls for a replacement mount of the same live subscription. */
export interface TableWindowContinuation {
  readonly current: TableViewportDescriptor
  readonly opening: TableViewportDescriptor
}

/** One existing registration, with metadata while its page awaits a new verdict. */
interface TableWindowRegistration {
  source?: TableWindowDescriptorSource
  continuation?: TableWindowContinuation
  onSuperseded?: () => void
}

/** The Service keys controls captured when the page subscribe was sent. */
export interface PageSubscriptionAttempt {
  readonly serviceKeys?: {
    readonly reported?: TableViewportDescriptor
    readonly opening?: TableViewportDescriptor
    readonly isOpening: () => boolean
  }
}

/** The last successful tracked send that may still change the installed window. */
interface ServiceKeysViewportRequest {
  readonly id: string
  readonly descriptor: TableViewportDescriptor
  readonly supersededDifferentControls: boolean
  readonly isCurrent: () => boolean
}

type TableWindowSnapshot = Pick<
  TableWindowSignal['data'],
  | 'rows'
  | 'totalCount'
  | 'totalExact'
  | 'firstAnchor'
  | 'lastAnchor'
  | 'limit'
  | 'rowsBefore'
  | 'hasRowsBefore'
  | 'hasRowsAfter'
  | 'sort'
>

/** One result based on the current Service keys section of a full page answer. */
export interface RetainedTableWindow {
  readonly answer: ProjectSignal
  /** Null is a cold refusal. Undefined means the request is unknown. */
  readonly descriptor: TableViewportDescriptor | null | undefined
  readonly opening?: Pick<TableViewportDescriptor, 'sort' | 'limit'>
  readonly applied?: Pick<TableViewportDescriptor, 'filter' | 'sort' | 'limit'>
  readonly window?: TableWindowSnapshot
  readonly status:
    | { readonly kind: 'ready' }
    | { readonly kind: 'frozen'; readonly since: number }
    | { readonly kind: 'refused'; readonly errorCode: string }
    | { readonly kind: 'awaitingWindow' }
}

interface PageWindowReceivers {
  /** Unconfirmed: a request in flight may have moved the server off the result's controls. */
  answer(
    signal: ProjectSignal,
    isCurrent: () => boolean,
    result?: RetainedTableWindow,
    unconfirmed?: boolean,
  ): void
  window(
    signal: TableWindowSignal,
    application: TableWindowApplication,
    accepted: () => void,
    retained?: RetainedTableWindow,
  ): void
  refusal(
    signal: TableWindowRefusedSignal,
    isCurrent: () => boolean,
    accepted?: () => void,
    retained?: RetainedTableWindow,
  ): void
  frozen(signal: TableViewportFrozenSignal): void
}
/**
 * Something holding a table window that can say what window it is holding.
 *
 * Implemented by the table's own controller and asked at the moment a page subscribe goes
 * out, so what the frame reports is the window as it is then rather than as it was when the
 * table mounted.
 */
export interface TableWindowDescriptorSource {
  /** Report the held window, or the opening controls for a new mount. */
  descriptor(opening?: boolean): TableViewportDescriptor | null
  /** Carry known controls, without row data, across an access wait. */
  retainWindow?(): TableWindowContinuation | null
  /** Restore the same subscription's controls before its answer is replayed. */
  restoreWindow?(continuation: TableWindowContinuation): void
  /** End the local request epoch on disconnect, departure or re-subscribe. */
  resetWindowRequests?(): void
  /** Capture the live presentation before a synchronous store publication. */
  withPresentationUpdate?<T>(
    change: TablePresentationChange,
    update: () => T,
  ): T
}

/**
 * The slice of the WebSocket API the core touches. Method-style members keep
 * the browser `WebSocket` structurally assignable, and a test mock only has to
 * implement these three. `send` carries both the text protocol and the binary
 * `frame_binary` upload frames, mirroring the browser `send` overload.
 */
export interface WebSocketLike {
  readonly bufferedAmount?: number
  /** Native WebSocket state, when exposed by the transport. */
  readonly readyState?: number
  send(data: string | ArrayBuffer | Blob): void
  close(code?: number, reason?: string): void
  addEventListener(
    type: 'open' | 'message' | 'close' | 'error',
    listener: (event: { data?: unknown }) => void,
  ): void
}

// WebSocket.OPEN in runtimes that provide a global WebSocket constructor.
const WEB_SOCKET_OPEN = 1

/**
 * A session-token rotation waiting for its cookie: the one-time ticket, the name of
 * the cookie to put it in, and the optional shared cookie domain when the session
 * spans separate page and socket hosts. Both name and domain come from the welcome
 * frame because they are deployment configuration rather than constants.
 */
export interface SessionRotation {
  ticket: string
  cookieName: string
  cookieDomain?: string
}

/** Build-version mismatch detected on a welcome frame (wire-protocol.md forced-refresh check). */
export interface BuildMismatch {
  expected: string
  received: string
}

export interface HilosConnectionEventMap extends Record<string, unknown> {
  /** Connection machine transition. */
  state: ConnectionState
  /** Every successfully parsed signal, known or unknown. */
  signal: ParsedSignal
  /** The framework welcome frame. */
  handshake: HandshakeSignal
  /** A framework action-success frame (`action_success`): the committed action and its correlating requestId. */
  actionSuccess: ActionSuccessSignal
  /** A framework action-failure frame (`action_error`): the failed action, its reason, and its correlating requestId. */
  actionError: ActionErrorSignal
  /** Welcome carried a different build than expected — the consumer forces the refresh. */
  buildMismatch: BuildMismatch
  /**
   * Protected mode was announced. A pushed `protected_mode` frame always emits,
   * because the daemon sends it exactly on a phase transition; a welcome frame
   * emits only when it changes the state it re-announces. Either way an
   * `active: false` payload means the freeze just lifted — which is what the
   * consumer reloads on (there is no catch-up snapshot; see createHilosConnection).
   */
  protectedMode: ProtectedModeStatus
  /**
   * Whether anything the open page reads is a frozen replica, and since when
   * (HIL-711). Emitted on every `rt_staleness` frame, and a frame arrives on
   * every page subscription too — so a tab that opened during a break is told,
   * although nothing moved while it was opening.
   */
  rtStaleness: RtStalenessStatus
  /**
   * Whether the repair under way has been going on long enough that the backoff
   * pauses have reached their ceiling (HIL-831). Emitted only when the answer
   * changes — the retries themselves go on forever, and an event per attempt
   * would too.
   */
  reconnectDragging: boolean
  /**
   * The first frame is no longer held back: whatever the shell draws now, it
   * draws with the server's answer in hand (or with the fail-open verdict of a
   * dropped socket or the deadline). Only ever emitted `false` — the hold, when
   * there is one, is already up before anyone can subscribe, and is read off
   * {@link HilosConnection.firstFrameHeld}.
   */
  firstFrameHold: boolean
  /**
   * The session token was rotated by a login on THIS connection, and the browser
   * has to trade the carried ticket for its new cookie (HIL-582). The consumer
   * writes the auxiliary cookie named here; the connection then reconnects by
   * itself — that reconnect is what spends the ticket — once the replies it still
   * owes have arrived, so the login's own answer is not dropped with the socket.
   */
  sessionRotate: SessionRotation
  /** The source master asks this live page to register with its new serving leader. */
  pageResubscribe: PageResubscribeSignal
  /** A signal validated against a project-declared schema. */
  projectSignal: ProjectSignal
  /** A table window snapshot reply (`table_window`): the rows in the requested window. */
  tableWindow: TableWindowSignal
  /** A table window refusal (`table_window_refused`): the server could not build this table's window. */
  tableWindowRefused: TableWindowRefusedSignal
  /** A table window freeze (`table_viewport_frozen`): this table's window stopped receiving its live changes. */
  tableViewportFrozen: TableViewportFrozenSignal
  /** A live table pending change (`table_viewport_delta`): scoped to the connection's window. */
  tableViewportDelta: TableViewportDeltaSignal
  /** A live table count update (`table_viewport_count`): the new total/page count for the window. */
  tableViewportCount: TableViewportCountSignal
  /** Counts beside the options of a table's filters (`table_facet_counts`): laid over the ones held, filter by filter. */
  tableFacetCounts: TableFacetCountsSignal
  /** A live table tail append (`table_viewport_append`): a new row added at the window's end. */
  tableViewportAppend: TableViewportAppendSignal
  /** The receiver's own new row (`table_viewport_own_create`), already placed at its index. */
  tableViewportOwnCreate: TableViewportOwnCreateSignal
  /** Word of a row the window has not shown, created or edited into it (`table_viewport_announce`): its key and its place. */
  tableViewportAnnounce: TableViewportAnnounceSignal
  /** Word that an announced row left the set (`table_viewport_unannounce`): its key alone. */
  tableViewportUnannounce: TableViewportUnannounceSignal
  /** A bar of work running on a table (`table_progress`): where it is drawn, whose work it is, how far along. */
  tableProgress: TableProgressSignal
  /** How a bulk run judged the rows it reached (`table_bulk_report`): how many it changed, and the ones it left by name. */
  tableBulkReport: TableBulkReportSignal
  /** A signal the core has no concrete schema for; tolerated and observable. */
  unknownSignal: UnknownSignal
  /** A frame that violated the envelope contract; reported, never fatal. */
  parseFailure: ParseFailure
}

export interface HilosConnectionOptions {
  /** WebSocket endpoint, e.g. `wss://host/ws`. */
  url: string
  /** Socket constructor seam; tests inject a mock. Default `new WebSocket(url)`. */
  webSocketFactory?: (url: string) => WebSocketLike
  reconnect?: ReconnectOptions
  /** Keepalive period for the text ping. Default 40000. */
  keepaliveIntervalMs?: number
  /**
   * Build the client expects in the welcome. When unset, the first welcome's
   * build is latched and later welcomes are compared against it.
   */
  expectedBuild?: string
  /** Project-declared concrete signal schemas for the parse boundary. */
  projectSchemas?: ProjectSignalSchemas
  /** Uniform `[0, 1)` source for reconnect jitter; injectable for tests. */
  random?: () => number
}

const DEFAULT_KEEPALIVE_INTERVAL_MS = 40000

/**
 * How long a rotation waits for the replies the socket is still owed before it
 * reconnects anyway. Comfortably inside the ticket's own thirty seconds, and past any
 * reply the backend is going to send: the action lifecycle gives up on one long before.
 */
const ROTATION_REPLY_GRACE_MS = 10000

/**
 * How long the first frame waits for the welcome that decides what to draw.
 *
 * A backstop, not a budget: the hold is normally released by the welcome itself,
 * which on a reachable node arrives in a fraction of this. It is what makes a
 * hint that can only be set — never expired, and unsettable by the server —
 * safe to act on: the worst a stale one can cost is this wait.
 */
const FIRST_FRAME_HOLD_TIMEOUT_MS = 1500

/**
 * The socket url parameter that names the zone this browser runs in.
 *
 * Reserved: the connection owns it on every socket it opens, so a copy already
 * standing in the configured url is replaced, never sent beside the current one.
 */
const BROWSER_TIME_ZONE_PARAM = 'browserTimeZone'

/**
 * The name prefix that marks a project signal as a page's own state frame.
 *
 * What rides under this prefix is the WHOLE state of the page, never a delta:
 * a buffered frame is replayed to a listener that registered late, and a
 * replayed delta would double what was already delivered. The counter-example
 * is `'logs_lines_appended'` of the log viewer, which appends to what the view
 * already holds and therefore has no right to this name.
 *
 * The framework's own `page_response` is buffered beside them under one condition,
 * and the condition is what keeps the rule above true of it. That name carries two
 * different frames: the answer to a subscription, which is whole state, and a live
 * flush, which is a delta of changed rows and removed keys. Only the first of them
 * builds the windows of the page's tables — or refuses them — so a `windows` or
 * `refusedWindows` section is exactly the mark of the whole-state one, and buffering
 * by that mark keeps a delta out of the buffer while keeping the answer in it.
 *
 * It has to be buffered at all since HIL-642, because the first window of every table
 * rides in that answer and a table's binder registers when its view mounts — which is
 * after the answer that carries its rows (or the refusal of them) has already arrived.
 */
export const PAGE_FRAME_PREFIX = 'subscription_page_'

/**
 * Whether a `page_response` is the answer that opened this page's table windows
 * or refused them.
 *
 * The one frame of that name a late listener has to be given, and the one that is whole
 * state rather than a delta. The two are the same frame for a reason and not by luck: the
 * windows (and the refusals) are built where the page's whole answer is assembled, and a
 * live flush has none to carry. A table's view mounts after that answer, so the answer
 * that opened windows or refused them has to be held for it.
 *
 * @param data The frame's payload as the parse boundary left it.
 * @return Whether the frame carries a windows or refusedWindows section.
 */
function opensTableWindows(data: unknown): boolean {
  const payload = (
    data as {
      payload?: { windows?: unknown; refusedWindows?: unknown }
    } | null
  )?.payload

  return (
    hasNamedSection(payload?.windows) ||
    hasNamedSection(payload?.refusedWindows)
  )
}

/** True when a page-answer section is a non-empty object of table keys. */
function hasNamedSection(section: unknown): boolean {
  return (
    typeof section === 'object' &&
    section !== null &&
    Object.keys(section).length > 0
  )
}

/** The socket that was carrying an effect before it could call user code. */
export const captureCurrentSocket = Symbol('captureCurrentSocket')

/** Whether the current socket's welcome lets a page subscribe name its page view. */
export const pageAnalyticsEnabled = Symbol('pageAnalyticsEnabled')

/** Send a page_subscribe as the next opening of the original connection's socket. */
export const sendPageOpening = Symbol('sendPageOpening')

/**
 * Hand one page_subscribe to the socket. Every SDK sender of that frame goes
 * through here, a repeat for the page already on screen included: the server
 * counts each one as an opening, and the connection has to keep the same count.
 *
 * @param connection The connection to send on; a port that counts no openings only sends.
 * @param text The page_subscribe frame, already serialized.
 * @returns Whether the frame was handed to the transport, like {@link HilosConnection.send}.
 */
export function sendPageSubscribe(
  connection: {
    [sendPageOpening]?: HilosConnection[typeof sendPageOpening]
    send(text: string): boolean
  },
  text: string,
): boolean {
  return connection[sendPageOpening]?.(text) ?? connection.send(text)
}

/** The page opening the current socket is on, for a frame that names none. */
export const capturePageOpening = Symbol('capturePageOpening')

/** Hand frames held back earlier to the listeners, as one delivery of the original connection. */
export const deliverHeldFrames = Symbol('deliverHeldFrames')

/** Bind to a page attempt and its responses on the original connection instance. */
export const bindPageWindowResponses = Symbol('bindPageWindowResponses')

/** Check the original connection's registration, including through a reactive view. */
export const ownsTableWindow = Symbol('ownsTableWindow')

/** The scope owner consulted before a page delivery reaches any listener. */
export const pageDeliveryAdmissions = new WeakMap<
  HilosConnection,
  {
    attempt?: ReadonlySignal<PageSubscriptionAttempt | null>
    response(data: PageResponseWire):
      | {
          isCurrent: () => boolean
          isCurrentAttempt?: () => boolean
          matched: boolean
          omitData?: readonly string[]
        }
      | false
    refusal(error: PageSubscriptionError): (() => boolean) | false
    address(
      page: string,
      params: Record<string, unknown>,
    ): (() => boolean) | false
  }
>()

/** The nodes of a handshake response that wait for the rest of a translation set. */
export type TranslationNode = 'tabLanguage' | 'languageChoice'

/** The switch of a tab to another language, asked about every parsed frame. */
export interface TranslationPass {
  /**
   * Judge a frame before any listener hears it: deliver it now, hold it back for
   * {@link deliverHeldFrames}, or drop it.
   *
   * @param signal The parsed frame.
   * @param deliver Hands the frame to its listeners.
   */
  frame(signal: ParsedSignal, deliver: () => void): void
  /**
   * Take a node of the handshake response being delivered.
   *
   * @param node Which node the write applies.
   * @param write Publishes the node's value.
   */
  node(node: TranslationNode, write: () => void): void
}

/** The translation switch of a connection; one without it delivers as frames arrive. */
export const translationPasses = new WeakMap<HilosConnection, TranslationPass>()

/**
 * Publish a language node of a handshake response: at once, or together with the
 * rest of the translation set its decision began.
 *
 * @param connection The connection that delivered the response.
 * @param node Which node the write applies.
 * @param write Publishes the node's value.
 */
export function applyTranslationNode(
  connection: HilosConnection,
  node: TranslationNode,
  write: () => void,
): void {
  const pass = translationPasses.get(connection)
  if (pass === undefined) {
    write()
  } else {
    pass.node(node, write)
  }
}

/** The admission retained by a project frame across live publication and replay. */
export const admittedPageDeliveries = new WeakMap<
  ProjectSignal,
  {
    isCurrent: () => boolean
    isLive: () => boolean
    isCurrentAttempt?: () => boolean
    omitData?: readonly string[]
  }
>()

const replayedProjectSignals = new WeakSet<ProjectSignal>()
const projectSignalSockets = new WeakMap<ProjectSignal, () => boolean>()
const bootSessions = new WeakSet<object>()
const sessionAnswers = new WeakMap<
  object,
  { isCurrent: () => boolean; prepared: boolean }
>()

/** @param signal The project signal passed to a synchronous listener. */
export function isReplayedProjectSignal(signal: ProjectSignal): boolean {
  return replayedProjectSignals.has(signal)
}

/**
 * Check transport readiness without changing which frames can replay for display.
 *
 * @param signal The project signal passed to a synchronous listener.
 */
export function isProjectSignalFromCurrentSocket(
  signal: ProjectSignal,
): boolean {
  return (
    projectSignalSockets.get(signal)?.() ?? !isReplayedProjectSignal(signal)
  )
}

/** @param connection The connection whose session prerequisites boot applies. */
export function holdForSessionPreparation(connection: HilosConnection): void {
  bootSessions.add(connection)
}

/** @param connection The connection whose current session can release a bound page. */
export function hasCurrentSessionAnswer(connection: HilosConnection): boolean {
  const answer = sessionAnswers.get(connection)

  return (
    !!answer?.isCurrent() && (!bootSessions.has(connection) || answer.prepared)
  )
}

/**
 * Capture the prepared response a page send depends on, including across
 * synchronous calls into a window descriptor.
 *
 * @param connection The transport the page subscription sends on.
 */
export function capturePreparedSession(
  connection: object,
): (() => boolean) | undefined {
  if (!bootSessions.has(connection)) return
  const answer = sessionAnswers.get(connection)

  return () => answer?.prepared === true && answer.isCurrent()
}

/**
 * Allow pages to use the session state boot has just applied.
 *
 * @param connection The application's connection.
 * @param signal The session response whose prerequisites have landed.
 */
export function finishSessionPreparation(
  connection: HilosConnection,
  signal: ProjectSignal,
): boolean {
  if (!isProjectSignalFromCurrentSocket(signal)) return false
  const answer = sessionAnswers.get(connection)
  if (answer) {
    answer.prepared = true
  } else {
    sessionAnswers.set(connection, { isCurrent: () => true, prepared: true })
  }

  return true
}

/** @param signal The project signal whose consumer may call user code before applying it. */
export function isCurrentProjectSignal(signal: ProjectSignal): boolean {
  const admission = admittedPageDeliveries.get(signal)
  if (!admission) return true

  return isReplayedProjectSignal(signal)
    ? admission.isCurrent()
    : admission.isLive()
}

/**
 * One Hilos WebSocket connection.
 *
 * Owns the socket lifecycle: an explicit `connect()`, automatic reconnect with
 * full-jitter backoff after any drop (including a failed first attempt), the
 * keepalive ping while connected, and routing of every inbound frame through
 * the `parseSignal` boundary. An explicit `close()` is the only transition to
 * `disconnected`; no state mutates from a frame except through emitted events
 * (authoritative backend, consumers react to signals).
 */
export class HilosConnection {
  private readonly url: string
  private readonly webSocketFactory: (url: string) => WebSocketLike
  private readonly reconnectOptions: Required<ReconnectOptions>
  private readonly keepaliveIntervalMs: number
  private readonly expectedBuild: string | undefined
  private readonly projectSchemas: ProjectSignalSchemas | undefined
  private readonly random: () => number
  private readonly emitter = new Emitter<HilosConnectionEventMap>()

  private currentState: ConnectionState = 'disconnected'
  private socket: WebSocketLike | null = null
  /** Invalidates listeners of replaced sockets and pending timers. */
  private generation = 0
  private reconnectAttempt = 0
  private reconnectTimer: ReturnType<typeof setTimeout> | null = null
  private keepaliveTimer: ReturnType<typeof setInterval> | null = null
  private latchedBuild: string | undefined
  /** Server build from the last welcome, independent of the comparison baseline. */
  private buildValue: string | undefined
  /** Session cookie name from the last welcome; the auxiliary cookie's name derives from it. */
  private sessionCookieNameValue: string | undefined
  /** Shared session cookie domain from the last welcome; cleared when a welcome names none. */
  private sessionCookieDomainValue: string | undefined
  /** Project time zone from the last welcome; cleared when a welcome omits the field. */
  private projectTimeZoneValue: string | undefined
  /** Capability announced by the current socket's welcome. */
  private analyticsEnabled = false
  /**
   * The page opening this socket is on, counted the way the server counts it: one
   * per page_subscribe, from zero on every socket. A numbered page outcome names
   * the opening it answers, and {@link admitPageOutcome} compares the two.
   */
  private pageOpening = 0
  /**
   * Correlation ids of the tracked actions this socket has sent and not seen answered.
   * The transport's own count of what is still on the wire — the reply lifecycle keeps
   * its own richer record, but a held reconnect has to know whether the socket may be
   * dropped yet, and only the socket knows that.
   */
  private readonly awaitedReplies = new Set<string>()

  /**
   * The windows this connection's tables are holding right now, by table key.
   *
   * Kept here because a window belongs to a connection: the backend forgets one when the
   * socket dies, and this is the side that still remembers. The page subscription asks the
   * map when it builds its frame, so a re-subscribe after a reconnect comes back to the
   * window that was on the screen instead of to the first page of the set (HIL-642).
   *
   * A source rather than a stored descriptor: a window changes on every paging step, and a
   * copy taken at bind time would be the one thing on this side that is never current. An
   * access wait retains only controls here until the replacement mount takes them over.
   */
  private readonly tableWindowSources = new Map<
    string,
    TableWindowRegistration
  >()
  /** What the reconnect held back until the wire is quiet is for; `null` while none is held. */
  private heldReconnect: 'rotation' | 'move' | null = null
  /** Runs out a move's random delay, then the longest wait of the held reconnect. */
  private heldReconnectTimer: ReturnType<typeof setTimeout> | null = null
  /** Synchronous deliveries still dispatching on this connection instance. */
  private deliveryDepth = 0
  private protectedModeStatus: ProtectedModeStatus = PROTECTED_MODE_INACTIVE
  /** Last status delivered to listeners across this connection's sockets. */
  private publishedProtectedModeStatus: ProtectedModeStatus =
    PROTECTED_MODE_INACTIVE
  private rtStalenessStatus: RtStalenessStatus = RT_STALENESS_FRESH
  /**
   * Whether the current repair is a dragging one. A pure function of
   * `reconnectAttempt`, held as a field only so the change can be spotted and
   * announced once.
   */
  private reconnectDraggingFlag = false
  /**
   * Whether the shell is still holding its first frame back, waiting to be told
   * what to draw.
   *
   * Starts from the browser's own hint rather than from any server state,
   * because there is no server state yet — that is the whole defect: the welcome
   * frame lands after the shell has painted. A browser with no hint holds
   * nothing and pays nothing.
   */
  private firstFrameHeldFlag: boolean = readProtectedModeHint()
  /** The backstop that lifts the hold when no frame comes to lift it. */
  private firstFrameHoldTimer: ReturnType<typeof setTimeout> | null = null
  /**
   * The verifier's pass presented on this browser tab, or undefined when none is.
   *
   * Not what the admission is held by — the server holds that against the browser
   * session, so other tabs get in without ever seeing the key. This is the
   * insurance against the session token changing underneath the window: a sign-in
   * rotates it, and the tab that still remembers the key presents it on the
   * reconnect and wins the admission back for the whole browser. Mirrored in
   * `sessionStorage` and only there: a cookie is domain-wide and would outlive
   * the window this admission must die with.
   */
  private presentedPass: string | undefined
  /**
   * The last state frame of each page signal type seen on this connection.
   *
   * A page sends its own frame before the `page_response` that releases the
   * view, so the view that wants it is not mounted yet when it arrives. Held
   * here, it is replayed to every `projectSignal` listener that registers
   * afterwards. Insertion order is the arrival order, which is the order the
   * replay uses.
   */
  private readonly pageFrames = new Map<string, ProjectSignal>()
  private retainedServiceKeysWindow?: RetainedTableWindow
  private serviceKeysViewportRequest?: ServiceKeysViewportRequest
  /**
   * The openings whose Service keys window is no longer cold: the tab sent its controls,
   * or a window arrived. It belongs to the opening rather than to the result above, so an
   * access wait or a page refusal that drops the result leaves this knowledge standing.
   */
  private readonly warmServiceKeysOpenings = new WeakSet<
    NonNullable<PageSubscriptionAttempt['serviceKeys']>
  >()

  constructor(options: HilosConnectionOptions) {
    this.url = options.url
    this.webSocketFactory =
      options.webSocketFactory ?? ((url) => new WebSocket(url))
    this.reconnectOptions = {
      ...DEFAULT_RECONNECT_OPTIONS,
      ...options.reconnect,
    }
    this.keepaliveIntervalMs =
      options.keepaliveIntervalMs ?? DEFAULT_KEEPALIVE_INTERVAL_MS
    this.expectedBuild = options.expectedBuild
    this.projectSchemas = options.projectSchemas
    this.random = options.random ?? Math.random
    this.presentedPass = readStoredProtectedModePass()
  }

  get state(): ConnectionState {
    return this.currentState
  }

  /**
   * Bytes handed to the socket but not yet sent over the network.
   *
   * Zero before a socket exists and for a transport mock that does not expose
   * the browser's buffer. Stream senders use this value to keep a whole file
   * from accumulating in browser memory.
   *
   * @returns Bytes waiting in the active socket's send buffer.
   */
  get bufferedAmount(): number {
    return this.socket?.bufferedAmount ?? 0
  }

  /**
   * The freeze the backend last announced, on a welcome frame or a pushed one.
   *
   * Held here rather than in a page store because it must outlive routing and
   * subscription lifecycles, and survive `reconnecting` / `disconnected` — a
   * socket blip during planned maintenance must keep showing maintenance, not an
   * outage.
   */
  get protectedMode(): ProtectedModeStatus {
    return this.protectedModeStatus
  }

  /**
   * Whether anything this connection's open page reads has an unreachable source.
   *
   * Connection state and not page state, for the reason the freeze above is: the
   * backend already sent this only to the connections it concerns, so there is
   * nothing here to filter. A connection has one page, and every subscription is
   * answered afresh — so a page change carries its own verdict with it.
   */
  get rtStaleness(): RtStalenessStatus {
    return this.rtStalenessStatus
  }

  /**
   * Whether the reconnect under way has been going on long enough for its
   * backoff pauses to have reached the ceiling.
   *
   * Worth reading only while the state is `reconnecting`: it is a mark on top of
   * that state, not a fifth value of it, so that everything asking
   * `state === 'reconnecting'` today keeps working without learning how long a
   * repair has run.
   */
  get reconnectDragging(): boolean {
    return this.reconnectDraggingFlag
  }

  /**
   * Whether the shell should still draw nothing.
   *
   * True only on a browser that has met maintenance on this node before, and
   * only until the first of three things happens: the welcome frame arrives, the
   * socket fails, or {@link FIRST_FRAME_HOLD_TIMEOUT_MS} passes. It says nothing
   * about whether the node is frozen — that is {@link protectedMode}, and it is
   * only worth reading once this is false.
   */
  get firstFrameHeld(): boolean {
    return this.firstFrameHeldFlag
  }

  /**
   * The session cookie name this deployment uses, once a welcome has named it.
   *
   * Deployment configuration rather than a constant, which is why it is read from
   * here at all: the names of the cookies derived from it — the rotation ticket's,
   * today — cannot be written out anywhere. Undefined until the first welcome, and
   * a caller that finds it undefined has nothing to name rather than a default.
   */
  get sessionCookieName(): string | undefined {
    return this.sessionCookieNameValue
  }

  /**
   * The shared session cookie domain named by the last welcome, when the session
   * spans separate page and socket hosts.
   *
   * Undefined until the first welcome, and whenever the last welcome carried
   * `null` or omitted the field (host-only cookie). Every welcome replaces it,
   * so a reconnect without a domain clears any domain the previous welcome stored.
   */
  get sessionCookieDomain(): string | undefined {
    return this.sessionCookieDomainValue
  }

  /**
   * The project time zone named by the last welcome.
   *
   * Undefined until the first welcome. Every welcome after that replaces it,
   * including one that names no zone: a reconnect that omits the field clears
   * the zone the previous welcome stored. The value lives on this connection
   * only.
   */
  get projectTimeZone(): string | undefined {
    return this.projectTimeZoneValue
  }

  /**
   * The server build named by the last welcome.
   *
   * Undefined until the first welcome; retained across disconnects. Updated
   * before build-mismatch and handshake listeners run, so late readers and
   * listeners see the same snapshot on this connection.
   */
  get build(): string | undefined {
    return this.buildValue
  }

  /**
   * Present a verifier's pass and go back in with it.
   *
   * Admission is decided on the 101, in the same place and by the same rule as the
   * initiator's own exemption, so the key rides the socket url rather than a frame:
   * while the mode holds this connection is refused every outbound frame, and a
   * connection that cannot speak cannot ask to be let in. Hence the reconnect —
   * there is no other moment at which the question can be asked.
   *
   * The key is kept for as long as the window it admits into and re-presented on
   * every (re)connect, so the verifier is not thrown out by a blip; the first frame
   * that reports the window closed drops it, whether the mode lifted or the operator
   * closed back. A key that does not open anything simply leaves this connection on the
   * maintenance screen, where {@link ProtectedModeStatus.passRejected} says so and
   * the field can be tried again.
   *
   * @param pass The pass an operator minted and handed over. Blank is ignored.
   */
  presentProtectedModePass(pass: string): void {
    const trimmed = pass.trim()
    if (trimmed === '') {
      return
    }

    this.presentedPass = trimmed
    writeStoredProtectedModePass(trimmed)
    this.reconnectNow()
  }

  /**
   * Drop the presented pass, here and in storage: it opens nothing any more.
   *
   * Public because the erase on /privacy needs exactly this and nothing more. The
   * storage mirror is a declared browser value and the sweep takes it, but the live
   * connection also holds the pass in memory and re-presents it on every reconnect
   * ({@link socketUrl}) — erasing only the mirror would buy the admission back on
   * the socket that comes next.
   */
  forgetProtectedModePass(): void {
    this.presentedPass = undefined
    writeStoredProtectedModePass(undefined)
  }

  /**
   * Subscribe to a connection event; the returned function unsubscribes.
   *
   * A `projectSignal` listener is handed the buffered page frames right away,
   * synchronously, before this call returns: the view has to hold the state
   * before its first paint, or it draws one empty frame — the very flicker this
   * buffer exists to remove. That the listener runs before the caller has
   * stored the unsubscribe function is harmless; the function only ever governs
   * frames still to come. Every other event stays live-only, because a replayed
   * action reply or toast would answer a question nobody asked.
   *
   * @param event The connection event to listen to.
   * @param listener Called with that event's payload.
   */
  on<K extends keyof HilosConnectionEventMap>(
    event: K,
    listener: (payload: HilosConnectionEventMap[K]) => void,
  ): () => void {
    const unsubscribe = this.emitter.on(event, listener)
    if (event === 'projectSignal') {
      const replay = listener as (payload: ProjectSignal) => void
      for (const frame of this.pageFrames.values()) {
        if (admittedPageDeliveries.get(frame)?.isCurrent() === false) continue

        const nested = isReplayedProjectSignal(frame)
        replayedProjectSignals.add(frame)
        try {
          replay(frame)
        } finally {
          if (!nested) replayedProjectSignals.delete(frame)
        }
      }
    }
    return unsubscribe
  }

  // Counted on the original connection, including through a reactive view.
  readonly [sendPageOpening] = (text: string): boolean => {
    const sent = this.send(text)
    if (sent) this.pageOpening += 1

    return sent
  }

  readonly [capturePageOpening] = (): (() => boolean) => {
    const opening = this.pageOpening

    return () => opening === this.pageOpening
  }

  readonly [deliverHeldFrames] = (
    run: (dispatch: (signal: ParsedSignal) => void) => void,
  ): void =>
    this.withinDelivery(() => run((signal) => this.dispatchSignal(signal)))

  // A reactive view can proxy both the connection and the frames in its cache.
  // Keep the connection and frame identities used by the delivery admissions.
  readonly [ownsTableWindow] = (
    tableKey: string,
    source: TableWindowDescriptorSource,
  ): boolean => this.tableWindowSources.get(tableKey)?.source === source

  readonly [bindPageWindowResponses] = (
    tableKey: string,
    source: TableWindowDescriptorSource,
    onAttemptChange: () => void,
    receive: PageWindowReceivers,
  ): (() => void) => {
    const ownsWindow = () => this[ownsTableWindow](tableKey, source)
    this.setTableWindowSource(tableKey, source, onAttemptChange)
    const attempt = pageDeliveryAdmissions.get(this)?.attempt
    const stopAttempt =
      attempt &&
      subscribeSignal(attempt, () => {
        if (ownsWindow()) onAttemptChange()
      })
    const windows = new WeakSet<TableWindowSnapshot>()
    const answers = new WeakSet<ProjectSignal>()
    const currentResult = () => this.currentServiceKeysWindow()
    const stopWindow = this.on('tableWindow', (signal) => {
      if (!ownsWindow() || windows.has(signal.data)) return
      const result = currentResult()
      if (!result) return
      const { requestId, ...window } = signal.data
      const request = this.currentServiceKeysViewportRequest()
      if (requestId !== undefined && requestId !== request?.id) return
      if (
        requestId === undefined &&
        result.window &&
        result.window !== signal.data
      )
        return
      windows.add(signal.data)
      const isCurrent = () =>
        ownsWindow() &&
        (requestId !== undefined
          ? currentResult()?.answer === result.answer
          : currentResult() === result)
      const reply =
        requestId !== undefined && request
          ? {
              ...result,
              descriptor: request.descriptor,
              applied: undefined,
              window,
              status: { kind: 'ready' } as const,
            }
          : result
      receive.window(
        signal,
        {
          isCurrent,
          frozenSince:
            reply.status.kind === 'frozen' ? reply.status.since : undefined,
        },
        () => {
          if (requestId !== undefined && request && isCurrent())
            this.rememberTrackedWindow(request, reply)
        },
        reply,
      )
    })
    const stopRefusal = this.on('tableWindowRefused', (signal) => {
      const result = currentResult()
      if (!result) return
      const isCurrent = () =>
        ownsWindow() && currentResult()?.answer === result.answer
      if (!isCurrent()) return
      const { requestId, errorCode } = signal.data
      if (requestId === undefined) {
        receive.refusal(signal, isCurrent)
        return
      }
      const request = this.currentServiceKeysViewportRequest()
      if (request?.id !== requestId) return
      const reply: RetainedTableWindow = {
        ...result,
        descriptor: request.descriptor,
        applied: undefined,
        window: undefined,
        status: { kind: 'refused', errorCode },
      }
      receive.refusal(
        signal,
        isCurrent,
        () => {
          if (isCurrent()) this.rememberTrackedWindow(request, reply)
        },
        reply,
      )
    })
    const stopFrozen = this.on('tableViewportFrozen', (signal) => {
      if (ownsWindow() && currentResult()) receive.frozen(signal)
    })
    const stopResponse = this.on('projectSignal', (signal) => {
      if (
        !ownsWindow() ||
        answers.has(signal) ||
        signal.type !== SIGNAL_TYPE_PAGE_RESPONSE
      )
        return
      const isSection = () =>
        this.pageFrames.get(SIGNAL_TYPE_PAGE_RESPONSE) === signal
      if (!isSection()) return
      answers.add(signal)
      const result = currentResult()
      const retained = result?.answer === signal ? result : undefined
      if (retained?.window) windows.add(retained.window)
      const isCurrent = () =>
        ownsWindow() &&
        isSection() &&
        (!retained || currentResult() === retained)
      const unconfirmed =
        retained?.descriptor !== undefined &&
        this.knownServiceKeysDescriptor(retained) === undefined
      receive.answer(signal, isCurrent, retained, unconfirmed)
      if (isCurrent() && currentResult()?.answer === signal) {
        this.clearTableWindowContinuation(tableKey, source)
      }
    })

    return () => {
      stopAttempt?.()
      stopWindow()
      stopRefusal()
      stopFrozen()
      stopResponse()
      if (ownsWindow()) {
        this.unregisterTableWindow(tableKey, source)
      }
    }
  }

  /**
   * Drop every buffered page frame.
   *
   * An access wait keeps known table controls in their existing registrations.
   * Navigation and refusal discard that continuation along with the page frames.
   *
   * @param retainTableWindows Whether the same live subscription is being re-answered.
   * @param isCurrent Whether the access wait still owns the opening.
   */
  forgetPageFrames(
    retainTableWindows = false,
    isCurrent?: () => boolean,
  ): void {
    if (isCurrent?.() === false) return
    this.pageFrames.clear()
    this.retainedServiceKeysWindow = undefined
    this.serviceKeysViewportRequest = undefined
    const captured: Array<{
      key: string
      registration: TableWindowRegistration
      continuation: TableWindowContinuation | undefined
    }> = []
    for (const [key, registration] of [...this.tableWindowSources]) {
      if (this.tableWindowSources.get(key) !== registration) continue

      const { source } = registration
      const continuation = retainTableWindows
        ? source
          ? (source.retainWindow?.() ?? undefined)
          : registration.continuation
        : undefined

      // The source can synchronously publish a new refusal or remount tables.
      if (isCurrent?.() === false) return
      captured.push({ key, registration, continuation })
    }

    // A later source can deliver the answer while earlier controls are held.
    // Publish the captured controls only after every callback has returned.
    for (const { key, registration, continuation } of captured) {
      if (this.tableWindowSources.get(key) !== registration) continue

      registration.continuation = continuation
      if (!registration.source && !continuation) {
        this.tableWindowSources.delete(key)
      }
    }
  }

  /** Open the connection. No-op unless currently `disconnected`. */
  connect(): void {
    if (this.currentState !== 'disconnected') {
      return
    }
    this.reconnectAttempt = 0
    this.setReconnectDragging(false)
    this.armFirstFrameHold()
    this.setState('connecting')
    this.openSocket()
  }

  /** Close for good: cancels reconnect, stops keepalive, `disconnected`. */
  close(): void {
    this.generation += 1
    this.clearHeldReconnect()
    this.clearReconnectTimer()
    this.stopKeepalive()
    this.closeSocket()
    // Explicitly, unlike the sites next door: closing for good leaves the attempt
    // counter where it stood, and nothing is repairing any more.
    this.setReconnectDragging(false)
    this.setState('disconnected')
  }

  /**
   * Hand one raw text frame to the socket. Returns false when the connection
   * is unavailable or the socket reports a state other than OPEN, including
   * the interval before it delivers a close event. A true result reports a
   * handoff to the transport. A correlated reply confirms server receipt.
   * Every new socket starts a fresh protocol exchange.
   *
   * Also refuses, the same way, while protected mode holds: every outbound frame
   * reaches an agent, and a stopped agent is what the freeze is made of. This is
   * the client half of the server-side start gate — the maintenance surface must
   * not be the thing that wakes the system it is apologizing for. The keepalive
   * ping is not affected: the daemon answers it in the socket layer without
   * involving an agent, and a connection that stops pinging simply dies.
   * A sender refused this way sends when the mode stops holding the connection
   * (`protectedMode` with `active` false), as the page subscription does for its
   * page_subscribe and the notification binder for its group join.
   *
   * @param text The frame payload, already serialized.
   */
  send(text: string): boolean {
    if (this.currentState !== 'connected' || this.socket === null) {
      return false
    }
    if (this.protectedModeStatus.active) {
      return false
    }
    const readyState = this.socket.readyState
    if (readyState !== undefined && readyState !== WEB_SOCKET_OPEN) {
      return false
    }
    this.socket.send(text)

    return true
  }

  /**
   * Send one browser arrival on an enabled connection. {@link bootHilos} calls it
   * for the arrival the document was loaded by; a caller may send its own.
   *
   * @param entry The caller's arrival key and individual source fields.
   * @returns Whether the frame was sent on the current socket.
   */
  sendAnalyticsEntry(entry: {
    entryKey: string
    referrerDomain: string | null
    utmSource: string | null
    utmMedium: string | null
    utmCampaign: string | null
    utmTerm: string | null
    utmContent: string | null
  }): boolean {
    const { entryKey } = entry
    if (
      !this.analyticsEnabled ||
      typeof entryKey !== 'string' ||
      !/^[0-9a-f]{32}$/.test(entryKey)
    )
      return false

    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_ANALYTICS_ENTRY,
        [FIELD_ENTRY_KEY]: entryKey,
        [FIELD_REFERRER_DOMAIN]: normalizeReferrerDomain(entry.referrerDomain),
        [FIELD_UTM_SOURCE]: normalizeCampaignLabel(entry.utmSource),
        [FIELD_UTM_MEDIUM]: normalizeCampaignLabel(entry.utmMedium),
        [FIELD_UTM_CAMPAIGN]: normalizeCampaignLabel(entry.utmCampaign),
        [FIELD_UTM_TERM]: normalizeCampaignLabel(entry.utmTerm),
        [FIELD_UTM_CONTENT]: normalizeCampaignLabel(entry.utmContent),
      }),
    )
  }

  /**
   * Send one raw binary frame — the `frame_binary` upload channel of
   * wire-protocol.md. Requires Hilos to be `connected` and outside protected mode.
   * A dropped upload restarts. Callers stream a file as a sequence of these once
   * the backend has acknowledged the upload init sent over {@link sendAction}.
   *
   * @param data The binary chunk to send.
   */
  sendBinary(data: ArrayBuffer | Blob): boolean {
    if (this.currentState !== 'connected' || this.socket === null) {
      return false
    }
    if (this.protectedModeStatus.active) {
      return false
    }
    this.socket.send(data)

    return true
  }

  /**
   * Send a client action frame — `{type:'action', action, data, requestId?}` —
   * that the subscribed page's ACTIONS map routes by name. Returns whether
   * {@link send} handed the frame to the transport.
   *
   * Passing a `requestId` opts the action into the framework reply lifecycle:
   * the backend echoes that id on the action's `::success` / `::fail`. Omitting
   * it is fire-and-forget (no reply). Callers that want the loading / await /
   * timeout lifecycle use `ActionLifecycle.dispatch` rather than calling this
   * directly.
   *
   * @param action The action name the subscribed page routes on.
   * @param data The action payload, carried under the `data` field.
   * @param requestId Optional client-minted id for reply correlation.
   * @param pageSubscriptionProof Optional proof from the originating page snapshot.
   */
  sendAction(
    action: string,
    data: unknown,
    requestId?: string,
    pageSubscriptionProof?: string,
  ): boolean {
    const frame: Record<string, unknown> = {
      [FIELD_TYPE]: SIGNAL_TYPE_ACTION,
      [FIELD_ACTION]: action,
      [FIELD_DATA]: data,
    }
    if (requestId !== undefined) {
      frame[FIELD_REQUEST_ID] = requestId
    }
    if (pageSubscriptionProof !== undefined) {
      frame['pageSubscriptionProof'] = pageSubscriptionProof
    }

    const sent = this.send(JSON.stringify(frame))
    if (sent && requestId !== undefined) {
      this.awaitedReplies.add(requestId)
    }

    return sent
  }

  /**
   * Send a group-subscribe frame — `{type:'group_subscribe', group}` — joining
   * this connection to a server-side WebSocket group so it receives every signal
   * the backend fans to that group. Returns false, sending nothing, unless the
   * connection is `connected`, like {@link send}; a caller re-sends on the next
   * `connected` transition (a fresh socket starts a fresh subscription set).
   * A join refused while protected mode holds the connection is sent again when
   * the mode stops holding it; a caller whose group answers with content joins
   * again then even if its join landed before the freeze, because no server side
   * answers a group a second time.
   *
   * Group membership is many-per-connection and independent of the single page
   * subscription, so a live channel a connection keeps for its whole life (e.g.
   * the notification center's per-user group) rides this rather than a page.
   *
   * @param group The group identifier to join.
   */
  subscribeToGroup(group: string): boolean {
    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_GROUP_SUBSCRIBE,
        [FIELD_GROUP]: group,
      }),
    )
  }

  /**
   * Send a group-unsubscribe frame — `{type:'group_unsubscribe', group}` —
   * leaving a group this connection joined with {@link subscribeToGroup}. Returns
   * false, sending nothing, unless the connection is `connected`, like
   * {@link send}. Rarely needed for connection-lifetime groups: a dropped socket
   * drops every membership server-side.
   *
   * @param group The group identifier to leave.
   */
  unsubscribeFromGroup(group: string): boolean {
    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_GROUP_UNSUBSCRIBE,
        [FIELD_GROUP]: group,
      }),
    )
  }

  /**
   * Send a table viewport frame — `{type:'table_viewport', page, tableKey,
   * filter?, sort?, rendered?, limit, and either anchor + anchorDirection or pageIndex}`, the
   * order riding as the list of its components —
   * declaring the window this connection wants for one table. The server replies a
   * table_window snapshot and scopes live deltas to the delivered rows. Returns false,
   * sending nothing, unless the connection is `connected`, like {@link send}.
   *
   * Only one form of the address goes on the wire: a frame carrying both is refused by
   * the server, because either reading of it is a window nobody asked for.
   *
   * @param page The page the table belongs to.
   * @param tableKey The table key the viewport scopes.
   * @param descriptor The window descriptor (filter, order, size, address, drawn fields).
   */
  sendTableViewport(
    page: string,
    tableKey: string,
    descriptor: TableViewportDescriptor,
  ): boolean {
    const request = this.captureServiceKeysViewportRequest(
      page,
      tableKey,
      descriptor,
    )
    if (request) descriptor = request.descriptor

    const frame: Record<string, unknown> = {
      [FIELD_TYPE]: SIGNAL_TYPE_TABLE_VIEWPORT,
      [FIELD_PAGE]: page,
      [FIELD_TABLE_KEY]: tableKey,
      [FIELD_LIMIT]: descriptor.limit,
      ...tableWindowWireAddress(descriptor),
    }
    if (descriptor.requestId !== undefined) {
      frame[FIELD_REQUEST_ID] = descriptor.requestId
    }
    if (Object.keys(descriptor.filter).length > 0) {
      frame[FIELD_FILTER] = descriptor.filter
    }
    if (descriptor.sort !== null && descriptor.sort.length > 0) {
      frame[FIELD_SORT] = descriptor.sort
    }
    if (descriptor.rendered !== undefined && descriptor.rendered.length > 0) {
      frame[FIELD_RENDERED] = descriptor.rendered
    }

    const sent = this.send(JSON.stringify(frame))
    if (sent) request?.remember()
    return sent
  }

  /** Capture the attempt on the original connection, including through a reactive view. */
  private readonly captureServiceKeysViewportRequest = (
    page: string,
    tableKey: string,
    descriptor: TableViewportDescriptor,
  ) => {
    const id = descriptor.requestId
    if (
      id === undefined ||
      page !== HilosPages.INTEGRATIONS_SECRETS ||
      tableKey !== INTEGRATIONS_SERVICE_KEYS_TABLE
    )
      return

    const binding = pageDeliveryAdmissions.get(this)
    const attempt = binding?.attempt?.get()
    const ownsScope = binding?.address(page, {})
    if (!attempt || !ownsScope) return

    const ownsSocket = this[captureCurrentSocket]()
    const isCurrent = () =>
      ownsScope() &&
      ownsSocket() &&
      pageDeliveryAdmissions.get(this) === binding &&
      binding?.attempt?.get() === attempt
    const snapshot = snapshotWindowDescriptor(descriptor)
    const previous = this.currentServiceKeysViewportRequest()
    return {
      descriptor: snapshot,
      remember: () => {
        if (attempt.serviceKeys) {
          this.warmServiceKeysOpenings.add(attempt.serviceKeys)
        }
        if (
          !isCurrent() ||
          this.currentServiceKeysViewportRequest() !== previous
        )
          return

        this.serviceKeysViewportRequest = {
          id,
          descriptor: snapshot,
          supersededDifferentControls:
            !!previous &&
            (previous.supersededDifferentControls ||
              !sameWindowDescriptor(previous.descriptor, snapshot)),
          isCurrent,
        }
      },
    }
  }

  /**
   * Send a table facets frame — `{type:'table_facets', page, tableKey, facets}` —
   * naming the options of one table's filters whose counts this connection wants.
   * The server keeps the list beside the table's window, answers with
   * `table_facet_counts` at once, and sends the counts again by itself after every
   * change of the set. Returns false, sending nothing, unless the connection is
   * `connected`, like {@link send}.
   *
   * @param page The page the table belongs to.
   * @param tableKey The table key the options are for.
   * @param facets The option values to count, by filter key.
   */
  sendTableFacets(
    page: string,
    tableKey: string,
    facets: Readonly<Record<string, readonly unknown[]>>,
  ): boolean {
    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_TABLE_FACETS,
        [FIELD_PAGE]: page,
        [FIELD_TABLE_KEY]: tableKey,
        [FIELD_FACETS]: facets,
      }),
    )
  }

  /**
   * Send a table rendered frame — `{type:'table_rendered', page, tableKey, rendered}` —
   * naming the fields inside one table's row slots its columns draw, for the window the
   * page's own answer brought. That window was built before the table mounted, so it
   * could not carry the list the way a `table_viewport` frame does; the server lays the
   * list over the window it holds and sends nothing back, and from then on a change of a
   * field no cell draws raises no delta. Returns false, sending nothing, unless the
   * connection is `connected`, like {@link send}.
   *
   * @param page The page the table belongs to.
   * @param tableKey The table key the fields are drawn by.
   * @param rendered The fields inside the row slots the table draws.
   */
  sendTableRendered(
    page: string,
    tableKey: string,
    rendered: readonly string[],
  ): boolean {
    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_TABLE_RENDERED,
        [FIELD_PAGE]: page,
        [FIELD_TABLE_KEY]: tableKey,
        [FIELD_RENDERED]: rendered,
      }),
    )
  }

  /**
   * Send a table row focus frame — `{type:'table_row_focus', page, tableKey, rowKey}` —
   * naming the row of one table this tab holds in focus for an open dialog, or letting it
   * go with an empty key. The server keeps the row beside the tab's window and follows it
   * past the window for this tab: the change that takes the row out travels with the row's
   * body, and so does every change after it. It answers nothing while the window holds the
   * row, and one `table_viewport_delta` of kind `row_removed` when it does not — with the
   * body, or without one when the row is gone. Returns false, sending nothing, unless the
   * connection is `connected`, like {@link send}.
   *
   * @param page The page the table belongs to.
   * @param tableKey The table key the row belongs to.
   * @param rowKey The row to hold in focus, or '' to let it go.
   */
  sendTableRowFocus(page: string, tableKey: string, rowKey: string): boolean {
    return this.send(
      JSON.stringify({
        [FIELD_TYPE]: SIGNAL_TYPE_TABLE_ROW_FOCUS,
        [FIELD_PAGE]: page,
        [FIELD_TABLE_KEY]: tableKey,
        [FIELD_ROW_KEY]: rowKey,
      }),
    )
  }

  /**
   * Record that one table is holding a window on this connection, so a re-subscribe reports it.
   *
   * A second registration under the same key replaces the first: one table of one page has
   * one window, and a view remounting is that same table asking again.
   *
   * @param tableKey The table key the window belongs to.
   * @param source The controller to ask for the window at the moment a frame goes out.
   */
  registerTableWindow(
    tableKey: string,
    source: TableWindowDescriptorSource,
  ): void {
    this.setTableWindowSource(tableKey, source)
  }

  private setTableWindowSource(
    tableKey: string,
    source: TableWindowDescriptorSource,
    onSuperseded?: () => void,
  ): void {
    const previous = this.tableWindowSources.get(tableKey)
    const registration = { source, onSuperseded }
    this.tableWindowSources.set(tableKey, registration)
    if (previous?.source !== source) {
      previous?.onSuperseded?.()
      previous?.source?.resetWindowRequests?.()
      if (
        this.tableWindowSources.get(tableKey) === registration &&
        previous?.continuation
      ) {
        source.restoreWindow?.(previous.continuation)
      }
    }
  }

  /** Consume an access wait only when its still-mounted table accepts the page answer. */
  clearTableWindowContinuation(
    tableKey: string,
    source: TableWindowDescriptorSource,
  ): void {
    const registration = this.tableWindowSources.get(tableKey)
    if (registration?.source === source) {
      registration.continuation = undefined
    }
  }

  /** Cancel tracked asks before a new socket or subscription answers the held windows. */
  resetTableWindowRequests(): void {
    this.retainedServiceKeysWindow = undefined
    this.serviceKeysViewportRequest = undefined
    for (const { source } of this.tableWindowSources.values()) {
      source?.resetWindowRequests?.()
    }
  }

  /**
   * Enter every mounted table's boundary before publishing to any page listener.
   * Each source owns its synchronous preparation and finally cleanup; nesting
   * keeps all of them active through the single update, including early scope
   * normalization and later table ingestion.
   *
   * @param change The local presentation change to prepare.
   * @param update The synchronous publication, called once inside all boundaries.
   * @return The publication's result.
   */
  withTablePresentationUpdate<T>(
    change: TablePresentationChange,
    update: () => T,
  ): T {
    const sources = [...this.tableWindowSources.values()].flatMap(
      ({ source }) => (source ? [source] : []),
    )
    const enter = (index: number): T => {
      const source = sources[index]
      if (source === undefined) {
        return update()
      }

      return source.withPresentationUpdate
        ? source.withPresentationUpdate(change, () => enter(index + 1))
        : enter(index + 1)
    }

    return enter(0)
  }

  /**
   * Drop the mounted source. An access wait keeps only its data-free continuation.
   *
   * @param tableKey The table key to drop.
   * @param source The departing mount, when supplied; a replacement keeps its registration.
   */
  unregisterTableWindow(
    tableKey: string,
    source?: TableWindowDescriptorSource,
  ): void {
    const current = this.tableWindowSources.get(tableKey)
    if (source !== undefined && current?.source !== source) {
      return
    }
    current?.source?.resetWindowRequests?.()
    if (this.tableWindowSources.get(tableKey) !== current) return
    if (current?.continuation) {
      this.tableWindowSources.set(tableKey, {
        continuation: current.continuation,
      })
    } else {
      this.tableWindowSources.delete(tableKey)
    }
  }

  /**
   * The windows this connection's tables are holding, asked of each of them right now.
   *
   * A table that has never received a window reports none and is left out: it does not know
   * its own size or order yet, and the honest answer for it is the cold entry, where the
   * table's own backend declaration says what its first window is.
   *
   * @param opening Whether a new page mount will consume the answer, rather than the held controllers.
   * @return One descriptor per table currently holding a window, by table key.
   */
  tableWindowDescriptors(
    opening = false,
  ): Record<string, TableViewportDescriptor> {
    const descriptors: Record<string, TableViewportDescriptor> = {}
    for (const [tableKey, { source, continuation }] of this
      .tableWindowSources) {
      const descriptor = source
        ? source.descriptor(opening)
        : continuation?.[opening ? 'opening' : 'current']
      if (descriptor != null) {
        const held = { ...descriptor }
        delete held.requestId
        descriptors[tableKey] = held
      }
    }

    return descriptors
  }

  private openSocket(): void {
    const generation = ++this.generation
    this.analyticsEnabled = false
    this.pageOpening = 0
    const socket = this.webSocketFactory(this.socketUrl())
    this.socket = socket
    socket.addEventListener('open', () => {
      this.ifCurrent(generation, () => this.handleOpen())
    })
    socket.addEventListener('message', (event) => {
      this.ifCurrent(generation, () => this.handleFrame(event.data))
    })
    socket.addEventListener('close', () => {
      this.ifCurrent(generation, () => this.handleSocketDown())
    })
    socket.addEventListener('error', () => {
      this.ifCurrent(generation, () => this.handleSocketDown())
    })
  }

  /** Drops events from sockets and timers a newer generation has replaced. */
  private ifCurrent(generation: number, handler: () => void): void {
    if (generation === this.generation) {
      handler()
    }
  }

  private handleOpen(): void {
    this.reconnectAttempt = 0
    this.setReconnectDragging(false)
    this.setState('connected')
    this.startKeepalive()
  }

  private handleSocketDown(): void {
    // Bump the generation so the sibling close/error event of the same dead
    // socket cannot double-schedule a reconnect.
    this.generation += 1
    this.clearHeldReconnect()
    this.stopKeepalive()
    this.closeSocket()
    this.setState('reconnecting')
    this.scheduleReconnect()
  }

  private handleFrame(data: unknown): void {
    const delivery = unpackSignalFrames(data)
    if (!delivery.ok) {
      this.emitter.emit('parseFailure', delivery.failure)
      return
    }

    const generation = this.generation
    this.withinDelivery(() => {
      for (const frame of delivery.frames) {
        if (generation !== this.generation) {
          break
        }
        const result = parseSignalValue(frame, this.projectSchemas)
        if (generation !== this.generation) break
        if (result.ok) {
          this.dispatchSignal(result.signal)
        } else {
          this.emitter.emit('parseFailure', result.failure)
        }
      }
    })
  }

  /**
   * Run one synchronous delivery. A reconnect waiting for the wire to be quiet
   * leaves after the outermost delivery, whatever started it.
   *
   * @param run Dispatches the delivery's frames.
   */
  private withinDelivery(run: () => void): void {
    this.deliveryDepth += 1
    try {
      run()
    } finally {
      this.deliveryDepth -= 1
      if (this.awaitedReplies.size === 0) {
        this.releaseHeldReconnect()
      }
    }
  }

  [captureCurrentSocket](): () => boolean {
    const generation = this.generation

    return () => generation === this.generation
  }

  [pageAnalyticsEnabled](): boolean {
    return this.analyticsEnabled
  }

  /**
   * Hand a parsed frame to its listeners through the translation switch, which
   * can hold it back until the tab's new language is complete. An answer to an
   * earlier opening of the page is no part of that language and goes past the
   * switch, to be dropped where it always is.
   */
  private dispatchSignal(signal: ParsedSignal): void {
    const pass = translationPasses.get(this)
    if (
      pass === undefined ||
      (signal.kind === 'project' && !this.admitPageOutcome(signal))
    ) {
      this.deliverSignal(signal)
      return
    }
    pass.frame(signal, () => this.deliverSignal(signal))
  }

  /** Deliver each inner signal through the existing per-signal lifecycle. */
  private deliverSignal(signal: ParsedSignal): void {
    const generation = this.generation
    const isCurrentSocket = this[captureCurrentSocket]()
    switch (signal.kind) {
      case 'handshake':
        this.handleHandshake(signal, isCurrentSocket)
        break
      case 'protectedMode':
        this.handleProtectedMode(signal)
        break
      case 'rtStaleness':
        this.rtStalenessStatus = signal.state
        this.emitter.emit('rtStaleness', signal.state)
        break
      case 'sessionRotate':
        this.handleSessionRotate(signal)
        break
      case 'connectionMove':
        this.handleConnectionMove(signal)
        break
      case 'pageResubscribe': {
        const binding = pageDeliveryAdmissions.get(this)
        const owner = binding?.address(signal.data.page, signal.data.params)
        if (owner === false) break
        this.emitter.emit(
          'pageResubscribe',
          signal,
          () =>
            isCurrentSocket() &&
            pageDeliveryAdmissions.get(this) === binding &&
            (owner?.() ?? true),
        )
        break
      }
      case 'actionSuccess':
        // Delivered first, noted second: noting it can be the arrival a held
        // reconnect was waiting for, and that reconnect fails every action still
        // in flight — including this one, whose answer is right here.
        this.emitter.emit('actionSuccess', signal)
        if (generation === this.generation) {
          this.replyArrived(signal.requestId)
        }
        break
      case 'actionError':
        this.emitter.emit('actionError', signal)
        if (generation === this.generation) {
          this.replyArrived(signal.requestId)
        }
        break
      case 'project':
        this.dispatchProjectSignal(signal, isCurrentSocket)
        break
      case 'tableWindow':
        this.rememberTableRecovery(signal)
        this.emitter.emit('tableWindow', signal, isCurrentSocket)
        break
      case 'tableWindowRefused':
        this.emitter.emit('tableWindowRefused', signal, isCurrentSocket)
        break
      case 'tableViewportFrozen':
        this.rememberTableFreeze(signal)
        this.emitter.emit('tableViewportFrozen', signal, isCurrentSocket)
        break
      case 'tableViewportDelta':
        this.emitter.emit('tableViewportDelta', signal)
        break
      case 'tableViewportCount':
        this.emitter.emit('tableViewportCount', signal)
        break
      case 'tableFacetCounts':
        this.emitter.emit('tableFacetCounts', signal)
        break
      case 'tableViewportAppend':
        this.emitter.emit('tableViewportAppend', signal)
        break
      case 'tableViewportOwnCreate':
        this.emitter.emit('tableViewportOwnCreate', signal)
        break
      case 'tableViewportAnnounce':
        this.emitter.emit('tableViewportAnnounce', signal)
        break
      case 'tableViewportUnannounce':
        this.emitter.emit('tableViewportUnannounce', signal)
        break
      case 'tableProgress':
        this.emitter.emit('tableProgress', signal)
        break
      case 'tableBulkReport':
        this.emitter.emit('tableBulkReport', signal)
        break
      case 'unknown':
        this.emitter.emit('unknownSignal', signal)
        break
      default:
        assertNever(signal)
    }
    if (generation === this.generation) {
      this.emitter.emit('signal', signal)
    }
  }

  private dispatchProjectSignal(
    signal: ProjectSignal,
    isCurrentSocket: () => boolean,
  ): void {
    const isReadySocket = () =>
      isCurrentSocket() && this.currentState === 'connected'
    projectSignalSockets.set(signal, isReadySocket)
    if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) {
      const answer = {
        isCurrent: () => isReadySocket() && sessionAnswers.get(this) === answer,
        prepared: false,
      }
      sessionAnswers.set(this, answer)
      projectSignalSockets.set(signal, answer.isCurrent)
      this.emitter.emit('projectSignal', signal, answer.isCurrent)
      return
    }

    if (!this.admitPageOutcome(signal)) return

    const binding = pageDeliveryAdmissions.get(this)
    if (signal.type === SIGNAL_TYPE_PAGE_RESPONSE) {
      const attempt = binding?.attempt?.get()
      const admission = binding?.response(signal.data as PageResponseWire)
      if (admission === false) return

      const isCurrent = () =>
        pageDeliveryAdmissions.get(this) === binding &&
        (admission?.isCurrent() ?? true)
      const isLive = () => isCurrentSocket() && isCurrent()
      admittedPageDeliveries.set(signal, {
        isCurrent,
        isLive,
        isCurrentAttempt: () =>
          isReadySocket() &&
          isCurrent() &&
          admission?.isCurrentAttempt?.() === true,
        omitData: admission?.omitData,
      })
      this.withTablePresentationUpdate({ kind: 'window' }, () => {
        if (!isLive()) return

        this.rememberPageFrame(
          signal,
          admission?.matched,
          admission?.isCurrentAttempt?.() ? attempt?.serviceKeys : undefined,
        )
        this.emitter.emit('projectSignal', signal, isLive)
      })
      return
    }

    if (
      signal.type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR ||
      signal.type === SIGNAL_TYPE_PAGE_MOVED
    ) {
      const data = signal.data as PageSubscriptionError | PageMoved
      const owner =
        signal.type === SIGNAL_TYPE_PAGE_MOVED
          ? binding?.address(data.page, (data as PageMoved).params)
          : binding?.refusal(data as PageSubscriptionError)
      if (owner === false) return

      const isCurrent = () =>
        pageDeliveryAdmissions.get(this) === binding && (owner?.() ?? true)
      const isLive = () => isCurrentSocket() && isCurrent()
      admittedPageDeliveries.set(signal, { isCurrent, isLive })
      this.emitter.emit('projectSignal', signal, isLive)
      return
    }

    this.rememberPageFrame(signal)
    this.emitter.emit('projectSignal', signal)
  }

  /**
   * Let a page outcome on to the page's owner and listeners, unless it answers an
   * earlier opening of this socket: the server answers the later opening on its own.
   *
   * A number above the count comes from a page_subscribe sent past
   * {@link sendPageSubscribe}. It becomes the count, so a sender nobody counted
   * cannot leave the page without its answers. An outcome without a number passes.
   *
   * Asked as the outcome arrives and again as it is delivered: another opening can
   * be sent while the translation switch holds it.
   *
   * @param signal The outcome, or any other project signal, which passes.
   */
  private admitPageOutcome(signal: ProjectSignal): boolean {
    if (
      signal.type !== SIGNAL_TYPE_PAGE_RESPONSE &&
      signal.type !== SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR &&
      signal.type !== SIGNAL_TYPE_PAGE_MOVED
    )
      return true
    const { translationOpening } = signal.data as
      PageResponseWire | PageSubscriptionError | PageMoved
    if (translationOpening === undefined) return true
    if (translationOpening < this.pageOpening) return false
    this.pageOpening = translationOpening

    return true
  }

  /**
   * Keep a page's state frame for a listener that is not there yet.
   *
   * A refusal is left out although its name fits the prefix: it does not
   * describe the page, it rides `pageError` of its own, and replayed later it
   * would draw a ban the server has since lifted.
   *
   * @param signal The project signal just parsed off the wire.
   * @param matched Whether a matcher identified this as the opening's complete answer.
   * @param serviceKeys The Service keys controls sent by the admitted attempt.
   */
  private rememberPageFrame(
    signal: ProjectSignal,
    matched = false,
    serviceKeys?: PageSubscriptionAttempt['serviceKeys'],
  ): void {
    if (signal.type === SIGNAL_TYPE_PAGE_RESPONSE) {
      const hasTableSection = opensTableWindows(signal.data)
      if (hasTableSection) {
        this.pageFrames.set(signal.type, signal)
        this.rememberServiceKeysSection(signal, serviceKeys)
      } else if (matched) {
        this.pageFrames.delete(signal.type)
        this.retainedServiceKeysWindow = undefined
      }

      return
    }

    if (
      signal.type.startsWith(PAGE_FRAME_PREFIX) &&
      signal.type !== SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR
    ) {
      this.pageFrames.set(signal.type, signal)
    }
  }

  /** Start a new retained result under this complete answer's Service keys section. */
  private rememberServiceKeysSection(
    answer: ProjectSignal,
    serviceKeys?: PageSubscriptionAttempt['serviceKeys'],
  ): void {
    const previous = this.currentServiceKeysWindow()
    this.retainedServiceKeysWindow = undefined
    const { page, payload } = answer.data as PageResponseWire
    if (page !== HilosPages.INTEGRATIONS_SECRETS) return
    const window = payload?.windows?.[INTEGRATIONS_SERVICE_KEYS_TABLE]
    const refusal = payload?.refusedWindows?.[INTEGRATIONS_SERVICE_KEYS_TABLE]
    if (!window && !refusal) return

    const opening =
      previous?.opening ??
      serviceKeys?.opening ??
      (window && { sort: window.sort, limit: window.limit })
    const isCold =
      serviceKeys !== undefined &&
      serviceKeys.reported === undefined &&
      !this.warmServiceKeysOpenings.has(serviceKeys)
    const requested = previous
      ? this.knownServiceKeysDescriptor(previous)
      : isCold
        ? null
        : serviceKeys?.isOpening()
          ? (serviceKeys.reported ?? null)
          : undefined
    const applied = window && {
      filter: window.filter,
      sort: window.sort,
      limit: window.limit,
    }
    const descriptor =
      requested === null && applied
        ? {
            ...applied,
            anchor: null,
            anchorDirection: 'after' as const,
            pageIndex: null,
          }
        : requested
    if (serviceKeys && descriptor !== null) {
      this.warmServiceKeysOpenings.add(serviceKeys)
    }
    this.retainedServiceKeysWindow = {
      answer,
      opening,
      descriptor,
      applied,
      status:
        descriptor === undefined
          ? { kind: 'awaitingWindow' }
          : refusal
            ? { kind: 'refused', errorCode: refusal.errorCode }
            : { kind: 'ready' },
    }
  }

  /** The old display cache has no say over the current result. */
  private currentServiceKeysWindow(): RetainedTableWindow | undefined {
    const result = this.retainedServiceKeysWindow
    if (
      result &&
      admittedPageDeliveries.get(result.answer)?.isCurrentAttempt?.()
    )
      return result
    return undefined
  }

  /** Keep one unsolicited whole window, including when a mounted sink will apply it. */
  private rememberTableRecovery(signal: TableWindowSignal): void {
    const { page, tableKey, requestId } = signal.data
    if (
      page !== HilosPages.INTEGRATIONS_SECRETS ||
      tableKey !== INTEGRATIONS_SERVICE_KEYS_TABLE ||
      requestId !== undefined
    )
      return
    const result = this.currentServiceKeysWindow()
    if (!result) return

    const descriptor = this.knownServiceKeysDescriptor(result)
    this.retainedServiceKeysWindow =
      descriptor === undefined
        ? {
            ...result,
            // A table whose refusal named no opening learns here what to ask with.
            opening: result.opening ?? {
              sort: signal.data.sort,
              limit: signal.data.limit,
            },
            window: undefined,
            status: { kind: 'awaitingWindow' },
          }
        : {
            ...result,
            window: signal.data,
            status: { kind: 'ready' },
          }
  }

  private rememberTableFreeze(signal: TableViewportFrozenSignal): void {
    const { page, tableKey, since } = signal.data
    if (
      page !== HilosPages.INTEGRATIONS_SECRETS ||
      tableKey !== INTEGRATIONS_SERVICE_KEYS_TABLE
    )
      return
    const result = this.currentServiceKeysWindow()
    if (result?.status.kind !== 'ready') return
    this.retainedServiceKeysWindow = {
      ...result,
      status: { kind: 'frozen', since },
    }
  }

  private currentServiceKeysViewportRequest():
    ServiceKeysViewportRequest | undefined {
    const request = this.serviceKeysViewportRequest
    if (request?.isCurrent()) return request
    return undefined
  }

  /** A pending change can leave the source of a no-id result ambiguous. */
  private knownServiceKeysDescriptor(
    result: RetainedTableWindow,
  ): RetainedTableWindow['descriptor'] {
    const { descriptor } = result
    const pending = this.currentServiceKeysViewportRequest()
    if (
      pending &&
      (pending.supersededDifferentControls ||
        descriptor === undefined ||
        !sameWindowDescriptor(descriptor, pending.descriptor))
    )
      return undefined
    return descriptor
  }

  /** Keep the correlated result for replay without its original request id. */
  private rememberTrackedWindow(
    request: ServiceKeysViewportRequest,
    result: RetainedTableWindow,
  ): void {
    if (this.currentServiceKeysViewportRequest() !== request) return
    this.serviceKeysViewportRequest = undefined
    this.retainedServiceKeysWindow = result
  }

  private handleHandshake(
    signal: HandshakeSignal,
    isCurrent: () => boolean,
  ): void {
    // Apply the welcome's send admission before notifying listeners.
    this.analyticsEnabled = signal.analyticsEnabled
    this.buildValue = signal.build
    this.syncProtectedMode(signal.protectedMode)
    const expected = this.expectedBuild ?? this.latchedBuild
    if (expected === undefined) {
      this.latchedBuild = signal.build
    } else if (signal.build !== expected) {
      this.emitter.emit(
        'buildMismatch',
        { expected, received: signal.build },
        isCurrent,
      )
    }
    if (!isCurrent()) return
    if (signal.sessionCookieName !== undefined) {
      this.sessionCookieNameValue = signal.sessionCookieName
    }
    // Null or absent domain is an answer (host-only cookie), unlike the cookie
    // name above: every welcome replaces the domain the previous welcome stored.
    this.sessionCookieDomainValue = signal.sessionCookieDomain
    // An omitted zone is an answer, unlike the cookie above: a welcome that
    // names none clears the zone the previous welcome stored.
    this.projectTimeZoneValue = signal.projectTimeZone
    // A build listener can replace the socket after admission has changed.
    // The next welcome still owes listeners any status they have yet to see.
    if (
      !isSameProtectedModeStatus(
        this.publishedProtectedModeStatus,
        this.protectedModeStatus,
      )
    ) {
      this.publishProtectedMode(isCurrent)
    }
    if (!isCurrent()) return
    this.rememberMaintenance(signal.protectedMode)
    this.emitter.emit('handshake', signal, isCurrent)
    if (!isCurrent()) return
    // Release the shell after the welcome state and notifications are ready.
    this.releaseFirstFrame(isCurrent)
  }

  /**
   * A login on this connection rotated the session token: hand the ticket over and go
   * get the new cookie.
   *
   * The reconnect is the point of the whole exchange — the cookie can only be set on a
   * 101 — so it happens here rather than being left to the consumer, and it happens
   * after the current delivery finishes: listeners write the cookie synchronously,
   * and the socket that opens next carries it. It also skips the backoff delay, which exists to
   * spread a fleet reconnecting after a restart and would only be a pause the visitor
   * spends logged in on a token the server no longer answers to.
   *
   * A welcome that never named the session cookie leaves nothing to write, so nothing
   * is done at all: reconnecting without the ticket would trade a live session for an
   * anonymous one, and staying put costs only the rotation.
   */
  private handleSessionRotate(signal: SessionRotateSignal): void {
    const cookieName = this.sessionCookieNameValue
    if (cookieName === undefined) {
      return
    }
    const rotation: SessionRotation =
      this.sessionCookieDomainValue === undefined
        ? {
            ticket: signal.ticket,
            cookieName: `${cookieName}${SESSION_ROTATE_COOKIE_SUFFIX}`,
          }
        : {
            ticket: signal.ticket,
            cookieName: `${cookieName}${SESSION_ROTATE_COOKIE_SUFFIX}`,
            cookieDomain: this.sessionCookieDomainValue,
          }
    const generation = this.generation
    this.emitter.emit('sessionRotate', rotation)
    if (generation === this.generation) {
      this.holdReconnectUntilQuiet('rotation', ROTATION_REPLY_GRACE_MS)
    }
  }

  /**
   * The master is leaving the shared entrance and asks this tab to reconnect, which the
   * entrance turns into another master.
   *
   * The move starts after a random delay, the one the first retry of a dropped socket
   * gets: every tab of that master hears the request at once. Until the delay ends the
   * tab works as usual, and an action sent meanwhile is waited for like an earlier one.
   * The delay is no retry, so it leaves the attempt counter and the dragging mark alone.
   *
   * A reconnect already delayed or waiting on this socket is the move, whatever asked
   * for it, so the request adds nothing then.
   */
  private handleConnectionMove(signal: ConnectionMoveSignal): void {
    if (this.heldReconnectTimer !== null) {
      return
    }
    const generation = this.generation
    this.heldReconnectTimer = setTimeout(
      () => {
        this.heldReconnectTimer = null
        this.ifCurrent(generation, () =>
          this.holdReconnectUntilQuiet('move', signal.waitMs),
        )
      },
      computeBackoffDelay(0, this.reconnectOptions, this.random),
    )
  }

  /**
   * Reconnect for a rotation or a move, but not while a tracked action is still
   * unanswered.
   *
   * The login that caused a rotation IS such an action, and its reply is behind this
   * signal on the same wire: the seam announces the rotation from inside the handler,
   * the framework sends the reply once the handler returns. Dropping the socket the
   * moment the signal lands therefore throws away the answer to the very click that
   * started it, and the surface that dispatched it waits forever. Ordering this by
   * hoping the reply arrives in the same batch of frames would be a race decided by
   * TCP; waiting for the ids the socket is actually owed is not.
   *
   * The timer is the other half: a reply that never comes must not strand the
   * ticket until it expires, after which the browser would hold a cookie naming a
   * session that has moved, nor keep the tab on a master that is leaving. When it fires
   * the reconnect happens regardless, and the unanswered action fails the way any
   * dropped action does. It starts even when no reply is owed: a delivery still
   * dispatching keeps the reconnect back, and a listener of a later frame in it can send
   * an action of its own.
   *
   * One socket is replaced once. A rotation takes over a move at either stage, delay or
   * wait, and brings its own limit; a rotation already held keeps the limit it has.
   *
   * @param reason What the reconnect is for.
   * @param limitMs Longest wait for the outstanding replies, in milliseconds.
   */
  private holdReconnectUntilQuiet(
    reason: 'rotation' | 'move',
    limitMs: number,
  ): void {
    if (this.heldReconnect === 'rotation') {
      return
    }
    this.clearHeldReconnectTimer()
    this.heldReconnect = reason
    const generation = this.generation
    this.heldReconnectTimer = setTimeout(() => {
      this.heldReconnectTimer = null
      this.ifCurrent(generation, () => this.releaseHeldReconnect())
    }, limitMs)
    if (this.awaitedReplies.size === 0) {
      this.releaseHeldReconnect()
    }
  }

  /** Notes a reply the socket was owed, and releases the reconnect the last one was holding. */
  private replyArrived(requestId: string | undefined): void {
    if (requestId === undefined) {
      return
    }
    this.awaitedReplies.delete(requestId)
    if (this.awaitedReplies.size === 0 && this.heldReconnect !== null) {
      this.releaseHeldReconnect()
    }
  }

  /** Reconnect only after the outermost synchronous delivery has dispatched its tail. */
  private releaseHeldReconnect(): void {
    if (this.heldReconnect === null || this.deliveryDepth > 0) {
      return
    }
    this.heldReconnect = null
    this.reconnectNow()
  }

  /** Drops the current socket and opens the next one without waiting out a backoff delay. */
  private reconnectNow(): void {
    this.clearHeldReconnect()
    // Bumped before the close, not only by openSocket() after it: a socket that reports
    // its close synchronously would otherwise still be current, and its handler would
    // schedule a second, delayed reconnect on top of the one opening here.
    const generation = ++this.generation
    this.clearReconnectTimer()
    this.stopKeepalive()
    this.closeSocket()
    this.reconnectAttempt = 0
    this.setReconnectDragging(false)
    if (generation !== this.generation) {
      return
    }
    this.setState('reconnecting')
    this.ifCurrent(generation, () => this.openSocket())
  }

  /**
   * A pushed frame is a phase transition, not a re-announcement — the daemon sends
   * it exactly when the mode goes on or off — so it is stored and reported without
   * comparing it to the current state. A comparison would be a second opinion about
   * a state this side does not own: the daemon speaks on the phase, and a frame that
   * repeats what this client already holds still means the phase moved under it.
   * Until HIL-718 the initiator was the standing proof of that — left out of the
   * "mode on" push, it held the mode off all the way to the lift, and comparing
   * would have made the one admin who ran the restore the one client that never
   * reloads. That browser is pushed to like every other now, and the rule stays for
   * the reason above rather than for that example.
   */
  private handleProtectedMode(signal: ProtectedModeSignal): void {
    this.keepPassWhileTheWindowIsOpen(signal.state)
    this.rememberMaintenance(signal.state)
    this.protectedModeStatus = signal.state
    this.publishProtectedMode()
  }

  private publishProtectedMode(isCurrent?: () => boolean): void {
    this.publishedProtectedModeStatus = this.protectedModeStatus
    this.emitter.emit(
      'protectedMode',
      this.publishedProtectedModeStatus,
      isCurrent,
    )
  }

  /**
   * Stores the state a welcome re-announced before notifying listeners.
   *
   * This is also where a presented pass gets its answer. A frozen node has no agent
   * left to compose a refusal, so a wrong key is answered by the welcome that comes
   * back still locking this connection out — and that silence is what becomes
   * `passRejected`, rather than being left to look like nothing happened.
   */
  private syncProtectedMode(status: ProtectedModeStatus): void {
    const answered: ProtectedModeStatus =
      status.active && this.presentedPass !== undefined
        ? { ...status, passRejected: true }
        : status

    // After the rejection is read off it, never before: a wrong key is answered by a
    // welcome that still locks this connection out, and that welcome describes a
    // window which is very much open.
    this.keepPassWhileTheWindowIsOpen(answered)
    if (isSameProtectedModeStatus(this.protectedModeStatus, answered)) return

    this.protectedModeStatus = answered
  }

  /**
   * Drops a presented pass as soon as a frame says the window that minted it is over.
   *
   * One rule for both frames, because both can be the one that brings the news: a tab
   * that was disconnected when the mode lifted learns it from the welcome of the socket
   * that comes back. `acceptsPass` is the row's own bit and says nothing about this
   * connection, which is what makes it usable here — it stays true for the verifier
   * already admitted, and goes false on the lift and on the operator closing back, the
   * two moments the row voids every hash it holds. Dropped before the event, so a
   * listener reading the connection sees a key that opens something or none at all.
   *
   * @param status The state the frame announced.
   */
  private keepPassWhileTheWindowIsOpen(status: ProtectedModeStatus): void {
    if (!status.acceptsPass) {
      this.forgetProtectedModePass()
    }
  }

  /**
   * The socket url, carrying the zone this browser runs in and a presented pass,
   * so both are known on the 101.
   *
   * The zone is read again for every socket, because the system zone may change
   * while the page lives. It is the browser's own, never the person's zone or the
   * project's; a browser that cannot say leaves the parameter out. The configured
   * query keeps its pairs in their order, less any copy of the reserved
   * {@link BROWSER_TIME_ZONE_PARAM}.
   */
  private socketUrl(): string {
    const queryStart = this.url.indexOf('?')
    const address = queryStart === -1 ? this.url : this.url.slice(0, queryStart)
    const query = queryStart === -1 ? '' : this.url.slice(queryStart + 1)
    const pairs =
      query === ''
        ? []
        : query
            .split('&')
            .filter(
              (pair) => !new URLSearchParams(pair).has(BROWSER_TIME_ZONE_PARAM),
            )

    const browserTimeZone = readBrowserTimeZone()
    if (browserTimeZone !== null) {
      pairs.push(
        `${BROWSER_TIME_ZONE_PARAM}=${encodeURIComponent(browserTimeZone)}`,
      )
    }
    if (this.presentedPass !== undefined) {
      pairs.push(
        `${PROTECTED_MODE_PASS_PARAM}=${encodeURIComponent(this.presentedPass)}`,
      )
    }

    return pairs.length === 0 ? address : `${address}?${pairs.join('&')}`
  }

  private scheduleReconnect(): void {
    const generation = this.generation
    const delay = computeBackoffDelay(
      this.reconnectAttempt,
      this.reconnectOptions,
      this.random,
    )
    // Off the attempt this pause belongs to, so the mark appears with the first
    // pause that has nowhere left to grow rather than one attempt behind it.
    this.setReconnectDragging(
      isReconnectDragging(this.reconnectAttempt, this.reconnectOptions),
    )
    this.reconnectAttempt += 1
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null
      this.ifCurrent(generation, () => this.openSocket())
    }, delay)
  }

  private clearReconnectTimer(): void {
    if (this.reconnectTimer !== null) {
      clearTimeout(this.reconnectTimer)
      this.reconnectTimer = null
    }
  }

  private startKeepalive(): void {
    this.keepaliveTimer = setInterval(() => {
      this.socket?.send(KEEPALIVE_TEXT_PING)
    }, this.keepaliveIntervalMs)
  }

  private stopKeepalive(): void {
    if (this.keepaliveTimer !== null) {
      clearInterval(this.keepaliveTimer)
      this.keepaliveTimer = null
    }
  }

  /** Forgets what the socket was owed, and any reconnect delayed or waiting on it. */
  private clearHeldReconnect(): void {
    this.awaitedReplies.clear()
    this.heldReconnect = null
    this.clearHeldReconnectTimer()
  }

  private clearHeldReconnectTimer(): void {
    if (this.heldReconnectTimer !== null) {
      clearTimeout(this.heldReconnectTimer)
      this.heldReconnectTimer = null
    }
  }

  private closeSocket(): void {
    this.analyticsEnabled = false
    if (this.socket === null) {
      return
    }
    try {
      this.socket.close()
    } catch {
      // A socket already closed by the peer may throw; the instance is
      // discarded either way.
    }
    this.socket = null
  }

  private setState(state: ConnectionState): void {
    if (this.currentState === state) {
      return
    }
    this.currentState = state
    if (state !== 'connected') {
      this.resetTableWindowRequests()
    }
    this.emitter.emit('state', state)
    // Nothing is going to answer on this socket, so the hold would become a blank
    // screen with no end to it. Fail open: draw the ordinary shell, which is
    // exactly what an unreachable node showed before any of this existed. Last,
    // for the same reason as on the welcome — the shell it wakes reads a
    // connection that has already moved.
    if (state === 'reconnecting' || state === 'disconnected') {
      this.releaseFirstFrame()
    }
  }

  /** Announces the dragging repair on the change alone, exactly as {@link setState} does. */
  private setReconnectDragging(next: boolean): void {
    if (this.reconnectDraggingFlag === next) {
      return
    }
    this.reconnectDraggingFlag = next
    this.emitter.emit('reconnectDragging', next)
  }

  /**
   * Start the backstop that ends the hold when no frame does.
   *
   * Armed only where there is a hold to end: a browser with no hint is not
   * waiting for anything, and giving it a timer would mean every ordinary load
   * pays for a defect it never had.
   */
  private armFirstFrameHold(): void {
    if (!this.firstFrameHeldFlag || this.firstFrameHoldTimer !== null) {
      return
    }
    this.firstFrameHoldTimer = setTimeout(() => {
      this.releaseFirstFrame()
    }, FIRST_FRAME_HOLD_TIMEOUT_MS)
  }

  /**
   * Let the shell draw, once and for good.
   *
   * Idempotent because all three of its callers race by design — the welcome, a
   * dropped socket and the deadline are alternatives, not a sequence — and
   * whichever gets there first is the one whose verdict the shell already drew.
   */
  private releaseFirstFrame(isCurrent?: () => boolean): void {
    if (this.firstFrameHoldTimer !== null) {
      clearTimeout(this.firstFrameHoldTimer)
      this.firstFrameHoldTimer = null
    }
    if (!this.firstFrameHeldFlag) {
      return
    }
    this.firstFrameHeldFlag = false
    this.emitter.emit('firstFrameHold', false, isCurrent)
  }

  /**
   * Write down what this frame said about maintenance, for the next load to act
   * on.
   *
   * `acceptsPass` counts as maintenance and not only `active`, because an
   * admitted verifier is told `active: false` — the freeze is off for this
   * connection alone. Judged by `active` he would clear the hint on arrival and
   * then flash the shell on every reload he makes inside the window, which is
   * the one window where reloads are frequent.
   *
   * @param status The state the frame announced.
   */
  private rememberMaintenance(status: ProtectedModeStatus): void {
    writeProtectedModeHint(status.active || status.acceptsPass)
  }
}
