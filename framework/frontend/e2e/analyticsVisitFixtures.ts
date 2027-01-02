import type {
  Browser,
  BrowserContext,
  BrowserContextOptions,
  Expect,
  Page,
  WebSocket as PlaywrightWebSocket,
} from '@playwright/test'
import { setAdmin } from '../scripts/adminGrant.mjs'
import type { AnalyticsBrowserEntrySource } from '../scripts/analyticsBrowserEntry.mjs'
import {
  AnalyticsVisitCommandRefusedError,
  dropWebSocketConnection,
  startImpersonation,
  stopImpersonation,
  type AnalyticsVisitFixtureCommandChannel,
  type DroppedWebSocketConnection,
  type StartedImpersonation,
  type StartImpersonationRequest,
  type StoppedImpersonation,
  type StopImpersonationRequest,
} from '../scripts/analyticsVisitFixtures.mjs'
import {
  createStandCommandChannel,
  StandCommandEndpointError,
} from '../scripts/standCommand.mjs'
import {
  bindTestSession,
  FIXTURE_PASSWORD_HASH,
  seedTestUser,
} from '../scripts/testUser.mjs'
import {
  analyticsVisitEntryKey,
  expectAnalyticsBrowserEntrySent,
  waitAnalyticsVisit,
  watchAnalyticsBrowserEntries,
  type AnalyticsVisitExpectedAction,
  type AnalyticsVisitReadyResult,
} from './analytics.js'
import type { TestCleanupScope } from './cleanupFixtures.js'
import { expectPageReady, gotoPage, PAGE_READY } from './page.js'
import { bringLivenessMomentToNow } from './rawWebSocket.js'
import { uniqueEmail, type SignedInUser } from './session.js'
import { findSessionToken, sessionToken } from './sessionCookie.js'
import { watchSocketFrames, type SocketFrame } from './socket.js'

export {
  AnalyticsVisitCommandRefusedError,
  dropWebSocketConnection,
  startImpersonation,
  stopImpersonation,
  type AnalyticsVisitFixtureCommandChannel,
  type DroppedWebSocketConnection,
  type StartedImpersonation,
  type StartImpersonationRequest,
  type StoppedImpersonation,
  type StopImpersonationRequest,
}

const COMMAND_REPLY_TIMEOUT_MS = 15_000
const MAX_ACTION_OCCURRENCE = 500
const MAX_VISIT_ACTIONS = 16

/** Direct arrival source for a standalone opening without referrer or UTM labels. */
export const DIRECT_ANALYTICS_ENTRY_SOURCE: AnalyticsBrowserEntrySource =
  Object.freeze({
    referrerDomain: null,
    utmSource: null,
    utmMedium: null,
    utmCampaign: null,
    utmTerm: null,
    utmContent: null,
  })

/** Confirmed identity carried by one `handshake_response` frame. */
export interface AnalyticsVisitSessionIdentity {
  readonly userId: number | null
  readonly admin: boolean
  readonly impersonatorUserId: number | null
}

/** Expected session actors for an identity or reconnect assertion. */
export interface AnalyticsVisitExpectedIdentity {
  readonly userId: number | null
  readonly impersonatorUserId: number | null
}

/** Fixture options for seeding one isolated visit account. */
export interface AnalyticsVisitAccountOptions {
  readonly passwordless?: boolean
  readonly phone?: string | null
  readonly themePick?: 'light' | 'dark' | 'system' | null
  readonly languageCode?: string | null
  readonly localeCode?: string | null
}

/** Configuration for one isolated browser context and its dedicated test people. */
export interface IsolatedVisitSessionOptions {
  readonly baseURL?: string
  readonly ignoreHTTPSErrors?: boolean
  readonly timezoneId?: string
  readonly sendCommand?: AnalyticsVisitFixtureCommandChannel
  readonly journals?: readonly AnalyticsVisitFixtureCommandChannel[]
  readonly commandHost?: string
  readonly userA?: AnalyticsVisitAccountOptions
  readonly adminB?: AnalyticsVisitAccountOptions
}

/** Options for opening one standalone document arrival in the isolated context. */
export interface StandaloneVisitPageOptions {
  readonly source?: AnalyticsBrowserEntrySource
  readonly keepPreviousOpen?: boolean
}

/** Options when recording a checked visit action on a standalone opening. */
export interface RecordVisitActionOptions {
  readonly allowsSessionRotation?: boolean
}

/** Explicit target for dropping a live visit connection and proving reconnect. */
export type AnalyticsVisitConnectionDropRequest =
  | {
      readonly mode?: 'drop'
      readonly tab?: IsolatedVisitTab
      readonly acceptKey: string
      readonly expectedIdentity?: AnalyticsVisitExpectedIdentity
    }
  | {
      readonly mode: 'liveness'
      readonly tab?: IsolatedVisitTab
      readonly expectedIdentity?: AnalyticsVisitExpectedIdentity
    }

/** Generation threshold options when waiting for one visit publication. */
export interface WaitAnalyticsVisitOptions {
  readonly afterGeneration?: number
}

/** One standalone tab opening with its first-admitted `entryKey` and socket guard. */
export interface IsolatedVisitTab {
  readonly page: Page
  readonly entryKey: string
  readonly source: AnalyticsBrowserEntrySource
  /** Number of application WebSockets opened by this tab so far. */
  socketsOpened(): number
  /** Latest confirmed `handshake_response` identity on the current live welcomed socket. */
  currentConfirmedIdentity(
    afterFrameIndex?: number,
  ): AnalyticsVisitSessionIdentity | undefined
  /**
   * Claim an expected action occurrence on this opening's original first-admitted
   * socket before any reconnect or session rotation happens.
   */
  expectedAction(
    actionName: string,
    occurrence?: number,
  ): AnalyticsVisitExpectedAction
  /**
   * Run a UI action on this opening's original first-admitted socket, rejecting
   * if the socket changed beforehand (or during a non-rotating action).
   */
  recordAction(
    actionName: string,
    run: (page: Page) => Promise<void>,
    options?: RecordVisitActionOptions,
  ): Promise<AnalyticsVisitExpectedAction>
  /** Close this tab and detach its socket observers once closed. */
  close(): Promise<void>
}

