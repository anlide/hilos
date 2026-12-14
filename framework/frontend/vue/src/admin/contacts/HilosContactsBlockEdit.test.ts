import { flushPromises, mount } from '@vue/test-utils'
import {
  CONTACT_BLOCKS_SLOT,
  createHilosContactsAdmin,
  createHilosContactsBlockEdit,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  bindImpersonation,
  DEFAULT_IMPERSONATION_POLICY,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_ROW_EDIT_COPY,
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

import ConflictActions from '../../ConflictActions.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import {
  hilosAdminViewModeKey,
  hilosTakeoverViewOnlyKey,
} from '../../hilosAdminViewMode.js'
import HilosContactsBlockEdit from './HilosContactsBlockEdit.vue'

const cleanups: Array<() => void> = []
let accessRelease: (() => void) | undefined

afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  accessRelease?.()
  accessRelease = undefined
  hilosToasts.clear()
})

function blockFields(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    id: 1,
    title: 'General',
    description: 'Main desk',
    position: 1,
    ...overrides,
  }
}

function grantAdmin(scopes: ScopeManager): void {
  accessRelease?.()
  accessRelease = undefined
  scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 1 })
  scopes.session.entities.upsert(
    { type: USER_ENTITY_TYPE, id: 1 },
    { id: 1, name: 'Ada', admin: true },
  )
  scopes.session.data.set('adminViewMode', false)
  accessRelease = bindAdminAccess(scopes)
}

/** Real session, connection and view primitives; only the socket and rows are scripted. */
function harness(mode: 'admin' | 'viewer' | 'takeover' = 'admin') {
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
  const actions = new ActionLifecycle(connection, { timeoutMs: 1000 })
  const scopes = new ScopeManager()
  const page = scopes.openPage(HilosPages.CONTACTS)
  const context = { scopes, actions }
  const state = createHilosContactsAdmin(context)
  const edit = createHilosContactsBlockEdit(context, state)
  grantAdmin(scopes)
  if (mode === 'viewer') {
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 1 },
      { id: 1, name: 'Ada', admin: false },
    )
    scopes.session.data.set('adminViewMode', true)
  }
  if (mode === 'takeover') {
    scopes.session.data.set('impersonatedBy', {
      type: USER_ENTITY_TYPE,
      id: 2,
    })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 2 },
      { id: 2, name: 'Ada', admin: true },
    )
    scopes.session.data.set('impersonationPolicy', {
      ...DEFAULT_IMPERSONATION_POLICY,
      viewOnly: true,
    })
    cleanups.push(bindImpersonation(scopes, actions))
  }
  ingest(page, {
    data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
    lists: {
      [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
        items: [
          {
            itemKey: 1,
            slots: { [CONTACT_BLOCKS_SLOT]: blockFields() },
          },
          {
            itemKey: 2,
            slots: {
              [CONTACT_BLOCKS_SLOT]: blockFields({
                id: 2,
                title: 'Empty block',
                description: null,
                position: 2,
              }),
            },
          },
        ],
      },
      [HILOS_ADMIN_CONTACTS_LIST]: { items: [] },
    },
  })
  connection.connect()
  listeners.get('open')?.({})
  edit.start()
  const opener = document.createElement('button')
  opener.textContent = 'Edit'
  document.body.append(opener)
  const view = mount(HilosContactsBlockEdit, {
    props: { edit },
    attachTo: document.body,
    global: {
      provide: {
        [hilosAdminViewModeKey as symbol]: ref(mode === 'viewer'),
        [hilosTakeoverViewOnlyKey as symbol]: ref(mode === 'takeover'),
      },
    },
  })
  cleanups.push(() => {
    view.unmount()
    edit.dispose()
    connection.close()
    opener.remove()
  })
  const writes = () => sent.filter((frame) => frame.type === 'action')
  return {
    edit,
    scopes,
    page,
    sent,
    writes,
    view,
    opener,
    incoming(fields: Record<string, unknown>) {
      ingest(page, {
        entities: { [CONTACT_BLOCKS_SLOT]: { id: 1, ...fields } },
      })
    },
    gone() {
      ingest(page, {
        lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] } },
      })
    },
    async open(blockId = 1) {
      opener.onclick = () => edit.open(blockId)
      opener.focus()
      opener.click()
      await settled()
    },
    reply(
      requestId = String(writes().at(-1)?.requestId),
      success = true,
      message: string | null = 'Contact block saved.',
      reason = 'The block changed. Review it and try again.',
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
            ...(success
              ? message === null
                ? {}
                : { message }
              : {
                  reason,
                  errorType: 'ValidationException',
                  errorDetail: 'The saved block no longer matches.',
                }),
          },
        }),
      })
    },
  }
}

