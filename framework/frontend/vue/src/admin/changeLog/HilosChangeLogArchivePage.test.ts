import { mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CHANGE_LOG_ARCHIVE_RETURNED_FILTER,
  CHANGE_LOG_BATCH_MONTH_FIELD,
  type HilosChangeLogContext,
} from '@hilos/core/admin/change-log'
import {
  HilosPages,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createAppPageRouter,
  createSignal,
  hilosAdminAccess,
  resolveHilosPath,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'

import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosChangeLogArchivePage from './HilosChangeLogArchivePage.vue'

const PAGE = HilosPages.CHANGE_LOG_ARCHIVE
const TABLE = 'hilosChangeLogBatches'
const BATCH = {
  month: '2025-09',
  state: 'transferring',
  entries: 1_234_000,
  databaseBytes: 1536,
  fileBytes: null,
  protectedFromNight: false,
  canReturn: false,
  canSendBack: false,
}
const ROW = { rowKey: BATCH.month, slots: { batch: BATCH } }
const ROW_SELECTOR = `table [data-id="hilos-table-row-${ROW.rowKey}"]`

type Listener = (signal: {
  type?: string
  data: Record<string, unknown>
}) => void

const releases: (() => void)[] = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
})

function router(): HilosRouter {
  const path = resolveHilosPath(PAGE)
  const routes = createAppPageRouter({})
  return {
    currentRoute: createSignal<PageRouteMatch>(routes.match(path)),
    currentPath: createSignal(path),
    currentTitle: createSignal('Archive'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal<HilosPageIdentity | undefined>({
      label: 'Archive',
      lead: 'Months of the journal moved out of its database, and brought back.',
      breadcrumb: [
        { page: HilosPages.DASHBOARD, label: 'Hilos' },
        { page: HilosPages.CHANGE_LOG, label: 'Change Log' },
      ],
      children: [],
      pageHeadOwner: {
        page: HilosPages.CHANGE_LOG,
        label: 'Change Log',
        lead: 'Who changed what in the tracked tables, and through which action.',
        icon: 'bi-clock-history',
      },
      pageTabs: [
        { page: HilosPages.CHANGE_LOG, label: 'Overview' },
        { page: PAGE, label: 'Archive' },
      ],
    }),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) => routes.path(page, params),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

async function mountPage({ rows = [ROW], viewer = false } = {}) {
  const scopes = new ScopeManager()
  scopes.openPage(PAGE)
  const listeners = new Map<string, Set<Listener>>()
  const connection = {
    registerTableWindow: vi.fn(),
    unregisterTableWindow: vi.fn(),
    sendTableViewport: vi.fn(() => true),
    sendTableRendered: vi.fn(() => true),
    on(event: string, listener: Listener) {
      const set = listeners.get(event) ?? new Set<Listener>()
      listeners.set(event, set)
      set.add(listener)
      return () => set.delete(listener)
    },
  }
  function emit(event: string, signal: Parameters<Listener>[0]): void {
    for (const listener of listeners.get(event) ?? []) listener(signal)
  }
  const context = markRaw<HilosChangeLogContext>({
    connection: connection as unknown as HilosChangeLogContext['connection'],
    scopes,
  })
  bindSessionScope(context.connection, scopes)
  const releaseAdminAccess = bindAdminAccess(scopes)
  emit('projectSignal', {
    type: SIGNAL_HANDSHAKE_RESPONSE,
    data: {
      entities: { currentUser: { id: 1, name: 'Kim', admin: !viewer } },
      data: { adminViewMode: viewer },
    },
  })
  const wrapper = mount(HilosChangeLogArchivePage, {
    props: { context },
    global: { provide: { [hilosRouterKey as symbol]: router() } },
  })
  releases.push(() => wrapper.unmount(), releaseAdminAccess)
  emit('projectSignal', {
    type: SIGNAL_TYPE_PAGE_RESPONSE,
    data: {
      page: PAGE,
      payload: {
        windows: {
          [TABLE]: {
            filter: {},
            rows,
            totalCount: rows.length,
            totalExact: true,
            firstAnchor: null,
            lastAnchor: null,
            offset: 0,
            limit: 25,
            sort: [{ field: CHANGE_LOG_BATCH_MONTH_FIELD, direction: 'desc' }],
          },
        },
      },
    },
  })
  await nextTick()
  return { wrapper, connection, emit }
}

describe('HilosChangeLogArchivePage', () => {
  it.each([false, true])(
    'shows the same read-only window with viewer mode %s',
    async (viewer) => {
      const { wrapper, connection } = await mountPage({ viewer })
      expect(hilosAdminAccess.get()).toBe(viewer ? 'view' : 'full')
      const heading = wrapper.get('h1')
      const table = wrapper.get('table')
      expect(wrapper.findAll('h1')).toHaveLength(1)
      expect(heading.text()).toBe('Change Log')
      expect(table.attributes('aria-labelledby')).toBe(heading.attributes('id'))
      const headers = table.findAll('thead th')
      expect(headers[0]?.attributes('aria-sort')).toBe('descending')
      expect(headers.slice(0, 5).map((header) => header.text())).toEqual([
        'Month',
        'Records',
        'Weight',
        'File size',
        'Where',
      ])
      const row = table.get(`[data-id="hilos-table-row-${ROW.rowKey}"]`)
      expect(
        row
          .findAll('td')
          .slice(0, 5)
          .map((cell) => cell.text()),
      ).toEqual([
        'September 2025',
        '1.2M',
        '1.5 KB',
        '—',
        'Moving to the archive',
      ])
      expect(row.get('i').attributes('aria-hidden')).toBe('true')
      expect(row.find('button, a, input').exists()).toBe(false)
      expect(wrapper.find('[data-id="hilos-table-main-action"]').exists()).toBe(
        false,
      )
      expect(wrapper.text()).not.toContain('Archive is empty')
      expect(connection.sendTableViewport).not.toHaveBeenCalled()
    },
  )

  it('updates the state and file size from a live row mutation', async () => {
    const { wrapper, connection, emit } = await mountPage()
    emit('tableViewportDelta', {
      data: {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_updated',
        rowKey: ROW.rowKey,
        row: {
          ...ROW,
          slots: {
            batch: {
              ...BATCH,
              state: 'archived',
              fileBytes: 512,
              canReturn: true,
            },
          },
        },
      },
    })
    await nextTick()

    const cells = wrapper.get(ROW_SELECTOR).findAll('td')
    expect(cells[3]?.text()).toBe('512 B')
    expect(cells[4]?.text()).toBe('In the archive')
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
  })

  it('shows the archive empty message for an unfiltered window with no batches', async () => {
    const { wrapper } = await mountPage({ rows: [] })
    expect(wrapper.text()).toContain('Archive is empty')
    expect(wrapper.text()).toContain(
      'A month moved out of the database appears here as one batch.',
    )
    expect(wrapper.find(ROW_SELECTOR).exists()).toBe(false)
  })

  it('sends the returned filter while checked and clears its key when unchecked', async () => {
    const { wrapper, connection } = await mountPage()
    const filter = wrapper.get<HTMLInputElement>(
      `[data-id="hilos-table-filter-${CHANGE_LOG_ARCHIVE_RETURNED_FILTER}"]`,
    )
    expect(wrapper.get(`label[for="${filter.attributes('id')}"]`).text()).toBe(
      'Only returned',
    )
    expect(filter.element.checked).toBe(false)
    await filter.setValue(true)
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: { returned: true } }),
    )
    await filter.setValue(false)
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: {} }),
    )
  })
})
