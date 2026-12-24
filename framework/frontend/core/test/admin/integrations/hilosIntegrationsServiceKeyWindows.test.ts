import {
  createHilosIntegrationsServiceKeysTable,
  createHilosIntegrationsServiceKeyWindows,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_LABEL_FIELD,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  HilosPages,
  hilosToasts,
  SIGNAL_TYPE_PAGE_RESUBSCRIBE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PROTECTED_MODE,
  subscribeSignal,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'

import {
  envPreview,
  otherKey,
  providerKey,
  resetAction,
  resetInfoAction,
  serviceKeysBackend,
  serviceKeysPage,
  setAction,
} from '../../../../test-support/integrationsServiceKeysFixtures.js'
import { applyingTableWindow } from '../../../src/table/tableWindowApplication.js'
import { turnThePage } from '../../routing/turnThePage.js'

const envKey = { ...providerKey, source: 'env' } satisfies HilosServiceKeyRow
const releases: (() => void)[] = []
afterEach(() => {
  for (const release of releases.splice(0).reverse()) release()
  hilosToasts.clear()
})

function harness(
  rows: readonly HilosServiceKeyRow[] = [providerKey],
  viewer = false,
) {
  const backend = serviceKeysBackend(viewer)
  releases.push(backend.dispose)
  backend.answer(rows)
  return mountTable(backend)
}

function prepareTable(backend: ReturnType<typeof serviceKeysBackend>) {
  const table = createHilosIntegrationsServiceKeysTable(backend.context)
  const windows = createHilosIntegrationsServiceKeyWindows(
    backend.context,
    table,
  )
  releases.push(table.dispose, windows.dispose)
  return { backend, table, windows, controller: table.controller }
}

function mountTable(backend: ReturnType<typeof serviceKeysBackend>) {
  const view = prepareTable(backend)
  view.table.start()
  return view
}

type ServiceKeysController = ReturnType<typeof prepareTable>['controller']

/**
 * Act once while the window holding this key is being applied: its rows are published,
 * its revision is not. The measuring view hears of the rows there, outside the table's
 * own notification, from which every table input is refused.
 *
 * @param controller The table whose window is watched.
 * @param key The row that names the awaited window.
 * @param act What happens in between.
 */
function whileApplying(
  controller: ServiceKeysController,
  key: HilosServiceKeyRow,
  act: () => void,
) {
  const geometry = controller.geometry.register(() => ({ records: [] }))
  let acted = false
  releases.push(
    subscribeSignal(geometry.revision, () => {
      if (
        acted ||
        !controller[applyingTableWindow].get() ||
        !controller.rows.get().some(({ rowKey }) => rowKey === key.code)
      )
        return
      acted = true
      act()
    }),
  )
}

describe('Service key windows', () => {
  it.each(['none', 'env'] as const)(
    'keeps the %s editor draft while its window is unconfirmed or the key has left',
    async (source) => {
      const row = { ...providerKey, source }
      const { backend, controller, windows } = harness([row])
      windows.openEditor(row.code)
      const verb = source === 'none' ? 'Set' : 'Replace'
      expect(windows.editTitle.get()).toBe(`${verb} · Google client secret`)
      const value = ' sample value '
      windows.updateDraft(value)
      expect(windows.canSubmitEdit.get()).toBe(true)

      controller.setSearch('Google')
      expect(windows.editLabel.get()).toBe('Deleted')
      expect(windows.canSubmitEdit.get()).toBe(false)
      await windows.submitEdit()
      expect(backend.actionsSent()).toEqual([])
      backend.answerWindow([row])
      expect(windows.canSubmitEdit.get()).toBe(true)

      backend.update(row, true)
      expect(windows.editLabel.get()).toBe('Deleted')
      expect(windows.draft.get()).toBe(value)
      await windows.submitEdit()
      expect(backend.actionsSent()).toEqual([])
    },
  )

  it('keeps an edit draft on refusal and acknowledges only the current opening', async () => {
    const { backend, windows } = harness()
    windows.openEditor(providerKey.code)
    windows.updateDraft('one sample value')
    const rejected = windows.submitEdit()
    await windows.submitEdit()
    expect(backend.actionsSent()).toMatchObject([
      {
        action: setAction,
        data: { code: providerKey.code, value: 'one sample value' },
      },
    ])
    backend.reply('The service owner did not accept the value.')
    await rejected
    expect(windows.editError.get()).toBe(
      'The service owner did not accept the value.',
    )
    expect(windows.draft.get()).toBe('one sample value')
    expect(windows.busy.get()).toBe(false)

    const old = windows.submitEdit()
    const oldRequest = backend.actionsSent().at(-1)
    windows.openReset(providerKey.code)
    expect(windows.resetting.get()).toBeNull()
    expect(windows.draft.get()).toBe('one sample value')
    windows.dispose()
    const { windows: replacement } = mountTable(backend)
    replacement.openEditor(providerKey.code)
    expect(replacement.draft.get()).toBe('')
    expect(replacement.editError.get()).toBeNull()
    backend.reply({}, oldRequest)
    await old
    expect(replacement.editing.get()?.code).toBe(providerKey.code)
    expect(hilosToasts.toasts.get()).toEqual([])

    replacement.updateDraft('another sample value')
    const current = replacement.submitEdit()
    backend.reply({})
    await current
    expect(replacement.editing.get()).toBeNull()
    expect(replacement.draft.get()).toBe('')
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message: 'Google client secret replaced.', repeats: 1 },
    ])
  })

  it('toasts the refusal of a closed opening and leaves the reopened window clean', async () => {
    const { backend, windows } = harness()
    windows.openEditor(providerKey.code)
    windows.updateDraft('one sample value')
    const old = windows.submitEdit()
    const oldRequest = backend.actionsSent().at(-1)
    windows.dispose()
    const { windows: replacement } = mountTable(backend)
    replacement.openEditor(providerKey.code)

    backend.reply('The service owner did not accept the value.', oldRequest)
    await old

    expect(replacement.editing.get()?.code).toBe(providerKey.code)
    expect(replacement.editError.get()).toBeNull()
    expect(replacement.busy.get()).toBe(false)
    expect(
      hilosToasts.toasts.get().map(({ message, severity, repeats }) => ({
        message,
        severity,
        repeats,
      })),
    ).toEqual([
      {
        message: 'The service owner did not accept the value.',
        severity: 'error',
        repeats: 1,
      },
    ])
  })

  it('toasts the refusal of a write whose windows the page released', async () => {
    const { backend, windows } = harness()
    windows.openEditor(providerKey.code)
    windows.updateDraft('one sample value')
    const old = windows.submitEdit()
    windows.dispose()

    backend.reply('The service owner did not accept the value.')
    await old

    expect(windows.editing.get()).toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      {
        message: 'The service owner did not accept the value.',
        severity: 'error',
        repeats: 1,
      },
    ])
  })

  it('lets a viewer read a reason but does not open either write dialog', async () => {
    const row = { ...providerKey, source: 'env' } as const
    const { backend, windows } = harness([row], true)
    windows.openEditor(row.code)
    windows.openReset(row.code)
    expect(windows.editing.get()).toBeNull()
    expect(windows.resetting.get()).toBeNull()
    expect(backend.actionsSent()).toEqual([])

    windows.openExplanation(row.code)
    expect(windows.resetTitle.get()).toBe(
      'Why reset is unavailable · Google client secret',
    )
    const reason = {
      source: 'env',
      reason: 'Remove the value from the environment.',
    }
    backend.reply({ reply: reason })
    await Promise.resolve()
    expect(windows.resetInfo.get()).toEqual(reason)
    expect(windows.showResetConfirmation.get()).toBe(false)
    await windows.submitReset()
    expect(backend.actionsSent()).toMatchObject([
      { action: resetInfoAction, data: { code: row.code } },
    ])
  })

  it('reads the focused source, ignoring a stale explanation intent and then keeping an opened explanation read-only', async () => {
    const row = { ...providerKey, source: 'env' } as const
    const { backend, windows } = harness([providerKey])
    windows.openExplanation(row.code)
    expect(windows.resetting.get()).toBeNull()
    expect(backend.actionsSent()).toEqual([])

    backend.update(row)
    windows.openExplanation(row.code)
    const previous = backend.actionsSent().at(-1)
    backend.update(providerKey)
    await Promise.resolve()
    expect(backend.actionsSent()).toHaveLength(2)
    backend.reply({ reply: envPreview })
    backend.reply(
      { reply: { source: 'env', reason: 'An outdated reason.' } },
      previous,
    )
    await Promise.resolve()
    expect(windows.resetSource.get()).toBe('here')
    expect(windows.resetInfo.get()).toEqual(envPreview)
    expect(windows.resetPreview.get()).toBeNull()
    expect(windows.showResetConfirmation.get()).toBe(false)
    expect(windows.canConfirmReset.get()).toBe(false)
  })

  it('uses the reset read fallback for invalid replies and retains a domain refusal', async () => {
    const { backend, windows } = harness()
    windows.openReset(providerKey.code)
    expect(windows.readingReset.get()).toBe(true)
    expect(windows.resetTitle.get()).toBe(
      'Reset to default · Google client secret',
    )
    const refusal = 'The service owner could not read this key.'
    backend.reply(refusal)
    await Promise.resolve()
    expect(windows.resetError.get()).toBe(refusal)

    windows.openReset(providerKey.code)
    backend.reply({ reply: { source: 'here', afterSource: 'env' } })
    await Promise.resolve()
    expect(windows.resetError.get()).toBe(
      'Could not read reset details. Please try again.',
    )
    expect(windows.readingReset.get()).toBe(false)
    expect(windows.canConfirmReset.get()).toBe(false)
  })

  it('accepts a reset forecast only for its opening and refreshes it after a refusal', async () => {
    const { backend, windows } = harness([providerKey, otherKey])
    windows.openReset(providerKey.code)
    const canceled = backend.actionsSent().at(-1)
    windows.close()
    windows.openReset(otherKey.code)
    const other = backend.actionsSent().at(-1)
    windows.openReset(providerKey.code)
    const warning = 'Remove sign-in from the sign-in page.'
    const fresh = { ...envPreview, afterSource: 'none', warning }
    backend.reply({ reply: fresh }, canceled)
    backend.reply({ reply: fresh }, other)
    await Promise.resolve()
    expect(windows.resetPreview.get()).toBeNull()
    expect(windows.readingReset.get()).toBe(true)

    backend.reply({ reply: fresh })
    await Promise.resolve()
    expect(windows.resetPreview.get()).toEqual(fresh)
    const rejected = windows.submitReset()
    const activeWrite = backend.actionsSent().at(-1)
    expect(activeWrite).toMatchObject({
      action: resetAction,
      data: {
        code: providerKey.code,
        expectedAfterSource: 'none',
        warningShown: true,
      },
    })
    backend.answerWindow([providerKey], null)
    expect(windows.canConfirmReset.get()).toBe(true)
    expect(windows.resetPreview.get()).toEqual(fresh)
    await windows.submitReset()
    expect(backend.actionsSent().at(-1)).toBe(activeWrite)

    backend.reply('The forecast changed.')
    await rejected
    expect(windows.resetError.get()).toBe('The forecast changed.')
    expect(windows.canConfirmReset.get()).toBe(false)
    expect(windows.readingReset.get()).toBe(true)
    expect(backend.actionsSent().at(-1)?.action).toBe(resetInfoAction)

    backend.reply({ reply: envPreview })
    await Promise.resolve()
    expect(windows.resetPreview.get()).toEqual(envPreview)
    expect(windows.canConfirmReset.get()).toBe(true)
  })

  it('holds the confirmation through its own reset echo and judges the live row after refusal', async () => {
    const explanationKey = { ...otherKey, source: 'env' } as const
    const { backend, windows } = harness([providerKey, explanationKey])
    windows.openReset(providerKey.code)
    backend.reply({ reply: envPreview })
    await Promise.resolve()

    const pending = windows.submitReset()
    backend.update(envKey)
    const focus = backend.focusRequests()
    windows.close()
    windows.openEditor(providerKey.code)
    windows.openReset(explanationKey.code)
    windows.openExplanation(explanationKey.code)
    expect(backend.focusRequests()).toEqual(focus)
    expect(windows.editing.get()).toBeNull()
    expect(windows.resetting.get()).toEqual(providerKey)
    expect(windows.resetSource.get()).toBe('here')
    expect(windows.resetInfo.get()).toEqual(envPreview)
    expect(windows.resetPreview.get()).toEqual(envPreview)
    expect(windows.resetUnavailable.get()).toBeNull()
    expect(windows.canConfirmReset.get()).toBe(true)
    expect(windows.readingReset.get()).toBe(false)

    const refusal = 'The default changed. Review the reset again.'
    backend.reply(refusal)
    await pending
    expect(windows.busy.get()).toBe(false)
    expect(windows.resetting.get()).toEqual(envKey)
    expect(windows.resetPreview.get()).toBeNull()
    expect(windows.resetError.get()).toBe(refusal)
    expect(windows.resetUnavailable.get()).toBe('Already reset elsewhere.')
    expect(windows.canConfirmReset.get()).toBe(false)
    expect(backend.actionsSent().map(({ action }) => action)).toEqual([
      resetInfoAction,
      resetAction,
    ])
  })

  it.each([
    ['source changed', 'Already reset elsewhere.'],
    ['row removed', 'This key is no longer available.'],
    ['no longer settable', 'This key is no longer available.'],
  ] as const)(
    'keeps the first reset notice after %s until reopening',
    async (change, notice) => {
      const { backend, windows } = harness()
      windows.openReset(providerKey.code)
      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.canConfirmReset.get()).toBe(true)

      if (change === 'source changed') backend.update(envKey)
      else if (change === 'no longer settable')
        backend.update({ ...providerKey, settable: false })
      else backend.remove(providerKey.code)
      expect(windows.resetUnavailable.get()).toBe(notice)

      backend.update(envKey)
      backend.answerWindow([providerKey], null)
      expect(windows.resetUnavailable.get()).toBe(notice)
      expect(windows.canConfirmReset.get()).toBe(false)
      await windows.submitReset()
      expect(backend.actionsSent()).toHaveLength(1)

      windows.close()
      expect(windows.resetUnavailable.get()).toBeNull()
      windows.openReset(providerKey.code)
      expect(windows.resetUnavailable.get()).toBeNull()
      expect(backend.actionsSent()).toHaveLength(2)
      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.canConfirmReset.get()).toBe(true)
    },
  )

  it.each(['success', 'refusal'] as const)(
    'closes an in-flight reset on a page turn and isolates its late %s',
    async (outcome) => {
      const { backend, windows } = harness([providerKey, otherKey])
      windows.openReset(providerKey.code)
      backend.reply({ reply: envPreview })
      await Promise.resolve()
      const old = windows.submitReset()
      const oldRequest = backend.actionsSent().at(-1)

      turnThePage()
      expect(windows.resetting.get()).toBeNull()
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.busy.get()).toBe(false)
      expect(backend.focusRequests().at(-1)?.rowKey).toBe('')

      windows.openReset(otherKey.code)
      const otherPreview = { ...envPreview, afterSource: 'none' } as const
      backend.reply({ reply: otherPreview })
      await Promise.resolve()
      const current = windows.submitReset()
      const refusal = 'The default changed. Review the reset again.'
      backend.reply(
        outcome === 'success' ? { message: 'Old reset.' } : refusal,
        oldRequest,
      )
      await old

      expect(windows.resetting.get()).toEqual(otherKey)
      expect(windows.resetPreview.get()).toEqual(otherPreview)
      expect(windows.busy.get()).toBe(true)
      expect(windows.resetError.get()).toBeNull()
      expect(hilosToasts.toasts.get().map(({ message }) => message)).toEqual(
        outcome === 'refusal' ? [refusal] : [],
      )
      expect(backend.actionsSent()).toHaveLength(4)
      backend.reply({ message: 'Service key reset.' })
      await current
      expect(windows.resetting.get()).toBeNull()
      expect(hilosToasts.toasts.get().at(-1)?.message).toBe(
        'Service key reset.',
      )
    },
  )

  it.each(['handoff', 'refusal', 'freeze'] as const)(
    'invalidates an in-flight forecast on %s and rereads only after the applicable window',
    async (outcome) => {
      const { backend, controller, windows } = harness()
      windows.openReset(providerKey.code)
      const read = backend.actionsSent().at(-1)
      if (outcome === 'freeze') backend.freezeWindow()
      else {
        controller.setSearch('Google')
        const previous = backend.lastViewport()
        if (outcome === 'refusal') backend.refuseWindow()
        else {
          controller.setSearch('Google sign-in')
          backend.answerWindow([providerKey], previous)
          backend.answerWindow([providerKey], null)
        }
      }
      backend.reply({ reply: envPreview }, read)
      await Promise.resolve()
      expect(windows.resetting.get()?.code).toBe(providerKey.code)
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.resetUnavailable.get()).toBeNull()
      expect(windows.canConfirmReset.get()).toBe(false)
      expect(backend.actionsSent()).toHaveLength(1)

      backend.answerWindow(
        [providerKey],
        outcome === 'handoff' ? backend.lastViewport() : null,
      )
      expect(backend.actionsSent()).toHaveLength(2)
      expect(windows.canConfirmReset.get()).toBe(false)
      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.canConfirmReset.get()).toBe(true)
    },
  )

  it.each(['separate frames', 'signal batch'] as const)(
    'renews the forecast when the page owner changes with %s',
    async (delivery) => {
      const { backend, windows } = harness()
      const warned = {
        ...envPreview,
        afterSource: 'none',
        warning: 'Signing in with Google will become unavailable.',
      }
      windows.openReset(providerKey.code)
      backend.reply({ reply: warned })
      await Promise.resolve()
      expect(windows.resetPreview.get()).toEqual(warned)
      expect(windows.canConfirmReset.get()).toBe(true)

      backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: serviceKeysPage,
        params: {},
      })
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.canConfirmReset.get()).toBe(false)
      expect(backend.actionsSent()).toHaveLength(1)
      const interim = {
        page: serviceKeysPage,
        payload: { data: { pageLabel: 'Service keys' } },
      }
      if (delivery === 'separate frames') {
        backend.receive(SIGNAL_TYPE_PAGE_RESPONSE, interim)
        backend.answerWindow([providerKey], null)
      } else {
        backend.receiveBatch([
          { type: SIGNAL_TYPE_PAGE_RESPONSE, data: interim },
          backend.windowFrame([providerKey], null),
        ])
      }
      expect(backend.actionsSent()).toHaveLength(1)

      backend.refuseWindow()
      backend.freezeWindow()
      backend.update({ ...providerKey, source: 'env' })
      await Promise.resolve()
      expect(windows.resetSource.get()).toBe('here')
      expect(backend.actionsSent()).toHaveLength(1)
      backend.answer([providerKey])
      expect(windows.resetting.get()?.code).toBe(providerKey.code)
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.canConfirmReset.get()).toBe(false)
      expect(backend.actionsSent()).toHaveLength(2)
      const previous = backend.actionsSent().at(-1)

      backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: serviceKeysPage,
        params: {},
      })
      if (delivery === 'separate frames') {
        backend.answerWindow([providerKey], null)
        backend.answer([providerKey])
      } else {
        backend.receiveBatch([
          backend.windowFrame([providerKey], null),
          backend.answerFrame([providerKey]),
        ])
      }
      expect(backend.actionsSent()).toHaveLength(3)
      backend.reply({ reply: warned }, previous)
      await Promise.resolve()
      expect(windows.readingReset.get()).toBe(true)
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.canConfirmReset.get()).toBe(false)
      await windows.submitReset()
      expect(backend.actionsSent()).toHaveLength(3)

      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.resetPreview.get()).toEqual(envPreview)
      expect(windows.canConfirmReset.get()).toBe(true)
    },
  )

  it('accepts a recovered window in the same batch as the current subscription refusal', async () => {
    const { backend, windows } = harness()
    windows.openReset(providerKey.code)
    backend.reply({ reply: envPreview })
    await Promise.resolve()
    backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
      page: serviceKeysPage,
      params: {},
    })

    backend.receiveBatch([
      backend.refusalFrame(),
      backend.windowFrame([providerKey], null),
    ])
    expect(backend.actionsSent()).toHaveLength(2)
    expect(windows.canConfirmReset.get()).toBe(false)
    backend.reply({ reply: envPreview })
    await Promise.resolve()
    expect(windows.canConfirmReset.get()).toBe(true)
  })

  it.each(['batch', 'separate frames'] as const)(
    'replays the latest recovery that arrives before mount in %s',
    async (delivery) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      const recoveries = [
        backend.windowFrame([otherKey], null),
        backend.windowFrame([providerKey], null),
      ]
      if (delivery === 'batch') {
        backend.receiveBatch([backend.refusalFrame(), ...recoveries])
      } else {
        backend.refuseSubscription()
        for (const frame of recoveries) backend.receive(frame.type, frame.data)
      }
      backend.update({ ...providerKey, source: 'env' })

      const { controller, windows } = mountTable(backend)
      expect(controller.frame.refusal.get()).toBeNull()
      expect(controller.rows.get().map(({ row }) => row)).toEqual([providerKey])
      windows.openReset(providerKey.code)
      await Promise.resolve()
      expect(backend.actionsSent()).toHaveLength(1)
      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.canConfirmReset.get()).toBe(true)

      const replacement = mountTable(backend)
      expect(replacement.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
      ])
      expect(replacement.controller.appliedWindowRevision.get()).toBe(1)
    },
  )

  it('applies one recovery when the table mounts during its delivery', () => {
    const backend = serviceKeysBackend()
    const table = createHilosIntegrationsServiceKeysTable(backend.context)
    const stop = backend.context.connection.on('tableWindow', table.start)
    releases.push(backend.dispose, table.dispose, stop)

    backend.refuseSubscription()
    backend.answerWindow([providerKey], null)

    expect(table.controller.frame.refusal.get()).toBeNull()
    expect(table.controller.rows.get()[0]?.row).toEqual(providerKey)
    expect(table.controller.appliedWindowRevision.get()).toBe(1)
  })

  it.each(['window', 'refusal'] as const)(
    'applies a full %s once when start runs inside its delivery',
    (section) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      const view = prepareTable(backend)
      const ingestRefusal = vi.spyOn(view.controller, 'ingestRefusal')
      const stop = backend.context.connection.on('projectSignal', (signal) => {
        if (signal.type !== SIGNAL_TYPE_PAGE_RESPONSE) return
        view.table.start()
        view.windows.openReset(providerKey.code)
      })
      releases.push(stop)

      if (section === 'refusal') {
        backend.refuseSubscription()
        expect(ingestRefusal).toHaveBeenCalledTimes(1)
        expect(view.controller.frame.refusal.get()).toBe('internal_error')
        backend.answerWindow([providerKey], null)
        view.windows.openReset(providerKey.code)
      } else {
        backend.answer([providerKey])
      }

      expect(view.controller.appliedWindowRevision.get()).toBe(1)
      expect(backend.actionsSent()).toHaveLength(1)
    },
  )

  it.each(['full window', 'cold recovery', 'live recovery'] as const)(
    'replays the frozen %s with its first since and no Reset read',
    (snapshot) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      if (snapshot === 'full window') {
        backend.answer([providerKey])
      } else {
        backend.refuseSubscription()
        if (snapshot === 'live recovery') mountTable(backend)
        backend.answerWindow([providerKey], null)
      }
      backend.freezeWindow(10)
      backend.freezeWindow(20)

      const view = prepareTable(backend)
      const opened = vi.fn(() => {
        view.windows.openReset(providerKey.code)
        expect(view.windows.resetting.get()).toEqual(providerKey)
        expect(backend.actionsSent()).toHaveLength(0)
      })
      whileApplying(view.controller, providerKey, opened)
      view.table.start()
      expect(opened).toHaveBeenCalledTimes(1)

      expect(view.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
      ])
      expect(view.controller.frozenSince.get()).toBe(10)
      expect(view.controller.frame.refusal.get()).toBeNull()
      view.windows.openReset(providerKey.code)
      expect(view.windows.canConfirmReset.get()).toBe(false)
      expect(backend.actionsSent()).toHaveLength(0)
    },
  )

  it.each(['full window', 'cold recovery', 'live recovery'] as const)(
    'replaces a frozen %s with the last whole recovery',
    (snapshot) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      if (snapshot === 'full window') backend.answer([otherKey])
      else backend.refuseSubscription()
      if (snapshot === 'live recovery') mountTable(backend)
      if (snapshot !== 'full window') backend.answerWindow([otherKey], null)
      backend.freezeWindow()
      backend.answerWindow([providerKey], null)

      const { controller, windows } = mountTable(backend)
      expect(controller.rows.get().map(({ row }) => row)).toEqual([providerKey])
      expect(controller.frozenSince.get()).toBeNull()
      expect(controller.frame.refusal.get()).toBeNull()
      expect(controller.appliedWindowRevision.get()).toBe(1)
      windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toHaveLength(1)
    },
  )

  it('lets a replacement during the first recovery replay apply the same window once', () => {
    const backend = serviceKeysBackend()
    releases.push(backend.dispose)
    backend.refuseSubscription()
    const first = prepareTable(backend)
    const next = prepareTable(backend)
    releases.push(
      backend.context.connection.on('tableWindow', first.table.start),
    )
    whileApplying(first.controller, providerKey, next.table.start)

    backend.answerWindow([providerKey], null)

    expect(first.controller.appliedWindowRevision.get()).toBe(0)
    expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
      providerKey,
    ])
    expect(next.controller.appliedWindowRevision.get()).toBe(1)
    next.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
  })

  it('retains the accepted refusal only for replacement controls that match', () => {
    const { backend, controller } = harness()
    backend.answerWindow([otherKey], null)
    controller.setSearch('Google')
    const older = backend.lastViewport()
    controller.setSearch('GitHub')
    backend.refuseWindow(older)
    expect(controller.frame.refusal.get()).toBeNull()
    backend.refuseWindow(backend.lastViewport(), 'table_not_served')

    const next = prepareTable(backend)
    next.controller.initializeFilter({ search: 'GitHub' })
    next.table.start()
    expect(next.controller.frame.refusal.get()).toBe('table_not_served')
    expect(next.controller.rows.get()).toEqual([])
    expect(next.controller.appliedWindowRevision.get()).toBe(0)
    expect(next.controller.hasPendingWindowRequest).toBe(false)

    const asks = backend.viewports().length
    const different = mountTable(backend)
    expect(different.controller.frame.refusal.get()).toBeNull()
    expect(different.controller.rows.get()).toEqual([])
    expect(different.controller.appliedWindowRevision.get()).toBe(0)
    expect(backend.viewports()).toHaveLength(asks + 1)
    expect(backend.lastViewport()?.filter).toBeUndefined()
    backend.answerWindow([providerKey])
    different.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
  })

  it('replays the latest matching snapshot without replaying its request', () => {
    const { backend, controller } = harness()
    const fromEnvironment = { ...providerKey, source: 'env' } as const
    controller.setSearch('Google')
    controller.setSearch('')
    const accepted = backend.lastViewport()
    backend.answerWindow([fromEnvironment], accepted)
    expect(controller.lastAppliedWindowRequestId.get()).toBe(
      accepted?.requestId,
    )

    const next = mountTable(backend)
    expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
      fromEnvironment,
    ])
    expect(next.controller.appliedWindowRevision.get()).toBe(1)
    expect(next.controller.lastAppliedWindowRequestId.get()).toBeNull()
    next.windows.openReset(providerKey.code)
    expect(next.windows.resetting.get()?.source).toBe('env')
    expect(next.windows.showResetConfirmation.get()).toBe(false)

    next.controller.refresh()
    const pending = backend.lastViewport()
    expect(pending?.requestId).not.toBe(accepted?.requestId)
    backend.answerWindow([fromEnvironment], accepted)
    expect(next.controller.hasPendingWindowRequest).toBe(true)
    expect(next.controller.lastAppliedWindowRequestId.get()).toBeNull()
    backend.answerWindow([fromEnvironment], pending)
    expect(next.controller.lastAppliedWindowRequestId.get()).toBe(
      pending?.requestId,
    )
  })

  it.each([
    ['before', 'sort'],
    ['after', 'sort'],
    ['before', 'anchor'],
    ['after', 'anchor'],
  ] as const)(
    'corrects a replacement mounted %s a full answer for a different %s',
    (mount, changed) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      const first = mountTable(backend)
      const opening = backend.answerFrame([otherKey])
      const tableKey = INTEGRATIONS_SERVICE_KEYS_TABLE
      const section = opening.data.payload.windows[tableKey]
      const boundary = { [SERVICE_KEY_LABEL_FIELD]: otherKey.label }
      const answer = (
        frame: typeof opening,
        window: Omit<typeof section, 'lastAnchor'> & {
          lastAnchor: typeof boundary | null
          rowsBefore: number
        },
      ) =>
        backend.receive(frame.type, {
          ...frame.data,
          payload: { ...frame.data.payload, windows: { [tableKey]: window } },
        })
      answer(opening, {
        ...section,
        lastAnchor: boundary,
        totalCount: section.limit + 1,
        rowsBefore: 0,
        hasRowsAfter: true,
      })
      const openingSort = first.controller.descriptor()?.sort
      if (changed === 'sort') first.controller.setSort(SERVICE_KEY_LABEL_FIELD)
      else first.controller.nextPage()
      const reported = first.controller.descriptor()
      expect(reported).toMatchObject(
        changed === 'sort'
          ? { sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'desc' }] }
          : { anchor: boundary, anchorDirection: 'after' },
      )

      backend.context.connection.close()
      backend.connect()
      expect(backend.subscriptions().at(-1)?.tableWindows).toEqual({
        [tableKey]: {
          filter: reported?.filter,
          sort: reported?.sort,
          limit: reported?.limit,
          facets: reported?.facets,
          rendered: reported?.rendered,
          anchor: changed === 'anchor' ? boundary : null,
          anchorDirection: 'after',
        },
      })
      const asks = backend.viewports().length
      const next = prepareTable(backend)
      if (mount === 'before') next.table.start()
      const full = backend.answerFrame([providerKey])
      answer(full, {
        ...full.data.payload.windows[tableKey],
        sort: [
          {
            field: SERVICE_KEY_LABEL_FIELD,
            direction: changed === 'sort' ? 'desc' : 'asc',
          },
        ],
        rowsBefore: changed === 'anchor' ? section.limit : 0,
        hasRowsBefore: changed === 'anchor',
      })
      if (mount === 'after') next.table.start()

      expect(next.controller.rows.get().map(({ row }) => row)).toEqual(
        mount === 'before' ? [otherKey] : [],
      )
      expect(next.controller.appliedWindowRevision.get()).toBe(0)
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toEqual([])
      expect(backend.viewports()).toHaveLength(asks + 1)
      const correction = backend.lastViewport()
      expect(correction).toMatchObject({ sort: openingSort, anchor: null })
      expect(correction?.filter).toBeUndefined()
      backend.answerWindow([providerKey], correction)
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      expect(next.controller.lastAppliedWindowRequestId.get()).toBe(
        correction?.requestId,
      )
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toHaveLength(1)
    },
  )

  it.each(['window', 'refusal and recovery'] as const)(
    'keeps the sent sort for a matching %s after the opening answer',
    (outcome) => {
      const { backend, controller } = harness([otherKey, providerKey])
      backend.context.connection.close()
      backend.connect()
      controller.setSort(SERVICE_KEY_LABEL_FIELD)
      const tracked = backend.lastViewport()
      const descending = [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'desc' }]
      expect(tracked).toMatchObject({ sort: descending })
      const asks = backend.viewports().length
      const revision = controller.appliedWindowRevision.get()
      backend.answer([otherKey, providerKey])
      expect(controller.descriptor()?.sort).toEqual(descending)
      expect(controller.appliedWindowRevision.get()).toBe(revision)
      expect(controller.hasPendingWindowRequest).toBe(true)
      expect(backend.viewports()).toHaveLength(asks)

      const rows = [providerKey, otherKey]
      if (outcome === 'window') {
        backend.answerWindow(rows, tracked)
      } else {
        backend.refuseWindow(tracked, 'table_not_served')
        expect(controller.frame.refusal.get()).toBe('table_not_served')
        expect(controller.appliedWindowRevision.get()).toBe(revision)
      }
      expect(controller.lastAppliedWindowRequestId.get()).toBe(
        tracked?.requestId,
      )
      const continuation = controller.retainWindow()
      if (!continuation)
        throw new Error('Expected the tracked sort to be known')
      const matching = prepareTable(backend)
      matching.controller.restoreWindow(continuation)
      matching.table.start()
      if (outcome === 'refusal and recovery') {
        expect(matching.controller.frame.refusal.get()).toBe('table_not_served')
        expect(matching.controller.appliedWindowRevision.get()).toBe(0)
        backend.answerWindow(rows, null)
      }
      expect(matching.controller.rows.get().map(({ row }) => row)).toEqual(rows)
      expect(matching.controller.descriptor()?.sort).toEqual(descending)
      expect(matching.controller.appliedWindowRevision.get()).toBe(1)
      expect(matching.controller.lastAppliedWindowRequestId.get()).toBeNull()
      expect(backend.viewports()).toHaveLength(asks)

      const different = mountTable(backend)
      expect(different.controller.rows.get()).toEqual([])
      expect(different.controller.appliedWindowRevision.get()).toBe(0)
      expect(backend.viewports()).toHaveLength(asks + 1)
      const correction = backend.lastViewport()
      backend.answerWindow(rows, tracked)
      backend.answerWindow(rows, null)
      expect(different.controller.hasPendingWindowRequest).toBe(true)
      expect(different.controller.lastAppliedWindowRequestId.get()).toBeNull()
      expect(backend.viewports()).toHaveLength(asks + 1)
      backend.answerWindow([otherKey, providerKey], correction)
      expect(different.controller.appliedWindowRevision.get()).toBe(1)
      expect(different.controller.lastAppliedWindowRequestId.get()).toBe(
        correction?.requestId,
      )
    },
  )

  it('asks for its restored controls after an access answer without a sent descriptor', () => {
    const { backend, controller } = harness([providerKey, otherKey])
    controller.setSearch('Google')
    backend.answerWindow([providerKey])
    const asks = backend.viewports().length
    backend.pages.awaitPageAnswer()
    const replacement = mountTable(backend)
    const full = backend.answerFrame([providerKey], { search: 'Google' })
    backend.receive(full.type, full.data)

    expect(replacement.controller.appliedWindowRevision.get()).toBe(0)
    replacement.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toEqual([])
    expect(backend.viewports()).toHaveLength(asks + 1)
    expect(backend.lastViewport()?.filter).toEqual({ search: 'Google' })
    backend.answerWindow([providerKey])
    expect(replacement.controller.appliedWindowRevision.get()).toBe(1)
    replacement.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
  })

  it.each(['ready', 'frozen', 'reopened'] as const)(
    'shows a %s window under a replaced ask and confirms it with one of its own',
    (status) => {
      const { backend, controller } = harness([providerKey, otherKey])
      if (status === 'frozen') backend.freezeWindow()
      if (status === 'reopened') {
        backend.context.connection.close()
        backend.connect()
      }
      controller.setSearch('Google')
      const replaced = backend.lastViewport()
      const asks = backend.viewports().length

      const next = mountTable(backend)
      if (status === 'reopened') backend.answer([providerKey, otherKey])
      expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
        otherKey,
      ])
      expect(next.controller.frozenSince.get()).toBeNull()
      expect(next.controller.appliedWindowRevision.get()).toBe(0)
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toEqual([])
      expect(backend.viewports()).toHaveLength(asks + 1)
      const own = backend.lastViewport()
      expect(own?.filter).toBeUndefined()

      backend.answerWindow([providerKey], replaced)
      expect(next.controller.rows.get()).toHaveLength(2)
      expect(next.controller.appliedWindowRevision.get()).toBe(0)
      expect(backend.actionsSent()).toEqual([])

      backend.answerWindow([providerKey, otherKey], own)
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
      expect(backend.viewports()).toHaveLength(asks + 1)
    },
  )

  it.each([
    ['before', 'an access wait'],
    ['after', 'an access wait'],
    ['after', 'two access waits'],
    ['after', 'a page refusal'],
  ] as const)(
    'shows a repeated cold refusal to a table mounted %s it through %s',
    (mount, wait) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      backend.refuseSubscription()
      const first = mountTable(backend)
      expect(first.controller.frame.refusal.get()).toBe('internal_error')

      if (wait === 'a page refusal') backend.pages.denyCurrentPage()
      else backend.pages.awaitPageAnswer()
      if (wait === 'two access waits') backend.pages.awaitPageAnswer()
      const next = prepareTable(backend)
      if (mount === 'before') next.table.start()
      backend.refuseSubscription()
      if (mount === 'after') next.table.start()

      expect(next.controller.frame.refusal.get()).toBe('internal_error')
      expect(backend.viewports()).toEqual([])
      backend.answerWindow([providerKey], null)
      expect(next.controller.frame.refusal.get()).toBeNull()
      expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
      ])
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toHaveLength(1)
      expect(backend.viewports()).toEqual([])
    },
  )

  it('takes the first window of an opening whose answer came after an access wait', () => {
    const backend = serviceKeysBackend()
    releases.push(backend.dispose)
    backend.pages.awaitPageAnswer()
    backend.answer([providerKey])

    const { controller, windows } = mountTable(backend)
    expect(controller.appliedWindowRevision.get()).toBe(1)
    windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
    expect(backend.viewports()).toEqual([])
  })

  it('keeps the inherited window ready under an ask for the same controls', () => {
    const { backend, controller } = harness()
    controller.refresh()
    const asks = backend.viewports().length

    const next = mountTable(backend)
    expect(next.controller.appliedWindowRevision.get()).toBe(1)
    next.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
    expect(backend.viewports()).toHaveLength(asks)
  })

  it('draws neither an inherited refusal nor its older rows under a replaced ask', () => {
    const { backend, controller } = harness()
    controller.refresh()
    backend.refuseWindow()
    controller.setSearch('Google')
    const asks = backend.viewports().length

    const next = mountTable(backend)
    expect(next.controller.frame.refusal.get()).toBeNull()
    expect(next.controller.rows.get()).toEqual([])
    expect(backend.viewports()).toHaveLength(asks + 1)
    expect(backend.lastViewport()?.filter).toBeUndefined()
    backend.refuseWindow()
    expect(next.controller.frame.refusal.get()).toBe('internal_error')
    expect(next.controller.appliedWindowRevision.get()).toBe(0)
  })

  it.each(['a second wait', 'an ask before the first answer'] as const)(
    'still asks for its restored controls after an access wait with %s',
    (history) => {
      const known = harness([providerKey, otherKey])
      known.controller.setSearch('Google')
      const continuation = known.controller.retainWindow()
      if (!continuation) throw new Error('Expected known controls')
      let { backend } = known
      if (history === 'an ask before the first answer') {
        backend = serviceKeysBackend()
        releases.push(backend.dispose)
        const { controller, table } = prepareTable(backend)
        controller.restoreWindow(continuation)
        table.start()
        controller.refresh()
      }
      const asks = backend.viewports().length
      backend.pages.awaitPageAnswer()
      if (history === 'a second wait') backend.pages.awaitPageAnswer()
      const full = backend.answerFrame([providerKey], { search: 'Google' })
      backend.receive(full.type, full.data)

      const { controller } = mountTable(backend)
      expect(controller.appliedWindowRevision.get()).toBe(0)
      expect(backend.viewports()).toHaveLength(asks + 1)
      expect(backend.lastViewport()?.filter).toEqual({ search: 'Google' })
    },
  )

  it('shows a window refused after a page refusal and asks once it recovers', () => {
    const { backend } = harness()
    backend.pages.denyCurrentPage()
    backend.pages.awaitPageAnswer()
    backend.refuseSubscription()

    const { controller, windows } = mountTable(backend)
    expect(controller.frame.refusal.get()).toBe('internal_error')
    expect(backend.viewports()).toEqual([])

    backend.answerWindow([providerKey], null)
    expect(controller.appliedWindowRevision.get()).toBe(0)
    expect(backend.viewports()).toHaveLength(1)
    backend.answerWindow([providerKey])
    expect(controller.frame.refusal.get()).toBeNull()
    expect(controller.appliedWindowRevision.get()).toBe(1)
    windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
  })

  it.each([
    ['before', 'filter'],
    ['after', 'filter'],
    ['after', 'sort'],
  ] as const)(
    'corrects a replacement mounted %s refusal recovery with a different %s',
    (mount, changed) => {
      const { backend, controller, table } = harness([providerKey, otherKey])
      const opening = controller.descriptor(true)
      if (changed === 'filter') controller.setSearch('Google')
      else controller.setSort(SERVICE_KEY_LABEL_FIELD)
      backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: serviceKeysPage,
        params: {},
      })
      const reported = controller.descriptor()
      expect(backend.subscriptions().at(-1)?.tableWindows).toEqual({
        [INTEGRATIONS_SERVICE_KEYS_TABLE]: {
          filter: reported?.filter,
          sort: reported?.sort,
          limit: reported?.limit,
          facets: reported?.facets,
          rendered: reported?.rendered,
          anchor: null,
          anchorDirection: 'after',
        },
      })
      const previousAsks = backend.viewports().length
      table.dispose()
      backend.refuseSubscription()

      const next = prepareTable(backend)
      if (mount === 'before') next.table.start()
      backend.answerWindow([providerKey], null)
      if (mount === 'after') next.table.start()

      expect(next.controller.rows.get()).toEqual([])
      expect(next.controller.appliedWindowRevision.get()).toBe(0)
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toEqual([])
      expect(backend.viewports()).toHaveLength(previousAsks + 1)
      const correction = backend.lastViewport()
      expect(correction).toMatchObject({
        sort: opening?.sort,
        limit: opening?.limit,
      })
      expect(correction?.filter).toBeUndefined()
      expect(next.controller.hasPendingWindowRequest).toBe(true)
      expect(next.controller.lastAppliedWindowRequestId.get()).toBeNull()

      backend.answerWindow([providerKey, otherKey], correction)
      expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
        otherKey,
      ])
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      expect(next.controller.lastAppliedWindowRequestId.get()).toBe(
        correction?.requestId,
      )
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
    },
  )

  it.each(['before', 'after'] as const)(
    'accepts refusal recovery for matching controls mounted %s recovery',
    (mount) => {
      const { backend, controller } = harness()
      controller.setSearch('Google')
      backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: serviceKeysPage,
        params: {},
      })
      backend.refuseSubscription()
      const previousAsks = backend.viewports().length
      const next = prepareTable(backend)
      next.controller.initializeFilter({ search: 'Google' })
      if (mount === 'before') next.table.start()
      backend.answerWindow([providerKey], null)
      if (mount === 'after') next.table.start()

      expect(backend.viewports()).toHaveLength(previousAsks)
      expect(next.controller.rows.get().map(({ row }) => row)).toEqual([
        providerKey,
      ])
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      expect(next.controller.lastAppliedWindowRequestId.get()).toBeNull()
      next.windows.openReset(providerKey.code)
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
    },
  )

  it.each(['before', 'after'] as const)(
    'corrects a different recovery size for a replacement mounted %s recovery',
    (mount) => {
      const { backend, controller, table } = harness()
      controller.setSearch('Google')
      backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: serviceKeysPage,
        params: {},
      })
      backend.refuseSubscription()
      const previousAsks = backend.viewports().length
      const expectedLimit = controller.descriptor()?.limit
      table.dispose()
      const next = prepareTable(backend)
      next.controller.initializeFilter({ search: 'Google' })
      if (mount === 'before') next.table.start()
      const recovery = backend.windowFrame([providerKey], null)
      backend.receive(recovery.type, { ...recovery.data, limit: 10 })
      if (mount === 'after') next.table.start()

      expect(next.controller.rows.get()).toEqual([])
      expect(next.controller.appliedWindowRevision.get()).toBe(0)
      expect(backend.viewports()).toHaveLength(previousAsks + 1)
      expect(backend.lastViewport()).toMatchObject({
        filter: { search: 'Google' },
        limit: expectedLimit,
      })
      const full = backend.answerFrame([providerKey], { search: 'Google' })
      backend.receive(full.type, full.data)
      next.windows.openReset(providerKey.code)
      expect(next.controller.appliedWindowRevision.get()).toBe(1)
      expect(next.controller.lastAppliedWindowRequestId.get()).toBeNull()
      expect(backend.viewports()).toHaveLength(previousAsks + 1)
      expect(backend.actionsSent()).toEqual([])

      backend.answerWindow([providerKey])
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
    },
  )

  it.each([
    ['socket', {}],
    ['socket', { search: 'Google' }],
    ['attempt', {}],
    ['attempt', { search: 'Google' }],
  ] as const)(
    'uses the old %s projection without table sends (%j)',
    (boundary, filter) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      const old = backend.answerFrame([providerKey], filter)
      backend.receive(old.type, old.data)
      if (boundary === 'socket') {
        backend.context.connection.close()
        backend.connect()
      } else {
        backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
          page: serviceKeysPage,
          params: {},
        })
      }

      const sent = backend.tableRequests().length
      const { controller, windows } = mountTable(backend)
      expect(controller.rows.get().map(({ row }) => row)).toEqual(
        Object.keys(filter).length === 0 ? [providerKey] : [],
      )
      windows.openReset(providerKey.code)
      expect(backend.tableRequests()).toHaveLength(sent)
      expect(backend.actionsSent()).toHaveLength(0)
      expect(controller.hasPendingWindowRequest).toBe(false)
      expect(controller.appliedWindowRevision.get()).toBe(0)

      backend.receive(old.type, old.data)
      expect(backend.tableRequests().length).toBeGreaterThan(sent)
      if (Object.keys(filter).length > 0) {
        expect(backend.viewports()).toHaveLength(1)
        expect(backend.lastViewport()?.filter).toBeUndefined()
        expect(controller.hasPendingWindowRequest).toBe(true)
        backend.answerWindow([providerKey])
        expect(controller.lastAppliedWindowRequestId.get()).toBe(
          backend.lastViewport()?.requestId,
        )
      }
      expect(controller.appliedWindowRevision.get()).toBe(1)
    },
  )

  it('keeps focus and delivery with the replacement through late disposal', () => {
    const first = harness([providerKey, otherKey])
    const { backend } = first
    first.windows.openReset(providerKey.code)
    const next = mountTable(backend)
    next.windows.openReset(otherKey.code)
    const focus = backend.focusRequests().length

    backend.answer([providerKey, otherKey])
    backend.answerWindow([otherKey], null)
    expect(first.controller.appliedWindowRevision.get()).toBe(1)
    expect(next.controller.appliedWindowRevision.get()).toBe(3)
    expect(backend.actionsSent().map(({ data }) => data)).toEqual([
      { code: providerKey.code },
      { code: otherKey.code },
      { code: otherKey.code },
      { code: otherKey.code },
    ])

    first.table.dispose()
    first.windows.dispose()
    expect(backend.focusRequests()).toHaveLength(focus + 2)
    expect(backend.focusRequests().at(-1)?.rowKey).toBe(otherKey.code)
    expect(backend.context.connection.tableWindowDescriptors()).toEqual({
      [INTEGRATIONS_SERVICE_KEYS_TABLE]: next.controller.descriptor(),
    })
    next.table.dispose()
    expect(backend.focusRequests().at(-1)?.rowKey).toBe('')
  })

  it('lets the current binder release its focus while the same socket awaits a new section', () => {
    const { backend, windows } = harness()
    windows.openReset(providerKey.code)
    backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
      page: serviceKeysPage,
      params: {},
    })
    const focus = backend.focusRequests().length

    windows.close()

    expect(backend.focusRequests()).toHaveLength(focus + 1)
    expect(backend.focusRequests().at(-1)?.rowKey).toBe('')
  })

  it.each(['full window', 'standalone snapshot'] as const)(
    'reads only after the new %s when Reset opens on its rows before its revision',
    (delivery) => {
      const { backend, controller, windows } = harness([otherKey])
      let duringApplication: number | undefined
      const open = () => {
        windows.openReset(providerKey.code)
        duringApplication = backend.actionsSent().length
      }

      if (delivery === 'full window') {
        // A page answer keeps the measuring view waiting until its whole frame is out.
        // Between the rows and the revision the table declares its options again.
        vi.spyOn(
          backend.context.connection,
          'sendTableFacets',
        ).mockImplementation(() => {
          if (controller.rows.get()[0]?.rowKey === providerKey.code) open()
          return true
        })
        backend.answer([providerKey])
      } else {
        whileApplying(controller, providerKey, open)
        backend.answerWindow([providerKey], null)
      }

      expect(duringApplication).toBe(0)
      expect(backend.actionsSent()).toHaveLength(1)
      expect(controller.appliedWindowRevision.get()).toBe(2)
    },
  )

  it.each(['subscription', 'socket'] as const)(
    'discards a retained recovery when the %s changes before mount',
    (replacement) => {
      const backend = serviceKeysBackend()
      releases.push(backend.dispose)
      backend.refuseSubscription()
      backend.answerWindow([otherKey], null)
      if (replacement === 'subscription') {
        backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
          page: serviceKeysPage,
          params: {},
        })
      } else {
        backend.context.connection.close()
        backend.connect()
      }

      const { controller, windows } = mountTable(backend)
      expect(controller.rows.get()).toEqual([])
      windows.openReset(otherKey.code)
      expect(backend.actionsSent()).toEqual([])
      backend.answer([providerKey])
      expect(controller.rows.get()[0]?.row).toEqual(providerKey)
    },
  )

  it('ignores a window before confirmation and a late reply to an earlier ask', () => {
    const backend = serviceKeysBackend()
    releases.push(backend.dispose)
    backend.answerWindow([providerKey], null)
    backend.refuseSubscription()
    const tracked = backend.windowFrame([providerKey], null)
    backend.receive(tracked.type, { ...tracked.data, requestId: 'earlier-ask' })

    const { controller, windows } = mountTable(backend)
    expect(controller.rows.get()).toEqual([])
    expect(controller.frame.refusal.get()).toBe('internal_error')
    windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toEqual([])
  })

  it('waits for the matching window if the new owner answered with different filters', async () => {
    const { backend, controller, windows } = harness()
    windows.openReset(providerKey.code)
    controller.setSearch('Google')
    backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
      page: serviceKeysPage,
      params: {},
    })
    backend.answer([providerKey])
    const matching = backend.lastViewport()
    expect(matching?.filter).toEqual({ search: 'Google' })

    backend.answerWindow([providerKey], null)
    expect(backend.actionsSent()).toHaveLength(1)
    backend.answerWindow([providerKey], matching)
    expect(backend.actionsSent()).toHaveLength(2)
    backend.reply({ reply: envPreview })
    await Promise.resolve()
    expect(windows.canConfirmReset.get()).toBe(true)
  })

  it('replays the window from the current socket for Reset after reconnect', async () => {
    const backend = serviceKeysBackend()
    releases.push(backend.dispose)
    backend.answer([providerKey])
    backend.context.connection.close()
    backend.connect()

    const old = mountTable(backend)
    old.windows.openReset(providerKey.code)
    expect(old.table.controller.rows.get()[0]?.row).toEqual(providerKey)
    expect(backend.actionsSent()).toHaveLength(0)
    old.windows.dispose()
    old.table.dispose()

    backend.answer([providerKey])
    const current = mountTable(backend)
    current.windows.openReset(providerKey.code)
    expect(backend.actionsSent()).toHaveLength(1)
    backend.reply({ reply: envPreview })
    await Promise.resolve()
    expect(current.windows.canConfirmReset.get()).toBe(true)
  })

  it.each(['owner handoff', 'standalone snapshot'] as const)(
    'reads an open explanation once when %s changes its source',
    async (delivery) => {
      const row = { ...providerKey, source: 'env' } as const
      const { backend, windows } = harness([row])
      windows.openExplanation(row.code)
      const reason = {
        source: 'env',
        reason: 'Remove the value from the environment.',
      }
      backend.reply({ reply: reason })
      await Promise.resolve()
      expect(windows.resetInfo.get()).toEqual(reason)

      if (delivery === 'owner handoff') {
        backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
          page: serviceKeysPage,
          params: {},
        })
        backend.answer([providerKey])
      } else {
        backend.answerWindow([providerKey], null)
      }
      expect(windows.resetInfo.get()).toBeNull()
      expect(windows.resetting.get()?.code).toBe(row.code)
      await Promise.resolve()
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: row.code } },
        { action: resetInfoAction, data: { code: row.code } },
      ])

      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.resetInfo.get()).toEqual(envPreview)
      expect(windows.resetting.get()?.source).toBe('here')
      expect(windows.showResetConfirmation.get()).toBe(false)
    },
  )

  it.each(['close', 'refusal', 'freeze', 'owner handoff'] as const)(
    'drops a queued source refresh on %s',
    async (change) => {
      const row = { ...providerKey, source: 'env' } as const
      const { backend, windows } = harness([row])
      windows.openExplanation(row.code)
      backend.update(providerKey)
      if (change === 'close') windows.close()
      if (change === 'refusal') backend.refuseWindow()
      if (change === 'freeze') backend.freezeWindow()
      if (change === 'owner handoff') {
        backend.receive(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
          page: serviceKeysPage,
          params: {},
        })
      }
      await Promise.resolve()
      expect(backend.actionsSent()).toHaveLength(1)
      expect(windows.resetInfo.get()).toBeNull()
      expect(windows.readingReset.get()).toBe(false)
    },
  )

  it.each(['unmount', 'navigate'] as const)(
    'releases the focused key and drops replies after %s',
    async (exit) => {
      const { backend, windows } = harness()
      windows.openReset(providerKey.code)
      if (exit === 'unmount') windows.dispose()
      else backend.pages.subscribe(HilosPages.INTEGRATIONS)
      expect(windows.resetting.get()).toBeNull()
      expect(windows.readingReset.get()).toBe(false)
      if (exit === 'unmount')
        expect(backend.focusRequests().at(-1)?.rowKey).toBe('')

      backend.reply({ reply: envPreview })
      await Promise.resolve()
      expect(windows.resetPreview.get()).toBeNull()
      expect(windows.resetError.get()).toBeNull()
      expect(backend.actionsSent()).toHaveLength(1)
    },
  )
})

