import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import {
  HIDDEN_VALUE,
  HilosPages,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  ScopeManager,
  bindTimeZoneState,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  hilosTimeZone,
  ROTATIONS_HEADER_SIGNAL,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '@hilos/core/base'
import type {
  ActionHandle,
  ActionLifecycle,
  ActionResult,
  HilosConnection,
  HilosLogRotationsHeader,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
  TableViewportDescriptor,
} from '@hilos/core/base'

import HilosLogsRotationsPage from './HilosLogsRotationsPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { readerMomentText } from '../../../../test-support/readerMomentText.js'

const DST_MOMENT = Date.parse('2026-03-29T01:30:00.123Z')

function dateTimeLabel(moment: number, timeZone: string): string {
  return readerMomentText(new Date(moment), timeZone)
}

function bindReaderZone(): {
  setZone: (timeZone: string) => void
  restore: () => void
} {
  type ZoneSignal = { type: string; data: unknown }
  const previousZone = hilosTimeZone.get()
  const listeners = new Set<(signal: ZoneSignal) => void>()
  const connection = {
    projectTimeZone: 'UTC',
    on(event: string, listener: (signal: never) => void): () => void {
      if (event !== 'projectSignal') return () => {}
      const receive = listener as unknown as (signal: ZoneSignal) => void
      listeners.add(receive)
      return () => listeners.delete(receive)
    },
  } as unknown as HilosConnection
  const release = bindTimeZoneState(connection)
  const setZone = (timeZone: string): void => {
    for (const listener of listeners) {
      listener({
        type: 'handshake_response',
        data: { entities: { currentUser: { id: 1, timeZone } } },
      })
    }
  }
  setZone('UTC')

  return {
    setZone,
    restore(): void {
      setZone(previousZone)
      release()
    },
  }
}

/** A header as the page answers a subscription with it. */
function header(
  overrides: Partial<HilosLogRotationsHeader> = {},
): HilosLogRotationsHeader {
  return {
    available: true,
    nodes: [],
    rotationCron: '0 4 * * *',
    rotationMaxAgeSeconds: 0,
    rotationMaxLiveSizeBytes: 0,
    retentionKeepBatches: 7,
    retentionMaxAgeSeconds: 2592000,
    preset: null,
    presetEdited: false,
    ...overrides,
  }
}

/**
 * A navigator entered at `params`, recording the addresses it is rewritten to.
 *
 * @param params The route params the screen was entered with.
 * @param rewrites Collects every address passed to `replacePath`.
 */
function router(
  params: Record<string, string> = {},
  rewrites: string[] = [],
  navigations: string[] = [],
): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.LOGS_ROTATIONS,
      params,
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
    navigate: (pathname: string) => {
      navigations.push(pathname)
    },
    replacePath: (pathname: string) => {
      rewrites.push(pathname)
    },
    start: () => {},
    stop: () => {},
  }
}

/**
 * A connection stub that hands back the two frames this screen lives on: the
 * page's own header, and the window of the rotations table. The window matters
 * even when it is empty — until one arrives the table is loading, and the four
 * empty states are exactly what it shows once it is not.
 */
