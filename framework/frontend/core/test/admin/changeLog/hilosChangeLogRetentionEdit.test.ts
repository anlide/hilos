import { describe, expect, it, vi } from 'vitest'
import { type HilosChangeLogOverview } from '../../../src/admin/changeLog/hilosChangeLogOverview.js'
import {
  CHANGE_LOG_RETENTION_SET_ACTION,
  createHilosChangeLogRetentionActions,
  createHilosChangeLogRetentionEdit,
} from '../../../src/admin/changeLog/hilosChangeLogRetentionEdit.js'
import {
  ActionError,
  type ActionHandle,
  type ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { createSignal } from '../../../src/state/signal.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { openChangeLogWireSocket } from './changeLogWireSocket.js'

const OVERVIEW: HilosChangeLogOverview = {
  journalEntries: 12,
  journalBytes: 2048,
  oldestAt: '2026-09-01T10:00:00.000Z',
  journaledTables: ['bot'],
  liveTables: 3,
  retentionMonths: 6,
}

function harness(initial: HilosChangeLogOverview | null = OVERVIEW) {
  const overview = createSignal<HilosChangeLogOverview | null>(initial)
  const handle = {} as ActionHandle
  const dispatch = vi.fn(() => handle)
  const actions = createHilosChangeLogRetentionActions({
    actions: { dispatch } as unknown as ActionLifecycle,
  })
  const edit = createHilosChangeLogRetentionEdit(overview, actions)
  edit.start()

  return { edit, overview, dispatch, handle }
}

describe('Change Log retention window', () => {
  it('opens on the term in force with nothing to save', () => {
    const { edit } = harness()
    expect(edit.open()).toBe(true)
    expect(edit.form.get()).toEqual({ retentionMonths: 6 })
    expect(edit.state.get().dirty).toBe(false)
    expect(edit.canSave.get()).toBe(false)
    edit.dispose()
  })

  it('does not open before the Overview carries the term', () => {
    const { edit, overview } = harness(null)
    expect(edit.open()).toBe(false)
    overview.set({ ...OVERVIEW, retentionMonths: undefined })
    expect(edit.open()).toBe(false)
    edit.dispose()
  })

  it('closes an unchanged term without a write', async () => {
    const { edit, dispatch } = harness()
    edit.open()
    const run = vi.fn()
    await edit.save(run)
    expect(dispatch).not.toHaveBeenCalled()
    expect(run).not.toHaveBeenCalled()
    expect(edit.opened.get()).toBe(false)
    edit.dispose()
  })

  it('sends the chosen term and closes only on the tracked success', async () => {
    const { edit, dispatch, handle } = harness()
    edit.open()
    edit.patchForm({ retentionMonths: 0 })
    let answer!: (saved: boolean) => void
    const run = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          answer = resolve
        }),
    )
    const saving = edit.save(run)

    expect(dispatch).toHaveBeenCalledExactlyOnceWith(
      'hilos_change_log_retention_set',
      { retentionMonths: 0 },
    )
    expect(run).toHaveBeenCalledWith(handle)
    expect(edit.saving.get()).toBe(true)
    expect(edit.canSave.get()).toBe(false)
    answer(true)
    await saving
    expect(edit.opened.get()).toBe(false)
    edit.dispose()
  })

  it('keeps a refused term open and available to retry', async () => {
    const { edit } = harness()
    edit.open()
    edit.patchForm({ retentionMonths: 24 })
    await edit.save(() => Promise.resolve(false))
    expect(edit.opened.get()).toBe(true)
    expect(edit.form.get().retentionMonths).toBe(24)
    expect(edit.canSave.get()).toBe(true)
    edit.dispose()
  })

  it('names a term changed elsewhere and blocks the save until resolved', () => {
    const { edit, overview } = harness()
    edit.open()
    edit.patchForm({ retentionMonths: 3 })
    overview.set({ ...OVERVIEW, retentionMonths: 12 })
    expect(edit.state.get().conflict).toBe(true)
    expect(edit.noticeText.get()).toBe('Changed elsewhere to "1 year".')
    expect(edit.canSave.get()).toBe(false)
    edit.takeTheirs()
    expect(edit.form.get().retentionMonths).toBe(12)
    edit.dispose()
  })

  it('opens a hidden term with nothing to send', async () => {
    const { edit, dispatch } = harness({
      ...OVERVIEW,
      retentionMonths: HIDDEN_VALUE,
    })
    expect(edit.open()).toBe(true)
    expect(edit.form.get().retentionMonths).toBe(HIDDEN_VALUE)
    expect(edit.saveAvailable.get()).toBe(false)
    await edit.save(vi.fn())
    expect(dispatch).not.toHaveBeenCalled()
    edit.dispose()
  })
})

it('proves the Change Log retention action on the wire', async () => {
  function unsupported(client: ReturnType<typeof openChangeLogWireSocket>) {
    // The edit offers only supported terms. The server also judges requests from other clients.
    return client.context.actions.dispatch(CHANGE_LOG_RETENTION_SET_ACTION, {
      retentionMonths: 7,
    })
  }

  await readWireContract('action/hilos_change_log_retention_set.json').prove({
    request: async (wire) => {
      const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG)
      const actions = createHilosChangeLogRetentionActions(client.context)
      const { done } = actions.sendRetentionSet(12)
      const closed = expect(done).rejects.toBeInstanceOf(ActionError)
      try {
        wire.expectSent(client.lastRequest())
      } finally {
        client.close()
        await closed
      }
    },
    saved: async (wire) => {
      const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG)
      const overview = createSignal<HilosChangeLogOverview | null>(OVERVIEW)
      const edit = createHilosChangeLogRetentionEdit(
        overview,
        createHilosChangeLogRetentionActions(client.context),
      )
      edit.start()
      const accepted = vi.fn()
      try {
        expect(edit.open()).toBe(true)
        edit.patchForm({ retentionMonths: 12 })
        const pending = edit.save(async (handle) => {
          accepted(await handle.done)
          return true
        })
        void pending.catch(() => {})
        client.receive(wire, 'success')
        await pending
        expect(accepted).toHaveBeenCalledExactlyOnceWith({
          message: 'Rule saved — the transfer runs tonight.',
          reply: undefined,
        })
        expect(edit.opened.get()).toBe(false)
      } finally {
        edit.dispose()
        client.close()
      }
    },
    'unsupported-request': async (wire) => {
      const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG)
      const { done } = unsupported(client)
      const closed = expect(done).rejects.toBeInstanceOf(ActionError)
      try {
        wire.expectSent(client.lastRequest())
      } finally {
        client.close()
        await closed
      }
    },
    refused: async (wire) => {
      const client = openChangeLogWireSocket(HilosPages.CHANGE_LOG)
      const { done } = unsupported(client)
      void done.catch(() => {})
      try {
        client.receive(wire, 'fail')
        await expect(done).rejects.toBeInstanceOf(ActionError)
        await expect(done).rejects.toMatchObject({
          action: CHANGE_LOG_RETENTION_SET_ACTION,
          outcome: 'fail',
          message: 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months',
        })
      } finally {
        client.close()
      }
    },
  })
})
