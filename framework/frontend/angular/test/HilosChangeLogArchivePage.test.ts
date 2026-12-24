import { TestBed } from '@angular/core/testing'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CHANGE_LOG_ARCHIVE_RETURNED_FILTER,
  CHANGE_LOG_BATCH_MONTH_FIELD,
  HILOS_CHANGE_LOG_BATCH_RETURN_ACTION,
  HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION,
  type HilosChangeLogBatchesRow,
  type HilosChangeLogReceiptContext,
} from '@hilos/core/admin/change-log'
import {
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createAppPageRouter,
  createSignal,
  hilosAdminAccess,
  hilosToasts,
  resolveHilosPath,
  type ConnectionState,
  type HilosConnection,
  type HilosPageIdentity,
  type HilosRouter,
  type PageRouteMatch,
} from '@hilos/core/base'
import { createTableWindowServer } from '@hilos/core/testing'

import { HilosChangeLogArchivePage } from '../src/admin/changeLog/HilosChangeLogArchivePage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'

const PAGE = HilosPages.CHANGE_LOG_ARCHIVE
const TABLE = 'hilosChangeLogBatches'
const BATCH: Omit<HilosChangeLogBatchesRow, 'rowKey'> = {
  month: '2025-09',
  state: 'transferring',
  entries: 1_234_000,
  databaseBytes: 1536,
  fileBytes: null,
  protectedFromNight: false,
  canReturn: false,
  canSendBack: false,
  returnRefusal: null,
}
const ROW = { rowKey: BATCH.month, slots: { batch: BATCH } }
const ARCHIVED_BATCH = {
  ...BATCH,
  state: 'archived',
  fileBytes: 512,
  canReturn: true,
}
const ARCHIVED_ROW = { ...ROW, slots: { batch: ARCHIVED_BATCH } }
const RETURNED_BATCH = {
  ...BATCH,
  state: 'returned',
  protectedFromNight: true,
  canSendBack: true,
}
const RETURNED_ROW = { ...ROW, slots: { batch: RETURNED_BATCH } }
const SENT_BACK_BATCH = {
  ...RETURNED_BATCH,
  protectedFromNight: false,
  canSendBack: false,
}
const ROW_SELECTOR = `table [data-id="hilos-table-row-${ROW.rowKey}"]`
const OPENER = `[data-id="hilos-change-log-batch-return-${BATCH.month}"]`
const DIALOG_BODY = '[data-id="hilos-change-log-batch-return"]'
const CONFIRM = '[data-id="hilos-change-log-batch-return-confirm"]'
const CANCEL = '[data-id="hilos-change-log-batch-return-cancel"]'
const SEND_BACK_OPENER = `[data-id="hilos-change-log-batch-send-back-${BATCH.month}"]`
const SEND_BACK_BODY = '[data-id="hilos-change-log-batch-send-back"]'
const SEND_BACK_CONFIRM = '[data-id="hilos-change-log-batch-send-back-confirm"]'
const SEND_BACK_CANCEL = '[data-id="hilos-change-log-batch-send-back-cancel"]'
const SENT_BACK_STATUS = `[data-id="hilos-change-log-batch-sent-back-${BATCH.month}"]`
const ACTION_ERROR = '[data-id="hilos-action-error"]'

type Listener = (signal: Record<string, unknown> | ConnectionState) => void

const releases: (() => void)[] = []
afterEach(() => {
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
  vi.useRealTimers()
})

function router(): HilosRouter {
  const path = resolveHilosPath(PAGE)
  const routes = createAppPageRouter({})
  return {
    currentRoute: createSignal<PageRouteMatch>(routes.match(path)),
    currentPath: createSignal(path),
    currentTitle: createSignal('Archive'),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal<HilosPageIdentity | undefined>({
      label: 'Archive',
      lead: 'Months of the journal moved out of its database, and brought back.',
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
        { page: PAGE, label: 'Archive' },
      ],
    }),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) => routes.path(page, params),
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

