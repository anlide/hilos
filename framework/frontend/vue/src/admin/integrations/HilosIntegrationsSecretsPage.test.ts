import {
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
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
  resolveHilosPath,
  ScopeManager,
  type ActionLifecycle,
  type ActionResult,
  type HilosConnection,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
  type ParsedSignal,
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
const setAction = 'integrations_service_key_set'
const rowSelector = (code: string) => `[data-id="hilos-table-row-${code}"]`
const actionSelector = '[data-id="integrations-service-key-set"]'
const modal = () => new DOMWrapper(document.body).get('[role="dialog"]')
const password = () => modal().get<HTMLInputElement>('input[type="password"]')
const confirmation = () =>
  modal().get<HTMLButtonElement>('[data-id="integrations-service-key-submit"]')

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
})

function harness(viewer: boolean) {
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

  let pushWindow: ((signal: Pick<TableWindow, 'data'>) => void) | undefined
  const connection = {
    on(event: string, listener: typeof pushWindow) {
      if (event === 'tableWindow') pushWindow = listener
      return () => {
        if (event === 'tableWindow') pushWindow = undefined
      }
    },
    registerTableWindow() {},
    unregisterTableWindow() {},
    sendTableViewport() {},
    sendTableRendered() {},
    sendTableFacets() {},
  } as unknown as HilosConnection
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
    resolvePath: (key, params) => routes.path(key, params),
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
    push(rows: readonly HilosServiceKeyRow[]) {
      pushWindow?.({
        data: {
          page,
          tableKey: INTEGRATIONS_SERVICE_KEYS_TABLE,
          rows: rows.map((row) => ({
            rowKey: row.code,
            slots: { [INTEGRATIONS_SERVICE_KEY_SLOT]: row },
          })),
          totalCount: rows.length,
          totalExact: true,
          firstAnchor: null,
          lastAnchor: null,
          limit: 25,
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
})
