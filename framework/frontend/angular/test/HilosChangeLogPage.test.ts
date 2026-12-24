// The Angular peer of vue/src/admin/changeLog/HilosChangeLogPage.test.ts and
// react/test/HilosChangeLogPage.test.tsx, under the same case names and over the
// same fixtures: the tiles and the feed filter, the two empty feeds, the feed
// cells and the viewer's hidden names, and the receipt modal driven through the
// real tracked lifecycle — opening, paging, Retry, and the three closes of the
// one shared read. The StrictMode case of React has no Angular counterpart: no
// effect runs twice over the same reader here.
import { Component, signal } from '@angular/core'
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import { By } from '@angular/platform-browser'
import {
  ActionLifecycle,
  HIDDEN_VALUE,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  SIGNAL_HANDSHAKE_RESPONSE,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  hilosToasts,
  ingest,
  type ActionErrorSignal,
  type ActionLifecycleSource,
  type ActionSuccessSignal,
  type ConnectionState,
  type HilosConnection,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
  type TableViewportController,
  type ProjectSignal,
} from '@hilos/core/base'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  CHANGE_LOG_RETENTION_SET_ACTION,
  type HilosChangeLogContext,
  type HilosChangeLogOverview,
  type HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'
import { createTableWindowServer } from '@hilos/core/testing'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { HilosChangeLogPage } from '../src/admin/changeLog/HilosChangeLogPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'
import { bindTestTimeZone } from './timeZoneTestHarness.js'

const TABLE = 'hilosChangeLogFeed'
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
const RETAINED: HilosChangeLogOverview = {
  ...OVERVIEW,
  retentionMonths: 6,
  retentionPreview: [
    { months: 3, batches: 4, newestMonth: '2026-08' },
    { months: 6, batches: 1, newestMonth: '2026-05' },
    { months: 12, batches: 0, newestMonth: null },
    { months: 24, batches: 0, newestMonth: null },
    { months: 60, batches: 0, newestMonth: null },
  ],
}
const ARCHIVE_PATH = '/hilos/change-log/archive'

function identityWithTabs(
  pageTabs: HilosPageIdentity['pageTabs'],
): HilosPageIdentity {
  return {
    label: 'Overview',
    lead: '',
    breadcrumb: [],
    children: [],
    pageHeadOwner: {
      page: HilosPages.CHANGE_LOG,
      label: 'Change Log',
      lead: 'Who changed what in the tracked tables, and through which action.',
      icon: 'bi-clock-history',
    },
    pageTabs,
  }
}

function element(id: string, root: ParentNode = document): HTMLElement {
  const found = root.querySelector(`[data-id="${id}"]`)
  expect(found).not.toBeNull()
  return found as HTMLElement
}

/**
 * What a node says, with the layout whitespace of the template folded to the one
 * space a browser draws.
 *
 * @param node The node to read.
 */
function said(node: Element): string {
  return (node.textContent ?? '').replace(/\s+/g, ' ')
}

/**
 * The page's parent, which drops it the way the page outlet does: the page is
 * destroyed and its DOM goes with it, which a destroyed root fixture keeps.
 */
@Component({
  selector: 'test-change-log-host',
  imports: [HilosChangeLogPage],
  template: `
    @if (shown()) {
      <hilos-change-log-page [context]="context" />
    }
  `,
})
class PageHost {
  readonly shown = signal(true)
  context!: HilosChangeLogContext
}

// The host of the current case; one page is mounted per case.
let fixture: ComponentFixture<PageHost>
const releases: (() => void)[] = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
  vi.restoreAllMocks()
})

/** Let a settled action and the page's own re-render reach the document. */
async function settle(): Promise<void> {
  // The tracked lifecycle settles through promises outside Angular's pending
  // tasks: let them run before waiting on the render they schedule.
  await new Promise((resolve) => setTimeout(resolve))
  await fixture.whenStable()
  fixture.detectChanges()
}

