import { expectBreadcrumbLabels } from './breadcrumb.js'
import type { Expect, Locator, Page, WebSocket } from '@playwright/test'
import {
  AUTH_ACTION_COMPLETE_REGISTRATION,
  AUTH_ACTION_DISMISS_SESSION_ACK,
} from '../core/src/auth/authProtocol.js'
import { parseSignalValue } from '../core/src/base/index.js'
import {
  FIELD_ENTRY_KEY,
  FIELD_TYPE,
  SIGNAL_TYPE_ANALYTICS_ENTRY,
} from '../core/src/protocol/constants.js'
import { resolveHilosPath } from '../core/src/routing/hilosAdmin.js'
import { HilosPages } from '../core/src/routing/hilosPages.js'
import {
  countAnalyticsBrowserEntries,
  type AnalyticsBrowserEntrySource,
} from '../scripts/analyticsBrowserEntry.mjs'
import {
  countAnalyticsSettingChanges,
  readAnalyticsSessionlessRequest,
  type SessionlessRequestProbe,
} from '../scripts/analyticsCluster.mjs'
import {
  readAnalyticsVisit,
  type AnalyticsVisitExpectedAction,
  type AnalyticsVisitProbe,
  type AnalyticsVisitProbeResult,
  type AnalyticsVisitReadyResult,
  type AnalyticsVisitWaitingResult,
} from '../scripts/analyticsVisit.mjs'
import { deliveryObject, type DeliveryFrameLog } from './deliveryFrames.js'
import {
  expectReaderMillisecondMoment,
  readerMillisecondMoment,
} from './moments.js'
import { shownByTestId } from './table.js'
import {
  createSocketFrameReader,
  watchSocketFrames,
  type SocketFrame,
} from './socket.js'

/**
 * Analytics section checks all three kits must meet alike. Tests, their order
 * and navigation stay in each demo's spec.
 */

export type {
  AnalyticsVisitExpectedAction,
  AnalyticsVisitProbe,
  AnalyticsVisitProbeResult,
  AnalyticsVisitReadyResult,
  AnalyticsVisitWaitingResult,
}

/** The bounded snapshot returned by the non-production analytics probe. */
export interface AnalyticsBrowserSession {
  readonly browserSessionId: number | null
  readonly actionNames: readonly string[]
}

/**
 * Read the latest loaded browser session of a user in one command round trip.
 * The caller binds the stand address and polls until the writer has caught up.
 *
 * @param sendCommand The stand's command-channel request function.
 * @param userId The last signed-in user's positive integer id.
 */
export async function readAnalyticsBrowserSession(
  sendCommand: (
    command: string,
    payload: Record<string, unknown>,
  ) => Promise<Record<string, unknown>>,
  userId: number,
): Promise<AnalyticsBrowserSession> {
  if (!Number.isSafeInteger(userId) || userId <= 0) {
    throw new Error('Analytics probe needs a positive integer userId')
  }

  const { browserSessionId, actionNames } = await sendCommand(
    'test:analytics:browser-session',
    { userId },
  )
  if (
    !(
      browserSessionId === null ||
      (typeof browserSessionId === 'number' &&
        Number.isSafeInteger(browserSessionId) &&
        browserSessionId > 0)
    ) ||
    !Array.isArray(actionNames) ||
    actionNames.length > 50 ||
    !actionNames.every((name): name is string => typeof name === 'string') ||
    (browserSessionId === null && actionNames.length !== 0)
  ) {
    throw new Error('Invalid analytics browser-session probe reply')
  }

  return { browserSessionId, actionNames }
}

/** How long a stand's analytics agents may take to start and report. */
export const ANALYTICS_WRITER_TIMEOUT_MS = 20_000

/** One action of a browser session, as the session page draws its row. */
export interface AnalyticsActionRow {
  rowKey: number
  createdTs: number
  pageName: string | null
  actionName: string
}

/** The frames of the browser-session page a spec observes on the socket. */
export interface AnalyticsFrame {
  type: string
  data: {
    page?: string
    tableKey?: string
    rows?: Array<{
      rowKey: number
      slots: { action: Omit<AnalyticsActionRow, 'rowKey'> }
    }>
    payload?: {
      data?: {
        browserSession?: {
          id: number
          browser: string
          lastSignedInUserId: number
          lastSignedInUserLabel: string
        }
      }
    }
  }
}

/** A frame as parsed and as received, for a check on its raw text. */
export interface AnalyticsFrameLog {
  wire: AnalyticsFrame
  raw: string
}

/** One complete overview reply, kept separate from the production projection. */
export interface AnalyticsOverviewSnapshot {
  readonly timeZone: string
  readonly weekStartTs: number
  readonly dayStartTs: number
  readonly hourStartTs: number
  readonly asOfTs: number
  readonly visitorsThisWeek: number
  readonly visitorsToday: number
  readonly visitorsThisHour: number
}

const SESSION_PAGE = 'hilos_analytics_browser_session'
const ACTIONS_TABLE = 'hilosAnalyticsActions'
const SESSIONS_TABLE = 'hilos-analytics-browser-sessions-table'
const SESSION_LINK = 'hilos-analytics-session-link'
const SESSION_BROWSER = 'hilos-analytics-browser-session-browser'
const SESSION_PERSON = 'hilos-analytics-browser-session-person'
const ANALYTICS_LEAD =
  'What a browser session did, in order, and which sessions a person signed into.'
/**
 * The sign the section draws for an absent page name — the core's
 * `ANALYTICS_NO_VALUE` (core/src/admin/analytics/hilosAnalytics.ts). This
 * folder imports nothing of the core, so the sign is repeated here.
 */
const ANALYTICS_NO_VALUE_TEXT = '—'

const PEOPLE_PAGE = 'hilos_analytics_people'
const PEOPLE_TABLE = 'hilosAnalyticsPeople'
const PEOPLE_HANDLE = 'hilos-analytics-people-table'

export const ANALYTICS_SESSION_LIST_PATH = '/hilos/analytics/browser-sessions'
export const ANALYTICS_SESSION_LIST_HANDLE =
  'hilos-analytics-browser-session-list-table'

/** Resolve the address of one browser-session entity. */
export function analyticsBrowserSessionPath(browserSessionId: number): string {
  return resolveHilosPath(HilosPages.ANALYTICS_BROWSER_SESSION, {
    browserSessionId: String(browserSessionId),
  })
}

const SESSION_LIST_PAGE = 'hilos_analytics_browser_sessions'
const SESSION_LIST_TABLE = 'hilosAnalyticsBrowserSessionList'
const SESSION_LIST_LINK = 'hilos-analytics-browser-session-list-session'
const peopleSurface = {
  page: PEOPLE_PAGE,
  table: PEOPLE_TABLE,
  handle: PEOPLE_HANDLE,
  link: 'hilos-analytics-person-link',
}
const sessionListSurface = {
  page: SESSION_LIST_PAGE,
  table: SESSION_LIST_TABLE,
  handle: ANALYTICS_SESSION_LIST_HANDLE,
  link: SESSION_LIST_LINK,
}

/** A command-channel request function, as the stand's address binds it. */
type SendCommand = Parameters<typeof readAnalyticsBrowserSession>[0]
const ROTATE_ANALYTICS = 'test:analytics:rotate'

/**
 * Wait on the real journal writer for a session and, when given, its action.
 * When expecting registration completion, the snapshot must contain that action
 * and a later session acknowledgment dismissal sent by Continue.
 *
 * It rotates the journal of every named node before each probe, so the writer
 * loads what the node holds now instead of what the next rotation would bring.
 *
 * @param expect The calling spec's Playwright expect.
 * @param sendCommand The stand's command-channel request function; it also
 *   carries the probe.
 * @param userId The last signed-in user's positive integer id.
 * @param expectedAction An action whose arrival the caller needs to observe.
 * @param journals The request function of every node whose journal may hold
 *   the wanted rows; the probe's own node by default.
 */
