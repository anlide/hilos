import {
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_LABEL_FIELD,
  SERVICE_KEY_SECTION_NONE,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  ActionError,
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  hilosAdminAccess,
  HilosPages,
  hilosToasts,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  pageResponseSchema,
  resolveHilosPath,
  ScopeManager,
  SIGNAL_TYPE_PAGE_RESPONSE,
  type ActionLifecycle,
  type ActionResult,
  type ConnectionState,
  type HilosConnection,
  type HilosConnectionEventMap,
  type HilosPageIdentity,
  type HilosRouter,
  type PageResponseWire,
  type PageRouteMatch,
  type ParsedSignal,
  type TableViewportDescriptor,
} from '@hilos/core/base'
import {
  DOMWrapper,
  enableAutoUnmount,
  flushPromises,
  mount,
} from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosIntegrationsSecretsPage from './HilosIntegrationsSecretsPage.vue'

const providerKey = {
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
const unresolvedKey = {
  code: 'PROVIDER_API_KEY',
  label: 'Provider API key',
  service: 'Provider sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: {},
  sectionLabel: 'Provider settings',
  section: HilosPages.SECURITY,
  source: 'env',
  settable: false,
} satisfies HilosServiceKeyRow
const outsideKey = {
  code: 'REPORTS_API_KEY',
  label: 'Reports API key',
  service: 'Reports',
  sectionPage: null,
  sectionParams: {},
  sectionLabel: null,
  section: SERVICE_KEY_SECTION_NONE,
  source: 'none',
  settable: false,
} satisfies HilosServiceKeyRow

type TableWindow = Extract<ParsedSignal, { kind: 'tableWindow' }>
type TableDelta = HilosConnectionEventMap['tableViewportDelta']
interface TestEvents {
  state: ConnectionState
  projectSignal: HilosConnectionEventMap['projectSignal']
  tableWindow: Pick<TableWindow, 'data'>
  tableViewportDelta: Pick<TableDelta, 'data'>
}

const setAction = 'integrations_service_key_set'
const resetInfoAction = 'integrations_service_key_reset_info'
const resetAction = 'integrations_service_key_reset'
const rowSelector = (code: string) => `[data-id="hilos-table-row-${code}"]`
const actionSelector = '[data-id="integrations-service-key-set"]'
const resetSelector = '[data-id="integrations-service-key-reset"]'
const whySelector = '[data-id="integrations-service-key-reset-info"]'
const resetConfirmationSelector =
  '[data-id="integrations-service-key-reset-confirm"]'
const modal = () => new DOMWrapper(document.body).get('[role="dialog"]')
const password = () => modal().get<HTMLInputElement>('input[type="password"]')
const confirmation = () =>
  modal().get<HTMLButtonElement>('[data-id="integrations-service-key-submit"]')
const resetConfirmation = () =>
  modal().get<HTMLButtonElement>(resetConfirmationSelector)
const closeReset = () =>
  modal()
    .get('[data-id="integrations-service-key-reset-close"]')
    .trigger('click')
const resetStatuses = () =>
  modal()
    .findAll('dd')
    .map(({ element }) =>
      Array.from(element.children, (child) => child.textContent?.trim()),
    )

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
})

