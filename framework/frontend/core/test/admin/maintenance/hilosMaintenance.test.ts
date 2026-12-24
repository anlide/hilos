import { describe, expect, it, vi } from 'vitest'

import {
  createHilosMaintenanceActions,
  createHilosMaintenanceCircleTable,
  createHilosMaintenanceState,
  HILOS_MAINTENANCE_CIRCLE_COPY,
  HILOS_MAINTENANCE_STATE_COPY,
  HILOS_MAINTENANCE_WATCHDOG_COPY,
  MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
  MAINTENANCE_CIRCLE_ONLINE_FIELD,
  MAINTENANCE_RESTORE_CLOSE_ACTION,
  MAINTENANCE_RESTORE_OPEN_ACTION,
  MAINTENANCE_RESTORE_PASS_ACTION,
  MAINTENANCE_STATE_SIGNAL,
  MAINTENANCE_STATE_SIGNAL_SCHEMAS,
  maintenancePassReplySchema,
  type HilosMaintenanceActions,
  type HilosMaintenancePassReply,
  type HilosMaintenanceCircleTableView,
  type HilosMaintenanceContext,
  type HilosMaintenanceState,
  hilosMaintenanceCard,
  hilosMaintenanceElapsed,
  hilosMaintenanceOtherBrowserLine,
  hilosMaintenancePosition,
  hilosMaintenanceRestoreLadder,
  hilosMaintenanceWatchdogAlert,
  hilosMaintenanceWatchdogThresholds,
  resolveHilosMaintenanceCircleRow,
} from '../../../src/admin/maintenance/hilosMaintenance.js'
import { createHilosMaintenanceCircleRemove } from '../../../src/admin/maintenance/hilosMaintenanceCircleRemove.js'
import { createHilosMaintenanceNodesTable } from '../../../src/admin/maintenance/hilosMaintenanceNodes.js'
import { createHilosMaintenanceWordsTable } from '../../../src/admin/maintenance/hilosMaintenanceWords.js'
import { HILOS_TABLE_ACTIONS_KEY } from '../../../src/table/hilosTableColumn.js'
import { formatMoment } from '../../../src/format/moment.js'
import { bindTimeZoneState } from '../../../src/timeZone/timeZoneState.js'
import type { ActionSuccessSignal } from '../../../src/protocol/parseSignal.js'
import {
  ActionError,
  ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import { Emitter } from '../../../src/connection/events.js'
import {
  HilosConnection,
  type HilosConnectionEventMap,
  type TableWindowDescriptorSource,
} from '../../../src/connection/HilosConnection.js'
import { createHilosConnection } from '../../../src/connection/createHilosConnection.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../src/protocol/constants.js'
import { bindPageScope } from '../../../src/subscription/bindPageScope.js'
import { createTableWindowServer } from '../../../src/testing/index.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'

/** A view whose main action records that it was pressed. */
function circleView(pressed: string[] = []): HilosMaintenanceCircleTableView {
  return {
    openAdd: () => {
      pressed.push('openAdd')
    },
  }
}

/** Build a circle row whose inline `verifierCircle` slot carries the given fields. */
function circleRow(
  rowKey: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { verifierCircle: slot } }
}

/** The row includes an entity slot so page-scope normalization is observable. */
function circleRowWithMember(
  rowKey: string,
  memberId: number,
  online: boolean,
): TableRow {
  return {
    rowKey,
    slots: {
      verifierCircle: {
        identityType: 'password',
        identifier: 'ann@example.test',
        online,
      },
      member: { id: memberId, name: 'Ann' },
    },
  }
}

const CIRCLE_TABLE = 'hilosVerifierCircle'

/** A connection event source that records the factory's outgoing table frames. */
class MaintenanceCircleConnection {
  private readonly emitter = new Emitter<HilosConnectionEventMap>()
  private activeListeners = 0

  readonly registered = new Map<string, TableWindowDescriptorSource>()
  /** The window server answers every window request with the rows standing then. */
  readonly windows = createTableWindowServer({
    page: HilosPages.MAINTENANCE,
    tables: { [CIRCLE_TABLE]: { rows: [], limit: 25 } },
    deliver: (frame) => {
      if (frame.type === 'table_window')
        this.emit('tableWindow', {
          kind: 'tableWindow',
          data: frame.data,
          envelope: { ...frame },
        })
    },
  })
  readonly viewports = this.windows.requests
  readonly rendered: Array<{
    page: string
    tableKey: string
    fields: readonly string[]
  }> = []
  readonly focus: Array<{
    page: string
    tableKey: string
    rowKey: string
  }> = []
  readonly connection: HilosConnection

  constructor() {
    this.connection = {
      on: this.on.bind(this),
      registerTableWindow: (
        tableKey: string,
        source: TableWindowDescriptorSource,
      ) => {
        this.registered.set(tableKey, source)
      },
      unregisterTableWindow: (
        tableKey: string,
        source?: TableWindowDescriptorSource,
      ) => {
        if (source === undefined || this.registered.get(tableKey) === source) {
          this.registered.delete(tableKey)
        }
      },
      sendTableViewport: this.windows.connection.sendTableViewport,
      sendTableRendered: (
        page: string,
        tableKey: string,
        fields: readonly string[],
      ) => {
        this.rendered.push({ page, tableKey, fields })
        return true
      },
      sendTableRowFocus: (page: string, tableKey: string, rowKey: string) => {
        this.focus.push({ page, tableKey, rowKey })
        return true
      },
    } as unknown as HilosConnection
  }

  /** Publish one parsed connection event to the table's real binder. */
  emit<K extends keyof HilosConnectionEventMap>(
    event: K,
    payload: HilosConnectionEventMap[K],
  ): void {
    this.emitter.emit(event, payload)
  }

  /** Publish a page response with one first table window. */
  emitPageResponse(page: string, row: TableRow): void {
    this.windows.tables[CIRCLE_TABLE] = { page, rows: [row], limit: 10 }
    this.emit('projectSignal', {
      kind: 'project',
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data: {
        page,
        payload: {
          windows: {
            [CIRCLE_TABLE]: this.windows.subscriptionWindow(CIRCLE_TABLE),
          },
        },
      },
      envelope: {},
    } as unknown as HilosConnectionEventMap['projectSignal'])
  }

  /** Publish a live value update addressed to the given page. */
  emitRowUpdate(page: string, row: TableRow): void {
    this.emit('tableViewportDelta', {
      kind: 'tableViewportDelta',
      data: {
        page,
        tableKey: 'hilosVerifierCircle',
        kind: 'row_updated',
        rowKey: row.rowKey,
        row,
      },
      envelope: {},
    } as unknown as HilosConnectionEventMap['tableViewportDelta'])
  }

  /** Count active listeners held by the table binder. */
  listenerCount(): number {
    return this.activeListeners
  }

  private on<K extends keyof HilosConnectionEventMap>(
    event: K,
    listener: (payload: HilosConnectionEventMap[K]) => void,
  ): () => void {
    const unsubscribe = this.emitter.on(event, listener)
    this.activeListeners += 1
    let subscribed = true

    return () => {
      if (!subscribed) {
        return
      }
      subscribed = false
      this.activeListeners -= 1
      unsubscribe()
    }
  }
}

describe('resolveHilosMaintenanceCircleRow', () => {
  it('takes the membership id off the row key and the fields out of the slot', () => {
    const row = resolveHilosMaintenanceCircleRow(
      circleRow('7', {
        identityType: 'password',
        identifier: 'ann@example.test',
        online: true,
      }),
    )

    expect(row).toEqual({
      memberId: 7,
      identityType: 'password',
      identifier: 'ann@example.test',
      online: true,
    })
  })

  it('reads a row with no slot as nobody signed in', () => {
    const row = resolveHilosMaintenanceCircleRow(circleRow('12', undefined))

    expect(row.memberId).toBe(12)
    expect(row.identifier).toBe('')
    expect(row.online).toBe(false)
  })

  it('reads an address sent hidden as the one hidden value (HIL-1260)', () => {
    const row = resolveHilosMaintenanceCircleRow(
      circleRow('3', {
        identityType: 'password',
        identifier: { _hidden: true },
      }),
    )

    expect(row.identifier).toBe(HIDDEN_VALUE)
    expect(row.memberId).toBe(3)
  })
})