export async function waitAnalyticsBrowserSession(
  expect: Expect,
  sendCommand: SendCommand,
  userId: number,
  expectedAction?: string,
  journals: readonly SendCommand[] = [sendCommand],
): Promise<AnalyticsBrowserSession> {
  const hasExpectedActions = (actionNames: readonly string[]): boolean => {
    if (expectedAction === undefined) return true

    const actionIndex = actionNames.indexOf(expectedAction)
    return (
      actionIndex !== -1 &&
      (expectedAction !== AUTH_ACTION_COMPLETE_REGISTRATION ||
        actionNames.includes(AUTH_ACTION_DISMISS_SESSION_ACK, actionIndex + 1))
    )
  }

  await expect
    .poll(async () => {
      await Promise.all(journals.map((send) => send(ROTATE_ANALYTICS, {})))
      const session = await readAnalyticsBrowserSession(sendCommand, userId)
      return (
        session.browserSessionId !== null &&
        hasExpectedActions(session.actionNames)
      )
    })
    .toBe(true)
  const session = await readAnalyticsBrowserSession(sendCommand, userId)
  expect(session.browserSessionId).not.toBeNull()
  if (expectedAction !== undefined) {
    expect(
      hasExpectedActions(session.actionNames),
      `Expected action sequence for ${expectedAction} in [${session.actionNames.join(', ')}]`,
    ).toBe(true)
  }
  return session
}

/** One application socket of a watched opening, as its arrival is judged. */
interface AnalyticsEntrySocket {
  /**
   * Whether the socket's first welcome lets the arrival through: analytics
   * enabled and no protected mode over this connection. Undefined before it.
   */
  readonly admitted: boolean | undefined
  /** The arrival frames sent on the socket, with its verdict at that moment. */
  readonly sent: readonly {
    readonly admitted: boolean | undefined
    readonly frame: Readonly<Record<string, unknown>>
  }[]
}

/** The sockets of one opening of a page, in the order the page opened them. */
export interface AnalyticsBrowserEntryLog {
  readonly sockets: readonly AnalyticsEntrySocket[]
  /** Stop observing and take every listener off. */
  stop(): void
}

/**
 * Keep the arrivals one opening of a page sends, socket by socket. Arm it before
 * the navigation and stop it in `finally`: a second document in the same tab is
 * an arrival of its own and would read here as a wrong key.
 *
 * The log keeps arrival frames and each welcome's verdict, nothing else. Other
 * outgoing frames carry what the person types, a password among them, so they
 * are dropped as they pass.
 *
 * @param page The page whose sockets are observed.
 */
export function watchAnalyticsBrowserEntries(
  page: Page,
): AnalyticsBrowserEntryLog {
  const sockets: AnalyticsEntrySocket[] = []
  const detach: (() => void)[] = []
  const opened = (socket: WebSocket) => {
    let admitted: boolean | undefined
    const sent: AnalyticsEntrySocket['sent'][number][] = []
    sockets.push({
      get admitted() {
        return admitted
      },
      sent,
    })
    const read = createSocketFrameReader(sockets.length)
    const received = ({ payload }: { payload: string | Buffer }) => {
      if (admitted !== undefined) return
      for (const { wire } of read(payload)) {
        const parsed = parseSignalValue(wire)
        if (parsed.ok && parsed.signal.kind === 'handshake') {
          const { analyticsEnabled, protectedMode } = parsed.signal
          admitted = analyticsEnabled && !protectedMode.active
          return
        }
      }
    }
    const sending = ({ payload }: { payload: string | Buffer }) => {
      // The name first: neither a keepalive nor an upload chunk is JSON.
      if (
        typeof payload !== 'string' ||
        !payload.includes(SIGNAL_TYPE_ANALYTICS_ENTRY)
      ) {
        return
      }
      const frame = deliveryObject(JSON.parse(payload))
      if (frame[FIELD_TYPE] === SIGNAL_TYPE_ANALYTICS_ENTRY) {
        sent.push({ admitted, frame })
      }
    }
    socket.on('framereceived', received)
    socket.on('framesent', sending)
    detach.push(() => {
      socket.off('framereceived', received)
      socket.off('framesent', sending)
    })
  }
  page.on('websocket', opened)

  return {
    sockets,
    stop() {
      page.off('websocket', opened)
      for (const off of detach.splice(0)) off()
    },
  }
}

/**
 * Read the key of every arrival sent so far, refusing what no waiting can mend:
 * an arrival on a socket that was not let to send one, a second one on the same
 * socket, a field that differs from the source, and a key of another arrival.
 *
 * A refusal names the socket and the fields, never their values.
 *
 * @param log The log {@link watchAnalyticsBrowserEntries} keeps.
 * @param source The source the opened link names, written out by the spec.
 * @returns One key per frame, so a repeat of one arrival repeats its key.
 */
function analyticsBrowserEntryKeys(
  log: AnalyticsBrowserEntryLog,
  source: AnalyticsBrowserEntrySource,
): string[] {
  const expected: Record<string, unknown> = {
    [FIELD_TYPE]: SIGNAL_TYPE_ANALYTICS_ENTRY,
    ...source,
  }
  const keys: string[] = []
  for (const [index, { sent }] of log.sockets.entries()) {
    const socket = `Socket ${index + 1}`
    if (sent.length > 1) {
      throw new Error(`${socket} sent ${sent.length} analytics arrivals`)
    }
    for (const { admitted, frame } of sent) {
      if (admitted !== true) {
        throw new Error(`${socket} sent an analytics arrival without admission`)
      }
      const { [FIELD_ENTRY_KEY]: key, ...fields } = frame
      const wrong = [
        ...new Set([...Object.keys(expected), ...Object.keys(fields)]),
      ].filter((field) => fields[field] !== expected[field])
      if (wrong.length > 0) {
        throw new Error(
          `${socket} sent an analytics arrival with wrong ${wrong.join(', ')}`,
        )
      }
      if (typeof key !== 'string' || !/^[0-9a-f]{32}$/.test(key)) {
        throw new Error(`${socket} sent an analytics arrival without a key`)
      }
      if (keys.length > 0 && keys[0] !== key) {
        throw new Error(`${socket} sent the key of another analytics arrival`)
      }
      keys.push(key)
    }
  }

  return keys
}

/**
 * Return the arrival key of one standalone document opening, for a visit probe.
 *
 * Arm {@link watchAnalyticsBrowserEntries} before navigating and stop it in
 * `finally`. This helper validates the log through
 * {@link analyticsBrowserEntryKeys} and requires exactly one admitted socket
 * with one arrival: a reconnect keeps its key on the earliest server receipt,
 * while a reload, history return or internal navigation emits no new key.
 * Actions in another tab or after a reconnect need their own standalone
 * `navigate` opening with its own key. Keep the returned key inside the test;
 * failures never quote it or source values.
 *
 * @param log The log {@link watchAnalyticsBrowserEntries} keeps for the opening.
 * @param source The arrival source the opened URL carries.
 * @returns The validated 32-character lowercase hex arrival key.
 */
export function analyticsVisitEntryKey(
  log: AnalyticsBrowserEntryLog,
  source: AnalyticsBrowserEntrySource,
): string {
  const keys = analyticsBrowserEntryKeys(log, source)
  const admitted = log.sockets.filter((socket) => socket.admitted === true)
  if (
    admitted.length !== 1 ||
    keys.length !== 1 ||
    admitted[0].sent.length !== 1
  ) {
    throw new Error(
      'Analytics visit probe requires one admitted socket with one arrival',
    )
  }

  return keys[0]
}

/**
 * Wait until every admitted socket of the opening has sent its one arrival, all
 * under one key and with exactly this source. A missing arrival runs the wait
 * out; a wrong, repeated or uninvited one fails it at once.
 *
 * The welcomes say how many arrivals are owed, not the arrivals themselves, so a
 * socket that skipped its own is not mistaken for one that was never admitted.
 *
 * @param expect The calling spec's Playwright expect.
 * @param log The log {@link watchAnalyticsBrowserEntries} keeps.
 * @param source The source the opened link names, written out by the spec.
 * @param sockets How many admitted sockets the scenario has opened at least. A
 *   reconnect it did not plan is allowed and owes its arrival like the others.
 */
export async function expectAnalyticsBrowserEntrySent(
  expect: Expect,
  log: AnalyticsBrowserEntryLog,
  source: AnalyticsBrowserEntrySource,
  sockets: number,
): Promise<void> {
  await expect
    .poll(
      () => {
        analyticsBrowserEntryKeys(log, source)
        const admitted = log.sockets.filter((socket) => socket.admitted)
        return (
          Math.max(0, sockets - admitted.length) +
          admitted.filter(({ sent }) => sent.length === 0).length
        )
      },
      {
        message: `analytics arrivals still owed by ${sockets} or more admitted sockets`,
      },
    )
    .toBe(0)
}

function readAnalyticsBrowserEntryCount(
  sendCommand: SendCommand,
  log: AnalyticsBrowserEntryLog,
  source: AnalyticsBrowserEntrySource,
): Promise<number> {
  return countAnalyticsBrowserEntries(
    sendCommand,
    analyticsBrowserEntryKeys(log, source),
    source,
  )
}