/** Isolated browser context, accounts A and B, and visit lifecycle helpers. */
export interface IsolatedVisitSession {
  readonly context: BrowserContext
  readonly userA: SignedInUser
  readonly adminB: SignedInUser
  /** Return the most recently opened live standalone tab. */
  activeTab(): IsolatedVisitTab
  /** Return how many owned standalone tabs are currently open. */
  openTabCount(): number
  /**
   * Open a fresh standalone tab with pre-armed socket and entry observers,
   * capture its `entryKey` on the single admitted socket before rotation, and
   * close previous tabs after readiness unless `keepPreviousOpen` is true.
   */
  openStandalonePage(
    path: string,
    options?: StandaloneVisitPageOptions,
  ): Promise<IsolatedVisitTab>
  /**
   * Open a standalone tab, bind its live session to `adminB`, and confirm both
   * `handshake_response` identity B and `nav-admin` full access.
   */
  bindAdminPage(path?: string): Promise<IsolatedVisitTab>
  /** Wait until the tab's current live welcomed socket confirms `expected`. */
  expectIdentity(
    expected: AnalyticsVisitExpectedIdentity,
    tab?: IsolatedVisitTab,
  ): Promise<AnalyticsVisitSessionIdentity>
  /**
   * Wait until the tab's current live welcomed socket confirms `adminB` without
   * impersonation (`admin: true`) and `nav-admin` reports `data-access="full"`.
   */
  expectAdminReady(
    tab?: IsolatedVisitTab,
  ): Promise<AnalyticsVisitSessionIdentity>
  /**
   * Start impersonating `userA` as `adminB` over the command channel with
   * pre-registered `defer` recovery, confirming `(userA, adminB)` on the tab.
   */
  startImpersonation(tab?: IsolatedVisitTab): Promise<StartedImpersonation>
  /**
   * Stop impersonating over the command channel, confirming `adminB` without
   * impersonation and `nav-admin` full access on the tab.
   */
  stopImpersonation(tab?: IsolatedVisitTab): Promise<StoppedImpersonation>
  /**
   * Confirm that a UI `impersonation-stop` action restored `adminB` without
   * impersonation and `nav-admin` full access, retiring deferred command stop.
   */
  confirmAdminRestored(
    tab?: IsolatedVisitTab,
  ): Promise<AnalyticsVisitSessionIdentity>
  /**
   * Drop the tab's live connection by `acceptKey` (or explicit `liveness` mode)
   * and prove old socket closure, new welcomed socket, expected identity and
   * application readiness.
   */
  dropConnection(request: AnalyticsVisitConnectionDropRequest): Promise<void>
  /**
   * Rotate analytics journals and wait for one published visit proving all
   * expected actions past `afterGeneration` (`0` by default).
   */
  waitVisit(
    actions: readonly AnalyticsVisitExpectedAction[],
    options?: WaitAnalyticsVisitOptions,
  ): Promise<AnalyticsVisitReadyResult>
}

interface SocketLifecycleState {
  closed: boolean
  welcomed: boolean
  latestIdentity: AnalyticsVisitSessionIdentity | undefined
}

interface ObservedIdentityRecord {
  readonly frameIndex: number
  readonly socket: number
  readonly identity: AnalyticsVisitSessionIdentity
}

interface ManagedObservedTab {
  readonly page: Page
  readonly isInternalProbe: boolean
  entryKey: string
  source: AnalyticsBrowserEntrySource
  closed: boolean
  reconnecting: boolean
  originalSocketRetired: boolean
  protocolError: Error | undefined
  socketCount(): number
  frameCount(): number
  lastImpersonatedSocket(): number
  socketState(socketNumber: number): SocketLifecycleState | undefined
  isConnectionHealthy(): boolean
  assertOriginalSocketLive(): void
  latestConfirmedIdentity(
    afterFrameIndex?: number,
  ): AnalyticsVisitSessionIdentity | undefined
  identityOnSocket(
    socketNumber: number,
    afterFrameIndex?: number,
  ): AnalyticsVisitSessionIdentity | undefined
  nextActionOccurrence(actionName: string): number
  stopObservers(): void
  closeTab(): Promise<void>
}

type ImpersonationRecoveryState =
  | { readonly kind: 'none' }
  | { readonly kind: 'not_started' }
  | { readonly kind: 'stopped' }
  | {
      readonly kind: 'active'
      readonly liveToken: string
      readonly startedAtFrame: number
      readonly tab: ManagedObservedTab
    }
  | {
      readonly kind: 'unknown'
      readonly fallbackToken: string
    }
  | {
      readonly kind: 'unknown_stop'
      readonly fallbackToken: string
    }

/**
 * Read and strictly validate identity fields from one `handshake_response` frame.
 *
 * Returns `null` for any other signal type. Throws a constant error when a
 * `handshake_response` frame failed transport decoding or carries malformed
 * `entities.currentUser` / `entities.impersonatedBy` payloads.
 *
 * @param frame Decoded inner frame reported by `watchSocketFrames`.
 * @returns Validated session identity, or `null` when the frame is not `handshake_response`.
 */
