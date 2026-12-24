import { flushPromises, mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  CHANGE_LOG_ARCHIVE_RETURNED_FILTER,
  CHANGE_LOG_BATCH_MONTH_FIELD,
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

import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosChangeLogArchivePage from './HilosChangeLogArchivePage.vue'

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
  // The window server answers every window request with the rows the page opened on.
  const windows = createTableWindowServer({
    page: PAGE,
    tables: {
      [TABLE]: {
        rows,
        limit: 25,
        sort: [{ field: CHANGE_LOG_BATCH_MONTH_FIELD, direction: 'desc' }],
      },
    },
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
  const context = markRaw<HilosChangeLogReceiptContext>({
    connection: actionConnection,
    scopes,
    actions: new ActionLifecycle(actionConnection),
  })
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
  const wrapper = mount(HilosChangeLogArchivePage, {
    attachTo: document.body,
    props: { context },
    global: { provide: { [hilosRouterKey as symbol]: router() } },
  })
  releases.push(() => wrapper.unmount(), releaseAdminAccess)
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
  await nextTick()
  return { wrapper, connection, emit, updateBatch, setSessionAdmin }
}

describe('HilosChangeLogArchivePage', () => {
  it.each([false, true])(
    'shows the same read-only window with viewer mode %s',
    async (viewer) => {
      const { wrapper, connection } = await mountPage({ viewer })
      expect(hilosAdminAccess.get()).toBe(viewer ? 'view' : 'full')
      const heading = wrapper.get('h1')
      const table = wrapper.get('table')
      expect(wrapper.findAll('h1')).toHaveLength(1)
      expect(heading.text()).toBe('Change Log')
      expect(table.attributes('aria-labelledby')).toBe(heading.attributes('id'))
      const headers = table.findAll('thead th')
      expect(headers[0]?.attributes('aria-sort')).toBe('descending')
      expect(headers.slice(0, 5).map((header) => header.text())).toEqual([
        'Month',
        'Records',
        'Weight',
        'File size',
        'Where',
      ])
      const row = table.get(`[data-id="hilos-table-row-${ROW.rowKey}"]`)
      expect(
        row
          .findAll('td')
          .slice(0, 5)
          .map((cell) => cell.text()),
      ).toEqual([
        'September 2025',
        '1.2M',
        '1.5 KB',
        '—',
        'Moving to the archive',
      ])
      expect(row.get('i').attributes('aria-hidden')).toBe('true')
      expect(row.findAll('td')[5]?.text()).toBe(
        'Wait until the transfer finishes',
      )
      expect(row.find('button, a, input').exists()).toBe(false)
      expect(wrapper.find('[data-id="hilos-table-main-action"]').exists()).toBe(
        false,
      )
      expect(wrapper.text()).not.toContain('Archive is empty')
      expect(connection.sendTableViewport).not.toHaveBeenCalled()
    },
  )

  it('updates the state and file size from a live row mutation', async () => {
    const { wrapper, connection, updateBatch } = await mountPage()
    updateBatch(ARCHIVED_BATCH)
    await nextTick()

    const cells = wrapper.get(ROW_SELECTOR).findAll('td')
    expect(cells[3]?.text()).toBe('512 B')
    expect(cells[4]?.text()).toBe('In the archive')
    expect(wrapper.get(`${ROW_SELECTOR} ${OPENER}`).text()).toBe(
      'Return to the database',
    )
    expect(connection.sendTableViewport).not.toHaveBeenCalled()
  })

  it.each(['archived', 'returned'])(
    'leaves the action cell empty for an ineligible %s batch',
    async (state) => {
      const { wrapper } = await mountPage({
        rows: [{ ...ROW, slots: { batch: { ...BATCH, state } } }],
      })
      const actions = wrapper.get(ROW_SELECTOR).findAll('td')[5]
      expect(actions?.text()).toBe('')
      expect(actions?.find('button').exists()).toBe(false)
    },
  )

  it('updates the background refusal below the badge and keeps the return action', async () => {
    const { wrapper, updateBatch } = await mountPage({ rows: [ARCHIVED_ROW] })
    const refusal = 'Month 2025-09 could not be read from the archive.'
    updateBatch({ ...ARCHIVED_BATCH, returnRefusal: refusal })
    await nextTick()

    const row = wrapper.get(ROW_SELECTOR)
    const reason = row.get(
      `[data-id="hilos-change-log-batch-refusal-${BATCH.month}"]`,
    )
    expect(reason.text()).toBe(refusal)
    expect(reason.element.previousElementSibling?.textContent?.trim()).toBe(
      'In the archive',
    )
    expect(row.get<HTMLButtonElement>(OPENER).element.disabled).toBe(false)
  })

  it('shows database figures, keeps a refused confirmation open, and toasts the accepted retry', async () => {
    const { wrapper, connection, emit, updateBatch } = await mountPage({
      rows: [ARCHIVED_ROW],
    })
    await wrapper.get(`${ROW_SELECTOR} ${OPENER}`).trigger('click')
    const body = document.querySelector(DIALOG_BODY)!
    expect(body.closest('[role="dialog"]')?.getAttribute('aria-label')).toBe(
      'Return September 2025 to the database',
    )
    expect(body.textContent).toContain('1.2M records, 1.5 KB')
    expect(body.textContent).not.toContain('512 B')
    expect(connection.sendTableRowFocus).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      ROW.rowKey,
    )

    const confirm = document.querySelector<HTMLButtonElement>(CONFIRM)!
    confirm.click()
    await nextTick()
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(document.querySelector<HTMLButtonElement>(CANCEL)?.disabled).toBe(
      true,
    )
    expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
      'hilos_change_log_batch_return',
      { month: '2025-09' },
      expect.any(String),
    )
    const reason =
      'The archive is being backed up: return month 2025-09 when the backup is done'
    emit('actionError', {
      action: 'hilos_change_log_batch_return',
      requestId: connection.sendAction.mock.lastCall?.[2],
      reason,
    })
    await flushPromises()
    expect(
      body.querySelector('[data-id="hilos-change-log-batch-return-error"]')
        ?.textContent,
    ).toContain(reason)
    expect(document.querySelector(DIALOG_BODY)).toBe(body)
    expect(confirm.disabled).toBe(false)
    expect(confirm.hasAttribute('aria-disabled')).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    confirm.focus()
    confirm.click()
    await nextTick()
    expect(document.activeElement).toBe(confirm)
    updateBatch({ ...ARCHIVED_BATCH, state: 'returning', canReturn: false })
    await nextTick()
    expect(confirm.disabled).toBe(true)
    expect(document.activeElement).toBe(body.closest('[role="dialog"]'))

    const message = 'Month 2025-09 is returning to the database'
    emit('actionSuccess', {
      action: 'hilos_change_log_batch_return',
      requestId: connection.sendAction.mock.lastCall?.[2],
      message,
    })
    await flushPromises()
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
    const row = wrapper.get(ROW_SELECTOR)
    expect(row.text()).toContain('Returning to the database')
    expect(row.text()).toContain('Wait until the transfer finishes')
    expect(row.find(OPENER).exists()).toBe(false)
  })

  it('moves focus to Cancel when a live batch update disables confirmation', async () => {
    const { wrapper, connection, updateBatch } = await mountPage({
      rows: [ARCHIVED_ROW],
    })
    await wrapper.get(`${ROW_SELECTOR} ${OPENER}`).trigger('click')
    await nextTick()
    const confirm = document.querySelector<HTMLButtonElement>(CONFIRM)!
    confirm.focus()
    expect(document.activeElement).toBe(confirm)

    updateBatch({ ...ARCHIVED_BATCH, state: 'returning', canReturn: false })
    await nextTick()

    const body = document.querySelector(DIALOG_BODY)!
    expect(
      body
        .querySelector('[data-id="hilos-change-log-batch-return-notice"]')
        ?.textContent?.trim(),
    ).toBe('This month is no longer in the archive.')
    expect(confirm.disabled).toBe(true)
    const cancel = document.querySelector<HTMLButtonElement>(CANCEL)!
    expect(document.activeElement).toBe(cancel)
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    cancel.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await nextTick()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
  })

  it('keeps focus in the open confirmation when the session becomes a viewer', async () => {
    const { wrapper, setSessionAdmin } = await mountPage({
      rows: [ARCHIVED_ROW],
      adminViewMode: true,
    })
    expect(hilosAdminAccess.get()).toBe('full')
    const opener = wrapper.get<HTMLButtonElement>(`${ROW_SELECTOR} ${OPENER}`)
    opener.element.focus()
    await opener.trigger('click')
    await nextTick()
    const dialog = document
      .querySelector(DIALOG_BODY)!
      .closest('[role="dialog"]')!
    const confirm = dialog.querySelector<HTMLButtonElement>(CONFIRM)!
    const cancel = dialog.querySelector<HTMLButtonElement>(CANCEL)!
    const onCancelFocus = vi.fn()
    cancel.addEventListener('focus', () => onCancelFocus(confirm.disabled))
    expect(confirm.disabled).toBe(false)
    confirm.focus()
    expect(document.activeElement).toBe(confirm)

    setSessionAdmin(false)
    await nextTick()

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
    document.activeElement?.dispatchEvent(tab)
    expect(tab.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(
      dialog.querySelector('[aria-label="Close"]'),
    )

    document.activeElement?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await nextTick()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
    expect(document.activeElement).toBe(opener.element)
  })

  it('lets a viewer open the card confirmation with the mode banner describing the disabled submit', async () => {
    const { wrapper, connection } = await mountPage({
      rows: [ARCHIVED_ROW],
      viewer: true,
    })
    const opener = wrapper.get<HTMLButtonElement>(
      `[data-id="hilos-table-card-${ROW.rowKey}"] ${OPENER}`,
    )
    expect(opener.element.disabled).toBe(false)
    expect(opener.text()).toBe('Return to the database')
    await opener.trigger('click')

    expect(document.querySelector(DIALOG_BODY)?.textContent).toContain(
      '1.2M records, 1.5 KB',
    )
    const confirm = document.querySelector<HTMLButtonElement>(CONFIRM)!
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    const cancel = document.querySelector<HTMLButtonElement>(CANCEL)!
    expect(cancel.disabled).toBe(false)
    cancel.click()
    await nextTick()
    expect(document.querySelector(DIALOG_BODY)).toBeNull()
  })

  it('updates the sent-back status and clears the action from the live row', async () => {
    const { wrapper, updateBatch } = await mountPage({ rows: [RETURNED_ROW] })
    const row = wrapper.get(ROW_SELECTOR)
    const opener = row.get<HTMLButtonElement>(SEND_BACK_OPENER)
    expect(opener.text()).toBe('Send back')
    expect(opener.attributes('aria-haspopup')).toBe('dialog')
    expect(row.find(SENT_BACK_STATUS).exists()).toBe(false)

    updateBatch(SENT_BACK_BATCH)
    await nextTick()
    const detail = row.get(SENT_BACK_STATUS)
    expect(detail.text()).toBe(
      'Sent back — the nightly transfer moves it by the retention rule',
    )
    expect(detail.element.previousElementSibling?.textContent?.trim()).toBe(
      'Returned to the database',
    )
    expect(row.find(SEND_BACK_OPENER).exists()).toBe(false)
  })

  it('shows the return refusal ahead of the sent-back status', async () => {
    const returnRefusal = 'Month 2025-09 could not be read from the archive.'
    const { wrapper } = await mountPage({
      rows: [
        { ...ROW, slots: { batch: { ...SENT_BACK_BATCH, returnRefusal } } },
      ],
    })
    const row = wrapper.get(ROW_SELECTOR)
    expect(row.text()).toContain(returnRefusal)
    expect(row.find(SENT_BACK_STATUS).exists()).toBe(false)
  })

  it('keeps the send-back refusal in the dialog and toasts the accepted retry', async () => {
    const { wrapper, connection, emit } = await mountPage({
      rows: [RETURNED_ROW],
    })
    const row = wrapper.get(ROW_SELECTOR)
    await row.get(SEND_BACK_OPENER).trigger('click')
    const body = document.querySelector(SEND_BACK_BODY)!
    expect(body.closest('[role="dialog"]')?.getAttribute('aria-label')).toBe(
      'Send September 2025 back to the archive',
    )
    expect(body.textContent).toContain(
      'The batch stays in the database at your word. Send it back and the nightly transfer moves it by the retention rule — it then disappears from the feed and table history again.',
    )
    expect(body.textContent).toContain(
      'In the archive it stays whole: you can return it at any time.',
    )

    const confirm =
      document.querySelector<HTMLButtonElement>(SEND_BACK_CONFIRM)!
    confirm.click()
    await nextTick()
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    const action = 'hilos_change_log_batch_send_back'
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
    await flushPromises()
    expect(document.querySelector(SEND_BACK_BODY)).toBe(body)
    expect(
      body.querySelector('[data-id="hilos-change-log-batch-send-back-error"]')
        ?.textContent,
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
    await flushPromises()
    expect(connection.sendAction).toHaveBeenCalledTimes(2)
    expect(document.querySelector(SEND_BACK_BODY)).toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message, severity: 'success' },
    ])
    expect(row.find(SEND_BACK_OPENER).exists()).toBe(true)
    expect(row.find(SENT_BACK_STATUS).exists()).toBe(false)
  })

  it('keeps the send-back dialog ready for a manual retry after 30 seconds without a reply', async () => {
    vi.useFakeTimers()
    const { wrapper, connection } = await mountPage({ rows: [RETURNED_ROW] })
    const row = wrapper.get(ROW_SELECTOR)
    await row.get(SEND_BACK_OPENER).trigger('click')
    const body = document.querySelector(SEND_BACK_BODY)!
    const confirm =
      document.querySelector<HTMLButtonElement>(SEND_BACK_CONFIRM)!

    confirm.click()
    await vi.advanceTimersByTimeAsync(29_999)
    expect(body.querySelector(ACTION_ERROR)).toBeNull()
    expect(confirm.getAttribute('aria-disabled')).toBe('true')

    await vi.advanceTimersByTimeAsync(1)
    expect(document.querySelector(SEND_BACK_BODY)).toBe(body)
    expect(body.querySelector(ACTION_ERROR)?.textContent?.trim()).toBe(
      'The action timed out.',
    )
    expect(row.find(SEND_BACK_OPENER).exists()).toBe(true)
    expect(confirm.disabled).toBe(false)
    expect(confirm.hasAttribute('aria-disabled')).toBe(false)
    expect(connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('reports an unknown send-back result when the live row changes before the connection drops', async () => {
    const { wrapper, connection, emit, updateBatch } = await mountPage({
      rows: [RETURNED_ROW],
    })
    const row = wrapper.get(ROW_SELECTOR)
    await row.get(SEND_BACK_OPENER).trigger('click')
    const body = document.querySelector(SEND_BACK_BODY)!
    const confirm =
      document.querySelector<HTMLButtonElement>(SEND_BACK_CONFIRM)!

    confirm.click()
    updateBatch(SENT_BACK_BATCH)
    await nextTick()
    expect(row.find(SENT_BACK_STATUS).exists()).toBe(true)

    emit('state', 'reconnecting')
    await flushPromises()
    expect(document.querySelector(SEND_BACK_BODY)).toBe(body)
    expect(body.querySelector(ACTION_ERROR)?.textContent?.trim()).toBe(
      'The connection dropped before a reply arrived. The result is unknown.',
    )
    expect(confirm.disabled).toBe(true)
    confirm.click()
    expect(connection.sendAction).toHaveBeenCalledOnce()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('lets a viewer open the send-back dialog and describes the disabled confirmation', async () => {
    const { wrapper, connection } = await mountPage({
      rows: [RETURNED_ROW],
      viewer: true,
    })
    const opener = wrapper.get<HTMLButtonElement>(
      `${ROW_SELECTOR} ${SEND_BACK_OPENER}`,
    )
    expect(opener.element.disabled).toBe(false)
    await opener.trigger('click')
    const dialog = document
      .querySelector(SEND_BACK_BODY)!
      .closest('[role="dialog"]')!
    const confirm = dialog.querySelector<HTMLButtonElement>(SEND_BACK_CONFIRM)!
    expect(confirm.textContent?.trim()).toBe('Send back')
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirm.click()
    expect(connection.sendAction).not.toHaveBeenCalled()
    const cancel = dialog.querySelector<HTMLButtonElement>(SEND_BACK_CANCEL)!
    expect(cancel.textContent?.trim()).toBe('Keep in the database')
    expect(cancel.disabled).toBe(false)
    cancel.click()
    await nextTick()
    expect(document.querySelector(SEND_BACK_BODY)).toBeNull()
  })

  it('shows the archive empty message for an unfiltered window with no batches', async () => {
    const { wrapper } = await mountPage({ rows: [] })
    expect(wrapper.text()).toContain('Archive is empty')
    expect(wrapper.text()).toContain(
      'A month moved out of the database appears here as one batch.',
    )
    expect(wrapper.find(ROW_SELECTOR).exists()).toBe(false)
  })

  it('sends the returned filter while checked and clears its key when unchecked', async () => {
    const { wrapper, connection } = await mountPage()
    const filter = wrapper.get<HTMLInputElement>(
      `[data-id="hilos-table-filter-${CHANGE_LOG_ARCHIVE_RETURNED_FILTER}"]`,
    )
    expect(wrapper.get(`label[for="${filter.attributes('id')}"]`).text()).toBe(
      'Only returned',
    )
    expect(filter.element.checked).toBe(false)
    await filter.setValue(true)
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: { returned: true } }),
    )
    await filter.setValue(false)
    expect(connection.sendTableViewport).toHaveBeenLastCalledWith(
      PAGE,
      TABLE,
      expect.objectContaining({ filter: {} }),
    )
  })
})