function harness(viewer: boolean, daemonServed = true) {
  const page = HilosPages.INTEGRATIONS_SECRETS
  const scopes = new ScopeManager()
  scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }
  releases.push(bindAdminAccess(scopes))

  let state: ConnectionState = 'connected'
  const listeners: {
    [K in keyof TestEvents]: Set<(payload: TestEvents[K]) => void>
  } = {
    state: new Set(),
    projectSignal: new Set(),
    tableWindow: new Set(),
    tableViewportDelta: new Set(),
  }
  function emit<K extends keyof TestEvents>(event: K, payload: TestEvents[K]) {
    for (const listener of listeners[event]) listener(payload)
  }
  const sendTableRowFocus = vi.fn()
  const sendTableViewport = vi.fn<
    (
      page: string,
      table: string,
      descriptor: TableViewportDescriptor,
    ) => boolean
  >(() => true)
  const connection = {
    get state() {
      return state
    },
    on<K extends keyof TestEvents>(
      event: K,
      listener: (payload: TestEvents[K]) => void,
    ) {
      listeners[event]?.add(listener)
      return () => listeners[event]?.delete(listener)
    },
    registerTableWindow() {},
    unregisterTableWindow() {},
    sendTableViewport,
    sendTableRendered() {},
    sendTableFacets() {},
    sendTableRowFocus,
  } as unknown as HilosConnection
  const wireRow = (row: HilosServiceKeyRow) => ({
    rowKey: row.code,
    slots: { [INTEGRATIONS_SERVICE_KEY_SLOT]: row },
  })
  const windowOf = (rows: readonly HilosServiceKeyRow[]) => ({
    rows: rows.map(wireRow),
    totalCount: rows.length,
    totalExact: true,
    firstAnchor: null,
    lastAnchor: null,
    limit: 25,
  })
  function emitSubscription(payload: PageResponseWire['payload']) {
    const type = SIGNAL_TYPE_PAGE_RESPONSE
    const data = pageResponseSchema.parse({ page, payload })
    emit('projectSignal', {
      kind: 'project',
      type,
      data,
      envelope: { type, data },
    })
  }
  const routes = createAppPageRouter({})
  const router = {
    currentRoute: createSignal<PageRouteMatch>({
      page,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(resolveHilosPath(page) ?? ''),
    pageIdentity: createSignal<HilosPageIdentity>({
      label: 'Service keys',
      lead: '',
      breadcrumb: [],
      children: [],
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
    }),
    resolvePath: (key, params) =>
      key === HilosPages.DAEMON_ENV_MISMATCH && !daemonServed
        ? undefined
        : routes.path(key, params),
    navigate: vi.fn(),
  } satisfies Pick<
    HilosRouter,
    'currentRoute' | 'currentPath' | 'pageIdentity' | 'resolvePath' | 'navigate'
  >
  const dispatch = vi.fn<ActionLifecycle['dispatch']>()
  const actions = { dispatch } as unknown as ActionLifecycle
  const view = mount(HilosIntegrationsSecretsPage, {
    props: { context: { scopes, connection, actions } },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router } },
  })

  return {
    view,
    dispatch,
    navigate: router.navigate,
    sendTableRowFocus,
    sendTableViewport,
    leave: () => scopes.openPage(HilosPages.INTEGRATIONS),
    push(rows: readonly HilosServiceKeyRow[], requestId?: string) {
      emit('tableWindow', {
        data: {
          page,
          tableKey: INTEGRATIONS_SERVICE_KEYS_TABLE,
          ...windowOf(rows),
          requestId,
        },
      })
    },
    setConnectionState(next: ConnectionState) {
      state = next
      emit('state', next)
    },
    answerSubscription(rows: readonly HilosServiceKeyRow[]) {
      emitSubscription({
        windows: {
          [INTEGRATIONS_SERVICE_KEYS_TABLE]: {
            ...windowOf(rows),
            filter: {},
            sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
          },
        },
      })
    },
    refuseSubscriptionWindow() {
      emitSubscription({
        refusedWindows: {
          [INTEGRATIONS_SERVICE_KEYS_TABLE]: { errorCode: 'internal_error' },
        },
      })
    },
    leaveFilteredWindow(rowKey: string, row?: HilosServiceKeyRow) {
      emit('tableViewportDelta', {
        data: {
          page,
          tableKey: INTEGRATIONS_SERVICE_KEYS_TABLE,
          kind: 'row_removed',
          reason: 'left_set',
          rowKey,
          row: row && wireRow(row),
        },
      })
    },
    nextReply() {
      let resolve!: (result: ActionResult) => void
      let reject!: (reason: ActionError) => void
      const done = new Promise<ActionResult>((accept, refuse) => {
        resolve = accept
        reject = refuse
      })
      dispatch.mockReturnValueOnce({
        requestId: 'request',
        loading: createSignal(false),
        done,
      })

      return { resolve, reject }
    },
  }
}