export function readHandshakeResponseIdentity(
  frame: SocketFrame,
): AnalyticsVisitSessionIdentity | null {
  const wire = frame.wire
  const mentionsHandshakeResponse =
    (isPlainObject(wire) && wire.type === 'handshake_response') ||
    (wire === undefined &&
      typeof frame.raw === 'string' &&
      /"type"\s*:\s*"handshake_response"/.test(frame.raw))

  if (!mentionsHandshakeResponse) {
    return null
  }
  if (frame.failure !== undefined || !isPlainObject(wire)) {
    throw new Error('Invalid handshake_response frame')
  }
  const data = wire.data
  if (!isPlainObject(data) || !isPlainObject(data.entities)) {
    throw new Error('Invalid handshake_response identity payload')
  }
  const { entities } = data
  if (
    !Object.hasOwn(entities, 'currentUser') ||
    !Object.hasOwn(entities, 'impersonatedBy')
  ) {
    throw new Error('Invalid handshake_response identity payload')
  }

  const currentUser = entities.currentUser
  let userId: number | null = null
  let admin = false
  if (currentUser !== null) {
    if (
      !isPlainObject(currentUser) ||
      !isPositiveSafeInteger(currentUser.id) ||
      typeof currentUser.admin !== 'boolean'
    ) {
      throw new Error('Invalid handshake_response identity payload')
    }
    userId = currentUser.id
    admin = currentUser.admin
  }

  const impersonatedBy = entities.impersonatedBy
  let impersonatorUserId: number | null = null
  if (impersonatedBy !== null) {
    if (
      userId === null ||
      !isPlainObject(impersonatedBy) ||
      !isPositiveSafeInteger(impersonatedBy.id) ||
      impersonatedBy.id === userId
    ) {
      throw new Error('Invalid handshake_response identity payload')
    }
    impersonatorUserId = impersonatedBy.id
  }

  return {
    userId,
    admin,
    impersonatorUserId,
  }
}

/**
 * Create an isolated `BrowserContext` with empty storage state, seed dedicated
 * test accounts A and admin B, and wire deterministic LIFO cleanup and
 * impersonation recovery into `cleanup`.
 *
 * @param expect Calling spec's Playwright `expect`.
 * @param browser Calling spec's Playwright `Browser`.
 * @param cleanup Calling test's `TestCleanupScope`.
 * @param options Optional context settings, command channels and account fixture flags.
 * @returns Isolated visit session with standalone tab, reconnect, takeover and visit-wait helpers.
 */
