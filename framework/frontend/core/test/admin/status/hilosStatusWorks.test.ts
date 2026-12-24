import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { statusOverviewSchema } from '../../../src/admin/status/hilosStatus.js'
import {
  statusWorkSchema,
  statusWorksDataSchema,
  resolveHilosStatusWorkRow,
} from '../../../src/admin/status/hilosStatusWorks.js'
import {
  createHilosStatusWorksState,
  createHilosStatusWorksTable,
  createHilosStatusWorkCreate,
  createHilosStatusWorkEdit,
  createHilosStatusWorkCancel,
  HILOS_STATUS_WORK_ACTION_COPY,
  type HilosStatusWorkCreate,
  type HilosStatusWorkForm,
  type HilosStatusWorkRequest,
  type HilosStatusWorkRow,
} from '../../../src/admin/status/index.js'
import { HILOS_VIEW_MODE_COPY } from '../../../src/state/viewMode.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../../src/state/signal.js'
import { hilosToasts } from '../../../src/state/toasts.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { bindTimeZoneState } from '../../../src/timeZone/timeZoneState.js'
import { bindTabLanguageState } from '../../../src/language/tabLanguageState.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import { harness, openStatusWireSocket, overview } from './fixtures.js'
import { turnThePage } from '../../routing/turnThePage.js'
import { normalizeTableRow } from '../../../src/state/normalizer.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createModalController } from '../../../src/primitives/modal.js'
import type { DateTimePickerController } from '../../../src/primitives/dateTimePicker.js'
import type {
  DateTimePickerEdge,
  DateTimePickerNumericPart,
} from '../../../src/primitives/dateTimePickerValue.js'
import { applyServerTime } from '../../../src/session/serverClock.js'

const work = {
  id: 'opaque-public-id',
  title: 'Upgrade',
  description: null,
  componentKeys: ['service'],
  startsAt: 10000,
  endsAt: 20000,
}

const page = 'hilos_status_works'
const tableKey = 'hilosStatusWorks'
const openingSort = [{ field: 'startsAt', direction: 'asc' as const }]
const announcement: HilosStatusWorkRow = {
  id: 7,
  publicId: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
  title: 'Database upgrade',
  description: null,
  componentKeys: ['service'],
  startsAt: Date.UTC(2031, 0, 2, 3, 4, 5),
  endsAt: Date.UTC(2031, 0, 2, 4, 5, 6),
  version: 1,
  canceledAt: null,
  consumedAt: null,
  expiredAt: null,
  lastMailQueuedAt: null,
}
const row = (value = announcement) => ({
  rowKey: String(value.id),
  slots: { work: value },
})
const catalog = {
  components: [
    { componentKey: 'service', name: 'Service' },
    { componentKey: 'database', name: 'Database' },
    { componentKey: 'queue', name: 'Queue' },
  ],
  upcomingCount: 1,
  nextWork: {
    ...work,
    id: announcement.publicId,
    startsAt: announcement.startsAt,
    endsAt: announcement.endsAt,
  },
}
const filledForm: HilosStatusWorkForm = {
  title: '  Database upgrade  ',
  description: '   ',
  componentKeys: ['service'],
}

/** The six numeric parts of a window edge, in the order of its local text. */
const windowParts: readonly DateTimePickerNumericPart[] = [
  'year',
  'month',
  'day',
  'hour',
  'minute',
  'second',
]

/** A local date-time as a person types it into one edge; seconds are optional. */
const typedWindow = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/

/**
 * The texts of an edge's numeric parts, in the order of its local text.
 *
 * @param picker The window picker of one opening.
 * @param edge The edge to read.
 */
function edgeTexts(
  picker: DateTimePickerController<'datetime', 'range'>,
  edge: DateTimePickerEdge,
): (string | undefined)[] {
  const endpoint = picker.state.get()[edge]
  return windowParts.map(
    (name) => endpoint.parts.find((part) => part.part === name)?.text,
  )
}

/**
 * Type a local date-time into one edge of a form's window picker, part by
 * part; seconds left out type as 00, and empty text clears the edge.
 *
 * @param form The create or edit form whose picker takes the text.
 * @param edge The edge to type into.
 * @param text 'YYYY-MM-DDTHH:mm[:ss]', or '' to clear the edge.
 */
function typeWindow(
  form: Pick<HilosStatusWorkCreate, 'windowPicker'>,
  edge: DateTimePickerEdge,
  text: string,
): void {
  const picker = form.windowPicker.get()!
  if (text === '') {
    picker.setEndpointValue(edge, null)
    return
  }
  const groups = typedWindow.exec(text)!.slice(1)
  windowParts.forEach((part, index) =>
    picker.setPartText(edge, part, groups[index] ?? '00'),
  )
}

/**
 * Fill a form whole: the text of filledForm and the announcement's window as
 * a UTC reader types it.
 *
 * @param form The create or edit form to fill.
 */
function fillForm(
  form: Pick<HilosStatusWorkCreate, 'windowPicker' | 'patchForm'>,
): void {
  form.patchForm(filledForm)
  typeWindow(form, 'start', '2031-01-02T03:04:05')
  typeWindow(form, 'end', '2031-01-02T04:05:06')
}

const wireWorksCatalog = {
  components: [
    { componentKey: 'service', name: 'Service' },
    { componentKey: 'mail', name: 'Mail' },
  ],
  upcomingCount: 1,
  nextWork: {
    ...work,
    id: announcement.publicId,
    title: announcement.title,
    startsAt: announcement.startsAt,
    endsAt: announcement.endsAt,
  },
}

function openWorksWirePage() {
  const { context, socket } = openStatusWireSocket()
  const { connection, scopes } = context
  const user = { type: 'users', id: '1' }
  scopes.session.data.set('currentUser', user)
  scopes.session.entities.upsert(user, { admin: true })
  const releaseAccess = bindAdminAccess(scopes)
  const releaseZone = bindTimeZoneState(connection)
  socket.push('handshake_response', {
    entities: { currentUser: { id: 1, timeZone: 'UTC' } },
  })
  const pages = bindPageScope(connection, scopes)
  pages.releaseOnSession()
  pages.subscribe(HilosPages.STATUS_WORKS)
  const state = createHilosStatusWorksState(context)
  const table = createHilosStatusWorksTable(context)
  state.start()
  table.start()
  return {
    context,
    socket,
    state,
    table,
    showWork(value = announcement) {
      socket.push('page_response', {
        page,
        payload: {
          data: { statusWorks: wireWorksCatalog },
          windows: {
            [tableKey]: {
              rows: [row(value)],
              sort: openingSort,
              filter: {},
              limit: 25,
              totalCount: 1,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
            },
          },
        },
      })
    },
    dispose() {
      table.dispose()
      state.dispose()
      pages.unsubscribe()
      releaseZone()
      releaseAccess()
      connection.close()
    },
  }
}

function workWireProofs(
  { context, socket }: ReturnType<typeof openWorksWirePage>,
  controller: HilosStatusWorkRequest & {
    submit(): Promise<boolean>
  },
  prepare: (refused: boolean) => void,
  message: string,
  reason: string,
) {
  let pending: Promise<boolean>
  const request = (refused: boolean) => (wire: WireContractCase) => {
    prepare(refused)
    socket.send.mockClear()
    pending = controller.submit()
    expect(socket.send).toHaveBeenCalledTimes(1)
    wire.expectSent(String(socket.send.mock.lastCall?.[0]))
  }
  return {
    request: request(false),
    'refused-request': request(true),
    async success({ text }: WireContractCase) {
      const received = vi.fn()
      const off = context.connection.on('actionSuccess', received)
      try {
        socket.emit('message', { data: text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            requestId: controller.requestId.get(),
            message,
          }),
        )
        expect(await pending).toBe(true)
        expect(controller.success.get()).toBe(message)
      } finally {
        off()
      }
    },
    async refused({ text }: WireContractCase) {
      const received = vi.fn()
      const off = context.connection.on('actionError', received)
      try {
        socket.emit('message', { data: text })
        expect(received).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            requestId: controller.requestId.get(),
            reason,
          }),
        )
        expect(await pending).toBe(false)
        expect(controller.error.get()).toBe(reason)
        expect(controller.failure.get()?.outcome).toBe('fail')
      } finally {
        off()
      }
    },
  }
}

