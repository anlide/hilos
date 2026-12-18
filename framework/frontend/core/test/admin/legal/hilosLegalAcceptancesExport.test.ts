import { hilosTimeZone } from '../../../src/timeZone/timeZoneState.js'
// The export of the acceptance records (HIL-1234): the store follows the page
// answer and then the latest frame, the order carries the table's filters and
// search behind the confirmation step, and the lines say what the export holds.
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosLegalAcceptancesExport,
  createHilosLegalAcceptancesExportStore,
  hilosLegalAcceptancesExportFilterLine,
  hilosLegalAcceptancesExportStatus,
  hilosLegalAcceptancesExportStatusRoom,
  legalAcceptancesExportNodeSchema,
  LEGAL_ACCEPTANCES_EXPORT_ACTION,
  LEGAL_ACCEPTANCES_EXPORT_SIGNAL,
  type HilosLegalAcceptancesExportNode,
} from '../../../src/admin/legal/hilosLegalAcceptancesExport.js'
import {
  LEGAL_DOCUMENT_FILTER,
  LEGAL_REVISION_FILTER,
} from '../../../src/admin/legal/hilosLegal.js'
import { HILOS_STEP_UP_START_ACTION } from '../../../src/auth/stepUp.js'
import {
  bindStepUpConfirmed,
  SIGNAL_STEP_UP_CONFIRMED,
} from '../../../src/auth/stepUpConfirmed.js'
import {
  ActionError,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../../src/connection/createHilosConnection.js'
import { type HilosConnection } from '../../../src/connection/HilosConnection.js'
import { formatBytes } from '../../../src/format/bytes.js'
import { type HilosLegalContext } from '../../../src/legal/legalAgreements.js'
import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../../src/protocol/constants.js'
import { type ProjectSignal } from '../../../src/protocol/parseSignal.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { applyServerTime } from '../../../src/session/serverClock.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import { hilosToasts } from '../../../src/state/toasts.js'
import { deferred, Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { withLegalPageAnswer } from './legalPageWire.js'

const preparing = {
  state: 'preparing',
  document: 'terms',
  revisionId: '2026-09-27',
  search: 'anna',
  requestedAt: 1000,
  finishedAt: null,
  expiresAt: null,
  sizeBytes: null,
  records: null,
} as const satisfies HilosLegalAcceptancesExportNode
const ready = {
  state: 'ready',
  document: null,
  revisionId: null,
  search: null,
  requestedAt: 1000,
  finishedAt: 2000,
  expiresAt: 3000,
  sizeBytes: 4567,
  records: 1234,
} as const satisfies HilosLegalAcceptancesExportNode
const failed = {
  ...ready,
  state: 'failed',
  sizeBytes: null,
  records: null,
} as const satisfies HilosLegalAcceptancesExportNode

const wirePreparing = {
  state: 'preparing',
  document: 'terms',
  revisionId: 'old',
  search: 'alice',
  requestedAt: 1767225600000,
  finishedAt: null,
  expiresAt: null,
  sizeBytes: null,
  records: null,
} as const satisfies HilosLegalAcceptancesExportNode

async function withAcceptanceOrder(
  assertOrder: (
    socket: Socket,
    frame: string,
    handle: ActionHandle,
  ) => void | Promise<void>,
): Promise<void> {
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const dispatch = vi.spyOn(actions, 'dispatch')
  const exporter = createHilosLegalAcceptancesExport(
    { connection, actions, scopes: new ScopeManager() },
    {
      filter: createSignal({
        [LEGAL_DOCUMENT_FILTER]: 'terms',
        [LEGAL_REVISION_FILTER]: 'old',
      }),
      search: createSignal('alice'),
    },
  )

  connection.connect()
  socket.emit('open')
  exporter.start()
  const complete = exporter.export()

  try {
    expect(dispatch.mock.calls[0]?.[0]).toBe(HILOS_STEP_UP_START_ACTION)
    const opening = dispatch.mock.results[0]
    if (opening?.type !== 'return') throw new Error('Expected step-up request')

    const sent = deferred<string>()
    socket.send.mockImplementationOnce((text: string) => sent.resolve(text))
    socket.emit('message', {
      data: JSON.stringify({
        type: SIGNAL_TYPE_ACTION_SUCCESS,
        outcome: 'success',
        requestId: opening.value.requestId,
        data: {
          requestId: opening.value.requestId,
          action: HILOS_STEP_UP_START_ACTION,
          reply: { required: false, purpose: 'export acceptance records' },
        },
      }),
    })

    const frame = await Promise.race([
      sent.promise,
      complete.then(() => {
        throw new Error('Export completed without sending an order')
      }),
    ])
    expect(dispatch.mock.calls[1]?.[0]).toBe(LEGAL_ACCEPTANCES_EXPORT_ACTION)
    const order = dispatch.mock.results[1]
    if (order?.type !== 'return') throw new Error('Expected tracked order')
    await assertOrder(socket, frame, order.value)
  } finally {
    connection.close()
    await complete
    exporter.dispose()
  }
}

/**
 * A page, its frames and its actions; the step-up answers by `stepUp`.
 *
 * @param stepUp How the server answers the opening of the step.
 * @param exportReply What the order itself answers: success, a refusal, or a
 *   reply the test settles later.
 */
function world(
  stepUp: 'skip' | 'ask' | 'refused' = 'skip',
  exportReply: Error | Promise<unknown> | null = null,
) {
  const listeners = new Set<(frame: ProjectSignal) => void>()
  const scopes = new ScopeManager()
  const page = scopes.openPage('hilos_legal_acceptances')
  const sent: Array<{ name: string; data: unknown }> = []
  const answers: Record<string, unknown> = {
    hilos_step_up_start:
      stepUp === 'refused'
        ? new ActionError(
            'hilos_step_up_start',
            'fail',
            'Only an active administrator can do this',
          )
        : {
            required: stepUp === 'ask',
            purpose: 'export acceptance records',
            method: 'password',
          },
    legal_acceptances_export: exportReply ?? {},
  }
  const context = {
    scopes,
    connection: {
      on(_: string, listener: (frame: ProjectSignal) => void) {
        listeners.add(listener)
        return () => listeners.delete(listener)
      },
    },
    actions: {
      dispatch(name: string, data: unknown) {
        sent.push({ name, data })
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
    },
  } as unknown as HilosLegalContext
  const table = {
    filter: createSignal<Record<string, unknown>>({
      document: 'terms',
      revision: 'current',
    }),
    search: createSignal('anna'),
  }

  bindStepUpConfirmed(context.connection as unknown as HilosConnection)

  return {
    page,
    context,
    table,
    sent,
    answers,
    names: () => sent.map((entry) => entry.name),
    emit(legalAcceptancesExport: unknown) {
      for (const listener of listeners)
        listener({
          type: LEGAL_ACCEPTANCES_EXPORT_SIGNAL,
          data: { legalAcceptancesExport },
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
  }
}

afterEach(() => {
  vi.useRealTimers()
  applyServerTime(Date.now())
})

describe('acceptance export wire contracts', () => {
  it('reads the existing export when the page answers', async () => {
    await readWireContract('page/hilos_legal_acceptances.json').prove({
      admin: ({ text }) => {
        withLegalPageAnswer(
          HilosPages.LEGAL_ACCEPTANCES,
          {},
          text,
          (context) => {
            const store = createHilosLegalAcceptancesExportStore(context)
            store.start()
            try {
              expect(store.state.get()).toEqual(wirePreparing)
              const identity = pageIdentity(context.scopes).get()
              expect(identity?.label).toBe('Acceptances')
              expect(identity?.breadcrumb.at(-1)).toEqual({
                page: HilosPages.LEGAL_ACCEPTANCES,
                label: 'Acceptances',
              })
            } finally {
              store.dispose()
            }
          },
        )
      },
    })
  })

  it('takes the standalone preparing state from the connection', async () => {
    await readWireContract(
      'frame/hilos_legal_acceptances_export_state.json',
    ).prove({
      preparing: ({ text }) => {
        const socket = new Socket()
        const { connection } = createHilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
        })
        const store = createHilosLegalAcceptancesExportStore({
          connection,
          scopes: new ScopeManager(),
        })
        try {
          connection.connect()
          socket.emit('open')
          store.start()
          expect(store.state.get()).toBeNull()

          socket.emit('message', { data: text })

          expect(store.state.get()).toEqual(wirePreparing)
        } finally {
          store.dispose()
          connection.close()
        }
      },
    })
  })

  it('sends the order and settles its tracked success and refusal', async () => {
    await readWireContract('action/legal_acceptances_export.json').prove({
      request: (contractCase) =>
        withAcceptanceOrder((_socket, frame) => contractCase.expectSent(frame)),
      refused: ({ text }) =>
        withAcceptanceOrder(async (socket, _frame, handle) => {
          socket.emit('message', { data: text })
          await expect(handle.done).rejects.toBeInstanceOf(ActionError)
          await expect(handle.done).rejects.toMatchObject({
            action: 'legal_acceptances_export',
            outcome: 'fail',
            message:
              'Your confirmation has expired. Close this window and start again.',
          })
        }),
      ordered: ({ text }) =>
        withAcceptanceOrder(async (socket, _frame, handle) => {
          socket.emit('message', { data: text })
          await expect(handle.done).resolves.toEqual({
            message: undefined,
            reply: undefined,
          })
        }),
    })
  })
})

describe('the export node', () => {
  it('rejects a ready node without the figures its line names', () => {
    expect(
      legalAcceptancesExportNodeSchema.safeParse({ ...ready, records: null })
        .success,
    ).toBe(false)
    expect(legalAcceptancesExportNodeSchema.safeParse(failed).success).toBe(
      true,
    )
  })
})

describe('createHilosLegalAcceptancesExportStore', () => {
  it('starts from the page answer, with absolute server moments', () => {
    vi.useFakeTimers()
    vi.setSystemTime(0)
    applyServerTime(100)
    const w = world()
    w.page.data.set('legalAcceptancesExport', preparing)
    const store = createHilosLegalAcceptancesExportStore(w.context)
    store.start()

    expect(store.state.get()).toEqual({ ...preparing, requestedAt: 1000 })
    store.dispose()
  })

  it('takes a frame after the answer, and whichever arrived last wins', () => {
    const w = world()
    w.page.data.set('legalAcceptancesExport', preparing)
    const store = createHilosLegalAcceptancesExportStore(w.context)
    store.start()

    w.emit(ready)
    expect(store.state.get()?.state).toBe('ready')
    w.page.data.set('legalAcceptancesExport', failed)
    expect(store.state.get()?.state).toBe('failed')
    w.emit(preparing)
    expect(store.state.get()?.state).toBe('preparing')
    w.emit(null)
    expect(store.state.get()).toBeNull()
    store.dispose()
  })

  it('reads an absent section — a viewer of the admin view mode — as no export', () => {
    const w = world()
    const store = createHilosLegalAcceptancesExportStore(w.context)
    store.start()

    expect(store.state.get()).toBeNull()
    w.emit({ ...ready, state: 'unknown' })
    expect(store.state.get()).toBeNull()
    store.dispose()
  })

  it('forgets the export and takes no frame once disposed', () => {
    const w = world()
    w.page.data.set('legalAcceptancesExport', ready)
    const store = createHilosLegalAcceptancesExportStore(w.context)
    store.start()
    store.dispose()

    expect(store.state.get()).toBeNull()
    w.emit(ready)
    expect(store.state.get()).toBeNull()
  })
})

describe('createHilosLegalAcceptancesExport', () => {
  it('orders the table’s filters and search when the step is skipped, and a repeat does not go', async () => {
    const w = world('skip')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await Promise.all([exporter.export(), exporter.export()])

    expect(w.sent).toEqual([
      {
        name: 'hilos_step_up_start',
        data: { operation: 'export_legal_acceptances' },
      },
      {
        name: 'legal_acceptances_export',
        data: { document: 'terms', revisionId: 'current', search: 'anna' },
      },
    ])
    expect(exporter.open.get()).toBe(false)
    expect(exporter.state.get()).toBeNull()
    exporter.dispose()
  })

  it('sends null for a filter the table does not hold and for a blank search', async () => {
    const w = world('skip')
    w.table.filter.set({})
    w.table.search.set('   ')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await exporter.export()

    expect(w.sent.at(-1)).toEqual({
      name: 'legal_acceptances_export',
      data: { document: null, revisionId: null, search: null },
    })
    exporter.dispose()
  })

  it('asks in the window and orders only after the confirmation', async () => {
    const w = world('ask')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await exporter.export()
    expect(exporter.open.get()).toBe(true)
    expect(w.names()).toEqual(['hilos_step_up_start'])

    exporter.stepUp.password.set('a proof')
    await exporter.confirm()

    expect(w.names()).toEqual([
      'hilos_step_up_start',
      'hilos_step_up_confirm',
      'legal_acceptances_export',
    ])
    expect(w.sent.at(-1)?.data).toEqual({
      document: 'terms',
      revisionId: 'current',
      search: 'anna',
    })
    expect(exporter.open.get()).toBe(false)
    expect(exporter.stepUp.password.get()).toBe('')
    exporter.dispose()
  })

  it('keeps a refusal of the step on the page and sends no order', async () => {
    const w = world('refused')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await exporter.export()

    expect(exporter.refusal.get()).toBe(
      'Only an active administrator can do this',
    )
    expect(exporter.open.get()).toBe(false)
    expect(w.names()).toEqual(['hilos_step_up_start'])
    exporter.dispose()
  })

  it('keeps a refusal of the order itself', async () => {
    const w = world(
      'skip',
      new ActionError(
        'legal_acceptances_export',
        'fail',
        'Invalid export filter',
      ),
    )
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await exporter.export()

    expect(exporter.refusal.get()).toBe('Invalid export filter')
    exporter.dispose()
  })

  it('does not order while an export is preparing, and closes the window when another tab ordered', async () => {
    const w = world('ask')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    await exporter.export()
    expect(exporter.open.get()).toBe(true)
    w.emit(preparing)
    expect(exporter.open.get()).toBe(false)

    await exporter.export()
    await exporter.confirm()
    expect(w.names()).toEqual(['hilos_step_up_start'])
    exporter.dispose()
  })

  it('closes the window without ordering when another tab of the session confirms the export', async () => {
    const w = world('ask')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()
    await exporter.export()

    w.confirmedElsewhere(['export_legal_acceptances'])

    // The tab that confirmed orders the export; this window just goes away.
    expect(exporter.open.get()).toBe(false)
    expect(w.names()).toEqual(['hilos_step_up_start'])
    exporter.dispose()
  })

  it('closes the window without ordering when Send again finds the export already confirmed', async () => {
    const w = world('ask')
    w.answers.hilos_step_up_start = {
      required: true,
      purpose: 'export acceptance records',
      method: 'email_code',
      destination: 'admin@example.test',
    }
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()
    await exporter.export()
    w.answers.hilos_step_up_start = {
      required: false,
      purpose: 'export acceptance records',
    }

    await exporter.stepUp.sendAgain()

    expect(exporter.open.get()).toBe(false)
    expect(w.names()).toEqual(['hilos_step_up_start', 'hilos_step_up_start'])
    exporter.dispose()
  })

  it('does not order if the window closes while the step is opening', async () => {
    const w = world('skip')
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()

    const pending = exporter.export()
    exporter.close()
    await pending

    expect(w.names()).toEqual(['hilos_step_up_start'])
    exporter.dispose()
  })

  it('toasts the late refusal of an order whose window closed (HIL-2657)', async () => {
    let refuse!: (error: ActionError) => void
    const w = world(
      'ask',
      new Promise((_resolve, fail) => {
        refuse = fail
      }),
    )
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()
    await exporter.export()
    exporter.stepUp.password.set('a proof')
    const confirming = exporter.confirm()
    await vi.waitFor(() =>
      expect(w.names()).toContain('legal_acceptances_export'),
    )
    exporter.close()
    refuse(
      new ActionError('legal_acceptances_export', 'fail', 'Export refused.'),
    )
    await confirming

    expect(exporter.open.get()).toBe(false)
    expect(exporter.refusal.get()).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => ({ message, severity })),
    ).toEqual([{ message: 'Export refused.', severity: 'error' }])
    hilosToasts.clear()
    exporter.dispose()
  })

  it('follows the export again after a restart', () => {
    const w = world()
    const exporter = createHilosLegalAcceptancesExport(w.context, w.table)
    exporter.start()
    exporter.dispose()
    exporter.start()

    w.emit(ready)
    expect(exporter.state.get()?.state).toBe('ready')
    exporter.dispose()
  })
})

describe('the lines of the export', () => {
  it('says what the export holds, or all records when nothing narrowed it', () => {
    expect(
      hilosLegalAcceptancesExportFilterLine({
        document: null,
        revisionId: null,
        search: null,
      }),
    ).toBe('All records')
    expect(hilosLegalAcceptancesExportFilterLine(preparing)).toBe(
      'Terms of use · 27.09.2026 · “anna”',
    )
    expect(
      hilosLegalAcceptancesExportFilterLine({
        document: 'privacy',
        revisionId: null,
        search: null,
      }),
    ).toBe('Privacy policy')
    expect(
      hilosLegalAcceptancesExportFilterLine({
        document: null,
        revisionId: null,
        search: 'olena',
      }),
    ).toBe('“olena”')
  })

  it('says the state of the export in the reader’s words', () => {
    expect(hilosLegalAcceptancesExportStatus(null)).toBe('')
    expect(hilosLegalAcceptancesExportStatus(preparing)).toBe(
      'Preparing the export… Started at 01.01.1970 00:00:01.',
    )
    expect(hilosLegalAcceptancesExportStatus(ready)).toBe(
      `Export ready · 1,234 records · ${formatBytes(4567)} · available until 01.01.1970 00:00:03`,
    )
    expect(hilosLegalAcceptancesExportStatus(failed)).toBe(
      'We could not prepare the export.',
    )
    expect(hilosLegalAcceptancesExportStatusRoom()).toMatch(/^Export ready · /)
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
      expect(
        hilosLegalAcceptancesExportStatus({ ...preparing, requestedAt: at }),
      ).toBe('Preparing the export… Started at 31.12.2025 16:30:05.')
      expect(
        hilosLegalAcceptancesExportStatus({ ...ready, expiresAt: at }),
      ).toBe(
        'Export ready · 1,234 records · 4.5 KB · available until 31.12.2025 16:30:05',
      )
      const w = world()
      w.page.data.set('legalAcceptancesExport', {
        ...ready,
        requestedAt: at,
        finishedAt: at + 1,
        expiresAt: at + 2,
      })
      const store = createHilosLegalAcceptancesExportStore(w.context)
      store.start()
      expect(store.state.get()).toEqual({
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
      expect(store.state.get()).toEqual({
        ...ready,
        requestedAt: at + 3,
        finishedAt: at + 4,
        expiresAt: at + 5,
      })
      store.dispose()
    } finally {
      zone.mockRestore()
      applyServerTime(Date.now())
    }
  },
)