/**
 * Wait on the real journal writer until the arrivals of one opening have become
 * exactly one loaded entry with this source.
 *
 * The journal is rotated before each probe, so the writer loads what the node
 * holds now. Only a successful zero is asked again: a refusal, an impossible
 * reply or a wrong arrival seen meanwhile fails the wait at once. The sent
 * arrivals are judged once more after the entry was found.
 *
 * @param expect The calling spec's Playwright expect.
 * @param sendCommand The stand's command-channel request function; it carries
 *   both the rotation and the probe.
 * @param log The log {@link watchAnalyticsBrowserEntries} keeps.
 * @param source The source the opened link names, written out by the spec.
 * @param sockets How many admitted sockets the scenario has opened at least.
 * @param options Whether to validate the rotation reply before reading the count.
 */
export async function waitAnalyticsBrowserEntry(
  expect: Expect,
  sendCommand: SendCommand,
  log: AnalyticsBrowserEntryLog,
  source: AnalyticsBrowserEntrySource,
  sockets: number,
  { requireRotationReply = false }: { requireRotationReply?: boolean } = {},
): Promise<void> {
  await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)
  await expect
    .poll(async () => {
      if (requireRotationReply) await rotateAnalyticsJournal(sendCommand)
      else await sendCommand(ROTATE_ANALYTICS, {})
      return readAnalyticsBrowserEntryCount(sendCommand, log, source)
    })
    .toBe(1)
  await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)
}

/** Keep server messages and connection details out of cluster analytics failures. */
function clusterAnalyticsChannel(send: SendCommand): SendCommand {
  return async (command, payload) => {
    try {
      return await send(command, payload)
    } catch {
      throw new Error(`Analytics command failed: ${command}`)
    }
  }
}

async function rotateAnalyticsJournal(send: SendCommand): Promise<void> {
  const reply = await clusterAnalyticsChannel(send)(ROTATE_ANALYTICS, {})
  if (
    typeof reply !== 'object' ||
    reply === null ||
    Array.isArray(reply) ||
    Object.keys(reply).length !== 1 ||
    !Object.hasOwn(reply, 'rotated') ||
    typeof reply.rotated !== 'boolean'
  ) {
    throw new Error('Invalid analytics journal rotation reply')
  }
}

async function rotateClusterAnalyticsJournals(
  journals: readonly SendCommand[],
): Promise<void> {
  await Promise.all(journals.map(rotateAnalyticsJournal))
}

/**
 * Wait until one published visit proves every expected action occurrence past
 * the requested generation threshold.
 *
 * Before each read it rotates every named journal node in parallel; a node
 * answering `{ rotated: false }` is allowed, while a rotation failure or
 * malformed reply aborts immediately. Only a valid `waiting` reply is polled
 * again, and the first valid `ready` reply is returned directly without an
 * extra probe request. Neither errors nor poll timeouts include probe or reply
 * contents.
 *
 * @param expect The calling spec's Playwright expect.
 * @param sendCommand The stand's command-channel request function for the probe.
 * @param probe Generation threshold and expected action occurrences.
 * @param journals Non-empty list of node channels whose journals to rotate
 *   before each probe; defaults to `[sendCommand]`.
 * @returns The proven visit coordinates from the `ready` reply.
 */
export async function waitAnalyticsVisit(
  expect: Expect,
  sendCommand: SendCommand,
  probe: AnalyticsVisitProbe,
  journals: readonly SendCommand[] = [sendCommand],
): Promise<AnalyticsVisitReadyResult> {
  if (journals.length === 0) {
    throw new Error('Analytics visit wait requires at least one journal node')
  }

  let ready: AnalyticsVisitReadyResult | undefined
  await expect
    .poll(
      async () => {
        await rotateClusterAnalyticsJournals(journals)
        const result = await readAnalyticsVisit(sendCommand, probe)
        if (result.state === 'ready') {
          ready = result
          return true
        }
        return false
      },
      { message: 'Analytics visit probe did not become ready' },
    )
    .toBe(true)

  if (ready === undefined) {
    throw new Error('Analytics visit probe did not return a ready result')
  }

  return ready
}

function trackLoadedAnalyticsFact(
  read: () => Promise<boolean>,
  fact: string,
  alreadyLoaded = false,
): () => Promise<boolean> {
  let matched = alreadyLoaded
  return async () => {
    const found = await read()
    if (matched && !found) {
      throw new Error(`A loaded analytics ${fact} disappeared`)
    }
    matched = found
    return found
  }
}

interface ClusterAnalyticsDelivery {
  readonly journals: readonly SendCommand[]
  readonly reader: SendCommand
  readonly browserEntry: {
    readonly log: AnalyticsBrowserEntryLog
    readonly source: AnalyticsBrowserEntrySource
    readonly sockets: number
    /** The caller already proved delivery before reconnecting the tab. */
    readonly alreadyLoaded?: boolean
  }
  readonly request: SessionlessRequestProbe
  readonly setting: {
    readonly key: string
    readonly before: number
    readonly replicas: readonly {
      readonly before: number
      readonly read: () => Promise<number>
    }[]
  }
  readonly sendControlRequests: () => Promise<
    readonly SessionlessRequestProbe[]
  >
}

/**
 * Wait for loaded analytics facts and settings replica receipt. Once they are
 * observed, call the scenario once to send a fresh control request per journal node.
 * The journal files of each node load in order, so wait for all control facts
 * and read the original facts once more after rotating every journal again.
 */
export async function waitClusterAnalyticsDelivery(
  expect: Expect,
  {
    journals,
    reader,
    browserEntry,
    request,
    setting,
    sendControlRequests,
  }: ClusterAnalyticsDelivery,
): Promise<void> {
  const { log, source, sockets, alreadyLoaded } = browserEntry
  await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)

  const entryChannel = clusterAnalyticsChannel(reader)
  const readEntry = trackLoadedAnalyticsFact(
    async () =>
      (await readAnalyticsBrowserEntryCount(entryChannel, log, source)) === 1,
    'browser entry',
    alreadyLoaded,
  )
  const trackRequest = (probe: SessionlessRequestProbe) =>
    trackLoadedAnalyticsFact(
      async () =>
        (await readAnalyticsSessionlessRequest(reader, probe)) === 'match',
      'sessionless request',
    )
  const readRequest = trackRequest(request)
  let lastSettingCount = setting.before
  const readSetting = async () => {
    const count = await countAnalyticsSettingChanges(reader, setting.key)
    if (count < lastSettingCount || count - setting.before > 1) {
      throw new Error('Unexpected analytics setting-changes count')
    }
    lastSettingCount = count
    return count > setting.before
  }
  const readReplicas = setting.replicas.map(({ before, read }) => {
    let lastCount = before
    return async () => {
      const count = await read()
      if (count < lastCount) {
        throw new Error('A cluster settings replica count decreased')
      }
      lastCount = count
      return count > before
    }
  })
  const originals = [readEntry, readRequest, readSetting, ...readReplicas]
  const waitForFacts = (
    reads: readonly (() => Promise<boolean>)[],
    message: string,
  ) => {
    let pending = [...reads]
    return expect
      .poll(
        async () => {
          await rotateClusterAnalyticsJournals(journals)
          const found = await Promise.all(pending.map((read) => read()))
          pending = pending.filter((_, index) => !found[index])
          return pending.length === 0
        },
        { message },
      )
      .toBe(true)
  }

  await waitForFacts(
    originals,
    'Cluster analytics facts and settings replica receipt',
  )

  const controls = await sendControlRequests()
  const probeIds = new Set([
    request.probeId,
    ...controls.map(({ probeId }) => probeId),
  ])
  if (
    controls.length !== journals.length ||
    probeIds.size !== controls.length + 1
  ) {
    throw new Error(
      'Expected one fresh analytics control request per journal node',
    )
  }
  await waitForFacts(
    controls.map(trackRequest),
    'Loaded analytics control requests from all journal nodes',
  )

  await rotateClusterAnalyticsJournals(journals)
  // The original observations are already present, so any regression throws.
  await Promise.all(originals.map((read) => read()))
  await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)
}

/** Real requests for one table surface, in the order the browser sent them. */
function analyticsViewports(
  log: DeliveryFrameLog,
  surface: typeof peopleSurface,
) {
  return log.sent.filter(({ wire }) => {
    const request = deliveryObject(wire)
    return (
      request.type === 'table_viewport' &&
      request.page === surface.page &&
      request.tableKey === surface.table
    )
  })
}

/**
 * Settle a table request on its correlated daemon reply and drawn row keys.
 * The returned filter is the actual captured context, independent of the core.
 */
