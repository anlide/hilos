import { flushPromises, mount } from '@vue/test-utils'
import {
  createHilosContactsAdmin,
  createHilosContactsIntroLineEdit,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  hilosToasts,
  ingest,
  ScopeManager,
  USER_ENTITY_TYPE,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'

import { hilosAdminViewModeKey } from '../../hilosAdminViewMode.js'
import HilosContactsIntroLineEdit from './HilosContactsIntroLineEdit.vue'

const cleanups: Array<() => void> = []

afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
})

function harness(viewer = false) {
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
  const scopes = new ScopeManager()
  const page = scopes.openPage(HilosPages.CONTACTS)
  const user = { type: USER_ENTITY_TYPE, id: 1 }
  scopes.session.data.set('currentUser', user)
  scopes.session.entities.upsert(user, { admin: !viewer })
  scopes.session.data.set('adminViewMode', viewer)
  const release = bindAdminAccess(scopes)
  const context = { scopes, actions: new ActionLifecycle(connection) }
  const edit = createHilosContactsIntroLineEdit(
    context,
    createHilosContactsAdmin(context),
  )
  const incoming = (introLine: string) =>
    ingest(page, { data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: introLine } })

  incoming('Reach out directly.')
  connection.connect()
  listeners.get('open')?.({})
  edit.start()

  const opener = document.createElement('button')
  opener.textContent = 'Edit'
  opener.onclick = () => edit.open()
  document.body.append(opener)
  const view = mount(HilosContactsIntroLineEdit, {
    props: { edit },
    attachTo: document.body,
    global: { provide: { [hilosAdminViewModeKey as symbol]: ref(viewer) } },
  })
  cleanups.push(() => {
    view.unmount()
    edit.dispose()
    connection.close()
    release()
    opener.remove()
  })

  return {
    incoming,
    opener,
    sent,
    async open() {
      opener.focus()
      opener.click()
      await settled()
    },
    reply(reason?: string) {
      const requestId = sent.at(-1)?.requestId
      listeners.get('message')?.({
        data: JSON.stringify({
          type: reason === undefined ? 'action_success' : 'action_error',
          requestId,
          outcome: reason === undefined ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
            requestId,
            ...(reason === undefined
              ? { message: 'Intro line saved.' }
              : { reason }),
          },
        }),
      })
    },
  }
}

function control<T extends HTMLElement>(id: string): T {
  const found = document.querySelector<T>(`[data-id="${id}"]`)
  if (found === null) throw new Error(`Missing ${id}`)
  return found
}

function field(): HTMLInputElement {
  return control('contacts-intro-line-edit-input')
}

function saveButton(): HTMLButtonElement {
  return control('contacts-intro-line-edit-submit')
}

function cancelButton(): HTMLButtonElement {
  return control('contacts-intro-line-edit-cancel')
}

async function settled() {
  await flushPromises()
  await nextTick()
}

async function changeLine(value: string) {
  field().value = value
  field().dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

describe('HilosContactsIntroLineEdit', () => {
  it('focuses the named field and presents both values during a live conflict', async () => {
    const h = harness()
    await h.open()
    const dialog = field().closest('[role="dialog"]')
    expect(dialog?.getAttribute('aria-label')).toBe('Edit intro line')
    expect(field().labels?.[0]?.textContent?.trim()).toBe('Intro line')
    expect(document.activeElement).toBe(field())
    expect(field().value).toBe('Reach out directly.')
    expect(saveButton().disabled).toBe(true)

    await changeLine('My intro line.')
    h.incoming('Other intro line.')
    await nextTick()
    expect(field().value).toBe('My intro line.')
    expect(control('contacts-intro-line-edit-notice').textContent).toContain(
      'Changed elsewhere to "Other intro line.".',
    )
    expect(saveButton().disabled).toBe(true)
    field().form?.requestSubmit()
    expect(h.sent).toEqual([])

    const keep = control<HTMLButtonElement>('conflict-accept-mine')
    const take = control<HTMLButtonElement>('conflict-accept-theirs')
    expect(keep.textContent?.trim()).toBe('Keep mine')
    expect(take.textContent?.trim()).toBe('Take theirs')
    keep.click()
    await settled()
    expect(field().value).toBe('My intro line.')
    expect(saveButton().disabled).toBe(false)
    expect(h.sent).toEqual([])
  })

  it('shares Save and native form submission, shows refusal, and closes on acknowledged clearing', async () => {
    const h = harness()
    await h.open()
    await changeLine('Draft wording.')
    saveButton().click()
    await nextTick()
    expect(h.sent).toHaveLength(1)
    expect(field().closest('fieldset')?.disabled).toBe(true)
    expect(cancelButton().disabled).toBe(true)
    expect(saveButton().getAttribute('aria-busy')).toBe('true')
    field().form?.requestSubmit()
    document.activeElement?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    expect(h.sent).toHaveLength(1)
    expect(field().closest('[role="dialog"]')).not.toBeNull()

    const reason =
      'This setting changed. Review the current value and try again.'
    h.reply(reason)
    await settled()
    expect(control('contacts-intro-line-edit-error').textContent).toContain(
      reason,
    )
    expect(field().value).toBe('Draft wording.')

    await changeLine('')
    // Native implicit submit and the footer button reach the same form handler.
    field().form?.requestSubmit()
    expect(h.sent).toHaveLength(2)
    expect(h.sent[1]).toMatchObject({
      action: HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
      data: { introLine: '', expectedIntroLine: 'Reach out directly.' },
    })
    h.reply()
    await settled()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message: 'Intro line saved.', severity: 'success' },
    ])
    expect(
      document.querySelector('[data-id="contacts-intro-line-edit"]'),
    ).toBeNull()
    expect(document.activeElement).toBe(h.opener)
  })

  it('confirms discarding a draft and lets a viewer read and copy without saving', async () => {
    const admin = harness()
    await admin.open()
    await changeLine('Unsaved intro.')
    cancelButton().click()
    await settled()
    const discard = control<HTMLButtonElement>('modal-confirm-discard')
    expect(
      discard.closest('[role="alertdialog"]')?.getAttribute('aria-label'),
    ).toBe('Discard changes?')
    discard.click()
    await settled()
    expect(
      document.querySelector('[data-id="contacts-intro-line-edit"]'),
    ).toBeNull()
    expect(admin.sent).toEqual([])

    const viewer = harness(true)
    await viewer.open()
    expect(field().value).toBe('Reach out directly.')
    expect(field().readOnly).toBe(true)
    field().select()
    expect(field().selectionEnd).toBe(field().value.length)
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    field().form?.requestSubmit()
    expect(viewer.sent).toEqual([])
    cancelButton().click()
    await settled()
    expect(
      document.querySelector('[data-id="contacts-intro-line-edit"]'),
    ).toBeNull()
  })
})