export async function createIsolatedVisitSession(
  expect: Expect,
  browser: Browser,
  cleanup: TestCleanupScope,
  options: IsolatedVisitSessionOptions = {},
): Promise<IsolatedVisitSession> {
  if (
    options.timezoneId !== undefined &&
    (typeof options.timezoneId !== 'string' || options.timezoneId.trim() === '')
  ) {
    throw new Error('Invalid isolated visit timezoneId')
  }
  const sendCommand =
    options.sendCommand ??
    createStandCommandChannel({
      timeoutMs: COMMAND_REPLY_TIMEOUT_MS,
      host: options.commandHost,
      refuse: (message) => new AnalyticsVisitCommandRefusedError(message),
    })
  const journals = options.journals ?? [sendCommand]
  if (journals.length === 0) {
    throw new Error(
      'Analytics visit session requires at least one journal node',
    )
  }

  const contextOptions = buildIsolatedContextOptions(options)
  const context = await browser.newContext(contextOptions)

  const managedTabs: ManagedObservedTab[] = []
  const publicTabs = new Map<IsolatedVisitTab, ManagedObservedTab>()
  let contextClosed = false
  let recoveryPending = false
  let impersonationState: ImpersonationRecoveryState = { kind: 'none' }

  // Register roots before dependents so LIFO teardown runs recovery first,
  // then detaches remaining observers, then closes remaining tabs, and closes
  // the isolated BrowserContext last.
  cleanup.defer(async () => {
    if (contextClosed) return
    contextClosed = true
    await context.close()
  })
  cleanup.defer(async () => {
    const errors: unknown[] = []
    for (const tab of [...managedTabs].reverse()) {
      try {
        await tab.closeTab()
      } catch (error) {
        errors.push(error)
      }
    }
    if (errors.length === 1) throw errors[0]
    if (errors.length > 1) {
      throw new AggregateError(
        errors,
        'Failed to close isolated visit tabs during teardown',
      )
    }
  })
  cleanup.defer(() => {
    for (const tab of [...managedTabs].reverse()) {
      tab.stopObservers()
    }
  })

  const { userA, adminB } = await cleanup.run(async () => {
    try {
      const seededA = await seedAccount(options.userA, options.commandHost)
      const seededB = await seedAccount(options.adminB, options.commandHost)
      if (seededA.userId === seededB.userId) {
        throw new Error(
          'Analytics visit fixture requires distinct user accounts',
        )
      }
      await setAdmin(seededB.userId, true)
      return { userA: seededA, adminB: seededB }
    } catch {
      // Sanitize channel or seed failures so generated addresses never leak.
      throw new Error('Analytics visit fixture account setup failed')
    }
  })

  function openPublicTabs(): ManagedObservedTab[] {
    return managedTabs.filter(
      (tab) => !tab.closed && !tab.page.isClosed() && !tab.isInternalProbe,
    )
  }

  function resolveManagedTab(tab?: IsolatedVisitTab): ManagedObservedTab {
    if (tab !== undefined) {
      const managed = publicTabs.get(tab)
      if (!managed || managed.closed) {
        throw new Error(
          'Analytics visit tab is closed or foreign to this session',
        )
      }
      return managed
    }
    const latest = openPublicTabs().at(-1)
    if (!latest) {
      throw new Error('Analytics visit session has no open standalone tab')
    }
    return latest
  }

  async function createManagedTab(
    isInternalProbe: boolean,
  ): Promise<ManagedObservedTab> {
    if (contextClosed) {
      throw new Error('Isolated visit browser context is already closed')
    }
    const page = await context.newPage()
    let sockets = 0
    let framesSeen = 0
    let lastSocketWithImpersonation = 0
    let observersStopped = false
    let tabClosed = false
    const socketStates = new Map<number, SocketLifecycleState>()
    const socketDetach: (() => void)[] = []
    const identities: ObservedIdentityRecord[] = []
    const occurrences = new Map<string, number>()

    const onWebSocket = (socket: PlaywrightWebSocket) => {
      const socketNumber = ++sockets
      const state: SocketLifecycleState = {
        closed: false,
        welcomed: false,
        latestIdentity: undefined,
      }
      socketStates.set(socketNumber, state)
      const onClose = () => {
        state.closed = true
      }
      socket.on('close', onClose)
      socketDetach.push(() => {
        socket.off('close', onClose)
      })
    }
    page.on('websocket', onWebSocket)

    const frameWatch = watchSocketFrames(page, (frame) => {
      const frameIndex = framesSeen++
      const socketState = socketStates.get(frame.socket)
      if (!socketState) return
      if (isWelcomeFrame(frame)) {
        socketState.welcomed = true
      }
      try {
        const identity = readHandshakeResponseIdentity(frame)
        if (identity !== null) {
          if (identity.impersonatorUserId !== null) {
            lastSocketWithImpersonation = Math.max(
              lastSocketWithImpersonation,
              frame.socket,
            )
          }
          socketState.latestIdentity = identity
          identities.push({
            frameIndex,
            socket: frame.socket,
            identity,
          })
        }
      } catch (error) {
        managed.protocolError ??=
          error instanceof Error
            ? error
            : new Error('Invalid handshake_response frame')
      }
    })

    const managed: ManagedObservedTab = {
      page,
      isInternalProbe,
      entryKey: '',
      source: DIRECT_ANALYTICS_ENTRY_SOURCE,
      closed: false,
      reconnecting: false,
      originalSocketRetired: false,
      protocolError: undefined,
      socketCount: () => sockets,
      frameCount: () => framesSeen,
      lastImpersonatedSocket: () => lastSocketWithImpersonation,
      socketState: (socketNumber) => socketStates.get(socketNumber),
      isConnectionHealthy() {
        if (this.protocolError !== undefined || this.reconnecting) {
          return false
        }
        if (sockets === 0) return false
        const latest = socketStates.get(sockets)
        return (
          latest !== undefined &&
          !latest.closed &&
          latest.welcomed &&
          latest.latestIdentity !== undefined
        )
      },
      assertOriginalSocketLive() {
        if (this.protocolError !== undefined) {
          throw this.protocolError
        }
        if (this.closed || page.isClosed()) {
          throw new Error('Analytics visit tab is already closed')
        }
        const firstSocket = socketStates.get(1)
        if (
          this.originalSocketRetired ||
          sockets !== 1 ||
          !firstSocket ||
          firstSocket.closed ||
          !firstSocket.welcomed
        ) {
          throw new Error(
            'Analytics visit action requires the original admitted socket of its standalone opening',
          )
        }
      },
      latestConfirmedIdentity(afterFrameIndex = 0) {
        if (this.protocolError !== undefined) {
          throw this.protocolError
        }
        if (sockets === 0) return undefined
        const currentSocket = socketStates.get(sockets)
        if (!currentSocket || currentSocket.closed || !currentSocket.welcomed) {
          return undefined
        }
        for (let index = identities.length - 1; index >= 0; index -= 1) {
          const record = identities[index]!
          if (record.frameIndex < afterFrameIndex) break
          if (record.socket === sockets) {
            return record.identity
          }
        }
        return undefined
      },
      identityOnSocket(socketNumber, afterFrameIndex = 0) {
        if (this.protocolError !== undefined) {
          throw this.protocolError
        }
        const targetSocket = socketStates.get(socketNumber)
        if (!targetSocket || targetSocket.closed || !targetSocket.welcomed) {
          return undefined
        }
        for (let index = identities.length - 1; index >= 0; index -= 1) {
          const record = identities[index]!
          if (record.frameIndex < afterFrameIndex) break
          if (record.socket === socketNumber) {
            return record.identity
          }
        }
        return undefined
      },
      nextActionOccurrence(actionName) {
        if (typeof actionName !== 'string' || actionName.trim() === '') {
          throw new Error('Invalid analytics visit action name')
        }
        const next = (occurrences.get(actionName) ?? 0) + 1
        if (next > MAX_ACTION_OCCURRENCE) {
          throw new Error('Analytics visit action occurrence exceeded limit')
        }
        occurrences.set(actionName, next)
        return next
      },
      stopObservers() {
        if (observersStopped) return
        observersStopped = true
        page.off('websocket', onWebSocket)
        for (const detach of socketDetach.splice(0)) detach()
        frameWatch.stop()
      },
      async closeTab() {
        if (tabClosed) return
        tabClosed = true
        this.closed = true
        try {
          if (!page.isClosed()) {
            await page.close()
          }
        } finally {
          this.stopObservers()
        }
      },
    }

    managedTabs.push(managed)
    return managed
  }

  async function waitForConfirmedIdentity(
    tab: ManagedObservedTab,
    expected: AnalyticsVisitExpectedIdentity,
    afterFrameIndex = 0,
  ): Promise<AnalyticsVisitSessionIdentity> {
    let matched: AnalyticsVisitSessionIdentity | undefined
    await expect
      .poll(
        () => {
          const identity = tab.latestConfirmedIdentity(afterFrameIndex)
          if (
            identity !== undefined &&
            identity.userId === expected.userId &&
            identity.impersonatorUserId === expected.impersonatorUserId
          ) {
            matched = identity
            return true
          }
          return false
        },
        {
          message:
            'Expected confirmed session identity on live welcomed socket',
        },
      )
      .toBe(true)

    if (!matched) {
      throw new Error('Session identity was not confirmed on live socket')
    }
    return matched
  }

  async function waitForAdminSurface(
    tab: ManagedObservedTab,
    afterFrameIndex = 0,
  ): Promise<AnalyticsVisitSessionIdentity> {
    const identity = await waitForConfirmedIdentity(
      tab,
      { userId: adminB.userId, impersonatorUserId: null },
      afterFrameIndex,
    )
    if (!identity.admin) {
      throw new Error('Confirmed session identity does not carry admin access')
    }
    await expect
      .poll(
        async () => {
          const navAdmin = tab.page.getByTestId('nav-admin')
          if ((await navAdmin.count()) === 0) return null
          return navAdmin.getAttribute('data-access')
        },
        { message: 'Expected full admin access on nav-admin' },
      )
      .toBe('full')

    if (
      impersonationState.kind === 'active' &&
      (tab !== impersonationState.tab ||
        afterFrameIndex >= impersonationState.startedAtFrame ||
        tab.frameCount() > impersonationState.startedAtFrame)
    ) {
      impersonationState = { kind: 'stopped' }
    }

    return identity
  }

  async function waitForConnectedReadyPage(
    tab: ManagedObservedTab,
  ): Promise<void> {
    await expect
      .poll(
        async () =>
          (await tab.page.getByTestId('conn-state').textContent())?.trim() ??
          null,
        { message: 'Expected connected application socket indicator' },
      )
      .toBe('connected')
    await expectPageReady(expect, tab.page)
  }

  async function openFreshInspectionTab(): Promise<ManagedObservedTab> {
    const probeTab = await createManagedTab(true)
    await gotoPage(expect, probeTab.page, '/', PAGE_READY)
    await expect
      .poll(() => probeTab.latestConfirmedIdentity(0) !== undefined, {
        message: 'Expected fresh confirmed socket identity during cleanup',
      })
      .toBe(true)
    return probeTab
  }

  async function ensureLiveWindowForActiveRecovery(
    preferredTab: ManagedObservedTab,
  ): Promise<ManagedObservedTab> {
    if (!preferredTab.closed && !preferredTab.page.isClosed()) {
      const latestSocket = preferredTab.socketState(preferredTab.socketCount())
      if (latestSocket && !latestSocket.closed && latestSocket.welcomed) {
        return preferredTab
      }
    }
    const otherOpen = openPublicTabs().find((candidate) => {
      const latestSocket = candidate.socketState(candidate.socketCount())
      return (
        !candidate.page.isClosed() &&
        latestSocket !== undefined &&
        !latestSocket.closed &&
        latestSocket.welcomed
      )
    })
    if (otherOpen) {
      return otherOpen
    }
    return openFreshInspectionTab()
  }

  async function stopAndConfirmAdminInDefer(
    recoveryTab: ManagedObservedTab,
    liveToken: string,
  ): Promise<void> {
    const watermark = recoveryTab.frameCount()
    await stopImpersonation(sendCommand, {
      sessionToken: liveToken,
      adminUserId: adminB.userId,
    })
    await waitForAdminSurface(recoveryTab, watermark)
    impersonationState = { kind: 'stopped' }
  }

  async function recoverImpersonationInDefer(): Promise<void> {
    if (!recoveryPending) return
    recoveryPending = false

    if (
      impersonationState.kind === 'none' ||
      impersonationState.kind === 'not_started' ||
      impersonationState.kind === 'stopped'
    ) {
      return
    }

    if (impersonationState.kind === 'active') {
      const { liveToken, tab } = impersonationState
      const recoveryTab = await ensureLiveWindowForActiveRecovery(tab)
      await stopAndConfirmAdminInDefer(recoveryTab, liveToken)
      return
    }

    if (impersonationState.kind === 'unknown_stop') {
      // Lost, timed-out or malformed impersonate:stop reply: do not trust stale
      // frames on the old connection or blindly repeat impersonate:stop. Open a
      // fresh confirmed connection in this context: observing admin B without
      // impersonation confirms the stop already landed, while observing (userA,
      // adminB) requires one stop with the live session token.
      const fallbackToken = impersonationState.fallbackToken
      const inspectTab = await openFreshInspectionTab()
      let stopOutcome: 'active' | 'stopped' | 'unexpected' | undefined
      try {
        await expect
          .poll(
            () => {
              const identity = inspectTab.latestConfirmedIdentity(0)
              if (identity === undefined) return false
              if (
                identity.userId === userA.userId &&
                identity.impersonatorUserId === adminB.userId
              ) {
                stopOutcome = 'active'
                return true
              }
              if (
                identity.userId === adminB.userId &&
                identity.admin &&
                identity.impersonatorUserId === null
              ) {
                stopOutcome = 'stopped'
                return true
              }
              stopOutcome = 'unexpected'
              return true
            },
            {
              message:
                'Observing fresh connection for impersonate:stop outcome',
            },
          )
          .toBe(true)
      } catch {
        // Poll budget expired without a confirmed identity on the fresh connection.
      }

      if (stopOutcome === 'stopped') {
        await waitForAdminSurface(inspectTab, 0)
        impersonationState = { kind: 'stopped' }
        return
      }

      if (stopOutcome !== 'active') {
        throw new Error(
          'Analytics visit cleanup could not establish impersonation stop outcome',
        )
      }

      const contextCookieToken =
        (await findSessionToken(
          context,
          originFromUrl(inspectTab.page.url()),
        )) ??
        (await findSessionToken(context)) ??
        fallbackToken
      await stopAndConfirmAdminInDefer(inspectTab, contextCookieToken)
      return
    }

    // Lost, timed-out or malformed impersonate:start reply: do not trust stale
    // frames on the old connection. Open a fresh confirmed connection in this
    // context, read its live identity and cookie, and continue watching within
    // the standard poll window because an initial B frame does not rule out a
    // parked start executing right afterwards.
    const inspectTab = await openFreshInspectionTab()
    let takeoverObserved = false
    let unexpectedIdentity = false
    try {
      await expect
        .poll(
          () => {
            const identity = inspectTab.latestConfirmedIdentity(0)
            if (identity === undefined) return false
            if (
              identity.userId === userA.userId &&
              identity.impersonatorUserId === adminB.userId
            ) {
              takeoverObserved = true
              return true
            }
            if (
              identity.userId === adminB.userId &&
              identity.impersonatorUserId === null
            ) {
              return false
            }
            unexpectedIdentity = true
            return true
          },
          {
            message:
              'Observing fresh connection for late impersonate:start outcome',
          },
        )
        .toBe(true)
    } catch {
      // Poll budget expired while seeing only B without impersonation.
    }

    if (unexpectedIdentity || !takeoverObserved) {
      throw new Error(
        'Analytics visit cleanup could not establish impersonation start outcome',
      )
    }

    const contextCookieToken =
      (await findSessionToken(context, originFromUrl(inspectTab.page.url()))) ??
      (await sessionToken(inspectTab.page))
    await stopAndConfirmAdminInDefer(inspectTab, contextCookieToken)
  }

  function wrapPublicTab(managed: ManagedObservedTab): IsolatedVisitTab {
    const handle: IsolatedVisitTab = {
      get page() {
        return managed.page
      },
      get entryKey() {
        return managed.entryKey
      },
      get source() {
        return managed.source
      },
      socketsOpened() {
        return managed.socketCount()
      },
      currentConfirmedIdentity(afterFrameIndex = 0) {
        return managed.latestConfirmedIdentity(afterFrameIndex)
      },
      expectedAction(actionName, occurrence = 1) {
        managed.assertOriginalSocketLive()
        if (
          typeof actionName !== 'string' ||
          actionName.trim() === '' ||
          !isPositiveSafeInteger(occurrence) ||
          occurrence > MAX_ACTION_OCCURRENCE
        ) {
          throw new Error('Invalid analytics visit expected action')
        }
        return {
          entryKey: managed.entryKey,
          actionName,
          occurrence,
        }
      },
      async recordAction(
        actionName,
        run,
        { allowsSessionRotation = false }: RecordVisitActionOptions = {},
      ) {
        managed.assertOriginalSocketLive()
        const occurrence = managed.nextActionOccurrence(actionName)
        const recorded: AnalyticsVisitExpectedAction = {
          entryKey: managed.entryKey,
          actionName,
          occurrence,
        }
        await run(managed.page)
        if (!allowsSessionRotation) {
          managed.assertOriginalSocketLive()
        } else {
          managed.originalSocketRetired = true
          await expect
            .poll(() => managed.isConnectionHealthy(), {
              message:
                'Expected live welcomed socket with confirmed identity after session action',
            })
            .toBe(true)
        }
        return recorded
      },
      async close() {
        await managed.closeTab()
      },
    }
    publicTabs.set(handle, managed)
    return handle
  }

  const session: IsolatedVisitSession = {
    context,
    userA,
    adminB,
    activeTab() {
      const latest = openPublicTabs().at(-1)
      if (!latest) {
        throw new Error('Analytics visit session has no open standalone tab')
      }
      for (const [publicTab, managed] of publicTabs) {
        if (managed === latest) return publicTab
      }
      throw new Error('Analytics visit session has no open standalone tab')
    },
    openTabCount() {
      return openPublicTabs().length
    },
    async openStandalonePage(
      path,
      {
        source = DIRECT_ANALYTICS_ENTRY_SOURCE,
        keepPreviousOpen = false,
      }: StandaloneVisitPageOptions = {},
    ) {
      if (typeof path !== 'string' || !path.startsWith('/')) {
        throw new Error(
          'Standalone analytics visit opening requires a root-relative path',
        )
      }
      const previousTabs = openPublicTabs()
      for (const existing of previousTabs) {
        if (!existing.isConnectionHealthy()) {
          throw new Error(
            'Cannot open a standalone visit tab before the previous tab reconnects',
          )
        }
      }

      const managed = await createManagedTab(false)
      const entryLog = watchAnalyticsBrowserEntries(managed.page)
      cleanup.defer(() => entryLog.stop())
      try {
        try {
          await gotoPage(expect, managed.page, path, PAGE_READY)
          await expectAnalyticsBrowserEntrySent(expect, entryLog, source, 1)
          managed.entryKey = analyticsVisitEntryKey(entryLog, source)
          managed.source = source
          managed.assertOriginalSocketLive()
        } finally {
          entryLog.stop()
        }

        await expect
          .poll(() => managed.latestConfirmedIdentity(0) !== undefined, {
            message:
              'Expected initial handshake_response identity on standalone visit opening',
          })
          .toBe(true)
        managed.assertOriginalSocketLive()
      } catch (error) {
        await managed.closeTab().catch(() => {})
        throw error
      }

      if (!keepPreviousOpen) {
        for (const previous of previousTabs) {
          await previous.closeTab()
        }
      }

      return wrapPublicTab(managed)
    },
    async bindAdminPage(path = '/') {
      const tab = await this.openStandalonePage(path)
      const managed = resolveManagedTab(tab)
      const watermark = managed.frameCount()
      await cleanup.run(async () => {
        const token = await sessionToken(
          managed.page,
          originFromUrl(managed.page.url()),
        )
        try {
          await bindTestSession(
            { sessionToken: token, userId: adminB.userId },
            options.commandHost,
          )
        } catch {
          throw new Error('Analytics visit admin session bind failed')
        }
      })
      await waitForAdminSurface(managed, watermark)
      return tab
    },
    async expectIdentity(expected, tab) {
      const managed = resolveManagedTab(tab)
      return waitForConfirmedIdentity(managed, expected)
    },
    async expectAdminReady(tab) {
      const managed = resolveManagedTab(tab)
      return waitForAdminSurface(managed)
    },
    async startImpersonation(tab) {
      if (openPublicTabs().length !== 1) {
        throw new Error(
          'Analytics visit identity change requires a single open tab',
        )
      }
      if (
        impersonationState.kind === 'active' ||
        impersonationState.kind === 'unknown' ||
        impersonationState.kind === 'unknown_stop'
      ) {
        throw new Error(
          'Analytics visit impersonation is already active or pending',
        )
      }
      const managed = resolveManagedTab(tab)
      await waitForAdminSurface(managed)

      const tokenBefore = await sessionToken(
        managed.page,
        originFromUrl(managed.page.url()),
      )
      const watermark = managed.frameCount()

      const started = await cleanup.run(async () => {
        // Register conditional exit inside cleanup.run and BEFORE sending
        // impersonate:start so already-started teardown refuses without arming
        // recovery for an unsent command, while any in-flight interruption,
        // timeout or lost reply runs recovery in LIFO teardown.
        if (!recoveryPending) {
          recoveryPending = true
          cleanup.defer(recoverImpersonationInDefer)
        }
        impersonationState = {
          kind: 'unknown',
          fallbackToken: tokenBefore,
        }
        try {
          const reply = await startImpersonation(sendCommand, {
            sessionToken: tokenBefore,
            targetUserId: userA.userId,
            adminUserId: adminB.userId,
          })
          impersonationState = {
            kind: 'active',
            liveToken: reply.sessionToken,
            startedAtFrame: watermark,
            tab: managed,
          }
          return reply
        } catch (error) {
          if (
            error instanceof StandCommandEndpointError ||
            error instanceof AnalyticsVisitCommandRefusedError ||
            (error instanceof Error &&
              error.message === 'Invalid analytics impersonation start request')
          ) {
            impersonationState = { kind: 'not_started' }
          } else {
            impersonationState = {
              kind: 'unknown',
              fallbackToken: tokenBefore,
            }
          }
          throw error
        }
      })

      await waitForConfirmedIdentity(
        managed,
        {
          userId: userA.userId,
          impersonatorUserId: adminB.userId,
        },
        watermark,
      )
      await expect
        .poll(
          () => managed.page.getByTestId('impersonation-banner').isVisible(),
          {
            message:
              'Expected visible impersonation banner after takeover start',
          },
        )
        .toBe(true)

      return started
    },
    async stopImpersonation(tab) {
      if (openPublicTabs().length !== 1) {
        throw new Error(
          'Analytics visit identity change requires a single open tab',
        )
      }
      const managed = resolveManagedTab(tab)
      const liveToken =
        impersonationState.kind === 'active'
          ? impersonationState.liveToken
          : await sessionToken(managed.page, originFromUrl(managed.page.url()))
      const watermark = managed.frameCount()

      const stopped = await cleanup.run(async () => {
        if (!recoveryPending) {
          recoveryPending = true
          cleanup.defer(recoverImpersonationInDefer)
        }
        try {
          const reply = await stopImpersonation(sendCommand, {
            sessionToken: liveToken,
            adminUserId: adminB.userId,
          })
          impersonationState = { kind: 'stopped' }
          return reply
        } catch (error) {
          if (!(
            error instanceof StandCommandEndpointError ||
            error instanceof AnalyticsVisitCommandRefusedError ||
            (error instanceof Error &&
              error.message === 'Invalid analytics impersonation stop request')
          )) {
            impersonationState = {
              kind: 'unknown_stop',
              fallbackToken: liveToken,
            }
          }
          throw error
        }
      })

      await waitForAdminSurface(managed, watermark)
      await expect
        .poll(
          () => managed.page.getByTestId('impersonation-banner').isVisible(),
          {
            message: 'Expected hidden impersonation banner after takeover stop',
          },
        )
        .toBe(false)
      return stopped
    },
    async confirmAdminRestored(tab) {
      if (openPublicTabs().length !== 1) {
        throw new Error(
          'Analytics visit identity change requires a single open tab',
        )
      }
      const managed = resolveManagedTab(tab)
      const impersonatedSocket = managed.lastImpersonatedSocket()
      if (impersonatedSocket > 0) {
        await expect
          .poll(() => managed.socketCount() > impersonatedSocket, {
            message:
              'Expected rotated socket after UI impersonation stop before confirming admin',
          })
          .toBe(true)
      }
      const afterFrame =
        impersonationState.kind === 'active' &&
        impersonationState.tab === managed
          ? impersonationState.startedAtFrame
          : 0
      const identity = await waitForAdminSurface(managed, afterFrame)
      await expect
        .poll(
          () => managed.page.getByTestId('impersonation-banner').isVisible(),
          {
            message: 'Expected hidden impersonation banner after takeover stop',
          },
        )
        .toBe(false)
      impersonationState = { kind: 'stopped' }
      return identity
    },
    async dropConnection(request) {
      const managed = resolveManagedTab(request.tab)
      const previousSocketNumber = managed.socketCount()
      const previousSocket = managed.socketState(previousSocketNumber)
      if (
        previousSocketNumber === 0 ||
        !previousSocket ||
        previousSocket.closed ||
        !previousSocket.welcomed ||
        previousSocket.latestIdentity === undefined
      ) {
        throw new Error(
          'Analytics visit tab has no live welcomed socket to drop',
        )
      }

      const expectedIdentity: AnalyticsVisitExpectedIdentity =
        request.expectedIdentity ?? {
          userId: previousSocket.latestIdentity.userId,
          impersonatorUserId: previousSocket.latestIdentity.impersonatorUserId,
        }
      if (
        previousSocket.latestIdentity.userId !== expectedIdentity.userId ||
        previousSocket.latestIdentity.impersonatorUserId !==
          expectedIdentity.impersonatorUserId
      ) {
        throw new Error(
          'Current socket handshake_response identity does not match drop target',
        )
      }

      const mode = request.mode ?? 'drop'
      if (mode === 'liveness' && openPublicTabs().length !== 1) {
        throw new Error(
          'Liveness connection drop requires exactly one open tab in the session',
        )
      }

      const watermark = managed.frameCount()
      managed.reconnecting = true
      managed.originalSocketRetired = true

      if (mode === 'liveness') {
        const token = await sessionToken(
          managed.page,
          originFromUrl(managed.page.url()),
        )
        await cleanup.run(async () => {
          let failureKind: 'endpoint' | 'failed' | undefined
          try {
            await bringLivenessMomentToNow(token, 'close')
          } catch (error) {
            failureKind =
              error instanceof StandCommandEndpointError ? 'endpoint' : 'failed'
          }
          if (failureKind === 'endpoint') {
            throw new StandCommandEndpointError(
              'Analytics command endpoint is not configured',
            )
          }
          if (failureKind === 'failed') {
            throw new Error(
              'Analytics command failed: test:connection:liveness',
            )
          }
        })
      } else {
        if (!('acceptKey' in request)) {
          throw new Error('Invalid analytics connection-drop request')
        }
        await cleanup.run(() =>
          dropWebSocketConnection(sendCommand, request.acceptKey),
        )
      }

      await expect
        .poll(
          () => {
            if (!previousSocket.closed) return false
            const currentSocketNumber = managed.socketCount()
            if (currentSocketNumber <= previousSocketNumber) return false
            const identity = managed.identityOnSocket(
              currentSocketNumber,
              watermark,
            )
            return (
              identity !== undefined &&
              identity.userId === expectedIdentity.userId &&
              identity.impersonatorUserId ===
                expectedIdentity.impersonatorUserId
            )
          },
          {
            message:
              'Expected old socket closure and new welcomed socket with confirmed identity',
          },
        )
        .toBe(true)

      await waitForConnectedReadyPage(managed)
      managed.reconnecting = false
    },
    async waitVisit(
      actions,
      { afterGeneration = 0 }: WaitAnalyticsVisitOptions = {},
    ) {
      if (actions.length < 1 || actions.length > MAX_VISIT_ACTIONS) {
        throw new Error('Invalid analytics visit probe')
      }
      const ready = await waitAnalyticsVisit(
        expect,
        sendCommand,
        {
          afterGeneration,
          actions,
        },
        journals,
      )
      expect(ready.state).toBe('ready')
      expect(ready.matchedActionCount).toBe(actions.length)
      expect(ready.publishedGeneration).toBeGreaterThan(afterGeneration)
      expect(isPositiveSafeInteger(ready.browserSessionId)).toBe(true)
      expect(isPositiveSafeInteger(ready.visitNo)).toBe(true)
      return ready
    },
  }

  return session
}