describe('Service keys viewport recovery', () => {
  it('does not retry a declined send when the previous viewport has already arrived', async () => {
    const { backend, controller, windows } = harness()
    controller.refresh()
    backend.answerWindow([providerKey])
    const send = vi
      .spyOn(backend.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
    controller.refresh()
    await Promise.resolve()
    expect(send).toHaveBeenCalledTimes(1)
    expect(controller.hasPendingWindowRequest).toBe(false)

    windows.openReset(providerKey.code)
    expect(windows.readingReset.get()).toBe(true)
    expect(backend.actionsSent()).toHaveLength(1)
  })

  it('does not recover a declined viewport using an unanswered request from the old socket', async () => {
    const { backend, controller } = harness()
    controller.refresh()
    expect(controller.hasPendingWindowRequest).toBe(true)

    backend.context.connection.close()
    backend.connect()
    expect(controller.hasPendingWindowRequest).toBe(false)
    const send = vi
      .spyOn(backend.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
    controller.refresh()
    await Promise.resolve()
    expect(send).toHaveBeenCalledTimes(1)
    expect(controller.hasPendingWindowRequest).toBe(false)
  })

  it('recovers once with the latest query after a declined send supersedes an unanswered one', async () => {
    const { backend, controller, table } = harness()
    controller.setSearch('Google')
    const previous = backend.lastViewport()
    const send = vi
      .spyOn(backend.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
    controller.setSearch('another service')
    backend.answerWindow([], previous)
    backend.refuseWindow(previous)
    expect(controller.rows.get()[0]?.row).toEqual(providerKey)
    await Promise.resolve()

    expect(send).toHaveBeenCalledTimes(2)
    const recovery = backend.lastViewport()
    expect(recovery?.requestId).not.toBe(previous?.requestId)
    expect(recovery?.filter).toEqual({ search: 'another service' })
    expect(table.viewportSent.get()).toBe(recovery?.requestId)
    backend.answerWindow([])
    expect(controller.rows.get()).toEqual([])
    expect(controller.hasPendingWindowRequest).toBe(false)
  })

  it('waits for a subscription if the recovery send is also declined', async () => {
    const { backend, controller, windows } = harness()
    windows.openReset(providerKey.code)
    controller.refresh()
    const send = vi
      .spyOn(backend.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
      .mockReturnValueOnce(false)
    controller.refresh()
    await Promise.resolve()
    await Promise.resolve()
    expect(send).toHaveBeenCalledTimes(2)
    expect(controller.hasPendingWindowRequest).toBe(false)
    expect(windows.canConfirmReset.get()).toBe(false)

    backend.context.connection.close()
    backend.connect()
    expect(backend.actionsSent()).toHaveLength(1)
    backend.answer([providerKey])
    expect(send).toHaveBeenCalledTimes(2)
    expect(backend.actionsSent()).toHaveLength(2)
    backend.reply({ reply: envPreview })
    await Promise.resolve()
    expect(windows.canConfirmReset.get()).toBe(true)
  })

  it.each([
    'newer viewport',
    'new scope',
    'new socket',
    'protected mode',
    'dispose',
  ] as const)('cancels a queued recovery after %s', async (change) => {
    const { backend, controller, table } = harness()
    controller.refresh()
    const send = vi
      .spyOn(backend.context.connection, 'sendTableViewport')
      .mockReturnValueOnce(false)
    controller.refresh()

    if (change === 'newer viewport') controller.refresh()
    if (change === 'new scope') {
      backend.pages.subscribe(serviceKeysPage)
      backend.answer([otherKey])
    }
    if (change === 'new socket') {
      backend.context.connection.close()
      backend.connect()
    }
    if (change === 'protected mode') {
      backend.receive(SIGNAL_TYPE_PROTECTED_MODE, {
        active: true,
        operation: 'restore',
        title: 'Restoring a backup',
        message: 'Back shortly.',
      })
      expect(backend.context.connection.protectedMode.active).toBe(true)
    }
    if (change === 'dispose') table.dispose()

    await Promise.resolve()
    expect(send).toHaveBeenCalledTimes(change === 'newer viewport' ? 2 : 1)
  })
})
