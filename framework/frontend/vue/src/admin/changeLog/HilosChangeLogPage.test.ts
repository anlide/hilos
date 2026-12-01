import { mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  HIDDEN_VALUE,
  HilosPages,
  ScopeManager,
  createSignal,
  ingest,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  type HilosChangeLogContext,
  type HilosChangeLogOverview,
} from '@hilos/core/admin/change-log'

import HilosChangeLogPage from './HilosChangeLogPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

const TABS = [
  { page: HilosPages.CHANGE_LOG, label: 'Overview', path: '/hilos/change-log' },
  {
    page: HilosPages.CHANGE_LOG_FEED,
    label: 'Feed',
    path: '/hilos/change-log/feed',
  },
  {
    page: HilosPages.CHANGE_LOG_TABLES,
    label: 'Tracked tables',
    path: '/hilos/change-log/tables',
  },
  {
    page: HilosPages.CHANGE_LOG_NOISY,
    label: 'Noisy columns',
    path: '/hilos/change-log/noisy',
  },
  {
    page: HilosPages.CHANGE_LOG_ARCHIVE,
    label: 'Archive',
    path: '/hilos/change-log/archive',
  },
]
const OWNER = {
  page: HilosPages.CHANGE_LOG,
  label: 'Change Log',
  lead: 'Who changed what in the tracked tables, and through which action.',
  icon: 'bi-clock-history',
}

const OVERVIEW: HilosChangeLogOverview = {
  journalEntries: 12,
  journalBytes: 2048,
  oldestAt: '2026-09-01T10:00:00.000Z',
  journaledTables: ['bot', 'hilos_user'],
  liveTables: 32,
}
const ARCHIVE = {
  batchCount: 2,
  databaseBytes: 2048,
  fileBytes: 1024,
  oldestMonth: '2025-09',
}

const mounted: ReturnType<typeof mount>[] = []
afterEach(() => {
  for (const wrapper of mounted.splice(0)) wrapper.unmount()
})

async function mountPage({
  unresolved,
  unserved,
  projectRoot = '/hilos',
  snapshot = OVERVIEW,
}: {
  unresolved?: string
  unserved?: string
  projectRoot?: string
  snapshot?: HilosChangeLogOverview | null
} = {}) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG)
  if (snapshot !== null) {
    ingest(scope, { data: { [CHANGE_LOG_OVERVIEW_SECTION]: snapshot } })
  }
  const connection = {
    registerTableWindow: vi.fn(),
    sendTableViewport: vi.fn(),
    sendAction: vi.fn(),
  }
  const context: HilosChangeLogContext = {
    connection: connection as unknown as HilosChangeLogContext['connection'],
    scopes,
  }
  const identity: HilosPageIdentity = {
    label: 'Change Log',
    lead: 'Who changed what in the tracked tables, and through which action.',
    breadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.CHANGE_LOG, label: 'Change Log' },
    ],
    children: [],
    pageHeadOwner: OWNER,
    pageTabs: TABS.map(({ page, label }) => ({ page, label })),
  }
  identity.pageTabs = identity.pageTabs?.filter((tab) => tab.page !== unserved)
  const router: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.CHANGE_LOG,
      params: {},
      admin: true,
    }),
    currentPath: createSignal('/hilos/change-log'),
    currentTitle: createSignal('Change Log'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal<HilosPageIdentity | undefined>(identity),
    dashboardSections: createSignal(undefined),
    resolvePath: (page) =>
      page === unresolved
        ? undefined
        : page === HilosPages.DASHBOARD
          ? projectRoot
          : TABS.find((tab) => tab.page === page)?.path.replace(
              '/hilos',
              projectRoot,
            ),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
  const wrapper = mount(HilosChangeLogPage, {
    attachTo: document.body,
    props: { context: markRaw(context) },
    global: { provide: { [hilosRouterKey as symbol]: router } },
  })
  mounted.push(wrapper)
  await nextTick()
  return { wrapper, connection, router, scope }
}

