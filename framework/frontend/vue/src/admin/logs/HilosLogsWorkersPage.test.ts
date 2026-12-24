import { enableAutoUnmount, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import {
  HilosPages,
  ScopeManager,
  createSignal,
  WORKERS_HEADER_SIGNAL,
  parseSignalValue,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosLogWorkersHeader,
  HilosRouter,
  PageRouteMatch,
  ParsedSignal,
  TableViewportDescriptor,
} from '@hilos/core/base'

import HilosLogsWorkersPage from './HilosLogsWorkersPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

enableAutoUnmount(afterEach)

type TableWindowSignal = Extract<ParsedSignal, { kind: 'tableWindow' }>

/** A header as the page answers a subscription with it. */
function header(
  overrides: Partial<HilosLogWorkersHeader> = {},
): HilosLogWorkersHeader {
  return {
    available: true,
    nodes: [],
    ...overrides,
  }
}

function router(): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.LOGS_WORKERS,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: () => undefined,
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

/**
 * A connection stub that hands back the two frames this screen lives on: the page's
 * own header, and the window of the stream table. The window matters even when it is
 * empty — until one arrives the table is loading, and the four empty states are
 * exactly what it shows once it is not.
 */
function makeConnection(): {
  connection: HilosConnection
  pushHeader: (frame: HilosLogWorkersHeader) => void
  pushEmptyWindow: () => void
  pushWindow: (rows: Record<string, unknown>[]) => void
  filters: Record<string, unknown>[]
} {
  const projectListeners: ((signal: {
    type: string
    data: unknown
  }) => void)[] = []
  const windowListeners: ((signal: TableWindowSignal) => void)[] = []
  const filters: Record<string, unknown>[] = []
  let requestId: string | undefined
  let limit = 25
  const connection = {
    on(event: string, listener: (signal: never) => void): () => void {
      if (event === 'projectSignal') {
        const projectListener = listener as unknown as (signal: {
          type: string
          data: unknown
        }) => void
        projectListener({
          type: 'page_response',
          data: {
            page: HilosPages.LOGS_WORKERS,
            payload: {
              windows: {
                hilosLogWorkers: {
                  filter: {},
                  rows: [],
                  totalCount: 0,
                  totalExact: true,
                  hasRowsBefore: false,
                  hasRowsAfter: false,
                  limit: 25,
                  sort: [{ field: 'bytes', direction: 'desc' }],
                  firstAnchor: null,
                  lastAnchor: null,
                },
              },
            },
          },
        })
        projectListeners.push(projectListener)

        return () => {
          const index = projectListeners.indexOf(projectListener)
          if (index !== -1) {
            projectListeners.splice(index, 1)
          }
        }
      }
      if (event === 'tableWindow') {
        const windowListener = listener as unknown as (
          signal: TableWindowSignal,
        ) => void
        windowListeners.push(windowListener)

        return () => {
          const index = windowListeners.indexOf(windowListener)
          if (index !== -1) {
            windowListeners.splice(index, 1)
          }
        }
      }

      return () => {}
    },
    sendTableFacets(): void {},
    sendTableRendered(): void {},
    registerTableWindow(): void {},
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      page: string,
      tableKey: string,
      descriptor: TableViewportDescriptor,
    ): void {
      filters.push(descriptor.filter)
      requestId = descriptor.requestId
      limit = descriptor.limit
    },
  } as unknown as HilosConnection

  const pushWindow = (rows: Record<string, unknown>[]): void => {
    const result = parseSignalValue({
      type: 'table_window',
      data: {
        page: HilosPages.LOGS_WORKERS,
        tableKey: 'hilosLogWorkers',
        rows: rows.map((slot) => ({
          rowKey: String(slot.rowKey),
          slots: { stream: slot },
        })),
        totalCount: rows.length,
        totalExact: true,
        limit,
        hasRowsBefore: false,
        hasRowsAfter: false,
        sort: [],
        firstAnchor: null,
        lastAnchor: null,
        ...(requestId === undefined ? {} : { requestId }),
      },
    })
    if (!result.ok) {
      const message =
        'message' in result.failure
          ? result.failure.message
          : result.failure.kind
      throw new Error(`table_window frame was not accepted: ${message}`)
    }
    if (result.signal.kind !== 'tableWindow') {
      throw new Error(
        `table_window frame was not accepted: ${result.signal.kind}`,
      )
    }
    for (const windowListener of windowListeners) {
      windowListener(result.signal)
    }
  }

  return {
    connection,
    pushHeader(frame: HilosLogWorkersHeader): void {
      for (const listener of projectListeners) {
        listener({ type: WORKERS_HEADER_SIGNAL, data: frame })
      }
    },
    pushEmptyWindow: () => pushWindow([]),
    pushWindow,
    filters,
  }
}