function element<T extends HTMLElement = HTMLElement>(id: string): T {
  const found = document.querySelector<T>(`[data-id="${id}"]`)
  if (found === null) throw new Error(`Missing ${id}`)
  return found
}

function titleField(): HTMLInputElement {
  return element('contacts-block-edit-title')
}

function descriptionField(): HTMLInputElement {
  return element('contacts-block-edit-description')
}

function save(): HTMLButtonElement {
  return element('contacts-block-edit-submit')
}

async function setField(id: string, value: string): Promise<void> {
  const input = element<HTMLInputElement>(id)
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

function submitForm(): void {
  titleField().form!.dispatchEvent(
    new Event('submit', { bubbles: true, cancelable: true }),
  )
}

async function settled(): Promise<void> {
  await flushPromises()
  await nextTick()
}

describe('HilosContactsBlockEdit', () => {
  it('names the modal, focuses Title, and reserves the refusal, notice and choice rooms', async () => {
    const h = harness()
    await h.open(2)
    for (const component of [
      HilosModal,
      HilosActionError,
      HilosEditNotice,
      ConflictActions,
      LoadingButton,
    ]) {
      expect(h.view.findComponent(component).exists()).toBe(true)
    }
    const modal = element('modal')
    expect(modal.getAttribute('role')).toBe('dialog')
    expect(modal.getAttribute('aria-label')).toBe(
      HILOS_CONTACTS_BLOCK_EDIT_COPY.title,
    )
    expect(modal.querySelectorAll('input')).toHaveLength(2)
    expect(modal.querySelectorAll('textarea, select')).toHaveLength(0)
    expect(
      modal.querySelector(`label[for="${titleField().id}"]`)?.textContent,
    ).toContain('Title')
    expect(
      modal.querySelector(`label[for="${descriptionField().id}"]`)?.textContent,
    ).toContain('Description')
    expect(titleField().value).toBe('Empty block')
    expect(descriptionField().value).toBe('')
    expect(descriptionField().getAttribute('aria-describedby')).toBe(
      'contacts-block-edit-description-hint',
    )
    expect(
      document.getElementById('contacts-block-edit-description-hint')
        ?.textContent,
    ).toContain(HILOS_CONTACTS_BLOCK_EDIT_COPY.descriptionHint)
    expect(titleField().form!.id).toBe('contacts-block-edit-form')
    expect(document.activeElement).toBe(titleField())
    const body = element('contacts-block-edit')
    expect(Array.from(body.children).map((child) => child.tagName)).toEqual([
      'DIV',
      'FORM',
    ])
    expect(body.firstElementChild?.getAttribute('data-id')).toBe(
      'contacts-block-edit-error',
    )
    expect(
      descriptionField().parentElement?.nextElementSibling?.getAttribute(
        'data-id',
      ),
    ).toBe('contacts-block-edit-notice-slot')
    for (const id of [
      'hilos-action-error-idle',
      'contacts-block-edit-notice-idle',
      'conflict-choices-idle',
    ]) {
      expect(element(id).classList.contains('invisible')).toBe(true)
      expect(element(id).getAttribute('aria-hidden')).toBe('true')
    }
    expect(
      element('contacts-block-edit-notice-slot').getAttribute('role'),
    ).toBe('status')
    expect(save().textContent?.trim()).toBe(HILOS_CONTACTS_BLOCK_EDIT_COPY.save)
    expect(save().type).toBe('submit')
    expect(save().getAttribute('form')).toBe('contacts-block-edit-form')
    expect(element('contacts-block-edit-cancel').textContent?.trim()).toBe(
      HILOS_CONTACTS_BLOCK_EDIT_COPY.cancel,
    )
  })

  it('takes an untouched description from the other side and toasts the server sentence', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'Mine')
    h.incoming({ description: 'Foreign line' })
    await nextTick()
    expect(titleField().value).toBe('Mine')
    expect(descriptionField().value).toBe('Foreign line')
    expect(element('contacts-block-edit-notice').textContent).toContain(
      HILOS_ROW_EDIT_COPY.updated,
    )
    expect(document.querySelector('[data-id="conflict-merge"]')).toBeNull()
    submitForm()
    expect(h.writes()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
        data: {
          id: 1,
          title: 'Mine',
          description: 'Foreign line',
          expectedTitle: 'General',
          expectedDescription: 'Foreign line',
        },
        requestId: expect.any(String),
      },
    ])
    h.reply('unrelated')
    await settled()
    expect(h.edit.opened.get()).toBe(true)
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => [message, severity]),
    ).toEqual([['Contact block saved.', 'success']])
    expect(document.activeElement).toBe(h.opener)
  })

  it('treats both sides reaching the same text as nothing to save', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'Shared')
    h.incoming({ title: 'Shared' })
    await nextTick()
    expect(titleField().value).toBe('Shared')
    expect(descriptionField().value).toBe('Main desk')
    expect(
      document.querySelector('[data-id="conflict-accept-mine"]'),
    ).toBeNull()
    expect(save().disabled).toBe(true)
    save().click()
    submitForm()
    await settled()
    expect(h.writes()).toEqual([])
    expect(h.edit.opened.get()).toBe(true)
  })

  it('names both conflicts, and Keep mine sends the draft against the live pair', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'Mine title')
    await setField('contacts-block-edit-description', 'Mine line')
    h.incoming({ title: 'Other', description: 'Elsewhere' })
    await nextTick()
    expect(element('contacts-block-edit-notice').textContent).toContain(
      'Title changed elsewhere to "Other". Description changed elsewhere to "Elsewhere".',
    )
    expect(titleField().value).toBe('Mine title')
    expect(descriptionField().value).toBe('Mine line')
    expect(save().disabled).toBe(true)
    submitForm()
    expect(h.writes()).toEqual([])
    expect(document.querySelector('[data-id="conflict-merge"]')).toBeNull()
    element('conflict-accept-mine').click()
    await nextTick()
    expect(titleField().value).toBe('Mine title')
    expect(descriptionField().value).toBe('Mine line')
    expect(save().disabled).toBe(false)
    submitForm()
    expect(h.writes()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
        data: {
          id: 1,
          title: 'Mine title',
          description: 'Mine line',
          expectedTitle: 'Other',
          expectedDescription: 'Elsewhere',
        },
        requestId: expect.any(String),
      },
    ])
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
  })

  it('sends the live pair after Take theirs', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'Mine title')
    await setField('contacts-block-edit-description', 'Mine line')
    h.incoming({ title: 'Other', description: 'Elsewhere' })
    await nextTick()
    element('conflict-accept-theirs').click()
    await nextTick()
    expect(titleField().value).toBe('Other')
    expect(descriptionField().value).toBe('Elsewhere')
    await setField('contacts-block-edit-title', 'After')
    submitForm()
    expect(h.writes()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
        data: {
          id: 1,
          title: 'After',
          description: 'Elsewhere',
          expectedTitle: 'Other',
          expectedDescription: 'Elsewhere',
        },
        requestId: expect.any(String),
      },
    ])
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
  })

  it('sends a cleared description as null and keeps the field empty', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-description', '')
    expect(descriptionField().value).toBe('')
    submitForm()
    expect(h.writes()[0]?.data).toEqual({
      id: 1,
      title: 'General',
      description: null,
      expectedTitle: 'General',
      expectedDescription: 'Main desk',
    })
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
  })

  it('keeps a deleted block open for copying and blocks Save', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'Draft title')
    await setField('contacts-block-edit-description', 'Draft line')
    const title = titleField()
    h.gone()
    await nextTick()
    expect(h.edit.opened.get()).toBe(true)
    expect(titleField()).toBe(title)
    expect(titleField().value).toBe('Draft title')
    expect(descriptionField().value).toBe('Draft line')
    expect(save().textContent?.trim()).toBe(HILOS_ROW_EDIT_COPY.gone)
    expect(save().disabled).toBe(true)
    expect(element('contacts-block-edit-notice').textContent).toContain(
      HILOS_ROW_EDIT_COPY.deleted,
    )
    titleField().select()
    expect(titleField().selectionStart).toBe(0)
    expect(titleField().selectionEnd).toBe(titleField().value.length)
    save().click()
    submitForm()
    expect(h.writes()).toEqual([])
    element('contacts-block-edit-cancel').click()
    await settled()
    expect(element('modal-confirm').getAttribute('aria-label')).toBe(
      'Discard changes?',
    )
    element('modal-confirm-cancel').click()
    await settled()
    expect(titleField().value).toBe('Draft title')
    expect(h.edit.opened.get()).toBe(true)
  })

  it('keeps the draft and the refusal in the window', async () => {
    const h = harness()
    await h.open()
    const title = titleField()
    await setField('contacts-block-edit-title', 'Refused draft')
    submitForm()
    h.reply(undefined, false)
    await settled()
    expect(titleField()).toBe(title)
    expect(titleField().value).toBe('Refused draft')
    expect(titleField().disabled).toBe(false)
    expect(element('contacts-block-edit-error').textContent).toContain(
      'The block changed. Review it and try again.',
    )
    expect(hilosToasts.toasts.get()).toEqual([])
    expect(h.writes()).toHaveLength(1)
    element('hilos-action-error-details').click()
    await settled()
    const details = Array.from(
      document.querySelectorAll('[role="dialog"]'),
    ).find(
      (dialog) =>
        dialog.getAttribute('aria-label') ===
        HILOS_CONTACTS_BLOCK_EDIT_COPY.refusalTitle,
    )
    expect(details).toBeDefined()
    expect(details?.textContent).toContain('The saved block no longer matches.')
    element('hilos-action-error-close').click()
    await settled()
    expect(titleField()).toBe(title)
    expect(h.edit.opened.get()).toBe(true)
  })

  it('ignores a late reply from an old opening and does not toast it', async () => {
    const h = harness()
    await h.open()
    await setField('contacts-block-edit-title', 'First')
    submitForm()
    const oldId = String(h.writes()[0]?.requestId)
    h.scopes.openPage(HilosPages.CONTACTS)
    await nextTick()
    expect(h.edit.opened.get()).toBe(false)
    h.reply(oldId)
    await settled()
    expect(h.edit.opened.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    h.edit.dispose()
    h.edit.start()
    ingest(h.scopes.page()!, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 1,
              slots: { [CONTACT_BLOCKS_SLOT]: blockFields() },
            },
          ],
        },
        [HILOS_ADMIN_CONTACTS_LIST]: { items: [] },
      },
    })
    await h.open()
    await setField('contacts-block-edit-title', 'Second')
    submitForm()
    h.reply(oldId)
    await settled()
    expect(h.edit.opened.get()).toBe(true)
    expect(titleField().value).toBe('Second')
    expect(hilosToasts.toasts.get()).toEqual([])
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ message, severity }) => [message, severity]),
    ).toEqual([['Contact block saved.', 'success']])
  })

  it('uses one verdict for Enter and Save, including a save already in flight', async () => {
    const h = harness()
    await h.open()
    expect(save().disabled).toBe(true)
    save().click()
    submitForm()
    titleField().dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    )
    await settled()
    expect(h.writes()).toEqual([])
    expect(h.edit.opened.get()).toBe(true)

    await setField('contacts-block-edit-title', 'Pending draft')
    const title = titleField()
    submitForm()
    await nextTick()
    expect(h.writes()).toHaveLength(1)
    expect(title.disabled).toBe(true)
    expect(
      element<HTMLButtonElement>('contacts-block-edit-cancel').disabled,
    ).toBe(true)
    save().click()
    submitForm()
    await settled()
    expect(h.writes()).toHaveLength(1)
    expect(h.edit.opened.get()).toBe(true)
    h.reply()
    await settled()
    expect(h.edit.opened.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toHaveLength(1)
  })

  it.each(['viewer', 'takeover'] as const)(
    'lets %s read and copy the draft while Save and Enter send nothing',
    async (mode) => {
      const h = harness(mode)
      await h.open()
      expect(h.edit.opened.get()).toBe(true)
      await setField('contacts-block-edit-title', 'Copy this draft')
      h.incoming({ title: 'Other draft' })
      await nextTick()
      element('conflict-accept-theirs').click()
      await nextTick()
      expect(titleField().value).toBe('Other draft')
      await setField('contacts-block-edit-title', 'Copy this draft')
      expect(titleField().disabled).toBe(false)
      expect(titleField().readOnly).toBe(false)
      titleField().select()
      expect(titleField().selectionStart).toBe(0)
      expect(titleField().selectionEnd).toBe(titleField().value.length)
      expect(save().disabled).toBe(true)
      expect(save().getAttribute('aria-describedby')).toBe(
        mode === 'viewer'
          ? HILOS_VIEW_MODE_STRIP_TEXT_ID
          : HILOS_IMPERSONATION_STRIP_TEXT_ID,
      )
      save().click()
      h.view
        .getComponent(LoadingButton)
        .vm.$emit('click', new MouseEvent('click'))
      h.view.getComponent(ConflictActions).vm.$emit('save')
      submitForm()
      await settled()
      expect(h.writes()).toEqual([])
      expect(titleField().value).toBe('Copy this draft')
      expect(h.edit.opened.get()).toBe(true)
    },
  )
})