/**
 * Build isolated context options while omitting `timezoneId` when unset so
 * Playwright inherits the project's configured `use.timezoneId` instead of
 * overwriting it with `{ timezoneId: undefined }`.
 *
 * @param options Caller-supplied isolated session options.
 * @returns Context options with empty storage state.
 */
function buildIsolatedContextOptions(
  options: IsolatedVisitSessionOptions,
): BrowserContextOptions {
  const contextOptions: BrowserContextOptions = {
    storageState: {
      cookies: [],
      origins: [],
    },
  }
  if (options.baseURL !== undefined) {
    contextOptions.baseURL = options.baseURL
  }
  if (options.ignoreHTTPSErrors !== undefined) {
    contextOptions.ignoreHTTPSErrors = options.ignoreHTTPSErrors
  }
  if (options.timezoneId !== undefined) {
    contextOptions.timezoneId = options.timezoneId
  }
  return contextOptions
}

/**
 * Seed one verified test account with a unique address.
 *
 * @param accountOptions Optional account attributes such as `themePick`.
 * @param commandHost Optional stand command host.
 * @returns Seeded user record.
 */
async function seedAccount(
  accountOptions: AnalyticsVisitAccountOptions | undefined,
  commandHost: string | undefined,
): Promise<SignedInUser> {
  return seedTestUser(
    {
      email: uniqueEmail(),
      passwordHash: accountOptions?.passwordless ? null : FIXTURE_PASSWORD_HASH,
      phone: accountOptions?.phone ?? null,
      themePick: accountOptions?.themePick ?? null,
      languageCode: accountOptions?.languageCode ?? null,
      localeCode: accountOptions?.localeCode ?? null,
    },
    commandHost,
  )
}