function setup(zone = 'UTC') {
  const h = harness(HilosPages.STATUS_WORKS)
  h.context.connection.forgetPageFrames = vi.fn()
  const pages = bindPageScope(h.context.connection, h.scopes)
  pages.subscribe(page)
  const releaseZone = bindTimeZoneState(h.context.connection)
  const setZone = (timeZone: string) =>
    h.emit('projectSignal', {
      type: 'handshake_response',
      data: { entities: { currentUser: { id: 1, timeZone } } },
    })
  setZone(zone)
  const state = createHilosStatusWorksState(h.context)
  const table = createHilosStatusWorksTable(h.context)
  const create = createHilosStatusWorkCreate(h.context, state)
  const edit = createHilosStatusWorkEdit(h.context, table, state)
  const cancel = createHilosStatusWorkCancel(h.context, table)
  for (const controller of [state, table, create, edit, cancel]) {
    controller.start()
    controller.start()
  }
  return {
    ...h,
    state,
    table,
    create,
    edit,
    cancel,
    setZone,
    answer(
      success: boolean,
      data: Record<string, unknown> = {},
      index = h.sent.length - 1,
    ) {
      const sent = h.sent[index]!
      h.emit(success ? 'actionSuccess' : 'actionError', {
        action: sent.action,
        requestId: sent.requestId,
        ...data,
      })
    },
    window(rows = [row()], data: unknown = catalog) {
      h.emit('projectSignal', {
        type: 'page_response',
        data: {
          page,
          payload: {
            data: { statusWorks: data },
            windows: {
              [tableKey]: {
                filter: {},
                rows,
                totalCount: rows.length,
                totalExact: true,
                hasRowsBefore: false,
                hasRowsAfter: false,
                firstAnchor: null,
                lastAnchor: null,
                limit: 25,
                sort: openingSort,
              },
            },
          },
        },
      })
    },
    data(value: unknown) {
      h.emit('projectSignal', {
        type: 'page_response',
        data: { page, payload: { data: { statusWorks: value } } },
      })
    },
    delta(data: Record<string, unknown>) {
      h.emit('tableViewportDelta', { data: { page, tableKey, ...data } })
    },
    update(patch: Partial<HilosStatusWorkRow>) {
      const live =
        table.controller.focusedRow.get() ??
        table.controller.rows.get()[0]?.row ??
        announcement
      h.emit('tableViewportDelta', {
        data: {
          page,
          tableKey,
          kind: 'row_updated',
          rowKey: '7',
          row: row({ ...live, ...patch }),
        },
      })
    },
    dispose() {
      create.dispose()
      edit.dispose()
      cancel.dispose()
      state.dispose()
      table.dispose()
      releaseZone()
      h.releaseAccess()
    },
  }
}

beforeEach(() => vi.useFakeTimers())
afterEach(() => {
  vi.useRealTimers()
  vi.restoreAllMocks()
})

describe('scheduled maintenance wire readers', () => {
  it('reads exact Overview summaries and all announcement knowledge states', () => {
    for (const announcement of [
      null,
      { known: false, work: null },
      { known: true, work: null },
      { known: true, work },
    ]) {
      const wire = overview({
        scheduledWorks: { count: 1, nextWork: work },
        maintenance: {
          phase: 'active',
          operation: 'manual_maintenance',
          startedAt: 12000,
          announcement,
        },
      })
      const parsed = statusOverviewSchema.parse(wire)
      expect(parsed.scheduledWorks).toEqual({ count: 1, nextWork: work })
      expect(parsed.maintenance?.announcement).toEqual(announcement)
      expect(parsed.incidents).toEqual(wire.incidents)
    }
    expect(statusOverviewSchema.parse(overview()).scheduledWorks).toBeNull()
    expect(
      statusOverviewSchema.parse(
        overview({ scheduledWorks: { count: 0, nextWork: null } }),
      ).scheduledWorks,
    ).toEqual({ count: 0, nextWork: null })
  })

  it('keeps required nullable fields strict and refuses private or malformed work data', () => {
    const wire = overview()
    const missing = { ...wire } as Record<string, unknown>
    delete missing.scheduledWorks
    expect(statusOverviewSchema.safeParse(missing).success).toBe(false)
    for (const scheduledWorks of [
      { count: -1, nextWork: null },
      { count: 0 },
      { count: 1, nextWork: { ...work, actorId: 7 } },
      { count: 1, nextWork: { ...work, endsAt: 10000 } },
    ]) {
      expect(
        statusOverviewSchema.safeParse({ ...wire, scheduledWorks }).success,
      ).toBe(false)
    }
    expect(
      statusOverviewSchema.safeParse({
        ...wire,
        maintenance: { phase: 'active', operation: null, startedAt: null },
      }).success,
    ).toBe(false)
  })

  it('resolves only a normalized Work slot with its persisted row identity', () => {
    const h = harness(HilosPages.STATUS)
    const value = {
      ...work,
      id: 7,
      publicId: work.id,
      version: 1,
      canceledAt: null,
      consumedAt: null,
      expiredAt: null,
      lastMailQueuedAt: null,
    }
    try {
      const row = normalizeTableRow(h.scope, {
        rowKey: '7',
        slots: { work: value },
      })
      expect(resolveHilosStatusWorkRow(row, h.scopes)).toEqual(value)
      for (const wire of [
        { rowKey: '8', slots: { work: value } },
        { rowKey: '7', slots: { user: value } },
        { rowKey: '7', slots: { work: { ...value, audience: 9 } } },
      ]) {
        expect(() =>
          resolveHilosStatusWorkRow(normalizeTableRow(h.scope, wire), h.scopes),
        ).toThrow()
      }
    } finally {
      h.releaseAccess()
    }
  })

  it('reads the form catalog and exact admin slot independently of the viewport', () => {
    expect(statusWorksDataSchema.parse(null)).toBeNull()
    expect(
      statusWorksDataSchema.parse({
        components: [{ componentKey: 'service', name: 'Service' }],
        upcomingCount: 1,
        nextWork: work,
      })?.nextWork,
    ).toEqual(work)
    const row = {
      ...work,
      id: 7,
      publicId: work.id,
      version: 2,
      canceledAt: null,
      consumedAt: null,
      expiredAt: null,
      lastMailQueuedAt: 9000,
    }
    expect(statusWorkSchema.parse(row)).toEqual(row)
    expect(
      statusWorkSchema.safeParse({ ...row, mailAudience: 9 }).success,
    ).toBe(false)
  })
})