async function expectAnalyticsWindow(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  surface: typeof peopleSurface,
  period: 'today' | 'this-hour' | 'this-week' | undefined,
  after = 0,
) {
  const latest = () => {
    const sent = log.sent
      .slice(after)
      .filter(({ wire }) => {
        const request = deliveryObject(wire)
        return (
          request.type === 'table_viewport' &&
          request.page === surface.page &&
          request.tableKey === surface.table
        )
      })
      .at(-1)
    const request = deliveryObject(sent?.wire)
    if (!sent || typeof request.requestId !== 'string') return undefined
    const frame = log.packets
      .filter((packet) => packet.socket === sent.socket && packet.at >= sent.at)
      .flatMap((packet) => packet.frames)
      .find(({ wire }) => {
        const response = deliveryObject(wire)
        const data = deliveryObject(response.data)
        return (
          response.type === 'table_window' &&
          data.page === surface.page &&
          data.tableKey === surface.table &&
          data.requestId === request.requestId
        )
      })
    return frame ? { request, frame } : undefined
  }
  await expect.poll(latest).toBeDefined()
  const { request, frame } = latest()!
  expect(frame.failure).toBeUndefined()
  const window = deliveryObject(deliveryObject(frame.wire).data)
  expect(window.rows).toEqual(expect.any(Array))
  const rows = (window.rows as unknown[]).map(deliveryObject)
  for (const row of rows) {
    expect(Number.isSafeInteger(row.rowKey)).toBe(true)
    expect(row.rowKey).toBeGreaterThan(0)
  }
  const filter = deliveryObject(request.filter)
  const context = {
    timeZone: filter.timeZone,
    weekStartTs: filter.weekStartTs,
    dayStartTs: filter.dayStartTs,
    hourStartTs: filter.hourStartTs,
  }
  expect(filter).toEqual({ ...context, ...(period ? { period } : {}) })
  expect(context.timeZone).toEqual(expect.any(String))
  for (const moment of [
    context.weekStartTs,
    context.dayStartTs,
    context.hourStartTs,
  ]) {
    expect(Number.isSafeInteger(moment)).toBe(true)
    expect(moment).toBeGreaterThan(0)
  }
  const table = page.getByTestId(surface.handle)
  await expect(shownByTestId(table, 'hilos-table-loading')).toHaveCount(0)
  await expect
    .poll(() =>
      shownByTestId(table, surface.link).evaluateAll((links) =>
        links.map((link) => Number(link.getAttribute('data-record'))),
      ),
    )
    .toEqual(rows.map((row) => row.rowKey))
  expect(Number.isSafeInteger(window.totalCount)).toBe(true)
  expect(window.totalCount).toBeGreaterThanOrEqual(rows.length)
  expect(typeof window.totalExact).toBe('boolean')
  if (rows.length > 0) {
    const first = Number(window.rowsBefore ?? 0) + 1
    await expect(table.getByTestId('hilos-table-count')).toHaveText(
      `${first} – ${first + rows.length - 1} of ${window.totalCount}${window.totalExact ? '' : '+'}`,
    )
  }
  return { request, window, rows, context }
}

/** Real People viewport requests in send order. */
export function analyticsPeopleViewports(log: DeliveryFrameLog) {
  return analyticsViewports(log, peopleSurface)
}

/** Real browser-session list viewport requests in send order. */
export function analyticsSessionListViewports(log: DeliveryFrameLog) {
  return analyticsViewports(log, sessionListSurface)
}

/** Settle People on its correlated reply and drawn row keys. */
export function expectAnalyticsPeopleWindow(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  period: 'today' | 'this-hour' | 'this-week' | undefined,
  after = 0,
) {
  return expectAnalyticsWindow(expect, page, log, peopleSurface, period, after)
}

/** Settle the list on its correlated reply and drawn public session keys. */
export function expectAnalyticsSessionListWindow(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  period: 'today' | 'this-hour' | 'this-week' | undefined,
  after = 0,
) {
  return expectAnalyticsWindow(
    expect,
    page,
    log,
    sessionListSurface,
    period,
    after,
  )
}

/** Address a visible session cell by its public envelope key. */
export function analyticsSessionListCell(
  page: Page,
  field: string,
  rowKey: number,
): Locator {
  return analyticsSessionCell(
    page.getByTestId(ANALYTICS_SESSION_LIST_HANDLE),
    `hilos-analytics-browser-session-list-${field}`,
    rowKey,
  )
}

/** Match a real session's personal cells to its served window. */
export async function expectAnalyticsSessionListRow(
  expect: Expect,
  page: Page,
  settled: Awaited<ReturnType<typeof expectAnalyticsSessionListWindow>>,
  sessionId: number,
  person: { userId: number; name: string },
  browserMajor: string,
): Promise<void> {
  const row = settled.rows.find((row) => row.rowKey === sessionId)
  expect(row).toBeDefined()
  const value = deliveryObject(deliveryObject(row!.slots).browserSession)
  expect(value.lastSignedInUserId).toBe(person.userId)
  expect(value.lastSignedInUserName).toBe(person.name)
  const link = analyticsSessionListCell(page, 'session', sessionId)
  await expect(link).toHaveText(`#${sessionId}`)
  await expect(link).toHaveAttribute(
    'href',
    analyticsBrowserSessionPath(sessionId),
  )
  const signedIn = analyticsSessionListCell(page, 'person', sessionId)
  await expect(signedIn).toHaveText(`${person.name} (#${person.userId})`)
  await expect(signedIn.getByRole('link')).toHaveAttribute(
    'href',
    resolveHilosPath(HilosPages.ANALYTICS_PERSON, {
      userId: String(person.userId),
    }),
  )
  expect(value.browser).toContain(`Chrome ${browserMajor}`)
  await expect(analyticsSessionListCell(page, 'browser', sessionId)).toHaveText(
    String(value.browser),
  )
  for (const [field, key] of [
    ['first-seen', 'firstSeenTs'],
    ['last-seen', 'lastSeenTs'],
  ] as const) {
    expect(value[key]).toBeGreaterThan(0)
    await expectReaderMillisecondMoment(
      expect,
      analyticsSessionListCell(page, field, sessionId),
      Number(value[key]),
      String(settled.context.timeZone),
    )
  }
  expect(value.actionCount).toBeGreaterThan(0)
  await expect(analyticsSessionListCell(page, 'actions', sessionId)).toHaveText(
    String(value.actionCount),
  )
}

/** The session title and return link across legacy and shared page heads. */
export async function expectAnalyticsSessionReturn(
  expect: Expect,
  page: Page,
  sessionId: number,
): Promise<void> {
  const sessionTitle = page
    .getByTestId('hilos-admin-title')
    .or(page.getByTestId('hilos-page-head-title'))
  await expect(sessionTitle).toHaveCount(1)
  await expect(sessionTitle).toHaveText(`Browser session #${sessionId}`)
  await expect(
    page.getByTestId('hilos-breadcrumb').getByRole('link'),
  ).toHaveText(['Hilos', 'Analytics', 'Browser sessions'])
  const crumbs = page.getByTestId('hilos-breadcrumb')
  await expectBreadcrumbLabels(expect, crumbs.locator('li'), [
    'Hilos',
    'Analytics',
    'Browser sessions',
    `Browser session #${sessionId}`,
  ])
  await expect(
    page.getByTestId('hilos-breadcrumb-hilos_analytics_browser_sessions'),
  ).toHaveAttribute('href', ANALYTICS_SESSION_LIST_PATH)
}

/** The public numeric address of a person in the current People window. */
export function analyticsPersonLink(page: Page, userId: number): Locator {
  return analyticsSessionCell(
    page.getByTestId(PEOPLE_HANDLE),
    'hilos-analytics-person-link',
    userId,
  )
}

