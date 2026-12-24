// The Angular peer of vue/src/admin/logs/HilosLogsRotationsPage.test.ts and
// react/test/HilosLogsRotationsPage.test.tsx: the two commands of the rotation
// history screen — carrying a batch off, and taking that word back (HIL-759) —
// plus the fourth batch state the badge has to name (HIL-870).
//
// The withdrawal, the takeout modal's promise, the Files cell, the address
// switch (HIL-903), admin view mode (HIL-1268), and the focused dialog batch
// (HIL-1233) are checked here. The empty states, the other
// filters and the sub-line are the core headless's
// discrimination and are proved once, in the peers; a third copy of them would
// test @hilos/core through three view layers rather than test this view.
//
// The world below — the connection, the action lifecycle and the row on the wire —
// is the React peer's, moved over verbatim: it is written against @hilos/core and
// knows nothing about a view framework. What is Angular's own is the mount
// (TestBed) and the fact that a frame is read by running change detection rather
// than by awaiting a tick.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  bindAdminAccess,
  HIDDEN_VALUE,
  bindSessionScope,
  createSignal,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  ROTATIONS_HEADER_SIGNAL,
  SIGNAL_TYPE_PAGE_RESPONSE,
  ScopeManager,
  type ActionHandle,
  type ActionLifecycle,
  type ActionResult,
  type HilosConnection,
  type HilosLogRotationsHeader,
  type HilosRouter,
  type PageRouteMatch,
  type ProjectSignal,
  type TableViewportDescriptor,
} from '@hilos/core/base'
import { formatMoment } from '@hilos/core/base'
import { afterEach, describe, expect, it } from 'vitest'

import { HilosLogsRotationsPage } from '../src/admin/logs/HilosLogsRotationsPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'
import { bindTestTimeZone } from './timeZoneTestHarness.js'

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
 * @param navigations Collects every address passed to `navigate`.
 * @returns The navigator.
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
  } as unknown as HilosRouter
}

/**
 * A connection stub that hands back the two frames this screen lives on: the
 * page's own header, and the window of the rotations table. The window matters
 * even when it is empty — until one arrives the table is loading.
 *
 * @returns The connection, the descriptors it was sent, and the pushes a case drives it with.
 */
function makeConnection(): {
  connection: HilosConnection
  sent: TableViewportDescriptor[]
  focus: string[]
  pushHeader: (frame: HilosLogRotationsHeader) => void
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
    pushHeader(frame: HilosLogRotationsHeader): void {
      for (const listener of projectListeners) {
        listener({ type: ROTATIONS_HEADER_SIGNAL, data: frame })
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
    pushWindow(rows: Record<string, unknown>[]): void {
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
 * the test: the withdrawal dialog closes on the server's word, so a fake that
 * settled by itself would hide exactly the step under test.
 *
 * @returns The lifecycle to mount with, and the log the assertions read.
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

/**
 * Mount the screen with the router an app provides it with. `context` is a
 * required input, so it holds a value before the first change detection reads it.
 *
 * @param connection The connection the two frames arrive over.
 * @param actions The action lifecycle a dispatch travels through.
 * @param navigator The navigator the app provides the screen with.
 * @returns The mounted fixture.
 */
function mountPage(
  connection: HilosConnection,
  actions: ActionLifecycle = makeActions().actions,
  navigator: HilosRouter = router(),
): ComponentFixture<HilosLogsRotationsPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: navigator }],
  })

  const fixture = TestBed.createComponent(HilosLogsRotationsPage)
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.LOGS_ROTATIONS)
  fixture.componentRef.setInput('context', { connection, scopes, actions })
  fixture.detectChanges()

  return fixture
}

/**
 * Find a node of the mounted screen by its stable test id. The Angular modal
 * renders in place rather than through a portal, so one root covers the screen
 * and its dialogs alike.
 *
 * @param fixture The mounted screen to look inside.
 * @param id The `data-id` the screen renders on the node.
 * @returns The node, or null when this state does not render it.
 */
function byId(
  fixture: ComponentFixture<HilosLogsRotationsPage>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
}

/**
 * Every node of the mounted screen carrying one test id.
 *
 * @param fixture The mounted screen to look inside.
 * @param id The `data-id` the screen renders on the nodes.
 * @returns The nodes, in document order.
 */