function router(tablesBuilt = false) {
  const identity = createSignal<HilosPageIdentity | undefined>(undefined)
  const leaves = new Set<() => void>()
  const value: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.CHANGE_LOG,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: identity,
    dashboardSections: createSignal(undefined),
    resolvePath: (page) => {
      if (page === HilosPages.CHANGE_LOG_FEED) return '/hilos/change-log/feed'
      if (page === HilosPages.CHANGE_LOG_ARCHIVE) return ARCHIVE_PATH
      if (tablesBuilt && page === HilosPages.CHANGE_LOG_TABLES) {
        return '/hilos/change-log/tables'
      }
      return undefined
    },
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: (listener) => {
      leaves.add(listener)
      return () => leaves.delete(listener)
    },
    navigate: vi.fn(),
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
  return {
    value,
    identity,
    leaves,
    leave: () => leaves.forEach((listener) => listener()),
  }
}

interface Events {
  actionSuccess: ActionSuccessSignal
  actionError: ActionErrorSignal
  state: ConnectionState
}

/** Exercise the real tracked lifecycle, including its parser, correlation and failures. */
class Source implements ActionLifecycleSource {
  connected = true
  readonly sent: { action: string; data: unknown; requestId?: string }[] = []
  private readonly listeners: {
    [E in keyof Events]: ((payload: Events[E]) => void)[]
  } = { actionSuccess: [], actionError: [], state: [] }

  sendAction(action: string, data: unknown, requestId?: string): boolean {
    this.sent.push({ action, data, requestId })
    return this.connected
  }

  on<E extends keyof Events>(
    event: E,
    listener: (payload: Events[E]) => void,
  ): () => void {
    this.listeners[event].push(listener)
    return () => {
      const index = this.listeners[event].indexOf(listener)
      if (index !== -1) this.listeners[event].splice(index, 1)
    }
  }

  success(index: number, message: string): void {
    const request = this.sent[index]!
    for (const listener of this.listeners.actionSuccess) {
      listener({
        kind: 'actionSuccess',
        action: request.action,
        requestId: request.requestId,
        reply: undefined,
        message,
        envelope: { type: 'action_success', data: {} },
      })
    }
  }

  fail(index: number, reason = 'Could not read the journal'): void {
    const request = this.sent[index]!
    for (const listener of this.listeners.actionError) {
      listener({
        kind: 'actionError',
        action: request.action,
        requestId: request.requestId,
        reason,
        errorCode: undefined,
        errorType: undefined,
        errorDetail: undefined,
        envelope: { type: 'action_error', data: {} },
      })
    }
  }

  state(state: ConnectionState): void {
    this.connected = state === 'connected'
    for (const listener of this.listeners.state) listener(state)
  }
}

type WindowListener = (signal: { data: Record<string, unknown> }) => void

function harness(
  overview: HilosChangeLogOverview | null = OVERVIEW,
  rows: Array<{ rowKey: string; slots: Record<string, unknown> }> = [],
) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG)
  function answer(snapshot: HilosChangeLogOverview): void {
    ingest(scope, { data: { [CHANGE_LOG_OVERVIEW_SECTION]: snapshot } })
  }
  if (overview !== null) answer(overview)
  const listeners = new Set<WindowListener>()
  const registered = new Set<string>()
  // The overview holds no table, and the cases prove it takes no window.
  const windows = createTableWindowServer({ page: HilosPages.CHANGE_LOG })
  const connection = {
    registerTableWindow: vi.fn(
      (key: string, controller: TableViewportController<unknown>): void => {
        registered.add(key)
        windows.connection.registerTableWindow(key, controller)
      },
    ),
    unregisterTableWindow: vi.fn(
      (key: string, controller?: TableViewportController<unknown>): void => {
        registered.delete(key)
        windows.connection.unregisterTableWindow(key, controller)
      },
    ),
    tableWindowDescriptors: windows.connection.tableWindowDescriptors,
    sendTableViewport: vi.fn(windows.connection.sendTableViewport),
    sendTableRendered(): boolean {
      return true
    },
    on(event: string, listener: WindowListener): () => void {
      const stopWindows = windows.connection.on(event, listener)
      if (event === 'tableWindow') listeners.add(listener)
      return () => {
        stopWindows()
        listeners.delete(listener)
      }
    },
  }
  const source = new Source()
  const actions = new ActionLifecycle(source)
  const context: HilosChangeLogReceiptContext = {
    connection:
      connection as unknown as HilosChangeLogReceiptContext['connection'],
    scopes,
    actions,
  }
  function pushWindow(nextRows = rows) {
    windows.tables[TABLE] = { rows: nextRows, limit: 25 }
    windows.snapshot(TABLE)
  }
  return {
    context,
    scope,
    connection,
    answer,
    pushWindow,
    source,
    listeners,
    registered,
  }
}

