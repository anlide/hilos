import { registerDaemonWorkerBusyCase } from '../../../../test-support/daemonWorkerBusyCase.js'
import { openNodePage } from '../../../test/helpers/hilosDaemonNode.js'
import { mount } from '@vue/test-utils'
import {
  DAEMON_NODE_DATA,
  DAEMON_PROCESSES_REPORTED_DATA,
  type HilosDaemonNodeHeading,
} from '@hilos/core/admin/daemon'
import {
  HilosPages,
  ScopeManager,
  pageIdentity,
  createSignal,
  type HilosConnection,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import { describe, expect, it, vi } from 'vitest'
import { markRaw, nextTick } from 'vue'

import HilosDaemonWorkersPage from './HilosDaemonWorkersPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

function router(diagramBuilt = false, scopes: ScopeManager): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.DAEMON_WORKERS,
      params: { nodeId: 'n1' },
      admin: true,
    }),
    currentPath: createSignal('/hilos/daemon/node/n1/workers'),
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

function harness(diagramBuilt = false) {
  const scopes = markRaw(new ScopeManager())
  const scope = openNodePage(scopes, HilosPages.DAEMON_WORKERS)
  const listeners = new Map<string, Set<(signal: never) => void>>()
  const emit = (event: string, signal: unknown) => {
    for (const listener of listeners.get(event) ?? []) listener(signal as never)
  }
  const connection = {
    on(event: string, listener: (signal: never) => void): () => void {
      const group = listeners.get(event) ?? new Set()
      listeners.set(event, group)
      group.add(listener)
      return () => group.delete(listener)
    },
    registerTableWindow(): void {},
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(): void {},
    sendTableRendered(): void {},
  } as unknown as HilosConnection
  const view = mount(HilosDaemonWorkersPage, {
    props: { context: { connection, scopes } },
    global: {
      provide: { [hilosRouterKey as symbol]: router(diagramBuilt, scopes) },
    },
  })

  return {
    view,
    scope,
    emit,
    heading(value: HilosDaemonNodeHeading): void {
      scope.data.set(DAEMON_NODE_DATA, value)
    },
    reported(value: boolean): void {
      scope.data.set(DAEMON_PROCESSES_REPORTED_DATA, value)
    },
    window(rows: Record<string, unknown>[]): void {
      emit('tableWindow', {
        data: {
          page: HilosPages.DAEMON_WORKERS,
          tableKey: 'hilosDaemonWorkers',
          rows: rows.map((worker) => ({
            rowKey: String(worker.rowKey),
            slots: { worker },
          })),
          totalCount: rows.length,
          hasRowsBefore: false,
          hasRowsAfter: false,
          sort: [],
        },
      })
    },
  }
}

function worker(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    rowKey: 'regular:1',
    index: 1,
    kind: 'regular',
    pid: 1234,
    memoryBytes: 2048,
    busyUntilMs: null,
    busyAgentId: null,
    busyWhat: null,
    agentCount: 2,
    agentIds: ['chat_room:12', 'chat_user:7'],
    logStream: 'worker-regular-1.log',
    ...overrides,
  }
}

describe('HilosDaemonWorkersPage', () => {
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

  it('reacts to whole-page heading changes and distinguishes all empty states', async () => {
    const h = harness()
    h.window([])
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-workers-empty-waiting"]').text(),
    ).toContain('not zero workers')

    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'silent',
      silentSince: 1_700_000_000_000,
      clock: null,
    })
    await nextTick()
    expect(h.view.find('[data-id="hilos-daemon-node-state"]').text()).toBe(
      'Silent',
    )
    expect(
      h.view.find('[data-id="hilos-daemon-workers-empty-silent"]').text(),
    ).toContain('never reported')

    h.reported(true)
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-workers-empty-none"]').text(),
    ).toBe('The node reports no workers')

    h.heading({
      clustered: true,
      name: null,
      role: null,
      state: 'standby',
      silentSince: null,
      clock: null,
    })
    await nextTick()
    expect(h.view.find('[data-id="hilos-daemon-node-state"]').text()).toBe(
      'Standby',
    )
    expect(h.view.find('[data-id="hilos-viewport-table"]').exists()).toBe(true)
    h.view.unmount()
  })

  registerDaemonWorkerBusyCase({ it, expect, vi }, async (deadline) => {
    const h = harness()
    h.window([
      worker({
        busyUntilMs: deadline,
        busyAgentId: 'room:12',
        busyWhat: 'Saving history',
      }),
      worker({ rowKey: 'regular:2', index: 2 }),
    ])
    await nextTick()
    return {
      root: h.view.get('[data-id="hilos-viewport-table"]').element,
      projectSignal: (signal) => h.emit('projectSignal', signal),
      async update(change) {
        change()
        await nextTick()
      },
      unmount: () => h.view.unmount(),
    }
  })

  it('draws worker cells and agent details and keeps last rows under silence', async () => {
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
    h.window([
      worker(),
      worker({
        rowKey: 'monopolistic:3',
        index: 3,
        kind: 'monopolistic',
        agentCount: 0,
        agentIds: [],
      }),
    ])
    await nextTick()
    const regular = h.view.find('[data-id="hilos-table-row-regular:1"]')
    const monopolistic = h.view.find(
      '[data-id="hilos-table-row-monopolistic:3"]',
    )
    expect(regular.findAll('td')[0]?.text()).toBe('w1')
    expect(monopolistic.findAll('td')[0]?.text()).toBe('m3')
    expect(regular.findAll('td')[1]?.text()).toBe('Ordinary')
    expect(regular.findAll('td')[2]?.text()).toBe('1234')
    expect(regular.findAll('td')[4]?.text()).toBe('2.0 KB')
    expect(monopolistic.findAll('td')[3]?.text()).toBe('·')
    expect(monopolistic.findAll('td')[3]?.find('span').classes()).toContain(
      'text-body-secondary',
    )
    expect(
      h.view
        .find('[data-id="hilos-daemon-worker-log-regular:1"]')
        .attributes('href'),
    ).toBe('/hilos/logs/view/n1/live/worker-regular-1.log')
    expect(
      h.view
        .find('[data-id="hilos-daemon-worker-log-monopolistic:3"]')
        .exists(),
    ).toBe(true)
    await h.view
      .find('[data-id="hilos-table-expand-regular:1"]')
      .trigger('click')
    await nextTick()
    expect(
      h.view.find('[data-id="hilos-daemon-worker-agents-regular:1"]').text(),
    ).toContain('chat_room:12')
    await h.view
      .find('[data-id="hilos-table-expand-monopolistic:3"]')
      .trigger('click')
    await nextTick()
    expect(
      h.view
        .find('[data-id="hilos-daemon-worker-agents-monopolistic:3"]')
        .text(),
    ).toBe('—')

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
      h.view.find('[data-id="hilos-daemon-workers-silent"]').text(),
    ).toContain('from its last report')
    expect(h.view.find('[data-id="hilos-daemon-node-state"]').text()).toBe(
      'Silent',
    )
    expect(h.view.find('[data-id="hilos-table-row-regular:1"]').element).toBe(
      regular.element,
    )
    expect(
      h.view.find('[data-id="hilos-daemon-worker-agents-regular:1"]').exists(),
    ).toBe(true)
    expect(
      h.view.find('[data-id="hilos-daemon-worker-log-regular:1"]').exists(),
    ).toBe(true)
    h.view.unmount()
  })
})