function makeConnection(): {
  connection: HilosConnection
  sent: TableViewportDescriptor[]
  focus: string[]
  pushHeader: (frame: HilosLogRotationsHeader) => void
  pushEmptyWindow: () => void
  pushWindow: (rows: Record<string, unknown>[]) => void
  pushPageWindow: (rows: Record<string, unknown>[]) => void
  pushRowUpdated: (row: Record<string, unknown>) => void
  pushFocusedChange: (row?: Record<string, unknown>) => void
} {
  const projectListeners: ((signal: {
    type: string
    data: unknown
  }) => void)[] = []
  const windowListeners: ((signal: { data: unknown }) => void)[] = []
  const deltaListeners: ((signal: { data: unknown }) => void)[] = []
  const sent: TableViewportDescriptor[] = []
  const focus: string[] = []
  const connection = {
    on(event: string, listener: (signal: never) => void): () => void {
      if (event === 'projectSignal')
        listener({
          type: 'page_response',
          data: {
            page: HilosPages.LOGS_ROTATIONS,
            payload: {
              windows: {
                hilosLogRotations: {
                  filter: {},
                  rows: [],
                  totalCount: 0,
                  totalExact: true,
                  hasRowsBefore: false,
                  hasRowsAfter: false,
                  limit: 25,
                  sort: [{ field: 'batchAt', direction: 'desc' }],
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
      if (event === 'tableViewportDelta') {
        deltaListeners.push(
          listener as unknown as (signal: { data: unknown }) => void,
        )
      }

      return () => {}
    },
    registerTableWindow(): void {},
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      _page: string,
      _tableKey: string,
      descriptor: TableViewportDescriptor,
    ): void {
      sent.push(descriptor)
    },
    sendTableRowFocus(
      _page: string,
      _tableKey: string,
      rowKey: string,
    ): boolean {
      focus.push(rowKey)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    sendTableFacets(): boolean {
      return true
    },
  } as unknown as HilosConnection

  const pushWindow = (rows: Record<string, unknown>[]): void => {
    for (const listener of windowListeners) {
      listener({
        data: {
          page: HilosPages.LOGS_ROTATIONS,
          tableKey: 'hilosLogRotations',
          rows: rows.map((slot) => ({
            rowKey: String(slot.rowKey),
            slots: { batch: slot },
          })),
          totalCount: rows.length,
          limit: 25,
          hasRowsBefore: false,
          hasRowsAfter: false,
          sort: [],
        },
      })
    }
  }

  return {
    connection,
    sent,
    focus,
    pushFocusedChange(row?: Record<string, unknown>): void {
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.LOGS_ROTATIONS,
            tableKey: 'hilosLogRotations',
            kind: 'row_removed',
            rowKey: 'node-1:1800000000',
            reason: row === undefined ? 'deleted' : 'left_set',
            ...(row === undefined
              ? {}
              : { row: { rowKey: String(row.rowKey), slots: { batch: row } } }),
          },
        })
      }
    },
    pushRowUpdated(row: Record<string, unknown>): void {
      for (const listener of deltaListeners) {
        listener({
          data: {
            page: HilosPages.LOGS_ROTATIONS,
            tableKey: 'hilosLogRotations',
            kind: 'row_updated',
            rowKey: String(row.rowKey),
            row: { rowKey: String(row.rowKey), slots: { batch: row } },
          },
        })
      }
    },
    pushHeader(frame: HilosLogRotationsHeader): void {
      for (const listener of projectListeners) {
        listener({ type: ROTATIONS_HEADER_SIGNAL, data: frame })
      }
    },
    pushEmptyWindow: () => pushWindow([]),
    pushWindow,
    // The window the page's own answer carries — every batch, whatever the address
    // named, because the page declares the table and not the route's filter.
    pushPageWindow(rows: Record<string, unknown>[]): void {
      for (const listener of projectListeners) {
        listener({
          type: SIGNAL_TYPE_PAGE_RESPONSE,
          data: {
            page: HilosPages.LOGS_ROTATIONS,
            payload: {
              windows: {
                hilosLogRotations: {
                  filter: {},
                  rows: rows.map((slot) => ({
                    rowKey: String(slot.rowKey),
                    slots: { batch: slot },
                  })),
                  sort: [{ field: 'batchAt', direction: 'desc' }],
                  limit: 25,
                  totalCount: rows.length,
                  totalExact: true,
                  hasRowsBefore: false,
                  hasRowsAfter: false,
                  firstAnchor: null,
                  lastAnchor: null,
                },
              },
            },
          },
        })
      }
    },
  }
}

/** One dispatched action, held open so the test times the answer the backend gives. */
interface Dispatched {
  action: string
  payload: Record<string, unknown>
  settle: (result: ActionResult) => void
}

/**
 * An action lifecycle that records what was dispatched and hands the answer back to
 * the test: the takeout dialog closes on the server's word, so a fake that settled
 * by itself would hide exactly the step under test.
 */
function makeActions(): {
  actions: ActionLifecycle
  dispatched: Dispatched[]
} {
  const dispatched: Dispatched[] = []
  const actions = {
    dispatch(action: string, payload: Record<string, unknown>): ActionHandle {
      let settle: (result: ActionResult) => void = () => {}
      const done = new Promise<ActionResult>((resolve) => {
        settle = resolve
      })
      dispatched.push({ action, payload, settle })

      return {
        requestId: String(dispatched.length),
        loading: createSignal(false),
        done,
      }
    },
  } as unknown as ActionLifecycle

  return { actions, dispatched }
}

/** One batch as the backend puts it on the wire. */
function batch(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    rowKey: 'node-1:1800000000',
    batchAt: 1800000000000,
    node: 'node-1',
    nodeName: null,
    path: 'archive/2027-01-15-08-00-00Z/',
    absolutePath: '/var/log/hilos/archive/2027-01-15-08-00-00Z/',
    daemonFileCount: 3,
    agentFileCount: 12,
    workerFileCount: 8,
    workerMonopolisticFileCount: 2,
    bytes: 1536 * 1024 * 1024,
    retentionState: 'kept',
    pruneNotBefore: null,
    ...overrides,
  }
}

/** A real page scope, because a window of rows is normalized into one. */
function makeScopes(): ScopeManager {
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.LOGS_ROTATIONS)

  return scopes
}

// The takeout dialog is teleported to the document body, so a wrapper left mounted
// would leave its modal there for the next case to find.
const mounted: ReturnType<typeof mount>[] = []
const releases: (() => void)[] = []

afterEach(() => {
  for (const wrapper of mounted.splice(0)) {
    wrapper.unmount()
  }
  for (const release of releases.splice(0)) {
    release()
  }
})

function mountPage(
  connection: HilosConnection,
  actions: ActionLifecycle = makeActions().actions,
  navigator: HilosRouter = router(),
) {
  const wrapper = mount(HilosLogsRotationsPage, {
    props: { context: { connection, scopes: makeScopes(), actions } },
    global: { provide: { [hilosRouterKey as symbol]: navigator } },
  })
  mounted.push(wrapper)

  return wrapper
}

/** Wait out the microtasks a settled action resolves through. */
async function settled(): Promise<void> {
  await nextTick()
  await nextTick()
  await nextTick()
}

/**
 * Bind the session scope and the admin access the way bootHilos does, over
 * handshakes this harness emits.
 */
