import { afterEach, describe, expect, it } from 'vitest'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import {
  HilosPages,
  ScopeManager,
  WORKERS_HEADER_SIGNAL,
  createSignal,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosLogWorkersHeader,
  HilosRouter,
  PageRouteMatch,
} from '@hilos/core/base'

import { HilosLogsWorkersPage } from '../src/admin/logs/HilosLogsWorkersPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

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
  const windowListeners: ((signal: { data: unknown }) => void)[] = []
  const filters: Record<string, unknown>[] = []
  const connection = {
    on(event: string, listener: (signal: never) => void): () => void {
      if (event === 'projectSignal')
        listener({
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
        } as never)
      if (event === 'projectSignal') {
        projectListeners.push(
          listener as unknown as (signal: {
            type: string
            data: unknown
          }) => void,
        )
      }
      if (event === 'tableWindow') {
        windowListeners.push(
          listener as unknown as (signal: { data: unknown }) => void,
        )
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
      descriptor: { filter?: Record<string, unknown> },
    ): void {
      filters.push(descriptor.filter ?? {})
    },
  } as unknown as HilosConnection

  const pushWindow = (rows: Record<string, unknown>[]): void => {
    act(() => {
      for (const listener of windowListeners) {
        listener({
          data: {
            page: HilosPages.LOGS_WORKERS,
            tableKey: 'hilosLogWorkers',
            rows: rows.map((slot) => ({
              rowKey: String(slot.rowKey),
              slots: { stream: slot },
            })),
            totalCount: rows.length,
            hasRowsBefore: false,
            hasRowsAfter: false,
            sort: [],
          },
        })
      }
    })
  }

  return {
    connection,
    pushHeader(frame: HilosLogWorkersHeader): void {
      act(() => {
        for (const listener of projectListeners) {
          listener({ type: WORKERS_HEADER_SIGNAL, data: frame })
        }
      })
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

function mountPage(connection: HilosConnection): HTMLElement {
  return render(
    <HilosRouterContext.Provider value={router()}>
      <HilosLogsWorkersPage context={{ connection, scopes: makeScopes() }} />
    </HilosRouterContext.Provider>,
  ).container
}

function byId(container: HTMLElement, id: string): HTMLElement | null {
  return container.querySelector(`[data-id="${id}"]`)
}

function subLine(container: HTMLElement): HTMLElement | null {
  return container.querySelector('[data-id^="hilos-table-card-"]')
}

describe('HilosLogsWorkersPage', () => {
  afterEach(cleanup)

  it('names the worker node and filter choice while opening and filtering by id', () => {
    const { connection, pushHeader, pushWindow, filters } = makeConnection()
    const container = mountPage(connection)
    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: 'North' }] }))
    pushWindow([
      stream({
        rowKey: 'node-1:worker-0.log',
        node: 'node-1',
        nodeName: 'North',
      }),
    ])

    const row = container.querySelector<HTMLElement>(
      'table [data-id="hilos-table-row-node-1:worker-0.log"]',
    )!
    expect(row.textContent).toContain('North')
    expect(row.textContent).toContain('node-1')
    expect(
      byId(row, 'hilos-log-worker-open-node-1:worker-0.log')?.getAttribute(
        'href',
      ),
    ).toBe('/hilos/logs/view/node-1/live/worker-0.log')

    const filter = byId(container, 'hilos-table-filter-node')!
    fireEvent.click(byId(filter, 'hilos-dropdown-toggle')!)
    const choice = byId(filter, 'hilos-dropdown-option-0')!
    expect(choice.textContent).toBe('North (node-1)')
    fireEvent.click(choice)
    expect(filters.at(-1)).toEqual({ node: 'node-1' })
  })

  it('waits rather than reporting a fault before any picture arrives', () => {
    const { connection, pushEmptyWindow } = makeConnection()
    const container = mountPage(connection)

    pushEmptyWindow()

    expect(byId(container, 'hilos-log-worker-empty-unknown')).not.toBeNull()
  })

  it('reports the fault once the picture says no node could be read', () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header({ available: false }))
    pushEmptyWindow()

    expect(byId(container, 'hilos-log-worker-empty-unreadable')).not.toBeNull()
  })

  it('says nothing has been logged yet when the store is simply empty', () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header())
    pushEmptyWindow()

    expect(byId(container, 'hilos-log-worker-empty-never')).not.toBeNull()
  })

  it('tells a search that matched nothing from a store that is empty', () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const container = mountPage(connection)
    pushHeader(header())
    pushEmptyWindow()

    fireEvent.change(
      byId(container, 'hilos-table-search') as HTMLInputElement,
      {
        target: { value: 'nothing' },
      },
    )

    // This frame opts into the page's own no-match wording and reset control.
    expect(byId(container, 'hilos-log-worker-empty-nomatch')).not.toBeNull()
    expect(byId(container, 'hilos-log-worker-clear-filters')).not.toBeNull()
    expect(byId(container, 'hilos-log-worker-empty-never')).toBeNull()
  })

  it('shows no node column and no node filter where nodes have no names', () => {
    const { connection, pushHeader } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header({ nodes: [] }))

    expect(byId(container, 'hilos-table-filter-node')).toBeNull()
    expect(byId(container, 'hilos-table-sort-node')).toBeNull()
  })

  it('offers the node column and the node filter once the picture names nodes', () => {
    const { connection, pushHeader } = makeConnection()
    const container = mountPage(connection)

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )

    const select = byId(container, 'hilos-table-filter-node')
    expect(select).not.toBeNull()
    expect(select?.textContent).toContain('node-2')
    expect(byId(container, 'hilos-table-sort-node')).not.toBeNull()
  })

  it('sends the type switch to the server as a filter, never narrowing locally', () => {
    const { connection, filters } = makeConnection()
    const container = mountPage(connection)

    fireEvent.click(byId(container, 'hilos-table-filter-type') as HTMLElement)

    expect(filters.at(-1)).toEqual({ type: 'monopolistic' })
  })

  it('offers the monopolistic toggle in the shared bar', () => {
    const { connection } = makeConnection()
    const container = mountPage(connection)

    expect(byId(container, 'hilos-table-filter-type')).not.toBeNull()
  })

  it('tells the monopolistic worker from an ordinary one by its badge', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header())
    pushWindow([
      stream(),
      stream({
        rowKey: '-:worker-monopolistic-truth.log',
        key: 'worker-monopolistic-truth.log',
        type: 'monopolistic',
      }),
    ])

    const badges = Array.from(
      container.querySelectorAll('[data-id^="hilos-table-row-"] .badge'),
    )
    expect(badges[0].textContent).toBe('Ordinary')
    expect(badges[0].classList).toContain('bg-body-tertiary')
    const monopolistic = badges.find(
      (badge) => badge.textContent === 'Monopolistic',
    )
    expect(monopolistic?.classList).toContain('text-bg-info-subtle')
  })

  /**
   * Below `lg` the node and weight columns are hidden and their values move into a
   * sub-line under the key. The single-node installation is the case worth holding:
   * only one of the two is hidden there, and a sub-line drawn for clusters alone
   * would leave a narrow screen with no figures at all.
   */
  it('carries the hidden weight into the sub-line with no node names', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    pushWindow([stream()])

    expect(subLine(container)).not.toBeNull()
    expect(subLine(container)?.textContent).toContain('1.5 GB')
  })

  it('carries the node into that sub-line as well where nodes have names', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([stream({ rowKey: 'node-1:worker-0.log', node: 'node-1' })])

    expect(subLine(container)?.textContent).toContain('node-1')
    expect(subLine(container)?.textContent).toContain('1.5 GB')
  })

  it('sends a live stream to the live file and an archived one to its last batch', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const container = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      stream({ rowKey: 'node-1:worker-0.log', node: 'node-1' }),
      stream({
        rowKey: 'node-1:worker-1.log',
        key: 'worker-1.log',
        node: 'node-1',
        nodeName: null,
        live: false,
        lastBatchAt: 1799999000000,
      }),
    ])

    expect(
      byId(
        container,
        'hilos-log-worker-open-node-1:worker-0.log',
      )?.getAttribute('href'),
    ).toBe('/hilos/logs/view/node-1/live/worker-0.log')
    expect(
      byId(
        container,
        'hilos-log-worker-open-node-1:worker-1.log',
      )?.getAttribute('href'),
    ).toBe('/hilos/logs/view/node-1/1799999000000/worker-1.log')
  })

  /**
   * The footnote is the one place the screen explains itself, and the explanation is
   * not the same one in the two installations: in a cluster the node column is part
   * of the answer, and in a single-node installation there is no node to point at.
   */
  it('explains itself by the cluster wording only where nodes have names', () => {
    const { connection, pushHeader } = makeConnection()
    const container = mountPage(connection)

    // The footnote by its own classes: the table above it holds the room of its
    // live messages with an alert of its own, standing at all times.
    pushHeader(header({ nodes: [] }))
    expect(container.querySelector('.alert.small')?.textContent).toContain(
      'two hands',
    )

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    expect(container.querySelector('.alert.small')?.textContent).toContain(
      'different machines',
    )
  })
})
