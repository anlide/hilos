import {
  HilosPages,
  createSignal,
  type AuthGate,
  type LazyPageView,
  type PageView,
} from '@hilos/core/base'
import { HilosBackupPage } from '@hilos/vue/admin/backup'
import {
  HilosLogsKeysPage,
  HilosLogsPage,
  HilosLogsRotationsPage,
  HilosLogsSettingsPage,
  HilosLogsViewPage,
  HilosLogsWorkersPage,
} from '@hilos/vue/admin/logs'
import {
  HilosDaemonAgentsPage,
  HilosDaemonCronPage,
  HilosDaemonEnvMismatchPage,
  HilosDaemonEnvOrphansPage,
  HilosDaemonEnvPage,
  HilosDaemonHttpServerPage,
  HilosDaemonNodePage,
  HilosDaemonPage,
  HilosDaemonPlacementPage,
  HilosDaemonWebsocketsPage,
  HilosDaemonWorkersPage,
} from '@hilos/vue/admin/daemon'
import {
  HilosStatusComponentsPage,
  HilosStatusHistoryPage,
  HilosStatusPage,
  HilosStatusSubscribersPage,
  HilosStatusWorksPage,
} from '@hilos/vue/admin/status'
import {
  HilosMaintenanceCirclePage,
  HilosMaintenanceNodesPage,
  HilosMaintenancePage,
  HilosMaintenanceWordsPage,
} from '@hilos/vue/admin/maintenance'
import {
  HilosChangeLogArchivePage,
  HilosChangeLogFeedPage,
  HilosChangeLogNoisyPage,
  HilosChangeLogPage,
  HilosChangeLogTableColumnsPage,
  HilosChangeLogTableHistoryPage,
  HilosChangeLogTablePage,
  HilosChangeLogTablesPage,
  HilosChangeLogTableTriggersPage,
} from '@hilos/vue/admin/change-log'
import { hilosRouterKey } from '@hilos/vue/base'
import { HilosStatusPage as HilosPublicStatusPage } from '@hilos/vue/status'
import { enableAutoUnmount, mount, shallowMount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import { defineComponent, nextTick, type Component, type PropType } from 'vue'

import App from './App.vue'
import { actions, connection } from './bootstrap/connection.js'
import { scopes } from './bootstrap/session.js'
import { router } from './pages/routes.js'

enableAutoUnmount(afterEach)

const authGate: AuthGate = {
  modalOpen: createSignal(false),
  requireAuth() {},
  dismiss() {},
}

const HilosViewStub = defineComponent({
  name: 'HilosViewStub',
  props: {
    pages: {
      type: Object as PropType<Record<string, PageView<Component>>>,
      required: true,
    },
  },
  template: '<div />',
})

function isLazyPageView(
  entry: PageView<Component> | undefined,
): entry is LazyPageView<Component> {
  return (
    typeof entry === 'object' &&
    entry !== null &&
    'kind' in entry &&
    entry.kind === 'lazy-page'
  )
}

function mountAppPages(): Record<string, PageView<Component>> {
  const wrapper = mount(App, {
    props: { authGate },
    global: {
      provide: {
        [hilosRouterKey]: { currentPath: createSignal('/'), navigate() {} },
      },
      stubs: {
        HilosLayout: { template: '<div><slot /></div>' },
        HilosView: HilosViewStub,
      },
    },
  })

  return wrapper.getComponent(HilosViewStub).props('pages')
}

function mountMenu(path: string) {
  const currentPath = createSignal(path)
  const wrapper = mount(App, {
    props: { authGate },
    global: {
      provide: { [hilosRouterKey]: { currentPath, navigate() {} } },
      stubs: {
        HilosLayout: { template: '<nav><slot name="nav" /></nav>' },
      },
    },
  })
  const menu = wrapper.get('nav')
  const links = () => menu.findAll('a')
  const currentLinks = () =>
    menu
      .findAll('a[aria-current]')
      .map((link) => [link.text(), link.attributes('aria-current')])

  return { currentPath, links, currentLinks }
}

const menuLinks = [
  ['Factory', '/factory'],
  ['Demos', '/demos'],
  ['Video', '/video'],
  ['History', '/history'],
  ['Contacts', '/contacts'],
] as const

const logsAdminViews = [
  ['/hilos/logs', HilosPages.LOGS, HilosLogsPage, { connection, scopes }],
  [
    '/hilos/logs/keys',
    HilosPages.LOGS_KEYS,
    HilosLogsKeysPage,
    { connection, scopes },
  ],
  [
    '/hilos/logs/workers',
    HilosPages.LOGS_WORKERS,
    HilosLogsWorkersPage,
    { connection, scopes },
  ],
  [
    '/hilos/logs/rotations/due',
    HilosPages.LOGS_ROTATIONS,
    HilosLogsRotationsPage,
    { connection, scopes, actions },
  ],
  [
    '/hilos/logs/settings',
    HilosPages.LOGS_SETTINGS,
    HilosLogsSettingsPage,
    { connection, actions },
  ],
  [
    '/hilos/logs/view/self/live/daemon',
    HilosPages.LOGS_VIEW,
    HilosLogsViewPage,
    { connection, actions },
  ],
] as const

const daemonAdminViews = [
  [
    '/hilos/daemon',
    HilosPages.DAEMON,
    HilosDaemonPage,
    { connection, scopes },
    undefined,
  ],
  [
    '/hilos/daemon/placement',
    HilosPages.DAEMON_PLACEMENT,
    HilosDaemonPlacementPage,
    { connection, scopes },
    undefined,
  ],
  [
    '/hilos/daemon/node/42',
    HilosPages.DAEMON_NODE,
    HilosDaemonNodePage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/workers',
    HilosPages.DAEMON_WORKERS,
    HilosDaemonWorkersPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/agents',
    HilosPages.DAEMON_AGENTS,
    HilosDaemonAgentsPage,
    { connection, scopes, actions },
    '42',
  ],
  [
    '/hilos/daemon/node/42/cron',
    HilosPages.DAEMON_CRON,
    HilosDaemonCronPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/websockets',
    HilosPages.DAEMON_WEBSOCKETS,
    HilosDaemonWebsocketsPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/http',
    HilosPages.DAEMON_HTTP_SERVER,
    HilosDaemonHttpServerPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/env',
    HilosPages.DAEMON_ENV,
    HilosDaemonEnvPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/node/42/env/orphans',
    HilosPages.DAEMON_ENV_ORPHANS,
    HilosDaemonEnvOrphansPage,
    { connection, scopes },
    '42',
  ],
  [
    '/hilos/daemon/env-mismatch',
    HilosPages.DAEMON_ENV_MISMATCH,
    HilosDaemonEnvMismatchPage,
    { connection, scopes },
    undefined,
  ],
] as const

const statusAdminViews = [
  [
    '/hilos/status',
    HilosPages.STATUS,
    HilosStatusPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/status/components',
    HilosPages.STATUS_COMPONENTS,
    HilosStatusComponentsPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/status/subscribers',
    HilosPages.STATUS_SUBSCRIBERS,
    HilosStatusSubscribersPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/status/works',
    HilosPages.STATUS_WORKS,
    HilosStatusWorksPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/status/history',
    HilosPages.STATUS_HISTORY,
    HilosStatusHistoryPage,
    { scopes, connection, actions },
  ],
] as const

const maintenanceAdminViews = [
  ['/hilos/maintenance', HilosPages.MAINTENANCE, HilosMaintenancePage],
  [
    '/hilos/maintenance/circle',
    HilosPages.MAINTENANCE_CIRCLE,
    HilosMaintenanceCirclePage,
  ],
  [
    '/hilos/maintenance/words',
    HilosPages.MAINTENANCE_WORDS,
    HilosMaintenanceWordsPage,
  ],
  [
    '/hilos/maintenance/nodes',
    HilosPages.MAINTENANCE_NODES,
    HilosMaintenanceNodesPage,
  ],
] as const

const changeLogAdminViews = [
  [
    '/hilos/change-log',
    HilosPages.CHANGE_LOG,
    HilosChangeLogPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/feed',
    HilosPages.CHANGE_LOG_FEED,
    HilosChangeLogFeedPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/noisy',
    HilosPages.CHANGE_LOG_NOISY,
    HilosChangeLogNoisyPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/archive',
    HilosPages.CHANGE_LOG_ARCHIVE,
    HilosChangeLogArchivePage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/tables',
    HilosPages.CHANGE_LOG_TABLES,
    HilosChangeLogTablesPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/table/hilos_contact',
    HilosPages.CHANGE_LOG_TABLE,
    HilosChangeLogTablePage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/table/hilos_contact/columns',
    HilosPages.CHANGE_LOG_TABLE_COLUMNS,
    HilosChangeLogTableColumnsPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/table/hilos_contact/triggers',
    HilosPages.CHANGE_LOG_TABLE_TRIGGERS,
    HilosChangeLogTableTriggersPage,
    { scopes, connection, actions },
  ],
  [
    '/hilos/change-log/table/hilos_contact/history/42',
    HilosPages.CHANGE_LOG_TABLE_HISTORY,
    HilosChangeLogTableHistoryPage,
    { scopes, connection, actions },
  ],
] as const

describe('App header menu', () => {
  it('links to the five site pages in order', () => {
    const { links } = mountMenu('/')

    expect(
      links().map((link) => [link.text(), link.attributes('href')]),
    ).toEqual(menuLinks)
  })

  it.each(menuLinks)('marks %s as the current page on %s', (label, path) => {
    expect(mountMenu(path).currentLinks()).toEqual([[label, 'page']])
  })

  it.each(['/factory/pipeline', '/factory/checks', '/factory/dark'])(
    'marks Factory as the current section on %s',
    (path) => {
      expect(mountMenu(path).currentLinks()).toEqual([['Factory', 'location']])
    },
  )

  it.each(['/', '/about'])('has no current menu link on %s', (path) => {
    expect(mountMenu(path).currentLinks()).toEqual([])
  })

  it('updates the current mark as the mounted menu follows the route', async () => {
    const { currentPath, currentLinks } = mountMenu('/factory/pipeline')
    expect(currentLinks()).toEqual([['Factory', 'location']])

    currentPath.set('/factory')
    await nextTick()
    expect(currentLinks()).toEqual([['Factory', 'page']])

    currentPath.set('/demos')
    await nextTick()
    expect(currentLinks()).toEqual([['Demos', 'page']])

    currentPath.set('/')
    await nextTick()
    expect(currentLinks()).toEqual([])
  })
})

describe('App Logs admin views', () => {
  it.each(logsAdminViews)(
    'lazily mounts %s (%s) with its SDK page component and site context',
    async (path, pageKey, expectedComponent, expectedContext) => {
      const match = router.match(path)
      expect(match.page).toBe(pageKey)
      expect(match.admin).toBe(true)

      const pages = mountAppPages()
      const entry = pages[pageKey]
      expect(isLazyPageView(entry)).toBe(true)
      if (!isLazyPageView(entry)) {
        return
      }

      const loaded = await entry.load()
      const pageWrapper = shallowMount(loaded)
      const sdkPage = pageWrapper.getComponent(expectedComponent)
      const context: Record<string, unknown> = { ...sdkPage.props('context') }

      expect(Object.keys(context).sort()).toEqual(
        Object.keys(expectedContext).sort(),
      )
      for (const [key, dependency] of Object.entries(expectedContext)) {
        expect(context[key]).toBe(dependency)
      }
    },
  )
})

describe('App Daemon admin views', () => {
  it.each(daemonAdminViews)(
    'lazily mounts %s (%s) with its SDK page component and site context',
    async (path, pageKey, expectedComponent, expectedContext, nodeId) => {
      const match = router.match(path)
      expect(match.page).toBe(pageKey)
      expect(match.admin).toBe(true)
      if (nodeId) {
        expect(match.params.nodeId).toBe(nodeId)
      }

      const pages = mountAppPages()
      const entry = pages[pageKey]
      expect(isLazyPageView(entry)).toBe(true)
      if (!isLazyPageView(entry)) {
        return
      }

      const loaded = await entry.load()
      const pageWrapper = shallowMount(loaded)
      const sdkPage = pageWrapper.getComponent(expectedComponent)
      const context: Record<string, unknown> = { ...sdkPage.props('context') }

      expect(Object.keys(context).sort()).toEqual(
        Object.keys(expectedContext).sort(),
      )
      for (const [key, dependency] of Object.entries(expectedContext)) {
        expect(context[key]).toBe(dependency)
      }
    },
  )
})

describe('App Status admin views', () => {
  it.each(statusAdminViews)(
    'lazily mounts %s (%s) with its SDK page component and site context',
    async (path, pageKey, expectedComponent, expectedContext) => {
      const match = router.match(path)
      expect(match.page).toBe(pageKey)
      expect(match.admin).toBe(true)

      const pages = mountAppPages()
      const entry = pages[pageKey]
      expect(isLazyPageView(entry)).toBe(true)
      if (!isLazyPageView(entry)) {
        return
      }

      const loaded = await entry.load()
      const pageWrapper = shallowMount(loaded)
      const sdkPage = pageWrapper.getComponent(expectedComponent)
      const context: Record<string, unknown> = { ...sdkPage.props('context') }

      expect(Object.keys(context).sort()).toEqual(
        Object.keys(expectedContext).sort(),
      )
      for (const [key, dependency] of Object.entries(expectedContext)) {
        expect(context[key]).toBe(dependency)
      }
    },
  )
})

describe('App Maintenance admin views', () => {
  it.each(maintenanceAdminViews)(
    'lazily mounts %s (%s) with its SDK page component and site context',
    async (path, pageKey, expectedComponent) => {
      const match = router.match(path)
      expect(match.page).toBe(pageKey)
      expect(match.admin).toBe(true)
      expect(router.path(pageKey)).toBe(path)

      const pages = mountAppPages()
      const entry = pages[pageKey]
      expect(isLazyPageView(entry)).toBe(true)
      if (!isLazyPageView(entry)) {
        return
      }

      const loaded = await entry.load()
      const pageWrapper = shallowMount(loaded)
      const sdkPage = pageWrapper.getComponent(expectedComponent)
      const context = sdkPage.props('context')

      expect(Object.keys(context).sort()).toEqual([
        'actions',
        'connection',
        'scopes',
      ])
      expect(context.actions).toBe(actions)
      expect(context.connection).toBe(connection)
      expect(context.scopes).toBe(scopes)
    },
  )
})

describe('App public Status view', () => {
  it('lazily mounts /status with the SDK reader and the site connection', async () => {
    const match = router.match('/status')
    expect(match.page).toBe(HilosPages.PUBLIC_STATUS)
    expect(match.admin).toBe(false)

    const pages = mountAppPages()
    const entry = pages[HilosPages.PUBLIC_STATUS]
    expect(isLazyPageView(entry)).toBe(true)
    if (!isLazyPageView(entry)) {
      return
    }

    const loaded = await entry.load()
    const pageWrapper = shallowMount(loaded)
    const sdkPage = pageWrapper.getComponent(HilosPublicStatusPage)

    expect(sdkPage.props('connection')).toBe(connection)
    expect(sdkPage.props('actions')).toBe(actions)
  })
})

describe('App Change Log admin views', () => {
  it.each(changeLogAdminViews)(
    'lazily mounts %s (%s) with its SDK page component and site context',
    async (path, pageKey, expectedComponent, expectedContext) => {
      const match = router.match(path)
      expect(match.page).toBe(pageKey)
      expect(match.admin).toBe(true)

      const pages = mountAppPages()
      const entry = pages[pageKey]
      expect(isLazyPageView(entry)).toBe(true)
      if (!isLazyPageView(entry)) {
        return
      }

      const loaded = await entry.load()
      const pageWrapper = shallowMount(loaded)
      const sdkPage = pageWrapper.getComponent(expectedComponent)
      const context: Record<string, unknown> = { ...sdkPage.props('context') }

      expect(Object.keys(context).sort()).toEqual(
        Object.keys(expectedContext).sort(),
      )
      for (const [key, dependency] of Object.entries(expectedContext)) {
        expect(context[key]).toBe(dependency)
      }
    },
  )
})

describe('App Backups admin view', () => {
  it('lazily mounts /hilos/backup with the SDK page and site context', async () => {
    const match = router.match('/hilos/backup')
    expect(match.page).toBe(HilosPages.BACKUP)
    expect(match.admin).toBe(true)

    const pages = mountAppPages()
    const entry = pages[HilosPages.BACKUP]
    expect(isLazyPageView(entry)).toBe(true)
    if (!isLazyPageView(entry)) {
      return
    }

    const loaded = await entry.load()
    const pageWrapper = shallowMount(loaded)
    const sdkPage = pageWrapper.getComponent(HilosBackupPage)
    const context = sdkPage.props('context')

    expect(Object.keys(context).sort()).toEqual([
      'actions',
      'connection',
      'scopes',
    ])
    expect(context.actions).toBe(actions)
    expect(context.connection).toBe(connection)
    expect(context.scopes).toBe(scopes)
  })
})
