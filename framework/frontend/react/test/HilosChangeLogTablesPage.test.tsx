import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, render } from '@testing-library/react'
import {
  CHANGE_LOG_COLUMN_MODES,
  CHANGE_LOG_NOISY_COLUMNS_SECTION,
  CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE,
  CHANGE_LOG_TABLES_UNTRACKED_NOTE,
} from '@hilos/core/admin/change-log'
import {
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  hilosAdminAccess,
} from '@hilos/core/base'
import type { HilosChangeLogContext } from '@hilos/core/admin/change-log'
import type {
  HilosPageIdentity,
  HilosRouter,
  PageRouteMatch,
} from '@hilos/core/base'

import { HilosChangeLogTablesPage } from '../src/admin/changeLog/HilosChangeLogTablesPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

const TABLE = 'hilosChangeLogTables'
const SECTION_IDENTITY: HilosPageIdentity = {
  label: 'Tracked tables',
  lead: 'Who changed what in the tracked tables, and through which action.',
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
    { page: HilosPages.CHANGE_LOG_FEED, label: 'Feed' },
    { page: HilosPages.CHANGE_LOG_TABLES, label: 'Tracked tables' },
    { page: HilosPages.CHANGE_LOG_NOISY, label: 'Noisy columns' },
  ],
}
const NOISY = [
  {
    table: 'project_record',
    column: 'heartbeat',
    reason: 'Updated automatically <em>without a decision</em>',
  },
  {
    table: 'project_record',
    column: 'seen_at',
    reason: 'Moves with every read',
  },
]
const ROWS = [
  {
    rowKey: 'project_record',
    slots: {
      table: {
        name: 'project_record',
        owner: 'project',
        journaled: true,
        columns: {
          value: 4,
          personal: 2,
          binary: 3,
          secret: 1,
          noise: 2,
          trig: 1,
          key: 77,
        },
        changesLast24h: 0,
        lastChangeAt: null,
        customTriggersOn: 2,
        customTriggersInto: 1,
      },
    },
  },
  {
    rowKey: 'bot',
    slots: {
      table: {
        name: 'bot',
        owner: 'project',
        journaled: true,
        columns: {
          value: 2,
          personal: 1,
          binary: 0,
          secret: 0,
          noise: 1,
          trig: 1,
          key: 1,
        },
        changesLast24h: 3,
        lastChangeAt: null,
        customTriggersOn: 0,
        customTriggersInto: 1,
      },
    },
  },
  {
    rowKey: 'event_message',
    slots: {
      table: {
        name: 'event_message',
        owner: 'project',
        journaled: false,
        columns: null,
        changesLast24h: null,
        lastChangeAt: null,
        customTriggersOn: 1,
        customTriggersInto: 0,
      },
    },
  },
  {
    rowKey: 'hilos_session',
    slots: {
      table: {
        name: 'hilos_session',
        owner: 'framework',
        journaled: false,
        columns: null,
        changesLast24h: null,
        lastChangeAt: null,
        customTriggersOn: 0,
        customTriggersInto: 0,
      },
    },
  },
]

type Listener = (signal: {
  type?: string
  data: Record<string, unknown>
}) => void

function harness(noisy: unknown = NOISY) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG_TABLES)
  scope.data.set(CHANGE_LOG_NOISY_COLUMNS_SECTION, noisy)
  const listeners = new Map<string, Set<Listener>>()
  const connection = {
    registerTableWindow: vi.fn(),
    unregisterTableWindow: vi.fn(),
    tableWindowDescriptors: () => ({}),
    sendTableViewport: vi.fn(() => true),
    sendTableRendered: vi.fn(() => true),
    on(event: string, listener: Listener): () => void {
      const set = listeners.get(event) ?? new Set<Listener>()
      listeners.set(event, set)
      set.add(listener)
      return () => {
        set.delete(listener)
      }
    },
  }
  const context: HilosChangeLogContext = {
    connection: connection as unknown as HilosChangeLogContext['connection'],
    scopes,
  }
  function pushWindow(rows = ROWS) {
    for (const listener of listeners.get('projectSignal') ?? []) {
      listener({
        type: 'page_response',
        data: {
          page: HilosPages.CHANGE_LOG_TABLES,
          payload: {
            windows: {
              [TABLE]: {
                filter: {},
                rows,
                totalCount: rows.length,
                totalExact: true,
                hasRowsBefore: false,
                hasRowsAfter: false,
                firstAnchor: null,
                lastAnchor: null,
                offset: 0,
                limit: 25,
                sort: [{ field: 'name', direction: 'asc' }],
              },
            },
          },
        },
      })
    }
  }
  return { context, scope, connection, listeners, pushWindow }
}