/** One worker stream as the backend puts it on the wire. */
function stream(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    rowKey: '-:worker-0.log',
    key: 'worker-0.log',
    node: null,
    nodeName: null,
    type: 'regular',
    live: true,
    batchCount: 12,
    lastBatchAt: 1800000000000,
    bytes: 1536 * 1024 * 1024,
    ...overrides,
  }
}

/** A real page scope, because a window of rows is normalized into one. */
function makeScopes(): ScopeManager {
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.LOGS_WORKERS)

  return scopes
}

function mountPage(connection: HilosConnection) {
  return mount(HilosLogsWorkersPage, {
    props: { context: { connection, scopes: makeScopes() } },
    global: { provide: { [hilosRouterKey as symbol]: router() } },
  })
}

describe('HilosLogsWorkersPage', () => {
  it('waits rather than reporting a fault before any picture arrives', async () => {
    const { connection, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-log-worker-empty-unknown"]').exists(),
    ).toBe(true)
  })

  it('reports the fault once the picture says no node could be read', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ available: false }))
    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-log-worker-empty-unreadable"]').exists(),
    ).toBe(true)
  })

  it('says nothing has been logged yet when the store is simply empty', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-log-worker-empty-never"]').exists(),
    ).toBe(true)
  })

  it('tells a search that matched nothing from a store that is empty', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)
    pushHeader(header())
    pushEmptyWindow()
    await nextTick()

    await wrapper.find('[data-id="hilos-table-search"]').setValue('nothing')
    pushEmptyWindow()
    await nextTick()

    // This frame opts into the page's own no-match wording and reset control.
    expect(
      wrapper.find('[data-id="hilos-log-worker-empty-nomatch"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="hilos-log-worker-clear-filters"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="hilos-log-worker-empty-never"]').exists(),
    ).toBe(false)
  })

  it('shows no node column and no node filter where nodes have no names', async () => {
    const { connection, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    await nextTick()

    expect(wrapper.find('[data-id="hilos-table-filter-node"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="hilos-table-sort-node"]').exists()).toBe(
      false,
    )
  })

  it('offers the node column and the node filter once the picture names nodes', async () => {
    const { connection, pushHeader, pushEmptyWindow, filters } =
      makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: 'worker-west' },
        ],
      }),
    )
    await nextTick()

    const select = wrapper.find('[data-id="hilos-table-filter-node"]')
    expect(select.exists()).toBe(true)
    await select.find('[data-id="hilos-dropdown-toggle"]').trigger('click')
    const nodeOption = select.get('[data-id="hilos-dropdown-option-1"]')
    expect(nodeOption.text()).toContain('worker-west (node-2)')
    await nodeOption.trigger('click')
    pushEmptyWindow()
    await nextTick()
    expect(filters.at(-1)).toEqual({ node: 'node-2' })
    expect(wrapper.find('[data-id="hilos-table-sort-node"]').exists()).toBe(
      true,
    )
  })

  it('sends the type switch to the server as a filter, never narrowing locally', async () => {
    const { connection, pushEmptyWindow, filters } = makeConnection()
    const wrapper = mountPage(connection)
    await nextTick()

    await wrapper.find('[data-id="hilos-table-filter-type"]').setValue(true)
    pushEmptyWindow()
    await nextTick()

    expect(filters.at(-1)).toEqual({ type: 'monopolistic' })
  })

  it('offers the monopolistic toggle in the shared bar', () => {
    const { connection } = makeConnection()
    const wrapper = mountPage(connection)

    expect(wrapper.find('[data-id="hilos-table-filter-type"]').exists()).toBe(
      true,
    )
  })

  it('tells the monopolistic worker from an ordinary one by its badge', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      stream(),
      stream({
        rowKey: '-:worker-monopolistic-truth.log',
        key: 'worker-monopolistic-truth.log',
        type: 'monopolistic',
      }),
    ])
    await nextTick()

    const badges = wrapper.findAll('[data-id^="hilos-table-row-"] .badge')
    expect(badges[0].text()).toBe('Ordinary')
    expect(badges[0].classes()).toContain('bg-body-tertiary')
    const monopolistic = badges.find((badge) => badge.text() === 'Monopolistic')
    expect(monopolistic?.classes()).toContain('text-bg-info-subtle')
  })

  /**
   * Below `lg` the node and weight columns are hidden and their values move into a
   * sub-line under the key. The single-node installation is the case worth holding:
   * only one of the two is hidden there, and a sub-line drawn for clusters alone
   * would leave a narrow screen with no figures at all.
   */
  it('carries the hidden weight into the sub-line with no node names', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    pushWindow([stream()])
    await nextTick()

    const subLine = wrapper.find('[data-id^="hilos-table-card-"]')
    expect(subLine.exists()).toBe(true)
    expect(subLine.text()).toContain('1.5 GB')
  })

  it('carries the node into that sub-line as well where nodes have names', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([stream({ rowKey: 'node-1:worker-0.log', node: 'node-1' })])
    await nextTick()

    expect(wrapper.find('[data-id^="hilos-table-card-"]').text()).toContain(
      'node-1',
    )
    expect(wrapper.find('[data-id^="hilos-table-card-"]').text()).toContain(
      '1.5 GB',
    )
  })

  it('sends a live stream to the live file and an archived one to its last batch', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      stream({
        rowKey: 'node-1:worker-0.log',
        node: 'node-1',
        nodeName: 'worker-east',
      }),
      stream({
        rowKey: 'node-1:worker-1.log',
        key: 'worker-1.log',
        node: 'node-1',
        nodeName: null,
        live: false,
        lastBatchAt: 1799999000000,
      }),
    ])
    await nextTick()

    const firstRow = wrapper.get(
      '[data-id="hilos-table-row-node-1:worker-0.log"]',
    )
    expect(firstRow.text()).toContain('worker-east')
    expect(firstRow.text()).toContain('node-1')
    expect(
      wrapper
        .find('[data-id="hilos-log-worker-open-node-1:worker-0.log"]')
        .attributes('href'),
    ).toBe('/hilos/logs/view/node-1/live/worker-0.log')
    expect(
      wrapper
        .find('[data-id="hilos-log-worker-open-node-1:worker-1.log"]')
        .attributes('href'),
    ).toBe('/hilos/logs/view/node-1/1799999000000/worker-1.log')
  })

  /**
   * The footnote is the one place the screen explains itself, and the explanation is
   * not the same one in the two installations: in a cluster the node column is part
   * of the answer, and in a single-node installation there is no node to point at.
   */
  it('explains itself by the cluster wording only where nodes have names', async () => {
    const { connection, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)

    // The footnote by its own classes: the table above it holds the room of its
    // live messages with an alert of its own, standing at all times.
    pushHeader(header({ nodes: [] }))
    await nextTick()
    expect(wrapper.find('.alert.small').text()).toContain('two hands')

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    await nextTick()
    expect(wrapper.find('.alert.small').text()).toContain('different machines')
  })
})