describe('HilosChangeLogPage', () => {
  it('draws its own overview snapshot under the shared section head with three linked tiles', async () => {
    const { wrapper, connection, router } = await mountPage()
    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.get('h1').text()).toBe('Change Log')
    expect(wrapper.get('h1').attributes('data-id')).toBe(
      'hilos-page-head-title',
    )
    const head = wrapper.get('[data-id="hilos-page-head"]')
    expect(
      head
        .get('.bi-clock-history')
        .element.closest('[aria-hidden]')
        ?.getAttribute('aria-hidden'),
    ).toBe('true')
    expect(head.text()).toContain(OWNER.lead)
    const crumbs = wrapper.get('[data-id="hilos-breadcrumb"]')
    expect(crumbs.attributes('aria-label')).toBe('Breadcrumb')
    expect(crumbs.findAll('li')).toHaveLength(2)
    expect(crumbs.get('a').attributes('href')).toBe('/hilos')
    expect(crumbs.findAll('[aria-current="page"]')).toHaveLength(1)
    expect(crumbs.find('[aria-current="page"] a').exists()).toBe(false)
    const nav = wrapper.get('nav[data-id="hilos-page-tabs"]')
    expect(nav.attributes('aria-label')).toBe('Change Log pages')
    expect(nav.findAll('a').map((link) => link.text())).toEqual(
      TABS.map((tab) => tab.label),
    )
    expect(nav.findAll('a').map((link) => link.attributes('href'))).toEqual(
      TABS.map((tab) => tab.path),
    )
    expect(nav.findAll('[aria-current]')).toHaveLength(1)
    expect(nav.get('[aria-current="page"]').attributes('data-id')).toBe(
      'hilos-page-tab-hilos_change_log',
    )
    expect(nav.get('[aria-current="page"]').classes()).toContain('active')
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="hilos-admin-children"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id^="hilos-admin-child-"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="hilos-table-title"]').exists()).toBe(false)

    const feed = wrapper.get('a[data-id="hilos-change-log-link-feed"]')
    const tables = wrapper.get('a[data-id="hilos-change-log-link-tables"]')
    expect(feed.attributes('href')).toBe('/hilos/change-log/feed')
    expect(tables.attributes('href')).toBe('/hilos/change-log/tables')
    expect(wrapper.findAll('[data-id^="hilos-change-log-link-"]')).toHaveLength(
      3,
    )
    expect(feed.get('[data-id="hilos-change-log-tile-journal"]').text()).toBe(
      '12',
    )
    expect(tables.get('[data-id="hilos-change-log-tile-tracked"]').text()).toBe(
      '2 of 32',
    )
    expect(feed.text()).toContain('In the journal database')
    expect(feed.text()).toContain('since September 2026')
    expect(tables.text()).toContain('Tracked')
    expect(
      wrapper.get('[data-id="hilos-change-log-retention-rule"]').text(),
    ).toBe('—')
    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.find('[data-id="hilos-viewport-table"]').exists()).toBe(
      false,
    )
    expect(
      wrapper.find('[data-id="hilos-change-log-feed-empty"]').exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="modal"]').exists()).toBe(false)
    expect(connection.registerTableWindow).not.toHaveBeenCalled()
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
    expect(connection.sendAction).not.toHaveBeenCalled()
    await feed.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith('/hilos/change-log/feed')
    await tables.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith('/hilos/change-log/tables')
  })

  it('resolves tile addresses through the project router', async () => {
    const { wrapper, router } = await mountPage({
      projectRoot: '/project/admin',
    })
    const feed = wrapper.get('a[data-id="hilos-change-log-link-feed"]')
    expect(feed.attributes('href')).toBe('/project/admin/change-log/feed')
    expect(
      wrapper
        .get('a[data-id="hilos-change-log-link-archive"]')
        .attributes('href'),
    ).toBe('/project/admin/change-log/archive')
    expect(
      wrapper
        .get('a[data-id="hilos-change-log-link-tables"]')
        .attributes('href'),
    ).toBe('/project/admin/change-log/tables')
    await feed.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith(
      '/project/admin/change-log/feed',
    )
  })

  it.each(['unresolved', 'unserved'] as const)(
    'keeps the figures without a fictitious link when a page is %s',
    async (reason) => {
      const { wrapper } = await mountPage({
        unresolved:
          reason === 'unresolved' ? HilosPages.CHANGE_LOG_FEED : undefined,
        unserved:
          reason === 'unserved' ? HilosPages.CHANGE_LOG_TABLES : undefined,
      })
      expect(
        wrapper.findAll('[data-id^="hilos-change-log-link-"]'),
      ).toHaveLength(2)
      expect(
        wrapper
          .find(
            `[data-id="hilos-change-log-link-${reason === 'unresolved' ? 'feed' : 'tables'}"]`,
          )
          .exists(),
      ).toBe(false)
      expect(
        wrapper.get('[data-id="hilos-change-log-tile-journal"]').text(),
      ).toBe('12')
      expect(
        wrapper.get('[data-id="hilos-change-log-tile-tracked"]').text(),
      ).toBe('2 of 32')
    },
  )

  it('keeps existing batches visible under indefinite retention and links to Archive', async () => {
    const { wrapper, router } = await mountPage({
      snapshot: { ...OVERVIEW, archive: ARCHIVE, retentionMonths: 0 },
    })
    const link = wrapper.get('a[data-id="hilos-change-log-link-archive"]')
    expect(link.attributes('aria-label')).toBe('In archive')
    expect(link.attributes('href')).toBe('/hilos/change-log/archive')
    expect(link.get('i').attributes('aria-hidden')).toBe('true')
    expect(link.get('[data-id="hilos-change-log-tile-archive"]').text()).toBe(
      '2 batches',
    )
    expect(link.text()).toContain(
      'Database weight: 2.0 KB · since September 2025',
    )
    expect(link.text()).toContain('Files: 1.0 KB')
    expect(wrapper.findAll('h2').map((heading) => heading.text())).toContain(
      'Database retention',
    )
    expect(
      wrapper.get('[data-id="hilos-change-log-retention-rule"]').text(),
    ).toBe('Keep forever')
    await link.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith('/hilos/change-log/archive')
  })

  it('links a confirmed empty archive and shows its finite retention independently', async () => {
    const { wrapper, router } = await mountPage({
      snapshot: {
        ...OVERVIEW,
        archive: {
          batchCount: 0,
          databaseBytes: 0,
          fileBytes: null,
          oldestMonth: null,
        },
        retentionMonths: 6,
      },
    })
    const link = wrapper.get('a[data-id="hilos-change-log-link-archive"]')
    expect(link.attributes('aria-label')).toBe('In archive')
    expect(link.get('[data-id="hilos-change-log-tile-archive"]').text()).toBe(
      'Empty',
    )
    expect(link.text()).not.toContain('Database weight:')
    expect(link.text()).not.toContain('Files:')
    expect(
      wrapper.get('[data-id="hilos-change-log-retention-rule"]').text(),
    ).toBe('Keep in the database for 6 months; older batches go to the archive')
    await link.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith('/hilos/change-log/archive')
  })

  it('shows the public figures and Archive link when retention is hidden', async () => {
    const { wrapper, router, scope } = await mountPage({ snapshot: null })
    ingest(scope, {
      data: {
        [CHANGE_LOG_OVERVIEW_SECTION]: {
          ...OVERVIEW,
          archive: ARCHIVE,
          retentionMonths: HIDDEN_VALUE,
        },
      },
    })
    await nextTick()
    expect(
      wrapper.get('[data-id="hilos-change-log-tile-journal"]').text(),
    ).toBe('12')
    expect(
      wrapper.get('[data-id="hilos-change-log-tile-tracked"]').text(),
    ).toBe('2 of 32')
    const link = wrapper.get('a[data-id="hilos-change-log-link-archive"]')
    expect(link.attributes('aria-label')).toBe('In archive')
    expect(link.attributes('href')).toBe('/hilos/change-log/archive')
    expect(link.get('[data-id="hilos-change-log-tile-archive"]').text()).toBe(
      '2 batches',
    )
    const rule = wrapper.get('[data-id="hilos-change-log-retention-rule"]')
    expect(rule.get('[data-id="hilos-hidden"]').text()).toBe('Hidden')
    await link.trigger('click')
    expect(router.navigate).toHaveBeenCalledWith('/hilos/change-log/archive')
  })

  it('updates the archive and rule on the same page scope without moving focus', async () => {
    const { wrapper, router, scope } = await mountPage({ snapshot: null })
    const link = wrapper.get<HTMLAnchorElement>(
      'a[data-id="hilos-change-log-link-archive"]',
    )
    const count = link.get('[data-id="hilos-change-log-tile-archive"]')
    const rule = wrapper.get('[data-id="hilos-change-log-retention-rule"]')
    expect(count.text()).toBe('—')
    expect(rule.text()).toBe('—')
    link.element.focus()
    expect(document.activeElement).toBe(link.element)

    ingest(scope, {
      data: {
        [CHANGE_LOG_OVERVIEW_SECTION]: {
          ...OVERVIEW,
          archive: ARCHIVE,
          retentionMonths: 0,
        },
      },
    })
    await nextTick()
    expect(count.text()).toBe('2 batches')
    expect(rule.text()).toBe('Keep forever')

    ingest(scope, {
      data: {
        [CHANGE_LOG_OVERVIEW_SECTION]: {
          ...OVERVIEW,
          archive: {
            ...ARCHIVE,
            batchCount: 3,
            databaseBytes: 4096,
            fileBytes: null,
            oldestMonth: '2025-08',
          },
          retentionMonths: 24,
        },
      },
    })
    await nextTick()
    expect(count.text()).toBe('3 batches')
    expect(link.text()).toContain('Database weight: 4.0 KB · since August 2025')
    expect(link.text()).toContain('Files: —')
    expect(rule.text()).toBe(
      'Keep in the database for 2 years; older batches go to the archive',
    )
    expect(document.activeElement).toBe(link.element)
    expect(router.currentPath.get()).toBe('/hilos/change-log')
    expect(router.navigate).not.toHaveBeenCalled()
  })
})