describe('HilosIntegrationsSecretsPage', () => {
  it.each(['full', 'view'] as const)(
    'shows the same Service key metadata for %s access',
    async (access) => {
      const { view, navigate, push, dispatch } = harness(access === 'view')
      expect(hilosAdminAccess.get()).toBe(access)
      push([providerKey, unresolvedKey, outsideKey])
      await nextTick()

      expect(view.findAll('h1')).toHaveLength(1)
      expect(view.get('h1').text()).toBe('Integrations')
      const currentTab = view.get('[data-id="hilos-page-tabs"] [aria-current]')
      expect(currentTab.attributes('aria-current')).toBe('page')
      expect(currentTab.text()).toBe('Service keys')
      const table = view.get('table')
      expect(table.attributes('aria-labelledby')).toBe(
        view.get('h1').attributes('id'),
      )
      const sectionSelector = '[data-id="integrations-service-key-section"]'
      for (const [key, value, source] of [
        [providerKey, 'Set', 'Set here'],
        [unresolvedKey, 'Set', 'From env'],
        [outsideKey, 'Not set', 'Not set'],
      ] as const) {
        const row = table.get(rowSelector(key.code))
        const [label, service, status] = row.findAll('td')
        expect(label!.text()).toContain(key.label)
        expect(
          label!.get('[data-id="integrations-service-key-code"]').text(),
        ).toBe(key.code)
        expect(service!.text()).toContain(key.service)
        expect(
          status!.get('[data-id="integrations-service-key-value"]').text(),
        ).toBe(value)
        expect(
          status!.get('[data-id="integrations-service-key-source"]').text(),
        ).toBe(source)
        if (!key.settable) expect(row.find('button').exists()).toBe(false)
      }
      const action = table
        .get(rowSelector(providerKey.code))
        .get<HTMLButtonElement>(actionSelector)
      expect(action.attributes('aria-label')).toBe(
        'Replace Google client secret',
      )
      expect(action.element.disabled).toBe(access === 'view')
      if (access === 'view') {
        expect(action.attributes('aria-describedby')).toBe(
          HILOS_VIEW_MODE_STRIP_TEXT_ID,
        )
        await action.trigger('click')
        expect(document.querySelector('[role="dialog"]')).toBeNull()
        expect(dispatch).not.toHaveBeenCalled()
      }

      const link = table
        .get(rowSelector(providerKey.code))
        .get(sectionSelector)
        .get('a')
      const path = resolveHilosPath(
        providerKey.sectionPage,
        providerKey.sectionParams,
      )
      expect(link.text()).toBe(providerKey.sectionLabel)
      expect(link.attributes('href')).toBe(path)
      await link.trigger('click')
      expect(navigate).toHaveBeenCalledWith(path)

      const plain = table
        .get(rowSelector(unresolvedKey.code))
        .get(sectionSelector)
      expect(plain.text()).toBe(unresolvedKey.sectionLabel)
      expect(plain.find('a').exists()).toBe(false)
      const outside = table.get(rowSelector(outsideKey.code))
      expect(outside.find(sectionSelector).exists()).toBe(false)
      expect(outside.find('a').exists()).toBe(false)
    },
  )

  it('shows cluster coverage in the table and card and links only to a served Daemon page', async () => {
    const page = HilosPages.DAEMON_ENV_MISMATCH
    const partial = {
      ...outsideKey,
      source: 'env',
      envPresence: {
        state: 'ready',
        setNodes: 2,
        totalNodes: 4,
        unansweredNodes: 1,
      },
    } satisfies HilosServiceKeyRow
    const linked = { ...partial, daemonMismatchPage: page }
    const value = '[data-id="integrations-service-key-value"]'
    const source = '[data-id="integrations-service-key-source"]'
    const locations = [
      rowSelector(partial.code),
      `[data-id="hilos-table-card-${partial.code}"]`,
    ]
    const { view, push, navigate } = harness(true)
    push([linked])
    await nextTick()

    const path = resolveHilosPath(page, {})
    for (const location of locations) {
      const row = view.get(location)
      expect(row.get(value).text()).toBe(
        'Set on 2 of 4 nodes · 1 node has not reported',
      )
      expect(row.get(source).text()).toBe('From env')
      const link = row.get('a[href]')
      expect(link.text()).toBe('Environment differences')
      expect(link.attributes('href')).toBe(path)
      await link.trigger('click')
      expect(navigate).toHaveBeenLastCalledWith(path)
    }

    const ready = (
      setNodes: number,
      totalNodes: number,
      unansweredNodes: number,
    ) =>
      ({
        ...partial,
        source: setNodes > 0 ? 'env' : 'none',
        envPresence: { state: 'ready', setNodes, totalNodes, unansweredNodes },
      }) satisfies HilosServiceKeyRow
    for (const [row, label, badge] of [
      [partial, 'Set on 2 of 4 nodes · 1 node has not reported', 'From env'],
      [
        ready(2, 3, 1),
        'Set on 2 of 3 nodes · 1 node has not reported',
        'From env',
      ],
      [
        ready(0, 3, 2),
        'Not set on reporting nodes · 2 nodes have not reported',
      ],
      [ready(0, 3, 3), 'No nodes have reported'],
      [
        { ...partial, envPresence: { state: 'pending' } },
        'Checking environment coverage',
      ],
      [ready(3, 3, 0), 'Set', 'From env'],
      [ready(0, 3, 0), 'Not set', 'Not set'],
    ] as const) {
      push([row])
      await nextTick()
      for (const location of locations) {
        const displayed = view.get(location)
        expect(displayed.get(value).text()).toBe(label)
        expect(displayed.find('a[href]').exists()).toBe(false)
        const sourceBadge = displayed.find(source)
        expect(sourceBadge.exists() ? sourceBadge.text() : undefined).toBe(
          badge,
        )
      }
    }

    const unavailable = harness(false, false)
    unavailable.push([linked])
    await nextTick()
    for (const location of locations) {
      const row = unavailable.view.get(location)
      expect(row.get(value).text()).toBe(
        'Set on 2 of 4 nodes · 1 node has not reported',
      )
      expect(row.find('a[href]').exists()).toBe(false)
    }
  })

  it('offers Set for an unset key and Replace for either configured source', async () => {
    const { view, push, dispatch } = harness(false)
    for (const [source, action] of [
      ['none', 'Set'],
      ['env', 'Replace'],
      ['here', 'Replace'],
    ] as const) {
      push([{ ...providerKey, source }])
      await nextTick()
      const button = view.get(rowSelector(providerKey.code)).get(actionSelector)
      expect(button.attributes('aria-label')).toBe(
        `${action} ${providerKey.label}`,
      )
      await button.trigger('click')
      expect(modal().attributes('aria-label')).toBe(
        `${action} · ${providerKey.label}`,
      )
      expect(modal().text()).toContain(providerKey.service)
      expect(modal().text()).toContain('takes precedence over the environment')
      expect(confirmation().text()).toBe(action)
      expect(password().element.value).toBe('')
      await password().setValue('discard this')
      await modal()
        .get('[data-id="integrations-service-key-cancel"]')
        .trigger('click')
      expect(document.querySelector('[role="dialog"]')).toBeNull()
    }
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('submits once, clears the draft only on acknowledgement and waits for the server row', async () => {
    const { view, push, dispatch, nextReply } = harness(false)
    push([{ ...providerKey, source: 'none' }])
    await nextTick()
    const action = view.get(rowSelector(providerKey.code)).get(actionSelector)
    await action.trigger('click')
    expect(password().element.value).toBe('')
    expect(confirmation().element.disabled).toBe(true)
    await password().setValue('new key value')
    const reply = nextReply()
    confirmation().element.click()
    await modal().get('form').trigger('submit')

    expect(dispatch).toHaveBeenCalledExactlyOnceWith(setAction, {
      code: providerKey.code,
      value: 'new key value',
    })
    expect(confirmation().attributes('aria-busy')).toBe('true')
    expect(password().element.value).toBe('new key value')
    expect(hilosToasts.toasts.get()).toEqual([])

    reply.resolve({})
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(hilosToasts.toasts.get().map((toast) => toast.message)).toEqual([
      'Google client secret set.',
    ])
    const source = () =>
      view
        .get(rowSelector(providerKey.code))
        .get('[data-id="integrations-service-key-source"]')
        .text()
    expect(source()).toBe('Not set')
    push([providerKey])
    await nextTick()
    expect(source()).toBe('Set here')
    await view
      .get(rowSelector(providerKey.code))
      .get(actionSelector)
      .trigger('click')
    expect(password().element.value).toBe('')
  })

  it('keeps the server refusal and draft in the form so the administrator can retry', async () => {
    const { view, push, dispatch, nextReply } = harness(false)
    push([providerKey])
    await nextTick()
    await view
      .get(rowSelector(providerKey.code))
      .get(actionSelector)
      .trigger('click')
    await password().setValue('first value')
    const refusal = nextReply()
    await modal().get('form').trigger('submit')
    const reason = 'The OAuth client secret could not be saved.'
    refusal.reject(new ActionError(setAction, 'fail', reason))
    await flushPromises()
    expect(modal().get('[role="alert"]').text()).toContain(reason)
    expect(password().element.value).toBe('first value')
    expect(confirmation().element.disabled).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    await password().setValue('corrected value')
    const retry = nextReply()
    await modal().get('form').trigger('submit')
    expect(dispatch).toHaveBeenLastCalledWith(setAction, {
      code: providerKey.code,
      value: 'corrected value',
    })
    retry.resolve({})
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
  })

  it('previews the environment default and reports reset success once when acknowledged', async () => {
    const { view, push, dispatch, nextReply } = harness(false)
    push([providerKey])
    await nextTick()
    const row = view.get(rowSelector(providerKey.code))
    const reset = row.get(resetSelector)
    expect(reset.attributes('aria-label')).toBe(
      'Reset Google client secret to default',
    )
    expect(reset.get('i').attributes('aria-hidden')).toBe('true')
    expect(row.find(whySelector).exists()).toBe(false)

    const preview = nextReply()
    await reset.trigger('click')
    expect(dispatch.mock.calls[0]?.slice(0, 2)).toEqual([
      resetInfoAction,
      { code: providerKey.code },
    ])
    expect(modal().attributes('aria-label')).toBe(
      'Reset to default · Google client secret',
    )
    expect(modal().get('[role="status"]').text()).toBe('Loading reset details…')
    expect(resetConfirmation().element.disabled).toBe(true)
    preview.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await flushPromises()
    expect(
      modal()
        .findAll('dt')
        .map((term) => term.text()),
    ).toEqual(['Current', 'After reset'])
    expect(resetStatuses()).toEqual([
      ['Set', 'Set here'],
      ['Set', 'From env'],
    ])
    expect(resetConfirmation().element.disabled).toBe(false)

    const resetReply = nextReply()
    const confirm = resetConfirmation()
    confirm.element.focus()
    expect(document.activeElement).toBe(confirm.element)
    confirm.element.click()
    confirm.element.click()
    await nextTick()
    expect(confirm.attributes('aria-busy')).toBe('true')
    expect(confirm.attributes('aria-disabled')).toBe('true')
    expect(confirm.element.disabled).toBe(false)
    expect(document.activeElement).toBe(confirm.element)
    await confirm.trigger('click')
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(dispatch).toHaveBeenLastCalledWith(resetAction, {
      code: providerKey.code,
      expectedAfterSource: 'env',
      warningShown: false,
    })
    expect(hilosToasts.toasts.get()).toEqual([])

    const message = 'The service key was reset to its default.'
    resetReply.resolve({ message })
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(hilosToasts.toasts.get().map((toast) => toast.message)).toEqual([
      message,
    ])
    const source = '[data-id="integrations-service-key-source"]'
    expect(row.get(source).text()).toBe('Set here')
    push([{ ...providerKey, source: 'env' }])
    await nextTick()
    expect(view.get(rowSelector(providerKey.code)).get(source).text()).toBe(
      'From env',
    )
  })

  it('shows the warning and unset forecast before a reset without an environment default', async () => {
    const { view, push, dispatch, nextReply } = harness(false)
    push([providerKey])
    await nextTick()
    const preview = nextReply()
    await view
      .get(rowSelector(providerKey.code))
      .get(resetSelector)
      .trigger('click')
    const warning = 'Google sign-in will no longer be offered.'
    preview.resolve({ reply: { source: 'here', afterSource: 'none', warning } })
    await flushPromises()

    expect(resetStatuses()).toEqual([
      ['Set', 'Set here'],
      ['Not set', 'Not set'],
    ])
    expect(modal().text()).toContain(warning)
    expect(resetConfirmation().element.disabled).toBe(false)
    await closeReset()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(dispatch).toHaveBeenCalledTimes(1)
  })

  it('lets a viewer read why an environment or unset key cannot be reset', async () => {
    const { view, push, dispatch, nextReply } = harness(true)
    const envKey = {
      ...unresolvedKey,
      settable: true,
    } satisfies HilosServiceKeyRow
    const unsetKey = {
      ...outsideKey,
      settable: true,
    } satisfies HilosServiceKeyRow
    push([providerKey, envKey, unsetKey])
    await nextTick()
    const configured = view.get(rowSelector(providerKey.code))
    const configuredReset = configured.get<HTMLButtonElement>(resetSelector)
    expect(configuredReset.element.disabled).toBe(true)
    expect(configuredReset.attributes('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(configured.find(whySelector).exists()).toBe(false)

    for (const [key, reason] of [
      [envKey, 'This key is configured by the environment.'],
      [unsetKey, 'This key has no configured value.'],
    ] as const) {
      const row = view.get(rowSelector(key.code))
      expect(row.get<HTMLButtonElement>(actionSelector).element.disabled).toBe(
        true,
      )
      expect(row.get<HTMLButtonElement>(resetSelector).element.disabled).toBe(
        true,
      )
      const why = row.get<HTMLButtonElement>(whySelector)
      expect(why.element.disabled).toBe(false)
      expect(why.attributes('aria-label')).toBe(
        `Why reset is unavailable for ${key.label}`,
      )
      expect(why.get('i').attributes('aria-hidden')).toBe('true')
      const reply = nextReply()
      await why.trigger('click')
      expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
        resetInfoAction,
        { code: key.code },
      ])
      reply.resolve({ reply: { source: key.source, reason } })
      await flushPromises()
      expect(modal().text()).toContain(reason)
      expect(modal().find(resetConfirmationSelector).exists()).toBe(false)
      await closeReset()
    }
    expect(dispatch).toHaveBeenCalledTimes(2)
  })

  it.each(['preview', 'reset'] as const)(
    'reads a fresh preview after the connection drops during %s',
    async (interrupted) => {
      const {
        view,
        dispatch,
        nextReply,
        setConnectionState,
        answerSubscription,
        sendTableRowFocus,
      } = harness(false)
      answerSubscription([providerKey])
      await nextTick()
      const firstPreview = nextReply()
      await view
        .get(rowSelector(providerKey.code))
        .get(resetSelector)
        .trigger('click')

      let pending = firstPreview
      if (interrupted === 'reset') {
        firstPreview.resolve({
          reply: { source: 'here', afterSource: 'env', warning: null },
        })
        await flushPromises()
        pending = nextReply()
        await resetConfirmation().trigger('click')
      }

      const newPreview = nextReply()
      const callsBeforeDrop = dispatch.mock.calls.length
      setConnectionState('reconnecting')
      pending.reject(
        new ActionError(
          interrupted === 'preview' ? resetInfoAction : resetAction,
          'disconnected',
          'The connection dropped before the action completed.',
        ),
      )
      await flushPromises()
      expect(resetConfirmation().element.disabled).toBe(true)
      expect(dispatch).toHaveBeenCalledTimes(callsBeforeDrop)

      setConnectionState('connected')
      await flushPromises()
      expect(dispatch).toHaveBeenCalledTimes(callsBeforeDrop)
      expect(resetConfirmation().element.disabled).toBe(true)

      const focusBeforeRecovery = sendTableRowFocus.mock.calls.length
      answerSubscription([providerKey])
      await flushPromises()
      expect(sendTableRowFocus).toHaveBeenCalledTimes(focusBeforeRecovery + 1)
      expect(sendTableRowFocus).toHaveBeenLastCalledWith(
        HilosPages.INTEGRATIONS_SECRETS,
        INTEGRATIONS_SERVICE_KEYS_TABLE,
        providerKey.code,
      )
      expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
        resetInfoAction,
        { code: providerKey.code },
      ])
      expect(dispatch).toHaveBeenCalledTimes(callsBeforeDrop + 1)
      expect(resetConfirmation().element.disabled).toBe(true)
      answerSubscription([providerKey])

      newPreview.resolve({
        reply: { source: 'here', afterSource: 'none', warning: null },
      })
      await flushPromises()
      expect(resetStatuses()).toEqual([
        ['Set', 'Set here'],
        ['Not set', 'Not set'],
      ])
      expect(resetConfirmation().element.disabled).toBe(false)
      expect(dispatch).toHaveBeenCalledTimes(callsBeforeDrop + 1)
    },
  )

  it('recovers reset guidance when a standalone window follows a refused subscription window', async () => {
    const {
      view,
      push,
      dispatch,
      nextReply,
      setConnectionState,
      answerSubscription,
      refuseSubscriptionWindow,
      sendTableRowFocus,
    } = harness(false)
    const envKey = { ...unresolvedKey, settable: true }
    answerSubscription([providerKey, envKey])
    await nextTick()
    const beforeDrop = nextReply()
    await view
      .get(rowSelector(providerKey.code))
      .get(resetSelector)
      .trigger('click')
    beforeDrop.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await flushPromises()

    setConnectionState('reconnecting')
    setConnectionState('connected')
    refuseSubscriptionWindow()
    await nextTick()
    expect(resetConfirmation().element.disabled).toBe(true)
    expect(view.find(rowSelector(providerKey.code)).exists()).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(1)

    const recovered = nextReply()
    const focusBeforeRecovery = sendTableRowFocus.mock.calls.length
    push([providerKey, envKey])
    await flushPromises()
    expect(view.find(rowSelector(providerKey.code)).exists()).toBe(true)
    expect(sendTableRowFocus).toHaveBeenCalledTimes(focusBeforeRecovery + 1)
    expect(dispatch).toHaveBeenCalledTimes(2)
    expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
      resetInfoAction,
      { code: providerKey.code },
    ])
    expect(resetConfirmation().element.disabled).toBe(true)
    recovered.resolve({
      reply: { source: 'here', afterSource: 'none', warning: null },
    })
    await flushPromises()
    expect(resetStatuses()).toEqual([
      ['Set', 'Set here'],
      ['Not set', 'Not set'],
    ])
    expect(resetConfirmation().element.disabled).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(2)
    await closeReset()

    const explanation = nextReply()
    await view.get(rowSelector(envKey.code)).get(whySelector).trigger('click')
    expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
      resetInfoAction,
      { code: envKey.code },
    ])
    const reason = 'This key is configured by the environment.'
    explanation.resolve({ reply: { source: envKey.source, reason } })
    await flushPromises()
    expect(modal().text()).toContain(reason)
    expect(dispatch).toHaveBeenCalledTimes(3)
  })

  it('waits for the matching window even when the recovered filter has no rows', async () => {
    const {
      view,
      push,
      dispatch,
      nextReply,
      setConnectionState,
      answerSubscription,
      sendTableRowFocus,
      sendTableViewport,
    } = harness(false)
    answerSubscription([providerKey])
    await nextTick()
    setConnectionState('reconnecting')
    setConnectionState('connected')
    await view.get('[data-id="hilos-table-search"]').setValue('another service')
    const superseded = sendTableViewport.mock.lastCall?.[2].requestId
    expect(superseded).toEqual(expect.any(String))
    const preview = nextReply()
    await view
      .get(rowSelector(providerKey.code))
      .get(resetSelector)
      .trigger('click')

    const focusBeforeRecovery = sendTableRowFocus.mock.calls.length
    answerSubscription([providerKey])
    const corrected = sendTableViewport.mock.lastCall?.[2]
    expect(corrected?.filter).toEqual({ search: 'another service' })
    expect(corrected?.requestId).toEqual(expect.any(String))
    expect(corrected?.requestId).not.toBe(superseded)
    push([], superseded)
    await flushPromises()
    expect(sendTableRowFocus).toHaveBeenCalledTimes(focusBeforeRecovery)
    expect(view.find(rowSelector(providerKey.code)).exists()).toBe(true)
    expect(dispatch).not.toHaveBeenCalled()
    expect(resetConfirmation().element.disabled).toBe(true)

    push([], corrected?.requestId)
    await flushPromises()
    expect(view.find(rowSelector(providerKey.code)).exists()).toBe(false)
    expect(sendTableRowFocus).toHaveBeenCalledTimes(focusBeforeRecovery + 1)
    expect(sendTableRowFocus).toHaveBeenLastCalledWith(
      HilosPages.INTEGRATIONS_SECRETS,
      INTEGRATIONS_SERVICE_KEYS_TABLE,
      providerKey.code,
    )
    expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
      resetInfoAction,
      { code: providerKey.code },
    ])
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(resetConfirmation().element.disabled).toBe(true)
    preview.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await flushPromises()
    expect(resetConfirmation().element.disabled).toBe(false)
    expect(dispatch).toHaveBeenCalledTimes(1)
  })

  it('shows a concurrent reset in the open dialog while the row still waits for Apply', async () => {
    const {
      view,
      push,
      dispatch,
      nextReply,
      leaveFilteredWindow,
      sendTableRowFocus,
    } = harness(false)
    push([providerKey])
    await nextTick()
    const row = view.get(rowSelector(providerKey.code))
    const preview = nextReply()
    await row.get(resetSelector).trigger('click')
    preview.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await flushPromises()
    expect(resetConfirmation().element.disabled).toBe(false)

    leaveFilteredWindow(providerKey.code, { ...providerKey, source: 'env' })
    await nextTick()
    expect(resetStatuses()).toEqual([['Set', 'From env']])
    expect(modal().text()).toContain('Already reset elsewhere.')
    expect(resetConfirmation().element.disabled).toBe(true)
    expect(row.get('[data-id="integrations-service-key-source"]').text()).toBe(
      'Set here',
    )
    expect(view.get('[data-id="hilos-table-apply"]').text()).toBe('Apply')
    expect(dispatch).toHaveBeenCalledTimes(1)
    expect(sendTableRowFocus).toHaveBeenLastCalledWith(
      HilosPages.INTEGRATIONS_SECRETS,
      INTEGRATIONS_SERVICE_KEYS_TABLE,
      providerKey.code,
    )
    await closeReset()
    expect(sendTableRowFocus).toHaveBeenLastCalledWith(
      HilosPages.INTEGRATIONS_SECRETS,
      INTEGRATIONS_SERVICE_KEYS_TABLE,
      '',
    )
  })

  it('resolves a pending departure before opening a reset dialog', async () => {
    const { view, push, dispatch, nextReply, leaveFilteredWindow } =
      harness(false)
    push([providerKey])
    await nextTick()
    leaveFilteredWindow(providerKey.code)
    await nextTick()
    expect(view.get('[data-id="hilos-table-apply"]').text()).toBe('Apply')
    nextReply()
    await view
      .get(rowSelector(providerKey.code))
      .get(resetSelector)
      .trigger('click')
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('ignores guidance from old openings and requires a fresh confirmation after refusal', async () => {
    const { view, push, dispatch, nextReply, leave } = harness(false)
    const secondKey = {
      ...unresolvedKey,
      settable: true,
      source: 'here',
    } satisfies HilosServiceKeyRow
    push([providerKey, secondKey])
    await nextTick()
    const firstReset = view
      .get(rowSelector(providerKey.code))
      .get(resetSelector)
    const secondReset = view.get(rowSelector(secondKey.code)).get(resetSelector)

    const oldPreview = nextReply()
    await firstReset.trigger('click')
    await closeReset()
    const preview = nextReply()
    await secondReset.trigger('click')
    preview.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    oldPreview.resolve({
      reply: { source: 'none', reason: 'Nothing to reset for the first key.' },
    })
    await flushPromises()
    expect(modal().attributes('aria-label')).toBe(
      `Reset to default · ${secondKey.label}`,
    )
    expect(modal().text()).toContain('From env')
    expect(resetConfirmation().element.disabled).toBe(false)

    const refusedReset = nextReply()
    const refreshedPreview = nextReply()
    await resetConfirmation().trigger('click')
    const refusal = 'The default changed. Review the reset again.'
    refusedReset.reject(new ActionError(resetAction, 'fail', refusal))
    await flushPromises()
    expect(modal().get('[role="alert"]').text()).toContain(refusal)
    expect(modal().get('[role="status"]').text()).toBe('Loading reset details…')
    expect(resetConfirmation().element.disabled).toBe(true)
    expect(dispatch.mock.lastCall?.slice(0, 2)).toEqual([
      resetInfoAction,
      { code: secondKey.code },
    ])

    const warning = 'The provider will become unavailable.'
    refreshedPreview.resolve({
      reply: { source: 'here', afterSource: 'none', warning },
    })
    await flushPromises()
    expect(modal().text()).toContain(warning)
    expect(modal().get('[role="alert"]').text()).toContain(refusal)
    expect(dispatch).toHaveBeenCalledTimes(4)

    const secondRefusal = nextReply()
    const unavailablePreview = nextReply()
    await resetConfirmation().trigger('click')
    expect(dispatch).toHaveBeenLastCalledWith(resetAction, {
      code: secondKey.code,
      expectedAfterSource: 'none',
      warningShown: true,
    })
    const unavailable = 'There is no longer a value set here.'
    secondRefusal.reject(new ActionError(resetAction, 'fail', unavailable))
    unavailablePreview.resolve({
      reply: { source: 'none', reason: 'The key is unset.' },
    })
    await flushPromises()
    expect(modal().get('[role="alert"]').text()).toContain(unavailable)
    expect(modal().text()).toContain('The key is unset.')
    expect(modal().find(resetConfirmationSelector).exists()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])
    await closeReset()

    const abandonedPreview = nextReply()
    await firstReset.trigger('click')
    leave()
    abandonedPreview.resolve({
      reply: { source: 'here', afterSource: 'env', warning: null },
    })
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
  })
})
