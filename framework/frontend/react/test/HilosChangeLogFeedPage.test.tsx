import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import {
  type TableViewportController,
  ActionLifecycle,
  HilosPages,
  ScopeManager,
  createSignal,
} from '@hilos/core/base'
import {
  CHANGE_LOG_OVERVIEW_SECTION,
  HILOS_CHANGE_LOG_ENTRY_READ,
  HILOS_CHANGE_LOG_RECEIPT_READ,
} from '@hilos/core/admin/change-log'
import type {
  ActionErrorSignal,
  ActionLifecycleSource,
  ActionSuccessSignal,
  ConnectionState,
  HilosPageIdentity,
  HilosRouter,
  PageRouteMatch,
} from '@hilos/core/base'
import type {
  HilosChangeLogEntry,
  HilosChangeLogOverview,
  HilosChangeLogReceiptContext,
  HilosChangeLogReceiptHeader,
} from '@hilos/core/admin/change-log'

import { HilosChangeLogFeedPage } from '../src/admin/changeLog/HilosChangeLogFeedPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

const TABLE = 'hilosChangeLogFeed'
const OVERVIEW: HilosChangeLogOverview = {
  journalEntries: 12,
  journalBytes: 2048,
  oldestAt: '2026-09-01T10:00:00.000Z',
  journaledTables: ['bot', 'hilos_user'],
  liveTables: 32,
}
const SECTION_IDENTITY: HilosPageIdentity = {
  label: 'Feed',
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

function header(
  overrides: Partial<HilosChangeLogReceiptHeader> = {},
): HilosChangeLogReceiptHeader {
  return {
    receiptId: 7,
    createdAt: '2026-10-09T10:11:12.123Z',
    actorId: 3,
    actorLabel: 'Ada',
    actorDeleted: false,
    subjectId: 4,
    subjectLabel: 'Bea',
    subjectDeleted: false,
    sessionId: 5,
    channel: 'web',
    source: 'hilos_app_bots',
    action: 'bot.update',
    agent: 'library',
    entryCount: 1,
    ...overrides,
  }
}

function entry(entryId = 11): HilosChangeLogEntry {
  return {
    entryId,
    receiptId: 7,
    archivedReceiptMonth: null,
    createdAt: '2026-10-09T10:11:12.123Z',
    table: 'bot',
    recordKey: [3],
    mutation: 'update',
    changes: [],
  }
}

function element(id: string, root: ParentNode = document): HTMLElement {
  const found = root.querySelector(`[data-id="${id}"]`)
  expect(found).not.toBeNull()
  return found as HTMLElement
}

/** Wait out the microtasks a settled action resolves through. */
async function settle(): Promise<void> {
  await act(async () => {
    await Promise.resolve()
  })
}

/**
 * Click inside act and let the action it sends settle.
 *
 * @param target The element to click.
 */
async function click(target: HTMLElement): Promise<void> {
  act(() => target.click())
  await settle()
}

async function open(
  h: ReturnType<typeof harness>,
  root: ParentNode = document.querySelector('table')!,
): Promise<HTMLElement> {
  const opener = element('hilos-change-log-open-receipt:7', root)
  opener.focus()
  await click(opener)
  expect(h.source.sent[0]).toMatchObject({
    action: HILOS_CHANGE_LOG_RECEIPT_READ,
    data: { receiptId: 7, afterEntryId: null },
  })
  return opener
}

async function reply(
  h: ReturnType<typeof harness>,
  index = 0,
  entries = [entry()],
  receiptHeader = header(),
  nextAfterEntryId: number | null = null,
): Promise<void> {
  act(() =>
    h.source.success(index, {
      receipt: receiptHeader,
      entries,
      nextAfterEntryId,
    }),
  )
  await settle()
}

function router(tablesBuilt = false) {
  const identity = createSignal<HilosPageIdentity | undefined>(SECTION_IDENTITY)
  const leaves = new Set<() => void>()
  const value: HilosRouter = {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.CHANGE_LOG_FEED,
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
      if (page === HilosPages.DASHBOARD) return '/hilos'
      if (page === HilosPages.CHANGE_LOG) return '/hilos/change-log'
      if (page === HilosPages.CHANGE_LOG_FEED) {
        return '/hilos/change-log/feed'
      }
      if (page === HilosPages.CHANGE_LOG_TABLES) {
        return tablesBuilt ? '/hilos/change-log/tables' : undefined
      }
      if (page === HilosPages.CHANGE_LOG_NOISY) {
        return '/hilos/change-log/noisy'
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
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
  return {
    value,
    identity,
    leave: () => leaves.forEach((listener) => listener()),
  }
}

function receipt(overrides: Record<string, unknown> = {}) {
  return {
    kind: 'receipt',
    receiptId: 7,
    entryId: null,
    createdAt: '2026-10-09T10:11:12.123Z',
    actorId: 3,
    actorLabel: 'Ada',
    actorDeleted: false,
    subjectId: 4,
    subjectLabel: 'Bea',
    subjectDeleted: false,
    channel: 'web',
    action: 'bot.update',
    touched: [
      {
        table: 'bot',
        records: 1,
        recordKey: [3],
        mutation: 'update',
        changedFields: 2,
      },
    ],
    ...overrides,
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

  success(index: number, reply?: unknown): void {
    const request = this.sent[index]!
    for (const listener of this.listeners.actionSuccess) {
      listener({
        kind: 'actionSuccess',
        action: request.action,
        requestId: request.requestId,
        reply,
        message: undefined,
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
  overview: HilosChangeLogOverview = OVERVIEW,
  rows: Array<{ rowKey: string; slots: Record<string, unknown> }> = [],
) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG_FEED)
  scope.data.set(CHANGE_LOG_OVERVIEW_SECTION, overview)
  const listeners = new Set<WindowListener>()
  const connection = {
    registerTableWindow(
      _key: string,
      controller: TableViewportController<unknown>,
    ): void {
      controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        25,
        undefined,
        {},
        [],
      )
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(): boolean {
      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    on(event: string, listener: WindowListener): () => void {
      if (event === 'tableWindow') {
        listeners.add(listener)
        return () => listeners.delete(listener)
      }
      return () => {}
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
    const data = {
      page: HilosPages.CHANGE_LOG_FEED,
      tableKey: TABLE,
      rows: nextRows,
      totalCount: nextRows.length,
      totalExact: true,
      firstAnchor: null,
      lastAnchor: null,
      offset: 0,
      limit: 25,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
    }
    for (const listener of listeners) listener({ data })
  }
  return { context, scope, pushWindow, source }
}

/**
 * Mount the page inside a navigator and answer its feed window.
 *
 * @param h The harness whose context the page is mounted with.
 * @param tablesBuilt Whether the Tracked tables page has an address.
 * @param r The navigator the page reads.
 * @param strict Whether the tree is rooted in StrictMode, as the React demos
 *   mount theirs.
 */
function mountPage(
  h: ReturnType<typeof harness>,
  tablesBuilt = false,
  r = router(tablesBuilt),
  strict = false,
) {
  const tree = (
    <HilosRouterContext.Provider value={r.value}>
      <HilosChangeLogFeedPage context={h.context} />
    </HilosRouterContext.Provider>
  )
  const result = render(strict ? <StrictMode>{tree}</StrictMode> : tree)
  act(() => h.pushWindow())
  return result
}

/** Give jsdom a connected layout and explicitly select one visible projection. */
function focusLayout(projection: 'wide' | 'card'): () => HTMLElement {
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(
    function (this: HTMLElement) {
      return this.closest('[hidden]')
        ? new DOMRect()
        : new DOMRect(0, 0, 400, 40)
    },
  )
  return () => {
    const wide = document.querySelector<HTMLElement>('.table-responsive')!
    const cards = element('hilos-table-cards')
    wide.hidden = projection !== 'wide'
    cards.hidden = projection !== 'card'
    return projection === 'wide' ? wide : cards
  }
}

async function closeDetails(close: 'escape' | 'footer'): Promise<void> {
  if (close === 'escape') fireEvent.keyDown(element('modal'), { key: 'Escape' })
  else await click(element('hilos-change-log-detail-close'))
  await settle()
  expect(document.querySelector('[data-id="modal"]')).toBeNull()
}

describe('HilosChangeLogFeedPage', () => {
  // The receipt modal is portalled to the document body, so a page left mounted
  // would leave it there for the next case to find.
  afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
  })

  it('draws the page snapshot and offers its table names in the feed filter', () => {
    mountPage(harness())
    const headings = document.querySelectorAll('h1')
    expect(headings).toHaveLength(1)
    expect(headings[0]?.textContent).toBe('Change Log')
    const tabs = element('hilos-page-tabs')
    expect(tabs.getAttribute('aria-label')).toBe('Change Log pages')
    expect(tabs.querySelectorAll('[aria-current="page"]')).toHaveLength(1)
    expect(
      tabs
        .querySelector(
          `[data-id="hilos-page-tab-${HilosPages.CHANGE_LOG_FEED}"]`,
        )
        ?.getAttribute('aria-current'),
    ).toBe('page')
    expect(
      document.querySelector('table')?.getAttribute('aria-labelledby'),
    ).toBe(headings[0]?.getAttribute('id'))
    const tableFilter = document.querySelector(
      '[data-id="hilos-table-filter-table"]',
    ) as HTMLElement
    act(() => (tableFilter.querySelector('button') as HTMLElement).click())
    expect(tableFilter.textContent).toContain('bot')
    expect(tableFilter.textContent).toContain('hilos_user')
  })

  it.each([false, true])(
    'names an untracked empty feed; tables link built: %s',
    (tablesBuilt) => {
      mountPage(
        harness({
          ...OVERVIEW,
          journalEntries: 0,
          oldestAt: null,
          journaledTables: [],
        }),
        tablesBuilt,
      )
      const state = document.querySelector(
        'table [data-id="hilos-change-log-feed-empty"]',
      ) as HTMLElement
      expect(state.dataset.state).toBe('untracked')
      expect(state.textContent).toContain('No table is tracked')
      expect(state.textContent).toContain('No entity carries the journal label')
      expect(
        state.querySelector('[data-id="hilos-change-log-open-tables"]') !==
          null,
      ).toBe(tablesBuilt)
    },
  )

  it('names an empty journal when tables are tracked', () => {
    mountPage(harness({ ...OVERVIEW, journalEntries: 0, oldestAt: null }))
    const state = document.querySelector(
      'table [data-id="hilos-change-log-feed-empty"]',
    ) as HTMLElement
    expect(state.dataset.state).toBe('empty')
    expect(state.textContent).toContain('Nothing recorded yet')
    expect(
      state.querySelector('[data-id="hilos-change-log-open-tables"]'),
    ).toBeNull()
  })

  it('draws a receipt, a deleted actor and an unattributed entry', () => {
    mountPage(
      harness(OVERVIEW, [
        { rowKey: 'receipt:7', slots: { feed: receipt() } },
        {
          rowKey: 'receipt:8',
          slots: {
            feed: receipt({
              receiptId: 8,
              actorId: 9,
              actorLabel: 'Deleted user #9',
              actorDeleted: true,
              subjectId: null,
              subjectLabel: null,
            }),
          },
        },
        {
          rowKey: 'entry:11',
          slots: {
            feed: receipt({
              kind: 'entry',
              receiptId: null,
              entryId: 11,
              actorId: null,
              actorLabel: null,
              subjectId: null,
              subjectLabel: null,
              channel: null,
              action: null,
            }),
          },
        },
      ]),
    )
    const receiptRow = document.querySelector(
      'table [data-id="hilos-table-row-receipt:7"]',
    ) as HTMLElement
    expect(receiptRow.textContent).toContain('Ada')
    expect(receiptRow.textContent).toContain('on behalf of Bea')
    expect(receiptRow.textContent).toContain('Web')
    expect(receiptRow.querySelector('.bi-globe')).not.toBeNull()
    expect(receiptRow.textContent).toContain('bot.update')
    expect(receiptRow.textContent).toContain('bot #3 · updated · 2 fields')
    const deleted = document.querySelector(
      'table [data-id="hilos-table-row-receipt:8"]',
    ) as HTMLElement
    expect(
      deleted.querySelector('.text-body-secondary')?.textContent,
    ).toContain('Deleted user #9')
    const unattributed = document.querySelector(
      'table [data-id="hilos-table-row-entry:11"]',
    ) as HTMLElement
    expect(unattributed.textContent).toContain('Unknown')
    expect(unattributed.textContent).toContain(
      'Changed past the application — no receipt',
    )
    expect(
      unattributed.querySelector('.badge:not([inert], [inert] *)'),
    ).toBeNull()
  })

  it('labels a bare change whose receipt is in the archive', () => {
    mountPage(
      harness(OVERVIEW, [
        {
          rowKey: 'entry:11',
          slots: {
            feed: receipt({
              kind: 'entry',
              receiptId: null,
              entryId: 11,
              archivedReceiptMonth: '2026-08',
              actorId: null,
              actorLabel: null,
              subjectId: null,
              subjectLabel: null,
              channel: null,
              action: null,
            }),
          },
        },
      ]),
    )
    const row = element(
      'hilos-table-row-entry:11',
      document.querySelector('table')!,
    )
    expect(row.textContent).toContain('Receipt in the archive: August 2026')
    expect(row.textContent).not.toContain(
      'Changed past the application — no receipt',
    )
  })

  it('keeps viewer figures and marks hidden people beside their numbers', () => {
    mountPage(
      harness(OVERVIEW, [
        {
          rowKey: 'receipt:7',
          slots: {
            feed: receipt({
              actorLabel: { _hidden: true },
              subjectLabel: { _hidden: true },
            }),
          },
        },
      ]),
    )
    const row = document.querySelector(
      'table [data-id="hilos-table-row-receipt:7"]',
    ) as HTMLElement
    expect(row.textContent?.replace(/\s+/g, ' ')).toContain('Hidden (#3)')
    expect(row.textContent?.replace(/\s+/g, ' ')).toContain(
      'on behalf of Hidden (#4)',
    )
    expect(row.textContent).not.toContain('Ada')
  })

  it.each(['escape', 'footer'])(
    'opens the receipt only on intent and returns focus on %s close',
    async (close) => {
      const h = harness(OVERVIEW, [
        { rowKey: 'receipt:7', slots: { feed: receipt() } },
      ])
      mountPage(h)
      expect(h.source.sent).toHaveLength(0)
      const opener = await open(h)
      expect(element('modal').getAttribute('aria-label')).toBe('Receipt #7')
      expect(element('modal').querySelector('.modal-lg')).not.toBeNull()
      expect(document.activeElement).toBe(element('modal'))
      await reply(h)
      const detail = element('hilos-change-log-detail')
      expect(detail.textContent).toContain('bot #3')
      expect(detail.textContent).toContain('bot.update')
      expect(detail.textContent).toContain('Impersonation: at the keyboard Ada')
      expect(detail.textContent).toContain('hilos_app_bots')
      expect(detail.textContent).toContain('library')
      expect(
        detail.querySelector('[data-id="hilos-change-log-more"]'),
      ).toBeNull()
      if (close === 'escape') {
        act(() => {
          element('modal').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          )
        })
      } else {
        act(() => element('hilos-change-log-detail-close').click())
      }
      await settle()
      expect(document.querySelector('[data-id="modal"]')).toBeNull()
      expect(document.activeElement).toBe(opener)
      expect(h.source.sent).toHaveLength(1)
    },
  )

  describe.each(['wide', 'card'] as const)(
    'focus return in %s',
    (projection) => {
      it.each(['escape', 'footer'] as const)(
        'returns to the fresh receipt opener after %s',
        async (close) => {
          const show = focusLayout(projection)
          const h = harness(OVERVIEW, [
            { rowKey: 'receipt:7', slots: { feed: receipt() } },
          ])
          mountPage(h, false, router(), true)
          const root = show()
          const opener = await open(h, root)
          const modal = element('modal')
          await reply(h)
          act(() =>
            h.pushWindow([
              {
                rowKey: 'receipt:7',
                slots: { feed: receipt({ actorLabel: 'Updated Ada' }) },
              },
            ]),
          )
          await settle()
          const fresh = element('hilos-change-log-open-receipt:7', root)
          expect(opener.isConnected).toBe(false)
          expect(fresh).not.toBe(opener)
          expect(fresh.isConnected).toBe(true)
          expect(root.textContent).toContain('Updated Ada')
          expect(document.activeElement).toBe(modal)
          // The feed changed while the open receipt kept its original reader facts.
          expect(element('hilos-change-log-detail').textContent).toContain(
            'at the keyboard Ada',
          )
          expect(element('hilos-change-log-detail').textContent).toContain(
            'bot.update',
          )
          expect(element('hilos-change-log-detail').textContent).not.toContain(
            'Updated Ada',
          )
          await closeDetails(close)
          expect(document.activeElement).toBe(fresh)
          expect(h.source.sent).toHaveLength(1)
        },
      )

      it.each(['search', 'root'] as const)(
        'returns to %s when the receipt disappears',
        async (fallback) => {
          const show = focusLayout(projection)
          const h = harness(OVERVIEW, [
            { rowKey: 'receipt:7', slots: { feed: receipt() } },
          ])
          mountPage(h, false, router(), true)
          const opener = await open(h, show())
          await reply(h)
          const modal = element('modal')
          act(() => h.pushWindow([]))
          await settle()
          if (fallback === 'root') element('hilos-table-search').hidden = true
          expect(opener.isConnected).toBe(false)
          expect(document.activeElement).toBe(modal)
          await closeDetails('escape')
          expect(document.activeElement).toBe(
            element(
              fallback === 'search'
                ? 'hilos-table-search'
                : 'hilos-viewport-table',
            ),
          )
          expect(h.source.sent).toHaveLength(1)
        },
      )
    },
  )

  it.each(['wide', 'card'] as const)(
    'opens a bare change in %s and returns to its fresh opener',
    async (projection) => {
      const show = focusLayout(projection)
      const h = harness(OVERVIEW, [
        {
          rowKey: 'entry:11',
          slots: {
            feed: receipt({ kind: 'entry', receiptId: null, entryId: 11 }),
          },
        },
      ])
      mountPage(h, false, router(), true)
      const root = show()
      const opener = element('hilos-change-log-open-entry:11', root)
      opener.focus()
      await click(opener)
      expect(h.source.sent[0]).toMatchObject({
        action: HILOS_CHANGE_LOG_ENTRY_READ,
        data: { entryId: 11 },
      })
      act(() => h.source.success(0, { entry: { ...entry(), receiptId: null } }))
      await settle()
      expect(element('modal').getAttribute('aria-label')).toBe(
        'Change #11 past the application',
      )
      const text = element('hilos-change-log-detail').textContent
      expect(text).toContain('Unknown')
      expect(text).toContain(
        'No receipt: this change was made past the application',
      )
      expect(text).not.toContain('Guest')
      expect(text).not.toContain('System')
      const modal = element('modal')
      act(() => h.pushWindow())
      await settle()
      const fresh = element('hilos-change-log-open-entry:11', root)
      expect(opener.isConnected).toBe(false)
      expect(fresh).not.toBe(opener)
      expect(fresh.isConnected).toBe(true)
      expect(document.activeElement).toBe(modal)
      await closeDetails('footer')
      expect(document.activeElement).toBe(fresh)
      expect(h.source.sent).toHaveLength(1)
    },
  )

  it('renders hidden labels beside their numbers while keeping details readable', async () => {
    const h = harness(OVERVIEW, [
      {
        rowKey: 'receipt:7',
        slots: {
          feed: receipt({
            actorLabel: { _hidden: true },
            subjectLabel: { _hidden: true },
          }),
        },
      },
    ])
    mountPage(h)
    await open(h, document.querySelector('[role="list"]')!)
    await reply(
      h,
      0,
      [entry()],
      header({
        actorLabel: { _hidden: true },
        subjectLabel: { _hidden: true },
      }),
    )
    const text = element('hilos-change-log-detail').textContent?.replace(
      /\s+/g,
      ' ',
    )
    expect(text).toContain('Hidden (#3)')
    expect(text).toContain('Hidden (#4)')
    expect(text).toContain("The person's name is hidden in view mode.")
    expect(text).not.toContain('Ada')
    expect(text).not.toContain('Bea')
    expect(text).toContain('bot #3')
  })

  it('wires Show more and Hide at the tail, restores count and focuses the beginning after rendering', async () => {
    const h = harness(OVERVIEW, [
      { rowKey: 'receipt:7', slots: { feed: receipt() } },
    ])
    mountPage(h)
    await open(h)
    const first = Array.from({ length: 50 }, (_, index) => entry(index + 1))
    await reply(h, 0, first, header({ entryCount: 103 }), 50)
    expect(element('hilos-change-log-detail-count').textContent).toContain(
      'Shown 50 of 103',
    )
    expect(
      document.querySelector('[data-id="hilos-change-log-hide"]'),
    ).toBeNull()
    await click(element('hilos-change-log-more'))
    expect(
      element('hilos-change-log-more').getAttribute('disabled'),
    ).not.toBeNull()
    expect(h.source.sent[1]!.data).toEqual({ receiptId: 7, afterEntryId: 50 })
    await reply(
      h,
      1,
      Array.from({ length: 50 }, (_, index) => entry(index + 51)),
      header({ entryCount: 103 }),
      100,
    )
    expect(element('hilos-change-log-detail-count').textContent).toContain(
      'Shown 100 of 103',
    )
    const heading = element('hilos-change-log-changes-heading')
    // jsdom draws no layout and so implements no scrollIntoView.
    const scroll = vi.fn()
    heading.scrollIntoView = scroll
    await click(element('hilos-change-log-more'))
    expect(element('hilos-change-log-hide').hasAttribute('disabled')).toBe(
      false,
    )
    await click(element('hilos-change-log-hide'))
    expect(element('hilos-change-log-detail-count').textContent).toContain(
      'Shown 50 of 103',
    )
    expect(document.activeElement).toBe(heading)
    expect(scroll).toHaveBeenCalledWith({ block: 'start' })
    expect(
      document.querySelector('[data-id="hilos-change-log-entry-51"]'),
    ).toBeNull()
    await reply(
      h,
      2,
      [entry(101), entry(102), entry(103)],
      header({ entryCount: 103 }),
    )
    expect(element('hilos-change-log-detail-count').textContent).toContain(
      'Shown 50 of 103',
    )
    await click(element('hilos-change-log-more'))
    expect(h.source.sent[3]!.data).toEqual({ receiptId: 7, afterEntryId: 50 })
    act(() => h.source.fail(3))
    await settle()
    expect(element('hilos-change-log-detail-error').textContent).toContain(
      'Could not read the journal',
    )
    await click(element('hilos-change-log-retry'))
    expect(h.source.sent[4]!.data).toEqual({ receiptId: 7, afterEntryId: 50 })
    await reply(
      h,
      4,
      Array.from({ length: 50 }, (_, index) => entry(index + 51)),
      header({ entryCount: 103 }),
      100,
    )
    await click(element('hilos-change-log-more'))
    await reply(
      h,
      5,
      [entry(101), entry(102), entry(103)],
      header({ entryCount: 103 }),
    )
    expect(element('hilos-change-log-detail-count').textContent).toContain(
      'Shown 103 of 103',
    )
    expect(
      document.querySelector('[data-id="hilos-change-log-more"]'),
    ).toBeNull()
    expect(element('hilos-change-log-hide')).not.toBeNull()
    expect(element('hilos-change-log-hide').closest('.modal-footer')).toBeNull()
  })

  it('offers initial Retry and allows closing before a late read completes', async () => {
    const h = harness(OVERVIEW, [
      { rowKey: 'receipt:7', slots: { feed: receipt() } },
    ])
    mountPage(h)
    await open(h)
    act(() => h.source.fail(0))
    await settle()
    expect(element('hilos-change-log-detail-error').textContent).toContain(
      'Could not read the journal',
    )
    await click(element('hilos-change-log-retry'))
    expect(h.source.sent[1]!.data).toEqual({ receiptId: 7, afterEntryId: null })
    await click(element('hilos-change-log-detail-close'))
    await reply(h, 1)
    expect(document.querySelector('[data-id="modal"]')).toBeNull()
  })

  it('still opens a receipt after StrictMode replays the mount', async () => {
    const h = harness(OVERVIEW, [
      { rowKey: 'receipt:7', slots: { feed: receipt() } },
    ])
    mountPage(h, false, router(), true)
    await open(h)
    await reply(h)
    expect(element('hilos-change-log-detail').textContent).toContain('Ada')
  })

  it.each(['leave', 'identity', 'scope', 'unmount'])(
    'discards attribution and pending details on %s',
    async (reset) => {
      const h = harness(OVERVIEW, [
        { rowKey: 'receipt:7', slots: { feed: receipt() } },
      ])
      const r = router()
      const { unmount } = mountPage(h, false, r)
      await open(h)
      await reply(h)
      expect(element('hilos-change-log-detail').textContent).toContain('Ada')
      await click(element('hilos-change-log-detail-close'))
      await click(
        element(
          'hilos-change-log-open-receipt:7',
          document.querySelector('table')!,
        ),
      )
      act(() => {
        if (reset === 'leave') r.leave()
        if (reset === 'identity')
          r.identity.set({
            label: 'Feed',
            lead: '',
            breadcrumb: [],
            children: [],
          })
        if (reset === 'scope') h.context.scopes.dropPage()
        if (reset === 'unmount') unmount()
      })
      await settle()
      await reply(h, 1)
      expect(
        document.querySelector('[data-id="hilos-change-log-detail"]'),
      ).toBeNull()
      expect(document.querySelector('[data-id="modal"]')).toBeNull()
    },
  )
})
