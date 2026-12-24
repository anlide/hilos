import { openNodePage } from '../../../test/helpers/hilosDaemonNode.js'
import { mount } from '@vue/test-utils'
import * as core from '@hilos/core/base'
import {
  DAEMON_CRON_IDLE_NOT_LEADER,
  DAEMON_CRON_NAME_FIELD,
  DAEMON_CRON_NEXT_RUN_FIELD,
  DAEMON_CRON_REPORTED_DATA,
  DAEMON_NODE_DATA,
  type HilosDaemonCronRow,
  type HilosDaemonNodeHeading,
} from '@hilos/core/admin/daemon'
import {
  HilosPages,
  ScopeManager,
  bindTimeZoneState,
  bindAdminAccess,
  hilosAdminAccess,
  ingest,
  hilosReaderDisplay,
  hilosTimeZone,
  type ReadonlySignal,
  type TableViewportController,
  pageIdentity,
  createSignal,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import { createTableWindowServer } from '@hilos/core/testing'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markRaw, nextTick } from 'vue'

import HilosDaemonCronPage from './HilosDaemonCronPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { readerMomentText } from '../../../../test-support/readerMomentText.js'

const TABLE = 'hilosDaemonCron'
const NOTICE_ROOM =
  '.position-relative > .alert-warning.invisible[aria-hidden="true"]'

function router(diagramBuilt = false, scopes: ScopeManager): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.DAEMON_CRON,
      params: { nodeId: 'n1' },
      admin: true,
    }),
    currentPath: createSignal('/hilos/daemon/node/n1/cron'),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (page) =>
      diagramBuilt && page === HilosPages.DAEMON ? '/hilos/daemon' : undefined,
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

afterEach(() => vi.restoreAllMocks())

function harness(
  diagramBuilt = false,
  initialProjectZone?: string,
  attachTo?: HTMLElement,
) {
  const scopes = markRaw(new ScopeManager())
  const scope = openNodePage(scopes, HilosPages.DAEMON_CRON)
  const listeners = new Map<string, Set<(signal: never) => void>>()
  let projectTimeZone = initialProjectZone
  const emit = (event: string, payload: unknown) => {
    for (const listener of listeners.get(event) ?? [])
      listener(payload as never)
  }
  // The window server answers every window request with the rows standing then.
  const windows = createTableWindowServer({
    page: HilosPages.DAEMON_CRON,
    tables: { [TABLE]: { rows: [], limit: 25, filter: { node: 'n1' } } },
  })
  const register = vi.fn(windows.connection.registerTableWindow)
  const unregister = vi.fn(windows.connection.unregisterTableWindow)
  const sendViewport = vi.fn(windows.connection.sendTableViewport)
  const send = vi.fn(() => true)
  const connection = {
    get projectTimeZone() {
      return projectTimeZone
    },
    on(event: string, listener: (signal: never) => void): () => void {
      const group = listeners.get(event) ?? new Set()
      group.add(listener)
      listeners.set(event, group)
      const stopWindows = windows.connection.on(event, listener)
      return () => {
        stopWindows()
        group.delete(listener)
      }
    },
    registerTableWindow: register,
    unregisterTableWindow: unregister,
    tableWindowDescriptors: windows.connection.tableWindowDescriptors,
    sendTableViewport: sendViewport,
    sendTableRendered(): void {},
    send,
  } as unknown as HilosConnection
  const view = mount(HilosDaemonCronPage, {
    ...(attachTo ? { attachTo } : {}),
    props: { context: { connection, scopes } },
    global: {
      provide: { [hilosRouterKey as symbol]: router(diagramBuilt, scopes) },
    },
  })

  return {
    view,
    connection,
    windows,
    listeners,
    register,
    unregister,
    sendViewport,
    send,
    welcome(zone?: string): void {
      projectTimeZone = zone
      emit('handshake', { projectTimeZone: zone })
    },
    ownZone(timeZone: string | null): void {
      emit('projectSignal', {
        type: 'handshake_response',
        data: { entities: { currentUser: { id: 3, timeZone } } },
      })
    },
    heading(value: HilosDaemonNodeHeading): void {
      scope.data.set(DAEMON_NODE_DATA, value)
    },
    reported(value: boolean): void {
      scope.data.set(DAEMON_CRON_REPORTED_DATA, value)
    },
    /** Change the rows and send them: to the request still waiting, or unasked. */
    window(rows: Record<string, unknown>[]): void {
      windows.tables[TABLE] = {
        rows: rows.map((rule) => ({
          rowKey: String(rule.rowKey),
          slots: { rule },
        })),
        limit: 25,
      }
      // A request a case holds gets these rows as its answer.
      if (windows.lastRequest(TABLE)?.answered === false) windows.answer()
      else windows.snapshot(TABLE)
    },
  }
}