function allById(
  fixture: ComponentFixture<HilosLogsRotationsPage>,
  id: string,
): NodeListOf<HTMLElement> {
  return (fixture.nativeElement as HTMLElement).querySelectorAll(
    `[data-id="${id}"]`,
  )
}

/**
 * Click a node the screen is expected to be offering, and render what follows.
 *
 * @param fixture The mounted screen to click inside.
 * @param id The `data-id` the screen renders on the node.
 * @throws Error When this state does not render the node at all.
 */
function clickById(
  fixture: ComponentFixture<HilosLogsRotationsPage>,
  id: string,
): void {
  const node = byId(fixture, id)
  if (node === null) {
    throw new Error(`the screen is not offering a node with data-id="${id}"`)
  }
  node.click()
  fixture.detectChanges()
}

/**
 * Let the microtasks a settled action resolves through run out, then render.
 *
 * @param fixture The mounted screen to flush the render of.
 */
async function settled(
  fixture: ComponentFixture<HilosLogsRotationsPage>,
): Promise<void> {
  for (let tick = 0; tick < 10; tick += 1) {
    await Promise.resolve()
  }
  fixture.detectChanges()
}

/**
 * The text of the whole mounted screen, dialogs included.
 *
 * @param fixture The mounted screen to read.
 * @returns Everything the screen is currently saying.
 */
function screenText(fixture: ComponentFixture<HilosLogsRotationsPage>): string {
  return (fixture.nativeElement as HTMLElement).textContent ?? ''
}

// The admin access a case binds is global to the core, so each binding is let go
// once its case is over.
const releases: (() => void)[] = []

afterEach(() => {
  for (const release of releases.splice(0)) {
    release()
  }
})

/**
 * Bind the session scope and the admin access the way bootHilos does, over
 * handshakes this harness emits.
 *
 * @returns The handshake a case drives the session with.
 */
