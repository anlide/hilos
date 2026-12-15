import { flushPromises, mount } from '@vue/test-utils'
import {
  createHilosContactAdd,
  createHilosContactEdit,
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
  type HilosAdminContactBlock,
  type HilosAdminContactItem,
  type HilosAdminContactsState,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  bindAdminAccess,
  createSignal,
  DEFAULT_SPINNER_DELAY_MS,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  hilosToasts,
  ScopeManager,
  USER_ENTITY_TYPE,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'

import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import {
  hilosAdminViewModeKey,
  hilosTakeoverViewOnlyKey,
} from '../../hilosAdminViewMode.js'
import { useSignal } from '../../useSignal.js'
import HilosContactModal from './HilosContactModal.vue'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
  vi.useRealTimers()
})

const CONTACT_TYPES: readonly HilosContactTypeOption[] = [
  {
    key: 'email',
    label: 'Email',
    icon: 'bi-envelope',
    hint: 'Email address, e.g. support@example.com',
  },
  {
    key: 'phone',
    label: 'Phone',
    icon: 'bi-telephone',
    hint: 'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
  },
  {
    key: 'website',
    label: 'Website',
    icon: 'bi-globe',
    hint: 'Full https:// address, e.g. https://example.com',
  },
  {
    key: 'telegram',
    label: 'Telegram',
    icon: 'bi-telegram',
    hint: 'Username or t.me link, e.g. @username or t.me/username',
  },
  {
    key: 'linkedin',
    label: 'LinkedIn',
    icon: 'bi-linkedin',
    hint: 'Full https://linkedin.com/in/... or /company/... URL',
  },
  {
    key: 'github',
    label: 'GitHub',
    icon: 'bi-github',
    hint: 'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
  },
]

function makeBlock(id: number, title: string): HilosAdminContactBlock {
  return {
    id,
    title,
    description: null,
    position: id,
    contacts: [],
  }
}

function makeState(
  overrides: Partial<HilosAdminContactsState> = {},
): HilosAdminContactsState {
  return {
    loading: false,
    introLine: '',
    blocks: [makeBlock(1, 'General'), makeBlock(2, 'Project')],
    contactTypes: CONTACT_TYPES,
    ...overrides,
  }
}

