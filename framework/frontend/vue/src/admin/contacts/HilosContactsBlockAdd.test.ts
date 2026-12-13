import { flushPromises, mount } from '@vue/test-utils'
import {
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  createHilosContactsBlockAdd,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  DEFAULT_SPINNER_DELAY_MS,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  ScopeManager,
  createSignal,
  hilosToasts,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'

import {
  hilosAdminViewModeKey,
  hilosTakeoverViewOnlyKey,
} from '../../hilosAdminViewMode.js'
import HilosActionError from '../../HilosActionError.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import HilosContactsBlockAdd from './HilosContactsBlockAdd.vue'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
  vi.useRealTimers()
})

/** Real lifecycle, tracked runner and modal primitives; only the socket is scripted. */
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
  const actions = new ActionLifecycle(connection)
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.CONTACTS)
  const loading = createSignal(false)
  const add = createHilosContactsBlockAdd({ scopes, actions }, loading)
  connection.connect()
  listeners.get('open')?.({})
  add.start()

  const opener = document.createElement('button')
  opener.textContent = 'Add block'
  opener.onclick = () => add.open()
  document.body.append(opener)

  const view = mount(HilosContactsBlockAdd, {
    props: { add },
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
    add.dispose()
    connection.close()
    opener.remove()
  })

  return {
    add,
    loading,
    scopes,
    sent,
    view,
    opener,
    async open() {
      opener.focus()
      opener.click()
      await settled()
    },
    reply(
      requestId = String(sent.at(-1)?.requestId),
      success = true,
      message: string | null = 'Contact block added.',
      refusal = {
        reason: 'Block title cannot be empty.',
        errorType: 'ValidationException',
        errorDetail: 'Title failed server validation.',
      },
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_BLOCK_ADD_ACTION,
            ...(success ? (message === null ? {} : { message }) : refusal),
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
  return element('contacts-admin-block-add-title')
}

function descriptionField(): HTMLInputElement {
  return element('contacts-admin-block-add-description')
}

function save(): HTMLButtonElement {
  return element('contacts-admin-block-add-submit')
}

function cancel(): HTMLButtonElement {
  return element('contacts-admin-block-add-cancel')
}

async function setInput(input: HTMLInputElement, value: string): Promise<void> {
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

function submit(): void {
  titleField().form!.dispatchEvent(
    new Event('submit', { bubbles: true, cancelable: true }),
  )
}

function pressEnter(input: HTMLInputElement): void {
  input.dispatchEvent(
    new KeyboardEvent('keydown', {
      key: 'Enter',
      bubbles: true,
      cancelable: true,
    }),
  )
}

async function settled(): Promise<void> {
  await flushPromises()
  await nextTick()
}

describe('HilosContactsBlockAdd', () => {
  it('mounts the named modal and two labeled single-line inputs with autofocus, description hint, Tab trap, and permanent refusal slot', async () => {
    const h = harness()
    await h.open()

    expect(h.view.findComponent(HilosModal).exists()).toBe(true)
    expect(h.view.findComponent(HilosActionError).exists()).toBe(true)
    expect(h.view.findComponent(LoadingButton).exists()).toBe(true)

    const modal = element('modal')
    expect(modal.getAttribute('role')).toBe('dialog')
    expect(modal.getAttribute('aria-modal')).toBe('true')
    expect(modal.getAttribute('aria-label')).toBe('Add block')
    expect(modal.querySelectorAll('input[type="text"]')).toHaveLength(2)
    expect(modal.querySelectorAll('textarea, select')).toHaveLength(0)

    expect(
      modal
        .querySelector(`label[for="${titleField().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Title')
    expect(titleField().hasAttribute('maxlength')).toBe(false)
    expect(document.activeElement).toBe(titleField())

    expect(
      modal
        .querySelector(`label[for="${descriptionField().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Description')
    expect(descriptionField().hasAttribute('maxlength')).toBe(false)
    const hintId = descriptionField().getAttribute('aria-describedby')
    expect(hintId).toBe('contacts-admin-block-add-description-hint')
    expect(modal.querySelector(`#${hintId}`)?.textContent?.trim()).toBe(
      'Optional single line shown under the heading.',
    )

    element('modal-close').focus()
    element('modal-close').dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Tab',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      }),
    )
    expect(document.activeElement).toBe(cancel())
    cancel().dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Tab',
        bubbles: true,
        cancelable: true,
      }),
    )
    expect(document.activeElement).toBe(element('modal-close'))

    expect(save().textContent?.trim()).toBe('Save')
    expect(save().type).toBe('submit')
    expect(save().form).toBe(titleField().form)
    expect(save().form).toBe(descriptionField().form)
    expect(save().disabled).toBe(true)

    expect(element('hilos-action-error-slot').getAttribute('role')).toBe(
      'alert',
    )
    expect(element('hilos-action-error-slot').getAttribute('aria-live')).toBe(
      'assertive',
    )
    expect(element('hilos-action-error-idle').getAttribute('aria-hidden')).toBe(
      'true',
    )
  })

  it.each(['', ' ', '\t  '])(
    'disables Save and blocks click, Enter, and programmatic submit for blank title %j',
    async (value) => {
      const h = harness()
      await h.open()
      await setInput(titleField(), value)
      await setInput(descriptionField(), 'Helper text')

      expect(save().disabled).toBe(true)
      save().click()
      pressEnter(titleField())
      pressEnter(descriptionField())
      submit()
      await settled()

      expect(h.sent).toEqual([])
      expect(h.add.openState.get()).toBe(true)
      expect(titleField().value).toBe(value)
      expect(descriptionField().value).toBe('Helper text')
    },
  )

  it('submits title and description, closes and toasts only on action_success, and returns focus', async () => {
    const h = harness()
    await h.open()
    await setInput(titleField(), 'Support')
    await setInput(descriptionField(), 'Direct lines for the team.')

    save().click()
    submit()
    expect(h.sent).toEqual([
      {
        type: 'action',
        action: 'hilos_contacts_block_add',
        data: {
          title: 'Support',
          description: 'Direct lines for the team.',
        },
        requestId: expect.any(String),
      },
    ])
    expect(h.add.openState.get()).toBe(true)

    // Unrelated action_success must not close the dialog or push a toast.
    h.reply('unrelated-request')
    await settled()
    expect(h.add.openState.get()).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])

    h.reply()
    await settled()
    expect(
      document.querySelector('[data-id="contacts-admin-block-add"]'),
    ).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact block added.']])
    expect(h.sent).toHaveLength(1)
    expect(document.activeElement).toBe(h.opener)

    // Reopening starts with a cleared draft.
    await h.open()
    expect(titleField().value).toBe('')
    expect(descriptionField().value).toBe('')
    expect(save().disabled).toBe(true)
  })

  it('submits null description when empty and sends over-limit inputs without client maxlength truncation', async () => {
    const h = harness()
    await h.open()
    await setInput(titleField(), 'General')

    save().click()
    expect(h.sent[0]).toEqual({
      type: 'action',
      action: 'hilos_contacts_block_add',
      data: {
        title: 'General',
        description: null,
      },
      requestId: expect.any(String),
    })
    h.reply()
    await settled()

    await h.open()
    const longTitle = 'A'.repeat(260)
    const longDescription = 'B'.repeat(520)
    await setInput(titleField(), longTitle)
    await setInput(descriptionField(), longDescription)
    expect(titleField().value).toBe(longTitle)
    expect(descriptionField().value).toBe(longDescription)

    save().click()
    expect(h.sent[1]).toEqual({
      type: 'action',
      action: 'hilos_contacts_block_add',
      data: {
        title: longTitle,
        description: longDescription,
      },
      requestId: expect.any(String),
    })
  })

  it('locks inputs, Cancel, and every close immediately while saving, with one spinner delay and no field remount', async () => {
    vi.useFakeTimers()
    const h = harness()
    await h.open()
    await setInput(titleField(), 'Operations')
    await setInput(descriptionField(), 'On-call lines')

    const titleInput = titleField()
    const descriptionInput = descriptionField()
    const button = save()
    button.focus()
    button.click()
    await nextTick()

    expect(button.getAttribute('aria-busy')).toBe('true')
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(button.disabled).toBe(false)
    expect(document.activeElement).toBe(button)
    expect(titleInput.disabled).toBe(true)
    expect(descriptionInput.disabled).toBe(true)
    expect(titleInput.closest('fieldset')?.disabled).toBe(true)
    expect(cancel().disabled).toBe(true)
    expect(element<HTMLButtonElement>('modal-close').disabled).toBe(true)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()

    button.click()
    submit()
    titleInput.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    element('modal').click()
    element('modal-close').click()
    cancel().click()
    h.add.setTitle('Changed')
    h.add.setDescription('Changed description')
    await nextTick()

    expect(h.sent).toHaveLength(1)
    expect(h.add.title.get()).toBe('Operations')
    expect(h.add.description.get()).toBe('On-call lines')
    expect(titleField()).toBe(titleInput)
    expect(descriptionField()).toBe(descriptionInput)
    expect(titleInput.value).toBe('Operations')
    expect(descriptionInput.value).toBe('On-call lines')
    expect(document.querySelector('[data-id="modal-confirm"]')).toBeNull()

    await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()
    await vi.advanceTimersByTimeAsync(1)
    expect(element('loading-button-spinner')).toBeTruthy()
    expect(titleField()).toBe(titleInput)

    h.reply(undefined, false)
    await settled()
    expect(titleField()).toBe(titleInput)
    expect(descriptionField()).toBe(descriptionInput)
    expect(titleInput.disabled).toBe(false)
    expect(descriptionInput.disabled).toBe(false)
    expect(cancel().disabled).toBe(false)
    expect(button.hasAttribute('aria-busy')).toBe(false)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()
  })

  it('keeps the modal open and both drafts on action_error with server refusal text and details modal, then retries', async () => {
    const h = harness()
    await h.open()
    const slot = element('hilos-action-error-slot')
    const titleInput = titleField()
    const descriptionInput = descriptionField()
    await setInput(titleInput, 'Press')
    await setInput(descriptionInput, 'Media desk')

    submit()
    h.reply(undefined, false, null, {
      reason: 'Title must be 255 characters or fewer.',
      errorType: 'ValidationException',
      errorDetail: 'Title length exceeded 255 characters.',
    })
    await settled()

    expect(h.add.openState.get()).toBe(true)
    expect(titleField()).toBe(titleInput)
    expect(descriptionField()).toBe(descriptionInput)
    expect(titleField().value).toBe('Press')
    expect(descriptionField().value).toBe('Media desk')
    expect(element('hilos-action-error-slot')).toBe(slot)
    expect(element('contacts-admin-block-add-error').textContent).toContain(
      'Title must be 255 characters or fewer.',
    )
    expect(element('hilos-action-error-type').textContent).toBe(
      'ValidationException',
    )
    expect(save().disabled).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    element('hilos-action-error-details').focus()
    element('hilos-action-error-details').click()
    await settled()
    const details = Array.from(
      document.querySelectorAll('[role="dialog"]'),
    ).find(
      (dialog) =>
        dialog.getAttribute('aria-label') === "Couldn't add the block",
    )
    expect(details).toBeDefined()
    expect(details?.textContent).toContain(
      'Title length exceeded 255 characters.',
    )
    expect(document.activeElement).toBe(details)

    element('hilos-action-error-close').click()
    await settled()
    expect(titleField()).toBe(titleInput)
    expect(document.activeElement).toBe(element('hilos-action-error-details'))

    submit()
    h.reply()
    await settled()
    expect(h.sent).toHaveLength(2)
    expect(h.add.openState.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toHaveLength(1)
  })

  it.each([null, ''])(
    'stays silent on action_success with empty message %j and opens clean next time',
    async (message) => {
      const h = harness()
      await h.open()
      await setInput(titleField(), 'Project')
      submit()
      h.reply(undefined, true, message)
      await settled()

      expect(h.add.openState.get()).toBe(false)
      expect(hilosToasts.toasts.get()).toEqual([])

      await h.open()
      expect(titleField().value).toBe('')
      expect(descriptionField().value).toBe('')
      expect(save().disabled).toBe(true)
      expect(
        document.querySelector('[data-id="hilos-action-error"]'),
      ).toBeNull()
    },
  )

  it('closes clean Cancel immediately and requires discard confirmation when title or description is dirty', async () => {
    const h = harness()
    await h.open()
    cancel().click()
    await settled()
    expect(h.add.openState.get()).toBe(false)
    expect(document.querySelector('[data-id="modal-confirm"]')).toBeNull()
    expect(document.activeElement).toBe(h.opener)

    // Dirty via title alone.
    await h.open()
    await setInput(titleField(), 'Draft title')
    cancel().click()
    await settled()
    const confirm = element('modal-confirm')
    expect(confirm.getAttribute('role')).toBe('alertdialog')
    expect(confirm.getAttribute('aria-label')).toBe('Discard changes?')
    expect(document.activeElement).toBe(confirm)

    element('modal-confirm-cancel').click()
    await settled()
    expect(document.activeElement).toBe(titleField())
    expect(titleField().value).toBe('Draft title')

    titleField().dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Escape',
        bubbles: true,
        cancelable: true,
      }),
    )
    await settled()
    expect(element('modal-confirm')).toBeTruthy()
    element('modal-confirm-discard').click()
    await settled()
    expect(h.add.openState.get()).toBe(false)
    expect(document.activeElement).toBe(h.opener)
    expect(h.sent).toEqual([])

    // Dirty via description alone.
    await h.open()
    expect(titleField().value).toBe('')
    await setInput(descriptionField(), 'Only a description')
    cancel().click()
    await settled()
    expect(element('modal-confirm')).toBeTruthy()
    element('modal-confirm-discard').click()
    await settled()
    expect(h.add.openState.get()).toBe(false)
    expect(document.activeElement).toBe(h.opener)

    // Reopening does not restore a discarded draft.
    await h.open()
    expect(titleField().value).toBe('')
    expect(descriptionField().value).toBe('')
    expect(save().disabled).toBe(true)
  })

  it.each(['viewer', 'takeover'] as const)(
    'lets %s open, type, select for copy, and Cancel while disabling Save and blocking submission',
    async (mode) => {
      const h = harness(mode)
      await h.open()
      await setInput(titleField(), 'Support')
      await setInput(descriptionField(), 'Copy this note')

      expect(titleField().disabled).toBe(false)
      expect(titleField().readOnly).toBe(false)
      expect(descriptionField().disabled).toBe(false)
      expect(descriptionField().readOnly).toBe(false)

      titleField().select()
      expect(
        titleField().value.slice(
          titleField().selectionStart ?? 0,
          titleField().selectionEnd ?? 0,
        ),
      ).toBe('Support')
      expect(
        titleField().dispatchEvent(
          new Event('copy', { bubbles: true, cancelable: true }),
        ),
      ).toBe(true)

      descriptionField().select()
      expect(
        descriptionField().value.slice(
          descriptionField().selectionStart ?? 0,
          descriptionField().selectionEnd ?? 0,
        ),
      ).toBe('Copy this note')
      expect(
        descriptionField().dispatchEvent(
          new Event('copy', { bubbles: true, cancelable: true }),
        ),
      ).toBe(true)

      expect(save().disabled).toBe(true)
      expect(save().getAttribute('aria-describedby')).toBe(
        mode === 'viewer'
          ? HILOS_VIEW_MODE_STRIP_TEXT_ID
          : HILOS_IMPERSONATION_STRIP_TEXT_ID,
      )
      save().click()
      pressEnter(titleField())
      pressEnter(descriptionField())
      submit()
      await settled()
      expect(h.sent).toEqual([])

      expect(cancel().disabled).toBe(false)
      cancel().click()
      await settled()
      expect(element('modal-confirm')).toBeTruthy()
      element('modal-confirm-discard').click()
      await settled()
      expect(h.add.openState.get()).toBe(false)
    },
  )

  it.each([true, false])(
    'isolates a late reply (success=%s) after a page scope change while a new modal is saving',
    async (success) => {
      const h = harness()
      await h.open()
      await setInput(titleField(), 'Old block')
      submit()
      const oldId = String(h.sent[0].requestId)

      h.scopes.openPage(HilosPages.CONTACTS)
      await settled()
      expect(
        document.querySelector('[data-id="contacts-admin-block-add"]'),
      ).toBeNull()

      await h.open()
      await setInput(titleField(), 'New block')
      expect(save().hasAttribute('aria-busy')).toBe(false)
      expect(save().disabled).toBe(false)
      submit()
      await nextTick()
      expect(h.sent).toHaveLength(2)
      expect(h.sent[1].data).toEqual({
        title: 'New block',
        description: null,
      })

      const titleInput = titleField()
      h.reply(oldId, success)
      await settled()
      expect(titleField()).toBe(titleInput)
      expect(titleField().value).toBe('New block')
      expect(save().getAttribute('aria-busy')).toBe('true')
      expect(h.add.saving.get()).toBe(true)
      expect(
        document.querySelector('[data-id="hilos-action-error"]'),
      ).toBeNull()

      h.reply()
      await settled()
      expect(h.add.openState.get()).toBe(false)
    },
  )

  it('clears a previous refusal synchronously when reopening the modal', async () => {
    const h = harness()
    await h.open()
    await setInput(titleField(), 'First attempt')
    submit()
    const oldId = String(h.sent[0].requestId)

    // Case 1: refusal arrives after scope change and before reopen.
    h.scopes.openPage(HilosPages.CONTACTS)
    await settled()
    h.reply(oldId, false)
    await settled()

    await h.open()
    expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()

    // Case 2: refusal arrives in open modal, then user discards and reopens.
    await setInput(titleField(), 'Second attempt')
    submit()
    h.reply(undefined, false)
    await settled()
    expect(element('hilos-action-error')).toBeTruthy()

    cancel().click()
    await settled()
    element('modal-confirm-discard').click()
    await settled()

    await h.open()
    expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()
    expect(titleField().value).toBe('')
    expect(descriptionField().value).toBe('')
  })
})
