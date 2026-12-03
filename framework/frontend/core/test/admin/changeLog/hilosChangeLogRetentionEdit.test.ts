import { describe, expect, it, vi } from 'vitest'
import { type HilosChangeLogOverview } from '../../../src/admin/changeLog/hilosChangeLogOverview.js'
import {
  createHilosChangeLogRetentionActions,
  createHilosChangeLogRetentionEdit,
} from '../../../src/admin/changeLog/hilosChangeLogRetentionEdit.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../../src/connection/actionLifecycle.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { createSignal } from '../../../src/state/signal.js'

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