function rule(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    rowKey: '/cleanup_history',
    agentId: null,
    name: 'cleanup_history',
    expression: '*/30 * * * *',
    lastRunAt: 1_700_000_000_000,
    nextRunAt: 1_700_001_800_000,
    idleReason: null,
    ...overrides,
  }
}

describe('HilosDaemonCronPage', () => {
  it('names its native search and sort controls and supports keyboard navigation in Order', async () => {
    const host = document.createElement('div')
    document.body.append(host)
    const h = harness(false, undefined, host)
    try {
      h.window([rule()])
      await nextTick()
      const search = h.view.get<HTMLInputElement>(
        '[data-id="hilos-table-search"]',
      )
      expect(h.view.findAll('[data-id="hilos-table-search"]')).toHaveLength(1)
      expect(search.attributes('type')).toBe('search')
      expect(search.attributes('placeholder')).toBe('Find by rule or agent')
      expect(search.attributes('aria-label')).toBe('Find by rule or agent')
      search.element.focus()
      expect(document.activeElement).toBe(search.element)

      const buttons = h.view.findAll<HTMLButtonElement>('th button')
      expect(buttons.map((button) => button.text())).toEqual([
        'Rule',
        'Next run',
      ])
      expect(
        h.view
          .findAll('th')
          .slice(0, 5)
          .map((th) => th.attributes('aria-sort')),
      ).toEqual(['none', undefined, undefined, undefined, 'none'])
      for (const button of buttons) {
        // Native Enter/Space activation belongs to the browser smoke test;
        // happy-dom can prove the button semantics and focus here.
        expect(button.element.tagName).toBe('BUTTON')
        expect(button.attributes('type')).toBe('button')
        expect(button.element.disabled).toBe(false)
        expect(button.attributes('tabindex')).toBeUndefined()
        expect(button.get('i').attributes('aria-hidden')).toBe('true')
        button.element.focus()
        expect(document.activeElement).toBe(button.element)
      }

      const order = h.view.get('[data-id="hilos-table-order"]')
      expect(order.classes()).toContain('d-md-none')
      const toggle = order.get('[data-id="hilos-dropdown-toggle"]')
      const menu = order.get('[data-id="hilos-dropdown-menu"]')
      expect(toggle.text()).toBe('Order: Default order')
      expect(toggle.attributes('aria-haspopup')).toBe('listbox')
      expect(menu.attributes('role')).toBe('listbox')
      expect(menu.attributes('aria-label')).toBe('Order')
      expect(toggle.attributes('aria-controls')).toBe(menu.attributes('id'))
      expect(menu.findAll('button').map((button) => button.text())).toEqual([
        'Default order',
        'Rule ↑',
        'Rule ↓',
        'Next run ↑',
        'Next run ↓',
      ])
      const requests = h.sendViewport.mock.calls.length
      await toggle.trigger('keydown', { key: 'ArrowDown' })
      await nextTick()
      expect(toggle.attributes('aria-expanded')).toBe('true')
      expect(document.activeElement).toBe(menu.findAll('button')[0].element)
      await menu.trigger('keydown', { key: 'End' })
      expect(document.activeElement).toBe(
        menu.get('[data-id="hilos-table-order-nextRunAt-desc"]').element,
      )
      await menu.trigger('keydown', { key: 'Escape' })
      expect(toggle.attributes('aria-expanded')).toBe('false')
      expect(document.activeElement).toBe(toggle.element)
      expect(h.sendViewport).toHaveBeenCalledTimes(requests)
    } finally {
      h.view.unmount()
      host.remove()
    }
  })

  it.each([DAEMON_CRON_NAME_FIELD, DAEMON_CRON_NEXT_RUN_FIELD])(
    'sends the %s asc/desc/default cycle with search and preserves the node on both search clears',
    async (field) => {
      const h = harness()
      try {
        h.window([rule()])
        await nextTick()
        const search = h.view.get<HTMLInputElement>(
          '[data-id="hilos-table-search"]',
        )
        let requests = h.sendViewport.mock.calls.length
        await search.setValue('cleanup')
        expect(h.sendViewport).toHaveBeenCalledTimes(++requests)
        expect(h.sendViewport).toHaveBeenLastCalledWith(
          HilosPages.DAEMON_CRON,
          'hilosDaemonCron',
          expect.objectContaining({
            filter: { node: 'n1', search: 'cleanup' },
            sort: null,
            anchor: null,
            pageIndex: null,
          }),
        )
        h.window([rule()])
        await nextTick()

        const button = h.view.get(`[data-id="hilos-table-sort-${field}"]`)
        for (const [direction, ariaSort] of [
          ['asc', 'ascending'],
          ['desc', 'descending'],
          [null, 'none'],
        ] as const) {
          await button.trigger('click')
          expect(h.sendViewport).toHaveBeenCalledTimes(++requests)
          expect(h.sendViewport).toHaveBeenLastCalledWith(
            HilosPages.DAEMON_CRON,
            'hilosDaemonCron',
            expect.objectContaining({
              filter: { node: 'n1', search: 'cleanup' },
              sort: direction === null ? null : [{ field, direction }],
              anchor: null,
              pageIndex: null,
            }),
          )
          h.window([rule()])
          await nextTick()
          expect(button.element.closest('th')?.getAttribute('aria-sort')).toBe(
            ariaSort,
          )
          const other = field === DAEMON_CRON_NAME_FIELD ? 'nextRunAt' : 'name'
          expect(
            h.view
              .get(`[data-id="hilos-table-sort-${other}"]`)
              .element.closest('th')
              ?.getAttribute('aria-sort'),
          ).toBe('none')
        }

        await button.trigger('click')
        requests++
        const sort = [{ field, direction: 'asc' }]
        for (const clear of ['input', 'button'] as const) {
          if (clear === 'button') {
            await search.setValue('hilos_sessions_library')
            expect(h.sendViewport).toHaveBeenCalledTimes(++requests)
            expect(h.sendViewport).toHaveBeenLastCalledWith(
              HilosPages.DAEMON_CRON,
              'hilosDaemonCron',
              expect.objectContaining({
                filter: { node: 'n1', search: 'hilos_sessions_library' },
                sort,
              }),
            )
            const clearButton = h.view.get(
              '[data-id="hilos-table-search-clear"]',
            )
            expect(clearButton.attributes('aria-label')).toBe('Clear search')
            await clearButton.trigger('click')
          } else {
            await search.setValue('')
          }
          expect(h.sendViewport).toHaveBeenCalledTimes(++requests)
          expect(h.sendViewport).toHaveBeenLastCalledWith(
            HilosPages.DAEMON_CRON,
            'hilosDaemonCron',
            expect.objectContaining({ filter: { node: 'n1' }, sort }),
          )
          expect(search.element.value).toBe('')
          expect(
            h.view.find('[data-id="hilos-table-search-clear"]').exists(),
          ).toBe(false)
          h.window([rule()])
          await nextTick()
        }
      } finally {
        h.view.unmount()
      }
    },
  )

  it('shows Nothing found from an empty server window and resets search to the route node', async () => {
    const h = harness()
    try {
      h.reported(true)
      h.window([rule()])
      await nextTick()
      const search = h.view.get<HTMLInputElement>(
        '[data-id="hilos-table-search"]',
      )
      const requests = h.sendViewport.mock.calls.length
      // The search waits: the old row stands until the searched window lands.
      const answerAgain = h.windows.hold()
      await search.setValue('no-such-rule-or-agent')
      expect(h.sendViewport).toHaveBeenCalledTimes(requests + 1)
      expect(h.sendViewport).toHaveBeenLastCalledWith(
        HilosPages.DAEMON_CRON,
        'hilosDaemonCron',
        expect.objectContaining({
          filter: { node: 'n1', search: 'no-such-rule-or-agent' },
          sort: null,
        }),
      )
      // Typing requests a server window; it does not filter the painted rows.
      expect(
        h.view.find('[data-id="hilos-table-row-/cleanup_history"]').exists(),
      ).toBe(true)
      expect(h.view.find('[data-id="hilos-table-no-matches"]').exists()).toBe(
        false,
      )
      h.window([])
      answerAgain()
      await nextTick()
      for (const empty of h.view.findAll(
        '[data-id="hilos-table-no-matches"]',
      )) {
        expect(empty.text()).toContain('Nothing found')
        expect(
          empty.get('[data-id="hilos-table-no-matches-terms"]').text(),
        ).toBe('No rows match “no-such-rule-or-agent”')
      }
      expect(h.view.findAll('[data-id="hilos-table-no-matches"]')).toHaveLength(
        2,
      )
      for (const state of ['waiting', 'silent', 'none']) {
        expect(
          h.view.find(`[data-id="hilos-daemon-cron-empty-${state}"]`).exists(),
        ).toBe(false)
      }
      const reset = h.view
        .get('table')
        .get('[data-id="hilos-table-no-matches-reset"]')
      expect(reset.text()).toBe('Reset filters')
      expect(reset.attributes('type')).toBe('button')
      await reset.trigger('click')
      expect(h.sendViewport).toHaveBeenCalledTimes(requests + 2)
      expect(h.sendViewport).toHaveBeenLastCalledWith(
        HilosPages.DAEMON_CRON,
        'hilosDaemonCron',
        expect.objectContaining({
          filter: { node: 'n1' },
          sort: null,
          anchor: null,
          pageIndex: null,
        }),
      )
      expect(search.element.value).toBe('')
      h.window([])
      await nextTick()
      expect(h.view.find('[data-id="hilos-table-no-matches"]').exists()).toBe(
        false,
      )
      expect(
        h.view.get('[data-id="hilos-daemon-cron-empty-none"]').text(),
      ).toBe('The node reports no cron rules')
    } finally {
      h.view.unmount()
    }
  })

  it('keeps mounted run times and both silence readers live through own zone changes and Automatic', async () => {
    const resolved = new Intl.DateTimeFormat().resolvedOptions()
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({
      ...resolved,
      timeZone: 'America/New_York',
    })
    vi.spyOn(Date, 'now').mockReturnValue(Date.parse('2026-10-24T00:15:00Z'))
    const nativeSubscribe = core.subscribeSignal
    const callbacks = vi.fn()
    const releases = vi.fn()
    vi.spyOn(core, 'subscribeSignal').mockImplementation(
      <T>(source: ReadonlySignal<T>, listener: (value: T) => void) => {
        const stop = nativeSubscribe(source, (value) => {
          if (source === hilosReaderDisplay) callbacks(value)
          listener(value)
        })
        return () => {
          if (source === hilosReaderDisplay) releases()
          stop()
        }
      },
    )
    const h = harness(false, 'Europe/Warsaw')
    const release = bindTimeZoneState(h.connection)
    try {
      h.ownZone('UTC')
      const at = Date.parse('2026-10-24T03:30:00Z')
      h.heading({
        clustered: true,
        name: null,
        role: 'master',
        state: 'silent',
        silentSince: at,
        clock: null,
      })
      h.reported(true)
      h.window([rule({ lastRunAt: at, nextRunAt: at + 3_600_000 })])
      await nextTick()
      const table = h.view.getComponent({ name: 'HilosViewportTable' })
      const controller = table.props(
        'controller',
      ) as TableViewportController<HilosDaemonCronRow>
      const window = controller.rows.get()
      const row = h.view.get('[data-id="hilos-table-row-/cleanup_history"]')
      const dataRow = window[0].row
      const page = h.view.props('context').scopes.page()
      const requests = h.sendViewport.mock.calls.length
      const registrations = h.register.mock.calls.length
      const expected = (zone: string, moment: number, day: string) =>
        `${day}, ${readerMomentText(moment, zone, { kind: 'time', seconds: false })}`
      for (const [own, zone, day, nextDay] of [
        ['UTC', 'UTC', 'today', 'today'],
        ['Pacific/Honolulu', 'Pacific/Honolulu', 'today', 'today'],
        [null, 'America/New_York', 'today', 'tomorrow'],
      ] as const) {
        h.ownZone(own)
        await nextTick()
        expect(hilosTimeZone.get()).toBe(zone)
        expect(row.findAll('td')[3].text()).toBe(expected(zone, at, day))
        expect(row.findAll('td')[4].text()).toBe(
          expected(zone, at + 3_600_000, nextDay),
        )
        expect(h.view.get('[data-id="hilos-daemon-cron-silent"]').text()).toBe(
          `This node has been silent since ${expected(zone, at, day)}. The rules below are from its last report.`,
        )
        expect(h.view.get('[data-id="hilos-daemon-node-silent"]').text()).toBe(
          `Silent since ${expected(zone, at, day)}`,
        )
        expect(
          h.view.get('[data-id="hilos-daemon-cron-project-time-zone"]').text(),
        ).toBe('Europe/Warsaw')
        expect(table.props('controller')).toBe(controller)
        expect(controller.rows.get()).toBe(window)
        expect(controller.rows.get()[0].row).toBe(dataRow)
        expect(h.view.props('context').scopes.page()).toBe(page)
        expect(
          h.view.get('[data-id="hilos-table-row-/cleanup_history"]').element,
        ).toBe(row.element)
        expect(h.sendViewport).toHaveBeenCalledTimes(requests)
        expect(h.register).toHaveBeenCalledTimes(registrations)
        expect(h.send).not.toHaveBeenCalled()
      }
      const callbackCount = callbacks.mock.calls.length
      h.view.unmount()
      // Cron, shared head and the table's existing live-status formatter.
      expect(releases).toHaveBeenCalledTimes(3)
      expect(h.unregister).toHaveBeenCalledTimes(1)
      expect(h.listeners.get('handshake')?.size).toBe(1)
      h.ownZone('Asia/Tokyo')
      expect(callbacks).toHaveBeenCalledTimes(callbackCount)
    } finally {
      h.view.unmount()
      release()
    }
    expect([...h.listeners.values()].every((group) => group.size === 0)).toBe(
      true,
    )
  })

  it.each([true, false])(
    'seeds and refreshes the project zone for admin=%s, clearing an omitted zone',
    async (admin) => {
      const h = harness(false, 'America/Argentina/ComodRivadavia')
      const scopes = h.view.props('context').scopes
      ingest(scopes.session, {
        entities: { currentUser: { id: 3, admin } },
        data: { adminViewMode: true },
      })
      const releaseAccess = bindAdminAccess(scopes)
      try {
        await nextTick()
        expect(hilosAdminAccess.get()).toBe(admin ? 'full' : 'view')
        const line = h.view.get('[data-id="hilos-daemon-cron-time-zone"]')
        const zone = h.view.get(
          '[data-id="hilos-daemon-cron-project-time-zone"]',
        )
        expect(line.text()).toBe(
          "Expressions are evaluated in the project's time zone — America/Argentina/ComodRivadavia. Run times are shown in your time zone.",
        )
        expect(line.element.tagName).toBe('P')
        expect(line.classes()).toEqual(['small', 'text-body-secondary', 'mb-2'])
        expect(line.attributes('role')).toBeUndefined()
        expect(line.attributes('aria-live')).toBeUndefined()
        expect(line.get('i').attributes('aria-hidden')).toBe('true')
        expect(zone.classes()).toContain('text-break')
        expect(h.view.findAll('h1')).toHaveLength(1)
        h.welcome('Asia/Tokyo')
        await nextTick()
        expect(zone.text()).toBe('Asia/Tokyo')
        expect(
          h.view.get('[data-id="hilos-daemon-cron-time-zone"]').element,
        ).toBe(line.element)
        h.welcome()
        await nextTick()
        expect(zone.text()).toBe('—')
        expect(h.send).not.toHaveBeenCalled()
        h.view.unmount()
        expect(h.listeners.get('handshake')?.size).toBe(0)
      } finally {
        h.view.unmount()
        releaseAccess()
      }
      const older = harness()
      expect(
        older.view
          .get('[data-id="hilos-daemon-cron-project-time-zone"]')
          .text(),
      ).toBe('—')
      older.view.unmount()
    },
  )

  it('shows a cluster state and the diagram only when the root is built', async () => {
    const built = harness(true)
    built.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'leader',
      silentSince: null,
      clock: null,
    })
    await nextTick()
    expect(built.view.find('[data-id="hilos-page-head-title"]').text()).toBe(
      'n1',
    )
    expect(built.view.find('[data-id="hilos-daemon-node-state"]').text()).toBe(
      'Leader',
    )
    expect(
      built.view.find('[data-id="hilos-daemon-node-state"]').classes(),
    ).toContain('bg-warning-subtle')
    expect(
      built.view.find('[data-id="hilos-page-head-action"]').attributes('href'),
    ).toBe('/hilos/daemon')
    built.view.unmount()

    const staged = harness()
    staged.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'leader',
      silentSince: null,
      clock: null,
    })
    await nextTick()
    expect(
      staged.view.find('[data-id="hilos-page-head-action"]').exists(),
    ).toBe(false)
    staged.view.unmount()
  })

  it('shows a single installation without a cluster state or diagram', async () => {
    const h = harness(true)
    h.heading({
      clustered: false,
      name: null,
      role: null,
      state: null,
      silentSince: null,
      clock: null,
    })
    await nextTick()
    expect(h.view.find('[data-id="hilos-daemon-node-solo"]').text()).toBe(
      'Single installation',
    )
    expect(h.view.find('[data-id="hilos-daemon-node-state"]').exists()).toBe(
      false,
    )
    expect(h.view.find('[data-id="hilos-page-head-action"]').exists()).toBe(
      false,
    )
    h.view.unmount()
  })

  it('distinguishes an unreported schedule, silence and a reported empty schedule', async () => {
    const h = harness()
    h.window([])
    await nextTick()
    const waiting = h.view.find('[data-id="hilos-daemon-cron-empty-waiting"]')
    expect(waiting.text()).toContain(
      'The node has not reported its schedule yet',
    )
    expect(waiting.text()).toContain(
      'Nothing has arrived from this node yet — not zero rules.',
    )
    expect(h.view.find('[data-id="hilos-table-no-matches"]').exists()).toBe(
      false,
    )
    expect(
      h.view.find('[data-id="hilos-table-no-matches-reset"]').exists(),
    ).toBe(false)

    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'silent',
      silentSince: 1_700_000_000_000,
      clock: null,
    })
    await nextTick()
    const silent = h.view.find('[data-id="hilos-daemon-cron-empty-silent"]')
    expect(silent.text()).toContain(
      'The node is silent and never reported its schedule',
    )
    expect(silent.text()).toContain(
      'Its rules will appear when it reports again.',
    )
    expect(h.view.find('[data-id="hilos-table-no-matches"]').exists()).toBe(
      false,
    )
    expect(
      h.view.find('[data-id="hilos-table-no-matches-reset"]').exists(),
    ).toBe(false)
    expect(h.view.find('[data-id="hilos-daemon-cron-silent"]').exists()).toBe(
      false,
    )

    h.reported(true)
    await nextTick()
    expect(h.view.find('[data-id="hilos-daemon-cron-empty-none"]').text()).toBe(
      'The node reports no cron rules',
    )
    expect(h.view.find('[data-id="hilos-table-no-matches"]').exists()).toBe(
      false,
    )
    expect(
      h.view.find('[data-id="hilos-table-no-matches-reset"]').exists(),
    ).toBe(false)
    expect(h.view.find('[data-id="hilos-daemon-cron-silent"]').exists()).toBe(
      false,
    )
    h.view.unmount()
  })

  it('keeps the last rule rows and shows the silence line only while rows remain', async () => {
    const h = harness()
    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'leader',
      silentSince: null,
      clock: null,
    })
    h.reported(true)
    h.window([rule()])
    await nextTick()
    const row = h.view.find('[data-id="hilos-table-row-/cleanup_history"]')
    expect(h.view.find('[data-id="hilos-daemon-cron-silent"]').exists()).toBe(
      false,
    )

    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'silent',
      silentSince: 1_700_000_000_000,
      clock: null,
    })
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-cron-silent"]').text(),
    ).toContain('The rules below are from its last report.')
    expect(h.view.find('[data-id="hilos-daemon-node-state"]').text()).toBe(
      'Silent',
    )
    expect(
      h.view.find('[data-id="hilos-table-row-/cleanup_history"]').element,
    ).toBe(row.element)

    h.window([])
    await nextTick()
    expect(h.view.find('[data-id="hilos-daemon-cron-silent"]').exists()).toBe(
      false,
    )
    h.view.unmount()
  })

  it.each([
    { state: 'standby', notice: 'idle_until_leader', secondPhrase: true },
    { state: 'data', notice: 'idle', secondPhrase: false },
    { state: 'silent', notice: 'idle', secondPhrase: false },
  ] as const)(
    'explains idle daemon rules on a $state node',
    async ({ state, notice, secondPhrase }) => {
      const h = harness()
      h.heading({
        clustered: true,
        name: null,
        role: null,
        state,
        silentSince: state === 'silent' ? 1_700_000_000_000 : null,
        clock: null,
      })
      h.reported(true)
      h.window([rule({ idleReason: DAEMON_CRON_IDLE_NOT_LEADER })])
      await nextTick()
      const banner = h.view.find('[data-id="hilos-daemon-cron-not-leader"]')
      expect(banner.attributes('data-notice')).toBe(notice)
      expect(banner.text()).toContain(
        'Daemon rules do not run on this node: only the leader runs them.',
      )
      expect(
        banner
          .text()
          .includes('They will start here if leadership moves to this node.'),
      ).toBe(secondPhrase)
      expect(banner.attributes('role')).toBeUndefined()
      expect(banner.attributes('aria-live')).toBeUndefined()
      expect(banner.find('i').attributes('aria-hidden')).toBe('true')
      const reserve = h.view.find(NOTICE_ROOM)
      expect(reserve.text()).toContain(
        'Daemon rules do not run on this node: only the leader runs them.',
      )
      expect(reserve.text()).toContain(
        'They will start here if leadership moves to this node.',
      )
      expect(reserve.attributes('data-id')).toBeUndefined()
      h.view.unmount()
    },
  )

  it('holds the same notice room when the node becomes the leader', async () => {
    const h = harness()
    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'standby',
      silentSince: null,
      clock: null,
    })
    h.window([rule({ idleReason: DAEMON_CRON_IDLE_NOT_LEADER })])
    await nextTick()
    const reserve = h.view.find(NOTICE_ROOM)

    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'leader',
      silentSince: null,
      clock: null,
    })
    h.window([rule()])
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-cron-not-leader"]').exists(),
    ).toBe(false)
    expect(h.view.find(NOTICE_ROOM).element).toBe(reserve.element)
    h.view.unmount()
  })

  it('takes no notice room on a standalone node', async () => {
    const h = harness()
    h.heading({
      clustered: false,
      name: null,
      role: null,
      state: null,
      silentSince: null,
      clock: null,
    })
    h.window([rule()])
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-cron-not-leader"]').exists(),
    ).toBe(false)
    expect(h.view.find(NOTICE_ROOM).exists()).toBe(false)
    h.view.unmount()
  })

  it.each([{ rows: [] }, { rows: [rule({ agentId: 'hilos_log_store:1' })] }])(
    'takes no notice room without daemon rules',
    async ({ rows }) => {
      const h = harness()
      h.heading({
        clustered: true,
        name: null,
        role: null,
        state: 'standby',
        silentSince: null,
        clock: null,
      })
      h.window(rows)
      await nextTick()
      expect(
        h.view.find('[data-id="hilos-daemon-cron-not-leader"]').exists(),
      ).toBe(false)
      expect(h.view.find(NOTICE_ROOM).exists()).toBe(false)
      h.view.unmount()
    },
  )

  it('draws daemon and agent executors, rule names and expressions', async () => {
    const h = harness()
    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'leader',
      silentSince: null,
      clock: null,
    })
    h.window([
      rule(),
      rule({
        rowKey: 'hilos_sessions_library/hilos_sessions_expire',
        agentId: 'hilos_sessions_library',
        name: 'hilos_sessions_expire',
        expression: '*/15 * * * *',
      }),
    ])
    await nextTick()
    const daemon = h.view.find('[data-id="hilos-table-row-/cleanup_history"]')
    const agent = h.view.find(
      '[data-id="hilos-table-row-hilos_sessions_library/hilos_sessions_expire"]',
    )
    expect(daemon.findAll('td')[0]?.find('code').text()).toBe('cleanup_history')
    expect(daemon.findAll('td')[2]?.find('code').text()).toBe('*/30 * * * *')
    const daemonExecutor = daemon.find(
      '[data-id="hilos-daemon-cron-executor-/cleanup_history"]',
    )
    expect(daemonExecutor.text()).toBe('Daemon (leader)')
    expect(daemonExecutor.find('i').attributes('aria-hidden')).toBe('true')
    const agentExecutor = agent.find(
      '[data-id="hilos-daemon-cron-executor-hilos_sessions_library/hilos_sessions_expire"]',
    )
    expect(agentExecutor.text()).toBe('hilos_sessions_library')
    expect(agentExecutor.classes()).toContain('font-monospace')
    expect(agentExecutor.find('i').exists()).toBe(false)

    h.heading({
      clustered: false,
      name: null,
      role: null,
      state: null,
      silentSince: null,
      clock: null,
    })
    await nextTick()
    expect(daemonExecutor.text()).toBe('Daemon')
    h.view.unmount()
  })

  it('words and mutes idle and absent run moments without muting actual moments', async () => {
    const h = harness()
    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'standby',
      silentSince: null,
      clock: null,
    })
    h.window([
      rule({ idleReason: DAEMON_CRON_IDLE_NOT_LEADER }),
      rule({
        rowKey: 'hilos_backup/hilos_backup_yearly',
        agentId: 'hilos_backup',
        lastRunAt: null,
        nextRunAt: null,
      }),
      rule({
        rowKey: 'hilos_log_store/hilos_log_rotation',
        agentId: 'hilos_log_store',
      }),
    ])
    await nextTick()
    const idle = h.view.find('[data-id="hilos-table-row-/cleanup_history"]')
    const empty = h.view.find(
      '[data-id="hilos-table-row-hilos_backup/hilos_backup_yearly"]',
    )
    const active = h.view.find(
      '[data-id="hilos-table-row-hilos_log_store/hilos_log_rotation"]',
    )
    expect(idle.findAll('td')[3]?.text()).toBe('Not on this node')
    expect(idle.findAll('td')[4]?.text()).toBe('—')
    expect(empty.findAll('td')[3]?.text()).toBe('Not yet')
    expect(empty.findAll('td')[4]?.text()).toBe('Never')
    for (const row of [idle, empty]) {
      for (const index of [3, 4]) {
        expect(row.findAll('td')[index]?.find('span').classes()).toContain(
          'text-body-secondary',
        )
      }
    }
    for (const index of [3, 4]) {
      expect(active.findAll('td')[index]?.find('span').classes()).not.toContain(
        'text-body-secondary',
      )
    }
    h.view.unmount()
  })
})