describe('createHilosMaintenanceCircleTable', () => {
  it('defaults every circle table address to maintenance', () => {
    const connection = new MaintenanceCircleConnection()
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.MAINTENANCE)
    const circle = createHilosMaintenanceCircleTable(
      {
        connection: connection.connection,
        scopes,
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(),
    )

    circle.start()
    circle.controller.ingestSubscriptionWindow(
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
    circle.controller.refresh()
    connection.emitPageResponse(
      HilosPages.MAINTENANCE,
      circleRow('7', {
        identityType: 'password',
        identifier: 'ann@example.test',
        online: true,
      }),
    )

    expect(circle.controller.focusRow('7')?.identifier).toBe('ann@example.test')
    circle.controller.releaseFocus()
    expect(connection.viewports.at(-1)).toMatchObject({
      page: HilosPages.MAINTENANCE,
      tableKey: 'hilosVerifierCircle',
    })
    expect(connection.rendered.at(-1)).toMatchObject({
      page: HilosPages.MAINTENANCE,
      tableKey: 'hilosVerifierCircle',
    })
    expect(
      connection.focus.map(({ page, rowKey }) => ({ page, rowKey })),
    ).toEqual([
      { page: HilosPages.MAINTENANCE, rowKey: '7' },
      { page: HilosPages.MAINTENANCE, rowKey: '' },
    ])

    circle.dispose()
    expect(connection.listenerCount()).toBe(0)
    expect(connection.registered.size).toBe(0)
  })

  it('uses a selected page for every address and keeps windows and deltas in that scope', () => {
    const connection = new MaintenanceCircleConnection()
    const scopes = new ScopeManager()
    const maintenanceScope = scopes.openPage(HilosPages.MAINTENANCE)
    const circle = createHilosMaintenanceCircleTable(
      {
        connection: connection.connection,
        scopes,
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(),
      HilosPages.MAINTENANCE_CIRCLE,
    )

    circle.start()
    circle.controller.ingestSubscriptionWindow(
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
    circle.controller.refresh()
    connection.emitPageResponse(
      HilosPages.MAINTENANCE_CIRCLE,
      circleRowWithMember('7', 91, true),
    )

    expect(circle.controller.rows.get()).toEqual([])
    expect(
      maintenanceScope.entities.signal({ type: 'member', id: 91 }).get(),
    ).toBeUndefined()

    const circleScope = scopes.openPage(HilosPages.MAINTENANCE_CIRCLE)
    connection.emitPageResponse(
      HilosPages.MAINTENANCE,
      circleRowWithMember('7', 92, true),
    )
    expect(
      circleScope.entities.signal({ type: 'member', id: 92 }).get(),
    ).toBeUndefined()
    expect(circle.controller.rows.get()).toEqual([])

    connection.emitPageResponse(
      HilosPages.MAINTENANCE_CIRCLE,
      circleRowWithMember('7', 93, true),
    )
    expect(circle.controller.rows.get()[0]?.row?.online).toBe(true)
    expect(
      circleScope.entities.signal({ type: 'member', id: 93 }).get()?.fields
        .name,
    ).toBe('Ann')
    expect(connection.viewports.at(-1)).toMatchObject({
      page: HilosPages.MAINTENANCE_CIRCLE,
      tableKey: 'hilosVerifierCircle',
    })
    expect(connection.rendered.at(-1)).toMatchObject({
      page: HilosPages.MAINTENANCE_CIRCLE,
      tableKey: 'hilosVerifierCircle',
    })

    expect(circle.controller.focusRow('7')?.identifier).toBe('ann@example.test')
    circle.controller.releaseFocus()
    expect(
      connection.focus.map(({ page, rowKey }) => ({ page, rowKey })),
    ).toEqual([
      { page: HilosPages.MAINTENANCE_CIRCLE, rowKey: '7' },
      { page: HilosPages.MAINTENANCE_CIRCLE, rowKey: '' },
    ])

    connection.emitRowUpdate(
      HilosPages.MAINTENANCE,
      circleRowWithMember('7', 94, false),
    )
    expect(circle.controller.rows.get()[0]?.row?.online).toBe(true)
    expect(
      circleScope.entities.signal({ type: 'member', id: 94 }).get(),
    ).toBeUndefined()

    connection.emitRowUpdate(
      HilosPages.MAINTENANCE_CIRCLE,
      circleRowWithMember('7', 95, false),
    )
    expect(circle.controller.rows.get()[0]?.row?.online).toBe(false)
    expect(
      circleScope.entities.signal({ type: 'member', id: 95 }).get()?.fields
        .name,
    ).toBe('Ann')

    const resetRequests = vi.spyOn(circle.controller, 'resetWindowRequests')
    circle.dispose()
    const resetCountOnDispose = resetRequests.mock.calls.length
    scopes.openPage(HilosPages.MAINTENANCE)

    expect(resetRequests).toHaveBeenCalledTimes(resetCountOnDispose)
    expect(connection.listenerCount()).toBe(0)
    expect(connection.registered.size).toBe(0)
  })

  it('holds its window on the maintenance page under the circle table key', () => {
    const registered: string[] = []
    const windows = createTableWindowServer({
      page: 'hilos_maintenance',
      tables: { [CIRCLE_TABLE]: { rows: [], limit: 25 } },
    })
    const connection = {
      ...windows.connection,
      sendTableRendered: () => true,
      registerTableWindow: (
        tableKey: string,
        source: TableWindowDescriptorSource,
      ) => {
        registered.push(tableKey)
        windows.connection.registerTableWindow(tableKey, source)
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.MAINTENANCE)
    const circle = createHilosMaintenanceCircleTable(
      {
        connection,
        scopes,
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(),
    )

    circle.start()
    // The first window rides the page's own answer; a request for it again goes to the
    // same address.
    circle.controller.refresh()

    expect(registered).toEqual(['hilosVerifierCircle'])
    expect(
      windows.requests.map(({ page, tableKey }) => ({ page, tableKey })),
    ).toEqual([{ page: 'hilos_maintenance', tableKey: 'hilosVerifierCircle' }])
    circle.dispose()
  })

  it('hands a row into focus to the dialog over it, and lets it go with an empty key', () => {
    const focus: Array<{ page: string; tableKey: string; rowKey: string }> = []
    const connection = {
      sendTableViewport: () => true,
      sendTableRendered: () => true,
      sendTableRowFocus: (page: string, tableKey: string, rowKey: string) =>
        focus.push({ page, tableKey, rowKey }) > 0,
    } as unknown as HilosConnection
    const circle = createHilosMaintenanceCircleTable(
      {
        connection,
        scopes: new ScopeManager(),
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(),
    )
    circle.controller.ingestSubscriptionWindow(
      [
        circleRow('7', {
          identityType: 'password',
          identifier: 'ann@example.test',
          online: false,
        }),
      ],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(circle.controller.focusRow('7')?.identifier).toBe('ann@example.test')
    circle.controller.releaseFocus()

    expect(focus).toEqual([
      {
        page: 'hilos_maintenance',
        tableKey: 'hilosVerifierCircle',
        rowKey: '7',
      },
      {
        page: 'hilos_maintenance',
        tableKey: 'hilosVerifierCircle',
        rowKey: '',
      },
    ])
  })

  it('declares the bar, the sortable address, and the empty circle', () => {
    const pressed: string[] = []
    const connection = {
      sendTableViewport: () => true,
      sendTableRendered: () => true,
      sendTableRowFocus: () => true,
    } as unknown as HilosConnection
    const circle = createHilosMaintenanceCircleTable(
      {
        connection,
        scopes: new ScopeManager(),
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(pressed),
    )
    const declaration = circle.controller.frame.declaration
    const columns = circle.controller.frame.columns.get()

    expect(declaration?.title).toBe(HILOS_MAINTENANCE_CIRCLE_COPY.title)
    expect(declaration?.subtitle).toBe(
      `${HILOS_MAINTENANCE_CIRCLE_COPY.rule} ${HILOS_MAINTENANCE_CIRCLE_COPY.volatile}`,
    )
    expect(declaration?.search).toBeUndefined()
    expect(declaration?.filters).toBeUndefined()
    expect(declaration?.bulkActions).toBeUndefined()
    expect(declaration?.mainAction?.label).toBe(
      HILOS_MAINTENANCE_CIRCLE_COPY.addButton,
    )
    expect(declaration?.empty).toEqual(HILOS_MAINTENANCE_CIRCLE_COPY.empty)
    declaration?.mainAction?.press()
    expect(pressed).toEqual(['openAdd'])
    expect(columns.map((column) => column.key)).toEqual([
      MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
      MAINTENANCE_CIRCLE_ONLINE_FIELD,
      HILOS_TABLE_ACTIONS_KEY,
    ])
    expect(columns[0]?.sortable).toBe(true)
    expect(columns[0]?.card).toBe('title')
    expect(columns[1]?.card).toBe('badge')
    expect(columns[2]?.reads).toEqual([MAINTENANCE_CIRCLE_IDENTIFIER_FIELD])
  })

  it('tells the server which fields the columns draw once the cold window lands', () => {
    const rendered: Array<{
      page: string
      tableKey: string
      rendered: readonly string[]
    }> = []
    const connection = {
      sendTableViewport: () => true,
      sendTableRendered: (
        page: string,
        tableKey: string,
        fields: readonly string[],
      ) => rendered.push({ page, tableKey, rendered: fields }) > 0,
      sendTableRowFocus: () => true,
    } as unknown as HilosConnection
    const circle = createHilosMaintenanceCircleTable(
      {
        connection,
        scopes: new ScopeManager(),
        actions: {} as unknown as ActionLifecycle,
      },
      circleView(),
    )

    expect(rendered).toEqual([])
    circle.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(rendered).toEqual([
      {
        page: 'hilos_maintenance',
        tableKey: 'hilosVerifierCircle',
        rendered: [
          MAINTENANCE_CIRCLE_IDENTIFIER_FIELD,
          MAINTENANCE_CIRCLE_ONLINE_FIELD,
        ],
      },
    ])
    expect(circle.controller.descriptor()?.rendered).toEqual(
      rendered[0]?.rendered,
    )
  })
})

describe('createHilosMaintenanceCircleRemove', () => {
  const memberId = 7
  const rowKey = String(memberId)
  const address = 'ann@example.test'
  const user = { type: 'users', id: '1' }

  function circleRemoval() {
    const connection = new MaintenanceCircleConnection()
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.MAINTENANCE_CIRCLE)
    const context = {
      connection: connection.connection,
      scopes,
      actions: new ActionLifecycle(connection.connection),
    }
    const circle = createHilosMaintenanceCircleTable(
      context,
      circleView(),
      HilosPages.MAINTENANCE_CIRCLE,
    )
    circle.controller.ingestSubscriptionWindow(
      [circleRow(rowKey, { identifier: address })],
      1,
      true,
      null,
      null,
      25,
      undefined,
      {},
      [],
    )
    const remove = createHilosMaintenanceCircleRemove(context, circle)
    remove.start()
    return { remove, controller: circle.controller, scopes }
  }

  it('takes the fresh address on open and releases table focus when the page scope changes', () => {
    const { remove, controller, scopes } = circleRemoval()
    const renamed = 'ann.new@example.test'
    try {
      controller.ingestDelta({
        kind: 'row_updated',
        rowKey,
        row: circleRow(rowKey, { identifier: renamed }),
      })
      expect(remove.open(memberId)).toBe(true)
      expect(remove.target.get()).toEqual({ memberId, identifier: renamed })
      expect(remove.canSubmit.get()).toBe(true)

      scopes.openPage(HilosPages.MAINTENANCE_CIRCLE)
      expect(remove.openState.get()).toBe(false)
      expect(remove.target.get()).toBeNull()
      expect(controller.focusedRow.get()).toBeUndefined()
    } finally {
      remove.dispose()
    }
  })

  it.each([true, false])(
    'judges a hidden address according to whether the admin keeps full access (%s)',
    (keepFullAccess) => {
      const { remove, controller, scopes } = circleRemoval()
      scopes.session.data.set('currentUser', user)
      scopes.session.data.set('adminViewMode', true)
      scopes.session.entities.upsert(user, { admin: true })
      const releaseAccess = bindAdminAccess(scopes)
      try {
        expect(remove.open(memberId)).toBe(true)
        scopes.session.entities.upsert(user, { admin: keepFullAccess })
        controller.ingestDelta({
          kind: 'row_updated',
          rowKey,
          row: circleRow(rowKey, { identifier: { _hidden: true } }),
        })

        expect(remove.target.get()).toEqual({ memberId, identifier: address })
        expect(remove.notice.get()).toEqual(
          keepFullAccess
            ? {
                kind: 'conflict',
                text: 'This verifier changed. Close this window and confirm again.',
              }
            : null,
        )
        expect(remove.submitAvailable.get()).toBe(!keepFullAccess)
      } finally {
        remove.dispose()
        releaseAccess()
      }
    },
  )
})

describe('createHilosMaintenanceActions', () => {
  it.each([
    {
      name: 'enable',
      sample: () => readWireContract('action/maintenance_enable.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceEnable(),
      message: 'Maintenance is on — the system is closed to visitors',
      reason:
        'Another operation is already running on this node; wait for it to finish',
    },
    {
      name: 'disable',
      sample: () => readWireContract('action/maintenance_disable.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceDisable(),
      message: 'Maintenance is off — pages are reloading',
      reason: 'manual maintenance was initiated by another agent',
    },
    {
      name: 'pass',
      sample: () => readWireContract('action/maintenance_pass.json'),
      send: (actions: HilosMaintenanceActions) => actions.sendMaintenancePass(),
      message: 'Code issued',
      reply: { pass: 'manual-sample-pass' },
      reason: 'manual maintenance was initiated by another agent',
    },
    {
      name: 'restore_pass',
      sample: () => readWireContract('action/maintenance_restore_pass.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceRestorePass(),
      message: 'Code issued',
      reply: { pass: 'restore-sample-pass' },
      reason: 'This agent did not start the restore',
    },
    {
      name: 'restore_open',
      sample: () => readWireContract('action/maintenance_restore_open.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceRestoreOpen(),
      message: 'The system is open',
      reason: 'This agent did not start the restore',
    },
    {
      name: 'restore_close',
      sample: () => readWireContract('action/maintenance_restore_close.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceRestoreClose(),
      message: 'The window is closed again',
      reason: 'This agent did not start the restore',
    },
    {
      name: 'circle_add',
      sample: () => readWireContract('action/maintenance_circle_add.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceCircleAdd('operator@example.test'),
      message: 'operator@example.test added to the circle.',
      reason: 'This address is already in the circle',
    },
    {
      name: 'circle_remove',
      sample: () => readWireContract('action/maintenance_circle_remove.json'),
      send: (actions: HilosMaintenanceActions) =>
        actions.sendMaintenanceCircleRemove(1),
      message: 'ann@example.test removed from the circle.',
      reason: 'This verifier is no longer in the circle',
    },
  ])(
    'sends and settles $name on the wire',
    async ({ sample, send, message, reply, reason }) => {
      const submit = () => {
        const socket = new Socket()
        const connection = new HilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const actions = createHilosMaintenanceActions({
          connection,
          scopes: new ScopeManager(),
          actions: new ActionLifecycle(connection),
        })
        connection.connect()
        socket.emit('open')

        const handle = send(actions)
        const sent = String(socket.send.mock.lastCall?.[0])
        const settled = handle.done.then(
          (result) => ({ result }),
          (error: unknown) => ({ error }),
        )

        return { socket, connection, handle, sent, settled }
      }

      const answer = (
        contractCase: WireContractCase,
        outcome: 'success' | 'fail',
      ) => {
        const { socket, connection, handle, sent, settled } = submit()
        try {
          const { action } = JSON.parse(sent) as { action: string }
          const data = contractCase.frame.data as WireJsonObject
          expect(data.action).toBe(action)
          expect(data.requestId).toBe(handle.requestId)
          expect(contractCase.frame.requestId).toBe(handle.requestId)
          expect(contractCase.frame.outcome).toBe(outcome)

          socket.emit('message', { data: contractCase.text })

          return { action, settled }
        } finally {
          // Closing settles the request even if the frame did not correlate.
          connection.close()
        }
      }

      await sample().prove({
        request: async (contractCase) => {
          const { connection, sent, settled } = submit()
          try {
            contractCase.expectSent(sent)
          } finally {
            connection.close()
          }
          expect(await settled).toMatchObject({
            error: expect.any(ActionError),
          })
        },
        reply: async (contractCase) => {
          const { settled } = answer(contractCase, 'success')
          expect(await settled).toEqual({ result: { message, reply } })
        },
        refused: async (contractCase) => {
          const { settled, action } = answer(contractCase, 'fail')
          const result = await settled
          expect(result).toMatchObject({ error: expect.any(ActionError) })
          expect(result).toMatchObject({
            error: {
              action,
              outcome: 'fail',
              message: reason,
              errorType: undefined,
              errorDetail: undefined,
              errorCode: undefined,
            },
          })
        },
      })
    },
  )

  it('dispatches restore pass with the code schema and open or close with an empty payload', () => {
    const sendAction = vi.fn(() => true)
    const actions = new ActionLifecycle({
      sendAction,
      on: () => () => {},
    })
    const made = createHilosMaintenanceActions({
      actions,
    } as HilosMaintenanceContext)
    const pass = made.sendMaintenanceRestorePass()
    const open = made.sendMaintenanceRestoreOpen()
    const close = made.sendMaintenanceRestoreClose()
    expect(sendAction.mock.calls).toEqual([
      [MAINTENANCE_RESTORE_PASS_ACTION, {}, pass.requestId],
      [MAINTENANCE_RESTORE_OPEN_ACTION, {}, open.requestId],
      [MAINTENANCE_RESTORE_CLOSE_ACTION, {}, close.requestId],
    ])
  })

  it.each([
    undefined,
    {},
    { pass: '' },
    { pass: null },
    { pass: 7 },
    { pass: 'raw+code/unchanged' },
  ])(
    'validates the correlated code reply without storing it in page state: %j',
    async (reply) => {
      const sendAction = vi.fn(() => true)
      let success: (signal: ActionSuccessSignal) => void = () => {}
      const actions = new ActionLifecycle({
        sendAction,
        on(event, listener) {
          if (event === 'actionSuccess')
            success = listener as (signal: ActionSuccessSignal) => void
          return () => {}
        },
      })
      let pushState: (signal: {
        type: string
        data: unknown
      }) => void = () => {}
      const context = {
        actions,
        connection: {
          on(
            event: string,
            listener: (signal: { type: string; data: unknown }) => void,
          ) {
            if (event === 'projectSignal') pushState = listener
            return () => {}
          },
        },
      } as unknown as HilosMaintenanceContext
      const pageState = createHilosMaintenanceState(context)
      pageState.start()
      pushState({
        type: MAINTENANCE_STATE_SIGNAL,
        data: state({ passCount: 1 }),
      })
      const handle =
        createHilosMaintenanceActions(context).sendMaintenancePass()
      expect(sendAction.mock.calls).toEqual([
        ['maintenance_pass', {}, handle.requestId],
      ])
      const valid = reply?.pass === 'raw+code/unchanged'
      expect(maintenancePassReplySchema.safeParse(reply).success).toBe(valid)
      const outcome = valid
        ? handle.done
        : expect(handle.done).rejects.toMatchObject({
            outcome: 'invalid-reply',
          })
      success({
        kind: 'actionSuccess',
        envelope: { type: 'action_success', data: {} },
        action: 'maintenance_pass',
        requestId: handle.requestId,
        message: 'Code issued',
        reply,
      })
      await outcome
      if (valid) {
        const result: HilosMaintenancePassReply | undefined = (
          await handle.done
        ).reply
        expect(result).toEqual(reply)
        expect(pageState.state.get()).toEqual(state({ passCount: 1 }))
        expect(JSON.stringify(pageState.state.get())).not.toContain(
          result?.pass,
        )
      }
      pageState.dispose()
      expect(sendAction).toHaveBeenCalledTimes(1)
    },
  )

  it('times out code issuance without retrying and ignores the late secret', async () => {
    vi.useFakeTimers()
    try {
      const sendAction = vi.fn(() => true)
      let success: (signal: ActionSuccessSignal) => void = () => {}
      const late = vi.fn()
      const actions = new ActionLifecycle(
        {
          sendAction,
          on(event, listener) {
            if (event === 'actionSuccess')
              success = listener as (signal: ActionSuccessSignal) => void
            return () => {}
          },
        },
        { onLateReply: late },
      )
      const handle = createHilosMaintenanceActions({
        actions,
      } as HilosMaintenanceContext).sendMaintenancePass()
      const outcome = expect(handle.done).rejects.toMatchObject({
        outcome: 'timeout',
      })
      await vi.runAllTimersAsync()
      await outcome
      success({
        kind: 'actionSuccess',
        envelope: { type: 'action_success', data: {} },
        action: 'maintenance_pass',
        requestId: handle.requestId,
        reply: { pass: 'late-secret' },
        message: undefined,
      })
      expect(sendAction).toHaveBeenCalledTimes(1)
      expect(JSON.stringify(late.mock.calls)).not.toContain('late-secret')
      await expect(handle.done).rejects.toMatchObject({ outcome: 'timeout' })
    } finally {
      vi.useRealTimers()
    }
  })

  it('dispatches one tracked empty enable and never retries an unanswered command', async () => {
    vi.useFakeTimers()
    try {
      const sendAction = vi.fn(() => true)
      const actions = new ActionLifecycle({
        sendAction,
        on: () => () => {},
      })
      const handle = createHilosMaintenanceActions({
        actions,
      } as HilosMaintenanceContext).sendMaintenanceEnable()
      const outcome = expect(handle.done).rejects.toMatchObject({
        outcome: 'timeout',
      })

      expect(sendAction.mock.calls).toEqual([
        ['maintenance_enable', {}, handle.requestId],
      ])
      await vi.runAllTimersAsync()
      await outcome
      expect(sendAction).toHaveBeenCalledTimes(1)
    } finally {
      vi.useRealTimers()
    }
  })

  it('dispatches one tracked empty disable and never retries an unanswered command', async () => {
    vi.useFakeTimers()
    try {
      const sendAction = vi.fn(() => true)
      const actions = new ActionLifecycle({
        sendAction,
        on: () => () => {},
      })
      const handle = createHilosMaintenanceActions({
        actions,
      } as HilosMaintenanceContext).sendMaintenanceDisable()
      const outcome = expect(handle.done).rejects.toMatchObject({
        outcome: 'timeout',
      })

      expect(sendAction.mock.calls).toEqual([
        ['maintenance_disable', {}, handle.requestId],
      ])
      await vi.runAllTimersAsync()
      await outcome
      expect(sendAction).toHaveBeenCalledTimes(1)
    } finally {
      vi.useRealTimers()
    }
  })

  /** A context whose action lifecycle records what was dispatched over it. */
  function dispatchContext(
    sent: Array<{ action: string; payload: unknown }>,
  ): HilosMaintenanceContext {
    const actions = {
      dispatch(action: string, payload: unknown) {
        sent.push({ action, payload })

        return { done: Promise.resolve(), loading: null }
      },
    } as unknown as ActionLifecycle

    return { actions } as unknown as HilosMaintenanceContext
  }

  it('names a verifier by the address exactly as the operator typed it', () => {
    const sent: Array<{ action: string; payload: unknown }> = []

    createHilosMaintenanceActions(
      dispatchContext(sent),
    ).sendMaintenanceCircleAdd('+7 900 000-00-00')

    // The stored form is the server's answer: the client neither trims nor normalizes.
    expect(sent).toEqual([
      {
        action: 'maintenance_circle_add',
        payload: { identifier: '+7 900 000-00-00' },
      },
    ])
  })
})
describe('Maintenance page response wire contracts', () => {
  const maintenanceLead =
    'Node freeze under a destructive operation and manual maintenance: its state, the verifier circle, closing the system to visitors, and the way out of the window.'
  const overviewTab = { page: HilosPages.MAINTENANCE, label: 'Overview' }

  it.each([
    {
      label: 'Maintenance',
      lead: maintenanceLead,
      page: HilosPages.MAINTENANCE,
      tabs: [overviewTab],
      sample: () => readWireContract('page/hilos_maintenance.json'),
    },
    {
      label: 'Circle',
      lead: 'Who will check the system after an operation.',
      page: HilosPages.MAINTENANCE_CIRCLE,
      tabs: [
        overviewTab,
        { page: HilosPages.MAINTENANCE_CIRCLE, label: 'Circle' },
      ],
      sample: () => readWireContract('page/hilos_maintenance_circle.json'),
      window: {
        create: (context: HilosMaintenanceContext) =>
          createHilosMaintenanceCircleTable(
            context,
            circleView(),
            HilosPages.MAINTENANCE_CIRCLE,
          ),
        limit: 10,
        rows: [],
      },
    },
    {
      label: 'Nodes',
      lead: 'Maintenance reports from the cluster nodes.',
      page: HilosPages.MAINTENANCE_NODES,
      tabs: [
        overviewTab,
        { page: HilosPages.MAINTENANCE_NODES, label: 'Nodes' },
      ],
      sample: () => readWireContract('page/hilos_maintenance_nodes.json'),
      window: {
        create: createHilosMaintenanceNodesTable,
        limit: 25,
        rows: [
          {
            nodeId: 'node-a',
            phase: 'verifying',
            quiesced: true,
            reportState: 'current',
          },
          {
            nodeId: 'node-b',
            phase: 'inactive',
            quiesced: null,
            reportState: 'current',
          },
        ],
      },
    },
    {
      label: 'Words',
      lead: 'The words used to announce maintenance.',
      page: HilosPages.MAINTENANCE_WORDS,
      tabs: [
        overviewTab,
        { page: HilosPages.MAINTENANCE_WORDS, label: 'Words' },
      ],
      sample: () => readWireContract('page/hilos_maintenance_words.json'),
      window: {
        create: createHilosMaintenanceWordsTable,
        limit: 25,
        rows: [
          {
            operation: 'default',
            title: 'Maintenance in progress',
            bannerMessage:
              'Maintenance has finished and is being verified. The system is still closed to everyone else.',
            usesDefault: false,
          },
          {
            operation: 'manual_maintenance',
            title: 'Closed for maintenance',
            bannerMessage:
              'Manual maintenance is on: the system is closed to visitors. Turn it off in the Maintenance section.',
            usesDefault: false,
          },
          {
            operation: 'restore',
            title: null,
            bannerMessage: null,
            usesDefault: true,
          },
        ],
      },
    },
  ])('opens the $label scope from its page response', async (entry) => {
    await entry.sample().prove({
      admin: (contractCase) => {
        const socket = new Socket()
        const { connection, actions } = createHilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const table = entry.window?.create({ connection, scopes, actions })

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(entry.page)
          table?.start()

          expect(pages.pageIdentity.get()).toBeUndefined()
          if (table !== undefined) {
            expect(table.controller.loaded.get()).toBe(false)
          }
          socket.emit('message', { data: contractCase.text })

          expect(pages.pageIdentity.get()).toEqual({
            label: entry.label,
            lead: entry.lead,
            breadcrumb: [
              { page: HilosPages.DASHBOARD, label: 'Hilos' },
              { page: HilosPages.MAINTENANCE, label: 'Maintenance' },
            ],
            children: [],
            pageHeadOwner: {
              page: HilosPages.MAINTENANCE,
              label: 'Maintenance',
              lead: maintenanceLead,
              icon: null,
            },
            pageTabs: entry.tabs,
          })
          if (table !== undefined && entry.window !== undefined) {
            const { controller } = table
            expect(controller.loaded.get()).toBe(true)
            expect(controller.frame.footer.get()).toMatchObject({
              totalCount: entry.window.rows.length,
              totalExact: true,
            })
            expect(controller.rows.get().map((view) => view.row)).toMatchObject(
              entry.window.rows,
            )
            expect(
              Object.values(connection.tableWindowDescriptors()),
            ).toMatchObject([{ limit: entry.window.limit }])
            expect(controller.rowsBefore.get()).toBe(0)
          }
        } finally {
          table?.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})

const STARTED_AT = '2026-10-10T10:00:00+00:00'
const NOW = Date.parse('2026-10-10T10:23:00+00:00')

function state(
  overrides: Partial<HilosMaintenanceState> = {},
): HilosMaintenanceState {
  return {
    phase: 'inactive',
    operation: null,
    manual: false,
    startedAt: null,
    enteredFromBrowser: false,
    passCount: 0,
    circleNamed: 0,
    circleAdmitted: 0,
    initiatorAgentType: null,
    initiatorNodeId: null,
    initiatorNodeName: null,
    activatedAt: null,
    progressAt: null,
    isInitiator: false,
    diagnosticsNodeId: null,
    diagnosticsNodeName: null,
    stoppedAgentCount: null,
    preservedAgentTypes: null,
    agentStartGateClosed: null,
    watchdogVerdict: null,
    watchdogPendingNodes: [],
    watchdogQuiesceTimeoutSeconds: null,
    watchdogSilenceTimeoutSeconds: null,
    watchdogAlertIntervalSeconds: null,
    watchdogAlertEmails: null,
    watchdogManualRestartIsNormal: null,
    ...overrides,
  }
}

describe('maintenance state frame', () => {
  it('reads the first and viewer state frames through the connection', async () => {
    const readState = (
      contractCase: WireContractCase,
      expected: HilosMaintenanceState,
    ) => {
      const socket = new Socket()
      const { connection, actions } = createHilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
      })
      const handle = createHilosMaintenanceState({
        connection,
        actions,
        scopes: new ScopeManager(),
      })
      const parsed = vi.fn()
      connection.on('projectSignal', parsed)

      try {
        connection.connect()
        socket.emit('open')
        handle.start()
        expect(handle.state.get()).toBeNull()
        expect(parsed).not.toHaveBeenCalled()

        socket.emit('message', { data: contractCase.text })

        expect(parsed).toHaveBeenCalledExactlyOnceWith(
          expect.objectContaining({
            type: MAINTENANCE_STATE_SIGNAL,
            data: contractCase.frame.data,
          }),
        )
        expect(handle.state.get()).toEqual(expected)
        expect(handle.state.get()?.watchdogAlertEmails).toBe(
          expected.watchdogAlertEmails,
        )
      } finally {
        handle.dispose()
        connection.close()
      }
    }

    await readWireContract(
      'frame/subscription_page_hilos_maintenance.json',
    ).prove({
      first: (contractCase) => readState(contractCase, state()),
      viewer: (contractCase) =>
        readState(contractCase, state({ watchdogAlertEmails: HIDDEN_VALUE })),
    })
  })

  it.each(['North', null])(
    'keeps registry names and watchdog pairs %s',
    (nodeName) => {
      const frame = state({
        initiatorNodeId: 'node-1',
        initiatorNodeName: nodeName,
        diagnosticsNodeId: 'node-2',
        diagnosticsNodeName: nodeName,
        watchdogPendingNodes: [{ nodeId: 'node-3', nodeName }],
      })
      const parsed =
        MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].parse(frame)
      expect(parsed).toEqual(frame)
      expect(parsed).not.toHaveProperty('watchdogPendingNodeIds')
    },
  )

  it.each([
    'initiatorNodeName',
    'diagnosticsNodeName',
    'watchdogPendingNodes',
  ] as const)(
    'requires %s without supplying a compatibility default',
    (key) => {
      const frame: Partial<HilosMaintenanceState> = state()
      delete frame[key]
      expect(
        MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].safeParse(
          frame,
        ).success,
      ).toBe(false)
    },
  )

  it.each([
    { initiatorNodeName: 7 },
    { diagnosticsNodeName: 7 },
    { watchdogPendingNodes: ['node-1'] },
    { watchdogPendingNodes: [{ nodeId: 'node-1' }] },
    { watchdogPendingNodes: [{ nodeId: 'node-1', nodeName: 7 }] },
    {
      watchdogPendingNodes: [{ nodeId: 'node-1', nodeName: null, extra: true }],
    },
    { watchdogPendingNodeIds: [] },
    { extra: true },
  ])('rejects malformed names and obsolete or extra keys %j', (fields) => {
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].safeParse({
        ...state(),
        ...fields,
      }).success,
    ).toBe(false)
  })

  it('projects names for the initiator, diagnostics and pending nodes without changing their IDs', () => {
    const frame = state({
      phase: 'active',
      operation: 'restore',
      initiatorAgentType: 'hilos_backup',
      initiatorNodeId: 'node-1',
      initiatorNodeName: 'North',
      diagnosticsNodeId: 'node-2',
      diagnosticsNodeName: 'South',
      watchdogVerdict: 'quiesce-overdue',
      watchdogPendingNodes: [
        { nodeId: 'node-3', nodeName: 'West' },
        { nodeId: 'node-4', nodeName: null },
      ],
    })
    const card = hilosMaintenanceCard(frame, NOW)
    expect(card?.initiatorNodeId).toBe('node-1')
    expect(card?.initiatorCaption).toBe('hilos_backup · node North (node-1)')
    expect(card?.diagnosticsNodeId).toBe('South (node-2)')
    expect(hilosMaintenanceOtherBrowserLine(frame)).toBe(
      'The operation is run by hilos_backup on node North (node-1). Only the browser that started it can open the system.',
    )
    expect(hilosMaintenanceWatchdogAlert(frame)?.facts).toContainEqual({
      label: 'Initiator',
      value: 'hilos_backup · node North (node-1)',
    })
    expect(hilosMaintenanceWatchdogAlert(frame)?.facts).toContainEqual({
      label: 'Diagnostics node',
      value: 'South (node-2)',
    })
    expect(hilosMaintenanceWatchdogAlert(frame)?.facts).toContainEqual({
      label: 'Nodes awaiting quiescence',
      value: 'West (node-3), node-4',
    })
    expect(frame.diagnosticsNodeId).toBe('node-2')
  })

  it('matches the backend DTO and rejects an incomplete or malformed frame', () => {
    expect(Object.keys(MAINTENANCE_STATE_SIGNAL_SCHEMAS)).toEqual([
      MAINTENANCE_STATE_SIGNAL,
    ])
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].parse(
        state({ phase: 'verifying', operation: 'restore', passCount: 2 }),
      ).passCount,
    ).toBe(2)
    const incomplete: Partial<HilosMaintenanceState> = state()
    delete incomplete.circleAdmitted
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].safeParse(
        incomplete,
      ).success,
    ).toBe(false)
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].safeParse(
        state({ passCount: 1.5 }),
      ).success,
    ).toBe(false)
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].parse({
        initiatorNodeName: null,
        diagnosticsNodeName: null,
        watchdogPendingNodes: [],
        phase: 'inactive',
        operation: null,
        manual: false,
        startedAt: null,
        enteredFromBrowser: false,
        passCount: 0,
        circleNamed: 0,
        circleAdmitted: 0,
      }),
    ).toMatchObject({
      initiatorAgentType: null,
      isInitiator: false,
      stoppedAgentCount: null,
      preservedAgentTypes: null,
      agentStartGateClosed: null,
      watchdogVerdict: null,
      watchdogPendingNodes: [],
      watchdogQuiesceTimeoutSeconds: null,
      watchdogSilenceTimeoutSeconds: null,
      watchdogAlertIntervalSeconds: null,
      watchdogAlertEmails: null,
      watchdogManualRestartIsNormal: null,
    })
    expect(
      MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL].parse({
        initiatorNodeName: null,
        diagnosticsNodeName: null,
        watchdogPendingNodes: [],
        phase: 'inactive',
        operation: null,
        manual: false,
        startedAt: null,
        enteredFromBrowser: false,
        passCount: 0,
        circleNamed: 0,
        circleAdmitted: 0,
        preservedAgentTypes: [],
      }).preservedAgentTypes,
    ).toEqual([])
  })

  it('stays empty before its frame, then follows each server push and disposes', () => {
    const listeners = new Set<
      (signal: { type: string; data: unknown }) => void
    >()
    const context = {
      connection: {
        on(
          event: string,
          listener: (signal: { type: string; data: unknown }) => void,
        ) {
          if (event === 'projectSignal') {
            listeners.add(listener)
          }

          return () => listeners.delete(listener)
        },
      },
    } as unknown as HilosMaintenanceContext
    const handle = createHilosMaintenanceState(context)
    expect(handle.state.get()).toBeNull()
    handle.start()
    const first = state()
    for (const listener of listeners) {
      listener({ type: MAINTENANCE_STATE_SIGNAL, data: first })
    }
    expect(handle.state.get()).toEqual(first)
    const second = state({ phase: 'verifying', passCount: 2 })
    for (const listener of listeners) {
      listener({ type: MAINTENANCE_STATE_SIGNAL, data: second })
    }
    expect(handle.state.get()?.passCount).toBe(2)
    handle.dispose()
    expect(listeners.size).toBe(0)
  })
})

describe('maintenance watchdog schema', () => {
  const schema = MAINTENANCE_STATE_SIGNAL_SCHEMAS[MAINTENANCE_STATE_SIGNAL]

  it.each([
    'initiator-lost',
    'restored-from-disk',
    'quiesce-overdue',
    'silent',
  ] as const)(
    'accepts the server verdict %s and effective configuration',
    (watchdogVerdict) => {
      const frame = state({
        watchdogVerdict,
        watchdogPendingNodes: [
          { nodeId: 'node-3', nodeName: null },
          { nodeId: 'node-4', nodeName: null },
        ],
        watchdogQuiesceTimeoutSeconds: 31,
        watchdogSilenceTimeoutSeconds: 601,
        watchdogAlertIntervalSeconds: 901,
        watchdogAlertEmails: ['ops@example.test'],
        watchdogManualRestartIsNormal: false,
      })
      expect(schema.parse(frame)).toEqual(frame)
    },
  )

  it('keeps unknown, empty and hidden values distinct and normalizes both hidden marks', () => {
    expect(schema.parse(state())).toMatchObject({
      watchdogAlertEmails: null,
      watchdogManualRestartIsNormal: null,
    })
    expect(
      schema.parse(
        state({ watchdogAlertEmails: [], watchdogManualRestartIsNormal: true }),
      ),
    ).toMatchObject({
      watchdogAlertEmails: [],
      watchdogManualRestartIsNormal: true,
    })
    const hidden = schema.parse({
      ...state(),
      watchdogAlertEmails: { _hidden: true },
      watchdogManualRestartIsNormal: { _hidden: true },
    })
    expect(hidden.watchdogAlertEmails).toBe(HIDDEN_VALUE)
    expect(hidden.watchdogManualRestartIsNormal).toBe(HIDDEN_VALUE)
  })

  it.each([
    ['watchdogVerdict', 'unknown'],
    ['watchdogVerdict', false],
    ['watchdogPendingNodes', null],
    ['watchdogPendingNodes', [3]],
    ['watchdogQuiesceTimeoutSeconds', 1.5],
    ['watchdogSilenceTimeoutSeconds', '600'],
    ['watchdogAlertIntervalSeconds', 1.5],
    ['watchdogAlertEmails', [3]],
    ['watchdogAlertEmails', { _hidden: true, extra: true }],
    ['watchdogManualRestartIsNormal', 'true'],
    ['watchdogManualRestartIsNormal', { _hidden: false }],
  ])('rejects malformed %s: %j', (field, value) => {
    expect(schema.safeParse({ ...state(), [field]: value }).success).toBe(false)
  })
})

describe('maintenance watchdog alert', () => {
  it.each([
    ['initiator-lost', 'danger', 'The initiator is gone'],
    ['restored-from-disk', 'danger', 'The node started already frozen'],
    ['quiesce-overdue', 'warning', 'Nodes did not quiesce in time'],
    ['silent', 'warning', 'No movement behind the freeze'],
  ] as const)(
    'projects %s with its own tone and words',
    (verdict, tone, title) => {
      const alert = hilosMaintenanceWatchdogAlert(
        state({ watchdogVerdict: verdict }),
      )
      expect(alert).toMatchObject({
        verdict,
        tone,
        title,
        summary: HILOS_MAINTENANCE_WATCHDOG_COPY.alerts[verdict].summary,
      })
      expect(
        new Set(
          Object.values(HILOS_MAINTENANCE_WATCHDOG_COPY.alerts).map(
            (copy) => copy.summary,
          ),
        ).size,
      ).toBe(4)
    },
  )

  it('stays clear without a server verdict despite old progress, phase or manual policy', () => {
    expect(hilosMaintenanceWatchdogAlert(null)).toBeNull()
    for (const frame of [
      state(),
      state({
        phase: 'active',
        startedAt: '2000-01-01T00:00:00Z',
        progressAt: '2000-01-01T00:00:00Z',
        watchdogSilenceTimeoutSeconds: 1,
      }),
      state({
        phase: 'verifying',
        manual: true,
        watchdogManualRestartIsNormal: false,
      }),
    ]) {
      expect(hilosMaintenanceWatchdogAlert(frame)).toBeNull()
    }
    const alarm = state({
      watchdogVerdict: 'silent',
      progressAt: '2999-01-01T00:00:00Z',
    })
    expect(hilosMaintenanceWatchdogAlert(alarm)?.verdict).toBe('silent')
    expect(
      hilosMaintenanceWatchdogAlert({ ...alarm, watchdogVerdict: null }),
    ).toBeNull()
  })

  it('explains the usual CLI doors after a manual restart without overriding a server alarm', () => {
    const alert = hilosMaintenanceWatchdogAlert(
      state({
        manual: true,
        watchdogVerdict: 'restored-from-disk',
        watchdogManualRestartIsNormal: true,
      }),
    )
    expect(alert?.tone).toBe('danger')
    expect(alert?.summary).toBe(
      HILOS_MAINTENANCE_WATCHDOG_COPY.manualRestartSummary,
    )
    expect(alert?.summary).toContain('maintenance:pass')
    expect(alert?.summary).toContain('maintenance:disable')
    expect(alert?.summary).toContain(
      'Previous codes and admissions no longer work',
    )
  })

  it('preserves all diagnostics and pending names as plain text without recipients', () => {
    const frame = state({
      phase: 'activating',
      operation: 'restore',
      initiatorAgentType: 'hilos_backup',
      initiatorNodeId: 'node-1',
      startedAt: '2026-10-10T10:00:00Z',
      activatedAt: '2026-10-10T10:00:05Z',
      progressAt: '2026-10-10T10:01:00Z',
      diagnosticsNodeId: 'node-2',
      stoppedAgentCount: 0,
      preservedAgentTypes: ['hilos_mail', 'hilos_logs'],
      agentStartGateClosed: false,
      watchdogVerdict: 'quiesce-overdue',
      watchdogPendingNodes: [
        { nodeId: 'node-3', nodeName: null },
        { nodeId: '<node-4>', nodeName: null },
      ],
      watchdogAlertEmails: ['private@example.test'],
    })
    const alert = hilosMaintenanceWatchdogAlert(frame)
    expect(alert?.facts).toEqual([
      { label: 'Phase', value: 'activating' },
      { label: 'Operation', value: 'restore' },
      { label: 'Manual maintenance', value: 'No' },
      { label: 'Initiator', value: 'hilos_backup · node node-1' },
      { label: 'Started', value: formatMoment(frame.startedAt!) },
      { label: 'Frozen', value: formatMoment(frame.activatedAt!) },
      { label: 'Last movement', value: formatMoment(frame.progressAt!) },
      { label: 'Nodes awaiting quiescence', value: 'node-3, <node-4>' },
      { label: 'Diagnostics node', value: 'node-2' },
      { label: 'Agents stopped', value: '0' },
      { label: 'Agents left running', value: 'hilos_mail, hilos_logs' },
      { label: 'Agent start', value: 'open' },
    ])
    expect(JSON.stringify(alert)).not.toContain('private@example.test')
    expect(
      hilosMaintenanceWatchdogAlert({
        ...frame,
        watchdogAlertEmails: HIDDEN_VALUE,
      }),
    ).toEqual(alert)
  })

  it('keeps missing timestamps and diagnostics absent while preserving an independent agent list', () => {
    const alert = hilosMaintenanceWatchdogAlert(
      state({
        watchdogVerdict: 'initiator-lost',
        preservedAgentTypes: ['hilos_mail'],
      }),
    )
    expect(alert?.facts).toEqual([
      { label: 'Phase', value: 'inactive' },
      { label: 'Operation', value: '—' },
      { label: 'Manual maintenance', value: 'No' },
      { label: 'Initiator', value: '— · node —' },
      { label: 'Started', value: '—' },
      { label: 'Frozen', value: '—' },
      { label: 'Last movement', value: '—' },
      { label: 'Nodes awaiting quiescence', value: '—' },
      { label: 'Diagnostics node', value: '—' },
      { label: 'Agents stopped', value: '—' },
      { label: 'Agents left running', value: 'hilos_mail' },
      { label: 'Agent start', value: '—' },
    ])
    const empty = hilosMaintenanceWatchdogAlert(
      state({
        watchdogVerdict: 'silent',
        preservedAgentTypes: [],
        agentStartGateClosed: true,
      }),
    )
    expect(empty?.facts).toContainEqual({
      label: 'Agents left running',
      value: 'None',
    })
    expect(empty?.facts).toContainEqual({
      label: 'Agent start',
      value: 'closed',
    })
  })

  it('formats unchanged UTC moments again when the reader zone changes', () => {
    const listeners = new Set<(signal: never) => void>()
    const connection = {
      projectTimeZone: 'UTC',
      on(event: string, listener: (signal: never) => void) {
        if (event === 'projectSignal') listeners.add(listener)
        return () => listeners.delete(listener)
      },
    } as unknown as HilosConnection
    const release = bindTimeZoneState(connection)
    const frame = state({
      watchdogVerdict: 'silent',
      progressAt: '2026-10-10T10:01:00Z',
    })
    try {
      const choose = (timeZone: string) => {
        for (const listener of listeners)
          listener({
            type: 'handshake_response',
            data: { entities: { currentUser: { id: 1, timeZone } } },
          } as never)
      }
      choose('UTC')
      const utc = hilosMaintenanceWatchdogAlert(frame)?.facts.find(
        (fact) => fact.label === 'Last movement',
      )?.value
      expect(utc).toBe(formatMoment(frame.progressAt!))
      choose('Asia/Kathmandu')
      const local = hilosMaintenanceWatchdogAlert(frame)?.facts.find(
        (fact) => fact.label === 'Last movement',
      )?.value
      expect(local).toBe(formatMoment(frame.progressAt!))
      expect(local).not.toBe(utc)
      expect(frame.progressAt).toBe('2026-10-10T10:01:00Z')
    } finally {
      release()
    }
  })
})

describe('maintenance watchdog thresholds', () => {
  it('leaves the block absent before the frame and shows unknown values honestly', () => {
    expect(hilosMaintenanceWatchdogThresholds(null)).toBeNull()
    expect(hilosMaintenanceWatchdogThresholds(state())).toEqual({
      title: 'Watchdog thresholds',
      rows: [
        { label: 'Wait for nodes to quiesce', value: '—' },
        { label: 'Consider silent after', value: '—' },
        { label: 'Repeat alert', value: '—' },
        { label: 'Send mail to', value: '—' },
        { label: 'Restart under manual maintenance', value: '—' },
      ],
      footer:
        'Thresholds and addresses come from the environment. Restart under manual maintenance is a setting changed in Settings.',
    })
  })

  it.each([
    [31, 601, 901],
    [30, 600, 900],
    [0, 1, 9007199254740991],
  ])(
    'uses effective %s/%s/%s seconds, including published server fallbacks',
    (quiesce, silence, interval) => {
      for (const position of [
        state(),
        state({ phase: 'verifying', manual: true }),
        state({ phase: 'active', operation: 'restore' }),
      ]) {
        const thresholds = hilosMaintenanceWatchdogThresholds({
          ...position,
          watchdogQuiesceTimeoutSeconds: quiesce,
          watchdogSilenceTimeoutSeconds: silence,
          watchdogAlertIntervalSeconds: interval,
          watchdogAlertEmails: ['first@example.test', 'second@example.test'],
          watchdogManualRestartIsNormal: true,
        })
        expect(thresholds?.rows.map((row) => row.value)).toEqual([
          `${quiesce} seconds`,
          `${silence} ${silence === 1 ? 'second' : 'seconds'}`,
          `${interval} seconds`,
          'first@example.test, second@example.test',
          'No mail — a log entry',
        ])
      }
    },
  )

  it('distinguishes empty recipients from unknown and hidden and reads both restart settings', () => {
    const empty = hilosMaintenanceWatchdogThresholds(
      state({ watchdogAlertEmails: [], watchdogManualRestartIsNormal: false }),
    )
    expect(empty?.rows[3]?.value).toBe('No recipients configured')
    expect(empty?.rows[4]?.value).toBe('Send an alert')
    const hidden = hilosMaintenanceWatchdogThresholds(
      state({
        watchdogAlertEmails: HIDDEN_VALUE,
        watchdogManualRestartIsNormal: HIDDEN_VALUE,
      }),
    )
    expect(hidden?.rows[3]?.value).toBe(HIDDEN_VALUE)
    expect(hidden?.rows[4]?.value).toBe(HIDDEN_VALUE)
  })
})

describe('maintenance state selector', () => {
  it('keeps the block absent until the row arrives, then distinguishes all positions', () => {
    expect(hilosMaintenancePosition(null)).toBeNull()
    expect(hilosMaintenancePosition(state())).toBe('open')
    expect(
      hilosMaintenancePosition(
        state({
          phase: 'verifying',
          operation: 'manual_maintenance',
          manual: true,
        }),
      ),
    ).toBe('manual')
    expect(
      hilosMaintenancePosition(
        state({ phase: 'verifying', operation: 'restore' }),
      ),
    ).toBe('operation')
  })

  it('selects the manual source, circle counts and elapsed words', () => {
    const manual = state({
      initiatorNodeName: null,
      diagnosticsNodeName: null,
      watchdogPendingNodes: [],
      phase: 'verifying',
      operation: 'manual_maintenance',
      manual: true,
      startedAt: STARTED_AT,
      enteredFromBrowser: true,
      passCount: 1,
      circleNamed: 3,
      circleAdmitted: 2,
    })
    expect(hilosMaintenanceCard(manual, NOW)).toMatchObject({
      position: 'manual',
      title: HILOS_MAINTENANCE_STATE_COPY.manualTitle,
      turnedOn: HILOS_MAINTENANCE_STATE_COPY.turnedOnFromBrowser,
      passCount: 1,
      circle: '3 named · 2 let in',
      elapsed: '23 minutes ago',
    })
    expect(
      hilosMaintenanceCard({ ...manual, enteredFromBrowser: false }, NOW)
        ?.turnedOn,
    ).toBe(HILOS_MAINTENANCE_STATE_COPY.turnedOnFromConsole)
    expect(
      hilosMaintenanceElapsed(STARTED_AT, Date.parse(STARTED_AT) - 1),
    ).toBe(HILOS_MAINTENANCE_STATE_COPY.justNow)
    expect(
      hilosMaintenanceElapsed(STARTED_AT, Date.parse(STARTED_AT) + 60_000),
    ).toBe('1 minute ago')
  })

  it('selects operation lines and the verification note only in that phase', () => {
    const restore = state({
      phase: 'verifying',
      operation: 'restore',
      startedAt: STARTED_AT,
      passCount: 2,
    })
    expect(hilosMaintenanceCard(restore, NOW)).toMatchObject({
      position: 'operation',
      phaseNote: HILOS_MAINTENANCE_STATE_COPY.verifyingPhaseNote,
      operationCaption: 'operation restore',
      startedAt: STARTED_AT,
      passCount: 2,
      elapsed: null,
      turnedOn: null,
    })
    expect(
      hilosMaintenanceCard({ ...restore, phase: 'active' }, NOW)?.phaseNote,
    ).toBeNull()
    expect(hilosMaintenanceCard(state(), NOW)).toBeNull()
  })

  it('keeps unpublished diagnostics null and does not treat a count as zero', () => {
    const restore = state({
      phase: 'verifying',
      operation: 'restore',
      initiatorAgentType: 'hilos_backup',
      initiatorNodeId: 'node-1',
      activatedAt: STARTED_AT,
      progressAt: STARTED_AT,
      isInitiator: true,
    })
    expect(hilosMaintenanceCard(restore, NOW)).toMatchObject({
      initiatorAgentType: 'hilos_backup',
      initiatorNodeId: 'node-1',
      initiatorCaption: 'hilos_backup · node node-1',
      activatedAt: STARTED_AT,
      progressAt: STARTED_AT,
      stoppedAgentCount: null,
      preservedAgentTypes: null,
      stoppedAgentsCaption: '—',
      diagnosticsNodeId: null,
      agentStartGateClosed: null,
      agentStartCaption: '—',
      isInitiator: true,
    })
    expect(
      hilosMaintenanceCard(
        {
          ...restore,
          phase: 'verifying',
          stoppedAgentCount: null,
          agentStartGateClosed: null,
        },
        NOW,
      )?.agentStartCaption,
    ).toBe('—')
  })

  it('renders a stopped count with the preserved types and the published gate', () => {
    const card = hilosMaintenanceCard(
      state({
        phase: 'active',
        operation: 'restore',
        stoppedAgentCount: 6,
        preservedAgentTypes: ['hilos_mail'],
        agentStartGateClosed: true,
        diagnosticsNodeId: 'node-1',
      }),
      NOW,
    )
    expect(card).toMatchObject({
      stoppedAgentCount: 6,
      preservedAgentTypes: ['hilos_mail'],
      stoppedAgentsCaption: '6 · hilos_mail left running',
      diagnosticsNodeId: 'node-1',
      agentStartGateClosed: true,
      agentStartCaption: 'closed',
    })
    expect(card?.stoppedAgentsCaption).not.toContain('cluster')
    expect(
      hilosMaintenanceCard(
        state({
          phase: 'verifying',
          operation: 'restore',
          stoppedAgentCount: 0,
          preservedAgentTypes: [],
          agentStartGateClosed: false,
        }),
        NOW,
      ),
    ).toMatchObject({
      stoppedAgentCount: 0,
      preservedAgentTypes: [],
      stoppedAgentsCaption: '0',
      agentStartGateClosed: false,
      agentStartCaption: 'open',
    })
    expect(
      hilosMaintenanceCard(
        state({
          phase: 'active',
          operation: 'restore',
          initiatorAgentType: null,
          initiatorNodeId: null,
        }),
        NOW,
      )?.initiatorCaption,
    ).toBe('— · node —')
  })
})

describe('maintenance restore ladder', () => {
  const restore = state({
    phase: 'verifying',
    operation: 'restore',
    initiatorAgentType: 'hilos_backup',
    initiatorNodeId: 'node-1',
  })

  it('names the initiating browser and anyone else only while restore is verifying', () => {
    expect(hilosMaintenanceRestoreLadder(null)).toBeNull()
    expect(
      hilosMaintenanceRestoreLadder({ ...restore, isInitiator: true }),
    ).toBe('initiator')
    expect(hilosMaintenanceRestoreLadder(restore)).toBe('other')
    expect(
      hilosMaintenanceRestoreLadder({ ...restore, manual: true }),
    ).toBeNull()
    expect(
      hilosMaintenanceRestoreLadder({ ...restore, phase: 'active' }),
    ).toBeNull()
    expect(
      hilosMaintenanceRestoreLadder({
        ...restore,
        operation: 'manual_maintenance',
      }),
    ).toBeNull()
    expect(
      hilosMaintenanceOtherBrowserLine({
        ...restore,
        initiatorAgentType: null,
        initiatorNodeId: null,
      }),
    ).toBe(
      'The operation is run by — on node —. Only the browser that started it can open the system.',
    )
    expect(hilosMaintenanceOtherBrowserLine(restore)).toBe(
      'The operation is run by hilos_backup on node node-1. Only the browser that started it can open the system.',
    )
  })

  it.each(['A$&B', '$$', "$'", '$`', '$1'])(
    'keeps the other-browser node name %s literal',
    (initiatorNodeName) => {
      expect(
        hilosMaintenanceOtherBrowserLine(
          state({
            initiatorAgentType: 'hilos_backup',
            initiatorNodeId: 'node-1',
            initiatorNodeName,
          }),
        ),
      ).toBe(
        `The operation is run by hilos_backup on node ${initiatorNodeName} (node-1). Only the browser that started it can open the system.`,
      )
    },
  )
})