/** Real lifecycle, tracked runner, and modal primitives; only the socket and page state are scripted. */
function harness(
  mode: 'admin' | 'viewer' | 'takeover' = 'admin',
  initialState: HilosAdminContactsState = makeState(),
) {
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
  const user = { type: USER_ENTITY_TYPE, id: 1 }
  scopes.session.entities.upsert(user, { admin: mode !== 'viewer' })
  scopes.session.data.set('currentUser', user)
  scopes.session.data.set('adminViewMode', mode === 'viewer')
  const unbindAccess = bindAdminAccess(scopes)
  const state = createSignal<HilosAdminContactsState>(initialState)
  const context = { scopes, actions }
  const add = createHilosContactAdd(context, state)
  const edit = createHilosContactEdit(context, state)
  connection.connect()
  listeners.get('open')?.({})
  add.start()
  edit.start()

  const opener = document.createElement('button')
  opener.type = 'button'
  opener.textContent = 'Add contact'
  document.body.append(opener)

  const Host = defineComponent({
    setup() {
      const current = useSignal(state)
      return () =>
        h(HilosContactModal, {
          add,
          edit,
          blocks: current.value.blocks,
          contactTypes: current.value.contactTypes,
        })
    },
  })

  const view = mount(Host, {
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
    edit.dispose()
    unbindAccess()
    connection.close()
    opener.remove()
  })

  return {
    add,
    edit,
    state,
    scopes,
    sent,
    view,
    opener,
    async open(blockId = 2) {
      opener.onclick = () => add.open(blockId)
      opener.focus()
      opener.click()
      await settled()
    },
    async openEdit() {
      opener.onclick = () => edit.open(10)
      opener.focus()
      opener.click()
      await settled()
    },
    reply(
      requestId = String(sent.at(-1)?.requestId),
      success = true,
      message: string | null = 'Contact added.',
      reason = 'Enter a valid email address.',
    ) {
      const request = sent.find((frame) => frame.requestId === requestId)
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: request?.action ?? HILOS_CONTACT_ADD_ACTION,
            ...(success
              ? message === null
                ? {}
                : { message }
              : {
                  reason,
                  errorType: 'ValidationException',
                  errorDetail: reason,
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

function typeSelect(): HTMLSelectElement {
  return element('hilos-contact-modal-type')
}

function valueInput(): HTMLInputElement {
  return element('hilos-contact-modal-value')
}

function valueHint(): HTMLElement {
  return element('hilos-contact-modal-value-hint')
}

function valueIcon(): HTMLElement {
  return element('hilos-contact-modal-value-icon')
}

function labelInput(): HTMLInputElement {
  return element('hilos-contact-modal-label')
}

function blockSelect(): HTMLSelectElement {
  return element('hilos-contact-modal-block')
}

function submitButton(): HTMLButtonElement {
  return element('hilos-contact-modal-submit')
}

function cancelButton(): HTMLButtonElement {
  return element('hilos-contact-modal-cancel')
}

async function selectType(key: string): Promise<void> {
  typeSelect().value = key
  typeSelect().dispatchEvent(new Event('change', { bubbles: true }))
  await nextTick()
}

async function setValue(value: string): Promise<void> {
  valueInput().value = value
  valueInput().dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

async function setLabel(value: string): Promise<void> {
  labelInput().value = value
  labelInput().dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

async function selectBlock(id: number): Promise<void> {
  blockSelect().value = String(id)
  blockSelect().dispatchEvent(new Event('change', { bubbles: true }))
  await nextTick()
}

function submitForm(): void {
  valueInput().form!.dispatchEvent(
    new Event('submit', { bubbles: true, cancelable: true }),
  )
}

async function settled(): Promise<void> {
  await flushPromises()
  await nextTick()
}

describe('HilosContactModal', () => {
  it('mounts a named modal with all four labeled fields, autofocus on Type, preselected block, and permanent refusal slot', async () => {
    const h = harness()
    await h.open(2)

    expect(h.view.findComponent(HilosModal).exists()).toBe(true)
    expect(h.view.findComponent(HilosActionError).exists()).toBe(true)
    expect(h.view.findComponent(HilosEditNotice).exists()).toBe(true)
    expect(h.view.findComponent(LoadingButton).exists()).toBe(true)

    const modal = element('modal')
    expect(modal.getAttribute('role')).toBe('dialog')
    expect(modal.getAttribute('aria-modal')).toBe('true')
    expect(modal.getAttribute('aria-label')).toBe('Add contact')

    // Exactly two selects (Type, Block), two text inputs (Value, Label), and no visible checkbox.
    expect(modal.querySelectorAll('select')).toHaveLength(2)
    expect(modal.querySelectorAll('input')).toHaveLength(2)
    expect(modal.querySelectorAll('input[type="checkbox"]')).toHaveLength(0)

    expect(
      modal
        .querySelector(`label[for="${typeSelect().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Type')
    expect(
      modal
        .querySelector(`label[for="${valueInput().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Value')
    expect(
      modal
        .querySelector(`label[for="${labelInput().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Label')
    expect(
      modal
        .querySelector(`label[for="${blockSelect().id}"]`)
        ?.textContent?.trim(),
    ).toBe('Block')

    // All 6 closed contact types in server order, default email, autofocus on Type.
    expect(
      Array.from(typeSelect().options).map((option) => [
        option.value,
        option.textContent?.trim(),
      ]),
    ).toEqual([
      ['email', 'Email'],
      ['phone', 'Phone'],
      ['website', 'Website'],
      ['telegram', 'Telegram'],
      ['linkedin', 'LinkedIn'],
      ['github', 'GitHub'],
    ])
    expect(typeSelect().value).toBe('email')
    expect(typeSelect().hasAttribute('data-autofocus')).toBe(true)
    expect(document.activeElement).toBe(typeSelect())

    // No HTML5 format or required validation; server owns all format checks.
    expect(valueInput().type).toBe('text')
    expect(valueInput().required).toBe(false)
    expect(labelInput().type).toBe('text')
    expect(labelInput().required).toBe(false)

    // Preselected block matches the block passed to open().
    expect(
      Array.from(blockSelect().options).map((option) => [
        option.value,
        option.textContent?.trim(),
      ]),
    ).toEqual([
      ['1', 'General'],
      ['2', 'Project'],
    ])
    expect(blockSelect().value).toBe('2')

    // Submit button associates with the form and starts disabled for blank value.
    expect(submitButton().textContent?.trim()).toBe('Add contact')
    expect(submitButton().type).toBe('submit')
    expect(submitButton().form).toBe(valueInput().form)
    expect(submitButton().disabled).toBe(true)

    // Permanent refusal slot and idle twin reserve room before any refusal.
    expect(element('hilos-action-error-slot').getAttribute('role')).toBe(
      'alert',
    )
    expect(element('hilos-action-error-slot').getAttribute('aria-live')).toBe(
      'assertive',
    )
    expect(element('hilos-action-error-idle').getAttribute('aria-hidden')).toBe(
      'true',
    )

    // Focus trap cycles cleanly between first and last focusable controls.
    element('modal-close').focus()
    element('modal-close').dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Tab',
        shiftKey: true,
        bubbles: true,
        cancelable: true,
      }),
    )
    expect(document.activeElement).toBe(cancelButton())
    cancelButton().dispatchEvent(
      new KeyboardEvent('keydown', {
        key: 'Tab',
        bubbles: true,
        cancelable: true,
      }),
    )
    expect(document.activeElement).toBe(element('modal-close'))
  })

  it('updates the decorative icon and describedby format hint live when Type changes', async () => {
    const h = harness()
    await h.open(1)

    expect(valueIcon().getAttribute('aria-hidden')).toBe('true')
    expect(valueIcon().classList.contains('bi-envelope')).toBe(true)
    expect(valueInput().getAttribute('aria-describedby')).toBe(valueHint().id)
    expect(valueHint().textContent?.trim()).toBe(
      'Email address, e.g. support@example.com',
    )

    await selectType('github')
    expect(valueIcon().getAttribute('aria-hidden')).toBe('true')
    expect(valueIcon().classList.contains('bi-github')).toBe(true)
    expect(valueIcon().classList.contains('bi-envelope')).toBe(false)
    expect(valueInput().getAttribute('aria-describedby')).toBe(valueHint().id)
    expect(valueHint().textContent?.trim()).toBe(
      'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
    )

    await selectType('phone')
    expect(valueIcon().classList.contains('bi-telephone')).toBe(true)
    expect(valueHint().textContent?.trim()).toBe(
      'Phone number with 8 to 15 digits, e.g. +1 555 123 4567',
    )
  })

  it('allows an empty label with its describedby hint and dispatches null label on submit', async () => {
    const h = harness()
    await h.open(1)

    const labelHintId = labelInput().getAttribute('aria-describedby')
    expect(labelHintId).toBeTruthy()
    expect(document.getElementById(labelHintId!)?.textContent?.trim()).toBe(
      'Optional. If left empty, the value itself is shown as the link.',
    )

    await selectType('website')
    await setValue('https://example.com')
    submitForm()

    expect(h.sent).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACT_ADD_ACTION,
        data: {
          blockId: 1,
          type: 'website',
          label: null,
          value: 'https://example.com',
        },
        requestId: expect.any(String),
      },
    ])

    // Unrelated reply does not close the modal.
    h.reply('unrelated-request')
    await settled()
    expect(h.add.openState.get()).toBe(true)

    h.reply()
    await settled()
    expect(document.querySelector('[data-id="hilos-contact-modal"]')).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact added.']])
    expect(document.activeElement).toBe(h.opener)
  })

  it.each(['', ' ', '\t   '])(
    'keeps Add contact disabled and blocks form submit for blank value %j',
    async (blank) => {
      const h = harness()
      await h.open(1)
      await setValue(blank)
      expect(submitButton().disabled).toBe(true)
      submitButton().click()
      submitForm()
      await settled()
      expect(h.sent).toEqual([])
      expect(h.add.openState.get()).toBe(true)
      expect(valueInput().value).toBe(blank)
    },
  )

  it('keeps server refusal beside the form without a toast, preserves draft and selected type, and retries cleanly', async () => {
    const h = harness()
    await h.open(2)
    const slot = element('hilos-action-error-slot')
    const inputEl = valueInput()
    const typeEl = typeSelect()

    await selectType('email')
    await setLabel('Support')
    await setValue('not-an-email')
    submitForm()
    h.reply(undefined, false, null, 'Enter a valid email address.')
    await settled()

    expect(valueInput()).toBe(inputEl)
    expect(typeSelect()).toBe(typeEl)
    expect(h.add.openState.get()).toBe(true)
    expect(typeSelect().value).toBe('email')
    expect(labelInput().value).toBe('Support')
    expect(valueInput().value).toBe('not-an-email')
    expect(blockSelect().value).toBe('2')
    expect(element('hilos-action-error-slot')).toBe(slot)
    expect(element('hilos-contact-modal-error').textContent).toContain(
      'Enter a valid email address.',
    )
    expect(hilosToasts.toasts.get()).toEqual([])
    expect(submitButton().disabled).toBe(false)

    element('hilos-action-error-details').focus()
    element('hilos-action-error-details').click()
    await settled()
    const details = Array.from(
      document.querySelectorAll('[role="dialog"]'),
    ).find(
      (dialog) =>
        dialog.getAttribute('aria-label') === "Couldn't add the contact",
    )
    expect(details).toBeDefined()
    expect(details?.textContent).toContain('Enter a valid email address.')
    element('hilos-action-error-close').click()
    await settled()
    expect(document.activeElement).toBe(element('hilos-action-error-details'))

    await setValue('support@example.com')
    submitButton().click()
    h.reply()
    await settled()
    expect(h.sent).toHaveLength(2)
    expect(h.sent[1]!.data).toEqual({
      blockId: 2,
      type: 'email',
      label: 'Support',
      value: 'support@example.com',
    })
    expect(h.add.openState.get()).toBe(false)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['success', 'Contact added.']])
  })

  it('closes immediately when clean and opens Discard changes confirmation when dirty', async () => {
    const h = harness()
    await h.open(1)

    cancelButton().click()
    await settled()
    expect(h.add.openState.get()).toBe(false)
    expect(document.querySelector('[data-id="modal-confirm"]')).toBeNull()
    expect(document.activeElement).toBe(h.opener)

    await h.open(1)
    await setValue('support@example.com')
    cancelButton().click()
    await settled()

    const confirm = element('modal-confirm')
    expect(confirm.getAttribute('role')).toBe('alertdialog')
    expect(confirm.getAttribute('aria-label')).toBe('Discard changes?')
    expect(document.activeElement).toBe(confirm)

    element('modal-confirm-cancel').click()
    await settled()
    expect(h.add.openState.get()).toBe(true)
    expect(valueInput().value).toBe('support@example.com')

    valueInput().dispatchEvent(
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

    // Reopening starts clean without the discarded draft or any prior refusal.
    await h.open(1)
    expect(valueInput().value).toBe('')
    expect(labelInput().value).toBe('')
    expect(submitButton().disabled).toBe(true)
    expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()
  })

  it('keeps the draft with a disabled Deleted block option when the selected block disappears and unlocks on another live block', async () => {
    const h = harness()
    await h.open(1)
    await selectType('github')
    await setLabel('Framework')
    await setValue('hilos-dev/hilos')
    expect(submitButton().disabled).toBe(false)

    // Another administrator deletes block 1 while the modal stays open.
    h.state.set(makeState({ blocks: [makeBlock(2, 'Project')] }))
    await settled()

    expect(h.add.openState.get()).toBe(true)
    expect(typeSelect().value).toBe('github')
    expect(labelInput().value).toBe('Framework')
    expect(valueInput().value).toBe('hilos-dev/hilos')
    expect(blockSelect().value).toBe('1')

    const deletedOption = element<HTMLOptionElement>(
      'hilos-contact-modal-deleted-block',
    )
    expect(deletedOption.disabled).toBe(true)
    expect(deletedOption.textContent?.trim()).toBe('Deleted block')
    expect(
      element('hilos-contact-modal-block-notice-slot').getAttribute('role'),
    ).toBe('status')
    expect(
      element('hilos-contact-modal-block-notice-slot').getAttribute(
        'aria-live',
      ),
    ).toBe('polite')
    expect(element('hilos-contact-modal-block-notice').textContent).toContain(
      'The selected block was deleted. Choose another block to add this contact.',
    )

    expect(submitButton().disabled).toBe(true)
    submitForm()
    await settled()
    expect(h.sent).toEqual([])

    // Switching to another live block removes Deleted block, clears the notice, and unlocks submission.
    await selectBlock(2)
    await settled()
    expect(
      document.querySelector('[data-id="hilos-contact-modal-deleted-block"]'),
    ).toBeNull()
    expect(
      document.querySelector('[data-id="hilos-contact-modal-block-notice"]'),
    ).toBeNull()
    expect(blockSelect().value).toBe('2')
    expect(submitButton().disabled).toBe(false)

    submitForm()
    expect(h.sent).toHaveLength(1)
    expect(h.sent[0]!.data).toEqual({
      blockId: 2,
      type: 'github',
      label: 'Framework',
      value: 'hilos-dev/hilos',
    })
    h.reply()
    await settled()
    expect(h.add.openState.get()).toBe(false)
  })

  it('locks body fields without remounting, blocks close and repeat submit while saving, and delays the spinner', async () => {
    vi.useFakeTimers()
    const h = harness()
    await h.open(1)
    await setValue('support@example.com')

    const inputEl = valueInput()
    const button = submitButton()
    button.focus()
    button.click()
    await nextTick()

    expect(button.getAttribute('aria-busy')).toBe('true')
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(button.disabled).toBe(false)
    expect(document.activeElement).toBe(button)
    expect(inputEl.closest('fieldset')?.disabled).toBe(true)
    expect(typeSelect().closest('fieldset')?.disabled).toBe(true)
    expect(labelInput().closest('fieldset')?.disabled).toBe(true)
    expect(blockSelect().closest('fieldset')?.disabled).toBe(true)
    expect(cancelButton().disabled).toBe(true)
    expect(element<HTMLButtonElement>('modal-close').disabled).toBe(true)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()

    // Repeat submit, Escape, backdrop, close, and draft changes are ignored while busy.
    button.click()
    submitForm()
    inputEl.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    element('modal').click()
    element('modal-close').click()
    cancelButton().click()
    h.add.setValue('mutated@example.com')
    await nextTick()

    expect(h.sent).toHaveLength(1)
    expect(valueInput()).toBe(inputEl)
    expect(inputEl.value).toBe('support@example.com')
    expect(document.querySelector('[data-id="modal-confirm"]')).toBeNull()

    await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()
    await vi.advanceTimersByTimeAsync(1)
    expect(element('loading-button-spinner')).toBeTruthy()
    expect(valueInput()).toBe(inputEl)

    h.reply(undefined, false, null, 'Blocked by server.')
    await settled()
    expect(valueInput()).toBe(inputEl)
    expect(inputEl.closest('fieldset')?.disabled).toBe(false)
    expect(button.hasAttribute('aria-busy')).toBe(false)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()
  })

  it.each(['viewer', 'takeover'] as const)(
    'lets %s inspect and edit fields while disabling submit with strip aria-describedby and blocking Enter submit',
    async (mode) => {
      const h = harness(mode)
      await h.open(1)
      await selectType('phone')
      await setValue('+1 555 123 4567')
      await setLabel('Desk')

      expect(typeSelect().disabled).toBe(false)
      expect(valueInput().disabled).toBe(false)
      expect(labelInput().disabled).toBe(false)
      expect(blockSelect().disabled).toBe(false)
      expect(cancelButton().disabled).toBe(false)

      expect(submitButton().disabled).toBe(true)
      expect(submitButton().getAttribute('aria-describedby')).toBe(
        mode === 'viewer'
          ? HILOS_VIEW_MODE_STRIP_TEXT_ID
          : HILOS_IMPERSONATION_STRIP_TEXT_ID,
      )

      submitButton().click()
      submitForm()
      await settled()
      expect(h.sent).toEqual([])
      expect(h.add.openState.get()).toBe(true)

      cancelButton().click()
      await settled()
      element('modal-confirm-discard').click()
      await settled()
      expect(h.add.openState.get()).toBe(false)
    },
  )

  it.each([true, false])(
    'isolates a stale reply (success=%s) after a scope change while a replacement window is open',
    async (staleSuccess) => {
      const h = harness()
      await h.open(1)
      await setValue('old@example.com')
      submitForm()
      const oldRequestId = String(h.sent[0]!.requestId)

      h.scopes.openPage(HilosPages.CONTACTS)
      await settled()
      expect(
        document.querySelector('[data-id="hilos-contact-modal"]'),
      ).toBeNull()

      await h.open(2)
      await setValue('fresh@example.com')
      expect(submitButton().hasAttribute('aria-busy')).toBe(false)
      expect(submitButton().disabled).toBe(false)
      submitForm()
      await nextTick()

      h.reply(oldRequestId, staleSuccess)
      await settled()
      expect(h.add.openState.get()).toBe(true)
      expect(h.add.saving.get()).toBe(true)
      expect(valueInput().value).toBe('fresh@example.com')
      expect(submitButton().getAttribute('aria-busy')).toBe('true')
      expect(
        document.querySelector('[data-id="hilos-action-error"]'),
      ).toBeNull()

      h.reply()
      await settled()
      expect(h.add.openState.get()).toBe(false)
    },
  )
})

function stateWithContact(
  overrides: Partial<HilosAdminContactItem> = {},
): HilosAdminContactsState {
  const block = makeBlock(1, 'General')
  return makeState({
    blocks: [
      {
        ...block,
        contacts: [
          {
            id: 10,
            blockId: 1,
            type: 'linkedin',
            typeLabel: 'LinkedIn',
            value: 'in/alice',
            label: 'Alice',
            displayText: 'Alice',
            icon: 'bi-linkedin',
            href: 'https://linkedin.com/in/alice',
            position: 1,
            visible: true,
            ...overrides,
          },
        ],
      },
      makeBlock(2, 'Project'),
    ],
  })
}

describe('HilosContactModal editing', () => {
  it('prefills the live contact, focuses Type and updates the hint without changing Value', async () => {
    const h = harness('admin', stateWithContact())
    await h.openEdit()

    expect(element('modal').getAttribute('aria-label')).toBe('Edit contact')
    expect(document.activeElement).toBe(typeSelect())
    expect(typeSelect().value).toBe('linkedin')
    expect(valueInput().value).toBe('in/alice')
    expect(labelInput().value).toBe('Alice')
    expect(blockSelect().value).toBe('1')
    expect(valueIcon().classList.contains('bi-linkedin')).toBe(true)
    expect(valueInput().getAttribute('aria-describedby')).toBe(valueHint().id)
    const notice = element('hilos-contact-modal-block-notice-slot')

    await selectType('github')
    expect(valueInput().value).toBe('in/alice')
    expect(valueHint().textContent).toContain('Owner, owner/repo')
    expect(valueIcon().classList.contains('bi-github')).toBe(true)
    expect(element('hilos-contact-modal-block-notice-slot')).toBe(notice)
  })

  it.each(['admin', 'viewer', 'takeover'] as const)(
    'uses the same verdict for Save and form submit in %s mode',
    async (mode) => {
      const h = harness(mode, stateWithContact())
      await h.openEdit()
      expect(submitButton().textContent?.trim()).toBe('Save')
      expect(submitButton().form).toBe(valueInput().form)
      expect(submitButton().disabled).toBe(true)
      submitForm()
      expect(h.sent).toEqual([])

      await setValue(' ')
      expect(submitButton().disabled).toBe(true)
      submitForm()
      expect(h.sent).toEqual([])
      await setValue('in/bob')

      if (mode !== 'admin') {
        expect(valueInput().disabled).toBe(false)
        expect(valueInput().value).toBe('in/bob')
        expect(cancelButton().disabled).toBe(false)
        expect(submitButton().disabled).toBe(true)
        expect(submitButton().getAttribute('aria-describedby')).toContain(
          mode === 'viewer'
            ? HILOS_VIEW_MODE_STRIP_TEXT_ID
            : HILOS_IMPERSONATION_STRIP_TEXT_ID,
        )
        submitButton().click()
        submitForm()
        expect(h.sent).toEqual([])
        return
      }

      expect(submitButton().disabled).toBe(false)
      submitButton().click()
      submitForm()
      await settled()
      expect(h.sent).toEqual([
        {
          type: 'action',
          action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
          requestId: expect.any(String),
          data: {
            id: 10,
            blockId: 1,
            type: 'linkedin',
            value: 'in/bob',
            label: 'Alice',
            expectedBlockId: 1,
            expectedType: 'linkedin',
            expectedValue: 'in/alice',
            expectedLabel: 'Alice',
          },
        },
      ])
      expect(cancelButton().disabled).toBe(true)
      expect(h.edit.opened.get()).toBe(true)
      h.reply(undefined, true, 'Contact saved.')
      await settled()
      expect(h.edit.opened.get()).toBe(false)
      expect(hilosToasts.toasts.get().map(({ message }) => message)).toEqual([
        'Contact saved.',
      ])
    },
  )

  it('waits for the Save reply without showing a conflict for its normalized label', async () => {
    const h = harness('admin', stateWithContact({ label: 'Support' }))
    await h.openEdit()
    const noticeSlot = element('hilos-contact-modal-block-notice-slot')
    await setLabel('  Help desk  ')
    submitButton().click()
    expect(h.sent).toHaveLength(1)
    expect(h.sent[0]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
      data: { label: '  Help desk  ', expectedLabel: 'Support' },
    })

    h.state.set(stateWithContact({ label: 'Help desk' }))
    await settled()
    expect(h.edit.saving.get()).toBe(true)
    expect(element('hilos-contact-modal-block-notice-slot')).toBe(noticeSlot)
    expect(noticeSlot.textContent).not.toContain('Label changed elsewhere')
    expect(labelInput().value).toBe('  Help desk  ')

    h.reply(undefined, true, 'Contact saved.')
    await settled()
    expect(document.querySelector('[data-id="hilos-contact-modal"]')).toBeNull()
  })

  it('shows the live conflict and restores the choices after the Save is refused', async () => {
    const h = harness('admin', stateWithContact({ label: 'Support' }))
    await h.openEdit()
    await setLabel('Help desk')
    submitButton().click()

    h.state.set(stateWithContact({ label: 'Customer service' }))
    await settled()
    expect(document.querySelector('[data-id="conflict-choices"]')).toBeNull()

    const reason =
      'The contact changed elsewhere. Review the current values and save again.'
    h.reply(undefined, false, null, reason)
    await settled()

    expect(element('hilos-contact-modal-error').textContent).toContain(reason)
    expect(element('hilos-contact-modal-block-notice').textContent).toContain(
      'Label changed elsewhere to "Customer service". Your draft: "Help desk".',
    )
    expect(labelInput().value).toBe('Help desk')
    expect(element<HTMLButtonElement>('conflict-accept-mine').disabled).toBe(
      false,
    )
    expect(element<HTMLButtonElement>('conflict-accept-theirs').disabled).toBe(
      false,
    )
  })

  it('shows both addresses and takes the incoming pair without losing an edited label', async () => {
    const h = harness('admin', stateWithContact())
    await h.openEdit()
    await selectType('github')
    await setLabel('Contact owner')
    h.state.set(stateWithContact({ value: 'in/bob' }))
    await settled()

    const notice = element('hilos-contact-modal-block-notice')
    expect(notice.textContent).toContain('LinkedIn: in/bob')
    expect(notice.textContent).toContain('GitHub: in/alice')
    expect(typeSelect().value).toBe('github')
    expect(valueInput().value).toBe('in/alice')
    expect(submitButton().disabled).toBe(true)
    submitForm()
    expect(h.sent).toEqual([])

    element('conflict-accept-theirs').click()
    await settled()
    expect(typeSelect().value).toBe('linkedin')
    expect(valueInput().value).toBe('in/bob')
    expect(labelInput().value).toBe('Contact owner')
    expect(submitButton().disabled).toBe(false)
  })

  it('keeps the draft on refusal, allows correction, and isolates the next opening', async () => {
    const h = harness('admin', stateWithContact())
    await h.openEdit()
    await setValue('Bob')
    submitForm()
    h.reply(undefined, false, null, 'Enter a valid LinkedIn address.')
    await settled()
    expect(element('hilos-contact-modal-error').textContent).toContain(
      'Enter a valid LinkedIn address.',
    )
    expect(valueInput().value).toBe('Bob')
    expect(hilosToasts.toasts.get()).toEqual([])

    await setValue('in/bob')
    submitForm()
    expect(h.sent.at(-1)?.data).toMatchObject({
      value: 'in/bob',
      expectedValue: 'in/alice',
    })
    h.reply(undefined, true, 'Contact saved.')
    await settled()
    expect(h.edit.opened.get()).toBe(false)

    await h.openEdit()
    await setValue('in/carol')
    submitForm()
    const oldRequest = String(h.sent.at(-1)?.requestId)
    h.scopes.openPage(HilosPages.CONTACTS)
    await settled()
    await h.openEdit()
    await setLabel('New draft')
    valueInput().focus()
    h.reply(oldRequest, false, null, 'This contact no longer exists.')
    await settled()
    expect(labelInput().value).toBe('New draft')
    expect(element('hilos-contact-modal-error').textContent).not.toContain(
      'This contact no longer exists.',
    )
    expect(document.activeElement).toBe(valueInput())
  })

  it('keeps a deleted block selection, then leaves a deleted contact draft available to copy', async () => {
    const initial = stateWithContact()
    const h = harness('admin', initial)
    await h.openEdit()
    await setLabel('My draft')
    await selectBlock(2)
    h.state.set(makeState({ blocks: initial.blocks.slice(0, 1) }))
    await settled()
    expect(blockSelect().selectedOptions[0]?.textContent?.trim()).toBe(
      'Deleted block',
    )
    expect(submitButton().disabled).toBe(true)
    await selectBlock(1)
    expect(submitButton().disabled).toBe(false)

    h.state.set(makeState())
    await settled()
    expect(labelInput().value).toBe('My draft')
    expect(labelInput().disabled).toBe(false)
    expect(valueInput().value).toBe('in/alice')
    expect(submitButton().textContent?.trim()).toBe('Deleted')
    expect(submitButton().disabled).toBe(true)
    expect(document.querySelector('[data-id="conflict-choices"]')).toBeNull()
    submitForm()
    expect(h.sent).toEqual([])

    cancelButton().click()
    await settled()
    expect(element('modal-confirm').getAttribute('aria-label')).toBe(
      'Discard changes?',
    )
  })
})
