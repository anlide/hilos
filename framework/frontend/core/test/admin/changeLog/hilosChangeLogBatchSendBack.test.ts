import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosChangeLogBatchesTable,
  createHilosChangeLogBatchSendBack,
} from '../../../src/admin/changeLog/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { ActionError } from '../../../src/connection/actionLifecycle.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { openChangeLogWireSocket } from './changeLogWireSocket.js'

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
  const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG_ARCHIVE)
  const { context, socket } = client
  const frames = () =>
    socket.send.mock.calls.map(
      ([text]) => JSON.parse(String(text)) as Record<string, unknown>,
    )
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

  batches.start()
  confirmation.start()
  show()
  cleanups.push(() => {
    confirmation.dispose()
    batches.dispose()
    client.close()
  })

  const requests = () => frames().filter((frame) => frame.type === 'action')
  return {
    confirmation,
    controller: batches.controller,
    show,
    client,
    get sent() {
      return frames()
    },
    requests,
    run,
    failures,
    successes,
    reply(requestId = requests().at(-1)?.requestId, reason?: string) {
      socket.emit('message', {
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

it('proves the Change Log send-back action on the wire', async () => {
  await readWireContract('action/hilos_change_log_batch_send_back.json').prove({
    request: async (wire) => {
      const h = setup()
      h.confirmation.open('2025-08')
      const pending = h.confirmation.submit(h.run)
      try {
        wire.expectSent(h.client.lastRequest())
      } finally {
        h.client.close()
        await pending
      }
    },
    accepted: async (wire) => {
      const h = setup()
      h.confirmation.open('2025-08')
      const pending = h.confirmation.submit(h.run)
      h.client.receive(wire, 'success')
      await pending
      expect(h.successes).toEqual([
        'Month 2025-08 stays in the database while the journal is kept forever',
      ])
      expect(h.confirmation.openState.get()).toBe(false)
    },
    refused: async (wire) => {
      const h = setup()
      h.confirmation.open('2025-08')
      const pending = h.confirmation.submit(h.run)
      h.client.receive(wire, 'fail')
      await pending
      expect(h.failures).toEqual([expect.any(ActionError)])
      expect(h.failures).toMatchObject([
        {
          action: 'hilos_change_log_batch_send_back',
          outcome: 'fail',
          message: 'Month 2025-08 has already been sent back',
        },
      ])
      expect(h.confirmation.openState.get()).toBe(true)
      expect(h.confirmation.canSubmit.get()).toBe(true)
    },
  })
})
