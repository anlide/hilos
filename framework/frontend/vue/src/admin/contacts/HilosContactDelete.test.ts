import { flushPromises, mount } from '@vue/test-utils'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactDelete,
  createHilosContactsAdmin,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  DEFAULT_SPINNER_DELAY_MS,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosConnection,
  HilosPages,
  ScopeManager,
  hilosToasts,
  ingest,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'

import {
  hilosAdminViewModeKey,
  hilosTakeoverViewOnlyKey,
} from '../../hilosAdminViewMode.js'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import HilosContactDelete from './HilosContactDelete.vue'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
  vi.useRealTimers()
})

interface BlockRow {
  id: number
  title: string
  description: string | null
  position: number
}

interface ContactRow {
  id: number
  blockId: number
  type: string
  typeLabel: string
  label: string | null
  value: string
  icon: string
  href: string
  position: number
  visible: boolean
}

function blockRow(overrides: Partial<BlockRow> = {}): BlockRow {
  return {
    id: 1,
    title: 'General',
    description: 'Direct lines for the team.',
    position: 1,
    ...overrides,
  }
}

function contactRow(overrides: Partial<ContactRow> = {}): ContactRow {
  return {
    id: 1,
    blockId: 1,
    type: 'email',
    typeLabel: 'Email',
    label: 'Support',
    value: 'support@example.com',
    icon: 'bi-envelope',
    href: 'mailto:support@example.com',
    position: 1,
    visible: true,
    ...overrides,
  }
}

