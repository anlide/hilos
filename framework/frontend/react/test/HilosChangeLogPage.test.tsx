import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  within,
} from '@testing-library/react'
import {
  ActionLifecycle,
  HIDDEN_VALUE,
  HILOS_DEFAULT_READER_FORMATS,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  SIGNAL_HANDSHAKE_RESPONSE,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  bindTabLanguageState,
  createSignal,
  hilosToasts,
} from '@hilos/core/base'
import { CHANGE_LOG_OVERVIEW_SECTION } from '@hilos/core/admin/change-log'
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
  HilosChangeLogOverview,
  HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'

import { HilosChangeLogPage } from '../src/admin/changeLog/HilosChangeLogPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'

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
  archive: ARCHIVE,
  retentionMonths: 6,
  retentionPreview: [
    { months: 3, batches: 4, newestMonth: '2026-08' },
    { months: 6, batches: 1, newestMonth: '2026-05' },
    { months: 12, batches: 0, newestMonth: null },
    { months: 24, batches: 0, newestMonth: null },
  ],
}

const SECTION_IDENTITY: HilosPageIdentity = {
  label: 'Overview',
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
    { page: HilosPages.CHANGE_LOG_ARCHIVE, label: 'Archive' },
  ],
}

function router(
  feedBuilt = true,
  tablesBuilt = true,
  archivePath: string | null = '/hilos/change-log/archive',
) {
  const identity = createSignal<HilosPageIdentity | undefined>(SECTION_IDENTITY)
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
      if (page === HilosPages.DASHBOARD) return '/hilos'
      if (page === HilosPages.CHANGE_LOG) return '/hilos/change-log'
      if (page === HilosPages.CHANGE_LOG_FEED) {
        return feedBuilt ? '/hilos/change-log/feed' : undefined
      }
      if (page === HilosPages.CHANGE_LOG_TABLES) {
        return tablesBuilt ? '/hilos/change-log/tables' : undefined
      }
      if (page === HilosPages.CHANGE_LOG_NOISY) {
        return '/hilos/change-log/noisy'
      }
      if (page === HilosPages.CHANGE_LOG_ARCHIVE) {
        return archivePath ?? undefined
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

type Listener = (signal: {
  type?: string
  data: Record<string, unknown>
}) => void

function harness(
  overview: HilosChangeLogOverview | null = OVERVIEW,
  rows: Array<{ rowKey: string; slots: Record<string, unknown> }> = [],
) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(HilosPages.CHANGE_LOG)
  scope.data.set(CHANGE_LOG_OVERVIEW_SECTION, overview)
  const listeners = new Set<Listener>()
  const projectSignals = new Set<Listener>()
  const connection = {
    registerTableWindow: vi.fn(),
    unregisterTableWindow: vi.fn(),
    tableWindowDescriptors: () => ({}),
    sendTableViewport(): boolean {
      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    on(event: string, listener: Listener): () => void {
      if (event === 'tableWindow') {
        listeners.add(listener)
        return () => listeners.delete(listener)
      }
      if (event === 'projectSignal') {
        projectSignals.add(listener)
        return () => projectSignals.delete(listener)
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
      page: HilosPages.CHANGE_LOG,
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
  function viewMode() {
    bindSessionScope(context.connection, scopes)
    const stopAccess = bindAdminAccess(scopes)
    handshake({ adminViewMode: true })
    return stopAccess
  }
  function handshake(data: Record<string, unknown>) {
    for (const listener of projectSignals) {
      listener({
        type: SIGNAL_HANDSHAKE_RESPONSE,
        data: { data },
      })
    }
  }
  function updateOverview(next: HilosChangeLogOverview) {
    act(() => scope.data.set(CHANGE_LOG_OVERVIEW_SECTION, next))
  }
  return {
    context,
    pushWindow,
    source,
    connection,
    updateOverview,
    viewMode,
    handshake,
  }
}

/**
 * Mount the page inside a navigator and answer its feed window.
 *
 * @param h The harness whose context the page is mounted with.
 * @param r The navigator the page reads.
 * @param strict Whether the tree is rooted in StrictMode, as the React demos
 *   mount theirs.
 */
function mountPage(
  h: ReturnType<typeof harness>,
  r = router(),
  strict = false,
) {
  const tree = (
    <HilosRouterContext.Provider value={r.value}>
      <HilosChangeLogPage context={h.context} />
    </HilosRouterContext.Provider>
  )
  const result = render(strict ? <StrictMode>{tree}</StrictMode> : tree)
  act(() => h.pushWindow())
  return result
}

function startEdit() {
  const change = screen.getByRole('button', { name: 'Change' })
  change.focus()
  fireEvent.click(change)
  return { change, dialog: screen.getByRole('dialog') }
}

function option(label: string): HTMLInputElement {
  return screen.getByRole<HTMLInputElement>('radio', { name: label })
}

function saveButton(): HTMLButtonElement {
  return screen.getByRole<HTMLButtonElement>('button', { name: 'Save' })
}

describe('HilosChangeLogPage', () => {
  afterEach(() => {
    cleanup()
    hilosToasts.clear()
    vi.restoreAllMocks()
  })

  it('draws the page snapshot under the section head with three linked tiles', () => {
    const h = harness()
    const { container } = mountPage(h)
    const headings = container.querySelectorAll('h1')
    expect(headings).toHaveLength(1)
    expect(headings[0]?.textContent).toBe('Change Log')
    const head = container.querySelector('[data-id="hilos-page-head"]')
    expect(head?.textContent).toContain(
      'Who changed what in the tracked tables, and through which action.',
    )
    expect(
      head?.querySelector('i')?.parentElement?.getAttribute('aria-hidden'),
    ).toBe('true')
    const breadcrumb = container.querySelector('[data-id="hilos-breadcrumb"]')
    expect(
      Array.from(breadcrumb?.querySelectorAll('a') ?? [], (link) =>
        link.textContent?.trim(),
      ),
    ).toEqual(['Hilos'])
    expect(breadcrumb?.querySelector('a')?.getAttribute('href')).toBe('/hilos')
    const currentCrumb = breadcrumb?.querySelector('[aria-current="page"]')
    expect(
      Array.from(currentCrumb?.childNodes ?? [])
        .filter((node) => node.nodeType === Node.TEXT_NODE)
        .map((node) => node.textContent?.trim())
        .join(''),
    ).toBe('Change Log')
    const tabs = container.querySelector('[data-id="hilos-page-tabs"]')
    expect(tabs?.getAttribute('aria-label')).toBe('Change Log pages')
    expect(tabs?.querySelectorAll('[aria-current="page"]')).toHaveLength(1)
    expect(
      tabs?.querySelector(
        `[data-id="hilos-page-tab-${HilosPages.CHANGE_LOG}"]`,
      ),
    ).not.toBeNull()
    expect(
      Array.from(tabs?.querySelectorAll('a') ?? [], (link) =>
        link.textContent?.trim(),
      ),
    ).toEqual([
      'Overview',
      'Feed',
      'Tracked tables',
      'Noisy columns',
      'Archive',
    ])
    expect(
      Array.from(tabs?.querySelectorAll('a') ?? [], (link) =>
        link.getAttribute('href'),
      ),
    ).toEqual([
      '/hilos/change-log',
      '/hilos/change-log/feed',
      '/hilos/change-log/tables',
      '/hilos/change-log/noisy',
      '/hilos/change-log/archive',
    ])
    const feedLink = container.querySelector(
      '[data-id="hilos-change-log-link-feed"]',
    )
    const tablesLink = container.querySelector(
      '[data-id="hilos-change-log-link-tables"]',
    )
    expect(feedLink?.tagName).toBe('A')
    expect(feedLink?.getAttribute('href')).toBe('/hilos/change-log/feed')
    expect(tablesLink?.tagName).toBe('A')
    expect(tablesLink?.getAttribute('href')).toBe('/hilos/change-log/tables')
    const archiveLink = screen.getByRole('link', { name: 'In archive' })
    expect(archiveLink.getAttribute('href')).toBe('/hilos/change-log/archive')
    expect(archiveLink.textContent).toContain('—')
    expect(
      Array.from(
        container.querySelectorAll('[data-id^="hilos-change-log-link-"] i'),
        (icon) => icon.getAttribute('aria-hidden'),
      ),
    ).toEqual(['true', 'true', 'true'])
    expect(
      container
        .querySelector('[data-id="hilos-change-log-tile-journal"]')
        ?.textContent?.trim(),
    ).toBe('12')
    expect(
      container
        .querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.textContent?.trim(),
    ).toBe('2 of 32')
    expect(container.textContent).toContain('since September 2026')

    expect(
      container.querySelector('[data-id="hilos-change-log-feed-empty"]'),
    ).toBeNull()
    expect(h.connection.registerTableWindow).not.toHaveBeenCalled()
  })

  it('leaves tiles without links when their pages have no address', () => {
    const { container } = mountPage(harness(), router(false, false, null))

    expect(
      container.querySelector('[data-id="hilos-change-log-link-feed"]'),
    ).toBeNull()
    expect(
      container.querySelector('[data-id="hilos-change-log-link-tables"]'),
    ).toBeNull()
    expect(
      container
        .querySelector('[data-id="hilos-change-log-tile-journal"]')
        ?.closest('a'),
    ).toBeNull()
    expect(
      container
        .querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.closest('a'),
    ).toBeNull()
    expect(screen.queryByRole('link', { name: 'In archive' })).toBeNull()
    expect(screen.getByText('In archive').closest('a')).toBeNull()
    expect(
      container.querySelector(
        `[data-id="hilos-page-tab-${HilosPages.CHANGE_LOG_FEED}"]`,
      ),
    ).toBeNull()
  })

  it('uses the project archive address for the tile and navigation', () => {
    const path = '/project/admin/change-log/archive'
    const r = router(true, true, path)
    mountPage(harness(), r)
    const link = screen.getByRole('link', { name: 'In archive' })
    expect(link.getAttribute('href')).toBe(path)
    fireEvent.click(link)
    expect(r.value.navigate).toHaveBeenCalledWith(path)
  })

  it('keeps archive batches and both sizes visible under indefinite retention', () => {
    mountPage(harness({ ...RETAINED, retentionMonths: 0 }))
    const tile = within(screen.getByRole('link', { name: 'In archive' }))
    expect(tile.getByText('2 batches')).toBeDefined()
    expect(
      tile.getByText('Database weight: 2.0 KB · since September 2025'),
    ).toBeDefined()
    expect(tile.getByText('Files: 1.0 KB')).toBeDefined()
    expect(
      screen.getByRole('heading', { name: 'Database retention', level: 2 }),
    ).toBeDefined()
    expect(screen.getByText('Keep forever')).toBeDefined()
  })

  it('links a confirmed empty archive independently of finite retention', () => {
    mountPage(
      harness({
        ...RETAINED,
        archive: {
          batchCount: 0,
          databaseBytes: 0,
          fileBytes: null,
          oldestMonth: null,
        },
      }),
    )
    const link = screen.getByRole('link', { name: 'In archive' })
    expect(within(link).getByText('Empty')).toBeDefined()
    expect(link.textContent).not.toContain('Database weight:')
    expect(link.textContent).not.toContain('Files:')
    expect(
      screen.getByText(
        'Keep in the database for 6 months; older batches go to the archive',
      ),
    ).toBeDefined()
  })

  it('shows the public archive tile when retention is hidden', () => {
    mountPage(harness({ ...RETAINED, retentionMonths: HIDDEN_VALUE }))
    const tile = within(screen.getByRole('link', { name: 'In archive' }))
    expect(tile.getByText('2 batches')).toBeDefined()
    expect(screen.getByText('Hidden')).toBeDefined()
  })

  it('updates the live archive and rule without replacing the focused tile', () => {
    const h = harness(null)
    mountPage(h)
    const link = screen.getByRole('link', { name: 'In archive' })
    expect(within(link).getByText('—')).toBeDefined()
    link.focus()
    h.updateOverview(RETAINED)
    expect(within(link).getByText('2 batches')).toBeDefined()
    h.updateOverview({
      ...RETAINED,
      archive: {
        batchCount: 3,
        databaseBytes: 4096,
        fileBytes: null,
        oldestMonth: '2025-08',
      },
      retentionMonths: 24,
    })
    expect(within(link).getByText('3 batches')).toBeDefined()
    expect(
      within(link).getByText('Database weight: 4.0 KB · since August 2025'),
    ).toBeDefined()
    expect(within(link).getByText('Files: —')).toBeDefined()
    expect(
      screen.getByText(
        'Keep in the database for 2 years; older batches go to the archive',
      ),
    ).toBeDefined()
    const release = bindTabLanguageState(h.context.connection)
    try {
      act(() =>
        h.handshake({
          tabLanguage: {
            languageId: 1,
            languageCode: 'en',
            rtl: false,
            localeId: 2,
            localeCode: 'en-DE',
            formats: { ...HILOS_DEFAULT_READER_FORMATS, number: '1.000,00' },
          },
        }),
      )
      expect(
        within(link).getByText('Database weight: 4,0 KB · since August 2025'),
      ).toBeDefined()
      expect(document.activeElement).toBe(link)
    } finally {
      act(() => h.handshake({ tabLanguage: null }))
      release()
    }
  })

  it('opens on the current term and closes an unchanged draft on Enter', () => {
    const h = harness(RETAINED)
    mountPage(h, router(), true)
    const { change, dialog } = startEdit()
    expect(change.getAttribute('aria-describedby')).toBe(
      'hilos-change-log-retention-rule',
    )
    expect(dialog).toBe(
      screen.getByRole('dialog', {
        name: 'How long to keep the journal in the database',
      }),
    )
    expect(within(dialog).getByText('Currently: 6 months')).toBeDefined()
    expect(
      within(dialog)
        .getAllByRole<HTMLInputElement>('radio')
        .map((input) => input.checked),
    ).toEqual([false, false, true, false, false, false])
    const current = option('6 months')
    expect(document.activeElement).toBe(current)
    expect(saveButton().disabled).toBe(true)
    fireEvent.keyDown(current, { key: 'Enter' })
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(change)
    expect(h.source.sent).toEqual([])
  })

  it('changes the preview with the chosen term and cancels without a write', () => {
    const h = harness(RETAINED)
    mountPage(h)
    const { change, dialog } = startEdit()
    const notice = () =>
      dialog.querySelector('[data-id="hilos-change-log-retention-notice"]')
    expect(notice()?.closest('[role="status"]')).not.toBeNull()
    expect(notice()?.textContent).toContain(
      'Tonight 1 batch will leave for the archive: May 2026.',
    )
    fireEvent.click(option('3 months'))
    expect(notice()?.textContent).toContain(
      'Tonight 4 batches will leave for the archive: August 2026 and older.',
    )
    fireEvent.click(option('1 year'))
    expect(notice()?.textContent).toBe(
      'Nothing leaves for the archive tonight: no month is older than this term.',
    )
    fireEvent.click(option('Forever — the default'))
    expect(notice()?.textContent).toContain(
      'Back to forever, the batches in the archive stay there',
    )
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    const confirm = screen.getByRole('alertdialog')
    fireEvent.click(within(confirm).getByRole('button', { name: 'Discard' }))
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(change)
    expect(h.source.sent).toEqual([])
  })

  it.each(['Save', 'Cancel'])(
    'keeps focus in the editor when a live conflict arrives with %s focused',
    (focusedControl) => {
      const h = harness(RETAINED)
      mountPage(h, router(), true)
      const { change, dialog } = startEdit()
      const draft = option('2 years')
      fireEvent.click(draft)
      const cancel = within(dialog).getByRole('button', { name: 'Cancel' })
      const focused = within(dialog).getByRole('button', {
        name: focusedControl,
      })
      focused.focus()
      expect(document.activeElement).toBe(focused)

      h.updateOverview({ ...RETAINED, retentionMonths: 3 })

      expect(saveButton().disabled).toBe(true)
      expect(document.activeElement).toBe(
        focusedControl === 'Save' ? draft : cancel,
      )
      expect(document.activeElement?.matches(':disabled')).toBe(false)
      cancel.focus()
      expect(fireEvent.keyDown(cancel, { key: 'Tab' })).toBe(false)
      const close = within(dialog).getByRole('button', { name: 'Close' })
      expect(document.activeElement).toBe(close)
      fireEvent.keyDown(close, { key: 'Escape' })
      const confirm = screen.getByRole('alertdialog')
      fireEvent.click(within(confirm).getByRole('button', { name: 'Discard' }))
      expect(screen.queryByRole('dialog')).toBeNull()
      expect(document.activeElement).toBe(change)
      expect(h.source.sent).toEqual([])
    },
  )

  it('moves focus from Save when the live term matches the draft', () => {
    const h = harness(RETAINED)
    mountPage(h, router(), true)
    const { change, dialog } = startEdit()
    const draft = option('2 years')
    fireEvent.click(draft)
    const save = saveButton()
    expect(save.disabled).toBe(false)
    save.focus()
    expect(document.activeElement).toBe(save)

    h.updateOverview({ ...RETAINED, retentionMonths: 24 })

    const actions = within(dialog)
    expect(save.disabled).toBe(true)
    expect(actions.queryByRole('button', { name: 'Keep mine' })).toBeNull()
    expect(document.activeElement).toBe(draft)
    expect(draft.matches(':disabled')).toBe(false)
    const cancel = actions.getByRole('button', { name: 'Cancel' })
    cancel.focus()
    expect(fireEvent.keyDown(cancel, { key: 'Tab' })).toBe(false)
    const close = actions.getByRole('button', { name: 'Close' })
    expect(document.activeElement).toBe(close)
    fireEvent.keyDown(close, { key: 'Escape' })
    expect(screen.queryByRole('alertdialog')).toBeNull()
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(change)
    expect(h.source.sent).toEqual([])
  })

  it('merges the live rule, waits for Save, and toasts the server reply', async () => {
    const h = harness(RETAINED)
    mountPage(h)
    const { change, dialog } = startEdit()
    h.updateOverview({ ...RETAINED, retentionMonths: 12 })
    expect(option('1 year').checked).toBe(true)
    fireEvent.click(option('2 years'))
    h.updateOverview({ ...RETAINED, retentionMonths: 3 })
    expect(option('2 years').checked).toBe(true)
    expect(saveButton().disabled).toBe(true)
    const kept = within(dialog).getByRole('button', { name: 'Keep mine' })
    fireEvent.click(kept)
    fireEvent.click(saveButton())
    expect(h.source.sent).toMatchObject([
      {
        action: 'hilos_change_log_retention_set',
        data: { retentionMonths: 24 },
      },
    ])
    expect(screen.getByRole('dialog')).toBe(dialog)
    expect(saveButton().getAttribute('aria-busy')).toBe('true')
    h.updateOverview({ ...RETAINED, retentionMonths: 6 })
    expect(saveButton().disabled).toBe(true)
    const message = 'Rule saved — the transfer runs tonight.'
    await act(async () => h.source.success(0, message))
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(change)
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message, severity: 'success' },
    ])
  })

  it('holds a new conflict until Save answers and keeps the refused draft', async () => {
    const h = harness(RETAINED)
    mountPage(h)
    const { dialog } = startEdit()
    const draft = option('2 years')
    const incoming = option('3 months')
    fireEvent.click(draft)
    const save = saveButton()
    save.focus()
    fireEvent.click(save)
    expect(save.getAttribute('aria-busy')).toBe('true')
    expect(save.disabled).toBe(false)
    expect(document.activeElement).toBe(save)
    expect(h.source.sent).toMatchObject([
      {
        action: 'hilos_change_log_retention_set',
        data: { retentionMonths: 24 },
      },
    ])

    h.updateOverview({ ...RETAINED, retentionMonths: 3 })
    const actions = within(dialog)
    const mine = actions.getByRole<HTMLButtonElement>('button', {
      name: 'Keep mine',
    })
    const theirs = actions.getByRole<HTMLButtonElement>('button', {
      name: 'Take theirs',
    })
    const cancel = actions.getByRole<HTMLButtonElement>('button', {
      name: 'Cancel',
    })
    const close = actions.getByRole<HTMLButtonElement>('button', {
      name: 'Close',
    })
    expect(save.disabled).toBe(true)
    expect(save.getAttribute('aria-busy')).toBe('true')
    for (const button of [mine, theirs, cancel, close]) {
      expect(button.disabled).toBe(true)
      fireEvent.click(button)
    }
    expect(document.activeElement).toBe(dialog)
    expect(incoming.matches(':disabled')).toBe(true)
    incoming.click()
    fireEvent.keyDown(dialog, { key: 'Escape' })
    fireEvent.click(dialog)
    expect(screen.queryByRole('alertdialog')).toBeNull()
    expect(screen.getByRole('dialog')).toBe(dialog)
    expect(draft.checked).toBe(true)

    const reason = 'The retention rule could not be saved.'
    await act(async () => h.source.fail(0, reason))
    expect(screen.getByRole('dialog')).toBe(dialog)
    expect(dialog.textContent).toContain(reason)
    expect(draft.checked).toBe(true)
    expect(save.getAttribute('aria-busy')).toBeNull()
    expect(save.disabled).toBe(true)
    expect(mine.disabled).toBe(false)
    expect(theirs.disabled).toBe(false)
    expect(document.activeElement).toBe(draft)
    fireEvent.click(theirs)
    expect(incoming.checked).toBe(true)
    expect(actions.queryByRole('button', { name: 'Take theirs' })).toBeNull()
    expect(h.source.sent).toHaveLength(1)
  })

  it('lets a viewer open the hidden rule and keeps Save disabled', () => {
    const h = harness({ ...RETAINED, retentionMonths: HIDDEN_VALUE })
    const release = h.viewMode()
    try {
      mountPage(h)
      const { change, dialog } = startEdit()
      expect(within(dialog).getByText('Hidden')).toBeDefined()
      expect(within(dialog).queryAllByRole('radio')).toHaveLength(0)
      const save = saveButton()
      expect(save.disabled).toBe(true)
      expect(save.getAttribute('aria-describedby')).toBe(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )
      expect(dialog.contains(document.activeElement)).toBe(true)
      save.click()
      const cancel = within(dialog).getByRole('button', { name: 'Cancel' })
      cancel.focus()
      expect(fireEvent.keyDown(cancel, { key: 'Tab' })).toBe(false)
      const close = within(dialog).getByRole('button', { name: 'Close' })
      expect(document.activeElement).toBe(close)
      fireEvent.keyDown(close, { key: 'Escape' })
      expect(screen.queryByRole('dialog')).toBeNull()
      expect(document.activeElement).toBe(change)
      expect(h.source.sent).toEqual([])
    } finally {
      cleanup()
      release()
    }
  })
})

describe('overview isolation', () => {
  it('keeps schema figures without a reader or feed', () => {
    const { container } = mountPage(harness())
    expect(
      container.querySelector('[data-id="hilos-change-log-tile-tracked"]')
        ?.textContent,
    ).toContain('2 of 32')
    expect(container.querySelector('[data-id="modal"]')).toBeNull()
  })
})
