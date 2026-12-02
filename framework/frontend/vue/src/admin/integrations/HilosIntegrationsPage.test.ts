import { enableAutoUnmount, mount } from '@vue/test-utils'
import {
  INTEGRATIONS_OVERVIEW_DATA,
  hilosServiceKeysTile,
  type HilosIntegrationsOverview,
} from '@hilos/core/admin/integrations'
import {
  bindAdminAccess,
  createAppPageRouter,
  createSignal,
  HilosPages,
  pageIdentity,
  ScopeManager,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosIntegrationsPage from './HilosIntegrationsPage.vue'

const overview = {
  serviceKeys: { count: 5, notSet: 3 },
} satisfies HilosIntegrationsOverview

const sectionLead =
  'Outside platforms the project connects to, and the keys it holds for outside services.'

enableAutoUnmount(afterEach)
const releases: Array<() => void> = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
})

function harness(viewer = false) {
  const page = HilosPages.INTEGRATIONS
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  scopes.session.data.set('adminViewMode', viewer)
  if (!viewer) {
    const user = { type: 'users', id: '1' }
    scopes.session.entities.upsert(user, { admin: true })
    scopes.session.data.set('currentUser', user)
  }
  releases.push(bindAdminAccess(scopes))
  const routes = createAppPageRouter({})
  const navigation: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(routes.path(page, {}) ?? '/hilos/integrations'),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (key, params) => routes.path(key, params),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
  const answer = (data: HilosIntegrationsOverview = overview): void => {
    scope.data.set('pageLabel', 'Integrations')
    scope.data.set('pageLead', sectionLead)
    scope.data.set('pageHeadOwner', {
      page,
      label: 'Integrations',
      lead: sectionLead,
      icon: 'bi-puzzle',
    })
    scope.data.set('pageBreadcrumb', [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page, label: 'Integrations' },
    ])
    scope.data.set('pageTabs', [{ page, label: 'Integrations' }])
    scope.data.set('pageChildren', [])
    scope.data.set(INTEGRATIONS_OVERVIEW_DATA, data)
  }
  const view = mount(HilosIntegrationsPage, {
    props: { context: { scopes } },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: navigation } },
  })
  return { scope, view, answer }
}

describe('HilosIntegrationsPage', () => {
  it.each([false, true])(
    'draws the Service keys tile under the shared head (viewer=%s)',
    async (viewer) => {
      const { view, scope, answer } = harness(viewer)
      answer()
      await nextTick()
      const tile = hilosServiceKeysTile(overview)
      expect(view.findAll('h1').map((heading) => heading.text())).toEqual([
        'Integrations',
      ])
      expect(view.find('[data-id="hilos-page-tabs"]').exists()).toBe(false)
      const section = view.get('[data-id="integrations-overview-service-keys"]')
      expect(section.get('h2').text()).toBe(tile.label)
      expect(section.text()).toContain(tile.value)
      expect(section.text()).toContain(tile.note)
      expect(section.get('h2').get('i').attributes('aria-hidden')).toBe('true')

      const allSet = { serviceKeys: { count: 5, notSet: 0 } }
      scope.data.set(INTEGRATIONS_OVERVIEW_DATA, allSet)
      await nextTick()
      const updated = hilosServiceKeysTile(allSet)
      expect(section.get('h2').text()).toBe(updated.label)
      expect(section.text()).toContain(updated.value)
      expect(section.text()).toContain(updated.note)
      expect(section.text()).not.toContain(tile.note)
    },
  )

  it('shows a skeleton until the overview arrives', async () => {
    const { view, answer } = harness()
    const body = view.get('[data-id="integrations-overview"]')
    expect(body.find('[data-id="hilos-skeleton"]').exists()).toBe(true)
    expect(
      body.find('[data-id="integrations-overview-service-keys"]').exists(),
    ).toBe(false)
    answer()
    await nextTick()
    expect(body.find('[data-id="hilos-skeleton"]').exists()).toBe(false)
    expect(
      body.find('[data-id="integrations-overview-service-keys"]').exists(),
    ).toBe(true)
  })

  it('updates the Service keys tile from pending to confirmed counts with incomplete coverage', async () => {
    const { view, scope, answer } = harness()
    answer({
      serviceKeys: {
        count: 5,
        notSet: 0,
        notOnAllNodes: 0,
        envCoverage: 'pending',
      },
    })
    await nextTick()

    const tile = view.get('[data-id="integrations-overview-service-keys"]')
    expect(view.find('[data-id="hilos-skeleton"]').exists()).toBe(false)
    expect(tile.text()).toContain('Checking environment coverage')
    expect(tile.text()).not.toContain('All set')

    scope.data.set(INTEGRATIONS_OVERVIEW_DATA, {
      serviceKeys: {
        count: 5,
        notSet: 0,
        notOnAllNodes: 1,
        envCoverage: 'partial',
      },
    } satisfies HilosIntegrationsOverview)
    await nextTick()

    expect(tile.text()).toContain(
      '1 set on some nodes · Some nodes have not reported',
    )
    expect(tile.text()).not.toContain('All set')
    expect(tile.text()).not.toContain('Checking environment coverage')
  })
})