async function mountPage({
  rows = [ROW],
  viewer = false,
  adminViewMode = viewer,
}: {
  rows?: (typeof ROW)[]
  viewer?: boolean
  adminViewMode?: boolean
} = {}) {
  const scopes = new ScopeManager()
  scopes.openPage(PAGE)
  const listeners = new Map<string, Set<Listener>>()
  // The window server answers every window request with the batches the page opened
  // on, or with the returned ones when the request narrows to them.
  const windows = createTableWindowServer({
    page: PAGE,
    tables: {
      [TABLE]: (request) => ({
        rows: request?.filter[CHANGE_LOG_ARCHIVE_RETURNED_FILTER]
          ? rows.filter(({ slots }) => slots.batch.state === 'returned')
          : rows,
        limit: 25,
        sort: [{ field: CHANGE_LOG_BATCH_MONTH_FIELD, direction: 'desc' }],
      }),
    },
    deliver: (frame) =>
      emit(
        frame.type === 'table_window' ? 'tableWindow' : 'tableWindowRefused',
        { data: { ...frame.data } },
      ),
  })
  const connection = {
    registerTableWindow: vi.fn(),
    unregisterTableWindow: vi.fn(),
    tableWindowDescriptors: () => ({}),
    sendTableViewport: vi.fn(windows.connection.sendTableViewport),
    sendTableRendered: vi.fn(() => true),
    sendTableRowFocus: vi.fn(() => true),
    sendAction: vi.fn<HilosConnection['sendAction']>().mockReturnValue(true),
    on(event: string, listener: Listener) {
      const set = listeners.get(event) ?? new Set<Listener>()
      listeners.set(event, set)
      set.add(listener)
      return () => set.delete(listener)
    },
  }
  function emit(event: string, signal: Parameters<Listener>[0]): void {
    for (const listener of listeners.get(event) ?? []) listener(signal)
  }
  const actionConnection = connection as unknown as HilosConnection
  const context: HilosChangeLogReceiptContext = {
    connection: actionConnection,
    scopes,
    actions: new ActionLifecycle(actionConnection),
  }
  bindSessionScope(context.connection, scopes)
  const releaseAdminAccess = bindAdminAccess(scopes)
  function setSessionAdmin(admin: boolean): void {
    emit('projectSignal', {
      type: SIGNAL_HANDSHAKE_RESPONSE,
      data: {
        entities: { currentUser: { id: 1, name: 'Kim', admin } },
        data: { adminViewMode },
      },
    })
  }
  setSessionAdmin(!viewer)
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: router() }],
  })
  const fixture = TestBed.createComponent(HilosChangeLogArchivePage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()
  releases.push(() => fixture.destroy(), releaseAdminAccess)

  async function render(): Promise<void> {
    for (let turn = 0; turn < 5; turn++) await Promise.resolve()
    fixture.detectChanges()
  }
  emit('projectSignal', {
    type: SIGNAL_TYPE_PAGE_RESPONSE,
    data: {
      page: PAGE,
      payload: {
        windows: { [TABLE]: windows.subscriptionWindow(TABLE) },
      },
    },
  })
  function updateBatch(batch: typeof BATCH): void {
    emit('tableViewportDelta', {
      data: {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_updated',
        rowKey: ROW.rowKey,
        row: { ...ROW, slots: { batch } },
      },
    })
  }
  await render()
  return { connection, emit, updateBatch, setSessionAdmin, fixture, render }
}

function get<T extends HTMLElement = HTMLElement>(
  selector: string,
  root: ParentNode = document,
): T {
  const found = root.querySelector<T>(selector)
  expect(found, selector).not.toBeNull()
  return found!
}

function text(element: Element): string {
  return (element.textContent ?? '').replace(/\s+/g, ' ').trim()
}

function openWith(selector: string): HTMLButtonElement {
  const opener = get<HTMLButtonElement>(selector)
  opener.focus()
  opener.click()
  return opener
}

