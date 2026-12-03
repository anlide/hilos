import { mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ActionLifecycle,
  HIDDEN_VALUE,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  hilosToasts,
  ingest,
  type HilosConnection,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
  type ProjectSignal,
} from '@hilos/core/base'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  type HilosChangeLogOverview,
  type HilosChangeLogReceiptContext,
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

const PREVIEW: HilosChangeLogOverview['retentionPreview'] = [
  { months: 3, batches: 4, newestMonth: '2026-08' },
  { months: 6, batches: 1, newestMonth: '2026-05' },
  { months: 12, batches: 0, newestMonth: null },
  { months: 24, batches: 0, newestMonth: null },
  { months: 60, batches: 0, newestMonth: null },
]

const mounted: ReturnType<typeof mount>[] = []
const releases: (() => void)[] = []
afterEach(() => {
  for (const wrapper of mounted.splice(0)) wrapper.unmount()
  for (const release of releases.splice(0)) release()
  document.body.classList.remove('modal-open')
  hilosToasts.clear()
})

/**
 * An action lifecycle that records every action sent and answers the last one
 * on demand.
 */
function recordedActions() {
  const sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }> = []
  const replyListeners = new Map<
    string,
    Set<(signal: Record<string, unknown>) => void>
  >()
  const actions = new ActionLifecycle({
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })
      return true
    },
    on: (
      event: string,
      listener: (signal: Record<string, unknown>) => void,
    ) => {
      const listeners = replyListeners.get(event) ?? new Set()
      listeners.add(listener)
      replyListeners.set(event, listeners)
      return () => listeners.delete(listener)
    },
  } as unknown as ConstructorParameters<typeof ActionLifecycle>[0])

  return {
    actions,
    sent,
    answer(outcome: 'success' | 'fail', message: string): void {
      const last = sent[sent.length - 1]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: last?.requestId,
          ...(outcome === 'success' ? { message } : { reason: message }),
        })
      }
    },
  }
}

/** Put a guest on a node in the admin view mode behind the page's scopes. */
function viewAsGuest(scopes: ScopeManager): void {
  const listeners: ((signal: ProjectSignal) => void)[] = []
  const connection = {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.push(listener as (signal: ProjectSignal) => void)
      }
      return () => {}
    },
  } as unknown as HilosConnection
  bindSessionScope(connection, scopes)
  releases.push(bindAdminAccess(scopes))
  const signal = {
    kind: 'project',
    type: 'handshake_response',
    data: {
      entities: { currentUser: null },
      data: { adminViewMode: true },
    },
    envelope: {},
  } as unknown as ProjectSignal
  for (const listener of listeners) listener(signal)
}

function el<T extends HTMLElement = HTMLElement>(id: string): T | null {
  return document.querySelector<T>(`[data-id="${id}"]`)
}

function option(months: number): HTMLInputElement | null {
  return el<HTMLInputElement>(`hilos-change-log-retention-option-${months}`)
}

function saveButton(): HTMLButtonElement {
  const button = el<HTMLButtonElement>('hilos-change-log-retention-save')
  if (button === null) throw new Error('The retention Save button is missing.')
  return button
}

async function settled(): Promise<void> {
  for (let tick = 0; tick < 4; tick++) await nextTick()
}