function bindSession(): {
  handshake: (
    user: { id: number; admin: boolean } | null,
    viewMode: boolean,
  ) => void
} {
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
  it('names the row and takeout dialog while keeping the copy command and confirmation addressed by id', async () => {
    const { connection, pushHeader, pushWindow, sent } = makeConnection()
    const { actions, dispatched } = makeActions()
    const fixture = mountPage(connection, actions)
    const name = '<b>Север & β</b>'
    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: name }] }))
    pushWindow([batch({ nodeName: name, retentionState: 'due' })])
    fixture.detectChanges()
    const root = fixture.nativeElement as HTMLElement
    for (const projection of ['row', 'card']) {
      const row = root.querySelector(
        `[data-id="hilos-table-${projection}-node-1:1800000000"]`,
      )!
      expect(row.textContent).toContain(name)
      expect(row.textContent).toContain('node-1')
      expect(row.querySelector('b')).toBeNull()
    }
    const filter = byId(fixture, 'hilos-table-filter-node')!
    filter
      .querySelector<HTMLButtonElement>('[data-id="hilos-dropdown-toggle"]')!
      .click()
    fixture.detectChanges()
    expect(
      filter
        .querySelector('[data-id="hilos-dropdown-option-0"]')
        ?.textContent?.trim(),
    ).toBe(name + ' (node-1)')
    filter
      .querySelector<HTMLButtonElement>('[data-id="hilos-dropdown-option-0"]')!
      .click()
    fixture.detectChanges()
    expect(sent.at(-1)?.filter).toEqual({ node: 'node-1' })

    clickById(fixture, 'hilos-rotation-takeout')
    const modal = root.querySelector('[data-id="modal"]')!
    expect(modal.querySelector('.modal-title')?.textContent?.trim()).toBe(
      `Carrying off the batch of ${formatMoment(1800000000000, { kind: 'dateTime' })} · ${name} (node-1)`,
    )
    expect(modal.textContent?.replace(/\s+/g, ' ')).toContain(
      `The batch lies on node ${name} (node-1) and only there`,
    )
    expect(modal.querySelector('b')).toBeNull()
    expect(
      byId(fixture, 'hilos-rotation-takeout-path')?.textContent?.trim(),
    ).toBe('node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/')
    expect(
      byId(fixture, 'hilos-rotation-takeout-command')?.textContent?.trim(),
    ).toBe(
      'rsync -a node-1:/var/log/hilos/archive/2027-01-15-08-00-00Z/ ./cold-logs/node-1/2027-01-15-08-00-00Z/',
    )
    clickById(fixture, 'hilos-rotation-takeout-confirm')
    await settled(fixture)
    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_confirm',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
  })

  it('falls back to the id in the node cell and takeout dialog when the name is null', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)
    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([batch({ retentionState: 'due' })])
    fixture.detectChanges()
    const root = fixture.nativeElement as HTMLElement
    expect(
      root
        .querySelector(
          '[data-id="hilos-table-row-node-1:1800000000"] td:nth-child(2)',
        )
        ?.textContent?.trim(),
    ).toBe('node-1')
    clickById(fixture, 'hilos-rotation-takeout')
    const modal = root.querySelector('[data-id="modal"]')!
    expect(modal.querySelector('.modal-title')?.textContent?.trim()).toBe(
      `Carrying off the batch of ${formatMoment(1800000000000, { kind: 'dateTime' })} · node-1`,
    )
    expect(modal.textContent?.replace(/\s+/g, ' ')).toContain(
      'The batch lies on node node-1 and only there',
    )
    expect(modal.textContent).not.toContain('null')
  })

  it('draws each half of a partly hidden rule as its own mark', () => {
    const { connection, pushHeader } = makeConnection()
    const fixture = mountPage(connection)
    pushHeader(
      header({
        rotationCron: HIDDEN_VALUE,
        retentionKeepBatches: HIDDEN_VALUE,
      }),
    )
    fixture.detectChanges()

    const root = fixture.nativeElement as HTMLElement
    expect(root.querySelectorAll('[data-id="hilos-hidden"]')).toHaveLength(2)
    expect(byId(fixture, 'hilos-rotation-rule')?.textContent).not.toContain(
      'Rotates only when the node restarts',
    )
  })

  it("points the Log settings button at the section's own settings screen", () => {
    const { connection } = makeConnection()
    const fixture = mountPage(connection)

    expect(byId(fixture, 'hilos-rotation-settings')?.getAttribute('href')).toBe(
      '/hilos/logs/settings',
    )
  })

  it('opens a kept standalone batch at its node and millisecond source without choosing a stream', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const navigations: string[] = []
    const fixture = mountPage(
      connection,
      makeActions().actions,
      router({}, [], navigations),
    )

    pushHeader(header())
    pushWindow([batch({ rowKey: 'standalone:1800000000', node: 'standalone' })])
    fixture.detectChanges()

    const view = byId(fixture, 'hilos-rotation-view')
    expect(view).toBeInstanceOf(HTMLAnchorElement)
    expect(view?.textContent?.trim()).toBe('View')
    expect(view?.getAttribute('href')).toBe(
      '/hilos/logs/view/standalone/1800000000000',
    )
    expect(navigations).toEqual([])

    const click = new MouseEvent('click', {
      bubbles: true,
      cancelable: true,
      button: 0,
    })
    view?.dispatchEvent(click)

    expect(click.defaultPrevented).toBe(true)
    expect(navigations).toEqual(['/hilos/logs/view/standalone/1800000000000'])
  })

  it('keeps equal batch moments on different nodes distinct and offers View only for kept batches', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )
    pushWindow([
      batch(),
      batch({ rowKey: 'node-2:1800000000', node: 'node-2' }),
      batch({
        rowKey: 'node-1:1800000001',
        batchAt: 1800000001000,
        retentionState: 'due',
      }),
      batch({
        rowKey: 'node-1:1800000002',
        batchAt: 1800000002000,
        retentionState: 'taken',
      }),
    ])
    fixture.detectChanges()

    const paths = Array.from(allById(fixture, 'hilos-rotation-view'), (link) =>
      link.getAttribute('href'),
    )
    expect(new Set(paths)).toEqual(
      new Set([
        '/hilos/logs/view/node-1/1800000000000',
        '/hilos/logs/view/node-2/1800000000000',
      ]),
    )
    expect(byId(fixture, 'hilos-rotation-takeout')).not.toBeNull()
    expect(byId(fixture, 'hilos-rotation-undo')).not.toBeNull()
  })

  it('lets a viewer follow a kept batch without dispatching a write action', () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const navigations: string[] = []
    const fixture = mountPage(connection, actions, router({}, [], navigations))

    pushHeader(header())
    pushWindow([batch()])
    fixture.detectChanges()

    expect(byId(fixture, 'hilos-rotation-view')?.getAttribute('href')).toBe(
      '/hilos/logs/view/node-1/1800000000000',
    )
    clickById(fixture, 'hilos-rotation-view')

    expect(navigations).toEqual(['/hilos/logs/view/node-1/1800000000000'])
    expect(dispatched).toEqual([])
  })

  /**
   * The confirmation is not the end of the batch, and the modal that asks for it
   * has to say so: a promise that nothing will be touched would read as though the
   * click could not be taken back, which is the opposite of what the node does.
   */
  it('reformats an open takeout title without closing the dialog', async () => {
    const timeZone = bindTestTimeZone('UTC')
    releases.push(timeZone.release)
    timeZone.receive('UTC')

    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)
    const batchAt = 1_800_000_000_000

    pushHeader(header())
    pushWindow([batch({ retentionState: 'due', batchAt })])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-takeout')

    const title = (fixture.nativeElement as HTMLElement).querySelector(
      '[data-id="modal"] .modal-title',
    )
    const batchBefore = formatMoment(batchAt, { kind: 'dateTime' }) ?? '—'
    expect(title?.textContent?.trim()).toBe(
      `Carrying off the batch of ${batchBefore} · node-1`,
    )
    expect(screenText(fixture)).toContain('but not straight away')
    expect(screenText(fixture)).not.toContain(
      'until then it will not be touched',
    )

    timeZone.receive('America/Los_Angeles')
    await fixture.whenStable()
    fixture.detectChanges()

    const batchAfter = formatMoment(batchAt, { kind: 'dateTime' }) ?? '—'
    expect(batchAfter).not.toBe(batchBefore)
    expect(
      (fixture.nativeElement as HTMLElement).querySelector(
        '[data-id="modal"] .modal-title',
      ),
    ).toBe(title)
    expect(title?.textContent?.trim()).toBe(
      `Carrying off the batch of ${batchAfter} · node-1`,
    )
    expect(byId(fixture, 'hilos-rotation-takeout-confirm')).not.toBeNull()
  })

  it('keeps the opened remote copy command when the header loses its node list', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-takeout')
    pushHeader(header({ nodes: [] }))
    fixture.detectChanges()

    expect(
      byId(fixture, 'hilos-rotation-takeout-command')?.textContent,
    ).toContain('rsync -a node-1:/var/log/hilos/archive/')
  })

  /**
   * A batch on its way to the archive is a fourth state, and it is the state in
   * which neither action applies: it is not being recommended for carrying off, and
   * nobody has said it was carried off. Reading waits until the batch is whole.
   */
  it('waits at the actual carrying path and offers View when the same row becomes kept', () => {
    const { connection, pushHeader, pushWindow, pushRowUpdated } =
      makeConnection()
    const fixture = mountPage(connection)
    const moving = batch({
      path: 'staging/2027-01-15-08-00-00Z/',
      retentionState: 'carrying',
    })

    pushHeader(header())
    pushWindow([moving])
    fixture.detectChanges()

    const rowId = `hilos-table-row-${String(moving.rowKey)}`
    const row = byId(fixture, rowId)
    expect(row).not.toBeNull()
    expect(row?.textContent).toContain('staging/2027-01-15-08-00-00Z/')
    expect(screenText(fixture)).toContain('Moving to the archive')
    const address = byId(fixture, 'hilos-rotation-moving-address')
    expect(address?.textContent).toContain('going to the archive')
    const decoration = address?.querySelector<HTMLElement>(
      '[aria-hidden="true"]',
    )
    expect(decoration).not.toBeNull()
    expect(decoration?.tabIndex).toBe(-1)
    expect(byId(fixture, 'hilos-rotation-moving-wait')?.textContent).toContain(
      'wait until the move is over',
    )
    expect(allById(fixture, 'hilos-rotation-view')).toHaveLength(0)
    expect(allById(fixture, 'hilos-rotation-takeout')).toHaveLength(0)
    expect(allById(fixture, 'hilos-rotation-undo')).toHaveLength(0)

    pushRowUpdated({
      ...moving,
      path: 'archive/2027-01-15-08-00-00Z/',
      retentionState: 'kept',
    })
    fixture.detectChanges()

    expect(byId(fixture, rowId)).toBe(row)
    expect(row?.textContent).toContain('archive/2027-01-15-08-00-00Z/')
    expect(row?.textContent).not.toContain('staging/')
    expect(allById(fixture, 'hilos-rotation-moving-wait')).toHaveLength(0)
    expect(allById(fixture, 'hilos-rotation-moving-address')).toHaveLength(0)
    expect(byId(fixture, 'hilos-rotation-view')?.getAttribute('href')).toBe(
      '/hilos/logs/view/node-1/1800000000000',
    )
  })

  /**
   * The Files cell names every class of stream in the batch, the daemon's own
   * first, so the counts add up to what the weight beside them is taken over.
   */
  it('shows the four file counts in the Files cell, daemon first', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(header())
    pushWindow([batch()])
    fixture.detectChanges()

    const root = fixture.nativeElement as HTMLElement
    expect(
      root.querySelector('[data-id^="hilos-table-row-"]')?.textContent,
    ).toContain('3 / 12 / 8 / 2')
    expect(
      root.querySelector('[data-id^="hilos-table-card-"]')?.textContent,
    ).toContain('3 / 12 / 8 / 2')
  })

  it('shows the weight in the wide row and in the card, and the bar from the frame', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(header({ nodes: [] }))
    pushWindow([batch()])
    fixture.detectChanges()

    const root = fixture.nativeElement as HTMLElement
    const row = root.querySelector('[data-id^="hilos-table-row-"]')
    const card = root.querySelector('[data-id^="hilos-table-card-"]')
    expect(byId(fixture, 'hilos-table-title')?.textContent?.trim()).toBe(
      'Rotation batches',
    )
    expect(
      (byId(fixture, 'hilos-table-search') as HTMLInputElement).placeholder,
    ).toBe('Search by batch date…')
    expect(byId(fixture, 'hilos-table-filter-node')).toBeNull()
    expect(byId(fixture, 'hilos-table-filter-state')).not.toBeNull()
    expect(row?.textContent).toContain('1.5 GB')
    expect(card?.textContent).toContain('1.5 GB')
    expect(row?.querySelector('.d-lg-none')).toBeNull()
    expect(byId(fixture, 'hilos-table-count')?.textContent).toContain('of 1')

    pushHeader(
      header({
        nodes: [
          { nodeId: 'node-1', nodeName: null },
          { nodeId: 'node-2', nodeName: null },
        ],
      }),
    )
    fixture.detectChanges()

    expect(byId(fixture, 'hilos-table-filter-node')?.textContent).toContain(
      'node-2',
    )
    expect(
      (byId(fixture, 'hilos-table-search') as HTMLInputElement).placeholder,
    ).toBe('Search by batch date or node…')
  })

  it('offers the withdrawal only on a batch somebody said was carried off', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(header())
    pushWindow([
      batch({ rowKey: 'a:1', batchAt: 1000, retentionState: 'kept' }),
      batch({ rowKey: 'a:2', batchAt: 2000, retentionState: 'due' }),
      batch({ rowKey: 'a:3', batchAt: 3000, retentionState: 'taken' }),
    ])
    fixture.detectChanges()

    const root = fixture.nativeElement as HTMLElement
    expect(
      root.querySelectorAll(
        '[data-id^="hilos-table-row-"] [data-id="hilos-rotation-undo"]',
      ),
    ).toHaveLength(1)
    expect(
      root.querySelectorAll(
        '[data-id^="hilos-table-card-"] [data-id="hilos-rotation-undo"]',
      ),
    ).toHaveLength(1)
  })

  /**
   * The deadline is the node's own promise, and the screen has to say it out loud:
   * somebody reading this modal is deciding whether they still have time.
   */
  it('reformats the batch and undo deadline without closing the dialog', async () => {
    const timeZone = bindTestTimeZone('UTC')
    releases.push(timeZone.release)
    timeZone.receive('UTC')

    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)
    const batchAt = 1_800_000_000_000
    const pruneNotBefore = 1_800_086_400_000

    pushHeader(header())
    pushWindow([batch({ retentionState: 'taken', batchAt, pruneNotBefore })])
    fixture.detectChanges()
    const root = fixture.nativeElement as HTMLElement
    const row = root.querySelector('[data-id^="hilos-table-row-"]')
    const rowId = row?.getAttribute('data-id')
    const batchBefore = formatMoment(batchAt, { kind: 'dateTime' }) ?? '—'
    expect(row?.textContent).toContain(batchBefore)

    clickById(fixture, 'hilos-rotation-undo')

    const deadline = byId(fixture, 'hilos-rotation-undo-deadline')
    const deadlineBefore =
      formatMoment(pruneNotBefore, { kind: 'dateTime' }) ?? '—'
    expect(deadline?.textContent?.trim()).toBe(
      `The cleaner may delete this batch after ${deadlineBefore}.`,
    )

    timeZone.receive('America/Los_Angeles')
    await fixture.whenStable()
    fixture.detectChanges()

    const batchAfter = formatMoment(batchAt, { kind: 'dateTime' }) ?? '—'
    const deadlineAfter =
      formatMoment(pruneNotBefore, { kind: 'dateTime' }) ?? '—'
    expect(batchAfter).not.toBe(batchBefore)
    expect(
      root.querySelector('[data-id^="hilos-table-row-"]')?.textContent,
    ).toContain(batchAfter)
    expect(
      root
        .querySelector('[data-id^="hilos-table-row-"]')
        ?.getAttribute('data-id'),
    ).toBe(rowId)
    expect(deadlineAfter).not.toBe(deadlineBefore)
    expect(byId(fixture, 'hilos-rotation-undo-deadline')).toBe(deadline)
    expect(deadline?.textContent?.trim()).toBe(
      `The cleaner may delete this batch after ${deadlineAfter}.`,
    )
    expect(byId(fixture, 'hilos-rotation-undo-cancel')).not.toBeNull()
    expect(byId(fixture, 'hilos-rotation-undo-confirm')).not.toBeNull()
  })

  /**
   * A node whose window is zero told the pruner not to wait, so there is no instant
   * to name — and saying nothing would read as "we do not know" rather than "now".
   */
  it('says the cleaner may come at its next pass when the node will not wait', () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const fixture = mountPage(connection)

    pushHeader(header())
    pushWindow([batch({ retentionState: 'taken', pruneNotBefore: null })])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-undo')

    expect(
      byId(fixture, 'hilos-rotation-undo-deadline')?.textContent,
    ).toContain('as soon as it next runs')
  })

  it("withdraws under its own action name, and closes only on the server's word", async () => {
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const fixture = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'taken' }),
    ])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-undo')
    clickById(fixture, 'hilos-rotation-undo-confirm')
    await settled(fixture)

    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_undo',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
    expect(screenText(fixture)).toContain('Has the batch not been carried off?')

    dispatched[0]?.settle({ action: 'logs_takeout_undo' } as ActionResult)
    await settled(fixture)

    expect(screenText(fixture)).not.toContain(
      'Has the batch not been carried off?',
    )
  })

  it('opens on Awaiting carry-off when entered by the awaiting address', () => {
    const { connection, sent, pushPageWindow } = makeConnection()
    const fixture = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }),
    )

    pushPageWindow([batch()])
    fixture.detectChanges()

    // The page's unfiltered window is not drawn; the table asks for the awaiting one.
    expect(screenText(fixture)).not.toContain('archive/2027-01-15-08-00-00Z/')
    expect(
      (byId(fixture, 'hilos-table-filter-state') as HTMLInputElement).checked,
    ).toBe(true)
    expect(sent[0]?.filter).toEqual({ state: 'due' })
  })

  it('rewrites the address in place when the switch moves to All', () => {
    const { connection } = makeConnection()
    const rewrites: string[] = []
    const fixture = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }, rewrites),
    )

    clickById(fixture, 'hilos-table-filter-state')

    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    expect(
      (byId(fixture, 'hilos-table-filter-state') as HTMLInputElement).checked,
    ).toBe(false)
  })

  it('clears the awaiting switch with the reset cross of a page entered by the awaiting address', async () => {
    const { connection, sent, pushPageWindow } = makeConnection()
    const rewrites: string[] = []
    const fixture = mountPage(
      connection,
      makeActions().actions,
      router({ state: 'due' }, rewrites),
    )

    pushPageWindow([batch()])
    fixture.detectChanges()
    const before = sent.length
    // The bar draws the cross twice, a wide copy and a compact one; either clears.
    expect(allById(fixture, 'hilos-table-filter-reset').length).toBeGreaterThan(
      0,
    )

    clickById(fixture, 'hilos-table-filter-reset')
    await settled(fixture)

    expect(sent).toHaveLength(before + 1)
    expect(sent.at(-1)?.filter).toEqual({})
    expect(
      (byId(fixture, 'hilos-table-filter-state') as HTMLInputElement).checked,
    ).toBe(false)
    expect(rewrites).toEqual(['/hilos/logs/rotations'])
    expect(allById(fixture, 'hilos-table-filter-reset')).toHaveLength(0)
  })

  it('a viewer opens the takeout dialog and has nothing to confirm it with', async () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const fixture = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    fixture.detectChanges()

    const takeout = byId(
      fixture,
      'hilos-rotation-takeout',
    ) as HTMLButtonElement | null
    expect(takeout?.disabled).toBe(false)
    takeout?.click()
    fixture.detectChanges()

    const confirm = byId(
      fixture,
      'hilos-rotation-takeout-confirm',
    ) as HTMLButtonElement | null
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirm?.click()
    await settled(fixture)
    expect(dispatched).toHaveLength(0)

    const close = byId(
      fixture,
      'hilos-rotation-takeout-close',
    ) as HTMLButtonElement | null
    expect(close).not.toBeNull()
    expect(close?.disabled).toBe(false)
    close?.click()
    await settled(fixture)

    expect(byId(fixture, 'hilos-rotation-takeout-confirm')).toBeNull()
  })

  it('a viewer opens the withdrawal dialog and has nothing to withdraw with', async () => {
    bindSession().handshake(null, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const fixture = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'taken' }),
    ])
    fixture.detectChanges()

    const undo = byId(
      fixture,
      'hilos-rotation-undo',
    ) as HTMLButtonElement | null
    expect(undo?.disabled).toBe(false)
    undo?.click()
    fixture.detectChanges()

    const confirm = byId(
      fixture,
      'hilos-rotation-undo-confirm',
    ) as HTMLButtonElement | null
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirm?.click()
    await settled(fixture)
    expect(dispatched).toHaveLength(0)

    const cancel = byId(
      fixture,
      'hilos-rotation-undo-cancel',
    ) as HTMLButtonElement | null
    expect(cancel).not.toBeNull()
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    await settled(fixture)

    expect(byId(fixture, 'hilos-rotation-undo-confirm')).toBeNull()
  })

  it('a viewer filters the batches and reads the legend as an admin does', async () => {
    bindSession().handshake(null, true)
    const { connection } = makeConnection()
    const fixture = mountPage(connection)

    const dueSwitch = byId(
      fixture,
      'hilos-table-filter-state',
    ) as HTMLInputElement | null
    expect(dueSwitch?.disabled).toBe(false)
    dueSwitch?.click()
    fixture.detectChanges()
    expect(dueSwitch?.checked).toBe(true)

    const legend = byId(
      fixture,
      'hilos-rotation-legend',
    ) as HTMLButtonElement | null
    expect(legend?.disabled).toBe(false)
    legend?.click()
    fixture.detectChanges()
    expect(screenText(fixture)).toContain('What is in a batch')

    const close = byId(
      fixture,
      'hilos-rotation-legend-close',
    ) as HTMLButtonElement | null
    expect(close).not.toBeNull()
    expect(close?.disabled).toBe(false)
    close?.click()
    fixture.detectChanges()
    expect(screenText(fixture)).not.toContain('What is in a batch')
  })

  it('an admin on a node in the mode confirms a takeout as today', async () => {
    bindSession().handshake({ id: 1, admin: true }, true)
    const { connection, pushHeader, pushWindow } = makeConnection()
    const { actions, dispatched } = makeActions()
    const fixture = mountPage(connection, actions)

    pushHeader(header({ nodes: [{ nodeId: 'node-1', nodeName: null }] }))
    pushWindow([
      batch({ node: 'node-1', nodeName: null, retentionState: 'due' }),
    ])
    fixture.detectChanges()

    clickById(fixture, 'hilos-rotation-takeout')
    const confirm = byId(
      fixture,
      'hilos-rotation-takeout-confirm',
    ) as HTMLButtonElement | null
    expect(confirm).not.toBeNull()
    expect(confirm?.disabled).toBe(false)
    expect(confirm?.getAttribute('aria-describedby')).toBeNull()

    confirm?.click()
    await settled(fixture)

    expect(dispatched).toMatchObject([
      {
        action: 'logs_takeout_confirm',
        payload: { nodeId: 'node-1', batchTimestamp: 1800000000000 },
      },
    ])
  })
})