describe('Works page state and viewport', () => {
  it('applies the complete Works wire response and its first window', async () => {
    await readWireContract('page/hilos_status_works.json').prove({
      'first-response'({ text }) {
        const h = openWorksWirePage()
        try {
          expect(h.state.data.get()).toBeNull()
          h.socket.emit('message', { data: text })

          expect(h.context.scopes.page()?.key).toBe(HilosPages.STATUS_WORKS)
          expect(pageIdentity(h.context.scopes).get()).toMatchObject({
            label: 'Scheduled maintenance',
            pageHeadOwner: { page: HilosPages.STATUS, label: 'Status' },
            pageTabs: [
              { page: HilosPages.STATUS, label: 'Overview' },
              { page: HilosPages.STATUS_WORKS, label: 'Scheduled maintenance' },
              { page: HilosPages.STATUS_HISTORY, label: 'History' },
            ],
          })
          expect(h.state.data.get()).toEqual(wireWorksCatalog)
          expect(
            h.table.controller.rows.get().map((entry) => entry.row),
          ).toEqual([announcement])
          expect(h.context.connection.tableWindowDescriptors()).toHaveProperty(
            tableKey,
          )
        } finally {
          h.dispose()
        }
      },
    })
  })

  it('replays the opening answer at mount and disposes observed rows before the next scope opens', async () => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    scopes.session.data.set('currentUser', { type: 'users', id: '1' })
    scopes.session.entities.upsert({ type: 'users', id: '1' }, { admin: true })
    const releaseAccess = bindAdminAccess(scopes)
    const context = {
      connection,
      scopes,
      actions: new ActionLifecycle(connection),
    }
    const pages = bindPageScope(connection, scopes)
    const releaseZone = bindTimeZoneState(connection)
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe(page)
    socket.push('page_response', {
      page,
      payload: {
        data: { statusWorks: catalog },
        windows: {
          [tableKey]: {
            filter: {},
            rows: [row()],
            totalCount: 1,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: null,
            lastAnchor: null,
            limit: 25,
            sort: openingSort,
          },
        },
      },
    })
    const table = createHilosStatusWorksTable(context)
    const state = createHilosStatusWorksState(context)
    const cancel = createHilosStatusWorkCancel(context, table)
    const offRows = subscribeSignal(table.controller.rows, vi.fn())
    try {
      table.start()
      state.start()
      cancel.start()
      expect(table.controller.rows.get()[0]?.row).toEqual(announcement)
      expect(state.data.get()).toEqual(catalog)
      expect(connection.tableWindowDescriptors()).toHaveProperty(tableKey)
      expect(
        socket.send.mock.calls
          .map(([raw]) => JSON.parse(raw))
          .filter((frame) => frame.type === 'action'),
      ).toEqual([])
      cancel.open('7')
      const pending = cancel.submit()
      const requestId = cancel.requestId.get()
      pages.subscribe(HilosPages.STATUS)
      expect(connection.tableWindowDescriptors()).toEqual({})
      expect(table.controller.rows.get()).toEqual([])
      expect(state.data.get()).toBeNull()
      expect(cancel.opened.get()).toBe(false)
      socket.push('page_response', {
        page: HilosPages.STATUS,
        payload: { data: { heading: 'Overview' } },
      })
      socket.emit('message', {
        data: JSON.stringify({
          type: 'action_success',
          data: { action: 'hilos_status_work_cancel' },
          requestId,
          outcome: 'success',
        }),
      })
      expect(await pending).toBe(false)
      expect(cancel.success.get()).toBeNull()
      table.start()
      state.start()
      cancel.start()
      expect(connection.tableWindowDescriptors()).toEqual({})
      expect(scopes.page()?.key).toBe(HilosPages.STATUS)
    } finally {
      offRows()
      cancel.dispose()
      state.dispose()
      table.dispose()
      releaseZone()
      releaseAccess()
      connection.close()
    }
  })

  it('takes the complete first answer without companion requests, and keeps data independent of Apply', () => {
    const h = setup()
    try {
      expect(h.state.data.get()).toBeNull()
      expect(h.sent).toEqual([])
      expect(h.viewports).toEqual([])
      expect(h.registered.size).toBe(1)
      h.window([row(), row({ ...announcement, id: 8 })])
      expect(h.state.data.get()).toEqual(catalog)
      expect(h.table.controller.rows.get()[0]?.row).toEqual(announcement)
      expect(h.table.controller.descriptor()?.sort).toEqual(openingSort)
      h.delta({
        kind: 'row_moved',
        rowKey: '7',
        row: row({ ...announcement, title: 'Moved' }),
        position: 1,
      })
      h.delta({ kind: 'row_removed', rowKey: '8', reason: 'deleted' })
      expect(h.table.controller.rows.get()[0]?.row?.title).toBe(
        announcement.title,
      )
      expect(h.table.controller.rows.get()[0]?.rowKey).toBe('7')
      expect(h.table.controller.pendingCount.get()).toBe(2)
      const descriptor = h.table.controller.descriptor()
      const requests = [...h.viewports]
      h.data({ ...catalog, upcomingCount: 0, nextWork: null })
      expect(h.state.data.get()?.upcomingCount).toBe(0)
      expect(h.state.data.get()?.nextWork).toBeNull()
      expect(h.table.controller.pendingCount.get()).toBe(2)
      expect(h.table.controller.descriptor()).toEqual(descriptor)
      expect(h.viewports).toEqual(requests)
      expect(h.sent).toEqual([])
      h.table.controller.apply()
      expect(h.table.controller.pendingCount.get()).toBe(0)
      expect(
        h.table.controller.rows.get().find((view) => view.rowKey === '7')?.row
          ?.title,
      ).toBe('Moved')
    } finally {
      h.dispose()
    }
  })

  it('keeps unknown, unavailable and recovered zero separate, without synthesizing a catalog', () => {
    const h = setup()
    try {
      h.window([], null)
      expect(h.state.data.get()).toBeNull()
      for (const value of [undefined, {}, { ...catalog, upcomingCount: -1 }]) {
        h.data(value)
        expect(h.state.data.get()).toBeNull()
      }
      h.data({ ...catalog, upcomingCount: 0, nextWork: null })
      expect(h.state.data.get()?.upcomingCount).toBe(0)
      h.data(null)
      expect(h.state.data.get()).toBeNull()
      h.data(catalog)
      expect(h.state.data.get()?.nextWork?.id).toBe(announcement.publicId)
      expect(h.viewports).toEqual([])
    } finally {
      h.dispose()
    }
  })

  it('offers the component facet, public search and exactly three indexed sorts to a viewer too', () => {
    const h = setup()
    try {
      h.viewer()
      h.window()
      expect(
        h.table.controller.frame.columns
          .get()
          .filter((column) => column.sortable)
          .map((column) => column.key),
      ).toEqual(['startsAt', 'endsAt', 'title'])
      const filter = h.table.controller.frame.filters.get()[0]!.filter
      expect(filter.kind === 'select' && filter.options()).toEqual([
        { value: 'service', label: 'Service' },
        { value: 'database', label: 'Database' },
        { value: 'queue', label: 'Queue' },
      ])
      h.table.controller.setFilter('componentKey', 'database')
      h.table.controller.setSearch('upgrade')
      expect(h.table.controller.descriptor()?.filter).toEqual({
        componentKey: 'database',
        search: 'upgrade',
      })
      for (const field of ['startsAt', 'endsAt', 'title'])
        for (const direction of ['asc', 'desc'] as const) {
          h.table.controller.setOrder([{ field, direction }])
          expect(h.viewports.at(-1)).toEqual([
            page,
            tableKey,
            expect.objectContaining({ sort: [{ field, direction }] }),
          ])
        }
      expect(h.facets).toContainEqual([
        page,
        tableKey,
        { componentKey: ['service', 'database', 'queue'] },
      ])
    } finally {
      h.dispose()
    }
  })
})