/** The kit's accessible section navigation resolves to its served pages. */
export async function expectAnalyticsSectionHead(
  expect: Expect,
  page: Page,
  current: 'overview' | 'sessions' | 'people',
  kit: 'vue' | 'react' | 'angular' = 'vue',
): Promise<void> {
  // Callers keep their kit argument; all three now serve the same navigation.
  void kit
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  await expect(heading).toHaveText('Analytics')
  const tabs = page.getByTestId('hilos-page-tabs')
  await expect(tabs).toHaveRole('navigation')
  await expect(tabs).toHaveAccessibleName('Analytics pages')
  await expect(tabs.locator('[aria-current="page"]')).toHaveCount(1)
  for (const [key, name, path, active] of [
    ['hilos_analytics', 'Overview', '/hilos/analytics', current === 'overview'],
    [
      SESSION_LIST_PAGE,
      'Browser sessions',
      ANALYTICS_SESSION_LIST_PATH,
      current === 'sessions',
    ],
    [PEOPLE_PAGE, 'People', '/hilos/analytics/people', current === 'people'],
  ] as const) {
    const link = tabs.getByTestId(`hilos-page-tab-${key}`)
    await expect(link).toHaveRole('link')
    await expect(link).toHaveAccessibleName(name)
    await expect(link).toHaveAttribute('href', path)
    if (active) await expect(link).toHaveAttribute('aria-current', 'page')
    else await expect(link).not.toHaveAttribute('aria-current')
  }
  const breadcrumb = page.getByRole('navigation', {
    name: 'Breadcrumb',
    exact: true,
  })
  await expect(
    breadcrumb.getByRole('link', { name: 'Hilos', exact: true }),
  ).toHaveAttribute('href', '/hilos')
  const currentCrumb = breadcrumb.locator('[aria-current="page"]')
  await expect(currentCrumb).toContainText('Analytics')
  await expect(currentCrumb).not.toHaveRole('link')
}

/** A real signed-in person's period count and moment agree with the served row. */
export async function expectAnalyticsPeoplePerson(
  expect: Expect,
  page: Page,
  settled: Awaited<ReturnType<typeof expectAnalyticsPeopleWindow>>,
  person: { userId: number; name: string },
): Promise<void> {
  const row = settled.rows.find((row) => row.rowKey === person.userId)
  expect(row).toBeDefined()
  const value = deliveryObject(deliveryObject(row!.slots).person)
  expect(value.name).toBe(person.name)
  // This fresh account signed into exactly one real browser session.
  expect(value.sessionCount).toBe(1)
  const table = page.getByTestId(PEOPLE_HANDLE)
  await expect(analyticsPersonLink(page, person.userId)).toHaveText(
    `${person.name} (#${person.userId})`,
  )
  await expect(analyticsPersonLink(page, person.userId)).toHaveAttribute(
    'href',
    resolveHilosPath(HilosPages.ANALYTICS_PERSON, {
      userId: String(person.userId),
    }),
  )
  await expect(
    analyticsSessionCell(
      table,
      'hilos-analytics-person-sessions',
      person.userId,
    ),
  ).toHaveText('1')
  expect(value.lastSeenTs).toBeGreaterThan(0)
  await expectReaderMillisecondMoment(
    expect,
    analyticsSessionCell(
      table,
      'hilos-analytics-person-last-seen',
      person.userId,
    ),
    value.lastSeenTs,
    String(settled.context.timeZone),
  )
}

/** The four Period choices shared by the analytics tables. */
export type AnalyticsPeriodKey = 'any' | 'this-hour' | 'today' | 'this-week'

/**
 * Test the inclusive boundary, like the daemon's `b.last_seen_ts >= ?`.
 */
export function analyticsPeriodHolds(
  period: AnalyticsPeriodKey,
  seenTs: number | null,
  context: { weekStartTs: unknown; dayStartTs: unknown; hourStartTs: unknown },
): boolean {
  if (period === 'any') return true
  if (seenTs === null) return false
  const start = {
    'this-hour': context.hourStartTs,
    today: context.dayStartTs,
    'this-week': context.weekStartTs,
  }[period]
  return seenTs >= Number(start)
}

/** Read a person's positive safe-integer moment from its served row. */
export function analyticsPersonSeenTs(
  settled: { rows: readonly Record<string, unknown>[] },
  userId: number,
): number {
  const row = settled.rows.find((row) => row.rowKey === userId)
  if (!row)
    throw new Error(`Analytics person ${userId} is missing from the window`)
  const { lastSeenTs } = deliveryObject(deliveryObject(row.slots).person)
  if (
    typeof lastSeenTs !== 'number' ||
    !Number.isSafeInteger(lastSeenTs) ||
    lastSeenTs <= 0
  ) {
    throw new Error(`Invalid analytics person ${userId} lastSeenTs`)
  }
  return lastSeenTs
}

/** Read a session's served moment; a viewer has no known subject. */
function sessionSeenTs(
  settled: { rows: readonly Record<string, unknown>[] },
  browserSessionId: number | null,
): number | null {
  if (browserSessionId === null) return null
  const row = settled.rows.find((row) => row.rowKey === browserSessionId)
  if (!row) {
    throw new Error(
      `Analytics browser session ${browserSessionId} is missing from the window`,
    )
  }
  const { lastSeenTs } = deliveryObject(
    deliveryObject(row.slots).browserSession,
  )
  if (
    typeof lastSeenTs !== 'number' ||
    !Number.isSafeInteger(lastSeenTs) ||
    lastSeenTs <= 0
  ) {
    throw new Error(
      `Invalid analytics browser session ${browserSessionId} lastSeenTs`,
    )
  }
  return lastSeenTs
}

/**
 * Show the daemon's four facet counts through standard handles.
 * Require ≥ 1 only for a period that holds the subject's served moment;
 * never require exactly 0.
 */
async function expectAnalyticsFacets(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  surface: typeof peopleSurface,
  seenTs: number | null,
  context: { weekStartTs: unknown; dayStartTs: unknown; hourStartTs: unknown },
): Promise<void> {
  const latest = () =>
    log.packets
      .flatMap((packet) => packet.frames)
      .filter(({ wire }) => {
        const response = deliveryObject(wire)
        const data = deliveryObject(response.data)
        return (
          response.type === 'table_facet_counts' &&
          data.page === surface.page &&
          data.tableKey === surface.table
        )
      })
      .at(-1)
  await expect.poll(latest).toBeDefined()
  expect(latest()!.failure).toBeUndefined()
  const data = deliveryObject(deliveryObject(latest()!.wire).data)
  const facets = deliveryObject(deliveryObject(data.facets).period)
  const options = deliveryObject(facets.options)
  const control = page.getByTestId('hilos-table-filter-period')
  await expect(control.getByRole('listbox')).toHaveAccessibleName('Period')
  for (const [index, key, label] of [
    [-1, 'any', 'Any time'],
    [0, 'this-hour', 'This hour'],
    [1, 'today', 'Today'],
    [2, 'this-week', 'This week'],
  ] as const) {
    const count = deliveryObject(key === 'any' ? facets.any : options[key])
    expect(Number.isSafeInteger(count.count)).toBe(true)
    expect(count.count).toBeGreaterThanOrEqual(0)
    if (analyticsPeriodHolds(key, seenTs, context)) {
      const start = {
        any: null,
        'this-hour': context.hourStartTs,
        today: context.dayStartTs,
        'this-week': context.weekStartTs,
      }[key]
      expect(
        count.count,
        `Period ${key}: seenTs=${seenTs}, startTs=${start}`,
      ).toBeGreaterThanOrEqual(1)
    }
    expect(count.exact).toBe(true)
    await expect(
      control.getByTestId(`hilos-dropdown-option-${index}`),
    ).toContainText(label)
    await expect(
      control.getByTestId(`hilos-table-facet-period-${key}`),
    ).toHaveText(String(count.count))
  }
}

/** Match People Period counts to the daemon's facets. */
export function expectAnalyticsPeopleFacets(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  settled: Awaited<ReturnType<typeof expectAnalyticsPeopleWindow>>,
  userId: number,
) {
  return expectAnalyticsFacets(
    expect,
    page,
    log,
    peopleSurface,
    analyticsPersonSeenTs(settled, userId),
    settled.context,
  )
}

/** Match session-list facets and their captured context to the viewport. */
export async function expectAnalyticsSessionListFacets(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  settled: Awaited<ReturnType<typeof expectAnalyticsSessionListWindow>>,
  browserSessionId: number | null,
): Promise<void> {
  await expectAnalyticsFacets(
    expect,
    page,
    log,
    sessionListSurface,
    sessionSeenTs(settled, browserSessionId),
    settled.context,
  )
  const requests = log.sent
    .map(({ wire }) => deliveryObject(wire))
    .filter(
      (wire) =>
        (wire.type === 'table_facets' || wire.type === 'table_viewport') &&
        wire.page === SESSION_LIST_PAGE &&
        wire.facets !== undefined,
    )
  expect(requests.length).toBeGreaterThan(0)
  for (const request of requests) {
    expect(request.tableKey).toBe(SESSION_LIST_TABLE)
    expect(request.facets).toEqual({
      period: ['this-hour', 'today', 'this-week'],
    })
  }
  const first = analyticsSessionListViewports(log)[0]
  expect(first).toBeDefined()
  expect(deliveryObject(deliveryObject(first!.wire).filter)).toEqual({
    ...settled.context,
    period: 'today',
  })
}

