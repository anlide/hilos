import { describe, expect, it } from 'vitest'
import {
  createHilosSettingDelete,
  createHilosSettingReset,
  type HilosSettingRow,
} from '../../../src/admin/settings/index.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createSignal } from '../../../src/state/signal.js'
import {
  confirmationHarness,
  describeResetWindow,
  focusTable,
} from '../resetWindowHarness.js'

const override: HilosSettingRow = {
  key: 'app.name',
  type: 'string',
  value: 'Custom',
  overrideValue: 'Custom',
  defaultValue: 'Hilos',
  defaultReferenceKey: null,
  valueSource: 'override',
  resetDisabledReason: null,
}
const defaultRow: HilosSettingRow = {
  ...override,
  value: 'Hilos',
  overrideValue: null,
  valueSource: 'default',
}
const orphan: HilosSettingRow = {
  ...override,
  defaultValue: null,
  valueSource: 'orphan',
}

function deleteHarness() {
  const context = confirmationHarness(HilosPages.SETTINGS)
  const live = createSignal<HilosSettingRow | undefined>(orphan)
  const remove = createHilosSettingDelete(context, focusTable(live), {
    sendSettingDelete: context.send,
  })
  remove.start()

  return { ...context, live, remove }
}

describe('setting deletion', () => {
  it('offers deletion only for an orphan and keeps it available when its value is edited', () => {
    const { live, remove } = deleteHarness()
    live.set(override)
    expect(remove.open(orphan.key)).toBe(false)
    live.set(defaultRow)
    expect(remove.open(orphan.key)).toBe(false)
    live.set(orphan)
    expect(remove.open(orphan.key)).toBe(true)
    live.set({ ...orphan, value: 'Edited', overrideValue: 'Edited' })
    expect(remove.target.get()).toBe(orphan)
    expect(remove.canSubmit.get()).toBe(true)
    expect(remove.notice.get()).toBeNull()
  })

  it.each([true, false])(
    'keeps the confirmation through its own deletion echo (success: %s)',
    async (success) => {
      const { live, remove, send, run, replies } = deleteHarness()
      expect(remove.open(orphan.key)).toBe(true)
      const submission = remove.submit(run)
      expect(send).toHaveBeenCalledWith(orphan.key)
      live.set(undefined)
      expect(remove.submitAvailable.get()).toBe(true)
      expect(remove.notice.get()).toBeNull()
      replies[0]!(success)
      await submission
      expect(remove.openState.get()).toBe(!success)
      expect(remove.saving.get()).toBe(false)
      if (success) return

      live.set(orphan)
      expect(remove.notice.get()).toEqual({
        kind: 'deleted',
        text: 'This setting no longer exists.',
      })
      expect(remove.canSubmit.get()).toBe(false)
      await remove.submit(run)
      expect(send).toHaveBeenCalledTimes(1)
      remove.close()
      expect(remove.open(orphan.key)).toBe(true)
      expect(remove.canSubmit.get()).toBe(true)
    },
  )

  it.each([true, false])(
    'leaves a replacement opening alone after navigation (success: %s)',
    async (success) => {
      const { scopes, live, remove, run, replies } = deleteHarness()
      expect(remove.open(orphan.key)).toBe(true)
      const submission = remove.submit(run)
      scopes.openPage(HilosPages.SETTINGS)
      expect(remove.openState.get()).toBe(false)

      const other = { ...orphan, key: 'old.name' }
      live.set(other)
      expect(remove.open(other.key)).toBe(true)
      replies[0]!(success)
      await submission
      expect(remove.target.get()).toBe(other)
      expect(remove.canSubmit.get()).toBe(true)
      expect(remove.notice.get()).toBeNull()
    },
  )
})

describeResetWindow('setting reset', {
  page: HilosPages.SETTINGS,
  key: override.key,
  initial: override,
  edited: { ...override, value: 'Edited', overrideValue: 'Edited' },
  fallback: defaultRow,
  copy: 'Already reset elsewhere.',
  args: [override.key],
  create: (context, live) =>
    createHilosSettingReset(context, focusTable(live), {
      sendSettingReset: context.send,
    }),
})

it('does not offer a reset for an orphan with a custom value', () => {
  const context = confirmationHarness(HilosPages.SETTINGS)
  const reset = createHilosSettingReset(
    context,
    focusTable(createSignal(orphan)),
    {
      sendSettingReset: context.send,
    },
  )
  reset.start()
  expect(reset.open(orphan.key)).toBe(false)
})
