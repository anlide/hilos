import { hilosTimeZone } from '../../src/timeZone/timeZoneState.js'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
} from '../../src/connection/actionLifecycle.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  bindStepUpConfirmed,
  SIGNAL_STEP_UP_CONFIRMED,
} from '../../src/auth/stepUpConfirmed.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import { createSignal } from '../../src/state/signal.js'
import { hilosToasts } from '../../src/state/toasts.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { formatCalendarDate } from '../../src/format/date.js'
import { applyServerTime } from '../../src/session/serverClock.js'
import {
  createHilosDataExportFlow,
  createHilosProfileDataExport,
  describeHilosDataExport,
  dataExportStatusText,
  profileDataExportNode,
  createHilosDataExportStore,
  dataExportNodeSchema,
  HILOS_DATA_EXPORT_ORDER_ACTION,
  PROFILE_DATA_EXPORT_SECTION,
  type DataExportNode,
} from '../../src/profile/dataExport.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import { type Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'
import {
  expectSettledAsCase,
  openWireSocket,
  type WireAnswer,
} from '../wireContract/wireSocket.js'

async function proveOrderCase(
  proof: (handle: ActionHandle, socket: Socket) => void | Promise<void>,
) {
  const { socket, connection, actions } = openWireSocket()
  const store = createHilosDataExportStore(connection, createSignal(null))
  const flow = createHilosDataExportFlow(actions, store)
  // The confirmation belongs to another contract. The order is action 1 on this socket.
  vi.spyOn(flow.stepUp, 'open').mockResolvedValue('skip')
  const dispatch = vi.spyOn(actions, 'dispatch')
  const pending = flow.prepare()

  try {
    await Promise.resolve()
    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      HILOS_DATA_EXPORT_ORDER_ACTION,
      {},
    )
    await proof(dispatch.mock.results[0].value, socket)
  } finally {
    connection.close()
    await pending
    flow.dispose()
  }
}

function receiveOrderReply(contractCase: WireContractCase, answer: WireAnswer) {
  return proveOrderCase(async (handle, socket) => {
    socket.emit('message', { data: contractCase.text })
    await expectSettledAsCase(handle.done, contractCase, answer)
  })
}

function world(answers: Record<string, unknown> = {}) {
  const listeners = new Set<(frame: ProjectSignal) => void>()
  const connection = {
    on: (_: string, listener: (frame: ProjectSignal) => void) => {
      listeners.add(listener)
      return () => listeners.delete(listener)
    },
  } as unknown as HilosConnection
  const initial = createSignal<DataExportNode | null>(null)
  const sent: string[] = []
  const actions = {
    dispatch(name: string) {
      sent.push(name)
      const reply = answers[name] ?? {}
      return {
        done:
          reply instanceof Error
            ? Promise.reject(reply)
            : reply instanceof Promise
              ? reply.then((value) => ({ reply: value }))
              : Promise.resolve({ reply }),
      }
    },
  } as unknown as ActionLifecycle
  const store = createHilosDataExportStore(connection, initial)
  store.start()
  const flow = createHilosDataExportFlow(actions, store)
  const offConfirmed = bindStepUpConfirmed(connection)
  return {
    initial,
    store,
    flow,
    sent,
    emit(dataExport: unknown) {
      for (const listener of listeners)
        listener({
          type: 'hilos_data_export_state',
          data: { dataExport },
        } as unknown as ProjectSignal)
    },
    /** Another tab of the session confirmed these operations (HIL-1330). */
    confirmedElsewhere(operations: string[]) {
      for (const listener of listeners)
        listener({
          type: SIGNAL_STEP_UP_CONFIRMED,
          data: { operations },
        } as unknown as ProjectSignal)
    },
    dispose() {
      offConfirmed()
      flow.dispose()
      store.dispose()
    },
  }
}
const preparing = {
  state: 'preparing',
  requestedAt: 1000,
  finishedAt: null,
  expiresAt: null,
  sizeBytes: null,
} as const
const ready = {
  state: 'ready',
  requestedAt: 1000,
  finishedAt: 2000,
  expiresAt: 3000,
  sizeBytes: 456,
} as const