describe('HilosLogsRotationsPage dialogs following a batch', () => {
  it('focuses the batch, warns when protected, and releases focus on close', () => {
    const { connection, focus, pushWindow, pushFocusedChange } =
      makeConnection()
    const fixture = mountPage(connection)
    pushWindow([batch({ retentionState: 'due' })])
    fixture.detectChanges()

    clickById(fixture, 'hilos-rotation-takeout')
    expect(focus).toEqual(['node-1:1800000000'])
    pushFocusedChange(batch({ retentionState: 'kept' }))
    fixture.detectChanges()
    expect(
      byId(fixture, 'hilos-rotation-takeout-notice')?.textContent,
    ).toContain('This batch is protected again')
    expect(
      (byId(fixture, 'hilos-rotation-takeout-confirm') as HTMLButtonElement)
        .disabled,
    ).toBe(true)

    clickById(fixture, 'modal-close')
    expect(focus.at(-1)).toBe('')
  })

  it.each([
    [
      'taken',
      batch({ retentionState: 'taken' }),
      'Already recorded as carried off elsewhere.',
    ],
    ['gone', undefined, 'This batch is no longer on the node.'],
  ])('warns when a takeout batch is %s', (_name, live, message) => {
    const { connection, pushWindow, pushFocusedChange } = makeConnection()
    const fixture = mountPage(connection)
    pushWindow([batch({ retentionState: 'due' })])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-takeout')

    pushFocusedChange(live)
    fixture.detectChanges()
    expect(
      byId(fixture, 'hilos-rotation-takeout-notice')?.textContent,
    ).toContain(message)
    expect(
      (byId(fixture, 'hilos-rotation-takeout-confirm') as HTMLButtonElement)
        .disabled,
    ).toBe(true)
  })

  it('hides its own change while confirmation is in flight', () => {
    const { connection, pushWindow, pushFocusedChange } = makeConnection()
    const { actions } = makeActions()
    const fixture = mountPage(connection, actions)
    pushWindow([batch({ retentionState: 'due' })])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-takeout')
    clickById(fixture, 'hilos-rotation-takeout-confirm')

    pushFocusedChange(batch({ retentionState: 'taken' }))
    fixture.detectChanges()
    expect(byId(fixture, 'hilos-rotation-takeout-notice')).toBeNull()
  })

  it.each([
    [
      'withdrawn',
      batch({ retentionState: 'due' }),
      'Already withdrawn elsewhere.',
    ],
    ['gone', undefined, 'This batch is no longer on the node.'],
  ])('warns when an acknowledged batch is %s', (_name, live, message) => {
    const { connection, focus, pushWindow, pushFocusedChange } =
      makeConnection()
    const fixture = mountPage(connection)
    pushWindow([batch({ retentionState: 'taken' })])
    fixture.detectChanges()
    clickById(fixture, 'hilos-rotation-undo')
    expect(focus).toEqual(['node-1:1800000000'])

    pushFocusedChange(live)
    fixture.detectChanges()
    expect(byId(fixture, 'hilos-rotation-undo-notice')?.textContent).toContain(
      message,
    )
    expect(
      (byId(fixture, 'hilos-rotation-undo-confirm') as HTMLButtonElement)
        .disabled,
    ).toBe(true)
    clickById(fixture, 'modal-close')
    expect(focus.at(-1)).toBe('')
  })
})
