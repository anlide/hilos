import {
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_DATA,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_LABEL_FIELD,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  ActionLifecycle,
  bindAdminAccess,
  bindPageScope,
  bindSessionScope,
  createAppPageRouter,
  createHilosRouter,
  HilosConnection,
  HilosPages,
  PAGE_SIGNAL_SCHEMAS,
  ScopeManager,
  SESSION_SIGNAL_SCHEMAS,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_SIGNAL_BATCH,
  type ActionResult,
  type TableViewportDescriptor,
  type WebSocketLike,
} from '@hilos/core/base'
import {
  createTableWindowServer,
  type TableWindowRequest,
  type TableWindowState,
} from '@hilos/core/testing'

import {
  SIGNAL_TYPE_TABLE_FACETS,
  SIGNAL_TYPE_TABLE_RENDERED,
  SIGNAL_TYPE_TABLE_ROW_FOCUS,
  SIGNAL_TYPE_TABLE_VIEWPORT,
} from '../core/src/protocol/constants.js'

export const serviceKeysPage = HilosPages.INTEGRATIONS_SECRETS

export const providerKey = {
  code: 'GOOGLE_CLIENT_SECRET',
  label: 'Google client secret',
  service: 'Google sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: { providerId: 'google' },
  sectionLabel: 'Google',
  section: HilosPages.SECURITY,
  source: 'here',
  settable: true,
} satisfies HilosServiceKeyRow

export const otherKey = {
  ...providerKey,
  code: 'GITHUB_CLIENT_SECRET',
  label: 'GitHub client secret',
  service: 'GitHub sign-in',
  sectionParams: { providerId: 'github' },
  sectionLabel: 'GitHub',
} satisfies HilosServiceKeyRow

export const outsideKey = {
  code: 'REPORTS_API_KEY',
  label: 'Reports API key',
  service: 'Reports',
  sectionPage: null,
  sectionParams: {},
  sectionLabel: null,
  section: 'none',
  source: 'none',
  settable: false,
} satisfies HilosServiceKeyRow

export const coverageKey = {
  ...outsideKey,
  source: 'env',
  envPresence: {
    state: 'ready',
    setNodes: 2,
    totalNodes: 4,
    unansweredNodes: 1,
  },
  daemonMismatchPage: HilosPages.DAEMON_ENV_MISMATCH,
} satisfies HilosServiceKeyRow

export const serviceKeySections = {
  sections: [
    { value: HilosPages.SECURITY, label: 'Security' },
    { value: outsideKey.section, label: 'Outside sections' },
  ],
}

export const setAction = 'integrations_service_key_set'
export const resetInfoAction = 'integrations_service_key_reset_info'
export const resetAction = 'integrations_service_key_reset'
export const envPreview = {
  source: 'here',
  afterSource: 'env',
  warning: null,
} as const

interface SentFrame {
  type: string
  action?: string
  data?: unknown
  filter?: Readonly<Record<string, unknown>>
  requestId?: string
  rowKey?: string
  tableWindows?: Readonly<Record<string, unknown>>
  sort?: TableViewportDescriptor['sort']
}

function wireRow(row: HilosServiceKeyRow) {
  return { rowKey: row.code, slots: { [INTEGRATIONS_SERVICE_KEY_SLOT]: row } }
}

/** What the server holds for the Service keys table: the rows, in the opening order. */
function keysWindow(
  rows: readonly HilosServiceKeyRow[],
  filter: Readonly<Record<string, unknown>> = {},
): TableWindowState {
  return {
    rows: rows.map(wireRow),
    limit: 25,
    sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
    filter,
  }
}

