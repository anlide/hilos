import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosChangeLogBatchesTable,
  createHilosChangeLogBatchSendBack,
  type HilosChangeLogReceiptContext,
} from '../../../src/admin/changeLog/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

function wireBatch(
  state = 'returned',
  protectedFromNight = state === 'returned',
) {
  return {
    rowKey: 'batch-1',
    slots: {
      batch: {
        month: '2025-08',
        state,
        protectedFromNight,
        canSendBack: state === 'returned' && protectedFromNight,
      },
    },
  }
}

function setup() {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(JSON.parse(String(text))),
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = new ActionLifecycle(connection)
  const scopes = new ScopeManager()
  const context: HilosChangeLogReceiptContext = { connection, scopes, actions }
  const batches = createHilosChangeLogBatchesTable(context)
  const confirmation = createHilosChangeLogBatchSendBack(context, batches)

  function show(row = wireBatch()) {
    batches.controller.ingestWindow([row], 1, true, null, null, 25, 0)
  }

  const failures: unknown[] = []
  const successes: Array<string | undefined> = []
  const run: HilosActionRun = vi.fn(async (handle) => {
    try {
      const result = await handle.done
      successes.push(result.message)
      return true
    } catch (error) {
      failures.push(error)
      return false
    }
  })

  connection.connect()
  listeners.get('open')?.({})
  scopes.openPage(HilosPages.CHANGE_LOG_ARCHIVE)
  batches.start()
  confirmation.start()
  show()
  cleanups.push(() => {
    confirmation.dispose()
    batches.dispose()
    connection.close()
  })

  const requests = () => sent.filter((frame) => frame.type === 'action')
  return {
    confirmation,
    controller: batches.controller,
    show,
    sent,
    requests,
    run,
    failures,
    successes,
    reply(requestId = requests().at(-1)?.requestId, reason?: string) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: reason ? 'action_error' : 'action_success',
          requestId,
          outcome: reason ? 'fail' : 'success',
          data: {
            action: 'hilos_change_log_batch_send_back',
            ...(reason
              ? { reason }
              : { message: 'Month 2025-08 leaves for the archive tonight' }),
          },
        }),
      })
    },
  }
}

describe('createHilosChangeLogBatchSendBack', () => {
  it('takes the envelope row into focus and displays the month', () => {
    const h = setup()
    h.confirmation.open('2025-08')
    expect(h.sent.at(-1)).toEqual({
      type: 'table_row_focus',
      page: HilosPages.CHANGE_LOG_ARCHIVE,
      tableKey: 'hilosChangeLogBatches',
      rowKey: 'batch-1',
    })
    expect(h.confirmation.target.get()).toEqual({
      month: '2025-08',
      label: 'August 2025',
    })
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.canSubmit.get()).toBe(true)
    h.confirmation.close()
    expect(h.controller.focusedRow.get()).toBeUndefined()
    expect(h.sent.at(-1)).toMatchObject({ type: 'table_row_focus', rowKey: '' })
  })

  it.each([
    ['archived', false],
    ['transferring', false],
    ['returning', false],
    ['returned', false],
  ])(
    'does not open for a %s batch with nightly protection %s',
    (state, protectedFromNight) => {
      const h = setup()
      h.show(wireBatch(state, protectedFromNight))
      h.confirmation.open('2025-08')
      expect(h.confirmation.openState.get()).toBe(false)
      expect(h.controller.focusedRow.get()).toBeUndefined()
    },
  )

  it.each(['deleted', 'sent back'])(
    'keeps the confirmation visible and prevents submit when the batch becomes %s',
    async (change) => {
      const h = setup()
      h.confirmation.open('2025-08')
      const captured = h.confirmation.target.get()
      h.controller.ingestDelta(
        change === 'deleted'
          ? { kind: 'row_removed', rowKey: 'batch-1', reason: 'deleted' }
          : {
              kind: 'row_updated',
              rowKey: 'batch-1',
              row: wireBatch('returned', false),
            },
      )
      expect(h.confirmation.openState.get()).toBe(true)
      expect(h.confirmation.target.get()).toBe(captured)
      expect(h.confirmation.notice.get()).toEqual({
        kind: 'deleted',
        text: 'This month can no longer be sent back.',
      })
      expect(h.confirmation.submitAvailable.get()).toBe(false)
      await h.confirmation.submit(h.run)
      expect(h.requests()).toEqual([])
    },
  )

  it('sends only the month and closes on tracked success after the live row changes', async () => {
    const h = setup()
    h.confirmation.open('2025-08')
    const pending = h.confirmation.submit(h.run)
    expect(h.confirmation.saving.get()).toBe(true)
    expect(h.confirmation.submitAvailable.get()).toBe(true)
    expect(h.confirmation.canSubmit.get()).toBe(false)
    await h.confirmation.submit(h.run)
    expect(h.requests()).toEqual([
      {
        type: 'action',
        action: 'hilos_change_log_batch_send_back',
        data: { month: '2025-08' },
        requestId: expect.any(String),
      },
    ])
    h.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'batch-1',
      row: wireBatch('returned', false),
    })
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.saving.get()).toBe(true)
    h.reply()
    await pending
    expect(h.successes).toEqual([
      'Month 2025-08 leaves for the archive tonight',
    ])
    expect(h.confirmation.openState.get()).toBe(false)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.controller.focusedRow.get()).toBeUndefined()
  })

  it('delivers the server refusal to the runner and lets the reader retry', async () => {
    const h = setup()
    const reason =
      'The archive is being backed up: send month 2025-08 back when the backup is done'
    h.confirmation.open('2025-08')
    const captured = h.confirmation.target.get()
    const pending = h.confirmation.submit(h.run)
    h.reply(undefined, reason)
    await pending
    expect(h.failures).toMatchObject([{ message: reason }])
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.target.get()).toBe(captured)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.confirmation.canSubmit.get()).toBe(true)
    expect(h.requests()).toHaveLength(1)

    const retry = h.confirmation.submit(h.run)
    h.reply()
    await retry
    expect(h.confirmation.openState.get()).toBe(false)
  })
})