function bindSession() {
  const listeners: ((signal: ProjectSignal) => void)[] = []
  const connection = {
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.push(listener as (signal: ProjectSignal) => void)
      }

      return () => {}
    },
  } as unknown as HilosConnection
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  releases.push(bindAdminAccess(scopes))

  return {
    /**
     * One handshake: who is behind the session, if anybody, and the node's
     * admin view mode, both as the backend stamps them (HIL-1253).
     *
     * @param user The person behind the session, or null for a guest.
     * @param viewMode The node's admin view mode.
     */
    handshake(
      user: { id: number; admin: boolean } | null,
      viewMode: boolean,
    ): void {
      const signal = {
        kind: 'project',
        type: 'handshake_response',
        data: {
          entities: {
            currentUser: user === null ? null : { ...user, name: 'Olena' },
          },
          data: { adminViewMode: viewMode },
        },
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of listeners) {
        listener(signal)
      }
    },
  }
}

describe('HilosLogsRotationsPage', () => {
  it('draws each half of a partly hidden rule as its own mark', async () => {
    const { connection, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)
    pushHeader(
      header({
        rotationCron: HIDDEN_VALUE,
        retentionKeepBatches: HIDDEN_VALUE,
      }),
    )
    await nextTick()

    expect(wrapper.findAll('[data-id="hilos-hidden"]')).toHaveLength(2)
    expect(wrapper.get('[data-id="hilos-rotation-rule"]').text()).not.toContain(
      'Rotates only when the node restarts',
    )
  })

  it('waits rather than reporting a fault before any picture arrives', async () => {
    const { connection, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-rotation-empty-unknown"]').exists(),
    ).toBe(true)
  })

  it('reports the fault once the picture says no node could be read', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ available: false }))
    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-rotation-empty-unreadable"]').exists(),
    ).toBe(true)
  })

  it('says nothing has rotated yet when the archive is simply empty', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushEmptyWindow()
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-rotation-empty-never"]').exists(),
    ).toBe(true)
  })

  it('tells a search that matched nothing from an archive that is empty', async () => {
    const { connection, pushHeader, pushEmptyWindow } = makeConnection()
    const wrapper = mountPage(connection)
    pushHeader(header())
    pushEmptyWindow()
    await nextTick()

    await wrapper.find('[data-id="hilos-table-search"]').setValue('2019-01-01')

    // This frame opts into the page's own no-match wording and reset control.
    expect(
      wrapper.find('[data-id="hilos-rotation-empty-nomatch"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="hilos-rotation-clear-filters"]').exists(),
    ).toBe(true)
    expect(
      wrapper.find('[data-id="hilos-rotation-empty-never"]').exists(),
    ).toBe(false)
  })

  it('shows no node column and no node filter where nodes have no names', async () => {
    const { connection, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    await nextTick()

    expect(wrapper.find('[data-id="hilos-table-title"]').text()).toBe(
      'Rotation batches',
    )
    expect(
      wrapper.find('[data-id="hilos-table-search"]').attributes('placeholder'),
    ).toBe('Search by batch date…')
    expect(wrapper.find('[data-id="hilos-table-filter-node"]').exists()).toBe(
      false,
    )
    expect(wrapper.find('[data-id="hilos-table-filter-state"]').exists()).toBe(
      true,
    )
    expect(wrapper.find('[data-id="hilos-table-sort-node"]').exists()).toBe(
      false,
    )
  })

  it('offers the node column and the node filter once the picture names nodes', async () => {
    const { connection, sent, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)
    await nextTick()

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: 'archive-east' },
        ],
      }),
    )
    await nextTick()

    const select = wrapper.find('[data-id="hilos-table-filter-node"]')
    expect(select.exists()).toBe(true)
    await select.find('[data-id="hilos-dropdown-toggle"]').trigger('click')
    const nodeOption = select.get('[data-id="hilos-dropdown-option-1"]')
    expect(nodeOption.text()).toContain('archive-east (node-2)')
    await nodeOption.trigger('click')
    expect(sent.at(-1)?.filter).toEqual({ node: 'node-2' })
    expect(
      wrapper.find('[data-id="hilos-table-search"]').attributes('placeholder'),
    ).toBe('Search by batch date or node…')
    expect(wrapper.find('[data-id="hilos-table-sort-node"]').exists()).toBe(
      true,
    )
  })

  it('prints the rules in force rather than a preset name', async () => {
    const { connection, pushHeader } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    await nextTick()

    const rule = wrapper.find('[data-id="hilos-rotation-rule"]')
    expect(rule.text()).toBe('Rotates at 04:00')
    expect(wrapper.text()).toContain(
      'Recommends carrying off a batch outside the newest 7 and older than 30 days',
    )
  })

  it("points the Log settings button at the section's own settings screen", () => {
    const { connection } = makeConnection()
    const wrapper = mountPage(connection)

    expect(
      wrapper.find('[data-id="hilos-rotation-settings"]').attributes('href'),
    ).toBe('/hilos/logs/settings')
  })

  /**
   * The narrow card is the same row, so the weight is a field of it even when the
   * installation names no node and the wide row has no node column.
   */
  it('shows the weight in the wide row and in the card, with no node column', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    pushWindow([batch()])
    await nextTick()

    const row = wrapper.find('[data-id^="hilos-table-row-"]')
    const card = wrapper.find('[data-id^="hilos-table-card-"]')
    expect(row.text()).toContain('1.5 GB')
    expect(card.text()).toContain('1.5 GB')
    expect(row.find('.d-lg-none').exists()).toBe(false)
    expect(wrapper.find('[data-id="hilos-table-count"]').text()).toContain(
      'of 1',
    )
  })

  /**
   * The Files cell names every class of stream in the batch, the daemon's own
   * first, so the counts add up to what the weight beside them is taken over.
   */
  it('shows the four file counts in the Files cell, daemon first', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([batch()])
    await nextTick()

    expect(wrapper.find('[data-id^="hilos-table-row-"]').text()).toContain(
      '3 / 12 / 8 / 2',
    )
    expect(wrapper.find('[data-id^="hilos-table-card-"]').text()).toContain(
      '3 / 12 / 8 / 2',
    )
  })

  it('shows the node in the wide row and in the card where nodes have names', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([batch({ node: 'node-1' })])
    await nextTick()

    expect(wrapper.find('[data-id^="hilos-table-row-"]').text()).toContain(
      'node-1',
    )
    expect(wrapper.find('[data-id^="hilos-table-card-"]').text()).toContain(
      'node-1',
    )
    expect(wrapper.find('[data-id^="hilos-table-card-"]').text()).toContain(
      '1.5 GB',
    )
  })

  it('offers the takeout only on a batch the rule recommends carrying off', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({ rowKey: 'a:1', batchAt: 1000, retentionState: 'kept' }),
      batch({ rowKey: 'a:2', batchAt: 2000, retentionState: 'due' }),
      batch({ rowKey: 'a:3', batchAt: 3000, retentionState: 'taken' }),
    ])
    await nextTick()

    expect(
      wrapper.findAll(
        '[data-id^="hilos-table-row-"] [data-id="hilos-rotation-takeout"]',
      ),
    ).toHaveLength(1)
    expect(
      wrapper.findAll(
        '[data-id^="hilos-table-card-"] [data-id="hilos-rotation-takeout"]',
      ),
    ).toHaveLength(1)
  })

  it('links kept batches to their node and batch time in rows and cards', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const navigations: string[] = []
    const wrapper = mountPage(
      connection,
      makeActions().actions,
      router({}, [], navigations),
    )
    const batchAt = 1800000000000

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )
    pushWindow([
      batch({ rowKey: 'node-1:1800000000', node: 'node-1', batchAt }),
      batch({ rowKey: 'node-2:1800000000', node: 'node-2', batchAt }),
      batch({
        rowKey: 'node-1:1800000001',
        node: 'node-1',
        nodeName: null,
        batchAt: batchAt + 1000,
        retentionState: 'due',
      }),
      batch({
        rowKey: 'node-1:1800000002',
        node: 'node-1',
        nodeName: null,
        batchAt: batchAt + 2000,
        retentionState: 'taken',
      }),
      batch({
        rowKey: 'node-1:1800000003',
        node: 'node-1',
        nodeName: null,
        batchAt: batchAt + 3000,
        path: 'staging/2027-01-15-08-00-03Z/',
        retentionState: 'carrying',
      }),
    ])
    await nextTick()

    const links = wrapper.findAll('[data-id="hilos-rotation-view"]')
    expect(links).toHaveLength(4)
    expect(links.map((link) => link.text())).toEqual([
      'View',
      'View',
      'View',
      'View',
    ])
    expect(links.map((link) => link.attributes('href')).sort()).toEqual([
      '/hilos/logs/view/node-1/1800000000000',
      '/hilos/logs/view/node-1/1800000000000',
      '/hilos/logs/view/node-2/1800000000000',
      '/hilos/logs/view/node-2/1800000000000',
    ])
    expect(navigations).toEqual([])
    await links[0]!.trigger('click')
    expect(navigations).toEqual(['/hilos/logs/view/node-1/1800000000000'])

    const movingAddresses = wrapper.findAll(
      '[data-id="hilos-rotation-moving-address"]',
    )
    expect(movingAddresses).toHaveLength(2)
    for (const address of movingAddresses) {
      expect(address.element.previousElementSibling?.textContent).toBe(
        'staging/2027-01-15-08-00-03Z/',
      )
      expect(address.find('i').attributes('aria-hidden')).toBe('true')
      expect(address.text()).toContain('going to the archive')
    }
    expect(
      wrapper.findAll('[data-id="hilos-rotation-moving-wait"]'),
    ).toHaveLength(2)
    expect(wrapper.text()).toContain('wait until the move is over')
    expect(wrapper.findAll('[data-id="hilos-rotation-takeout"]')).toHaveLength(
      2,
    )
    expect(wrapper.findAll('[data-id="hilos-rotation-undo"]')).toHaveLength(2)
  })

  it('uses the effective node in a standalone batch link', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([batch({ rowKey: 'standalone:1800000000', node: 'standalone' })])
    await nextTick()

    expect(
      wrapper.find('[data-id="hilos-rotation-view"]').attributes('href'),
    ).toBe('/hilos/logs/view/standalone/1800000000000')
  })

  it('repaints a carrying row as kept when its viewport delta arrives', async () => {
    const { connection, pushHeader, pushWindow, pushRowUpdated } =
      makeConnection()
    const wrapper = mountPage(connection)
    const moving = batch({
      rowKey: 'node-1:1800000000',
      path: 'staging/2027-01-15-08-00-00Z/',
      retentionState: 'carrying',
    })

    pushHeader(header())
    pushWindow([moving])
    await nextTick()
    expect(
      wrapper.findAll('[data-id="hilos-rotation-moving-wait"]'),
    ).toHaveLength(2)
    expect(wrapper.findAll('[data-id="hilos-rotation-view"]')).toHaveLength(0)

    pushRowUpdated({
      ...moving,
      path: 'archive/2027-01-15-08-00-00Z/',
      retentionState: 'kept',
    })
    await nextTick()

    expect(
      wrapper.findAll('[data-id="hilos-rotation-moving-wait"]'),
    ).toHaveLength(0)
    expect(
      wrapper.findAll('[data-id="hilos-rotation-moving-address"]'),
    ).toHaveLength(0)
    expect(wrapper.findAll('[data-id="hilos-rotation-view"]')).toHaveLength(2)
    expect(
      wrapper.find('[data-id="hilos-rotation-view"]').attributes('href'),
    ).toBe('/hilos/logs/view/node-1/1800000000000')
  })

  /**
   * A batch on its way to the archive is a fourth state, and it is the state in
   * which neither action applies: it is not being recommended for carrying off, and
   * nobody has said it was carried off. The badge has to say where it is instead.
   */
  it('shows a batch still being carried as such, and offers it neither action', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({ rowKey: 'a:1', batchAt: 1000, retentionState: 'carrying' }),
    ])
    await nextTick()

    expect(wrapper.text()).toContain('Moving to the archive')
    const badge = wrapper
      .findAll('.badge')
      .find((node) => !node.element.closest('[inert]'))
    expect(badge?.classes()).toContain('text-bg-info')
    expect(wrapper.findAll('[data-id="hilos-rotation-takeout"]')).toHaveLength(
      0,
    )
    expect(wrapper.findAll('[data-id="hilos-rotation-undo"]')).toHaveLength(0)
  })

  it('says where the batch lies and how to copy it off, node first in a cluster', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(
      header({ nodes: [{ nodeId: 'node-1', nodeName: 'archive-east' }] }),
    )
    pushWindow([
      batch({
        node: 'node-1',
        nodeName: 'archive-east',
        retentionState: 'due',
      }),
    ])
    await nextTick()
    const row = wrapper.get('[data-id="hilos-table-row-node-1:1800000000"]')
    expect(row.text()).toContain('archive-east')
    expect(row.text()).toContain('node-1')
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')

    expect(
      document.querySelector('[role="dialog"] .modal-title')?.textContent,
    ).toContain('archive-east (node-1)')
    expect(document.body.textContent).toContain('archive-east (node-1)')
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-path"]')
        ?.textContent,
    ).toBe('node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/')
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-command"]')
        ?.textContent,
    ).toBe(
      'rsync -a node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/ ./cold-logs/node-1/2027-01-15-08-00-00Z/',
    )

    pushHeader(header({ nodes: [] }))
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-command"]')
        ?.textContent,
    ).toBe(
      'rsync -a node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/ ./cold-logs/node-1/2027-01-15-08-00-00Z/',
    )
  })

  /**
   * A node that reported no log root has no address to give, and this screen must
   * not fill the gap with its own: the page worker knows where ITS logs live, and
   * that directory is on another machine.
   */
  it('offers no address at all when the holding node reported no log root', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([batch({ absolutePath: null, retentionState: 'due' })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')

    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-path"]'),
    ).toBeNull()
    expect(document.body.textContent).toContain(
      'did not report where its logs live',
    )
  })

  it("names the batch by node and stamp, and closes only on the server's word", async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')
    const confirm = document.querySelector(
      '[data-id="hilos-rotation-takeout-confirm"]',
    ) as HTMLElement
    confirm.click()
    await settled()

    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_confirm',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
    expect(document.body.textContent).toContain('Where it lies')

    dispatched[0]?.settle({ action: 'logs_takeout_confirm' } as ActionResult)
    await settled()

    expect(document.body.textContent).not.toContain('Where it lies')
  })

  /**
   * The confirmation is not the end of the batch, and the modal that asks for it
   * has to say so: a promise that nothing will be touched would read as though the
   * click could not be taken back, which is the opposite of what the node does.
   */
  it('says the confirmation can still be taken back, while the batch is there', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([batch({ retentionState: 'due' })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')

    expect(document.body.textContent).toContain('but not straight away')
    expect(document.body.textContent).not.toContain(
      'until then it will not be touched',
    )
  })

  it('offers the withdrawal only on a batch somebody said was carried off', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({ rowKey: 'a:1', batchAt: 1000, retentionState: 'kept' }),
      batch({ rowKey: 'a:2', batchAt: 2000, retentionState: 'due' }),
      batch({ rowKey: 'a:3', batchAt: 3000, retentionState: 'taken' }),
    ])
    await nextTick()

    expect(
      wrapper.findAll(
        '[data-id^="hilos-table-row-"] [data-id="hilos-rotation-undo"]',
      ),
    ).toHaveLength(1)
    expect(
      wrapper.findAll(
        '[data-id^="hilos-table-card-"] [data-id="hilos-rotation-undo"]',
      ),
    ).toHaveLength(1)
  })

  /**
   * The deadline is the node's own promise, and the screen has to say it out loud:
   * somebody reading this modal is deciding whether they still have time.
   */
  it('names the instant the batch stops being safe from the cleaner', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({ retentionState: 'taken', pruneNotBefore: 1800086400000 }),
    ])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-undo"]').trigger('click')

    expect(
      document.querySelector('[data-id="hilos-rotation-undo-deadline"]')
        ?.textContent,
    ).toContain(
      `The cleaner may delete this batch after ${dateTimeLabel(1800086400000, hilosTimeZone.get())}.`,
    )
  })

  it('updates an open undo deadline from its focused batch, including a zero window', async () => {
    const {
      connection,
      pushHeader,
      pushWindow,
      pushEmptyWindow,
      pushFocusedChange,
    } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)
    pushHeader(header())
    pushWindow([batch({ retentionState: 'taken', pruneNotBefore: DST_MOMENT })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-undo"]').trigger('click')
    const dialog = document.querySelector('[role="dialog"]')
    const deadline = document.querySelector(
      '[data-id="hilos-rotation-undo-deadline"]',
    )
    expect(deadline?.textContent?.trim()).toBe(
      `The cleaner may delete this batch after ${dateTimeLabel(DST_MOMENT, hilosTimeZone.get())}.`,
    )

    // The focused batch remains live even after it leaves the visible window.
    pushEmptyWindow()
    pushFocusedChange(
      batch({ retentionState: 'taken', pruneNotBefore: DST_MOMENT + 120_000 }),
    )
    await nextTick()
    expect(deadline?.textContent?.trim()).toBe(
      `The cleaner may delete this batch after ${dateTimeLabel(DST_MOMENT + 120_000, hilosTimeZone.get())}.`,
    )
    pushFocusedChange(batch({ retentionState: 'taken', pruneNotBefore: null }))
    await nextTick()
    expect(deadline?.textContent?.trim()).toBe(
      'The cleaner may delete this batch as soon as it next runs.',
    )
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(dispatched).toHaveLength(0)
  })

  it('reformats the batch and open undo deadline when the reader zone changes', async () => {
    const zone = bindReaderZone()
    releases.push(zone.restore)
    const { connection, sent, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)
    pushHeader(header())
    pushWindow([
      batch({
        batchAt: DST_MOMENT,
        pruneNotBefore: DST_MOMENT,
        retentionState: 'taken',
      }),
    ])
    await nextTick()

    const row = wrapper.get('[data-id^="hilos-table-row-"]')
    const rowElement = row.element
    const rowId = row.attributes('data-id')
    const path = row.find('code').text()
    expect(row.text()).toContain(dateTimeLabel(DST_MOMENT, 'UTC'))
    expect(path).toBe('archive/2027-01-15-08-00-00Z/')

    await row.get('[data-id="hilos-rotation-undo"]').trigger('click')
    const dialog = document.querySelector('[role="dialog"]')
    const deadline = document.querySelector(
      '[data-id="hilos-rotation-undo-deadline"]',
    )
    expect(deadline?.textContent?.trim()).toBe(
      `The cleaner may delete this batch after ${dateTimeLabel(DST_MOMENT, 'UTC')}.`,
    )
    const descriptorCount = sent.length

    zone.setZone('Europe/Warsaw')
    await nextTick()

    expect(wrapper.get('[data-id^="hilos-table-row-"]').element).toBe(
      rowElement,
    )
    expect(
      wrapper.get('[data-id^="hilos-table-row-"]').attributes('data-id'),
    ).toBe(rowId)
    expect(wrapper.get('[data-id^="hilos-table-row-"]').text()).toContain(
      dateTimeLabel(DST_MOMENT, 'Europe/Warsaw'),
    )
    expect(
      wrapper.get('[data-id^="hilos-table-row-"]').find('code').text(),
    ).toBe(path)
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(
      document
        .querySelector('[data-id="hilos-rotation-undo-deadline"]')
        ?.textContent?.trim(),
    ).toBe(
      `The cleaner may delete this batch after ${dateTimeLabel(DST_MOMENT, 'Europe/Warsaw')}.`,
    )
    expect(dispatched).toHaveLength(0)
    expect(sent).toHaveLength(descriptorCount)
  })

  it('uses a dash for an invalid batch or cleaner moment', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({
        batchAt: Number.NaN,
        pruneNotBefore: Number.NaN,
        retentionState: 'taken',
      }),
    ])
    await nextTick()

    const row = wrapper.get('[data-id^="hilos-table-row-"]')
    expect(row.text()).toContain('—')
    await row.get('[data-id="hilos-rotation-undo"]').trigger('click')
    expect(
      document
        .querySelector('[data-id="hilos-rotation-undo-deadline"]')
        ?.textContent?.trim(),
    ).toBe('The cleaner may delete this batch after —.')
  })

  /**
   * A node whose window is zero told the pruner not to wait, so there is no instant
   * to name — and saying nothing would read as "we do not know" rather than "now".
   */
  it('says the cleaner may come at its next pass when the node will not wait', async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)

    pushHeader(header())
    pushWindow([batch({ retentionState: 'taken', pruneNotBefore: null })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-undo"]').trigger('click')

    expect(
      document
        .querySelector('[data-id="hilos-rotation-undo-deadline"]')
        ?.textContent?.trim(),
    ).toBe('The cleaner may delete this batch as soon as it next runs.')
  })

  it("withdraws under its own action name, and closes only on the server's word", async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'taken' }),
    ])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-undo"]').trigger('click')
    const confirm = document.querySelector(
      '[data-id="hilos-rotation-undo-confirm"]',
    ) as HTMLElement
    confirm.click()
    await settled()

    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_undo',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
    expect(document.body.textContent).toContain(
      'Has the batch not been carried off?',
    )

    dispatched[0]?.settle({ action: 'logs_takeout_undo' } as ActionResult)
    await settled()

    expect(document.body.textContent).not.toContain(
      'Has the batch not been carried off?',
    )
  })

  it('opens the legend modal, which is where the four numbers are explained', async () => {
    const { connection } = makeConnection()
    const wrapper = mountPage(connection)

    expect(document.body.textContent).not.toContain('What is in a batch')

    await wrapper.find('[data-id="hilos-rotation-legend"]').trigger('click')

    expect(document.body.textContent).toContain('What is in a batch')

    // The legend edits nothing, so its one way out through the footer is a
    // single Close button - not the OK that used to do nothing.
    const close = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-legend-close"]',
    )
    expect(close).not.toBeNull()

    close?.click()
    await nextTick()

    expect(document.body.textContent).not.toContain('What is in a batch')
  })

  it('opens on Awaiting carry-off when entered by the awaiting address', async () => {
    const { connection, sent, pushPageWindow } = makeConnection()
    const wrapper = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }),
    )

    pushPageWindow([batch()])
    await nextTick()

    // The page's unfiltered window is not drawn; the table asks for the awaiting one.
    expect(wrapper.text()).not.toContain('archive/2027-01-15-08-00-00Z/')
    expect(
      (
        wrapper.find('[data-id="hilos-table-filter-state"]')
          .element as HTMLInputElement
      ).checked,
    ).toBe(true)
    expect(sent[0]?.filter).toEqual({ state: 'due' })
  })

  it('rewrites the address in place when the switch moves to All', async () => {
    const { connection } = makeConnection()
    const rewrites: string[] = []
    const wrapper = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }, rewrites),
    )
    await nextTick()

    await wrapper.find('[data-id="hilos-table-filter-state"]').setValue(false)

    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    expect(
      (
        wrapper.find('[data-id="hilos-table-filter-state"]')
          .element as HTMLInputElement
      ).checked,
    ).toBe(false)
  })

  it('clears the awaiting switch with the reset cross of a page entered by the awaiting address', async () => {
    const { connection, sent, pushPageWindow } = makeConnection()
    const rewrites: string[] = []
    const wrapper = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }, rewrites),
    )

    pushPageWindow([batch()])
    await nextTick()
    const before = sent.length
    // The bar draws the cross twice, a wide copy and a compact one; either clears.
    const crosses = wrapper.findAll('[data-id="hilos-table-filter-reset"]')
    expect(crosses.length).toBeGreaterThan(0)

    await crosses[0]?.trigger('click')
    await settled()

    expect(sent).toHaveLength(before + 1)
    expect(sent.at(-1)?.filter).toEqual({})
    expect(
      (
        wrapper.find('[data-id="hilos-table-filter-state"]')
          .element as HTMLInputElement
      ).checked,
    ).toBe(false)
    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    expect(
      wrapper.findAll('[data-id="hilos-table-filter-reset"]'),
    ).toHaveLength(0)
  })

  it('a viewer opens the takeout dialog and has nothing to confirm it with', async () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    await nextTick()

    const takeout = wrapper.find<HTMLButtonElement>(
      '[data-id="hilos-rotation-takeout"]',
    )
    expect(takeout.element.disabled).toBe(false)
    await takeout.trigger('click')

    const confirm = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-takeout-confirm"]',
    )
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirm?.click()
    await settled()
    expect(dispatched).toHaveLength(0)

    const close = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-takeout-close"]',
    )
    expect(close).not.toBeNull()
    expect(close?.disabled).toBe(false)
    close?.click()
    await settled()

    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-confirm"]'),
    ).toBeNull()
  })

  it('a viewer opens the withdrawal dialog and has nothing to withdraw with', async () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'taken' }),
    ])
    await nextTick()

    const undo = wrapper.find<HTMLButtonElement>(
      '[data-id="hilos-rotation-undo"]',
    )
    expect(undo.element.disabled).toBe(false)
    await undo.trigger('click')

    const confirm = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-undo-confirm"]',
    )
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirm?.click()
    await settled()
    expect(dispatched).toHaveLength(0)

    const cancel = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-undo-cancel"]',
    )
    expect(cancel).not.toBeNull()
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    await settled()

    expect(
      document.querySelector('[data-id="hilos-rotation-undo-confirm"]'),
    ).toBeNull()
  })

  it('a viewer filters the batches and reads the legend as an admin does', async () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const wrapper = mountPage(connection)
    await nextTick()

    pushHeader(header())
    pushWindow([
      batch({ node: 'standalone', nodeName: null, retentionState: 'kept' }),
    ])
    await nextTick()

    const viewLinks = wrapper.findAll('[data-id="hilos-rotation-view"]')
    expect(viewLinks).toHaveLength(2)
    expect(viewLinks[0]?.element.tagName).toBe('A')
    expect(viewLinks[0]?.text()).toBe('View')
    expect(viewLinks[0]?.attributes('href')).toBe(
      '/hilos/logs/view/standalone/1800000000000',
    )

    const dueSwitch = wrapper.find<HTMLInputElement>(
      '[data-id="hilos-table-filter-state"]',
    )
    expect(dueSwitch.element.disabled).toBe(false)
    await dueSwitch.setValue(true)
    await nextTick()
    expect(dueSwitch.element.checked).toBe(true)

    const legend = wrapper.find<HTMLButtonElement>(
      '[data-id="hilos-rotation-legend"]',
    )
    expect(legend.element.disabled).toBe(false)
    await legend.trigger('click')
    expect(document.body.textContent).toContain('What is in a batch')

    const close = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-legend-close"]',
    )
    expect(close).not.toBeNull()
    expect(close?.disabled).toBe(false)
    close?.click()
    await nextTick()
    expect(document.body.textContent).not.toContain('What is in a batch')
  })

  it('an admin on a node in the mode confirms a takeout as today', async () => {
    bindSession().handshake({ id: 1, admin: true }, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const wrapper = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    await nextTick()

    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')
    const confirm = document.querySelector<HTMLButtonElement>(
      '[data-id="hilos-rotation-takeout-confirm"]',
    )
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(false)
    expect(confirm?.getAttribute('aria-describedby')).toBeNull()

    confirm?.click()
    await settled()

    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_confirm',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
  })
})