function router(detailBuilt: boolean): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.CHANGE_LOG_TABLES,
      params: {},
      admin: true,
    }),
    currentPath: createSignal('/hilos/change-log/tables'),
    currentTitle: createSignal('Tracked tables'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal<HilosPageIdentity | undefined>(SECTION_IDENTITY),
    dashboardSections: createSignal(undefined),
    resolvePath: vi.fn((page, params) => {
      if (page === HilosPages.DASHBOARD) return '/hilos'
      if (page === HilosPages.CHANGE_LOG) return '/hilos/change-log'
      if (page === HilosPages.CHANGE_LOG_FEED) {
        return '/hilos/change-log/feed'
      }
      if (page === HilosPages.CHANGE_LOG_TABLES) {
        return '/hilos/change-log/tables'
      }
      if (page === HilosPages.CHANGE_LOG_NOISY) {
        return '/hilos/change-log/noisy'
      }
      return detailBuilt && page === HilosPages.CHANGE_LOG_TABLE
        ? `/hilos/change-log/table/${params.tableId}`
        : undefined
    }),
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

const releases: (() => void)[] = []

/**
 * Mount the page inside a navigator and answer its tables window.
 *
 * @param h The harness whose context the page is mounted with.
 * @param detailBuilt Whether the Tracked table page has an address.
 */
function mountPage(h = harness(), detailBuilt = false) {
  const r = router(detailBuilt)
  const result = render(
    <HilosRouterContext.Provider value={r}>
      <HilosChangeLogTablesPage context={h.context} />
    </HilosRouterContext.Provider>,
  )
  act(() => h.pushWindow())
  return { container: result.container, unmount: result.unmount, r }
}

function get(root: ParentNode, selector: string): HTMLElement {
  const found = root.querySelector(selector)
  expect(found).not.toBeNull()
  return found as HTMLElement
}

function cells(row: HTMLElement): string[] {
  return Array.from(row.querySelectorAll('td'), (td) =>
    (td.textContent ?? '').trim(),
  )
}

describe('HilosChangeLogTablesPage', () => {
  afterEach(() => {
    cleanup()
    for (const release of releases.splice(0)) release()
  })

  it.each(['full', 'view'] as const)(
    'draws the same schema metadata under %s access',
    (access) => {
      const h = harness()
      bindSessionScope(h.context.connection, h.context.scopes)
      releases.push(bindAdminAccess(h.context.scopes))
      for (const listener of h.listeners.get('projectSignal') ?? []) {
        listener({
          type: 'handshake_response',
          data: {
            entities: {
              currentUser: { id: 9, name: 'Ada', admin: access === 'full' },
            },
            data: { adminViewMode: true },
          },
        })
      }
      expect(hilosAdminAccess.get()).toBe(access)
      const { container } = mountPage(h)
      const headings = container.querySelectorAll('h1')
      expect(headings).toHaveLength(1)
      expect(headings[0]?.textContent?.trim()).toBe('Change Log')
      const tabs = get(container, '[data-id="hilos-page-tabs"]')
      expect(tabs.getAttribute('aria-label')).toBe('Change Log pages')
      expect(tabs.querySelectorAll('[aria-current="page"]')).toHaveLength(1)
      expect(
        tabs
          .querySelector(
            `[data-id="hilos-page-tab-${HilosPages.CHANGE_LOG_TABLES}"]`,
          )
          ?.getAttribute('aria-current'),
      ).toBe('page')
      expect(get(container, 'table').getAttribute('aria-labelledby')).toBe(
        headings[0]?.getAttribute('id'),
      )
      const tracked = get(
        container,
        'table [data-id="hilos-table-row-project_record"]',
      )
      expect(get(tracked, 'code').textContent?.trim()).toBe('project_record')
      expect(tracked.textContent).toContain('Project')
      expect(tracked.textContent).toContain(
        'with value 5 · as fact 5 · noisy 2 · secret 1',
      )
      expect(tracked.textContent).not.toContain('77')
      expect(cells(tracked)[3]).toBe('on 2 · into 1')
      expect(cells(tracked)[4]).toBe('0')
      expect(cells(tracked)[5]).toBe('—')
      expect(
        cells(get(container, 'table [data-id="hilos-table-row-bot"]'))[3],
      ).toBe('into 1')
      expect(
        cells(
          get(container, 'table [data-id="hilos-table-row-event_message"]'),
        )[3],
      ).toBe('on 1')
      const untracked = get(
        container,
        'table [data-id="hilos-table-row-hilos_session"]',
      )
      expect(untracked.textContent).toContain(CHANGE_LOG_TABLES_UNTRACKED_NOTE)
      expect(untracked.textContent).toContain('Framework')
      expect(cells(untracked).slice(2, 6)).toEqual(['—', '—', '—', '—'])
      expect(
        get(container, '[data-id="hilos-table-card-hilos_session"]')
          .textContent,
      ).toContain(CHANGE_LOG_TABLES_UNTRACKED_NOTE)
      expect(container.textContent).toContain(
        CHANGE_LOG_TABLES_CUSTOM_TRIGGERS_NOTE,
      )
      const modes = get(container, '[data-id="hilos-change-log-column-modes"]')
      expect(get(modes, 'h2').textContent?.trim()).toBe(
        'How a column enters the journal',
      )
      expect(modes.textContent).toContain('Written by a custom trigger')
      for (const mode of CHANGE_LOG_COLUMN_MODES) {
        expect(modes.textContent).toContain(mode.label)
        expect(modes.textContent).toContain(mode.description)
      }
      expect(
        Array.from(modes.querySelectorAll('i')).every(
          (icon) => icon.getAttribute('aria-hidden') === 'true',
        ),
      ).toBe(true)
      expect(h.connection.sendTableViewport).not.toHaveBeenCalled()
      expect(h.connection.sendTableRendered).toHaveBeenCalled()
      act(() => h.pushWindow([]))
    },
  )

  it.each([false, true])(
    'offers Open for labeled tables and an untracked trigger source when detail is built: %s',
    (built) => {
      const { container, r } = mountPage(harness(), built)
      expect(
        container.querySelector(
          '[data-id="hilos-change-log-open-table-hilos_session"]',
        ),
      ).toBeNull()
      for (const name of ['project_record', 'bot', 'event_message']) {
        const links = container.querySelectorAll<HTMLAnchorElement>(
          `[data-id="hilos-change-log-open-table-${name}"]`,
        )
        expect(links).toHaveLength(built ? 2 : 0)
        if (built) {
          const path = `/hilos/change-log/table/${name}`
          expect(links[0]!.textContent).toBe('Open')
          expect(links[0]!.getAttribute('aria-label')).toBe(`Open ${name}`)
          expect(links[0]!.getAttribute('href')).toBe(path)
          expect(r.resolvePath).toHaveBeenCalledWith(
            HilosPages.CHANGE_LOG_TABLE,
            { tableId: name },
          )
          act(() => links[0]!.click())
          expect(r.navigate).toHaveBeenLastCalledWith(path)
        }
      }
    },
  )

  it('unregisters the table and releases every connection binding on unmount', () => {
    const h = harness()
    const { unmount } = mountPage(h)
    expect(h.connection.registerTableWindow).toHaveBeenCalledWith(
      TABLE,
      expect.anything(),
    )
    expect([...h.listeners.values()].some((set) => set.size > 0)).toBe(true)
    unmount()
    expect(h.connection.unregisterTableWindow).toHaveBeenCalledWith(
      TABLE,
      h.connection.registerTableWindow.mock.calls[0]?.[1],
    )
    expect([...h.listeners.values()].every((set) => set.size === 0)).toBe(true)
  })
})