/** Deliver server frames through the same connection and scope bindings as the app. */
export function serviceKeysBackend(viewer = false) {
  const page = serviceKeysPage
  const tableKey = INTEGRATIONS_SERVICE_KEYS_TABLE
  const sent: SentFrame[] = []
  const taken = new Map<SentFrame, TableWindowRequest>()
  let listeners: Map<string, (event: { data?: unknown }) => void>
  // The tests drive every window themselves, so a request waits for its answer.
  const windows = createTableWindowServer({
    page,
    tables: { [tableKey]: keysWindow([]) },
    deliver: (frame) => deliver(frame),
  })
  windows.hold()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: (): WebSocketLike => {
      const current = new Map<string, (event: { data?: unknown }) => void>()
      listeners = current
      return {
        send: (text) => {
          const frame = JSON.parse(String(text)) as SentFrame
          sent.push(frame)
          const request = windows.receive(frame)
          if (request) taken.set(frame, request)
        },
        close: () => {},
        addEventListener: (event, listener) => current.set(event, listener),
      }
    },
    projectSchemas: { ...PAGE_SIGNAL_SCHEMAS, ...SESSION_SIGNAL_SCHEMAS },
  })
  const scopes = new ScopeManager()
  const actions = new ActionLifecycle(connection)
  bindSessionScope(connection, scopes)
  const stopAccess = bindAdminAccess(scopes)
  const pages = bindPageScope(connection, scopes)
  const routes = createAppPageRouter({})
  const router = createHilosRouter(routes, pages, {
    pathname: () => routes.path(page, {})!,
    pushState: () => {},
    replaceState: () => {},
    onPopState: () => () => {},
  })

  function receive(type: string, data: unknown, envelope = {}): void {
    deliver({ type, data, ...envelope })
  }

  function deliver(frame: { type: string; data: unknown }): void {
    listeners.get('message')?.({ data: JSON.stringify(frame) })
  }

  function connect(): void {
    connection.connect()
    listeners.get('open')?.({})
    receive(SIGNAL_TYPE_HANDSHAKE, { build: 'test' })
    receive(SIGNAL_HANDSHAKE_RESPONSE, {
      entities: { currentUser: viewer ? null : { id: 1, admin: true } },
      data: { adminViewMode: viewer, accessLossReason: null },
    })
    pages.releaseOnSession()
  }

  const viewports = () =>
    sent.filter(({ type }) => type === SIGNAL_TYPE_TABLE_VIEWPORT)
  const lastViewport = () => viewports().at(-1)
  const actionsSent = () =>
    sent.filter(({ type }) => type === SIGNAL_TYPE_ACTION)
  const answerFrame = (
    rows: readonly HilosServiceKeyRow[],
    filter: Readonly<Record<string, unknown>> = {},
  ) => {
    windows.tables[tableKey] = keysWindow(rows, filter)

    return {
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data: {
        page,
        payload: {
          data: {
            pageLabel: 'Service keys',
            pageHeadOwner: {
              page: HilosPages.INTEGRATIONS,
              label: 'Integrations',
              lead: '',
              icon: null,
            },
            pageTabs: [
              { page: HilosPages.INTEGRATIONS, label: 'Overview' },
              { page, label: 'Service keys' },
            ],
            [INTEGRATIONS_SERVICE_KEYS_DATA]: serviceKeySections,
          },
          windows: {
            [tableKey]: {
              ...windows.subscriptionWindow(tableKey),
              // The Service keys window names no anchors; said here so the
              // connection tests that restate the section keep its exact type.
              firstAnchor: null,
              lastAnchor: null,
            },
          },
        },
      },
    }
  }
  const refusalFrame = () => ({
    type: SIGNAL_TYPE_PAGE_RESPONSE,
    data: {
      page,
      payload: {
        refusedWindows: { [tableKey]: { errorCode: 'internal_error' } },
      },
    },
  })
  /** The request the server took off the socket for a sent viewport frame. */
  const takenRequest = (request: SentFrame | null | undefined) =>
    request ? taken.get(request) : undefined
  // The window that answers a viewport frame carries that request's id; with no
  // request to answer it is a snapshot, which carries none.
  const windowFrame = (
    rows: readonly HilosServiceKeyRow[],
    request: SentFrame | null | undefined = lastViewport(),
  ) => {
    windows.tables[tableKey] = keysWindow(rows)
    const asked = takenRequest(request)

    return asked ? windows.answerFrame(asked) : windows.snapshotFrame(tableKey)
  }
  connect()
  router.start()

  return {
    context: { connection, scopes, actions },
    router,
    pages,
    connect,
    receive,
    receiveBatch(frames: readonly { type: string; data: unknown }[]) {
      receive(SIGNAL_TYPE_SIGNAL_BATCH, { frames })
    },
    viewports,
    lastViewport,
    actionsSent,
    subscriptions: () =>
      sent.filter(({ type }) => type === SIGNAL_TYPE_PAGE_SUBSCRIBE),
    focusRequests: () =>
      sent.filter(({ type }) => type === SIGNAL_TYPE_TABLE_ROW_FOCUS),
    tableRequests: () =>
      sent.filter(({ type }) =>
        [
          SIGNAL_TYPE_TABLE_VIEWPORT,
          SIGNAL_TYPE_TABLE_RENDERED,
          SIGNAL_TYPE_TABLE_FACETS,
          SIGNAL_TYPE_TABLE_ROW_FOCUS,
        ].includes(type),
      ),
    answerFrame,
    refusalFrame,
    windowFrame,
    answer(rows: readonly HilosServiceKeyRow[]) {
      deliver(answerFrame(rows))
    },
    refuseSubscription() {
      deliver(refusalFrame())
    },
    answerWindow(
      rows: readonly HilosServiceKeyRow[],
      request: SentFrame | null | undefined = lastViewport(),
    ) {
      windows.tables[tableKey] = keysWindow(rows)
      const asked = takenRequest(request)
      if (asked) windows.answer(asked)
      else windows.snapshot(tableKey)
    },
    refuseWindow(request = lastViewport(), errorCode = 'internal_error') {
      const asked = takenRequest(request)
      if (asked) windows.refuse(errorCode, asked)
      // With nothing asked the refusal is unsolicited: a frame the connection
      // tests choose on purpose, which the window server never sends by itself.
      else receive('table_window_refused', { page, tableKey, errorCode })
    },
    freezeWindow(since = 1) {
      receive('table_viewport_frozen', { page, tableKey, since })
    },
    update(row: HilosServiceKeyRow, leftFilter = false) {
      receive('table_viewport_delta', {
        page,
        tableKey,
        rowKey: row.code,
        row: wireRow(row),
        ...(leftFilter
          ? { kind: 'row_removed', reason: 'left_set' }
          : { kind: 'row_updated' }),
      })
    },
    remove(rowKey: string) {
      receive('table_viewport_delta', {
        page,
        tableKey,
        rowKey,
        kind: 'row_removed',
        reason: 'deleted',
      })
    },
    reply(result: ActionResult | string, frame = actionsSent().at(-1)) {
      if (!frame) throw new Error('No action to answer')
      const success = typeof result !== 'string'
      receive(
        success ? 'action_success' : SIGNAL_TYPE_ACTION_ERROR,
        { action: frame.action, ...(success ? result : { reason: result }) },
        { requestId: frame.requestId, outcome: success ? 'success' : 'fail' },
      )
    },
    dispose() {
      router.stop()
      pages.unsubscribe()
      connection.close()
      stopAccess()
    },
  }
}
