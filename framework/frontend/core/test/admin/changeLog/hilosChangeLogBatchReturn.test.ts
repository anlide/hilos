import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  createHilosChangeLogBatchesTable,
  createHilosChangeLogBatchReturn,
} from '../../../src/admin/changeLog/index.js'
import { type HilosActionRun } from '../../../src/conflict/rowEditSession.js'
import { ActionError } from '../../../src/connection/actionLifecycle.js'
import { createModalController } from '../../../src/primitives/modal.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { turnThePage } from '../../routing/turnThePage.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { openChangeLogWireSocket } from './changeLogWireSocket.js'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
})

function wireBatch(state = 'archived', canReturn = state === 'archived') {
  return {
    rowKey: 'batch-1',
    slots: {
      batch: {
        month: '2025-08',
        state,
        canReturn,
        entries: 1_234_000,
        databaseBytes: 1536,
        fileBytes: 512,
      },
    },
  }
}

function setup() {
  const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG_ARCHIVE)
  const { context, socket } = client
  const { scopes } = context
  const frames = () =>
    socket.send.mock.calls.map(
      ([text]) => JSON.parse(String(text)) as Record<string, unknown>,
    )
  const batches = createHilosChangeLogBatchesTable(context)
  const confirmation = createHilosChangeLogBatchReturn(context, batches)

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
    scopes,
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
            action: 'hilos_change_log_batch_return',
            ...(reason
              ? { reason }
              : { message: 'Month 2025-08 is returning to the database' }),
          },
        }),
      })
    },
  }
}

describe('createHilosChangeLogBatchReturn', () => {
  it('takes the envelope row into focus and displays the month, records and database weight', () => {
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
      records: '1.2M',
      weight: '1.5 KB',
    })
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.canSubmit.get()).toBe(true)
    h.confirmation.close()
    expect(h.controller.focusedRow.get()).toBeUndefined()
    expect(h.sent.at(-1)).toMatchObject({ type: 'table_row_focus', rowKey: '' })
  })

  it('opens only for an available archive month on the Archive page', () => {
    const h = setup()
    h.confirmation.open('2025-07')
    expect(h.confirmation.openState.get()).toBe(false)
    h.show(wireBatch('transferring'))
    h.confirmation.open('2025-08')
    expect(h.confirmation.openState.get()).toBe(false)
    expect(h.controller.focusedRow.get()).toBeUndefined()
    h.show()
    h.scopes.dropPage()
    h.confirmation.open('2025-08')
    expect(h.confirmation.openState.get()).toBe(false)
  })

  it.each(['deleted', 'returning', 'returned', 'ineligible'])(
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
              row: wireBatch(
                change === 'ineligible' ? 'archived' : change,
                false,
              ),
            },
      )
      expect(h.confirmation.openState.get()).toBe(true)
      expect(h.confirmation.target.get()).toBe(captured)
      expect(h.confirmation.notice.get()).toEqual({
        kind: 'deleted',
        text: 'This month is no longer in the archive.',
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
        action: 'hilos_change_log_batch_return',
        data: { month: '2025-08' },
        requestId: expect.any(String),
      },
    ])
    h.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'batch-1',
      row: wireBatch('returning'),
    })
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.saving.get()).toBe(true)
    h.reply()
    await pending
    expect(h.successes).toEqual(['Month 2025-08 is returning to the database'])
    expect(h.confirmation.openState.get()).toBe(false)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.controller.focusedRow.get()).toBeUndefined()
  })

  it('delivers the server refusal to the runner and lets the reader retry', async () => {
    const h = setup()
    const reason =
      'The archive is being backed up: return month 2025-08 when the backup is done'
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

  it.each(['a new page scope', 'disposal'])(
    'leaves a replacement confirmation alone when the old success follows %s',
    async (change) => {
      const h = setup()
      h.confirmation.open('2025-08')
      const previous = h.confirmation.submit(h.run)
      const previousId = h.requests().at(-1)?.requestId
      if (change === 'disposal') {
        h.confirmation.dispose()
        h.confirmation.start()
      } else {
        h.scopes.openPage(HilosPages.CHANGE_LOG_ARCHIVE)
      }
      expect(h.confirmation.openState.get()).toBe(false)
      expect(h.controller.focusedRow.get()).toBeUndefined()
      h.show()
      h.confirmation.open('2025-08')
      const replacement = h.confirmation.submit(h.run)
      h.reply(previousId)
      await previous
      expect(h.confirmation.openState.get()).toBe(true)
      expect(h.confirmation.saving.get()).toBe(true)
      expect(h.controller.focusedRow.get()?.rowKey).toBe('batch-1')
      h.reply()
      await replacement
      expect(h.confirmation.openState.get()).toBe(false)
    },
  )

  it('closes on a page turn with its request in flight; the late replies touch only the runner', async () => {
    const h = setup()
    const reason = 'Month 2025-08 is not in the archive'
    const modal = createModalController({
      busy: () => h.confirmation.saving.get(),
      onClose: () => h.confirmation.close(),
    })
    const reopen = () => {
      h.confirmation.open('2025-08')
      modal.reset()
    }

    reopen()
    const first = h.confirmation.submit(h.run)
    const firstId = h.requests().at(-1)?.requestId
    turnThePage('session')
    expect(h.confirmation.openState.get()).toBe(false)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.controller.focusedRow.get()).toBeUndefined()
    reopen()
    h.reply(firstId)
    await first
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.controller.focusedRow.get()?.rowKey).toBe('batch-1')

    const second = h.confirmation.submit(h.run)
    const secondId = h.requests().at(-1)?.requestId
    turnThePage('leave')
    expect(h.confirmation.openState.get()).toBe(false)
    reopen()
    h.reply(secondId, reason)
    await second
    expect(h.confirmation.openState.get()).toBe(true)
    expect(h.confirmation.saving.get()).toBe(false)
    expect(h.controller.focusedRow.get()?.rowKey).toBe('batch-1')
    // The refusal reaches the view's runner, which owns its toast.
    expect(h.failures).toMatchObject([{ message: reason }])
    modal.release()
  })
})

it('proves the Change Log return action on the wire', async () => {
  await readWireContract('action/hilos_change_log_batch_return.json').prove({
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
        'Month 2025-08 is returning to the database',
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
          action: 'hilos_change_log_batch_return',
          outcome: 'fail',
          message: 'Month 2025-08 is already returning to the database',
        },
      ])
      expect(h.confirmation.openState.get()).toBe(true)
      expect(h.confirmation.canSubmit.get()).toBe(true)
    },
  })
})