describe('HilosChangeLogArchivePage', () => {
  it.each([false, true])(
    'shows the same read-only window with viewer mode %s',
    async (viewer) => {
      const { connection } = await mountPage({ viewer })
      expect(hilosAdminAccess.get()).toBe(viewer ? 'view' : 'full')
      const heading = get('h1')
      const table = get('table')
      expect(document.querySelectorAll('h1')).toHaveLength(1)
      expect(text(heading)).toBe('Change Log')
      expect(table.getAttribute('aria-labelledby')).toBe(heading.id)
      const headers = [...table.querySelectorAll('thead th')]
      expect(headers[0]?.getAttribute('aria-sort')).toBe('descending')
      expect(headers.slice(0, 5).map(text)).toEqual([
        'Month',
        'Records',
        'Weight',
        'File size',
        'Where',
      ])
      const row = get(ROW_SELECTOR)
      expect([...row.querySelectorAll('td')].slice(0, 6).map(text)).toEqual([
        'September 2025',
        '1.2M',
        '1.5 KB',
        '—',
        'Moving to the archive',
        'Wait until the transfer finishes',
      ])
      expect(get('i', row).getAttribute('aria-hidden')).toBe('true')
      expect(row.querySelector('button, a, input')).toBeNull()
      expect(
        document.querySelector('[data-id="hilos-table-main-action"]'),
      ).toBeNull()
      expect(text(document.body)).not.toContain('Archive is empty')
      expect(text(get('[data-id="hilos-table-count"]'))).toBe('1 – 1 of 1')
      expect(connection.sendTableViewport).not.toHaveBeenCalled()
    },
  )

  it('updates the state and file size from a live row mutation', async () => {
    const { connection, updateBatch, render } = await mountPage()
    updateBatch(ARCHIVED_BATCH)
    await render()
    const cells = [...get(ROW_SELECTOR).querySelectorAll('td')].map(text)
    expect(cells[3]).toBe('512 B')
    expect(cells[4]).toBe('In the archive')
    expect(text(get(`${ROW_SELECTOR} ${OPENER}`))).toBe(
      'Return to the database',
    )
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
  })

  it.each(['archived', 'returned'])(
    'leaves the action cell empty for an ineligible %s batch',
    async (state) => {
      await mountPage({
        rows: [{ ...ROW, slots: { batch: { ...BATCH, state } } }],
      })
      const actions = get('td:nth-child(6)', get(ROW_SELECTOR))
      expect(text(actions)).toBe('')
      expect(actions.querySelector('button')).toBeNull()
    },
  )

  it('updates the background refusal below the badge and keeps the return action', async () => {
    const { updateBatch, render } = await mountPage({ rows: [ARCHIVED_ROW] })
    const refusal = 'Month 2025-09 could not be read from the archive.'
    updateBatch({ ...ARCHIVED_BATCH, returnRefusal: refusal })
    await render()

    const row = get(ROW_SELECTOR)
    const reason = get(
      `[data-id="hilos-change-log-batch-refusal-${BATCH.month}"]`,
      row,
    )
    expect(text(reason)).toBe(refusal)
    expect(reason.previousElementSibling?.textContent?.trim()).toBe(
      'In the archive',
    )
    expect(get<HTMLButtonElement>(OPENER, row).disabled).toBe(false)
  })

  it('shows database figures, keeps a refused confirmation open, and toasts the accepted retry', async () => {
    const { connection, emit, updateBatch, render } = await mountPage({
      rows: [ARCHIVED_ROW],
    })
    openWith(`${ROW_SELECTOR} ${OPENER}`)
    await render()
    const body = get(DIALOG_BODY)
    const dialog = body.closest('[role="dialog"]')
    expect(dialog?.getAttribute('aria-label')).toBe(
      'Return September 2025 to the database',
    )
    expect(document.activeElement).toBe(dialog)
    expect(text(body)).toContain('1.2M records, 1.5 KB')
    expect(text(body)).not.toContain('512 B')
    expect(connection.sendTableRowFocus).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      ROW.rowKey,
    )

    const confirm = get<HTMLButtonElement>(CONFIRM)
    confirm.click()
    await render()
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(get<HTMLButtonElement>(CANCEL).disabled).toBe(true)
    const action = HILOS_CHANGE_LOG_BATCH_RETURN_ACTION
    expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
      action,
      { month: BATCH.month },
      expect.any(String),
    )
    const reason =
      'The archive is being backed up: return month 2025-09 when the backup is done'
    emit('actionError', {
      action,
      requestId: connection.sendAction.mock.lastCall?.[2],
      reason,
    })
    await render()
    expect(
      text(get('[data-id="hilos-change-log-batch-return-error"]', body)),
    ).toContain(reason)
    expect(get(DIALOG_BODY)).toBe(body)
    expect(confirm.disabled).toBe(false)
    expect(confirm.hasAttribute('aria-disabled')).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    confirm.focus()
    confirm.click()
    await render()
    expect(document.activeElement).toBe(confirm)
    updateBatch({ ...ARCHIVED_BATCH, state: 'returning', canReturn: false })
    await render()
    expect(confirm.disabled).toBe(true)
    expect(document.activeElement).toBe(dialog)

    const message = 'Month 2025-09 is returning to the database'
    emit('actionSuccess', {
      action,
      requestId: connection.sendAction.mock.lastCall?.[2],
      message,
    })
    await render()
    expect(connection.sendAction).toHaveBeenCalledTimes(2)
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
    expect(connection.sendTableRowFocus).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      '',
    )
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message, severity: 'success' },
    ])
    const row = get(ROW_SELECTOR)
    expect(text(row)).toContain('Returning to the database')
    expect(text(row)).toContain('Wait until the transfer finishes')
    expect(row.querySelector(OPENER)).toBeNull()
    updateBatch(RETURNED_BATCH)
    await render()
    expect(text(get(ROW_SELECTOR))).toContain('Returned to the database')
  })

  it('moves focus to Cancel when a live batch update disables confirmation', async () => {
    const { connection, updateBatch, render } = await mountPage({
      rows: [ARCHIVED_ROW],
    })
    openWith(`${ROW_SELECTOR} ${OPENER}`)
    await render()
    const confirm = get<HTMLButtonElement>(CONFIRM)
    confirm.focus()
    expect(document.activeElement).toBe(confirm)

    updateBatch({ ...ARCHIVED_BATCH, state: 'returning', canReturn: false })
    await render()

    expect(
      text(
        get(
          '[data-id="hilos-change-log-batch-return-notice"]',
          get(DIALOG_BODY),
        ),
      ),
    ).toBe('This month is no longer in the archive.')
    expect(confirm.disabled).toBe(true)
    const cancel = get<HTMLButtonElement>(CANCEL)
    expect(document.activeElement).toBe(cancel)
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    cancel.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await render()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
  })

  it.each([
    {
      action: 'Return',
      initial: ARCHIVED_ROW,
      opener: OPENER,
      confirm: CONFIRM,
      cancel: CANCEL,
      body: DIALOG_BODY,
      next: RETURNED_BATCH,
      nextOpener: SEND_BACK_OPENER,
    },
    {
      action: 'Send back',
      initial: RETURNED_ROW,
      opener: SEND_BACK_OPENER,
      confirm: SEND_BACK_CONFIRM,
      cancel: SEND_BACK_CANCEL,
      body: SEND_BACK_BODY,
      next: ARCHIVED_BATCH,
      nextOpener: OPENER,
    },
  ])('returns focus to the table when $action disappears', async (scenario) => {
    const { connection, updateBatch, render } = await mountPage({
      rows: [scenario.initial],
    })
    const table = get('[data-id="hilos-viewport-table"]')
    const box = vi
      .spyOn(table, 'getBoundingClientRect')
      .mockReturnValue(new DOMRect(0, 0, 200, 500))
    releases.push(() => box.mockRestore())
    const opener = openWith(`${ROW_SELECTOR} ${scenario.opener}`)
    await render()
    get<HTMLButtonElement>(scenario.confirm).focus()

    updateBatch(scenario.next)
    await render()
    expect(opener.isConnected).toBe(false)
    expect(get(`${ROW_SELECTOR} ${scenario.nextOpener}`)).toBeTruthy()
    expect(get<HTMLButtonElement>(scenario.confirm).disabled).toBe(true)
    const cancel = get<HTMLButtonElement>(scenario.cancel)
    expect(document.activeElement).toBe(cancel)
    cancel.click()
    await render()
    expect(document.querySelector(scenario.body)).toBeNull()
    expect(document.activeElement).toBe(table)
    expect(connection.sendAction).not.toHaveBeenCalled()
  })

  it('returns focus to a fresh Return action on the same batch', async () => {
    const { updateBatch, render } = await mountPage({ rows: [ARCHIVED_ROW] })
    const selector = `${ROW_SELECTOR} ${OPENER}`
    const opener = openWith(selector)
    await render()

    updateBatch(RETURNED_BATCH)
    await render()
    expect(opener.isConnected).toBe(false)
    updateBatch(ARCHIVED_BATCH)
    await render()
    const freshOpener = get(selector)
    expect(freshOpener).not.toBe(opener)

    get<HTMLButtonElement>(CANCEL).click()
    await render()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
    expect(document.activeElement).toBe(freshOpener)
  })

  it('keeps focus in the open confirmation when the session becomes a viewer', async () => {
    const { setSessionAdmin, render } = await mountPage({
      rows: [ARCHIVED_ROW],
      adminViewMode: true,
    })
    expect(hilosAdminAccess.get()).toBe('full')
    const opener = openWith(`${ROW_SELECTOR} ${OPENER}`)
    await render()
    const dialog = get('[role="dialog"]')
    const confirm = get<HTMLButtonElement>(CONFIRM, dialog)
    const cancel = get<HTMLButtonElement>(CANCEL, dialog)
    const onCancelFocus = vi.fn()
    cancel.addEventListener('focus', () => onCancelFocus(confirm.disabled))
    expect(confirm.disabled).toBe(false)
    confirm.focus()
    expect(document.activeElement).toBe(confirm)

    setSessionAdmin(false)
    await render()

    expect(hilosAdminAccess.get()).toBe('view')
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(document.activeElement).toBe(cancel)
    expect(onCancelFocus).toHaveBeenCalledExactlyOnceWith(false)
    const tab = new KeyboardEvent('keydown', {
      key: 'Tab',
      bubbles: true,
      cancelable: true,
    })
    cancel.dispatchEvent(tab)
    expect(tab.defaultPrevented).toBe(true)
    const close = get('[aria-label="Close"]', dialog)
    expect(document.activeElement).toBe(close)

    close.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await render()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('lets a viewer open the card confirmation with the mode banner describing the disabled submit', async () => {
    const { connection, render } = await mountPage({
      rows: [ARCHIVED_ROW],
      viewer: true,
    })
    const selector = `[data-id="hilos-table-card-${ROW.rowKey}"] ${OPENER}`
    const opener = get<HTMLButtonElement>(selector)
    expect(opener.disabled).toBe(false)
    expect(text(opener)).toBe('Return to the database')
    opener.click()
    await render()
    expect(text(get(DIALOG_BODY))).toContain('1.2M records, 1.5 KB')
    const confirm = get<HTMLButtonElement>(CONFIRM)
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    const cancel = get<HTMLButtonElement>(CANCEL)
    expect(cancel.disabled).toBe(false)
    cancel.click()
    await render()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
  })

  it('updates the sent-back status and clears the action from the live row', async () => {
    const { updateBatch, render } = await mountPage({ rows: [RETURNED_ROW] })
    const row = get(ROW_SELECTOR)
    const opener = get<HTMLButtonElement>(SEND_BACK_OPENER, row)
    expect(text(opener)).toBe('Send back')
    expect(opener.getAttribute('aria-haspopup')).toBe('dialog')
    expect(row.querySelector(SENT_BACK_STATUS)).toBeNull()

    updateBatch(SENT_BACK_BATCH)
    await render()
    const detail = get(SENT_BACK_STATUS, row)
    expect(text(detail)).toBe(
      'Sent back — the nightly transfer moves it by the retention rule',
    )
    expect(detail.previousElementSibling?.textContent?.trim()).toBe(
      'Returned to the database',
    )
    expect(row.querySelector(SEND_BACK_OPENER)).toBeNull()
  })

  it('shows the return refusal ahead of the sent-back status', async () => {
    const returnRefusal = 'Month 2025-09 could not be read from the archive.'
    await mountPage({
      rows: [
        { ...ROW, slots: { batch: { ...SENT_BACK_BATCH, returnRefusal } } },
      ],
    })
    const row = get(ROW_SELECTOR)
    expect(text(row)).toContain(returnRefusal)
    expect(row.querySelector(SENT_BACK_STATUS)).toBeNull()
  })

  it('keeps the send-back refusal in the dialog and toasts the accepted retry', async () => {
    const { connection, emit, render } = await mountPage({
      rows: [RETURNED_ROW],
    })
    const row = get(ROW_SELECTOR)
    const opener = openWith(`${ROW_SELECTOR} ${SEND_BACK_OPENER}`)
    await render()
    const body = get(SEND_BACK_BODY)
    expect(body.closest('[role="dialog"]')?.getAttribute('aria-label')).toBe(
      'Send September 2025 back to the archive',
    )
    expect(text(body)).toContain(
      'The batch stays in the database at your word. Send it back and the nightly transfer moves it by the retention rule — it then disappears from the feed and table history again.',
    )
    expect(text(body)).toContain(
      'In the archive it stays whole: you can return it at any time.',
    )

    get<HTMLButtonElement>(SEND_BACK_CANCEL).click()
    await render()
    expect(document.querySelector(SEND_BACK_BODY)).toBeNull()
    expect(connection.sendAction).not.toHaveBeenCalled()
    expect(document.activeElement).toBe(opener)
    opener.click()
    await render()
    const reopenedBody = get(SEND_BACK_BODY)
    const confirm = get<HTMLButtonElement>(SEND_BACK_CONFIRM)
    confirm.click()
    await render()
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    const action = HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION
    expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
      action,
      { month: BATCH.month },
      expect.any(String),
    )
    const reason =
      'The archive is being backed up: send month 2025-09 back when the backup is done'
    emit('actionError', {
      action,
      requestId: connection.sendAction.mock.lastCall?.[2],
      reason,
    })
    await render()
    expect(get(SEND_BACK_BODY)).toBe(reopenedBody)
    expect(
      text(
        get('[data-id="hilos-change-log-batch-send-back-error"]', reopenedBody),
      ),
    ).toContain(reason)
    expect(confirm.disabled).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    confirm.click()
    const message = 'Month 2025-09 leaves for the archive tonight'
    emit('actionSuccess', {
      action,
      requestId: connection.sendAction.mock.lastCall?.[2],
      message,
    })
    await render()
    expect(connection.sendAction).toHaveBeenCalledTimes(2)
    expect(document.querySelector(SEND_BACK_BODY)).toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message, severity: 'success' },
    ])
    expect(row.querySelector(SEND_BACK_OPENER)).toBe(opener)
    expect(row.querySelector(SENT_BACK_STATUS)).toBeNull()
  })

  it('keeps the send-back dialog ready for a manual retry after 30 seconds without a reply', async () => {
    vi.useFakeTimers()
    const { connection, render } = await mountPage({ rows: [RETURNED_ROW] })
    openWith(`${ROW_SELECTOR} ${SEND_BACK_OPENER}`)
    await render()
    const body = get(SEND_BACK_BODY)
    const confirm = get<HTMLButtonElement>(SEND_BACK_CONFIRM)
    confirm.click()
    await vi.advanceTimersByTimeAsync(29_999)
    await render()
    expect(body.querySelector(ACTION_ERROR)).toBeNull()
    expect(confirm.getAttribute('aria-disabled')).toBe('true')

    await vi.advanceTimersByTimeAsync(1)
    await render()
    expect(get(SEND_BACK_BODY)).toBe(body)
    expect(text(get(ACTION_ERROR, body))).toBe('The action timed out.')
    expect(get(ROW_SELECTOR).querySelector(SEND_BACK_OPENER)).not.toBeNull()
    expect(confirm.disabled).toBe(false)
    expect(confirm.hasAttribute('aria-disabled')).toBe(false)
    expect(connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('reports an unknown send-back result when the live row changes before the connection drops', async () => {
    const { connection, emit, updateBatch, render } = await mountPage({
      rows: [RETURNED_ROW],
    })
    const row = get(ROW_SELECTOR)
    openWith(`${ROW_SELECTOR} ${SEND_BACK_OPENER}`)
    await render()
    const body = get(SEND_BACK_BODY)
    const confirm = get<HTMLButtonElement>(SEND_BACK_CONFIRM)
    confirm.click()
    updateBatch(SENT_BACK_BATCH)
    await render()
    expect(row.querySelector(SENT_BACK_STATUS)).not.toBeNull()

    emit('state', 'reconnecting')
    await render()
    expect(get(SEND_BACK_BODY)).toBe(body)
    expect(text(get(ACTION_ERROR, body))).toBe(
      'The connection dropped before a reply arrived. The result is unknown.',
    )
    expect(confirm.disabled).toBe(true)
    confirm.click()
    expect(connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('lets a viewer open the send-back dialog and describes the disabled confirmation', async () => {
    const { connection, render } = await mountPage({
      rows: [RETURNED_ROW],
      viewer: true,
    })
    const opener = openWith(`${ROW_SELECTOR} ${SEND_BACK_OPENER}`)
    expect(opener.disabled).toBe(false)
    await render()
    const dialog = get('[role="dialog"]')
    const confirm = get<HTMLButtonElement>(SEND_BACK_CONFIRM, dialog)
    expect(text(confirm)).toBe('Send back')
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    const cancel = get<HTMLButtonElement>(SEND_BACK_CANCEL, dialog)
    expect(text(cancel)).toBe('Keep in the database')
    expect(cancel.disabled).toBe(false)
    cancel.click()
    await render()
    expect(document.querySelector(SEND_BACK_BODY)).toBeNull()
  })

  it('shows the archive empty message for an unfiltered window with no batches', async () => {
    await mountPage({ rows: [] })
    expect(text(document.body)).toContain('Archive is empty')
    expect(text(document.body)).toContain(
      'A month moved out of the database appears here as one batch.',
    )
    expect(document.querySelector(ROW_SELECTOR)).toBeNull()
  })

  it('sends the returned filter while checked and clears its key when unchecked', async () => {
    const { connection, fixture, render } = await mountPage()
    const filter = get<HTMLInputElement>(
      `[data-id="hilos-table-filter-${CHANGE_LOG_ARCHIVE_RETURNED_FILTER}"]`,
    )
    expect(text(get(`label[for="${filter.id}"]`))).toBe('Only returned')
    expect(filter.checked).toBe(false)
    filter.click()
    await render()
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: { returned: true } }),
    )
    expect(text(get('[data-id="hilos-table-no-matches-terms"]'))).toBe(
      'No rows match Only returned',
    )
    expect(text(document.body)).not.toContain('Archive is empty')

    filter.click()
    await render()
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: {} }),
    )
    fixture.destroy()
    expect(connection.unregisterTableWindow).toHaveBeenCalledExactlyOnceWith(
      TABLE,
      connection.registerTableWindow.mock.lastCall?.[1],
    )
  })
})