/** One h1 names the list table; Last seen exposes the served sort direction. */
export async function expectAnalyticsSessionListAccessibility(
  expect: Expect,
  page: Page,
  direction: 'ascending' | 'descending',
  kit: 'vue' | 'react' | 'angular' = 'vue',
): Promise<void> {
  await expectAnalyticsSectionHead(expect, page, 'sessions', kit)
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  const table = page
    .getByTestId(ANALYTICS_SESSION_LIST_HANDLE)
    .getByRole('table', { name: 'Analytics', exact: true })
  await expect(table).toBeVisible()
  await expect(table).toHaveAttribute(
    'aria-labelledby',
    (await heading.getAttribute('id'))!,
  )
  await expect(page.getByTestId('hilos-table-title')).toHaveCount(0)
  await expect(
    table.getByRole('columnheader', { name: 'Last seen' }),
  ).toHaveAttribute('aria-sort', direction)
  await expect(
    table.getByTestId('hilos-table-sort-lastSeenTs'),
  ).toHaveAccessibleName('Last seen')
}

/** People uses the one h1 as its table name and exposes its live sort direction. */
export async function expectAnalyticsPeopleAccessibility(
  expect: Expect,
  page: Page,
  direction: 'ascending' | 'descending',
  kit: 'vue' | 'react' | 'angular' = 'vue',
): Promise<void> {
  await expectAnalyticsSectionHead(expect, page, 'people', kit)
  const table = page
    .getByTestId(PEOPLE_HANDLE)
    .getByRole('table', { name: 'Analytics', exact: true })
  await expect(table).toBeVisible()
  await expect(table).toHaveAttribute(
    'aria-labelledby',
    (await page
      .getByRole('heading', { level: 1 })
      .getAttribute('id')) as string,
  )
  await expect(
    table.getByRole('columnheader', { name: 'Last seen' }),
  ).toHaveAttribute('aria-sort', direction)
  await expect(
    table.getByTestId('hilos-table-sort-lastSeenTs'),
  ).toHaveAccessibleName('Last seen')
}

/** Person's permitted identity, return address and all-time target agree. */
export async function expectAnalyticsPersonNavigation(
  expect: Expect,
  page: Page,
  log: DeliveryFrameLog,
  person: { userId: number; name: string },
): Promise<void> {
  const label = `${person.name} (#${person.userId})`
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  await expect(heading).toHaveText(label)
  await expect(page.getByRole('tablist')).toHaveCount(0)
  const breadcrumb = page.getByRole('navigation', {
    name: 'Breadcrumb',
    exact: true,
  })
  const current = breadcrumb.locator('[aria-current="page"]')
  await expect(current).toContainText(label)
  await expect(current).not.toHaveRole('link')
  await expect(
    page.getByTestId('hilos-breadcrumb-hilos_analytics_people'),
  ).toHaveAccessibleName('People')
  await expect(
    page.getByTestId('hilos-breadcrumb-hilos_analytics_people'),
  ).toHaveAttribute('href', '/hilos/analytics/people')
  const requests = log.sent
    .map(({ wire }) => deliveryObject(wire))
    .filter((wire) => wire.page === 'hilos_analytics_person')
  const subscribe = requests.find((wire) => wire.type === 'page_subscribe')
  expect(subscribe).toBeDefined()
  expect(subscribe!.params).toEqual({ userId: String(person.userId) })
  for (const request of requests) {
    expect(JSON.stringify(request)).not.toContain('period')
    if (request.type === 'table_viewport')
      expect(request.filter).toEqual({ user: person.userId })
  }
  await expect(page.getByTestId('hilos-table-filter-period')).toHaveCount(0)
}

/**
 * Observe the browser-session page only — its answer and the windows of its
 * actions table — keeping the full unfiltered frame text. Call it before the
 * page signs in, so that no frame of the page goes by unobserved.
 *
 * @param page The page whose socket frames are observed.
 * @returns The log the observed frames are appended to.
 */
export function watchAnalyticsFrames(page: Page): AnalyticsFrameLog[] {
  const frames: AnalyticsFrameLog[] = []
  watchSocketFrames(page, (frame) => {
    if (frame.raw === undefined) return
    if (frame.wire === undefined) {
      throw new Error(`Invalid Analytics socket evidence: ${frame.raw}`)
    }
    const wire = frame.wire as AnalyticsFrame | null
    if (
      wire?.data?.page === SESSION_PAGE &&
      (wire.type === 'page_response' ||
        (wire.type === 'table_window' && wire.data.tableKey === ACTIONS_TABLE))
    ) {
      frames.push({ wire, raw: frame.raw })
    }
  })
  return frames
}

/**
 * Read the first Analytics overview reply from this opening's observations.
 * The caller bookmarks the log before navigation and passes only later frames.
 * A missing or malformed full snapshot fails; separate replies never merge.
 *
 * @param frames Incoming observations since this opening, including batch inners.
 */
export function readAnalyticsOverviewSnapshot(
  frames: readonly SocketFrame[],
): AnalyticsOverviewSnapshot {
  const frame = frames.find(({ wire }) => {
    const response = deliveryObject(wire)
    return (
      response.type === 'page_response' &&
      deliveryObject(response.data).page === 'hilos_analytics'
    )
  })
  if (frame === undefined) {
    throw new Error('No Analytics overview page_response was observed')
  }
  if (frame.failure !== undefined || frame.raw === undefined) {
    throw new Error('Invalid Analytics overview socket evidence')
  }
  const data = deliveryObject(deliveryObject(frame.wire).data)
  const pageData = deliveryObject(deliveryObject(data.payload).data)
  const snapshot = deliveryObject(
    pageData.analyticsOverview,
  ) as Partial<AnalyticsOverviewSnapshot>
  if (
    typeof snapshot.timeZone !== 'string' ||
    snapshot.timeZone.length === 0 ||
    snapshot.timeZone.trim() !== snapshot.timeZone ||
    /^[+\-\u2212]/.test(snapshot.timeZone) ||
    ![
      snapshot.weekStartTs,
      snapshot.dayStartTs,
      snapshot.hourStartTs,
      snapshot.asOfTs,
    ].every(
      (moment) =>
        typeof moment === 'number' &&
        Number.isSafeInteger(moment) &&
        moment >= 0 &&
        new Date(moment).getTime() === moment,
    ) ||
    ![
      snapshot.visitorsThisWeek,
      snapshot.visitorsToday,
      snapshot.visitorsThisHour,
    ].every(
      (count) =>
        typeof count === 'number' && Number.isSafeInteger(count) && count >= 0,
    )
  ) {
    throw new Error('Invalid or incomplete Analytics overview snapshot')
  }
  const complete = snapshot as AnalyticsOverviewSnapshot
  if (
    complete.weekStartTs > complete.dayStartTs ||
    complete.dayStartTs > complete.hourStartTs ||
    complete.hourStartTs > complete.asOfTs ||
    complete.visitorsThisWeek < complete.visitorsToday ||
    complete.visitorsToday < complete.visitorsThisHour
  ) {
    throw new Error('Inconsistent Analytics overview snapshot periods')
  }
  // Reject unusable IANA names independently of the core's snapshot schema.
  new Intl.DateTimeFormat('en-GB', { timeZone: complete.timeZone })
  return complete
}

/**
 * Read the shown copy of the actions table, preserving the source moment and
 * the row-number tie break the page sorts by. A page cell drawing the no-value
 * sign reads as null, the way the page's frames carry an absent page name.
 *
 * @param page The page showing a browser session.
 * @returns The rows in the order they are drawn.
 */
export async function readAnalyticsActionRows(
  page: Page,
): Promise<AnalyticsActionRow[]> {
  const table = page.getByTestId('hilos-analytics-actions-table')
  return shownByTestId(table, 'hilos-analytics-action-when').evaluateAll(
    (cells, noValue) =>
      cells.map((cell) => {
        const rowKey = cell.getAttribute('data-record')
        const row = cell.closest('tr')!
        const pageName = row
          .querySelector('[data-id="hilos-analytics-action-page"]')!
          .textContent!.trim()
        return {
          rowKey: Number(rowKey),
          createdTs: Number(
            cell
              .querySelector('[data-created-ts]')
              ?.getAttribute('data-created-ts'),
          ),
          pageName: pageName === noValue ? null : pageName,
          actionName: row
            .querySelector('[data-id="hilos-analytics-action-name"]')!
            .textContent!.trim(),
        }
      }),
    ANALYTICS_NO_VALUE_TEXT,
  )
}

