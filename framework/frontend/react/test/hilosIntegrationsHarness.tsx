import { act, cleanup, render } from '@testing-library/react'
import { StrictMode, type ReactNode } from 'react'
import { afterEach, vi } from 'vitest'
import {
  INTEGRATIONS_OVERVIEW_DATA,
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_DATA,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_LABEL_FIELD,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  ActionLifecycle,
  bindAdminAccess,
  createSignal,
  HilosPages,
  hilosToasts,
  pageIdentity,
  resolveHilosPath,
  ScopeManager,
  SIGNAL_TYPE_PAGE_RESPONSE,
  type ConnectionState,
  type HilosConnection,
  type HilosPageKey,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'

import { HilosRouterContext } from '../src/hilosRouterContext.js'

const releases: (() => void)[] = []
afterEach(() => {
  cleanup()
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
})

/** Mount against real scopes and a viewport, with server frames supplied by the test. */
export function integrationsHarness({
  page = HilosPages.INTEGRATIONS_SECRETS,
  viewer = false,
  daemonServed = true,
}: {
  page?: typeof HilosPages.INTEGRATIONS | typeof HilosPages.INTEGRATIONS_SECRETS
  viewer?: boolean
  daemonServed?: boolean
} = {}) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  const identity = {
    pageLabel:
      page === HilosPages.INTEGRATIONS ? 'Integrations' : 'Service keys',
    pageLead: '',
    pageHeadOwner: {
      page: HilosPages.INTEGRATIONS,
      label: 'Integrations',
      lead: '',
      icon: null,
    },
    pageTabs: [
      { page: HilosPages.INTEGRATIONS, label: 'Overview' },
      { page: HilosPages.INTEGRATIONS_SECRETS, label: 'Service keys' },
    ],
    pageBreadcrumb: [],
    pageChildren: [],
  }
  for (const [key, value] of Object.entries(identity))
    scope.data.set(key, value)
  scope.data.set(INTEGRATIONS_SERVICE_KEYS_DATA, {
    sections: [{ value: HilosPages.SECURITY, label: 'Security' }],
  })
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }
  releases.push(bindAdminAccess(scopes))

  const route = createSignal<PageRouteMatch>({ page, params: {}, admin: true })
  const router: HilosRouter = {
    currentRoute: route,
    currentPath: createSignal(resolveHilosPath(page) ?? ''),
    currentTitle: createSignal('Integrations'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath(key: string, params?: Record<string, string>) {
      if (key === HilosPages.DAEMON_ENV_MISMATCH && !daemonServed)
        return undefined
      return resolveHilosPath(key as HilosPageKey, params)
    },
    navigate: vi.fn(),
    clearPageError() {},
    denyCurrentPage() {},
    awaitPageAnswer() {},
    onLeave: () => () => {},
    replacePath() {},
    start() {},
    stop() {},
  }

  const listeners = new Map<string, Set<(frame: never) => void>>()
  const emit = (event: string, frame: unknown) => {
    for (const listener of listeners.get(event) ?? []) listener(frame as never)
  }
  interface SentAction {
    action: string
    payload: unknown
    requestId?: string
  }
  const sent: SentAction[] = []
  let connectionState: ConnectionState = 'connected'
  const focus = vi.fn()
  const viewport = vi.fn<HilosConnection['sendTableViewport']>(() => true)
  const connection = {
    get state() {
      return connectionState
    },
    on(event: string, listener: (frame: never) => void) {
      const set = listeners.get(event) ?? new Set()
      listeners.set(event, set)
      set.add(listener)
      return () => {
        set.delete(listener)
      }
    },
    registerTableWindow() {},
    unregisterTableWindow() {},
    sendTableViewport: viewport,
    sendTableRowFocus: focus,
    sendTableRendered() {},
    sendTableFacets() {},
    sendAction(action: string, payload: unknown, requestId?: string) {
      sent.push({ action, payload, requestId })
      return connectionState === 'connected'
    },
  } as unknown as HilosConnection
  const context = {
    scopes,
    connection,
    actions: new ActionLifecycle(connection),
  }
  releases.push(() => emit('state', 'disconnected'))

  const wireRow = (row: HilosServiceKeyRow) => ({
    rowKey: row.code,
    slots: { [INTEGRATIONS_SERVICE_KEY_SLOT]: row },
  })
  const tableWindow = (rows: readonly HilosServiceKeyRow[]) => ({
    rows: rows.map(wireRow),
    totalCount: rows.length,
    totalExact: true,
    firstAnchor: null,
    lastAnchor: null,
    limit: 25,
  })
  const tableKey = INTEGRATIONS_SERVICE_KEYS_TABLE

  return {
    context,
    sent,
    focus,
    viewport,
    mount: (node: ReactNode) =>
      render(
        <StrictMode>
          <HilosRouterContext.Provider value={router}>
            {node}
          </HilosRouterContext.Provider>
        </StrictMode>,
      ),
    showOverview(data: unknown) {
      act(() => scope.data.set(INTEGRATIONS_OVERVIEW_DATA, data))
    },
    answerSubscription(rows: readonly HilosServiceKeyRow[]) {
      act(() =>
        emit('projectSignal', {
          type: SIGNAL_TYPE_PAGE_RESPONSE,
          data: {
            page,
            payload: {
              windows: {
                [tableKey]: {
                  ...tableWindow(rows),
                  filter: {},
                  sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
                },
              },
            },
          },
        }),
      )
    },
    pushWindow(rows: readonly HilosServiceKeyRow[], requestId?: string) {
      act(() =>
        emit('tableWindow', {
          data: { page, tableKey, ...tableWindow(rows), requestId },
        }),
      )
    },
    updateRow(row: HilosServiceKeyRow, leftFilter = false) {
      act(() =>
        emit('tableViewportDelta', {
          data: {
            page,
            tableKey,
            rowKey: row.code,
            row: wireRow(row),
            ...(leftFilter
              ? { kind: 'row_removed', reason: 'left_set' }
              : { kind: 'row_updated' }),
          },
        }),
      )
    },
    async settle(
      result: { reply?: unknown; message?: string; reason?: string } = {},
      action = sent.at(-1),
    ) {
      if (!action) throw new Error('No action to settle')
      await act(async () =>
        emit(result.reason ? 'actionError' : 'actionSuccess', {
          ...action,
          ...result,
        }),
      )
    },
    setConnectionState(next: ConnectionState) {
      act(() => {
        connectionState = next
        emit('state', next)
      })
    },
    leave() {
      act(() => scopes.openPage(HilosPages.INTEGRATIONS))
    },
  }
}