async function mountPage({
  unresolved,
  unserved,
  projectRoot = '/hilos',
  snapshot = OVERVIEW,
  viewer = false,
}: {
  unresolved?: string
  unserved?: string
  projectRoot?: string
  snapshot?: HilosChangeLogOverview | null
  viewer?: boolean
} = {}) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG)
  if (viewer) viewAsGuest(scopes)
  if (snapshot !== null) {
    ingest(scope, { data: { [CHANGE_LOG_OVERVIEW_SECTION]: snapshot } })
  }
  const connection = {
    registerTableWindow: vi.fn(),
    sendTableViewport: vi.fn(),
    sendAction: vi.fn(),
  }
  const recorded = recordedActions()
  const context: HilosChangeLogReceiptContext = {
    connection:
      connection as unknown as HilosChangeLogReceiptContext['connection'],
    scopes,
    actions: recorded.actions,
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
  return {
    wrapper,
    connection,
    router,
    scope,
    sent: recorded.sent,
    answer: recorded.answer,
  }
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

describe('HilosChangeLogPage retention window', () => {
  const RETAINED: HilosChangeLogOverview = {
    ...OVERVIEW,
    retentionMonths: 6,
    retentionPreview: PREVIEW,
  }

  it('opens on the term in force from Change and closes an unchanged term on Enter without a write', async () => {
    const { sent } = await mountPage({ snapshot: RETAINED })
    const edit = el<HTMLButtonElement>('hilos-change-log-retention-edit')
    expect(edit?.textContent?.trim()).toBe('Change')
    expect(edit?.getAttribute('aria-describedby')).toBe(
      'hilos-change-log-retention-rule',
    )
    edit?.click()
    await settled()

    const modal = el('modal')
    expect(modal?.textContent).toContain(
      'How long to keep the journal in the database',
    )
    expect(modal?.textContent).toContain(
      'Journal entries older than this term leave the database for the archive at night',
    )
    expect(el('hilos-change-log-retention-current')?.textContent?.trim()).toBe(
      'Currently: 6 months',
    )
    expect(
      [0, 3, 6, 12, 24, 60].map((months) => option(months)?.checked),
    ).toEqual([false, false, true, false, false, false])
    expect(option(6)?.closest('fieldset')).not.toBeNull()

    // Nothing changed: Save stays unavailable, and Enter closes without a write.
    expect(saveButton().disabled).toBe(true)
    el('modal')
      ?.querySelector('form')
      ?.dispatchEvent(new Event('submit', { cancelable: true }))
    await settled()
    expect(sent).toEqual([])
    expect(el('modal')).toBeNull()
  })

  it('changes the strip with the chosen term from the preview', async () => {
    await mountPage({ snapshot: RETAINED })
    el<HTMLButtonElement>('hilos-change-log-retention-edit')?.click()
    await settled()

    const notice = () => el('hilos-change-log-retention-notice')
    expect(notice()?.textContent?.trim()).toBe(
      'Tonight 1 batch will leave for the archive: May 2026. It will not be in the feed or table history until you bring it back.',
    )
    expect(notice()?.querySelector('i')?.getAttribute('aria-hidden')).toBe(
      'true',
    )
    expect(notice()?.closest('[role="status"]')).not.toBeNull()

    option(3)?.click()
    await settled()
    expect(notice()?.textContent?.trim()).toBe(
      'Tonight 4 batches will leave for the archive: August 2026 and older. They will not be in the feed or table history until you bring the one you need back.',
    )

    option(12)?.click()
    await settled()
    expect(notice()?.textContent?.trim()).toBe(
      'Nothing leaves for the archive tonight: no month is older than this term.',
    )

    option(0)?.click()
    await settled()
    expect(notice()?.textContent?.trim()).toBe(
      'Back to forever, the batches in the archive stay there: they do not return on their own, and you bring back the one you need from its row.',
    )
  })

  it('sends the chosen term and closes on success', async () => {
    const { sent, answer } = await mountPage({ snapshot: RETAINED })
    el<HTMLButtonElement>('hilos-change-log-retention-edit')?.click()
    await settled()
    option(24)?.click()
    await settled()

    saveButton().click()
    await settled()
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      {
        action: 'hilos_change_log_retention_set',
        payload: { retentionMonths: 24 },
      },
    ])
    expect(el('modal')).not.toBeNull()

    answer('success', 'Rule saved — the transfer runs tonight.')
    await settled()
    expect(el('modal')).toBeNull()
  })

  it('keeps a refused term in the window with the refusal', async () => {
    const { sent, answer } = await mountPage({ snapshot: RETAINED })
    el<HTMLButtonElement>('hilos-change-log-retention-edit')?.click()
    await settled()
    option(3)?.click()
    await settled()

    saveButton().click()
    await settled()
    answer('fail', 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months')
    await settled()

    expect(sent).toHaveLength(1)
    expect(el('modal')).not.toBeNull()
    expect(el('modal')?.textContent).toContain(
      'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months',
    )
    expect(option(3)?.checked).toBe(true)
    expect(saveButton().disabled).toBe(false)
  })

  it('leaves Change live for a viewer and disables Save under the view-mode strip', async () => {
    const { sent } = await mountPage({
      viewer: true,
      snapshot: { ...RETAINED, retentionMonths: HIDDEN_VALUE },
    })
    const edit = el<HTMLButtonElement>('hilos-change-log-retention-edit')
    expect(edit?.disabled).toBe(false)
    edit?.click()
    await settled()

    expect(el('modal')).not.toBeNull()
    expect(option(6)).toBeNull()
    expect(
      el('modal')?.querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    saveButton().click()
    await settled()
    expect(sent).toEqual([])
  })
})