afterEach(() => {
  vi.useRealTimers()
  applyServerTime(Date.now())
})

describe('data export wire contracts', () => {
  it('sends the order and settles its success and refusal', async () => {
    await readWireContract('action/hilos_data_export_order.json').prove({
      request: (contractCase) =>
        proveOrderCase((_, socket) => {
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        }),
      success: (contractCase) => receiveOrderReply(contractCase, 'success'),
      refused: (contractCase) => receiveOrderReply(contractCase, 'refused'),
    })
  })

  it('applies the Profile Data subscription to the copy and page head', async () => {
    await readWireContract('page/hilos_profile_data.json').prove({
      ready: (contractCase) => {
        const { socket, connection, actions } = openWireSocket()
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const { flow, store } = createHilosProfileDataExport({
          connection,
          scopes,
          actions,
        })
        const answer = contractCase.frame.data as WireJsonObject
        const data = (answer.payload as WireJsonObject).data as WireJsonObject

        try {
          store.start()
          pages.releaseOnSession()
          pages.subscribe(HilosPages.PROFILE_DATA)
          socket.emit('message', { data: contractCase.text })

          expect(store.state.get()).toStrictEqual(
            data[PROFILE_DATA_EXPORT_SECTION],
          )
          expect(pageIdentity(scopes).get()).toStrictEqual({
            label: data.pageLabel,
            lead: data.pageLead,
            breadcrumb: data.pageBreadcrumb,
            children: data.pageChildren,
            pageHeadOwner: {
              ...(data.pageHeadOwner as WireJsonObject),
              icon: null,
            },
            pageTabs: data.pageTabs,
          })
        } finally {
          flow.dispose()
          store.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })

  it('reads the group state frames through the registered schema', async () => {
    const { socket, connection } = openWireSocket()
    const store = createHilosDataExportStore(connection, createSignal(null))
    function receive(contractCase: WireContractCase) {
      socket.emit('message', { data: contractCase.text })
      const data = contractCase.frame.data as WireJsonObject
      expect(store.state.get()).toStrictEqual(data[PROFILE_DATA_EXPORT_SECTION])
    }

    try {
      store.start()
      await readWireContract('frame/hilos_data_export_state.json').prove({
        preparing: receive,
        ready: receive,
        failed: receive,
        absent: receive,
      })
    } finally {
      store.dispose()
      connection.close()
    }
  })
})

describe('data export', () => {
  it('rejects a ready node without the metadata needed to download it', () => {
    expect(
      dataExportNodeSchema.safeParse({ ...preparing, state: 'ready' }).success,
    ).toBe(false)
  })
  it('follows initial state, group updates, expiry and disposal with absolute server moments', () => {
    vi.useFakeTimers()
    vi.setSystemTime(0)
    applyServerTime(100)
    const w = world()
    w.initial.set(preparing)
    expect(w.store.state.get()?.requestedAt).toBe(1000)
    w.emit(ready)
    expect(w.store.state.get()).toEqual({
      ...ready,
      requestedAt: 1000,
      finishedAt: 2000,
      expiresAt: 3000,
    })
    w.emit(null)
    expect(w.store.state.get()).toBeNull()
    w.dispose()
    w.emit(ready)
    expect(w.store.state.get()).toBeNull()
  })
  it('orders after a skipped proof without inventing a preparing state', async () => {
    const w = world({
      hilos_step_up_start: { required: false, purpose: 'export your data' },
    })
    await Promise.all([w.flow.prepare(), w.flow.prepare()])
    expect(w.sent).toEqual(['hilos_step_up_start', 'hilos_data_export_order'])
    expect(w.store.state.get()).toBeNull()
    expect(w.flow.open.get()).toBe(false)
    w.dispose()
  })
  it('opens confirmation and orders only after proof succeeds', async () => {
    const w = world({
      hilos_step_up_start: {
        required: true,
        purpose: 'export your data',
        method: 'password',
      },
    })
    await w.flow.prepare()
    expect(w.flow.open.get()).toBe(true)
    expect(w.sent).toEqual(['hilos_step_up_start'])
    w.flow.stepUp.password.set('a proof')
    await w.flow.confirm()
    expect(w.sent).toEqual([
      'hilos_step_up_start',
      'hilos_step_up_confirm',
      'hilos_data_export_order',
    ])
    expect(w.flow.open.get()).toBe(false)
    expect(w.flow.stepUp.password.get()).toBe('')
    w.dispose()
  })
  it('keeps an opening refusal on the block and sends no order', async () => {
    const w = world({
      hilos_step_up_start: new ActionError(
        'hilos_step_up_start',
        'fail',
        'Confirmation refused',
      ),
    })
    await w.flow.prepare()
    expect(w.flow.refusal.get()).toBe('Confirmation refused')
    expect(w.flow.open.get()).toBe(false)
    expect(w.sent).toEqual(['hilos_step_up_start'])
    w.dispose()
  })
  it('does not order while preparing and closes proof when another tab orders', async () => {
    const w = world({
      hilos_step_up_start: {
        required: true,
        purpose: 'export your data',
        method: 'password',
      },
    })
    await w.flow.prepare()
    w.emit(preparing)
    expect(w.flow.open.get()).toBe(false)
    await w.flow.prepare()
    expect(w.sent).toEqual(['hilos_step_up_start'])
    w.dispose()
  })
  it('closes without ordering when another tab of the session confirms the export', async () => {
    const w = world({
      hilos_step_up_start: {
        required: true,
        purpose: 'export your data',
        method: 'password',
      },
    })
    await w.flow.prepare()
    w.flow.stepUp.password.set('half typed')

    w.confirmedElsewhere(['export_data'])

    // The tab that confirmed orders the copy; this window just goes away.
    expect(w.flow.open.get()).toBe(false)
    expect(w.flow.stepUp.password.get()).toBe('')
    expect(w.sent).toEqual(['hilos_step_up_start'])
    w.dispose()
  })
  it('closes without ordering when Send again finds the export already confirmed', async () => {
    const answers: Record<string, unknown> = {
      hilos_step_up_start: {
        required: true,
        purpose: 'export your data',
        method: 'email_code',
        destination: 'person@example.test',
      },
    }
    const w = world(answers)
    await w.flow.prepare()
    answers.hilos_step_up_start = {
      required: false,
      purpose: 'export your data',
    }

    await w.flow.stepUp.sendAgain()

    expect(w.flow.open.get()).toBe(false)
    expect(w.sent).toEqual(['hilos_step_up_start', 'hilos_step_up_start'])
    w.dispose()
  })
  it('toasts the late refusal of an order whose window closed (HIL-2657)', async () => {
    let refuse!: (error: ActionError) => void
    const w = world({
      hilos_step_up_start: {
        required: true,
        purpose: 'export your data',
        method: 'password',
      },
      hilos_data_export_order: new Promise((_resolve, fail) => {
        refuse = fail
      }),
    })
    await w.flow.prepare()
    w.flow.stepUp.password.set('a proof')
    const confirming = w.flow.confirm()
    await vi.waitFor(() => expect(w.sent).toContain('hilos_data_export_order'))
    w.flow.close()
    refuse(
      new ActionError('hilos_data_export_order', 'fail', 'Export refused.'),
    )
    await confirming

    expect(w.flow.open.get()).toBe(false)
    expect(w.flow.refusal.get()).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => ({ message, severity })),
    ).toEqual([{ message: 'Export refused.', severity: 'error' }])
    hilosToasts.clear()
    w.dispose()
  })

  it('does not order if its surface closes while the opening is in flight', async () => {
    const w = world({
      hilos_step_up_start: { required: false, purpose: 'export your data' },
    })
    const pending = w.flow.prepare()
    w.flow.close()
    await pending
    expect(w.sent).toEqual(['hilos_step_up_start'])
    w.dispose()
  })
})

describe('profile data export', () => {
  it('summarizes all four copy states with the reader-zone expiry date', () => {
    expect(describeHilosDataExport(null)).toBe('No copy yet')
    expect(describeHilosDataExport(preparing)).toBe('Preparing a copy…')
    expect(describeHilosDataExport(ready)).toBe(
      `Copy ready until ${formatCalendarDate(ready.expiresAt)}`,
    )
    expect(
      describeHilosDataExport({ ...ready, state: 'failed', sizeBytes: null }),
    ).toBe('The last copy could not be prepared')
  })
  it('reads the section, clearing missing and malformed nodes across navigation', () => {
    const scopes = new ScopeManager()
    const node = profileDataExportNode(scopes)
    expect(node.get()).toBeNull()
    const page = scopes.openPage('hilos_profile_data')
    page.data.set('dataExport', ready)
    expect(node.get()).toEqual(ready)
    page.data.set('dataExport', { state: 'ready' })
    expect(node.get()).toBeNull()
    page.data.set('dataExport', null)
    expect(node.get()).toBeNull()
    scopes.openPage('hilos_profile').data.set('dataExport', preparing)
    expect(node.get()).toEqual(preparing)
    scopes.dropPage()
    expect(node.get()).toBeNull()
  })
  it('starts with page data and follows group frames until disposal', () => {
    const listeners = new Set<(frame: ProjectSignal) => void>()
    const connection = {
      on: (_: string, listener: (frame: ProjectSignal) => void) => {
        listeners.add(listener)
        return () => listeners.delete(listener)
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    scopes.openPage('hilos_profile_data').data.set('dataExport', preparing)
    const copy = createHilosProfileDataExport({
      connection,
      scopes,
      actions: {} as ActionLifecycle,
    })
    copy.store.start()
    expect(copy.store.state.get()?.state).toBe('preparing')
    for (const listener of listeners)
      listener({
        type: 'hilos_data_export_state',
        data: { dataExport: ready },
      } as unknown as ProjectSignal)
    expect(copy.store.state.get()?.state).toBe('ready')
    copy.flow.dispose()
    copy.store.dispose()
    expect(listeners.size).toBe(0)
    expect(copy.store.state.get()).toBeNull()
  })
})

it.each([-300_000, 300_000])(
  'displays absolute moments in the reader zone with clock drift %i',
  (drift) => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    applyServerTime(Date.now() + drift)
    try {
      const at = Date.parse('2026-01-01T00:30:05Z')
      expect(dataExportStatusText({ ...preparing, requestedAt: at })).toBe(
        'Preparing your copy… Started at 31.12.2025 16:30:05. You can close this page: the copy will wait here.',
      )
      expect(dataExportStatusText({ ...ready, expiresAt: at })).toBe(
        'Your copy is ready · 456 B · available until 31.12.2025',
      )
      expect(describeHilosDataExport({ ...ready, expiresAt: at })).toBe(
        'Copy ready until 31.12.2025',
      )
      const w = world()
      w.initial.set({
        ...ready,
        requestedAt: at,
        finishedAt: at + 1,
        expiresAt: at + 2,
      })
      expect(w.store.state.get()).toEqual({
        ...ready,
        requestedAt: at,
        finishedAt: at + 1,
        expiresAt: at + 2,
      })
      w.emit({
        ...ready,
        requestedAt: at + 3,
        finishedAt: at + 4,
        expiresAt: at + 5,
      })
      expect(w.store.state.get()).toEqual({
        ...ready,
        requestedAt: at + 3,
        finishedAt: at + 4,
        expiresAt: at + 5,
      })
      w.dispose()
    } finally {
      zone.mockRestore()
      applyServerTime(Date.now())
    }
  },
)