describe('HilosLogsRotationsPage dialogs following a batch', () => {
  it('takes the batch into focus, warns when it is protected, and releases focus on close', async () => {
    const { connection, focus, pushWindow, pushFocusedChange } =
      makeConnection()
    const wrapper = mountPage(connection)
    pushWindow([batch({ retentionState: 'due' })])
    await nextTick()

    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')
    expect(focus).toEqual(['node-1:1800000000'])

    pushFocusedChange(batch({ retentionState: 'kept' }))
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-notice"]')
        ?.textContent,
    ).toContain('This batch is protected again')
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="hilos-rotation-takeout-confirm"]',
      )?.disabled,
    ).toBe(true)
    document
      .querySelector<HTMLButtonElement>('[data-id="modal-close"]')
      ?.click()
    await nextTick()
    expect(focus.at(-1)).toBe('')
  })

  it.each([
    [
      'taken',
      batch({ retentionState: 'taken' }),
      'Already recorded as carried off elsewhere.',
    ],
    ['gone', undefined, 'This batch is no longer on the node.'],
  ])('warns when a takeout batch is %s', async (_name, live, message) => {
    const { connection, pushWindow, pushFocusedChange } = makeConnection()
    const wrapper = mountPage(connection)
    pushWindow([batch({ retentionState: 'due' })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')

    pushFocusedChange(live)
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-notice"]')
        ?.textContent,
    ).toContain(message)
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="hilos-rotation-takeout-confirm"]',
      )?.disabled,
    ).toBe(true)
  })

  it('hides the notice while its own confirmation is in flight', async () => {
    const { connection, pushWindow, pushFocusedChange } = makeConnection()
    const { actions } = makeActions()
    const wrapper = mountPage(connection, actions)
    pushWindow([batch({ retentionState: 'due' })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-takeout"]').trigger('click')
    document
      .querySelector<HTMLButtonElement>(
        '[data-id="hilos-rotation-takeout-confirm"]',
      )
      ?.click()
    await nextTick()

    pushFocusedChange(batch({ retentionState: 'taken' }))
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-rotation-takeout-notice"]'),
    ).toBeNull()
  })

  it.each([
    [
      'withdrawn',
      batch({ retentionState: 'due' }),
      'Already withdrawn elsewhere.',
    ],
    ['gone', undefined, 'This batch is no longer on the node.'],
  ])('warns when an acknowledged batch is %s', async (_name, live, message) => {
    const { connection, focus, pushWindow, pushFocusedChange } =
      makeConnection()
    const wrapper = mountPage(connection)
    pushWindow([batch({ retentionState: 'taken' })])
    await nextTick()
    await wrapper.find('[data-id="hilos-rotation-undo"]').trigger('click')
    expect(focus).toEqual(['node-1:1800000000'])

    pushFocusedChange(live)
    await nextTick()
    expect(
      document.querySelector('[data-id="hilos-rotation-undo-notice"]')
        ?.textContent,
    ).toContain(message)
    expect(
      document.querySelector<HTMLButtonElement>(
        '[data-id="hilos-rotation-undo-confirm"]',
      )?.disabled,
    ).toBe(true)
    document
      .querySelector<HTMLButtonElement>('[data-id="modal-close"]')
      ?.click()
    await nextTick()
    expect(focus.at(-1)).toBe('')
  })
})