/**
 * Mount the page inside a navigator and answer its feed window.
 *
 * @param h The harness whose context the page is mounted with.
 * @param tablesBuilt Whether the Tracked tables page has an address.
 * @param r The navigator the page reads.
 */
async function mountPage(
  h: Pick<ReturnType<typeof harness>, 'pushWindow'> & {
    context: HilosChangeLogContext
  },
  tablesBuilt = false,
  r = router(tablesBuilt),
): Promise<void> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: r.value }],
  })
  fixture = TestBed.createComponent(PageHost)
  fixture.componentInstance.context = h.context
  fixture.detectChanges()
  h.pushWindow()
  await settle()
}

/** Drop the page from its parent and let the removal render. */
async function unmount(): Promise<void> {
  fixture.componentInstance.shown.set(false)
  await settle()
}

function withArchive(r: ReturnType<typeof router>) {
  r.identity.set(
    identityWithTabs([
      { page: HilosPages.CHANGE_LOG, label: 'Overview' },
      { page: HilosPages.CHANGE_LOG_ARCHIVE, label: 'Archive' },
    ]),
  )
  return r
}

function bindViewerMode(scopes: ScopeManager): (admin: boolean) => void {
  const listeners = new Set<(signal: ProjectSignal) => void>()
  const connection = {
    on(event: string, listener: (signal: ProjectSignal) => void) {
      if (event === 'projectSignal') listeners.add(listener)
      return () => listeners.delete(listener)
    },
  } as unknown as HilosConnection
  bindSessionScope(connection, scopes)
  releases.push(bindAdminAccess(scopes))
  return (admin) => {
    for (const listener of listeners) {
      listener({
        type: SIGNAL_HANDSHAKE_RESPONSE,
        data: {
          entities: { currentUser: { id: 1, name: 'Kim', admin } },
          data: { adminViewMode: true },
        },
      } as ProjectSignal)
    }
  }
}

function retentionOption(months: number): HTMLInputElement {
  return element(
    `hilos-change-log-retention-option-${months}`,
  ) as HTMLInputElement
}

function saveButton(): HTMLButtonElement {
  return element('hilos-change-log-retention-save') as HTMLButtonElement
}

async function openRetention(): Promise<HTMLElement> {
  const opener = element('hilos-change-log-retention-edit')
  opener.focus()
  opener.click()
  await settle()
  return element('modal')
}

function submitRetention(modal: HTMLElement): void {
  modal
    .querySelector('form')
    ?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
}

