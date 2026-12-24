import {
  act,
  cleanup,
  fireEvent,
  render,
  screen,
  within,
} from '@testing-library/react'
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
import { HilosRouterContext } from '../src/hilosRouterContext.js'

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
  cleanup()
  for (const release of releases.splice(0)) release()
  hilosToasts.clear()
  vi.restoreAllMocks()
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

function mountPage({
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
  // The window server answers every window request with the rows the last page
  // answer declared.
  const windows = createTableWindowServer({
    page: PAGE,
    deliver: (frame) =>
      emit(
        frame.type === 'table_window' ? 'tableWindow' : 'tableWindowRefused',
        { data: frame.data },
      ),
  })
  const connection = {
    registerTableWindow: vi.fn(),
    unregisterTableWindow: vi.fn(),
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
  const view = render(
    <HilosRouterContext.Provider value={router()}>
      <HilosChangeLogArchivePage context={context} />
    </HilosRouterContext.Provider>,
  )
  releases.push(releaseAdminAccess)
  function pushWindow(windowRows: (typeof ROW)[], filter = {}) {
    windows.tables[TABLE] = {
      rows: windowRows,
      limit: 25,
      sort: [{ field: CHANGE_LOG_BATCH_MONTH_FIELD, direction: 'desc' }],
      filter,
    }
    act(() =>
      emit('projectSignal', {
        type: SIGNAL_TYPE_PAGE_RESPONSE,
        data: {
          page: PAGE,
          payload: {
            windows: { [TABLE]: windows.subscriptionWindow(TABLE) },
          },
        },
      }),
    )
  }
  pushWindow(rows)
  function updateBatch(batch: typeof BATCH): void {
    act(() =>
      emit('tableViewportDelta', {
        data: {
          page: PAGE,
          tableKey: TABLE,
          kind: 'row_updated',
          rowKey: ROW.rowKey,
          row: { ...ROW, slots: { batch } },
        },
      }),
    )
  }

  async function answer(type: 'actionError' | 'actionSuccess', text: string) {
    const [action, , requestId] = connection.sendAction.mock.lastCall!
    await act(async () =>
      emit(type, {
        action,
        requestId,
        ...(type === 'actionError' ? { reason: text } : { message: text }),
      }),
    )
  }

  return {
    ...view,
    connection,
    emit,
    pushWindow,
    updateBatch,
    setSessionAdmin,
    answer,
  }
}

function element<T extends HTMLElement = HTMLElement>(
  selector: string,
  root: ParentNode = document,
): T {
  const match = root.querySelector<T>(selector)
  expect(match).not.toBeNull()
  return match!
}

function row() {
  return element(ROW_SELECTOR)
}

function openConfirmation(openerSelector: string, root: ParentNode = row()) {
  const opener = element<HTMLButtonElement>(openerSelector, root)
  expect(opener.disabled).toBe(false)
  expect(opener.getAttribute('aria-haspopup')).toBe('dialog')
  opener.focus()
  fireEvent.click(opener)
  return { opener, dialog: screen.getByRole('dialog') }
}

const actions = [
  {
    row: ARCHIVED_ROW,
    opener: OPENER,
    body: DIALOG_BODY,
    confirm: CONFIRM,
    cancel: CANCEL,
    name: 'Return September 2025 to the database',
    action: HILOS_CHANGE_LOG_BATCH_RETURN_ACTION,
    refusal:
      'The archive is being backed up: return month 2025-09 when the backup is done',
    message: 'Month 2025-09 is returning to the database',
  },
  {
    row: RETURNED_ROW,
    opener: SEND_BACK_OPENER,
    body: SEND_BACK_BODY,
    confirm: SEND_BACK_CONFIRM,
    cancel: SEND_BACK_CANCEL,
    name: 'Send September 2025 back to the archive',
    action: HILOS_CHANGE_LOG_BATCH_SEND_BACK_ACTION,
    refusal:
      'The archive is being backed up: send month 2025-09 back when the backup is done',
    message: 'Month 2025-09 leaves for the archive tonight',
  },
]

describe('HilosChangeLogArchivePage', () => {
  it.each([false, true])(
    'draws the seeded archive window with viewer mode %s',
    (viewer) => {
      const { connection } = mountPage({ viewer })
      expect(hilosAdminAccess.get()).toBe(viewer ? 'view' : 'full')
      const heading = screen.getByRole('heading', {
        level: 1,
        name: 'Change Log',
      })
      expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1)
      const tabs = screen.getByRole('navigation', { name: 'Change Log pages' })
      expect(
        within(tabs)
          .getByRole('link', { name: 'Archive' })
          .getAttribute('aria-current'),
      ).toBe('page')
      const table = screen.getByRole('table', { name: 'Change Log' })
      expect(table.getAttribute('aria-labelledby')).toBe(heading.id)
      const headers = within(table).getAllByRole('columnheader')
      expect(headers[0]?.getAttribute('aria-sort')).toBe('descending')
      expect(
        headers.slice(0, 5).map((header) => header.textContent?.trim()),
      ).toEqual(['Month', 'Records', 'Weight', 'File size', 'Where'])
      expect(
        within(row())
          .getAllByRole('cell')
          .slice(0, 6)
          .map((cell) => cell.textContent?.trim()),
      ).toEqual([
        'September 2025',
        '1.2M',
        '1.5 KB',
        '—',
        'Moving to the archive',
        'Wait until the transfer finishes',
      ])
      expect(element('i', row()).getAttribute('aria-hidden')).toBe('true')
      expect(row().querySelector('button, a, input')).toBeNull()
      expect(screen.queryByText('Archive is empty')).toBeNull()
      expect(connection.sendTableViewport).not.toHaveBeenCalled()
    },
  )

  it('updates file size and action as the live transfer completes', () => {
    const { connection, updateBatch } = mountPage()
    updateBatch(ARCHIVED_BATCH)
    const cells = within(row()).getAllByRole('cell')
    expect(cells[3]?.textContent).toBe('512 B')
    expect(cells[4]?.textContent).toBe('In the archive')
    expect(element(OPENER, row()).textContent).toBe('Return to the database')
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
  })

  it.each(['archived', 'returned'])(
    'leaves the action cell empty for an ineligible %s batch',
    (state) => {
      mountPage({ rows: [{ ...ROW, slots: { batch: { ...BATCH, state } } }] })
      expect(within(row()).getAllByRole('cell')[5]?.textContent).toBe('')
      expect(within(row()).queryByRole('button')).toBeNull()
    },
  )

  it('puts a live background refusal under the badge and keeps the return action', () => {
    const { updateBatch } = mountPage({ rows: [ARCHIVED_ROW] })
    const refusal = 'Month 2025-09 could not be read from the archive.'
    updateBatch({ ...ARCHIVED_BATCH, returnRefusal: refusal })
    const reason = within(row()).getByText(refusal)
    expect(reason.previousElementSibling?.textContent?.trim()).toBe(
      'In the archive',
    )
    expect(element<HTMLButtonElement>(OPENER, row()).disabled).toBe(false)
  })

  it.each(actions)(
    'keeps a $action refusal open and toasts the accepted retry',
    async (scenario) => {
      const h = mountPage({ rows: [scenario.row] })
      const { dialog } = openConfirmation(scenario.opener)
      expect(dialog).toBe(screen.getByRole('dialog', { name: scenario.name }))
      expect(document.activeElement).toBe(dialog)
      const body = element(scenario.body, dialog)
      if (scenario.action === HILOS_CHANGE_LOG_BATCH_RETURN_ACTION) {
        expect(body.textContent).toContain('1.2M records, 1.5 KB')
        expect(body.textContent).not.toContain('512 B')
      } else {
        expect(body.textContent).toContain(
          'the nightly transfer moves it by the retention rule',
        )
        expect(body.textContent).toContain(
          'In the archive it stays whole: you can return it at any time.',
        )
      }
      expect(h.connection.sendTableRowFocus).toHaveBeenLastCalledWith(
        PAGE,
        TABLE,
        ROW.rowKey,
      )
      const confirm = element<HTMLButtonElement>(scenario.confirm, dialog)
      fireEvent.click(confirm)
      expect(confirm.getAttribute('aria-busy')).toBe('true')
      expect(element<HTMLButtonElement>(scenario.cancel, dialog).disabled).toBe(
        true,
      )
      expect(h.connection.sendAction).toHaveBeenCalledExactlyOnceWith(
        scenario.action,
        { month: BATCH.month },
        expect.any(String),
      )
      await h.answer('actionError', scenario.refusal)
      expect(screen.getByRole('dialog')).toBe(dialog)
      expect(element(ACTION_ERROR, body).textContent).toContain(
        scenario.refusal,
      )
      expect(confirm.disabled).toBe(false)
      expect(confirm.hasAttribute('aria-disabled')).toBe(false)
      expect(hilosToasts.toasts.get()).toEqual([])

      confirm.focus()
      fireEvent.click(confirm)
      if (scenario.action === HILOS_CHANGE_LOG_BATCH_RETURN_ACTION) {
        expect(document.activeElement).toBe(confirm)
        h.updateBatch({
          ...ARCHIVED_BATCH,
          state: 'returning',
          canReturn: false,
        })
        expect(confirm.disabled).toBe(true)
        expect(document.activeElement).toBe(dialog)
      }
      await h.answer('actionSuccess', scenario.message)
      expect(h.connection.sendAction).toHaveBeenCalledTimes(2)
      expect(screen.queryByRole('dialog')).toBeNull()
      expect(h.connection.sendTableRowFocus).toHaveBeenLastCalledWith(
        PAGE,
        TABLE,
        '',
      )
      expect(hilosToasts.toasts.get()).toMatchObject([
        { message: scenario.message, severity: 'success' },
      ])
      if (scenario.action === HILOS_CHANGE_LOG_BATCH_RETURN_ACTION) {
        expect(row().textContent).toContain('Returning to the database')
        expect(row().textContent).toContain('Wait until the transfer finishes')
        expect(row().querySelector(OPENER)).toBeNull()
        h.updateBatch(RETURNED_BATCH)
        expect(row().textContent).toContain('Returned to the database')
        expect(row().querySelector(SEND_BACK_OPENER)).not.toBeNull()
      } else {
        expect(row().querySelector(SEND_BACK_OPENER)).not.toBeNull()
        expect(row().querySelector(SENT_BACK_STATUS)).toBeNull()
      }
    },
  )

  it('moves focus to Cancel when a live batch update disables confirmation', () => {
    const { connection, updateBatch } = mountPage({ rows: [ARCHIVED_ROW] })
    const search = screen.getByRole('searchbox')
    const layout = new DOMRect(0, 0, 100, 30)
    vi.spyOn(search, 'getBoundingClientRect').mockReturnValue(layout)
    vi.spyOn(
      element('[data-id="hilos-viewport-table"]'),
      'getBoundingClientRect',
    ).mockReturnValue(layout)
    const { dialog } = openConfirmation(OPENER)
    const confirm = element<HTMLButtonElement>(CONFIRM, dialog)
    confirm.focus()
    updateBatch({ ...ARCHIVED_BATCH, state: 'returning', canReturn: false })

    expect(
      within(dialog).getByText('This month is no longer in the archive.'),
    ).toBeTruthy()
    expect(confirm.disabled).toBe(true)
    const cancel = element(CANCEL, dialog)
    expect(document.activeElement).toBe(cancel)
    fireEvent.click(confirm)
    expect(connection.sendAction).not.toHaveBeenCalled()
    fireEvent.keyDown(cancel, { key: 'Escape' })
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(search)
  })

  it('keeps focus inside on a live downgrade and restores the opener on Escape', () => {
    const { setSessionAdmin, connection } = mountPage({
      rows: [ARCHIVED_ROW],
      adminViewMode: true,
    })
    const { opener, dialog } = openConfirmation(OPENER)
    const confirm = element<HTMLButtonElement>(CONFIRM, dialog)
    const cancel = element<HTMLButtonElement>(CANCEL, dialog)
    expect(hilosAdminAccess.get()).toBe('full')
    confirm.focus()

    act(() => setSessionAdmin(false))
    expect(hilosAdminAccess.get()).toBe('view')
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(document.activeElement).toBe(cancel)
    expect(fireEvent.keyDown(cancel, { key: 'Tab' })).toBe(false)
    const close = within(dialog).getByRole('button', { name: 'Close' })
    expect(document.activeElement).toBe(close)

    fireEvent.keyDown(close, { key: 'Escape' })
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(connection.sendAction).not.toHaveBeenCalled()
  })

  it.each(actions)(
    'lets a viewer open $action with the mode banner describing the disabled submit',
    (scenario) => {
      const { connection } = mountPage({ rows: [scenario.row], viewer: true })
      const card = element(`[data-id="hilos-table-card-${ROW.rowKey}"]`)
      const { dialog } = openConfirmation(scenario.opener, card)
      expect(dialog).toBe(screen.getByRole('dialog', { name: scenario.name }))
      const confirm = element<HTMLButtonElement>(scenario.confirm, dialog)
      expect(confirm.disabled).toBe(true)
      expect(confirm.getAttribute('aria-describedby')).toBe(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )
      fireEvent.click(confirm)
      const cancel = element<HTMLButtonElement>(scenario.cancel, dialog)
      expect(cancel.disabled).toBe(false)
      fireEvent.click(cancel)
      expect(screen.queryByRole('dialog')).toBeNull()
      expect(connection.sendAction).not.toHaveBeenCalled()
    },
  )

  it('draws the sent-back note under the returned badge and removes Send back', () => {
    const { updateBatch } = mountPage({ rows: [RETURNED_ROW] })
    expect(element(SEND_BACK_OPENER, row()).textContent).toBe('Send back')
    expect(row().querySelector(SENT_BACK_STATUS)).toBeNull()
    updateBatch(SENT_BACK_BATCH)
    const detail = element(SENT_BACK_STATUS, row())
    expect(detail.textContent).toBe(
      'Sent back — the nightly transfer moves it by the retention rule',
    )
    expect(detail.previousElementSibling?.textContent?.trim()).toBe(
      'Returned to the database',
    )
    expect(row().querySelector(SEND_BACK_OPENER)).toBeNull()
  })

  it('gives the return refusal precedence over the sent-back note', () => {
    const returnRefusal = 'Month 2025-09 could not be read from the archive.'
    mountPage({
      rows: [
        { ...ROW, slots: { batch: { ...SENT_BACK_BATCH, returnRefusal } } },
      ],
    })
    expect(row().textContent).toContain(returnRefusal)
    expect(row().querySelector(SENT_BACK_STATUS)).toBeNull()
  })

  it('keeps Send back ready for a manual retry after 30 seconds without a reply', async () => {
    vi.useFakeTimers()
    const { connection } = mountPage({ rows: [RETURNED_ROW] })
    const { dialog } = openConfirmation(SEND_BACK_OPENER)
    const confirm = element<HTMLButtonElement>(SEND_BACK_CONFIRM, dialog)
    fireEvent.click(confirm)
    await act(async () => vi.advanceTimersByTimeAsync(29_999))
    expect(dialog.querySelector(ACTION_ERROR)).toBeNull()
    expect(confirm.getAttribute('aria-disabled')).toBe('true')

    await act(async () => vi.advanceTimersByTimeAsync(1))
    expect(screen.getByRole('dialog')).toBe(dialog)
    expect(element(ACTION_ERROR, dialog).textContent?.trim()).toBe(
      'The action timed out.',
    )
    expect(row().querySelector(SEND_BACK_OPENER)).not.toBeNull()
    expect(confirm.disabled).toBe(false)
    expect(confirm.hasAttribute('aria-disabled')).toBe(false)
    expect(connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('reports an unknown send-back result when the live row changes before disconnect', async () => {
    const h = mountPage({ rows: [RETURNED_ROW] })
    const { dialog } = openConfirmation(SEND_BACK_OPENER)
    const confirm = element<HTMLButtonElement>(SEND_BACK_CONFIRM, dialog)
    fireEvent.click(confirm)
    h.updateBatch(SENT_BACK_BATCH)
    expect(row().querySelector(SENT_BACK_STATUS)).not.toBeNull()

    await act(async () => h.emit('state', 'reconnecting'))
    expect(screen.getByRole('dialog')).toBe(dialog)
    expect(element(ACTION_ERROR, dialog).textContent?.trim()).toBe(
      'The connection dropped before a reply arrived. The result is unknown.',
    )
    expect(confirm.disabled).toBe(true)
    fireEvent.click(confirm)
    expect(h.connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('clears a refusal when opening a fresh confirmation', async () => {
    const h = mountPage({ rows: [ARCHIVED_ROW] })
    const { dialog } = openConfirmation(OPENER)
    fireEvent.click(element(CONFIRM, dialog))
    await h.answer('actionError', 'The archive is being backed up.')
    expect(element(ACTION_ERROR, dialog).textContent).toContain(
      'being backed up',
    )
    fireEvent.click(element(CANCEL, dialog))
    const reopened = openConfirmation(OPENER).dialog
    expect(reopened.querySelector(ACTION_ERROR)).toBeNull()
    expect(h.connection.sendAction).toHaveBeenCalledOnce()
  })

  it('shows the archive empty message for an unfiltered window with no batches', () => {
    mountPage({ rows: [] })
    expect(screen.getAllByText('Archive is empty')).not.toHaveLength(0)
    expect(
      screen.getAllByText(
        'A month moved out of the database appears here as one batch.',
      ),
    ).not.toHaveLength(0)
    expect(document.querySelector(ROW_SELECTOR)).toBeNull()
  })

  it('searches by month and draws an empty search result', () => {
    const h = mountPage()
    const search = screen.getByRole('searchbox', {
      name: 'Month, e.g. 2025-09',
    })
    const month = '2025-10'
    fireEvent.change(search, { target: { value: month } })
    expect(h.connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: { search: month } }),
    )
    h.pushWindow([], { search: month })
    expect(screen.queryAllByText('Archive is empty')).toHaveLength(0)
    expect(screen.getAllByText('Nothing found')).not.toHaveLength(0)
  })

  it('sends and clears Only returned and distinguishes an empty filter result', () => {
    const h = mountPage()
    const filter = screen.getByLabelText<HTMLInputElement>('Only returned')
    expect(filter.checked).toBe(false)
    fireEvent.click(filter)
    expect(h.connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({
        filter: { [CHANGE_LOG_ARCHIVE_RETURNED_FILTER]: true },
      }),
    )
    h.pushWindow([], { [CHANGE_LOG_ARCHIVE_RETURNED_FILTER]: true })
    expect(screen.queryAllByText('Archive is empty')).toHaveLength(0)
    expect(screen.getAllByText('Nothing found')).not.toHaveLength(0)
    expect(document.querySelector(ROW_SELECTOR)).toBeNull()
    fireEvent.click(filter)
    expect(h.connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: {} }),
    )
  })
})
