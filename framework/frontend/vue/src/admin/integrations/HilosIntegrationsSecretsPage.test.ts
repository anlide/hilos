import {
  INTEGRATIONS_SERVICE_KEY_SLOT,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_SECTION_NONE,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  hilosAdminAccess,
  HilosPages,
  resolveHilosPath,
  ScopeManager,
  type HilosConnection,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
  type ParsedSignal,
} from '@hilos/core/base'
import { enableAutoUnmount, mount } from '@vue/test-utils'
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
} satisfies HilosServiceKeyRow

type TableWindow = Extract<ParsedSignal, { kind: 'tableWindow' }>

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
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
  const view = mount(HilosIntegrationsSecretsPage, {
    props: { context: { scopes, connection } },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router } },
  })

  return {
    view,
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
  }
}

describe('HilosIntegrationsSecretsPage', () => {
  it.each(['full', 'view'] as const)(
    'shows the same read-only Service keys table for %s access',
    async (access) => {
      const { view, navigate, push } = harness(access === 'view')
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
        const row = table.get(`[data-id="hilos-table-row-${key.code}"]`)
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
      }
      expect(table.find('tbody td button').exists()).toBe(false)

      const link = table
        .get(`[data-id="hilos-table-row-${providerKey.code}"]`)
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
        .get(`[data-id="hilos-table-row-${unresolvedKey.code}"]`)
        .get(sectionSelector)
      expect(plain.text()).toBe(unresolvedKey.sectionLabel)
      expect(plain.find('a').exists()).toBe(false)
      const outside = table.get(
        `[data-id="hilos-table-row-${outsideKey.code}"]`,
      )
      expect(outside.find(sectionSelector).exists()).toBe(false)
      expect(outside.find('a').exists()).toBe(false)
    },
  )
})