/**
 * The shown copy of one session's cell on the person's sessions table.
 *
 * @param table The sessions table.
 * @param testId The cell's `data-id`.
 * @param rowKey The session's row key — its browser session id.
 */
export function analyticsSessionCell(
  table: Locator,
  testId: string,
  rowKey: number,
): Locator {
  return shownByTestId(table, testId).and(
    table.locator(`[data-record="${rowKey}"]`),
  )
}

/**
 * The link of one session on the person's page, which opens that session.
 *
 * @param page The page showing a person in Analytics.
 * @param browserSessionId The session the link opens.
 */
export function analyticsSessionLink(
  page: Page,
  browserSessionId: number,
): Locator {
  return analyticsSessionCell(
    page.getByTestId(SESSIONS_TABLE),
    SESSION_LINK,
    browserSessionId,
  )
}

/** The section's dashboard card is shown and carries its catalog line. */
export async function expectAnalyticsDashboardCard(
  expect: Expect,
  page: Page,
): Promise<void> {
  const card = page.getByTestId('dashboard-card-hilos_analytics')
  await expect(card).toBeVisible()
  await expect(card).toContainText(ANALYTICS_LEAD)
}

/**
 * The overview shows visitor tiles and the navigation its kit supports.
 *
 * @param expect The spec's expect.
 * @param page The page showing the ready overview.
 * @param kit The view kit; all three have both lists and count links.
 */
export async function expectAnalyticsOverview(
  expect: Expect,
  page: Page,
  kit: 'legacy' | 'vue' | 'react' | 'angular' = 'legacy',
): Promise<void> {
  const counted = kit !== 'legacy'
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  await expect(heading).toHaveText('Analytics')
  await expect(heading).toBeVisible()
  const tiles = page.getByTestId('hilos-analytics-overview-tiles')
  await expect(tiles).toBeVisible()
  if (kit !== 'legacy') {
    await expectAnalyticsSectionHead(expect, page, 'overview', kit)
  } else {
    const crumbs = page.getByTestId('hilos-breadcrumb')
    await expect(
      crumbs.getByRole('link', { name: 'Hilos', exact: true }),
    ).toHaveAttribute('href', '/hilos')
    await expect(crumbs.locator('[aria-current="page"]')).toContainText(
      'Analytics',
    )
  }
  await expect(tiles.getByRole('link')).toHaveCount(counted ? 3 : 0)
  await expect(tiles.getByRole('button')).toHaveCount(0)
  if (counted) {
    for (const [key, period] of [
      ['week', 'this-week'],
      ['day', 'today'],
      ['hour', 'this-hour'],
    ] as const) {
      await expect(
        tiles.getByTestId(`hilos-analytics-visitors-${key}-link`),
      ).toHaveAttribute('href', `${ANALYTICS_SESSION_LIST_PATH}/${period}`)
    }
  }
  for (const period of ['week', 'day', 'hour']) {
    await expect(
      tiles.getByTestId(`hilos-analytics-visitors-${period}`),
    ).toBeVisible()
  }
}

/**
 * Match all three tiles to one real reply, including zeros and its captured
 * calendar context. The independent oracle does not use the core's formatter.
 *
 * @param expect The spec's expect.
 * @param page The page showing the ready overview.
 * @param snapshot The complete reply observed for this opening.
 * @param browserTimeZone The browser's resolved IANA name before opening.
 */
export async function expectAnalyticsOverviewTiles(
  expect: Expect,
  page: Page,
  snapshot: AnalyticsOverviewSnapshot,
  browserTimeZone: string,
): Promise<void> {
  const canonicalZone = await page.evaluate(
    (timeZone) =>
      new Intl.DateTimeFormat('en-GB', { timeZone }).resolvedOptions().timeZone,
    snapshot.timeZone,
  )
  expect(canonicalZone).toBe(browserTimeZone)

  const time = (moment: number) =>
    readerMillisecondMoment(moment, snapshot.timeZone, {
      kind: 'time',
      seconds: false,
    })
  const weekday = readerMillisecondMoment(
    snapshot.weekStartTs,
    snapshot.timeZone,
    { kind: 'weekday' },
  )
  const periods = [
    {
      key: 'week',
      label: 'Visitors this week',
      count: snapshot.visitorsThisWeek,
      since: `${weekday}, ${time(snapshot.weekStartTs)}`,
    },
    {
      key: 'day',
      label: 'Visitors today',
      count: snapshot.visitorsToday,
      since: time(snapshot.dayStartTs),
    },
    {
      key: 'hour',
      label: 'Visitors this hour',
      count: snapshot.visitorsThisHour,
      since: time(snapshot.hourStartTs),
    },
  ]
  for (const { key, label, count, since } of periods) {
    const tile = page.getByTestId(`hilos-analytics-visitors-${key}`)
    await expect(tile.locator('dt')).toHaveText(label)
    await expect(
      tile.getByTestId(`hilos-analytics-visitors-${key}-count`),
    ).toHaveText(String(count))
    await expect(
      tile.getByTestId(`hilos-analytics-visitors-${key}-since`),
    ).toHaveText(`browser sessions since ${since}`)
  }
}

/**
 * The person's page names them and lists the session: its link, the browser
 * it ran in, and as many actions as the probe counted.
 *
 * @param expect The spec's expect.
 * @param page The page showing a person in Analytics.
 * @param person The person the page is about.
 * @param session The person's session as the probe reports it.
 * @param browserMajor The major version of the Chrome the session ran in.
 */
export async function expectAnalyticsPersonSession(
  expect: Expect,
  page: Page,
  person: { userId: number; name: string },
  session: AnalyticsBrowserSession,
  browserMajor: string,
): Promise<void> {
  const { browserSessionId } = session
  if (browserSessionId === null) {
    throw new Error('The probe has loaded no browser session of this person')
  }
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(
    `${person.name} (#${person.userId})`,
  )
  const sessions = page.getByTestId(SESSIONS_TABLE)
  await expect(
    analyticsSessionCell(sessions, SESSION_LINK, browserSessionId),
  ).toHaveText(`#${browserSessionId}`)
  await expect(
    analyticsSessionCell(
      sessions,
      'hilos-analytics-session-browser',
      browserSessionId,
    ),
  ).toContainText(`Chrome ${browserMajor}`)
  await expect(
    analyticsSessionCell(
      sessions,
      'hilos-analytics-session-actions',
      browserSessionId,
    ),
  ).toHaveText(String(session.actionNames.length))
}

/**
 * The person's page lists no row of this session — somebody else's. Asserted on
 * both copies of the table: gone from the screen is not gone from the document
 * (table.ts).
 *
 * @param expect The spec's expect.
 * @param page The page showing a person in Analytics.
 * @param browserSessionId The session that must not be listed.
 */
export async function expectNoAnalyticsPersonSession(
  expect: Expect,
  page: Page,
  browserSessionId: number,
): Promise<void> {
  const sessions = page.getByTestId(SESSIONS_TABLE)
  await expect(
    sessions
      .getByTestId(SESSION_LINK)
      .and(sessions.locator(`[data-record="${browserSessionId}"]`)),
  ).toHaveCount(0)
}

/**
 * The browser-session page names itself once and leads back to its list: one
 * h1 with the served label, the current crumb, the Browser sessions crumb, and
 * the actions table named by that h1. The spec follows the crumb.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param label The label the page's answer permits — generic for an
 *   admin-view-mode viewer.
 */
export async function expectAnalyticsBrowserSessionHead(
  expect: Expect,
  page: Page,
  label: string,
): Promise<void> {
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  await expect(heading).toHaveText(label)
  await expect(heading).toHaveAttribute('id', /\S+/)
  const headingId = await heading.getAttribute('id')

  const breadcrumb = page.getByRole('navigation', {
    name: 'Breadcrumb',
    exact: true,
  })
  const current = breadcrumb.locator('[aria-current]')
  await expect(current).toHaveCount(1)
  await expect(current).toHaveAttribute('aria-current', 'page')
  await expect(current.getByRole('link')).toHaveCount(0)
  // The crumb's own words, exactly: a kit may draw its divider as a decoration
  // hidden from assistive technology inside the crumb, and that is not the name.
  await expectBreadcrumbLabels(
    expect,
    breadcrumb.locator('[aria-current="page"]'),
    [label],
  )
  const list = breadcrumb.getByTestId(
    'hilos-breadcrumb-hilos_analytics_browser_sessions',
  )
  await expect(list).toHaveRole('link')
  await expect(list).toHaveAccessibleName('Browser sessions')
  await expect(list).toHaveAttribute('href', ANALYTICS_SESSION_LIST_PATH)

  const table = page
    .getByTestId('hilos-analytics-actions-table')
    .getByRole('table')
  await expect(table).toBeVisible()
  await expect(table).toHaveAttribute('aria-labelledby', headingId!)
  await expect(table).toHaveAccessibleName(label)
}