/**
 * @param frame Decoded inner frame reported by `watchSocketFrames`.
 * @returns Whether `frame` is a well-formed `handshake` welcome.
 */
function isWelcomeFrame(frame: SocketFrame): boolean {
  return (
    frame.failure === undefined &&
    isPlainObject(frame.wire) &&
    frame.wire.type === 'handshake'
  )
}

/**
 * @param rawUrl Current page URL string.
 * @returns Origin URL when `rawUrl` is an HTTP(S) address, otherwise `undefined`.
 */
function originFromUrl(rawUrl: string): string | undefined {
  if (!rawUrl.startsWith('http://') && !rawUrl.startsWith('https://')) {
    return undefined
  }
  try {
    return new URL(rawUrl).origin
  } catch {
    return undefined
  }
}

/**
 * @param value Candidate value to inspect.
 * @returns Whether `value` is a plain object.
 */
function isPlainObject(value: unknown): value is Record<string, unknown> {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) {
    return false
  }
  const prototype = Object.getPrototypeOf(value)
  return prototype === Object.prototype || prototype === null
}

/**
 * @param value Candidate positive integer identifier.
 * @returns Whether `value` is an integer in `1..Number.MAX_SAFE_INTEGER`.
 */
function isPositiveSafeInteger(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 1
}
