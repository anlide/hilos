// Covers what is the OAuth window's own over the row-edit session (HIL-1279):
// the provider field opened with its current value and sent as typed, and the
// dash for an empty value elsewhere.
import { describe, expect, it, vi } from 'vitest'
import { createHilosOauthProviderFieldEdit } from '../../../src/admin/security/hilosSecurityOauthEdit.js'
import {
  type HilosOAuthFieldRow,
  type HilosSecurityOauthActions,
} from '../../../src/admin/security/hilosSecurityOauth.js'
import { type ActionHandle } from '../../../src/connection/actionLifecycle.js'
import { createSignal } from '../../../src/state/signal.js'
import { type TableViewportController } from '../../../src/table/TableViewportController.js'

function controllerOf<R extends { key: string }>(rows: R[]) {
  const focused = createSignal<R | undefined>(undefined)
  const controller = {
    focusRow: (key: string) => {
      const found = rows.find((candidate) => candidate.key === key) ?? null
      if (found !== null) focused.set(found)
      return found
    },
    focusedRow: focused,
    releaseFocus: () => focused.set(undefined),
  } as unknown as TableViewportController<R>

  return { controller, focused }
}

function actionsSpy() {
  const sent: unknown[][] = []
  const actions = {
    sendProviderSet: (...args: unknown[]) => (
      sent.push(['provider', ...args]),
      {} as ActionHandle
    ),
  } as unknown as HilosSecurityOauthActions

  return { sent, actions }
}

const clientId: HilosOAuthFieldRow = {
  key: 'google.client_id',
  providerKey: 'google',
  field: 'client_id',
  label: 'Client ID',
  type: 'string',
  secret: false,
  value: 'id-a',
  source: 'db',
  setState: true,
  defaultValue: '',
  defaultSource: 'default',
  defaultSetState: false,
  resetDisabledReason: null,
}

describe('OAuth provider field window', () => {
  it('opens with the current value and sends what was typed', async () => {
    const { controller } = controllerOf([clientId])
    const { sent, actions } = actionsSpy()
    const edit = createHilosOauthProviderFieldEdit(controller, actions)
    edit.start()
    edit.open(clientId.key)
    expect(edit.form.get()).toEqual({ value: 'id-a' })
    expect(edit.canSave.get()).toBe(false)
    edit.setForm({ value: 'id-b' })
    await edit.save(vi.fn(() => Promise.resolve(true)))
    expect(sent).toEqual([['provider', 'google', 'client_id', 'id-b']])
  })

  it('says a dash for a value emptied elsewhere', () => {
    const { controller, focused } = controllerOf([clientId])
    const edit = createHilosOauthProviderFieldEdit(
      controller,
      actionsSpy().actions,
    )
    edit.start()
    edit.open(clientId.key)
    edit.setForm({ value: 'id-mine' })
    focused.set({ ...clientId, value: '', source: 'default', setState: false })
    expect(edit.noticeText.get()).toBe('Changed elsewhere to "—".')
  })
})