describe('HilosChangeLogPage', () => {
  it('links the journal, archive, and tracked tiles to the pages named in the current answer', async () => {
    const h = harness()
    const r = router(true)
    await mountPage(h, true, r)
    r.identity.set(
      identityWithTabs([
        { page: HilosPages.CHANGE_LOG, label: 'Overview' },
        { page: HilosPages.CHANGE_LOG_FEED, label: 'Feed' },
        { page: HilosPages.CHANGE_LOG_ARCHIVE, label: 'Archive' },
        { page: HilosPages.CHANGE_LOG_TABLES, label: 'Tracked tables' },
      ]),
    )
    await settle()

    expect(element('hilos-change-log-link-feed').tagName).toBe('A')
    expect(element('hilos-change-log-link-feed').getAttribute('href')).toBe(
      '/hilos/change-log/feed',
    )
    expect(element('hilos-change-log-link-tables').tagName).toBe('A')
    expect(element('hilos-change-log-link-tables').getAttribute('href')).toBe(
      '/hilos/change-log/tables',
    )
    const archive = element('hilos-change-log-link-archive')
    expect(archive.tagName).toBe('A')
    expect(archive.getAttribute('href')).toBe(ARCHIVE_PATH)
    archive.click()
    expect(r.value.navigate).toHaveBeenCalledWith(ARCHIVE_PATH)
    expect(element('hilos-change-log-tile-journal').textContent?.trim()).toBe(
      '12',
    )
    expect(element('hilos-change-log-tile-tracked').textContent?.trim()).toBe(
      '2 of 32',
    )
  })

  it('reacts when the answer removes a tab and leaves that tile noninteractive', async () => {
    const h = harness()
    const r = router(true)
    await mountPage(h, true, r)
    r.identity.set(
      identityWithTabs([
        { page: HilosPages.CHANGE_LOG, label: 'Overview' },
        { page: HilosPages.CHANGE_LOG_FEED, label: 'Feed' },
        { page: HilosPages.CHANGE_LOG_ARCHIVE, label: 'Archive' },
        { page: HilosPages.CHANGE_LOG_TABLES, label: 'Tracked tables' },
      ]),
    )
    await settle()
    expect(element('hilos-change-log-link-archive').getAttribute('href')).toBe(
      ARCHIVE_PATH,
    )

    r.identity.set(
      identityWithTabs([
        { page: HilosPages.CHANGE_LOG, label: 'Overview' },
        { page: HilosPages.CHANGE_LOG_FEED, label: 'Feed' },
      ]),
    )
    await settle()
    expect(element('hilos-change-log-link-feed').tagName).toBe('A')
    expect(
      document.querySelector('[data-id="hilos-change-log-link-archive"]'),
    ).toBeNull()
    expect(element('hilos-change-log-tile-archive').closest('a')).toBeNull()
    expect(
      document.querySelector('[data-id="hilos-change-log-link-tables"]'),
    ).toBeNull()
    const tiles = document.querySelectorAll(
      '[data-id="hilos-change-log-tile-tracked"]',
    )
    expect(tiles).toHaveLength(1)
    expect(tiles[0]?.closest('a')).toBeNull()

    r.identity.set(
      identityWithTabs([{ page: HilosPages.CHANGE_LOG, label: 'Overview' }]),
    )
    await settle()
    expect(
      document.querySelector('[data-id="hilos-change-log-link-feed"]'),
    ).toBeNull()
    expect(
      document.querySelector('[data-id="hilos-change-log-link-tables"]'),
    ).toBeNull()
    expect(
      document
        .querySelector('[data-id="hilos-change-log-tile-journal"]')
        ?.closest('a'),
    ).toBeNull()
  })

  it('draws the page snapshot and offers its table names in the feed filter', async () => {
    const h = harness()
    await mountPage(h)
    expect(
      document
        .querySelector('[data-id="hilos-change-log-tile-journal"]')
        ?.textContent?.trim(),
    ).toBe('12')
    expect(
      document
        .querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.textContent?.trim(),
    ).toBe('2 of 32')
    expect(document.body.textContent).toContain('since September 2026')

    expect(
      document.querySelector('[data-id="hilos-change-log-feed-empty"]'),
    ).toBeNull()
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('keeps archive batches visible under indefinite retention', async () => {
    const h = harness({ ...OVERVIEW, archive: ARCHIVE, retentionMonths: 0 })
    await mountPage(h, false, withArchive(router()))
    const link = element('hilos-change-log-link-archive')
    expect(link.getAttribute('aria-label')).toBe('In archive')
    expect(link.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(said(element('hilos-change-log-tile-archive', link)).trim()).toBe(
      '2 batches',
    )
    expect(said(link)).toContain(
      'Database weight: 2.0 KB · since September 2025',
    )
    expect(said(link)).toContain('Files: 1.0 KB')
    expect(
      [...document.querySelectorAll('h2')].map((node) => said(node).trim()),
    ).toContain('Database retention')
    expect(said(element('hilos-change-log-retention-rule')).trim()).toBe(
      'Keep forever',
    )
  })

  it('reads the live overview and retention rule with the original context', async () => {
    const h = harness(RETAINED)
    const { connection, scopes } = h.context
    await mountPage({ ...h, context: { connection, scopes } })
    expect(said(element('hilos-change-log-tile-journal')).trim()).toBe('12')
    expect(said(element('hilos-change-log-retention-rule')).trim()).toBe(
      'Keep in the database for 6 months; older batches go to the archive',
    )
    expect(
      document.querySelector('[data-id="hilos-change-log-retention-edit"]'),
    ).toBeNull()
    expect(document.querySelector('hilos-modal')).toBeNull()

    h.answer({ ...RETAINED, retentionMonths: 0 })
    await settle()
    expect(said(element('hilos-change-log-retention-rule')).trim()).toBe(
      'Keep forever',
    )
    expect(h.source.sent).toEqual([])
  })

  it('links an empty archive independently of its finite retention', async () => {
    const h = harness({
      ...OVERVIEW,
      archive: {
        batchCount: 0,
        databaseBytes: 0,
        fileBytes: null,
        oldestMonth: null,
      },
      retentionMonths: 6,
    })
    await mountPage(h, false, withArchive(router()))
    const link = element('hilos-change-log-link-archive')
    expect(said(element('hilos-change-log-tile-archive', link)).trim()).toBe(
      'Empty',
    )
    expect(said(link)).not.toContain('Database weight:')
    expect(said(link)).not.toContain('Files:')
    expect(said(element('hilos-change-log-retention-rule')).trim()).toBe(
      'Keep in the database for 6 months; older batches go to the archive',
    )
  })

  it('shows public figures and the Archive link when the live retention answer is hidden', async () => {
    const h = harness(null)
    await mountPage(h, false, withArchive(router()))
    h.answer({ ...OVERVIEW, archive: ARCHIVE, retentionMonths: HIDDEN_VALUE })
    await settle()

    expect(said(element('hilos-change-log-tile-journal')).trim()).toBe('12')
    expect(said(element('hilos-change-log-tile-tracked')).trim()).toBe(
      '2 of 32',
    )
    const link = element('hilos-change-log-link-archive')
    expect(link.getAttribute('href')).toBe(ARCHIVE_PATH)
    expect(said(element('hilos-change-log-tile-archive', link)).trim()).toBe(
      '2 batches',
    )
    const rule = element('hilos-change-log-retention-rule')
    expect(said(element('hilos-hidden', rule)).trim()).toBe('Hidden')
  })

  it('updates the live archive and rule without moving focus', async () => {
    const h = harness(null)
    const r = withArchive(router())
    await mountPage(h, false, r)
    const link = element('hilos-change-log-link-archive')
    const count = element('hilos-change-log-tile-archive', link)
    const rule = element('hilos-change-log-retention-rule')
    expect(said(count).trim()).toBe('—')
    expect(said(rule).trim()).toBe('—')
    expect(
      element('hilos-change-log-retention-edit').matches(':disabled'),
    ).toBe(true)
    link.focus()

    h.answer({ ...OVERVIEW, archive: ARCHIVE, retentionMonths: 0 })
    await settle()
    expect(said(count).trim()).toBe('2 batches')
    expect(said(rule).trim()).toBe('Keep forever')

    h.answer({
      ...OVERVIEW,
      archive: {
        batchCount: 3,
        databaseBytes: 4096,
        fileBytes: null,
        oldestMonth: '2025-08',
      },
      retentionMonths: 24,
    })
    await settle()
    expect(said(count).trim()).toBe('3 batches')
    expect(said(link)).toContain('Database weight: 4.0 KB · since August 2025')
    expect(said(link)).toContain('Files: —')
    expect(said(rule).trim()).toBe(
      'Keep in the database for 2 years; older batches go to the archive',
    )
    expect(document.activeElement).toBe(link)
    expect(r.value.navigate).not.toHaveBeenCalled()
  })

  it('reformats the journal note from the live reader zone with an empty feed', async () => {
    const timeZone = bindTestTimeZone('UTC')
    releases.push(timeZone.release)
    timeZone.receive('UTC')
    const overview = { ...OVERVIEW, oldestAt: '2026-01-31T22:30:00Z' }
    const h = harness(overview)
    const r = router()
    const pushWindow = vi.spyOn(h, 'pushWindow')
    await mountPage(h, false, r)

    const page = fixture.debugElement.query(By.directive(HilosChangeLogPage))
      .componentInstance as HilosChangeLogPage
    const tile = element('hilos-change-log-tile-journal')
    const note = tile.nextElementSibling!
    const section = h.context.scopes.pageDataSignal(CHANGE_LOG_OVERVIEW_SECTION)
    const snapshot = section.get()
    const identity = r.identity.get()
    const viewportRequests = h.connection.sendTableViewport.mock.calls.length
    expect(said(note).trim()).toBe('2.0 KB · since January 2026')

    for (const [zone, expected] of [
      ['Europe/Kyiv', '2.0 KB · since February 2026'],
      [null, '2.0 KB · since January 2026'],
    ] as const) {
      timeZone.receive(zone)
      await fixture.whenStable()
      // Check the parent only: an unmarked OnPush page must stay skipped.
      fixture.detectChanges()
      expect(said(note).trim()).toBe(expected)
      expect(element('hilos-change-log-tile-journal')).toBe(tile)
      expect(tile.nextElementSibling).toBe(note)
      expect(
        fixture.debugElement.query(By.directive(HilosChangeLogPage))
          .componentInstance,
      ).toBe(page)
      expect(page.context()).toBe(h.context)
      expect(section.get()).toBe(snapshot)
      expect(r.identity.get()).toBe(identity)
      expect(document.querySelector('[data-id="modal"]')).toBeNull()
      expect(h.source.sent).toEqual([])
      expect(pushWindow).toHaveBeenCalledTimes(1)
      expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
      expect(h.connection.unregisterTableWindow).not.toHaveBeenCalled()
      expect(h.connection.sendTableViewport).toHaveBeenCalledTimes(
        viewportRequests,
      )
    }

    await unmount()
    expect(h.registered.size).toBe(0)
    expect(h.listeners.size).toBe(0)
    expect(r.leaves.size).toBe(0)
    expect(timeZone.listenerCount()).toBe(2)
    timeZone.release()
    expect(timeZone.listenerCount()).toBe(0)
  })

  it('offers the table names of a later page answer in the feed filter', async () => {
    const h = harness()
    await mountPage(h)
    h.scope.data.set(CHANGE_LOG_OVERVIEW_SECTION, {
      ...OVERVIEW,
      journaledTables: ['bot', 'hilos_user', 'poll'],
      liveTables: 33,
    })
    await settle()
    expect(
      document
        .querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.textContent?.trim(),
    ).toBe('3 of 33')
  })
})

describe('overview isolation', () => {
  it('keeps schema figures without a reader or feed', async () => {
    await mountPage(harness())
    expect(
      document.querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.textContent,
    ).toContain('2 of 32')
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })
})

describe('HilosChangeLogPage retention window', () => {
  it('opens on the current term and closes an unchanged form without a write', async () => {
    const h = harness(RETAINED)
    await mountPage(h)
    const modal = await openRetention()

    expect(modal.getAttribute('aria-label')).toBe(
      'How long to keep the journal in the database',
    )
    expect(said(modal)).toContain(
      'Journal entries older than this term leave the database for the archive at night',
    )
    expect(said(element('hilos-change-log-retention-current')).trim()).toBe(
      'Currently: 6 months',
    )
    expect(
      [0, 3, 6, 12, 24, 60].map((months) => retentionOption(months).checked),
    ).toEqual([false, false, true, false, false, false])
    expect(
      retentionOption(6)
        .closest('fieldset')
        ?.querySelector('legend')
        ?.textContent?.trim(),
    ).toBe('How long to keep the journal in the database')
    const save = saveButton()
    expect(save.disabled).toBe(false)

    save.focus()
    save.click()
    await settle()
    expect(h.source.sent).toEqual([])
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
    expect(document.activeElement).toBe(
      element('hilos-change-log-retention-edit'),
    )
  })

  it('uses the server preview for the chosen term', async () => {
    await mountPage(harness(RETAINED))
    await openRetention()
    const notice = element('hilos-change-log-retention-notice')
    expect(said(notice).trim()).toBe(
      'Tonight 1 batch will leave for the archive: May 2026. It will not be in the feed or table history until you bring it back.',
    )
    expect(notice.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(notice.closest('[role="status"]')).not.toBeNull()

    for (const [months, expected] of [
      [
        3,
        'Tonight 4 batches will leave for the archive: August 2026 and older. They will not be in the feed or table history until you bring the one you need back.',
      ],
      [
        12,
        'Nothing leaves for the archive tonight: no month is older than this term.',
      ],
      [
        0,
        'Back to forever, the batches in the archive stay there: they do not return on their own, and you bring back the one you need from its row.',
      ],
    ] as const) {
      retentionOption(months).click()
      await settle()
      expect(said(element('hilos-change-log-retention-notice')).trim()).toBe(
        expected,
      )
    }
  })

  it('locks while saving, closes on success, and shows the server toast', async () => {
    const h = harness(RETAINED)
    await mountPage(h)
    const modal = await openRetention()
    retentionOption(24).click()
    await settle()
    saveButton().click()
    await settle()
    expect(h.source.sent).toEqual([
      {
        action: CHANGE_LOG_RETENTION_SET_ACTION,
        data: { retentionMonths: 24 },
        requestId: expect.any(String),
      },
    ])
    expect(element('modal')).toBe(modal)
    expect(saveButton().getAttribute('aria-busy')).toBe('true')
    expect(retentionOption(24).matches(':disabled')).toBe(true)
    saveButton().click()
    submitRetention(modal)
    expect(h.source.sent).toHaveLength(1)

    const message = 'Rule saved — the transfer runs tonight.'
    h.source.success(0, message)
    await settle()
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
    expect(document.activeElement).toBe(
      element('hilos-change-log-retention-edit'),
    )
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message, severity: 'success' },
    ])
  })

  it('keeps the draft and the server refusal in the open window', async () => {
    const h = harness(RETAINED)
    await mountPage(h)
    const modal = await openRetention()
    retentionOption(3).click()
    await settle()
    saveButton().click()
    const reason = 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months'
    h.source.fail(0, reason)
    await settle()

    expect(h.source.sent).toHaveLength(1)
    expect(element('modal')).toBe(modal)
    expect(said(modal)).toContain(reason)
    expect(retentionOption(3).checked).toBe(true)
    expect(saveButton().disabled).toBe(false)
  })

  it('lets a viewer open the hidden rule and describes the disabled Save', async () => {
    const h = harness({ ...RETAINED, retentionMonths: HIDDEN_VALUE })
    bindViewerMode(h.context.scopes)(false)
    await mountPage(h)
    expect(
      element('hilos-change-log-retention-edit').matches(':disabled'),
    ).toBe(false)
    const modal = await openRetention()

    expect(modal.querySelector('input[type="radio"]')).toBeNull()
    expect(said(element('hilos-hidden', modal)).trim()).toBe('Hidden')
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    saveButton().click()
    submitRetention(modal)
    await settle()
    expect(h.source.sent).toEqual([])
  })

  it('keeps the draft and moves focus off Save when a live answer conflicts', async () => {
    const h = harness(RETAINED)
    await mountPage(h)
    const modal = await openRetention()
    retentionOption(3).click()
    await settle()
    saveButton().focus()

    h.answer({ ...RETAINED, retentionMonths: 12 })
    await settle()
    expect(said(element('hilos-change-log-retention-current')).trim()).toBe(
      'Currently: 1 year',
    )
    expect(said(element('hilos-change-log-retention-conflict'))).toContain(
      'Changed elsewhere',
    )
    expect(retentionOption(3).checked).toBe(true)
    expect(saveButton().disabled).toBe(true)
    expect(document.activeElement?.textContent?.trim()).toBe('Cancel')
    submitRetention(modal)
    expect(h.source.sent).toEqual([])

    element('conflict-accept-theirs').click()
    await settle()
    expect(retentionOption(12).checked).toBe(true)
    expect(saveButton().disabled).toBe(false)
    await unmount()
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })
})