/**
 * The session page names the session, who last signed in on it, and its browser.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param browserSessionId The session the page shows.
 * @param person The person who last signed in on it.
 * @param browserMajor The major version of the Chrome the session ran in.
 */
export async function expectAnalyticsSessionHeader(
  expect: Expect,
  page: Page,
  browserSessionId: number,
  person: { userId: number; name: string },
  browserMajor: string,
): Promise<void> {
  const sessionTitle = page
    .getByTestId('hilos-admin-title')
    .or(page.getByTestId('hilos-page-head-title'))
  await expect(sessionTitle).toHaveCount(1)
  await expect(sessionTitle).toHaveText(`Browser session #${browserSessionId}`)
  await expect(page.getByTestId(SESSION_PERSON)).toHaveText(
    `Last signed in: ${person.name} (#${person.userId})`,
  )
  await expect(page.getByTestId(SESSION_BROWSER)).toContainText(
    `Chrome ${browserMajor}`,
  )
}

/**
 * The actions table shows exactly these actions in source order — by the
 * moment each was recorded, then by row number — and every moment is set.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param actionNames The session's actions as the probe reports them.
 * @returns The rows as drawn, for the checks that follow.
 */
export async function expectAnalyticsActionsInOrder(
  expect: Expect,
  page: Page,
  actionNames: readonly string[],
): Promise<AnalyticsActionRow[]> {
  await expect
    .poll(async () =>
      (await readAnalyticsActionRows(page)).map((row) => row.actionName),
    )
    .toEqual(actionNames)
  const rows = await readAnalyticsActionRows(page)
  for (const row of rows) {
    expect(row.createdTs).toBeGreaterThan(0)
  }
  expect(rows).toEqual(
    [...rows].sort((a, b) => a.createdTs - b.createdTs || a.rowKey - b.rowKey),
  )
  return rows
}

/**
 * Every row the actions table draws stands on this page.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param pageName The page every shown action ran on.
 */
export async function expectAnalyticsActionsOnPage(
  expect: Expect,
  page: Page,
  pageName: string,
): Promise<void> {
  const rows = await readAnalyticsActionRows(page)
  const expected = pageName
  expect(rows.length).toBeGreaterThan(0)
  expect(
    rows.map(({ actionName, pageName }) => ({ actionName, pageName })),
  ).toEqual(rows.map(({ actionName }) => ({ actionName, pageName: expected })))
}

/**
 * The actions table shows exactly these rows, once the page has redrawn.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param rows The rows expected, in the order they are drawn.
 */
export async function expectAnalyticsActionRows(
  expect: Expect,
  page: Page,
  rows: readonly AnalyticsActionRow[],
): Promise<void> {
  await expect.poll(() => readAnalyticsActionRows(page)).toEqual(rows)
}

/**
 * What the page's frames carried: its answer names the session and the person,
 * the browser on screen is the one the answer carried, and the first window of
 * the actions table is what the screen drew.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param frames The frames observed on this page since before it signed in.
 * @param browserSessionId The session the page shows.
 * @param person The person who last signed in on it.
 * @param rows The rows the screen drew, in order.
 */
export async function expectAnalyticsSessionFrames(
  expect: Expect,
  page: Page,
  frames: readonly AnalyticsFrameLog[],
  browserSessionId: number,
  person: { userId: number; name: string },
  rows: readonly AnalyticsActionRow[],
): Promise<void> {
  const header = frames.find(({ wire }) => wire.type === 'page_response')?.wire
    .data.payload?.data?.browserSession
  if (header === undefined) {
    throw new Error('No answer of the browser-session page was observed')
  }
  expect(header).toMatchObject({
    id: browserSessionId,
    lastSignedInUserId: person.userId,
    lastSignedInUserLabel: person.name,
  })
  await expect(page.getByTestId(SESSION_BROWSER)).toHaveText(header.browser)
  const firstWindow = frames.find(({ wire }) => wire.type === 'table_window')
  expect(
    firstWindow?.wire.data.rows?.map(({ rowKey, slots }) => ({
      rowKey: Number(rowKey),
      ...slots.action,
    })),
  ).toEqual(rows)
}

/**
 * No action body reached the page: none of the texts is in the document or in
 * the raw text of any observed frame — and the table answered at least twice,
 * so there were frames to search.
 *
 * @param expect The spec's expect.
 * @param page The page showing a browser session.
 * @param frames The frames observed on this page.
 * @param bodies The texts that must not have arrived.
 */
export async function expectNoAnalyticsBodies(
  expect: Expect,
  page: Page,
  frames: readonly AnalyticsFrameLog[],
  bodies: readonly string[],
): Promise<void> {
  const content = await page.content()
  const raw = frames.map((frame) => frame.raw).join('\n')
  for (const body of bodies) {
    expect(content).not.toContain(body)
    expect(raw).not.toContain(body)
  }
  expect(
    frames.filter(({ wire }) => wire.type === 'table_window').length,
  ).toBeGreaterThanOrEqual(2)
}

/**
 * The page shows another session — its own actions, none of the foreign rows —
 * and names the person who last signed in on it. The spec opens the page.
 *
 * @param expect The spec's expect.
 * @param page The page showing the other browser session.
 * @param session The other session as the probe reports it.
 * @param userId The person who last signed in on it.
 * @param foreignRows The rows of the session shown before; none may recur.
 */
export async function expectOtherAnalyticsSession(
  expect: Expect,
  page: Page,
  session: AnalyticsBrowserSession,
  userId: number,
  foreignRows: readonly AnalyticsActionRow[],
): Promise<void> {
  const rows = await expectAnalyticsActionsInOrder(
    expect,
    page,
    session.actionNames,
  )
  const foreignKeys = new Set(foreignRows.map((row) => row.rowKey))
  expect(rows.some((row) => foreignKeys.has(row.rowKey))).toBe(false)
  await expect(page.getByTestId(SESSION_PERSON)).toContainText(`(#${userId})`)
}

/** Viewer receives hidden personal fields and only public session addresses. */
export async function expectAnalyticsSessionListViewer(
  expect: Expect,
  page: Page,
  settled: Awaited<ReturnType<typeof expectAnalyticsSessionListWindow>>,
): Promise<void> {
  expect(settled.rows.length).toBeGreaterThan(0)
  const table = page.getByTestId(ANALYTICS_SESSION_LIST_HANDLE)
  for (const [key, row] of [
    ['firstAnchor', settled.rows[0]],
    ['lastAnchor', settled.rows.at(-1)],
  ] as const) {
    expect(settled.window[key]).toEqual({ rowKey: row!.rowKey })
  }
  for (const row of settled.rows) {
    expect(Object.keys(row).sort()).toEqual(['rowKey', 'slots'])
    expect(Object.keys(deliveryObject(row.slots))).toEqual(['browserSession'])
    expect(deliveryObject(row.slots).browserSession).toEqual({
      lastSignedInUserId: { _hidden: true },
      lastSignedInUserName: { _hidden: true },
      browser: { _hidden: true },
      firstSeenTs: { _hidden: true },
      lastSeenTs: { _hidden: true },
      actionCount: { _hidden: true },
    })
    const id = Number(row.rowKey)
    for (const field of [
      'person',
      'browser',
      'first-seen',
      'last-seen',
      'actions',
    ]) {
      const cell = analyticsSessionListCell(page, field, id)
      await expect(cell).toHaveText('Hidden')
      await expect(cell.getByRole('link')).toHaveCount(0)
      await expect(
        cell.locator('[data-created-ts], [data-last-seen-ts], [title]'),
      ).toHaveCount(0)
    }
    await expect(analyticsSessionListCell(page, 'session', id)).toHaveAttribute(
      'href',
      analyticsBrowserSessionPath(id),
    )
  }
  await expect(shownByTestId(table, SESSION_LIST_LINK)).toHaveCount(
    settled.rows.length,
  )
  const hrefs = await table
    .getByRole('link')
    .evaluateAll((links) => links.map((link) => link.getAttribute('href')))
  expect(hrefs).toEqual(
    settled.rows.map((row) => analyticsBrowserSessionPath(Number(row.rowKey))),
  )
}