describe('Works create, edit and cancel', () => {
  it('sends schedule and applies its success and overlap refusal on the wire', async () => {
    const h = openWorksWirePage()
    const create = createHilosStatusWorkCreate(h.context, h.state)
    try {
      h.showWork()
      create.start()
      await readWireContract('action/hilos_status_work_schedule.json').prove(
        workWireProofs(
          h,
          create,
          () => {
            expect(create.open()).toBe(true)
            fillForm(create)
          },
          'Maintenance scheduled.',
          'This maintenance window overlaps another announcement. Choose a different time.',
        ),
      )
      expect(create.opened.get()).toBe(true)
      expect(create.form.get().title).toBe(filledForm.title)
    } finally {
      create.dispose()
      h.dispose()
    }
  })

  it('sends changes and retains the draft on a stale-version wire refusal', async () => {
    const h = openWorksWirePage()
    const edit = createHilosStatusWorkEdit(h.context, h.table, h.state)
    try {
      h.showWork()
      edit.start()
      await readWireContract('action/hilos_status_work_change.json').prove(
        workWireProofs(
          h,
          edit,
          (refused) => {
            expect(edit.open('7')).toBe(true)
            edit.patchForm({
              title: refused ? 'Earlier draft' : 'Database upgrade revised',
              description: 'Read-only for an hour.',
              componentKeys: ['mail'],
            })
          },
          'Maintenance changed.',
          'This maintenance announcement changed in another window. Review its current values before saving.',
        ),
      )
      expect(edit.opened.get()).toBe(true)
      expect(edit.form.get().title).toBe('Earlier draft')
    } finally {
      edit.dispose()
      h.dispose()
    }
  })

  it('sends cancellation from stale and refreshed work windows on the wire', async () => {
    const h = openWorksWirePage()
    const cancel = createHilosStatusWorkCancel(h.context, h.table)
    try {
      h.showWork()
      cancel.start()
      await readWireContract('action/hilos_status_work_cancel.json').prove(
        workWireProofs(
          h,
          cancel,
          (refused) => {
            if (!refused) {
              expect(cancel.opened.get()).toBe(true)
              cancel.close()
              h.showWork({ ...announcement, version: 2 })
            }
            expect(cancel.open('7')).toBe(true)
          },
          'Maintenance canceled.',
          'This maintenance announcement changed in another window. Review its current values before saving.',
        ),
      )
      expect(cancel.opened.get()).toBe(false)
    } finally {
      cancel.dispose()
      h.dispose()
    }
  })

  it('refuses missing inputs, unknown or duplicate component keys and reversed times without changing the form', async () => {
    const h = setup()
    try {
      h.window()
      h.create.open()
      const filled = ['2031-01-02T03:04:05', '2031-01-02T04:05:06'] as const
      for (const [patch, [start, end]] of [
        [{}, ['', '']],
        [{ ...filledForm, title: ' ' }, filled],
        [{ ...filledForm, componentKeys: [] }, filled],
        [{ ...filledForm, componentKeys: ['unknown'] }, filled],
        [{ ...filledForm, componentKeys: ['service', 'service'] }, filled],
        [filledForm, ['2031-01-02T04:05:06', '2031-01-02T04:05:06']],
        [filledForm, ['2031-01-02T03:04:05', '2031-01-02T02:00:00']],
        [{ ...filledForm, title: 'a'.repeat(201) }, filled],
        [{ ...filledForm, description: 'a'.repeat(2001) }, filled],
      ] as const) {
        h.create.close()
        h.create.open()
        h.create.patchForm(patch)
        typeWindow(h.create, 'start', start)
        typeWindow(h.create, 'end', end)
        const form = h.create.form.get()
        const window = h.create.windowPicker.get()!.state.get()
        expect(h.create.canSubmit.get()).toBe(false)
        expect(await h.create.submit()).toBe(false)
        expect(h.create.form.get()).toBe(form)
        expect(h.create.windowPicker.get()!.state.get()).toBe(window)
      }
      expect(h.sent).toEqual([])
      fillForm(h.create)
      h.create.patchForm({
        ...filledForm,
        title: '🛠'.repeat(200),
        description: '🛠'.repeat(2000),
      })
      expect(h.create.canSubmit.get()).toBe(true)
      h.create.patchForm({ title: '🛠'.repeat(201) })
      expect(h.create.canSubmit.get()).toBe(false)
    } finally {
      h.dispose()
    }
  })

  it('schedules a real entity with the exact DTO, busy guards and only a correlated ack closing it', async () => {
    const h = setup()
    try {
      h.window()
      expect(h.create.open()).toBe(true)
      expect(h.create.dirty.get()).toBe(false)
      fillForm(h.create)
      const pending = h.create.submit()
      expect(h.sent).toEqual([
        {
          action: 'hilos_status_work_schedule',
          requestId: '1',
          data: {
            title: announcement.title,
            description: null,
            componentKeys: ['service'],
            startsAt: announcement.startsAt,
            endsAt: announcement.endsAt,
          },
        },
      ])
      expect(h.create.busy.get()).toBe(true)
      expect(h.create.loading.get()).toBe(false)
      expect(h.create.open()).toBe(false)
      h.create.patchForm({ title: 'double send' })
      expect(await h.create.submit()).toBe(false)
      expect(h.create.form.get().title).toBe(filledForm.title)
      vi.advanceTimersByTime(30)
      expect(h.create.loading.get()).toBe(true)
      h.emit('actionSuccess', {
        action: 'hilos_status_work_schedule',
        requestId: 'wrong',
      })
      expect(h.create.opened.get()).toBe(true)
      h.answer(true)
      expect(await pending).toBe(true)
      expect(h.create.opened.get()).toBe(false)
      expect(h.create.success.get()).toBe(
        HILOS_STATUS_WORK_ACTION_COPY.scheduled,
      )
      expect(h.table.controller.rows.get()).toHaveLength(1)
      expect(h.table.controller.rows.get()[0]?.row?.lastMailQueuedAt).toBeNull()
    } finally {
      h.dispose()
    }
  })

  it('merges the whole baseline, compares lists by content and sends the live version after Keep mine', async () => {
    const h = setup()
    try {
      h.window()
      h.edit.open('7')
      expect(h.focuses.at(-1)).toEqual([page, tableKey, '7'])
      h.edit.patchForm({
        title: 'My title',
        componentKeys: ['database', 'service'],
      })
      typeWindow(h.edit, 'end', '2031-01-02T06:00:00')
      h.update({
        description: 'Their description',
        version: 2,
        lastMailQueuedAt: 100,
      })
      expect(h.edit.form.get().description).toBe('Their description')
      expect(h.edit.form.get().title).toBe('My title')
      expect(h.edit.state.get().conflict).toBe(false)
      h.update({
        componentKeys: ['service', 'database'],
        title: 'Their title',
        startsAt: Date.UTC(2031, 0, 2, 3, 5, 7),
        version: 3,
      })
      expect(h.edit.state.get().fields.componentKeys.conflict).toBe(false)
      expect(edgeTexts(h.edit.windowPicker.get()!, 'start')).toEqual([
        '2031',
        '01',
        '02',
        '03',
        '05',
        '07',
      ])
      expect(h.edit.state.get().fields.title.conflict).toBe(true)
      expect(h.edit.canSave.get()).toBe(false)
      expect(await h.edit.submit()).toBe(false)
      h.edit.keepMine()
      expect(h.edit.canSave.get()).toBe(true)
      const pending = h.edit.submit()
      expect(h.sent).toEqual([
        {
          action: 'hilos_status_work_change',
          requestId: '1',
          data: {
            workId: 7,
            publicId: announcement.publicId,
            expectedVersion: 3,
            title: 'My title',
            description: 'Their description',
            componentKeys: ['database', 'service'],
            startsAt: Date.UTC(2031, 0, 2, 3, 5, 7),
            endsAt: Date.UTC(2031, 0, 2, 6),
          },
        },
      ])
      h.edit.close()
      h.edit.patchForm({ title: 'busy change' })
      expect(h.edit.opened.get()).toBe(true)
      expect(h.edit.form.get().title).toBe('My title')
      h.answer(true)
      expect(await pending).toBe(true)
      expect(h.edit.opened.get()).toBe(false)
      expect(h.focuses.at(-1)).toEqual([page, tableKey, ''])
    } finally {
      h.dispose()
    }
  })

  it('uses Take theirs for text, components and absolute times, advances the snapshot and closes no-op without sending', async () => {
    const h = setup()
    try {
      h.window()
      h.edit.open('7')
      h.edit.patchForm({ title: 'Mine', componentKeys: ['database'] })
      typeWindow(h.edit, 'start', '2031-01-02T02:00:00')
      typeWindow(h.edit, 'end', '2031-01-02T09:00:00')
      h.update({
        title: 'Theirs',
        componentKeys: ['queue'],
        startsAt: Date.UTC(2031, 0, 2, 1),
        endsAt: Date.UTC(2031, 0, 2, 8),
        version: 2,
      })
      for (const key of [
        'title',
        'componentKeys',
        'startsAt',
        'endsAt',
      ] as const)
        expect(h.edit.state.get().fields[key].conflict, key).toBe(true)
      h.edit.takeTheirs()
      expect(h.edit.form.get()).toEqual({
        title: 'Theirs',
        description: '',
        componentKeys: ['queue'],
      })
      const picker = h.edit.windowPicker.get()!
      expect(edgeTexts(picker, 'start')).toEqual([
        '2031',
        '01',
        '02',
        '01',
        '00',
        '00',
      ])
      expect(edgeTexts(picker, 'end')).toEqual([
        '2031',
        '01',
        '02',
        '08',
        '00',
        '00',
      ])
      expect(h.edit.dirty.get()).toBe(false)
      h.update({ lastMailQueuedAt: 9000 })
      expect(h.edit.state.get().conflict).toBe(false)
      expect(h.edit.dirty.get()).toBe(false)
      expect(await h.edit.submit()).toBe(true)
      expect(h.sent).toEqual([])
      expect(h.edit.opened.get()).toBe(false)
      h.edit.open('7')
      expect(h.edit.target.get()?.version).toBe(2)
      expect(h.edit.target.get()?.lastMailQueuedAt).toBe(9000)
    } finally {
      h.dispose()
    }
  })

  it('keeps draft/baseline unchanged on mail-only metadata, and preserves the actual instant of an unedited second', async () => {
    const h = setup()
    try {
      h.window([
        row({
          ...announcement,
          startsAt: announcement.startsAt + 123,
          endsAt: announcement.endsAt + 456,
        }),
      ])
      h.edit.open('7')
      expect(h.edit.dirty.get()).toBe(false)
      expect(Object.keys(h.edit.checkpoint()!.baseline.values)).toEqual([
        'title',
        'description',
        'componentKeys',
        'startsAt',
        'endsAt',
      ])
      h.edit.patchForm({ title: 'Draft' })
      const snapshot = h.edit.checkpoint()!.baseline
      h.update({ lastMailQueuedAt: 999 })
      expect(h.edit.state.get().conflict).toBe(false)
      expect(h.edit.noticeText.get()).toBe('')
      expect(h.edit.checkpoint()!.baseline).toEqual(snapshot)
      expect(h.edit.form.get().title).toBe('Draft')
      expect(h.edit.target.get()?.version).toBe(1)
      const pending = h.edit.submit()
      expect(h.sent[0]?.data).toMatchObject({
        expectedVersion: 1,
        startsAt: announcement.startsAt + 123,
        endsAt: announcement.endsAt + 456,
      })
      expect(await h.edit.submit()).toBe(false)
      h.answer(true)
      expect(await pending).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it('keeps focus and the draft through Apply and an unrelated viewport, then cancels with the live version', async () => {
    const h = setup()
    try {
      h.window([
        row(),
        row({
          ...announcement,
          id: 8,
          publicId: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        }),
      ])
      h.edit.open('7')
      h.edit.patchForm({ title: 'Draft' })
      h.delta({
        kind: 'row_moved',
        rowKey: '7',
        row: row({ ...announcement, description: 'Live', version: 2 }),
        position: 1,
      })
      h.table.controller.apply()
      h.window([row({ ...announcement, id: 8 })])
      expect(h.edit.form.get().title).toBe('Draft')
      expect(h.edit.form.get().description).toBe('Live')
      expect(h.edit.canSave.get()).toBe(true)
      expect(h.focuses.at(-1)).toEqual([page, tableKey, '7'])
      h.edit.close()
      h.window()
      h.cancel.open('7')
      h.update({ description: 'Live description', version: 4 })
      expect(h.cancel.target.get()?.title).toBe(announcement.title)
      expect(h.cancel.canSubmit.get()).toBe(true)
      const pending = h.cancel.submit()
      expect(h.sent[0]).toEqual({
        action: 'hilos_status_work_cancel',
        requestId: '1',
        data: {
          workId: 7,
          publicId: announcement.publicId,
          expectedVersion: 4,
        },
      })
      expect(await h.cancel.submit()).toBe(false)
      expect(h.cancel.opened.get()).toBe(true)
      const notices = vi.fn()
      const off = subscribeSignal(h.cancel.notice, notices)
      h.delta({
        kind: 'row_removed',
        rowKey: '7',
        reason: 'deleted',
        own: true,
      })
      expect(h.cancel.submitAvailable.get()).toBe(true)
      expect(h.cancel.target.get()?.title).toBe(announcement.title)
      expect(h.cancel.blockedReason.get()).toBeNull()
      expect(notices).not.toHaveBeenCalled()
      h.answer(true)
      expect(await pending).toBe(true)
      expect(h.cancel.opened.get()).toBe(false)
      expect(notices).not.toHaveBeenCalled()
      off()
      expect(h.table.controller.rows.get()[0]?.placeholder).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it.each([
    { title: 'Revised announcement' },
    { startsAt: announcement.startsAt + 1_000 },
    { endsAt: announcement.endsAt + 1_000 },
  ])(
    'keeps the captured cancellation blocked after %o changes back',
    async (change) => {
      const h = setup()
      try {
        h.window()
        expect(h.cancel.open('7')).toBe(true)
        const captured = h.cancel.target.get()
        h.update({ ...change, version: 2 })
        expect(h.cancel.target.get()).toBe(captured)
        expect(h.cancel.notice.get()).toEqual({
          kind: 'conflict',
          text: HILOS_STATUS_WORK_ACTION_COPY.cancelChanged,
        })
        h.update({ ...announcement, version: 3 })
        expect(h.cancel.notice.get()?.kind).toBe('conflict')
        expect(h.cancel.submitAvailable.get()).toBe(false)
        expect(await h.cancel.submit()).toBe(false)
        expect(h.sent).toEqual([])
        h.cancel.close()
        expect(h.cancel.open('7')).toBe(true)
        expect(h.cancel.notice.get()).toBeNull()
        expect(h.cancel.canSubmit.get()).toBe(true)
      } finally {
        h.dispose()
      }
    },
  )

  it('watches the captured work again after a refusal arrives before the row goes away', async () => {
    const h = setup()
    try {
      h.window()
      h.cancel.open('7')
      const captured = h.cancel.target.get()
      const pending = h.cancel.submit()
      h.answer(false, refusal)
      await Promise.resolve()
      h.delta({ kind: 'row_removed', rowKey: '7', reason: 'deleted' })
      expect(h.cancel.busy.get()).toBe(true)
      expect(h.cancel.submitAvailable.get()).toBe(true)
      expect(h.cancel.notice.get()).toBeNull()
      expect(await pending).toBe(false)
      expect(h.cancel.busy.get()).toBe(false)
      expect(h.cancel.opened.get()).toBe(true)
      expect(h.cancel.target.get()).toBe(captured)
      expect(h.cancel.error.get()).toBe(refusal.reason)
      expect(h.cancel.notice.get()).toEqual({
        kind: 'deleted',
        text: HILOS_STATUS_WORK_ACTION_COPY.cancelDeleted,
      })
      expect(h.cancel.submitAvailable.get()).toBe(false)
    } finally {
      h.dispose()
    }
  })

  it('keeps the cancellation open with the local failure when dispatch throws', async () => {
    const h = setup()
    try {
      h.window()
      h.cancel.open('7')
      vi.spyOn(h.context.actions, 'dispatch').mockImplementationOnce(() => {
        throw new Error('Socket send failed.')
      })
      expect(await h.cancel.submit()).toBe(false)
      expect(h.cancel.opened.get()).toBe(true)
      expect(h.cancel.busy.get()).toBe(false)
      expect(h.cancel.error.get()).toBe(
        HILOS_STATUS_WORK_ACTION_COPY.localFailure,
      )
      expect(h.cancel.canSubmit.get()).toBe(true)
      expect(h.sent).toEqual([])
    } finally {
      h.dispose()
    }
  })

  it.each(['canceledAt', 'consumedAt', 'expiredAt', 'deleted', 'replacement'])(
    'blocks an edit and cancel on %s while preserving the draft',
    async (kind) => {
      const h = setup()
      try {
        h.window()
        h.edit.open('7')
        h.edit.patchForm({ title: 'Copy this' })
        if (kind === 'deleted')
          h.delta({ kind: 'row_removed', rowKey: '7', reason: 'deleted' })
        else
          h.update(
            kind === 'replacement'
              ? { publicId: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', version: 1 }
              : { [kind]: 100, version: 2 },
          )
        expect(h.edit.state.get().gone).toBe(true)
        expect(h.edit.noticeText.get()).toBe(HILOS_STATUS_WORK_ACTION_COPY.gone)
        expect(h.edit.form.get().title).toBe('Copy this')
        expect(await h.edit.submit()).toBe(false)
        expect(h.edit.opened.get()).toBe(true)
        h.edit.close()
        h.window()
        h.cancel.open('7')
        if (kind === 'deleted')
          h.delta({ kind: 'row_removed', rowKey: '7', reason: 'deleted' })
        else
          h.update(
            kind === 'replacement'
              ? { publicId: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' }
              : { [kind]: 100 },
          )
        expect(await h.cancel.submit()).toBe(false)
        expect(h.cancel.blockedReason.get()).toBe(
          HILOS_STATUS_WORK_ACTION_COPY.cancelDeleted,
        )
        expect(h.sent).toEqual([])
      } finally {
        h.dispose()
      }
    },
  )

  it.each(['create', 'edit', 'cancel'] as const)(
    'preserves %s refusal details, timeout and disconnect without accepting a late ack',
    async (operation) => {
      for (const outcome of ['refusal', 'timeout', 'disconnect']) {
        const h = setup()
        try {
          h.window()
          const controller = h[operation]
          if (operation === 'create') {
            h.create.open()
            fillForm(h.create)
          } else if (operation === 'edit') {
            h.edit.open('7')
            h.edit.patchForm({ title: 'Draft' })
          } else h.cancel.open('7')
          const pending = controller.submit()
          if (outcome === 'refusal')
            h.answer(false, {
              reason: 'This announcement changed. Review it before saving.',
              errorType: 'StaleWork',
              errorDetail: 'Version mismatch',
              errorCode: 'stale',
            })
          else if (outcome === 'timeout') vi.advanceTimersByTime(1000)
          else h.connect('disconnected')
          expect(await pending).toBe(false)
          expect(controller.opened.get()).toBe(true)
          expect(controller.busy.get()).toBe(false)
          expect(controller.unconfirmed.get()).toBe(outcome !== 'refusal')
          expect(controller.error.get()).toBe(
            outcome === 'refusal'
              ? 'This announcement changed. Review it before saving.'
              : HILOS_STATUS_WORK_ACTION_COPY.unconfirmed,
          )
          if (outcome === 'refusal')
            expect(controller.failure.get()?.errorDetail).toBe(
              'Version mismatch',
            )
          h.answer(true)
          await Promise.resolve()
          expect(controller.opened.get()).toBe(true)
          expect(controller.success.get()).toBeNull()
        } finally {
          h.dispose()
        }
      }
    },
  )

  it('blocks view-mode writes, busy edits and unavailable sources with the shared explanation', async () => {
    const h = setup()
    try {
      h.window()
      h.create.open()
      fillForm(h.create)
      h.edit.open('7')
      h.edit.patchForm({ title: 'Draft' })
      h.cancel.open('7')
      h.viewer()
      for (const controller of [h.create, h.edit, h.cancel]) {
        expect(controller.blockedReason.get()).toBe(
          HILOS_VIEW_MODE_COPY.explanation,
        )
        expect(await controller.submit()).toBe(false)
      }
      expect(h.sent).toEqual([])
    } finally {
      h.dispose()
    }
    const other = setup()
    try {
      other.window()
      other.create.open()
      fillForm(other.create)
      other.data(null)
      expect(other.create.canSubmit.get()).toBe(false)
      other.data(catalog)
      other.edit.open('7')
      other.edit.patchForm({ title: 'Draft' })
      other.delta({ kind: 'row_stale', rowKey: '7', staleSources: ['work'] })
      expect(other.edit.canSave.get()).toBe(false)
      other.delta({ kind: 'row_stale', rowKey: '7', staleSources: [] })
      expect(other.edit.canSave.get()).toBe(true)
      other.emit('tableViewportFrozen', { data: { page, tableKey, since: 1 } })
      expect(other.edit.canSave.get()).toBe(false)
      expect(other.edit.form.get().title).toBe('Draft')
    } finally {
      other.dispose()
    }
  })

  it.each(['7', '8'])(
    'does not let an old dialog release another dialog focus on %s or consume its late success',
    async (key) => {
      const h = setup()
      try {
        h.window([row(), row({ ...announcement, id: 8 })])
        h.cancel.open('7')
        const pending = h.cancel.submit()
        h.edit.open(key)
        h.edit.patchForm({ title: 'Another draft' })
        h.answer(true)
        expect(await pending).toBe(false)
        expect(h.cancel.success.get()).toBeNull()
        h.cancel.close()
        expect(h.table.focusKey.get()).toBe(key)
        expect(h.edit.form.get().title).toBe('Another draft')
        expect(h.edit.canSave.get()).toBe(true)
      } finally {
        h.dispose()
      }
    },
  )

  it.each(['create', 'edit', 'cancel'] as const)(
    'disposes %s on scope replacement before an old completion can touch the new page',
    async (operation) => {
      const h = setup()
      try {
        h.window()
        if (operation === 'create') {
          h.create.open()
          fillForm(h.create)
        } else if (operation === 'edit') {
          h.edit.open('7')
          h.edit.patchForm({ title: 'Draft' })
        } else h.cancel.open('7')
        const pending = h[operation].submit()
        h.scopes.openPage(page)
        h.answer(true)
        expect(await pending).toBe(false)
        expect(h[operation].opened.get()).toBe(false)
        expect(h[operation].success.get()).toBeNull()
        expect(h.state.data.get()).toBeNull()
        expect(h.table.controller.rows.get()).toEqual([])
        expect(h.registered.size).toBe(0)
        for (const controller of [h.create, h.edit, h.cancel, h.table, h.state])
          controller.start()
        expect(h.registered.size).toBe(0)
        expect(h.edit.open('7')).toBe(false)
        expect(h.create.open()).toBe(false)
      } finally {
        h.dispose()
        h.dispose()
      }
    },
  )

  it('captures the reader zone per opening, preserves seconds and refuses ambiguous local times', async () => {
    const h = setup('America/New_York')
    try {
      h.window()
      h.edit.open('7')
      expect(h.edit.timeZone.get()).toBe('America/New_York')
      expect(edgeTexts(h.edit.windowPicker.get()!, 'start')).toEqual([
        '2031',
        '01',
        '01',
        '22',
        '04',
        '05',
      ])
      h.edit.patchForm({ title: 'Draft' })
      h.setZone('Asia/Tokyo')
      expect(h.edit.timeZone.get()).toBe('America/New_York')
      const pending = h.edit.submit()
      expect(h.sent[0]?.data).toMatchObject({
        startsAt: announcement.startsAt,
        endsAt: announcement.endsAt,
      })
      h.answer(true)
      expect(await pending).toBe(true)
      h.create.open()
      expect(h.create.timeZone.get()).toBe('Asia/Tokyo')
      h.create.close()
      h.setZone('America/New_York')
      h.create.open()
      h.create.patchForm(filledForm)
      typeWindow(h.create, 'start', '2031-11-02T01:30:00')
      typeWindow(h.create, 'end', '2031-11-02T04:00:00')
      expect(h.create.canSubmit.get()).toBe(false)
      expect(await h.create.submit()).toBe(false)
      typeWindow(h.create, 'start', '2031-03-09T02:30:00')
      typeWindow(h.create, 'end', '2031-03-09T04:00:00')
      expect(h.create.canSubmit.get()).toBe(false)
      expect(h.sent).toHaveLength(1)
    } finally {
      h.dispose()
    }
  })

  it('closes create on a page turn with its schedule in flight; the late replies touch only a toast', async () => {
    const h = setup()
    const toast = vi.spyOn(hilosToasts, 'push').mockReturnValue(1)
    const modal = createModalController({
      busy: () => h.create.busy.get(),
      onClose: () => h.create.close(),
    })
    const reopen = () => {
      expect(h.create.open()).toBe(true)
      modal.reset()
      fillForm(h.create)
    }
    try {
      h.window()
      reopen()
      const first = h.create.submit()
      turnThePage('session')
      expect(h.create.opened.get()).toBe(false)
      expect(h.create.busy.get()).toBe(false)
      reopen()
      h.create.patchForm({ title: 'Next' })
      h.answer(true, {}, 0)
      expect(await first).toBe(false)
      expect(h.create.opened.get()).toBe(true)
      expect(h.create.form.get().title).toBe('Next')
      expect(h.create.success.get()).toBeNull()
      expect(h.create.busy.get()).toBe(false)
      expect(toast).not.toHaveBeenCalled()

      const second = h.create.submit()
      turnThePage('leave')
      expect(h.create.opened.get()).toBe(false)
      reopen()
      h.answer(false, refusal, 1)
      expect(await second).toBe(false)
      expect(h.create.opened.get()).toBe(true)
      expect(h.create.error.get()).toBeNull()
      expect(h.create.failure.get()).toBeNull()
      expect(h.create.busy.get()).toBe(false)
      expect(toast).toHaveBeenCalledExactlyOnceWith(refusal.reason, {
        severity: 'error',
      })
    } finally {
      modal.release()
      h.dispose()
    }
  })

  it('closes cancel on a page turn with its cancellation in flight; the late replies touch only a toast', async () => {
    const h = setup()
    const toast = vi.spyOn(hilosToasts, 'push').mockReturnValue(1)
    const modal = createModalController({
      busy: () => h.cancel.busy.get(),
      onClose: () => h.cancel.close(),
    })
    const reopen = (rowKey: string) => {
      expect(h.cancel.open(rowKey)).toBe(true)
      modal.reset()
    }
    try {
      h.window([
        row(),
        row({
          ...announcement,
          id: 8,
          publicId: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        }),
      ])
      reopen('7')
      const first = h.cancel.submit()
      turnThePage('session')
      expect(h.cancel.opened.get()).toBe(false)
      expect(h.cancel.busy.get()).toBe(false)
      reopen('8')
      h.answer(true, {}, 0)
      expect(await first).toBe(false)
      expect(h.cancel.opened.get()).toBe(true)
      expect(h.cancel.target.get()?.workId).toBe(8)
      expect(h.cancel.success.get()).toBeNull()
      expect(h.cancel.busy.get()).toBe(false)
      expect(toast).not.toHaveBeenCalled()

      const second = h.cancel.submit()
      turnThePage('person')
      expect(h.cancel.opened.get()).toBe(false)
      reopen('7')
      h.answer(false, refusal, 1)
      expect(await second).toBe(false)
      expect(h.cancel.opened.get()).toBe(true)
      expect(h.cancel.target.get()?.workId).toBe(7)
      expect(h.cancel.error.get()).toBeNull()
      expect(h.cancel.failure.get()).toBeNull()
      expect(h.cancel.busy.get()).toBe(false)
      expect(toast).toHaveBeenCalledExactlyOnceWith(refusal.reason, {
        severity: 'error',
      })
    } finally {
      modal.release()
      h.dispose()
    }
  })

  it('lets the edit machine close on a page turn in flight, and toasts the refusal of the closed opening', async () => {
    const h = setup()
    const toast = vi.spyOn(hilosToasts, 'push').mockReturnValue(1)
    try {
      h.window()
      h.edit.open('7')
      h.edit.patchForm({ title: 'Draft' })
      const pending = h.edit.submit()
      expect(h.sent).toHaveLength(1)
      turnThePage('session')
      expect(h.edit.opened.get()).toBe(false)
      h.answer(false, refusal)
      await pending
      expect(h.edit.opened.get()).toBe(false)
      expect(h.edit.error.get()).toBeNull()
      expect(h.edit.busy.get()).toBe(false)
      expect(toast).toHaveBeenCalledExactlyOnceWith(refusal.reason, {
        severity: 'error',
      })
    } finally {
      h.dispose()
    }
  })
})

const refusal = {
  reason: 'This announcement changed. Review it before saving.',
  errorType: 'StaleWork',
  errorDetail: 'Version mismatch',
  errorCode: 'stale',
}

describe('Works window picker', () => {
  it('makes one picker per opening in the opening zone, with the calendar starting on the server day', () => {
    vi.setSystemTime(Date.UTC(2031, 0, 1, 14, 50))
    applyServerTime(Date.UTC(2031, 0, 1, 15, 10))
    const h = setup('Asia/Tokyo')
    try {
      h.window()
      expect(h.create.windowPicker.get()).toBeNull()
      expect(h.edit.windowPicker.get()).toBeNull()
      h.create.open()
      const first = h.create.windowPicker.get()!
      expect(first.labels).toMatchObject({ from: 'Starts', to: 'Ends' })
      expect(first.state.get().start.parts.map((part) => part.part)).toContain(
        'second',
      )
      first.calendar.open()
      const days = first.calendar.state.get().grid!.weeks.flat()
      expect(days.find((day) => day?.today)?.date).toBe('2031-01-02')
      expect(days.find((day) => day?.date === '2031-01-01')?.disabled).toBe(
        true,
      )
      expect(days.find((day) => day?.date === '2031-01-02')?.disabled).toBe(
        false,
      )
      typeWindow(h.create, 'start', '2031-01-02T09:00:00')
      expect(first.state.get().start.result).toEqual({
        status: 'valid',
        value: Date.UTC(2031, 0, 2),
      })
      h.create.close()
      h.create.open()
      const second = h.create.windowPicker.get()!
      expect(second).not.toBe(first)
      expect(second.state.get().start.result).toEqual({ status: 'empty' })
      const old = first.state.get()
      first.setPartText('start', 'year', '2040')
      first.stepPart('end', 'day', 1)
      expect(first.state.get()).toBe(old)
      expect(edgeTexts(second, 'start')).toEqual(['', '', '', '', '', ''])
      h.edit.open('7')
      const edited = h.edit.windowPicker.get()!
      expect(edited).not.toBe(second)
      expect(edgeTexts(edited, 'start')).toEqual([
        '2031',
        '01',
        '02',
        '12',
        '04',
        '05',
      ])
      h.edit.open('7')
      const reopened = h.edit.windowPicker.get()!
      expect(reopened).not.toBe(edited)
      edited.setPartText('start', 'hour', '13')
      expect(edgeTexts(reopened, 'start')).toEqual([
        '2031',
        '01',
        '02',
        '12',
        '04',
        '05',
      ])
      expect(h.edit.dirty.get()).toBe(false)
    } finally {
      h.dispose()
      applyServerTime(Date.now())
    }
  })

  it('starts the calendar on the tab first weekday captured on each opening, and on Monday with no tab language', () => {
    vi.setSystemTime(Date.UTC(2031, 0, 1, 14, 50))
    const h = setup()
    const releaseLanguage = bindTabLanguageState(h.context.connection)
    const tellFirstWeekday = (firstWeekday: number | null) =>
      h.emit('projectSignal', {
        type: 'handshake_response',
        data: {
          entities: { currentUser: { id: 1, timeZone: 'UTC' } },
          data: {
            tabLanguage:
              firstWeekday === null
                ? null
                : {
                    languageId: 1,
                    languageCode: 'en',
                    rtl: false,
                    localeId: 3,
                    localeCode: 'en-US',
                    formats: {
                      date: 'MM/DD/YYYY',
                      time: 'hh:mm:ss A',
                      number: '1,000.00',
                      phone: '+X (XXX) XXX-XXXX',
                      address: 'House Street, City, Region Index',
                      measurement: 'imperial',
                      collation: 'und',
                      firstWeekday,
                    },
                  },
          },
        },
      })
    const firstColumn = (form: Pick<HilosStatusWorkCreate, 'windowPicker'>) => {
      const calendar = form.windowPicker.get()!.calendar
      calendar.open()
      const grid = calendar.state.get().grid!
      return {
        weekday: grid.weekdays[0]!.full,
        days: grid.weeks.map((week) => week[0]?.date ?? null),
      }
    }
    try {
      h.window()
      h.create.open()
      expect(firstColumn(h.create)).toEqual({
        weekday: 'Monday',
        days: [null, '2031-01-06', '2031-01-13', '2031-01-20', '2031-01-27'],
      })
      h.create.close()

      tellFirstWeekday(0)
      h.create.open()
      expect(firstColumn(h.create)).toEqual({
        weekday: 'Sunday',
        days: [null, '2031-01-05', '2031-01-12', '2031-01-19', '2031-01-26'],
      })
      h.edit.open('7')
      expect(firstColumn(h.edit).weekday).toBe('Sunday')

      tellFirstWeekday(1)
      expect(firstColumn(h.create).weekday).toBe('Sunday')
      expect(firstColumn(h.edit).weekday).toBe('Sunday')
      h.edit.open('7')
      expect(firstColumn(h.edit).weekday).toBe('Monday')

      tellFirstWeekday(null)
      h.create.close()
      h.create.open()
      expect(firstColumn(h.create).weekday).toBe('Monday')
    } finally {
      releaseLanguage()
      h.dispose()
    }
  })

  it('keeps an unfinished edge from scheduling while the form counts as changed', async () => {
    const h = setup()
    try {
      h.window()
      h.create.open()
      const picker = h.create.windowPicker.get()!
      picker.setPartText('end', 'day', '02')
      expect(h.create.dirty.get()).toBe(true)
      expect(picker.state.get().end.result).toEqual({ status: 'incomplete' })
      fillForm(h.create)
      expect(h.create.canSubmit.get()).toBe(true)
      picker.setPartText('start', 'minute', '')
      expect(picker.state.get().start.result).toEqual({ status: 'incomplete' })
      expect(edgeTexts(picker, 'end')).toEqual([
        '2031',
        '01',
        '02',
        '04',
        '05',
        '06',
      ])
      expect(h.create.dirty.get()).toBe(true)
      expect(h.create.canSubmit.get()).toBe(false)
      expect(await h.create.submit()).toBe(false)
      expect(h.sent).toEqual([])
    } finally {
      h.dispose()
    }
  })

  it('refuses a skipped hour and an unchosen repeated hour, then sends exactly the chosen occurrence', async () => {
    const h = setup('America/New_York')
    try {
      h.window()
      h.create.open()
      fillForm(h.create)
      expect(h.create.canSubmit.get()).toBe(true)
      const picker = h.create.windowPicker.get()!
      typeWindow(h.create, 'start', '2031-03-09T02:30:00')
      typeWindow(h.create, 'end', '2031-03-09T04:00:00')
      expect(picker.state.get().start.result).toEqual({ status: 'gap' })
      expect(edgeTexts(picker, 'start')).toEqual([
        '2031',
        '03',
        '09',
        '02',
        '30',
        '00',
      ])
      expect(h.create.canSubmit.get()).toBe(false)
      expect(await h.create.submit()).toBe(false)
      typeWindow(h.create, 'start', '2031-11-02T01:30:00')
      typeWindow(h.create, 'end', '2031-11-02T04:00:00')
      expect(picker.state.get().start.result.status).toBe('ambiguous')
      expect(h.create.canSubmit.get()).toBe(false)
      expect(await h.create.submit()).toBe(false)
      expect(h.sent).toEqual([])
      const late = Date.UTC(2031, 10, 2, 6, 30)
      expect(
        picker.state.get().start.offsetChoices.map((choice) => choice.epochMs),
      ).toEqual([Date.UTC(2031, 10, 2, 5, 30), late])
      picker.selectOffset('start', late)
      expect(h.create.canSubmit.get()).toBe(true)
      const pending = h.create.submit()
      expect(h.sent[0]?.data).toMatchObject({
        startsAt: late,
        endsAt: Date.UTC(2031, 10, 2, 9),
      })
      h.answer(true)
      expect(await pending).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it('saves a loaded second occurrence of a repeated hour unchanged when only the title changes', async () => {
    const h = setup('America/New_York')
    const repeated = {
      ...announcement,
      startsAt: Date.UTC(2031, 10, 2, 6, 30),
      endsAt: Date.UTC(2031, 10, 2, 9),
    }
    try {
      h.window([row(repeated)])
      h.edit.open('7')
      expect(edgeTexts(h.edit.windowPicker.get()!, 'start')).toEqual([
        '2031',
        '11',
        '02',
        '01',
        '30',
        '00',
      ])
      h.edit.patchForm({ title: 'Draft' })
      typeWindow(h.edit, 'start', '2031-11-02T01:30:00')
      typeWindow(h.edit, 'end', '2031-11-02T04:00:00')
      expect(h.edit.canSave.get()).toBe(true)
      const pending = h.edit.submit()
      expect(h.sent[0]?.data).toMatchObject({
        title: 'Draft',
        startsAt: repeated.startsAt,
        endsAt: repeated.endsAt,
      })
      h.answer(true)
      expect(await pending).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it('keeps unedited milliseconds when the minutes change in the picker', async () => {
    const h = setup()
    const precise = {
      ...announcement,
      startsAt: Date.UTC(2031, 0, 2, 6, 5, 42, 123),
      endsAt: Date.UTC(2031, 0, 2, 8),
    }
    try {
      h.window([row(precise)])
      h.edit.open('7')
      h.edit.windowPicker.get()!.setPartText('start', 'minute', '10')
      const pending = h.edit.submit()
      expect(h.sent[0]?.data).toMatchObject({
        startsAt: Date.UTC(2031, 0, 2, 6, 10, 42, 123),
        endsAt: precise.endsAt,
      })
      h.answer(true)
      expect(await pending).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it('takes their start into its own edge, keeping the unfinished end and the opening zone', () => {
    const h = setup('America/New_York')
    try {
      h.window()
      h.edit.open('7')
      const picker = h.edit.windowPicker.get()!
      picker.setPartText('start', 'hour', '20')
      picker.setPartText('end', 'minute', '')
      const end = edgeTexts(picker, 'end')
      h.setZone('Asia/Tokyo')
      const theirs = Date.UTC(2031, 0, 2, 2)
      h.update({ startsAt: theirs, version: 2 })
      expect(h.edit.state.get().fields.startsAt.conflict).toBe(true)
      h.edit.takeTheirs()
      expect(h.edit.state.get().conflict).toBe(false)
      expect(picker.state.get().start.result).toEqual({
        status: 'valid',
        value: theirs,
      })
      expect(edgeTexts(picker, 'start')).toEqual([
        '2031',
        '01',
        '01',
        '21',
        '00',
        '00',
      ])
      expect(edgeTexts(picker, 'end')).toEqual(end)
      expect(picker.state.get().end.result).toEqual({ status: 'incomplete' })
      expect(h.edit.timeZone.get()).toBe('America/New_York')
      expect(h.edit.windowPicker.get()).toBe(picker)
    } finally {
      h.dispose()
    }
  })

  it('lands a silent change of the untouched end without touching the start draft', () => {
    const h = setup()
    try {
      h.window()
      h.edit.open('7')
      const picker = h.edit.windowPicker.get()!
      picker.setPartText('start', 'minute', '')
      const start = picker.state.get().start
      const theirs = Date.UTC(2031, 0, 2, 6)
      h.update({ endsAt: theirs, version: 2 })
      expect(h.edit.state.get().conflict).toBe(false)
      expect(picker.state.get().end.result).toEqual({
        status: 'valid',
        value: theirs,
      })
      expect(edgeTexts(picker, 'end')).toEqual([
        '2031',
        '01',
        '02',
        '06',
        '00',
        '00',
      ])
      expect(picker.state.get().start).toEqual(start)
    } finally {
      h.dispose()
    }
  })

  it.each(['baseline', 'incoming'] as const)(
    'keeps a shown start conflict when picker text passes through %s until Keep mine',
    async (passes) => {
      const h = setup()
      try {
        h.window()
        h.edit.open('7')
        const picker = h.edit.windowPicker.get()!
        picker.setPartText('start', 'hour', '05')
        h.update({ startsAt: Date.UTC(2031, 0, 1, 3, 4, 5), version: 2 })
        expect(h.edit.state.get().conflict).toBe(true)
        expect(h.edit.noticeText.get()).toBe(
          HILOS_STATUS_WORK_ACTION_COPY.conflict,
        )

        picker.setPartText('start', 'hour', '')
        expect(picker.state.get().start.result).toEqual({
          status: 'incomplete',
        })
        expect(edgeTexts(picker, 'start')).toEqual([
          '2031',
          '01',
          '02',
          '',
          '04',
          '05',
        ])
        expect(h.edit.state.get().conflict).toBe(true)

        picker.setPartText('start', 'hour', '03')
        expect(edgeTexts(picker, 'start')).toEqual([
          '2031',
          '01',
          '02',
          '03',
          '04',
          '05',
        ])
        expect(picker.state.get().start.result).toEqual({
          status: 'valid',
          value: announcement.startsAt,
        })
        expect(h.edit.state.get().conflict).toBe(true)

        const day = passes === 'baseline' ? 2 : 1
        if (passes === 'incoming') picker.setPartText('start', 'day', '01')
        expect(picker.state.get().start.result).toEqual({
          status: 'valid',
          value: Date.UTC(2031, 0, day, 3, 4, 5),
        })
        expect(h.edit.state.get().conflict).toBe(true)
        expect(h.edit.noticeText.get()).toBe(
          HILOS_STATUS_WORK_ACTION_COPY.conflict,
        )
        expect(h.edit.canSave.get()).toBe(false)
        expect(await h.edit.submit()).toBe(false)
        expect(h.edit.opened.get()).toBe(true)
        expect(h.sent).toHaveLength(0)

        picker.setPartText('start', 'minute', '30')
        expect(edgeTexts(picker, 'start')).toEqual([
          '2031',
          '01',
          passes === 'baseline' ? '02' : '01',
          '03',
          '30',
          '05',
        ])
        expect(h.edit.state.get().conflict).toBe(true)
        expect(h.edit.canSave.get()).toBe(false)
        expect(await h.edit.submit()).toBe(false)
        expect(h.sent).toHaveLength(0)

        const snapshot = picker.state.get()
        h.edit.keepMine()
        expect(picker.state.get()).toBe(snapshot)
        expect(h.edit.state.get().conflict).toBe(false)
        expect(h.edit.canSave.get()).toBe(true)
        const pending = h.edit.submit()
        expect(h.sent).toHaveLength(1)
        expect(h.sent[0]?.data).toEqual({
          workId: announcement.id,
          publicId: announcement.publicId,
          expectedVersion: 2,
          title: announcement.title,
          description: announcement.description,
          componentKeys: announcement.componentKeys,
          startsAt: Date.UTC(2031, 0, day, 3, 30, 5),
          endsAt: announcement.endsAt,
        })
        h.answer(true)
        expect(await pending).toBe(true)
      } finally {
        h.dispose()
      }
    },
  )

  it('leaves the picker untouched on Keep mine and sends the kept edge', async () => {
    const h = setup()
    try {
      h.window()
      h.edit.open('7')
      const picker = h.edit.windowPicker.get()!
      picker.setPartText('start', 'hour', '02')
      h.update({ startsAt: Date.UTC(2031, 0, 2, 1), version: 2 })
      expect(h.edit.state.get().fields.startsAt.conflict).toBe(true)
      const snapshot = picker.state.get()
      h.edit.keepMine()
      expect(picker.state.get()).toBe(snapshot)
      expect(h.edit.canSave.get()).toBe(true)
      const pending = h.edit.submit()
      expect(h.sent[0]?.data).toMatchObject({
        expectedVersion: 2,
        startsAt: Date.UTC(2031, 0, 2, 2, 4, 5),
        endsAt: announcement.endsAt,
      })
      h.answer(true)
      expect(await pending).toBe(true)
    } finally {
      h.dispose()
    }
  })

  it.each(['create', 'edit'] as const)(
    'refuses picker edits while the %s request is in flight and takes them after the answer',
    async (operation) => {
      const h = setup()
      try {
        h.window()
        if (operation === 'create') {
          h.create.open()
          fillForm(h.create)
        } else {
          h.edit.open('7')
          h.edit.patchForm({ title: 'Draft' })
        }
        const controller = h[operation]
        const picker = controller.windowPicker.get()!
        const pending = controller.submit()
        const snapshot = picker.state.get()
        picker.setPartText('start', 'minute', '30')
        picker.stepPart('end', 'hour', 1)
        expect(picker.state.get()).toBe(snapshot)
        h.answer(false, refusal)
        expect(await pending).toBe(false)
        picker.setPartText('start', 'minute', '30')
        picker.stepPart('end', 'hour', 1)
        expect(edgeTexts(picker, 'start')[4]).toBe('30')
        expect(edgeTexts(picker, 'end')[3]).toBe('05')
      } finally {
        h.dispose()
      }
    },
  )

  it('lands an incoming edge while the edit request is in flight', async () => {
    const h = setup()
    try {
      h.window()
      h.edit.open('7')
      h.edit.patchForm({ title: 'Draft' })
      const picker = h.edit.windowPicker.get()!
      const pending = h.edit.submit()
      const theirs = Date.UTC(2031, 0, 2, 6)
      h.update({ endsAt: theirs, version: 2 })
      expect(picker.state.get().end.result).toEqual({
        status: 'valid',
        value: theirs,
      })
      h.answer(false, refusal)
      expect(await pending).toBe(false)
      expect(edgeTexts(picker, 'end')).toEqual([
        '2031',
        '01',
        '02',
        '06',
        '00',
        '00',
      ])
    } finally {
      h.dispose()
    }
  })

  it('keeps the picker, its zone and its draft through a reader-zone change', () => {
    const h = setup('America/New_York')
    try {
      h.window()
      h.create.open()
      const created = h.create.windowPicker.get()!
      created.setPartText('start', 'minute', '30')
      h.edit.open('7')
      const edited = h.edit.windowPicker.get()!
      edited.setPartText('start', 'minute', '30')
      const drafts = [created.state.get(), edited.state.get()]
      h.setZone('Asia/Tokyo')
      expect(h.create.windowPicker.get()).toBe(created)
      expect(h.edit.windowPicker.get()).toBe(edited)
      expect([created.state.get(), edited.state.get()]).toEqual(drafts)
      expect(h.create.timeZone.get()).toBe('America/New_York')
      expect(h.edit.timeZone.get()).toBe('America/New_York')
      expect(edgeTexts(edited, 'start')).toEqual([
        '2031',
        '01',
        '01',
        '22',
        '30',
        '05',
      ])
      typeWindow(h.create, 'start', '2031-01-02T03:04:05')
      expect(created.state.get().start.result).toEqual({
        status: 'valid',
        value: Date.UTC(2031, 0, 2, 8, 4, 5),
      })
    } finally {
      h.dispose()
    }
  })

  it.each(['create', 'edit'] as const)(
    'keeps a late %s answer off the next opening and releases the picker on dispose',
    async (operation) => {
      const h = setup()
      try {
        h.window()
        const reopen = (): void => {
          if (operation === 'create') h.create.open()
          else h.edit.open('7')
        }
        reopen()
        const controller = h[operation]
        fillForm(controller)
        controller.patchForm({ title: 'Draft' })
        const old = controller.windowPicker.get()!
        const pending = controller.submit()
        vi.advanceTimersByTime(1000)
        expect(await pending).toBe(false)
        controller.close()
        reopen()
        const fresh = controller.windowPicker.get()!
        expect(fresh).not.toBe(old)
        fresh.setPartText('start', 'minute', '30')
        const snapshot = fresh.state.get()
        const form = controller.form.get()
        h.answer(true)
        await Promise.resolve()
        expect(fresh.state.get()).toBe(snapshot)
        expect(controller.form.get()).toEqual(form)
        expect(controller.opened.get()).toBe(true)
        expect(controller.success.get()).toBeNull()
        controller.dispose()
        expect(controller.windowPicker.get()).toBe(fresh)
        fresh.setPartText('start', 'minute', '45')
        fresh.stepPart('end', 'hour', 1)
        expect(fresh.state.get()).toBe(snapshot)
      } finally {
        h.dispose()
      }
    },
  )
})
