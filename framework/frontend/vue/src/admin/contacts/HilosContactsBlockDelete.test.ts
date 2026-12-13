import { flushPromises, mount } from '@vue/test-utils'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  createHilosContactsAdmin,
  createHilosContactsBlockDelete,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACTS_BLOCK_DELETE_ACTION,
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
import HilosContactsBlockDelete from './HilosContactsBlockDelete.vue'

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

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
  vi.useRealTimers()
})

function blockRow(overrides: Partial<BlockRow> & { id: number }): BlockRow {
  return {
    title: `Block ${overrides.id}`,
    description: null,
    position: overrides.id,
    ...overrides,
  }
}

function contactRow(
  overrides: Partial<ContactRow> & { id: number; blockId: number },
): ContactRow {
  return {
    type: 'email',
    typeLabel: 'Email',
    label: null,
    value: `contact-${overrides.id}@example.com`,
    icon: 'bi-envelope',
    href: `mailto:contact-${overrides.id}@example.com`,
    position: overrides.id,
    visible: true,
    ...overrides,
  }
}

/** Real focus trap, lifecycle and modal primitives; only socket and page data are scripted. */
function harness(
  options: {
    mode?: 'admin' | 'viewer' | 'takeover'
    blocks?: readonly BlockRow[]
    contacts?: readonly ContactRow[]
  } = {},
) {
  const mode = options.mode ?? 'admin'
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
  let scope = scopes.openPage(HilosPages.CONTACTS)
  const context = { scopes, actions }
  const state = createHilosContactsAdmin(context)
  const remove = createHilosContactsBlockDelete(context, state)
  connection.connect()
  listeners.get('open')?.({})

  function load(
    blocks: readonly BlockRow[] = [
      blockRow({ id: 1, title: 'General', position: 1 }),
    ],
    contacts: readonly ContactRow[] = [
      contactRow({ id: 10, blockId: 1, position: 1 }),
      contactRow({ id: 11, blockId: 1, position: 2 }),
    ],
  ): void {
    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: blocks.map((row) => ({
            itemKey: row.id,
            slots: { [CONTACT_BLOCKS_SLOT]: { ...row } },
          })),
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: contacts.map((row) => ({
            itemKey: row.id,
            slots: { [CONTACTS_SLOT]: { ...row } },
          })),
        },
      },
    })
  }

  load(options.blocks, options.contacts)
  remove.start()
  const opener = document.createElement('button')
  opener.textContent = 'Delete block'
  document.body.append(opener)
  const view = mount(HilosContactsBlockDelete, {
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
    scopes,
    get scope() {
      return scope
    },
    reopenScope() {
      scope = scopes.openPage(HilosPages.CONTACTS)
      return scope
    },
    sent,
    view,
    opener,
    load,
    requests: () => sent.filter((frame) => frame.type === 'action'),
    async open(blockId = 1) {
      opener.focus()
      remove.open(blockId)
      await settled()
    },
    reply(
      requestId = String(
        sent.filter((frame) => frame.type === 'action').at(-1)?.requestId,
      ),
      success = true,
      message: string | null = 'Block "General" deleted.',
    ) {
      listeners.get('message')?.({
        data: JSON.stringify({
          type: success ? 'action_success' : 'action_error',
          requestId,
          outcome: success ? 'success' : 'fail',
          data: {
            action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
            ...(success
              ? message === null
                ? {}
                : { message }
              : {
                  reason: 'This contact block could not be deleted.',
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
  return element('contacts-block-delete-confirm')
}

async function settled(): Promise<void> {
  await flushPromises()
  await nextTick()
}

describe('HilosContactsBlockDelete', () => {
  it('mounts the named dialog, permanent refusal and notice slots, and exact 0 / 1 / N contact copy', async () => {
    const h = harness({
      blocks: [
        blockRow({ id: 1, title: 'Empty block', position: 1 }),
        blockRow({ id: 2, title: 'Single line', position: 2 }),
        blockRow({ id: 3, title: 'General', position: 3 }),
      ],
      contacts: [
        contactRow({ id: 20, blockId: 2, position: 1 }),
        contactRow({ id: 30, blockId: 3, position: 1 }),
        contactRow({ id: 31, blockId: 3, position: 2 }),
        contactRow({ id: 32, blockId: 3, position: 3 }),
      ],
    })

    await h.open(1)
    expect(h.view.findComponent(HilosModal).exists()).toBe(true)
    expect(h.view.findComponent(HilosActionError).exists()).toBe(true)
    expect(h.view.findComponent(HilosEditNotice).exists()).toBe(true)
    expect(h.view.findComponent(LoadingButton).exists()).toBe(true)

    const modal = element('modal')
    expect(modal.getAttribute('role')).toBe('dialog')
    expect(modal.getAttribute('aria-modal')).toBe('true')
    expect(modal.getAttribute('aria-label')).toBe('Delete block')
    expect(document.activeElement).toBe(modal)
    expect(
      modal.querySelectorAll('form, textarea, input, select'),
    ).toHaveLength(0)
    expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
      'Block "Empty block" has no contacts and will be deleted.',
    )
    expect(element('hilos-action-error-slot').getAttribute('role')).toBe(
      'alert',
    )
    expect(element('hilos-action-error-idle').getAttribute('aria-hidden')).toBe(
      'true',
    )
    expect(
      element('contacts-block-delete-notice-slot').getAttribute('role'),
    ).toBe('status')
    expect(
      element('contacts-block-delete-notice-idle').getAttribute('aria-hidden'),
    ).toBe('true')
    expect(confirm().type).toBe('button')
    expect(confirm().textContent?.trim()).toBe('Delete')
    modal.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    )
    expect(h.requests()).toEqual([])

    element('contacts-block-delete-cancel').click()
    await settled()

    await h.open(2)
    expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
      'Block "Single line" and its 1 contact will be deleted.',
    )

    element('contacts-block-delete-cancel').click()
    await settled()

    await h.open(3)
    expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
      'Block "General" and its 3 contacts will be deleted.',
    )
  })

  it.each(['cancel', 'escape', 'close', 'backdrop'])(
    'traps keyboard focus and closes by %s without a discard step or dispatch',
    async (close) => {
      const h = harness()
      await h.open()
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
      if (close === 'cancel') element('contacts-block-delete-cancel').click()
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

  it('sends the exact snapshot once, locks every close immediately and delays only the spinner', async () => {
    vi.useFakeTimers()
    const h = harness()
    await h.open()
    const button = confirm()
    const summary = element('contacts-block-delete-summary')
    button.focus()
    button.click()
    // A second programmatic click event before Vue redraws must use the same synchronous guard.
    h.view
      .getComponent(LoadingButton)
      .vm.$emit('click', new MouseEvent('click'))
    expect(h.remove.saving.get()).toBe(true)
    expect(h.requests()).toEqual([
      {
        type: 'action',
        action: HILOS_CONTACTS_BLOCK_DELETE_ACTION,
        data: { id: 1, expectedTitle: 'General', expectedContactCount: 2 },
        requestId: expect.any(String),
      },
    ])
    await nextTick()
    expect(button.getAttribute('aria-busy')).toBe('true')
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(button.disabled).toBe(false)
    expect(document.activeElement).toBe(button)
    expect(
      element<HTMLButtonElement>('contacts-block-delete-cancel').disabled,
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
    element('contacts-block-delete-cancel').click()
    await nextTick()
    expect(h.remove.openState.get()).toBe(true)
    expect(h.requests()).toHaveLength(1)
    expect(element('contacts-block-delete-summary')).toBe(summary)
    expect(summary.closest('[aria-hidden="true"], [inert]')).toBeNull()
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
    ).toEqual([['success', 'Block "General" deleted.', 1]])
  })

  it('keeps the refused snapshot, shows server refusal in HilosActionError, opens details and starts the next attempt clean', async () => {
    const h = harness()
    await h.open()
    const slot = element('hilos-action-error-slot')
    const summary = element('contacts-block-delete-summary')
    confirm().click()
    h.reply(undefined, false)
    await settled()
    expect(h.remove.openState.get()).toBe(true)
    expect(element('hilos-action-error-slot')).toBe(slot)
    expect(element('contacts-block-delete-summary')).toBe(summary)
    expect(summary.textContent?.trim()).toBe(
      'Block "General" and its 2 contacts will be deleted.',
    )
    expect(element('contacts-block-delete-error').textContent).toContain(
      'This contact block could not be deleted.',
    )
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
        dialog.getAttribute('aria-label') === "Couldn't delete the block",
    )
    expect(details?.textContent).toContain('The database refused the deletion.')
    expect(document.activeElement).toBe(details)
    element('hilos-action-error-close').click()
    await settled()
    expect(document.activeElement).toBe(element('hilos-action-error-details'))
    element('contacts-block-delete-cancel').click()
    await settled()
    await h.open()
    expect(document.querySelector('[data-id="hilos-action-error"]')).toBeNull()
    confirm().click()
    h.reply(undefined, true, null)
    await settled()
    expect(h.remove.openState.get()).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it.each(['title-change', 'count-change', 'deleted'] as const)(
    'reserves the notice line and disables Delete after %s',
    async (change) => {
      const h = harness()
      await h.open()
      const slot = element('contacts-block-delete-notice-slot')
      if (change === 'deleted') {
        ingest(h.scope, {
          lists: {
            [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [1] },
          },
        })
      } else if (change === 'title-change') {
        ingest(h.scope, {
          entities: {
            [CONTACT_BLOCKS_SLOT]: { id: 1, title: 'Renamed general' },
          },
        })
      } else {
        ingest(h.scope, {
          lists: {
            [HILOS_ADMIN_CONTACTS_LIST]: {
              items: [
                {
                  itemKey: 12,
                  slots: {
                    [CONTACTS_SLOT]: contactRow({
                      id: 12,
                      blockId: 1,
                      position: 3,
                    }),
                  },
                },
              ],
            },
          },
        })
      }
      await nextTick()
      expect(element('contacts-block-delete-notice-slot')).toBe(slot)
      expect(element('contacts-block-delete-notice').textContent).toContain(
        change === 'deleted'
          ? 'The contact block no longer exists.'
          : 'The contact block or its contacts changed. Close this window and confirm again.',
      )
      expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
        'Block "General" and its 2 contacts will be deleted.',
      )
      expect(confirm().disabled).toBe(true)
      confirm().click()
      h.view
        .getComponent(LoadingButton)
        .vm.$emit('click', new MouseEvent('click'))
      await settled()
      expect(h.requests()).toEqual([])
      expect(h.remove.openState.get()).toBe(true)
      element('contacts-block-delete-cancel').click()
      await settled()
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each(['viewer', 'takeover'] as const)(
    'lets %s read and Cancel while Delete sends nothing',
    async (mode) => {
      const h = harness({ mode })
      await h.open()
      expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
        'Block "General" and its 2 contacts will be deleted.',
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
        element<HTMLButtonElement>('contacts-block-delete-cancel').disabled,
      ).toBe(false)
      element('contacts-block-delete-cancel').click()
      await settled()
      expect(h.remove.openState.get()).toBe(false)
    },
  )

  it.each([{ success: true }, { success: false }])(
    'isolates an old result ($success) after scope change while the replacement confirmation saves',
    async ({ success }) => {
      const h = harness()
      await h.open(1)
      confirm().click()
      const oldId = String(h.requests()[0].requestId)
      h.reopenScope()
      h.load([blockRow({ id: 2, title: 'Replacement', position: 1 })], [])
      await settled()
      expect(
        document.querySelector('[data-id="contacts-block-delete"]'),
      ).toBeNull()
      await h.open(2)
      expect(confirm().disabled).toBe(false)
      expect(confirm().hasAttribute('aria-busy')).toBe(false)
      confirm().click()
      await nextTick()
      expect(h.requests()).toHaveLength(2)
      h.reply(oldId, success)
      await settled()
      expect(element('contacts-block-delete-summary').textContent?.trim()).toBe(
        'Block "Replacement" has no contacts and will be deleted.',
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