/** Real focus source, lifecycle, and modal primitives; only socket and page lists are scripted. */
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
  const context = { scopes, actions }
  const state = createHilosContactsAdmin(context)
  const remove = createHilosContactDelete(context, state)

  function seed(
    blocks: readonly BlockRow[] = [blockRow()],
    contacts: readonly ContactRow[] = [contactRow()],
  ): void {
    const active = scopes.page()!
    ingest(active, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: 'Reach out directly.' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: blocks.map((block) => ({
            itemKey: block.id,
            slots: { [CONTACT_BLOCKS_SLOT]: { ...block } },
          })),
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: contacts.map((contact) => ({
            itemKey: contact.id,
            slots: { [CONTACTS_SLOT]: { ...contact } },
          })),
        },
      },
    })
  }

  connection.connect()
  listeners.get('open')?.({})
  seed()
  remove.start()

  let nextOpenId = 1
  const opener = document.createElement('button')
  opener.textContent = 'Delete contact'
  opener.onclick = () => remove.open(nextOpenId)
  document.body.append(opener)

  const view = mount(HilosContactDelete, {
    props: { remove },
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
    remove.dispose()
    connection.close()
    opener.remove()
  })

  return {
    remove,
    state,
    scopes,
    sent,
    view,
    opener,
    seed,
    requests: () => sent.filter((frame) => frame.type === 'action'),
    async open(contactId = 1) {
      nextOpenId = contactId
      opener.focus()
      opener.click()
      await settled()
    },
    reply(
      requestId = String(
        sent.filter((frame) => frame.type === 'action').at(-1)?.requestId,
      ),
      success = true,
      message: string | null = 'Contact deleted.',
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
            requestId,
            ...(success
              ? message === null
                ? {}
                : { message }
              : {
                  reason: 'This contact could not be deleted.',
                  errorType: 'DatabaseException',
                  errorDetail: 'The database refused the deletion.',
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

function confirm(): HTMLButtonElement {
  return element('hilos-contacts-contact-delete-confirm')
}

async function settled(): Promise<void> {
  await flushPromises()
  await nextTick()
}

describe('HilosContactDelete', () => {
  it('mounts the named dialog, plain-text labeled snapshot, and permanent refusal and notice slots', async () => {
    const h = harness()
    const rawLabel = 'Support & <Desk>'
    h.seed(
      [blockRow({ id: 1, title: 'General' })],
      [
        contactRow({
          id: 1,
          blockId: 1,
          type: 'email',
          typeLabel: 'Email',
          label: rawLabel,
          value: 'support@example.com',
        }),
      ],
    )
    await h.open(1)

    expect(h.view.findComponent(HilosModal).exists()).toBe(true)
    expect(h.view.findComponent(HilosActionError).exists()).toBe(true)
    expect(h.view.findComponent(HilosEditNotice).exists()).toBe(true)
    expect(h.view.findComponent(LoadingButton).exists()).toBe(true)

    const modal = element('modal')
    expect(modal.getAttribute('role')).toBe('dialog')
    expect(modal.getAttribute('aria-modal')).toBe('true')
    expect(modal.getAttribute('aria-label')).toBe('Delete contact')
    expect(document.activeElement).toBe(modal)
    expect(
      modal.querySelectorAll('form, textarea, input, select'),
    ).toHaveLength(0)
    expect(modal.textContent).toContain(
      'This permanently removes the contact from General.',
    )

    const label = element('hilos-contacts-contact-delete-label')
    expect(label.textContent).toBe(rawLabel)
    expect(label.querySelector('desk')).toBeNull()
    expect(label.closest('[aria-hidden="true"], [inert]')).toBeNull()

    const secondary = element('hilos-contacts-contact-delete-value')
    expect(secondary.textContent).toBe('support@example.com · Email')
    expect(
      document.querySelector('[data-id="hilos-contacts-contact-delete-type"]'),
    ).toBeNull()

    expect(element('hilos-action-error-slot').getAttribute('role')).toBe(
      'alert',
    )
    expect(element('hilos-action-error-idle').getAttribute('aria-hidden')).toBe(
      'true',
    )
    expect(
      element('hilos-contacts-contact-delete-notice-slot').getAttribute('role'),
    ).toBe('status')
    expect(
      element('hilos-contacts-contact-delete-notice-idle').getAttribute(
        'aria-hidden',
      ),
    ).toBe('true')
    expect(confirm().type).toBe('button')
    expect(confirm().textContent?.trim()).toBe('Delete')

    modal.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    )
    expect(h.requests()).toEqual([])

    // Live block title rename must not mutate the captured confirmation snapshot.
    ingest(h.scopes.page()!, {
      entities: {
        [CONTACT_BLOCKS_SLOT]: { id: 1, title: 'Renamed block' },
      },
    })
    await nextTick()
    expect(modal.textContent).toContain(
      'This permanently removes the contact from General.',
    )
  })

  it.each([
    {
      label: null,
      type: 'github',
      typeLabel: 'GitHub',
      value: 'hilos-dev/hilos',
    },
    {
      label: '',
      type: 'phone',
      typeLabel: 'Phone',
      value: '+1 555 0100',
    },
  ])(
    'renders the unlabeled snapshot with value as label and typeLabel below when label is $label',
    async ({ label, type, typeLabel, value }) => {
      const h = harness()
      h.seed(
        [blockRow({ id: 1, title: 'Project' })],
        [
          contactRow({
            id: 2,
            blockId: 1,
            type,
            typeLabel,
            label,
            value,
          }),
        ],
      )
      await h.open(2)

      expect(element('hilos-contacts-contact-delete-label').textContent).toBe(
        value,
      )
      expect(element('hilos-contacts-contact-delete-type').textContent).toBe(
        typeLabel,
      )
      expect(
        document.querySelector(
          '[data-id="hilos-contacts-contact-delete-value"]',
        ),
      ).toBeNull()
    },
  )

  it.each(['cancel', 'escape', 'close', 'backdrop'])(
    'traps keyboard focus and closes by %s without a discard step or dispatch',
    async (close) => {
      const h = harness()
      await h.open(1)

      element('modal-close').focus()
      element('modal-close').dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          shiftKey: true,
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(confirm())
      confirm().dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(element('modal-close'))

      if (close === 'cancel')
        element('hilos-contacts-contact-delete-cancel').click()
      if (close === 'escape')
        element('modal').dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        )
      if (close === 'close') element('modal-close').click()
      if (close === 'backdrop') element('modal').click()
      await settled()

      expect(h.remove.openState.get()).toBe(false)
      expect(document.querySelector('[data-id="modal-confirm"]')).toBeNull()
      expect(document.activeElement).toBe(h.opener)
      expect(h.requests()).toEqual([])
    },
  )

  it('sends { id } once, locks every close immediately, delays only the spinner, suppresses own-delta deleted flash, and toasts on success', async () => {
    vi.useFakeTimers()
    const h = harness()
    await h.open(1)
    const button = confirm()
    const label = element('hilos-contacts-contact-delete-label')

    button.focus()
    button.click()
    // A forged component event before Vue redraws must hit the same synchronous guard.
    h.view
      .getComponent(LoadingButton)
      .vm.$emit('click', new MouseEvent('click'))
    expect(h.remove.saving.get()).toBe(true)
    expect(h.requests()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
        data: { id: 1 },
        requestId: expect.any(String),
      },
    ])

    await nextTick()
    expect(button.getAttribute('aria-busy')).toBe('true')
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(button.disabled).toBe(false)
    expect(document.activeElement).toBe(button)
    expect(
      element<HTMLButtonElement>('hilos-contacts-contact-delete-cancel')
        .disabled,
    ).toBe(true)
    expect(element<HTMLButtonElement>('modal-close').disabled).toBe(true)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()

    button.click()
    element('modal').dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    element('modal').click()
    element('modal-close').click()
    element('hilos-contacts-contact-delete-cancel').click()
    await nextTick()
    expect(h.remove.openState.get()).toBe(true)
    expect(h.requests()).toHaveLength(1)
    expect(element('hilos-contacts-contact-delete-label')).toBe(label)
    expect(label.closest('[aria-hidden="true"], [inert]')).toBeNull()

    // Own live deletion delta arriving before action_success must not flash the deleted notice.
    ingest(h.scopes.page()!, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
      },
    })
    await nextTick()
    expect(h.remove.notice.get()).toBeNull()
    expect(
      document.querySelector(
        '[data-id="hilos-contacts-contact-delete-notice"]',
      ),
    ).toBeNull()
    expect(element('hilos-contacts-contact-delete-notice-idle')).toBeTruthy()
    expect(h.remove.openState.get()).toBe(true)

    await vi.advanceTimersByTimeAsync(DEFAULT_SPINNER_DELAY_MS - 1)
    expect(
      document.querySelector('[data-id="loading-button-spinner"]'),
    ).toBeNull()
    await vi.advanceTimersByTimeAsync(1)
    expect(element('loading-button-spinner')).toBeTruthy()

    h.reply('unrelated')
    await settled()
    expect(h.remove.openState.get()).toBe(true)

    h.reply()
    await settled()
    expect(h.remove.openState.get()).toBe(false)
    expect(document.activeElement).toBe(h.opener)
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message, repeats }) => [severity, message, repeats]),
    ).toEqual([['success', 'Contact deleted.', 1]])
  })

  it('keeps the refused snapshot and line, opens standard details, and starts the next attempt clean', async () => {
    const h = harness()
    await h.open(1)
    const slot = element('hilos-action-error-slot')
    const label = element('hilos-contacts-contact-delete-label')

    confirm().click()
    h.reply(undefined, false)
    await settled()

    expect(h.remove.openState.get()).toBe(true)
    expect(element('hilos-action-error-slot')).toBe(slot)
    expect(element('hilos-contacts-contact-delete-label')).toBe(label)
    expect(label.textContent).toBe('Support')
    expect(
      element('hilos-contacts-contact-delete-error').textContent,
    ).toContain('This contact could not be deleted.')
    expect(element('hilos-action-error-type').textContent).toBe(
      'DatabaseException',
    )
    expect(confirm().disabled).toBe(false)
    expect(confirm().hasAttribute('aria-busy')).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])

    element('hilos-action-error-details').focus()
    element('hilos-action-error-details').click()
    await settled()
    const details = Array.from(
      document.querySelectorAll('[role="dialog"]'),
    ).find(
      (dialog) =>
        dialog.getAttribute('aria-label') === "Couldn't delete the contact",
    )
    expect(details?.textContent).toContain('The database refused the deletion.')
    expect(document.activeElement).toBe(details)

    element('hilos-action-error-close').click()
    await settled()
    expect(document.activeElement).toBe(element('hilos-action-error-details'))

    element('hilos-contacts-contact-delete-cancel').click()
    await settled()
    await h.open(1)
    expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()

    confirm().click()
    h.reply(undefined, true, null)
    await settled()
    expect(h.remove.openState.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it.each(['conflict', 'deleted'] as const)(
    'reserves the notice line and blocks even a forged click after %s',
    async (change) => {
      const h = harness()
      await h.open(1)
      const slot = element('hilos-contacts-contact-delete-notice-slot')

      if (change === 'deleted') {
        ingest(h.scopes.page()!, {
          lists: {
            [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [1] },
          },
        })
      } else {
        ingest(h.scopes.page()!, {
          entities: {
            [CONTACTS_SLOT]: {
              id: 1,
              value: 'changed@example.com',
            },
          },
        })
      }
      await nextTick()

      expect(element('hilos-contacts-contact-delete-notice-slot')).toBe(slot)
      expect(
        element('hilos-contacts-contact-delete-notice').textContent,
      ).toContain(
        change === 'deleted'
          ? 'This contact no longer exists.'
          : 'This contact changed. Close this window and confirm again.',
      )
      expect(element('hilos-contacts-contact-delete-label').textContent).toBe(
        'Support',
      )
      expect(confirm().disabled).toBe(true)

      confirm().click()
      h.view
        .getComponent(LoadingButton)
        .vm.$emit('click', new MouseEvent('click'))
      await settled()
      expect(h.requests()).toEqual([])
      expect(h.remove.openState.get()).toBe(true)

      element('hilos-contacts-contact-delete-cancel').click()
      await settled()
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each(['viewer', 'takeover'] as const)(
    'lets %s read and Cancel while Delete and a forged click send nothing',
    async (mode) => {
      const h = harness(mode)
      await h.open(1)

      expect(element('hilos-contacts-contact-delete-label').textContent).toBe(
        'Support',
      )
      expect(confirm().disabled).toBe(true)
      expect(confirm().getAttribute('aria-describedby')).toBe(
        mode === 'viewer'
          ? HILOS_VIEW_MODE_STRIP_TEXT_ID
          : HILOS_IMPERSONATION_STRIP_TEXT_ID,
      )

      confirm().click()
      h.view
        .getComponent(LoadingButton)
        .vm.$emit('click', new MouseEvent('click'))
      await settled()
      expect(h.requests()).toEqual([])
      expect(
        element<HTMLButtonElement>('hilos-contacts-contact-delete-cancel')
          .disabled,
      ).toBe(false)

      element('hilos-contacts-contact-delete-cancel').click()
      await settled()
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each([true, false])(
    'isolates an old reply (%s) after scope change while the replacement confirmation saves',
    async (oldSuccess) => {
      const h = harness()
      await h.open(1)
      confirm().click()
      const oldId = String(h.requests()[0]!.requestId)

      h.scopes.openPage(HilosPages.CONTACTS)
      h.seed(
        [blockRow({ id: 1, title: 'General' })],
        [
          contactRow({
            id: 1,
            blockId: 1,
            label: 'Replacement contact',
            value: 'replacement@example.com',
          }),
        ],
      )
      await settled()
      expect(
        document.querySelector('[data-id="hilos-contacts-contact-delete"]'),
      ).toBeNull()

      await h.open(1)
      expect(confirm().disabled).toBe(false)
      expect(confirm().hasAttribute('aria-busy')).toBe(false)
      confirm().click()
      await nextTick()
      expect(h.requests()).toHaveLength(2)

      h.reply(oldId, oldSuccess)
      await settled()
      expect(element('hilos-contacts-contact-delete-label').textContent).toBe(
        'Replacement contact',
      )
      expect(confirm().getAttribute('aria-busy')).toBe('true')
      expect(h.remove.saving.get()).toBe(true)
      expect(
        document.querySelector('[data-id="hilos-action-error"]'),
      ).toBeNull()

      h.reply()
      await settled()
      expect(h.remove.openState.get()).toBe(false)
    },
  )
})
